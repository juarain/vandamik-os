<?php

declare(strict_types=1);

// API front controller: every request to /api/... lands here (see .htaccess).
// The real code lives OUTSIDE the public folder (../src), unreachable from the web.

ini_set('display_errors', '0');

$root = is_file(__DIR__ . '/../src/bootstrap.php') ? dirname(__DIR__) : (is_file(__DIR__ . '/app-root.php') ? (string) require __DIR__ . '/app-root.php' : '');
if ($root === '' || !is_file($root . '/src/bootstrap.php')) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"app_folder_not_found","message":"Folder aplikasi tidak ditemukan. Lihat docs/DEPLOY-CPANEL.md bagian app-root.php."}}';
    exit;
}

// Photos live in the web folder, which may be separate from the code folder on cPanel.
define('POS_PUBLIC_DIR', __DIR__);

require $root . '/src/bootstrap.php';

(new VanDamik\Pos\App())->run();
