<?php

declare(strict_types=1);

/**
 * Imports an .sql file statement by statement (what phpMyAdmin's Import does),
 * stopping at the first error. Usage:
 *   php tests/import-sql.php "mysql:host=127.0.0.1;port=3306;dbname=x" user password database/install.sql
 */

[$script, $dsn, $user, $password, $file] = array_pad($argv, 5, '');
if ($file === '' || !is_file($file)) {
    fwrite(STDERR, "Usage: php tests/import-sql.php <dsn> <user> <password> <file.sql>\n");
    exit(2);
}

$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$sql = (string) file_get_contents($file);
$sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);

$count = 0;
foreach (preg_split('/;\s*$/m', $sql) ?: [] as $statement) {
    if (trim($statement) === '') {
        continue;
    }
    $pdo->exec($statement);
    $count++;
}
echo "Imported $count statements from " . basename($file) . "\n";
