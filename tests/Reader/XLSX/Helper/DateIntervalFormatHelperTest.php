<?php

declare(strict_types=1);

namespace Reader\XLSX\Helper;

use DateInterval;
use OpenSpout\Reader\XLSX\Helper\DateIntervalFormatHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class DateIntervalFormatHelperTest extends TestCase
{
    #[DataProvider('getExcelFormatsToPhpFormats')]
    public function testIsDurationFormatValid(string $excelDateFormat, string $expectedPHPDateFormat): void
    {
        self::assertTrue(DateIntervalFormatHelper::isDurationFormat($excelDateFormat));
    }

    public function testIsDurationFormatInvalid(): void
    {
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('[hh]:mm:ssx'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('x[hh]:mm:ss'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('yyyy-mm-dd;@'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('h:mm:ss;@'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('0.00;[h]:mm'));
        // these semicolons are literals, not section separators
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('[h]:mm\;'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('[h]:mm";"'));
        // only the seconds can have decimals, up to 3
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('[h].0'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('[h]:mm.0'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('[mm].0'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('[h]:mm:ss.'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('[h]:mm:ss.0000'));
        self::assertFalse(DateIntervalFormatHelper::isDurationFormat('mm:ss.0'));
    }

    #[DataProvider('getExcelFormatsToPhpFormats')]
    public function testToPHPDateFormat(string $excelDateFormat, string $expectedPHPDateFormat): void
    {
        $startUnit = '';
        $phpDateFormat = DateIntervalFormatHelper::toPHPDateIntervalFormat($excelDateFormat, $startUnit);
        self::assertSame($expectedPHPDateFormat, $phpDateFormat);
    }

    /**
     * @return string[][]
     */
    public static function getExcelFormatsToPhpFormats(): iterable
    {
        return [
            ['[hh]', '%r%H'],
            ['[hh]:mm', '%r%H:%I'],
            ['[hh]:mm:ss', '%r%H:%I:%S'],
            ['[h]', '%r%h'],
            ['[h]:mm', '%r%h:%I'],
            ['[h]:mm:ss', '%r%h:%I:%S'],
            ['[mm]', '%r%I'],
            ['[mm]:ss', '%r%I:%S'],
            ['[m]', '%r%i'],
            ['[m]:ss', '%r%i:%S'],
            ['[ss]', '%r%S'],
            ['[s]', '%r%s'],
            ['[h]:mm:ss;@', '%r%h:%I:%S'],
            ['[h]:mm;@', '%r%h:%I'],
            ['[mm]:ss;@', '%r%I:%S'],
            ['[h]:mm;[Red]-[h]:mm', '%r%h:%I'],
            ['[hh]:mm:ss;-[hh]:mm:ss;0;@', '%r%H:%I:%S'],
            ['[h]:mm:ss.0', '%r%h:%I:%S.%F'],
            ['[hh]:mm:ss.000', '%r%H:%I:%S.%F'],
            ['[mm]:ss.00', '%r%I:%S.%F'],
            ['[s].000', '%r%s.%F'],
            ['[h]:mm:ss.000;@', '%r%h:%I:%S.%F'],
            ['[h]:mm:ss;-[h]:mm:ss.000', '%r%h:%I:%S'],
            ['[HH]:MM:SS', '%r%H:%I:%S'],
            ['[HH]:MM:SS.00;@', '%r%H:%I:%S.%F'],
            ['[H]:mm', '%r%h:%I'],
            ['[MM]:SS', '%r%I:%S'],
            ['[S]', '%r%s'],
        ];
    }

    #[DataProvider('provideCreateDateIntervalFromHoursCases')]
    public function testCreateDateIntervalFromHours(float $dayFractions, string $expected): void
    {
        $interval = DateIntervalFormatHelper::createDateIntervalFromHours($dayFractions, 0);
        self::assertSame($expected, $interval->format('%R%H:%I:%S'));
    }

    public static function provideCreateDateIntervalFromHoursCases(): iterable
    {
        return [
            [0, '+00:00:00'],
            [1.5, '+36:00:00'],
            [-0.25, '-06:00:00'],
            [1 / 24, '+01:00:00'],
            [1 / 24 / 60, '+00:01:00'],
            [1 / 24 / 60 / 60, '+00:00:01'],
            [11 / 24 + 13 / 24 / 60 + 7 / 24 / 60 / 60, '+11:13:07'],
            [1.75 / 24, '+01:45:00'], // floor() vs. round() test on hours (infection)
            [1.75 / 24 / 60, '+00:01:45'], // floor() vs. round() test on minutes (infection)
            [1.3 / 24 / 60 / 60, '+00:00:01'], // round() vs. ceil() test on seconds (infection)
            [1.7 / 24 / 60 / 60, '+00:00:02'], // round() vs. ceil() test on seconds (infection)
            [59 / 24 / 60 + 59.9 / 24 / 60 / 60, '+01:00:00'], // rounding gain bubbling up
            [59.9 / 24 / 60 / 60, '+00:01:00'], // rounding gain bubbling up
        ];
    }

    #[DataProvider('provideCreateDateIntervalFromHoursKeepsMillisecondsCases')]
    public function testCreateDateIntervalFromHoursKeepsMilliseconds(float $dayFractions, string $expected): void
    {
        $interval = DateIntervalFormatHelper::createDateIntervalFromHours($dayFractions);
        self::assertSame($expected, $interval->format('%R%H:%I:%S.%F'));
    }

    public static function provideCreateDateIntervalFromHoursKeepsMillisecondsCases(): iterable
    {
        return [
            [0, '+00:00:00.000000'],
            [0.25 / 86400, '+00:00:00.250000'],
            [-0.25 / 86400, '-00:00:00.250000'],
            [93_600.999 / 86400, '+26:00:00.999000'],
            [1.249 / 86400, '+00:00:01.249000'],
            [1.2504 / 86400, '+00:00:01.250000'], // round() vs. ceil() test
            [1.2496 / 86400, '+00:00:01.250000'], // round() vs. floor() test
            [59.9996 / 86400, '+00:01:00.000000'], // rounding gain bubbling up to the minutes
            [3599.9996 / 86400, '+01:00:00.000000'], // rounding gain bubbling up to the hours
            [(45_000 + 9.5 / 24) - (45_000 + 8 / 24), '+01:30:00.000000'], // rounding error of two timestamps
        ];
    }

    #[DataProvider('provideFormatDateIntervalWithDecimalsCases')]
    public function testFormatDateIntervalWithDecimals(string $excelDateFormat, string $expected): void
    {
        $interval = DateIntervalFormatHelper::createDateIntervalFromHours(-3661.25 / 86400);
        self::assertSame($expected, DateIntervalFormatHelper::formatDateInterval($interval, $excelDateFormat));
    }

    public static function provideFormatDateIntervalWithDecimalsCases(): iterable
    {
        return [
            ['[h]:mm:ss.0', '-1:01:01.2'],
            ['[h]:mm:ss.00', '-1:01:01.25'],
            ['[hh]:mm:ss.000', '-01:01:01.250'],
            ['[mm]:ss.000', '-61:01.250'],
            ['[s].000', '-3661.250'],
        ];
    }

    public function testFormatDateIntervalDoesNotMutateInterval(): void
    {
        $interval = new DateInterval('PT1H0M0S');
        $formatted = DateIntervalFormatHelper::formatDateInterval($interval, '[m]');
        self::assertSame('60', $formatted);
        self::assertSame(1, $interval->h);
        self::assertSame(0, $interval->i);
    }
}
