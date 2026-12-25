<?php
// คัดลอกเป็น config.php แล้วแก้ค่า (หรือตั้งค่าผ่าน environment variable ชื่อเดียวกัน)
return [
    // โทเคนสำหรับ client (สร้างด้วย: php -r "echo bin2hex(random_bytes(32));")
    'MCP_TOKEN'        => 'change-me',
    // Origin ที่อนุญาต (กัน DNS rebinding) — ว่าง = อนุญาตเฉพาะ request ที่ไม่มี Origin (CLI/Claude Code)
    'ALLOWED_ORIGINS'  => ['http://localhost', 'http://127.0.0.1'],
    'READ_ONLY'        => false,   // true = เปิดเฉพาะ tool อ่านอย่างเดียว

    // URL สาธารณะของ endpoint เมื่อมี proxy/tunnel เช่น https://mcp.example.com/mcp (ใช้ใน OAuth สำหรับ Claude มือถือ/เว็บ)
    'PUBLIC_URL'       => '',
    // อนุญาตให้ปุ่ม Run ในหน้า admin รันคำสั่งบนเซิร์ฟเวอร์: 'auto' = เฉพาะเรียกจาก localhost, true, false
    'ALLOW_RUN'        => 'auto',

    // ฐานข้อมูลของระบบจัดการ (public/admin) — หน้า Setup เขียนค่าเหล่านี้ให้
    'MGR_DB_HOST' => '127.0.0.1',
    'MGR_DB_PORT' => 3306,
    'MGR_DB_NAME' => '',
    'MGR_DB_USER' => '',
    'MGR_DB_PASS' => '',

    // Proxmox VE หลายเครื่อง (แยกกัน ไม่ได้อยู่ใน cluster เดียวกัน) — จัดการได้จากหน้า admin > Proxmox
    // 'PVE_HOSTS' => ['pve1' => ['url' => 'https://192.168.1.10:8006', 'token_id' => 'mcp@pve!mcp', 'token_secret' => '...', 'verify_ssl' => false]],
    //   เพิ่ม 'ssh' => 'root@192.168.1.10', 'ssh_key' => '/path/key' เพื่อใช้ pve_ct_check / pve_ct_run (รันคำสั่งใน LXC ผ่าน pct exec)
    'PVE_HOSTS' => [],
    // อนุญาตให้ pve_ct_run รันคำสั่ง shell อิสระใน LXC (false = เฉพาะคำสั่งที่กำหนดไว้ เช่น apt_upgrade)
    'PVE_ALLOW_EXEC' => false,

    // Proxmox VE เครื่องเดียวแบบเดิม (ยังใช้ได้ จะแสดงเป็น host ชื่อ "default") (API Token: Datacenter > Permissions > API Tokens)
    'PVE_URL'          => 'https://192.168.1.10:8006',
    'PVE_TOKEN_ID'     => 'mcp@pve!mcp',
    'PVE_TOKEN_SECRET' => '',
    'PVE_VERIFY_SSL'   => false,

    // pfSense REST API v2 (pfrest) — หลายเครื่อง (เพิ่ม/แก้ได้ที่หน้า admin › อุปกรณ์เครือข่าย)
    'PFSENSE_HOSTS' => [
        // 'hq' => ['url' => 'https://192.168.1.1', 'api_key' => '', 'verify_ssl' => false],
    ],
    // ค่าเดิม (เครื่องเดียว — ชื่อ "default") ยังใช้ได้
    'PFSENSE_URL'        => '',
    'PFSENSE_API_KEY'    => '',
    'PFSENSE_VERIFY_SSL' => false,

    // TP-Link Omada Open API (controller 5.9+)
    'OMADA_CONTROLLERS' => [
        // 'hq' => ['url' => 'https://192.168.1.5:8043', 'omadac_id' => '', 'client_id' => '', 'client_secret' => '', 'verify_ssl' => false],
    ],

    // MikroTik RouterOS (router/สวิตช์ CRS) — URL: apis://IP (API TLS 8729, v6/v7) · api://IP (8728 ไม่เข้ารหัส) · https://IP (REST, v7.1+)
    'MIKROTIK_HOSTS' => [
        // 'core' => ['url' => 'apis://192.168.88.1', 'username' => 'mcp', 'password' => '', 'verify_ssl' => false],
    ],

    // สวิตช์ Cisco Small Business Sx250/Sx350/Sx550 — SSH + CLI ด้วย key (ตั้งค่าฝั่งสวิตช์: docs/cisco-sg.md)
    'CISCO_SWITCHES' => [
        // 'core-site1' => ['url' => 'ssh://10.0.0.6', 'username' => 'mcp', 'ssh_key' => ''],   // ssh_key ว่าง = logs/cisco_sg_rsa
    ],

    // UniFi Network API (ต่อ console) + Site Manager API (cloud)
    'UNIFI_CONSOLES' => [
        // 'hq' => ['url' => 'https://192.168.1.1', 'api_key' => '', 'path' => '/proxy/network/integration', 'verify_ssl' => false],
    ],
    'UNIFI_SITE_MANAGER_KEY' => '',
    // ผู้ใช้พร้อมกันที่แนะนำต่อ AP (ใช้ระบายสีภาระในผังเครือข่าย) — ทับค่าเริ่มต้นตามรหัสรุ่นหรือชื่อรุ่น เช่น ['U7LR' => 50, 'U6 Lite' => 70]
    'UNIFI_AP_CAPACITY' => [],

    // ---------- การเข้าสู่ระบบหน้าจัดการ (ตั้งได้ที่หน้า ระบบ › ผู้ใช้งาน) ----------
    // password = ชื่อผู้ใช้+รหัสผ่าน · sso = RVC-ONE อย่างเดียว (มีลิงก์สำรองให้เฉพาะ admin ใช้รหัสผ่าน) · both = ทั้งสองแบบ
    'LOGIN_MODE' => 'password',
    // SSO RVC-ONE — ผู้ใช้ที่เข้าครั้งแรกได้บทบาท guest (ดูสถานะอุปกรณ์ + ผังเครือข่าย) จนกว่า admin จะมอบหมายสิทธิ์
    'OA_AUTHORIZE_URL' => 'https://workspace.rvc.ac.th/oa/index.php',
    'OA_VERIFY_URL'    => 'https://workspace.rvc.ac.th/oa/api/verify_token.php',
    'OA_CLIENT_ID'     => '',
    'OA_CLIENT_SECRET' => '',   // ห้าม commit — ใส่ใน config.php หรือ env OA_CLIENT_SECRET
    'OA_REDIRECT_URI'  => '',   // ต้องตรงกับที่ลงทะเบียนไว้ทุกตัวอักษร เช่น https://mcp.example/web/public/auth/callback

    // ปุ่ม อัปเดตระบบ (ระบบ › อัปเดตระบบ — git fetch + reset --hard, admin เท่านั้น) · false = ปิด
    'SELF_UPDATE' => true,

    // time zone ของเวลาทั้งหมดในระบบ (ค่าเริ่มต้น Asia/Bangkok)
    'TIMEZONE' => 'Asia/Bangkok',

    // tool ที่ปิดไว้ (จัดการที่หน้า admin › เปิด/ปิด tool)
    'DISABLED_TOOLS' => [],

    // FreeRADIUS SQL (MariaDB/MySQL)
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => 3306,
    'DB_NAME' => 'radius',
    'DB_USER' => 'radius',
    'DB_PASS' => '',

    // แขก WiFi ไม่ต้องล็อกอิน Captive Portal (ตั้งที่หน้า เครือข่าย › แขก WiFi) — MAC ของเครื่องที่ต่อ SSID เหล่านี้ใน UniFi → RADIUS MAC auth ของ pfSense
    'GUEST_PASS' => ['secret' => '', 'mac_format' => 'colon', 'profiles' => [
        // 'hotel' => ['enabled' => false, 'console' => 'hq', 'site' => 'Default', 'ssids' => ['Hotel Guest'], 'hours' => 24],
    ]],
];
