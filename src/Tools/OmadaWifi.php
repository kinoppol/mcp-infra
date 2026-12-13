<?php
namespace Mcp\Tools;

/**
 * งาน WiFi ของ Omada ให้เทียบเท่าฝั่ง UniFi: ภาระ AP, คุณภาพสัญญาณ client, AP ข้างเคียง, RF scan, แนะนำช่อง, ตั้งค่า SSID, mesh, guest — ใช้ใน class Omada
 */
trait OmadaWifi
{
    private const BANDS = [0 => '2g', 1 => '5g', 2 => '5g2', 3 => '6g'];
    private const SECURITY = [0 => 'ไม่มีรหัส', 2 => 'WPA-Enterprise', 3 => 'WPA-Personal', 4 => 'PPSK', 5 => 'PPSK + RADIUS'];
    private const RATES = ['2g' => [1, 2, 5.5, 6, 9, 11, 12, 18, 24, 36, 48, 54], '5g' => [6, 9, 12, 18, 24, 36, 48, 54]];
    /** ช่องที่แนะนำได้ (5 GHz ไม่รวม DFS) */
    private const GOOD_CH = ['2g' => [1, 6, 11], '5g' => [36, 40, 44, 48, 149, 153, 157, 161]];
    /** field ที่ update-basic-config รับ — ต้องส่งครบทั้งชุด จึงส่งค่าเดิมกลับไปด้วย */
    private const SSID_BASIC = ['name', 'band', 'guestNetEnable', 'security', 'oweEnable', 'broadcast', 'vlanEnable', 'vlanId', 'pskSetting', 'entSetting', 'ppskSetting', 'mloEnable', 'pmfMode', 'enable11r', 'hidePwd', 'greEnable', 'vlanSetting', 'prohibitWifiShare'];

