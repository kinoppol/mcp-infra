# infra-mcp-php — MCP Server (HTTP) จัดการ Proxmox VE, FreeRADIUS, pfSense, TP-Link Omada และ UniFi

MCP Server ภาษา PHP (ตัว server 8.1+, หน้าจัดการ 8.2+ (แนะนำ 8.4)) ไม่ต้องใช้ Composer ทำงานแบบ **Streamable HTTP** (stateless, ตอบเป็น JSON)
ติดตั้งได้ทั้ง **XAMPP (Windows)** และ **LAMP บน Debian** โดยใช้โค้ดชุดเดียวกัน

## โครงสร้าง
```
mcp-infra/
├── public/            ← เปิดเฉพาะโฟลเดอร์นี้ผ่านเว็บ (index.php = endpoint /mcp)
├── src/               ← Server, HttpTransport, Config, Tools/{Proxmox,Radius,Pfsense,Omada,Unifi,Diagnose}
├── sql/schema.sql     ← ตาราง FreeRADIUS + mcp_audit + กลุ่มตัวอย่าง
├── deploy/            ← apache-debian.conf, install-debian.sh
├── logs/audit.log     ← บันทึกทุกคำสั่งที่แก้ไขระบบ
└── config.example.php ← คัดลอกเป็น config.php
```

## Tools (101 ตัว)
| ระบบ | อ่านอย่างเดียว | แก้ไขระบบ (ต้อง confirm=true) |
|---|---|---|
| Proxmox VE | pve_hosts, pve_nodes, pve_list_guests, pve_guest_status, pve_storage, pve_snapshots, pve_backup_status, pve_cluster_status, pve_node_status, pve_tasks, pve_task_log, pve_guest_config, pve_guest_rrd, pve_storage_content, pve_node_updates, pve_node_services, pve_node_network, pve_node_disks, pve_disk_smart, pve_node_syslog, pve_firewall_rules, pve_ha_status, pve_replication, pve_pools, pve_users, pve_next_vmid, pve_ceph_status, pve_lxc_templates, pve_ct_check | pve_guest_action, pve_snapshot, pve_snapshot_delete, pve_snapshot_rollback, pve_backup_now, pve_restore, pve_clone, pve_migrate, pve_guest_set, pve_disk_resize, pve_guest_delete, pve_task_stop, pve_node_apt_refresh, pve_create_lxc, pve_ct_run |
| FreeRADIUS | radius_online_users, radius_find_user, radius_user_history, radius_failed_logins, radius_groups | radius_add_user, radius_set_password, radius_set_enabled, radius_delete_user |
| pfSense | pf_hosts, pf_system_status, pf_interfaces, pf_gateways, pf_firewall_rules, pf_dhcp_leases, pf_firewall_logs, pf_system_version, pf_services, pf_states, pf_aliases, pf_nat_port_forwards, pf_dhcp_static_mappings, pf_arp_table, pf_routes, pf_vpn_status, pf_system_logs | pf_add_block_rule, pf_alias_add_ip, pf_alias_remove_ip, pf_remove_rule, pf_service_restart, pf_dhcp_add_static_mapping |
| TP-Link Omada | omada_controllers, omada_sites, omada_devices, omada_clients, omada_client_find, omada_wlans, omada_alerts | omada_device_reboot, omada_client_block, omada_client_unblock, omada_client_reconnect |
| UniFi | unifi_consoles, unifi_sites, unifi_devices, unifi_clients, unifi_device_stats, unifi_client_find, unifi_cloud_sites, unifi_cloud_overview | unifi_device_restart, unifi_port_power_cycle, unifi_guest_authorize, unifi_guest_unauthorize |
| วินิจฉัย | diagnose_user, wifi_find_client | — |

ตั้ง `READ_ONLY => true` ใน config.php เพื่อซ่อน tool ที่แก้ไขระบบทั้งหมด · เปิด/ปิดทีละตัวได้ที่หน้า admin › **เปิด/ปิด tool** (`DISABLED_TOOLS`)

เอกสารเพิ่มเติม: [docs/pfsense.md](docs/pfsense.md) (pfSense) · [docs/TODO-omada.md](docs/TODO-omada.md) (TP-Link Omada) · [docs/TODO-unifi.md](docs/TODO-unifi.md) (UniFi)

**pfSense / Omada / UniFi หลายเครื่อง:** เพิ่มที่หน้า admin › อุปกรณ์เครือข่าย — tool ใช้พารามิเตอร์ `host` (pfSense), `controller` (Omada), `console` (UniFi)
tool ของ pfSense ส่วนที่เพิ่มใหม่, Omada และ UniFi **ยังไม่ได้ทดสอบกับอุปกรณ์จริง** (ทดสอบกับ fake server แล้ว) — path API อาจต่างตามเวอร์ชัน

