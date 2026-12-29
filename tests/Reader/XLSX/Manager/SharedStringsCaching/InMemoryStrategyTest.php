<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager\SharedStringsCaching;

use OpenSpout\Reader\Exception\SharedStringNotFoundException;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionHelper;

/**
 * @internal
 */
final class InMemoryStrategyTest extends TestCase
{
    private string $tempFolder;

    private InMemoryStrategy $strategy;

    protected function setUp(): void
    {
        $this->tempFolder = (new TestUsingResource())->getTempFolderPath();
        $this->strategy = new InMemoryStrategy(3, 10, $this->tempFolder, 2, 100);
    }

    protected function tearDown(): void
    {
        $this->strategy->clearCache();
    }

    public function testShouldNotUseTempFilesWhenStringsFitInMemory(): void
    {
        $this->addStrings(['a', 'b', 'c']);

        self::assertSame('c', $this->strategy->getStringAtIndex(2));
        self::assertSame([], $this->getTempFolderContents());
    }

    public function testShouldCacheExceedingStringsInTempFiles(): void
    {
        $strings = ['a', 'b', 'c', 'd', "e\ne", 'f', 'g', 'h'];
        $this->addStrings($strings);

        self::assertSame(['a', 'b', 'c'], ReflectionHelper::getValueOnObject($this->strategy, 'inMemoryCache'));
        self::assertCount(1, $this->getTempFolderContents());
        foreach ($strings as $index => $string) {
            self::assertSame($string, $this->strategy->getStringAtIndex($index));
        }

        $this->strategy->clearCache();

        self::assertSame([], $this->getTempFolderContents());
    }

    public function testShouldCacheStringsExceedingTheMaxLengthInTempFiles(): void
    {
        // the first 2 strings are exactly as long as allowed; the last one would fit, but comes after a string that doesn't
        $strings = [str_repeat('a', 4), str_repeat('b', 6), 'c', ''];
        $this->addStrings($strings);

        self::assertSame(\array_slice($strings, 0, 2), ReflectionHelper::getValueOnObject($this->strategy, 'inMemoryCache'));
        self::assertCount(1, $this->getTempFolderContents());
        foreach ($strings as $index => $string) {
            self::assertSame($string, $this->strategy->getStringAtIndex($index));
        }
    }

    public function testShouldKeepStringsInOrderOnceAStringIsTooLong(): void
    {
        $strings = [str_repeat('a', 11), 'b', 'c'];
        $this->addStrings($strings);

        self::assertSame([], ReflectionHelper::getValueOnObject($this->strategy, 'inMemoryCache'));
        foreach ($strings as $index => $string) {
            self::assertSame($string, $this->strategy->getStringAtIndex($index));
        }
    }

    public function testClearCacheShouldResetTheLengthOfTheStringsInMemory(): void
    {
        $this->addStrings([str_repeat('a', 10)]);
        $this->strategy->clearCache();
        $this->addStrings([str_repeat('b', 10)]);

        self::assertSame(str_repeat('b', 10), $this->strategy->getStringAtIndex(0));
        self::assertSame([], $this->getTempFolderContents());
    }

    public function testShouldIgnoreStringsAddedOnceClosed(): void
    {
        $this->addStrings(['a', 'b', 'c', 'd']);
        $this->strategy->addStringForIndex('e', 5);

        $this->expectException(SharedStringNotFoundException::class);
        $this->strategy->getStringAtIndex(5);
    }

    /**
     * @param list<string> $strings
     */
    #[DataProvider('provideShouldThrowWhenStringIsMissingCases')]
    public function testShouldThrowWhenStringIsMissing(array $strings, int $missingIndex): void
    {
        $this->addStrings($strings);

        $this->expectException(SharedStringNotFoundException::class);
        $this->strategy->getStringAtIndex($missingIndex);
    }

    public static function provideShouldThrowWhenStringIsMissingCases(): iterable
    {
        return [
            'In memory' => [['a'], 1],
            'Beyond the memory limit, without exceeding strings' => [['a'], 3],
            'Beyond the exceeding strings' => [['a', 'b', 'c', 'd'], 10],
        ];
    }

    /**
     * @param list<string> $strings
     */
    private function addStrings(array $strings): void
    {
        foreach ($strings as $index => $string) {
            $this->strategy->addStringForIndex($string, $index);
        }
        $this->strategy->closeCache();
    }

    /**
     * @return list<string>
     */
    private function getTempFolderContents(): array
    {
        $contents = scandir($this->tempFolder);
        self::assertNotFalse($contents);

        return array_values(array_diff($contents, ['.', '..']));
    }
}
