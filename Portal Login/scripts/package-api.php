<?php

declare(strict_types=1);

/**
 * Builds dist/vandamik-api.zip: the API folder, ready to upload to cPanel
 * (File Manager → Upload → Extract inside /home/<user>). The archive has one
 * top-level folder, "vandamik-api", so extracting it gives the final layout.
 *
 * Left out on purpose: tests, any .env file (secrets), and runtime data in storage/.
 * Usage: php scripts/package-api.php
 */

$root = dirname(__DIR__);
$source = $root . '/cpanel-api';
$target = $root . '/dist/vandamik-api.zip';

if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "PHP ekstensi 'zip' tidak aktif.\n");
    exit(1);
}
if (!is_dir($source)) {
    fwrite(STDERR, "Folder cpanel-api tidak ditemukan.\n");
    exit(1);
}
if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true)) {
    fwrite(STDERR, "Tidak bisa membuat folder dist.\n");
    exit(1);
}
if (is_file($target)) {
    unlink($target);
}

$skip = static function (string $relative): bool {
    $name = basename($relative);

    return str_starts_with($relative, 'tests/')
        || ($name === '.env' || (str_starts_with($name, '.env.') && $name !== '.env.example'))
        || (str_starts_with($relative, 'storage/') && !in_array($name, ['.htaccess', '.gitkeep'], true))
        || str_ends_with($name, '.log')
        || in_array($name, ['.DS_Store', 'Thumbs.db'], true);
};

$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "Tidak bisa membuat file zip.\n");
    exit(1);
}

$count = 0;
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if (!$file->isFile()) {
        continue;
    }
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($source) + 1));
    if ($skip($relative)) {
        continue;
    }
    $zip->addFile($file->getPathname(), 'vandamik-api/' . $relative);
    $count++;
}
$zip->close();

printf("Selesai: %d file → %s (%s KB)\nSHA-256: %s\n", $count, str_replace($root . '/', '', str_replace('\\', '/', $target)), number_format(filesize($target) / 1024, 1), hash_file('sha256', $target));
