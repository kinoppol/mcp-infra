-- ฐานข้อมูล FreeRADIUS (schema มาตรฐาน rlm_sql) + ตาราง audit ของ MCP
-- ถ้าติดตั้ง FreeRADIUS แล้ว ให้ใช้ /etc/freeradius/3.0/mods-config/sql/main/mysql/schema.sql แทน แล้วรันเฉพาะ mcp_audit
CREATE DATABASE IF NOT EXISTS radius CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE radius;

CREATE TABLE IF NOT EXISTS radcheck (
  id int unsigned NOT NULL AUTO_INCREMENT, username varchar(64) NOT NULL DEFAULT '',
  attribute varchar(64) NOT NULL DEFAULT '', op char(2) NOT NULL DEFAULT '==', value varchar(253) NOT NULL DEFAULT '',
  PRIMARY KEY (id), KEY username (username(32)));
CREATE TABLE IF NOT EXISTS radreply LIKE radcheck;
CREATE TABLE IF NOT EXISTS radgroupcheck (
  id int unsigned NOT NULL AUTO_INCREMENT, groupname varchar(64) NOT NULL DEFAULT '',
  attribute varchar(64) NOT NULL DEFAULT '', op char(2) NOT NULL DEFAULT '==', value varchar(253) NOT NULL DEFAULT '',
  PRIMARY KEY (id), KEY groupname (groupname(32)));
CREATE TABLE IF NOT EXISTS radgroupreply LIKE radgroupcheck;
CREATE TABLE IF NOT EXISTS radusergroup (
  id int unsigned NOT NULL AUTO_INCREMENT, username varchar(64) NOT NULL DEFAULT '',
  groupname varchar(64) NOT NULL DEFAULT '', priority int NOT NULL DEFAULT 1,
  PRIMARY KEY (id), KEY username (username(32)));
CREATE TABLE IF NOT EXISTS radacct (
  radacctid bigint NOT NULL AUTO_INCREMENT, acctsessionid varchar(64) NOT NULL DEFAULT '',
  acctuniqueid varchar(32) NOT NULL DEFAULT '', username varchar(64) NOT NULL DEFAULT '', realm varchar(64) DEFAULT '',
  nasipaddress varchar(15) NOT NULL DEFAULT '', nasportid varchar(32) DEFAULT NULL, nasporttype varchar(32) DEFAULT NULL,
  acctstarttime datetime NULL DEFAULT NULL, acctupdatetime datetime NULL DEFAULT NULL, acctstoptime datetime NULL DEFAULT NULL,
  acctinterval int DEFAULT NULL, acctsessiontime int unsigned DEFAULT NULL, acctauthentic varchar(32) DEFAULT NULL,
  connectinfo_start varchar(128) DEFAULT NULL, connectinfo_stop varchar(128) DEFAULT NULL,
  acctinputoctets bigint DEFAULT NULL, acctoutputoctets bigint DEFAULT NULL,
  calledstationid varchar(50) NOT NULL DEFAULT '', callingstationid varchar(50) NOT NULL DEFAULT '',
  acctterminatecause varchar(32) NOT NULL DEFAULT '', servicetype varchar(32) DEFAULT NULL,
  framedprotocol varchar(32) DEFAULT NULL, framedipaddress varchar(15) NOT NULL DEFAULT '',
  framedipv6address varchar(45) NOT NULL DEFAULT '', framedipv6prefix varchar(45) NOT NULL DEFAULT '',
  framedinterfaceid varchar(44) NOT NULL DEFAULT '', delegatedipv6prefix varchar(45) NOT NULL DEFAULT '',
  class varchar(64) DEFAULT NULL,
  PRIMARY KEY (radacctid), UNIQUE KEY acctuniqueid (acctuniqueid), KEY username (username), KEY acctstoptime (acctstoptime));
CREATE TABLE IF NOT EXISTS radpostauth (
  id int NOT NULL AUTO_INCREMENT, username varchar(64) NOT NULL DEFAULT '', pass varchar(64) NOT NULL DEFAULT '',
  reply varchar(32) NOT NULL DEFAULT '', authdate timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  class varchar(64) DEFAULT NULL, PRIMARY KEY (id), KEY username (username));
CREATE TABLE IF NOT EXISTS nas (
  id int NOT NULL AUTO_INCREMENT, nasname varchar(128) NOT NULL, shortname varchar(32), type varchar(30) DEFAULT 'other',
  ports int, secret varchar(60) DEFAULT 'secret' NOT NULL, server varchar(64), community varchar(50),
  description varchar(200) DEFAULT 'RADIUS Client', PRIMARY KEY (id), KEY nasname (nasname));

CREATE TABLE IF NOT EXISTS mcp_audit (
  id bigint NOT NULL AUTO_INCREMENT, created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  tool varchar(64) NOT NULL, args text, status varchar(255), client_ip varchar(45), username varchar(64), PRIMARY KEY (id));
-- ผู้ใช้หลายคน: ฐานข้อมูลเดิมเพิ่มคอลัมน์ผู้เรียก tool
ALTER TABLE mcp_audit ADD COLUMN IF NOT EXISTS username varchar(64);

-- ตัวอย่างกลุ่ม (pfSense Captive Portal อ่าน WISPr-Bandwidth-Max-* และ Session-Timeout)
INSERT INTO radgroupreply (groupname, attribute, op, value) VALUES
 ('student','WISPr-Bandwidth-Max-Down',':=','20000000'), ('student','WISPr-Bandwidth-Max-Up',':=','5000000'),
 ('student','Session-Timeout',':=','14400'),
 ('teacher','WISPr-Bandwidth-Max-Down',':=','100000000'), ('teacher','WISPr-Bandwidth-Max-Up',':=','50000000');

-- ผู้ใช้ MySQL สำหรับ MCP (แก้รหัสผ่าน) — บน XAMPP จะใช้ root ก็ได้แต่ไม่แนะนำ
-- CREATE USER 'radius'@'localhost' IDENTIFIED BY 'StrongPass!';
-- GRANT SELECT, INSERT, UPDATE, DELETE ON radius.* TO 'radius'@'localhost';
