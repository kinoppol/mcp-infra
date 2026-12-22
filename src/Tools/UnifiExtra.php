<?php
namespace Mcp\Tools;

/**
 * tool เพิ่มเติมของ UniFi (legacy Network API ผ่าน API key) — ใช้ใน class Unifi
 * สถานะ: tool อ่านทดสอบกับ controller จริงแล้ว · tool แก้ไขยังไม่ได้ลองกับของจริง (ลองกับอุปกรณ์ตัวเดียวก่อน)
 */
trait UnifiExtra
{
    /** เครื่อง WiFi ที่ต่อ SSID เหล่านี้อยู่ + SSID ที่ไม่มีรหัส/ไม่พบ (ใช้ใน GuestPass) */
    public function ssidClients(string $console, string $site, array $ssids): array
    {
        $a = ['console' => $console, 'site' => $site];
        $c = $this->pick($a); [$ref] = $this->siteRef($c, $a);
        $open = []; $found = [];
        foreach ($this->ls($c, $ref, '/rest/wlanconf') as $w) {
            $n = (string)($w['name'] ?? '');
            if (!in_array($n, $ssids, true)) continue;
            $found[$n] = true;
            if (!in_array($w['security'] ?? '', ['wpapsk', 'wpaeap'], true)) $open[$n] = true;
        }
        $out = [];
        foreach ($this->ls($c, $ref, '/stat/sta') as $x) {
            if (!empty($x['is_wired']) || empty($x['mac']) || !in_array((string)($x['essid'] ?? ''), $ssids, true)) continue;
            $out[] = ['mac' => strtolower((string)$x['mac']), 'name' => (string)($x['name'] ?? $x['hostname'] ?? ''), 'ssid' => (string)$x['essid'], 'ip' => (string)($x['ip'] ?? '')];
        }
        return ['clients' => $out, 'open' => array_map('strval', array_keys($open)), 'missing' => array_values(array_diff($ssids, array_map('strval', array_keys($found))))];
    }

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

