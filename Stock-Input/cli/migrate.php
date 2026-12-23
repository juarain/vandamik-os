<?php

/**
 * Upgrades the database schema of an existing installation:  php cli/migrate.php
 * (The app also does this by itself on its first request after an update.)
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use VanDamik\StockInput\Core\Db;
use VanDamik\StockInput\Core\Env;
use VanDamik\StockInput\Core\Schema;

$db = new Db([
    'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost',
    'port' => Env::int('DB_PORT', 3306),
    'database' => Env::get('DB_DATABASE', '') ?? '',
    'username' => Env::get('DB_USERNAME', '') ?? '',
    'password' => Env::get('DB_PASSWORD', '') ?? '',
    'ssl' => Env::bool('DB_SSL'),
    'ssl_ca' => Env::get('DB_SSL_CA'),
]);
$applied = Schema::migrate($db);
if ($applied === null) {
    fwrite(STDERR, "Skema dasar belum terpasang. Impor database/install.sql lebih dulu.\n");
    exit(1);
}
echo $applied === [] ? 'Skema sudah terbaru (' . Schema::VERSION . ").\n" : 'Diterapkan: ' . implode(', ', $applied) . "\n";