    private function wifiTools(array $one): array
    {
        $site = ['site' => ['string', 'ชื่อ site (มี site เดียวไม่ต้องระบุ)', false]];
        $ap = ['ap' => ['string', 'ชื่อ AP (บางส่วนได้) หรือ MAC (ไม่ใส่ = ทุก AP)', false]];
        $band = ['band' => ['string', '2g หรือ 5g (ไม่ระบุ = ทั้งคู่)', false]];
        $limit = ['limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 100)', false]];
        $mac = ['mac' => ['string', 'MAC ของเครื่อง', true]];
        $cut = fn($a) => max(1, min(2000, (int)($a['limit'] ?? 100)));
        return [
            ['name' => 'omada_ap_load', 'write' => false, 'description' => 'ภาระของ AP Omada แต่ละตัว: จำนวน client ต่อคลื่น, การใช้ช่องสัญญาณ (%), ช่องและกำลังส่งจริง, % packet ที่ต้องส่งซ้ำ — ใช้หา AP ที่แน่นหรือคลื่นรบกวน',
             'params' => $one + $site + $ap,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $aps = $this->findAps($c, $s, (string)($a['ap'] ?? '')); $p = []; $n = []; $rows = [];
                 foreach ($aps as $i => $d) if (self::online($d)) $p[$i] = "$s/aps/" . self::mac((string)$d['mac']) . '/radios';
                 $r = $this->many($c, $p);
                 foreach ($this->list($c, "$s/clients") as $x) if (!empty($x['apMac'])) { $k = self::hex((string)$x['apMac']); $b = self::BANDS[(int)($x['radioId'] ?? 0)] ?? '?'; $n[$k][$b] = ($n[$k][$b] ?? 0) + 1; }
                 foreach ($aps as $i => $d) {
                     $cl = $n[self::hex((string)$d['mac'])] ?? []; $rad = [];
                     foreach (self::BANDS as $b) {
                         $w = (array)($r[$i]["wp$b"] ?? []); $t = (array)($r[$i]["radioTraffic$b"] ?? []);
                         if (!$w && empty($cl[$b])) continue;
                         $u = array_filter(array_intersect_key($w, ['txUtil' => 1, 'rxUtil' => 1, 'interUtil' => 1]), 'is_numeric');
                         $rad[$b] = array_filter(['channel' => $w['actualChannel'] ?? null, 'width' => $w['bandWidth'] ?? null, 'tx_dbm' => $w['txPower'] ?? null, 'clients' => $cl[$b] ?? 0, 'util_total' => $u ? min(100, array_sum($u)) : null] + $u
                             + ['tx_retry_pct' => ($t['txPkts'] ?? 0) > 0 ? round(100 * ($t['txRetryPkts'] ?? 0) / $t['txPkts'], 1) : null, 'tx_drop_pct' => ($t['txPkts'] ?? 0) > 0 ? round(100 * ($t['txDropPkts'] ?? 0) / $t['txPkts'], 1) : null], fn($v) => $v !== null);
                     }
                     $rows[] = ['ap' => $d['name'] ?? $d['mac'], 'online' => self::online($d), 'clients' => array_sum($cl), 'cpu' => $d['cpuUtil'] ?? null, 'mem' => $d['memUtil'] ?? null, 'radios' => $rad];
                 }
                 usort($rows, fn($x, $y) => $y['clients'] <=> $x['clients']);
                 return ['controller' => $c, 'aps' => $rows];
             }],
            ['name' => 'omada_wifi_clients', 'write' => false, 'description' => 'client WiFi ของ Omada พร้อมคุณภาพสัญญาณ: AP, SSID, คลื่น/ช่อง, RSSI, SNR, tx/rx rate — เรียงจากสัญญาณแย่สุด',
             'params' => $one + $site + ['ap' => ['string', 'กรองตามชื่อ AP (บางส่วน)', false], 'ssid' => ['string', 'กรองตาม SSID', false]] + $limit,
             'fn' => function ($a) use ($cut) {
                 [$c, $s] = $this->ctx($a); $rows = []; $q = trim((string)($a['ap'] ?? '')); $ssid = trim((string)($a['ssid'] ?? ''));
                 foreach ($this->list($c, "$s/clients") as $x) {
                     if (empty($x['apMac'])) continue;
                     if (($q !== '' && mb_stripos((string)($x['apName'] ?? ''), $q) === false) || ($ssid !== '' && strcasecmp((string)($x['ssid'] ?? ''), $ssid) !== 0)) continue;
                     $rows[] = ['client' => $x['name'] ?? $x['hostName'] ?? $x['mac'], 'mac' => $x['mac'], 'ip' => $x['ip'] ?? '', 'ap' => $x['apName'] ?? $x['apMac'], 'ssid' => $x['ssid'] ?? '', 'band' => self::BANDS[(int)($x['radioId'] ?? 0)] ?? '?', 'channel' => $x['channel'] ?? null,
                         'signal_dbm' => $x['rssi'] ?? null, 'snr' => $x['snr'] ?? null, 'tx_rate_mbps' => isset($x['txRate']) ? round($x['txRate'] / 1000) : null, 'rx_rate_mbps' => isset($x['rxRate']) ? round($x['rxRate'] / 1000) : null, 'health' => $x['healthScore'] ?? null];
                 }
                 usort($rows, fn($x, $y) => ($x['signal_dbm'] ?? 0) <=> ($y['signal_dbm'] ?? 0));
                 return ['controller' => $c, 'total' => count($rows), 'weak_below_-75' => count(array_filter($rows, fn($r) => $r['signal_dbm'] !== null && $r['signal_dbm'] < -75)), 'clients' => array_slice($rows, 0, $cut($a))];
             }],
            ['name' => 'omada_blocked_clients', 'write' => false, 'description' => 'เครื่องที่ถูกบล็อกอยู่ใน site Omada (ปลดด้วย omada_client_unblock)',
             'params' => $one + $site,
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a);
                 return array_map(fn($x) => ['name' => $x['name'] ?? '', 'mac' => $x['mac'] ?? '', 'last_seen' => self::when($x['lastSeen'] ?? 0)], array_values(array_filter($this->list($c, "$s/insight/clients"), fn($x) => !empty($x['block']))));
             }],
            ['name' => 'omada_guest_authorize', 'write' => true, 'description' => 'อนุญาตเครื่อง guest (portal/hotspot ของ Omada) ให้ใช้เน็ตด้วย MAC โดยไม่ต้องล็อกอิน',
             'params' => $one + $site + $mac, 'fn' => fn($a) => $this->guest($a, 'auth')],
            ['name' => 'omada_guest_unauthorize', 'write' => true, 'description' => 'ยกเลิกสิทธิ์ใช้เน็ตของเครื่อง guest (portal/hotspot ของ Omada) ด้วย MAC',
             'params' => $one + $site + $mac, 'fn' => fn($a) => $this->guest($a, 'unauth')],
            ['name' => 'omada_rogue_aps', 'write' => false, 'description' => 'AP ข้างเคียง/แปลกปลอมที่ AP Omada ได้ยิน (SSID, ช่อง, สัญญาณ, AP ที่ได้ยิน) — ผลจากการสแกนครั้งล่าสุด สแกนใหม่ด้วย omada_rogue_scan',
             'params' => $one + $site + $band + ['hours' => ['integer', 'เฉพาะที่เห็นภายในกี่ชั่วโมง (ไม่ระบุ = ทั้งหมด)', false]] + $limit,
             'fn' => function ($a) use ($cut) {
                 [$c, $s] = $this->ctx($a); $rows = $this->rogues($c, $s, (int)($a['hours'] ?? 0)); $b = (string)($a['band'] ?? '');
                 $rows = array_values(array_filter($rows, fn($r) => $b === '' || $r['band'] === $b));
                 usort($rows, fn($x, $y) => ($y['signal_dbm'] ?? -200) <=> ($x['signal_dbm'] ?? -200));
                 $per = []; foreach ($rows as $r) $per[$r['band']][$r['channel']] = ($per[$r['band']][$r['channel']] ?? 0) + 1;
                 return ['controller' => $c, 'total' => count($rows), 'per_channel' => $per, 'aps' => array_slice($rows, 0, $cut($a))];
             }],
            ['name' => 'omada_rogue_scan', 'write' => true, 'description' => 'สั่งให้ AP Omada ทั้ง site ค้นหา AP ข้างเคียงใหม่ (client อาจสะดุดระหว่างสแกน) แล้วดูผลด้วย omada_rogue_aps หลัง 1–3 นาที',
             'params' => $one + $site,
             'fn' => function ($a) { [$c, $s] = $this->ctx($a); $this->req($c, 'POST', "$s/cmd/rogueaps/scan"); return ['controller' => $c, 'result' => 'สั่งสแกนแล้ว ดูผลด้วย omada_rogue_aps ใน 1–3 นาที']; }],
            ['name' => 'omada_rf_scan_results', 'write' => false, 'description' => 'ผล RF scan ล่าสุดของ AP Omada หนึ่งตัว: % การใช้และสัญญาณรบกวนต่อช่อง (สั่งสแกนด้วย omada_rf_scan)',
             'params' => $one + $site + ['ap' => ['string', 'ชื่อ AP (บางส่วนได้) หรือ MAC', true]],
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $d = $this->device($c, $s, (string)$a['ap'], 'ap'); $r = $this->rfRows($c, $s, self::mac((string)$d['mac']));
                 return ['controller' => $c, 'ap' => $d['name'] ?? $d['mac'], 'channels' => $r] + ($r ? [] : ['note' => 'ยังไม่มีผลสแกน — สั่งด้วย omada_rf_scan หรือใช้ omada_rf_environment']);
             }],
            ['name' => 'omada_rf_scan', 'write' => true, 'description' => 'สั่ง RF scan กับ AP Omada (ใช้หลายนาที ระหว่างนั้น client บน AP นั้นหลุด) ทีละ batch_size ตัว แล้วรอผล · ระบุ ap หนึ่งตัว หรือหลายตัวคั่นด้วยจุลภาค หรือ all_aps=true · ไม่ส่ง confirm = แสดงรายการและจำนวน client ที่จะหลุด',
             'params' => $one + $site + ['ap' => ['string', 'ชื่อ AP (บางส่วนได้) หรือ MAC คั่นด้วยจุลภาค', false], 'all_aps' => ['boolean', 'true = AP ทุกตัวที่ออนไลน์', false], 'batch_size' => ['integer', 'พร้อมกันกี่ตัว (ค่าเริ่มต้น 2, สูงสุด 5)', false]],
             'preview' => fn($a) => $this->rfScan($a, false), 'fn' => fn($a) => $this->rfScan($a, true)],
            ['name' => 'omada_rf_environment', 'write' => false, 'description' => 'สรุปสภาพคลื่นของ site Omada และช่องที่แนะนำต่อ AP (2.4/5 GHz) จากผล RF scan หรือ AP ข้างเคียงที่ได้ยิน — อ่านอย่างเดียว ไม่สั่งสแกน · ตั้งช่องด้วย omada_radio_set',
             'params' => $one + $site + $ap + $band, 'fn' => fn($a) => $this->rfPlan($a)],
            ['name' => 'omada_wlan_set', 'write' => true,
             'description' => 'แก้ SSID ของ Omada: bands (2g/5g/both), min_rate_2g_mbps / min_rate_5g_mbps (ตัด rate ต่ำ, 0 = ปิด), hide_ssid, fast_roaming_enabled (802.11r), new_name (เปลี่ยนชื่อ SSID เช่นให้ตรงกับ UniFi — เครื่องที่จำชื่อเดิมต้องเลือกใหม่) · ไม่แก้และไม่แสดงรหัสผ่าน · ไม่ส่ง confirm = แสดงแผน · client บน SSID นี้หลุดชั่วครู่',
             'params' => $one + $site + ['ssid' => ['string', 'ชื่อ SSID', true], 'wlan' => ['string', 'ชื่อ WLAN group (เมื่อชื่อ SSID ซ้ำกันหลายกลุ่ม)', false], 'new_name' => ['string', 'ชื่อ SSID ใหม่ (1–32 ไบต์)', false], 'bands' => ['string', '2g, 5g หรือ both', false],
                 'min_rate_2g_mbps' => ['number', '1, 2, 5.5, 6, 9, 11, 12, 18, 24 … (0 = ปิด)', false], 'min_rate_5g_mbps' => ['number', '6, 9, 12, 18, 24 … (0 = ปิด)', false],
                 'hide_ssid' => ['boolean', 'ซ่อนชื่อ SSID', false], 'fast_roaming_enabled' => ['boolean', '802.11r (อุปกรณ์เก่าบางรุ่นต่อไม่ได้)', false]],
             'preview' => fn($a) => $this->wlanSet($a, false), 'fn' => fn($a) => $this->wlanSet($a, true)],
            ['name' => 'omada_meshing_set', 'write' => true, 'description' => 'เปิด/ปิด mesh (AP ต่อกันแบบไร้สาย) ของทั้ง site Omada — ปิดแล้ว AP ที่ไม่มีสาย LAN จะหลุด',
             'params' => $one + $site + ['enabled' => ['boolean', 'true = เปิด', true]],
             'preview' => fn($a) => $this->meshSet($a, false), 'fn' => fn($a) => $this->meshSet($a, true)],
        ];
    }

    private function guest(array $a, string $act): array
    {
        [$c, $s] = $this->ctx($a); $m = self::mac((string)$a['mac']);
        $this->req($c, 'POST', "$s/hotspot/clients/$m/$act");
        return ['controller' => $c, 'mac' => $m, 'guest' => $act === 'auth' ? 'อนุญาตแล้ว' : 'ยกเลิกสิทธิ์แล้ว'];
    }

    private function meshSet(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); $m = (array)(((array)$this->req($c, 'GET', "$s/mesh"))['mesh'] ?? []); $on = (bool)$a['enabled'];
        $wireless = array_column(array_filter($this->list($c, "$s/devices"), fn($d) => in_array((int)($d['detailStatus'] ?? 0), [15, 17], true)), 'name');
        $o = ['controller' => $c, 'mesh' => (!empty($m['meshEnable']) ? 'เปิด' : 'ปิด') . ' → ' . ($on ? 'เปิด' : 'ปิด'), 'aps_on_mesh' => $wireless];
        if (!$on && $wireless) $o['warning'] = 'AP เหล่านี้ต่อผ่าน mesh อยู่ จะหลุดเมื่อปิด';
        if ($apply && !empty($m['meshEnable']) !== $on) $this->req($c, 'PATCH', "$s/mesh", ['mesh' => ['meshEnable' => $on] + $m]);
        return $o;
    }

    // ---------------------------------------------------------------- SSID
    /** SSID ทุกตัวของ site พร้อมชื่อ WLAN group */
    private function ssids(string $c, string $s): array
    {
        $out = [];
        foreach ($this->list($c, "$s/wireless-network/wlans") as $w) {
            $id = rawurlencode((string)($w['wlanId'] ?? $w['id'] ?? ''));
            foreach ($this->list($c, "$s/wireless-network/wlans/$id/ssids") as $x) $out[] = ['wlan' => $w['name'] ?? '', 'wlan_id' => $id] + (array)$x;
        }
        return $out;
    }

    /** สรุป SSID แบบไม่มีรหัสผ่าน */
    private static function ssidInfo(array $x): array
    {
        $b = (int)($x['band'] ?? 0); $r = (array)($x['rateControl'] ?? []);
        return array_filter(['ssid' => $x['name'] ?? '', 'bands' => implode('+', array_filter([$b & 1 ? '2g' : '', $b & 2 ? '5g' : '', $b & 4 ? '6g' : ''])), 'security' => self::SECURITY[(int)($x['security'] ?? -1)] ?? null,
            'hidden' => isset($x['broadcast']) ? !$x['broadcast'] : null, 'guest' => $x['guestNetEnable'] ?? null, 'vlan' => !empty($x['vlanEnable']) ? ($x['vlanId'] ?? $x['vlanPoolIds'] ?? '?') : null, 'fast_roaming' => $x['enable11r'] ?? null,
            'min_rate_2g' => $r ? (!empty($r['rate2gCtrlEnable']) ? $r['lowerDensity2g'] ?? null : 0) : null, 'min_rate_5g' => $r ? (!empty($r['rate5gCtrlEnable']) ? $r['lowerDensity5g'] ?? null : 0) : null], fn($v) => $v !== null);
    }

    private function wlanList(array $a): array
    {
        [$c, $s] = $this->ctx($a); $l = $this->ssids($c, $s);
        $d = $this->many($c, array_map(fn($x) => "$s/wireless-network/wlans/{$x['wlan_id']}/ssids/" . rawurlencode((string)($x['ssidId'] ?? '')), $l));
        return array_map(fn($x, $i) => ['controller' => $c, 'wlan' => $x['wlan']] + self::ssidInfo((array)($d[$i] ?? []) + $x), $l, array_keys($l));
    }

    /** บันทึก data rate — ฟิลด์ที่บังคับต่างกันตามรุ่น controller ถ้าถูกปฏิเสธเพราะพารามิเตอร์ (-1001) ลองชุดถัดไป */
    private function rateSave(string $c, string $path, array $rate): void
    {
        $full = $rate; $min = [];
        foreach (['2g', '5g'] as $b) {
            $on = !empty($rate["rate{$b}CtrlEnable"]);
            $full += ["clientRatesRequire$b" => false, "sendBeacons$b" => false, "lowerDensity$b" => $b === '2g' ? 1 : 6, "higherDensity$b" => 54];
            $min += ["rate{$b}CtrlEnable" => $on] + ($on ? array_intersect_key($full, array_flip(["lowerDensity$b", "higherDensity$b", "clientRatesRequire$b", "sendBeacons$b"])) : []);
        }
        $full += ['cckRatesDisable' => false];
        if ($min['rate2gCtrlEnable']) $min['cckRatesDisable'] = $full['cckRatesDisable'];
        $six = ['rate6gCtrlEnable' => false, 'lowerDensity6g' => 6, 'higherDensity6g' => 54, 'clientRatesRequire6g' => false, 'sendBeacons6g' => false];
        $no6 = fn(array $r) => array_filter($r, fn($k) => !str_contains((string)$k, '6g'), ARRAY_FILTER_USE_KEY);
        $err = null; $seen = [];
        foreach ([$rate, $full, $min, $no6($full), $min + ['rate6gCtrlEnable' => false], $full + $six] as $body) {
            ksort($body); $k = json_encode($body);
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            try { $this->req($c, 'PATCH', $path, $body); return; }
            catch (OmadaError $e) { if (!str_contains($e->getMessage(), '-1001')) throw $e; $err = $e; }
        }
        throw new \RuntimeException($err->getMessage() . ' (ลองแล้ว ' . count($seen) . ' รูปแบบ · ฟิลด์ที่ controller มี: ' . implode(', ', array_keys($rate)) . ')');
    }

    private function wlanSet(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); $all = $this->ssids($c, $s); $g = trim((string)($a['wlan'] ?? ''));
        $f = array_values(array_filter($all, fn($x) => ($x['name'] ?? '') === (string)$a['ssid'] && ($g === '' || strcasecmp($x['wlan'], $g) === 0)));
        if (count($f) !== 1) throw new \InvalidArgumentException($f ? 'ชื่อ SSID ซ้ำกันหลายกลุ่ม ระบุ wlan: ' . implode(', ', array_column($f, 'wlan')) : 'ไม่พบ SSID — มี: ' . implode(', ', array_unique(array_column($all, 'name'))));
        $path = "$s/wireless-network/wlans/{$f[0]['wlan_id']}/ssids/" . rawurlencode((string)$f[0]['ssidId']);
        $now = (array)$this->req($c, 'GET', $path); $was = self::ssidInfo($now);
        $body = array_filter(array_intersect_key($now, array_flip(self::SSID_BASIC)), fn($v) => $v !== null); $basic = false;
        $name = trim((string)($a['new_name'] ?? ''));
        if ($name !== '' && $name !== ($now['name'] ?? '')) {
            if (strlen($name) > 32) throw new \InvalidArgumentException('ชื่อ SSID ยาวเกิน 32 ไบต์ (อักษรไทย 1 ตัว = 3 ไบต์)');
            foreach ($all as $x) if (($x['name'] ?? '') === $name && $x['wlan_id'] === $f[0]['wlan_id']) throw new \InvalidArgumentException("กลุ่ม {$f[0]['wlan']} มี SSID \"$name\" อยู่แล้ว");
            $body['name'] = $name; $basic = true;
        }
        if (trim((string)($a['bands'] ?? '')) !== '') {
            $b = ['2g' => 1, '5g' => 2, 'both' => 3][strtolower(trim((string)$a['bands']))] ?? throw new \InvalidArgumentException('bands ต้องเป็น 2g, 5g หรือ both');
            $b |= (int)($now['band'] ?? 0) & 4;      // ไม่แตะ 6 GHz
            if ($b !== (int)($now['band'] ?? 0)) { $body['band'] = $b; $basic = true; }
        }
        foreach (['hide_ssid' => ['broadcast', true], 'fast_roaming_enabled' => ['enable11r', false]] as $k => [$key, $flip]) {
            if (!isset($a[$k])) continue;
            $v = $flip ? !$a[$k] : (bool)$a[$k];
            if ($v !== (bool)($now[$key] ?? false)) { $body[$key] = $v; $basic = true; }
        }
        $rate = array_filter((array)($now['rateControl'] ?? []), fn($v) => $v !== null); $rates = false;
        foreach (['2g', '5g'] as $b) {
            $v = $a["min_rate_{$b}_mbps"] ?? null;
            if ($v === null || $v === '') continue;
            if ((float)$v != 0 && !in_array((float)$v, array_map('floatval', self::RATES[$b]), true)) throw new \InvalidArgumentException("min_rate_{$b}_mbps ต้องเป็น 0 หรือ " . implode(', ', self::RATES[$b]));
            if ((float)$v == (float)($was["min_rate_$b"] ?? 0)) continue;
            $rates = true; $rate["rate{$b}CtrlEnable"] = (float)$v > 0;
            if ((float)$v > 0) { $rate["lowerDensity$b"] = $v + 0; $rate["higherDensity$b"] = 54; }
            if ($b === '2g' && (float)$v > 0) $rate['cckRatesDisable'] = !in_array((float)$v, [1.0, 2.0, 5.5, 11.0], true);
        }
        $want = self::ssidInfo(['rateControl' => $rate] + $body + $now); $chg = [];
        $txt = fn($v) => is_bool($v) ? ($v ? 'เปิด' : 'ปิด') : (string)$v;
        foreach ($want as $k => $v) if (($was[$k] ?? null) !== $v && ($basic || $rates)) $chg[] = "$k: " . $txt($was[$k] ?? '-') . ' → ' . $txt($v);
        $key = $now['pskSetting']['securityKey'] ?? '';
        // บันทึก SSID ต้องส่งรหัสเดิมกลับไป ถ้า controller ไม่ให้อ่านรหัส ห้ามส่ง เพราะรหัส WiFi จะเปลี่ยน
        if ($basic && (int)($now['security'] ?? 0) === 3 && ($key === '' || preg_match('/^[*•]+$/u', $key))) throw new \RuntimeException('controller ไม่ส่งรหัส WiFi เดิมให้อ่าน การบันทึกอาจทำให้รหัสเปลี่ยน — แก้ bands / hide_ssid / fast_roaming ในหน้า controller แทน (min_rate แก้จากที่นี่ได้)');
        $o = ['controller' => $c, 'wlan' => $f[0]['wlan'], 'ssid' => $now['name'] ?? $a['ssid'], 'changes' => $chg ?: ['(ไม่มีอะไรเปลี่ยน)']];
        if (!$apply) return $o + ($chg ? ['warning' => 'client บน SSID นี้หลุดชั่วครู่'] : []);
        if (!$chg) return $o;
        if (($body['vlanSetting']['customConfig'] ?? null) === []) unset($body['vlanSetting']['customConfig']);
        if (($body['vlanSetting']['customConfig']['lanNetworkVlanIds'] ?? null) === []) $body['vlanSetting']['customConfig']['lanNetworkVlanIds'] = new \stdClass();
        if ($basic) {
            // controller บางรุ่นบังคับฟิลด์เหล่านี้ แต่ไม่ส่งกลับมาตอนอ่านถ้ายังไม่เคยตั้ง (เช่น SSID ไม่มีรหัส)
            $psk = (int)($now['pskSetting']['versionPsk'] ?? 0);
            $body += ['enable11r' => false, 'greEnable' => false, 'hidePwd' => false,
                'pmfMode' => (int)($now['security'] ?? 0) === 0 ? 3 : ((int)$now['security'] === 3 && $psk === 4 ? 1 : 2)];
            $this->req($c, 'PATCH', "$path/update-basic-config", $body);
        }
        if ($rates) {
            try { $this->rateSave($c, "$path/update-rate-control", $rate + ['rate2gCtrlEnable' => false, 'rate5gCtrlEnable' => false]); }
            catch (\Throwable $e) { throw new \RuntimeException('ตั้ง min rate ไม่สำเร็จ: ' . $e->getMessage() . ($basic ? ' · ค่าอื่นบันทึกไปแล้ว' : '')); }
        }
        $after = (array)$this->req($c, 'GET', $path); $got = self::ssidInfo($after);
        $bad = array_keys(array_filter($want, fn($v, $k) => ($got[$k] ?? null) != $v, ARRAY_FILTER_USE_BOTH));
        if (($after['pskSetting']['securityKey'] ?? '') !== $key) $bad[] = '⚠️ รหัส WiFi ไม่ตรงกับเดิม ตรวจในหน้า controller ทันที';
        return $o + ['verified' => !$bad] + ($bad ? ['mismatch' => $bad] : []);
    }

    // ---------------------------------------------------------------- คลื่น
    private function rogues(string $c, string $s, int $hours): array
    {
        $min = $hours > 0 ? time() - $hours * 3600 : 0; $out = [];
        foreach ($this->list($c, "$s/insight/rogueaps") as $x) {
            $t = self::secs($x['lastSeen'] ?? 0);
            if ($min && $t && $t < $min) continue;
            $out[] = ['ssid' => $x['ssid'] ?? '', 'bssid' => $x['bssid'] ?? '', 'band' => self::BANDS[(int)($x['radioId'] ?? 0)] ?? '?', 'channel' => (int)($x['channel'] ?? 0), 'signal_dbm' => isset($x['signal']) ? (int)$x['signal'] : null,
                'heard_by' => $x['nearestAp'] ?? $x['nearestApMac'] ?? '', 'heard_by_mac' => $x['nearestApMac'] ?? '', 'last_seen' => self::when($t)];
        }
        return $out;
    }

    /** ผล RF scan → แถวต่อช่อง (v2 ก่อน รุ่นเก่าใช้ v1) */
    private function rfRows(string $c, string $s, string $m): array
    {
        try { $r = (array)$this->req($c, 'GET', "v2:$s/aps/$m/rf-scan-result"); } catch (OmadaError) { $r = (array)$this->req($c, 'GET', "$s/aps/$m/rf-scan-result"); }
        $out = [];
        foreach (self::BANDS as $b) foreach ((array)($r["channel$b"] ?? []) as $x) {
            $inf = array_filter(array_map(fn($i) => $i['inf'] ?? null, (array)($x['inter'] ?? [])), 'is_numeric');
            $out[] = ['band' => $b === '5g2' ? '5g' : $b, 'channel' => (int)($x['chan'] ?? 0), 'width' => self::WIDTH[(int)($x['chanWidth'] ?? 2)] ?? 20, 'utilization' => $x['util'] ?? null, 'interference_dbm' => $inf ? max($inf) : null];
        }
        return $out;
    }

    private function rfScan(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); $names = array_filter(array_map('trim', explode(',', (string)($a['ap'] ?? '')))); $aps = [];
        if (!$names && empty($a['all_aps'])) throw new \InvalidArgumentException('ระบุ ap หรือ all_aps=true');
        foreach ($names ? array_map(fn($n) => $this->device($c, $s, $n, 'ap'), $names) : $this->findAps($c, $s, '') as $d) $aps[self::mac((string)$d['mac'])] = $d;
        $n = array_count_values(array_map(fn($x) => self::hex((string)($x['apMac'] ?? '')), $this->list($c, "$s/clients"))); $skip = []; $run = []; $res = [];
        foreach ($aps as $m => $d) {
            $why = !self::online($d) ? 'ไม่ออนไลน์' : (in_array((int)($d['detailStatus'] ?? 0), [15, 17], true) ? 'ต่อผ่าน mesh สแกนแล้วอาจหลุดจากเครือข่าย' : null);
            if ($why) { $skip[] = ($d['name'] ?? $m) . " ($why)"; unset($aps[$m]); }
        }
        if (!$aps) throw new \InvalidArgumentException('ไม่มี AP ที่สแกนได้: ' . implode(', ', $skip));
        $size = max(1, min(5, (int)($a['batch_size'] ?? 2))); $o = ['controller' => $c, 'skipped' => $skip];
        if (!$apply) return $o + ['will_scan' => array_values(array_map(fn($d) => ($d['name'] ?? $d['mac']) . ' (' . ($n[self::hex((string)$d['mac'])] ?? 0) . ' client)', $aps)), 'batch_size' => $size, 'estimate_minutes' => 4 * (int)ceil(count($aps) / $size), 'warning' => 'client บน AP ที่สแกนหลุดหลายนาที'];
        @set_time_limit(0); @ignore_user_abort(true); $total = count($aps);
        while ($aps || $run) {
            while ($aps && count($run) < $size) {
                $m = (string)array_key_first($aps); $nm = $aps[$m]['name'] ?? $m; unset($aps[$m]);
                $old = []; try { $old = $this->rfRows($c, $s, $m); } catch (\Throwable) {}
                try {
                    try { $this->req($c, 'POST', "v2:$s/aps/$m/start-rf-scan", ['radioIdList' => [0, 1]]); }
                    catch (OmadaError $e) { if ($e->getCode() !== -404) throw $e; $this->req($c, 'POST', "$s/aps/$m/start-rf-scan"); }
                    $run[$m] = [time(), $nm, $old];
                } catch (\Throwable $e) { $res[] = ['ap' => $nm, 'result' => 'สั่งไม่สำเร็จ: ' . mb_substr($e->getMessage(), 0, 150)]; }
            }
            if (!$run) continue;
            sleep(15);
            foreach ($run as $m => [$t, $nm, $old]) {
                $r = []; try { $r = $this->rfRows($c, $s, $m); } catch (\Throwable) {}
                // API ไม่บอกเวลาของผล: ถือว่าเสร็จเมื่อผลเปลี่ยนจากเดิม
                if ($r && $r !== $old && time() - $t >= 30) { $res[] = ['ap' => $nm, 'result' => 'เสร็จ', 'channels' => count($r), 'seconds' => time() - $t]; unset($run[$m]); }
                elseif (time() - $t >= 420) { $res[] = ['ap' => $nm, 'result' => $r ? 'ครบเวลารอ ผลเหมือนครั้งก่อน (อาจเสร็จแล้วแต่ค่าไม่เปลี่ยน)' : 'ครบเวลารอ ยังไม่มีผล']; unset($run[$m]); }
            }
            Progress::emit('RF scan Omada: ' . count($res) . "/$total");
        }
        return $o + ['aps' => $res, 'note' => 'ดูผลด้วย omada_rf_scan_results หรือ omada_rf_environment'];
    }

    private static function chCost(string $b, int $ch, int $w, array $heard): float
    {
        $block = $b === '5g' ? Unifi::chBlock($ch, $w) : []; $sum = 0.0;
        foreach ($heard as [$n, $weight]) $sum += $b === '2g' ? $weight * max(0, 1 - abs($n - $ch) / 5) : (in_array($n, $block, true) ? $weight : 0);
        return $sum;
    }

    private function rfPlan(array $a): array
    {
        [$c, $s] = $this->ctx($a); $want = (string)($a['band'] ?? '');
        if (!in_array($want, ['', '2g', '5g'], true)) throw new \InvalidArgumentException('band: 2g หรือ 5g');
        $aps = array_values(array_filter($this->findAps($c, $s, (string)($a['ap'] ?? '')), fn($d) => self::online($d)));
        if (!$aps) throw new \InvalidArgumentException('ไม่มี AP ออนไลน์ตามเงื่อนไข');
        $info = $this->apLayoutInfo($c, rawurldecode(substr($s, 7)))['aps']; $near = []; $mine = []; $out = []; $moves = 0;
        foreach ($this->rogues($c, $s, 0) as $r) if ($r['signal_dbm'] !== null && $r['channel']) $near[self::hex((string)$r['heard_by_mac'])][$r['band'] === '5g2' ? '5g' : $r['band']][] = $r;
        foreach ($info as $k => $x) foreach ($x['radios'] as $b => $r) $mine[$b][$k] = $r['channel'];
        usort($aps, fn($x, $y) => $info[self::key(self::mac((string)$y['mac']))]['clients'] <=> $info[self::key(self::mac((string)$x['mac']))]['clients']);      // ตัวที่คนใช้เยอะได้เลือกก่อน
        foreach ($aps as $d) {
            $m = self::mac((string)$d['mac']); $k = self::key($m); $scan = []; try { $scan = $this->rfRows($c, $s, $m); } catch (\Throwable) {}
            $row = ['ap' => $d['name'] ?? $m, 'clients' => $info[$k]['clients']];
            foreach ($want === '' ? ['2g', '5g'] : [$want] as $b) {
                $r = $info[$k]['radios'][$b] ?? null;
                if (!$r) continue;
                $n = $near[self::hex($m)][$b] ?? []; $util = [];
                foreach ($scan as $x) if ($x['band'] === $b && $x['width'] === 20 && $x['utilization'] !== null) $util[$x['channel']] = (float)$x['utilization'];
                $heard = array_map(fn($x) => [$x['channel'], max(.02, min(1, ($x['signal_dbm'] + 90) / 35))], $n);
                // controller ไม่บอกว่า AP ของเราได้ยินกันแรงแค่ไหน จึงถ่วงเบา ๆ ให้กระจายช่อง
                $own = []; foreach ($mine[$b] ?? [] as $o => $ch) if ($o !== $k) $own[] = [$ch, .3];
                $score = function (int $ch) use ($b, $r, $util, $heard, $own): ?float {
                    $o = self::chCost($b, $ch, $r['width'], $own);
                    if (!$util) return self::chCost($b, $ch, $r['width'], $heard) + $o;
                    $u = array_filter(array_map(fn($x) => $util[$x] ?? null, $b === '5g' ? Unifi::chBlock($ch, $r['width']) : [$ch]), fn($v) => $v !== null);
                    return $u ? max($u) + 10 * $o : null;
                };
                $cand = [];
                if ($r['width'] < 160) foreach (self::GOOD_CH[$b] as $ch) if (($v = $score($ch)) !== null) $cand[$ch] = round($v, 2);
                asort($cand); $best = $cand ? (int)array_key_first($cand) : null; $cur = $r['channel']; $cs = $score($cur); $off = $b === '2g' && !in_array($cur, self::GOOD_CH['2g'], true);
                $move = $best !== null && $best !== $cur && ($util || $heard || $own) && ($off || ($cs !== null && $cs - $cand[$best] > max($util ? 5 : .5, $cs * .25))) && !($b === '5g' && in_array($cur, Unifi::chBlock($best, $r['width']), true));
                if ($move) { $mine[$b][$k] = $best; $moves++; }
                usort($n, fn($x, $y) => $y['signal_dbm'] <=> $x['signal_dbm']);
                $row[$b] = array_filter(['channel' => $cur, 'width' => $r['width'], 'tx_dbm' => $r['tx'], 'neighbors' => count($n), 'same_channel' => count(array_filter($n, fn($x) => $x['channel'] === $cur)),
                    'strongest' => $n ? ($n[0]['ssid'] ?: '(ซ่อน)') . " ช่อง {$n[0]['channel']} {$n[0]['signal_dbm']} dBm" : null, 'score_by_channel' => $cand ?: null, 'basis' => $util ? 'scan' : ($heard ? 'neighbors' : 'none'), 'suggest' => $move ? $best : null], fn($v) => $v !== null);
            }
            $out[] = $row;
        }
        return ['controller' => $c, 'suggested_changes' => $moves, 'aps' => $out,
            'how_to_read' => 'score ยิ่งต่ำยิ่งโล่ง เทียบได้เฉพาะใน AP และคลื่นเดียวกัน · basis scan = ใช้ผล RF scan, neighbors = ประเมินจาก AP ข้างเคียง (controller ระบุเฉพาะ AP ของเราที่ได้ยินแรงสุดต่อหนึ่ง AP ข้างเคียง) · AP ของ UniFi ในพื้นที่เดียวกันนับเป็น AP ข้างเคียง · ดูตำแหน่งจริงบนผังด้วย unifi_ap_spacing · ไม่แนะนำช่อง DFS · ตั้งช่องด้วย omada_radio_set'];
    }
}
