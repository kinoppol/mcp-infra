<?php
namespace Mcp\Tools;

/**
 * tool เพิ่มเติมของ pfSense (pfrest v2) — ใช้ใน class Pfsense
 * สถานะ: ยังไม่ได้ทดสอบกับเครื่องจริง — path อ้างอิงเอกสาร pfrest v2 อาจต่างตามเวอร์ชันแพ็กเกจ
 */
trait PfsenseExtra
{
    private function ruleById(string $h, int $id): array
    {
        foreach ((array)$this->get($h, '/firewall/rules') as $r) if ((int)($r['id'] ?? -1) === $id) return (array)$r;
        throw new \InvalidArgumentException("ไม่พบ rule id $id");
    }

    private static function ruleSummary(array $r): array
    {
        return array_filter(['id' => $r['id'] ?? null, 'type' => $r['type'] ?? null, 'interface' => $r['interface'] ?? null, 'protocol' => $r['protocol'] ?? null,
            'source' => $r['source'] ?? null, 'destination' => $r['destination'] ?? null, 'destination_port' => $r['destination_port'] ?? null,
            'descr' => $r['descr'] ?? null, 'disabled' => $r['disabled'] ?? false], fn($v) => $v !== null && $v !== '');
    }

    private function dnsOverride(string $h, string $fqdn): array
    {
        foreach ((array)$this->get($h, '/services/dns_resolver/host_overrides') as $o) {
            if (strcasecmp(($o['host'] ?? '') . '.' . ($o['domain'] ?? ''), $fqdn) === 0) return (array)$o;
        }
        throw new \InvalidArgumentException("ไม่พบ host override \"$fqdn\"");
    }

    private function staticMapping(string $h, string $iface, string $mac): array
    {
        $mac = strtolower(str_replace('-', ':', trim($mac)));
        foreach ((array)$this->get($h, '/services/dhcp_server/static_mappings') as $m) {
            if (strtolower((string)($m['mac'] ?? '')) === $mac && ($iface === '' || ($m['parent_id'] ?? '') === $iface)) return (array)$m;
        }
        throw new \InvalidArgumentException("ไม่พบ static mapping ของ $mac");
    }

