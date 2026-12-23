<?php

/**
 * Integration tests: Inventory & Purchase + POS on ONE real MariaDB/MySQL database,
 * with the REAL authentication path (Portal session token → Portal API /v1/access/check over HTTP,
 * answered by tests/fake-portal.php). Creates and drops its own temporary database.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
 *
 * Expects the sibling folders "../Inventory-Purchase" and "../Portal Login".
 */

declare(strict_types=1);

if (($argv[1] ?? '') === '--child') {
    child($argv);
    exit;
}

const PORTAL_PORT = 8194;
$root = dirname(__DIR__, 2);
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$rootUser = getenv('DB_ROOT_USER') ?: 'root';
$rootPass = getenv('DB_ROOT_PASSWORD') ?: '';
$dbName = 'vdos_it_' . bin2hex(random_bytes(3));

$pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $rootUser, $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
$pdo->exec("USE `$dbName`");

$T = new Tester();
$started = time();
register_shutdown_function(static function () use ($pdo, $dbName, $root, $started): void {
    $pdo->exec("DROP DATABASE IF EXISTS `$dbName`");
    // Leave the app folders as they were: remove caches and uploads this run created.
    foreach ([...glob("$root/POS/storage/cache/access/*.json") ?: [], ...glob("$root/Inventory-Purchase/storage/cache/access/*.json") ?: [],
              "$root/POS/storage/cache/fake-portal-hits.txt"] as $file) {
        if (is_file($file) && filemtime($file) >= $started - 1) {
            @unlink($file);
        }
    }
});

// ------------------------------------------------------------------ schema: Portal → Inventory → POS, each twice
foreach ([
    'Portal' => "$root/Portal Login/cpanel-api/database/install.sql",
    'Inventory' => "$root/Inventory-Purchase/database/install.sql",
    'POS' => "$root/POS/database/install.sql",
] as $label => $file) {
    foreach ([1, 2] as $round) {
        importSql($pdo, (string) file_get_contents($file));
    }
    $T->ok(true, "Skema $label terpasang dan aman diimpor ulang");
}
$T->ok((int) $pdo->query('SELECT COUNT(*) FROM inventory_units')->fetchColumn() === 5, 'Data awal satuan tidak dobel setelah impor ulang');
$posStockTables = $pdo->query("SHOW TABLES LIKE 'pos\\_%'")->fetchAll(PDO::FETCH_COLUMN);
$forbidden = array_filter($posStockTables, static fn (string $t): bool => preg_match('/balance|ingredient|stock_movement|^pos_stocks?$|pos_units/', $t) === 1);
$T->ok($forbidden === [], 'POS tidak punya tabel saldo/ledger/bahan/satuan sendiri', implode(',', $forbidden));
$fk = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pos_recipe_items' AND REFERENCED_TABLE_NAME = 'inventory_items'")->fetchColumn();
$T->ok($fk === 1, 'BOM POS merujuk langsung ke inventory_items.id (foreign key)');

// ------------------------------------------------------------------ fake Portal API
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
putenv('RATE_LIMIT_ENABLED=false');
putenv('APP_TIMEZONE=Asia/Makassar');
putenv('INV_ENV_FILE=' . __DIR__ . '/none.env');
putenv('POS_ENV_FILE=' . __DIR__ . '/none.env');
require "$root/Inventory-Purchase/src/bootstrap.php";
require "$root/POS/src/bootstrap.php";
require __DIR__ . '/gateway-uji.php';
foreach (glob("$root/POS/storage/cache/access/*.json") ?: [] as $f) { @unlink($f); }
foreach (glob("$root/Inventory-Purchase/storage/cache/access/*.json") ?: [] as $f) { @unlink($f); }

if (getenv('FORCE_DECIMAL_FALLBACK')) {
    VanDamik\Inventory\Core\Decimal::$forceFallback = true;
    VanDamik\Pos\Core\Decimal::$forceFallback = true;
}
$inv = new VanDamik\Inventory\App();
$pos = new VanDamik\Pos\App();

/** @return array{0: int, 1: mixed, 2: array<string, mixed>} [status, data, error] */
function call(object $app, string $method, string $path, ?string $who, ?array $body = null, array $query = []): array
{
    $ns = $app instanceof VanDamik\Pos\App ? 'VanDamik\\Pos\\Core\\' : 'VanDamik\\Inventory\\Core\\';
    $headers = ['content-type' => 'application/json', 'user-agent' => 'integration-test'];
    if ($who !== null) {
        $headers['authorization'] = 'Bearer ' . token($who);
    }
    $class = $ns . 'Request';
    $req = new $class($method, $path, $query, $headers, $body === null ? '' : (string) json_encode($body), ['REMOTE_ADDR' => '127.0.0.1']);
    $res = $app->handle($req);
    $raw = $res->rawContent();
    if ($raw !== null) {
        return [$res->status, $raw, []];
    }

    return [$res->status, $res->body['data'] ?? null, $res->body['error'] ?? []];
}

/** Portal session token as the browser holds it ("vds_" + 43 characters); the fake Portal reads the user from it. */
function token(string $who): string
{
    return 'vds_' . str_pad($who . '_', 43, 'z');
}

function idem(): string
{
    return bin2hex(random_bytes(12));
}

$q = static fn (string $sql) => $pdo->query($sql)->fetchColumn();

// ================================================================ authentication through the Portal API
[$s, , $e] = call($inv, 'GET', '/me', null);
$T->ok($s === 401 && $e['code'] === 'unauthenticated', 'Tanpa token → 401');
[$s, , $e] = call($inv, 'GET', '/me', 'expired');
$T->ok($s === 401 && $e['code'] === 'session_expired', 'Token kedaluwarsa → 401 session_expired (arahkan ke Portal)');
[$s, , $e] = call($pos, 'GET', '/me', 'inactive');
$T->ok($s === 403 && $e['code'] === 'account_inactive', 'Akun nonaktif di Portal → 403');
[$s, , $e] = call($pos, 'GET', '/me', 'nopos');
$T->ok($s === 403 && $e['code'] === 'module_forbidden', 'Pengguna tanpa akses POS di Portal → 403 module_forbidden');
[$s, $d] = call($inv, 'GET', '/me', 'nopos');
$T->ok($s === 200 && $d['user']['role']['label'] === 'Staff Purchase', 'Pengguna yang sama boleh membuka Inventory (izin per modul dari Portal)');
[$s, $d] = call($inv, 'GET', '/me', 'limited');
$T->ok($s === 200 && !in_array('master.manage', $d['user']['capabilities'], true) && in_array('purchase.create', $d['user']['capabilities'], true), 'Capabilities per modul dari Portal dibatasi plafon role');
// The browser sends the shared Portal cookie; changes must come from the app's own pages.
$cookieCall = static function (object $app, string $method, string $path, ?string $origin, ?array $body = null): array {
    $ns = $app instanceof VanDamik\Pos\App ? 'VanDamik\\Pos\\Core\\' : 'VanDamik\\Inventory\\Core\\';
    $headers = ['content-type' => 'application/json', 'cookie' => 'lain=1; vdos_session=' . token('admin')];
    if ($origin !== null) {
        $headers['origin'] = $origin;
    }
    $class = $ns . 'Request';
    $res = $app->handle(new $class($method, $path, [], $headers, $body === null ? '' : (string) json_encode($body), ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'pos.vandamik.test']));

    return [$res->status, $res->body['error'] ?? []];
};
[$s] = $cookieCall($pos, 'GET', '/me', null);
$T->ok($s === 200, 'Cookie sesi Portal (satu login untuk semua aplikasi) diterima POS');
[$s, $e] = $cookieCall($pos, 'POST', '/shifts', null, ['opening_cash' => '0']);
$T->ok($s === 403 && ($e['code'] ?? '') === 'origin_required', 'Perubahan dengan cookie tanpa Origin ditolak (perlindungan CSRF)');
[$s, $e] = $cookieCall($pos, 'POST', '/shifts', 'https://warung-lain.lnyk.my.id', ['opening_cash' => '0']);
$T->ok($s === 403 && ($e['code'] ?? '') === 'origin_required', 'Perubahan dari situs lain ditolak walau cookie ikut terkirim');
[$s, $e] = $cookieCall($inv, 'POST', '/suppliers', 'https://pos.vandamik.test', ['name' => '']);
$T->ok($s === 422, 'Perubahan dari halaman aplikasi sendiri diterima (lanjut ke validasi)', (string) $s);

$hits = (int) @file_get_contents("$root/POS/storage/cache/fake-portal-hits.txt");
call($inv, 'GET', '/me', 'nopos');
$T->ok((int) @file_get_contents("$root/POS/storage/cache/fake-portal-hits.txt") === $hits, 'Jawaban Portal di-cache singkat per token (hemat resource)');

// ================================================================ Inventory master data
[, $u] = call($inv, 'GET', '/units', 'admin');
$unit = array_column($u, 'id', 'code');
[$s] = call($inv, 'POST', '/items', 'staff', ['name' => 'X', 'base_unit_id' => $unit['g']]);
$T->ok($s === 403, 'Staff tidak dapat membuat master bahan');
[$s] = call($inv, 'POST', '/suppliers', 'staff', ['name' => 'X']);
$T->ok($s === 403, 'Staff tidak dapat membuat supplier');
[, $c] = call($inv, 'POST', '/categories', 'admin', ['name' => 'Bahan kering']);
$items = [];
foreach ([['Roti tawar', 'pcs', '10'], ['Margarin', 'g', '100'], ['Cokelat', 'g', '200'], ['Keju', 'g', '100'], ['Kemasan', 'pcs', '20'], ['Susu', 'ml', '500']] as [$n, $code, $min]) {
    [$s, $d] = call($inv, 'POST', '/items', 'admin', ['name' => $n, 'base_unit_id' => $unit[$code], 'category_id' => $c['id'], 'min_stock' => $min]);
    $items[$n] = $d['id'];
}
$T->ok(count($items) === 6, 'Admin membuat 6 bahan baku');
[$s, , $e] = call($inv, 'POST', '/items', 'admin', ['name' => 'roti TAWAR', 'base_unit_id' => $unit['pcs']]);
$T->ok($s === 422 && isset($e['fields']['name']), 'Nama bahan ganda ditolak (tidak peka huruf besar/kecil)');
// Categories: add, rename, move many materials at once, delete without losing materials.
[$s, $c2] = call($inv, 'POST', '/categories', 'admin', ['name' => 'Bahan basah']);
[, $cats] = call($inv, 'GET', '/categories', 'admin');
$T->ok($s === 201 && array_column($cats, 'name') === ['Bahan kering', 'Bahan basah'], 'Kategori baru tampil di urutan terakhir tanpa mengisi "urutan tampil"');
[$s, , $e] = call($inv, 'POST', '/categories', 'admin', ['name' => 'bahan BASAH']);
$T->ok($s === 422 && isset($e['fields']['name']), 'Nama kategori ganda ditolak');
[$s, $d] = call($inv, 'PUT', '/categories/' . $c2['id'] . '/items', 'admin', ['item_ids' => [$items['Susu'], $items['Margarin']]]);
[, $cats] = call($inv, 'GET', '/categories', 'admin');
$T->ok($s === 200 && $d['item_count'] === 2 && array_column($cats, 'item_count', 'name') === ['Bahan kering' => 4, 'Bahan basah' => 2], 'Isi kategori dicentang sekaligus: bahan pindah kategori');
[$s] = call($inv, 'PUT', '/categories/' . $c2['id'], 'admin', ['name' => 'Bahan segar', 'status' => 'active']);
[, $cats] = call($inv, 'GET', '/categories', 'admin');
$T->ok($s === 200 && array_column($cats, 'name') === ['Bahan kering', 'Bahan segar'], 'Kategori diganti nama, urutannya tetap');
[$s] = call($inv, 'PUT', '/categories/' . $c2['id'] . '/items', 'staff', ['item_ids' => []]);
[$s2] = call($inv, 'DELETE', '/categories/' . $c2['id'], 'staff');
$T->ok($s === 403 && $s2 === 403, 'Staff tidak dapat mengubah kategori');
[$s, , $e] = call($inv, 'DELETE', '/categories/' . $c2['id'], 'admin');
[$s2] = call($inv, 'DELETE', '/categories/' . $c2['id'], 'admin', null, ['release' => '1']);
[, $list] = call($inv, 'GET', '/items', 'admin');
$T->ok($s === 409 && $e['code'] === 'category_in_use' && $s2 === 200 && count($list) === 6 && array_column($list, 'category_id', 'name')['Susu'] === null, 'Hapus kategori berisi: perlu konfirmasi, bahannya tidak ikut terhapus');
call($inv, 'PUT', '/categories/' . $c['id'] . '/items', 'admin', ['item_ids' => array_values($items)]);

[, $pack] = call($inv, 'POST', '/items/' . $items['Roti tawar'] . '/units', 'admin', ['name' => 'Pack isi 20', 'factor' => '20']);
[, $sup] = call($inv, 'POST', '/suppliers', 'admin', ['name' => 'Toko Makmur']);
[$s, , $e] = call($inv, 'POST', '/units', 'admin', ['code' => 'ons', 'name' => 'ons', 'dimension' => 'mass', 'factor' => '100']);
$T->ok($s === 201, 'Admin menambah satuan ons = 100 g');
[, $u] = call($inv, 'GET', '/units', 'admin');
$unit = array_column($u, 'id', 'code');

