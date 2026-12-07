<?php
declare(strict_types=1);

namespace Mcp;

use Mcp\Admin\Store;

/**
 * OAuth 2.1 Authorization Server แบบเล็ก (Authorization Code + PKCE S256 + Dynamic Client Registration)
 * ทำให้ Claude Custom Connector (เว็บ / Android / iOS) เชื่อมต่อ MCP endpoint นี้ได้
 * ผู้ใช้ล็อกอินด้วยบัญชีผู้ดูแล (mgr_users) แล้วกด "อนุญาต"
 */
final class OAuth
{
    private const ACCESS_TTL = 3600;
    private const REFRESH_TTL = 2592000;   // 30 วัน
    private const CODE_TTL = 120;

    private ?\PDO $db = null;

    public function __construct(private Config $cfg) {}

    /** URL สาธารณะของ endpoint (ไม่มี / ท้าย) — ตั้ง PUBLIC_URL เมื่ออยู่หลัง proxy/tunnel */
    public function base(): string
    {
        $u = rtrim((string)$this->cfg->get('PUBLIC_URL', ''), '/');
        if ($u !== '') return $u;
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        $dir = preg_replace('#/admin$#', '', $dir) ?? $dir;   // เรียกจากหน้า admin → ชี้กลับไปที่ endpoint จริง
        return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
    }

    public function challengeHeader(): string
    {
        return 'Bearer resource_metadata="' . $this->base() . '/.well-known/oauth-protected-resource"';
    }

    /** ตรวจ access token — คืนผู้ใช้เจ้าของ token (ต้องยังเปิดใช้งาน) หรือ null */
    public function user(string $token): ?array
    {
        if ($token === '' || !$this->ready()) return null;
        (new Store($this->db()))->ensureUsers();
        $s = $this->db()->prepare("SELECT u.id, u.username, u.role, u.device_scope FROM mgr_oauth_tokens t JOIN mgr_users u ON u.id = t.user_id
            WHERE t.token_hash = ? AND t.type = 'access' AND t.expires_at > NOW() AND u.disabled = 0");
        $s->execute([hash('sha256', $token)]);
        $u = $s->fetch();
        if (!$u) return null;
        $u['devices'] = (new Store($this->db()))->deviceScope($u);
        return $u;
    }

    public function validate(string $token): bool
    {
        return $this->user($token) !== null;
    }

    /** คืน sub-path หลัง base ของสคริปต์ (เช่น "authorize") */
    public static function subPath(): string
    {
        $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        if (str_starts_with($path, '/.well-known/')) return ltrim($path, '/');   // AliasMatch ที่ระดับรากโฮสต์ (ต้องตั้ง PUBLIC_URL)
        $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
        $sub = str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
        $sub = trim($sub, '/');
        return $sub === 'index.php' ? '' : $sub;
    }

    /** จัดการ route ของ OAuth; คืน true ถ้าจัดการแล้ว (จบ response) */
    public function route(string $sub): bool
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $isWk = str_starts_with($sub, '.well-known/');
        if (!$isWk && !in_array($sub, ['authorize', 'token', 'register'], true)) return false;

        if ($method === 'OPTIONS') { $this->cors(); http_response_code(204); return true; }

        // ใช้โดยหน้าตรวจความพร้อม: path นี้ผ่าน rewrite/.well-known ได้ไหม และ Authorization header ถึง PHP ไหม
        if ($sub === '.well-known/mcp-infra-probe') {
            $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
            $this->json(['probe' => true, 'auth' => $auth === 'Bearer probe'], 200, true);
            return true;
        }
        if (str_starts_with($sub, '.well-known/oauth-protected-resource')) {
            $this->json(['resource' => $this->base(), 'authorization_servers' => [$this->base()], 'bearer_methods_supported' => ['header'], 'scopes_supported' => ['mcp']], 200, true);
            return true;
        }
        if (str_starts_with($sub, '.well-known/oauth-authorization-server') || str_starts_with($sub, '.well-known/openid-configuration')) {
            $b = $this->base();
            $this->json([
                'issuer' => $b, 'authorization_endpoint' => "$b/authorize", 'token_endpoint' => "$b/token", 'registration_endpoint' => "$b/register",
                'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none'], 'scopes_supported' => ['mcp'],
            ], 200, true);
            return true;
        }
        if ($isWk) return false;

