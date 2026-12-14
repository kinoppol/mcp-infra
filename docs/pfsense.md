# pfSense — การเชื่อมต่อ, สถานะ และสิ่งที่ต้องทำ

สถานะ: **มี tool 23 ตัว รองรับหลายเครื่อง (`PFSENSE_HOSTS`, พารามิเตอร์ `host`) — ทดสอบกับ pfSense จริงแล้ว (อ่าน rules, NAT, interfaces, aliases ได้ 2026-12-06)**
เพิ่มเครื่องที่หน้า admin › อุปกรณ์เครือข่าย · tool ที่เพิ่ม: pf_hosts, pf_system_version, pf_services, pf_states, pf_aliases, pf_nat_port_forwards,
pf_dhcp_static_mappings, pf_arp_table, pf_routes, pf_vpn_status, pf_system_logs, pf_alias_add_ip, pf_alias_remove_ip, pf_remove_rule, pf_service_restart, pf_dhcp_add_static_mapping

## การเชื่อมต่อ
- ใช้ **pfSense REST API v2** จากแพ็กเกจ pfrest — <https://github.com/pfrest/pfSense-pkg-RESTAPI>
  1. ติดตั้งแพ็กเกจตามวิธีในหน้า GitHub (ต้องเลือกไฟล์ให้ตรงเวอร์ชัน pfSense)
  2. **System › REST API › Settings** → เปิดใช้, Authentication method: **API Key**
  3. **System › REST API › Keys** → สร้าง key ให้ผู้ใช้ที่มีสิทธิ์เท่าที่จำเป็น
     (แนะนำสร้าง user แยก เช่น `mcp` ให้สิทธิ์อ่าน + เฉพาะส่วนที่จะให้แก้)
  4. จำกัด IP ที่เรียก API ได้ (REST API › Settings › Allowed interfaces / firewall rule เฉพาะ IP ของเซิร์ฟเวอร์ MCP)
- config (`config.php`):
  ```php
  'PFSENSE_URL'        => 'https://192.168.1.1',   // ไม่ต้องใส่ /api/v2
  'PFSENSE_API_KEY'    => '...',
  'PFSENSE_VERIFY_SSL' => false,                    // true ถ้าใช้ใบรับรองที่เชื่อถือได้
  ```
  header ที่ส่ง: `X-API-Key: <key>` · โค้ด: `src/Tools/Pfsense.php`

## Tools ที่มีอยู่
| Tool | ประเภท | Endpoint (pfrest v2) |
|---|---|---|
| `pf_system_status` | อ่าน | `GET /status/system` |
| `pf_interfaces` | อ่าน | `GET /status/interfaces` |
| `pf_gateways` | อ่าน | `GET /status/gateways` |
| `pf_firewall_rules` | อ่าน | `GET /firewall/rules` |
| `pf_dhcp_leases` | อ่าน | `GET /status/dhcp_server/leases` (กรองด้วยคำค้นฝั่งเรา) |
| `pf_firewall_logs` | อ่าน | `GET /status/logs/firewall?limit=` (สูงสุด 500) |
| `pf_add_block_rule` | **แก้ไข** | `POST /firewall/rule` แล้ว `POST /firewall/apply` |

`diagnose_user` (src/Tools/Diagnose.php) ใช้ `pf_dhcp_leases` ค้น MAC/IP จาก RADIUS session ของผู้ใช้

## Captive Portal (`src/Tools/PfsensePortal.php`)
pfrest ไม่มี endpoint ของ Captive Portal จึงรันสคริปต์ PHP ที่เขียนตายตัวผ่าน `POST /diagnostics/command_prompt` (tool ไม่รับคำสั่งจากผู้เรียก)
- ต้องใช้ pfSense 2.7+ และ key ของผู้ใช้ที่มีสิทธิ์ Command Prompt — **สิทธิ์นี้เท่ากับ root บน firewall** จำกัด IP ที่เรียก API ให้เหลือเฉพาะเซิร์ฟเวอร์ MCP
- `pf_captive_portal_page_set`: source=login สร้างหน้า error จากหน้า login และขึ้นข้อความเฉพาะตอนกรอกรหัสผิด · หน้าเดิมสำรองไว้ที่ `/conf/mcp-portal-<zone>-<หน้า>.b64` กลับด้วย source=restore (หรือ Diagnostics › Backup & Restore › Config History)
- `pf_captive_portal_auth_set`: สลับ radmac / authserver — ไม่ยอมเปิด radmac ถ้าหน้า error ไม่มีช่องล็อกอิน
- ทดสอบกับ pfSense 2.8.1 จริงแล้ว (2026-12-14): อ่านค่า, session, หน้า login/error และ page_set source=login · auth_set และ source=restore ทดสอบกับระบบจำลองเท่านั้น

