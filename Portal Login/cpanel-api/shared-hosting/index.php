<?php

declare(strict_types=1);

/**
 * Front controller for hosts that force the subdomain's folder to live inside
 * public_html (so "vandamik-api/public" cannot be used as the document root).
 *
 * The real API stays OUTSIDE public_html, where the web cannot reach its code,
 * .env or storage. Only this small file and an .htaccess are public.
 *
 * Expected layout:
 *   /home/<user>/vandamik-api/                       the real API (src/, storage/, .env …)
 *   /home/<user>/public_html/vandamik-api/public/    document root of the API subdomain
 *       index.php   ← this file
 *       .htaccess   ← rules from vandamik-api/public/.htaccess, added BELOW cPanel's own lines
 *
 * If your folders are different, change $apiRoot below.
 * Step-by-step: docs/PANDUAN-SETUP.md, "C7b".
 */
ini_set('display_errors', '0');

// dirname(__DIR__, 3): public → vandamik-api → public_html → /home/<user>
$apiRoot = dirname(__DIR__, 3) . '/vandamik-api';

if (!is_file($apiRoot . '/src/bootstrap.php')) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"api_folder_not_found","message":"Folder API tidak ditemukan. Periksa pengaturan $apiRoot di index.php."}}';
    exit;
}

require $apiRoot . '/src/bootstrap.php';

(new VanDamik\Api\App())->run();
