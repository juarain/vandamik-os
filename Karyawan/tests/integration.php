<?php

/**
 * End-to-end integration tests for Van Damik Karyawan on ONE real MariaDB/MySQL database together
 * with the REAL Portal schema, Inventory & Purchase, POS and Stock Input apps (stock, cashier shifts and
 * stock counts are made through their own APIs), and the real authentication path (Portal session token → Portal API
 * /v1/access/check over HTTP, answered by tests/fake-portal.php). Creates and drops its own database.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
 *
 * The business timezone is chosen so that local time is 10:xx while the test runs: schedules at
 * 09:00 (late) and 11:00 (on time) then give the same result at any hour of the day.
 */

declare(strict_types=1);

const PORTAL_PORT = 8199;
$root = dirname(__DIR__, 2);
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$rootUser = getenv('DB_ROOT_USER') ?: 'root';
$rootPass = getenv('DB_ROOT_PASSWORD') ?: '';
$dbName = 'vdos_hr_' . bin2hex(random_bytes(3));
$storage = sys_get_temp_dir() . '/vdos-hr-test-' . bin2hex(random_bytes(3));
foreach (['cache', 'logs', 'ratelimit', 'uploads/hr', 'uploads/stock', 'uploads/qris', 'tmp'] as $d) {
    mkdir("$storage/$d", 0777, true);
}

// Local time 10:xx: offset o hours from UTC with o in [-12, +11].
$o = ((10 - (int) gmdate('G') + 12) % 24 + 24) % 24 - 12;
$tzName = $o === 0 ? 'UTC' : 'Etc/GMT' . ($o > 0 ? '-' : '+') . abs($o);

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
    "$root/POS/database/install.sql",
    "$root/Stock-Input/database/install.sql",
] as $file) {
    importSql($pdo, (string) file_get_contents($file));
}
// Portal accounts with the same ids as the fake Portal API.
$roleId = static fn (string $k): int => (int) $pdo->query("SELECT id FROM roles WHERE role_key = '$k'")->fetchColumn();
foreach ([[1, 'owner', 'Owner Uji', 'owner'], [2, 'admin', 'Admin Uji', 'admin'], [3, 'staff', 'Staff Uji', 'staff'], [4, 'staff2', 'Staff Kedua', 'staff'], [5, 'noabs', 'Staff Tanpa Akses', 'staff'], [6, 'newbie', 'Staff Baru', 'staff']] as [$id, $who, $name, $role]) {
    $pdo->prepare("INSERT INTO app_users (id, email, full_name, role_id, status) VALUES (?, ?, ?, ?, 'active')")->execute([$id, "$who@contoh.test", $name, $roleId($role)]);
}
$pdo->exec('INSERT IGNORE INTO user_outlets (user_id, outlet_id) SELECT id, 1 FROM app_users'); // what the Portal migration does
$pdo->prepare('UPDATE outlets SET timezone = ?')->execute([$tzName]);

// Staff Uji and Staff Kedua also have the Stock Input app in the Portal.
$pdo->exec("UPDATE modules SET status = 'active', url = 'https://stock.vandamik.test' WHERE module_key = 'stock_input'");
$pdo->exec("INSERT INTO user_module_permissions (user_id, module_id) SELECT u.id, m.id FROM app_users u JOIN modules m ON m.module_key = 'stock_input' WHERE u.id IN (3, 4)");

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
putenv("APP_TIMEZONE=$tzName");
putenv("STORAGE_PATH=$storage");
putenv("INVENTORY_APP_PATH=$root/Inventory-Purchase");
foreach (['INV_ENV_FILE', 'POS_ENV_FILE', 'HR_ENV_FILE', 'STOCK_ENV_FILE'] as $k) {
    putenv("$k=" . __DIR__ . '/none.env');
}
require "$root/Inventory-Purchase/src/bootstrap.php";
require "$root/POS/src/bootstrap.php";
require "$root/Stock-Input/src/bootstrap.php";
require dirname(__DIR__) . '/src/bootstrap.php';

$inv = new VanDamik\Inventory\App();
$pos = new VanDamik\Pos\App();
$hr = new VanDamik\Karyawan\App();
$stock = new VanDamik\StockInput\App();
$tz = new DateTimeZone($tzName);
$today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
echo "Zona waktu uji: $tzName (jam lokal " . (new DateTimeImmutable('now', $tz))->format('H:i') . ", tanggal $today)\n\n";

