# HANDOFF — infra-mcp-php

สรุปสถานะโปรเจกต์สำหรับผู้ที่รับช่วงต่อ (อัปเดต 2026-12-05)

## โปรเจกต์นี้คืออะไร
1. **MCP Server (Streamable HTTP)** — `public/index.php` → `src/Server.php` ให้ Claude (Desktop / Code / เว็บ / มือถือ) จัดการ
   Proxmox VE, FreeRADIUS และ pfSense ผ่าน 28 tools (รายการใน README)
2. **หน้าจัดการ (Web UI)** — `public/admin/` → `src/Admin/App.php` (route ด้วย `?p=`) PHP 8.2+ (แนะนำ 8.4), MariaDB 10+, ไม่ใช้ Composer
3. **ผู้ช่วย AI ในหน้าเว็บ** — แชตสั่งงานด้วยภาษาธรรมดา เรียก tool ชุดเดียวกับ MCP Server ได้จากหลายผู้ให้บริการ LLM

## โครงสร้างโค้ดที่สำคัญ
| ไฟล์ | หน้าที่ |
|---|---|
| `src/Server.php` | ลงทะเบียน tool ทั้งหมด, JSON-RPC, `aiTools()` / `callTool()` สำหรับผู้ช่วย AI |
| `src/HttpTransport.php`, `src/OAuth.php` | MCP HTTP + Bearer token / OAuth 2.1 (DCR + PKCE) สำหรับ Custom Connector |
| `src/Tools/Proxmox.php` | หลายเครื่อง (`PVE_HOSTS`), สร้าง LXC, รันคำสั่งใน LXC ผ่าน SSH + `pct exec` |
| `src/Admin/App.php` | ทุกหน้าของ admin (setup, servers, proxmox, ai, aiproviders …) |
| `src/Admin/AiClient.php` | เรียก LLM 2 รูปแบบ: Anthropic Messages API และ OpenAI-compatible + presets ผู้ให้บริการ |
| `src/Admin/AiAgent.php` | วนรอบ tool-use, หยุดรออนุมัติเมื่อเป็น tool ที่แก้ไขระบบ |
| `src/Admin/AiStore.php` | ตาราง `mgr_ai_*`, เข้ารหัส API key (AES-256-GCM, key อยู่ที่ `logs/ai-secret.key`) |
| `sql/migrations/` | migration ฐานข้อมูลแบบมีเวอร์ชัน (รันอัตโนมัติตอนล็อกอิน / จัดการที่ ระบบ › ฐานข้อมูล) |
| `sql/manager.sql` | โครงสร้างเต็มสำหรับ import เอง — ต้องแก้ให้ตรงกับ migration |
| `public/admin/assets/ai.js` | UI แชตและหน้าผู้ให้บริการ (CSP: ห้าม inline script) |

## ผู้ช่วย AI — การทำงาน
- **ผู้ให้บริการ** (หน้า *ผู้ให้บริการ AI*): Claude, OpenAI, OpenRouter, Google Gemini, ThaiLLM (`https://thaillm.or.th/api/v1`),
  TokenMe (`https://api.tokenme.limited/api/v1`), Ollama, หรือ OpenAI-compatible อื่น ๆ
  - เปิด/ปิดผู้ให้บริการได้โดยไม่ต้องลบ, ปุ่ม *ทดสอบ / ดึงรายชื่อโมเดล* เรียก `/models` แล้วเพิ่มโมเดลใหม่แบบปิดไว้ก่อน
  - เลือกเปิดทีละโมเดล (มีช่องค้นหา) หรือเพิ่มชื่อโมเดลเองถ้าผู้ให้บริการไม่มี `/models`