## ปัญหาที่รู้แล้ว / ต้องแก้ก่อนใช้งานจริง
- [ ] **ทดสอบกับ pfSense จริง** ด้วย key สิทธิ์อ่านก่อน — ตรวจว่า path และรูปแบบ `data` ตรงกับเวอร์ชัน pfrest ที่ติดตั้ง
- [ ] **`pf_add_block_rule` อาจไม่มีผล**: rule ใหม่น่าจะถูกต่อท้ายรายการ ถ้ามี rule allow ที่กว้างกว่าอยู่ก่อน
      (เช่น "Default allow LAN to any") การ block จะไม่ทำงาน → ต้องตรวจเอกสาร pfrest ว่ากำหนดตำแหน่ง (วางบนสุด) ได้อย่างไร
      แล้วแก้ให้วางไว้บนสุดของ interface นั้น และคืนผลบอกตำแหน่งที่วาง
- [ ] ตรวจ `source` ให้รองรับ subnet จริง (ตอนนี้ตรวจแค่ส่วน IP ก่อน `/`) และกัน block IP ของตัวเซิร์ฟเวอร์ MCP / gateway เอง
- [ ] ยังรองรับ pfSense **เครื่องเดียว** (`PFSENSE_URL`) → ถ้ามีหลายสาขา ให้ทำแบบ `PVE_HOSTS` (`PFSENSE_HOSTS` + พารามิเตอร์ `host`)
      และเพิ่มหน้า admin `?p=pfsense` พร้อมปุ่มทดสอบ (แบบหน้า Proxmox)
- [ ] `HttpClient` ตั้ง timeout 20 วินาที — `firewall/apply` บนเครื่องที่ rule เยอะอาจช้ากว่านั้น

## Tools ที่ควรเพิ่ม (เรียงตามประโยชน์)
อ่านอย่างเดียว
- [ ] `pf_states` — การเชื่อมต่อที่เปิดอยู่ของ IP หนึ่ง (ดูว่าเครื่องนี้คุยกับใคร)
- [ ] `pf_aliases` — รายการ alias (กลุ่ม IP/พอร์ต)
- [ ] `pf_nat_port_forwards` — port forward ที่เปิดอยู่ (ตรวจความเสี่ยงที่เปิดสู่อินเทอร์เน็ต)
- [ ] `pf_vpn_status` — OpenVPN / WireGuard / IPsec ใครต่ออยู่
- [ ] `pf_dhcp_static_mappings` — IP fix ตาม MAC
- [ ] `pf_system_updates` — มีอัปเดต pfSense / แพ็กเกจหรือไม่
แก้ไขระบบ (ต้องอนุมัติ)
- [ ] `pf_alias_add_ip` / `pf_alias_remove_ip` — เพิ่ม/ลบ IP ใน alias ที่ใช้ block (ปลอดภัยกว่าสร้าง rule ใหม่ทุกครั้ง)
- [ ] `pf_remove_rule` — ลบ rule ที่ระบบนี้สร้าง (ระบุด้วย descr ที่ขึ้นต้น "Blocked by MCP" เท่านั้น)
- [ ] `pf_captive_portal_disconnect` — เตะผู้ใช้ออกจาก Captive Portal
- [ ] `pf_dhcp_add_static_mapping` — fix IP ให้เครื่อง
- [ ] `pf_config_backup` — ดาวน์โหลด config.xml เก็บใน `logs/` (ไฟล์มีรหัสผ่าน — สิทธิ์ 0600, ห้าม commit)

## ข้อควรระวังด้านความปลอดภัย
- ขั้นตอนปรับไฟร์วอลล์ให้ปลอดภัย (ผลตรวจเครื่อง tbc และเช็กลิสต์): [runbook-pfsense-hardening.md](runbook-pfsense-hardening.md)
- API key ของ pfSense = กุญแจไฟร์วอลล์ทั้งองค์กร → ใช้ user สิทธิ์จำกัด, จำกัด IP ที่เรียกได้, เก็บใน `config.php` เท่านั้น
- ทุก tool ที่แก้ไขระบบต้องเป็น `write => true` (แสดงตัวอย่างก่อน / ปุ่มอนุมัติในหน้าผู้ช่วย AI) และถูกบันทึก audit
- ห้ามสร้าง tool ที่แก้ rule ฝั่ง WAN แบบเปิด (allow) อัตโนมัติ
- การ apply firewall อาจตัดการเชื่อมต่อที่กำลังใช้อยู่ → ระวังเมื่อสั่งจากระยะไกล
