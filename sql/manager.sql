-- ตารางของระบบจัดการ MCP Server (MariaDB 10+)
-- โครงสร้างเต็มสำหรับ import เอง — ระบบใช้ไฟล์ใน sql/migrations/ (หน้า ระบบ › ฐานข้อมูล) ถ้าเพิ่มตาราง/คอลัมน์ ให้เพิ่ม migration ใหม่และแก้ไฟล์นี้ให้ตรงกัน
CREATE TABLE IF NOT EXISTS mgr_users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(64) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL,
  totp_secret VARCHAR(255) NULL,
  totp_last_step BIGINT NULL,
  totp_recovery TEXT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 2FA (TOTP) — เพิ่มให้ฐานข้อมูลที่ติดตั้งก่อนมีฟีเจอร์นี้ (MariaDB รองรับ IF NOT EXISTS)
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS totp_secret VARCHAR(255) NULL;
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS totp_last_step BIGINT NULL;
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS totp_recovery TEXT NULL;
-- ผู้ใช้หลายคน: บทบาท (admin / operator / viewer), ชื่อที่แสดง, ปิดใช้งาน — ผู้ใช้เดิมเป็น admin
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS role VARCHAR(16) NOT NULL DEFAULT 'admin';
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS display_name VARCHAR(120) NOT NULL DEFAULT '';
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS disabled TINYINT(1) NOT NULL DEFAULT 0;
-- อุปกรณ์ที่มอบหมาย: all = ทุกเครื่อง (ค่าเดิม), assigned = เฉพาะเครื่องใน mgr_user_devices (admin เห็นทุกเครื่องเสมอ)
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS device_scope VARCHAR(8) NOT NULL DEFAULT 'all';
-- SSO (RVC-ONE): ผูกบัญชีกับ user id ของ IdP
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS sso_id VARCHAR(64) NULL;
ALTER TABLE mgr_users ADD UNIQUE INDEX IF NOT EXISTS uq_sso (sso_id);
CREATE TABLE IF NOT EXISTS mgr_user_devices (
  user_id INT UNSIGNED NOT NULL,
  dtype VARCHAR(16) NOT NULL,
  name VARCHAR(64) NOT NULL,
  PRIMARY KEY (user_id, dtype, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- token ส่วนตัวสำหรับ MCP client (Claude Code / Desktop) — เก็บเฉพาะ sha256, สิทธิ์ตามบทบาทของเจ้าของ
CREATE TABLE IF NOT EXISTS mgr_tokens (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  name VARCHAR(64) NOT NULL DEFAULT '',
  token_hash CHAR(64) NOT NULL,
  hint VARCHAR(16) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NULL,
  last_used_at DATETIME NULL,
  last_ip VARCHAR(45) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  UNIQUE KEY uq_hash (token_hash),
  KEY idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_servers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(64) NOT NULL,
  description VARCHAR(255) NOT NULL DEFAULT '',
  transport ENUM('stdio','http') NOT NULL DEFAULT 'stdio',
  command VARCHAR(500) NOT NULL DEFAULT '',
  args TEXT NULL,
  env TEXT NULL,
  url VARCHAR(500) NOT NULL DEFAULT '',
  headers TEXT NULL,
  verify_ssl TINYINT(1) NOT NULL DEFAULT 1,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_status VARCHAR(16) NOT NULL DEFAULT 'unknown',
  last_message VARCHAR(500) NOT NULL DEFAULT '',
  last_tools INT NOT NULL DEFAULT 0,
  last_checked_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_run_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  username VARCHAR(64) NOT NULL DEFAULT '',
  action VARCHAR(64) NOT NULL,
  detail VARCHAR(255) NOT NULL DEFAULT '',
  exit_code INT NULL,
  output MEDIUMTEXT NULL,
  client_ip VARCHAR(45) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ผู้ช่วย AI: ผู้ให้บริการ (API key เข้ารหัสด้วย logs/ai-secret.key), โมเดลที่เปิดใช้, ประวัติสนทนา
CREATE TABLE IF NOT EXISTS mgr_ai_providers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_id INT UNSIGNED NULL,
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
  KEY idx_owner (owner_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_ai_models (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_id INT UNSIGNED NOT NULL,
  model_id VARCHAR(200) NOT NULL,
  label VARCHAR(200) NOT NULL DEFAULT '',
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  context_window INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_model (provider_id, model_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- ขนาด context ของโมเดล (token) — เรียนรู้อัตโนมัติจาก error ของผู้ให้บริการ หรือกรอกเองในหน้า ผู้ให้บริการ AI
ALTER TABLE mgr_ai_models ADD COLUMN IF NOT EXISTS context_window INT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS mgr_ai_chats (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL DEFAULT '',
  model_ref INT UNSIGNED NULL,
  pending MEDIUMTEXT NULL,
  auto_approve TEXT NULL,
  tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
  tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user (user_id, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- อนุมัติ tool แก้ไขระบบล่วงหน้าจนจบงานปัจจุบัน (ล้างเมื่อผู้ใช้ส่งข้อความใหม่)
ALTER TABLE mgr_ai_chats ADD COLUMN IF NOT EXISTS auto_approve TEXT NULL;

CREATE TABLE IF NOT EXISTS mgr_ai_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  chat_id INT UNSIGNED NOT NULL,
  role ENUM('user','assistant','tool') NOT NULL,
  content MEDIUMTEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_chat (chat_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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

-- ผังติดตั้ง AP: แปลนต่อชั้น/พื้นที่ + ตำแหน่ง AP (x, y เป็นสัดส่วน 0–1 ของแปลน) — รูปเก็บเป็น base64 ให้ติดไปกับไฟล์สำรองฐานข้อมูล
CREATE TABLE IF NOT EXISTS mgr_floorplans (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  console VARCHAR(64) NOT NULL,
  site_ref VARCHAR(64) NOT NULL,
  name VARCHAR(120) NOT NULL,
  building VARCHAR(120) NOT NULL DEFAULT '',
  floor SMALLINT NOT NULL DEFAULT 1,
  floor_height DECIMAL(4,1) NOT NULL DEFAULT 3.5,
  width_m DECIMAL(8,2) NULL,
  img_w INT UNSIGNED NOT NULL,
  img_h INT UNSIGNED NOT NULL,
  image_type VARCHAR(20) NOT NULL DEFAULT '',
  image MEDIUMTEXT NULL,
  slab VARCHAR(10) NOT NULL DEFAULT 'concrete',
  layout MEDIUMTEXT NULL,
  updated_by VARCHAR(64) NOT NULL DEFAULT '',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_site (console, site_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_floorplan_aps (
  console VARCHAR(64) NOT NULL,
  mac CHAR(17) NOT NULL,
  plan_id INT UNSIGNED NOT NULL,
  x DECIMAL(7,6) NOT NULL,
  y DECIMAL(7,6) NOT NULL,
  place VARCHAR(10) NOT NULL DEFAULT '',
  mount VARCHAR(10) NOT NULL DEFAULT 'ceiling',
  height_m DECIMAL(4,1) NULL,
  azimuth SMALLINT NULL,
  floor SMALLINT NULL,
  PRIMARY KEY (console, mac),
  KEY idx_plan (plan_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mgr_floorplan_links (
  console VARCHAR(64) NOT NULL,
  site_ref VARCHAR(64) NOT NULL,
  controller VARCHAR(64) NOT NULL,
  omada_site VARCHAR(64) NOT NULL,
  name VARCHAR(120) NOT NULL DEFAULT '',
  PRIMARY KEY (console, site_ref, controller, omada_site)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
