<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX;

use DateInterval;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactory;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\MemoryLimit;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * @internal
 */
final class ReaderTest extends TestCase
{
    #[DataProvider('provideReadShouldThrowExceptionCases')]
    public function testReadShouldThrowException(string $filePath): void
    {
        $this->expectException(IOException::class);

        // using @ to prevent warnings/errors from being displayed
        @$this->getAllRowsForFile($filePath);
    }

    #[DataProvider('provideReadShouldThrowExceptionCases')]
    public function testReadShouldThrowExceptionWithMergeCells(string $filePath): void
    {
        $this->expectException(IOException::class);

        $this->getAllRowsForFile($filePath, [
            'SHOULD_LOAD_MERGE_CELLS' => true,
        ]);
    }

    public static function provideReadShouldThrowExceptionCases(): iterable
    {
        return [
            ['/path/to/fake/file.xlsx'],
            ['file_with_no_sheets_in_workbook_xml.xlsx'],
            ['file_with_sheet_xml_not_matching_content_types.xlsx'],
            ['file_corrupted.xlsx'],
        ];
    }

    #[DataProvider('provideReadForAllWorksheetsCases')]
    public function testReadForAllWorksheets(string $resourceName, int $expectedNumOfRows, int $expectedNumOfCellsPerRow): void
    {
        $allRows = $this->getAllRowsForFile($resourceName);

        self::assertCount($expectedNumOfRows, $allRows, "There should be {$expectedNumOfRows} rows");
        foreach ($allRows as $row) {
            self::assertCount($expectedNumOfCellsPerRow, $row, "There should be {$expectedNumOfCellsPerRow} cells for every row");
        }
    }

    #[DataProvider('provideReadForAllWorksheetsCases')]
    public function testReadForAllWorksheetsWithFileBasedCachingStrategy(string $resourceName, int $expectedNumOfRows, int $expectedNumOfCellsPerRow): void
    {
        $allRows = $this->getAllRowsForFile($resourceName, [], new CachingStrategyFactory(new MemoryLimit('1b')));

        self::assertCount($expectedNumOfRows, $allRows, "There should be {$expectedNumOfRows} rows");
        foreach ($allRows as $row) {
            self::assertCount($expectedNumOfCellsPerRow, $row, "There should be {$expectedNumOfCellsPerRow} cells for every row");
        }
    }

    public static function provideReadForAllWorksheetsCases(): iterable
    {
        return [
            ['one_sheet_with_shared_strings.xlsx', 5, 5],
            ['one_sheet_with_inline_strings.xlsx', 5, 5],
            ['two_sheets_with_shared_strings.xlsx', 10, 5],
            ['two_sheets_with_inline_strings.xlsx', 10, 5],
        ];
    }

