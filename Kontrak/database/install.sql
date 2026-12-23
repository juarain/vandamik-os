-- =====================================================================
-- VAN DAMIK KONTRAK — tabel modul (awalan ct_)
-- Kontrak kerja: draft, link calon karyawan, data pribadi, tanda tangan, dokumen final.
--
-- Database SAMA dengan Portal Login dan aplikasi Van Damik lain. Daftar cabang dibaca dari tabel
-- Portal "outlets"; di sini hanya disimpan tambahan yang khusus untuk kontrak (ct_outlet_profiles).
-- Foto identitas, tanda tangan, dan PDF TIDAK ada di database: filenya terenkripsi di storage/uploads.
--
-- Aman diimpor ulang: hanya CREATE TABLE IF NOT EXISTS dan INSERT IGNORE.
-- Semua waktu disimpan UTC (DATETIME). Tanggal kontrak memakai DATE.
-- =====================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ct_migrations (
  version     VARCHAR(32)  NOT NULL,
  description VARCHAR(255) NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ct_settings (
  setting_key     VARCHAR(48)  NOT NULL,
  setting_value   TEXT         NULL,
  updated_by_name VARCHAR(120) NULL,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satu baris per file privat. sha256 dihitung dari isi asli (sebelum dienkripsi).
CREATE TABLE IF NOT EXISTS ct_files (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind             ENUM('logo','company_signature','identity','candidate_signature','final_pdf') NOT NULL,
  contract_id      BIGINT UNSIGNED NULL,
  file_name        VARCHAR(48)  NOT NULL,
  mime             VARCHAR(40)  NOT NULL,
  size_bytes       INT UNSIGNED NOT NULL,
  sha256           CHAR(64)     NOT NULL,
  uploaded_by_name VARCHAR(120) NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at       DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_ct_files_contract (contract_id, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tanda tangan perusahaan: tidak pernah ditimpa, setiap penggantian menjadi versi baru.
CREATE TABLE IF NOT EXISTS ct_signatures (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  file_id          BIGINT UNSIGNED NOT NULL,
  signer_name      VARCHAR(120) NOT NULL,
  signer_position  VARCHAR(120) NOT NULL,
  is_default       TINYINT(1)   NOT NULL DEFAULT 0,
  uploaded_by      INT UNSIGNED NOT NULL,
  uploaded_by_name VARCHAR(120) NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_ct_signatures_file FOREIGN KEY (file_id) REFERENCES ct_files (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tambahan data cabang untuk kontrak. outlet_id = outlets.id milik Portal.
CREATE TABLE IF NOT EXISTS ct_outlet_profiles (
  outlet_id       INT UNSIGNED NOT NULL,
  address         VARCHAR(400) NULL,
  province_code   CHAR(2)      NULL,
  regency_code    CHAR(5)      NULL,
  district        VARCHAR(80)  NULL,
  pic_name        VARCHAR(120) NULL,
  work_weekdays   VARCHAR(7)   NULL COMMENT 'hari kerja, 1=Senin … 7=Minggu',
  open_time       TIME         NULL,
  close_time      TIME         NULL,
  open_hours      VARCHAR(120) NULL,
  work_days       VARCHAR(160) NULL,
  shift_start     TIME         NULL,
  shift_end       TIME         NULL,
  break_rule      VARCHAR(300) NULL,
  other_info      VARCHAR(1000) NULL,
  updated_by_name VARCHAR(120) NULL,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (outlet_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- sections = JSON [{"heading","body","optional"}], fields = JSON [{"key","label","hint","required"}]
CREATE TABLE IF NOT EXISTS ct_templates (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  builtin_key     VARCHAR(32)  NULL,
  name            VARCHAR(120) NOT NULL,
  contract_type   ENUM('pkwt','pkwtt') NOT NULL,
  title           VARCHAR(160) NOT NULL,
  intro           TEXT         NULL,
  closing         TEXT         NULL,
  sections        MEDIUMTEXT   NOT NULL,
  fields          TEXT         NOT NULL,
  version         INT UNSIGNED NOT NULL DEFAULT 1,
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by_name VARCHAR(120) NULL,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ct_templates_builtin (builtin_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ct_template_versions (
  template_id   INT UNSIGNED NOT NULL,
  version       INT UNSIGNED NOT NULL,
  content       MEDIUMTEXT   NOT NULL,
  saved_by_name VARCHAR(120) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (template_id, version),
  CONSTRAINT fk_ct_tv_template FOREIGN KEY (template_id) REFERENCES ct_templates (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- content  = JSON naskah milik kontrak ini (title, intro, sections, closing, fields, values).
-- snapshot = JSON data perusahaan dan cabang pada saat kontrak diterbitkan.
CREATE TABLE IF NOT EXISTS ct_contracts (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  number           VARCHAR(80)  NULL,
  status           ENUM('draft','waiting_data','data_complete','waiting_signature','completed','expired','cancelled') NOT NULL DEFAULT 'draft',
  contract_type    ENUM('pkwt','pkwtt') NOT NULL,
  outlet_id        INT UNSIGNED NOT NULL,
  template_id      INT UNSIGNED NULL,
  template_version INT UNSIGNED NULL,
  candidate_name   VARCHAR(120) NOT NULL,
  candidate_phone  VARCHAR(20)  NULL,
  slug             VARCHAR(80)  NULL,
  position         VARCHAR(120) NOT NULL,
  salary           BIGINT UNSIGNED NOT NULL,
  start_date       DATE         NOT NULL,
  end_date         DATE         NULL,
  duration_months  SMALLINT UNSIGNED NULL,
  extra_terms      TEXT         NULL,
  content          MEDIUMTEXT   NOT NULL,
  snapshot         MEDIUMTEXT   NULL,
  signature_id     INT UNSIGNED NULL,
  revision_of      BIGINT UNSIGNED NULL,
  revision_no      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  note_to_candidate VARCHAR(500) NULL,
  data_approved_at DATETIME     NULL,
  created_by       INT UNSIGNED NOT NULL,
  created_by_name  VARCHAR(120) NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  issued_at        DATETIME     NULL,
  issued_by_name   VARCHAR(120) NULL,
  contract_date    DATE         NULL,
  data_at          DATETIME     NULL,
  completed_at     DATETIME     NULL,
  cancelled_at     DATETIME     NULL,
  cancel_reason    VARCHAR(500) NULL,
  final_file_id    BIGINT UNSIGNED NULL,
  final_sha256     CHAR(64)     NULL,
  purged_at        DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ct_contracts_number (number),
  UNIQUE KEY uq_ct_contracts_slug (slug),
  KEY idx_ct_contracts_status (status, updated_at),
  KEY idx_ct_contracts_outlet (outlet_id, created_at),
  CONSTRAINT fk_ct_contracts_template FOREIGN KEY (template_id) REFERENCES ct_templates (id),
  CONSTRAINT fk_ct_contracts_signature FOREIGN KEY (signature_id) REFERENCES ct_signatures (id),
  CONSTRAINT fk_ct_contracts_revision FOREIGN KEY (revision_of) REFERENCES ct_contracts (id),
  CONSTRAINT fk_ct_contracts_final FOREIGN KEY (final_file_id) REFERENCES ct_files (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kunci link: key_hash untuk memeriksa, key_enc (terenkripsi) supaya admin bisa menyalin ulang.
CREATE TABLE IF NOT EXISTS ct_links (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  contract_id     BIGINT UNSIGNED NOT NULL,
  key_hash        CHAR(64)     NOT NULL,
  key_enc         VARCHAR(255) NOT NULL,
  expires_at      DATETIME     NOT NULL,
  revoked_at      DATETIME     NULL,
  revoked_reason  VARCHAR(40)  NULL,
  first_opened_at DATETIME     NULL,
  last_opened_at  DATETIME     NULL,
  open_count      INT UNSIGNED NOT NULL DEFAULT 0,
  created_by_name VARCHAR(120) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ct_links_key (key_hash),
  KEY idx_ct_links_contract (contract_id, revoked_at),
  CONSTRAINT fk_ct_links_contract FOREIGN KEY (contract_id) REFERENCES ct_contracts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ct_sessions (
  token_hash CHAR(64)        NOT NULL,
  link_id    BIGINT UNSIGNED NOT NULL,
  expires_at DATETIME        NOT NULL,
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (token_hash),
  KEY idx_ct_sessions_link (link_id),
  CONSTRAINT fk_ct_sessions_link FOREIGN KEY (link_id) REFERENCES ct_links (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- nik_enc dan original_enc (isian asli sebelum dirapikan) terenkripsi.
CREATE TABLE IF NOT EXISTS ct_candidates (
  contract_id      BIGINT UNSIGNED NOT NULL,
  full_name        VARCHAR(120) NULL,
  nick_name        VARCHAR(60)  NULL,
  birth_province   CHAR(2)      NULL,
  birth_date       DATE         NULL,
  address_street   VARCHAR(300) NULL,
  address_district VARCHAR(80)  NULL,
  address_regency  CHAR(5)      NULL,
  address_province CHAR(2)      NULL,
  whatsapp         VARCHAR(20)  NULL,
  id_type          ENUM('ktp','student_card') NULL,
  nik_enc          VARCHAR(255) NULL,
  nik_last4        CHAR(4)      NULL,
  id_file_id       BIGINT UNSIGNED NULL,
  original_enc     TEXT         NULL,
  submitted_at     DATETIME     NULL,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (contract_id),
  CONSTRAINT fk_ct_candidates_contract FOREIGN KEY (contract_id) REFERENCES ct_contracts (id),
  CONSTRAINT fk_ct_candidates_file FOREIGN KEY (id_file_id) REFERENCES ct_files (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Naskah lengkap yang ditunjukkan ke calon karyawan, per versi. body_enc = JSON terenkripsi.
CREATE TABLE IF NOT EXISTS ct_documents (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  contract_id BIGINT UNSIGNED NOT NULL,
  version     INT UNSIGNED NOT NULL,
  body_enc    MEDIUMTEXT   NOT NULL,
  sha256      CHAR(64)     NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ct_documents_version (contract_id, version),
  CONSTRAINT fk_ct_documents_contract FOREIGN KEY (contract_id) REFERENCES ct_contracts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bukti penandatanganan. Satu kontrak hanya bisa ditandatangani satu kali.
CREATE TABLE IF NOT EXISTS ct_signings (
  contract_id       BIGINT UNSIGNED NOT NULL,
  document_id       BIGINT UNSIGNED NOT NULL,
  document_sha256   CHAR(64)     NOT NULL,
  company_signature_id INT UNSIGNED NOT NULL,
  signature_file_id BIGINT UNSIGNED NOT NULL,
  link_id           BIGINT UNSIGNED NOT NULL,
  signer_name       VARCHAR(120) NOT NULL,
  consent_text      VARCHAR(600) NOT NULL,
  signed_at         DATETIME     NOT NULL,
  ip_address        VARCHAR(45)  NULL,
  user_agent        VARCHAR(255) NULL,
  PRIMARY KEY (contract_id),
  CONSTRAINT fk_ct_signings_contract FOREIGN KEY (contract_id) REFERENCES ct_contracts (id),
  CONSTRAINT fk_ct_signings_document FOREIGN KEY (document_id) REFERENCES ct_documents (id),
  CONSTRAINT fk_ct_signings_company FOREIGN KEY (company_signature_id) REFERENCES ct_signatures (id),
  CONSTRAINT fk_ct_signings_file FOREIGN KEY (signature_file_id) REFERENCES ct_files (id),
  CONSTRAINT fk_ct_signings_link FOREIGN KEY (link_id) REFERENCES ct_links (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ct_counters (
  seq_key    VARCHAR(24)  NOT NULL,
  period     VARCHAR(8)   NOT NULL,
  last_value INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (seq_key, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Semua kejadian: admin, calon karyawan, dan sistem. NIK dan isi identitas tidak pernah ditulis di sini.
CREATE TABLE IF NOT EXISTS ct_audit_logs (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  action       VARCHAR(64)  NOT NULL,
  actor_type   ENUM('user','candidate','system') NOT NULL DEFAULT 'user',
  actor_id     INT UNSIGNED NULL,
  actor_name   VARCHAR(120) NULL,
  outlet_id    INT UNSIGNED NULL,
  target_type  VARCHAR(32)  NULL,
  target_id    BIGINT UNSIGNED NULL,
  target_label VARCHAR(191) NULL,
  from_status  VARCHAR(24)  NULL,
  to_status    VARCHAR(24)  NULL,
  context      TEXT         NULL,
  ip_address   VARCHAR(45)  NULL,
  user_agent   VARCHAR(255) NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ct_audit_target (target_type, target_id, id),
  KEY idx_ct_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ct_migrations (version, description) VALUES
  ('ct_2026_12_22_001', 'Skema awal Kontrak Kerja'),
  ('ct_2026_12_22_002', 'Pasal pengunduran diri di template kontrak'),
  ('ct_2026_12_22_003', 'Hari dan jam kerja cabang terstruktur; aturan istirahat dilepas dari template');
