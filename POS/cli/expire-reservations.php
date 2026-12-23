<?php

/**
 * Optional cron job: releases QRIS stock reservations whose time is up.
 * The app already ignores expired reservations in every stock check and cleans
 * them up on the next cashier request, so this cron only keeps the tables tidy.
 *
 * cPanel → Cron Jobs → every 5 minutes:
 *   /usr/local/bin/php /home/<user>/van-damik-pos/cli/expire-reservations.php >/dev/null 2>&1
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Env;

$db = new Db([
    'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost',
    'port' => Env::int('DB_PORT', 3306),
    'database' => Env::get('DB_DATABASE', '') ?? '',
    'username' => Env::get('DB_USERNAME', '') ?? '',
    'password' => Env::get('DB_PASSWORD', '') ?? '',
    'ssl' => Env::bool('DB_SSL'),
    'ssl_ca' => Env::get('DB_SSL_CA'),
]);
$released = $db->run("UPDATE pos_stock_reservations SET status = 'released', released_at = UTC_TIMESTAMP() WHERE status = 'active' AND expires_at <= UTC_TIMESTAMP()");
$expired = $db->run("UPDATE pos_transactions SET status = 'expired' WHERE status = 'pending_payment' AND reservation_expires_at <= UTC_TIMESTAMP()");
echo gmdate('c') . " released=$released expired=$expired\n";
