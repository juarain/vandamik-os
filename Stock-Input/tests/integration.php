<?php

/**
 * End-to-end integration tests for Van Damik Stock Input on ONE real MariaDB/MySQL database together
 * with the REAL Portal schema and Inventory & Purchase app (orders are made, and stock is read, through
 * Inventory's own API), and the real authentication path (Portal session token → Portal API
 * /v1/access/check over HTTP, answered by tests/fake-portal.php). Creates and drops its own database.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
 */

declare(strict_types=1);

const PORTAL_PORT = 8198;
$root = dirname(__DIR__, 2);
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$rootUser = getenv('DB_ROOT_USER') ?: 'root';
$rootPass = getenv('DB_ROOT_PASSWORD') ?: '';
$dbName = 'vdos_stock_' . bin2hex(random_bytes(3));
$storage = sys_get_temp_dir() . '/vdos-stock-test-' . bin2hex(random_bytes(3));
foreach (['cache', 'logs', 'ratelimit', 'uploads/stock', 'tmp'] as $d) {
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
    "$root/Portal Login/cpanel-api/database/install.sql",
    "$root/Inventory-Purchase/database/install.sql",
    "$root/Karyawan/database/install.sql",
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
putenv("INVENTORY_APP_PATH=$root/Inventory-Purchase");
foreach (['INV_ENV_FILE', 'STOCK_ENV_FILE'] as $k) {
    putenv("$k=" . __DIR__ . '/none.env');
}
require "$root/Inventory-Purchase/src/bootstrap.php";
require dirname(__DIR__) . '/src/bootstrap.php';

$inv = new VanDamik\Inventory\App();
$stock = new VanDamik\StockInput\App();
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Makassar')))->format('Y-m-d');
$weekday = (int) (new DateTimeImmutable($today))->format('N');

/** @return array{0: int, 1: mixed, 2: array<string, mixed>} [status, data, error] */
function call(object $app, string $method, string $path, ?string $who, ?array $body = null, array $query = [], ?array $files = null): array
{
    $ns = $app instanceof VanDamik\Inventory\App ? 'VanDamik\\Inventory\\Core\\' : 'VanDamik\\StockInput\\Core\\';
    $headers = ['content-type' => $files !== null ? 'multipart/form-data' : 'application/json', 'user-agent' => 'integration-test'];
    if ($who !== null) {
        $headers['authorization'] = 'Bearer vds_' . str_pad($who . '_', 43, 'z');
    }
    $class = $ns . 'Request';
    $query = array_map('strval', $query);
    $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'stock.vandamik.test'];
    $req = $files !== null
        ? new $class($method, $path, $query, $headers, '', $server, $files, array_map('strval', $body ?? []))
        : new $class($method, $path, $query, $headers, $body === null ? '' : (string) json_encode($body), $server);
    $res = $app->handle($req);

    return [$res->status, $res->body['data'] ?? null, $res->body['error'] ?? []];
}

function idem(): string
{
    return bin2hex(random_bytes(12));
}

/** A real small JPEG as an uploaded file. */
function photo(string $dir): array
{
    $img = imagecreatetruecolor(40, 30);
    imagefill($img, 0, 0, imagecolorallocate($img, random_int(0, 255), 120, 60));
    $path = $dir . '/p' . bin2hex(random_bytes(4)) . '.jpg';
    imagejpeg($img, $path);

    return ['file' => ['name' => 'foto.jpg', 'type' => 'image/jpeg', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]];
}

$q = static fn (string $sql) => $pdo->query($sql)->fetchColumn();
$h = static fn (string $method, string $path, ?string $who = 'staff', ?array $body = null, array $query = []): array => call($stock, $method, $path, $who, $body, $query);
$upload = static fn (string $path, string $who = 'staff', array $fields = ['photo_live' => '1']): array => call($stock, 'POST', $path, $who, $fields, [], photo("$storage/tmp"));
$onHand = static fn (int $item): float => (float) $q("SELECT on_hand FROM inventory_stock_balances WHERE item_id = $item");
$lineOf = static function (array $doc, string $name): array {
    foreach ($doc['lines'] ?? [] as $l) {
        if ($l['name'] === $name) {
            return $l;
        }
    }

    return [];
};

// ================================================================ install & access
[$s, $d] = $h('GET', '/health', null);
$T->ok($s === 200 && $d['schema'] === 'ok' && $d['tables'] === ['portal' => 'ok', 'inventory' => 'ok', 'karyawan' => 'ok'] && $d['inventory_app'] === 'ok', 'Skema Stock Input terpasang otomatis; Portal, Inventory & Karyawan terbaca', json_encode($d));
importSql($pdo, (string) file_get_contents(dirname(__DIR__) . '/database/install.sql'));
$T->ok((int) $q('SELECT COUNT(*) FROM stockin_settings') === 4 && (int) $q('SELECT COUNT(*) FROM stockin_migrations') === 3, 'install.sql aman diimpor ulang');
[$s] = $h('GET', '/home', null);
$T->ok($s === 401, 'Tanpa sesi Portal → 401', (string) $s);
[$s] = $h('GET', '/home', 'noabs');
$T->ok($s === 403, 'Akun tanpa akses modul Stock Input → 403', (string) $s);
foreach ([['GET', '/check-items'], ['GET', '/settings'], ['GET', '/activity'], ['POST', '/check-items']] as [$m, $p]) {
    [$s] = $h($m, $p, 'staff', $m === 'POST' ? ['inventory_item_ids' => [1]] : null);
    $T->ok($s === 403, "Karyawan ditolak backend: $m $p → 403", (string) $s);
}

