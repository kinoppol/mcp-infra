<?php
namespace Mcp\Tools;

/**
 * จัดการอุปกรณ์ Omada ให้เทียบเท่าฝั่ง UniFi: สถิติ, ออฟไลน์, รับเข้าระบบ (adopt), firmware, รีบูตเป็นชุด, พอร์ตสวิตช์ — ใช้ใน class Omada
 * path ตามสเปก Open API · controller แต่ละเวอร์ชันมี path ไม่ครบเท่ากัน ตรวจได้ด้วย omada_api_check
 */
trait OmadaDevices
{
    private const STATE = ['ออฟไลน์', 'ออนไลน์', 'รอรับเข้าระบบ', 'ขาดการติดต่อชั่วคราว', 'ถูกแยกจากเครือข่าย'];
    private const DETAIL = [0 => 'ออฟไลน์', 1 => 'ออฟไลน์ (กำลังย้าย)', 10 => 'กำลังเตรียม', 11 => 'กำลังส่งค่าตั้งค่า', 12 => 'กำลังอัปเดต firmware', 13 => 'กำลังรีบูต', 14 => 'ออนไลน์', 15 => 'ออนไลน์ (mesh)',
        20 => 'รอรับเข้าระบบ', 21 => 'รอรับเข้าระบบ (mesh)', 22 => 'กำลังรับเข้าระบบ', 23 => 'กำลังรับเข้าระบบ (mesh)', 24 => 'รับเข้าระบบไม่สำเร็จ', 25 => 'รับเข้าระบบไม่สำเร็จ (mesh)',
        26 => 'controller อื่นดูแลอยู่', 27 => 'controller อื่นดูแลอยู่ (mesh)', 30 => 'ขาดการติดต่อชั่วคราว', 31 => 'ขาดการติดต่อชั่วคราว (mesh)', 40 => 'ถูกแยกจากเครือข่าย'];

