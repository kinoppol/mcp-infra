<?php
namespace Mcp\Tools;

/**
 * VLAN บนพอร์ตสวิตช์ UniFi: อ่านว่าพอร์ตปล่อย VLAN ไหน, ตั้ง native/tagged, ไล่เส้นทางจาก AP ขึ้นไปหาพอร์ตที่กั้น VLAN
 * ค่าในพอร์ต: tagged_vlan_mgmt = auto (ทุก VLAN) | block_all | custom (+ excluded_networkconf_ids = ที่กั้นไว้)
 * controller รุ่นเก่าไม่มี tagged_vlan_mgmt ใช้ forward = all | native | customize | disabled แทน
 */
trait UnifiVlan
{
    private const PORT_VLAN_KEYS = ['forward', 'native_networkconf_id', 'tagged_vlan_mgmt', 'excluded_networkconf_ids', 'tagged_networkconf_ids', 'portconf_id'];

    /** [id => ['name','vlan']] · LAN หลัก = vlan 1 */
    private function vlanNets(string $c, string $ref): array
    {
        $o = [];
        foreach ($this->ls($c, $ref, '/rest/networkconf') as $n) {
            if (in_array($n['purpose'] ?? '', ['wan', 'wan2', 'site-vpn', 'vpn-client', 'remote-user-vpn'], true)) continue;
            $v = (int)($n['vlan'] ?? 0);
            $o[(string)($n['_id'] ?? '')] = ['name' => (string)($n['name'] ?? ''), 'vlan' => $v ?: 1];
        }
        return $o;
    }

    private static function vlanLabel(array $n): string { return $n['name'] . " ({$n['vlan']})"; }

    /** หา network จากเลข VLAN หรือชื่อ */
    private static function vlanFind(array $nets, string $q): string
    {
        $q = trim($q);
        $m = array_keys(array_filter($nets, fn($n) => ctype_digit($q) ? $n['vlan'] === (int)$q : strcasecmp(preg_replace('/\s+/', ' ', $n['name']), $q) === 0));
        if (count($m) !== 1) throw new \InvalidArgumentException(($m ? 'VLAN ซ้ำหลายเครือข่าย ระบุเป็นชื่อ: ' : 'ไม่พบ VLAN/เครือข่าย: ') . "\"$q\" — มี: " . implode(', ', array_map([self::class, 'vlanLabel'], $nets)));
        return (string)$m[0];
    }

    /** ค่า VLAN ที่มีผลจริงของพอร์ต = port_table ← port_overrides ← port profile */
    private static function portConf(array $dev, array $port, array $profiles): array
    {
        $k = array_flip(self::PORT_VLAN_KEYS);
        $p = array_intersect_key($port, $k);
        foreach ((array)($dev['port_overrides'] ?? []) as $o) if ((int)($o['port_idx'] ?? 0) === (int)($port['port_idx'] ?? -1)) $p = array_intersect_key((array)$o, $k) + $p;
        $prof = $profiles[$p['portconf_id'] ?? ''] ?? null;
        return $prof ? array_intersect_key($prof, $k) + ['portconf_id' => $p['portconf_id']] : $p;
    }

    /** ['mode' => all|none|custom|disabled, 'native' => id, 'blocked' => id[]] */
    private static function portVlans(array $p, array $nets): array
    {
        $def = '';
        foreach ($nets as $id => $n) if ($n['vlan'] === 1) { $def = (string)$id; break; }
        $native = (string)($p['native_networkconf_id'] ?? '') ?: $def;
        $fwd = (string)($p['forward'] ?? 'all'); $mg = (string)($p['tagged_vlan_mgmt'] ?? '');
        $others = array_values(array_filter(array_map('strval', array_keys($nets)), fn($i) => $i !== $native));
        if ($fwd === 'disabled') return ['mode' => 'disabled', 'native' => $native, 'blocked' => array_map('strval', array_keys($nets))];
        if ($mg === 'block_all' || ($mg === '' && $fwd === 'native')) return ['mode' => 'none', 'native' => $native, 'blocked' => $others];
        $ex = array_map('strval', (array)($p['excluded_networkconf_ids'] ?? []));
        if ($mg === '' && $fwd === 'customize' && isset($p['tagged_networkconf_ids'])) $ex = array_diff($others, array_map('strval', (array)$p['tagged_networkconf_ids']));
        $ex = $mg === 'custom' || ($mg === '' && $fwd === 'customize') ? array_values(array_intersect($others, $ex)) : [];
        return ['mode' => $ex ? 'custom' : 'all', 'native' => $native, 'blocked' => $ex];
    }

