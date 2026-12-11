<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Helper;

use DateTimeInterface;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Helper\Escaper;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactory;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\MemoryLimit;
use OpenSpout\Reader\XLSX\Manager\SharedStringsManager;
use OpenSpout\Reader\XLSX\Manager\StyleManagerInterface;
use OpenSpout\Reader\XLSX\Manager\WorkbookRelationshipsManager;
use OpenSpout\Reader\XLSX\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionHelper;

/**
 * @internal
 */
final class CellValueFormatterTest extends TestCase
{
    #[DataProvider('provideExcelDateCases')]
    public function testExcelDate(bool $shouldUse1904Dates, float|int|string $nodeValue, ?string $expectedDateAsString): void
    {
        $nodeListMock = $this->createMock(DOMNodeList::class);

        $nodeListMock
            ->expects(self::atLeastOnce())
            ->method('item')
            ->with(0)
            ->willReturn((object) ['nodeValue' => $nodeValue])
        ;

        $nodeMock = $this->createMock(DOMElement::class);

        $nodeMock
            ->expects(self::atLeastOnce())
            ->method('getAttribute')
            ->willReturnMap([
                [CellValueFormatter::XML_ATTRIBUTE_TYPE, CellValueFormatter::CELL_TYPE_NUMERIC],
                [CellValueFormatter::XML_ATTRIBUTE_STYLE_ID, '123'],
            ])
        ;

        $formulaMock = $this->createMock(DOMNodeList::class);
        $formulaMock
            ->expects(self::atLeastOnce())
            ->method('item')
            ->with(0)
            ->willReturn(null)
        ;

        $nodeMock
            ->expects(self::atLeastOnce())
            ->method('getElementsByTagName')
            ->willReturnMap([
                [CellValueFormatter::XML_NODE_FORMULA, $formulaMock],
                [CellValueFormatter::XML_NODE_VALUE, $nodeListMock],
            ])
        ;

        $styleManagerMock = $this->createMock(StyleManagerInterface::class);

        $styleManagerMock
            ->expects(self::once())
            ->method('shouldFormatNumericValueAsDate')
            ->with(123)
            ->willReturn(true)
        ;

        $formatter = new CellValueFormatter(
            new SharedStringsManager(
                uniqid(),
                new Options(),
                new WorkbookRelationshipsManager(uniqid()),
                new CachingStrategyFactory(new MemoryLimit('1'))
            ),
            $styleManagerMock,
            false,
            $shouldUse1904Dates,
            new Escaper\XLSX()
        );

        $result = $formatter->extractAndFormatNodeValue($nodeMock);

        if (null === $expectedDateAsString) {
            // out-of-range timestamps are not valid dates: they are returned as error cells
            self::assertInstanceOf(ErrorCell::class, $result);
            self::assertNull($result->getValue());
            self::assertSame((string) (float) $nodeValue, $result->getRawValue());
        } else {
            self::assertInstanceOf(DateTimeCell::class, $result);
            self::assertSame($expectedDateAsString, $result->getValue()->format('Y-m-d H:i:s'));
        }
    }