// ================================================================ Inventory data
[, $u] = call($inv, 'GET', '/units', 'admin');
$unit = array_column($u, 'id', 'code');
$items = [];
foreach ([['Tepung', 'g'], ['Susu', 'ml'], ['Gelas', 'pcs'], ['Keju', 'g']] as [$n, $code]) {
    [, $d] = call($inv, 'POST', '/items', 'admin', ['name' => $n, 'base_unit_id' => $unit[$code]]);
    $items[$n] = (int) $d['id'];
}
[, $sup] = call($inv, 'POST', '/suppliers', 'admin', ['name' => 'Toko Makmur']);
$buy = static fn (string $n, string $code, string $qty, string $price): array => ['item_id' => $items[$n], 'unit_ref' => 'u:' . $unit[$code], 'qty' => $qty, 'unit_price' => $price];
[$s, $pb] = call($inv, 'POST', '/purchases', 'admin', ['action' => 'submit', 'purchase_date' => $today, 'supplier_id' => $sup['id'], 'invoice_no' => 'N-1',
    'lines' => [$buy('Tepung', 'kg', '10', '12000'), $buy('Susu', 'l', '5', '18000'), $buy('Gelas', 'pcs', '100', '500'), $buy('Keju', 'kg', '2', '90000')]]);
$T->ok($s === 201 && $onHand($items['Tepung']) === 0.0, 'Inventory: pembelian dicatat, stok belum berubah', json_encode([$s, $pb['status'] ?? $pb]));

// ================================================================ goods arrive: staff check
[$s, $d] = $h('GET', '/orders');
$o = $d['items'][0] ?? [];
$T->ok($s === 200 && count($d['items']) === 1 && $o['state'] === 'waiting' && $o['item_count'] === 4 && !isset($o['total']) && !str_contains(json_encode($o), '12000'), 'Karyawan melihat pesanan yang ditunggu, tanpa harga', json_encode($d));
[$s, $dl] = $h('POST', '/deliveries', 'staff', ['source_type' => 'purchase', 'source_id' => $pb['id']]);
$T->ok($s === 200 && count($dl['lines']) === 4 && (float) $lineOf($dl, 'Tepung')['ordered_qty'] === 10.0 && $lineOf($dl, 'Tepung')['unit'] === 'kg' && !str_contains(json_encode($dl), 'price'), 'Mulai cek: 4 barang dengan jumlah pesanan', json_encode($dl));
[$s, $dl2] = $h('POST', '/deliveries', 'staff2', ['source_type' => 'purchase', 'source_id' => $pb['id']]);
$T->ok($s === 200 && $dl2['id'] === $dl['id'] && (int) $q('SELECT COUNT(*) FROM stockin_deliveries') === 1, 'Dua karyawan membuka pesanan yang sama → satu pengecekan yang sama');
$base = '/deliveries/' . $dl['id'];
$lid = static fn (string $n): int => (int) $lineOf($dl, $n)['id'];
[$s, , $e] = $h('POST', "$base/submit", 'staff', []);
$T->ok($s === 422 && $e['code'] === 'report_incomplete' && count($e['details']['missing'] ?? $e['missing'] ?? []) === 4, 'Hasil cek kosong ditolak', json_encode($e));
[$s, $d] = $h('POST', "$base/lines/" . $lid('Tepung'), 'staff', ['result' => 'ok']);
$T->ok($s === 200 && (float) $lineOf($d, 'Tepung')['received_qty'] === 10.0, '"Sesuai" mengisi jumlah datang = jumlah pesanan');
[$s, , $e] = $h('POST', "$base/lines/" . $lid('Susu'), 'staff', ['result' => 'short', 'received_qty' => '5']);
$T->ok($s === 422, '"Kurang" dengan jumlah yang tidak kurang ditolak', json_encode($e));
[$s, , $e] = $h('POST', "$base/lines/" . $lid('Susu'), 'staff', ['result' => 'short']);
$T->ok($s === 422, '"Kurang" tanpa jumlah ditolak');
[$s, $d] = $h('POST', "$base/lines/" . $lid('Susu'), 'staff', ['result' => 'short', 'received_qty' => '3']);
$T->ok($s === 200 && (float) $lineOf($d, 'Susu')['short_qty'] === 2.0, '"Kurang": datang 3 dari 5, kurang 2 dihitung otomatis', json_encode($lineOf($d, 'Susu')));
[$s, , $e] = $h('POST', "$base/lines/" . $lid('Gelas'), 'staff', ['result' => 'damaged', 'received_qty' => '90']);
$T->ok($s === 422, '"Rusak" tanpa jumlah rusak ditolak');
$h('POST', "$base/lines/" . $lid('Gelas'), 'staff', ['result' => 'damaged', 'received_qty' => '90', 'rejected_qty' => '10', 'note' => 'Pecah']);
$h('POST', "$base/lines/" . $lid('Keju'), 'staff', ['result' => 'missing']);
[$s, , $e] = $h('POST', "$base/submit", 'staff', []);
$missing = $e['details']['missing'] ?? $e['missing'] ?? [];
$T->ok($s === 422 && count($missing) === 2 && str_contains(json_encode($missing), 'rusak'), 'Wajib foto barang rusak dan foto barang/nota', json_encode($missing));
[$s, $d] = $upload("$base/lines/" . $lid('Gelas') . '/photos');
$T->ok($s === 201 && count($lineOf($d, 'Gelas')['photos']) === 1 && $lineOf($d, 'Gelas')['photos'][0]['live'] === true, 'Foto kamera langsung tersimpan dan ditandai "langsung dari kamera"', json_encode([$s, $d]));
$k = idem();
[$s, $r] = $upload("$base/photos", 'staff', ['photo_live' => '1', 'upload_key' => $k]);
[$s2, $r2] = $upload("$base/photos", 'staff', ['photo_live' => '1', 'upload_key' => $k]);
[, $d] = $h('GET', $base, 'staff');
$ph = $d['photos'][0]['id'] ?? 0;
$T->ok($s === 201 && $s2 === 201 && $r['photo']['id'] === $ph && $r2['photo']['id'] === $ph && count($d['photos']) === 1 && $r['line_id'] === null, 'Foto yang sama dikirim dua kali (sinyal putus) hanya tersimpan satu', json_encode([$s, $r, $s2, $r2]));
[$s, , $e] = $upload("$base/lines/" . $lid('Gelas') . '/photos', 'staff', ['upload_key' => $k]);
$T->ok($s === 409 && $e['code'] === 'photo_used', 'Kunci foto tidak bisa dipakai untuk barang lain', json_encode([$s, $e]));
[$s, , $e] = $upload("$base/photos", 'staff', ['upload_key' => '../../x']);
$T->ok($s === 422, 'Kunci foto yang tidak wajar ditolak', (string) $s);
[$s] = $h('DELETE', "$base/photos/$ph", 'staff2');
$T->ok($s === 403, 'Foto orang lain tidak bisa dihapus karyawan lain', (string) $s);
[$s] = $h('GET', "/photos/$ph", 'staff2');
[$s2] = $h('GET', "/photos/$ph", 'noabs');
$T->ok($s === 200 && $s2 === 403, 'Foto hanya bisa dilihat pengguna yang punya akses', json_encode([$s, $s2]));
[$s, $d] = $h('POST', "$base/submit", 'staff', ['note' => 'Sopir bilang keju menyusul', 'extra_items' => '1 dus sirup']);
$T->ok($s === 200 && $d['status'] === 'submitted' && $onHand($items['Tepung']) === 0.0, 'Hasil cek terkirim; stok BELUM berubah', json_encode([$s, $d['status'] ?? $d]));
[$s] = $h('POST', "$base/lines/" . $lid('Keju'), 'staff', ['result' => 'ok']);
$T->ok($s === 409, 'Hasil cek yang sudah dikirim tidak bisa diubah karyawan', (string) $s);
$files = static fn (): int => count(glob("$storage/uploads/*") ?: []);
$n = $files();
[$s] = $upload("$base/photos", 'staff', ['upload_key' => idem()]);
$T->ok($s === 409 && $files() === $n, 'Foto yang datang setelah hasil cek dikirim ditolak, berkasnya tidak tertinggal', json_encode([$s, $n, $files()]));
[$s] = $h('POST', "$base/approve", 'staff', []);
$T->ok($s === 403, 'Karyawan tidak bisa menyetujui', (string) $s);
[$s, , $e] = $h('POST', "$base/reject", 'admin', []);
$T->ok($s === 422, 'Minta cek ulang wajib diberi alasan');
[$s, $d] = $h('POST', "$base/reject", 'admin', ['note' => 'Hitung lagi susunya']);
$T->ok($s === 200 && $d['status'] === 'rejected', 'Admin meminta cek ulang');
[, $home] = $h('GET', '/home');
$T->ok($home['orders']['rejected'] === 1 && $home['review'] === null, 'Beranda karyawan: ada 1 barang yang perlu dicek ulang', json_encode($home));
[$s, $d] = $h('POST', "$base/lines/" . $lid('Susu'), 'staff2', ['result' => 'short', 'received_qty' => '4']);
[$s, $d] = $h('POST', "$base/submit", 'staff2', []);
$T->ok($s === 200 && $d['submitted_by_name'] === 'Staff Kedua', 'Dikirim ulang setelah diperbaiki');
[, $home] = $h('GET', '/home', 'admin');
$T->ok(($home['review']['deliveries'] ?? 0) === 1, 'Beranda Admin: 1 barang datang menunggu persetujuan', json_encode($home['review'] ?? null));

