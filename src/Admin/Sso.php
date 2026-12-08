<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\Config;

/**
 * SSO ผ่าน RVC-ONE
 *
 * 1. ?p=sso สร้าง state สุ่มเก็บใน session แล้วพาไป OA_AUTHORIZE_URL
 * 2. IdP POST token_id / token_key / state กลับมาที่ OA_REDIRECT_URI (public/auth/sso-callback.php ส่งต่อให้ ?p=ssocallback)
 * 3. ตรวจโทเคนฝั่ง server กับ OA_VERIFY_URL ด้วย client_id/secret (HTTP Basic) — ไม่เชื่อ token_id เอง
 *
 * ห้าม log token_id / token_key / client_secret
 */
final class Sso
{
    public const MODES = ['password' => 'ชื่อผู้ใช้ + รหัสผ่าน', 'sso' => 'SSO (RVC-ONE) อย่างเดียว', 'both' => 'ทั้งสองแบบ'];

    /** ค่ามาตรฐานของ RVC-ONE — ใช้เมื่อ config.php ไม่มีค่า/ปล่อยว่าง (config.php เดิมไม่มี key ใหม่เหล่านี้) */
    public const DEFAULTS = [
        'OA_AUTHORIZE_URL' => 'https://workspace.rvc.ac.th/oa/index.php',
        'OA_VERIFY_URL' => 'https://workspace.rvc.ac.th/oa/api/verify_token.php',
    ];

    public function __construct(private Config $cfg) {}

    /** ค่าตั้งของ SSO (ว่าง → ค่ามาตรฐาน) */
    public static function value(Config $cfg, string $k): string
    {
        $v = trim((string)$cfg->get($k, ''));
        return $v !== '' ? $v : (self::DEFAULTS[$k] ?? '');
    }

    private function v(string $k): string
    {
        return self::value($this->cfg, $k);
    }

    public static function mode(Config $cfg): string
    {
        $m = (string)$cfg->get('LOGIN_MODE', 'password');
        return isset(self::MODES[$m]) ? $m : 'password';
    }

    /** ตั้งค่า SSO ครบ (client id/secret/redirect) */
    public function configured(): bool
    {
        foreach (['OA_AUTHORIZE_URL', 'OA_VERIFY_URL', 'OA_CLIENT_ID', 'OA_CLIENT_SECRET', 'OA_REDIRECT_URI'] as $k) {
            if ($this->v($k) === '') return false;
        }
        return true;
    }

    /** เปิดให้ล็อกอินด้วย SSO ได้ไหม (โหมด sso/both และตั้งค่าครบ) */
    public function enabled(): bool
    {
        return self::mode($this->cfg) !== 'password' && $this->configured();
    }

    /** ผู้ใช้ทั่วไปใช้ชื่อผู้ใช้/รหัสผ่านได้ไหม (โหมด sso: เฉพาะ admin ผ่านลิงก์สำรอง) */
    public function passwordForAll(): bool
    {
        return self::mode($this->cfg) !== 'sso' || !$this->configured();
    }

    public function authorizeUrl(string $state): string
    {
        $u = $this->v('OA_AUTHORIZE_URL');
        return $u . (str_contains($u, '?') ? '&' : '?') . http_build_query([
            'client_id' => $this->v('OA_CLIENT_ID'),
            'redirect_uri' => $this->v('OA_REDIRECT_URI'),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * ตรวจโทเคนกับ IdP → ข้อมูลผู้ใช้ (มี id เสมอ)
     * @throws \RuntimeException ข้อความภาษาไทยที่แสดงผู้ใช้ได้ (ไม่มีค่าโทเคน/secret)
     */
    public function verify(string $tokenId, string $tokenKey): array
    {
        if (!preg_match('/^\d+_\d+$/', $tokenId) || !preg_match('/^[a-f0-9]{64}$/i', $tokenKey)) {
            throw new \RuntimeException('ข้อมูลยืนยันตัวตนจาก RVC-ONE ไม่ถูกต้อง');
        }
        $exp = (int)substr($tokenId, strpos($tokenId, '_') + 1);
        if ($exp < time() - 30) throw new \RuntimeException('โทเคนจาก RVC-ONE หมดอายุแล้ว — เข้าสู่ระบบใหม่อีกครั้ง');

        $ch = curl_init($this->v('OA_VERIFY_URL'));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['token_id' => $tokenId, 'token_key' => $tokenKey]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $this->v('OA_CLIENT_ID') . ':' . $this->v('OA_CLIENT_SECRET'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            error_log('[sso] verify endpoint unreachable: ' . $err);
            throw new \RuntimeException('ติดต่อ RVC-ONE ไม่ได้ (' . $err . ') — ลองใหม่ภายหลัง หรือแจ้งผู้ดูแลระบบ');
        }
        $j = json_decode((string)$body, true);
        if (!is_array($j)) {
            error_log("[sso] verify endpoint HTTP $code: non-JSON response");
            throw new \RuntimeException("RVC-ONE ตอบกลับไม่ถูกต้อง (HTTP $code)");
        }
        if (($j['valid'] ?? false) !== true || !isset($j['user']['id'])) {
            $e = (string)($j['error'] ?? '');
            error_log("[sso] verify rejected HTTP $code: $e");
            throw new \RuntimeException(match ($e) {
                'invalid_client' => 'ระบบนี้ยืนยันตัวกับ RVC-ONE ไม่ผ่าน (client_id/secret ไม่ถูกต้อง หรือแอปถูกปิด) — แจ้งผู้ดูแลระบบ',
                'token not issued to this client' => 'โทเคนนี้ไม่ได้ออกให้ระบบนี้',
                default => 'โทเคนไม่ถูกต้องหรือหมดอายุ — เข้าสู่ระบบใหม่อีกครั้ง',
            });
        }
        return $j['user'];
    }

    /** ชื่อที่แสดงจากข้อมูล IdP: ชื่อ นามสกุล (แผนก) */
    public static function displayName(array $u): string
    {
        $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
        $d = trim((string)($u['department'] ?? ''));
        return trim($n . ($d !== '' ? " ($d)" : '')) ?: 'RVC-ONE #' . $u['id'];
    }
}