    private static function vlanText(array $v, array $nets): string
    {
        $l = fn(array $ids) => implode(', ', array_map(fn($i) => isset($nets[$i]) ? self::vlanLabel($nets[$i]) : $i, $ids));
        return match ($v['mode']) {
            'disabled' => 'พอร์ตปิดอยู่', 'all' => 'ทุก VLAN', 'none' => 'กั้นทุก VLAN (ผ่านเฉพาะ native)',
            default => 'กั้น: ' . $l($v['blocked']),
        };
    }

    /**
     * ค่า VLAN ใหม่ของพอร์ตจาก native_vlan / tagged_vlans
     * tagged_vlans: all | none | "90,100" (เฉพาะรายการนี้) | "+90" (เพิ่ม) | "-90" (เอาออก)
     */
    private static function vlanMerge(array $conf, array $a, array $nets, bool $uplink, array &$changes): array
    {
        $was = self::portVlans($conf, $nets);
        $native = $was['native']; $blocked = $was['blocked'];
        if ($was['mode'] === 'disabled') throw new \InvalidArgumentException('พอร์ตปิดอยู่ เปิดพอร์ต (enabled=true) ก่อนตั้ง VLAN');
        if (!empty($conf['portconf_id'])) throw new \InvalidArgumentException('พอร์ตนี้ใช้ port profile ค่า VLAN มาจาก profile ต้องแก้ที่ profile หรือเลิกใช้ profile ในหน้า UniFi ก่อน');
        if (trim((string)($a['native_vlan'] ?? '')) !== '') {
            $native = self::vlanFind($nets, (string)$a['native_vlan']);
            if ($uplink && $native !== $was['native']) throw new \InvalidArgumentException('พอร์ตนี้เป็น uplink — เปลี่ยน native VLAN แล้วสวิตช์จะหลุดจาก controller');
        }
        $ids = array_map('strval', array_keys($nets));
        $t = strtolower(trim((string)($a['tagged_vlans'] ?? '')));
        if ($t === '' && $was['mode'] === 'none') $blocked = $ids;      // เปลี่ยนแค่ native: ที่เหลือยังกั้นเหมือนเดิม
        elseif ($t === 'all') $blocked = [];
        elseif ($t === 'none') $blocked = $ids;
        elseif ($t !== '') {
            $list = array_values(array_filter(array_map('trim', explode(',', (string)$a['tagged_vlans'])), fn($x) => $x !== ''));
            $rel = array_filter($list, fn($x) => in_array($x[0], ['+', '-'], true));
            if ($rel && count($rel) !== count($list)) throw new \InvalidArgumentException('tagged_vlans: ใส่ +/- ให้ครบทุกตัว หรือไม่ใส่เลย');
            if (!$rel) $blocked = array_values(array_diff($ids, array_map(fn($x) => self::vlanFind($nets, $x), $list)));
            foreach ($rel as $x) {
                $id = self::vlanFind($nets, substr($x, 1));
                $blocked = $x[0] === '+' ? array_diff($blocked, [$id]) : [...$blocked, $id];
            }
        }
        $blocked = array_values(array_diff(array_unique($blocked), [$native]));
        $mode = !$blocked ? 'all' : (count($blocked) >= count($ids) - 1 ? 'none' : 'custom');
        $to = ['mode' => $mode, 'native' => $native, 'blocked' => $blocked];
        if ($native !== $was['native']) $changes[] = 'native VLAN: ' . self::vlanLabel($nets[$was['native']] ?? ['name' => '?', 'vlan' => '?']) . ' → ' . self::vlanLabel($nets[$native]);
        $x = $was['blocked']; $y = $blocked; sort($x); sort($y);
        if ($x !== $y && !($was['mode'] === 'none' && $mode === 'none')) $changes[] = 'tagged VLAN: ' . self::vlanText($was, $nets) . ' → ' . self::vlanText($to, $nets);
        $main = ($nets[$native]['vlan'] ?? 1) === 1;
        return ['native_networkconf_id' => $native, 'tagged_vlan_mgmt' => ['all' => 'auto', 'none' => 'block_all', 'custom' => 'custom'][$mode],
            'forward' => ['all' => $main ? 'all' : 'customize', 'none' => 'native', 'custom' => 'customize'][$mode], 'excluded_networkconf_ids' => $mode === 'custom' ? $blocked : []];
    }

