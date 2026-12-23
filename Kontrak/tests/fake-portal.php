<?php

// Test double of the Van Damik OS Portal API: implements GET /v1/access/check only.
//   php -S 127.0.0.1:8199 tests/fake-portal.php
// Tokens look like real Portal session tokens ("vds_" + 43 characters) and start with the user's name.

declare(strict_types=1);

header('Content-Type: application/json');
$all = ['pos', 'purchase', 'cashflow', 'absence', 'knowledge', 'contract'];
$users = [
    'owner' => ['id' => 1, 'role' => 'owner', 'name' => 'Owner Uji', 'modules' => $all],
    'admin' => ['id' => 2, 'role' => 'admin', 'name' => 'Admin Uji', 'modules' => $all],
    'staff' => ['id' => 3, 'role' => 'staff', 'name' => 'Staff Uji', 'modules' => ['pos', 'absence', 'knowledge', 'contract']],
    'staff2' => ['id' => 4, 'role' => 'staff', 'name' => 'Staff Kedua', 'modules' => ['pos', 'absence', 'knowledge', 'contract']],
    'noabs' => ['id' => 5, 'role' => 'staff', 'name' => 'Staff Tanpa Akses', 'modules' => ['pos']],
    'newbie' => ['id' => 6, 'role' => 'staff', 'name' => 'Staff Baru', 'modules' => ['pos', 'absence', 'knowledge', 'contract']],
];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/v1/admin/outlets')) { // the Portal's own rules are tested in the Portal
    if (preg_match('/^Bearer vds_owner_z*$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 1) {
        http_response_code(403);
        echo '{"ok":false,"error":{"code":"owner_only","message":"Menambah cabang hanya dapat dilakukan oleh Owner."}}';
        return;
    }
    $db = new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE') . ';charset=utf8mb4', getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $in = json_decode((string) file_get_contents('php://input'), true);
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $db->prepare('INSERT INTO outlets (name, sort_order) VALUES (?, 99)')->execute([$in['name']]);
            $id = (int) $db->lastInsertId();
        } else {
            $id = (int) basename($path);
            foreach (['name', 'status'] as $k) {
                if (isset($in[$k])) {
                    $db->prepare("UPDATE outlets SET $k = ? WHERE id = ?")->execute([$in[$k], $id]);
                }
            }
        }
    } catch (PDOException) {
        http_response_code(422);
        echo '{"ok":false,"error":{"code":"validation_failed","message":"Periksa isian.","fields":{"name":"Nama cabang ini sudah dipakai."}}}';
        return;
    }
    echo json_encode(['ok' => true, 'data' => $db->query('SELECT id, name, status FROM outlets WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC)]);
    return;
}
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
$u = $users[$who] ?? null;
if ($u === null) {
    http_response_code(403);
    echo '{"ok":false,"error":{"code":"not_registered","message":"Akun belum terdaftar."}}';
    return;
}
$module = $_GET['module'] ?? '';
$allowed = $u['role'] === 'owner' || in_array($module, $u['modules'], true);
echo json_encode(['ok' => true, 'data' => [
    'allowed' => $allowed,
    'reason' => $allowed ? null : 'module_forbidden',
    'module' => $module,
    'user' => ['id' => $u['id'], 'email' => $who . '@contoh.test', 'full_name' => $u['name']],
    'role' => ['key' => $u['role'], 'name' => ucfirst($u['role'])],
]]);
