# Cisco Small Business switch (Sx250 / Sx350 / Sx550) — tool `sg_*`

ใช้ SSH + CLI ด้วย key เท่านั้น (OpenSSH ส่งรหัสผ่านแบบอัตโนมัติไม่ได้ และไม่เก็บรหัสผ่านใน config)
หน้าเว็บของสวิตช์ใช้ไม่ได้: หน้าแก้ไขเปิดเป็น popup ใน iframe และ URL มี session token ที่เปลี่ยนทุกครั้งที่ล็อกอิน

ทดสอบกับ: SG350-28 firmware 2.5.5.47 (core switch site 1, 10.0.0.6) — tool อ่านทุกตัวทดสอบกับเครื่องจริงแล้ว ·
tool แก้ไขทดสอบเฉพาะโหมดแผน (ไม่ส่ง `confirm`) — ลองกับพอร์ตที่ไม่สำคัญก่อนใช้จริง ·
ต่อ SSH ครั้งละ ~2–3 วินาที (ทุก tool เปิด session ใหม่)

## 1. ฝั่งเครื่อง MCP
```sh
ssh-keygen -t rsa -b 2048 -N "" -C mcp-cisco-sg -f logs/cisco_sg_rsa   # firmware 2.5 รับ RSA เท่านั้น
chown www-data: logs/cisco_sg_rsa* && chmod 600 logs/cisco_sg_rsa
cut -d' ' -f2 logs/cisco_sg_rsa.pub | fold -w 100                      # ใช้ใน key-string row ด้านล่าง
```
- เครื่อง MCP ต้องมี `ssh` (OpenSSH client) และ PHP เปิด `proc_open`
- firmware 2.5.x รองรับแค่ `diffie-hellman-group14-sha1` และ host key `ssh-rsa` — tool เปิด algorithm เหล่านี้ให้เองเฉพาะการเชื่อมต่อนี้
- host key ของสวิตช์ถูกจำไว้ที่ `logs/known_hosts` ครั้งแรกที่ต่อ (ถ้ารีเซ็ตสวิตช์ต้องลบบรรทัดเดิมออก)

## 2. ฝั่งสวิตช์ (ครั้งเดียว ผ่าน SSH ด้วยบัญชีผู้ดูแล)
พิมพ์ทีละบรรทัด — **อย่าวางคอมเมนต์ภาษาไทยลง CLI** (terminal จะแสดงผลเพี้ยน) และพิมพ์ `write memory` + `Y` เอง
```
configure terminal
username mcp privilege 15 password <รหัสยาวแบบสุ่ม ไม่ต้องจำ>
ip ssh password-auth
ip ssh pubkey-auth auto-login
crypto key pubkey-chain ssh
user-key mcp rsa
key-string row <บรรทัดที่ 1 จาก fold>
key-string row <บรรทัดที่ 2>
key-string row <บรรทัดที่ 3>
key-string row <บรรทัดที่ 4>
exit
exit
end
write memory
```
- **พิมพ์/วางทีละบรรทัด รอ prompt ก่อน** — วางหลายบรรทัดพร้อมกัน CLI จะกินตัวอักษรต้นบรรทัด (`crypto` → `pto`) แล้วคำสั่งไม่เข้า
- **ระวังล็อกตัวเองออก:** เมื่อเปิด `ip ssh pubkey-auth` แล้ว SSH ด้วยรหัสผ่านของบัญชีอื่นอาจใช้ไม่ได้ (`Permission denied (publickey)`)
  → เปิด `ip ssh password-auth` ไว้ด้วย หรือแก้ทางหน้าเว็บ HTTPS: Security › SSH Server › SSH User Authentication
  (ตั้ง user key ทางหน้าเว็บได้ที่ตาราง SSH User Key Table ในหน้าเดียวกัน)
- `auto-login` = ล็อกอินด้วย key แล้วเข้า CLI เลย ไม่ถาม `User Name:` ซ้ำ (ถ้าไม่ตั้ง tool จะแจ้ง error นี้)
- ตรวจ: `show crypto key pubkey-chain ssh` ต้องเห็น user `mcp` และ fingerprint

## 3. เพิ่มในหน้า admin › อุปกรณ์เครือข่าย › Cisco SG
- SSH: `ssh://10.0.0.6` · Username: `mcp`
- **Private key:** เปิดไฟล์ `cisco_sg_rsa` (ไม่ใช่ `.pub`) ด้วย Notepad แล้ววางทั้งหมดในช่อง Private key → บันทึกเป็น `logs/cisco_<ชื่อ>.key` สิทธิ์ 600 (ไม่อยู่ใน config.php)
  สร้าง key บนเครื่องไหนก็ได้ ไม่ต้องคัดลอกไฟล์ขึ้น server เอง · หลังบันทึก ฟอร์มแก้ไขแสดง public key ที่ต้องใส่ในสวิตช์
- ถ้าไม่วาง key ระบบใช้ `logs/cisco_sg_rsa` บนเครื่อง MCP
- หรือใส่ใน `config.php`: `'CISCO_SWITCHES' => ['core-site1' => ['url' => 'ssh://10.0.0.6', 'username' => 'mcp']]`
- กด **ทดสอบ** → ควรเห็นชื่อเครื่อง, รุ่น, firmware

## tools
| อ่าน | แก้ไข (ต้อง `confirm=true`) |
|---|---|
| sg_hosts, sg_system, sg_interfaces, sg_vlans (ระบุ port = โหมด/native/VLAN ที่ผ่าน), sg_mac_table, sg_neighbors (LLDP + CDP), sg_stp, sg_log, sg_config (`unsaved=true` = ส่วนที่ยังไม่ save), sg_show (คำสั่ง show ใดก็ได้) | sg_vlan_add, sg_vlan_remove, sg_port_set (description, เปิด/ปิดพอร์ต), sg_port_vlan (access/trunk, native, เพิ่ม/เอา VLAN ออก), sg_save |

- tool แก้ไขไม่ save อัตโนมัติ (ส่ง `save=true` หรือเรียก `sg_save`) — ถ้าแก้พลาด รีบูตสวิตช์ก็กลับเป็นค่าที่ save ไว้
- เรียกโดยไม่ส่ง `confirm` = แผน: ค่าปัจจุบันของพอร์ต/VLAN + คำสั่ง CLI ที่จะส่ง
- พอร์ตที่ description มี `uplink`, `core`, `pfsense`, `router`, `wan` ถูกกันไว้: ปิดพอร์ตหรือเปลี่ยนโหมด/native ต้องส่ง `allow_uplink=true` (เพิ่ม VLAN ได้เลย)
  → ตั้ง description ให้พอร์ต uplink ทุกพอร์ต
- CLI ตอบ `% ...` = ถือว่าล้มเหลว แจ้งคำสั่งและข้อความของสวิตช์กลับมา

## ปัญหาที่เจอแล้ว
- ตั้ง hostname ไม่ติดขณะ IP จัดการเป็น DHCP (ค่ากลับเป็น default) — ตั้ง IP static ก่อน
- ต่อ SSH จาก Windows ไม่ได้ "no matching key exchange method" → ใส่ `-o KexAlgorithms=+diffie-hellman-group14-sha1 -o HostKeyAlgorithms=+ssh-rsa -o PubkeyAcceptedAlgorithms=+ssh-rsa`
- ชื่อพอร์ตใน CLI ของ SG350-28 คือ `gi1`–`gi28` (ไม่ใช่ `gi1/0/1`) · หน้าเว็บแสดงเป็น `GE1`
