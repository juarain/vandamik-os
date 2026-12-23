<?php

/**
 * Integration tests for Van Damik Kontrak on a real MariaDB/MySQL database with the real Portal schema and
 * the real authentication path (tests/fake-portal.php answers for the Portal API). Creates and drops its
 * own database.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
 */

declare(strict_types=1);

const PORTAL_PORT = 8195;
$root = dirname(__DIR__, 2);
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$rootUser = getenv('DB_ROOT_USER') ?: 'root';
$rootPass = getenv('DB_ROOT_PASSWORD') ?: '';
$dbName = 'vdos_ct_' . bin2hex(random_bytes(3));
$storage = sys_get_temp_dir() . '/vdos-ct-test-' . bin2hex(random_bytes(3));
foreach (['cache', 'logs', 'ratelimit', 'uploads', 'tmp'] as $d) {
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
importSql($pdo, (string) file_get_contents("$root/Portal Login/cpanel-api/database/install.sql"));

foreach (['DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $dbName, 'DB_USERNAME' => $rootUser, 'DB_PASSWORD' => $rootPass,
    'PORTAL_API_URL' => 'http://127.0.0.1:' . PORTAL_PORT, 'PORTAL_ACCESS_CACHE_SECONDS' => 0, 'RATE_LIMIT_ENABLED' => 'false', 'PUBLIC_URL' => 'https://kontrak.contoh.test',
    'APP_KEY' => base64_encode(random_bytes(32)), 'APP_TIMEZONE' => 'Asia/Makassar', 'STORAGE_PATH' => $storage, 'CT_ENV_FILE' => __DIR__ . '/none.env'] as $k => $v) {
    putenv("$k=$v");
}
$portal = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . PORTAL_PORT, __DIR__ . '/fake-portal.php'], [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes);
register_shutdown_function(static function () use ($portal): void {
    proc_terminate($portal);
});
usleep(400_000);
require dirname(__DIR__) . '/src/bootstrap.php';
$app = new VanDamik\Kontrak\App();

$call = static function (string $method, string $path, array $headers, ?array $body, array $query, ?array $files) use ($app): array {
    $headers += ['content-type' => $files !== null ? 'multipart/form-data' : 'application/json', 'user-agent' => 'integration-test'];
    $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'kontrak.contoh.test'];
    $res = $app->handle(new VanDamik\Kontrak\Core\Request($method, $path, array_map('strval', $query), $headers, $files !== null || $body === null ? '' : (string) json_encode($body), $server, ...($files !== null ? [$files, []] : [])));

    return [$res->status, is_array($res->body ?? null) ? $res->body['data'] ?? null : null, is_array($res->body ?? null) ? $res->body['error'] ?? [] : [], $res];
};
/** The admin side. @return array{0: int, 1: mixed, 2: array<string, mixed>, 3: object} */
$h = static fn (string $method, string $path, ?string $who = 'owner', ?array $body = null, array $query = [], ?array $files = null): array =>
    $call($method, $path, $who !== null ? ['authorization' => 'Bearer vds_' . str_pad($who . '_', 43, 'z')] : [], $body, $query, $files);
/** The candidate side: $cookie is the session of a link. */
$k = static fn (string $method, string $path, ?string $cookie, ?array $body = null, ?array $files = null, string $origin = 'https://kontrak.contoh.test'): array =>
    $call($method, '/public' . $path, array_filter(['origin' => $origin, 'cookie' => $cookie !== null ? 'vdct_link=' . $cookie : null]), $body, [], $files);
$open = static function (string $url) use ($k): array {
    [$path, $key] = explode('#', $url);
    $r = $k('POST', '/open', null, ['slug' => basename($path), 'key' => $key]);
    preg_match('/vdct_link=([a-f0-9]+)/', $r[3]->headers()['Set-Cookie'] ?? '', $m);

    return [$r, $m[1] ?? null];
};
$q = static fn (string $sql) => $pdo->query($sql)->fetchColumn();
$n = 0;
$img = static function (string $kind, int $w = 900, int $hgt = 600) use ($storage, &$n): array {
    $i = imagecreatetruecolor($w, $hgt);
    imagealphablending($i, false);
    imagesavealpha($i, true);
    $clear = str_starts_with($kind, 'sig');
    imagefilledrectangle($i, 0, 0, $w, $hgt, $clear ? imagecolorallocatealpha($i, 0, 0, 0, 127) : imagecolorallocate($i, 90, 150, 210));
    if (in_array($kind, ['sig', 'sig2', 'sigwhite'], true)) {
        if ($kind === 'sigwhite') {
            imagefilledrectangle($i, 0, 0, $w, $hgt, imagecolorallocate($i, 255, 255, 255));
        }
        imagesetthickness($i, 7);
        for ($x = 0; $x < 30; $x++) {
            imageline($i, 150 + $x * 18, 300 + (int) (90 * sin($x / ($kind === 'sig2' ? 3 : 2))), 168 + $x * 18, 300 + (int) (90 * sin(($x + 1) / ($kind === 'sig2' ? 3 : 2))), imagecolorallocate($i, 20, 30, 90));
        }
    }
    $path = "$storage/tmp/" . ++$n . '.bin';
    $kind === 'jpg' ? imagejpeg($i, $path) : imagepng($i, $path);

    return ['file' => ['name' => 'foto.' . $kind, 'type' => 'image/png', 'tmp_name' => $path, 'error' => 0, 'size' => filesize($path)]];
};
$dataUrl = static fn (array $file): string => 'data:image/png;base64,' . base64_encode((string) file_get_contents($file['file']['tmp_name']));

// ================================================================ install and access
[$s, $d] = $h('GET', '/health', null);
$T->ok($s === 200 && $d['status'] === 'ok' && $d['templates'] === 2 && $d['encryption'] === 'ok', 'Skema terpasang otomatis dengan 2 template awal', json_encode($d));
importSql($pdo, (string) file_get_contents(dirname(__DIR__) . '/database/install.sql'));
$T->ok((int) $q('SELECT COUNT(*) FROM ct_migrations') === 3 && (int) $q('SELECT COUNT(*) FROM ct_templates') === 2, 'install.sql aman diimpor ulang');

