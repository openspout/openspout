<?php

declare(strict_types=1);

namespace OpenSpout\Reader\Wrapper;

use OpenSpout\Reader\Exception\XMLProcessingException;
use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionHelper;

/**
 * @internal
 */
final class XMLReaderTest extends TestCase
{
    public function testOpenShouldFailIfFileInsideZipDoesNotExist(): void
    {
        $resourcePath = TestUsingResource::getResourcePath('one_sheet_with_inline_strings.xlsx');

        $xmlReader = new XMLReader();

        // using "@" to prevent errors/warning to be displayed
        $wasOpenSuccessful = @$xmlReader->openFileInZip($resourcePath, 'path/to/fake/file.xml');

        self::assertFalse($wasOpenSuccessful);
    }

    #[DataProvider('provideOpenFileInSharedZipArchiveCases')]
    public function testOpenFileInSharedZipArchive(string $fileInsideZipPath, bool $expectedResult): void
    {
        $resourcePath = TestUsingResource::getResourcePath('one_sheet_with_inline_strings.xlsx');
        $sharedZipArchive = new SharedZipArchive($resourcePath);
        $xmlReader = new XMLReader($sharedZipArchive);

        // The path is not used as long as the ZIP file is shared
        self::assertSame($expectedResult, $xmlReader->openFileInZip('missing.xlsx', $fileInsideZipPath));

        $sharedZipArchive->release();
        self::assertSame($expectedResult, $xmlReader->openFileInZip($resourcePath, $fileInsideZipPath));
    }

    public static function provideOpenFileInSharedZipArchiveCases(): iterable
    {
        return [
            'Relative path' => ['xl/worksheets/sheet1.xml', true],
            'Absolute path' => ['/xl/worksheets/sheet1.xml', true],
            'Missing file' => ['xl/worksheets/missing.xml', false],
            'No path' => ['', false],
        ];
    }

    public function testStreamOfSharedZipArchiveCanBeOpenedOnlyOnce(): void
    {
        $archive = (new SharedZipArchive(TestUsingResource::getResourcePath('one_sheet_with_inline_strings.xlsx')))->getArchive();
        self::assertNotNull($archive);
        $uri = ZipEntryStream::prepare($archive, 'xl/worksheets/sheet1.xml');
        self::assertNotNull($uri);

        $stream = fopen($uri, 'r');
        self::assertIsResource($stream);
        self::assertStringContainsString('<worksheet', (string) fread($stream, 1024));
        fclose($stream);

        self::assertFalse(@fopen($uri, 'r'));
    }

    public function testReadShouldThrowExceptionOnError(): void
    {
        $this->expectException(XMLProcessingException::class);

        $resourcePath = TestUsingResource::getResourcePath('one_sheet_with_invalid_xml_characters.xlsx');

        $xmlReader = new XMLReader();
        if (false === $xmlReader->openFileInZip($resourcePath, 'xl/worksheets/sheet1.xml')) {
            self::fail();
        }

        // using "@" to prevent errors/warning to be displayed
        while (@$xmlReader->read());
        // do nothing
    }

    public function testNextShouldThrowExceptionOnError(): void
    {
        $this->expectException(XMLProcessingException::class);

        // The sharedStrings.xml file in "attack_billion_laughs.xlsx" contains
        // a doctype element that causes read errors
        $resourcePath = TestUsingResource::getResourcePath('attack_billion_laughs.xlsx');

        $xmlReader = new XMLReader();
        if (false !== $xmlReader->openFileInZip($resourcePath, 'xl/sharedStrings.xml')) {
            @$xmlReader->next('sst');
        }
    }

    #[DataProvider('provideFileExistsWithinZipCases')]
    public function testFileExistsWithinZip(string $innerFilePath, bool $expectedResult): void
    {
        $resourcePath = TestUsingResource::getResourcePath('one_sheet_with_inline_strings.xlsx');
        $zipStreamURI = 'zip://'.$resourcePath.'#'.$innerFilePath;

        $xmlReader = new XMLReader();
        $isZipStream = ReflectionHelper::callMethodOnObject($xmlReader, 'fileExistsWithinZip', $zipStreamURI);

        self::assertSame($expectedResult, $isZipStream);
    }

    public static function provideFileExistsWithinZipCases(): iterable
    {
        return [
            ['[Content_Types].xml', true],
            ['xl/sharedStrings.xml', true],
            ['xl/worksheets/sheet1.xml', true],
            ['/invalid/file.xml', false],
            ['another/invalid/file.xml', false],
        ];
    }