/** @return array{0: int, 1: mixed, 2: array<string, mixed>} [status, data, error] */
function call(object $app, string $method, string $path, ?string $who, ?array $body = null, array $query = [], array $files = []): array
{
    $ns = match (true) {
        $app instanceof VanDamik\Pos\App => 'VanDamik\\Pos\\Core\\',
        $app instanceof VanDamik\Inventory\App => 'VanDamik\\Inventory\\Core\\',
        $app instanceof VanDamik\StockInput\App => 'VanDamik\\StockInput\\Core\\',
        default => 'VanDamik\\Karyawan\\Core\\',
    };
    $headers = ['content-type' => $files ? 'multipart/form-data' : 'application/json', 'user-agent' => $GLOBALS['device'] ?? 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Mobile Safari/537.36'] + ($GLOBALS['extraHeaders'] ?? []);
    if ($who !== null) {
        $headers['authorization'] = 'Bearer ' . token($who);
    }
    $class = $ns . 'Request';
    $query = array_map('strval', $query);
    $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'karyawan.vandamik.test'];
    $req = $files
        ? new $class($method, $path, $query, $headers, '', $server, $files, array_map('strval', $body ?? []))
        : new $class($method, $path, $query, $headers, $body === null ? '' : (string) json_encode($body), $server);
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
$h = static fn (string $method, string $path, ?string $who = 'admin', ?array $body = null, array $query = []): array => call($hr, $method, $path, $who, $body, $query);
$upload = static fn (string $path, string $who = 'staff', array $fields = []): array => call($hr, 'POST', $path, $who, $fields, [], photo("$storage/tmp"));
$clock = static fn (string $dir, string $who, array $fields = []): array => call($hr, 'POST', "/attendance/clock-$dir", $who, $fields + ['photo_live' => '1'], [], photo("$storage/tmp"));
$sk = static fn (string $method, string $path, string $who = 'staff', ?array $body = null): array => call($stock, $method, $path, $who, $body);
$setting = static function (array $values) use ($h): void {
    [$s, $d, $e] = $h('PUT', '/settings', 'owner', $values);
    if ($s !== 200) {
        throw new RuntimeException('settings: ' . json_encode($e));
    }
};
$codes = static fn (array $list): array => array_column($list, 'code');
$step = static function (array $flow, string $key): ?array {
    foreach ([...$flow['opening'], ...($flow['closing']['steps'] ?? [])] as $s) {
        if ($s['key'] === $key) {
            return $s;
        }
    }

    return null;
};

// ================================================================ install & access
[$s, $d] = $h('GET', '/health', null);
$T->ok($s === 200 && $d['schema'] === 'ok' && $d['tables'] === ['portal' => 'ok', 'inventory' => 'ok', 'pos' => 'ok'], 'Skema Karyawan terpasang otomatis; tabel Portal, Inventory & POS terbaca', json_encode($d));
$settingsBefore = (int) $q('SELECT COUNT(*) FROM hr_settings');
$migrationsBefore = (int) $q('SELECT COUNT(*) FROM hr_migrations');
importSql($pdo, (string) file_get_contents(dirname(__DIR__) . '/database/install.sql'));
importSql($pdo, (string) file_get_contents(dirname(__DIR__) . '/database/install.sql'));
$T->ok((int) $q('SELECT COUNT(*) FROM hr_settings') === $settingsBefore && (int) $q('SELECT COUNT(*) FROM hr_migrations') === $migrationsBefore, 'install.sql aman diimpor ulang (pengaturan tidak dobel)');
$T->ok((int) $q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE 'hr\\_%')") >= 17, 'Semua tabel memakai awalan hr_ (tidak menyentuh tabel modul lain)');

[$s, , $e] = $h('GET', '/today', null);
$T->ok($s === 401, 'Tanpa sesi Portal → 401', (string) $s);
[$s, , $e] = $h('GET', '/today', 'noabs');
$T->ok($s === 403, 'Akun tanpa akses modul Karyawan di Portal → 403', json_encode([$s, $e]));
foreach ([['GET', '/employees'], ['GET', '/settings'], ['GET', '/admin/overview'], ['GET', '/payroll/runs'], ['POST', '/checklists'], ['POST', '/overrides']] as [$m, $p]) {
    [$s] = $h($m, $p, 'staff', $m === 'POST' ? ['kind' => 'opening', 'title' => 'x'] : null);
    $T->ok($s === 403, "Karyawan ditolak backend: $m $p → 403", (string) $s);
}
[$s, $d] = $h('GET', '/today', 'staff');
$T->ok($s === 200 && ($d['not_employee'] ?? false) === true, 'Akun yang belum didaftarkan sebagai karyawan melihat pesan "belum terdaftar"');
[$s, , $e] = $h('POST', '/attendance/clock-in', 'staff', []);
$T->ok($s === 409 && $e['code'] === 'not_employee', 'Absen ditolak bila belum terdaftar sebagai karyawan', json_encode($e));

foreach (['owner', 'admin'] as $who) {
    [$s, , $e] = $clock('in', $who);
    $T->ok($s === 403, "Akun $who ditolak absen: hanya untuk mengelola, bukan karyawan", json_encode([$s, $e]));
}
[$s] = $h('GET', '/stock/current', 'staff');
$T->ok($s === 404, 'Pemeriksaan stok sudah tidak ada di Karyawan (pindah ke Stock Input)', (string) $s);

// ================================================================ employees, schedule, pay
[$s, $d] = $h('GET', '/employees/portal-users');
$T->ok($s === 200 && count($d['items']) === 4 && !in_array('Owner Uji', array_column($d['items'], 'full_name'), true), 'Admin melihat daftar akun Portal untuk ditautkan (tanpa akun Owner/Admin)', (string) count($d['items'] ?? []));
[$s, $staff] = $h('POST', '/employees', 'admin', ['user_id' => 3, 'position' => 'Kasir', 'start_date' => $today, 'pay_type' => 'daily', 'pay_amount' => '100000',
    'late_deduction_mode' => 'per_late', 'late_deduction_amount' => '10000', 'overtime_enabled' => true, 'overtime_rate' => '20000', 'overtime_after_minutes' => 30]);
$T->ok($s === 201 && $staff['full_name'] === 'Staff Uji', 'Admin menambah karyawan dari akun Portal (nama ikut Portal)', json_encode([$s, $staff]));
[$s, $staff2] = $h('POST', '/employees', 'admin', ['user_id' => 4, 'position' => 'Barista', 'start_date' => $today, 'pay_type' => 'monthly', 'pay_amount' => '3000000', 'uses_cashier' => false, 'overtime_enabled' => false]);
$T->ok($s === 201 && $staff2['uses_cashier'] === false, 'Karyawan baru dengan pilihan "bukan kasir" tersimpan (nilai ya/tidak)', json_encode([$s, $staff2]));
[$s, , $e] = $h('POST', '/employees', 'admin', ['user_id' => 3]);
$T->ok($s === 409 && $e['code'] === 'already_employee', 'Satu akun tidak bisa didaftarkan dua kali');
[$s, , $e] = $h('POST', '/employees', 'admin', ['user_id' => 2]);
$T->ok($s === 422, 'Akun Admin tidak bisa didaftarkan sebagai karyawan', json_encode($e));
[$s, , $e] = $h('POST', '/employees', 'admin', ['user_id' => 99]);
$T->ok($s === 422, 'Akun Portal yang tidak ada ditolak');
[$s, , $e] = $h('PUT', '/employees/' . $staff['id'], 'admin', ['pay_amount' => '-5']);
$T->ok($s === 422, 'Nominal gaji negatif ditolak');

$week = static fn (string $start, string $end, bool $open, bool $close): array => array_map(static fn (int $d): array => ['weekday' => $d, 'start_time' => $start, 'end_time' => $end, 'opening_duty' => $open, 'closing_duty' => $close], range(1, 7));
[$s, , $e] = $h('PUT', '/employees/' . $staff['id'] . '/schedule', 'admin', ['days' => [['weekday' => 1, 'start_time' => '25:00', 'end_time' => '17:00']]]);
$T->ok($s === 422, 'Jadwal dengan jam tidak valid ditolak');
[$s, $d] = $h('PUT', '/employees/' . $staff['id'] . '/schedule', 'admin', ['days' => $week('09:00', '17:00', true, true)]);
$T->ok($s === 200 && count($d['schedule']) === 7, 'Jadwal mingguan tersimpan (09:00–17:00, tugas buka & tutup)');
$h('PUT', '/employees/' . $staff2['id'] . '/schedule', 'admin', ['days' => $week('11:00', '19:00', false, false)]);
[$s, $d] = $h('POST', '/employees/' . $staff['id'] . '/components', 'admin', ['name' => 'Uang makan', 'kind' => 'allowance', 'basis' => 'per_present_day', 'amount' => '15000']);
$T->ok($s === 200, 'Komponen gaji (uang makan per hari hadir) tersimpan', json_encode($d));

// ================================================================ checklists & stock items
[$s, $lampu] = $h('POST', '/checklists', 'admin', ['kind' => 'opening', 'title' => 'Nyalakan lampu & AC', 'category' => 'Ruangan', 'is_required' => true, 'photo_required' => false]);
[$s, $etalase] = $h('POST', '/checklists', 'admin', ['kind' => 'opening', 'title' => 'Foto etalase', 'category' => 'Display', 'is_required' => true, 'photo_required' => true, 'photo_min' => 1]);
[$s, $wifi] = $h('POST', '/checklists', 'admin', ['kind' => 'opening', 'title' => 'Cek wifi', 'is_required' => false, 'photo_required' => false]);
[$s, $kunci] = $h('POST', '/checklists', 'admin', ['kind' => 'closing', 'title' => 'Kunci pintu & rolling door', 'is_required' => true, 'photo_required' => true]);
$T->ok($s === 201 && isset($lampu['id'], $etalase['id'], $kunci['id']), 'Admin membuat checklist buka & tutup toko (wajib/opsional/foto wajib)', json_encode([$s, $kunci]));
[$s, $d] = $upload('/checklists/' . $etalase['id'] . '/example', 'admin');
[$s2, $list] = $h('GET', '/checklists/opening', 'staff');
$ex = array_values(array_filter($list['items'] ?? [], static fn ($i) => $i['id'] === $etalase['id']))[0] ?? [];
$T->ok($s === 200 && $s2 === 200 && !empty($ex['example_photo']), 'Admin mengunggah contoh foto; karyawan melihat contoh foto di checklist', json_encode([$s, $s2, $ex]));
[$s] = call($hr, 'GET', '/' . $ex['example_photo'], 'staff');
$T->ok($s === 200, 'Karyawan bisa membuka contoh foto');

[, $u] = call($inv, 'GET', '/units', 'admin');
$unit = array_column($u, 'id', 'code');
[, $tepung] = call($inv, 'POST', '/items', 'admin', ['name' => 'Tepung', 'base_unit_id' => $unit['g']]);
[, $sup] = call($inv, 'POST', '/suppliers', 'admin', ['name' => 'Toko Makmur']);
[$s] = call($inv, 'POST', '/purchases', 'admin', ['action' => 'receive', 'idempotency_key' => idem(), 'purchase_date' => $today, 'supplier_id' => $sup['id'], 'invoice_no' => 'N-1',
    'lines' => [['item_id' => $tepung['id'], 'unit_ref' => 'u:' . $unit['kg'], 'qty' => '1', 'unit_price' => '20000']]]);
$onHand = static fn (): string => (string) $q('SELECT on_hand FROM inventory_stock_balances WHERE item_id = ' . (int) $tepung['id']);
$T->ok($s === 201 && (float) $onHand() === 1000.0, 'Inventory: stok Tepung 1.000 g dari pembelian', $onHand());
[$s, $d] = $sk('POST', '/check-items', 'admin', ['inventory_item_ids' => [$tepung['id']], 'weekdays' => '1234567', 'photo_required' => true]);
$T->ok($s === 201, 'Stock Input: Admin memilih bahan yang wajib dihitung karyawan setiap hari', json_encode([$s, $d]));

// ================================================================ flow: before clock-in
[, $t] = $h('GET', '/today', 'staff');
$f = $t['flow'] ?? [];
$T->ok(($f['status']['code'] ?? '') === 'not_clocked_in' && $f['can']['clock_in'] === true && array_map(static fn ($x) => $x['key'] . ':' . $x['no'] . '/' . $x['total'] . ':' . $x['state'], $f['opening'])
    === ['clock_in:1/3:current', 'open_cashier:2/3:blocked', 'opening_report:3/3:blocked'], 'Buka toko: langkah 1 dari 3 absen masuk aktif, dua langkah berikutnya menunggu', json_encode($f['opening'] ?? $t));
$T->ok($f['closing']['allowed'] === false && $f['closing']['steps'] === null, 'Sebelum bertugas, data tutup toko tidak dikirim ke HP karyawan');
[$s, , $e] = $h('POST', '/reports/opening/items/' . $lampu['id'], 'staff', ['checked' => true]);
$T->ok($s === 409 && $e['code'] === 'attendance_required', 'Laporan buka toko ditolak sebelum absen masuk');
[$s, , $e] = call($pos, 'POST', '/shifts', 'staff', ['opening_cash' => '200000']);
$T->ok($s === 409 && $e['code'] === 'attendance_required', 'POS: buka kasir ditolak sebelum absen masuk', json_encode([$s, $e]));
[$s, , $e] = $sk('POST', '/counts/current/items/' . $tepung['id'], 'staff', ['physical_qty' => '5']);
$T->ok($s === 409 && $e['code'] === 'attendance_required', 'Stock Input: hitung stok tidak bisa diisi sebelum absen masuk');

// ================================================================ clock in: photo, location, working hours
[$s, , $e] = $h('POST', '/attendance/clock-in', 'staff', []);
$T->ok($s === 409 && $e['code'] === 'photo_required', 'Absen tanpa foto wajah ditolak', json_encode([$s, $e]));
[$s, , $e] = $h('PUT', '/settings', 'admin', ['location_enabled' => true]);
$T->ok($s === 422 && isset(($e['details']['fields'] ?? $e['fields'] ?? [])['location_enabled']), 'Aturan lokasi tidak bisa dinyalakan sebelum titik toko diisi', json_encode($e));
$setting(['location_enabled' => true, 'location_lat' => '-5.147665', 'location_lng' => '119.432732', 'location_radius_m' => 100]);
[$s, , $e] = $clock('in', 'staff');
$T->ok($s === 409 && $e['code'] === 'location_required', 'Absen tanpa lokasi GPS ditolak', json_encode([$s, $e]));
[$s, , $e] = $clock('in', 'staff', ['lat' => '-5.157665', 'lng' => '119.432732', 'accuracy' => '10']);
$T->ok($s === 409 && $e['code'] === 'outside_location' && (int) $q('SELECT COUNT(*) FROM hr_attendance') === 0, 'Absen 1,1 km dari toko ditolak', json_encode([$s, $e]));
[$s, , $e] = $clock('in', 'staff', ['lat' => '-5.147665', 'lng' => '119.432732', 'accuracy' => '5000']);
$T->ok($s === 409 && $e['code'] === 'gps_inaccurate', 'Sinyal GPS yang sangat tidak akurat ditolak', json_encode([$s, $e]));
[$s, , $e] = $clock('in', 'staff', ['lat' => 'abc', 'lng' => '119.432732', 'accuracy' => '10']);
$T->ok(in_array($s, [409, 422], true), 'Lokasi yang tidak valid ditolak', json_encode([$s, $e]));
[$s, $d] = $h('POST', '/attendance/check-location', 'staff', ['lat' => -5.147865, 'lng' => 119.432732, 'accuracy' => 12]);
$T->ok($s === 200 && ($d['ok'] ?? null) === true && $d['distance_m'] >= 20 && $d['distance_m'] <= 25, 'Cek lokasi: ±22 m dari toko → boleh absen', json_encode([$s, $d]));
$h('PUT', '/employees/' . $staff2['id'] . '/schedule', 'admin', ['days' => $week('13:00', '19:00', false, false)]);
[$s, , $e] = $clock('in', 'staff2', ['lat' => '-5.147865', 'lng' => '119.432732', 'accuracy' => '12']);
$T->ok($s === 409 && $e['code'] === 'too_early', 'Absen lebih dari 1 jam sebelum jam kerja ditolak', json_encode([$s, $e]));
$h('PUT', '/employees/' . $staff2['id'] . '/schedule', 'admin', ['days' => $week('05:00', '08:00', false, false)]);
[$s, , $e] = $clock('in', 'staff2', ['lat' => '-5.147865', 'lng' => '119.432732', 'accuracy' => '12']);
$T->ok($s === 409 && $e['code'] === 'too_late', 'Absen masuk setelah jam kerja selesai ditolak', json_encode([$s, $e]));
$h('PUT', '/employees/' . $staff2['id'] . '/schedule', 'admin', ['days' => $week('11:00', '19:00', false, false)]);

// ================================================================ clock in (late, server time)
$before = gmdate('Y-m-d H:i:s');
[$s, $att] = $clock('in', 'staff', ['clock_in_at' => '2020-01-01 07:00:00', 'note' => 'Hadir', 'lat' => '-5.147865', 'lng' => '119.432732', 'accuracy' => '12']);
$T->ok($s === 200 && $att['status_in'] === 'late' && $att['late_minutes'] >= 60, 'Absen masuk setelah jam 09:00 → status Terlambat, menit keterlambatan dihitung dari jam jadwal', json_encode($att));
$T->ok($s === 200 && $att['clock_in_at'] >= $before && $att['clock_in_at'] <= gmdate('Y-m-d H:i:s'), 'Jam absen memakai waktu server (jam kiriman perangkat diabaikan)', $att['clock_in_at'] ?? '');
$T->ok(($att['in']['photo'] ?? null) !== null && $att['in']['photo_live'] === true && $att['in']['distance_m'] >= 20 && $att['in']['distance_m'] <= 25, 'Foto wajah, jarak dari toko, dan tanda "kamera langsung" tersimpan di absensi', json_encode($att['in'] ?? null));
[$s] = call($hr, 'GET', '/' . ($att['in']['photo'] ?? ''), 'staff');
[$s2] = call($hr, 'GET', '/' . ($att['in']['photo'] ?? ''), 'staff2');
[$s3] = call($hr, 'GET', '/' . ($att['in']['photo'] ?? ''), 'admin');
$T->ok($s === 200 && $s2 !== 200 && $s3 === 200, 'Foto absen hanya bisa dilihat pemiliknya dan Admin', json_encode([$s, $s2, $s3]));
[$s, , $e] = $clock('in', 'staff', ['lat' => '-5.147865', 'lng' => '119.432732', 'accuracy' => '12']);
$T->ok($s === 409 && $e['code'] === 'already_clocked_in', 'Absen masuk dua kali ditolak (tidak dobel)', json_encode($e));
$T->ok((int) $q('SELECT COUNT(*) FROM hr_attendance WHERE employee_id = ' . (int) $staff['id']) === 1, 'Hanya ada satu baris absensi');
[$s, $att2] = $clock('in', 'staff2', ['lat' => '-5.147665', 'lng' => '119.432732', 'accuracy' => '12']);
$T->ok($s === 200 && $att2['status_in'] === 'on_time' && $att2['late_minutes'] === 0, 'Absen kurang dari 1 jam sebelum jam 11:00 → Tepat waktu', json_encode($att2));

// ================================================================ cashier → opening report
[, $t] = $h('GET', '/today', 'staff');
$T->ok($t['flow']['status']['code'] === 'opening' && str_contains($t['flow']['status']['label'], 'langkah 2 dari 3') && $t['flow']['can']['open_cashier'] === true && $step($t['flow'], 'opening_report')['state'] === 'blocked', 'Setelah absen: langkah 2 dari 3 (buka kasir), laporan buka toko masih terkunci', json_encode($t['flow']['status']));
[$s, $cur] = $h('GET', '/reports/opening/current', 'staff');
[$s2, , $e] = $h('POST', '/reports/opening/items/' . $lampu['id'], 'staff', ['checked' => true]);
[$s3, , $e3] = $h('POST', '/reports/opening/submit', 'staff', []);
$T->ok($s === 200 && $cur['can_edit'] === false && $s2 === 409 && $e['code'] === 'cashier_not_opened' && $s3 === 409 && $e3['code'] === 'cashier_not_opened', 'Laporan buka toko ditolak backend sebelum kasir dibuka', json_encode([$s, $s2, $e, $s3]));
$T->ok((int) $q('SELECT COUNT(*) FROM hr_store_reports') === 0, 'Laporan yang ditolak tidak menyimpan apa pun');
[$s, $shift] = call($pos, 'POST', '/shifts', 'staff', ['opening_cash' => '200000']);
$T->ok($s === 201 && isset($shift['id']), 'POS: kasir terbuka setelah absen masuk', json_encode([$s, $shift]));
[$s] = call($pos, 'POST', '/shifts', 'staff', ['opening_cash' => '200000']);
$T->ok($s === 409, 'POS: buka kasir dua kali ditolak');
[$s, $cur] = $h('GET', '/reports/opening/current', 'staff');
$T->ok($s === 200 && count($cur['items']) === 3 && $cur['can_edit'] === true, 'Karyawan melihat checklist buka toko (3 tugas)', json_encode([$s, $cur['items'] ?? null]));
[$s, , $e] = $h('POST', '/reports/opening/submit', 'staff', []);
$T->ok($s === 422 && $e['code'] === 'report_incomplete' && count($e['details']['missing'] ?? $e['missing'] ?? []) === 2, 'Kirim laporan kosong ditolak: 2 tugas wajib belum selesai', json_encode($e));
$h('POST', '/reports/opening/items/' . $lampu['id'], 'staff', ['checked' => true]);
$h('POST', '/reports/opening/items/' . $lampu['id'], 'staff', ['checked' => true]); // retry after a lost connection: no harm
[$s] = $h('POST', '/reports/opening/items/' . $etalase['id'], 'staff', ['checked' => true, 'note' => 'Rapi']);
[$s, , $e] = $h('POST', '/reports/opening/submit', 'staff', []);
$missing = $e['details']['missing'] ?? $e['missing'] ?? [];
$T->ok($s === 422 && count($missing) === 1 && str_contains(json_encode($missing), 'foto'), 'Tugas dengan foto wajib tidak bisa dikirim tanpa foto', json_encode($e));
[$s, $ph] = $upload('/reports/opening/items/' . $etalase['id'] . '/photos');
$T->ok($s === 201, 'Karyawan mengunggah foto bukti (kamera)', json_encode([$s, $ph]));
[$s, $sub] = $h('POST', '/reports/opening/submit', 'staff', ['note' => 'Siap buka']);
$T->ok($s === 200 && $sub['status'] === 'submitted' && $sub['submitted_by_name'] === 'Staff Uji', 'Laporan buka toko terkirim dengan nama pengirim', json_encode([$s, $sub['status'] ?? $sub]));
[$s, , $e] = $h('POST', '/reports/opening/submit', 'staff2', []);
$T->ok($s === 409 && $e['code'] === 'already_submitted', 'Laporan yang sudah dikirim tidak bisa dikirim ulang');
$photoId = (int) $q("SELECT id FROM hr_photos WHERE owner_type = 'report_item' ORDER BY id DESC LIMIT 1");
[$s] = $h('DELETE', '/reports/opening/photos/' . $photoId, 'staff');
$T->ok(in_array($s, [404, 409], true) && (int) $q('SELECT COUNT(*) FROM hr_photos WHERE deleted_at IS NULL AND id = ' . $photoId) === 1, 'Foto pada laporan yang sudah dikirim tidak bisa dihapus', (string) $s);
[$s] = call($hr, 'GET', '/photos/' . $photoId, 'staff2');
[$s2] = call($hr, 'GET', '/photos/' . $photoId, 'noabs');
$T->ok($s === 200 && $s2 === 403, 'Foto laporan bisa dilihat rekan kerja & Admin, tidak oleh akun tanpa akses modul');

[, $t] = $h('GET', '/today', 'staff');
$T->ok(array_unique(array_column($t['flow']['opening'], 'state')) === ['done'] && $t['flow']['phase'] === 'closing', 'Buka toko selesai (3 dari 3)', json_encode($t['flow']['status']));

// ================================================================ closing hour (local time is 10:xx)
$outletTimes = static fn (?string $close, ?string $from) => $pdo->prepare('UPDATE outlets SET close_time = ?, closing_start_time = ? WHERE id = 1')->execute([$close, $from]);
$outletTimes('14:00', '13:50');
[, $t] = $h('GET', '/today', 'staff');
$T->ok($t['flow']['phase'] === 'running' && $t['flow']['closing']['allowed'] === false && $t['flow']['closing']['opens_clock'] === '13.50' && str_contains($t['flow']['closing']['message'], '13.50'), 'Sebelum jamnya: hanya pemberitahuan dengan jam mulai 13.50', json_encode($t['flow']['closing']));
$T->ok($t['flow']['closing']['steps'] === null && !str_contains(json_encode($t['flow']), 'expected_cash') && !str_contains(json_encode($t['flow']), 'opening_cash') && $t['flow']['blockers']['clock_out'] === [], 'Sebelum jamnya: langkah, data kasir, dan data laporan tutup tidak dikirim sama sekali', json_encode($t['flow']['shift']));
[$s, $cur] = $h('GET', '/reports/closing/current', 'staff');
$T->ok($s === 200 && $cur['status'] === 'locked' && $cur['locked']['code'] === 'closing_not_open' && $cur['items'] === [], 'Halaman laporan tutup toko sebelum jamnya: tanpa formulir', json_encode($cur));
[$s, , $e] = $h('POST', '/reports/closing/items/' . $kunci['id'], 'staff', ['checked' => true]);
[$s2, , $e2] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/close', 'staff', ['counted_cash' => '200000']);
[$s3, , $e3] = $clock('out', 'staff', ['lat' => '-5.147665', 'lng' => '119.432732', 'accuracy' => '8']);
$T->ok($s === 409 && $e['code'] === 'closing_not_open' && $s2 === 409 && $e2['code'] === 'closing_not_open' && $s3 === 409, 'Backend menolak laporan tutup, tutup kasir, dan absen pulang sebelum jamnya', json_encode([$e, $e2, $e3]));
$outletTimes('10:30', (new DateTimeImmutable('now', $tz))->format('H:i')); // the very minute it starts
[, $t] = $h('GET', '/today', 'staff');
$T->ok($t['flow']['closing']['allowed'] === true && array_map(static fn ($x) => $x['key'] . ':' . $x['state'], $t['flow']['closing']['steps']) === ['close_cashier:current', 'closing_report:blocked', 'clock_out:blocked'], 'Tepat pada jamnya: langkah tutup toko tampil berurutan (tutup kasir → laporan → absen pulang)', json_encode($t['flow']['closing']));

// ================================================================ strict closing order
[$s, , $e] = $h('POST', '/reports/closing/items/' . $kunci['id'], 'staff', ['checked' => true]);
[$s2, , $e2] = $h('POST', '/reports/closing/submit', 'staff', []);
$T->ok($s === 409 && $e['code'] === 'cashier_open' && $s2 === 409 && $e2['code'] === 'cashier_open', 'Laporan tutup toko ditolak selama kasir masih terbuka', json_encode([$e, $e2]));
[$s, , $e] = $h('POST', '/attendance/clock-out', 'staff', []);
$bl = $codes($e['details']['blockers'] ?? $e['blockers'] ?? []);
$T->ok($s === 409 && $e['code'] === 'clock_out_blocked' && $bl === ['cashier_open', 'stock_report_missing', 'closing_report_missing'], 'Absen pulang ditolak: kasir masih buka, laporan stok & tutup toko belum dikirim', json_encode($e));
[$s] = call($pos, 'POST', '/shifts/' . $shift['id'] . '/close', 'staff', ['counted_cash' => '200000']);
$T->ok($s === 200, 'POS: kasir ditutup', (string) $s);
[, $t] = $h('GET', '/today', 'staff');
$T->ok($step($t['flow'], 'close_cashier')['state'] === 'done' && $step($t['flow'], 'closing_report')['state'] === 'current' && $step($t['flow'], 'clock_out')['state'] === 'blocked' && $t['flow']['can']['open_cashier'] === true, 'Kasir ditutup → langkah 2 dari 3: laporan tutup toko', json_encode($t['flow']['status']));

// ================================================================ stock count (blind) → reject → resubmit
$T->ok(($step($t['flow'], 'closing_report')['stock']['items_due'] ?? null) === 1, 'Laporan tutup toko memuat hitung stok (dari Stock Input)', json_encode($step($t['flow'], 'closing_report')));
$sk('POST', '/counts/current/items/' . $tepung['id'], 'staff', ['physical_qty' => '850']);
call($stock, 'POST', '/counts/current/items/' . $tepung['id'] . '/photos', 'staff', ['photo_live' => '1'], [], photo("$storage/tmp"));
[$s, $sc] = $sk('POST', '/counts/current/submit', 'staff', []);
$T->ok($s === 200 && $sc['status'] === 'submitted', 'Stock Input: hitungan stok terkirim', json_encode([$s, $sc['status'] ?? $sc]));
$sk('POST', '/counts/' . $sc['id'] . '/reject', 'admin', ['note' => 'Hitung ulang karung belakang']);
[$s, , $e] = $clock('out', 'staff');
$T->ok(in_array('stock_report_rejected', $codes($e['details']['blockers'] ?? $e['blockers'] ?? []), true), 'Absen pulang terkunci: hitungan stok diminta diulang', json_encode($e));
$sk('POST', '/counts/current/items/' . $tepung['id'], 'staff', ['physical_qty' => '900']);
[$s, $sc] = $sk('POST', '/counts/current/submit', 'staff', ['note' => 'Sudah dihitung ulang']);
$T->ok($s === 200 && $sc['status'] === 'submitted', 'Hitungan stok diperbaiki dan dikirim ulang');

// ================================================================ closing report, close cashier, clock out
[$s, , $e] = $h('POST', '/reports/closing/submit', 'staff', []);
$T->ok($s === 422, 'Laporan tutup toko belum lengkap ditolak');
$h('POST', '/reports/closing/items/' . $kunci['id'], 'staff', ['checked' => true]);
$upload('/reports/closing/items/' . $kunci['id'] . '/photos');
[$s, $d] = $h('POST', '/reports/closing/submit', 'staff', []);
$T->ok($s === 200 && $d['status'] === 'submitted', 'Laporan tutup toko terkirim');
[, $t] = $h('GET', '/today', 'staff');
$T->ok($t['flow']['can']['clock_out'] === true && $step($t['flow'], 'closing_report')['state'] === 'done' && $step($t['flow'], 'closing_report')['stock']['status'] === 'submitted' && $step($t['flow'], 'clock_out')['state'] === 'current' && $t['flow']['complete'] === false, 'Langkah 3 dari 3: absen pulang terbuka, sesi belum dianggap selesai', json_encode($t['flow']['status']));
[$s, , $e] = $clock('out', 'staff', ['lat' => '-5.200000', 'lng' => '119.432732', 'accuracy' => '10']);
$T->ok($s === 409 && $e['code'] === 'outside_location', 'Absen pulang dari luar lokasi toko ditolak', json_encode([$s, $e]));
[$s, $att] = $clock('out', 'staff', ['note' => 'Pulang', 'lat' => '-5.147665', 'lng' => '119.432732', 'accuracy' => '8']);
$T->ok($s === 200 && $att['status'] === 'closed' && $att['worked_minutes'] >= 0 && ($att['out']['photo'] ?? null) !== null, 'Absen pulang berhasil setelah semua tugas selesai', json_encode([$s, $att]));
[, $t] = $h('GET', '/today', 'staff');
$T->ok($t['flow']['complete'] === true && $t['flow']['phase'] === 'finished' && $t['flow']['status']['code'] === 'finished', 'Tutup toko selesai: sesi kerja lengkap', json_encode($t['flow']['status']));
[$s, , $e] = $h('POST', '/attendance/clock-out', 'staff', []);
$T->ok($s === 409, 'Absen pulang dua kali ditolak');
[$s, , $e] = $clock('in', 'staff', ['lat' => '-5.147665', 'lng' => '119.432732', 'accuracy' => '8']);
$T->ok($s === 409 && $e['code'] === 'already_clocked_out', 'Absen masuk lagi di hari yang sama ditolak (hanya Admin)');

// ================================================================ approved in Stock Input
[$s, $rep] = $sk('POST', '/counts/' . $sc['id'] . '/approve', 'admin', ['note' => 'OK']);
$T->ok($s === 200 && (float) $onHand() === 900.0, 'Stock Input: setelah disetujui stok menjadi 900 g', json_encode([$s, $onHand()]));
[, $ovw] = $h('GET', '/admin/overview', 'admin', null, ['date' => $today]);
$T->ok(($ovw['stores'][0]['stock']['status'] ?? null) === 'approved', 'Dashboard Karyawan membaca status hitung stok dari Stock Input', json_encode($ovw['stores'][0] ?? $ovw));

// ================================================================ overrides (admin, with reason, before/after)
$h('POST', '/reports/' . $sub['id'] . '/reopen', 'admin', ['reason' => 'Foto etalase buram']);
$T->ok($q("SELECT status FROM hr_store_reports WHERE kind = 'opening'") === 'draft', 'Admin membuka kembali laporan buka toko (dengan alasan)');
$h('PUT', '/employees/' . $staff2['id'], 'admin', ['uses_cashier' => true]);
[$s, , $e] = $h('POST', '/overrides', 'staff', ['employee_id' => $staff2['id'], 'type' => 'closing_early', 'reason' => 'x']);
$T->ok($s === 403, 'Karyawan tidak bisa memberi izin khusus');
[$s, , $e] = $h('POST', '/overrides', 'admin', ['employee_id' => $staff2['id'], 'type' => 'closing_early']);
$T->ok($s === 422, 'Izin khusus Admin wajib menulis alasan');
[$s, $shift2] = call($pos, 'POST', '/shifts', 'staff2', ['opening_cash' => '100000']);
$T->ok($s === 201, 'POS: Staff Kedua bisa buka kasir setelah absen', json_encode([$s, $shift2]));
$outletTimes('14:00', '13:50');
[$s, , $e] = call($pos, 'POST', '/shifts/' . $shift2['id'] . '/close', 'staff2', ['counted_cash' => '100000']);
$T->ok($s === 409 && $e['code'] === 'closing_not_open', 'Sebelum jam tutup, kasir Staff Kedua tidak bisa ditutup');
[$s, $ov] = $h('POST', '/overrides', 'admin', ['employee_id' => $staff2['id'], 'type' => 'closing_early', 'reason' => 'Toko tutup lebih awal, listrik padam']);
[, $t] = $h('GET', '/today', 'staff2');
$T->ok($s === 201 && $t['flow']['closing']['allowed'] === true, 'Izin khusus Admin "tutup lebih awal" membuka langkah tutup toko', json_encode([$s, $ov]));
$outletTimes(null, null);
[$s, , $e] = $h('POST', '/attendance/clock-out', 'staff2', []);
$T->ok($s === 409 && $codes($e['details']['blockers'] ?? $e['blockers'] ?? []) === ['cashier_open'], 'Staff Kedua (tanpa tugas tutup) hanya terkunci oleh kasir yang masih buka', json_encode($e));

// ---- payroll waits until every session of the period is closed
[$s, $runOpen] = $h('POST', '/payroll/runs', 'admin', ['period_start' => $today, 'period_end' => $today]);
$sl = array_column($runOpen['payslips'] ?? [], null, 'employee_id');
$T->ok($s === 201 && $sl[$staff['id']]['stats']['days_present'] === 1 && $sl[$staff2['id']]['stats']['days_present'] === 0 && $sl[$staff2['id']]['stats']['open_days'] === 1, 'Rekap gaji: sesi yang belum ditutup belum dihitung sebagai hari hadir', json_encode($sl));
[$s, , $e] = $h('POST', '/payroll/runs/' . $runOpen['id'] . '/finalize', 'admin');
$T->ok($s === 409 && $e['code'] === 'sessions_open' && str_contains($e['message'], 'Staff Kedua'), 'Gaji tidak bisa difinalkan selama ada sesi kerja yang belum selesai', json_encode($e));
$h('DELETE', '/payroll/runs/' . $runOpen['id'], 'admin');
[$s] = $h('POST', '/attendance/' . $att2['id'] . '/admin-clock-out', 'admin', []);
$T->ok($s === 422, 'Tutup absensi oleh Admin wajib menulis alasan');
[$s, $a2, $e] = $h('POST', '/attendance/' . $att2['id'] . '/admin-clock-out', 'admin', ['reason' => 'HP karyawan mati']);
$T->ok($s === 200 && $a2['status'] === 'closed' && $a2['clock_out_source'] === 'admin', 'Admin menutup absensi karyawan (override)', json_encode([$s, $a2, $e]));
$o = $pdo->query("SELECT * FROM hr_overrides WHERE override_type = 'force_clock_out'")->fetch(PDO::FETCH_ASSOC);
$T->ok($o && $o['created_by_name'] === 'Admin Uji' && $o['reason'] === 'HP karyawan mati' && str_contains((string) $o['before_state'], 'cashier_open') && str_contains((string) $o['after_state'], 'clock_out_at'), 'Override tercatat: Admin, alasan, kondisi sebelum & sesudah', json_encode($o));
call($pos, 'POST', '/shifts/' . $shift2['id'] . '/close', 'staff2', ['counted_cash' => '100000']);
[$s, , $e] = $h('POST', '/attendance/' . $att['id'] . '/edit', 'admin', ['reason' => 'Salah jam', 'clock_in_at' => (new DateTimeImmutable('+2 days', $tz))->format('Y-m-d\TH:i')]);
$T->ok($s === 422, 'Koreksi jam ke masa depan ditolak');
$newIn = (new DateTimeImmutable($today . ' 08:55', $tz))->format('Y-m-d\TH:i');
[$s, $ae] = $h('POST', '/attendance/' . $att['id'] . '/edit', 'admin', ['reason' => 'Sebenarnya datang 08:55, absen lupa', 'clock_in_at' => $newIn]);
$T->ok($s === 200 && $ae['status_in'] === 'on_time' && $ae['late_minutes'] === 0 && $ae['worked_minutes'] > $att['worked_minutes'], 'Koreksi jam masuk oleh Admin menghitung ulang terlambat & jam kerja', json_encode([$s, $ae]));
[$s, $a6] = $h('POST', '/attendance/admin-clock-in', 'admin', ['employee_id' => $staff['id'], 'reason' => 'x']);
$T->ok($s === 409, 'Absen manual Admin tidak bisa membuat absensi ganda di tanggal yang sama');

// ================================================================ payroll
[$s, $est] = $h('GET', '/today', 'staff');
$T->ok(isset($est['estimate']) && $est['estimate']['is_estimate'] === true, 'Karyawan melihat estimasi gaji sendiri (ditandai estimasi)', json_encode($est['estimate'] ?? null));
[$s] = $h('GET', '/employees/' . $staff2['id'] . '/estimate', 'staff');
$T->ok($s === 403, 'Karyawan tidak bisa melihat estimasi gaji karyawan lain');
[$s] = $h('GET', '/employees/' . $staff2['id'], 'staff');
$T->ok(in_array($s, [403, 404], true), 'Karyawan tidak bisa membuka data karyawan lain', (string) $s);
[$s, $run] = $h('POST', '/payroll/runs', 'admin', ['period_start' => $today, 'period_end' => $today]);
$T->ok($s === 201 && count($run['payslips']) === 2, 'Admin membuat periode gaji (2 slip)', json_encode([$s, $run]));
$slip = array_values(array_filter($run['payslips'] ?? [], static fn ($p) => $p['employee_id'] === $staff['id']))[0] ?? [];
$slip2 = array_values(array_filter($run['payslips'] ?? [], static fn ($p) => $p['employee_id'] === $staff2['id']))[0] ?? [];
// daily 100.000 × 1 + uang makan 15.000 × 1; on time after correction → no late deduction
$T->ok(($slip['gross'] ?? '') === '115000.00' && ($slip['net'] ?? '') === '115000.00', 'Gaji harian dihitung dari hari hadir + uang makan (Rp115.000)', json_encode($slip));
$T->ok(($slip2['net'] ?? '') === '3000000.00', 'Gaji bulanan sesuai nominal (Rp3.000.000)', json_encode($slip2));
[$s, , $e] = $h('POST', '/payroll/runs', 'admin', ['period_start' => $today, 'period_end' => $today]);
$T->ok($s === 409, 'Periode gaji yang tumpang tindih ditolak');
[$s] = $h('POST', '/payroll/payslips/' . $slip['id'] . '/lines', 'admin', ['kind' => 'earning', 'label' => 'Bonus ramai', 'amount' => '5000']);
[$s, $run] = $h('GET', '/payroll/runs/' . $run['id'], 'admin');
$slip = array_values(array_filter($run['payslips'], static fn ($p) => $p['employee_id'] === $staff['id']))[0];
$T->ok($slip['net'] === '120000.00', 'Tambahan manual (bonus) masuk ke slip', json_encode($slip));
[$s] = $h('POST', '/payroll/payslips/' . $slip['id'] . '/payments', 'admin', ['amount' => '1000', 'paid_on' => $today, 'method' => 'Tunai', 'idempotency_key' => idem()]);
$T->ok($s === 409, 'Pembayaran ditolak sebelum gaji difinalkan');
[$s, $mine] = $h('GET', '/payroll/mine', 'staff');
$T->ok($s === 200 && $mine['payslips'] === [], 'Slip gaji yang belum final belum tampil ke karyawan');
[$s, $run] = $h('POST', '/payroll/runs/' . $run['id'] . '/finalize', 'admin');
$T->ok($s === 200 && $run['status'] === 'final', 'Admin memfinalkan gaji');
[$s] = $h('POST', '/payroll/payslips/' . $slip['id'] . '/lines', 'admin', ['kind' => 'earning', 'label' => 'x', 'amount' => '1']);
$T->ok($s === 409, 'Slip final tidak bisa diubah');
$key = idem();
[$s, $p1] = $h('POST', '/payroll/payslips/' . $slip['id'] . '/payments', 'admin', ['amount' => '50000', 'paid_on' => $today, 'method' => 'Transfer', 'idempotency_key' => $key]);
[$s2] = $h('POST', '/payroll/payslips/' . $slip['id'] . '/payments', 'admin', ['amount' => '50000', 'paid_on' => $today, 'method' => 'Transfer', 'idempotency_key' => $key]);
$T->ok($s === 200 && (string) $q('SELECT paid_amount FROM hr_payslips WHERE id = ' . (int) $slip['id']) === '50000.00', 'Pembayaran sebagian tercatat; kirim ulang (koneksi putus) tidak dobel', json_encode([$s, $s2, $p1]));
$pay1 = (int) $q('SELECT id FROM hr_payments ORDER BY id LIMIT 1');
[$s] = $h('POST', "/payroll/payments/$pay1/proof", 'staff', []);
$T->ok($s === 403, 'Karyawan tidak bisa mengunggah bukti pembayaran', (string) $s);
[$s, $d] = $upload("/payroll/payments/$pay1/proof", 'admin');
$proofId = (int) $q("SELECT proof_photo_id FROM hr_payments WHERE id = $pay1");
$T->ok($s === 200 && $proofId > 0, 'Admin menyimpan bukti pembayaran gaji', json_encode([$s, $proofId]));
[$s] = call($hr, 'GET', "/photos/$proofId", 'staff');
[$s2] = call($hr, 'GET', "/photos/$proofId", 'staff2');
$T->ok($s === 200 && $s2 !== 200, 'Bukti pembayaran dilihat karyawan yang dibayar, bukan karyawan lain', json_encode([$s, $s2]));
$pdfReq = static function (string $who) use ($hr, $slip) {
    return $hr->handle(new VanDamik\Karyawan\Core\Request('GET', '/payroll/payslips/' . $slip['id'] . '/pdf', [], ['authorization' => 'Bearer ' . token($who), 'user-agent' => 'integration-test'], '', ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'karyawan.vandamik.test']));
};
$res = $pdfReq('staff');
$pdf = (string) (new ReflectionProperty($res, 'raw'))->getValue($res);
$T->ok($res->status === 200 && str_starts_with($pdf, '%PDF-') && str_contains($pdf, '/MediaBox [0 0 595.28 841.89]'), 'Karyawan mengunduh slip gaji PDF ukuran A4', substr($pdf, 0, 300));
$T->ok($pdfReq('staff2')->status !== 200 && $pdfReq('admin')->status === 200, 'Slip PDF hanya untuk pemiliknya dan Admin');
if (getenv('PDF_OUT')) {
    file_put_contents((string) getenv('PDF_OUT'), $pdf);
}
[$s] = $h('POST', '/payroll/payslips/' . $slip['id'] . '/payments', 'admin', ['amount' => '80000', 'paid_on' => $today, 'method' => 'Tunai', 'idempotency_key' => idem()]);
$T->ok($s === 422, 'Pembayaran melebihi sisa gaji ditolak');
$payId = (int) $q('SELECT id FROM hr_payments ORDER BY id LIMIT 1');
[$s] = $h('POST', '/payroll/payments/' . $payId . '/reverse', 'admin', ['reason' => 'Salah transfer']);
$T->ok($s === 200 && (string) $q('SELECT paid_amount FROM hr_payslips WHERE id = ' . (int) $slip['id']) === '0.00' && (int) $q('SELECT COUNT(*) FROM hr_payments') === 1, 'Pembatalan pembayaran tercatat (data lama tidak dihapus)');
[$s] = call($hr, 'POST', '/payroll/payslips/' . $slip['id'] . '/payments', 'admin', ['amount' => '20000', 'paid_on' => $today, 'method' => 'Transfer', 'idempotency_key' => idem()], [], photo("$storage/tmp"));
$T->ok($s === 200 && (int) $q('SELECT COUNT(*) FROM hr_payments WHERE proof_photo_id IS NOT NULL') === 2, 'Pembayaran dan bukti foto dikirim sekaligus', (string) $s);
[$s, $mine] = $h('GET', '/payroll/mine', 'staff');
$T->ok($s === 200 && count($mine['payslips']) === 1 && $mine['payslips'][0]['net'] === '120000.00', 'Karyawan melihat slip gaji final miliknya sendiri', json_encode($mine));
$T->ok(!str_contains(json_encode($mine['payslips']), '3000000'), 'Karyawan tidak melihat gaji karyawan lain di slip miliknya');
[$s] = $h('GET', '/payroll/runs/' . $run['id'], 'staff');
$T->ok($s === 403, 'Karyawan tidak bisa membuka daftar gaji');

