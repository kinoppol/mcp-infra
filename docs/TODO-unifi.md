# TODO — จัดการ WiFi Controller: Ubiquiti UniFi (ในเครื่อง / Cloud)

สถานะ: **มีโค้ดแล้ว (2026-12-06) — ยังไม่ได้ทดสอบกับ console จริง** · tool: unifi_* 12 ตัว + wifi_find_client, หน้า admin › อุปกรณ์เครือข่าย
· ขั้นถัดไป: ลองกับ console จริงด้วย tool อ่านอย่างเดียว, ทดสอบว่า Site Manager proxy ใช้เรียก Network API ได้หรือไม่

สถานะเดิม: **ยังไม่เริ่ม** · ทำได้ — UniFi มี API อย่างเป็นทางการ 2 ชุด
ทำคู่กับ [TODO-omada.md](TODO-omada.md) ได้ (โครงสร้างเหมือนกัน)

## API ที่ใช้ได้
| ชุด | ใช้กับ | Base URL | ความสามารถ |
|---|---|---|---|
| **UniFi Network API** (Integration API, ทางการ) | Console ในองค์กร: UDM / UDM Pro / UCG, Cloud Key Gen2+, UniFi OS Server, Network Application ที่ติดตั้งเอง | `https://<console>/proxy/network/integration/v1` (บน UniFi OS) — Network Application แบบติดตั้งเองบางเวอร์ชันใช้ `/integration/v1` | อ่าน + สั่งงาน (รีสตาร์ทอุปกรณ์, port action, client action เช่นอนุมัติ guest) |
| **Site Manager API** (Cloud, ทางการ) | ทุก console ที่ผูกกับบัญชี UI (unifi.ui.com) | `https://api.ui.com/v1` | ภาพรวมหลาย console: hosts, sites, devices, ISP metrics — ส่วนใหญ่ **อ่านอย่างเดียว** (เอกสารบอกว่าฟังก์ชันจัดการจะมาในเวอร์ชันถัดไป) |
| (สำรอง) API ภายในแบบไม่เป็นทางการ | Network Application รุ่นเก่า | `/api/auth/login` + `/proxy/network/api/s/<site>/...` | ใช้บัญชีผู้ใช้ local — **ไม่แนะนำ** เปลี่ยนบ่อย ใช้เฉพาะเมื่อ API ทางการไม่มีฟังก์ชันที่ต้องการ |

ทั้งสองชุดยืนยันตัวตนด้วย header `X-API-KEY: <key>`
- Network API key: สร้างใน UniFi Network › Settings › (Control Plane ›) **Integrations** ของแต่ละ console
  (พบ 2026-12-06: UCK G2 Plus + Network 11.1.61 — Control Plane มีแค่ Console/Backups/Storage/Push Notifications ไม่มี Integrations
   → เมนูย้ายไปที่แอป Network › ไอคอนปลั๊ก **Integrations** ในแถบซ้าย (`/network/default/integrations`) › Create New API Key
   หน้านั้นมีลิงก์ Documentation › Network API ของ console เอง ใช้ยืนยัน path ได้ · UniFi OS 6.0.19 ไม่ต้องอัปเดต)
- Site Manager API key: สร้างที่ unifi.ui.com › **API** (แสดงครั้งเดียว ต้องคัดลอกเก็บทันที) · จำกัด 10,000 req/นาที (v1)
- Site Manager มี route แบบ proxy ส่งคำขอผ่าน api.ui.com ไปยัง `/proxy/<path>` ของ console ปลายทาง
  → **ต้องทดสอบ** ว่าใช้เรียก Network API ของ console ผ่าน cloud ได้หรือไม่ (ถ้าได้ จะจัดการ console ที่อยู่หลัง NAT ได้โดยไม่ต้องเปิดพอร์ต)

อ้างอิง: <https://developer.ui.com/site-manager-api/gettingstarted> · <https://developer.ui.com/unifi-api/gettingstarted> ·
<https://help.ui.com/hc/en-us/articles/30076656117655> (Getting Started with the Official UniFi API)

## เส้นทาง API หลักของ Network API (จากเอกสารชุมชน — ต้องยืนยันกับ console จริง)
- `GET /v1/sites` → id (UUID) ของ site
- `GET /v1/sites/{siteId}/devices`, `GET /v1/sites/{siteId}/devices/{deviceId}` (+ statistics)
- `POST /v1/sites/{siteId}/devices/{deviceId}/actions` (เช่น restart) · port actions
- `GET /v1/sites/{siteId}/clients`, `GET /v1/sites/{siteId}/clients/{clientId}`
- `POST /v1/sites/{siteId}/clients/{clientId}/actions` (เช่น authorize guest)
- เวอร์ชันของ API ขึ้นกับเวอร์ชัน UniFi Network → console ที่ใช้งานควรเป็น Network 9.x ขึ้นไป (ตรวจจากเอกสารในตัว console)

