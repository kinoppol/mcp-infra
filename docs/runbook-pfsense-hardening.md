# Runbook: ปรับไฟร์วอลล์ pfSense ให้ปลอดภัยขึ้น

ใช้ได้กับ pfSense ทุกเครื่อง (ทำครั้งแรกกับเครื่อง `tbc` ตามผลตรวจวันที่ 2026-12-06)
ขั้นตอนเรียงตามความเสี่ยงจากสูงไปต่ำ ทำทีละข้อแล้วทดสอบก่อนไปข้อถัดไป

> ⚠️ repo นี้เป็น public — ห้ามใส่ IP จริง ชื่อโดเมน หรือ key ลงไฟล์นี้ ใช้ชื่อ alias แทน
> ⚠️ ทุกขั้นตอนเป็นงานแก้ไขระบบ ต้องได้รับอนุมัติจากผู้ดูแลก่อนทุกครั้ง
> ⚠️ ข้อกำหนด: ต้องจัดการไฟร์วอลล์ได้จากเครือข่ายอื่นในประเทศ (เน็ตมือถือ, บ้าน, หน่วยงานอื่น) — ห้ามผูกกับ IP ของ ISP เจ้าเดียว

## สรุปผลตรวจ (tbc)

| ระดับ | เรื่อง |
|---|---|
| 🔴 | หน้าเว็บ pfSense เปิดจาก WAN ให้ทุกต้นทาง และเป็น HTTP ล้วน |
| 🔴 | rule บน WAN อนุญาตทุกโปรโตคอลเข้า `LAN address` ของไฟร์วอลล์ |
| 🔴 | ขา UNINET (ตอนนี้ link down) มี rule any → any ขาเข้า — เปิดทั้งเครือข่ายทันทีที่สายกลับมา |
| 🔴 | port forward หน้าเว็บ Proxmox และช่วงพอร์ต SSH จำนวนมาก เปิดให้ทุกต้นทาง |
| 🔴 | FreePBX เปิด SIP/RTP ให้ทุกต้นทาง (เสี่ยง toll fraud) |
| 🟠 | ทุก VLAN ตั้ง any → any — ไม่มีการแบ่งเครือข่าย |
| 🟠 | มี VLAN หนึ่งใช้ช่วง IP สาธารณะของหน่วยงานอื่นเป็นวงภายใน |
| 🟡 | rule ซ้ำ/ไม่มีผล 4 ข้อ, port forward ที่ปิดค้างไว้ 1 ข้อ, alias ที่ช่อง address ว่าง |
| ⚪ | rule ไม่มีคำอธิบาย, ไม่เปิด log, ใช้บัญชี admin ร่วมกันจากหลายที่ |

ตรวจซ้ำได้ด้วยผู้ช่วย AI หรือ tool: `pf_firewall_rules`, `pf_nat_port_forwards`, `pf_aliases`, `pf_interfaces`

---

## ขั้นที่ 0 — เตรียมก่อนแก้ (ห้ามข้าม)

1. **สำรอง config:** Diagnostics › Backup & Restore › Download configuration as XML เก็บไว้นอกเครื่อง
2. **เตรียมทางเข้าสำรอง:** ต้องมีคนเข้าถึงไฟร์วอลล์จากฝั่ง LAN ได้ (หรือ console) ระหว่างแก้ เผื่อล็อกตัวเองออก
3. **ตั้งเวลาย้อนกลับ (แนะนำ):** ถ้าแก้จากภายนอก ให้เปิด SSH session ค้างไว้และรู้คำสั่ง `pfctl -d` (ปิด filter ชั่วคราว) หรือเตรียม restore config ไว้
4. ทำนอกเวลาใช้งานหลัก — การแก้ rule ตัด state บางส่วน ผู้ใช้อาจหลุดชั่วครู่

## ขั้นที่ 1 — สร้าง alias ต้นทางที่อนุญาต

จะใช้ alias เหล่านี้แทน "any" ในทุก rule ที่เปิดหน้าจัดการ