// ================================================================ approve → Inventory receiving
[$s, $d, $e] = $h('POST', "$base/approve", 'admin', []);
$T->ok($s === 200 && $d['status'] === 'approved' && $d['stock_result'] === 'received' && $d['receiving_no'] !== null, 'Admin menyetujui → penerimaan barang dibuat di Inventory', json_encode([$s, $d['stock_result'] ?? $d, $e]));
$T->ok($onHand($items['Tepung']) === 10000.0 && $onHand($items['Susu']) === 4000.0 && $onHand($items['Gelas']) === 90.0 && $onHand($items['Keju']) === 0.0, 'Stok bertambah sesuai barang bagus yang datang (10 kg, 4 l, 90 pcs, 0)', json_encode(array_map($onHand, $items)));
[, $p] = call($inv, 'GET', '/purchases/' . $pb['id'], 'admin');
$T->ok($p['status'] === 'partially_received', 'Pembelian di Inventory menjadi "Diterima Sebagian"', $p['status'] ?? '');
$T->ok((int) $q("SELECT COUNT(*) FROM inventory_stock_movements WHERE movement_type = 'purchase_in'") === 3, 'Buku stok: 3 mutasi pembelian masuk');
[$s] = $h('POST', "$base/approve", 'admin', []);
$T->ok($s === 409 && $onHand($items['Tepung']) === 10000.0, 'Menyetujui dua kali ditolak; stok tidak dobel');
// The answer was lost after Inventory booked it: approving again finishes without posting twice.
$pdo->exec("UPDATE stockin_deliveries SET status = 'submitted', open_key = CONCAT(source_type, ':', source_id), stock_result = NULL, receiving_id = NULL, receiving_no = NULL WHERE id = " . (int) $dl['id']);
[$s, $d] = $h('POST', "$base/approve", 'admin', []);
$T->ok($s === 200 && $d['stock_result'] === 'received' && $d['receiving_no'] !== null && $onHand($items['Tepung']) === 10000.0, 'Koneksi putus saat menyetujui lalu diulang → tidak dobel', json_encode([$s, $d['stock_result'] ?? $d]));

