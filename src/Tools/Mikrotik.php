<?php
namespace Mcp\Tools;

use Mcp\{Config, HttpClient};

/**
 * MikroTik RouterOS (router และสวิตช์ CRS ที่รัน RouterOS) — เลือกช่องทางจาก URL:
 *   https://host[:port]      REST API (RouterOS 7.1+, service www-ssl หรือ http:// = www)
 *   apis://host[:8729]       RouterOS API แบบ TLS (v6 และ v7, service api-ssl) — แนะนำสำหรับ v6
 *   api://host[:8728]        RouterOS API ไม่เข้ารหัส (ใช้เฉพาะในวงภายใน)
 * config: 'MIKROTIK_HOSTS' => ['core' => ['url' => 'apis://10.0.0.1', 'username' => 'mcp', 'password' => '…', 'verify_ssl' => false], ...]
 * user group: read,api(+rest-api สำหรับ v7) และ write,reboot ถ้าจะให้แก้ไข · ไม่รองรับสวิตช์ที่รัน SwOS (ไม่มี API)
 */
final class Mikrotik
{
    use MikrotikExtra;

    private array $hosts;

    public function __construct(private Config $c)
    {
        $this->hosts = self::hosts($c);
    }

    public static function hosts(Config $c): array
    {
        $out = [];
        foreach ((array)$c->get('MIKROTIK_HOSTS', []) as $name => $h) {
            if (!is_array($h) || empty($h['url'])) continue;
            $url = rtrim((string)$h['url'], '/');
            $u = parse_url($url) ?: [];
            $scheme = strtolower((string)($u['scheme'] ?? 'https'));
            $api = in_array($scheme, ['api', 'apis'], true);
            $out[(string)$name] = ['url' => $url, 'username' => (string)($h['username'] ?? ''), 'password' => (string)($h['password'] ?? ''),
                'verify_ssl' => (bool)($h['verify_ssl'] ?? false), 'transport' => $api ? 'api' : 'rest',
                'host' => (string)($u['host'] ?? ''), 'port' => (int)($u['port'] ?? ($scheme === 'apis' ? 8729 : 8728)), 'tls' => $scheme === 'apis'];
        }
        return $out;
    }

    // ---------------------------------------------------------------- client
    private static function http(array $h, int $timeout = 30): HttpClient
    {
        return new HttpClient($h['url'] . '/rest', ['Accept: application/json',
            'Authorization: Basic ' . base64_encode($h['username'] . ':' . $h['password'])], $h['verify_ssl'], $timeout);
    }

    /** คำสั่งที่ใช้เวลานาน (ดาวน์โหลด/ตรวจอัปเดต/ping) — ให้เวลารอมากขึ้น ไม่ตัดกลางคัน */
    public static function slow(string $path): bool
    {
        return (bool)preg_match('#/(download|check-for-updates|install|upgrade|ping|save)$#', $path);
    }

    /** เรียก REST — แปลง error ของ RouterOS ({"error":400,"message":"…","detail":"…"}) ให้อ่านง่าย */
    private static function req(array $h, string $method, string $path, ?array $body = null): mixed
    {
        if ($h['transport'] === 'api') return RouterOsApi::call($h, $method, $path, $body);
        try {
            return self::http($h, self::slow($path) ? 600 : 30)->request($method, $path, $body);
        } catch (\RuntimeException $e) {
            $m = $e->getMessage();
            if (preg_match('/^HTTP (\d+): (.*)$/s', $m, $x)) {
                $j = json_decode($x[2], true);
                $detail = is_array($j) ? trim(($j['message'] ?? '') . (isset($j['detail']) ? ' — ' . $j['detail'] : '')) : mb_substr($x[2], 0, 200);
                $hint = match ((int)$x[1]) {
                    401 => ' (username/password ไม่ถูกต้อง หรือ user ไม่มีสิทธิ์ rest-api)',
                    403 => ' (สิทธิ์ของ user ไม่พอ — ต้องมี write/reboot สำหรับคำสั่งแก้ไข)',
                    404 => ' (ไม่พบ path — RouterOS ต้องเป็น v7.1 ขึ้นไป หรือแพ็กเกจ/ฟีเจอร์นี้ไม่มีในเครื่อง)',
                    default => '',
                };
                throw new \RuntimeException("RouterOS HTTP {$x[1]}: $detail$hint");
            }
            throw $e;
        }
    }

    public static function test(array $h): string
    {
        $r = (array)self::req($h, 'GET', '/system/resource');
        $id = (array)self::req($h, 'GET', '/system/identity');
        $if = (array)self::req($h, 'GET', '/interface');
        $run = count(array_filter($if, fn($i) => ($i['running'] ?? '') === 'true'));
        return ($h['transport'] === 'api' ? 'RouterOS API' . ($h['tls'] ? ' (TLS)' : ' (ไม่เข้ารหัส)') : 'REST API') . ' · ' . ($id['name'] ?? '') . ' · ' . ($r['board-name'] ?? '') . ' · RouterOS ' . ($r['version'] ?? '?')
            . ' · uptime ' . ($r['uptime'] ?? '?') . ' · interface ' . count($if) . " (running $run)";
    }

    // ---------------------------------------------------------------- helpers
    private function pick(array $a): string { return NetHosts::pick($this->hosts, $a, 'router', 'MikroTik'); }
    private function get(string $r, string $p): mixed { return self::req($this->hosts[$r], 'GET', $p); }
    private function cmd(string $r, string $p, array $body = []): mixed { return self::req($this->hosts[$r], 'POST', $p, $body); }

