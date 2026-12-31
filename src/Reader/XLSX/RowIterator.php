<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\InvalidArgumentException;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\Common\Manager\RowManager;
use OpenSpout\Reader\Common\XMLProcessor;
use OpenSpout\Reader\Exception\SharedStringNotFoundException;
use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\Reader\RowIteratorInterface;
use OpenSpout\Reader\Wrapper\XMLReader;
use OpenSpout\Reader\XLSX\Helper\CellHelper;
use OpenSpout\Reader\XLSX\Helper\CellValueFormatter;
use OpenSpout\Reader\XLSX\Manager\SharedStringsManager;

final class RowIterator implements RowIteratorInterface
{
    public const int MAX_COLUMNS_EXCEL = 16384;
    public const int MAX_ROWS_EXCEL = 1048576;

    /**
     * Maximum length of the texts of a cell (value, formula and inline string), in bytes.
     *
     * @see SharedStringsManager::MAX_BYTES_PER_SHARED_STRING
     */
    public const int MAX_BYTES_PER_CELL = SharedStringsManager::MAX_BYTES_PER_SHARED_STRING;

    /**
     * Definition of XML nodes names used to parse data.
     */
    public const string XML_NODE_DIMENSION = 'dimension';
    public const string XML_NODE_WORKSHEET = 'worksheet';
    public const string XML_NODE_ROW = 'row';
    public const string XML_NODE_CELL = 'c';

    /**
     * Definition of XML attributes used to parse data.
     */
    public const string XML_ATTRIBUTE_REF = 'ref';
    public const string XML_ATTRIBUTE_SPANS = 'spans';
    public const string XML_ATTRIBUTE_ROW_INDEX = 'r';
    public const string XML_ATTRIBUTE_CELL_INDEX = 'r';
    public const string XML_ATTRIBUTE_HIDDEN = 'hidden';
    public const string XML_ATTRIBUTE_COLLAPSED = 'collapsed';
    public const string XML_ATTRIBUTE_OUTLINE_LEVEL = 'outlineLevel';

    /** @var string Path of the XLSX file being read */
    private readonly string $filePath;

    /** @var string Path of the sheet data XML file as in [Content_Types].xml */
    private readonly string $sheetDataXMLFilePath;

    /** @var XMLReader The XMLReader object that will help read sheet's XML data */
    private readonly XMLReader $xmlReader;

    /** @var XMLProcessor Helper Object to process XML nodes */
    private readonly XMLProcessor $xmlProcessor;

    /** @var CellValueFormatter Helper to format cell values */
    private readonly CellValueFormatter $cellValueFormatter;

    /** @var RowManager Manages rows */
    private readonly RowManager $rowManager;

    /**
     * TODO: This variable can be deleted when row indices get preserved.
     *
     * @var int Number of read rows
     */
    private int $numReadRows = 0;

    /** @var Row Contains the row currently processed */
    private Row $currentlyProcessedRow;

    /**
     * Cells of the row currently processed: the Row is built from them only once the row ends,
     * as rebuilding it for every cell would make reading a row quadratic in its number of cells.
     *
     * @var array<int, Cell>
     */
    private array $currentlyProcessedCells = [];

    /** @var null|Row Buffer used to store the current row, while checking if there are more rows to read */
    private ?Row $rowBuffer = null;

    /** @var bool Indicates whether all rows have been read */
    private bool $hasReachedEndOfFile = false;

    /** @var int The number of columns the sheet has (0 meaning undefined) */
    private int $numColumns = 0;

    /** @var bool Whether empty rows should be returned or skipped */
    private readonly bool $shouldPreserveEmptyRows;

    /** @var int Last row index processed (one-based) */
    private int $lastRowIndexProcessed = 0;

    /** @var int Row index to be processed next (one-based) */
    private int $nextRowIndexToBeProcessed = 0;

    /** @var int Last column index processed (zero-based) */
    private int $lastColumnIndexProcessed = -1;

