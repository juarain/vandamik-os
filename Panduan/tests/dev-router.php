<?php

// Router for PHP's built-in server (local development and tests only):
//   php -S 127.0.0.1:8091 -t public tests/dev-router.php
// Mirrors public/.htaccess: /api/* → api.php, real files are served, the rest → index.php.

$uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$public = dirname(__DIR__) . '/public';

if (preg_match('#^/api(/|$)#', $uri) === 1) {
    require $public . '/api.php';

    return true;
}
if ($uri !== '/' && !str_contains($uri, '..') && is_file($public . $uri)) {
    return false;
}
require $public . '/index.php';

return true;
