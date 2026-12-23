-- =====================================================================
-- VAN DAMIK POS — PEMUTAKHIRAN 2026-11-06 (jenis pesanan, metode pembayaran sendiri)
--
-- Hanya untuk database yang SUDAH berjalan dengan versi sebelumnya.
-- Biasanya tidak perlu: aplikasi memutakhirkan sendiri bila user database-nya
-- boleh ALTER, atau jalankan `php cli/migrate.php`. Jika tidak, impor file ini
-- lewat phpMyAdmin (login cPanel) → pilih database → Import. Aman diulang.
-- Sintaks "IF NOT EXISTS" untuk kolom/indeks: MariaDB 10.0.2+ (server Van Damik:
-- MariaDB 11.4). Untuk MySQL gunakan `php cli/migrate.php`.
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE pos_transactions ADD COLUMN IF NOT EXISTS order_type ENUM('dine_in','take_away','online') NULL AFTER channel;
ALTER TABLE pos_transactions ADD INDEX IF NOT EXISTS idx_pos_txn_order_type (order_type, paid_at);

INSERT IGNORE INTO pos_migrations (version, description)
VALUES ('pos_2026_11_06_001', 'Jenis pesanan (Dine In / Take Away / Online Order) dan metode pembayaran buatan sendiri');
