<?php
namespace Mcp\Tools;

/**
 * Captive Portal ของ pfSense — ใช้ใน class Pfsense
 *
 * pfrest v2 ไม่มี endpoint ของ Captive Portal จึงใช้ POST /diagnostics/command_prompt รันสคริปต์ PHP ที่เขียนตายตัวในไฟล์นี้
 * (ไม่มีทางให้ผู้เรียก tool ส่งคำสั่งเอง — ค่าจากผู้ใช้เข้าไปในรูป JSON เท่านั้น)
 * - pfrest จำกัดคำสั่งไว้ 1024 ตัวอักษร: ส่งเป็นชิ้นลงไฟล์ชั่วคราว ตรวจ sha256 แล้วจึงรัน และลบไฟล์ทุกครั้ง
 * - index.php ของ portal อ่าน config และไฟล์หน้า error ใหม่ทุกคำขอ จึงแค่ write_config + เขียนไฟล์หน้า
 *   ไม่เรียก captiveportal_configure_zone — ผู้ใช้ที่ออนไลน์อยู่จึงไม่หลุด
 */
trait PfsensePortal
{
    private const PORTAL_CHUNK = 850;
    private const PORTAL_MAX = 120000;   // ขนาดหลังบีบอัด (~140 คำขอ)

    private const PORTAL_PHP = <<<'PHP'
error_reporting(0);
require_once('config.inc'); require_once('util.inc'); require_once('auth.inc'); require_once('captiveportal.inc');
$mcp_fail = function ($m) { throw new Exception($m); };
$mcp_form = function ($t) { return preg_match('/name\s*=\s*["\']?auth_user\b/i', $t) && preg_match('/name\s*=\s*["\']?auth_pass\b/i', $t) && preg_match('/name\s*=\s*["\']?accept\b/i', $t); };
$mcp_info = function ($z, $c) use ($mcp_form) {
    $pages = [];
    foreach (['login' => 'htmltext', 'error' => 'errtext', 'logout' => 'logouttext'] as $k => $f) {
        $t = base64_decode((string)($c['page'][$f] ?? ''));
        $pages[$k] = $t === '' ? ['custom' => false] : ['custom' => true, 'bytes' => strlen($t), 'sha1' => sha1($t)] + ($k === 'logout' ? [] : ['login_form' => (bool)$mcp_form($t)]);
    }
    $on = function ($k) use ($c) { return isset($c[$k]) && $c[$k] !== false; };
    return ['zone' => $z, 'enabled' => $on('enable'), 'descr' => (string)($c['descr'] ?? ''), 'interface' => (string)($c['interface'] ?? ''), 'auth_method' => (string)($c['auth_method'] ?? ''),
        'auth_servers' => array_values(array_filter(explode(',', (string)($c['auth_server'] ?? '')))), 'radmac_secret_set' => !empty($c['radmac_secret']), 'radmac_fallback' => $on('radmac_fallback'),
        'radius_session_timeout' => $on('radiussession_timeout'), 'mac_filter_disabled' => $on('nomacfilter'), 'idle_timeout' => (string)($c['idletimeout'] ?? ''), 'hard_timeout' => (string)($c['timeout'] ?? ''), 'pages' => $pages];
};
try {
    if (!function_exists('config_set_path')) $mcp_fail('need pfSense 2.7 or newer');
    $mcp_do = $mcp_in['do']; $mcp_z = strtolower((string)($mcp_in['zone'] ?? ''));
    $mcp_all = (array)config_get_path('captiveportal', []);
    if ($mcp_do === 'list') {
        $mcp_out = [];
        foreach ($mcp_all as $z => $c) if (is_array($c)) $mcp_out[] = $mcp_info($z, $c);
    } else {
        if ($mcp_z === '' || !is_array($mcp_all[$mcp_z] ?? null)) $mcp_fail('unknown zone; zones: ' . implode(', ', array_keys($mcp_all)));
        $mcp_c = $mcp_all[$mcp_z]; $mcp_dry = !empty($mcp_in['dry']);
        $cpzone = $mcp_z; $cpzoneid = $mcp_c['zoneid'] ?? 0;
        $mcp_fields = ['login' => 'htmltext', 'error' => 'errtext'];
        $mcp_f = $mcp_fields[$mcp_in['page'] ?? 'error'] ?? 'errtext';
        $mcp_bak = ($g['conf_path'] ?? '/conf') . '/mcp-portal-' . $mcp_z . '-' . $mcp_f . '.b64';
        if ($mcp_do === 'sessions') {
            $mcp_out = [];
            foreach ((array)captiveportal_read_db() as $s) $mcp_out[] = ['ip' => $s['ip'] ?? $s[2] ?? '', 'mac' => $s['mac'] ?? $s[3] ?? '', 'username' => $s['username'] ?? $s[4] ?? '', 'since' => date('Y-m-d H:i:s', (int)($s['allow_time'] ?? $s[0] ?? 0))];
        } elseif ($mcp_do === 'page') {
            $mcp_out = ['zone' => $mcp_z, 'html' => base64_decode((string)($mcp_c['page'][$mcp_f] ?? ''))];
        } elseif ($mcp_do === 'setpage') {
            $old = base64_decode((string)($mcp_c['page'][$mcp_f] ?? ''));
            if ($mcp_in['source'] === 'restore') {
                if (!is_file($mcp_bak)) $mcp_fail('no backup for this page');
                $new = base64_decode((string)file_get_contents($mcp_bak));
            } elseif ($mcp_in['source'] === 'login') {
                $new = base64_decode((string)($mcp_c['page']['htmltext'] ?? ''));
                if ($new === '') $mcp_fail('this zone has no custom login page');
                $tok = '$PORTAL_MESSAGE$';
                if (strpos($new, $tok) !== false) {
                    $new = str_replace($tok, "<?php if (isset(\$_POST['accept'])) echo '#PORTAL_MESSAGE#'; ?>", $new);
                } else {
                    $box = "<?php if (isset(\$_POST['accept'])): ?>\n<div role=\"alert\" style=\"margin:0 0 14px;padding:10px 14px;border-radius:10px;background:#b3261e;color:#fff;font-size:15px;line-height:1.5;text-align:center\">" . $mcp_in['message'] . "<br><small>\$PORTAL_MESSAGE\$</small></div>\n<?php endif; ?>\n";
                    /* วางหน้าฟอร์มที่มีช่อง auth_user */
                    $at = preg_match('/name\s*=\s*["\']?auth_user\b/i', $new, $m, PREG_OFFSET_CAPTURE) ? strripos(substr($new, 0, $m[0][1]), '<form') : false;
                    if ($at === false) $mcp_fail('no login form found in the login page');
                    $new = substr($new, 0, $at) . $box . substr($new, $at);
                }
            } else {
                $new = (string)$mcp_in['html'];
            }
            /* หน้าเดิมที่กู้คืนไม่ต้องมีฟอร์ม เว้นแต่ zone ใช้ RADIUS MAC อยู่ */
            $need = $mcp_in['source'] !== 'restore' || ($mcp_c['auth_method'] ?? '') === 'radmac';
            if ($need && $new !== '' && !$mcp_form($new)) $mcp_fail('the new page has no login form (auth_user, auth_pass, accept)');
            if ($need && $new === '' && $mcp_in['source'] !== 'restore') $mcp_fail('empty page');
            $mcp_out = ['zone' => $mcp_z, 'page' => $mcp_in['page'], 'before' => ['bytes' => strlen($old), 'sha1' => sha1($old), 'login_form' => (bool)$mcp_form($old)], 'after' => ['bytes' => strlen($new), 'sha1' => sha1($new), 'login_form' => (bool)$mcp_form($new)], 'changed' => $old !== $new];
            if (!$mcp_dry && $old !== $new) {
                umask(077);
                if (file_put_contents($mcp_bak, base64_encode($old)) === false) $mcp_fail('cannot write the backup');
                config_set_path("captiveportal/{$mcp_z}/page/{$mcp_f}", base64_encode($new));
                write_config("Captive portal {$mcp_z}: {$mcp_in['page']} page changed by MCP");
                if ($new === '') $new = get_default_captive_portal_html();
                foreach (['PORTAL_ZONE', 'PORTAL_REDIRURL', 'PORTAL_MESSAGE', 'CLIENT_MAC', 'CLIENT_IP', 'PORTAL_ACTION'] as $t) $new = str_replace('$' . $t . '$', '#' . $t . '#', $new);
                if (!empty($mcp_c['preauthurl'])) $new = str_replace('#PORTAL_REDIRURL#', $mcp_c['preauthurl'], $new);
                $dir = $g['varetc_path'] ?? '/var/etc';
                $file = $mcp_f === 'htmltext' ? "{$dir}/captiveportal_{$mcp_z}.html" : "{$dir}/captiveportal-{$mcp_z}-error.html";
                if (isset($mcp_c['enable']) && file_put_contents($file, $new, LOCK_EX) === false) $mcp_fail('saved in config but cannot write ' . $file);
                $mcp_out['saved'] = true;
            }
        } elseif ($mcp_do === 'setauth') {
            $mode = $mcp_in['mode']; $list = auth_get_authserver_list(); $srv = [];
            foreach ($mcp_in['servers'] as $n) {
                if (!isset($list[$n])) $mcp_fail("unknown server {$n}; servers: " . implode(', ', array_keys($list)));
                $srv[] = $list[$n]['type'] . ' - ' . $n;
            }
            if (!$srv) $srv = array_values(array_filter(explode(',', (string)($mcp_c['auth_server'] ?? ''))));
            if (!$srv) $mcp_fail('no authentication server given');
            $before = $mcp_info($mcp_z, $mcp_c);
            if ($mode === 'radmac') {
                foreach ($srv as $s) if (strpos($s, 'radius - ') !== 0) $mcp_fail("RADIUS MAC authentication accepts RADIUS servers only, not: {$s}");
                if (empty($mcp_c['radmac_secret'])) $mcp_fail('RADIUS MAC Secret is empty; set it on the pfSense page first');
                $err = base64_decode((string)($mcp_c['page']['errtext'] ?? ''));
                if ($err !== '' && !$mcp_form($err)) $mcp_fail('the error page has no login form, normal users could not log in; run pf_captive_portal_page_set first');
            }
            $mcp_c['auth_method'] = $mode; $mcp_c['auth_server'] = implode(',', $srv);
            if ($mode === 'radmac') $mcp_c['radmac_fallback'] = true;
            $pick = function ($i) { return array_intersect_key($i, array_flip(['auth_method', 'auth_servers', 'radmac_fallback'])); };
            $mcp_out = ['zone' => $mcp_z, 'before' => $pick($before), 'after' => $pick($mcp_info($mcp_z, $mcp_c))];
            if (!$mcp_dry) {
                foreach (['auth_method', 'auth_server', 'radmac_fallback'] as $k) if (isset($mcp_c[$k])) config_set_path("captiveportal/{$mcp_z}/{$k}", $mcp_c[$k]);
                write_config("Captive portal {$mcp_z}: authentication set to {$mode} by MCP");
                $mcp_out['saved'] = true;
            }
        } else $mcp_fail('unknown action');
    }
    $mcp_r = ['ok' => true, 'data' => $mcp_out];
} catch (Throwable $e) { $mcp_r = ['ok' => false, 'error' => $e->getMessage()]; }
echo '<<MCP:' . base64_encode(gzdeflate(json_encode($mcp_r, JSON_INVALID_UTF8_SUBSTITUTE))) . ':MCP>>';
PHP;

