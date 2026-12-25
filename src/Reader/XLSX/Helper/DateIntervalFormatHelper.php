<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Helper;

use DateInterval;

final readonly class DateIntervalFormatHelper
{
    private const int MAX_DECIMALS = 3;

    /**
     * @see https://www.php.net/manual/en/dateinterval.format.php.
     */
    private const array dateIntervalFormats = [
        'hh' => '%H',
        'h' => '%h',
        'mm' => '%I',
        'm' => '%i',
        'ss' => '%S',
        's' => '%s',
    ];

    /**
     * Excel stores durations as fractions of days (24h = 1).
     *
     * Only fills hours/minutes/seconds because those are the only values that we can format back out again.
     * Excel can also only handle those units as duration.
     * PHP's DateInterval is also quite limited - it will not automatically convert unit overflow
     *  (60 seconds are not converted to 1 minute).
     *
     * By default, seconds are rounded to milliseconds: it's the highest precision Excel can display,
     * and it hides the rounding errors of durations computed from two timestamps.
     *
     * @param int<0, 3> $numDecimals Number of decimals to keep in the seconds
     */
    public static function createDateIntervalFromHours(float $dayFractions, int $numDecimals = self::MAX_DECIMALS): DateInterval
    {
        $unitsPerSecond = 10 ** $numDecimals;
        $time = abs($dayFractions) * 24; // convert to hours
        $hours = floor($time);
        $units = (int) round(($time - $hours) * 3600 * $unitsPerSecond); // must cast to int for type strict compare below

        // Bubble up rounding gain if we ended up with a full hour - disadvantage of using fraction of days for small durations:
        if (3600 * $unitsPerSecond === $units) {
            $units = 0;
            ++$hours;
        }

        $seconds = intdiv($units, $unitsPerSecond);
        $minutes = intdiv($seconds, 60);
        $seconds %= 60;

        $interval = new DateInterval("P0DT{$hours}H{$minutes}M{$seconds}S");
        // DateInterval truncates to whole microseconds, so add half of one to make up for floating point errors
        $interval->f = $units % $unitsPerSecond / $unitsPerSecond + 0.000_000_5;
        if ($dayFractions < 0) {
            $interval->invert = 1;
        }

        return $interval;
    }

    public static function isDurationFormat(string $excelFormat): bool
    {
        // Only consider formats with leading brackets as valid duration formats (e.g. "[hh]:mm", "[mm]:ss", etc.).
        // The seconds can have up to 3 decimals (e.g. "[h]:mm:ss.000").
        // The codes are case insensitive, LibreOffice uses "[HH]:MM:SS".
        // Only the first section counts, other sections may follow after a ";" (e.g. "[h]:mm:ss;@").
        // See §18.8.31 of ECMA-376 for more detail.
        return 1 === preg_match('/^(\[hh?](:mm(:ss(\.0{1,3})?)?)?|\[mm?](:ss(\.0{1,3})?)?|\[ss?](\.0{1,3})?)(;|$)/i', $excelFormat);
    }

    public static function toPHPDateIntervalFormat(string $excelDateFormat, string &$startUnit): string
    {
        $startUnitStarted = false;
        $phpFormatParts = [];
        $firstSection = strtolower(explode(';', $excelDateFormat, 2)[0]);
        $numDecimals = self::getNumDecimals($excelDateFormat);
        if (0 < $numDecimals) {
            $firstSection = substr($firstSection, 0, -$numDecimals - 1);
        }
        $formatParts = explode(':', str_replace(['[', ']'], '', $firstSection));
        foreach ($formatParts as $formatPart) {
            if (false === $startUnitStarted) {
                $startUnit = $formatPart;
                $startUnitStarted = true;
            }
            $phpFormatParts[] = self::dateIntervalFormats[$formatPart];
        }

        // Add the minus sign for potential negative durations:
        return '%r'.implode(':', $phpFormatParts).(0 < $numDecimals ? '.%F' : '');
    }

    /**
     * Returns how many decimals the seconds have in the given duration format.
     *
     * @return int<0, 3>
     */
    public static function getNumDecimals(string $excelDateFormat): int
    {
        return 1 === preg_match('/^[^;.]*\.(0+)/', $excelDateFormat, $matches) ? min(\strlen($matches[1]), self::MAX_DECIMALS) : 0;
    }

    public static function formatDateInterval(DateInterval $dateInterval, string $excelDateFormat): string
    {
        $startUnit = '';
        $phpFormat = self::toPHPDateIntervalFormat($excelDateFormat, $startUnit);

        // We have to move the hours to minutes or hours+minutes to seconds if the format in Excel did the same:
        $startUnit = $startUnit[0]; // only take the first char
        $dateIntervalClone = clone $dateInterval;
        if ('m' === $startUnit) {
            $dateIntervalClone->i = $dateIntervalClone->i + $dateIntervalClone->h * 60;
            $dateIntervalClone->h = 0;
        } elseif ('s' === $startUnit) {
            $dateIntervalClone->s = $dateIntervalClone->s + $dateIntervalClone->i * 60 + $dateIntervalClone->h * 3600;
            $dateIntervalClone->i = 0;
            $dateIntervalClone->h = 0;
        }

        $formatted = $dateIntervalClone->format($phpFormat);
        $numDecimals = self::getNumDecimals($excelDateFormat);

        // PHP always writes 6 decimals:
        return 0 < $numDecimals ? substr($formatted, 0, $numDecimals - 6) : $formatted;
    }
}
