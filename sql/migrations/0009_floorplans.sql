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
  PRIMARY KEY (console, mac),
  KEY idx_plan (plan_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
