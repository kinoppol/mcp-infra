<?php
namespace Mcp\Tools;

/**
 * อ่าน/ตั้งค่าวิทยุของ AP Omada (EAP): ช่อง ความกว้าง กำลังส่ง เปิด/ปิดคลื่น
 * ใช้ aps/{mac}/radio-config (GET/PATCH), aps/{mac}/radios (ค่าจริง), aps/{mac}/available-channel (ช่องที่ AP ใช้ได้)
 */
trait OmadaRadio
{
    /** คีย์ใน radio-config → [ชื่อคลื่น, radioId] */
    private const RADIO = ['radioSetting2g' => ['2g', 0], 'radioSetting5g' => ['5g', 1], 'radioSetting5g1' => ['5g', 1], 'radioSetting5g2' => ['5g2', 2], 'radioSetting6g' => ['6g', 3]];
    private const CH_5G = [36, 40, 44, 48, 52, 56, 60, 64, 100, 104, 108, 112, 116, 132, 136, 140, 149, 153, 157, 161, 165];
    private const WIDTH_CODE = [20 => '2', 40 => '3', 80 => '5', 160 => '7'];
    private const WIDTH_AUTO = ['2g' => '4', '5g' => '6', '5g2' => '6', '6g' => '8'];

    private function radioTools(array $one): array
    {
        $site = ['site' => ['string', 'ชื่อ site (มี site เดียวไม่ต้องระบุ)', false]];
        $ap = ['ap' => ['string', 'ชื่อ AP (บางส่วนได้ เช่น 542) หรือ MAC', true]];
        return [
            ['name' => 'omada_radio_settings', 'write' => false,
             'description' => 'ค่าวิทยุของ AP Omada (EAP) ต่อคลื่น: ช่อง, ความกว้าง, ระดับกำลังส่งที่ตั้งไว้ และค่าที่ใช้จริง, ช่องที่ AP ใช้ได้, จำนวน client — ใช้ก่อน omada_radio_set',
             'params' => $one + $site + ['ap' => ['string', 'ชื่อ AP (บางส่วนได้ เช่น 542) หรือ MAC (ไม่ใส่ = ทุก AP ใน site)', false]],
             'fn' => function ($a) {
                 $c = $this->pick($a); $s = '/sites/' . rawurlencode($this->siteId($c, $a));
                 $users = null;
                 try { $users = array_count_values(array_map(fn($x) => self::key((string)($x['apMac'] ?? '')), $this->list($c, "$s/clients"))); } catch (\Throwable) {}
                 $out = [];
                 foreach ($this->findAps($c, $s, (string)($a['ap'] ?? '')) as $d) {
                     $row = ['name' => $d['name'] ?? '', 'mac' => self::mac((string)$d['mac']), 'model' => $d['modelName'] ?? $d['model'] ?? '', 'online' => self::online($d)];
                     if ($users !== null) $row['clients'] = $users[self::key($row['mac'])] ?? 0;
                     if ((int)($d['status'] ?? 0) !== 2) {      // ออฟไลน์ก็อ่านค่าที่ตั้งไว้ใน controller ได้
                         try { $row['radios'] = $this->radioRead($c, $s, $row['mac']); } catch (\Throwable $e) { $row['error'] = $e->getMessage(); }
                         try { $row['wlan_group'] = $this->apWlanGroup($c, $s, $row['mac'])[1]; } catch (\Throwable) {}
                     }
                     $out[] = $row;
                 }
                 return ['controller' => $c, 'aps' => $out];
             }],
            ['name' => 'omada_radio_set', 'write' => true,
             'description' => 'ตั้งค่าวิทยุของ AP Omada (EAP) ทีละตัว: channel_2g/channel_5g, width_2g/width_5g (MHz หรือ auto), tx_power_2g/tx_power_5g (low/medium/high/auto หรือเลข dBm), enabled_2g/enabled_5g · ค่าที่ไม่ส่งมาคงเดิม · AP ออฟไลน์ก็ตั้งไว้ล่วงหน้าได้ controller จะส่งให้เมื่อกลับมาออนไลน์ · เรียกครั้งแรกโดยไม่ส่ง confirm จะได้แผนจาก → เป็น · client บน AP นั้นหลุดประมาณ 10–60 วินาที',
             'params' => $one + $site + $ap + [
                 'channel_2g' => ['string', 'ช่อง 2.4 GHz (1, 6, 11 หรือ auto)', false], 'channel_5g' => ['string', 'ช่อง 5 GHz หรือ auto', false],
                 'width_2g' => ['string', '20, 40 หรือ auto', false], 'width_5g' => ['string', '20, 40, 80, 160 หรือ auto', false],
                 'tx_power_2g' => ['string', 'low, medium, high, auto หรือ dBm เช่น 14', false], 'tx_power_5g' => ['string', 'low, medium, high, auto หรือ dBm เช่น 20', false],
                 'enabled_2g' => ['boolean', 'false = ปิดคลื่น 2.4 GHz (แผนเตือน client ที่อยู่บนคลื่นนั้นและ AP ที่จะไม่เหลือคลื่นไหนเปิด)', false], 'enabled_5g' => ['boolean', 'false = ปิดคลื่น 5 GHz', false]],
             'preview' => fn($a) => $this->radioApply($a, false),
             'fn' => fn($a) => $this->radioApply($a, true)],
            ['name' => 'omada_ap_wlan_group_set', 'write' => true, 'description' => 'ย้าย AP Omada ไปใช้ WLAN group อื่น (ชุด SSID ที่ AP ปล่อย) — ดูกลุ่มปัจจุบันจาก omada_radio_settings และ SSID ในกลุ่มจาก omada_wlans · client บน AP นั้นหลุดชั่วครู่',
             'params' => $one + $site + $ap + ['wlan' => ['string', 'ชื่อ WLAN group ปลายทาง', true]],
             'preview' => fn($a) => $this->wlanGroupSet($a, false), 'fn' => fn($a) => $this->wlanGroupSet($a, true)],
        ];
    }

