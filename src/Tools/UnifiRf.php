<?php
namespace Mcp\Tools;

/**
 * RF scan ของ AP UniFi — ใช้ใน class Unifi
 * ผลสแกน (spectrum_table) อยู่คนละที่ตามรุ่น controller: data[].scans[], data[].radio_table[], scan_radio_table[] หรือชั้นบนสุด
 * และ AP บางรุ่นไม่ส่งผลเลย จึงมี "AP ข้างเคียงที่ได้ยิน" (stat/rogueap) เป็นข้อมูลสำรองเสมอ
 */
trait UnifiRf
{
    /** ช่องที่แนะนำได้ (5 GHz ไม่รวม DFS เพราะเจอเรดาร์แล้ว AP ต้องย้ายช่องเอง) */
    private const RF_CH = ['2g' => [1, 6, 11], '5g' => [36, 40, 44, 48, 149, 153, 157, 161]];

    /** คลื่นจากค่า radio ของ controller — บางแถวไม่ส่ง radio มา จึงเดาจากเลขช่อง */
    private static function bandOf(mixed $radio, mixed $channel): string
    {
        $b = array_search((string)$radio, self::BAND, true);
        if ($b !== false) return $b;
        return (int)$channel > 14 ? '5g' : ((int)$channel > 0 ? '2g' : '');
    }

    /** หา spectrum_table ทุกตัวในข้อมูล ไม่ว่าซ้อนอยู่ชั้นไหน → [['radio' => …, 'time' => …, 'table' => […]], …] */
    private static function spectrumTables(array $x, string $radio = '', int $depth = 0): array
    {
        $radio = (string)($x['radio'] ?? $radio);
        $out = [];
        if (!empty($x['spectrum_table']) && is_array($x['spectrum_table'])) {
            $out[] = ['radio' => $radio, 'time' => (int)($x['spectrum_table_time'] ?? 0), 'table' => $x['spectrum_table']];
        }
        if ($depth < 4) foreach ($x as $k => $v) {
            if ($k !== 'spectrum_table' && is_array($v)) array_push($out, ...self::spectrumTables($v, $radio, $depth + 1));
        }
        return $out;
    }

    /** กำลังสแกนอยู่ไหม (null = controller ไม่บอก) */
    private static function spectrumBusy(array $x): ?bool
    {
        $found = null;
        array_walk_recursive($x, function ($v, $k) use (&$found) { if ($k === 'spectrum_scanning') $found = $found || (bool)$v; });
        return $found;
    }

    /** โครงสร้างของคำตอบ (ชื่อ field + จำนวนแถว ไม่มีค่า) — ใช้หาสาเหตุเมื่อผลว่าง */
    private static function shape(array $x, int $depth = 0): array
    {
        $o = [];
        foreach ($x as $k => $v) {
            if (is_int($k)) { if ($k === 0 && is_array($v)) $o['[0]'] = self::shape($v, $depth + 1); continue; }
            $o[$k] = !is_array($v) ? get_debug_type($v) : ($v === [] ? '[]' : ($depth < 3 ? self::shape($v, $depth + 1) : 'array(' . count($v) . ')'));
        }
        return $o;
    }

    /**
     * แปลงผลดิบเป็น [แถวต่อช่อง, เวลาที่สแกน]
     * @param array $raw data ของ stat/spectrum-scan (และ/หรืออุปกรณ์จาก stat/device)
     */
    private static function spectrumRows(array $raw): array
    {
        $rows = []; $time = 0;
        foreach (self::spectrumTables($raw) as $t) {
            if ($t['time'] > 1e9) $time = max($time, $t['time'] > 1e11 ? intdiv($t['time'], 1000) : $t['time']);
            foreach ($t['table'] as $e) {
                if (!is_array($e) || !isset($e['channel'])) continue;
                $r = ['band' => self::bandOf($e['radio'] ?? $t['radio'], $e['channel']), 'channel' => (int)$e['channel'], 'width' => (int)($e['width'] ?? 20)];
                foreach (['utilization', 'interference', 'other_bss_count', 'interference_type'] as $k) if (isset($e[$k]) && $e[$k] !== '' && $e[$k] !== []) $r[$k] = $e[$k];
                $rows["{$r['band']}/{$r['width']}/{$r['channel']}"] ??= $r;
            }
        }
        $rows = array_values($rows);
        usort($rows, fn($x, $y) => [$x['band'], $x['width'], $x['channel']] <=> [$y['band'], $y['width'], $y['channel']]);
        return [$rows, $time ? date('Y-m-d H:i', $time) : null];
    }

