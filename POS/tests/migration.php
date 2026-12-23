<?php

/**
 * Upgrade test: a database created with the PREVIOUS release (install.sql files inside the
 * dist/*.zip packages that were deployed before) must be upgraded by Schema::migrate() of the
 * new code without losing data, and a second run must change nothing.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/migration.php [old-inventory.zip old-pos.zip]
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$invZip = $argv[1] ?? "$root/Inventory-Purchase/dist/van-damik-inventory.zip";
$posZip = $argv[2] ?? "$root/POS/dist/van-damik-pos.zip";
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$user = getenv('DB_ROOT_USER') ?: 'root';
$pass = getenv('DB_ROOT_PASSWORD') ?: '';
$dbName = 'vdos_mig_' . bin2hex(random_bytes(3));

$read = static function (string $zipFile, string $inner): string {
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) {
        throw new RuntimeException("Tidak bisa membuka $zipFile");
    }
    $sql = $zip->getFromName($inner);
    $zip->close();
    if ($sql === false) {
        throw new RuntimeException("$inner tidak ada di $zipFile");
    }

    return $sql;
};
$oldInv = $read($invZip, 'van-damik-inventory/database/install.sql');
$oldPos = $read($posZip, 'van-damik-pos/database/install.sql');

$pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$dbName`");
register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS `$dbName`"));

$pass_ = 0;
$fail = 0;
$ok = static function (bool $c, string $label) use (&$pass_, &$fail): void {
    $c ? $pass_++ : $fail++;
    echo ($c ? 'PASS  ' : 'FAIL  ') . $label . "\n";
};

importSql($pdo, (string) file_get_contents("$root/Portal Login/cpanel-api/database/install.sql"));
importSql($pdo, $oldInv);
importSql($pdo, $oldPos);
$ok(str_contains($oldPos, 'order_type') && !str_contains($oldPos, 'pos_cash_categories') && !str_contains($oldInv, "'reset'"), 'Skema lama (versi 2026-11-06 yang sedang berjalan) terpasang');

// Some data in the old schema: stock, a sale, a shift with old-style cash entries (note required, no category).
$pdo->exec("INSERT INTO inventory_items (name, base_unit_id) VALUES ('Roti tawar', (SELECT id FROM inventory_units WHERE code = 'pcs'))");
$pdo->exec("INSERT INTO inventory_stock_balances (item_id, on_hand) VALUES (1, 1.5)");
$pdo->exec("INSERT INTO inventory_adjustments (adjustment_no, item_id, reason_code, reason, qty_before, qty_change, qty_after, idempotency_key, created_by, created_by_name)
            VALUES ('PS-1', 1, 'count', 'Stok opname', 0, 1.5, 1.5, 'k-0000000000000009', 1, 'Owner')");
$pdo->exec("INSERT INTO pos_shifts (shift_no, cashier_id, cashier_name, open_cashier_id, status, opened_at, opening_cash) VALUES ('SHF-1', 1, 'Kasir', 1, 'open', UTC_TIMESTAMP(), 100000)");
$pdo->exec("INSERT INTO pos_shift_cash_entries (shift_id, entry_type, amount, note, created_by, created_by_name) VALUES (1, 'expense', 5000, 'Es batu', 1, 'Kasir'), (1, 'cash_in', 20000, 'Tambah modal', 1, 'Kasir')");
$pdo->exec("INSERT INTO pos_transactions (txn_no, idempotency_key, payload_hash, channel, order_type, status, shift_id, cashier_id, cashier_name, subtotal, total, payment_method, paid_at)
            VALUES ('TRX-1', 'k-0000000000000001', REPEAT('a', 64), 'pos', 'dine_in', 'paid', 1, 1, 'Kasir', 10000, 10000, 'cash', UTC_TIMESTAMP())");
$countAll = static function (PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $out[$t] = (int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    }

    return $out;
};
$before = $countAll($pdo);

putenv("DB_HOST=$host");
putenv("DB_PORT=$port");
putenv("DB_DATABASE=$dbName");
putenv("DB_USERNAME=$user");
putenv("DB_PASSWORD=$pass");
putenv('INV_ENV_FILE=' . __DIR__ . '/none.env');
putenv('POS_ENV_FILE=' . __DIR__ . '/none.env');
require "$root/Inventory-Purchase/src/bootstrap.php";
require "$root/POS/src/bootstrap.php";
$cfg = ['host' => $host, 'port' => $port, 'database' => $dbName, 'username' => $user, 'password' => $pass, 'ssl' => false, 'ssl_ca' => null];
$invDb = new VanDamik\Inventory\Core\Db($cfg);
$posDb = new VanDamik\Pos\Core\Db($cfg);

$a = VanDamik\Inventory\Core\Schema::migrate($invDb);
$b = VanDamik\Pos\Core\Schema::migrate($posDb);
$ok($a === ['inv_2026_11_08_001'] && $b === ['pos_2026_11_08_001'], 'Hanya migrasi baru yang diterapkan: ' . json_encode([$a, $b]));
$after = $countAll($pdo);
$changed = [];
foreach ($before as $t => $n) {
    if ($after[$t] !== $n && !in_array($t, ['pos_migrations', 'inventory_migrations'], true)) {
        $changed[] = "$t $n→{$after[$t]}";
    }
}
$ok($changed === [] && ($after['pos_cash_categories'] ?? null) === 5, 'Tidak ada data yang hilang/berubah; tabel kategori kas baru berisi 5 contoh' . ($changed ? ' — ' . implode(', ', $changed) : ''));
$ok((string) $pdo->query("SELECT GROUP_CONCAT(CONCAT(entry_type, ':', amount, ':', note, ':', COALESCE(category_id, 'null')) ORDER BY id) FROM pos_shift_cash_entries")->fetchColumn() === 'expense:5000.00:Es batu:null,cash_in:20000.00:Tambah modal:null', 'Kas masuk/keluar lama tetap utuh (tanpa kategori)');
$ok((string) $pdo->query("SELECT CONCAT(txn_no, '|', order_type, '|', total, '|', COALESCE(entered_at, 'NULL')) FROM pos_transactions")->fetchColumn() === 'TRX-1|dine_in|10000.00|NULL', 'Transaksi lama tetap utuh (kolom tanggal input kosong)');
$ok((string) $pdo->query('SELECT on_hand FROM inventory_stock_balances WHERE item_id = 1')->fetchColumn() === '1.5000' && (string) $pdo->query('SELECT reason_code FROM inventory_adjustments')->fetchColumn() === 'count', 'Stok & catatan stok opname lama tetap utuh');
$pdo->exec("INSERT INTO pos_shift_cash_entries (shift_id, entry_type, category_id, category_name, amount, note, created_by, created_by_name) VALUES (1, 'expense', 3, 'Biaya kurir', 1000, NULL, 1, 'Kasir')");
$ok(true, 'Setelah upgrade: catatan kas baru dengan kategori dan tanpa catatan dapat disimpan');
$fkBlocked = false;
try {
    $pdo->exec('DELETE FROM pos_cash_categories WHERE id = 3');
} catch (PDOException) {
    $fkBlocked = true;
}
$ok($fkBlocked, 'Database menolak menghapus kategori yang sudah dipakai (foreign key)');
$ok(VanDamik\Inventory\Core\Schema::migrate($invDb) === [] && VanDamik\Pos\Core\Schema::migrate($posDb) === [], 'Migrasi kedua tidak mengubah apa pun');
// The structure after an upgrade equals a fresh install of the new install.sql (columns, indexes, foreign keys).
$shape = static function (PDO $pdo, string $db): array {
    $like = "(TABLE_NAME LIKE 'inventory\\_%' OR TABLE_NAME LIKE 'pos\\_%')";
    $cols = $pdo->query("SELECT CONCAT_WS(':', TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' AND $like")->fetchAll(PDO::FETCH_COLUMN);
    $idx = $pdo->query("SELECT CONCAT_WS(':', 'index', TABLE_NAME, INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$db' AND $like GROUP BY TABLE_NAME, INDEX_NAME")->fetchAll(PDO::FETCH_COLUMN);
    $fks = $pdo->query("SELECT CONCAT_WS(':', 'fk', TABLE_NAME, CONSTRAINT_NAME) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = '$db' AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND $like")->fetchAll(PDO::FETCH_COLUMN);
    $all = array_merge($cols, $idx, $fks);
    sort($all);

    return $all;
};
$fresh = $dbName . '_new';
$pdo->exec("CREATE DATABASE `$fresh` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS `$fresh`"));
$pdo->exec("USE `$fresh`");
importSql($pdo, (string) file_get_contents("$root/Portal Login/cpanel-api/database/install.sql"));
importSql($pdo, (string) file_get_contents("$root/Inventory-Purchase/database/install.sql"));
importSql($pdo, (string) file_get_contents("$root/POS/database/install.sql"));
$diff = array_merge(array_diff($shape($pdo, $dbName), $shape($pdo, $fresh)), array_diff($shape($pdo, $fresh), $shape($pdo, $dbName)));
$ok($diff === [], 'Struktur setelah upgrade = struktur instalasi baru (kolom, indeks, foreign key)' . ($diff ? ' — beda: ' . implode(', ', $diff) : ''));
$ok((int) $pdo->query("SELECT COUNT(*) FROM inventory_migrations WHERE version = 'inv_2026_11_08_001'")->fetchColumn() === 1
    && (int) $pdo->query("SELECT COUNT(*) FROM pos_migrations WHERE version = 'pos_2026_11_08_001'")->fetchColumn() === 1
    && (int) $pdo->query('SELECT COUNT(*) FROM pos_cash_categories')->fetchColumn() === 5, 'Instalasi baru sudah tercatat versi terbaru (tidak dimigrasi ulang) dan berisi kategori contoh');

echo "\n$pass_ PASS, $fail FAIL\n";
exit($fail > 0 ? 1 : 0);

function importSql(PDO $pdo, string $sql): void
{
    $buf = '';
    $inQuote = false;
    foreach (preg_split('/(\r?\n)/', $sql) as $line) {
        if (!$inQuote && preg_match('/^\s*--/', $line)) {
            continue;
        }
        $buf .= $line . "\n";
        $inQuote = (substr_count(str_replace("\\'", '', $buf), "'") % 2) === 1;
        if (!$inQuote && preg_match('/;\s*$/', $line)) {
            if (trim($buf) !== '') {
                $pdo->exec($buf);
            }
            $buf = '';
        }
    }
}
