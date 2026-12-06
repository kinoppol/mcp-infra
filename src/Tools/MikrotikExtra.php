<?php
namespace Mcp\Tools;

/**
 * tool เพิ่มเติมของ MikroTik — ใช้ใน class Mikrotik (path เดียวกันทั้ง REST และ RouterOS API)
 * สถานะ: tool อ่านทดสอบกับเครื่องจริงเท่าที่เครื่องมีฟีเจอร์ · tool แก้ไขยังไม่ได้ลองกับของจริง
 */
trait MikrotikExtra
{
    private const WIFI_PATHS = ['wifi' => '/interface/wifi', 'wifiwave2' => '/interface/wifiwave2', 'wireless' => '/interface/wireless'];
    private const LOCKOUT_SERVICES = ['api', 'api-ssl', 'www', 'www-ssl', 'winbox'];

    /** อ่าน path ถ้ามี (ไม่มีแพ็กเกจ/ฟีเจอร์ = null) */
    private function tryGet(string $r, string $p): ?array
    {
        try { return (array)$this->get($r, $p); } catch (\Throwable) { return null; }
    }

    /** ชนิด WiFi ที่เครื่องมี: [ชื่อ, path] หรือ null */
    private function wifiKind(string $r): ?array
    {
        foreach (self::WIFI_PATHS as $k => $p) if ($this->tryGet($r, $p)) return [$k, $p];
        return null;
    }

    private function byName(string $r, string $path, string $name, string $field = 'name'): array
    {
        foreach ((array)$this->get($r, $path) as $x) if ((string)($x[$field] ?? '') === $name) return (array)$x;
        throw new \InvalidArgumentException("ไม่พบ \"$name\" ใน $path");
    }

