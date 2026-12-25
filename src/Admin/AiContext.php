<?php
declare(strict_types=1);

namespace Mcp\Admin;

/**
 * จัดข้อความให้พอดีกับขนาด context ของโมเดล (สำคัญกับโมเดลเล็ก เช่น 8B / 16k token)
 * - ย่อผลลัพธ์ tool (JSON รายการยาว → ตารางสั้น, ตัดคอลัมน์ว่าง, จำกัดจำนวนแถว)
 * - ตัดประวัติเก่าออกจนพอดี โดยตัดทีละ "รอบ" (เริ่มที่ข้อความของผู้ใช้) เพื่อไม่ให้ tool call กับผลลัพธ์แยกกัน
 * - เลือกกลุ่ม tool ที่เกี่ยวกับคำถาม
 * ข้อความเต็มยังอยู่ในฐานข้อมูล หน้าเว็บแสดงผลเต็มเหมือนเดิม
 */
final class AiContext
{
    /** ประมาณจำนวน token แบบระวังไว้ก่อน (ภาษาไทยราว 1 token ต่อ 1 ตัวอักษร = 3 ไบต์) */
    public static function tokens(mixed $v): int
    {
        return (int)ceil(strlen(is_string($v) ? $v : (string)json_encode($v, JSON_UNESCAPED_UNICODE)) / 3);
    }

    /** ย่อข้อความผลลัพธ์ tool ให้ไม่เกิน $limit ตัวอักษร */
    public static function compact(string $text, int $limit): string
    {
        $j = json_decode($text, true);
        if (is_array($j)) {
            $out = self::render($j, $limit);
        } else {
            $out = $text;
        }
        if (mb_strlen($out) > $limit) $out = mb_substr($out, 0, $limit) . "\n…(ตัดส่วนที่เกิน)";
        return $out;
    }

    private static function render(array $j, int $limit): string
    {
        // {items:[...], errors:{...}} จาก tool ที่ดึงหลายเครื่อง
        if (isset($j['items']) && is_array($j['items']) && array_is_list($j['items'])) {
            $err = isset($j['errors']) ? "\nerrors: " . json_encode($j['errors'], JSON_UNESCAPED_UNICODE) : '';
            return self::table($j['items'], $limit - mb_strlen($err)) . $err;
        }
        if (array_is_list($j) && $j && is_array($j[0] ?? null) && !array_is_list($j[0])) return self::table($j, $limit);
        // object: แสดงคีย์ย่อย ถ้ามีรายการข้างในก็ทำเป็นตาราง
        $parts = [];
        foreach ($j as $k => $v) {
            if (is_array($v) && array_is_list($v) && $v && is_array($v[0] ?? null)) $parts[] = "$k:\n" . self::table($v, (int)($limit * 0.7));
            elseif (is_array($v) && isset($v['items'])) $parts[] = "$k:\n" . self::render($v, (int)($limit * 0.7));
            else $parts[] = "$k: " . self::scalar($v, 300);
        }
        return implode("\n", $parts);
    }

    private static function scalar(mixed $v, int $max = 80): string
    {
        if (is_bool($v)) return $v ? 'true' : 'false';
        if ($v === null) return '';
        $s = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v;
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
    }

