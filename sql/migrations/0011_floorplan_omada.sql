-- ผังติดตั้ง AP: site ของ Omada ที่ใช้ผังร่วมกับ site ของ UniFi
CREATE TABLE IF NOT EXISTS mgr_floorplan_links (
  console VARCHAR(64) NOT NULL,
  site_ref VARCHAR(64) NOT NULL,
  controller VARCHAR(64) NOT NULL,
  omada_site VARCHAR(64) NOT NULL,
  name VARCHAR(120) NOT NULL DEFAULT '',
  PRIMARY KEY (console, site_ref, controller, omada_site)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
