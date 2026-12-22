<?php
namespace Mcp\Tools;

/**
 * UniFi: เปิด/ปิดวิทยุทีละคลื่น, AP group, สถานะวิทยุจริง, ความสามารถของ client, snapshot ก่อน/หลังเปลี่ยน และย้อนการเปลี่ยนแปลง — ใช้ใน class Unifi
 * สถานะ: ทดสอบกับ fake server ตามโครงสร้าง legacy/v2 API ของ UniFi Network เท่านั้น — ยังไม่ได้ลองกับ controller จริง
 *  - ปิดวิทยุใช้ wlan_overrides ของอุปกรณ์ (ทุก SSID บนคลื่นนั้น enabled=false) แบบเดียวกับ "WLAN override" ในหน้าเว็บรุ่นเก่า
 *  - AP group ใช้ /v2/api/site/{site}/apgroups (GET/POST/PUT/DELETE) และ wlanconf.ap_group_ids
 */
trait UnifiRadio
{
    // ------------------------------------------------------------ เก็บประวัติการเปลี่ยน / snapshot (logs/)
    private function store(string $dir): string
    {
        $d = $this->c->root . '/logs/' . $dir;
        if (!is_dir($d) && !@mkdir($d, 0770, true) && !is_dir($d)) throw new \RuntimeException("สร้างโฟลเดอร์ logs/$dir ไม่ได้");
        return $d;
    }

