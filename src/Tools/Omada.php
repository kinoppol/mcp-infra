<?php
namespace Mcp\Tools;

use Mcp\{Config, HttpClient};

/**
 * TP-Link Omada Open API (controller 5.9+: Software / OC200-400 / Cloud-Based)
 * config: 'OMADA_CONTROLLERS' => ['ctrl1' => ['url' => 'https://…:8043', 'omadac_id' => '…', 'client_id' => '…',
 *                                            'client_secret' => '…', 'verify_ssl' => false], ...]
 * สร้าง app: Settings › Platform Integration › Open API › Add New App (โหมด Client Credentials)
 * path อ้างอิงสเปก Open API (v1, บางส่วน v2) · controller รุ่นเก่ามีไม่ครบ ตรวจด้วย omada_api_check
 */
final class Omada
{
    use OmadaExtra, OmadaRf, OmadaRadio, OmadaDevices, OmadaWifi;

    private array $hosts;
    /** @var array<string, string> */
    private array $token = [];

    public function __construct(private Config $c)
    {
        $this->hosts = self::hosts($c);
    }

    public static function hosts(Config $c): array
    {
        $out = [];
        foreach ((array)$c->get('OMADA_CONTROLLERS', []) as $name => $h) {
            if (!is_array($h) || empty($h['url'])) continue;
            $out[(string)$name] = ['url' => rtrim((string)$h['url'], '/'), 'omadac_id' => (string)($h['omadac_id'] ?? ''),
                'client_id' => (string)($h['client_id'] ?? ''), 'client_secret' => (string)($h['client_secret'] ?? ''),
                'verify_ssl' => (bool)($h['verify_ssl'] ?? false)];
        }
        return $out;
    }

    // ---------------------------------------------------------------- client
    private static function http(array $h, string $token = ''): HttpClient
    {
        $hd = ['Accept: application/json'];
        if ($token !== '') $hd[] = 'Authorization: AccessToken=' . $token;
        return new HttpClient($h['url'], $hd, $h['verify_ssl']);
    }

    /** แปลงผล {errorCode, msg, result} → result หรือ exception */
    private static function unwrap(mixed $r): mixed
    {
        if (!is_array($r)) throw new \RuntimeException('Omada ตอบกลับไม่ใช่ JSON: ' . mb_substr((string)$r, 0, 200));
        $code = (int)($r['errorCode'] ?? 0);
        if ($code !== 0) throw new OmadaError($code, (string)($r['msg'] ?? 'error'));
        return $r['result'] ?? null;
    }

    private static function fetchToken(array $h): string
    {
        $r = self::unwrap(self::http($h)->request('POST', '/openapi/authorize/token?grant_type=client_credentials',
            ['omadacId' => $h['omadac_id'], 'client_id' => $h['client_id'], 'client_secret' => $h['client_secret']]));
        $t = (string)($r['accessToken'] ?? '');
        if ($t === '') throw new \RuntimeException('Omada ไม่ได้ส่ง accessToken กลับมา');
        return $t;
    }

    /** path เต็ม — ขึ้นต้นด้วย "v2:" = Open API v2 นอกนั้น v1 */
    private static function path(array $h, string $p): string
    {
        $v2 = str_starts_with($p, 'v2:');
        return ($v2 ? '/openapi/v2/' : '/openapi/v1/') . rawurlencode($h['omadac_id']) . ($v2 ? substr($p, 3) : $p);
    }

    /** เรียก Open API — ขอ token ใหม่อัตโนมัติ 1 ครั้งเมื่อ token หมดอายุ/ไม่ถูกต้อง */
    private static function call(array $h, string &$token, string $method, string $path, ?array $body = null): mixed
    {
        for ($try = 0; ; $try++) {
            if ($token === '') $token = self::fetchToken($h);
            try {
                return self::unwrap(self::http($h, $token)->request($method, self::path($h, $path), $body));
            } catch (OmadaError $e) {
                if ($try === 0 && in_array($e->getCode(), [-44106, -44111, -44112, -44113, -44116], true)) { $token = ''; continue; }
                throw $e;
            } catch (\RuntimeException $e) {
                if ($try === 0 && str_contains($e->getMessage(), 'HTTP 401')) { $token = ''; continue; }
                if (str_starts_with($e->getMessage(), 'HTTP 404')) throw new OmadaError(-404, 'controller รุ่นนี้ไม่มี API ' . preg_replace(['~^v2:~', '~^/sites/[^/]+~', '~\?.*~'], '', $path) . ' — อัปเดต controller หรือดูส่วนที่ใช้ได้ด้วย omada_api_check');
                throw $e;
            }
        }
    }

