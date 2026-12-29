<?php

declare(strict_types=1);

namespace OpenSpout\Reader\XLSX\Manager;

use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\Exception\SharedStringNotFoundException;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactory;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\FileBasedStrategy;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\InMemoryStrategy;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\MemoryLimit;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionHelper;
use ZipArchive;

/**
 * @internal
 */
final class SharedStringsManagerTest extends TestCase
{
    private ?SharedStringsManager $sharedStringsManager;

    protected function setUp(): void
    {
        $this->sharedStringsManager = null;
    }

    protected function tearDown(): void
    {
        if (null !== $this->sharedStringsManager) {
            $this->sharedStringsManager->cleanup();
        }
    }

    public function testGetStringAtIndexShouldThrowExceptionIfStringNotFound(): void
    {
        $this->expectException(SharedStringNotFoundException::class);

        $sharedStringsManager = $this->createSharedStringsManager();
        $sharedStringsManager->extractSharedStrings();
        $sharedStringsManager->getStringAtIndex(PHP_INT_MAX);
    }

    public function testGetStringAtIndexShouldReturnTheCorrectStringIfFound(): void
    {
        $sharedStringsManager = $this->createSharedStringsManager();
        $sharedStringsManager->extractSharedStrings();

        $sharedString = $sharedStringsManager->getStringAtIndex(0);
        self::assertSame('s1--A1', $sharedString);

        $sharedString = $sharedStringsManager->getStringAtIndex(24);
        self::assertSame('s1--E5', $sharedString);

        $usedCachingStrategy = ReflectionHelper::getValueOnObject($sharedStringsManager, 'cachingStrategy');
        self::assertInstanceOf(InMemoryStrategy::class, $usedCachingStrategy);
    }

    public function testGetStringAtIndexShouldReturnStringsBeyondTheUnderstatedUniqueCount(): void
    {
        $sharedStringsManager = $this->createSharedStringsManager('one_sheet_with_shared_strings_understated_unique_count.xlsx');
        $sharedStringsManager->extractSharedStrings();

        $sharedString = $sharedStringsManager->getStringAtIndex(24);
        self::assertSame('s1--E5', $sharedString);

        $usedCachingStrategy = ReflectionHelper::getValueOnObject($sharedStringsManager, 'cachingStrategy');
        self::assertInstanceOf(InMemoryStrategy::class, $usedCachingStrategy);
    }

    public function testExtractSharedStringsShouldLimitTheStringsInMemoryDespiteTheUnderstatedUniqueCount(): void
    {
        // the file declares 1 string, but contains 25: only 2 of them fit in the memory limit
        $memoryLimit = (CachingStrategyFactory::AMOUNT_MEMORY_NEEDED_PER_STRING_IN_KB * 3).'KB';
        $sharedStringsManager = $this->createSharedStringsManager('one_sheet_with_shared_strings_understated_unique_count.xlsx', $memoryLimit);
        $sharedStringsManager->extractSharedStrings();

        $usedCachingStrategy = ReflectionHelper::getValueOnObject($sharedStringsManager, 'cachingStrategy');
        self::assertInstanceOf(InMemoryStrategy::class, $usedCachingStrategy);
        self::assertSame(['s1--A1', 's1--B1'], ReflectionHelper::getValueOnObject($usedCachingStrategy, 'inMemoryCache'));

        self::assertSame('s1--B1', $sharedStringsManager->getStringAtIndex(1));
        self::assertSame('s1--C1', $sharedStringsManager->getStringAtIndex(2));
        self::assertSame('s1--E5', $sharedStringsManager->getStringAtIndex(24));
    }

    public function testGetStringAtIndexShouldThrowExceptionForMissingIndexBelowTheOverstatedUniqueCount(): void
    {
        $sharedStringsManager = $this->createSharedStringsManager('one_sheet_with_shared_strings_overstated_unique_count.xlsx');
        $sharedStringsManager->extractSharedStrings();

        $usedCachingStrategy = ReflectionHelper::getValueOnObject($sharedStringsManager, 'cachingStrategy');
        self::assertInstanceOf(InMemoryStrategy::class, $usedCachingStrategy);

        self::assertSame('s1--E5', $sharedStringsManager->getStringAtIndex(24));

        $this->expectException(SharedStringNotFoundException::class);
        $sharedStringsManager->getStringAtIndex(27);
    }

    public function testGetStringAtIndexShouldWorkWithMultilineStrings(): void
    {
        $sharedStringsManager = $this->createSharedStringsManager('one_sheet_with_shared_multiline_strings.xlsx');

        $sharedStringsManager->extractSharedStrings();

        $sharedString = $sharedStringsManager->getStringAtIndex(0);
        self::assertSame("s1\nA1", $sharedString);

        $sharedString = $sharedStringsManager->getStringAtIndex(24);
        self::assertSame("s1\nE5", $sharedString);
    }

