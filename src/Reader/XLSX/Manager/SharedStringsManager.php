<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager;

use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\Exception\SharedStringNotFoundException;
use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\Reader\Wrapper\XMLReader;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactoryInterface;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyInterface;
use OpenSpout\Reader\XLSX\Options;

/**
 * @internal
 */
final class SharedStringsManager
{
    /**
     * Definition of XML nodes names used to parse data.
     */
    public const string XML_NODE_SST = 'sst';
    public const string XML_NODE_SI = 'si';
    public const string XML_NODE_R = 'r';
    public const string XML_NODE_T = 't';

    /**
     * Definition of XML attributes used to parse data.
     */
    public const string XML_ATTRIBUTE_COUNT = 'count';
    public const string XML_ATTRIBUTE_UNIQUE_COUNT = 'uniqueCount';
    public const string XML_ATTRIBUTE_XML_SPACE = 'xml:space';
    public const string XML_ATTRIBUTE_VALUE_PRESERVE = 'preserve';

    /**
     * Maximum length of a shared string, in bytes. Excel does not allow more than 32,767 characters per cell,
     * which take less than 230 KB even if all of them are escaped (e.g. "_x0041_").
     */
    public const int MAX_BYTES_PER_SHARED_STRING = 1024 * 1024;

    /** @var string Path of the XLSX file being read */
    private readonly string $filePath;

    private readonly Options $options;

    /** @var WorkbookRelationshipsManager Helps to retrieve workbook relationships */
    private readonly WorkbookRelationshipsManager $workbookRelationshipsManager;

    /** @var CachingStrategyFactoryInterface Factory to create shared strings caching strategies */
    private readonly CachingStrategyFactoryInterface $cachingStrategyFactory;

    /** @var CachingStrategyInterface The best caching strategy for storing shared strings */
    private CachingStrategyInterface $cachingStrategy;

    public function __construct(
        string $filePath,
        Options $options,
        WorkbookRelationshipsManager $workbookRelationshipsManager,
        CachingStrategyFactoryInterface $cachingStrategyFactory
    ) {
        $this->filePath = $filePath;
        $this->options = $options;
        $this->workbookRelationshipsManager = $workbookRelationshipsManager;
        $this->cachingStrategyFactory = $cachingStrategyFactory;
    }

    /**
     * Returns whether the XLSX file contains a shared strings XML file.
     */
    public function hasSharedStrings(): bool
    {
        return $this->workbookRelationshipsManager->hasSharedStringsXMLFile();
    }

    /**
     * Builds an in-memory array containing all the shared strings of the sheet.
     * All the strings are stored in an XML file, located at 'xl/sharedStrings.xml'.
     * It is then accessed by the sheet data, via the string index in the built table.
     *
     * More documentation available here: http://msdn.microsoft.com/en-us/library/office/gg278314.aspx
     *
     * The XML file can be huge with sheets containing a lot of data. That is why
     * we need to use an XML reader that provides streaming like the XMLReader library.
     *
     * @throws IOException If shared strings XML file can't be read
     */
    public function extractSharedStrings(): void
    {
        $sharedStringsXMLFilePath = $this->workbookRelationshipsManager->getSharedStringsXMLFilePath();
        $xmlReader = new XMLReader();
        $sharedStringIndex = 0;

        if (false === $xmlReader->openFileInZip($this->filePath, $sharedStringsXMLFilePath)) {
            throw new IOException('Could not open "'.$sharedStringsXMLFilePath.'".');
        }

        try {
            $sharedStringsUniqueCount = $this->getSharedStringsUniqueCount($xmlReader);
            $this->cachingStrategy = $this->getBestSharedStringsCachingStrategy($sharedStringsUniqueCount);

            $xmlReader->readUntilNodeFound(self::XML_NODE_SI);

            while (self::XML_NODE_SI === $xmlReader->getCurrentNodeName()) {
                $this->processSharedStringsItem($xmlReader, $sharedStringIndex);
                ++$sharedStringIndex;

                // jump to the next '<si>' tag
                if (!$xmlReader->next(self::XML_NODE_SI)) {
                    // The end of the file leaves the reader on no node. Otherwise, the reader stopped
                    // without reporting any error (e.g. libxml2 >= 2.15 after a parse error):
                    // it stays on the current '<si>' tag, which would loop forever.
                    if (XMLReader::NONE !== $xmlReader->nodeType) {
                        throw new XMLProcessingException('Unexpected end of the XML document');
                    }

                    break;
                }
            }

            $this->cachingStrategy->closeCache();
        } catch (XMLProcessingException $exception) {
            // Remove what was cached so far (e.g. temp files): the reader will not be opened, so it will not be closed
            $this->cleanup();

            throw new IOException("The sharedStrings.xml file is invalid and cannot be read. [{$exception->getMessage()}]", previous: $exception);
        } finally {
            $xmlReader->close();
        }
    }