// the rest arrives later: only what is still missing is shown
[, $d] = $h('GET', '/orders');
$o = $d['items'][0] ?? [];
$T->ok(count($d['items']) === 1 && $o['partial'] === true && $o['item_count'] === 3, 'Sisa pesanan muncul lagi (3 barang yang belum lengkap)', json_encode($d['items']));
[$s, $dl] = $h('POST', '/deliveries', 'staff', ['source_type' => 'purchase', 'source_id' => $pb['id']]);
$T->ok((float) $lineOf($dl, 'Susu')['ordered_qty'] === 1.0 && (float) $lineOf($dl, 'Gelas')['ordered_qty'] === 10.0 && (float) $lineOf($dl, 'Keju')['ordered_qty'] === 2.0, 'Cek kedua hanya berisi kekurangannya (1 l, 10 pcs, 2 kg)', json_encode(array_column($dl['lines'], 'ordered_qty', 'name')));
$base = '/deliveries/' . $dl['id'];
$h('POST', "$base/lines/" . $lineOf($dl, 'Keju')['id'], 'staff', ['result' => 'more', 'received_qty' => '3']);
[$s, $d] = $h('POST', "$base/all-ok", 'staff', []);
$T->ok($s === 200 && $d['progress']['done'] === 3 && $lineOf($d, 'Keju')['result'] === 'more', '"Semua sesuai" hanya mengisi yang belum dicek');
$upload("$base/photos");
$h('POST', "$base/submit", 'staff', []);
[$s, $d] = $h('POST', "$base/approve", 'owner', []);
[, $p] = call($inv, 'GET', '/purchases/' . $pb['id'], 'admin');
$T->ok($s === 200 && $p['status'] === 'received' && $onHand($items['Keju']) === 2000.0 && (float) $lineOf($d, 'Keju')['posted_qty'] === 2.0, 'Barang yang lebih tidak ikut masuk stok (3 datang, 2 dipesan → 2)', json_encode([$s, $p['status'] ?? null, $onHand($items['Keju'])]));
[, $d] = $h('GET', '/orders');
$T->ok($d['items'] === [], 'Pesanan yang sudah lengkap hilang dari daftar');

// ================================================================ request order without a purchase yet
call($inv, 'PUT', '/suppliers/' . $sup['id'] . '/items', 'admin', ['items' => [['item_id' => $items['Gelas'], 'unit_ref' => 'u:' . $unit['pcs'], 'price' => '500']]]);
[$s, $ro] = call($inv, 'POST', '/request-orders', 'admin', ['supplier_id' => $sup['id'], 'lines' => [$buy('Gelas', 'pcs', '50', '500')]]);
[$s, $dl] = $h('POST', '/deliveries', 'staff', ['source_type' => 'request_order', 'source_id' => $ro['id']]);
$T->ok($s === 200 && $dl['source_type'] === 'request_order', 'Barang dari Request Order bisa langsung dicek karyawan', json_encode([$s, $ro['id'] ?? $ro]));
$base = '/deliveries/' . $dl['id'];
$h('POST', "$base/all-ok", 'staff', []);
$upload("$base/photos");
$h('POST', "$base/submit", 'staff', []);
[$s, , $e] = $h('POST', "$base/approve", 'admin', []);
$T->ok($s === 409 && $e['code'] === 'purchase_needed', 'Disetujui sebelum ada pembelian → diarahkan membuat pembelian dulu', json_encode($e));
[$s, $pb2] = call($inv, 'POST', '/purchases', 'admin', ['action' => 'submit', 'request_order_id' => $ro['id'], 'purchase_date' => $today, 'supplier_id' => $sup['id'], 'lines' => [$buy('Gelas', 'pcs', '50', '500')]]);
[, $d] = $h('GET', '/orders');
$T->ok(count($d['items']) === 1 && $d['items'][0]['delivery_id'] === $dl['id'], 'Setelah pembelian dibuat, pengecekan yang sama tetap dipakai (tidak dobel)', json_encode($d['items']));
[$s, $same] = $h('POST', '/deliveries', 'staff2', ['source_type' => 'purchase', 'source_id' => $pb2['id']]);
$T->ok($s === 200 && $same['id'] === $dl['id'], 'Membuka lewat pembelian → pengecekan yang sama');
$before = $onHand($items['Gelas']);
[$s, $d] = $h('POST', "$base/approve", 'admin', []);
$T->ok($s === 200 && $onHand($items['Gelas']) === $before + 50, 'Disetujui setelah pembelian ada → stok bertambah 50', json_encode([$s, $onHand($items['Gelas'])]));

// nothing arrived, cancel, order cancelled in Inventory
[, $pb3] = call($inv, 'POST', '/purchases', 'admin', ['action' => 'submit', 'purchase_date' => $today, 'supplier_id' => $sup['id'], 'invoice_no' => 'N-3', 'lines' => [$buy('Tepung', 'kg', '1', '12000')]]);
[, $dl] = $h('POST', '/deliveries', 'staff', ['source_type' => 'purchase', 'source_id' => $pb3['id']]);
$h('POST', '/deliveries/' . $dl['id'] . '/lines/' . $dl['lines'][0]['id'], 'staff', ['result' => 'missing']);
[$s] = $h('POST', '/deliveries/' . $dl['id'] . '/submit', 'staff', []);
[$s2, $d] = $h('POST', '/deliveries/' . $dl['id'] . '/approve', 'admin', []);
$T->ok($s === 200 && $s2 === 200 && $d['stock_result'] === 'none' && $onHand($items['Tepung']) === 10000.0, 'Tidak ada yang datang: tanpa foto boleh dikirim, stok tidak berubah', json_encode([$s, $s2, $d['stock_result'] ?? $d]));
[, $dl] = $h('POST', '/deliveries', 'staff', ['source_type' => 'purchase', 'source_id' => $pb3['id']]);
[$s] = $h('POST', '/deliveries/' . $dl['id'] . '/cancel', 'staff2', []);
$T->ok($s === 403, 'Pengecekan milik orang lain tidak bisa dibatalkan karyawan', (string) $s);
[$s, $d] = $h('POST', '/deliveries/' . $dl['id'] . '/cancel', 'staff', []);
[, $l] = $h('GET', '/orders');
$T->ok($s === 200 && $d['status'] === 'cancelled' && $l['items'][0]['state'] === 'waiting', 'Batalkan pengecekan → pesanan kembali "belum dicek"', json_encode($l['items']));
[, $dl] = $h('POST', '/deliveries', 'staff', ['source_type' => 'purchase', 'source_id' => $pb3['id']]);
$h('POST', '/deliveries/' . $dl['id'] . '/all-ok', 'staff', []);
$upload('/deliveries/' . $dl['id'] . '/photos');
$h('POST', '/deliveries/' . $dl['id'] . '/submit', 'staff', []);
call($inv, 'POST', '/purchases/' . $pb3['id'] . '/cancel', 'admin', ['note' => 'Batal']);
[$s, , $e] = $h('POST', '/deliveries/' . $dl['id'] . '/approve', 'admin', []);
$T->ok($s === 409 && $e['code'] === 'order_closed', 'Pembelian dibatalkan di Inventory → persetujuan ditolak dengan penjelasan', json_encode([$s, $e, $q('SELECT status FROM inventory_purchases WHERE id = ' . (int) $pb3['id'])]));
[$s] = $h('POST', '/deliveries/' . $dl['id'] . '/cancel', 'admin', []);
$T->ok($s === 200, 'Admin menutup pengecekan yang pesanannya sudah batal');