// ================================================================ upgrade: article "Pengunduran Diri"
$text = static fn (int $id): array => json_decode((string) $q("SELECT sections FROM ct_templates WHERE id = $id"), true);
$heads = static fn (int $id): array => array_column($text($id), 'heading');
$at = array_search('Pengunduran Diri', $heads(1), true);
$T->ok($at !== false && $heads(1)[$at + 1] === 'Berakhirnya Perjanjian' && in_array('Pengunduran Diri', $heads(2), true) && str_contains($text(1)[$at]['body'], '1 (satu) bulan') && str_contains($text(1)[$at]['body'], '50%'), 'Kedua template punya pasal Pengunduran Diri (1 bulan, sisa gaji 50%)');
$fresh = $text(1);
$lose = static function (int $id) use ($text, $pdo): array {
    $left = array_values(array_filter($text($id), static fn (array $x): bool => $x['heading'] !== 'Pengunduran Diri'));
    $left[0]['body'] = 'Naskah lama.';
    $pdo->prepare('UPDATE ct_templates SET sections = ? WHERE id = ?')->execute([json_encode($left), $id]);

    return $left;
};
$lose(1);
$old = $lose(2);
$pdo->exec("UPDATE ct_templates SET version = 3, updated_by_name = 'Pemilik' WHERE id = 2");
$pdo->exec("INSERT INTO ct_template_versions (template_id, version, content) VALUES (2, 2, '{}'), (2, 3, '{}')");
$pdo->exec("DELETE FROM ct_migrations WHERE version IN ('ct_2026_12_22_002', 'ct_2026_12_22_003')");
$db = VanDamik\Kontrak\App::database();
VanDamik\Kontrak\Core\Schema::migrate($db);
$T->ok($text(1) === $fresh && (int) $q('SELECT version FROM ct_templates WHERE id = 1') === 2 && (int) $q('SELECT COUNT(*) FROM ct_template_versions WHERE template_id = 1') === 2, 'Template bawaan yang belum diubah naik ke naskah baru sebagai versi 2');
$T->ok(count($heads(2)) === count($old) + 1 && $text(2)[0]['body'] === 'Naskah lama.' && in_array('Pengunduran Diri', $heads(2), true) && (int) $q('SELECT version FROM ct_templates WHERE id = 2') === 4, 'Template yang sudah diubah Owner hanya ditambah pasalnya');
$pdo->exec("DELETE FROM ct_migrations WHERE version IN ('ct_2026_12_22_002', 'ct_2026_12_22_003')");
VanDamik\Kontrak\Core\Schema::migrate($db);
$T->ok((int) $q('SELECT version FROM ct_templates WHERE id = 1') === 2 && (int) $q('SELECT version FROM ct_templates WHERE id = 2') === 4, 'Pembaruan template aman dijalankan ulang');
// upgrade ct_2026_12_22_003: a template from before still prints the break rule
$legacy = $text(2);
$legacy[0]['body'] = "1. Hari kerja: {{hari_kerja}}.\n2. Istirahat: {{aturan_istirahat}}.\n3. Jam kerja: pukul {{jam_masuk}} sampai {{jam_selesai}}.";
$pdo->prepare('UPDATE ct_templates SET sections = ? WHERE id = 2')->execute([json_encode($legacy)]);
$pdo->exec("DELETE FROM ct_migrations WHERE version = 'ct_2026_12_22_003'");
VanDamik\Kontrak\Core\Schema::migrate($db);
$T->ok($text(2)[0]['body'] === "1. Hari kerja: {{hari_kerja}}.\n2. Jam kerja: pukul {{jam_masuk}} sampai {{jam_selesai}}." && (int) $q('SELECT version FROM ct_templates WHERE id = 2') === 5
    && str_contains((string) $q('SELECT content FROM ct_template_versions WHERE template_id = 2 AND version = 5'), 'Jam kerja') && (int) $q('SELECT version FROM ct_templates WHERE id = 1') === 2, 'Upgrade: aturan istirahat dilepas dari template lama sebagai versi baru; template lain tidak berubah');
$cols = array_column($pdo->query("SHOW COLUMNS FROM ct_outlet_profiles")->fetchAll(PDO::FETCH_ASSOC), 'Field');
$T->ok(in_array('work_weekdays', $cols, true) && in_array('open_time', $cols, true) && in_array('break_rule', $cols, true), 'Upgrade: kolom hari/jam baru ada, kolom lama tetap (data lama tidak dihapus)');

$T->ok($h('GET', '/contracts', null)[0] === 401 && $h('GET', '/contracts', 'staff')[0] === 403, 'Tanpa login 401, karyawan biasa 403');
[$s, $me] = $h('GET', '/me', 'owner');
$T->ok($s === 200 && in_array('contracts.issue', $me['user']['capabilities'], true) && in_array('settings.manage', $me['user']['capabilities'], true), 'Owner punya semua izin');

// ================================================================ scenario 1: a new outlet
[$s, $o2] = $h('POST', '/outlets', 'owner', ['name' => 'Cabang  Kedua']);
$T->ok($s === 201 && $o2['name'] === 'Cabang Kedua' && (int) $q("SELECT COUNT(*) FROM outlets WHERE name = 'Cabang Kedua'") === 1, '1. Owner menambah cabang; masuk ke daftar cabang Portal', json_encode($o2));
$T->ok($h('POST', '/outlets', 'owner', ['name' => 'Cabang Kedua'])[0] === 422, 'Nama cabang kembar ditolak Portal dengan pesan di kolomnya');
$T->ok($h('POST', '/outlets', 'admin', ['name' => 'Cabang X'])[0] === 403, 'Admin tidak bisa menambah cabang');
$out2 = $o2['id'];
[$s, $pn] = $h('POST', '/preview', 'owner', ['template_id' => 1, 'outlet_id' => $out2]);
$pnText = json_encode($pn['document'] ?? null, JSON_UNESCAPED_UNICODE);
$T->ok($s === 200 && in_array('Alamat lengkap cabang', array_column($pn['missing'], 'label'), true) && !str_contains($pnText, 'Jl. ') && !str_contains($pnText, 'Buduk'), '6. Cabang tanpa alamat: ditandai kurang, alamat tidak ditebak dari cabang lain', json_encode($pn['missing'] ?? $pn));
$pdo->exec("INSERT INTO app_users (id, email, full_name, role_id, status) SELECT 1, 'owner@contoh.test', 'Owner Uji', id, 'active' FROM roles WHERE role_key = 'owner'");
$pdo->exec("INSERT INTO app_users (id, email, full_name, role_id, status) SELECT 2, 'admin@contoh.test', 'Admin Uji', id, 'active' FROM roles WHERE role_key = 'admin'");
$pdo->exec('INSERT INTO user_outlets (user_id, outlet_id) VALUES (2, 1)');
$prof = ['address' => 'jln raya  buduk no 88', 'province_code' => '51', 'regency_code' => '51.03', 'district' => 'mengwi', 'pic_name' => 'Kadek Uji', 'work_weekdays' => '123456', 'open_time' => '08:00', 'close_time' => '22:00',
    'shift_start' => '08:00', 'shift_end' => '16:00', 'other_info' => null];