    private static function normMac(string $m): string
    {
        $h = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $m) ?? '');
        if (strlen($h) !== 12) throw new \InvalidArgumentException('MAC ไม่ถูกต้อง');
        return implode(':', str_split($h, 2));
    }

    private static function rate(string $v): string
    {
        $v = trim($v);
        if (!preg_match('/^\d+[kKMG]?(\/\d+[kKMG]?)?$/', $v)) throw new \InvalidArgumentException('อัตราเช่น 10M หรือ 5M/20M (upload/download)');
        return str_contains($v, '/') ? $v : "$v/$v";
    }

    /** แผน/ทำ: เปลี่ยน field ของรายการเดียว → ['changes' => […]] */
    private function patchItem(string $r, string $path, array $item, array $set, bool $apply, array $extra = []): array
    {
        $changes = [];
        foreach ($set as $k => $v) if ((string)($item[$k] ?? '') !== (string)$v) $changes[$k] = ($item[$k] ?? '-') . ' → ' . $v;
        if (!$changes) throw new \InvalidArgumentException('ไม่มีอะไรเปลี่ยน (ค่าเดิมอยู่แล้ว)');
        $o = ['router' => $r] + $extra + ['changes' => $changes];
        if (!$apply) return $o + ['note' => 'แผนเท่านั้น ยังไม่ได้เปลี่ยน'];
        self::req($this->hosts[$r], 'PATCH', $path . '/' . rawurlencode((string)$item['.id']), array_intersect_key($set, $changes));
        return $o + ['done' => true];
    }

    private function wifiApply(array $a, bool $apply): array
    {
        $r = $this->pick($a);
        [$kind, $path] = $this->wifiKind($r) ?? throw new \RuntimeException('เครื่องนี้ไม่มี WiFi (wireless/wifi)');
        $it = $this->byName($r, $path, self::iface((string)$a['interface']));
        $set = [];
        if (isset($a['disabled'])) $set['disabled'] = $a['disabled'] ? 'true' : 'false';
        $legacy = $kind === 'wireless';
        if (isset($a['ssid'])) {
            $s = trim((string)$a['ssid']);
            if ($s === '' || strlen($s) > 32) throw new \InvalidArgumentException('SSID 1–32 ตัวอักษร');
            $set[$legacy ? 'ssid' : 'configuration.ssid'] = $s;
        }
        if (isset($a['frequency'])) {
            $f = (string)$a['frequency'];
            if ($f !== 'auto' && !ctype_digit($f)) throw new \InvalidArgumentException('frequency เป็น MHz เช่น 2412, 5180 หรือ auto');
            $set[$legacy ? 'frequency' : 'channel.frequency'] = $f;
        }
        if (isset($a['tx_power'])) {
            $p = (int)$a['tx_power'];
            if ($p < 1 || $p > 30) throw new \InvalidArgumentException('tx_power 1–30 dBm');
            if ($legacy) { $set['tx-power-mode'] = 'all-rates-fixed'; $set['tx-power'] = (string)$p; }
            else $set['configuration.tx-power'] = (string)$p;
        }
        if (!$set) throw new \InvalidArgumentException('ระบุ disabled, ssid, frequency หรือ tx_power');
        return $this->patchItem($r, $path, $it, $set, $apply, ['interface' => $it['name'], 'type' => $kind,
            'warning' => 'client ที่ต่อ interface นี้จะหลุด' . (isset($set['disabled']) && $set['disabled'] === 'true' ? ' และต่อไม่ได้จนกว่าจะเปิด' : 'ชั่วครู่')]);
    }

    private function extraTools(array $one, array $all, array $search): array
    {
        $listKeep = fn(string $path, array $keep) => fn($a) => $this->each($a, $path, fn($x) => self::clean($x, $keep));
        return [
            // ---------------------------------------------------------------- อ่าน
            ['name' => 'mt_health', 'write' => false, 'description' => 'สุขภาพฮาร์ดแวร์ MikroTik: อุณหภูมิ CPU/บอร์ด, แรงดันไฟ, พัดลม, PSU (เท่าที่รุ่นนั้นมีเซนเซอร์)',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', function ($r) {
                 $h = (array)$this->get($r, '/system/health');
                 if ($h && array_is_list($h)) { $o = []; foreach ($h as $x) $o[(string)($x['name'] ?? '?')] = ($x['value'] ?? '') . (isset($x['type']) ? ' ' . $x['type'] : ''); $h = $o; }
                 return [['sensors' => $h ?: 'รุ่นนี้ไม่มีเซนเซอร์']];
             })],
            ['name' => 'mt_wireless', 'write' => false, 'description' => 'WiFi บน MikroTik (wireless v6 / wifi v7 / CAPsMAN): interface, SSID, ความถี่/ช่อง, band, tx power, เปิดอยู่ไหม, จำนวน client',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', function ($r) {
                 $o = [];
                 foreach (self::WIFI_PATHS as $k => $p) {
                     $ifs = $this->tryGet($r, $p);
                     if (!$ifs) continue;
                     $reg = $this->tryGet($r, "$p/registration-table") ?? [];
                     $cnt = [];
                     foreach ($reg as $x) $cnt[(string)($x['interface'] ?? '')] = ($cnt[(string)($x['interface'] ?? '')] ?? 0) + 1;
                     $o[$k] = array_map(fn($i) => self::clean((array)$i, ['name', 'ssid', 'configuration.ssid', 'mode', 'band', 'channel-width', 'frequency', 'channel.frequency', 'channel.band',
                         'tx-power', 'tx-power-mode', 'configuration.tx-power', 'country', 'configuration.country', 'disabled', 'running', 'master-interface', 'security', 'security-profile', 'comment'])
                         + ['clients' => $cnt[(string)($i['name'] ?? '')] ?? 0], $ifs);
                 }
                 foreach (['capsman_interfaces' => '/caps-man/interface', 'capsman_remote_caps' => '/caps-man/remote-cap', 'wifi_capsman_remote_caps' => '/interface/wifi/capsman/remote-cap'] as $k => $p) {
                     $x = $this->tryGet($r, $p);
                     if ($x) $o[$k] = array_map(fn($i) => self::clean((array)$i), $x);
                 }
                 return [$o ?: ['note' => 'เครื่องนี้ไม่มี WiFi']];
             })],
            ['name' => 'mt_wireless_clients', 'write' => false, 'description' => 'client ที่ต่อ WiFi ของ MikroTik (registration table): MAC, interface, สัญญาณ dBm, tx/rx rate, uptime — ค้นด้วย MAC ได้',
             'params' => $all + $search,
             'fn' => function ($a) {
                 $r = NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', function ($h) {
                     $rows = [];
                     foreach (self::WIFI_PATHS as $k => $p) foreach ($this->tryGet($h, "$p/registration-table") ?? [] as $x)
                         $rows[] = ['type' => $k] + self::clean((array)$x, ['interface', 'mac-address', 'ssid', 'signal', 'signal-strength', 'tx-rate', 'rx-rate', 'uptime', 'last-activity', 'band', 'comment']);
                     foreach ($this->tryGet($h, '/caps-man/registration-table') ?? [] as $x) $rows[] = ['type' => 'capsman'] + self::clean((array)$x, ['interface', 'mac-address', 'ssid', 'rx-signal', 'tx-rate', 'rx-rate', 'uptime']);
                     return $rows;
                 });
                 $q = (string)($a['search'] ?? '');
                 return isset($r['items']) ? ['items' => NetHosts::filter($r['items'], $q)] + $r : NetHosts::filter($r, $q);
             }],
            ['name' => 'mt_connections', 'write' => false, 'description' => 'การเชื่อมต่อที่ผ่าน router (connection tracking) — ค้นด้วย IP/พอร์ต เพื่อดูว่าเครื่องหนึ่งคุยกับใคร · ควรใส่ search',
             'params' => $one + ['search' => ['string', 'IP หรือพอร์ต (แนะนำให้ใส่)', false], 'limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 200)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $rows = array_map(fn($x) => self::clean((array)$x, ['protocol', 'src-address', 'dst-address', 'reply-src-address', 'tcp-state', 'timeout', 'orig-bytes', 'repl-bytes', 'connection-mark']), (array)$this->get($r, '/ip/firewall/connection'));
                 $rows = NetHosts::filter($rows, (string)($a['search'] ?? ''));
                 return ['router' => $r, 'total' => count($rows), 'connections' => array_slice($rows, 0, max(1, min(2000, (int)($a['limit'] ?? 200))))];
             }],
            ['name' => 'mt_scheduler', 'write' => false, 'description' => 'งานตั้งเวลา (scheduler) และ script บน MikroTik: ชื่อ, รอบ, รันล่าสุด, จำนวนครั้ง (ไม่แสดงเนื้อ script) — ตรวจ script แปลกปลอม',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', fn($r) => [[
                 'scheduler' => array_map(fn($x) => self::clean((array)$x, ['name', 'start-date', 'start-time', 'interval', 'next-run', 'run-count', 'on-event', 'disabled', 'owner', 'comment']), (array)$this->get($r, '/system/scheduler')),
                 'scripts' => array_map(fn($x) => self::clean((array)$x, ['name', 'owner', 'last-started', 'run-count', 'policy', 'comment']), (array)$this->get($r, '/system/script')),
             ]])],
            ['name' => 'mt_netwatch', 'write' => false, 'description' => 'Netwatch ของ MikroTik (เฝ้า ping ปลายทาง): host, สถานะ up/down, เปลี่ยนล่าสุดเมื่อไร',
             'params' => $all, 'fn' => $listKeep('/tool/netwatch', ['host', 'type', 'interval', 'status', 'since', 'comment', 'disabled'])],
            ['name' => 'mt_ppp_secrets', 'write' => false, 'description' => 'บัญชี PPP/VPN (L2TP/PPTP/SSTP/OVPN/PPPoE) บน MikroTik: ชื่อ, service, profile, IP — ไม่แสดงรหัสผ่าน',
             'params' => $all + $search, 'fn' => $listKeep('/ppp/secret', ['name', 'service', 'profile', 'local-address', 'remote-address', 'disabled', 'last-logged-out', 'comment'])],
            ['name' => 'mt_hotspot_users', 'write' => false, 'description' => 'บัญชีผู้ใช้ Hotspot บน MikroTik: ชื่อ, profile, จำกัดเวลา/ปริมาณ, ใช้ไปเท่าไร — ไม่แสดงรหัสผ่าน',
             'params' => $all + $search, 'fn' => $listKeep('/ip/hotspot/user', ['name', 'profile', 'server', 'limit-uptime', 'limit-bytes-total', 'uptime', 'bytes-in', 'bytes-out', 'disabled', 'comment'])],
            ['name' => 'mt_files', 'write' => false, 'description' => 'ไฟล์บน MikroTik (backup, export, แพ็กเกจ) พร้อมขนาดและวันที่ — ตรวจ backup ที่ค้างอยู่ในเครื่อง',
             'params' => $all + $search, 'fn' => $listKeep('/file', ['name', 'type', 'size', 'creation-time', 'last-modified'])],

            // ---------------------------------------------------------------- แก้ไข
            ['name' => 'mt_queue_set', 'write' => true, 'description' => 'แก้ simple queue ของ MikroTik ตามชื่อ: max_limit (เช่น 10M/50M = upload/download) หรือ disabled · ผลทันทีกับผู้ใช้ใน target นั้น',
             'params' => $one + ['name' => ['string', 'ชื่อ queue (จาก mt_queues)', true], 'max_limit' => ['string', 'เช่น 20M หรือ 10M/50M', false], 'disabled' => ['boolean', 'true = ปิด queue (ไม่จำกัดความเร็ว)', false]],
             'preview' => fn($a) => $this->queueSet($a, false), 'fn' => fn($a) => $this->queueSet($a, true)],
            ['name' => 'mt_queue_add', 'write' => true, 'description' => 'เพิ่ม simple queue จำกัดแบนด์วิดท์ของ IP/subnet บน MikroTik (เพิ่มท้ายรายการ — queue ที่อยู่ก่อนและครอบ target เดียวกันจะมีผลก่อน)',
             'params' => $one + ['name' => ['string', 'ชื่อ queue', true], 'target' => ['string', 'IP หรือ subnet', true], 'max_limit' => ['string', 'เช่น 20M หรือ 10M/50M', true], 'comment' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $name = trim((string)$a['name']);
                 if (!preg_match('/^[\p{L}\p{N}_.\- ]{1,64}$/u', $name)) throw new \InvalidArgumentException('ชื่อ queue ไม่ถูกต้อง');
                 foreach ((array)$this->get($r, '/queue/simple') as $x) if (($x['name'] ?? '') === $name) throw new \InvalidArgumentException('มี queue ชื่อนี้แล้ว — ใช้ mt_queue_set');
                 $body = ['name' => $name, 'target' => self::ipOrNet((string)$a['target']), 'max-limit' => self::rate((string)$a['max_limit']), 'comment' => mb_substr((string)($a['comment'] ?? 'Added by MCP'), 0, 200)];
                 self::req($this->hosts[$r], 'PUT', '/queue/simple', $body);
                 return ['router' => $r, 'added' => $body];
             }],
            ['name' => 'mt_queue_remove', 'write' => true, 'description' => 'ลบ simple queue ที่ระบบนี้สร้าง (comment ขึ้นต้นด้วย "Added by MCP") ตามชื่อ',
             'params' => $one + ['name' => ['string', 'ชื่อ queue', true]],
             'fn' => function ($a) {
                 $r = $this->pick($a); $q = $this->byName($r, '/queue/simple', (string)$a['name']);
                 if (!str_starts_with((string)($q['comment'] ?? ''), 'Added by MCP')) throw new \InvalidArgumentException('ลบได้เฉพาะ queue ที่ระบบนี้สร้าง — queue อื่นใช้ mt_queue_set disabled=true แทน');
                 self::req($this->hosts[$r], 'DELETE', '/queue/simple/' . rawurlencode((string)$q['.id']));
                 return ['router' => $r, 'removed' => $q['name']];
             }],
            ['name' => 'mt_dns_static_add', 'write' => true, 'description' => 'เพิ่ม static DNS บน MikroTik (ชื่อ → IP) เช่น ชื่อเครื่องภายใน — เครื่องที่ใช้ router เป็น DNS เห็นทันที',
             'params' => $one + ['name' => ['string', 'ชื่อโดเมน เช่น nas.local', true], 'address' => ['string', 'IP', true], 'comment' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $name = strtolower(trim((string)$a['name']));
                 if (!preg_match('/^[a-z0-9]([a-z0-9\-.]{0,251}[a-z0-9])?$/', $name)) throw new \InvalidArgumentException('ชื่อโดเมนไม่ถูกต้อง');
                 if (!filter_var($a['address'], FILTER_VALIDATE_IP)) throw new \InvalidArgumentException('IP ไม่ถูกต้อง');
                 foreach ((array)$this->get($r, '/ip/dns/static') as $x) if (($x['name'] ?? '') === $name) throw new \InvalidArgumentException("มี $name อยู่แล้ว (" . ($x['address'] ?? '') . ')');
                 self::req($this->hosts[$r], 'PUT', '/ip/dns/static', ['name' => $name, 'address' => (string)$a['address'], 'comment' => mb_substr((string)($a['comment'] ?? 'Added by MCP'), 0, 200)]);
                 return ['router' => $r, 'added' => "$name → {$a['address']}"];
             }],
            ['name' => 'mt_dns_static_remove', 'write' => true, 'description' => 'ลบ static DNS บน MikroTik ตามชื่อ',
             'params' => $one + ['name' => ['string', 'ชื่อโดเมน', true]],
             'preview' => function ($a) { $r = $this->pick($a); $x = $this->byName($r, '/ip/dns/static', strtolower(trim((string)$a['name']))); return ['router' => $r, 'remove' => ($x['name'] ?? '') . ' → ' . ($x['address'] ?? $x['cname'] ?? '')]; },
             'fn' => function ($a) {
                 $r = $this->pick($a); $x = $this->byName($r, '/ip/dns/static', strtolower(trim((string)$a['name'])));
                 self::req($this->hosts[$r], 'DELETE', '/ip/dns/static/' . rawurlencode((string)$x['.id']));
                 return ['router' => $r, 'removed' => $x['name']];
             }],
            ['name' => 'mt_dhcp_lease_remove', 'write' => true, 'description' => 'ลบ DHCP lease ตาม MAC บน MikroTik (static = เลิก fix IP · dynamic = ให้ขอ IP ใหม่)',
             'params' => $one + ['mac' => ['string', 'MAC', true]],
             'preview' => function ($a) { $r = $this->pick($a); $x = $this->byName($r, '/ip/dhcp-server/lease', self::normMac((string)$a['mac']), 'mac-address'); return ['router' => $r, 'lease' => self::clean($x, ['address', 'mac-address', 'host-name', 'dynamic', 'comment'])]; },
             'fn' => function ($a) {
                 $r = $this->pick($a); $x = $this->byName($r, '/ip/dhcp-server/lease', self::normMac((string)$a['mac']), 'mac-address');
                 self::req($this->hosts[$r], 'DELETE', '/ip/dhcp-server/lease/' . rawurlencode((string)$x['.id']));
                 return ['router' => $r, 'removed' => ($x['address'] ?? '') . ' / ' . ($x['mac-address'] ?? '')];
             }],
            ['name' => 'mt_hotspot_kick', 'write' => true, 'description' => 'เตะผู้ใช้ Hotspot ที่ล็อกอินอยู่ออก (ตาม user หรือ MAC) — ต้องล็อกอินใหม่',
             'params' => $one + ['user' => ['string', 'ชื่อผู้ใช้', false], 'mac' => ['string', 'MAC', false]],
             'fn' => fn($a) => $this->kick($a, '/ip/hotspot/active', 'user')],
            ['name' => 'mt_ppp_kick', 'write' => true, 'description' => 'ตัดการเชื่อมต่อ PPP/VPN ที่ต่ออยู่ (ตามชื่อบัญชี) — ปลายทางจะต่อใหม่เองถ้าตั้งไว้',
             'params' => $one + ['user' => ['string', 'ชื่อบัญชี PPP', true]],
             'fn' => fn($a) => $this->kick($a, '/ppp/active', 'name')],
            ['name' => 'mt_poe_set', 'write' => true, 'description' => 'ตั้งโหมด PoE ของพอร์ต MikroTik: auto-on / off / forced-on (off = อุปกรณ์ที่พอร์ตดับ)',
             'params' => $one + ['interface' => ['string', 'ชื่อพอร์ต เช่น ether5', true], 'mode' => ['string', 'auto-on, off, forced-on', true]],
             'preview' => fn($a) => $this->poeSet($a, false), 'fn' => fn($a) => $this->poeSet($a, true)],
            ['name' => 'mt_wireless_set', 'write' => true, 'description' => 'แก้ WiFi interface ของ MikroTik (wireless v6 หรือ wifi v7): disabled, ssid, frequency (MHz/auto), tx_power (dBm) · ไม่แก้รหัสผ่าน · client หลุดชั่วครู่ · เรียกครั้งแรกโดยไม่ส่ง confirm จะได้แผน',
             'params' => $one + ['interface' => ['string', 'ชื่อ interface เช่น wlan1 (จาก mt_wireless)', true], 'disabled' => ['boolean', 'true = ปิดวิทยุ', false],
                 'ssid' => ['string', 'ชื่อ SSID ใหม่', false], 'frequency' => ['string', 'MHz เช่น 2412 (ช่อง 1), 2437 (6), 2462 (11), 5180 (36) หรือ auto', false], 'tx_power' => ['integer', 'กำลังส่ง dBm (1–30)', false]],
             'preview' => fn($a) => $this->wifiApply($a, false), 'fn' => fn($a) => $this->wifiApply($a, true)],
            ['name' => 'mt_service_set', 'write' => true, 'description' => 'ปิด/เปิดบริการจัดการของ MikroTik (telnet, ftp, www, ssh, winbox, api …) หรือจำกัด IP ที่เข้าได้ (address) — ปิดช่องทางที่ MCP ใช้อยู่ไม่ได้ · จำกัด IP ผิดอาจล็อกตัวเองออก ตรวจแผนก่อน',
             'params' => $one + ['service' => ['string', 'ชื่อ service จาก mt_services เช่น telnet', true], 'disabled' => ['boolean', 'true = ปิด', false],
                 'address' => ['string', 'IP/subnet ที่อนุญาต คั่นด้วย , (ว่าง = ทุกที่)', false]],
             'preview' => fn($a) => $this->serviceSet($a, false), 'fn' => fn($a) => $this->serviceSet($a, true)],
        ];
    }

    private function queueSet(array $a, bool $apply): array
    {
        $r = $this->pick($a); $q = $this->byName($r, '/queue/simple', (string)$a['name']);
        $set = [];
        if (isset($a['max_limit'])) $set['max-limit'] = self::rate((string)$a['max_limit']);
        if (isset($a['disabled'])) $set['disabled'] = $a['disabled'] ? 'true' : 'false';
        if (!$set) throw new \InvalidArgumentException('ระบุ max_limit หรือ disabled');
        return $this->patchItem($r, '/queue/simple', $q, $set, $apply, ['queue' => $q['name'], 'target' => $q['target'] ?? '']);
    }

    private function poeSet(array $a, bool $apply): array
    {
        $r = $this->pick($a);
        if (!in_array($a['mode'] ?? '', ['auto-on', 'off', 'forced-on'], true)) throw new \InvalidArgumentException('mode: auto-on, off, forced-on');
        $e = $this->byName($r, '/interface/ethernet', self::iface((string)$a['interface']));
        if (!isset($e['poe-out'])) throw new \InvalidArgumentException('พอร์ตนี้ไม่มี PoE-out');
        return $this->patchItem($r, '/interface/ethernet', $e, ['poe-out' => $a['mode']], $apply, ['interface' => $e['name']]);
    }

    private function serviceSet(array $a, bool $apply): array
    {
        $r = $this->pick($a);
        $s = $this->byName($r, '/ip/service', trim((string)$a['service']));
        $h = $this->hosts[$r];
        $mine = $h['transport'] === 'api' ? ($h['tls'] ? 'api-ssl' : 'api') : (str_starts_with($h['url'], 'https') ? 'www-ssl' : 'www');
        $set = [];
        if (isset($a['disabled'])) {
            if ($a['disabled'] && $s['name'] === $mine) throw new \InvalidArgumentException("MCP ใช้ $mine อยู่ — ปิดแล้วจะสั่งเครื่องนี้ไม่ได้อีก");
            $set['disabled'] = $a['disabled'] ? 'true' : 'false';
        }
        if (isset($a['address'])) {
            $list = array_filter(array_map('trim', explode(',', (string)$a['address'])));
            foreach ($list as $x) self::ipOrNet($x);
            $set['address'] = implode(',', $list);
        }
        if (!$set) throw new \InvalidArgumentException('ระบุ disabled หรือ address');
        $warn = isset($set['address']) && $set['address'] !== '' && in_array($s['name'], self::LOCKOUT_SERVICES, true)
            ? 'ตรวจว่า IP ของเครื่อง MCP และของผู้ดูแลอยู่ในรายการ ไม่อย่างนั้นจะเข้า ' . $s['name'] . ' ไม่ได้' : null;
        return $this->patchItem($r, '/ip/service', $s, $set, $apply, ['service' => $s['name'], 'mcp_uses' => $mine] + ($warn ? ['warning' => $warn] : []));
    }

    private function kick(array $a, string $path, string $userField): array
    {
        $r = $this->pick($a);
        $u = trim((string)($a['user'] ?? '')); $m = empty($a['mac']) ? '' : self::normMac((string)$a['mac']);
        if ($u === '' && $m === '') throw new \InvalidArgumentException('ระบุ user หรือ mac');
        $n = [];
        foreach ((array)$this->get($r, $path) as $x) {
            if (($u !== '' && ($x[$userField] ?? '') === $u) || ($m !== '' && strtoupper((string)($x['mac-address'] ?? $x['caller-id'] ?? '')) === $m)) {
                self::req($this->hosts[$r], 'DELETE', $path . '/' . rawurlencode((string)$x['.id']));
                $n[] = ($x[$userField] ?? '') . ' ' . ($x['address'] ?? '');
            }
        }
        if (!$n) throw new \InvalidArgumentException('ไม่พบ session ที่ตรง');
        return ['router' => $r, 'kicked' => $n];
    }
}