    /**
     * สถิติย้อนหลังจาก stat/report/{interval}.{type} ของ controller
     * ข้อมูลที่ย้อนได้ขึ้นกับ Data Retention ของ controller (ค่าเริ่มต้นราว 5minutes ≈ 1 วัน, hourly ≈ 7 วัน, daily ≈ 1 ปี)
     */
    private function statsHistory(array $a): array
    {
        $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
        $interval = (string)($a['interval'] ?? '') ?: 'hourly';
        $type = (string)($a['type'] ?? '') ?: 'site';
        $span = ['5minutes' => 300, 'hourly' => 3600, 'daily' => 86400][$interval] ?? throw new \InvalidArgumentException('interval ต้องเป็น 5minutes, hourly หรือ daily');
        $maxRange = ['5minutes' => 2 * 86400, 'hourly' => 31 * 86400, 'daily' => 400 * 86400][$interval];
        if (!in_array($type, ['site', 'ap', 'user'], true)) throw new \InvalidArgumentException('type ต้องเป็น site, ap หรือ user');

        $parse = function (string $k) use ($a): ?int {
            $v = trim((string)($a[$k] ?? ''));
            if ($v === '') return null;
            $t = strtotime($v);
            if ($t === false) throw new \InvalidArgumentException("$k อ่านไม่ออก: \"$v\" (ใช้รูปแบบ 2026-12-08 07:00)");
            return $t;
        };
        $end = $parse('end') ?? time();
        $start = $parse('start') ?? $end - ['5minutes' => 3 * 3600, 'hourly' => 86400, 'daily' => 7 * 86400][$interval];
        if ($start >= $end) throw new \InvalidArgumentException('start ต้องมาก่อน end');
        if ($end - $start > $maxRange) throw new \InvalidArgumentException("ช่วงเวลายาวเกินไปสำหรับ $interval (สูงสุด " . intdiv($maxRange, 86400) . ' วัน) — ใช้ interval ที่หยาบขึ้น');

        $body = ['start' => $start * 1000, 'end' => $end * 1000];
        $names = [];
        foreach ($this->ls($c, $ref, '/stat/device') as $d) $names[strtolower((string)($d['mac'] ?? ''))] = (string)(($d['name'] ?? '') ?: $d['mac']);
        if ($type === 'site') {
            $body['attrs'] = ['time', 'bytes', 'wlan_bytes', 'wan-tx_bytes', 'wan-rx_bytes', 'num_sta', 'wlan-num_sta', 'lan-num_sta'];
        } elseif ($type === 'ap') {
            // ng-/na- = ต่อคลื่น — controller บางรุ่นไม่มี field เหล่านี้ใน report (จะไม่แสดง)
            $body['attrs'] = ['time', 'bytes', 'tx_bytes', 'rx_bytes', 'num_sta', 'ng-num_sta', 'na-num_sta', 'ng-cu_total', 'na-cu_total', 'ng-tx_retries', 'na-tx_retries', 'ng-tx_packets', 'na-tx_packets'];
            $q = mb_strtolower(trim((string)($a['ap'] ?? '')));
            if ($q !== '') {
                $macs = array_keys(array_filter($names, fn($n, $m) => str_contains(mb_strtolower($n), $q) || str_replace(':', '', $m) === preg_replace('/[^0-9a-f]/', '', $q), ARRAY_FILTER_USE_BOTH));
                if (!$macs) throw new \InvalidArgumentException("ไม่พบ AP \"{$a['ap']}\"");
                $body['macs'] = $macs;
            }
        } else {
            if (empty($a['mac'])) throw new \InvalidArgumentException('type=user ต้องระบุ mac ของ client (คั่นด้วย , ได้)');
            $body['attrs'] = ['time', 'tx_bytes', 'rx_bytes', 'signal'];
            $body['macs'] = array_map(fn($m) => self::staMac(trim($m)), explode(',', (string)$a['mac']));
        }

        $data = (array)($this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . "/stat/report/$interval.$type", $body)['data'] ?? []);
        $mb = fn($b) => round((float)$b / 1048576, 1);
        $fmt = $interval === 'daily' ? 'Y-m-d' : 'Y-m-d H:i';
        $rows = [];
        foreach ($data as $r) {
            $t = (int)($r['time'] ?? 0); $t = $t > 1e11 ? intdiv($t, 1000) : $t;
            if ($t < $start - $span || $t > $end) continue;
            $row = ['time' => date($fmt, $t)];
            if ($type === 'site') {
                $row += ['clients' => isset($r['num_sta']) ? (int)$r['num_sta'] : null, 'wifi_clients' => isset($r['wlan-num_sta']) ? (int)$r['wlan-num_sta'] : null,
                    'wired_clients' => isset($r['lan-num_sta']) ? (int)$r['lan-num_sta'] : null, 'wifi_mb' => isset($r['wlan_bytes']) ? $mb($r['wlan_bytes']) : null,
                    'wan_down_mb' => isset($r['wan-rx_bytes']) ? $mb($r['wan-rx_bytes']) : null, 'wan_up_mb' => isset($r['wan-tx_bytes']) ? $mb($r['wan-tx_bytes']) : null];
            } elseif ($type === 'ap') {
                $m = strtolower((string)($r['ap'] ?? ''));
                if (isset($body['macs']) && !in_array($m, $body['macs'], true)) continue;
                $row +=['ap' => $names[$m] ?? $m, 'clients' => isset($r['num_sta']) ? (int)$r['num_sta'] : null, 'traffic_mb' => $mb($r['bytes'] ?? (($r['tx_bytes'] ?? 0) + ($r['rx_bytes'] ?? 0)))];
                foreach (['ng' => '2g', 'na' => '5g'] as $rk => $bk) {
                    if (isset($r["$rk-num_sta"])) $row["clients_$bk"] = (int)$r["$rk-num_sta"];
                    if (isset($r["$rk-cu_total"])) $row["util_$bk"] = round((float)$r["$rk-cu_total"]);
                    if (!empty($r["$rk-tx_packets"]) && isset($r["$rk-tx_retries"])) $row["tx_retries_pct_$bk"] = round($r["$rk-tx_retries"] * 100 / $r["$rk-tx_packets"], 1);
                }
            } else {
                $row += ['client' => (string)($r['user'] ?? ''), 'download_mb' => $mb($r['rx_bytes'] ?? 0), 'upload_mb' => $mb($r['tx_bytes'] ?? 0),
                    'signal_dbm' => isset($r['signal']) ? round((float)$r['signal']) : null];
            }
            $rows[] = array_filter($row, fn($v) => $v !== null);
        }
        usort($rows, fn($x, $y) => [$x['time'], $x['ap'] ?? $x['client'] ?? ''] <=> [$y['time'], $y['ap'] ?? $y['client'] ?? '']);

