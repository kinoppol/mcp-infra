<?php
namespace Mcp\Tools;

use Mcp\{Config, HttpClient};

/**
 * Ubiquiti UniFi — API ทางการ 2 ชุด
 *  - Network API (Integration v1) ของแต่ละ console: 'UNIFI_CONSOLES' => ['hq' => ['url' => 'https://192.168.1.1',
 *        'api_key' => '…', 'verify_ssl' => false, 'path' => '/proxy/network/integration'], ...]
 *    (path ค่าเริ่มต้นสำหรับ UniFi OS: UDM/UCG/Cloud Key Gen2+; Network Application ติดตั้งเองบางรุ่นใช้ '/integration')
 *  - Site Manager API (cloud, อ่านอย่างเดียว): 'UNIFI_SITE_MANAGER_KEY' => '…'
 * หมายเหตุ: ยังไม่ได้ทดสอบกับ console จริง
 */
final class Unifi
{
    private const CLOUD = 'https://api.ui.com';
    private array $hosts;

    public function __construct(private Config $c)
    {
        $this->hosts = self::hosts($c);
    }

    public static function hosts(Config $c): array
    {
        $out = [];
        foreach ((array)$c->get('UNIFI_CONSOLES', []) as $name => $h) {
            if (!is_array($h) || empty($h['url'])) continue;
            $out[(string)$name] = ['url' => rtrim((string)$h['url'], '/'), 'api_key' => (string)($h['api_key'] ?? ''),
                'verify_ssl' => (bool)($h['verify_ssl'] ?? false), 'path' => '/' . trim((string)($h['path'] ?? '/proxy/network/integration'), '/')];
        }
        return $out;
    }

    private static function http(array $h): HttpClient
    {
        return new HttpClient($h['url'] . $h['path'] . '/v1', ['X-API-KEY: ' . $h['api_key'], 'Accept: application/json'], $h['verify_ssl']);
    }

    private static function cloud(string $key): HttpClient
    {
        return new HttpClient(self::CLOUD . '/v1', ['X-API-KEY: ' . $key, 'Accept: application/json'], true);
    }

    /** ดึงทุกหน้า (offset/limit) ของ Network API */
    private static function all(array $h, string $path): array
    {
        $out = [];
        for ($off = 0; $off < 20000; $off += 200) {
            $r = self::http($h)->request('GET', $path . (str_contains($path, '?') ? '&' : '?') . "offset=$off&limit=200");
            $data = is_array($r) ? (array)($r['data'] ?? (array_is_list($r) ? $r : [])) : [];
            array_push($out, ...$data);
            if (count($data) < 200 || count($out) >= (int)($r['totalCount'] ?? 0)) break;
        }
        return $out;
    }

    /** ดึงทุกหน้า (nextToken) ของ Site Manager */
    private static function cloudAll(string $key, string $path): array
    {
        $out = []; $next = '';
        for ($i = 0; $i < 20; $i++) {
            $r = self::cloud($key)->request('GET', $path . ($next !== '' ? '?nextToken=' . rawurlencode($next) : ''));
            array_push($out, ...(array)($r['data'] ?? []));
            $next = (string)($r['nextToken'] ?? '');
            if ($next === '') break;
        }
        return $out;
    }

    public static function test(array $h): string
    {
        $sites = self::all($h, '/sites');
        $dev = 0; $off = 0; $cli = 0;
        foreach (array_slice($sites, 0, 20) as $s) {
            foreach (self::all($h, '/sites/' . rawurlencode((string)$s['id']) . '/devices') as $d) { $dev++; if (strtoupper((string)($d['state'] ?? '')) !== 'ONLINE') $off++; }
            $cli += count(self::all($h, '/sites/' . rawurlencode((string)$s['id']) . '/clients'));
        }
        return 'Network API ✔ · site ' . count($sites) . ' · อุปกรณ์ ' . $dev . ($off ? " (ออฟไลน์ $off)" : '') . ' · client ' . $cli;
    }

    public static function testCloud(string $key): string
    {
        $hosts = self::cloudAll($key, '/hosts');
        $devs = 0;
        foreach (self::cloudAll($key, '/devices') as $g) $devs += count((array)($g['devices'] ?? []));
        return 'Site Manager ✔ · console ' . count($hosts) . ' · อุปกรณ์ ' . $devs;
    }

    // ---------------------------------------------------------------- helpers
    private function pick(array $a): string { return NetHosts::pick($this->hosts, $a, 'console', 'UniFi console'); }

    private function sites(string $c, array $a): array
    {
        $all = self::all($this->hosts[$c], '/sites');
        $q = trim((string)($a['site'] ?? ''));
        if ($q === '') return $all;
        $m = array_values(array_filter($all, fn($s) => strcasecmp((string)($s['name'] ?? ''), $q) === 0 || ($s['id'] ?? '') === $q
            || strcasecmp((string)($s['internalReference'] ?? ''), $q) === 0));
        if (!$m) throw new \InvalidArgumentException("ไม่พบ site \"$q\" — มี: " . implode(', ', array_column($all, 'name')));
        return $m;
    }

    private function eachSite(array $a, string $sub, callable $map): array
    {
        return NetHosts::each(NetHosts::targets($this->hosts, $a, 'console', 'UniFi console'), 'console', function ($c) use ($a, $sub, $map) {
            $rows = [];
            foreach ($this->sites($c, $a) as $s) {
                foreach (self::all($this->hosts[$c], '/sites/' . rawurlencode((string)$s['id']) . $sub) as $r) $rows[] = ['site' => $s['name'] ?? $s['id'], 'site_id' => $s['id']] + $map((array)$r);
            }
            return $rows;
        });
    }

