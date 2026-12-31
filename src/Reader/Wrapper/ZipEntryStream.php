<?php

declare(strict_types=1);

namespace OpenSpout\Reader\Wrapper;

use ZipArchive;

/**
 * Stream wrapper to read a file located inside a ZIP file which is already open: "zip://" opens the ZIP file every time.
 *
 * @internal
 */
final class ZipEntryStream
{
    private const string PROTOCOL = 'openspout-zip-entry';

    /** @var null|resource Set by PHP */
    public $context;

    /** @var null|array{ZipArchive, resource} What the next stream has to read, as only a URI can be given to it */
    private static ?array $next = null;

    /** @var array{ZipArchive, resource} The archive is kept as well, because its streams can't be read once it is closed */
    private array $source;

    /**
     * @return null|string URI to open right after this call, or NULL if the file does not exist
     */
    public static function prepare(ZipArchive $archive, string $fileInsideZipPath): ?string
    {
        $index = $archive->locateName($fileInsideZipPath);
        $stream = false === $index ? false : $archive->getStreamIndex($index);
        if (false === $stream) {
            return null;
        }

        if (!\in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        self::$next = [$archive, $stream];

        return self::PROTOCOL.'://file.xml';
    }

    public function stream_open(): bool
    {
        if (null === self::$next) {
            return false;
        }

        $this->source = self::$next;
        self::$next = null;

        return true;
    }

    /**
     * @param int<1, max> $count
     */
    public function stream_read(int $count): false|string
    {
        return fread($this->source[1], $count);
    }

    public function stream_eof(): bool
    {
        return feof($this->source[1]);
    }

    public function stream_close(): void
    {
        fclose($this->source[1]);
    }

    /**
     * Called by libxml to know whether the file exists.
     *
     * @return array{}
     */
    public function url_stat(): array
    {
        return [];
    }
}