    /** รายการ object → ตาราง "a | b | c" (ตัดคอลัมน์ที่ว่างทุกแถว) */
    private static function table(array $rows, int $limit): string
    {
        if (!$rows) return '(ว่าง)';
        $cols = [];
        foreach (array_slice($rows, 0, 50) as $r) foreach ((array)$r as $k => $v) {
            if ($v === null || $v === '' || $v === [] || (is_array($v) && !array_is_list($v) && count($v) > 6)) continue;
            $cols[$k] = true;
        }
        $cols = array_keys($cols);
        // คอลัมน์ที่ค่าเหมือนกันทุกแถว → แสดงครั้งเดียวด้านบน (ประหยัดมากกับรายการยาว)
        $same = [];
        if (count($rows) > 2) foreach ($cols as $k => $c) {
            $vals = array_unique(array_map(fn($r) => self::scalar(((array)$r)[$c] ?? null), $rows));
            if (count($vals) === 1) { $same[] = "$c=" . reset($vals); unset($cols[$k]); }
        }
        $cols = array_slice(array_values($cols), 0, 12);
        // สรุปจำนวนตามคอลัมน์ที่มีค่าไม่กี่แบบ (เช่น state) และเรียงแถวที่ค่าหายาก (ผิดปกติ) ขึ้นก่อน — โมเดลเล็กจะไม่สรุปผิดแม้ตารางถูกตัด
        $summary = []; $freq = [];
        if (count($rows) > 8) foreach ($cols as $c) {
            $cnt = array_count_values(array_map(fn($r) => self::scalar(((array)$r)[$c] ?? null, 40), $rows));
            if (count($cnt) >= 2 && count($cnt) <= 6) {
                arsort($cnt);
                $summary[] = "$c: " . implode(', ', array_map(fn($v, $n) => ($v === '' ? '(ว่าง)' : $v) . " $n", array_keys($cnt), $cnt));
                $freq[$c] = $cnt;
            }
        }
        if ($freq) {
            $score = fn($r) => array_sum(array_map(fn($c) => $freq[$c][self::scalar(((array)$r)[$c] ?? null, 40)] ?? 0, array_keys($freq)));
            usort($rows, fn($a, $b) => $score($a) <=> $score($b));
        }
        $lines = ['ทั้งหมด ' . count($rows) . ' แถว' . ($summary ? ' · ' . implode(' · ', $summary) : '')];
        if ($same) $lines[] = '(ทุกแถว: ' . implode(', ', $same) . ')';
        $lines[] = implode(' | ', $cols);
        $used = mb_strlen(implode("\n", $lines));
        foreach ($rows as $i => $r) {
            $line = implode(' | ', array_map(fn($c) => self::scalar(((array)$r)[$c] ?? null), $cols));
            if ($used + mb_strlen($line) + 40 > $limit) { $lines[] = '…(ตัดไป ' . (count($rows) - $i) . ' แถว — ข้อมูลจริงมีทั้งหมด ' . count($rows) . ' แถว ตามบรรทัดแรก อย่าสรุปจากเฉพาะแถวที่เห็น ใช้ตัวกรองของ tool เพื่อดูส่วนที่ต้องการ)'; break; }
            $lines[] = $line; $used += mb_strlen($line) + 1;
        }
        return implode("\n", $lines);
    }

    /**
     * จัดประวัติให้ไม่เกิน $budget token: ผล tool ล่าสุดได้พื้นที่มาก ของเก่าเหลือสั้น ๆ แล้วค่อยตัดรอบเก่าทิ้ง
     * @return array{0:array,1:int} [ข้อความ, token ที่ประมาณได้]
     */
    public static function fit(array $msgs, int $budget, bool $small): array
    {
        // ผล tool ของงานปัจจุบัน (หลังข้อความล่าสุดของผู้ใช้) ได้พื้นที่เต็ม — งานหลายขั้นต้องใช้ผลของขั้นก่อน ๆ
        // ผลของรอบสนทนาเก่าเท่านั้นที่ถูกย่อสั้น
        $msgs = array_values($msgs);
        $lastUser = 0;
        foreach ($msgs as $i => $m) if ($m['role'] === 'user') $lastUser = $i;
        $tiers = $small ? [[3500, 600], [2500, 300], [1600, 200], [1000, 150], [600, 100]] : [[12000, 2000], [6000, 800], [3000, 300], [1500, 200]];
        foreach ($tiers as [$recent, $old]) {
            $out = array_values($msgs);
            foreach ($out as $i => &$m) {
                unset($m['raw']);
                if ($m['role'] === 'tool') {
                    foreach ($m['results'] as &$r) $r['text'] = self::compact((string)$r['text'], $i > $lastUser ? $recent : $old);
                    unset($r);
                }
                if ($m['role'] === 'assistant' && $i !== array_key_last($out) && mb_strlen((string)($m['text'] ?? '')) > 1500) $m['text'] = mb_substr($m['text'], 0, 1500) . '…';
            }
            unset($m);
            // ตัดรอบเก่า (ตั้งแต่ข้อความผู้ใช้ถัดไป) จนพอดี — เก็บรอบล่าสุดไว้เสมอ
            $userIdx = array_keys(array_filter($out, fn($m) => $m['role'] === 'user'));
            $cut = 0;
            while (self::tokens(array_slice($out, $cut)) > $budget) {
                $next = null;
                foreach ($userIdx as $u) if ($u > $cut) { $next = $u; break; }
                if ($next === null) break;   // เหลือแค่รอบล่าสุดแล้ว
                $cut = $next;
            }
            $res = array_values(array_slice($out, $cut));
            $t = self::tokens($res);
            if ($t <= $budget) return [$res, $t];
        }
        return [$res, $t];
    }

