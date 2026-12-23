-- =====================================================================
-- VAN DAMIK INVENTORY & PURCHASE — skema database
--
-- Dipasang di DATABASE YANG SAMA dengan Portal Login (tabel Portal:
-- app_users, roles, modules, ...). Semua tabel modul ini berawalan
-- "inventory_" sehingga tidak bertabrakan dengan Portal maupun POS.
--
-- URUTAN IMPOR: 1) Portal (install.sql Portal) 2) file ini 3) POS.
-- POS merujuk ke inventory_items, jadi file ini harus diimpor lebih dulu.
--
-- Cara pakai (cPanel): phpMyAdmin → pilih database → tab Import → pilih
-- file ini → Import. AMAN DIJALANKAN ULANG: tabel yang sudah ada tidak
-- ditimpa, data awal tidak digandakan.
--
-- Kompatibel: MariaDB 10.3+ dan MySQL 5.7/8.x. CHECK constraint ditegakkan
-- oleh MariaDB 10.2+ dan MySQL 8.0.16+; aplikasi tetap memeriksa sendiri.
-- Semua waktu disimpan dalam UTC.
--
-- SUMBER STOK TUNGGAL VAN DAMIK OS:
--   inventory_items            master bahan baku (ID dipakai oleh BOM POS)
--   inventory_stock_balances   SATU saldo per bahan (dibaca POS & Inventory)
--   inventory_stock_movements  ledger: setiap perubahan saldo tercatat di sini
-- Saldo = jumlah seluruh qty_change pada ledger. Ledger tidak pernah diubah
-- atau dihapus; koreksi dilakukan dengan baris pembalik (reversal/adjustment).
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS inventory_migrations (
  version     VARCHAR(32)  NOT NULL,
  description VARCHAR(255) NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satuan. dimension menentukan satuan mana yang boleh saling dikonversi:
-- mass (dasar gram), volume (dasar ml), count (dasar pcs).
-- factor = berapa satuan dasar dimensi dalam 1 satuan ini (kg = 1000 gram).
CREATE TABLE IF NOT EXISTS inventory_units (
  id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code        VARCHAR(16)   NOT NULL,
  name        VARCHAR(40)   NOT NULL,
  dimension   ENUM('mass','volume','count') NOT NULL,
  factor      DECIMAL(18,6) NOT NULL,
  is_system   TINYINT(1)    NOT NULL DEFAULT 0,
  status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_units_code (code),
  CONSTRAINT chk_inventory_units_factor CHECK (factor > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_categories (
  id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(80)  NOT NULL,
  sort_order  SMALLINT     NOT NULL DEFAULT 0,
  status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Master bahan baku. Satu bahan = satu satuan dasar (base_unit_id).
-- Bahan yang sudah punya riwayat tidak dihapus, hanya dinonaktifkan.
CREATE TABLE IF NOT EXISTS inventory_items (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  sku           VARCHAR(40)   NULL,
  name          VARCHAR(120)  NOT NULL,
  category_id   SMALLINT UNSIGNED NULL,
  base_unit_id  SMALLINT UNSIGNED NOT NULL,
  min_stock     DECIMAL(18,4) NOT NULL DEFAULT 0,
  status        ENUM('active','inactive') NOT NULL DEFAULT 'active',
  notes         VARCHAR(500)  NULL,
  created_by    INT UNSIGNED  NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_items_name (name),
  UNIQUE KEY uq_inventory_items_sku (sku),
  KEY idx_inventory_items_category (category_id),
  KEY idx_inventory_items_status (status),
  CONSTRAINT fk_inventory_items_category FOREIGN KEY (category_id) REFERENCES inventory_categories (id) ON DELETE SET NULL,
  CONSTRAINT fk_inventory_items_unit FOREIGN KEY (base_unit_id) REFERENCES inventory_units (id),
  CONSTRAINT chk_inventory_items_min CHECK (min_stock >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satuan beli khusus per bahan, mis. "Pack isi 20" untuk Roti tawar (pcs),
-- "Karung 25 kg" untuk Tepung (gram). factor = jumlah satuan dasar bahan.
-- Satuan umum yang sejenis (kg ↔ gram) tersedia otomatis tanpa baris di sini.
CREATE TABLE IF NOT EXISTS inventory_item_units (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id     INT UNSIGNED  NOT NULL,
  name        VARCHAR(40)   NOT NULL,
  factor      DECIMAL(18,6) NOT NULL,
  status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_item_units (item_id, name),
  CONSTRAINT fk_inventory_item_units_item FOREIGN KEY (item_id) REFERENCES inventory_items (id) ON DELETE CASCADE,
  CONSTRAINT chk_inventory_item_units_factor CHECK (factor > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SALDO STOK — satu baris per bahan, satu-satunya angka stok di Van Damik OS.
-- Hanya diubah bersamaan dengan penulisan ledger, dalam transaksi database yang sama.
CREATE TABLE IF NOT EXISTS inventory_stock_balances (
  outlet_id  INT UNSIGNED NOT NULL DEFAULT 1,
  item_id           INT UNSIGNED    NOT NULL,
  on_hand           DECIMAL(18,4)   NOT NULL DEFAULT 0,
  last_movement_id  BIGINT UNSIGNED NULL,
  updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (outlet_id, item_id),
  KEY idx_inventory_balances_item (item_id),
  CONSTRAINT fk_inventory_balances_item FOREIGN KEY (item_id) REFERENCES inventory_items (id),
  CONSTRAINT chk_inventory_balances_nonneg CHECK (on_hand >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- LEDGER STOK — tidak pernah di-UPDATE/DELETE oleh aplikasi.
-- qty_change bertanda (+ masuk, − keluar) dalam satuan dasar bahan.
-- ref_key unik mencegah dokumen yang sama diposting dua kali (idempotensi),
-- contoh: "receiving:12:line:5", "pos_sale:88:item:3", "pos_void:88:item:3".
CREATE TABLE IF NOT EXISTS inventory_stock_movements (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id  INT UNSIGNED NOT NULL DEFAULT 1,
  item_id               INT UNSIGNED  NOT NULL,
  movement_type         ENUM('opening','purchase_in','receipt_reversal','sale_out','sale_reversal','adjustment_in','adjustment_out') NOT NULL,
  qty_change            DECIMAL(18,4) NOT NULL,
  balance_after         DECIMAL(18,4) NOT NULL,
  unit_cost             DECIMAL(15,4) NULL,
  source_module         ENUM('inventory','pos') NOT NULL,
  source_type           VARCHAR(32)   NOT NULL,
  source_id             BIGINT UNSIGNED NULL,
  source_ref            VARCHAR(64)   NULL,
  ref_key               VARCHAR(120)  NOT NULL,
  reverses_movement_id  BIGINT UNSIGNED NULL,
  reason                VARCHAR(255)  NULL,
  item_name             VARCHAR(120)  NOT NULL,
  unit_code             VARCHAR(16)   NOT NULL,
  created_by            INT UNSIGNED  NULL,
  created_by_name       VARCHAR(120)  NULL,
  created_at            DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_movements_ref (ref_key),
  KEY idx_inventory_movements_outlet (outlet_id, item_id, id),
  KEY idx_inventory_movements_outlet_time (outlet_id, created_at),
  KEY idx_inventory_movements_item (item_id, id),
  KEY idx_inventory_movements_source (source_module, source_type, source_id),
  KEY idx_inventory_movements_created (created_at),
  KEY idx_inventory_movements_type (movement_type, created_at),
  CONSTRAINT fk_inventory_movements_item FOREIGN KEY (item_id) REFERENCES inventory_items (id),
  CONSTRAINT fk_inventory_movements_reverses FOREIGN KEY (reverses_movement_id) REFERENCES inventory_stock_movements (id),
  CONSTRAINT chk_inventory_movements_nonzero CHECK (qty_change <> 0),
  CONSTRAINT chk_inventory_movements_after CHECK (balance_after >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_suppliers (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(120) NOT NULL,
  phone       VARCHAR(30)  NULL,
  address     VARCHAR(255) NULL,
  notes       VARCHAR(500) NULL,
  status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_suppliers_name (name),
  KEY idx_inventory_suppliers_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengajuan pembelian. Menambah stok HANYA lewat penerimaan (inventory_receivings).
-- created_by/approved_by = app_users.id Portal; nama disalin agar riwayat tetap terbaca.
CREATE TABLE IF NOT EXISTS inventory_purchases (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id  INT UNSIGNED NOT NULL DEFAULT 1,
  purchase_no         VARCHAR(24)   NOT NULL,
  purchase_date       DATE          NOT NULL,
  supplier_id         INT UNSIGNED  NULL,
  supplier_name       VARCHAR(120)  NULL,
  store_name          VARCHAR(120)  NULL,
  invoice_no          VARCHAR(60)   NULL,
  status              ENUM('draft','submitted','returned','approved','partially_received','received','rejected','cancelled') NOT NULL DEFAULT 'draft',
  subtotal            DECIMAL(15,2) NOT NULL DEFAULT 0,
  extra_cost          DECIMAL(15,2) NOT NULL DEFAULT 0,
  discount            DECIMAL(15,2) NOT NULL DEFAULT 0,
  total               DECIMAL(15,2) NOT NULL DEFAULT 0,
  notes               VARCHAR(1000) NULL,
  review_note         VARCHAR(1000) NULL,
  duplicate_suspect   TINYINT(1)    NOT NULL DEFAULT 0,
  duplicate_confirmed_by INT UNSIGNED NULL,
  receipt_file        VARCHAR(80)   NULL,
  created_by          INT UNSIGNED  NOT NULL,
  created_by_name     VARCHAR(120)  NOT NULL,
  submitted_at        DATETIME      NULL,
  reviewed_by         INT UNSIGNED  NULL,
  reviewed_by_name    VARCHAR(120)  NULL,
  reviewed_at         DATETIME      NULL,
  closed_at           DATETIME      NULL,
  version             INT UNSIGNED  NOT NULL DEFAULT 1,
  request_key         VARCHAR(40)   NULL,
  created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_purchases_no (purchase_no),
  UNIQUE KEY uq_inventory_purchases_request (created_by, request_key),
  KEY idx_inventory_purchases_outlet (outlet_id, status, purchase_date),
  KEY idx_inventory_purchases_status (status, purchase_date),
  KEY idx_inventory_purchases_creator (created_by, status),
  KEY idx_inventory_purchases_invoice (invoice_no, supplier_id),
  KEY idx_inventory_purchases_supplier (supplier_id, purchase_date),
  KEY idx_inventory_purchases_date (purchase_date),
  CONSTRAINT fk_inventory_purchases_supplier FOREIGN KEY (supplier_id) REFERENCES inventory_suppliers (id),
  CONSTRAINT chk_inventory_purchases_money CHECK (subtotal >= 0 AND extra_cost >= 0 AND discount >= 0 AND total >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Baris pembelian. Nama bahan, satuan, faktor konversi, dan harga disalin
-- (snapshot) agar histori tidak berubah ketika master diedit.
CREATE TABLE IF NOT EXISTS inventory_purchase_items (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  purchase_id         INT UNSIGNED  NOT NULL,
  line_no             SMALLINT UNSIGNED NOT NULL,
  item_id             INT UNSIGNED  NOT NULL,
  item_name           VARCHAR(120)  NOT NULL,
  base_unit_code      VARCHAR(16)   NOT NULL,
  unit_label          VARCHAR(40)   NOT NULL,
  unit_ref            VARCHAR(24)   NOT NULL,
  unit_factor         DECIMAL(18,6) NOT NULL,
  qty                 DECIMAL(18,4) NOT NULL,
  qty_base            DECIMAL(18,4) NOT NULL,
  unit_price          DECIMAL(15,2) NOT NULL,
  subtotal            DECIMAL(15,2) NOT NULL,
  qty_received_base   DECIMAL(18,4) NOT NULL DEFAULT 0,
  notes               VARCHAR(255)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_purchase_items_item (purchase_id, item_id),
  KEY idx_inventory_purchase_items_item (item_id),
  CONSTRAINT fk_inventory_purchase_items_purchase FOREIGN KEY (purchase_id) REFERENCES inventory_purchases (id) ON DELETE CASCADE,
  CONSTRAINT fk_inventory_purchase_items_item FOREIGN KEY (item_id) REFERENCES inventory_items (id),
  CONSTRAINT chk_inventory_purchase_items_qty CHECK (qty > 0 AND qty_base > 0 AND unit_price >= 0 AND qty_received_base >= 0 AND qty_received_base <= qty_base)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penerimaan barang (bisa beberapa kali per pembelian: diterima sebagian).
-- idempotency_key mencegah tombol "Terima" yang ditekan dua kali memposting dua kali.
CREATE TABLE IF NOT EXISTS inventory_receivings (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  receiving_no      VARCHAR(24)  NOT NULL,
  purchase_id       INT UNSIGNED NOT NULL,
  idempotency_key   VARCHAR(64)  NOT NULL,
  status            ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
  received_at       DATETIME     NOT NULL,
  notes             VARCHAR(1000) NULL,
  created_by        INT UNSIGNED NOT NULL,
  created_by_name   VARCHAR(120) NOT NULL,
  reversed_at       DATETIME     NULL,
  reversed_by       INT UNSIGNED NULL,
  reversed_by_name  VARCHAR(120) NULL,
  reverse_reason    VARCHAR(255) NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_receivings_no (receiving_no),
  UNIQUE KEY uq_inventory_receivings_idem (idempotency_key),
  KEY idx_inventory_receivings_purchase (purchase_id),
  CONSTRAINT fk_inventory_receivings_purchase FOREIGN KEY (purchase_id) REFERENCES inventory_purchases (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_receiving_items (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  receiving_id        INT UNSIGNED  NOT NULL,
  purchase_item_id    INT UNSIGNED  NOT NULL,
  item_id             INT UNSIGNED  NOT NULL,
  qty_received        DECIMAL(18,4) NOT NULL,
  qty_received_base   DECIMAL(18,4) NOT NULL,
  qty_rejected        DECIMAL(18,4) NOT NULL DEFAULT 0,
  condition_note      VARCHAR(255)  NULL,
  movement_id         BIGINT UNSIGNED NULL,
  reversal_movement_id BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_receiving_items (receiving_id, purchase_item_id),
  KEY idx_inventory_receiving_items_pi (purchase_item_id),
  CONSTRAINT fk_inventory_receiving_items_receiving FOREIGN KEY (receiving_id) REFERENCES inventory_receivings (id),
  CONSTRAINT fk_inventory_receiving_items_pi FOREIGN KEY (purchase_item_id) REFERENCES inventory_purchase_items (id),
  CONSTRAINT fk_inventory_receiving_items_mv FOREIGN KEY (movement_id) REFERENCES inventory_stock_movements (id),
  CONSTRAINT fk_inventory_receiving_items_rmv FOREIGN KEY (reversal_movement_id) REFERENCES inventory_stock_movements (id),
  CONSTRAINT chk_inventory_receiving_items_qty CHECK (qty_received >= 0 AND qty_received_base >= 0 AND qty_rejected >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Riwayat perubahan status pembelian (siapa, kapan, dari → ke, catatan).
CREATE TABLE IF NOT EXISTS inventory_purchase_status_logs (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  purchase_id   INT UNSIGNED  NOT NULL,
  from_status   VARCHAR(24)   NULL,
  to_status     VARCHAR(24)   NOT NULL,
  note          VARCHAR(1000) NULL,
  actor_id      INT UNSIGNED  NOT NULL,
  actor_name    VARCHAR(120)  NOT NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_inventory_psl_purchase (purchase_id, id),
  CONSTRAINT fk_inventory_psl_purchase FOREIGN KEY (purchase_id) REFERENCES inventory_purchases (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- REQUEST ORDER — rencana pemesanan bahan ke supplier SEBELUM membeli.
-- Tidak pernah menambah stok dan bukan pembelian. Saat diproses, pengguna
-- mengisi pembelian aktual (inventory_purchases); purchase_id menautkannya.
-- Jika pembelian itu dibatalkan/ditolak, Request Order kembali berstatus "open".
CREATE TABLE IF NOT EXISTS inventory_request_orders (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id  INT UNSIGNED NOT NULL DEFAULT 1,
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
  KEY idx_inventory_ro_outlet (outlet_id, status, order_date),
  KEY idx_inventory_ro_status (status, order_date),
  KEY idx_inventory_ro_creator (created_by, status),
  CONSTRAINT fk_inventory_ro_supplier FOREIGN KEY (supplier_id) REFERENCES inventory_suppliers (id),
  CONSTRAINT fk_inventory_ro_purchase FOREIGN KEY (purchase_id) REFERENCES inventory_purchases (id) ON DELETE SET NULL,
  CONSTRAINT chk_inventory_ro_money CHECK (est_total >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Baris Request Order: bahan, jumlah, satuan, dan estimasi harga (snapshot).
CREATE TABLE IF NOT EXISTS inventory_request_order_items (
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
  std_price         DECIMAL(15,2) NULL,
  subtotal          DECIMAL(15,2) NOT NULL DEFAULT 0,
  notes             VARCHAR(255)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_roi_item (request_order_id, item_id),
  KEY idx_inventory_roi_item (item_id),
  CONSTRAINT fk_inventory_roi_ro FOREIGN KEY (request_order_id) REFERENCES inventory_request_orders (id) ON DELETE CASCADE,
  CONSTRAINT fk_inventory_roi_item FOREIGN KEY (item_id) REFERENCES inventory_items (id),
  CONSTRAINT chk_inventory_roi_qty CHECK (qty > 0 AND qty_base > 0 AND est_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penyesuaian stok (stock opname, reset stok, rusak, kedaluwarsa, stok awal). Alasan wajib.
-- Reset stok = mengatur ulang stok sesuai hitungan fisik (reason_code 'reset'); riwayat tidak dihapus.
CREATE TABLE IF NOT EXISTS inventory_adjustments (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id  INT UNSIGNED NOT NULL DEFAULT 1,
  adjustment_no     VARCHAR(24)   NOT NULL,
  item_id           INT UNSIGNED  NOT NULL,
  reason_code       ENUM('opening','count','damaged','expired','lost','correction','other','reset') NOT NULL,
  reason            VARCHAR(255)  NOT NULL,
  qty_before        DECIMAL(18,4) NOT NULL,
  qty_change        DECIMAL(18,4) NOT NULL,
  qty_after         DECIMAL(18,4) NOT NULL,
  movement_id       BIGINT UNSIGNED NULL,
  idempotency_key   VARCHAR(64)   NOT NULL,
  created_by        INT UNSIGNED  NOT NULL,
  created_by_name   VARCHAR(120)  NOT NULL,
  created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_adjustments_no (adjustment_no),
  UNIQUE KEY uq_inventory_adjustments_idem (idempotency_key),
  KEY idx_inventory_adjustments_outlet (outlet_id, created_at),
  KEY idx_inventory_adjustments_item (item_id, created_at),
  CONSTRAINT fk_inventory_adjustments_item FOREIGN KEY (item_id) REFERENCES inventory_items (id),
  CONSTRAINT fk_inventory_adjustments_mv FOREIGN KEY (movement_id) REFERENCES inventory_stock_movements (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bahan apa saja yang dapat dipesan dari supplier/pabrik, dengan harga standar per satuan.
CREATE TABLE IF NOT EXISTS inventory_supplier_items (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penomoran dokumen per hari (PB-261105-0001). Aman untuk permintaan bersamaan.
CREATE TABLE IF NOT EXISTS inventory_sequences (
  seq_key     VARCHAR(16) NOT NULL,
  period      CHAR(6)     NOT NULL,
  last_value  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (seq_key, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_settings (
  setting_key    VARCHAR(64)  NOT NULL,
  setting_value  TEXT         NULL,
  updated_by     INT UNSIGNED NULL,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Log audit modul. Tidak pernah berisi token atau rahasia.
CREATE TABLE IF NOT EXISTS inventory_audit_logs (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id     INT UNSIGNED NULL,
  action        VARCHAR(64)  NOT NULL,
  actor_id      INT UNSIGNED NULL,
  actor_name    VARCHAR(120) NULL,
  target_type   VARCHAR(32)  NULL,
  target_id     VARCHAR(64)  NULL,
  target_label  VARCHAR(191) NULL,
  context       TEXT         NULL,
  ip_address    VARCHAR(45)  NULL,
  user_agent    VARCHAR(255) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_inventory_audit_outlet (outlet_id, id),
  KEY idx_inventory_audit_created (created_at),
  KEY idx_inventory_audit_action (action, created_at),
  KEY idx_inventory_audit_target (target_type, target_id),
  KEY idx_inventory_audit_actor (actor_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Data awal
-- ---------------------------------------------------------------------
INSERT IGNORE INTO inventory_units (code, name, dimension, factor, is_system) VALUES
  ('g',   'gram',      'mass',   1,    1),
  ('kg',  'kilogram',  'mass',   1000, 1),
  ('ml',  'mililiter', 'volume', 1,    1),
  ('l',   'liter',     'volume', 1000, 1),
  ('pcs', 'pcs',       'count',  1,    1);

INSERT IGNORE INTO inventory_settings (setting_key, setting_value) VALUES
  ('allow_unregistered_store', 'true'),
  ('auto_receive_on_submit',   'false'),
  ('admin_can_adjust',         'true'),
  ('duplicate_invoice_days',   '90');

INSERT IGNORE INTO inventory_migrations (version, description) VALUES
  ('inv_2026_11_05_001', 'Skema awal Van Damik Inventory & Purchase'),
  ('inv_2026_11_06_001', 'Request Order (rencana pemesanan bahan sebelum pembelian)'),
  ('inv_2026_11_08_001', 'Reset stok (alasan penyesuaian "reset", riwayat tetap utuh)'),
  ('inv_2026_12_21_001', 'Stok dan dokumen per cabang, daftar bahan dan harga standar per supplier');
