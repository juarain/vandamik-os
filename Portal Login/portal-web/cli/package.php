<?php

/**
 * Builds an upload-ready zip of the Portal web app for cPanel:  php portal-web/cli/package.php
 *   → portal-web/dist/van-damik-portal-web.zip  (contents go straight into the Portal document root)
 * Leaves out tests and any local file. api-root.php is written on the server, see docs/DEPLOY-CPANEL-PORTAL.md.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$public = "$root/public";
@mkdir("$root/dist", 0777, true);
$zipFile = "$root/dist/van-damik-portal-web.zip";
$zip = new ZipArchive();
$zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$count = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public, FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!$file->isFile()) {
        continue;
    }
    $rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($public))), '/');
    if ($rel === 'api-root.php' || str_ends_with($rel, '.env')) {
        continue;
    }
    $zip->addFile($file->getPathname(), $rel);
    $count++;
}
$zip->close();
printf("%s: %d file, %.1f KB\n", $zipFile, $count, filesize($zipFile) / 1024);
