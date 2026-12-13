<?php
namespace Mcp\Tools;

use Mcp\{Config, Db};

/** FreeRADIUS ที่เก็บข้อมูลใน MariaDB (schema มาตรฐานของ rlm_sql) */
final class Radius
{
    use RadiusExtra;

    public function __construct(private Config $c) {}
    private function q(string $sql, array $p = []): array { $s = Db::pdo($this->c)->prepare($sql); $s->execute($p); return $s->fetchAll(); }
    private function x(string $sql, array $p = []): int { $s = Db::pdo($this->c)->prepare($sql); $s->execute($p); return $s->rowCount(); }

    public function tools(): array
    {
        $user = ['username' => ['string', 'ชื่อผู้ใช้', true]];
        return array_merge([
            ['name' => 'radius_online_users', 'write' => false, 'description' => 'ผู้ใช้ที่กำลังออนไลน์ (session ที่ยังไม่ปิด)',
             'fn' => fn() => $this->q("SELECT username, nasipaddress, framedipaddress, callingstationid AS mac, acctstarttime,
                    ROUND(acctinputoctets/1048576,1) AS upload_mb, ROUND(acctoutputoctets/1048576,1) AS download_mb
                    FROM radacct WHERE acctstoptime IS NULL ORDER BY acctstarttime DESC")],
            ['name' => 'radius_find_user', 'write' => false, 'description' => 'ข้อมูลผู้ใช้: กลุ่ม, attribute (ไม่แสดงรหัสผ่าน)',
             'params' => $user,
             'fn' => fn($a) => [
                 'check' => $this->q("SELECT attribute, op, IF(attribute LIKE '%Password%','******',value) AS value FROM radcheck WHERE username=?", [$a['username']]),
                 'reply' => $this->q('SELECT attribute, op, value FROM radreply WHERE username=?', [$a['username']]),
                 'groups' => $this->q('SELECT groupname, priority FROM radusergroup WHERE username=?', [$a['username']]),
             ]],
            ['name' => 'radius_user_history', 'write' => false, 'description' => 'ประวัติการใช้งานล่าสุดของผู้ใช้',
             'params' => $user + ['limit' => ['integer', 'จำนวนรายการ (ค่าเริ่มต้น 20)', false]],
             'fn' => fn($a) => $this->q('SELECT acctstarttime, acctstoptime, acctsessiontime, framedipaddress, callingstationid AS mac, acctterminatecause
                    FROM radacct WHERE username=? ORDER BY radacctid DESC LIMIT ' . min(200, (int)($a['limit'] ?? 20)), [$a['username']])],
            ['name' => 'radius_failed_logins', 'write' => false, 'description' => 'การล็อกอินที่ถูกปฏิเสธล่าสุด (ตาราง radpostauth)',
             'params' => ['username' => ['string', 'กรองตามผู้ใช้ (ไม่บังคับ)', false]],
             'fn' => fn($a) => empty($a['username'])
                 ? $this->q("SELECT username, reply, authdate FROM radpostauth WHERE reply<>'Access-Accept' ORDER BY id DESC LIMIT 50")
                 : $this->q("SELECT username, reply, authdate FROM radpostauth WHERE username=? ORDER BY id DESC LIMIT 50", [$a['username']])],
            ['name' => 'radius_groups', 'write' => false, 'description' => 'กลุ่มทั้งหมดและ attribute ของกลุ่ม (เช่น จำกัดความเร็ว)',
             'fn' => fn() => $this->q('SELECT groupname, attribute, op, value FROM radgroupreply ORDER BY groupname')],
            ['name' => 'radius_add_user', 'write' => true, 'description' => 'เพิ่มผู้ใช้ใหม่และกำหนดกลุ่ม',
             'params' => $user + ['password' => ['string', 'รหัสผ่าน', true], 'group' => ['string', 'กลุ่ม (เช่น student, teacher)', true]],
             'fn' => function ($a) {
                 if (!preg_match('/^[A-Za-z0-9._@-]{3,64}$/', $a['username'])) throw new \InvalidArgumentException('ชื่อผู้ใช้ไม่ถูกต้อง');
                 if ($this->q('SELECT 1 FROM radcheck WHERE username=?', [$a['username']])) throw new \RuntimeException('มีผู้ใช้นี้แล้ว');
                 $pdo = Db::pdo($this->c); $pdo->beginTransaction();
                 $this->x("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Cleartext-Password', ':=', ?)", [$a['username'], $a['password']]);
                 $this->x('INSERT INTO radusergroup (username, groupname, priority) VALUES (?, ?, 1)', [$a['username'], $a['group']]);
                 $pdo->commit();
                 return "เพิ่ม {$a['username']} ในกลุ่ม {$a['group']} แล้ว";
             }],
            ['name' => 'radius_set_password', 'write' => true, 'description' => 'เปลี่ยนรหัสผ่านผู้ใช้',
             'params' => $user + ['password' => ['string', 'รหัสผ่านใหม่', true]],
             'fn' => fn($a) => $this->x("UPDATE radcheck SET value=? WHERE username=? AND attribute='Cleartext-Password'", [$a['password'], $a['username']])
                 ? 'เปลี่ยนรหัสผ่านแล้ว' : throw new \RuntimeException('ไม่พบผู้ใช้')],
            ['name' => 'radius_set_enabled', 'write' => true, 'description' => 'ระงับ (enabled=false) หรือเปิดใช้ผู้ใช้อีกครั้ง',
             'params' => $user + ['enabled' => ['boolean', 'true=เปิดใช้, false=ระงับ', true]],
             'fn' => function ($a) {
                 $this->x("DELETE FROM radcheck WHERE username=? AND attribute='Auth-Type' AND value='Reject'", [$a['username']]);
                 if (!$a['enabled']) $this->x("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Auth-Type', ':=', 'Reject')", [$a['username']]);
                 return $a['enabled'] ? 'เปิดใช้งานแล้ว' : 'ระงับแล้ว (มีผลกับการล็อกอินครั้งถัดไป)';
             }],
            ['name' => 'radius_delete_user', 'write' => true, 'description' => 'ลบผู้ใช้ (ประวัติใน radacct ยังเก็บไว้)',
             'params' => $user,
             'fn' => function ($a) {
                 $n = 0;
                 foreach (['radcheck', 'radreply', 'radusergroup'] as $t) $n += $this->x("DELETE FROM $t WHERE username=?", [$a['username']]);
                 return $n ? "ลบ {$a['username']} แล้ว" : throw new \RuntimeException('ไม่พบผู้ใช้');
             }],
        ], $this->extraTools(), (new \Mcp\GuestPass($this->c))->tools());
    }
}
