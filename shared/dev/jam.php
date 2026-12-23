<?php
// Demo only: opening hours of an outlet in the local database.  php shared/dev/jam.php 1 17:30 01:00 [00:00]
// "x" = empty (no limit). Relative times also work: -180 = 180 minutes ago, +60 = in an hour.
declare(strict_types=1);
$pdo = new PDO('mysql:host=127.0.0.1;port=' . (getenv('DEV_DB_PORT') ?: '3317') . ';dbname=vdos_dev', 'root', getenv('DEV_DB_PASSWORD') ?: 'devroot', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$t = static fn (string $v): ?string => $v === 'x' ? null : (preg_match('/^[+-]\d+$/', $v) ? (new DateTimeImmutable('now', new DateTimeZone('Asia/Makassar')))->modify($v . ' minutes')->format('H:i') : $v);
$pdo->prepare('UPDATE outlets SET open_time = ?, close_time = ?, closing_start_time = ? WHERE id = ?')->execute([$t($argv[2] ?? 'x'), $t($argv[3] ?? 'x'), $t($argv[4] ?? 'x'), (int) ($argv[1] ?? 1)]);
echo json_encode($pdo->query('SELECT id, name, open_time, close_time, closing_start_time FROM outlets')->fetchAll(PDO::FETCH_ASSOC)), "\n";