    /** ดึงทุกหน้า (page/pageSize) */
    private static function all(array $h, string &$token, string $path): array
    {
        $out = [];
        for ($page = 1; $page <= 50; $page++) {
            $r = self::call($h, $token, 'GET', $path . (str_contains($path, '?') ? '&' : '?') . "page=$page&pageSize=1000");
            if (is_array($r) && array_is_list($r)) return $r;      // บาง path คืนทั้งรายการโดยไม่แบ่งหน้า
            $data = (array)($r['data'] ?? []);
            array_push($out, ...$data);
            if (count($data) < 1000 || count($out) >= (int)($r['totalRows'] ?? 0)) break;
        }
        return $out;
    }

    public static function test(array $h): string
    {
        $t = '';
        $sites = self::all($h, $t, '/sites');
        $dev = 0; $off = 0;
        foreach (array_slice($sites, 0, 20) as $s) {
            foreach (self::all($h, $t, '/sites/' . rawurlencode((string)$s['siteId']) . '/devices') as $d) { $dev++; if (!self::online($d)) $off++; }
        }
        return 'Open API ✔ · site ' . count($sites) . ' · อุปกรณ์ ' . $dev . ($off ? " (ออฟไลน์ $off)" : '');
    }

    // ---------------------------------------------------------------- ผังเครือข่าย (หน้า admin › ผังเครือข่าย)
    /** @return list<array{ref:string,name:string}> */
    public function topologySites(string $c): array
    {
        if (!isset($this->hosts[$c])) throw new \InvalidArgumentException("ไม่พบ Omada controller \"$c\"");
        return $this->layoutSites($c);
    }

