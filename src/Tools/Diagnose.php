<?php
namespace Mcp\Tools;

use Mcp\{Config, Db};

/** tool ข้ามระบบ: ตรวจว่าทำไมผู้ใช้ต่อเน็ตไม่ได้ */
final class Diagnose
{
    public function __construct(private Config $c) {}

    public function tools(): array
    {
        return [[
            'name' => 'diagnose_user', 'write' => false,
            'description' => 'ตรวจปัญหาผู้ใช้ต่อเน็ตไม่ได้: บัญชี RADIUS, ล็อกอินล้มเหลว, session ปัจจุบัน, DHCP lease บน pfSense และ AP ที่ต่อ (Omada/UniFi ถ้าตั้งค่าไว้)',
            'params' => ['username' => ['string', 'ชื่อผู้ใช้', true]],
            'fn' => function ($a) {
                $out = [];
                $pdo = Db::pdo($this->c);
                $s = $pdo->prepare("SELECT attribute, value FROM radcheck WHERE username=?"); $s->execute([$a['username']]);
                $check = $s->fetchAll();
                $out['account_exists'] = (bool)$check;
                $out['disabled'] = (bool)array_filter($check, fn($r) => $r['attribute'] === 'Auth-Type' && $r['value'] === 'Reject');
                $s = $pdo->prepare("SELECT reply, authdate FROM radpostauth WHERE username=? ORDER BY id DESC LIMIT 5"); $s->execute([$a['username']]);
                $out['recent_auth'] = $s->fetchAll();
                $s = $pdo->prepare("SELECT framedipaddress, callingstationid AS mac, acctstarttime FROM radacct WHERE username=? AND acctstoptime IS NULL"); $s->execute([$a['username']]);
                $out['online_sessions'] = $sessions = $s->fetchAll();
                try {
                    $pf = new Pfsense($this->c);
                    $fn = array_column($pf->tools(), 'fn', 'name')['pf_dhcp_leases'];
                    $out['dhcp_leases'] = $sessions ? $fn(['search' => $sessions[0]['mac'] ?: $sessions[0]['framedipaddress']]) : 'ไม่มี session จึงไม่ได้ค้น';
                } catch (\Throwable $e) { $out['dhcp_leases'] = 'ตรวจ pfSense ไม่ได้: ' . $e->getMessage(); }
                if ($sessions && $this->hasWifi()) $out['wifi'] = $this->wifiFind((string)($sessions[0]['mac'] ?: $sessions[0]['framedipaddress']));
                return $out;
            },
        ], [
            'name' => 'wifi_find_client', 'write' => false,
            'description' => 'หาเครื่องด้วย MAC/IP/ชื่อ ในทุก WiFi controller (TP-Link Omada + UniFi) — บอกว่าต่ออยู่ที่ไหน สัญญาณเป็นอย่างไร',
            'params' => ['query' => ['string', 'MAC / IP / ชื่อเครื่อง', true]],
            'fn' => fn($a) => $this->wifiFind((string)$a['query']),
        ], [
            'name' => 'wifi_rf_overview', 'write' => false,
            'description' => 'ภาพรวมคลื่นของพื้นที่หนึ่งรวม UniFi + Omada: ช่อง/ความกว้าง/util/client ต่อคลื่นของทุก AP, AP ที่อยู่ช่องเดียวกัน, คู่ที่ช่องทับกันและได้ยินกันจริง (dBm), แผนช่องที่แนะนำ (2.4 GHz = 1/6/11, 5 GHz ไม่ใช้ DFS) — อ่านอย่างเดียว · ไม่ระบุ omada_site จะใช้ Omada site ที่เชื่อมกับผังติดตั้งของ UniFi site นั้น (ถ้ามี) · ตั้งช่องด้วย unifi_radio_set / omada_radio_set (ยังไม่ได้ทดสอบกับอุปกรณ์จริง)',
            'params' => ['unifi_console' => ['string', 'ชื่อ UniFi console (มีตัวเดียวไม่ต้องระบุ)', false], 'unifi_site' => ['string', 'ชื่อ site ของ UniFi', false],
                'omada_controller' => ['string', 'ชื่อ Omada controller (มีตัวเดียวไม่ต้องระบุ)', false], 'omada_site' => ['string', 'ชื่อ site ของ Omada', false],
                'band' => ['string', '2g หรือ 5g (ไม่ระบุ = ทั้งคู่)', false], 'min_signal' => ['integer', 'นับว่าได้ยินกันเมื่อแรงกว่านี้ (ค่าเริ่มต้น -82 dBm)', false]],
            'fn' => fn($a) => $this->rfOverview($a),
        ]];
    }