### 1.1 GeoIP ประเทศไทย (`GEO_TH`) — ตามข้อกำหนดจัดการจากเครือข่ายในประเทศได้
1. System › Package Manager › Available Packages → ติดตั้ง **pfBlockerNG**
2. สมัคร MaxMind GeoLite2 (ฟรี) เพื่อเอา license key
3. Firewall › pfBlockerNG › IP › MaxMind GeoIP → ใส่ license key → Save
4. Firewall › pfBlockerNG › IP › GeoIP › Asia → เลือก **Thailand**, Action = **Alias Native** → Save
5. Firewall › pfBlockerNG › Update → Run → ตรวจว่ามี alias `pfB_Asia_v4` (หรือชื่อที่ตั้ง) ใน Firewall › Aliases และมีข้อมูล
6. ตรวจว่าอัปเดตอัตโนมัติ (Cron settings ใน pfBlockerNG › General)

### 1.2 เครือข่ายของหน่วยงาน (`MGMT_ORG`)
- Firewall › Aliases › Add → Type: Network
- ใส่ IP/วงของหน่วยงาน, IP ของเซิร์ฟเวอร์ MCP, และเครือข่ายอื่นที่ต้องเข้าจัดการเป็นประจำ (ใส่คำอธิบายทุกบรรทัด)

### 1.3 รวมเป็น alias เดียว (`MGMT_ALLOWED`)
- Type: Network → ใส่ `GEO_TH` และ `MGMT_ORG` เป็นสมาชิก
- ทุก rule ในขั้นต่อไปใช้ `MGMT_ALLOWED` เป็นต้นทาง ปรับรายชื่อภายหลังได้ที่เดียว

> 🔎 ทดสอบ: Diagnostics › Tables → เลือก `MGMT_ALLOWED` ต้องเห็นรายการ IP (ถ้าว่าง rule จะบล็อกทุกคน)

## ขั้นที่ 2 — หน้าเว็บ pfSense

1. **เปิด HTTPS:** System › Advanced › Admin Access → Protocol = **HTTPS** (พอร์ตเดิมได้) → Save
   - หน้าที่เปิดค้างจะหลุด ให้เปิดใหม่ด้วย `https://`
   - แก้ URL ในหน้า admin › อุปกรณ์เครือข่ายของ MCP เป็น `https://` (ไม่ต้องติ๊กตรวจใบรับรองถ้าเป็น self-signed)
2. **จำกัดต้นทาง:** Firewall › Rules › WAN → rule "Allow remote management from anywhere via web" (ไปที่พอร์ตหน้าเว็บ)
   - Source: เปลี่ยนจาก any เป็น `MGMT_ALLOWED`
   - Description: `MGMT: webGUI จากเครือข่ายที่อนุญาต`
   - ติ๊ก **Log packets that are handled by this rule**
3. ทดสอบจากเน็ตมือถือ (ในประเทศ) ว่ายังเข้าได้ และกด **ทดสอบ** ในหน้า admin ของ MCP ว่ายังผ่าน
4. **ลบ rule WAN → `LAN address` (ทุกโปรโตคอล)** — rule ที่สองที่ใช้คำอธิบาย "Allow remote management..." ปลายทางเป็น LAN address
5. **REST API:** System › REST API › Settings → Allowed Interfaces เลือกเฉพาะขาที่ MCP เข้ามา · แท็บ Access List ใส่เฉพาะ IP ของ MCP

## ขั้นที่ 3 — ขา UNINET (ทำก่อนสายกลับมา)

1. Firewall › Rules › UNINET → **ลบ rule any → any (IPv4+IPv6)**
2. rule ที่เปิดหน้าเว็บ → Source เปลี่ยนเป็น `MGMT_ALLOWED` แบบเดียวกับ WAN (ปลายทางควรเป็น `UNINET address` ไม่ใช่ `WAN address`)
3. Interfaces › UNINET → ติ๊ก **Block private networks** และ **Block bogon networks** (ถ้าเป็นสายอินเทอร์เน็ตที่ได้ IP สาธารณะ)
4. ถ้าต้องการ port forward ผ่าน UNINET ให้สร้างใหม่แยกต่อบริการ ด้วยต้นทางที่จำกัดเหมือนขั้นที่ 4

