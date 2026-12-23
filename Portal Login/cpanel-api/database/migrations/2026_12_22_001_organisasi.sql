-- =====================================================================
-- Nama usaha (organisasi) dipisah dari nama cabang.
-- Jalankan SEKALI pada database yang sudah terpasang. Instalasi baru tidak membutuhkan file ini.
-- Tidak ada data yang dihapus dan nomor cabang (id) tidak berubah, jadi pengguna, laporan, dan
-- transaksi tetap terhubung. Hanya nama yang memuat nama usaha yang dirapikan:
--   "Wr Van Damik - Buduk" menjadi "Outlet - Buduk". Nama lamanya tercatat di audit_logs.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS organizations (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(80)  NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO organizations (id, name) VALUES (1, 'Warung Van Damik');

ALTER TABLE outlets
  ADD COLUMN organization_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id,
  ADD KEY idx_outlets_organization (organization_id),
  ADD CONSTRAINT fk_outlets_organization FOREIGN KEY (organization_id) REFERENCES organizations (id);

-- Nama lama dicatat dulu, baru diganti.
INSERT INTO audit_logs (action, actor_label, target_type, target_id, target_label, context)
SELECT 'outlet.updated', 'Pembaruan sistem', 'outlet', o.id, o.name,
       JSON_OBJECT('name', JSON_OBJECT('from', o.name, 'to', o.clean), 'alasan', 'Nama usaha dipisah dari nama cabang')
FROM (
  SELECT id, name, CASE WHEN rest = '' THEN 'Outlet - Utama' WHEN rest REGEXP '^(outlet|cabang)' THEN rest ELSE CONCAT('Outlet - ', rest) END AS clean
  FROM (SELECT id, name, TRIM(REGEXP_REPLACE(name, '^((warung|wrg|wr)[.]?)?[ ]*van[ ]+damik[ ]*(-|–|:|,|/)*[ ]*', '')) AS rest
        FROM outlets WHERE name REGEXP '^((warung|wrg|wr)[.]?)?[ ]*van[ ]+damik') r
) o;

UPDATE IGNORE outlets o
JOIN (
  SELECT id, CASE WHEN rest = '' THEN 'Outlet - Utama' WHEN rest REGEXP '^(outlet|cabang)' THEN rest ELSE CONCAT('Outlet - ', rest) END AS clean
  FROM (SELECT id, TRIM(REGEXP_REPLACE(name, '^((warung|wrg|wr)[.]?)?[ ]*van[ ]+damik[ ]*(-|–|:|,|/)*[ ]*', '')) AS rest
        FROM outlets WHERE name REGEXP '^((warung|wrg|wr)[.]?)?[ ]*van[ ]+damik') r
) n ON n.id = o.id
SET o.name = n.clean;

INSERT IGNORE INTO schema_migrations (version, description)
VALUES ('2026_12_22_001', 'Nama usaha dipisah dari nama cabang');
