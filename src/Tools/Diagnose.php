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
            'description' => 'ตรวจปัญหาผู้ใช้ต่อเน็ตไม่ได้: บัญชี RADIUS, ล็อกอินล้มเหลว, session ปัจจุบัน, DHCP lease บน pfSense และ AP ที่ต่อ (Omada/UniFi ถ้าตั้งค่าไว้)',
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
                if ($sessions && $this->hasWifi()) $out['wifi'] = $this->wifiFind((string)($sessions[0]['mac'] ?: $sessions[0]['framedipaddress']));
                return $out;
            },
        ], [
            'name' => 'wifi_find_client', 'write' => false,
            'description' => 'หาเครื่องด้วย MAC/IP/ชื่อ ในทุก WiFi controller (TP-Link Omada + UniFi) — บอกว่าต่ออยู่ที่ไหน สัญญาณเป็นอย่างไร',
            'params' => ['query' => ['string', 'MAC / IP / ชื่อเครื่อง', true]],
            'fn' => fn($a) => $this->wifiFind((string)$a['query']),
        ]];
    }

    private function hasWifi(): bool
    {
        return Omada::hosts($this->c) || Unifi::hosts($this->c);
    }

    private function wifiFind(string $q): array
    {
        $out = [];
        foreach (['omada' => [Omada::class, 'omada_client_find'], 'unifi' => [Unifi::class, 'unifi_client_find']] as $k => [$cls, $tool]) {
            if (!$cls::hosts($this->c)) continue;
            try { $out[$k] = array_column((new $cls($this->c))->tools(), 'fn', 'name')[$tool](['query' => $q]); }
            catch (\Throwable $e) { $out[$k] = 'ค้นไม่ได้: ' . $e->getMessage(); }
        }
        return $out ?: ['note' => 'ยังไม่ได้ตั้งค่า Omada หรือ UniFi'];
    }
}
