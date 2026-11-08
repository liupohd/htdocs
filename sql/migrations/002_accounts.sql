-- MistLand auth C04: dedicated login AND registration database.
-- Both actions use mistland_auth; gameplay/roles/items use their own schema.
-- Safe for fresh installs. Existing account data in mistland is NOT moved
-- or deleted automatically; see docs/MISTLAND_C04_DATABASE_AUTH_SEPARADA.md.
CREATE DATABASE IF NOT EXISTS mistland_auth
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE mistland_auth;

CREATE TABLE IF NOT EXISTS mistland_account (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(24) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  email_verified_at DATETIME(6) NULL,
  last_login_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
    ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY ux_mistland_account_username (username),
  UNIQUE KEY ux_mistland_account_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mistland_auth_session (
  token_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (token_sha256),
  KEY idx_mistland_auth_account (account_id),
  KEY idx_mistland_auth_expire (expires_at),
  CONSTRAINT fk_mistland_auth_account FOREIGN KEY (account_id)
    REFERENCES mistland_account (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mistland_auth_rate (
  key_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (key_sha256),
  KEY idx_mistland_auth_rate_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
