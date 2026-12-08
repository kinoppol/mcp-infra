<?php
declare(strict_types=1);

namespace Mcp;

use Mcp\Admin\Store;

/**
 * ผู้ใช้หลายคน: บทบาท (role) และการยืนยันตัวตนของ MCP endpoint
 *
 * บทบาท
 * - admin    : ทุกอย่าง รวมถึงตั้งค่าระบบ เพิ่ม/ลบผู้ใช้
 * - operator : ใช้ tool ทั้งหมด (tool แก้ไขระบบยังต้องอนุมัติทุกครั้ง) และดูหน้าต่าง ๆ แต่แก้การตั้งค่าไม่ได้
 * - viewer   : ใช้ได้เฉพาะ tool อ่านอย่างเดียว — tool แก้ไขระบบถูกซ่อนทั้งใน MCP และผู้ช่วย AI
 * - guest    : ผู้ใช้ที่เข้าผ่าน SSO ครั้งแรก — ดูได้เฉพาะสถานะอุปกรณ์ (แดชบอร์ด) และผังเครือข่าย
 *              ไม่มีสิทธิ์ MCP/ผู้ช่วย AI/token จนกว่า admin จะเปลี่ยนบทบาท
 *
 * principal = ['id' => int, 'username' => string, 'role' => string, 'via' => 'session'|'token'|'oauth'|'static',
 *              'devices' => null (ทุกเครื่อง) | ['mt' => ['core', …], 'pve' => […], …] (เฉพาะเครื่องที่ admin มอบหมาย)]
 */
final class Access
{
    public const ROLES = ['admin' => 'ผู้ดูแลระบบ', 'operator' => 'ผู้ปฏิบัติงาน', 'viewer' => 'ดูอย่างเดียว', 'guest' => 'ผู้เยี่ยมชม (ดูสถานะ/ผัง)'];
    /** หน้าที่ guest เปิดได้ (นอกนั้นต้องให้ admin มอบหมายบทบาทก่อน) */
    public const GUEST_PAGES = ['dashboard', 'topology', 'topodata', 'alerts', 'nettest', 'proxmoxtest', 'logout'];
    public const TOKEN_PREFIX = 'mcpu_';

    public static function validRole(string $r): bool
    {
        return isset(self::ROLES[$r]);
    }

    public static function canWrite(?array $p): bool
    {
        return $p === null || in_array($p['role'] ?? '', ['admin', 'operator'], true);
    }

    public static function isGuest(?array $p): bool
    {
        return ($p['role'] ?? '') === 'guest';
    }

    public static function isAdmin(?array $p): bool
    {
        return ($p['role'] ?? '') === 'admin';
    }

    /** token ส่วนตัวแบบใหม่: mcpu_ + 48 hex — เก็บเฉพาะ sha256 */
    public static function newToken(): string
    {
        return self::TOKEN_PREFIX . bin2hex(random_bytes(24));
    }

    /**
     * ตรวจ Authorization header ของ MCP endpoint → principal หรือ null
     * ลำดับ: token ส่วนตัว (mcpu_…) → OAuth access token → MCP_TOKEN เดิมใน config (ถือเป็น admin)
     */
    public static function fromBearer(Config $cfg, OAuth $oauth, string $auth): ?array
    {
        $p = self::bearer($cfg, $oauth, $auth);
        return self::isGuest($p) ? null : $p;   // guest ยังไม่มีสิทธิ์ใช้ MCP
    }

    private static function bearer(Config $cfg, OAuth $oauth, string $auth): ?array
    {
        if (!str_starts_with($auth, 'Bearer ')) return null;
        $bearer = trim(substr($auth, 7));
        if ($bearer === '') return null;

        if (str_starts_with($bearer, self::TOKEN_PREFIX)) {
            if (!Store::configured($cfg)) return null;
            try {
                return (new Store(Store::connect($cfg)))->tokenUser($bearer);
            } catch (\Throwable) {
                return null;
            }
        }

        $u = $oauth->user($bearer);
        if ($u) return ['id' => (int)$u['id'], 'username' => $u['username'], 'role' => $u['role'] ?? 'admin', 'via' => 'oauth', 'devices' => $u['devices'] ?? null];

        $static = (string)$cfg->get('MCP_TOKEN', '');
        if ($static !== '' && $static !== 'change-me' && hash_equals($static, $bearer)) {
            return ['id' => 0, 'username' => 'MCP_TOKEN', 'role' => 'admin', 'via' => 'static'];
        }
        return null;
    }
}
