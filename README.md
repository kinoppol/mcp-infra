# infra-mcp-php — MCP Server (HTTP) จัดการ Proxmox VE, FreeRADIUS, pfSense, MikroTik, TP-Link Omada และ UniFi

MCP Server ภาษา PHP (ตัว server 8.1+, หน้าจัดการ 8.2+ (แนะนำ 8.4)) ไม่ต้องใช้ Composer ทำงานแบบ **Streamable HTTP** (stateless, ตอบเป็น JSON)
ติดตั้งได้ทั้ง **XAMPP (Windows)** และ **LAMP บน Debian** โดยใช้โค้ดชุดเดียวกัน

## โครงสร้าง
```
mcp-infra/
├── public/            ← เปิดเฉพาะโฟลเดอร์นี้ผ่านเว็บ (index.php = endpoint /mcp)
├── src/               ← Server, HttpTransport, Config, Tools/{Proxmox,Radius,Pfsense,Mikrotik,RouterOsApi,Omada,Unifi,Diagnose}
├── sql/schema.sql     ← ตาราง FreeRADIUS + mcp_audit + กลุ่มตัวอย่าง
├── deploy/            ← apache-debian.conf, install-debian.sh
├── logs/audit.log     ← บันทึกทุกคำสั่งที่แก้ไขระบบ
└── config.example.php ← คัดลอกเป็น config.php
```