// ================================================================ counting stock
[$s, $d] = $h('GET', '/counts/current');
$T->ok($s === 200 && $d['status'] === 'new' && $d['lines'] === [] && $d['can_edit'] === false, 'Belum ada bahan yang diatur → tidak ada yang perlu dihitung', json_encode($d));
[$s, $d] = $h('POST', '/check-items', 'admin', ['inventory_item_ids' => [$items['Tepung'], $items['Susu'], $items['Keju']], 'weekdays' => '1234567', 'photo_required' => false]);
$T->ok($s === 201 && count($d['items']) === 3, 'Admin memilih beberapa bahan sekaligus', json_encode([$s, count($d['items'] ?? [])]));
$ci = array_column($d['items'], 'id', 'name');
[$s] = $h('POST', '/check-items', 'admin', ['inventory_item_ids' => [$items['Tepung']]]);
$T->ok($s === 201 && (int) $q('SELECT COUNT(*) FROM stockin_check_items') === 3, 'Bahan yang sudah ada tidak dobel');
$other = (string) ($weekday % 7 + 1);
$h('PUT', '/check-items/' . $ci['Keju'], 'admin', ['weekdays' => $other]);
$h('PUT', '/check-items/' . $ci['Susu'], 'admin', ['photo_required' => true, 'instructions' => 'Hitung botol utuh']);
[$s, $d] = $upload('/check-items/' . $ci['Susu'] . '/example', 'admin', []);
$T->ok($s === 200 && !empty($d['items'][array_search('Susu', array_column($d['items'], 'name'), true)]['example_photo']), 'Admin memasang contoh foto bahan', json_encode($s));
[$s, $d] = $h('GET', '/counts/current');
$T->ok(array_column($d['lines'], 'name') === ['Susu', 'Tepung'] && $d['can_edit'] === true && $d['lines'][0]['system_qty'] === null && $d['lines'][0]['example_photo'] !== null, 'Hari ini hanya bahan yang dijadwalkan; stok sistem tidak ditampilkan (hitung buta)', json_encode($d['lines']));

// attendance rule for registered employees
$pdo->exec("INSERT INTO hr_employees (id, user_id, full_name, email) VALUES (1, 3, 'Staff Uji', 'staff@contoh.test')");
[$s, , $e] = $h('POST', '/counts/current/items/' . $items['Tepung'], 'staff', ['physical_qty' => '9500']);
[, $d] = $h('GET', '/counts/current');
$T->ok($s === 409 && $e['code'] === 'attendance_required' && $d['attendance_required'] === true && $d['can_edit'] === false, 'Karyawan terdaftar harus absen masuk dulu sebelum hitung stok', json_encode($e));
$pdo->exec("INSERT INTO hr_attendance (employee_id, user_id, work_date, clock_in_at, status, status_in) VALUES (1, 3, '$today', UTC_TIMESTAMP(), 'open', 'on_time')");
[$s, $d] = $h('POST', '/counts/current/items/' . $items['Tepung'], 'staff', ['physical_qty' => '9500', 'note' => 'Ditimbang']);
$T->ok($s === 200 && $d['status'] === 'draft' && $d['progress'] === ['done' => 1, 'total' => 2], 'Setelah absen, hitungan tersimpan sebagai draf', json_encode([$s, $d['progress'] ?? $d]));
$h('PUT', '/check-items/' . $ci['Keju'], 'admin', ['weekdays' => '1234567']);
[, $d] = $h('GET', '/counts/current', 'staff2');
$T->ok($d['progress']['total'] === 3, 'Bahan yang ditambahkan Admin di tengah jalan ikut muncul', json_encode($d['progress']));
[$s] = $h('POST', '/counts/current/items/' . $items['Susu'], 'staff', ['physical_qty' => '-1']);
$T->ok($s === 422, 'Jumlah minus ditolak');
[$s] = $h('POST', '/counts/current/items/' . $items['Susu'], 'staff', ['physical_qty' => '4000', 'condition' => 'damaged']);
$T->ok($s === 422, 'Kondisi rusak wajib diberi keterangan');
$h('POST', '/counts/current/items/' . $items['Susu'], 'staff', ['physical_qty' => '5200']);
$h('POST', '/counts/current/items/' . $items['Keju'], 'staff2', ['condition' => 'empty']);
[$s, , $e] = $h('POST', '/counts/current/submit', 'staff', []);
$T->ok($s === 422 && count($e['details']['missing'] ?? $e['missing'] ?? []) === 1, 'Foto wajib belum ada → belum bisa dikirim', json_encode($e));
[$s] = $upload('/counts/current/items/' . $items['Susu'] . '/photos');
[$s2, $d] = $h('POST', '/counts/current/submit', 'staff', ['note' => 'Selesai']);
$T->ok($s === 201 && $s2 === 200 && $d['status'] === 'submitted' && $d['lines'][0]['difference'] === null, 'Hitungan terkirim; karyawan tidak melihat selisih', json_encode([$s, $s2, $d['status'] ?? $d]));
$T->ok($onHand($items['Tepung']) === 10000.0, 'Stok belum berubah sebelum disetujui');
$cid = (int) $d['id'];
[$s, $d] = $h('GET', "/counts/$cid", 'admin');
$diff = array_column($d['lines'], 'difference', 'name');
$T->ok((float) $diff['Tepung'] === -500.0 && (float) $diff['Susu'] === 200.0 && (float) $diff['Keju'] === -2000.0, 'Admin melihat selisih tiap bahan', json_encode($diff));
$kejuLine = (int) array_column($d['lines'], 'line_id', 'name')['Keju'];
[$s] = $h('POST', "/counts/$cid/approve", 'staff2', []);
$T->ok($s === 403, 'Karyawan tidak bisa menyetujui hitungan');
$h('POST', "/counts/$cid/reject", 'admin', ['note' => 'Keju masih ada di kulkas']);
$h('POST', '/counts/current/items/' . $items['Keju'], 'staff', ['physical_qty' => '1900', 'condition' => 'ok']);
[$s, $d] = $h('POST', '/counts/current/submit', 'staff', []);
$T->ok($s === 200 && $d['status'] === 'submitted', 'Diminta hitung ulang → diperbaiki → dikirim ulang', json_encode([$s, $d['status'] ?? $d]));
[$s, $d] = $h('POST', "/counts/$cid/approve", 'admin', ['lines' => [['line_id' => $kejuLine, 'action' => 'ignore']]]);
$T->ok($s === 200 && $d['status'] === 'approved' && $onHand($items['Tepung']) === 9500.0 && $onHand($items['Susu']) === 5200.0 && $onHand($items['Keju']) === 2000.0, 'Disetujui: stok Tepung & Susu disesuaikan, Keju diabaikan sesuai pilihan Admin', json_encode([$s, array_map($onHand, $items)]));
$T->ok((int) $q("SELECT COUNT(*) FROM inventory_adjustments WHERE reason_code = 'count'") === 2 && (int) $q("SELECT COUNT(*) FROM inventory_stock_movements WHERE source_type = 'stock_count'") === 2, 'Penyesuaian resmi tercatat di Inventory (dokumen + buku stok)');
[$s] = $h('POST', "/counts/$cid/approve", 'admin', []);
$T->ok($s === 409 && $onHand($items['Tepung']) === 9500.0, 'Menyetujui dua kali ditolak');
$T->ok((float) $q('SELECT SUM(qty_change) FROM inventory_stock_movements WHERE item_id = ' . $items['Tepung']) === $onHand($items['Tepung']), 'Jumlah buku stok = saldo stok');