    /** กลุ่ม tool ตาม prefix → คำที่บ่งบอก */
    private const GROUPS = [
        'unifi_'  => ['unifi', 'ยูนิไฟ', 'site', 'ไซต์', ' ap', 'ap ', 'access point', 'wifi', 'ไวไฟ', 'wi-fi', 'สวิตช์', 'switch', 'firmware', 'เฟิร์มแวร์', 'poe', 'อุปกรณ์เครือข่าย', 'client', 'มือถือต่อ', 'สัญญาณ', 'guest', 'ssid', 'วิทยุ', 'radio', 'tx power', 'กำลังส่ง', 'rssi', 'ช่องสัญญาณ', 'channel', 'mesh', 'data rate', '2.4', '5 ghz', '5ghz', 'rogue', 'รบกวน', 'ข้างเคียง', 'rf scan', 'สแกน', 'คลื่น', 'ระยะห่าง', 'ผังติดตั้ง', 'แปลน', 'จุดอับ', 'utilization', 'vlan', 'port profile', 'บล็อก', 'block'],
        'omada_'  => ['omada', 'โอมาดา', 'tp-link', 'site', ' ap', 'ap ', 'wifi', 'ไวไฟ', 'สวิตช์', 'switch'],
        'pve_'    => ['proxmox', 'pve', ' ve', 've ', 'vm', 'lxc', 'container', 'คอนเทนเนอร์', 'backup', 'แบ็กอัป', 'สำรอง', 'snapshot', 'node', 'โหนด', 'cpu', 'ram', 'memory', 'หน่วยความจำ', 'ดิสก์', 'disk', 'storage', 'เซิร์ฟเวอร์', 'server', 'เครื่องเสมือน', 'restore', 'กู้', 'clone', 'migrate', 'smart', 'guest agent', 'certificate', 'ใบรับรอง', 'subscription', 'reboot node', 'รีบูต'],
        'pf_'     => ['pfsense', 'firewall', 'ไฟร์วอลล์', 'dhcp', 'gateway', 'เกตเวย์', 'nat', 'port forward', 'vpn', 'arp', 'block', 'บล็อก', 'alias', 'route', 'เส้นทาง', 'wan', 'lan', 'อินเทอร์เน็ต', 'internet', 'dns', 'override', 'certificate', 'ใบรับรอง', 'carp', 'package', 'แพ็กเกจ', 'captive', 'portal', 'หน้าล็อกอิน', 'แขก', 'guest'],
        'mt_'     => ['mikrotik', 'ไมโครติก', 'routeros', 'router', 'เราเตอร์', 'crs', 'ccr', 'สวิตช์', 'switch', 'พอร์ต', 'port', 'vlan', 'bridge', 'poe', 'dhcp', 'arp', 'firewall', 'ไฟร์วอลล์', 'nat', 'route', 'เส้นทาง', 'wan', 'อินเทอร์เน็ต', 'internet', 'ping', 'traffic', 'แบนด์วิดท์', 'bandwidth', 'queue', 'hotspot', 'vpn', 'wireguard', 'mac', 'winbox', 'wifi', 'wireless', 'ไวไฟ', 'อุณหภูมิ', 'temperature', 'พัดลม', 'dns', 'scheduler', 'script', 'ppp', 'connection', 'service', 'telnet', 'ssh'],
        'sg_'     => ['cisco', 'ซิสโก้', 'sg350', 'sg250', 'sx350', 'core switch', 'สวิตช์', 'switch', 'พอร์ต', 'port', 'vlan', 'trunk', 'access', 'native', 'mac', 'lldp', 'cdp', 'spanning', 'stp', 'uplink', 'gi', 'running-config', 'save', 'บันทึก'],
        'radius_' => ['radius', 'เรเดียส', 'ผู้ใช้', 'user', 'ล็อกอิน', 'login', 'รหัสผ่าน', 'password', 'บัญชี', 'account', 'ออนไลน์อยู่', 'session', 'หมดอายุ', 'expire', 'กลุ่ม', 'group', 'ปริมาณ', 'usage', 'nas', 'แขก', 'โรงแรม', 'guest', 'hotel', 'captive', 'portal'],
    ];
    private const ACTION = ['ทีละ', 'เป็นชุด', 'อัตโนมัติ', 'รีสตาร์ท', 'restart', 'reboot', 'รีบูต', 'สั่ง', 'ลบ', 'delete', 'อัปเดต', 'อัพเดต', 'อัปเกรด', 'อัพเกรด', 'update', 'upgrade', 'snapshot', 'สแนปช็อต',
        'start', 'stop', 'shutdown', 'เปิดเครื่อง', 'ปิดเครื่อง', 'เพิ่ม', 'add', 'สร้าง', 'create', 'บล็อก', 'block', 'ปลด', 'unblock', 'เปลี่ยน', 'ตั้ง', 'set',
        'power', 'cycle', 'clone', 'migrate', 'ย้าย', 'ขยาย', 'resize', 'rollback', 'ย้อน', 'กะพริบ', 'กระพริบ', 'locate', 'อนุมัติ', 'authorize', 'ไล่', 'ทำต่อ'];

