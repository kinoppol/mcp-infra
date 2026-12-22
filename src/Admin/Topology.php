<?php
namespace Mcp\Admin;

use Mcp\Config;
use Mcp\Tools\Mikrotik;
use Mcp\Tools\Omada;
use Mcp\Tools\Pfsense;
use Mcp\Tools\Unifi;

/**
 * รวมข้อมูลผังเครือข่ายจากทุกอุปกรณ์ที่เชื่อมต่อ แล้วแยกเป็น site
 *
 * - UniFi / Omada: site ตาม controller, ต่อกันด้วย uplink MAC (ข้อมูลจริงจาก controller)
 * - pfSense / MikroTik: จัดเข้า site ที่มี MAC อุปกรณ์ UniFi อยู่ใน ARP/bridge table มากที่สุด
 *   ถ้าไม่พบ ใช้ชื่อเครื่องที่มีชื่อ site อยู่ (เช่น mikrotik-site2 → Site2) ไม่งั้นแยกเป็น site ของตัวเอง
 * - อุปกรณ์ UniFi ที่หาอุปกรณ์แม่ไม่เจอ (ต่อผ่านสวิตช์ที่ไม่ใช่ UniFi) จะโยงเข้า gateway ของ site แบบ "อนุมาน" (เส้นประ)
 */
final class Topology
{
    /** ไฟล์เก็บผลล่าสุดของแต่ละอุปกรณ์ (ไม่อยู่ใน git) */
    private const CACHE = '/logs/topocache.json';
    /** ดึงไม่ได้ติดกันกี่รอบจึงแจ้งเตือน (ระหว่างนั้นใช้ข้อมูลเดิม) */
    public const WARN_AFTER = 3;

    /**
     * อุปกรณ์ที่ให้ข้อมูลผังได้ (ตามสิทธิ์ผู้ใช้) — หน้าเว็บดึงทีละตัวตามลำดับนี้
     * @param callable(string,string):bool $allowed (ชนิด, ชื่อเครื่อง)
     * @return list<array{id:string,label:string}>
     */
    public static function sources(Config $cfg, callable $allowed): array
    {
        $out = [];
        // UniFi / Omada: แยกทีละ site (controller ที่มีหลาย site จะได้ทยอยแสดง) — รายชื่อ site เก็บใน cache 10 นาที
        $cache = null;
        foreach (['unifi' => [Unifi::hosts($cfg), 'UniFi', fn() => new Unifi($cfg)], 'omada' => [Omada::hosts($cfg), 'Omada', fn() => new Omada($cfg)]] as $t => [$hosts, $label, $make]) {
            foreach (array_keys($hosts) as $con) {
                if (!$allowed($t, (string)$con)) continue;
                $cache ??= self::load($cfg);
                $list = $cache["sites:$t:$con"] ?? null;
                if (!$list || time() - (int)($list['at'] ?? 0) > 600) {
                    try {
                        $sites = $make()->topologySites((string)$con);
                        self::store($cfg, "sites:$t:$con", fn($e) => ['at' => time(), 'sites' => $sites]);
                        $list = ['sites' => $sites];
                    } catch (\Throwable) {
                        // ใช้รายชื่อเดิม (ถ้าไม่มีเลยดึงทั้ง controller ในครั้งเดียว) — จดเวลาไว้ ไม่ให้ทุกคำขอลองใหม่จนช้า
                        $old = $list['sites'] ?? [];
                        self::store($cfg, "sites:$t:$con", fn($e) => ['at' => time() - 480, 'sites' => $old]);
                    }
                }
                if (!empty($list['sites'])) foreach ($list['sites'] as $si) $out[] = ['id' => "$t:$con:{$si['ref']}", 'label' => "$label $con · {$si['name']}", 'site' => "$t:$con:{$si['ref']}", 'name' => $si['name']];
                else $out[] = ['id' => "$t:$con", 'label' => "$label $con"];
            }
        }
        foreach (['mikrotik' => [Mikrotik::hosts($cfg), 'MikroTik'], 'pfsense' => [Pfsense::hosts($cfg), 'pfSense']] as $t => [$hosts, $label]) {
            foreach (array_keys($hosts) as $n) if ($allowed($t, (string)$n)) $out[] = ['id' => "$t:$n", 'label' => "$label $n", 'site' => ($t === 'mikrotik' ? 'mt:' : 'pf:') . $n];
        }
        return $out;
    }