// ================================================================ quick reports
[$s, $d] = $h('GET', '/items');
$T->ok($s === 200 && count($d['items']) === 4 && !isset($d['items'][0]['on_hand']) && in_array('kg', $d['units'], true), 'Karyawan memilih barang dari daftar (tanpa angka stok)');
$key = idem();
[$s, $r] = call($stock, 'POST', '/reports', 'staff', ['kind' => 'empty', 'inventory_item_id' => (string) $items['Gelas'], 'request_key' => $key, 'photo_live' => '1'], [], photo("$storage/tmp"));
[$s2, $r2] = $h('POST', '/reports', 'staff', ['kind' => 'empty', 'inventory_item_id' => $items['Gelas'], 'request_key' => $key]);
$T->ok($s === 201 && count($r['photos']) === 1 && $r2['id'] === $r['id'] && (int) $q('SELECT COUNT(*) FROM stockin_reports') === 1, 'Lapor "Habis" dengan foto; tombol ditekan dua kali tidak membuat dua laporan', json_encode([$s, $r, $s2]));
// The photo goes ahead of the report ("staged").
$k = idem();
[$s, $st] = $upload('/uploads', 'staff', ['photo_live' => '1', 'upload_key' => $k]);
[$s2, $st2] = $upload('/uploads', 'staff', ['photo_live' => '1', 'upload_key' => $k]);
$T->ok($s === 201 && $s2 === 201 && $st['id'] === $st2['id'] && (int) $q("SELECT COUNT(*) FROM stockin_photos WHERE owner_type = 'staged'") === 1, 'Foto laporan dikirim lebih dulu, sekali saja', json_encode([$s, $st, $s2]));
[$a] = $h('GET', '/photos/' . $st['id'], 'staff');
[$b] = $h('GET', '/photos/' . $st['id'], 'staff2');
$T->ok($a === 200 && $b === 404, 'Foto yang belum dipakai hanya terlihat oleh pengirimnya', json_encode([$a, $b]));
$body = ['kind' => 'damaged', 'inventory_item_id' => $items['Keju'], 'qty' => '10', 'photo_id' => $st['id']];
[$s, , $e] = $h('POST', '/reports', 'staff2', $body + ['request_key' => idem()]);
$T->ok($s === 409 && $e['code'] === 'photo_unavailable', 'Foto milik orang lain tidak bisa dipakai dengan mengganti nomornya', json_encode([$s, $e]));
$rk = idem();
[$s, $rp] = $h('POST', '/reports', 'staff', $body + ['request_key' => $rk]);
[$s2, $r2] = $h('POST', '/reports', 'staff', $body + ['request_key' => $rk]);
$T->ok($s === 201 && count($rp['photos']) === 1 && $rp['photos'][0]['id'] === $st['id'] && $r2['id'] === $rp['id'], 'Laporan memakai foto yang sudah terkirim; kirim ganda tetap satu laporan', json_encode([$s, $rp, $s2]));
[$s] = $h('POST', '/reports', 'staff', $body + ['request_key' => idem()]);
[, $x] = $h('DELETE', '/uploads/' . $st['id'], 'staff');
$T->ok($s === 409 && $x['removed'] === false && (int) $q('SELECT COUNT(*) FROM stockin_photos WHERE id = ' . (int) $st['id']) === 1, 'Foto yang sudah terpakai tidak bisa dipakai lagi atau dihapus lewat antrean', json_encode([$s, $x]));
$pdo->prepare('DELETE FROM stockin_reports WHERE id = ?')->execute([(int) $rp['id']]);
[, $old] = $upload('/uploads', 'staff', ['upload_key' => idem()]);
$pdo->prepare("UPDATE stockin_photos SET created_at = '2026-01-01 00:00:00' WHERE id IN (?, ?)")->execute([(int) $old['id'], (int) $st['id']]);
[, $new] = $upload('/uploads', 'staff', ['upload_key' => idem()]);
$T->ok((int) $q('SELECT COUNT(*) FROM stockin_photos WHERE id = ' . (int) $old['id']) === 0 && (int) $q('SELECT COUNT(*) FROM stockin_photos WHERE id = ' . (int) $st['id']) === 1, 'Foto tak terpakai dibersihkan setelah sehari; foto terpakai tetap ada');
[, $x] = $h('DELETE', '/uploads/' . $new['id'], 'staff2');
[, $y] = $h('DELETE', '/uploads/' . $new['id'], 'staff');
$T->ok($x['removed'] === false && $y['removed'] === true, 'Foto antrean hanya bisa dihapus pengirimnya');
$bad = "$storage/tmp/bukan-foto.jpg";
file_put_contents($bad, '<?php echo 1;');
[$s] = call($stock, 'POST', '/uploads', 'staff', ['upload_key' => idem()], [], ['file' => ['name' => 'a.jpg', 'type' => 'image/jpeg', 'tmp_name' => $bad, 'error' => 0, 'size' => 13]]);
$T->ok($s === 422, 'Berkas yang bukan foto ditolak', (string) $s);
$damaged = static fn (array $f, string $who = 'staff', bool $photo = true): array => call($stock, 'POST', '/reports', $who, $f + ['kind' => 'damaged', 'request_key' => idem(), 'photo_live' => '1'], [], $photo ? photo("$storage/tmp") : []);
[$s, , $e] = $damaged(['inventory_item_id' => $items['Keju'], 'qty' => '200'], 'staff', false);
$T->ok($s === 422, 'Lapor rusak wajib foto', json_encode($e));
[$s, , $e] = $damaged(['inventory_item_id' => $items['Keju']]);
[$s2, , $e2] = $damaged(['inventory_item_id' => $items['Keju'], 'qty' => '0']);
[$s3, , $e3] = $damaged(['item_name' => 'Roti sisa', 'qty' => '2']);
$T->ok($s === 422 && isset($e['fields']['qty']) && $s2 === 422 && isset($e2['fields']['qty']) && $s3 === 422 && isset($e3['fields']['unit_code']), 'Barang rusak: jumlah dan satuan wajib, jumlah nol ditolak', json_encode([$e, $e2, $e3]));
[$s, $w] = $damaged(['inventory_item_id' => $items['Keju'], 'qty' => '200', 'unit_code' => 'pcs', 'note' => 'Berjamur']);
$T->ok($s === 201 && $w['unit'] === 'g' && $w['qty'] === '200' && $w['business_date'] === $today && $w['outlet_id'] === 1 && $w['waste'] === null && !str_contains(json_encode($w), '90000'), 'Satuan ikut master data; karyawan tidak melihat nilai rupiah', json_encode($w));
[, $wa] = $h('GET', '/reports/' . $w['id'], 'admin');
$T->ok($wa['waste']['value'] === 18000 && $wa['waste']['source'] === 'purchase' && $wa['waste']['needs_cost'] === false, 'Nilai kerugian = 200 g × harga beli terakhir (Rp90.000/kg) = Rp18.000', json_encode($wa['waste']));
$T->ok($onHand($items['Keju']) === 2000.0, 'Laporan rusak tidak mengubah stok');
[$s, $wo] = $damaged(['item_name' => 'Roti sisa', 'qty' => '3', 'unit_code' => 'pcs']);
[, $need] = $h('GET', '/reports', 'admin', null, ['status' => 'need_cost']);
$T->ok($s === 201 && array_column($need['items'], 'id') === [$wo['id']], 'Barang tanpa harga ditandai perlu dilengkapi Admin (nilai tidak dikarang)', json_encode(array_column($need['items'], 'id')));
[$s] = $h('POST', '/reports/' . $wo['id'] . '/cost', 'staff', ['price' => '1000', 'unit' => 'pcs']);
$T->ok($s === 403, 'Karyawan tidak bisa mengisi harga');
[$s, $wc] = $h('POST', '/reports/' . $wo['id'] . '/cost', 'admin', ['price' => '2500', 'unit' => 'pcs']);
$T->ok($s === 200 && $wc['waste']['value'] === 7500 && $wc['waste']['needs_cost'] === false, 'Admin melengkapi harga: 3 × Rp2.500 = Rp7.500', json_encode($wc['waste'] ?? null));
[$s, , $e] = $h('PUT', '/reports/' . $w['id'], 'staff', ['inventory_item_id' => $items['Keju'], 'qty' => '100']);
$T->ok($s === 422 && isset($e['fields']['reason']), 'Koreksi wajib alasan');
[$s] = $h('PUT', '/reports/' . $w['id'], 'staff2', ['inventory_item_id' => $items['Keju'], 'qty' => '100', 'reason' => 'x']);
$T->ok($s === 404, 'Laporan orang lain tidak bisa dikoreksi karyawan lain');
[$s, $wk] = $h('PUT', '/reports/' . $w['id'], 'staff', ['inventory_item_id' => $items['Keju'], 'qty' => '100', 'reason' => 'Salah timbang']);
[, $wa] = $h('GET', '/reports/' . $w['id'], 'admin');
$T->ok($s === 200 && $wk['qty'] === '100' && $wa['waste']['value'] === 9000 && (int) $q("SELECT COUNT(*) FROM stockin_audit_logs WHERE action = 'report.corrected'") === 1, 'Pelapor mengoreksi jumlah di hari yang sama; nilai ikut berubah dan tercatat', json_encode($wa['waste']));
[$s, $wx] = $h('POST', '/reports/' . $wo['id'] . '/cancel', 'admin', ['reason' => 'Ternyata masih layak']);
[$s2] = $h('POST', '/reports/' . $wo['id'] . '/cancel', 'admin', ['reason' => 'lagi']);
$T->ok($s === 200 && $wx['status'] === 'cancelled' && $s2 === 200 && (int) $q("SELECT COUNT(*) FROM stockin_audit_logs WHERE action = 'report.cancelled'") === 1, 'Laporan dibatalkan dengan alasan; ditekan dua kali tetap satu pembatalan');
$T->ok((int) $q('SELECT COUNT(*) FROM stockin_reports WHERE id = ' . (int) $wo['id']) === 1, 'Laporan yang dibatalkan tetap tersimpan');
// a session that started yesterday and is still open keeps its date
$yday = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
$pdo->exec("UPDATE hr_attendance SET work_date = '$yday' WHERE user_id = 3");
[$s, $wy] = $damaged(['inventory_item_id' => $items['Keju'], 'qty' => '10']);
$T->ok($s === 201 && $wy['business_date'] === $yday, 'Sesi kerja yang belum ditutup: laporan tetap masuk tanggal operasional sesi itu', json_encode($wy['business_date'] ?? null));
$pdo->exec("UPDATE hr_attendance SET work_date = '$today' WHERE user_id = 3");
[$s, , $e] = $h('POST', '/reports', 'staff', ['kind' => 'low', 'item_name' => 'Tisu', 'request_key' => idem()]);
$T->ok($s === 201, 'Barang yang tidak ada di daftar bisa ditulis sendiri', json_encode($e));
[, $mine] = $h('GET', '/reports', 'staff2');
[, $all] = $h('GET', '/reports', 'admin');
$T->ok($mine['total'] === 0 && $all['total'] === 5, 'Karyawan hanya melihat laporannya sendiri; Admin melihat semua');
[$s] = $h('POST', '/reports/' . $r['id'] . '/done', 'staff', []);
$T->ok($s === 403, 'Karyawan tidak bisa menandai selesai');
[$s, $d] = $h('POST', '/reports/' . $r['id'] . '/done', 'admin', ['note' => 'Sudah dipesan']);
$T->ok($s === 200 && $d['status'] === 'done' && $d['done_note'] === 'Sudah dipesan', 'Admin menandai laporan selesai dengan jawaban');

