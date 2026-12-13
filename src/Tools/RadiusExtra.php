<?php
namespace Mcp\Tools;

use Mcp\Db;

/** tool เพิ่มเติมของ FreeRADIUS (schema มาตรฐาน rlm_sql) — ใช้ใน class Radius */
trait RadiusExtra
{
    private function userExists(string $u): void
    {
        if (!$this->q('SELECT 1 FROM radcheck WHERE username=? LIMIT 1', [$u]) && !$this->q('SELECT 1 FROM radusergroup WHERE username=? LIMIT 1', [$u])) throw new \InvalidArgumentException("ไม่พบผู้ใช้ $u");
    }

    /** ตั้ง/ลบ attribute ใน radcheck ของผู้ใช้ (value '' = ลบ) */
    private function setCheck(string $u, string $attr, string $value, string $op = ':='): string
    {
        $this->userExists($u);
        $this->x('DELETE FROM radcheck WHERE username=? AND attribute=?', [$u, $attr]);
        if ($value === '') return "ลบ $attr ของ $u แล้ว";
        $this->x('INSERT INTO radcheck (username, attribute, op, value) VALUES (?, ?, ?, ?)', [$u, $attr, $op, $value]);
        return "ตั้ง $attr ของ $u = $value แล้ว (มีผลกับการล็อกอินครั้งถัดไป)";
    }