    /**
     * ดึงข้อมูลอุปกรณ์ตัวเดียวแล้วเก็บลง cache (ล้ม = เก็บข้อมูลเดิมไว้ นับจำนวนครั้งที่ล้มติดกัน)
     * @return array{ok:bool,error:string}
     */
    public static function refresh(Config $cfg, string $id): array
    {
        [$t, $n] = explode(':', $id, 2) + ['', ''];
        try {
            $part = match ($t) { 'unifi' => str_contains($n, ':') ? self::fetchUnifi($cfg, ...explode(':', $n, 2)) : self::fetchUnifi($cfg, $n),
                'omada' => str_contains($n, ':') ? self::fetchOmada($cfg, ...explode(':', $n, 2)) : self::fetchOmada($cfg, $n), 'mikrotik' => self::fetchMikrotik($cfg, $n), 'pfsense' => self::fetchPfsense($cfg, $n),
                default => throw new \InvalidArgumentException("ไม่รู้จักอุปกรณ์ $id") };
            self::store($cfg, $id, fn($e) => ['part' => $part, 'at' => time(), 'fails' => 0, 'error' => '']);
            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            $msg = self::short($e);
            self::store($cfg, $id, fn($e0) => ['part' => $e0['part'] ?? null, 'at' => $e0['at'] ?? 0, 'fails' => (int)($e0['fails'] ?? 0) + 1, 'error' => $msg]);
            return ['ok' => false, 'error' => $msg];
        }
    }

    /** ผังจาก cache ของอุปกรณ์ที่ผู้ใช้เห็นได้ + สถานะการดึงของแต่ละตัว */
    public static function fromCache(Config $cfg, callable $allowed): array
    {
        $cache = self::load($cfg);
        $parts = []; $status = [];
        foreach (self::sources($cfg, $allowed) as $src) {
            $e = $cache[$src['id']] ?? [];
            $status[] = $src + ['at' => (int)($e['at'] ?? 0), 'fails' => (int)($e['fails'] ?? 0), 'error' => (string)($e['error'] ?? '')];
            if (!empty($e['part'])) {
                $part = $e['part'];
                // ดึงรอบล่าสุดไม่ได้ → ติดป้ายว่าใช้ข้อมูลเดิม (เวลา + สาเหตุ) ให้หน้าเว็บแสดงบนกล่องอุปกรณ์
                if (!empty($e['fails'])) $part['stale'] = ['at' => (int)($e['at'] ?? 0), 'error' => (string)($e['error'] ?? ''), 'fails' => (int)$e['fails']];
                $parts[$src['id']] = $part;
            }
            elseif (!empty($e['fails']) && !str_starts_with($src['id'], 'unifi:') && !str_starts_with($src['id'], 'omada:')) {
                // gateway ที่ยังไม่เคยดึงได้เลย → แสดงเป็นกล่องออฟไลน์
                [$t, $n] = explode(':', $src['id'], 2);
                $parts[$src['id']] = ['type' => 'gw', 'g' => ['id' => ($t === 'mikrotik' ? 'mt:' : 'pf:') . $n, 'name' => $n, 'label' => $t === 'mikrotik' ? 'MikroTik' : 'pfSense', 'down' => (string)$e['error']]];
            }
        }
        $errors = array_values(array_map(fn($s) => $s['label'] . ': ' . $s['error'], array_filter($status, fn($s) => $s['fails'] >= self::WARN_AFTER)));
        $ats = array_filter(array_column($status, 'at'));
        return ['sites' => self::merge($parts), 'sources' => $status, 'errors' => $errors, 'at' => $ats ? max($ats) : 0];
    }

    /** เดิม: ดึงทุกตัวพร้อมกันในคำขอเดียว (ใช้กับสคริปต์/ที่อื่น) */
    public static function build(Config $cfg, callable $allowed): array
    {
        foreach (self::sources($cfg, $allowed) as $s) self::refresh($cfg, $s['id']);
        return self::fromCache($cfg, $allowed);
    }

