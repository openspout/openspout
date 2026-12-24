<?php

declare(strict_types=1);

namespace OpenSpout\Common\Helper\Escaper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class ODSTest extends TestCase
{
    #[DataProvider('provideEscapeCases')]
    public function testEscape(string $stringToEscape, string $expectedEscapedString): void
    {
        $escaper = new ODS();
        $escapedString = $escaper->escape($stringToEscape);

        self::assertSame($expectedEscapedString, $escapedString, 'Incorrect escaped string');
    }

    public static function provideEscapeCases(): iterable
    {
        return [
            ['test', 'test'],
            ['carl\'s "pokemon"', 'carl&apos;s &quot;pokemon&quot;'],
            ["\n", "\n"],
            ["\r", "\r"],
            ["\t", "\t"],
            ["\v", '�'],
            ["\f", '�'],
            ["\u{FFFE}", '�'],
            ["\u{FFFF}", '�'],
            ["\u{85}", "\u{85}"],
        ];
    }
}