    /** [id, ชื่อ] ของ WLAN group ที่ AP ใช้ */
    private function apWlanGroup(string $c, string $s, string $mac): array
    {
        $r = (array)$this->req($c, 'GET', "$s/aps/$mac");
        $id = (string)($r['wlanGroupId'] ?? $r['wlanId'] ?? $r['wlan group id'] ?? '');
        foreach ($this->list($c, "$s/wireless-network/wlans") as $w) if ((string)($w['wlanId'] ?? $w['id'] ?? '') === $id) return [$id, (string)($w['name'] ?? $id)];
        return [$id, $id !== '' ? $id : '?'];
    }

    private function wlanGroupSet(array $a, bool $apply): array
    {
        [$c, $s] = $this->ctx($a); $d = $this->device($c, $s, (string)$a['ap'], 'ap'); $mac = self::mac((string)$d['mac']); $q = trim((string)$a['wlan']);
        $all = $this->list($c, "$s/wireless-network/wlans"); $f = array_values(array_filter($all, fn($w) => strcasecmp((string)($w['name'] ?? ''), $q) === 0));
        if (count($f) !== 1) throw new \InvalidArgumentException('ไม่พบ WLAN group — มี: ' . implode(', ', array_column($all, 'name')));
        [$id, $was] = $this->apWlanGroup($c, $s, $mac); $to = (string)($f[0]['wlanId'] ?? $f[0]['id']);
        $ssid = fn(string $g) => array_column(array_filter($this->ssids($c, $s), fn($x) => $x['wlan_id'] === rawurlencode($g)), 'name');
        $o = ['controller' => $c, 'ap' => $d['name'] ?? $mac, 'wlan_group' => $id === $to ? "$was (ใช้กลุ่มนี้อยู่แล้ว)" : "$was → {$f[0]['name']}", 'ssids_before' => $ssid($id), 'ssids_after' => $ssid($to)];
        if ($apply && $id !== $to) $this->req($c, 'PATCH', "$s/aps/$mac/wlan-group", ['wlanGroupId' => $to]);
        return $o;
    }

