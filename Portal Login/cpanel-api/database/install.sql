-- =====================================================================
-- VAN DAMIK OS — Instalasi database (skema + data awal)
--
-- Cara pakai (cPanel): phpMyAdmin → pilih database → tab "Import" →
-- pilih file ini → klik "Import". Aman dijalankan ulang: tabel yang
-- sudah ada tidak ditimpa dan data awal tidak digandakan.
--
-- Kompatibel: MySQL 5.7 / 8.x dan MariaDB 10.3 ke atas.
-- Semua waktu disimpan dalam UTC; tampilan zona waktu diatur di portal.
-- Login dikelola sendiri: password hanya disimpan sebagai hash (Argon2id/bcrypt);
-- token sesi dan link sekali pakai hanya disimpan sebagai hash SHA-256.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Catatan versi skema (untuk pembaruan di masa depan).
CREATE TABLE IF NOT EXISTS schema_migrations (
  version     VARCHAR(32)  NOT NULL,
  description VARCHAR(255) NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Role (jabatan sistem) beserta kemampuannya.
-- hierarchy_level: makin tinggi makin berkuasa. Pengguna hanya bisa
-- mengelola pengguna dengan level di bawahnya (kecuali Owner).
CREATE TABLE IF NOT EXISTS roles (
  id                 SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  role_key           VARCHAR(32)  NOT NULL,
  name               VARCHAR(64)  NOT NULL,
  description        VARCHAR(255) NULL,
  hierarchy_level    SMALLINT UNSIGNED NOT NULL,
  full_access        TINYINT(1)   NOT NULL DEFAULT 0,
  can_manage_users   TINYINT(1)   NOT NULL DEFAULT 0,
  can_manage_modules TINYINT(1)   NOT NULL DEFAULT 0,
  can_manage_roles   TINYINT(1)   NOT NULL DEFAULT 0,
  is_system          TINYINT(1)   NOT NULL DEFAULT 0,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_roles_key (role_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Akun pengguna. password_hash kosong selama undangan belum diaktifkan.
CREATE TABLE IF NOT EXISTS app_users (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email               VARCHAR(191) NOT NULL,
  full_name           VARCHAR(120) NOT NULL,
  job_title           VARCHAR(80)  NULL,
  role_id             SMALLINT UNSIGNED NOT NULL,
  status              ENUM('invited','active','inactive') NOT NULL DEFAULT 'invited',
  password_hash       VARCHAR(255) NULL,
  password_changed_at DATETIME     NULL,
  failed_logins       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until        DATETIME     NULL,
  avatar_url          VARCHAR(500) NULL,
  invited_by          INT UNSIGNED NULL,
  activated_at        DATETIME     NULL,
  deactivated_at      DATETIME     NULL,
  deleted_at          DATETIME     NULL,
  last_login_at       DATETIME     NULL,
  last_seen_at        DATETIME     NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_app_users_email (email),
  KEY idx_app_users_role (role_id),
  KEY idx_app_users_status (status),
  KEY idx_app_users_name (full_name),
  CONSTRAINT fk_app_users_role FOREIGN KEY (role_id) REFERENCES roles (id) ON UPDATE CASCADE,
  CONSTRAINT fk_app_users_invited_by FOREIGN KEY (invited_by) REFERENCES app_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sesi login (satu baris per perangkat). Cookie berisi token aslinya; di sini hanya hash-nya.
CREATE TABLE IF NOT EXISTS auth_sessions (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id        INT UNSIGNED  NOT NULL,
  token_hash     CHAR(64)      NOT NULL,
  ip_address     VARCHAR(45)   NULL,
  user_agent     VARCHAR(255)  NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at     DATETIME      NOT NULL,
  revoked_at     DATETIME      NULL,
  revoke_reason  VARCHAR(32)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_auth_sessions_token (token_hash),
  KEY idx_auth_sessions_user (user_id, revoked_at),
  KEY idx_auth_sessions_expires (expires_at),
  CONSTRAINT fk_auth_sessions_user FOREIGN KEY (user_id) REFERENCES app_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Link sekali pakai: aktivasi undangan, reset password, penyiapan Owner pertama (user_id kosong).
CREATE TABLE IF NOT EXISTS auth_tokens (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NULL,
  purpose     ENUM('activation','password_reset','owner_setup') NOT NULL,
  token_hash  CHAR(64)     NOT NULL,
  expires_at  DATETIME     NOT NULL,
  used_at     DATETIME     NULL,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_auth_tokens_hash (token_hash),
  KEY idx_auth_tokens_user (user_id, purpose),
  CONSTRAINT fk_auth_tokens_user FOREIGN KEY (user_id) REFERENCES app_users (id) ON DELETE CASCADE,
  CONSTRAINT fk_auth_tokens_created_by FOREIGN KEY (created_by) REFERENCES app_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daftar aplikasi/modul yang tampil di dashboard.
-- Modul baru cukup ditambahkan sebagai baris baru — portal tidak perlu dibangun ulang.
CREATE TABLE IF NOT EXISTS modules (
  id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  module_key  VARCHAR(32)  NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  description VARCHAR(255) NOT NULL DEFAULT '',
  icon        VARCHAR(32)  NOT NULL DEFAULT 'app',
  url         VARCHAR(500) NULL,
  status      ENUM('active','coming_soon','unavailable') NOT NULL DEFAULT 'coming_soon',
  sort_order  SMALLINT     NOT NULL DEFAULT 0,
  is_system   TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_modules_key (module_key),
  KEY idx_modules_sort (sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hak akses per pengguna per modul. Ada baris = boleh akses; tidak ada = ditolak.
-- Owner (role full_access) selalu boleh akses tanpa perlu baris di sini.
CREATE TABLE IF NOT EXISTS user_module_permissions (
  user_id    INT UNSIGNED      NOT NULL,
  module_id  SMALLINT UNSIGNED NOT NULL,
  granted_by INT UNSIGNED      NULL,
  created_at DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, module_id),
  KEY idx_ump_module (module_id),
  KEY idx_ump_granted_by (granted_by),
  CONSTRAINT fk_ump_user FOREIGN KEY (user_id) REFERENCES app_users (id) ON DELETE CASCADE,
  CONSTRAINT fk_ump_module FOREIGN KEY (module_id) REFERENCES modules (id) ON DELETE CASCADE,
  CONSTRAINT fk_ump_granted_by FOREIGN KEY (granted_by) REFERENCES app_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengaturan tambahan per modul (mis. buka di tab baru, catatan di kartu).
-- setting_value disimpan sebagai JSON.
-- Nama usaha. Nama lengkap cabang = nama usaha + nama cabang.
CREATE TABLE IF NOT EXISTS organizations (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(80)  NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO organizations (id, name) VALUES (1, 'Warung Van Damik');

-- Cabang (outlet). Setiap data operasional di semua aplikasi menunjuk ke salah satu baris di sini.
CREATE TABLE IF NOT EXISTS outlets (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  organization_id     INT UNSIGNED NOT NULL DEFAULT 1,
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
  UNIQUE KEY uq_outlets_name (name),
  KEY idx_outlets_organization (organization_id),
  CONSTRAINT fk_outlets_organization FOREIGN KEY (organization_id) REFERENCES organizations (id)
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
INSERT IGNORE INTO outlets (id, name, sort_order) VALUES (1, 'Outlet - Utama', 10);

CREATE TABLE IF NOT EXISTS module_settings (
  id            INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  module_id     SMALLINT UNSIGNED NOT NULL,
  setting_key   VARCHAR(64)       NOT NULL,
  setting_value TEXT              NULL,
  updated_by    INT UNSIGNED      NULL,
  created_at    DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_module_settings (module_id, setting_key),
  KEY idx_ms_updated_by (updated_by),
  CONSTRAINT fk_ms_module FOREIGN KEY (module_id) REFERENCES modules (id) ON DELETE CASCADE,
  CONSTRAINT fk_ms_updated_by FOREIGN KEY (updated_by) REFERENCES app_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catatan aktivitas penting. Tidak pernah berisi password, token, atau secret.
-- actor_label/target_label menyimpan nama saat kejadian agar log tetap terbaca
-- walau nama pengguna berubah. event_id mencegah log ganda dari webhook.
CREATE TABLE IF NOT EXISTS audit_logs (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_id      VARCHAR(64)  NULL,
  action        VARCHAR(64)  NOT NULL,
  actor_user_id INT UNSIGNED NULL,
  actor_label   VARCHAR(191) NULL,
  target_type   VARCHAR(32)  NULL,
  target_id     VARCHAR(64)  NULL,
  target_label  VARCHAR(191) NULL,
  context       TEXT         NULL,
  ip_address    VARCHAR(45)  NULL,
  user_agent    VARCHAR(255) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_audit_event (event_id),
  KEY idx_audit_created (created_at),
  KEY idx_audit_actor (actor_user_id, created_at),
  KEY idx_audit_target (target_type, target_id, created_at),
  KEY idx_audit_action (action, created_at),
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_user_id) REFERENCES app_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Data awal
-- ---------------------------------------------------------------------

INSERT IGNORE INTO roles
  (role_key, name, description, hierarchy_level, full_access, can_manage_users, can_manage_modules, can_manage_roles, is_system)
VALUES
  ('owner', 'Owner', 'Akses penuh ke seluruh aplikasi, pengguna, role, dan pengaturan modul.', 100, 1, 1, 1, 1, 1),
  ('admin', 'Admin', 'Mengelola pengguna Staff dan hak akses aplikasi sesuai izin Owner.',       50, 0, 1, 0, 0, 1),
  ('staff', 'Staff', 'Hanya dapat membuka aplikasi yang diberikan oleh Admin atau Owner.',      10, 0, 0, 0, 0, 1);

-- URL modul sengaja dikosongkan: modul yang belum punya URL tampil "Segera Hadir".
-- Isi URL nanti lewat menu Pengaturan Modul di portal (khusus Owner).
INSERT IGNORE INTO modules
  (module_key, name, description, icon, url, status, sort_order, is_system)
VALUES
  ('pos',         'Van Damik POS',         'Kelola transaksi dan penjualan.',                     'pos',      NULL, 'coming_soon', 10, 1),
  ('cashflow',    'Van Damik Cashflow',    'Pantau pemasukan, pengeluaran, dan keuangan usaha.',  'cashflow', NULL, 'coming_soon', 20, 1),
  ('purchase',    'Van Damik Purchase',    'Kelola pembelian bahan baku dan supplier.',           'purchase', NULL, 'coming_soon', 30, 1),
  ('stock_input', 'Van Damik Stock Input', 'Catat dan kelola stok barang.',                       'stock',    NULL, 'coming_soon', 40, 1),
  ('absence',     'Van Damik Absence',     'Kelola kehadiran karyawan.',                          'absence',  NULL, 'coming_soon', 50, 1);

INSERT IGNORE INTO schema_migrations (version, description)
VALUES ('2026_10_31_001', 'Skema awal Van Damik OS Portal'),
       ('2026_11_05_002', 'Login sendiri tanpa Clerk'),
       ('2026_12_21_001', 'Beberapa cabang dan penghapusan pengguna'),
       ('2026_12_22_001', 'Nama usaha dipisah dari nama cabang');