// ================================================================ two outlets
$pdo->exec("INSERT INTO outlets (id, name, timezone, sort_order) VALUES (2, 'Cabang Dua', 'Asia/Makassar', 20)");
$pdo->exec('INSERT IGNORE INTO app_users (id, email, full_name, role_id, status) SELECT x.id, x.e, x.e, (SELECT MIN(id) FROM roles), \'active\' FROM (SELECT 2 id, \'a@x\' e UNION SELECT 3, \'b@x\' UNION SELECT 4, \'c@x\') x');
$pdo->exec('INSERT INTO user_outlets (user_id, outlet_id) VALUES (2, 1), (2, 2), (3, 1), (4, 2)');
[$s, $d] = $h('GET', '/reports/' . $w['id'], 'staff', null, ['outlet' => '2']);
$T->ok($s === 403, 'Karyawan cabang 1 meminta data cabang 2 → ditolak backend', (string) $s);
[, $l1] = $h('GET', '/reports', 'admin', null, ['outlet' => '1']);
[, $l2] = $h('GET', '/reports', 'admin', null, ['outlet' => '2']);
$T->ok($l1['total'] === 5 && $l2['total'] === 0, 'Laporan cabang 1 tidak muncul di cabang 2', json_encode([$l1['total'], $l2['total']]));
[$s] = $h('GET', '/reports/' . $w['id'], 'admin', null, ['outlet' => '2']);
[$s2] = $h('GET', "/counts/$cid", 'admin', null, ['outlet' => '2']);
$T->ok($s === 404 && $s2 === 404, 'Membuka data cabang lain lewat nomornya → tidak ditemukan');
[$s, , $e] = call($stock, 'POST', '/reports', 'admin', ['kind' => 'empty', 'item_name' => 'Es', 'request_key' => idem()], ['outlet' => 'all']);
$T->ok($s === 409 && $e['code'] === 'outlet_required', 'Menyimpan saat melihat "Semua cabang" ditolak: pilih satu cabang dulu', json_encode($e));
[$s, $d] = $h('GET', '/reports', 'admin', null, ['outlet' => 'all']);
$T->ok($s === 200 && $d['total'] === 5, 'Admin dua cabang dapat melihat semuanya sekaligus');