## Tools (280 ตัว)
| ระบบ | อ่านอย่างเดียว | แก้ไขระบบ (ต้อง confirm=true) |
|---|---|---|
| Proxmox VE | pve_hosts, pve_nodes, pve_list_guests, pve_guest_status, pve_storage, pve_snapshots, pve_backup_status, pve_cluster_status, pve_node_status, pve_tasks, pve_task_log, pve_guest_config, pve_guest_rrd, pve_storage_content, pve_node_updates, pve_node_services, pve_node_network, pve_node_disks, pve_disk_smart, pve_node_syslog, pve_firewall_rules, pve_ha_status, pve_replication, pve_pools, pve_users, pve_next_vmid, pve_ceph_status, pve_lxc_templates, pve_ct_check, pve_backup_jobs, pve_cluster_log, pve_guest_agent, pve_certificates, pve_subscription | pve_guest_action, pve_snapshot, pve_snapshot_delete, pve_snapshot_rollback, pve_backup_now, pve_restore, pve_clone, pve_migrate, pve_guest_set, pve_disk_resize, pve_guest_delete, pve_task_stop, pve_node_apt_refresh, pve_create_lxc, pve_ct_run, pve_node_power |
| FreeRADIUS | radius_online_users, radius_find_user, radius_user_history, radius_failed_logins, radius_groups, radius_stats, radius_find_by_mac, radius_top_usage, radius_nas, radius_guest_pass_status | radius_add_user, radius_set_password, radius_set_enabled, radius_delete_user, radius_set_group, radius_set_expiration, radius_set_simultaneous, radius_guest_pass_set, radius_guest_pass_sync, radius_guest_pass_add, radius_guest_pass_remove |
| pfSense | pf_captive_portal, pf_captive_portal_sessions, pf_captive_portal_page, **pf_captive_portal_page_set**, **pf_captive_portal_auth_set**, pf_hosts, pf_system_status, pf_interfaces, pf_gateways, pf_firewall_rules, pf_dhcp_leases, pf_firewall_logs, pf_system_version, pf_services, pf_states, pf_aliases, pf_nat_port_forwards, pf_dhcp_static_mappings, pf_arp_table, pf_routes, pf_vpn_status, pf_system_logs, pf_dns_overrides, pf_nat_outbound, pf_virtual_ips, pf_dhcp_servers, pf_users, pf_certificates, pf_packages, pf_vpn_config, pf_dhcp_logs | pf_add_block_rule, pf_alias_add_ip, pf_alias_remove_ip, pf_remove_rule, pf_service_restart, pf_dhcp_add_static_mapping, pf_firewall_rule_toggle, pf_alias_create, pf_dhcp_remove_static_mapping, pf_dns_override_add, pf_dns_override_remove, pf_reboot |
| TP-Link Omada | omada_controllers, omada_sites, omada_api_check (ตรวจว่า controller รุ่นนี้มี API ส่วนไหน), omada_health, omada_devices, omada_device_stats, omada_offline_since, omada_pending_devices, omada_firmware_status, omada_wait_device, omada_clients, omada_client_find, omada_wifi_clients, omada_blocked_clients, omada_ap_load, omada_wlans, omada_networks, omada_switch_ports, omada_port_profiles, omada_firewall_rules, omada_events, omada_alerts, omada_stats_history, omada_rogue_aps, omada_rf_scan_results, omada_rf_environment (สรุปคลื่น + ช่องที่แนะนำ), omada_radio_settings (ช่อง/ความกว้าง/กำลังส่งของ EAP) | omada_device_reboot, omada_restart_batch (หลายตัวเป็นชุด), omada_device_adopt (รับอุปกรณ์ใหม่เข้า site), omada_device_rename, omada_device_upgrade, omada_device_locate, omada_client_block, omada_client_unblock, omada_client_reconnect, omada_guest_authorize, omada_guest_unauthorize, omada_port_set (เปิดปิด/PoE/ชื่อ/profile ต่อพอร์ต), omada_port_poe_set, omada_port_power_cycle, omada_wlan_set (ย่านความถี่/min data rate/ชื่อ/ซ่อนชื่อ/802.11r ต่อ SSID), omada_ap_wlan_group_set, omada_meshing_set, omada_rogue_scan, omada_rf_scan, omada_radio_set (ช่อง/ความกว้าง/กำลังส่ง/เปิดปิดคลื่นของ EAP ทีละตัว) |
| UniFi | unifi_consoles, unifi_sites, unifi_devices, unifi_clients, unifi_device_stats, unifi_client_find, unifi_cloud_sites, unifi_cloud_overview, unifi_radio_settings, unifi_wlans, unifi_health, unifi_networks, unifi_switch_ports (รวม VLAN ที่พอร์ตกั้นไว้), unifi_port_profiles, unifi_vlan_check (ไล่จาก AP ขึ้นไปหาพอร์ตที่กั้น VLAN), unifi_ap_load, unifi_wifi_clients, unifi_blocked_clients, unifi_rogue_aps, unifi_rf_scan_results, unifi_rf_environment (สรุปคลื่นทั้ง site + ช่องที่แนะนำ), **unifi_ap_groups**†, **unifi_device_config** (ค่าตั้งดิบของ AP + diff ก่อน/หลังแก้ในหน้าเว็บ ใช้หา payload ที่ controller ใช้จริง), **unifi_ap_radio_status** (วิทยุ up/down/disabled, VAP/BSSID จริง, tx packets/retries)†, **unifi_band_disable_impact** (client ที่จะหลุดถ้าปิดคลื่น + รองรับอีกคลื่นไหม)†, **unifi_change_snapshot** / **unifi_change_compare** (เทียบก่อน/หลังเปลี่ยน)†, **unifi_changes**, unifi_ap_spacing (มี signal_matrix สัญญาณที่ AP ได้ยินกัน · ระยะห่างและจุดติดตั้ง AP จากหน้า admin › ผังติดตั้ง AP ซึ่งนำเข้า/ส่งออกแปลน แก้ห้อง ดูรัศมีสัญญาณแนวราบ/แนวตั้งโดยประมาณ และดูอาคารเป็น 3 มิติพร้อมลากย้าย AP ข้ามชั้นได้ · ระบุชั้นที่ติดตั้งของ AP ได้แม้ไม่มีแปลนของชั้นนั้น · วาง AP ของ Omada บนผังเดียวกันได้ด้วยปุ่มเชื่อม Omada), unifi_firewall_rules | unifi_device_restart, unifi_port_power_cycle, unifi_guest_authorize, unifi_guest_unauthorize, unifi_radio_set (Tx power/ช่อง/ความกว้าง/min RSSI/mesh ต่อ AP), unifi_wlan_set (ย่านความถี่/min data rate ต่อ SSID), unifi_meshing_set, unifi_client_block, unifi_client_unblock, unifi_client_reconnect, unifi_port_set (PoE/เปิดปิด/ชื่อ/profile/native และ tagged VLAN ต่อพอร์ต), unifi_device_rename, unifi_rf_scan, unifi_rf_scan_batch (หลาย AP เป็นชุด), **unifi_radio_enable** (เปิด/ปิด 2.4/5 GHz ราย AP)†, **unifi_ap_group_set** (สร้าง/แก้ AP group, สมาชิก, ผูก SSID)†, **unifi_change_revert** (ย้อนการเปลี่ยนวิทยุ/WLAN/AP group ด้วย change_id)† |
| MikroTik (router/สวิตช์ RouterOS v6, v7) | mt_hosts, mt_system, mt_interfaces, mt_port_status, mt_traffic, mt_ip_addresses, mt_routes, mt_arp, mt_dhcp_leases, mt_dhcp_servers, mt_dns, mt_firewall_filter, mt_firewall_nat, mt_address_lists, mt_neighbors, mt_bridge_hosts, mt_bridge_ports, mt_vlans, mt_poe, mt_vpn_status, mt_queues, mt_hotspot_active, mt_log, mt_users_active, mt_services, mt_update_check, mt_ping, mt_find, mt_wait_device, mt_health, mt_wireless, mt_wireless_clients, mt_connections, mt_scheduler, mt_netwatch, mt_ppp_secrets, mt_hotspot_users, mt_files | mt_interface_set, mt_port_power_cycle, mt_address_list_add, mt_address_list_remove, mt_firewall_rule_toggle, mt_dhcp_make_static, mt_backup, mt_reboot, mt_update_channel, mt_update_install, mt_firmware_upgrade, mt_queue_set, mt_queue_add, mt_queue_remove, mt_dns_static_add, mt_dns_static_remove, mt_dhcp_lease_remove, mt_hotspot_kick, mt_ppp_kick, mt_poe_set, mt_wireless_set, mt_service_set |
| Cisco SG (Sx250/Sx350/Sx550 ผ่าน SSH) | sg_hosts, sg_system, sg_interfaces, sg_vlans, sg_mac_table, sg_neighbors, sg_stp, sg_log, sg_config, sg_show | sg_vlan_add, sg_vlan_remove, sg_port_set, sg_port_vlan, sg_save |
| วินิจฉัย | diagnose_user, wifi_find_client, **wifi_rf_overview** (UniFi + Omada: ช่อง, util, client ต่อคลื่น, คู่ช่องทับ, แผนช่องที่แนะนำ)† | — |

