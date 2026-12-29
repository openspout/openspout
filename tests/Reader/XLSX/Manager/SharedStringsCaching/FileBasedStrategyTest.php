<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager\SharedStringsCaching;

use OpenSpout\Reader\Exception\SharedStringNotFoundException;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\TestCase;
use ReflectionHelper;

/**
 * @internal
 */
final class FileBasedStrategyTest extends TestCase
{
    private string $tempFolder;

    private FileBasedStrategy $strategy;

    protected function setUp(): void
    {
        $this->tempFolder = (new TestUsingResource())->getTempFolderPath();
        $this->strategy = new FileBasedStrategy($this->tempFolder, 999, 1000);
    }

    public function testUninitializedFileRaisesException(): void
    {
        $this->expectException(SharedStringNotFoundException::class);
        $this->strategy->getStringAtIndex(1);
    }

    public function testUnknownSharedStringRaisesException(): void
    {
        $sharedString = uniqid();
        $this->strategy->addStringForIndex($sharedString, 0);
        $this->strategy->closeCache();
        self::assertSame($sharedString, $this->strategy->getStringAtIndex(0));

        $this->expectException(SharedStringNotFoundException::class);
        $this->strategy->getStringAtIndex(1);
    }

    public function testPagedStrings(): void
    {
        $this->strategy->addStringForIndex('a', 0);
        $this->strategy->addStringForIndex('b', 999);
        $this->strategy->addStringForIndex('c', 999 * 2);
        $this->strategy->closeCache();
        self::assertSame('a', $this->strategy->getStringAtIndex(0));
        self::assertSame('b', $this->strategy->getStringAtIndex(999));
        self::assertSame('c', $this->strategy->getStringAtIndex(999 * 2));
    }

    public function testIndexBeforeTheFirstOneRaisesException(): void
    {
        $this->strategy->addStringForIndex('a', 5);
        $this->strategy->closeCache();
        self::assertSame('a', $this->strategy->getStringAtIndex(5));

        $this->expectException(SharedStringNotFoundException::class);
        $this->strategy->getStringAtIndex(4);
    }

    public function testMissingTempFileRaisesException(): void
    {
        $this->strategy->addStringForIndex('a', 0);
        $this->strategy->clearCache();

        $this->expectException(SharedStringNotFoundException::class);
        $this->expectExceptionMessage('could not be read');
        $this->strategy->getStringAtIndex(0);
    }

    public function testTempFilesAreLimitedInSize(): void
    {
        // with its end of line, each string takes half of the maximum size of a temp file
        $strings = [];
        foreach (range('a', 'g') as $letter) {
            $strings[] = str_repeat($letter, 500 - \strlen(PHP_EOL));
        }
        foreach ($strings as $index => $string) {
            $this->strategy->addStringForIndex($string, $index);
        }
        $this->strategy->closeCache();

        $tempFiles = glob($this->tempFolder.'/sharedstrings*/*');
        self::assertNotFalse($tempFiles);
        self::assertSame([1000, 1000, 1000, 500], array_map(filesize(...), $tempFiles));

        // in any order, only the strings of one temp file are loaded in memory
        foreach ([0, 6, 1, 5, 2, 4, 3] as $index) {
            self::assertSame($strings[$index], $this->strategy->getStringAtIndex($index));
            self::assertLessThanOrEqual(2, \count((array) ReflectionHelper::getValueOnObject($this->strategy, 'inMemoryTempFileContents')));
        }
    }

    public function testStringsArePreserved(): void
    {
        $strings = ['', "\n", "a\nb", "trailing\n\n", ' ', ''];
        foreach ($strings as $index => $string) {
            $this->strategy->addStringForIndex($string, $index);
        }
        $this->strategy->closeCache();

        foreach ($strings as $index => $string) {
            self::assertSame($string, $this->strategy->getStringAtIndex($index));
        }
    }

    public function testClearCacheClosesTempFileWhenCacheWasNotClosed(): void
    {
        $tempFolder = (new TestUsingResource())->getTempFolderPath();
        $strategy = new FileBasedStrategy($tempFolder, 999, 1000);
        $strategy->addStringForIndex('a', 0);

        self::assertSame(1, self::countOpenStreamsInFolder($tempFolder));

        // Windows cannot delete open files, so the temp file must be closed first
        $strategy->clearCache();

        self::assertSame(0, self::countOpenStreamsInFolder($tempFolder));
        self::assertSame([], array_values(array_diff((array) scandir($tempFolder), ['.', '..'])));
    }

    private static function countOpenStreamsInFolder(string $folder): int
    {
        return \count(array_filter(
            get_resources('stream'),
            static fn ($stream): bool => str_starts_with(stream_get_meta_data($stream)['uri'] ?? '', $folder)
        ));
    }
}
