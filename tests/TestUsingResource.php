<?php

declare(strict_types=1);

namespace OpenSpout;

use OpenSpout\Reader\Wrapper\XMLReader;
use PHPUnit\Framework\Assert;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * @internal
 */
final readonly class TestUsingResource
{
    private const string RESOURCES_PATH = 'tests/resources';

    /** @var string Path to the test generated resources folder */
    private string $generatedResourcesPath;

    /** @var string Path to the test resources folder, that does not have writing permissions */
    private string $generatedUnwritableResourcesPath;

    /** @var string Path to the test temp folder */
    private string $tempFolderPath;

    public function __construct()
    {
        $realpath = realpath(self::RESOURCES_PATH);
        \assert(false !== $realpath);
        $generatedPath = $realpath.\DIRECTORY_SEPARATOR.'generated_'.getenv('TEST_TOKEN');
        $this->generatedResourcesPath = $generatedPath;
        $this->generatedUnwritableResourcesPath = $generatedPath.\DIRECTORY_SEPARATOR.'unwritable';
        $this->tempFolderPath = $generatedPath.\DIRECTORY_SEPARATOR.'temp';
    }

    /**
     * @return string Path of the resource who matches the given name or null if resource not found
     */
    public static function getResourcePath(string $resourceName): string
    {
        $resourceType = pathinfo($resourceName, PATHINFO_EXTENSION);

        return realpath(self::RESOURCES_PATH).\DIRECTORY_SEPARATOR.strtolower($resourceType).\DIRECTORY_SEPARATOR.$resourceName;
    }

    /**
     * @return string Path of the generated resource for the given name
     */
    public function getGeneratedResourcePath(string $resourceName): string
    {
        $resourceType = pathinfo($resourceName, PATHINFO_EXTENSION);
        $generatedResourcePathForType = $this->generatedResourcesPath.\DIRECTORY_SEPARATOR.strtolower($resourceType);
        if (!file_exists($generatedResourcePathForType)) {
            mkdir($generatedResourcePathForType, 0o700, true);
        }

        return $generatedResourcePathForType.\DIRECTORY_SEPARATOR.$resourceName;
    }

    /**
     * @return string Path of the generated unwritable (because parent folder is read only) resource for the given name
     */
    public function getGeneratedUnwritableResourcePath(string $resourceName): string
    {
        // On Windows, chmod() or the mkdir's mode is ignored
        if ($this->isWindows()) {
            Assert::markTestSkipped('Skipping because Windows cannot create read-only folders through PHP');
        }

        if (!file_exists($this->generatedUnwritableResourcesPath)) {
            if (!file_exists($this->generatedResourcesPath)) {
                mkdir($this->generatedResourcesPath, 0o700, true);
            }

            mkdir($this->generatedUnwritableResourcesPath, 0o500, true);
        }

        return realpath($this->generatedUnwritableResourcesPath).\DIRECTORY_SEPARATOR.$resourceName;
    }

    /**
     * @return non-empty-string Path of the temp folder
     */
    public function getTempFolderPath(): string
    {
        if (file_exists($this->tempFolderPath)) {
            $this->deleteFolderRecursively($this->tempFolderPath);
        }

        mkdir($this->tempFolderPath, 0o700, true);

        return $this->tempFolderPath;
    }

    /**
     * Creates a ZIP file, such as a spreadsheet.
     *
     * @param array<string, list<string>> $files Contents of the files, by path: their parts are written one by one,
     *                                           as they can be too long to be joined in memory
     *
     * @return string Path of the ZIP file
     */
    public function createZipFile(string $resourceName, array $files): string
    {
        $resourcePath = $this->getGeneratedResourcePath($resourceName);
        $temporaryPaths = [];

        $zip = new ZipArchive();
        $zip->open($resourcePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $path => $parts) {
            $temporaryPath = $resourcePath.'.'.\count($temporaryPaths);
            $temporaryPaths[] = $temporaryPath;
            $file = fopen($temporaryPath, 'w');
            \assert(false !== $file);
            foreach ($parts as $part) {
                fwrite($file, $part);
            }
            fclose($file);
            $zip->addFile($temporaryPath, $path);
        }
        $zip->close();
        array_map(unlink(...), $temporaryPaths);

        return $resourcePath;
    }

    public function createXMLReaderPositionedOn(string $nodeName, string $xml): XMLReader
    {
        $xmlReader = new XMLReader();
        Assert::assertTrue($xmlReader->openFileInZip($this->createZipFile('xml_reader.zip', ['file.xml' => [$xml]]), 'file.xml'));
        Assert::assertTrue($xmlReader->readUntilNodeFound($nodeName));

        return $xmlReader;
    }

    /**
     * Returns how much the memory of the whole process grows at most while running the given function.
     * Unlike what memory_get_peak_usage() returns, it includes the memory taken by libxml.
     */
    public static function getProcessMemoryGrowth(callable $function): int
    {
        if (!is_writable('/proc/self/clear_refs')) {
            Assert::markTestSkipped('The memory of the process is only known on Linux');
        }

        // The peak is the one of the whole life of the process, unless it is reset
        file_put_contents('/proc/self/clear_refs', '5');
        $peakBefore = self::getProcessPeakMemory();
        $function();

        return self::getProcessPeakMemory() - $peakBefore;
    }

    private static function getProcessPeakMemory(): int
    {
        Assert::assertSame(1, preg_match('/^VmHWM:\s+(\d+) kB$/m', (string) file_get_contents('/proc/self/status'), $matches));

        return (int) $matches[1] * 1024;
    }

    /**
     * @return bool Whether the OS on which PHP is installed is Windows
     */
    private function isWindows(): bool
    {
        return 'WIN' === strtoupper(substr(PHP_OS, 0, 3));
    }

    private function deleteFolderRecursively(string $folderPath): void
    {
        $itemIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folderPath, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($itemIterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($folderPath);
    }
}