† **ยังไม่ได้ทดสอบกับอุปกรณ์จริง** — ทดสอบกับ controller จำลอง (fake server) ตามโครงสร้าง UniFi Network legacy/v2 API และ Omada Open API เท่านั้น:
`unifi_radio_enable` (ปิดคลื่นด้วย `radio_table[].tx_power_mode = "disabled"` แบบเดียวกับหน้าเว็บ, เปิดคืนด้วย tx power เดิมจาก change log, ตรวจว่า VAP หายจริง), `unifi_ap_groups`, `unifi_ap_group_set` (`/v2/api/site/{site}/apgroups`),
`unifi_ap_radio_status`, `unifi_band_disable_impact` (ประวัติคลื่นจาก `stat/event` — Network รุ่นใหม่บางรุ่นอาจไม่มี จะแสดง history_error), `unifi_change_snapshot` / `unifi_change_compare`, `unifi_change_revert`, `wifi_rf_overview`
และส่วนที่เพิ่มใน tool เดิม: AP group ต่อ AP + สถานะเปิด/ปิดคลื่นใน `unifi_radio_settings`, client capability (`wifi_gen`, `supports_5g`/`supports_6g`, `bands_seen`) และการแบ่งหน้า (`offset`/`next_offset`) ใน `unifi_wifi_clients` / `unifi_client_find`,
`change_id` ใน `unifi_radio_set` / `unifi_wlan_set`, BSSID ของเราที่ไม่อยู่ใน vap_table (เดาจาก MAC ของ AP และรวมทุก site) ใน `unifi_rf_environment` / `unifi_rogue_aps` / `unifi_ap_spacing`, ค่าต่อคลื่นใน `unifi_stats_history type=ap`,
คำเตือน client บนคลื่นที่จะปิดใน `omada_radio_set` · ประวัติการเปลี่ยนแปลงและ snapshot เก็บที่ `logs/unifi-changes/`, `logs/unifi-snapshots/`
**ผลทดสอบกับ controller จริง (2026-12-22, Site1):** การปิดคลื่นราย AP ในหน้าเว็บ (Settings › Radios › Transmit Power = Disabled) เปลี่ยนแค่ `radio_table[radio].tx_power_mode` เป็น `"disabled"`
(หาได้ด้วย `unifi_device_config save=true` → ปิดในหน้าเว็บ → `compare=true`) — VAP ของคลื่นนั้นหายจาก vap_table · `unifi_radio_enable` จึงใช้วิธีนี้ (เลิกใช้ `wlan_overrides` / WLAN group ซึ่ง controller รุ่นนี้ไม่เก็บ/ไม่ให้สร้าง)
อ่านค่ากลับ ถ้าไม่ตรงจะคืนค่าเดิมและตอบ error โดยไม่บันทึก change · `unifi_radio_set` ไม่รับ `disabled` (ชี้ไป `unifi_radio_enable`) · `unifi_ap_radio_status` ใช้ตัวนับจาก vap_table อย่างเดียว (เดิมผสมกับ radio_table_stats ทำให้ tx/rx ดูสลับ, retries เกิน 100%) ·
controller รุ่นนี้ไม่รองรับ `GET rest/device/{id}` และ `GET rest/device` (404) — อ่านค่าตั้งจาก `stat/device/{mac}` · ไม่มี `stat/event` (404) — ประวัติคลื่นของ client อ่านจาก v2 system-log (event CLIENT_CONNECTED/ROAMED ที่มี "Ch. N (x GHz)") แทน
แก้บั๊ก: `unifi_radio_settings` ไม่ซ่อนข้อผิดพลาดของ AP group แล้ว (เดิมคืน `[]`), `unifi_ap_load` util_total ไม่น้อยกว่า self tx+rx, legacy API อ่านซ้ำเมื่อได้ HTTP 502/503/504

