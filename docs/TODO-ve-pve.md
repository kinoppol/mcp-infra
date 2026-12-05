# TODO — งานค้างหลังย้าย RMS จากเครื่อง `ve` ไป `pve` และระบบ backup

สถานะตรวจล่าสุด: 2026-12-05 23:35 (ผ่าน API token แบบอ่านอย่างเดียว)
- `ve` = เครื่องเก่า Proxmox VE 8 (bookworm) · `pve` = เครื่องใหม่ Proxmox VE 9 (trixie) + PBS 4 ติดตั้งร่วม
- RMS ตัวจริงอยู่บน `pve` แล้ว (LXC 101 `rvc.rms`) · VM 100 `RMS` บน `ve` ปิดอยู่และถูกยกเว้นจากงาน backup
- งาน backup `ve` → PBS บน `pve` (storage `pbs-pve`, datastore `ve-backup`) ทุกวัน 01:00 ทุกเครื่องยกเว้น 100
  รอบแรกเริ่ม 2026-12-05 23:11 (สั่งรันเอง) ไม่มี error ถึงตอนตรวจ (ทำถึง CT 121)

> ห้ามใส่ IP จริง, token secret หรือรหัสผ่านลงไฟล์นี้ (repo เป็น public)

## 1. [ด่วน] Backup ของเครื่อง `pve` — ตอนนี้ไม่มีเลย
เครื่องบน `pve`: LXC 100 `rvc.web`, 101 `rvc.rms` (ดิสก์ 540 GB ใช้จริง ~108 GB), 102 `rvc.proxy`, 104 `vec.pds`, VM 103 (ปิดอยู่)
มีแค่ snapshot บนดิสก์เดียวกัน → ดิสก์ `pve` เสีย = RMS หาย

**ทำแล้ว 2026-12-06 00:00–00:05** (ผ่าน SSH ตาม runbook): LV `pve/pbsstore` 400G → `/mnt/pbs`, PBS 3.4.9,
datastore `pve-backup`, prune/verify, token `pve@pbs!backup`, storage `pbs-ve` บน `pve`, งาน 03:00 · รอบแรกเริ่ม 00:05 (log `/root/vzdump-first-pbs-ve.log` บน `pve`)

แผน (ทิศกลับ `pve` → `ve`):  — **คำสั่งพร้อมจุดตรวจทีละขั้นอยู่ที่ [runbook-pve-backup.md](runbook-pve-backup.md)**
- [x] ตรวจพื้นที่บน `ve`: `local-lvm` (thin, ~3.8 TB ใช้ ~12%) → สร้าง LV แยก เช่น `pve/pbsstore` ~300–400 GB, ฟอร์แมต ext4, mount `/mnt/pbs`
      (ทำแบบเดียวกับที่ทำบน `pve` — ดูส่วน "การดูแลระบบที่ทำไปแล้ว" ใน HANDOFF.md)
- [x] ติดตั้ง **PBS 3** บน `ve` (bookworm) — repo ของ `ve` แก้เป็น no-subscription แล้ว จึงติดตั้งได้
      (เมื่ออัปเกรด `ve` เป็น PVE 9 ภายหลัง ต้องอัปเกรด PBS 3 → 4 ตามไปด้วย)
- [x] สร้าง datastore เช่น `pve-backup`, prune-job (7 วัน / 4 สัปดาห์ / 3 เดือน), verify-job รายสัปดาห์
- [x] สร้าง user `pve@pbs` + token `pve@pbs!backup` → ACL `DatastoreBackup` บน `/datastore/pve-backup`
      **ต้องให้สิทธิ์ทั้ง user และ token** (สิทธิ์จริง = ส่วนที่ซ้อนกัน — ครั้งก่อนลืมใส่ให้ user แล้วได้ "Cannot find datastore")
