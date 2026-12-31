<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager;

use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Helper\Escaper\XLSX;
use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\Reader\Wrapper\SharedZipArchive;
use OpenSpout\Reader\Wrapper\XMLReader;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactory;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\MemoryLimit;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Reader\XLSX\RowIterator;
use OpenSpout\Reader\XLSX\Sheet;
use OpenSpout\Reader\XLSX\SheetMergeCellsReader;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionHelper;
use ReflectionProperty;
use ZipArchive;

/**
 * @internal
 */
final class SheetManagerTest extends TestCase
{
    private const string SHEET = '<sheet name="a" r:id="r1"/>';
    private const string RELATIONSHIP = '<Relationship Id="r1" Target="worksheets/sheet1.xml"/>';
    private const string COL = '<col min="1" max="1" width="9"/>';
    private const string MERGE_CELL = '<mergeCell ref="A1:B1"/>';

    protected function tearDown(): void
    {
        // Other tests check the peak memory usage of the whole process
        gc_collect_cycles();
        gc_mem_caches();
        memory_reset_peak_usage();
    }

    public function testShouldReadOnceTheFileThatManySheetsPointTo(): void
    {
        $resourcePath = $this->createSpreadsheet(
            str_repeat(self::SHEET, 200),
            self::RELATIONSHIP,
            ['worksheets/sheet1.xml' => $this->createWorksheet(10000, 10000)]
        );

        memory_reset_peak_usage();
        $initialMemory = memory_get_usage();
        $sheets = $this->readSheets($resourcePath, new Options(SHOULD_LOAD_MERGE_CELLS: true));
        foreach ($sheets as $sheet) {
            self::assertCount(10000, $sheet->getColumnWidths());
            self::assertCount(10000, $sheet->getMergeCells());
        }

        self::assertCount(200, $sheets);
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $initialMemory);
    }

    public function testShouldShareTheFileBetweenAbsoluteAndRelativePaths(): void
    {
        $sheets = $this->readSheets($this->createSpreadsheet(
            self::SHEET.'<sheet name="b" r:id="r2"/>',
            self::RELATIONSHIP.'<Relationship Id="r2" Target="/xl/worksheets/sheet1.xml"/>',
            ['worksheets/sheet1.xml' => $this->createWorksheet(1)]
        ));

        self::assertCount(1, $sheets[0]->getColumnWidths());
        self::assertSame($sheets[0]->getColumnWidths(), $sheets[1]->getColumnWidths());
    }

    public function testShouldCloseTheFileAfterReadingTheColumnWidths(): void
    {
        [$sheet] = $this->readSheets($this->createSpreadsheet(self::SHEET));
        $sheet->getColumnWidths();

        $xmlReader = ReflectionHelper::getValueOnObject(ReflectionHelper::getValueOnObject($sheet, 'headerReader'), 'xmlReader');
        self::assertInstanceOf(XMLReader::class, $xmlReader);
        self::assertSame(XMLReader::NONE, $xmlReader->nodeType);
    }

    public function testShouldNotReadTheColumnWidthsBeforeTheyAreNeeded(): void
    {
        $worksheets = [];
        $relationships = '';
        $sheets = '';
        for ($i = 0; $i < 30; ++$i) {
            $worksheets["worksheets/sheet{$i}.xml"] = $this->createWorksheet(10000);
            $relationships .= "<Relationship Id=\"r{$i}\" Target=\"worksheets/sheet{$i}.xml\"/>";
            $sheets .= "<sheet name=\"a\" r:id=\"r{$i}\"/>";
        }
        $resourcePath = $this->createSpreadsheet($sheets, $relationships, $worksheets);
        unset($worksheets);

        memory_reset_peak_usage();
        $initialMemory = memory_get_usage();
        self::assertCount(30, $this->readSheets($resourcePath));
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $initialMemory);
    }

    public function testShouldAlwaysRefuseToReadInvalidColumnWidths(): void
    {
        [$sheet] = $this->readSheets($this->createSpreadsheet(
            self::SHEET,
            self::RELATIONSHIP,
            ['worksheets/sheet1.xml' => '<worksheet><cols>'.self::COL.'</worksheet>']
        ));

        for ($i = 0; $i < 2; ++$i) {
            try {
                $sheet->getColumnWidths();
                self::fail('The column widths should be refused');
            } catch (XMLProcessingException $exception) {
                self::assertStringContainsString('cols', $exception->getMessage());
            }
        }
    }

    public function testShouldLimitTheNumberOfColumnWidths(): void
    {
        [$sheet] = $this->readSheets($this->createSpreadsheet(
            self::SHEET,
            self::RELATIONSHIP,
            ['worksheets/sheet1.xml' => $this->createWorksheet(RowIterator::MAX_COLUMNS_EXCEL + 1)]
        ));

        self::assertCount(RowIterator::MAX_COLUMNS_EXCEL, $sheet->getColumnWidths());
    }

    public function testShouldAcceptTheMaxNumberOfSheets(): void
    {
        $sheets = $this->readSheets($this->createSpreadsheet(str_repeat(self::SHEET, SheetManager::MAX_SHEETS)));

        self::assertCount(SheetManager::MAX_SHEETS, $sheets);
    }

    public function testShouldRefuseTooManySheets(): void
    {
        $this->assertRefused(
            $this->createSpreadsheet(str_repeat(self::SHEET, SheetManager::MAX_SHEETS + 1)),
            'The file has too many sheets: the limit is 10000.'
        );
    }

    public function testShouldAcceptAttributesOfTheMaxLength(): void
    {
        $attribute = str_repeat('a', SheetManager::MAX_BYTES_PER_SHEET_ATTRIBUTE);
        [$sheet] = $this->readSheets($this->createSpreadsheet(
            "<sheet name=\"{$attribute}\" r:id=\"{$attribute}\"/>",
            "<Relationship Id=\"{$attribute}\" Target=\"worksheets/sheet1.xml\"/>"
        ));

        self::assertSame($attribute, $sheet->getName());
    }

    #[DataProvider('provideShouldRefuseTooLongAttributesCases')]
    public function testShouldRefuseTooLongAttributes(string $sheet, string $relationship, string $expectedMessage): void
    {
        $tooLong = str_repeat('a', SheetManager::MAX_BYTES_PER_SHEET_ATTRIBUTE + 1);

        $this->assertRefused(
            $this->createSpreadsheet(str_replace('{long}', $tooLong, $sheet), str_replace('{long}', $tooLong, $relationship)),
            $expectedMessage
        );
    }

    public static function provideShouldRefuseTooLongAttributesCases(): iterable
    {
        return [
            'Name' => ['<sheet name="{long}" r:id="r1"/>', self::RELATIONSHIP, 'The name or the ID of a sheet is too long: the limit is 1024 bytes.'],
            'ID' => ['<sheet name="a" r:id="{long}"/>', self::RELATIONSHIP, 'The name or the ID of a sheet is too long: the limit is 1024 bytes.'],
            'Path' => [self::SHEET, '<Relationship Id="r1" Target="{long}"/>', 'The path of a sheet is too long: the limit is 1024 bytes.'],
        ];
    }

    public function testShouldIgnoreTheRelationshipsWhichAreNotNeeded(): void
    {
        $relationships = '<Relationship Target="no-id.xml"/>';
        for ($i = 0; $i < 20; ++$i) {
            $relationships .= '<Relationship Id="'.$i.str_repeat('a', 256 * 1024).'" Target="worksheets/sheet1.xml"/>';
        }
        $resourcePath = $this->createSpreadsheet(self::SHEET, $relationships.self::RELATIONSHIP);
        unset($relationships);

        memory_reset_peak_usage();
        $initialMemory = memory_get_usage();
        self::assertCount(1, $this->readSheets($resourcePath));
        self::assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $initialMemory);
    }

    #[DataProvider('provideShouldFindTheFileOfTheSheetCases')]
    public function testShouldFindTheFileOfTheSheet(string $relationships): void
    {
        [$sheet] = $this->readSheets($this->createSpreadsheet(self::SHEET, $relationships, [
            'worksheets/sheet1.xml' => $this->createWorksheet(1),
            'worksheets/sheet2.xml' => $this->createWorksheet(2),
        ]));

        self::assertCount(2, $sheet->getColumnWidths());
    }

    public static function provideShouldFindTheFileOfTheSheetCases(): iterable
    {
        return [
            'Relative path' => ['<Relationship Id="r1" Target="worksheets/sheet2.xml"/>'],
            'Absolute path' => ['<Relationship Id="r1" Target="/xl/worksheets/sheet2.xml"/>'],
            'After another relationship' => ['<Relationship Id="r0" Target="worksheets/sheet1.xml"/><Relationship Id="r1" Target="worksheets/sheet2.xml"/>'],
            'Duplicated ID' => ['<Relationship Id="r1" Target="worksheets/sheet2.xml"/><Relationship Id="r1" Target="worksheets/sheet1.xml"/>'],
        ];
    }

    #[DataProvider('provideShouldRefuseSheetsWithoutFileCases')]
    public function testShouldRefuseSheetsWithoutFile(string $relationship, string $expectedMessage): void
    {
        $this->expectException(IOException::class);
        $this->expectExceptionMessage($expectedMessage);
        $this->readSheets($this->createSpreadsheet(self::SHEET, $relationship));
    }

    public static function provideShouldRefuseSheetsWithoutFileCases(): iterable
    {
        return [
            'Missing relationship' => ['', 'Could not open "".'],
            'Missing file' => ['<Relationship Id="r1" Target="missing.xml"/>', 'Could not open "xl/missing.xml".'],
        ];
    }

    public function testShouldAcceptTheMaxNumberOfMergedCells(): void
    {
        $sheets = $this->readSheetsWithMergeCells([2, 1], SheetMergeCellsReader::MAX_MERGE_CELLS - 3);

        self::assertCount(2, $sheets[0]->getMergeCells());
        self::assertCount(1, $sheets[1]->getMergeCells());
    }

    /**
     * @param list<int> $numMergeCells
     */
    #[DataProvider('provideShouldRefuseTooManyMergedCellsCases')]
    public function testShouldRefuseTooManyMergedCells(array $numMergeCells): void
    {
        $this->expectException(XMLProcessingException::class);
        $this->expectExceptionMessage('The file has too many merged cells: the limit is 500000.');
        $this->readSheetsWithMergeCells($numMergeCells, SheetMergeCellsReader::MAX_MERGE_CELLS - 3);
    }

    public static function provideShouldRefuseTooManyMergedCellsCases(): iterable
    {
        return [
            'In a sheet' => [[4]],
            'In the last merged cell of the second sheet' => [[2, 2]],
            'In the third sheet' => [[2, 1, 1]],
        ];
    }

    public function testShouldLimitTheLengthOfTheReferencesOfMergedCells(): void
    {
        $options = new Options(SHOULD_LOAD_MERGE_CELLS: true);
        $ref = str_repeat('A', SheetMergeCellsReader::MAX_BYTES_PER_REF);

        [$sheet] = $this->readSheets($this->createSpreadsheet(self::SHEET, self::RELATIONSHIP, ['worksheets/sheet1.xml' => "<worksheet><mergeCell ref=\"{$ref}\"/></worksheet>"]), $options);
        self::assertSame([$ref], $sheet->getMergeCells());

        $this->assertRefused(
            $this->createSpreadsheet(self::SHEET, self::RELATIONSHIP, ['worksheets/sheet1.xml' => "<worksheet><mergeCell ref=\"{$ref}A\"/></worksheet>"]),
            'The reference of merged cells is too long: the limit is 64 bytes.',
            $options
        );
    }

    public function testShouldNotReadTheListOfFilesOfTheZipForEverySheet(): void
    {
        if (!is_readable('/proc/self/io')) {
            self::markTestSkipped('The number of bytes read by the process is only known on Linux');
        }

        $resourcePath = $this->createSpreadsheetWithManyFiles(500);
        $options = new Options(SHOULD_LOAD_MERGE_CELLS: true);
        $this->readNumRows($resourcePath, $options); // So that all the classes are loaded

        $initialNumBytes = $this->getNumBytesReadByProcess();
        self::assertSame(500, $this->readNumRows($resourcePath, $options));
        $numBytes = $this->getNumBytesReadByProcess() - $initialNumBytes;

        // Reading the list even only once per sheet would take hundreds of times the size of the file
        self::assertLessThan(20 * (int) filesize($resourcePath), $numBytes);
    }

    public function testShouldReadSeveralSheetsAtTheSameTime(): void
    {
        [$sheet1, $sheet2] = $this->readSheetsWithManyRows();
        $rowIterator1 = $sheet1->getRowIterator();
        $rowIterator2 = $sheet2->getRowIterator();

        $rowIterator2->rewind();
        $numRows = 0;
        foreach ($rowIterator1 as $row) {
            self::assertSame([1], $row->toArray());
            self::assertTrue($rowIterator2->valid());
            self::assertSame([2], $rowIterator2->current()->toArray());
            $rowIterator2->next();
            ++$numRows;
        }

        self::assertSame(20000, $numRows);
        self::assertFalse($rowIterator2->valid());
    }

    public function testShouldReadSheetsToTheirEndOnceTheReaderIsClosed(): void
    {
        $reader = new Reader();
        [$sheet1, $sheet2] = $this->readSheetsWithManyRows($reader);
        $rowIterator = $sheet1->getRowIterator();
        $rowIterator->rewind();
        $reader->close();

        $numRows = 0;
        while ($rowIterator->valid()) {
            ++$numRows;
            $rowIterator->next();
        }

        self::assertSame(20000, $numRows);
        self::assertCount(20000, iterator_to_array($sheet2->getRowIterator(), false));
    }

    public function testCloseShouldCloseTheFile(): void
    {
        if (!is_dir('/proc/self/fd')) {
            self::markTestSkipped('The files opened by the process are only known on Linux');
        }

        $resourcePath = $this->createSpreadsheetWithManyFiles(2);
        $reader = new Reader();
        $reader->open($resourcePath);
        $sheets = iterator_to_array($reader->getSheetIterator(), false);
        self::assertCount(1, iterator_to_array($sheets[0]->getRowIterator(), false));
        self::assertContains(realpath($resourcePath), $this->getFilesOpenedByProcess());

        // The sheets are still referenced
        $reader->close();
        self::assertNotContains(realpath($resourcePath), $this->getFilesOpenedByProcess());
        self::assertCount(2, $sheets);
    }

    /**
     * @return Sheet[]
     */
    private function readSheetsWithManyRows(Reader $reader = new Reader()): array
    {
        $reader->open($this->createSpreadsheet(
            '<sheet name="a" r:id="r1"/><sheet name="b" r:id="r2"/>',
            '<Relationship Id="r1" Target="worksheets/sheet1.xml"/><Relationship Id="r2" Target="worksheets/sheet2.xml"/>',
            [
                'worksheets/sheet1.xml' => '<worksheet><sheetData>'.str_repeat('<row><c><v>1</v></c></row>', 20000).'</sheetData></worksheet>',
                'worksheets/sheet2.xml' => '<worksheet><sheetData>'.str_repeat('<row><c><v>2</v></c></row>', 20000).'</sheetData></worksheet>',
            ]
        ));

        return iterator_to_array($reader->getSheetIterator(), false);
    }

    /**
     * @param int<1, max> $numSheets Number of sheets, each of them with its own XML file and one row
     */
    private function createSpreadsheetWithManyFiles(int $numSheets): string
    {
        $sheets = '';
        $relationships = '';
        $worksheets = [];
        for ($i = 1; $i <= $numSheets; ++$i) {
            $sheets .= "<sheet name=\"{$i}\" r:id=\"r{$i}\"/>";
            $relationships .= "<Relationship Id=\"r{$i}\" Target=\"worksheets/sheet{$i}.xml\"/>";
            $worksheets["worksheets/sheet{$i}.xml"] = '<worksheet><sheetData><row><c><v>1</v></c></row></sheetData></worksheet>';
        }

        return $this->createSpreadsheet($sheets, $relationships, $worksheets);
    }

    private function readNumRows(string $resourcePath, Options $options): int
    {
        $reader = new Reader($options);
        $reader->open($resourcePath);
        $numRows = 0;
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheet->getColumnWidths();
            $numRows += iterator_count($sheet->getRowIterator());
        }
        $reader->close();

        return $numRows;
    }

    private function getNumBytesReadByProcess(): int
    {
        self::assertSame(1, preg_match('/^rchar: (\d+)$/m', (string) file_get_contents('/proc/self/io'), $matches));

        return (int) $matches[1];
    }

    /**
     * @return list<string>
     */
    private function getFilesOpenedByProcess(): array
    {
        // The descriptor used to list the others is already closed when it gets here
        return array_values(array_filter(array_map(
            static fn (false|string $descriptor): false|string => @readlink('/proc/self/fd/'.$descriptor),
            (array) scandir('/proc/self/fd')
        ), is_string(...)));
    }

    /**
     * @param list<int> $numMergeCells            Number of merged cells of each sheet
     * @param int       $numMergeCellsAlreadyRead Avoids creating as many merged cells as the limit, which is slow
     *
     * @return Sheet[]
     */
    private function readSheetsWithMergeCells(array $numMergeCells, int $numMergeCellsAlreadyRead): array
    {
        $sheets = '';
        $relationships = '';
        $worksheets = [];
        foreach ($numMergeCells as $index => $num) {
            $sheets .= "<sheet name=\"a\" r:id=\"r{$index}\"/>";
            $relationships .= "<Relationship Id=\"r{$index}\" Target=\"worksheets/sheet{$index}.xml\"/>";
            $worksheets["worksheets/sheet{$index}.xml"] = $this->createWorksheet(0, $num);
        }
        $resourcePath = $this->createSpreadsheet($sheets, $relationships, $worksheets);

        $options = new Options(SHOULD_LOAD_MERGE_CELLS: true);
        $sheetManager = new SheetManager(
            $resourcePath,
            $options,
            new SharedStringsManager($resourcePath, $options, new WorkbookRelationshipsManager($resourcePath), new CachingStrategyFactory(new MemoryLimit('1'))),
            new XLSX(),
            new SharedZipArchive($resourcePath)
        );
        (new ReflectionProperty($sheetManager, 'numMergeCells'))->setValue($sheetManager, $numMergeCellsAlreadyRead);

        return $sheetManager->getSheets();
    }

    private function assertRefused(string $resourcePath, string $expectedMessage, ?Options $options = null): void
    {
        try {
            $this->readSheets($resourcePath, $options);
        } catch (IOException $exception) {
            self::assertInstanceOf(XMLProcessingException::class, $exception->getPrevious());
            self::assertSame($expectedMessage, $exception->getPrevious()->getMessage());

            return;
        }

        self::fail('The file should be refused');
    }

    /**
     * @return list<Sheet>
     */
    private function readSheets(string $resourcePath, ?Options $options = null): array
    {
        $reader = new Reader($options);
        $reader->open($resourcePath);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[] = $sheet;
        }
        $reader->close();

        return $sheets;
    }

    private function createWorksheet(int $numCols = 0, int $numMergeCells = 0): string
    {
        return '<worksheet><cols>'.str_repeat(self::COL, $numCols).'</cols><sheetData/><mergeCells>'.str_repeat(self::MERGE_CELL, $numMergeCells).'</mergeCells></worksheet>';
    }

    /**
     * @param array<string, string> $worksheets
     */
    private function createSpreadsheet(string $sheets, string $relationships = self::RELATIONSHIP, array $worksheets = ['worksheets/sheet1.xml' => '<worksheet><sheetData/></worksheet>']): string
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath('sheet_manager_'.uniqid().'.xlsx');
        $zip = new ZipArchive();
        $zip->open($resourcePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', "<workbook xmlns:r=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships\"><sheets>{$sheets}</sheets></workbook>");
        $relationships = str_replace('<Relationship ', '<Relationship Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" ', $relationships);
        $zip->addFromString('xl/_rels/workbook.xml.rels', "<Relationships>{$relationships}</Relationships>");
        foreach ($worksheets as $path => $worksheet) {
            $zip->addFromString("xl/{$path}", $worksheet);
        }
        $zip->close();

        return $resourcePath;
    }
}
