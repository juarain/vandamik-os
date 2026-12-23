-- =====================================================================
-- VAN DAMIK INVENTORY & PURCHASE — PEMUTAKHIRAN 2026-11-08 (Reset Stok)
--
-- Hanya untuk database yang SUDAH berjalan dengan versi sebelumnya. Biasanya tidak perlu:
-- aplikasi memutakhirkan sendiri bila user database-nya boleh ALTER, atau jalankan
-- `php cli/migrate.php`. Jika tidak, impor file ini lewat phpMyAdmin (login cPanel) →
-- pilih database → Import. AMAN DIULANG dan TIDAK menghapus data apa pun: hanya menambah
-- pilihan alasan "reset" pada catatan penyesuaian stok.
-- Jalankan SETELAH upgrade-2026-11-06.sql (bila belum).
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE inventory_adjustments MODIFY COLUMN reason_code ENUM('opening','count','damaged','expired','lost','correction','other','reset') NOT NULL;

INSERT IGNORE INTO inventory_migrations (version, description)
VALUES ('inv_2026_11_08_001', 'Reset stok (alasan penyesuaian "reset", riwayat tetap utuh)');