    /**
     * @param string             $filePath                Path of the XLSX file being read
     * @param string             $sheetDataXMLFilePath    Path of the sheet data XML file as in [Content_Types].xml
     * @param bool               $shouldPreserveEmptyRows Whether empty rows should be preserved
     * @param XMLReader          $xmlReader               XML Reader
     * @param XMLProcessor       $xmlProcessor            Helper to process XML files
     * @param CellValueFormatter $cellValueFormatter      Helper to format cell values
     * @param RowManager         $rowManager              Manages rows
     */
    public function __construct(
        string $filePath,
        string $sheetDataXMLFilePath,
        bool $shouldPreserveEmptyRows,
        XMLReader $xmlReader,
        XMLProcessor $xmlProcessor,
        CellValueFormatter $cellValueFormatter,
        RowManager $rowManager
    ) {
        $this->filePath = $filePath;
        $this->sheetDataXMLFilePath = $this->normalizeSheetDataXMLFilePath($sheetDataXMLFilePath);
        $this->shouldPreserveEmptyRows = $shouldPreserveEmptyRows;
        $this->xmlReader = $xmlReader;
        $this->cellValueFormatter = $cellValueFormatter;
        $this->rowManager = $rowManager;

        // Register all callbacks to process different nodes when reading the XML file
        $this->xmlProcessor = $xmlProcessor;
        $this->xmlProcessor->registerCallback(self::XML_NODE_DIMENSION, XMLProcessor::NODE_TYPE_START, [$this, 'processDimensionStartingNode']);
        $this->xmlProcessor->registerCallback(self::XML_NODE_ROW, XMLProcessor::NODE_TYPE_START, [$this, 'processRowStartingNode']);
        $this->xmlProcessor->registerCallback(self::XML_NODE_CELL, XMLProcessor::NODE_TYPE_START, [$this, 'processCellStartingNode']);
        $this->xmlProcessor->registerCallback(self::XML_NODE_ROW, XMLProcessor::NODE_TYPE_END, [$this, 'processRowEndingNode']);
        $this->xmlProcessor->registerCallback(self::XML_NODE_WORKSHEET, XMLProcessor::NODE_TYPE_END, [$this, 'processWorksheetEndingNode']);
    }

    /**
     * Rewind the Iterator to the first element.
     * Initializes the XMLReader object that reads the associated sheet data.
     * The XMLReader is configured to be safe from billion laughs attack.
     *
     * @see http://php.net/manual/en/iterator.rewind.php
     *
     * @throws IOException If the sheet data XML cannot be read
     */
    public function rewind(): void
    {
        $this->xmlReader->close();

        if (false === $this->xmlReader->openFileInZip($this->filePath, $this->sheetDataXMLFilePath)) {
            throw new IOException("Could not open \"{$this->sheetDataXMLFilePath}\".");
        }

        $this->numReadRows = 0;
        $this->lastRowIndexProcessed = 0;
        $this->nextRowIndexToBeProcessed = 0;
        $this->rowBuffer = null;
        $this->hasReachedEndOfFile = false;
        $this->numColumns = 0;

        $this->next();
    }

    /**
     * Checks if current position is valid.
     *
     * @see http://php.net/manual/en/iterator.valid.php
     */
    public function valid(): bool
    {
        $valid = !$this->hasReachedEndOfFile;
        if (!$valid) {
            $this->xmlReader->close();
        }

        return $valid;
    }

    /**
     * Move forward to next element. Reads data describing the next unprocessed row.
     *
     * @see http://php.net/manual/en/iterator.next.php
     *
     * @throws SharedStringNotFoundException If a shared string was not found
     * @throws IOException                   If unable to read the sheet data XML
     */
    public function next(): void
    {
        ++$this->nextRowIndexToBeProcessed;

        if ($this->doesNeedDataForNextRowToBeProcessed()) {
            $this->readDataForNextRow();
        }
    }

    /**
     * Return the current element, either an empty row or from the buffer.
     *
     * @see http://php.net/manual/en/iterator.current.php
     */
    public function current(): Row
    {
        $rowToBeProcessed = $this->rowBuffer;

        if ($this->shouldPreserveEmptyRows) {
            // when we need to preserve empty rows, we will either return
            // an empty row or the last row read. This depends whether the
            // index of last row that was read matches the index of the last
            // row whose value should be returned.
            if ($this->lastRowIndexProcessed !== $this->nextRowIndexToBeProcessed) {
                // return empty row if mismatch between last processed row
                // and the row that needs to be returned
                $rowToBeProcessed = new Row([]);
            }
        }

        \assert(null !== $rowToBeProcessed);

        return $rowToBeProcessed;
    }

    /**
     * Return the key of the current element. Here, the row index.
     *
     * @see http://php.net/manual/en/iterator.key.php
     */
    public function key(): int
    {
        // TODO: This should return $this->nextRowIndexToBeProcessed
        //       but to avoid a breaking change, the return value for
        //       this function has been kept as the number of rows read.
        return $this->shouldPreserveEmptyRows
                ? $this->nextRowIndexToBeProcessed
                : $this->numReadRows;
    }

    /**
     * @param string $sheetDataXMLFilePath Path of the sheet data XML file as in [Content_Types].xml
     *
     * @return string path of the XML file containing the sheet data,
     *                without the leading slash
     */
    private function normalizeSheetDataXMLFilePath(string $sheetDataXMLFilePath): string
    {
        return ltrim($sheetDataXMLFilePath, '/');
    }

