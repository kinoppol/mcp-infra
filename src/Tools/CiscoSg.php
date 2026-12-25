<?php
namespace Mcp\Tools;

use Mcp\Config;

/**
 * สวิตช์ Cisco Small Business ตระกูล Sx250/Sx350/Sx550 (เช่น SG350-28) — ผ่าน SSH + CLI
 *
 * หน้าเว็บของสวิตช์ใช้กับ tool ไม่ได้ (หน้าแก้ไขเป็น popup ใน iframe, URL มี session token) จึงใช้ CLI:
 *   ssh -tt ด้วย key (ไม่ถามรหัสผ่าน) → ส่งคำสั่งทีละบรรทัดเมื่อเห็น prompt → ตัดผลของแต่ละคำสั่งตามตำแหน่งที่ส่ง
 * firmware 2.5.x รองรับเฉพาะ KEX/host key แบบเก่า (diffie-hellman-group14-sha1, ssh-rsa) จึงเปิดไว้เฉพาะการเชื่อมต่อนี้
 *
 * config: 'CISCO_SWITCHES' => ['core' => ['url' => 'ssh://10.0.0.6', 'username' => 'mcp', 'ssh_key' => '/var/www/mcp/logs/cisco_sg_rsa'], ...]
 *   ssh_key เว้นว่าง = <root>/logs/cisco_sg_rsa
 * ฝั่งสวิตช์ (ครั้งเดียว): username mcp privilege 15 password …, ip ssh pubkey-auth auto-login,
 *   crypto key pubkey-chain ssh / user-key mcp rsa / key-string row <public key> — ดู docs/cisco-sg.md
 */
final class CiscoSg
{
    /** prompt ของ CLI เช่น "SW-CORE-SITE1#" หรือ "SW-CORE-SITE1(config-if)#" */
    private const PROMPT = '/(?:^|\n)[A-Za-z0-9._-]{1,58}(?:\([a-z0-9-]+\))?[#>] ?$/';
    private const ASK_YN = '/\(Y\/N\)\s*\[(?:\e\[[0-9;]*m)?[YN](?:\e\[[0-9;]*m)?\]\s*\?[^\n]*$/i';   // ค่าเริ่มต้น [N] มีรหัสสี ANSI (ตัวหนา) ครอบ
    private const MORE = '/More: <space>.*$/';

    private array $hosts;

    public function __construct(private Config $c)
    {
        $this->hosts = self::hosts($c);
    }

    public static function hosts(Config $c): array
    {
        $out = [];
        foreach ((array)$c->get('CISCO_SWITCHES', []) as $name => $h) {
            if (!is_array($h) || empty($h['url'])) continue;
            $url = rtrim((string)$h['url'], '/');
            $u = parse_url(str_contains($url, '://') ? $url : 'ssh://' . $url) ?: [];
            $key = trim((string)($h['ssh_key'] ?? ''));
            $out[(string)$name] = ['url' => $url, 'host' => (string)($u['host'] ?? ''), 'port' => (int)($u['port'] ?? 22),
                'username' => (string)($h['username'] ?? ($u['user'] ?? 'mcp')) ?: 'mcp',
                'ssh_key' => $key !== '' ? $key : $c->root . '/logs/cisco_sg_rsa', 'root' => $c->root];
        }
        return $out;
    }

    /** public key (base64 ส่วนเดียว สำหรับใส่ในสวิตช์) จากไฟล์ private key — null ถ้าอ่านไม่ได้ */
    public static function publicKey(string $path): ?string
    {
        if (!is_file($path) || !\Mcp\Admin\Env::procAvailable()) return null;
        $r = \Mcp\Admin\Env::run(['ssh-keygen', '-y', '-f', $path], 10);
        return $r['code'] === 0 && preg_match('/^ssh-rsa (\S+)/m', $r['out'], $m) ? $m[1] : null;
    }

    // ---------------------------------------------------------------- SSH/CLI
    /** argv ของ ssh — เปิด algorithm เก่าเฉพาะการเชื่อมต่อนี้ */
    private static function argv(array $h): array
    {
        if ($h['host'] === '' || !preg_match('/^[A-Za-z0-9.:_-]+$/', $h['host'])) throw new \InvalidArgumentException('host ของสวิตช์ไม่ถูกต้อง');
        if (!preg_match('/^[A-Za-z0-9._-]{1,32}$/', $h['username'])) throw new \InvalidArgumentException('username ของสวิตช์ไม่ถูกต้อง');
        if (!is_file($h['ssh_key'])) throw new \RuntimeException("ไม่พบไฟล์ SSH key: {$h['ssh_key']} — กด แก้ไข ที่หน้า อุปกรณ์เครือข่าย แล้ววาง private key ในช่อง Private key (docs/cisco-sg.md)");
        return ['ssh', '-tt', '-i', $h['ssh_key'], '-p', (string)$h['port'],
            '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=8', '-o', 'LogLevel=ERROR', '-o', 'ServerAliveInterval=10',
            '-o', 'StrictHostKeyChecking=accept-new', '-o', 'UserKnownHostsFile=' . $h['root'] . '/logs/known_hosts',
            '-o', 'KexAlgorithms=+diffie-hellman-group14-sha1,diffie-hellman-group-exchange-sha1',
            '-o', 'HostKeyAlgorithms=+ssh-rsa', '-o', 'PubkeyAcceptedAlgorithms=+ssh-rsa',
            $h['username'] . '@' . $h['host']];
    }