    public function testReadShouldSupportInlineStringsWithMultipleValueNodes(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_multiple_value_nodes_in_inline_strings.xlsx');

        $expectedRows = [
            ['VALUE 1 VALUE 2 VALUE 3 VALUE 4', 's1 - B1'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportSheetsDefinitionInRandomOrder(): void
    {
        $allRows = $this->getAllRowsForFile('two_sheets_with_sheets_definition_in_reverse_order.xlsx');

        $expectedRows = [
            ['s1 - A1', 's1 - B1', 's1 - C1', 's1 - D1', 's1 - E1'],
            ['s1 - A2', 's1 - B2', 's1 - C2', 's1 - D2', 's1 - E2'],
            ['s1 - A3', 's1 - B3', 's1 - C3', 's1 - D3', 's1 - E3'],
            ['s1 - A4', 's1 - B4', 's1 - C4', 's1 - D4', 's1 - E4'],
            ['s1 - A5', 's1 - B5', 's1 - C5', 's1 - D5', 's1 - E5'],
            ['s2 - A1', 's2 - B1', 's2 - C1', 's2 - D1', 's2 - E1'],
            ['s2 - A2', 's2 - B2', 's2 - C2', 's2 - D2', 's2 - E2'],
            ['s2 - A3', 's2 - B3', 's2 - C3', 's2 - D3', 's2 - E3'],
            ['s2 - A4', 's2 - B4', 's2 - C4', 's2 - D4', 's2 - E4'],
            ['s2 - A5', 's2 - B5', 's2 - C5', 's2 - D5', 's2 - E5'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportPrefixedXMLFiles(): void
    {
        // The XML files of this spreadsheet are prefixed.
        // For instance, they use "<x:sheet>" instead of "<sheet>", etc.
        $allRows = $this->getAllRowsForFile('sheet_with_prefixed_xml_files.xlsx');

        $expectedRows = [
            ['s1 - A1', 's1 - B1', 's1 - C1'],
            ['s1 - A2', 's1 - B2', 's1 - C2'],
            ['s1 - A3', 's1 - B3', 's1 - C3'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportPrefixedSharedStringsXML(): void
    {
        // The sharedStrings.xml file of this spreadsheet is prefixed.
        // For instance, they use "<x:sst>" instead of "<sst>", etc.
        $allRows = $this->getAllRowsForFile('sheet_with_prefixed_shared_strings_xml.xlsx');

        $expectedRows = [
            ['s1--A1', 's1--B1', 's1--C1', 's1--D1', 's1--E1'],
            ['s1--A2', 's1--B2', 's1--C2', 's1--D2', 's1--E2'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportSheetWithSharedStringsMissingUniqueCountAttribute(): void
    {
        $allRows = $this->getAllRowsForFile('one_sheet_with_shared_strings_missing_unique_count.xlsx');

        $expectedRows = [
            ['s1--A1', 's1--B1'],
            ['s1--A2', 's1--B2'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportSheetWithSharedStringsMissingUniqueCountAndCountAttributes(): void
    {
        $allRows = $this->getAllRowsForFile('one_sheet_with_shared_strings_missing_unique_count_and_count.xlsx');

        $expectedRows = [
            ['s1--A1', 's1--B1'],
            ['s1--A2', 's1--B2'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportSheetWithSharedStringsUnderstatedUniqueCountAttribute(): void
    {
        $allRows = $this->getAllRowsForFile('one_sheet_with_shared_strings_understated_unique_count.xlsx');

        $expectedRows = [
            ['s1--A1', 's1--B1', 's1--C1', 's1--D1', 's1--E1'],
            ['s1--A2', 's1--B2', 's1--C2', 's1--D2', 's1--E2'],
            ['s1--A3', 's1--B3', 's1--C3', 's1--D3', 's1--E3'],
            ['s1--A4', 's1--B4', 's1--C4', 's1--D4', 's1--E4'],
            ['s1--A5', 's1--B5', 's1--C5', 's1--D5', 's1--E5'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportFilesWithoutSharedStringsFile(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_no_shared_strings_file.xlsx');

        $expectedRows = [
            [10, 11],
            [20, 21],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportFilesWithCapitalSharedStringsFileName(): void
    {
        $allRows = $this->getAllRowsForFile('one_sheet_with_capital_shared_strings_filename.xlsx');

        $expectedRows = [
            ['s1--A1', 's1--B1', 's1--C1', 's1--D1', 's1--E1'],
            ['s1--A2', 's1--B2', 's1--C2', 's1--D2', 's1--E2'],
            ['s1--A3', 's1--B3', 's1--C3', 's1--D3', 's1--E3'],
            ['s1--A4', 's1--B4', 's1--C4', 's1--D4', 's1--E4'],
            ['s1--A5', 's1--B5', 's1--C5', 's1--D5', 's1--E5'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportFilesWithoutCellReference(): void
    {
        // file where the cell definition does not have a "r" attribute
        // as in <c r="A1">...</c>
        $allRows = $this->getAllRowsForFile('sheet_with_missing_cell_reference.xlsx');

        $expectedRows = [
            ['s1--A1'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportFilesWithRowsNotStartingAtColumnA(): void
    {
        // file where the row starts at column C:
        // <row r="1"><c r="C1" s="0" t="s"><v>0</v></c>...
        $allRows = $this->getAllRowsForFile('sheet_with_row_not_starting_at_column_a.xlsx');

        $expectedRows = [
            ['', '', 's1--C1', 's1--D1', 's1--E1'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportAllCellTypes(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $allRows = $this->getAllRowsForFile('sheet_with_all_cell_types.xlsx');

        $expectedRows = [
            [
                's1--A1', 's1--A2',
                false, true,
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2015-06-03 13:21:58'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2015-06-01 00:00:00'),
                10, 10.43,
                null,
                'weird string', // valid 'str' string
                null, // invalid date
            ],
        ];
        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadShouldSupportNumericDurationsFormattedDifferentlyAsDateInterval(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $allRows = $this->getAllRowsForFile('sheet_with_same_numeric_value_durations_formatted_differently.xlsx');

        self::assertEquals(array_fill(0, 12, new DateInterval('PT3H7M5S')), $allRows[1]);
        self::assertEquals(array_fill(0, 12, new DateInterval('PT0H7M5S')), $allRows[2]);
        self::assertEquals(array_fill(0, 12, new DateInterval('PT0H0M5S')), $allRows[3]);
    }

    public function testReadShouldSupportNumericDurationsFormattedDifferentlyAsFormattedString(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $allRows = $this->getAllRowsForFile('sheet_with_same_numeric_value_durations_formatted_differently.xlsx', [
            'SHOULD_FORMAT_DATES' => true,
        ]);
        self::assertEquals([
            '03',
            '03:07',
            '03:07:05',
            '3',
            '3:07',
            '3:07:05',
            '187',
            '187:05',
            '187',
            '187:05',
            '11225',
            '11225',
        ], $allRows[1]);
        self::assertEquals([
            '00',
            '00:07',
            '00:07:05',
            '0',
            '0:07',
            '0:07:05',
            '07',
            '07:05',
            '7',
            '7:05',
            '425',
            '425',
        ], $allRows[2]);
        self::assertEquals([
            '00',
            '00:00',
            '00:00:05',
            '0',
            '0:00',
            '0:00:05',
            '00',
            '00:05',
            '0',
            '0:05',
            '05',
            '5',
        ], $allRows[3]);
    }

    public function testReadShouldKeepTheFractionalSecondsOfDurations(): void
    {
        // The cells of each row have the same value and these formats:
        // "[h]:mm:ss", "[h]:mm:ss.000", "[mm]:ss.0", "[s].00", "[h]:mm:ss.00;@"
        $fileName = 'sheet_with_durations_with_fractional_seconds.xlsx';

        $intervals = [];
        foreach ($this->getAllRowsForFile($fileName) as $row) {
            foreach ($row as $value) {
                self::assertInstanceOf(DateInterval::class, $value);
                $intervals[] = $value->format('%r%h:%I:%S.%F');
            }
        }
        self::assertSame([
            ...array_fill(0, 5, '1:30:00.760000'),
            ...array_fill(0, 5, '-0:00:01.260000'),
            ...array_fill(0, 5, '0:01:00.000000'), // 59.9996 seconds
        ], $intervals);

        self::assertSame([
            ['1:30:01', '1:30:00.760', '90:00.8', '5400.76', '1:30:00.76'],
            ['-0:00:01', '-0:00:01.260', '-00:01.3', '-1.26', '-0:00:01.26'],
            ['0:01:00', '0:01:00.000', '01:00.0', '60.00', '0:01:00.00'],
        ], $this->getAllRowsForFile($fileName, ['SHOULD_FORMAT_DATES' => true]));
    }

    public function testReadShouldSupportDurationFormatsWithSeveralSections(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_duration_formats_with_several_sections.xlsx');

        $negativeInterval = new DateInterval('PT6H0M0S');
        $negativeInterval->invert = 1;

        // "[h]:mm:ss;@", "[h]:mm;@", "[mm]:ss;@", "[h]:mm;[Red]-[h]:mm", "yyyy-mm-dd;@"
        $expectedRows = [
            [...array_fill(0, 4, new DateInterval('PT37H30M55S')), new DateTimeImmutable('2024-01-15 00:00:00')],
            [...array_fill(0, 4, $negativeInterval), new DateTimeImmutable('2024-01-15 00:00:00')],
        ];
        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadShouldFormatDurationFormatsWithSeveralSectionsIfSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_duration_formats_with_several_sections.xlsx', [
            'SHOULD_FORMAT_DATES' => true,
        ]);

        // "[h]:mm:ss;@", "[h]:mm;@", "[mm]:ss;@", "[h]:mm;[Red]-[h]:mm", "yyyy-mm-dd;@"
        $expectedRows = [
            ['37:30:55', '37:30', '2250:55', '37:30', '2024-01-15'],
            ['-6:00:00', '-6:00', '-360:00', '-6:00', '2024-01-15'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportNumericTimestampFormattedDifferentlyAsDate(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $allRows = $this->getAllRowsForFile('sheet_with_same_numeric_value_date_formatted_differently.xlsx');

        $expectedDate = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2015-01-01 00:00:00');
        $expectedRows = [
            array_fill(0, 10, $expectedDate),
            array_fill(0, 10, $expectedDate),
            array_fill(0, 10, $expectedDate),
            [...array_fill(0, 7, $expectedDate), '', '', ''],
        ];

        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadShouldSupportDifferentDatesAsNumericTimestamp(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $allRows = $this->getAllRowsForFile('sheet_with_different_numeric_value_dates.xlsx');

        $expectedRows = [
            [
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2015-09-01 00:00:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2015-09-02 00:00:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2015-09-01 22:23:00'),
            ],
            [
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1900-02-27 23:59:59'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1900-03-01 00:00:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1900-02-28 11:00:00'),
            ],
        ];
        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadShouldSupportDifferentDatesAsNumericTimestampWith1904Calendar(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $allRows = $this->getAllRowsForFile('sheet_with_different_numeric_value_dates_1904_calendar.xlsx');

        $expectedRows = [
            [
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2019-09-02 00:00:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2019-09-03 00:00:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2019-09-02 22:23:00'),
            ],
            [
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1904-02-29 23:59:59'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1904-03-02 00:00:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1904-03-01 11:00:00'),
            ],
        ];
        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadScientificNotationFormatsAsNumericValues(): void
    {
        $resourcePath = TestUsingResource::getResourcePath('sheet_with_scientific_notation_number_formats.xlsx');

        $reader = new Reader();
        $reader->open($resourcePath);

        $cells = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $cells = $row->cells;
            }
        }

        $reader->close();

        self::assertCount(6, $cells);

        // scientific notation formats must not be treated as date formats, whatever
        // the exponent code variant (dot/comma decimal separator, positive/negative
        // exponent, grouping separators, lowercase e)
        self::assertInstanceOf(NumericCell::class, $cells[0]);
        self::assertSame(44227, $cells[0]->getValue());

        self::assertInstanceOf(NumericCell::class, $cells[1]);
        self::assertSame(44227, $cells[1]->getValue());

        self::assertInstanceOf(NumericCell::class, $cells[2]);
        self::assertSame(44227, $cells[2]->getValue());

        self::assertInstanceOf(NumericCell::class, $cells[3]);
        self::assertSame(44227, $cells[3]->getValue());

        // a genuinely date-formatted cell with an out-of-range value is still an error cell
        self::assertInstanceOf(ErrorCell::class, $cells[4]);
        self::assertNull($cells[4]->getValue());
        self::assertSame('4720000000000', $cells[4]->getRawValue());

        // the Japanese era year format is still detected as a date ("e" is a date
        // format code per ECMA-376 Part 1 §18.8.30, "International Considerations")
        self::assertInstanceOf(DateTimeCell::class, $cells[5]);
        self::assertSame('2021-01-31', $cells[5]->getValue()->format('Y-m-d'));
    }

    public function testReadShouldReturnErrorCellsForOutOfRangeNumericTimestamps(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $resourcePath = TestUsingResource::getResourcePath('sheet_with_out_of_range_numeric_value_dates.xlsx');

        $reader = new Reader();
        $reader->open($resourcePath);

        $cells = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $cells = $row->cells;
            }
        }

        $reader->close();

        // out-of-range timestamps must not abort the whole read: they are returned as error cells
        self::assertCount(3, $cells);

        self::assertInstanceOf(ErrorCell::class, $cells[0]);
        self::assertNull($cells[0]->getValue());
        self::assertSame('2958466', $cells[0]->getRawValue());

        self::assertInstanceOf(ErrorCell::class, $cells[1]);
        self::assertNull($cells[1]->getValue());
        self::assertSame('-693594', $cells[1]->getRawValue());

        // the valid date of the same row is still read
        self::assertInstanceOf(DateTimeCell::class, $cells[2]);
        self::assertEquals(
            DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2015-09-01 00:00:00'),
            $cells[2]->getValue()
        );
    }

    public function testReadShouldSupportDifferentTimesAsNumericTimestamp(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $allRows = $this->getAllRowsForFile('sheet_with_different_numeric_value_times.xlsx');

        $expectedRows = [
            [
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1899-12-30 00:00:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1899-12-30 11:29:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1899-12-30 23:29:00'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1899-12-30 01:42:25'),
                DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '1899-12-30 13:42:25'),
            ],
        ];
        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadShouldSupportFormatDatesAndTimesIfSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_dates_and_times.xlsx', [
            'SHOULD_FORMAT_DATES' => true,
        ]);

        $expectedRows = [
            ['1/13/2016', '01/13/2016', '13-Jan-16', 'Wednesday January 13, 16', 'Today is 1/13/2016'],
            ['4:43:25', '04:43', '4:43', '4:43:25 AM', '4:43:25 PM'],
            ['1976-11-22T08:30:00.000', '1976-11-22T08:30', '1582-10-15', '08:30:00', '08:30'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldApplyCustomDateFormatNumberEvenIfApplyNumberFormatNotSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_custom_date_formats_and_no_apply_number_format.xlsx', [
            'SHOULD_FORMAT_DATES' => true,
        ]);

        $expectedRows = [
            // "General", "GENERAL", "MM/DD/YYYY", "MM/dd/YYYY", "H:MM:SS"
            [42382, 42382, '01/13/2016', '01/13/2016', '4:43:25'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportDayOfTheWeekDateFormats(): void
    {
        // make sure dates are always created with the same timezone
        date_default_timezone_set('UTC');

        $allRows = $this->getAllRowsForFile('sheet_with_weekday_date_formats.xlsx');

        $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2024-01-15 00:00:00');
        $expectedRows = [
            // "aaa", "aaaa", "yyyy/m/d\ \(aaa\)", "[$-411]aaaa", "0.00"
            [$date, $date, $date, $date, 45306],
        ];
        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadShouldFormatDayOfTheWeekDateFormatsIfSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_weekday_date_formats.xlsx', [
            'SHOULD_FORMAT_DATES' => true,
        ]);

        $expectedRows = [
            // "aaa", "aaaa", "yyyy/m/d\ \(aaa\)", "[$-411]aaaa", "0.00"
            ['Mon', 'Monday', '2024/1/15 (Mon)', 'Monday', 45306],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldKeepEmptyCellsAtTheEndIfNoDimensionsButSpansSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_without_dimensions_but_spans_and_empty_cells.xlsx');

        self::assertCount(2, $allRows, 'There should be 2 rows');
        foreach ($allRows as $row) {
            self::assertCount(5, $row, 'There should be 5 cells for every row, because empty rows should be preserved');
        }

        $expectedRows = [
            ['s1--A1', 's1--B1', 's1--C1', 's1--D1', 's1--E1'],
            ['s1--A2', 's1--B2', 's1--C2', '', ''],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldCapSpansToMaxColumns(): void
    {
        $allRows = $this->getAllRowsForFile('attack_row_spans.xlsx');

        self::assertSame([
            // spans="1:100000000"
            ['foo', ...array_fill(0, RowIterator::MAX_COLUMNS_EXCEL - 1, '')],
            // spans="1:-1"
            ['bar'],
        ], $allRows);
    }

    public function testReadShouldNotPreserveEmptyRowsUpToAnIndexBeyondMaxRows(): void
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        $reader->open(TestUsingResource::getResourcePath('attack_row_index.xlsx'));

        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                $rows[$rowIndex] = $row->toArray();
                if ($rowIndex >= 10) {
                    break 2;
                }
            }
        }
        $reader->close();

        self::assertSame([
            1 => ['foo'],
            2 => [],
            3 => ['bar'],
            // r="1048577"
            4 => ['baz'],
            // r="2000000000"
            5 => ['qux'],
            // r="99999999999999999999"
            6 => ['quux'],
        ], $rows);
    }

    public function testReadShouldPreserveEmptyRowsUpToMaxRows(): void
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        $reader->open(TestUsingResource::getResourcePath('sheet_with_last_excel_row.xlsx'));

        $numRows = 0;
        $lastRow = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                ++$numRows;
                $lastRow = $row->toArray();
            }
        }
        $reader->close();

        self::assertSame(RowIterator::MAX_ROWS_EXCEL, $numRows);
        self::assertSame(['bar'], $lastRow);
    }

    public function testReadShouldKeepEmptyCellsAtTheEndIfDimensionsAndNarrowerSpansSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_dimensions_and_narrower_spans_and_empty_cells.xlsx');

        self::assertCount(2, $allRows, 'There should be 2 rows');
        foreach ($allRows as $row) {
            self::assertCount(5, $row, 'There should be 5 cells for every row, because empty cells should be preserved');
        }

        $expectedRows = [
            ['s1--A1', 's1--B1', 's1--C1', 's1--D1', 's1--E1'],
            ['s1--A2', 's1--B2', 's1--C2', '', ''],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldKeepEmptyCellsAtTheEndIfDimensionsSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_dimensions_and_empty_cells.xlsx');

        self::assertCount(2, $allRows, 'There should be 2 rows');
        foreach ($allRows as $row) {
            self::assertCount(5, $row, 'There should be 5 cells for every row, because empty cells should be preserved');
        }

        $expectedRows = [
            ['s1--A1', 's1--B1', 's1--C1', 's1--D1', 's1--E1'],
            ['s1--A2', 's1--B2', 's1--C2', '', ''],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldFillEmptyCellsWhenDimensionsAreTooNarrow(): void
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath('sheet_with_too_narrow_dimensions.xlsx');
        copy(TestUsingResource::getResourcePath('sheet_with_dimensions_and_empty_cells.xlsx'), $resourcePath);
        $zip = new ZipArchive();
        $zip->open($resourcePath);
        $zip->addFromString('xl/worksheets/sheet1.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
                <dimension ref="A1:B1"/>
                <sheetData>
                    <row r="1"><c r="A1"><v>1</v></c><c r="E1"><v>5</v></c></row>
                    <row r="2"><c r="A2"><v>1</v></c></row>
                </sheetData>
            </worksheet>
            XML);
        $zip->close();

        $reader = new Reader();
        $reader->open($resourcePath);
        $allRows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $allRows[] = $row->toArray();
            }

            break;
        }
        $reader->close();

        self::assertSame([[1, '', '', '', 5], [1, '']], $allRows);
    }

    public function testReadShouldSkipEmptyCellsAtTheEndIfDimensionsNotSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_without_dimensions_and_empty_cells.xlsx');

        self::assertCount(2, $allRows, 'There should be 2 rows');
        self::assertCount(5, $allRows[0], 'There should be 5 cells in the first row');
        self::assertCount(3, $allRows[1], 'There should be only 3 cells in the second row, because empty rows at the end should be skip');

        $expectedRows = [
            ['s1--A1', 's1--B1', 's1--C1', 's1--D1', 's1--E1'],
            ['s1--A2', 's1--B2', 's1--C2'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldReturnEmptyStringsForFormattedEmptyCells(): void
    {
        // Formatted empty cells are self-closing: <c r="B1" s="1"/>
        $allRows = $this->getAllRowsForFile('sheet_with_formatted_empty_cells.xlsx');

        self::assertSame([['s1--A1', '', 's1--C1', '']], $allRows);
    }

    public function testReadShouldSkipEmptyRowsIfShouldPreserveEmptyRowsNotSet(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_empty_rows_and_missing_row_index.xlsx');

        self::assertCount(3, $allRows, 'There should be only 3 rows, because the empty rows are skipped');

        $expectedRows = [
            // skipped row here
            ['s1--A2', 's1--B2', 's1--C2'],
            // skipped row here
            // skipped row here
            ['s1--A5', 's1--B5', 's1--C5'],
            ['s1--A6', 's1--B6', 's1--C6'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldReturnEmptyLinesIfShouldPreserveEmptyRowsSet(): void
    {
        $options = [
            'SHOULD_FORMAT_DATES' => false,
            'SHOULD_PRESERVE_EMPTY_ROWS' => true,
        ];
        $allRows = $this->getAllRowsForFile('sheet_with_empty_rows_and_missing_row_index.xlsx', $options);

        self::assertCount(6, $allRows, 'There should be 6 rows');

        $expectedRows = [
            [],
            ['s1--A2', 's1--B2', 's1--C2'],
            [],
            [],
            ['s1--A5', 's1--B5', 's1--C5'],
            ['s1--A6', 's1--B6', 's1--C6'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportEmptySharedString(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_empty_shared_string.xlsx');

        $expectedRows = [
            ['s1--A1', '', 's1--C1'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSupportMissingStylesXMLFile(): void
    {
        $allRows = $this->getAllRowsForFile('file_with_no_styles_in_workbook_xml.xlsx');

        $expectedRows = [
            ['s1--A1', 's1--B1'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldPreserveSpaceIfSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_preserve_space_shared_strings.xlsx');

        $expectedRows = [
            ['  s1--A1', 's1--B1  ', '  s1--C1  '],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadShouldSkipPronunciationData(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_pronunciation.xlsx');

        $expectedRow = ['名前', '一二三四'];
        self::assertSame($expectedRow, $allRows[0], 'Pronunciation data should be removed.');
    }

    public function testReadShouldSkipPronunciationDataInInlineStrings(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_pronunciation_in_inline_strings.xlsx');

        $expectedRow = ['名前', '一二三四', '一二三四'];
        self::assertSame($expectedRow, $allRows[0], 'Pronunciation data should be removed from inline strings.');
    }

    #[DataProvider('provideOpenShouldThrowOnMalformedSharedStringsAndLeaveNoTempFilesCases')]
    public function testOpenShouldThrowOnMalformedSharedStringsAndLeaveNoTempFiles(CachingStrategyFactory $cachingStrategyFactory): void
    {
        $tempFolder = (new TestUsingResource())->getTempFolderPath();
        $reader = new Reader(new Options(tempFolder: $tempFolder), $cachingStrategyFactory);

        try {
            $reader->open(TestUsingResource::getResourcePath('sheet_with_malformed_shared_strings.xlsx'));
            self::fail('An exception should have been thrown');
        } catch (IOException $ioException) {
            self::assertStringContainsString('The sharedStrings.xml file is invalid and cannot be read.', $ioException->getMessage());
            self::assertInstanceOf(XMLProcessingException::class, $ioException->getPrevious());
        } finally {
            $reader->close();
        }

        self::assertSame([], array_values(array_diff((array) scandir($tempFolder), ['.', '..'])), 'No temp files should be left behind');
    }

    /**
     * @return iterable<string, array{CachingStrategyFactory}>
     */
    public static function provideOpenShouldThrowOnMalformedSharedStringsAndLeaveNoTempFilesCases(): iterable
    {
        yield 'in memory' => [new CachingStrategyFactory(new MemoryLimit('-1'))];

        yield 'file based' => [new CachingStrategyFactory(new MemoryLimit('1b'))];
    }

    /**
     * @NOTE: The LIBXML_NOENT is used to ACTUALLY substitute entities (and should therefore not be used)
     */
    public function testReadShouldBeProtectedAgainstBillionLaughsAttack(): void
    {
        memory_reset_peak_usage();
        $initialMemory = memory_get_usage();
        $startTime = microtime(true);

        try {
            // using @ to prevent warnings/errors from being displayed
            @$this->getAllRowsForFile('attack_billion_laughs.xlsx');
            self::fail('An exception should have been thrown');
        } catch (IOException) {
            $duration = microtime(true) - $startTime;
            self::assertLessThan(10, $duration, 'Entities should not be expanded and therefore take more than 10 seconds to be parsed.');

            // The memory of the whole process depends on the tests which ran before, and on the code coverage
            self::assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $initialMemory, 'Entities should not be expanded and therefore consume all the memory.');
        }
    }

    /**
     * @NOTE: The LIBXML_NOENT is used to ACTUALLY substitute entities (and should therefore not be used)
     */
    public function testReadShouldBeProtectedAgainstQuadraticBlowupAttack(): void
    {
        if (\function_exists('xdebug_code_coverage_started') && xdebug_code_coverage_started()) {
            self::markTestSkipped('test not compatible with code coverage');
        }

        memory_reset_peak_usage();
        $initialMemory = memory_get_usage();
        $startTime = microtime(true);

        try {
            $this->getAllRowsForFile('attack_quadratic_blowup.xlsx');
        } catch (IOException $ioException) {
            // libxml2 >= 2.15 rejects the file outright, which is also a valid protection
            self::assertStringContainsString('amplification', $ioException->getMessage());
        }

        $duration = microtime(true) - $startTime;
        self::assertLessThan(10, $duration, 'Entities should not be expanded and therefore take more than 10 seconds to be parsed.');

        // The memory of the whole process depends on the tests which ran before, and on the code coverage
        self::assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $initialMemory, 'Entities should not be expanded and therefore consume all the memory.');
    }

    public function testReadShouldBeAbleToProcessEmptySheets(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_no_cells.xlsx');
        self::assertSame([], $allRows, 'Sheet with no cells should be correctly processed.');
    }

    public function testReadShouldSkipFormulas(): void
    {
        $resourcePath = TestUsingResource::getResourcePath('sheet_with_formulas.xlsx');

        $allRows = [];
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $reader = new Reader($options);
        $reader->open($resourcePath);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $allRows[] = $row;
            }
        }
        $reader->close();

        $expectedRows = [
            new Row([
                new StringCell('val1'),
                new StringCell('val2'),
                new StringCell('total1'),
                new StringCell('total2'),
                new StringCell('DateFunction'),
                new StringCell('Average'),
            ]),
            new Row([
                new NumericCell(10),
                new NumericCell(20),
                new FormulaCell('=A2+B2', '30'),
                new FormulaCell('=SUM(A:A)', 21),
                new FormulaCell('=DATE(2022, 5, 5)', new DateTimeImmutable('2022-05-05')),
                new FormulaCell('=AVERAGE(1,2)', 1.5),
            ]),
            new Row([
                new NumericCell(11),
                new NumericCell(21),
                new FormulaCell('=A3+B3', '32'),
                new FormulaCell('=SUM(B:B)', '41'),
                new EmptyCell(null),
                new EmptyCell(null),
            ]),
        ];
        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadXlsxWithoutStyles(): void
    {
        $allRows = [];
        $resourcePath = TestUsingResource::getResourcePath('xlsx_without_styles_file.xlsx');

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $reader = new Reader($options);
        $reader->open($resourcePath);

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $allRows[] = $row->toArray();
            }
        }

        $reader->close();

        $expectedRows = [
            ['data', 'data', 'data', 'data', 'data', 'data', 'data', 'data', 'data'],
            [0, 0, 0, 'data', 'data', '', 12345],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadMultipleTimesShouldRewindReader(): void
    {
        $allRows = [];
        $resourcePath = TestUsingResource::getResourcePath('two_sheets_with_inline_strings.xlsx');

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $reader = new Reader($options);
        $reader->open($resourcePath);

        foreach ($reader->getSheetIterator() as $sheet);
        // do nothing

        foreach ($reader->getSheetIterator() as $sheet) {
            // this loop should only add the first row of the first sheet
            foreach ($sheet->getRowIterator() as $row) {
                $allRows[] = $row->toArray();

                break;
            }

            // this loop should rewind the iterator and restart reading from the 1st row again
            // therefore, it should only add the first row of the first sheet
            foreach ($sheet->getRowIterator() as $row) {
                $allRows[] = $row->toArray();

                break;
            }

            // not reading any more sheets
            break;
        }

        foreach ($reader->getSheetIterator() as $sheet) {
            // this loop should only add the first row of the current sheet
            foreach ($sheet->getRowIterator() as $row) {
                $allRows[] = $row->toArray();

                break;
            }

            // not breaking, so we keep reading the next sheets
        }

        $reader->close();

        $expectedRows = [
            ['s1 - A1', 's1 - B1', 's1 - C1', 's1 - D1', 's1 - E1'],
            ['s1 - A1', 's1 - B1', 's1 - C1', 's1 - D1', 's1 - E1'],
            ['s1 - A1', 's1 - B1', 's1 - C1', 's1 - D1', 's1 - E1'],
            ['s2 - A1', 's2 - B1', 's2 - C1', 's2 - D1', 's2 - E1'],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    public function testReadWithUnsupportedCustomStreamWrapper(): void
    {
        $reader = new Reader();

        $this->expectException(IOException::class);
        $reader->open('unsupported://foobar');
    }

    public function testReadWithSupportedCustomStreamWrapper(): void
    {
        $reader = new Reader();

        $this->expectException(IOException::class);
        $reader->open('php://memory');
    }

    /**
     * https://github.com/box/spout/issues/184.
     */
    public function testReadShouldInludeRowsWithZerosOnly(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_zeros_in_row.xlsx');

        $expectedRows = [
            ['A', 'B', 'C'],
            [1, 2, 3],
            [0, 0, 0],
        ];
        self::assertSame($expectedRows, $allRows, 'There should be only 3 rows, because zeros (0) are valid values');
    }

    /**
     * https://github.com/box/spout/issues/184.
     */
    public function testReadShouldCreateOutputEmptyCellPreserved(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_empty_cells.xlsx');

        $expectedRows = [
            ['A', '', 'C'],
            [0, '', ''],
            [1, 1, ''],
        ];
        self::assertSame($expectedRows, $allRows, 'There should be 3 rows, with equal length');
    }

    /**
     * https://github.com/box/spout/issues/184.
     */
    public function testReadShouldCreateOutputEmptyCellPreservedWhenNoDimensionsSpecified(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_empty_cells_without_dimensions.xlsx');

        $expectedRows = [
            ['A', '', 'C'],
            [0],
            [1, 1],
        ];
        self::assertSame($expectedRows, $allRows);
    }

    /**
     * https://github.com/box/spout/issues/195.
     */
    public function testReaderShouldNotTrimCellValues(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_untrimmed_inline_strings.xlsx');

        $expectedRows = [
            ['A'],
            [' A '],
            ["\n\tA\n\t"],
        ];

        self::assertSame($expectedRows, $allRows, 'Cell values should not be trimmed');
    }

    /**
     * https://github.com/box/spout/issues/726.
     */
    public function testReaderShouldSupportStrictOOXML(): void
    {
        $allRows = $this->getAllRowsForFile('sheet_with_strict_ooxml.xlsx');

        self::assertSame('UNIQUE_ACCOUNT_IDENTIFIER', $allRows[0][0]);
        self::assertSame('A2Z34NJA7N2ESJ', $allRows[1][0]);
    }

    public function testReadColumnWidths(): void
    {
        $resourcePath = TestUsingResource::getResourcePath('sheet_with_columnwidths.xlsx');
        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());
        $reader = new Reader($options);
        $reader->open($resourcePath);

        foreach ($reader->getSheetIterator() as $sheet) {
            $columnwidths = $sheet->getColumnWidths();
            // First entry should be that columns 1-3 have width 10
            self::assertSame(1, $columnwidths[0]->start);
            self::assertSame(3, $columnwidths[0]->end);
            self::assertSame(10.0, $columnwidths[0]->width);

            // Second entry should be that columns 4-6 have width 20
            self::assertSame(4, $columnwidths[1]->start);
            self::assertSame(6, $columnwidths[1]->end);
            self::assertSame(20.0, $columnwidths[1]->width);
        }

        $reader->close();
    }

    public function testReaderWithEmptyNumFmtsTagInStylesXml(): void
    {
        $allRows = $this->getAllRowsForFile('file_with_empty_num_fmts_tag_in_styles_xml.xlsx');

        $expectedRows = [
            [95.22, DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2023-03-01 19:54:58')],
        ];

        self::assertEquals($expectedRows, $allRows);
    }

    public function testReadShouldSupportNumberSignInThePath(): void
    {
        $filePath = (new TestUsingResource())->getGeneratedResourcePath('salaries #12.xlsx');
        copy(TestUsingResource::getResourcePath('two_sheets_with_shared_strings.xlsx'), $filePath);

        $reader = new Reader();
        $reader->open($filePath);

        $firstValues = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $firstValues[] = $row->toArray()[0];

                break;
            }
        }
        $reader->close();

        self::assertSame(['s1 - A1', 's2 - A1'], $firstValues);
    }

    /**
     * @return mixed[][] All the read rows the given file
     */
    private function getAllRowsForFile(
        string $fileName,
        array $options = [],
        ?CachingStrategyFactory $cachingStrategyFactory = null,
    ): array {
        $allRows = [];
        $resourcePath = TestUsingResource::getResourcePath($fileName);

        $options['tempFolder'] = (new TestUsingResource())->getTempFolderPath();
        $reader = new Reader(new Options(...$options), $cachingStrategyFactory);
        $reader->open($resourcePath);

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $allRows[] = $row->toArray();
            }
        }

        $reader->close();

        return $allRows;
    }
}
