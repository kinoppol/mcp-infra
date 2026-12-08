<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\Config;

/** ตรวจสอบ Package/สภาพแวดล้อมที่ระบบต้องใช้ พร้อมชี้ว่าต้องใช้คำสั่งไหนแก้ */
final class Requirements
{
    public const MIN_PHP = '8.2.0';          // ขั้นต่ำที่ทำงานได้
    public const RECOMMENDED_PHP = '8.4.0';  // รุ่นที่แนะนำ
    public const MIN_MARIADB = '10.0';

    public function __construct(private Config $cfg, private string $root, private ?\PDO $pdo = null, private string $dbError = '') {}

    /**
     * status: ok | warn | fail   level: required | optional
     * @return list<array{id:string,group:string,label:string,status:string,level:string,detail:string,fixes:list<string>}>
     */
    public function all(): array
    {
        $r = [];
        $add = function (string $id, string $group, string $label, string $status, string $detail, array $fixes = [], string $level = 'required') use (&$r): void {
            $r[] = compact('id', 'group', 'label', 'status', 'detail', 'fixes', 'level');
        };
        $deb = Env::os() === 'debian';

        // --- PHP ---
        $phpRec = version_compare(PHP_VERSION, self::RECOMMENDED_PHP, '>=');
        $phpMin = version_compare(PHP_VERSION, self::MIN_PHP, '>=');
        $add('php', 'PHP', 'PHP ' . self::RECOMMENDED_PHP . '+ (แนะนำ)', $phpRec ? 'ok' : ($phpMin ? 'warn' : 'fail'),
            'ติดตั้งอยู่: ' . PHP_VERSION . ' (' . PHP_SAPI . ')' . ($phpRec ? '' : ($phpMin
                ? ' — ใช้งานได้ แต่แนะนำให้อัปเกรดเป็น PHP ' . self::RECOMMENDED_PHP . ' (ได้รับการสนับสนุนด้านความปลอดภัยและประสิทธิภาพที่ดีกว่า)'
                : ' — ต่ำกว่าขั้นต่ำที่รองรับ (' . self::MIN_PHP . ') ต้องอัปเกรด')),
            $phpRec ? [] : ($deb ? ['php_repo', 'php_install'] : ['php_install']), $phpMin ? 'optional' : 'required');
        foreach (['pdo_mysql' => 'เชื่อมต่อ MariaDB', 'curl' => 'เรียก HTTP/MCP ปลายทาง', 'mbstring' => 'จัดการข้อความ UTF-8', 'json' => 'JSON', 'openssl' => 'HTTPS / สุ่มรหัส', 'zip' => 'ส่งออก/นำเข้าการเชื่อมต่ออุปกรณ์ (.zip)'] as $ext => $why) {
            $has = extension_loaded($ext);
            $add('ext_' . $ext, 'PHP', "extension: $ext", $has ? 'ok' : 'fail', $has ? "โหลดแล้ว — $why" : "ยังไม่ได้เปิด — $why", $has ? [] : ['php_ext']);
        }
        $proc = Env::procAvailable();
        $add('proc_open', 'PHP', 'proc_open()', $proc ? 'ok' : 'warn',
            $proc ? 'ใช้ได้ — ปุ่ม Run และการทดสอบ MCP แบบ stdio ทำงานได้' : 'ถูกปิดใน disable_functions — ปุ่ม Run และทดสอบ stdio จะใช้ไม่ได้ (ยังคัดลอกคำสั่งได้)', [], 'optional');

        // --- ฐานข้อมูล ---
        if ($this->pdo !== null) {
            $v = (string)$this->pdo->query('SELECT VERSION()')->fetchColumn();
            $isMaria = stripos($v, 'mariadb') !== false;
            $num = preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $v, $m) ? $m[1] : (preg_match('/\d+\.\d+(\.\d+)?/', $v, $m2) ? $m2[0] : '0');
            $okVer = $isMaria && version_compare($num, self::MIN_MARIADB, '>=');
            $add('db', 'ฐานข้อมูล', 'MariaDB ≥ ' . self::MIN_MARIADB, $okVer ? 'ok' : 'warn',
                "เชื่อมต่อได้ — เวอร์ชัน $v" . ($isMaria ? '' : ' (ไม่ใช่ MariaDB อาจใช้งานได้แต่ไม่ได้ทดสอบ)'), []);
        } elseif ($this->dbError === '') {
            // ยังไม่ได้ตั้งค่า (หน้า Setup) → ตรวจที่ตัวเซิร์ฟเวอร์ฐานข้อมูลโดยตรง
            $host = (string)$this->cfg->get('MGR_DB_HOST', '127.0.0.1') ?: '127.0.0.1';
            $port = (int)$this->cfg->get('MGR_DB_PORT', 3306) ?: 3306;
            $v = self::banner($host, $port);
            if ($v === null) {
                $add('db', 'ฐานข้อมูล', 'MariaDB ≥ ' . self::MIN_MARIADB, 'fail',
                    "ไม่พบเซิร์ฟเวอร์ฐานข้อมูลที่ $host:$port — ติดตั้งหรือเริ่มบริการก่อน (หรือถ้าใช้เครื่องอื่นให้กรอก host ด้านล่าง)", ['mariadb_install', 'mariadb_start']);
            } else {
                $isMaria = stripos($v, 'mariadb') !== false;
                $num = preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $v, $m) ? $m[1] : (preg_match('/\d+\.\d+(\.\d+)?/', $v, $m2) ? $m2[0] : '0');
                $okVer = $isMaria && version_compare($num, self::MIN_MARIADB, '>=');
                $add('db', 'ฐานข้อมูล', 'MariaDB ≥ ' . self::MIN_MARIADB, $okVer ? 'ok' : 'warn',
                    "พบเซิร์ฟเวอร์ที่ $host:$port — เวอร์ชัน $v" . ($isMaria ? '' : ' (ไม่ใช่ MariaDB)') . ' · กรอกชื่อผู้ใช้/รหัสผ่านด้านล่างเพื่อเชื่อมต่อ');
            }
        } else {
            $add('db', 'ฐานข้อมูล', 'MariaDB ≥ ' . self::MIN_MARIADB, 'fail', $this->dbError, ['mariadb_install', 'mariadb_start']);
        }
        if (extension_loaded('pdo_mysql') && $this->pdo === null) {
            $bin = Env::which(PHP_OS_FAMILY === 'Windows' ? 'mysql' : 'mariadb') ?? Env::which('mysql');
            if ($bin === null && PHP_OS_FAMILY !== 'Windows') {
                $add('db_bin', 'ฐานข้อมูล', 'mariadb-server ในเครื่องนี้', 'warn', 'ไม่พบคำสั่ง mariadb/mysql — ถ้าใช้ DB เครื่องอื่นให้ข้ามได้', ['mariadb_install'], 'optional');
            }
        }

        // --- ไฟล์/สิทธิ์ ---
        $hasCfg = is_file($this->root . '/config.php');
        $add('config', 'ไฟล์และสิทธิ์', 'config.php', $hasCfg ? 'ok' : 'warn',
            $hasCfg ? 'พบไฟล์' : 'ยังไม่มี — หน้า Setup จะสร้างให้อัตโนมัติ', [], 'optional');
        $tok = (string)$this->cfg->get('MCP_TOKEN', 'change-me');
        $add('token', 'ไฟล์และสิทธิ์', 'MCP_TOKEN', ($tok !== '' && $tok !== 'change-me') ? 'ok' : 'warn',
            ($tok !== '' && $tok !== 'change-me') ? 'ตั้งค่าแล้ว' : 'ยังเป็นค่าเริ่มต้น — MCP endpoint จะปฏิเสธทุก request จนกว่าจะตั้ง (สร้างได้ที่หน้าเซิร์ฟเวอร์ > ตั้งค่าระบบ)', [], 'optional');
        $logs = $this->root . '/logs';
        $logOk = is_dir($logs) && is_writable($logs);
        $add('logs', 'ไฟล์และสิทธิ์', 'logs/ เขียนได้', $logOk ? 'ok' : 'warn', $logOk ? $logs : "เขียนไม่ได้: $logs (ใช้บันทึก audit/error)", [], 'optional');
        $rootOk = is_writable($this->root);
        $add('root_w', 'ไฟล์และสิทธิ์', 'โฟลเดอร์โปรเจกต์เขียนได้ (สร้าง config.php)', $rootOk ? 'ok' : 'warn',
            $rootOk ? 'ตกลง' : 'เขียนไม่ได้ — Setup จะแสดงเนื้อหา config.php ให้คัดลอกไปสร้างเอง', [], 'optional');

        // --- Apache ---
        if (function_exists('apache_get_modules')) {
            $mods = apache_get_modules();
            foreach (['mod_rewrite', 'mod_headers'] as $mod) {
                $has = in_array($mod, $mods, true);
                $add('apache_' . $mod, 'Apache', $mod, $has ? 'ok' : 'warn', $has ? 'เปิดอยู่' : 'ยังไม่ได้เปิด — .htaccess บางส่วนไม่ทำงาน', $has ? [] : ['apache_modules', 'apache_restart'], 'optional');
            }
        }
        $this->probeEndpoint($add);
        $this->probeExposure($add);
        if (!Env::isHttps() && !Env::isLoopback()) {
            $add('https', 'Apache', 'HTTPS', 'warn', 'กำลังใช้ HTTP ธรรมดาผ่านเครือข่าย — รหัสผ่านและ token จะไม่ถูกเข้ารหัส', [], 'optional');
        }

        // --- เครื่องมือรัน MCP Server (ไม่บังคับ) ---
        if ($proc) {
            foreach ([
                ['node', 'Node.js', ['node_install'], 'รัน MCP Server แบบ npx'],
                ['npx',  'npx',     ['node_install'], 'คำสั่งรัน @modelcontextprotocol/server-*'],
                ['uvx',  'uvx (uv)', ['uv_install'],  'รัน MCP Server ภาษา Python'],
                ['git',  'git',     ['git_install'],  'บาง MCP Server ใช้ git'],
            ] as [$bin, $label, $fix, $why]) {
                $path = Env::which($bin);
                $late = null;
                if (!$path) $late = Env::whichFallback($bin);
                if ($late) {
                    // ติดตั้งแล้วแต่ Apache ยังถือ PATH เก่า → ต้อง restart Apache
                    $add('tool_' . $bin, 'เครื่องมือรัน MCP Server', $label, 'warn',
                        "ติดตั้งแล้วที่ $late (" . Env::version($late) . ') — ระบบเจอและใช้งานได้ (ทดสอบ MCP จะเติม PATH ให้เอง) แต่ PATH ของ Apache ยังเป็นค่าเก่า: ปิด XAMPP Control Panel แล้วเปิดใหม่ (หรือรีสตาร์ตเครื่อง) ก่อน Start Apache อีกครั้ง', [], 'optional');
                    continue;
                }
                $add('tool_' . $bin, 'เครื่องมือรัน MCP Server', $label, $path ? 'ok' : 'warn',
                    $path ? $path . ' — ' . Env::version($path) : "ไม่พบใน PATH ของเว็บเซิร์ฟเวอร์ — $why", $path ? [] : $fix, 'optional');
            }
        }
        return $r;
    }

    /**
     * เรียก MCP endpoint ของตัวเองผ่าน URL สาธารณะ: ตรวจว่า .htaccess ทำงาน (AllowOverride),
     * path /.well-known/ ไม่ถูกกฎ RedirectMatch 404 "/\." ดักไว้ และ Authorization header ถึง PHP
     */
    private function probeEndpoint(callable $add): void
    {
        if (!extension_loaded('curl') || PHP_SAPI === 'cli') return;
        $base = rtrim((new \Mcp\OAuth($this->cfg))->base(), '/');
        if ($base === '') return;
        $url = $base . '/.well-known/mcp-infra-probe';
        $get = function (?string $ip) use ($url): array {
            $ch = curl_init($url);
            $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer probe'], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0];
            if ($ip !== null) {
                // ต่อเข้าเครื่องตัวเองตรง ๆ แต่ยังใช้ชื่อโดเมนเดิม (Host/SNI ถูกต้อง) — แก้กรณีเรียก IP สาธารณะของตัวเองจากข้างในไม่ได้ (hairpin NAT)
                $p = parse_url($url);
                $port = (int)($p['port'] ?? (($p['scheme'] ?? '') === 'https' ? 443 : 80));
                $opt[CURLOPT_RESOLVE] = [($p['host'] ?? '') . ":$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)];
            }
            curl_setopt_array($ch, $opt);
            $body = curl_exec($ch);
            $res = [$body, (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch)];
            curl_close($ch);
            return $res;
        };
        [$body, $code, $err] = $get(null);
        $via = '';
        if ($body === false || $code === 0) {
            $firstErr = $err;
            foreach (array_unique(array_filter([(string)($_SERVER['SERVER_ADDR'] ?? ''), '127.0.0.1'])) as $ip) {
                [$body, $code, $err] = $get($ip);
                if ($body !== false && $code !== 0) { $via = " (ทดสอบผ่าน $ip — เครื่องนี้เรียก IP สาธารณะของตัวเองไม่ได้ แต่ client ภายนอกไม่กระทบ)"; break; }
            }
            if ($body === false || $code === 0) {
                $add('endpoint', 'Apache', 'MCP endpoint ภายนอก', 'warn',
                    "เรียก $base จากเซิร์ฟเวอร์เองไม่ได้ ($firstErr) — ข้ามการตรวจ .htaccess / Authorization · มักเกิดจาก router ไม่รองรับ hairpin NAT หรือ firewall: "
                    . 'ถ้า Claude/client ภายนอกเชื่อมต่อได้ปกติ ละเลยได้ หรือเพิ่มบรรทัดชื่อโดเมนนี้ชี้ไป 127.0.0.1 ในไฟล์ hosts ของเซิร์ฟเวอร์', [], 'optional');
                return;
            }
        }
        $j = json_decode((string)$body, true);
        if ((!is_array($j) || empty($j['probe'])) && $via !== '') {
            $add('endpoint', 'Apache', 'MCP endpoint ภายนอก', 'warn',
                "เรียก $base จากเซิร์ฟเวอร์เองไม่ได้ และเมื่อต่อเข้าเครื่องตัวเองตรง ๆ ได้ HTTP $code ที่ไม่ใช่แอปนี้ (อาจมี reverse proxy อยู่หน้าเครื่อง) — ข้ามการตรวจ .htaccess / Authorization", [], 'optional');
            return;
        }
        if (!is_array($j) || empty($j['probe'])) {
            $add('endpoint_wk', 'Apache', '.htaccess และ /.well-known/', 'fail',
                "เรียก $base/.well-known/... ได้ HTTP $code แต่ไม่ถึงแอป — สาเหตุที่พบบ่อย: (1) AllowOverride None ที่โฟลเดอร์ public ทำให้ .htaccess ไม่ทำงาน "
                . '(2) /etc/apache2/conf-available/security.conf มี RedirectMatch 404 "/\." ดักทุก path ที่ขึ้นต้นด้วยจุด → OAuth (Claude บนเว็บ/มือถือ) ใช้ไม่ได้',
                ['apache_override', 'apache_dotfiles', 'apache_modules']);
            return;
        }
        $add('endpoint_wk', 'Apache', '.htaccess และ /.well-known/', 'ok', 'path OAuth discovery ถึงแอปได้' . $via);
        $add('endpoint_auth', 'Apache', 'Authorization header ถึง PHP', $j['auth'] ? 'ok' : 'fail',
            $j['auth'] ? 'ส่งต่อแล้ว — Bearer token ใช้งานได้' : 'Apache ตัด header ทิ้ง — ทุก client (Claude Desktop/Code) จะได้ 401 unauthorized: เพิ่ม CGIPassAuth On ใน <Directory> ของโฟลเดอร์ public',
            $j['auth'] ? [] : ['apache_override']);
    }

    /**
     * ไฟล์นอก public/ ถูกเปิดจากอินเทอร์เน็ตไหม (เช่น /web/logs/ai-secret.key) — เกิดเมื่อวางทั้งโฟลเดอร์ใต้ DocumentRoot
     * แล้ว .htaccess ที่รากไม่ทำงาน (AllowOverride None)
     * ใช้ไฟล์ทดสอบที่มีรหัสสุ่มใน logs/ (ไม่ดึงไฟล์ลับจริง) · เก็บผลไว้ 10 นาทีใน logs/exposure.json ไม่ให้แดชบอร์ดช้า
     */
    private function probeExposure(callable $add): void
    {
        if (!extension_loaded('curl') || PHP_SAPI === 'cli') return;
        $base = rtrim((new \Mcp\OAuth($this->cfg))->base(), '/');
        if (!preg_match('#^(https?://.+)/public$#', $base, $m)) return;   // DocumentRoot ชี้ที่ public/ โดยตรง → ไฟล์อื่นไม่มี URL
        $rootUrl = $m[1];
        $logs = $this->root . '/logs';
        if (!is_dir($logs) || !is_writable($logs)) return;
        $cache = $logs . '/exposure.json';
        $c = is_file($cache) ? (json_decode((string)@file_get_contents($cache), true) ?: []) : [];
        $fresh = !empty($_GET['fresh']) || !empty($_POST['fresh']);   // ปุ่ม ตรวจใหม่ — ไม่ใช้ผลที่เก็บไว้
        if ($fresh || ($c['url'] ?? '') !== $rootUrl || time() - (int)($c['at'] ?? 0) > 600) {
            $token = 'mcp-exposure-probe-' . bin2hex(random_bytes(12));
            @file_put_contents($logs . '/exposure-probe.txt', $token);
            [$lb, $lc] = $this->fetchSelf($rootUrl . '/logs/exposure-probe.txt');
            [$sb, $sc] = $this->fetchSelf($rootUrl . '/sql/manager.sql');
            @unlink($logs . '/exposure-probe.txt');
            $c = ['url' => $rootUrl, 'at' => time(),
                'logs' => $lc === 200 && is_string($lb) && str_contains($lb, $token),
                'other' => $sc === 200 && is_string($sb) && str_contains($sb, 'CREATE TABLE'),
                'reached' => $lc !== 0 || $sc !== 0];
            @file_put_contents($cache, json_encode($c));
        }
        if (empty($c['reached'])) return;   // เรียกตัวเองไม่ได้ (hairpin NAT) — การตรวจ endpoint แจ้งไว้แล้ว
        if (!empty($c['logs'])) {
            $add('exposure', 'ไฟล์และสิทธิ์', 'ไฟล์นอก public/ ถูกเปิดสู่ภายนอก', 'fail',
                "ดาวน์โหลด $rootUrl/logs/... ได้จากอินเทอร์เน็ต — รวมกุญแจเข้ารหัส (logs/ai-secret.key), log และผังเครือข่าย · .htaccess ที่รากโปรเจกต์ไม่ทำงาน (AllowOverride None) "
                . 'ต้องปิดที่ config ของ Apache (ปุ่มด้านล่าง) หรือชี้ DocumentRoot/Alias ไปที่โฟลเดอร์ public อย่างเดียว · ปิดแล้วควรเปลี่ยน API key ของผู้ให้บริการ AI', ['apache_deny_private']);
        } elseif (!empty($c['other'])) {
            $add('exposure', 'ไฟล์และสิทธิ์', 'ไฟล์นอก public/ ถูกเปิดสู่ภายนอก', 'warn',
                "ดาวน์โหลด $rootUrl/sql/... ได้จากอินเทอร์เน็ต (logs/ ปิดอยู่) — ควรปิดทุกโฟลเดอร์นอก public/", ['apache_deny_private']);
        } else {
            $add('exposure', 'ไฟล์และสิทธิ์', 'ไฟล์นอก public/ ไม่ถูกเปิดสู่ภายนอก', 'ok', "ตรวจ $rootUrl/logs/ และ /sql/ แล้ว — เข้าไม่ได้", [], 'optional');
        }
    }

    /** GET URL ของเว็บตัวเอง (ถ้าเรียกผ่านชื่อโดเมนไม่ได้ ลองต่อเข้าเครื่องนี้ตรง ๆ) → [body|false, http code] */
    private function fetchSelf(string $url): array
    {
        $ips = [null, ...array_unique(array_filter([(string)($_SERVER['SERVER_ADDR'] ?? ''), '127.0.0.1']))];
        foreach ($ips as $ip) {
            $ch = curl_init($url);
            $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_RANGE => '0-65535'];
            if ($ip !== null) {
                $p = parse_url($url);
                $port = (int)($p['port'] ?? (($p['scheme'] ?? '') === 'https' ? 443 : 80));
                $opt[CURLOPT_RESOLVE] = [($p['host'] ?? '') . ":$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)];
            }
            curl_setopt_array($ch, $opt);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($code === 206) $code = 200;
            if ($body !== false && $code !== 0) return [$body, $code];
        }
        return [false, 0];
    }

    /** อ่านเวอร์ชันจากแพ็กเก็ตทักทาย (handshake) ของ MySQL/MariaDB โดยไม่ต้องล็อกอิน; null = เชื่อมต่อไม่ได้ */
    private static function banner(string $host, int $port): ?string
    {
        $fp = @fsockopen($host, $port, $errno, $errstr, 2);
        if (!$fp) return null;
        stream_set_timeout($fp, 2);
        $d = (string)fread($fp, 256);
        fclose($fp);
        // 4 ไบต์ header, 1 ไบต์ protocol (0x0a), ตามด้วยสตริงเวอร์ชันจบด้วย \0
        if (strlen($d) > 6 && ord($d[4]) === 10 && ($end = strpos($d, "\0", 5)) !== false) return substr($d, 5, $end - 5);
        return 'ไม่ทราบเวอร์ชัน';
    }

    /** @param list<array<string,mixed>> $checks @return array{fail:int,warn:int,ok:int} */
    public static function summary(array $checks): array
    {
        $s = ['fail' => 0, 'warn' => 0, 'ok' => 0];
        foreach ($checks as $c) $s[$c['status']]++;
        return $s;
    }
}
