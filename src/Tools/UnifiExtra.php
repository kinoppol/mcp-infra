<?php
namespace Mcp\Tools;

/**
 * tool เพิ่มเติมของ UniFi (legacy Network API ผ่าน API key) — ใช้ใน class Unifi
 * สถานะ: tool อ่านทดสอบกับ controller จริงแล้ว · tool แก้ไขยังไม่ได้ลองกับของจริง (ลองกับอุปกรณ์ตัวเดียวก่อน)
 */
trait UnifiExtra
{
    private static function staMac(string $m): string
    {
        $h = strtolower(preg_replace('/[^0-9A-Fa-f]/', '', $m) ?? '');
        if (strlen($h) !== 12) throw new \InvalidArgumentException('MAC ไม่ถูกต้อง');
        return implode(':', str_split($h, 2));
    }

    private function ls(string $c, string $ref, string $sub): array
    {
        return (array)($this->legacy($c, 'GET', '/api/s/' . rawurlencode($ref) . $sub)['data'] ?? []);
    }

    /** ตัด field ที่เป็นความลับ (x_passphrase, x_psk, …) */
    private static function noSecret(array $r): array
    {
        foreach ($r as $k => $v) {
            if (preg_match('/^x_|passphrase|password|secret|psk|private/i', (string)$k)) { $r[$k] = '******'; continue; }
            if (is_array($v)) $r[$k] = self::noSecret($v);
        }
        return $r;
    }

    /** ชื่อ client จาก MAC (ไว้แสดงในแผน/ผลลัพธ์) */
    private function staName(string $c, string $ref, string $mac): string
    {
        foreach ($this->ls($c, $ref, '/stat/sta') as $s) if (strtolower((string)($s['mac'] ?? '')) === $mac) return (string)($s['name'] ?? $s['hostname'] ?? $mac);
        foreach ($this->ls($c, $ref, '/rest/user') as $s) if (strtolower((string)($s['mac'] ?? '')) === $mac) return (string)($s['name'] ?? $s['hostname'] ?? $mac) . ' (ไม่ได้ออนไลน์)';
        return "$mac (ไม่พบในรายการ client)";
    }

    private function staCmd(array $a, string $cmd, bool $apply): array
    {
        $c = $this->pick($a);
        [$ref, $site] = $this->siteRef($c, $a);
        $mac = self::staMac((string)$a['mac']);
        $o = ['console' => $c, 'site' => $site, 'client' => $this->staName($c, $ref, $mac), 'mac' => $mac, 'action' => $cmd];
        if (!$apply) return $o + ['note' => 'แผนเท่านั้น ยังไม่ได้ทำ'];
        $this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/cmd/stamgr', ['cmd' => $cmd, 'mac' => $mac]);
        return $o + ['done' => true];
    }

    /** พอร์ตสวิตช์ที่อ่านง่าย */
    private static function portView(array $p, array $profiles, array $nets): array
    {
        return array_filter([
            'port' => (int)($p['port_idx'] ?? 0), 'name' => $p['name'] ?? '', 'up' => (bool)($p['up'] ?? false),
            'speed_mbps' => $p['speed'] ?? null, 'full_duplex' => $p['full_duplex'] ?? null, 'uplink' => !empty($p['is_uplink']) ?: null,
            'poe_mode' => $p['poe_mode'] ?? null, 'poe_power_w' => isset($p['poe_power']) ? (float)$p['poe_power'] : null,
            'profile' => isset($p['portconf_id']) ? ($profiles[$p['portconf_id']] ?? $p['portconf_id']) : null,
            'native_network' => isset($p['native_networkconf_id']) ? ($nets[$p['native_networkconf_id']] ?? $p['native_networkconf_id']) : null,
            'stp_state' => $p['stp_state'] ?? null, 'errors' => ((int)($p['rx_errors'] ?? 0) + (int)($p['tx_errors'] ?? 0)) ?: null,
            'neighbor' => $p['lldp_table'][0]['lldp_system_name'] ?? null,
        ], fn($v) => $v !== null && $v !== '');
    }

