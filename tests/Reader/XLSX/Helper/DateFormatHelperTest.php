<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Helper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class DateFormatHelperTest extends TestCase
{
    #[DataProvider('provideToPHPDateFormatCases')]
    public function testToPHPDateFormat(string $excelDateFormat, string $expectedPHPDateFormat): void
    {
        $phpDateFormat = DateFormatHelper::toPHPDateFormat($excelDateFormat);
        self::assertSame($expectedPHPDateFormat, $phpDateFormat);
    }

    public static function provideToPHPDateFormatCases(): iterable
    {
        return [
            // Excel date format, expected PHP date format
            ['m/d/yy hh:mm', 'n/j/y H:i'],
            ['mmm-yy', 'M-y'],
            ['d-mmm-yy', 'j-M-y'],
            ['m/dd/yyyy', 'n/d/Y'],
            ['e mmmmm dddd', 'Y M l'],
            ['MMMM DDD', 'F D'],
            ['hh:mm:ss.s', 'H:i:s'],
            ['h:mm:ss AM/PM', 'g:i:s A'],
            ['hh:mm AM/PM', 'h:i A'],
            ['[$-409]hh:mm AM/PM', 'h:i A'],
            ['[$USD-F480]hh:mm AM/PM', 'h:i A'],
            ['"Day " d', '\D\a\y\  j'],
            ['yy "Year" m "Month"', 'y \Y\e\a\r n \M\o\n\t\h'],
            ['mmm-yy;@', 'M-y'],
            ['[$-409]hh:mm AM/PM;"foo"@', 'h:i A'],
            // Backslash-escaped characters are literals
            ['yyyy-mm-dd\Thh:mm:ss', 'Y-m-d\TH:i:s'],
            ['yyyy-mm-dd\THH:MM:SS.s', 'Y-m-d\TH:i:s'],
            ['d\-m\-yyyy', 'j-n-Y'],
            ['dd\ \d\a\y\s', 'd \d\a\y\s'],
            // The 12-hour marker applies to hours outside of the part containing it
            ['h:mm\h AM/PM', 'g:i\h A'],
            ['h:mm "h" AM/PM', 'g:i \h A'],
            ['hh:mm "AM/PM"', 'H:i \A\M\/\P\M'],
            // "aaa" and "aaaa" are the day of the week
            ['aaa', 'D'],
            ['aaaa', 'l'],
            ['AAAA', 'l'],
            ['[$-411]aaaa', 'l'],
            ['yyyy/m/d\ \(aaa\)', 'Y/n/j (D)'],
            ['m/d aaa h:mm AM/PM', 'n/j D g:i A'],
            ['"aaa" aaa', '\a\a\a D'],
            // A lowercase "am/pm" shows a lowercase "am" or "pm"
            ['h:mm am/pm', 'g:i a'],
            ['hh:mm:ss am/pm', 'h:i:s a'],
            ['[$-409]h:mm am/pm;@', 'g:i a'],
            ['h:mm "AM/PM" am/pm', 'g:i \A\M\/\P\M a'],
            ['m/d aaa h:mm am/pm', 'n/j D g:i a'],
        ];
    }
}
