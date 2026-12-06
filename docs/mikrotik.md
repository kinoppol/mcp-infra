# MikroTik (RouterOS) — การเชื่อมต่อ, tools และการอัปเกรด

สถานะ: **มี tool 40 ตัว (อ่าน 29 · แก้ไข 11) รองรับหลายเครื่อง (`MIKROTIK_HOSTS`, พารามิเตอร์ `router`)**
ทดสอบกับเครื่องจำลองทั้ง RouterOS API (v6) และ REST (v7) แล้ว — **ยังไม่ได้ทดสอบกับอุปกรณ์จริง**
โค้ด: `src/Tools/Mikrotik.php` (tools) · `src/Tools/RouterOsApi.php` (โปรโตคอล API 8728/8729)

> ⚠️ repo เป็น public — ห้ามใส่ IP จริง ชื่อโดเมน หรือรหัสผ่านลงไฟล์นี้

## รองรับอุปกรณ์อะไรบ้าง

| อุปกรณ์ | ใช้ได้ไหม | ช่องทาง |
|---|---|---|
| Router (CCR, RB, hEX, CHR) RouterOS **v6** | ✔ | RouterOS API — `apis://` (แนะนำ) หรือ `api://` |
| Router/สวิตช์ RouterOS **v7.1+** | ✔ | REST `https://` หรือ RouterOS API `apis://` |
| สวิตช์ CRS ที่บูตเป็น RouterOS | ✔ | เหมือน router |
| สวิตช์ที่รัน **SwOS** (CSS, CRS ที่บูตเป็น SwOS) | ✘ | SwOS ไม่มี API — ต้องเปลี่ยนไปบูต RouterOS ก่อน |

ช่องทางเลือกจาก URL ที่ใส่ในหน้า admin › อุปกรณ์เครือข่าย › MikroTik:

| URL | ช่องทาง | พอร์ตเริ่มต้น | หมายเหตุ |
|---|---|---|---|
| `apis://IP` | RouterOS API + TLS | 8729 | ใช้ได้ทั้ง v6/v7 · ต้องมีใบรับรองใน service api-ssl |
| `api://IP` | RouterOS API ไม่เข้ารหัส | 8728 | รหัสผ่านวิ่งเป็นข้อความเปิด — ใช้เฉพาะวงภายในที่ไว้ใจได้ |
| `https://IP` | REST API | 443 | v7.1+ ผ่าน service www-ssl |

ใส่พอร์ตต่อท้ายได้ เช่น `apis://IP:18729`

## ตั้งค่าบน MikroTik

### 1. user สำหรับ MCP (อย่าใช้ admin)
System › Users › Groups › เพิ่ม group `mcp`:
- อ่านอย่างเดียว: `read`, `api` (v7 เพิ่ม `rest-api`), `test` (ใช้ ping)
- ให้แก้ไข/รีบูต/อัปเกรดได้: เพิ่ม `write`, `reboot`, `policy` ไม่จำเป็น
System › Users › เพิ่ม user `mcp` อยู่ group `mcp` · **Allowed Address** = IP ของเครื่อง MCP

### 2. เปิด service และจำกัด IP
IP › Services:
- **api-ssl** (8729): เปิด · Available From = IP ของเครื่อง MCP · Certificate = ใบรับรองที่สร้างไว้
  - สร้าง self-signed: System › Certificates › Add (Common Name อะไรก็ได้, Key Usage: digital-signature, key-encipherment, tls-server) → Sign
  - v6 ที่ไม่มีใบรับรอง api-ssl จะใช้ cipher แบบไม่ระบุตัวตนซึ่ง PHP/OpenSSL รุ่นใหม่ปฏิเสธ — ต้องมีใบรับรอง
- **www-ssl** (v7, REST): เปิดเฉพาะเมื่อใช้ `https://` · Available From = IP ของเครื่อง MCP
- **api** (8728): ปิด ถ้าใช้ api-ssl
- ใน MCP ไม่ต้องติ๊ก "ตรวจใบรับรอง SSL" เมื่อใช้ self-signed

### 3. ความปลอดภัยที่ควรทำพร้อมกัน
- ปิด service ที่ไม่ใช้ (telnet, ftp, www, api-ssl ถ้าไม่ใช้ MCP)
- **winbox / ssh ห้ามเปิดสู่อินเทอร์เน็ตทั้งหมด** — ตั้ง Available From เป็นวงภายใน + alias ของเครือข่ายที่ใช้จัดการ
  (ตามข้อกำหนด: ต้องจัดการได้จากเครือข่ายอื่นในประเทศ — ใช้ address-list ของช่วง IP ประเทศไทย หรือ VPN แทนการเปิดกว้าง)
- ถ้า log มี `login failure for user admin ... via winbox` จำนวนมาก = มีคนเดารหัสจากภายนอก → จำกัด service ทันที, เปลี่ยนชื่อ/ปิด user admin
- ตรวจด้วยผู้ช่วย AI: `mt_services` (เปิดอะไรไว้/จำกัด IP ไหม), `mt_users_active`, `mt_log` ค้น "login failure"

## Tools

