<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX;

use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\Common\XMLProcessor;
use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\Reader\Wrapper\XMLReader;

use function ltrim;

/**
 * @internal
 */
final class SheetMergeCellsReader
{
    public const string XML_NODE_MERGE_CELL = 'mergeCell';
    public const string XML_ATTRIBUTE_REF = 'ref';

    /**
     * Maximum number of merged cells in a file, all its sheets included.
     */
    public const int MAX_MERGE_CELLS = 500000;

    /**
     * Maximum length of the reference of merged cells, in bytes. The longest one is "XFD1048576:XFD1048576".
     */
    public const int MAX_BYTES_PER_REF = 64;

    /** @var list<string> Merged cells list */
    private array $mergeCells = [];

    /**
     * @param string       $filePath             Path of the XLSX file being read
     * @param string       $sheetDataXMLFilePath Path of the sheet data XML file as in [Content_Types].xml
     * @param XMLProcessor $xmlProcessor         Helper to process XML files
     * @param int          $numMergeCells        Number of merged cells already read from the other sheets
     *
     * @throws IOException            If the sheet data XML file cannot be opened
     * @throws XMLProcessingException If there are too many merged cells, or a reference is too long
     */
    public function __construct(
        string $filePath,
        string $sheetDataXMLFilePath,
        XMLReader $xmlReader,
        XMLProcessor $xmlProcessor,
        private readonly int $numMergeCells = 0,
    ) {
        $sheetDataXMLFilePath = ltrim($sheetDataXMLFilePath, '/');

        // Register all callbacks to process different nodes when reading the XML file
        $xmlProcessor->registerCallback(self::XML_NODE_MERGE_CELL, XMLProcessor::NODE_TYPE_START, [$this, 'processMergeCellsStartingNode']);
        $xmlReader->close();

        if (false === $xmlReader->openFileInZip($filePath, $sheetDataXMLFilePath)) {
            throw new IOException("Could not open \"{$sheetDataXMLFilePath}\".");
        }

        // Now read the entire header of the sheet, until we reach the <sheetData> element
        $xmlProcessor->readUntilStopped();
        $xmlReader->close();
    }

    /**
     * @return list<string>
     */
    public function getMergeCells(): array
    {
        return $this->mergeCells;
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<mergeCells>" starting node
     *
     * @return int A return code that indicates what action should the processor take next
     */
    private function processMergeCellsStartingNode(XMLReader $xmlReader): int
    {
        $ref = $xmlReader->getAttribute(self::XML_ATTRIBUTE_REF);
        \assert(null !== $ref);

        if (\strlen($ref) > self::MAX_BYTES_PER_REF) {
            throw new XMLProcessingException(\sprintf('The reference of merged cells is too long: the limit is %d bytes.', self::MAX_BYTES_PER_REF));
        }

        if ($this->numMergeCells + \count($this->mergeCells) >= self::MAX_MERGE_CELLS) {
            throw new XMLProcessingException(\sprintf('The file has too many merged cells: the limit is %d.', self::MAX_MERGE_CELLS));
        }

        $this->mergeCells[] = $ref;

        return XMLProcessor::PROCESSING_CONTINUE;
    }
}
