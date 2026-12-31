<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RowIteratorTest extends TestCase
{
    #[DataProvider('provideShouldReadTheContentsOfTheCellCases')]
    public function testShouldReadTheContentsOfTheCell(string $cell, bool|float|int|string $expectedValue): void
    {
        $cells = $this->readFirstRow($cell.'<c><v>42</v></c>');

        self::assertCount(2, $cells);
        self::assertSame($expectedValue, $cells[0]->getValue());
        self::assertSame(42, $cells[1]->getValue());
    }

    public static function provideShouldReadTheContentsOfTheCellCases(): iterable
    {
        return [
            'Self-closing' => ['<c/>', ''],
            'Empty' => ['<c></c>', ''],
            'Empty value' => ['<c><v/></c>', ''],
            'Number' => ['<c><v>1.5</v></c>', 1.5],
            'Number, with whitespace between the nodes' => ["<c>\n <v>1</v>\n</c>", 1],
            'Only the first value' => ['<c><v>1</v><v>2</v></c>', 1],
            'Boolean' => ['<c t="b"><v>1</v></c>', true],
            'String' => ['<c t="str"><v> a&amp;b_x0007_</v></c>', " a&b\x07"],
            'CDATA' => ['<c t="str"><v>a<!-- c --><![CDATA[<b>]]></v></c>', 'a<b>'],
            'Inline string' => ['<c t="inlineStr"><is><t> a </t></is></c>', ' a '],
            'Empty inline string' => ['<c t="inlineStr"><is><t/></is></c>', ''],
            'Inline string without text' => ['<c t="inlineStr"><is/></c>', ''],
            'Text runs' => ['<c t="inlineStr"><is><r><rPr><b/></rPr><t>a</t></r><r><t/></r><r><t>b</t></r></is></c>', 'ab'],
            'Text runs are unescaped separately' => ['<c t="inlineStr"><is><t>_x0007</t><t>_</t></is></c>', '_x0007_'],
            'Pronunciation' => ['<c t="inlineStr"><is><t>a</t><rPh><t>b</t></rPh><r><t>c</t></r></is></c>', 'ac'],
            'Inline string in a cell of another type' => ['<c><is><t>1</t></is><v>2</v></c>', 2],
            'Prefixed' => ['<x:c xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main" t="inlineStr"><x:is><x:t>a</x:t></x:is></x:c>', 'a'],
        ];
    }

    #[DataProvider('provideShouldReadFormulasCases')]
    public function testShouldReadFormulas(string $cell, string $expectedFormula, int|string|null $expectedComputedValue): void
    {
        [$formulaCell] = $this->readFirstRow($cell);

        self::assertInstanceOf(FormulaCell::class, $formulaCell);
        self::assertSame($expectedFormula, $formulaCell->getValue());
        self::assertSame($expectedComputedValue, $formulaCell->getComputedValue());
    }

    public static function provideShouldReadFormulasCases(): iterable
    {
        return [
            'With a value' => ['<c><f>1+1</f><v>2</v></c>', '=1+1', 2],
            'After the value' => ['<c><v>2</v><f>1+1</f></c>', '=1+1', 2],
            'Without value' => ['<c><f>1+1</f></c>', '=1+1', null],
            'With an empty string' => ['<c t="str"><f>""</f><v/></c>', '=""', ''],
            'Without text' => ['<c><f t="shared" si="0"/><v>2</v></c>', '=', 2],
            'Only the first one' => ['<c><f>1</f><f>2</f><v>1</v></c>', '=1', 1],
            'With an inline string' => ['<c t="inlineStr"><f>A1</f><is><t>a</t></is></c>', '=A1', 'a'],
        ];
    }

    #[DataProvider('provideShouldReadTheAttributesOfTheRowCases')]
    public function testShouldReadTheAttributesOfTheRow(string $attributes, int $expectedOutlineLevel, bool $expectedHidden, bool $expectedCollapsed): void
    {
        $resourcePath = $this->createSpreadsheetWithRows(["<row{$attributes}><c><v>1</v></c></row>", '<row><c><v>2</v></c></row>']);

        [$row, $nextRow] = $this->readRows($resourcePath);

        self::assertSame([1], $row->toArray());
        self::assertSame($expectedOutlineLevel, $row->outlineLevel);
        self::assertSame($expectedHidden, $row->hidden);
        self::assertSame($expectedCollapsed, $row->collapsed);
        self::assertEquals(Row::fromValues([2]), $nextRow);
    }

    public static function provideShouldReadTheAttributesOfTheRowCases(): iterable
    {
        return [
            'None' => ['', 0, false, false],
            'Hidden' => [' hidden="1"', 0, true, false],
            'Hidden, as a word' => [' hidden="true"', 0, true, false],
            'Not hidden' => [' hidden="0"', 0, false, false],
            'Not hidden, as a word' => [' hidden="false"', 0, false, false],
            'Collapsed' => [' collapsed="1"', 0, false, true],
            'Outline level' => [' outlineLevel="7"', 7, false, false],
            'Outline level above the maximum' => [' outlineLevel="8"', 7, false, false],
            'Negative outline level' => [' outlineLevel="-1"', 0, false, false],
            'All of them' => [' outlineLevel="2" hidden="1" collapsed="1"', 2, true, true],
        ];
    }

    public function testShouldNotReadTheAttributesOfASkippedRow(): void
    {
        $resourcePath = $this->createSpreadsheetWithRows(['<row outlineLevel="1" hidden="1" collapsed="1"></row>', '<row><c><v>1</v></c></row>']);

        self::assertEquals([Row::fromValues([1])], $this->readRows($resourcePath));
    }

    public function testShouldReadTheAttributesOfPreservedEmptyRows(): void
    {
        $resourcePath = $this->createSpreadsheetWithRows(['<row r="1" hidden="1"></row>', '<row r="3"><c><v>1</v></c></row>']);

        [$hiddenRow, $missingRow] = $this->readRows($resourcePath, new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));

        self::assertEquals(new Row([], hidden: true), $hiddenRow);
        self::assertEquals(new Row([]), $missingRow);
    }

    #[DataProvider('provideShouldAcceptCellsOfTheMaxLengthCases')]
    public function testShouldAcceptCellsOfTheMaxLength(string $cell): void
    {
        [$firstCell] = $this->readFirstRow($this->fillHalves($cell));

        self::assertSame(str_repeat('a', RowIterator::MAX_BYTES_PER_CELL), $firstCell->getValue());
    }

    public static function provideShouldAcceptCellsOfTheMaxLengthCases(): iterable
    {
        return [
            'Value' => ['<c t="str"><v>{half}{half}</v></c>'],
            'Inline string' => ['<c t="inlineStr"><is><r><t>{half}</t></r><r><t>{half}</t></r></is></c>'],
        ];
    }

    #[DataProvider('provideShouldRefuseTooLongCellsCases')]
    public function testShouldRefuseTooLongCells(string $cell): void
    {
        $this->expectException(XMLProcessingException::class);
        $this->expectExceptionMessage('The text of a cell is too long');
        $this->readFirstRow($this->fillHalves($cell));
    }

    public static function provideShouldRefuseTooLongCellsCases(): iterable
    {
        return [
            'Value' => ['<c t="str"><v>{half}{half}a</v></c>'],
            'Value made of several nodes' => ['<c t="str"><v>{half}<!-- -->{half}<!-- -->a</v></c>'],
            'Formula' => ['<c><f>{half}{half}a</f></c>'],
            'Value and formula' => ['<c t="str"><f>{half}</f><v>{half}a</v></c>'],
            'Text runs' => ['<c t="inlineStr"><is><r><t>{half}</t></r><r><t>{half}</t></r><r><t>a</t></r></is></c>'],
        ];
    }

    #[DataProvider('provideShouldNotKeepIgnoredNodesInMemoryCases')]
    public function testShouldNotKeepIgnoredNodesInMemory(string $attributes, string $start, string $end): void
    {
        // 128 MB of ignored text: it would take even more if the cell were expanded to a DOM element
        $text = '<t>'.str_repeat('a', 32 * 1024).'</t>';
        $resourcePath = $this->createSpreadsheet(["<c{$attributes}>{$start}", ...array_fill(0, 4096, $text), "{$end}<v>1</v></c>"]);

        $memoryGrowth = TestUsingResource::getProcessMemoryGrowth(static function () use ($resourcePath): void {
            $reader = new Reader();
            $reader->open($resourcePath);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    self::assertCount(1, $row->cells);
                }
            }
            $reader->close();
        });

        self::assertLessThan(32 * 1024 * 1024, $memoryGrowth);
    }

    public static function provideShouldNotKeepIgnoredNodesInMemoryCases(): iterable
    {
        return [
            'Pronunciation of an inline string' => [' t="inlineStr"', '<is><t>a</t><rPh>', '</rPh></is>'],
            'Inline string in a cell of another type' => ['', '<is>', '</is>'],
        ];
    }

    /**
     * The data providers must not hold long strings, as they stay in memory while running the other tests.
     */
    private function fillHalves(string $cell): string
    {
        return str_replace('{half}', str_repeat('a', RowIterator::MAX_BYTES_PER_CELL / 2), $cell);
    }

    /**
     * @return array<int, Cell>
     */
    private function readFirstRow(string $cells): array
    {
        $reader = new Reader();
        $reader->open($this->createSpreadsheet([$cells]));

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    return $row->cells;
                }
            }
        } finally {
            $reader->close();
        }

        self::fail('There should be a row');
    }

    /**
     * @return list<Row>
     */
    private function readRows(string $resourcePath, ?Options $options = null): array
    {
        $rows = [];
        $reader = new Reader($options);
        $reader->open($resourcePath);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row;
            }
        }
        $reader->close();

        return $rows;
    }

    /**
     * @param list<string> $cells Written one by one, as they can be too long to be joined in memory
     */
    private function createSpreadsheet(array $cells): string
    {
        return $this->createSpreadsheetWithRows(['<row>', ...$cells, '</row>']);
    }

    /**
     * @param list<string> $rows
     */
    private function createSpreadsheetWithRows(array $rows): string
    {
        $relationships = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

        return (new TestUsingResource())->createZipFile('row_iterator.xlsx', [
            'xl/workbook.xml' => ["<workbook xmlns=\"{$main}\" xmlns:r=\"{$relationships}\"><sheets><sheet name=\"a\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>"],
            'xl/_rels/workbook.xml.rels' => ["<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"rId1\" Type=\"{$relationships}/worksheet\" Target=\"worksheets/sheet1.xml\"/></Relationships>"],
            'xl/worksheets/sheet1.xml' => ["<worksheet xmlns=\"{$main}\"><sheetData>", ...$rows, '</sheetData></worksheet>'],
        ]);
    }
}