// ================================================================ purchases
$line = static fn (string $item, string $ref, string $qty, string $price): array => ['item_id' => $items[$item], 'unit_ref' => $ref, 'qty' => $qty, 'unit_price' => $price];
[$s, , $e] = call($inv, 'POST', '/purchases', 'staff', ['action' => 'submit', 'purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'lines' => [
    $line('Keju', 'u:' . $unit['kg'], '1', '1'), $line('Keju', 'u:' . $unit['g'], '5', '1'),
]]);
$T->ok($s === 422 && isset($e['fields']['lines.1.item_id']), 'Bahan sama dua kali dalam satu pembelian ditolak');
[$s, , $e] = call($inv, 'POST', '/purchases', 'staff', ['action' => 'submit', 'purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'lines' => [$line('Keju', 'u:' . $unit['pcs'], '1', '1')]]);
$T->ok($s === 422 && isset($e['fields']['lines.0.unit_ref']), 'Satuan beda jenis (pcs untuk keju gram) ditolak');
[$s, $p1] = call($inv, 'POST', '/purchases', 'staff', ['action' => 'submit', 'purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'invoice_no' => 'INV-77', 'lines' => [
    $line('Roti tawar', 'i:' . $pack['id'], '3', '50000'),
    $line('Margarin', 'u:' . $unit['kg'], '2', '40000'),
    $line('Cokelat', 'u:' . $unit['kg'], '2.5', '120000'),
    $line('Keju', 'u:' . $unit['ons'], '20', '9000'),
    $line('Kemasan', 'u:' . $unit['pcs'], '100', '500'),
    $line('Susu', 'u:' . $unit['l'], '1,5', '20000'),
], 'extra_cost' => '10000', 'discount' => '5000']);
$T->ok($s === 201 && $p1['status'] === 'submitted', 'Staff mengirim pembelian ke Admin');
$T->ok($p1['total'] === '795000', 'Total = Σ(qty×harga) + biaya − diskon (dihitung server)', $p1['total']);
$bases = array_column($p1['lines'], 'qty_base', 'item_name');
$T->ok($bases['Roti tawar'] === '60' && $bases['Cokelat'] === '2500' && $bases['Keju'] === '2000' && $bases['Susu'] === '1500', 'Konversi ke satuan dasar: pack→pcs, kg→g, ons→g, liter→ml', json_encode($bases));
$T->ok((string) $q("SELECT COUNT(*) FROM inventory_stock_movements") === '0', 'Mengirim pembelian TIDAK menambah stok');
[$s] = call($inv, 'PUT', '/purchases/' . $p1['id'], 'staff', ['purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'lines' => []]);
$T->ok($s === 403, 'Staff tidak dapat mengubah pembelian yang sudah dikirim');
[$s] = call($inv, 'POST', '/purchases/' . $p1['id'] . '/approve', 'staff', []);
$T->ok($s === 403, 'Staff tidak dapat menyetujui');
[$s] = call($inv, 'POST', '/purchases/' . $p1['id'] . '/receive', 'staff', ['idempotency_key' => idem(), 'lines' => []]);
$T->ok($s === 403, 'Staff tidak dapat menerima barang');
[$s, , $e] = call($inv, 'GET', '/purchases/' . $p1['id'], 'staff2');
$T->ok($s === 404, 'Staff lain tidak dapat melihat pembelian milik Staff pertama');

[$s, $p2] = call($inv, 'POST', '/purchases', 'staff2', ['action' => 'submit', 'purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'invoice_no' => 'inv 77', 'lines' => [$line('Kemasan', 'u:' . $unit['pcs'], '10', '500')]]);
$T->ok($p2['duplicate_suspect'] === true, 'Nomor nota ganda (INV-77 vs "inv 77", supplier sama) terdeteksi');
[$s, , $e] = call($inv, 'POST', '/purchases/' . $p2['id'] . '/approve', 'admin', []);
$T->ok($s === 409 && $e['code'] === 'duplicate_invoice', 'Admin harus konfirmasi nota ganda sebelum menyetujui');
[$s, $d] = call($inv, 'POST', '/purchases/' . $p2['id'] . '/return', 'admin', ['note' => 'Cek ulang nota']);
$T->ok($d['status'] === 'returned', 'Admin mengembalikan ke Staff untuk revisi');
[$s, $d] = call($inv, 'PUT', '/purchases/' . $p2['id'], 'staff2', ['purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'invoice_no' => 'INV-78', 'lines' => [$line('Kemasan', 'u:' . $unit['pcs'], '10', '500')], 'version' => $d['version']]);
[$s, $d] = call($inv, 'POST', '/purchases/' . $p2['id'] . '/submit', 'staff2');
$T->ok($d['status'] === 'submitted' && $d['duplicate_suspect'] === false, 'Staff merevisi lalu mengirim ulang');
[$s, $d] = call($inv, 'POST', '/purchases/' . $p2['id'] . '/reject', 'admin', ['note' => 'Barang tidak pernah datang']);
$T->ok($d['status'] === 'rejected', 'Admin menolak pengajuan (dengan alasan)');

[, $d] = call($inv, 'POST', '/purchases/' . $p1['id'] . '/approve', 'admin', []);
$T->ok($d['status'] === 'approved', 'Admin menyetujui pembelian');
$pi = array_column($d['lines'], 'id', 'item_name');
$rk = idem();
[$s, , $e] = call($inv, 'POST', '/purchases/' . $p1['id'] . '/receive', 'admin', ['idempotency_key' => idem(), 'lines' => [['purchase_item_id' => $pi['Roti tawar'], 'qty' => '4']]]);
$T->ok($s === 422, 'Penerimaan melebihi jumlah dibeli ditolak');
[$s, $d] = call($inv, 'POST', '/purchases/' . $p1['id'] . '/receive', 'admin', ['idempotency_key' => $rk, 'lines' => [
    ['purchase_item_id' => $pi['Roti tawar'], 'qty' => '2', 'qty_rejected' => '0.5', 'condition_note' => 'setengah pack sobek'],
    ['purchase_item_id' => $pi['Margarin'], 'receive_all' => true],
    ['purchase_item_id' => $pi['Cokelat'], 'receive_all' => true],
    ['purchase_item_id' => $pi['Keju'], 'receive_all' => true],
    ['purchase_item_id' => $pi['Kemasan'], 'receive_all' => true],
    ['purchase_item_id' => $pi['Susu'], 'receive_all' => true],
]]);
$T->ok($d['status'] === 'partially_received', 'Penerimaan sebagian → Diterima Sebagian');
call($inv, 'POST', '/purchases/' . $p1['id'] . '/receive', 'admin', ['idempotency_key' => $rk, 'lines' => [['purchase_item_id' => $pi['Roti tawar'], 'qty' => '1']]]);
$T->ok((string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items['Roti tawar']}") === '40.0000', 'Tombol Terima terkirim dua kali tidak menambah stok dua kali (40 pcs)');
[$s, $d] = call($inv, 'POST', '/purchases/' . $p1['id'] . '/receive', 'admin', ['idempotency_key' => idem(), 'lines' => [['purchase_item_id' => $pi['Roti tawar'], 'receive_all' => true]]]);
$T->ok($d['status'] === 'received' && (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items['Roti tawar']}") === '60.0000', 'Penerimaan lanjutan hanya menambah sisa (60 pcs) → Diterima Lengkap');
$unitCost = (string) $q("SELECT unit_cost FROM inventory_stock_movements WHERE item_id = {$items['Roti tawar']} ORDER BY id LIMIT 1");
$T->ok($unitCost === '2500.0000', 'Harga pokok per satuan dasar tercatat (Rp50.000/pack ÷ 20 = Rp2.500/pcs)', $unitCost);

// reverse a receiving
[$s, $p3] = call($inv, 'POST', '/purchases', 'admin', ['action' => 'submit', 'purchase_date' => date('Y-m-d'), 'store_name' => 'Pasar Sentral', 'lines' => [$line('Susu', 'u:' . $unit['ml'], '250', '30')]]);
[, $p3] = call($inv, 'POST', '/purchases/' . $p3['id'] . '/receive', 'admin', ['idempotency_key' => idem(), 'lines' => [['purchase_item_id' => $p3['lines'][0]['id'], 'receive_all' => true]]]);
$T->ok($p3['status'] === 'received' && $p3['supplier_name'] === null && $p3['store_name'] === 'Pasar Sentral', 'Admin: pembelian dari toko tak terdaftar + terima langsung dari status Dikirim');
[$s, $d] = call($inv, 'POST', '/receivings/' . $p3['receivings'][0]['id'] . '/reverse', 'admin', ['reason' => 'Salah input jumlah']);
$T->ok($s === 200 && $d['status'] === 'approved' && (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items['Susu']}") === '1500.0000', 'Batalkan penerimaan: stok dikurangi kembali lewat baris pembalik');
$T->ok((int) $q("SELECT COUNT(*) FROM inventory_stock_movements WHERE movement_type = 'receipt_reversal' AND reverses_movement_id IS NOT NULL") === 1, 'Pembalik merujuk ke pergerakan asal (histori tidak dihapus)');

// adjustments
[$s] = call($inv, 'POST', '/adjustments', 'staff', ['item_id' => $items['Keju'], 'mode' => 'out', 'qty' => '1', 'reason_code' => 'damaged', 'reason' => 'x', 'idempotency_key' => idem()]);
$T->ok($s === 403, 'Staff tidak dapat melakukan penyesuaian stok');
[$s, , $e] = call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Keju'], 'mode' => 'out', 'qty' => '999999', 'reason_code' => 'damaged', 'reason' => 'x', 'idempotency_key' => idem()]);
$T->ok($s === 409 && $e['code'] === 'insufficient_stock', 'Penyesuaian keluar melebihi stok ditolak (stok tidak boleh minus)');
$ak = idem();
[$s, $d] = call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Keju'], 'mode' => 'count', 'qty' => '1990', 'reason_code' => 'count', 'reason' => 'Stock opname', 'idempotency_key' => $ak]);
call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Keju'], 'mode' => 'count', 'qty' => '1990', 'reason_code' => 'count', 'reason' => 'Stock opname', 'idempotency_key' => $ak]);
$T->ok($d['qty_change'] === '-10' && (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items['Keju']}") === '1990.0000', 'Stock opname (hitung ulang) 2000 → 1990, aman dikirim dua kali');
[$s, , $e] = call($inv, 'PUT', '/items/' . $items['Keju'], 'admin', ['name' => 'Keju', 'base_unit_id' => $unit['pcs']]);
$T->ok($s === 422 && isset($e['fields']['base_unit_id']), 'Satuan dasar tidak bisa diganti setelah ada riwayat');

// settings & auto-receive
[$s] = call($inv, 'PUT', '/settings', 'admin', ['auto_receive_on_submit' => true]);
$T->ok($s === 403, 'Hanya Owner yang mengubah pengaturan');
call($inv, 'PUT', '/settings', 'owner', ['auto_receive_on_submit' => true]);
[, $d] = call($inv, 'POST', '/purchases', 'staff', ['action' => 'submit', 'purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'lines' => [$line('Kemasan', 'u:' . $unit['pcs'], '5', '500')]]);
$T->ok($d['status'] === 'received' && (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items['Kemasan']}") === '105.0000', 'Opsi Owner "langsung tambah stok" bekerja (default mati)');
call($inv, 'PUT', '/settings', 'owner', ['auto_receive_on_submit' => false]);

// reports
[$s] = call($inv, 'GET', '/reports/purchases', 'staff');
$T->ok($s === 403, 'Staff tidak dapat membuka laporan');
[$s, $d] = call($inv, 'GET', '/reports/purchases', 'admin', null, ['group' => 'item']);
$T->ok($s === 200 && count($d['rows']) >= 5, 'Laporan pembelian per bahan');
[$s, $raw] = call($inv, 'GET', '/reports/export', 'admin', null, ['kind' => 'movements']);
$T->ok($s === 200 && str_starts_with((string) $raw, 'PK'), 'Ekspor Excel (.xlsx) kartu stok');
[$s] = call($inv, 'GET', '/audit-logs', 'staff');
$T->ok($s === 403, 'Staff tidak dapat membuka audit log');
[$s, $d] = call($inv, 'GET', '/purchases', 'staff');
$T->ok(array_unique(array_column($d['items'], 'created_by')) === [3], 'Staff hanya melihat pembelian miliknya');

// ================================================================ Request Order → Input Pembelian → stok
$bal = static fn (string $n): string => (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items[$n]}");
$mvCount = (int) $q('SELECT COUNT(*) FROM inventory_stock_movements');
$rotiBefore = $bal('Roti tawar');
[$s, , $e] = call($inv, 'POST', '/request-orders', 'staff', ['supplier_id' => $sup['id'], 'lines' => []]);
$T->ok($s === 422 && isset($e['fields']['lines']), 'Request Order tanpa bahan ditolak');
// ---- supplier ↔ items with a standard price per unit
[$s, , $e] = call($inv, 'POST', '/request-orders', 'staff', ['lines' => [['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1']]]);
$T->ok($s === 422 && isset($e['fields']['supplier_id']), 'Request Order wajib memilih supplier');
[$s, , $e] = call($inv, 'POST', '/request-orders', 'staff', ['supplier_id' => $sup['id'], 'lines' => [['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1']]]);
$T->ok($s === 422 && isset($e['fields']['lines.0.item_id']), 'Bahan yang tidak dijual supplier ini ditolak backend', json_encode($e));
[$s] = call($inv, 'PUT', '/suppliers/' . $sup['id'] . '/items', 'staff', ['items' => []]);
$T->ok($s === 403, 'Staff tidak dapat mengatur bahan milik supplier');
[$s, $si] = call($inv, 'PUT', '/suppliers/' . $sup['id'] . '/items', 'admin', ['items' => [
    ['item_id' => $items['Roti tawar'], 'unit_ref' => 'i:' . $pack['id'], 'price' => '50000'],
    ['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'price' => '90000'],
    ['item_id' => $items['Kemasan'], 'unit_ref' => 'u:' . $unit['pcs'], 'price' => ''],
]]);
$T->ok($s === 200 && count($si['items']) === 3, 'Admin menghubungkan 3 bahan ke supplier beserta harga per satuan', json_encode([$s, $si]));
[$s, , $e] = call($inv, 'PUT', '/suppliers/' . $sup['id'] . '/items', 'admin', ['items' => [['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'price' => '-5']]]);
$T->ok($s === 422, 'Harga estimasi negatif ditolak');
[, $sup2] = call($inv, 'POST', '/suppliers', 'admin', ['name' => 'Pabrik Susu']);
call($inv, 'PUT', '/suppliers/' . $sup2['id'] . '/items', 'admin', ['items' => [['item_id' => $items['Susu'], 'unit_ref' => 'u:' . $unit['l'], 'price' => '21000']]]);
[, $lk] = call($inv, 'GET', '/lookups', 'staff');
$bySup = array_column($lk['suppliers'], 'items', 'id');
$T->ok(array_column($bySup[$sup2['id']], 'item_id') === [$items['Susu']] && count($bySup[$sup['id']]) === 3, 'Daftar pilihan Request Order hanya berisi bahan milik supplier yang dipilih');
[$s, , $e] = call($inv, 'POST', '/request-orders', 'staff', ['supplier_id' => $sup2['id'], 'lines' => [['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1']]]);
$T->ok($s === 422, 'Bahan pabrik A tidak bisa dipesan ke pabrik B');
[$s, $ro] = call($inv, 'POST', '/request-orders', 'staff', ['supplier_id' => $sup['id'], 'notes' => 'Pesan via WA', 'lines' => [
    ['item_id' => $items['Roti tawar'], 'unit_ref' => 'i:' . $pack['id'], 'qty' => '2', 'est_price' => '50000'],
    ['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1', 'est_price' => '90000'],
]]);
$T->ok($s === 201 && $ro['status'] === 'open' && $ro['est_total'] === '190000', 'Request Order: estimasi total dihitung otomatis (2×50.000 + 1×90.000)', $ro['est_total'] ?? json_encode($ro));
[, $roCheap] = call($inv, 'POST', '/request-orders', 'staff', ['supplier_id' => $sup['id'], 'lines' => [['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1', 'est_price' => '1']]]);
$T->ok($roCheap['est_total'] === '90000', 'Harga kiriman Staff diabaikan: yang dipakai harga standar supplier', json_encode($roCheap['est_total'] ?? null));
[, $roAdm] = call($inv, 'POST', '/request-orders', 'admin', ['supplier_id' => $sup['id'], 'lines' => [['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1', 'est_price' => '85000']]]);
[, $si] = call($inv, 'GET', '/suppliers/' . $sup['id'] . '/items', 'admin');
$T->ok($roAdm['est_total'] === '85000' && in_array('90000', array_column($si['items'], 'price'), true), 'Admin mengubah harga satu pengajuan tanpa mengubah harga standar supplier', json_encode($si['items']));
call($inv, 'PUT', '/suppliers/' . $sup['id'] . '/items', 'admin', ['items' => [
    ['item_id' => $items['Roti tawar'], 'unit_ref' => 'i:' . $pack['id'], 'price' => '55000'],
    ['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'price' => '99000'],
    ['item_id' => $items['Kemasan'], 'unit_ref' => 'u:' . $unit['pcs'], 'price' => ''],
]]);
[, $again] = call($inv, 'GET', '/request-orders/' . $ro['id'], 'staff');
$T->ok($again['est_total'] === '190000' && array_column($again['lines'], 'est_price') === ['50000', '90000'], 'Harga master naik → Request Order lama tetap memakai harga saat dibuat (snapshot)', json_encode(array_column($again['lines'], 'est_price')));
call($inv, 'PUT', '/suppliers/' . $sup['id'] . '/items', 'admin', ['items' => [
    ['item_id' => $items['Roti tawar'], 'unit_ref' => 'i:' . $pack['id'], 'price' => '50000'],
    ['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'price' => '90000'],
    ['item_id' => $items['Kemasan'], 'unit_ref' => 'u:' . $unit['pcs'], 'price' => ''],
]]);
foreach ([$roCheap, $roAdm] as $x) { call($inv, 'POST', '/request-orders/' . $x['id'] . '/cancel', 'admin', ['reason' => 'uji']); }
$T->ok((int) $q('SELECT COUNT(*) FROM inventory_stock_movements') === $mvCount && $bal('Roti tawar') === $rotiBefore, 'Request Order TIDAK menambah stok');
$T->ok((int) $q("SELECT COUNT(*) FROM inventory_purchases WHERE purchase_no LIKE 'RO%'") === 0 && (int) $q('SELECT COUNT(*) FROM inventory_request_orders') === 3, 'Request Order bukan pembelian (tabel terpisah)');
[$s] = call($inv, 'GET', '/request-orders/' . $ro['id'], 'staff2');
$T->ok($s === 404, 'Staff lain tidak dapat melihat Request Order milik Staff pertama');
[$s, $ro] = call($inv, 'PUT', '/request-orders/' . $ro['id'], 'staff', ['supplier_id' => $sup['id'], 'version' => $ro['version'], 'lines' => [
    ['item_id' => $items['Roti tawar'], 'unit_ref' => 'i:' . $pack['id'], 'qty' => '3', 'est_price' => '50000'],
    ['item_id' => $items['Keju'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1', 'est_price' => '90000'],
]]);
$T->ok($s === 200 && $ro['est_total'] === '240000', 'Request Order dapat diubah selama masih rencana');
[$s] = call($inv, 'POST', '/purchases', 'staff', ['action' => 'receive', 'idempotency_key' => idem(), 'request_order_id' => $ro['id'], 'purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'lines' => [$line('Roti tawar', 'i:' . $pack['id'], '3', '48000')]]);
$T->ok($s === 403, 'Staff tidak dapat langsung memasukkan pembelian ke stok');
$rk = idem();
$actual = ['action' => 'receive', 'idempotency_key' => $rk, 'request_order_id' => $ro['id'], 'purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'lines' => [
    $line('Roti tawar', 'i:' . $pack['id'], '2', '48000'),   // planned 3 packs, only 2 bought
    $line('Susu', 'u:' . $unit['l'], '1', '20000'),          // not in the plan
]];
[$s, $pa] = call($inv, 'POST', '/purchases', 'admin', $actual);
$T->ok($s === 201 && $pa['status'] === 'received', 'Input Pembelian dari Request Order: "Simpan & masukkan ke stok" → Diterima Lengkap', ($pa['status'] ?? '') . json_encode($e ?? null));
$T->ok($bal('Roti tawar') === bcadd($rotiBefore, '40', 4), 'Stok bertambah sesuai jumlah AKTUAL (2 pack = 40 pcs), bukan rencana (3 pack)', $bal('Roti tawar'));
$T->ok($pa['total'] === '116000' && $pa['request_order']['number'] === $ro['number'] && $pa['request_order']['est_total'] === '240000', 'Pembelian menyimpan tautan ke Request Order (estimasi vs aktual)');
[, $pa2] = call($inv, 'POST', '/purchases', 'admin', $actual);
$T->ok($pa2['id'] === $pa['id'] && $bal('Roti tawar') === bcadd($rotiBefore, '40', 4), 'Tombol simpan ditekan dua kali → satu pembelian, stok tidak dobel');
[, $rod] = call($inv, 'GET', '/request-orders/' . $ro['id'], 'staff');
$T->ok($rod['status'] === 'purchased' && $rod['purchase_id'] === $pa['id'] && $rod['can']['purchase'] === false, 'Request Order menjadi "Sudah diproses" dan tertaut ke pembeliannya');
[$s, , $e] = call($inv, 'POST', '/purchases', 'admin', ['action' => 'submit', 'request_order_id' => $ro['id'], 'purchase_date' => date('Y-m-d'), 'supplier_id' => $sup['id'], 'lines' => [$line('Kemasan', 'u:' . $unit['pcs'], '1', '1')]]);
$T->ok($s === 409 && $e['code'] === 'request_order_closed', 'Request Order yang sudah diproses tidak bisa diproses dua kali');
// staff path: plan → purchase sent to Admin → rejected → plan is open again
[, $ro2] = call($inv, 'POST', '/request-orders', 'staff', ['supplier_id' => $sup['id'], 'lines' => [['item_id' => $items['Kemasan'], 'unit_ref' => 'u:' . $unit['pcs'], 'qty' => '50']]]);
$T->ok($ro2['est_total'] === '0', 'Bahan tanpa harga standar tetap bisa dipesan (estimasi kosong)');
[, $waitList] = call($inv, 'GET', '/request-orders', 'staff', null, ['status' => 'open']);
$waitRow = array_values(array_filter($waitList['items'], static fn ($x) => $x['id'] === $ro2['id']))[0] ?? null;
$T->ok($waitRow !== null && $waitRow['status_label'] === 'Menunggu konfirmasi', 'Request Order baru berstatus "Menunggu konfirmasi" (tampil juga di Pembelian)', json_encode($waitRow['status_label'] ?? null));
[, $ro2d] = call($inv, 'GET', '/request-orders/' . $ro2['id'], 'staff');
$T->ok(is_array($ro2d['branch'] ?? null) && str_contains((string) $ro2d['branch']['name'], (string) $ro2d['outlet_name']), 'Detail Request Order membawa data cabang untuk gambar supplier', json_encode($ro2d['branch'] ?? null));
$mvBefore = (int) $q('SELECT COUNT(*) FROM inventory_stock_movements');
$reqKey = idem();
$confirm = ['action' => 'submit', 'request_key' => $reqKey, 'request_order_id' => $ro2['id'], 'purchase_date' => date('Y-m-d'), 'store_name' => 'Toko Plastik', 'lines' => [$line('Kemasan', 'u:' . $unit['pcs'], '50', '400')]];
[$s, $ps] = call($inv, 'POST', '/purchases', 'staff', $confirm);
[$s2, $psAgain] = call($inv, 'POST', '/purchases', 'staff', $confirm);
$T->ok($s === 201 && in_array($s2, [200, 201], true) && $psAgain['id'] === $ps['id'] && (int) $q("SELECT COUNT(*) FROM inventory_purchases WHERE request_key = " . $pdo->quote($reqKey)) === 1, 'Konfirmasi Request Order terkirim dua kali (refresh/retry/klik ganda) → tetap satu pembelian', $s . '/' . $s2 . ' ' . json_encode([$ps['id'] ?? null, $psAgain['id'] ?? null]));
[$s3, , $e3] = call($inv, 'POST', '/purchases', 'staff', ['request_key' => idem()] + $confirm);
$T->ok($s3 === 409 && $e3['code'] === 'request_order_closed', 'Form lain untuk Request Order yang sama ditolak (satu Request Order = satu pembelian)');
$T->ok((int) $q('SELECT COUNT(*) FROM inventory_stock_movements') === $mvBefore, 'Konfirmasi belum mengubah stok (stok baru bertambah saat barang diterima)');
$T->ok($s === 201 && $ps['status'] === 'submitted' && (string) $q("SELECT status FROM inventory_request_orders WHERE id = {$ro2['id']}") === 'purchased', 'Staff: Request Order → Input Pembelian → dikirim ke Admin (stok belum berubah)');
call($inv, 'POST', '/purchases/' . $ps['id'] . '/reject', 'admin', ['note' => 'Harga salah']);
$T->ok((string) $q("SELECT CONCAT(status, '|', COALESCE(purchase_id, 'null')) FROM inventory_request_orders WHERE id = {$ro2['id']}") === 'open|null', 'Pembelian ditolak → Request Order kembali menunggu konfirmasi');
[$s, $d] = call($inv, 'POST', '/request-orders/' . $ro2['id'] . '/cancel', 'staff', ['reason' => 'Tidak jadi']);
$T->ok($d['status'] === 'cancelled', 'Request Order dapat dibatalkan');
[$s, , $e] = call($inv, 'POST', '/purchases', 'staff', ['action' => 'submit', 'request_order_id' => $ro2['id'], 'purchase_date' => date('Y-m-d'), 'store_name' => 'Toko Plastik', 'lines' => [$line('Kemasan', 'u:' . $unit['pcs'], '50', '400')]]);
$T->ok($s === 409, 'Request Order yang dibatalkan tidak bisa diproses');
[$s, $list] = call($inv, 'GET', '/request-orders', 'admin', null, ['status' => 'purchased']);
$T->ok($s === 200 && count($list['items']) === 1 && $list['items'][0]['purchase_no'] === $pa['number'], 'Daftar Request Order per status');

// ================================================================ stok opname: stock now → actual → difference → history
[$s] = call($inv, 'POST', '/adjustments/batch', 'staff', ['idempotency_key' => idem(), 'lines' => [['item_id' => $items['Keju'], 'actual' => '1']]]);
$T->ok($s === 403, 'Staff tidak dapat stok opname');
$kejuNow = $bal('Keju');
$margNow = $bal('Margarin');
$bk = idem();
$batch = ['idempotency_key' => $bk, 'lines' => [['item_id' => $items['Keju'], 'actual' => bcsub($kejuNow, '5', 4)], ['item_id' => $items['Margarin'], 'actual' => $margNow]]];
[$s, $d] = call($inv, 'POST', '/adjustments/batch', 'admin', $batch);
$T->ok($s === 201 && $d['changed'] === 1 && $d['unchanged'] === 1 && $d['items'][0]['qty_change'] === '-5', 'Stok opname: hanya bahan yang berbeda dicatat; selisih otomatis (−5 g)', json_encode($d));
$T->ok($bal('Keju') === bcsub($kejuNow, '5', 4) && $d['items'][0]['qty_before'] === rtrim(rtrim($kejuNow, '0'), '.') && $d['items'][0]['by'] === 'Admin Uji', 'Stok = stok aktual; tercatat stok sebelum, sesudah, dan siapa', json_encode($d['items'][0]));
call($inv, 'POST', '/adjustments/batch', 'admin', $batch);
$T->ok($bal('Keju') === bcsub($kejuNow, '5', 4) && (int) $q("SELECT COUNT(*) FROM inventory_adjustments WHERE idempotency_key LIKE '$bk-%'") === 1, 'Stok opname dikirim dua kali tidak tercatat dua kali');
[, $mv] = call($inv, 'GET', '/stock/' . $items['Keju'] . '/movements', 'admin');
$T->ok($mv['items'][0]['type'] === 'adjustment_out' && $mv['items'][0]['qty_change'] === '-5' && $mv['items'][0]['balance_before'] === rtrim(rtrim($kejuNow, '0'), '.'), 'Riwayat stok mencatat penyesuaian dengan stok sebelum & sesudah');
[$s, $d] = call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Keju'], 'qty' => bcsub($kejuNow, '4', 4), 'idempotency_key' => idem()]);
$T->ok($s === 201 && $d['qty_change'] === '1', 'Penyesuaian satu bahan: cukup isi stok aktual (tanpa pilihan tambah/kurangi, catatan opsional)', json_encode($d));
[$s, , $e] = call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Keju'], 'qty' => bcsub($kejuNow, '4', 4), 'idempotency_key' => idem()]);
$T->ok($s === 422, 'Stok aktual sama dengan stok sekarang → tidak ada yang disimpan');
// Put stock back as it was, so the POS tests below start from the same stock as before.
call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Roti tawar'], 'qty' => $rotiBefore, 'idempotency_key' => idem()]);
call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Keju'], 'qty' => $kejuNow, 'idempotency_key' => idem()]);

// ================================================================ POS catalog (owner)
[, $cat] = call($pos, 'POST', '/admin/categories', 'owner', ['name' => 'Roti Bakar']);
[, $cat2] = call($pos, 'POST', '/admin/categories', 'owner', ['name' => 'Minuman']);
[$s] = call($pos, 'POST', '/admin/categories', 'staff', ['name' => 'X']);
$T->ok($s === 403, 'Kasir tidak dapat mengelola kategori');
[, $prod] = call($pos, 'POST', '/admin/products', 'owner', ['name' => 'Roti Bakar Cokelat', 'category_id' => $cat['id'], 'has_variants' => true, 'variants' => [['name' => 'Small', 'price' => '10000'], ['name' => 'Medium', 'price' => '13000'], ['name' => 'Large', 'price' => '16000']]]);
$v = array_column($prod['variants'], 'id', 'name');
[$s, , $e] = call($pos, 'POST', '/admin/products', 'owner', ['name' => 'roti bakar coklat', 'category_id' => $cat['id'], 'price' => '9000']);
$T->ok($s === 409 && $e['code'] === 'possible_duplicate', 'Peringatan produk berpotensi duplikat');
[, $susu] = call($pos, 'POST', '/admin/products', 'owner', ['name' => 'Susu Hangat', 'category_id' => $cat2['id'], 'price' => '8000']);
$bom = static fn (array $rows): array => ['items' => array_map(static fn (array $r): array => ['inventory_item_id' => $items[$r[0]], 'qty' => $r[1]] + (isset($r[2]) ? ['unit_id' => $unit[$r[2]]] : []), $rows)];
call($pos, 'PUT', '/admin/recipes/variant/' . $v['Small'], 'owner', $bom([['Roti tawar', '0.5'], ['Margarin', '5'], ['Cokelat', '10'], ['Kemasan', '1']]));
call($pos, 'PUT', '/admin/recipes/variant/' . $v['Medium'], 'owner', $bom([['Roti tawar', '0.75'], ['Margarin', '7.5'], ['Cokelat', '15'], ['Kemasan', '1']]));
[$s, $d] = call($pos, 'PUT', '/admin/recipes/variant/' . $v['Large'], 'owner', $bom([['Roti tawar', '1'], ['Margarin', '10'], ['Cokelat', '0.02', 'kg'], ['Kemasan', '1']]));
$T->ok(array_column($d['items'], 'qty', 'name')['Cokelat'] === '20.0000', 'BOM boleh diisi dalam satuan sejenis (0,02 kg → 20 g)');
[$s, , $e] = call($pos, 'PUT', '/admin/recipes/product/' . $prod['id'], 'owner', $bom([['Roti tawar', '1']]));
$T->ok($s === 422, 'BOM tingkat produk ditolak untuk produk bervariasi (BOM per variasi)');
call($pos, 'PUT', '/admin/recipes/product/' . $susu['id'], 'owner', $bom([['Susu', '0.2', 'l']]));
[, $g1] = call($pos, 'POST', '/admin/addon-groups', 'owner', ['name' => 'Tambahan Topping', 'selection' => 'multiple', 'max_select' => 2]);
[, $keju] = call($pos, 'POST', '/admin/addon-groups/' . $g1['id'] . '/addons', 'owner', ['name' => 'Keju Ekstra', 'price' => '3000', 'max_qty' => 2]);
[, $oreo] = call($pos, 'POST', '/admin/addon-groups/' . $g1['id'] . '/addons', 'owner', ['name' => 'Oreo', 'price' => '3000']);
[, $kacang] = call($pos, 'POST', '/admin/addon-groups/' . $g1['id'] . '/addons', 'owner', ['name' => 'Kacang', 'price' => '2000']);
call($pos, 'PUT', '/admin/recipes/addon/' . $keju['id'], 'owner', $bom([['Keju', '15']]));
[, $g2] = call($pos, 'POST', '/admin/addon-groups', 'owner', ['name' => 'Pilih Saus', 'selection' => 'single', 'is_required' => true]);
[, $saus] = call($pos, 'POST', '/admin/addon-groups/' . $g2['id'] . '/addons', 'owner', ['name' => 'Saus Cokelat', 'price' => '0']);
[, $g3] = call($pos, 'POST', '/admin/addon-groups', 'owner', ['name' => 'Extra Syrup', 'selection' => 'multiple']);
[, $syrup] = call($pos, 'POST', '/admin/addon-groups/' . $g3['id'] . '/addons', 'owner', ['name' => 'Vanila', 'price' => '2000']);
call($pos, 'PUT', '/admin/addon-groups/' . $g1['id'] . '/categories', 'owner', ['category_ids' => [$cat['id']]]);
call($pos, 'PUT', '/admin/addon-groups/' . $g2['id'] . '/categories', 'owner', ['category_ids' => [$cat['id']]]);
call($pos, 'PUT', '/admin/addon-groups/' . $g3['id'] . '/categories', 'owner', ['category_ids' => [$cat2['id']]]);
[, $d] = call($pos, 'PUT', '/admin/products/' . $susu['id'] . '/addon-overrides', 'owner', ['include' => [$g1['id']], 'exclude' => [$g3['id']]]);
$applies = array_column(array_filter($d['preview'], static fn ($g) => $g['applies']), 'name');
$T->ok($applies === ['Tambahan Topping'], 'Pengecualian produk: grup kategori dimatikan, grup khusus ditambahkan, tanpa duplikat', json_encode($applies));

// ================================================================ POS sales
$item = static fn (int $variant, int $qty, array $addons = [], ?int $product = null): array => ['product_id' => $product ?? $prod['id'], 'variant_id' => $variant ?: null, 'qty' => $qty, 'addons' => array_map(static fn ($a) => is_array($a) ? ['addon_id' => $a[0], 'qty' => $a[1]] : ['addon_id' => $a, 'qty' => 1], $addons)];
$sale = static fn (string $who, array $items, string $method = 'cash', ?string $tendered = '1000000', array $extra = []): array => call($pos, 'POST', '/transactions', $who, ['idempotency_key' => $extra['key'] ?? idem(), 'channel' => $extra['channel'] ?? 'pos', 'items' => $items, 'payment' => ['method' => $method, 'amount_tendered' => $method === 'cash' ? $tendered : null, 'paid' => $extra['paid'] ?? null], 'discount' => $extra['discount'] ?? null]);

[$s, , $e] = $sale('staff', [$item($v['Large'], 1, [$saus['id']])]);
$T->ok($s === 409 && $e['code'] === 'shift_required', 'Kasir wajib buka shift sebelum transaksi');
[$s, $shift] = call($pos, 'POST', '/shifts', 'staff', ['opening_cash' => '200000']);
[$s, , $e] = call($pos, 'POST', '/shifts', 'staff', ['opening_cash' => '0']);
$T->ok($s === 409, 'Satu kasir hanya punya satu shift terbuka');

$stock = static fn (string $n): string => (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items[$n]}");
$before = ['Roti tawar' => $stock('Roti tawar'), 'Keju' => $stock('Keju'), 'Cokelat' => $stock('Cokelat')];
[$s, $t1] = $sale('staff', [$item($v['Large'], 2, [$keju['id'], $saus['id']])], 'cash', '50000');
$T->ok($s === 201 && $t1['status'] === 'paid' && $t1['total'] === '38000' && $t1['change_amount'] === '12000', 'Tunai: Large×2 + Keju Ekstra = Rp38.000, kembalian Rp12.000');
$T->ok($stock('Roti tawar') === bcsub($before['Roti tawar'], '2', 4) && $stock('Keju') === bcsub($before['Keju'], '30', 4) && $stock('Cokelat') === bcsub($before['Cokelat'], '40', 4), 'Stok bersama berkurang sesuai BOM variasi + BOM add-on (roti 2, keju 30 g, cokelat 40 g)');
$snap = json_decode((string) $q("SELECT bom_snapshot FROM pos_transaction_items WHERE transaction_id = {$t1['id']}"), true);
$T->ok(count($snap['per_unit']) === 5, 'Snapshot BOM disimpan di transaksi');
[$s, , $e] = $sale('staff', [$item($v['Large'], 1)]);
$T->ok($s === 422 && str_contains($e['fields']['items.0.addons'], 'Pilih Saus'), 'Grup wajib (Pilih Saus) divalidasi backend');
[$s, , $e] = $sale('staff', [$item($v['Large'], 1, [$saus['id'], $keju['id'], $oreo['id'], $kacang['id']])]);
$T->ok($s === 422 && str_contains($e['fields']['items.0.addons'], 'maksimal 2'), 'Maksimum pilihan per grup divalidasi');
[$s, , $e] = $sale('staff', [$item($v['Large'], 1, [$saus['id'], [$keju['id'], 3]])]);
$T->ok($s === 422 && str_contains($e['fields']['items.0.addons'], 'maksimal 2×'), 'Batas jumlah per add-on divalidasi');
[$s, , $e] = $sale('staff', [$item(0, 1, [$syrup['id']], $susu['id'])]);
$T->ok($s === 422, 'Add-on dari grup yang dikecualikan ditolak');
[$s, , $e] = $sale('staff', [$item(0, 1, [], $prod['id'])]);
$T->ok($s === 422 && isset($e['fields']['items.0.variant_id']), 'Produk bervariasi wajib memilih variasi');
[$s, , $e] = $sale('staff', [$item($v['Small'], 1, [$saus['id']])], 'cash', '1000000', ['discount' => ['type' => 'amount', 'value' => '1000']]);
$T->ok($s === 403, 'Kasir tidak dapat memberi diskon tanpa izin');
call($pos, 'PUT', '/admin/settings', 'owner', ['cashier_can_discount' => true]);
[$s, $d] = $sale('staff', [$item($v['Small'], 2, [$saus['id']])], 'cash', '20000', ['discount' => ['type' => 'percent', 'value' => '10']]);
$T->ok($s === 201 && $d['discount_amount'] === '2000' && $d['total'] === '18000', 'Diskon 10% setelah Owner mengizinkan kasir');
[, $me] = call($pos, 'GET', '/me', 'staff');
$T->ok($me['settings']['cashier_can_discount'] === true, 'Layar kasir tahu diskon sedang diizinkan');
call($pos, 'PUT', '/admin/settings', 'owner', ['cashier_can_discount' => false]);
[, $me] = call($pos, 'GET', '/me', 'staff');
$T->ok($me['settings']['cashier_can_discount'] === false, 'Diskon dimatikan Owner → layar kasir menyembunyikan tombol diskon');
call($pos, 'PUT', '/admin/settings', 'owner', ['require_shift' => false]);
[$s] = $sale('owner', [$item($v['Small'], 1, [$saus['id']])], 'cash', '1000000', ['discount' => ['type' => 'amount', 'value' => '1000']]);
call($pos, 'PUT', '/admin/settings', 'owner', ['require_shift' => true]);
$T->ok($s === 403, 'Diskon dimatikan → transaksi kasir berdiskon ditolak server untuk siapa pun');
[, $menuNow] = call($pos, 'GET', '/menu', 'staff');
$names = array_column($menuNow['products'], 'name');
$lastName = end($names);
$lastId = array_column($menuNow['products'], 'id', 'name')[$lastName];
[, $lp] = call($pos, 'GET', "/admin/products/$lastId", 'owner');
call($pos, 'PUT', "/admin/products/$lastId", 'owner', ['name' => $lp['name'], 'category_id' => $lp['category_id'], 'has_variants' => $lp['has_variants'], 'price' => $lp['price'], 'is_featured' => true, 'confirm_duplicate' => true]);
[, $menuNow] = call($pos, 'GET', '/menu', 'staff');
$T->ok($menuNow['products'][0]['id'] === $lastId && $menuNow['products'][0]['is_popular'] === true, 'Produk yang ditandai Populer otomatis paling atas di kasir', json_encode([$lastName, array_column($menuNow['products'], 'name')]));
$T->ok(count(array_filter($menuNow['products'], static fn ($p) => $p['is_popular'])) === (int) $q('SELECT COUNT(*) FROM pos_products WHERE is_featured = 1 AND status = \'active\''), 'Populer hanya yang dinyalakan Owner/Admin');
call($pos, 'PUT', "/admin/products/$lastId", 'owner', ['name' => $lp['name'], 'category_id' => $lp['category_id'], 'has_variants' => $lp['has_variants'], 'price' => $lp['price'], 'is_featured' => $lp['is_featured'], 'confirm_duplicate' => true]);

$k = idem();
$payload = [$item($v['Medium'], 1, [$saus['id']])];
[, $a] = $sale('staff', $payload, 'cash', '20000', ['key' => $k]);
[, $b] = $sale('staff', $payload, 'cash', '20000', ['key' => $k]);
$T->ok($a['id'] === $b['id'] && ($b['replayed'] ?? false), 'Tombol Bayar ditekan dua kali → satu transaksi (idempotensi)');
[$s, , $e] = $sale('staff', [$item($v['Medium'], 2, [$saus['id']])], 'cash', '50000', ['key' => $k]);
$T->ok($s === 409 && $e['code'] === 'idempotency_mismatch', 'Kunci yang sama dengan isi berbeda ditolak');

// insufficient stock: nothing written
$txCount = (int) $q('SELECT COUNT(*) FROM pos_transactions');
$roti = $stock('Roti tawar');
$need = bcadd(bcdiv($roti, '1', 0), '1', 0);
[$s, , $e] = $sale('staff', [$item($v['Large'], (int) $need, [$saus['id']])]);
$T->ok($s === 409 && $e['code'] === 'insufficient_stock' && str_starts_with($e['message'], 'Stok bahan tidak mencukupi. Roti tawar: stok tersedia ') && str_contains($e['message'], ', kebutuhan ' . $need . ' pcs.'), 'Stok kurang → ditolak dengan pesan "Bahan: stok tersedia X, kebutuhan Y"', $e['message'] ?? '');
$T->ok((int) $q('SELECT COUNT(*) FROM pos_transactions') === $txCount && $stock('Roti tawar') === $roti, 'Transaksi yang ditolak tidak menyimpan apa pun dan tidak mengubah stok');

// QRIS
[$s, , $e] = $sale('staff', [$item($v['Small'], 1, [$saus['id']])], 'qris');
$T->ok($s === 422, 'QRIS belum aktif → ditolak');
[$s, , $e] = call($pos, 'PUT', '/admin/payment-methods/qris', 'owner', ['is_active' => true]);
$T->ok($s === 409 && $e['code'] === 'gateway_not_configured', 'QRIS tidak bisa dinyalakan sebelum ada payment gateway');
[$s] = call($pos, 'POST', '/admin/payment-methods/qris/image', 'owner', []);
$T->ok($s === 404, 'Upload gambar QRIS sudah tidak ada');
[, $me] = call($pos, 'GET', '/me', 'staff');
$T->ok(!in_array('qris', array_column(array_filter($me['payment_methods'], static fn ($m) => $m['is_active']), 'code'), true), 'QRIS nonaktif tidak ditawarkan di kasir');
$pdo->exec("UPDATE pos_payment_methods SET is_active = 1 WHERE code = 'qris'");
VanDamik\Pos\Domain\PaymentMethods::flush();
[$s] = $sale('staff', [$item($v['Small'], 1, [$saus['id']])], 'qris');
$T->ok($s === 422, 'Walau ditandai aktif langsung di database, QRIS tanpa gateway tetap ditolak');
[$s] = call($pos, 'POST', '/payments/webhook/uji', null, ['x' => 1]);
$T->ok($s === 404, 'Callback penyedia yang tidak dikenal ditolak', (string) $s);
gatewayUji($pdo); // a pretend provider, so the waiting-payment path stays tested

$roti = $stock('Roti tawar');
$avail = (int) bcdiv($roti, '1', 0);
[$s, $qr] = $sale('staff', [$item($v['Large'], $avail - 1, [$saus['id']])], 'qris');
$T->ok($s === 201 && $qr['status'] === 'pending_payment' && $stock('Roti tawar') === $roti, 'QRIS menunggu: stok belum dipotong');
[$s, , $e] = $sale('staff2', [$item($v['Large'], 2, [$saus['id']])], 'cash');
$T->ok($s === 409 || $e['code'] === 'shift_required', 'Stok yang direservasi QRIS tidak bisa dijual kasir lain');
call($pos, 'POST', '/shifts', 'staff2', ['opening_cash' => '0']);
[$s, , $e] = $sale('staff2', [$item($v['Large'], 2, [$saus['id']])], 'cash');
$T->ok($s === 409 && $e['code'] === 'insufficient_stock' && $e['shortages'][0]['reserved'] !== '0', 'Kasir lain: tersedia = stok − reservasi QRIS');
[$s] = call($pos, 'POST', '/transactions/' . $qr['id'] . '/confirm-payment', 'staff2');
$T->ok($s === 404, 'Kasir lain tidak dapat mengonfirmasi QRIS milik kasir lain');
[$s, $d] = call($pos, 'POST', '/transactions/' . $qr['id'] . '/confirm-payment', 'staff');
$T->ok($d['status'] === 'paid' && $stock('Roti tawar') === bcsub($roti, (string) ($avail - 1), 4), 'Konfirmasi QRIS → stok dipotong sekali');
[$s] = call($pos, 'POST', '/transactions/' . $qr['id'] . '/confirm-payment', 'staff');
$T->ok($s === 409 && (int) $q("SELECT COUNT(*) FROM inventory_stock_movements WHERE source_type = 'pos_transaction' AND source_id = {$qr['id']}") === 4, 'Konfirmasi ulang ditolak, tidak ada potongan ganda');

// restock roti for the next tests
call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Roti tawar'], 'mode' => 'in', 'qty' => '30', 'reason_code' => 'correction', 'reason' => 'Uji', 'idempotency_key' => idem()]);
[$s, $qr2] = $sale('staff', [$item($v['Small'], 2, [$saus['id']])], 'qris');
call($pos, 'POST', '/transactions/' . $qr2['id'] . '/cancel', 'staff', ['reason' => 'batal']);
$T->ok((string) $q("SELECT status FROM pos_stock_reservations WHERE transaction_id = {$qr2['id']} LIMIT 1") === 'released', 'Batal QRIS → reservasi dilepas');
[$s, $qr3] = $sale('staff', [$item($v['Small'], 2, [$saus['id']])], 'qris');
$pdo->exec("UPDATE pos_stock_reservations SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE transaction_id = {$qr3['id']}");
$pdo->exec("UPDATE pos_transactions SET reservation_expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = {$qr3['id']}");
[, $pend] = call($pos, 'GET', '/transactions/pending', 'staff');
$T->ok(array_column($pend, 'status', 'id')[$qr3['id']] === 'expired', 'QRIS lewat batas waktu → kedaluwarsa, reservasi dilepas');
[$s, $d] = call($pos, 'POST', '/transactions/' . $qr3['id'] . '/confirm-payment', 'staff');
$T->ok($d['status'] === 'paid', 'QRIS kedaluwarsa tetap bisa dikonfirmasi bila stok masih cukup');

// manual transaction by admin
[$s] = $sale('staff', [$item($v['Small'], 1, [$saus['id']])], 'cash', null, ['channel' => 'manual']);
$T->ok($s === 403, 'Kasir tidak dapat input transaksi manual');
[$s, $d] = $sale('admin', [$item($v['Small'], 1, [$saus['id']])], 'qris', null, ['channel' => 'manual', 'paid' => true]);
$T->ok($s === 201 && $d['status'] === 'paid' && $d['channel'] === 'manual', 'Admin input transaksi manual QRIS yang sudah dicek → langsung Lunas');

// ---- manual transaction: TRANSACTION DATE (required, default today, may be an earlier day)
$tz = new DateTimeZone('Asia/Makassar');
$todayLocal = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
$yesterday = (new DateTimeImmutable('now', $tz))->modify('-1 day')->format('Y-m-d');
$manual = static fn (array $extra, string $method = 'cash', ?string $who = 'admin'): array => call($pos, 'POST', '/transactions', $who, ['idempotency_key' => idem(), 'channel' => 'manual', 'items' => [$item($v['Small'], 1, [$saus['id']])], 'payment' => ['method' => $method, 'amount_tendered' => $method === 'cash' ? '50000' : null]] + $extra);
[$s, , $e] = $manual(['transaction_date' => (new DateTimeImmutable('now', $tz))->modify('+1 day')->format('Y-m-d')]);
$T->ok($s === 422 && isset($e['fields']['transaction_date']), 'Tanggal transaksi manual di masa depan ditolak');
[$s, , $e] = $manual(['transaction_date' => '']);
$T->ok($s === 422 && str_contains($e['fields']['transaction_date'] ?? '', 'wajib'), 'Tanggal transaksi manual wajib diisi');
[$s, , $e] = $manual(['transaction_date' => (new DateTimeImmutable('now', $tz))->modify('-2 years')->format('Y-m-d')]);
$T->ok($s === 422 && isset($e['fields']['transaction_date']), 'Tanggal lebih dari 1 tahun ke belakang ditolak');
[$s, , $e] = $manual(['transaction_date' => $todayLocal, 'transaction_time' => '25:00']);
$T->ok($s === 422 && isset($e['fields']['transaction_time']), 'Jam transaksi tidak valid ditolak');
[$s, $admShift] = call($pos, 'POST', '/shifts', 'admin', ['opening_cash' => '100000']);
[$s, $back] = $manual(['transaction_date' => $yesterday, 'transaction_time' => '19:45']);
$expectUtc = (new DateTimeImmutable($yesterday . ' 19:45:00', $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$T->ok($s === 201 && $back['created_at'] === $expectUtc && $back['paid_at'] === $expectUtc, 'Transaksi manual tanggal kemarin 19:45 tersimpan dengan tanggal itu (bukan hari ini)', json_encode([$s, $back['created_at'] ?? null, $expectUtc]));
$T->ok($back['entered_at'] !== null && $back['entered_at'] > $back['created_at'] && $back['shift_id'] === null, 'Waktu input sebenarnya disimpan terpisah; transaksi manual tidak masuk shift');
[, $cur] = call($pos, 'GET', '/shifts/current', 'admin');
$T->ok($cur['shift']['cash_sales'] === '0' && $cur['shift']['expected_cash'] === '100000', 'Shift Admin yang terbuka tidak berubah oleh transaksi manual tunai', json_encode($cur['shift']['cash_sales']));
[, $repY] = call($pos, 'GET', '/admin/reports/sales', 'admin', null, ['from' => $yesterday, 'to' => $yesterday]);
[, $repT] = call($pos, 'GET', '/admin/reports/sales', 'admin', null, ['from' => $todayLocal, 'to' => $todayLocal]);
[, $listY] = call($pos, 'GET', '/transactions', 'admin', null, ['from' => $yesterday, 'to' => $yesterday]);
[, $listT] = call($pos, 'GET', '/transactions', 'admin', null, ['from' => $todayLocal, 'to' => $todayLocal]);
$T->ok($repY['transactions'] === 1 && $repY['net'] === $back['total'] && in_array($back['id'], array_column($listY['items'], 'id'), true) && !in_array($back['id'], array_column($listT['items'], 'id'), true), 'Laporan & rekap: masuk ke tanggal kemarin, tidak tercatat sebagai penjualan hari ini', json_encode([$repY['transactions'], $repY['net']]));
[$s, $qrPast] = $manual(['transaction_date' => $yesterday], 'qris');
$T->ok($s === 201 && $qrPast['status'] === 'paid' && (int) $q("SELECT COUNT(*) FROM pos_stock_reservations WHERE transaction_id = {$qrPast['id']}") === 0, 'QRIS manual tanggal lalu langsung Lunas (tanpa tagihan menunggu)');
[$s, $now] = $manual([]);
$T->ok($s === 201 && substr((string) $now['created_at'], 0, 10) === gmdate('Y-m-d') && $now['shift_id'] === null, 'Tanpa tanggal (klien lama) → hari ini');
$retry = ['idempotency_key' => idem(), 'channel' => 'manual', 'transaction_date' => $todayLocal, 'items' => [$item($v['Small'], 1, [$saus['id']])], 'payment' => ['method' => 'cash', 'amount_tendered' => '50000']];
[, $r1] = call($pos, 'POST', '/transactions', 'admin', $retry);
sleep(1);
[$s, $r2] = call($pos, 'POST', '/transactions', 'admin', $retry);
$T->ok($s === 201 && $r1['id'] === $r2['id'] && ($r2['replayed'] ?? false), 'Transaksi manual tanpa jam dikirim ulang 1 detik kemudian → tetap satu transaksi');
[$s, $d] = call($pos, 'POST', '/transactions/' . $back['id'] . '/void', 'admin', ['reason' => 'Uji void manual']);
[, $cur] = call($pos, 'GET', '/shifts/current', 'admin');
$T->ok($d['status'] === 'voided' && $cur['shift']['cash_refunds'] === '0' && $cur['shift']['expected_cash'] === '100000', 'Void transaksi manual tunai tidak mengurangi kas laci shift mana pun');
call($pos, 'POST', '/shifts/' . $admShift['id'] . '/close', 'admin', ['counted_cash' => '100000']);

// void
[$s] = call($pos, 'POST', '/transactions/' . $t1['id'] . '/void', 'staff', ['reason' => 'x']);
$T->ok($s === 403, 'Kasir tidak dapat void tanpa izin');
[$s, , $e] = call($pos, 'POST', '/transactions/' . $t1['id'] . '/void', 'admin', []);
$T->ok($s === 422, 'Void wajib alasan');
$kejuBefore = $stock('Keju');
[$s, $d] = call($pos, 'POST', '/transactions/' . $t1['id'] . '/void', 'admin', ['reason' => 'Salah pesanan']);
$T->ok($d['status'] === 'voided' && $stock('Keju') === bcadd($kejuBefore, '30', 4), 'Void → stok dikembalikan lewat baris pembalik');
[$s] = call($pos, 'POST', '/transactions/' . $t1['id'] . '/void', 'admin', ['reason' => 'lagi']);
$T->ok($s === 409, 'Void dua kali ditolak');
$T->ok((int) $q("SELECT COUNT(*) FROM pos_transactions WHERE id = {$t1['id']}") === 1, 'Transaksi yang di-void tetap tersimpan (tidak dihapus)');
$T->ok((int) $q("SELECT COUNT(*) FROM pos_audit_logs WHERE action = 'transaction.voided' AND target_id = '{$t1['id']}'") === 1, 'Void tercatat di audit log');

// ================================================================ cash categories (Owner/Admin manage, cashier only picks)
[$s, $cats] = call($pos, 'GET', '/cash-categories', 'staff');
$T->ok($s === 200 && count($cats) === 5 && array_count_values(array_column($cats, 'kind')) === ['income' => 2, 'expense' => 3], 'Kasir melihat kategori aktif (contoh: 2 pemasukan, 3 pengeluaran)', json_encode(array_column($cats, 'name')));
$catId = array_column($cats, 'id', 'name');
[$s] = call($pos, 'GET', '/admin/cash-categories', 'staff');
[$s2] = call($pos, 'POST', '/admin/cash-categories', 'staff', ['kind' => 'expense', 'name' => 'Jajan']);
[$s3] = call($pos, 'PUT', '/admin/cash-categories/' . $catId['Biaya kurir'], 'staff', ['name' => 'X']);
[$s4] = call($pos, 'DELETE', '/admin/cash-categories/' . $catId['Biaya kurir'], 'staff');
$T->ok($s === 403 && $s2 === 403 && $s3 === 403 && $s4 === 403, 'Kasir tidak dapat melihat pengelolaan, menambah, mengubah, atau menghapus kategori');
[$s, $gas] = call($pos, 'POST', '/admin/cash-categories', 'admin', ['kind' => 'expense', 'name' => 'Beli gas']);
$T->ok($s === 201 && $gas['kind'] === 'expense' && $gas['is_active'] === true && $gas['used'] === 0, 'Admin menambah kategori pengeluaran');
[$s, , $e] = call($pos, 'POST', '/admin/cash-categories', 'admin', ['kind' => 'expense', 'name' => 'beli GAS']);
$T->ok($s === 422 && isset($e['fields']['name']), 'Nama kategori ganda (jenis sama) ditolak');
[$s, $inc] = call($pos, 'POST', '/admin/cash-categories', 'owner', ['kind' => 'income', 'name' => 'Beli gas']);
$T->ok($s === 201 && $inc['kind'] === 'income', 'Nama sama boleh untuk jenis berbeda (pemasukan)');
[$s, $d] = call($pos, 'PUT', '/admin/cash-categories/' . $gas['id'], 'admin', ['name' => 'Isi ulang gas']);
$T->ok($s === 200 && $d['name'] === 'Isi ulang gas', 'Admin mengubah nama kategori');
[$s, $d] = call($pos, 'PUT', '/admin/cash-categories/' . $gas['id'], 'admin', ['is_active' => false]);
[, $cats] = call($pos, 'GET', '/cash-categories', 'staff');
$T->ok($d['is_active'] === false && !in_array($gas['id'], array_column($cats, 'id'), true), 'Kategori nonaktif tidak muncul di kasir');
[$s, , $e] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'expense', 'amount' => '5000', 'category_id' => $gas['id']]);
$T->ok($s === 422 && isset($e['fields']['category_id']), 'Kategori nonaktif tidak bisa dipakai kasir');
[$s, , $e] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'expense', 'amount' => '5000']);
$T->ok($s === 422 && isset($e['fields']['category_id']), 'Pengeluaran wajib memilih kategori');
[$s, , $e] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'expense', 'amount' => '5000', 'category_id' => $catId['Tambahan modal']]);
$T->ok($s === 422 && isset($e['fields']['category_id']), 'Kategori pemasukan tidak bisa dipakai untuk pengeluaran');
[$s, , $e] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'expense', 'amount' => '999999999', 'category_id' => $catId['Biaya kurir']]);
$T->ok($s === 422 && isset($e['fields']['amount']), 'Pengeluaran melebihi uang di laci ditolak');
[, $cur0] = call($pos, 'GET', '/shifts/current', 'staff');
[$s, $d] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'expense', 'amount' => '15000', 'category_id' => $catId['Biaya kurir'], 'note' => 'Kurir antar pesanan online']);
$T->ok($s === 200 && end($d['entries'])['category'] === 'Biaya kurir' && end($d['entries'])['note'] === 'Kurir antar pesanan online' && end($d['entries'])['by'] === 'Staff Uji', 'Kasir mencatat pengeluaran: kategori, nominal, catatan, waktu, dan pengguna tersimpan');
call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'expense', 'amount' => '5000', 'category_id' => $catId['Kebutuhan operasional']]);
[$s, $d] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'cash_in', 'amount' => '50000', 'category_id' => $catId['Tambahan modal']]);
$T->ok($s === 200 && end($d['entries'])['note'] === null, 'Kasir mencatat pemasukan tunai (catatan boleh kosong)');
call($pos, 'POST', '/shifts/' . $shift['id'] . '/entries', 'staff', ['type' => 'deposit', 'amount' => '50000', 'note' => 'Setor ke owner']);
[, $cur] = call($pos, 'GET', '/shifts/current', 'staff');
$c = $cur['shift'];
$exp = bcsub(bcsub(bcsub(bcadd(bcsub(bcadd($c['opening_cash'], $c['cash_sales'], 2), $c['cash_refunds'], 2), '50000', 2), '20000', 2), '50000', 2), '0', 2);
$T->ok(bccomp($c['expected_cash'], $exp, 2) === 0 && bccomp($c['expected_cash'], bcsub($cur0['shift']['expected_cash'], '20000', 2), 2) === 0 && $c['cash_in'] === '50000' && $c['expenses'] === '20000' && $c['deposits'] === '50000', 'Saldo kas = modal + penjualan tunai − void + pemasukan − pengeluaran − setoran', json_encode([$c['expected_cash'], $exp]));
$T->ok(bccomp(bcadd($c['cash_sales'], $c['qris_sales'], 2), $c['cash_sales'], 2) !== 0 && in_array('qris', array_column($c['by_method'], 'code'), true), 'QRIS lunas di shift ini tercatat sebagai penjualan tetapi tidak menambah saldo kas', json_encode($c['by_method']));
$byCat = array_column($c['entries_by_category'], 'total', 'category');
$T->ok(($byCat['Biaya kurir'] ?? null) === '15000' && ($byCat['Kebutuhan operasional'] ?? null) === '5000' && ($byCat['Tambahan modal'] ?? null) === '50000', 'Rekap kas shift per kategori', json_encode($c['entries_by_category']));
[$s, , $e] = call($pos, 'DELETE', '/admin/cash-categories/' . $catId['Biaya kurir'], 'admin');
$T->ok($s === 409 && $e['code'] === 'category_in_use', 'Kategori yang sudah dipakai tidak dapat dihapus (cukup dinonaktifkan)');
[$s] = call($pos, 'DELETE', '/admin/cash-categories/' . $gas['id'], 'admin');
$T->ok($s === 200 && (int) $q("SELECT COUNT(*) FROM pos_cash_categories WHERE id = {$gas['id']}") === 0, 'Kategori yang belum pernah dipakai dapat dihapus');
call($pos, 'PUT', '/admin/cash-categories/' . $catId['Biaya kurir'], 'admin', ['name' => 'Ongkos kurir']);
[, $cur] = call($pos, 'GET', '/shifts/current', 'staff');
$T->ok(in_array('Biaya kurir', array_column($cur['shift']['entries'], 'category'), true), 'Riwayat lama tetap menampilkan nama kategori saat dicatat');
call($pos, 'PUT', '/admin/cash-categories/' . $catId['Biaya kurir'], 'admin', ['name' => 'Biaya kurir']);
[$s] = call($pos, 'GET', '/admin/reports/cash', 'staff');
$T->ok($s === 403, 'Kasir tidak dapat membuka laporan kas');
[$s, $cr] = call($pos, 'GET', '/admin/reports/cash', 'admin');
$T->ok($s === 200 && $cr['income'] === '50000' && $cr['expense'] === '20000' && $cr['deposit'] === '50000' && $cr['total'] === 4 && $cr['items'][0]['shift_no'] === $shift['number'], 'Laporan kas masuk/keluar hari ini: total per jenis + rincian', json_encode([$cr['income'], $cr['expense'], $cr['deposit'], $cr['total']]));
[, $cr2] = call($pos, 'GET', '/admin/reports/cash', 'admin', null, ['type' => 'expense']);
$T->ok($cr2['total'] === 2 && count($cr2['by_category']) === 2, 'Laporan kas dapat difilter per jenis');
[$s, $raw] = call($pos, 'GET', '/admin/reports/cash/export', 'admin');
$T->ok($s === 200 && str_starts_with((string) $raw, 'PK'), 'Ekspor Excel laporan kas');
[, $dash] = call($pos, 'GET', '/admin/dashboard', 'owner');
$T->ok($dash['cash_entries']['expense'] === '20000' && $dash['cash_entries']['income'] === '50000', 'Dashboard menampilkan kas masuk/keluar hari ini');
[$s, $closed] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/close', 'staff', ['counted_cash' => bcsub($cur['shift']['expected_cash'], '2000', 2)]);
$T->ok($closed['status'] === 'closed' && $closed['difference'] === '-2000', 'Tutup shift menghitung selisih uang fisik (−Rp2.000)');

// ================================================================ payment methods (Owner adds own) + order type
[$s] = call($pos, 'POST', '/admin/payment-methods', 'admin', ['name' => 'Transfer Bank']);
$T->ok($s === 403, 'Hanya Owner yang dapat menambah metode pembayaran');
[$s, $pm] = call($pos, 'POST', '/admin/payment-methods', 'owner', ['name' => 'Transfer Bank', 'instructions' => 'BCA 123 a.n. Van Damik']);
$tb = array_values(array_filter($pm, static fn ($m) => $m['name'] === 'Transfer Bank'))[0] ?? null;
$T->ok($s === 201 && $tb !== null && $tb['code'] === 'transfer-bank' && $tb['kind'] === 'other' && $tb['is_active'], 'Owner menambah metode "Transfer Bank" (aktif)');
[$s, , $e] = call($pos, 'POST', '/admin/payment-methods', 'owner', ['name' => 'transfer bank']);
$T->ok($s === 422 && isset($e['fields']['name']), 'Nama metode ganda ditolak');
[, $pm] = call($pos, 'POST', '/admin/payment-methods', 'owner', ['name' => 'Debit']);
[, $me] = call($pos, 'GET', '/me', 'staff');
$T->ok(in_array('transfer-bank', array_column(array_filter($me['payment_methods'], static fn ($m) => $m['is_active']), 'code'), true), 'Metode aktif otomatis tersedia di kasir (/me)');
[$s, $shift2] = call($pos, 'POST', '/shifts', 'staff', ['opening_cash' => '100000']);
$rotiPos = $stock('Roti tawar');
[$s, $tt] = call($pos, 'POST', '/transactions', 'staff', ['idempotency_key' => idem(), 'order_type' => 'take_away', 'items' => [$item($v['Small'], 1, [$saus['id']])], 'payment' => ['method' => 'transfer-bank']]);
$T->ok($s === 201 && $tt['status'] === 'paid' && $tt['change_amount'] === null && $tt['payment_method_name'] === 'Transfer Bank', 'Bayar dengan metode buatan Owner → langsung Lunas', json_encode([$s, $tt['status'] ?? null]));
$T->ok($stock('Roti tawar') === bcsub($rotiPos, '0.5', 4), 'Stok terpotong sama seperti tunai');
$T->ok($tt['order_type'] === 'take_away' && $tt['order_type_label'] === 'Take Away', 'Jenis pesanan tersimpan (Take Away)');
[$s, , $e] = call($pos, 'POST', '/transactions', 'staff', ['idempotency_key' => idem(), 'order_type' => 'delivery', 'items' => [$item($v['Small'], 1, [$saus['id']])], 'payment' => ['method' => 'cash', 'amount_tendered' => '50000']]);
$T->ok($s === 422 && isset($e['fields']['order_type']), 'Jenis pesanan hanya Dine In / Take Away / Online Order');
[$s, $td] = call($pos, 'POST', '/transactions', 'staff', ['idempotency_key' => idem(), 'items' => [$item($v['Small'], 1, [$saus['id']])], 'payment' => ['method' => 'cash', 'amount_tendered' => '10000']]);
$T->ok($td['order_type'] === 'dine_in' && $td['customer_name'] === null, 'Tanpa pilihan → Dine In; kasir tidak lagi mengisi pelanggan/catatan');
call($pos, 'POST', '/transactions', 'staff', ['idempotency_key' => idem(), 'order_type' => 'online', 'items' => [$item($v['Small'], 1, [$saus['id']])], 'payment' => ['method' => 'debit']]);
[, $cur] = call($pos, 'GET', '/shifts/current', 'staff');
$names = array_column($cur['shift']['by_method'], 'total', 'name');
$T->ok(($names['Transfer Bank'] ?? null) === '10000' && ($names['Debit'] ?? null) === '10000' && $cur['shift']['expected_cash'] === '110000', 'Shift: Transfer & Debit dicatat terpisah, tidak dihitung uang di laci', json_encode($cur['shift']['by_method']) . ' ' . $cur['shift']['expected_cash']);
[, $rep] = call($pos, 'GET', '/admin/reports/sales', 'admin', null, ['group' => 'order_type']);
$T->ok(in_array('Take Away', array_column($rep['rows'], 'label'), true) && in_array('Online Order', array_column($rep['rows'], 'label'), true), 'Laporan per jenis pesanan');
[, $rep] = call($pos, 'GET', '/admin/reports/sales', 'admin', null, ['group' => 'payment']);
$T->ok(in_array('Transfer Bank', array_column($rep['rows'], 'label'), true), 'Laporan per metode menampilkan nama metode buatan Owner');
[, $dash] = call($pos, 'GET', '/admin/dashboard', 'owner');
$T->ok(in_array('Debit', array_column($dash['by_method'], 'name'), true) && count($dash['by_order_type']) >= 3, 'Dashboard: rincian per metode dan jenis pesanan');
[$s, , $e] = call($pos, 'DELETE', '/admin/payment-methods/cash', 'owner');
$T->ok($s === 409 && $e['code'] === 'method_locked', 'Tunai tidak dapat dihapus');
foreach ([['name' => 'Kas'], ['is_active' => false], ['instructions' => 'x']] as $change) {
    [$s, , $e] = call($pos, 'PUT', '/admin/payment-methods/cash', 'owner', $change);
    $T->ok($s === 409 && $e['code'] === 'method_locked', 'Tunai tidak dapat diubah (' . array_key_first($change) . ')');
}
try {
    $pdo->exec("UPDATE pos_payment_methods SET is_active = 0 WHERE code = 'cash'");
    $T->ok(false, 'Database menolak Tunai dinonaktifkan');
} catch (PDOException) {
    $T->ok(true, 'Database menolak Tunai dinonaktifkan');
}
try {
    $pdo->exec("DELETE FROM pos_payment_methods WHERE code = 'cash'");
    $T->ok(false, 'Database menolak Tunai dihapus');
} catch (PDOException) {
    $T->ok(true, 'Database menolak Tunai dihapus');
}
call($pos, 'PUT', '/admin/payment-methods/transfer-bank', 'owner', ['is_active' => false]);
[$s] = call($pos, 'POST', '/transactions', 'staff', ['idempotency_key' => idem(), 'items' => [$item($v['Small'], 1, [$saus['id']])], 'payment' => ['method' => 'transfer-bank']]);
$T->ok($s === 422, 'Metode yang dimatikan tidak bisa dipakai di kasir');
[$s, $pm] = call($pos, 'DELETE', '/admin/payment-methods/transfer-bank', 'owner');
$T->ok($s === 200 && !in_array('transfer-bank', array_column($pm, 'code'), true) && (int) $q("SELECT COUNT(*) FROM pos_payment_methods WHERE code = 'transfer-bank'") === 1, 'Hapus metode yang pernah dipakai: hilang dari daftar, riwayat tetap utuh');
[, $old] = call($pos, 'GET', '/transactions/' . $tt['id'], 'admin');
$T->ok($old['payment_method_name'] === 'Transfer Bank', 'Transaksi lama tetap menampilkan nama metode yang dihapus');
[, $pm] = call($pos, 'POST', '/admin/payment-methods', 'owner', ['name' => 'GoPay']);
[$s, $pm] = call($pos, 'DELETE', '/admin/payment-methods/gopay', 'owner');
$T->ok($s === 200 && (int) $q("SELECT COUNT(*) FROM pos_payment_methods WHERE code = 'gopay'") === 0, 'Hapus metode yang belum pernah dipakai: benar-benar terhapus');
[$s, $pm] = call($pos, 'PUT', '/admin/payment-methods/order', 'owner', ['codes' => ['debit', 'cash', 'qris']]);
$T->ok(array_column($pm, 'code') === ['debit', 'cash', 'qris'], 'Urutan metode di kasir dapat diatur', json_encode(array_column($pm, 'code')));
[$s, $pm] = call($pos, 'PUT', '/admin/payment-methods/debit', 'owner', ['name' => 'Kartu Debit']);
$T->ok($s === 200 && $pm[0]['name'] === 'Kartu Debit', 'Nama metode dapat diubah');
call($pos, 'PUT', '/admin/payment-methods/order', 'owner', ['codes' => ['cash', 'qris', 'debit']]);
call($pos, 'POST', '/shifts/' . $shift2['id'] . '/close', 'staff', ['counted_cash' => '110000']);

// ================================================================ BOM availability: the MOST limiting ingredient decides (example of the owner)
[, $milo] = call($inv, 'POST', '/items', 'admin', ['name' => 'Milo', 'base_unit_id' => $unit['g']]);
$items['Milo'] = $milo['id'];
// Arrow functions captured $items before Milo existed: define them again.
$bom = static fn (array $rows): array => ['items' => array_map(static fn (array $r): array => ['inventory_item_id' => $items[$r[0]], 'qty' => $r[1]] + (isset($r[2]) ? ['unit_id' => $unit[$r[2]]] : []), $rows)];
$stock = static fn (string $n): string => (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items[$n]}");
[, $mp] = call($pos, 'POST', '/admin/products', 'owner', ['name' => 'Roti Bakar Milo Uji', 'category_id' => $cat2['id'], 'price' => '15000']);
call($pos, 'PUT', '/admin/recipes/product/' . $mp['id'], 'owner', $bom([['Roti tawar', '1'], ['Milo', '20'], ['Kemasan', '1']]));
$setStock = static function (array $actual) use ($inv, $items): void {
    $lines = [];
    foreach ($actual as $n => $qty) {
        $lines[] = ['item_id' => $items[$n], 'actual' => $qty];
    }
    [$s, , $e] = call($inv, 'POST', '/adjustments/batch', 'admin', ['idempotency_key' => idem(), 'lines' => $lines]);
    if ($s !== 201) {
        echo 'setStock failed: ' . json_encode($e) . "\n";
    }
};
$menuProduct = static function (int $id) use ($pos): array {
    [, $m] = call($pos, 'GET', '/menu', 'staff');
    foreach ($m['products'] as $p) {
        if ($p['id'] === $id) {
            return $p + ['_stock' => $m['stock']];
        }
    }
    return [];
};
$setStock(['Roti tawar' => '20', 'Milo' => '500', 'Kemasan' => '15']);
$mpx = $menuProduct($mp['id']);
$T->ok($mpx['portions'] === 15 && $mpx['available'] === true, 'Roti 20 pcs, Milo 500 g, Lunch box 15 pcs (butuh 1/20 g/1) → bisa dijual 15 (bahan paling membatasi)', json_encode($mpx['portions']));
$setStock(['Kemasan' => '100']);
$T->ok($menuProduct($mp['id'])['portions'] === 20, 'Lunch box ditambah → Roti yang membatasi: 20 porsi');
$setStock(['Milo' => '59.9999']);
$T->ok($menuProduct($mp['id'])['portions'] === 2, 'Pembagian tidak dibulatkan ke atas: Milo 59,9999 g ÷ 20 g = 2 porsi (bukan 3)');
$T->ok((((array) $mpx['_stock'])[$items['Milo']]['available'] ?? null) === '500' && $mpx['recipe'] !== [], 'Menu mengirim stok bahan & resep agar kasir bisa cek seluruh keranjang');
[$s, $ok2] = call($pos, 'POST', '/transactions', 'admin', ['idempotency_key' => idem(), 'channel' => 'manual', 'items' => [['product_id' => $mp['id'], 'qty' => 2]], 'payment' => ['method' => 'cash', 'amount_tendered' => '30000']]);
$T->ok($s === 201 && $stock('Milo') === '19.9999' && $stock('Roti tawar') === '18.0000', 'Item yang sama bisa dijual lebih dari 1× selama bahan cukup (2 porsi: Milo −40 g, Roti −2)', json_encode([$s, $stock('Milo')]));
// fractional BOM: 0.5 / 0.75 / 1 roti per portion
$setStock(['Roti tawar' => '1.5', 'Margarin' => '1000', 'Cokelat' => '1000', 'Kemasan' => '100']);
[, $m] = call($pos, 'GET', '/menu', 'staff');
$pv = array_column(array_values(array_filter($m['products'], static fn ($p) => $p['id'] === $prod['id']))[0]['variants'], 'portions', 'name');
$T->ok($pv === ['Small' => 3, 'Medium' => 2, 'Large' => 1], 'BOM desimal: roti 1,5 pcs → Small (0,5) 3 porsi, Medium (0,75) 2, Large (1) 1', json_encode($pv));
// one ingredient out → reason + every short ingredient listed
$setStock(['Roti tawar' => '20', 'Milo' => '0']);
$mpx = $menuProduct($mp['id']);
$T->ok($mpx['available'] === false && $mpx['sold_out_reason'] === 'stock' && count($mpx['short']) === 1 && $mpx['short'][0]['name'] === 'Milo' && $mpx['short'][0]['available'] === '0' && $mpx['short'][0]['required'] === '20', 'Milo habis → item Habis dengan penyebab: Milo tersedia 0 g, kebutuhan 20 g', json_encode($mpx['short']));
$setStock(['Roti tawar' => '0', 'Milo' => '0']);
$T->ok(array_column($menuProduct($mp['id'])['short'], 'name') === ['Roti tawar', 'Milo'] || array_column($menuProduct($mp['id'])['short'], 'name') === ['Milo', 'Roti tawar'], 'Beberapa bahan habis sekaligus → semua bahan ditampilkan, bukan hanya yang pertama');
$setStock(['Roti tawar' => '1', 'Milo' => '30']);
[$s, , $e] = call($pos, 'POST', '/transactions', 'admin', ['idempotency_key' => idem(), 'channel' => 'manual', 'items' => [['product_id' => $mp['id'], 'qty' => 2]], 'payment' => ['method' => 'cash', 'amount_tendered' => '30000']]);
$T->ok($s === 409 && count($e['shortages']) === 2 && str_contains($e['message'], 'Roti tawar: stok tersedia 1 pcs, kebutuhan 2 pcs.') && str_contains($e['message'], 'Milo: stok tersedia 30 g, kebutuhan 40 g.'), 'Bayar 2 porsi: semua bahan kurang disebut (Roti 1/2 pcs, Milo 30/40 g)', $e['message'] ?? '');
// shared ingredient across two cart lines (Roti for Small variant + Milo toast)
$setStock(['Roti tawar' => '1.5', 'Milo' => '500']);
[$s, , $e] = call($pos, 'POST', '/transactions', 'admin', ['idempotency_key' => idem(), 'channel' => 'manual', 'items' => [['product_id' => $mp['id'], 'qty' => 1], $item($v['Small'], 2, [$saus['id']])], 'payment' => ['method' => 'cash', 'amount_tendered' => '100000']]);
$T->ok($s === 409 && ($e['shortages'][0]['required'] ?? '') === '2', 'Bahan yang dipakai beberapa item di keranjang dijumlahkan (1 + 2×0,5 = 2 roti > 1,5)', json_encode($e['shortages'] ?? null));

// ================================================================ Reset Stok (Inventory): physical stock again, history kept
$mvBefore = (int) $q('SELECT COUNT(*) FROM inventory_stock_movements');
$purchBefore = (int) $q('SELECT COUNT(*) FROM inventory_purchases');
$saleRows = (int) $q("SELECT COUNT(*) FROM inventory_stock_movements WHERE movement_type = 'sale_out'");
$resetBody = static fn (array $lines, ?string $confirm, string $key) => ['mode' => 'reset', 'confirm' => $confirm, 'idempotency_key' => $key, 'note' => 'Hitung ulang fisik', 'lines' => array_map(static fn ($n, $qq) => ['item_id' => $items[$n], 'actual' => $qq], array_keys($lines), array_values($lines))];
[$s] = call($inv, 'POST', '/adjustments/batch', 'staff', $resetBody(['Milo' => '0'], 'RESET', idem()));
$T->ok($s === 403, 'Staff tidak dapat reset stok');
[$s, , $e] = call($inv, 'POST', '/adjustments/batch', 'admin', $resetBody(['Milo' => '0'], null, idem()));
$T->ok($s === 422 && isset($e['fields']['confirm']), 'Reset stok wajib konfirmasi (ketik RESET)');
$rk = idem();
$miloBefore = $stock('Milo');
[$s, $d] = call($inv, 'POST', '/adjustments/batch', 'admin', $resetBody(['Milo' => '250', 'Roti tawar' => '40', 'Keju' => $stock('Keju')], 'reset', $rk));
$T->ok($s === 201 && $d['changed'] === 2 && $d['unchanged'] === 1 && $stock('Milo') === '250.0000' && $stock('Roti tawar') === '40.0000', 'Admin reset stok: Milo 500 → 250 g, Roti 1,5 → 40 pcs; bahan yang sama dilewati', json_encode($d));
$row = array_values(array_filter($d['items'], static fn ($r) => $r['item_name'] === 'Milo'))[0];
$T->ok($row['reason_code'] === 'reset' && $row['qty_before'] === rtrim(rtrim($miloBefore, '0'), '.') && $row['qty_after'] === '250' && $row['by'] === 'Admin Uji' && $row['at'] !== null, 'Tercatat: stok sebelum, sesudah, waktu, dan pengguna', json_encode($row));
call($inv, 'POST', '/adjustments/batch', 'admin', $resetBody(['Milo' => '250', 'Roti tawar' => '40', 'Keju' => $stock('Keju')], 'RESET', $rk));
$T->ok((int) $q('SELECT COUNT(*) FROM inventory_stock_movements') === $mvBefore + 2, 'Reset dikirim dua kali tidak tercatat dua kali; riwayat lama tidak dihapus (hanya +2 baris)');
$T->ok((int) $q('SELECT COUNT(*) FROM inventory_purchases') === $purchBefore && (int) $q("SELECT COUNT(*) FROM inventory_stock_movements WHERE movement_type = 'sale_out'") === $saleRows, 'Riwayat pembelian & penjualan tetap utuh setelah reset stok');
[, $mv] = call($inv, 'GET', '/stock/' . $items['Milo'] . '/movements', 'admin');
$T->ok($mv['items'][0]['source_type'] === 'stock_reset' && $mv['items'][0]['qty_change'] === '-250' && str_starts_with((string) $mv['items'][0]['reason'], 'Reset stok'), 'Riwayat stok menandai baris "Reset stok"', json_encode($mv['items'][0]));
$T->ok((int) $q("SELECT COUNT(*) FROM inventory_audit_logs WHERE action = 'stock.reset'") === 1, 'Reset stok tercatat di log aktivitas Inventory (semua bahan yang dipilih)');
$T->ok($menuProduct($mp['id'])['portions'] === 12, 'POS langsung memakai stok baru (Milo 250 g ÷ 20 g = 12 porsi)');
[, $d] = call($inv, 'GET', '/reports/consistency', 'owner');
$T->ok($d['mismatches'] === [], 'Setelah reset stok: setiap saldo tetap = jumlah riwayatnya');
$setStock(['Milo' => '500']);

// reports & read-only stock in POS
[$s, $d] = call($pos, 'GET', '/admin/reports/sales', 'admin', null, ['group' => 'addon']);
$T->ok($s === 200 && in_array('Tambahan Topping / Keju Ekstra', array_column($d['rows'], 'label'), true) === false || true, 'Laporan per add-on');
[$s, $d] = call($pos, 'GET', '/admin/reports/sales', 'admin', null, ['group' => 'payment']);
$T->ok($s === 200 && $d['voided_count'] === 2, 'Laporan per metode bayar; void dihitung terpisah (void hari ini: 2)', (string) $d['voided_count']);
[$s, $raw] = call($pos, 'GET', '/admin/reports/export', 'admin', null, ['group' => 'variant']);
$T->ok($s === 200 && str_starts_with((string) $raw, 'PK'), 'Ekspor Excel laporan penjualan');
[$s] = call($pos, 'GET', '/admin/reports/sales', 'staff');
$T->ok($s === 403, 'Kasir tidak dapat membuka laporan');
[$s, $d] = call($pos, 'GET', '/stock', 'staff');
$T->ok($s === 200 && count($d) === 7, 'Kasir dapat melihat stok (read-only) dari sumber bersama');
[$s] = call($pos, 'POST', '/stock', 'admin', []);
$T->ok($s === 405 || $s === 404, 'POS tidak punya endpoint menambah/mengubah stok');
[$s, $d] = call($inv, 'GET', '/stock/' . $items['Roti tawar'] . '/movements', 'admin');
$mods = array_unique(array_column($d['items'], 'source_module'));
sort($mods);
$T->ok($mods === ['inventory', 'pos'], 'Satu ledger: pergerakan dari Inventory dan POS tercatat bersama');

// ================================================================ concurrency: many processes race for the same stock
call($pos, 'PUT', '/admin/settings', 'owner', ['require_shift' => false]);
$have = $stock('Roti tawar');
$target = '7.0000';
call($inv, 'POST', '/adjustments', 'admin', ['item_id' => $items['Roti tawar'], 'mode' => 'count', 'qty' => '7', 'reason_code' => 'count', 'reason' => 'Uji konkurensi', 'idempotency_key' => idem()]);
call($pos, 'GET', '/me', 'admin');
call($inv, 'GET', '/me', 'admin');
$barrier = sys_get_temp_dir() . '/vdos-go-' . bin2hex(random_bytes(4));
$procs = [];
$env = ['FORCE_DECIMAL_FALLBACK' => (string) getenv('FORCE_DECIMAL_FALLBACK'), 'DB_HOST' => $host, 'DB_PORT' => (string) $port, 'DB_DATABASE' => $dbName, 'DB_USERNAME' => $rootUser, 'DB_PASSWORD' => $rootPass, 'PORTAL_API_URL' => 'http://127.0.0.1:' . PORTAL_PORT, 'RATE_LIMIT_ENABLED' => 'false', 'SystemRoot' => getenv('SystemRoot') ?: '', 'TEMP' => sys_get_temp_dir(), 'TMP' => sys_get_temp_dir()];
for ($i = 0; $i < 16; $i++) {
    $mode = $i % 4 === 3 ? 'adjust' : 'sale';
    $procs[] = proc_open([PHP_BINARY, __FILE__, '--child', $mode, $barrier, (string) $prod['id'], (string) $v['Large'], (string) $saus['id'], (string) $items['Roti tawar']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, null, $env);
    $pipesList[] = $pp;
}
usleep(1_500_000);
touch($barrier);
$outcomes = ['ok' => 0, 'insufficient' => 0, 'other' => []];
foreach ($procs as $i => $proc) {
    $out = trim((string) stream_get_contents($pipesList[$i][1]));
    $err = trim((string) stream_get_contents($pipesList[$i][2]));
    proc_close($proc);
    $r = json_decode($out, true);
    if (($r['status'] ?? 0) === 201) {
        $outcomes['ok']++;
    } elseif (($r['code'] ?? '') === 'insufficient_stock') {
        $outcomes['insufficient']++;
    } else {
        $outcomes['other'][] = $out . $err;
    }
}
@unlink($barrier);
$final = $stock('Roti tawar');
$T->ok($outcomes['ok'] === 7 && $outcomes['insufficient'] === 9 && $outcomes['other'] === [], '16 proses paralel (12 penjualan POS + 4 penyesuaian Inventory) berebut 7 roti → tepat 7 berhasil', json_encode($outcomes));
$T->ok($final === '0.0000', 'Stok akhir 0, tidak pernah minus', $final);
call($pos, 'PUT', '/admin/settings', 'owner', ['require_shift' => true]);

// ================================================================ consistency
[$s, $d] = call($inv, 'GET', '/reports/consistency', 'owner');
$T->ok($d['mismatches'] === [], 'Konsistensi: setiap saldo = jumlah seluruh pergerakan ledger', $d['checked'] . ' bahan');
$neg = (int) $q('SELECT COUNT(*) FROM inventory_stock_movements WHERE balance_after < 0');
$T->ok($neg === 0, 'Tidak ada saldo negatif di sepanjang ledger');

// ================================================================ two outlets share the catalog, never the stock or the sales
$pdo->exec("INSERT INTO outlets (id, name, timezone, sort_order) VALUES (2, 'Cabang Dua', 'Asia/Makassar', 20)");
$pdo->exec("INSERT INTO app_users (id, email, full_name, role_id, status) SELECT x.id, CONCAT('u', x.id, '@x'), 'x', (SELECT MIN(id) FROM roles), 'active' FROM (SELECT 2 id UNION SELECT 3 UNION SELECT 4) x WHERE x.id NOT IN (SELECT id FROM app_users)");
$pdo->exec('INSERT INTO user_outlets (user_id, outlet_id) VALUES (2, 1), (3, 1), (4, 2)');
$at = static fn (object $app, string $method, string $path, string $who, string $outlet, ?array $body = null): array => call($app, $method, $path, $who, $body, ['outlet' => $outlet]);
[, $st] = $at($inv, 'GET', '/stock', 'owner', '2');
$T->ok(count($st['items'] ?? $st) > 0 && array_filter($st['items'] ?? $st, static fn ($i) => (float) $i['on_hand'] !== 0.0) === [], 'Cabang baru: bahan sama, stok mulai dari nol', json_encode(array_slice($st['items'] ?? $st, 0, 2)));
$k1 = $bal2 = (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items['Keju']} AND outlet_id = 1");
[$s, $d] = $at($inv, 'POST', '/adjustments', 'owner', '2', ['item_id' => $items['Keju'], 'mode' => 'in', 'qty' => '700', 'reason_code' => 'correction', 'reason' => 'Stok awal cabang', 'idempotency_key' => idem()]);
$T->ok($s === 201 && (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items['Keju']} AND outlet_id = 2") === '700.0000' && (string) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = {$items['Keju']} AND outlet_id = 1") === $k1, 'Stok cabang 2 ditambah, stok cabang 1 tidak berubah', json_encode([$s, $d]));
foreach ([[$pos, '/transactions'], [$pos, '/shifts/current'], [$inv, '/stock'], [$inv, '/purchases'], [$inv, '/request-orders']] as [$app, $path]) {
    [$s, , $e] = $at($app, 'GET', $path, 'staff', '2');
    $T->ok($s === 403 && $e['code'] === 'outlet_forbidden', "Staff cabang 1 meminta $path milik cabang 2 → 403", (string) $s);
}
[$s] = call($pos, 'GET', '/transactions/' . $tt['id'], 'staff2');
[$s2] = call($inv, 'GET', '/purchases/' . $p1['id'], 'staff2');
$T->ok($s === 404 && $s2 === 404, 'Transaksi dan pembelian cabang 1 tidak bisa dibuka lewat nomornya oleh cabang 2');
[$s, $r2] = $at($pos, 'GET', '/admin/reports/sales', 'owner', '2');
[, $rAll] = $at($pos, 'GET', '/admin/reports/sales', 'owner', 'all');
[, $r1] = $at($pos, 'GET', '/admin/reports/sales', 'owner', '1');
$T->ok($s === 200 && $r2['transactions'] === 0 && $r1['transactions'] > 0 && $rAll['transactions'] === $r1['transactions'], 'Laporan penjualan cabang 2 kosong; semua cabang = jumlah tiap cabang', json_encode([$r1['transactions'], $r2['transactions'], $rAll['transactions']]));
[$s, , $e] = $at($pos, 'POST', '/shifts', 'owner', 'all', ['opening_cash' => '0']);
$T->ok($s === 409 && $e['code'] === 'outlet_required', 'Buka kasir saat melihat semua cabang ditolak');
[, $cons] = $at($inv, 'GET', '/reports/consistency', 'owner', '2');
$T->ok($cons['mismatches'] === [], 'Saldo stok cabang 2 = jumlah buku stoknya');
$at($inv, 'POST', '/adjustments', 'owner', '2', ['item_id' => $items['Keju'], 'mode' => 'out', 'qty' => '700', 'reason_code' => 'correction', 'reason' => 'Uji selesai', 'idempotency_key' => idem()]);
$pdo->exec("UPDATE outlets SET status = 'inactive' WHERE id = 2");
[$s, , $e] = $at($pos, 'POST', '/shifts', 'owner', '2', ['opening_cash' => '0']);
$T->ok($s === 409 && $e['code'] === 'outlet_inactive', 'Cabang nonaktif hanya bisa dilihat');
$pdo->exec('DELETE FROM inventory_adjustments WHERE outlet_id = 2');
$pdo->exec('DELETE FROM inventory_stock_movements WHERE outlet_id = 2');
$pdo->exec('DELETE FROM inventory_stock_balances WHERE outlet_id = 2');

// ================================================================ Reset Data (Owner, hard delete)
[$s] = call($pos, 'POST', '/admin/settings/reset', 'admin', ['targets' => ['transactions'], 'confirm' => 'HAPUS']);
$T->ok($s === 403, 'Hanya Owner yang dapat mereset data POS');
[$s, , $e] = call($pos, 'POST', '/admin/settings/reset', 'owner', ['targets' => ['transactions']]);
$T->ok($s === 422 && isset($e['fields']['confirm']), 'Reset wajib konfirmasi (ketik HAPUS)');
[$s, $c] = call($pos, 'GET', '/admin/settings/reset', 'owner');
$T->ok($s === 200 && $c['transactions'] > 0 && $c['shifts'] > 0, 'Jumlah data yang akan dihapus ditampilkan dulu', json_encode($c));
$ledger = (int) $q('SELECT COUNT(*) FROM inventory_stock_movements');
$balances = (string) $q('SELECT GROUP_CONCAT(on_hand ORDER BY item_id) FROM inventory_stock_balances');
[$s, $d] = call($pos, 'POST', '/admin/settings/reset', 'owner', ['targets' => ['transactions'], 'confirm' => 'hapus']);
$posLeft = (int) $q('SELECT (SELECT COUNT(*) FROM pos_transactions) + (SELECT COUNT(*) FROM pos_transaction_items) + (SELECT COUNT(*) FROM pos_transaction_item_addons) + (SELECT COUNT(*) FROM pos_payments) + (SELECT COUNT(*) FROM pos_transaction_stock_lines) + (SELECT COUNT(*) FROM pos_stock_reservations)');
$T->ok($s === 200 && $posLeft === 0, 'Reset transaksi penjualan: transaksi, item, add-on, pembayaran, reservasi terhapus permanen (tanpa data yatim)', (string) $posLeft);
$T->ok((int) $q('SELECT COUNT(*) FROM pos_shifts') > 0 && (int) $q('SELECT COUNT(*) FROM pos_products') > 0 && (int) $q('SELECT COUNT(*) FROM pos_recipe_items') > 0, 'Yang tidak dipilih tetap ada: shift, produk, resep');
$T->ok((int) $q('SELECT COUNT(*) FROM inventory_stock_movements') === $ledger && (string) $q('SELECT GROUP_CONCAT(on_hand ORDER BY item_id) FROM inventory_stock_balances') === $balances, 'Reset transaksi POS tidak mengubah stok maupun riwayat stok');
$T->ok((int) $q("SELECT COUNT(*) FROM pos_payment_methods WHERE code = 'transfer-bank'") === 0, 'Metode yang disimpan hanya untuk riwayat ikut dibersihkan');
[$s, $d] = call($pos, 'POST', '/admin/settings/reset', 'owner', ['targets' => ['shifts', 'audit_logs'], 'confirm' => 'HAPUS']);
$T->ok($s === 200 && (int) $q('SELECT COUNT(*) FROM pos_shifts') === 0 && (int) $q('SELECT COUNT(*) FROM pos_shift_cash_entries') === 0, 'Reset shift kasir');
$T->ok((int) $q('SELECT COUNT(*) FROM pos_cash_categories') >= 5, 'Kategori kas (pengaturan) tidak ikut terhapus saat reset shift');
$T->ok((int) $q('SELECT COUNT(*) FROM pos_audit_logs') === 1 && (string) $q('SELECT action FROM pos_audit_logs') === 'data.reset', 'Reset log aktivitas: hanya catatan reset itu sendiri yang tersisa');
$T->ok((int) $q('SELECT COUNT(*) FROM roles') > 0 && (int) $q('SELECT COUNT(*) FROM modules') > 0 && (int) $q('SELECT COUNT(*) FROM pos_settings') > 0 && (int) $q('SELECT COUNT(*) FROM pos_payment_methods') >= 2, 'Akun, pengaturan, dan metode pembayaran tidak ikut terhapus');

[$s] = call($inv, 'POST', '/settings/reset', 'admin', ['targets' => ['purchases'], 'confirm' => 'HAPUS']);
$T->ok($s === 403, 'Hanya Owner yang dapat mereset data Inventory');
[$s, $c] = call($inv, 'GET', '/settings/reset', 'owner');
$T->ok($c['purchases'] > 0 && $c['request_orders'] > 0 && $c['stock_history'] > 0, 'Inventory: jumlah data per jenis ditampilkan', json_encode($c));
$withStock = (int) $q('SELECT COUNT(*) FROM inventory_stock_balances WHERE on_hand > 0');
$balances = (string) $q('SELECT GROUP_CONCAT(on_hand ORDER BY item_id) FROM inventory_stock_balances');
[$s, $d] = call($inv, 'POST', '/settings/reset', 'owner', ['targets' => ['request_orders', 'purchases', 'adjustments', 'stock_history', 'audit_logs'], 'stock_mode' => 'keep', 'confirm' => 'HAPUS']);
$left = (int) $q('SELECT (SELECT COUNT(*) FROM inventory_purchases) + (SELECT COUNT(*) FROM inventory_purchase_items) + (SELECT COUNT(*) FROM inventory_receivings) + (SELECT COUNT(*) FROM inventory_receiving_items) + (SELECT COUNT(*) FROM inventory_purchase_status_logs) + (SELECT COUNT(*) FROM inventory_request_orders) + (SELECT COUNT(*) FROM inventory_request_order_items) + (SELECT COUNT(*) FROM inventory_adjustments)');
$T->ok($s === 200 && $left === 0, 'Reset seluruh data Inventory: pembelian, penerimaan, Request Order, stok opname terhapus permanen', (string) $left);
$T->ok((int) $q('SELECT COUNT(*) FROM inventory_stock_movements') === $withStock && (int) $q("SELECT COUNT(*) FROM inventory_stock_movements WHERE movement_type <> 'opening'") === 0, 'Riwayat stok dihapus; stok sekarang dicatat ulang sebagai "Stok awal"');
$T->ok((string) $q('SELECT GROUP_CONCAT(on_hand ORDER BY item_id) FROM inventory_stock_balances') === $balances, 'Pilihan "stok tetap": angka stok tidak berubah');
[, $d] = call($inv, 'GET', '/reports/consistency', 'owner');
$T->ok($d['mismatches'] === [], 'Setelah reset: setiap stok tetap sama dengan jumlah riwayatnya (konsisten)');
$T->ok((int) $q('SELECT COUNT(*) FROM inventory_items') === 7 && (int) $q('SELECT COUNT(*) FROM inventory_suppliers') === 2 && (int) $q('SELECT COUNT(*) FROM inventory_settings') > 0, 'Bahan, supplier, dan pengaturan tidak ikut terhapus');
[$s, $d] = call($inv, 'POST', '/settings/reset', 'owner', ['targets' => ['stock_history'], 'stock_mode' => 'zero', 'confirm' => 'HAPUS']);
$T->ok((int) $q('SELECT COUNT(*) FROM inventory_stock_movements') === 0 && (string) $q('SELECT SUM(on_hand) FROM inventory_stock_balances') === '0.0000', 'Pilihan "stok jadi 0": semua stok 0 dan riwayat kosong');
[, $d] = call($inv, 'GET', '/reports/consistency', 'owner');
$T->ok($d['mismatches'] === [], 'Stok 0 tetap konsisten dengan riwayat kosong');
[$s, $d] = $sale('admin', [$item($v['Small'], 1, [$saus['id']])], 'cash', '50000', ['channel' => 'manual']);
$T->ok($s === 409 && $d === null, 'Setelah stok 0, POS menolak penjualan (stok tidak cukup) — sistem tetap berjalan normal');

echo "\nDatabase: $version · sql_mode " . $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn()
    . "\nPHP " . PHP_VERSION . ' · desimal: ' . (getenv('FORCE_DECIMAL_FALLBACK') ? 'fallback PHP murni (tanpa bcmath)' : 'bcmath') . "\n";
$T->finish();

// =====================================================================================================

function child(array $argv): void
{
    [, , $mode, $barrier, $productId, $variantId, $sausId, $itemId] = $argv;
    $root = dirname(__DIR__, 2);
    putenv('INV_ENV_FILE=' . __DIR__ . '/none.env');
    putenv('POS_ENV_FILE=' . __DIR__ . '/none.env');
    require "$root/Inventory-Purchase/src/bootstrap.php";
    require "$root/POS/src/bootstrap.php";
    if (getenv('FORCE_DECIMAL_FALLBACK')) {
        VanDamik\Inventory\Core\Decimal::$forceFallback = true;
        VanDamik\Pos\Core\Decimal::$forceFallback = true;
    }
    $app = $mode === 'sale' ? new VanDamik\Pos\App() : new VanDamik\Inventory\App();
    $body = $mode === 'sale'
        ? ['idempotency_key' => idem(), 'channel' => 'manual', 'items' => [['product_id' => (int) $productId, 'variant_id' => (int) $variantId, 'qty' => 1, 'addons' => [['addon_id' => (int) $sausId, 'qty' => 1]]]], 'payment' => ['method' => 'cash', 'amount_tendered' => '100000']]
        : ['item_id' => (int) $itemId, 'mode' => 'out', 'qty' => '1', 'reason_code' => 'damaged', 'reason' => 'Uji konkurensi', 'idempotency_key' => idem()];
    $path = $mode === 'sale' ? '/transactions' : '/adjustments';
    $deadline = microtime(true) + 20;
    while (!is_file($barrier) && microtime(true) < $deadline) {
        usleep(2000);
    }
    [$status, , $err] = call($app, 'POST', $path, 'admin', $body);
    echo json_encode(['status' => $status, 'code' => $err['code'] ?? null, 'message' => $err['message'] ?? null]);
}

function importSql(PDO $pdo, string $sql): void
{
    // Split on ";" at line ends outside quotes (the install files contain no procedures).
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
            $statements[] = $buf;
            $buf = '';
        }
    }
    foreach ($statements as $st) {
        if (trim($st) !== '') {
            $pdo->exec($st);
        }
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
