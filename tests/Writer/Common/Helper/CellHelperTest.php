<?php

declare(strict_types=1);

namespace OpenSpout\Writer\Common\Helper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class CellHelperTest extends TestCase
{
    #[DataProvider('provideGetColumnLettersFromColumnIndexCases')]
    public function testGetColumnLettersFromColumnIndex(int $columnIndex, string $expectedColumnLetters): void
    {
        self::assertSame($expectedColumnLetters, CellHelper::getColumnLettersFromColumnIndex($columnIndex));
    }

    public static function provideGetColumnLettersFromColumnIndexCases(): iterable
    {
        return [
            [0, 'A'],
            [1, 'B'],
            [25, 'Z'],
            [26, 'AA'],
            [28, 'AC'],
        ];
    }

    #[DataProvider('provideFormatNumberCases')]
    public function testFormatNumber(float|int $number, string $expectedString): void
    {
        self::assertSame($expectedString, CellHelper::formatNumber($number));
    }

    public static function provideFormatNumberCases(): iterable
    {
        return [
            'int' => [PHP_INT_MAX, '9223372036854775807'],
            'float' => [10.2, '10.2'],
            'float without decimals' => [10.0, '10'],
            'float with more than 14 digits' => [1234567890123.45, '1234567890123.45'],
            'float greater than 14 digits' => [1234567890123456.0, '1234567890123456'],
            'float that cannot be written with 15 digits' => [0.1 + 0.2, '0.30000000000000004'],
            'float with exponent' => [1.5e100, '1.5E+100'],
            'infinite float' => [INF, 'INF'],
        ];
    }
}
