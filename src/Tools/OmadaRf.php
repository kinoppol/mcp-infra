<?php
namespace Mcp\Tools;

/**
 * AP ของ Omada สำหรับผังติดตั้ง (ใช้ร่วมกับ UniFi) — อ่านอย่างเดียว
 * path/ชื่อฟิลด์ตามสเปก Omada Open API: aps/{mac}/radios (ช่องและกำลังส่งจริง), aps/{mac}/radio-config (ระดับกำลังส่งที่ตั้งไว้)
 */
trait OmadaRf
{
    /** กำลังส่งสูงสุด 2.4/5 GHz (dBm) และกำลังขยายเสา (dBi) โดยประมาณ — ของจริงขึ้นกับกฎของแต่ละประเทศ */
    private const AP_SPEC = ['EAP225-Outdoor' => [24, 22, 3, 4], 'EAP225' => [24, 22, 4, 5], 'EAP245' => [24, 25, 4, 4], 'EAP110' => [24, 0, 3, 0], 'EAP115' => [20, 0, 3, 0],
        'EAP610' => [23, 23, 4, 5], 'EAP620' => [25, 25, 4, 5], 'EAP650' => [26, 26, 4, 5], 'EAP660' => [26, 26, 4, 5], 'EAP670' => [26, 28, 4, 5]];
    private const TX_LEVEL = [0 => 'low', 1 => 'medium', 2 => 'high', 3 => 'custom', 4 => 'auto'];
    /** รหัส channelWidth ของ radio-config → MHz (ค่าแบบ auto ใช้ความกว้างสูงสุดที่ช่วงนั้นยอม) */
    private const WIDTH = [2 => 20, 3 => 40, 4 => 40, 5 => 80, 6 => 80, 7 => 160, 8 => 160, 9 => 240, 10 => 320];

    /** @return list<array{ref:string,name:string}> */
    public function layoutSites(string $c): array
    {
        return array_map(fn($s) => ['ref' => (string)$s['siteId'], 'name' => (string)($s['name'] ?? $s['siteId'])], $this->list($c, '/sites'));
    }

    /**
     * รูปแบบเดียวกับ Unifi::apLayoutInfo() · seen = BSSID ที่ AP ของ Omada ได้ยิน (ไว้จับคู่กับ AP ยี่ห้ออื่น)
     * @return array{aps:array<string,array>,seen:list<array{by:string,bssid:string,band:string,signal:int}>}
     */
    /** apLayoutInfo ด้วยชื่อ site (ใช้ใน wifi_rf_overview) */
    public function layoutBySiteName(string $c, string $site): array
    {
        return $this->apLayoutInfo($c, $this->siteId($c, ['site' => $site]));
    }

    public function apLayoutInfo(string $c, string $siteId): array
    {
        if (!isset($this->hosts[$c])) throw new \InvalidArgumentException("ไม่พบ Omada controller \"$c\"");
        $s = '/sites/' . rawurlencode($siteId);
        $dev = array_filter($this->list($c, "$s/devices"), fn($d) => strtolower((string)($d['type'] ?? '')) === 'ap');
        $path = [];
        foreach ($dev as $d) if (self::online($d)) {
            $m = self::mac((string)$d['mac']);
            $path["r$m"] = "$s/aps/$m/radios";
            $path["c$m"] = "$s/aps/$m/radio-config";
        }
        $res = $this->many($c, $path);
        $users = []; $seen = [];
        try { foreach ($this->list($c, "$s/clients") as $x) if (!empty($x['apMac'])) $users[self::key((string)$x['apMac'])] = ($users[self::key((string)$x['apMac'])] ?? 0) + 1; } catch (\Throwable) {}
        try {   // AP แปลกปลอมที่ Omada ได้ยิน — AP ของ UniFi เราก็อยู่ในรายการนี้
            foreach ($this->list($c, "$s/insight/rogueaps") as $x) {
                if (!is_numeric($x['signal'] ?? null) || (int)$x['signal'] >= 0 || empty($x['nearestApMac']) || empty($x['bssid'])) continue;
                $seen[] = ['by' => self::key((string)$x['nearestApMac']), 'bssid' => self::key((string)$x['bssid']), 'band' => (int)($x['radioId'] ?? 0) === 0 ? '2g' : '5g', 'signal' => (int)$x['signal']];
            }
        } catch (\Throwable) {}
        $aps = []; $noRadio = 0;
        foreach ($dev as $d) {
            $m = self::mac((string)$d['mac']); $on = self::online($d);
            $model = (string)($d['modelName'] ?? $d['model'] ?? '');
            $radios = $on ? self::layoutRadios($model, (array)($res["r$m"] ?? []), (array)($res["c$m"] ?? [])) : [];
            if ($on && !$radios) $noRadio++;
            $aps[self::key($m)] = ['name' => (string)(($d['name'] ?? '') ?: $m), 'model' => $model, 'system' => 'omada', 'online' => $on, 'clients' => $users[self::key($m)] ?? 0, 'radios' => $radios];
        }
        return ['aps' => $aps, 'seen' => $seen, 'no_radio' => $noRadio];
    }