    private static function ago(int $sec): string
    {
        if ($sec < 3600) return intdiv($sec, 60) . ' นาที';
        if ($sec < 86400) return intdiv($sec, 3600) . ' ชม. ' . intdiv($sec % 3600, 60) . ' นาที';
        return intdiv($sec, 86400) . ' วัน ' . intdiv($sec % 86400, 3600) . ' ชม.';
    }

    /** รีสตาร์ทแบบหน้าต่างเลื่อน: มีตัวกำลังรีบูตพร้อมกันไม่เกิน batch_size ตัว ตัวไหนกลับมาก็สั่งตัวถัดไป */
    private function restartBatch(array $a): array
    {
        $c = $this->pick($a); $h = $this->hosts[$c];
        $sites = $this->sites($c, ['site' => $a['site'] ?? '']);
        if (count($sites) !== 1) throw new \InvalidArgumentException('ต้องระบุ site');
        $site = $sites[0]; $ref = (string)($site['internalReference'] ?? 'default'); $sid = (string)$site['id'];
        $batch = max(1, min(10, (int)($a['batch_size'] ?? 2)));
        $timeout = max(120, min(1800, (int)($a['timeout_per_device'] ?? 600)));
        $maxStuck = max(1, (int)($a['max_stuck'] ?? 3));
        $cycle = !empty($a['power_cycle_stuck']);
        $norm = fn($m) => strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string)$m) ?? '');

        $legacy = fn() => (array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/stat/device')['data'] ?? []);
        $devs = $legacy();
        $ids = [];   // mac → id ของ Network API (ใช้สั่ง RESTART / power-cycle)
        $imodel = [];   // ชื่อรุ่นแบบที่แสดงใน UI (เช่น UAP LR) จาก Network API
        foreach (self::all($h, '/sites/' . rawurlencode($sid) . '/devices') as $d) { $ids[$norm($d['macAddress'] ?? '')] = $d['id']; $imodel[$norm($d['macAddress'] ?? '')] = (string)($d['model'] ?? ''); }
        $byMac = []; foreach ($devs as $d) $byMac[$norm($d['mac'] ?? '')] = $d;

        // เลือกเป้าหมาย
        $want = array_filter(array_map('trim', explode(',', (string)($a['devices'] ?? ''))));
        $sel = array_values(array_filter($devs, function ($d) use ($a, $want, $norm, $imodel) {
            $isSw = ($d['type'] ?? '') === 'usw' || ($d['type'] ?? '') === 'ugw' || ($d['type'] ?? '') === 'udm';
            if ($isSw && empty($a['include_switches'])) return false;
            if ($want) {
                foreach ($want as $w) if (strcasecmp($w, (string)($d['name'] ?? '')) === 0 || ($norm($w) !== '' && strlen($norm($w)) === 12 && $norm($w) === $norm($d['mac'] ?? ''))) return true;
                return false;
            }
            if (!empty($a['model']) && stripos((string)($d['model'] ?? '') . ' ' . ($imodel[$norm($d['mac'] ?? '')] ?? '') . ' ' . self::modelName($d), (string)$a['model']) === false) return false;
            if (!empty($a['name_contains']) && mb_stripos((string)($d['name'] ?? ''), (string)$a['name_contains']) === false) return false;
            return true;
        }));
        if (!$sel) throw new \InvalidArgumentException('ไม่พบอุปกรณ์ตามที่ระบุใน site ' . ($site['name'] ?? $ref));
        if (!$want && empty($a['model']) && empty($a['name_contains']) && empty($a['all_aps'])) throw new \InvalidArgumentException('ต้องระบุ devices, ตัวกรอง model / name_contains หรือ all_aps=true (กันสั่งทั้ง site โดยไม่ตั้งใจ)');
        usort($sel, fn($x, $y) => (int)(($x['type'] ?? '') === 'usw') <=> (int)(($y['type'] ?? '') === 'usw'));   // AP ก่อนสวิตช์

        $queue = []; $results = [];
        foreach ($sel as $d) {
            $m = $norm($d['mac'] ?? '');
            if ((int)($d['state'] ?? 0) !== 1) { $results[$m] = ['name' => $d['name'] ?? $m, 'result' => 'ข้าม (ออฟไลน์อยู่ก่อนแล้ว)']; continue; }
            if (!isset($ids[$m])) { $results[$m] = ['name' => $d['name'] ?? $m, 'result' => 'ข้าม (หา id ใน Network API ไม่เจอ)']; continue; }
            $queue[] = $m;
        }
        if (!empty($a['dry_run'])) {   // ใช้แสดงในการ์ดอนุมัติ: เลือกเครื่องแต่ไม่สั่งอะไร
            foreach ($queue as $m) $results[$m] = ['name' => $byMac[$m]['name'] ?? $m, 'result' => 'จะรีสตาร์ท'];
            return ['site' => $site['name'] ?? $ref, 'batch_size' => $batch, 'devices' => array_values($results)];
        }
        @set_time_limit(count($queue) * $timeout + 900);
        $t0 = time(); $inflight = []; $stuck = 0; $stopped = false;
        while ($queue || $inflight) {
            while (!$stopped && $queue && count($inflight) < $batch) {
                $m = array_shift($queue); $d = $byMac[$m];
                try {
                    self::http($h)->request('POST', '/sites/' . rawurlencode($sid) . '/devices/' . rawurlencode($ids[$m]) . '/actions', ['action' => 'RESTART']);
                    $inflight[$m] = ['start' => time(), 'cycled' => false, 'name' => $d['name'] ?? $m];
                } catch (\Throwable $e) { $results[$m] = ['name' => $d['name'] ?? $m, 'result' => 'สั่งไม่สำเร็จ: ' . mb_substr($e->getMessage(), 0, 100)]; }
            }
            if ($stopped && !$inflight) break;
            if (!$inflight) continue;
            sleep(15);
            try { $now = []; foreach ($legacy() as $d) $now[$norm($d['mac'] ?? '')] = $d; } catch (\Throwable) { $now = []; }
            foreach ($inflight as $m => $f) {
                $el = time() - $f['start']; $d = $now[$m] ?? null;
                if ($d && (int)($d['state'] ?? 0) === 1 && $el >= 30 && (int)($d['uptime'] ?? PHP_INT_MAX) <= $el + 60) {
                    $results[$m] = ['name' => $f['name'], 'result' => 'กลับมาแล้ว', 'seconds' => $el] + ($f['cycled'] ? ['note' => 'หลัง power-cycle'] : []);
                    unset($inflight[$m]); continue;
                }
                if ($el < $timeout) continue;
                $up = (array)($byMac[$m]['uplink'] ?? $byMac[$m]['last_uplink'] ?? []);
                if ($cycle && !$f['cycled'] && !empty($up['uplink_mac']) && isset($up['uplink_remote_port'], $ids[$norm($up['uplink_mac'])])) {
                    try {
                        self::http($h)->request('POST', '/sites/' . rawurlencode($sid) . '/devices/' . rawurlencode($ids[$norm($up['uplink_mac'])]) . '/interfaces/ports/' . (int)$up['uplink_remote_port'] . '/actions', ['action' => 'POWER_CYCLE']);
                        $inflight[$m] = ['start' => time(), 'cycled' => true, 'name' => $f['name']];
                        Progress::emit("{$f['name']} ค้าง — power-cycle พอร์ต {$up['uplink_remote_port']} ของ " . ($byMac[$norm($up['uplink_mac'])]['name'] ?? 'สวิตช์') . ' แล้วรอต่อ');
                        continue;
                    } catch (\Throwable) {}
                }
                $results[$m] = ['name' => $f['name'], 'result' => 'ค้าง (ไม่กลับมาใน ' . $timeout . ' วินาที)', 'uplink' => !empty($up['uplink_mac']) ? (($byMac[$norm($up['uplink_mac'])]['name'] ?? $up['uplink_mac']) . ' port ' . ($up['uplink_remote_port'] ?? '?')) : null];
                unset($inflight[$m]);
                if (++$stuck >= $maxStuck) $stopped = true;
            }
            $done = count(array_filter($results, fn($r) => $r['result'] === 'กลับมาแล้ว'));
            $wait = implode(', ', array_map(fn($f) => $f['name'] . ' ' . intdiv(time() - $f['start'], 60) . ':' . str_pad((string)((time() - $f['start']) % 60), 2, '0', STR_PAD_LEFT), $inflight));
            Progress::emit('รีสตาร์ทเป็นชุด: กลับมา ' . $done . '/' . (count($sel)) . ($inflight ? ' · รอ ' . $wait : '') . ($queue ? ' · คิว ' . count($queue) : '') . ($stuck ? ' · ค้าง ' . $stuck : '') . ($stopped ? ' · หยุดสั่งตัวใหม่แล้ว' : ''));
        }
        foreach ($queue as $m) $results[$m] = ['name' => $byMac[$m]['name'] ?? $m, 'result' => 'ยังไม่ได้สั่ง (หยุดเพราะค้างครบ ' . $maxStuck . ' ตัว)'];
        $ok = count(array_filter($results, fn($r) => $r['result'] === 'กลับมาแล้ว'));
        return ['console' => $c, 'site' => $site['name'] ?? $ref, 'total' => count($sel), 'back_online' => $ok, 'stuck' => $stuck,
            'stopped_early' => $stopped, 'minutes' => round((time() - $t0) / 60, 1), 'devices' => array_values($results)];
    }

    private static function modelName(array $d): string
    {
        return (string)($d['model_name'] ?? $d['shortname'] ?? '');
    }

    /**
     * API แบบดั้งเดิมของ UniFi Network (/proxy/network/api/...) — ใช้ X-API-KEY เดียวกันได้บน UniFi OS รุ่นใหม่
     * ใช้เฉพาะสิ่งที่ Network API ทางการยังไม่มี (firmware, locate)
     */
    private function legacy(string $c, string $method, string $path, ?array $body = null): array
    {
        $h = $this->hosts[$c];
        $base = $h['url'] . (str_starts_with($h['path'], '/proxy/network') ? '/proxy/network' : '');
        $r = (new HttpClient($base, ['X-API-KEY: ' . $h['api_key'], 'Accept: application/json'], $h['verify_ssl']))->request($method, $path, $body);
        if (is_array($r) && (($r['meta']['rc'] ?? 'ok') !== 'ok')) throw new \RuntimeException('UniFi: ' . ($r['meta']['msg'] ?? 'error'));
        return is_array($r) ? $r : [];
    }

    /** หา site_ref + อุปกรณ์ตาม MAC */
    private function legacyDevice(string $c, array $a): array
    {
        $sites = $this->sites($c, ['site' => $a['site'] ?? '']);
        if (count($sites) !== 1) throw new \InvalidArgumentException('ต้องระบุ site');
        $ref = (string)($sites[0]['internalReference'] ?? 'default');
        $mac = strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string)$a['mac']) ?? '');
        if (strlen($mac) !== 12) throw new \InvalidArgumentException('MAC ไม่ถูกต้อง');
        foreach ((array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/stat/device')['data'] ?? []) as $d) {
            if (str_replace(':', '', strtolower((string)($d['mac'] ?? ''))) === $mac) return [$ref, $d];
        }
        throw new \InvalidArgumentException('ไม่พบอุปกรณ์ MAC นี้ใน site ' . ($sites[0]['name'] ?? $ref));
    }

    private function cloudKey(): string
    {
        $k = (string)$this->c->get('UNIFI_SITE_MANAGER_KEY', '');
        if ($k === '') throw new \RuntimeException('ยังไม่ได้ตั้ง Site Manager API key (หน้า admin › อุปกรณ์เครือข่าย › UniFi)');
        return $k;
    }

    private static function strip(array $r, array $drop = ['features', 'interfaces']): array
    {
        return array_diff_key($r, array_flip($drop));
    }

    // ---------------------------------------------------------------- tools
    public function tools(): array
    {
        $names = NetHosts::names($this->hosts);
        $one = ['console' => ['string', "ชื่อ UniFi console: $names (มีตัวเดียวไม่ต้องระบุ)", false]];
        $all = ['console' => ['string', "ชื่อ UniFi console: $names (ไม่ระบุ = ทุกตัว)", false],
                'site' => ['string', 'ชื่อ site (ไม่ระบุ = ทุก site)', false]];
        return [
            ['name' => 'unifi_consoles', 'write' => false, 'description' => 'รายชื่อ UniFi console ที่ตั้งค่าไว้ (Network API)',
             'fn' => fn() => array_map(fn($n, $h) => ['console' => $n, 'url' => $h['url']], array_keys($this->hosts), $this->hosts)],
            ['name' => 'unifi_sites', 'write' => false, 'description' => 'site ทั้งหมดของ UniFi console',
             'params' => ['console' => $all['console']],
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'console', 'UniFi console'), 'console', fn($c) => self::all($this->hosts[$c], '/sites'))],
            ['name' => 'unifi_devices', 'write' => false, 'description' => 'อุปกรณ์ UniFi (AP/สวิตช์/gateway): ชื่อ, รุ่น, IP, MAC, สถานะ ONLINE/OFFLINE',
             'params' => $all + ['offline_only' => ['boolean', 'แสดงเฉพาะที่ไม่ ONLINE', false]],
             'fn' => function ($a) {
                 $r = $this->eachSite($a, '/devices', fn($d) => self::strip($d));
                 if (!empty($a['offline_only'])) {
                     $f = fn($x) => strtoupper((string)($x['state'] ?? '')) !== 'ONLINE';
                     isset($r['items']) ? $r['items'] = array_values(array_filter($r['items'], $f)) : $r = array_values(array_filter($r, $f));
                 }
                 return $r;
             }],
            ['name' => 'unifi_clients', 'write' => false, 'description' => 'เครื่องที่ต่อ UniFi (สาย/WiFi): ชื่อ, IP, MAC, อุปกรณ์ที่ต่อ (uplinkDeviceId) — ค้นด้วย MAC/IP/ชื่อได้',
             'params' => $all + ['search' => ['string', 'MAC / IP / ชื่อเครื่อง (ไม่ใส่ = ทั้งหมด)', false]],
             'fn' => function ($a) {
                 $r = $this->eachSite($a, '/clients', fn($d) => $d);
                 $q = (string)($a['search'] ?? '');
                 if (isset($r['items'])) $r['items'] = NetHosts::filter($r['items'], $q); else $r = NetHosts::filter($r, $q);
                 return $r;
             }],
            ['name' => 'unifi_device_stats', 'write' => false, 'description' => 'สถิติล่าสุดของอุปกรณ์ UniFi หนึ่งตัว (CPU/RAM/uptime/load)',
             'params' => $one + ['site_id' => ['string', 'site_id (จาก unifi_devices)', true], 'device_id' => ['string', 'id ของอุปกรณ์ (จาก unifi_devices)', true]],
             'fn' => fn($a) => self::http($this->hosts[$this->pick($a)])->request('GET', '/sites/' . rawurlencode($a['site_id']) . '/devices/' . rawurlencode($a['device_id']) . '/statistics/latest')],
            ['name' => 'unifi_device_restart', 'write' => true,
             'description' => 'รีสตาร์ทอุปกรณ์ UniFi หนึ่งตัว (ผู้ใช้ที่ต่อ AP/สวิตช์นั้นจะหลุดสักครู่) — แจ้งผู้ใช้ก่อนขออนุมัติ · หลังสั่งแล้วให้เรียก unifi_wait_device เพื่อรอจนกลับมาออนไลน์ (AP ใช้ 2–5 นาที รุ่นเก่า UAP/AC อาจนานกว่า) — อย่าเช็กสถานะทันที',
             'params' => $one + ['site_id' => ['string', 'site_id (จาก unifi_devices)', true], 'device_id' => ['string', 'id ของอุปกรณ์ (จาก unifi_devices)', true]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 return ['console' => $c, 'result' => self::http($this->hosts[$c])->request('POST', '/sites/' . rawurlencode($a['site_id']) . '/devices/' . rawurlencode($a['device_id']) . '/actions', ['action' => 'RESTART']) ?: 'ok'];
             }],
            ['name' => 'unifi_client_find', 'write' => false, 'description' => 'หาเครื่องหนึ่งด้วย MAC/IP/ชื่อ ในทุก console/site — บอกชนิด (สาย/WiFi) และอุปกรณ์ที่ต่ออยู่',
             'params' => ['query' => ['string', 'MAC / IP / ชื่อเครื่อง', true]],
             'fn' => function ($a) {
                 $r = $this->eachSite([], '/clients', fn($d) => $d);
                 $items = NetHosts::filter($r['items'] ?? $r, (string)$a['query']);
                 // เติมชื่ออุปกรณ์ที่ต่อ (uplinkDeviceId → ชื่อ AP/สวิตช์)
                 $names = [];
                 foreach ($items as &$it) {
                     if (empty($it['uplinkDeviceId'])) continue;
                     $key = $it['console'] . '|' . $it['site_id'];
                     if (!isset($names[$key])) {
                         $names[$key] = [];
                         try { foreach (self::all($this->hosts[$it['console']], '/sites/' . rawurlencode($it['site_id']) . '/devices') as $d) $names[$key][$d['id']] = $d['name'] ?? $d['model'] ?? ''; } catch (\Throwable) {}
                     }
                     $it['uplink_device'] = $names[$key][$it['uplinkDeviceId']] ?? null;
                 }
                 unset($it);
                 return ['found' => count($items), 'clients' => $items] + (isset($r['errors']) ? ['errors' => $r['errors']] : []);
             }],
            ['name' => 'unifi_port_power_cycle', 'write' => true, 'description' => 'power-cycle พอร์ต PoE ของสวิตช์ UniFi (แก้ AP/กล้องค้าง — อุปกรณ์ที่พอร์ตนั้นจะดับแล้วติดใหม่) · หลังสั่งแล้วให้เรียก unifi_wait_device เพื่อรอจนกลับมาออนไลน์ (AP ใช้ 2–5 นาที รุ่นเก่า UAP/AC อาจนานกว่า) — อย่าเช็กสถานะทันที',
             'params' => $one + ['site_id' => ['string', 'site_id', true], 'device_id' => ['string', 'id ของสวิตช์', true], 'port' => ['integer', 'หมายเลขพอร์ต', true]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 return ['console' => $c, 'result' => self::http($this->hosts[$c])->request('POST', '/sites/' . rawurlencode($a['site_id']) . '/devices/' . rawurlencode($a['device_id']) . '/interfaces/ports/' . (int)$a['port'] . '/actions', ['action' => 'POWER_CYCLE']) ?: 'ok'];
             }],
            ['name' => 'unifi_guest_authorize', 'write' => true, 'description' => 'อนุมัติ guest ใน hotspot ให้เข้าเน็ตได้ (กำหนดเวลาเป็นนาทีได้)',
             'params' => $one + ['site_id' => ['string', 'site_id', true], 'client_id' => ['string', 'id ของ client (จาก unifi_clients)', true], 'minutes' => ['integer', 'อนุญาตกี่นาที (ไม่ระบุ = ตามค่า hotspot)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 $b = ['action' => 'AUTHORIZE_GUEST_ACCESS'];
                 if (!empty($a['minutes'])) $b['timeLimitMinutes'] = max(1, (int)$a['minutes']);
                 return ['console' => $c, 'result' => self::http($this->hosts[$c])->request('POST', '/sites/' . rawurlencode($a['site_id']) . '/clients/' . rawurlencode($a['client_id']) . '/actions', $b) ?: 'ok'];
             }],
            ['name' => 'unifi_guest_unauthorize', 'write' => true, 'description' => 'ยกเลิกสิทธิ์ guest ใน hotspot',
             'params' => $one + ['site_id' => ['string', 'site_id', true], 'client_id' => ['string', 'id ของ client', true]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 return ['console' => $c, 'result' => self::http($this->hosts[$c])->request('POST', '/sites/' . rawurlencode($a['site_id']) . '/clients/' . rawurlencode($a['client_id']) . '/actions', ['action' => 'UNAUTHORIZE_GUEST_ACCESS']) ?: 'ok'];
             }],
            ['name' => 'unifi_cloud_sites', 'write' => false, 'description' => 'site ทั้งหมดในบัญชี UI (Site Manager) พร้อมสถิติจำนวนอุปกรณ์/client',
             'fn' => fn() => self::cloudAll($this->cloudKey(), '/sites')],
            ['name' => 'unifi_wait_device', 'write' => false,
             'description' => 'รอจนอุปกรณ์ UniFi กลับมา ONLINE หลังรีสตาร์ท/อัปเดต/power-cycle (เช็กทุก 15 วินาที) — คืนผลว่ากลับมาหรือไม่ ใช้เวลาเท่าไร และ uptime ใหม่ · ใช้ทุกครั้งหลังสั่งรีสตาร์ทก่อนไปตัวถัดไป (ไม่ใช้กับเครื่องที่ออฟไลน์อยู่ก่อนสั่ง)',
             'params' => $one + ['site_id' => ['string', 'site_id (จาก unifi_devices)', true], 'device_id' => ['string', 'id ของอุปกรณ์', true],
                          'timeout_seconds' => ['integer', 'รอนานสุดกี่วินาที (ค่าเริ่มต้น 360, สูงสุด 900)', false],
                          'min_wait_seconds' => ['integer', 'รออย่างน้อยกี่วินาทีก่อนถือว่ากลับมาแล้ว (ค่าเริ่มต้น 45 — กันอ่านสถานะก่อนเครื่องเริ่มรีบูต)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a); $h = $this->hosts[$c];
                 $base = '/sites/' . rawurlencode($a['site_id']) . '/devices/' . rawurlencode($a['device_id']);
                 $timeout = max(60, min(900, (int)($a['timeout_seconds'] ?? 360)));
                 $min = max(0, min($timeout, (int)($a['min_wait_seconds'] ?? 45)));
                 return ['console' => $c] + Progress::poll($min, $timeout, 15, function (int $el) use ($h, $base) {
                     $d = (array)self::http($h)->request('GET', $base);
                     $st = strtoupper((string)($d['state'] ?? '?'));
                     $up = null;
                     if ($st === 'ONLINE') { try { $up = self::http($h)->request('GET', $base . '/statistics/latest')['uptimeSec'] ?? null; } catch (\Throwable) {} }
                     // ถือว่ากลับมาเมื่อ ONLINE และรีบูตภายใน ~15 นาทีที่ผ่านมา (uptime น้อย) หรืออ่าน uptime ไม่ได้
                     $rebooted = $st === 'ONLINE' && ($up === null || (int)$up <= $el + 900);
                     $msg = ($d['name'] ?? '') . ' ' . $st . ($up !== null ? " uptime {$up}s" : '') . ($st === 'ONLINE' && !$rebooted ? ' (ออนไลน์อยู่แต่ยังไม่ได้รีบูต — คำสั่งอาจยังไม่ถึงอุปกรณ์)' : '');
                     return [$rebooted, $msg, ['name' => $d['name'] ?? '', 'state' => $st, 'uptime_sec' => $up, 'ip' => $d['ipAddress'] ?? null]];
                 });
             }],
            ['name' => 'unifi_offline_since', 'write' => false,
             'description' => 'อุปกรณ์ UniFi ที่ออฟไลน์: เห็นครั้งล่าสุดเมื่อไร, ออฟไลน์มานานเท่าไร, ต่ออยู่กับสวิตช์ตัวไหนพอร์ตไหน + สรุปต่อ site (ทั้ง site ออฟไลน์ตั้งแต่เมื่อไร) — ใช้ตอบ "ออฟไลน์ไปเมื่อไร / ตั้งแต่เมื่อใด / หลุดตั้งแต่ตอนไหน" (since, last seen)',
             'params' => $all,
             'fn' => fn($a) => NetHosts::each(NetHosts::targets($this->hosts, $a, 'console', 'UniFi console'), 'console', function ($c) use ($a) {
                 $out = [];
                 foreach ($this->sites($c, $a) as $s) {
                     $ref = (string)($s['internalReference'] ?? 'default');
                     $devs = (array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/stat/device')['data'] ?? []);
                     $byMac = array_column($devs, 'name', 'mac');
                     $off = array_values(array_filter($devs, fn($d) => (int)($d['state'] ?? 0) !== 1));
                     $seen = array_filter(array_map(fn($d) => (int)($d['last_seen'] ?? 0), $off));
                     $list = array_map(function ($d) use ($byMac) {
                         $ls = (int)($d['last_seen'] ?? 0); $up = (array)($d['last_uplink'] ?? $d['uplink'] ?? []);
                         return ['name' => $d['name'] ?? $d['mac'], 'model' => $d['model'] ?? '', 'ip' => $d['ip'] ?? '', 'mac' => $d['mac'] ?? '',
                             'last_seen' => $ls ? date('Y-m-d H:i', $ls) : null, 'offline_for' => $ls ? self::ago(time() - $ls) : null,
                             'uplink' => !empty($up['uplink_mac']) ? (($byMac[$up['uplink_mac']] ?? $up['uplink_mac']) . (isset($up['uplink_remote_port']) ? ' port ' . $up['uplink_remote_port'] : '')) : null];
                     }, $off);
                     usort($list, fn($x, $y) => strcmp((string)$y['last_seen'], (string)$x['last_seen']));
                     $out[] = ['site' => $s['name'] ?? $ref, 'devices' => count($devs), 'offline' => count($off),
                         'all_offline' => $devs && count($off) === count($devs),
                         'latest_offline_at' => $seen ? date('Y-m-d H:i', max($seen)) : null, 'earliest_offline_at' => $seen ? date('Y-m-d H:i', min($seen)) : null,
                         // กลุ่มที่หลุดใกล้กัน (ภายใน 30 นาทีก่อนตัวสุดท้าย) = เหตุการณ์ล่าสุด เช่น ลิงก์/ไฟดับ
                         'recent_outage' => $seen ? ['at' => date('Y-m-d H:i', min(array_filter($seen, fn($t) => $t >= max($seen) - 1800))),
                             'devices' => count(array_filter($seen, fn($t) => $t >= max($seen) - 1800)), 'offline_for' => self::ago(time() - max($seen))] : null,
                         'offline_devices' => $list];
                 }
                 return $out;
             })],
            ['name' => 'unifi_events', 'write' => false,
             'description' => 'log ระบบของ UniFi (เช่น อุปกรณ์หลุด/กลับมา, รีสตาร์ท, PoE auto-recovery, admin เข้าใช้) ย้อนหลังตามชั่วโมง — ค้นคำได้ · type: all | device-alert | critical | admin-activity | client-alert | update',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'type' => ['string', 'ประเภท log (ค่าเริ่มต้น all)', false],
                          'hours' => ['integer', 'ย้อนหลังกี่ชั่วโมง (ค่าเริ่มต้น 24, สูงสุด 720)', false], 'search' => ['string', 'คำค้น เช่น ชื่ออุปกรณ์', false],
                          'limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 30)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 $sites = $this->sites($c, ['site' => $a['site'] ?? '']);
                 if (count($sites) !== 1) throw new \InvalidArgumentException('ต้องระบุ site');
                 $ref = (string)($sites[0]['internalReference'] ?? 'default');
                 $type = preg_match('/^[a-z-]{2,30}$/', (string)($a['type'] ?? '')) ? $a['type'] : 'all';
                 $hours = max(1, min(720, (int)($a['hours'] ?? 24)));
                 $limit = max(1, min(200, (int)($a['limit'] ?? 30)));
                 $q = mb_strtolower(trim((string)($a['search'] ?? '')));
                 $rows = [];
                 for ($page = 0; $page < 10 && count($rows) < $limit; $page++) {
                     $r = $this->legacy($c, 'POST', '/v2/api/site/' . rawurlencode($ref) . '/system-log/' . $type,
                         ['pageNumber' => $page, 'pageSize' => 100, 'timestampFrom' => (time() - $hours * 3600) * 1000, 'timestampTo' => time() * 1000]);
                     $data = (array)($r['data'] ?? (array_is_list($r) ? $r : []));
                     foreach ($data as $e) {
                         $msg = (string)($e['message'] ?? '');
                         if ($msg === '') $msg = preg_replace_callback('/\{(\w+)\}/', fn($m) => (string)($e['parameters'][$m[1]]['name'] ?? $e['parameters'][$m[1]]['id'] ?? $m[0]), (string)($e['message_raw'] ?? ''));
                         if ($q !== '' && !str_contains(mb_strtolower($msg . ' ' . ($e['event'] ?? '')), $q)) continue;
                         $ts = (int)($e['timestamp'] ?? $e['time'] ?? 0);
                         $rows[] = ['time' => $ts ? date('Y-m-d H:i', intdiv($ts, $ts > 1e11 ? 1000 : 1)) : null, 'category' => $e['category'] ?? '', 'event' => $e['event'] ?? $e['key'] ?? '', 'message' => $msg];
                         if (count($rows) >= $limit) break;
                     }
                     if (count($data) < 100) break;
                 }
                 return ['console' => $c, 'site' => $sites[0]['name'] ?? $ref, 'hours' => $hours, 'events' => $rows];
             }],
            ['name' => 'unifi_restart_batch', 'write' => true,
             'description' => 'รีสตาร์ทอุปกรณ์ UniFi หลายตัวแบบอัตโนมัติเป็นชุด: สั่งพร้อมกันไม่เกิน batch_size ตัว แล้วรอ เมื่อมีตัวกลับมาออนไลน์จึงสั่งตัวถัดไป ทำต่อเองจนครบโดยไม่ต้องถามผู้ใช้ (หยุดเองถ้าค้างเกิน max_stuck ตัว) — ใช้เมื่อผู้ใช้เลือกโหมดอัตโนมัติ · ข้ามเครื่องที่ออฟไลน์อยู่แล้ว · สวิตช์ต้องใส่ include_switches เพราะกระทบทั้งตึก',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true],
                          'devices' => ['string', 'ชื่อหรือ MAC คั่นด้วยจุลภาค (ไม่ใส่ = ใช้ตัวกรองด้านล่าง)', false],
                          'model' => ['string', 'กรองตามรุ่น เช่น UAP LR, U6+, AC Mesh', false], 'name_contains' => ['string', 'กรองตามชื่อ เช่น DOM', false],
                          'all_aps' => ['boolean', 'true = AP ทุกตัวที่ออนไลน์ใน site (ใช้เมื่อผู้ใช้สั่ง "ทุกตัว")', false],
                          'include_switches' => ['boolean', 'รวมสวิตช์ด้วย (สั่งหลัง AP ทั้งหมด) ค่าเริ่มต้น false', false],
                          'batch_size' => ['integer', 'สั่งพร้อมกันกี่ตัว (ค่าเริ่มต้น 2, สูงสุด 10)', false],
                          'timeout_per_device' => ['integer', 'รอแต่ละตัวนานสุดกี่วินาที (ค่าเริ่มต้น 600)', false],
                          'max_stuck' => ['integer', 'หยุดสั่งตัวใหม่เมื่อค้างครบกี่ตัว (ค่าเริ่มต้น 3)', false],
                          'power_cycle_stuck' => ['boolean', 'ตัวที่ค้างเกินเวลา ให้ power-cycle พอร์ต PoE ของสวิตช์ที่ต่ออยู่ 1 ครั้งแล้วรอต่อ (ค่าเริ่มต้น false)', false]],
             'fn' => fn($a) => $this->restartBatch($a)],
            ['name' => 'unifi_firmware_status', 'write' => false,
             'description' => 'firmware ของอุปกรณ์ UniFi และเวอร์ชันของ controller: เวอร์ชันปัจจุบัน, มีอัปเดตหรือไม่ (upgradable), เวอร์ชันที่จะอัปเดตเป็น — กรองเฉพาะที่อัปเดตได้ได้',
             'params' => $all + ['upgradable_only' => ['boolean', 'แสดงเฉพาะที่มี firmware ใหม่', false]],
             'fn' => function ($a) {
                 $r = NetHosts::each(NetHosts::targets($this->hosts, $a, 'console', 'UniFi console'), 'console', function ($c) use ($a) {
                     $rows = [];
                     foreach ($this->sites($c, $a) as $s) {
                         $ref = (string)($s['internalReference'] ?? 'default');
                         foreach ((array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/stat/device')['data'] ?? []) as $d) {
                             if (!empty($a['upgradable_only']) && empty($d['upgradable'])) continue;
                             $rows[] = ['site' => $s['name'] ?? $ref, 'site_ref' => $ref, 'name' => $d['name'] ?? '', 'model' => $d['model'] ?? '', 'mac' => $d['mac'] ?? '',
                                 'state' => (int)($d['state'] ?? 0) === 1 ? 'online' : 'offline', 'version' => $d['version'] ?? '',
                                 'upgradable' => !empty($d['upgradable']), 'upgrade_to' => $d['upgrade_to_firmware'] ?? null];
                         }
                     }
                     return $rows;
                 });
                 $ctrl = [];
                 foreach (NetHosts::targets($this->hosts, $a, 'console', 'UniFi console') as $c) {
                     try {
                         $si = (array)(($this->legacy($c, 'GET', '/api/s/default/stat/sysinfo')['data'] ?? [])[0] ?? []);
                         $ctrl[$c] = ['network_version' => $si['version'] ?? null, 'update_available' => $si['update_available'] ?? null, 'update_downloaded' => $si['update_downloaded'] ?? null];
                     } catch (\Throwable $e) { $ctrl[$c] = 'อ่านไม่ได้: ' . mb_substr($e->getMessage(), 0, 120); }
                 }
                 return ['controller' => $ctrl, 'devices' => $r];
             }],
            ['name' => 'unifi_device_upgrade', 'write' => true,
             'description' => 'อัปเดต firmware อุปกรณ์ UniFi หนึ่งตัวเป็นเวอร์ชันที่ controller แนะนำ — อุปกรณ์จะรีบูต (ผู้ใช้ที่ต่ออยู่หลุด 2–5 นาที) ทำได้เฉพาะตัวที่ upgradable=true — แจ้งผู้ใช้ก่อนขออนุมัติ · หลังสั่งให้เรียก unifi_wait_device (timeout_seconds 600) — การอัปเดตใช้ 3–10 นาที',
             'params' => $one + ['site' => ['string', 'ชื่อ site หรือ site_ref (จาก unifi_firmware_status)', true], 'mac' => ['string', 'MAC ของอุปกรณ์', true]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 [$ref, $dev] = $this->legacyDevice($c, $a);
                 if (empty($dev['upgradable'])) throw new \InvalidArgumentException('อุปกรณ์นี้ไม่มี firmware ใหม่ (upgradable=false) — ไม่ได้สั่งอะไร');
                 if ((int)($dev['state'] ?? 0) !== 1) throw new \InvalidArgumentException('อุปกรณ์ออฟไลน์อยู่ — สั่งอัปเดตไม่ได้');
                 $this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/cmd/devmgr', ['cmd' => 'upgrade', 'mac' => $dev['mac']]);
                 return ['console' => $c, 'device' => $dev['name'] ?? $dev['mac'], 'from' => $dev['version'] ?? '', 'to' => $dev['upgrade_to_firmware'] ?? '(ตาม controller)', 'result' => 'สั่งอัปเดตแล้ว อุปกรณ์จะรีบูตเองเมื่อติดตั้งเสร็จ'];
             }],
            ['name' => 'unifi_device_locate', 'write' => true, 'description' => 'สั่งไฟ LED ของอุปกรณ์ UniFi กระพริบ เพื่อหาตัวเครื่องจริง (on = เริ่ม, off = หยุด) — ไม่กระทบผู้ใช้',
             'params' => $one + ['site' => ['string', 'ชื่อ site หรือ site_ref', true], 'mac' => ['string', 'MAC ของอุปกรณ์', true], 'on' => ['boolean', 'true = กระพริบ, false = หยุด (ค่าเริ่มต้น true)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 [$ref, $dev] = $this->legacyDevice($c, $a);
                 $on = $a['on'] ?? true;
                 $this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/cmd/devmgr', ['cmd' => $on ? 'set-locate' : 'unset-locate', 'mac' => $dev['mac']]);
                 return ['console' => $c, 'device' => $dev['name'] ?? $dev['mac'], 'locate' => (bool)$on];
             }],
            ['name' => 'unifi_cloud_overview', 'write' => false, 'description' => 'ภาพรวมจาก UniFi Site Manager (cloud): ทุก console, site และอุปกรณ์ในบัญชี UI รวมตัวที่ออฟไลน์',
             'fn' => function () {
                 $k = $this->cloudKey();
                 $hosts = array_map(fn($h) => ['id' => $h['id'] ?? '', 'name' => $h['reportedState']['name'] ?? $h['reportedState']['hostname'] ?? '', 'type' => $h['type'] ?? '',
                     'ip' => $h['ipAddress'] ?? '', 'state' => $h['reportedState']['state'] ?? '', 'firmware' => $h['reportedState']['version'] ?? ''], self::cloudAll($k, '/hosts'));
                 $devices = [];
                 foreach (self::cloudAll($k, '/devices') as $g) foreach ((array)($g['devices'] ?? []) as $d) {
                     $devices[] = ['host' => $g['hostName'] ?? '', 'name' => $d['name'] ?? '', 'model' => $d['model'] ?? '', 'ip' => $d['ip'] ?? '', 'mac' => $d['mac'] ?? '',
                         'status' => $d['status'] ?? '', 'firmware' => $d['version'] ?? '', 'update' => $d['firmwareStatus'] ?? ''];
                 }
                 return ['consoles' => $hosts, 'devices' => $devices,
                     'offline' => array_values(array_filter($devices, fn($d) => strtolower((string)$d['status']) !== 'online'))];
             }],
        ];
    }
}