    /**
     * Returns the shared string at the given index, using the previously chosen caching strategy.
     *
     * @param int $sharedStringIndex Index of the shared string in the sharedStrings.xml file
     *
     * @return string The shared string at the given index
     *
     * @throws SharedStringNotFoundException If no shared string found for the given index
     */
    public function getStringAtIndex(int $sharedStringIndex): string
    {
        return $this->cachingStrategy->getStringAtIndex($sharedStringIndex);
    }

    /**
     * Destroys the cache, freeing memory and removing any created artifacts.
     */
    public function cleanup(): void
    {
        if (isset($this->cachingStrategy)) {
            $this->cachingStrategy->clearCache();
        }
    }

    /**
     * Returns the shared strings unique count, as specified in <sst> tag.
     *
     * @param XMLReader $xmlReader XMLReader instance
     *
     * @return null|int Number of unique shared strings in the sharedStrings.xml file
     *
     * @throws IOException If sharedStrings.xml is invalid and can't be read
     */
    private function getSharedStringsUniqueCount(XMLReader $xmlReader): ?int
    {
        $xmlReader->next(self::XML_NODE_SST);

        // Iterate over the "sst" elements to get the actual "sst ELEMENT" (skips any DOCTYPE)
        while (self::XML_NODE_SST === $xmlReader->getCurrentNodeName() && XMLReader::ELEMENT !== $xmlReader->nodeType) {
            $xmlReader->read();
        }

        $uniqueCount = $xmlReader->getAttribute(self::XML_ATTRIBUTE_UNIQUE_COUNT);

        // some software do not add the "uniqueCount" attribute but only use the "count" one
        // @see https://github.com/box/spout/issues/254
        if (null === $uniqueCount) {
            $uniqueCount = $xmlReader->getAttribute(self::XML_ATTRIBUTE_COUNT);
        }

        return (null !== $uniqueCount) ? (int) $uniqueCount : null;
    }

    /**
     * Returns the best shared strings caching strategy.
     *
     * @param null|int $sharedStringsUniqueCount Number of unique shared strings (NULL if unknown)
     */
    private function getBestSharedStringsCachingStrategy(?int $sharedStringsUniqueCount): CachingStrategyInterface
    {
        return $this->cachingStrategyFactory
            ->createBestCachingStrategy($sharedStringsUniqueCount, $this->options->tempFolder)
        ;
    }

    /**
     * Processes the shared strings item XML node which the given XML reader is positioned on.
     * Once done, the XML reader is positioned on the end of that node.
     *
     * The nodes are read one by one, instead of expanding the item to a DOM element: an item can hold any number of them,
     * and the memory taken by the DOM is not subject to PHP's "memory_limit".
     *
     * @param XMLReader $xmlReader         XML Reader positioned on a "<si>" node
     * @param int       $sharedStringIndex Index of the processed shared strings item
     *
     * @throws XMLProcessingException If the item is malformed or too long
     */
    private function processSharedStringsItem(XMLReader $xmlReader, int $sharedStringIndex): void
    {
        $sharedStringValue = '';
        $itemDepth = $xmlReader->depth;

        /** @var array<int, string> $tagNames Names of the current node's ancestors, by depth */
        $tagNames = [$itemDepth => self::XML_NODE_SI];

        $hasNodes = !$xmlReader->isEmptyElement;
        while ($hasNodes && $xmlReader->readNextDescendantElement($itemDepth)) {
            $depth = $xmlReader->depth;
            $tagName = $xmlReader->getCurrentNodeName();
            $tagNames[$depth] = $tagName;

            if (self::XML_NODE_T === $tagName && $this->shouldExtractTextNodeValue($tagNames[$depth - 1])) {
                $shouldPreserveWhitespace = $this->shouldPreserveWhitespace($xmlReader);
                $textNodeValue = $xmlReader->readText(self::MAX_BYTES_PER_SHARED_STRING - \strlen($sharedStringValue));

                $sharedStringValue .= $shouldPreserveWhitespace
                    ? $textNodeValue
                    : trim($textNodeValue);
            }
        }

        $this->cachingStrategy->addStringForIndex($sharedStringValue, $sharedStringIndex);
    }

    /**
     * Not all text nodes' values must be extracted.
     * Some text nodes are part of a node describing the pronunciation for instance.
     * We'll only consider the nodes whose parents are "<si>" or "<r>".
     *
     * @param string $parentTagName Name of the parent of the text node to check
     *
     * @return bool Whether the given text node's value must be extracted
     */
    private function shouldExtractTextNodeValue(string $parentTagName): bool
    {
        return self::XML_NODE_SI === $parentTagName || self::XML_NODE_R === $parentTagName;
    }

    /**
     * If the text node has the attribute 'xml:space="preserve"', then preserve whitespace.
     *
     * @param XMLReader $xmlReader XML Reader positioned on the text node (<t>) whose whitespace may be preserved
     *
     * @return bool Whether whitespace should be preserved
     */
    private function shouldPreserveWhitespace(XMLReader $xmlReader): bool
    {
        $spaceValue = $xmlReader->getAttribute(self::XML_ATTRIBUTE_XML_SPACE);

        return self::XML_ATTRIBUTE_VALUE_PRESERVE === $spaceValue;
    }
}
