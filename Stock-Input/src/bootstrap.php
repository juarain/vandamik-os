<?php

declare(strict_types=1);

// Root folder of the app: the folder that contains src/, public/, storage/ and .env.
define('SI_ROOT', dirname(__DIR__));

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"php_version","message":"Aplikasi membutuhkan PHP 8.1 atau lebih baru. Ubah versi PHP di cPanel → MultiPHP Manager."}}';
    exit;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'VanDamik\\StockInput\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

VanDamik\StockInput\Core\Env::load(getenv('STOCK_ENV_FILE') ?: SI_ROOT . '/.env');