    /** อ่านผลสแกนของ AP หนึ่งตัว: endpoint เฉพาะก่อน ไม่มีค่อยใช้ที่ติดมากับ stat/device */
    private function spectrum(string $c, string $ref, array $d): array
    {
        $err = null; $raw = [];
        try { $raw = $this->ls($c, $ref, '/stat/spectrum-scan/' . strtolower((string)$d['mac'])); }
        catch (\Throwable $e) { $err = mb_substr($e->getMessage(), 0, 150); }
        [$rows, $at] = self::spectrumRows($raw);
        $src = 'stat/spectrum-scan';
        if (!$rows) { [$rows, $at] = self::spectrumRows([$d]); $src = 'stat/device'; }
        return ['scanning' => self::spectrumBusy($raw) ?? self::spectrumBusy($d), 'rows' => $rows, 'at' => $at, 'source' => $rows ? $src : null, 'raw' => $raw, 'error' => $err];
    }

    private function rfScanResults(array $a): array
    {
        $c = $this->pick($a); [$ref, $d] = $this->legacyDevice($c, $a);
        $s = $this->spectrum($c, $ref, $d);
        $o = ['console' => $c, 'ap' => $d['name'] ?? $d['mac'], 'model' => self::modelName($d), 'scanning' => $s['scanning'], 'scanned_at' => $s['at'], 'source' => $s['source'], 'channels' => $s['rows']];
        if (!$s['rows']) {
            $o['note'] = $s['scanning'] ? 'กำลังสแกนอยู่ รอ 2–5 นาทีแล้วเรียกใหม่'
                : 'controller ไม่มีผลสแกนของ AP นี้ (ยังไม่เคยสแกน หรือรุ่น/firmware นี้ไม่ส่งผลออกมา) — ใช้ unifi_rf_environment ซึ่งวิเคราะห์จาก AP ข้างเคียงที่ได้ยินแทนได้';
            $o['raw_shape'] = self::shape($s['raw']);
            if ($s['error']) $o['error'] = $s['error'];
        }
        return $o;
    }

    /** คะแนนความแออัดของช่อง ch (ความกว้าง w) จากรายการ [ช่อง, น้ำหนัก] — 2.4 GHz ช่องติดกันทับกัน, 5 GHz นับทั้งบล็อก */
    private static function chScore(string $band, int $ch, int $w, array $heard): float
    {
        $block = $band === '5g' ? self::chBlock($ch, $w) : [];
        $sum = 0.0;
        foreach ($heard as [$n, $weight]) {
            if ($band === '2g') $sum += $weight * max(0, 1 - abs($n - $ch) / 5);
            elseif (in_array($n, $block, true)) $sum += $weight;
        }
        return $sum;
    }

    /** ช่องย่อย 20 MHz ในบล็อกที่ช่อง primary ch ใช้จริง */
    public static function chBlock(int $ch, int $w): array
    {
        $n = max(1, intdiv($w, 20));
        $base = $ch >= 149 ? 149 : 36;
        $start = $base + intdiv(intdiv($ch - $base, 4), $n) * $n * 4;
        return array_map(fn($i) => $start + 4 * $i, range(0, $n - 1));
    }

    /** ภาพรวมคลื่นทั้ง site + ช่องที่แนะนำต่อ AP (อ่านอย่างเดียว ไม่สั่งสแกน) */
    private function rfEnvironment(array $a): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $want = (string)($a['band'] ?? '');
        if (!in_array($want, ['', '2g', '5g'], true)) throw new \InvalidArgumentException('band: 2g หรือ 5g');
        $bands = $want === '' ? ['2g', '5g'] : [$want];
        $hours = max(1, min(720, (int)($a['hours'] ?? 24)));
        $mac = fn($m) => strtolower((string)$m);

        $sel = array_values(array_filter($this->targetAps($c, $ref, $a, false), fn($d) => (int)($d['state'] ?? 0) === 1));
        if (!$sel) throw new \InvalidArgumentException('ไม่มี AP ออนไลน์ตามเงื่อนไข');
        $own = []; $now = []; $apName = [];   // bssid → MAC ของ AP เรา · MAC → คลื่น → ช่องปัจจุบัน
        $ownAll = $this->ownBssids($c);      // ทุก site + BSSID ที่สร้างจาก MAC ของ AP (ไม่อยู่ใน vap_table)
        foreach ($this->ls($c, $ref, '/stat/device') as $d) {
            if (($d['type'] ?? '') !== 'uap') continue;
            $apName[$mac($d['mac'])] = (string)(($d['name'] ?? '') ?: $d['mac']);
            foreach ((array)($d['vap_table'] ?? []) as $v) $own[$mac($v['bssid'] ?? '')] = $mac($d['mac']);
            foreach ((array)($d['radio_table_stats'] ?? []) as $r) $now[$mac($d['mac'])][self::bandOf($r['radio'] ?? '', $r['channel'] ?? 0)] = $r;
        }

