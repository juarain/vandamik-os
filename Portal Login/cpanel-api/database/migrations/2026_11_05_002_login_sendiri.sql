-- =====================================================================
-- Pembaruan database yang sudah terpasang: login sendiri tanpa Clerk.
-- Jalankan SEKALI pada database yang dibuat dengan install.sql versi lama
-- (sebelum 5 November 2026). Instalasi baru tidak membutuhkan file ini.
-- Kolom Clerk dihapus; pengguna lama (bila ada) perlu dibuatkan link aktivasi baru.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE app_users
  DROP INDEX uq_app_users_clerk,
  DROP COLUMN clerk_user_id,
  DROP COLUMN clerk_invitation_id,
  ADD COLUMN password_hash       VARCHAR(255) NULL AFTER status,
  ADD COLUMN password_changed_at DATETIME     NULL AFTER password_hash,
  ADD COLUMN failed_logins       SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER password_changed_at,
  ADD COLUMN locked_until        DATETIME     NULL AFTER failed_logins;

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

INSERT IGNORE INTO schema_migrations (version, description)
VALUES ('2026_11_05_002', 'Login sendiri tanpa Clerk');
