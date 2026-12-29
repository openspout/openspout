<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager\SharedStringsCaching;

use OpenSpout\Common\Helper\FileSystemHelper;
use OpenSpout\Reader\Exception\SharedStringNotFoundException;

/**
 * This class implements the file-based caching strategy for shared strings.
 * Shared strings are stored in small files (with a max number of strings per file, and a max size).
 * This strategy is slower than an in-memory strategy but is used to avoid out of memory crashes.
 *
 * @internal
 */
final class FileBasedStrategy implements CachingStrategyInterface
{
    /**
     * Value to use to escape the line feed character ("\n").
     */
    public const string ESCAPED_LINE_FEED_CHARACTER = '_x000A_';

    /** @var FileSystemHelper Helper to perform file system operations */
    private readonly FileSystemHelper $fileSystemHelper;

    /** @var string Temporary folder where the temporary files will be created */
    private readonly string $tempFolder;

    /**
     * @var int Maximum number of strings that can be stored in one temp file
     *
     * @see CachingStrategyFactory::MAX_NUM_STRINGS_PER_TEMP_FILE
     */
    private readonly int $maxNumStringsPerTempFile;

    /**
     * @var int Size from which a temp file does not accept any other string
     *
     * @see CachingStrategyFactory::MAX_BYTES_PER_TEMP_FILE
     */
    private readonly int $maxBytesPerTempFile;

    /** @var list<int> Index of the first shared string stored in each temp file */
    private array $firstIndexes = [];

    /** @var int Size of the temp file currently being written to */
    private int $numBytesInTempFile = 0;

    /** @var null|resource Pointer to the last temp file a shared string was written to */
    private $tempFilePointer;

    /** @var null|int Number of the temporary file whose contents is currently stored in memory */
    private ?int $inMemoryTempFileNumber = null;

    /** @var list<string> Contents of the temporary file that was last read */
    private array $inMemoryTempFileContents = [];

    /**
     * @param string $tempFolder               Temporary folder where the temporary files to store shared strings will be stored
     * @param int    $maxNumStringsPerTempFile Maximum number of strings that can be stored in one temp file
     * @param int    $maxBytesPerTempFile      Size from which a temp file does not accept any other string
     */
    public function __construct(string $tempFolder, int $maxNumStringsPerTempFile, int $maxBytesPerTempFile)
    {
        $this->fileSystemHelper = new FileSystemHelper($tempFolder);
        $this->tempFolder = $this->fileSystemHelper->createFolder($tempFolder, uniqid('sharedstrings'));

        $this->maxNumStringsPerTempFile = $maxNumStringsPerTempFile;
        $this->maxBytesPerTempFile = $maxBytesPerTempFile;
    }

    /**
     * Adds the given string to the cache.
     * The strings must be added in the order of their indexes.
     *
     * @param string $sharedString      The string to be added to the cache
     * @param int    $sharedStringIndex Index of the shared string in the sharedStrings.xml file
     */
    public function addStringForIndex(string $sharedString, int $sharedStringIndex): void
    {
        $tempFileNumber = \count($this->firstIndexes) - 1;

        if (null === $this->tempFilePointer
            || $sharedStringIndex - $this->firstIndexes[$tempFileNumber] >= $this->maxNumStringsPerTempFile
            || $this->numBytesInTempFile >= $this->maxBytesPerTempFile
        ) {
            $this->closeCache();
            $resource = fopen($this->getTempFilePath($tempFileNumber + 1), 'w');
            \assert(false !== $resource);
            $this->tempFilePointer = $resource;
            $this->firstIndexes[] = $sharedStringIndex;
            $this->numBytesInTempFile = 0;
        }

        // The shared string retrieval logic expects each cell data to be on one line only
        // Encoding the line feed character allows to preserve this assumption
        $line = $this->escapeLineFeed($sharedString).PHP_EOL;

        fwrite($this->tempFilePointer, $line);
        $this->numBytesInTempFile += \strlen($line);
    }

    /**
     * Closes the cache after the last shared string was added.
     * This prevents any additional string from being added to the cache.
     */
    public function closeCache(): void
    {
        // close pointer to the last temp file that was written
        if (null !== $this->tempFilePointer) {
            fclose($this->tempFilePointer);
            $this->tempFilePointer = null;
        }
    }

    /**
     * Returns the string located at the given index from the cache.
     *
     * @param int $sharedStringIndex Index of the shared string in the sharedStrings.xml file
     *
     * @return string The shared string at the given index
     *
     * @throws SharedStringNotFoundException If no shared string found for the given index
     */
    public function getStringAtIndex(int $sharedStringIndex): string
    {
        $tempFileNumber = $this->getTempFileNumber($sharedStringIndex);

        if (null === $tempFileNumber) {
            throw new SharedStringNotFoundException("Shared string not found for index: {$sharedStringIndex}");
        }

        if ($this->inMemoryTempFileNumber !== $tempFileNumber) {
            // Free the memory taken by the previous temp file before loading another one
            $this->inMemoryTempFileNumber = null;
            $this->inMemoryTempFileContents = [];

            $tempFilePath = $this->getTempFilePath($tempFileNumber);
            $contents = @file_get_contents($tempFilePath);
            if (false === $contents) {
                throw new SharedStringNotFoundException("Shared string temp file could not be read: {$tempFilePath} ; for index: {$sharedStringIndex}");
            }

            // Every string is followed by an end of line: there is nothing after the last one
            $this->inMemoryTempFileContents = explode(PHP_EOL, $contents, -1);
            $this->inMemoryTempFileNumber = $tempFileNumber;
        }

        $escapedSharedString = $this->inMemoryTempFileContents[$sharedStringIndex - $this->firstIndexes[$tempFileNumber]]
            ?? throw new SharedStringNotFoundException("Shared string not found for index: {$sharedStringIndex}");

        return $this->unescapeLineFeed($escapedSharedString);
    }

    /**
     * Destroys the cache, freeing memory and removing any created artifacts.
     */
    public function clearCache(): void
    {
        // The cache may be cleared without having been closed (e.g. after a failed extraction):
        // the temp file must be closed first, as Windows cannot delete open files
        $this->closeCache();

        $this->fileSystemHelper->deleteFolderRecursively($this->tempFolder);
    }

    /**
     * Returns the number of the temp file that should contain the string for the given index.
     *
     * @param int $sharedStringIndex Index of the shared string in the sharedStrings.xml file
     *
     * @return null|int The number of the last temp file starting at or before the given index, NULL if there is none
     */
    private function getTempFileNumber(int $sharedStringIndex): ?int
    {
        $low = 0;
        $high = \count($this->firstIndexes);

        // Binary search of the first temp file starting after the given index
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->firstIndexes[$middle] <= $sharedStringIndex) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return 0 === $low ? null : $low - 1;
    }

    private function getTempFilePath(int $tempFileNumber): string
    {
        return $this->tempFolder.\DIRECTORY_SEPARATOR.'sharedstrings'.$tempFileNumber;
    }

    /**
     * Escapes the line feed characters (\n).
     */
    private function escapeLineFeed(string $unescapedString): string
    {
        return str_replace("\n", self::ESCAPED_LINE_FEED_CHARACTER, $unescapedString);
    }

    /**
     * Unescapes the line feed characters (\n).
     */
    private function unescapeLineFeed(string $escapedString): string
    {
        return str_replace(self::ESCAPED_LINE_FEED_CHARACTER, "\n", $escapedString);
    }
}