    private function saveRec(string $dir, string $prefix, array $rec): string
    {
        $id = $prefix . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $rec = ['id' => $id, 'time' => date('Y-m-d H:i:s')] + $rec;
        if (@file_put_contents($this->store($dir) . "/$id.json", json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) throw new \RuntimeException("บันทึก logs/$dir/$id.json ไม่ได้");
        return $id;
    }

    private function loadRec(string $dir, string $id): array
    {
        if (!preg_match('/^[a-z]{1,4}\d{8}-\d{6}-[0-9a-f]{6}$/', $id)) throw new \InvalidArgumentException('id ไม่ถูกต้อง');
        $f = $this->c->root . "/logs/$dir/$id.json";
        if (!is_file($f)) throw new \InvalidArgumentException("ไม่พบ $id");
        return (array)json_decode((string)file_get_contents($f), true);
    }

    /** บันทึกค่าเดิมก่อนแก้ → change_id (ใช้กับ unifi_change_revert) — บันทึกไม่ได้ก็ไม่ขวางการแก้ */
    private function recordChange(string $tool, string $c, string $ref, string $site, array $items, array $summary): ?string
    {
        if (!$items) return null;
        try { return $this->saveRec('unifi-changes', 'chg', ['tool' => $tool, 'console' => $c, 'site_ref' => $ref, 'site' => $site, 'summary' => $summary, 'items' => $items]); }
        catch (\Throwable) { return null; }
    }

    // ------------------------------------------------------------ ตัวช่วย
    private static function bandKey(string $radio): string
    {
        return ['ng' => '2g', 'na' => '5g', '6e' => '6g'][$radio] ?? $radio;
    }

    /** SSID นี้ปล่อยบนคลื่นนี้ไหม (wlan_bands / wlan_band) */
    private static function wlanOnBand(array $w, string $band): bool
    {
        $b = (array)($w['wlan_bands'] ?? []);
        if ($b) return in_array($band, $b, true);
        $one = (string)($w['wlan_band'] ?? 'both');
        return $one === 'both' ? in_array($band, ['2g', '5g'], true) : $one === $band;
    }

    /** AP group ทั้งหมดของ site (raw) + ข้อผิดพลาด (null = อ่านได้) */
    private function apGroupRows(string $c, string $ref, ?string &$err = null): array
    {
        $err = null;
        try {
            $r = $this->legacy($c, 'GET', '/v2/api/site/' . rawurlencode($ref) . '/apgroups');
            $rows = array_is_list($r) ? $r : (array)($r['data'] ?? []);
            return array_values(array_filter($rows, fn($g) => is_array($g) && isset($g['name'])));
        } catch (\Throwable $e) { $err = mb_substr($e->getMessage(), 0, 200); return []; }
    }

    /** group ที่ AP แต่ละตัวอยู่: mac(ไม่มี :) → [ชื่อ group] */
    private static function groupsByAp(array $groups): array
    {
        $out = [];
        foreach ($groups as $g) foreach ((array)($g['device_macs'] ?? []) as $m) $out[str_replace(':', '', strtolower((string)$m))][] = (string)$g['name'];
        return $out;
    }

    /** client WiFi ของ site แยกตาม AP → คลื่น → รายการ */
    private function staByAp(string $c, string $ref): array
    {
        $out = [];
        foreach ($this->ls($c, $ref, '/stat/sta') as $x) {
            if (!empty($x['is_wired']) || empty($x['ap_mac'])) continue;
            $out[strtolower((string)$x['ap_mac'])][self::bandKey((string)($x['radio'] ?? ''))][] = $x;
        }
        return $out;
    }

    private static function staLabel(array $x): string
    {
        return (string)(($x['name'] ?? '') ?: ($x['hostname'] ?? '') ?: ($x['mac'] ?? '?'));
    }

    /** รุ่น WiFi จาก radio_proto ของ controller */
    private static function wifiGen(?string $proto): ?string
    {
        return match ((string)$proto) { 'be' => 'WiFi 7', 'ax' => 'WiFi 6', 'ac' => 'WiFi 5', 'ng', 'na', 'n' => 'WiFi 4', 'a', 'b', 'g' => 'legacy (a/b/g)', default => null };
    }

    /** ช่อง → คลื่น */
    private static function chBand(mixed $ch, mixed $radio = ''): ?string
    {
        if ((string)$radio !== '') return self::bandKey((string)$radio);
        $n = (int)$ch;
        return $n <= 0 ? null : ($n <= 14 ? '2g' : '5g');
    }

    /**
     * คลื่น/AP ที่ client แต่ละเครื่องเคยต่อใน N ชั่วโมง
     * ลำดับ: stat/event (controller รุ่นเก่า: EVT_WU_Connected / Roam / RoamRadio) → v2 system-log/client-alert (Network รุ่นใหม่ที่ stat/event ตอบ 404)
     * @return array{0: array<string, array{bands: array, aps: array}>, 1: ?string} [mac → ประวัติ, ข้อผิดพลาด/หมายเหตุ]
     */
    private function bandHistory(string $c, string $ref, int $hours, array $apNames): array
    {
        if ($hours <= 0) return [[], null];
        $out = []; $errs = [];
        try {
            $ev = (array)($this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/stat/event', ['within' => $hours, '_limit' => 3000, '_sort' => '-time'])['data'] ?? []);
            foreach ($ev as $e) {
                $m = strtolower((string)($e['user'] ?? $e['client'] ?? ''));
                if ($m === '' || !str_starts_with((string)($e['key'] ?? ''), 'EVT_WU_')) continue;
                foreach ([['channel', 'radio'], ['channel_from', 'radio_from'], ['channel_to', 'radio_to']] as [$ck, $rk]) {
                    if (!isset($e[$ck]) && !isset($e[$rk])) continue;
                    $b = self::chBand($e[$ck] ?? 0, $e[$rk] ?? '');
                    if ($b) $out[$m]['bands'][$b] = true;
                }
                foreach (['ap', 'ap_from', 'ap_to'] as $k) if (!empty($e[$k])) { $am = strtolower((string)$e[$k]); $out[$m]['aps'][$apNames[$am] ?? $am] = true; }
            }
            if ($ev) return [$out, null];
        } catch (\Throwable $e) { $errs[] = 'stat/event: ' . mb_substr($e->getMessage(), 0, 100); }
        // v2 system-log: แต่ละรายการมี parameters (CLIENT/DEVICE/…: {id, name}) และข้อความ — หา MAC ของ client, AP และคลื่น/ช่องจากทั้งสองส่วน
        // event การต่อ/roam ของ client อยู่ใน type "all" (category CLIENT_DEVICES) — client-alert มีแค่การแจ้งเตือน
        $n = 0; $oldest = null; $full = true;
        foreach (['client-alert', 'all'] as $type) {
            try {
                for ($page = 0; ; $page++) {
                    if ($page >= 20) { $full = false; break; }   // ไม่เกิน 10,000 รายการ — site ใหญ่อาจย้อนไม่ครบช่วงที่ขอ
                    $r = $this->legacy($c, 'POST', '/v2/api/site/' . rawurlencode($ref) . "/system-log/$type",
                        ['pageNumber' => $page, 'pageSize' => 500, 'timestampFrom' => (time() - $hours * 3600) * 1000, 'timestampTo' => time() * 1000]);
                    $data = (array)($r['data'] ?? (array_is_list($r) ? $r : []));
                    foreach ($data as $e) {
                        $e = (array)$e; $n++;
                        if (($e['category'] ?? 'CLIENT_DEVICES') !== 'CLIENT_DEVICES') continue;
                        self::histFromLog($e, $apNames, $out);
                        $ts = (int)($e['timestamp'] ?? $e['time'] ?? 0); if ($ts) $oldest = min($oldest ?? PHP_INT_MAX, $ts > 1e11 ? intdiv($ts, 1000) : $ts);
                    }
                    if (count($data) < 500) break;
                }
            } catch (\Throwable $e) { $errs[] = "system-log/$type: " . mb_substr($e->getMessage(), 0, 100); }
            if ($out) break;
        }
        if ($out) return [$out, $full ? null : 'ประวัติย้อนได้ถึง ' . date('Y-m-d H:i', (int)$oldest) . ' เท่านั้น (event เยอะเกิน 10,000 รายการ)'];
        return [[], $errs ? 'อ่านประวัติ client ไม่ได้ (' . implode(' · ', $errs) . ')' : "อ่าน system-log ได้ $n รายการแต่ไม่พบข้อมูลคลื่น/ช่องของ client"];
    }

    /** ดึง client MAC / AP / คลื่นจากรายการ system-log v2 หนึ่งรายการ */
    private static function histFromLog(array $e, array $apNames, array &$out): void
    {
        $params = (array)($e['parameters'] ?? []);
        $mac = ''; $aps = []; $text = (string)($e['message'] ?? '') . ' ' . (string)($e['message_raw'] ?? '') . ' ' . (string)($e['key'] ?? '') . ' ' . (string)($e['event'] ?? '');
        $isMac = fn($v) => is_string($v) && preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/i', $v);
        foreach ($params as $k => $p) {
            $id = is_array($p) ? ($p['id'] ?? $p['mac'] ?? '') : $p; $name = is_array($p) ? (string)($p['name'] ?? '') : '';
            $K = strtoupper((string)$k);
            if ($K === 'CLIENT' || $K === 'USER') { if ($isMac($id)) $mac = strtolower($id); continue; }
            if (str_contains($K, 'DEVICE') || $K === 'AP' || str_contains($K, 'AP_')) { if ($isMac($id)) $aps[] = $apNames[strtolower($id)] ?? ($name ?: strtolower($id)); continue; }
            $text .= ' ' . $K . '=' . (is_scalar($id) ? $id : '') . ' ' . $name;
        }
        if ($mac === '') return;
        foreach ($aps as $ap) $out[$mac]['aps'][$ap] = true;
        if (preg_match_all('/\b(2\.4|5|6)\s*GHz\b/i', $text, $g)) foreach ($g[1] as $x) $out[$mac]['bands'][$x === '2.4' ? '2g' : $x . 'g'] = true;
        if (preg_match_all('/(?:CHANNEL\w*=|channel\s*|\bCh\.\s*)(\d{1,3})\b/i', $text, $ch)) foreach ($ch[1] as $x) if ($b = self::chBand((int)$x)) $out[$mac]['bands'][$b] = true;
        if (preg_match_all('/RADIO\w*=(ng|na|6e)\b/i', $text, $rd)) foreach ($rd[1] as $x) $out[$mac]['bands'][self::bandKey(strtolower($x))] = true;
    }

    /** ความสามารถของ client: เห็นบนคลื่นนั้นจริง (ตอนนี้หรือในประวัติ) = true · ไม่เคยเห็น = null (ไม่รู้) */
    private static function clientCaps(array $x, array $hist): array
    {
        $now = self::bandKey((string)($x['radio'] ?? ''));
        $bands = array_keys((array)($hist['bands'] ?? [])); if ($now !== '') $bands[] = $now;
        $bands = array_values(array_unique($bands)); sort($bands);
        $proto = (string)($x['radio_proto'] ?? '');
        return ['wifi_gen' => self::wifiGen($proto), 'supports_5g' => in_array('5g', $bands, true) || in_array($proto, ['ac'], true) ? true : null,
            'supports_6g' => in_array('6g', $bands, true) ? true : null, 'bands_seen' => $bands, 'aps_seen' => array_keys((array)($hist['aps'] ?? []))];
    }

    // ------------------------------------------------------------ เปิด/ปิดวิทยุทีละคลื่น (wlan_overrides)
    /** สถานะคลื่นจาก wlan_overrides: on / off (ทุก SSID ถูกปิด) / partial */
    private static function bandOverrideState(array $d, string $radio, array $wlans): string
    {
        $ids = array_column(array_filter($wlans, fn($w) => self::wlanOnBand($w, self::bandKey($radio))), '_id');
        if (!$ids) return 'on';
        $off = 0;
        foreach ((array)($d['wlan_overrides'] ?? []) as $o) if (($o['radio'] ?? '') === $radio && in_array($o['wlan_id'] ?? '', $ids, true) && ($o['enabled'] ?? true) === false) $off++;
        return $off === 0 ? 'on' : ($off >= count($ids) ? 'off' : 'partial');
    }

    /** wlan_overrides ใหม่หลังเปิด/ปิดคลื่น */
    private static function overridesFor(array $d, string $radio, bool $enable, array $wlans): array
    {
        $ov = array_values((array)($d['wlan_overrides'] ?? []));
        $rname = '';
        foreach ((array)($d['radio_table'] ?? []) as $r) if (($r['radio'] ?? '') === $radio) $rname = (string)($r['name'] ?? '');
        $bandW = array_filter($wlans, fn($w) => self::wlanOnBand($w, self::bandKey($radio)));
        $mine = ['radio', 'radio_name', 'wlan_id', 'enabled', 'name', 'x_passphrase', 'vlan_enabled', 'vlan'];
        foreach ($bandW as $w) {
            $i = null;
            foreach ($ov as $k => $o) if (($o['radio'] ?? '') === $radio && ($o['wlan_id'] ?? '') === $w['_id']) $i = $k;
            if ($enable) {
                if ($i === null) continue;
                if (!array_diff(array_keys($ov[$i]), $mine)) unset($ov[$i]);   // override ที่มีแค่เปิด/ปิด → ลบทิ้ง
                else $ov[$i]['enabled'] = true;
            } else {
                // หน้าเว็บบันทึก override พร้อมชื่อ SSID / รหัส / VLAN ของ SSID นั้นเสมอ — entry ที่มีแค่ enabled ถูก controller บางรุ่นทิ้ง
                $full = ['radio' => $radio, 'radio_name' => $rname, 'wlan_id' => (string)$w['_id'], 'enabled' => false, 'name' => (string)($w['name'] ?? '')];
                foreach (['x_passphrase', 'vlan_enabled', 'vlan'] as $k) if (array_key_exists($k, $w)) $full[$k] = $w[$k];
                if ($i === null) $ov[] = array_filter($full, fn($v) => $v !== '' && $v !== null);
                else $ov[$i]['enabled'] = false;
            }
        }
        return array_values($ov);
    }

    /** ค่าที่ตั้งไว้ของอุปกรณ์ (rest/device/{id}) — stat/device อาจไม่มี wlan_overrides */
    /**
     * ค่าตั้งของอุปกรณ์ — controller บางรุ่นไม่รองรับ GET rest/device/{id} (404)
     * ลำดับ: rest/device/{id} → rest/device (ทั้งหมด กรอง _id) → stat/device/{mac} → stat/device (ทั้งหมด)
     * คืน ['_source' => path ที่ใช้ได้] ด้วย
     */
    private function devConfig(string $c, string $ref, string $id, string $mac = ''): array
    {
        $base = '/api/s/' . rawurlencode($ref);
        $mac = strtolower($mac); $errs = [];
        $find = function (array $rows) use ($id, $mac): ?array {
            foreach ($rows as $d) if ((string)($d['_id'] ?? '') === $id || ($mac !== '' && strtolower((string)($d['mac'] ?? '')) === $mac)) return (array)$d;
            return null;
        };
        $tries = ["/rest/device/" . rawurlencode($id), '/rest/device'];
        if ($mac !== '') $tries[] = '/stat/device/' . rawurlencode($mac);
        $tries[] = '/stat/device';
        foreach ($tries as $t) {
            try {
                $d = $find((array)($this->legacy($c, 'GET', $base . $t)['data'] ?? []));
                if ($d !== null) return $d + ['_source' => $t];
            } catch (\Throwable $e) { $errs[] = "$t: " . mb_substr($e->getMessage(), 0, 60); }
        }
        throw new \RuntimeException('อ่านค่าตั้งของอุปกรณ์ไม่ได้ (' . implode(' · ', $errs) . ')');
    }

    /**
     * WLAN group "MCP radio off" (สร้างโดย tool นี้ ไม่มี SSID) — ใช้ปิดคลื่นด้วย wlangroup_id_ng/na
     * ไม่เดาว่า group อื่นว่างหรือไม่ เพราะ wlanconf ของ controller รุ่นใหม่อาจไม่อ้าง wlangroup เลย
     * @return array{0: array, 1: ?string} [groups, offId]
     */
    private function wlanGroupInfo(string $c, string $ref): array
    {
        $groups = $this->ls($c, $ref, '/rest/wlangroup');
        foreach ($groups as $g) if (($g['name'] ?? '') === self::OFF_GROUP) return [$groups, (string)$g['_id']];
        return [$groups, null];
    }

    /** สถานะเปิด/ปิดคลื่นของ AP: wlan_overrides (ถ้ามี) หรือ wlangroup_id_xx = group "MCP radio off" */
    private static function bandState(array $d, string $rd, array $wlans, ?string $offGroup): string
    {
        if (!array_key_exists('wlan_overrides', $d) && array_key_exists("wlangroup_id_$rd", $d)) {
            $g = (string)$d["wlangroup_id_$rd"];
            return $g === '' || ($offGroup !== null && $g === $offGroup) ? 'off' : 'on';
        }
        return self::bandOverrideState($d, $rd, $wlans);
    }

    private const OFF_GROUP = 'MCP radio off';

    private function radioEnableApply(array $a, bool $apply): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $want = [];
        foreach (['ng' => 'radio_2g_enabled', 'na' => 'radio_5g_enabled'] as $rd => $k) if (isset($a[$k]) && $a[$k] !== '' && $a[$k] !== null) $want[$rd] = filter_var($a[$k], FILTER_VALIDATE_BOOL);
        if (!$want) throw new \InvalidArgumentException('ต้องระบุ radio_2g_enabled และ/หรือ radio_5g_enabled');
        $wlans = $this->ls($c, $ref, '/rest/wlanconf');
        $sta = $this->staByAp($c, $ref);
        $all = $this->ls($c, $ref, '/stat/device');
        $children = [];   // AP ที่ใช้ AP นี้เป็น mesh uplink
        foreach ($all as $x) if (($x['uplink']['type'] ?? '') === 'wireless' && !empty($x['uplink']['uplink_mac'])) $children[strtolower((string)$x['uplink']['uplink_mac'])][] = $x['name'] ?? $x['mac'];

        // วิธีที่ 2 (controller ที่ไม่มี wlan_overrides): ผูกคลื่นนั้นของ AP กับ WLAN group ว่าง · เปิดคืน = group ที่ AP ส่วนใหญ่ใช้บนคลื่นนั้น
        $wg = null; $wgErr = null;
        $wgLoad = function () use (&$wg, &$wgErr, $c, $ref, $wlans, $all) {
            if ($wg !== null || $wgErr !== null) return;
            try {
                [$groups, $empty] = $this->wlanGroupInfo($c, $ref);
                $onG = [];
                foreach (['ng', 'na'] as $rd) {
                    $cnt = [];
                    foreach ($all as $x) { $g = (string)($x["wlangroup_id_$rd"] ?? ''); if ($g !== '' && $g !== $empty) $cnt[$g] = ($cnt[$g] ?? 0) + 1; }
                    arsort($cnt); $onG[$rd] = (string)(array_key_first($cnt) ?? '');
                    if ($onG[$rd] === '') foreach ($groups as $gg) if (($gg['attr_hidden_id'] ?? '') === 'Default' || !empty($gg['attr_no_delete'])) $onG[$rd] = (string)$gg['_id'];
                }
                $wg = ['empty' => $empty, 'on' => $onG, 'names' => array_column($groups, 'name', '_id')];
            } catch (\Throwable $e) { $wgErr = mb_substr($e->getMessage(), 0, 150); }
        };
        $created = null;

        $rows = []; $items = []; $blocked = 0; $methods = [];
        foreach ($this->targetAps($c, $ref, $a) as $d) {
            $m = strtolower((string)$d['mac']);
            $radios = array_column((array)($d['radio_table'] ?? []), 'radio');
            $row = ['ap' => $d['name'] ?? $m, 'mac' => $m, 'model' => self::modelName($d), 'online' => (int)($d['state'] ?? 0) === 1, 'changes' => [], 'warnings' => []];
            try { $cfgDev = $this->devConfig($c, $ref, (string)$d['_id'], $m); } catch (\Throwable) { $cfgDev = []; }
            foreach (['wlan_overrides', 'wlangroup_id_ng', 'wlangroup_id_na'] as $k) if (array_key_exists($k, $cfgDev)) $d[$k] = $cfgDev[$k];
            $mode = array_key_exists('wlan_overrides', $d) ? 'wlan_overrides' : (isset($d['wlangroup_id_ng']) || isset($d['wlangroup_id_na']) ? 'wlangroup' : 'wlan_overrides');
            if ($mode === 'wlangroup') { $wgLoad(); if ($wgErr !== null) { $row['warnings'][] = "อ่าน WLAN group ไม่ได้: $wgErr"; $row['blocked'] = true; } }
            $row['method'] = $mode; $methods[$mode] = true;
            $state = function (array $dev, string $rd) use ($mode, $wlans, &$wg): string {
                if ($mode === 'wlan_overrides') return self::bandOverrideState($dev, $rd, $wlans);
                return self::bandState(array_diff_key($dev, ['wlan_overrides' => 1]), $rd, $wlans, $wg['empty'] ?? null);
            };
            $new = $d; $changed = false; $offAfter = []; $keys = [];
            foreach ($radios as $rd) $offAfter[$rd] = $state($d, $rd) === 'off';
            foreach ($want as $rd => $en) {
                $b = self::bandKey($rd);
                if (!in_array($rd, $radios, true)) { $row['warnings'][] = "AP รุ่นนี้ไม่มีคลื่น $b"; continue; }
                $was = $state($new, $rd);
                $to = $en ? 'on' : 'off';
                $offAfter[$rd] = !$en;
                if ($was === $to) { $row['changes'][] = "$b: $was (ไม่เปลี่ยน)"; continue; }
                if ($mode === 'wlan_overrides') { $new['wlan_overrides'] = self::overridesFor($new, $rd, $en, $wlans); $keys['wlan_overrides'] = true; }
                elseif ($wg !== null) {
                    $target = $en ? $wg['on'][$rd] : ($wg['empty'] ?? '__new__');
                    if ($en && $target === '') { $row['warnings'][] = "หา WLAN group เดิมของคลื่น $b ไม่ได้"; $row['blocked'] = true; continue; }
                    $new["wlangroup_id_$rd"] = $target; $keys["wlangroup_id_$rd"] = true;
                    $row['changes'][] = "$b: WLAN group " . ($wg['names'][$d["wlangroup_id_$rd"] ?? ''] ?? ($d["wlangroup_id_$rd"] ?? '-')) . ' → ' . ($target === '__new__' ? self::OFF_GROUP . ' (สร้างใหม่ ไม่มี SSID)' : ($wg['names'][$target] ?? $target));
                }
                $changed = true;
                $row['changes'][] = "$b: $was → $to";
                if (!$en) {
                    $cl = $sta[$m][$b] ?? [];
                    if ($cl) $row['warnings'][] = "มี client บน $b อยู่ " . count($cl) . ' เครื่อง จะหลุดและต้องย้ายไปคลื่น/AP อื่น: ' . implode(', ', array_slice(array_map(fn($x) => self::staLabel($x), $cl), 0, 25)) . (count($cl) > 25 ? ' …' : '');
                    if ($rd === 'na' && ($d['uplink']['type'] ?? '') === 'wireless') { $row['warnings'][] = 'AP นี้ใช้ mesh (ไร้สาย) เป็น uplink — ปิด 5 GHz แล้ว AP จะหลุดจากเครือข่าย'; $row['blocked'] = true; }
                    if ($rd === 'na' && !empty($children[$m])) { $row['warnings'][] = 'AP เหล่านี้ใช้ AP นี้เป็น mesh uplink จะหลุด: ' . implode(', ', $children[$m]); $row['blocked'] = true; }
                }
            }
            if ($radios && !in_array(false, $offAfter, true)) {
                $row['warnings'][] = count($radios) === 1 ? 'AP รุ่นนี้มีคลื่นเดียว (' . self::bandKey($radios[0]) . ') — ปิดแล้วเท่ากับปิด WiFi ทั้งเครื่อง' : 'ทุกคลื่นของ AP นี้จะถูกปิด — เท่ากับปิด WiFi ทั้งเครื่อง';
                if ($changed && empty($a['allow_all_radios_off'])) $row['blocked'] = true;
            }
            if (!empty($row['blocked'])) { $blocked++; $row['blocked'] = 'จะไม่ทำ AP นี้' . (empty($a['allow_all_radios_off']) && !in_array(false, $offAfter, true) ? ' (ส่ง allow_all_radios_off=true ถ้าตั้งใจปิดทั้งเครื่อง)' : ''); }
            if (!$row['warnings']) unset($row['warnings']);
            if ($apply && $changed && empty($row['blocked'])) {
                // WLAN group ว่างยังไม่มี → สร้างครั้งเดียว
                if ($mode === 'wlangroup' && in_array('__new__', $new, true)) {
                    if ($created === null) {
                        try {
                            $r = $this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/rest/wlangroup', ['name' => self::OFF_GROUP]);
                            $created = (string)((($r['data'] ?? [])[0] ?? [])['_id'] ?? '');
                            if ($created === '') throw new \RuntimeException('controller ไม่คืน _id');
                            $wg['empty'] = $created; $wg['names'][$created] = self::OFF_GROUP;
                        } catch (\Throwable $e) { $created = ''; $row['failed'] = true; $row['result'] = 'สร้าง WLAN group ว่างไม่ได้: ' . mb_substr($e->getMessage(), 0, 150); $rows[] = $row; continue; }
                    }
                    if ($created === '') { $row['failed'] = true; $row['result'] = 'ไม่มี WLAN group ว่างให้ใช้'; $rows[] = $row; continue; }
                    foreach ($new as $k => $v) if ($v === '__new__') $new[$k] = $created;
                }
                $path = '/api/s/' . rawurlencode($ref) . '/rest/device/' . rawurlencode((string)$d['_id']);
                $before = []; $after = [];
                foreach (array_keys($keys) as $k) { $before[$k] = $k === 'wlan_overrides' ? array_values((array)($d[$k] ?? [])) : ($d[$k] ?? ''); $after[$k] = $new[$k]; }
                $item = ['kind' => 'device', '_id' => (string)$d['_id'], 'mac' => $m, 'name' => $d['name'] ?? $m, 'before' => $before, 'after' => $after];
                try { $this->legacy($c, 'PUT', $path, $after); }
                catch (\Throwable $e) { $row['failed'] = true; $row['result'] = 'ส่งค่าไม่สำเร็จ (PUT): ' . mb_substr($e->getMessage(), 0, 200); $rows[] = $row; continue; }
                // ส่งแล้ว → อ่านกลับว่า controller เก็บค่าไว้จริง · ไม่ตรง = คืนค่าเดิม ไม่บันทึก change
                try { $now = $this->devConfig($c, $ref, (string)$d['_id'], $m); }
                catch (\Throwable $e) {
                    $row['unverified'] = true;
                    $row['result'] = 'ส่งค่าแล้ว แต่อ่านกลับมาตรวจไม่ได้: ' . mb_substr($e->getMessage(), 0, 150) . ' — ตรวจด้วย unifi_ap_radio_status (บันทึก change ไว้ให้ย้อนได้)';
                    $items[] = $item; $rows[] = $row; continue;
                }
                $ok = true;
                foreach (array_keys($keys) as $k) if ($ok) $ok = array_key_exists($k, $now) && ($k === 'wlan_overrides' ? true : (string)$now[$k] === (string)$after[$k]);
                foreach ($want as $rd => $en) if ($ok && in_array($rd, $radios, true)) $ok = $state($now, $rd) === ($en ? 'on' : 'off');
                if ($ok) {
                    $row['result'] = 'ok (controller เก็บค่าแล้ว อ่านกลับจาก ' . ($now['_source'] ?? '?') . ' — ตรวจ VAP ที่ปล่อยจริงด้วย unifi_ap_radio_status หลัง 1–2 นาที)';
                    $items[] = $item;
                } else {
                    $row['failed'] = true;
                    $row['result'] = "ไม่สำเร็จ: controller ไม่เก็บ $mode ที่ส่งไป (อ่านกลับจาก " . ($now['_source'] ?? '?') . ' แล้วยังเป็นค่าเดิม)';
                    $cur = []; foreach (array_keys($keys) as $k) $cur[$k] = $k === 'wlan_overrides' ? array_values((array)($now[$k] ?? [])) : ($now[$k] ?? '');
                    if (json_encode($cur) !== json_encode($before)) {
                        try { $this->legacy($c, 'PUT', $path, $before); $row['result'] .= ' — คืนค่าเดิมแล้ว'; }
                        catch (\Throwable $e) { $row['result'] .= ' — คืนค่าเดิมไม่ได้: ' . mb_substr($e->getMessage(), 0, 120); }
                    }
                }
            }
            $rows[] = $row;
        }
        $mdesc = ['wlan_overrides' => 'wlan_overrides: ทุก SSID บนคลื่นที่ปิด enabled=false (SSID ที่เพิ่มภายหลังจะยังปล่อยบนคลื่นนั้น ต้องสั่งปิดซ้ำ)',
            'wlangroup' => 'wlangroup_id_ng/na: ผูกคลื่นที่ปิดกับ WLAN group "' . self::OFF_GROUP . '" ที่ไม่มี SSID (controller ที่ไม่มี wlan_overrides) · เปิดคืน = group ที่ AP ส่วนใหญ่ใช้บนคลื่นนั้น · ห้ามผูก SSID เข้ากับ group นี้'];
        $o = ['console' => $c, 'site' => $site, 'ap_count' => count($rows), 'blocked' => $blocked, 'aps' => $rows,
            'method' => implode(' · ', array_map(fn($k) => $mdesc[$k], array_keys($methods)))] + ($created ? ['created_wlan_group' => self::OFF_GROUP . " ($created) — ไม่ถูกลบตอน revert"] : []);
        if (!$apply) return $o + ['note' => 'แผนเท่านั้น ยังไม่ได้เปลี่ยน · แนะนำ unifi_change_snapshot ก่อน เพื่อเทียบผลด้วย unifi_change_compare'];
        $failed = array_values(array_filter($rows, fn($r) => !empty($r['failed'])));
        $how = 'ให้หาว่า controller รุ่นนี้เก็บการปิดคลื่นไว้ที่ field ไหน: เรียก unifi_device_config ของ AP หนึ่งตัวด้วย save=true → ปิดคลื่นในหน้าเว็บ UniFi (AP › Settings › Radios) → เรียก unifi_device_config ซ้ำด้วย compare=true จะเห็น field ที่เปลี่ยน';
        if ($failed && !$items) throw new \RuntimeException('ปิด/เปิดคลื่นไม่สำเร็จทุก AP (' . count($failed) . ' ตัว): ' . implode(' | ', array_unique(array_column($failed, 'result'))) . ' · ไม่ได้บันทึก change · ' . $how);
        $id = $this->recordChange('unifi_radio_enable', $c, $ref, $site, $items, ['want' => $want]);
        return $o + ($failed ? ['failed' => count($failed), 'failed_aps' => array_column($failed, 'ap'), 'how_to_find_payload' => $how] : [])
            + ['change_id' => $id, 'change_covers' => array_column($items, 'name'), 'note' => 'AP ที่เปลี่ยนจะ provision ใหม่ client บน AP นั้นหลุดสั้น ๆ · ตรวจ VAP ที่ปล่อยจริงด้วย unifi_ap_radio_status หลัง 1–2 นาที · ย้อนกลับด้วย unifi_change_revert'];
    }

    // ------------------------------------------------------------ AP group
    private function apGroupsView(array $a): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $groups = $this->apGroupRows($c, $ref, $err);
        if ($err !== null) return ['console' => $c, 'site' => $site, 'error' => "อ่าน AP group ไม่ได้: $err", 'hint' => 'controller รุ่นเก่า (ก่อน Network 7.x) ไม่มี AP group'];
        $names = []; $online = [];
        foreach ($this->ls($c, $ref, '/stat/device') as $d) if (($d['type'] ?? '') === 'uap') { $k = str_replace(':', '', strtolower((string)$d['mac'])); $names[$k] = $d['name'] ?? $d['mac']; $online[$k] = (int)($d['state'] ?? 0) === 1; }
        $wlans = $this->ls($c, $ref, '/rest/wlanconf');
        $rows = [];
        foreach ($groups as $g) {
            $mem = array_map(fn($m) => str_replace(':', '', strtolower((string)$m)), (array)($g['device_macs'] ?? []));
            $ssid = [];
            foreach ($wlans as $w) if (($w['ap_group_mode'] ?? '') === 'all' || in_array($g['_id'] ?? '', (array)($w['ap_group_ids'] ?? []), true)) $ssid[] = ($w['name'] ?? '') . (empty($w['enabled']) ? ' (ปิดอยู่)' : '') . (($w['ap_group_mode'] ?? '') === 'all' ? ' (ทุก AP)' : '');
            $rows[] = ['group' => $g['name'], 'id' => $g['_id'] ?? null, 'system' => !empty($g['attr_no_delete']) || !empty($g['attr_hidden_id']) ? true : null,
                'ap_count' => count($mem), 'aps' => array_map(fn($m) => ($names[$m] ?? $m) . (isset($online[$m]) && !$online[$m] ? ' (ออฟไลน์)' : '') . (isset($names[$m]) ? '' : ' (ไม่อยู่ใน site นี้)'), $mem), 'ssids' => $ssid];
        }
        $inGroup = self::groupsByAp($groups);
        $none = array_values(array_map(fn($m) => $names[$m], array_keys(array_diff_key($names, $inGroup))));
        return ['console' => $c, 'site' => $site, 'groups' => array_map(fn($r) => array_filter($r, fn($v) => $v !== null), $rows)] + ($none ? ['aps_without_group' => $none] : []);
    }

