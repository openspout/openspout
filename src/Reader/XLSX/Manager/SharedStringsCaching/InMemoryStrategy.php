<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager\SharedStringsCaching;

use OpenSpout\Reader\Exception\SharedStringNotFoundException;

/**
 * This class implements the in-memory caching strategy for shared strings.
 * This strategy is used when the number of unique strings is low, compared to the memory available.
 * That number is declared by the file, which can contain many more strings, of any length: once the maximum
 * number of strings to keep in memory or their maximum total length is reached, the next ones are cached
 * in temporary files.
 *
 * @internal
 */
final class InMemoryStrategy implements CachingStrategyInterface
{
    /** @var array<int, string> Array used to cache the shared strings */
    private array $inMemoryCache = [];

    /** @var bool Whether the cache has been closed */
    private bool $isCacheClosed = false;

    /** @var int Total length of the strings kept in memory */
    private int $numBytesInMemory = 0;

    /** @var null|FileBasedStrategy Cache of the strings exceeding the limits of the strings to keep in memory */
    private ?FileBasedStrategy $overflowCache = null;

    /**
     * @param int    $maxNumStringsInMemory    Maximum number of strings that can be kept in memory
     * @param int    $maxBytesInMemory         Maximum total length of the strings that can be kept in memory
     * @param string $tempFolder               Temporary folder where the exceeding strings will be stored, if any
     * @param int    $maxNumStringsPerTempFile Maximum number of strings that can be stored in one temp file
     * @param int    $maxBytesPerTempFile      Size from which a temp file does not accept any other string
     */
    public function __construct(
        private readonly int $maxNumStringsInMemory,
        private readonly int $maxBytesInMemory,
        private readonly string $tempFolder,
        private readonly int $maxNumStringsPerTempFile,
        private readonly int $maxBytesPerTempFile,
    ) {}

    /**
     * Adds the given string to the cache.
     *
     * @param string $sharedString      The string to be added to the cache
     * @param int    $sharedStringIndex Index of the shared string in the sharedStrings.xml file
     */
    public function addStringForIndex(string $sharedString, int $sharedStringIndex): void
    {
        if ($this->isCacheClosed) {
            return;
        }

        $numBytes = $this->numBytesInMemory + \strlen($sharedString);

        // Once a string is cached in a temp file, all the next ones are: temp files need consecutive indexes
        if (null === $this->overflowCache
            && $sharedStringIndex < $this->maxNumStringsInMemory
            && $numBytes <= $this->maxBytesInMemory
        ) {
            $this->inMemoryCache[$sharedStringIndex] = $sharedString;
            $this->numBytesInMemory = $numBytes;

            return;
        }

        $this->overflowCache ??= new FileBasedStrategy($this->tempFolder, $this->maxNumStringsPerTempFile, $this->maxBytesPerTempFile);
        $this->overflowCache->addStringForIndex($sharedString, $sharedStringIndex);
    }

    /**
     * Closes the cache after the last shared string was added.
     * This prevents any additional string from being added to the cache.
     */
    public function closeCache(): void
    {
        $this->isCacheClosed = true;
        $this->overflowCache?->closeCache();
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
        return $this->inMemoryCache[$sharedStringIndex]
            ?? $this->overflowCache?->getStringAtIndex($sharedStringIndex)
            ?? throw new SharedStringNotFoundException("Shared string not found for index: {$sharedStringIndex}");
    }

    /**
     * Destroys the cache, freeing memory and removing any created artifacts.
     */
    public function clearCache(): void
    {
        $this->inMemoryCache = [];
        $this->numBytesInMemory = 0;
        $this->isCacheClosed = false;
        $this->overflowCache?->clearCache();
        $this->overflowCache = null;
    }
}