        $res = ['console' => $c, 'site' => $s, 'interval' => $interval, 'type' => $type, 'from' => date('Y-m-d H:i', $start), 'to' => date('Y-m-d H:i', $end), 'points' => count($rows)];
        if (!$rows && $data) return $res + ['controller_points' => count($data), 'first_time' => date('Y-m-d H:i', (int)(($data[0]['time'] ?? 0) / 1000)),
            'note' => 'controller ส่งข้อมูลมาแต่อยู่นอกช่วงเวลาที่ขอ — ตรวจ start/end และ time zone'];
        if (!$rows) return $res + ['note' =>'ไม่มีข้อมูลในช่วงนี้ — อาจเลยระยะ Data Retention ของ controller (ลอง interval ที่หยาบขึ้น เช่น hourly/daily หรือเพิ่ม retention ใน Settings › System)'];

        // สรุป: ต่อ AP (type=ap) หรือภาพรวม
        if ($type === 'ap') {
            $sum = [];
            foreach ($rows as $r) {
                $k = $r['ap'];
                $sum[$k] ??= ['ap' => $k, 'peak_clients' => 0, 'peak_at' => null, 'traffic_mb' => 0.0];
                if (($r['clients'] ?? 0) > $sum[$k]['peak_clients']) { $sum[$k]['peak_clients'] = $r['clients']; $sum[$k]['peak_at'] = $r['time']; }
                $sum[$k]['traffic_mb'] = round($sum[$k]['traffic_mb'] + ($r['traffic_mb'] ?? 0), 1);
            }
            usort($sum, fn($x, $y) => $y['peak_clients'] <=> $x['peak_clients'] ?: $y['traffic_mb'] <=> $x['traffic_mb']);
            $res['summary_by_ap'] = array_values($sum);
        } elseif ($type === 'site') {
            $peak = array_reduce($rows, fn($p, $r) => ($r['clients'] ?? -1) > ($p['clients'] ?? -1) ? $r : $p);
            $res['summary'] = ['peak_clients' => $peak['clients'] ?? null, 'peak_at' => $peak['time'] ?? null,
                'wifi_total_mb' => round(array_sum(array_column($rows, 'wifi_mb')), 1), 'wan_down_total_mb' => round(array_sum(array_column($rows, 'wan_down_mb')), 1)];
        }
        $limit = max(1, min(2000, (int)($a['limit'] ?? 500)));
        $res['rows'] = array_slice($rows, 0, $limit);
        if (count($rows) > $limit) $res['truncated'] = count($rows) - $limit . ' แถว (เพิ่ม limit หรือกรอง ap)';
        return $res;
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
    private static function portView(array $p, array $profiles, array $nets, array $dev = [], array $vnets = [], array $profRows = []): array
    {
        return array_filter([
            'port' => (int)($p['port_idx'] ?? 0), 'name' => $p['name'] ?? '', 'up' => (bool)($p['up'] ?? false),
            'speed_mbps' => $p['speed'] ?? null, 'full_duplex' => $p['full_duplex'] ?? null, 'uplink' => !empty($p['is_uplink']) ?: null,
            'poe_mode' => $p['poe_mode'] ?? null, 'poe_power_w' => isset($p['poe_power']) ? (float)$p['poe_power'] : null,
            'profile' => isset($p['portconf_id']) ? ($profiles[$p['portconf_id']] ?? $p['portconf_id']) : null,
            'native_network' => isset($p['native_networkconf_id']) ? ($nets[$p['native_networkconf_id']] ?? $p['native_networkconf_id']) : null,
            'tagged_vlans' => $vnets ? self::vlanText(self::portVlans(self::portConf($dev, $p, $profRows), $vnets), $vnets) : null,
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
            // เปิดพอร์ตที่เปิดอยู่แล้วต้องไม่ไปทับค่า VLAN เดิม
            if (!$a['enabled']) $set('forward', 'disabled', 'การส่งข้อมูล');
            elseif (($new['forward'] ?? $port['forward'] ?? 'all') === 'disabled') $set('forward', ['block_all' => 'native', 'custom' => 'customize'][$new['tagged_vlan_mgmt'] ?? ''] ?? 'all', 'การส่งข้อมูล');
        }
        if (isset($a['profile'])) {
            $pid = null;
            foreach ($this->ls($c, $ref, '/rest/portconf') as $p) if (strcasecmp((string)($p['name'] ?? ''), (string)$a['profile']) === 0) $pid = $p['_id'];
            if (!$pid) throw new \InvalidArgumentException('ไม่พบ port profile "' . $a['profile'] . '" (ดู unifi_port_profiles)');
            $set('portconf_id', $pid, 'port profile');
        }
        $vl = null; $nets = [];
        if (trim((string)($a['native_vlan'] ?? '')) !== '' || trim((string)($a['tagged_vlans'] ?? '')) !== '') {
            if (isset($a['profile'])) throw new \InvalidArgumentException('ตั้ง profile พร้อมกับ VLAN ไม่ได้ เพราะ VLAN มาจาก profile');
            $nets = $this->vlanNets($c, $ref); $n = count($changes);
            $vl = self::vlanMerge(self::portConf(['port_overrides' => [$new]], $port, []), $a, $nets, !empty($port['is_uplink']), $changes);
            if (count($changes) > $n) $new = $vl + $new; else $vl = null;
        }
        if (!$changes) throw new \InvalidArgumentException('ไม่มีอะไรเปลี่ยน — ระบุ poe_mode, enabled, name, profile, native_vlan หรือ tagged_vlans ที่ต่างจากเดิม');
        $o = ['console' => $c, 'switch' => $dev['name'] ?? $dev['mac'], 'port' => $idx, 'port_name' => $port['name'] ?? '', 'changes' => $changes];
        if ($vl) {
            $down = [];
            foreach ($this->ls($c, $ref, '/stat/device') as $x) if (strtolower((string)($x['uplink']['uplink_mac'] ?? '')) === strtolower((string)$dev['mac']) && (int)($x['uplink']['uplink_remote_port'] ?? 0) === $idx) $down[] = $x['name'] ?? $x['mac'];
            if ($down) $o['connected'] = $down;
            if (!empty($port['is_uplink'])) $o['warning'] = 'พอร์ตนี้เป็น uplink ของสวิตช์ มีผลกับทุกอุปกรณ์หลังสวิตช์ตัวนี้';
            elseif ($down && str_contains(implode(' ', $changes), 'native VLAN')) $o['warning'] = 'เปลี่ยน native VLAN อาจทำให้ ' . implode(', ', $down) . ' หลุดจาก controller';
        }
        if (!$apply) return $o + ['note' => 'แผนเท่านั้น ยังไม่ได้เปลี่ยน · ' . (!empty($port['up']) ? 'มีอุปกรณ์ต่ออยู่ที่พอร์ตนี้' : 'พอร์ตนี้ไม่มีอุปกรณ์ต่อ')];
        if ($i === null) $ov[] = $new; else $ov[$i] = $new;
        $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/device/' . rawurlencode((string)$dev['_id']), ['port_overrides' => $ov]);
        if ($vl) {      // อ่านกลับมาเทียบ — controller อาจตัดค่าที่ไม่ยอมรับโดยไม่แจ้งผิดพลาด
            [, $d2] = $this->legacyDevice($c, $a); $p2 = ['port_idx' => $idx];
            $g = self::portVlans(self::portConf(['port_overrides' => $d2['port_overrides'] ?? []], $p2, []), $nets); $w = self::portVlans($vl, $nets);
            sort($g['blocked']); sort($w['blocked']);
            $o += ['verified' => $g === $w] + ($g === $w ? [] : ['now' => self::vlanText($g, $nets)]);
        }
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
            ['name' => 'unifi_switch_ports', 'write' => false, 'description' => 'พอร์ตของสวิตช์ UniFi: up/down, ความเร็ว, PoE (โหมด/วัตต์), port profile, native VLAN, tagged VLAN (VLAN ที่พอร์ตกั้นไว้), STP, error, อุปกรณ์ข้างเคียง (LLDP) — ไม่ระบุ mac = ทุกสวิตช์ใน site',
             'params' => $one + $site + ['mac' => ['string', 'MAC ของสวิตช์ (ไม่บังคับ)', false], 'down_only' => ['boolean', 'แสดงเฉพาะพอร์ตที่ down', false]],
             'fn' => function ($a) use ($nameMaps) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 [$prof, $nets] = $nameMaps($c, $ref);
                 $vnets = $this->vlanNets($c, $ref); $profRows = array_column($this->ls($c, $ref, '/rest/portconf'), null, '_id');
                 $want = empty($a['mac']) ? '' : str_replace(':', '', self::staMac((string)$a['mac']));
                 $out = [];
                 foreach ($this->ls($c, $ref, '/stat/device') as $d) {
                     if (($d['type'] ?? '') !== 'usw' || ($want !== '' && str_replace(':', '', strtolower((string)$d['mac'])) !== $want)) continue;
                     $ports = array_map(fn($p) => self::portView((array)$p, $prof, $nets, $d, $vnets, $profRows), (array)($d['port_table'] ?? []));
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
            ['name' => 'unifi_ap_load', 'write' => false, 'description' => 'ภาระของ AP แต่ละตัว: จำนวน client ต่อคลื่น, channel utilization (%), satisfaction, ช่องที่ใช้จริง — ใช้หา AP ที่แน่น/ช่องชนกัน · util_total ไม่เคยน้อยกว่า util_self_tx + util_self_rx (controller บางรุ่นส่งค่าจากคนละรอบการวัด — util_total_raw คือค่าดิบ และมีธง util_inconsistent) · satisfaction: 0–100, -1 = controller ยังไม่มีข้อมูล (เช่น ไม่มี client), ไม่มี field = controller ไม่ส่งมา',
             'params' => $one + $site + ['ap_group' => ['string', 'ชื่อ AP group', false], 'name_contains' => ['string', 'ส่วนของชื่อ AP', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 $rows = [];
                 foreach ($this->targetAps($c, $ref, $a, false) as $d) {
                     $r = [];
                     foreach ((array)($d['radio_table_stats'] ?? []) as $x) {
                         $band = array_search($x['radio'] ?? '', self::BAND, true) ?: ($x['radio'] ?? '?');
                         $tot = $x['cu_total'] ?? null; $self = (float)($x['cu_self_tx'] ?? 0) + (float)($x['cu_self_rx'] ?? 0);
                         $bad = is_numeric($tot) && $self > (float)$tot + 1;
                         $r[$band] = array_filter(['channel' => $x['channel'] ?? null, 'clients' => $x['num_sta'] ?? null, 'util_total' => $bad ? round(min(100, $self)) : $tot,
                             'util_self_tx' => $x['cu_self_tx'] ?? null, 'util_self_rx' => $x['cu_self_rx'] ?? null, 'util_total_raw' => $bad ? $tot : null, 'util_inconsistent' => $bad ?: null,
                             'satisfaction' => $x['satisfaction'] ?? null], fn($v) => $v !== null);
                     }
                     $rows[] = ['ap' => $d['name'] ?? $d['mac'], 'online' => (int)($d['state'] ?? 0) === 1, 'clients' => (int)($d['num_sta'] ?? 0), 'satisfaction' => $d['satisfaction'] ?? null, 'radios' => $r];
                 }
                 usort($rows, fn($x, $y) => $y['clients'] <=> $x['clients']);
                 return ['console' => $c, 'site' => $s, 'aps' => $rows];
             }],
            ['name' => 'unifi_stats_history', 'write' => false,
             'description' => 'สถิติการใช้งานย้อนหลังของ UniFi แยกตามช่วงเวลา (ทุก 5 นาที/รายชั่วโมง/รายวัน): จำนวน client และปริมาณ traffic ของทั้ง site, ราย AP หรือราย client — ใช้ตอบ "ช่วง 07–09 น. ใช้งานเป็นอย่างไร", ช่วงพีค, AP ไหนแน่นช่วงไหน · type=ap พยายามขอค่าต่อคลื่น (clients_2g/5g, util_2g/5g, tx_retries_pct_2g/5g) ด้วย ถ้า controller ไม่มีจะไม่แสดง — ใช้ unifi_change_snapshot/compare แทนได้ · ย้อนได้ตาม Data Retention ของ controller (ปกติ 5minutes ≈ 1 วัน, hourly ≈ 7 วัน, daily ≈ 1 ปี)',
             'params' => $one + $site + [
                 'interval' => ['string', '5minutes | hourly | daily (ค่าเริ่มต้น hourly)', false],
                 'type' => ['string', 'site = ภาพรวม | ap = ราย AP | user = ราย client (ค่าเริ่มต้น site)', false],
                 'start' => ['string', 'เวลาเริ่ม เวลาท้องถิ่น เช่น "2026-12-08 07:00" หรือ "today 07:00", "yesterday 07:00"', false],
                 'end' => ['string', 'เวลาสิ้นสุด (ไม่ระบุ = ตอนนี้)', false],
                 'ap' => ['string', 'type=ap: ชื่อ AP บางส่วนหรือ MAC (ไม่ระบุ = ทุก AP)', false],
                 'mac' => ['string', 'type=user: MAC ของ client (คั่นด้วย , ได้)', false],
                 'limit' => ['integer', 'จำนวนแถวสูงสุด (ค่าเริ่มต้น 500)', false]],
             'fn' => fn($a) => $this->statsHistory($a)],
            ['name' => 'unifi_wifi_clients', 'write' => false, 'description' => 'client WiFi พร้อมคุณภาพสัญญาณ: AP, SSID, คลื่น/ช่อง, RSSI/signal, tx/rx rate, satisfaction (-1 = ยังไม่มีข้อมูล, ไม่มี field = controller ไม่ส่ง), wifi_gen, supports_5g/supports_6g (true = เห็นบนคลื่นนั้นจริง, ไม่มีค่า = ไม่รู้) — เรียงจากสัญญาณแย่สุด · ส่งทีละหน้า (limit สูงสุด 150 ต่อครั้ง ใช้ offset/next_offset ดูหน้าถัดไป) · history_hours > 0 = เติมคลื่น/AP ที่เคยต่อในช่วงนั้นจาก event log',
             'params' => $one + $site + ['ap' => ['string', 'กรองตามชื่อ AP (บางส่วน)', false], 'ssid' => ['string', 'กรองตาม SSID', false], 'band' => ['string', 'กรองตามคลื่น 2g/5g/6g', false],
                 'limit' => ['integer', 'จำนวนต่อหน้า (ค่าเริ่มต้น 100, สูงสุด 150)', false], 'offset' => ['integer', 'เริ่มที่แถวที่ (ค่าเริ่มต้น 0)', false],
                 'history_hours' => ['integer', 'ดูประวัติคลื่น/AP ย้อนหลังกี่ชั่วโมง (0 = ไม่ดู, สูงสุด 168)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $s] = $this->siteRef($c, $a);
                 $apn = [];
                 foreach ($this->ls($c, $ref, '/stat/device') as $d) $apn[strtolower((string)($d['mac'] ?? ''))] = $d['name'] ?? $d['mac'];
                 [$hist, $herr] = $this->bandHistory($c, $ref, max(0, min(168, (int)($a['history_hours'] ?? 0))), $apn);
                 $rows = [];
                 foreach ($this->ls($c, $ref, '/stat/sta') as $x) {
                     if (!empty($x['is_wired'])) continue;
                     if (!empty($a['band']) && self::bandKey((string)($x['radio'] ?? '')) !== $a['band']) continue;
                     $cap = self::clientCaps($x, $hist[strtolower((string)($x['mac'] ?? ''))] ?? []);
                     if (empty($a['history_hours'])) unset($cap['aps_seen']);
                     $r = ['client' => $x['name'] ?? $x['hostname'] ?? $x['mac'], 'mac' => $x['mac'] ?? '', 'ip' => $x['ip'] ?? '', 'ap' => $apn[strtolower((string)($x['ap_mac'] ?? ''))] ?? ($x['ap_mac'] ?? ''),
                         'ssid' => $x['essid'] ?? '', 'band' => ['ng' => '2g', 'na' => '5g', '6e' => '6g'][$x['radio'] ?? ''] ?? ($x['radio'] ?? ''), 'channel' => $x['channel'] ?? null,
                         'signal_dbm' => $x['signal'] ?? null, 'rssi' => $x['rssi'] ?? null, 'tx_rate_mbps' => isset($x['tx_rate']) ? round($x['tx_rate'] / 1000) : null,
                         'rx_rate_mbps' => isset($x['rx_rate']) ? round($x['rx_rate'] / 1000) : null, 'satisfaction' => $x['satisfaction'] ?? null, 'proto' => $x['radio_proto'] ?? null] + $cap;
                     $r = array_filter($r, fn($v) => $v !== null && $v !== [] && $v !== '');   // ผลเล็กลง — หน้าใหญ่เคยทำให้ได้ HTTP 503
                     if (!empty($a['ap']) && !str_contains(mb_strtolower((string)($r['ap'] ?? '')), mb_strtolower((string)$a['ap']))) continue;
                     if (!empty($a['ssid']) && strcasecmp((string)($r['ssid'] ?? ''), (string)$a['ssid']) !== 0) continue;
                     $rows[] = $r;
                 }
                 usort($rows, fn($x, $y) => ($x['signal_dbm'] ?? 0) <=> ($y['signal_dbm'] ?? 0));
                 $weak = count(array_filter($rows, fn($r) => ($r['signal_dbm'] ?? 0) < -75));
                 $lim = max(1, min(150, (int)($a['limit'] ?? 100))); $off = max(0, (int)($a['offset'] ?? 0));
                 $bands = []; foreach ($rows as $r) if (isset($r['band'])) $bands[$r['band']] = ($bands[$r['band']] ?? 0) + 1;
                 return ['console' => $c, 'site' => $s, 'total' => count($rows), 'per_band' => $bands, 'weak_below_-75dbm' => $weak, 'offset' => $off]
                     + ($off + $lim < count($rows) ? ['next_offset' => $off + $lim] : []) + ($herr ? ['history_error' => $herr] : [])
                     + ['clients' => array_slice($rows, $off, $lim)];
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
                 $band = (string)($a['band'] ?? '');
                 $rows = array_values(array_filter(array_map(fn($r) => ['ssid' => $r['essid'] ?? '', 'bssid' => $r['bssid'] ?? '', 'band' => self::bandOf($r['radio'] ?? '', $r['channel'] ?? 0), 'channel' => $r['channel'] ?? null,
                     'signal_dbm' => $r['signal'] ?? null, 'heard_by' => $apn[strtolower((string)($r['ap_mac'] ?? ''))] ?? ($r['ap_mac'] ?? ''), 'is_ubnt' => $r['is_ubnt'] ?? null,
                     'is_rogue' => $r['is_rogue'] ?? null], $rows), fn($r) => ($band === '' || $r['band'] === $band) && !isset($own[strtolower((string)$r['bssid'])])));
                 $ownAll = $this->ownBssids($c); $ours = [];   // AP ของเราใน site อื่น / BSSID ที่ไม่อยู่ใน vap_table → แยกออก
                 $rows = array_values(array_filter($rows, function ($r) use ($ownAll, &$ours) {
                     $m = self::ownMatch((string)$r['bssid'], $ownAll);
                     if ($m) { $ours[$m['name'] . ($m['site'] ? " ({$m['site']})" : '')] = true; return false; }
                     return true;
                 }));
                 usort($rows, fn($x, $y) => ($y['signal_dbm'] ?? -200) <=> ($x['signal_dbm'] ?? -200));
                 $uniq = [];   // BSSID เดียวกันได้ยินจากหลาย AP → เก็บค่าที่แรงสุด
                 foreach ($rows as $r) $uniq[strtolower((string)$r['bssid'])] ??= $r;
                 $rows = array_values($uniq);
                 $byCh = [];
                 foreach ($rows as $r) $byCh[(string)$r['channel']] = ($byCh[(string)$r['channel']] ?? 0) + 1;
                 ksort($byCh, SORT_NATURAL);
                 return ['console' => $c, 'site' => $s, 'unique_bssids' => count($rows), 'own_aps_excluded' => array_keys($ours) ?: null, 'per_channel' => $byCh, 'neighbors' => array_slice($rows, 0, max(1, min(1000, (int)($a['limit'] ?? 100))))];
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
             'description' => 'ตั้งค่าพอร์ตสวิตช์ UniFi หนึ่งพอร์ต: poe_mode (auto/off/pasv24/passthrough), enabled (เปิด/ปิดพอร์ต), name, profile (ชื่อ port profile), native_vlan, tagged_vlans (VLAN ที่ให้ผ่านแบบ tagged) · เรียกครั้งแรกโดยไม่ส่ง confirm จะได้แผน · ปิดพอร์ต/PoE แล้วอุปกรณ์ที่ต่อจะดับ · ปิด uplink ไม่ได้',
             'params' => $one + $site + ['mac' => ['string', 'MAC ของสวิตช์', true], 'port' => ['integer', 'หมายเลขพอร์ต', true],
                 'poe_mode' => ['string', 'auto, off, pasv24, passthrough', false], 'enabled' => ['boolean', 'false = ปิดพอร์ต', false],
                 'name' => ['string', 'ชื่อพอร์ต', false], 'profile' => ['string', 'ชื่อ port profile (unifi_port_profiles)', false],
                 'native_vlan' => ['string', 'เลข VLAN หรือชื่อเครือข่ายที่ไม่ติด tag (1 = Default)', false],
                 'tagged_vlans' => ['string', 'all = ทุก VLAN, none = กั้นหมด, "90,100" = เฉพาะรายการนี้, "+90" = เพิ่มให้ผ่าน, "-90" = กั้นเพิ่ม', false]],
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
        ];
    }
}