    public static function provideExcelDateCases(): iterable
    {
        return [
            // use 1904 dates, node value, expected date as string

            // 1900 calendar
            [false, 3687.4207639, '1910-02-03 10:05:54'],
            [false, 2.5000000, '1900-01-01 12:00:00'],
            [false, 2958465.9999884, '9999-12-31 23:59:59'],
            [false, 2958465.9999885, null],
            [false, -2337.999989, '1893-08-05 00:00:01'],
            [false, -693593, '0001-01-01 00:00:00'],
            [false, -693593.0000001, null],
            [false, 0, '1899-12-30 00:00:00'],
            [false, 0.25, '1899-12-30 06:00:00'],
            [false, 0.5, '1899-12-30 12:00:00'],
            [false, 0.75, '1899-12-30 18:00:00'],
            [false, 0.99999, '1899-12-30 23:59:59'],
            [false, 1, '1899-12-31 00:00:00'],
            [false, '3687.4207639', '1910-02-03 10:05:54'],

            // 1904 calendar
            [true, 2225.4207639, '1910-02-03 10:05:54'],
            [true, 2.5000000, '1904-01-03 12:00:00'],
            [true, 2957003.9999884, '9999-12-31 23:59:59'],
            [true, 2957003.9999885, null],
            [true, -3799.999989, '1893-08-05 00:00:01'],
            [true, -695055, '0001-01-01 00:00:00'],
            [true, -695055.0000001, null],
            [true, 0, '1904-01-01 00:00:00'],
            [true, 0.25, '1904-01-01 06:00:00'],
            [true, 0.5, '1904-01-01 12:00:00'],
            [true, 0.75, '1904-01-01 18:00:00'],
            [true, 0.99999, '1904-01-01 23:59:59'],
            [true, 1, '1904-01-02 00:00:00'],
            [true, '2225.4207639', '1910-02-03 10:05:54'],
        ];
    }

    #[DataProvider('provideExcelFormulaCases')]
    public function testExcelFormula(
        string $nodeValue,
        bool $shouldFormatAsDate,
        float|int|string $computedValue,
        float|int|string|null $expectedComputedValue,
        string $cellType
    ): void {
        $nodeListMock = $this->createMock(DOMNodeList::class);
        $nodeListMock
            ->expects(self::atLeastOnce())
            ->method('item')
            ->with(0)
            ->willReturn((object) ['nodeValue' => $computedValue])
        ;

        $nodeMock = $this->createMock(DOMElement::class);

        $nodeMock
            ->expects(self::atLeastOnce())
            ->method('getAttribute')
            ->willReturnMap([
                [CellValueFormatter::XML_ATTRIBUTE_TYPE, $cellType],
                [CellValueFormatter::XML_ATTRIBUTE_STYLE_ID, '123'],
            ])
        ;

        $formulaMock = $this->createMock(DOMNodeList::class);
        $formulaMock
            ->expects(self::atLeastOnce())
            ->method('item')
            ->with(0)
            ->willReturn((object) ['nodeValue' => $nodeValue])
        ;

        $nodeMock
            ->expects(self::atLeastOnce())
            ->method('getElementsByTagName')
            ->willReturnMap([
                [CellValueFormatter::XML_NODE_FORMULA, $formulaMock],
                [CellValueFormatter::XML_NODE_VALUE, $nodeListMock],
            ])
        ;

        $styleManagerMock = $this->createMock(StyleManagerInterface::class);

        $styleManagerMock
            ->expects(self::atMost(1))
            ->method('shouldFormatNumericValueAsDate')
            ->with(123)
            ->willReturn($shouldFormatAsDate)
        ;

        $formatter = new CellValueFormatter(
            new SharedStringsManager(
                uniqid(),
                new Options(),
                new WorkbookRelationshipsManager(uniqid()),
                new CachingStrategyFactory(new MemoryLimit('1'))
            ),
            $styleManagerMock,
            false,
            false,
            new Escaper\XLSX()
        );

        $result = $formatter->extractAndFormatNodeValue($nodeMock);

        self::assertInstanceOf(FormulaCell::class, $result);
        self::assertSame('='.$nodeValue, $result->getValue());

        if ($result->getComputedValue() instanceof DateTimeInterface) {
            self::assertSame($expectedComputedValue, $result->getComputedValue()->format('Y-m-d H:i:s'));
        } else {
            self::assertSame($expectedComputedValue, $result->getComputedValue());
        }
    }

