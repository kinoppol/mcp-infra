-- ขนาด context ของโมเดล (token) — เรียนรู้อัตโนมัติจาก error ของผู้ให้บริการ หรือกรอกเอง
ALTER TABLE mgr_ai_models ADD COLUMN IF NOT EXISTS context_window INT UNSIGNED NULL;
-- อนุมัติ tool แก้ไขระบบล่วงหน้าจนจบงานปัจจุบัน (ล้างเมื่อผู้ใช้ส่งข้อความใหม่)
ALTER TABLE mgr_ai_chats ADD COLUMN IF NOT EXISTS auto_approve TEXT NULL;