    public function testGetStringAtIndexShouldWorkWithStringsContainingTextAndHyperlinkInSameCell(): void
    {
        $sharedStringsManager = $this->createSharedStringsManager('one_sheet_with_shared_strings_containing_text_and_hyperlink_in_same_cell.xlsx');

        $sharedStringsManager->extractSharedStrings();

        $sharedString = $sharedStringsManager->getStringAtIndex(0);
        self::assertSame('go to https://github.com please', $sharedString);
    }

    public function testGetStringAtIndexShouldNotDoubleDecodeHTMLEntities(): void
    {
        $sharedStringsManager = $this->createSharedStringsManager('one_sheet_with_pre_encoded_html_entities.xlsx');

        $sharedStringsManager->extractSharedStrings();

        $sharedString = $sharedStringsManager->getStringAtIndex(0);
        self::assertSame('quote: &#34; - ampersand: &amp;', $sharedString);
    }

    public function testGetStringAtIndexWithFileBasedStrategy(): void
    {
        // force the file-based strategy by setting no memory limit
        $originalMemoryLimit = \ini_get('memory_limit');
        ini_set('memory_limit', '-1');

        $sharedStringsManager = $this->createSharedStringsManager('sheet_with_lots_of_shared_strings.xlsx');

        $sharedStringsManager->extractSharedStrings();

        $sharedString = $sharedStringsManager->getStringAtIndex(0);
        self::assertSame('str', $sharedString);

        $sharedString = $sharedStringsManager->getStringAtIndex(CachingStrategyFactory::MAX_NUM_STRINGS_PER_TEMP_FILE + 1);
        self::assertSame('str', $sharedString);

        $usedCachingStrategy = ReflectionHelper::getValueOnObject($sharedStringsManager, 'cachingStrategy');
        self::assertInstanceOf(FileBasedStrategy::class, $usedCachingStrategy);

        ini_set('memory_limit', $originalMemoryLimit);
    }

    #[DataProvider('provideExtractSharedStringsShouldReadTheTextOfTheItemCases')]
    public function testExtractSharedStringsShouldReadTheTextOfTheItem(string $item, string $expectedString): void
    {
        $sharedStringsManager = $this->createSharedStringsManagerForXML($item.'<si><t>next</t></si>');
        $sharedStringsManager->extractSharedStrings();

        self::assertSame($expectedString, $sharedStringsManager->getStringAtIndex(0));
        self::assertSame('next', $sharedStringsManager->getStringAtIndex(1));
    }

    public static function provideExtractSharedStringsShouldReadTheTextOfTheItemCases(): iterable
    {
        return [
            'Empty item' => ['<si/>', ''],
            'Item without text' => ['<si></si>', ''],
            'Empty text' => ['<si><t/></si>', ''],
            'Empty text, then a text run' => ['<si><t/><r><t>a</t></r></si>', 'a'],
            'Text runs' => ['<si><r><rPr><b/></rPr><t>a</t></r><r><t>b</t></r></si>', 'ab'],
            'Whitespace' => ["<si>\n <r>\n <t> a </t>\n </r>\n <r><t>b</t></r></si>", 'ab'],
            'Preserved whitespace' => ['<si><r><t xml:space="preserve"> a </t></r><r><t xml:space="preserve"> </t></r><r><t> b </t></r></si>', ' a  b'],
            'Entities' => ['<si><t>a&amp;&#66;</t></si>', 'a&B'],
            'CDATA and comment' => ['<si><t>a<![CDATA[<b>]]><!-- c -->d</t></si>', 'a<b>d'],
            'Trimmed as a whole' => ['<si><t> a <!-- c --> b </t></si>', 'a  b'],
            'Whitespace between nodes' => ['<si><t>a<!-- c --> <!-- c -->b</t></si>', 'a b'],
            'Pronunciation' => ['<si><t>a</t><rPh sb="0" eb="1"><t>b</t></rPh><r><t>c</t></r></si>', 'ac'],
            'Prefixed' => ['<x:si xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><x:r><x:t>a</x:t></x:r></x:si>', 'a'],
        ];
    }

    public function testExtractSharedStringsShouldAcceptStringsOfTheMaxLength(): void
    {
        $run = '<r><t>'.str_repeat('a', SharedStringsManager::MAX_BYTES_PER_SHARED_STRING / 2).'</t></r>';
        $sharedStringsManager = $this->createSharedStringsManagerForXML('<si>'.$run.$run.'</si>');
        $sharedStringsManager->extractSharedStrings();

        self::assertSame(SharedStringsManager::MAX_BYTES_PER_SHARED_STRING, \strlen($sharedStringsManager->getStringAtIndex(0)));
    }