    private function portalShell(string $h, string $cmd): string
    {
        try {
            $d = (array)($this->api($h)->request('POST', '/diagnostics/command_prompt', ['command' => $cmd])['data'] ?? []);
        } catch (\RuntimeException $e) {
            $m = $e->getMessage();
            if (preg_match('/^HTTP (401|403)/', $m)) throw new \RuntimeException("API key ของ $h ไม่มีสิทธิ์รันคำสั่ง — ให้สิทธิ์ \"Diagnostics: Command Prompt\" (API: POST /api/v2/diagnostics/command_prompt) กับผู้ใช้เจ้าของ key ที่ System › User Manager", 0, $e);
            if (preg_match('/^HTTP 404/', $m)) throw new \RuntimeException("แพ็กเกจ REST API ของ $h ไม่มี /diagnostics/command_prompt — อัปเดตแพ็กเกจก่อน", 0, $e);
            if (preg_match('/^HTTP 405/', $m)) throw new \RuntimeException("REST API ของ $h ตั้งเป็น Read Only — ปิดที่ System › REST API › Settings ก่อน", 0, $e);
            throw $e;
        }
        return (string)($d['output'] ?? '');
    }

    private function portal(string $h, array $in): array
    {
        $code = '$mcp_in = json_decode(base64_decode(\'' . base64_encode(json_encode($in, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) . "'), true);\n" . self::PORTAL_PHP;
        $pack = base64_encode(gzdeflate($code, 9));
        if (strlen($pack) > self::PORTAL_MAX) throw new \InvalidArgumentException('หน้าใหญ่เกินไป — ย้ายรูปที่ฝังในไฟล์ไปไว้ที่ File Manager ของ Captive Portal หรืออัปโหลดผ่านหน้า pfSense');
        $f = '/tmp/mcp-' . bin2hex(random_bytes(12));
        try {
            foreach (str_split($pack, self::PORTAL_CHUNK) as $i => $c) {
                $o = trim($this->portalShell($h, "umask 077; printf %s '$c' " . ($i ? '>>' : '>') . " $f"));
                if ($o !== '') throw new \RuntimeException("ส่งสคริปต์ไป $h ไม่สำเร็จ: " . mb_substr($o, 0, 200));
            }
            $out = $this->portalShell($h, "/usr/local/bin/php -r '\$s=file_get_contents(\"$f\");unlink(\"$f\");if(hash(\"sha256\",\$s)!==\"" . hash('sha256', $pack) . "\")die(\"bad upload\");eval(gzinflate(base64_decode(\$s)));'");
        } catch (\Throwable $e) {
            try { $this->portalShell($h, "rm -f $f"); } catch (\Throwable) {}
            throw $e;
        }
        $r = preg_match('/<<MCP:([A-Za-z0-9+\/=]+):MCP>>/', $out, $m) ? json_decode((string)@gzinflate((string)base64_decode($m[1])), true) : null;
        if (!is_array($r)) throw new \RuntimeException("$h ตอบกลับไม่ถูกต้อง: " . mb_substr(trim($out), 0, 300));
        if (empty($r['ok'])) throw new \RuntimeException("Captive Portal ของ $h: " . ($r['error'] ?? '?'));
        return (array)$r['data'];
    }

    private function portalPageInput(array $a, bool $dry): array
    {
        $page = strtolower((string)($a['page'] ?? 'error')) ?: 'error';
        if (!in_array($page, ['error', 'login'], true)) throw new \InvalidArgumentException('page: error หรือ login');
        $html = (string)($a['html'] ?? '');
        $source = strtolower((string)($a['source'] ?? '')) ?: ($html !== '' ? 'html' : 'login');
        if (!in_array($source, ['login', 'html', 'restore'], true)) throw new \InvalidArgumentException('source: login, html หรือ restore');
        if ($source === 'login' && $page !== 'error') throw new \InvalidArgumentException('source=login ใช้กับ page=error เท่านั้น');
        if ($source === 'html') {
            // หน้า portal ถูกรันเป็น PHP ด้วยสิทธิ์ root บน firewall — ไม่รับโค้ดจากผู้เรียก tool
            if (str_contains($html, '<?') || preg_match('/<script[^>]+language\s*=\s*["\']?php/i', $html)) throw new \InvalidArgumentException('html ห้ามมีโค้ด PHP (<?) เพราะ pfSense จะรันด้วยสิทธิ์ root — ใช้ source=login หรืออัปโหลดเองที่หน้า pfSense');
            if (str_contains($html, '[MCP-ตัดรูป')) throw new \InvalidArgumentException('html นี้มาจาก pf_captive_portal_page ที่ตัดรูปฝังออก — ใส่รูปกลับก่อน');
        }
        $msg = trim((string)($a['message'] ?? '')) ?: 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง กรุณาลองใหม่อีกครั้ง';
        return ['do' => 'setpage', 'zone' => (string)$a['zone'], 'page' => $page, 'source' => $source, 'html' => $html, 'message' => htmlspecialchars(mb_substr($msg, 0, 300), ENT_QUOTES), 'dry' => $dry];
    }

    private function portalAuthInput(array $a, bool $dry): array
    {
        $mode = strtolower((string)$a['mode']);
        if (!in_array($mode, ['radmac', 'authserver'], true)) throw new \InvalidArgumentException('mode: radmac หรือ authserver');
        return ['do' => 'setauth', 'zone' => (string)$a['zone'], 'mode' => $mode, 'servers' => array_values(array_filter(array_map('trim', explode(',', (string)($a['servers'] ?? ''))))), 'dry' => $dry];
    }

    private function portalTools(array $one): array
    {
        $zone = ['zone' => ['string', 'ชื่อ zone (จาก pf_captive_portal)', true]];
        $run = fn(callable $in) => function ($a) use ($in) { $h = $this->pick($a); return ['host' => $h] + $this->portal($h, $in($a)); };
        return [
            ['name' => 'pf_captive_portal', 'write' => false, 'description' => 'ค่า Captive Portal ของ pfSense ทุก zone: วิธีล็อกอิน (radmac = RADIUS MAC, authserver = ชื่อผู้ใช้/รหัสผ่าน), authentication server, timeout และหน้า login/error มีช่องล็อกอินหรือไม่ (login_form) — ใช้หาสาเหตุที่ผู้ใช้ไม่เห็นหน้าล็อกอิน',
             'params' => $one, 'fn' => function ($a) { $h = $this->pick($a); return ['host' => $h, 'zones' => $this->portal($h, ['do' => 'list'])]; }],
            ['name' => 'pf_captive_portal_sessions', 'write' => false, 'description' => 'เครื่องที่ผ่าน Captive Portal อยู่ใน zone (IP, MAC, ผู้ใช้, เวลาเริ่ม) — ผู้ใช้ "unauthenticated" คือผ่านด้วย RADIUS MAC (แขก WiFi)',
             'params' => $one + $zone + ['search' => ['string', 'คำค้น IP/MAC/ชื่อผู้ใช้ (ไม่ใส่ = ทั้งหมด)', false]],
             'fn' => function ($a) { $h = $this->pick($a); $s = $this->portal($h, ['do' => 'sessions', 'zone' => (string)$a['zone']]); return ['host' => $h, 'total' => count($s), 'sessions' => NetHosts::filter($s, (string)($a['search'] ?? ''))]; }],
            ['name' => 'pf_captive_portal_page', 'write' => false, 'description' => 'อ่าน HTML ของหน้า login หรือ error ใน Captive Portal (รูปที่ฝังแบบ base64 ถูกตัดออก)',
             'params' => $one + $zone + ['page' => ['string', 'login หรือ error (ค่าเริ่มต้น error)', false]],
             'fn' => function ($a) {
                 $h = $this->pick($a); $p = ($a['page'] ?? '') === 'login' ? 'login' : 'error';
                 $t = (string)$this->portal($h, ['do' => 'page', 'zone' => (string)$a['zone'], 'page' => $p])['html'];
                 if ($t === '') return ['host' => $h, 'page' => $p, 'html' => null, 'note' => 'ใช้หน้ามาตรฐานของ pfSense'];
                 $cut = preg_replace('~(data:[a-z0-9/+.\-]+;base64,)[A-Za-z0-9+/=\s]{200,}~i', '$1[MCP-ตัดรูป]', $t) ?? $t;
                 return ['host' => $h, 'page' => $p, 'bytes' => strlen($t), 'html' => mb_substr($cut, 0, 60000), 'truncated' => mb_strlen($cut) > 60000];
             }],
            ['name' => 'pf_captive_portal_page_set', 'write' => true, 'description' => 'เปลี่ยนหน้า error (หรือ login) ของ Captive Portal — source=login สร้างหน้า error จากหน้า login ปัจจุบัน โดยขึ้นข้อความรหัสผิดเฉพาะตอนกรอกแล้วไม่ผ่าน (จำเป็นเมื่อใช้ RADIUS MAC Authentication เพราะ pfSense แสดงหน้า error แทนหน้า login) · source=html ใช้ HTML ที่ส่งมา · source=restore กลับไปใช้หน้าก่อนหน้า · สำรองหน้าเดิมให้ ผู้ใช้ที่ออนไลน์อยู่ไม่หลุด',
             'params' => $one + $zone + ['source' => ['string', 'login | html | restore (ค่าเริ่มต้น login)', false], 'page' => ['string', 'error หรือ login (ค่าเริ่มต้น error)', false],
                 'html' => ['string', 'HTML ใหม่ เมื่อ source=html (ห้ามมี PHP, ต้องมีช่อง auth_user, auth_pass, accept)', false], 'message' => ['string', 'ข้อความเมื่อรหัสผิด (source=login)', false]],
             'preview' => $run(fn($a) => $this->portalPageInput($a, true)), 'fn' => $run(fn($a) => $this->portalPageInput($a, false))],
            ['name' => 'pf_captive_portal_auth_set', 'write' => true, 'description' => 'เปลี่ยนวิธีล็อกอินของ zone: radmac = ให้ผ่านตาม MAC ใน RADIUS แล้วค่อยขึ้นหน้าล็อกอินถ้าไม่พบ (ใช้กับแขก WiFi) · authserver = ล็อกอินด้วยชื่อผู้ใช้อย่างเดียว · ไม่ยอมเปิด radmac ถ้าหน้า error ไม่มีช่องล็อกอินหรือยังไม่ตั้ง RADIUS MAC Secret · มีผลกับการล็อกอินครั้งใหม่ ผู้ใช้ที่ออนไลน์อยู่ไม่หลุด',
             'params' => $one + $zone + ['mode' => ['string', 'radmac หรือ authserver', true], 'servers' => ['string', 'ชื่อ authentication server ตามลำดับ คั่นด้วย , (ไม่ใส่ = ใช้ชุดเดิม)', false]],
             'preview' => $run(fn($a) => $this->portalAuthInput($a, true)), 'fn' => $run(fn($a) => $this->portalAuthInput($a, false))],
        ];
    }
}
