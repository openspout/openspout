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
            // Only a semicolon outside a literal or a spacing code starts a new section
            ['yyyy-mm-dd"; "hh:mm;@', 'Y-m-d\;\ H:i'],
            ['yyyy-mm-dd\;hh:mm;@', 'Y-m-d;H:i'],
            ['yyyy_;mm;@', 'Y m'],
            ['yyyy*;mm;@', 'Ym'],
            // Backslash-escaped characters are literals
            ['yyyy-mm-dd\Thh:mm:ss', 'Y-m-d\TH:i:s'],
            ['yyyy-mm-dd\THH:MM:SS.s', 'Y-m-d\TH:i:s'],
            ['d\-m\-yyyy', 'j-n-Y'],
            ['dd\ \d\a\y\s', 'd \d\a\y\s'],
            // "_" leaves a space as wide as the next character, "*" fills the cell with the next character
            ['d/m/yyyy_)', 'j/n/Y '],
            ['_-dd/mm/yyyy_d', ' d/m/Y '],
            ['* yyyy-mm-dd', 'Y-m-d'],
            ['yyyy*dmm', 'Ym'],
            // the character after a code can be "_" or "*" itself
            ['*_yyyy', 'Y'],
            ['*_dd/mm/yyyy', 'd/m/Y'],
            ['yyyy_*dd', 'Y d'],
            ['yyyy_€mm*€', 'Y m'],
            ['yyyy\_mm\*dd', 'Y_m*d'],
            ['yyyy"_m*d"', 'Y\_\m\*\d'],
            // The 12-hour marker applies to hours outside of the part containing it
            ['h:mm\h AM/PM', 'g:i\h A'],
            ['h:mm "h" AM/PM', 'g:i \h A'],
            ['hh:mm "AM/PM"', 'H:i \A\M\/\P\M'],
            // Brackets that are never closed are kept, and empty ones don't hide the next ones
            ['[$-409]d[[', 'j[['],
            ['[]d[$-409]', '[]j'],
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

            // The short "A/P" marker is a 12-hour marker too
            ['h:mm A/P', 'g:i A'],
            ['[$-409]hh:mm:ss a/p;@', 'h:i:s a'],
            ['h:mm "A/P"', 'G:i \A\/\P'],
            // Codes in brackets are not part of the date, whatever their number and position
            ['[ENG][$-409]d\-mmm\-yyyy;@', 'j-M-Y'],
            ['[DBNum1][$-804]yyyy"年"m"月"d"日";@', 'Y\年n\月j\日'],
            ['[$-804][DBNum1]yyyy', 'Y'],
            ['[Red]yyyy-mm-dd', 'Y-m-d'],
            ['m/d/yyyy\ [$-409]h:mm\ AM/PM;@', 'n/j/Y g:i A'],
            // ... unless they are literals
            ['yyyy "[Red]"', 'Y \[\R\e\d\]'],
            ['\[yyyy\]', '[Y]'],
            // "m" and "mm" are the minutes next to the hours or the seconds, even with literals in between
            ['dd/mm/yyyy hh"h"mm', 'd/m/Y H\hi'],
            ['h\hmm', 'G\hi'],
            ['h"時"mm"分"ss"秒"', 'G\時i\分s\秒'],
            ['mm"m"ss"s"', 'i\ms\s'],
            ['H.MM', 'G.i'],
            ['MM-SS', 'i-s'],
            ['h:m:s', 'G:i:s'],
            // ... otherwise they are the month
            ['yyyy:mm:dd', 'Y:m:d'],
            ['hh mmm', 'H M'],
            ['mmm ss', 'M s'],
            ['"h" m "month"', '\h n \m\o\n\t\h'],
            ['"m" ss', '\m s'],
            ['"m"ss"s"', '\ms\s'],
        ];
    }

    public function testUnclosedBracketsShouldNotTakeQuadraticTime(): void
    {
        $brackets = str_repeat('[', 200_000);

        $start = microtime(true);
        self::assertSame('j'.$brackets, DateFormatHelper::toPHPDateFormat('d'.$brackets));
        self::assertLessThan(1, microtime(true) - $start);
    }
}
