<?php

/**
 * Encrypted copy of all contract data (tables ct_*) and documents.
 *
 *   php cli/backup.php                        make a backup now (cli/cron.php does this every day)
 *   php cli/backup.php baca <file> <folder>   open a backup: writes kontrak.sql into <folder>
 *
 * Result, in storage/backups (never inside public_html):
 *   kontrak-YYYYMMDD-HHMMSS.sql.gz.enc   database, encrypted with APP_KEY; the last 14 are kept
 *   dokumen/*.bin                        photos, signatures and PDFs, stored encrypted already
 * To restore: import kontrak.sql into an empty database and put dokumen/*.bin into storage/uploads/kontrak.
 */

declare(strict_types=1);

use VanDamik\Kontrak\Core\Crypto;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Env;

const KEEP_BACKUPS = 14;

if (!defined('CT_ROOT')) {
    require dirname(__DIR__) . '/src/bootstrap.php';
}

function kontrak_db(): Db
{
    return new Db([
        'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost', 'port' => Env::int('DB_PORT', 3306), 'database' => Env::get('DB_DATABASE', '') ?? '',
        'username' => Env::get('DB_USERNAME', '') ?? '', 'password' => Env::get('DB_PASSWORD', '') ?? '', 'ssl' => Env::bool('DB_SSL'), 'ssl_ca' => Env::get('DB_SSL_CA'),
    ]);
}

/** @return array{file: string, rows: int, documents: int, missing: int} */
function kontrak_backup(Db $db, string $storage): array
{
    $dir = $storage . '/backups';
    foreach ([$dir, $dir . '/dokumen'] as $d) {
        if (!is_dir($d) && !mkdir($d, 0700, true)) {
            throw new RuntimeException('Folder backup tidak bisa dibuat.');
        }
    }
    $rows = 0;
    $gz = deflate_init(ZLIB_ENCODING_GZIP);
    $out = deflate_add($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET time_zone = '+00:00';\n");
    $db->transaction(static function () use ($db, $gz, &$out, &$rows): void { // one consistent moment
        foreach ($db->all("SHOW TABLES LIKE 'ct\\_%'") as $t) {
            $table = (string) array_values($t)[0];
            if ($table === 'ct_sessions') {
                continue;
            }
            $create = array_values($db->one("SHOW CREATE TABLE `$table`"))[1];
            $out .= deflate_add($gz, "\n$create;\n");
            foreach (array_chunk($db->all("SELECT * FROM `$table`"), 100) as $chunk) {
                $lines = array_map(static fn (array $r): string => '(' . implode(',', array_map(static fn (mixed $v): string => match (true) {
                    $v === null => 'NULL', is_int($v) => (string) $v, $v === '' => "''", default => "CONVERT(X'" . bin2hex((string) $v) . "' USING utf8mb4)",
                }, $r)) . ')', $chunk);
                $out .= deflate_add($gz, "INSERT INTO `$table` (`" . implode('`,`', array_keys($chunk[0])) . "`) VALUES\n" . implode(",\n", $lines) . ";\n");
                $rows += count($chunk);
            }
        }
    });
    $out .= deflate_add($gz, "SET FOREIGN_KEY_CHECKS = 1;\n", ZLIB_FINISH);
    $file = $dir . '/kontrak-' . gmdate('Ymd-His') . '.sql.gz.enc';
    file_put_contents($file . '.tmp', Crypto::encrypt($out));
    chmod($file . '.tmp', 0600);
    if (gzdecode(Crypto::decrypt((string) file_get_contents($file . '.tmp'))) === false || !rename($file . '.tmp', $file)) {
        throw new RuntimeException('Backup tidak bisa dibaca kembali.');
    }

    // Documents never change after they are written, so only new ones are copied. Erased ones leave the backup too.
    $wanted = array_flip(array_column($db->all('SELECT file_name FROM ct_files WHERE deleted_at IS NULL'), 'file_name'));
    $missing = 0;
    foreach (array_keys($wanted) as $name) {
        $from = $storage . '/uploads/kontrak/' . $name;
        $to = $dir . '/dokumen/' . $name;
        if (!is_file($to) && (!is_file($from) || !copy($from, $to) || !chmod($to, 0600))) {
            $missing++;
        }
    }
    foreach (glob($dir . '/dokumen/*.bin') ?: [] as $f) {
        if (!isset($wanted[basename($f)])) {
            unlink($f);
        }
    }
    foreach (array_slice(array_reverse(glob($dir . '/kontrak-*.sql.gz.enc') ?: []), KEEP_BACKUPS) as $f) {
        unlink($f);
    }
    file_put_contents($storage . '/cache/last-backup', gmdate('Y-m-d H:i:s'));

    return ['file' => basename($file), 'rows' => $rows, 'documents' => count($wanted) - $missing, 'missing' => $missing];
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
    if (($argv[1] ?? '') === 'baca') {
        [, , $file, $to] = $argv + [2 => '', 3 => ''];
        $sql = is_file($file) && is_dir($to) ? gzdecode(Crypto::decrypt((string) file_get_contents($file))) : false;
        if ($sql === false) {
            fwrite(STDERR, "File backup atau folder tujuan tidak ditemukan, atau APP_KEY berbeda.\n");
            exit(1);
        }
        file_put_contents(rtrim($to, '/\\') . '/kontrak.sql', $sql);
        echo "Selesai: kontrak.sql (berisi data pribadi, hapus setelah dipakai).\n";
        exit;
    }
    $r = kontrak_backup(kontrak_db(), Env::get('STORAGE_PATH') ?: CT_ROOT . '/storage');
    printf("Backup %s: %d baris, %d dokumen%s\n", $r['file'], $r['rows'], $r['documents'], $r['missing'] ? ", {$r['missing']} dokumen TIDAK ditemukan" : '');
    exit($r['missing'] ? 1 : 0);
}
