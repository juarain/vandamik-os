<?php

// Test double of the Van Damik OS Portal API: implements GET /v1/access/check only.
//   php -S 127.0.0.1:8199 tests/fake-portal.php
// Tokens look like real Portal session tokens ("vds_" + 43 characters) and start with the user's
// name ("vds_staff_zzz…"). The real Portal API looks the session up in its database instead.

declare(strict_types=1);

header('Content-Type: application/json');
$users = [
    'owner' => ['id' => 1, 'role' => 'owner', 'name' => 'Owner Uji', 'modules' => ['pos', 'purchase']],
    'admin' => ['id' => 2, 'role' => 'admin', 'name' => 'Admin Uji', 'modules' => ['pos', 'purchase']],
    'staff' => ['id' => 3, 'role' => 'staff', 'name' => 'Staff Uji', 'modules' => ['pos', 'purchase']],
    'staff2' => ['id' => 4, 'role' => 'staff', 'name' => 'Staff Kedua', 'modules' => ['pos', 'purchase']],
    'nopos' => ['id' => 5, 'role' => 'staff', 'name' => 'Tanpa Akses', 'modules' => ['purchase']],
    'limited' => ['id' => 6, 'role' => 'admin', 'name' => 'Admin Terbatas', 'modules' => ['pos', 'purchase'], 'capabilities' => ['stock.view', 'purchase.create', 'pos.sell', 'transactions.view_own']],
];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/v1/access/check') {
    http_response_code(404);
    echo '{"ok":false,"error":{"code":"not_found","message":"x"}}';
    return;
}
$counter = __DIR__ . '/../storage/cache/fake-portal-hits.txt';
@file_put_contents($counter, ((int) @file_get_contents($counter)) + 1);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer vds_([a-z0-9]+)_z*$/', $auth, $m) || strlen($auth) !== strlen('Bearer vds_') + 43) {
    http_response_code(401);
    echo '{"ok":false,"error":{"code":"session_invalid","message":"Sesi tidak valid."}}';
    return;
}
$who = $m[1];
if ($who === 'expired') {
    http_response_code(401);
    echo '{"ok":false,"error":{"code":"session_expired","message":"Sesi Anda sudah berakhir."}}';
    return;
}
if ($who === 'inactive') {
    http_response_code(403);
    echo '{"ok":false,"error":{"code":"account_inactive","message":"Akun Anda sedang dinonaktifkan."}}';
    return;
}
$u = $users[$who] ?? null;
if ($u === null) {
    http_response_code(403);
    echo '{"ok":false,"error":{"code":"not_registered","message":"Akun belum terdaftar."}}';
    return;
}
$module = $_GET['module'] ?? '';
$allowed = $u['role'] === 'owner' || in_array($module, $u['modules'], true);
$data = [
    'allowed' => $allowed,
    'reason' => $allowed ? null : 'module_forbidden',
    'module' => $module,
    'user' => ['id' => $u['id'], 'email' => $who . '@contoh.test', 'full_name' => $u['name']],
    'role' => ['key' => $u['role'], 'name' => ucfirst($u['role'])],
];
if (isset($u['capabilities'])) {
    $data['capabilities'] = $u['capabilities'];
}
echo json_encode(['ok' => true, 'data' => $data]);
