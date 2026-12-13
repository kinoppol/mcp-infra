-- ผังติดตั้ง AP: ห้อง/ผนังของแปลน (JSON พิกัดเป็นสัดส่วน 0–1) + วิธีติดตั้งของ AP แต่ละตัว
ALTER TABLE mgr_floorplans ADD COLUMN IF NOT EXISTS slab VARCHAR(10) NOT NULL DEFAULT 'concrete';
ALTER TABLE mgr_floorplans ADD COLUMN IF NOT EXISTS layout MEDIUMTEXT NULL;
ALTER TABLE mgr_floorplan_aps ADD COLUMN IF NOT EXISTS place VARCHAR(10) NOT NULL DEFAULT '';
ALTER TABLE mgr_floorplan_aps ADD COLUMN IF NOT EXISTS mount VARCHAR(10) NOT NULL DEFAULT 'ceiling';
ALTER TABLE mgr_floorplan_aps ADD COLUMN IF NOT EXISTS height_m DECIMAL(4,1) NULL;
ALTER TABLE mgr_floorplan_aps ADD COLUMN IF NOT EXISTS azimuth SMALLINT NULL;
