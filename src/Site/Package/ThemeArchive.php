<?php

declare(strict_types=1);

namespace Edict\Site\Package;

/**
 * Reads an uploaded ZIP into memory, never onto the disk, so a name in it can't become
 * a path. Every limit holds for what is really unpacked, not for what the ZIP claims.
 */
final class ThemeArchive
{
    public const MAX_BYTES = 2_000_000;
    private const MAX_ENTRIES = 40;
    private const MAX_UNPACKED = 4_000_000;

    /** Whether this server can read a ZIP at all. */
    public static function supported(): bool
    {
        return class_exists(\ZipArchive::class);
    }

    /**
     * @return array<array-key, string> content by name, folders left out
     *
     * @throws ThemeRefused
     */
    public static function read(string $file): array
    {
        if (!self::supported()) {
            throw new ThemeRefused(['This server can’t read ZIP files: PHP’s zip extension is missing.']);
        }
        if ((int) @filesize($file) > self::MAX_BYTES) {
            throw new ThemeRefused(['The package is larger than 2 MB.']);
        }
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw new ThemeRefused(['This is not a ZIP file, or it is damaged.']);
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new ThemeRefused(['The package has more than ' . self::MAX_ENTRIES . ' files.']);
            }
            $files = [];
            $left = self::MAX_UNPACKED;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = $zip->getNameIndex($i);
                if ($name === false) {
                    throw new ThemeRefused(['The ZIP file is damaged.']);
                }
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (array_key_exists($name, $files)) {
                    throw new ThemeRefused(['The package holds two files of the same name.']);
                }
                $stream = $zip->getStreamIndex($i);
                $content = $stream === false ? false : stream_get_contents($stream, $left + 1);
                if ($content === false) {
                    throw new ThemeRefused(['The ZIP file is damaged or has a password.']);
                }
                $left -= strlen($content);
                if ($left < 0) {
                    throw new ThemeRefused(['The package is larger than 4 MB once unpacked.']);
                }
                $files[$name] = $content;
            }

            return $files;
        } finally {
            $zip->close();
        }
    }
}
