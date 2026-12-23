<?php
// Recreates the local demo database (all modules, 4 users). Used by up.sh; NEVER point it at a real server.
declare(strict_types=1);
$root = dirname(__DIR__, 2);
$db = 'vdos_dev';
$host = getenv('DEV_DB_HOST') ?: '127.0.0.1';
$port = getenv('DEV_DB_PORT') ?: '3317';
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) {
    exit("Hanya untuk database lokal.\n");
}
$pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", 'root', getenv('DEV_DB_PASSWORD') ?: 'devroot', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DROP DATABASE IF EXISTS `$db`");
$pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$db`");
$pdo->exec("SET time_zone = '+00:00'");
function split_sql(string $sql): array
{
    $out = [];
    $buf = '';
    foreach (preg_split('/(\r?\n)/', $sql) as $line) {
        if (preg_match('/^\s*--/', $line) && (substr_count(str_replace("\\'", '', $buf), "'") % 2) === 0) {
            continue;
        }
        $buf .= $line . "\n";
        $inQuote = (substr_count(str_replace("\\'", '', $buf), "'") % 2) === 1;
        if (!$inQuote && preg_match('/;\s*$/', $line)) {
            if (trim($buf) !== '') {
                $out[] = $buf;
            }
            $buf = '';
        }
    }

    return $out;
}
foreach (["$root/Portal Login/cpanel-api/database/install.sql", "$root/Inventory-Purchase/database/install.sql", "$root/POS/database/install.sql", "$root/Cashflow/database/install.sql", "$root/Karyawan/database/install.sql", "$root/Stock-Input/database/install.sql", "$root/Panduan/database/install.sql", "$root/Kontrak/database/install.sql"] as $f) {
    if (!is_file($f)) { continue; }
    foreach (split_sql((string) file_get_contents($f)) as $st) {
        $pdo->exec($st);
    }
}
$role = static fn (string $k): int => (int) $pdo->query("SELECT id FROM roles WHERE role_key = '$k'")->fetchColumn();
foreach ([[1, 'owner', 'Owner Uji', 'owner'], [2, 'admin', 'Admin Uji', 'admin'], [3, 'staff', 'Staff Uji', 'staff'], [4, 'staff2', 'Staff Kedua', 'staff']] as [$id, $w, $n, $r]) {
    $pdo->prepare("INSERT INTO app_users (id, email, full_name, role_id, status, password_hash, password_changed_at, activated_at) VALUES (?, ?, ?, ?, 'active', ?, NOW(), NOW())")->execute([$id, "$w@contoh.test", $n, $role($r), password_hash('DevOwner123!', PASSWORD_ARGON2ID)]);
}
$pdo->exec('INSERT IGNORE INTO user_outlets (user_id, outlet_id) VALUES (2, 1), (3, 1), (4, 1)');
if (getenv('CABANG') === '2') { // a second outlet, with the second employee working there
    $pdo->exec("INSERT INTO outlets (name, location_text, location_kind, phone, sort_order) VALUES ('Cabang Sudirman', 'Jl. Sudirman 12', 'address', '081200000002', 20)");
    $pdo->exec('INSERT INTO user_outlets (user_id, outlet_id) SELECT 2, MAX(id) FROM outlets');
    $pdo->exec('UPDATE user_outlets SET outlet_id = (SELECT MAX(id) FROM outlets) WHERE user_id = 4');
}
// Every app is active in the Portal, and both employees may open the apps they use.
$pdo->exec("INSERT IGNORE INTO modules (module_key, name, description, icon, sort_order) VALUES ('knowledge', 'Van Damik Panduan', 'Cara pakai semua aplikasi, langkah demi langkah.', 'guide', 60), ('contract', 'Van Damik Kontrak', 'Kontrak kerja dan tanda tangan digital.', 'report', 70)");
foreach ([['pos', 'Van Damik POS', 8092], ['purchase', 'Van Damik Purchase', 8091], ['cashflow', 'Van Damik Cashflow', 8093], ['absence', 'Van Damik Karyawan', 8094], ['stock_input', 'Van Damik Stock Input', 8095], ['knowledge', 'Van Damik Panduan', 8096], ['contract', 'Van Damik Kontrak', 8097]] as [$key, $name, $p]) {
    $pdo->prepare("UPDATE modules SET name = ?, url = ?, status = 'active' WHERE module_key = ?")->execute([$name, "http://127.0.0.1:$p", $key]);
}
$pdo->exec("INSERT IGNORE INTO user_module_permissions (user_id, module_id) SELECT u.id, m.id FROM app_users u JOIN modules m WHERE u.id IN (3, 4) AND m.module_key NOT IN ('cashflow', 'contract') AND NOT (u.id = 4 AND m.module_key IN ('pos', 'purchase'))");
$pdo->exec("INSERT IGNORE INTO user_module_permissions (user_id, module_id) SELECT 2, id FROM modules");
echo "dev DB $db ready\n";
