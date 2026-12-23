-- =====================================================================
-- VAN DAMIK POS — PEMUTAKHIRAN 2026-11-08
--   * Kategori pemasukan/pengeluaran kas shift (dikelola Owner/Admin)
--   * Tanggal transaksi manual (kolom entered_at = waktu input sebenarnya)
--
-- Hanya untuk database yang SUDAH berjalan dengan versi sebelumnya. Biasanya tidak perlu:
-- aplikasi memutakhirkan sendiri bila user database-nya boleh ALTER/CREATE/INDEX/REFERENCES,
-- atau jalankan `php cli/migrate.php`. Jika tidak, impor file ini lewat phpMyAdmin
-- (login cPanel) → pilih database → Import. AMAN DIULANG dan TIDAK menghapus data apa pun.
-- Sintaks "IF NOT EXISTS" untuk kolom/indeks/constraint: MariaDB 10.0.2+ (server Van Damik:
-- MariaDB 11.4). Untuk MySQL gunakan `php cli/migrate.php`.
-- Jalankan SETELAH upgrade-2026-11-06.sql (bila belum).
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS pos_cash_categories (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO pos_cash_categories (kind, name, sort_order) VALUES
  ('income',  'Tambahan modal',        10),
  ('income',  'Pemasukan lainnya',     20),
  ('expense', 'Biaya kurir',           10),
  ('expense', 'Kebutuhan operasional', 20),
  ('expense', 'Pengeluaran lainnya',   30);

ALTER TABLE pos_shift_cash_entries ADD COLUMN IF NOT EXISTS category_id SMALLINT UNSIGNED NULL AFTER entry_type;
ALTER TABLE pos_shift_cash_entries ADD COLUMN IF NOT EXISTS category_name VARCHAR(60) NULL AFTER category_id;
ALTER TABLE pos_shift_cash_entries MODIFY COLUMN note VARCHAR(255) NULL;
ALTER TABLE pos_shift_cash_entries ADD INDEX IF NOT EXISTS idx_pos_sce_category (category_id);
ALTER TABLE pos_shift_cash_entries ADD INDEX IF NOT EXISTS idx_pos_sce_created (created_at);
ALTER TABLE pos_shift_cash_entries ADD CONSTRAINT fk_pos_sce_category FOREIGN KEY IF NOT EXISTS (category_id) REFERENCES pos_cash_categories (id);
ALTER TABLE pos_transactions ADD COLUMN IF NOT EXISTS entered_at DATETIME NULL AFTER paid_at;

INSERT IGNORE INTO pos_migrations (version, description)
VALUES ('pos_2026_11_08_001', 'Kategori kas masuk/keluar shift, tanggal transaksi manual');