    /**
     * เลือก tool ที่เกี่ยวข้องกับข้อความ (ใช้กับโมเดลเล็ก) — ไม่เจอกลุ่มไหนเลยคืน null (ให้ผู้เรียกตัดสินใจ)
     * @param list<array{name:string,write:bool}> $tools
     */
    /** คำไทย/อังกฤษ → คำในชื่อหรือคำอธิบาย tool (ใช้ให้คะแนนความเกี่ยวข้อง) */
    private const TAGS = [
        'backup' => ['backup', 'แบ็กอัป', 'แบคอัพ', 'สำรอง', 'vzdump'], 'snapshot' => ['snapshot', 'สแนป'], 'disk' => ['ดิสก์', 'disk', 'smart', 'ฮาร์ดดิสก์'],
        'storage' => ['storage', 'พื้นที่', 'เต็ม'], 'update' => ['อัปเดต', 'อัพเดต', 'update', 'แพ็กเกจ', 'package', 'apt', 'firmware', 'เฟิร์มแวร์'],
        'task' => ['งาน', 'task', 'job'], 'log' => ['log', 'ล็อก', 'บันทึก', 'syslog'], 'firewall' => ['firewall', 'ไฟร์วอลล์'], 'network' => ['network', 'เครือข่าย', 'interface', 'bridge'],
        'status' => ['สถานะ', 'status', 'ปัญหา', 'ตรวจ', 'วิเคราะห์', 'ออฟไลน์', 'offline', 'ออนไลน์', 'online'],
        'since' => ['เมื่อไร', 'เมื่อใด', 'ตั้งแต่', 'ล่าสุด', 'หลุด', 'ล่ม', 'ดับ', 'since', 'last seen'], 'event' => ['log', 'เหตุการณ์', 'event', 'ประวัติ', 'history'], 'restart' => ['รีสตาร์ท', 'restart', 'reboot', 'รีบูต'],
        'client' => ['client', 'เครื่องลูก', 'ผู้ใช้', 'มือถือ', 'โน้ตบุ๊ก', 'mac', 'ip'], 'cpu' => ['cpu', 'ram', 'memory', 'หน่วยความจำ', 'load', 'ช้า'],
        'service' => ['service', 'เซอร์วิส', 'บริการ'], 'clone' => ['clone', 'โคลน'], 'migrate' => ['migrate', 'ย้าย'], 'restore' => ['restore', 'กู้'],
        'lxc' => ['lxc', 'container', 'คอนเทนเนอร์', 'ct '], 'user' => ['user', 'ผู้ใช้', 'บัญชี'], 'site' => ['site', 'ไซต์'], 'port' => ['port', 'พอร์ต', 'poe'],
    ];