[$s, $o] = $h('PUT', '/outlets/1', 'admin', $prof);
$T->ok($s === 200 && $o['profile']['address'] === 'Jl. Raya Buduk No. 88' && $o['profile']['district'] === 'Mengwi' && $o['missing'] === [], 'Data cabang tersimpan dan dirapikan', json_encode($o));
$T->ok($h('GET', "/outlets/$out2", 'admin')[0] === 404 && $h('PUT', "/outlets/$out2", 'admin', $prof)[0] === 404, 'Admin tidak bisa membuka cabang yang bukan bagiannya');
[$s, , $e] = $h('PUT', '/outlets/1', 'owner', ['regency_code' => '52.01', 'shift_start' => '25:00'] + $prof);
$T->ok($s === 422 && isset($e['fields']['regency_code'], $e['fields']['shift_start']), 'Kabupaten di provinsi lain dan jam salah ditolak');
[$s, , $e] = $h('PUT', '/outlets/1', 'owner', ['work_weekdays' => '', 'shift_end' => '08:00', 'close_time' => '8 pm'] + $prof);
$T->ok($s === 422 && isset($e['fields']['work_weekdays'], $e['fields']['shift_end'], $e['fields']['close_time']), 'Tanpa hari kerja, jam selesai = jam masuk, dan jam bukan format 24 jam ditolak', json_encode($e['fields'] ?? null));
[$s, $o] = $h('PUT', '/outlets/1', 'owner', ['work_weekdays' => '7654321', 'open_time' => '16:00', 'close_time' => '02:00', 'shift_start' => '17.00', 'shift_end' => '01:30'] + $prof);
$T->ok($s === 200 && $o['profile']['work_weekdays'] === '1234567' && $o['profile']['shift_start'] === '17:00' && $o['work']['open_hours'] === '16.00 sampai 02.00 keesokan harinya' && $o['work']['work_days'] === 'Setiap hari (Senin sampai Minggu)', 'Jam lewat tengah malam diterima dan dicetak "keesokan harinya"', json_encode($o['work'] ?? $o));
[$s, $o] = $h('PUT', '/outlets/1', 'admin', $prof);
$T->ok(!array_key_exists('break_rule', $o['profile']) && !in_array('Aturan istirahat cabang', array_column($o['missing'], 'label'), true), 'Aturan istirahat tidak ada lagi di data cabang');
$h('PUT', "/outlets/$out2", 'owner', ['address' => 'Jl. Gatot Subroto 5', 'regency_code' => '51.71', 'district' => null] + $prof);

// ================================================================ scenario 2: company and default signature
$job = ['outlet_id' => 1, 'candidate_name' => 'Budi  Santoso', 'candidate_phone' => '0812 1111 2222', 'position' => 'Barista', 'salary' => 2750000, 'start_date' => '2027-01-01', 'contract_type' => 'pkwt', 'duration_months' => 6, 'extra_terms' => null, 'template_id' => 1,
    'values' => ['tanggal_gajian' => '1']];
[$s, $c] = $h('POST', '/contracts', 'admin', $job);
$T->ok($s === 201 && $c['status'] === 'draft' && $c['candidate_name'] === 'Budi Santoso' && $c['end_date'] === '2027-06-30' && $c['number'] === null, '3. Draft kontrak dibuat; tanggal selesai dihitung', json_encode($c));
$id = $c['id'];
[$s, , $e] = $h('POST', "/contracts/$id/issue", 'owner');
$T->ok($s === 422 && $e['code'] === 'contract_incomplete' && str_contains($e['message'], 'Tanda tangan perusahaan') && str_contains($e['message'], 'Nama pemilik') && !str_contains($e['message'], 'Alamat perusahaan') && !str_contains($e['message'], 'Kota pembuatan'), 'Kontrak dengan data perusahaan kosong tidak bisa diterbitkan (alamat dan kota tidak diminta lagi)', $e['message'] ?? '');
$T->ok($h('POST', '/signatures', 'owner', null, [], $img('sig'))[0] === 409, 'Tanda tangan butuh nama penandatangan dulu');
$company = ['company_name' => 'Warung Van Damik', 'representative_name' => 'Pemilik Uji', 'representative_position' => 'Pemilik', 'company_phone' => '0812-0000-0000', 'company_email' => null];
$T->ok($h('PUT', '/settings/company', 'admin', $company)[0] === 403, 'Admin tidak bisa mengubah data perusahaan');
$T->ok($h('PUT', '/settings/company', 'owner', $company)[0] === 200, '2. Data perusahaan tersimpan');
$T->ok($h('POST', '/signatures', 'admin', null, [], $img('sig'))[0] === 403, 'Admin tidak bisa mengganti tanda tangan perusahaan');
$T->ok($h('POST', '/signatures', 'owner', null, [], $img('jpg'))[0] === 422, 'Tanda tangan harus PNG');
$T->ok($h('POST', '/signatures', 'owner', null, [], $img('sigempty'))[0] === 422, 'PNG kosong ditolak');
[$s, $set] = $h('POST', '/signatures', 'owner', null, [], $img('sig'));
$T->ok($s === 200 && $set['signature']['is_default'] && $set['missing'] === [], 'Tanda tangan default tersimpan', json_encode($set['missing'] ?? null));
$r = $h('GET', '/' . $set['signature']['url'], 'owner')[3];
$png = imagecreatefromstring((string) $r->rawContent());
$T->ok($r->headers()['Content-Type'] === 'image/png' && ((imagecolorat($png, 0, 0) >> 24) & 0x7F) > 120 && imagesx($png) < 700, 'Pratinjau tanda tangan transparan dan sudah dipotong pas');
$stored = (string) file_get_contents(glob("$storage/uploads/kontrak/*.bin")[0]);
$T->ok(!str_contains($stored, 'PNG') && str_starts_with($stored, 'VDC1'), 'File di penyimpanan terenkripsi');
[$s, $set] = $h('POST', '/settings/logo', 'owner', null, [], $img('jpg', 300, 300));
$T->ok($s === 200 && $set['logo'] !== null, 'Logo bisa diganti');
$h('DELETE', '/settings/logo', 'owner');

