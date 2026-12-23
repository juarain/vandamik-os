<?php

declare(strict_types=1);

ini_set('display_errors', '0');

/*
 * App shell for VAN DAMIK STOCK INPUT (single-page app).
 * Served by PHP only to send a strict Content-Security-Policy. Sign-in happens in the Portal;
 * the session cookie is shared by the whole Van Damik domain. Everything else is static.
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
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), payment=(), usb=()');
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#f93903">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="robots" content="noindex, nofollow">
  <title>Van Damik Stock Input</title>
  <link rel="icon" href="assets/logo.png" type="image/png">
  <link rel="stylesheet" href="<?= $v('assets/app.css') ?>">
  <link rel="stylesheet" href="<?= $v('assets/stock.css') ?>">
</head>
<body>
  <div id="app">
    <div class="boot">
      <img class="boot-logo" src="assets/logo.png" alt="Van Damik Stock Input" width="80" height="80">
      <p>Memuat aplikasi…</p>
    </div>
  </div>
  <noscript><p style="padding:16px">Aplikasi ini membutuhkan JavaScript. Aktifkan JavaScript di browser Anda.</p></noscript>
  <script type="module" src="<?= $v('assets/js/main.js') ?>"></script>
</body>
</html>