    /**
     * รันชุดคำสั่ง CLI แบบโต้ตอบ: รอ prompt แล้วส่งบรรทัดถัดไป
     * @param list<string> $lines
     * @param bool $answerYes ตอบ Y ให้คำถาม (Y/N) เช่นของ write memory — ปิดไว้ = ตอบ N
     * @return list<array{cmd:string,out:string}>
     */
    public static function run(array $h, array $lines, int $timeout = 60, bool $answerYes = false): array
    {
        if (!\Mcp\Admin\Env::procAvailable()) throw new \RuntimeException('proc_open ถูกปิดใน php.ini จึงใช้ SSH ไม่ได้');
        foreach ($lines as $l) if (preg_match('/[\r\n]/', $l)) throw new \InvalidArgumentException('คำสั่งต้องเป็นบรรทัดเดียว');
        $lines = array_merge(['terminal datadump', 'terminal width 0'], array_values($lines), ['exit']);
        @set_time_limit($timeout + 30);

        // stdout ลงไฟล์ แล้วอ่านส่วนที่เพิ่ม (pipe แบบ non-blocking ใช้ไม่ได้บน Windows)
        $tmp = tempnam(sys_get_temp_dir(), 'sg');
        $proc = @proc_open(self::argv($h), [0 => ['pipe', 'r'], 1 => ['file', $tmp, 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($proc)) { @unlink($tmp); throw new \RuntimeException('เริ่ม ssh ไม่ได้ — ติดตั้ง OpenSSH client แล้วหรือยัง'); }

        $buf = ''; $pos = 0; $sent = []; $i = 0; $from = 0; $nudged = false; $last = microtime(true); $deadline = microtime(true) + $timeout; $err = null;
        try {
            while (true) {
                clearstatcache(true, $tmp);
                $chunk = (string)@file_get_contents($tmp, false, null, $pos);
                if ($chunk !== '') { $pos += strlen($chunk); $buf .= str_replace("\r", '', $chunk); $last = microtime(true); }
                $st = proc_get_status($proc);
                if (!$st['running']) break;
                if (microtime(true) > $deadline) { $err = "หมดเวลา ($timeout วินาที)"; break; }
                $tail = substr($buf, max($from, strlen($buf) - 300));   // เฉพาะสิ่งที่มาหลังคำสั่งล่าสุด
                if (preg_match('/User ?Name:\s*$|Password:\s*$/i', $tail)) { $err = 'สวิตช์ถามชื่อผู้ใช้/รหัสผ่านใน CLI — ต้องตั้ง "ip ssh pubkey-auth auto-login" (docs/cisco-sg.md)'; break; }
                if (preg_match(self::MORE, $tail)) { fwrite($pipes[0], ' '); $buf = preg_replace(self::MORE, '', $buf); $from = strlen($buf); continue; }
                if (preg_match(self::ASK_YN, $tail)) { fwrite($pipes[0], ($answerYes ? "Y" : "N")); fflush($pipes[0]); usleep(300000); fwrite($pipes[0], "\n"); fflush($pipes[0]); $buf .= "\n"; $from = strlen($buf); continue; }
                if ($i < count($lines) && preg_match(self::PROMPT, $tail)) {
                    $sent[] = [$lines[$i], strlen($buf)];
                    fwrite($pipes[0], $lines[$i] . "\n"); fflush($pipes[0]);
                    $i++;
                    $from = strlen($buf);   // prompt ที่จะนับต้องมาหลังจุดนี้ (สวิตช์ยังไม่ทันตอบ)
                    $nudged = false; $last = microtime(true);
                    continue;
                }
                // สวิตช์เงียบเกิน 8 วินาที (บางครั้ง prompt หาย) → ส่ง Enter หนึ่งครั้งให้แสดง prompt ใหม่
                if (!$nudged && $sent && microtime(true) - $last > 8) { fwrite($pipes[0], "\n"); $nudged = true; }
                usleep(60000);
            }
        } finally {
            @fclose($pipes[0]);
            if (proc_get_status($proc)['running']) \Mcp\Admin\Env::kill($proc);
            $code = proc_close($proc);
            clearstatcache(true, $tmp);
            $rest = (string)@file_get_contents($tmp, false, null, $pos);
            $buf .= str_replace("\r", '', $rest);
            @unlink($tmp);
        }
        $buf = \Mcp\Admin\Env::clean($buf, 400000);
        if (!$sent) {
            $msg = trim($buf) !== '' ? trim(mb_substr($buf, 0, 500)) : "ssh จบด้วยรหัส $code";
            if (str_contains($msg, 'no matching')) $msg .= ' — OpenSSH ฝั่ง MCP ไม่รองรับ algorithm ของสวิตช์';
            elseif (str_contains($msg, 'Permission denied')) $msg .= ' — สวิตช์ไม่รับ key นี้: ตรวจ user-key/ip ssh pubkey-auth (docs/cisco-sg.md)';
            throw new \RuntimeException($err ? "$err: $msg" : "เข้า CLI ของสวิตช์ไม่ได้: $msg");
        }
        $out = [];
        foreach ($sent as $k => [$cmd, $at]) {
            if ($k < 2 || $cmd === 'exit') continue;   // terminal datadump / width
            $end = $sent[$k + 1][1] ?? strlen($buf);
            $o = substr($buf, $at, $end - $at);
            $o = preg_replace('/^[^\n]*\n?/', '', $o, 1);                     // บรรทัดที่สวิตช์ echo คำสั่ง
            $o = preg_replace('/\n?[A-Za-z0-9._-]{1,58}(?:\([a-z0-9-]+\))?[#>] ?$/', '', $o);   // prompt ท้าย
            $out[] = ['cmd' => $cmd, 'out' => rtrim((string)$o)];
        }
        if ($err && $i < count($lines)) throw new \RuntimeException("$err — ส่งได้ถึงคำสั่ง: " . end($sent)[0] . ' · ข้อความล่าสุดจากสวิตช์: ' . trim(mb_substr($buf, -200)));
        return $out;
    }

    /** บรรทัดที่ CLI แจ้ง error ("% ...") ของแต่ละคำสั่ง */
    private static function errors(array $res): array
    {
        $e = [];
        foreach ($res as $r) foreach (explode("\n", $r['out']) as $l) if (preg_match('/^\s*% ?\S/', $l)) $e[] = $r['cmd'] . ' → ' . trim($l);
        return $e;
    }

    public static function test(array $h): string
    {
        $r = self::run($h, ['show version', 'show system'], 30);
        $v = self::kv($r[0]['out']); $s = self::kv($r[1]['out']);
        return 'SSH CLI · ' . ($s['System Name'] ?? '?') . ' · ' . ($s['System Description'] ?? '') . ' · firmware ' . ($v['Version'] ?? $v['SW version'] ?? '?')
            . ' · uptime ' . ($s['System Up Time (days,hour:min:sec)'] ?? $s['System Up Time'] ?? '?');
    }

    // ---------------------------------------------------------------- parsers
    /** "Key: value" → array (คีย์ซ้ำใช้ค่าแรก) */
    public static function kv(string $text): array
    {
        $o = [];
        foreach (explode("\n", $text) as $l) {
            if (preg_match('/^\s*([^:\n(]{2,60}?(?:\s*\([^)\n]*\))?)\s*:\s+(.*\S)\s*$/', $l, $m) && !isset($o[$m[1]])) $o[$m[1]] = $m[2];
        }
        return $o;
    }

    /**
     * ตารางแบบความกว้างคงที่ที่มีเส้นคั่น "---- -----" — ใช้ตำแหน่งของเส้นคั่นเป็นคอลัมน์
     * แถวที่คอลัมน์แรกว่างถือเป็นบรรทัดต่อของแถวก่อน (เช่นรายการพอร์ตที่ยาว)
     * @return list<array<string,string>>
     */
    public static function table(string $text): array
    {
        $lines = explode("\n", $text);
        foreach ($lines as $idx => $l) {
            if (!preg_match('/^\s*-{2,}(\s+-{2,})+\s*$/', $l)) continue;
            preg_match_all('/-+/', $l, $m, PREG_OFFSET_CAPTURE);
            $cols = array_map(fn($x) => [$x[1], strlen($x[0])], $m[0]);
            $n = count($cols);
            $span = function (string $s, int $c) use ($cols, $n): string {
                $start = $cols[$c][0];
                $end = $c + 1 < $n ? $cols[$c + 1][0] : PHP_INT_MAX;
                return trim((string)substr($s, $start, $end === PHP_INT_MAX ? null : $end - $start));
            };
            // หัวตาราง: รวมทุกบรรทัดที่ไม่ว่างเหนือเส้นคั่น (หัวบางตารางแยก 2 บรรทัด)
            $head = array_fill(0, $n, '');
            for ($j = $idx - 1; $j >= 0 && $j >= $idx - 3 && trim($lines[$j]) !== ''; $j--) {
                for ($c = 0; $c < $n; $c++) $head[$c] = trim($span($lines[$j], $c) . ' ' . $head[$c]);
            }
            $head = array_map(fn($x, $c) => $x !== '' ? strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $x)) : "col$c", $head, array_keys($head));
            $rows = [];
            for ($j = $idx + 1; $j < count($lines); $j++) {
                $l = $lines[$j];
                if (trim($l) === '') { if ($rows) break; continue; }
                $cells = [];
                for ($c = 0; $c < $n; $c++) $cells[$head[$c]] = $span($l, $c);
                if ($rows && $cells[$head[0]] === '') {
                    $last = &$rows[count($rows) - 1];
                    foreach ($cells as $k => $v) if ($v !== '') $last[$k] = $last[$k] === '' ? $v : (str_ends_with($last[$k], ',') ? $last[$k] . $v : $last[$k] . ' ' . $v);
                    unset($last);
                    continue;
                }
                $rows[] = $cells;
            }
            return $rows;
        }
        return [];
    }