    private function extraTools(array $one, array $all): array
    {
        $search = ['search' => ['string', 'คำค้น (ไม่ใส่ = ทั้งหมด)', false]];
        $list = fn(string $path, ?callable $map = null) => fn($a) => $this->each($a, $path, fn($rows) => NetHosts::filter($map ? array_map($map, $rows) : $rows, (string)($a['search'] ?? '')));
        $noSecret = function (array $r) use (&$noSecret): array {
            foreach ($r as $k => $v) {
                if (preg_match('/pass|secret|hash|prv|private|key$|psk|tls$/i', (string)$k)) { $r[$k] = '******'; continue; }
                if (is_array($v)) $r[$k] = $noSecret($v);
            }
            return $r;
        };
        return [
            // ---------------------------------------------------------------- อ่าน
            ['name' => 'pf_dns_overrides', 'write' => false, 'description' => 'DNS Resolver host override ของ pfSense (ชื่อภายใน → IP)',
             'params' => $all + $search, 'fn' => $list('/services/dns_resolver/host_overrides', fn($r) => ['fqdn' => ($r['host'] ?? '') . '.' . ($r['domain'] ?? '')] + array_diff_key((array)$r, ['host' => 1]))],
            ['name' => 'pf_nat_outbound', 'write' => false, 'description' => 'NAT outbound (โหมดและ mapping) และ 1:1 NAT ของ pfSense',
             'params' => $one, 'fn' => function ($a) {
                 $h = $this->pick($a); $o = ['host' => $h];
                 foreach (['mode' => '/firewall/nat/outbound/mode', 'mappings' => '/firewall/nat/outbound/mappings', 'one_to_one' => '/firewall/nat/one_to_one/mappings'] as $k => $p) {
                     try { $o[$k] = $this->get($h, $p); } catch (\Throwable $e) { $o[$k] = 'อ่านไม่ได้: ' . mb_substr($e->getMessage(), 0, 100); }
                 }
                 return $o;
             }],
            ['name' => 'pf_virtual_ips', 'write' => false, 'description' => 'Virtual IP (CARP/IP alias) และสถานะ CARP (master/backup) ของ pfSense',
             'params' => $one, 'fn' => function ($a) {
                 $h = $this->pick($a); $o = ['host' => $h];
                 foreach (['virtual_ips' => '/firewall/virtual_ips', 'carp' => '/status/carp'] as $k => $p) {
                     try { $o[$k] = $this->get($h, $p); } catch (\Throwable $e) { $o[$k] = 'อ่านไม่ได้: ' . mb_substr($e->getMessage(), 0, 100); }
                 }
                 return $o;
             }],
            ['name' => 'pf_dhcp_servers', 'write' => false, 'description' => 'ค่า DHCP server ของแต่ละ interface ใน pfSense: ช่วง IP, DNS, gateway, lease time',
             'params' => $all, 'fn' => $list('/services/dhcp_servers', fn($r) => array_diff_key((array)$r, ['staticmap' => 1]))],
            ['name' => 'pf_users', 'write' => false, 'description' => 'บัญชีผู้ใช้ของ pfSense (ชื่อ, กลุ่ม, สิทธิ์, ปิดใช้งาน) — ไม่แสดงรหัสผ่าน · ตรวจบัญชีที่ไม่ควรมี',
             'params' => $all, 'fn' => $list('/users', fn($r) => $noSecret((array)$r))],
            ['name' => 'pf_certificates', 'write' => false, 'description' => 'ใบรับรอง (certificate) บน pfSense พร้อมวันหมดอายุ และเหลืออีกกี่วัน — หาใบที่ใกล้หมดอายุ (web GUI, OpenVPN)',
             'params' => $all, 'fn' => $list('/system/certificates', function ($r) {
                 $o = ['descr' => $r['descr'] ?? '', 'refid' => $r['refid'] ?? '', 'type' => $r['type'] ?? ''];
                 $pem = (string)($r['crt'] ?? '');
                 if ($pem !== '' && !str_contains($pem, 'BEGIN')) $pem = base64_decode($pem) ?: $pem;
                 if ($pem !== '' && ($x = @openssl_x509_parse($pem))) {
                     $o += ['subject' => $x['subject']['CN'] ?? '', 'issuer' => $x['issuer']['CN'] ?? '', 'valid_to' => date('Y-m-d', $x['validTo_time_t']),
                         'days_left' => (int)floor(($x['validTo_time_t'] - time()) / 86400)];
                 }
                 return $o;
             })],
            ['name' => 'pf_packages', 'write' => false, 'description' => 'แพ็กเกจที่ติดตั้งบน pfSense และเวอร์ชัน (มีอัปเดตไหม)',
             'params' => $all, 'fn' => $list('/system/packages')],
            ['name' => 'pf_vpn_config', 'write' => false, 'description' => 'ค่า VPN ที่ตั้งไว้บน pfSense: OpenVPN server/client, IPsec phase 1, WireGuard tunnel (ไม่แสดง key/รหัสผ่าน) — ดูสถานะการต่อด้วย pf_vpn_status',
             'params' => $one, 'fn' => function ($a) use ($noSecret) {
                 $h = $this->pick($a); $o = ['host' => $h];
                 foreach (['openvpn_servers' => '/vpn/openvpn/servers', 'openvpn_clients' => '/vpn/openvpn/clients', 'ipsec_phase1' => '/vpn/ipsec/phase1s', 'wireguard_tunnels' => '/vpn/wireguard/tunnels'] as $k => $p) {
                     try { $o[$k] = $noSecret((array)$this->get($h, $p)); } catch (\Throwable $e) { $o[$k] = 'ไม่มี/อ่านไม่ได้: ' . mb_substr($e->getMessage(), 0, 100); }
                 }
                 return $o;
             }],
            ['name' => 'pf_dhcp_logs', 'write' => false, 'description' => 'log ของ DHCP server บน pfSense (ค้นด้วย MAC/IP ได้ — ดูว่าเครื่องขอ IP สำเร็จไหม)',
             'params' => $one + ['limit' => ['integer', 'จำนวนบรรทัด (ค่าเริ่มต้น 100)', false]] + $search,
             'fn' => fn($a) => NetHosts::filter((array)$this->get($this->pick($a), '/status/logs/dhcp?limit=' . min(1000, max(1, (int)($a['limit'] ?? 100)))), (string)($a['search'] ?? ''))],

            // ---------------------------------------------------------------- แก้ไข
            ['name' => 'pf_firewall_rule_toggle', 'write' => true, 'description' => 'เปิด/ปิด firewall rule ของ pfSense ตาม id (จาก pf_firewall_rules) แล้ว apply — ไม่ลบ rule ย้อนกลับได้',
             'params' => $one + ['id' => ['integer', 'id ของ rule', true], 'disabled' => ['boolean', 'true = ปิด rule, false = เปิด', true]],
             'preview' => function ($a) { $h = $this->pick($a); return ['host' => $h, 'rule' => self::ruleSummary($this->ruleById($h, (int)$a['id'])), 'set_disabled' => (bool)$a['disabled']]; },
             'fn' => function ($a) {
                 $h = $this->pick($a); $r = $this->ruleById($h, (int)$a['id']);
                 $this->api($h)->request('PATCH', '/firewall/rule', ['id' => (int)$a['id'], 'disabled' => (bool)$a['disabled']]);
                 $this->api($h)->request('POST', '/firewall/apply');
                 return ['host' => $h, 'rule' => self::ruleSummary($r), 'disabled' => (bool)$a['disabled']];
             }],
            ['name' => 'pf_alias_create', 'write' => true, 'description' => 'สร้าง firewall alias ใหม่บน pfSense (ชนิด host/network/port) — ใช้คู่กับ rule ที่อ้าง alias เพื่อ block/allow เป็นกลุ่ม',
             'params' => $one + ['name' => ['string', 'ชื่อ alias (A-Z a-z 0-9 _)', true], 'type' => ['string', 'host, network หรือ port (ค่าเริ่มต้น host)', false],
                 'addresses' => ['string', 'รายการคั่นด้วย , (ว่างได้)', false], 'descr' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) {
                 $h = $this->pick($a);
                 $name = (string)$a['name'];
                 if (!preg_match('/^[A-Za-z0-9_]{1,31}$/', $name)) throw new \InvalidArgumentException('ชื่อ alias ใช้ A-Z a-z 0-9 _ ไม่เกิน 31 ตัว');
                 $type = in_array($a['type'] ?? 'host', ['host', 'network', 'port'], true) ? ($a['type'] ?? 'host') : throw new \InvalidArgumentException('type: host, network, port');
                 $addr = array_values(array_filter(array_map('trim', explode(',', (string)($a['addresses'] ?? '')))));
                 if ($type !== 'port') foreach ($addr as $x) self::ipOrNet($x);
                 $r = $this->api($h)->request('POST', '/firewall/alias', ['name' => $name, 'type' => $type, 'address' => $addr, 'detail' => array_fill(0, count($addr), 'Added by MCP'), 'descr' => (string)($a['descr'] ?? 'Created by MCP')]);
                 $this->api($h)->request('POST', '/firewall/apply');
                 return ['host' => $h, 'created' => $name, 'result' => $r['data'] ?? $r];
             }],
            ['name' => 'pf_dhcp_remove_static_mapping', 'write' => true, 'description' => 'ลบ DHCP static mapping (เลิก fix IP) ของ MAC บน pfSense',
             'params' => $one + ['mac' => ['string', 'MAC', true], 'interface' => ['string', 'interface เช่น lan (ไม่บังคับ)', false]],
             'preview' => function ($a) { $h = $this->pick($a); return ['host' => $h, 'mapping' => $this->staticMapping($h, (string)($a['interface'] ?? ''), (string)$a['mac'])]; },
             'fn' => function ($a) {
                 $h = $this->pick($a); $m = $this->staticMapping($h, (string)($a['interface'] ?? ''), (string)$a['mac']);
                 $this->api($h)->request('DELETE', '/services/dhcp_server/static_mapping?parent_id=' . rawurlencode((string)$m['parent_id']) . '&id=' . (int)$m['id']);
                 return ['host' => $h, 'removed' => ($m['ipaddr'] ?? '') . ' / ' . ($m['mac'] ?? '')];
             }],
            ['name' => 'pf_dns_override_add', 'write' => true, 'description' => 'เพิ่ม DNS host override บน pfSense (เช่น nas.school.local → 10.0.0.5) แล้ว apply DNS Resolver',
             'params' => $one + ['host' => ['string', 'ชื่อเครื่อง เช่น nas', true], 'domain' => ['string', 'โดเมน เช่น school.local', true], 'ip' => ['string', 'IP', true], 'descr' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) {
                 $h = $this->pick($a);
                 if (!preg_match('/^[A-Za-z0-9\-]{1,63}$/', (string)$a['host']) || !preg_match('/^[A-Za-z0-9.\-]{1,253}$/', (string)$a['domain'])) throw new \InvalidArgumentException('host/domain ไม่ถูกต้อง');
                 if (!filter_var($a['ip'], FILTER_VALIDATE_IP)) throw new \InvalidArgumentException('IP ไม่ถูกต้อง');
                 try { $this->dnsOverride($h, $a['host'] . '.' . $a['domain']); throw new \RuntimeException('มีชื่อนี้อยู่แล้ว'); } catch (\InvalidArgumentException) {}
                 $this->api($h)->request('POST', '/services/dns_resolver/host_override', ['host' => $a['host'], 'domain' => $a['domain'], 'ip' => [$a['ip']], 'descr' => (string)($a['descr'] ?? 'Added by MCP')]);
                 $this->api($h)->request('POST', '/services/dns_resolver/apply');
                 return ['host' => $h, 'added' => "{$a['host']}.{$a['domain']} → {$a['ip']}"];
             }],
            ['name' => 'pf_dns_override_remove', 'write' => true, 'description' => 'ลบ DNS host override บน pfSense ตามชื่อเต็ม แล้ว apply',
             'params' => $one + ['fqdn' => ['string', 'ชื่อเต็ม เช่น nas.school.local', true]],
             'preview' => function ($a) { $h = $this->pick($a); return ['host' => $h, 'override' => $this->dnsOverride($h, (string)$a['fqdn'])]; },
             'fn' => function ($a) {
                 $h = $this->pick($a); $o = $this->dnsOverride($h, (string)$a['fqdn']);
                 $this->api($h)->request('DELETE', '/services/dns_resolver/host_override?id=' . (int)$o['id']);
                 $this->api($h)->request('POST', '/services/dns_resolver/apply');
                 return ['host' => $h, 'removed' => $a['fqdn']];
             }],
            ['name' => 'pf_reboot', 'write' => true, 'description' => 'รีบูต pfSense — อินเทอร์เน็ต/ทุกเครือข่ายที่ผ่าน firewall นี้หลุด 2–5 นาที (VPN ทั้งหมดหลุด) · แจ้งผลกระทบให้ผู้ใช้ก่อนเสมอ',
             'params' => $one,
             'preview' => function ($a) { $h = $this->pick($a); $s = (array)$this->get($h, '/status/system'); return ['host' => $h, 'uptime' => $s['uptime'] ?? '?', 'impact' => 'ทุกเครือข่ายที่ผ่าน firewall นี้หลุด 2–5 นาที']; },
             'fn' => function ($a) {
                 $h = $this->pick($a);
                 try { $this->api($h)->request('POST', '/diagnostics/reboot'); } catch (\RuntimeException $e) { if (!preg_match('/timed out|Empty reply|reset|connection/i', $e->getMessage())) throw $e; }
                 return ['host' => $h, 'rebooting' => true, 'next' => 'รอ 3–5 นาทีแล้วตรวจด้วย pf_system_status'];
             }],
        ];
    }
}