        $ext = []; $peer = []; $perCh = []; $seen = [];
        foreach ((array)($this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/stat/rogueap', ['within' => $hours])['data'] ?? []) as $r) {
            $b = self::bandOf($r['radio'] ?? '', $r['channel'] ?? 0); $ch = (int)($r['channel'] ?? 0); $sig = (int)($r['signal'] ?? -95);
            if (!in_array($b, $bands, true) || !$ch) continue;
            $by = $mac($r['ap_mac'] ?? ''); $bssid = $mac($r['bssid'] ?? '');
            $label = '';
            if (!isset($own[$bssid]) && ($om = self::ownMatch($bssid, $ownAll))) {
                if ($om['site_ref'] === $ref && isset($apName[$om['mac']])) $own[$bssid] = $om['mac'];
                else $label = "AP ของเรา: {$om['name']} (site {$om['site']})";
            }
            if (isset($own[$bssid])) { if ($own[$bssid] !== $by) $peer[$by][$b][$own[$bssid]] = max($sig, $peer[$by][$b][$own[$bssid]] ?? -200); continue; }
            $old = $ext[$by][$b][$bssid] ?? null;   // AP เดียวกันอาจมีหลายแถว → เก็บที่แรงสุด
            if (!$old || $sig > $old['signal']) $ext[$by][$b][$bssid] = ['ch' => $ch, 'signal' => $sig, 'ssid' => $label !== '' ? $label . ' ' . (string)($r['essid'] ?? '') : (string)($r['essid'] ?? '')];
            if (!isset($seen["$b$bssid"])) { $seen["$b$bssid"] = true; $perCh[$b][$ch] = ($perCh[$b][$ch] ?? 0) + 1; }
        }
        // แรงกว่า -55 dBm = 1, อ่อนกว่า -90 = แทบไม่มีผล
        $weight = fn(int $s) => max(0.02, min(1, ($s + 90) / 35));

        usort($sel, fn($x, $y) => (int)($y['num_sta'] ?? 0) <=> (int)($x['num_sta'] ?? 0));   // ตัวที่คนใช้เยอะได้เลือกช่องก่อน
        $plan = []; $rows = []; $withScan = 0; $changes = 0;
        foreach ($now as $m => $rs) foreach ($rs as $b => $r) $plan[$m][$b] = (int)($r['channel'] ?? 0);
        foreach ($sel as $d) {
            $m = $mac($d['mac']); $sp = $this->spectrum($c, $ref, $d);
            if ($sp['rows']) $withScan++;
            $row = ['ap' => $d['name'] ?? $d['mac'], 'mac' => $d['mac'], 'clients' => (int)($d['num_sta'] ?? 0)];
            if ($sp['at']) $row['scanned_at'] = $sp['at'];
            foreach ($bands as $b) {
                $cfg = null;
                foreach ((array)($d['radio_table'] ?? []) as $x) if (self::bandOf($x['radio'] ?? '', 0) === $b) $cfg = $x;
                if (!$cfg) continue;
                $w = max(20, (int)($cfg['ht'] ?? 20)); $st = $now[$m][$b] ?? []; $cur = (int)($st['channel'] ?? 0);
                $near = $ext[$m][$b] ?? [];
                $util = [];
                foreach ($sp['rows'] as $r) if ($r['band'] === $b && $r['width'] === 20 && isset($r['utilization'])) $util[$r['channel']] = (float)$r['utilization'];
                $nb = array_map(fn($n) => [$n['ch'], $weight($n['signal'])], array_values($near));
                $mine = [];
                foreach ($peer[$m][$b] ?? [] as $o => $sig) if (!empty($plan[$o][$b])) $mine[] = [$plan[$o][$b], $weight($sig)];
                // มีผลสแกน: ใช้ % การใช้ช่องจริง · ไม่มี: ใช้ AP ข้างเคียงถ่วงด้วยสัญญาณ — แล้วบวก AP ของเราเองที่อยู่ช่องเดียวกัน
                $score = function (int $ch) use ($b, $w, $util, $nb, $mine): ?float {
                    if (!$util) return self::chScore($b, $ch, $w, $nb) + 3 * self::chScore($b, $ch, $w, $mine);
                    $u = array_filter(array_map(fn($x) => $util[$x] ?? null, $b === '5g' ? self::chBlock($ch, $w) : [$ch]), fn($v) => $v !== null);
                    return $u ? max($u) + 15 * self::chScore($b, $ch, $w, $mine) : null;
                };
                $cand = [];
                foreach (self::RF_CH[$b] as $ch) if (($v = $score($ch)) !== null) $cand[$ch] = round($v, 1);
                if ($w >= 160) $cand = [];   // 160 MHz ต้องใช้ช่อง DFS — ไม่แนะนำให้อัตโนมัติ
                asort($cand);
                $best = $cand ? (int)array_key_first($cand) : null;
                $curScore = $cur ? $score($cur) : null;
                $basis = $util ? 'scan' : ($near || $mine ? 'neighbors' : 'none');
                $offGrid = $b === '2g' && $cur && !in_array($cur, self::RF_CH['2g'], true);
                $move = $best !== null && $basis !== 'none' && $cur && $best !== $cur && ($offGrid || ($curScore !== null && $curScore - $cand[$best] > max(1, $curScore * 0.25)));
                if ($move && $b === '5g' && in_array($cur, self::chBlock($best, $w), true)) $move = false;   // บล็อกเดียวกัน ย้ายไปก็เท่าเดิม
                if ($b === '5g' && ($d['uplink']['type'] ?? '') === 'wireless') $move = false;   // mesh: ช่อง 5 GHz ต้องตาม AP ตัวแม่
                if ($move) { $plan[$m][$b] = $best; $changes++; }
                uasort($near, fn($x, $y) => $y['signal'] <=> $x['signal']);
                $row[$b] = array_filter(['channel' => $cur ?: null, 'configured' => $cfg['channel'] ?? 'auto', 'width' => $w, 'util_now' => $st['cu_total'] ?? null,
                    'neighbors' => count($near), 'strong_neighbors' => count(array_filter($near, fn($n) => $n['signal'] >= -70)),
                    'same_channel' => count(array_filter($near, fn($n) => $n['ch'] === $cur)), 'own_aps_heard' => count($mine) ?: null,
                    'own_heard' => ($ph = $peer[$m][$b] ?? []) ? (function () use ($ph, $apName, $plan, $b) { arsort($ph); $o = []; foreach ($ph as $om => $sg) $o[$apName[$om] ?? $om] = "$sg dBm ช่อง " . ($plan[$om][$b] ?? '?'); return $o; })() : null,
                    'strongest' => ($t = reset($near)) ? (($t['ssid'] !== '' ? $t['ssid'] : '(ซ่อน)') . " ช่อง {$t['ch']} {$t['signal']} dBm") : null,
                    'score_by_channel' => $cand ?: null, 'basis' => $basis, 'suggest' => $move ? $best : null,
                    'why' => $offGrid ? "ช่อง $cur ทับหลายช่อง ควรใช้ 1/6/11" : null], fn($v) => $v !== null);
            }
            $rows[] = $row;
        }
        foreach ($perCh as &$x) ksort($x);
        unset($x);
        $warn = [];
        if (count($sel) >= 4 && $withScan < count($sel) * 0.5) $warn[] = "มีผล RF scan แค่ $withScan จาก " . count($sel) . ' AP — คำแนะนำส่วนใหญ่ประเมินจาก AP ข้างเคียง (ไม่เห็นการรบกวนที่ไม่ใช่ WiFi) · สั่ง unifi_rf_scan_batch นอกเวลาใช้งานเพื่อผลที่แม่นขึ้น';
        return ['console' => $c, 'site' => $site, 'hours' => $hours, 'aps_online' => count($sel), 'aps_with_scan_data' => $withScan, 'scan_coverage_pct' => count($sel) ? round($withScan * 100 / count($sel)) : 0]
            + ($warn ? ['warnings' => $warn] : []) + ['suggested_changes' => $changes,
            'neighbors_per_channel' => $perCh, 'aps' => $rows,
            'how_to_read' => 'score ยิ่งต่ำยิ่งโล่ง เทียบได้เฉพาะใน AP และคลื่นเดียวกัน · basis scan = ใช้ผล RF scan, neighbors = ประเมินจาก AP ข้างเคียง (ไม่เห็นการรบกวนที่ไม่ใช่ WiFi) · suggest มีเฉพาะเมื่อดีกว่าช่องเดิมชัดเจน · 5 GHz ไม่แนะนำช่อง DFS · ตั้งช่องด้วย unifi_radio_set'];
    }

