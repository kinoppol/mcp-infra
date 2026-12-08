-- SSO (RVC-ONE): ผูกบัญชีกับ user id ของ IdP — ผู้ใช้ใหม่จาก SSO ได้บทบาท guest จนกว่า admin จะมอบหมาย
ALTER TABLE mgr_users ADD COLUMN IF NOT EXISTS sso_id VARCHAR(64) NULL;
ALTER TABLE mgr_users ADD UNIQUE INDEX IF NOT EXISTS uq_sso (sso_id);
