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
    use UnifiExtra, UnifiRf, UnifiVlan, UnifiRadio;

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
     * จำนวนผู้ใช้พร้อมกันที่แนะนำต่อ AP (ใช้งานลื่น ไม่ใช่ขีดจำกัดของฮาร์ดแวร์ที่ spec บอก 250–500+)
     * เป็นค่าประมาณสำหรับงานทั่วไปในสถานศึกษา — ปรับได้ใน config: 'UNIFI_AP_CAPACITY' => ['U7LR' => 50, 'U6 Lite' => 70]
     */
    private const AP_CAP = [
        'U7LT' => 30, 'U7LR' => 40, 'U7MSH' => 30, 'U7IW' => 30, 'U7IWP' => 30, 'U7PG2' => 60, 'U7MP' => 60,
        'U7NHD' => 75, 'UFLHD' => 75, 'U7HD' => 100, 'U7SHD' => 100, 'UCXG' => 75,
        'UAL6' => 60, 'UALR6' => 80, 'UALR6v2' => 80, 'UALR6v3' => 80, 'U6M' => 60, 'U6IW' => 60, 'U6EXT' => 40,
        'UAP6MP' => 100, 'UAE6' => 150, 'UAPA6A4' => 80,
    ];

    private function apCapacity(array $d): int
    {
        $code = (string)($d['model'] ?? ''); $name = self::modelName($d);
        foreach ((array)$this->c->get('UNIFI_AP_CAPACITY', []) as $k => $v) {
            if ((int)$v > 0 && (strcasecmp((string)$k, $code) === 0 || strcasecmp((string)$k, $name) === 0)) return (int)$v;
        }
        if (isset(self::AP_CAP[$code])) return self::AP_CAP[$code];
        // รุ่นที่ไม่อยู่ในตาราง: เดาจากรุ่น WiFi ในชื่อ
        return match (true) {
            (bool)preg_match('/^U7\b|U7 /i', $name) => 120,
            (bool)preg_match('/Enterprise|Pro/i', $name) => 100,
            (bool)preg_match('/^U6|WiFi ?6/i', $name) => 70,
            default => 40,
        };
    }

    /**
     * API แบบดั้งเดิมของ UniFi Network (/proxy/network/api/...) — ใช้ X-API-KEY เดียวกันได้บน UniFi OS รุ่นใหม่
     * ใช้เฉพาะสิ่งที่ Network API ทางการยังไม่มี (firmware, locate)
     */
    private function legacy(string $c, string $method, string $path, ?array $body = null): array
    {
        $h = $this->hosts[$c];
        $base = $h['url'] . (str_starts_with($h['path'], '/proxy/network') ? '/proxy/network' : '');
        $http = new HttpClient($base, ['X-API-KEY: ' . $h['api_key'], 'Accept: application/json'], $h['verify_ssl']);
        for ($try = 0; ; $try++) {
            try { $r = $http->request($method, $path, $body); break; }
            catch (\RuntimeException $e) {
                // controller ตอบ 502/503/504 ชั่วคราวเมื่อรับงานหนัก (เช่น stat/sta ทั้ง site) — อ่านซ้ำได้สูงสุด 2 ครั้ง · คำสั่งแก้ไขไม่ส่งซ้ำ
                $read = $method === 'GET' || ($method === 'POST' && preg_match('#/stat/|/system-log/#', $path));
                if (!$read || $try >= 2 || !preg_match('/^HTTP 50[234]\b/', $e->getMessage())) throw $e;
                usleep(($try + 1) * 1500000);
            }
        }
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

    // ------------------------------------------------- ตั้งค่า WiFi / วิทยุ (legacy API)
    private const RATES_2G = [1000, 2000, 5500, 6000, 9000, 11000, 12000, 18000, 24000, 36000, 48000, 54000];
    private const RATES_5G = [6000, 9000, 12000, 18000, 24000, 36000, 48000, 54000];
    private const BAND = ['2g' => 'ng', '5g' => 'na', '6g' => '6e'];

    /** site_ref ของ site เดียว (ต้องระบุ site ถ้ามีหลาย site) */
    private function siteRef(string $c, array $a): array
    {
        $sites = $this->sites($c, ['site' => $a['site'] ?? '']);
        if (count($sites) !== 1) throw new \InvalidArgumentException('ต้องระบุ site: ' . implode(', ', array_column($sites, 'name')));
        return [(string)($sites[0]['internalReference'] ?? 'default'), (string)($sites[0]['name'] ?? '')];
    }

    /** AP group ของ site: ชื่อ => [mac, …] */
    private function apGroups(string $c, string $ref, ?string &$err = null): array
    {
        $out = [];
        foreach ($this->apGroupRows($c, $ref, $err) as $g) $out[(string)$g['name']] = array_map('strtolower', (array)($g['device_macs'] ?? []));
        return $out;
    }

    /**
     * เลือก AP เป้าหมาย: macs (คั่นด้วย ,) / ap_group / name_contains / all=true — ต้องระบุอย่างน้อยหนึ่งอย่าง กันแก้ทั้ง site โดยไม่ตั้งใจ
     * @return list<array> อุปกรณ์จาก stat/device (เฉพาะ AP)
     */
    private function targetAps(string $c, string $ref, array $a, bool $requireFilter = true): array
    {
        $aps = array_values(array_filter((array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/stat/device')['data'] ?? []),
            fn($d) => ($d['type'] ?? '') === 'uap'));
        $macs = array_filter(array_map(fn($m) => strtolower(preg_replace('/[^0-9a-fA-F]/', '', $m) ?? ''), explode(',', (string)($a['macs'] ?? ''))));
        $group = trim((string)($a['ap_group'] ?? ''));
        $name = mb_strtolower(trim((string)($a['name_contains'] ?? '')));
        if ($requireFilter && !$macs && $group === '' && $name === '' && empty($a['all'])) {
            throw new \InvalidArgumentException('ต้องเลือก AP: macs, ap_group, name_contains หรือ all=true (ทั้ง site)');
        }
        $inGroup = null;
        if ($group !== '') {
            $groups = $this->apGroups($c, $ref, $gerr);
            if (!isset($groups[$group])) throw new \InvalidArgumentException("ไม่พบ AP group \"$group\" — มี: " . (implode(', ', array_keys($groups)) ?: '(ไม่มี)') . ($gerr ? " (อ่าน AP group ไม่ได้: $gerr)" : ''));
            $inGroup = array_flip(array_map(fn($m) => str_replace(':', '', $m), $groups[$group]));
        }
        $sel = array_values(array_filter($aps, function ($d) use ($macs, $inGroup, $name) {
            $m = str_replace(':', '', strtolower((string)($d['mac'] ?? '')));
            if ($macs && !in_array($m, $macs, true)) return false;
            if ($inGroup !== null && !isset($inGroup[$m])) return false;
            if ($name !== '' && !str_contains(mb_strtolower((string)($d['name'] ?? '')), $name)) return false;
            return true;
        }));
        if (!$sel) throw new \InvalidArgumentException('ไม่พบ AP ตามเงื่อนไข');
        return $sel;
    }

    /** ค่าวิทยุที่อ่านง่ายของ AP หนึ่งตัว */
    private static function radioView(array $d): array
    {
        $r = [];
        foreach ((array)($d['radio_table'] ?? []) as $x) {
            $band = array_search($x['radio'] ?? '', self::BAND, true) ?: ($x['radio'] ?? '?');
            $r[$band] = ['channel' => $x['channel'] ?? 'auto', 'width_mhz' => (int)($x['ht'] ?? 0), 'tx_power_mode' => $x['tx_power_mode'] ?? 'auto',
                'tx_power_dbm' => $x['tx_power'] ?? null, 'min_rssi' => !empty($x['min_rssi_enabled']) ? (int)($x['min_rssi'] ?? 0) : 'off'];
        }
        return ['name' => $d['name'] ?? $d['mac'], 'mac' => $d['mac'] ?? '', 'model' => self::modelName($d), 'online' => (int)($d['state'] ?? 0) === 1,
            'mesh_enabled' => (bool)($d['mesh_sta_vap_enabled'] ?? false), 'band_steering' => (string)($d['bandsteering_mode'] ?? 'off'), 'radios' => $r];
    }

    /** คำนวณ radio_table ใหม่ตามพารามิเตอร์ → [radio_table ใหม่, รายการเปลี่ยน] */
    private static function radioPlan(array $d, array $a): array
    {
        $bands = match ((string)($a['band'] ?? 'both')) { '2g' => ['ng'], '5g' => ['na'], 'both', '' => ['ng', 'na'], default => throw new \InvalidArgumentException('band ต้องเป็น 2g, 5g หรือ both') };
        $table = (array)($d['radio_table'] ?? []);
        $changes = [];
        foreach ($table as $i => $x) {
            $rd = (string)($x['radio'] ?? '');
            if (!in_array($rd, $bands, true)) continue;
            $label = $rd === 'ng' ? '2g' : '5g';
            $set = function (string $k, mixed $v, string $what) use (&$table, $i, &$changes, $label, $x) {
                $old = $x[$k] ?? null;
                if ((string)$old === (string)$v) return;
                $table[$i][$k] = $v;
                $changes[] = "$label $what: " . ($old === null || $old === '' ? '-' : (is_bool($old) ? ($old ? 'on' : 'off') : $old)) . ' → ' . (is_bool($v) ? ($v ? 'on' : 'off') : $v);
            };
            if (isset($a['tx_power_mode']) && $a['tx_power_mode'] !== '') {
                $m = strtolower((string)$a['tx_power_mode']);
                if ($m === 'disabled') throw new \InvalidArgumentException('ปิดคลื่นให้ใช้ unifi_radio_enable (radio_2g_enabled/radio_5g_enabled=false) — มีคำเตือน client/mesh/รุ่นคลื่นเดียว และเก็บ tx power เดิมไว้เปิดคืน');
                if (!in_array($m, ['auto', 'high', 'medium', 'low'], true)) throw new \InvalidArgumentException('tx_power_mode ต้องเป็น auto, high, medium หรือ low (ปิดคลื่นใช้ unifi_radio_enable)');
                if (($x['tx_power_mode'] ?? '') === 'disabled') $changes[] = "$label: คลื่นนี้ถูกปิดอยู่ (disabled) — ตั้ง tx power จะเปิดคลื่นนี้กลับมา";
                $set('tx_power_mode', $m, 'tx power');
            }
            if (isset($a['width']) && $a['width'] !== '') {
                $w = (int)$a['width'];
                $ok = $rd === 'ng' ? [20, 40] : [20, 40, 80, 160];
                if (!in_array($w, $ok, true)) throw new \InvalidArgumentException("ความกว้างช่อง $w MHz ใช้กับ $label ไม่ได้ (ได้: " . implode('/', $ok) . ')');
                $set('ht', (string)$w, 'width');
            }
            $ch = $rd === 'ng' ? ($a['channel_2g'] ?? null) : ($a['channel_5g'] ?? null);
            if ($ch !== null && $ch !== '') {
                $ch = strtolower((string)$ch) === 'auto' ? 'auto' : (int)$ch;
                if ($rd === 'ng' && $ch !== 'auto' && ($ch < 1 || $ch > 13)) throw new \InvalidArgumentException('ช่อง 2.4 GHz ต้องเป็น 1–13 หรือ auto');
                $set('channel', $ch, 'channel');
            }
            $rssi = $rd === 'ng' ? ($a['min_rssi_2g'] ?? null) : ($a['min_rssi_5g'] ?? null);
            if ($rssi !== null && $rssi !== '') {
                $v = (int)$rssi;
                if ($v === 0) $set('min_rssi_enabled', false, 'min RSSI');
                else {
                    if ($v > -60 || $v < -94) throw new \InvalidArgumentException('min RSSI ควรอยู่ระหว่าง -94 ถึง -60 dBm (0 = ปิด)');
                    $set('min_rssi_enabled', true, 'min RSSI on');
                    $set('min_rssi', $v, 'min RSSI dBm');
                }
            }
        }
        $mesh = null;
        if (isset($a['mesh_enabled']) && $a['mesh_enabled'] !== '' && (bool)$a['mesh_enabled'] !== (bool)($d['mesh_sta_vap_enabled'] ?? false)) {
            $mesh = (bool)$a['mesh_enabled'];
            $changes[] = 'mesh uplink: ' . (($d['mesh_sta_vap_enabled'] ?? false) ? 'on' : 'off') . ' → ' . ($mesh ? 'on' : 'off');
        }
        $extra = [];
        if ($mesh !== null) $extra['mesh_sta_vap_enabled'] = $mesh;
        if (isset($a['band_steering']) && $a['band_steering'] !== '') {
            $bs = strtolower((string)$a['band_steering']);
            if (!in_array($bs, ['off', 'equal', 'prefer_5g'], true)) throw new \InvalidArgumentException('band_steering ต้องเป็น off, equal หรือ prefer_5g');
            $old = (string)($d['bandsteering_mode'] ?? 'off');
            if ($old !== $bs) { $extra['bandsteering_mode'] = $bs; $changes[] = "band steering: $old → $bs"; }
        }
        return [$table, $changes, $extra];
    }

    /** แผน/ผลการตั้งค่าวิทยุ (apply=false = ดูอย่างเดียว) */
    private function radioApply(array $a, bool $apply): array
    {
        $c = $this->pick($a);
        [$ref, $site] = $this->siteRef($c, $a);
        $out = []; $items = [];
        foreach ($this->targetAps($c, $ref, $a) as $d) {
            [$table, $changes, $extra] = self::radioPlan($d, $a);
            $row = ['ap' => $d['name'] ?? $d['mac'], 'mac' => $d['mac'], 'changes' => $changes ?: ['(ไม่มีอะไรเปลี่ยน)']];
            if ($apply && $changes) {
                // ส่ง radio_table ทั้งชุดตามที่ controller คืนมา เปลี่ยนเฉพาะค่าที่ขอ (แบบเดียวกับหน้าเว็บ UniFi) — ไม่ตัดฟิลด์ทิ้ง กันค่าอื่นถูกรีเซ็ต
                $body = ['radio_table' => array_values($table)] + $extra;
                try {
                    $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/device/' . rawurlencode((string)$d['_id']), $body);
                    $row['result'] = 'ok';
                    $items[] = ['kind' => 'device', '_id' => (string)$d['_id'], 'mac' => $d['mac'], 'name' => $d['name'] ?? $d['mac'],
                        'before' => array_intersect_key($d, $body) + ['radio_table' => array_values((array)($d['radio_table'] ?? []))], 'after' => $body];
                } catch (\Throwable $e) { $row['result'] = 'error: ' . $e->getMessage(); }
            }
            $out[] = $row;
        }
        $n = count(array_filter($out, fn($r) => ($r['changes'][0] ?? '') !== '(ไม่มีอะไรเปลี่ยน)'));
        return ['console' => $c, 'site' => $site, 'ap_count' => count($out), 'ap_changing' => $n]
            + ($apply && $items ? ['change_id' => $this->recordChange('unifi_radio_set', $c, $ref, $site, $items, ['args' => array_diff_key($a, ['confirm' => 1])])] : [])
            + ['note' => $apply ? 'AP ที่เปลี่ยนค่าจะ provision ใหม่ — client บนวิทยุนั้นหลุดประมาณ 10–60 วินาที · ย้อนด้วย unifi_change_revert' : 'แผนเท่านั้น ยังไม่ได้เปลี่ยน', 'aps' => $out];
    }

    /** หา WLAN ด้วยชื่อหรือ _id */
    private function wlan(string $c, string $ref, string $q): array
    {
        $all = (array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/rest/wlanconf')['data'] ?? []);
        foreach ($all as $w) if (($w['_id'] ?? '') === $q || strcasecmp((string)($w['name'] ?? ''), $q) === 0) return $w;
        throw new \InvalidArgumentException("ไม่พบ SSID \"$q\" — มี: " . implode(', ', array_column($all, 'name')));
    }

    private function wlanApply(array $a, bool $apply): array
    {
        $c = $this->pick($a);
        [$ref, $site] = $this->siteRef($c, $a);
        $w = $this->wlan($c, $ref, (string)($a['ssid'] ?? ''));
        $body = []; $changes = [];
        $put = function (string $k, mixed $v, string $what) use (&$body, &$changes, $w) {
            $old = $w[$k] ?? null;
            if (json_encode($old) === json_encode($v)) return;
            $body[$k] = $v;
            $fmt = fn($x) => is_array($x) ? implode('+', $x) : (is_bool($x) ? ($x ? 'on' : 'off') : (string)($x ?? '-'));
            $changes[] = "$what: " . $fmt($old) . ' → ' . $fmt($v);
        };
        if (isset($a['bands']) && $a['bands'] !== '') {
            $b = match ((string)$a['bands']) { '2g' => ['2g'], '5g' => ['5g'], 'both' => ['2g', '5g'], default => throw new \InvalidArgumentException('bands ต้องเป็น 2g, 5g หรือ both') };
            $put('wlan_bands', $b, 'คลื่น');
            $put('wlan_band', count($b) === 2 ? 'both' : $b[0], 'wlan_band');
        }
        foreach (['2g' => ['ng', self::RATES_2G], '5g' => ['na', self::RATES_5G]] as $band => [$k, $rates]) {
            $v = $a["min_rate_{$band}_mbps"] ?? null;
            if ($v === null || $v === '') continue;
            $kbps = (int)round((float)$v * 1000);
            if ($kbps === 0) { $put("minrate_{$k}_enabled", false, "min data rate $band"); continue; }
            if (!in_array($kbps, $rates, true)) throw new \InvalidArgumentException("min data rate $band ต้องเป็น " . implode(', ', array_map(fn($r) => $r / 1000, $rates)) . ' Mbps (0 = ปิด)');
            $put('minrate_setting_preference', 'manual', 'min rate โหมด');
            $put("minrate_{$k}_enabled", true, "min data rate $band");
            $put("minrate_{$k}_data_rate_kbps", $kbps, "min data rate $band (kbps)");
        }
        foreach (['enabled' => 'เปิดใช้ SSID', 'bss_transition' => 'BSS transition (802.11v)', 'fast_roaming_enabled' => 'fast roaming (802.11r)', 'hide_ssid' => 'ซ่อน SSID'] as $k => $what) {
            if (isset($a[$k]) && $a[$k] !== '') $put($k, (bool)$a[$k], $what);
        }
        foreach (['client_isolation' => ['l2_isolation', 'client isolation'], 'multicast_enhancement' => ['mcastenhance_enabled', 'multicast enhancement']] as $p => [$k, $what]) {
            if (isset($a[$p]) && $a[$p] !== '') $put($k, (bool)$a[$p], $what);
        }
        $res = ['console' => $c, 'site' => $site, 'ssid' => $w['name'], 'changes' => $changes ?: ['(ไม่มีอะไรเปลี่ยน)']];
        if ($apply && $body) {
            $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/wlanconf/' . rawurlencode((string)$w['_id']), $body);
            $res['result'] = 'ok — AP ที่ปล่อย SSID นี้จะ provision ใหม่ client หลุดสั้น ๆ';
            $before = []; foreach ($body as $k => $v) $before[$k] = $w[$k] ?? null;
            $res['change_id'] = $this->recordChange('unifi_wlan_set', $c, $ref, $site, [['kind' => 'wlan', '_id' => (string)$w['_id'], 'name' => $w['name'] ?? '', 'before' => $before, 'after' => $body]], ['ssid' => $w['name'] ?? '']);
        } else $res['note'] = $apply ? 'ไม่มีอะไรต้องเปลี่ยน' : 'แผนเท่านั้น ยังไม่ได้เปลี่ยน';
        return $res;
    }

    private function igmpApply(array $a, bool $apply): array
    {
        $c = $this->pick($a);
        [$ref, $site] = $this->siteRef($c, $a);
        $all = (array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/rest/networkconf')['data'] ?? []);
        $q = (string)($a['network'] ?? '');
        $n = null;
        foreach ($all as $x) if (($x['_id'] ?? '') === $q || strcasecmp((string)($x['name'] ?? ''), $q) === 0) $n = $x;
        if (!$n) throw new \InvalidArgumentException("ไม่พบ network \"$q\" — มี: " . implode(', ', array_column($all, 'name')));
        $want = (bool)($a['enabled'] ?? false);
        $old = (bool)($n['igmp_snooping'] ?? false);
        $res = ['console' => $c, 'site' => $site, 'network' => $n['name'], 'igmp_snooping' => ($old ? 'on' : 'off') . ' → ' . ($want ? 'on' : 'off')];
        if ($old === $want) return $res + ['note' => 'ค่าตรงอยู่แล้ว ไม่ต้องเปลี่ยน'];
        if (!$apply) return $res + ['note' => 'แผนเท่านั้น ยังไม่ได้เปลี่ยน'];
        $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/networkconf/' . rawurlencode((string)$n['_id']), ['igmp_snooping' => $want]);
        return $res + ['result' => 'ok — สวิตช์/gateway จะ provision ใหม่'];
    }

    private function meshApply(array $a, bool $apply): array
    {
        $c = $this->pick($a);
        [$ref, $site] = $this->siteRef($c, $a);
        $set = null;
        foreach ((array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/get/setting')['data'] ?? []) as $s) if (($s['key'] ?? '') === 'connectivity') $set = $s;
        if (!$set) throw new \RuntimeException('ไม่พบค่า Wireless Meshing (connectivity) ใน site นี้');
        $want = (bool)($a['enabled'] ?? false);
        $res = ['console' => $c, 'site' => $site, 'wireless_meshing' => (!empty($set['enabled']) ? 'on' : 'off') . ' → ' . ($want ? 'on' : 'off')];
        if ((bool)($set['enabled'] ?? false) === $want) return $res + ['note' => 'ค่าตรงอยู่แล้ว ไม่ต้องเปลี่ยน'];
        if (!$apply) return $res + ['note' => 'แผนเท่านั้น — ' . ($want ? '' : 'ก่อนปิด ตรวจว่าไม่มี AP ที่ต่อแบบ mesh อยู่ (unifi_radio_settings ดู uplink) ไม่อย่างนั้น AP นั้นจะหลุด')];
        $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/setting/connectivity/' . rawurlencode((string)$set['_id']), ['enabled' => $want]);
        return $res + ['result' => 'ok'];
    }

    // ---------------------------------------------------------------- tools
    /**
     * ข้อมูลผังเครือข่ายของ console หนึ่งตัว (หน้า admin › ผังเครือข่าย) — แยกตาม site
     * uplink.tx/rx_bytes-r = อัตราส่งขึ้น / รับจากอุปกรณ์แม่ (byte/s)
     */
    public function topology(string $c): array
    {
        return array_map(fn($s) => $this->topologySite($c, $s['ref'], $s['name']), $this->topologySites($c));
    }

    /** รายชื่อ site ของ console (ref + ชื่อ) — ใช้แบ่งการดึงผังทีละ site */
    public function topologySites(string $c): array
    {
        return array_map(fn($s) => ['ref' => (string)($s['internalReference'] ?? 'default'), 'name' => (string)($s['name'] ?? $s['internalReference'] ?? 'default')], $this->sites($c, []));
    }

    /** ผังของ site เดียว */
    public function topologySite(string $c, string $ref, string $name): array
    {
        $kind = fn(string $t) => match ($t) { 'uap' => 'ap', 'usw' => 'switch', 'ugw', 'udm', 'uxg' => 'gateway', default => 'other' };
        {
            $devs = [];
            // client WiFi ต่อ AP (ชื่อ, SSID, คลื่น, สัญญาณ) — แสดงใน tooltip ของ AP บนผัง
            $sta = []; $wired = [];
            try {
                foreach ((array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/stat/sta')['data'] ?? []) as $x) {
                    // เครื่องที่เสียบสายกับสวิตช์ UniFi: MAC → [สวิตช์, พอร์ต] — ใช้โยงอุปกรณ์ยี่ห้ออื่น (เช่น AP/สวิตช์ Omada) เข้าผัง
                    if (!empty($x['is_wired']) && !empty($x['sw_mac']) && !empty($x['mac'])) $wired[strtolower((string)$x['mac'])] = [strtolower((string)$x['sw_mac']), (int)($x['sw_port'] ?? 0)];
                    if (!empty($x['is_wired']) || empty($x['ap_mac'])) continue;
                    $sta[strtolower((string)$x['ap_mac'])][] = ['name' => (string)(($x['name'] ?? '') ?: ($x['hostname'] ?? '') ?: ($x['mac'] ?? '')), 'ip' => (string)($x['ip'] ?? ''),
                        'ssid' => (string)($x['essid'] ?? ''), 'band' => ['ng' => '2.4G', 'na' => '5G', '6e' => '6G'][$x['radio'] ?? ''] ?? (string)($x['radio'] ?? ''),
                        'signal' => isset($x['signal']) ? (int)$x['signal'] : null];
                }
            } catch (\Throwable) {}
            foreach ((array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/stat/device')['data'] ?? []) as $d) {
                $up = (array)($d['uplink'] ?? []);
                $ports = (array)($d['port_table'] ?? []);
                $devs[] = [
                    'mac' => strtolower((string)($d['mac'] ?? '')), 'name' => (string)(($d['name'] ?? '') ?: ($d['model'] ?? $d['mac'] ?? '?')),
                    'kind' => $kind((string)($d['type'] ?? '')), 'model' => (string)($d['model'] ?? ''), 'model_name' => self::modelName($d), 'ip' => (string)($d['ip'] ?? ''),
                    'cap' => ($d['type'] ?? '') === 'uap' ? $this->apCapacity($d) : null,
                    'online' => (int)($d['state'] ?? 0) === 1, 'clients' => (int)($d['num_sta'] ?? 0), 'version' => (string)($d['version'] ?? ''),
                    'uptime' => (int)($d['uptime'] ?? 0), 'last_seen' => (int)($d['last_seen'] ?? 0),
                    'client_list' => $sta[strtolower((string)($d['mac'] ?? ''))] ?? [],
                    'ports_up' => count(array_filter($ports, fn($p) => !empty($p['up']))), 'ports' => count($ports),
                    'uplink' => [
                        'mac' => strtolower((string)($up['uplink_mac'] ?? '')), 'port' => (int)($up['uplink_remote_port'] ?? 0),
                        'wireless' => ($up['type'] ?? '') === 'wireless', 'speed' => (int)($up['speed'] ?? 0),
                        'tx_bps' => (int)round((float)($up['tx_bytes-r'] ?? 0) * 8), 'rx_bps' => (int)round((float)($up['rx_bytes-r'] ?? 0) * 8),
                    ],
                ];
            }
            return ['name' => $name, 'ref' => $ref, 'devices' => $devs, 'wired' => $wired];
        }
    }

    public function tools(): array
    {
        $names = NetHosts::names($this->hosts);
        $one = ['console' => ['string', "ชื่อ UniFi console: $names (มีตัวเดียวไม่ต้องระบุ)", false]];
        $all = ['console' => ['string', "ชื่อ UniFi console: $names (ไม่ระบุ = ทุกตัว)", false],
                'site' => ['string', 'ชื่อ site (ไม่ระบุ = ทุก site)', false]];
        return array_merge([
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
            ['name' => 'unifi_client_find', 'write' => false, 'description' => 'หาเครื่องหนึ่งด้วย MAC/IP/ชื่อ ในทุก console/site — บอกชนิด (สาย/WiFi) และอุปกรณ์ที่ต่ออยู่ · เครื่อง WiFi มี wifi: คลื่น/ช่อง/สัญญาณ, wifi_gen, supports_5g/supports_6g (true = เห็นบนคลื่นนั้นจริง, ไม่มีค่า = ไม่รู้), bands_seen/aps_seen ใน history_hours ชั่วโมงล่าสุด',
             'params' => ['query' => ['string', 'MAC / IP / ชื่อเครื่อง', true], 'history_hours' => ['integer', 'ดูคลื่น/AP ที่เคยต่อย้อนหลังกี่ชั่วโมง (ค่าเริ่มต้น 24, 0 = ไม่ดู)', false]],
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
                 // WiFi: เติมคลื่น/สัญญาณ/รุ่น WiFi และคลื่นที่เคยต่อ จาก legacy API (stat/sta + event log)
                 $sta = []; $hours = max(0, min(168, (int)($a['history_hours'] ?? 24)));
                 foreach ($items as &$it) {
                     $mac = strtolower((string)($it['macAddress'] ?? ''));
                     if ($mac === '' || strtoupper((string)($it['type'] ?? '')) === 'WIRED') continue;
                     $key = $it['console'] . '|' . $it['site_id'];
                     if (!isset($sta[$key])) {
                         $sta[$key] = ['rows' => [], 'hist' => []];
                         try {
                             $ref = '';
                             foreach ($this->sites($it['console'], []) as $s) if (($s['id'] ?? '') === $it['site_id']) $ref = (string)($s['internalReference'] ?? 'default');
                             if ($ref !== '') {
                                 foreach ($this->ls($it['console'], $ref, '/stat/sta') as $x) $sta[$key]['rows'][strtolower((string)($x['mac'] ?? ''))] = $x;
                                 $apn = []; foreach ($this->ls($it['console'], $ref, '/stat/device') as $d) $apn[strtolower((string)($d['mac'] ?? ''))] = (string)(($d['name'] ?? '') ?: $d['mac']);
                                 [$sta[$key]['hist'], $sta[$key]['err']] = $this->bandHistory($it['console'], $ref, $hours, $apn);
                             }
                         } catch (\Throwable) {}
                     }
                     $x = $sta[$key]['rows'][$mac] ?? null;
                     $cap = self::clientCaps($x ?? [], $sta[$key]['hist'][$mac] ?? []);
                     $it['wifi'] = array_filter(['band' => $x ? self::bandKey((string)($x['radio'] ?? '')) : null, 'channel' => $x['channel'] ?? null, 'ssid' => $x['essid'] ?? null,
                         'signal_dbm' => $x['signal'] ?? null, 'satisfaction' => $x['satisfaction'] ?? null] + $cap + (!empty($sta[$key]['err']) ? ['history_error' => $sta[$key]['err']] : []), fn($v) => $v !== null && $v !== []);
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
            ['name' => 'unifi_radio_settings', 'write' => false,
             'description' => 'ค่าวิทยุของ AP UniFi ใน site: ช่อง, ความกว้างช่อง, tx power, min RSSI, เปิด/ปิด (enabled: on/off/partial จาก wlan_overrides) ต่อคลื่น (2g/5g), AP group ของแต่ละ AP, mesh uplink, uplink จริง (สาย/mesh) และ Wireless Meshing ของ site — ใช้ก่อน unifi_radio_set · กรองด้วย ap_group / name_contains / macs ได้',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'ap_group' => ['string', 'ชื่อ AP group', false], 'name_contains' => ['string', 'ส่วนของชื่อ AP', false], 'macs' => ['string', 'MAC คั่นด้วย ,', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 [$ref, $site] = $this->siteRef($c, $a);
                 $mesh = null;
                 foreach ((array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/get/setting')['data'] ?? []) as $s) if (($s['key'] ?? '') === 'connectivity') $mesh = !empty($s['enabled']);
                 $grows = $this->apGroupRows($c, $ref, $gerr);
                 $byAp = self::groupsByAp($grows);
                 $wlans = $this->ls($c, $ref, '/rest/wlanconf');
                 $aps = array_map(function ($d) use ($byAp, $wlans) {
                     $v = self::radioView($d);
                     $v['ap_groups'] = $byAp[str_replace(':', '', strtolower((string)($d['mac'] ?? '')))] ?? [];
                     foreach ((array)($d['radio_table'] ?? []) as $x) {
                         $b = self::bandKey((string)($x['radio'] ?? ''));
                         if (isset($v['radios'][$b])) $v['radios'][$b]['enabled'] = self::bandState($d, (string)$x['radio'], $wlans);
                     }
                     $v['uplink'] = (string)($d['uplink']['type'] ?? '') === 'wireless' ? 'mesh (ไร้สาย)' : 'สาย';
                     return $v;
                 }, $this->targetAps($c, $ref, $a, false));
                 $cnt = []; foreach ($grows as $g) $cnt[(string)$g['name']] = count((array)($g['device_macs'] ?? []));
                 return ['console' => $c, 'site' => $site, 'wireless_meshing' => $mesh, 'ap_groups' => $cnt ?: new \stdClass()]
                     + ($gerr !== null ? ['ap_groups_error' => "อ่าน AP group ไม่ได้: $gerr"] : (!$grows ? ['ap_groups_note' => 'site นี้ไม่มี AP group (controller ตอบรายการว่าง)'] : []))
                     + ['aps' => $aps];
             }],
            ['name' => 'unifi_radio_set', 'write' => true,
             'description' => 'ตั้งค่าวิทยุของ AP UniFi หลายตัวพร้อมกัน (เปิด/ปิดคลื่นใช้ unifi_radio_enable) · คืน change_id ใช้ย้อนด้วย unifi_change_revert: tx_power_mode, width (MHz), channel_2g/channel_5g, min_rssi_2g/min_rssi_5g (dBm, 0 = ปิด), mesh_enabled (ให้ AP ใช้ mesh uplink ได้ไหม) · เลือก AP ด้วย ap_group / name_contains / macs หรือ all=true · band จำกัดคลื่นที่แก้ (2g/5g/both) · เรียกครั้งแรกโดยไม่ส่ง confirm จะได้แผนว่า AP ไหนเปลี่ยนจากอะไรเป็นอะไร — แสดงแผนให้ผู้ใช้ก่อนขออนุมัติ · client บน AP ที่เปลี่ยนจะหลุด 10–60 วินาที ควรทำนอกเวลาใช้งาน',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true],
                 'ap_group' => ['string', 'ชื่อ AP group (จาก unifi_radio_settings)', false], 'name_contains' => ['string', 'ส่วนของชื่อ AP เช่น "โรงแรม"', false],
                 'macs' => ['string', 'MAC คั่นด้วย ,', false], 'all' => ['boolean', 'true = ทุก AP ใน site', false],
                 'band' => ['string', '2g, 5g หรือ both (ค่าเริ่มต้น both) — ใช้กับ tx_power_mode/width', false],
                 'tx_power_mode' => ['string', 'auto, high, medium, low', false], 'width' => ['integer', 'ความกว้างช่อง MHz: 2g = 20/40, 5g = 20/40/80/160', false],
                 'channel_2g' => ['string', 'ช่อง 2.4 GHz (1, 6, 11 หรือ auto)', false], 'channel_5g' => ['string', 'ช่อง 5 GHz หรือ auto', false],
                 'min_rssi_2g' => ['integer', 'min RSSI 2.4 GHz เช่น -78 (0 = ปิด)', false], 'min_rssi_5g' => ['integer', 'min RSSI 5 GHz เช่น -75 (0 = ปิด)', false],
                 'mesh_enabled' => ['boolean', 'false = ห้าม AP นี้ใช้ mesh uplink (AP ที่ต่อสายอยู่แล้ว)', false],
                 'band_steering' => ['string', 'band steering ของ AP: off, equal หรือ prefer_5g (ดัน client ไป 5 GHz)', false]],
             'preview' => fn($a) => $this->radioApply($a, false),
             'fn' => fn($a) => $this->radioApply($a, true)],
            ['name' => 'unifi_wlans', 'write' => false,
             'description' => 'SSID (WLAN) ทั้งหมดของ site UniFi: เครือข่าย/VLAN, เปิดอยู่ไหม, คลื่น 2g/5g, ความปลอดภัย, AP group, min data rate, 802.11v/r, ซ่อน SSID',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true]],
             'fn' => function ($a) {
                 $c = $this->pick($a);
                 [$ref, $site] = $this->siteRef($c, $a);
                 $groups = [];
                 try { foreach ($this->legacy($c, 'GET', '/v2/api/site/' . rawurlencode($ref) . '/apgroups') as $g) if (is_array($g)) $groups[$g['_id'] ?? ''] = $g['name'] ?? ''; } catch (\Throwable) {}
                 $nets = $this->vlanNets($c, $ref);
                 $rows = array_map(fn($w) => ['ssid' => $w['name'] ?? '', 'network' => isset($nets[$w['networkconf_id'] ?? '']) ? self::vlanLabel($nets[$w['networkconf_id']]) : 'native', 'enabled' => (bool)($w['enabled'] ?? false), 'bands' => implode('+', (array)($w['wlan_bands'] ?? [$w['wlan_band'] ?? 'both'])),
                     'security' => $w['security'] ?? '', 'wpa_mode' => $w['wpa_mode'] ?? '', 'hidden' => (bool)($w['hide_ssid'] ?? false),
                     'ap_groups' => ($w['ap_group_mode'] ?? '') === 'all' ? 'ทุก AP' : implode(', ', array_map(fn($id) => $groups[$id] ?? $id, (array)($w['ap_group_ids'] ?? []))),
                     'min_rate_2g_mbps' => !empty($w['minrate_ng_enabled']) ? ($w['minrate_ng_data_rate_kbps'] ?? 0) / 1000 : 'off',
                     'min_rate_5g_mbps' => !empty($w['minrate_na_enabled']) ? ($w['minrate_na_data_rate_kbps'] ?? 0) / 1000 : 'off',
                     'bss_transition' => (bool)($w['bss_transition'] ?? false), 'fast_roaming' => (bool)($w['fast_roaming_enabled'] ?? false),
                     'client_isolation' => (bool)($w['l2_isolation'] ?? false), 'multicast_enhancement' => (bool)($w['mcastenhance_enabled'] ?? false)],
                     (array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . '/rest/wlanconf')['data'] ?? []));
                 return ['console' => $c, 'site' => $site, 'wlans' => $rows];
             }],
            ['name' => 'unifi_wlan_set', 'write' => true,
             'description' => 'แก้ SSID (WLAN) ของ UniFi: bands (2g/5g/both), min_rate_2g_mbps / min_rate_5g_mbps (ตัด rate ต่ำ เช่น 2g = 12, 0 = ปิด), enabled, bss_transition, fast_roaming_enabled, hide_ssid · ไม่แก้รหัสผ่าน · เรียกครั้งแรกโดยไม่ส่ง confirm จะได้แผนจาก → เป็น · AP ที่ปล่อย SSID นี้ provision ใหม่ client หลุดสั้น ๆ · คืน change_id ใช้ย้อนด้วย unifi_change_revert',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'ssid' => ['string', 'ชื่อ SSID', true],
                 'bands' => ['string', '2g, 5g หรือ both', false], 'min_rate_2g_mbps' => ['number', '1, 2, 5.5, 6, 9, 11, 12, 18, 24 … (0 = ปิด)', false],
                 'min_rate_5g_mbps' => ['number', '6, 9, 12, 18, 24 … (0 = ปิด)', false], 'enabled' => ['boolean', 'เปิด/ปิด SSID', false],
                 'bss_transition' => ['boolean', '802.11v ช่วยย้าย AP', false], 'fast_roaming_enabled' => ['boolean', '802.11r (อุปกรณ์เก่าบางรุ่นต่อไม่ได้)', false],
                 'hide_ssid' => ['boolean', 'ซ่อนชื่อ SSID', false],
                 'client_isolation' => ['boolean', 'Client Device Isolation — client บน SSID นี้คุยกันเองไม่ได้', false],
                 'multicast_enhancement' => ['boolean', 'Multicast Enhancement (แปลง multicast เป็น unicast)', false]],
             'preview' => fn($a) => $this->wlanApply($a, false),
             'fn' => fn($a) => $this->wlanApply($a, true)],
            ['name' => 'unifi_igmp_snooping_set', 'write' => true,
             'description' => 'เปิด/ปิด IGMP snooping ของเครือข่าย (network/VLAN) ใน site UniFi — ลด multicast ท่วมทุกพอร์ต · ดูค่าปัจจุบันด้วย unifi_networks · เรียกครั้งแรกโดยไม่ส่ง confirm จะได้แผน',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'network' => ['string', 'ชื่อ network (จาก unifi_networks)', true], 'enabled' => ['boolean', 'true = เปิด', true]],
             'preview' => fn($a) => $this->igmpApply($a, false),
             'fn' => fn($a) => $this->igmpApply($a, true)],
            ['name' => 'unifi_meshing_set', 'write' => true,
             'description' => 'เปิด/ปิด Wireless Meshing ของทั้ง site UniFi (ปิด = AP ต่อ mesh แทนสายไม่ได้ กันอาการ AP หลุดสายแล้วไปเกาะ mesh) · ก่อนปิดตรวจด้วย unifi_radio_settings ว่าไม่มี AP ที่ uplink เป็น mesh อยู่',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'enabled' => ['boolean', 'true = เปิด, false = ปิด', true]],
             'preview' => fn($a) => $this->meshApply($a, false),
             'fn' => fn($a) => $this->meshApply($a, true)],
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
        ], $this->extraTools($one), $this->rfTools(), $this->vlanTools($one), $this->radioTools($one));
    }
}
