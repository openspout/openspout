<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager;

use OpenSpout\Common\Helper\Escaper\XLSX;
use OpenSpout\Reader\Common\Manager\RowManager;
use OpenSpout\Reader\Common\XMLProcessor;
use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\Reader\Wrapper\SharedZipArchive;
use OpenSpout\Reader\Wrapper\XMLReader;
use OpenSpout\Reader\XLSX\Helper\CellValueFormatter;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\RowIterator;
use OpenSpout\Reader\XLSX\Sheet;
use OpenSpout\Reader\XLSX\SheetHeaderReader;
use OpenSpout\Reader\XLSX\SheetMergeCellsReader;

/**
 * @internal
 */
final class SheetManager
{
    /**
     * Paths of XML files relative to the XLSX file root.
     */
    public const string WORKBOOK_XML_RELS_FILE_PATH = 'xl/_rels/workbook.xml.rels';
    public const string WORKBOOK_XML_FILE_PATH = 'xl/workbook.xml';

    /**
     * Definition of XML node names used to parse data.
     */
    public const string XML_NODE_WORKBOOK_PROPERTIES = 'workbookPr';
    public const string XML_NODE_WORKBOOK_VIEW = 'workbookView';
    public const string XML_NODE_SHEET = 'sheet';
    public const string XML_NODE_SHEETS = 'sheets';
    public const string XML_NODE_RELATIONSHIP = 'Relationship';

    /**
     * Definition of XML attributes used to parse data.
     */
    public const string XML_ATTRIBUTE_DATE_1904 = 'date1904';
    public const string XML_ATTRIBUTE_ACTIVE_TAB = 'activeTab';
    public const string XML_ATTRIBUTE_R_ID = 'r:id';
    public const string XML_ATTRIBUTE_NAME = 'name';
    public const string XML_ATTRIBUTE_STATE = 'state';
    public const string XML_ATTRIBUTE_ID = 'Id';
    public const string XML_ATTRIBUTE_TARGET = 'Target';

    /**
     * State value to represent a hidden sheet.
     */
    public const string SHEET_STATE_HIDDEN = 'hidden';
    public const string SHEET_STATE_VERY_HIDDEN = 'veryHidden';

    /**
     * Maximum number of sheets in a file. Excel has no fixed limit, LibreOffice allows 10,000 sheets.
     */
    public const int MAX_SHEETS = 10000;

    /**
     * Maximum length of the name of a sheet, of its ID and of its path, in bytes.
     * It is way more than the 31 characters that Excel allows for a name.
     */
    public const int MAX_BYTES_PER_SHEET_ATTRIBUTE = 1024;

    /** @var string Path of the XLSX file being read */
    private readonly string $filePath;

    private Options $options;

    /** @var SharedStringsManager Manages shared strings */
    private readonly SharedStringsManager $sharedStringsManager;

    /** @var XLSX Used to unescape XML data */
    private readonly XLSX $escaper;

    /** @var list<array{id: string, name: string, isVisible: bool}> Attributes of the "<sheet>" nodes */
    private array $sheetNodes;

    /** @var StyleManager Manages styles, which all the sheets share */
    private StyleManager $styleManager;

    /** @var array<string, SheetHeaderReader> Header readers, by path of the sheet data XML file */
    private array $sheetHeaderReaders = [];

    /** @var array<string, list<string>> Merged cells, by path of the sheet data XML file */
    private array $mergeCells = [];

    /** @var int Number of merged cells read so far, in all the sheet data XML files */
    private int $numMergeCells = 0;

    /** @var int Index of the active sheet (0 by default) */
    private int $activeSheetIndex;

    public function __construct(
        string $filePath,
        Options $options,
        SharedStringsManager $sharedStringsManager,
        XLSX $escaper,
        private readonly SharedZipArchive $sharedZipArchive
    ) {
        $this->filePath = $filePath;
        $this->options = $options;
        $this->sharedStringsManager = $sharedStringsManager;
        $this->escaper = $escaper;
    }

