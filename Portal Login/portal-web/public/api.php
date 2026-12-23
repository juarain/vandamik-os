<?php

declare(strict_types=1);

// /v1/* on the portal domain → the existing Van Damik OS PHP API (unchanged code).
// The API code, .env and storage stay OUTSIDE public_html; only this file is public.

ini_set('display_errors', '0');

$apiRoot = is_file(__DIR__ . '/api-root.php') ? (string) require __DIR__ . '/api-root.php' : dirname(__DIR__, 2) . '/cpanel-api';
if (!is_file($apiRoot . '/src/bootstrap.php')) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"api_folder_not_found","message":"Folder API tidak ditemukan. Periksa api-root.php."}}';
    exit;
}

require $apiRoot . '/src/bootstrap.php';

(new VanDamik\Api\App())->run();
