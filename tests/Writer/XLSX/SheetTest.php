<?php

declare(strict_types=1);

namespace OpenSpout\Writer\XLSX;

use OpenSpout\Common\Entity\Row;
use OpenSpout\TestUsingResource;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\Exception\InvalidSheetNameException;
use OpenSpout\Writer\Exception\WriterNotOpenedException;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class SheetTest extends TestCase
{
    public function testGetSheetIndex(): void
    {
        $sheets = $this->writeDataToMultipleSheetsAndReturnSheets('test_get_sheet_index.xlsx');

        self::assertCount(2, $sheets, '2 sheets should have been created');
        self::assertSame(0, $sheets[0]->getIndex(), 'The first sheet should be index 0');
        self::assertSame(1, $sheets[1]->getIndex(), 'The second sheet should be index 1');
    }

    public function testGetSheetName(): void
    {
        $sheets = $this->writeDataToMultipleSheetsAndReturnSheets('test_get_sheet_name.xlsx');

        self::assertCount(2, $sheets, '2 sheets should have been created');
        self::assertSame('Sheet1', $sheets[0]->getName(), 'Invalid name for the first sheet');
        self::assertSame('Sheet2', $sheets[1]->getName(), 'Invalid name for the second sheet');
    }

    public function testSetSheetNameShouldCreateSheetWithCustomName(): void
    {
        $fileName = 'test_set_name_should_create_sheet_with_custom_name.xlsx';
        $customSheetName = 'CustomName';
        $this->writeDataToSheetWithCustomName($fileName, $customSheetName);

        $this->assertSheetNameEquals($customSheetName, $fileName, "The sheet name should have been changed to '{$customSheetName}'");
    }

    public function testSheetNameWithApostropheIsWrittenUnaltered(): void
    {
        $fileName = 'test_set_name_with_apostrophe.xlsx';
        $sheetName = "asdf'ass";

        $this->writeDataToSheetWithCustomName($fileName, $sheetName);

        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $pathToWorkbookFile = $resourcePath.'#xl/workbook.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);

        self::assertStringContainsString("<sheet name=\"{$sheetName}\"", $xmlContents, 'A sheet name containing an apostrophe should be written unaltered');
        self::assertStringNotContainsString('&#039;', $xmlContents, 'The apostrophe in a sheet name should not be entity-encoded');
        self::assertStringNotContainsString('&apos;', $xmlContents, 'The apostrophe in a sheet name should not use the &apos; form');
        self::assertStringNotContainsString('&amp;#039;', $xmlContents, 'The apostrophe in a sheet name should not be double-escaped');
    }

    public function testSetSheetNameShouldThrowWhenNameIsAlreadyUsed(): void
    {
        $this->expectException(InvalidSheetNameException::class);

        $fileName = 'test_set_name_with_non_unique_name.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $customSheetName = 'Sheet name';

        $sheet = $writer->getCurrentSheet();
        $sheet->setName($customSheetName);

        $writer->addNewSheetAndMakeItCurrent();
        $sheet = $writer->getCurrentSheet();
        $sheet->setName($customSheetName);
    }

    public function testSetSheetVisibilityShouldCreateSheetHidden(): void
    {
        $fileName = 'test_set_visibility_should_create_sheet_hidden.xlsx';
        $this->writeDataToHiddenSheet($fileName);

        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $pathToWorkbookFile = $resourcePath.'#xl/workbook.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString(' state="hidden"', $xmlContents, 'The sheet visibility should have been changed to "hidden"');
    }

    public function testThrowsIfWorkbookIsNotInitialized(): void
    {
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $this->expectException(WriterNotOpenedException::class);

        $writer->addRow(Row::fromValues([]));
    }

    public function testWritesDefaultCellSizesIfSet(): void
    {
        $fileName = 'test_writes_default_cell_sizes_if_set.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(
            DEFAULT_COLUMN_WIDTH: 10.0,
            DEFAULT_ROW_HEIGHT: 20.0,
            tempFolder: (new TestUsingResource())->getTempFolderPath(),
        );
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12']));
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<sheetFormatPr', $xmlContents, 'No sheetFormatPr tag found in sheet');
        self::assertStringContainsString(' defaultColWidth="10', $xmlContents, 'No default column width found in sheet');
        self::assertStringContainsString(' defaultRowHeight="20', $xmlContents, 'No default row height found in sheet');
        self::assertStringNotContainsString('customHeight="1"', $xmlContents, 'Default-height row must not be marked as a custom (fixed) height, so auto-height is preserved.');
    }

    public function testWritesDefaultRequiredRowHeightIfOmitted(): void
    {
        $fileName = 'test_writes_default_required_row_height_if_omitted.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(
            DEFAULT_COLUMN_WIDTH: 10.0,
            tempFolder: (new TestUsingResource())->getTempFolderPath(),
        );
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12']));
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<sheetFormatPr', $xmlContents, 'No sheetFormatPr tag found in sheet');
        self::assertStringContainsString(' defaultColWidth="10', $xmlContents, 'No default column width found in sheet');
        self::assertStringContainsString(' defaultRowHeight="0', $xmlContents, 'No default row height found in sheet');
    }

    public function testWritesMaxRowOutlineLevelOfEachSheet(): void
    {
        $fileName = 'test_writes_max_row_outline_level_of_each_sheet.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11'], outlineLevel: 1));
        $writer->addRow(Row::fromValues(['xlsx--21'], outlineLevel: 3));
        $writer->addRow(Row::fromValues(['xlsx--31'], outlineLevel: 2));
        $writer->addNewSheetAndMakeItCurrent();
        $writer->addRow(Row::fromValues(['xlsx--11']));
        $writer->close();

        $outlinedSheetXmlContents = file_get_contents('zip://'.$resourcePath.'#xl/worksheets/sheet1.xml');
        self::assertNotFalse($outlinedSheetXmlContents);
        self::assertStringContainsString('<sheetFormatPr defaultRowHeight="0" outlineLevelRow="3"/>', $outlinedSheetXmlContents, 'Max row outline level not found in sheet');

        $notOutlinedSheetXmlContents = file_get_contents('zip://'.$resourcePath.'#xl/worksheets/sheet2.xml');
        self::assertNotFalse($notOutlinedSheetXmlContents);
        self::assertStringNotContainsString('<sheetFormatPr', $notOutlinedSheetXmlContents, 'Sheet without outlined rows must not declare sheet format properties');
    }

    public function testWritesColumnWidths(): void
    {
        $fileName = 'test_column_widths.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12']));
        $options->setColumnWidth(100.0, 1);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="1" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testWritesMultipleColumnWidths(): void
    {
        $fileName = 'test_multiple_column_widths.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12', 'xlsx--13']));
        $options->setColumnWidth(100.0, 1, 2, 3);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="3" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testWritesMultipleColumnWidthsInRanges(): void
    {
        $fileName = 'test_multiple_column_widths_in_ranges.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12', 'xlsx--13', 'xlsx--14', 'xlsx--15', 'xlsx--16']));
        $options->setColumnWidth(50.0, 1, 3, 4, 6);
        $options->setColumnWidth(100.0, 2, 5);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="1" width="50" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
        self::assertStringContainsString('<col min="3" max="4" width="50" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
        self::assertStringContainsString('<col min="6" max="6" width="50" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
        self::assertStringContainsString('<col min="2" max="2" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
        self::assertStringContainsString('<col min="5" max="5" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testCanTakeColumnWidthsAsRange(): void
    {
        $fileName = 'test_column_widths_as_ranges.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12', 'xlsx--13']));
        $options->setColumnWidthForRange(50.0, 1, 3);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="3" width="50" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testWritesColumnWidthsToSheet(): void
    {
        $fileName = 'test_column_widths.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12']));
        $sheet = $writer->getCurrentSheet();
        $sheet->setColumnWidth(100.0, 1);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="1" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testWritesMultipleColumnWidthsToSheet(): void
    {
        $fileName = 'test_multiple_column_widths.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12', 'xlsx--13']));
        $sheet = $writer->getCurrentSheet();
        $sheet->setColumnWidth(100.0, 1, 2, 3);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="3" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testWritesMultipleColumnWidthsInRangesToSheet(): void
    {
        $fileName = 'test_multiple_column_widths_in_ranges.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12', 'xlsx--13', 'xlsx--14', 'xlsx--15', 'xlsx--16']));
        $sheet = $writer->getCurrentSheet();
        $sheet->setColumnWidth(50.0, 1, 3, 4, 6);
        $sheet->setColumnWidth(100.0, 2, 5);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="1" width="50" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
        self::assertStringContainsString('<col min="3" max="4" width="50" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
        self::assertStringContainsString('<col min="6" max="6" width="50" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
        self::assertStringContainsString('<col min="2" max="2" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
        self::assertStringContainsString('<col min="5" max="5" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testCanTakeColumnWidthsAsRangeToSheet(): void
    {
        $fileName = 'test_column_widths_as_ranges.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12', 'xlsx--13']));
        $sheet = $writer->getCurrentSheet();
        $sheet->setColumnWidthForRange(50.0, 1, 3);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="3" width="50" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testWritesColumnWidthsToSheetOverridingOptions(): void
    {
        $fileName = 'test_column_widths.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12']));
        $options->setColumnWidth(50.0, 1);
        $sheet = $writer->getCurrentSheet();
        $sheet->setColumnWidth(100.0, 1);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="1" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testWritesMultipleColumnWidthsToSheetOverridingOptions(): void
    {
        $fileName = 'test_multiple_column_widths.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $options->setColumnWidth(50.0, 1, 2, 3);
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12', 'xlsx--13']));
        $sheet = $writer->getCurrentSheet();
        $sheet->setColumnWidth(100.0, 1, 2, 3);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<cols', $xmlContents, 'No cols tag found in sheet');
        self::assertStringContainsString('<col min="1" max="3" width="100" customWidth="true"', $xmlContents, 'No expected column width definition found in sheet');
    }

    public function testWritesHiddenCollapsedAndOutlineLevelColumnsToSheet(): void
    {
        $fileName = 'test_column_hidden_collapsed_outline.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['a', 'b', 'c', 'd', 'e', 'f']));
        $sheet = $writer->getCurrentSheet();
        $sheet->setColumnHidden(true, 1);
        $sheet->setColumnCollapsed(true, 2);
        $sheet->setColumnOutlineLevel(2, 3);
        $sheet->setColumnWidth(42.0, 5, 6);
        $sheet->setColumnHidden(true, 5, 6);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<col min="1" max="1" hidden="true"/>', $xmlContents, 'No hidden column definition found in sheet');
        self::assertStringContainsString('<col min="2" max="2" collapsed="true"/>', $xmlContents, 'No collapsed column definition found in sheet');
        self::assertStringContainsString('<col min="3" max="3" outlineLevel="2"/>', $xmlContents, 'No outline-level column definition found in sheet');
        self::assertStringContainsString('<col min="5" max="6" width="42" customWidth="true" hidden="true"/>', $xmlContents, 'Width and hidden attributes should be combined into a single coalesced column');
    }

    public function testCoalescesAdjacentHiddenColumnsIntoASingleRange(): void
    {
        $fileName = 'test_column_hidden_coalesced.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['a', 'b', 'c']));
        $sheet = $writer->getCurrentSheet();
        $sheet->setColumnHidden(true, 1, 2, 3);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<col min="1" max="3" hidden="true"/>', $xmlContents, 'Adjacent hidden columns should coalesce into a single range');
    }

    /**
     * @param callable(Options, Sheet): void $setUp
     */
    #[DataProvider('provideWritesTheWidthsOfColumnsInVariousScenariosCases')]
    public function testWritesTheWidthsOfColumnsInVariousScenarios(callable $setUp, string $expectedCols): void
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath('test_column_widths_scenarios.xlsx');

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $setUp($options, $writer->getCurrentSheet());
        $writer->addRow(Row::fromValues(['a', 'b', 'c', 'd', 'e']));
        $writer->close();

        $xmlContents = file_get_contents('zip://'.$resourcePath.'#xl/worksheets/sheet1.xml');

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString($expectedCols.'<sheetData>', $xmlContents);
    }

    /**
     * @return iterable<string, array{callable(Options, Sheet): void, string}>
     */
    public static function provideWritesTheWidthsOfColumnsInVariousScenariosCases(): iterable
    {
        yield 'widths of the options are kept when a column is hidden' => [
            static function (Options $options, Sheet $sheet): void {
                $options->setColumnWidthForRange(30, 1, 3);
                $sheet->setColumnHidden(true, 2);
            },
            '<cols>'
            .'<col min="1" max="1" width="30" customWidth="true"/>'
            .'<col min="2" max="2" width="30" customWidth="true" hidden="true"/>'
            .'<col min="3" max="3" width="30" customWidth="true"/>'
            .'</cols>',
        ];

        yield 'widths of the options are kept when a column is grouped' => [
            static function (Options $options, Sheet $sheet): void {
                $options->setColumnWidth(30, 1);
                $sheet->setColumnOutlineLevel(1, 3);
            },
            '<cols>'
            .'<col min="1" max="1" width="30" customWidth="true"/>'
            .'<col min="3" max="3" outlineLevel="1"/>'
            .'</cols>',
        ];

        yield 'widths of the sheet replace those of the options when a column is hidden' => [
            static function (Options $options, Sheet $sheet): void {
                $options->setColumnWidthForRange(30, 1, 3);
                $sheet->setColumnWidth(50, 1);
                $sheet->setColumnHidden(true, 2);
            },
            '<cols>'
            .'<col min="1" max="1" width="50" customWidth="true"/>'
            .'<col min="2" max="2" hidden="true"/>'
            .'</cols>',
        ];

        $expectedColsWithoutOverlap = '<cols>'
            .'<col min="1" max="1" width="30" customWidth="true"/>'
            .'<col min="2" max="2" width="10" customWidth="true"/>'
            .'<col min="3" max="5" width="30" customWidth="true"/>'
            .'</cols>';

        yield 'overlapping widths of the options are split' => [
            static function (Options $options, Sheet $sheet): void {
                $options->setColumnWidthForRange(30, 1, 5);
                $options->setColumnWidth(10, 2);
            },
            $expectedColsWithoutOverlap,
        ];

        yield 'overlapping widths of the sheet are split' => [
            static function (Options $options, Sheet $sheet): void {
                $sheet->setColumnWidthForRange(30, 1, 5);
                $sheet->setColumnWidth(10, 2);
            },
            $expectedColsWithoutOverlap,
        ];
    }

    public function testWritingAWidthForEachColumnShouldNotTakeQuadraticTime(): void
    {
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        for ($column = 1; $column <= 16384; ++$column) {
            $options->setColumnWidth(10 + $column % 2, $column);
        }

        $writer = new Writer($options);
        $writer->openToFile((new TestUsingResource())->getGeneratedResourcePath('test_width_for_each_column.xlsx'));
        $writer->addRow(Row::fromValues(['a']));

        $start = microtime(true);
        $writer->close();
        self::assertLessThan(1, microtime(true) - $start);
    }

    public function testCanWriteAFormula(): void
    {
        $fileName = 'test_formula.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues([1]));
        $writer->addRow(Row::fromValues([2]));
        $writer->addRow(Row::fromValues(['=SUM(A1:A2)']));
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<f>SUM(A1:A2)</f>', $xmlContents, 'Formula not found');
    }

    public function testCanSetSheetViewProperties(): void
    {
        $fileName = 'test_sheetview_properties.xlsx';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $writer->getCurrentSheet()->setSheetView(
            new SheetView(
                showFormulas: true,
                showGridLines: false,
                showRowColHeaders: false,
                showZeros: false,
                rightToLeft: false,
                tabSelected: false,
                showOutlineSymbols: false,
                defaultGridColor: false,
                view: 'normal',
                topLeftCell: 'A2',
                colorId: 1,
                zoomScale: 50,
                zoomScaleNormal: 70,
                zoomScalePageLayoutView: 80,
                workbookViewId: 90,
                freezeRow: 2,
                freezeColumn: 'B',
            )
        );

        $writer->addRow(Row::fromValues([1]));
        $writer->addRow(Row::fromValues([2]));
        $writer->addRow(Row::fromValues(['=SUM(A1:A2)']));
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#xl/worksheets/sheet1.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString('<sheetView', $xmlContents);
        self::assertStringContainsString('<pane', $xmlContents);
    }

    private function writeDataToSheetWithCustomName(string $fileName, string $sheetName): Sheet
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $sheet = $writer->getCurrentSheet();
        $sheet->setName($sheetName);

        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12']));
        $writer->close();

        return $sheet;
    }

    /**
     * @return Sheet[]
     */
    private function writeDataToMultipleSheetsAndReturnSheets(string $fileName): array
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $writer->addRow(Row::fromValues(['xlsx--sheet1--11', 'xlsx--sheet1--12']));
        $writer->addNewSheetAndMakeItCurrent();
        $writer->addRow(Row::fromValues(['xlsx--sheet2--11', 'xlsx--sheet2--12', 'xlsx--sheet2--13']));

        $writer->close();

        return $writer->getSheets();
    }

    private function writeDataToHiddenSheet(string $fileName): void
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $sheet = $writer->getCurrentSheet();
        $sheet->setIsVisible(false);

        $writer->addRow(Row::fromValues(['xlsx--11', 'xlsx--12']));
        $writer->close();
    }

    private function assertSheetNameEquals(string $expectedName, string $fileName, string $message = ''): void
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $pathToWorkbookFile = $resourcePath.'#xl/workbook.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString("<sheet name=\"{$expectedName}\"", $xmlContents, $message);
    }
}
