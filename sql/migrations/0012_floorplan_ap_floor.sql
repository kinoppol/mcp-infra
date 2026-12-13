-- ผังติดตั้ง AP: ชั้นที่ติดตั้งจริงของ AP เมื่อไม่ตรงกับชั้นของแปลน (เช่น วางบนผังบริเวณ แต่ AP อยู่ชั้น 3) · NULL = ชั้นเดียวกับแปลน
ALTER TABLE mgr_floorplan_aps ADD COLUMN IF NOT EXISTS floor SMALLINT NULL;
