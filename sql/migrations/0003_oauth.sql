-- OAuth 2.1 สำหรับ Claude Custom Connector (Claude บนเว็บ/Android/iOS)
CREATE TABLE IF NOT EXISTS mgr_oauth_clients (
  client_id VARCHAR(64) NOT NULL,
  client_name VARCHAR(120) NOT NULL DEFAULT '',
  redirect_uris TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_oauth_codes (
  code_hash CHAR(64) NOT NULL,
  client_id VARCHAR(64) NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  redirect_uri VARCHAR(500) NOT NULL,
  code_challenge VARCHAR(128) NOT NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (code_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_oauth_tokens (
  token_hash CHAR(64) NOT NULL,
  type ENUM('access','refresh') NOT NULL,
  client_id VARCHAR(64) NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  expires_at DATETIME NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (token_hash),
  KEY idx_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