| กลุ่ม | อ่าน | แก้ไข (ต้องอนุมัติ) |
|---|---|---|
| ระบบ | mt_hosts, mt_system, mt_log, mt_users_active, mt_services | mt_backup, mt_reboot |
| พอร์ต/สวิตช์ | mt_interfaces, mt_port_status (ความเร็วลิงก์, SFP), mt_traffic, mt_bridge_hosts (MAC อยู่พอร์ตไหน), mt_bridge_ports, mt_vlans, mt_poe, mt_neighbors | mt_interface_set, mt_port_power_cycle |
| IP/routing | mt_ip_addresses, mt_routes, mt_arp, mt_dhcp_leases, mt_dhcp_servers, mt_dns, mt_ping | mt_dhcp_make_static |
| firewall | mt_firewall_filter, mt_firewall_nat, mt_address_lists | mt_address_list_add, mt_address_list_remove, mt_firewall_rule_toggle (เปิด/ปิด ไม่ลบ) |
| บริการ | mt_vpn_status (WireGuard/PPP/IPsec), mt_queues, mt_hotspot_active | — |
| ค้นหา/รอ | mt_find (MAC/IP ใน DHCP+ARP+ตาราง MAC), mt_wait_device | — |
| อัปเกรด | mt_update_check | mt_update_channel, mt_update_install, mt_firmware_upgrade |

## การอัปเกรด RouterOS

### ขั้นตอนที่ `mt_update_install` ทำให้ในคำสั่งเดียว
1. เปลี่ยน channel (ถ้าระบุ)
2. ตรวจเวอร์ชันล่าสุดและพื้นที่ว่าง — ถ้าเป็นล่าสุดแล้วหยุด
3. สร้าง backup `pre-upgrade-<เวอร์ชันเดิม>-<วันเวลา>.backup` บนเครื่อง (ไม่เข้ารหัส — ดาวน์โหลดเก็บแล้วลบออก)
4. ดาวน์โหลดแพ็กเกจ (รอสูงสุด 10 นาที, รายงานความคืบหน้า)
5. รีบูตเพื่อติดตั้ง — `download_only=true` จะหยุดก่อนข้อนี้ (ติดตั้งเมื่อรีบูตครั้งถัดไป)
6. รอจนเครื่องกลับมา uptime เริ่มใหม่ และ **ยืนยันว่าเวอร์ชันเปลี่ยนจริง**
7. บอกว่า firmware RouterBOARD ต้องอัปเกรดต่อหรือไม่ → `mt_firmware_upgrade` (รีบูตอีกรอบ)

### ลำดับที่แนะนำ
1. `mt_update_check` ทุกเครื่อง → ดูเวอร์ชัน, channel, advice
2. แจ้งผู้ใช้ในพื้นที่: เครือข่ายที่ผ่านเครื่องนั้นหลุด 2–5 นาที (+ อีก 1–3 นาทีถ้าอัปเกรด firmware)
3. ทำนอกเวลาใช้งาน **ทีละเครื่อง** — สวิตช์ปลายทางก่อน, router หลัก/เครื่องที่ MCP ใช้เชื่อมต่อเป็นลำดับสุดท้าย
4. `mt_update_install` → `mt_firmware_upgrade` ถ้าจำเป็น
5. ตรวจหลังอัปเกรด: `mt_system`, `mt_interfaces` (running ครบ), `mt_routes` (มี default route), `mt_ping` 1.1.1.1, `mt_vpn_status`

### RouterOS v6
- v6 หยุดพัฒนาแล้ว ได้แค่แก้ช่องโหว่ใน **long-term** — ขั้นแรกขึ้น v6 long-term ล่าสุด (channel `long-term`)
- ขึ้น v7: อยู่ v6 ล่าสุดก่อน → `mt_update_channel` = `upgrade` → `mt_update_check` จะแสดงเวอร์ชัน v7 → `mt_update_install`
- ก่อนขึ้น v7 ต้องตรวจ:
  - รุ่นเครื่องรองรับ v7 (ดูหน้า Downloads ของ MikroTik ตาม architecture ใน `mt_update_check`)
  - config ที่รูปแบบเปลี่ยน: OSPF/BGP (routing ใหม่ทั้งหมด), routing filter, wireless/CAPsMAN, script ที่อ้างคำสั่งเดิม
  - มี backup + export เก็บนอกเครื่อง และมีคนอยู่หน้างาน/console เผื่อเครื่องไม่กลับมา
  - แผนย้อนกลับ: อัปโหลดไฟล์ `.npk` ของ v6 แล้ว `/system package downgrade`
- ผู้ช่วย AI ถูกสั่งไว้ว่า **ห้ามข้ามไป v7 เองถ้าผู้ใช้ไม่ได้ขอชัดเจน**

### ถ้าอัปเกรดแล้วมีปัญหา
- เครื่องไม่กลับมา: อย่าสั่งซ้ำ — ตรวจที่หน้างาน (ไฟ, console serial/Winbox ผ่าน MAC) RouterOS อาจกำลังแปลง config ครั้งแรก (v6→v7 ใช้เวลานานกว่าปกติ)
- กลับมาแต่เวอร์ชันไม่เปลี่ยน: ดู `mt_log` ค้น "upgrade" / "package" — มักเป็นพื้นที่ไม่พอหรือแพ็กเกจไม่ตรง architecture
- ย้อนค่า: Files › `pre-upgrade-*.backup` › Restore (ใช้กับเครื่องเดิมรุ่นเดิมเท่านั้น)