    /** ซ่อนรหัสผ่าน/hash/community/key ใน config */
    public static function redact(string $cfg): string
    {
        return preg_replace('/^(\s*(?:username \S+|enable\b.*?|snmp-server community|key-string row|.*\bpassword))\s.*$/mi', '$1 ******', $cfg);
    }

    // ---------------------------------------------------------------- validation
    public static function port(string $s): string
    {
        $s = trim($s);
        if (!preg_match('/^(gi|te|fa|po|GigabitEthernet|TenGigabitEthernet|FastEthernet|Port-channel)\s?\d+(\/\d+){0,2}$/i', $s)) {
            throw new \InvalidArgumentException('ชื่อพอร์ตไม่ถูกต้อง เช่น gi26, te1, Po1');
        }
        return str_replace(' ', '', $s);
    }

    private static function vlanList(string $s): string
    {
        $s = str_replace(' ', '', trim($s));
        if (!preg_match('/^\d{1,4}(-\d{1,4})?(,\d{1,4}(-\d{1,4})?)*$/', $s)) throw new \InvalidArgumentException('รายการ VLAN ต้องเป็นเช่น 10,20,30-40');
        foreach (preg_split('/[,-]/', $s) as $v) if ((int)$v < 1 || (int)$v > 4094) throw new \InvalidArgumentException('VLAN ต้องอยู่ระหว่าง 1–4094');
        return $s;
    }

