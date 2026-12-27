<?php

declare(strict_types=1);

namespace Writer\XLSX\Helper;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use OpenSpout\Writer\XLSX\Helper\DateIntervalHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(DateIntervalHelper::class)]
final class DateIntervalHelperTest extends TestCase
{
    #[DataProvider('provideToExcelCases')]
    public function testToExcel(DateInterval $dateTime, float $expected): void
    {
        self::assertEqualsWithDelta($expected, DateIntervalHelper::toExcel($dateTime), 1E-5);
    }

    /**
     * @return array<array-key, array<array-key, DateInterval|float|int>>
     */
    public static function provideToExcelCases(): iterable
    {
        return [
            [DateInterval::createFromDateString('1 year'), 365.25],
            [DateInterval::createFromDateString('2 years'), 730.5],
            [DateInterval::createFromDateString('1 month'), 30.437],
            [DateInterval::createFromDateString('2 months'), 60.874],
            [DateInterval::createFromDateString('1 day'), 1],
            [DateInterval::createFromDateString('2 days'), 2],
            [DateInterval::createFromDateString('1 hour'), 0.04166666666],
            [DateInterval::createFromDateString('2 hours'), 0.08333333333],
            [DateInterval::createFromDateString('1 minute'), 1 / 24 / 60],
            [DateInterval::createFromDateString('2 minutes'), 2 / 24 / 60],
            [DateInterval::createFromDateString('1 second'), 1 / 24 / 60 / 60],
            [DateInterval::createFromDateString('2 seconds'), 2 / 24 / 60 / 60],
            [new DateInterval('PT12H30M0S'), 0.5 + 30 / 24 / 60],
            [self::invert(new DateInterval('PT12H0M0S')), -0.5],
            'February from diff()' => [self::diff('2025-02-01', '2025-03-01'), 28],
            'March from diff()' => [self::diff('2025-03-01', '2025-04-01'), 31],
            'leap year from diff()' => [self::diff('2024-01-01', '2025-01-01'), 366],
            'days and time from diff()' => [self::diff('2025-02-01 00:00', '2025-03-02 12:00'), 29.5],
            'negative from diff()' => [self::diff('2025-03-01', '2025-02-01'), -28],
        ];
    }

    public function testToExcelKeepsFractionalSeconds(): void
    {
        $interval = self::diff('2025-01-01 00:00:00', '2025-01-02 00:00:01.25');
        self::assertEqualsWithDelta(1 + 1.25 / 86400, DateIntervalHelper::toExcel($interval), 1E-12);
        self::assertEqualsWithDelta(-1 - 1.25 / 86400, DateIntervalHelper::toExcel(self::invert($interval)), 1E-12);
    }

    private static function diff(string $start, string $end): DateInterval
    {
        $utc = new DateTimeZone('UTC');

        return (new DateTimeImmutable($start, $utc))->diff(new DateTimeImmutable($end, $utc));
    }

    private static function invert(DateInterval $interval): DateInterval
    {
        $interval->invert = 1;

        return $interval;
    }
}