ตั้ง `READ_ONLY => true` ใน config.php เพื่อซ่อน tool ที่แก้ไขระบบทั้งหมด · เปิด/ปิดทีละตัวได้ที่หน้า admin › **เปิด/ปิด tool** (`DISABLED_TOOLS`)

เอกสารเพิ่มเติม: [docs/pfsense.md](docs/pfsense.md) (pfSense) · [docs/mikrotik.md](docs/mikrotik.md) (MikroTik) · [docs/cisco-sg.md](docs/cisco-sg.md) (Cisco SG) · [docs/TODO-omada.md](docs/TODO-omada.md) (TP-Link Omada) · [docs/TODO-unifi.md](docs/TODO-unifi.md) (UniFi)

**pfSense / MikroTik / Omada / UniFi หลายเครื่อง:** เพิ่มที่หน้า admin › อุปกรณ์เครือข่าย — tool ใช้พารามิเตอร์ `host` (pfSense), `router` (MikroTik), `switch` (Cisco SG), `controller` (Omada), `console` (UniFi)
tool อ่านของ UniFi, MikroTik และ pfSense ทดสอบกับอุปกรณ์จริงแล้ว · **หน้า admin › ผังเครือข่ายรวมอุปกรณ์ Omada เข้าผังเดียวกับ site ที่เห็น MAC ของมัน** (เสียบสายกับสวิตช์ UniFi ของ site นั้น หรืออยู่ในตาราง ARP ของ pfSense/MikroTik ของ site นั้น · อุปกรณ์ทุกยี่ห้อถูกวางที่สวิตช์ที่ลึกที่สุดซึ่งเห็น MAC ของมันบนพอร์ตปลายทาง (ตาราง MAC ของ UniFi และ Omada รวมกัน เช่น AP UniFi ที่เสียบสวิตช์ Omada) · พอร์ตที่เห็น MAC มากที่สุดของสวิตช์ Omada ถือเป็น uplink ไม่นับเป็นหลักฐาน และ uplink ที่ Omada รายงานบนพอร์ตนั้นถูกตัดทิ้ง · อุปกรณ์ Omada ที่รอรับเข้าระบบแสดงเป็นออนไลน์ · ไม่พบความเชื่อมโยงจึงแยกเป็น site ของตัวเอง · ยังไม่มีตัวเลขปริมาณข้อมูลบนเส้นของ Omada · ทดสอบกับข้อมูลจำลองเท่านั้น) · **tool แก้ไขชุดใหม่ (`*Extra.php`) และ tool แก้ไขของ Omada ทดสอบกับ controller จำลองเท่านั้น** — ลองกับอุปกรณ์ตัวเดียวก่อน · controller Omada รุ่นเก่ามี API ไม่ครบ ให้เรียก `omada_api_check` ก่อน · tool แก้ไขหลายตัวแสดง **แผนจริง** (จาก → เป็น) เมื่อเรียกโดยไม่ส่ง `confirm`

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
- **อุปกรณ์เครือข่าย:** ทุกอุปกรณ์ (รวม Proxmox) ในตารางเดียว ค้นหา กรองตามชนิด เรียงตามคอลัมน์ แบ่งหน้า และทดสอบเฉพาะแถวที่แสดง · ปุ่ม **+ เพิ่มอุปกรณ์** ปุ่มเดียวแล้วเลือกชนิด
- **โหมดแสดงผล:** สว่าง / มืด / ตามระบบ (มุมขวาบน จำไว้ใน cookie)
- **จัดการเซิร์ฟเวอร์:** เพิ่ม/แก้/ลบ/เปิด-ปิด MCP Server (stdio และ HTTP), เทมเพลตยอดนิยม, ปุ่มทดสอบ (initialize + tools/list),
  สร้างคำสั่ง `claude mcp add`, `.mcp.json`, `claude_desktop_config.json` พร้อมคัดลอก