    // ------------------------------------------------------------ cache
    private static function load(Config $cfg): array
    {
        $f = $cfg->root . self::CACHE;
        return is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : [];
    }

    /** แก้รายการเดียวใน cache แบบล็อกไฟล์ (หลายคนเปิดผังพร้อมกันได้) */
    private static function store(Config $cfg, string $id, callable $fn): void
    {
        $dir = $cfg->root . '/logs';
        if (!is_dir($dir) || !is_writable($dir)) return;
        $h = @fopen($cfg->root . self::CACHE, 'c+');
        if (!$h) return;
        flock($h, LOCK_EX);
        $all = json_decode((string)stream_get_contents($h), true) ?: [];
        $all[$id] = $fn($all[$id] ?? []);
        ftruncate($h, 0); rewind($h);
        fwrite($h, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        fflush($h); flock($h, LOCK_UN); fclose($h);
    }

    // ------------------------------------------------------------ ดึงทีละชนิด
    private static function fetchUnifi(Config $cfg, string $con, ?string $ref = null): array
    {
        $sites = [];
        $u = new Unifi($cfg);
        if ($ref !== null) {
            $name = $ref;
            foreach (self::load($cfg)["sites:unifi:$con"]['sites'] ?? [] as $si) if ($si['ref'] === $ref) $name = $si['name'];
            $list = [$u->topologySite($con, $ref, $name)];
        } else $list = $u->topology($con);
        foreach ($list as $s) {
            $key = 'unifi:' . $con . ':' . $s['ref'];
            $nodes = [];
            foreach ($s['devices'] as $d) {
                $nodes[$d['mac']] = [
                    'id' => $d['mac'], 'name' => $d['name'], 'kind' => $d['kind'], 'source' => 'UniFi', 'model' => ($d['model_name'] ?? '') ?: $d['model'], 'ip' => $d['ip'],
                    'online' => $d['online'], 'clients' => $d['clients'], 'cap' => $d['cap'] ?? null, 'client_list' => $d['client_list'] ?? [], 'parent' => $d['uplink']['mac'] ?: null,
                    'link' => ['port' => $d['uplink']['port'], 'speed' => $d['uplink']['speed'], 'wireless' => $d['uplink']['wireless'],
                        'tx_bps' => $d['uplink']['tx_bps'], 'rx_bps' => $d['uplink']['rx_bps'], 'inferred' => false],
                    'info' => array_filter(['เฟิร์มแวร์' => $d['version'], 'พอร์ตที่ใช้' => $d['ports'] ? "{$d['ports_up']}/{$d['ports']}" : '',
                        'ออนไลน์มา' => $d['online'] && $d['uptime'] ? self::ago($d['uptime']) : '',
                        'เห็นล่าสุด' => !$d['online'] && $d['last_seen'] ? date('Y-m-d H:i', $d['last_seen']) : '']),
                ];
            }
            $sites[$key] = ['key' => $key, 'name' => $s['name'], 'source' => "UniFi · $con", 'nodes' => $nodes, 'notes' => [], 'at' => self::at($s['wired'] ?? [], 'UniFi')];
        }
        return ['type' => 'unifi', 'sites' => $sites];
    }

    /** Omada: รูปแบบเดียวกับ UniFi (merge ใช้ต่อกันด้วย MAC และจัด gateway pfSense/MikroTik เข้า site ได้เหมือนกัน) */
    private static function fetchOmada(Config $cfg, string $con, ?string $ref = null): array
    {
        $o = new Omada($cfg);
        if ($ref !== null) {
            $name = $ref;
            foreach (self::load($cfg)["sites:omada:$con"]['sites'] ?? [] as $si) if ($si['ref'] === $ref) $name = $si['name'];
            $list = [$o->topologySite($con, $ref, $name)];
        } else $list = array_map(fn($si) => $o->topologySite($con, $si['ref'], $si['name']), $o->topologySites($con));
        $sites = [];
        foreach ($list as $s) {
            $key = 'omada:' . $con . ':' . $s['ref'];
            $nodes = [];
            foreach ($s['devices'] as $d) {
                if ($d['mac'] === '') continue;
                $nodes[$d['mac']] = [
                    'id' => $d['mac'], 'name' => $d['name'], 'kind' => $d['kind'], 'source' => 'Omada', 'model' => $d['model'], 'ip' => $d['ip'],
                    'online' => $d['online'], 'clients' => $d['clients'], 'cap' => $d['cap'], 'client_list' => $d['client_list'], 'parent' => $d['uplink']['mac'] ?: null,
                    'link' => ['port' => $d['uplink']['port'], 'speed' => 0, 'wireless' => $d['uplink']['wireless'], 'tx_bps' => 0, 'rx_bps' => 0, 'inferred' => false],
                    'info' => array_filter(['สถานะใน Omada' => $d['state'] ?? '', 'เฟิร์มแวร์' => $d['version'], 'ต่อขึ้นที่พอร์ต' => $d['uplink']['port'] ?: '', 'uplink ที่ Omada รายงาน' => $d['uplink_note'] ?? '',
                        'ออนไลน์มา' => $d['online'] && $d['uptime'] ? self::ago($d['uptime']) : '',
                        'เห็นล่าสุด' => !$d['online'] && $d['last_seen'] ? date('Y-m-d H:i', $d['last_seen']) : '']),
                ];
            }
            $sites[$key] = ['key' => $key, 'name' => $s['name'], 'source' => "Omada · $con", 'nodes' => $nodes, 'notes' => [], 'guest' => true, 'at' => self::at($s['wired'] ?? [], 'Omada')];
        }
        return ['type' => 'unifi', 'sites' => $sites];
    }

    private static function fetchMikrotik(Config $cfg, string $n): array
    {
        $t = (new Mikrotik($cfg))->topology($n);
        $wan = array_values(array_filter($t['ifaces'], fn($i) => $i['type'] === 'pppoe-out' || preg_match('/wan|internet|isp/i', $i['comment'] . ' ' . $i['name'])));
        $wan = array_values(array_filter($wan, fn($i) => $i['type'] === 'pppoe-out')) ?: $wan;   // PPPoE คือขาออกจริง (ether ใต้ PPPoE นับซ้ำ)
        return ['type' => 'gw', 'g' => ['id' => "mt:$n", 'name' => $n, 'label' => 'MikroTik', 'model' => $t['model'], 'macs' => $t['macs'], 'seen' => $t['seen'], 'hosts' => $t['hosts'] ?? 0,
            'wan' => $wan, 'ifaces' => $t['ifaces'],
            'info' => array_filter(['identity' => $t['identity'] !== $n ? $t['identity'] : '', 'RouterOS' => $t['version'], 'CPU' => $t['cpu'] . '%', 'ออนไลน์มา' => $t['uptime'],
                'neighbor' => implode(', ', array_map(fn($x) => $x['identity'] . ' (' . $x['interface'] . ')', $t['neighbors']))])]];
    }

    private static function fetchPfsense(Config $cfg, string $n): array
    {
        $t = (new Pfsense($cfg))->topology($n);
        return ['type' => 'gw', 'g' => ['id' => "pf:$n", 'name' => $n, 'label' => 'pfSense', 'model' => 'pfSense', 'macs' => $t['macs'], 'seen' => $t['seen'], 'hosts' => $t['hosts'] ?? 0,
            'wan' => array_values(array_filter($t['ifaces'], fn($i) => $i['gateway'] !== '')) ?: array_values(array_filter($t['ifaces'], fn($i) => $i['id'] === 'wan' || preg_match('/wan|internet|isp/i', $i['name']))), 'ifaces' => $t['ifaces'],
            'info' => array_filter(['gateway' => implode(', ', array_map(fn($g) => "{$g['name']}: {$g['status']} {$g['delay']} loss {$g['loss']}", $t['gateways']))])]];
    }

    // ------------------------------------------------------------ รวมเป็น site
    /** @param array<string,array> $parts ผลดึงของแต่ละอุปกรณ์ */
    private static function merge(array $parts): array
    {
        $sites = []; $macSite = []; $gws = [];
        foreach ($parts as $part) {
            if (($part['type'] ?? '') === 'unifi') {
                foreach ($part['sites'] as $key => $site) {
                    foreach ($site['nodes'] as $mac => $_) { $macSite[$mac] = $key; if (!empty($part['stale'])) $site['nodes'][$mac]['stale'] = $part['stale']; }
                    $sites[$key] = $site;
                }
            } elseif (($part['type'] ?? '') === 'gw') $gws[] = $part['g'] + (!empty($part['stale']) ? ['stale' => $part['stale']] : []);
        }

        // ---------- site ของ controller อื่น (Omada) → รวมเข้า site ที่เห็น MAC ของอุปกรณ์มัน
        // หลักฐาน: (1) เสียบสายกับสวิตช์ UniFi ของ site นั้น (2) อยู่ในตาราง ARP/MAC ของ gateway ที่ถูกจัดเข้า site นั้น
        $gwHome = function (array $g) use (&$macSite) {
            $h = [];
            foreach ($g['seen'] ?? [] as $mac) if (isset($macSite[$mac])) $h[$macSite[$mac]] = ($h[$macSite[$mac]] ?? 0) + 1;
            arsort($h);
            return array_key_first($h);
        };
        foreach (array_keys(array_filter($sites, fn($s) => !empty($s['guest']))) as $gk) {
            $g0 = $sites[$gk]; $macs = array_keys($g0['nodes']);
            $hits = []; $why = [];
            foreach ($sites as $k => $s) {
                if (!empty($s['guest'])) continue;
                $n = count(array_intersect_key($s['at'] ?? [], array_flip($macs)));
                if ($n) { $hits[$k] = ($hits[$k] ?? 0) + $n * 10; $why[$k][] = "เสียบสายกับสวิตช์ของ site นี้ $n ตัว"; }
            }
            foreach ($gws as $g) {
                $n = count(array_intersect($g['seen'] ?? [], $macs));
                if ($n && ($home = $gwHome($g)) !== null && empty($sites[$home]['guest'])) { $hits[$home] = ($hits[$home] ?? 0) + $n; $why[$home][] = "{$g['label']} {$g['name']} เห็น MAC $n ตัว"; }
            }
            if (!$hits) continue;
            arsort($hits); $to = array_key_first($hits);
            foreach ($g0['nodes'] as $mac => $n) {
                $n['info']['รวมเข้าผังเพราะ'] = implode(', ', $why[$to]);
                $sites[$to]['nodes'][$mac] = $n; $macSite[$mac] = $to;
            }
            foreach ($g0['at'] ?? [] as $mac => $l) $sites[$to]['at'][$mac] = array_merge($sites[$to]['at'][$mac] ?? [], $l);
            $sites[$to]['source'] .= ' + ' . $g0['source'];
            $sites[$to]['notes'][] = "{$g0['source']} · {$g0['name']}: " . count($g0['nodes']) . ' ตัว รวมเข้าผังนี้ (' . implode(', ', $why[$to]) . ')';
            unset($sites[$gk]);
        }

        foreach ($gws as $g) {
            // จัดเข้า site: นับ MAC อุปกรณ์ UniFi ที่ gateway เห็น
            $hits = [];
            foreach ($g['seen'] ?? [] as $mac) if (isset($macSite[$mac])) $hits[$macSite[$mac]] = ($hits[$macSite[$mac]] ?? 0) + 1;
            arsort($hits);
            $key = array_key_first($hits); $why = $key ? 'พบอุปกรณ์ของ site นี้ ' . $hits[$key] . ' ตัวในตาราง ARP/MAC' : '';
            if (!$key) {
                $norm = fn(string $s) => preg_replace('/[^a-z0-9ก-๙]/u', '', mb_strtolower($s));
                foreach ($sites as $k => $s) if ($norm($s['name']) !== '' && str_contains($norm($g['name']), $norm($s['name']))) { $key = $k; $why = 'ชื่อเครื่องตรงกับชื่อ site'; break; }
            }
            if (!$key) { $key = $g['id']; $sites[$key] = ['key' => $key, 'name' => $g['name'], 'source' => $g['label'], 'nodes' => [], 'notes' => []]; $why = 'ไม่พบความเชื่อมโยงกับ site อื่น'; }

            $inet = "inet:$key";
            $sites[$key]['nodes'][$inet] ??= ['id' => $inet, 'name' => 'อินเทอร์เน็ต', 'kind' => 'internet', 'online' => true, 'parent' => null, 'link' => null, 'info' => []];
            $wanRx = array_sum(array_column($g['wan'] ?? [], 'rx_bps')); $wanTx = array_sum(array_column($g['wan'] ?? [], 'tx_bps'));
            $sites[$key]['nodes'][$g['id']] = [
                'id' => $g['id'], 'name' => $g['name'], 'kind' => 'gateway', 'source' => $g['label'], 'model' => $g['model'] ?? $g['label'], 'ip' => '',
                'online' => empty($g['down']), 'clients' => 0, 'hosts' => (int)($g['hosts'] ?? 0), 'stale' => $g['stale'] ?? null, 'parent' => $inet, 'evidence' => $why, 'macs' => $g['macs'] ?? [], 'arp' => !empty($hits),
                'link' => ['port' => 0, 'speed' => 0, 'wireless' => false, 'tx_bps' => $wanTx, 'rx_bps' => $wanRx, 'inferred' => false,
                    'label' => implode(', ', array_map(fn($i) => $i['name'] . ($i['comment'] ?? '' ? " ({$i['comment']})" : ''), $g['wan'] ?? []))],
                'ifaces' => array_map(fn($i) => ['name' => $i['name'] . (($i['comment'] ?? '') !== '' ? " · {$i['comment']}" : ''), 'rx_bps' => $i['rx_bps'], 'tx_bps' => $i['tx_bps']], $g['ifaces'] ?? []),
                'info' => ($g['info'] ?? []) + array_filter(['จัดเข้า site เพราะ' => $why, 'ผิดพลาด' => $g['down'] ?? '']),
            ];
        }

        // ---------- โยงอุปกรณ์ที่หาแม่ไม่เจอเข้า gateway ของ site (อนุมาน)
        foreach ($sites as $k => &$s) {
            self::place($s);
            $gwIds = array_keys(array_filter($s['nodes'], fn($n) => $n['kind'] === 'gateway'));
            $byMac = [];
            foreach ($gwIds as $gid) foreach ($s['nodes'][$gid]['macs'] ?? [] as $mac) $byMac[$mac] = $gid;
            usort($gwIds, fn($a, $b) => (int)($s['nodes'][$b]['arp'] ?? 0) <=> (int)($s['nodes'][$a]['arp'] ?? 0));   // gateway ที่มีหลักฐาน ARP ก่อน
            $orphans = 0;
            foreach ($s['nodes'] as $id => &$n) {
                if (in_array($n['kind'], ['internet', 'gateway'], true)) continue;
                if ($n['parent'] !== null && isset($s['nodes'][$n['parent']])) continue;
                if ($n['parent'] !== null && isset($byMac[$n['parent']])) { $n['parent'] = $byMac[$n['parent']]; continue; }
                if ($n['parent'] === null && !$gwIds) continue;
                $orphans++;
                if ($gwIds) { $n['parent'] = $gwIds[0]; $n['link']['inferred'] = true; }
                else $n['parent'] = null;
            }
            unset($n);
            if ($orphans && $gwIds) $s['notes'][] = "อุปกรณ์ $orphans ตัวต่อผ่านอุปกรณ์ที่ระบบไม่ได้เชื่อมต่อ — เส้นประคือการเชื่อมโยงที่อนุมาน";
            foreach ($s['nodes'] as &$n) unset($n['macs'], $n['arp']);
            unset($n, $s['at'], $s['guest']);
            $s['nodes'] = array_values($s['nodes']);
        }
        unset($s);
        uasort($sites, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return array_values($sites);
    }

    /** @param array<string,array{0:string,1:int}> $m MAC → [สวิตช์, พอร์ต] @return array<string,list<array{0:string,1:int,2:string}>> */
    private static function at(array $m, string $src): array
    {
        return array_map(fn($v) => [[(string)$v[0], (int)$v[1], $src]], $m);
    }

    /**
     * วางอุปกรณ์ที่สวิตช์ "ลึกที่สุด" ที่เห็น MAC ของมัน (รวมทุกยี่ห้อ)
     * ผู้สมัคร = uplink ที่ controller บอก + สวิตช์ที่เห็น MAC บนพอร์ตปลายทาง (ตาราง MAC ของ UniFi/Omada)
     * ตัดผู้สมัคร Y ทิ้งเมื่อผู้สมัครอีกตัว X ก็อยู่หลังพอร์ตเดียวกันของ Y (X อยู่ลึกกว่า) · ทำให้เกิดวงวน = คงค่าเดิม
     */
    private static function place(array &$s): void
    {
        $nodes = &$s['nodes']; $at = $s['at'] ?? [];
        if (!$at) return;
        $orig = array_map(fn($n) => $n['parent'], $nodes);
        $locs = function (string $id) use (&$nodes, $at, $orig): array {
            $l = $at[$id] ?? [];
            if (($p = $orig[$id] ?? null) !== null) $l[] = [$p, (int)($nodes[$id]['link']['port'] ?? 0), 'controller'];
            return $l;
        };
        $samePort = fn(int $a, int $b) => $a === 0 || $b === 0 || $a === $b;
        $new = [];
        foreach ($nodes as $id => $n) {
            if (in_array($n['kind'], ['internet', 'gateway'], true) || !empty($n['link']['wireless'])) continue;
            $cand = [];
            foreach ($locs((string)$id) as [$sw, $p, $src]) if ($sw !== $id && isset($nodes[$sw])) $cand[$sw] ??= [$p, $src];
            if (count($cand) < 2 && (!$cand || isset($cand[$orig[$id] ?? '']))) continue;
            foreach (array_keys($cand) as $y) {
                foreach ($cand as $x => $_) {
                    if ($x === $y) continue;
                    foreach ($locs((string)$x) as [$sw, $p]) if ($sw === $y && $samePort($p, $cand[$y][0])) { unset($cand[$y]); continue 3; }
                }
            }
            if (!$cand) continue;
            // เหลือหลายตัว: เชื่อตาราง MAC (พอร์ตปลายทาง) ก่อน uplink ที่ controller เดา
            uasort($cand, fn($a, $b) => (int)($a[1] === 'controller') <=> (int)($b[1] === 'controller'));
            $sw = array_key_first($cand);
            if ($sw !== ($orig[$id] ?? null)) $new[$id] = [$sw, $cand[$sw][0], $cand[$sw][1]];
        }
        foreach ($new as $id => [$sw, $p, $src]) {
            $nodes[$id]['parent'] = $sw;
            // เดินขึ้นไปหาแม่ ถ้าวนกลับมาที่ตัวเอง = ข้อมูลขัดกัน คืนค่าเดิม
            for ($cur = $sw, $i = 0; $cur !== null && $i < 64; $cur = $nodes[$cur]['parent'] ?? null, $i++) if ($cur === $id) { $nodes[$id]['parent'] = $orig[$id]; continue 2; }
            $nodes[$id]['link'] = ['port' => $p, 'speed' => 0, 'wireless' => false, 'tx_bps' => 0, 'rx_bps' => 0, 'inferred' => false, 'label' => "ตาราง MAC ของ $src"];
            $nodes[$id]['info']['ตำแหน่งจาก'] = "ตาราง MAC ของ $src: " . ($nodes[$sw]['name'] ?? $sw) . ($p ? " port $p" : '')
                . (($o = $orig[$id] ?? null) !== null ? ' (controller บอกว่าต่อ ' . ($nodes[$o]['name'] ?? $o) . ')' : '');
        }
    }

    private static function short(\Throwable $e): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', strip_tags($e->getMessage())) ?? '', 0, 200);
    }

    private static function ago(int $s): string
    {
        return $s >= 86400 ? intdiv($s, 86400) . ' วัน' : ($s >= 3600 ? intdiv($s, 3600) . ' ชม.' : intdiv($s, 60) . ' นาที');
    }
}
