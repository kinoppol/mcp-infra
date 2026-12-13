# TODO — จัดการ WiFi Controller: TP-Link Omada (ในเครื่อง / Cloud)

สถานะ: **มีโค้ดแล้ว (2026-12-06) — ยังไม่ได้ทดสอบกับ controller จริง** · ผังติดตั้ง AP ใช้ `aps/{mac}/radios` + `aps/{mac}/radio-config` (`src/Tools/OmadaRf.php`) · tool: omada_* 11 ตัว, หน้า admin › อุปกรณ์เครือข่าย

**อัปเดต 2026-12-13 (tool เทียบเท่า UniFi):** เพิ่ม `src/Tools/OmadaDevices.php` (สุขภาพ, ออฟไลน์, adopt, firmware, รีบูตเป็นชุด, พอร์ตสวิตช์) และ `src/Tools/OmadaWifi.php` (ภาระ AP, คุณภาพสัญญาณ, AP ข้างเคียง, RF scan, แนะนำช่อง, ตั้งค่า SSID, mesh, guest)
- ทดสอบกับ controller จำลองทั้งหมด · controller จริงรุ่นเก่าไม่มี API บางส่วน (เช่น `/logs/events`, `/logs/alerts`) → ตรวจด้วย `omada_api_check` แล้วอัปเดต controller
- **adopt สวิตช์ที่ใช้งานอยู่จะเขียนทับ VLAN/พอร์ตที่ตั้งไว้ในตัวสวิตช์** — เตรียม LAN และ port profile ใน site ก่อน ทำทีละตัว
- แก้ SSID ต้องส่งรหัสเดิมกลับไปทั้งชุด · `omada_wlan_set` จะไม่บันทึกถ้า controller ปิดบังรหัส และไม่แสดงรหัสในผลลัพธ์
- ยังไม่มี: เปลี่ยนรหัส SSID, voucher, IGMP snooping, client isolation

**อัปเดต 2026-12-13:** tool อ่านใช้กับ OC200 จริงได้แล้ว · เพิ่ม `omada_radio_settings` / `omada_radio_set` (`src/Tools/OmadaRadio.php`) ใช้ `aps/{mac}/radio-config` (GET/PATCH) และ `aps/{mac}/available-channel` — ทดสอบกับ controller จำลองเท่านั้น · `channel` ที่อ่านได้เป็นลำดับ ไม่ใช่เลขช่อง ให้ยึด `freq`
· ทดสอบกับ fake server แล้ว (token หมดอายุ → ขอใหม่, ซ่อน psk, หลาย controller) · ขั้นถัดไป: ยืนยัน path กับ Online API Document ของ controller จริง

สถานะเดิม: **ยังไม่เริ่ม** · ทำได้ — Omada มี Open API อย่างเป็นทางการ (Northbound API)
ทำคู่กับ [TODO-unifi.md](TODO-unifi.md) ได้ (โครงสร้างเหมือนกัน, มีแผน tool กลาง `wifi_find_client`)

## เป้าหมาย
ให้ Claude (ผ่าน MCP) และหน้า *ผู้ช่วย AI* ดูและจัดการระบบ WiFi ของ TP-Link Omada ได้ เช่น
AP ออฟไลน์ตัวไหน, ผู้ใช้คนนี้ต่อ AP ไหน/สัญญาณเท่าไร, รีบูต AP, บล็อก/ปลดบล็อกเครื่อง, เปลี่ยนรหัส WiFi แขก
และเชื่อมกับ RADIUS/pfSense ที่มีอยู่ (เช่น `diagnose_user` บอกได้ว่าผู้ใช้ติดอยู่ที่ WiFi, RADIUS หรือ DHCP)

