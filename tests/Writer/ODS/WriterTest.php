<?php

declare(strict_types=1);

namespace OpenSpout\Writer\ODS;

use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DOMElement;
use DOMNode;
use finfo;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ImageCell;
use OpenSpout\Common\Entity\Comment\TextRun;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\InvalidArgumentException;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Common\Helper\StringHelper;
use OpenSpout\Reader\ODS\Reader;
use OpenSpout\Reader\Wrapper\XMLReader;
use OpenSpout\TestUsingResource;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\Common\Helper\ImageHelperTrait;
use OpenSpout\Writer\Common\Manager\SheetManager;
use OpenSpout\Writer\Exception\SheetNotFoundException;
use OpenSpout\Writer\Exception\WriterNotOpenedException;
use OpenSpout\Writer\ODS\Manager\WorkbookManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionHelper;
use ZipArchive;

/**
 * @internal
 */
final class WriterTest extends TestCase
{
    use ImageHelperTrait;

    public function testAddRowShouldThrowExceptionIfCannotOpenAFileForWriting(): void
    {
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $fileName = 'file_that_wont_be_written.ods';
        $filePath = (new TestUsingResource())->getGeneratedUnwritableResourcePath($fileName);
        $this->expectException(IOException::class);

        @$writer->openToFile($filePath);
    }

    public function testAddRowShouldThrowExceptionIfCallAddRowBeforeOpeningWriter(): void
    {
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $this->expectException(WriterNotOpenedException::class);

        $writer->addRow(Row::fromValues(['ods--11', 'ods--12']));
    }

    public function testAddRowShouldThrowExceptionIfCalledBeforeOpeningWriter(): void
    {
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $this->expectException(WriterNotOpenedException::class);

        $writer->addRows([Row::fromValues(['ods--11', 'ods--12'])]);
    }

    public function testAddNewSheetAndMakeItCurrent(): void
    {
        $fileName = 'test_add_new_sheet_and_make_it_current.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addNewSheetAndMakeItCurrent();
        $writer->close();

        $sheets = $writer->getSheets();
        self::assertCount(2, $sheets, 'There should be 2 sheets');
        self::assertSame($sheets[1], $writer->getCurrentSheet(), 'The current sheet should be the second one.');
    }

    public function testSetCurrentSheet(): void
    {
        $fileName = 'test_set_current_sheet.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $writer->addNewSheetAndMakeItCurrent();
        $writer->addNewSheetAndMakeItCurrent();

        $firstSheet = $writer->getSheets()[0];
        $writer->setCurrentSheet($firstSheet);

        $writer->close();

        self::assertSame($firstSheet, $writer->getCurrentSheet(), 'The current sheet should be the first one.');

        $dummySheet = new Sheet(
            random_int(100, 199),
            uniqid('foo_'),
            new SheetManager(StringHelper::factory())
        );

        $this->expectException(SheetNotFoundException::class);
        $writer->setCurrentSheet($dummySheet);
    }

    #[DataProvider('provideSetCreatorCases')]
    public function testSetCreator(?string $expected, string $actual): void
    {
        $fileName = 'test_set_creator.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        if (\is_string($expected)) {
            $writer->setCreator($expected);
        }
        $writer->openToFile($resourcePath);
        $writer->close();