    private function extraTools(): array
    {
        $user = ['username' => ['string', 'ชื่อผู้ใช้', true]];
        return [
            ['name' => 'radius_stats', 'write' => false, 'description' => 'ภาพรวม RADIUS: จำนวนผู้ใช้ทั้งหมด/ต่อกลุ่ม, ออนไลน์ตอนนี้, ล็อกอินสำเร็จ/ล้มเหลววันนี้, ผู้ใช้ที่ถูกระงับ',
             'fn' => fn() => [
                 'users' => (int)($this->q('SELECT COUNT(DISTINCT username) n FROM radcheck')[0]['n'] ?? 0),
                 'per_group' => $this->q('SELECT groupname, COUNT(*) users FROM radusergroup GROUP BY groupname ORDER BY users DESC'),
                 'online' => (int)($this->q('SELECT COUNT(*) n FROM radacct WHERE acctstoptime IS NULL')[0]['n'] ?? 0),
                 'auth_today' => $this->q("SELECT reply, COUNT(*) n FROM radpostauth WHERE authdate >= CURDATE() GROUP BY reply"),
                 'disabled' => (int)($this->q("SELECT COUNT(DISTINCT username) n FROM radcheck WHERE attribute='Auth-Type' AND value='Reject'")[0]['n'] ?? 0),
             ]],
            ['name' => 'radius_find_by_mac', 'write' => false, 'description' => 'หาว่า MAC นี้ล็อกอินด้วยบัญชีไหน (จากประวัติ radacct) — ใช้ไล่เครื่องที่มีปัญหา/ใช้บัญชีคนอื่น',
             'params' => ['mac' => ['string', 'MAC (รูปแบบใดก็ได้)', true], 'limit' => ['integer', 'จำนวนรายการ (ค่าเริ่มต้น 20)', false]],
             'fn' => function ($a) {
                 $h = strtolower(preg_replace('/[^0-9A-Fa-f]/', '', (string)$a['mac']) ?? '');
                 if (strlen($h) !== 12) throw new \InvalidArgumentException('MAC ไม่ถูกต้อง');
                 return $this->q("SELECT username, callingstationid AS mac, framedipaddress, nasipaddress, acctstarttime, acctstoptime FROM radacct
                     WHERE LOWER(REPLACE(REPLACE(REPLACE(callingstationid,':',''),'-',''),'.','')) = ? ORDER BY radacctid DESC LIMIT " . min(200, max(1, (int)($a['limit'] ?? 20))), [$h]);
             }],
            ['name' => 'radius_top_usage', 'write' => false, 'description' => 'ผู้ใช้ที่ใช้ปริมาณข้อมูล/เวลามากสุดในช่วง N วัน (หาเครื่องที่โหลดหนัก)',
             'params' => ['days' => ['integer', 'ย้อนหลังกี่วัน (ค่าเริ่มต้น 7)', false], 'limit' => ['integer', 'จำนวนผู้ใช้ (ค่าเริ่มต้น 20)', false]],
             'fn' => fn($a) => $this->q('SELECT username, COUNT(*) sessions, ROUND(SUM(acctinputoctets)/1073741824,2) upload_gb, ROUND(SUM(acctoutputoctets)/1073741824,2) download_gb,
                 ROUND(SUM(acctsessiontime)/3600,1) hours FROM radacct WHERE acctstarttime >= NOW() - INTERVAL ? DAY GROUP BY username ORDER BY SUM(acctinputoctets+acctoutputoctets) DESC LIMIT ' . min(200, max(1, (int)($a['limit'] ?? 20))),
                 [max(1, min(365, (int)($a['days'] ?? 7)))])],
            ['name' => 'radius_nas', 'write' => false, 'description' => 'อุปกรณ์ NAS/ไคลเอนต์ที่ส่งคำขอมายัง RADIUS (ตาราง nas) — ไม่แสดง secret',
             'fn' => function () { try { return $this->q('SELECT nasname, shortname, type, description FROM nas'); } catch (\PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1146) throw $e; return ['note' => 'ไม่มีตาราง nas (ใช้ clients.conf แทน)']; } }],
            ['name' => 'radius_set_group', 'write' => true, 'description' => 'ย้ายผู้ใช้ไปกลุ่มใหม่ (แทนกลุ่มเดิมทั้งหมด) — มีผลกับการล็อกอินครั้งถัดไป',
             'params' => $user + ['group' => ['string', 'ชื่อกลุ่ม (จาก radius_groups)', true]],
             'preview' => fn($a) => ['username' => $a['username'], 'groups_now' => array_column($this->q('SELECT groupname FROM radusergroup WHERE username=?', [$a['username']]), 'groupname'), 'new_group' => $a['group']],
             'fn' => function ($a) {
                 $this->userExists((string)$a['username']);
                 if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', (string)$a['group'])) throw new \InvalidArgumentException('ชื่อกลุ่มไม่ถูกต้อง');
                 $pdo = Db::pdo($this->c); $pdo->beginTransaction();
                 $this->x('DELETE FROM radusergroup WHERE username=?', [$a['username']]);
                 $this->x('INSERT INTO radusergroup (username, groupname, priority) VALUES (?, ?, 1)', [$a['username'], $a['group']]);
                 $pdo->commit();
                 return "ย้าย {$a['username']} ไปกลุ่ม {$a['group']} แล้ว";
             }],
            ['name' => 'radius_set_expiration', 'write' => true, 'description' => 'กำหนดวันหมดอายุบัญชี (attribute Expiration) — date ว่าง = ไม่หมดอายุ',
             'params' => $user + ['date' => ['string', 'วันที่ YYYY-MM-DD (ว่าง = ลบวันหมดอายุ)', false]],
             'fn' => function ($a) {
                 $d = trim((string)($a['date'] ?? ''));
                 if ($d !== '') { $t = \DateTime::createFromFormat('!Y-m-d', $d); if (!$t) throw new \InvalidArgumentException('date ต้องเป็น YYYY-MM-DD'); $d = $t->format('d M Y'); }
                 return $this->setCheck((string)$a['username'], 'Expiration', $d);
             }],
            ['name' => 'radius_set_simultaneous', 'write' => true, 'description' => 'จำกัดจำนวนเครื่องที่ล็อกอินพร้อมกันของบัญชี (Simultaneous-Use) — 0 = ไม่จำกัด',
             'params' => $user + ['max' => ['integer', 'จำนวนเครื่อง (0 = ไม่จำกัด)', true]],
             'fn' => fn($a) => $this->setCheck((string)$a['username'], 'Simultaneous-Use', (int)$a['max'] > 0 ? (string)min(50, (int)$a['max']) : ''),],
        ];
    }
}
