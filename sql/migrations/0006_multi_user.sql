-- ผู้ใช้หลายคน: บทบาท (admin / operator / viewer), ชื่อที่แสดง, ปิดใช้งาน — ผู้ใช้เดิมเป็น admin
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS role VARCHAR(16) NOT NULL DEFAULT 'admin';
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS display_name VARCHAR(120) NOT NULL DEFAULT '';
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS disabled TINYINT(1) NOT NULL DEFAULT 0;
-- อุปกรณ์ที่มอบหมาย: all = ทุกเครื่อง, assigned = เฉพาะเครื่องใน mgr_user_devices (admin เห็นทุกเครื่องเสมอ)
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS device_scope VARCHAR(8) NOT NULL DEFAULT 'all';

CREATE TABLE IF NOT EXISTS mgr_user_devices (
  user_id INT UNSIGNED NOT NULL,
  dtype VARCHAR(16) NOT NULL,
  name VARCHAR(64) NOT NULL,
  PRIMARY KEY (user_id, dtype, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- token ส่วนตัวสำหรับ MCP client — เก็บเฉพาะ sha256, สิทธิ์ตามบทบาทของเจ้าของ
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
