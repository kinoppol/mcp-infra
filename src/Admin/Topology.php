<?php
namespace Mcp\Admin;

use Mcp\Config;
use Mcp\Tools\Mikrotik;
use Mcp\Tools\Pfsense;
use Mcp\Tools\Unifi;

/**
 * รวมข้อมูลผังเครือข่ายจากทุกอุปกรณ์ที่เชื่อมต่อ แล้วแยกเป็น site
 *
 * - UniFi: site ตาม controller, ต่อกันด้วย uplink MAC (ข้อมูลจริงจาก controller)
 * - pfSense / MikroTik: จัดเข้า site ที่มี MAC อุปกรณ์ UniFi อยู่ใน ARP/bridge table มากที่สุด
 *   ถ้าไม่พบ ใช้ชื่อเครื่องที่มีชื่อ site อยู่ (เช่น mikrotik-site2 → Site2) ไม่งั้นแยกเป็น site ของตัวเอง
 * - อุปกรณ์ UniFi ที่หาอุปกรณ์แม่ไม่เจอ (ต่อผ่านสวิตช์ที่ไม่ใช่ UniFi) จะโยงเข้า gateway ของ site แบบ "อนุมาน" (เส้นประ)
 */
final class Topology
{
    /** @param callable(string,string):bool $allowed (ชนิด, ชื่อเครื่อง) — กรองตามสิทธิ์ผู้ใช้ */
    public static function build(Config $cfg, callable $allowed): array
    {
        $sites = []; $errors = []; $macSite = [];

        // ---------- UniFi
        $uni = Unifi::hosts($cfg);
        if ($uni) {
            $u = new Unifi($cfg);
            foreach (array_keys($uni) as $con) {
                if (!$allowed('unifi', (string)$con)) continue;
                try {
                    foreach ($u->topology((string)$con) as $s) {
                        $key = 'unifi:' . $con . ':' . $s['ref'];
                        $nodes = [];
                        foreach ($s['devices'] as $d) {
                            $macSite[$d['mac']] = $key;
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
                        $sites[$key] = ['key' => $key, 'name' => $s['name'], 'source' => "UniFi · $con", 'nodes' => $nodes, 'notes' => []];
                    }
                } catch (\Throwable $e) { $errors[] = "UniFi $con: " . self::short($e); }
            }
        }

        // ---------- gateway / router
        $gws = [];
        $mts = Mikrotik::hosts($cfg);
        if ($mts) {
            $m = new Mikrotik($cfg);
            foreach (array_keys($mts) as $n) {
                if (!$allowed('mikrotik', (string)$n)) continue;
                try {
                    $t = $m->topology((string)$n);
                    $wan = array_values(array_filter($t['ifaces'], fn($i) => $i['type'] === 'pppoe-out' || preg_match('/wan|internet|isp/i', $i['comment'] . ' ' . $i['name'])));
                    $wan = array_values(array_filter($wan, fn($i) => $i['type'] === 'pppoe-out')) ?: $wan;   // PPPoE คือขาออกจริง (ether ใต้ PPPoE นับซ้ำ)
                    $gws[] = ['id' => "mt:$n", 'name' => (string)$n, 'label' => 'MikroTik', 'model' => $t['model'], 'macs' => $t['macs'], 'seen' => $t['seen'],
                        'wan' => $wan, 'ifaces' => $t['ifaces'],
                        'info' => array_filter(['identity' => $t['identity'] !== $n ? $t['identity'] : '', 'RouterOS' => $t['version'], 'CPU' => $t['cpu'] . '%', 'ออนไลน์มา' => $t['uptime'],
                            'neighbor' => implode(', ', array_map(fn($x) => $x['identity'] . ' (' . $x['interface'] . ')', $t['neighbors']))])];
                } catch (\Throwable $e) { $errors[] = "MikroTik $n: " . self::short($e); $gws[] = ['id' => "mt:$n", 'name' => (string)$n, 'label' => 'MikroTik', 'down' => self::short($e)]; }
            }
        }
        $pfs = Pfsense::hosts($cfg);
        if ($pfs) {
            $p = new Pfsense($cfg);
            foreach (array_keys($pfs) as $n) {
                if (!$allowed('pfsense', (string)$n)) continue;
                try {
                    $t = $p->topology((string)$n);
                    $gws[] = ['id' => "pf:$n", 'name' => (string)$n, 'label' => 'pfSense', 'model' => 'pfSense', 'macs' => $t['macs'], 'seen' => $t['seen'],
                        'wan' => array_values(array_filter($t['ifaces'], fn($i) => $i['gateway'] !== '')) ?: array_values(array_filter($t['ifaces'], fn($i) => $i['id'] === 'wan' || preg_match('/wan|internet|isp/i', $i['name']))), 'ifaces' => $t['ifaces'],
                        'info' => array_filter(['gateway' => implode(', ', array_map(fn($g) => "{$g['name']}: {$g['status']} {$g['delay']} loss {$g['loss']}", $t['gateways']))])];
                } catch (\Throwable $e) { $errors[] = "pfSense $n: " . self::short($e); $gws[] = ['id' => "pf:$n", 'name' => (string)$n, 'label' => 'pfSense', 'down' => self::short($e)]; }
            }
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
                'online' => empty($g['down']), 'clients' => 0, 'parent' => $inet, 'evidence' => $why, 'macs' => $g['macs'] ?? [], 'arp' => !empty($hits),
                'link' => ['port' => 0, 'speed' => 0, 'wireless' => false, 'tx_bps' => $wanTx, 'rx_bps' => $wanRx, 'inferred' => false,
                    'label' => implode(', ', array_map(fn($i) => $i['name'] . ($i['comment'] ?? '' ? " ({$i['comment']})" : ''), $g['wan'] ?? []))],
                'ifaces' => array_map(fn($i) => ['name' => $i['name'] . (($i['comment'] ?? '') !== '' ? " · {$i['comment']}" : ''), 'rx_bps' => $i['rx_bps'], 'tx_bps' => $i['tx_bps']], $g['ifaces'] ?? []),
                'info' => ($g['info'] ?? []) + array_filter(['จัดเข้า site เพราะ' => $why, 'ผิดพลาด' => $g['down'] ?? '']),
            ];
        }

        // ---------- โยงอุปกรณ์ที่หาแม่ไม่เจอเข้า gateway ของ site (อนุมาน)
        foreach ($sites as $k => &$s) {
            $gwIds = array_keys(array_filter($s['nodes'], fn($n) => $n['kind'] === 'gateway'));
            $byMac = [];
            foreach ($gwIds as $gid) foreach ($s['nodes'][$gid]['macs'] as $mac) $byMac[$mac] = $gid;
            usort($gwIds, fn($a, $b) => (int)$s['nodes'][$b]['arp'] <=> (int)$s['nodes'][$a]['arp']);   // gateway ที่มีหลักฐาน ARP ก่อน
            $orphans = 0;
            foreach ($s['nodes'] as $id => &$n) {
                if (in_array($n['kind'], ['internet', 'gateway'], true) || $n['parent'] === null && !$gwIds) continue;
                if ($n['parent'] !== null && isset($s['nodes'][$n['parent']])) continue;
                if ($n['parent'] !== null && isset($byMac[$n['parent']])) { $n['parent'] = $byMac[$n['parent']]; continue; }
                $orphans++;
                if ($gwIds) { $n['parent'] = $gwIds[0]; $n['link']['inferred'] = true; }
                else $n['parent'] = null;
            }
            unset($n);
            if ($orphans && $gwIds) $s['notes'][] = "อุปกรณ์ $orphans ตัวต่อผ่านอุปกรณ์ที่ระบบไม่ได้เชื่อมต่อ — เส้นประคือการเชื่อมโยงที่อนุมาน";
            foreach ($s['nodes'] as &$n) unset($n['macs'], $n['arp']);
            unset($n);
            $s['nodes'] = array_values($s['nodes']);
        }
        unset($s);
        uasort($sites, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return ['sites' => array_values($sites), 'errors' => $errors, 'at' => time()];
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