    private static function vlan(mixed $v): int
    {
        $v = (int)$v;
        if ($v < 1 || $v > 4094) throw new \InvalidArgumentException('VLAN ต้องอยู่ระหว่าง 1–4094');
        return $v;
    }

    /** ข้อความที่ใส่ใน description/name: ตัดอักขระที่ CLI ตีความ (?, ", ขึ้นบรรทัดใหม่) */
    private static function text(string $s, int $max): string
    {
        $s = trim(preg_replace('/[^\x20-\x7E]|[?"]/', '', $s));
        if ($s === '') throw new \InvalidArgumentException('ต้องเป็นตัวอักษรภาษาอังกฤษ/ตัวเลข (CLI ของสวิตช์รับเฉพาะ ASCII)');
        return mb_substr($s, 0, $max);
    }

    // ---------------------------------------------------------------- helpers
    private function pick(array $a): string { return NetHosts::pick($this->hosts, $a, 'switch', 'Cisco SG'); }

    /** รันคำสั่ง show กับทุกเครื่องเป้าหมาย แล้วแปลงผลด้วย $map(ผลของแต่ละคำสั่ง) */
    private function each(array $a, array $cmds, callable $map): array
    {
        return NetHosts::each(NetHosts::targets($this->hosts, $a, 'switch', 'Cisco SG'), 'switch',
            fn($s) => $map(array_column(self::run($this->hosts[$s], $cmds), 'out')));
    }

    /** ค่าปัจจุบันของพอร์ต (ใช้ในแผนก่อนแก้ และกันแก้ uplink) */
    private function portInfo(string $sw, string $port): array
    {
        [$sp, $desc] = array_column(self::run($this->hosts[$sw], ["show interfaces switchport $port", "show interfaces description $port"]), 'out');
        $k = self::kv($sp);
        $d = self::table($desc)[0] ?? [];
        return ['port' => $port, 'description' => (string)($d['description'] ?? ''), 'mode' => $k['Administrative Mode'] ?? '',
            'access_vlan' => $k['Access Mode VLAN'] ?? '', 'native_vlan' => $k['Trunking Native Mode VLAN'] ?? '',
            'trunk_vlans' => trim(preg_replace('/\s+[\d,\-]+\s*\(Inactive\).*/s', '', $k['Trunking VLANs'] ?? ''))];
    }

    private static function isUplink(array $info): bool
    {
        return (bool)preg_match('/uplink|core|pfsense|router|gateway|wan/i', $info['description']);
    }

    /** รันคำสั่งแก้ไขใน configure terminal → error ของ CLI = ล้มเหลว · save = write memory ต่อท้าย */
    private function apply(string $sw, array $cfgLines, bool $save): array
    {
        $lines = array_merge(['configure terminal'], $cfgLines, ['end']);
        if ($save) $lines[] = 'write memory';
        $res = self::run($this->hosts[$sw], $lines, 90, $save);
        if ($e = self::errors($res)) throw new \RuntimeException('สวิตช์ไม่รับคำสั่ง: ' . implode(' · ', $e) . ($save ? '' : ' (ยังไม่ได้ save)'));
        return ['switch' => $sw, 'commands' => $cfgLines, 'saved' => $save,
            'note' => $save ? 'บันทึกลง startup-config แล้ว' : 'มีผลทันทีแต่ยังไม่ได้ save — เรียก sg_save เมื่อตรวจแล้ว ไม่อย่างนั้นหายเมื่อรีบูต'];
    }

    /** บรรทัดที่ running-config ต่างจาก startup-config (ยังไม่ได้ save) */
    private function unsaved(string $sw): array
    {
        [$run, $start] = array_column(self::run($this->hosts[$sw], ['show running-config', 'show startup-config'], 90), 'out');
        $norm = fn($t) => array_values(array_filter(array_map('rtrim', explode("\n", $t)), fn($l) => trim($l) !== '' && !str_starts_with(trim($l), '!')));
        $r = $norm($run); $s = $norm($start);
        $hide = fn(array $l) => array_values(array_map([self::class, 'redact'], $l));
        return ['switch' => $sw, 'only_in_running' => $hide(array_diff($r, $s)), 'only_in_startup' => $hide(array_diff($s, $r)),
            'saved' => !array_diff($r, $s) && !array_diff($s, $r)];
    }