// ================================================================ dashboard, activity, settings
[$s, $ovw] = $h('GET', '/admin/overview', 'admin', null, ['date' => $today]);
$T->ok($s === 200 && $ovw['counts']['clocked_in'] === 2 && $ovw['counts']['late'] === 0 && $ovw['counts']['finished'] === 2 && $ovw['stores'][0]['closing']['status'] === 'submitted', 'Dashboard Admin: 2 hadir, 0 terlambat (setelah koreksi), 2 selesai, laporan tutup terkirim', json_encode($ovw['counts'] ?? $ovw));
[$s, $act] = $h('GET', '/activity', 'staff');
$actors = array_unique(array_map(static fn ($r) => $r['actor_name'] ?? ($r['actor']['name'] ?? null), $act['items'] ?? []));
$T->ok($s === 200 && $actors === ['Staff Uji'], 'Aktivitas: karyawan hanya melihat aktivitasnya sendiri', json_encode($actors));
[$s, $act] = $h('GET', '/activity', 'admin', null, ['group' => 'override']);
$T->ok($s === 200 && count($act['items']) >= 3, 'Aktivitas: Admin melihat semua override', (string) count($act['items'] ?? []));
[$s, , $e] = $h('PUT', '/settings', 'admin', ['late_tolerance_minutes' => 5, 'photo_max_mb' => 999]);
$T->ok($s === 422 && (string) $q("SELECT setting_value FROM hr_settings WHERE setting_key = 'late_tolerance_minutes'") === '0', 'Pengaturan tidak valid ditolak seluruhnya (tidak setengah tersimpan)');
[$s, $sd, $e] = $h('PUT', '/settings', 'admin', ['late_tolerance_minutes' => 10]);
$T->ok($s === 200 && (string) $q("SELECT setting_value FROM hr_outlet_settings WHERE outlet_id = 1 AND setting_key = 'late_tolerance_minutes'") === '10', 'Admin mengubah toleransi terlambat', json_encode([$s, $e]));
[$s] = $h('PUT', '/settings', 'staff', ['late_tolerance_minutes' => 60]);
$T->ok($s === 403, 'Karyawan tidak bisa mengubah aturan');
$T->ok((int) $q("SELECT COUNT(*) FROM hr_audit_logs WHERE action = 'settings.updated'") === 2, 'Perubahan aturan tercatat di riwayat');