## ขั้นตอนพัฒนา
- [ ] **0. สำรวจ API จริง** — สร้าง API key บน console จริง ลอง `GET sites/devices/clients` ด้วย curl
      และลอง Site Manager (`GET /v1/hosts`, `/v1/sites`, `/v1/devices`) + route proxy บันทึก path/field จริงลงไฟล์นี้
- [ ] **1. Config** (หลาย console + บัญชี cloud):
      ```php
      'UNIFI_CONSOLES' => ['hq' => ['url' => 'https://192.168.1.1', 'api_key' => '…', 'verify_ssl' => false, 'path' => '/proxy/network/integration']],
      'UNIFI_CLOUD_KEY' => '',   // Site Manager API key (ไม่บังคับ)
      ```
      เพิ่มใน `config.example.php` ด้วยค่าตัวอย่างเท่านั้น (repo เป็น public)
- [ ] **2. `src/Tools/Unifi.php`** — โครงเดียวกับ `src/Tools/Proxmox.php`: `consoles()`, `pick($a)`, เลือก site ด้วยชื่อหรือ id,
      แปลง error ให้อ่านเข้าใจ (401 = key ผิด/ถูกเพิกถอน, 404 = path/เวอร์ชันไม่รองรับ), ลงทะเบียนใน `src/Server.php`
- [ ] **3. Tools อ่านอย่างเดียว** (ชื่อขึ้นต้น `unifi_`)
  - `unifi_cloud_overview` — (Site Manager) ทุก console/site/อุปกรณ์ในบัญชี, อันไหนออฟไลน์
  - `unifi_sites`, `unifi_devices` (กรอง offline / ต้องอัปเดต firmware), `unifi_clients` (ค้น MAC/IP/ชื่อ)
  - `unifi_client_find` — เครื่องนี้ต่อ AP/สวิตช์พอร์ตไหน, สัญญาณ, ใช้ traffic เท่าไร
  - `unifi_device_stats` — CPU/RAM/uptime/จำนวน client ของ AP
- [ ] **4. Tools แก้ไขระบบ** (`write => true` → confirm / ปุ่มอนุมัติ)
  - `unifi_device_restart` — รีสตาร์ท AP/สวิตช์
  - `unifi_port_power_cycle` — power-cycle พอร์ต PoE (แก้ AP/กล้องค้าง) ถ้า API รองรับ
  - `unifi_guest_authorize` / `unifi_guest_unauthorize` — อนุมัติ/ยกเลิก guest ใน hotspot
  - (ภายหลัง ถ้า API ทางการรองรับ) บล็อก client, เปลี่ยนรหัส WiFi — ถ้าต้องใช้ API ไม่เป็นทางการ ให้แยกเป็นตัวเลือกปิดไว้ค่าเริ่มต้น
- [ ] **5. รวมกับ Omada (ทางเลือก)** — tool กลาง `wifi_find_client` ค้น MAC/IP ในทุก controller (Omada + UniFi) แล้วบอกว่าอยู่ที่ไหน
      และให้ `diagnose_user` ใช้ tool นี้
- [ ] **6. หน้า admin `?p=unifi`** — เพิ่ม/แก้/ลบ console + ช่อง Site Manager key, ปุ่มทดสอบ (นับ site/อุปกรณ์/client), วิธีสร้าง API key,
      ไม่แสดง key กลับ (เว้นว่าง = ใช้ค่าเดิม)
- [ ] **7. ทดสอบ** — fake server (`php -S` + router) ทั้ง Network API และ Site Manager, หลาย console, key ผิด, path ไม่รองรับ
      แล้วค่อยลองกับ console จริงด้วย tool อ่านอย่างเดียวก่อน
- [ ] **8. เอกสาร** — README (ตาราง tools + จำนวนรวม), HANDOFF.md

## ข้อควรระวัง
- repo เป็น **public**: ห้าม commit `config.php` หรือ API key / URL ของ console จริง
- API key ของ Network API มีสิทธิ์ตามผู้สร้าง → สร้างจากบัญชีที่สิทธิ์เท่าที่จำเป็น
- Site Manager มีโหมด Early Access (`/ea/...`, 100 req/นาที) กับ v1 (stable) → ใช้ v1
- รีสตาร์ท AP / power-cycle พอร์ตกระทบผู้ใช้ทันที → คำอธิบาย tool ต้องบอกผลกระทบ