    /** แก้ค่าพอร์ตสวิตช์ผ่าน port_overrides */
    private function portApply(array $a, bool $apply): array
    {
        $c = $this->pick($a);
        [$ref, $dev] = $this->legacyDevice($c, $a);
        if (($dev['type'] ?? '') !== 'usw') throw new \InvalidArgumentException('อุปกรณ์นี้ไม่ใช่สวิตช์ UniFi');
        $idx = (int)($a['port'] ?? 0);
        $port = null;
        foreach ((array)($dev['port_table'] ?? []) as $p) if ((int)($p['port_idx'] ?? 0) === $idx) $port = $p;
        if (!$port) throw new \InvalidArgumentException("ไม่พบพอร์ต $idx");
        $ov = array_values((array)($dev['port_overrides'] ?? []));
        $i = null;
        foreach ($ov as $k => $o) if ((int)($o['port_idx'] ?? 0) === $idx) $i = $k;
        $cur = $i !== null ? $ov[$i] : ['port_idx' => $idx];
        $new = $cur; $changes = [];
        $set = function (string $k, $v, string $label) use (&$new, &$changes, $port) {
            $old = $new[$k] ?? $port[$k] ?? '-';
            if ((string)$old === (string)$v) return;
            $new[$k] = $v; $changes[] = "$label: $old → $v";
        };
        if (isset($a['poe_mode'])) {
            if (!in_array($a['poe_mode'], ['auto', 'off', 'pasv24', 'passthrough'], true)) throw new \InvalidArgumentException('poe_mode: auto, off, pasv24, passthrough');
            if (!isset($port['poe_mode'])) throw new \InvalidArgumentException("พอร์ต $idx ไม่รองรับ PoE");
            $set('poe_mode', $a['poe_mode'], 'PoE');
        }
        if (isset($a['name'])) $set('name', mb_substr(trim((string)$a['name']), 0, 64), 'ชื่อพอร์ต');
        if (isset($a['enabled'])) {
            if (!empty($port['is_uplink']) && !$a['enabled']) throw new \InvalidArgumentException("พอร์ต $idx เป็น uplink — ปิดแล้วสวิตช์จะหลุดจาก controller");
            $set('forward', $a['enabled'] ? 'all' : 'disabled', 'การส่งข้อมูล');
        }
        if (isset($a['profile'])) {
            $pid = null;
            foreach ($this->ls($c, $ref, '/rest/portconf') as $p) if (strcasecmp((string)($p['name'] ?? ''), (string)$a['profile']) === 0) $pid = $p['_id'];
            if (!$pid) throw new \InvalidArgumentException('ไม่พบ port profile "' . $a['profile'] . '" (ดู unifi_port_profiles)');
            $set('portconf_id', $pid, 'port profile');
        }
        if (!$changes) throw new \InvalidArgumentException('ไม่มีอะไรเปลี่ยน — ระบุ poe_mode, enabled, name หรือ profile ที่ต่างจากเดิม');
        $o = ['console' => $c, 'switch' => $dev['name'] ?? $dev['mac'], 'port' => $idx, 'port_name' => $port['name'] ?? '', 'changes' => $changes];
        if (!$apply) return $o + ['note' => 'แผนเท่านั้น ยังไม่ได้เปลี่ยน · ' . (!empty($port['up']) ? 'มีอุปกรณ์ต่ออยู่ที่พอร์ตนี้' : 'พอร์ตนี้ไม่มีอุปกรณ์ต่อ')];
        if ($i === null) $ov[] = $new; else $ov[$i] = $new;
        $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/device/' . rawurlencode((string)$dev['_id']), ['port_overrides' => $ov]);
        return $o + ['done' => true];
    }