- **แชต** (หน้า *ผู้ช่วย AI*): เลือกโมเดลได้ทุกข้อความ, เปิด/ปิดการใช้ tools
  - tool อ่านอย่างเดียวรันทันที; tool ที่แก้ไขระบบ → แสดงกล่อง **อนุมัติ / ไม่อนุมัติ** ก่อนรัน
  - บันทึกการรัน/การปฏิเสธลง `mgr_run_log` (หน้า *ประวัติ*) และ audit log เดิม
  - Claude: ส่ง content เดิม (รวม thinking block) กลับไปแบบไม่แก้เมื่อใช้โมเดลเดิม; สลับโมเดลกลางห้องได้ (แปลงเป็นรูปแบบกลาง)
  - ผลลัพธ์ tool ยาวเกิน 20,000 ตัวอักษรถูกตัด, วนได้สูงสุด 12 รอบต่อข้อความ

## สิ่งที่ทดสอบแล้ว
- ผู้ช่วย AI: ทดสอบกับผู้ให้บริการจำลอง (OpenAI-compatible + Anthropic) — ดึงโมเดล, key ผิด, เปิด/ปิด, วน tool,
  รออนุมัติ/อนุมัติ/ไม่อนุมัติ, ปิด tools, ส่ง thinking block กลับ, ไม่ส่ง raw ไปเบราว์เซอร์, เข้ารหัส key; หน้าเว็บโหลดผ่าน Apache ได้
- ตรวจแล้วว่า endpoint `/models` ของ ThaiLLM และ TokenMe ตอบแบบ OpenAI-compatible
- Proxmox tools ใช้งานกับเครื่องจริงแล้ว (list, snapshot, `pve_ct_check`, `pve_ct_run apt_upgrade`)

## งานถัดไปที่วางแผนไว้แล้ว (มีเอกสารแยก)
- **TP-Link Omada (WiFi controller ในเครื่อง / Cloud)** — ยังไม่เริ่ม แผนและขั้นตอนอยู่ที่ [docs/TODO-omada.md](docs/TODO-omada.md)
- **Ubiquiti UniFi (Network API ในเครื่อง + Site Manager API บน cloud)** — ยังไม่เริ่ม แผนอยู่ที่ [docs/TODO-unifi.md](docs/TODO-unifi.md)
  ทำคู่กับ Omada ได้ และมีแผน tool กลาง `wifi_find_client` ค้นข้าม controller
- **[ด่วน] งานค้างของเครื่อง Proxmox เก่า/ใหม่** — เครื่องใหม่ยังไม่มี backup, อัปเกรด PVE 8 → 9 ของเครื่องเก่า,
  เคลียร์เครื่องที่ย้ายแล้ว/ซ้ำ อยู่ที่ [docs/TODO-ve-pve.md](docs/TODO-ve-pve.md)
- **pfSense** — วิธีเชื่อมต่อ, tools ที่มี, ปัญหาที่รู้แล้ว และ tools ที่ควรเพิ่ม อยู่ที่ [docs/pfsense.md](docs/pfsense.md)

## ยังไม่ได้ทดสอบ / งานค้าง
- [ ] ผู้ช่วย AI กับ API จริงของแต่ละผู้ให้บริการ (ต้องใส่ key) — โดยเฉพาะโมเดลไทยขนาด 8B อาจไม่รองรับ tool calling
      (ถ้าโมเดลตอบ error เรื่อง tools ให้ปิดช่อง *ใช้ tools ของ infra*)
- [ ] ยังไม่มี streaming: ข้อความรอจนจบทั้งรอบ (ตั้ง `set_time_limit(600)`; ถ้าอยู่หลัง proxy ให้เพิ่ม timeout ด้วย)
- [ ] RADIUS / pfSense tools ยังไม่ได้ทดสอบกับระบบจริง
- [x] tool ดูสถานะ backup (`pve_backup_status`) / ดู-ลบ snapshot (`pve_snapshots`, `pve_snapshot_delete`)
- [x] อุปกรณ์เครือข่าย: pfSense หลายเครื่อง + TP-Link Omada + UniFi (หน้า admin › อุปกรณ์เครือข่าย) — **ยังไม่ได้ทดสอบกับอุปกรณ์จริง**
- [x] เปิด/ปิด tool รายตัว (หน้า admin › เปิด/ปิด tool → `DISABLED_TOOLS`) · Proxmox tool เพิ่มเป็น 44 ตัว (ทดสอบตัวอ่านกับเครื่องจริงแล้ว;
      pve_node_updates / pve_node_syslog / pve_storage_content ต้องเพิ่มสิทธิ์ token: Sys.Modify, Sys.Syslog, Datastore.Audit)