## รูปแบบ controller ที่ต้องรองรับ
| แบบ | ตัวอย่าง | Base URL |
|---|---|---|
| ติดตั้งเอง (Software Controller) | Omada Controller บน Linux/Windows/Docker | `https://<ip>:8043` |
| Hardware Controller | OC200 / OC300 / OC400 | `https://<ip>` |
| Cloud-Based Controller (CBC) | Omada Cloud (omada.tplinkcloud.com) | "Interface Access Address" ที่แสดงในหน้า Open API (เป็น URL northbound ตามภูมิภาค) |

ทั้งสามแบบใช้ Open API ชุดเดียวกัน ต่างกันแค่ Base URL → ออกแบบ config ให้เพิ่มได้หลาย controller แบบเดียวกับ `PVE_HOSTS`

## การยืนยันตัวตน (จากเอกสาร TP-Link)
1. ใน controller: **Settings › Platform Integration › Open API › Add New App**
   - เลือกโหมด **Client Credentials** (ระบบคุยกับระบบ ไม่ต้องมีคนล็อกอิน)
   - กำหนดสิทธิ์ของ app: เริ่มจาก *Viewer* (อ่านอย่างเดียว) ค่อยเพิ่มเป็น *Admin* เมื่อจะเปิด tool ที่แก้ไขระบบ
   - จดค่า **Client ID**, **Client Secret**, **Omada ID (omadacId)** และ **Interface Access Address**
2. ขอ access token ด้วย client credentials → ใส่ใน header `Authorization: AccessToken=<token>` (มี prefix `AccessToken=`)
3. ผลลัพธ์ API อยู่ในรูป `{ "errorCode": 0, "msg": "...", "result": ... }` — `errorCode != 0` = ผิดพลาด
4. เส้นทาง API ที่แน่นอน (token endpoint, `/openapi/v1/{omadacId}/sites/...`) **ต้องยืนยันจาก "Online API Document"**
   ที่ลิงก์อยู่ในหน้า Open API ของ controller (ลิงก์นี้ไม่แสดงถ้าเข้า controller ในเครื่องผ่าน cloud) เพราะต่างกันตามเวอร์ชัน
5. controller รุ่นเก่ากว่า 5.9 ไม่มี Open API → ไม่รองรับในรอบแรก (เขียนในหน้า admin ให้อัปเกรด controller)

อ้างอิง: <https://support.omadanetworks.com/en/document/109315/> (How to Create Site in Omada Controller via Open API)

## ขั้นตอนพัฒนา (ทำตามแบบแผนเดิมของโปรเจกต์)
- [ ] **0. สำรวจ API จริง** — เปิด Online API Document ของ controller ที่ใช้งาน, ลองขอ token + `GET sites` ด้วย curl
      บันทึก path/field จริงลงไฟล์นี้ก่อนเขียนโค้ด (อย่าเดา path)
- [ ] **1. Config** — `OMADA_CONTROLLERS` ใน `config.php` (หลายตัว):
      `'ctrl1' => ['url' => 'https://…:8043', 'omadac_id' => '…', 'client_id' => '…', 'client_secret' => '…', 'verify_ssl' => false]`
      เพิ่มใน `config.example.php` (ค่าตัวอย่างเท่านั้น — repo เป็น public)
- [ ] **2. `src/Tools/Omada.php`** — โครงเดียวกับ `src/Tools/Proxmox.php`
  - `controllers(Config)`, `pick($a)` (ต้องระบุ `controller` เมื่อมีหลายตัว), `site` เลือกด้วยชื่อหรือ id
  - token cache: เก็บ token + เวลาหมดอายุใน `logs/omada-token-<name>.json` (สิทธิ์ 0600) ขอใหม่อัตโนมัติเมื่อหมดอายุหรือได้ 401
  - แปลง `errorCode != 0` เป็น exception พร้อมข้อความที่อ่านเข้าใจ (เช่น สิทธิ์ app ไม่พอ)
  - ลงทะเบียนใน `src/Server.php` (รายการ module)
