-- =====================================================================
-- VAN DAMIK CASHFLOW — skema database
--
-- Dipasang di DATABASE YANG SAMA dengan Portal Login, Inventory & Purchase, dan POS.
-- Semua tabel modul ini berawalan "cashflow_". Tidak ada tabel pengguna (login dari Portal)
-- dan tidak ada salinan data POS/Purchase: Cashflow MEMBACA tabel pos_* dan inventory_*
-- lalu mencatat pergerakan uangnya sendiri di ledger cashflow_entries.
--
-- Cara pasang: aplikasi memasang skema ini sendiri pada permintaan pertama (butuh hak
-- CREATE/ALTER/INDEX/REFERENCES sementara), atau impor file ini lewat phpMyAdmin.
-- AMAN DIJALANKAN ULANG: tabel yang sudah ada tidak ditimpa, data awal tidak digandakan.
-- Kompatibel MariaDB 10.3+ / MySQL 5.7, 8.x. Semua waktu disimpan dalam UTC.
--
-- ATURAN UANG:
--  - Nominal = BIGINT dalam rupiah utuh (tanpa desimal, tanpa floating point).
--  - Saldo akun = saldo awal + jumlah semua baris ledger akun itu sejak tanggal saldo awal.
--    Tidak ada angka saldo yang diubah langsung.
--  - Ledger tidak pernah di-UPDATE/DELETE oleh aplikasi, kecuali kolom status menjadi
--    'reversed' ketika baris koreksinya dibuat (dan Reset Data milik Owner).
--  - source_key UNIK: satu pembayaran POS / setoran / pembayaran pembelian hanya bisa
--    tercatat sekali, walau sinkronisasi berjalan berulang atau bersamaan.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS cashflow_migrations (
  version     VARCHAR(32)  NOT NULL,
  description VARCHAR(255) NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Akun tempat uang disimpan: kas fisik, rekening bank, e-wallet/QRIS.
-- opening_balance = saldo pembuka pada opening_date (bukan pemasukan).
-- Akun yang punya transaksi tidak dapat dihapus, hanya dinonaktifkan.
CREATE TABLE IF NOT EXISTS cashflow_accounts (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id        INT UNSIGNED NOT NULL DEFAULT 1,
  name             VARCHAR(60)  NOT NULL,
  account_type     ENUM('cash','bank','ewallet') NOT NULL DEFAULT 'cash',
  opening_balance  BIGINT       NOT NULL DEFAULT 0,
  opening_date     DATE         NOT NULL,
  note             VARCHAR(255) NULL,
  is_active        TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order       SMALLINT     NOT NULL DEFAULT 0,
  created_by       INT UNSIGNED NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cashflow_accounts_name (name),
  KEY idx_cashflow_accounts_outlet (outlet_id, is_active),
  KEY idx_cashflow_accounts_active (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kategori pemasukan (income) dan pengeluaran (expense).
-- system_key menandai kategori yang dipakai pencatatan otomatis (penjualan POS, pembelian).
-- Kategori yang pernah dipakai tidak dapat dihapus (foreign key), cukup dinonaktifkan.
CREATE TABLE IF NOT EXISTS cashflow_categories (
  id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind        ENUM('income','expense') NOT NULL,
  name        VARCHAR(60)  NOT NULL,
  system_key  VARCHAR(24)  NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order  SMALLINT     NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cashflow_categories_name (kind, name),
  UNIQUE KEY uq_cashflow_categories_system (system_key),
  KEY idx_cashflow_categories_active (kind, is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- LEDGER ARUS KAS — satu baris = satu pergerakan uang pada satu akun.
--   flow      income | expense | transfer (perpindahan antar-akun, tidak dihitung pemasukan/pengeluaran)
--   direction in (saldo akun bertambah) | out (saldo akun berkurang)
--   source    manual | pos | purchase | stock (laporan bahan rusak)
--   is_noncash   1 = kerugian tanpa uang keluar (Food Waste): tidak mengurangi saldo maupun total uang keluar
--   business_date  tanggal operasional cabang; hari baru dimulai pada jam pergantian cabang (bawaan 02.00)
--   source_type  manual_income, manual_expense, transfer, pos_sale, pos_void, pos_cash_in,
--                pos_expense, pos_deposit, purchase_payment, purchase_refund, food_waste, reversal
--   source_key   kunci idempotensi unik, mis. "pos_payment:812", "pos_void:812",
--                "pos_cash:55:out", "purchase_payment:<kunci tombol>", "reversal:991"
--   pair_entry_id   sisi lain dari transfer (keluar ↔ masuk)
--   reverses_entry_id  baris yang dikoreksi oleh baris ini (koreksi/void/refund)
-- entry_at = saat uang benar-benar berpindah (UTC); created_at = saat dicatat.
CREATE TABLE IF NOT EXISTS cashflow_entries (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id          INT UNSIGNED  NOT NULL DEFAULT 1,
  business_date      DATE          NOT NULL,
  entry_no           VARCHAR(24)   NOT NULL,
  entry_at           DATETIME      NOT NULL,
  flow               ENUM('income','expense','transfer') NOT NULL,
  direction          ENUM('in','out') NOT NULL,
  account_id         INT UNSIGNED  NOT NULL,
  amount             BIGINT UNSIGNED NOT NULL,
  is_noncash         TINYINT(1)    NOT NULL DEFAULT 0,
  category_id        SMALLINT UNSIGNED NULL,
  category_name      VARCHAR(60)   NULL,
  description        VARCHAR(255)  NULL,
  reference          VARCHAR(100)  NULL,
  source             ENUM('manual','pos','purchase','stock') NOT NULL,
  source_type        VARCHAR(24)   NOT NULL,
  source_id          BIGINT UNSIGNED NULL,
  source_ref         VARCHAR(64)   NULL,
  source_key         VARCHAR(120)  NOT NULL,
  pair_entry_id      BIGINT UNSIGNED NULL,
  status             ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
  reverses_entry_id  BIGINT UNSIGNED NULL,
  reason             VARCHAR(255)  NULL,
  created_by         INT UNSIGNED  NULL,
  created_by_name    VARCHAR(120)  NULL,
  created_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cashflow_entries_no (entry_no),
  UNIQUE KEY uq_cashflow_entries_source_key (source_key),
  KEY idx_cashflow_entries_outlet (outlet_id, business_date, flow),
  KEY idx_cashflow_entries_at (entry_at, id),
  KEY idx_cashflow_entries_account (account_id, entry_at, id),
  KEY idx_cashflow_entries_category (category_id, entry_at),
  KEY idx_cashflow_entries_source (source, source_id),
  KEY idx_cashflow_entries_source_type (source_type, source_id),
  KEY idx_cashflow_entries_flow (flow, entry_at),
  KEY idx_cashflow_entries_reverses (reverses_entry_id),
  KEY idx_cashflow_entries_pair (pair_entry_id),
  CONSTRAINT fk_cashflow_entries_account FOREIGN KEY (account_id) REFERENCES cashflow_accounts (id),
  CONSTRAINT fk_cashflow_entries_category FOREIGN KEY (category_id) REFERENCES cashflow_categories (id),
  CONSTRAINT fk_cashflow_entries_reverses FOREIGN KEY (reverses_entry_id) REFERENCES cashflow_entries (id),
  CONSTRAINT chk_cashflow_entries_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cashflow_settings (
  setting_key    VARCHAR(64)  NOT NULL,
  setting_value  TEXT         NULL,
  updated_by     INT UNSIGNED NULL,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Log audit modul. Tidak pernah berisi token atau rahasia.
CREATE TABLE IF NOT EXISTS cashflow_audit_logs (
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
  KEY idx_cashflow_audit_outlet (outlet_id, id),
  KEY idx_cashflow_audit_created (created_at),
  KEY idx_cashflow_audit_action (action, created_at),
  KEY idx_cashflow_audit_target (target_type, target_id),
  KEY idx_cashflow_audit_actor (actor_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penomoran per hari (CF-261116-0001). Aman untuk permintaan bersamaan.
CREATE TABLE IF NOT EXISTS cashflow_sequences (
  seq_key     VARCHAR(16) NOT NULL,
  period      CHAR(6)     NOT NULL,
  last_value  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (seq_key, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Data awal (Owner dapat mengganti nama, saldo awal, dan tanggalnya).
-- Tanggal awal = hari pemasangan menurut WITA (UTC+8, zona waktu usaha).
-- ---------------------------------------------------------------------
-- Satu saldo kas untuk seluruh usaha (tunai, bank, dan e-wallet digabung).
INSERT IGNORE INTO cashflow_accounts (name, account_type, opening_balance, opening_date, sort_order, note) VALUES
  ('Saldo Kas', 'cash', 0, DATE(UTC_TIMESTAMP() + INTERVAL 8 HOUR), 10, 'Satu saldo untuk semua uang usaha.');

INSERT IGNORE INTO cashflow_categories (kind, name, system_key, sort_order) VALUES
  ('income',  'Penjualan POS',          'pos_sales', 10),
  ('income',  'Tambahan modal',         NULL,        20),
  ('income',  'Pemasukan lainnya',      NULL,        30),
  ('expense', 'Pembelian bahan baku',   'purchase',  10),
  ('expense', 'Food Waste',             'food_waste', 15),
  ('expense', 'Kebutuhan operasional',  NULL,        20),
  ('expense', 'Gaji karyawan',          NULL,        30),
  ('expense', 'Listrik dan air',        NULL,        40),
  ('expense', 'Transportasi',           NULL,        50),
  ('expense', 'Perawatan peralatan',    NULL,        60),
  ('expense', 'Pengeluaran lainnya',    NULL,        70);

-- opening_date pada cashflow_accounts = tanggal mulai pencatatan otomatis cabang itu. Cabang baru mendapat
-- barisnya sendiri secara otomatis.
INSERT IGNORE INTO cashflow_migrations (version, description) VALUES
  ('cf_2026_11_16_001', 'Skema awal Van Damik Cashflow (akun, kategori, ledger arus kas)'),
  ('cf_2026_12_20_001', 'Satu saldo kas: semua akun digabung'),
  ('cf_2026_12_21_001', 'Saldo per cabang, tanggal operasional, dan Food Waste dari laporan bahan rusak');