        $pathToWorkbookFile = $resourcePath.'#meta.xml';
        $xmlContents = file_get_contents('zip://'.$pathToWorkbookFile);
        self::assertNotFalse($xmlContents);
        self::assertStringContainsString("<dc:creator>{$actual}</dc:creator>", $xmlContents);
    }

    /**
     * @return array{0: ?string, 1: string}[]
     */
    public static function provideSetCreatorCases(): iterable
    {
        return [
            ['Test creator', 'Test creator'],
            [null, 'OpenSpout'],
            ['Creator & <1>', 'Creator &amp; &lt;1&gt;'],
        ];
    }

    public function testCloseShouldNoopWhenWriterIsNotOpened(): void
    {
        $fileName = 'test_double_close_calls.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->close(); // This call should not cause any error

        $writer->openToFile($resourcePath);
        $writer->close();
        $writer->close(); // This call should not cause any error
        $this->expectNotToPerformAssertions();
    }

    public function testAddRowShouldWriteGivenDataToSheet(): void
    {
        $fileName = 'test_add_row_should_write_given_data_to_sheet.ods';
        $dataRows = [
            Row::fromValues(['ods--11', 'ods--12']),
            Row::fromValues(['ods--21', 'ods--22', 'ods--23']),
        ];

        $this->writeToODSFile($dataRows, $fileName);

        foreach ($dataRows as $dataRow) {
            foreach ($dataRow->cells as $cell) {
                $value = $cell->getValue();
                self::assertIsScalar($value);
                $this->assertValueWasWritten($fileName, (string) $value);
            }
        }
    }

    public function testAddRowShouldWriteGivenDataToTwoSheets(): void
    {
        $fileName = 'test_add_row_should_write_given_data_to_two_sheets.ods';
        $dataRows = [
            Row::fromValues(['ods--11', 'ods--12']),
            Row::fromValues(['ods--21', 'ods--22', 'ods--23']),
        ];

        $numSheets = 2;
        $this->writeToMultipleSheetsInODSFile($dataRows, $numSheets, $fileName);

        for ($i = 1; $i <= $numSheets; ++$i) {
            foreach ($dataRows as $dataRow) {
                foreach ($dataRow->cells as $cell) {
                    $value = $cell->getValue();
                    self::assertIsScalar($value);
                    $this->assertValueWasWritten($fileName, (string) $value);
                }
            }
        }
    }

    #[DataProvider('provideAddRowShouldKeepTheSignOfIntervalsCases')]
    public function testAddRowShouldKeepTheSignOfIntervals(string $duration, bool $isNegative, string $expectedValue): void
    {
        $interval = new DateInterval($duration);
        $interval->invert = (int) $isNegative;

        $fileName = 'test_add_row_should_keep_the_sign_of_intervals.ods';
        $this->writeToODSFile([Row::fromValues([$interval])], $fileName);

        /** @var DOMElement $sheetXmlNode */
        $sheetXmlNode = $this->getSheetXmlNode($fileName, 1);
        $cellNode = $sheetXmlNode->getElementsByTagName('table-cell')->item(0);

        self::assertInstanceOf(DOMElement::class, $cellNode);
        self::assertSame($expectedValue, $cellNode->getAttribute('office:time-value'));
        self::assertSame($expectedValue, $cellNode->textContent);
    }

    public static function provideAddRowShouldKeepTheSignOfIntervalsCases(): iterable
    {
        return [
            'positive' => ['P1DT2H', false, 'P1DT2H'],
            'negative' => ['P1DT2H', true, '-P1DT2H'],
            'zero' => ['PT0S', false, 'PT0S'],
            'negative zero' => ['PT0S', true, 'PT0S'],
        ];
    }

    #[DataProvider('provideAddRowShouldKeepTheFractionalSecondsOfIntervalsCases')]
    public function testAddRowShouldKeepTheFractionalSecondsOfIntervals(DateInterval $interval, string $expectedValue): void
    {
        $fileName = 'test_add_row_should_keep_the_fractional_seconds_of_intervals.ods';
        $this->writeToODSFile([Row::fromValues([$interval])], $fileName);

        /** @var DOMElement $sheetXmlNode */
        $sheetXmlNode = $this->getSheetXmlNode($fileName, 1);
        $cellNode = $sheetXmlNode->getElementsByTagName('table-cell')->item(0);

        self::assertInstanceOf(DOMElement::class, $cellNode);
        self::assertSame($expectedValue, $cellNode->getAttribute('office:time-value'));
        self::assertSame($expectedValue, $cellNode->textContent);
    }

    public static function provideAddRowShouldKeepTheFractionalSecondsOfIntervalsCases(): iterable
    {
        $start = new DateTimeImmutable('2025-01-01 00:00:00', new DateTimeZone('UTC'));

        return [
            'fraction only' => [$start->diff($start->modify('+250 milliseconds')), 'PT0.25S'],
            'negative' => [$start->diff($start->modify('-250 milliseconds')), '-PT0.25S'],
            'all the microseconds' => [$start->diff($start->modify('+1 second +249 microseconds')), 'PT1.000249S'],
            'whole tens of seconds' => [$start->diff($start->modify('+10 seconds +500 milliseconds')), 'PT10.5S'],
            'no seconds' => [$start->diff($start->modify('+1 day +2 hours +500 milliseconds')), 'P1DT2H0.5S'],
            'no fraction' => [$start->diff($start->modify('+30 seconds')), 'PT30S'],
            'negative fraction, which a duration cannot have' => [DateInterval::createFromDateString('-250 milliseconds'), 'PT0S'],
        ];
    }

    public function testAddRowShouldSupportMultipleTypesOfData(): void
    {
        $fileName = 'test_add_row_should_support_multiple_types_of_data.ods';
        $dataRows = [
            Row::fromValues([
                'ods--11',
                true,
                '',
                0,
                10.2,
                null,
                new DateTimeImmutable('2020-03-04 05:06:07', new DateTimeZone('UTC')),
                new DateInterval('P1DT23S'),
            ]),
        ];

        $this->writeToODSFile($dataRows, $fileName);

        $this->assertValueWasWritten($fileName, 'ods--11');
        $this->assertValueWasWrittenToSheet($fileName, 1, 1); // true is converted to 1
        $this->assertValueWasWrittenToSheet($fileName, 1, 0);
        $this->assertValueWasWrittenToSheet($fileName, 1, 10.2);
        $this->assertValueWasWrittenToSheet($fileName, 1, '2020-03-04T05:06:07');
        $this->assertValueWasWrittenToSheet($fileName, 1, 'P1DT23S');
    }

    #[DataProvider('provideAddRowShouldWriteDatesAsTheyAreInTheirTimeZoneCases')]
    public function testAddRowShouldWriteDatesAsTheyAreInTheirTimeZone(DateTimeInterface $date, string $expectedValue): void
    {
        $fileName = 'test_add_row_should_write_dates_as_they_are_in_their_time_zone.ods';
        $this->writeToODSFile([Row::fromValues([$date])], $fileName);

        /** @var DOMElement $sheetXmlNode */
        $sheetXmlNode = $this->getSheetXmlNode($fileName, 1);
        $cellNode = $sheetXmlNode->getElementsByTagName('table-cell')->item(0);

        self::assertInstanceOf(DOMElement::class, $cellNode);
        self::assertSame($expectedValue, $cellNode->getAttribute('office:date-value'));
        self::assertSame($expectedValue, $cellNode->textContent);
    }

    public static function provideAddRowShouldWriteDatesAsTheyAreInTheirTimeZoneCases(): iterable
    {
        return [
            'UTC' => [new DateTimeImmutable('2025-01-01', new DateTimeZone('UTC')), '2025-01-01T00:00:00'],
            'east of UTC, winter' => [new DateTimeImmutable('2025-01-01', new DateTimeZone('Europe/Rome')), '2025-01-01T00:00:00'],
            'east of UTC, summer' => [new DateTime('2025-07-01 09:30:15', new DateTimeZone('Europe/Rome')), '2025-07-01T09:30:15'],
            'west of UTC' => [new DateTimeImmutable('2025-12-31 20:00:00', new DateTimeZone('America/New_York')), '2025-12-31T20:00:00'],
        ];
    }

    #[DataProvider('provideAddRowShouldUseNumberColumnsRepeatedForRepeatedValuesCases')]
    public function testAddRowShouldUseNumberColumnsRepeatedForRepeatedValues(Row $dataRow, int $expectedNumTableCells, int $expectedNumColumnsRepeated): void
    {
        $fileName = 'test_add_row_should_use_number_columns_repeated.ods';
        $this->writeToODSFile([$dataRow], $fileName);

        /** @var DOMElement $sheetXmlNode */
        $sheetXmlNode = $this->getSheetXmlNode($fileName, 1);
        $tableCellNodes = $sheetXmlNode->getElementsByTagName('table-cell');

        self::assertSame($expectedNumTableCells, $tableCellNodes->length);

        if (1 === $expectedNumTableCells) {
            $tableCellNode = $tableCellNodes->item(0);
            $numColumnsRepeated = (int) $tableCellNode->getAttribute('table:number-columns-repeated');
            self::assertSame($expectedNumColumnsRepeated, $numColumnsRepeated);
        } else {
            foreach ($tableCellNodes as $tableCellNode) {
                self::assertFalse($tableCellNode->hasAttribute('table:number-columns-repeated'));
            }
        }
    }

    public static function provideAddRowShouldUseNumberColumnsRepeatedForRepeatedValuesCases(): iterable
    {
        return [
            [Row::fromValues(['ods--11', 'ods--11', 'ods--11']), 1, 3],
            [Row::fromValues(['', '']), 1, 2],
            [Row::fromValues([true, true, true, true]), 1, 4],
            [Row::fromValues([1.1, 1.1]), 1, 2],
            [Row::fromValues(['foo', 'bar']), 2, 0],
        ];
    }

    public function testAddRowShouldWriteAllDigitsOfFloats(): void
    {
        $fileName = 'test_add_row_should_write_all_digits_of_floats.ods';

        $this->writeToODSFile([Row::fromValues([1234567890123.45])], $fileName);

        $this->assertValueWasWrittenToSheet($fileName, 1, '1234567890123.45');
    }

    public function testAddRowShouldSupportCellInError(): void
    {
        $fileName = 'test_add_row_should_support_cell_in_error.ods';

        $cell = new Cell\ErrorCell('#DIV/0', null);

        $row = new Row([$cell]);

        $this->writeToODSFile([$row], $fileName);

        $this->assertValueWasWritten($fileName, 'calcext:value-type="error"');
        $this->assertValueWasWritten($fileName, '<text:p>#DIV/0</text:p>');
    }

    #[DataProvider('provideAddRowShouldWriteFormulasCases')]
    public function testAddRowShouldWriteFormulas(
        string $formula,
        bool|DateInterval|DateTimeImmutable|float|int|string|null $computedValue,
        string $expectedCellXml
    ): void {
        $fileName = 'test_add_row_should_write_formulas.ods';

        $this->writeToODSFile([new Row([new Cell\FormulaCell($formula, $computedValue)])], $fileName);

        $this->assertValueWasWritten($fileName, '<table:table-cell table:style-name="ce1"'.$expectedCellXml.'</table:table-row>');
    }

    public static function provideAddRowShouldWriteFormulasCases(): iterable
    {
        yield 'no computed value' => ['=B1+1', null, ' table:formula="msoxl:=B1+1"/>'];

        yield 'special characters' => ['=IF(B1<2,"a & b","")', null, ' table:formula="msoxl:=IF(B1&lt;2,&quot;a &amp; b&quot;,&quot;&quot;)"/>'];

        yield 'integer' => ['=B1+1', 3, ' table:formula="msoxl:=B1+1" office:value-type="float" calcext:value-type="float" office:value="3"><text:p>3</text:p></table:table-cell>'];

        yield 'infinite float' => ['=B1+1', INF, ' table:formula="msoxl:=B1+1"/>'];

        yield 'not a number' => ['=B1+1', NAN, ' table:formula="msoxl:=B1+1"/>'];

        yield 'boolean' => ['=B1=1', true, ' table:formula="msoxl:=B1=1" office:value-type="boolean" calcext:value-type="boolean" office:boolean-value="true"><text:p>1</text:p></table:table-cell>'];

        yield 'string starting with an equals sign' => ['=B1', '=a', ' table:formula="msoxl:=B1" office:value-type="string" calcext:value-type="string"><text:p>=a</text:p></table:table-cell>'];

        yield 'date' => ['=B1', new DateTimeImmutable('2020-03-04 06:00:00'), ' table:formula="msoxl:=B1" office:value-type="date" calcext:value-type="date" office:date-value="2020-03-04T06:00:00"><text:p>2020-03-04T06:00:00</text:p></table:table-cell>'];

        yield 'interval' => ['=B1', new DateInterval('PT6H'), ' table:formula="msoxl:=B1" office:value-type="time" office:time-value="PT6H"><text:p>PT6H</text:p></table:table-cell>'];
    }

    public function testAddRowShouldNotMergeFormulasWithTheSameText(): void
    {
        $fileName = 'test_add_row_should_not_merge_formulas_with_the_same_text.ods';

        $this->writeToODSFile([new Row([
            new Cell\StringCell('=D1'),
            new Cell\FormulaCell('=D1', 1),
            new Cell\FormulaCell('=D1', 2),
            new Cell\StringCell('=D1'),
        ])], $fileName);

        $sheetXmlNode = $this->getSheetXmlNode($fileName, 1);
        self::assertInstanceOf(DOMElement::class, $sheetXmlNode);

        $cells = [];
        foreach ($sheetXmlNode->getElementsByTagName('table-cell') as $cellNode) {
            self::assertFalse($cellNode->hasAttribute('table:number-columns-repeated'));
            $cells[] = [$cellNode->getAttribute('table:formula'), $cellNode->textContent];
        }

        self::assertSame([['', '=D1'], ['msoxl:=D1', '1'], ['msoxl:=D1', '2'], ['', '=D1']], $cells);
    }

    public function testAddRowShouldKeepDifferentErrorsApart(): void
    {
        $fileName = 'test_add_row_should_keep_different_errors_apart.ods';

        $this->writeToODSFile([new Row([
            new Cell\ErrorCell('#DIV/0!'),
            new Cell\ErrorCell('#DIV/0!'),
            new Cell\ErrorCell('#N/A'),
            new Cell\EmptyCell(null),
            new Cell\StringCell('#N/A'),
            new Cell\ErrorCell('#N/A'),
        ])], $fileName);

        $sheetXmlNode = $this->getSheetXmlNode($fileName, 1);
        self::assertInstanceOf(DOMElement::class, $sheetXmlNode);

        $cells = [];
        foreach ($sheetXmlNode->getElementsByTagName('table-cell') as $cellNode) {
            $cells[] = [
                $cellNode->getAttribute('calcext:value-type'),
                $cellNode->textContent,
                $cellNode->getAttribute('table:number-columns-repeated'),
            ];
        }

        self::assertSame([
            ['error', '#DIV/0!', '2'],
            ['error', '#N/A', ''],
            ['', '', ''],
            ['string', '#N/A', ''],
            ['error', '#N/A', ''],
        ], $cells);
    }

    public function testAddRowShouldEscapeErrors(): void
    {
        $fileName = 'test_add_row_should_escape_errors.ods';

        $this->writeToODSFile([new Row([new Cell\ErrorCell('<a & b>')])], $fileName);

        $this->assertValueWasWritten($fileName, '<text:p>&lt;a &amp; b&gt;</text:p>');
    }

    public function testAddRowShouldWriteGivenDataToTheCorrectSheet(): void
    {
        $fileName = 'test_add_row_should_write_given_data_to_the_correct_sheet.ods';
        $dataRowsSheet1 = [
            Row::fromValues(['ods--sheet1--11', 'ods--sheet1--12']),
            Row::fromValues(['ods--sheet1--21', 'ods--sheet1--22', 'ods--sheet1--23']),
        ];
        $dataRowsSheet2 = [
            Row::fromValues(['ods--sheet2--11', 'ods--sheet2--12']),
            Row::fromValues(['ods--sheet2--21', 'ods--sheet2--22', 'ods--sheet2--23']),
        ];
        $dataRowsSheet1Again = [
            Row::fromValues(['ods--sheet1--31', 'ods--sheet1--32']),
            Row::fromValues(['ods--sheet1--41', 'ods--sheet1--42', 'ods--sheet1--43']),
        ];

        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $writer->addRows($dataRowsSheet1);

        $writer->addNewSheetAndMakeItCurrent();
        $writer->addRows($dataRowsSheet2);

        $firstSheet = $writer->getSheets()[0];
        $writer->setCurrentSheet($firstSheet);

        $writer->addRows($dataRowsSheet1Again);

        $writer->close();

        foreach ($dataRowsSheet1 as $dataRow) {
            foreach ($dataRow->cells as $cell) {
                $this->assertValueWasWrittenToSheet($fileName, 1, $cell->getValue(), 'Data should have been written in Sheet 1');
            }
        }
        foreach ($dataRowsSheet2 as $dataRow) {
            foreach ($dataRow->cells as $cell) {
                $this->assertValueWasWrittenToSheet($fileName, 2, $cell->getValue(), 'Data should have been written in Sheet 2');
            }
        }
        foreach ($dataRowsSheet1Again as $dataRow) {
            foreach ($dataRow->cells as $cell) {
                $this->assertValueWasWrittenToSheet($fileName, 1, $cell->getValue(), 'Data should have been written in Sheet 1');
            }
        }
    }

    public function testAddRowShouldAutomaticallyCreateNewSheetsIfMaxRowsReachedAndOptionTurnedOn(): void
    {
        $fileName = 'test_add_row_should_automatically_create_new_sheets_if_max_rows_reached_and_option_turned_on.ods';
        $dataRows = [
            Row::fromValues(['ods--sheet1--11', 'ods--sheet1--12']),
            Row::fromValues(['ods--sheet1--21', 'ods--sheet1--22', 'ods--sheet1--23']),
            Row::fromValues(['ods--sheet2--11', 'ods--sheet2--12']), // this should be written in a new sheet
        ];

        // set the maxRowsPerSheet limit to 2
        ReflectionHelper::setStaticValue(WorkbookManager::class, 'maxRowsPerWorksheet', 2);

        $writer = $this->writeToODSFile($dataRows, $fileName, true);
        self::assertCount(2, $writer->getSheets(), '2 sheets should have been created.');

        $this->assertValueWasNotWrittenToSheet($fileName, 1, 'ods--sheet2--11');
        $this->assertValueWasWrittenToSheet($fileName, 2, 'ods--sheet2--11');

        ReflectionHelper::reset();
    }

    public function testAddRowShouldNotCreateNewSheetsIfMaxRowsReachedAndOptionTurnedOff(): void
    {
        $fileName = 'test_add_row_should_not_create_new_sheets_if_max_rows_reached_and_option_turned_off.ods';
        $dataRows = [
            Row::fromValues(['ods--sheet1--11', 'ods--sheet1--12']),
            Row::fromValues(['ods--sheet1--21', 'ods--sheet1--22', 'ods--sheet1--23']),
            Row::fromValues(['ods--sheet1--31', 'ods--sheet1--32']), // this should NOT be written in a new sheet
        ];

        // set the maxRowsPerSheet limit to 2
        ReflectionHelper::setStaticValue(WorkbookManager::class, 'maxRowsPerWorksheet', 2);

        $writer = $this->writeToODSFile($dataRows, $fileName, false);
        self::assertCount(1, $writer->getSheets(), 'Only 1 sheet should have been created.');

        $this->assertValueWasNotWrittenToSheet($fileName, 1, 'ods--sheet1--31');

        ReflectionHelper::reset();
    }

    public function testAddRowShouldEscapeHtmlSpecialCharacters(): void
    {
        $fileName = 'test_add_row_should_escape_html_special_characters.ods';
        $dataRows = [
            Row::fromValues(['I\'m in "great" mood', 'This <must> be escaped & tested']),
        ];

        $this->writeToODSFile($dataRows, $fileName);

        $this->assertValueWasWritten($fileName, 'I&apos;m in &quot;great&quot; mood', 'Quotes should be escaped');
        $this->assertValueWasWritten($fileName, 'This &lt;must&gt; be escaped &amp; tested', '<, > and & should be escaped');
    }

    public function testAddRowShouldKeepNewLines(): void
    {
        $fileName = 'test_add_row_should_keep_new_lines.ods';
        $this->writeToODSFile([Row::fromValues(["I have\na dream"])], $fileName);

        $this->assertValueWasWrittenToSheet($fileName, 1, 'I have');
        $this->assertValueWasWrittenToSheet($fileName, 1, 'a dream');
    }

    public function testAddRowShouldNotDoubleCRLFNewLines(): void
    {
        $fileName = 'test_add_row_should_not_double_crlf_new_lines.ods';
        $this->writeToODSFile([Row::fromValues(["a\r\nb", "c\rd", "e\r\n\r\nf", "\r\ng\r\n"])], $fileName);

        $xml = $this->getSheetXmlNodeAsString($fileName, 1);
        self::assertStringContainsString('<text:p>a</text:p><text:p>b</text:p>', $xml);
        self::assertStringContainsString('<text:p>c</text:p><text:p>d</text:p>', $xml);
        self::assertStringContainsString('<text:p>e</text:p><text:p/><text:p>f</text:p>', $xml);
        self::assertStringContainsString('<text:p/><text:p>g</text:p><text:p/>', $xml);

        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $reader = new Reader();
        $reader->open($resourcePath);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        self::assertSame([["a\nb", "c\nd", "e\n\nf", "\ng\n"]], $rows);
    }

    public function testAddRowShouldKeepWhitespace(): void
    {
        $fileName = 'test_add_row_should_keep_whitespace.ods';
        $values = ['a b', 'a  b', ' a', 'a   ', "a\tb", " \t ", '  ', "a \n  b"];
        $this->writeToODSFile([Row::fromValues($values)], $fileName);

        $xml = $this->getSheetXmlNodeAsString($fileName, 1);
        self::assertStringContainsString('<text:p>a b</text:p>', $xml);
        self::assertStringContainsString('<text:p>a<text:s text:c="2"/>b</text:p>', $xml);
        self::assertStringContainsString('<text:p><text:s text:c="1"/>a</text:p>', $xml);
        self::assertStringContainsString('<text:p>a<text:s text:c="3"/></text:p>', $xml);
        self::assertStringContainsString('<text:p>a<text:tab/>b</text:p>', $xml);
        self::assertStringContainsString('<text:p><text:s text:c="1"/><text:tab/><text:s text:c="1"/></text:p>', $xml);
        self::assertStringContainsString('<text:p><text:s text:c="2"/></text:p>', $xml);
        self::assertStringContainsString('<text:p>a<text:s text:c="1"/></text:p><text:p><text:s text:c="2"/>b</text:p>', $xml);

        $reader = new Reader();
        $reader->open((new TestUsingResource())->getGeneratedResourcePath($fileName));
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        self::assertSame([$values], $rows);
    }

    public function testAddRowShouldCollapseVisibilityOfHiddenRowsOnly(): void
    {
        $fileName = 'test_add_row_should_collapse_visibility_of_hidden_rows_only.ods';
        $this->writeToODSFile([
            Row::fromValues(['ods--11']),
            Row::fromValues(['ods--21'], hidden: true),
            Row::fromValues(['ods--31'], collapsed: true),
        ], $fileName);

        $visibilities = [];
        foreach ($this->getSheetXmlNode($fileName, 1)->childNodes as $node) {
            if ($node instanceof DOMElement && 'table:table-row' === $node->nodeName) {
                $visibilities[$node->textContent] = $node->getAttribute('table:visibility');
            }
        }

        self::assertSame(
            ['ods--11' => '', 'ods--21' => 'collapse', 'ods--31' => ''],
            $visibilities,
            'Only hidden rows must be collapsed: a collapsed row stays visible, it only marks its group as collapsed.'
        );
    }

    public function testGeneratedFileShouldHaveTheCorrectMimeType(): void
    {
        $fileName = 'test_mime_type.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $this->writeToODSFile([Row::fromValues(['foo'])], $fileName);

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        self::assertSame('application/vnd.oasis.opendocument.spreadsheet', $finfo->file($resourcePath));
    }

    public function testShouldSetOptionWithGetter(): void
    {
        $options = new Options(
            DEFAULT_COLUMN_WIDTH: (float) random_int(100, 199),
            tempFolder: (new TestUsingResource())->getTempFolderPath(),
        );
        $writer = new Writer($options);

        self::assertSame($options->DEFAULT_COLUMN_WIDTH, $writer->getOptions()->DEFAULT_COLUMN_WIDTH);
    }

    public function testSetAutofilterShouldWriteCorrectData(): void
    {
        $fileName = 'test_set_autofilter_should_write_correct_data.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->getCurrentSheet()->setName('Sheet First');
        $autoFilter = new AutoFilter(0, 1, 3, 3);
        $writer->getCurrentSheet()->setAutoFilter($autoFilter);
        $writer->close();

        $xmlReader = new XMLReader();
        $xmlReader->openFileInZip($resourcePath, 'content.xml');
        $xmlReader->readUntilNodeFound('table:database-ranges');

        $sheetXmlNode = $xmlReader->expand();
        self::assertInstanceOf(DOMElement::class, $sheetXmlNode);

        $databaseRangeNodes = $sheetXmlNode->getElementsByTagName('database-range');
        self::assertSame(1, $databaseRangeNodes->length);

        $databaseRangeNode = $databaseRangeNodes->item(0);
        $targetRangeAddress = $databaseRangeNode->getAttribute('table:target-range-address');
        self::assertSame("'Sheet First'.A1:'Sheet First'.D3", $targetRangeAddress);
    }

    public function testRemoveAutofilterShouldDeleteDatabaseRangesTag(): void
    {
        $fileName = 'test_remove_autofilter_should_delete_all_database_range_tag.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $autoFilter = new AutoFilter(0, 1, 3, 3);
        $writer->getCurrentSheet()->setAutoFilter($autoFilter);
        $writer->close();

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->getCurrentSheet()->setAutoFilter(null);
        $writer->close();

        $xmlReader = new XMLReader();
        $xmlReader->openFileInZip($resourcePath, 'content.xml');
        $foundDatabaseRanges = $xmlReader->readUntilNodeFound('table:database-ranges');
        self::assertFalse($foundDatabaseRanges);
    }

    public function testAddAutofilterToTwoSheetsShouldWriteCorrectData(): void
    {
        $fileName = 'test_add_autofilter_to_two_sheets_should-write-correct-data.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $autoFilter1 = new AutoFilter(0, 1, 3, 3);
        $writer->getCurrentSheet()->setAutoFilter($autoFilter1);
        $writer->addNewSheetAndMakeItCurrent();
        $autoFilter2 = new AutoFilter(0, 1, 26, 11);
        $writer->getCurrentSheet()->setAutoFilter($autoFilter2);
        $writer->close();

        $xmlReader = new XMLReader();
        $xmlReader->openFileInZip($resourcePath, 'content.xml');
        $xmlReader->readUntilNodeFound('table:database-ranges');

        $sheetXmlNode = $xmlReader->expand();
        self::assertInstanceOf(DOMElement::class, $sheetXmlNode);

        $databaseRangeNodes = $sheetXmlNode->getElementsByTagName('database-range');
        self::assertSame(2, $databaseRangeNodes->length);

        $databaseRangeFirstNode = $databaseRangeNodes->item(0);
        $targetRangeAddress = $databaseRangeFirstNode->getAttribute('table:target-range-address');
        self::assertSame("'Sheet1'.A1:'Sheet1'.D3", $targetRangeAddress);

        $databaseRangeSecondNode = $databaseRangeNodes->item(1);
        $targetRangeAddress = $databaseRangeSecondNode->getAttribute('table:target-range-address');
        self::assertSame("'Sheet2'.A1:'Sheet2'.AA11", $targetRangeAddress);
    }

    public function testAutoFilterShouldEscapeQuotesOfSheetName(): void
    {
        $fileName = 'test_autofilter_should_escape_quotes_of_sheet_name.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->getCurrentSheet()->setName("Bob's sales");
        $writer->getCurrentSheet()->setAutoFilter(new AutoFilter(0, 1, 3, 3));
        $writer->close();

        $xmlReader = new XMLReader();
        $xmlReader->openFileInZip($resourcePath, 'content.xml');
        $xmlReader->readUntilNodeFound('table:database-range');

        self::assertSame("'Bob''s sales'.A1:'Bob''s sales'.D3", $xmlReader->getAttribute('table:target-range-address'));
    }

    public function testWriteImageCellShouldThrowException(): void
    {
        $fileName = 'test_image_cell_throws.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $this->expectException(UnsupportedTypeException::class);
        $writer->addRow(new Row([new ImageCell($this->testImagePath, 1, 1)]));
    }

    public function testWriteTextRunCellShouldThrowException(): void
    {
        $fileName = 'test_text_run_cell_throws.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $writer = new Writer($options);
        $writer->openToFile($resourcePath);

        $this->expectException(UnsupportedTypeException::class);
        $writer->addRow(new Row([Cell::fromValue([new TextRun('Hello')])]));
    }

    public function testCompressionLevelAcceptsZeroToNine(): void
    {
        self::assertNull((new Options())->compressionLevel);
        self::assertSame(0, (new Options(compressionLevel: 0))->compressionLevel);
        self::assertSame(9, (new Options(compressionLevel: 9))->compressionLevel);
    }

    public function testCompressionLevelMustBeBetweenZeroAndNine(): void
    {
        foreach ([-1, 10] as $compressionLevel) {
            try {
                new Options(compressionLevel: $compressionLevel);
                self::fail(\sprintf('Compression level %d should have been rejected', $compressionLevel));
            } catch (InvalidArgumentException $exception) {
                self::assertSame(\sprintf('Compression level must be between 0 and 9, %d given', $compressionLevel), $exception->getMessage());
            }
        }
    }

    public function testCompressionLevelIsAppliedToTheContent(): void
    {
        $dataRows = [];
        for ($i = 0; $i < 2000; ++$i) {
            $dataRows[] = Row::fromValues(['row '.$i, 'some repeated text', $i * 7, 'more repeated text '.($i % 13)]);
        }

        $sizes = [];
        foreach ([1, 9] as $compressionLevel) {
            $fileName = \sprintf('test_compression_level_%d.ods', $compressionLevel);
            $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

            $writer = new Writer(new Options(
                tempFolder: (new TestUsingResource())->getTempFolderPath(),
                compressionLevel: $compressionLevel,
            ));
            $writer->openToFile($resourcePath);
            $writer->addRows($dataRows);
            $writer->close();

            $zip = new ZipArchive();
            $zip->open($resourcePath);
            $stat = $zip->statName('content.xml');
            $zip->close();

            self::assertIsArray($stat);
            self::assertSame(ZipArchive::CM_DEFLATE, $stat['comp_method']);
            $sizes[$compressionLevel] = $stat['comp_size'];
        }

        self::assertGreaterThan($sizes[9], $sizes[1], 'Level 1 should compress the content less tightly than level 9');
    }

    public function testMimeTypeStaysUncompressedWithACompressionLevel(): void
    {
        $fileName = 'test_compression_level_mime_type.ods';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $writer = new Writer(new Options(
            tempFolder: (new TestUsingResource())->getTempFolderPath(),
            compressionLevel: 1,
        ));
        $writer->openToFile($resourcePath);
        $writer->addRow(Row::fromValues(['foo']));
        $writer->close();

        $zip = new ZipArchive();
        $zip->open($resourcePath);
        $stat = $zip->statIndex(0);
        $zip->close();

        self::assertIsArray($stat);
        self::assertSame('mimetype', $stat['name']);
        self::assertSame(ZipArchive::CM_STORE, $stat['comp_method']);

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        self::assertSame('application/vnd.oasis.opendocument.spreadsheet', $finfo->file($resourcePath));
    }

    /**
     * @param Row[] $allRows
     */
    private function writeToODSFile(
        array $allRows,
        string $fileName,
        ?bool $shouldCreateSheetsAutomatically = null
    ): Writer {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $options = ['tempFolder' => (new TestUsingResource())->getTempFolderPath()];
        if (null !== $shouldCreateSheetsAutomatically) {
            $options['SHOULD_CREATE_NEW_SHEETS_AUTOMATICALLY'] = $shouldCreateSheetsAutomatically;
        }
        $writer = new Writer(new Options(...$options));

        $writer->openToFile($resourcePath);
        $writer->addRows($allRows);
        $writer->close();

        return $writer;
    }

    /**
     * @param Row[] $allRows
     */
    private function writeToMultipleSheetsInODSFile(
        array $allRows,
        int $numSheets,
        string $fileName,
        ?bool $shouldCreateSheetsAutomatically = null
    ): Writer {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $optionsArray = [
            'tempFolder' => (new TestUsingResource())->getTempFolderPath(),
        ];

        if (null !== $shouldCreateSheetsAutomatically) {
            $optionsArray['SHOULD_CREATE_NEW_SHEETS_AUTOMATICALLY'] = $shouldCreateSheetsAutomatically;
        }

        $writer = new Writer(new Options(...$optionsArray));

        $writer->openToFile($resourcePath);
        $writer->addRows($allRows);

        for ($i = 1; $i < $numSheets; ++$i) {
            $writer->addNewSheetAndMakeItCurrent();
            $writer->addRows($allRows);
        }

        $writer->close();

        return $writer;
    }

    private function assertValueWasWritten(string $fileName, string $value, string $message = ''): void
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $pathToContentFile = $resourcePath.'#content.xml';
        $xmlContents = file_get_contents('zip://'.$pathToContentFile);

        self::assertNotFalse($xmlContents);
        self::assertStringContainsString($value, $xmlContents, $message);
    }

    /**
     * @param mixed $value
     */
    private function assertValueWasWrittenToSheet(string $fileName, int $sheetIndex, $value, string $message = ''): void
    {
        $sheetXmlAsString = $this->getSheetXmlNodeAsString($fileName, $sheetIndex);
        $valueAsXmlString = "<text:p>{$value}</text:p>";

        self::assertStringContainsString($valueAsXmlString, $sheetXmlAsString, $message);
    }

    /**
     * @param mixed $value
     */
    private function assertValueWasNotWrittenToSheet(string $fileName, int $sheetIndex, $value, string $message = ''): void
    {
        $sheetXmlAsString = $this->getSheetXmlNodeAsString($fileName, $sheetIndex);
        $valueAsXmlString = "<text:p>{$value}</text:p>";

        self::assertStringNotContainsString($valueAsXmlString, $sheetXmlAsString, $message);
    }

    private function getSheetXmlNode(string $fileName, int $sheetIndex): DOMNode
    {
        $xmlReader = $this->moveReaderToCorrectTableNode($fileName, $sheetIndex);

        $DOMNode = $xmlReader->expand();
        self::assertNotFalse($DOMNode);

        return $DOMNode;
    }

    private function getSheetXmlNodeAsString(string $fileName, int $sheetIndex): string
    {
        $xmlReader = $this->moveReaderToCorrectTableNode($fileName, $sheetIndex);

        return $xmlReader->readOuterXml();
    }

    private function moveReaderToCorrectTableNode(string $fileName, int $sheetIndex): XMLReader
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $xmlReader = new XMLReader();
        $xmlReader->openFileInZip($resourcePath, 'content.xml');
        $xmlReader->readUntilNodeFound('table:table');

        for ($i = 1; $i < $sheetIndex; ++$i) {
            $xmlReader->readUntilNodeFound('table:table');
        }

        return $xmlReader;
    }
}