**Proxmox หลายเครื่อง:** เพิ่มได้ที่หน้า admin > Proxmox (เก็บใน `PVE_HOSTS` ของ config.php) ทุก tool `pve_*` มีพารามิเตอร์ `host`
— `pve_nodes` / `pve_list_guests` ไม่ระบุ host = ดึงจากทุกเครื่อง, tool ที่ระบุ VM ต้องระบุ host เมื่อมีมากกว่าหนึ่งเครื่อง
เครื่องที่อยู่ใน cluster เดียวกันเพิ่มแค่เครื่องเดียวก็พอ ค่าเดิม `PVE_URL` ยังใช้ได้ (ชื่อ host = `default`)

**สร้าง LXC:** `pve_lxc_templates` ดู template ที่ดาวน์โหลดไว้ → `pve_create_lxc` (unprivileged + nesting, ไม่ระบุ vmid = เลขว่างถัดไป)
token ต้องมีสิทธิ์สร้าง VM เช่น role `PVEVMAdmin` + `PVEDatastoreUser` (role `PVEAuditor` สร้างไม่ได้)

**รันคำสั่งใน LXC:** Proxmox API ไม่มี exec ของ container จึง SSH เข้าเครื่อง Proxmox แล้วสั่ง `pct exec`
ตั้ง SSH key ที่หน้า admin > Proxmox (มีคำสั่งสร้าง key ให้) — `pve_ct_check` (upgradable/disk/uptime/os/failed),
`pve_ct_run` (apt_upgrade/security_upgrade/restart_service) คำสั่งอิสระเปิดได้ด้วย `PVE_ALLOW_EXEC => true`

## หน้าจัดการ MCP Server (Web UI) — `public/admin/`
ใช้ได้กับ **PHP 8.2+** (แนะนำ **8.4+** — หน้าตรวจ Package จะแสดงคำแนะนำอัปเกรดถ้าต่ำกว่า) และ **MariaDB 10+**
- เปิด `http://localhost/mcp-infra/public/admin/` → Setup: ตรวจ Package → ใส่ข้อมูล MariaDB + สร้างผู้ดูแล
  (สร้างฐานข้อมูล, ตาราง `mgr_*`, `config.php` และ `MCP_TOKEN` ให้อัตโนมัติ; ถ้าเข้าจากเครื่องอื่นต้องใส่ key จาก `logs/setup-key.txt`)
- **ตรวจ Package:** PHP/extension/MariaDB/Apache/Node/uv/git พร้อมปุ่ม **คัดลอกคำสั่ง** และ **▶ รันเลย** (Windows: PowerShell, Debian: apt)
  ปุ่มรันรับเฉพาะคำสั่งที่กำหนดไว้ใน `src/Admin/Commands.php` (ไม่รับข้อความจากฟอร์ม) และเปิดเฉพาะเมื่อเรียกจาก localhost
  (`ALLOW_RUN` = `auto`|`true`|`false`) คำสั่งที่ต้อง sudo จะรันได้ก็ต่อเมื่อ web user ใช้ sudo แบบไม่ถามรหัสได้ มิฉะนั้นแสดงคำแนะนำให้คัดลอกไปรันเอง
- **จัดการเซิร์ฟเวอร์:** เพิ่ม/แก้/ลบ/เปิด-ปิด MCP Server (stdio และ HTTP), เทมเพลตยอดนิยม, ปุ่มทดสอบ (initialize + tools/list),
  สร้างคำสั่ง `claude mcp add`, `.mcp.json`, `claude_desktop_config.json` พร้อมคัดลอก
- การทดสอบ stdio จะ **สั่งรันโปรแกรมบนเซิร์ฟเวอร์** จึงเปิดเฉพาะจาก localhost เช่นเดียวกับปุ่มรัน

## ผู้ช่วย AI ในหน้าเว็บ (หลายผู้ให้บริการ)
- หน้า **ผู้ให้บริการ AI**: เพิ่ม Claude, OpenAI, OpenRouter, Google Gemini, ThaiLLM, TokenMe, Ollama หรือ OpenAI-compatible อื่น ๆ
  → ใส่ API key (เก็บแบบเข้ารหัส) → **ทดสอบ / ดึงรายชื่อโมเดล** → เลือกเปิดโมเดลที่จะใช้ · เปิด/ปิดผู้ให้บริการได้โดยไม่ต้องลบ
- หน้า **ผู้ช่วย AI**: แชตสั่งงานด้วยภาษาธรรมดา ผู้ช่วยเรียก tool ของ infra ให้ — tool ที่แก้ไขระบบต้องกด **อนุมัติ** ก่อนทุกครั้ง
  และถูกบันทึกในหน้า ประวัติ (ค่าใช้จ่ายคิดตาม token ของผู้ให้บริการแต่ละราย)
- รายละเอียดการออกแบบและงานค้าง: [HANDOFF.md](HANDOFF.md)

