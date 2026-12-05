<?php
namespace Mcp\Tools;

use Mcp\{Config, Db};

/** tool ข้ามระบบ: ตรวจว่าทำไมผู้ใช้ต่อเน็ตไม่ได้ */
final class Diagnose
{
    public function __construct(private Config $c) {}

    public function tools(): array
    {
        return [[
            'name' => 'diagnose_user', 'write' => false,
            'description' => 'ตรวจปัญหาผู้ใช้ต่อเน็ตไม่ได้: บัญชี RADIUS, ล็อกอินล้มเหลว, session ปัจจุบัน และ DHCP lease บน pfSense',
            'params' => ['username' => ['string', 'ชื่อผู้ใช้', true]],
            'fn' => function ($a) {
                $out = [];
                $pdo = Db::pdo($this->c);
                $s = $pdo->prepare("SELECT attribute, value FROM radcheck WHERE username=?"); $s->execute([$a['username']]);
                $check = $s->fetchAll();
                $out['account_exists'] = (bool)$check;
                $out['disabled'] = (bool)array_filter($check, fn($r) => $r['attribute'] === 'Auth-Type' && $r['value'] === 'Reject');
                $s = $pdo->prepare("SELECT reply, authdate FROM radpostauth WHERE username=? ORDER BY id DESC LIMIT 5"); $s->execute([$a['username']]);
                $out['recent_auth'] = $s->fetchAll();
                $s = $pdo->prepare("SELECT framedipaddress, callingstationid AS mac, acctstarttime FROM radacct WHERE username=? AND acctstoptime IS NULL"); $s->execute([$a['username']]);
                $out['online_sessions'] = $sessions = $s->fetchAll();
                try {
                    $pf = new Pfsense($this->c);
                    $fn = array_column($pf->tools(), 'fn', 'name')['pf_dhcp_leases'];
                    $out['dhcp_leases'] = $sessions ? $fn(['search' => $sessions[0]['mac'] ?: $sessions[0]['framedipaddress']]) : 'ไม่มี session จึงไม่ได้ค้น';
                } catch (\Throwable $e) { $out['dhcp_leases'] = 'ตรวจ pfSense ไม่ได้: ' . $e->getMessage(); }
                return $out;
            },
        ]];
    }
}
