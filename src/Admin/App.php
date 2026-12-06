<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\{Config, OAuth};

require_once __DIR__ . '/helpers.php';

/** Front controller ของหน้าจัดการ MCP Server (route ด้วย ?p=) */
final class App
{
    private Config $cfg;
    private ?Store $store = null;
    private const PAGES = [
        'login', 'logout', 'setup', 'dashboard', 'requirements', 'servers', 'server', 'serverform', 'serversave', 'serverdelete',
        'servertoggle', 'servertest', 'run', 'presets', 'mobile', 'history', 'account', 'exportjson',
        'proxmox', 'proxmoxsave', 'proxmoxdelete', 'proxmoxtest', 'network', 'netsave', 'netdelete', 'nettest', 'netcloudkey', 'tools', 'toolssave',
        'ai', 'aisend', 'aiapprove', 'aichatdelete', 'aiautoclear',
        'aiproviders', 'aiprovidersave', 'aiproviderdelete', 'aiprovidertoggle', 'aiprovidertest', 'aimodelsave', 'aimodeladd',
    ];
    private const PUBLIC = ['login', 'setup'];

    public function __construct(private string $root)
    {
        @ini_set('display_errors', '0');
        @ini_set('log_errors', '1');
        if (is_dir($root . '/logs') && is_writable($root . '/logs')) @ini_set('error_log', $root . '/logs/admin-error.log');
        $this->cfg = Config::load($root);
    }

