<?php

// Local development only:  php -S 127.0.0.1:8090 -t public tests/dev-router.php
// Mirrors public/.htaccess: /v1/* → the Portal API, real files are served, everything else → the app shell.
// Set VDOS_ENV_FILE to a local .env (SESSION_COOKIE_SECURE=false for plain http).

$uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$public = dirname(__DIR__) . '/public';

if (preg_match('#^/v1(/|$)#', $uri) === 1) {
    $_SERVER['SCRIPT_NAME'] = '/api.php';
    require $public . '/api.php';

    return true;
}
if ($uri !== '/' && !str_contains($uri, '..') && is_file($public . $uri)) {
    return false;
}
require $public . '/index.php';

return true;
