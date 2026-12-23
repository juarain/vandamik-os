<?php

declare(strict_types=1);

namespace VanDamik\Cashflow\Core;

/**
 * Installs and upgrades the Cashflow tables (cashflow_*) automatically.
 *
 * Fresh database: the first request runs database/install.sql (CREATE TABLE IF NOT EXISTS +
 * INSERT IGNORE only, so it never overwrites anything). Later versions add their steps to
 * MIGRATIONS. The run is serialised with a named lock and remembered with a flag file.
 * Needs CREATE/ALTER/INDEX/REFERENCES once; afterwards SELECT/INSERT/UPDATE/DELETE is enough.
 */
final class Schema
{
    public const VERSION = 'cf_2026_12_21_001';

    /** Outlet, business date and "no money moved" on every row. Old rows keep the calendar date they were reported on. */
    private const OUTLET_COLUMNS = [
        ['column', 'cashflow_accounts', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
        ['column', 'cashflow_entries', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
        ['column', 'cashflow_entries', 'business_date', 'DATE NULL AFTER outlet_id'],
        ['seed', 'cashflow_entries', "UPDATE cashflow_entries SET business_date = DATE(CONVERT_TZ(entry_at, '+00:00', '{offset}')) WHERE business_date IS NULL"],
        ['required', 'cashflow_entries', 'business_date', 'DATE NOT NULL'],
        ['column', 'cashflow_entries', 'is_noncash', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER amount'],
    ];

    /** @var array<string, array{description: string, steps: list<array<int, string>>}> */
    private const MIGRATIONS = [
        'cf_2026_12_20_001' => [
            'description' => 'Satu saldo kas: semua akun digabung',
            // The balance is calculated with the outlet columns, so they come first.
            'steps' => [...self::OUTLET_COLUMNS, ['call', 'mergeAccounts']],
        ],
        'cf_2026_12_21_001' => [
            'description' => 'Saldo per cabang, tanggal operasional, dan Food Waste dari laporan bahan rusak',
            'steps' => [
                ...self::OUTLET_COLUMNS,
                ['modify', 'cashflow_entries', 'source', "ENUM('manual','pos','purchase','stock') NOT NULL", "enum('manual','pos','purchase','stock')"],
                ['index', 'cashflow_accounts', 'idx_cashflow_accounts_outlet', '(outlet_id, is_active)'],
                ['index', 'cashflow_entries', 'idx_cashflow_entries_outlet', '(outlet_id, business_date, flow)'],
                ['column', 'cashflow_audit_logs', 'outlet_id', 'INT UNSIGNED NULL AFTER id'],
                ['seed', 'cashflow_audit_logs', 'UPDATE cashflow_audit_logs SET outlet_id = 1 WHERE outlet_id IS NULL'],
                ['index', 'cashflow_audit_logs', 'idx_cashflow_audit_outlet', '(outlet_id, id)'],
                ['seed', 'cashflow_categories', "INSERT IGNORE INTO cashflow_categories (kind, name, system_key, sort_order) VALUES ('expense', 'Food Waste', 'food_waste', 15)"],
                ['call', 'startDateOnAccount'],
            ],
        ],
    ];

    public static function ensure(Db $db, string $storage, string $databaseName): void
    {
        if (!$db->isConfigured()) {
            return;
        }
        $flag = rtrim($storage, '/\\') . '/cache/schema-' . self::VERSION . '-' . substr(md5($databaseName), 0, 8) . '.ok';
        if (is_file($flag)) {
            return;
        }
        try {
            $applied = self::migrate($db);
            if ($applied !== null) {
                @file_put_contents($flag, gmdate('c') . ' ' . implode(',', $applied) . "\n");
            }
        } catch (\PDOException $e) {
            error_log('VanDamik Cashflow migration failed: ' . $e->getMessage());
        }
    }

    /** @return list<string>|null versions applied now; null when the schema could not be installed */
    public static function migrate(Db $db): ?array
    {
        $done = self::done($db);
        if ($done !== null && in_array(self::VERSION, $done, true)) {
            return [];
        }
        $got = (int) $db->scalar("SELECT GET_LOCK('vdos_cashflow_migrate', 15)");
        try {
            $applied = [];
            $done = self::done($db);
            if ($done === null) {
                self::install($db);
                $done = self::done($db);
                if ($done === null) {
                    return null;
                }
                $applied[] = 'install';
            }
            foreach (self::MIGRATIONS as $version => $m) {
                if (in_array($version, $done, true)) {
                    continue;
                }
                foreach ($m['steps'] as $step) {
                    self::step($db, $step);
                }
                $db->run('INSERT IGNORE INTO cashflow_migrations (version, description) VALUES (?, ?)', [$version, $m['description']]);
                $applied[] = $version;
            }

            return $applied;
        } finally {
            if ($got === 1) {
                $db->scalar("SELECT RELEASE_LOCK('vdos_cashflow_migrate')");
            }
        }
    }

    /** @return list<string>|null */
    private static function done(Db $db): ?array
    {
        try {
            return array_map('strval', array_column($db->all('SELECT version FROM cashflow_migrations'), 'version'));
        } catch (\PDOException) {
            return null;
        }
    }

    /** Runs database/install.sql statement by statement (the file has no procedures). */
    public static function install(Db $db): void
    {
        $sql = (string) file_get_contents(CF_ROOT . '/database/install.sql');
        foreach (self::statements($sql) as $statement) {
            $db->pdo()->exec($statement);
        }
    }

    /** @return list<string> */
    public static function statements(string $sql): array
    {
        $statements = [];
        $buf = '';
        $inQuote = false;
        foreach (preg_split('/\r?\n/', $sql) ?: [] as $line) {
            if (!$inQuote && preg_match('/^\s*--/', $line) === 1) {
                continue;
            }
            $buf .= $line . "\n";
            $inQuote = (substr_count(str_replace("\\'", '', $buf), "'") % 2) === 1;
            if (!$inQuote && preg_match('/;\s*$/', $line) === 1) {
                if (trim($buf) !== '') {
                    $statements[] = $buf;
                }
                $buf = '';
            }
        }
        if (trim($buf) !== '') {
            $statements[] = $buf;
        }

        return $statements;
    }

    /**
     * All accounts become one balance. The total the Owner saw before (sum of the active accounts) is kept
     * to the rupiah: the opening balance takes up whatever the moved rows do not explain.
     * Ledger rows are not changed except for the account they point to; nothing is deleted.
     */
    private static function mergeAccounts(Db $db): void
    {
        $db->transaction(static function () use ($db): void {
            $accounts = $db->all('SELECT * FROM cashflow_accounts ORDER BY id FOR UPDATE');
            if ($accounts === []) {
                return;
            }
            $cash = json_decode((string) $db->scalar("SELECT setting_value FROM cashflow_settings WHERE setting_key = 'cash_account'"), true);
            $main = null;
            foreach ($accounts as $a) {
                if ((int) $a['id'] === $cash || ($main === null && (bool) $a['is_active'])) {
                    $main = $a;
                }
            }
            $main ??= $accounts[0];
            $mainId = (int) $main['id'];
            $balances = (new \VanDamik\Cashflow\Domain\Ledger($db))->balances();
            $total = 0;
            $date = (string) $main['opening_date'];
            foreach ($accounts as $a) {
                $total += (bool) $a['is_active'] ? ($balances[(int) $a['id']] ?? 0) : 0;
                $date = min($date, (string) $a['opening_date']);
            }
            $db->run('UPDATE cashflow_entries SET account_id = ? WHERE account_id <> ?', [$mainId, $mainId]);
            $db->run("UPDATE cashflow_accounts SET opening_balance = 0, opening_date = ?, is_active = 1 WHERE id = ?", [$date, $mainId]);
            $moved = (new \VanDamik\Cashflow\Domain\Ledger($db))->balance($mainId);
            $name = 'Saldo Kas';
            if ((int) $db->scalar('SELECT COUNT(*) FROM cashflow_accounts WHERE name = ? AND id <> ?', [$name, $mainId]) > 0) {
                $name = (string) $main['name'];
            }
            $db->run('UPDATE cashflow_accounts SET name = ?, opening_balance = ?, note = ? WHERE id = ?', [$name, $total - $moved, 'Satu saldo untuk semua uang usaha.', $mainId]);
            $db->run('UPDATE cashflow_accounts SET is_active = 0, opening_balance = 0 WHERE id <> ?', [$mainId]);
            $db->run(
                "INSERT INTO cashflow_settings (setting_key, setting_value) VALUES ('main_account', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                [(string) $mainId]
            );
            $db->run("DELETE FROM cashflow_settings WHERE setting_key IN ('cash_account', 'method_accounts', 'other_method_account', 'deposit_account')");
            $db->run(
                "INSERT INTO cashflow_audit_logs (action, actor_name, target_type, target_id, target_label, context) VALUES ('accounts.merged', 'Pembaruan sistem', 'settings', ?, 'Satu saldo kas', ?)",
                [(string) $mainId, json_encode(['balance' => $total, 'accounts' => array_map(static fn (array $a): array => [
                    'name' => $a['name'], 'opening_balance' => (int) $a['opening_balance'], 'balance' => $balances[(int) $a['id']] ?? 0, 'active' => (bool) $a['is_active'],
                ], $accounts)], JSON_UNESCAPED_UNICODE)]
            );
        });
    }

    /** The start date and the one balance of the first outlet move from the settings table onto the balance row itself. */
    private static function startDateOnAccount(Db $db): void
    {
        $get = static fn (string $key): mixed => json_decode((string) $db->scalar('SELECT setting_value FROM cashflow_settings WHERE setting_key = ?', [$key]), true);
        $main = $get('main_account');
        $start = $get('start_date');
        if (!is_int($main) || $db->scalar('SELECT id FROM cashflow_accounts WHERE id = ?', [$main]) === null) {
            return;
        }
        $db->run('UPDATE cashflow_accounts SET is_active = 0 WHERE outlet_id = 1 AND id <> ?', [$main]);
        $db->run('UPDATE cashflow_accounts SET is_active = 1 WHERE id = ?', [$main]);
        $opening = (string) $db->scalar('SELECT opening_date FROM cashflow_accounts WHERE id = ?', [$main]);
        if (is_string($start) && $start !== $opening) {
            // Automatic recording keeps starting where it did. Rows in between move into (or out of) the
            // opening balance, so the balance on screen stays the same.
            $ledger = new \VanDamik\Cashflow\Domain\Ledger($db);
            $before = $ledger->balance($main);
            $db->run('UPDATE cashflow_accounts SET opening_date = ? WHERE id = ?', [$start, $main]);
            $db->run('UPDATE cashflow_accounts SET opening_balance = opening_balance + ? WHERE id = ?', [$before - $ledger->balance($main), $main]);
        }
    }

    /** @param array<int, string> $step */
    private static function step(Db $db, array $step): void
    {
        if ($step[0] === 'call') {
            self::{$step[1]}($db);
            return;
        }
        if ($step[0] === 'table') {
            $db->pdo()->exec($step[2]); // CREATE TABLE IF NOT EXISTS
            return;
        }
        if ($step[0] === 'seed') {
            $db->pdo()->exec(str_replace('{offset}', Support::sqlOffset(), $step[2])); // defaults and new columns only
            return;
        }
        [$kind, $table, $name, $definition] = $step;
        if ($kind === 'nullable') {
            $nullable = (string) $db->scalar('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]);
            if ($nullable === 'NO') {
                $db->pdo()->exec("ALTER TABLE `$table` MODIFY COLUMN `$name` $definition");
            }
        } elseif ($kind === 'required') {
            $nullable = (string) $db->scalar('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]);
            if ($nullable === 'YES') {
                $db->pdo()->exec("ALTER TABLE `$table` MODIFY COLUMN `$name` $definition");
            }
        } elseif ($kind === 'check') {
            $exists = (int) $db->scalar("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?", [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD CONSTRAINT `$name` CHECK $definition");
            }
        } elseif ($kind === 'modify') {
            // step[4] = the wanted column type; nothing happens when the column already has it.
            $type = strtolower((string) $db->scalar('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]));
            if ($type !== '' && $type !== strtolower($step[4])) {
                $db->pdo()->exec("ALTER TABLE `$table` MODIFY COLUMN `$name` $definition");
            }
        } elseif ($kind === 'drop_index') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $name]);
            if ($exists > 0) {
                $db->pdo()->exec("ALTER TABLE `$table` DROP INDEX `$name`");
            }
        } elseif ($kind === 'unique') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD UNIQUE KEY `$name` $definition");
            }
        } elseif ($kind === 'fk') {
            $exists = (int) $db->scalar("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'", [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD CONSTRAINT `$name` $definition");
            }
        } elseif ($kind === 'column') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD COLUMN `$name` $definition");
            }
        } elseif ($kind === 'index') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD INDEX `$name` $definition");
            }
        }
    }
}