    #[DataProvider('provideGetRealPathURIForFileInZipCases')]
    public function testGetRealPathURIForFileInZip(string $tempFolder, string $zipFilePath, string $fileInsideZipPath, string $expectedRealPathURI): void
    {
        touch($tempFolder.'/test.xlsx');

        $xmlReader = new XMLReader();
        $realPathURI = ReflectionHelper::callMethodOnObject($xmlReader, 'getRealPathURIForFileInZip', $zipFilePath, $fileInsideZipPath);

        // Normalizing path separators for Windows support
        $normalizedRealPathURI = str_replace('\\', '/', $realPathURI);
        $normalizedExpectedRealPathURI = str_replace('\\', '/', $expectedRealPathURI);

        self::assertSame($normalizedExpectedRealPathURI, $normalizedRealPathURI);

        unlink($tempFolder.'/test.xlsx');
    }

    public static function provideGetRealPathURIForFileInZipCases(): iterable
    {
        $tempFolder = (new TestUsingResource())->getTempFolderPath();
        $tempFolderName = basename($tempFolder);
        $expectedRealPathURI = 'zip://'.$tempFolder.'/test.xlsx#test.xml';

        return [
            [$tempFolder, "{$tempFolder}/test.xlsx", 'test.xml', $expectedRealPathURI],
            [$tempFolder, "{$tempFolder}/../{$tempFolderName}/test.xlsx", 'test.xml', $expectedRealPathURI],
        ];
    }

    #[DataProvider('provideIsPositionedOnStartingAndEndingNodeCases')]
    public function testIsPositionedOnStartingAndEndingNode(string $testXML): void
    {
        $xmlReader = new XMLReader();
        $xmlReader->XML($testXML);

        // the first read moves the pointer to "<test>"
        $xmlReader->read();
        self::assertTrue($xmlReader->isPositionedOnStartingNode('test'));
        self::assertFalse($xmlReader->isPositionedOnEndingNode('test'));

        // the seconds read moves the pointer to "</test>"
        $xmlReader->read();
        self::assertFalse($xmlReader->isPositionedOnStartingNode('test'));
        self::assertTrue($xmlReader->isPositionedOnEndingNode('test'));

        $xmlReader->close();
    }

    public static function provideIsPositionedOnStartingAndEndingNodeCases(): iterable
    {
        return [
            ['<test></test>'], // not prefixed
            ['<x:test xmlns:x="foo"></x:test>'], // prefixed
        ];
    }

    public function testReadNextDescendantElementShouldStopAtTheEndOfTheAncestor(): void
    {
        $xmlReader = (new TestUsingResource())->createXMLReaderPositionedOn('b', '<a><b>text<c><d/></c><!-- --><e>text</e></b><f/></a>');
        $depth = $xmlReader->depth;

        $names = [];
        while ($xmlReader->readNextDescendantElement($depth)) {
            $names[] = $xmlReader->name;
        }

        self::assertSame(['c', 'd', 'e'], $names);
        self::assertTrue($xmlReader->isPositionedOnEndingNode('b'));
    }

    public function testReadNextDescendantElementShouldThrowAtTheEndOfTheDocument(): void
    {
        $xmlReader = (new TestUsingResource())->createXMLReaderPositionedOn('b', '<a><b/></a>');

        // the depth of the ancestor is wrong on purpose, for the end of the document to be reached without any XML error
        $this->expectException(XMLProcessingException::class);
        while ($xmlReader->readNextDescendantElement(-1)) {
            continue;
        }
    }

    #[DataProvider('provideReadTextCases')]
    public function testReadText(string $element, string $expectedText): void
    {
        $xmlReader = (new TestUsingResource())->createXMLReaderPositionedOn('t', "<a>{$element}<z/></a>");

        self::assertSame($expectedText, $xmlReader->readText(\strlen($expectedText)));
        self::assertTrue($xmlReader->read());
        self::assertSame('z', $xmlReader->name);
    }

    public static function provideReadTextCases(): iterable
    {
        return [
            'Self-closing' => ['<t/>', ''],
            'Empty' => ['<t></t>', ''],
            'Text' => ['<t> a </t>', ' a '],
            'Blank text' => ["<t> \n</t>", " \n"],
            'Entities' => ['<t>&lt;&#65;</t>', '<A'],
            'Several nodes' => ['<t>a<!-- b --> <![CDATA[<c>]]><?d e?>f</t>', 'a <c>f'],
            'Descendants' => ['<t>a<b>c<t>d</t></b>e</t>', 'acde'],
        ];
    }

    public function testReadTextShouldThrowWhenTheTextIsTooLong(): void
    {
        $xmlReader = (new TestUsingResource())->createXMLReaderPositionedOn('t', '<a><t>ab<!-- -->c</t></a>');

        $this->expectException(XMLProcessingException::class);
        $this->expectExceptionMessage('The text of a cell is too long');
        $xmlReader->readText(2);
    }
}
