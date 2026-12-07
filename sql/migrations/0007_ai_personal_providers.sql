-- ผู้ให้บริการ AI ส่วนตัว: owner_id = NULL คือส่วนกลาง (admin ตั้ง ทุกคนใช้ได้), มีค่า = ของผู้ใช้คนนั้นเท่านั้น
ALTER TABLE mgr_ai_providers ADD COLUMN IF NOT EXISTS owner_id INT UNSIGNED NULL AFTER id;
ALTER TABLE mgr_ai_providers DROP INDEX IF EXISTS uq_name;
ALTER TABLE mgr_ai_providers ADD INDEX IF NOT EXISTS idx_owner (owner_id, name);
