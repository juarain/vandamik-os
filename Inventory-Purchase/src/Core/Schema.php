<?php

declare(strict_types=1);

namespace VanDamik\Inventory\Core;

/**
 * Database upgrades for an installation that already runs an older schema.
 *
 * A fresh install imports database/install.sql (which already contains everything).
 * An existing install is upgraded here, automatically, the first time the new code
 * answers a request (or with `php cli/migrate.php`). Every step is idempotent and the
 * run is serialised with a named lock, so two first requests at once are safe.
 */
final class Schema
{
    /** The newest migration; /api/health reports "schema": "ok" only when it is applied. */
    public const VERSION = 'inv_2026_12_22_001';

    /** @var array<string, array{description: string, statements?: list<string>, steps?: list<array<int, string>>}> */
    private const MIGRATIONS = [
        'inv_2026_11_06_001' => [
            'description' => 'Request Order (rencana pemesanan bahan sebelum pembelian)',
            'statements' => [
                "CREATE TABLE IF NOT EXISTS inventory_request_orders (
                  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
                  ro_no            VARCHAR(24)   NOT NULL,
                  order_date       DATE          NOT NULL,
                  supplier_id      INT UNSIGNED  NULL,
                  supplier_name    VARCHAR(120)  NULL,
                  store_name       VARCHAR(120)  NULL,
                  status           ENUM('open','purchased','cancelled') NOT NULL DEFAULT 'open',
                  est_total        DECIMAL(15,2) NOT NULL DEFAULT 0,
                  notes            VARCHAR(1000) NULL,
                  purchase_id      INT UNSIGNED  NULL,
                  created_by       INT UNSIGNED  NOT NULL,
                  created_by_name  VARCHAR(120)  NOT NULL,
                  closed_by_name   VARCHAR(120)  NULL,
                  closed_at        DATETIME      NULL,
                  cancel_reason    VARCHAR(255)  NULL,
                  version          INT UNSIGNED  NOT NULL DEFAULT 1,
                  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  updated_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (id),
                  UNIQUE KEY uq_inventory_ro_no (ro_no),
                  UNIQUE KEY uq_inventory_ro_purchase (purchase_id),
                  KEY idx_inventory_ro_status (status, order_date),
                  KEY idx_inventory_ro_creator (created_by, status),
                  CONSTRAINT fk_inventory_ro_supplier FOREIGN KEY (supplier_id) REFERENCES inventory_suppliers (id),
                  CONSTRAINT fk_inventory_ro_purchase FOREIGN KEY (purchase_id) REFERENCES inventory_purchases (id) ON DELETE SET NULL,
                  CONSTRAINT chk_inventory_ro_money CHECK (est_total >= 0)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS inventory_request_order_items (
                  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
                  request_order_id  INT UNSIGNED  NOT NULL,
                  line_no           SMALLINT UNSIGNED NOT NULL,
                  item_id           INT UNSIGNED  NOT NULL,
                  item_name         VARCHAR(120)  NOT NULL,
                  base_unit_code    VARCHAR(16)   NOT NULL,
                  unit_label        VARCHAR(40)   NOT NULL,
                  unit_ref          VARCHAR(24)   NOT NULL,
                  unit_factor       DECIMAL(18,6) NOT NULL,
                  qty               DECIMAL(18,4) NOT NULL,
                  qty_base          DECIMAL(18,4) NOT NULL,
                  est_price         DECIMAL(15,2) NOT NULL DEFAULT 0,
                  subtotal          DECIMAL(15,2) NOT NULL DEFAULT 0,
                  notes             VARCHAR(255)  NULL,
                  PRIMARY KEY (id),
                  UNIQUE KEY uq_inventory_roi_item (request_order_id, item_id),
                  KEY idx_inventory_roi_item (item_id),
                  CONSTRAINT fk_inventory_roi_ro FOREIGN KEY (request_order_id) REFERENCES inventory_request_orders (id) ON DELETE CASCADE,
                  CONSTRAINT fk_inventory_roi_item FOREIGN KEY (item_id) REFERENCES inventory_items (id),
                  CONSTRAINT chk_inventory_roi_qty CHECK (qty > 0 AND qty_base > 0 AND est_price >= 0)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ],
        ],
        'inv_2026_11_08_001' => [
            'description' => 'Reset stok (alasan penyesuaian "reset", riwayat tetap utuh)',
            'statements' => [
                // Only widens the list of allowed values; existing rows keep their value. Safe to repeat.
                "ALTER TABLE inventory_adjustments MODIFY COLUMN reason_code ENUM('opening','count','damaged','expired','lost','correction','other','reset') NOT NULL",
            ],
        ],
        'inv_2026_12_21_001' => [
            'description' => 'Stok dan dokumen per cabang, daftar bahan dan harga standar per supplier',
            'steps' => [
                ['column', 'inventory_purchases', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'inventory_request_orders', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'inventory_adjustments', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['column', 'inventory_stock_movements', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER id'],
                ['index', 'inventory_purchases', 'idx_inventory_purchases_outlet', '(outlet_id, status, purchase_date)'],
                ['index', 'inventory_request_orders', 'idx_inventory_ro_outlet', '(outlet_id, status, order_date)'],
                ['index', 'inventory_adjustments', 'idx_inventory_adjustments_outlet', '(outlet_id, created_at)'],
                ['index', 'inventory_stock_movements', 'idx_inventory_movements_outlet', '(outlet_id, item_id, id)'],
                ['index', 'inventory_stock_movements', 'idx_inventory_movements_outlet_time', '(outlet_id, created_at)'],
                // One balance per outlet and raw material; today's stock belongs to the first outlet.
                ['column', 'inventory_stock_balances', 'outlet_id', 'INT UNSIGNED NOT NULL DEFAULT 1 FIRST'],
                ['index', 'inventory_stock_balances', 'idx_inventory_balances_item', '(item_id)'],
                ['primary', 'inventory_stock_balances', 'outlet_id', '(outlet_id, item_id)'],
                ['column', 'inventory_audit_logs', 'outlet_id', 'INT UNSIGNED NULL AFTER id'],
                ['seed', 'inventory_audit_logs', 'UPDATE inventory_audit_logs SET outlet_id = 1 WHERE outlet_id IS NULL'],
                ['index', 'inventory_audit_logs', 'idx_inventory_audit_outlet', '(outlet_id, id)'],
                ['column', 'inventory_request_order_items', 'std_price', 'DECIMAL(15,2) NULL AFTER est_price'],
                ['table', 'inventory_supplier_items', "CREATE TABLE IF NOT EXISTS inventory_supplier_items (
                  supplier_id      INT UNSIGNED  NOT NULL,
                  item_id          INT UNSIGNED  NOT NULL,
                  unit_ref         VARCHAR(24)   NOT NULL,
                  unit_label       VARCHAR(40)   NOT NULL,
                  unit_factor      DECIMAL(18,6) NOT NULL,
                  price            DECIMAL(15,2) NULL,
                  updated_by       INT UNSIGNED  NULL,
                  updated_by_name  VARCHAR(120)  NULL,
                  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  updated_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (supplier_id, item_id),
                  KEY idx_inventory_si_item (item_id),
                  CONSTRAINT fk_inventory_si_supplier FOREIGN KEY (supplier_id) REFERENCES inventory_suppliers (id) ON DELETE CASCADE,
                  CONSTRAINT fk_inventory_si_item FOREIGN KEY (item_id) REFERENCES inventory_items (id) ON DELETE CASCADE,
                  CONSTRAINT chk_inventory_si CHECK (unit_factor > 0 AND (price IS NULL OR price >= 0))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"],
                // Start the list of each supplier with what was bought there before, at the last price paid.
                ['seed', 'inventory_supplier_items', "INSERT IGNORE INTO inventory_supplier_items (supplier_id, item_id, unit_ref, unit_label, unit_factor, price)
                  SELECT x.supplier_id, pi.item_id, pi.unit_ref, pi.unit_label, pi.unit_factor, NULLIF(pi.unit_price, 0)
                  FROM (SELECT p.supplier_id, l.item_id, MAX(l.id) AS line_id FROM inventory_purchase_items l JOIN inventory_purchases p ON p.id = l.purchase_id
                        WHERE p.supplier_id IS NOT NULL AND p.status IN ('approved','partially_received','received') GROUP BY p.supplier_id, l.item_id) x
                  JOIN inventory_purchase_items pi ON pi.id = x.line_id"],
            ],
        ],
        'inv_2026_12_22_001' => [
            'description' => 'Kunci permintaan pembelian: tombol simpan yang terkirim dua kali tidak membuat pembelian ganda',
            'steps' => [
                ['column', 'inventory_purchases', 'request_key', 'VARCHAR(40) NULL AFTER version'],
                ['unique', 'inventory_purchases', 'uq_inventory_purchases_request', '(created_by, request_key)'],
            ],
        ],
    ];

    /** Cheap per-request check: a flag file per database skips everything after the first success. */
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
            // Not fatal for reading; /api/health shows "schema": "missing" until it succeeds.
            error_log('VanDamik Inventory migration failed: ' . $e->getMessage());
        }
    }

    /**
     * Applies every pending migration. Returns the versions applied now (empty when up to date),
     * or null when the base schema is not installed yet (nothing to upgrade).
     *
     * @return list<string>|null
     */
    public static function migrate(Db $db): ?array
    {
        try {
            $done = array_map('strval', array_column($db->all('SELECT version FROM inventory_migrations'), 'version'));
        } catch (\PDOException) {
            return null; // base schema missing: install.sql must be imported first
        }
        if (in_array(self::VERSION, $done, true)) {
            return [];
        }
        $got = (int) $db->scalar("SELECT GET_LOCK('vdos_inventory_migrate', 15)");
        try {
            $done = array_map('strval', array_column($db->all('SELECT version FROM inventory_migrations'), 'version'));
            $applied = [];
            foreach (self::MIGRATIONS as $version => $m) {
                if (in_array($version, $done, true)) {
                    continue;
                }
                foreach ($m['statements'] ?? [] as $sql) {
                    $db->pdo()->exec($sql);
                }
                foreach ($m['steps'] ?? [] as $step) {
                    self::step($db, $step);
                }
                $db->run('INSERT IGNORE INTO inventory_migrations (version, description) VALUES (?, ?)', [$version, $m['description']]);
                $applied[] = $version;
            }

            return $applied;
        } finally {
            if ($got === 1) {
                $db->scalar("SELECT RELEASE_LOCK('vdos_inventory_migrate')");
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
        } elseif ($kind === 'primary') {
            // $name = the first column the new key must have.
            $has = (int) $db->scalar("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' AND COLUMN_NAME = ?", [$table, $name]);
            if ($has === 0) {
                $db->pdo()->exec("ALTER TABLE `$table` DROP PRIMARY KEY, ADD PRIMARY KEY $definition");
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
