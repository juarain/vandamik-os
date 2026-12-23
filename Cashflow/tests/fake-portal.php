<?php

// Test double of the Van Damik OS Portal API: implements GET /v1/access/check only.
//   php -S 127.0.0.1:8198 tests/fake-portal.php
// Tokens look like real Portal session tokens ("vds_" + 43 characters) and start with the user's name.

declare(strict_types=1);

header('Content-Type: application/json');
$users = [
    'owner' => ['id' => 1, 'role' => 'owner', 'name' => 'Owner Uji', 'modules' => ['pos', 'purchase', 'cashflow']],
    'admin' => ['id' => 2, 'role' => 'admin', 'name' => 'Admin Uji', 'modules' => ['pos', 'purchase', 'cashflow']],
    'staff' => ['id' => 3, 'role' => 'staff', 'name' => 'Staff Uji', 'modules' => ['pos', 'purchase', 'cashflow']],
    'staff2' => ['id' => 4, 'role' => 'staff', 'name' => 'Staff Kedua', 'modules' => ['pos', 'purchase']],
    'nocf' => ['id' => 5, 'role' => 'admin', 'name' => 'Admin Tanpa Cashflow', 'modules' => ['pos', 'purchase']],
    'viewer' => ['id' => 6, 'role' => 'admin', 'name' => 'Admin Lihat Saja', 'modules' => ['cashflow'], 'capabilities' => ['cashflow.view']],
];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/v1/access/check') {
    http_response_code(404);
    echo '{"ok":false,"error":{"code":"not_found","message":"x"}}';
    return;
}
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
if (isset($u['capabilities']) && $module === 'cashflow') {
    $data['capabilities'] = $u['capabilities'];
}
echo json_encode(['ok' => true, 'data' => $data]);