    /** รวม AP ของ UniFi + Omada ในพื้นที่เดียวกัน แล้ววิเคราะห์ช่อง */
    private function rfOverview(array $a): array
    {
        $usite = trim((string)($a['unifi_site'] ?? '')); $osite = trim((string)($a['omada_site'] ?? ''));
        if ($usite === '' && $osite === '') throw new \InvalidArgumentException('ต้องระบุ unifi_site และ/หรือ omada_site');
        $bands = match ((string)($a['band'] ?? '')) { '2g' => ['2g'], '5g' => ['5g'], '' => ['2g', '5g'], default => throw new \InvalidArgumentException('band: 2g หรือ 5g') };
        $minSig = (int)($a['min_signal'] ?? -82) ?: -82;
        $src = []; $errors = []; $omadaInfos = [];
        // Omada ก่อน — เพื่อให้ฝั่ง UniFi จับ BSSID ของ Omada ที่ได้ยินได้
        $om = []; $ocontrol = (string)($a['omada_controller'] ?? '');
        if ($osite === '' && $usite !== '' && Omada::hosts($this->c)) {
            try {
                [$uc, $uref] = (new Unifi($this->c))->siteRefOf((string)($a['unifi_console'] ?? ''), $usite);
                foreach (\Mcp\Floorplan::open($this->c)->links($uc, $uref) as $l) $om[] = [$l['controller'], null, $l['omada_site']];
            } catch (\Throwable) {}
        } elseif ($osite !== '') $om[] = [NetHosts::pick(Omada::hosts($this->c), ['controller' => $ocontrol], 'controller', 'Omada controller'), $osite, null];
        $omada = new Omada($this->c);
        foreach ($om as [$oc, $oname, $oid]) {
            try {
                $info = $oid !== null ? $omada->apLayoutInfo($oc, $oid) : $omada->layoutBySiteName($oc, $oname);
                $omadaInfos[] = $info; $src[] = "Omada $oc · " . ($oname ?? $oid);
            } catch (\Throwable $e) { $errors[] = "Omada $oc: " . mb_substr($e->getMessage(), 0, 150); }
        }
        $extra = [];
        foreach ($omadaInfos as $i) foreach ($i['aps'] as $m => $x) $extra[] = ['mac' => $m, 'name' => $x['name'], 'site' => 'Omada', 'site_ref' => '', 'system' => 'omada'];
        $aps = []; $heard = []; $own = [];
        if ($usite !== '') {
            try {
                [$uc, , $uname, $ui] = (new Unifi($this->c))->layoutBySiteName((string)($a['unifi_console'] ?? ''), $usite, $extra);
                $aps = $ui['aps']; $heard = $ui['heard']; $own = $ui['own']; $src[] = "UniFi $uc · $uname";
            } catch (\Throwable $e) { $errors[] = 'UniFi: ' . mb_substr($e->getMessage(), 0, 150); }
        }
        // สิ่งที่ AP ของ Omada ได้ยิน → จับคู่กับ AP ของเรา (ตรง BSSID หรือเดาจาก MAC)
        $idx = [];
        foreach ($omadaInfos as $i) $aps += $i['aps'];
        foreach ($aps as $m => $x) {
            $b = explode(':', $m); if (count($b) !== 6) continue;
            $idx[implode(':', array_slice($b, 1, 4))][] = [hexdec($b[0]), hexdec($b[5]), $m];
        }
        $match = function (string $bs) use ($own, $idx): ?string {
            $bs = strtolower(strtr($bs, '-', ':'));
            if (isset($own[$bs])) return $own[$bs];
            $x = explode(':', $bs); if (count($x) !== 6) return null;
            foreach ($idx[implode(':', array_slice($x, 1, 4))] ?? [] as [$b0, $b5, $m]) if ((hexdec($x[0]) === $b0 || (hexdec($x[0]) & 2)) && abs(hexdec($x[5]) - $b5) <= 15) return $m;
            return null;
        };
        foreach ($omadaInfos as $i) foreach ($i['seen'] ?? [] as $s) {
            $to = $match((string)$s['bssid']);
            if ($to && $to !== $s['by'] && isset($aps[$s['by']])) $heard[$s['by']][$to][$s['band']] = max((int)$s['signal'], $heard[$s['by']][$to][$s['band']] ?? -200);
        }
        if (!$aps) throw new \RuntimeException('ไม่พบ AP — ' . implode(' · ', $errors));
        $sig = fn($x, $y, $b) => max($heard[$x][$y][$b] ?? -200, $heard[$y][$x][$b] ?? -200);
        $overlap = fn(string $b, array $r1, array $r2) => $b === '2g' ? abs($r1['channel'] - $r2['channel']) < 5 : (bool)array_intersect($r1['block'], $r2['block']);

        $rows = []; $groups = []; $pairs = []; $unknown = 0;
        foreach ($aps as $m => $x) {
            $r = [];
            foreach ($bands as $b) if (isset($x['radios'][$b])) { $q = $x['radios'][$b]; $r[$b] = array_filter(['channel' => $q['channel'], 'width' => $q['width'], 'util' => $q['util'] ?? null, 'clients' => $q['clients'] ?? null], fn($v) => $v !== null);
                $groups[$b][$b === '2g' ? (string)$q['channel'] : implode('/', $q['block'])][] = $x['name']; }
            $rows[] = ['ap' => $x['name'], 'system' => $x['system'] ?? '', 'model' => $x['model'] ?? '', 'online' => $x['online'], 'clients' => $x['clients'], 'radios' => $r];
        }
        $keys = array_keys($aps);
        foreach ($bands as $b) foreach ($keys as $i => $p) foreach (array_slice($keys, $i + 1) as $q) {
            $rp = $aps[$p]['radios'][$b] ?? null; $rq = $aps[$q]['radios'][$b] ?? null;
            if (!$rp || !$rq || !$aps[$p]['online'] || !$aps[$q]['online'] || !$overlap($b, $rp, $rq)) continue;
            $s = $sig($p, $q, $b);
            if ($s < $minSig) { if ($s === -200) $unknown++; continue; }
            $pairs[] = ['band' => $b, 'a' => $aps[$p]['name'] . " ({$aps[$p]['system']})", 'b' => $aps[$q]['name'] . " ({$aps[$q]['system']})", 'channels' => "{$rp['channel']} / {$rq['channel']}", 'signal_dbm' => $s];
        }
        usort($pairs, fn($x, $y) => $y['signal_dbm'] <=> $x['signal_dbm']);
        foreach ($groups as &$g) { ksort($g, SORT_NATURAL); $g = array_filter($g, fn($n) => count($n) > 1); }
        unset($g);

        // แผนช่อง: AP ที่มี client มากเลือกก่อน เลือกช่องที่ทับ AP ที่ได้ยินกันน้อยที่สุด (ถ่วงด้วยความแรง)
        $weight = fn(int $s) => $s <= -200 ? 0 : max(0.05, min(1, ($s + 90) / 35));
        $cand = ['2g' => [1, 6, 11], '5g' => [20 => [36, 40, 44, 48, 149, 153, 157, 161], 40 => [36, 44, 149, 157], 80 => [36, 149]]];
        $order = $keys; usort($order, fn($x, $y) => $aps[$y]['clients'] <=> $aps[$x]['clients']);
        $plan = []; $moves = [];
        foreach ($bands as $b) {
            $cur = []; foreach ($aps as $m => $x) if (isset($x['radios'][$b])) $cur[$m] = $x['radios'][$b];
            foreach ($order as $m) {
                if (!isset($cur[$m]) || !$aps[$m]['online']) continue;
                $w = (int)$cur[$m]['width'];
                $opts = $b === '2g' ? $cand['2g'] : ($w >= 160 ? [] : $cand['5g'][$w >= 80 ? 80 : ($w >= 40 ? 40 : 20)]);
                if (!$opts) continue;
                $cost = function (int $ch) use ($m, $b, $w, $cur, $plan, $sig, $weight, $overlap): float {
                    $me = ['channel' => $ch, 'block' => $b === '5g' ? Unifi::chBlock($ch, $w) : [$ch]]; $t = 0.0;
                    foreach ($cur as $o => $r) {
                        if ($o === $m) continue;
                        $r = $plan[$b][$o] ?? $r;
                        if ($overlap($b, $me, $r)) $t += $weight($sig($m, $o, $b));
                    }
                    return $t;
                };
                $now = $cost((int)$cur[$m]['channel']); $best = (int)$cur[$m]['channel']; $bc = $now;
                foreach ($opts as $ch) { $v = $cost($ch); if ($v < $bc - 0.15) { $bc = $v; $best = $ch; } }
                $offGrid = $b === '2g' && !in_array((int)$cur[$m]['channel'], $cand['2g'], true);
                if ($offGrid && $best === (int)$cur[$m]['channel']) { $alt = $opts; usort($alt, fn($x, $y) => $cost($x) <=> $cost($y)); $best = $alt[0]; $bc = $cost($best); }
                if ($best !== (int)$cur[$m]['channel']) {
                    $plan[$b][$m] = ['channel' => $best, 'block' => $b === '5g' ? Unifi::chBlock($best, $w) : [$best]];
                    $moves[] = ['ap' => $aps[$m]['name'], 'system' => $aps[$m]['system'] ?? '', 'band' => $b, 'from' => (int)$cur[$m]['channel'], 'to' => $best,
                        'conflict_score' => round($now, 2) . ' → ' . round($bc, 2), 'set_with' => ($aps[$m]['system'] ?? '') === 'omada' ? 'omada_radio_set' : 'unifi_radio_set'];
                }
            }
        }
        return ['sources' => $src] + ($errors ? ['errors' => $errors] : []) + ['aps' => $rows, 'same_channel' => $groups, 'co_channel_pairs_heard' => $pairs,
            'co_channel_pairs_no_signal_data' => $unknown, 'suggested_plan' => $moves,
            'how_to_read' => "co_channel_pairs_heard = คู่ที่ช่องทับกันและ AP ได้ยินกันแรงกว่า $minSig dBm (ข้อมูลจาก AP ข้างเคียงที่ controller เก็บไว้) · no_signal_data = ช่องทับกันแต่ไม่มีข้อมูลว่าได้ยินกัน (ดูระยะจริงด้วย unifi_ap_spacing) · แผนนี้ไม่รวม AP ภายนอกและการรบกวนที่ไม่ใช่ WiFi — เทียบกับ unifi_rf_environment / omada_rf_environment ก่อนตั้งจริง · AP ที่ uplink เป็น mesh ต้องใช้ช่อง 5 GHz ตามตัวแม่"];
    }

    private function hasWifi(): bool
    {
        return Omada::hosts($this->c) || Unifi::hosts($this->c);
    }

    private function wifiFind(string $q): array
    {
        $out = [];
        foreach (['omada' => [Omada::class, 'omada_client_find'], 'unifi' => [Unifi::class, 'unifi_client_find']] as $k => [$cls, $tool]) {
            if (!$cls::hosts($this->c)) continue;
            try { $out[$k] = array_column((new $cls($this->c))->tools(), 'fn', 'name')[$tool](['query' => $q]); }
            catch (\Throwable $e) { $out[$k] = 'ค้นไม่ได้: ' . $e->getMessage(); }
        }
        return $out ?: ['note' => 'ยังไม่ได้ตั้งค่า Omada หรือ UniFi'];
    }
}
