-- ผู้ช่วย AI: ผู้ให้บริการ (API key เข้ารหัสด้วย logs/ai-secret.key), โมเดล, ห้องสนทนา, ข้อความ
CREATE TABLE IF NOT EXISTS mgr_ai_providers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(64) NOT NULL,
  preset VARCHAR(32) NOT NULL DEFAULT 'custom',
  kind ENUM('anthropic','openai') NOT NULL DEFAULT 'openai',
  base_url VARCHAR(500) NOT NULL,
  api_key TEXT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_status VARCHAR(16) NOT NULL DEFAULT 'unknown',
  last_message VARCHAR(500) NOT NULL DEFAULT '',
  last_checked_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_ai_models (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id INT UNSIGNED NOT NULL,
  model_id VARCHAR(200) NOT NULL,
  label VARCHAR(200) NOT NULL DEFAULT '',
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_model (provider_id, model_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_ai_chats (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL DEFAULT '',
  model_ref INT UNSIGNED NULL,
  pending MEDIUMTEXT NULL,
  tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
  tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user (user_id, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_ai_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  chat_id INT UNSIGNED NOT NULL,
  role ENUM('user','assistant','tool') NOT NULL,
  content MEDIUMTEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_chat (chat_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