## Claude บน Android / iOS / เว็บ (Custom Connector)
แอปมือถือใช้ได้เฉพาะ Remote MCP ที่ตั้งผ่าน claude.ai (Settings → Connectors → Add custom connector) แล้วซิงก์ลงมือถือ
และต้องยืนยันตัวตนด้วย OAuth ไม่ใช่ Bearer token ตายตัว — โปรเจกต์นี้จึงมี OAuth 2.1 ในตัว
(`src/OAuth.php`: metadata, Dynamic Client Registration, Authorization Code + PKCE S256, refresh token หมุนเวียน; ล็อกอินด้วยบัญชีผู้ดูแล)
1. ทำให้ endpoint เข้าถึงจากอินเทอร์เน็ตด้วย **HTTPS** (เช่น Cloudflare Tunnel — Claude เรียกจากคลาวด์ ไม่ใช่จากมือถือ)
2. ตั้ง `PUBLIC_URL` ใน config.php เป็น URL สาธารณะของ endpoint (เช่น `https://mcp.example.com/mcp`)
3. ที่ claude.ai เพิ่ม Custom Connector ด้วย URL นั้น → Connect → ล็อกอิน → อนุญาต
4. หน้า **Claude มือถือ** ในระบบจัดการมีรายการตรวจความพร้อมและขั้นตอน
`MCP_TOKEN` แบบเดิมยังใช้ได้สำหรับ Claude Code / MCP Inspector ข้อควรระวัง: เปิดสาธารณะเฉพาะ MCP endpoint ไม่ใช่ `/admin`

## ติดตั้งบน XAMPP (Windows)
1. คัดลอกโฟลเดอร์ `mcp-infra` ไปไว้ที่ `C:\xampp\htdocs\mcp-infra`
2. เปิด `php.ini` แล้วตรวจว่าเปิด `extension=curl` และ `extension=pdo_mysql` แล้ว
3. เปิด phpMyAdmin → Import → `sql/schema.sql`
4. คัดลอก `config.example.php` เป็น `config.php` แล้วแก้ `MCP_TOKEN` และค่า DB/Proxmox/pfSense
5. Endpoint คือ `http://localhost/mcp-infra/public/`
   (ไฟล์ `.htaccess` ที่รากโปรเจกต์ป้องกันไม่ให้เปิดไฟล์อื่นนอก public/ ได้)

## ติดตั้งบน Debian (LAMP)
```bash
sudo ./deploy/install-debian.sh
```
สคริปต์จะติดตั้ง apache2, mariadb และ php แล้วสร้าง token กับรหัสผ่าน DB ให้อัตโนมัติ
ไฟล์จะอยู่ที่ `/var/www/mcp-infra` และ endpoint คือ `http://<IP>/mcp/`
ค่าใน config.php ใช้ environment variable ชื่อเดียวกันแทนได้ (เช่น `SetEnv PVE_TOKEN_SECRET ...`)

## เตรียมระบบปลายทาง
- **Proxmox:** สร้าง user `mcp@pve` และ API Token `mcp` (ปิด Privilege Separation หรือกำหนดสิทธิ์ให้ token)
  กำหนด role `PVEAuditor` ถ้าต้องการอ่านอย่างเดียว หรือ `PVEVMUser` ถ้าต้องการสั่ง start/stop
- **pfSense:** ติดตั้งแพ็กเกจ REST API v2 จาก github.com/pfrest/pfSense-pkg-RESTAPI
  → System > REST API → เปิดใช้ → สร้าง API Key
- **FreeRADIUS:** เปิดโมดูล sql (`mods-enabled/sql`) ให้ชี้ไปที่ฐานข้อมูลเดียวกัน
  แล้วตั้ง pfSense Captive Portal ให้ใช้ RADIUS server นี้

## ทดสอบ
```bash
curl -s http://localhost/mcp/ -H "Authorization: Bearer <TOKEN>" -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
npx @modelcontextprotocol/inspector     # เลือก Streamable HTTP แล้วใส่ URL + header Authorization
```

## เชื่อมต่อกับ Claude
**Claude Code**
```bash
claude mcp add --transport http infra http://localhost/mcp/ --header "Authorization: Bearer <TOKEN>"
```
**Claude Desktop** (ผ่าน mcp-remote ต้องมี Node.js) ใน `claude_desktop_config.json`
```json
{ "mcpServers": { "infra": { "command": "npx",
  "args": ["mcp-remote", "http://localhost/mcp/", "--allow-http", "--header", "Authorization: Bearer <TOKEN>"] } } }
```
**Claude บนเว็บ (Custom Connector)** ต้องเปิดเป็น HTTPS สาธารณะ (เช่น Cloudflare Tunnel)
แต่ไม่แนะนำสำหรับ server ที่สั่งงานระบบเครือข่ายได้

## ความปลอดภัย
- Bearer token (เทียบค่าด้วย hash_equals), ตรวจ Origin กัน DNS rebinding, จำกัด IP ใน Apache
- tool ที่แก้ไขระบบจะแสดงตัวอย่างก่อน ต้องส่ง `confirm=true` จึงทำจริง และบันทึกลง `logs/audit.log` กับตาราง `mcp_audit`
- รหัสผ่านไม่ถูกแสดงในผลลัพธ์และไม่ถูกบันทึกลง log
- ถ้าใช้งานจริง ควรเปิด HTTPS และตั้ง `PVE_VERIFY_SSL` / `PFSENSE_VERIFY_SSL` เป็น true
- FreeRADIUS เก็บรหัสผ่านเป็น `Cleartext-Password` ตามค่ามาตรฐาน ถ้าใช้ PAP อย่างเดียวเปลี่ยนเป็น hash ได้