## ขั้นที่ 4 — Port forward (Firewall › NAT › Port Forward)

ทุกรายการ: เปิดแก้ → **Source** = `MGMT_ALLOWED` (หรือ alias เฉพาะบริการ) → ใส่ **Description** → Filter rule association ปล่อยเป็น "Add associated filter rule" เพื่อให้ rule ใน WAN เปลี่ยนตาม

| บริการ | ทำอย่างไร |
|---|---|
| หน้าเว็บ Proxmox (ทุกรายการที่ชี้ไปพอร์ต 8006 และพอร์ต 9443) | Source = `MGMT_ALLOWED` · ระยะยาวควรเลิกเปิดตรง ใช้ VPN (ขั้นที่ 7) |
| ช่วงพอร์ต SSH ไปยังเครื่อง container | ตรวจว่าพอร์ตไหนยังใช้อยู่ ลดช่วงให้เหลือเท่าที่ใช้ · Source = `MGMT_ALLOWED` · ปลายทางให้รับเฉพาะ SSH key (`PasswordAuthentication no`) |
| พอร์ต SSH เดี่ยว 2 รายการ | เหมือนข้างบน · ใส่คำอธิบายว่าเป็นของเครื่องไหน |
| เว็บพอร์ต 80 | ถ้าเป็นเว็บสาธารณะคง Source = any ได้ แต่ใส่คำอธิบาย · ถ้าไม่ใช้แล้วให้ปิด |
| รายการที่ disabled อยู่ (พอร์ต 80 ไปอีกเครื่อง) | ลบ |

### FreePBX (SIP/RTP)
1. สร้าง alias `SIP_TRUNK` = IP ของผู้ให้บริการ SIP trunk (ขอจากผู้ให้บริการ)
2. port forward SIP → Source = `SIP_TRUNK` (+ `MGMT_ALLOWED` ถ้ามีโทรศัพท์ภายนอกที่ลงทะเบียนเข้ามา)
3. RTP คงไว้ได้ แต่ถ้าผู้ให้บริการระบุช่วง IP ให้จำกัดด้วย
4. หน้าเว็บ FreePBX → Source = `MGMT_ALLOWED`
5. ใน FreePBX: เปิด **Responsive Firewall** และ **Intrusion Detection (fail2ban)**, ตั้งรหัส extension ให้ยาว, ปิดการโทรต่างประเทศถ้าไม่ใช้

> 🔎 ทดสอบ: โทรเข้า–ออกได้ทั้งสองทาง, เสียงได้ยินทั้งสองฝั่ง

## ขั้นที่ 5 — ลบ rule ที่ซ้ำหรือไม่มีผล

| ขา | rule | เหตุผล |
|---|---|---|
| WAN | pass ไป `WAN address` พอร์ต 80 (ไม่มีคำอธิบาย) | ซ้ำกับ rule ที่ port forward สร้างให้ |
| LAN | ต้นทาง alias `Canyouseeme` → UNINET | ต้นทางเป็น IP ภายนอก ไม่มีทางมาจาก LAN |
| LAN | any → `LAN address` พอร์ตหน้าเว็บ | ซ้ำกับ anti-lockout / default allow LAN |
| OPT10 | ต้นทาง `LAN net` (คำอธิบาย "Default allow LAN to any rule") | ต้นทางผิดขา ไม่ตรงกับ traffic ใด |

แล้ว Firewall › Aliases → ลบ alias `Canyouseeme` (ช่อง address ว่าง ใส่ IP ไว้ใน description)

## ขั้นที่ 6 — แบ่งเครือข่าย VLAN (วางแผนก่อน ทำทีละ VLAN)

ตอนนี้ทุก VLAN (OPT1–OPT12) เป็น any → any