    #[DataProvider('provideExtractSharedStringsShouldRefuseTooLongStringsCases')]
    public function testExtractSharedStringsShouldRefuseTooLongStrings(string $item): void
    {
        // the first string is cached in a temp file, which must be removed
        // the long strings can't be in the data provider, as they would stay in memory while running the other tests
        $item = str_replace('{half}', str_repeat('a', SharedStringsManager::MAX_BYTES_PER_SHARED_STRING / 2), $item);
        $sharedStringsManager = $this->createSharedStringsManagerForXML('<si><t>a</t></si>'.$item, null);
        $options = ReflectionHelper::getValueOnObject($sharedStringsManager, 'options');
        self::assertInstanceOf(Options::class, $options);
        $tempFolder = $options->tempFolder;

        try {
            $sharedStringsManager->extractSharedStrings();
            self::fail('An exception should have been thrown');
        } catch (IOException $exception) {
            self::assertStringContainsString('The text of a cell is too long', $exception->getMessage());
        }

        // it is already cleaned up
        $this->sharedStringsManager = null;
        self::assertSame([], glob($tempFolder.'/sharedstrings*'));
    }

    public static function provideExtractSharedStringsShouldRefuseTooLongStringsCases(): iterable
    {
        return [
            'One text' => ['<si><t>{half}{half}a</t></si>'],
            'Several text runs' => ['<si><r><t>{half}</t></r><r><t>{half}</t></r><r><t>a</t></r></si>'],
            'One text made of several nodes' => ['<si><t>{half}<!-- -->{half}<!-- -->a</t></si>'],
        ];
    }

    #[DataProvider('provideExtractSharedStringsShouldRefuseTruncatedItemsCases')]
    public function testExtractSharedStringsShouldRefuseTruncatedItems(string $item): void
    {
        $sharedStringsManager = $this->createSharedStringsManagerForXML($item, 1, '');

        $this->expectException(IOException::class);
        $this->expectExceptionMessage('The sharedStrings.xml file is invalid and cannot be read.');
        $sharedStringsManager->extractSharedStrings();
    }

    public static function provideExtractSharedStringsShouldRefuseTruncatedItemsCases(): iterable
    {
        return [
            'In the item' => ['<si><r>'],
            'In the text' => ['<si><t>a'],
        ];
    }

    #[DataProvider('provideExtractSharedStringsShouldLimitTheMemoryTakenByLongStringsCases')]
    public function testExtractSharedStringsShouldLimitTheMemoryTakenByLongStrings(?int $uniqueCount): void
    {
        // 8 MB of strings, while only 2 MB can be kept in memory
        $longString = str_repeat('a', 32 * 1024);
        $sharedStringsManager = $this->createSharedStringsManagerForXML(str_repeat('<si><t>'.$longString.'</t></si>', 256), $uniqueCount, '</sst>', '16M');

        memory_reset_peak_usage();
        $memoryUsage = memory_get_usage();
        $sharedStringsManager->extractSharedStrings();
        self::assertSame($longString, $sharedStringsManager->getStringAtIndex(0));
        self::assertSame($longString, $sharedStringsManager->getStringAtIndex(255));

        self::assertLessThan(6 * 1024 * 1024, memory_get_peak_usage() - $memoryUsage);
    }

    public static function provideExtractSharedStringsShouldLimitTheMemoryTakenByLongStringsCases(): iterable
    {
        return [
            'Understated unique count' => [1],
            'Truthful unique count' => [256],
            'Overstated unique count' => [999999],
            'Unknown unique count' => [null],
        ];
    }

    private function createSharedStringsManagerForXML(string $items, ?int $uniqueCount = 1, string $end = '</sst>', string $memoryLimit = '1'): SharedStringsManager
    {
        $resourcePath = (new TestUsingResource())->getGeneratedResourcePath('shared_strings_manager.xlsx');
        $uniqueCountAttribute = null === $uniqueCount ? '' : " uniqueCount=\"{$uniqueCount}\"";

        $zip = new ZipArchive();
        $zip->open($resourcePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'.$uniqueCountAttribute.'>'.$items.$end);
        $zip->close();

        return $this->createSharedStringsManagerForPath($resourcePath, $memoryLimit);
    }

    private function createSharedStringsManager(string $resourceName = 'one_sheet_with_shared_strings.xlsx', string $memoryLimit = '1'): SharedStringsManager
    {
        return $this->createSharedStringsManagerForPath(TestUsingResource::getResourcePath($resourceName), $memoryLimit);
    }

    private function createSharedStringsManagerForPath(string $resourcePath, string $memoryLimit): SharedStringsManager
    {
        $cachingStrategyFactory = new CachingStrategyFactory(new MemoryLimit($memoryLimit));
        $workbookRelationshipsManager = new WorkbookRelationshipsManager($resourcePath);

        $options = new Options(tempFolder: (new TestUsingResource())->getTempFolderPath());

        $this->sharedStringsManager = new SharedStringsManager(
            $resourcePath,
            $options,
            $workbookRelationshipsManager,
            $cachingStrategyFactory
        );

        return $this->sharedStringsManager;
    }
}
