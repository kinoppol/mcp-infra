<?php
declare(strict_types=1);

namespace Mcp\Admin;

/** TOTP (RFC 6238: SHA-1, 6 หลัก, 30 วินาที) — ใช้กับ Google Authenticator, Microsoft Authenticator, Authy, 1Password ฯลฯ */
final class Totp
{
    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public const PERIOD = 30;

    public static function newSecret(): string
    {
        return self::base32(random_bytes(20));
    }

    public static function base32(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 5) as $chunk) $out .= self::B32[bindec(str_pad($chunk, 5, '0'))];
        return $out;
    }

    public static function unbase32(string $s): string
    {
        $s = strtoupper(preg_replace('/[\s=-]/', '', $s) ?? '');
        $bits = '';
        foreach (str_split($s) as $c) {
            $i = strpos(self::B32, $c);
            if ($i === false) throw new \InvalidArgumentException('secret ไม่ใช่ base32');
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
        return $out;
    }

    public static function code(string $secret, int $step): string
    {
        $h = hash_hmac('sha1', pack('J', $step), self::unbase32($secret), true);
        $o = ord($h[19]) & 0x0f;
        $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * ตรวจรหัส (ยอมให้นาฬิกาคลาดได้ ±1 ช่วง) — คืน step ที่ตรง หรือ null
     * ส่ง $lastStep เพื่อกันการใช้รหัสเดิมซ้ำ (replay)
     */
    public static function verify(string $secret, string $code, ?int $lastStep = null, ?int $now = null): ?int
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== 6 || $secret === '') return null;
        $t = intdiv($now ?? time(), self::PERIOD);
        for ($i = -1; $i <= 1; $i++) {
            $s = $t + $i;
            if ($lastStep !== null && $s <= $lastStep) continue;
            if (hash_equals(self::code($secret, $s), $code)) return $s;
        }
        return null;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&period=' . self::PERIOD . '&digits=6&algorithm=SHA1';
    }

    /** รหัสสำรอง 8 ชุด รูปแบบ xxxx-xxxx (ตัวอักษรที่อ่านไม่สับสน) */
    public static function recoveryCodes(int $n = 8): array
    {
        $abc = 'abcdefghjkmnpqrstuvwxyz23456789';
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $c = '';
            for ($j = 0; $j < 8; $j++) $c .= $abc[random_int(0, strlen($abc) - 1)];
            $out[] = substr($c, 0, 4) . '-' . substr($c, 4);
        }
        return $out;
    }

    public static function normRecovery(string $c): string
    {
        $c = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $c) ?? '');
        return strlen($c) === 8 ? substr($c, 0, 4) . '-' . substr($c, 4) : '';
    }
}