    private function deviceTools(array $one): array
    {
        $site = ['site' => ['string', 'ชื่อ site (มี site เดียวไม่ต้องระบุ)', false]];
        $dev = ['device' => ['string', 'ชื่ออุปกรณ์ (บางส่วนได้) หรือ MAC', true]];
        $sw = ['mac' => ['string', 'ชื่อ (บางส่วนได้) หรือ MAC ของสวิตช์', true]];
        $port = ['port' => ['integer', 'หมายเลขพอร์ต', true]];
        $poe = fn(array $a) => ['poe' => (bool)$a['enabled'], 'enabled' => null] + $a;
        return [
            ['name' => 'omada_api_check', 'write' => false,
             'description' => 'ตรวจว่า Omada controller ตัวนี้มี Open API ส่วนไหนให้ใช้บ้าง (เรียกเฉพาะคำสั่งอ่าน) และ tool ใดใช้ไม่ได้เพราะ controller เก่าหรือสิทธิ์ app ไม่พอ — ใช้หลังติดตั้ง/อัปเกรด controller หรือเมื่อ tool แจ้งว่าไม่มี API',
             'params' => $one + $site, 'fn' => fn($a) => $this->apiCheck($a)],
            ['name' => 'omada_health', 'write' => false, 'description' => 'ภาพรวมสุขภาพของ site Omada: จำนวน AP/สวิตช์/gateway ที่ออนไลน์ ออฟไลน์ รอรับเข้าระบบ, client, การใช้ช่องสัญญาณ, ไฟ PoE ที่ใช้',
             'params' => $one + $site,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $n = [];
                 foreach ($this->list($c, "$s/devices") as $d) {
                     $t = self::type($d) ?: '?'; $k = ['offline', 'online', 'pending', 'heartbeat_missed', 'isolated'][(int)($d['status'] ?? 0)] ?? 'other';
                     $n[$t][$k] = ($n[$t][$k] ?? 0) + 1;
                 }
                 $r = $this->many($c, ['o' => "$s/dashboard/overview-diagram", 'w' => "$s/dashboard/wifi-summary?start=" . (time() - 3600) . '&end=' . time(), 'c' => "$s/dashboard/channels"]);
                 return array_filter(['controller' => $c, 'devices' => $n, 'overview' => $r['o'], 'wifi_last_hour' => $r['w'], 'channels' => $r['c']]);
             }],
            ['name' => 'omada_device_stats', 'write' => false, 'description' => 'รายละเอียดและสถิติของอุปกรณ์ Omada หนึ่งตัว: สถานะ, CPU/RAM, uptime, uplink (สวิตช์/พอร์ต/ความเร็ว), traffic และ packet ที่ส่งซ้ำ/ทิ้งต่อคลื่น (AP) หรือพอร์ต (สวิตช์)',
             'params' => $one + $site + $dev,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $d = $this->device($c, $s, (string)$a['device']); $m = self::mac((string)$d['mac']);
                 $o = ['controller' => $c, 'online' => self::online($d), 'state' => self::stateText($d), 'last_seen' => self::when($d['lastSeen'] ?? 0)]
                     + self::pickKeys($d, ['name', 'mac', 'ip', 'model', 'type', 'sn', 'firmwareVersion', 'uptime', 'cpuUtil', 'memUtil', 'uplinkDeviceName', 'uplinkDevicePort']);
                 if (!self::online($d)) return $o;
                 if (self::type($d) === 'ap') {
                     $r = $this->many($c, ['r' => "$s/aps/$m/radios", 'u' => "$s/aps/$m/wired-uplink"]);
                     return $o + ['wired_uplink' => $r['u']['wiredUplink'] ?? null, 'radios' => $r['r']];
                 }
                 return self::type($d) === 'switch' ? $o + ['ports' => $this->switchInfo($c, $s, $d)['portList'] ?? []] : $o;
             }],
            ['name' => 'omada_offline_since', 'write' => false, 'description' => 'อุปกรณ์ Omada ที่ไม่ออนไลน์: สถานะละเอียด (ออฟไลน์/รอรับเข้าระบบ/กำลังรีบูต), เห็นครั้งล่าสุดเมื่อไร, นานเท่าไร, ต่ออยู่กับสวิตช์/พอร์ตไหน',
             'params' => $one + $site,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $all = $this->list($c, "$s/devices"); $now = time();
                 $off = array_values(array_filter($all, fn($d) => !self::online($d)));
                 usort($off, fn($x, $y) => ($y['lastSeen'] ?? 0) <=> ($x['lastSeen'] ?? 0));
                 return ['controller' => $c, 'devices' => count($all), 'not_online' => count($off), 'items' => array_map(function ($d) use ($now) {
                     $t = self::secs($d['lastSeen'] ?? 0);
                     return array_filter(['name' => $d['name'] ?? $d['mac'], 'mac' => $d['mac'], 'type' => $d['type'] ?? '', 'model' => $d['model'] ?? '', 'ip' => $d['ip'] ?? '', 'state' => self::stateText($d),
                         'last_seen' => self::when($t), 'ago' => $t ? self::span(max(0, $now - $t)) : null,
                         'uplink' => !empty($d['uplinkDeviceName']) ? $d['uplinkDeviceName'] . (!empty($d['uplinkDevicePort']) ? ' port ' . $d['uplinkDevicePort'] : '') : null], fn($v) => $v !== null && $v !== '');
                 }, $off)];
             }],
            ['name' => 'omada_device_rename', 'write' => true, 'description' => 'เปลี่ยนชื่ออุปกรณ์ Omada (AP/สวิตช์) — ไม่กระทบผู้ใช้',
             'params' => $one + $site + $dev + ['name' => ['string', 'ชื่อใหม่', true]],
             'preview' => fn($a) => $this->deviceRename($a, false), 'fn' => fn($a) => $this->deviceRename($a, true)],
            ['name' => 'omada_restart_batch', 'write' => true,
             'description' => 'รีบูตอุปกรณ์ Omada หลายตัวแบบอัตโนมัติเป็นชุด: สั่งพร้อมกันไม่เกิน batch_size ตัว รอจนกลับมาออนไลน์แล้วทำตัวต่อไป หยุดเองเมื่อมีปัญหาครบ max_stuck ตัว · AP ก่อน แล้วสวิตช์ทีละตัว · ไม่ส่ง confirm = แสดงรายการที่จะรีบูต',
             'params' => $one + $site + ['devices' => ['string', 'ชื่อเต็มหรือ MAC คั่นด้วยจุลภาค (ไม่ใส่ = ใช้ตัวกรองด้านล่าง)', false],
                 'model' => ['string', 'กรองตามรุ่น เช่น EAP225', false], 'name_contains' => ['string', 'กรองตามชื่อ', false],
                 'all_aps' => ['boolean', 'true = AP ทุกตัวที่ออนไลน์ (ใช้เมื่อผู้ใช้สั่ง "ทุกตัว")', false], 'include_switches' => ['boolean', 'รวมสวิตช์ที่ตรงตัวกรองด้วย (ค่าเริ่มต้น false)', false],
                 'batch_size' => ['integer', 'พร้อมกันกี่ตัว (ค่าเริ่มต้น 2, สูงสุด 10)', false], 'timeout_per_device' => ['integer', 'รอแต่ละตัวนานสุดกี่วินาที (ค่าเริ่มต้น 600)', false],
                 'max_stuck' => ['integer', 'หยุดสั่งตัวใหม่เมื่อมีปัญหาครบกี่ตัว (ค่าเริ่มต้น 3)', false]],
             'preview' => fn($a) => $this->restartBatch($a, false), 'fn' => fn($a) => $this->restartBatch($a, true)],
            ['name' => 'omada_pending_devices', 'write' => false, 'description' => 'อุปกรณ์ Omada ที่ต่อเครือข่ายแล้วแต่ยังไม่ได้รับเข้า site (pending) — ใช้ตอนติดตั้ง AP/สวิตช์ใหม่ ก่อน omada_device_adopt',
             'params' => $one + $site,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a);
                 return array_map(fn($d) => ['controller' => $c, 'state' => self::stateText($d)] + self::pickKeys($d, ['name', 'mac', 'ip', 'model', 'type', 'sn', 'firmwareVersion', 'uptime']), $this->pending($c, $s));
             }],
            ['name' => 'omada_device_adopt', 'write' => true,
             'description' => 'รับอุปกรณ์ Omada ใหม่เข้า site (adopt) แล้วรอผล · ⚠️ ค่าที่ตั้งไว้เองในตัวอุปกรณ์จะถูกแทนด้วยค่าของ site โดยเฉพาะสวิตช์ที่ใช้งานอยู่ (VLAN ต่อพอร์ตอาจหาย เครือข่ายหลังสวิตช์อาจล่ม) · อุปกรณ์ที่ตั้งรหัสผ่านไว้แล้วต้องกด adopt ในหน้า controller เอง',
             'params' => $one + $site + ['devices' => ['string', 'MAC คั่นด้วยจุลภาค (จาก omada_pending_devices)', true], 'name' => ['string', 'ตั้งชื่อหลังรับเข้า (ใช้ได้เมื่อรับทีละตัว)', false]],
             'preview' => fn($a) => $this->adopt($a, false), 'fn' => fn($a) => $this->adopt($a, true)],
            ['name' => 'omada_firmware_status', 'write' => false, 'description' => 'firmware ของอุปกรณ์ Omada: เวอร์ชันปัจจุบัน, เวอร์ชันล่าสุด, มีอัปเดตหรือไม่',
             'params' => $one + $site + ['upgradable_only' => ['boolean', 'แสดงเฉพาะที่มี firmware ใหม่', false]],
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $p = []; $rows = []; $all = $this->list($c, "$s/devices");
                 foreach ($all as $i => $d) if (self::online($d)) $p[$i] = "$s/devices/" . self::mac((string)$d['mac']) . '/latest-firmware-info';
                 $r = $this->many($c, $p);
                 foreach ($all as $i => $d) {
                     $f = $r[$i] ?? null; $up = $f ? self::newer($f) : null;
                     if (!empty($a['upgradable_only']) && !$up) continue;
                     $rows[] = ['name' => $d['name'] ?? '', 'mac' => $d['mac'], 'model' => $d['model'] ?? '', 'state' => self::stateText($d), 'version' => $f['curFwVer'] ?? $d['firmwareVersion'] ?? '', 'latest' => $f['lastFwVer'] ?? null, 'upgradable' => $up];
                 }
                 return ['controller' => $c, 'devices' => $rows, 'note' => 'upgradable = null คืออ่านไม่ได้ (ไม่ออนไลน์ หรือ controller ไม่ตอบ)'];
             }],
            ['name' => 'omada_device_upgrade', 'write' => true, 'description' => 'อัปเดต firmware อุปกรณ์ Omada หนึ่งตัวเป็นเวอร์ชันล่าสุดจาก cloud ของ TP-Link — อุปกรณ์จะรีบูต (หลุด 3–10 นาที) ห้ามตัดไฟระหว่างอัปเดต · หลังสั่งให้เรียก omada_wait_device',
             'params' => $one + $site + $dev, 'preview' => fn($a) => $this->upgrade($a, false), 'fn' => fn($a) => $this->upgrade($a, true)],
            ['name' => 'omada_switch_ports', 'write' => false, 'description' => 'พอร์ตของสวิตช์ Omada: ชื่อ, เปิด/ปิด, PoE, profile (VLAN), อุปกรณ์และ client ที่ต่ออยู่',
             'params' => $one + $site + $sw,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); [$d, $ports] = $this->ports($c, $s, (string)$a['mac']);
                 return ['controller' => $c, 'switch' => $d['name'] ?? $d['mac'], 'ports' => array_values($ports)];
             }],
            ['name' => 'omada_port_profiles', 'write' => false, 'description' => 'port profile (LAN profile) ของ site Omada: native/tagged VLAN, PoE, จำกัดความเร็ว — ใช้ชื่อกับ omada_port_set',
             'params' => $one + $site,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $net = [];
                 foreach ($this->networks($c, $s) as $n) $net[$n['id'] ?? ''] = ($n['name'] ?? '') . (isset($n['vlan']) ? " (VLAN {$n['vlan']})" : '');
                 $nm = fn($l) => array_map(fn($i) => $net[$i] ?? $i, (array)$l);
                 return array_map(fn($p) => ['id' => $p['id'] ?? '', 'name' => $p['name'] ?? '', 'native' => isset($p['nativeNetworkId']) ? ($net[$p['nativeNetworkId']] ?? $p['nativeNetworkId']) : null,
                     'tagged' => $nm($p['tagNetworkIds'] ?? []), 'untagged' => $nm($p['untagNetworkIds'] ?? []), 'poe' => ['on', 'off', 'ไม่เปลี่ยน'][(int)($p['poe'] ?? 2)] ?? null,
                     'rate_limit' => (int)($p['bandWidthCtrlType'] ?? 0) === 1 ? ($p['bandCtrl'] ?? null) : null, 'loopback_detect' => $p['loopbackDetectEnable'] ?? null, 'stp' => $p['spanningTreeEnable'] ?? null], $this->list($c, "$s/lan-profiles"));
             }],
            ['name' => 'omada_port_set', 'write' => true,
             'description' => 'ตั้งค่าพอร์ตสวิตช์ Omada หนึ่งพอร์ต: enabled (เปิด/ปิดพอร์ต), poe (จ่ายไฟ), name, profile (VLAN) · ไม่ส่ง confirm = แสดงแผนพร้อมอุปกรณ์ที่ต่ออยู่กับพอร์ต',
             'params' => $one + $site + $sw + $port + ['enabled' => ['boolean', 'false = ปิดพอร์ต', false], 'poe' => ['boolean', 'false = ตัดไฟ PoE', false], 'name' => ['string', 'ชื่อพอร์ต', false], 'profile' => ['string', 'ชื่อ port profile (omada_port_profiles)', false]],
             'preview' => fn($a) => $this->portSet($a, false), 'fn' => fn($a) => $this->portSet($a, true)],
            ['name' => 'omada_port_poe_set', 'write' => true, 'description' => 'เปิด/ปิด PoE ของพอร์ตสวิตช์ Omada (ปิด = อุปกรณ์ที่พอร์ตนั้นดับ)',
             'params' => $one + $site + $sw + $port + ['enabled' => ['boolean', 'true = จ่ายไฟ, false = ตัดไฟ', true]],
             'preview' => fn($a) => $this->portSet($poe($a), false), 'fn' => fn($a) => $this->portSet($poe($a), true)],
            ['name' => 'omada_port_power_cycle', 'write' => true, 'description' => 'ตัดไฟ PoE ของพอร์ตสวิตช์ Omada แล้วจ่ายใหม่ เพื่อรีสตาร์ท AP/กล้องที่ค้าง — อุปกรณ์ที่พอร์ตนั้นดับชั่วครู่ · ถ้าเป็น AP ของ Omada ให้รอด้วย omada_wait_device',
             'params' => $one + $site + $sw + $port, 'preview' => fn($a) => $this->portCycle($a, false), 'fn' => fn($a) => $this->portCycle($a, true)],
            ['name' => 'omada_firewall_rules', 'write' => false, 'description' => 'กฎ ACL ของ site Omada (gateway / สวิตช์ / EAP)',
             'params' => $one + $site,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $o = ['controller' => $c];
                 foreach (['gateway' => 'osg-acls', 'switch' => 'osw-acls', 'eap' => 'eap-acls'] as $k => $p) {
                     try { $o[$k] = array_map(fn($r) => ['enabled' => (bool)($r['status'] ?? false), 'action' => !empty($r['policy']) ? 'allow' : 'drop'] + array_diff_key((array)$r, ['status' => 1, 'policy' => 1]), $this->list($c, "$s/acls/$p")); }
                     catch (\Throwable $e) { $o[$k] = 'อ่านไม่ได้: ' . mb_substr($e->getMessage(), 0, 150); }
                 }
                 return $o;
             }],
            ['name' => 'omada_stats_history', 'write' => false, 'description' => 'สถิติย้อนหลังของ site Omada ตามช่วงเวลา: จำนวน client, traffic ของ AP/สวิตช์, AP ที่มี traffic มากสุด',
             'params' => $one + $site + ['start' => ['string', 'เวลาเริ่ม เช่น "2026-12-08 07:00", "today 07:00", "yesterday" (ค่าเริ่มต้น 24 ชั่วโมงที่แล้ว)', false], 'end' => ['string', 'เวลาสิ้นสุด (ไม่ระบุ = ตอนนี้)', false]],
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); [$t0, $t1] = self::range($a, 86400); $q = "?start=$t0&end=$t1";
                 $r = $this->many($c, ['clients' => "$s/dashboard/client-activity$q", 'traffic' => "$s/dashboard/traffic-activities$q", 'top_aps' => "$s/dashboard/most-active-eaps$q", 'total_clients' => "$s/dashboard/past-client-num$q"]);
                 $miss = array_keys(array_filter($r, fn($v) => $v === null));
                 array_walk_recursive($r, function (&$v, $k) { if ($k === 'time' && is_numeric($v)) $v = self::when($v); });
                 return ['controller' => $c, 'from' => self::when($t0), 'to' => self::when($t1)] + array_filter($r, fn($v) => $v !== null) + ($miss ? ['unavailable' => $miss] : []) + ['units' => 'traffic เป็น MB, top_aps เป็น GB'];
             }],
        ];
    }

    // ---------------------------------------------------------------- ตัวช่วย
    /** [ชื่อ controller, '/sites/{id}'] */
    private function ctx(array $a): array
    {
        $c = $this->pick($a);
        return [$c, '/sites/' . rawurlencode($this->siteId($c, $a))];
    }

    private static function type(array $d): string { return strtolower((string)($d['type'] ?? '')); }
    private static function stateText(array $d): string { return self::DETAIL[(int)($d['detailStatus'] ?? -1)] ?? self::STATE[(int)($d['status'] ?? 0)] ?? '?'; }
    /** เวลาจาก controller เป็น ms บ้าง วินาทีบ้าง */
    private static function secs(mixed $t): int { $t = (int)$t; return $t > 100000000000 ? intdiv($t, 1000) : $t; }
    private static function when(mixed $t): ?string { $t = self::secs($t); return $t > 0 ? date('Y-m-d H:i', $t) : null; }
    private static function span(int $s): string
    {
        return $s >= 86400 ? intdiv($s, 86400) . ' วัน ' . intdiv($s % 86400, 3600) . ' ชม.' : ($s >= 3600 ? intdiv($s, 3600) . ' ชม. ' . intdiv($s % 3600, 60) . ' นาที' : intdiv($s, 60) . ' นาที');
    }

    /** "31day(s) 19m 33s" → วินาที */
    private static function upSecs(mixed $u): ?int
    {
        if (is_numeric($u)) return (int)$u;
        if (!preg_match_all('/(\d+)\s*(d|h|m|s)/i', (string)$u, $m, PREG_SET_ORDER)) return null;
        return (int)array_sum(array_map(fn($x) => (int)$x[1] * ['d' => 86400, 'h' => 3600, 'm' => 60, 's' => 1][strtolower($x[2])], $m));
    }

    /** รีบูตแล้วหรือยัง: ออนไลน์ และ uptime สั้นกว่าเวลาที่ผ่านมา (controller ไม่บอก uptime = ต้องเคยเห็นหลุด) */
    private static function rebooted(array $d, int $elapsed, int $slack, bool $sawDown): bool
    {
        if (!self::online($d)) return false;
        $up = self::upSecs($d['uptime'] ?? null);
        return $up === null ? $sawDown : $up <= $elapsed + $slack;
    }

    /** ช่วงเวลา [เริ่ม, จบ] เป็นวินาที จากพารามิเตอร์ start/end */
    private static function range(array $a, int $back): array
    {
        $p = function (string $k, int $def) use ($a) {
            if (trim((string)($a[$k] ?? '')) === '') return $def;
            $t = strtotime((string)$a[$k]);
            if ($t === false) throw new \InvalidArgumentException("$k อ่านเวลาไม่ได้");
            return $t;
        };
        $end = $p('end', time()); $start = $p('start', $end - $back);
        if ($start >= $end) throw new \InvalidArgumentException('start ต้องมาก่อน end');
        return [$start, $end];
    }

    /** MAC ล้วน 12 หลัก (ไม่ใช่ MAC ได้ '') */
    private static function hex(string $m): string
    {
        return preg_match('/^([0-9a-f]{2}[:-]?){5}[0-9a-f]{2}$/i', trim($m)) ? strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $m)) : '';
    }

    private static function isDevice(array $d, string $q): bool
    {
        return strcasecmp((string)($d['name'] ?? ''), $q) === 0 || (self::hex($q) !== '' && self::hex($q) === self::hex((string)$d['mac']));
    }

    /** อุปกรณ์หนึ่งตัวจาก MAC, ชื่อเต็ม หรือส่วนของชื่อ */
    private function device(string $c, string $s, string $q, string $type = ''): array
    {
        $q = trim($q);
        if ($q === '') throw new \InvalidArgumentException('ต้องระบุอุปกรณ์');
        $all = array_values(array_filter($this->list($c, "$s/devices"), fn($d) => $type === '' || self::type($d) === $type));
        $m = array_values(array_filter($all, fn($d) => self::isDevice($d, $q))) ?: array_values(array_filter($all, fn($d) => mb_stripos((string)($d['name'] ?? ''), $q) !== false));
        if (count($m) === 1) return $m[0];
        $names = fn($l) => implode(', ', array_map(fn($d) => $d['name'] ?? $d['mac'], $l));
        throw new \InvalidArgumentException($m ? 'ตรงกับหลายตัว ระบุให้แคบลง: ' . $names($m) : "ไม่พบ \"$q\" — มี: " . $names($all));
    }

    private function networks(string $c, string $s): array
    {
        try { return $this->list($c, "v2:$s/lan-networks"); } catch (OmadaError) { return $this->list($c, "$s/lan-networks"); }
    }

    private static function swPath(string $s, array $d): string
    {
        return "$s/switches/" . (($d['subtype'] ?? '') === 'es' ? 'es/' : '') . self::mac((string)$d['mac']);
    }

    private function switchInfo(string $c, string $s, array $d): array
    {
        if ((int)($d['status'] ?? 0) === 2) throw new \RuntimeException(($d['name'] ?? $d['mac']) . ' ยังไม่ได้รับเข้าระบบ (pending) จึงอ่าน/ตั้งค่าพอร์ตไม่ได้');
        return (array)$this->req($c, 'GET', self::swPath($s, $d));
    }

    /** [สวิตช์, พอร์ต => สถานะ + สิ่งที่ต่ออยู่] */
    private function ports(string $c, string $s, string $q): array
    {
        $d = $this->device($c, $s, $q, 'switch'); $hex = self::hex((string)$d['mac']); $on = [];
        foreach ($this->list($c, "$s/devices") as $x) {
            if (self::hex((string)($x['uplinkDeviceMac'] ?? '')) === $hex) $on[(int)($x['uplinkDevicePort'] ?? 0)]['devices'][] = ($x['name'] ?? $x['mac']) . ' (' . self::stateText($x) . ')';
        }
        try {
            foreach ($this->list($c, "$s/clients") as $x) if (self::hex((string)($x['switchMac'] ?? '')) === $hex) $on[(int)($x['port'] ?? 0)]['clients'][] = trim(($x['name'] ?? $x['hostName'] ?? '') . ' ' . $x['mac']);
        } catch (OmadaError) {}
        $out = [];
        foreach ((array)($this->switchInfo($c, $s, $d)['portList'] ?? []) as $p) {
            $n = (int)$p['port'];
            $out[$n] = ['port' => $n, 'name' => $p['name'] ?? '', 'enabled' => (int)($p['status'] ?? 1) === 1, 'poe' => isset($p['poeMode']) ? (int)$p['poeMode'] === 1 : null, 'profile' => $p['profileName'] ?? '', 'profile_id' => $p['profileId'] ?? '',
                'override' => (bool)($p['profileOverrideEnable'] ?? false), 'lag' => (bool)($p['lagPort'] ?? false)] + ($on[$n] ?? []);
        }
        return [$d, $out];
    }

    // ---------------------------------------------------------------- คำสั่งแก้ไข
    private function portSet(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); [$d, $ports] = $this->ports($c, $s, (string)$a['mac']); $n = (int)$a['port'];
        $p = $ports[$n] ?? throw new \InvalidArgumentException("ไม่พบพอร์ต $n");
        $ops = []; $chg = [];
        $txt = fn($v) => is_bool($v) ? ($v ? 'เปิด' : 'ปิด') : (string)$v;
        $diff = function (string $k, mixed $v) use ($p, &$chg, $txt): bool { if ($p[$k] === $v) return false; $chg[] = "$k: {$txt($p[$k])} → {$txt($v)}"; return true; };
        if (trim((string)($a['profile'] ?? '')) !== '') {
            $l = $this->list($c, "$s/lan-profiles"); $q = trim((string)$a['profile']);
            $f = array_values(array_filter($l, fn($x) => strcasecmp((string)($x['name'] ?? ''), $q) === 0 || ($x['id'] ?? '') === $q));
            if (count($f) !== 1) throw new \InvalidArgumentException('ไม่พบ profile — มี: ' . implode(', ', array_column($l, 'name')));
            if ($f[0]['id'] !== $p['profile_id']) { $chg[] = "profile: {$p['profile']} → {$f[0]['name']}"; $ops[] = ['profile', ['profileId' => $f[0]['id']]]; }
        }
        if (isset($a['poe'])) {
            if ($p['poe'] === null) throw new \InvalidArgumentException('พอร์ตนี้ไม่มี PoE');
            if ($diff('poe', (bool)$a['poe'])) {
                if (!$p['override']) { $chg[] = 'เปิด profile override ของพอร์ตนี้ (จำเป็นก่อนตั้ง PoE แยกจาก profile)'; $ops[] = ['profile-override', ['profileOverrideEnable' => true]]; }
                $ops[] = ['poe-mode', ['poeMode' => $a['poe'] ? 1 : 0]];
            }
        }
        $name = mb_substr(trim((string)($a['name'] ?? '')), 0, 128);
        if ($name !== '' && $diff('name', $name)) $ops[] = ['name', ['name' => $name]];
        if (isset($a['enabled']) && $diff('enabled', (bool)$a['enabled'])) {
            if ($p['lag']) throw new \InvalidArgumentException('พอร์ตนี้อยู่ใน LAG เปิด/ปิดจากที่นี่ไม่ได้');
            $ops[] = ['status', ['status' => $a['enabled'] ? 1 : 0]];
        }
        $o = ['controller' => $c, 'switch' => $d['name'] ?? $d['mac'], 'port' => $n, 'changes' => $chg ?: ['(ไม่มีอะไรเปลี่ยน)'], 'connected' => self::pickKeys($p, ['devices', 'clients'])];
        if (array_intersect(['profile', 'poe-mode', 'status'], array_column($ops, 0))) {
            $o['warning'] = 'อุปกรณ์ที่ต่อพอร์ตนี้อาจหลุดหรือดับ · controller ไม่บอกว่าพอร์ตไหนเป็น uplink ของสวิตช์ ตรวจให้แน่ใจว่าไม่ใช่พอร์ตนี้'
                . (!empty($d['uplinkDeviceName']) ? " (สวิตช์นี้ต่อขึ้นไปที่ {$d['uplinkDeviceName']} port " . ($d['uplinkDevicePort'] ?? '?') . ')' : '');
        }
        if (!$apply) return $o;
        $base = "$s/switches/" . self::mac((string)$d['mac']) . "/ports/$n";
        foreach ($ops as $i => [$path, $body]) {
            try { $this->req($c, 'PUT', "$base/$path", $body); }
            catch (\Throwable $e) { throw new \RuntimeException("ตั้ง $path ไม่สำเร็จ: " . $e->getMessage() . ($i ? ' · ทำไปแล้ว: ' . implode(', ', array_column(array_slice($ops, 0, $i), 0)) : '')); }
        }
        return $o + ($ops ? ['now' => array_diff_key($this->ports($c, $s, (string)$d['mac'])[1][$n] ?? [], ['devices' => 1, 'clients' => 1, 'profile_id' => 1])] : []);
    }

    private function portCycle(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); [$d, $ports] = $this->ports($c, $s, (string)$a['mac']); $n = (int)$a['port'];
        $p = $ports[$n] ?? throw new \InvalidArgumentException("ไม่พบพอร์ต $n");
        if (!$p['poe']) throw new \InvalidArgumentException("พอร์ต $n ไม่ได้เปิด PoE อยู่");
        $o = ['controller' => $c, 'switch' => $d['name'] ?? $d['mac'], 'port' => $n, 'connected' => self::pickKeys($p, ['devices', 'clients'])];
        if (!$apply) return $o + ['action' => 'ตัดไฟ PoE แล้วจ่ายใหม่'];
        $sw = "$s/switches/" . self::mac((string)$d['mac']);
        try {
            $r = (array)$this->req($c, 'POST', "$sw/multi-ports/poe-recovery", ['ports' => [$n]]);
            if (!empty($r['deviceResult']['failPorts'])) throw new \RuntimeException('สวิตช์แจ้งว่าตัดไฟพอร์ตนี้ไม่สำเร็จ');
            return $o + ['result' => 'ตัดไฟและจ่ายใหม่แล้ว'];
        } catch (OmadaError $e) {
            if ($e->getCode() !== -404 && !str_contains($e->getMessage(), 'Unsupported')) throw $e;
        }
        // controller รุ่นที่ไม่มี poe-recovery: ปิดแล้วเปิดเอง · คืนค่า override เดิมเมื่อเสร็จ
        if (!$p['override']) $this->req($c, 'PUT', "$sw/ports/$n/profile-override", ['profileOverrideEnable' => true]);
        try { $this->req($c, 'PUT', "$sw/ports/$n/poe-mode", ['poeMode' => 0]); }
        catch (\Throwable $e) {
            if (!$p['override']) { try { $this->req($c, 'PUT', "$sw/ports/$n/profile-override", ['profileOverrideEnable' => false]); } catch (\Throwable) {} }
            throw $e;
        }
        sleep(8);
        for ($i = 1; ; $i++) {
            try { $this->req($c, 'PUT', "$sw/ports/$n/poe-mode", ['poeMode' => 1]); break; }
            catch (\Throwable $e) {
                if ($i >= 4) throw new \RuntimeException("ปิดไฟแล้วแต่เปิดกลับไม่สำเร็จ พอร์ต $n อาจยังไม่มีไฟ ให้สั่ง omada_port_poe_set enabled=true: " . $e->getMessage());
                sleep(5);
            }
        }
        if (!$p['override']) $this->req($c, 'PUT', "$sw/ports/$n/profile-override", ['profileOverrideEnable' => false]);
        return $o + ['result' => 'ปิดไฟ 8 วินาทีแล้วเปิดใหม่ (controller รุ่นนี้ไม่มีคำสั่ง PoE recovery)'];
    }

    private function deviceRename(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); $d = $this->device($c, $s, (string)$a['device']); $name = mb_substr(trim((string)$a['name']), 0, 128);
        if ($name === '') throw new \InvalidArgumentException('ต้องระบุชื่อ');
        $path = ['ap' => "$s/aps/" . self::mac((string)$d['mac']), 'switch' => self::swPath($s, $d)][self::type($d)] ?? throw new \InvalidArgumentException('เปลี่ยนชื่อได้เฉพาะ AP และสวิตช์');
        if ($apply) $this->req($c, 'PATCH', "$path/general-config", ['name' => $name]);
        return ['controller' => $c, 'mac' => $d['mac'], 'name' => ($d['name'] ?? '-') . " → $name"];
    }

    private static function newer(array $f): bool
    {
        $new = trim((string)($f['lastFwVer'] ?? ''));
        return $new !== '' && $new !== trim((string)($f['curFwVer'] ?? ''));
    }

    private function upgrade(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); $d = $this->device($c, $s, (string)$a['device']); $p = "$s/devices/" . self::mac((string)$d['mac']);
        if (!self::online($d)) throw new \RuntimeException(($d['name'] ?? $d['mac']) . ' ไม่ออนไลน์ สั่งอัปเดตไม่ได้');
        $f = (array)$this->req($c, 'GET', "$p/latest-firmware-info");
        if (!self::newer($f)) throw new \InvalidArgumentException('ไม่มี firmware ใหม่ (ใช้อยู่ ' . ($f['curFwVer'] ?? '?') . ')');
        $o = ['controller' => $c, 'device' => $d['name'] ?? $d['mac'], 'mac' => $d['mac'], 'firmware' => ($f['curFwVer'] ?? '?') . " → {$f['lastFwVer']}", 'release_notes' => mb_substr((string)($f['fwReleaseLog'] ?? ''), 0, 1500)];
        if (!$apply) return $o + ['warning' => 'อุปกรณ์รีบูต ผู้ใช้ที่ต่ออยู่หลุด 3–10 นาที'];
        $this->req($c, 'POST', "$p/start-online-upgrade");
        return $o + ['result' => 'สั่งอัปเดตแล้ว — รอด้วย omada_wait_device ห้ามตัดไฟ'];
    }

    private function pending(string $c, string $s): array
    {
        try { return $this->list($c, "$s/grid/devices/pending"); }
        catch (OmadaError) { return array_values(array_filter($this->list($c, "$s/devices"), fn($d) => (int)($d['status'] ?? 0) === 2)); }
    }

    private function adopt(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); $want = []; $list = [];
        foreach (array_filter(array_map('trim', explode(',', (string)$a['devices']))) as $m) $want[self::mac($m)] = true;
        if (!$want) throw new \InvalidArgumentException('ต้องระบุ devices');
        foreach ($this->pending($c, $s) as $d) if (isset($want[self::mac((string)$d['mac'])])) $list[self::mac((string)$d['mac'])] = $d;
        if ($miss = array_diff_key($want, $list)) throw new \InvalidArgumentException('ไม่อยู่ในรายการรอรับเข้าระบบ: ' . implode(', ', array_keys($miss)) . ' — ดูด้วย omada_pending_devices');
        $name = mb_substr(trim((string)($a['name'] ?? '')), 0, 128);
        if ($name !== '' && count($list) > 1) throw new \InvalidArgumentException('name ใช้ได้เมื่อรับเข้าทีละตัว');
        $o = ['controller' => $c];
        if (!$apply) {
            $o['will_adopt'] = array_values(array_map(fn($d) => self::pickKeys($d, ['name', 'mac', 'ip', 'model', 'type', 'uptime']), $list));
            if (array_filter($list, fn($d) => self::type($d) === 'switch')) $o['warning'] = 'มีสวิตช์ในรายการ: ค่า VLAN/พอร์ตที่ตั้งไว้ในตัวสวิตช์จะถูกแทนด้วยค่าของ site ถ้ากำลังใช้งานอยู่ เครือข่ายหลังสวิตช์อาจล่ม — สำรองค่าของสวิตช์ และเตรียม LAN/port profile ใน site ก่อน';
            return $o;
        }
        $wait = [];
        foreach ($list as $m => $d) {
            try { $this->req($c, 'POST', "$s/devices/$m/start-adopt", []); $wait[$m] = true; }
            catch (\Throwable $e) { $o['devices'][$m] = 'สั่งไม่สำเร็จ: ' . $e->getMessage(); }
        }
        @set_time_limit(300); $end = time() + 150;
        while ($wait && time() < $end) {
            sleep(5);
            $now = []; try { foreach ($this->list($c, "$s/devices") as $d) $now[self::mac((string)$d['mac'])] = $d; } catch (\Throwable) {}
            foreach (array_keys($wait) as $m) {
                $x = $now[$m] ?? []; $st = (int)($x['detailStatus'] ?? -1);
                if ($x && self::online($x)) {
                    $o['devices'][$m] = 'รับเข้าระบบแล้ว';
                    if ($name !== '') {
                        try { $this->deviceRename(['device' => $m, 'name' => $name] + $a, true); $o['devices'][$m] .= " และตั้งชื่อ \"$name\""; }
                        catch (\Throwable $e) { $o['devices'][$m] .= ' แต่ตั้งชื่อไม่สำเร็จ: ' . $e->getMessage(); }
                    }
                    unset($wait[$m]);
                } elseif ($st === 24 || $st === 25) {
                    $r = []; try { $r = (array)$this->req($c, 'GET', "$s/devices/$m/adopt-result"); } catch (\Throwable) {}
                    $o['devices'][$m] = 'ไม่สำเร็จ (รหัส ' . ($r['adoptErrorCode'] ?? '?') . ')' . ((int)($r['adoptFailedType'] ?? 0) === -2 ? ' — อุปกรณ์ตั้งรหัสผ่านไว้แล้ว ให้กด adopt ในหน้า controller แล้วใส่รหัสเอง หรือรีเซ็ตอุปกรณ์เป็นค่าโรงงาน' : '');
                    unset($wait[$m]);
                }
            }
            Progress::emit('รับอุปกรณ์เข้าระบบ… เหลือ ' . count($wait));
        }
        foreach (array_keys($wait) as $m) $o['devices'][$m] = 'ยังไม่เสร็จใน 150 วินาที — เช็กด้วย omada_offline_since';
        return $o;
    }

    private function restartBatch(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); $all = $this->list($c, "$s/devices");
        $want = array_filter(array_map('trim', explode(',', (string)($a['devices'] ?? ''))));
        $model = trim((string)($a['model'] ?? '')); $part = trim((string)($a['name_contains'] ?? ''));
        if (!$want && $model === '' && $part === '' && empty($a['all_aps'])) throw new \InvalidArgumentException('ระบุ devices, model, name_contains หรือ all_aps=true');
        foreach ($want as $w) if (!array_filter($all, fn($d) => self::isDevice($d, $w))) throw new \InvalidArgumentException("ไม่พบ \"$w\"");
        $q = ['ap' => [], 'switch' => []]; $res = [];
        foreach ($all as $d) {
            $t = self::type($d); $m = self::mac((string)$d['mac']);
            if (!isset($q[$t])) continue;
            $ok = $want ? (bool)array_filter($want, fn($w) => self::isDevice($d, $w))
                : ($t === 'ap' || !empty($a['include_switches'])) && ($model === '' || mb_stripos((string)($d['model'] ?? ''), $model) !== false) && ($part === '' || mb_stripos((string)($d['name'] ?? ''), $part) !== false);
            if (!$ok) continue;
            if (self::online($d)) $q[$t][$m] = $d['name'] ?? $m; else $res[$m] = ['name' => $d['name'] ?? $m, 'result' => 'ข้าม (' . self::stateText($d) . ')'];
        }
        $total = count($q['ap']) + count($q['switch']);
        if (!$total) throw new \InvalidArgumentException('ไม่มีอุปกรณ์ออนไลน์ตามเงื่อนไข');
        $size = max(1, min(10, (int)($a['batch_size'] ?? 2))); $timeout = max(120, min(1800, (int)($a['timeout_per_device'] ?? 600))); $max = max(1, (int)($a['max_stuck'] ?? 3));
        if (!$apply) return ['controller' => $c, 'will_restart' => array_map('array_values', $q), 'batch_size' => $size, 'skipped' => array_values($res), 'estimate_minutes' => 3 * (int)ceil(count($q['ap']) / $size) + 4 * count($q['switch'])];
        @set_time_limit(0); @ignore_user_abort(true);
        $done = $stuck = 0; $t0 = time();
        foreach (['ap' => $size, 'switch' => 1] as $t => $n) {
            $run = [];
            while (($q[$t] && $stuck < $max) || $run) {
                while ($q[$t] && $stuck < $max && count($run) < $n) {
                    $m = (string)array_key_first($q[$t]); $nm = $q[$t][$m]; unset($q[$t][$m]);
                    try { $this->req($c, 'POST', "$s/devices/$m/reboot"); $run[$m] = ['t' => time(), 'name' => $nm, 'down' => false]; }
                    catch (\Throwable $e) { $res[$m] = ['name' => $nm, 'result' => 'สั่งไม่สำเร็จ: ' . mb_substr($e->getMessage(), 0, 150)]; $stuck++; }
                }
                if (!$run) continue;
                sleep(10);
                $now = []; try { foreach ($this->list($c, "$s/devices") as $d) $now[self::mac((string)$d['mac'])] = $d; } catch (\Throwable) {}
                foreach ($run as $m => $r) {
                    $el = time() - $r['t']; $d = $now[$m] ?? null;
                    if ($d && !self::online($d)) $run[$m]['down'] = true;
                    if ($d && $el >= 30 && self::rebooted($d, $el, 60, $r['down'])) { $res[$m] = ['name' => $r['name'], 'result' => 'กลับมาแล้ว', 'seconds' => $el]; $done++; unset($run[$m]); }
                    elseif ($el >= $timeout) { $res[$m] = ['name' => $r['name'], 'result' => "ยังไม่กลับมาใน $timeout วินาที"]; $stuck++; unset($run[$m]); }
                }
                Progress::emit("รีบูต Omada: เสร็จ $done/$total" . ($run ? ' · กำลังรอ ' . implode(', ', array_column($run, 'name')) : '') . ($stuck ? " · มีปัญหา $stuck" : ''));
            }
        }
        foreach ($q as $l) foreach ($l as $m => $nm) $res[$m] = ['name' => $nm, 'result' => "ไม่ได้สั่ง (หยุดเพราะมีปัญหาครบ $max ตัว)"];
        return ['controller' => $c, 'restarted' => $done, 'total' => $total, 'problems' => $stuck, 'minutes' => round((time() - $t0) / 60, 1), 'devices' => array_values($res)];
    }

    private function apiCheck(array $a): array
    {
        [$c, $s] = $this->ctx($a); $ap = $sw = null; $w = $id = '';
        foreach ($this->list($c, "$s/devices") as $d) {
            if (!self::online($d)) continue;
            if (self::type($d) === 'ap') $ap ??= self::mac((string)$d['mac']); elseif (self::type($d) === 'switch') $sw ??= self::swPath($s, $d);
        }
        try { foreach ($this->ssids($c, $s) as $x) { [$w, $id] = [$x['wlan_id'], $x['ssidId']]; break; } } catch (\Throwable) {}
        $pg = '?page=1&pageSize=10'; $ts = '?start=' . (time() - 3600) . '&end=' . time(); $ms = "$pg&filters.timeStart=" . (time() - 86400) . '000&filters.timeEnd=' . time() . '000';
        $t = ['clients' => ["$s/clients$pg", 'omada_clients, omada_wifi_clients, omada_ap_load'], 'events' => ["$s/logs/events$ms", 'omada_events'], 'alerts' => ["$s/logs/alerts$ms", 'omada_alerts'],
            'known clients' => ["$s/insight/clients$pg", 'omada_blocked_clients'], 'rogue APs' => ["$s/insight/rogueaps$pg", 'omada_rogue_aps, omada_rf_environment'],
            'WLAN groups' => ["$s/wireless-network/wlans", 'omada_wlans, omada_wlan_set'], 'mesh' => ["$s/mesh", 'omada_meshing_set'],
            'LAN networks v2' => ["v2:$s/lan-networks$pg", 'omada_networks (มี v1 สำรอง)'], 'LAN networks v1' => ["$s/lan-networks$pg", 'omada_networks'], 'port profiles' => ["$s/lan-profiles$pg", 'omada_port_profiles, omada_port_set'],
            'pending devices' => ["$s/grid/devices/pending$pg", 'omada_pending_devices, omada_device_adopt (มีวิธีสำรอง)'], 'overview' => ["$s/dashboard/overview-diagram", 'omada_health'], 'wifi summary' => ["$s/dashboard/wifi-summary$ts", 'omada_health'],
            'channel stats' => ["$s/dashboard/channels", 'omada_health'], 'client history' => ["$s/dashboard/client-activity$ts", 'omada_stats_history'], 'traffic history' => ["$s/dashboard/traffic-activities$ts", 'omada_stats_history'],
            'ACL gateway' => ["$s/acls/osg-acls$pg", 'omada_firewall_rules'], 'ACL switch' => ["$s/acls/osw-acls$pg", 'omada_firewall_rules'], 'ACL EAP' => ["$s/acls/eap-acls$pg", 'omada_firewall_rules']];
        if ($id !== '') $t['SSID detail'] = ["$s/wireless-network/wlans/$w/ssids/$id", 'omada_wlans (รายละเอียด), omada_wlan_set'];
        if ($ap) {
            foreach (['radio-config' => 'omada_radio_settings, omada_radio_set', 'radios' => 'omada_ap_load, omada_device_stats', 'available-channel' => 'omada_radio_set (เปลี่ยนช่อง)', 'wired-uplink' => 'omada_device_stats', 'general-config' => 'omada_device_rename',
                'rf-scan-result' => 'omada_rf_scan_results'] as $p => $use) $t["AP $p"] = ["$s/aps/$ap/$p", $use];
            $t += ['AP rf-scan-result v2' => ["v2:$s/aps/$ap/rf-scan-result", 'omada_rf_scan_results (มี v1 สำรอง)'], 'firmware' => ["$s/devices/$ap/latest-firmware-info", 'omada_firmware_status, omada_device_upgrade']];
        }
        if ($sw) $t['switch info'] = [$sw, 'omada_switch_ports, omada_port_set, omada_port_power_cycle'];
        $ok = []; $bad = [];
        foreach ($t as $k => [$p, $use]) {
            try { $this->req($c, 'GET', $p); $ok[] = $k; }
            catch (\Throwable $e) { $bad[] = ['api' => $k, 'tools' => $use, 'reason' => $e->getCode() === -404 ? 'controller รุ่นนี้ไม่มี API นี้' : mb_substr($e->getMessage(), 0, 160)]; }
        }
        $skip = array_filter([$ap ? null : 'AP (ไม่มี AP ออนไลน์)', $sw ? null : 'สวิตช์ (ไม่มีสวิตช์ที่รับเข้าระบบและออนไลน์)', $id !== '' ? null : 'รายละเอียด SSID (ไม่มี SSID)']);
        return ['controller' => $c, 'available' => $ok, 'unavailable' => $bad, 'not_checked' => array_values($skip), 'note' => 'ตรวจเฉพาะคำสั่งอ่าน · คำสั่งแก้ไขต้องใช้ Open API app ที่มีสิทธิ์แก้ไข · ส่วนที่ไม่มี API ให้อัปเดต controller'];
    }
}
