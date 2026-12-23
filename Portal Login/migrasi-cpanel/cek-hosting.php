<?php

/**
 * VAN DAMIK OS — Pemeriksa kemampuan hosting cPanel (sekali pakai).
 *
 * CARA PAKAI
 *  1. Ganti nilai KUNCI di bawah dengan kata acak Anda sendiri (minimal 16 karakter).
 *  2. Unggah file ini ke public_html (atau folder subdomain mana pun) lewat cPanel → File Manager.
 *  3. Buka https://domainanda.com/cek-hosting.php?kunci=KATA_ACAK_ANDA
 *  4. (Opsional) isi form database untuk menguji MySQL/MariaDB. Data tidak disimpan.
 *  5. Salin hasilnya, lalu HAPUS file ini dari hosting.
 *
 * Pengaman: file menolak berjalan jika KUNCI belum diganti, jika kunci di URL salah,
 * atau jika file sudah lebih dari 2 jam sejak diunggah/diubah.
 * Tidak ada data yang ditulis permanen dan tidak ada rahasia yang ditampilkan.
 */

declare(strict_types=1);

const KUNCI = 'GANTI-DENGAN-KATA-ACAK-ANDA';
const BERLAKU_DETIK = 7200;

ini_set('display_errors', '0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');

$given = (string) ($_GET['kunci'] ?? $_POST['kunci'] ?? '');
if (KUNCI === 'GANTI-DENGAN-KATA-ACAK-ANDA' || strlen(KUNCI) < 16) {
    http_response_code(403);
    exit('Ganti nilai KUNCI di dalam file ini (minimal 16 karakter) sebelum dipakai.');
}
if (!hash_equals(KUNCI, $given)) {
    http_response_code(404);
    exit('Not found');
}
if (time() - (int) filemtime(__FILE__) > BERLAKU_DETIK) {
    http_response_code(410);
    exit('File pemeriksa sudah kedaluwarsa (lebih dari 2 jam). Hapus file ini dari hosting.');
}

$rows = [];
$add = static function (string $group, string $item, string $value, string $status = 'info', string $note = '') use (&$rows): void {
    $rows[] = [$group, $item, $value, $status, $note];
};
$bytes = static function (string $v): int {
    $v = trim($v);
    $n = (int) $v;
    return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
};

// ---------------------------------------------------------------- PHP
$add('PHP', 'Versi PHP', PHP_VERSION, PHP_VERSION_ID >= 80100 ? 'ok' : 'fail', 'Minimal 8.1 (disarankan 8.2/8.3). Ubah di cPanel → MultiPHP Manager / Select PHP Version.');
$add('PHP', 'SAPI', PHP_SAPI, 'info');
$add('PHP', 'Server', (string) ($_SERVER['SERVER_SOFTWARE'] ?? '?'), 'info');
foreach ([
    'pdo_mysql' => [true, 'Wajib: koneksi database.'],
    'curl' => [true, 'Wajib: API Portal ↔ Clerk, modul ↔ API Portal.'],
    'openssl' => [true, 'Wajib: verifikasi token Clerk (RS256).'],
    'mbstring' => [true, 'Wajib.'],
    'json' => [true, 'Wajib.'],
    'bcmath' => [false, 'Opsional: aplikasi punya cadangan perhitungan desimal tanpa bcmath.'],
    'gd' => [false, 'Opsional: mengecilkan foto nota/produk. Tanpa GD foto disimpan apa adanya.'],
    'fileinfo' => [false, 'Opsional: deteksi jenis file unggahan (ada cadangan).'],
    'zip' => [false, 'Opsional: ekspor Excel .xlsx (tanpa zip → ekspor CSV).'],
    'intl' => [false, 'Tidak wajib.'],
] as $ext => [$required, $note]) {
    $loaded = $ext === 'zip' ? class_exists('ZipArchive') : extension_loaded($ext);
    $add('PHP', 'Ekstensi ' . $ext, $loaded ? 'ada' : 'TIDAK ADA', $loaded ? 'ok' : ($required ? 'fail' : 'warn'), $note);
}
foreach (['memory_limit' => 128, 'post_max_size' => 8, 'upload_max_filesize' => 6] as $ini => $minMb) {
    $v = (string) ini_get($ini);
    $ok = $v === '-1' || $bytes($v) >= $minMb * 1048576;
    $add('PHP', $ini, $v, $ok ? 'ok' : 'warn', "Disarankan ≥ {$minMb}M.");
}
$add('PHP', 'max_execution_time', (string) ini_get('max_execution_time'), 'info', 'Ekspor laporan besar butuh ≥ 30 detik.');
$disabled = (string) ini_get('disable_functions');
$add('PHP', 'Fungsi dinonaktifkan', $disabled !== '' ? substr($disabled, 0, 200) : '(tidak ada)', 'info');
$add('PHP', 'Zona waktu PHP', date_default_timezone_get(), 'info', 'Aplikasi menyimpan waktu dalam UTC; tidak bergantung pada ini.');