- การทดสอบ stdio จะ **สั่งรันโปรแกรมบนเซิร์ฟเวอร์** จึงเปิดเฉพาะจาก localhost เช่นเดียวกับปุ่มรัน

## ผู้ใช้หลายคน
หน้า **ผู้ใช้งาน** (เฉพาะ admin) เพิ่มบัญชีให้แต่ละคน แต่ละบัญชีใช้ล็อกอินได้ทุกช่องทาง: หน้าจัดการ, ผู้ช่วย AI, Claude เว็บ/มือถือ (OAuth) และ Claude Code/Desktop (token ส่วนตัว)

| บทบาท | ทำอะไรได้ |
|---|---|
| ผู้ดูแลระบบ (`admin`) | ทุกอย่าง: ตั้งค่าอุปกรณ์/ผู้ให้บริการ AI, เปิด/ปิด tool, MCP Server, ตรวจ Package, จัดการผู้ใช้ |
| ผู้ปฏิบัติงาน (`operator`) | ใช้ tool ทั้งหมด (tool แก้ไขระบบยังต้องอนุมัติ/`confirm=true` ทุกครั้ง), ดูอุปกรณ์เครือข่ายและกดทดสอบได้ แต่แก้การตั้งค่าไม่ได้ · เชื่อม Claude กับ MCP Server ที่ได้รับมอบหมาย |
| ดูอย่างเดียว (`viewer`) | เห็นเฉพาะ tool อ่านอย่างเดียว — tool แก้ไขระบบถูกซ่อนทั้งใน MCP (`tools/list`) และผู้ช่วย AI |

- **token ส่วนตัว** (หน้า บัญชีผู้ใช้): `mcpu_…` แสดงครั้งเดียว เก็บเฉพาะ sha256 · ตั้งวันหมดอายุได้ · สร้างแยกต่อเครื่องเพื่อยกเลิกเฉพาะเครื่องที่หาย · สิทธิ์ตามบทบาทของเจ้าของ
- **ปิดใช้งานบัญชี** มีผลทันที: ล็อกอินไม่ได้, session ที่เปิดอยู่ถูกตัด, token ส่วนตัวและ OAuth ใช้ไม่ได้ (เปิดคืนได้) · admin ตั้งรหัสผ่านใหม่หรือปิด 2FA ให้ผู้ที่ทำมือถือหายได้
- **มอบหมายอุปกรณ์:** ในฟอร์มผู้ใช้เลือก "เฉพาะเครื่องที่เลือก" แล้วติ๊กเครื่อง (Proxmox, pfSense, MikroTik, Omada, UniFi, Site Manager, ฐานข้อมูล RADIUS)
  ผู้ใช้คนนั้นจะเห็นเฉพาะเครื่องเหล่านั้นทั้งใน Claude (`tools/list` ซ่อน tool ของชนิดที่ไม่มีเครื่อง), ผู้ช่วย AI และหน้าอุปกรณ์เครือข่าย · admin ดูแลทุกเครื่องเสมอ · ผู้ใช้เดิมเป็น "ทุกเครื่อง"
  (ระดับเครื่อง/cluster — ยังไม่แยกระดับ VM หรือ site ภายใน controller)
