<?php

declare(strict_types=1);

// Zips a folder for the tests, as somebody packing a theme would.
// Usage: php tests/fixtures/zip.php <folder> <zip>

[, $folder, $file] = $argv;
$zip = new ZipArchive();
if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    exit(1);
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $entry) {
    if ($entry instanceof SplFileInfo) {
        $zip->addFile($entry->getPathname(), str_replace('\\', '/', substr($entry->getPathname(), strlen($folder) + 1)));
    }
}
$zip->close();