1. ทำตารางว่าแต่ละ VLAN คืออะไร (ผู้ใช้, WiFi, กล้อง, โทรศัพท์, เซิร์ฟเวอร์, จัดการอุปกรณ์) และต้องเข้าถึงอะไรบ้าง
2. สร้าง alias `RFC1918` = `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`
3. สร้าง alias บริการกลางที่ทุกวงต้องใช้ เช่น `SVC_SHARED` (DNS ภายใน, RADIUS, เครื่องพิมพ์)
4. ตั้ง rule ของ VLAN ผู้ใช้ตามลำดับนี้ (บนลงล่าง):
   1. pass → `This Firewall` พอร์ต 53 (DNS) — DHCP pfSense อนุญาตเองอยู่แล้ว
   2. pass → `SVC_SHARED` (เฉพาะพอร์ตที่ใช้)
   3. block → `This Firewall` (กันหน้าเว็บ/SSH ของไฟร์วอลล์) — log
   4. block → `RFC1918` (กันวิ่งข้าม VLAN) — log
   5. pass → any (ออกอินเทอร์เน็ต)
5. VLAN จัดการอุปกรณ์/เซิร์ฟเวอร์: อนุญาตเฉพาะจาก VLAN ของผู้ดูแล
6. ทำทีละ VLAN เริ่มจากวงที่มีผู้ใช้น้อย ดู log ที่ถูกบล็อก 1–2 วัน แล้วค่อยเพิ่มข้อยกเว้น
7. **VLAN ที่ใช้ช่วง IP สาธารณะของหน่วยงานอื่น** → วางแผนย้ายเป็นวงภายใน (10.x หรือ 172.16.x) — ต้องแก้ DHCP, IP ตายตัวของอุปกรณ์ และ rule ที่อ้างถึงวงนี้ ทำพร้อมแจ้งผู้ใช้ล่วงหน้า

## ขั้นที่ 7 — ระยะยาว

- **VPN แทนการเปิดพอร์ต:** ติดตั้ง WireGuard (หรือ OpenVPN) บน pfSense → เปิดพอร์ต VPN พอร์ตเดียว (Source = `MGMT_ALLOWED`) → ปิด port forward หน้าเว็บ Proxmox / SSH ทั้งหมด
- **บัญชีรายคน:** System › User Manager สร้าง user ให้ผู้ดูแลแต่ละคน, ปิดการใช้ `admin` ร่วมกัน, เปิด TOTP ถ้าใช้ได้
- **user ของ MCP:** สร้าง user `mcp` สิทธิ์เท่าที่จำเป็น → ออก API key ใหม่ให้ user นี้ → แทน key เดิมที่ผูกกับ admin ในหน้า admin › อุปกรณ์เครือข่าย → ลบ key เดิม
- **คำอธิบายและ log:** ทุก rule ต้องมี description บอกว่าเปิดให้ใคร/เพื่ออะไร/ใครขอ · เปิด log กับ rule ที่รับจาก WAN
- **ส่ง log ออก:** Status › System Logs › Settings → Remote logging ไปยังเครื่องเก็บ log
- **ทบทวนทุก 3 เดือน:** ให้ผู้ช่วย AI ตรวจด้วย `pf_firewall_rules` + `pf_nat_port_forwards` แล้วเทียบกับเอกสารนี้

## เช็กลิสต์

- [ ] 0 สำรอง config + ทางเข้าสำรอง
- [ ] 1 alias `GEO_TH`, `MGMT_ORG`, `MGMT_ALLOWED` (ตรวจใน Diagnostics › Tables)
- [ ] 2 HTTPS + จำกัดหน้าเว็บ + ลบ rule WAN → LAN address + จำกัด REST API
- [ ] 3 UNINET: ลบ any → any
- [ ] 4 port forward: Proxmox, SSH, FreePBX จำกัดต้นทาง · ลบรายการที่ปิดค้าง
- [ ] 5 ลบ rule ซ้ำ 4 ข้อ + alias `Canyouseeme`
- [ ] 6 แบ่ง VLAN (ทีละวง) + แผนย้ายวง IP สาธารณะ
- [ ] 7 VPN, บัญชีรายคน, user `mcp`, remote log
