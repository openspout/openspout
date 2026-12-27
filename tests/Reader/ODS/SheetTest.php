<?php

declare(strict_types=1);

namespace OpenSpout\Reader\ODS;

use OpenSpout\TestUsingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * @internal
 */
final class SheetTest extends TestCase
{
    public function testReaderShouldReturnCorrectSheetInfos(): void
    {
        // NOTE: This spreadsheet has its second tab defined as active
        $sheets = $this->openFileAndReturnSheets('two_sheets_with_custom_names.ods');

        self::assertSame('Sheet First', $sheets[0]->getName());
        self::assertSame(0, $sheets[0]->getIndex());
        self::assertFalse($sheets[0]->isActive());

        self::assertSame('Sheet Last', $sheets[1]->getName());
        self::assertSame(1, $sheets[1]->getIndex());
        self::assertTrue($sheets[1]->isActive());
    }

    public function testReaderShouldDefineFirstSheetAsActiveByDefault(): void
    {
        // NOTE: This spreadsheet has no information about the active sheet
        $sheets = $this->openFileAndReturnSheets('two_sheets_with_no_settings_xml_file.ods');

        self::assertTrue($sheets[0]->isActive());
        self::assertFalse($sheets[1]->isActive());
    }

    public function testReaderShouldReturnCorrectSheetVisibility(): void
    {
        $sheets = $this->openFileAndReturnSheets('two_sheets_one_hidden_one_not.ods');

        self::assertFalse($sheets[0]->isVisible());
        self::assertTrue($sheets[1]->isVisible());
    }

    #[DataProvider('provideReaderShouldSupportSheetsWithoutStylesCases')]
    public function testReaderShouldSupportSheetsWithoutStyles(string $automaticStyles, string $styleAttribute): void
    {
        $filePath = (new TestUsingResource())->getGeneratedResourcePath('sheet_without_styles.ods');
        $zip = new ZipArchive();
        $zip->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('content.xml', <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <office:document-content
                xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"
                xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"
                xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"
            >{$automaticStyles}<office:body><office:spreadsheet><table:table table:name="Data"{$styleAttribute}>
                <table:table-row><table:table-cell office:value-type="string"><text:p>foo</text:p></table:table-cell></table:table-row>
            </table:table></office:spreadsheet></office:body></office:document-content>
            XML);
        $zip->close();

        $reader = new Reader();
        $reader->open($filePath);

        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            self::assertTrue($sheet->isVisible());
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }

        $reader->close();

        self::assertSame(['Data' => [['foo']]], $sheets);
    }

    public static function provideReaderShouldSupportSheetsWithoutStylesCases(): iterable
    {
        return [
            'no style name' => ['<office:automatic-styles/>', ''],
            'no automatic styles' => ['', ' table:style-name="ta1"'],
            'neither' => ['', ''],
        ];
    }

    /**
     * @return Sheet[]
     */
    private function openFileAndReturnSheets(string $fileName): array
    {
        $resourcePath = TestUsingResource::getResourcePath($fileName);
        $reader = new Reader();
        $reader->open($resourcePath);

        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[] = $sheet;
        }

        $reader->close();

        return $sheets;
    }
}
