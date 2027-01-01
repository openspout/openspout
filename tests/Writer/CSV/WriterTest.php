<?php

declare(strict_types=1);

namespace OpenSpout\Writer\CSV;

use Closure;
use DateInterval;
use DateTime;
use DateTimeZone;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\ImageCell;
use OpenSpout\Common\Entity\Cell\TextRunCell;
use OpenSpout\Common\Entity\Comment\TextRun;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Common\Helper\EncodingHelper;
use OpenSpout\TestUsingResource;
use OpenSpout\Writer\Common\Helper\ImageHelperTrait;
use OpenSpout\Writer\Exception\WriterNotOpenedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class WriterTest extends TestCase
{
    use ImageHelperTrait;

    public function testWriteShouldThrowExceptionIfCannotOpenFileForWriting(): void
    {
        $fileName = 'file_that_wont_be_written.csv';
        $filePath = (new TestUsingResource())->getGeneratedUnwritableResourcePath($fileName);

        $writer = new Writer();
        $writer->close();
        $this->expectException(IOException::class);
        $writer->openToFile($filePath);
    }

    public function testWriteShouldThrowExceptionIfCallAddRowBeforeOpeningWriter(): void
    {
        $writer = new Writer();
        $this->expectException(WriterNotOpenedException::class);

        $writer->addRow(Row::fromValues(['csv--11', 'csv--12']));
    }

    public function testWriteShouldThrowExceptionIfCallAddRowsBeforeOpeningWriter(): void
    {
        $writer = new Writer();
        $this->expectException(WriterNotOpenedException::class);

        $writer->addRow(Row::fromValues(['csv--11', 'csv--12']));
    }

    public function testCloseShouldNoopWhenWriterIsNotOpened(): void
    {
        $fileName = 'test_double_close_calls.csv';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $writer = new Writer();
        $writer->close(); // This call should not cause any error

        $writer->openToFile($resourcePath);
        $writer->close();
        $writer->close(); // This call should not cause any error
        $this->expectNotToPerformAssertions();
    }

    public function testWriteShouldAddUtf8Bom(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', 'csv--12']),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_utf8_bom.csv');

        self::assertStringStartsWith(EncodingHelper::BOM_UTF8, $writtenContent, 'The CSV file should contain a UTF-8 BOM');
    }

    public function testWriteShouldNotAddUtf8Bom(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', 'csv--12']),
        ];
        $options = new Options(
            FIELD_DELIMITER: ',',
            FIELD_ENCLOSURE: '"',
            SHOULD_ADD_BOM: false,
        );
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_no_bom.csv', $options);

        self::assertStringNotContainsString(EncodingHelper::BOM_UTF8, $writtenContent, 'The CSV file should not contain a UTF-8 BOM');
    }

    public function testWriteShouldSupportNullValues(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', null, 'csv--13']),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_null_values.csv');
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame('csv--11,,csv--13', $writtenContent, 'The null values should be replaced by empty values');
    }

    public function testWriteShouldKeepTheColumnsOfRowsWithHoles(): void
    {
        $allRows = [
            new Row([0 => Cell::fromValue('csv--11'), 3 => Cell::fromValue('csv--14')]),
            new Row([1 => Cell::fromValue('csv--22')]),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_holes.csv');
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame("csv--11,,,csv--14\n,csv--22", $writtenContent, 'The cells should stay in their column');
    }

    public function testWriteShouldSupportBooleanValues(): void
    {
        $allRows = [
            Row::fromValues([true, false]),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_boolean_values.csv');
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame('1,0', $writtenContent);
    }

    public function testWriteShouldSupportDateTimeValues(): void
    {
        $allRows = [
            Row::fromValues([new DateTime('2023-11-20 10:43:25')]),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_datetime_values.csv');
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame('2023-11-20T10:43:25+00:00', $writtenContent);
    }

    public function testWriteShouldSupportDateTimeIntervalValues(): void
    {
        $interval = new DateInterval('P2Y3M10DT2H10M15S');
        $negativeInterval = clone $interval;
        $negativeInterval->invert = 1;

        $allRows = [
            Row::fromValues([$interval, $negativeInterval]),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_dateinterval_values.csv');
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame('P2Y3M10DT2H10M15S0F,-P2Y3M10DT2H10M15S0F', $writtenContent);
    }

    public function testWriteShouldSupportFormulaLikeContent(): void
    {
        $allRows = [
            Row::fromValues(['=Testing=']),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_null_values.csv');
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame('=Testing=', $writtenContent);
    }

    public function testWriteShouldNotSkipEmptyRows(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', 'csv--12']),
            Row::fromValues([]),
            Row::fromValues(['csv--31', 'csv--32']),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_empty_rows.csv');
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame("csv--11,csv--12\n\ncsv--31,csv--32", $writtenContent, 'Empty rows should be skipped');
    }

    public function testWriteShouldSupportCustomFieldDelimiter(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', 'csv--12', 'csv--13']),
            Row::fromValues(['csv--21', 'csv--22', 'csv--23']),
        ];
        $options = new Options(FIELD_DELIMITER: '|');
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_pipe_delimiters.csv', $options);
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame("csv--11|csv--12|csv--13\ncsv--21|csv--22|csv--23", $writtenContent, 'The fields should be delimited with |');
    }

    public function testFflush(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', 'csv--12', 'csv--13']),
            Row::fromValues(['csv--21', 'csv--22', 'csv--23']),
        ];
        $options = new Options(FLUSH_THRESHOLD: 1);
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_fflush.csv', $options);
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame("csv--11,csv--12,csv--13\ncsv--21,csv--22,csv--23", $writtenContent);
    }

    public function testWriteShouldSupportCustomFieldEnclosure(): void
    {
        $allRows = [
            Row::fromValues(['This is, a comma', 'csv--12', 'csv--13']),
        ];
        $options = new Options(
            FIELD_DELIMITER: ',',
            FIELD_ENCLOSURE: '#',
        );
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_pound_enclosures.csv', $options);
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame('#This is, a comma#,csv--12,csv--13', $writtenContent, 'The fields should be enclosed with #');
    }

    public function testWriteShouldSupportCrlfEol(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', 'csv--12']),
            Row::fromValues(['csv--21', 'csv--22']),
        ];
        $options = new Options(
            EOL: "\r\n",
            SHOULD_ADD_BOM: false,
        );
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_crlf.csv', $options);

        self::assertSame("csv--11,csv--12\r\ncsv--21,csv--22\r\n", $writtenContent);
    }

    public function testWriteShouldDefaultToLfEol(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', 'csv--12']),
        ];
        $options = new Options(SHOULD_ADD_BOM: false);
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_lf.csv', $options);

        self::assertSame("csv--11,csv--12\n", $writtenContent);
    }

    public function testWriteShouldSupportedEscapedCharacters(): void
    {
        $allRows = [
            Row::fromValues(['"csv--11"', 'csv--12\\', 'csv--13\\\\', 'csv--14\\\\\\']),
        ];
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_escaped_characters.csv');
        $writtenContent = $this->trimWrittenContent($writtenContent);

        self::assertSame('"""csv--11""",csv--12\,csv--13\\\,csv--14\\\\\\', $writtenContent, 'The \'"\' and \'\\\' characters should be properly escaped');
    }

    public function testWriteToCompressedStream(): void
    {
        $fileName = 'csv_compressed.csv.gz';
        $pathName = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $resourcePath = 'compress.zlib://'.$pathName;

        $writer = new Writer(new Options(SHOULD_ADD_BOM: false));
        $writer->openToFile($resourcePath);
        $writer->addRows([
            Row::fromValues(['csv-1', 'csv-2', 'csv-3']),
        ]);
        $writer->close();

        $writtenContent = file_get_contents($pathName);
        self::assertNotFalse($writtenContent);
        $content = gzdecode($writtenContent);
        self::assertNotFalse($content);
        $content = trim($content);
        self::assertSame('csv-1,csv-2,csv-3', $content);
    }

    public function testShouldReturnWrittenRowCount(): void
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath('row_count.csv');

        $writer = new Writer();
        self::assertSame(0, $writer->getWrittenRowCount());
        $writer->openToFile($resourcePath);
        self::assertSame(0, $writer->getWrittenRowCount());
        $writer->addRow(Row::fromValues(['csv-1', null]));
        self::assertSame(1, $writer->getWrittenRowCount());
        $writer->addRow(Row::fromValues(['csv-2', null]));
        self::assertSame(2, $writer->getWrittenRowCount());
        $writer->addRows([
            Row::fromValues(['csv--11', 'csv--12']),
            Row::fromValues([]),
            Row::fromValues(['csv--31', 'csv--32']),
        ]);
        self::assertSame(5, $writer->getWrittenRowCount());
        $writer->close();
        self::assertSame(5, $writer->getWrittenRowCount());
    }

    /**
     * @param Closure(string): Cell $cellFactory
     */
    #[DataProvider('provideWriteUnsupportedCellShouldThrowExceptionCases')]
    public function testWriteUnsupportedCellShouldThrowException(Closure $cellFactory): void
    {
        $cell = $cellFactory($this->testImagePath);
        $fileName = 'test_unsupported_cell_throws.csv';
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);
        $writer = new Writer();
        $writer->openToFile($resourcePath);

        try {
            $writer->addRow(new Row([Cell::fromValue('written before'), $cell]));
            self::fail('Expected an UnsupportedTypeException');
        } catch (UnsupportedTypeException $exception) {
            self::assertSame($cell::class.' is not supported in CSV format.', $exception->getMessage());
        }

        $writer->close();
        self::assertSame(0, $writer->getWrittenRowCount());
        self::assertSame(EncodingHelper::BOM_UTF8, file_get_contents($resourcePath));
    }

    /**
     * @return iterable<string, array{Closure(string): Cell}>
     */
    public static function provideWriteUnsupportedCellShouldThrowExceptionCases(): iterable
    {
        yield 'image' => [static fn (string $imagePath): Cell => new ImageCell($imagePath, 1, 1)];

        yield 'text run' => [static fn (): Cell => new TextRunCell([new TextRun('rich text')], null, null)];

        yield 'error' => [static fn (): Cell => new ErrorCell('#DIV/0!')];
    }

    public function testWriteShouldSupportEveryScalarCellTypeInOneRow(): void
    {
        $allRows = [
            Row::fromValues(['csv--11', '', null, 12, 1.5, true, false, '=SUM(A1:A2)', new DateTime('2026-01-02 03:04:05', new DateTimeZone('UTC')), new DateInterval('P1D')]),
        ];
        $options = new Options(SHOULD_ADD_BOM: false);
        $writtenContent = $this->writeToCsvFileAndReturnWrittenContent($allRows, 'csv_with_every_cell_type.csv', $options);

        self::assertSame("csv--11,,,12,1.5,1,0,=SUM(A1:A2),2026-01-02T03:04:05+00:00,P0Y0M1DT0H0M0S0F\n", $writtenContent);
    }

    /**
     * @param Row[] $allRows
     */
    private function writeToCsvFileAndReturnWrittenContent(
        array $allRows,
        string $fileName,
        ?Options $options = null
    ): string {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath($fileName);

        $writer = new Writer($options);
        $writer->openToFile($resourcePath);
        $writer->addRows($allRows);
        $writer->close();

        $file_get_contents = file_get_contents($resourcePath);
        self::assertNotFalse($file_get_contents);

        return $file_get_contents;
    }

    private function trimWrittenContent(string $writtenContent): string
    {
        // remove line feeds and UTF-8 BOM
        return trim($writtenContent, PHP_EOL.EncodingHelper::BOM_UTF8);
    }
}
