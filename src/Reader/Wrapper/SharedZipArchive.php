<?php

declare(strict_types=1);

namespace OpenSpout\Reader\Wrapper;

use ZipArchive;

/**
 * Keeps a ZIP file open while many of the files inside it are read one after the other.
 * Opening it again for each of them would take a quadratic time, as the list of all its files is parsed every time.
 *
 * @internal
 */
final class SharedZipArchive
{
    private ?ZipArchive $archive = null;

    public function __construct(string $zipFilePath)
    {
        $archive = new ZipArchive();
        if (true === $archive->open($zipFilePath)) {
            $this->archive = $archive;
        }
    }

    /**
     * @return null|ZipArchive NULL if the ZIP file could not be opened, or is not shared anymore
     */
    public function getArchive(): ?ZipArchive
    {
        return $this->archive;
    }

    /**
     * Stops sharing the ZIP file, which gets closed as soon as the files being read, if any, are closed too.
     */
    public function release(): void
    {
        $this->archive = null;
    }
}