    /** พอร์ตบนสวิตช์ $sw ปล่อย VLAN $net ไหม → [ผ่านไหม, รายละเอียด] */
    private static function vlanPort(array $sw, int $idx, string $net, array $nets, array $prof, string $role): array
    {
        $port = null;
        foreach ((array)($sw['port_table'] ?? []) as $p) if ((int)($p['port_idx'] ?? 0) === $idx) $port = (array)$p;
        $o = ['switch' => $sw['name'] ?? $sw['mac'], 'switch_mac' => $sw['mac'] ?? '', 'port' => $idx, 'role' => $role];
        if (!$port) return [null, $o + ['vlans' => 'ไม่พบข้อมูลพอร์ต']];
        $conf = self::portConf($sw, $port, $prof); $v = self::portVlans($conf, $nets);
        $ok = !in_array($net, $v['blocked'], true);
        $o += ['native' => isset($nets[$v['native']]) ? self::vlanLabel($nets[$v['native']]) : '?', 'vlans' => self::vlanText($v, $nets), 'pass' => $ok];
        if ($ok && $v['native'] === $net) $o['note'] = 'VLAN นี้เป็น native ของพอร์ต (ส่งแบบไม่ติด tag)';
        if (!$ok && !empty($conf['portconf_id'])) $o['profile'] = $prof[$conf['portconf_id']]['name'] ?? $conf['portconf_id'];
        return [$ok, $o];
    }

    /** ไล่จาก AP ที่ปล่อย SSID บน VLAN นี้ ขึ้นไปจนถึงสวิตช์ตัวบนสุด */
    private function vlanCheck(array $a): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $nets = $this->vlanNets($c, $ref); $net = self::vlanFind($nets, (string)$a['vlan']);
        $prof = array_column($this->ls($c, $ref, '/rest/portconf'), null, '_id');
        $devs = [];
        foreach ($this->ls($c, $ref, '/stat/device') as $d) $devs[strtolower((string)($d['mac'] ?? ''))] = $d;

        $ssids = []; $macs = []; $every = false; $groups = [];
        $wl = array_filter($this->ls($c, $ref, '/rest/wlanconf'), fn($w) => ($w['enabled'] ?? false) && (string)($w['networkconf_id'] ?? '') === $net);
        if ($wl) try { foreach ($this->legacy($c, 'GET', '/v2/api/site/' . rawurlencode($ref) . '/apgroups') as $g) if (is_array($g)) $groups[(string)($g['_id'] ?? '')] = array_map('strtolower', (array)($g['device_macs'] ?? [])); } catch (\Throwable) {}
        foreach ($wl as $w) {
            $ssids[] = (string)($w['name'] ?? '');
            if (($w['ap_group_mode'] ?? '') === 'all' || !$groups) $every = true;
            foreach ((array)($w['ap_group_ids'] ?? []) as $g) $macs = array_merge($macs, $groups[$g] ?? []);
        }
        $q = trim((string)($a['ap'] ?? ''));
        $aps = array_filter($devs, fn($d, $m) => ($d['type'] ?? '') === 'uap' && ($q !== '' ? mb_stripos((string)($d['name'] ?? ''), $q) !== false : (!$ssids || $every || in_array($m, $macs, true))), ARRAY_FILTER_USE_BOTH);
        if (!$aps) throw new \InvalidArgumentException($q !== '' ? "ไม่พบ AP \"$q\"" : 'ไม่พบ AP ที่ปล่อย SSID บน VLAN นี้');

