<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Core;

/**
 * Installs and upgrades the Karyawan tables (hr_*) automatically.
 *
 * Fresh database: the first request runs database/install.sql (CREATE TABLE IF NOT EXISTS +
 * INSERT IGNORE only, so it never overwrites anything). Later versions add their steps to
 * MIGRATIONS. The run is serialised with a named lock and remembered with a flag file.
 * Needs CREATE/ALTER/INDEX/REFERENCES once; afterwards SELECT/INSERT/UPDATE/DELETE is enough.
 */
final class Schema
{
    public const VERSION = 'hr_2026_12_22_002';

    /** @var array<string, array{description: string, steps: list<array<int, string>>}> */
    private const MIGRATIONS = [
        'hr_2026_12_20_001' => [
            'description' => 'Absen dengan lokasi & foto wajah, bukti pembayaran gaji; laporan stok pindah ke Stock Input',
            'steps' => [
                ['modify', 'hr_photos', 'owner_type', 'VARCHAR(24) NOT NULL', 'varchar'],
                ['column', 'hr_photos', 'is_live', 'TINYINT(1) NULL AFTER size_bytes'],
                ['column', 'hr_attendance', 'in_lat', 'DECIMAL(9,6) NULL AFTER clock_out_ip'],
                ['column', 'hr_attendance', 'in_lng', 'DECIMAL(9,6) NULL AFTER in_lat'],
                ['column', 'hr_attendance', 'in_accuracy_m', 'INT UNSIGNED NULL AFTER in_lng'],
                ['column', 'hr_attendance', 'in_distance_m', 'INT UNSIGNED NULL AFTER in_accuracy_m'],
                ['column', 'hr_attendance', 'in_photo_id', 'BIGINT UNSIGNED NULL AFTER in_distance_m'],
                ['column', 'hr_attendance', 'in_photo_live', 'TINYINT(1) NULL AFTER in_photo_id'],
                ['column', 'hr_attendance', 'out_lat', 'DECIMAL(9,6) NULL AFTER in_photo_live'],
                ['column', 'hr_attendance', 'out_lng', 'DECIMAL(9,6) NULL AFTER out_lat'],
                ['column', 'hr_attendance', 'out_accuracy_m', 'INT UNSIGNED NULL AFTER out_lng'],
                ['column', 'hr_attendance', 'out_distance_m', 'INT UNSIGNED NULL AFTER out_accuracy_m'],
                ['column', 'hr_attendance', 'out_photo_id', 'BIGINT UNSIGNED NULL AFTER out_distance_m'],
                ['column', 'hr_attendance', 'out_photo_live', 'TINYINT(1) NULL AFTER out_photo_id'],
                ['column', 'hr_payments', 'proof_photo_id', 'BIGINT UNSIGNED NULL AFTER note'],
                ['seed', 'hr_settings', "INSERT IGNORE INTO hr_settings (setting_key, setting_value) VALUES
                    ('location_enabled', 'false'), ('location_lat', ''), ('location_lng', ''), ('location_radius_m', '100'),
                    ('clock_in_schedule_only', 'true'), ('clock_in_early_minutes', '60'), ('attendance_photo_required', 'true')"],
            ],
        ],
        'hr_2026_12_21_001' => [
            'description' => 'Beberapa cabang, jadwal laporan area, urutan buka/tutup toko, hapus karyawan dengan riwayat utuh',
            'steps' => [
                ['column', 'hr_employees', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER user_id'],
                ['column', 'hr_employees', 'deleted_at', 'DATETIME NULL AFTER created_by'],
                ['column', 'hr_employees', 'deleted_by_name', 'VARCHAR(120) NULL AFTER deleted_at'],
                ['index', 'hr_employees', 'idx_hr_employees_outlet', '(outlet_id, deleted_at)'],
                ['column', 'hr_attendance', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER user_id'],
                ['index', 'hr_attendance', 'idx_hr_attendance_outlet', '(outlet_id, work_date)'],
                ['column', 'hr_store_reports', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['unique', 'hr_store_reports', 'uq_hr_store_reports_outlet_day', '(outlet_id, kind, business_date)'],
                ['drop_index', 'hr_store_reports', 'uq_hr_store_reports_day', ''],
                ['column', 'hr_checklist_items', 'outlet_id', 'INT UNSIGNED NULL AFTER kind'],
                ['column', 'hr_checklist_items', 'positions', 'VARCHAR(500) NULL AFTER outlet_id'],
                ['column', 'hr_checklist_items', 'freq', "ENUM('daily','weekly','monthly','dates') NOT NULL DEFAULT 'daily' AFTER positions"],
                ['column', 'hr_checklist_items', 'freq_days', 'VARCHAR(1000) NULL AFTER freq'],
                ['column', 'hr_checklist_items', 'freq_since', 'DATE NULL AFTER freq_days'],
                ['column', 'hr_store_report_items', 'positions', 'VARCHAR(500) NULL AFTER checklist_item_id'],
                ['column', 'hr_store_report_items', 'due_date', 'DATE NULL AFTER positions'],
                ['index', 'hr_store_report_items', 'idx_hr_store_report_items_task', '(checklist_item_id, checked)'],
                ['column', 'hr_payroll_runs', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'hr_payslips', 'open_days', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER days_present'],
                ['column', 'hr_photos', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'hr_audit_logs', 'outlet_id', 'INT UNSIGNED NULL AFTER id'],
                ['index', 'hr_audit_logs', 'idx_hr_audit_outlet', '(outlet_id, id)'],
                ['seed', 'hr_audit_logs', 'UPDATE hr_audit_logs SET outlet_id = 1 WHERE outlet_id IS NULL'],
                ['table', 'hr_outlet_settings', 'CREATE TABLE IF NOT EXISTS hr_outlet_settings (
                    outlet_id     INT UNSIGNED NOT NULL,
                    setting_key   VARCHAR(64)  NOT NULL,
                    setting_value TEXT         NOT NULL,
                    updated_by    INT UNSIGNED NULL,
                    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (outlet_id, setting_key)
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'],
                // Where the first outlet is stays a rule of the first outlet only.
                ['seed', 'hr_outlet_settings', "INSERT IGNORE INTO hr_outlet_settings (outlet_id, setting_key, setting_value)
                    SELECT 1, setting_key, setting_value FROM hr_settings WHERE setting_key IN ('location_enabled', 'location_lat', 'location_lng', 'location_radius_m')"],
            ],
        ],
        'hr_2026_12_22_001' => [
            'description' => 'Tugas untuk buka, tutup, atau keduanya; urutan tugas per cabang; foto diunggah di latar belakang',
            'steps' => [
                ['type', 'hr_checklist_items', 'kind', "ENUM('opening','closing','both') NOT NULL", "enum('opening','closing','both')"],
                // Only new tasks start with a required photo; existing tasks keep their own setting.
                ['default', 'hr_checklist_items', 'photo_required', '1'],
                ['default', 'hr_checklist_items', 'photo_min', '1'],
                ['table', 'hr_checklist_order', "CREATE TABLE IF NOT EXISTS hr_checklist_order (
                    outlet_id         INT UNSIGNED NOT NULL,
                    kind              ENUM('opening','closing') NOT NULL,
                    checklist_item_id INT UNSIGNED NOT NULL,
                    position          SMALLINT UNSIGNED NOT NULL,
                    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (outlet_id, kind, checklist_item_id)
                  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"],
                ['column', 'hr_photos', 'upload_key', 'VARCHAR(40) NULL AFTER is_live'],
                ['column', 'hr_photos', 'staged_for', 'VARCHAR(24) NULL AFTER upload_key'],
                ['unique', 'hr_photos', 'uq_hr_photos_upload', '(uploaded_by, upload_key)'],
            ],
        ],
        'hr_2026_12_22_002' => [
            'description' => 'Jadwal tugas "Setiap X hari" dengan tanggal mulai',
            'steps' => [
                ['type', 'hr_checklist_items', 'freq', "ENUM('daily','weekly','monthly','dates','interval') NOT NULL DEFAULT 'daily'", "enum('daily','weekly','monthly','dates','interval')"],
                ['column', 'hr_checklist_items', 'freq_every', 'SMALLINT UNSIGNED NULL AFTER freq_days'],
                ['column', 'hr_checklist_items', 'freq_start', 'DATE NULL AFTER freq_every'],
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
            error_log('VanDamik Karyawan migration failed: ' . $e->getMessage());
        }
    }

    /** @return list<string>|null versions applied now; null when the schema could not be installed */
    public static function migrate(Db $db): ?array
    {
        $done = self::done($db);
        if ($done !== null && in_array(self::VERSION, $done, true)) {
            return [];
        }
        $got = (int) $db->scalar("SELECT GET_LOCK('vdos_hr_migrate', 15)");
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
                $db->run('INSERT IGNORE INTO hr_migrations (version, description) VALUES (?, ?)', [$version, $m['description']]);
                $applied[] = $version;
            }

            return $applied;
        } finally {
            if ($got === 1) {
                $db->scalar("SELECT RELEASE_LOCK('vdos_hr_migrate')");
            }
        }
    }

    /** @return list<string>|null */
    private static function done(Db $db): ?array
    {
        try {
            return array_map('strval', array_column($db->all('SELECT version FROM hr_migrations'), 'version'));
        } catch (\PDOException) {
            return null;
        }
    }

    /** Runs database/install.sql statement by statement (the file has no procedures). */
    public static function install(Db $db): void
    {
        $sql = (string) file_get_contents(HR_ROOT . '/database/install.sql');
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
        if ($step[0] === 'table' || $step[0] === 'seed') {
            $db->pdo()->exec($step[2]);
            return;
        }
        [$kind, $table, $name, $definition] = $step;
        if ($kind === 'column') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD COLUMN `$name` $definition");
            }
        } elseif ($kind === 'modify') {
            // step[4] = the wanted data type; nothing happens when the column already has it.
            $type = strtolower((string) $db->scalar('SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]));
            if ($type !== '' && $type !== strtolower($step[4])) {
                $db->pdo()->exec("ALTER TABLE `$table` MODIFY COLUMN `$name` $definition");
            }
        } elseif ($kind === 'type') {
            // step[4] = the wanted column type, for a change that keeps the data type (e.g. one more ENUM value).
            $type = strtolower((string) $db->scalar('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $name]));
            if ($type !== '' && $type !== strtolower($step[4])) {
                $db->pdo()->exec("ALTER TABLE `$table` MODIFY COLUMN `$name` $definition");
            }
        } elseif ($kind === 'default') {
            $db->pdo()->exec("ALTER TABLE `$table` ALTER COLUMN `$name` SET DEFAULT $definition");
        } elseif ($kind === 'index') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $name]);
            if ($exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD INDEX `$name` $definition");
            }
        } elseif ($kind === 'unique' || $kind === 'drop_index') {
            $exists = (int) $db->scalar('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $name]);
            if ($kind === 'unique' && $exists === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` ADD UNIQUE KEY `$name` $definition");
            } elseif ($kind === 'drop_index' && $exists > 0) {
                $db->pdo()->exec("ALTER TABLE `$table` DROP INDEX `$name`");
            }
        }
    }
}
