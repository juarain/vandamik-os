<?php

/**
 * Integration tests for Van Damik Panduan on a real MariaDB/MySQL database with the real Portal schema
 * and the real authentication path (Portal session token → /v1/access/check over HTTP, answered by
 * tests/fake-portal.php). Creates and drops its own database.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
 */

declare(strict_types=1);

const PORTAL_PORT = 8197;
$root = dirname(__DIR__, 2);
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$rootUser = getenv('DB_ROOT_USER') ?: 'root';
$rootPass = getenv('DB_ROOT_PASSWORD') ?: '';
$dbName = 'vdos_kb_' . bin2hex(random_bytes(3));
$storage = sys_get_temp_dir() . '/vdos-kb-test-' . bin2hex(random_bytes(3));
foreach (['cache', 'logs', 'ratelimit', 'uploads', 'tmp'] as $d) {
    mkdir("$storage/$d", 0777, true);
}
$pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $rootUser, $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$dbName`");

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

$portal = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . PORTAL_PORT, __DIR__ . '/fake-portal.php'], [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes);
register_shutdown_function(static function () use ($portal): void {
    proc_terminate($portal);
});
usleep(400_000);

foreach (['DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $dbName, 'DB_USERNAME' => $rootUser, 'DB_PASSWORD' => $rootPass,
    'PORTAL_API_URL' => 'http://127.0.0.1:' . PORTAL_PORT, 'PORTAL_ACCESS_CACHE_SECONDS' => 0, 'RATE_LIMIT_ENABLED' => 'false',
    'APP_TIMEZONE' => 'Asia/Makassar', 'STORAGE_PATH' => $storage, 'KB_ENV_FILE' => __DIR__ . '/none.env'] as $k => $v) {
    putenv("$k=$v");
}
require dirname(__DIR__) . '/src/bootstrap.php';
$app = new VanDamik\Panduan\App();

/** @return array{0: int, 1: mixed, 2: array<string, mixed>, 3: object} [status, data, error, response] */
$h = static function (string $method, string $path, ?string $who = 'staff', ?array $body = null, array $query = [], ?array $files = null) use ($app): array {
    $headers = ['content-type' => $files !== null ? 'multipart/form-data' : 'application/json', 'user-agent' => 'integration-test'];
    if ($who !== null) {
        $headers['authorization'] = 'Bearer vds_' . str_pad($who . '_', 43, 'z');
    }
    $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'panduan.vandamik.test'];
    $res = $app->handle(new VanDamik\Panduan\Core\Request($method, $path, array_map('strval', $query), $headers, $files !== null || $body === null ? '' : (string) json_encode($body), $server, ...($files !== null ? [$files, []] : [])));

    return [$res->status, is_array($res->body ?? null) ? $res->body['data'] ?? null : null, is_array($res->body ?? null) ? $res->body['error'] ?? [] : [], $res];
};
$q = static fn (string $sql) => $pdo->query($sql)->fetchColumn();
$library = json_decode((string) file_get_contents(dirname(__DIR__) . '/database/guides.json'), true);
$total = count($library['guides']);
$staffTotal = count(array_filter($library['guides'], static fn (array $g): bool => ($g['audience'] ?? 'all') === 'all'));

// ================================================================ install, built-in guides
[$s, $d] = $h('GET', '/health', null);
$T->ok($s === 200 && $d['status'] === 'ok' && $d['guides'] === $total, "Skema terpasang otomatis dengan $total panduan bawaan", json_encode($d));
importSql($pdo, (string) file_get_contents(dirname(__DIR__) . '/database/install.sql'));
$T->ok((int) $q('SELECT COUNT(*) FROM kb_migrations') === 1 && (int) $q('SELECT COUNT(*) FROM kb_articles') === $total, 'install.sql aman diimpor ulang');
$bad = [];
$used = [];
foreach ($library['guides'] as $g) {
    if (!isset(VanDamik\Panduan\Domain\Guides::TOPICS[$g['topic']]) || $g['steps'] === [] || mb_strlen($g['title']) > 60) {
        $bad[] = $g['key'];
    }
    foreach ($g['steps'] as $i => $st) {
        if (mb_strlen($st['text']) > 170) {
            $bad[] = $g['key'] . ' langkah ' . ($i + 1) . ' terlalu panjang';
        }
        if ($st['photo'] !== null) {
            $used[] = $file = substr($st['photo'], 2) . '.webp';
            if (!is_file(dirname(__DIR__) . '/public/assets/guides/' . $file)) {
                $bad[] = 'gambar hilang: ' . $file;
            }
        }
    }
}
$T->ok($bad === [], 'Semua panduan bawaan: topik benar, kalimat pendek, gambar ada', implode(', ', $bad));
$T->ok(array_diff(array_map('basename', glob(dirname(__DIR__) . '/public/assets/guides/*.webp')), $used) === [], 'Tidak ada gambar yang tidak terpakai');

// ================================================================ access
[$s] = $h('GET', '/guides', null);
$T->ok($s === 401, 'Tanpa sesi Portal → 401');
[$s] = $h('GET', '/guides', 'noabs');
$T->ok($s === 403, 'Akun tanpa akses modul Panduan → 403');
[$s, $d] = $h('GET', '/guides');
$T->ok($s === 200 && count($d['guides']) === $staffTotal && $d['guides'][0]['readers'] === null && $d['guides'][0]['title'] === $library['guides'][0]['title'], "Karyawan melihat $staffTotal panduan untuk karyawan saja", (string) count($d['guides'] ?? []));
[, $all] = $h('GET', '/guides', 'admin');
$T->ok(count($all['guides']) === $total, 'Admin melihat semua panduan');
$adminOnly = array_values(array_filter($all['guides'], static fn (array $g): bool => $g['audience'] === 'admin'))[0]['id'];
[$s] = $h('GET', "/guides/$adminOnly");
$T->ok($s === 404, 'Karyawan tidak bisa membuka panduan khusus Admin');
$new = ['title' => 'Cara cuci mesin kopi', 'topic' => 'lain', 'audience' => 'all', 'steps' => [['text' => 'Matikan mesin.', 'tip' => 'Tunggu dingin.'], ['text' => 'Lap dengan kain basah.']]];
$first = $d['guides'][0]['id'];
foreach ([['POST', '/guides', $new], ['PUT', "/guides/$first", $new], ['DELETE', "/guides/$first", null], ['PUT', "/guides/$first/status", ['status' => 'hidden']], ['POST', "/guides/$first/restore", null], ['GET', "/guides/$first/readers", null], ['GET', '/activity', null]] as [$m, $p, $b]) {
    [$s] = $h($m, $p, 'staff', $b);
    $T->ok($s === 403, 'Karyawan ditolak backend: ' . $m . ' ' . preg_replace('/\d+/', ':id', $p) . ' → 403', (string) $s);
}

// ================================================================ reading
[$s, $g] = $h('GET', "/guides/$first");
$T->ok($s === 200 && $g['read'] === false && str_starts_with($g['steps'][0]['src']['file'], 'assets/guides/') && is_int($g['steps'][0]['src']['focus']), 'Panduan terbuka dengan gambar dan titik tombolnya', json_encode($g['steps'][0] ?? null));
$h('POST', "/guides/$first/read");
[$s] = $h('POST', "/guides/$first/read");
[, $g] = $h('GET', "/guides/$first");
$T->ok($s === 200 && $g['read'] === true && (int) $q('SELECT COUNT(*) FROM kb_reads') === 1, '"Saya sudah paham" tercatat sekali saja');
$pdo->exec("INSERT INTO app_users (id, full_name, email, password_hash, role_id, status) SELECT 3, 'Staff Uji', 's@contoh.test', 'x', id, 'active' FROM roles WHERE role_key = 'staff' UNION ALL SELECT 4, 'Staff Kedua', 's2@contoh.test', 'x', id, 'active' FROM roles WHERE role_key = 'staff'");
$pdo->exec("INSERT IGNORE INTO modules (module_key, name, icon, sort_order) VALUES ('knowledge', 'Panduan', 'guide', 60)");
$pdo->exec("INSERT INTO user_module_permissions (user_id, module_id) SELECT u.id, m.id FROM app_users u JOIN modules m ON m.module_key = 'knowledge' WHERE u.id IN (3, 4)");
[$s, $r] = $h('GET', "/guides/$first/readers", 'admin');
$T->ok($s === 200 && array_column($r['read'], 'name') === ['Staff Uji'] && $r['not_yet'] === ['Staff Kedua'], 'Admin melihat siapa yang sudah dan belum paham', json_encode($r));

// ================================================================ writing
[$s, $n] = $h('POST', '/guides', 'admin', $new);
$T->ok($s === 201 && $n['title'] === $new['title'] && count($n['steps']) === 2 && $n['builtin'] === false, 'Admin menulis panduan sendiri', json_encode([$s, $n]));
[$s, , $e] = $h('POST', '/guides', 'admin', ['title' => '', 'topic' => 'lain', 'steps' => []]);
$T->ok($s === 422 && isset($e['fields']['title'], $e['fields']['steps']), 'Judul dan langkah wajib diisi', json_encode($e));
[$s, , $e] = $h('POST', '/guides', 'admin', ['steps' => [['text' => 'A', 'photo' => 'p:999']]] + $new);
$T->ok($s === 422 && isset($e['fields']['steps.0']), 'Gambar yang tidak ada ditolak', json_encode($e));
[$s, , $e] = $h('POST', '/guides', 'admin', ['steps' => [['text' => 'A', 'photo' => 'b:../../src/App']]] + $new);
$T->ok($s === 422, 'Nama gambar yang aneh ditolak');
$png = "$storage/tmp/a.png";
imagepng(imagecreatetruecolor(60, 90), $png);
$file = static fn (string $path, string $name): array => ['file' => ['name' => $name, 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]];
copy($png, "$storage/tmp/b.png");
[$s] = $h('POST', '/photos', 'staff', null, [], $file("$storage/tmp/b.png", 'b.png'));
$T->ok($s === 403, 'Karyawan tidak bisa mengunggah gambar');
[$s, $ph, $e] = $h('POST', '/photos', 'admin', null, [], $file($png, 'a.png'));
$T->ok($s === 201 && preg_match('/^p:\d+$/', $ph['ref']) === 1, 'Gambar langkah terunggah', json_encode($e));
file_put_contents("$storage/tmp/x.png", '<?php echo 1;');
[$s] = $h('POST', '/photos', 'admin', null, [], $file("$storage/tmp/x.png", 'x.png'));
$T->ok($s === 422, 'File yang bukan gambar ditolak', (string) $s);
[$s, $n] = $h('PUT', '/guides/' . $n['id'], 'admin', ['steps' => [['text' => 'Matikan mesin.', 'photo' => $ph['ref']]]] + $new);
$T->ok($s === 200 && $n['steps'][0]['src'] === ['api' => 'photos/' . $ph['id']], 'Langkah memakai gambar sendiri', json_encode($n['steps'] ?? null));
[$s, , , $res] = $h('GET', '/photos/' . $ph['id']);
$T->ok($s === 200, 'Karyawan melihat gambar itu');
$h('POST', '/guides/' . $n['id'] . '/read');
$h('PUT', '/guides/' . $n['id'], 'admin', ['read_again' => true] + $new);
[, $x] = $h('GET', '/guides/' . $n['id']);
$T->ok($x['read'] === false, '"Minta baca lagi" mengosongkan tanda paham');
[$s] = $h('PUT', '/guides/' . $n['id'] . '/status', 'admin', ['status' => 'hidden']);
[$s2] = $h('GET', '/guides/' . $n['id']);
$T->ok($s === 200 && $s2 === 404, 'Panduan yang disembunyikan tidak terlihat karyawan');

// ================================================================ built-in guides: change, update, restore
[$s, $g] = $h('PUT', "/guides/$first", 'admin', ['title' => 'Judul saya', 'topic' => 'masuk', 'audience' => 'all', 'steps' => array_map(static fn (array $x): array => ['text' => $x['text'], 'tip' => $x['tip'], 'photo' => $x['photo']], $g['steps'])]);
$T->ok($s === 200 && $g['edited'] === true, 'Panduan bawaan bisa diubah');
array_map('unlink', glob("$storage/cache/guides-*"));
$pdo->exec("UPDATE kb_articles SET title = 'lama' WHERE builtin_key IS NOT NULL AND is_edited = 0 LIMIT 1");
$h('GET', '/guides');
$T->ok($q("SELECT title FROM kb_articles WHERE id = $first") === 'Judul saya' && (int) $q("SELECT COUNT(*) FROM kb_articles WHERE title = 'lama'") === 0, 'Pembaruan aplikasi memperbarui panduan bawaan, tetapi tidak menimpa yang sudah diubah Admin');
[$s, $g] = $h('POST', "/guides/$first/restore", 'admin');
$T->ok($s === 200 && $g['title'] === $library['guides'][0]['title'] && $g['edited'] === false, 'Kembalikan ke bawaan');
[$s] = $h('DELETE', "/guides/$first", 'admin');
$T->ok($s === 409, 'Panduan bawaan tidak bisa dihapus');
[$s] = $h('DELETE', '/guides/' . $n['id'], 'owner');
$T->ok($s === 200 && (int) $q('SELECT COUNT(*) FROM kb_articles') === $total, 'Panduan sendiri bisa dihapus');
[$s, $d] = $h('GET', '/activity', 'owner');
$T->ok($s === 200 && $d['total'] >= 6 && $d['items'][0]['label'] !== '', 'Riwayat perubahan terbaca', json_encode($d));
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
