<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class StyleManagerTest extends TestCase
{
    public function testShouldFormatNumericValueAsDateWithDefaultStyle(): void
    {
        $styleManager = $this->getStyleManagerMock();
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(0);
        self::assertFalse($shouldFormatAsDate);
    }

    public function testShouldReturnEmptyNumberFormatCodeForUnknownStyleId(): void
    {
        $styleManager = $this->getStyleManagerMock();
        $numberFormatCode = $styleManager->getNumberFormatCode(0);

        self::assertEmpty($numberFormatCode);
    }

    public function testShouldReturnEmptyNumberFormatCodeForNoNumFmtId(): void
    {
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => null, 'numFmtId' => null]]);
        $numberFormatCode = $styleManager->getNumberFormatCode(1);

        self::assertEmpty($numberFormatCode);
    }

    public function testShouldFormatNumericValueAsDateWhenShouldNotApplyNumberFormat(): void
    {
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => false, 'numFmtId' => 14]]);
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);
        self::assertFalse($shouldFormatAsDate);
    }

    public function testShouldFormatNumericValueAsDateWithGeneralFormat(): void
    {
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => true, 'numFmtId' => 0]]);
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);
        self::assertFalse($shouldFormatAsDate);
    }

    public function testShouldFormatNumericValueAsDateWithNonDateBuiltinFormat(): void
    {
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => true, 'numFmtId' => 9]]);
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);
        self::assertFalse($shouldFormatAsDate);
    }

    public function testShouldFormatNumericValueAsDateWithNoNumFmtId(): void
    {
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => true, 'numFmtId' => null]]);
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);
        self::assertFalse($shouldFormatAsDate);
    }

    public function testShouldFormatNumericValueAsDateWithBuiltinDateFormats(): void
    {
        $builtinNumFmtIdsForDate = [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47];

        foreach ($builtinNumFmtIdsForDate as $builtinNumFmtIdForDate) {
            $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => true, 'numFmtId' => $builtinNumFmtIdForDate]]);
            $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);

            self::assertTrue($shouldFormatAsDate);
        }
    }

    public function testShouldFormatNumericValueAsDateWithEastAsianDateFormats(): void
    {
        foreach ([...range(27, 36), ...range(50, 58)] as $numFmtId) {
            $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => true, 'numFmtId' => $numFmtId]]);

            self::assertTrue($styleManager->shouldFormatNumericValueAsDate(1));
            self::assertNotSame('', $styleManager->getNumberFormatCode(1));
        }
    }

    public function testEastAsianFormatsThatAreDatesOrTimesShouldShowBoth(): void
    {
        // these ids are times in "zh-tw" (and some of them in "zh-cn"), but dates in "ja-jp" and "ko-kr"
        foreach ([34, 35, 52, 53, 55, 56] as $numFmtId) {
            $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => true, 'numFmtId' => $numFmtId]]);

            self::assertSame('yyyy/m/d h:mm:ss', $styleManager->getNumberFormatCode(1));
        }
    }

    public function testFormatOfTheFileShouldReplaceEastAsianDateFormat(): void
    {
        $stylesAttributes = [[], ['applyNumberFormat' => true, 'numFmtId' => 31]];

        $styleManager = $this->getStyleManagerMock($stylesAttributes, [31 => 'yyyy"年"m"月"d"日"']);
        self::assertTrue($styleManager->shouldFormatNumericValueAsDate(1));
        self::assertSame('yyyy"年"m"月"d"日"', $styleManager->getNumberFormatCode(1));

        $styleManager = $this->getStyleManagerMock($stylesAttributes, [31 => '0.00']);
        self::assertFalse($styleManager->shouldFormatNumericValueAsDate(1));
    }

    public function testShouldFormatNumericValueAsDateWhenApplyNumberFormatNotSetAndUsingBuiltinDateFormat(): void
    {
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => null, 'numFmtId' => 14]]);
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);

        self::assertTrue($shouldFormatAsDate);
    }

    public function testShouldFormatNumericValueAsDateWhenApplyNumberFormatNotSetAndUsingBuiltinNonDateFormat(): void
    {
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => null, 'numFmtId' => 9]]);
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);

        self::assertFalse($shouldFormatAsDate);
    }

    public function testShouldFormatNumericValueAsDateWhenCustomNumberFormatNotFound(): void
    {
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => true, 'numFmtId' => 165]], [166 => []]);
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);

        self::assertFalse($shouldFormatAsDate);
    }

    #[DataProvider('provideShouldFormatNumericValueAsDateWithCustomDateFormatsCases')]
    public function testShouldFormatNumericValueAsDateWithCustomDateFormats(string $numberFormat, bool $expectedResult): void
    {
        $numFmtId = 165;
        $styleManager = $this->getStyleManagerMock([[], ['applyNumberFormat' => true, 'numFmtId' => $numFmtId]], [$numFmtId => $numberFormat]);
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);

        self::assertSame($expectedResult, $shouldFormatAsDate);
    }

    public static function provideShouldFormatNumericValueAsDateWithCustomDateFormatsCases(): iterable
    {
        return [
            // number format, expectedResult
            ['[$-409]dddd\,\ mmmm\ d\,\ yy', true],
            ['[$-409]d\-mmm\-yy;@', true],
            ['[$-409]d\-mmm\-yyyy;@', true],
            ['mm/dd/yy;@', true],
            ['MM/DD/YY;@', true],
            ['[$-F800]dddd\,\ mmmm\ dd\,\ yyyy', true],
            ['m/d;@', true],
            ['m/d/yy;@', true],
            ['[$-409]d\-mmm;@', true],
            ['[$-409]dd\-mmm\-yy;@', true],
            ['[$-409]mmm\-yy;@', true],
            ['[$-409]mmmm\-yy;@', true],
            ['[$-409]mmmm\ d\,\ yyyy;@', true],
            ['[$-409]m/d/yy\ h:mm\ AM/PM;@', true],
            ['m/d/yy\ h:mm;@', true],
            ['[$-409]mmmmm;@', true],
            ['[$-409]MMmmM;@', true],
            ['[$-409]mmmmm\-yy;@', true],
            ['m/d/yyyy;@', true],
            ['[$-409]m/d/yy\--h:mm;@', true],
            // "e" is the year in the era
            ['e', true],
            // "aaa" and "aaaa" are the day of the week
            ['aaa', true],
            ['aaaa;@', true],
            ['\(aaa\)', true],
            ['[$-411]aaaa', true],
            ['AAA', true],
            ['\a\a\a', false],
            ['"aaa"', false],
            ['General', false],
            ['GENERAL', false],
            // the letters of "General" are not date codes next to something else either
            ['General" kg"', false],
            ['General;[Red]\-GENERAL', false],
            ['[DBNum1][$-804]General', false],
            ['[<1]h:mm;General', true],
            // the character after "_" is only a space as wide as it, the one after "*" is repeated
            ['_-* #,##0.00\ _C_H_F_-;\-* #,##0.00\ _C_H_F_-;_-* "-"??\ _C_H_F_-;_-@_-', false],
            ['0*d', false],
            ['_-d/m/yyyy_-', true],
            ['\_d', true],
            ['\*d', true],
            ['\ma\yb\e', false],
            ['[Red]foo;', false],
            ['foo "mm/dd/yy"', false],
            // Brackets that are never closed are not removed, but the ones on the next lines still are
            ['[d', true],
            ['[[d\]', true],
            ["[[\n[d]0", false],
            ["[[\n[d]0d", true],
        ];
    }

    public function testUnclosedBracketsShouldNotTakeQuadraticTime(): void
    {
        $styleManager = $this->getStyleManagerMock(
            [[], ['applyNumberFormat' => true, 'numFmtId' => 165]],
            [165 => str_repeat('[', 100_000).'\]']
        );

        $start = microtime(true);
        self::assertFalse($styleManager->shouldFormatNumericValueAsDate(1));
        self::assertLessThan(1, microtime(true) - $start);
    }

    public function testShouldFormatScientificNotationAsDate(): void
    {
        $styleManager = $this->getStyleManagerMock(
            [
                1 => [
                    'numFmtId' => 165,
                    'applyNumberFormat' => null,
                ],
            ],
            [
                165 => '0.00E+00',
            ],
        );
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);
        self::assertFalse($shouldFormatAsDate);
    }

    #[DataProvider('provideShouldFormatScientificNotationVariantsAsDateCases')]
    public function testShouldFormatScientificNotationVariantsAsDate(string $numberFormat): void
    {
        $styleManager = $this->getStyleManagerMock(
            [
                1 => [
                    'numFmtId' => 165,
                    'applyNumberFormat' => null,
                ],
            ],
            [
                165 => $numberFormat,
            ],
        );
        $shouldFormatAsDate = $styleManager->shouldFormatNumericValueAsDate(1);
        self::assertFalse($shouldFormatAsDate);
    }

    public static function provideShouldFormatScientificNotationVariantsAsDateCases(): iterable
    {
        return [
            'comma decimal separator' => ['0,00E+00'],
            'negative exponent' => ['0.00E-00'],
            'fewer decimals' => ['0.0E+00'],
            'grouping separator' => ['#,##0.0E+0'],
            'no decimal' => ['0E+00'],
            'lowercase e' => ['0.00e+00'],
            'text section suffix' => ['0.00E+00;@'],
        ];
    }

    private function getStyleManagerMock(array $styleAttributes = [], array $customNumberFormats = []): Stub&StyleManager
    {
        $styleManager = self::getStubBuilder(StyleManager::class)
            ->setConstructorArgs(['/path/to/file.xlsx', uniqid()])
            ->onlyMethods(['getCustomNumberFormats', 'getStylesAttributes'])
            ->getStub()
        ;

        $styleManager->method('getStylesAttributes')->willReturn($styleAttributes);
        $styleManager->method('getCustomNumberFormats')->willReturn($customNumberFormats);

        return $styleManager;
    }
}