    /** ช่อง/ความกว้าง/กำลังส่งของแต่ละคลื่น — ใช้ค่าที่ AP รายงานก่อน ไม่มีจึงใช้ค่าที่ตั้งไว้ */
    private static function layoutRadios(string $model, array $now, array $cfg): array
    {
        $spec = [23, 23, 3, 4];
        foreach (self::AP_SPEC as $k => $v) if (stripos($model, $k) === 0) { $spec = $v; break; }
        $out = [];
        foreach (['2g' => [['wp2g'], ['radioSetting2g']], '5g' => [['wp5g', 'wp5g2'], ['radioSetting5g', 'radioSetting5g1', 'radioSetting5g2']]] as $band => [$wps, $sets]) {
            $w = []; $r = [];
            foreach ($wps as $k) if (!empty($now[$k]['actualChannel'])) { $w = $now[$k]; break; }
            foreach ($sets as $k) if (!empty($cfg[$k])) { $r = $cfg[$k]; break; }
            if (($r['radioEnable'] ?? true) === false) continue;
            $freq = preg_match('/(\d{4})\s*MHz/i', (string)($w['actualChannel'] ?? ''), $f) ? (int)$f[1] : (int)($r['freq'] ?? 0);
            // radio-config.channel เป็นลำดับของช่อง ไม่ใช่เลขช่อง จึงคิดจากความถี่
            $ch = preg_match('/^\s*(\d{1,3})\b/', (string)($w['actualChannel'] ?? ''), $x) ? (int)$x[1]
                : ($freq === 2484 ? 14 : ($freq > 2400 && $freq < 2500 ? intdiv($freq - 2407, 5) : ($freq > 5000 && $freq < 5950 ? intdiv($freq - 5000, 5) : 0)));
            if ($ch < 1) continue;
            $width = preg_match('/(\d{2,3})/', (string)($w['bandWidth'] ?? ''), $b) ? (int)$b[1] : (self::WIDTH[(int)($r['channelWidth'] ?? 0)] ?? 20);
            $mode = self::TX_LEVEL[$r['txPowerLevel'] ?? -1] ?? '';
            $i = $band === '2g' ? 0 : 1;
            $known = (int)($w['txPower'] ?? 0) > 0;
            $max = $spec[$i] ?: 23;
            $tx = $known ? (int)$w['txPower'] : ($mode === 'custom' && (int)($r['txPower'] ?? 0) > 0 ? (int)$r['txPower'] : max(1, $max - (['medium' => 5, 'low' => 11][$mode] ?? 0)));
            $full = $known && $mode === 'high';   // ตั้งไว้สูงสุดอยู่แล้ว ค่าที่รายงานคือค่าสูงสุดจริง
            $out[$band] = ['channel' => $ch, 'width' => $width, 'block' => $band === '5g' ? Unifi::chBlock($ch, $width) : [$ch],
                'tx' => $tx, 'tx_max' => $full ? $tx : max($max, $tx), 'tx_max_est' => !$full, 'tx_mode' => $mode, 'tx_est' => !$known, 'gain' => $spec[$i + 2] ?: 3]
                + (isset($w['txUtil']) || isset($w['rxUtil']) || isset($w['interUtil']) ? ['util' => (int)min(100, (float)($w['txUtil'] ?? 0) + (float)($w['rxUtil'] ?? 0) + (float)($w['interUtil'] ?? 0))] : []);
        }
        return $out;
    }

    /** MAC แบบที่ผังใช้: aa:bb:cc:dd:ee:ff */
    private static function key(string $m): string
    {
        return strtolower(strtr($m, '-', ':'));
    }

    /** GET หลาย path พร้อมกัน (ครั้งละ 6) — path ที่ผิดพลาดหรือเกินเวลารวม 40 วินาทีได้ null */
    private function many(string $c, array $paths): array
    {
        $h = $this->hosts[$c]; $t = $this->tok($c);
        if ($t === '' && $paths) { $this->list($c, '/sites'); $t = $this->tok($c); }
        $out = array_fill_keys(array_keys($paths), null);
        $mh = curl_multi_init(); $run = []; $end = microtime(true) + 40;
        do {
            while ($paths && count($run) < 6 && microtime(true) < $end) {
                $k = array_key_first($paths);
                $ch = curl_init($h['url'] . self::path($h, $paths[$k]));
                unset($paths[$k]);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_SSL_VERIFYPEER => $h['verify_ssl'], CURLOPT_SSL_VERIFYHOST => $h['verify_ssl'] ? 2 : 0,
                    CURLOPT_HTTPHEADER => ['Accept: application/json', "Authorization: AccessToken=$t"]]);
                curl_multi_add_handle($mh, $ch);
                $run[spl_object_id($ch)] = [$k, $ch];
            }
            curl_multi_exec($mh, $n);
            while ($i = curl_multi_info_read($mh)) {
                [$k, $ch] = $run[spl_object_id($i['handle'])];
                $j = json_decode((string)curl_multi_getcontent($ch), true);
                if ($i['result'] === CURLE_OK && is_array($j) && (int)($j['errorCode'] ?? -1) === 0) $out[$k] = $j['result'] ?? null;
                curl_multi_remove_handle($mh, $ch);
                unset($run[spl_object_id($ch)]);
            }
            if ($run) curl_multi_select($mh, 0.5);
        } while ($run || ($paths && microtime(true) < $end));
        curl_multi_close($mh);
        return $out;
    }
}