    public function run(): void
    {
        session_name('mcpmgr');
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => Env::isHttps(), 'path' => '/']);
        session_start();
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; form-action 'self'");
        header('Cache-Control: no-store');

        $p = (string)($_GET['p'] ?? 'dashboard');
        if (!in_array($p, self::PAGES, true)) $p = 'dashboard';

        try {
            $installed = Store::configured($this->cfg);
            if (!$installed && $p !== 'setup') $this->redirect('setup');
            if ($installed && $p === 'setup') $this->redirect('login');
            if ($installed && !in_array($p, self::PUBLIC, true) && empty($_SESSION['uid'])) $this->redirect('login');

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $t = (string)($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
                if (!hash_equals($this->csrf(), $t)) $this->fail(400, 'CSRF token ไม่ถูกต้อง — โหลดหน้าใหม่แล้วลองอีกครั้ง');
            }
            $this->{'page' . $p}();
        } catch (\Throwable $e) {
            error_log('[admin] ' . $e);
            $this->render('error', ['title' => 'เกิดข้อผิดพลาด', 'message' => $e->getMessage()], 500);
        }
    }

    // ===================================================================== auth
    private function pageLogin(): void
    {
        if (!empty($_SESSION['uid'])) $this->redirect('dashboard');
        $err = '';
        $pending = $_SESSION['2fa_pending'] ?? null;
        if ($pending && (time() - $pending['at'] > 300 || $pending['tries'] >= 5)) { unset($_SESSION['2fa_pending']); $pending = null; $err = 'หมดเวลาหรือใส่รหัสผิดหลายครั้ง — เข้าสู่ระบบใหม่'; }
        if (isset($_GET['cancel'])) { unset($_SESSION['2fa_pending']); $this->redirect('login'); }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if ($pending) {
                // ขั้นที่ 2: รหัสจากแอป Authenticator หรือรหัสสำรอง
                $u = $this->store()->user($pending['user']);
                if ($u && $this->check2fa($u, (string)($_POST['code'] ?? ''))) {
                    unset($_SESSION['2fa_pending']);
                    $this->finishLogin($u);
                }
                $_SESSION['2fa_pending']['tries']++;
                usleep(700000);
                $err = 'รหัสไม่ถูกต้อง';
            } else {
                $u = $this->store()->user(trim((string)($_POST['username'] ?? '')));
                if ($u && password_verify((string)($_POST['password'] ?? ''), $u['password_hash'])) {
                    if (!empty($u['totp_secret'])) {
                        session_regenerate_id(true);
                        $_SESSION['2fa_pending'] = ['user' => $u['username'], 'at' => time(), 'tries' => 0];
                        $this->redirect('login');
                    }
                    $this->finishLogin($u);
                }
                usleep(700000);
                $err = 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
            }
        }
        $this->render('login', ['title' => 'เข้าสู่ระบบ', 'err' => $err, 'step2' => !empty($_SESSION['2fa_pending'])], 200, false);
    }

    private function finishLogin(array $u): never
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['user'] = $u['username'];
        $this->store()->touchLogin((int)$u['id']);
        Store::migrate($this->store()->db, $this->root . '/sql/manager.sql');   // เพิ่มตาราง/คอลัมน์ใหม่ของเวอร์ชันถัดไปอัตโนมัติ
        $this->redirect('dashboard');
    }

    /** ตรวจรหัส 2FA (TOTP หรือรหัสสำรองที่ใช้ได้ครั้งเดียว) และบันทึกสถานะกันใช้ซ้ำ */
    public static function verify2fa(Store $store, AiStore $crypto, array $u, string $code): bool
    {
        $secret = $crypto->decrypt($u['totp_secret'] ?? null);
        if ($secret === '') return false;
        $last = isset($u['totp_last_step']) ? (int)$u['totp_last_step'] : null;
        $step = Totp::verify($secret, $code, $last);
        if ($step !== null) { $store->set2faStep((int)$u['id'], $step); return true; }
        $rc = Totp::normRecovery($code);
        if ($rc === '') return false;
        $list = json_decode((string)($u['totp_recovery'] ?? '[]'), true) ?: [];
        foreach ($list as $i => $hash) {
            if (password_verify($rc, $hash)) {
                unset($list[$i]);
                $store->set2faRecovery((int)$u['id'], $list);
                $store->log($u['username'], '2fa_recovery_used', 'เหลือ ' . count($list) . ' ชุด');
                return true;
            }
        }
        return false;
    }

    private function check2fa(array $u, string $code): bool
    {
        return self::verify2fa($this->store(), $this->ai(), $u, $code);
    }

    private function pageLogout(): void
    {
        $_SESSION = [];
        session_destroy();
        $this->redirect('login');
    }

    private function pageAccount(): void
    {
        $st = $this->store();
        $st->ensure2fa($this->root);
        $u = $st->user((string)$_SESSION['user']);
        if (!$u) $this->fail(404, 'ไม่พบผู้ใช้');
        $newCodes = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $act = (string)($_POST['act'] ?? 'password');
            $pwOk = password_verify((string)($_POST['old'] ?? $_POST['password'] ?? ''), $u['password_hash']);
            if ($act === 'password') {
                $new = (string)($_POST['new'] ?? '');
                if (!$pwOk) $this->flash('err', 'รหัสผ่านเดิมไม่ถูกต้อง');
                elseif (strlen($new) < 8) $this->flash('err', 'รหัสผ่านใหม่ต้องยาวอย่างน้อย 8 ตัวอักษร');
                elseif ($new !== ($_POST['new2'] ?? '')) $this->flash('err', 'รหัสผ่านใหม่ไม่ตรงกัน');
                else { $st->setPassword((int)$u['id'], $new); $this->flash('ok', 'เปลี่ยนรหัสผ่านแล้ว'); }
                $this->redirect('account');
            }
            if ($act === '2fa_start' && empty($u['totp_secret'])) {
                $_SESSION['2fa_setup'] = Totp::newSecret();
                $this->redirect('account', ['setup' => 1]);
            }
            if ($act === '2fa_cancel') { unset($_SESSION['2fa_setup']); $this->redirect('account'); }
            if ($act === '2fa_confirm' && !empty($_SESSION['2fa_setup']) && empty($u['totp_secret'])) {
                $secret = (string)$_SESSION['2fa_setup'];
                $step = Totp::verify($secret, (string)($_POST['code'] ?? ''));
                if ($step === null) { $this->flash('err', 'รหัสไม่ถูกต้อง — ตรวจว่าเวลาบนมือถือตรง แล้วใส่รหัสล่าสุดจากแอป'); $this->redirect('account', ['setup' => 1]); }
                $newCodes = Totp::recoveryCodes();
                $st->set2fa((int)$u['id'], $this->ai()->encrypt($secret), array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $newCodes));
                $st->set2faStep((int)$u['id'], $step);
                $st->log($u['username'], '2fa_enable');
                unset($_SESSION['2fa_setup']);
                $this->flash('ok', 'เปิดใช้ 2FA แล้ว — เก็บรหัสสำรองด้านล่างไว้ในที่ปลอดภัย');
            }
            if (in_array($act, ['2fa_disable', '2fa_recovery'], true) && !empty($u['totp_secret'])) {
                if (!$pwOk || !$this->check2fa($u, (string)($_POST['code'] ?? ''))) {
                    usleep(700000);
                    $this->flash('err', 'รหัสผ่านหรือรหัส 2FA ไม่ถูกต้อง');
                    $this->redirect('account');
                }
                if ($act === '2fa_disable') {
                    $st->set2fa((int)$u['id'], null);
                    $st->log($u['username'], '2fa_disable');
                    $this->flash('ok', 'ปิด 2FA แล้ว');
                    $this->redirect('account');
                }
                $newCodes = Totp::recoveryCodes();
                $st->set2faRecovery((int)$u['id'], array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $newCodes));
                $st->log($u['username'], '2fa_recovery_regen');
                $this->flash('ok', 'สร้างรหัสสำรองชุดใหม่แล้ว — ชุดเดิมใช้ไม่ได้อีก');
            }
            if ($newCodes === null) $this->redirect('account');
            $u = $st->user((string)$_SESSION['user']);
            // แสดงรหัสสำรองครั้งเดียวในหน้านี้เลย (ไม่ redirect เพื่อไม่ต้องเก็บรหัสไว้ใน session)
        }
        $setup = null;
        if (empty($u['totp_secret']) && !empty($_SESSION['2fa_setup']) && isset($_GET['setup'])) {
            $sec = (string)$_SESSION['2fa_setup'];
            $issuer = (string)$this->cfg->get('TOTP_ISSUER', 'MCP Manager');
            $uri = Totp::uri($sec, $u['username'], $issuer);
            $setup = ['secret' => trim(chunk_split($sec, 4, ' ')), 'qr' => Qr::svg($uri, 5), 'issuer' => $issuer];
        }
        $recLeft = count(json_decode((string)($u['totp_recovery'] ?? '[]'), true) ?: []);
        $this->render('account', ['title' => 'บัญชีผู้ใช้', 'u' => $u, 'on2fa' => !empty($u['totp_secret']),
            'setup' => $setup, 'newCodes' => $newCodes, 'recLeft' => $recLeft]);
    }

    // ==================================================================== setup
    private function pageSetup(): void
    {
        $keyFile = $this->root . '/logs/setup-key.txt';
        $needKey = !Env::isLoopback();
        if ($needKey && !is_file($keyFile)) @file_put_contents($keyFile, bin2hex(random_bytes(16)));
        $f = ['host' => '127.0.0.1', 'port' => '3306', 'name' => 'mcp_manager', 'user' => 'root', 'pass' => '', 'admin' => 'admin'];
        $err = '';
        $manual = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            foreach (['host', 'port', 'name', 'user', 'pass', 'admin'] as $k) $f[$k] = trim((string)($_POST[$k] ?? $f[$k]));
            $f['pass'] = (string)($_POST['pass'] ?? '');
            $pw = (string)($_POST['admin_pass'] ?? '');
            try {
                if ($needKey && !hash_equals(trim((string)@file_get_contents($keyFile)), trim((string)($_POST['setup_key'] ?? '')))) {
                    throw new \RuntimeException('Setup key ไม่ถูกต้อง — อ่านค่าจากไฟล์ logs/setup-key.txt บนเซิร์ฟเวอร์');
                }
                if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $f['name'])) throw new \RuntimeException('ชื่อฐานข้อมูลใช้ได้เฉพาะ A-Z a-z 0-9 _');
                if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $f['admin'])) throw new \RuntimeException('ชื่อผู้ดูแลต้องยาว 3–64 ตัว (A-Z a-z 0-9 _ . -)');
                if (strlen($pw) < 8) throw new \RuntimeException('รหัสผ่านผู้ดูแลต้องยาวอย่างน้อย 8 ตัวอักษร');
                if (!extension_loaded('pdo_mysql')) throw new \RuntimeException('ยังไม่ได้เปิด extension pdo_mysql — ดูคำแนะนำด้านบน');

                try {
                    $pdo = Store::pdo($f['host'], (int)$f['port'], null, $f['user'], $f['pass']);
                } catch (\PDOException $e) {
                    throw new \RuntimeException('เชื่อมต่อ MariaDB ไม่ได้: ' . $e->getMessage());
                }
                try {
                    $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $f['name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                } catch (\PDOException $e) {
                    throw new \RuntimeException('สร้างฐานข้อมูลไม่ได้ (' . $e->getMessage() . ') — ให้สร้างเองด้วยคำสั่ง: CREATE DATABASE `' . $f['name'] . '` CHARACTER SET utf8mb4; แล้วลองใหม่');
                }
                $pdo->exec('USE `' . $f['name'] . '`');
                Store::migrate($pdo, $this->root . '/sql/manager.sql');
                $store = new Store($pdo);
                if ($store->userCount() > 0) throw new \RuntimeException('ฐานข้อมูลนี้มีผู้ใช้อยู่แล้ว — ใช้ชื่อฐานข้อมูลอื่น หรือลบตาราง mgr_* ก่อน');
                $uid = $store->createUser($f['admin'], $pw);

                $changes = ['MGR_DB_HOST' => $f['host'], 'MGR_DB_PORT' => (int)$f['port'], 'MGR_DB_NAME' => $f['name'], 'MGR_DB_USER' => $f['user'], 'MGR_DB_PASS' => $f['pass']];
                $cur = (string)$this->cfg->get('MCP_TOKEN', 'change-me');
                if ($cur === '' || $cur === 'change-me') $changes['MCP_TOKEN'] = bin2hex(random_bytes(32));
                if (!ConfigWriter::save($this->root, $changes)) {
                    $manual = ['path' => $this->root . DIRECTORY_SEPARATOR . 'config.php', 'content' => ConfigWriter::render(ConfigWriter::merged($this->root, $changes))];
                } else {
                    @unlink($keyFile);
                    session_regenerate_id(true);
                    $_SESSION['uid'] = $uid;
                    $_SESSION['user'] = $f['admin'];
                    $this->redirect('dashboard');
                }
            } catch (\Throwable $e) {
                $err = $e->getMessage();
            }
        }

        $req = (new Requirements($this->cfg, $this->root, null, ''))->all();
        $this->render('setup', ['title' => 'ติดตั้งระบบ (Setup)', 'f' => $f, 'err' => $err, 'manual' => $manual, 'needKey' => $needKey, 'req' => $req, 'cmds' => Commands::all()], 200, false);
    }

    // ============================================================ dashboard etc.
    private function pageDashboard(): void
    {
        $servers = $this->store()->servers();
        $req = $this->requirements()->all();
        $this->render('dashboard', ['title' => 'แดชบอร์ด', 'servers' => $servers, 'sum' => Requirements::summary($req), 'req' => $req]);
    }

    private function pageRequirements(): void
    {
        $this->render('requirements', ['title' => 'ตรวจสอบ Package และการติดตั้ง', 'req' => $this->requirements()->all(), 'cmds' => Commands::all()]);
    }

    private function pageHistory(): void
    {
        $this->render('history', ['title' => 'ประวัติการทำงาน', 'rows' => $this->store()->recentLog(150)]);
    }

    /** รันคำสั่งจากแคตตาล็อก (ajax) */
    private function pageRun(): never
    {
        $id = (string)($_POST['id'] ?? '');
        $r = (new Runner($this->cfg, $this->root))->run($id);
        $this->store()->log((string)$_SESSION['user'], 'run', $id, $r['code'], $r['out']);
        $this->json($r);
    }

    // ================================================================== servers
    private function pageServers(): void
    {
        $this->render('servers', ['title' => 'MCP Servers', 'servers' => $this->store()->servers()]);
    }

    private function pageServer(): void
    {
        $s = $this->store()->server((int)($_GET['id'] ?? 0)) ?? $this->fail(404, 'ไม่พบเซิร์ฟเวอร์');
        $this->render('server', ['title' => $s['name'], 's' => $s,
            'cc' => ClientConfig::claudeCode($s), 'desk' => ClientConfig::desktop($s), 'mj' => ClientConfig::mcpJson([$s]),
            'canRun' => Commands::runAllowed($this->cfg)]);
    }

    private function pageServerForm(): void
    {
        $id = (int)($_GET['id'] ?? 0);
        $s = $id ? ($this->store()->server($id) ?? $this->fail(404, 'ไม่พบเซิร์ฟเวอร์')) : [
            'id' => 0, 'name' => '', 'description' => '', 'transport' => 'stdio', 'command' => '', 'args' => [], 'env' => [], 'url' => '', 'headers' => [], 'verify_ssl' => true, 'enabled' => true];
        $presets = Presets::all($this->publicUrl(), (string)$this->cfg->get('MCP_TOKEN', ''));
        if (!$id && isset($_GET['preset'], $presets[$_GET['preset']])) {
            $pr = $presets[$_GET['preset']];
            $s = array_merge($s, array_intersect_key($pr, $s));
        }
        $this->render('serverform', ['title' => $id ? 'แก้ไข ' . $s['name'] : 'เพิ่ม MCP Server', 's' => $s, 'presets' => $presets]);
    }

    private function pageServerSave(): void
    {
        $id = (int)($_POST['id'] ?? 0) ?: null;
        $name = trim((string)($_POST['name'] ?? ''));
        $tr = ($_POST['transport'] ?? '') === 'http' ? 'http' : 'stdio';
        $d = [
            'name' => $name, 'description' => mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255), 'transport' => $tr,
            'command' => trim((string)($_POST['command'] ?? '')), 'args' => $this->lines((string)($_POST['args'] ?? '')),
            'env' => [], 'url' => trim((string)($_POST['url'] ?? '')), 'headers' => [],
            'verify_ssl' => isset($_POST['verify_ssl']), 'enabled' => isset($_POST['enabled']),
        ];
        $errs = [];
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name)) $errs[] = 'ชื่อใช้ได้เฉพาะ A-Z a-z 0-9 _ - (ไม่เกิน 64 ตัว)';
        foreach ($this->lines((string)($_POST['env'] ?? '')) as $l) {
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=(.*)$/', $l, $m)) { $errs[] = "env ไม่ถูกต้อง: $l (ต้องเป็น KEY=VALUE)"; continue; }
            $d['env'][$m[1]] = $m[2];
        }
        foreach ($this->lines((string)($_POST['headers'] ?? '')) as $l) {
            if (!preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $l, $m)) { $errs[] = "header ไม่ถูกต้อง: $l (ต้องเป็น Name: value)"; continue; }
            $d['headers'][$m[1]] = $m[2];
        }
        if ($tr === 'stdio' && $d['command'] === '') $errs[] = 'ต้องระบุ command';
        if ($tr === 'http' && !preg_match('#^https?://[^\s]+$#i', $d['url'])) $errs[] = 'URL ต้องขึ้นต้นด้วย http:// หรือ https://';
        $dup = $this->store()->serverByName($name);
        if ($dup && $dup['id'] !== $id) $errs[] = 'ชื่อนี้ถูกใช้แล้ว';

        if ($errs) {
            $this->flash('err', implode(' • ', $errs));
            $d['id'] = $id ?? 0;
            $this->render('serverform', ['title' => $id ? 'แก้ไข' : 'เพิ่ม MCP Server', 's' => $d, 'presets' => []], 422);
            return;
        }
        $sid = $this->store()->saveServer($d, $id);
        $this->store()->log((string)$_SESSION['user'], $id ? 'server_update' : 'server_create', $name);
        $this->flash('ok', 'บันทึกแล้ว');
        $this->redirect('server', ['id' => $sid]);
    }

    private function pageServerDelete(): void
    {
        $s = $this->store()->server((int)($_POST['id'] ?? 0)) ?? $this->fail(404, 'ไม่พบเซิร์ฟเวอร์');
        $this->store()->deleteServer($s['id']);
        $this->store()->log((string)$_SESSION['user'], 'server_delete', $s['name']);
        $this->flash('ok', 'ลบ ' . $s['name'] . ' แล้ว');
        $this->redirect('servers');
    }

    private function pageServerToggle(): void
    {
        $s = $this->store()->server((int)($_POST['id'] ?? 0)) ?? $this->fail(404, 'ไม่พบเซิร์ฟเวอร์');
        $this->store()->setEnabled($s['id'], !$s['enabled']);
        $this->redirect('servers');
    }

    private function pageServerTest(): never
    {
        $s = $this->store()->server((int)($_POST['id'] ?? 0)) ?? $this->fail(404, 'ไม่พบเซิร์ฟเวอร์');
        if ($s['transport'] === 'stdio' && !Commands::runAllowed($this->cfg)) {
            $this->json(['ok' => false, 'message' => 'การทดสอบ stdio จะสั่งรันโปรแกรมบนเซิร์ฟเวอร์ จึงเปิดเฉพาะเมื่อเรียกจาก localhost (หรือตั้ง ALLOW_RUN=true)', 'server' => '', 'tools' => [], 'ms' => 0]);
        }
        @set_time_limit(90);
        $r = McpProbe::test($s);
        $this->store()->saveTest($s['id'], $r['ok'], $r['message'], count($r['tools']));
        $this->json($r);
    }

    private function pageExportJson(): void
    {
        $servers = array_values(array_filter($this->store()->servers(), fn($s) => $s['enabled']));
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename=".mcp.json"');
        echo ClientConfig::mcpJson($servers);
        exit;
    }

    private function pagePresets(): void
    {
        $this->render('presets', ['title' => 'เทมเพลต MCP Server', 'presets' => Presets::all($this->publicUrl(), (string)$this->cfg->get('MCP_TOKEN', '')), 'req' => $this->requirements()->all()]);
    }

    // ================================================== เครื่อง Proxmox (PVE_HOSTS ใน config.php)
    private function pveHosts(): array
    {
        return (array)$this->cfg->get('PVE_HOSTS', []);
    }

    private function pageProxmox(): void
    {
        $edit = (string)($_GET['edit'] ?? '');
        $hosts = $this->pveHosts();
        $f = ['name' => '', 'url' => 'https://', 'token_id' => 'mcp@pve!mcp', 'verify_ssl' => false, 'orig' => '', 'ssh' => '', 'ssh_key' => ''];
        if ($edit !== '' && isset($hosts[$edit])) $f = ['name' => $edit, 'orig' => $edit] + $hosts[$edit] + $f;
        $keyPath = str_replace('/', DIRECTORY_SEPARATOR, $this->root . '/logs/pve_ed25519');
        $this->render('proxmox', ['title' => 'เครื่อง Proxmox', 'hosts' => $hosts, 'f' => $f, 'keyPath' => $keyPath,
            'keyExists' => is_file($keyPath), 'isWin' => Env::os() === 'windows', 'allowExec' => (bool)$this->cfg->get('PVE_ALLOW_EXEC', false),
            'legacy' => (string)$this->cfg->get('PVE_URL', '') !== '' && (string)$this->cfg->get('PVE_TOKEN_SECRET', '') !== '' ? (string)$this->cfg->get('PVE_URL') : '',
            'writable' => is_writable($this->root . '/config.php') || (!is_file($this->root . '/config.php') && is_writable($this->root))]);
    }

    private function pageProxmoxSave(): void
    {
        $hosts = $this->pveHosts();
        $name = trim((string)($_POST['name'] ?? ''));
        $orig = (string)($_POST['orig'] ?? '');
        $url = rtrim(trim((string)($_POST['url'] ?? '')), '/');
        $tid = trim((string)($_POST['token_id'] ?? ''));
        $sec = trim((string)($_POST['token_secret'] ?? ''));
        $errs = [];
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $name)) $errs[] = 'ชื่อเครื่องใช้ได้เฉพาะ A-Z a-z 0-9 _ - (ไม่เกิน 32 ตัว)';
        if ($name !== $orig && isset($hosts[$name])) $errs[] = 'ชื่อนี้มีอยู่แล้ว';
        if (!preg_match('#^https://[^\s/]+(:\d+)?$#i', $url)) $errs[] = 'URL ต้องเป็นแบบ https://IP:8006 (ไม่มี path)';
        if (!preg_match('/^[^@\s]+@[^!\s]+![^\s]+$/', $tid)) $errs[] = 'Token ID ต้องเป็นแบบ user@realm!tokenname เช่น mcp@pve!mcp';
        if ($sec === '' && !isset($hosts[$orig])) $errs[] = 'ต้องใส่ Token Secret';
        $ssh = trim((string)($_POST['ssh'] ?? ''));
        $key = trim((string)($_POST['ssh_key'] ?? ''));
        if ($ssh !== '' && !preg_match('/^[A-Za-z0-9._-]+@[A-Za-z0-9.:_-]+$/', $ssh)) $errs[] = 'SSH ต้องเป็นแบบ user@host เช่น root@192.168.1.11';
        if ($key !== '' && !is_file($key)) $errs[] = 'ไม่พบไฟล์ SSH key: ' . $key;
        if ($errs) { $this->flash('err', implode(' • ', $errs)); $this->redirect('proxmox', $orig !== '' ? ['edit' => $orig] : []); }

        $entry = ['url' => $url, 'token_id' => $tid, 'token_secret' => $sec !== '' ? $sec : (string)($hosts[$orig]['token_secret'] ?? ''), 'verify_ssl' => isset($_POST['verify_ssl'])];
        if ($ssh !== '') $entry['ssh'] = $ssh;
        if ($key !== '') $entry['ssh_key'] = $key;
        if ($orig !== '' && $orig !== $name) unset($hosts[$orig]);
        $hosts[$name] = $entry;
        ksort($hosts);
        if (!ConfigWriter::save($this->root, ['PVE_HOSTS' => $hosts])) {
            $this->flash('err', 'เขียน config.php ไม่ได้ — ตรวจสิทธิ์การเขียนไฟล์');
        } else {
            $this->store()->log((string)$_SESSION['user'], 'pve_host_save', $name . ' ' . $url);
            $this->flash('ok', "บันทึกเครื่อง $name แล้ว — Claude จะเห็นใน tool pve_* (ค่า host=\"$name\") ตั้งแต่การเรียกครั้งถัดไป");
        }
        $this->redirect('proxmox');
    }

    private function pageProxmoxDelete(): void
    {
        $hosts = $this->pveHosts();
        $name = (string)($_POST['name'] ?? '');
        if (isset($hosts[$name])) {
            unset($hosts[$name]);
            ConfigWriter::save($this->root, ['PVE_HOSTS' => $hosts])
                ? $this->flash('ok', "ลบเครื่อง $name แล้ว") : $this->flash('err', 'เขียน config.php ไม่ได้');
            $this->store()->log((string)$_SESSION['user'], 'pve_host_delete', $name);
        }
        $this->redirect('proxmox');
    }

    private function pageProxmoxTest(): never
    {
        $name = (string)($_POST['name'] ?? '');
        $all = \Mcp\Tools\Proxmox::hosts($this->cfg);
        if (!isset($all[$name])) $this->json(['ok' => false, 'message' => 'ไม่พบเครื่องนี้']);
        try {
            $c = \Mcp\Tools\Proxmox::client($all[$name]);
            $v = $c->request('GET', '/version')['data'] ?? [];
            $nodes = array_map(fn($n) => $n['node'] . ' (' . ($n['status'] ?? '?') . ')', (array)($c->request('GET', '/nodes')['data'] ?? []));
            $msg = 'API ✔ Proxmox VE ' . ($v['version'] ?? '?') . ' · node: ' . (implode(', ', $nodes) ?: '-');
            $ok = true;
            if ($all[$name]['ssh_key'] !== '') {
                try {
                    $r = \Mcp\Tools\Proxmox::ssh($all[$name], $this->root, 'pct list | tail -n +2 | wc -l', 20);
                    if ($r['code'] === 0) $msg .= ' · SSH ✔ (LXC ' . trim($r['out']) . ' ตัว — ใช้ pve_ct_check / pve_ct_run ได้)';
                    else { $ok = false; $msg .= ' · SSH ✖ ' . mb_substr(trim($r['out']), 0, 300) . $this->sshHint($r['out']); }
                } catch (\Throwable $e) { $ok = false; $msg .= ' · SSH ✖ ' . $e->getMessage(); }
            } else {
                $msg .= ' · SSH: ยังไม่ได้ตั้ง (ไม่จำเป็น ยกเว้นต้องการให้ Claude รันคำสั่งใน LXC)';
            }
            $this->json(['ok' => $ok, 'message' => $msg]);
        } catch (\Throwable $e) {
            $m = $e->getMessage();
            if (str_contains($m, 'HTTP 401')) $m .= ' — Token ID/Secret ไม่ถูกต้อง';
            if (str_contains($m, 'SSL')) $m .= ' — ใบรับรองเป็น self-signed ให้ปิด "ตรวจใบรับรอง SSL"';
            $this->json(['ok' => false, 'message' => $m]);
        }
    }

    private function sshHint(string $out): string
    {
        return match (true) {
            str_contains($out, 'UNPROTECTED') || str_contains($out, 'bad permissions') => ' — สิทธิ์ไฟล์ key เปิดกว้างเกินไป รันคำสั่ง icacls/chmod ในหัวข้อ "ตั้ง SSH key"',
            str_contains($out, 'Permission denied') => ' — เครื่อง Proxmox ยังไม่มี public key นี้ใน /root/.ssh/authorized_keys',
            str_contains($out, 'not recognized') || str_contains($out, 'not found') && str_contains($out, 'ssh') => ' — ไม่พบโปรแกรม ssh (Windows: Settings > Optional features > OpenSSH Client)',
            str_contains($out, 'timed out') || str_contains($out, 'No route') => ' — เชื่อมต่อพอร์ต 22 ไม่ได้',
            default => '',
        };
    }

    // ================================================== อุปกรณ์เครือข่าย (pfSense / Omada / UniFi ใน config.php)
    /** ชนิด => [ชื่อ, คีย์ใน config, ชื่อพารามิเตอร์ของ tool, ฟิลด์ [key, label, kind(text|secret|bool), placeholder, required]] */
    public const NET = [
        'pfsense' => ['pfSense', 'PFSENSE_HOSTS', 'host', [
            ['url', 'URL', 'text', 'https://192.168.1.1', true],
            ['api_key', 'API key', 'secret', '', true],
            ['verify_ssl', 'ตรวจใบรับรอง SSL', 'bool', '', false]]],
        'omada' => ['TP-Link Omada', 'OMADA_CONTROLLERS', 'controller', [
            ['url', 'URL (Interface Access Address)', 'text', 'https://192.168.1.5:8043', true],
            ['omadac_id', 'Omada ID', 'text', '', true],
            ['client_id', 'Client ID', 'text', '', true],
            ['client_secret', 'Client Secret', 'secret', '', true],
            ['verify_ssl', 'ตรวจใบรับรอง SSL', 'bool', '', false]]],
        'unifi' => ['UniFi', 'UNIFI_CONSOLES', 'console', [
            ['url', 'URL ของ console', 'text', 'https://192.168.1.1', true],
            ['api_key', 'Network API key', 'secret', '', true],
            ['path', 'Path ของ API', 'text', '/proxy/network/integration', false],
            ['verify_ssl', 'ตรวจใบรับรอง SSL', 'bool', '', false]]],
    ];

    private function netHosts(string $type): array
    {
        return match ($type) {
            'pfsense' => \Mcp\Tools\Pfsense::hosts($this->cfg),
            'omada' => \Mcp\Tools\Omada::hosts($this->cfg),
            'unifi' => \Mcp\Tools\Unifi::hosts($this->cfg),
        };
    }

    private function netType(): string
    {
        $t = (string)($_POST['type'] ?? $_GET['type'] ?? '');
        if (!isset(self::NET[$t])) $this->fail(400, 'ชนิดอุปกรณ์ไม่ถูกต้อง');
        return $t;
    }

    private function pageNetwork(): void
    {
        $lists = []; $legacy = [];
        foreach (self::NET as $t => $def) {
            $lists[$t] = (array)$this->cfg->get($def[1], []);
            $legacy[$t] = array_diff_key($this->netHosts($t), $lists[$t]);   // เช่น pfSense จาก PFSENSE_URL เดิม
        }
        $edit = null;
        if (isset($_GET['type'], $_GET['edit'], self::NET[$_GET['type']]) && isset($lists[$_GET['type']][$_GET['edit']])) {
            $edit = ['type' => $_GET['type'], 'name' => (string)$_GET['edit'], 'v' => $lists[$_GET['type']][$_GET['edit']]];
        }
        $this->render('network', ['title' => 'อุปกรณ์เครือข่าย', 'lists' => $lists, 'legacy' => $legacy, 'edit' => $edit,
            'add' => isset($_GET['add'], self::NET[$_GET['add']]) ? (string)$_GET['add'] : '',
            'cloudKey' => (string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', ''),
            'writable' => is_writable($this->root . '/config.php') || (!is_file($this->root . '/config.php') && is_writable($this->root))]);
    }

    private function pageNetSave(): void
    {
        $t = $this->netType();
        [$label, $key, , $fields] = self::NET[$t];
        $list = (array)$this->cfg->get($key, []);
        $name = trim((string)($_POST['name'] ?? ''));
        $orig = (string)($_POST['orig'] ?? '');
        $old = $list[$orig] ?? [];
        $errs = [];
        if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $name)) $errs[] = 'ชื่อใช้ได้เฉพาะ A-Z a-z 0-9 _ - (ไม่เกิน 32 ตัว)';
        if ($name !== $orig && isset($list[$name])) $errs[] = 'ชื่อนี้มีอยู่แล้ว';
        $entry = [];
        foreach ($fields as [$f, $flabel, $kind, , $req]) {
            if ($kind === 'bool') { $entry[$f] = isset($_POST[$f]); continue; }
            $v = trim((string)($_POST[$f] ?? ''));
            if ($kind === 'secret' && $v === '') $v = (string)($old[$f] ?? '');   // เว้นว่าง = ใช้ค่าเดิม
            if ($f === 'url') {
                $v = rtrim($v, '/');
                if (!preg_match('#^https?://[^\s/]+(:\d+)?(/[^\s]*)?$#i', $v)) $errs[] = 'URL ต้องขึ้นต้นด้วย https://';
            }
            if ($f === 'path' && $v !== '' && !preg_match('#^/[A-Za-z0-9/_-]*$#', $v)) $errs[] = 'Path ต้องขึ้นต้นด้วย /';
            if ($req && $v === '') $errs[] = "ต้องใส่ $flabel";
            if ($v !== '' || $req) $entry[$f] = $v;
        }
        if ($errs) { $this->flash('err', implode(' • ', $errs)); $this->redirect('network', $orig !== '' ? ['type' => $t, 'edit' => $orig] : ['add' => $t]); }
        if ($orig !== '' && $orig !== $name) unset($list[$orig]);
        $list[$name] = $entry;
        ksort($list);
        if (!ConfigWriter::save($this->root, [$key => $list])) $this->flash('err', 'เขียน config.php ไม่ได้ — ตรวจสิทธิ์การเขียนไฟล์');
        else {
            $this->store()->log((string)$_SESSION['user'], 'net_save', "$t $name " . ($entry['url'] ?? ''));
            $this->flash('ok', "บันทึก $label \"$name\" แล้ว — กด ทดสอบ เพื่อตรวจการเชื่อมต่อ");
        }
        $this->redirect('network');
    }

    private function pageNetDelete(): void
    {
        $t = $this->netType();
        [$label, $key] = self::NET[$t];
        $list = (array)$this->cfg->get($key, []);
        $name = (string)($_POST['name'] ?? '');
        if (isset($list[$name])) {
            unset($list[$name]);
            ConfigWriter::save($this->root, [$key => $list]) ? $this->flash('ok', "ลบ $label \"$name\" แล้ว") : $this->flash('err', 'เขียน config.php ไม่ได้');
            $this->store()->log((string)$_SESSION['user'], 'net_delete', "$t $name");
        }
        $this->redirect('network');
    }

    private function pageNetTest(): never
    {
        @set_time_limit(90);
        $t = (string)($_POST['type'] ?? '');
        $name = (string)($_POST['name'] ?? '');
        try {
            if ($t === 'unifi-cloud') {
                $k = (string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', '');
                if ($k === '') $this->json(['ok' => false, 'message' => 'ยังไม่ได้ใส่ key']);
                $this->json(['ok' => true, 'message' => \Mcp\Tools\Unifi::testCloud($k)]);
            }
            if (!isset(self::NET[$t])) $this->json(['ok' => false, 'message' => 'ชนิดไม่ถูกต้อง']);
            $all = $this->netHosts($t);
            if (!isset($all[$name])) $this->json(['ok' => false, 'message' => 'ไม่พบเครื่องนี้']);
            $msg = match ($t) {
                'pfsense' => \Mcp\Tools\Pfsense::test($all[$name]),
                'omada' => \Mcp\Tools\Omada::test($all[$name]),
                'unifi' => \Mcp\Tools\Unifi::test($all[$name]),
            };
            $this->json(['ok' => true, 'message' => $msg]);
        } catch (\Throwable $e) {
            $m = $e->getMessage();
            if (str_contains($m, 'HTTP 401') || str_contains($m, 'HTTP 403')) $m .= ' — key/secret ไม่ถูกต้อง หรือสิทธิ์ไม่พอ';
            elseif (str_contains($m, 'HTTP 404')) $m .= ' — ไม่พบ API: ตรวจ URL/Path และว่าติดตั้ง/เปิด API แล้ว';
            elseif (str_contains($m, 'wrong version number')) $m .= ' — พอร์ตนี้เป็น HTTP ไม่ใช่ HTTPS: เปลี่ยน URL เป็น http:// หรือใช้พอร์ต HTTPS ของหน้าเว็บ';
            elseif (str_contains($m, 'SSL') || str_contains($m, 'certificate')) $m .= ' — ใบรับรองเป็น self-signed ให้ปิด "ตรวจใบรับรอง SSL"';
            elseif (str_contains($m, 'timed out') || str_contains($m, 'Could not connect') || str_contains($m, 'Failed to connect')) $m .= ' — เชื่อมต่อไม่ได้: ตรวจ IP/พอร์ต และไฟร์วอลล์';
            $this->json(['ok' => false, 'message' => mb_substr($m, 0, 500)]);
        }
    }

    private function pageNetCloudKey(): void
    {
        $k = trim((string)($_POST['key'] ?? ''));
        $clear = isset($_POST['clear']);
        if (!$clear && $k === '') { $this->flash('err', 'ใส่ key ก่อน'); $this->redirect('network'); }
        ConfigWriter::save($this->root, ['UNIFI_SITE_MANAGER_KEY' => $clear ? '' : $k])
            ? $this->flash('ok', $clear ? 'ลบ Site Manager key แล้ว' : 'บันทึก Site Manager key แล้ว') : $this->flash('err', 'เขียน config.php ไม่ได้');
        $this->store()->log((string)$_SESSION['user'], 'unifi_cloud_key', $clear ? 'clear' : 'set');
        $this->redirect('network');
    }

    // ================================================== เปิด/ปิด tool (DISABLED_TOOLS ใน config.php)
    private function pageTools(): void
    {
        $this->render('tools', ['title' => 'เปิด/ปิด tool', 'catalog' => \Mcp\Server::catalog($this->cfg),
            'off' => array_flip((array)$this->cfg->get('DISABLED_TOOLS', [])), 'readOnly' => (bool)$this->cfg->get('READ_ONLY', false)]);
    }

    private function pageToolsSave(): void
    {
        $all = [];
        foreach (\Mcp\Server::catalog($this->cfg) as $tools) foreach ($tools as $t) $all[] = $t['name'];
        $on = array_flip(array_map('strval', (array)($_POST['on'] ?? [])));
        $off = array_values(array_filter($all, fn($n) => !isset($on[$n])));
        if (ConfigWriter::save($this->root, ['DISABLED_TOOLS' => $off])) {
            $this->store()->log((string)$_SESSION['user'], 'tools_save', 'ปิด ' . count($off) . ' ตัว: ' . implode(', ', $off));
            $this->flash('ok', 'บันทึกแล้ว — เปิด ' . (count($all) - count($off)) . ' / ' . count($all) . ' tool (Claude เห็นผลเมื่อเชื่อมต่อใหม่)');
        } else $this->flash('err', 'เขียน config.php ไม่ได้');
        $this->redirect('tools');
    }

    // ================================================== ผู้ช่วย AI
    private ?AiStore $aiStore = null;

    private function ai(): AiStore
    {
        if (!$this->aiStore) { $this->aiStore = new AiStore($this->store()->db, $this->root); $this->aiStore->ensure(); }
        return $this->aiStore;
    }

    private function agent(): AiAgent
    {
        $user = (string)$_SESSION['user'];
        return new AiAgent($this->ai(), $this->cfg, function (string $a, string $d, string $o) use ($user) {
            $this->store()->log($user, $a, $d, null, $o);
        });
    }

    private function pageAi(): void
    {
        $uid = (int)$_SESSION['uid'];
        $chat = isset($_GET['chat']) ? $this->ai()->chat((int)$_GET['chat'], $uid) : null;
        $models = $this->ai()->activeModels();
        $this->render('ai', ['title' => 'ผู้ช่วย AI', 'chats' => $this->ai()->chats($uid), 'chat' => $chat, 'models' => $models,
            'messages' => $chat ? AiAgent::present($this->ai()->messages($chat['id'])) : [],
            'pending' => $chat ? $this->agent()->pendingView($chat['pending']) : null,
            'readOnly' => (bool)$this->cfg->get('READ_ONLY', false)]);
    }

    private function pageAiSend(): never
    {
        $uid = (int)$_SESSION['uid'];
        $text = trim((string)($_POST['text'] ?? ''));
        $modelRef = (int)($_POST['model'] ?? 0);
        if ($text === '') $this->json(['ok' => false, 'error' => 'พิมพ์ข้อความก่อน']);
        if (!$this->ai()->modelForChat($modelRef)) $this->json(['ok' => false, 'error' => 'เลือกโมเดลก่อน (เปิดใช้โมเดลได้ที่หน้า ผู้ให้บริการ AI)']);
        $_SESSION['ai_model'] = $modelRef;
        session_write_close();   // ไม่ล็อก session ระหว่างรอโมเดล (เปิดแท็บอื่นได้)
        $cid = (int)($_POST['chat'] ?? 0);
        if ($cid === 0) $cid = $this->ai()->createChat($uid, mb_substr(preg_replace('/\s+/', ' ', $text), 0, 60), $modelRef);
        else $this->ai()->updateChat($cid, ['model_ref' => $modelRef]);
        $chat = $this->ai()->chat($cid, $uid) ?? $this->json(['ok' => false, 'error' => 'ไม่พบห้องสนทนา']);
        $agent = $this->agent();
        $this->streamStart($agent, $cid);
        try {
            $r = $agent->send($chat, $text, ($_POST['tools'] ?? '1') === '1');
        } catch (\Throwable $e) {
            $this->json(['ok' => false, 'error' => $e->getMessage(), 'chat' => $cid]);
        }
        $this->json(['ok' => true, 'chat' => $cid] + $r);
    }

    private function pageAiApprove(): never
    {
        $chat = $this->ai()->chat((int)($_POST['chat'] ?? 0), (int)$_SESSION['uid']) ?? $this->json(['ok' => false, 'error' => 'ไม่พบห้องสนทนา']);
        $dec = json_decode((string)($_POST['decisions'] ?? '{}'), true);
        session_write_close();
        $agent = $this->agent();
        $this->streamStart($agent, (int)$chat['id']);
        try {
            $r = $agent->resolve($chat, is_array($dec) ? array_map('boolval', $dec) : [], ($_POST['remember'] ?? '') === '1');
        } catch (\Throwable $e) {
            $this->json(['ok' => false, 'error' => $e->getMessage(), 'chat' => $chat['id']]);
        }
        $this->json(['ok' => true, 'chat' => $chat['id']] + $r);
    }

    private function pageAiAutoClear(): never
    {
        $chat = $this->ai()->chat((int)($_POST['chat'] ?? 0), (int)$_SESSION['uid']) ?? $this->json(['ok' => false, 'error' => 'ไม่พบห้องสนทนา']);
        $this->ai()->updateChat($chat['id'], ['auto_approve' => null]);
        $this->store()->log((string)$_SESSION['user'], 'ai_auto_approve_clear', (string)$chat['id']);
        $this->json(['ok' => true]);
    }

    private function pageAiChatDelete(): void
    {
        $this->ai()->deleteChat((int)($_POST['chat'] ?? 0), (int)$_SESSION['uid']);
        $this->redirect('ai');
    }

    private function pageAiProviders(): void
    {
        $id = (int)($_GET['id'] ?? 0);
        $edit = isset($_GET['edit']) ? $this->ai()->provider((int)$_GET['edit']) : null;
        $preset = (string)($_GET['preset'] ?? 'anthropic');
        if (!isset(AiClient::PRESETS[$preset])) $preset = 'custom';
        $f = $edit ?? ['id' => 0, 'name' => AiClient::PRESETS[$preset]['label'], 'preset' => $preset, 'kind' => AiClient::PRESETS[$preset]['kind'],
                       'base_url' => AiClient::PRESETS[$preset]['base'], 'enabled' => true, 'has_key' => false, 'key_hint' => ''];
        $prov = $id ? $this->ai()->provider($id) : null;
        $this->render('aiproviders', ['title' => 'ผู้ให้บริการ AI', 'providers' => $this->ai()->providers(), 'f' => $f,
            'prov' => $prov, 'models' => $prov ? $this->ai()->models($id) : [], 'showForm' => $edit !== null || isset($_GET['preset'])]);
    }

    private function pageAiProviderSave(): void
    {
        $id = (int)($_POST['id'] ?? 0);
        $preset = (string)($_POST['preset'] ?? 'custom');
        if (!isset(AiClient::PRESETS[$preset])) $preset = 'custom';
        $kind = ($_POST['kind'] ?? '') === 'anthropic' ? 'anthropic' : 'openai';
        $d = ['name' => trim((string)($_POST['name'] ?? '')), 'preset' => $preset, 'kind' => $kind,
              'base_url' => AiClient::normalizeBase($kind, (string)($_POST['base_url'] ?? '')), 'enabled' => isset($_POST['enabled'])];
        $key = trim((string)($_POST['api_key'] ?? ''));
        $errs = [];
        if ($d['name'] === '' || mb_strlen($d['name']) > 64) $errs[] = 'ต้องตั้งชื่อ (ไม่เกิน 64 ตัว)';
        if (!preg_match('#^https?://[^\s]+$#i', $d['base_url'])) $errs[] = 'Base URL ต้องขึ้นต้นด้วย https:// (หรือ http:// สำหรับเครื่องในวงแลน)';
        if ($id === 0 && $key === '' && AiClient::PRESETS[$preset]['key']) $errs[] = 'ต้องใส่ API key';
        if ($errs) { $this->flash('err', implode(' • ', $errs)); $this->redirect('aiproviders', $id ? ['edit' => $id] : ['preset' => $preset]); }
        try {
            $id = $this->ai()->saveProvider($d, $key !== '' ? $key : ($id ? null : ''), $id ?: null);
        } catch (\PDOException $e) {
            $this->flash('err', str_contains($e->getMessage(), 'Duplicate') ? 'ชื่อนี้มีอยู่แล้ว' : $e->getMessage());
            $this->redirect('aiproviders', ['preset' => $preset]);
        }
        $this->store()->log((string)$_SESSION['user'], 'ai_provider_save', $d['name'] . ' ' . $d['base_url']);
        $this->flash('ok', 'บันทึกแล้ว — กด "ทดสอบ / ดึงรายชื่อโมเดล" แล้วเปิดใช้โมเดลที่ต้องการ');
        $this->redirect('aiproviders', ['id' => $id]);
    }

    private function pageAiProviderDelete(): void
    {
        $p = $this->ai()->provider((int)($_POST['id'] ?? 0));
        if ($p) { $this->ai()->deleteProvider($p['id']); $this->store()->log((string)$_SESSION['user'], 'ai_provider_delete', $p['name']); $this->flash('ok', 'ลบ ' . $p['name'] . ' แล้ว'); }
        $this->redirect('aiproviders');
    }

    private function pageAiProviderToggle(): void
    {
        $p = $this->ai()->provider((int)($_POST['id'] ?? 0)) ?? $this->fail(404, 'ไม่พบผู้ให้บริการ');
        $this->ai()->setProviderEnabled($p['id'], !$p['enabled']);
        $this->redirect('aiproviders', ($_POST['back'] ?? '') === 'detail' ? ['id' => $p['id']] : []);
    }

    private function pageAiProviderTest(): never
    {
        $p = $this->ai()->provider((int)($_POST['id'] ?? 0)) ?? $this->json(['ok' => false, 'message' => 'ไม่พบผู้ให้บริการ']);
        $t = microtime(true);
        try {
            $list = (new AiClient($p['kind'], $p['base_url'], $this->ai()->apiKey($p['id']), $p['preset']))->listModels();
            $new = $this->ai()->syncModels($p['id'], $list);
            $msg = 'เชื่อมต่อได้ — พบ ' . count($list) . ' โมเดล' . ($new ? " (ใหม่ $new)" : '') . ' · ' . round((microtime(true) - $t) * 1000) . ' ms';
            $this->ai()->saveProviderTest($p['id'], true, $msg);
            $this->json(['ok' => true, 'message' => $msg]);
        } catch (\Throwable $e) {
            $this->ai()->saveProviderTest($p['id'], false, $e->getMessage());
            $this->json(['ok' => false, 'message' => $e->getMessage() . ' — ถ้าผู้ให้บริการนี้ไม่มีรายการโมเดล ให้เพิ่มชื่อโมเดลเองด้านล่าง']);
        }
    }

    private function pageAiModelSave(): void
    {
        $p = $this->ai()->provider((int)($_POST['provider'] ?? 0)) ?? $this->fail(404, 'ไม่พบผู้ให้บริการ');
        $n = $this->ai()->saveModelSelection($p['id'], (array)($_POST['models'] ?? []));
        $this->store()->log((string)$_SESSION['user'], 'ai_models_save', $p['name'] . " เปิด $n โมเดล");
        $this->flash('ok', "บันทึกแล้ว — เปิดใช้ $n โมเดลของ {$p['name']}" . ($n && !$p['enabled'] ? ' (ผู้ให้บริการนี้ยังปิดอยู่ กด เปิดใช้ ก่อน)' : '') . ($n ? ' · เลือกใช้ได้ที่หน้า ผู้ช่วย AI' : ''));
        $this->redirect('aiproviders', ['id' => $p['id']]);
    }

    private function pageAiModelAdd(): void
    {
        $pid = (int)($_POST['provider'] ?? 0);
        $m = trim((string)($_POST['model_id'] ?? ''));
        if ($this->ai()->provider($pid) && preg_match('#^[\w.:/@+-]{1,200}$#u', $m)) { $this->ai()->addModel($pid, $m); $this->flash('ok', "เพิ่มและเปิดใช้โมเดล $m แล้ว"); }
        else $this->flash('err', 'ชื่อโมเดลไม่ถูกต้อง');
        $this->redirect('aiproviders', ['id' => $pid]);
    }

    // ================================================== Claude มือถือ / เว็บ
    private function pageMobile(): void
    {
        $oauth = new OAuth($this->cfg);
        $base = $oauth->base();
        $host = (string)parse_url($base, PHP_URL_HOST);
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $private = $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.lan') || str_ends_with($host, '.internal')
            || ($isIp && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);
        $checks = [
            ['https', str_starts_with($base, 'https://'), 'URL เป็น HTTPS', 'Claude ต้องการ HTTPS (ตั้ง PUBLIC_URL ถ้าอยู่หลัง Tunnel/Proxy)'],
            ['public', !$private, 'เข้าถึงจากอินเทอร์เน็ตได้ (ไม่ใช่ localhost/IP ภายใน)', 'Claude มือถือเชื่อมผ่านคลาวด์ของ Anthropic จึงต้องเข้าถึง URL นี้ได้จากภายนอก — ใช้ Cloudflare Tunnel หรือเปิดพอร์ตผ่าน reverse proxy'],
            ['oauth', $this->metadataOk($base . '/.well-known/oauth-authorization-server'), 'OAuth metadata ตอบกลับถูกต้อง', 'ตรวจ .htaccess/Alias และฐานข้อมูล'],
            ['prm', $this->metadataOk($base . '/.well-known/oauth-protected-resource'), 'Protected-resource metadata ตอบกลับถูกต้อง', ''],
        ];
        $this->render('mobile', ['title' => 'เชื่อม Claude (เว็บ / Android / iOS)', 'base' => $base, 'checks' => $checks, 'publicSet' => (string)$this->cfg->get('PUBLIC_URL', '') !== '']);
    }

    private function metadataOk(string $url): bool
    {
        if (!extension_loaded('curl')) return false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
        $b = curl_exec($ch);
        $ok = $b !== false && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 && is_array(json_decode((string)$b, true));
        curl_close($ch);
        return $ok;
    }

    // =================================================================== helpers
    private function store(): Store
    {
        return $this->store ??= new Store(Store::connect($this->cfg));
    }

    private function requirements(): Requirements
    {
        try {
            return new Requirements($this->cfg, $this->root, $this->store()->db);
        } catch (\Throwable $e) {
            return new Requirements($this->cfg, $this->root, null, $e->getMessage());
        }
    }

    private function publicUrl(): string
    {
        return (new OAuth($this->cfg))->base() . '/';   // ต้องมี / ท้าย ไม่เช่นนั้น Apache redirect 301
    }

    /** @return list<string> */
    private function lines(string $t): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $t) ?: []), fn($l) => $l !== ''));
    }

    public function canRun(): bool
    {
        return Commands::runAllowed($this->cfg);
    }

    public function csrf(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    }

    public function url(string $p, array $q = []): string
    {
        return 'index.php?' . http_build_query(['p' => $p] + $q);
    }

    private function redirect(string $p, array $q = []): never
    {
        header('Location: ' . $this->url($p, $q));
        exit;
    }

    private function flash(string $type, string $msg): void
    {
        $_SESSION['flash'] = [$type, $msg];
    }

    private bool $streaming = false;

    /**
     * stream=1: ตอบเป็น NDJSON (หนึ่งบรรทัดต่อเหตุการณ์) ให้หน้าเว็บแสดง กำลังคิด / กำลังเรียก tool ระหว่างรอ
     * บรรทัดสุดท้ายคือผลลัพธ์เต็ม (type=done) — json() จะเขียนบรรทัดนั้นเอง
     */
    private function streamStart(AiAgent $agent, int $chatId): void
    {
        if (($_POST['stream'] ?? '') !== '1') return;
        $this->streaming = true;
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        ignore_user_abort(true);   // ปิดแท็บกลางทาง งานยังทำต่อจนจบ (ผลบันทึกในห้องสนทนา)
        $emit = function (array $e): void {
            echo json_encode($e, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
            @flush();
        };
        $emit(['type' => 'start', 'chat' => $chatId]);
        $agent->progress = $emit;
    }

    private function json(array $d): never
    {
        if ($this->streaming) {
            echo json_encode(['type' => 'done'] + $d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
            exit;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    private function fail(int $code, string $msg): never
    {
        $this->render('error', ['title' => 'ไม่สามารถดำเนินการได้', 'message' => $msg], $code);
        exit;
    }

    private function render(string $view, array $data = [], int $status = 200, bool $layout = true): void
    {
        http_response_code($status);
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $data += ['title' => 'MCP Manager'];
        extract($data, EXTR_SKIP);
        $app = $this;
        $isLoggedIn = !empty($_SESSION['uid']);
        $inner = __DIR__ . '/views/' . $view . '.php';
        ob_start();
        require $inner;
        $content = (string)ob_get_clean();
        require __DIR__ . '/views/layout.php';
    }
}