    /** AP ใน site ที่ตรงกับ MAC หรือส่วนของชื่อ (ว่าง = ทุกตัว) */
    private function findAps(string $c, string $s, string $q): array
    {
        $q = trim($q);
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $q) ?? '');
        $isMac = preg_match('/^([0-9a-f]{2}[:-]?){5}[0-9a-f]{2}$/i', $q) === 1;
        $aps = array_values(array_filter($this->list($c, "$s/devices"), fn($d) => strtolower((string)($d['type'] ?? '')) === 'ap'));
        $m = $q === '' ? $aps : array_values(array_filter($aps, fn($d) => $isMac
            ? strtr(self::mac((string)$d['mac']), ['-' => '']) === $hex : mb_stripos((string)($d['name'] ?? ''), $q) !== false));
        if (!$m && $q !== '') throw new \InvalidArgumentException("ไม่พบ AP \"$q\" — มี: " . implode(', ', array_map(fn($d) => $d['name'] ?? $d['mac'], $aps)));
        return $m;
    }

    /** ช่องที่ AP ใช้ได้ต่อ radioId: [radioId => [ช่อง => ['freq' => MHz, 'index' => int, 'widths' => int[]]]] */
    private function radioChannels(string $c, string $s, string $mac): array
    {
        $r = (array)$this->req($c, 'GET', "$s/aps/$mac/available-channel");
        $out = [];
        foreach (array_is_list($r) ? $r : [$r] as $x) {
            foreach ((array)($x['apChannelDetailList'] ?? []) as $d) {
                if (empty($d['channel']) || empty($d['freq'])) continue;
                $out[(int)($x['radioId'] ?? -1)][(int)$d['channel']] = ['freq' => (int)$d['freq'], 'index' => (int)($d['index'] ?? 0), 'widths' => array_map('intval', (array)($d['availableChannelWidthList'] ?? []))];
            }
        }
        return $out;
    }

    /** radio-config ใช้ channel เป็นลำดับ ไม่ใช่เลขช่อง — ยึดความถี่ก่อน */
    private static function radioChannel(array $r, array $avail): int|string
    {
        $raw = (int)($r['channel'] ?? 0);
        if ($raw === 0) return 'auto';
        $f = (int)($r['freq'] ?? 0);
        foreach ($avail as $ch => $d) if ($f && $d['freq'] === $f) return $ch;
        if ($f === 2484) return 14;
        if ($f > 2400 && $f < 2500) return intdiv($f - 2407, 5);
        if ($f > 5000 && $f < 5950) return intdiv($f - 5000, 5);
        foreach ($avail as $ch => $d) if ($d['index'] === $raw) return $ch;
        // controller บางรุ่นไม่ส่ง freq/index ของ 5 GHz มาให้ แต่เก็บช่องเป็นลำดับในตารางนี้ (2 = 40, 21 = 165)
        if ($avail && !isset($avail[$raw]) && min(array_keys($avail)) >= 36) return self::CH_5G[$raw - 1] ?? $raw;
        return $raw;
    }

    private static function radioState(array $r, array $avail): array
    {
        $w = (int)($r['channelWidth'] ?? 0);
        $tx = self::TX_LEVEL[(int)($r['txPowerLevel'] ?? 4)] ?? 'auto';
        return ['enabled' => (bool)($r['radioEnable'] ?? true), 'channel' => self::radioChannel($r, $avail),
            'width' => array_search((string)$w, self::WIDTH_CODE, true) ?: 'auto', 'tx_power' => $tx === 'custom' ? (int)($r['txPower'] ?? 0) : $tx];
    }

    private function radioRead(string $c, string $s, string $mac): array
    {
        $cfg = (array)$this->req($c, 'GET', "$s/aps/$mac/radio-config");
        $avail = $now = [];
        try { $avail = $this->radioChannels($c, $s, $mac); } catch (\Throwable) {}
        try { $now = (array)$this->req($c, 'GET', "$s/aps/$mac/radios"); } catch (\Throwable) {}
        $wp = ['radioSetting2g' => 'wp2g', 'radioSetting5g' => 'wp5g', 'radioSetting5g1' => 'wp5g', 'radioSetting5g2' => 'wp5g2', 'radioSetting6g' => 'wp6g'];
        $out = [];
        foreach (self::RADIO as $k => [$band, $id]) {
            if (empty($cfg[$k]) || !is_array($cfg[$k])) continue;
            $list = $avail[$id] ?? [];
            $out[$band] = ['set' => self::radioState($cfg[$k], $list), 'now' => self::pickKeys((array)($now[$wp[$k]] ?? []), ['actualChannel', 'bandWidth', 'txPower', 'maxTxRate', 'rdMode', 'txUtil', 'rxUtil', 'interUtil'])];
            if ($list) $out[$band]['channels_allowed'] = array_keys($list);
        }
        return $out;
    }

    /** รวมค่าที่ขอเข้ากับค่าปัจจุบันของคลื่นหนึ่ง → setting ที่จะส่ง (null = ไม่มีอะไรเปลี่ยน) */
    private static function radioMerge(string $band, array $r, array $avail, array $a, array &$changes): ?array
    {
        $get = function (string $k) use ($a, $band) { $v = $a["{$k}_$band"] ?? null; return $v === '' ? null : $v; };
        [$en, $ch, $w, $tx] = [$get('enabled'), $get('channel'), $get('width'), $get('tx_power')];
        $was = self::radioState($r, $avail);
        $new = $r;
        if ($en !== null) $new['radioEnable'] = (bool)$en;
        if ($w !== null) {
            $w = strtolower(trim((string)$w));
            if ($w !== 'auto' && (!isset(self::WIDTH_CODE[(int)$w]) || !ctype_digit($w) || ($band === '2g' && (int)$w > 40))) throw new \InvalidArgumentException("width_$band ไม่ถูกต้อง: $w");
            $new['channelWidth'] = $w === 'auto' ? self::WIDTH_AUTO[$band] : self::WIDTH_CODE[(int)$w];
        }
        if ($tx !== null) {
            $tx = strtolower(trim((string)$tx));
            $lv = array_search($tx, self::TX_LEVEL, true);
            if (ctype_digit($tx) && (int)$tx >= 1 && (int)$tx <= 30) { $new['txPowerLevel'] = 3; $new['txPower'] = (int)$tx; }
            elseif ($lv !== false && $tx !== 'custom') $new['txPowerLevel'] = $lv;
            else throw new \InvalidArgumentException("tx_power_$band ต้องเป็น low, medium, high, auto หรือ 1–30 dBm");
        }
        if ($ch !== null && strtolower(trim((string)$ch)) === 'auto') { $new['channel'] = '0'; unset($new['freq']); }
        elseif ($ch !== null) {
            if (!$avail) throw new \RuntimeException("อ่านรายการช่อง $band ที่ AP ใช้ได้จาก controller ไม่ได้ จึงไม่เปลี่ยนช่อง");
            if (!ctype_digit(trim((string)$ch)) || !isset($avail[(int)$ch])) throw new \InvalidArgumentException("AP นี้ใช้ช่อง $band $ch ไม่ได้ — ใช้ได้: " . implode(', ', array_keys($avail)));
            $new['channel'] = (string)(int)$ch; $new['freq'] = $avail[(int)$ch]['freq'];
            // รายการช่องที่อนุญาตว่าง = controller อาจแก้ช่องกลับ จึงเติมทุกช่องที่ AP ใช้ได้
            if (($r['channelRange'] ?? null) === []) $new['channelRange'] = array_column($avail, 'freq');
        }
        $to = self::radioState($new, $avail);
        $ok = $avail[$to['channel']]['widths'] ?? [];
        if (($ch !== null || $w !== null) && $ok && is_int($to['width']) && !in_array($to['width'], $ok, true)) throw new \InvalidArgumentException("ช่อง {$to['channel']} ใช้ความกว้าง {$to['width']} MHz ไม่ได้ — ได้: " . implode(', ', $ok));
        $txt = fn($v) => is_bool($v) ? ($v ? 'on' : 'off') : (string)$v;
        $n = count($changes);
        foreach ($to as $k => $v) if ($v !== $was[$k]) $changes[] = "$band $k: {$txt($was[$k])} → {$txt($v)}";
        if (count($changes) === $n) return null;
        // ไม่ได้เปลี่ยนช่อง: ไม่ส่ง channel กลับ เพราะค่าที่อ่านมาเป็นลำดับ ไม่ใช่เลขช่อง (freq บอกช่องเดิมอยู่แล้ว) · auto (0) ส่งตามเดิม
        if ($ch === null && (int)($new['channel'] ?? 0) !== 0 && !empty($new['freq'])) unset($new['channel']);
        return $new;
    }

    private function radioApply(array $a, bool $apply): array
    {
        $c = $this->pick($a); $s = '/sites/' . rawurlencode($this->siteId($c, $a));
        if (trim((string)($a['ap'] ?? '')) === '') throw new \InvalidArgumentException('ต้องระบุ ap');
        $m = $this->findAps($c, $s, (string)$a['ap']);
        if (count($m) !== 1) throw new \InvalidArgumentException('ตรงกับ AP หลายตัว ระบุให้แคบลง: ' . implode(', ', array_column($m, 'name')));
        $d = $m[0]; $mac = self::mac((string)$d['mac']);
        if ((int)($d['status'] ?? 0) === 2) throw new \RuntimeException(($d['name'] ?? $mac) . ' ยังไม่ได้รับเข้าระบบ ตั้งค่าไม่ได้');
        $off = !self::online($d);
        $cfg = (array)$this->req($c, 'GET', "$s/aps/$mac/radio-config");
        $avail = [];
        try { $avail = $this->radioChannels($c, $s, $mac); } catch (OmadaError) {}
        if (!$avail && $off) {      // AP ออฟไลน์บอกช่องไม่ได้ ใช้รายการของ AP รุ่นเดียวกันที่ออนไลน์
            foreach ($this->findAps($c, $s, '') as $x) {
                if (!self::online($x) || ($x['model'] ?? '') !== ($d['model'] ?? '-')) continue;
                try { $avail = $this->radioChannels($c, $s, self::mac((string)$x['mac'])); } catch (OmadaError) {}
                if ($avail) break;
            }
        }
        $body = []; $changes = []; $want = []; $has = [];
        foreach (self::RADIO as $k => [$band, $id]) {
            if (empty($cfg[$k]) || !is_array($cfg[$k])) continue;
            $has[$band] = true;
            $new = self::radioMerge($band, $cfg[$k], $avail[$id] ?? [], $a, $changes);
            if ($new !== null) { $body[$k] = $new; $want[$k] = self::radioState($new + ['channel' => $cfg[$k]['channel'] ?? 0], $avail[$id] ?? []); }
        }
        foreach (['2g', '5g'] as $b) foreach (['channel', 'width', 'tx_power', 'enabled'] as $p) {
            if (($a["{$p}_$b"] ?? '') !== '' && empty($has[$b])) throw new \InvalidArgumentException("AP นี้ไม่มีคลื่น $b");
        }
        $out = ['controller' => $c, 'ap' => $d['name'] ?? $mac, 'mac' => $mac, 'changes' => $changes ?: ['(ไม่มีอะไรเปลี่ยน)']];
        // ปิดคลื่น: เตือน client ที่ยังอยู่บนคลื่นนั้น และ AP ที่จะไม่เหลือคลื่นไหนเปิด
        $warn = []; $offNow = [];
        foreach ($body + $cfg as $k => $r) if (isset(self::RADIO[$k]) && is_array($r)) $offNow[self::RADIO[$k][0]] = (($body[$k] ?? $r)['radioEnable'] ?? true) === false;
        foreach (['2g' => 0, '5g' => 1] as $b => $rid) {
            if (!isset($a["enabled_$b"]) || $a["enabled_$b"] === '' || filter_var($a["enabled_$b"], FILTER_VALIDATE_BOOL) || !str_contains(implode(' ', $changes), "$b enabled")) continue;
            try {
                $cl = array_values(array_filter($this->list($c, "$s/clients"), fn($x) => self::key((string)($x['apMac'] ?? '')) === self::key($mac) && (int)($x['radioId'] ?? -1) === $rid));
                if ($cl) $warn[] = "มี client บน $b อยู่ " . count($cl) . ' เครื่อง จะหลุดและต้องย้ายไปคลื่น/AP อื่น: ' . implode(', ', array_slice(array_map(fn($x) => (string)(($x['name'] ?? '') ?: ($x['hostName'] ?? '') ?: ($x['mac'] ?? '?')), $cl), 0, 25));
            } catch (\Throwable) { $warn[] = "อ่านรายชื่อ client บน $b ไม่ได้ — ตรวจเองก่อนปิด"; }
        }
        if ($offNow && !in_array(false, $offNow, true)) $warn[] = count($offNow) === 1 ? 'AP รุ่นนี้มีคลื่นเดียว — ปิดแล้วเท่ากับปิด WiFi ทั้งเครื่อง' : 'ทุกคลื่นของ AP นี้จะถูกปิด — เท่ากับปิด WiFi ทั้งเครื่อง';
        if ($warn) $out['warnings'] = $warn;
        if ($off) $out['offline'] = 'AP ออฟไลน์อยู่ ค่าจะถูกเก็บใน controller และส่งให้ AP เมื่อกลับมาออนไลน์ — ตรวจซ้ำด้วย omada_radio_settings หลังออนไลน์';
        if (!$apply) return $out + ['note' => 'แผนเท่านั้น ยังไม่ได้เปลี่ยน'];
        if (!$body) return $out;
        $this->req($c, 'PATCH', "$s/aps/$mac/radio-config", $body);
        // อ่านกลับมาเทียบ — controller อาจแก้ค่าที่ไม่ยอมรับให้เองโดยไม่แจ้งผิดพลาด
        $after = (array)$this->req($c, 'GET', "$s/aps/$mac/radio-config"); $bad = [];
        foreach ($want as $k => $w) {
            $now = self::radioState((array)($after[$k] ?? []), $avail[self::RADIO[$k][1]] ?? []);
            foreach ($w as $f => $v) if ($now[$f] !== $v) $bad[] = self::RADIO[$k][0] . " $f: ต้องการ " . json_encode($v) . ' ได้ ' . json_encode($now[$f]);
        }
        return $out + ['verified' => !$bad] + ($bad ? ['mismatch' => $bad] : []) + ($off ? [] : ['note' => 'client บน AP นี้หลุดประมาณ 10–60 วินาที']);
    }
}