        $bad = []; $seen = []; $rows = []; $tops = []; $unknown = 0;
        $check = function (array $sw, int $idx, string $role, string $ap) use ($net, $nets, $prof, &$bad, &$seen): ?bool {
            $k = ($sw['mac'] ?? '') . "/$idx";
            $seen[$k] ??= self::vlanPort($sw, $idx, $net, $nets, $prof, $role);
            if ($seen[$k][0] === false) { $bad[$k] ??= $seen[$k][1] + ['affected_aps' => []]; $bad[$k]['affected_aps'][] = $ap; }
            return $seen[$k][0];
        };
        foreach ($aps as $m => $d) {
            $name = (string)($d['name'] ?? $m); $row = ['ap' => $name, 'online' => (int)($d['state'] ?? 0) === 1, 'path' => []]; $fail = []; $cur = $d; $hit = []; $blind = false;
            for ($i = 0; $i < 12; $i++) {
                $hit[strtolower((string)($cur['mac'] ?? ''))] = true;
                $u = (array)($cur['uplink'] ?? []) ?: (array)($cur['last_uplink'] ?? []);
                if (($cur['type'] ?? '') === 'usw') {       // ขาออกของสวิตช์ตัวนี้เอง
                    $own = 0;
                    foreach ((array)($cur['port_table'] ?? []) as $p) if (!empty($p['is_uplink'])) $own = (int)$p['port_idx'];
                    $own = $own ?: (int)($u['port_idx'] ?? 0);
                    if ($own && $check($cur, $own, 'uplink', $name) === false) $fail[] = ($cur['name'] ?? '') . " พอร์ต $own";
                    $row['path'][] = ($cur['name'] ?? $cur['mac']) . ($own ? " พอร์ต $own ขึ้น" : '');
                }
                $pm = strtolower((string)($u['uplink_mac'] ?? '')); $pp = (int)($u['uplink_remote_port'] ?? 0);
                if (!isset($devs[$pm]) || isset($hit[$pm])) {
                    if (($cur['type'] ?? '') === 'usw') $tops[$cur['name'] ?? $cur['mac']] = $own ?? 0; else $blind = true;
                    break;
                }
                $up = $devs[$pm];
                if (($up['type'] ?? '') === 'usw') {
                    if (!$pp) $blind = true;
                    elseif ($check($up, $pp, 'ลงไปหา ' . ($cur['name'] ?? $cur['mac']), $name) === false) $fail[] = ($up['name'] ?? '') . " พอร์ต $pp";
                    $row['path'][] = ($up['name'] ?? $pm) . ($pp ? " พอร์ต $pp ลง" : ' (ไม่ทราบพอร์ต)');
                } else $row['path'][] = ($up['name'] ?? $pm) . ' (mesh)';
                $cur = $up;
            }
            $row['path'] = implode(' → ', $row['path']);
            if ($blind) { $unknown++; $row['note'] = 'ไล่เส้นทางไม่ครบ (controller ไม่บอกพอร์ตบางช่วง)'; }
            $rows[] = $row + ['result' => $fail ? 'ถูกกั้นที่ ' . implode(', ', $fail) : ($blind ? 'ไม่แน่ใจ' : 'ผ่านทุกพอร์ตของ UniFi')];
        }
        $o = ['console' => $c, 'site' => $site, 'vlan' => self::vlanLabel($nets[$net]), 'ssids' => $ssids ?: 'ไม่มี SSID ใช้ VLAN นี้ (ตรวจทุก AP แทน)', 'aps_checked' => count($rows),
            'aps_blocked' => count(array_filter($rows, fn($r) => str_starts_with($r['result'], 'ถูกกั้น'))), 'blocked_ports' => array_values($bad), 'aps' => $rows];
        if ($unknown) $o['aps_unknown'] = $unknown;
        $o['beyond_unifi'] = 'ตรวจได้ถึงสวิตช์ UniFi ตัวบนสุดเท่านั้น: ' . (implode(', ', array_map(fn($n, $p) => $n . ($p ? " พอร์ต $p" : ''), array_keys($tops), $tops)) ?: '-') . ' — อุปกรณ์ที่ต่อจากพอร์ตนี้ (สวิตช์ยี่ห้ออื่น/router) ต้องส่ง VLAN นี้แบบ tagged ด้วย';
        if ($bad) $o['fix'] = 'unifi_port_set mac=<switch_mac> port=<port> tagged_vlans="+' . $nets[$net]['vlan'] . '" ทีละพอร์ต (ดูแผนก่อนยืนยัน)';
        return $o;
    }

    private function vlanTools(array $one): array
    {
        return [
            ['name' => 'unifi_vlan_check', 'write' => false, 'description' => 'ไล่หาพอร์ตสวิตช์ UniFi ที่กั้น VLAN: เริ่มจาก AP ที่ปล่อย SSID บน VLAN นั้น ขึ้นไปตาม uplink ถึงสวิตช์ตัวบนสุด — ใช้เมื่อ client ต่อ WiFi ได้แต่ไม่ได้ IP หรือ UniFi เตือนว่า VLAN is not tagged on uplink',
             'params' => $one + ['site' => ['string', 'ชื่อ site', true], 'vlan' => ['string', 'เลข VLAN เช่น 90 หรือชื่อเครือข่าย', true], 'ap' => ['string', 'ส่วนของชื่อ AP (ไม่ใส่ = ทุก AP ที่ปล่อย SSID บน VLAN นี้)', false]],
             'fn' => fn($a) => $this->vlanCheck($a)],
        ];
    }
}