// ---------------------------------------------------------------- web server
$https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$add('Web', 'HTTPS aktif di halaman ini', $https ? 'ya' : 'tidak', $https ? 'ok' : 'fail', 'Clerk mewajibkan HTTPS. cPanel → SSL/TLS Status → Run AutoSSL.');
if (function_exists('apache_get_modules')) {
    $add('Web', 'mod_rewrite', in_array('mod_rewrite', apache_get_modules(), true) ? 'ada' : 'tidak terdeteksi', in_array('mod_rewrite', apache_get_modules(), true) ? 'ok' : 'warn');
} else {
    $add('Web', 'mod_rewrite', 'tidak bisa dicek dari PHP (umum di LiteSpeed/FPM)', 'info', 'Uji: buka https://api.domainanda.com/v1/health setelah API terpasang.');
}
$auth = isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
$add('Web', 'Header Authorization diteruskan', isset($_GET['uji_auth']) ? ($auth ? 'ya' : 'TIDAK') : 'klik tautan uji di bawah', isset($_GET['uji_auth']) ? ($auth ? 'ok' : 'warn') : 'info', 'Aturan .htaccess aplikasi sudah meneruskan header ini.');

// ---------------------------------------------------------------- storage
$tmp = __DIR__ . '/.cek-tulis-' . bin2hex(random_bytes(4));
$writable = @file_put_contents($tmp, 'x') === 1;
@unlink($tmp);
$add('Folder', 'PHP dapat menulis file', $writable ? 'ya' : 'TIDAK', $writable ? 'ok' : 'fail', 'Folder storage/ aplikasi harus dapat ditulis PHP.');
$free = @disk_free_space(__DIR__);
$add('Folder', 'Sisa ruang disk', $free ? round($free / 1073741824, 2) . ' GB' : '?', 'info');
$home = (string) ($_SERVER['HOME'] ?? getenv('HOME') ?: dirname($_SERVER['DOCUMENT_ROOT'] ?? __DIR__));
$add('Folder', 'Document root ini', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '?'), 'info');
$add('Folder', 'Folder home (perkiraan)', $home, 'info', 'Kode aplikasi diletakkan di sini, di LUAR public_html.');

// ---------------------------------------------------------------- outbound HTTPS
if (function_exists('curl_init')) {
    foreach (['https://api.clerk.com/v1/jwks' => 'API Clerk', 'https://res.cloudinary.com/hy5s7hdp/image/upload/v1793431565/Van_Damik_Point_of_Sales_Logo_gk7vaz.webp' => 'Cloudinary (logo)'] as $url => $label) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_NOBODY => true]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $reach = $code > 0;
        $add('Jaringan', 'Koneksi keluar ke ' . $label, $reach ? "HTTP $code" : 'GAGAL: ' . $err, $reach ? 'ok' : 'fail', str_contains($err, 'SSL') ? 'Isi CA_BUNDLE_PATH di .env (tanya support hosting lokasi CA bundle).' : '');
    }
}

// ---------------------------------------------------------------- Node.js (untuk frontend Portal Next.js)
$nodeHints = [];
foreach (['/opt/alt', '/opt/cpanel'] as $base) {
    foreach (@glob($base . '/alt-nodejs*/root/usr/bin/node') ?: [] as $p) {
        $nodeHints[] = $p;
    }
    foreach (@glob($base . '/ea-nodejs*/bin/node') ?: [] as $p) {
        $nodeHints[] = $p;
    }
}
$add('Node.js', 'Biner Node.js terdeteksi di server', $nodeHints ? implode(', ', array_slice($nodeHints, 0, 6)) : 'tidak terlihat dari PHP', $nodeHints ? 'ok' : 'warn',
    'Pastikan juga ada menu cPanel "Setup Node.js App". Portal (Next.js 16) butuh Node ≥ 20.9. Jika tidak ada, lihat opsi B di docs/MIGRASI-CPANEL.md.');