// ================================================================ new employee, inactive employee
[$s, $nb] = $h('POST', '/employees', 'admin', ['user_id' => 6, 'start_date' => $today]);
[, $t] = $h('GET', '/today', 'newbie');
$T->ok(($t['flow']['schedule']['scheduled'] ?? true) === false && $t['flow']['can']['clock_in'] === false, 'Karyawan tanpa jadwal hari ini: tombol absen terkunci', json_encode($t['flow']['can'] ?? $t));
$at = ['lat' => '-5.300000', 'lng' => '119.432732', 'accuracy' => '12'];
[$s, , $e] = $clock('in', 'newbie', $at);
$T->ok($s === 409 && $e['code'] === 'not_scheduled', 'Absen tanpa jadwal ditolak', json_encode([$s, $e]));
$T->ok(!str_contains(json_encode($t['flow']), 'items_due'), 'Karyawan tanpa akses Stock Input tidak disuruh menghitung stok', json_encode($t['flow']['opening']));
[$s] = $h('POST', '/overrides', 'admin', ['employee_id' => $nb['id'], 'type' => 'attendance_exception', 'reason' => 'Antar pesanan ke pelanggan']);
[$s2, $a, $e] = $clock('in', 'newbie', $at);
$T->ok($s === 201 && $s2 === 200, 'Izin khusus Admin membolehkan absen di luar lokasi dan jadwal', json_encode([$s, $s2, $e]));
$T->ok(($a['status_in'] ?? '') === 'unscheduled', 'Absen di luar jadwal tidak dihitung terlambat', json_encode($a));
$h('PUT', '/employees/' . $nb['id'], 'admin', ['status' => 'inactive']);
[$s, , $e] = $clock('out', 'newbie', $at);
$T->ok($s === 403 && $e['code'] === 'employee_inactive', 'Karyawan nonaktif tidak bisa absen');
$T->ok((int) $q("SELECT COUNT(*) FROM hr_audit_logs WHERE action = 'employee.status_changed'") === 1, 'Perubahan status karyawan tercatat');

