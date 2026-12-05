# Runbook — backup เครื่อง `pve` ไปเก็บที่ `ve` (TODO-ve-pve ข้อ 1)

ทิศทาง: `pve` (PVE 9) ──vzdump──▶ PBS 3 บน `ve` (PVE 8, bookworm) datastore `pve-backup`
ทิศเดิม `ve` → `pve` (ทุกวัน 01:00) ไม่ต้องแก้ ส่วนงานใหม่ตั้งไว้ 03:00 เพื่อไม่ให้ชนกัน

> ห้ามใส่ IP จริง, secret หรือ fingerprint จริงลงไฟล์นี้ (repo เป็น public) ตัวอย่างใช้ `<VE_IP>` แทน
> รันทีละบล็อก แล้วดูผลตาม **ตรวจ:** ให้ผ่านก่อนไปบล็อกถัดไป ถ้าผลไม่ตรงให้หยุดก่อน

เวลาที่ใช้โดยประมาณ: ตั้งค่า 30–45 นาที · backup รอบแรก 1–3 ชม. (RMS ~108 GB) · ทดสอบ restore 15–30 นาที
ไม่มีขั้นไหนต้องหยุดบริการ (backup โหมด snapshot)

---

## ส่วน A — บนเครื่อง `ve` (Shell ในหน้าเว็บ Proxmox ของ `ve` หรือ SSH เป็น root)

### A0. ตรวจก่อนเริ่ม (อ่านอย่างเดียว)
```bash
pveversion; . /etc/os-release; echo "$VERSION_CODENAME"
vgs; lvs pve/data
df -h /var/lib/vz
ss -ltnp | grep -E ':8007\b' || echo "port 8007 ว่าง"
grep -rh '^deb' /etc/apt/sources.list /etc/apt/sources.list.d/ 2>/dev/null
```
**ตรวจ:** เป็น `pve-manager/8.x` และ `bookworm` · `lvs pve/data` มี `Data%` ต่ำ (~12%) · port 8007 ยังว่าง ·
repo ของ PVE เป็น `pve-no-subscription` (ไม่มี enterprise ที่ยังเปิดอยู่)

### A1. สร้างพื้นที่เก็บ backup (thin LV 400 GB ใน pool `pve/data`)
```bash
lvcreate -V 400G -T pve/data -n pbsstore
mkfs.ext4 -L pbsstore /dev/pve/pbsstore
mkdir -p /mnt/pbs
echo 'LABEL=pbsstore /mnt/pbs ext4 defaults,noatime 0 2' >> /etc/fstab
systemctl daemon-reload && mount /mnt/pbs
df -h /mnt/pbs
```
**ตรวจ:** `df -h /mnt/pbs` เห็น ~393G ว่าง · `findmnt /mnt/pbs` แสดง `/dev/mapper/pve-pbsstore`

> thin pool จองแบบ over-provision ได้: ถ้า pool `pve/data` เต็ม 100% ดิสก์ของ **ทุก** VM/LXC บน `ve` จะเสียหาย
> ให้เฝ้า `lvs pve/data` (Data%) เป็นระยะ — ตอนนี้ใช้ ~12% ของ ~3.8 TB จึงยังเหลือมาก

### A2. ติดตั้ง Proxmox Backup Server 3
```bash
echo 'deb http://download.proxmox.com/debian/pbs bookworm pbs-no-subscription' > /etc/apt/sources.list.d/pbs.list
apt update
apt install -y proxmox-backup-server
systemctl is-active proxmox-backup proxmox-backup-proxy
proxmox-backup-manager versions
```
**ตรวจ:** ทั้งสอง service เป็น `active` · version ขึ้นต้นด้วย `3.` · `apt` ไม่ได้เสนอให้ถอด `proxmox-ve`
(ถ้า apt จะ **remove** แพ็กเกจของ PVE ให้ตอบ `n` แล้วหยุด)

### A3. datastore + prune + verify
```bash
proxmox-backup-manager datastore create pve-backup /mnt/pbs/pve-backup
proxmox-backup-manager prune-job create pve-backup-prune --store pve-backup --schedule daily \
  --keep-daily 7 --keep-weekly 4 --keep-monthly 3
proxmox-backup-manager verify-job create pve-backup-verify --store pve-backup --schedule 'sat 05:00' \
  --ignore-verified true --outdated-after 30
proxmox-backup-manager datastore list
proxmox-backup-manager prune-job list; proxmox-backup-manager verify-job list
```
**ตรวจ:** มี datastore `pve-backup` path `/mnt/pbs/pve-backup` · มี prune-job และ verify-job อย่างละ 1
(garbage collection ตั้งเองอัตโนมัติรายวัน — ดูได้ที่ GUI ของ PBS `https://<VE_IP>:8007` > Datastore > pve-backup)

### A4. user + token สิทธิ์ backup อย่างเดียว
```bash
proxmox-backup-manager user create pve@pbs --comment 'backup from pve'
proxmox-backup-manager user generate-token pve@pbs backup
```
**คัดลอกค่า `value` ที่แสดง (แสดงครั้งเดียว)** เก็บไว้ชั่วคราวในที่ปลอดภัย — ห้ามวางลงไฟล์ใน repo หรือแชต