    /** สแกนหลาย AP ทีละชุด รอจนเสร็จแล้วสั่งชุดถัดไป */
    private function rfScanBatch(array $a, bool $apply): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $batch = max(1, min(10, (int)($a['batch_size'] ?? 3)));
        $timeout = max(120, min(900, (int)($a['timeout_per_ap'] ?? 420)));
        $queue = []; $res = [];
        foreach ($this->targetAps($c, $ref, $a) as $d) {
            $m = strtolower((string)$d['mac']); $name = (string)(($d['name'] ?? '') ?: $m);
            $skip = (int)($d['state'] ?? 0) !== 1 ? 'ข้าม (ออฟไลน์)'
                : (($d['uplink']['type'] ?? '') === 'wireless' && empty($a['include_mesh']) ? 'ข้าม (uplink เป็น mesh — สแกนแล้วอาจหลุดจากเครือข่าย)' : null);
            if ($skip) $res[$m] = ['ap' => $name, 'result' => $skip]; else $queue[$m] = $d;
        }
        if (!$apply) {
            return ['console' => $c, 'site' => $site, 'will_scan' => count($queue), 'batch_size' => $batch, 'estimate_minutes' => (int)ceil(count($queue) / $batch) * 4,
                'clients_will_drop' => array_sum(array_map(fn($d) => (int)($d['num_sta'] ?? 0), $queue)),
                'aps' => array_values(array_map(fn($d) => ($d['name'] ?? $d['mac']) . ' (' . (int)($d['num_sta'] ?? 0) . ' client)', $queue)), 'skipped' => array_values($res)];
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        $t0 = time(); $total = count($queue); $run = []; $done = 0; $poll = 10;
        while ($queue || $run) {
            while ($queue && count($run) < $batch) {
                $m = (string)array_key_first($queue); $d = $queue[$m]; unset($queue[$m]);
                $name = (string)(($d['name'] ?? '') ?: $m);
                try {
                    $this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/cmd/devmgr', ['cmd' => 'spectrum-scan', 'mac' => $d['mac']]);
                    $run[$m] = ['t' => time(), 'name' => $name, 'd' => $d, 'busy' => false];
                } catch (\Throwable $e) { $res[$m] = ['ap' => $name, 'result' => 'สั่งไม่สำเร็จ: ' . mb_substr($e->getMessage(), 0, 120)]; $done++; }
            }
            if (!$run) continue;
            Progress::emit("RF scan: เสร็จ $done/$total · กำลังสแกน " . implode(', ', array_column($run, 'name')) . ($queue ? ' · คิว ' . count($queue) : ''));
            sleep($poll);
            foreach ($run as $m => $r) {
                $el = time() - $r['t'];
                $sp = $this->spectrum($c, $ref, $r['d']);
                if ($sp['scanning']) $run[$m]['busy'] = true;
                // จบเมื่อเคยเห็นว่ากำลังสแกนแล้วหยุด · ถ้าไม่เคยเห็นเลย ให้เวลาเริ่ม 90 วินาทีก่อนเชื่อว่าจบ
                $over = $sp['scanning'] === false && $sp['error'] === null && ($run[$m]['busy'] || $el >= 9 * $poll);
                if (!$over && $el < $timeout) continue;
                $res[$m] = ['ap' => $r['name'], 'result' => $over ? ($sp['rows'] ? 'สำเร็จ' : 'สแกนจบแต่ controller ไม่มีผลให้') : "ยังไม่จบใน $timeout วินาที", 'channels' => count($sp['rows']), 'scanned_at' => $sp['at'], 'seconds' => $el];
                unset($run[$m]); $done++;
            }
        }
        $ok = count(array_filter($res, fn($r) => $r['result'] === 'สำเร็จ'));
        return ['console' => $c, 'site' => $site, 'scanned' => $total, 'with_results' => $ok, 'minutes' => round((time() - $t0) / 60, 1), 'aps' => array_values($res),
            'next' => 'เรียก unifi_rf_environment เพื่อดูสรุปและช่องที่แนะนำ (ใช้ได้แม้ AP ไม่ส่งผลสแกน)'];
    }

