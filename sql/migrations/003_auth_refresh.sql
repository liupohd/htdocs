-- Site C05: renewable auto-login credential, separate from gameplay DB.
-- Apply AFTER sql/migrations/002_accounts.sql; non-destructive.
USE mistland_auth;

CREATE TABLE IF NOT EXISTS mistland_auth_refresh (
  token_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (token_sha256),
  KEY idx_auth_refresh_account (account_id),
  KEY idx_auth_refresh_expire (expires_at),
  CONSTRAINT fk_auth_refresh_account FOREIGN KEY (account_id)
    REFERENCES mistland_account (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
