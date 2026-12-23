<?php

declare(strict_types=1);

ini_set('display_errors', '0');

/*
 * Van Damik OS Portal — cPanel edition (no Node.js, no outside login service).
 * The browser app talks to the PHP API at /v1 on this same domain (see api.php), which signs
 * users in and keeps the session in an HttpOnly cookie. This file only sends the app shell with
 * a strict Content-Security-Policy and the public (non-secret) settings.
 */

$apiRoot = is_file(__DIR__ . '/api-root.php') ? (string) require __DIR__ . '/api-root.php' : dirname(__DIR__, 2) . '/cpanel-api';
if (!is_file($apiRoot . '/src/bootstrap.php')) {
    http_response_code(500);
    exit('Folder API Portal tidak ditemukan. Periksa api-root.php (lihat docs/DEPLOY-CPANEL-PORTAL.md).');
}
require $apiRoot . '/src/bootstrap.php';

use VanDamik\Api\Auth\Passwords;
use VanDamik\Api\Mail\Mailer;
use VanDamik\Api\Support\Env;

$config = [
    'timezone' => Env::get('PORTAL_TIMEZONE', 'Asia/Makassar'),
    'mail_enabled' => Mailer::fromEnv()->enabled(),
    'password_min' => Passwords::MIN_LENGTH,
];

$csp = implode('; ', [
    "default-src 'self'",
    "script-src 'self'",
    "connect-src 'self'",
    "img-src 'self' data: blob: https://res.cloudinary.com",
    "style-src 'self' 'unsafe-inline'",
    "frame-src 'none'",
    "worker-src 'self' blob:",
    "font-src 'self' data:",
    "frame-ancestors 'none'",
    "base-uri 'self'",
    "form-action 'self'",
    "object-src 'none'",
]);
$v = static fn (string $file): string => $file . '?v=' . (is_file(__DIR__ . '/' . $file) ? substr(md5((string) filemtime(__DIR__ . '/' . $file)), 0, 8) : '0');

header('Content-Type: text/html; charset=utf-8');
header('Content-Security-Policy: ' . $csp);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#f93903">
  <meta name="robots" content="noindex, nofollow">
  <title>Van Damik OS</title>
  <link rel="icon" href="/icon.png">
  <link rel="apple-touch-icon" href="/apple-icon.png">
  <link rel="stylesheet" href="/<?= $v('assets/app.css') ?>">
  <link rel="stylesheet" href="/<?= $v('assets/portal.css') ?>">
  <script type="application/json" id="vdos-config"><?= json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
</head>
<body>
  <div id="app"><div class="boot"><img class="boot-logo" src="/assets/logo.png" alt="Van Damik" width="80" height="80"><p>Memuat…</p></div></div>
  <noscript><p style="padding:16px">Portal membutuhkan JavaScript. Aktifkan JavaScript di browser Anda.</p></noscript>
  <script type="module" src="/<?= $v('assets/js/main.js') ?>"></script>
</body>
</html>
