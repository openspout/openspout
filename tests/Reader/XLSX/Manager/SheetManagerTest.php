<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager;

use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Helper\Escaper\XLSX;
use OpenSpout\Reader\Exception\XMLProcessingException;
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
    private const SHEET = '<sheet name="a" r:id="r1"/>';
    private const RELATIONSHIP = '<Relationship Id="r1" Target="worksheets/sheet1.xml"/>';
    private const COL = '<col min="1" max="1" width="9"/>';
    private const MERGE_CELL = '<mergeCell ref="A1:B1"/>';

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
        $sheets = $this->readSheets($resourcePath, $this->createOptionsWithMergeCells());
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
        $options = $this->createOptionsWithMergeCells();
        $ref = str_repeat('A', SheetMergeCellsReader::MAX_BYTES_PER_REF);

        [$sheet] = $this->readSheets($this->createSpreadsheet(self::SHEET, self::RELATIONSHIP, ['worksheets/sheet1.xml' => "<worksheet><mergeCell ref=\"{$ref}\"/></worksheet>"]), $options);
        self::assertSame([$ref], $sheet->getMergeCells());

        $this->assertRefused(
            $this->createSpreadsheet(self::SHEET, self::RELATIONSHIP, ['worksheets/sheet1.xml' => "<worksheet><mergeCell ref=\"{$ref}A\"/></worksheet>"]),
            'The reference of merged cells is too long: the limit is 64 bytes.',
            $options
        );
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

        $options = $this->createOptionsWithMergeCells();
        $sheetManager = new SheetManager(
            $resourcePath,
            $options,
            new SharedStringsManager($resourcePath, $options, new WorkbookRelationshipsManager($resourcePath), new CachingStrategyFactory(new MemoryLimit('1'))),
            new XLSX()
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

    private function createOptionsWithMergeCells(): Options
    {
        $options = new Options();
        $options->SHOULD_LOAD_MERGE_CELLS = true;

        return $options;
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
