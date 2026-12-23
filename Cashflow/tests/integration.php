<?php

/**
 * End-to-end integration tests for Van Damik Cashflow on ONE real MariaDB/MySQL database together
 * with the REAL Portal schema, Inventory & Purchase and POS apps (sales, QRIS, void, shift cash,
 * deposits and purchases are created through their own APIs), and the real authentication path
 * (Portal session token → Portal API /v1/access/check over HTTP, answered by tests/fake-portal.php).
 * Creates and drops its own temporary database.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
 *
 * Expects the sibling folders "../POS", "../Inventory-Purchase" and "../Portal Login".
 */

declare(strict_types=1);

const PORTAL_PORT = 8196;
$root = dirname(__DIR__, 2);
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$rootUser = getenv('DB_ROOT_USER') ?: 'root';
$rootPass = getenv('DB_ROOT_PASSWORD') ?: '';
$dbName = 'vdos_cf_' . bin2hex(random_bytes(3));
$storage = sys_get_temp_dir() . '/vdos-cf-test-' . bin2hex(random_bytes(3));
foreach (['cache', 'logs', 'ratelimit', 'uploads/qris'] as $d) {
    mkdir("$storage/$d", 0777, true);
}

$pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $rootUser, $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$dbName`");
$pdo->exec("SET time_zone = '+00:00'");

$T = new Tester();
register_shutdown_function(static function () use ($pdo, $dbName, $storage): void {
    $pdo->exec("DROP DATABASE IF EXISTS `$dbName`");
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($storage);
});

foreach ([
    'Portal' => "$root/Portal Login/cpanel-api/database/install.sql",
    'Inventory' => "$root/Inventory-Purchase/database/install.sql",
    'POS' => "$root/POS/database/install.sql",
    'Stock Input' => "$root/Stock-Input/database/install.sql",
] as $file) {
    importSql($pdo, (string) file_get_contents($file));
}

$portal = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . PORTAL_PORT, __DIR__ . '/fake-portal.php'], [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes);
register_shutdown_function(static function () use ($portal): void {
    proc_terminate($portal);
});
usleep(400_000);

putenv("DB_HOST=$host");
putenv("DB_PORT=$port");
putenv("DB_DATABASE=$dbName");
putenv("DB_USERNAME=$rootUser");
putenv("DB_PASSWORD=$rootPass");
putenv('PORTAL_API_URL=http://127.0.0.1:' . PORTAL_PORT);
putenv('PORTAL_ACCESS_CACHE_SECONDS=0');
putenv('RATE_LIMIT_ENABLED=false');
putenv('APP_TIMEZONE=Asia/Makassar');
putenv("STORAGE_PATH=$storage");
putenv('INV_ENV_FILE=' . __DIR__ . '/none.env');
putenv('POS_ENV_FILE=' . __DIR__ . '/none.env');
putenv('CF_ENV_FILE=' . __DIR__ . '/none.env');
require "$root/Inventory-Purchase/src/bootstrap.php";
require "$root/POS/src/bootstrap.php";
require "$root/POS/tests/gateway-uji.php";
require dirname(__DIR__) . '/src/bootstrap.php';

$inv = new VanDamik\Inventory\App();
$pos = new VanDamik\Pos\App();
$cf = new VanDamik\Cashflow\App();
$tz = new DateTimeZone('Asia/Makassar');
$today = (new DateTimeImmutable('-2 hours', $tz))->format('Y-m-d'); // the business date changes at 02:00
$yesterday = (new DateTimeImmutable('-2 hours', $tz))->modify('-1 day')->format('Y-m-d');

/** @return array{0: int, 1: mixed, 2: array<string, mixed>} [status, data, error] */
function call(object $app, string $method, string $path, ?string $who, ?array $body = null, array $query = [], array $extraHeaders = []): array
{
    $ns = match (true) {
        $app instanceof VanDamik\Pos\App => 'VanDamik\\Pos\\Core\\',
        $app instanceof VanDamik\Inventory\App => 'VanDamik\\Inventory\\Core\\',
        default => 'VanDamik\\Cashflow\\Core\\',
    };
    $headers = ['content-type' => 'application/json', 'user-agent' => 'integration-test'] + $extraHeaders;
    if ($who !== null) {
        $headers['authorization'] = 'Bearer ' . token($who);
    }
    $class = $ns . 'Request';
    $query = array_map('strval', $query); // as from a real URL
    $req = new $class($method, $path, $query, $headers, $body === null ? '' : (string) json_encode($body), ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'cashflow.vandamik.test']);
    $res = $app->handle($req);

    return [$res->status, $res->body['data'] ?? null, $res->body['error'] ?? []];
}

function token(string $who): string
{
    return 'vds_' . str_pad($who . '_', 43, 'z');
}

function idem(): string
{
    return bin2hex(random_bytes(12));
}

$q = static fn (string $sql) => $pdo->query($sql)->fetchColumn();
$cfCall = static fn (string $method, string $path, ?string $who = 'owner', ?array $body = null, array $query = []): array => call($cf, $method, $path, $who, $body, $query);
$bal = static function () use ($cfCall): int {
    [, $d] = $cfCall('GET', '/dashboard');
    return $d['summary']['balance'];
};
$dash = static function (?string $from = null, ?string $to = null) use ($cfCall, $today): array {
    [, $d] = $cfCall('GET', '/dashboard', 'owner', null, ['from' => $from ?? $today, 'to' => $to ?? $today]);
    return $d;
};

// ================================================================ install & access
[$s, $d] = call($cf, 'GET', '/health', null);
$T->ok($s === 200 && $d['schema'] === 'ok' && $d['pos_tables'] === 'ok' && $d['purchase_tables'] === 'ok', 'Skema Cashflow terpasang otomatis pada permintaan pertama; tabel POS & Purchase terbaca', json_encode($d));
$nSettings = (int) $q('SELECT COUNT(*) FROM cashflow_settings');
importSql($pdo, (string) file_get_contents(dirname(__DIR__) . '/database/install.sql'));
importSql($pdo, (string) file_get_contents(dirname(__DIR__) . '/database/install.sql'));
$T->ok((int) $q('SELECT COUNT(*) FROM cashflow_accounts') === 1 && (int) $q('SELECT COUNT(*) FROM cashflow_categories') === 11 && (int) $q('SELECT COUNT(*) FROM cashflow_settings') === $nSettings, 'install.sql aman diimpor ulang: 1 saldo, 11 kategori, pengaturan (tidak dobel)');
$cfTables = $pdo->query("SHOW TABLES LIKE 'cashflow\\_%'")->fetchAll(PDO::FETCH_COLUMN);
$T->ok(count(array_filter($cfTables, static fn (string $t): bool => preg_match('/user|role|session|stock|product|purchase|payment/', $t) === 1)) === 0, 'Cashflow tidak membuat tabel pengguna/stok/pembelian/pembayaran duplikat', implode(',', $cfTables));

[$s, , $e] = $cfCall('GET', '/me', null);
$T->ok($s === 401 && $e['code'] === 'unauthenticated', 'Tanpa sesi Portal → 401');
[$s, , $e] = $cfCall('GET', '/me', 'nocf');
$T->ok($s === 403 && $e['code'] === 'module_forbidden', 'Pengguna tanpa akses modul Cashflow di Portal → 403 module_forbidden');
[$s, $d] = $cfCall('GET', '/me', 'staff');
$T->ok($s === 200 && $d['user']['capabilities'] === [], 'Staff dengan akses modul tidak mendapat izin keuangan apa pun');
$denied = 0;
foreach ([['GET', '/dashboard'], ['GET', '/entries'], ['GET', '/categories'], ['GET', '/purchases'], ['GET', '/settings'], ['GET', '/audit-logs'],
          ['POST', '/entries'], ['POST', '/categories'], ['PUT', '/settings'], ['POST', '/settings/reset']] as [$m, $p]) {
    [$s] = $cfCall($m, $p, 'staff', $m === 'GET' ? null : []);
    $denied += $s === 403 ? 1 : 0;
}
$T->ok($denied === 10, 'Staff ditolak backend di 10 endpoint baca/tulis Cashflow (tidak mengandalkan menu)', (string) $denied);
[$s] = $cfCall('GET', '/dashboard', 'viewer');
[$s2] = $cfCall('POST', '/entries', 'viewer', ['type' => 'income']);
$T->ok($s === 200 && $s2 === 403, 'Izin per orang dari Portal (hanya lihat) dibatasi di server: boleh lihat, tidak boleh mencatat');
$cookieWrite = static function (?string $origin) use ($cf): int {
    $headers = ['content-type' => 'application/json', 'cookie' => 'vdos_session=' . token('owner')] + ($origin ? ['origin' => $origin] : []);
    $res = $cf->handle(new VanDamik\Cashflow\Core\Request('POST', '/entries', [], $headers, '{}', ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'cashflow.vandamik.test']));
    return $res->status;
};
$T->ok($cookieWrite(null) === 403 && $cookieWrite('https://lain.lnyk.my.id') === 403 && $cookieWrite('https://cashflow.vandamik.test') === 422, 'Perubahan dengan cookie hanya diterima dari halaman Cashflow sendiri (CSRF)');

// one balance
[$s] = $cfCall('GET', '/accounts', 'owner');
[$s2] = $cfCall('POST', '/transfers', 'owner', []);
$T->ok($s === 404 && $s2 === 404, 'Akun terpisah dan pindah saldo sudah tidak ada: hanya satu saldo kas');
[$s, $d] = $cfCall('PUT', '/settings', 'owner', ['start_date' => $yesterday, 'opening_balance' => 5000000]);
$T->ok($s === 200 && $d['balance'] === 5000000 && $d['start_date'] === $yesterday, 'Saldo awal Rp5.000.000 (saldo pembuka, bukan pemasukan)');
$T->ok($dash()['summary']['income'] === 0 && $dash()['summary']['balance'] === 5000000, 'Saldo awal tidak dihitung sebagai uang masuk; saldo kas saat ini Rp5.000.000');

// ================================================================ POS data (through the POS API)
[, $cat] = call($pos, 'POST', '/admin/categories', 'owner', ['name' => 'Paket']);
[$s, $p100] = call($pos, 'POST', '/admin/products', 'owner', ['name' => 'Paket Uji 100', 'category_id' => $cat['id'], 'price' => '100000']);
$T->ok($s === 201, 'Produk POS uji dibuat lewat API POS', json_encode($p100));
gatewayUji($pdo); // QRIS has no real provider yet; a pretend one keeps the waiting-payment path tested
$sale = static fn (string $who, string $method = 'cash', int $qty = 1): array => call($pos, 'POST', '/transactions', $who, ['idempotency_key' => idem(), 'channel' => 'pos', 'items' => [['product_id' => $p100['id'], 'variant_id' => null, 'qty' => $qty, 'addons' => []]], 'payment' => ['method' => $method, 'amount_tendered' => $method === 'cash' ? (string) (100000 * $qty) : null]]);
[, $shift] = call($pos, 'POST', '/shifts', 'staff', ['opening_cash' => '200000']);
$posChecksum = static fn (): string => md5(json_encode($pdo->query('CHECKSUM TABLE pos_transactions, pos_payments, pos_shifts, pos_shift_cash_entries, inventory_purchases, inventory_stock_movements')->fetchAll(PDO::FETCH_NUM)));

// ---- Skenario 1: penjualan tunai
[$s, $t1] = $sale('staff', 'cash');
$T->ok($s === 201 && $t1['status'] === 'paid', 'POS: penjualan tunai Rp100.000 lunas');
$d = $dash();
$T->ok($d['summary']['income'] === 100000 && $bal() === 5100000, 'S1 Cashflow mencatat uang masuk Rp100.000 otomatis; saldo bertambah Rp100.000', json_encode($d['summary']));
$dash();
$dash();
call($cf, 'POST', '/sync', 'owner');
$T->ok((int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source_type = 'pos_sale'") === 1 && $bal() === 5100000, 'S1 Refresh berkali-kali + sinkron manual → tetap satu catatan (tidak dobel)');
$row = $pdo->query("SELECT * FROM cashflow_entries WHERE source_type = 'pos_sale'")->fetch(PDO::FETCH_ASSOC);
$T->ok($row['source'] === 'pos' && $row['source_ref'] === $t1['number'] && $row['source_key'] === 'pos_payment:' . $q("SELECT id FROM pos_payments WHERE transaction_id = {$t1['id']}") && $row['category_name'] === 'Penjualan POS', 'S1 Sumber = POS, referensi = nomor transaksi POS, kategori Penjualan POS');
try {
    $pdo->exec("INSERT INTO cashflow_entries (outlet_id, business_date, entry_no, entry_at, flow, direction, account_id, amount, source, source_type, source_key) VALUES (1, CURDATE(), 'X-1', UTC_TIMESTAMP(), 'income', 'in', {$row['account_id']}, 1, 'pos', 'pos_sale', '{$row['source_key']}')");
    $T->ok(false, 'Unique constraint source_key menolak catatan ganda');
} catch (PDOException $e) {
    $T->ok(str_contains($e->getMessage(), 'Duplicate'), 'Unique constraint database menolak catatan ganda untuk pembayaran POS yang sama');
}
$r1 = (new VanDamik\Cashflow\Domain\Sync(new VanDamik\Cashflow\Core\Db(['host' => $host, 'port' => $port, 'database' => $dbName, 'username' => $rootUser, 'password' => $rootPass, 'ssl' => false, 'ssl_ca' => null])))->run();
$T->ok($r1['ran'] && $r1['pos_sales'] === 0, 'Sinkronisasi dari koneksi lain (permintaan bersamaan) tidak menambah apa pun');

// ---- Skenario 2: QRIS
$kasBefore = $bal();
[$s, $qr] = $sale('staff', 'qris');
$T->ok($s === 201 && $qr['status'] === 'pending_payment', 'POS: QRIS Rp100.000 menunggu pembayaran');
$T->ok($dash()['summary']['income'] === 100000 && $bal() === $kasBefore, 'S2 QRIS yang belum dikonfirmasi BELUM dianggap uang masuk');
call($pos, 'POST', '/transactions/' . $qr['id'] . '/confirm-payment', 'staff');
$T->ok($bal() === $kasBefore + 100000 && $dash()['summary']['income'] === 200000, 'S2 Setelah QRIS dikonfirmasi: masuk ke saldo yang sama, +Rp100.000');
[$s, $qrCancel] = $sale('staff', 'qris');
call($pos, 'POST', '/transactions/' . $qrCancel['id'] . '/cancel', 'staff', ['reason' => 'Batal']);
$T->ok($dash()['summary']['income'] === 200000 && (int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source_ref = '{$qrCancel['number']}'") === 0, 'Transaksi POS yang dibatalkan sebelum dibayar tidak tercatat');

// ---- Skenario 3: split payment (POS belum mendukung; baris pembayaran disimulasikan langsung di database)
[$s, $t3] = $sale('staff', 'cash');
$payId = (int) $q("SELECT id FROM pos_payments WHERE transaction_id = {$t3['id']}");
$pdo->exec("UPDATE pos_payments SET amount = 60000 WHERE id = $payId");
$pdo->exec("INSERT INTO pos_payments (transaction_id, method_code, amount, status, confirmed_at) VALUES ({$t3['id']}, 'qris', 40000, 'confirmed', UTC_TIMESTAMP())");
$kas = $bal();
$T->ok($kas === $kasBefore + 200000 && $dash()['summary']['income'] === 300000, 'S3 Split Rp60.000 tunai + Rp40.000 QRIS → saldo +100.000, total masuk hanya +100.000', json_encode([$kas]));

// ---- Skenario 8: void / refund POS
[$s, $t8] = $sale('staff', 'cash');
$dash();
$kas = $bal();
[$s, $v] = call($pos, 'POST', '/transactions/' . $t8['id'] . '/void', 'owner', ['reason' => 'Salah input pesanan']);
$T->ok($s === 200 && $v['status'] === 'voided', 'POS: transaksi lunas di-void (refund) lewat mekanisme POS');
$d = $dash();
$saleRow = $pdo->query("SELECT * FROM cashflow_entries WHERE source_type = 'pos_sale' AND source_ref = '{$t8['number']}'")->fetch(PDO::FETCH_ASSOC);
$voidRow = $pdo->query("SELECT * FROM cashflow_entries WHERE source_type = 'pos_void' AND source_ref = '{$t8['number']}'")->fetch(PDO::FETCH_ASSOC);
$T->ok($voidRow && (int) $voidRow['amount'] === 100000 && $voidRow['direction'] === 'out' && (int) $voidRow['reverses_entry_id'] === (int) $saleRow['id'], 'S8 Void menghasilkan koreksi Rp100.000 yang terhubung ke catatan penjualan asal');
$T->ok($saleRow['status'] === 'reversed' && (int) $saleRow['amount'] === 100000 && $bal() === $kas - 100000, 'S8 Catatan asal tetap ada (status dibatalkan), saldo dikoreksi −Rp100.000');
$T->ok($d['summary']['income'] === 300000 && $d['summary']['income_gross'] === 400000 && $d['summary']['income_corrections'] === 100000, 'S8 Uang masuk bersih dikoreksi sebesar nominal refund (400.000 − 100.000)', json_encode($d['summary']));
$dash();
$T->ok((int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source_type = 'pos_void'") === 1, 'S8 Koreksi void tidak tercatat dua kali');
[$s, , $e] = $cfCall('POST', '/entries/' . $saleRow['id'] . '/reverse', 'owner', ['reason' => 'x']);
$T->ok($s === 409 && $e['code'] === 'use_pos_void', 'Penjualan POS tidak bisa dibatalkan dari Cashflow (harus lewat Void POS)');

// ---- Kas shift & setoran (Skenario 7)
[, $cats] = call($pos, 'GET', '/cash-categories', 'staff');
$catId = array_column($cats, 'id', 'name');
call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'expense', 'amount' => '15000', 'category_id' => $catId['Biaya kurir'], 'note' => 'Antar pesanan']);
call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'cash_in', 'amount' => '50000', 'category_id' => $catId['Tambahan modal']]);
$kas = $bal();
$d0 = $dash();
$T->ok($d0['summary']['expense'] === 15000 && $d0['summary']['income'] === 350000, 'Kas keluar/masuk shift POS otomatis tercatat sebagai pengeluaran/pemasukan', json_encode($d0['summary']));
[, $cfCats] = $cfCall('GET', '/categories');
$T->ok(in_array('Biaya kurir', array_column(array_filter($cfCats, static fn ($c) => $c['kind'] === 'expense'), 'name'), true), 'Kategori kas POS dipetakan ke kategori Cashflow dengan nama yang sama');
$before = (int) $q('SELECT COUNT(*) FROM cashflow_entries');
call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'deposit', 'amount' => '300000', 'note' => 'Setor ke Owner']);
$d1 = $dash();
$T->ok($bal() === $kas, 'S7 Setoran tunai Rp300.000 dari laci ke bank: saldo kas usaha tidak berubah');
$T->ok($d1['summary']['net'] === $d0['summary']['net'] && $d1['summary']['income'] === $d0['summary']['income'] && $d1['summary']['expense'] === $d0['summary']['expense'], 'S7 Setoran tidak mengubah uang masuk, uang keluar, maupun net cashflow');
$dash();
$T->ok((int) $q('SELECT COUNT(*) FROM cashflow_entries') === $before, 'S7 Setoran tidak menambah baris apa pun di riwayat kas');
call($pos, 'POST', '/shifts/' . $shift['id'] . '/close', 'staff', ['counted_cash' => '100000']);
$d = $dash();
$diff = $d['shifts']['items'][0] ?? null;
$T->ok($diff !== null && $diff['difference'] !== 0 && $d['summary']['net'] === $d1['summary']['net'], 'Selisih kas penutupan shift tampil sebagai info rekonsiliasi, tidak dicatat otomatis', json_encode($diff));

// ================================================================ Purchase (through the Inventory API)
[, $u] = call($inv, 'GET', '/units', 'admin');
$unit = array_column($u, 'id', 'code');
[, $item] = call($inv, 'POST', '/items', 'admin', ['name' => 'Tepung', 'base_unit_id' => $unit['g']]);
[, $sup] = call($inv, 'POST', '/suppliers', 'admin', ['name' => 'Toko Makmur']);
$buy = static fn (string $price, string $action = 'receive'): array => call($inv, 'POST', '/purchases', 'admin', ['action' => $action, 'idempotency_key' => idem(), 'purchase_date' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Makassar')))->format('Y-m-d'), 'supplier_id' => $sup['id'], 'invoice_no' => 'N-' . random_int(100, 999), 'lines' => [['item_id' => $item['id'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1', 'unit_price' => $price]]]);

// ---- Skenario 4: belum dibayar
$kas = $bal();
$exp = $dash()['summary']['expense'];
[$s, $p4] = $buy('500000');
$T->ok($s === 201 && $p4['status'] === 'received', 'Purchase: pembelian Rp500.000 diterima (belum dibayar)', json_encode([$s, $p4['status'] ?? null]));
[, $list] = $cfCall('GET', '/purchases', 'owner', null, ['status' => 'unpaid']);
$row4 = array_values(array_filter($list['items'], static fn ($p) => $p['id'] === $p4['id']))[0] ?? null;
$T->ok($row4 && $row4['pay_status'] === 'unpaid' && $row4['remaining'] === 500000, 'S4 Pembelian tampil "Belum dibayar" dengan sisa Rp500.000');
$T->ok($bal() === $kas && $dash()['summary']['expense'] === $exp, 'S4 Pembelian yang belum dibayar tidak mengurangi saldo dan bukan uang keluar');

// ---- Skenario 5: dibayar sebagian
[, $p5] = $buy('1000000');
$kas = $bal();
$k1 = idem();
$payBody = static fn (int $amount, string $key, array $extra = []): array => ['amount' => $amount, 'date' => $today, 'idempotency_key' => $key] + $extra;
[$s, $d] = $cfCall('POST', "/purchases/{$p5['id']}/payments", 'admin', $payBody(400000, $k1));
$T->ok($s === 201 && $d['paid'] === 400000 && $d['remaining'] === 600000 && $d['pay_status'] === 'partial', 'S5 Bayar Rp400.000 → status "Dibayar sebagian", sisa Rp600.000', json_encode([$s, $d['paid'] ?? $d]));
$T->ok($bal() === $kas - 400000 && $dash()['summary']['expense'] === $exp + 400000, 'S5 Hanya Rp400.000 tercatat sebagai uang keluar');
[$s, $d] = $cfCall('POST', "/purchases/{$p5['id']}/payments", 'admin', $payBody(400000, $k1));
$T->ok($d['paid'] === 400000 && (int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'purchase' AND source_id = {$p5['id']}") === 1, 'S5 Tombol bayar terkirim dua kali → satu pembayaran');
[$s, , $e] = $cfCall('POST', "/purchases/{$p5['id']}/payments", 'admin', $payBody(700000, idem()));
$T->ok($s === 422 && isset($e['fields']['amount']), 'S5 Pembayaran melebihi sisa tagihan ditolak');
[$s, $d] = $cfCall('POST', "/purchases/{$p5['id']}/payments", 'admin', $payBody(600000, idem(), ['confirm_low_balance' => true]));
$T->ok($s === 201 && $d['pay_status'] === 'paid' && $d['remaining'] === 0 && count($d['entries']) === 2, 'S5 Bayar sisa Rp600.000 sebagai transaksi baru → Lunas');
$T->ok($dash()['summary']['expense'] === $exp + 1000000 && $bal() === $kas - 1000000, 'S5 Total uang keluar Rp1.000.000, tanpa duplikasi');
[$s, , $e] = $cfCall('POST', "/purchases/{$p5['id']}/payments", 'admin', $payBody(1000, idem()));
$T->ok($s === 409 && $e['code'] === 'already_paid', 'Pembelian lunas tidak dapat dibayar lagi');
call($inv, 'GET', '/purchases/' . $p5['id'], 'admin');
$T->ok($dash()['summary']['expense'] === $exp + 1000000, 'Membuka / memperbarui pembelian di Inventory tidak menggandakan uang keluar');

// ---- retur / pembatalan pembelian
[, $p6] = $buy('300000', 'submit');
[$s, $d] = $cfCall('POST', "/purchases/{$p6['id']}/payments", 'admin', $payBody(200000, idem(), ['confirm_low_balance' => true]));
$T->ok($s === 201 && $d['paid'] === 200000, 'Pembelian yang masih menunggu dicek boleh dibayar di muka (Rp200.000)');
call($inv, 'POST', '/purchases/' . $p6['id'] . '/reject', 'admin', ['note' => 'Barang tidak datang']);
[, $att] = $cfCall('GET', '/purchases', 'owner', null, ['status' => 'attention']);
$row6 = array_values(array_filter($att['items'], static fn ($p) => $p['id'] === $p6['id']))[0] ?? null;
$T->ok($row6 && $row6['pay_status'] === 'refund_due', 'Pembelian ditolak setelah dibayar → tampil "Perlu pengembalian dana"');
[$s, , $e] = $cfCall('POST', "/purchases/{$p6['id']}/payments", 'admin', $payBody(1000, idem()));
$T->ok($s === 409 && $e['code'] === 'not_payable', 'Pembelian yang ditolak tidak dapat dibayar');
$kas = $bal();
[$s, , $e] = $cfCall('POST', "/purchases/{$p6['id']}/refunds", 'admin', $payBody(250000, idem()));
$T->ok($s === 422, 'Pengembalian melebihi yang sudah dibayar ditolak');
[$s, $d] = $cfCall('POST', "/purchases/{$p6['id']}/refunds", 'admin', $payBody(200000, idem()));
$T->ok($s === 201 && $d['paid'] === 0 && $bal() === $kas + 200000, 'Pengembalian dana supplier Rp200.000 dicatat sebagai uang masuk, terhubung ke pembelian asal');
[, $p7] = $buy('80000', 'submit');
call($inv, 'POST', '/purchases/' . $p7['id'] . '/reject', 'admin', ['note' => 'Batal']);
$T->ok((int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'purchase' AND source_id = {$p7['id']}") === 0, 'Pembelian yang dibatalkan sebelum dibayar tidak membuat transaksi Cashflow');

// ================================================================ manual entries (Skenario 6) + validation
[, $cats] = $cfCall('GET', '/categories');
$catBy = [];
foreach ($cats as $c) {
    $catBy[$c['kind']][$c['name']] = $c['id'];
}
$entry = static fn (array $over, string $who = 'admin'): array => $cfCall('POST', '/entries', $who, $over + ['type' => 'expense', 'date' => $today, 'amount' => 50000, 'category_id' => $catBy['expense']['Kebutuhan operasional'], 'idempotency_key' => idem(), 'description' => 'Beli gas']);
$v = [];
[$s, , $e] = $entry(['amount' => 0]);
$v[] = $s === 422 && isset($e['fields']['amount']);
[$s, , $e] = $entry(['amount' => -5]);
$v[] = $s === 422;
[$s, , $e] = $entry(['amount' => '12,5']);
$v[] = $s === 422;
[$s, , $e] = $entry(['category_id' => null]);
$v[] = $s === 422 && isset($e['fields']['category_id']);
[$s, , $e] = $entry(['category_id' => $catBy['income']['Tambahan modal']]);
$v[] = $s === 422 && isset($e['fields']['category_id']);
[$s, , $e] = $entry(['date' => '2026-02-30']);
$v[] = $s === 422 && isset($e['fields']['date']);
[$s, , $e] = $entry(['date' => (new DateTimeImmutable('now', $tz))->modify('+1 day')->format('Y-m-d')]);
$v[] = $s === 422 && isset($e['fields']['date']);
[$s, , $e] = $entry(['date' => (new DateTimeImmutable('now', $tz))->modify('-5 day')->format('Y-m-d')]);
$v[] = $s === 422 && str_contains($e['fields']['date'] ?? '', 'mulai dihitung');
$T->ok(!in_array(false, $v, true), 'Validasi backend: nominal > 0 & utuh, kategori wajib & sesuai jenis, tanggal valid, tidak di masa depan, tidak sebelum tanggal mulai', json_encode($v));
$kas = $bal();
[$s, $m6] = $entry([]);
$T->ok($s === 201 && $bal() === $kas - 50000 && $m6['source'] === 'manual', 'S6 Pengeluaran manual Rp50.000 → saldo berkurang Rp50.000');
[, $hist] = $cfCall('GET', '/entries', 'owner', null, ['search' => 'Beli gas']);
$T->ok($hist['total'] === 1 && $hist['items'][0]['id'] === $m6['id'] && $hist['items'][0]['balance_after'] === $kas - 50000, 'S6 Transaksi muncul di riwayat (pencarian) dengan saldo setelah transaksi');
$k = idem();
$entry(['idempotency_key' => $k, 'description' => 'Ganda']);
[$s, $d] = $entry(['idempotency_key' => $k, 'description' => 'Ganda']);
$T->ok(($d['replayed'] ?? false) && (int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE description = 'Ganda'") === 1, 'Tombol simpan terkirim dua kali → satu transaksi manual');
$big = $bal() + 1000000;
[$s, , $e] = $entry(['amount' => $big]);
$T->ok($s === 409 && $e['code'] === 'insufficient_balance' && $e['balance'] === $bal(), 'Saldo tidak cukup → peringatan dulu, tidak disimpan diam-diam');
[$s] = $entry(['amount' => $big, 'confirm_low_balance' => true, 'description' => 'Uji minus']);
$T->ok($s === 201 && $bal() === -1000000, 'Setelah dikonfirmasi, transaksi tersimpan dan saldo minus terlihat jelas');
$lastMinus = (int) $q("SELECT id FROM cashflow_entries WHERE description = 'Uji minus'");
[$s, $inc] = $entry(['type' => 'income', 'category_id' => $catBy['income']['Tambahan modal'], 'amount' => 250000, 'description' => 'Modal dari Owner']);
$T->ok($s === 201 && $inc['direction'] === 'in' && $bal() === -750000, 'Pemasukan manual Rp250.000 menambah saldo');

// ================================================================ correction (reversal)
$kas = $bal();
[$s, , $e] = $cfCall('POST', '/entries/' . $m6['id'] . '/reverse', 'admin', ['reason' => '']);
$T->ok($s === 422 && isset($e['fields']['reason']), 'Pembatalan wajib dengan alasan');
[$s, $d] = $cfCall('POST', '/entries/' . $m6['id'] . '/reverse', 'admin', ['reason' => 'Salah nominal']);
$T->ok($s === 200 && $d['status'] === 'reversed' && count($d['reversed_by']) === 1 && $d['reversed_by'][0]['reason'] === 'Salah nominal' && $d['reversed_by'][0]['created_by_name'] === 'Admin Uji', 'Koreksi: transaksi asal tetap tersimpan, koreksi mencatat alasan + siapa + tautan ke asal');
$T->ok($bal() === $kas + 50000, 'Koreksi mengembalikan saldo Rp50.000');
[$s, , $e] = $cfCall('POST', '/entries/' . $m6['id'] . '/reverse', 'admin', ['reason' => 'Lagi']);
$T->ok($s === 409 && $e['code'] === 'already_reversed', 'Transaksi yang sudah dibatalkan tidak dapat dibatalkan dua kali (saldo tidak berubah dua kali)');
$payRow = (int) $q("SELECT id FROM cashflow_entries WHERE source_type = 'purchase_payment' AND source_id = {$p5['id']} ORDER BY id LIMIT 1");
$cfCall('POST', "/entries/$payRow/reverse", 'owner', ['reason' => 'Pembayaran salah tercatat']);
[, $d] = $cfCall('GET', "/purchases/{$p5['id']}");
$T->ok($d['paid'] === 600000 && $d['pay_status'] === 'partial', 'Membatalkan pembayaran pembelian mengembalikan status "Dibayar sebagian" dengan sisa yang benar');
[$s] = $cfCall('POST', "/entries/$lastMinus/reverse", 'viewer', ['reason' => 'x']);
$T->ok($s === 403, 'Pengguna tanpa izin koreksi ditolak');
[, $det] = $cfCall('GET', '/entries/' . $saleRow['id']);
$T->ok($det['origin']['module'] === 'pos' && $det['origin']['missing'] === false && str_contains(json_encode($det['origin']['fields']), $t8['number']) && $det['auto'] === true, 'Detail transaksi otomatis menampilkan transaksi POS asal (nomor, status, kasir)');
[, $det] = $cfCall('GET', '/entries/' . (int) $q("SELECT id FROM cashflow_entries WHERE source_type = 'purchase_payment' ORDER BY id DESC LIMIT 1"));
$T->ok($det['origin']['module'] === 'purchase' && isset($det['origin']['purchase_id']), 'Detail pembayaran pembelian menautkan ke pembelian asal');

// ================================================================ Skenario 9: konsistensi saldo
$sum = (int) $q("SELECT COALESCE(SUM(IF(direction = 'in', CAST(amount AS SIGNED), -CAST(amount AS SIGNED))), 0) FROM cashflow_entries");
[, $last] = $cfCall('GET', '/entries', 'owner', null, ['per_page' => 1]);
[, $set] = $cfCall('GET', '/settings', 'owner');
$d = $dash();
$T->ok($set['opening_balance'] + $sum === $set['balance'] && $last['items'][0]['balance_after'] === $set['balance'] && $d['summary']['balance'] === $set['balance'], 'S9 Saldo awal + semua uang masuk − semua uang keluar = saldo yang ditampilkan = saldo baris terakhir riwayat', json_encode([$set, $sum, $last['items'][0]['balance_after'] ?? null]));

// ================================================================ periods & chart
$at = static fn (string $local): string => (new DateTimeImmutable($local, $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
[, $late] = $entry(['type' => 'income', 'category_id' => $catBy['income']['Pemasukan lainnya'], 'date' => $yesterday, 'time' => '01:59', 'amount' => 1111, 'description' => 'Batas A']);
[, $early] = $entry(['type' => 'income', 'category_id' => $catBy['income']['Pemasukan lainnya'], 'date' => $today, 'time' => '02:00', 'amount' => 2222, 'description' => 'Batas B']);
$T->ok($late['entry_at'] === $at("$today 01:59:00") && $late['business_date'] === $yesterday && $early['entry_at'] === $at("$today 02:00:00") && $early['business_date'] === $today, 'Pukul 01.59 masih masuk tanggal operasional kemarin, pukul 02.00 sudah tanggal baru; jam asli tetap tersimpan', json_encode([$late, $early]));
[, $ly] = $cfCall('GET', '/entries', 'owner', null, ['from' => $yesterday, 'to' => $yesterday, 'search' => 'Batas']);
[, $lt] = $cfCall('GET', '/entries', 'owner', null, ['from' => $today, 'to' => $today, 'search' => 'Batas']);
$T->ok($ly['total'] === 1 && $ly['items'][0]['description'] === 'Batas A' && $lt['total'] === 1 && $lt['items'][0]['description'] === 'Batas B', 'Batas tanggal operasional (01.59 vs 02.00 WITA) tidak hilang dan tidak terhitung dua kali');
$sum2 = $dash($yesterday, $yesterday)['summary']['net'] + $dash($today, $today)['summary']['net'];
$T->ok($sum2 === $dash($yesterday, $today)['summary']['net'], 'Net kemarin + net hari ini = net periode dua hari');
$c7 = $dash((new DateTimeImmutable($today))->modify('-6 day')->format('Y-m-d'), $today)['chart'];
$c60 = $dash((new DateTimeImmutable($today))->modify('-59 day')->format('Y-m-d'), $today)['chart'];
$c200 = $dash((new DateTimeImmutable($today))->modify('-199 day')->format('Y-m-d'), $today)['chart'];
$T->ok($c7['group'] === 'day' && count($c7['buckets']) === 7 && $c60['group'] === 'week' && $c200['group'] === 'month', 'Grafik: harian (7 hari), mingguan (60 hari), bulanan (200 hari)');
$T->ok(array_sum(array_column($c7['buckets'], 'net')) === $dash((new DateTimeImmutable($today))->modify('-6 day')->format('Y-m-d'), $today)['summary']['net'], 'Total grafik = net cashflow periode yang sama');
[, $f] = $cfCall('GET', '/entries', 'owner', null, ['source' => 'pos', 'direction' => 'in', 'per_page' => 200]);
$T->ok($f['total'] > 0 && count(array_filter($f['items'], static fn ($i) => $i['source'] !== 'pos' || $i['direction'] !== 'in')) === 0, 'Filter sumber + arah di riwayat bekerja di backend');
[, $f] = $cfCall('GET', '/entries', 'owner', null, ['category_id' => $catBy['expense']['Pembelian bahan baku'], 'per_page' => 2, 'page' => 2]);
$T->ok($f['page'] === 2 && count($f['items']) <= 2 && $f['total'] >= 3, 'Filter kategori + pagination backend', json_encode([$f['page'], count($f['items']), $f['total']]));

// ================================================================ categories
[$s, $nc] = $cfCall('POST', '/categories', 'admin', ['kind' => 'expense', 'name' => 'Sewa tempat']);
[$s2] = $cfCall('PUT', '/categories/' . $nc['id'], 'admin', ['name' => 'Sewa ruko']);
[$s3] = $cfCall('POST', '/categories/' . $nc['id'] . '/deactivate', 'admin');
[$s4, , $e4] = $entry(['category_id' => $nc['id']]);
$T->ok($s === 201 && $s2 === 200 && $s3 === 200 && $s4 === 422, 'Kategori: tambah, ganti nama, nonaktifkan (tidak bisa dipilih lagi)');
[$s, , $e] = $cfCall('DELETE', '/categories/' . $catBy['expense']['Kebutuhan operasional'], 'admin');
[$s2, , $e2] = $cfCall('POST', '/categories/' . $catBy['income']['Penjualan POS'] . '/deactivate', 'admin');
$T->ok($s === 409 && $s2 === 409, 'Kategori terpakai tidak dapat dihapus; kategori otomatis tidak dapat dinonaktifkan');

// ================================================================ settings, audit, reset
$before = $posChecksum();
[, $p9] = $buy('120000');
$before = $posChecksum();
$cfCall('POST', "/purchases/{$p9['id']}/payments", 'admin', $payBody(20000, idem(), ['confirm_low_balance' => true]));
$cfCall('GET', '/purchases', 'owner', null, ['status' => 'all']);
$cfCall('GET', "/purchases/{$p9['id']}");
[$s] = $cfCall('GET', '/settings', 'admin');
[$s2, $set] = $cfCall('GET', '/settings', 'owner');
$T->ok($s === 403 && $s2 === 200 && $set['start_date'] === $yesterday, 'Pengaturan Cashflow hanya untuk Owner');
$kas = $bal();
[$s, , $e] = $cfCall('PUT', '/settings', 'owner', ['start_date' => (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d'), 'opening_balance' => 1]);
$T->ok($s === 422 && isset($e['fields']['start_date']), 'Tanggal mulai tidak boleh di masa depan');
[$s, $d] = $cfCall('PUT', '/settings', 'owner', ['start_date' => $set['start_date'], 'opening_balance' => '5.500.000']);
$T->ok($s === 200 && $d['balance'] === $kas + 500000, 'Mengubah saldo awal langsung mengubah saldo sekarang');
[, $logs] = $cfCall('GET', '/audit-logs', 'owner');
$actions = array_column($logs['items'], 'action');
$T->ok(count(array_intersect(['entry.expense_created', 'entry.reversed', 'purchase.paid', 'category.renamed', 'settings.updated'], $actions)) === 5, 'Log aktivitas mencatat transaksi, koreksi, pembayaran, kategori, dan pengaturan');

[$s] = $cfCall('POST', '/settings/reset', 'admin', ['confirm' => 'RESET']);
[$s2] = $cfCall('POST', '/settings/reset', 'owner', ['confirm' => 'reset']);
$T->ok($s === 403 && $s2 === 422, 'Reset Data hanya Owner dan wajib mengetik RESET');
$posRows = (int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'pos'");
[$s, $d] = $cfCall('POST', '/settings/reset', 'owner', ['confirm' => 'RESET']);
$T->ok($s === 200 && (int) $q('SELECT COUNT(*) FROM cashflow_entries') === 0 && $cfCall('GET', '/settings')[1]['opening_balance'] === 5500000, 'Reset menghapus transaksi Cashflow; saldo awal & kategori tetap');
$dash();
$T->ok((int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'pos'") === $posRows && (int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source <> 'pos'") === 0, 'Setelah reset, data POS yang masih ada tercatat ulang otomatis tanpa dobel', (string) $posRows);
$T->ok($posChecksum() === $before, 'Membaca, membayar pembelian, sinkron, dan reset Cashflow tidak mengubah satu baris pun di tabel POS/Inventory (checksum sama)');

// ================================================================ damaged goods → Food Waste (written by Stock Input)
$b0 = $bal();
$x0 = $dash()['summary']['expense'];
$report = static function (string $no, ?int $value, int $outlet = 1) use ($pdo, $today): int {
    $pdo->prepare("INSERT INTO stockin_reports (outlet_id, business_date, report_no, kind, item_name, unit_code, qty, unit_cost, waste_value, rev, note, request_key, created_by, created_by_name)
        VALUES (?, ?, ?, 'damaged', 'Keju', 'g', 200, ?, ?, 1, 'Berjamur', ?, 3, 'Staff Uji')")->execute([$outlet, $today, $no, $value === null ? null : $value / 200, $value, $no]);
    return (int) $pdo->lastInsertId();
};
$w1 = $report('LP-1', 18000);
$d = $dash();
$T->ok($d['food_waste']['total'] === 18000 && $d['food_waste']['count'] === 1, 'Laporan bahan rusak otomatis tercatat sebagai Food Waste Rp18.000', json_encode($d['food_waste']));
$dash(); $dash(); call($cf, 'POST', '/sync', 'owner');
$T->ok((int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source_type = 'food_waste'") === 1, 'Dimuat ulang dan disinkron berkali-kali → tetap satu catatan');
$T->ok($bal() === $b0 && $dash()['summary']['expense'] === $x0, 'Food Waste tidak mengurangi saldo kas dan tidak dihitung dua kali (barang sudah dibayar saat dibeli)');
[, $f] = $cfCall('GET', '/entries', 'owner', null, ['source' => 'stock']);
$T->ok($f['total'] === 1 && $f['total_waste'] === 18000 && $f['items'][0]['category']['name'] === 'Food Waste' && str_contains($f['items'][0]['description'], 'Keju 200 g'), 'Catatan terhubung ke laporan sumber: bahan, jumlah, kategori', json_encode([$f['total'], $f['total_waste']]));
[, $det] = $cfCall('GET', '/entries/' . $f['items'][0]['id']);
$T->ok($det['origin']['module'] === 'stock', 'Detail catatan menautkan ke laporan Stock Input', json_encode($det['origin']));
[$s, , $e] = $cfCall('POST', '/entries/' . $f['items'][0]['id'] . '/reverse', 'owner', ['reason' => 'x']);
$T->ok($s === 409 && $e['code'] === 'use_stock_report', 'Food Waste hanya bisa dibatalkan lewat laporan asalnya');
$pdo->exec("UPDATE stockin_reports SET qty = 100, waste_value = 9000, rev = 2, corrected_by_name = 'Staff Uji', correct_reason = 'Salah timbang' WHERE id = $w1");
$T->ok($dash()['food_waste']['total'] === 9000 && $dash()['food_waste']['count'] === 1 && (int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'stock'") === 3, 'Laporan dikoreksi → nilai lama dibalik, nilai baru Rp9.000; riwayat tetap ada');
$pdo->exec("UPDATE stockin_reports SET status = 'cancelled', cancelled_by_name = 'Admin Uji', cancel_reason = 'Masih layak' WHERE id = $w1");
$T->ok($dash()['food_waste']['total'] === 0 && $dash()['food_waste']['count'] === 0 && (int) $q("SELECT COUNT(*) FROM cashflow_entries WHERE source = 'stock'") === 4, 'Laporan dibatalkan → Food Waste kembali nol dengan catatan pembalik');
$w2 = $report('LP-2', null);
$d = $dash();
$T->ok($d['food_waste']['total'] === 0 && count($d['food_waste']['needs_cost']) === 1, 'Harga belum diketahui → tidak dicatat, ditandai perlu dilengkapi Admin', json_encode($d['food_waste']));
$pdo->exec("UPDATE stockin_reports SET waste_value = 5000, rev = 2 WHERE id = $w2");
$T->ok($dash()['food_waste']['total'] === 5000 && $dash()['food_waste']['needs_cost'] === [], 'Setelah Admin mengisi harga, nilainya masuk');

// ================================================================ a second outlet
$pdo->exec("INSERT INTO outlets (id, name, timezone, sort_order) VALUES (2, 'Cabang Dua', 'Asia/Makassar', 20)");
$pdo->exec('INSERT IGNORE INTO app_users (id, email, full_name, role_id, status) SELECT x.id, x.e, x.e, (SELECT MIN(id) FROM roles), \'active\' FROM (SELECT 2 id, \'a@x\' e UNION SELECT 6, \'b@x\') x');
$pdo->exec('INSERT INTO user_outlets (user_id, outlet_id) VALUES (2, 1), (6, 2)');
$report('LP-3', 7000, 2);
$o = static fn (string $outlet, string $path = '/dashboard', string $who = 'owner', array $query = []): array => $cfCall('GET', $path, $who, null, ['outlet' => $outlet, 'from' => $today, 'to' => $today] + $query);
$b1 = $bal();
[, $d2] = $o('2');
$T->ok($d2['summary']['balance'] === 0 && $d2['summary']['income'] === 0 && $d2['food_waste']['total'] === 7000 && $o('1')[1]['food_waste']['total'] === 5000, 'Cabang Dua punya saldo dan Food Waste sendiri; cabang pertama tidak berubah', json_encode([$d2['summary'], $d2['food_waste']]));
[$s, $ne] = call($cf, 'POST', '/entries', 'owner', ['type' => 'income', 'category_id' => $catBy['income']['Pemasukan lainnya'], 'date' => $today, 'amount' => 30000, 'description' => 'Kas cabang dua', 'idempotency_key' => idem()], ['outlet' => '2']);
$T->ok($s === 201 && $o('2')[1]['summary']['balance'] === 30000 && $o('1')[1]['summary']['balance'] === $b1, 'Pemasukan cabang dua hanya menambah saldo cabang dua', json_encode([$s, $ne]));
[, $da] = $o('all');
$T->ok($da['summary']['balance'] === $b1 + 30000 && $da['food_waste']['total'] === 12000, 'Semua cabang: saldo dan Food Waste dijumlahkan', json_encode($da['summary']));
[$s, , $e] = $o('2', '/dashboard', 'admin');
[$s2] = $cfCall('GET', '/entries/' . $ne['id'], 'admin');
[$s3] = $o('1', '/dashboard', 'viewer');
$T->ok($s === 403 && $e['code'] === 'outlet_forbidden' && $s2 === 404 && $s3 === 403, 'Admin cabang 1 tidak bisa membuka cashflow cabang 2, dan sebaliknya', json_encode([$s, $s2, $s3]));
[, $exp] = $o('1', '/entries', 'owner', ['search' => 'Kas cabang dua']);
$T->ok($exp['total'] === 0, 'Riwayat cabang 1 tidak memuat transaksi cabang 2');

// ================================================================ upgrade: several accounts → one balance
$legacy = $dbName . '_lama';
$pdo->exec("DROP DATABASE IF EXISTS `$legacy`");
$pdo->exec("CREATE DATABASE `$legacy` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$lp = new PDO("mysql:host=$host;port=$port;dbname=$legacy;charset=utf8mb4", $rootUser, $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
importSql($lp, (string) file_get_contents(dirname(__DIR__) . '/database/install.sql'));
$lp->exec("DELETE FROM cashflow_migrations WHERE version >= 'cf_2026_12_20_001'");
$lp->exec("DELETE FROM cashflow_settings WHERE setting_key = 'main_account'");
$lp->exec("UPDATE cashflow_accounts SET name = 'Kas Toko', opening_balance = 1000000, opening_date = '2026-11-16' WHERE id = 1");
$lp->exec("INSERT INTO cashflow_accounts (id, name, account_type, opening_balance, opening_date, is_active) VALUES (2, 'Rekening Bank', 'bank', 2000000, '2026-11-20', 1), (3, 'QRIS', 'ewallet', 0, '2026-11-16', 1), (4, 'Lama', 'bank', 700000, '2026-11-16', 0)");
$lp->exec("INSERT INTO cashflow_settings (setting_key, setting_value) VALUES ('cash_account', '1'), ('deposit_account', '2'), ('other_method_account', '2'), ('method_accounts', '{\"qris\":3}')");
$row = "INSERT INTO cashflow_entries (outlet_id, business_date, entry_no, entry_at, flow, direction, account_id, amount, source, source_type, source_key) VALUES ";
$lp->exec($row . "(1,'2026-11-18','CF-1','2026-11-18 03:00:00','income','in',2,55000,'manual','manual_income','m1'), (1,'2026-11-21','CF-2','2026-11-21 03:00:00','income','in',1,100000,'pos','pos_sale','p1'),
  (1,'2026-11-21','CF-3','2026-11-21 04:00:00','transfer','out',1,40000,'manual','transfer','t1o'), (1,'2026-11-21','CF-4','2026-11-21 04:00:00','transfer','in',2,40000,'manual','transfer','t1i'),
  (1,'2026-11-22','CF-5','2026-11-22 03:00:00','expense','out',3,25000,'manual','manual_expense','m2'), (1,'2026-11-22','CF-6','2026-11-22 03:00:00','income','in',4,9000,'manual','manual_income','m3')");
// Shown before: Kas 1.060.000 + Bank 2.040.000 (55.000 is before its opening date) − QRIS 25.000; the inactive account was not counted.
$expect = 1060000 + 2040000 - 25000;
$ldb = new VanDamik\Cashflow\Core\Db(['host' => $host, 'port' => $port, 'database' => $legacy, 'username' => $rootUser, 'password' => $rootPass, 'ssl' => false, 'ssl_ca' => null]);
$applied = VanDamik\Cashflow\Core\Schema::migrate($ldb);
$main = VanDamik\Cashflow\Domain\Settings::all($ldb)['main_account'];
$now = (new VanDamik\Cashflow\Domain\Ledger($ldb))->balance($main);
$T->ok($applied === ['cf_2026_12_20_001', 'cf_2026_12_21_001'] && $now === $expect, 'Pembaruan dari versi lama: 4 akun digabung, total saldo yang dilihat Owner sama persis', json_encode([$applied, $now, $expect]));
$T->ok((int) $lp->query('SELECT COUNT(*) FROM cashflow_entries')->fetchColumn() === 6 && (int) $lp->query("SELECT COUNT(*) FROM cashflow_entries WHERE account_id <> $main")->fetchColumn() === 0
    && (int) $lp->query('SELECT COUNT(*) FROM cashflow_accounts WHERE is_active = 1')->fetchColumn() === 1, 'Pembaruan: tidak ada transaksi yang hilang, semuanya menunjuk ke satu saldo');
$T->ok(VanDamik\Cashflow\Core\Schema::migrate($ldb) === [] && (new VanDamik\Cashflow\Domain\Ledger($ldb))->balance($main) === $expect, 'Pembaruan aman dijalankan ulang');
$pdo->exec("DROP DATABASE `$legacy`");

$T->finish();

// ---------------------------------------------------------------------------------------------

function importSql(PDO $pdo, string $sql): void
{
    foreach (VanDamikTestSql::split($sql) as $st) {
        $pdo->exec($st);
    }
}

final class VanDamikTestSql
{
    /** @return list<string> */
    public static function split(string $sql): array
    {
        $statements = [];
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
                    $statements[] = $buf;
                }
                $buf = '';
            }
        }

        return $statements;
    }
}

final class Tester
{
    private int $pass = 0;
    private int $fail = 0;

    public function ok(bool $cond, string $label, ?string $detail = ''): void
    {
        $cond ? $this->pass++ : $this->fail++;
        echo ($cond ? 'PASS  ' : 'FAIL  ') . $label . ((string) $detail !== '' && !$cond ? '  — ' . $detail : '') . "\n";
    }

    public function finish(): void
    {
        echo "\n{$this->pass} PASS, {$this->fail} FAIL\n";
        exit($this->fail > 0 ? 1 : 0);
    }
}
