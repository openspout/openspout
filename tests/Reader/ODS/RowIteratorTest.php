<?php

declare(strict_types=1);

namespace OpenSpout\Reader\ODS;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\ODS\Helper\CellValueFormatter;
use OpenSpout\Reader\ODS\Helper\SettingsHelper;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RowIteratorTest extends TestCase
{
    private const string NAMESPACES = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
        .' xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0"'
        .' xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
        .' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"'
        .' xmlns:config="urn:oasis:names:tc:opendocument:xmlns:config:1.0"';

    private const string STRING_CELL = '<table:table-cell office:value-type="string">';

    #[DataProvider('provideShouldReadTheContentsOfTheCellCases')]
    public function testShouldReadTheContentsOfTheCell(string $cell, float|int|string $expectedValue, bool $shouldFormatDates = false): void
    {
        $cells = $this->readFirstRow([$cell], $shouldFormatDates);

        self::assertCount(2, $cells);
        self::assertSame($expectedValue, $cells[0]->getValue());
        self::assertSame(42, $cells[1]->getValue());
    }

    public static function provideShouldReadTheContentsOfTheCellCases(): iterable
    {
        $string = self::STRING_CELL;
        $end = '</table:table-cell>';

        return [
            'Self-closing' => ['<table:table-cell/>', ''],
            'Self-closing string' => ['<table:table-cell office:value-type="string"/>', ''],
            'Self-closing number' => ['<table:table-cell office:value-type="float" office:value="1.5"/>', 1.5],
            'Number' => ['<table:table-cell office:value-type="float" office:value="1"><text:p>1.00</text:p>'.$end, 1],
            'Currency' => ['<table:table-cell office:value-type="currency" office:value="1.5" office:currency="EUR"/>', '1.5 EUR'],
            'Currency without value' => ['<table:table-cell office:value-type="currency"/>', ' '],
            'Self-closing date' => ['<table:table-cell office:value-type="date" office:date-value="2016-05-19"/>', '2016-05-19', true],
            'Self-closing date without value' => ['<table:table-cell office:value-type="date"/>', '', true],
            'Formatted date' => ['<table:table-cell office:value-type="date" office:date-value="2016-05-19"><text:p>19 <text:span>May</text:span></text:p><text:p>2016</text:p>'.$end, '19 May', true],
            'No paragraph' => [$string.$end, ''],
            'Empty paragraphs' => [$string.'<text:p/><text:p></text:p><text:p>a</text:p><text:p/>'.$end, "\n\na\n"],
            'Whitespace between the nodes' => [$string."\n <text:p>a</text:p>\n <text:p>b</text:p>\n".$end, "a\nb"],
            'Whitespace in the text' => [$string.'<text:p> <text:span> </text:span>a </text:p>'.$end, '  a '],
            'Whitespace nodes' => [$string.'<text:p>a<text:s/>b<text:s text:c="2"/>c<text:tab/>d<text:line-break/>e<text:s>ignored</text:s>f</text:p>'.$end, "a b  c\td\ne f"],
            'Entities, CDATA and comment' => [$string.'<text:p>&lt;<![CDATA[&]]><!-- a -->b</text:p>'.$end, '<&b'],
            'Nested spans' => [$string.'<text:p>a<text:span>b<text:a>c</text:a></text:span>d</text:p>'.$end, 'abcd'],
            'Ignored nodes' => [$string.'<text:p>a<text:x>b<text:span>c</text:span><text:s/></text:x>d<text:x/>e<text:x>f</text:x><text:span>g</text:span></text:p>'.$end, 'adeg'],
            'Comment' => [$string.'<office:annotation><text:p>a</text:p></office:annotation><text:p>b</text:p>'.$end, "a\nb"],
            'Paragraph in a paragraph' => [$string.'<text:p>a<text:x><text:p>b<text:s/></text:p>c</text:x><text:span>d<text:p>e</text:p></text:span>f</text:p><text:p>g</text:p>'.$end, "adf\nb \ne\ng"],
            'Text out of the paragraphs' => [$string.'a<text:span>b</text:span><text:s/><text:p>c</text:p>'.$end, 'c'],
            'Table in the cell' => [$string.'<table:table><table:table-row><table:table-cell office:value-type="float" office:value="1"/></table:table-row></table:table><text:p>a</text:p>'.$end, 'a'],
            'Table in a number' => ['<table:table-cell office:value-type="float" office:value="1"><table:table><table:table-row/></table:table>'.$end, 1],
        ];
    }

    #[DataProvider('provideShouldSkipTheContentsOfCellsWithAnInvalidValueCases')]
    public function testShouldSkipTheContentsOfCellsWithAnInvalidValue(string $attributes, string $expectedRawValue): void
    {
        $cells = $this->readFirstRow(["<table:table-cell {$attributes}><table:table></table:table><text:p>a</text:p></table:table-cell>"]);

        self::assertCount(2, $cells);
        self::assertInstanceOf(ErrorCell::class, $cells[0]);
        self::assertSame($expectedRawValue, $cells[0]->getRawValue());
    }

    public static function provideShouldSkipTheContentsOfCellsWithAnInvalidValueCases(): iterable
    {
        return [
            'Date' => ['office:value-type="date" office:date-value="invalid"', 'invalid'],
            'Time' => ['office:value-type="time" office:time-value="invalid"', 'invalid'],
            'Time without value' => ['office:value-type="time"', ''],
        ];
    }

    #[DataProvider('provideShouldAcceptCellsOfTheMaxLengthCases')]
    public function testShouldAcceptCellsOfTheMaxLength(string $cell, bool $shouldFormatDates = false): void
    {
        [$firstCell] = $this->readFirstRow([$this->fillHalves($cell)], $shouldFormatDates);

        self::assertSame(str_repeat('a', CellValueFormatter::MAX_BYTES_PER_CELL), $firstCell->getValue());
    }

    public static function provideShouldAcceptCellsOfTheMaxLengthCases(): iterable
    {
        return [
            'String' => [self::STRING_CELL.'<text:p>{half}<text:span>{half}</text:span></text:p></table:table-cell>'],
            'Formatted date' => ['<table:table-cell office:value-type="date"><text:p>{half}{half}</text:p></table:table-cell>', true],
        ];
    }

    #[DataProvider('provideShouldRefuseTooLongCellsCases')]
    public function testShouldRefuseTooLongCells(string $cell, bool $shouldFormatDates = false): void
    {
        $this->expectException(IOException::class);
        $this->expectExceptionMessage('The content.xml file is invalid and cannot be read. [The text of a cell is too long]');
        $this->readFirstRow([$this->fillHalves($cell)], $shouldFormatDates);
    }

    public static function provideShouldRefuseTooLongCellsCases(): iterable
    {
        return [
            'One text' => [self::STRING_CELL.'<text:p>{half}{half}a</text:p></table:table-cell>'],
            'Spans' => [self::STRING_CELL.'<text:p><text:span>{half}</text:span><text:span>{half}</text:span>a</text:p></table:table-cell>'],
            'Paragraphs' => [self::STRING_CELL.'<text:p>{half}</text:p><text:p>{half}</text:p></table:table-cell>'],
            'Whitespace node' => [self::STRING_CELL.'<text:p>{half}{half}<text:s/></text:p></table:table-cell>'],
            'Formatted date' => ['<table:table-cell office:value-type="date"><text:p>{half}{half}a</text:p></table:table-cell>', true],
        ];
    }

    #[DataProvider('provideShouldNotKeepIgnoredNodesInMemoryCases')]
    public function testShouldNotKeepIgnoredNodesInMemory(string $location): void
    {
        // 128 MB of ignored text: it would take even more if it were expanded to a DOM element
        $texts = array_fill(0, 4096, '<text:x>'.str_repeat('a', 32 * 1024).'</text:x>');
        $resourcePath = $this->createSpreadsheet(
            cells: match ($location) {
                'number' => ['<table:table-cell office:value-type="float" office:value="1">', ...$texts, '</table:table-cell>'],
                'string' => [self::STRING_CELL, ...$texts, '<text:p>', ...$texts, '1</text:p></table:table-cell>'],
                default => ['<table:table-cell office:value-type="float" office:value="1"/>'],
            },
            styles: 'styles' === $location ? $texts : [],
            activeSheetName: 'settings' === $location ? $texts : [],
        );
        unset($texts);

        $memoryGrowth = TestUsingResource::getProcessMemoryGrowth(static function () use ($resourcePath): void {
            $reader = new Reader();
            $reader->open($resourcePath);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    self::assertCount(2, $row->getCells());
                    self::assertEquals(1, $row->getCells()[0]->getValue());
                }
            }
            $reader->close();
        });

        self::assertLessThan(32 * 1024 * 1024, $memoryGrowth);
    }

    public static function provideShouldNotKeepIgnoredNodesInMemoryCases(): iterable
    {
        return [['number'], ['string'], ['styles'], ['settings']];
    }

    #[DataProvider('provideShouldIgnoreTooLongActiveSheetNamesCases')]
    public function testShouldIgnoreTooLongActiveSheetNames(int $length, ?string $expectedName): void
    {
        $resourcePath = $this->createSpreadsheet([], activeSheetName: [str_repeat('a', $length)]);

        self::assertSame($expectedName, (new SettingsHelper())->getActiveSheetName($resourcePath));
    }

    public static function provideShouldIgnoreTooLongActiveSheetNamesCases(): iterable
    {
        return [
            'Usual length' => [3, 'aaa'],
            'Max length' => [65536, str_repeat('a', 65536)],
            'Too long' => [65537, null],
        ];
    }

    public function testShouldReadDatesWithoutValue(): void
    {
        [$cell] = $this->readFirstRow(['<table:table-cell office:value-type="date"/>']);

        self::assertInstanceOf(DateTimeImmutable::class, $cell->getValue());
    }

    #[DataProvider('provideShouldReadTheVisibilityOfTheSheetCases')]
    public function testShouldReadTheVisibilityOfTheSheet(string $styles, bool $expectedVisibility): void
    {
        $reader = new Reader();
        $reader->open($this->createSpreadsheet([], styles: [$styles]));

        $visibilities = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $visibilities[] = $sheet->isVisible();
        }
        $reader->close();

        self::assertSame([$expectedVisibility], $visibilities);
    }

    public static function provideShouldReadTheVisibilityOfTheSheetCases(): iterable
    {
        $hidden = '<style:table-properties table:display="false"/>';

        return [
            'Hidden' => ['<style:style style:name="ta1">'.$hidden.'</style:style>', false],
            'Hidden, after another style' => ['<style:style style:name="ta0"><style:table-properties/></style:style><style:style style:name="ta1">'.$hidden.'</style:style>', false],
            'Hidden, after nested nodes' => ['<style:style style:name="ta1"><style:x style:name="ta2"><style:y/></style:x>'.$hidden.'</style:style>', false],
            'Another style is hidden' => ['<style:style style:name="ta2">'.$hidden.'</style:style>', true],
            'Out of the styles' => [$hidden, true],
            'Other nodes' => ['<style:style style:name="ta1"><style:x table:display="false"/><table:table-properties table:display="false"/></style:style>', true],
        ];
    }

    public function testShouldRefuseFilesWithoutAutomaticStyles(): void
    {
        $reader = new Reader();
        $reader->open((new TestUsingResource())->createZipFile('row_iterator.ods', [
            'content.xml' => ['<office:document-content '.self::NAMESPACES.'><office:body/></office:document-content>'],
        ]));

        $this->expectException(IOException::class);
        $this->expectExceptionMessage('The content.xml file is invalid and cannot be read. [The automatic styles are missing]');
        $reader->getSheetIterator()->rewind();
    }

    /**
     * The data providers must not hold long strings, as they stay in memory while running the other tests.
     */
    private function fillHalves(string $cell): string
    {
        return str_replace('{half}', str_repeat('a', CellValueFormatter::MAX_BYTES_PER_CELL / 2), $cell);
    }

    /**
     * @param list<string> $cells
     *
     * @return array<int, Cell>
     */
    private function readFirstRow(array $cells, bool $shouldFormatDates = false): array
    {
        $options = new Options();
        $options->SHOULD_FORMAT_DATES = $shouldFormatDates;
        $reader = new Reader($options);
        $reader->open($this->createSpreadsheet($cells));

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    return $row->getCells();
                }
            }
        } finally {
            $reader->close();
        }

        self::fail('There should be a row');
    }

    /**
     * @param list<string> $cells
     * @param list<string> $styles
     * @param list<string> $activeSheetName
     */
    private function createSpreadsheet(array $cells, array $styles = [], array $activeSheetName = []): string
    {
        $namespaces = self::NAMESPACES;

        return (new TestUsingResource())->createZipFile('row_iterator.ods', [
            'content.xml' => [
                "<office:document-content {$namespaces}><office:automatic-styles><style:style style:name=\"ta1\"><style:table-properties table:display=\"true\"/></style:style>",
                ...$styles,
                '</office:automatic-styles><office:body><office:spreadsheet><table:table table:name="a" table:style-name="ta1"><table:table-row>',
                ...$cells,
                '<table:table-cell office:value-type="float" office:value="42"/></table:table-row></table:table></office:spreadsheet></office:body></office:document-content>',
            ],
            'settings.xml' => [
                "<office:document-settings {$namespaces}><config:config-item config:name=\"ActiveTable\">",
                ...$activeSheetName,
                '</config:config-item></office:document-settings>',
            ],
        ]);
    }
}
