<?php

/**
 * Daily work (cPanel → Cron Jobs, once a day):  php ~/van-damik-kontrak/cli/cron.php
 * Expires old links, erases personal data that may no longer be kept, and makes a backup.
 * Prints nothing personal; the hosting may mail or log this output.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/backup.php';

use VanDamik\Kontrak\Core\Env;
use VanDamik\Kontrak\Domain\Files;
use VanDamik\Kontrak\Domain\Maintenance;
use VanDamik\Kontrak\Domain\Settings;

$storage = Env::get('STORAGE_PATH') ?: CT_ROOT . '/storage';
$code = 0;
try {
    $db = kontrak_db();
    $files = new Files($db, $storage . '/uploads/kontrak');
    $done = Maintenance::daily($db, $files, (int) (new Settings($db, $files, null, null))->values()['purge_days']);
    echo gmdate('Y-m-d H:i') . ' UTC: ' . $done['expired'] . ' link kedaluwarsa, ' . $done['purged'] . " data pribadi dihapus\n";
    $b = kontrak_backup($db, $storage);
    echo 'Backup: ' . $b['rows'] . ' baris, ' . $b['documents'] . ' dokumen' . ($b['missing'] ? ', ' . $b['missing'] . ' TIDAK ditemukan' : '') . "\n";
    $code = $b['missing'] ? 1 : 0;
} catch (\Throwable $e) {
    fwrite(STDERR, 'Gagal: ' . $e::class . ' ' . $e->getMessage() . "\n");
    $code = 1;
}
foreach (glob($storage . '/logs/app-*.log') ?: [] as $f) {
    if (filemtime($f) < time() - 60 * 86400) {
        unlink($f);
    }
}
exit($code);