// ================================================================ schedule of a report task (pure calculation)
$TS = VanDamik\Karyawan\Domain\TaskSchedule::class;
$task = static fn (string $freq, string $days, ?string $since = '2027-01-01'): array => ['freq' => $freq, 'freq_days' => $days, 'freq_since' => $since];
$hits = static function (array $t, string $from, int $n) use ($TS): array {
    $out = [];
    for ($i = 0, $d = $from; $i < $n; $i++, $d = VanDamik\Karyawan\Core\Outlet::addDays($d, 1)) {
        if ($TS::lastDue($t, $d) === $d) { $out[] = $d; }
    }
    return $out;
};
$T->ok(count($hits($task('daily', '', null), '2027-03-01', 7)) === 7, 'Jadwal harian: muncul setiap hari');
$T->ok($hits($task('weekly', '1,4'), '2027-03-01', 14) === ['2027-03-01', '2027-03-04', '2027-03-08', '2027-03-11'], 'Jadwal mingguan Senin & Kamis: tepat hanya hari itu', json_encode($hits($task('weekly', '1,4'), '2027-03-01', 14)));
$T->ok($hits($task('monthly', '1,31'), '2027-02-01', 60) === ['2027-02-01', '2027-02-28', '2027-03-01', '2027-03-31', '2027-04-01'], 'Jadwal bulanan tanggal 1 & 31: bulan pendek memakai hari terakhir', json_encode($hits($task('monthly', '1,31'), '2027-02-01', 60)));
$T->ok($hits($task('dates', '2027-03-05,2027-03-20'), '2027-03-01', 31) === ['2027-03-05', '2027-03-20'], 'Jadwal tanggal tertentu: tepat hanya tanggal itu');
$wk = $task('weekly', '1');
$T->ok($TS::status($wk, '2027-03-01', null, false) === 'due' && $TS::status($wk, '2027-03-02', null, false) === 'late' && $TS::status($wk, '2027-03-02', '2027-03-01', false) === 'done'
    && $TS::status($wk, '2027-03-01', null, true) === 'done' && $TS::status($task('dates', '2027-03-20'), '2027-03-02', null, false) === 'upcoming', 'Status jadwal: perlu dikerjakan, terlambat, sudah dikerjakan, belum waktunya');
$dow = (int) (new DateTimeImmutable($today))->format('N');
[$s, $weekly] = $h('POST', '/checklists', 'admin', ['kind' => 'opening', 'title' => 'Cuci kulkas', 'freq' => 'weekly', 'freq_days' => [$dow % 7 + 1]]);
[$s2, $bar] = $h('POST', '/checklists', 'admin', ['kind' => 'opening', 'title' => 'Bersihkan mesin kopi', 'freq' => 'weekly', 'freq_days' => [$dow], 'positions' => ['Barista']]);
$due = array_column($TS::due(new VanDamik\Karyawan\Core\Db(['host' => $host, 'port' => $port, 'database' => $dbName, 'username' => $rootUser, 'password' => $rootPass, 'ssl' => false, 'ssl_ca' => null]), 'opening', 1, $today), 'title');
$T->ok($s === 201 && $s2 === 201 && !in_array('Cuci kulkas', $due, true) && in_array('Bersihkan mesin kopi', $due, true), 'Tugas mingguan hanya masuk laporan pada harinya', json_encode($due));
$T->ok($TS::isFor(['positions' => '["Barista"]'], 'barista') && !$TS::isFor(['positions' => '["Barista"]'], 'Kasir') && $TS::isFor(['positions' => null], 'Kasir'), 'Tugas khusus kelompok hanya untuk jabatan itu');
[$s, , $e] = $h('POST', '/checklists', 'admin', ['kind' => 'opening', 'title' => 'X', 'freq' => 'weekly', 'freq_days' => []]);
[$s2] = $h('POST', '/checklists', 'admin', ['kind' => 'opening', 'title' => 'X', 'freq' => 'monthly', 'freq_days' => [32]]);
$T->ok($s === 422 && $s2 === 422, 'Jadwal tanpa hari atau tanggal tidak valid ditolak');
$oldItems = (int) $q('SELECT COUNT(*) FROM hr_store_report_items WHERE report_id = ' . (int) $sub['id']);
$h('PUT', '/checklists/' . $lampu['id'], 'admin', ['kind' => 'opening', 'title' => 'Nyalakan semua lampu', 'freq' => 'dates', 'freq_days' => ['2027-03-05']]);
$T->ok((int) $q('SELECT COUNT(*) FROM hr_store_report_items WHERE report_id = ' . (int) $sub['id']) === $oldItems && $q("SELECT title FROM hr_store_report_items WHERE report_id = {$sub['id']} AND checklist_item_id = {$lampu['id']}") === 'Nyalakan lampu & AC', 'Mengubah jadwal atau judul tidak mengubah laporan lama');