    private function apGroupSetApply(array $a, bool $apply): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $name = trim((string)($a['group'] ?? ''));
        if ($name === '') throw new \InvalidArgumentException('ต้องระบุ group');
        $groups = $this->apGroupRows($c, $ref, $err);
        if ($err !== null) throw new \RuntimeException("อ่าน AP group ไม่ได้: $err");
        $g = null; foreach ($groups as $x) if (strcasecmp((string)$x['name'], $name) === 0) $g = $x;
        $create = !empty($a['create']);
        if (!$g && !$create) throw new \InvalidArgumentException("ไม่พบ AP group \"$name\" — มี: " . implode(', ', array_column($groups, 'name')) . ' (ส่ง create=true เพื่อสร้างใหม่)');
        if ($g && $create) throw new \InvalidArgumentException("มี AP group \"$name\" อยู่แล้ว");
        $devs = array_values(array_filter($this->ls($c, $ref, '/stat/device'), fn($d) => ($d['type'] ?? '') === 'uap'));
        $byMac = []; foreach ($devs as $d) $byMac[strtolower((string)$d['mac'])] = $d;
        $resolve = function (string $list) use ($byMac): array {
            $out = [];
            foreach (array_filter(array_map('trim', explode(',', $list))) as $q) {
                $h = strtolower(preg_replace('/[^0-9a-fA-F]/', '', $q) ?? '');
                $hit = array_filter($byMac, fn($d, $m) => (strlen($h) === 12 && str_replace(':', '', $m) === $h) || strcasecmp((string)($d['name'] ?? ''), $q) === 0, ARRAY_FILTER_USE_BOTH);
                if (!$hit) $hit = array_filter($byMac, fn($d) => mb_stripos((string)($d['name'] ?? ''), $q) !== false);
                if (count($hit) !== 1) throw new \InvalidArgumentException("AP \"$q\" " . ($hit ? 'ตรงหลายตัว: ' . implode(', ', array_map(fn($d) => $d['name'] ?? $d['mac'], $hit)) : 'ไม่พบใน site'));
                $out[] = (string)array_key_first($hit);
            }
            return $out;
        };
        $cur = array_map(fn($m) => strtolower((string)$m), (array)($g['device_macs'] ?? []));
        $mem = $cur;
        if (trim((string)($a['set_aps'] ?? '')) !== '') $mem = $resolve((string)$a['set_aps']);
        $mem = array_values(array_unique(array_merge($mem, $resolve((string)($a['add_aps'] ?? '')))));
        $mem = array_values(array_diff($mem, $resolve((string)($a['remove_aps'] ?? ''))));
        $newName = trim((string)($a['rename'] ?? '')) ?: ($g['name'] ?? $name);
        $label = fn(array $ms) => array_map(fn($m) => $byMac[$m]['name'] ?? $m, $ms);
        $changes = []; $warn = [];
        if ($create) $changes[] = "สร้าง AP group \"$name\"";
        if ($newName !== ($g['name'] ?? $name) && !$create) $changes[] = "ชื่อ: {$g['name']} → $newName";
        if ($add = array_diff($mem, $cur)) $changes[] = 'เพิ่ม AP: ' . implode(', ', $label($add));
        if ($del = array_diff($cur, $mem)) $changes[] = 'เอา AP ออก: ' . implode(', ', $label($del));
        // SSID ที่ผูก
        $wlans = $this->ls($c, $ref, '/rest/wlanconf');
        $wl = function (string $list) use ($wlans): array {
            $o = [];
            foreach (array_filter(array_map('trim', explode(',', $list))) as $q) {
                $hit = array_values(array_filter($wlans, fn($w) => strcasecmp((string)($w['name'] ?? ''), $q) === 0));
                if (!$hit) throw new \InvalidArgumentException("ไม่พบ SSID \"$q\" — มี: " . implode(', ', array_column($wlans, 'name')));
                $o[] = $hit[0];
            }
            return $o;
        };
        $wplan = [];   // _id → [before, after]
        $gid = $g['_id'] ?? '__new__';
        foreach ($wl((string)($a['bind_ssids'] ?? '')) as $w) {
            if (($w['ap_group_mode'] ?? '') === 'all') { $warn[] = "SSID {$w['name']} ปล่อยทุก AP อยู่แล้ว (ap_group_mode=all) — ผูกแล้วจะเปลี่ยนเป็นเฉพาะ group ที่เลือก: " . "เดิมทุก AP → เฉพาะ $newName"; $ids = [$gid]; }
            else $ids = array_values(array_unique(array_merge((array)($w['ap_group_ids'] ?? []), [$gid])));
            if ($ids !== (array)($w['ap_group_ids'] ?? []) || ($w['ap_group_mode'] ?? '') === 'all') { $wplan[$w['_id']] = [$w, ['ap_group_ids' => $ids, 'ap_group_mode' => 'groups']]; $changes[] = "ผูก SSID {$w['name']} กับ group นี้"; }
        }
        foreach ($wl((string)($a['unbind_ssids'] ?? '')) as $w) {
            if (($w['ap_group_mode'] ?? '') === 'all') { $warn[] = "SSID {$w['name']} ใช้ทุก AP (ไม่ได้ผูกราย group) — ไม่ได้เปลี่ยน"; continue; }
            $base = $wplan[$w['_id']][1]['ap_group_ids'] ?? (array)($w['ap_group_ids'] ?? []);
            $ids = array_values(array_diff($base, [$gid]));
            if ($ids === array_values($base)) continue;
            if (!$ids) throw new \InvalidArgumentException("ถอด SSID {$w['name']} ออกแล้วจะไม่เหลือ group ไหนปล่อย — ปิด SSID ด้วย unifi_wlan_set enabled=false แทน");
            $wplan[$w['_id']] = [$w, ['ap_group_ids' => $ids, 'ap_group_mode' => 'groups']]; $changes[] = "ถอด SSID {$w['name']} ออกจาก group นี้";
        }
        // ผลกระทบ: AP ที่เอาออกจะไม่ปล่อย SSID ที่ผูกกับ group นี้ (ถ้าไม่มี group อื่นที่ผูก SSID เดียวกัน)
        if ($del && $g) {
            $other = self::groupsByAp(array_filter($groups, fn($x) => ($x['_id'] ?? '') !== $g['_id']));
            $gidOf = array_column($groups, '_id', 'name');
            $sta = $this->staByAp($c, $ref);
            foreach ($del as $m) {
                $lost = [];
                foreach ($wlans as $w) {
                    if (($w['ap_group_mode'] ?? '') === 'all' || !in_array($g['_id'], (array)($w['ap_group_ids'] ?? []), true)) continue;
                    $still = array_intersect(array_map(fn($n) => $gidOf[$n] ?? '', $other[str_replace(':', '', $m)] ?? []), (array)($w['ap_group_ids'] ?? []));
                    if (!$still) $lost[] = (string)$w['name'];
                }
                if (!$lost) continue;
                $n = 0; foreach ($sta[$m] ?? [] as $cl) foreach ($cl as $x) if (in_array((string)($x['essid'] ?? ''), $lost, true)) $n++;
                $warn[] = ($byMac[$m]['name'] ?? $m) . ' จะหยุดปล่อย SSID: ' . implode(', ', $lost) . ($n ? " (client ที่ต่ออยู่ $n เครื่องจะหลุด)" : '');
            }
        }
        if (!$changes) throw new \InvalidArgumentException('ไม่มีอะไรเปลี่ยน — ระบุ create, rename, set_aps, add_aps, remove_aps, bind_ssids หรือ unbind_ssids');
        $o = ['console' => $c, 'site' => $site, 'group' => $newName, 'changes' => $changes, 'members_after' => $label($mem)] + ($warn ? ['warnings' => $warn] : []);
        if (!$apply) return $o + ['note' => 'แผนเท่านั้น ยังไม่ได้เปลี่ยน · AP ที่ได้/เสีย SSID จะ provision ใหม่'];
        $base = '/v2/api/site/' . rawurlencode($ref) . '/apgroups';
        $items = [];
        if ($create) {
            $r = $this->legacy($c, 'POST', $base, ['name' => $newName, 'device_macs' => $mem]);
            $gid = (string)($r['_id'] ?? ($r['data'][0]['_id'] ?? ''));
            if ($gid === '') foreach ($this->apGroupRows($c, $ref) as $x) if ($x['name'] === $newName) $gid = (string)($x['_id'] ?? '');
            if ($gid === '') throw new \RuntimeException('สร้าง group แล้วแต่หา id ไม่เจอ — ตรวจด้วย unifi_ap_groups ก่อนผูก SSID');
            $items[] = ['kind' => 'apgroup', '_id' => $gid, 'name' => $newName, 'before' => null];
        } elseif ($newName !== $g['name'] || $mem !== $cur) {
            $this->legacy($c, 'PUT', "$base/" . rawurlencode((string)$g['_id']), array_merge($g, ['name' => $newName, 'device_macs' => $mem]));
            $items[] = ['kind' => 'apgroup', '_id' => (string)$g['_id'], 'name' => $newName, 'before' => ['name' => $g['name'], 'device_macs' => $cur]];
        }
        foreach ($wplan as $wid => [$w, $body]) {
            $body['ap_group_ids'] = array_map(fn($x) => $x === '__new__' ? $gid : $x, $body['ap_group_ids']);
            $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/wlanconf/' . rawurlencode((string)$wid), $body);
            $items[] = ['kind' => 'wlan', '_id' => (string)$wid, 'name' => $w['name'] ?? '', 'before' => ['ap_group_ids' => (array)($w['ap_group_ids'] ?? []), 'ap_group_mode' => $w['ap_group_mode'] ?? 'groups'], 'after' => $body];
        }
        return $o + ['result' => 'ok', 'change_id' => $this->recordChange('unifi_ap_group_set', $c, $ref, $site, $items, ['group' => $newName])];
    }

    // ------------------------------------------------------------ สถานะวิทยุจริงต่อ AP ต่อคลื่น
    private function radioStatus(array $a): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $wlans = $this->ls($c, $ref, '/rest/wlanconf');
        $rows = []; $flagged = 0;
        try { $offG = $this->wlanGroupInfo($c, $ref)[1]; } catch (\Throwable) { $offG = null; }
        foreach ($this->targetAps($c, $ref, $a, false) as $d) {
            $online = (int)($d['state'] ?? 0) === 1;
            $stats = []; foreach ((array)($d['radio_table_stats'] ?? []) as $s) $stats[(string)($s['radio'] ?? '')] = $s;
            $vaps = []; foreach ((array)($d['vap_table'] ?? []) as $v) $vaps[(string)($v['radio'] ?? '')][] = $v;
            $r = [];
            foreach ((array)($d['radio_table'] ?? []) as $cfg) {
                $rd = (string)($cfg['radio'] ?? ''); $b = self::bandKey($rd); $s = $stats[$rd] ?? []; $vs = $vaps[$rd] ?? [];
                $ov = self::bandState($d, $rd, $wlans, $offG);
                // ตัวนับทั้งหมดจาก vap_table (ที่เดียวกัน) — radio_table_stats.tx_packets เป็นคนละตัวนับ (หลักร้อย) ใช้หารกันแล้วได้ % เกิน 100
                [$txp, $txr, $rxp] = self::vapCounters($vs);
                $upV = array_values(array_filter($vs, fn($v) => ($v['up'] ?? true) !== false));
                $status = !$online ? 'offline' : ($ov === 'off' ? 'disabled' : ($s || $upV ? 'up' : 'down'));
                $set = $cfg['channel'] ?? 'auto';
                $flags = [];
                if ($status === 'up' && !$upV) $flags[] = 'วิทยุเปิดแต่ไม่มี VAP (ไม่ได้ปล่อย SSID)';
                if ($status === 'up' && $upV && $txp === 0) $flags[] = 'วิทยุเปิดแต่ tx_packets = 0';
                if ($status === 'up' && is_numeric($set) && (int)$set > 0 && isset($s['channel']) && (int)$s['channel'] !== (int)$set) $flags[] = "ช่องจริง {$s['channel']} ไม่ตรงกับที่ตั้ง $set (อาจเจอ DFS/radar หรือ mesh ตามตัวแม่)";
                if ($ov === 'partial') $flags[] = 'บาง SSID ถูกปิดบนคลื่นนี้ด้วย wlan_overrides';
                if ($flags) $flagged++;
                $r[$b] = array_filter(['status' => $status, 'channel_set' => $set, 'channel_now' => $s['channel'] ?? null, 'width_mhz' => isset($cfg['ht']) ? (int)$cfg['ht'] : null,
                    'tx_power_mode' => $cfg['tx_power_mode'] ?? null, 'tx_power_dbm' => $s['tx_power'] ?? null, 'clients' => $s['num_sta'] ?? array_sum(array_map(fn($v) => (int)($v['num_sta'] ?? 0), $vs)),
                    'util_total' => $s['cu_total'] ?? null, 'tx_packets' => $txp ?: null, 'rx_packets' => $rxp ?: null, 'tx_retries' => $txr ?: null, 'tx_retries_pct' => self::retryPct($txp, $txr),
                    'radio_stats_raw' => array_filter(['tx_packets' => $s['tx_packets'] ?? null, 'tx_retries' => $s['tx_retries'] ?? null], fn($v) => $v !== null) ?: null,
                    'vaps' => array_map(fn($v) => array_filter(['ssid' => $v['essid'] ?? '', 'bssid' => $v['bssid'] ?? '', 'up' => $v['up'] ?? null, 'clients' => $v['num_sta'] ?? null], fn($x) => $x !== null), $vs),
                    'flags' => $flags ?: null], fn($v) => $v !== null && $v !== '');
            }
            $rows[] = ['ap' => $d['name'] ?? $d['mac'], 'mac' => $d['mac'] ?? '', 'model' => self::modelName($d), 'online' => $online, 'radios' => $r];
        }
        return ['console' => $c, 'site' => $site, 'aps' => $rows, 'aps_flagged' => $flagged,
            'note' => 'tx/rx packets และ tx_retries รวมจาก vap_table (มุมของ AP: tx = AP ส่งไปหา client) เป็นตัวนับสะสมตั้งแต่ AP บูต · tx_retries_pct = retries ÷ (packets + retries) · radio_stats_raw = ค่าจาก radio_table_stats ซึ่งเป็นคนละตัวนับ (แสดงไว้เทียบเท่านั้น) · controller ไม่ส่งจำนวน beacon ผ่าน API นี้ · status disabled = ทุก SSID บนคลื่นถูกปิดด้วย wlan_overrides'];
    }

    /** [tx_packets, tx_retries, rx_packets] รวมทุก VAP ของคลื่นหนึ่ง */
    private static function vapCounters(array $vs): array
    {
        $sum = fn(string $k) => array_sum(array_map(fn($v) => (int)($v[$k] ?? 0), $vs));
        return [$sum('tx_packets'), $sum('tx_retries'), $sum('rx_packets')];
    }

    /** % การส่งซ้ำ: retries ÷ (ส่งสำเร็จ + ส่งซ้ำ) — ไม่เกิน 100 */
    private static function retryPct(int|float|null $packets, int|float|null $retries): ?float
    {
        $p = (float)$packets; $r = (float)$retries;
        return $p + $r > 0 && $r >= 0 ? round($r * 100 / ($p + $r), 1) : null;
    }

    // ------------------------------------------------------------ ผลกระทบถ้าปิดคลื่น
    private function bandImpact(array $a): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $band = (string)($a['band'] ?? '');
        if (!in_array($band, ['2g', '5g'], true)) throw new \InvalidArgumentException('band ต้องเป็น 2g หรือ 5g');
        $other = $band === '2g' ? '5g' : '2g';
        $hours = max(0, min(168, (int)($a['history_hours'] ?? 24)));
        $devs = $this->ls($c, $ref, '/stat/device');
        $apn = []; foreach ($devs as $d) $apn[strtolower((string)($d['mac'] ?? ''))] = (string)(($d['name'] ?? '') ?: $d['mac']);
        [$hist, $herr] = $this->bandHistory($c, $ref, $hours, $apn);
        $sta = $this->staByAp($c, $ref);
        $sel = $this->targetAps($c, $ref, $a);
        $selM = array_flip(array_map(fn($d) => strtolower((string)$d['mac']), $sel));
        // AP ของเราที่ AP เป้าหมายได้ยิน (ยังมีคลื่นนั้นอยู่) — ที่ที่ client น่าจะย้ายไป
        $own = $this->ownBssids($c);
        $heard = [];
        try {
            foreach ((array)($this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/stat/rogueap', ['within' => 24])['data'] ?? []) as $r) {
                $by = strtolower((string)($r['ap_mac'] ?? '')); $to = self::ownMatch((string)($r['bssid'] ?? ''), $own);
                if (!isset($selM[$by]) || !$to || $to['mac'] === $by || isset($selM[$to['mac']])) continue;
                $b = self::bandOf($r['radio'] ?? '', $r['channel'] ?? 0);
                if ($b !== $band) continue;
                $nm = $to['name'] . ($to['site_ref'] !== $ref ? " (site {$to['site']} — ใช้ได้เฉพาะ SSID ที่เหมือนกัน)" : '');
                $heard[$by][$nm] = max((int)($r['signal'] ?? -95), $heard[$by][$nm] ?? -200);
            }
        } catch (\Throwable) {}
        $rows = []; $tot = ['clients' => 0, 'can_move_to_other_band' => 0, 'unknown' => 0];
        foreach ($sel as $d) {
            $m = strtolower((string)$d['mac']); $radios = array_map(fn($r) => self::bandKey((string)($r['radio'] ?? '')), (array)($d['radio_table'] ?? []));
            $list = [];
            foreach ($sta[$m][$band] ?? [] as $x) {
                $cap = self::clientCaps($x, $hist[strtolower((string)($x['mac'] ?? ''))] ?? []);
                $can = $cap['supports_' . $other] ?? (in_array($other, $cap['bands_seen'], true) ? true : null);
                if ($band === '5g') $can = true;   // อุปกรณ์ 5 GHz ทุกเครื่องรองรับ 2.4 GHz (ยกเว้นบางรุ่นที่หายากมาก)
                $tot['clients']++; $can ? $tot['can_move_to_other_band']++ : $tot['unknown']++;
                $list[] = array_filter(['client' => self::staLabel($x), 'mac' => $x['mac'] ?? '', 'ssid' => $x['essid'] ?? '', 'signal_dbm' => $x['signal'] ?? null,
                    'wifi_gen' => $cap['wifi_gen'], "supports_$other" => $can, 'bands_seen' => $cap['bands_seen'], 'aps_seen' => $cap['aps_seen'] ?: null], fn($v) => $v !== null && $v !== []);
            }
            usort($list, fn($x, $y) => (int)isset($x["supports_$other"]) <=> (int)isset($y["supports_$other"]));   // ไม่รู้ก่อน
            if (isset($heard[$m])) arsort($heard[$m]);
            $row = ['ap' => $d['name'] ?? $m, 'model' => self::modelName($d), 'radios' => $radios, 'clients_on_band' => count($list)];
            if (!in_array($other, $radios, true)) $row['warning'] = "AP รุ่นนี้ไม่มีคลื่น $other — ปิด $band = ปิด WiFi ทั้งเครื่อง";
            if (!empty($heard[$m])) $row["nearby_own_aps_on_$band"] = array_slice(array_map(fn($s) => "$s dBm", $heard[$m]), 0, 5, true);
            $row['clients'] = $list;
            $rows[] = $row;
        }
        return ['console' => $c, 'site' => $site, 'band' => $band, 'history_hours' => $hours] + ($herr ? ['history_error' => $herr] : []) + ['summary' => $tot, 'aps' => $rows,
            'how_to_read' => "supports_$other true = เห็นเครื่องนี้บน $other จริง (ตอนนี้หรือในประวัติ) หรือเป็น 802.11ac · ไม่มีค่า = ไม่รู้ (อาจเป็นอุปกรณ์ 2.4 GHz อย่างเดียว เช่น IoT/เครื่องพิมพ์) · เพิ่ม history_hours เพื่อดูย้อนหลังนานขึ้น · nearby_own_aps = AP อื่นของเราที่ AP นี้ได้ยินบนคลื่นเดียวกัน (ที่ client น่าจะย้ายไป)"];
    }

    // ------------------------------------------------------------ BSSID ของเรา (ทุก site ของ console) + เดาจาก MAC ของ AP
    private array $ownCache = [];

    /** @return array{exact: array<string, array>, idx: array<string, list<array>>} */
    private function ownBssids(string $c, array $extra = []): array
    {
        if (!isset($this->ownCache[$c])) {
            $exact = []; $idx = [];
            foreach ($this->sites($c, []) as $s) {
                $ref = (string)($s['internalReference'] ?? 'default');
                try { $devs = $this->ls($c, $ref, '/stat/device'); } catch (\Throwable) { continue; }
                foreach ($devs as $d) {
                    if (($d['type'] ?? '') !== 'uap') continue;
                    $info = ['mac' => strtolower((string)$d['mac']), 'name' => (string)(($d['name'] ?? '') ?: $d['mac']), 'site' => (string)($s['name'] ?? $ref), 'site_ref' => $ref, 'system' => 'unifi'];
                    foreach ((array)($d['vap_table'] ?? []) as $v) if (!empty($v['bssid'])) $exact[strtolower((string)$v['bssid'])] = $info;
                    self::ownIndex($idx, $info);
                }
            }
            $this->ownCache[$c] = ['exact' => $exact, 'idx' => $idx];
        }
        $o = $this->ownCache[$c];
        foreach ($extra as $info) self::ownIndex($o['idx'], $info);
        return $o;
    }

    private static function ownIndex(array &$idx, array $info): void
    {
        $b = explode(':', strtolower(strtr((string)$info['mac'], '-', ':')));
        if (count($b) !== 6) return;
        $idx[implode(':', array_slice($b, 1, 4))][] = ['b0' => hexdec($b[0]), 'b5' => hexdec($b[5])] + $info;
    }

    /**
     * BSSID นี้เป็นของ AP เราไหม: ตรงกับ vap_table หรือ BSSID ที่ AP สร้างจาก MAC ตัวเอง
     * (octet 2–5 เท่ากัน และ octet แรกเหมือนเดิม/เป็น locally administered หรือ octet สุดท้ายต่างกันไม่เกิน 15)
     */
    private static function ownMatch(string $bssid, array $own): ?array
    {
        $bssid = strtolower(strtr($bssid, '-', ':'));
        if (isset($own['exact'][$bssid])) return $own['exact'][$bssid];
        $x = explode(':', $bssid);
        if (count($x) !== 6) return null;
        $x0 = hexdec($x[0]); $x5 = hexdec($x[5]);
        foreach ($own['idx'][implode(':', array_slice($x, 1, 4))] ?? [] as $c) {
            if (($x0 === $c['b0'] || ($x0 & 2)) && abs($x5 - $c['b5']) <= 15) return $c;
        }
        return null;
    }

    // ------------------------------------------------------------ snapshot ก่อน/หลังเปลี่ยน
    private function snapRead(string $c, string $ref, array $sel): array
    {
        $sta = $this->staByAp($c, $ref);
        $out = [];
        foreach ($sel as $d) {
            $m = strtolower((string)$d['mac']); $r = [];
            $vaps = []; foreach ((array)($d['vap_table'] ?? []) as $v) $vaps[self::bandKey((string)($v['radio'] ?? ''))][] = $v;
            foreach ((array)($d['radio_table_stats'] ?? []) as $s) {
                $b = self::bandKey((string)($s['radio'] ?? '')); $cl = $sta[$m][$b] ?? [];
                $sat = array_filter(array_map(fn($x) => $x['satisfaction'] ?? null, $cl), fn($v) => is_numeric($v) && $v >= 0);
                $sig = array_filter(array_map(fn($x) => $x['signal'] ?? null, $cl), 'is_numeric');
                $r[$b] = ['channel' => $s['channel'] ?? null, 'util_total' => $s['cu_total'] ?? null, 'util_self_tx' => $s['cu_self_tx'] ?? null, 'util_self_rx' => $s['cu_self_rx'] ?? null,
                    'clients' => count($cl), 'satisfaction_avg' => $sat ? round(array_sum($sat) / count($sat)) : null, 'signal_avg' => $sig ? round(array_sum($sig) / count($sig)) : null,
                    'tx_packets' => self::vapCounters($vaps[$b] ?? [])[0], 'tx_retries' => self::vapCounters($vaps[$b] ?? [])[1]];
            }
            $out[$m] = ['name' => (string)(($d['name'] ?? '') ?: $m), 'online' => (int)($d['state'] ?? 0) === 1, 'uptime' => (int)($d['uptime'] ?? 0), 'clients' => (int)($d['num_sta'] ?? 0),
                'satisfaction' => $d['satisfaction'] ?? null, 'radios' => $r];
        }
        return $out;
    }

    private function snapshot(array $a): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $sel = $this->targetAps($c, $ref, $a);
        $data = $this->snapRead($c, $ref, $sel);
        $id = $this->saveRec('unifi-snapshots', 'snap', ['console' => $c, 'site_ref' => $ref, 'site' => $site, 'label' => (string)($a['label'] ?? ''), 'macs' => array_keys($data), 'aps' => $data]);
        $bands = [];
        foreach ($data as $ap) foreach ($ap['radios'] as $b => $r) $bands[$b] = ($bands[$b] ?? 0) + $r['clients'];
        return ['console' => $c, 'site' => $site, 'snapshot_id' => $id, 'aps' => count($data), 'clients_per_band' => $bands,
            'next' => 'ทำการเปลี่ยนแปลง รอ 10–30 นาทีให้ client ย้ายเสร็จ แล้วเรียก unifi_change_compare snapshot_id=' . $id];
    }

    private function snapCompare(array $a): array
    {
        $s = $this->loadRec('unifi-snapshots', (string)($a['snapshot_id'] ?? ''));
        $c = (string)$s['console']; $ref = (string)$s['site_ref'];
        if (!isset($this->hosts[$c])) throw new \InvalidArgumentException("ไม่พบ console $c ของ snapshot นี้");
        $want = array_flip((array)$s['macs']);
        $sel = array_values(array_filter($this->ls($c, $ref, '/stat/device'), fn($d) => isset($want[strtolower((string)($d['mac'] ?? ''))])));
        $now = $this->snapRead($c, $ref, $sel);
        $num = fn($v) => is_numeric($v) ? $v + 0 : null;
        $rows = []; $tb = []; $ta = [];
        foreach ($s['aps'] as $m => $old) {
            $new = $now[$m] ?? null;
            $row = ['ap' => $old['name'], 'online' => $new ? ($old['online'] === $new['online'] ? $new['online'] : ($old['online'] ? 'online' : 'offline') . ' → ' . ($new['online'] ? 'online' : 'offline')) : 'ไม่พบแล้ว'];
            if ($new && $new['uptime'] < $old['uptime']) $row['rebooted'] = true;
            foreach (array_unique(array_merge(array_keys($old['radios']), array_keys($new['radios'] ?? []))) as $b) {
                $o = $old['radios'][$b] ?? []; $n = $new['radios'][$b] ?? [];
                $tb[$b] = ($tb[$b] ?? 0) + (int)($o['clients'] ?? 0); $ta[$b] = ($ta[$b] ?? 0) + (int)($n['clients'] ?? 0);
                $x = [];
                foreach (['clients', 'util_total', 'util_self_tx', 'satisfaction_avg', 'signal_avg', 'channel'] as $k) {
                    [$p, $q] = [$num($o[$k] ?? null), $num($n[$k] ?? null)];
                    if ($p === null && $q === null) continue;
                    $x[$k] = ($p ?? '-') . ' → ' . ($q ?? '-');
                }
                // retries ช่วงระหว่าง snapshot (ตัวนับสะสม — ถ้า AP รีบูตจะคำนวณไม่ได้)
                $dp = $num($n['tx_packets'] ?? null) - $num($o['tx_packets'] ?? null); $dr = $num($n['tx_retries'] ?? null) - $num($o['tx_retries'] ?? null);
                if (isset($o['tx_packets'], $n['tx_packets']) && $dp > 0 && $dr >= 0) $x['tx_retries_pct_between'] = self::retryPct($dp, $dr);
                if (!$n) $x['status'] = 'ไม่มีคลื่นนี้แล้ว (ปิด/ไม่ได้รายงาน)';
                $row[$b] = $x;
            }
            $rows[] = $row;
        }
        return ['console' => $c, 'site' => $s['site'], 'snapshot' => $s['id'], 'taken' => $s['time'], 'now' => date('Y-m-d H:i:s'), 'label' => $s['label'] ?: null,
            'clients_per_band' => array_map(fn($b) => ($tb[$b] ?? 0) . ' → ' . ($ta[$b] ?? 0), array_combine(array_keys($tb + $ta), array_keys($tb + $ta))),
            'clients_total' => array_sum($tb) . ' → ' . array_sum($ta), 'aps' => $rows,
            'how_to_read' => 'clients รวมลดมาก = client บางเครื่องไม่ได้ย้ายไปคลื่น/AP อื่น (อาจรองรับคลื่นเดียว) · satisfaction -1/ไม่มีค่า = ไม่มีข้อมูล · tx_retries_pct_between คิดจากตัวนับช่วงระหว่าง snapshot'];
    }

    // ------------------------------------------------------------ ย้อนการเปลี่ยนแปลง
    private function revertApply(array $a, bool $apply): array
    {
        $rec = $this->loadRec('unifi-changes', (string)($a['change_id'] ?? ''));
        $c = (string)$rec['console']; $ref = (string)$rec['site_ref'];
        if (!isset($this->hosts[$c])) throw new \InvalidArgumentException("ไม่พบ console $c ของการเปลี่ยนแปลงนี้");
        if (!empty($rec['reverted'])) throw new \InvalidArgumentException("change นี้ถูกย้อนไปแล้วเมื่อ {$rec['reverted']}");
        $devs = array_column($this->ls($c, $ref, '/stat/device'), null, '_id');
        $wl = array_column($this->ls($c, $ref, '/rest/wlanconf'), null, '_id');
        $grp = array_column($this->apGroupRows($c, $ref), null, '_id');
        $plan = []; $done = [];
        foreach (array_reverse((array)$rec['items']) as $it) {
            $id = (string)$it['_id'];
            if ($it['kind'] === 'device' && isset($devs[$id])) { try { $x = $this->devConfig($c, $ref, $id, (string)($devs[$id]['mac'] ?? '')); unset($x['_source']); $devs[$id] = $x + $devs[$id]; } catch (\Throwable) {} }
            $cur = match ($it['kind']) { 'device' => $devs[$id] ?? null, 'wlan' => $wl[$id] ?? null, 'apgroup' => $grp[$id] ?? null, default => null };
            $what = "{$it['kind']} " . ($it['name'] ?? $id);
            if ($cur === null) { $plan[] = "$what: ไม่พบแล้ว — ข้าม"; continue; }
            $drift = false;
            foreach ((array)($it['after'] ?? []) as $k => $v) if (json_encode($cur[$k] ?? null) !== json_encode($v)) $drift = true;
            $line = $it['before'] === null ? "$what: ลบ (สร้างโดย change นี้)" : "$what: คืนค่า " . implode(', ', array_keys((array)$it['before']));
            if ($drift) $line .= ' ⚠ ค่าปัจจุบันถูกแก้ต่อหลัง change นี้ — การย้อนจะทับค่านั้น';
            $plan[] = $line;
            if (!$apply) continue;
            try {
                if ($it['kind'] === 'device') $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/device/' . rawurlencode($id), (array)$it['before']);
                elseif ($it['kind'] === 'wlan') $this->legacy($c, 'PUT', '/api/s/' . rawurlencode($ref) . '/rest/wlanconf/' . rawurlencode($id), (array)$it['before']);
                elseif ($it['before'] === null) $this->legacy($c, 'DELETE', '/v2/api/site/' . rawurlencode($ref) . '/apgroups/' . rawurlencode($id));
                else $this->legacy($c, 'PUT', '/v2/api/site/' . rawurlencode($ref) . '/apgroups/' . rawurlencode($id), array_merge($cur, (array)$it['before']));
                $done[] = "$what: ok";
            } catch (\Throwable $e) { $done[] = "$what: error " . mb_substr($e->getMessage(), 0, 150); }
        }
        $o = ['console' => $c, 'site' => $rec['site'], 'change_id' => $rec['id'], 'tool' => $rec['tool'], 'changed_at' => $rec['time'], 'plan' => $plan];
        if (!$apply) return $o + ['note' => 'แผนเท่านั้น ยังไม่ได้ย้อน'];
        $rec['reverted'] = date('Y-m-d H:i:s');
        @file_put_contents($this->c->root . '/logs/unifi-changes/' . $rec['id'] . '.json', json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $o + ['result' => $done];
    }

    private function changeList(array $a): array
    {
        $dir = $this->c->root . '/logs/unifi-changes';
        $files = is_dir($dir) ? glob("$dir/chg*.json") : [];
        rsort($files);
        $out = [];
        foreach (array_slice($files, 0, max(1, min(100, (int)($a['limit'] ?? 20)))) as $f) {
            $r = (array)json_decode((string)file_get_contents($f), true);
            if (!empty($a['site']) && strcasecmp((string)($r['site'] ?? ''), (string)$a['site']) !== 0) continue;
            $out[] = array_filter(['change_id' => $r['id'] ?? basename($f, '.json'), 'time' => $r['time'] ?? null, 'tool' => $r['tool'] ?? null, 'site' => $r['site'] ?? null,
                'items' => implode(', ', array_map(fn($i) => ($i['name'] ?? $i['_id']), (array)($r['items'] ?? []))), 'reverted' => $r['reverted'] ?? null]);
        }
        return ['changes' => $out];
    }

    /** [console, site_ref] จากชื่อ console/site */
    public function siteRefOf(string $console, string $site): array
    {
        $c = $this->pick(['console' => $console]);
        return [$c, $this->siteRef($c, ['site' => $site])[0]];
    }

    /** ข้อมูลผัง AP ของ site ตามชื่อ (ใช้ใน wifi_rf_overview) → [console, site_ref, ชื่อ site, apLayoutInfo] */
    public function layoutBySiteName(string $console, string $site, array $extraAps = []): array
    {
        $c = $this->pick(['console' => $console]); [$ref, $name] = $this->siteRef($c, ['site' => $site]);
        return [$c, $ref, $name, $this->apLayoutInfo($c, $ref, $extraAps)];
    }

    // ------------------------------------------------------------ ค่าตั้งดิบของอุปกรณ์ + diff (ใช้หา payload ที่ controller รุ่นนี้ใช้จริง)
    private static function flat(mixed $v, string $p = '', array &$o = []): array
    {
        if (is_array($v) && $v !== []) {
            // list ของวิทยุ/override: ใช้ radio/wlan_id เป็นชื่อ แทนลำดับ (ลำดับเปลี่ยนได้)
            foreach ($v as $k => $x) {
                $key = is_int($k) && is_array($x) ? (isset($x['radio']) ? 'radio=' . $x['radio'] . (isset($x['wlan_id']) ? ',wlan=' . $x['wlan_id'] : '') : (isset($x['port_idx']) ? 'port=' . $x['port_idx'] : $k)) : $k;
                self::flat($x, $p === '' ? (string)$key : "$p.$key", $o);
            }
        } else $o[$p] = $v;
        return $o;
    }

    private function deviceConfig(array $a): array
    {
        $c = $this->pick($a); [$ref, $d] = $this->legacyDevice($c, $a);
        $cfg = $this->devConfig($c, $ref, (string)$d['_id'], (string)$d['mac']);
        $src = $cfg['_source'] ?? ''; unset($cfg['_source']);
        $cfg = self::noSecret($cfg);
        $stat = self::noSecret($d);
        $file = $this->store('unifi-devcfg') . '/' . str_replace(':', '', strtolower((string)$d['mac'])) . '.json';
        $o = ['console' => $c, 'device' => $d['name'] ?? $d['mac'], 'mac' => $d['mac'], 'config_source' => $src];
        if (!empty($a['compare'])) {
            if (!is_file($file)) throw new \InvalidArgumentException('ยังไม่ได้บันทึกค่าของอุปกรณ์นี้ — เรียกด้วย save=true ก่อน');
            $old = (array)json_decode((string)file_get_contents($file), true);
            $diff = [];
            foreach (['config' => [$old['config'] ?? [], $cfg], 'stat' => [$old['stat'] ?? [], $stat]] as $src => [$x, $y]) {
                $fx = self::flat($x); $fy = self::flat($y);
                foreach (array_unique(array_merge(array_keys($fx), array_keys($fy))) as $k) {
                    if (preg_match('/(^|\.)(uptime|last_seen|_uptime|bytes|packets|retries|num_sta|satisfaction|cu_|.*-r$|stat|system-stats|sys_stats|temperatures|time|next_|rx_|tx_(?!power)|uplink\.(?!type))/', $k)) continue;
                    if (json_encode($fx[$k] ?? null) !== json_encode($fy[$k] ?? null)) $diff[$src][] = "$k: " . json_encode($fx[$k] ?? null, JSON_UNESCAPED_UNICODE) . ' → ' . json_encode($fy[$k] ?? null, JSON_UNESCAPED_UNICODE);
                }
            }
            return $o + ['saved_at' => $old['time'] ?? null, 'diff' => $diff ?: '(ไม่มีค่าตั้งที่เปลี่ยน)',
                'note' => 'config = rest/device (ค่าที่ตั้ง), stat = stat/device (สถานะ) · ตัวนับ/สถิติถูกตัดออก · ส่งผลนี้ให้ผู้พัฒนาเพื่อให้ unifi_radio_enable ใช้ payload เดียวกับหน้าเว็บ'];
        }
        if (!empty($a['save'])) file_put_contents($file, json_encode(['time' => date('Y-m-d H:i:s'), 'config' => $cfg, 'stat' => $stat], JSON_UNESCAPED_UNICODE));
        $keys = fn(array $r) => array_filter($r, fn($k) => (bool)preg_match('/radio|wlan|vap|band|mesh|power|override|disabled/i', (string)$k), ARRAY_FILTER_USE_KEY);
        return $o + ['config' => $keys($cfg), 'config_keys' => array_keys($cfg)] + (!empty($a['save']) ? ['saved' => true, 'next' => 'เปลี่ยนค่าในหน้าเว็บ UniFi (เช่น ปิด 2.4 GHz ของ AP นี้) แล้วเรียกซ้ำด้วย compare=true'] : []);
    }

    // ------------------------------------------------------------ tools
    private function radioTools(array $one): array
    {
        $site = ['site' => ['string', 'ชื่อ site', true]];
        $sel = ['ap_group' => ['string', 'ชื่อ AP group', false], 'name_contains' => ['string', 'ส่วนของชื่อ AP', false], 'macs' => ['string', 'MAC คั่นด้วย ,', false]];
        $untested = ' (ยังไม่ได้ทดสอบกับ controller จริง)';
        return [
            ['name' => 'unifi_radio_enable', 'write' => true,
             'description' => 'เปิด/ปิดวิทยุของ AP UniFi ทีละคลื่น (radio_2g_enabled / radio_5g_enabled) เลือก AP ด้วย macs / name_contains / ap_group หรือ all=true — ปิดด้วย wlan_overrides (ทุก SSID บนคลื่นนั้น enabled=false) · แผนบอก จาก → เป็น ต่อ AP, เตือนเมื่อยังมี client บนคลื่นที่จะปิด (จำนวน + รายชื่อ), รุ่นคลื่นเดียว (เช่น U2Lv2) หรือทุกคลื่นถูกปิด = ปิดทั้งเครื่อง (ต้องส่ง allow_all_radios_off=true) และไม่ยอมปิด 5 GHz ของ AP ที่เกี่ยวกับ mesh · วิธี: wlan_overrides ของ AP หรือ (controller ที่ไม่มี wlan_overrides) ผูกคลื่นกับ WLAN group ว่าง "MCP radio off" ผ่าน wlangroup_id_ng/na (สร้าง group ให้ครั้งแรก) · อ่านค่ากลับจาก rest/device — ถ้า controller ไม่เก็บค่าจะคืนค่าเดิมและตอบ error (ไม่บันทึก change) แล้วให้ใช้ unifi_device_config หา payload ที่ controller รุ่นนี้ใช้ · คืน change_id เฉพาะ AP ที่สำเร็จ ใช้ย้อนด้วย unifi_change_revert · แนะนำ unifi_change_snapshot ก่อน' . $untested,
             'params' => $one + $site + $sel + ['all' => ['boolean', 'true = ทุก AP ใน site', false],
                 'radio_2g_enabled' => ['boolean', 'false = ปิด 2.4 GHz, true = เปิด', false], 'radio_5g_enabled' => ['boolean', 'false = ปิด 5 GHz, true = เปิด', false],
                 'allow_all_radios_off' => ['boolean', 'ยอมให้ AP ที่ไม่เหลือคลื่นไหนเปิดอยู่ (ปิดทั้งเครื่อง) ค่าเริ่มต้น false', false]],
             'preview' => fn($a) => $this->radioEnableApply($a, false), 'fn' => fn($a) => $this->radioEnableApply($a, true)],
            ['name' => 'unifi_device_config', 'write' => false,
             'description' => 'ค่าตั้งดิบของอุปกรณ์ UniFi จาก rest/device (radio_table, wlan_overrides และ field ที่เกี่ยวกับวิทยุ/WLAN — ซ่อนรหัสผ่าน) · save=true เก็บค่าไว้ แล้วเปลี่ยนค่าในหน้าเว็บ UniFi แล้วเรียกด้วย compare=true จะเห็น field ที่เปลี่ยน (ใช้หา payload ที่ controller รุ่นนี้ใช้จริง เช่น การปิดคลื่นราย AP) — อ่านอย่างเดียว ไม่แก้ controller',
             'params' => $one + $site + ['mac' => ['string', 'MAC ของ AP', true], 'save' => ['boolean', 'เก็บค่าปัจจุบันไว้เทียบ', false], 'compare' => ['boolean', 'เทียบกับค่าที่เก็บไว้', false]],
             'fn' => fn($a) => $this->deviceConfig($a)],
            ['name' => 'unifi_ap_groups', 'write' => false,
             'description' => 'AP group ของ site UniFi: AP สมาชิกแต่ละ group (ชื่อ, ออฟไลน์), SSID ที่ผูกกับ group และ AP ที่ไม่อยู่ใน group ไหน — ถ้าอ่านไม่ได้จะบอกสาเหตุ (ไม่คืนค่าว่างเงียบ ๆ)' . $untested,
             'params' => $one + $site, 'fn' => fn($a) => $this->apGroupsView($a)],
            ['name' => 'unifi_ap_group_set', 'write' => true,
             'description' => 'สร้าง/แก้ AP group ของ UniFi: create=true สร้างใหม่, rename, set_aps (แทนสมาชิกทั้งหมด), add_aps / remove_aps (ชื่อหรือ MAC คั่นด้วย ,), bind_ssids / unbind_ssids (ผูก/ถอด SSID กับ group) · แผนเตือน AP ที่จะหยุดปล่อย SSID และจำนวน client ที่จะหลุด · ไม่ยอมถอด SSID จน SSID ไม่เหลือ group · คืน change_id ใช้ย้อนด้วย unifi_change_revert' . $untested,
             'params' => $one + $site + ['group' => ['string', 'ชื่อ AP group', true], 'create' => ['boolean', 'true = สร้าง group ใหม่', false], 'rename' => ['string', 'ชื่อใหม่', false],
                 'set_aps' => ['string', 'สมาชิกทั้งหมด (ชื่อ/MAC คั่นด้วย ,)', false], 'add_aps' => ['string', 'AP ที่จะเพิ่ม', false], 'remove_aps' => ['string', 'AP ที่จะเอาออก', false],
                 'bind_ssids' => ['string', 'SSID ที่จะผูกกับ group นี้ (คั่นด้วย ,)', false], 'unbind_ssids' => ['string', 'SSID ที่จะถอดออกจาก group นี้', false]],
             'preview' => fn($a) => $this->apGroupSetApply($a, false), 'fn' => fn($a) => $this->apGroupSetApply($a, true)],
            ['name' => 'unifi_ap_radio_status', 'write' => false,
             'description' => 'สถานะวิทยุจริงต่อ AP ต่อคลื่น: up/down/disabled/offline, ช่องจริงเทียบช่องที่ตั้ง, tx power จริง (dBm), VAP ที่ปล่อยจริง (SSID + BSSID), จำนวน client, tx/rx packets และ tx retries จาก vap_table (tx retries % = retries ÷ (packets + retries) ไม่เกิน 100), util — ตั้งธงเมื่อวิทยุเปิดแต่ไม่มี VAP หรือ tx_packets = 0 หรือช่องไม่ตรง · ใช้ตรวจ AP ที่มี client 5 GHz = 0' . $untested,
             'params' => $one + $site + $sel, 'fn' => fn($a) => $this->radioStatus($a)],
            ['name' => 'unifi_band_disable_impact', 'write' => false,
             'description' => 'ประเมินก่อนปิดคลื่น (band = 2g/5g) บน AP ที่เลือก: client ที่อยู่บนคลื่นนั้น, รองรับอีกคลื่นไหม (เห็นจริงตอนนี้/ในประวัติ history_hours จาก stat/event หรือ v2 system-log ของ controller รุ่นใหม่), รุ่น WiFi, AP อื่นของเราที่ได้ยินบนคลื่นเดียวกัน (ที่ client น่าจะย้ายไป), เตือน AP คลื่นเดียว — อ่านอย่างเดียว ใช้ก่อน unifi_radio_enable' . $untested,
             'params' => $one + $site + $sel + ['all' => ['boolean', 'true = ทุก AP ใน site', false], 'band' => ['string', '2g หรือ 5g (คลื่นที่จะปิด)', true],
                 'history_hours' => ['integer', 'ดูประวัติคลื่นที่ client เคยต่อย้อนหลังกี่ชั่วโมง (ค่าเริ่มต้น 24, สูงสุด 168, 0 = ไม่ดู)', false]],
             'fn' => fn($a) => $this->bandImpact($a)],
            ['name' => 'unifi_change_snapshot', 'write' => false,
             'description' => 'เก็บค่าก่อนเปลี่ยนแปลงของ AP ที่เลือก (ต่อคลื่น: util total/self tx/rx, client, satisfaction เฉลี่ย, สัญญาณเฉลี่ย, tx packets/retries) ไว้ใน logs/ → snapshot_id สำหรับ unifi_change_compare · ไม่แก้ไขอะไรบน controller' . $untested,
             'params' => $one + $site + $sel + ['all' => ['boolean', 'true = ทุก AP ใน site', false], 'label' => ['string', 'คำอธิบาย เช่น "ก่อนปิด 2.4 GHz"', false]],
             'fn' => fn($a) => $this->snapshot($a)],
            ['name' => 'unifi_change_compare', 'write' => false,
             'description' => 'เทียบค่าปัจจุบันกับ snapshot (จาก unifi_change_snapshot): client ต่อคลื่นก่อน → หลัง, util, satisfaction, สัญญาณ, tx retries % ช่วงระหว่าง snapshot, AP ที่รีบูต/หลุด — ใช้ยืนยันผลหลังปิดคลื่น/เปลี่ยนช่อง' . $untested,
             'params' => ['snapshot_id' => ['string', 'snapshot_id', true]], 'fn' => fn($a) => $this->snapCompare($a)],
            ['name' => 'unifi_changes', 'write' => false, 'description' => 'รายการการเปลี่ยนแปลงวิทยุ/WLAN/AP group ที่บันทึกไว้ (change_id) ใหม่สุดก่อน — ใช้กับ unifi_change_revert',
             'params' => ['site' => ['string', 'กรองตาม site', false], 'limit' => ['integer', 'จำนวน (ค่าเริ่มต้น 20)', false]], 'fn' => fn($a) => $this->changeList($a)],
            ['name' => 'unifi_change_revert', 'write' => true,
             'description' => 'ย้อนการเปลี่ยนแปลงที่ทำด้วย unifi_radio_enable / unifi_radio_set / unifi_wlan_set / unifi_ap_group_set ด้วย change_id — คืนค่าเดิมของฟิลด์ที่ถูกแก้, ลบ group ที่ถูกสร้าง · แผนเตือนถ้าค่าถูกแก้ต่อหลัง change นั้น' . $untested,
             'params' => ['change_id' => ['string', 'change_id จากผลของ tool ที่แก้ไข หรือ unifi_changes', true]],
             'preview' => fn($a) => $this->revertApply($a, false), 'fn' => fn($a) => $this->revertApply($a, true)],
        ];
    }
}