    public static function provideExcelFormulaCases(): iterable
    {
        return [
            [
                'nodeValue' => 'TODAY()',
                'shouldFormatAsDate' => true,
                'computedValue' => 3687.4207639,
                'expectedComputedValue' => '1910-02-03 10:05:54',
                'cellType' => CellValueFormatter::CELL_TYPE_NUMERIC,
            ],
            [
                'nodeValue' => 'TODAY()',
                'shouldFormatAsDate' => false,
                'computedValue' => 3687.4207639,
                'expectedComputedValue' => 3687.4207639,
                'cellType' => CellValueFormatter::CELL_TYPE_NUMERIC,
            ],
            [
                'nodeValue' => 'TODAY()',
                'shouldFormatAsDate' => true,
                'computedValue' => 5,
                'expectedComputedValue' => '1900-01-04 00:00:00',
                'cellType' => CellValueFormatter::CELL_TYPE_NUMERIC,
            ],
            [
                'nodeValue' => 'TODAY()',
                'shouldFormatAsDate' => false,
                'computedValue' => 5,
                'expectedComputedValue' => 5,
                'cellType' => CellValueFormatter::CELL_TYPE_NUMERIC,
            ],
            [
                'nodeValue' => 'TODAY()',
                'shouldFormatAsDate' => true,
                'computedValue' => 'non-valid-date',
                'expectedComputedValue' => null,
                'cellType' => CellValueFormatter::CELL_TYPE_DATE,
            ],
            [
                'nodeValue' => 'TODAY()',
                'shouldFormatAsDate' => true,
                'computedValue' => 2958465.9999885, // out of the range supported by SpreadsheetML
                'expectedComputedValue' => null,
                'cellType' => CellValueFormatter::CELL_TYPE_NUMERIC,
            ],
        ];
    }

