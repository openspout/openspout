<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Helper;

/**
 * @internal
 */
final readonly class DateFormatHelper
{
    public const string KEY_GENERAL = 'general';
    public const string KEY_HOUR_12 = '12h';
    public const string KEY_HOUR_24 = '24h';

    /**
     * This map is used to replace Excel format characters by their PHP equivalent.
     * Keys should be ordered from longest to smallest.
     * Mapping between Excel format characters and PHP format characters.
     */
    private const array excelDateFormatToPHPDateFormatMapping = [
        self::KEY_GENERAL => [
            // Time
            'am/pm' => 'A',  // Uppercase Ante meridiem and Post meridiem
            'a/p' => 'A',  // Uppercase Ante meridiem and Post meridiem ("A/P" should only show the 1st letter...)
            'ss' => 's',  // Seconds, with leading zeros
            '.s' => '',   // Ignore (fractional seconds format does not exist in PHP)

            // Date
            'e' => 'Y',  // Full numeric representation of a year, 4 digits
            'yyyy' => 'Y',  // Full numeric representation of a year, 4 digits
            'yy' => 'y',  // Two digit representation of a year
            'mmmmm' => 'M',  // Short textual representation of a month, three letters ("mmmmm" should only contain the 1st letter...)
            'mmmm' => 'F',  // Full textual representation of a month
            'mmm' => 'M',  // Short textual representation of a month, three letters
            'mm' => 'm',  // Numeric representation of a month, with leading zeros
            'm' => 'n',  // Numeric representation of a month, without leading zeros
            'dddd' => 'l',  // Full textual representation of the day of the week
            'aaaa' => 'l',  // Full textual representation of the day of the week (localized in Excel)
            'ddd' => 'D',  // Textual representation of a day, three letters
            'aaa' => 'D',  // Textual representation of a day, three letters (localized in Excel)
            'dd' => 'd',  // Day of the month, 2 digits with leading zeros
            'd' => 'j',  // Day of the month without leading zeros
        ],
        self::KEY_HOUR_12 => [
            'hh' => 'h',  // 12-hour format of an hour without leading zeros
            'h' => 'g',  // 12-hour format of an hour without leading zeros
        ],
        self::KEY_HOUR_24 => [
            'hh' => 'H',  // 24-hour hours with leading zero
            'h' => 'G',  // 24-hour format of an hour without leading zeros
        ],
    ];

    /**
     * Converts the given Excel date format to a format understandable by the PHP date function.
     *
     * @param string $excelDateFormat Excel date format
     *
     * @return string PHP date format (as defined here: http://php.net/manual/en/function.date.php)
     */
    public static function toPHPDateFormat(string $excelDateFormat): string
    {
        // Remove the codes in brackets (locale, color, numeral shape...), there can be several of them:
        // [[ENG][$-409]d-mmm-yyyy] or [[DBNum1][$-804]yyyy]. Quoted and backslash-escaped brackets are literals,
        // and the elapsed time codes ([h], [mm]...) are not removed as they stand for a value.
        // See §18.8.31 of ECMA-376 for more detail.
        // When a bracket is never closed, the ones after it aren't either: they are skipped, as looking for
        // the end of each of them takes a time proportional to the square of the length.
        $dateFormat = preg_replace(
            '/(?:"[^"]*"|\\\.)(*SKIP)(*FAIL)|\[(?!(?:h+|m+|s+)\])(?:[^\]]+\]|[^\]]*+(*SKIP)(*FAIL))/i',
            '',
            $excelDateFormat
        );
        \assert(null !== $dateFormat);

        // Keep the first section. A semicolon can also be literal text or the
        // character whose width or repetition is specified by "_" or "*".
        $dateFormat = preg_replace('/(?:"[^"]*"|\\\.|[_*].)(*SKIP)(*FAIL)|;.*/s', '', $dateFormat);
        \assert(null !== $dateFormat);

        // "_" leaves a space as wide as the next character, and "*" repeats the next character to fill the cell.
        // For instance, [d/m/yyyy_)] should result in [j/n/Y ] and not [j/n/Y_)]
        $dateFormat = preg_replace_callback(
            '/(?:"[^"]*"|\\\.)(*SKIP)(*FAIL)|([_*])./u',
            static fn (array $matches): string => '_' === $matches[1] ? ' ' : '',
            $dateFormat
        );
        \assert(null !== $dateFormat);

        // A backslash makes the next character a literal. Letters must stay literal in the PHP format too,
        // so they are turned into quoted text, handled below. Other characters are never PHP format
        // characters, so the backslash can simply be dropped.
        // For instance, [yyyy-mm-dd\Thh] should result in [Y-m-d\TH] and not [Y-m-dtH]
        $dateFormat = preg_replace_callback('/"[^"]*"|\\\([a-zA-Z])|\\\(.)/', static function (array $matches): string {
            if (isset($matches[2])) {
                return $matches[2];
            }

            if (isset($matches[1])) {
                return '"'.$matches[1].'"';
            }

            return $matches[0];
        }, $dateFormat);
        \assert(null !== $dateFormat);

        $dateFormat = self::transformMinutes($dateFormat);

        // Double quotes are used to escape characters that must not be interpreted.
        // For instance, ["Day " dd] should result in "Day 13" and we should not try to interpret "D", "a", "y"
        // By exploding the format string using double quote as a delimiter, we can get all parts
        // that must be transformed (even indexes) and all parts that must not be (odd indexes).
        $dateFormatParts = explode('"', $dateFormat);

        // The 12-hour marker applies to the whole format, not only to the part it is in
        $has12HourFormatMarker = self::has12HourFormatMarker(implode('', array_filter(
            $dateFormatParts,
            static fn (int $partIndex): bool => 0 === $partIndex % 2,
            ARRAY_FILTER_USE_KEY
        )));

        foreach ($dateFormatParts as $partIndex => $dateFormatPart) {
            // do not look at odd indexes
            if (1 === $partIndex % 2) {
                continue;
            }

            // Make sure all characters are lowercase, as the mapping table is using lowercase characters
            $transformedPart = strtolower($dateFormatPart);

            // Apply general transformation first...
            $generalMapping = self::excelDateFormatToPHPDateFormatMapping[self::KEY_GENERAL];
            if (str_contains($dateFormatPart, 'am/pm')) {
                $generalMapping['am/pm'] = 'a'; // Lowercase "am/pm" shows a lowercase "am" or "pm"
            }
            if (str_contains($dateFormatPart, 'a/p')) {
                $generalMapping['a/p'] = 'a';
            }
            $transformedPart = strtr($transformedPart, $generalMapping);

            // ... then apply hour transformation, for 12-hour or 24-hour format
            if ($has12HourFormatMarker) {
                $transformedPart = strtr($transformedPart, self::excelDateFormatToPHPDateFormatMapping[self::KEY_HOUR_12]);
            } else {
                $transformedPart = strtr($transformedPart, self::excelDateFormatToPHPDateFormatMapping[self::KEY_HOUR_24]);
            }

            // overwrite the parts array with the new transformed part
            $dateFormatParts[$partIndex] = $transformedPart;
        }

        // Merge all transformed parts back together
        $phpDateFormat = implode('"', $dateFormatParts);

        // Finally, to have the date format compatible with the DateTime::format() function, we need to escape
        // all characters that are inside double quotes (and double quotes must be removed).
        // For instance, ["Day " dd] should become [\D\a\y\ dd]
        return preg_replace_callback('/"(.+?)"/', static function ($matches): string {
            $stringToEscape = $matches[1];
            $letters = preg_split('//u', $stringToEscape, -1, PREG_SPLIT_NO_EMPTY);
            \assert(false !== $letters);

            return '\\'.implode('\\', $letters);
        }, $phpDateFormat);
    }

    /**
     * "m" and "mm" are the minutes right after the hours or right before the seconds, otherwise the month.
     * Only literals can be in between, like in [h:mm], [hh"h"mm] or [mm"m"ss].
     */
    private static function transformMinutes(string $dateFormat): string
    {
        // Quoted text is skipped, its letters are not date codes
        $quotedText = '"[^"]*"(*SKIP)(*FAIL)|';
        $literals = '(?:"[^"]*"|[^a-z"])*';

        $dateFormat = preg_replace(
            [
                '/'.$quotedText.'(h'.$literals.')mm?(?!m)/i',
                '/'.$quotedText.'(?<!m)mm?('.$literals.'s)/i',
            ],
            ['$1i', 'i$1'],
            $dateFormat
        );
        \assert(null !== $dateFormat);

        return $dateFormat;
    }

    /**
     * @param string $excelDateFormat Date format as defined by Excel
     *
     * @return bool Whether the given date format has the 12-hour format marker
     */
    private static function has12HourFormatMarker(string $excelDateFormat): bool
    {
        return false !== stripos($excelDateFormat, 'am/pm')
            || false !== stripos($excelDateFormat, 'a/p');
    }
}