    /**
     * Returns whether we need data for the next row to be processed.
     * We don't need to read data if:
     *   we have already read at least one row
     *     AND
     *   we need to preserve empty rows
     *     AND
     *   the last row that was read is not the row that need to be processed
     *   (i.e. if we need to return empty rows).
     *
     * @return bool whether we need data for the next row to be processed
     */
    private function doesNeedDataForNextRowToBeProcessed(): bool
    {
        $hasReadAtLeastOneRow = (0 !== $this->lastRowIndexProcessed);

        return
            !$hasReadAtLeastOneRow
            || !$this->shouldPreserveEmptyRows
            || $this->lastRowIndexProcessed < $this->nextRowIndexToBeProcessed;
    }

    /**
     * @throws SharedStringNotFoundException If a shared string was not found
     * @throws IOException                   If unable to read the sheet data XML
     */
    private function readDataForNextRow(): void
    {
        $this->currentlyProcessedRow = new Row([]);

        $wasStoppedByCallback = $this->xmlProcessor->readUntilStopped();

        // The XML reader may stop without error before the closing tag is found
        // (e.g. libxml2 >= 2.15 after refusing to expand entities exceeding the amplification limit).
        // Without this, the iterator would yield empty rows forever.
        if (!$wasStoppedByCallback) {
            $this->hasReachedEndOfFile = true;
        }

        $this->rowBuffer = $this->currentlyProcessedRow;
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<dimension>" starting node
     *
     * @return int A return code that indicates what action should the processor take next
     */
    private function processDimensionStartingNode(XMLReader $xmlReader): int
    {
        // Read dimensions of the sheet
        $dimensionRef = $xmlReader->getAttribute(self::XML_ATTRIBUTE_REF); // returns 'A1:M13' for instance (or 'A1' for empty sheet)
        \assert(null !== $dimensionRef);
        if (1 === preg_match('/[A-Z]+\d+:([A-Z]+\d+)/', $dimensionRef, $matches)) {
            $this->numColumns = CellHelper::getColumnIndexFromCellIndex($matches[1]) + 1;
        }

        return XMLProcessor::PROCESSING_CONTINUE;
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<row>" starting node
     *
     * @return int A return code that indicates what action should the processor take next
     */
    private function processRowStartingNode(XMLReader $xmlReader): int
    {
        // Reset index of the last processed column
        $this->lastColumnIndexProcessed = -1;

        // Mark the last processed row as the one currently being read
        $this->lastRowIndexProcessed = $this->getRowIndex($xmlReader);

        $this->currentlyProcessedRow = new Row(
            [],
            outlineLevel: $this->getOutlineLevel($xmlReader),
            hidden: filter_var($xmlReader->getAttribute(self::XML_ATTRIBUTE_HIDDEN), FILTER_VALIDATE_BOOLEAN),
            collapsed: filter_var($xmlReader->getAttribute(self::XML_ATTRIBUTE_COLLAPSED), FILTER_VALIDATE_BOOLEAN),
        );

        // Read spans info if present
        $numberOfColumnsForRow = $this->numColumns;
        $spans = $xmlReader->getAttribute(self::XML_ATTRIBUTE_SPANS); // returns '1:5' for instance
        if (0 === $this->numColumns && null !== $spans && '' !== $spans) {
            [, $numberOfColumnsForRow] = explode(':', $spans);

            // The spans come from the file and can't be trusted: a tiny file could otherwise exhaust the memory
            $numberOfColumnsForRow = max(0, min((int) $numberOfColumnsForRow, self::MAX_COLUMNS_EXCEL));
        }

        $this->currentlyProcessedCells = array_fill(0, $numberOfColumnsForRow, Cell::fromValue(''));

        return XMLProcessor::PROCESSING_CONTINUE;
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<cell>" starting node
     *
     * @return int A return code that indicates what action should the processor take next
     */
    private function processCellStartingNode(XMLReader $xmlReader): int
    {
        $currentColumnIndex = $this->getColumnIndex($xmlReader);

        // A self-closing cell has no value
        if ($xmlReader->isEmptyElement) {
            $cell = Cell::fromValue('');
        } else {
            $cell = $this->readCell($xmlReader);
        }

        $this->currentlyProcessedCells[$currentColumnIndex] = $cell;
        $this->lastColumnIndexProcessed = $currentColumnIndex;

        return XMLProcessor::PROCESSING_CONTINUE;
    }

    /**
     * Reads the cell which the given XML reader is positioned on.
     * Once done, the XML reader is positioned on the end of that cell.
     *
     * The nodes are read one by one, instead of expanding the cell to a DOM element: a cell can hold any number of them,
     * and the memory taken by the DOM is not subject to PHP's "memory_limit".
     *
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<c>" starting node that is not self-closing
     *
     * @throws XMLProcessingException If the cell is malformed or its text is too long
     */
    private function readCell(XMLReader $xmlReader): Cell
    {
        $cellDepth = $xmlReader->depth;
        $cellType = (string) $xmlReader->getAttribute(CellValueFormatter::XML_ATTRIBUTE_TYPE);
        $cellStyleId = (int) $xmlReader->getAttribute(CellValueFormatter::XML_ATTRIBUTE_STYLE_ID);
        $isInlineString = CellValueFormatter::CELL_TYPE_INLINE_STRING === $cellType;

        $value = null;
        $formula = null;
        $inlineStrings = [];
        $numBytesLeft = self::MAX_BYTES_PER_CELL;

        /** @var array<int, string> $tagNames Names of the current node's ancestors, by depth */
        $tagNames = [$cellDepth => self::XML_NODE_CELL];

        while ($xmlReader->readNextDescendantElement($cellDepth)) {
            $depth = $xmlReader->depth;
            $tagName = $xmlReader->getCurrentNodeName();
            $tagNames[$depth] = $tagName;

            // Only the first value and the first formula count
            if (CellValueFormatter::XML_NODE_VALUE === $tagName && null === $value) {
                $value = $text = $xmlReader->readText($numBytesLeft);
            } elseif (CellValueFormatter::XML_NODE_FORMULA === $tagName && null === $formula) {
                $formula = $text = $xmlReader->readText($numBytesLeft);
            } elseif ($isInlineString
                && CellValueFormatter::XML_NODE_INLINE_STRING_VALUE === $tagName
                && CellValueFormatter::isInlineStringParent($tagNames[$depth - 1])
            ) {
                $text = $xmlReader->readText($numBytesLeft);
                // There can be any number of empty texts
                if ('' !== $text) {
                    $inlineStrings[] = $text;
                }
            } else {
                continue;
            }

            $numBytesLeft -= \strlen($text);
        }

        return $this->cellValueFormatter->formatCell($cellType, $cellStyleId, $value, $formula, $inlineStrings);
    }

    /**
     * @return int A return code that indicates what action should the processor take next
     */
    private function processRowEndingNode(): int
    {
        $this->currentlyProcessedRow = $this->currentlyProcessedRow->withCells($this->currentlyProcessedCells);

        // if the fetched row is empty and we don't want to preserve it..,
        if (!$this->shouldPreserveEmptyRows && $this->currentlyProcessedRow->isEmpty()) {
            // ... skip it
            return XMLProcessor::PROCESSING_CONTINUE;
        }

        ++$this->numReadRows;

        // If needed, we fill the empty cells. The dimension comes from the file and can be too small.
        if ($this->lastColumnIndexProcessed >= $this->numColumns) {
            $this->currentlyProcessedRow = $this->rowManager->fillMissingIndexesWithEmptyCells($this->currentlyProcessedRow);
        }

        // at this point, we have all the data we need for the row
        // so that we can populate the buffer
        return XMLProcessor::PROCESSING_STOP;
    }

    /**
     * @return int A return code that indicates what action should the processor take next
     */
    private function processWorksheetEndingNode(): int
    {
        // The closing "</worksheet>" marks the end of the file
        $this->hasReachedEndOfFile = true;

        return XMLProcessor::PROCESSING_STOP;
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<row>" node
     *
     * @return int Row index
     *
     * @throws InvalidArgumentException When the given cell index is invalid
     */
    private function getRowIndex(XMLReader $xmlReader): int
    {
        // Get "r" attribute if present (from something like <row r="3"...>
        $currentRowIndex = $xmlReader->getAttribute(self::XML_ATTRIBUTE_ROW_INDEX);

        // The index comes from the file and can't be trusted: when preserving empty rows, a tiny file
        // could otherwise make us return billions of them. An index past the last row that Excel supports
        // is handled as a missing one, so that the rows actually present in the file are still all returned.
        return (null !== $currentRowIndex && (int) $currentRowIndex <= self::MAX_ROWS_EXCEL)
                ? (int) $currentRowIndex
                : $this->lastRowIndexProcessed + 1;
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<row>" node
     *
     * @return int<0, 7>
     */
    private function getOutlineLevel(XMLReader $xmlReader): int
    {
        // The level comes from the file and can't be trusted: a Row refuses those that Excel does not support
        return max(0, min((int) $xmlReader->getAttribute(self::XML_ATTRIBUTE_OUTLINE_LEVEL), Row::MAX_OUTLINE_LEVEL));
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<c>" node
     *
     * @return int Column index
     *
     * @throws InvalidArgumentException When the given cell index is invalid
     */
    private function getColumnIndex(XMLReader $xmlReader): int
    {
        // Get "r" attribute if present (from something like <c r="A1"...>
        $currentCellIndex = $xmlReader->getAttribute(self::XML_ATTRIBUTE_CELL_INDEX);

        return (null !== $currentCellIndex)
                ? CellHelper::getColumnIndexFromCellIndex($currentCellIndex)
                : $this->lastColumnIndexProcessed + 1;
    }
}
