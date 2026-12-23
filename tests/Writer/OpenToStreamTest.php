<?php

declare(strict_types=1);

namespace OpenSpout\Writer;

use Closure;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class OpenToStreamTest extends TestCase
{
    /**
     * @param Closure(): AbstractWriter                                           $createWriter
     * @param Closure(): (Reader\CSV\Reader|Reader\ODS\Reader|Reader\XLSX\Reader) $createReader
     */
    #[DataProvider('provideWriteToStreamAndLeaveItOpenCases')]
    public function testWriteToStreamAndLeaveItOpen(Closure $createWriter, Closure $createReader, string $extension): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertNotFalse($stream);

        $writer = $createWriter();
        $writer->openToStream($stream);
        $writer->addRow(Row::fromValues(['foo', 'bar']));
        $writer->close();

        // The stream belongs to the caller: it is still open, and can still be read
        self::assertTrue(\is_resource($stream));
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        self::assertNotFalse($contents);

        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath('open_to_stream.'.$extension);
        file_put_contents($resourcePath, $contents);

        $reader = $createReader();
        $reader->open($resourcePath);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        self::assertSame([['foo', 'bar']], $rows);
    }

    /**
     * @return iterable<string, array{Closure(): AbstractWriter, Closure(): (Reader\CSV\Reader|Reader\ODS\Reader|Reader\XLSX\Reader), string}>
     */
    public static function provideWriteToStreamAndLeaveItOpenCases(): iterable
    {
        yield 'CSV' => [
            static fn (): AbstractWriter => new CSV\Writer(),
            static fn (): Reader\CSV\Reader => new Reader\CSV\Reader(),
            'csv',
        ];

        yield 'XLSX' => [
            static fn (): AbstractWriter => new XLSX\Writer(new XLSX\Options(tempFolder: (new TestUsingResource())->getTempFolderPath())),
            static fn (): Reader\XLSX\Reader => new Reader\XLSX\Reader(),
            'xlsx',
        ];

        yield 'ODS' => [
            static fn (): AbstractWriter => new ODS\Writer(new ODS\Options(tempFolder: (new TestUsingResource())->getTempFolderPath())),
            static fn (): Reader\ODS\Reader => new Reader\ODS\Reader(),
            'ods',
        ];
    }

    public function testFileOpenedAfterAStreamIsClosed(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertNotFalse($stream);
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath('open_to_file_after_stream.csv');

        $writer = new CSV\Writer();
        $writer->openToStream($stream);
        $writer->close();

        // Reusing the writer for a file: this time the writer owns the file, and must close it
        $writer->openToFile($resourcePath);
        $writer->close();

        self::assertTrue(\is_resource($stream));
        self::assertSame([], array_filter(
            get_resources('stream'),
            static fn ($resource): bool => $resourcePath === (stream_get_meta_data($resource)['uri'] ?? null)
        ));
        fclose($stream);
    }

    /**
     * @param resource $stream
     */
    #[DataProvider('provideOpenToStreamShouldThrowIfNotAWritableStreamCases')]
    public function testOpenToStreamShouldThrowIfNotAWritableStream($stream, string $expectedMessage): void
    {
        $writer = new CSV\Writer();

        $this->expectException(IOException::class);
        $this->expectExceptionMessage($expectedMessage);

        $writer->openToStream($stream);
    }

    /**
     * @return iterable<string, array{resource, string}>
     */
    public static function provideOpenToStreamShouldThrowIfNotAWritableStreamCases(): iterable
    {
        $closedStream = fopen('php://memory', 'w');
        \assert(false !== $closedStream);
        fclose($closedStream);

        yield 'closed stream' => [$closedStream, 'the given value is not an open stream'];

        yield 'not a stream' => [stream_context_create(), 'the given value is not an open stream'];

        $readOnlyStream = fopen('php://memory', 'r');
        \assert(false !== $readOnlyStream);

        yield 'read-only stream' => [$readOnlyStream, 'it is not writable (mode "rb")'];
    }
}
