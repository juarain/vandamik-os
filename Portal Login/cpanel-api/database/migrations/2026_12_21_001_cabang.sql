-- =====================================================================
-- Beberapa cabang (outlet) + penghapusan pengguna dengan riwayat tetap utuh.
-- Jalankan SEKALI pada database yang sudah terpasang. Instalasi baru tidak membutuhkan file ini.
-- Tidak ada data yang dihapus: cabang pertama (id 1) dibuat dan semua pengguna ditempatkan di sana.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE app_users ADD COLUMN deleted_at DATETIME NULL AFTER deactivated_at;

-- Cabang (outlet). Setiap data operasional di semua aplikasi menunjuk ke salah satu baris di sini.
CREATE TABLE IF NOT EXISTS outlets (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name                VARCHAR(80)  NOT NULL,
  phone               VARCHAR(32)  NULL,
  location_text       VARCHAR(600) NULL,
  location_kind       ENUM('address','maps_link') NULL,
  timezone            VARCHAR(40)  NOT NULL DEFAULT 'Asia/Makassar',
  open_time           TIME         NULL,
  close_time          TIME         NULL,
  closing_start_time  TIME         NULL,
  day_cutoff          TIME         NOT NULL DEFAULT '02:00:00',
  status              ENUM('active','inactive') NOT NULL DEFAULT 'active',
  sort_order          SMALLINT     NOT NULL DEFAULT 0,
  created_by          INT UNSIGNED NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_outlets_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cabang tempat seorang pengguna boleh bekerja. Owner selalu boleh semua cabang.
CREATE TABLE IF NOT EXISTS user_outlets (
  user_id    INT UNSIGNED NOT NULL,
  outlet_id  INT UNSIGNED NOT NULL,
  granted_by INT UNSIGNED NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, outlet_id),
  KEY idx_user_outlets_outlet (outlet_id),
  CONSTRAINT fk_user_outlets_user FOREIGN KEY (user_id) REFERENCES app_users (id) ON DELETE CASCADE,
  CONSTRAINT fk_user_outlets_outlet FOREIGN KEY (outlet_id) REFERENCES outlets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cabang pertama (selalu id 1): semua data lama menjadi milik cabang ini.
INSERT IGNORE INTO outlets (id, name, sort_order) VALUES (1, 'Van Damik', 10);

INSERT IGNORE INTO user_outlets (user_id, outlet_id) SELECT id, 1 FROM app_users;

INSERT IGNORE INTO schema_migrations (version, description)
VALUES ('2026_12_21_001', 'Beberapa cabang dan penghapusan pengguna');
