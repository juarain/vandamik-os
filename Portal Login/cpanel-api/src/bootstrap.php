<?php

declare(strict_types=1);

// Root folder of the API: the folder that contains src/, public/, storage/ and .env.
define('VDOS_ROOT', dirname(__DIR__));

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"php_version","message":"Server API membutuhkan PHP 8.1 atau lebih baru. Ubah versi PHP di cPanel → MultiPHP Manager."}}';
    exit;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'VanDamik\\Api\\';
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

VanDamik\Api\Support\Env::load(getenv('VDOS_ENV_FILE') ?: VDOS_ROOT . '/.env');
