<?php

declare(strict_types=1);

namespace VanDamik\Pos\Core;

/**
 * Database upgrades for an installation that already runs an older POS schema.
 *
 * A fresh install imports database/install.sql (already complete). An existing install is
 * upgraded here automatically on the first request of the new code (or `php cli/migrate.php`).
 * Every step checks information_schema first (works on MariaDB and MySQL), and the run is
 * serialised with a named lock.
 */
final class Schema
{
    public const VERSION = 'pos_2026_12_21_001';

    /**
     * Steps never drop or rewrite data: they only add tables, columns, indexes and foreign keys,
     * make a column optional or required, fill new columns, or insert default rows that do not exist yet.
     *
     * @var array<string, array{description: string, steps: list<array<int, string>>}>
     */
    private const MIGRATIONS = [
        'pos_2026_11_06_001' => [
            'description' => 'Jenis pesanan (Dine In / Take Away / Online Order) dan metode pembayaran buatan sendiri',
            'steps' => [
                ['column', 'pos_transactions', 'order_type', "ENUM('dine_in','take_away','online') NULL AFTER channel"],
                ['index', 'pos_transactions', 'idx_pos_txn_order_type', '(order_type, paid_at)'],
            ],
        ],
        'pos_2026_11_08_001' => [
            'description' => 'Kategori kas masuk/keluar shift, tanggal transaksi manual',
            'steps' => [
                ['table', 'pos_cash_categories', "CREATE TABLE IF NOT EXISTS pos_cash_categories (
                  id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
                  kind        ENUM('income','expense') NOT NULL,
                  name        VARCHAR(60)  NOT NULL,
                  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
                  sort_order  SMALLINT     NOT NULL DEFAULT 0,
                  created_by  INT UNSIGNED NULL,
                  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (id),
                  UNIQUE KEY uq_pos_cash_categories (kind, name),
                  KEY idx_pos_cash_categories_active (kind, is_active, sort_order)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"],
                ['seed', 'pos_cash_categories', "INSERT IGNORE INTO pos_cash_categories (kind, name, sort_order) VALUES
                  ('income', 'Tambahan modal', 10), ('income', 'Pemasukan lainnya', 20),
                  ('expense', 'Biaya kurir', 10), ('expense', 'Kebutuhan operasional', 20), ('expense', 'Pengeluaran lainnya', 30)"],
                ['column', 'pos_shift_cash_entries', 'category_id', 'SMALLINT UNSIGNED NULL AFTER entry_type'],
                ['column', 'pos_shift_cash_entries', 'category_name', 'VARCHAR(60) NULL AFTER category_id'],
                ['nullable', 'pos_shift_cash_entries', 'note', 'VARCHAR(255) NULL'],
                ['index', 'pos_shift_cash_entries', 'idx_pos_sce_category', '(category_id)'],
                ['index', 'pos_shift_cash_entries', 'idx_pos_sce_created', '(created_at)'],
                ['fk', 'pos_shift_cash_entries', 'fk_pos_sce_category', 'FOREIGN KEY (category_id) REFERENCES pos_cash_categories (id)'],
                ['column', 'pos_transactions', 'entered_at', 'DATETIME NULL AFTER paid_at'],
            ],
        ],
        'pos_2026_12_21_001' => [
            'description' => 'Beberapa cabang, tanggal operasional, Tunai terkunci, QRIS disiapkan untuk payment gateway (nonaktif)',
            'steps' => [
                ['table', 'pos_outlet_settings', "CREATE TABLE IF NOT EXISTS pos_outlet_settings (
                  outlet_id      INT UNSIGNED NOT NULL,
                  setting_key    VARCHAR(64)  NOT NULL,
                  setting_value  TEXT         NULL,
                  updated_by     INT UNSIGNED NULL,
                  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (outlet_id, setting_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"],
                ['table', 'pos_product_outlets', "CREATE TABLE IF NOT EXISTS pos_product_outlets (
                  product_id    INT UNSIGNED NOT NULL,
                  outlet_id     INT UNSIGNED NOT NULL,
                  is_available  TINYINT(1)   NOT NULL DEFAULT 1,
                  updated_by    INT UNSIGNED NULL,
                  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (product_id, outlet_id),
                  CONSTRAINT fk_pos_po_product FOREIGN KEY (product_id) REFERENCES pos_products (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"],
                ['seed', 'pos_product_outlets', "INSERT IGNORE INTO pos_product_outlets (product_id, outlet_id, is_available) SELECT id, 1, 0 FROM pos_products WHERE is_available = 0"],
                // Old rows keep the calendar date they were reported on until now.
                ['column', 'pos_shifts', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'pos_shifts', 'business_date', 'DATE NULL AFTER outlet_id'],
                ['seed', 'pos_shifts', "UPDATE pos_shifts SET business_date = DATE(CONVERT_TZ(opened_at, '+00:00', '{offset}')) WHERE business_date IS NULL"],
                ['required', 'pos_shifts', 'business_date', 'DATE NOT NULL'],
                ['column', 'pos_shift_cash_entries', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'pos_shift_cash_entries', 'business_date', 'DATE NULL AFTER outlet_id'],
                ['seed', 'pos_shift_cash_entries', "UPDATE pos_shift_cash_entries SET business_date = DATE(CONVERT_TZ(created_at, '+00:00', '{offset}')) WHERE business_date IS NULL"],
                ['required', 'pos_shift_cash_entries', 'business_date', 'DATE NOT NULL'],
                ['column', 'pos_transactions', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'pos_transactions', 'business_date', 'DATE NULL AFTER outlet_id'],
                ['seed', 'pos_transactions', "UPDATE pos_transactions SET updated_at = updated_at, business_date = DATE(CONVERT_TZ(COALESCE(paid_at, created_at), '+00:00', '{offset}')) WHERE business_date IS NULL"],
                ['required', 'pos_transactions', 'business_date', 'DATE NOT NULL'],
                ['index', 'pos_shifts', 'idx_pos_shifts_outlet', '(outlet_id, business_date)'],
                ['index', 'pos_shift_cash_entries', 'idx_pos_sce_outlet', '(outlet_id, business_date)'],
                ['index', 'pos_transactions', 'idx_pos_txn_outlet', '(outlet_id, business_date, status)'],
                ['column', 'pos_stock_reservations', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'pos_audit_logs', 'outlet_id', 'INT UNSIGNED NULL AFTER id'],
                ['seed', 'pos_audit_logs', "UPDATE pos_audit_logs SET outlet_id = 1 WHERE outlet_id IS NULL"],
                ['index', 'pos_audit_logs', 'idx_pos_audit_outlet', '(outlet_id, id)'],
                // Tunai: always on, never renamed, never deleted.
                ['seed', 'pos_payment_methods', "UPDATE pos_payment_methods SET name = 'Tunai', is_active = 1 WHERE code = 'cash'"],
                ['check', 'pos_payment_methods', 'chk_pos_pm_cash', "(code <> 'cash' OR (name = 'Tunai' AND is_active = 1))"],
                ['table', 'pos_system_methods', "CREATE TABLE IF NOT EXISTS pos_system_methods (
                  code  VARCHAR(16) NOT NULL,
                  PRIMARY KEY (code),
                  CONSTRAINT fk_pos_sm_method FOREIGN KEY (code) REFERENCES pos_payment_methods (code) ON DELETE RESTRICT ON UPDATE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"],
                ['seed', 'pos_system_methods', "INSERT IGNORE INTO pos_system_methods (code) VALUES ('cash')"],
                // QRIS: off until a payment gateway is connected.
                ['seed', 'pos_payment_methods', "UPDATE pos_payment_methods SET is_active = 0 WHERE code = 'qris'"],
                ['table', 'pos_payment_gateways', "CREATE TABLE IF NOT EXISTS pos_payment_gateways (
                  method_code  VARCHAR(16) NOT NULL,
                  provider     VARCHAR(24) NULL,
                  environment  ENUM('sandbox','production') NOT NULL DEFAULT 'sandbox',
                  status       ENUM('inactive','active') NOT NULL DEFAULT 'inactive',
                  config       TEXT        NULL,
                  updated_by   INT UNSIGNED NULL,
                  updated_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (method_code),
                  CONSTRAINT fk_pos_pg_method FOREIGN KEY (method_code) REFERENCES pos_payment_methods (code)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"],
                ['seed', 'pos_payment_gateways', "INSERT IGNORE INTO pos_payment_gateways (method_code, status) SELECT code, 'inactive' FROM pos_payment_methods WHERE code = 'qris'"],
                ['column', 'pos_payments', 'provider', 'VARCHAR(24) NULL AFTER status'],
                ['column', 'pos_payments', 'provider_ref', 'VARCHAR(100) NULL AFTER provider'],
                ['column', 'pos_payments', 'provider_status', 'VARCHAR(24) NULL AFTER provider_ref'],
                ['column', 'pos_payments', 'expires_at', 'DATETIME NULL AFTER provider_status'],
                ['unique', 'pos_payments', 'uq_pos_payments_ref', '(provider, provider_ref)'],
                ['table', 'pos_payment_events', "CREATE TABLE IF NOT EXISTS pos_payment_events (
                  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                  provider      VARCHAR(24)  NOT NULL,
                  event_id      VARCHAR(100) NOT NULL,
                  payment_id    BIGINT UNSIGNED NULL,
                  status        VARCHAR(24)  NOT NULL,
                  payload       TEXT         NULL,
                  received_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  processed_at  DATETIME     NULL,
                  PRIMARY KEY (id),
                  UNIQUE KEY uq_pos_pe_event (provider, event_id),
                  KEY idx_pos_pe_payment (payment_id),
                  CONSTRAINT fk_pos_pe_payment FOREIGN KEY (payment_id) REFERENCES pos_payments (id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"],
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
            error_log('VanDamik POS migration failed: ' . $e->getMessage());
        }
    }

    /** @return list<string>|null versions applied now; null when the base schema is not installed */
    public static function migrate(Db $db): ?array
    {
        try {
            $done = array_map('strval', array_column($db->all('SELECT version FROM pos_migrations'), 'version'));
        } catch (\PDOException) {
            return null;
        }
        if (in_array(self::VERSION, $done, true)) {
            return [];
        }
        $got = (int) $db->scalar("SELECT GET_LOCK('vdos_pos_migrate', 15)");
        try {
            $done = array_map('strval', array_column($db->all('SELECT version FROM pos_migrations'), 'version'));
            $applied = [];
            foreach (self::MIGRATIONS as $version => $m) {
                if (in_array($version, $done, true)) {
                    continue;
                }
                foreach ($m['steps'] as $step) {
                    self::step($db, $step);
                }
                $db->run('INSERT IGNORE INTO pos_migrations (version, description) VALUES (?, ?)', [$version, $m['description']]);
                $applied[] = $version;
            }

            return $applied;
        } finally {
            if ($got === 1) {
                $db->scalar("SELECT RELEASE_LOCK('vdos_pos_migrate')");
            }
        }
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