        if (!$this->ready()) {
            $this->json(['error' => 'server_error', 'error_description' => 'ยังไม่ได้ติดตั้งระบบจัดการ (เปิด /admin เพื่อ Setup) จึงยังใช้ OAuth ไม่ได้'], 503);
            return true;
        }
        match ($sub) {
            'register'  => $this->register(),
            'authorize' => $this->authorize($method),
            'token'     => $this->token(),
        };
        return true;
    }

    // ---------------------------------------------------------------- register
    private function register(): void
    {
        $in = json_decode((string)file_get_contents('php://input'), true);
        $uris = is_array($in) ? ($in['redirect_uris'] ?? null) : null;
        if (!is_array($uris) || !$uris || count($uris) > 10) $this->oauthError('invalid_redirect_uri', 'redirect_uris ไม่ถูกต้อง');
        foreach ($uris as $u) if (!is_string($u) || !self::validRedirect($u)) $this->oauthError('invalid_redirect_uri', 'redirect_uri ต้องเป็น https (หรือ http://localhost)');

        $db = $this->db();
        if ((int)$db->query('SELECT COUNT(*) FROM mgr_oauth_clients')->fetchColumn() > 1000) {
            $db->exec('DELETE FROM mgr_oauth_clients WHERE created_at < NOW() - INTERVAL 30 DAY');
        }
        $id = bin2hex(random_bytes(16));
        $name = mb_substr(is_string($in['client_name'] ?? null) ? $in['client_name'] : 'MCP client', 0, 120);
        $db->prepare('INSERT INTO mgr_oauth_clients (client_id, client_name, redirect_uris) VALUES (?,?,?)')->execute([$id, $name, json_encode(array_values($uris))]);
        $this->json([
            'client_id' => $id, 'client_name' => $name, 'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none',
        ], 201, true);
    }

    // --------------------------------------------------------------- authorize
    private function authorize(string $method): void
    {
        $p = $method === 'POST' ? $_POST : $_GET;
        $client = $this->client((string)($p['client_id'] ?? ''));
        $redirect = (string)($p['redirect_uri'] ?? '');
        // ถ้า client/redirect ไม่ถูกต้อง ห้าม redirect กลับ (กัน open redirect)
        if ($client === null || !in_array($redirect, $client['uris'], true)) {
            $this->page('คำขอไม่ถูกต้อง', '<p class="err">client_id หรือ redirect_uri ไม่ถูกต้อง</p>', 400);
        }
        $state = (string)($p['state'] ?? '');
        $challenge = (string)($p['code_challenge'] ?? '');
        if (($p['response_type'] ?? '') !== 'code' || ($p['code_challenge_method'] ?? '') !== 'S256' || !preg_match('/^[A-Za-z0-9_\-]{43,128}$/', $challenge)) {
            $this->back($redirect, ['error' => 'invalid_request', 'error_description' => 'ต้องใช้ response_type=code และ PKCE S256'], $state);
        }

        $err = '';
        if ($method === 'POST') {
            if (isset($_POST['deny'])) $this->back($redirect, ['error' => 'access_denied'], $state);
            $store = new Store($this->db());
            $store->ensureUsers();
            $u = $store->user((string)($_POST['username'] ?? ''));
            if ($u && !empty($u['disabled'])) $u = null;   // บัญชีที่ถูกปิดใช้งาน
            $pwOk = $u && password_verify((string)($_POST['password'] ?? ''), $u['password_hash']);
            // บัญชีที่เปิด 2FA ต้องใส่รหัสจากแอป Authenticator (หรือรหัสสำรอง) ด้วย
            $mfaOk = $pwOk && (empty($u['totp_secret'])
                || \Mcp\Admin\App::verify2fa($store, new \Mcp\Admin\AiStore($this->db(), $this->cfg->root), $u, (string)($_POST['otp'] ?? '')));
            if ($pwOk && $mfaOk) {
                $code = bin2hex(random_bytes(32));
                $this->db()->prepare('DELETE FROM mgr_oauth_codes WHERE expires_at < NOW()')->execute();
                $this->db()->prepare('INSERT INTO mgr_oauth_codes (code_hash, client_id, user_id, redirect_uri, code_challenge, expires_at) VALUES (?,?,?,?,?, NOW() + INTERVAL ' . self::CODE_TTL . ' SECOND)')
                    ->execute([hash('sha256', $code), $client['id'], $u['id'], $redirect, $challenge]);
                $store->log($u['username'], 'oauth_authorize', $client['name']);
                $this->back($redirect, ['code' => $code], $state);
            }
            usleep(700000);
            $err = $pwOk ? 'รหัส 2FA ไม่ถูกต้อง' : 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
        }

        $hidden = '';
        foreach (['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource'] as $k) {
            if (isset($p[$k])) $hidden .= '<input type="hidden" name="' . $k . '" value="' . htmlspecialchars((string)$p[$k], ENT_QUOTES) . '">';
        }
        $name = htmlspecialchars($client['name'] ?: 'MCP client', ENT_QUOTES);
        $body = '<p><b>' . $name . '</b> ขออนุญาตใช้ MCP Server นี้ (Proxmox / RADIUS / pfSense) ในนามของคุณ — สิทธิ์เท่ากับบทบาทของบัญชีที่ล็อกอิน</p>'
            . ($err ? '<p class="err">' . htmlspecialchars($err) . '</p>' : '')
            . '<form method="post">' . $hidden
            . '<label>ชื่อผู้ใช้<input name="username" autocomplete="username" required autofocus></label>'
            . '<label>รหัสผ่าน<input type="password" name="password" autocomplete="current-password" required></label>'
            . '<label>รหัส 2FA <small>(ถ้าเปิดไว้ — 6 หลักจากแอป หรือรหัสสำรอง)</small><input name="otp" autocomplete="one-time-code" inputmode="numeric" maxlength="12"></label>'
            . '<div class="row"><button type="submit">อนุญาต</button><button type="submit" name="deny" value="1" class="sec" formnovalidate>ปฏิเสธ</button></div></form>';
        $this->page('อนุญาตการเข้าถึง', $body);
    }

    // ------------------------------------------------------------------- token
    private function token(): void
    {
        $this->cors();
        $db = $this->db();
        $grant = (string)($_POST['grant_type'] ?? '');

        if ($grant === 'authorization_code') {
            $code = (string)($_POST['code'] ?? '');
            $s = $db->prepare('SELECT * FROM mgr_oauth_codes WHERE code_hash = ? AND expires_at > NOW()');
            $s->execute([hash('sha256', $code)]);
            $row = $s->fetch();
            $db->prepare('DELETE FROM mgr_oauth_codes WHERE code_hash = ?')->execute([hash('sha256', $code)]);   // ใช้ได้ครั้งเดียว
            $verifier = (string)($_POST['code_verifier'] ?? '');
            $calc = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (!$row || $row['client_id'] !== ($_POST['client_id'] ?? '') || $row['redirect_uri'] !== ($_POST['redirect_uri'] ?? '')
                || !hash_equals($row['code_challenge'], $calc)) {
                $this->oauthError('invalid_grant', 'code ไม่ถูกต้อง หมดอายุ หรือ PKCE ไม่ตรง');
            }
            $this->issue($row['client_id'], (int)$row['user_id']);
        }

        if ($grant === 'refresh_token') {
            $h = hash('sha256', (string)($_POST['refresh_token'] ?? ''));
            $s = $db->prepare("SELECT * FROM mgr_oauth_tokens WHERE token_hash = ? AND type = 'refresh' AND expires_at > NOW()");
            $s->execute([$h]);
            $row = $s->fetch();
            if (!$row || ($_POST['client_id'] ?? $row['client_id']) !== $row['client_id']) $this->oauthError('invalid_grant', 'refresh_token ไม่ถูกต้องหรือหมดอายุ');
            $db->prepare('DELETE FROM mgr_oauth_tokens WHERE token_hash = ?')->execute([$h]);                    // หมุน refresh token
            $this->issue($row['client_id'], (int)$row['user_id']);
        }
        $this->oauthError('unsupported_grant_type', 'รองรับ authorization_code และ refresh_token');
    }

    private function issue(string $clientId, int $userId): never
    {
        $db = $this->db();
        $u = (new Store($db))->userById($userId);
        if (!$u || !empty($u['disabled'])) $this->oauthError('invalid_grant', 'บัญชีผู้ใช้ถูกปิดใช้งานหรือถูกลบ');
        $db->exec('DELETE FROM mgr_oauth_tokens WHERE expires_at < NOW()');
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        $ins = $db->prepare('INSERT INTO mgr_oauth_tokens (token_hash, type, client_id, user_id, expires_at) VALUES (?,?,?,?, NOW() + INTERVAL ? SECOND)');
        $ins->execute([hash('sha256', $access), 'access', $clientId, $userId, self::ACCESS_TTL]);
        $ins->execute([hash('sha256', $refresh), 'refresh', $clientId, $userId, self::REFRESH_TTL]);
        $this->json(['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => 'mcp'], 200, true);
    }

    // ----------------------------------------------------------------- helpers
    private function ready(): bool
    {
        try {
            return Store::configured($this->cfg) && $this->db() instanceof \PDO;
        } catch (\Throwable) {
            return false;
        }
    }

    private function db(): \PDO
    {
        return $this->db ??= Store::connect($this->cfg);
    }

    /** @return array{id:string,name:string,uris:list<string>}|null */
    private function client(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) return null;
        $s = $this->db()->prepare('SELECT * FROM mgr_oauth_clients WHERE client_id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        return $r ? ['id' => $r['client_id'], 'name' => $r['client_name'], 'uris' => json_decode($r['redirect_uris'], true) ?: []] : null;
    }

    private static function validRedirect(string $u): bool
    {
        $p = parse_url($u);
        if (!$p || empty($p['scheme']) || empty($p['host']) || isset($p['fragment'])) return false;
        if ($p['scheme'] === 'https') return true;
        return $p['scheme'] === 'http' && in_array($p['host'], ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private function back(string $redirect, array $params, string $state): never
    {
        if ($state !== '') $params['state'] = $state;
        $sep = str_contains($redirect, '?') ? '&' : '?';
        header('Location: ' . $redirect . $sep . http_build_query($params), true, 302);
        exit;
    }

    private function oauthError(string $err, string $desc, int $status = 400): never
    {
        $this->json(['error' => $err, 'error_description' => $desc], $status, true);
    }

    private function cors(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    }

    private function json(array $d, int $status, bool $cors = false): never
    {
        if ($cors) $this->cors();
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private function page(string $title, string $body, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' https: http:; frame-ancestors 'none'");
        header('Cache-Control: no-store');
        $t = htmlspecialchars($title);
        echo <<<HTML
<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>$t</title>
<style>:root{color-scheme:light dark}body{font:16px system-ui,'Leelawadee UI',sans-serif;max-width:420px;margin:8vh auto;padding:0 16px}
label{display:block;margin:12px 0;font-size:14px}input{display:block;width:100%;box-sizing:border-box;padding:10px;margin-top:4px;font-size:16px}
.row{display:flex;gap:8px;margin-top:16px}button{flex:1;padding:12px;font-size:16px;border:0;border-radius:8px;background:#2563eb;color:#fff}
button.sec{background:#6b7280}.err{color:#dc2626}</style></head><body><h1>$t</h1>$body</body></html>
HTML;
        exit;
    }
}