- [ ] **3. Tools อ่านอย่างเดียว** (ชื่อขึ้นต้น `omada_`)
  - `omada_sites` — site ทั้งหมด + จำนวน AP/สวิตช์/client
  - `omada_devices` — อุปกรณ์ใน site: ชื่อ, รุ่น, IP, สถานะ online/offline, firmware, uptime (กรอง `status=offline` ได้)
  - `omada_clients` — เครื่องที่ต่ออยู่: MAC, IP, ชื่อ, SSID, AP ที่ต่อ, RSSI/SNR, traffic (ค้นด้วย MAC/IP/ชื่อ/username ได้)
  - `omada_client_find` — หาเครื่องเดียวด้วย MAC/IP แล้วบอกว่าอยู่ AP/site ไหน สัญญาณดีไหม
  - `omada_wlans` — SSID ทั้งหมด (ห้ามคืนรหัสผ่าน WiFi ในผลลัพธ์)
  - `omada_alerts` / `omada_events` — แจ้งเตือนล่าสุด (AP หลุด, rogue AP, ฯลฯ)
- [ ] **4. Tools แก้ไขระบบ** (`write => true` → ต้อง confirm / ปุ่มอนุมัติในหน้าผู้ช่วย AI)
  - `omada_device_reboot` — รีบูต AP/สวิตช์ทีละตัว
  - `omada_client_block` / `omada_client_unblock` — บล็อกด้วย MAC
  - `omada_client_reconnect` — เตะให้ต่อใหม่
  - `omada_wlan_set_password` — เปลี่ยนรหัส SSID (เช่น WiFi แขกรายสัปดาห์) ตรวจความยาว ≥ 8, ไม่บันทึกรหัสลง audit log
      (ต้องเพิ่ม key ชื่อรหัสนี้ในการ mask ของ `src/Server.php` และ `src/Audit.php` — ตอนนี้ mask เฉพาะ `password`)
  - (ภายหลัง) `omada_voucher_create` — สร้าง voucher hotspot ถ้าใช้ Portal ของ Omada
- [ ] **5. เชื่อมกับของเดิม**
  - `diagnose_user`: ถ้ามี Omada ให้ค้น client ด้วย MAC จาก RADIUS session → บอก AP/สัญญาณ
  - ถ้า Omada ใช้ RADIUS ของระบบนี้ (WPA-Enterprise / Portal) ให้บันทึกวิธีตั้งค่าไว้ในเอกสาร
- [ ] **6. หน้า admin `?p=omada`** — เพิ่ม/แก้/ลบ controller (แบบหน้า Proxmox), ปุ่มทดสอบ (ขอ token + นับ site/อุปกรณ์),
      คำแนะนำสร้าง Open API app, secret เว้นว่าง = ใช้ค่าเดิม, ไม่แสดง secret กลับ
- [ ] **7. ทดสอบ** — fake Omada server (`php -S` + router) ทดสอบ token หมดอายุ/401/errorCode≠0, หลาย controller, การ mask รหัส
      แล้วค่อยลองกับ controller จริงด้วย app สิทธิ์ Viewer ก่อน
- [ ] **8. เอกสาร** — README (ตาราง tools + จำนวนรวม), HANDOFF.md

## ข้อควรระวัง
- repo เป็น **public**: ห้าม commit `config.php`, token cache, Omada ID/URL จริง
- ใช้สิทธิ์ Open API app ให้น้อยที่สุด (Viewer) จนกว่าจะเปิด tool ที่แก้ไขระบบ
- การรีบูต AP / เปลี่ยนรหัส WiFi กระทบผู้ใช้ทันที → คำอธิบาย tool ต้องบอกผลกระทบ และให้ผู้ช่วยแจ้งผู้ใช้ก่อนขออนุมัติ
- "TP-Link" รุ่นบ้าน (Deco, Archer, Aginet) ไม่มี API สำหรับองค์กร → อยู่นอกขอบเขต รองรับเฉพาะตระกูล Omada