- [x] บน `pve`: `pvesm add pbs pbs-ve --server <ve> --datastore pve-backup --username pve@pbs!backup --fingerprint …`
- [x] งาน backup รายวัน (เวลาไม่ชนกับ 01:00 ของ `ve` เช่น 03:00) ทุกเครื่องบน `pve` โหมด snapshot
- [ ] รันครั้งแรกเอง ตรวจว่า `rvc.rms` สำเร็จ แล้วลอง **restore ทดสอบ** 1 เครื่องเป็น VMID ใหม่ (ไม่ทับของจริง)
- [x] เก็บ secret ไว้นอก git และลบไฟล์ชั่วคราวหลังใช้ (secret ส่งตรงจาก ve ไป pve ไม่ได้บันทึกเป็นไฟล์)

## 2. ตรวจผล backup รอบแรกของ `ve`
- [ ] ดูว่างานที่เริ่ม 2026-12-05 23:11 จบ OK ครบทุกเครื่อง และรอบ 01:00 วันถัดไปทำงานเอง
- [ ] ดูขนาด datastore `ve-backup` บน `pve` (ขณะตรวจใช้ ~12 GB จาก ~400 GB) ประเมินว่าพอเก็บตาม prune หรือไม่
- [ ] ลอง restore ทดสอบ 1 CT จาก `ve-backup` ไปเป็น VMID ใหม่บน `pve` แล้วลบทิ้ง
- [ ] token API ของ `ve` ที่ระบบนี้ใช้ อ่านรายการ backup ใน `pbs-pve` และ `apt/update` ไม่ได้ (ได้รายการว่าง/null)
      → ถ้าต้องการให้ tool ตรวจได้ ให้เพิ่มสิทธิ์อ่าน (`Datastore.Audit` บน `/storage/pbs-pve`, `Sys.Audit` บน `/nodes/ve`) — ต้องให้ผู้ดูแลอนุมัติ

## 3. อัปเกรด `ve` จาก PVE 8 → 9 (PVE 8 หมดซัพพอร์ตแล้ว 2026-08-31)
- [ ] ทำหลังข้อ 2 (มี backup ครบและทดสอบ restore แล้ว)
- [ ] ติดตั้งอัปเดตของ PVE 8 ให้ล่าสุดก่อน (`apt update && apt full-upgrade`) — repo ถูกแก้แล้ว
- [ ] รัน `pve8to9 --full` แก้ทุก warning/fail
- [ ] เปลี่ยน repo เป็น trixie (Debian + PVE + ceph ถ้ามี) แล้ว `apt full-upgrade` ตามคู่มือทางการ
      <https://pve.proxmox.com/wiki/Upgrade_from_8_to_9>
- [ ] ทำในช่วงเวลาที่หยุดบริการได้ (เครื่องบน `ve` ~35 ตัวจะรีบูต) และมีคนเข้าถึง console ของเครื่องได้
- [ ] ถ้าติดตั้ง PBS 3 บน `ve` ไว้แล้ว (ข้อ 1) ต้องอัปเกรดเป็น PBS 4 ด้วย

## 4. [พักไว้] เคลียร์เครื่องบน `ve` (ผู้ดูแลต้องตัดสินใจ — ห้ามลบเองโดยไม่ได้รับคำสั่ง)
> ผู้ดูแลสั่งพักไว้ก่อน (2026-12-05) — ยังไม่ต้องลบหรือเคลียร์เครื่องที่ซ้ำ/ปิดอยู่ และไม่ต้องเพิ่ม exclude ในงาน backup
- [ ] **VM 100 `RMS`** (ปิดอยู่, ดิสก์ตั้งไว้ 1 TB): ยืนยันว่า RMS บน `pve` ใช้งานครบ → ตัดสินใจเก็บ backup สุดท้ายหรือไม่
      (datastore `ve-backup` มี ~400 GB อาจไม่พอ — ตรวจขนาดข้อมูลจริงก่อน หรือเก็บแบบ vzdump ไฟล์ไว้ที่อื่น) → ผู้ดูแลลบเอง