// ================================================================ "Setiap X hari" (every N days from a start date)
$iv = static fn (int $every, string $start, ?string $since = null): array => ['freq' => 'interval', 'freq_days' => null, 'freq_every' => $every, 'freq_start' => $start, 'freq_since' => $since];
$T->ok($hits($iv(3, '2027-12-29'), '2027-12-25', 14) === ['2027-12-29', '2028-01-01', '2028-01-04', '2028-01-07'], 'Setiap 3 hari: tidak muncul sebelum tanggal mulai, lanjut melewati pergantian tahun', json_encode($hits($iv(3, '2027-12-29'), '2027-12-25', 14)));
$T->ok($hits($iv(2, '2028-02-25'), '2028-02-25', 8) === ['2028-02-25', '2028-02-27', '2028-02-29', '2028-03-02'], 'Setiap 2 hari: tahun kabisat dan pergantian bulan dihitung benar');
$T->ok($hits($iv(1, '2027-03-01'), '2027-03-01', 5) === ['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04', '2027-03-05'] && $TS::label($iv(1, '2027-03-01')) === 'Setiap hari' && $TS::label($iv(3, '2027-03-01')) === 'Setiap 3 hari', 'Setiap 1 hari = setiap hari; ringkasan "Setiap 3 hari"');
$T->ok($TS::nextDue($iv(3, '2027-03-10'), '2027-03-01') === '2027-03-10' && $TS::nextDue($iv(3, '2027-03-10'), '2027-03-11') === '2027-03-13' && $TS::nextDue($iv(3, '2027-03-10'), '2027-03-13') === '2027-03-13' && $TS::nextDue($iv(365, '2027-03-10'), '2027-03-11') === '2028-03-09', 'Tanggal berikutnya: sebelum mulai, di antara, tepat pada jadwal, dan jarak 365 hari');
$late = $iv(3, '2027-03-01', '2027-03-01');
$T->ok($TS::status($late, '2027-03-02', null, false) === 'late' && $TS::lastDue($late, '2027-03-09') === '2027-03-07' && $TS::status($late, '2027-03-08', '2027-03-04', false) === 'late' && $TS::status($late, '2027-03-08', '2027-03-07', false) === 'done', 'Hari terlewat: tetap terlambat sampai dikerjakan, lalu hanya jadwal terakhir yang dihitung (tidak menumpuk)');
$T->ok($TS::lastDue($iv(3, '2027-03-01', '2027-03-05'), '2027-03-05') === null && $TS::lastDue($iv(3, '2027-03-01', '2027-03-05'), '2027-03-07') === '2027-03-07', 'Jadwal yang lewat sebelum diatur tidak dihitung terlambat');
$T->ok($TS::lastDue(['freq' => 'interval', 'freq_every' => null, 'freq_start' => null], '2027-03-05') === null && $TS::nextDue(['freq' => 'interval', 'freq_every' => 0, 'freq_start' => '2027-03-01'], '2027-03-05') === null, 'Data jadwal yang tidak lengkap tidak membuat tugas muncul');
$zones = []; $tzWas = date_default_timezone_get();
foreach (['Asia/Makassar', 'America/New_York', 'Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $zn) {
    date_default_timezone_set($zn);
    $zones[] = json_encode([$hits($iv(3, '2027-03-12'), '2027-03-12', 8), $TS::nextDue($iv(7, '2027-10-30'), '2027-11-01')]);
}
date_default_timezone_set($tzWas);
$T->ok(count(array_unique($zones)) === 1 && str_contains($zones[0], '2027-03-15') && str_contains($zones[0], '2027-11-06'), 'Zona waktu server dan pergantian jam musim panas tidak menggeser jadwal', implode(' | ', $zones));

[$s, , $e] = $h('POST', '/checklists', 'admin', ['kind' => 'closing', 'title' => 'X', 'freq' => 'interval', 'freq_every' => 0, 'freq_start' => $today]);
[$s2, , $e2] = $h('POST', '/checklists', 'admin', ['kind' => 'closing', 'title' => 'X', 'freq' => 'interval', 'freq_every' => 366, 'freq_start' => $today]);
[$s3, , $e3] = $h('POST', '/checklists', 'admin', ['kind' => 'closing', 'title' => 'X', 'freq' => 'interval', 'freq_every' => 3]);
[$s4, , $e4] = $h('POST', '/checklists', 'admin', ['kind' => 'closing', 'title' => 'X', 'freq' => 'interval', 'freq_start' => $today]);
$T->ok($s === 422 && $s2 === 422 && $s3 === 422 && $s4 === 422 && ($e['fields']['freq_every'] ?? '') === 'Isi angka 1 sampai 365 hari.' && ($e2['fields']['freq_every'] ?? '') === 'Isi angka 1 sampai 365 hari.' && isset($e3['fields']['freq_start']) && ($e4['fields']['freq_every'] ?? '') === 'Isi setiap berapa hari tugas ini dikerjakan.', 'Setiap X hari: jarak 0, di atas 365, tanpa jarak, atau tanpa tanggal mulai ditolak', json_encode([$e, $e3]));
$n0 = (int) $q('SELECT COUNT(*) FROM hr_checklist_items');
[$s, $iv3] = $h('POST', '/checklists', 'admin', ['kind' => 'closing', 'title' => 'Bersihkan exhaust', 'freq' => 'interval', 'freq_every' => '3', 'freq_start' => $today, 'is_required' => false, 'photo_required' => false]);
[$s2, $ivF] = $h('POST', '/checklists', 'admin', ['kind' => 'closing', 'title' => 'Ganti filter air', 'freq' => 'interval', 'freq_every' => 10, 'freq_start' => (new DateTimeImmutable($today))->modify('+2 day')->format('Y-m-d'), 'is_required' => false, 'photo_required' => false]);
$T->ok($s === 201 && $s2 === 201 && $iv3['schedule']['label'] === 'Setiap 3 hari' && $iv3['schedule']['every'] === 3 && $iv3['schedule']['start'] === $today && (int) $q('SELECT COUNT(*) FROM hr_checklist_items') === $n0 + 2, 'Tugas "Setiap 3 hari" tersimpan terstruktur (jarak + tanggal mulai)', json_encode($iv3['schedule'] ?? $iv3));
$hrDb = new VanDamik\Karyawan\Core\Db(['host' => $host, 'port' => $port, 'database' => $dbName, 'username' => $rootUser, 'password' => $rootPass, 'ssl' => false, 'ssl_ca' => null]);
$dueNow = array_count_values(array_column($TS::due($hrDb, 'closing', 1, $today), 'title'));
$T->ok(($dueNow['Bersihkan exhaust'] ?? 0) === 1 && !isset($dueNow['Ganti filter air']), 'Backend: tugas muncul tepat sekali pada tanggal mulai; tugas yang belum mulai tidak muncul', json_encode($dueNow));
[, $lc] = $h('GET', '/checklists/closing', 'admin', null, ['all' => '1']);
$byTitle = array_column($lc['items'], null, 'title');
$in3 = (new DateTimeImmutable($today))->modify('+3 day')->format('Y-m-d');
$T->ok($byTitle['Bersihkan exhaust']['status_today'] === 'due' && $byTitle['Bersihkan exhaust']['next_after'] === $in3 && $byTitle['Ganti filter air']['status_today'] === 'upcoming' && $byTitle['Ganti filter air']['next_due'] === $ivF['schedule']['start'], 'Admin melihat status hari ini dan tanggal berikutnya', json_encode([$byTitle['Bersihkan exhaust']['next_after'], $byTitle['Ganti filter air']['next_due']]));
[, $pv] = $h('GET', '/checklists/closing/preview', 'admin');
$pvItem = array_column($pv['items'], null, 'title')['Bersihkan exhaust'] ?? null;
$T->ok($pvItem !== null && $pvItem['repeat'] === 'Setiap 3 hari' && $pvItem['next_due'] === $in3 && count(array_filter($pv['items'], static fn (array $x): bool => $x['title'] === 'Bersihkan exhaust')) === 1, 'Karyawan melihat "Setiap 3 hari · berikutnya …" di laporannya, tanpa tugas ganda', json_encode($pvItem));
$pdo->exec("UPDATE hr_checklist_items SET freq_since = DATE_SUB(freq_since, INTERVAL 30 DAY), freq_start = DATE_SUB(freq_start, INTERVAL 10 DAY) WHERE id = " . (int) $iv3['id']);
$dueLate = array_values(array_filter($TS::due($hrDb, 'closing', 1, $today), static fn (array $i): bool => $i['title'] === 'Bersihkan exhaust'));
$T->ok(count($dueLate) === 1 && $dueLate[0]['due_date'] === (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d'), 'Beberapa jadwal terlewat: tetap satu tugas, dengan jadwal terakhir', json_encode($dueLate[0]['due_date'] ?? null));
[$s, $ch] = $h('PUT', '/checklists/' . $iv3['id'], 'admin', ['kind' => 'closing', 'title' => 'Bersihkan exhaust', 'freq' => 'interval', 'freq_every' => 4, 'freq_start' => $today, 'is_required' => false, 'photo_required' => false]);
$T->ok($s === 200 && $ch['schedule']['label'] === 'Setiap 4 hari' && $q('SELECT freq_since FROM hr_checklist_items WHERE id = ' . (int) $iv3['id']) === $today && $q('SELECT freq_start FROM hr_checklist_items WHERE id = ' . (int) $iv3['id']) === $today, 'Jadwal diubah: berlaku mulai hari ini, keterlambatan lama tidak dibawa', json_encode($ch['schedule'] ?? $ch));
[$s, $back] = $h('PUT', '/checklists/' . $ivF['id'], 'admin', ['kind' => 'closing', 'title' => 'Ganti filter air', 'freq' => 'daily', 'is_required' => false, 'photo_required' => false]);
$T->ok($s === 200 && $back['schedule']['freq'] === 'daily' && $back['schedule']['every'] === null && $q('SELECT freq_every FROM hr_checklist_items WHERE id = ' . (int) $ivF['id']) === null, 'Kembali ke "Setiap hari": jarak hari dikosongkan');
$h('DELETE', '/checklists/' . $iv3['id'], 'admin');
$h('DELETE', '/checklists/' . $ivF['id'], 'admin');

// ================================================================ past midnight: the business date
$localHour = static function (int $hour) use ($pdo): DateTimeZone {
    $o = (($hour - (int) gmdate('G') + 12) % 24 + 24) % 24 - 12;
    $name = $o === 0 ? 'UTC' : 'Etc/GMT' . ($o > 0 ? '-' : '+') . abs($o);
    $pdo->prepare('UPDATE outlets SET timezone = ? WHERE id = 1')->execute([$name]);
    return new DateTimeZone($name);
};
$pdo->exec("UPDATE hr_attendance SET work_date = DATE_SUB(work_date, INTERVAL 30 DAY)");
$pdo->exec("UPDATE hr_store_reports SET business_date = DATE_SUB(business_date, INTERVAL 30 DAY)");
$setting(['location_enabled' => false, 'clock_in_schedule_only' => false]);
$z = $localHour(0); // now 00:xx
$cal = (new DateTimeImmutable('now', $z))->format('Y-m-d');
$prev = (new DateTimeImmutable($cal))->modify('-1 day')->format('Y-m-d');
[$s, $a] = $clock('in', 'staff');
[$s2, $sh] = call($pos, 'POST', '/shifts', 'staff', ['opening_cash' => '0']);
$T->ok($s === 200 && $a['work_date'] === $prev && $s2 === 201 && $q("SELECT business_date FROM pos_shifts WHERE id = {$sh['id']}") === $prev, 'Pukul 00.xx masih tanggal operasional sebelumnya (absensi dan kasir)', json_encode([$a['work_date'] ?? $a, $prev]));
$localHour(3); // the same session is still open at 03:xx, after the cutoff
[, $t] = $h('GET', '/today', 'staff');
$T->ok($t['flow']['work_date'] === $prev && $t['flow']['attendance'] !== null && $t['flow']['can']['clock_in'] === false && $t['flow']['opening'][0]['state'] === 'done', 'Lewat pukul 02.00 sesi yang belum ditutup tetap menjadi konteks: tidak diminta buka toko lagi', json_encode($t['flow']['status']));
[$s, , $e] = $clock('in', 'staff');
$T->ok($s === 409, 'Absen masuk baru ditolak selama sesi sebelumnya belum ditutup', json_encode($e));
$h('POST', '/reports/opening/items/' . $etalase['id'], 'staff', ['checked' => true]);
$T->ok($q("SELECT business_date FROM hr_store_reports ORDER BY id DESC LIMIT 1") === $prev, 'Laporan yang diisi setelah tengah malam tetap masuk tanggal operasional sesinya');
[$s, $a2n] = $clock('in', 'staff2');
$T->ok($s === 200 && $a2n['work_date'] === (new DateTimeImmutable('now', new DateTimeZone((string) $q('SELECT timezone FROM outlets WHERE id = 1'))))->format('Y-m-d'), 'Sesi baru setelah pukul 02.00 memakai tanggal operasional baru', json_encode($a2n['work_date'] ?? $a2n));
$pdo->prepare("UPDATE outlets SET day_cutoff = '04:00' WHERE id = 1")->execute();
[$s, $me] = $h('GET', '/me', 'admin');
$T->ok($me['outlet']['day_cutoff'] === '04:00' && $me['outlet']['today'] === (new DateTimeImmutable((string) $a2n['work_date']))->modify('-1 day')->format('Y-m-d'), 'Batas ganti hari dapat diatur per cabang', json_encode($me['outlet']));
$pdo->exec("UPDATE outlets SET day_cutoff = '02:00' WHERE id = 1");
$pdo->prepare('UPDATE outlets SET timezone = ? WHERE id = 1')->execute([$tzName]);

// ================================================================ delete an employee
[$s, , $e] = $h('DELETE', '/employees/' . $staff['id'], 'admin', ['confirm_name' => 'Staff Uji']);
$T->ok($s === 409 && $e['code'] === 'delete_blocked', 'Hapus ditolak selama karyawan masih absen/kasirnya terbuka', json_encode($e));
call($pos, 'POST', '/shifts/' . $sh['id'] . '/close', 'admin', ['counted_cash' => '0']);
$h('POST', '/attendance/' . $a['id'] . '/admin-clock-out', 'admin', ['reason' => 'uji']);
[$s, $chk] = $h('GET', '/employees/' . $staff['id'] . '/delete-check', 'admin');
$T->ok($s === 200 && $chk['blockers'] === [] && array_column($chk['kept'], 'count', 'label')['Absensi'] >= 2, 'Sebelum menghapus, Admin melihat riwayat yang akan tetap tersimpan', json_encode($chk));
[$s] = $h('DELETE', '/employees/' . $staff['id'], 'staff2', ['confirm_name' => 'Staff Uji']);
$T->ok($s === 403, 'Karyawan tidak bisa menghapus karyawan');
[$s, , $e] = $h('DELETE', '/employees/' . $staff['id'], 'admin', ['confirm_name' => 'Salah Nama']);
$T->ok($s === 422, 'Hapus wajib konfirmasi nama');
$keep = static fn (): string => implode('|', array_map($q, ['SELECT COUNT(*) FROM hr_attendance WHERE employee_id = 1', 'SELECT COUNT(*) FROM hr_payslips', 'SELECT COUNT(*) FROM pos_shifts', 'SELECT COUNT(*) FROM hr_store_reports', 'SELECT COUNT(*) FROM hr_payments']));
$kept = $keep();
[$s] = $h('DELETE', '/employees/' . $staff['id'], 'admin', ['confirm_name' => 'staff uji', 'reason' => 'Berhenti']);
[, $l] = $h('GET', '/employees', 'admin', null, ['status' => 'all']);
$T->ok($s === 200 && !in_array('Staff Uji', array_column($l['items'] ?? $l, 'full_name'), true), 'Karyawan dihapus: hilang dari semua daftar', json_encode($l));
$T->ok($kept === $keep() && $q('SELECT full_name FROM hr_employees WHERE id = ' . (int) $staff['id']) === 'Staff Uji', 'Absensi, gaji, kasir, dan laporan lama tetap utuh dengan namanya', $kept . ' / ' . $keep());
$T->ok((int) $q('SELECT COUNT(*) FROM app_users WHERE id = 3 AND deleted_at IS NOT NULL AND password_hash IS NULL') === 1 && (int) $q("SELECT COUNT(*) FROM hr_audit_logs WHERE action = 'employee.deleted'") === 1, 'Akun Portal ikut ditutup; penghapusan tercatat di riwayat');
[$s] = $h('DELETE', '/employees/' . $staff['id'], 'admin', ['confirm_name' => 'Staff Uji']);
$T->ok($s === 404, 'Menghapus dua kali → tidak ditemukan');

// ================================================================ two outlets
$pdo->exec("INSERT INTO outlets (id, name, timezone, sort_order, closing_start_time, close_time) VALUES (2, 'Cabang Dua', '$tzName', 20, NULL, NULL)");
$pdo->exec("UPDATE hr_attendance SET status = 'closed', clock_out_at = UTC_TIMESTAMP() WHERE user_id = 6");
$pdo->exec('DELETE FROM user_outlets WHERE user_id IN (4, 6)');
$pdo->exec('INSERT INTO user_outlets (user_id, outlet_id) VALUES (4, 1), (6, 2)');
$h('PUT', '/employees/' . $nb['id'], 'owner', ['status' => 'active', 'outlet_id' => 2]);
[, $l1] = $h('GET', '/employees', 'admin', null, ['status' => 'all']);
[$s, , $e] = $h('GET', '/employees', 'admin', null, ['outlet' => '2']);
[$s2] = $h('GET', '/employees/' . $nb['id'], 'admin');
$T->ok(array_column($l1['items'], 'full_name') === ['Staff Kedua'] && $s === 403 && $e['code'] === 'outlet_forbidden' && $s2 === 404, 'Admin cabang 1 tidak melihat karyawan cabang 2', json_encode([array_column($l1['items'], 'full_name'), $s, $s2]));
[$s, $l2] = $h('GET', '/employees', 'owner', null, ['outlet' => '2', 'status' => 'all']);
$T->ok($s === 200 && array_column($l2['items'], 'full_name') === ['Staff Baru'], 'Owner memilih cabang 2 dan melihat karyawannya', json_encode($l2));
call($hr, 'PUT', '/settings', 'owner', ['clock_in_schedule_only' => false], ['outlet' => '2']);
[$s, $a6, $e6] = $clock('in', 'newbie');
[$s2, $sh6] = call($pos, 'POST', '/shifts', 'newbie', ['opening_cash' => '0']);
$T->ok($s === 200 && (int) $q("SELECT outlet_id FROM hr_attendance WHERE id = {$a6['id']}") === 2 && $q("SELECT setting_value FROM hr_outlet_settings WHERE outlet_id = 1 AND setting_key = 'late_tolerance_minutes'") === '10', 'Aturan absen per cabang; absensi karyawan cabang 2 tersimpan di cabang 2', json_encode([$s, $a6, $e6]));
[, $ov1] = $h('GET', '/admin/overview', 'owner', null, ['outlet' => '1']);
[, $ov2] = $h('GET', '/admin/overview', 'owner', null, ['outlet' => 'all']);
$T->ok(count($ov1['stores']) === 1 && count($ov2['stores']) === 2, 'Ringkasan: satu cabang atau semua cabang terpisah per cabang');
[$s, , $e] = $h('GET', '/today', 'staff2', null, ['outlet' => '2']);
$T->ok($s === 403, 'Karyawan mengganti nomor cabang di permintaan → ditolak backend', json_encode($e));

// ================================================================ 8 revisions of 22 Dec 2026
$pdo->exec("UPDATE hr_attendance SET status = 'closed', clock_out_at = UTC_TIMESTAMP() WHERE status = 'open'");
$pdo->exec("UPDATE hr_attendance SET work_date = DATE_SUB(work_date, INTERVAL 60 DAY)");
$pdo->exec("UPDATE hr_store_reports SET business_date = DATE_SUB(business_date, INTERVAL 60 DAY)");
$pdo->exec("UPDATE pos_shifts SET status = 'closed', closed_at = UTC_TIMESTAMP(), business_date = DATE_SUB(business_date, INTERVAL 60 DAY)");
$photos = static fn (string $where = '1=1'): int => (int) $q("SELECT COUNT(*) FROM hr_photos WHERE $where");
$files = static fn (): int => count(glob("$storage/uploads/*/*") ?: []) + count(glob("$storage/uploads/*.*") ?: []);
$stage = static fn (string $who, string $purpose, ?string $key = null, array $f = []): array => $upload('/uploads', $who, ['purpose' => $purpose, 'upload_key' => $key ?? idem(), 'photo_live' => '1'] + $f);

// ---- 6: attendance only from a phone or tablet
$at1 = ['lat' => '-5.147865', 'lng' => '119.432732', 'accuracy' => '12'];
$agents = [
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36' => false,
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.0 Safari/605.1.15' => false,
    'Mozilla/5.0 (X11; Linux x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36' => false,
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1' => true,
    'Mozilla/5.0 (iPad; CPU OS 12_5 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1' => true,
    'Mozilla/5.0 (Linux; Android 14; SM-X910) AppleWebKit/537.36 Chrome/131.0 Safari/537.36' => true,
];
foreach ($agents as $agent => $allowed) {
    $GLOBALS['device'] = $agent;
    [$s, , $e] = $h('GET', '/attendance', 'staff2');
    [$s2, , $e2] = $h('POST', '/attendance/check-location', 'staff2', $at1);
    [$s3, , $e3] = $h('POST', '/attendance/clock-in', 'staff2', $at1);
    $blocked = array_map(static fn (array $x): bool => ($x['code'] ?? '') === 'mobile_only', [$e, $e2, $e3]);
    $T->ok($blocked === ($allowed ? [false, false, false] : [true, true, true]) && ($allowed || $s === 403), 'Absensi dari ' . substr($agent, 12, 34) . ($allowed ? ' boleh' : ' ditolak'), json_encode([$s, $s2, $s3, $e3]));
}
$GLOBALS['device'] = array_key_first($agents);
[$s, , $e] = $h('GET', '/attendance', 'staff2');
$T->ok($e['message'] === 'Absensi hanya dapat diakses melalui HP atau tablet. Silakan buka halaman ini dari perangkat mobile.', 'Pesan untuk desktop sesuai');
$T->ok($h('GET', '/today', 'staff2')[0] === 200 && $h('GET', '/payroll/mine', 'staff2')[0] === 200 && $h('GET', '/attendance', 'admin')[0] === 200, 'Desktop: fitur karyawan lain dan rekap absensi Admin tetap terbuka');
$GLOBALS['extraHeaders'] = ['x-device' => 'tablet'];
$GLOBALS['device'] = array_keys($agents)[1];
$T->ok($h('GET', '/attendance', 'staff2')[0] === 200, 'Tablet yang mengaku sebagai komputer (iPad baru) dikenali aplikasi dan boleh');
unset($GLOBALS['device'], $GLOBALS['extraHeaders']);

// ---- 2: photos that are sent before their record exists
$key = idem();
[$s, $p1] = $stage('staff2', 'attendance', $key);
[$s2, $p2] = $stage('staff2', 'attendance', $key);
$T->ok($s === 201 && $s2 === 201 && $p1['id'] === $p2['id'] && $photos("upload_key = '$key'") === 1, 'Foto yang terkirim dua kali (sinyal putus) hanya tersimpan sekali', json_encode([$p1, $p2]));
[$s] = call($hr, 'GET', '/photos/' . $p1['id'], 'staff2');
[$s2] = call($hr, 'GET', '/photos/' . $p1['id'], 'admin');
$T->ok($s === 200 && $s2 === 404, 'Foto yang belum dipakai hanya terlihat oleh pengirimnya');
$T->ok($stage('staff2', 'payment_proof')[0] === 403 && $stage('staff2', 'checklist_example')[0] === 403 && $stage('staff2', 'lain')[0] === 422, 'Karyawan tidak bisa mengunggah jenis foto milik Admin');
$bad = "$storage/tmp/bad.jpg";
file_put_contents($bad, '<?php echo 1;');
[$s, , $e] = call($hr, 'POST', '/uploads', 'staff2', ['purpose' => 'attendance', 'upload_key' => idem()], [], ['file' => ['name' => 'x.jpg', 'type' => 'image/jpeg', 'tmp_name' => $bad, 'error' => 0, 'size' => 13]]);
$T->ok($s === 422, 'File yang bukan foto ditolak', json_encode([$s, $e]));
[$s, , $e] = $h('POST', '/attendance/clock-in', 'staff2', $at1 + ['photo_id' => $photos() + 999]);
[, $pn] = $stage('newbie', 'attendance');
[$s2, , $e2] = $h('POST', '/attendance/clock-in', 'staff2', $at1 + ['photo_id' => $pn['id']]);
$T->ok($s === 409 && $s2 === 409 && $e['code'] === 'photo_unavailable' && $e2['code'] === 'photo_unavailable', 'Absen memakai nomor foto orang lain (cabang lain) ditolak', json_encode([$e, $e2]));
$pdo->exec("UPDATE hr_photos SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 45 MINUTE) WHERE id = {$p1['id']}");
[$s, , $e] = $h('POST', '/attendance/clock-in', 'staff2', $at1 + ['photo_id' => $p1['id']]);
$T->ok($s === 409 && $e['code'] === 'photo_expired', 'Foto absen yang sudah lama ditolak', json_encode($e));
[, $p3] = $stage('staff2', 'attendance');
[$s, $a] = $h('POST', '/attendance/clock-in', 'staff2', $at1 + ['photo_id' => $p3['id']]);
$T->ok($s === 200 && ($a['in']['photo'] ?? '') === 'photos/' . $p3['id'] && $a['in']['photo_live'] === true, 'Absen masuk memakai foto yang sudah terkirim lebih dulu', json_encode([$s, $a]));
[$s] = $h('DELETE', '/uploads/' . $p3['id'], 'staff2');
$T->ok($photos("id = {$p3['id']}") === 1 && $photos("id = {$p3['id']} AND owner_type = 'attendance_in'") === 1, 'Foto yang sudah dipakai tidak bisa dibuang');
[$s, $d] = $h('DELETE', '/uploads/' . $p1['id'], 'admin');
[$s2, $d2] = $h('DELETE', '/uploads/' . $p1['id'], 'staff2');
$T->ok($d['removed'] === false && $d2['removed'] === true && $photos("id = {$p1['id']}") === 0, 'Foto yang belum dipakai hanya bisa dibuang pengirimnya');
$pdo->exec("UPDATE hr_photos SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE id IN ({$pn['id']}, {$p3['id']})");
$stage('staff2', 'attendance');
$T->ok($photos("id = {$pn['id']}") === 0 && $photos("id = {$p3['id']}") === 1, 'Foto yang tidak dipakai lebih dari 24 jam dibersihkan, foto yang dipakai tetap ada');

// ---- 3 + 4: scope Buka / Tutup / Keduanya and photo on by default
$pdo->exec('UPDATE hr_checklist_items SET is_active = 0');
$titles = static fn (string $kind, array $q2 = []): array => array_column(array_filter($h('GET', "/checklists/$kind", 'admin', null, $q2)[1]['items'], static fn (array $i): bool => $i['is_active']), 'title');
[, $ex] = $stage('owner', 'checklist_example');
[$s, $a1, $e] = $h('POST', '/checklists', 'owner', ['kind' => 'opening', 'title' => 'Lap meja', 'instructions' => 'Pakai lap bersih', 'example_upload_id' => $ex['id']]);
$T->ok($s === 201 && $a1['photo_required'] === true && $a1['photo_min'] === 1 && $a1['example_photo'] === 'photos/' . $ex['id'], 'Tugas baru: Wajib pakai foto menyala dan minimal 1 foto; contoh foto ikut tersimpan', json_encode([$a1, $e]));
[$s, $a2] = $h('POST', '/checklists', 'owner', ['kind' => 'opening', 'title' => 'Sapu lantai', 'photo_required' => false]);
[$s2, $b2] = $h('PUT', '/checklists/' . $a2['id'], 'owner', ['kind' => 'opening', 'title' => 'Sapu lantai']);
$T->ok($a2['photo_required'] === false && $b2['photo_required'] === false, 'Pilihan foto yang dimatikan tetap mati saat tugas diubah lagi', json_encode($b2));
$T->ok($h('PUT', '/checklists/' . $a1['id'], 'owner', ['kind' => 'opening', 'title' => 'Lap meja', 'photo_required' => true, 'photo_min' => 0])[0] === 422 && $h('PUT', '/checklists/' . $a1['id'], 'owner', ['kind' => 'opening', 'title' => 'Lap meja', 'photo_required' => true, 'photo_min' => 11])[0] === 422, 'Jumlah foto minimal di luar 1 sampai 10 ditolak');
$count = (int) $q('SELECT COUNT(*) FROM hr_checklist_items');
[$s, $m] = $h('PUT', '/checklists/' . $a1['id'], 'owner', ['kind' => 'both', 'title' => 'Lap meja', 'instructions' => 'Pakai lap bersih']);
$T->ok($s === 200 && $titles('opening') === ['Lap meja', 'Sapu lantai'] && $titles('closing') === ['Lap meja'] && (int) $q('SELECT COUNT(*) FROM hr_checklist_items') === $count && $m['instructions'] === 'Pakai lap bersih' && $m['example_photo'] === $a1['example_photo'],
    'Keduanya: satu tugas tampil di Buka dan Tutup Toko, instruksi dan contoh foto tetap', json_encode([$titles('opening'), $titles('closing')]));
[, $a3] = $h('POST', '/checklists', 'owner', ['kind' => 'both', 'title' => 'Buang sampah', 'photo_required' => false]);
$T->ok($h('POST', '/checklists', 'owner', ['kind' => 'lain', 'title' => 'x'])[0] === 422, 'Lingkup yang tidak dikenal ditolak');

// ---- 1: order per outlet, for admin, employee and preview alike
[$s, $l, $e] = $h('POST', '/checklists/opening/reorder', 'admin', ['ids' => [$a3['id'], $a2['id'], $a1['id']]]);
$want = ['Buang sampah', 'Sapu lantai', 'Lap meja'];
$T->ok($s === 200 && $titles('opening') === $want && $titles('closing') === ['Lap meja', 'Buang sampah'], 'Urutan Buka Toko tersimpan; urutan Tutup Toko tidak ikut berubah', json_encode([$e, $titles('opening'), $titles('closing')]));
$T->ok($titles('opening', ['outlet' => '1']) === $want && array_column(array_filter(call($hr, 'GET', '/checklists/opening', 'owner', null, ['outlet' => '2'])[1]['items'], static fn (array $i): bool => $i['is_active']), 'title') === ['Lap meja', 'Sapu lantai', 'Buang sampah'], 'Urutan cabang 1 tidak mengubah cabang 2');
$T->ok($h('POST', '/checklists/opening/reorder', 'staff2', ['ids' => [$a1['id']]])[0] === 403 && $h('POST', '/checklists/opening/reorder', 'admin', ['ids' => [$a1['id'], 999999]])[0] === 422 && $h('POST', '/checklists/opening/reorder', 'owner', ['ids' => [$a1['id']]], ['outlet' => 'all'])[0] >= 400, 'Mengurutkan: karyawan ditolak, tugas asing ditolak, Semua Cabang ditolak');
$before = [$photos(), (int) $q('SELECT COUNT(*) FROM hr_store_reports'), (int) $q('SELECT COUNT(*) FROM hr_audit_logs')];
[$s, $pv] = $h('GET', '/checklists/opening/preview', 'admin', null, ['all' => '1']);
$T->ok($s === 200 && array_column($pv['items'], 'title') === $want && $h('GET', '/checklists/opening/preview', 'staff2')[0] === 403 && $before === [$photos(), (int) $q('SELECT COUNT(*) FROM hr_store_reports'), (int) $q('SELECT COUNT(*) FROM hr_audit_logs')], 'Preview: urutan sama, hanya Admin, tidak menyimpan apa pun', json_encode(array_column($pv['items'] ?? [], 'title')));

// ---- the employee fills the report in
call($pos, 'POST', '/shifts', 'staff2', ['opening_cash' => '0']);
[$s, $rp, $e] = $h('GET', '/reports/opening/current', 'staff2');
$T->ok($s === 200 && array_column($rp['items'], 'title') === $want && array_keys($pv['items'][0]) === array_keys($rp['items'][0]), 'Karyawan melihat urutan dan data yang sama dengan Preview', json_encode([$e, array_column($rp['items'] ?? [], 'title')]));
$key = idem();
$path = '/reports/opening/items/' . $a1['id'] . '/photos';
[$s, $f1, $e] = $upload($path, 'staff2', ['upload_key' => $key, 'photo_live' => '1']);
[$s2, $f2] = $upload($path, 'staff2', ['upload_key' => $key, 'photo_live' => '1']);
$T->ok($s === 201 && $f1['photo']['id'] === $f2['photo']['id'] && $photos("owner_type = 'report_item' AND upload_key = '$key'") === 1, 'Foto laporan yang dikirim ulang tidak dobel', json_encode([$s, $f1, $e]));
$T->ok($upload('/reports/opening/items/' . $a2['id'] . '/photos', 'staff2', ['upload_key' => $key])[0] >= 400, 'Kunci foto yang sama tidak bisa dipakai untuk tugas lain');
[$s] = $h('POST', '/checklists/opening/reorder', 'admin', ['ids' => [$a1['id'], $a2['id'], $a3['id']]]);
$T->ok(array_column($h('GET', '/reports/opening/current', 'staff2')[1]['items'], 'title') === ['Lap meja', 'Sapu lantai', 'Buang sampah'], 'Laporan hari ini yang belum dikirim langsung mengikuti urutan baru');
foreach ([$a1, $a2, $a3] as $i) {
    $h('POST', '/reports/opening/items/' . $i['id'], 'staff2', ['checked' => true]);
}
$foreign = (int) $q("SELECT MIN(id) FROM hr_photos WHERE owner_type = 'report_item'");
[$s, , $e] = $h('POST', '/reports/opening/submit', 'staff2', ['photo_ids' => [$f1['photo']['id'], $foreign]]);
$T->ok($s === 409 && $e['code'] === 'photos_changed', 'Laporan dengan nomor foto dari laporan lain ditolak', json_encode($e));
[$s, $r1, $e] = $h('POST', '/reports/opening/submit', 'staff2', ['photo_ids' => [$f1['photo']['id']]]);
[$s2, $r2] = $h('POST', '/reports/opening/submit', 'staff2', ['photo_ids' => [$f1['photo']['id']]]);
$T->ok($s === 200 && $s2 === 200 && $r1['id'] === $r2['id'] && (int) $q("SELECT COUNT(*) FROM hr_audit_logs WHERE action = 'report.opening_submitted' AND target_id = {$r1['id']}") === 1, 'Tombol Kirim ditekan dua kali: satu laporan', json_encode([$s, $s2, $e, $r1['id'] ?? $r1]));
$T->ok($upload($path, 'staff2', ['upload_key' => idem()])[0] === 409, 'Foto yang datang setelah laporan terkirim ditolak');
$snap = static fn (): string => (string) $q("SELECT GROUP_CONCAT(title ORDER BY sort_order) FROM hr_store_report_items WHERE report_id = {$r1['id']}");
$was = $snap();
$h('POST', '/checklists/opening/reorder', 'admin', ['ids' => [$a3['id'], $a2['id'], $a1['id']]]);
$h('PUT', '/checklists/' . $a1['id'], 'owner', ['kind' => 'closing', 'title' => 'Lap meja']);
$T->ok($snap() === $was && $titles('opening') === ['Buang sampah', 'Sapu lantai'] && in_array('Lap meja', $titles('closing'), true) && (int) $q("SELECT COUNT(*) FROM hr_store_report_items WHERE report_id = {$r1['id']} AND checklist_item_id = {$a1['id']}") === 1, 'Laporan terkirim tidak berubah oleh urutan baru atau tugas yang dipindah ke Tutup Toko', $was . ' / ' . $snap());

// ---- payment proof that was sent while the form was still open
$slip2 = (int) $q("SELECT s.id FROM hr_payslips s JOIN hr_payroll_runs r ON r.id = s.run_id WHERE r.status = 'final' AND s.net > (SELECT COALESCE(SUM(amount), 0) FROM hr_payments p WHERE p.payslip_id = s.id AND p.reversed_at IS NULL) + 100 ORDER BY s.id DESC LIMIT 1");
[, $pf] = $stage('owner', 'payment_proof');
$pay = ['amount' => '100', 'paid_on' => $today, 'method' => 'Transfer', 'idempotency_key' => idem(), 'photo_id' => $pf['id']];
[$s, , $e] = $h('POST', "/payroll/payslips/$slip2/payments", 'owner', $pay);
$T->ok($s === 200 && $photos("id = {$pf['id']} AND owner_type = 'payment_proof' AND owner_id > 0") === 1, 'Bukti bayar yang sudah terkirim ikut tersimpan pada pembayarannya', json_encode([$slip2, $s, $e]));

// ================================================================ failures: database down, Portal down
putenv('DB_PORT=1');
$down = new VanDamik\Karyawan\App();
[$s, , $e] = call($down, 'GET', '/today', 'staff');
$T->ok($s === 503 && in_array($e['code'], ['database_unavailable', 'service_unavailable'], true), 'Database mati → 503 dengan pesan jelas (bukan error mentah)', json_encode([$s, $e]));
putenv("DB_PORT=$port");
putenv('PORTAL_API_URL=http://127.0.0.1:1');
[$s, , $e] = call(new VanDamik\Karyawan\App(), 'GET', '/today', 'staff');
$T->ok($s === 503, 'Portal tidak bisa dihubungi → 503 (akses tidak dibuka diam-diam)', json_encode([$s, $e]));
putenv('PORTAL_API_URL=http://127.0.0.1:' . PORTAL_PORT);
$T->ok(!is_file("$storage/logs/app-" . gmdate('Y-m-d') . '.log') || !str_contains((string) file_get_contents("$storage/logs/app-" . gmdate('Y-m-d') . '.log'), 'vds_'), 'Log tidak memuat token sesi');
$setting(['attendance_photo_required' => false, 'location_enabled' => false]);
$log = "$storage/logs/app-" . gmdate('Y-m-d') . '.log';
$errors = is_file($log) ? array_filter(explode("\n", (string) file_get_contents($log)), static fn (string $l): bool => $l !== '' && !str_contains($l, '[2002]')) : [];
$T->ok($errors === [], 'Tidak ada error server yang tidak disengaja selama pengujian', implode("\n", $errors));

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