- [x] ผู้ช่วย AI กับโมเดลเล็ก (เช่น 8B / 16k token): จำขนาด context จาก error อัตโนมัติ (`mgr_ai_models.context_window`), ย่อผล tool
      เป็นตาราง + สรุปจำนวน, ตัดประวัติเก่า, ส่งเฉพาะ tool ที่เกี่ยวกับคำถาม และแบ่งงานเป็นขั้นก่อนทำ (`src/Admin/AiContext.php`)
- [x] UniFi: `unifi_offline_since`, `unifi_events` (system-log v2), `unifi_restart_batch` (รีสตาร์ทเป็นชุดอัตโนมัติ — ทดสอบกับ fake server เท่านั้น),
      `unifi_wait_device`, firmware tools · เวลาทั้งระบบใช้ `TIMEZONE` (ค่าเริ่มต้น Asia/Bangkok — php.ini ของ XAMPP ตั้ง Europe/Berlin)
- [x] 2FA (TOTP — Google/Microsoft Authenticator ฯลฯ) เปิด/ปิดได้ที่หน้า บัญชีผู้ใช้ ถามทั้งตอนล็อกอิน admin และ OAuth ของ Claude
      มีรหัสสำรอง 8 ชุด (hash) · secret เข้ารหัสด้วย `logs/ai-secret.key` (ไฟล์นี้หาย = ต้องปิด 2FA ทาง DB:
      `UPDATE mgr_users SET totp_secret=NULL WHERE username='…'`) · QR สร้างในเครื่องด้วย `src/Admin/Qr.php`
- [x] หน้า admin ออกแบบใหม่: เมนูข้างแยกหมวด, คำอธิบายซ่อนไว้ (ปุ่ม "? คำอธิบาย" มุมขวาบน จำค่าใน localStorage)
      ข้อความอธิบายใหม่ให้ใส่ class `help` จะถูกซ่อนอัตโนมัติ
- [ ] ไฟร์วอลล์ของเครื่อง Proxmox: พอร์ต 22/8006/8007 ควรจำกัด IP (ทำแยกอย่างระวัง อย่าล็อกตัวเองออก)

## การดูแลระบบที่ทำไปแล้ว (นอกโค้ด)
- ติดตั้ง Proxmox Backup Server บนเครื่อง Proxmox ตัวใหม่ เป็นที่เก็บ backup ของเครื่องเก่า (datastore `ve-backup`,
  prune 7 วัน/4 สัปดาห์/3 เดือน, verify รายสัปดาห์, token สิทธิ์ `DatastoreBackup` อย่างเดียว) + งาน backup รายวัน 01:00
- ทิศกลับ (เครื่องใหม่ → เครื่องเก่า) ยังไม่ได้ทำ: apt repo ของเครื่องเก่าแก้เป็น no-subscription แล้ว พร้อมติดตั้ง PBS 3
  (ขั้นตอนอยู่ใน [docs/TODO-ve-pve.md](docs/TODO-ve-pve.md))
- เครื่องเก่ายังเป็น Proxmox VE 8 ซึ่ง**หมดซัพพอร์ตแล้ว** (2026-08-31) — อัปเกรดเป็น 9 หลัง backup ทำงานครบ

## ไฟล์ที่ห้าม commit (อยู่ใน .gitignore แล้ว)
`config.php` (token, รหัสผ่าน DB, Proxmox token), `logs/` (SSH private key, `ai-secret.key`, audit log), `.mcp.json`
ถ้า `logs/ai-secret.key` หาย API key ทุกตัวที่บันทึกไว้จะถอดรหัสไม่ได้ — ต้องใส่ key ใหม่
