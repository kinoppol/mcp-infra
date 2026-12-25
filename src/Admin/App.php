<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\{Access, Config, OAuth};

require_once __DIR__ . '/helpers.php';

/** Front controller ของหน้าจัดการ MCP Server (route ด้วย ?p=) */
final class App
{
    private Config $cfg;
    private ?Store $store = null;
    private const PAGES = [
        'login', 'logout', 'setup', 'sso', 'ssocallback', 'loginsave', 'dashboard', 'requirements', 'servers', 'server', 'serverform', 'serversave', 'serverdelete',
        'servertoggle', 'servertest', 'run', 'presets', 'mobile', 'history', 'account', 'exportjson',
        'proxmox', 'proxmoxsave', 'proxmoxdelete', 'proxmoxtest', 'network', 'netsave', 'netdelete', 'nettest', 'netcloudkey', 'netexport', 'netimport', 'tools', 'toolssave',
        'guestpass', 'guestpasssave', 'guestpasstoggle', 'guestpassdelete', 'guestpasssecret', 'guestpassrun', 'radiusdbsave',
        'topology', 'topodata', 'floorplan', 'plandata', 'planimage', 'plansave', 'planscale', 'plandelete', 'planplace', 'planlayout', 'planomada', 'alerts', 'database', 'dbmigrate', 'dbaccept', 'dbbackup', 'update', 'updatecheck', 'updaterun',
        'ai', 'aisend', 'aiapprove', 'aichatdelete', 'aiautoclear',
        'aiproviders', 'aiprovidersave', 'aiproviderdelete', 'aiprovidertoggle', 'aiprovidertest', 'aimodelsave', 'aimodeladd',
        'users', 'usersave', 'userdelete', 'tokencreate', 'tokendelete',
    ];
    private const PUBLIC = ['login', 'setup', 'sso', 'ssocallback'];
    /** หน้าที่เฉพาะ admin: ตั้งค่าระบบ, ดู/แก้ secret, รันคำสั่งบนเซิร์ฟเวอร์, จัดการผู้ใช้ */
    private const ADMIN_ONLY = [
        'requirements', 'run', 'serverform', 'serversave', 'serverdelete', 'servertoggle', 'presets',
        'proxmox', 'proxmoxsave', 'proxmoxdelete', 'netsave', 'netdelete', 'netcloudkey', 'netexport', 'netimport', 'toolssave',
        'guestpass', 'guestpasssave', 'guestpasstoggle', 'guestpassdelete', 'guestpasssecret', 'guestpassrun', 'radiusdbsave',
        'users', 'usersave', 'userdelete', 'loginsave', 'update', 'updatecheck', 'updaterun', 'database', 'dbmigrate', 'dbaccept', 'dbbackup',
    ];
    /** ผู้ใช้ที่ล็อกอินอยู่ (โหลดจากฐานข้อมูลทุกคำขอ — ปิดใช้งาน/เปลี่ยนบทบาทมีผลทันที) */
    private ?array $me = null;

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
        // Lax (ไม่ใช่ Strict): ให้ cookie ไปกับลิงก์/redirect จากเว็บอื่น เช่น กลับจาก RVC-ONE — ฟอร์ม POST ทุกตัวมี CSRF token อยู่แล้ว
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => Env::isHttps(), 'path' => '/']);
        session_start();
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; form-action 'self'");
        header('Cache-Control: no-store');

        $p = (string)($_GET['p'] ?? 'dashboard');
        if (!in_array($p, self::PAGES, true)) $p = 'dashboard';

        try {
            $installed = $this->installed();
            if (!$installed && $p !== 'setup') $this->redirect('setup');
            if ($installed && $p === 'setup') $this->redirect('login');
            if ($installed && !in_array($p, self::PUBLIC, true) && empty($_SESSION['uid'])) $this->redirect('login');
            if ($installed && !empty($_SESSION['uid']) && $p !== 'logout') {
                $this->store()->ensureUsers();
                $this->me = $this->store()->userById((int)$_SESSION['uid']);
                if (!$this->me || !empty($this->me['disabled'])) {
                    $_SESSION = [];
                    session_regenerate_id(true);
                    $this->flash('err', 'บัญชีนี้ถูกปิดใช้งานหรือถูกลบ — ติดต่อผู้ดูแลระบบ');
                    $this->redirect('login');
                }
                $_SESSION['user'] = $this->me['username'];
                if (in_array($p, self::ADMIN_ONLY, true) && !$this->isAdmin()) $this->fail(403, 'หน้านี้สำหรับผู้ดูแลระบบ (admin) เท่านั้น');
                // guest (ผู้ใช้ SSO ที่ยังไม่ได้รับมอบหมาย): ดูได้เฉพาะสถานะอุปกรณ์และผังเครือข่าย
                if (Access::isGuest($this->me) && !in_array($p, Access::GUEST_PAGES, true) && !in_array($p, self::PUBLIC, true)) {
                    $this->fail(403, 'บัญชีของคุณดูได้เฉพาะสถานะอุปกรณ์และผังเครือข่าย — ติดต่อผู้ดูแลระบบเพื่อขอสิทธิ์ใช้งานส่วนอื่น');
                }
            }

            if ($_SERVER['REQUEST_METHOD'] === 'POST' && $p !== 'ssocallback') {   // ssocallback ใช้ state ของ SSO แทน CSRF token
                $t = (string)($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
                if (!hash_equals($this->csrf(), $t)) $this->fail(400, 'CSRF token ไม่ถูกต้อง — โหลดหน้าใหม่แล้วลองอีกครั้ง');
            }
            $this->{'page' . $p}();
        } catch (\Throwable $e) {
            error_log('[admin] ' . $e);
            try {
                while (ob_get_level() > 0) ob_end_clean();
                $this->render('error', ['title' => 'เกิดข้อผิดพลาด', 'message' => $e->getMessage()], 500, !empty($this->me));
            } catch (\Throwable $e2) {
                error_log('[admin] render error: ' . $e2);
                throw $e;   // index.php แสดงข้อความแบบเรียบ
            }
        }
    }

    // ===================================================================== auth
    private function pageLogin(): void
    {
        if (!empty($_SESSION['uid'])) $this->redirect('dashboard');
        $sso = new Sso($this->cfg);
        // โหมด SSO อย่างเดียว: ซ่อนฟอร์มรหัสผ่าน เหลือลิงก์สำรองสำหรับ admin (?admin=1) เผื่อ SSO มีปัญหา
        $adminOnly = !$sso->passwordForAll();
        $showForm = !$adminOnly || isset($_GET['admin']) || !empty($_SESSION['2fa_pending']) || $_SERVER['REQUEST_METHOD'] === 'POST';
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
                $this->store()->ensureUsers();
                $u = $this->store()->user(trim((string)($_POST['username'] ?? '')));
                if ($u && !empty($u['disabled'])) $u = null;   // บัญชีที่ถูกปิดใช้งาน — ตอบเหมือนรหัสผิด
                if ($u && $adminOnly && $u['role'] !== 'admin') $u = null;   // โหมด SSO: รหัสผ่านใช้ได้เฉพาะ admin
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
        if (isset($_SESSION['sso_err'])) { $err = (string)$_SESSION['sso_err']; unset($_SESSION['sso_err']); }
        $this->render('login', ['title' => 'เข้าสู่ระบบ', 'err' => $err, 'step2' => !empty($_SESSION['2fa_pending']),
            'ssoOn' => $sso->enabled(), 'showForm' => $showForm, 'adminOnly' => $adminOnly], 200, false);
    }

    // ===================================================================== SSO (RVC-ONE)
    /** เริ่ม SSO: state สุ่มใน session แล้วพาไป RVC-ONE — URL นี้ใส่ในช่อง "URL เริ่ม SSO ของแอป" ได้ */
    private function pageSso(): never
    {
        $sso = new Sso($this->cfg);
        if (!$sso->enabled()) { $_SESSION['sso_err'] = 'ระบบนี้ยังไม่เปิดใช้การเข้าสู่ระบบผ่าน RVC-ONE'; $this->redirect('login'); }
        $state = bin2hex(random_bytes(16));
        $_SESSION['sso_state'] = ['v' => $state, 'at' => time()];
        // สำเนา state ใน cookie แยก (SameSite=None) — ส่งไปถึง callback ได้แม้ IdP ส่งกลับมาทาง http แล้วต่อไป https
        // (เบราว์เซอร์ถือว่า http/https ของโดเมนเดียวกันเป็นคนละเว็บ cookie session จึงไม่ถูกส่ง)
        $this->ssoStateCookie($state . '.' . time(), time() + 600);
        header('Location: ' . $sso->authorizeUrl($state));
        exit;
    }

    /** ปลายทางจาก public/auth/sso-callback.php (ส่งต่อแบบ same-site เพื่อให้มี cookie session) */
    private function pageSsoCallback(): never
    {
        $sso = new Sso($this->cfg);
        $deny = function (int $code, string $msg) use ($sso): never {
            unset($_SESSION['sso_state']);
            $this->render('login', ['title' => 'เข้าสู่ระบบ', 'err' => $msg, 'step2' => false, 'ssoOn' => $sso->enabled(),
                'showForm' => $sso->passwordForAll(), 'adminOnly' => !$sso->passwordForAll()], $code, false);
            exit;
        };
        if (!$sso->enabled()) $deny(403, 'ระบบนี้ยังไม่เปิดใช้การเข้าสู่ระบบผ่าน RVC-ONE');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $e = (string)($_GET['error'] ?? '');
            $deny($e === 'access_denied' ? 200 : 400, match ($e) {
                'access_denied' => 'ยกเลิกการเข้าสู่ระบบผ่าน RVC-ONE แล้ว (ไม่ได้อนุญาตให้ระบบนี้เข้าถึงข้อมูล)',
                'no_post' => 'ไม่ได้รับข้อมูลยืนยันตัวตนจาก RVC-ONE — ตรวจว่า redirect_uri ที่ลงทะเบียนไม่ถูก redirect (เช่น http → https) ระหว่างทาง',
                default => 'RVC-ONE แจ้งข้อผิดพลาด: ' . mb_substr($e, 0, 80),
            });
        }
        // ตรวจ state กัน CSRF: เก็บไว้ต้องตรง (อายุ ≤ 10 นาที) · ไม่ได้เก็บและ state ว่าง = เปิดจากหน้า Workspace ของ IdP (ใช้ได้)
        $posted = (string)($_POST['state'] ?? '');
        $saved = $_SESSION['sso_state'] ?? null;
        if (!$saved && preg_match('/^([a-f0-9]{32})\.(\d+)$/', (string)($_COOKIE[self::SSO_COOKIE] ?? ''), $m)) $saved = ['v' => $m[1], 'at' => (int)$m[2]];
        unset($_SESSION['sso_state']);
        if (isset($_COOKIE[self::SSO_COOKIE])) $this->ssoStateCookie('', time() - 3600);
        if ($saved) {
            if ($posted === '' || !hash_equals((string)$saved['v'], $posted)) $deny(400, 'คำขอเข้าสู่ระบบไม่ถูกต้อง (state ไม่ตรง) — เริ่มเข้าสู่ระบบใหม่อีกครั้ง');
            if (time() - (int)$saved['at'] > 600) $deny(400, 'คำขอเข้าสู่ระบบหมดเวลา — เริ่มเข้าสู่ระบบใหม่อีกครั้ง');
        } elseif ($posted !== '') {
            $deny(400, 'คำขอเข้าสู่ระบบไม่ถูกต้อง (ไม่พบ state ใน session) — เริ่มเข้าสู่ระบบใหม่จากหน้านี้');
        }
        try {
            $info = $sso->verify((string)($_POST['token_id'] ?? ''), (string)($_POST['token_key'] ?? ''));
        } catch (\RuntimeException $e) {
            $deny(401, $e->getMessage());
        }
        $st = $this->store();
        $ssoId = (string)$info['id'];
        $display = Sso::displayName($info);
        $u = $st->userBySso($ssoId);
        if (!$u) {
            $id = $st->createSsoUser($ssoId, $display, (string)($info['username'] ?? ''));
            $u = $st->userById($id);
            $st->log($u['username'], 'sso_user_create', "RVC-ONE #$ssoId · $display — บทบาท guest รอ admin มอบหมาย");
        } elseif ($display !== '' && $u['display_name'] !== $display) {
            $st->updateUser((int)$u['id'], ['display_name' => mb_substr($display, 0, 120)]);
        }
        if (!empty($u['disabled'])) $deny(403, 'บัญชีนี้ถูกปิดใช้งาน — ติดต่อผู้ดูแลระบบ');
        $st->log($u['username'], 'sso_login', 'RVC-ONE');
        $this->finishLogin($u, 'sso');
    }

    private const SSO_COOKIE = 'mcpsso';

    private function ssoStateCookie(string $v, int $exp): void
    {
        $secure = Env::isHttps();
        setcookie(self::SSO_COOKIE, $v, ['expires' => $exp, 'path' => '/', 'httponly' => true, 'secure' => $secure, 'samesite' => $secure ? 'None' : 'Lax']);
    }

    /** admin ตั้งวิธีเข้าสู่ระบบ + ค่า SSO (เขียน config.php) */
    private function pageLoginSave(): void
    {
        $mode = (string)($_POST['login_mode'] ?? 'password');
        if (!isset(Sso::MODES[$mode])) $mode = 'password';
        $changes = ['LOGIN_MODE' => $mode];
        foreach (['OA_CLIENT_ID', 'OA_REDIRECT_URI', 'OA_AUTHORIZE_URL', 'OA_VERIFY_URL'] as $k) {
            if (isset($_POST[$k])) $changes[$k] = trim((string)$_POST[$k]);
        }
        $secret = trim((string)($_POST['OA_CLIENT_SECRET'] ?? ''));
        if ($secret !== '') $changes['OA_CLIENT_SECRET'] = $secret;   // ว่าง = ใช้ค่าเดิม
        foreach (['OA_REDIRECT_URI', 'OA_AUTHORIZE_URL', 'OA_VERIFY_URL'] as $k) {
            if (($changes[$k] ?? '') !== '' && !preg_match('#^https?://#i', $changes[$k])) { $this->flash('err', "$k ต้องขึ้นต้นด้วย http:// หรือ https://"); $this->redirect('users'); }
        }
        $next = new Sso($this->cfg->with($changes));
        if ($mode !== 'password' && !$next->configured()) { $this->flash('err', 'ตั้งค่า SSO ยังไม่ครบ (client_id, client_secret, redirect_uri) — ยังเปิดใช้ SSO ไม่ได้'); $this->redirect('users'); }
        if (!ConfigWriter::save($this->root, $changes)) { $this->flash('err', 'เขียน config.php ไม่ได้ — ตรวจสิทธิ์การเขียนไฟล์'); $this->redirect('users'); }
        $this->store()->log($this->me['username'], 'login_mode', Sso::MODES[$mode] . (isset($changes['OA_CLIENT_SECRET']) ? ' · เปลี่ยน client secret' : ''));
        $this->flash('ok', 'บันทึกวิธีเข้าสู่ระบบแล้ว: ' . Sso::MODES[$mode]);
        $this->redirect('users');
    }

    private function finishLogin(array $u, string $via = 'password'): never
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['via'] = $via;   // sso = ยืนยันตัวตนที่ RVC-ONE แล้ว (มี OTP ของ IdP) — ไม่ต้องเตือนเรื่อง 2FA
        $_SESSION['user'] = $u['username'];
        $this->store()->touchLogin((int)$u['id']);
        Migrator::for($this->store()->db, $this->root)->upgrade('login: ' . $u['username']);   // รัน migration ใหม่ของเวอร์ชันถัดไปอัตโนมัติ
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
        $newToken = $_SESSION['new_token'] ?? null;   // แสดงครั้งเดียวหลังสร้าง
        unset($_SESSION['new_token']);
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
            'setup' => $setup, 'newCodes' => $newCodes, 'recLeft' => $recLeft,
            'tokens' => $st->tokens((int)$u['id']), 'newToken' => $newToken, 'mcpUrl' => $this->publicUrl()]);
    }

    // ============================================== token ส่วนตัว (MCP client)
    private function pageTokenCreate(): void
    {
        $name = trim((string)($_POST['name'] ?? ''));
        if (!preg_match('/^[\p{L}\p{N} _.\-]{1,64}$/u', $name)) { $this->flash('err', 'ตั้งชื่อ token 1–64 ตัว เช่น "Claude Code โน้ตบุ๊ก"'); $this->redirect('account'); }
        $days = (int)($_POST['days'] ?? 90);
        if (!in_array($days, [0, 7, 30, 90, 365], true)) $days = 90;
        $token = Access::newToken();
        $this->store()->createToken((int)$this->me['id'], $name, $token, $days ?: null);
        $this->store()->log($this->me['username'], 'token_create', $name . ' · ' . ($days ? "$days วัน" : 'ไม่หมดอายุ'));
        $sid = (int)($_POST['server'] ?? 0);
        $_SESSION['new_token'] = ['name' => $name, 'token' => $token, 'server' => $sid];
        if ($sid) $this->redirect('server', ['id' => $sid, 't' => 1]);   // สร้างจากหน้าเชื่อมต่อ MCP Server → กลับไปหน้านั้นพร้อมคำสั่งที่เติม token แล้ว
        $this->redirect('account', ['t' => 1]);
    }

    private function pageTokenDelete(): void
    {
        if ($this->store()->deleteToken((int)($_POST['id'] ?? 0), (int)$this->me['id'])) {
            $this->store()->log($this->me['username'], 'token_revoke', (string)($_POST['name'] ?? ''));
            $this->flash('ok', 'ยกเลิก token แล้ว — client ที่ใช้ token นี้จะเชื่อมต่อไม่ได้ทันที');
        }
        $this->redirect('account', ['t' => 1]);
    }

    // ================================================ จัดการผู้ใช้ (admin)
    private function pageUsers(): void
    {
        $edit = isset($_GET['edit']) ? $this->store()->userById((int)$_GET['edit']) : null;
        $this->render('users', ['title' => 'ผู้ใช้งาน', 'users' => $this->store()->users(), 'edit' => $edit, 'add' => isset($_GET['add']), 'meId' => (int)$this->me['id'],
            'login' => ['mode' => Sso::mode($this->cfg), 'cfg' => $this->cfg, 'configured' => (new Sso($this->cfg))->configured(), 'startUrl' => preg_replace('#/admin/index\.php\?.*$#', '/auth/login.php', $this->absUrl('sso'))],
            'devices' => \Mcp\Server::devices($this->cfg), 'assigned' => $this->store()->allAssigned(),
            'mcpServers' => array_column($this->store()->servers(), 'enabled', 'name')]);
    }

    private function pageUserSave(): void
    {
        $st = $this->store();
        $id = (int)($_POST['id'] ?? 0);
        $role = (string)($_POST['role'] ?? 'viewer');
        $display = mb_substr(trim((string)($_POST['display_name'] ?? '')), 0, 120);
        $pw = (string)($_POST['password'] ?? '');
        $back = fn(string $err) => [$this->flash('err', $err), $this->redirect('users', $id ? ['edit' => $id] : ['add' => 1])];
        if (!Access::validRole($role)) $back('บทบาทไม่ถูกต้อง');
        if ($pw !== '' && strlen($pw) < 8) $back('รหัสผ่านต้องยาวอย่างน้อย 8 ตัวอักษร');

        if ($id === 0) {
            $name = trim((string)($_POST['username'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $name)) $back('ชื่อผู้ใช้ต้องยาว 3–64 ตัว (A-Z a-z 0-9 _ . -)');
            if ($st->user($name)) $back("มีผู้ใช้ชื่อ $name แล้ว");
            if ($pw === '') $back('ตั้งรหัสผ่านเริ่มต้นก่อน');
            $newId = $st->createUser($name, $pw, $role, $display);
            $this->saveDevices($newId, ['device_scope' => 'all']);
            $st->log($this->me['username'], 'user_create', "$name ($role)");
            $this->flash('ok', "เพิ่มผู้ใช้ $name แล้ว — แจ้งรหัสผ่านเริ่มต้นให้เจ้าของบัญชีทางช่องทางที่ปลอดภัย และให้เปลี่ยนรหัส/เปิด 2FA ที่หน้า บัญชีผู้ใช้");
            $this->redirect('users');
        }

        $u = $st->userById($id) ?? $this->fail(404, 'ไม่พบผู้ใช้');
        $disabled = !empty($_POST['disabled']);
        $self = $id === (int)$this->me['id'];
        if ($self && ($role !== 'admin' || $disabled)) $back('ลดสิทธิ์หรือปิดบัญชีของตัวเองไม่ได้ — ให้ admin คนอื่นทำ');
        $wasActiveAdmin = $u['role'] === 'admin' && empty($u['disabled']);
        if ($wasActiveAdmin && ($role !== 'admin' || $disabled) && $st->activeAdmins() <= 1) $back('ต้องเหลือ admin ที่ใช้งานได้อย่างน้อย 1 คน');

        $st->updateUser($id, ['role' => $role, 'display_name' => $display, 'disabled' => (int)$disabled]);
        $changes = [];
        $devChange = $this->saveDevices($id, $u);
        if ($devChange !== '') $changes[] = $devChange;
        if ($role !== $u['role']) $changes[] = "บทบาท {$u['role']} → $role";
        if ($disabled !== !empty($u['disabled'])) $changes[] = $disabled ? 'ปิดใช้งาน' : 'เปิดใช้งาน';
        if ($pw !== '') { $st->setPassword($id, $pw); $st->revokeSessions($id); $changes[] = 'ตั้งรหัสผ่านใหม่'; }
        if (!empty($_POST['reset2fa']) && !empty($u['totp_secret'])) { $st->set2fa($id, null); $changes[] = 'ปิด 2FA'; }
        if ($disabled && empty($u['disabled'])) $st->revokeSessions($id);   // ตัด Claude เว็บ/มือถือที่เชื่อมไว้
        $st->log($this->me['username'], 'user_update', $u['username'] . ($changes ? ': ' . implode(', ', $changes) : ''));
        $this->flash('ok', 'บันทึกผู้ใช้ ' . $u['username'] . ' แล้ว' . ($changes ? ' (' . implode(', ', $changes) . ')' : ''));
        $this->redirect('users');
    }

    /** บันทึกขอบเขตอุปกรณ์จากฟอร์ม (device_scope + dev[] = "ชนิด:ชื่อ") — คืนข้อความสรุปการเปลี่ยนแปลง */
    private function saveDevices(int $id, array $old): string
    {
        $scope = ($_POST['device_scope'] ?? 'all') === 'assigned' ? 'assigned' : 'all';
        $known = \Mcp\Server::devices($this->cfg);
        $known[Store::MCP_DTYPE] = array_column($this->store()->servers(), 'name');
        $pick = [];
        foreach ((array)($_POST['dev'] ?? []) as $v) {
            [$t, $n] = array_pad(explode(':', (string)$v, 2), 2, '');
            if (in_array($n, $known[$t] ?? [], true)) $pick[$t][] = $n;   // รับเฉพาะเครื่องที่มีอยู่จริง
        }
        $before = $this->store()->assigned($id);
        $this->store()->updateUser($id, ['device_scope' => $scope]);
        $this->store()->setAssigned($id, $pick);
        $mcp = $pick[Store::MCP_DTYPE] ?? [];
        $mcpBefore = $before[Store::MCP_DTYPE] ?? [];
        unset($pick[Store::MCP_DTYPE], $before[Store::MCP_DTYPE]);
        sort($mcp); sort($mcpBefore);
        $out = [];
        if ($mcp !== $mcpBefore) $out[] = $mcp ? 'MCP Server: ' . implode(', ', $mcp) : 'ยกเลิกสิทธิ์ MCP Server';
        $count = array_sum(array_map('count', $pick));
        if ($scope !== ($old['device_scope'] ?? 'all') || ($scope === 'assigned' && $pick != $before)) $out[] = $scope === 'all' ? 'ดูแลทุกเครื่อง' : "มอบหมาย $count เครื่อง";
        return implode(', ', $out);
    }

    private function pageUserDelete(): void
    {
        $st = $this->store();
        $u = $st->userById((int)($_POST['id'] ?? 0)) ?? $this->fail(404, 'ไม่พบผู้ใช้');
        if ((int)$u['id'] === (int)$this->me['id']) { $this->flash('err', 'ลบบัญชีของตัวเองไม่ได้'); $this->redirect('users'); }
        if ($u['role'] === 'admin' && empty($u['disabled']) && $st->activeAdmins() <= 1) { $this->flash('err', 'ต้องเหลือ admin ที่ใช้งานได้อย่างน้อย 1 คน'); $this->redirect('users'); }
        $st->deleteUser((int)$u['id']);
        $st->log($this->me['username'], 'user_delete', $u['username']);
        $this->flash('ok', 'ลบผู้ใช้ ' . $u['username'] . ' แล้ว (รวม token และห้องสนทนา AI ของเขา)');
        $this->redirect('users');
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
                $mr = Migrator::for($pdo, $this->root)->migrate('setup');
                if (!$mr['ok']) throw new \RuntimeException('สร้างตารางไม่สำเร็จ: ' . $mr['error']);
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
        $servers = $this->myServers();
        $req = $this->requirements()->all();
        $charts = null;
        if ($this->isAdmin()) {
            $off = array_flip((array)$this->cfg->get('DISABLED_TOOLS', []));
            $tools = [];
            foreach (\Mcp\Server::catalog($this->cfg) as $g => $list) {
                $on = array_filter($list, fn($t) => !isset($off[$t['name']]));
                $w = count(array_filter($on, fn($t) => $t['write']));
                $tools[$g] = ['read' => count($on) - $w, 'write' => $w, 'off' => count($list) - count($on)];
            }
            uasort($tools, fn($a, $b) => ($b['read'] + $b['write']) <=> ($a['read'] + $a['write']));
            $charts = ['days' => $this->store()->dailyActivity(14), 'ai' => $this->store()->aiTotals(), 'tools' => $tools];
        }
        // อุปกรณ์ที่ผู้ใช้นี้เห็น — หน้าแดชบอร์ดเรียก proxmoxtest / nettest ทีละเครื่องเพื่อแสดงสถานะ (อ่านอย่างเดียว)
        $devices = [];
        foreach ($this->pveHosts() as $n => $_) if ($this->netAllowed('pve', (string)$n)) $devices[] = ['test' => 'pve', 'type' => 'pve', 'label' => 'Proxmox VE', 'name' => (string)$n];
        foreach (self::NET as $t => $def) foreach ($this->netHosts($t) as $n => $_) {
            if ($this->netAllowed($t, (string)$n)) $devices[] = ['test' => 'net', 'type' => $t, 'label' => $def[0], 'name' => (string)$n];
        }
        if ((string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', '') !== '' && $this->netAllowed('unifi-cloud', 'cloud')) {
            $devices[] = ['test' => 'net', 'type' => 'unifi-cloud', 'label' => 'UniFi Site Manager', 'name' => 'cloud'];
        }
        $this->render('dashboard', ['title' => 'แดชบอร์ด', 'servers' => $servers, 'sum' => Requirements::summary($req), 'req' => $req, 'charts' => $charts, 'devices' => $devices]);
    }

    private function pageRequirements(): void
    {
        $this->render('requirements', ['title' => 'ตรวจสอบ Package และการติดตั้ง', 'req' => $this->requirements()->all(), 'cmds' => Commands::all()]);
    }

    private function migrator(): Migrator
    {
        return Migrator::for($this->store()->db, $this->root);
    }

    /** ระบบ › ฐานข้อมูล: สถานะ migration, ตรวจโครงสร้าง, สำรองข้อมูล */
    private function pageDatabase(): void
    {
        $m = $this->migrator();
        $this->render('database', ['title' => 'ฐานข้อมูล', 'status' => $m->status(), 'check' => $m->schemaCheck(), 'info' => $m->info(),
            'hasTable' => $m->hasTable(), 'cfgDb' => ['host' => (string)$this->cfg->get('MGR_DB_HOST', '127.0.0.1'), 'port' => (int)$this->cfg->get('MGR_DB_PORT', 3306), 'user' => (string)$this->cfg->get('MGR_DB_USER', '')],
            'history' => array_values(array_filter($this->store()->recentLog(300), fn($r) => in_array($r['action'], ['db_migrate', 'db_backup', 'db_accept'], true)))]);
    }

    // ================================================== อัปเดตระบบจาก git
    private function pageUpdate(): void
    {
        $su = new SelfUpdate($this->cfg, $this->root);
        $why = $su->unavailable();
        $res = $_SESSION['update_result'] ?? null;
        unset($_SESSION['update_result']);
        $this->render('update', ['title' => 'อัปเดตระบบ', 'why' => $why, 'status' => $why === '' ? $su->status() : null,
            'perm' => $why === '' ? $su->permissionProblem() : '', 'res' => $res,
            'history' => array_values(array_filter($this->store()->recentLog(300), fn($r) => $r['action'] === 'self_update'))]);
    }

    private function pageUpdateCheck(): never
    {
        $su = new SelfUpdate($this->cfg, $this->root);
        @set_time_limit(180);
        $_SESSION['update_result'] = ($w = $su->unavailable()) !== '' ? ['ok' => false, 'msg' => $w, 'out' => ''] : ['kind' => 'check'] + $su->check();
        $this->redirect('update');
    }

    private function pageUpdateRun(): never
    {
        $su = new SelfUpdate($this->cfg, $this->root);
        @set_time_limit(300);
        if (($w = $su->unavailable()) !== '') { $_SESSION['update_result'] = ['ok' => false, 'msg' => $w, 'out' => '']; $this->redirect('update'); }
        $r = ['kind' => 'run'] + $su->update();
        if ($r['ok']) {
            // โค้ดใหม่อาจมี migration — รันให้เลย (ไฟล์ migration ถูกอ่านจากดิสก์ใหม่)
            try {
                $m = Migrator::for($this->store()->db, $this->root)->upgrade('update: ' . $this->me['username']);
                if (!empty($m['ran'])) $r['msg'] .= ' · รัน migration ' . implode(', ', $m['ran']);
                if (!$m['ok']) $r['msg'] .= ' · migration ผิดพลาด: ' . $m['error'];
            } catch (\Throwable $e) {
                $r['msg'] .= ' · ตรวจ migration ไม่ได้: ' . $e->getMessage();
            }
        }
        $this->store()->log($this->me['username'], 'self_update', $r['msg'], $r['ok'] ? 0 : 1, (string)$r['out']);
        $_SESSION['update_result'] = $r;
        $this->redirect('update');
    }

    private function pageDbMigrate(): never
    {
        $user = (string)$_SESSION['user'];
        $before = $this->migrator()->pending();
        $repair = !empty($_POST['repair']);
        $r = $this->migrator()->migrate($user, $repair);
        $names = implode(', ', array_map(fn($x) => $x['version'] . '_' . $x['name'], $r['ran']));
        $this->store()->log($user, 'db_migrate', ($repair ? 'ซ่อมโครงสร้าง: ' : '') . ($r['ok'] ? 'รัน ' . count($r['ran']) . ' รายการ' : 'ผิดพลาด'), $r['ok'] ? 0 : 1,
            ($names !== '' ? 'สำเร็จ: ' . $names . "\n" : '') . ($r['error'] !== '' ? 'ผิดพลาด: ' . $r['error'] : ''));
        if (!$r['ok']) $this->flash('err', 'Migration ไม่สำเร็จ — ' . $r['error'] . ($r['ran'] ? ' (รันสำเร็จก่อนหน้า: ' . $names . ')' : ''));
        elseif ($repair) $this->flash('ok', 'รันทุกไฟล์ซ้ำแล้ว ' . count($r['ran']) . ' รายการ — ดูผลตรวจโครงสร้างด้านล่าง');
        else $this->flash('ok', $r['ran'] ? 'รัน migration สำเร็จ ' . count($r['ran']) . ' รายการ: ' . $names : ($before ? 'ไม่มีรายการที่ต้องรัน' : 'โครงสร้างเป็นเวอร์ชันล่าสุดแล้ว'));
        $this->redirect('database');
    }

    private function pageDbAccept(): never
    {
        $v = (string)($_POST['version'] ?? '');
        $ok = preg_match('/^\d{4}$/', $v) && $this->migrator()->accept($v);
        if ($ok) $this->store()->log((string)$_SESSION['user'], 'db_accept', "ยอมรับ checksum ใหม่ของ $v");
        $this->flash($ok ? 'ok' : 'err', $ok ? "บันทึก checksum ใหม่ของ $v แล้ว" : 'ไม่พบ migration นี้');
        $this->redirect('database');
    }

    /** ดาวน์โหลดไฟล์สำรอง .sql (stream ทีละส่วน ไม่โหลดทั้งก้อนเข้าหน่วยความจำ) */
    private function pageDbBackup(): never
    {
        session_write_close();
        @set_time_limit(300);
        $m = $this->migrator();
        $name = (string)$this->store()->db->query('SELECT DATABASE()')->fetchColumn();
        $this->store()->log((string)$_SESSION['user'], 'db_backup', 'ดาวน์โหลดไฟล์สำรอง ' . $name);
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '', $name) . '-' . date('Ymd-His') . '.sql"');
        header('Cache-Control: no-store');
        $m->dump(function (string $s): void { echo $s; flush(); });
        exit;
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
    /**
     * MCP Server ที่ผู้ใช้ปัจจุบันเชื่อมต่อได้ — admin: ทุกตัว · ผู้ปฏิบัติงาน: เฉพาะตัวที่ admin มอบหมายและเปิดใช้งานอยู่
     * (ผู้ปฏิบัติงานได้ค่าที่ซ่อน token ของระบบนี้แล้ว — ดู forOperator)
     * @return list<array<string,mixed>>
     */
    private function myServers(): array
    {
        $all = $this->store()->servers();
        $allow = $this->store()->mcpAllowed($this->me);
        if ($allow === null) return $all;
        return array_values(array_map([$this, 'forOperator'], array_filter($all, fn($s) => $s['enabled'] && in_array($s['name'], $allow, true))));
    }

    /** MCP Server ตาม id ถ้าผู้ใช้ปัจจุบันเข้าถึงได้ (ไม่งั้น 404 — ไม่บอกว่ามีอยู่) */
    private function myServer(int $id): array
    {
        foreach ($this->myServers() as $s) if ($s['id'] === $id) return $s;
        $this->fail(404, 'ไม่พบเซิร์ฟเวอร์ หรือคุณยังไม่ได้รับมอบหมายให้เชื่อมต่อเซิร์ฟเวอร์นี้');
    }

    /**
     * ผู้ปฏิบัติงานต้องไม่ได้ token ของ MCP Server ตัวนี้ (MCP_TOKEN = สิทธิ์ admin, หรือ token ส่วนตัวของคนอื่น)
     * → แทน Authorization ด้วยที่ว่างให้ใส่ token ส่วนตัวของตัวเอง ซึ่งจำกัดตามบทบาทและเครื่องที่ได้รับมอบหมายอยู่แล้ว
     */
    private function forOperator(array $s): array
    {
        if ($s['transport'] !== 'http') return $s;
        $static = (string)$this->cfg->get('MCP_TOKEN', '');
        $norm = fn(string $u) => rtrim(strtolower($u), '/');
        $self = $norm($s['url']) === $norm($this->publicUrl());
        foreach ($s['headers'] as $k => $v) {
            $leak = ($static !== '' && str_contains((string)$v, $static)) || str_contains((string)$v, Access::TOKEN_PREFIX);
            if ($leak || ($self && strcasecmp((string)$k, 'Authorization') === 0)) {
                $s['headers'][$k] = 'Bearer ' . self::TOKEN_PLACEHOLDER;
                $s['own_token'] = true;
            }
        }
        if ($self && !isset($s['own_token'])) { $s['headers']['Authorization'] = 'Bearer ' . self::TOKEN_PLACEHOLDER; $s['own_token'] = true; }
        return $s;
    }

    /**
     * ที่ว่างในคำสั่งเชื่อมต่อ (ก่อนผู้ใช้สร้าง token) — ต้องเป็น ASCII เท่านั้น:
     * HTTP header รับตัวอักษรไทยไม่ได้ ถ้าคัดลอกไปทั้งอย่างนั้น mcp-remote จะล้มด้วย "Cannot convert argument to a ByteString"
     * แบบนี้อย่างน้อยเซิร์ฟเวอร์จะตอบ 401 ที่อ่านเข้าใจได้
     */
    public const TOKEN_PLACEHOLDER = 'PASTE-YOUR-mcpu-TOKEN-HERE';

    private function pageServers(): void
    {
        $this->render('servers', ['title' => 'MCP Servers', 'servers' => $this->myServers()]);
    }

    private function pageServer(): void
    {
        $s = $this->myServer((int)($_GET['id'] ?? 0));
        // token ที่เพิ่งสร้างจากปุ่มบนหน้านี้ → เติมลงในคำสั่งเลย (แสดงครั้งเดียว เหมือนหน้า บัญชีผู้ใช้)
        $newToken = null;
        if (!empty($s['own_token']) && ($_SESSION['new_token']['server'] ?? 0) === $s['id']) {
            $newToken = $_SESSION['new_token'];
            unset($_SESSION['new_token']);
            foreach ($s['headers'] as $k => $v) $s['headers'][$k] = str_replace(self::TOKEN_PLACEHOLDER, $newToken['token'], (string)$v);
        }
        $this->render('server', ['title' => $s['name'], 's' => $s, 'newToken' => $newToken,
            'cc' => ClientConfig::claudeCode($s), 'desk' => ClientConfig::desktop($s), 'mj' => ClientConfig::mcpJson([$s]),
            'canRun' => Commands::runAllowed($this->cfg) && $this->isAdmin()]);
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
        $old = $id ? $this->store()->server($id) : null;
        $sid = $this->store()->saveServer($d, $id);
        if ($old && $old['name'] !== $name) $this->store()->renameAssigned(Store::MCP_DTYPE, $old['name'], $name);   // คงการมอบหมายไว้เมื่อเปลี่ยนชื่อ
        $this->store()->log((string)$_SESSION['user'], $id ? 'server_update' : 'server_create', $name);
        $this->flash('ok', 'บันทึกแล้ว');
        $this->redirect('server', ['id' => $sid]);
    }

    private function pageServerDelete(): void
    {
        $s = $this->store()->server((int)($_POST['id'] ?? 0)) ?? $this->fail(404, 'ไม่พบเซิร์ฟเวอร์');
        $this->store()->deleteServer($s['id']);
        $this->store()->renameAssigned(Store::MCP_DTYPE, $s['name'], null);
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
        $mine = $this->myServer((int)($_POST['id'] ?? 0));
        $s = $this->store()->server($mine['id']);   // ทดสอบด้วยค่าจริง (ผลที่ส่งกลับมีแค่สถานะและชื่อ tools)
        if ($s['transport'] === 'stdio' && !$this->isAdmin()) {
            $this->json(['ok' => false, 'message' => 'การทดสอบ stdio จะสั่งรันโปรแกรมบนเซิร์ฟเวอร์ จึงให้เฉพาะผู้ดูแลระบบ — ทดสอบบนเครื่องของคุณหลังเพิ่มเข้า Claude แทน', 'server' => '', 'tools' => [], 'ms' => 0]);
        }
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
        $servers = array_values(array_filter($this->myServers(), fn($s) => $s['enabled']));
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
        $this->render('proxmox', ['title' => 'เครื่อง Proxmox', 'hosts' => $hosts, 'f' => $f, 'add' => isset($_GET['add']), 'keyPath' => $keyPath,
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
        $keyWarn = '';
        if ($key !== '' && !is_file($key)) {   // เช่น path ของ Windows ที่นำเข้ามาบน Linux → ใช้ไฟล์ชื่อเดียวกันใน logs/ หรือล้างทิ้ง
            $mapped = $this->localKey($key);
            if ($mapped === '') $keyWarn = ' · ไม่พบไฟล์ SSH key ' . $key . ' บนเครื่องนี้ จึงล้างค่าไว้ (SSH ใช้ไม่ได้จนกว่าจะสร้าง key ใหม่)';
            $key = $mapped;
        }
        if ($errs) { $this->flash('err', implode(' • ', $errs)); $this->redirect('proxmox', $orig !== '' ? ['edit' => $orig] : ['add' => 1]); }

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
            $this->flash('ok', "บันทึกเครื่อง $name แล้ว — Claude จะเห็นใน tool pve_* (ค่า host=\"$name\") ตั้งแต่การเรียกครั้งถัดไป" . $keyWarn);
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
        session_write_close();   // ไม่เขียน session — ให้แดชบอร์ดทดสอบหลายเครื่องพร้อมกันได้
        $name = (string)($_POST['name'] ?? '');
        if (!$this->netAllowed('pve', $name)) $this->json(['ok' => false, 'message' => 'คุณไม่ได้รับมอบหมายให้ดูแลเครื่องนี้']);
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
            $this->devRecord('pve', $name, $ok, $msg);
            $this->json(['ok' => $ok, 'message' => $msg]);
        } catch (\Throwable $e) {
            $m = $e->getMessage();
            if (str_contains($m, 'HTTP 401')) $m .= ' — Token ID/Secret ไม่ถูกต้อง';
            if (str_contains($m, 'SSL')) $m .= ' — ใบรับรองเป็น self-signed ให้ปิด "ตรวจใบรับรอง SSL"';
            $this->devRecord('pve', $name, false, $m);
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

    // ================================================== อุปกรณ์เครือข่าย (pfSense / Omada / UniFi / MikroTik ใน config.php)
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
        'mikrotik' => ['MikroTik', 'MIKROTIK_HOSTS', 'router', [
            ['url', 'URL (https:// = REST v7 · apis:// = API v6/v7)', 'text', 'apis://192.168.88.1', true],
            ['username', 'Username', 'text', 'mcp', true],
            ['password', 'Password', 'secret', '', true],
            ['verify_ssl', 'ตรวจใบรับรอง SSL', 'bool', '', false]]],
        'cisco' => ['Cisco SG', 'CISCO_SWITCHES', 'switch', [
            ['url', 'SSH (ssh://IP หรือ ssh://IP:พอร์ต)', 'text', 'ssh://10.0.0.6', true],
            ['username', 'Username (ใช้ key ไม่ใช้รหัสผ่าน)', 'text', 'mcp', true],
            ['ssh_key', 'Private key (เปิดไฟล์ key ด้วย Notepad แล้ววางทั้งหมด ตั้งแต่ -----BEGIN ถึง -----END)', 'keyfile', '', false]]],
    ];

    private function netHosts(string $type): array
    {
        return match ($type) {
            'pfsense' => \Mcp\Tools\Pfsense::hosts($this->cfg),
            'omada' => \Mcp\Tools\Omada::hosts($this->cfg),
            'unifi' => \Mcp\Tools\Unifi::hosts($this->cfg),
            'mikrotik' => \Mcp\Tools\Mikrotik::hosts($this->cfg),
            'cisco' => \Mcp\Tools\CiscoSg::hosts($this->cfg),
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
        foreach (self::NET as $t => $def) {   // ผู้ปฏิบัติงานที่ถูกจำกัดเห็นเฉพาะเครื่องที่ได้รับมอบหมาย
            $lists[$t] = array_filter($lists[$t], fn($n) => $this->netAllowed($t, (string)$n), ARRAY_FILTER_USE_KEY);
            $legacy[$t] = array_filter($legacy[$t], fn($n) => $this->netAllowed($t, (string)$n), ARRAY_FILTER_USE_KEY);
        }
        $edit = null;
        if (isset($_GET['type'], $_GET['edit'], self::NET[$_GET['type']]) && isset($lists[$_GET['type']][$_GET['edit']])) {
            $edit = ['type' => $_GET['type'], 'name' => (string)$_GET['edit'], 'v' => $lists[$_GET['type']][$_GET['edit']]];
        }
        // ตารางรวมทุกอุปกรณ์ (รวม Proxmox) + ผู้ที่ได้รับมอบหมาย
        $owners = [];
        if ($this->isAdmin()) {
            $names = array_column($this->store()->users(), null, 'id');
            foreach ($this->store()->allAssigned() as $uid => $byType) {
                $u = $names[$uid] ?? null;
                if (!$u || $u['role'] === 'admin' || $u['device_scope'] !== 'assigned') continue;
                foreach ($byType as $dt => $ns) foreach ($ns as $n) $owners["$dt:$n"][] = $u['username'] . ($u['disabled'] ? ' (ปิด)' : '');
            }
        }
        $dtypeOf = ['pfsense' => 'pf', 'mikrotik' => 'mt', 'cisco' => 'sg', 'omada' => 'omada', 'unifi' => 'unifi'];
        $rows = [];
        foreach ($this->pveHosts() as $n => $hh) {
            if (!$this->netAllowed('pve', (string)$n)) continue;
            $rows[] = ['type' => 'pve', 'label' => 'Proxmox VE', 'name' => (string)$n, 'url' => (string)($hh['url'] ?? ''), 'legacy' => false, 'owners' => $owners["pve:$n"] ?? []];
        }
        foreach (self::NET as $t => $def) {
            foreach ($lists[$t] as $n => $hh) $rows[] = ['type' => $t, 'label' => $def[0], 'name' => (string)$n, 'url' => (string)($hh['url'] ?? ''), 'legacy' => false, 'owners' => $owners[$dtypeOf[$t] . ":$n"] ?? []];
            foreach ($legacy[$t] as $n => $hh) $rows[] = ['type' => $t, 'label' => $def[0], 'name' => (string)$n, 'url' => (string)($hh['url'] ?? ''), 'legacy' => true, 'owners' => $owners[$dtypeOf[$t] . ":$n"] ?? []];
        }
        if ((string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', '') !== '' && $this->netAllowed('unifi-cloud', 'cloud')) {
            $rows[] = ['type' => 'unifi-cloud', 'label' => 'UniFi Site Manager', 'name' => 'cloud', 'url' => 'https://api.ui.com', 'legacy' => false, 'owners' => $owners['unifi_cloud:cloud'] ?? []];
        }
        $this->render('network', ['title' => 'อุปกรณ์เครือข่าย', 'lists' => $lists, 'legacy' => $legacy, 'edit' => $edit, 'rows' => $rows,
            'add' => isset($_GET['add'], self::NET[$_GET['add']]) ? (string)$_GET['add'] : '',
            'cloudKey' => $this->netAllowed('unifi-cloud', 'cloud') ? (string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', '') : '',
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
            if ($kind === 'keyfile') {   // วาง private key → เก็บเป็นไฟล์ใน logs/ (ไม่เก็บใน config.php) แล้วจำแค่ path
                $pem = trim(str_replace("\r", '', (string)($_POST[$f] ?? '')));
                if ($pem === '') { if (!empty($old[$f])) $entry[$f] = (string)$old[$f]; continue; }
                if (!preg_match('/^-----BEGIN [A-Z ]*PRIVATE KEY-----\n[\s\S]+\n-----END [A-Z ]*PRIVATE KEY-----$/', $pem)) { $errs[] = 'Private key ต้องวางทั้งไฟล์ ตั้งแต่บรรทัด -----BEGIN … PRIVATE KEY----- ถึง -----END … PRIVATE KEY-----'; continue; }
                if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $name)) continue;   // ชื่อผิด แจ้งไว้แล้วด้านบน
                $dir = $this->root . '/logs';
                $path = $dir . '/' . $t . '_' . $name . '.key';
                $um = umask(0077);
                $ok = (is_dir($dir) || @mkdir($dir, 0700, true)) && @file_put_contents($path, $pem . "\n", LOCK_EX) !== false;
                umask($um);
                if (!$ok) { $errs[] = "เขียนไฟล์ $path ไม่ได้ — ตรวจสิทธิ์การเขียนโฟลเดอร์ logs/"; continue; }
                @chmod($path, 0600);   // OpenSSH ไม่ยอมใช้ key ที่คนอื่นอ่านได้
                $entry[$f] = $path;
                continue;
            }
            $v = trim((string)($_POST[$f] ?? ''));
            if ($kind === 'secret' && $v === '') $v = (string)($old[$f] ?? '');   // เว้นว่าง = ใช้ค่าเดิม
            if ($f === 'url') {
                $v = rtrim($v, '/');
                $schemes = match ($t) { 'mikrotik' => 'https?|apis?', 'cisco' => 'ssh', default => 'https?' };
                if (!preg_match('#^(' . $schemes . ')://[^\s/]+(:\d+)?(/[^\s]*)?$#i', $v)) $errs[] = match ($t) {
                    'mikrotik' => 'URL ต้องขึ้นต้นด้วย https://, apis:// หรือ api://', 'cisco' => 'ต้องเป็น ssh://IP เช่น ssh://10.0.0.6', default => 'URL ต้องขึ้นต้นด้วย https://' };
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
        session_write_close();   // ไม่เขียน session — ให้แดชบอร์ดทดสอบหลายเครื่องพร้อมกันได้
        @set_time_limit(90);
        $t = (string)($_POST['type'] ?? '');
        $name = (string)($_POST['name'] ?? '');
        if (!$this->netAllowed($t, $name)) $this->json(['ok' => false, 'message' => 'คุณไม่ได้รับมอบหมายให้ดูแลเครื่องนี้']);
        try {
            if ($t === 'unifi-cloud') {
                $k = (string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', '');
                if ($k === '') $this->json(['ok' => false, 'message' => 'ยังไม่ได้ใส่ key']);
                $msg = \Mcp\Tools\Unifi::testCloud($k);
                $this->devRecord($t, $name, true, $msg);
                $this->json(['ok' => true, 'message' => $msg]);
            }
            if (!isset(self::NET[$t])) $this->json(['ok' => false, 'message' => 'ชนิดไม่ถูกต้อง']);
            $all = $this->netHosts($t);
            if (!isset($all[$name])) $this->json(['ok' => false, 'message' => 'ไม่พบเครื่องนี้']);
            $msg = match ($t) {
                'pfsense' => \Mcp\Tools\Pfsense::test($all[$name]),
                'omada' => \Mcp\Tools\Omada::test($all[$name]),
                'unifi' => \Mcp\Tools\Unifi::test($all[$name]),
                'mikrotik' => \Mcp\Tools\Mikrotik::test($all[$name]),
                'cisco' => \Mcp\Tools\CiscoSg::test($all[$name]),
            };
            $this->devRecord($t, $name, true, $msg);
            $this->json(['ok' => true, 'message' => $msg]);
        } catch (\Throwable $e) {
            $m = $e->getMessage();
            if (str_contains($m, 'HTTP 401') || str_contains($m, 'HTTP 403')) $m .= ' — key/secret ไม่ถูกต้อง หรือสิทธิ์ไม่พอ';
            elseif (str_contains($m, 'HTTP 404')) $m .= ' — ไม่พบ API: ตรวจ URL/Path และว่าติดตั้ง/เปิด API แล้ว';
            elseif (str_contains($m, 'wrong version number')) $m .= ' — พอร์ตนี้เป็น HTTP ไม่ใช่ HTTPS: เปลี่ยน URL เป็น http:// หรือใช้พอร์ต HTTPS ของหน้าเว็บ';
            elseif (str_contains($m, 'SSL') || str_contains($m, 'certificate')) $m .= ' — ใบรับรองเป็น self-signed ให้ปิด "ตรวจใบรับรอง SSL"';
            elseif (str_contains($m, 'timed out') || str_contains($m, 'Could not connect') || str_contains($m, 'Failed to connect')) $m .= ' — เชื่อมต่อไม่ได้: ตรวจ IP/พอร์ต และไฟร์วอลล์';
            if ($t === 'unifi-cloud' || isset($this->netHosts($t)[$name])) $this->devRecord($t, $name, false, mb_substr($m, 0, 500));
            $this->json(['ok' => false, 'message' => mb_substr($m, 0, 500)]);
        }
    }

    /** เก็บผลทดสอบอุปกรณ์ล่าสุด (logs/devstatus.json — ไม่อยู่ใน git) ให้แจ้งเตือนมุมบนขวาใช้ */
    private function devRecord(string $type, string $name, bool $ok, string $msg): void
    {
        $f = $this->root . '/logs/devstatus.json';
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0770, true);
        $h = @fopen($f, 'c+');
        if (!$h) return;
        flock($h, LOCK_EX);
        $d = json_decode((string)stream_get_contents($h), true) ?: [];
        $k = "$type:$name";
        $prev = $d[$k] ?? null;
        $d[$k] = ['ok' => $ok, 'message' => mb_substr($msg, 0, 300), 'at' => time(),
            'since' => !$ok && $prev && !$prev['ok'] ? ($prev['since'] ?? $prev['at']) : time()];
        ftruncate($h, 0); rewind($h);
        fwrite($h, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        flock($h, LOCK_UN); fclose($h);
    }

    /** ปัญหาที่ยังค้างอยู่ สำหรับกระดิ่งแจ้งเตือน (เห็นตามสิทธิ์ของผู้ใช้) */
    private function pageAlerts(): never
    {
        session_write_close();
        $out = [];
        $add = function (string $lv, string $title, string $detail, string $href, int $at = 0) use (&$out): void {
            $out[] = ['level' => $lv, 'title' => $title, 'detail' => $detail, 'href' => $href, 'at' => $at];
        };
        try {
            // อุปกรณ์ที่ทดสอบล่าสุดแล้วเชื่อมต่อไม่ได้
            $labels = ['pve' => 'Proxmox VE', 'unifi-cloud' => 'UniFi Site Manager'] + array_map(fn($d) => $d[0], self::NET);
            $known = [];
            foreach ($this->pveHosts() as $n => $_) $known["pve:$n"] = 1;
            foreach (self::NET as $t => $_) foreach ($this->netHosts($t) as $n => $_) $known["$t:$n"] = 1;
            if ((string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', '') !== '') $known['unifi-cloud:cloud'] = 1;
            $ds = is_file($f = $this->root . '/logs/devstatus.json') ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
            foreach ($ds as $k => $v) {
                [$t, $n] = explode(':', $k, 2) + ['', ''];
                if (!empty($v['ok']) || !isset($known[$k]) || !$this->netAllowed($t, $n)) continue;
                $add('bad', ($labels[$t] ?? $t) . " $n เชื่อมต่อไม่ได้", (string)$v['message'], $this->url(Access::isGuest($this->me) ? 'dashboard' : ($t === 'pve' ? 'proxmox' : 'network')), (int)($v['since'] ?? $v['at']));
            }
            $me = $this->me ?? [];
            $guest = Access::isGuest($me);   // ผู้เยี่ยมชม: แจ้งเฉพาะสถานะอุปกรณ์
            if (!$guest && empty($me['totp_secret']) && !$this->viaSso()) $add('warn', 'ยังไม่ได้เปิด 2FA', 'บัญชีของคุณควรเปิดยืนยันตัวตนสองขั้น', $this->url('account'));
            $soon = $guest ? [] : array_filter($this->store()->tokens((int)($me['id'] ?? 0)), fn($t) => !$t['expired'] && $t['expires_at'] && strtotime($t['expires_at']) < time() + 7 * 86400);
            foreach ($soon as $t) $add('warn', "Token \"{$t['name']}\" ใกล้หมดอายุ", 'หมดอายุ ' . $t['expires_at'], $this->url('account') . '#tokens');

            if ($this->isAdmin()) {
                $guests = array_filter($this->store()->users(), fn($u) => $u['role'] === 'guest' && !$u['disabled'] && !empty($u['sso_id']));
                if ($guests) $add('warn', 'ผู้ใช้ RVC-ONE รอมอบหมายสิทธิ์ ' . count($guests) . ' คน', implode(', ', array_slice(array_map(fn($u) => $u['display_name'] ?: $u['username'], $guests), 0, 5)), $this->url('users'));
                foreach ($this->requirements()->all() as $r) {
                    if ($r['status'] === 'ok') continue;
                    $add($r['status'] === 'fail' ? 'bad' : 'warn', $r['label'], $r['detail'], $this->url('requirements'));
                }
                foreach ($this->store()->servers() as $sv) {
                    if ($sv['enabled'] && $sv['last_status'] === 'error') $add('bad', "MCP Server {$sv['name']} ผิดพลาด", (string)($sv['last_message'] ?? ''), $this->url('server', ['id' => $sv['id']]));
                }
                foreach ($this->ai()->providers() as $p) {
                    if ($p['enabled'] && $p['last_status'] === 'error') $add('bad', "ผู้ให้บริการ AI {$p['name']} ผิดพลาด", (string)$p['last_message'], $this->url('aiproviders', ['id' => $p['id']]));
                }
                $mg = $this->migrator(); $pend = $mg->pending(); $sc = $mg->schemaCheck();
                $miss = array_merge($sc['missing_tables'], $sc['missing_columns']);
                if ($miss) $add('bad', 'โครงสร้างฐานข้อมูลไม่ครบ', 'ขาด ' . implode(', ', array_slice($miss, 0, 6)) . (count($miss) > 6 ? ' …' : ''), $this->url('database'));
                elseif ($pend) $add('warn', 'มี migration ฐานข้อมูลรอรัน ' . count($pend) . ' รายการ', implode(', ', $pend), $this->url('database'));
                $cfgFile = $this->root . '/config.php';
                if (!(is_writable($cfgFile) || (!is_file($cfgFile) && is_writable($this->root)))) $add('warn', 'เขียน config.php ไม่ได้', 'บันทึกการตั้งค่าอุปกรณ์จากหน้าเว็บจะไม่สำเร็จ', $this->url('requirements'));
            }
        } catch (\Throwable $e) {
            error_log('[admin] alerts: ' . $e);
            $add('warn', 'ตรวจรายการแจ้งเตือนไม่ครบ', $e->getMessage(), $this->url('dashboard'));
        }
        usort($out, fn($a, $b) => [$a['level'] !== 'bad', -$a['at']] <=> [$b['level'] !== 'bad', -$b['at']]);
        $this->json(['ok' => true, 'items' => $out, 'devtest' => (bool)$ds]);
    }

    // ======================================= ส่งออก / นำเข้าข้อมูลการเชื่อมต่ออุปกรณ์ (zip)
    /** คีย์ config ที่เก็บการเชื่อมต่ออุปกรณ์ => ชนิด */
    private function devKeys(): array
    {
        $k = ['PVE_HOSTS' => 'Proxmox VE'];
        foreach (self::NET as $def) $k[$def[1]] = $def[0];
        return $k;
    }

    /** path ของ SSH key ที่ใช้ได้บนเครื่องนี้: ไฟล์เดิม หรือไฟล์ชื่อเดียวกันใน logs/ — ไม่พบ = '' */
    private function localKey(string $path): string
    {
        if ($path === '' || is_file($path)) return $path;
        $base = basename(str_replace(chr(92), '/', $path));
        $local = $this->root . '/logs/' . $base;
        return $base !== '' && is_file($local) ? str_replace('/', DIRECTORY_SEPARATOR, $local) : '';
    }

    private function pageNetExport(): never
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->flash('err', 'PHP ยังไม่ได้เปิด extension zip — ติดตั้งบนเซิร์ฟเวอร์: sudo apt install php-zip && sudo systemctl reload apache2 (Windows/XAMPP: เปิด extension=zip ใน php.ini)');
            $this->redirect('network');
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') $this->fail(405, 'ใช้ POST');
        $pass = (string)($_POST['password'] ?? '');
        $data = [];
        $count = 0;
        foreach ($this->devKeys() as $key => $label) {
            $data[$key] = (array)$this->cfg->get($key, []);
            $count += count($data[$key]);
        }
        $cloud = (string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', '');
        if ($cloud !== '') $data['UNIFI_SITE_MANAGER_KEY'] = $cloud;
        $manifest = ['format' => 'mcp-infra-devices', 'version' => 1, 'exported_at' => date('c'), 'exported_by' => (string)$_SESSION['user'],
            'devices' => $count, 'encrypted' => $pass !== ''];
        $tmp = tempnam(sys_get_temp_dir(), 'devx');
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) $this->fail(500, 'สร้างไฟล์ zip ไม่ได้');
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('devices.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($pass !== '') {
            $zip->setPassword($pass);
            $zip->setEncryptionName('devices.json', \ZipArchive::EM_AES_256);
        }
        $zip->close();
        $this->store()->log((string)$_SESSION['user'], 'net_export', "$count devices" . ($pass !== '' ? ' (AES-256)' : ''));
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="mcp-devices-' . date('Ymd-His') . '.zip"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    private function pageNetImport(): never
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->flash('err', 'PHP ยังไม่ได้เปิด extension zip — ติดตั้งบนเซิร์ฟเวอร์: sudo apt install php-zip && sudo systemctl reload apache2 (Windows/XAMPP: เปิด extension=zip ใน php.ini)');
            $this->redirect('network');
        }
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) { $this->flash('err', 'อัปโหลดไฟล์ไม่สำเร็จ'); $this->redirect('network'); }
        if ($f['size'] > 2 * 1024 * 1024) { $this->flash('err', 'ไฟล์ใหญ่เกิน 2 MB'); $this->redirect('network'); }
        $zip = new \ZipArchive();
        if ($zip->open($f['tmp_name'], \ZipArchive::RDONLY) !== true) { $this->flash('err', 'ไฟล์ไม่ใช่ zip ที่ถูกต้อง'); $this->redirect('network'); }
        $pass = (string)($_POST['password'] ?? '');
        if ($pass !== '') $zip->setPassword($pass);
        $st = $zip->statName('devices.json');
        if (!$st || $st['size'] > 2 * 1024 * 1024) { $zip->close(); $this->flash('err', 'ไม่พบ devices.json ในไฟล์ zip (ไม่ใช่ไฟล์ที่ส่งออกจากระบบนี้)'); $this->redirect('network'); }
        $raw = $zip->getFromName('devices.json');
        $zip->close();
        if ($raw === false) { $this->flash('err', $st['encryption_method'] ? 'ไฟล์เข้ารหัสไว้ — รหัสผ่านไม่ถูกต้องหรือไม่ได้ใส่' : 'อ่าน devices.json ไม่ได้'); $this->redirect('network'); }
        $data = json_decode($raw, true);
        if (!is_array($data)) { $this->flash('err', 'devices.json ไม่ใช่ JSON ที่ถูกต้อง'); $this->redirect('network'); }

        $replace = ($_POST['mode'] ?? 'merge') === 'replace';
        $overwrite = isset($_POST['overwrite']);
        $changes = []; $added = 0; $updated = 0; $skipped = 0; $bad = [];
        foreach ($this->devKeys() as $key => $label) {
            if (!isset($data[$key])) { if ($replace) $changes[$key] = []; continue; }
            if (!is_array($data[$key])) { $bad[] = $label; continue; }
            $cur = $replace ? [] : (array)$this->cfg->get($key, []);
            foreach ($data[$key] as $name => $entry) {
                $name = (string)$name;
                if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $name) || !is_array($entry) || !preg_match('#^(https?|apis?)://[^\s]+$#i', (string)($entry['url'] ?? ''))) { $bad[] = "$label $name"; continue; }
                $entry = array_filter($entry, fn($v) => is_scalar($v));   // รับเฉพาะค่าธรรมดา
                if (isset($entry['ssh_key']) && $entry['ssh_key'] !== '') {   // path จากเครื่องอื่น (เช่น Windows) อาจไม่มีบนเครื่องนี้
                    $entry['ssh_key'] = $this->localKey((string)$entry['ssh_key']);
                    if ($entry['ssh_key'] === '') unset($entry['ssh_key']);
                }
                if (isset($cur[$name])) {
                    if (!$overwrite) { $skipped++; continue; }
                    $updated++;
                } else $added++;
                $cur[$name] = $entry;
            }
            ksort($cur);
            $changes[$key] = $cur;
        }
        if (isset($data['UNIFI_SITE_MANAGER_KEY']) && is_string($data['UNIFI_SITE_MANAGER_KEY'])
            && ($replace || $overwrite || (string)$this->cfg->get('UNIFI_SITE_MANAGER_KEY', '') === '')) {
            $changes['UNIFI_SITE_MANAGER_KEY'] = $data['UNIFI_SITE_MANAGER_KEY'];
        } elseif ($replace) $changes['UNIFI_SITE_MANAGER_KEY'] = '';

        if (!ConfigWriter::save($this->root, $changes)) { $this->flash('err', 'เขียน config.php ไม่ได้ — ตรวจสิทธิ์การเขียนไฟล์'); $this->redirect('network'); }
        $msg = ($replace ? 'แทนที่ทั้งหมด' : 'ผสาน') . " — เพิ่ม $added · อัปเดต $updated · ข้าม (ชื่อซ้ำ) $skipped";
        $this->store()->log((string)$_SESSION['user'], 'net_import', $msg . ($bad ? ' · ไม่ถูกต้อง ' . count($bad) : ''));
        $this->flash($bad ? 'err' : 'ok', 'นำเข้าแล้ว: ' . $msg . ($bad ? ' · ข้ามรายการไม่ถูกต้อง: ' . implode(', ', array_slice($bad, 0, 10)) : ''));
        $this->redirect('network');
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

    // ================================================== แขก WiFi (ไม่ต้องล็อกอิน Captive Portal) + ฐานข้อมูล RADIUS
    private function pageGuestpass(): void
    {
        $o = \Mcp\GuestPass::options($this->cfg); $gp = new \Mcp\GuestPass($this->cfg);
        $this->render('guestpass', ['title' => 'แขก WiFi', 'o' => $o, 'st' => $gp->state(), 'status' => isset($_GET['check']) ? $gp->status() : null,
            'edit' => isset($_GET['edit']) && ($_GET['edit'] === '' || isset($o['profiles'][(string)$_GET['edit']])) ? (string)$_GET['edit'] : null,
            'consoles' => array_keys(\Mcp\Tools\Unifi::hosts($this->cfg)), 'root' => $this->root,
            'db' => ['host' => (string)$this->cfg->get('DB_HOST', ''), 'port' => (int)$this->cfg->get('DB_PORT', 3306), 'name' => (string)$this->cfg->get('DB_NAME', ''), 'user' => (string)$this->cfg->get('DB_USER', ''), 'has' => (string)$this->cfg->get('DB_PASS', '') !== '']]);
    }

    /** บันทึก GUEST_PASS แล้วซิงก์ทันที (ปิด/ลบโปรไฟล์ = ลบ MAC ออกจาก RADIUS เลย) */
    private function guestSave(array $o, string $msg, string $log): never
    {
        if ($o['secret'] === '') $o['secret'] = bin2hex(random_bytes(16));
        if (!ConfigWriter::save($this->root, ['GUEST_PASS' => $o])) { $this->flash('err', 'เขียน config.php ไม่ได้'); $this->redirect('guestpass'); }
        $this->store()->log((string)$_SESSION['user'], 'guest_pass_save', $log);
        $r = (new \Mcp\GuestPass($this->cfg->with(['GUEST_PASS' => $o])))->run();
        $r['ok'] ? $this->flash('ok', $msg) : $this->flash('err', $msg . ' แต่ซิงก์ไม่สำเร็จ: ' . $r['error']);
        $this->redirect('guestpass');
    }

    private function pageGuestpasssave(): never
    {
        $o = \Mcp\GuestPass::options($this->cfg); $n = trim((string)($_POST['name'] ?? '')); $orig = (string)($_POST['orig'] ?? '');
        $p = ['enabled' => isset($_POST['enabled']), 'console' => trim((string)($_POST['console'] ?? '')), 'site' => trim((string)($_POST['site'] ?? '')),
            'ssids' => array_values(array_unique($this->lines((string)($_POST['ssids'] ?? '')))), 'hours' => max(1, min(720, (int)($_POST['hours'] ?? 24)))];
        $bad = !\Mcp\GuestPass::validName($n) ? 'ชื่อโปรไฟล์ใช้ได้เฉพาะ a-z 0-9 _ - (ห้ามใช้ชื่อ manual)' : ($orig !== $n && isset($o['profiles'][$n]) ? "มีโปรไฟล์ $n แล้ว" : (!$p['ssids'] || $p['site'] === '' ? 'ใส่ site และ SSID อย่างน้อยหนึ่งชื่อ' : ''));
        if ($bad !== '') { $this->flash('err', $bad); $this->redirect('guestpass'); }
        $o['profiles'][$n] = $p;
        $this->guestSave($o, "บันทึกโปรไฟล์ $n แล้ว", "$n · " . ($p['enabled'] ? 'เปิด' : 'ปิด') . " · {$p['site']} · " . implode(', ', $p['ssids']) . " · {$p['hours']} ชม.");
    }

    private function pageGuestpasstoggle(): never
    {
        $o = \Mcp\GuestPass::options($this->cfg); $n = (string)($_POST['name'] ?? ''); $on = ($_POST['on'] ?? '') === '1';
        if (!isset($o['profiles'][$n])) { $this->flash('err', 'ไม่พบโปรไฟล์นี้'); $this->redirect('guestpass'); }
        $o['profiles'][$n]['enabled'] = $on;
        $this->guestSave($o, ($on ? 'เปิด' : 'ปิด') . "โปรไฟล์ $n แล้ว", "$n · " . ($on ? 'เปิด' : 'ปิด'));
    }

    private function pageGuestpassdelete(): never
    {
        $o = \Mcp\GuestPass::options($this->cfg); $n = (string)($_POST['name'] ?? '');
        if (!isset($o['profiles'][$n])) { $this->flash('err', 'ไม่พบโปรไฟล์นี้'); $this->redirect('guestpass'); }
        unset($o['profiles'][$n]);
        $this->guestSave($o, "ลบโปรไฟล์ $n แล้ว", "$n · ลบ");
    }

    private function pageGuestpasssecret(): never
    {
        $o = \Mcp\GuestPass::options($this->cfg); $f = (string)($_POST['mac_format'] ?? '');
        if (isset(\Mcp\GuestPass::FORMATS[$f])) $o['mac_format'] = $f;
        $new = isset($_POST['newsecret']);
        if ($new) $o['secret'] = '';
        $this->guestSave($o, 'บันทึกแล้ว' . ($new ? ' — นำ MAC secret ใหม่ไปใส่ใน pfSense' : ''), 'MAC format ' . $o['mac_format'] . ($new ? ' · secret ใหม่' : ''));
    }

    private function pageGuestpassrun(): never
    {
        $r = (new \Mcp\GuestPass($this->cfg))->run();
        $this->flash($r['ok'] ? 'ok' : 'err', $r['ok'] ? "ซิงก์แล้ว: ต่ออยู่ {$r['connected']} เครื่อง · เพิ่ม " . count($r['added']) . ' · ต่ออายุ ' . count($r['renewed']) . ' · ลบ ' . count($r['removed']) : 'ซิงก์ไม่สำเร็จ: ' . $r['error']);
        $this->redirect('guestpass');
    }

    private function pageRadiusdbsave(): never
    {
        $pw = (string)($_POST['pass'] ?? '');
        $n = ['DB_HOST' => trim((string)($_POST['host'] ?? '')), 'DB_PORT' => max(1, min(65535, (int)($_POST['port'] ?? 3306))), 'DB_NAME' => trim((string)($_POST['name'] ?? '')), 'DB_USER' => trim((string)($_POST['user'] ?? '')),
            'DB_PASS' => $pw !== '' ? $pw : (string)$this->cfg->get('DB_PASS', '')];
        if (preg_match('/[;\s]/', $n['DB_HOST'] . $n['DB_NAME']) || $n['DB_HOST'] === '' || $n['DB_NAME'] === '' || $n['DB_USER'] === '') { $this->flash('err', 'กรอก host, ชื่อฐานข้อมูล และผู้ใช้ให้ถูกต้อง'); $this->redirect('guestpass'); }
        if (!ConfigWriter::save($this->root, $n)) { $this->flash('err', 'เขียน config.php ไม่ได้'); $this->redirect('guestpass'); }
        $this->store()->log((string)$_SESSION['user'], 'radius_db_save', "{$n['DB_USER']}@{$n['DB_HOST']}:{$n['DB_PORT']}/{$n['DB_NAME']}");
        try {
            $users = (int)\Mcp\Db::pdo($this->cfg->with($n))->query('SELECT COUNT(DISTINCT username) FROM radcheck')->fetchColumn();
            $this->flash('ok', "บันทึกแล้ว เชื่อมต่อฐานข้อมูล RADIUS ได้ (ผู้ใช้ $users บัญชี)");
        } catch (\Throwable $e) {
            $this->flash('err', 'บันทึกแล้ว แต่ต่อฐานข้อมูลไม่ได้: ' . $e->getMessage());
        }
        $this->redirect('guestpass');
    }

    // ================================================== ผังเครือข่าย (topology + traffic แยกตาม site)
    private function pageTopology(): void
    {
        $this->render('topology', ['title' => 'ผังเครือข่าย']);
    }

    private function pageTopoData(): never
    {
        session_write_close();
        @set_time_limit(90);
        // src ว่าง = ผังจาก cache ทันที · src=ชนิด:ชื่อ = ดึงอุปกรณ์ตัวนั้นใหม่ (ล้มก็ใช้ข้อมูลเดิม) แล้วส่งผังที่รวมแล้วกลับ
        $allowed = fn(string $t, string $n) => $this->netAllowed($t, $n);
        try {
            $src = (string)($_POST['src'] ?? '');
            $res = [];
            if ($src !== '') {
                if (!in_array($src, array_column(Topology::sources($this->cfg, $allowed), 'id'), true)) throw new \InvalidArgumentException('ไม่มีสิทธิ์หรือไม่พบอุปกรณ์นี้');
                $res['fetched'] = ['id' => $src] + Topology::refresh($this->cfg, $src);
            }
            $this->json(['ok' => true] + $res + Topology::fromCache($this->cfg, $allowed));
        } catch (\Throwable $e) {
            error_log('[admin] topology: ' . $e);
            $this->json(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    // ================================================== ผังติดตั้ง AP (แปลน + ระยะห่าง)
    /** ดูได้ทุกบทบาทยกเว้น guest · แก้ได้ admin และผู้ปฏิบัติงาน เฉพาะ console ที่ได้รับมอบหมาย */
    private function pageFloorplan(): void
    {
        $sites = array_values(array_filter(Topology::sources($this->cfg, fn(string $t, string $n) => $t === 'unifi' && $this->netAllowed($t, $n)), fn($s) => substr_count($s['id'], ':') >= 2));
        $this->render('floorplan', ['title' => 'ผังติดตั้ง AP', 'sites' => $sites, 'canEdit' => Access::canWrite($this->me)]);
    }

    private function floorplans(): \Mcp\Floorplan
    {
        return new \Mcp\Floorplan($this->store()->db);
    }

    /** แปลนตาม id ที่ผู้ใช้มีสิทธิ์ */
    private function myPlan(int $id): array
    {
        $p = $this->floorplans()->plan($id);
        if (!$p || !$this->netAllowed('unifi', $p['console'])) throw new \InvalidArgumentException('ไม่พบแปลนนี้ หรือไม่มีสิทธิ์');
        return $p;
    }

    /** ข้อมูลทั้งหน้าของ site: แปลน ตำแหน่ง AP และผลวิเคราะห์ (ข้อมูล AP จาก controller เก็บ cache 5 นาที) */
    private function planState(string $console, string $ref, bool $fresh = false): array
    {
        $fp = $this->floorplans();
        $err = []; $extra = []; $link = [];
        $c = $this->apCache("$console\0$ref", $fresh, fn() => (new \Mcp\Tools\Unifi($this->cfg))->apLayoutInfo($console, $ref));
        if ($c['err']) $err[] = $c['err'];
        foreach ($fp->links($console, $ref) as $l) {
            if (!$this->netAllowed('omada', $l['controller'])) continue;
            $x = $this->apCache("omada\0{$l['controller']}\0{$l['omada_site']}", $fresh, fn() => (new \Mcp\Tools\Omada($this->cfg))->apLayoutInfo($l['controller'], $l['omada_site']));
            if ($x['err']) $err[] = "Omada {$l['controller']}: {$x['err']}";
            elseif (!empty($x['no_radio'])) $err[] = "Omada {$l['controller']}: AP {$x['no_radio']} ตัวไม่ส่งข้อมูลช่องสัญญาณ";
            $extra[] = $x;
            $link[] = $l['name'];
        }
        $at = $c['at'];
        $c = \Mcp\Floorplan::merge($c, $extra, $extra ? $fp->placedElsewhere($console, $ref) : []);
        $plans = $fp->plans($console, $ref);
        $placed = $fp->placements($console, $ref);
        $opt = [];
        foreach (['near', 'far', 'radius'] as $k) $opt[$k] = max(0, min(500, (float)($_POST[$k] ?? 0)));
        return ['plans' => $plans, 'placed' => $placed, 'aps' => (object)$c['aps'], 'at' => $at, 'apError' => implode(' · ', $err), 'omada' => $link,
            'analysis' => \Mcp\Floorplan::analyze($plans, $placed, $c['aps'], $c['heard'], $opt)];
    }

    /** ข้อมูล AP จาก controller เก็บ 5 นาที · ดึงไม่ได้ = ใช้ของเดิมและไม่ลองซ้ำ 1 นาที (ไม่ให้การลาก AP ทุกครั้งต้องรอ timeout) */
    private function apCache(string $key, bool $fresh, callable $get): array
    {
        $f = $this->root . '/logs/planaps-' . substr(hash('sha256', $key), 0, 16) . '.json';
        $c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        if (!is_array($c) || ($c['v'] ?? 0) !== 3) $c = ['v' => 3, 'at' => 0, 'next' => 0, 'err' => ''];
        if ($fresh || time() >= $c['next']) {
            try { $c = ['v' => 3, 'at' => time(), 'next' => time() + 300, 'err' => ''] + $get(); }
            catch (\Throwable $e) { $c['err'] = mb_substr($e->getMessage(), 0, 200); $c['next'] = time() + 60; }
            @file_put_contents($f, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        }
        return $c;
    }

    /** เชื่อม site ของ Omada กับผังของ site นี้ — ไม่ส่ง links = คืนรายการให้เลือก */
    private function pagePlanOmada(): never
    {
        $this->planJson(true, function () {
            [$c, $ref] = $this->planSite();
            $fp = $this->floorplans();
            $old = $fp->links($c, $ref);
            $hosts = \Mcp\Tools\Omada::hosts($this->cfg);
            $sites = []; $errors = [];
            foreach ($old as $l) if (!isset($hosts[$l['controller']]) && $this->netAllowed('omada', $l['controller'])) $sites["{$l['controller']}\0{$l['omada_site']}"] = $l;   // controller ถูกลบแล้ว ให้ยกเลิกการเชื่อมได้
            foreach (array_keys($hosts) as $n) {
                $n = (string)$n;
                if (!$this->netAllowed('omada', $n)) continue;
                try {
                    foreach ((new \Mcp\Tools\Omada($this->cfg))->layoutSites($n) as $s) $sites["$n\0{$s['ref']}"] = ['controller' => $n, 'omada_site' => $s['ref'], 'name' => $s['name']];
                } catch (\Throwable $e) {
                    $errors[] = "$n: " . mb_substr($e->getMessage(), 0, 200);
                    foreach ($old as $l) if ($l['controller'] === $n) $sites["$n\0{$l['omada_site']}"] = $l;   // ต่อไม่ได้ชั่วคราว ยังยกเลิกการเชื่อมได้
                }
            }
            if (!isset($_POST['links'])) {
                $on = array_map(fn($l) => "{$l['controller']}\0{$l['omada_site']}", $old);
                return ['sites' => array_map(fn($k, $s) => $s + ['on' => in_array($k, $on, true)], array_keys($sites), $sites), 'errors' => $errors];
            }
            $want = json_decode((string)$_POST['links'], true);
            if (!is_array($want)) throw new \InvalidArgumentException('รายการ site ไม่ถูกต้อง');
            $new = array_filter($old, fn($l) => !$this->netAllowed('omada', $l['controller']));   // ของ controller ที่ผู้ใช้นี้มองไม่เห็น คงไว้
            foreach ($want as $w) {
                $k = is_array($w) ? ($w['controller'] ?? '') . "\0" . ($w['omada_site'] ?? '') : '';
                if (!isset($sites[$k])) throw new \InvalidArgumentException('ไม่พบ site ของ Omada ที่เลือก หรือไม่มีสิทธิ์');
                $new[$k] = $sites[$k];
            }
            $fp->setLinks($c, $ref, array_values($new));
            $this->store()->log((string)$this->me['username'], 'floorplan_omada', "$c/$ref: " . (implode(', ', array_column($new, 'name')) ?: 'ยกเลิก'));
            return $this->planState($c, $ref);
        });
    }

    /** @param callable():array $fn */
    private function planJson(bool $write, callable $fn): never
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') $this->json(['ok' => false, 'message' => 'ต้องเรียกแบบ POST']);   // CSRF ตรวจเฉพาะ POST
        if ($write && !Access::canWrite($this->me)) $this->json(['ok' => false, 'message' => 'บัญชีนี้ดูได้อย่างเดียว']);
        session_write_close();
        @set_time_limit(90);
        try {
            $r = $fn();
        } catch (\InvalidArgumentException $e) {
            $r = ['ok' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            error_log('[admin] floorplan: ' . $e);
            $r = ['ok' => false, 'message' => $e->getMessage()];
        }
        $this->json($r + ['ok' => true]);
    }

    /** site=unifi:console:ref → [console, ref] (ตรวจสิทธิ์แล้ว) */
    private function planSite(): array
    {
        $p = explode(':', (string)($_POST['site'] ?? ''), 3);
        if (count($p) !== 3 || $p[0] !== 'unifi' || $p[2] === '' || !isset(\Mcp\Tools\Unifi::hosts($this->cfg)[$p[1]]) || !$this->netAllowed('unifi', $p[1])) {
            throw new \InvalidArgumentException('ไม่พบ site นี้ หรือไม่มีสิทธิ์');
        }
        return [$p[1], $p[2]];
    }

    private function pagePlanData(): never
    {
        $this->planJson(false, function () {
            [$c, $ref] = $this->planSite();
            return $this->planState($c, $ref, !empty($_POST['fresh']));
        });
    }

    private function pagePlanImage(): never
    {
        session_write_close();
        try { $p = $this->myPlan((int)($_GET['id'] ?? 0)); } catch (\InvalidArgumentException) { $p = null; }
        if (!$p || !$p['image']) { http_response_code(404); exit; }
        header('Content-Type: ' . $p['image_type']);
        header('Cache-Control: private, max-age=604800');   // URL มีเลขเวอร์ชัน
        echo base64_decode($p['image']);
        exit;
    }

    private function pagePlanSave(): never
    {
        $this->planJson(true, function () {
            $id = (int)($_POST['id'] ?? 0);
            if ($id) { $p = $this->myPlan($id); [$c, $ref] = [$p['console'], $p['site_ref']]; } else [$c, $ref] = $this->planSite();
            $up = $_FILES['image'] ?? null;
            $img = null;
            if ($up && $up['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) throw new \InvalidArgumentException('อัปโหลดรูปไม่สำเร็จ (รหัส ' . $up['error'] . ') — รูปอาจใหญ่เกิน upload_max_filesize');
                $img = (string)file_get_contents($up['tmp_name']);
            }
            $id = $this->floorplans()->save($id, $c, $ref, $_POST, $img, (string)$this->me['username']);
            $this->store()->log((string)$this->me['username'], 'floorplan_save', "#$id " . ($_POST['name'] ?? ''));
            if (isset($_POST['aps'])) $this->placeMany($id, json_decode((string)$_POST['aps'], true));
            return ['id' => $id] + $this->planState($c, $ref);
        });
    }

    /** วาง AP หลายตัวจากไฟล์นำเข้า (หน้าเว็บจับคู่ชื่อ → MAC มาแล้ว) */
    private function placeMany(int $id, mixed $aps): void
    {
        if (!is_array($aps) || count($aps) > 500) throw new \InvalidArgumentException('รายการ AP ในไฟล์ไม่ถูกต้อง');
        $p = $this->myPlan($id);
        foreach ($aps as $a) {
            if (!is_array($a) || !is_numeric($a['x'] ?? null) || !is_numeric($a['y'] ?? null)) throw new \InvalidArgumentException('รายการ AP ในไฟล์ไม่ถูกต้อง');
            $this->floorplans()->place($p, (string)($a['mac'] ?? ''), (float)$a['x'], (float)$a['y'], array_intersect_key($a, array_flip(['place', 'mount', 'height_m', 'azimuth', 'floor'])));
        }
    }

    /** บันทึกห้อง/ผนังของแปลน (ไม่คืนข้อมูลทั้งหน้า เพราะหน้าเว็บมีค่าล่าสุดอยู่แล้ว) */
    private function pagePlanLayout(): never
    {
        $this->planJson(true, function () {
            $p = $this->myPlan((int)($_POST['id'] ?? 0));
            $this->floorplans()->setLayout($p['id'], (string)($_POST['layout'] ?? ''), (string)$this->me['username']);
            return [];
        });
    }

    private function pagePlanScale(): never
    {
        $this->planJson(true, function () {
            $p = $this->myPlan((int)($_POST['id'] ?? 0));
            $this->floorplans()->setWidth($p['id'], (float)($_POST['width_m'] ?? 0), (string)$this->me['username']);
            return $this->planState($p['console'], $p['site_ref']);
        });
    }

    private function pagePlanDelete(): never
    {
        $this->planJson(true, function () {
            $p = $this->myPlan((int)($_POST['id'] ?? 0));
            $this->floorplans()->delete($p['id']);
            $this->store()->log((string)$this->me['username'], 'floorplan_delete', "#{$p['id']} {$p['name']}");
            return $this->planState($p['console'], $p['site_ref']);
        });
    }

    /** วาง/ย้าย AP (remove=1 = เอาออกจากผัง) */
    private function pagePlanPlace(): never
    {
        $this->planJson(true, function () {
            $p = $this->myPlan((int)($_POST['id'] ?? 0));
            $mac = (string)($_POST['mac'] ?? '');
            if (!empty($_POST['remove'])) $this->floorplans()->unplace($p['console'], $mac);
            else $this->floorplans()->place($p, $mac, (float)($_POST['x'] ?? 0), (float)($_POST['y'] ?? 0), array_intersect_key($_POST, array_flip(['place', 'mount', 'height_m', 'azimuth', 'floor'])));
            return $this->planState($p['console'], $p['site_ref']);
        });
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
        }, $this->principal());
    }

    private function pageAi(): void
    {
        $uid = (int)$_SESSION['uid'];
        $chat = isset($_GET['chat']) ? $this->ai()->chat((int)$_GET['chat'], $uid) : null;
        $models = $this->ai()->activeModels($uid);
        $this->render('ai', ['title' => 'ผู้ช่วย AI', 'chats' => $this->ai()->chats($uid), 'chat' => $chat, 'models' => $models,
            'messages' => $chat ? AiAgent::present($this->ai()->messages($chat['id'])) : [],
            'pending' => $chat ? $this->agent()->pendingView($chat['pending']) : null,
            'readOnly' => (bool)$this->cfg->get('READ_ONLY', false) || !Access::canWrite($this->principal())]);
    }

    private function pageAiSend(): never
    {
        $uid = (int)$_SESSION['uid'];
        $text = trim((string)($_POST['text'] ?? ''));
        $modelRef = (int)($_POST['model'] ?? 0);
        if ($text === '') $this->json(['ok' => false, 'error' => 'พิมพ์ข้อความก่อน']);
        if (!$this->ai()->modelForChat($modelRef, $uid)) $this->json(['ok' => false, 'error' => 'เลือกโมเดลก่อน (เปิดใช้โมเดลได้ที่หน้า ผู้ให้บริการ AI)']);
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

    /** แก้ไขได้: ของตัวเอง หรือส่วนกลางถ้าเป็น admin */
    private function canManageProvider(?array $p): bool
    {
        if (!$p) return false;
        return $p['owner_id'] === null ? $this->isAdmin() : $p['owner_id'] === (int)$_SESSION['uid'];
    }

    /** ผู้ให้บริการที่ผู้ใช้นี้แก้ไขได้ — ไม่ใช่ = null */
    private function myProvider(int $id): ?array
    {
        $p = $this->ai()->provider($id);
        return $this->canManageProvider($p) ? $p : null;
    }

    private function pageAiProviders(): void
    {
        $id = (int)($_GET['id'] ?? 0);
        $edit = isset($_GET['edit']) ? $this->myProvider((int)$_GET['edit']) : null;
        $preset = (string)($_GET['preset'] ?? 'anthropic');
        if (!isset(AiClient::PRESETS[$preset])) $preset = 'custom';
        $f = $edit ?? ['id' => 0, 'name' => AiClient::PRESETS[$preset]['label'], 'preset' => $preset, 'kind' => AiClient::PRESETS[$preset]['kind'],
                       'base_url' => AiClient::PRESETS[$preset]['base'], 'enabled' => true, 'has_key' => false, 'key_hint' => '',
                       'owner_id' => (($_GET['scope'] ?? '') === 'central' && $this->isAdmin()) ? null : (int)$_SESSION['uid']];
        $prov = $id ? $this->myProvider($id) : null;
        $this->render('aiproviders', ['title' => 'ผู้ให้บริการ AI', 'providers' => $this->ai()->providers((int)$_SESSION['uid']), 'f' => $f,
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
        if ($id) {
            $old = $this->myProvider($id) ?? $this->fail(403, 'แก้ไขได้เฉพาะผู้ให้บริการของคุณ (ส่วนกลางแก้ได้เฉพาะ admin)');
            $owner = $old['owner_id'];
        } else {
            $owner = (($_POST['scope'] ?? '') === 'central' && $this->isAdmin()) ? null : (int)$_SESSION['uid'];
        }
        if ($this->ai()->providerNameTaken($d['name'], $owner, $id)) $errs[] = 'ชื่อนี้มีอยู่แล้ว';
        if ($d['name'] === '' || mb_strlen($d['name']) > 64) $errs[] = 'ต้องตั้งชื่อ (ไม่เกิน 64 ตัว)';
        if (!preg_match('#^https?://[^\s]+$#i', $d['base_url'])) $errs[] = 'Base URL ต้องขึ้นต้นด้วย https:// (หรือ http:// สำหรับเครื่องในวงแลน)';
        if ($id === 0 && $key === '' && AiClient::PRESETS[$preset]['key']) $errs[] = 'ต้องใส่ API key';
        if ($errs) { $this->flash('err', implode(' • ', $errs)); $this->redirect('aiproviders', $id ? ['edit' => $id] : ['preset' => $preset]); }
        try {
            $id = $this->ai()->saveProvider($d, $key !== '' ? $key : ($id ? null : ''), $id ?: null, $owner);
        } catch (\PDOException $e) {
            $this->flash('err', str_contains($e->getMessage(), 'Duplicate') ? 'ชื่อนี้มีอยู่แล้ว' : $e->getMessage());
            $this->redirect('aiproviders', ['preset' => $preset]);
        }
        $this->store()->log((string)$_SESSION['user'], 'ai_provider_save', ($owner === null ? '[ส่วนกลาง] ' : '[ส่วนตัว] ') . $d['name'] . ' ' . $d['base_url']);
        $this->flash('ok', 'บันทึกแล้ว — กด "ทดสอบ / ดึงรายชื่อโมเดล" แล้วเปิดใช้โมเดลที่ต้องการ');
        $this->redirect('aiproviders', ['id' => $id]);
    }

    private function pageAiProviderDelete(): void
    {
        $p = $this->myProvider((int)($_POST['id'] ?? 0));
        if ($p) { $this->ai()->deleteProvider($p['id']); $this->store()->log((string)$_SESSION['user'], 'ai_provider_delete', $p['name']); $this->flash('ok', 'ลบ ' . $p['name'] . ' แล้ว'); }
        $this->redirect('aiproviders');
    }

    private function pageAiProviderToggle(): void
    {
        $p = $this->myProvider((int)($_POST['id'] ?? 0)) ?? $this->fail(404, 'ไม่พบผู้ให้บริการ');
        $this->ai()->setProviderEnabled($p['id'], !$p['enabled']);
        $this->redirect('aiproviders', ($_POST['back'] ?? '') === 'detail' ? ['id' => $p['id']] : []);
    }

    private function pageAiProviderTest(): never
    {
        $p = $this->myProvider((int)($_POST['id'] ?? 0)) ?? $this->json(['ok' => false, 'message' => 'ไม่พบผู้ให้บริการ']);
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
        $p = $this->myProvider((int)($_POST['provider'] ?? 0)) ?? $this->fail(404, 'ไม่พบผู้ให้บริการ');
        $n = $this->ai()->saveModelSelection($p['id'], (array)($_POST['models'] ?? []));
        $this->store()->log((string)$_SESSION['user'], 'ai_models_save', $p['name'] . " เปิด $n โมเดล");
        $this->flash('ok', "บันทึกแล้ว — เปิดใช้ $n โมเดลของ {$p['name']}" . ($n && !$p['enabled'] ? ' (ผู้ให้บริการนี้ยังปิดอยู่ กด เปิดใช้ ก่อน)' : '') . ($n ? ' · เลือกใช้ได้ที่หน้า ผู้ช่วย AI' : ''));
        $this->redirect('aiproviders', ['id' => $p['id']]);
    }

    private function pageAiModelAdd(): void
    {
        $pid = (int)($_POST['provider'] ?? 0);
        $m = trim((string)($_POST['model_id'] ?? ''));
        if ($this->myProvider($pid) && preg_match('#^[\w.:/@+-]{1,200}$#u', $m)) { $this->ai()->addModel($pid, $m); $this->flash('ok', "เพิ่มและเปิดใช้โมเดล $m แล้ว"); }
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
    /** ติดตั้งแล้ว = มีค่าฐานข้อมูลใน config, เชื่อมต่อได้ และมีผู้ใช้อย่างน้อย 1 คน */
    private function installed(): bool
    {
        if (!Store::configured($this->cfg) || !extension_loaded('pdo_mysql')) return false;
        try {
            return $this->store()->userCount() > 0;
        } catch (\Throwable $e) {
            error_log('[admin] not installed / DB unavailable: ' . $e->getMessage());
            $this->store = null;
            return false;
        }
    }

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

    /** ผู้ใช้ปัจจุบันในรูป principal (ใช้กับ Server/AiAgent เพื่อกรอง tool ตามบทบาท) */
    public function principal(): ?array
    {
        return $this->me ? ['id' => (int)$this->me['id'], 'username' => $this->me['username'], 'role' => $this->me['role'] ?? 'admin', 'via' => 'session',
            'devices' => $this->store()->deviceScope($this->me)] : null;
    }

    /** เครื่องในหน้า อุปกรณ์เครือข่าย อยู่ในขอบเขตที่ผู้ใช้ได้รับมอบหมายไหม */
    private function netAllowed(string $netType, string $name): bool
    {
        $scope = $this->principal()['devices'] ?? null;
        if ($scope === null) return true;
        $dtype = ['pve' => 'pve', 'pfsense' => 'pf', 'mikrotik' => 'mt', 'cisco' => 'sg', 'omada' => 'omada', 'unifi' => 'unifi', 'unifi-cloud' => 'unifi_cloud'][$netType] ?? '';
        return in_array($name, $scope[$dtype] ?? [], true);
    }

    /** session นี้เข้าสู่ระบบผ่าน SSO (ไม่ต้องเตือนเรื่อง 2FA) */
    public function viaSso(): bool
    {
        return ($_SESSION['via'] ?? '') === 'sso';
    }

    public function isAdmin(): bool
    {
        return ($this->me['role'] ?? '') === 'admin';
    }

    public function me(): ?array
    {
        return $this->me;
    }

    public function canRun(): bool
    {
        return Commands::runAllowed($this->cfg);
    }

    public function csrf(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    }

    /** URL เต็มของหน้า (ใช้แสดงให้นำไปตั้งค่าที่ระบบอื่น) */
    public function absUrl(string $p): string
    {
        $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php'))), '/');
        return (Env::isHttps() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/' . $this->url($p);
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

    private function render(string $view, array $data = [], int $httpCode = 200, bool $layout = true): void
    {
        http_response_code($httpCode);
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