// ---------------------------------------------------------------- database (optional form)
$db = null;
if (($_POST['db_name'] ?? '') !== '') {
    try {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $_POST['db_host'] ?: 'localhost', (int) ($_POST['db_port'] ?: 3306), $_POST['db_name']),
            (string) $_POST['db_user'],
            (string) $_POST['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
        );
        $ver = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $add('Database', 'Versi', $ver, 'ok');
        $add('Database', 'sql_mode', (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn(), 'info', 'Aplikasi diuji dengan mode ketat (termasuk ONLY_FULL_GROUP_BY).');
        $engines = $pdo->query("SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'")->fetchColumn();
        $add('Database', 'InnoDB (transaksi, foreign key, row lock)', (string) $engines, in_array($engines, ['YES', 'DEFAULT'], true) ? 'ok' : 'fail');
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $add('Database', 'Tabel di database ini', count($tables) . ' (' . implode(', ', array_slice($tables, 0, 12)) . (count($tables) > 12 ? ', …' : '') . ')', 'info');
        if (in_array('app_users', $tables, true)) {
            $add('Database', 'Pengguna Portal (app_users)', (string) $pdo->query('SELECT COUNT(*) FROM app_users')->fetchColumn() . ' baris', 'info', 'Dicatat untuk verifikasi sebelum/sesudah migrasi.');
        }
        $t = 'zz_vdos_cek_' . bin2hex(random_bytes(3));
        $pdo->exec("CREATE TEMPORARY TABLE $t (id INT PRIMARY KEY, q DECIMAL(18,4) NOT NULL, CONSTRAINT chk_$t CHECK (q >= 0)) ENGINE=InnoDB");
        try {
            $pdo->exec("INSERT INTO $t VALUES (1, -1)");
            $add('Database', 'CHECK constraint ditegakkan', 'tidak (diabaikan)', 'warn', 'MySQL 5.7: aman, aplikasi tetap memeriksa stok sendiri.');
        } catch (PDOException) {
            $add('Database', 'CHECK constraint ditegakkan', 'ya', 'ok');
        }
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO $t VALUES (2, 1.2500)");
        $pdo->query("SELECT * FROM $t WHERE id = 2 FOR UPDATE")->fetchAll();
        $pdo->rollBack();
        $add('Database', 'Transaksi + SELECT … FOR UPDATE', 'berfungsi', 'ok');
        $add('Database', 'Zona waktu numerik (CONVERT_TZ)', (string) $pdo->query("SELECT CONVERT_TZ('2026-01-01 00:00:00', '+00:00', '+08:00')")->fetchColumn(), 'ok');
    } catch (Throwable $e) {
        $add('Database', 'Koneksi', 'GAGAL: ' . substr($e->getMessage(), 0, 160), 'fail');
    }
}

$icons = ['ok' => '✅', 'warn' => '⚠️', 'fail' => '❌', 'info' => 'ℹ️'];
$k = htmlspecialchars($given, ENT_QUOTES);
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cek Hosting · Van Damik OS</title>
<style>body{font:14px/1.5 system-ui,sans-serif;margin:0;padding:16px;background:#faf9f7;color:#1f2328}main{max-width:980px;margin:auto}table{width:100%;border-collapse:collapse;background:#fff}td,th{border:1px solid #e8e5e0;padding:6px 8px;vertical-align:top;text-align:left}th{background:#f4f2ef}.n{color:#565c66;font-size:12.5px}form{background:#fff;border:1px solid #e8e5e0;padding:12px;margin:16px 0;display:grid;gap:8px;grid-template-columns:repeat(auto-fit,minmax(160px,1fr))}input,button{font:inherit;padding:8px;border:1px solid #d6d2cb;border-radius:8px}button{background:#e03302;color:#fff;border:0;cursor:pointer}.w{background:#fff8eb;border:1px solid #f4dfb6;padding:10px;border-radius:8px}</style></head>
<body><main>
<h1>Cek kemampuan hosting — Van Damik OS</h1>
<p class="w"><b>Hapus file ini dari hosting setelah selesai.</b> File berhenti bekerja otomatis 2 jam setelah diunggah.</p>
<p><a href="?kunci=<?= $k ?>&uji_auth=1" id="auth">Uji header Authorization</a> (buka lewat tombol di bawah agar header terkirim).</p>
<button type="button" onclick="fetch(location.pathname+'?kunci=<?= $k ?>&uji_auth=1',{headers:{Authorization:'Bearer a.b.c'}}).then(r=>r.text()).then(t=>{document.open();document.write(t);document.close();})">Jalankan uji Authorization</button>
<form method="post"><input type="hidden" name="kunci" value="<?= $k ?>">
<input name="db_host" placeholder="Host (localhost)"><input name="db_port" placeholder="Port (3306)"><input name="db_name" placeholder="Nama database" required>
<input name="db_user" placeholder="User database" required><input name="db_pass" type="password" placeholder="Password database" autocomplete="off"><button>Uji database</button></form>
<table><thead><tr><th>Bagian</th><th>Pemeriksaan</th><th>Hasil</th><th>Status</th><th>Catatan</th></tr></thead><tbody>
<?php foreach ($rows as [$g, $i, $v, $s, $n]) { ?>
<tr><td><?= htmlspecialchars($g) ?></td><td><?= htmlspecialchars($i) ?></td><td><?= htmlspecialchars($v) ?></td><td><?= $icons[$s] ?></td><td class="n"><?= htmlspecialchars($n) ?></td></tr>
<?php } ?></tbody></table>
<p class="n">Dibuat <?= gmdate('Y-m-d H:i') ?> UTC. Salin tabel ini (atau tangkap layar) dan kirimkan ke developer. Jangan kirim password database.</p>
</main></body></html>