    /** อ่าน list จากทุกเครื่องเป้าหมาย แล้วกรองด้วย search */
    private function each(array $a, string $path, ?callable $map = null, string $searchKey = 'search'): array
    {
        $r = NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', function ($h) use ($path, $map) {
            return array_map(fn($x) => $map ? $map((array)$x) : self::clean((array)$x), (array)$this->get($h, $path));
        });
        $q = (string)($a[$searchKey] ?? '');
        if ($q === '') return $r;
        if (isset($r['items'])) { $r['items'] = NetHosts::filter($r['items'], $q); return $r; }
        return NetHosts::filter($r, $q);
    }

    /** ตัด field ภายใน/ซ้ำ และค่าที่เป็นความลับ */
    private static function clean(array $r, array $keep = []): array
    {
        $o = [];
        foreach ($r as $k => $v) {
            if ($keep && !in_array($k, $keep, true) && $k !== '.id') continue;
            if (preg_match('/secret|password|private-key|preshared|psk|passphrase/i', (string)$k)) { $o[$k] = '******'; continue; }
            $o[$k] = $v;
        }
        return $o;
    }

    /** หา .id ของรายการด้วยชื่อ/ค่าใน field */
    private function findId(string $r, string $path, string $field, string $value): string
    {
        foreach ((array)$this->get($r, $path) as $x) if ((string)($x[$field] ?? '') === $value) return (string)$x['.id'];
        throw new \InvalidArgumentException("ไม่พบ $field=\"$value\" ใน $path");
    }

    private static function ipOrNet(string $s): string
    {
        $s = trim($s);
        [$ip, $len] = array_pad(explode('/', $s, 2), 2, null);
        if (!filter_var($ip, FILTER_VALIDATE_IP) || ($len !== null && (!ctype_digit($len) || (int)$len > 128))) throw new \InvalidArgumentException('ต้องเป็น IP หรือ subnet เช่น 10.0.0.5 หรือ 10.0.0.0/24');
        return $s;
    }

    private static function iface(string $s): string
    {
        $s = trim($s);
        if (!preg_match('/^[A-Za-z0-9_.:\/\- ]{1,64}$/u', $s)) throw new \InvalidArgumentException('ชื่อ interface ไม่ถูกต้อง');
        return $s;
    }

    private static function bytes(mixed $b): string
    {
        $b = (float)$b;
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) { if ($b < 1024) return round($b, 1) . " $u"; $b /= 1024; }
        return round($b, 1) . ' PB';
    }

    /** uptime ของ RouterOS เช่น "1w2d03:04:05" → วินาที */
    private static function uptimeSec(string $u): int
    {
        $s = 0;
        if (preg_match_all('/(\d+)([wdhms])/', $u, $m, PREG_SET_ORDER)) foreach ($m as [, $n, $k]) $s += (int)$n * ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1][$k];
        if (preg_match('/(\d+):(\d+):(\d+)$/', $u, $t)) $s += $t[1] * 3600 + $t[2] * 60 + $t[3];
        return $s;
    }

    private const CHANNELS = ['long-term', 'stable', 'testing', 'development', 'upgrade'];

    /** ข้อมูลการอัปเกรดของเครื่องหนึ่ง (+ คำแนะนำ) */
    private function updInfo(string $r, bool $check = true): array
    {
        if ($check) { try { $this->cmd($r, '/system/package/update/check-for-updates'); } catch (\Throwable) {} }
        $u = (array)$this->get($r, '/system/package/update');
        $res = (array)$this->get($r, '/system/resource');
        $inst = (string)($u['installed-version'] ?? $res['version'] ?? '');
        $inst = trim(preg_replace('/\s*\(.*\)$/', '', $inst));
        $latest = (string)($u['latest-version'] ?? '');
        $o = ['board' => $res['board-name'] ?? '', 'architecture' => $res['architecture-name'] ?? '', 'channel' => $u['channel'] ?? '',
            'installed_version' => $inst, 'latest_version' => $latest, 'update_available' => $latest !== '' && version_compare($latest, $inst, '>'),
            'status' => $u['status'] ?? '', 'free_space_mb' => round((float)($res['free-hdd-space'] ?? 0) / 1048576, 1), 'uptime' => $res['uptime'] ?? ''];
        try {
            $rb = (array)$this->get($r, '/system/routerboard');
            if (!empty($rb['current-firmware'])) $o += ['firmware' => $rb['current-firmware'], 'firmware_available' => $rb['upgrade-firmware'] ?? '',
                'firmware_upgrade_needed' => ($rb['upgrade-firmware'] ?? '') !== '' && $rb['upgrade-firmware'] !== $rb['current-firmware']];
        } catch (\Throwable) {}
        $adv = [];
        if (str_starts_with($inst, '6.')) {
            $adv[] = 'RouterOS v6 หมดการพัฒนาแล้ว (ได้แค่แก้ช่องโหว่ใน long-term) — ขั้นแรกให้ขึ้น v6 long-term ล่าสุด (channel long-term)';
            $adv[] = 'ขึ้น v7: หลังอยู่ v6 ล่าสุดแล้ว เปลี่ยน channel เป็น upgrade แล้วอัปเกรด — ตรวจก่อนว่ารุ่นนี้รองรับ v7, config routing (OSPF/BGP), wireless/CAPsMAN และ script จะถูกแปลงรูปแบบ ควรทดสอบ/มีแผนย้อนกลับ (downgrade ได้ด้วยไฟล์ .npk + /system package downgrade)';
            if ($o['channel'] === 'upgrade') $adv[] = 'ตอนนี้อยู่ channel upgrade — latest_version คือ v7';
        }
        if (!empty($o['firmware_upgrade_needed'])) $adv[] = 'firmware RouterBOARD เก่ากว่า RouterOS — ใช้ mt_firmware_upgrade';
        if ($o['free_space_mb'] < 12) $adv[] = 'พื้นที่ว่างน้อย อาจดาวน์โหลดไม่ได้';
        if (preg_match('/error|could not|failed/i', (string)$o['status'])) $adv[] = 'ตรวจอัปเดตไม่สำเร็จ — router ต้องออกอินเทอร์เน็ตและ resolve DNS ได้';
        return $o + ($adv ? ['advice' => $adv] : []);
    }

    /** สั่งรีบูต — การเชื่อมต่อขาดทันทีถือว่าปกติ */
    private function rebootNow(string $r): void
    {
        try { $this->cmd($r, '/system/reboot'); } catch (\RuntimeException $e) {
            if (!preg_match('/timed out|Empty reply|reset|Recv failure|connection/i', $e->getMessage())) throw $e;
        }
    }

    /** รอจนเครื่องกลับมาตอบ และ uptime เริ่มนับใหม่ (+ เวอร์ชันตรงที่คาดไว้ถ้าระบุ) */
    private function waitBack(string $r, int $timeout, int $minWait, string $expectVersion = ''): array
    {
        return Progress::poll($minWait, $timeout, 15, function ($elapsed) use ($r, $expectVersion) {
            $res = (array)$this->get($r, '/system/resource');
            $ver = trim(preg_replace('/\s*\(.*\)$/', '', (string)($res['version'] ?? '')));
            $fresh = self::uptimeSec((string)($res['uptime'] ?? '')) <= $elapsed + 120;
            $ok = $fresh && ($expectVersion === '' || $ver === $expectVersion);
            $msg = !$fresh ? 'ยังตอบด้วย uptime เดิม (ยังไม่รีบูต)' : ($ok ? 'กลับมาแล้ว' : "กลับมาแล้วแต่ยังเป็น $ver");
            return [$ok, "$msg · uptime " . ($res['uptime'] ?? '?') . " · RouterOS $ver", ['uptime' => $res['uptime'] ?? '', 'version' => $ver]];
        });
    }

    // ---------------------------------------------------------------- tools
    /** ข้อมูลผังเครือข่ายของ router หนึ่งตัว: interface + ความเร็วขณะนี้, MAC ที่เห็น (ARP/bridge), neighbor */
    public function topology(string $r): array
    {
        $h = $this->hosts[$r];
        $res = (array)self::req($h, 'GET', '/system/resource');
        $ident = (array)self::req($h, 'GET', '/system/identity');
        $ifs = (array)self::req($h, 'GET', '/interface');
        $run = array_values(array_filter($ifs, fn($i) => ($i['running'] ?? '') === 'true' && ($i['disabled'] ?? '') !== 'true'
            && in_array($i['type'] ?? '', ['ether', 'sfp', 'sfp-sfpplus', 'bridge', 'vlan', 'pppoe-out', 'wlan', 'wifi', 'l2tp-out', 'ovpn-out', 'wg', 'bond'], true)));
        $rate = [];
        if ($run) foreach ((array)self::req($h, 'POST', '/interface/monitor-traffic', ['interface' => implode(',', array_column($run, 'name')), 'once' => '']) as $m) {
            $rate[$m['name'] ?? ''] = [(int)($m['rx-bits-per-second'] ?? 0), (int)($m['tx-bits-per-second'] ?? 0)];
        }
        $seen = []; $hosts = [];
        foreach (['/ip/arp', '/interface/bridge/host'] as $p) {
            try {
                foreach ((array)self::req($h, 'GET', $p) as $x) {
                    if (empty($x['mac-address'])) continue;
                    $seen[] = strtolower((string)$x['mac-address']);
                    // นับเครื่องในเครือข่าย (สาย + ไร้สาย) จาก ARP ที่ยังใช้งาน — ไม่นับ bridge host ซ้ำ
                    if ($p === '/ip/arp' && ($x['invalid'] ?? 'false') !== 'true' && ($x['dynamic'] ?? 'true') === 'true') $hosts[strtolower((string)$x['mac-address'])] = 1;
                }
            } catch (\Throwable) {}
        }
        $nb = [];
        try { foreach ((array)self::req($h, 'GET', '/ip/neighbor') as $x) $nb[] = ['interface' => (string)($x['interface'] ?? ''), 'identity' => (string)($x['identity'] ?? ''), 'mac' => strtolower((string)($x['mac-address'] ?? '')), 'platform' => (string)($x['platform'] ?? ''), 'board' => (string)($x['board'] ?? '')]; } catch (\Throwable) {}
        return [
            'identity' => (string)($ident['name'] ?? $r), 'model' => (string)($res['board-name'] ?? ''), 'version' => (string)($res['version'] ?? ''),
            'uptime' => (string)($res['uptime'] ?? ''), 'cpu' => (int)($res['cpu-load'] ?? 0),
            'macs' => array_values(array_unique(array_filter(array_map(fn($i) => strtolower((string)($i['mac-address'] ?? '')), $ifs)))),
            'seen' => array_values(array_unique($seen)), 'hosts' => count($hosts), 'neighbors' => $nb,
            'ifaces' => array_map(fn($i) => ['name' => (string)$i['name'], 'type' => (string)($i['type'] ?? ''), 'comment' => (string)($i['comment'] ?? ''),
                'rx_bps' => $rate[$i['name']][0] ?? 0, 'tx_bps' => $rate[$i['name']][1] ?? 0], $run),
        ];
    }

    public function tools(): array
    {
        $names = NetHosts::names($this->hosts);
        $one = ['router' => ['string', "ชื่อเครื่อง MikroTik: $names (มีเครื่องเดียวไม่ต้องระบุ)", false]];
        $all = ['router' => ['string', "ชื่อเครื่อง MikroTik: $names (ไม่ระบุ = ทุกเครื่อง)", false]];
        $search = ['search' => ['string', 'คำค้น (ไม่ใส่ = ทั้งหมด)', false]];

        return array_merge([
            // ======================================================== อ่าน
            ['name' => 'mt_hosts', 'write' => false, 'description' => 'รายชื่อเครื่อง MikroTik (router/สวิตช์) ที่ตั้งค่าไว้ — ใช้เป็นค่า router ของ tool mt_* อื่น',
             'fn' => fn() => array_map(fn($n, $h) => ['router' => $n, 'url' => $h['url']], array_keys($this->hosts), $this->hosts)],

            ['name' => 'mt_system', 'write' => false,
             'description' => 'สถานะเครื่อง MikroTik: ชื่อ, รุ่น, RouterOS/firmware, uptime, CPU, RAM, พื้นที่, อุณหภูมิ/แรงดันไฟ (router และสวิตช์ CRS)',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', function ($h) {
                 $r = (array)$this->get($h, '/system/resource');
                 $out = ['identity' => ((array)$this->get($h, '/system/identity'))['name'] ?? '', 'board' => $r['board-name'] ?? '', 'version' => $r['version'] ?? '',
                     'uptime' => $r['uptime'] ?? '', 'cpu' => ($r['cpu'] ?? '') . ' ×' . ($r['cpu-count'] ?? '?'), 'cpu_load_pct' => (int)($r['cpu-load'] ?? 0),
                     'memory' => self::bytes($r['total-memory'] - $r['free-memory']) . ' / ' . self::bytes($r['total-memory']),
                     'storage_free' => self::bytes($r['free-hdd-space'] ?? 0) . ' / ' . self::bytes($r['total-hdd-space'] ?? 0)];
                 try { $rb = (array)$this->get($h, '/system/routerboard'); $out += ['firmware' => $rb['current-firmware'] ?? '', 'firmware_upgrade' => $rb['upgrade-firmware'] ?? '', 'serial' => $rb['serial-number'] ?? '']; } catch (\Throwable) {}
                 try { foreach ((array)$this->get($h, '/system/health') as $x) if (isset($x['name'])) $out['health'][$x['name']] = ($x['value'] ?? '') . ($x['type'] ?? ''); } catch (\Throwable) {}
                 return [$out];
             })],

            ['name' => 'mt_interfaces', 'write' => false,
             'description' => 'interface ทั้งหมดของ MikroTik: ชื่อ, ชนิด, running/disabled, MAC, comment, traffic สะสม, จำนวนครั้งที่ลิงก์หลุด (link-downs)',
             'params' => $all + $search + ['running_only' => ['boolean', 'เฉพาะที่ลิงก์ขึ้น', false]],
             'fn' => function ($a) {
                 $r = $this->each($a, '/interface', fn($i) => ['name' => $i['name'] ?? '', 'type' => $i['type'] ?? '', 'running' => ($i['running'] ?? '') === 'true',
                     'disabled' => ($i['disabled'] ?? '') === 'true', 'mac' => $i['mac-address'] ?? '', 'comment' => $i['comment'] ?? '',
                     'rx' => self::bytes($i['rx-byte'] ?? 0), 'tx' => self::bytes($i['tx-byte'] ?? 0), 'link_downs' => (int)($i['link-downs'] ?? 0),
                     'last_link_down' => $i['last-link-down-time'] ?? null, 'rx_error' => (int)($i['rx-error'] ?? 0), 'tx_error' => (int)($i['tx-error'] ?? 0)]);
                 if (!empty($a['running_only'])) { $f = fn($x) => !empty($x['running']); isset($r['items']) ? $r['items'] = array_values(array_filter($r['items'], $f)) : $r = array_values(array_filter($r, $f)); }
                 return $r;
             }],

            ['name' => 'mt_port_status', 'write' => false,
             'description' => 'สถานะพอร์ต ethernet/SFP: ความเร็วลิงก์ (เช่น 100M/1G/10G), full/half duplex, auto-negotiation, ข้อมูล SFP (แสง Rx/Tx, อุณหภูมิ) — ใช้หาพอร์ตที่ต่อได้ช้ากว่าที่ควร',
             'params' => $one + ['interfaces' => ['string', 'ชื่อพอร์ตคั่นด้วย comma (ไม่ระบุ = ทุกพอร์ตที่ลิงก์ขึ้น)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $eth = array_filter((array)$this->get($r, '/interface/ethernet'), fn($e) => ($e['running'] ?? '') === 'true' || !empty($a['interfaces']));
                 $want = trim((string)($a['interfaces'] ?? '')) !== '' ? array_map(fn($x) => self::iface($x), explode(',', (string)$a['interfaces'])) : array_column($eth, 'name');
                 if (!$want) return ['router' => $r, 'ports' => [], 'note' => 'ไม่มีพอร์ต ethernet ที่ลิงก์ขึ้น'];
                 $mon = (array)$this->cmd($r, '/interface/ethernet/monitor', ['numbers' => implode(',', $want), 'once' => '']);
                 $out = [];
                 foreach ($mon as $m) {
                     $row = ['port' => $m['name'] ?? '', 'status' => $m['status'] ?? '', 'rate' => $m['rate'] ?? null, 'full_duplex' => isset($m['full-duplex']) ? $m['full-duplex'] === 'true' : null,
                         'auto_negotiation' => $m['auto-negotiation'] ?? null, 'advertising' => $m['advertising'] ?? null, 'partner' => $m['link-partner-advertising'] ?? null];
                     foreach (['sfp-module-present', 'sfp-vendor-name', 'sfp-vendor-part-number', 'sfp-type', 'sfp-wavelength', 'sfp-temperature', 'sfp-rx-power', 'sfp-tx-power', 'sfp-link-length-sm'] as $k)
                         if (isset($m[$k])) $row[str_replace('-', '_', $k)] = $m[$k];
                     $out[] = array_filter($row, fn($v) => $v !== null);
                 }
                 return ['router' => $r, 'ports' => $out];
             }],

            ['name' => 'mt_traffic', 'write' => false,
             'description' => 'ความเร็ว traffic ขณะนี้ (bps) ของ interface — ดูว่าลิงก์ WAN/uplink เต็มหรือไม่',
             'params' => $one + ['interfaces' => ['string', 'ชื่อ interface คั่นด้วย comma เช่น ether1,sfp-sfpplus1', true]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $names = array_map(fn($x) => self::iface($x), explode(',', (string)$a['interfaces']));
                 $mon = (array)$this->cmd($r, '/interface/monitor-traffic', ['interface' => implode(',', $names), 'once' => '']);
                 $mb = fn($v) => round((float)$v / 1e6, 2) . ' Mbps';
                 return ['router' => $r, 'traffic' => array_map(fn($m) => ['interface' => $m['name'] ?? '', 'rx' => $mb($m['rx-bits-per-second'] ?? 0), 'tx' => $mb($m['tx-bits-per-second'] ?? 0),
                     'rx_pps' => (int)($m['rx-packets-per-second'] ?? 0), 'tx_pps' => (int)($m['tx-packets-per-second'] ?? 0)], $mon)];
             }],

            ['name' => 'mt_ip_addresses', 'write' => false, 'description' => 'IP address ที่ตั้งบนแต่ละ interface ของ MikroTik',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/ip/address', fn($x) => self::clean($x, ['address', 'network', 'interface', 'disabled', 'dynamic', 'invalid', 'comment']))],

            ['name' => 'mt_routes', 'write' => false, 'description' => 'ตาราง routing ของ MikroTik: ปลายทาง, gateway, distance, active (ดู default route / เส้นทางสำรอง)',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/ip/route', fn($x) => self::clean($x, ['dst-address', 'gateway', 'immediate-gw', 'distance', 'active', 'disabled', 'dynamic', 'static', 'routing-table', 'comment']))],

            ['name' => 'mt_arp', 'write' => false, 'description' => 'ตาราง ARP ของ MikroTik (IP ↔ MAC ↔ interface) — ค้นด้วย IP/MAC ได้',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/ip/arp', fn($x) => self::clean($x, ['address', 'mac-address', 'interface', 'status', 'dynamic', 'complete', 'comment']))],

            ['name' => 'mt_dhcp_leases', 'write' => false, 'description' => 'DHCP lease ของ MikroTik: IP, MAC, ชื่อเครื่อง, สถานะ, server, หมดอายุเมื่อไร — ค้นด้วย IP/MAC/ชื่อได้',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/ip/dhcp-server/lease', fn($x) => self::clean($x, ['address', 'mac-address', 'host-name', 'status', 'server', 'expires-after', 'last-seen', 'dynamic', 'disabled', 'comment']))],

            ['name' => 'mt_dhcp_servers', 'write' => false, 'description' => 'DHCP server และ pool ของ MikroTik (interface, ช่วง IP, lease time)',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', fn($h) => [[
                 'servers' => array_map(fn($x) => self::clean((array)$x, ['name', 'interface', 'address-pool', 'lease-time', 'disabled', 'invalid']), (array)$this->get($h, '/ip/dhcp-server')),
                 'pools' => array_map(fn($x) => self::clean((array)$x, ['name', 'ranges', 'next-pool']), (array)$this->get($h, '/ip/pool')),
                 'networks' => array_map(fn($x) => self::clean((array)$x, ['address', 'gateway', 'dns-server', 'domain']), (array)$this->get($h, '/ip/dhcp-server/network'))]])],

            ['name' => 'mt_dns', 'write' => false, 'description' => 'ค่า DNS ของ MikroTik (server ต้นทาง, cache, allow-remote-requests) และ static DNS',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', fn($h) => [[
                 'settings' => self::clean((array)$this->get($h, '/ip/dns'), ['servers', 'dynamic-servers', 'allow-remote-requests', 'cache-size', 'cache-used']),
                 'static' => array_map(fn($x) => self::clean((array)$x, ['name', 'address', 'type', 'disabled', 'comment']), (array)$this->get($h, '/ip/dns/static'))]])],

            ['name' => 'mt_firewall_filter', 'write' => false,
             'description' => 'firewall filter rules ของ MikroTik ตามลำดับ (chain, action, เงื่อนไข, จำนวน packet/byte ที่ตรง) — ตรวจความเหมาะสมของ firewall',
             'params' => $all + $search,
             'fn' => fn($a) => $this->each($a, '/ip/firewall/filter', function ($x) {
                 $o = ['.id' => $x['.id'] ?? ''];
                 foreach ($x as $k => $v) if (!in_array($k, ['.id', '.nextid', 'invalid'], true) && $v !== '' && $v !== 'false') $o[$k] = $v;
                 if (isset($o['bytes'])) $o['bytes'] = self::bytes($o['bytes']);
                 return $o;
             })],

            ['name' => 'mt_firewall_nat', 'write' => false, 'description' => 'NAT rules ของ MikroTik (masquerade, dst-nat/port forward ที่เปิดสู่อินเทอร์เน็ต)',
             'params' => $all + $search,
             'fn' => fn($a) => $this->each($a, '/ip/firewall/nat', function ($x) {
                 $o = ['.id' => $x['.id'] ?? ''];
                 foreach ($x as $k => $v) if (!in_array($k, ['.id', '.nextid', 'invalid'], true) && $v !== '' && $v !== 'false') $o[$k] = $v;
                 return $o;
             })],

            ['name' => 'mt_address_lists', 'write' => false, 'description' => 'firewall address-list ของ MikroTik (กลุ่ม IP ที่ใช้ block/allow) — ค้นด้วยชื่อ list หรือ IP',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/ip/firewall/address-list', fn($x) => self::clean($x, ['list', 'address', 'timeout', 'dynamic', 'disabled', 'comment', 'creation-time']))],

            ['name' => 'mt_neighbors', 'write' => false, 'description' => 'อุปกรณ์ข้างเคียงที่เห็นผ่าน MNDP/LLDP/CDP (ชื่อ, รุ่น, IP, พอร์ตที่ต่อ) — ใช้ไล่ topology ว่าสวิตช์ตัวไหนต่อพอร์ตไหน',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/ip/neighbor', fn($x) => self::clean($x, ['interface', 'identity', 'platform', 'board', 'version', 'address', 'mac-address', 'interface-name', 'discovered-by', 'age']))],

            ['name' => 'mt_bridge_hosts', 'write' => false,
             'description' => 'ตาราง MAC ของ bridge/สวิตช์ MikroTik: MAC ไหนอยู่พอร์ตไหน VLAN อะไร — ใช้หาว่าเครื่องหนึ่งเสียบอยู่พอร์ตไหน',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/interface/bridge/host', fn($x) => self::clean($x, ['mac-address', 'on-interface', 'interface', 'bridge', 'vid', 'local', 'dynamic', 'external', 'age']))],

            ['name' => 'mt_bridge_ports', 'write' => false, 'description' => 'พอร์ตใน bridge ของ MikroTik: PVID, frame-types, hardware offload (hw), สถานะ STP',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/interface/bridge/port', fn($x) => self::clean($x, ['interface', 'bridge', 'pvid', 'frame-types', 'ingress-filtering', 'hw', 'hw-offload', 'role', 'status', 'edge', 'disabled', 'inactive', 'comment']))],

            ['name' => 'mt_vlans', 'write' => false, 'description' => 'VLAN ของ MikroTik: VLAN interface (router) และตาราง bridge VLAN (สวิตช์ — tagged/untagged ต่อพอร์ต)',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', fn($h) => [[
                 'vlan_interfaces' => array_map(fn($x) => self::clean((array)$x, ['name', 'vlan-id', 'interface', 'running', 'disabled', 'comment']), (array)$this->get($h, '/interface/vlan')),
                 'bridge_vlans' => array_map(fn($x) => self::clean((array)$x, ['bridge', 'vlan-ids', 'tagged', 'untagged', 'current-tagged', 'current-untagged', 'disabled', 'comment']), (array)$this->get($h, '/interface/bridge/vlan'))]])],

            ['name' => 'mt_poe', 'write' => false, 'description' => 'สถานะ PoE ต่อพอร์ต (เปิด/ปิด, กำลังไฟที่จ่าย W, กระแส, แรงดัน) ของ router/สวิตช์ MikroTik ที่รองรับ PoE',
             'params' => $one,
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $ports = array_column(array_filter((array)$this->get($r, '/interface/ethernet'), fn($e) => isset($e['poe-out'])), 'name');
                 if (!$ports) return ['router' => $r, 'ports' => [], 'note' => 'เครื่องนี้ไม่มีพอร์ต PoE-out'];
                 $mon = (array)$this->cmd($r, '/interface/ethernet/poe/monitor', ['numbers' => implode(',', $ports), 'once' => '']);
                 return ['router' => $r, 'ports' => array_map(fn($m) => self::clean((array)$m, ['name', 'poe-out', 'poe-out-status', 'poe-out-voltage', 'poe-out-current', 'poe-out-power']), $mon)];
             }],

            ['name' => 'mt_vpn_status', 'write' => false, 'description' => 'สถานะ VPN ของ MikroTik: WireGuard peer (handshake ล่าสุด, traffic), PPP/L2TP/SSTP/OVPN ที่ต่ออยู่, IPsec peer',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', function ($h) {
                 $o = [];
                 foreach (['wireguard_peers' => ['/interface/wireguard/peers', ['interface', 'name', 'comment', 'endpoint-address', 'current-endpoint-address', 'allowed-address', 'last-handshake', 'rx', 'tx', 'disabled']],
                           'ppp_active' => ['/ppp/active', ['name', 'service', 'caller-id', 'address', 'uptime', 'encoding']],
                           'ipsec_peers' => ['/ip/ipsec/active-peers', ['remote-address', 'local-address', 'state', 'uptime', 'rx-bytes', 'tx-bytes', 'responder']]] as $k => [$p, $keep]) {
                     try { $o[$k] = array_map(fn($x) => self::clean((array)$x, $keep), (array)$this->get($h, $p)); } catch (\Throwable $e) { $o[$k] = 'อ่านไม่ได้: ' . mb_substr($e->getMessage(), 0, 80); }
                 }
                 return [$o];
             })],

            ['name' => 'mt_queues', 'write' => false, 'description' => 'simple queue (จำกัดแบนด์วิดท์) ของ MikroTik: target, max-limit, อัตราปัจจุบัน',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/queue/simple', fn($x) => self::clean($x, ['name', 'target', 'max-limit', 'limit-at', 'rate', 'bytes', 'disabled', 'comment']))],

            ['name' => 'mt_hotspot_active', 'write' => false, 'description' => 'ผู้ใช้ Hotspot ที่ล็อกอินอยู่บน MikroTik (user, IP, MAC, uptime, traffic)',
             'params' => $all + $search, 'fn' => fn($a) => $this->each($a, '/ip/hotspot/active', fn($x) => self::clean($x, ['user', 'address', 'mac-address', 'server', 'uptime', 'idle-time', 'bytes-in', 'bytes-out', 'login-by']))],

            ['name' => 'mt_log', 'write' => false, 'description' => 'log ของ MikroTik (ล่าสุดก่อน) — ค้นคำได้ เช่น "link down", "login failure", ชื่อ interface',
             'params' => $one + $search + ['limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 50, สูงสุด 500)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $rows = array_map(fn($x) => self::clean((array)$x, ['time', 'topics', 'message']), (array)$this->get($r, '/log'));
                 $rows = NetHosts::filter(array_reverse($rows), (string)($a['search'] ?? ''));
                 return ['router' => $r, 'total' => count($rows), 'entries' => array_slice($rows, 0, max(1, min(500, (int)($a['limit'] ?? 50))))];
             }],

            ['name' => 'mt_users_active', 'write' => false, 'description' => 'ผู้ดูแลที่ล็อกอิน MikroTik อยู่ตอนนี้ (user, ช่องทาง winbox/ssh/web/api, IP ต้นทาง) และรายชื่อ user',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', fn($h) => [[
                 'active' => array_map(fn($x) => self::clean((array)$x, ['name', 'via', 'address', 'when', 'group']), (array)$this->get($h, '/user/active')),
                 'users' => array_map(fn($x) => self::clean((array)$x, ['name', 'group', 'address', 'disabled', 'last-logged-in', 'comment']), (array)$this->get($h, '/user'))]])],

            ['name' => 'mt_services', 'write' => false, 'description' => 'บริการจัดการของ MikroTik (winbox, ssh, www, www-ssl, api, telnet, ftp): เปิดอยู่ไหม พอร์ต และจำกัด IP ที่เข้าได้หรือไม่ — ตรวจความปลอดภัย',
             'params' => $all, 'fn' => fn($a) => $this->each($a, '/ip/service', fn($x) => self::clean($x, ['name', 'port', 'address', 'disabled', 'certificate', 'vrf']))],

            ['name' => 'mt_update_check', 'write' => false,
             'description' => 'ตรวจการอัปเกรด RouterOS ของทุกเครื่อง: เวอร์ชันปัจจุบัน/ล่าสุดใน channel, channel ที่เลือกได้, firmware RouterBOARD, พื้นที่ว่าง และคำแนะนำ (เช่น v6 → long-term ก่อนขึ้น v7) — ใช้ก่อน mt_update_install ทุกครั้ง',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'router', 'MikroTik'), 'router', fn($h) => [$this->updInfo($h)])],

            ['name' => 'mt_ping', 'write' => false, 'description' => 'สั่ง MikroTik ping ไปยังปลายทาง (ทดสอบจากตัว router เช่น ping gateway ISP หรือ 1.1.1.1)',
             'params' => $one + ['address' => ['string', 'IP หรือชื่อโดเมน', true], 'count' => ['integer', 'จำนวนครั้ง (ค่าเริ่มต้น 4, สูงสุด 20)', false],
                          'src_address' => ['string', 'IP ต้นทาง (ถ้ามีหลาย WAN)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $addr = trim((string)$a['address']);
                 if (!filter_var($addr, FILTER_VALIDATE_IP) && !preg_match('/^[A-Za-z0-9.-]{1,253}$/', $addr)) throw new \InvalidArgumentException('address ไม่ถูกต้อง');
                 $body = ['address' => $addr, 'count' => (string)max(1, min(20, (int)($a['count'] ?? 4)))];
                 if (!empty($a['src_address'])) $body['src-address'] = self::ipOrNet((string)$a['src_address']);
                 $res = (array)$this->cmd($r, '/ping', $body);
                 $last = end($res) ?: [];
                 return ['router' => $r, 'address' => $addr, 'sent' => $last['sent'] ?? null, 'received' => $last['received'] ?? null, 'packet_loss' => ($last['packet-loss'] ?? '?') . '%',
                     'avg_rtt' => $last['avg-rtt'] ?? null, 'min_rtt' => $last['min-rtt'] ?? null, 'max_rtt' => $last['max-rtt'] ?? null];
             }],

            ['name' => 'mt_find', 'write' => false,
             'description' => 'หาเครื่องด้วย MAC/IP/ชื่อ ในทุก MikroTik: DHCP lease, ARP และตาราง MAC ของ bridge (บอกว่าเสียบอยู่พอร์ตไหนของสวิตช์ตัวไหน)',
             'params' => ['query' => ['string', 'MAC / IP / ชื่อเครื่อง', true]],
             'fn' => function ($a) {
                 $q = (string)$a['query']; $out = []; $err = [];
                 foreach (array_keys($this->hosts) as $h) {
                     foreach (['dhcp' => ['/ip/dhcp-server/lease', ['address', 'mac-address', 'host-name', 'status', 'server', 'last-seen']],
                               'arp' => ['/ip/arp', ['address', 'mac-address', 'interface', 'status']],
                               'bridge_port' => ['/interface/bridge/host', ['mac-address', 'on-interface', 'interface', 'vid', 'local']]] as $src => [$p, $keep]) {
                         try { foreach (NetHosts::filter(array_map(fn($x) => self::clean((array)$x, $keep), (array)$this->get($h, $p)), $q) as $row) if (empty($row['local']) || $row['local'] !== 'true') $out[] = ['router' => $h, 'source' => $src] + $row; }
                         catch (\Throwable $e) { if ($src !== 'bridge_port') $err["$h/$src"] = mb_substr($e->getMessage(), 0, 100); }
                     }
                 }
                 return ['found' => count($out), 'results' => $out] + ($err ? ['errors' => $err] : []);
             }],

            ['name' => 'mt_wait_device', 'write' => false,
             'description' => 'รอจน MikroTik กลับมาตอบ API หลังรีบูต/อัปเดต (เช็กทุก 15 วินาที, ยืนยันด้วย uptime ที่เริ่มนับใหม่) — ใช้ทุกครั้งหลัง mt_reboot (mt_update_install/mt_firmware_upgrade รอให้เองแล้ว)',
             'params' => $one + ['timeout_seconds' => ['integer', 'รอนานสุดกี่วินาที (ค่าเริ่มต้น 300, สูงสุด 900)', false],
                          'min_wait_seconds' => ['integer', 'รออย่างน้อยกี่วินาที (ค่าเริ่มต้น 30)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 return ['router' => $r] + $this->waitBack($r, max(60, min(900, (int)($a['timeout_seconds'] ?? 300))), max(0, (int)($a['min_wait_seconds'] ?? 30)));
             }],

            // ======================================================== แก้ไข
            ['name' => 'mt_interface_set', 'write' => true,
             'description' => 'เปิด/ปิด interface หรือแก้ comment ของ MikroTik — ปิดพอร์ต uplink/WAN อาจตัดการเชื่อมต่อทั้งเครือข่าย (รวมถึงตัว MCP) ให้ตรวจกับผู้ใช้ก่อน',
             'params' => $one + ['interface' => ['string', 'ชื่อ interface', true], 'disabled' => ['boolean', 'true = ปิด, false = เปิด', false], 'comment' => ['string', 'comment ใหม่', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a); $name = self::iface((string)$a['interface']);
                 $id = $this->findId($r, '/interface', 'name', $name);
                 $body = [];
                 if (isset($a['disabled'])) $body['disabled'] = $a['disabled'] ? 'true' : 'false';
                 if (isset($a['comment'])) $body['comment'] = mb_substr((string)$a['comment'], 0, 200);
                 if (!$body) throw new \InvalidArgumentException('ต้องระบุ disabled หรือ comment');
                 self::req($this->hosts[$r], 'PATCH', '/interface/' . rawurlencode($id), $body);
                 return ['router' => $r, 'interface' => $name, 'set' => $body];
             }],

            ['name' => 'mt_port_power_cycle', 'write' => true,
             'description' => 'ตัดไฟ PoE ของพอร์ตชั่วคราวแล้วจ่ายใหม่ (แก้ AP/กล้อง/โทรศัพท์ที่ค้าง) — อุปกรณ์ที่พอร์ตนั้นจะดับแล้วบูตใหม่',
             'params' => $one + ['interface' => ['string', 'ชื่อพอร์ต เช่น ether5', true], 'seconds' => ['integer', 'ตัดไฟกี่วินาที (ค่าเริ่มต้น 5, สูงสุด 60)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a); $name = self::iface((string)$a['interface']);
                 $sec = max(1, min(60, (int)($a['seconds'] ?? 5)));
                 $this->cmd($r, '/interface/ethernet/poe/power-cycle', ['numbers' => $name, 'duration' => $sec . 's']);
                 return ['router' => $r, 'interface' => $name, 'power_cycled_seconds' => $sec, 'note' => 'อุปกรณ์ที่พอร์ตนี้จะบูตใหม่ (AP ใช้ 2–5 นาที)'];
             }],

            ['name' => 'mt_address_list_add', 'write' => true,
             'description' => 'เพิ่ม IP/subnet เข้า firewall address-list ของ MikroTik (เช่น list ที่ใช้ block) — มีผลทันทีกับ rule ที่อ้าง list นั้น',
             'params' => $one + ['list' => ['string', 'ชื่อ address-list', true], 'address' => ['string', 'IP หรือ subnet', true],
                          'timeout' => ['string', 'หมดอายุอัตโนมัติ เช่น 1h, 1d (ไม่ใส่ = ถาวร)', false], 'comment' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a); $ip = self::ipOrNet((string)$a['address']);
                 $list = trim((string)$a['list']);
                 if (!preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $list)) throw new \InvalidArgumentException('ชื่อ list ใช้ได้เฉพาะ A-Z 0-9 _ . -');
                 foreach ((array)$this->get($r, '/ip/firewall/address-list') as $x) if (($x['list'] ?? '') === $list && ($x['address'] ?? '') === $ip) return ['router' => $r, 'list' => $list, 'address' => $ip, 'result' => 'มีอยู่แล้ว'];
                 $body = ['list' => $list, 'address' => $ip, 'comment' => mb_substr((string)($a['comment'] ?? 'Added by MCP'), 0, 200)];
                 if (!empty($a['timeout'])) { if (!preg_match('/^\d+[smhdw]$|^\d+:\d\d:\d\d$/', (string)$a['timeout'])) throw new \InvalidArgumentException('timeout เช่น 30m, 1h, 1d'); $body['timeout'] = (string)$a['timeout']; }
                 $res = (array)self::req($this->hosts[$r], 'PUT', '/ip/firewall/address-list', $body);
                 return ['router' => $r, 'added' => self::clean($res, ['list', 'address', 'timeout', 'comment'])];
             }],

            ['name' => 'mt_address_list_remove', 'write' => true, 'description' => 'ลบ IP/subnet ออกจาก firewall address-list ของ MikroTik',
             'params' => $one + ['list' => ['string', 'ชื่อ address-list', true], 'address' => ['string', 'IP หรือ subnet', true]],
             'fn' => function ($a) {
                 $r = $this->pick($a); $ip = self::ipOrNet((string)$a['address']); $list = (string)$a['list'];
                 foreach ((array)$this->get($r, '/ip/firewall/address-list') as $x) if (($x['list'] ?? '') === $list && ($x['address'] ?? '') === $ip) {
                     if (($x['dynamic'] ?? '') === 'true') throw new \RuntimeException('รายการนี้เป็น dynamic (สร้างโดย rule/script) ลบผ่าน REST ไม่ได้');
                     self::req($this->hosts[$r], 'DELETE', '/ip/firewall/address-list/' . rawurlencode((string)$x['.id']));
                     return ['router' => $r, 'list' => $list, 'removed' => $ip];
                 }
                 return ['router' => $r, 'list' => $list, 'address' => $ip, 'result' => 'ไม่มีรายการนี้'];
             }],

            ['name' => 'mt_firewall_rule_toggle', 'write' => true,
             'description' => 'เปิด/ปิด firewall filter หรือ NAT rule ของ MikroTik ตาม .id (จาก mt_firewall_filter / mt_firewall_nat) — ไม่ลบ rule ย้อนกลับได้',
             'params' => $one + ['table' => ['string', 'filter หรือ nat', true], 'id' => ['string', '.id ของ rule เช่น *1A', true], 'disabled' => ['boolean', 'true = ปิด rule, false = เปิด', true]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $table = in_array($a['table'] ?? '', ['filter', 'nat'], true) ? $a['table'] : throw new \InvalidArgumentException('table ต้องเป็น filter หรือ nat');
                 $id = (string)$a['id'];
                 if (!preg_match('/^\*[0-9A-Fa-f]{1,8}$/', $id)) throw new \InvalidArgumentException('id ต้องอยู่ในรูป *1A');
                 $rule = (array)$this->get($r, "/ip/firewall/$table/" . rawurlencode($id));
                 self::req($this->hosts[$r], 'PATCH', "/ip/firewall/$table/" . rawurlencode($id), ['disabled' => $a['disabled'] ? 'true' : 'false']);
                 return ['router' => $r, 'table' => $table, 'id' => $id, 'disabled' => (bool)$a['disabled'],
                     'rule' => array_filter(self::clean($rule, ['chain', 'action', 'src-address', 'dst-address', 'protocol', 'dst-port', 'in-interface', 'comment']))];
             }],

            ['name' => 'mt_dhcp_make_static', 'write' => true, 'description' => 'แปลง DHCP lease แบบ dynamic ให้เป็น static (เครื่องนั้นได้ IP เดิมเสมอ)',
             'params' => $one + ['mac' => ['string', 'MAC ของเครื่อง', true], 'comment' => ['string', 'คำอธิบาย เช่น ชื่อเครื่อง/ห้อง', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $mac = strtoupper(implode(':', str_split(preg_replace('/[^0-9A-Fa-f]/', '', (string)$a['mac']) ?? '', 2)));
                 if (strlen($mac) !== 17) throw new \InvalidArgumentException('MAC ไม่ถูกต้อง');
                 foreach ((array)$this->get($r, '/ip/dhcp-server/lease') as $x) if (strtoupper((string)($x['mac-address'] ?? '')) === $mac) {
                     if (($x['dynamic'] ?? '') === 'true') $this->cmd($r, '/ip/dhcp-server/lease/make-static', ['numbers' => (string)$x['.id']]);
                     if (!empty($a['comment'])) self::req($this->hosts[$r], 'PATCH', '/ip/dhcp-server/lease/' . rawurlencode((string)$x['.id']), ['comment' => mb_substr((string)$a['comment'], 0, 200)]);
                     return ['router' => $r, 'mac' => $mac, 'address' => $x['address'] ?? '', 'result' => ($x['dynamic'] ?? '') === 'true' ? 'เป็น static แล้ว' : 'เป็น static อยู่แล้ว'];
                 }
                 throw new \InvalidArgumentException("ไม่พบ lease ของ $mac");
             }],

            ['name' => 'mt_backup', 'write' => true,
             'description' => 'สร้างไฟล์ backup (.backup) บนตัว MikroTik ก่อนแก้ค่าสำคัญ — ไฟล์อยู่ใน Files ของเครื่อง (ไม่ใส่รหัสผ่านจะเข้ารหัสด้วย user ปัจจุบันไม่ได้ ให้ดาวน์โหลดเก็บเอง)',
             'params' => $one + ['name' => ['string', 'ชื่อไฟล์ (ไม่ต้องใส่นามสกุล, ค่าเริ่มต้น mcp-YYYYMMDD-HHMM)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $name = trim((string)($a['name'] ?? '')) ?: 'mcp-' . date('Ymd-Hi');
                 if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) throw new \InvalidArgumentException('ชื่อไฟล์ใช้ได้เฉพาะ A-Z 0-9 _ -');
                 $this->cmd($r, '/system/backup/save', ['name' => $name, 'dont-encrypt' => 'yes']);
                 return ['router' => $r, 'file' => "$name.backup", 'note' => 'ไฟล์ไม่เข้ารหัส — มีรหัสผ่านและ key ของเครื่อง ดาวน์โหลดเก็บในที่ปลอดภัยแล้วลบออกจากเครื่อง'];
             }],

            ['name' => 'mt_reboot', 'write' => true,
             'description' => 'รีบูต MikroTik (router: อินเทอร์เน็ต/เครือข่ายที่ผ่านเครื่องนี้หลุด 1–3 นาที, สวิตช์: ทุกพอร์ตหลุด) — แจ้งผลกระทบให้ผู้ใช้ก่อน · หลังสั่งให้เรียก mt_wait_device',
             'params' => $one,
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $this->rebootNow($r);
                 return ['router' => $r, 'rebooting' => true, 'next' => 'เรียก mt_wait_device เพื่อรอจนกลับมา'];
             }],

            ['name' => 'mt_update_channel', 'write' => true,
             'description' => 'เปลี่ยน channel อัปเดตของ RouterOS (long-term / stable / testing / development · v6 มี upgrade = ช่องทางขึ้น v7) — ไม่ติดตั้งอะไร แค่เปลี่ยนเวอร์ชันที่จะเห็นใน mt_update_check',
             'params' => $one + ['channel' => ['string', 'long-term, stable, testing, development หรือ upgrade (v6 → v7)', true]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $ch = strtolower(trim((string)$a['channel']));
                 if (!in_array($ch, self::CHANNELS, true)) throw new \InvalidArgumentException('channel ต้องเป็น ' . implode(', ', self::CHANNELS));
                 $this->cmd($r, '/system/package/update/set', ['channel' => $ch]);
                 return ['router' => $r, 'channel' => $ch] + $this->updInfo($r);
             }],

            ['name' => 'mt_update_install', 'write' => true,
             'description' => 'อัปเกรด RouterOS แบบครบขั้นตอน: (เปลี่ยน channel ถ้าระบุ) → ตรวจเวอร์ชันและพื้นที่ → backup ก่อนอัปเกรด → ดาวน์โหลด → รีบูต (หลุด 2–5 นาที) → รอจนกลับมาและยืนยันเวอร์ชันใหม่ — '
                . 'แจ้งผลกระทบ (เน็ต/เครือข่ายที่ผ่านเครื่องนี้หลุด) และเวลาที่จะทำให้ผู้ใช้ทราบก่อน · ถ้า v6 ให้ขึ้น long-term ล่าสุดของ v6 ก่อน · หลังเสร็จถ้า firmware_upgrade_needed ให้เสนอ mt_firmware_upgrade',
             'params' => $one + ['channel' => ['string', 'เปลี่ยน channel ก่อนอัปเกรด (ไม่ระบุ = ใช้ channel เดิม)', false],
                          'backup' => ['boolean', 'สร้าง backup ก่อนอัปเกรด (ค่าเริ่มต้น true)', false],
                          'download_only' => ['boolean', 'ดาวน์โหลดไว้ก่อน ยังไม่รีบูต (ติดตั้งเมื่อรีบูตครั้งถัดไป เช่น สั่ง mt_reboot นอกเวลาทำงาน)', false],
                          'timeout_seconds' => ['integer', 'รอเครื่องกลับมานานสุดกี่วินาที (ค่าเริ่มต้น 600, สูงสุด 1200)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $steps = [];
                 if (!empty($a['channel'])) {
                     $ch = strtolower(trim((string)$a['channel']));
                     if (!in_array($ch, self::CHANNELS, true)) throw new \InvalidArgumentException('channel ต้องเป็น ' . implode(', ', self::CHANNELS));
                     $this->cmd($r, '/system/package/update/set', ['channel' => $ch]);
                     $steps[] = "เปลี่ยน channel เป็น $ch";
                 }
                 $i = $this->updInfo($r);
                 if (empty($i['latest_version'])) throw new \RuntimeException('ตรวจเวอร์ชันล่าสุดไม่ได้: ' . ($i['status'] ?? '') . ' — router ต้องออกอินเทอร์เน็ตและ resolve DNS ไปยัง upgrade.mikrotik.com ได้');
                 if (!$i['update_available']) return ['router' => $r, 'result' => 'เป็นเวอร์ชันล่าสุดใน channel นี้แล้ว', 'steps' => $steps] + $i;
                 if (($i['free_space_mb'] ?? 99) < 12) $steps[] = 'คำเตือน: พื้นที่ว่าง ' . $i['free_space_mb'] . ' MB (เครื่อง flash 16 MB มักเหลือเท่านี้ — ถ้าดาวน์โหลดไม่ผ่านให้ลบไฟล์เก่าใน Files)';
                 $from = $i['installed_version']; $to = $i['latest_version'];

                 if ($a['backup'] ?? true) {
                     $bk = 'pre-upgrade-' . preg_replace('/[^0-9A-Za-z.]/', '', (string)$from) . '-' . date('Ymd-Hi');
                     $this->cmd($r, '/system/backup/save', ['name' => $bk, 'dont-encrypt' => 'yes']);
                     $steps[] = "backup: $bk.backup (ไม่เข้ารหัส — ดาวน์โหลดเก็บแล้วลบออกจากเครื่อง)";
                 }

                 Progress::emit("ดาวน์โหลด RouterOS {$to}…");
                 try { $this->cmd($r, '/system/package/update/download'); } catch (\RuntimeException $e) {
                     if (!preg_match('/timed out|Empty reply|reset|Recv failure|connection/i', $e->getMessage())) throw $e;
                 }
                 $t0 = time(); $status = '';
                 while (time() - $t0 < 600) {
                     $status = (string)(((array)$this->get($r, '/system/package/update'))['status'] ?? '');
                     if (preg_match('/downloaded|reboot/i', $status)) break;
                     if (preg_match('/error|fail|not enough/i', $status)) throw new \RuntimeException("ดาวน์โหลดไม่สำเร็จ: $status");
                     Progress::emit("ดาวน์โหลด RouterOS {$to}… " . (time() - $t0) . " วิ · $status");
                     sleep(5);
                 }
                 if (!preg_match('/downloaded|reboot/i', $status)) throw new \RuntimeException("ดาวน์โหลดไม่เสร็จใน 10 นาที (สถานะล่าสุด: $status)");
                 $steps[] = "ดาวน์โหลด $to แล้ว";
                 if (!empty($a['download_only'])) return ['router' => $r, 'from' => $from, 'to' => $to, 'steps' => $steps,
                     'result' => 'ดาวน์โหลดไว้แล้ว — จะติดตั้งเมื่อรีบูตครั้งถัดไป (สั่ง mt_reboot ตอนที่สะดวก แล้ว mt_wait_device)'];

                 $this->rebootNow($r);
                 $steps[] = 'สั่งรีบูตเพื่อติดตั้ง';
                 $w = $this->waitBack($r, max(120, min(1200, (int)($a['timeout_seconds'] ?? 600))), 60, $to);
                 $after = $w['back_online'] ? $this->updInfo($r, false) : [];
                 $ok = $w['back_online'] && ($after['installed_version'] ?? '') === $to;
                 return ['router' => $r, 'from' => $from, 'to' => $to, 'success' => $ok, 'steps' => $steps, 'wait' => $w]
                     + ($after ? ['now' => $after['installed_version'], 'firmware_upgrade_needed' => $after['firmware_upgrade_needed'] ?? false] : [])
                     + ($ok ? [] : ['note' => $w['back_online'] ? 'เครื่องกลับมาแต่เวอร์ชันยังไม่เปลี่ยน — ดู mt_log หัวข้อ upgrade/package' : 'เครื่องยังไม่กลับมา — ตรวจที่หน้างาน/console อย่าสั่งซ้ำ']);
             }],

            ['name' => 'mt_firmware_upgrade', 'write' => true,
             'description' => 'อัปเกรด firmware RouterBOARD (bootloader) ให้ตรงกับ RouterOS ที่ติดตั้ง แล้วรีบูตและรอจนกลับมา — ทำหลัง mt_update_install เมื่อ firmware_upgrade_needed = true (สวิตช์/เราเตอร์จะหลุดอีกรอบ 1–3 นาที)',
             'params' => $one + ['reboot' => ['boolean', 'รีบูตทันทีเพื่อให้มีผล (ค่าเริ่มต้น true; false = มีผลเมื่อรีบูตครั้งถัดไป)', false]],
             'fn' => function ($a) {
                 $r = $this->pick($a);
                 $rb = (array)$this->get($r, '/system/routerboard');
                 $cur = (string)($rb['current-firmware'] ?? ''); $up = (string)($rb['upgrade-firmware'] ?? '');
                 if ($cur === '' || $up === '') throw new \RuntimeException('เครื่องนี้ไม่ใช่ RouterBOARD (เช่น CHR/x86) ไม่มี firmware ให้อัปเกรด');
                 if ($cur === $up) return ['router' => $r, 'result' => 'firmware ตรงกับ RouterOS แล้ว', 'firmware' => $cur];
                 $this->cmd($r, '/system/routerboard/upgrade');
                 if (($a['reboot'] ?? true) === false) return ['router' => $r, 'from' => $cur, 'to' => $up, 'result' => 'เขียน firmware แล้ว — มีผลเมื่อรีบูตครั้งถัดไป'];
                 sleep(5);
                 $this->rebootNow($r);
                 $w = $this->waitBack($r, 600, 45);
                 $now = $w['back_online'] ? (string)(((array)$this->get($r, '/system/routerboard'))['current-firmware'] ?? '') : '';
                 return ['router' => $r, 'from' => $cur, 'to' => $up, 'now' => $now, 'success' => $now === $up, 'wait' => $w];
             }],
        ], $this->extraTools($one, $all, $search));
    }
}