    private function extraTools(array $one): array
    {
        $site = ['site' => ['string', 'ชื่อ site', true]];
        $mac = ['mac' => ['string', 'MAC ของ client', true]];
        $dev = ['mac' => ['string', 'MAC ของอุปกรณ์ UniFi', true]];
        $nameMaps = function (string $c, string $ref): array {
            $prof = []; $nets = [];
            foreach ($this->ls($c, $ref, '/rest/portconf') as $p) $prof[$p['_id'] ?? ''] = $p['name'] ?? '';
            foreach ($this->ls($c, $ref, '/rest/networkconf') as $n) $nets[$n['_id'] ?? ''] = $n['name'] ?? '';
            return [$prof, $nets];
        };
        return [
            // ---------------------------------------------------------------- อ่าน
            ['name' => 'unifi_health', 'write' => false, 'description' => 'สุขภาพของ site UniFi แยกส่วน (wlan/lan/wan/www/vpn): จำนวนอุปกรณ์ออนไลน์/ออฟไลน์, client, latency/ความเร็วอินเทอร์เน็ต',
             'params' => $one + $site,
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 return ['console' => $c, 'site' => $s, 'subsystems' => array_map(fn($h) => array_filter(array_intersect_key((array)$h, array_flip(['subsystem', 'status', 'num_ap', 'num_sw', 'num_gw', 'num_adopted', 'num_disconnected', 'num_pending', 'num_user', 'num_guest', 'num_iot', 'latency', 'drops', 'xput_up', 'xput_down', 'speedtest_status', 'wan_ip', 'isp_name', 'tx_bytes-r', 'rx_bytes-r'])), fn($v) => $v !== null), $this->ls($c, $ref, '/stat/health'))];
             }],
            ['name' => 'unifi_networks', 'write' => false, 'description' => 'เครือข่าย/VLAN ของ site UniFi: ชื่อ, VLAN id, subnet, DHCP (ไม่แสดงรหัสผ่าน/คีย์)',
             'params' => $one + $site,
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 return ['console' => $c, 'site' => $s, 'networks' => array_map(fn($n) => array_filter(['name' => $n['name'] ?? '', 'purpose' => $n['purpose'] ?? '', 'vlan' => $n['vlan'] ?? (!empty($n['vlan_enabled']) ? '?' : null),
                     'subnet' => $n['ip_subnet'] ?? null, 'dhcp' => isset($n['dhcpd_enabled']) ? ($n['dhcpd_enabled'] ? ($n['dhcpd_start'] ?? '') . ' – ' . ($n['dhcpd_stop'] ?? '') : 'ปิด') : null,
                     'enabled' => $n['enabled'] ?? null, 'igmp_snooping' => $n['igmp_snooping'] ?? null], fn($v) => $v !== null && $v !== ''), $this->ls($c, $ref, '/rest/networkconf'))];
             }],
            ['name' => 'unifi_switch_ports', 'write' => false, 'description' => 'พอร์ตของสวิตช์ UniFi: up/down, ความเร็ว, PoE (โหมด/วัตต์), port profile, native VLAN, STP, error, อุปกรณ์ข้างเคียง (LLDP) — ไม่ระบุ mac = ทุกสวิตช์ใน site',
             'params' => $one + $site + ['mac' => ['string', 'MAC ของสวิตช์ (ไม่บังคับ)', false], 'down_only' => ['boolean', 'แสดงเฉพาะพอร์ตที่ down', false]],
             'fn' => function ($a) use ($nameMaps) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 [$prof, $nets] = $nameMaps($c, $ref);
                 $want = empty($a['mac']) ? '' : str_replace(':', '', self::staMac((string)$a['mac']));
                 $out = [];
                 foreach ($this->ls($c, $ref, '/stat/device') as $d) {
                     if (($d['type'] ?? '') !== 'usw' || ($want !== '' && str_replace(':', '', strtolower((string)$d['mac'])) !== $want)) continue;
                     $ports = array_map(fn($p) => self::portView((array)$p, $prof, $nets), (array)($d['port_table'] ?? []));
                     if (!empty($a['down_only'])) $ports = array_values(array_filter($ports, fn($p) => empty($p['up'])));
                     $out[] = ['switch' => $d['name'] ?? $d['mac'], 'mac' => $d['mac'] ?? '', 'model' => self::modelName($d), 'online' => (int)($d['state'] ?? 0) === 1,
                         'poe_budget_w' => $d['total_max_power'] ?? null, 'ports' => $ports];
                 }
                 if (!$out) throw new \InvalidArgumentException('ไม่พบสวิตช์' . ($want ? ' MAC นี้' : '') . ' ใน site');
                 return ['console' => $c, 'site' => $s, 'switches' => $out];
             }],
            ['name' => 'unifi_port_profiles', 'write' => false, 'description' => 'port profile ของ site UniFi (ใช้กับ unifi_port_set profile=…)',
             'params' => $one + $site,
             'fn' => function ($a) use ($nameMaps) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a); [, $nets] = $nameMaps($c, $ref);
                 return ['console' => $c, 'site' => $s, 'profiles' => array_map(fn($p) => array_filter(['name' => $p['name'] ?? '', 'forward' => $p['forward'] ?? null, 'poe_mode' => $p['poe_mode'] ?? null,
                     'native_network' => isset($p['native_networkconf_id']) ? ($nets[$p['native_networkconf_id']] ?? '') : null, 'speed' => $p['speed'] ?? null], fn($v) => $v !== null && $v !== ''), $this->ls($c, $ref, '/rest/portconf'))];
             }],
            ['name' => 'unifi_ap_load', 'write' => false, 'description' => 'ภาระของ AP แต่ละตัว: จำนวน client ต่อคลื่น, channel utilization (%), satisfaction, ช่องที่ใช้จริง — ใช้หา AP ที่แน่น/ช่องชนกัน',
             'params' => $one + $site + ['ap_group' => ['string', 'ชื่อ AP group', false], 'name_contains' => ['string', 'ส่วนของชื่อ AP', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 $rows = [];
                 foreach ($this->targetAps($c, $ref, $a, false) as $d) {
                     $r = [];
                     foreach ((array)($d['radio_table_stats'] ?? []) as $x) {
                         $band = array_search($x['radio'] ?? '', self::BAND, true) ?: ($x['radio'] ?? '?');
                         $r[$band] = array_filter(['channel' => $x['channel'] ?? null, 'clients' => $x['num_sta'] ?? null, 'util_total' => $x['cu_total'] ?? null,
                             'util_self_tx' => $x['cu_self_tx'] ?? null, 'util_self_rx' => $x['cu_self_rx'] ?? null, 'satisfaction' => $x['satisfaction'] ?? null], fn($v) => $v !== null);
                     }
                     $rows[] = ['ap' => $d['name'] ?? $d['mac'], 'online' => (int)($d['state'] ?? 0) === 1, 'clients' => (int)($d['num_sta'] ?? 0), 'satisfaction' => $d['satisfaction'] ?? null, 'radios' => $r];
                 }
                 usort($rows, fn($x, $y) => $y['clients'] <=> $x['clients']);
                 return ['console' => $c, 'site' => $s, 'aps' => $rows];
             }],
            ['name' => 'unifi_wifi_clients', 'write' => false, 'description' => 'client WiFi พร้อมคุณภาพสัญญาณ: AP, SSID, คลื่น/ช่อง, RSSI/signal, tx/rx rate, satisfaction — เรียงจากสัญญาณแย่สุด (หาเครื่องที่สัญญาณอ่อน/ต่อ AP ไกล)',
             'params' => $one + $site + ['ap' => ['string', 'กรองตามชื่อ AP (บางส่วน)', false], 'ssid' => ['string', 'กรองตาม SSID', false], 'limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 100)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 $apn = [];
                 foreach ($this->ls($c, $ref, '/stat/device') as $d) $apn[strtolower((string)($d['mac'] ?? ''))] = $d['name'] ?? $d['mac'];
                 $rows = [];
                 foreach ($this->ls($c, $ref, '/stat/sta') as $x) {
                     if (!empty($x['is_wired'])) continue;
                     $r = ['client' => $x['name'] ?? $x['hostname'] ?? $x['mac'], 'mac' => $x['mac'] ?? '', 'ip' => $x['ip'] ?? '', 'ap' => $apn[strtolower((string)($x['ap_mac'] ?? ''))] ?? ($x['ap_mac'] ?? ''),
                         'ssid' => $x['essid'] ?? '', 'band' => ['ng' => '2g', 'na' => '5g', '6e' => '6g'][$x['radio'] ?? ''] ?? ($x['radio'] ?? ''), 'channel' => $x['channel'] ?? null,
                         'signal_dbm' => $x['signal'] ?? null, 'rssi' => $x['rssi'] ?? null, 'tx_rate_mbps' => isset($x['tx_rate']) ? round($x['tx_rate'] / 1000) : null,
                         'rx_rate_mbps' => isset($x['rx_rate']) ? round($x['rx_rate'] / 1000) : null, 'satisfaction' => $x['satisfaction'] ?? null, 'proto' => $x['radio_proto'] ?? null];
                     if (!empty($a['ap']) && !str_contains(mb_strtolower((string)$r['ap']), mb_strtolower((string)$a['ap']))) continue;
                     if (!empty($a['ssid']) && strcasecmp((string)$r['ssid'], (string)$a['ssid']) !== 0) continue;
                     $rows[] = $r;
                 }
                 usort($rows, fn($x, $y) => ($x['signal_dbm'] ?? 0) <=> ($y['signal_dbm'] ?? 0));
                 $weak = count(array_filter($rows, fn($r) => ($r['signal_dbm'] ?? 0) < -75));
                 return ['console' => $c, 'site' => $s, 'total' => count($rows), 'weak_below_-75dbm' => $weak, 'clients' => array_slice($rows, 0, max(1, min(1000, (int)($a['limit'] ?? 100))))];
             }],
            ['name' => 'unifi_blocked_clients', 'write' => false, 'description' => 'client ที่ถูกบล็อกใน site UniFi',
             'params' => $one + $site,
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 $rows = array_values(array_map(fn($u) => ['name' => $u['name'] ?? $u['hostname'] ?? '', 'mac' => $u['mac'] ?? '', 'note' => $u['note'] ?? ''],
                     array_filter($this->ls($c, $ref, '/rest/user'), fn($u) => !empty($u['blocked']))));
                 return ['console' => $c, 'site' => $s, 'blocked' => $rows];
             }],
            ['name' => 'unifi_rogue_aps', 'write' => false, 'description' => 'AP ข้างเคียง/แปลกปลอมที่ AP ของเราได้ยิน (SSID, ช่อง, สัญญาณ) — ใช้ดูการรบกวนช่องสัญญาณ',
             'params' => $one + $site + ['hours' => ['integer', 'ย้อนหลังกี่ชั่วโมง (ค่าเริ่มต้น 24)', false], 'band' => ['string', '2g หรือ 5g (ไม่บังคับ)', false], 'limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 100)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 $apn = []; $own = [];
                 foreach ($this->ls($c, $ref, '/stat/device') as $d) {
                     $apn[strtolower((string)($d['mac'] ?? ''))] = $d['name'] ?? $d['mac'];
                     foreach ((array)($d['vap_table'] ?? []) as $v) $own[strtolower((string)($v['bssid'] ?? ''))] = true;
                 }
                 $rows = (array)($this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/stat/rogueap', ['within' => max(1, min(720, (int)($a['hours'] ?? 24)))])['data'] ?? []);
                 $band = self::BAND[$a['band'] ?? ''] ?? '';
                 $rows = array_values(array_filter(array_map(fn($r) => ['ssid' => $r['essid'] ?? '', 'bssid' => $r['bssid'] ?? '', 'band' => $r['radio'] ?? '', 'channel' => $r['channel'] ?? null,
                     'signal_dbm' => $r['signal'] ?? null, 'heard_by' => $apn[strtolower((string)($r['ap_mac'] ?? ''))] ?? ($r['ap_mac'] ?? ''), 'is_ubnt' => $r['is_ubnt'] ?? null,
                     'is_rogue' => $r['is_rogue'] ?? null], $rows), fn($r) => ($band === '' || $r['band'] === $band) && !isset($own[strtolower((string)$r['bssid'])])));
                 usort($rows, fn($x, $y) => ($y['signal_dbm'] ?? -200) <=> ($x['signal_dbm'] ?? -200));
                 $uniq = [];   // BSSID เดียวกันได้ยินจากหลาย AP → เก็บค่าที่แรงสุด
                 foreach ($rows as $r) $uniq[strtolower((string)$r['bssid'])] ??= $r;
                 $rows = array_values($uniq);
                 $byCh = [];
                 foreach ($rows as $r) $byCh[(string)$r['channel']] = ($byCh[(string)$r['channel']] ?? 0) + 1;
                 ksort($byCh, SORT_NATURAL);
                 return ['console' => $c, 'site' => $s, 'unique_bssids' => count($rows), 'per_channel' => $byCh, 'neighbors' => array_slice($rows, 0, max(1, min(1000, (int)($a['limit'] ?? 100))))];
             }],
            ['name' => 'unifi_rf_scan_results', 'write' => false, 'description' => 'ผล RF/spectrum scan ล่าสุดของ AP (ความหนาแน่นของแต่ละช่อง) — สั่งสแกนใหม่ด้วย unifi_rf_scan',
             'params' => $one + $site + $dev,
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $d] = $this->legacyDevice($c, $a);
                 $r = $this->ls($c, $ref, '/stat/spectrum-scan/' . strtolower((string)$d['mac']));
                 $x = (array)($r[0] ?? []);
                 return ['console' => $c, 'ap' => $d['name'] ?? $d['mac'], 'scanning' => $x['spectrum_scanning'] ?? null,
                     'channels' => array_map(fn($t) => array_filter(['band' => $t['radio'] ?? '', 'channel' => $t['channel'] ?? null, 'width' => $t['width'] ?? null,
                         'utilization' => $t['utilization'] ?? null, 'interference' => $t['interference'] ?? null, 'interference_type' => $t['interference_type'] ?? null], fn($v) => $v !== null && $v !== ''), (array)($x['spectrum_table'] ?? []))];
             }],
            ['name' => 'unifi_firewall_rules', 'write' => false, 'description' => 'firewall rule และ port forward ที่ตั้งใน UniFi (ใช้ได้เมื่อ gateway เป็น UniFi)',
             'params' => $one + $site,
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 $pick = fn(array $r, array $k) => array_filter(array_intersect_key($r, array_flip($k)), fn($v) => $v !== '' && $v !== null && $v !== []);
                 return ['console' => $c, 'site' => $s,
                     'rules' => array_map(fn($r) => $pick((array)$r, ['name', 'enabled', 'ruleset', 'rule_index', 'action', 'protocol', 'src_address', 'src_firewallgroup_ids', 'dst_address', 'dst_port', 'dst_firewallgroup_ids']), $this->ls($c, $ref, '/rest/firewallrule')),
                     'port_forwards' => array_map(fn($r) => $pick((array)$r, ['name', 'enabled', 'proto', 'src', 'dst_port', 'fwd', 'fwd_port', 'pfwd_interface']), $this->ls($c, $ref, '/rest/portforward'))];
             }],

            // ---------------------------------------------------------------- แก้ไข
            ['name' => 'unifi_client_block', 'write' => true, 'description' => 'บล็อก client ด้วย MAC ใน site UniFi (ต่อ WiFi/เครือข่ายไม่ได้จนกว่าจะปลด)',
             'params' => $one + $site + $mac,
             'preview' => fn($a) => $this->staCmd($a, 'block-sta', false), 'fn' => fn($a) => $this->staCmd($a, 'block-sta', true)],
            ['name' => 'unifi_client_unblock', 'write' => true, 'description' => 'ปลดบล็อก client ด้วย MAC ใน site UniFi',
             'params' => $one + $site + $mac,
             'preview' => fn($a) => $this->staCmd($a, 'unblock-sta', false), 'fn' => fn($a) => $this->staCmd($a, 'unblock-sta', true)],
            ['name' => 'unifi_client_reconnect', 'write' => true, 'description' => 'เตะ client ให้ต่อ WiFi ใหม่ (หลุดไม่กี่วินาที — ใช้ให้ไปเกาะ AP ที่ใกล้กว่า)',
             'params' => $one + $site + $mac,
             'preview' => fn($a) => $this->staCmd($a, 'kick-sta', false), 'fn' => fn($a) => $this->staCmd($a, 'kick-sta', true)],
            ['name' => 'unifi_port_set', 'write' => true,
             'description' => 'ตั้งค่าพอร์ตสวิตช์ UniFi หนึ่งพอร์ต: poe_mode (auto/off/pasv24/passthrough), enabled (เปิด/ปิดพอร์ต), name, profile (ชื่อ port profile) · เรียกครั้งแรกโดยไม่ส่ง confirm จะได้แผน · ปิดพอร์ต/PoE แล้วอุปกรณ์ที่ต่อจะดับ · ปิด uplink ไม่ได้',
             'params' => $one + $site + ['mac' => ['string', 'MAC ของสวิตช์', true], 'port' => ['integer', 'หมายเลขพอร์ต', true],
                 'poe_mode' => ['string', 'auto, off, pasv24, passthrough', false], 'enabled' => ['boolean', 'false = ปิดพอร์ต', false],
                 'name' => ['string', 'ชื่อพอร์ต', false], 'profile' => ['string', 'ชื่อ port profile (unifi_port_profiles)', false]],
             'preview' => fn($a) => $this->portApply($a, false), 'fn' => fn($a) => $this->portApply($a, true)],
            ['name' => 'unifi_device_rename', 'write' => true, 'description' => 'เปลี่ยนชื่ออุปกรณ์ UniFi (AP/สวิตช์) — ไม่กระทบผู้ใช้',
             'params' => $one + $site + $dev + ['name' => ['string', 'ชื่อใหม่', true]],
             'preview' => function ($a) { $c = $this->pick($a); [, $d] = $this->legacyDevice($c, $a); return ['device' => $d['mac'], 'name' => ($d['name'] ?? '-') . ' → ' . trim((string)$a['name'])]; },
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $d] = $this->legacyDevice($c, $a);
                 $name = mb_substr(trim((string)$a['name']), 0, 64);
                 if ($name === '') throw new \InvalidArgumentException('ต้องระบุชื่อ');
                 $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/device/' . rawurlencode((string)$d['_id']), ['name' => $name]);
                 return ['console' => $c, 'device' => $d['mac'], 'from' => $d['name'] ?? '', 'to' => $name];
             }],
            ['name' => 'unifi_rf_scan', 'write' => true, 'description' => 'สั่ง AP ทำ RF/spectrum scan (ใช้ 2–5 นาที ระหว่างนั้น client บน AP นั้นหลุด) แล้วดูผลด้วย unifi_rf_scan_results — ทำนอกเวลาใช้งาน',
             'params' => $one + $site + $dev,
             'preview' => function ($a) { $c = $this->pick($a); [, $d] = $this->legacyDevice($c, $a); return ['ap' => $d['name'] ?? $d['mac'], 'clients_will_drop' => (int)($d['num_sta'] ?? 0)]; },
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $d] = $this->legacyDevice($c, $a);
                 if (($d['type'] ?? '') !== 'uap') throw new \InvalidArgumentException('สแกนได้เฉพาะ AP');
                 $this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/cmd/devmgr', ['cmd' => 'spectrum-scan', 'mac' => $d['mac']]);
                 return ['console' => $c, 'ap' => $d['name'] ?? $d['mac'], 'started' => true, 'next' => 'รอ 3–5 นาทีแล้วเรียก unifi_rf_scan_results'];
             }],
        ];
    }
}