- [ ] **อาจซ้ำกับของที่ย้ายแล้ว** (ยังเปิดทั้งคู่):
  - LXC 106 `Proxy` บน `ve` ↔ LXC 102 `rvc.proxy` บน `pve`
  - LXC 118 `rms-nt` บน `ve` — เกี่ยวข้องกับ RMS ที่ย้ายแล้วหรือไม่
- [ ] **เครื่องที่ปิดอยู่** บน `ve`: LXC 104 `t2` (ดิสก์ 512 GB), LXC 107 `gitlab`, LXC 132 `vec.stdts` — ยังใช้หรือไม่
      ถ้าเลิกใช้: backup ครั้งสุดท้าย → ลบ (ตอนนี้ถูก backup ทุกวันโดยไม่จำเป็น หรือเพิ่มใน `exclude` ของงาน backup)
- [ ] พื้นที่ `local` (`/var/lib/vz`) ของ `ve` ใช้ 80% (~14.8 GB ว่าง) → ดู `du -sh /var/lib/vz/dump /var/lib/vz/template/*`
      ลบ backup ไฟล์เก่า / ISO ที่ไม่ใช้ (ดูก่อนลบ และให้ผู้ดูแลยืนยัน)

## 5. งานอื่นที่เกี่ยวข้อง
- [x] ลบไฟล์ `logs/ve-pbs-setup.txt` (ผู้ดูแลลบแล้ว 2026-12-06) บนเครื่องที่รัน MCP server (มี secret ของ PBS token `ve@pbs!backup`)
      ตรวจแล้ว 2026-12-05: storage `pbs-pve` และงาน backup บน `ve` ตั้งเสร็จแล้ว ไฟล์ไม่จำเป็นอีก — ผู้ดูแลลบเอง
- [x] ตั้ง SSH ให้ `ve` ในหน้า admin › Proxmox (2026-12-06)
- [ ] อัปเดตความปลอดภัย LXC บน `ve` แบบที่ทำกับ `pve` (snapshot ก่อน → `apt_upgrade`)
- [ ] ดิสก์ RAID (PERC H330) บน `ve` แสดงสุขภาพ UNKNOWN ใน GUI → ตรวจด้วยเครื่องมือของ controller (เช่น `perccli`) หรือ iDRAC
- [x] เพิ่ม tool `pve_backup_status` (งาน backup, งาน vzdump ล่าสุด, เครื่องที่ไม่มี/เก่าเกิน) + `pve_snapshots` / `pve_snapshot_delete`
      ทดสอบแล้ว: `pve` ไม่มีงาน backup เลย (ยืนยันข้อ 1) · `ve` มีงาน 01:00 ไป `pbs-pve` exclude 100
      แต่ token ปัจจุบันอ่านรายการ backup/งาน vzdump ไม่ได้ → tool รายงานเป็น `unknown` จนกว่าจะเพิ่มสิทธิ์ตามข้อ 2
- [ ] จำกัด IP ที่เข้าพอร์ต 22 / 8006 / 8007 ของทั้งสองเครื่อง (ทำอย่างระวัง อย่าล็อกตัวเองออก)

## ข้อสังเกตสำหรับ session ถัดไป
- tool `infra` ที่เชื่อมใน Claude Code อาจเป็น schema เก่าที่ไม่มีพารามิเตอร์ `host` → เรียกแล้วได้ "มี Proxmox หลายเครื่อง ต้องระบุ host"
  ให้ reconnect MCP server หรือเรียก tool ผ่าน HTTP (`tools/call` พร้อม `host`) แทน
- งานที่แก้ไขระบบ (สร้าง storage, ติดตั้งแพ็กเกจ, ลบเครื่อง, แก้สิทธิ์) ต้องได้รับอนุมัติจากผู้ดูแลก่อนทุกครั้ง
