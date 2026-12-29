<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager\SharedStringsCaching;

use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionHelper;

/**
 * @internal
 */
final class CachingStrategyFactoryTest extends TestCase
{
    #[DataProvider('provideCreateBestCachingStrategyCases')]
    public function testCreateBestCachingStrategy(?int $sharedStringsUniqueCount, string $memoryLimitInKB, string $expectedStrategyClassName): void
    {
        $strategy = (new CachingStrategyFactory(new MemoryLimit($memoryLimitInKB)))
            ->createBestCachingStrategy($sharedStringsUniqueCount, (new TestUsingResource())->getTempFolderPath())
        ;

        self::assertSame($expectedStrategyClassName, $strategy::class);

        $strategy->clearCache();
    }

    public static function provideCreateBestCachingStrategyCases(): iterable
    {
        return [
            [null, '-1', FileBasedStrategy::class],
            [-1, '-1', FileBasedStrategy::class],
            [0, '-1', InMemoryStrategy::class],
            [CachingStrategyFactory::MAX_NUM_STRINGS_PER_TEMP_FILE - 1, '-1', InMemoryStrategy::class],
            [CachingStrategyFactory::MAX_NUM_STRINGS_PER_TEMP_FILE, '-1', FileBasedStrategy::class],
            [CachingStrategyFactory::MAX_NUM_STRINGS_PER_TEMP_FILE + 10, '-1', FileBasedStrategy::class],
            [CachingStrategyFactory::MAX_NUM_STRINGS_PER_TEMP_FILE - 10, '-1', InMemoryStrategy::class],
            [10, (CachingStrategyFactory::AMOUNT_MEMORY_NEEDED_PER_STRING_IN_KB * 10).'KB', FileBasedStrategy::class],
            [15, (CachingStrategyFactory::AMOUNT_MEMORY_NEEDED_PER_STRING_IN_KB * 10).'KB', FileBasedStrategy::class],
            [9, (CachingStrategyFactory::AMOUNT_MEMORY_NEEDED_PER_STRING_IN_KB * 10).'KB', InMemoryStrategy::class],
            [10, (CachingStrategyFactory::AMOUNT_MEMORY_NEEDED_PER_STRING_IN_KB * 10 + 1).'KB', InMemoryStrategy::class],
            [5, (CachingStrategyFactory::AMOUNT_MEMORY_NEEDED_PER_STRING_IN_KB * 10).'KB', InMemoryStrategy::class],
        ];
    }

    #[DataProvider('provideShouldLimitTheLengthOfTheStringsInMemoryCases')]
    public function testShouldLimitTheLengthOfTheStringsInMemory(string $memoryLimit, int $expectedMaxBytesInMemory): void
    {
        $strategy = (new CachingStrategyFactory(new MemoryLimit($memoryLimit)))
            ->createBestCachingStrategy(1, (new TestUsingResource())->getTempFolderPath())
        ;

        self::assertInstanceOf(InMemoryStrategy::class, $strategy);
        self::assertSame($expectedMaxBytesInMemory, ReflectionHelper::getValueOnObject($strategy, 'maxBytesInMemory'));
    }

    public static function provideShouldLimitTheLengthOfTheStringsInMemoryCases(): iterable
    {
        return [
            ['-1', 16 * 1024 * 1024],
            ['invalid', 16 * 1024 * 1024],
            ['64K', 8 * 1024],
            ['128M', 16 * 1024 * 1024],
            ['1G', 128 * 1024 * 1024],
        ];
    }

    #[DataProvider('provideGetMemoryLimitInKBCases')]
    public function testGetMemoryLimitInKB(string $memoryLimitFormatted, float $expectedMemoryLimitInKB): void
    {
        self::assertSame($expectedMemoryLimitInKB, (new MemoryLimit($memoryLimitFormatted))->getMemoryLimitInKB());
    }

    public static function provideGetMemoryLimitInKBCases(): iterable
    {
        return [
            ['-1', -1],
            ['invalid', -1],
            ['1024B', 1],
            ['128K', 128],
            ['256KB', 256],
            ['512M', 512 * 1024],
            ['2MB', 2 * 1024],
            ['1G', 1 * 1024 * 1024],
            ['10GB', 10 * 1024 * 1024],
            ['2T', 2 * 1024 * 1024 * 1024],
            ['5TB', 5 * 1024 * 1024 * 1024],
        ];
    }
}