    #[DataProvider('provideFormulaComputedValueIsNullWithoutCachedResultCases')]
    public function testFormulaComputedValueIsNullWithoutCachedResult(string $cellXml, bool|int|string|null $expectedComputedValue): void
    {
        $document = new DOMDocument();
        $document->loadXML('<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$cellXml.'</worksheet>');
        $node = $document->documentElement?->firstChild;
        self::assertInstanceOf(DOMElement::class, $node);

        $styleManagerStub = self::createStub(StyleManagerInterface::class);
        $styleManagerStub->method('shouldFormatNumericValueAsDate')->willReturnCallback(static fn (int $styleId): bool => 1 === $styleId);

        $formatter = new CellValueFormatter(
            new SharedStringsManager(
                uniqid(),
                new Options(),
                new WorkbookRelationshipsManager(uniqid()),
                new CachingStrategyFactory(new MemoryLimit('1'))
            ),
            $styleManagerStub,
            false,
            false,
            new Escaper\XLSX()
        );

        $result = $formatter->extractAndFormatNodeValue($node);

        self::assertInstanceOf(FormulaCell::class, $result);
        self::assertSame($expectedComputedValue, $result->getComputedValue());
    }

    /**
     * @return iterable<string, array{string, null|bool|int|string}>
     */
    public static function provideFormulaComputedValueIsNullWithoutCachedResultCases(): iterable
    {
        yield 'number without v' => ['<c r="A1"><f>1+1</f></c>', null];

        yield 'number with empty v' => ['<c r="A1"><f>1+1</f><v></v></c>', null];

        yield 'number with self-closing v' => ['<c r="A1"><f>1+1</f><v/></c>', null];

        yield 'date without v' => ['<c r="A1" s="1"><f>TODAY()</f></c>', null];

        yield 'boolean without v' => ['<c r="A1" t="b"><f>1&gt;0</f></c>', null];

        yield 'string without v' => ['<c r="A1" t="str"><f>B1</f></c>', null];

        yield 'error without v' => ['<c r="A1" t="e"><f>1/0</f></c>', null];

        yield 'empty string result' => ['<c r="A1" t="str"><f>""</f><v></v></c>', ''];

        yield 'empty string result with self-closing v' => ['<c r="A1" t="str"><f>""</f><v/></c>', ''];

        yield 'number' => ['<c r="A1"><f>1+1</f><v>2</v></c>', 2];

        yield 'zero' => ['<c r="A1"><f>1-1</f><v>0</v></c>', 0];

        yield 'boolean' => ['<c r="A1" t="b"><f>1&gt;2</f><v>0</v></c>', false];

        yield 'string' => ['<c r="A1" t="str"><f>B1</f><v>foo</v></c>', 'foo'];
    }

    #[DataProvider('provideFormatNumericCellValueWithNumbersCases')]
    public function testFormatNumericCellValueWithNumbers(float|int|string $value, float|int $expectedFormattedValue, string $expectedType): void
    {
        $styleManagerMock = $this->createMock(StyleManagerInterface::class);
        $styleManagerMock
            ->expects(self::once())
            ->method('shouldFormatNumericValueAsDate')
            ->willReturn(false)
        ;

        $formatter = new CellValueFormatter(
            new SharedStringsManager(
                uniqid(),
                new Options(),
                new WorkbookRelationshipsManager(uniqid()),
                new CachingStrategyFactory(new MemoryLimit('1'))
            ),
            $styleManagerMock,
            false,
            false,
            new Escaper\XLSX()
        );
        $formattedValue = ReflectionHelper::callMethodOnObject($formatter, 'formatNumericCellValue', $value, 0);

        self::assertSame($expectedFormattedValue, $formattedValue);
        self::assertSame($expectedType, \gettype($formattedValue));
    }

    public static function provideFormatNumericCellValueWithNumbersCases(): iterable
    {
        // Some test values exceed PHP_INT_MAX on 32-bit PHP. They are
        // therefore converted to as doubles automatically by PHP.
        $expectedBigNumberType = (\PHP_INT_SIZE < 8 ? 'double' : 'integer');

        return [
            [42, 42, 'integer'],
            [42.5, 42.5, 'double'],
            [-42, -42, 'integer'],
            [-42.5, -42.5, 'double'],
            ['42', 42, 'integer'],
            ['42.5', 42.5, 'double'],
            [865640023012945, 865640023012945, $expectedBigNumberType],
            ['865640023012945', 865640023012945, $expectedBigNumberType],
            [865640023012945.5, 865640023012945.5, 'double'],
            ['865640023012945.5', 865640023012945.5, 'double'],
            [PHP_INT_MAX, PHP_INT_MAX, 'integer'],
            [~PHP_INT_MAX + 1, ~PHP_INT_MAX + 1, 'integer'], // ~PHP_INT_MAX === PHP_INT_MIN, PHP_INT_MIN being PHP7+
            [PHP_INT_MAX + 1, PHP_INT_MAX + 1, 'double'],
        ];
    }

    #[DataProvider('provideFormatInlineStringCellValueCases')]
    public function testFormatInlineStringCellValue(string $value, string $expectedFormattedValue): void
    {
        $nodeListMock = $this->createMock(DOMNodeList::class);
        $nodeListMock
            ->expects(self::atLeastOnce())
            ->method('count')
            ->willReturn(1)
        ;
        $nodeListMock
            ->expects(self::atLeastOnce())
            ->method('item')
            ->with(0)
            ->willReturn((object) ['nodeValue' => $value, 'parentNode' => (object) ['localName' => 'is']])
        ;

        $nodeMock = $this->createMock(DOMElement::class);
        $nodeMock
            ->expects(self::atLeastOnce())
            ->method('getElementsByTagName')
            ->with(CellValueFormatter::XML_NODE_INLINE_STRING_VALUE)
            ->willReturn($nodeListMock)
        ;

        $formatter = new CellValueFormatter(
            new SharedStringsManager(
                uniqid(),
                new Options(),
                new WorkbookRelationshipsManager(uniqid()),
                new CachingStrategyFactory(new MemoryLimit('1'))
            ),
            self::createStub(StyleManagerInterface::class),
            false,
            false,
            new Escaper\XLSX()
        );
        $formattedValue = ReflectionHelper::callMethodOnObject($formatter, 'formatInlineStringCellValue', $nodeMock);

        self::assertSame($expectedFormattedValue, $formattedValue);
    }

    public static function provideFormatInlineStringCellValueCases(): iterable
    {
        return [
            ['A', 'A'],
            [' A ', ' A '],
            ["\n\tA\n\t", "\n\tA\n\t"],
            [' ', ' '],
        ];
    }
}