    /** กำลังส่งสูงสุดของวิทยุ (dBm, 2.4/5 GHz) ใช้เมื่อ controller ไม่ส่ง max_txpower — ค่าจาก spec โดยประมาณ */
    private const TX_MAX = ['U7LR' => [24, 22], 'U7LT' => [20, 20], 'U7MSH' => [20, 20], 'U7PG2' => [22, 22], 'U7MP' => [22, 22], 'U7NHD' => [23, 26], 'U7HD' => [25, 25],
        'UAL6' => [23, 23], 'U6M' => [23, 23], 'UALR6' => [26, 26], 'UALR6v2' => [26, 26], 'UALR6v3' => [26, 26], 'UAP6MP' => [22, 26], 'U2Lv2' => [27, 0], 'U2L' => [27, 0]];

    /** กำลังส่งปัจจุบันและสูงสุด (dBm) + กำลังขยายเสา · tx_est = controller ไม่บอกค่าจริง จึงประมาณจากโหมด */
    private static function txInfo(string $model, string $band, array $cfg, array $stat): array
    {
        $max = (int)($cfg['max_txpower'] ?? 0) ?: (self::TX_MAX[$model][$band === '2g' ? 0 : 1] ?? 0) ?: 22;
        $mode = (string)($cfg['tx_power_mode'] ?? 'auto');
        $now = $stat['tx_power'] ?? ($mode === 'custom' ? ($cfg['tx_power'] ?? null) : null);
        $known = is_numeric($now) && (int)$now > 0;
        $tx = $known ? (int)$now : max(1, $max - (['medium' => 5, 'low' => 11][$mode] ?? 0));
        $gain = $cfg['builtin_ant_gain'] ?? null;
        return ['tx' => $tx, 'tx_max' => max($max, $tx), 'tx_max_est' => empty($cfg['max_txpower']), 'tx_mode' => $mode, 'tx_est' => !$known, 'gain' => is_numeric($gain) && $gain > 0 && $gain < 20 ? (int)$gain : 3];
    }