// ================================================================ scenario 3-5: contract, outlet data, link
[$s, $p] = $h('GET', "/contracts/$id/preview", 'admin');
$text = json_encode($p['document'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$T->ok($s === 200 && $p['missing'] === [] && str_contains($text, 'Jl. Raya Buduk No. 88') && str_contains($text, 'Kabupaten Badung, Bali') && str_contains($text, 'pukul 08.00 sampai 16.00') && str_contains($text, 'Rp2.750.000 (dua juta tujuh ratus lima puluh ribu rupiah)') && str_contains($text, '6 (enam) bulan'), '4. Preview memakai data cabang dan pekerjaan', $text);
$T->ok(str_contains($text, '[diisi calon karyawan]') && !str_contains($text, '{{') && !str_contains($text, 'Undang'), 'Preview menandai bagian yang diisi calon karyawan; tidak menyebut undang-undang');
$party = array_column($p['document']['parties'][0]['rows'], 1, 0);
$T->ok(str_starts_with($party['Alamat'], 'Jl. Raya Buduk No. 88, Kecamatan Mengwi, Kabupaten Badung') && str_starts_with($p['document']['place_date'], 'Badung, ') && str_contains($text, 'Senin sampai Sabtu') && !str_contains($text, 'stirahat'), '6/7. Alamat perusahaan dan kota dari cabang; hari kerja dari pilihan hari; tanpa aturan istirahat', json_encode([$party['Alamat'], $p['document']['place_date']]));
// "Lihat Preview": template and draft, read only
$before = $q('SELECT CONCAT((SELECT COUNT(*) FROM ct_contracts), "/", (SELECT COUNT(*) FROM ct_documents), "/", (SELECT COUNT(*) FROM ct_links), "/", (SELECT COUNT(*) FROM ct_audit_logs), "/", (SELECT MAX(updated_at) FROM ct_contracts))');
[$s, $pv] = $h('POST', '/preview', 'admin', ['template_id' => 1]);
$ptext = json_encode($pv['document'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$T->ok($s === 200 && str_contains($ptext, '[diisi calon karyawan]') && str_contains($ptext, '[diisi saat membuat kontrak]') && str_contains($ptext, 'Jl. Raya Buduk No. 88') && $pv['outlet']['id'] === 1, '5. Preview template tanpa karyawan: placeholder aman, data cabang terisi', substr($ptext, 0, 300));
[$s, $pd] = $h('POST', '/preview', 'admin', ['template_id' => 1, 'contract_id' => $id]);
$T->ok($s === 200 && str_contains(json_encode($pd['document'], JSON_UNESCAPED_UNICODE), 'Barista') && $pd['draft']['id'] === $id, 'Preview dari draft memakai data draft');
[$s, $pe] = $h('POST', '/preview', 'owner', ['content' => ['title' => 'Uji', 'intro' => '', 'closing' => '', 'sections' => [['heading' => 'A', 'body' => 'Alamat {{alamat_perusahaan}}, kota {{kota_cabang}}.']], 'fields' => []], 'outlet_id' => $out2]);
$T->ok($s === 200 && str_contains(json_encode($pe['document'], JSON_UNESCAPED_UNICODE), 'Jl. Gatot Subroto 5') && str_contains(json_encode($pe['document'], JSON_UNESCAPED_UNICODE), 'kota Denpasar'), 'Preview isi template yang belum disimpan, untuk cabang lain');
$T->ok($h('POST', '/preview', 'admin', ['template_id' => 1, 'outlet_id' => $out2])[0] === 404, 'Admin tidak bisa preview cabang yang bukan bagiannya');
$T->ok($h('POST', '/preview', 'owner', ['content' => ['title' => 'Uji', 'sections' => [['heading' => 'A', 'body' => '{{aturan_istirahat}}']]]])[0] === 422, 'Aturan istirahat tidak bisa dipakai lagi di template baru');
$r = $h('POST', '/preview/pdf', 'admin', ['template_id' => 1])[3];
$T->ok(str_starts_with((string) $r->rawContent(), '%PDF'), 'Preview bisa diunduh sebagai PDF (draf, tanpa tanda tangan)');
$T->ok($q('SELECT CONCAT((SELECT COUNT(*) FROM ct_contracts), "/", (SELECT COUNT(*) FROM ct_documents), "/", (SELECT COUNT(*) FROM ct_links), "/", (SELECT COUNT(*) FROM ct_audit_logs), "/", (SELECT MAX(updated_at) FROM ct_contracts))') === $before, 'Preview tidak menyimpan apa pun (kontrak, dokumen, link, riwayat tetap)');
$heads = array_column($p['document']['sections'], 'heading');
$T->ok(!in_array('Ketentuan Tambahan', $heads, true) && !in_array('Ketentuan Khusus Cabang', $heads, true) && $p['document']['sections'][count($heads) - 1]['no'] === count($heads), 'Pasal opsional yang kosong dilewati dan nomor pasal tetap urut');
$r = $h('GET', "/contracts/$id/pdf", 'admin')[3];
$T->ok(str_starts_with((string) $r->rawContent(), '%PDF-1.4') && str_contains($r->headers()['Content-Disposition'], 'budi-santoso-draf.pdf'), 'PDF draf bisa diunduh');
[$s, , $e] = $h('PUT', "/contracts/$id", 'admin', ['values' => ['tanggal_gajian' => ''], 'extra_terms' => 'Seragam disediakan.'] + $job);
$T->ok($h('POST', "/contracts/$id/issue", 'owner')[2]['missing'][0]['where'] === 'fields', 'Isian admin yang kosong menahan penerbitan');
$h('PUT', "/contracts/$id", 'admin', ['extra_terms' => 'Seragam disediakan.'] + $job);
$T->ok($h('POST', "/contracts/$id/issue", 'admin')[0] === 403, 'Admin tidak bisa memakai tanda tangan perusahaan sebelum diizinkan Owner');
[$s, $c] = $h('POST', "/contracts/$id/issue", 'owner');
$url = $c['link']['url'] ?? '';
$year = gmdate('Y');
$T->ok($s === 200 && $c['status'] === 'waiting_data' && preg_match('#^001/PK/VD/[IVX]+/' . $year . '$#', $c['number']) === 1, '5. Kontrak terbit dengan nomor', json_encode($c['number']));
$T->ok(preg_match('#^https://kontrak\.contoh\.test/kontrak/warung-van-damik/budi-santoso\#[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}$#', $url) === 1, 'Alamat link rapi', $url);
$T->ok($h('POST', "/contracts/$id/issue", 'owner')[0] === 409 && $h('PUT', "/contracts/$id", 'admin', $job)[0] === 409, 'Tidak bisa terbit dua kali atau mengubah kontrak yang sudah terbit');
$T->ok($h('GET', "/contracts/$id", 'admin')[1]['link']['url'] === null, 'Admin tanpa izin terbit tidak melihat isi link');
$T->ok((int) $q("SELECT COUNT(*) FROM ct_links WHERE key_enc LIKE '%" . str_replace('-', '', substr($url, -14)) . "%'") === 0, 'Kunci link tidak tersimpan sebagai teks biasa');

// ================================================================ scenario 6-9: the candidate fills in
[$r, $none] = $open(preg_replace('/.{4}$/', 'ZZZZ', $url));
$T->ok($r[0] === 403 && $r[2]['code'] === 'link_invalid' && $none === null, 'Kode akses salah ditolak');
$T->ok($open(str_replace('budi-santoso', 'orang-lain', $url))[0][2]['code'] === 'link_invalid', 'Kunci benar di alamat orang lain ditolak dengan jawaban yang sama');
$T->ok($k('GET', '/state', null)[0] === 401 && $k('GET', '/state', str_repeat('a', 64))[0] === 401, 'Tanpa membuka link tidak ada data');
[$r, $ck] = $open(strtolower($url));
$T->ok($r[0] === 200 && $r[1]['step'] === 'data' && $r[1]['outlet'] !== '' && $r[1]['position'] === 'Barista' && !str_contains(json_encode($r[1]), '2750000'), 'Link terbuka dan menampilkan cabang serta posisi', json_encode($r[1]));
$T->ok(str_contains($r[3]->headers()['Set-Cookie'], 'HttpOnly; SameSite=Strict') && str_contains($r[3]->headers()['Set-Cookie'], 'Secure'), 'Sesi calon karyawan memakai cookie aman');
$form = ['full_name' => 'BUDI SANTOSO', 'nick_name' => 'budi', 'birth_province' => '51', 'birth_date' => '2000-03-15', 'address_street' => 'jln melati  no 3, desa bduk, mengwi, BAli', 'address_province' => '51', 'address_regency' => '51.03', 'address_district' => 'Mengwi', 'whatsapp' => '0812 3456 7890', 'id_type' => 'ktp', 'nik' => '5103011503000001'];
$T->ok($k('POST', '/check', $ck, $form, null, 'https://jahat.test')[0] === 403, 'Permintaan dari situs lain ditolak (CSRF)');
[$s, , $e] = $k('POST', '/check', $ck, ['nik' => '123', 'whatsapp' => '0361', 'birth_date' => '2030-01-01', 'birth_province' => 'Bali', 'full_name' => 'Budi <script>'] + $form);
$T->ok($s === 422 && count(array_intersect(['nik', 'whatsapp', 'birth_date', 'birth_province', 'full_name'], array_keys($e['fields']))) === 5, '7. Data salah ditolak dengan pesan per kolom', json_encode($e));
[$s, $chk] = $k('POST', '/check', $ck, $form);
$T->ok($s === 200 && $chk['values']['address_street'] === 'Jl. Melati No. 3, Desa Bduk' && $chk['values']['whatsapp'] === '+6281234567890' && $chk['values']['full_name'] === 'BUDI SANTOSO', '9. Alamat dan nomor dirapikan, nama tidak diubah diam-diam', json_encode($chk['values'] ?? $e));
$T->ok(array_column($chk['suggestions'], 'to', 'field')['full_name'] === 'Budi Santoso' && !isset($chk['values']['nik']), 'Perbaikan nama hanya berupa saran');
$T->ok($k('POST', '/check', $ck, ['nik' => '5103011603000001'] + $form)[1]['suggestions'][2]['field'] === 'nik', 'NIK yang tidak cocok dengan tanggal lahir diberi peringatan');
$form = ['full_name' => 'Budi Santoso', 'nick_name' => 'Budi', 'address_street' => 'Jl. Melati No. 3, Desa Buduk'] + $form;
$T->ok($k('PUT', '/data', $ck, $form)[2]['fields']['photo'] === 'Foto KTP belum diunggah.', 'Foto KTP wajib untuk yang punya KTP');
file_put_contents("$storage/tmp/evil.php", '<?php echo 1;');
$T->ok($k('POST', '/photo', $ck, null, ['file' => ['name' => 'ktp.jpg', 'type' => 'image/jpeg', 'tmp_name' => "$storage/tmp/evil.php", 'error' => 0, 'size' => 13]])[0] === 422, 'File berbahaya yang menyamar sebagai foto ditolak');
$T->ok(str_contains($k('POST', '/photo', $ck, null, ['file' => ['size' => 9000000] + $img('jpg')['file']])[2]['fields']['file'], '8 MB'), 'File terlalu besar ditolak');
$T->ok($k('POST', '/photo', $ck, null, $img('jpg'))[0] === 200 && $k('GET', '/photo', $ck)[3]->headers()['Content-Type'] === 'image/jpeg', 'Foto identitas terunggah dan bisa dilihat pemiliknya');
$k('POST', '/photo', $ck, null, $img('jpg'));
$T->ok((int) $q("SELECT COUNT(*) FROM ct_files WHERE kind = 'identity' AND deleted_at IS NULL") === 1, 'Mengganti foto tidak meninggalkan foto lama');
$T->ok($k('POST', '/document', $ck)[2]['code'] === 'data_first' && $k('POST', '/sign', $ck, ['agree_data' => true, 'agree_read' => true, 'signature' => $dataUrl($img('sig')), 'sha256' => str_repeat('a', 64)])[0] === 409, 'Tidak bisa melompat ke tanda tangan');
[$s, $st] = $k('PUT', '/data', $ck, $form);
$T->ok($s === 200 && $st['status'] === 'data_complete' && $st['step'] === 'read' && !str_contains(json_encode($st), '5103011503000001') && str_ends_with($st['data']['nik_masked'], '0001'), '6. Data lengkap; NIK tidak ditampilkan utuh', json_encode($st));
$T->ok(!str_contains((string) $q('SELECT GROUP_CONCAT(CONCAT_WS(\'|\', nik_enc, original_enc)) FROM ct_candidates'), '5103011503000001') && !str_contains((string) $q('SELECT GROUP_CONCAT(context) FROM ct_audit_logs'), '5103011503000001'), 'NIK terenkripsi di database dan tidak ada di riwayat');
$T->ok($k('PUT', '/data', $ck, $form)[0] === 409, 'Data yang sudah dikirim terkunci');
$k('POST', '/reopen', $ck);
$T->ok($k('PUT', '/data', $ck, ['nik' => ''] + $form)[1]['status'] === 'data_complete', 'Ubah data: NIK yang sudah ada tidak perlu diketik ulang');

// ================================================================ scenario 15 (first half): masters change while it runs
$h('PUT', '/outlets/1', 'admin', ['address' => 'Jl. Pindah No. 99', 'shift_start' => '10:00'] + $prof);
$h('PUT', '/settings/company', 'owner', ['representative_name' => 'Pemilik Baru'] + $company);
$oldSig = (int) $q('SELECT id FROM ct_signatures WHERE is_default = 1');
$h('POST', '/signatures', 'owner', null, [], $img('sigwhite'));
$T->ok((int) $q('SELECT id FROM ct_signatures WHERE is_default = 1') > $oldSig && (int) $q('SELECT COUNT(*) FROM ct_signatures') === 2, 'Mengganti tanda tangan menyimpan versi baru');

// ================================================================ scenario 10-12: read, sign, PDF
[$s, $doc] = $k('POST', '/document', $ck);
$text = json_encode($doc['document'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$T->ok($s === 200 && $doc['version'] === 1 && str_contains($text, 'NIK 5103011503000001') && str_contains($text, 'Budi Santoso') && str_contains($text, 'Bali, 15 Maret 2000') && !str_contains($text, '[diisi') && !str_contains($text, '[belum') && !str_contains($text, '[dibuat'), 'Naskah untuk calon karyawan lengkap');
$T->ok(str_contains($text, 'Jl. Raya Buduk No. 88') && str_contains($text, 'Pemilik Uji') && !str_contains($text, 'Pindah') && !str_contains($text, 'Pemilik Baru'), '15a. Perubahan master tidak mengubah kontrak yang sudah terbit');
$T->ok($h('GET', "/contracts/$id", 'admin')[1]['status'] === 'waiting_signature', 'Status menjadi Menunggu Tanda Tangan');
$sign = ['agree_data' => true, 'agree_read' => true, 'signature' => $dataUrl($img('sig2')), 'sha256' => $doc['sha256']];
$T->ok($k('POST', '/sign', $ck, ['agree_read' => false] + $sign)[2]['fields']['agree_read'] !== '', 'Wajib menyetujui pernyataan');
$T->ok($k('POST', '/sign', $ck, ['signature' => $dataUrl($img('sigempty'))] + $sign)[0] === 422, 'Kanvas kosong ditolak');
$T->ok($k('POST', '/sign', $ck, ['sha256' => str_repeat('0', 64)] + $sign)[2]['code'] === 'document_changed', 'Naskah yang berbeda dari yang dibaca tidak bisa ditandatangani');
$T->ok($k('GET', '/pdf', $ck)[0] === 409, 'PDF final belum ada sebelum tanda tangan');
[$s, $st] = $k('POST', '/sign', $ck, $sign);
$T->ok($s === 200 && $st['status'] === 'completed' && $st['step'] === 'done', '10. Kontrak ditandatangani', json_encode($st));
$T->ok($k('POST', '/sign', $ck, $sign)[1]['status'] === 'completed' && (int) $q('SELECT COUNT(*) FROM ct_signings') === 1 && (int) $q("SELECT COUNT(*) FROM ct_files WHERE kind = 'final_pdf'") === 1, 'Kirim ulang tidak membuat tanda tangan atau PDF kedua');
$pdf1 = (string) $k('GET', '/pdf', $ck)[3]->rawContent();
$pdf2 = (string) $h('GET', "/contracts/$id/pdf", 'admin')[3]->rawContent();
$T->ok(str_starts_with($pdf1, '%PDF') && $pdf1 === $pdf2 && hash('sha256', $pdf1) === $q("SELECT final_sha256 FROM ct_contracts WHERE id = $id"), '11-12. PDF final sama untuk calon karyawan dan admin, sesuai catatan', (string) strlen($pdf1));
$T->ok(substr_count($pdf1, '/Subtype /Image') === 3 && str_contains($pdf1, 'Halaman') === false, 'PDF memuat logo dan dua tanda tangan');
if (getenv('KEEP_PDF')) {
    file_put_contents(getenv('KEEP_PDF'), $pdf1);
}
[$s, $c] = $h('GET', "/contracts/$id", 'admin');
$T->ok($c['signing']['signer_name'] === 'Budi Santoso' && $c['signing']['company_signature'] === $oldSig && $c['signing']['document_sha256'] === $doc['sha256'], 'Bukti tanda tangan dan versi tanda tangan perusahaan tersimpan');
$T->ok($c['candidate']['changes'][0] === ['field' => 'full_name', 'label' => 'Nama lengkap', 'from' => 'BUDI SANTOSO', 'to' => $c['candidate']['full_name']], 'Admin melihat isian asli sebelum dirapikan', json_encode($c['candidate']['changes']));

// ================================================================ scenario 13-15: ended links, privacy, old contracts
$T->ok($h('POST', "/contracts/$id/withdraw", 'owner')[0] === 409 && $h('POST', "/contracts/$id/cancel", 'owner', ['reason' => 'x'])[0] === 409 && $h('PUT', "/contracts/$id", 'owner', $job)[0] === 409, 'Kontrak selesai tidak bisa diubah, ditarik, atau dibatalkan');
$h('POST', '/contracts/' . $id . '/disable-link', 'owner');
$T->ok($k('GET', '/state', $ck)[0] === 403 && $open($url)[0][2]['code'] === 'link_revoked', '13. Link yang dinonaktifkan langsung berhenti bekerja');
[$s, $c] = $h('POST', "/contracts/$id/renew-link", 'owner');
$T->ok($c['status'] === 'completed' && $c['link']['url'] !== $url && $open($url)[0][0] === 403 && $open($c['link']['url'])[0][1]['step'] === 'done', 'Link baru hanya untuk mengunduh salinan; link lama tetap mati');
$T->ok($h('GET', "/contracts/$id/identity", 'staff')[0] === 403 && $h('GET', "/contracts/$id/identity", null)[0] === 401 && $h('GET', "/contracts/$id/identity", 'admin')[0] === 200, '14. Foto identitas hanya untuk Owner dan Admin');
$T->ok($h('POST', "/contracts/$id/identity-number", 'admin')[1]['nik'] === '5103011503000001' && (int) $q("SELECT COUNT(*) FROM ct_audit_logs WHERE action IN ('identity.viewed', 'identity.number_viewed')") === 2, 'Melihat NIK dan foto identitas tercatat di riwayat');
$pdo->exec("UPDATE outlets SET name = 'Nama Baru' WHERE id = 1");
$T->ok($h('GET', "/contracts/$id/pdf", 'admin')[3]->rawContent() === $pdf1 && str_contains(json_encode($h('GET', "/contracts/$id/preview", 'admin')[1]['document']), $c['outlet_snapshot']['name']) && $c['outlet_snapshot']['name'] !== 'Nama Baru', '15. Kontrak lama tetap sama setelah master berubah');
$file = "$storage/uploads/kontrak/" . $q("SELECT f.file_name FROM ct_files f JOIN ct_contracts c ON c.final_file_id = f.id WHERE c.id = $id");
$raw = (string) file_get_contents($file);
file_put_contents($file, substr($raw, 0, -1) . chr(ord($raw[-1]) ^ 1));
$T->ok($h('GET', "/contracts/$id/pdf", 'admin')[2]['code'] === 'file_changed', 'PDF yang diutak-atik di server tidak pernah diberikan');
file_put_contents($file, $raw);

// second outlet is invisible for this admin
[, $c2] = $h('POST', '/contracts', 'owner', ['outlet_id' => $out2, 'candidate_name' => 'Budi Santoso', 'candidate_phone' => null, 'template_id' => 2, 'contract_type' => 'pkwtt'] + $job);
$id2 = $c2['id'];
$T->ok($c2['end_date'] === null && $h('GET', "/contracts/$id2", 'admin')[0] === 404 && $h('POST', "/contracts/$id2/cancel", 'admin', ['reason' => 'x'])[0] === 404 && $h('POST', '/contracts', 'admin', ['outlet_id' => $out2] + $job)[0] === 422, 'Admin tidak bisa membuka atau membuat kontrak cabang lain');
$T->ok($h('GET', '/contracts', 'admin')[1]['total'] === 1 && $h('GET', '/contracts', 'owner')[1]['total'] === 2 && $h('GET', '/activity', 'admin')[1]['total'] < $h('GET', '/activity', 'owner')[1]['total'], 'Daftar dan riwayat mengikuti cabang');
[$s, , $e] = $h('POST', '/contracts', 'owner', ['template_id' => 2] + $job);
$T->ok($s === 422 && isset($e['fields']['template_id']), 'Template harus sesuai jenis kontrak');

// ================================================================ scenario 8: no KTP yet
[, $c2, $e] = $h('POST', "/contracts/$id2/issue", 'owner');
$T->ok(str_contains($c2['link']['url'] ?? '', '/budi-santoso-2#') && str_starts_with($c2['number'], '002/'), 'Nama yang sama mendapat alamat sendiri dan nomor berikutnya', json_encode($e));
$ck2 = $open($c2['link']['url'])[1];
$minor = ['full_name' => 'Ayu Uji', 'nick_name' => 'Ayu', 'birth_date' => (gmdate('Y') - 17) . '-01-05', 'id_type' => 'student_card', 'nik' => ''] + $form;
$T->ok($k('PUT', '/data', $ck2, $minor)[2]['fields']['photo'] === 'Foto kartu pelajar belum diunggah.', '8. Tanpa KTP: NIK tidak dipaksa, kartu pelajar diminta');
$k('POST', '/photo', $ck2, null, $img('png'));
$T->ok($k('PUT', '/data', $ck2, $minor)[1]['status'] === 'data_complete', 'Data dengan kartu pelajar diterima');
$doc2 = $k('POST', '/document', $ck2)[1];
$T->ok(str_contains(json_encode($doc2['document']), 'Kartu pelajar (belum memiliki KTP)') && str_contains(json_encode($doc2['document']), 'Pemilik Baru'), 'Naskah menyebut kartu pelajar dan memakai data perusahaan terbaru');
$T->ok($k('GET', '/photo', $ck2)[3]->rawContent() !== null && $k('POST', '/sign', $ck2, ['sha256' => $doc['sha256']] + $sign)[2]['code'] === 'document_changed', 'Sesi satu kontrak tidak bisa memakai naskah kontrak lain');

// data returned by the admin, changed by the candidate → new document version
$T->ok($h('POST', "/contracts/$id2/ask-correction", 'owner', ['note' => 'Foto buram'])[1]['status'] === 'waiting_data' && $k('GET', '/state', $ck2)[1]['note'] === 'Foto buram', 'Admin bisa meminta data diperbaiki');
$k('PUT', '/data', $ck2, ['full_name' => 'Ayu Uji Dewi'] + $minor);
$T->ok($k('POST', '/sign', $ck2, ['sha256' => $doc2['sha256']] + $sign)[0] === 409 && $k('POST', '/document', $ck2)[1]['version'] === 2, 'Data berubah membuat versi naskah baru');

// expiry
$pdo->exec("UPDATE ct_links SET expires_at = '2020-01-01' WHERE contract_id = $id2 AND revoked_at IS NULL");
$T->ok($k('GET', '/state', $ck2)[2]['code'] === 'link_expired' && $k('POST', '/sign', $ck2, $sign)[0] === 403 && $open($c2['link']['url'])[0][2]['code'] === 'link_expired', '13. Link kedaluwarsa tidak bisa dipakai, juga di sesi yang sedang terbuka');
$T->ok($h('GET', "/contracts/$id2", 'owner')[1]['status'] === 'expired' && $h('GET', '/dashboard', 'owner')[1]['counts']['expired'] === 1, 'Status menjadi Kedaluwarsa dan terhitung di ringkasan');
$c2 = $h('POST', "/contracts/$id2/renew-link", 'owner')[1];
$T->ok($c2['status'] === 'waiting_signature' && $open($c2['link']['url'])[0][1]['step'] === 'sign', 'Membuat ulang link melanjutkan dari langkah terakhir');

// withdraw → change → issue again keeps the number
$h('POST', "/contracts/$id2/withdraw", 'owner');
$T->ok($open($c2['link']['url'])[0][0] === 403 && $h('PUT', "/contracts/$id2", 'owner', ['outlet_id' => $out2, 'candidate_name' => 'Ayu Uji', 'template_id' => 2, 'contract_type' => 'pkwtt', 'salary' => 3000000] + $job)[1]['salary'] === 3000000, 'Ditarik menjadi draft: link mati, isi bisa diubah');
[, $c2, $e] = $h('POST', "/contracts/$id2/issue", 'owner');
$T->ok(str_starts_with($c2['number'], '002/') && $c2['status'] === 'waiting_data', 'Terbit lagi dengan nomor yang sama');

// review before signing + admin may issue
[$s, $set] = $h('PUT', '/settings/rules', 'owner', ['number_format' => '{NO}/PK/VD/{BULAN}/{TAHUN}', 'link_days' => 3, 'purge_days' => 90, 'download_days' => 30, 'review_data' => true, 'admin_can_issue' => true]);
$T->ok($s === 200 && $h('PUT', '/settings/rules', 'owner', ['number_format' => 'PK/{NO}', 'link_days' => 0] + $set['rules'])[0] === 422, 'Aturan tersimpan dan format nomor diperiksa');
$ck2 = $open($c2['link']['url'])[1];
$st = $k('PUT', '/data', $ck2, $minor)[1];
$T->ok($st['step'] === 'review' && $k('POST', '/document', $ck2)[2]['code'] === 'in_review', 'Dengan aturan periksa data, calon karyawan menunggu admin');
$T->ok($h('POST', "/contracts/$id2/approve-data", 'owner')[1]['status'] === 'waiting_signature' && $k('GET', '/state', $ck2)[1]['step'] === 'sign', 'Setelah disetujui, kontrak siap ditandatangani');
$c3 = $h('POST', '/contracts', 'admin', ['candidate_name' => 'Citra Uji'] + $job)[1];
$T->ok($h('POST', "/contracts/{$c3['id']}/issue", 'admin')[1]['link']['url'] !== null, 'Admin yang diizinkan Owner bisa menerbitkan');

// cancel, purge, revise
$T->ok($h('POST', "/contracts/$id2/cancel", 'owner', ['reason' => ''])[0] === 422 && $h('POST', "/contracts/$id2/cancel", 'owner', ['reason' => 'Batal masuk'])[1]['status'] === 'cancelled', 'Pembatalan wajib alasan');
$T->ok($k('GET', '/state', $ck2)[0] !== 200 && $h('POST', "/contracts/$id2/renew-link", 'owner')[0] === 409, 'Kontrak batal menutup link');
$photo = $q("SELECT file_name FROM ct_files WHERE contract_id = $id2 AND kind = 'identity' AND deleted_at IS NULL");
$pdo->exec("UPDATE ct_contracts SET updated_at = '2020-01-01' WHERE id = $id2");
$db = VanDamik\Kontrak\App::database();
$done = VanDamik\Kontrak\Domain\Maintenance::daily($db, new VanDamik\Kontrak\Domain\Files($db, "$storage/uploads/kontrak"), 90);
$T->ok($done['purged'] === 1 && !is_file("$storage/uploads/kontrak/$photo") && (int) $q("SELECT COUNT(*) FROM ct_candidates WHERE contract_id = $id2") === 0 && (int) $q("SELECT COUNT(*) FROM ct_documents WHERE contract_id = $id2") === 0, 'Data pribadi kontrak batal terhapus setelah masa simpan', json_encode($done));
$rev = $h('POST', "/contracts/$id/revise", 'admin')[1];
$T->ok($rev['status'] === 'draft' && $rev['revision_of']['id'] === $id && $rev['revision_no'] === 1 && $h('GET', "/contracts/$id", 'admin')[1]['status'] === 'completed', 'Revisi menjadi kontrak baru yang merujuk ke kontrak lama');
$T->ok($h('POST', "/contracts/$id/purge", 'admin')[0] === 403 && $h('POST', "/contracts/$id/purge", 'owner')[1]['candidate']['has_photo'] === false && $h('GET', "/contracts/$id/pdf", 'admin')[3]->rawContent() === $pdf1, 'Owner bisa menghapus foto identitas; PDF yang sudah ditandatangani tetap ada');

// templates
[$s, $t] = $h('GET', '/templates/1', 'admin');
$content = $t['content'];
$T->ok($h('PUT', '/templates/1', 'admin', ['name' => 'x', 'contract_type' => 'pkwt', 'content' => $content])[0] === 403, 'Admin tidak bisa mengubah template');
$bad = $content;
$bad['sections'][0]['body'] = 'Halo {{tidak_ada}}';
$T->ok(str_contains($h('PUT', '/templates/1', 'owner', ['name' => 'x', 'contract_type' => 'pkwt', 'content' => $bad])[2]['fields']['sections.0.body'], 'tidak_ada'), 'Isian tidak dikenal di template ditolak');
$content['sections'][] = ['heading' => 'Seragam', 'body' => "Ukuran seragam: {{ukuran_seragam}}.", 'optional' => false];
$content['fields'][] = ['label' => 'Ukuran seragam', 'required' => true];
[$s, $t2] = $h('PUT', '/templates/1', 'owner', ['name' => 'Kontrak waktu tertentu', 'contract_type' => 'pkwt', 'version' => 2, 'content' => $content]);
$T->ok($s === 200 && $t2['version'] === 3 && $t2['content']['fields'][1]['key'] === 'ukuran_seragam' && $h('GET', '/templates/1/versions/2', 'owner')[1]['content']['sections'] !== $t2['content']['sections'], 'Template yang disimpan menjadi versi berikutnya, versi sebelumnya tetap ada', json_encode($t2['content']['fields'] ?? null));
$T->ok($h('PUT', '/templates/1', 'owner', ['name' => 'x', 'contract_type' => 'pkwt', 'version' => 2, 'content' => $content])[0] === 409, 'Perubahan orang lain tidak tertimpa');
$T->ok(!str_contains(json_encode($h('GET', "/contracts/{$rev['id']}/preview", 'owner')[1]['document']), 'seragam:'), 'Draft lama tidak ikut berubah saat template berubah');
$own = $rev['content'];
$own['sections'][0]['body'] = 'Teks khusus untuk Budi.';
$rev = $h('PUT', "/contracts/{$rev['id']}", 'admin', ['content' => $own, 'values' => $rev['content']['values']] + $job)[1];
$T->ok($rev['content']['sections'][0]['body'] === 'Teks khusus untuk Budi.' && $h('GET', '/templates/1', 'admin')[1]['content']['sections'][0]['body'] !== 'Teks khusus untuk Budi.', 'Isi satu kontrak bisa diedit tanpa mengubah template');

// lists, search, dashboard, deactivated outlet
$T->ok($h('GET', '/contracts', 'owner', null, ['search' => 'citra'])[1]['total'] === 1 && $h('GET', '/contracts', 'owner', null, ['status' => 'completed'])[1]['total'] === 1 && $h('GET', '/contracts', 'owner', null, ['outlet_id' => $out2])[1]['total'] === 1 && $h('GET', '/contracts', 'owner', null, ['from' => '2020-01-01', 'to' => '2020-02-01'])[1]['total'] === 0, 'Pencarian dan filter bekerja');
$T->ok($h('GET', '/contracts', 'owner', null, ['search' => "' OR 1=1 --"])[1]['total'] === 0, 'Percobaan SQL injection hanya dianggap teks');
[$s, $d] = $h('GET', '/dashboard', 'owner');
$T->ok($d['total'] === 4 && array_sum($d['counts']) === 4 && $d['counts']['completed'] === 1 && $d['counts']['cancelled'] === 1, 'Ringkasan dashboard benar', json_encode($d['counts']));
[$s, $o] = $h('PATCH', "/outlets/$out2", 'owner', ['status' => 'inactive']);
$T->ok($s === 200 && $o['active'] === false && $h('POST', '/contracts', 'owner', ['outlet_id' => $out2] + $job)[0] === 422, 'Cabang nonaktif tidak bisa dipilih untuk kontrak baru');
$steps = array_column($h('GET', "/contracts/$id/history", 'admin')[1]['items'], 'action');
$T->ok(array_diff(['contract.created', 'contract.issued', 'link.opened', 'identity.uploaded', 'data.submitted', 'document.offered', 'contract.signed', 'contract.downloaded', 'link.disabled', 'link.renewed'], $steps) === [], 'Riwayat kontrak lengkap', json_encode($steps));

// rate limit
putenv('RATE_LIMIT_ENABLED=true');
$app2 = new VanDamik\Kontrak\App();
$last = 0;
for ($i = 0; $i < 25; $i++) {
    $last = $app2->handle(new VanDamik\Kontrak\Core\Request('POST', '/public/open', [], ['content-type' => 'application/json', 'origin' => 'https://kontrak.contoh.test'], '{"slug":"budi-santoso","key":"AAAABBBBCCCC"}', ['REMOTE_ADDR' => '127.0.0.9', 'HTTP_HOST' => 'kontrak.contoh.test']))->status;
}
$T->ok($last === 429, 'Mencoba-coba kode akses dibatasi');
$log = implode('', array_map('file_get_contents', glob("$storage/logs/*.log") ?: []));
$T->ok($log === '', 'Tidak ada kesalahan server selama seluruh tes', $log);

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