- **มอบหมาย MCP Server:** ในฟอร์มผู้ใช้ติ๊ก "MCP Server ที่เชื่อมต่อได้" (แยกจากอุปกรณ์ — ค่าตั้งต้นคือไม่ได้สักตัว)
  ผู้ปฏิบัติงานจะเห็นเมนู MCP Server เฉพาะตัวที่ได้รับมอบหมายและเปิดใช้งานอยู่ พร้อมคำสั่งเชื่อม Claude Desktop/Code, `.mcp.json` และปุ่มทดสอบ (เฉพาะ HTTP — stdio ทดสอบได้เฉพาะ admin)
  แต่เพิ่ม/แก้/ลบ/เปิด-ปิดไม่ได้ · คำสั่งมี header/env ของเซิร์ฟเวอร์นั้นจริง **ยกเว้น** token ของระบบนี้ (`MCP_TOKEN` หรือ `mcpu_…` ของคนอื่น)
  ซึ่งถูกแทนด้วยปุ่ม **สร้าง token และเติมลงในคำสั่ง** (token ส่วนตัวของผู้ใช้) — สิทธิ์จึงยังจำกัดตามบทบาทและอุปกรณ์ที่ดูแล · เปลี่ยนชื่อ/ลบเซิร์ฟเวอร์แล้วการมอบหมายตามไปเอง
- กันพลาด: ลด/ปิด/ลบบัญชีตัวเองไม่ได้ และต้องเหลือ admin ที่ใช้งานได้อย่างน้อย 1 คน
- ประวัติการทำงาน, `logs/audit.log` และ `mcp_audit` บันทึกชื่อผู้เรียก tool (ฐานข้อมูลเดิม: `ALTER TABLE mcp_audit ADD COLUMN IF NOT EXISTS username varchar(64);`)
- `MCP_TOKEN` กลางใน config.php ยังใช้ได้และถือเป็นสิทธิ์ admin (ชื่อในประวัติคือ `MCP_TOKEN`) — แนะนำให้ย้ายไปใช้ token ส่วนตัว แล้วตั้ง `MCP_TOKEN` เป็นค่าว่างเพื่อปิด
- ฐานข้อมูลเดิมอัปเกรดอัตโนมัติ (คอลัมน์ `role`, `display_name`, `disabled` และตาราง `mgr_tokens`) ผู้ใช้เดิมเป็น admin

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
แต่ละคนล็อกอินด้วยบัญชีของตัวเอง สิทธิ์ตามบทบาท · Claude Code / MCP Inspector ใช้ token ส่วนตัว (หรือ `MCP_TOKEN` เดิม) ข้อควรระวัง: เปิดสาธารณะเฉพาะ MCP endpoint ไม่ใช่ `/admin`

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
- **MikroTik:** RouterOS v6 เปิด IP › Services › api-ssl (8729, ต้องมีใบรับรอง) · v7.1+ ใช้ www-ssl (REST) ได้ · สร้าง user group สิทธิ์ read,api(,rest-api) + write,reboot ถ้าจะให้แก้ไข/อัปเกรด · จำกัด Available From ให้เฉพาะ IP ของเครื่อง MCP — รายละเอียด [docs/mikrotik.md](docs/mikrotik.md)
- **FreeRADIUS:** เปิดโมดูล sql (`mods-enabled/sql`) ให้ชี้ไปที่ฐานข้อมูลเดียวกัน
  แล้วตั้ง pfSense Captive Portal ให้ใช้ RADIUS server นี้

