-- =====================================================================
-- VAN DAMIK PANDUAN — tabel modul (awalan kb_)
-- Perpustakaan cara pakai: langkah demi langkah dengan gambar layar asli.
--
-- Database SAMA dengan Portal Login dan aplikasi Van Damik lain.
-- Isi panduan bawaan ada di database/guides.json dan dimasukkan otomatis oleh aplikasi.
-- Panduan bawaan yang sudah diubah Admin tidak pernah ditimpa oleh pembaruan aplikasi.
--
-- Aman diimpor ulang: hanya CREATE TABLE IF NOT EXISTS dan INSERT IGNORE.
-- Semua waktu disimpan UTC (DATETIME).
-- =====================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS kb_migrations (
  version     VARCHAR(32)  NOT NULL,
  description VARCHAR(255) NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- steps = JSON: [{"text": "...", "tip": "...", "photo": "b:nama" | "p:12" | null}, ...]
--   b: = gambar bawaan (public/assets/guides/nama.webp), p: = foto yang diunggah Admin (kb_photos).
CREATE TABLE IF NOT EXISTS kb_articles (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  builtin_key     VARCHAR(64)  NULL,
  topic           VARCHAR(24)  NOT NULL,
  audience        ENUM('all','admin') NOT NULL DEFAULT 'all',
  title           VARCHAR(120) NOT NULL,
  summary         VARCHAR(255) NULL,
  steps           MEDIUMTEXT   NOT NULL,
  status          ENUM('published','hidden') NOT NULL DEFAULT 'published',
  is_edited       TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order      INT UNSIGNED NOT NULL DEFAULT 1000,
  created_by_name VARCHAR(120) NULL,
  updated_by_name VARCHAR(120) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_kb_builtin (builtin_key),
  KEY idx_kb_topic (topic, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Saya sudah paham": siapa sudah membaca panduan apa.
CREATE TABLE IF NOT EXISTS kb_reads (
  article_id BIGINT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED    NOT NULL,
  user_name  VARCHAR(120)    NOT NULL,
  read_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (article_id, user_id),
  CONSTRAINT fk_kb_reads_article FOREIGN KEY (article_id) REFERENCES kb_articles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Foto yang diunggah Admin. File di storage/uploads/panduan (di luar folder publik).
CREATE TABLE IF NOT EXISTS kb_photos (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  file_name        VARCHAR(40)  NOT NULL,
  size_bytes       INT UNSIGNED NOT NULL DEFAULT 0,
  uploaded_by      INT UNSIGNED NOT NULL,
  uploaded_by_name VARCHAR(120) NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kb_audit_logs (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  KEY idx_kb_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO kb_migrations (version, description) VALUES
  ('kb_2026_12_20_001', 'Skema awal: panduan, foto, dan tanda sudah paham');