```bash
# ต้องให้ทั้ง user และ token — สิทธิ์จริงคือส่วนที่ซ้อนกัน (ครั้งก่อนลืม user แล้วได้ "Cannot find datastore")
proxmox-backup-manager acl update /datastore/pve-backup DatastoreBackup --auth-id pve@pbs
proxmox-backup-manager acl update /datastore/pve-backup DatastoreBackup --auth-id 'pve@pbs!backup'
proxmox-backup-manager acl list
proxmox-backup-manager cert info | grep -i fingerprint
```
**ตรวจ:** `acl list` มี 2 แถว (`pve@pbs` และ `pve@pbs!backup`) role `DatastoreBackup` path `/datastore/pve-backup` ·
คัดลอก fingerprint ไว้ใช้ในส่วน B

---

## ส่วน B — บนเครื่อง `pve`

### B0. ตรวจว่า `pve` ต่อถึง PBS บน `ve`
```bash
curl -sk -o /dev/null -w '%{http_code}\n' https://<VE_IP>:8007/
pvesm status
```
**ตรวจ:** ได้ `200` (หรือ 301/302) ไม่ใช่ `000` · ถ้า `000` = ไฟร์วอลล์ปิด 8007 ระหว่างสองเครื่อง ต้องเปิดก่อน

### B1. เพิ่ม storage `pbs-ve` (secret ไม่เข้า shell history)
```bash
read -rs -p 'PBS token secret: ' PBS_SECRET; echo
read -r  -p 'PBS fingerprint: ' PBS_FP
pvesm add pbs pbs-ve --server <VE_IP> --datastore pve-backup \
  --username 'pve@pbs!backup' --password "$PBS_SECRET" --fingerprint "$PBS_FP" --content backup
unset PBS_SECRET PBS_FP
pvesm status | grep pbs-ve
```
**ตรวจ:** `pbs-ve  pbs  active` และเห็นขนาด ~393G

### B2. งาน backup รายวัน 03:00 ทุกเครื่องบน `pve`
```bash
pvesh create /cluster/backup --schedule 03:00 --storage pbs-ve --all 1 --mode snapshot \
  --enabled 1 --comment 'pve -> PBS on ve' --notes-template '{{guestname}}'
pvesh get /cluster/backup --output-format yaml
```
**ตรวจ:** มีงานใหม่ `storage: pbs-ve`, `schedule: 03:00`, `all: 1`
(VM 103 ที่ปิดอยู่จะถูก backup ด้วย — ถ้าไม่ต้องการให้เพิ่ม `--exclude 103`)

### B3. รันรอบแรกเอง
GUI: Datacenter > Backup > เลือกงาน `pve -> PBS on ve` > **Run now** แล้วดูที่ Tasks ด้านล่าง
หรือใน shell (ใช้ `tmux`/`screen` เพราะนาน):
```bash
vzdump --all 1 --storage pbs-ve --mode snapshot --notes-template '{{guestname}}'
```
**ตรวจ:** ทุกเครื่องจบด้วย `TASK OK` โดยเฉพาะ `101 rvc.rms` ·
`pvesm list pbs-ve` เห็น backup ของ 100, 101, 102, 104 (และ 103 ถ้าไม่ได้ exclude)

### B4. ทดสอบ restore (เป็น VMID ใหม่ ไม่ทับของจริง และ **ห้าม start**)
ใช้เครื่องเล็กก่อน เช่น `102 rvc.proxy`:
```bash
pvesm list pbs-ve | grep 'ct/102'          # คัดลอก volid ล่าสุด
pvesm status | grep -E 'local-lvm|local '  # ต้องมีพื้นที่พอสำหรับดิสก์ของ 102
pct restore 9102 '<volid จากบรรทัดแรก>' --storage local-lvm --unique 1 --start 0
pct config 9102
```
**ตรวจ:** restore จบ `TASK OK` และ `pct config` แสดงค่าครบ (hostname, ดิสก์, network ที่ MAC ใหม่)
**อย่า start 9102** — IP ซ้ำกับเครื่องจริงจะทำให้บริการจริงสะดุด แล้วลบทิ้ง:
```bash
pct destroy 9102 --purge
```

---

## ส่วน C — ปิดงาน
- [ ] ลบไฟล์/บันทึกชั่วคราวที่มี token secret (ถ้ามี) และไม่เก็บ secret ไว้ใน git
- [ ] วันถัดไป: ตรวจว่างาน 03:00 บน `pve` และ 01:00 บน `ve` ทำเองสำเร็จ (Datacenter > Backup / Tasks)
      หรือถาม Claude ด้วย tool `pve_backup_status` (ต้องเพิ่มสิทธิ์อ่านให้ token ตาม TODO ข้อ 2 ก่อนจึงจะเห็นรายการ)
- [ ] ดูขนาด datastore หลังครบ 1 สัปดาห์: `proxmox-backup-manager datastore list` + GUI ของ PBS (Usage / Deduplication)
- [ ] ทำเครื่องหมาย [x] ในข้อ 1 ของ [TODO-ve-pve.md](TODO-ve-pve.md)
- [ ] เมื่ออัปเกรด `ve` เป็น PVE 9 (TODO ข้อ 3) ต้องอัปเกรด PBS 3 → 4 ด้วย: <https://pbs.proxmox.com/wiki/Upgrade_from_3_to_4>

## ถ้าต้องย้อนกลับ
```bash
# บน pve
pvesh delete /cluster/backup/<job-id>      # id ดูจาก pvesh get /cluster/backup
pvesm remove pbs-ve
# บน ve (ข้อมูล backup ใน datastore จะหาย)
proxmox-backup-manager datastore remove pve-backup
apt remove proxmox-backup-server && rm /etc/apt/sources.list.d/pbs.list
umount /mnt/pbs && sed -i '/LABEL=pbsstore/d' /etc/fstab && lvremove pve/pbsstore
```
