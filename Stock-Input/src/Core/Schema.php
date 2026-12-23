<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * Installs and upgrades the Stock Input tables (stockin_*) automatically.
 *
 * Fresh database: the first request runs database/install.sql (CREATE TABLE IF NOT EXISTS +
 * INSERT IGNORE only, so it never overwrites anything). Later versions add their steps to
 * MIGRATIONS. The run is serialised with a named lock and remembered with a flag file.
 * Needs CREATE/ALTER/INDEX/REFERENCES once; afterwards SELECT/INSERT/UPDATE/DELETE is enough.
 */
final class Schema
{
    public const VERSION = 'stockin_2026_12_22_001';

    /** @var array<string, array{description: string, steps: list<array<int, string>>}> */
    private const MIGRATIONS = [
        'stockin_2026_12_21_001' => [
            'description' => 'Data per cabang, nilai barang rusak (Food Waste), koreksi dan pembatalan laporan',
            'steps' => [
                ['column', 'stockin_photos', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'stockin_check_items', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'stockin_counts', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'stockin_deliveries', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'stockin_reports', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['unique', 'stockin_check_items', 'uq_stockin_check_items_outlet', '(outlet_id, inventory_item_id)'],
                ['index', 'stockin_check_items', 'idx_stockin_check_items_item', '(inventory_item_id)'],
                ['drop_index', 'stockin_check_items', 'uq_stockin_check_items_item', ''],
                ['unique', 'stockin_counts', 'uq_stockin_counts_outlet_day', '(outlet_id, business_date)'],
                ['drop_index', 'stockin_counts', 'uq_stockin_counts_day', ''],
                ['index', 'stockin_deliveries', 'idx_stockin_deliveries_outlet', '(outlet_id, status, id)'],
                ['column', 'stockin_audit_logs', 'outlet_id', 'INT UNSIGNED NULL AFTER id'],
                ['seed', 'stockin_audit_logs', 'UPDATE stockin_audit_logs SET outlet_id = 1 WHERE outlet_id IS NULL'],
                ['index', 'stockin_audit_logs', 'idx_stockin_audit_outlet', '(outlet_id, id)'],
                // Damaged goods: business date, cost (Food Waste in Cashflow), correction and cancellation.
                ['column', 'stockin_reports', 'business_date', 'DATE NULL AFTER outlet_id'],
                ['seed', 'stockin_reports', "UPDATE stockin_reports SET business_date = DATE(CONVERT_TZ(created_at, '+00:00', '{offset}')) WHERE business_date IS NULL"],
                ['required', 'stockin_reports', 'business_date', 'DATE NOT NULL'],
                ['modify', 'stockin_reports', 'status', "ENUM('open','done','cancelled') NOT NULL DEFAULT 'open'", "enum('open','done','cancelled')"],
                ['column', 'stockin_reports', 'unit_cost', 'DECIMAL(18,6) NULL AFTER qty'],
                ['column', 'stockin_reports', 'cost_source', 'VARCHAR(16) NULL AFTER unit_cost'],
                ['column', 'stockin_reports', 'waste_value', 'BIGINT UNSIGNED NULL AFTER cost_source'],
                ['column', 'stockin_reports', 'rev', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER waste_value'],
                ['column', 'stockin_reports', 'cost_by_name', 'VARCHAR(120) NULL AFTER rev'],
                ['column', 'stockin_reports', 'cost_at', 'DATETIME NULL AFTER cost_by_name'],
                ['column', 'stockin_reports', 'corrected_by_name', 'VARCHAR(120) NULL AFTER done_note'],
                ['column', 'stockin_reports', 'corrected_at', 'DATETIME NULL AFTER corrected_by_name'],
                ['column', 'stockin_reports', 'correct_reason', 'VARCHAR(255) NULL AFTER corrected_at'],
                ['column', 'stockin_reports', 'cancelled_by_name', 'VARCHAR(120) NULL AFTER correct_reason'],
                ['column', 'stockin_reports', 'cancelled_at', 'DATETIME NULL AFTER cancelled_by_name'],
                ['column', 'stockin_reports', 'cancel_reason', 'VARCHAR(255) NULL AFTER cancelled_at'],
                ['index', 'stockin_reports', 'idx_stockin_reports_outlet', '(outlet_id, business_date)'],
                ['index', 'stockin_reports', 'idx_stockin_reports_waste', '(kind, status, waste_value)'],
            ],
        ],
        'stockin_2026_12_22_001' => [
            'description' => 'Foto terkirim satu kali walau dikirim ulang, dan bisa dikirim sebelum laporannya',
            'steps' => [
                ['column', 'stockin_photos', 'upload_key', 'VARCHAR(40) NULL AFTER is_live'],
                ['unique', 'stockin_photos', 'uq_stockin_photos_key', '(uploaded_by, upload_key)'],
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
            error_log('VanDamik Stock Input migration failed: ' . $e->getMessage());
        }
    }

    /** @return list<string>|null versions applied now; null when the schema could not be installed */
    public static function migrate(Db $db): ?array
    {
        $done = self::done($db);
        if ($done !== null && in_array(self::VERSION, $done, true)) {
            return [];
        }
        $got = (int) $db->scalar("SELECT GET_LOCK('vdos_stockin_migrate', 15)");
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
                $db->run('INSERT IGNORE INTO stockin_migrations (version, description) VALUES (?, ?)', [$version, $m['description']]);
                $applied[] = $version;
            }

            return $applied;
        } finally {
            if ($got === 1) {
                $db->scalar("SELECT RELEASE_LOCK('vdos_stockin_migrate')");
            }
        }
    }

    /** @return list<string>|null */
    private static function done(Db $db): ?array
    {
        try {
            return array_map('strval', array_column($db->all('SELECT version FROM stockin_migrations'), 'version'));
        } catch (\PDOException) {
            return null;
        }
    }

    /** Runs database/install.sql statement by statement (the file has no procedures). */
    public static function install(Db $db): void
    {
        $sql = (string) file_get_contents(SI_ROOT . '/database/install.sql');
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

    /** @param array<int, string> $step */
    private static function step(Db $db, array $step): void
    {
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
