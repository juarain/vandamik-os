-- =====================================================================
-- VAN DAMIK STOCK INPUT — tabel modul (awalan stockin_)
-- 1) Cek barang datang: karyawan mencocokkan barang dengan pesanan.
-- 2) Hitung stok: karyawan menghitung stok fisik, dengan foto.
-- 3) Lapor stok: habis, hampir habis, rusak.
--
-- Database SAMA dengan Portal Login, Inventory & Purchase, POS, dan Karyawan.
-- Stok TIDAK disimpan di sini. Stok hanya berubah setelah Admin menyetujui:
--   - barang datang  → penerimaan barang resmi di Inventory (inventory_receivings)
--   - hitung stok    → penyesuaian resmi (inventory_adjustments + inventory_stock_movements)
-- Aturannya: Inventory-Purchase/docs/KONTRAK-STOK.md.
--
-- Aman diimpor ulang: hanya CREATE TABLE IF NOT EXISTS dan INSERT IGNORE.
-- Semua waktu disimpan UTC (DATETIME). business_date = tanggal lokal usaha.
-- =====================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS stockin_migrations (
  version     VARCHAR(32)  NOT NULL,
  description VARCHAR(255) NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stockin_settings (
  setting_key   VARCHAR(64)  NOT NULL,
  setting_value TEXT         NOT NULL,
  updated_by    INT UNSIGNED NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stockin_sequences (
  seq_key     VARCHAR(16)  NOT NULL,
  period      CHAR(6)      NOT NULL,
  last_value  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (seq_key, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Semua foto. File disimpan di storage/uploads/stock (di luar folder publik) dan hanya
-- bisa dibuka lewat API oleh pengguna yang punya akses ke aplikasi ini.
CREATE TABLE IF NOT EXISTS stockin_photos (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id         INT UNSIGNED NOT NULL DEFAULT 1,
  owner_type       VARCHAR(24)  NOT NULL,
  owner_id         BIGINT UNSIGNED NOT NULL,
  file_name        VARCHAR(40)  NOT NULL,
  size_bytes       INT UNSIGNED NOT NULL DEFAULT 0,
  is_live          TINYINT(1)   NULL,
  upload_key       VARCHAR(40)  NULL,
  uploaded_by      INT UNSIGNED NOT NULL,
  uploaded_by_name VARCHAR(120) NOT NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at       DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stockin_photos_file (file_name),
  UNIQUE KEY uq_stockin_photos_key (uploaded_by, upload_key),
  KEY idx_stockin_photos_owner (owner_type, owner_id, deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ hitung stok
-- Bahan apa yang dihitung karyawan, dan pada hari apa (1 = Senin … 7 = Minggu).
CREATE TABLE IF NOT EXISTS stockin_check_items (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id         INT UNSIGNED NOT NULL DEFAULT 1,
  inventory_item_id INT UNSIGNED NOT NULL,
  weekdays          VARCHAR(7)   NOT NULL DEFAULT '1234567',
  photo_required    TINYINT(1)   NOT NULL DEFAULT 0,
  example_photo_id  BIGINT UNSIGNED NULL,
  instructions      VARCHAR(500) NULL,
  sort_order        SMALLINT     NOT NULL DEFAULT 0,
  is_active         TINYINT(1)   NOT NULL DEFAULT 1,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stockin_check_items_outlet (outlet_id, inventory_item_id),
  KEY idx_stockin_check_items_item (inventory_item_id),
  CONSTRAINT fk_stockin_check_items_item FOREIGN KEY (inventory_item_id) REFERENCES inventory_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satu hitungan stok per cabang per tanggal kerja.
CREATE TABLE IF NOT EXISTS stockin_counts (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id         INT UNSIGNED NOT NULL DEFAULT 1,
  count_no           VARCHAR(24)  NOT NULL,
  business_date      DATE         NOT NULL,
  status             ENUM('draft','submitted','approved','rejected') NOT NULL DEFAULT 'draft',
  created_by         INT UNSIGNED NOT NULL,
  created_by_name    VARCHAR(120) NOT NULL,
  submitted_by       INT UNSIGNED NULL,
  submitted_by_name  VARCHAR(120) NULL,
  submitted_at       DATETIME     NULL,
  note               VARCHAR(1000) NULL,
  reviewed_by        INT UNSIGNED NULL,
  reviewed_by_name   VARCHAR(120) NULL,
  reviewed_at        DATETIME     NULL,
  review_note        VARCHAR(1000) NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stockin_counts_no (count_no),
  UNIQUE KEY uq_stockin_counts_outlet_day (outlet_id, business_date),
  KEY idx_stockin_counts_status (status, business_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stockin_count_lines (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  count_id          BIGINT UNSIGNED NOT NULL,
  inventory_item_id INT UNSIGNED NOT NULL,
  item_name         VARCHAR(120) NOT NULL,
  unit_code         VARCHAR(16)  NOT NULL,
  photo_required    TINYINT(1)   NOT NULL DEFAULT 0,
  instructions      VARCHAR(500) NULL,
  example_photo_id  BIGINT UNSIGNED NULL,
  sort_order        SMALLINT     NOT NULL DEFAULT 0,
  system_qty        DECIMAL(18,4) NULL,
  physical_qty      DECIMAL(18,4) NULL,
  difference        DECIMAL(18,4) NULL,
  item_condition    ENUM('ok','damaged','empty') NOT NULL DEFAULT 'ok',
  note              VARCHAR(500) NULL,
  counted_by        INT UNSIGNED NULL,
  counted_by_name   VARCHAR(120) NULL,
  counted_at        DATETIME     NULL,
  decision          ENUM('pending','adjusted','ignored') NOT NULL DEFAULT 'pending',
  adjustment_id     INT UNSIGNED NULL,
  adjusted_qty      DECIMAL(18,4) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stockin_count_lines (count_id, inventory_item_id),
  CONSTRAINT fk_stockin_count_lines_count FOREIGN KEY (count_id) REFERENCES stockin_counts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ barang datang
-- Satu pengecekan = satu kedatangan barang dari satu pesanan (pembelian atau request order).
-- open_key terisi selama pengecekan belum selesai: dua orang tidak bisa mengecek pesanan yang sama
-- dalam dua dokumen berbeda.
CREATE TABLE IF NOT EXISTS stockin_deliveries (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id         INT UNSIGNED NOT NULL DEFAULT 1,
  delivery_no        VARCHAR(24)  NOT NULL,
  source_type        ENUM('purchase','request_order') NOT NULL,
  source_id          INT UNSIGNED NOT NULL,
  source_no          VARCHAR(24)  NOT NULL,
  supplier_name      VARCHAR(120) NULL,
  business_date      DATE         NOT NULL,
  status             ENUM('draft','submitted','approved','rejected','cancelled') NOT NULL DEFAULT 'draft',
  open_key           VARCHAR(40)  NULL,
  round              SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  extra_items        VARCHAR(500) NULL,
  note               VARCHAR(1000) NULL,
  created_by         INT UNSIGNED NOT NULL,
  created_by_name    VARCHAR(120) NOT NULL,
  submitted_by       INT UNSIGNED NULL,
  submitted_by_name  VARCHAR(120) NULL,
  submitted_at       DATETIME     NULL,
  reviewed_by        INT UNSIGNED NULL,
  reviewed_by_name   VARCHAR(120) NULL,
  reviewed_at        DATETIME     NULL,
  review_note        VARCHAR(1000) NULL,
  stock_result       ENUM('received','already','none') NULL,
  purchase_id        INT UNSIGNED NULL,
  receiving_id       INT UNSIGNED NULL,
  receiving_no       VARCHAR(24)  NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stockin_deliveries_no (delivery_no),
  UNIQUE KEY uq_stockin_deliveries_open (open_key),
  KEY idx_stockin_deliveries_outlet (outlet_id, status, id),
  KEY idx_stockin_deliveries_status (status, id),
  KEY idx_stockin_deliveries_source (source_type, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jumlah dalam satuan pesanan (unit_label), mis. 5 dus. result: pending = belum dicek.
CREATE TABLE IF NOT EXISTS stockin_delivery_lines (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  delivery_id       BIGINT UNSIGNED NOT NULL,
  inventory_item_id INT UNSIGNED NOT NULL,
  item_name         VARCHAR(120) NOT NULL,
  unit_label        VARCHAR(40)  NOT NULL,
  unit_factor       DECIMAL(18,6) NOT NULL,
  sort_order        SMALLINT     NOT NULL DEFAULT 0,
  ordered_qty       DECIMAL(18,4) NOT NULL,
  result            ENUM('pending','ok','short','missing','damaged','more') NOT NULL DEFAULT 'pending',
  received_qty      DECIMAL(18,4) NULL,
  rejected_qty      DECIMAL(18,4) NOT NULL DEFAULT 0,
  note              VARCHAR(255) NULL,
  checked_by        INT UNSIGNED NULL,
  checked_by_name   VARCHAR(120) NULL,
  checked_at        DATETIME     NULL,
  posted_qty        DECIMAL(18,4) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stockin_delivery_lines (delivery_id, inventory_item_id),
  CONSTRAINT fk_stockin_delivery_lines_delivery FOREIGN KEY (delivery_id) REFERENCES stockin_deliveries (id) ON DELETE CASCADE,
  CONSTRAINT chk_stockin_delivery_lines_qty CHECK (ordered_qty >= 0 AND rejected_qty >= 0 AND (received_qty IS NULL OR received_qty >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ lapor stok cepat
-- kind = damaged juga menjadi pencatatan Food Waste di Cashflow (kunci food_waste:<id>:<rev>):
--   rev 0 = laporan lama, tidak dicatat · rev naik setiap koreksi · waste_value NULL = harga belum diketahui.
CREATE TABLE IF NOT EXISTS stockin_reports (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id         INT UNSIGNED NOT NULL DEFAULT 1,
  business_date     DATE         NOT NULL,
  report_no         VARCHAR(24)  NOT NULL,
  kind              ENUM('empty','low','damaged','other') NOT NULL,
  inventory_item_id INT UNSIGNED NULL,
  item_name         VARCHAR(120) NOT NULL,
  unit_code         VARCHAR(16)  NULL,
  qty               DECIMAL(18,4) NULL,
  unit_cost         DECIMAL(18,6) NULL,
  cost_source       VARCHAR(16) NULL,
  waste_value       BIGINT UNSIGNED NULL,
  rev               SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  cost_by_name      VARCHAR(120) NULL,
  cost_at           DATETIME NULL,
  note              VARCHAR(500) NULL,
  status            ENUM('open','done','cancelled') NOT NULL DEFAULT 'open',
  request_key       VARCHAR(64)  NOT NULL,
  created_by        INT UNSIGNED NOT NULL,
  created_by_name   VARCHAR(120) NOT NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  done_by_name      VARCHAR(120) NULL,
  done_at           DATETIME     NULL,
  done_note         VARCHAR(500) NULL,
  corrected_by_name VARCHAR(120) NULL,
  corrected_at      DATETIME NULL,
  correct_reason    VARCHAR(255) NULL,
  cancelled_by_name VARCHAR(120) NULL,
  cancelled_at      DATETIME NULL,
  cancel_reason     VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stockin_reports_no (report_no),
  UNIQUE KEY uq_stockin_reports_key (request_key),
  KEY idx_stockin_reports_outlet (outlet_id, business_date),
  KEY idx_stockin_reports_waste (kind, status, waste_value),
  KEY idx_stockin_reports_status (status, id),
  KEY idx_stockin_reports_creator (created_by, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stockin_audit_logs (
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
  KEY idx_stockin_audit_outlet (outlet_id, id),
  KEY idx_stockin_audit_created (created_at),
  KEY idx_stockin_audit_target (target_type, target_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO stockin_settings (setting_key, setting_value) VALUES
  ('count_requires_attendance', 'true'),
  ('delivery_photo_required', 'true'),
  ('problem_photo_required', 'true'),
  ('photo_max_mb', '8');

INSERT IGNORE INTO stockin_migrations (version, description) VALUES
  ('stockin_2026_12_20_001', 'Skema awal: hitung stok, cek barang datang, lapor stok'),
  ('stockin_2026_12_21_001', 'Data per cabang, nilai barang rusak (Food Waste), koreksi dan pembatalan laporan'),
  ('stockin_2026_12_22_001', 'Foto terkirim satu kali walau dikirim ulang, dan bisa dikirim sebelum laporannya');
