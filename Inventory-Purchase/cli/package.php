<?php

/**
 * Builds an upload-ready zip for cPanel:  php cli/package.php
 *   → dist/van-damik-inventory.zip  (folder "van-damik-inventory/" inside)
 * Leaves out tests, local data, logs, caches, uploads and any .env file.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$name = 'van-damik-inventory';
$include = ['src', 'public', 'database', 'cli', 'docs', 'storage', '.htaccess', '.env.example', 'README.md'];
$skip = '#(^|/)(\.env$|tests/|dist/|storage/(cache|logs|ratelimit|uploads)/(?!\.gitkeep$)|public/uploads/products/(?!\.gitkeep$))#';

@mkdir("$root/dist", 0777, true);
$zipFile = "$root/dist/$name.zip";
$zip = new ZipArchive();
$zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$count = 0;
foreach ($include as $entry) {
    $path = "$root/$entry";
    $files = is_dir($path)
        ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS))
        : [new SplFileInfo($path)];
    foreach ($files as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
        if (preg_match($skip, $rel) === 1) {
            continue;
        }
        $zip->addFile($file->getPathname(), "$name/$rel");
        $count++;
    }
}
$zip->close();
printf("%s: %d file, %.1f KB\n", $zipFile, $count, filesize($zipFile) / 1024);