    /**
     * อุปกรณ์ของ site เดียว รูปแบบเดียวกับ Unifi::topologySite() — ต่อกันด้วย uplinkDeviceMac
     * Open API ไม่ให้อัตรารับ/ส่งของ uplink จึงเป็น 0 (เส้นไม่มีตัวเลขปริมาณข้อมูล)
     * wired = MAC → [สวิตช์ Omada, พอร์ต] จากตาราง MAC (client.switchMac/port) เฉพาะพอร์ตปลายทาง:
     * พอร์ตที่เห็น MAC มากที่สุดของสวิตช์แต่ละตัวถือเป็นพอร์ต uplink (เห็นทั้งเครือข่ายด้านบน รวมอุปกรณ์ยี่ห้ออื่น) จึงไม่นับ
     * uplink ของอุปกรณ์ที่ Omada บอกว่าอยู่บนพอร์ต uplink ของสวิตช์ = Omada เดาจาก MAC ที่เห็นผ่านพอร์ตนั้น ไม่ใช่ต่ออยู่จริง จึงตัดทิ้ง
     */
    public function topologySite(string $c, string $siteId, string $name): array
    {
        if (!isset($this->hosts[$c])) throw new \InvalidArgumentException("ไม่พบ Omada controller \"$c\"");
        $s = '/sites/' . rawurlencode($siteId);
        $sta = []; $tab = [];
        try {
            foreach ($this->list($c, "$s/clients") as $x) {
                if (!empty($x['switchMac']) && !empty($x['port']) && !empty($x['mac'])) $tab[self::key((string)$x['mac'])] = [self::key((string)$x['switchMac']), (int)$x['port']];
                if (empty($x['wireless']) || empty($x['apMac'])) continue;
                $sta[self::key((string)$x['apMac'])][] = ['name' => (string)(($x['name'] ?? '') ?: ($x['hostName'] ?? '') ?: ($x['mac'] ?? '')), 'ip' => (string)($x['ip'] ?? ''),
                    'ssid' => (string)($x['ssid'] ?? ''), 'band' => [0 => '2.4G', 1 => '5G', 2 => '5G', 3 => '6G'][(int)($x['radioId'] ?? -1)] ?? '',
                    'signal' => isset($x['rssi']) && is_numeric($x['rssi']) ? (int)$x['rssi'] : null];
            }
        } catch (\Throwable) {}
        $devs = [];
        $rows = array_map(fn($d) => (array)$d, $this->list($c, "$s/devices"));
        // บาง controller ส่ง uplink มาแค่ชื่อ (uplinkDeviceName) ไม่มี MAC — แปลงชื่อ → MAC จากรายการเดียวกัน
        $byName = [];
        foreach ($rows as $d) if (($d['name'] ?? '') !== '' && !empty($d['mac'])) $byName[(string)$d['name']] = (string)$d['mac'];
        $upOf = fn(array $d) => self::key((string)(($d['uplinkDeviceMac'] ?? '') ?: ($byName[(string)($d['uplinkDeviceName'] ?? '')] ?? '')));
        foreach ($rows as $d) if (($u = $upOf($d)) !== '' && !empty($d['mac']) && (int)($d['uplinkDevicePort'] ?? 0) > 0) $tab[self::key((string)$d['mac'])] ??= [$u, (int)$d['uplinkDevicePort']];
        // พอร์ต uplink ของสวิตช์แต่ละตัว = พอร์ตที่เห็น MAC มากที่สุด (ต้องมากกว่า 1 ตัว ไม่งั้นแยกไม่ออก)
        $cnt = [];
        foreach ($tab as [$sw, $p]) $cnt[$sw][$p] = ($cnt[$sw][$p] ?? 0) + 1;
        $upPort = [];
        foreach ($cnt as $sw => $ps) { arsort($ps); $p = array_key_first($ps); if ($ps[$p] > 1) $upPort[$sw] = $p; }
        $wired = array_filter($tab, fn($v) => ($upPort[$v[0]] ?? -1) !== $v[1]);
        foreach ($rows as $d) {
            $mac = self::key((string)($d['mac'] ?? ''));
            $type = strtolower((string)($d['type'] ?? ''));
            $model = (string)(($d['modelName'] ?? '') ?: ($d['model'] ?? ''));
            $on = self::online($d);
            $up = $upOf($d);
            $viaUplink = $up !== '' && ($upPort[$up] ?? -1) === (int)($d['uplinkDevicePort'] ?? 0);
            if ($viaUplink) $up = '';
            $pending = (int)($d['status'] ?? 0) === 2;
            $devs[] = [
                'mac' => $mac, 'name' => (string)(($d['name'] ?? '') ?: $model ?: $mac), 'kind' => match ($type) { 'ap' => 'ap', 'switch' => 'switch', 'gateway' => 'gateway', default => 'other' },
                'model' => $model, 'model_name' => $model, 'ip' => (string)($d['ip'] ?? ''),
                'cap' => $type === 'ap' ? $this->apCap($model) : null,
                'online' => $on || $pending, 'state' => $on ? '' : self::stateText($d), 'clients' => (int)($d['clientNum'] ?? count($sta[$mac] ?? [])), 'version' => (string)(($d['firmwareVersion'] ?? '') ?: ($d['version'] ?? '')),
                'uptime' => $on ? (int)(self::upSecs($d['uptimeLong'] ?? $d['uptime'] ?? null) ?? 0) : 0, 'last_seen' => self::secs($d['lastSeen'] ?? 0),
                'client_list' => $sta[$mac] ?? [], 'ports_up' => 0, 'ports' => 0,
                'uplink_note' => $viaUplink ? 'Omada บอกว่าต่อ ' . ($d['uplinkDeviceName'] ?? '') . ' port ' . ($d['uplinkDevicePort'] ?? '') . ' ซึ่งเป็นพอร์ต uplink ของสวิตช์นั้น (เห็นผ่าน uplink ไม่ใช่เสียบอยู่จริง)' : '',
                'uplink' => ['mac' => preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $up) ? $up : '', 'port' => $up === '' ? 0 : (int)($d['uplinkDevicePort'] ?? 0),
                    'wireless' => !empty($d['wirelessLinked']) || !empty($d['wirelessUplink']) || strtolower((string)($d['uplinkDeviceType'] ?? '')) === 'ap',
                    'speed' => 0, 'tx_bps' => 0, 'rx_bps' => 0],
            ];
        }
        return ['name' => $name, 'ref' => $siteId, 'devices' => $devs, 'wired' => $wired, 'uplink_ports' => $upPort];
    }

    /** จำนวนผู้ใช้ที่แนะนำต่อ AP — ตั้งเองได้ใน OMADA_AP_CAPACITY ['EAP650' => 80] ไม่งั้นเดาจากรุ่น */
    private function apCap(string $model): int
    {
        foreach ((array)$this->c->get('OMADA_AP_CAPACITY', []) as $k => $v) if ((int)$v > 0 && stripos($model, (string)$k) === 0) return (int)$v;
        return match (true) {
            (bool)preg_match('/^EAP7\d\d/i', $model) => 120,
            (bool)preg_match('/^EAP6\d\d/i', $model) => 70,
            default => 40,
        };
    }

    private static function online(array $d): bool
    {
        // 0 = disconnected, 1 = connected, 2 = pending, 3 = heartbeat missed, 4 = isolated
        return (int)($d['statusCategory'] ?? $d['status'] ?? 0) === 1;
    }

    // ---------------------------------------------------------------- helpers
    private function pick(array $a): string { return NetHosts::pick($this->hosts, $a, 'controller', 'Omada controller'); }
    private function req(string $c, string $m, string $p, ?array $b = null): mixed { $t = &$this->tok($c); return self::call($this->hosts[$c], $t, $m, $p, $b); }
    private function list(string $c, string $p): array { $t = &$this->tok($c); return self::all($this->hosts[$c], $t, $p); }
    private function &tok(string $c): string { $this->token[$c] ??= ''; return $this->token[$c]; }

    /** site ที่จะใช้: ระบุชื่อหรือ siteId, ไม่ระบุ = ทุก site */
    private function sites(string $c, array $a): array
    {
        $all = $this->list($c, '/sites');
        $q = trim((string)($a['site'] ?? ''));
        if ($q === '') return $all;
        $m = array_values(array_filter($all, fn($s) => strcasecmp((string)($s['name'] ?? ''), $q) === 0 || ($s['siteId'] ?? '') === $q));
        if (!$m) throw new \InvalidArgumentException("ไม่พบ site \"$q\" — มี: " . implode(', ', array_column($all, 'name')));
        return $m;
    }

    private function siteId(string $c, array $a): string
    {
        $s = $this->sites($c, $a);
        if (count($s) !== 1) throw new \InvalidArgumentException('ต้องระบุ site (มี: ' . implode(', ', array_column($s, 'name')) . ')');
        return (string)$s[0]['siteId'];
    }

    /** รวมผลจากทุก controller/site */
    private function eachSite(array $a, string $sub, callable $map): array
    {
        return NetHosts::each(NetHosts::targets($this->hosts, $a, 'controller', 'Omada controller'), 'controller', function ($c) use ($a, $sub, $map) {
            $rows = [];
            foreach ($this->sites($c, $a) as $s) {
                foreach ($this->list($c, '/sites/' . rawurlencode((string)$s['siteId']) . $sub) as $r) $rows[] = ['site' => $s['name'] ?? $s['siteId']] + $map((array)$r);
            }
            return $rows;
        });
    }

    private static function pickKeys(array $r, array $keys): array
    {
        $o = [];
        foreach ($keys as $k) if (array_key_exists($k, $r)) $o[$k] = $r[$k];
        return $o;
    }

    private static function mac(string $m): string
    {
        $h = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $m) ?? '');
        if (strlen($h) !== 12) throw new \InvalidArgumentException('MAC ไม่ถูกต้อง');
        return implode('-', str_split($h, 2));   // รูปแบบที่ Omada ใช้: AA-BB-CC-DD-EE-FF
    }

    // ---------------------------------------------------------------- tools
    public function tools(): array
    {
        $names = NetHosts::names($this->hosts);
        $one = ['controller' => ['string', "ชื่อ Omada controller: $names (มีตัวเดียวไม่ต้องระบุ)", false]];
        $all = ['controller' => ['string', "ชื่อ Omada controller: $names (ไม่ระบุ = ทุกตัว)", false],
                'site' => ['string', 'ชื่อ site (ไม่ระบุ = ทุก site)', false]];
        $devKeys = ['name', 'mac', 'ip', 'model', 'type', 'status', 'statusCategory', 'firmwareVersion', 'version', 'uptime', 'uplinkDeviceName', 'uplinkDevicePort', 'cpuUtil', 'memUtil'];
        $cliKeys = ['name', 'hostName', 'mac', 'ip', 'ssid', 'apName', 'apMac', 'switchName', 'port', 'rssi', 'snr', 'signalLevel', 'wireless', 'vid', 'activity', 'trafficDown', 'trafficUp', 'uptime', 'authStatus', 'radioId', 'channel'];
        return array_merge([
            ['name' => 'omada_controllers', 'write' => false, 'description' => 'รายชื่อ Omada controller ที่ตั้งค่าไว้',
             'fn' => fn() => array_map(fn($n, $h) => ['controller' => $n, 'url' => $h['url']], array_keys($this->hosts), $this->hosts)],
            ['name' => 'omada_sites', 'write' => false, 'description' => 'site ทั้งหมดใน Omada controller',
             'params' => ['controller' => $all['controller']],
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'controller', 'Omada controller'), 'controller',
                 fn($c) => array_map(fn($s) => self::pickKeys((array)$s, ['siteId', 'name', 'region', 'timeZone', 'scenario']), $this->list($c, '/sites')))],
            ['name' => 'omada_devices', 'write' => false, 'description' => 'อุปกรณ์ Omada (AP/สวิตช์/gateway): ชื่อ, รุ่น, IP, สถานะ (ออนไลน์/ออฟไลน์/รอรับเข้าระบบ), firmware, uplink',
             'params' => $all + ['offline_only' => ['boolean', 'แสดงเฉพาะที่ออฟไลน์', false]],
             'fn' => function ($a) use ($devKeys) {
                 $r = $this->eachSite($a, '/devices', fn($d) => ['online' => self::online($d), 'state' => self::stateText($d)] + self::pickKeys($d, $devKeys));
                 if (!empty($a['offline_only'])) {
                     $f = fn($x) => empty($x['online']);
                     isset($r['items']) ? $r['items'] = array_values(array_filter($r['items'], $f)) : $r = array_values(array_filter($r, $f));
                 }
                 return $r;
             }],
            ['name' => 'omada_clients', 'write' => false, 'description' => 'เครื่องที่ต่อ WiFi/สาย ผ่าน Omada: MAC, IP, SSID, AP, สัญญาณ (ค้นด้วย MAC/IP/ชื่อได้)',
             'params' => $all + ['search' => ['string', 'MAC / IP / ชื่อเครื่อง (ไม่ใส่ = ทั้งหมด)', false]],
             'fn' => function ($a) use ($cliKeys) {
                 $r = $this->eachSite($a, '/clients', fn($d) => self::pickKeys($d, $cliKeys));
                 $q = (string)($a['search'] ?? '');
                 if (isset($r['items'])) $r['items'] = NetHosts::filter($r['items'], $q); else $r = NetHosts::filter($r, $q);
                 return $r;
             }],
            ['name' => 'omada_device_reboot', 'write' => true,
             'description' => 'รีบูตอุปกรณ์ Omada หนึ่งตัว (ผู้ใช้ที่ต่อ AP/สวิตช์นั้นจะหลุด 1–3 นาที) — แจ้งผู้ใช้ก่อนขออนุมัติ · หลังสั่งให้เรียก omada_wait_device เพื่อรอจนกลับมา อย่าเช็กสถานะทันที',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'mac' => ['string', 'MAC ของอุปกรณ์', true]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 $this->req($c, 'POST', '/sites/' . rawurlencode($this->siteId($c, $a)) . '/devices/' . self::mac((string)$a['mac']) . '/reboot');
                 return ['controller' => $c, 'rebooting' => self::mac((string)$a['mac'])];
             }],
            ['name' => 'omada_wait_device', 'write' => false,
             'description' => 'รอจนอุปกรณ์ Omada กลับมาออนไลน์หลังรีบูต/อัปเดต/power-cycle (เช็กทุก 15 วินาที ดูจาก uptime ว่ารีบูตจริง) — ใช้ทุกครั้งหลังสั่งก่อนไปตัวถัดไป',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'mac' => ['string', 'MAC ของอุปกรณ์', true],
                          'timeout_seconds' => ['integer', 'รอนานสุดกี่วินาที (ค่าเริ่มต้น 360, สูงสุด 900)', false],
                          'min_wait_seconds' => ['integer', 'รออย่างน้อยกี่วินาที (ค่าเริ่มต้น 45)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a); $sid = rawurlencode($this->siteId($c, $a)); $mac = self::mac((string)$a['mac']);
                 $timeout = max(60, min(900, (int)($a['timeout_seconds'] ?? 360)));
                 return ['controller' => $c] + Progress::poll(max(0, (int)($a['min_wait_seconds'] ?? 45)), $timeout, 15, function (int $el) use ($c, $sid, $mac, &$down) {
                     foreach ($this->list($c, "/sites/$sid/devices") as $d) {
                         if (strtoupper((string)($d['mac'] ?? '')) !== $mac) continue;
                         $down = $down || !self::online((array)$d);
                         $on = self::rebooted((array)$d, $el, 900, $down);
                         return [$on, ($d['name'] ?? $mac) . ' ' . self::stateText((array)$d) . (!$on && self::online((array)$d) ? ' (ออนไลน์อยู่แต่ยังไม่ได้รีบูต)' : ''), self::pickKeys((array)$d, ['name', 'mac', 'ip', 'status', 'statusCategory', 'uptime'])];
                     }
                     return [false, 'ไม่พบอุปกรณ์ในรายการ'];
                 });
             }],
            ['name' => 'omada_client_find', 'write' => false, 'description' => 'หาเครื่องหนึ่งด้วย MAC/IP/ชื่อ ในทุก controller/site — บอก site, SSID, AP/สวิตช์ที่ต่อ และสัญญาณ',
             'params' => ['query' => ['string', 'MAC / IP / ชื่อเครื่อง', true]],
             'fn' => function ($a) use ($cliKeys) {
                 $r = $this->eachSite([], '/clients', fn($d) => self::pickKeys($d, $cliKeys));
                 $items = NetHosts::filter($r['items'] ?? $r, (string)$a['query']);
                 return ['found' => count($items), 'clients' => $items] + (isset($r['errors']) ? ['errors' => $r['errors']] : []);
             }],
            ['name' => 'omada_wlans', 'write' => false, 'description' => 'SSID ทั้งหมดของ site Omada: WLAN group, ย่านความถี่, ความปลอดภัย, VLAN, ซ่อนชื่อ, 802.11r, min data rate (ไม่แสดงรหัสผ่าน WiFi)',
             'params' => $one + ['site' => ['string', 'ชื่อ site (มี site เดียวไม่ต้องระบุ)', false]],
             'fn' => fn($a) => $this->wlanList($a)],
            ['name' => 'omada_client_block', 'write' => true, 'description' => 'บล็อกเครื่องด้วย MAC ใน site (ต่อ WiFi ไม่ได้จนกว่าจะปลดบล็อก)',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'mac' => ['string', 'MAC ของเครื่อง', true]],
             'fn' => fn($a) => $this->clientAction($a, 'block')],
            ['name' => 'omada_client_unblock', 'write' => true, 'description' => 'ปลดบล็อกเครื่องด้วย MAC',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'mac' => ['string', 'MAC ของเครื่อง', true]],
             'fn' => fn($a) => $this->clientAction($a, 'unblock')],
            ['name' => 'omada_client_reconnect', 'write' => true, 'description' => 'เตะเครื่องให้ต่อ WiFi ใหม่ (หลุดไม่กี่วินาที)',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'mac' => ['string', 'MAC ของเครื่อง', true]],
             'fn' => fn($a) => $this->clientAction($a, 'reconnect')],
        ], $this->extraTools($one), $this->radioTools($one), $this->deviceTools($one), $this->wifiTools($one));
    }

    private function clientAction(array $a, string $act): array
    {
        $c = $this->pick($a);
        $mac = self::mac((string)$a['mac']);
        $this->req($c, 'POST', '/sites/' . rawurlencode($this->siteId($c, $a)) . '/clients/' . $mac . '/' . $act);
        return ['controller' => $c, 'mac' => $mac, 'action' => $act];
    }

    /** ตัดรหัสผ่าน/คีย์ออกจากผลลัพธ์ */
    private static function noSecrets(array $r): array
    {
        foreach ($r as $k => $v) {
            if (preg_match('/psk|pass|secret|key/i', (string)$k)) { $r[$k] = '******'; continue; }
            if (is_array($v)) $r[$k] = self::noSecrets($v);
        }
        return $r;
    }
}

final class OmadaError extends \RuntimeException
{
    public function __construct(int $code, string $msg)
    {
        $hint = match (true) {
            in_array($code, [-44106, -44111, -44112, -44113, -44116], true) => ' (token ไม่ถูกต้อง/หมดอายุ)',
            $code === -1600 || $code === -1005 => ' (สิทธิ์ของ Open API app ไม่พอ)',
            default => '',
        };
        parent::__construct($code === -404 ? $msg : "Omada error $code: $msg$hint", $code);
    }
}
