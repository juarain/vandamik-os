<?php

/**
 * Runs the end-to-end API tests against a throw-away database (works on Windows, macOS, Linux).
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/run-integration.php
 *
 * Starts the API (php -S) and a fake SMTP server, imports database/install.sql twice
 * (re-running must be harmless), runs tests/integration.php, then removes everything.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$user = getenv('DB_ROOT_USER') ?: 'root';
$pass = getenv('DB_ROOT_PASSWORD') ?: '';
$apiPort = (int) (getenv('API_PORT') ?: 8081);
$smtpPort = (int) (getenv('SMTP_TEST_PORT') ?: 2526);
$db = 'vdos_test_' . bin2hex(random_bytes(3));
$work = sys_get_temp_dir() . '/vdos-it-' . bin2hex(random_bytes(4));
mkdir($work . '/mail', 0777, true);

$pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$dsn = "mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4";
foreach ([1, 2] as $_) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/import-sql.php') . ' ' . escapeshellarg($dsn) . ' ' . escapeshellarg($user) . ' ' . escapeshellarg($pass) . ' ' . escapeshellarg($root . '/database/install.sql'));
}

$env = $work . '/test.env';
file_put_contents($env, implode("\n", [
    'APP_ENV=development',
    "DB_HOST=$host", "DB_PORT=$port", "DB_DATABASE=$db", "DB_USERNAME=$user", "DB_PASSWORD=$pass",
    'ALLOWED_ORIGINS=http://localhost:3000,http://localhost:3001',
    'PORTAL_URL=http://localhost:3000',
    'STORAGE_PATH=' . str_replace('\\', '/', $work) . '/storage',
    'SESSION_COOKIE_SECURE=false',
    "SMTP_HOST=127.0.0.1", "SMTP_PORT=$smtpPort", 'SMTP_SECURITY=none', 'SMTP_USERNAME=', 'SMTP_PASSWORD=',
    'MAIL_FROM=noreply@vandamik.test',
    'RATE_LIMIT_IP_PER_MINUTE=5000', 'RATE_LIMIT_USER_PER_MINUTE=5000', 'RATE_LIMIT_WRITE_PER_MINUTE=5000',
    'RATE_LIMIT_AUTH_FAIL_PER_MINUTE=500', 'RATE_LIMIT_LOGIN_PER_10_MINUTES=70',
]) . "\n");

$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$start = static function (array $cmd, array $extraEnv) use ($null) {
    return proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, $extraEnv + getenv());
};
$smtp = $start([PHP_BINARY, __DIR__ . '/fake-smtp.php', (string) $smtpPort, $work . '/mail'], []);
$api = $start([PHP_BINARY, '-S', '127.0.0.1:' . $apiPort, '-t', $root . '/public', $root . '/public/index.php'], ['VDOS_ENV_FILE' => $env]);
for ($i = 0; $i < 50; $i++) {
    if (@file_get_contents("http://127.0.0.1:$apiPort/v1/health") !== false) {
        break;
    }
    usleep(200000);
}

$test = proc_open([PHP_BINARY, __DIR__ . '/integration.php'], [1 => STDOUT, 2 => STDERR], $pipes, null, [
    'INTEGRATION_API_URL' => "http://127.0.0.1:$apiPort",
    'INTEGRATION_DB_DSN' => $dsn, 'INTEGRATION_DB_USER' => $user, 'INTEGRATION_DB_PASS' => $pass,
    'INTEGRATION_MAIL_DIR' => $work . '/mail', 'INTEGRATION_ENV_FILE' => $env,
] + getenv());
$code = proc_close($test);

foreach ([$api, $smtp] as $p) {
    $status = proc_get_status($p);
    if (PHP_OS_FAMILY === 'Windows') {
        exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL');
    } else {
        proc_terminate($p);
    }
}
$pdo->exec("DROP DATABASE IF EXISTS `$db`");
exit($code);