## แขก WiFi ไม่ต้องล็อกอิน Captive Portal
ใช้เมื่อแยก VLAN ให้ SSID แขกไม่ได้ (แขกอยู่วงเดียวกับผู้ใช้ที่ต้องล็อกอิน): ระบบอ่าน MAC ของเครื่องที่ต่อ SSID แขกจาก UniFi แล้วสร้างบัญชี MAC แบบมีวันหมดอายุใน RADIUS
ให้ pfSense ปล่อยผ่านเอง เครื่องอื่นยังเจอหน้าล็อกอินตามเดิม · SSID ที่ไม่มีรหัสใช้ไม่ได้ (กันปล่อยทุกคนผ่าน)
1. หน้า **เครือข่าย › แขก WiFi** (admin): ใส่ฐานข้อมูล RADIUS แล้วเพิ่มโปรไฟล์ (site + SSID) — ตั้งได้หลายโปรไฟล์ เช่น โรงแรม, งานอบรม
2. ตั้งงานทุกนาทีด้วยบัญชีเว็บเซิร์ฟเวอร์: `* * * * * www-data php /var/www/mcp-infra/bin/guest-pass.php --loop`
3. pfSense › Services › Captive Portal › (zone) › Authentication Method = **Use RADIUS MAC Authentication**, เลือก RADIUS server เดิม, ใส่ **RADIUS MAC Secret**,
   เปิด **Login page Fallback** (สำคัญ: ไม่เปิด = ผู้ใช้ปกติล็อกอินไม่ได้) และไม่ติ๊ก Disable MAC filtering · ใช้ได้เฉพาะ zone ที่ล็อกอินด้วย RADIUS
   · ถ้าใช้หน้าล็อกอินที่ทำเอง ต้องอัปโหลดหน้าเดียวกันเป็น **Auth error page contents** ด้วย เพราะ pfSense แสดงหน้า error (ไม่ใช่ Portal page) เมื่อ MAC ไม่ผ่าน
     — สั่งด้วย tool `pf_captive_portal_page_set` (source=login) แล้วตามด้วย `pf_captive_portal_auth_set` (mode=radmac) ได้
4. ตรวจด้วย `radius_guest_pass_status` · ปล่อยเครื่องเดียวด้วย `radius_guest_pass_add`

เลิกใช้: ปิดโปรไฟล์จากหน้าเดียวกันหรือ `radius_guest_pass_set` — MAC ของโปรไฟล์ถูกลบจาก RADIUS ทันที การตั้งค่ายังอยู่ เปิดใหม่ได้ ไม่ต้องแก้ cron หรือ pfSense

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
`<TOKEN>` = token ส่วนตัวจากหน้า บัญชีผู้ใช้ (`mcpu_…`, หน้านั้นสร้างคำสั่งให้คัดลอก) หรือ `MCP_TOKEN` เดิม
**Claude Desktop** (ผ่าน mcp-remote ต้องมี Node.js) ใน `claude_desktop_config.json`
```json
{ "mcpServers": { "infra": { "command": "npx",
  "args": ["mcp-remote", "http://localhost/mcp/", "--allow-http", "--header", "Authorization: Bearer <TOKEN>"] } } }
```
**Claude บนเว็บ (Custom Connector)** ต้องเปิดเป็น HTTPS สาธารณะ (เช่น Cloudflare Tunnel)
แต่ไม่แนะนำสำหรับ server ที่สั่งงานระบบเครือข่ายได้

## ความปลอดภัย
- ผู้ใช้หลายคนพร้อมบทบาท admin / operator / viewer, token ส่วนตัวเก็บเป็น sha256, Bearer token กลางเทียบด้วย hash_equals, ตรวจ Origin กัน DNS rebinding, จำกัด IP ใน Apache
- tool ที่แก้ไขระบบจะแสดงตัวอย่างก่อน ต้องส่ง `confirm=true` จึงทำจริง และบันทึกลง `logs/audit.log` กับตาราง `mcp_audit`
- รหัสผ่านไม่ถูกแสดงในผลลัพธ์และไม่ถูกบันทึกลง log
- ถ้าใช้งานจริง ควรเปิด HTTPS และตั้ง `PVE_VERIFY_SSL` / `PFSENSE_VERIFY_SSL` เป็น true
- FreeRADIUS เก็บรหัสผ่านเป็น `Cleartext-Password` ตามค่ามาตรฐาน ถ้าใช้ PAP อย่างเดียวเปลี่ยนเป็น hash ได้