    /**
     * Returns the sheets metadata of the file located at the previously given file path.
     * The paths to the sheets' data are read from the [Content_Types].xml file.
     *
     * @return Sheet[] Sheets within the XLSX file
     *
     * @throws XMLProcessingException If there are too many sheets or merged cells, or the name, the ID or the path of a sheet is too long
     */
    public function getSheets(): array
    {
        $this->sheetNodes = [];
        $this->activeSheetIndex = 0; // By default, the first sheet is active

        $xmlReader = new XMLReader($this->sharedZipArchive);
        $xmlProcessor = new XMLProcessor($xmlReader);

        $xmlProcessor->registerCallback(self::XML_NODE_WORKBOOK_PROPERTIES, XMLProcessor::NODE_TYPE_START, [$this, 'processWorkbookPropertiesStartingNode']);
        $xmlProcessor->registerCallback(self::XML_NODE_WORKBOOK_VIEW, XMLProcessor::NODE_TYPE_START, [$this, 'processWorkbookViewStartingNode']);
        $xmlProcessor->registerCallback(self::XML_NODE_SHEET, XMLProcessor::NODE_TYPE_START, [$this, 'processSheetStartingNode']);
        $xmlProcessor->registerCallback(self::XML_NODE_SHEETS, XMLProcessor::NODE_TYPE_END, [$this, 'processSheetsEndingNode']);

        if ($xmlReader->openFileInZip($this->filePath, self::WORKBOOK_XML_FILE_PATH)) {
            $xmlProcessor->readUntilStopped();
            $xmlReader->close();
        }

        return $this->createSheets();
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<workbookPr>" starting node
     *
     * @return int A return code that indicates what action should the processor take next
     */
    private function processWorkbookPropertiesStartingNode(XMLReader $xmlReader): int
    {
        // Using "filter_var($x, FILTER_VALIDATE_BOOLEAN)" here because the value of the "date1904" attribute
        // may be the string "false", that is not mapped to the boolean "false" by default...
        $shouldUse1904Dates = filter_var($xmlReader->getAttribute(self::XML_ATTRIBUTE_DATE_1904), FILTER_VALIDATE_BOOLEAN);
        $this->options = $this->options->withShouldUse1904Dates($shouldUse1904Dates);

        return XMLProcessor::PROCESSING_CONTINUE;
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<workbookView>" starting node
     *
     * @return int A return code that indicates what action should the processor take next
     */
    private function processWorkbookViewStartingNode(XMLReader $xmlReader): int
    {
        // The "workbookView" node is located before "sheet" nodes, ensuring that
        // the active sheet is known before parsing sheets data.
        $this->activeSheetIndex = (int) $xmlReader->getAttribute(self::XML_ATTRIBUTE_ACTIVE_TAB);

        return XMLProcessor::PROCESSING_CONTINUE;
    }

    /**
     * @param XMLReader $xmlReader XMLReader object, positioned on a "<sheet>" starting node
     *
     * @return int A return code that indicates what action should the processor take next
     */
    private function processSheetStartingNode(XMLReader $xmlReader): int
    {
        if (\count($this->sheetNodes) >= self::MAX_SHEETS) {
            throw new XMLProcessingException(\sprintf('The file has too many sheets: the limit is %d.', self::MAX_SHEETS));
        }

        $sheetId = $xmlReader->getAttribute(self::XML_ATTRIBUTE_R_ID);
        \assert(null !== $sheetId);

        $escapedSheetName = $xmlReader->getAttribute(self::XML_ATTRIBUTE_NAME);
        \assert(null !== $escapedSheetName);

        if (max(\strlen($sheetId), \strlen($escapedSheetName)) > self::MAX_BYTES_PER_SHEET_ATTRIBUTE) {
            throw new XMLProcessingException(\sprintf('The name or the ID of a sheet is too long: the limit is %d bytes.', self::MAX_BYTES_PER_SHEET_ATTRIBUTE));
        }

        $sheetState = $xmlReader->getAttribute(self::XML_ATTRIBUTE_STATE);

        $this->sheetNodes[] = [
            'id' => $sheetId,
            'name' => $this->escaper->unescape($escapedSheetName),
            'isVisible' => self::SHEET_STATE_HIDDEN !== $sheetState && self::SHEET_STATE_VERY_HIDDEN !== $sheetState,
        ];

        return XMLProcessor::PROCESSING_CONTINUE;
    }

    /**
     * @return int A return code that indicates what action should the processor take next
     */
    private function processSheetsEndingNode(): int
    {
        return XMLProcessor::PROCESSING_STOP;
    }

    /**
     * @return Sheet[]
     */
    private function createSheets(): array
    {
        $sheetDataXMLFilePaths = $this->readSheetDataXMLFilePaths();

        $sheets = [];
        foreach ($this->sheetNodes as $sheetIndex => $sheetNode) {
            $sheets[] = $this->createSheet($sheetNode, $sheetIndex, $sheetDataXMLFilePaths[$sheetNode['id']] ?? '');
        }

        return $sheets;
    }

    /**
     * @param array{id: string, name: string, isVisible: bool} $sheetNode            Attributes of the "<sheet>" node, in "workbook.xml"
     * @param int                                              $sheetIndex           Index of the sheet, based on order of appearance in the workbook (zero-based)
     * @param string                                           $sheetDataXMLFilePath Path of the XML file containing the sheet data
     */
    private function createSheet(array $sheetNode, int $sheetIndex, string $sheetDataXMLFilePath): Sheet
    {
        return new Sheet(
            $this->createRowIterator($sheetDataXMLFilePath),
            // Any number of sheets can point to the same XML file: what is read from it is shared between them
            $this->sheetHeaderReaders[$sheetDataXMLFilePath] ??= $this->createSheetHeaderReader($sheetDataXMLFilePath),
            $sheetIndex,
            $sheetNode['name'],
            $sheetIndex === $this->activeSheetIndex,
            $sheetNode['isVisible'],
            $this->options->SHOULD_LOAD_MERGE_CELLS
                ? $this->mergeCells[$sheetDataXMLFilePath] ??= $this->readMergeCells($sheetDataXMLFilePath)
                : []
        );
    }

    /**
     * Finds the XML files containing the data of the sheets, by mapping "r:id" in "workbook.xml" with "Id" in "workbook.xml.rels".
     * It is done for all the sheets at once, as reading the file again for each of them would take a quadratic time.
     *
     * @return array<string, string> Paths, without the leading slash, by sheet ID
     */
    private function readSheetDataXMLFilePaths(): array
    {
        $sheetIds = array_fill_keys(array_column($this->sheetNodes, 'id'), true);
        $sheetDataXMLFilePaths = [];

        $xmlReader = new XMLReader($this->sharedZipArchive);
        if ($xmlReader->openFileInZip($this->filePath, self::WORKBOOK_XML_RELS_FILE_PATH)) {
            while ($xmlReader->readUntilNodeFound(self::XML_NODE_RELATIONSHIP)) {
                $sheetId = $xmlReader->getAttribute(self::XML_ATTRIBUTE_ID);

                // Keep only what is needed, as there can be any number of relationships
                if (null === $sheetId || !isset($sheetIds[$sheetId])) {
                    continue;
                }

                $target = $xmlReader->getAttribute(self::XML_ATTRIBUTE_TARGET);
                \assert(null !== $target);

                if (\strlen($target) > self::MAX_BYTES_PER_SHEET_ATTRIBUTE) {
                    throw new XMLProcessingException(\sprintf('The path of a sheet is too long: the limit is %d bytes.', self::MAX_BYTES_PER_SHEET_ATTRIBUTE));
                }

                // The path is usually relative ("worksheets/sheet1.xml"), but it can be absolute too ("/xl/worksheets/sheet1.xml")
                $sheetDataXMLFilePaths[$sheetId] ??= str_starts_with($target, '/xl/')
                    ? ltrim($target, '/')
                    : 'xl/'.$target;
            }

            $xmlReader->close();
        }

        return $sheetDataXMLFilePaths;
    }

    private function createRowIterator(string $sheetDataXMLFilePath): RowIterator
    {
        $cellValueFormatter = new CellValueFormatter(
            $this->sharedStringsManager,
            $this->styleManager ??= $this->createStyleManager(),
            $this->options->SHOULD_FORMAT_DATES,
            $this->options->SHOULD_USE_1904_DATES,
            $this->escaper
        );

        return new RowIterator(
            $this->filePath,
            $sheetDataXMLFilePath,
            $this->options->SHOULD_PRESERVE_EMPTY_ROWS,
            $xmlReader = new XMLReader($this->sharedZipArchive),
            new XMLProcessor($xmlReader),
            $cellValueFormatter,
            new RowManager()
        );
    }

    private function createStyleManager(): StyleManager
    {
        $workbookRelationshipsManager = new WorkbookRelationshipsManager($this->filePath);

        return new StyleManager(
            $this->filePath,
            $workbookRelationshipsManager->hasStylesXMLFile()
                ? $workbookRelationshipsManager->getStylesXMLFilePath()
                : null
        );
    }

    private function createSheetHeaderReader(string $sheetDataXMLFilePath): SheetHeaderReader
    {
        $xmlReader = new XMLReader($this->sharedZipArchive);

        return new SheetHeaderReader(
            $this->filePath,
            $sheetDataXMLFilePath,
            $xmlReader,
            new XMLProcessor($xmlReader)
        );
    }

    /**
     * @return list<string>
     */
    private function readMergeCells(string $sheetDataXMLFilePath): array
    {
        $xmlReader = new XMLReader($this->sharedZipArchive);
        $mergeCells = (new SheetMergeCellsReader(
            $this->filePath,
            $sheetDataXMLFilePath,
            $xmlReader,
            new XMLProcessor($xmlReader),
            $this->numMergeCells
        ))->getMergeCells();
        $this->numMergeCells += \count($mergeCells);

        return $mergeCells;
    }
}