    /**
     * AP ของ site สำหรับผังติดตั้ง: ช่อง/ความกว้างจริง, กำลังส่ง, จำนวน client และสัญญาณที่ AP ของเราได้ยินกันเอง
     * own = BSSID ของเรา → MAC ของ AP (ไว้จับคู่กับที่ AP ยี่ห้ออื่นได้ยิน)
     * @return array{aps:array<string,array>,heard:array<string,array>,own:array<string,string>}
     */
    public function apLayoutInfo(string $c, string $ref, array $extraAps = []): array
    {
        $aps = []; $own = []; $heard = [];
        try { $ownAll = $this->ownBssids($c, $extraAps); } catch (\Throwable) { $ownAll = ['exact' => [], 'idx' => []]; }
        foreach ($this->ls($c, $ref, '/stat/device') as $d) {
            if (($d['type'] ?? '') !== 'uap') continue;
            $m = strtolower((string)$d['mac']); $w = []; $radios = [];
            foreach ((array)($d['vap_table'] ?? []) as $v) $own[strtolower((string)($v['bssid'] ?? ''))] = $m;
            $cfg = [];
            foreach ((array)($d['radio_table'] ?? []) as $r) { $b = self::bandOf($r['radio'] ?? '', 0); $w[$b] = max(20, (int)($r['ht'] ?? 20)); $cfg[$b] = $r; }
            foreach ((array)($d['radio_table_stats'] ?? []) as $r) {
                $ch = (int)($r['channel'] ?? 0); $b = self::bandOf($r['radio'] ?? '', $ch);
                if (!$ch || !in_array($b, ['2g', '5g'], true)) continue;
                $radios[$b] = ['channel' => $ch, 'width' => $w[$b] ?? 20, 'block' => $b === '5g' ? self::chBlock($ch, $w[$b] ?? 20) : [$ch]]
                    + self::txInfo((string)($d['model'] ?? ''), $b, $cfg[$b] ?? [], $r)
                    + array_filter(['util' => isset($r['cu_total']) ? (int)$r['cu_total'] : null, 'clients' => isset($r['num_sta']) ? (int)$r['num_sta'] : null], fn($v) => $v !== null);
            }
            $aps[$m] = ['name' => (string)(($d['name'] ?? '') ?: $m), 'model' => self::modelName($d) ?: (string)($d['model'] ?? ''), 'system' => 'unifi', 'online' => (int)($d['state'] ?? 0) === 1, 'clients' => (int)($d['num_sta'] ?? 0), 'radios' => $radios];
        }
        try {   // ไม่มีก็วิเคราะห์ระยะได้ แค่ไม่มีสัญญาณจริงมาเทียบ
            foreach ((array)($this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/stat/rogueap', ['within' => 24])['data'] ?? []) as $r) {
                $bs = strtolower((string)($r['bssid'] ?? ''));
                $to = $own[$bs] ?? (self::ownMatch($bs, $ownAll)['mac'] ?? null); $by = strtolower((string)($r['ap_mac'] ?? ''));
                if (!$to || $to === $by || !isset($r['signal'])) continue;
                $b = self::bandOf($r['radio'] ?? '', $r['channel'] ?? 0);
                $heard[$by][$to][$b] = max((int)$r['signal'], $heard[$by][$to][$b] ?? -200);
            }
        } catch (\Throwable) {}
        unset($own['']);
        return ['aps' => $aps, 'heard' => $heard, 'own' => $own];
    }

    /** ระยะห่าง AP จากผังที่วางไว้ในหน้า admin */
    private function apSpacing(array $a): array
    {
        $c = $this->pick($a); [$ref, $site] = $this->siteRef($c, $a);
        $fp = \Mcp\Floorplan::open($this->c);
        $plans = $fp->plans($c, $ref); $placed = $fp->placements($c, $ref);
        if (!$plans) throw new \InvalidArgumentException("site $site ยังไม่มีผังติดตั้ง — เพิ่มแปลนและวาง AP ที่หน้า admin › เครือข่าย › ผังติดตั้ง AP ก่อน");
        $q = mb_strtolower(trim((string)($a['plan'] ?? '')));
        if ($q !== '') {
            $plans = array_values(array_filter($plans, fn($p) => str_contains(mb_strtolower($p['building'] . ' ' . $p['name']), $q)));
            if (!$plans) throw new \InvalidArgumentException("ไม่พบแปลน \"{$a['plan']}\"");
        }
        $extra = []; $miss = [];
        $om = new Omada($this->c);
        foreach ($fp->links($c, $ref) as $l) {   // AP ของ Omada ที่ใช้ผังร่วมกัน
            try { $extra[] = $om->apLayoutInfo($l['controller'], $l['omada_site']); }
            catch (\Throwable $e) { $miss[] = "{$l['controller']} · {$l['name']}: " . mb_substr($e->getMessage(), 0, 120); }
        }
        $info = \Mcp\Floorplan::merge($this->apLayoutInfo($c, $ref), $extra, $fp->placedElsewhere($c, $ref));
        $on = array_flip(array_column($placed, 'mac'));
        $r = \Mcp\Floorplan::analyze($plans, $placed, $info['aps'], $info['heard'], ['near' => $a['near_m'] ?? 0, 'far' => $a['far_m'] ?? 0, 'radius' => $a['radius_m'] ?? 0]);
        foreach ($r['aps'] as $i => $x) { unset($x['plan_id']); $x['issues'] = array_column($x['issues'], 'text'); $r['aps'][$i] = $x; }
        foreach ($r['problem_pairs'] as $i => $x) { unset($x['a_mac'], $x['b_mac']); $x['issues'] = array_values($x['issues']); $r['problem_pairs'][$i] = $x; }
        // เมทริกซ์สัญญาณที่ AP ได้ยินกันจริง (จาก AP ข้างเคียงที่ controller เก็บไว้) ต่อคลื่น: ผู้ได้ยิน → AP ที่ได้ยิน → dBm
        $matrix = [];
        foreach ($info['heard'] as $by => $tos) foreach ($tos as $to => $bands) foreach ($bands as $b => $sg) {
            if (isset($info['aps'][$by], $info['aps'][$to])) $matrix[$b][$info['aps'][$by]['name']][$info['aps'][$to]['name']] = $sg;
        }
        ksort($matrix);
        $r['signal_matrix'] = $matrix ?: ['note' => 'ไม่มีข้อมูลที่ AP ได้ยินกันเอง (controller ไม่ได้เก็บ AP ของเราในรายการ AP ข้างเคียง) — สั่ง unifi_rf_scan_batch / omada_rogue_scan แล้วเรียกใหม่'];
        return ['console' => $c, 'site' => $site] + ($miss ? ['omada_errors' => $miss] : []) + $r + ['not_placed' => array_column(array_diff_key($info['aps'], $on), 'name'),
            'note' => 'signal_matrix = สัญญาณที่ AP แถวได้ยิน AP คอลัมน์ (dBm, ยิ่งใกล้ 0 ยิ่งแรง) · ระยะคิดจากสเกลของแปลน ไม่คิดผนังหรือวัสดุ · เกณฑ์ใกล้/ไกลเป็นค่าประมาณทั่วไป · coverage_pct คิดจากพื้นที่ทั้งแปลน (รวมนอกห้อง) · ดูการรบกวนจริงด้วย unifi_rf_environment'];
    }

    private function rfTools(): array
    {
        $one = ['console' => ['string', 'ชื่อ UniFi console: ' . implode(', ', array_keys($this->hosts)) . ' (มีตัวเดียวไม่ต้องระบุ)', false], 'site' => ['string', 'ชื่อ site', true]];
        $dev = ['mac' => ['string', 'MAC ของ AP', true]];
        $sel = ['ap_group' => ['string', 'ชื่อ AP group', false], 'name_contains' => ['string', 'ส่วนของชื่อ AP', false], 'macs' => ['string', 'MAC คั่นด้วย ,', false]];
        return [
            ['name' => 'unifi_rf_scan_results', 'write' => false, 'description' => 'ผล RF/spectrum scan ล่าสุดของ AP หนึ่งตัว: utilization (%) และ interference (dBm) ของแต่ละช่อง — สั่งสแกนใหม่ด้วย unifi_rf_scan · ดูทั้ง site ใช้ unifi_rf_environment',
             'params' => $one + $dev, 'fn' => fn($a) => $this->rfScanResults($a)],
            ['name' => 'unifi_rf_environment', 'write' => false,
             'description' => 'สรุปสภาพคลื่นทั้ง site และช่องที่แนะนำต่อ AP (2.4/5 GHz): ช่องปัจจุบัน, utilization, AP ข้างเคียงที่รบกวน, คะแนนความแออัดต่อช่อง — ใช้ผล RF scan ถ้ามี ไม่มีก็ประเมินจาก AP ข้างเคียงที่ได้ยิน · ไม่สั่งสแกน ไม่กระทบผู้ใช้ · ใช้ตอบ "ช่องไหนรบกวนมากสุด", "ควรตั้งช่องอะไร", "สรุปผล RF scan"',
             'params' => $one + $sel + ['band' => ['string', '2g หรือ 5g (ไม่ระบุ = ทั้งคู่)', false], 'hours' => ['integer', 'ใช้ AP ข้างเคียงที่ได้ยินย้อนหลังกี่ชั่วโมง (ค่าเริ่มต้น 24)', false]],
             'fn' => fn($a) => $this->rfEnvironment($a)],
            ['name' => 'unifi_ap_spacing', 'write' => false,
             'description' => 'วิเคราะห์ระยะห่างการติดตั้ง AP จากผังติดตั้ง (หน้า admin › ผังติดตั้ง AP) รวม AP ของ Omada ที่เชื่อมกับผังนี้: AP ใกล้สุดของแต่ละตัวกี่เมตร, คู่ที่ใกล้เกินไป, ห่างเกินไป/อาจมีจุดอับ, คู่ที่ใช้ช่องทับกันในระยะใกล้ (รวมข้ามชั้นในอาคารเดียวกัน), % พื้นที่ที่ครอบคลุม, จุดติดตั้ง (ห้อง/ระเบียง ติดเพดาน/ผนัง สูงเท่าไร), AP ที่ยังไม่ได้วางบนผัง — ใช้ตอบ "AP ตัวไหนติดใกล้กันไป", "ควรเพิ่ม/ย้าย AP ตรงไหน"',
             'params' => $one + ['plan' => ['string', 'ส่วนของชื่ออาคารหรือแปลน (ไม่ระบุ = ทุกแปลน)', false], 'near_m' => ['number', 'ใกล้กว่านี้ถือว่าใกล้เกินไป (ค่าเริ่มต้น 8)', false],
                 'far_m' => ['number', 'AP ใกล้สุดไกลกว่านี้ถือว่าห่างเกินไป (ค่าเริ่มต้น 25)', false], 'radius_m' => ['number', 'รัศมีครอบคลุมต่อ AP ที่ใช้คิด % (ค่าเริ่มต้น 12)', false]],
             'fn' => fn($a) => $this->apSpacing($a)],
            ['name' => 'unifi_rf_scan', 'write' => true, 'description' => 'สั่ง AP หนึ่งตัวทำ RF/spectrum scan (ใช้ 2–5 นาที ระหว่างนั้น client บน AP นั้นหลุด) แล้วดูผลด้วย unifi_rf_scan_results — ทำนอกเวลาใช้งาน · หลายตัวใช้ unifi_rf_scan_batch',
             'params' => $one + $dev,
             'preview' => function ($a) { $c = $this->pick($a); [, $d] = $this->legacyDevice($c, $a); return ['ap' => $d['name'] ?? $d['mac'], 'clients_will_drop' => (int)($d['num_sta'] ?? 0)]; },
             'fn' => function ($a) {
                 $c = $this->pick($a); [$ref, $d] = $this->legacyDevice($c, $a);
                 if (($d['type'] ?? '') !== 'uap') throw new \InvalidArgumentException('สแกนได้เฉพาะ AP');
                 if ((int)($d['state'] ?? 0) !== 1) throw new \InvalidArgumentException('AP ออฟไลน์อยู่ — สั่งสแกนไม่ได้');
                 $this->legacy($c, 'POST', '/api/s/' . rawurlencode($ref) . '/cmd/devmgr', ['cmd' => 'spectrum-scan', 'mac' => $d['mac']]);
                 return ['console' => $c, 'ap' => $d['name'] ?? $d['mac'], 'started' => true, 'next' => 'รอ 3–5 นาทีแล้วเรียก unifi_rf_scan_results'];
             }],
            ['name' => 'unifi_rf_scan_batch', 'write' => true,
             'description' => 'สั่ง RF/spectrum scan หลาย AP แบบอัตโนมัติเป็นชุด: สแกนพร้อมกันไม่เกิน batch_size ตัว รอเสร็จแล้วทำตัวถัดไปจนครบ · client บน AP ที่กำลังสแกนหลุด 2–5 นาที ควรทำนอกเวลาใช้งาน · ข้าม AP ที่ออฟไลน์หรือ uplink เป็น mesh · เลือก AP ด้วย ap_group / name_contains / macs หรือ all=true · เรียกครั้งแรกโดยไม่ส่ง confirm จะได้แผน · เสร็จแล้วสรุปด้วย unifi_rf_environment',
             'params' => $one + $sel + ['all' => ['boolean', 'true = ทุก AP ใน site', false], 'batch_size' => ['integer', 'สแกนพร้อมกันกี่ตัว (ค่าเริ่มต้น 3, สูงสุด 10)', false],
                 'timeout_per_ap' => ['integer', 'รอแต่ละตัวนานสุดกี่วินาที (ค่าเริ่มต้น 420)', false], 'include_mesh' => ['boolean', 'สแกน AP ที่ uplink เป็น mesh ด้วย (เสี่ยงหลุด)', false]],
             'preview' => fn($a) => $this->rfScanBatch($a, false), 'fn' => fn($a) => $this->rfScanBatch($a, true)],
        ];
    }
}
