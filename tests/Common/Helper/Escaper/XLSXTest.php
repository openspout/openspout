<?php

declare(strict_types=1);

namespace OpenSpout\Common\Helper\Escaper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class XLSXTest extends TestCase
{
    #[DataProvider('provideEscapeCases')]
    public function testEscape(string $stringToEscape, string $expectedEscapedString): void
    {
        $escaper = new XLSX();
        $escapedString = $escaper->escape($stringToEscape);

        self::assertSame($expectedEscapedString, $escapedString, 'Incorrect escaped string');
    }

    public static function provideEscapeCases(): iterable
    {
        return [
            ['test', 'test'],
            ['adam\'s "car"', 'adam\'s &quot;car&quot;'],
            ["\n", "\n"],
            ["\r", '_x000D_'],
            ["a\r\nb", 'a_x000D_'."\n".'b'],
            ["\t", "\t"],
            [\chr(0), '_x0000_'],
            [\chr(4), '_x0004_'],
            ['_x0000_', '_x005F_x0000_'],
            [\chr(21), '_x0015_'],
            ['control '.\chr(21).' character', 'control _x0015_ character'],
            ['control\'s '.\chr(21).' "character"', 'control\'s _x0015_ &quot;character&quot;'],
            ["a\u{FFFE}b", 'a_xFFFE_b'],
            ["\u{FFFF}", '_xFFFF_'],
            ['_x004a_', '_x005F_x004a_'],
            ['_x00Af_', '_x005F_x00Af_'],
            ['_x0041_x0007_', '_x005F_x0041_x005F_x0007_'],
            ['_x005F_x0041_', '_x005F_x005F_x005F_x0041_'],
            ['_xFFFE_', '_x005F_xFFFE_'],
            ['_x000D_', '_x005F_x000D_'],
            ["_x005F\x00", '_x005F_x005F_x0000_'],
            ["_x005F\r_", '_x005F_x005F_x000D__'],
            ["_x005F\u{FFFE}", '_x005F_x005F_xFFFE_'],
            ["_x005F_x005F\x00", '_x005F_x005F_x005F_x005F_x0000_'],
            ["_x000D\x00", '_x005F_x000D_x0000_'],
            ["_x0000\r", '_x005F_x0000_x000D_'],
            ["_x0041\x07", '_x005F_x0041_x0007_'],
            ["_x00af\u{FFFF}", '_x005F_x00af_xFFFF_'],
        ];
    }

    #[DataProvider('provideEscapeExceptCarriageReturnsCases')]
    public function testEscapeExceptCarriageReturns(string $stringToEscape, string $expectedEscapedString): void
    {
        self::assertSame($expectedEscapedString, (new XLSX())->escapeExceptCarriageReturns($stringToEscape));
    }

    public static function provideEscapeExceptCarriageReturnsCases(): iterable
    {
        return [
            ['', ''],
            ['A1<"b"', 'A1&lt;&quot;b&quot;'],
            ["1+\r\n2", "1+\r\n2"],
            ["\r1+\r\r2\r", "\r1+\r\r2\r"],
            [\chr(4), '_x0004_'],
            ['LEN("_x000D_")', 'LEN(&quot;_x005F_x000D_&quot;)'],
        ];
    }

    #[DataProvider('provideUnescapeCases')]
    public function testUnescape(string $stringToUnescape, string $expectedUnescapedString): void
    {
        $escaper = new XLSX();
        $unescapedString = $escaper->unescape($stringToUnescape);

        self::assertSame($expectedUnescapedString, $unescapedString, 'Incorrect escaped string');
    }

    public static function provideUnescapeCases(): iterable
    {
        return [
            ['test', 'test'],
            ['adam&#039;s &quot;car&quot;', 'adam&#039;s &quot;car&quot;'],
            ["\n", "\n"],
            ['_x000D_', "\r"],
            ['a_x000D_'."\n".'b', "a\r\nb"],
            ['_x005F_x000D_', '_x000D_'],
            ["\t", "\t"],
            ['_x0000_', \chr(0)],
            ['_x0004_', \chr(4)],
            ['_x005F_x0000_', '_x0000_'],
            ['_x0015_', \chr(21)],
            ['control _x0015_ character', 'control '.\chr(21).' character'],
            ['control&#039;s _x0015_ &quot;character&quot;', 'control&#039;s '.\chr(21).' &quot;character&quot;'],
            ['a_xFFFE_b', "a\u{FFFE}b"],
            ['_xFFFF_', "\u{FFFF}"],
            ['_x005F_x004a_', '_x004a_'],
            ['_x005F_x00Af_', '_x00Af_'],
            ['_x005F_x0041_x005F_x0007_', '_x0041_x0007_'],
            ['_x005F_x005F_x005F_x0041_', '_x005F_x0041_'],
            ['_x005F_xFFFE_', '_xFFFE_'],
            ['_x005F_x005F_x0000_', "_x005F\x00"],
            ['_x005F_x005F_x000D__', "_x005F\r_"],
            ['_x005F_x005F_xFFFE_', "_x005F\u{FFFE}"],
            ['_x005F_x005F_x005F_x005F_x0000_', "_x005F_x005F\x00"],
            ['_x005F_x000D_x0000_', "_x000D\x00"],
            ['_x005F_x0000_x000D_', "_x0000\r"],
            ['_x005F_x0041_x0007_', "_x0041\x07"],
            ['_x005F_x00af_xFFFF_', "_x00af\u{FFFF}"],
        ];
    }
}