// ================================================================ settings, activity
[$s, $d] = $h('PUT', '/settings', 'admin', ['count_requires_attendance' => false, 'delivery_photo_required' => false]);
$T->ok($s === 200 && $d['values']['delivery_photo_required'] === false, 'Admin mengubah aturan');
[$s] = $h('PUT', '/settings', 'admin', ['photo_max_mb' => 99]);
$T->ok($s === 422, 'Nilai di luar batas ditolak');
[$s, $d] = $h('GET', '/activity', 'owner', null, ['group' => 'delivery']);
$T->ok($s === 200 && $d['total'] >= 10 && $d['items'][0]['label'] !== '', 'Riwayat aktivitas terbaca', json_encode([$s, $d['total'] ?? $d]));
[$s, $d] = $h('GET', '/deliveries', 'admin');
$T->ok($s === 200 && $d['total'] >= 5 && isset($d['items'][0]['problems']), 'Riwayat barang datang terbaca', json_encode([$s, $d['total'] ?? $d]));
[$s, $d] = $h('GET', '/counts', 'staff');
$T->ok($s === 200 && $d['items'][0]['with_difference'] === null, 'Riwayat hitung stok karyawan tidak membocorkan selisih');
$T->ok(glob("$storage/logs/app-*.log") === [], 'Tidak ada error server selama pengujian', implode("\n", array_map('file_get_contents', glob("$storage/logs/app-*.log"))));

$T->finish();

function importSql(PDO $pdo, string $sql): void
{
    $buf = '';
    $inQuote = false;
    foreach (preg_split('/\r?\n/', $sql) as $line) {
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
