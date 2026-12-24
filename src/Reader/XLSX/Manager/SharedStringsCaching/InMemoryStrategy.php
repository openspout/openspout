<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager\SharedStringsCaching;

use OpenSpout\Reader\Exception\SharedStringNotFoundException;

/**
 * This class implements the in-memory caching strategy for shared strings.
 * This strategy is used when the number of unique strings is low, compared to the memory available.
 * That number is declared by the file, which can contain many more strings: the ones that
 * don't fit in the maximum number of strings to keep in memory are cached in temporary files.
 *
 * @internal
 */
final class InMemoryStrategy implements CachingStrategyInterface
{
    /** @var array<int, string> Array used to cache the shared strings */
    private array $inMemoryCache = [];

    /** @var bool Whether the cache has been closed */
    private bool $isCacheClosed = false;

    /** @var null|FileBasedStrategy Cache of the strings exceeding the maximum number of strings to keep in memory */
    private ?FileBasedStrategy $overflowCache = null;

    /**
     * @param int    $maxNumStringsInMemory    Maximum number of strings that can be kept in memory
     * @param string $tempFolder               Temporary folder where the exceeding strings will be stored, if any
     * @param int    $maxNumStringsPerTempFile Maximum number of strings that can be stored in one temp file
     */
    public function __construct(
        private readonly int $maxNumStringsInMemory,
        private readonly string $tempFolder,
        private readonly int $maxNumStringsPerTempFile,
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

        if ($sharedStringIndex < $this->maxNumStringsInMemory) {
            $this->inMemoryCache[$sharedStringIndex] = $sharedString;

            return;
        }

        $this->overflowCache ??= new FileBasedStrategy($this->tempFolder, $this->maxNumStringsPerTempFile);
        $this->overflowCache->addStringForIndex($sharedString, $sharedStringIndex - $this->maxNumStringsInMemory);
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
        if (null !== $this->overflowCache && $sharedStringIndex >= $this->maxNumStringsInMemory) {
            return $this->overflowCache->getStringAtIndex($sharedStringIndex - $this->maxNumStringsInMemory);
        }

        return $this->inMemoryCache[$sharedStringIndex]
            ?? throw new SharedStringNotFoundException("Shared string not found for index: {$sharedStringIndex}");
    }

    /**
     * Destroys the cache, freeing memory and removing any created artifacts.
     */
    public function clearCache(): void
    {
        $this->inMemoryCache = [];
        $this->isCacheClosed = false;
        $this->overflowCache?->clearCache();
        $this->overflowCache = null;
    }
}
