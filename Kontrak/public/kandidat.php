<?php

declare(strict_types=1);

ini_set('display_errors', '0');

/*
 * The page a candidate opens with their link: /kontrak/<perusahaan>/<nama>#<kode akses>.
 * Works without a Van Damik account. <base> makes every address relative to the domain root.
 */

$root = is_file(__DIR__ . '/../src/bootstrap.php') ? dirname(__DIR__) : (is_file(__DIR__ . '/app-root.php') ? (string) require __DIR__ . '/app-root.php' : '');
if ($root === '' || !is_file($root . '/src/bootstrap.php')) {
    http_response_code(500);
    exit('Folder aplikasi tidak ditemukan. Lihat docs/DEPLOY-CPANEL.md bagian "app-root.php".');
}
require $root . '/src/bootstrap.php';

$csp = implode('; ', [
    "default-src 'self'",
    "script-src 'self'",
    "connect-src 'self'",
    "img-src 'self' data: blob:",
    "style-src 'self' 'unsafe-inline'",
    "frame-src 'self'",
    "worker-src 'self' blob:",
    "font-src 'self' data:",
    "frame-ancestors 'none'",
    "base-uri 'self'",
    "form-action 'self'",
    "object-src 'none'",
]);

$v = static function (string $file): string {
    $path = __DIR__ . '/' . $file;

    return $file . '?v=' . (is_file($path) ? substr(md5((string) filemtime($path)), 0, 8) : '0');
};

header('Content-Type: text/html; charset=utf-8');
header('Content-Security-Policy: ' . $csp);
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), payment=(), usb=()');
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <base href="/">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#f93903">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="robots" content="noindex, nofollow">
  <title>Kontrak Kerja</title>
  <meta name="referrer" content="same-origin">
  <meta name="format-detection" content="telephone=no">
  <link rel="icon" href="assets/logo.png" type="image/png">
  <link rel="stylesheet" href="<?= $v('assets/app.css') ?>">
  <link rel="stylesheet" href="<?= $v('assets/kontrak.css') ?>">
</head>
<body>
  <div id="app">
    <div class="boot">
      <span class="spinner big"></span>
      <p>Membuka kontrak…</p>
    </div>
  </div>
  <noscript><p style="padding:16px">Halaman ini membutuhkan JavaScript. Aktifkan JavaScript di browser Anda.</p></noscript>
  <script type="module" src="<?= $v('assets/js/kandidat/main.js') ?>"></script>
</body>
</html>