    public static function route(array $tools, string $text, array $hintGroups = [], int $maxTokens = 0): ?array
    {
        $t = ' ' . mb_strtolower($text) . ' ';
        $groups = $hintGroups;
        foreach (self::GROUPS as $g => $words) foreach ($words as $w) if (str_contains($t, $w)) { $groups[$g] = true; break; }
        if (!$groups) return null;
        $act = false;
        foreach (self::ACTION as $w) if (str_contains($t, $w)) { $act = true; break; }
        $out = array_values(array_filter($tools, function ($x) use ($groups, $act) {
            $n = $x['name'];
            if ($n === 'wifi_find_client') return isset($groups['unifi_']) || isset($groups['omada_']);
            if ($n === 'diagnose_user') return isset($groups['radius_']);
            foreach ($groups as $g => $_) if (str_starts_with($n, $g === 'unifi_' ? 'unifi_' : $g)) return $act || empty($x['write']) || str_ends_with($n, '_wait_device');
            return false;
        }));
        if (!$out) return null;
        if ($maxTokens > 0 && self::tokens($out) > $maxTokens) $out = self::rank($out, $t, $maxTokens);
        return $out;
    }

    /** เลือก tool ที่ตรงคำถามที่สุดจนเต็มงบ token (tool พื้นฐานอย่าง *_hosts / รายการ / สถานะ ได้คะแนนเริ่มต้น) */
    private static function rank(array $tools, string $t, int $maxTokens): array
    {
        $tags = [];
        foreach (self::TAGS as $tag => $words) foreach ($words as $w) if (str_contains($t, $w)) { $tags[] = $tag; break; }
        $scored = [];
        foreach ($tools as $i => $x) {
            $hay = mb_strtolower($x['name'] . ' ' . $x['description']);
            $score = 0;
            foreach ($tags as $tag) foreach (self::TAGS[$tag] as $w) if (str_contains($hay, $w)) { $score += 3; break; }
            if (preg_match('/_(hosts|consoles|controllers|sites|nodes|list_guests|devices|clients)$/', $x['name'])) $score += 2;
            if (str_ends_with($x['name'], '_wait_device')) $score += 1;
            if (!empty($x['write'])) $score -= 1;
            $scored[] = [$score, $i, $x];
        }
        usort($scored, fn($a, $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        $out = []; $used = 0;
        foreach ($scored as [, , $x]) {
            $tk = self::tokens($x);
            if ($out && ($used + $tk > $maxTokens || count($out) >= 14)) continue;   // โมเดลเล็กเลือกแม่นขึ้นเมื่อมีตัวเลือกน้อย
            $out[] = $x; $used += $tk;
        }
        // tool รีสตาร์ท/อัปเดตต้องมีตัวรอคู่กัน
        $names = array_column($out, 'name');
        foreach ($tools as $x) if (str_ends_with($x['name'], '_wait_device') && !in_array($x['name'], $names, true)
            && array_filter($names, fn($n) => str_starts_with($n, explode('_', $x['name'])[0] . '_') && preg_match('/restart|reboot|upgrade|power_cycle/', $n))) $out[] = $x;
        return $out;
    }

    /** กลุ่มของ tool ที่ใช้ล่าสุดในห้อง (ใช้ต่อเนื่องเมื่อผู้ใช้ถามต่อโดยไม่บอกระบบ) */
    public static function recentGroups(array $msgs): array
    {
        $g = [];
        foreach (array_reverse($msgs) as $m) {
            foreach ($m['calls'] ?? [] as $c) foreach (array_keys(self::GROUPS) as $p) if (str_starts_with($c['name'], $p)) $g[$p] = true;
            if ($g) break;
        }
        return $g;
    }
}