    // ---------------------------------------------------------------- tools
    public function tools(): array
    {
        $names = NetHosts::names($this->hosts);
        $one = ['switch' => ['string', "ชื่อสวิตช์ Cisco: $names (มีเครื่องเดียวไม่ต้องระบุ)", false]];
        $all = ['switch' => ['string', "ชื่อสวิตช์ Cisco: $names (ไม่ระบุ = ทุกเครื่อง)", false]];
        $search = ['search' => ['string', 'คำค้น (ไม่ใส่ = ทั้งหมด)', false]];
        $save = ['save' => ['boolean', 'บันทึกลง startup-config ทันที (ค่าเริ่มต้น false — เรียก sg_save ทีหลังได้)', false]];
        $portP = ['port' => ['string', 'ชื่อพอร์ต เช่น gi26, te1, Po1', true]];
        $filter = fn(array $rows, array $a) => NetHosts::filter($rows, (string)($a['search'] ?? ''));

        return [
            // ======================================================== อ่าน
            ['name' => 'sg_hosts', 'write' => false, 'description' => 'รายชื่อสวิตช์ Cisco SG (Sx250/Sx350/Sx550) ที่ตั้งค่าไว้ — ใช้เป็นค่า switch ของ tool sg_* อื่น',
             'fn' => fn() => array_map(fn($n, $h) => ['switch' => $n, 'host' => $h['host'], 'username' => $h['username']], array_keys($this->hosts), $this->hosts)],

            ['name' => 'sg_system', 'write' => false,
             'description' => 'สถานะสวิตช์ Cisco SG: ชื่อ, รุ่น, firmware (active/inactive image), uptime, เวลา/SNTP, CPU, อุณหภูมิ/พัดลม',
             'params' => $all,
             'fn' => fn($a) => $this->each($a, ['show system', 'show version', 'show clock detail', 'show cpu utilization', 'show env all'], function ($o) {
                 $s = self::kv($o[0]); $v = self::kv($o[1]);
                 return [['name' => $s['System Name'] ?? '', 'description' => $s['System Description'] ?? '', 'location' => $s['System Location'] ?? '',
                     'uptime' => $s['System Up Time (days,hour:min:sec)'] ?? $s['System Up Time'] ?? '', 'mac' => $s['System MAC Address'] ?? '',
                     'firmware' => $v['Version'] ?? $v['SW version'] ?? '', 'version_detail' => trim($o[1]),
                     'clock' => trim($o[2]), 'cpu' => trim($o[3]), 'environment' => trim($o[4])]];
             })],

            ['name' => 'sg_interfaces', 'write' => false,
             'description' => 'พอร์ตของสวิตช์ Cisco SG: up/down, ความเร็ว (100M/1G), duplex, description — ใช้หาพอร์ตที่ต่อได้ช้ากว่าที่ควร',
             'params' => $all + $search + ['up_only' => ['boolean', 'เฉพาะพอร์ตที่ลิงก์ขึ้น', false]],
             'fn' => function ($a) use ($filter) {
                 $r = $this->each($a, ['show interfaces status', 'show interfaces description'], function ($o) {
                     $desc = [];
                     foreach (self::table($o[1]) as $d) $desc[$d['port'] ?? ''] = $d['description'] ?? '';
                     return array_map(fn($p) => ['port' => $p['port'] ?? '', 'type' => $p['type'] ?? '', 'link' => $p['link_state'] ?? '',
                         'speed' => $p['speed'] ?? '', 'duplex' => $p['duplex'] ?? '', 'description' => $desc[$p['port'] ?? ''] ?? ''],
                         array_values(array_filter(self::table($o[0]), fn($p) => ($p['port'] ?? '') !== '')));
                 });
                 $f = fn($rows) => array_values(array_filter($filter($rows, $a), fn($p) => empty($a['up_only']) || strcasecmp($p['link'] ?? '', 'Up') === 0));
                 isset($r['items']) ? $r['items'] = $f($r['items']) : $r = $f($r);
                 return $r;
             }],

            ['name' => 'sg_vlans', 'write' => false,
             'description' => 'VLAN ของสวิตช์ Cisco SG: เลข, ชื่อ, พอร์ต tagged/untagged · ระบุ port = โหมด (access/trunk), native VLAN, VLAN ที่ผ่านพอร์ตนั้น',
             'params' => $all + ['port' => ['string', 'ดูเฉพาะพอร์ต เช่น gi26', false]],
             'fn' => function ($a) {
                 if (!empty($a['port'])) { $sw = $this->pick($a); return ['switch' => $sw] + $this->portInfo($sw, self::port((string)$a['port'])); }
                 return $this->each($a, ['show vlan'], fn($o) => array_map(fn($v) => ['vlan' => $v['vlan'] ?? '', 'name' => $v['name'] ?? '',
                     'tagged' => $v['tagged_ports'] ?? '', 'untagged' => $v['untagged_ports'] ?? '', 'created_by' => $v['created_by'] ?? ''], self::table($o[0])));
             }],

            ['name' => 'sg_mac_table', 'write' => false,
             'description' => 'ตาราง MAC ของสวิตช์ Cisco SG: MAC → พอร์ต/VLAN — ใช้หาว่าเครื่อง/AP/สวิตช์ตัวอื่นต่ออยู่พอร์ตไหน',
             'params' => $all + ['mac' => ['string', 'MAC ที่ต้องการหา (รูปแบบใดก็ได้)', false], 'port' => ['string', 'เฉพาะพอร์ต เช่น gi28', false],
                 'vlan' => ['integer', 'เฉพาะ VLAN', false]],
             'fn' => function ($a) {
                 $cmd = 'show mac address-table';
                 if (!empty($a['vlan'])) $cmd .= ' vlan ' . self::vlan($a['vlan']);
                 elseif (!empty($a['port'])) $cmd .= ' interface ' . self::port((string)$a['port']);
                 $r = $this->each($a, [$cmd], fn($o) => array_map(fn($m) => ['vlan' => $m['vlan'] ?? '', 'mac' => $m['mac_address'] ?? '', 'port' => $m['port'] ?? '',
                     'type' => $m['type'] ?? ''], self::table($o[0])));
                 $q = (string)($a['mac'] ?? '');
                 if ($q !== '') isset($r['items']) ? $r['items'] = NetHosts::filter($r['items'], $q) : $r = NetHosts::filter($r, $q);
                 return $r;
             }],

            ['name' => 'sg_neighbors', 'write' => false,
             'description' => 'อุปกรณ์ข้างเคียงที่สวิตช์ Cisco SG เห็นผ่าน LLDP/CDP (ชื่อ, รุ่น, พอร์ตที่ต่อ, native VLAN ของ CDP) — ใช้ไล่ topology และหาต้นเหตุ NATIVE_VLAN_MISMATCH',
             'params' => $all,
             'fn' => fn($a) => $this->each($a, ['show lldp neighbors', 'show cdp neighbors detail'], fn($o) => [['lldp' => self::table($o[0]), 'cdp_detail' => trim($o[1])]])],

            ['name' => 'sg_stp', 'write' => false,
             'description' => 'Spanning Tree ของสวิตช์ Cisco SG: โหมด, root bridge, priority, สถานะ/บทบาทของแต่ละพอร์ต — ใช้หา loop หรือพอร์ตที่ถูกบล็อก',
             'params' => $all,
             'fn' => fn($a) => $this->each($a, ['show spanning-tree'], fn($o) => [['spanning_tree' => trim($o[0])]])],

            ['name' => 'sg_log', 'write' => false,
             'description' => 'log ของสวิตช์ Cisco SG (ล่าสุดก่อน) — ค้นคำได้ เช่น "link", "MISMATCH", "gi15", "login"',
             'params' => $one + $search + ['limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 50, สูงสุด 500)', false]],
             'fn' => function ($a) {
                 $sw = $this->pick($a);
                 $out = self::run($this->hosts[$sw], ['show logging'])[0]['out'];
                 $rows = array_values(array_filter(array_map('trim', explode("\n", $out)), fn($l) => preg_match('/^\d{1,2}-[A-Za-z]{3}-\d{4}|%[A-Z0-9_-]+-[A-Z]-/', $l)));
                 $q = trim((string)($a['search'] ?? ''));
                 if ($q !== '') $rows = array_values(array_filter($rows, fn($l) => stripos($l, $q) !== false));
                 return ['switch' => $sw, 'lines' => array_slice($rows, 0, max(1, min(500, (int)($a['limit'] ?? 50))))];
             }],

            ['name' => 'sg_config', 'write' => false,
             'description' => 'running-config ของสวิตช์ Cisco SG (ทั้งหมดหรือเฉพาะพอร์ต) · unsaved=true = แสดงเฉพาะบรรทัดที่ต่างจาก startup-config (ยังไม่ได้ save)',
             'params' => $one + ['port' => ['string', 'เฉพาะพอร์ต เช่น gi26', false], 'unsaved' => ['boolean', 'เทียบกับ startup-config', false]],
             'fn' => function ($a) {
                 $sw = $this->pick($a);
                 if (!empty($a['unsaved'])) return $this->unsaved($sw);
                 $cmd = !empty($a['port']) ? 'show running-config interface ' . self::port((string)$a['port']) : 'show running-config';
                 $cfg = self::run($this->hosts[$sw], [$cmd], 90)[0]['out'];
                 return ['switch' => $sw, 'config' => self::redact($cfg)];
             }],

            ['name' => 'sg_show', 'write' => false,
             'description' => 'รันคำสั่ง show ใดก็ได้บนสวิตช์ Cisco SG (อ่านอย่างเดียว) เช่น "show interfaces counters gi5", "show ip interface", "show fiber-ports optical-transceiver" — ใช้เมื่อ tool sg_* อื่นไม่ครอบคลุม',
             'params' => $one + ['command' => ['string', 'คำสั่งที่ขึ้นต้นด้วย show (บรรทัดเดียว)', true]],
             'fn' => function ($a) {
                 $sw = $this->pick($a);
                 $cmd = trim(preg_replace('/\s+/', ' ', (string)$a['command']));
                 if (!preg_match('/^show [\x20-\x7E]{1,200}$/i', $cmd)) throw new \InvalidArgumentException('ต้องเป็นคำสั่ง show บรรทัดเดียว (ASCII)');
                 if (preg_match('/\b(passwords?|crypto|key)\b/i', $cmd)) throw new \InvalidArgumentException('คำสั่งนี้แสดงข้อมูลลับ — ไม่อนุญาต');
                 $out = self::run($this->hosts[$sw], [$cmd], 90)[0]['out'];
                 return ['switch' => $sw, 'command' => $cmd, 'output' => $out, 'errors' => self::errors([['cmd' => $cmd, 'out' => $out]])];
             }],

            // ======================================================== แก้ไข
            ['name' => 'sg_vlan_add', 'write' => true,
             'description' => 'สร้าง VLAN บนสวิตช์ Cisco SG (หรือเปลี่ยนชื่อ VLAN ที่มีอยู่) — ยังไม่มีพอร์ตไหนอยู่ใน VLAN นี้จนกว่าจะใช้ sg_port_vlan',
             'params' => $one + ['vlan' => ['integer', 'เลข VLAN 2–4094', true], 'name' => ['string', 'ชื่อ VLAN (ASCII) เช่น PALAN', false]] + $save,
             'preview' => function ($a) {
                 $sw = $this->pick($a); $v = self::vlan($a['vlan']);
                 $cur = array_values(array_filter(self::table(self::run($this->hosts[$sw], ['show vlan'])[0]['out']), fn($x) => ($x['vlan'] ?? '') === (string)$v));
                 return ['switch' => $sw, 'vlan' => $v, 'exists' => (bool)$cur, 'current' => $cur[0] ?? null, 'new_name' => isset($a['name']) ? self::text((string)$a['name'], 32) : null];
             },
             'fn' => function ($a) {
                 $sw = $this->pick($a); $v = self::vlan($a['vlan']);
                 if ($v === 1) throw new \InvalidArgumentException('VLAN 1 มีอยู่แล้วเสมอ');
                 $lines = ['vlan database', "vlan $v", 'exit'];
                 if (isset($a['name']) && trim((string)$a['name']) !== '') array_push($lines, "interface vlan $v", 'name ' . self::text((string)$a['name'], 32), 'exit');
                 return $this->apply($sw, $lines, !empty($a['save']));
             }],

            ['name' => 'sg_vlan_remove', 'write' => true,
             'description' => 'ลบ VLAN ออกจากสวิตช์ Cisco SG — พอร์ตที่ใช้ VLAN นี้จะส่ง VLAN นี้ไม่ได้ทันที (ตรวจด้วย sg_vlans ก่อน)',
             'params' => $one + ['vlan' => ['integer', 'เลข VLAN', true]] + $save,
             'preview' => function ($a) {
                 $sw = $this->pick($a); $v = self::vlan($a['vlan']);
                 $cur = array_values(array_filter(self::table(self::run($this->hosts[$sw], ['show vlan'])[0]['out']), fn($x) => ($x['vlan'] ?? '') === (string)$v));
                 return ['switch' => $sw, 'vlan' => $v, 'current' => $cur[0] ?? 'ไม่มี VLAN นี้', 'warning' => $cur && (($cur[0]['tagged_ports'] ?? '') . ($cur[0]['untagged_ports'] ?? '')) !== '' ? 'มีพอร์ตใช้ VLAN นี้อยู่' : null];
             },
             'fn' => function ($a) {
                 $sw = $this->pick($a); $v = self::vlan($a['vlan']);
                 if ($v === 1) throw new \InvalidArgumentException('ลบ VLAN 1 ไม่ได้');
                 return $this->apply($sw, ['vlan database', "no vlan $v", 'exit'], !empty($a['save']));
             }],

            ['name' => 'sg_port_set', 'write' => true,
             'description' => 'แก้ description หรือเปิด/ปิดพอร์ตของสวิตช์ Cisco SG — ปิดพอร์ต uplink จะตัดทั้งเครือข่ายรวมถึงการเชื่อมต่อของ MCP (พอร์ตที่ description มี uplink/core/pfsense/router/wan ต้องส่ง allow_uplink)',
             'params' => $one + $portP + ['description' => ['string', 'description ใหม่ (ASCII, ส่ง "" = ลบ)', false],
                 'shutdown' => ['boolean', 'true = ปิดพอร์ต, false = เปิดพอร์ต', false], 'allow_uplink' => ['boolean', 'ยืนยันว่าตั้งใจแก้พอร์ต uplink', false]] + $save,
             'preview' => function ($a) { $sw = $this->pick($a); return ['switch' => $sw, 'current' => $this->portInfo($sw, self::port((string)$a['port'])),
                 'set' => array_intersect_key($a, ['description' => 1, 'shutdown' => 1])]; },
             'fn' => function ($a) {
                 $sw = $this->pick($a); $p = self::port((string)$a['port']);
                 $lines = ["interface $p"];
                 if (array_key_exists('description', $a)) $lines[] = trim((string)$a['description']) === '' ? 'no description' : 'description ' . self::text((string)$a['description'], 64);
                 if (isset($a['shutdown'])) {
                     if ($a['shutdown'] && empty($a['allow_uplink']) && self::isUplink($this->portInfo($sw, $p))) throw new \RuntimeException("$p เป็นพอร์ต uplink — ปิดแล้วเครือข่ายจะขาด ส่ง allow_uplink=true ถ้าตั้งใจจริง");
                     $lines[] = $a['shutdown'] ? 'shutdown' : 'no shutdown';
                 }
                 if (count($lines) === 1) throw new \InvalidArgumentException('ต้องระบุ description หรือ shutdown');
                 $lines[] = 'exit';
                 return $this->apply($sw, $lines, !empty($a['save']));
             }],

            ['name' => 'sg_port_vlan', 'write' => true,
             'description' => 'ตั้ง VLAN ของพอร์ตสวิตช์ Cisco SG: mode=access + access_vlan (พอร์ตเครื่องลูก) หรือ mode=trunk + native_vlan/add_vlans/remove_vlans (พอร์ตที่ต่อ AP/สวิตช์/router) — '
                 . 'ใส่แค่ add_vlans/remove_vlans ได้โดยไม่เปลี่ยนโหมด · แก้พอร์ต uplink (description มี uplink/core/pfsense/router/wan) นอกจากเพิ่ม VLAN ต้องส่ง allow_uplink · ลิงก์อาจกระตุกไม่กี่วินาทีเมื่อเปลี่ยนโหมด',
             'params' => $one + $portP + ['mode' => ['string', 'access หรือ trunk (ไม่ใส่ = คงโหมดเดิม)', false],
                 'access_vlan' => ['integer', 'VLAN ของพอร์ต access', false], 'native_vlan' => ['integer', 'native (untagged) VLAN ของพอร์ต trunk', false],
                 'add_vlans' => ['string', 'VLAN ที่ให้ผ่าน trunk เพิ่ม เช่น 10,20,100', false], 'remove_vlans' => ['string', 'VLAN ที่เอาออกจาก trunk', false],
                 'allow_uplink' => ['boolean', 'ยืนยันว่าตั้งใจแก้พอร์ต uplink', false]] + $save,
             'preview' => function ($a) {
                 $sw = $this->pick($a); $p = self::port((string)$a['port']);
                 $cur = $this->portInfo($sw, $p);
                 $onlyAdd = empty($a['mode']) && empty($a['access_vlan']) && empty($a['native_vlan']) && empty($a['remove_vlans']);
                 return ['switch' => $sw, 'current' => $cur, 'commands' => $this->portVlanLines($a, $p),
                     'blocked' => !$onlyAdd && empty($a['allow_uplink']) && self::isUplink($cur) ? "พอร์ต uplink — จะถูกปฏิเสธถ้าไม่ส่ง allow_uplink=true" : null];
             },
             'fn' => function ($a) {
                 $sw = $this->pick($a); $p = self::port((string)$a['port']);
                 $lines = $this->portVlanLines($a, $p);
                 $onlyAdd = empty($a['mode']) && empty($a['access_vlan']) && empty($a['native_vlan']) && empty($a['remove_vlans']);
                 $cur = $this->portInfo($sw, $p);
                 if (!$onlyAdd && empty($a['allow_uplink']) && self::isUplink($cur)) throw new \RuntimeException("$p เป็นพอร์ต uplink ({$cur['description']}) — นอกจากเพิ่ม VLAN ต้องส่ง allow_uplink=true");
                 return $this->apply($sw, $lines, !empty($a['save'])) + ['before' => $cur];
             }],

            ['name' => 'sg_save', 'write' => true,
             'description' => 'บันทึก running-config ลง startup-config ของสวิตช์ Cisco SG (write memory) — ค่าที่แก้ด้วย sg_* จะหายเมื่อรีบูตถ้าไม่ save',
             'params' => $one,
             'preview' => fn($a) => $this->unsaved($this->pick($a)),
             'fn' => function ($a) {
                 $sw = $this->pick($a);
                 $res = self::run($this->hosts[$sw], ['write memory'], 90, true);
                 $out = $res[0]['out'] ?? '';
                 if ($e = self::errors($res)) throw new \RuntimeException(implode(' · ', $e));
                 if (!preg_match('/succe/i', $out)) throw new \RuntimeException('ไม่เห็นข้อความว่าบันทึกสำเร็จ: ' . mb_substr(trim($out), 0, 300));
                 return ['switch' => $sw, 'saved' => true];
             }],
        ];
    }

    /** คำสั่ง CLI สำหรับ sg_port_vlan */
    private function portVlanLines(array $a, string $p): array
    {
        $mode = strtolower(trim((string)($a['mode'] ?? '')));
        if ($mode !== '' && !in_array($mode, ['access', 'trunk'], true)) throw new \InvalidArgumentException('mode ต้องเป็น access หรือ trunk');
        $l = ["interface $p"];
        if ($mode !== '') $l[] = "switchport mode $mode";
        if (!empty($a['access_vlan'])) {
            if ($mode === 'trunk') throw new \InvalidArgumentException('access_vlan ใช้กับ mode=access');
            $l[] = 'switchport access vlan ' . self::vlan($a['access_vlan']);
        }
        if (!empty($a['native_vlan'])) $l[] = 'switchport trunk native vlan ' . self::vlan($a['native_vlan']);
        if (!empty($a['add_vlans'])) $l[] = 'switchport trunk allowed vlan add ' . self::vlanList((string)$a['add_vlans']);
        if (!empty($a['remove_vlans'])) $l[] = 'switchport trunk allowed vlan remove ' . self::vlanList((string)$a['remove_vlans']);
        if (count($l) === 1) throw new \InvalidArgumentException('ต้องระบุ mode, access_vlan, native_vlan, add_vlans หรือ remove_vlans');
        $l[] = 'exit';
        return $l;
    }
}
