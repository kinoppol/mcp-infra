<?php
namespace Mcp\Tools;

use Mcp\{Config, HttpClient};

/**
 * pfSense REST API v2 (แพ็กเกจ pfrest) — รองรับหลายเครื่อง
 * config: 'PFSENSE_HOSTS' => ['fw1' => ['url' => 'https://…', 'api_key' => '…', 'verify_ssl' => false], ...]
 * ยังรองรับค่าเดิม PFSENSE_URL / PFSENSE_API_KEY (ใช้ชื่อเครื่อง "default")
 */
final class Pfsense
{
    use PfsenseExtra;
    use PfsensePortal;

    /** @var array<string, HttpClient> */
    private array $http = [];
    private array $hosts;

    public function __construct(private Config $c)
    {
        $this->hosts = self::hosts($c);
    }

    public static function hosts(Config $c): array
    {
        $out = [];
        foreach ((array)$c->get('PFSENSE_HOSTS', []) as $name => $h) {
            if (!is_array($h) || empty($h['url'])) continue;
            $out[(string)$name] = ['url' => rtrim((string)$h['url'], '/'), 'api_key' => (string)($h['api_key'] ?? ''), 'verify_ssl' => (bool)($h['verify_ssl'] ?? false)];
        }
        $url = (string)$c->get('PFSENSE_URL', '');
        if ($url !== '' && (string)$c->get('PFSENSE_API_KEY', '') !== '' && !isset($out['default'])) {
            $out = ['default' => ['url' => rtrim($url, '/'), 'api_key' => (string)$c->get('PFSENSE_API_KEY'), 'verify_ssl' => (bool)$c->get('PFSENSE_VERIFY_SSL', false)]] + $out;
        }
        return $out;
    }

    public static function client(array $h): HttpClient
    {
        return new HttpClient($h['url'] . '/api/v2', ['X-API-Key: ' . $h['api_key'], 'Accept: application/json'], $h['verify_ssl']);
    }

    /** ใช้กับปุ่มทดสอบในหน้า admin */
    public static function test(array $h): string
    {
        $s = (array)(self::client($h)->request('GET', '/status/system')['data'] ?? []);
        $ver = $s['platform'] ?? '';
        $parts = ['API ✔'];
        if (isset($s['cpu_usage'])) $parts[] = 'CPU ' . $s['cpu_usage'] . '%';
        if (isset($s['mem_usage'])) $parts[] = 'RAM ' . $s['mem_usage'] . '%';
        if (isset($s['uptime'])) $parts[] = 'uptime ' . $s['uptime'];
        if ($ver !== '') $parts[] = $ver;
        return implode(' · ', $parts);
    }

    private function pick(array $a): string { return NetHosts::pick($this->hosts, $a, 'host', 'pfSense'); }
    private function api(string $h): HttpClient { return $this->http[$h] ??= self::client($this->hosts[$h]); }
    private function get(string $h, string $p): mixed { return $this->api($h)->request('GET', $p)['data'] ?? null; }

    /** อ่านจากเครื่องเดียว (ระบุ host) หรือทุกเครื่อง */
    private function each(array $a, string $path, ?callable $map = null): array
    {
        return NetHosts::each(NetHosts::targets($this->hosts, $a, 'host', 'pfSense'), 'host', function ($h) use ($path, $map) {
            $d = $this->get($h, $path);
            $rows = is_array($d) && array_is_list($d) ? $d : [$d];
            return $map ? $map($rows) : $rows;
        });
    }

    /** ข้อมูลผังเครือข่ายของ pfSense หนึ่งตัว: interface + ความเร็ว (วัด 2 ครั้งห่าง 1 วินาที), MAC ใน ARP, สถานะ gateway */
    public function topology(string $h): array
    {
        $sample = fn() => array_column(array_map(fn($i) => ['k' => (string)($i['name'] ?? ''), 'v' => $i], (array)$this->get($h, '/status/interfaces')), 'v', 'k');
        $a = $sample(); $t0 = microtime(true);
        usleep(1000000);
        $b = $sample(); $dt = max(.5, microtime(true) - $t0);
        $ifaces = [];
        foreach ($b as $k => $i) {
            if (($i['status'] ?? '') !== 'up') continue;   // ฟิลด์ enable ของ API คืน false แม้ interface ใช้งานอยู่ — ดู status แทน
            $p = $a[$k] ?? $i;
            $ifaces[] = ['name' => (string)(($i['descr'] ?? '') ?: $k), 'id' => $k, 'ip' => (string)($i['ipaddr'] ?? ''), 'media' => (string)($i['media'] ?? ''),
                'rx_bps' => (int)max(0, (($i['inbytes'] ?? 0) - ($p['inbytes'] ?? 0)) * 8 / $dt), 'tx_bps' => (int)max(0, (($i['outbytes'] ?? 0) - ($p['outbytes'] ?? 0)) * 8 / $dt),
                'gateway' => (string)($i['gateway'] ?? '')];
        }
        $seen = [];
        try { foreach ((array)$this->get($h, '/diagnostics/arp_table') as $x) if (!empty($x['mac_address'])) $seen[] = strtolower((string)$x['mac_address']); } catch (\Throwable) {}
        $gw = [];
        try { foreach ((array)$this->get($h, '/status/gateways') as $g) $gw[] = ['name' => (string)($g['name'] ?? ''), 'status' => (string)($g['status'] ?? ''), 'delay' => (string)($g['delay'] ?? ''), 'loss' => (string)($g['loss'] ?? '')]; } catch (\Throwable) {}
        return ['macs' => array_values(array_unique(array_filter(array_map(fn($i) => strtolower((string)($i['macaddr'] ?? '')), $b)))),
            'seen' => array_values(array_unique($seen)), 'hosts' => count(array_unique($seen)), 'ifaces' => $ifaces, 'gateways' => $gw];
    }

    public function tools(): array
    {
        $names = NetHosts::names($this->hosts);
        $one = ['host' => ['string', "ชื่อเครื่อง pfSense: $names (มีเครื่องเดียวไม่ต้องระบุ)", false]];
        $all = ['host' => ['string', "ชื่อเครื่อง pfSense: $names (ไม่ระบุ = ทุกเครื่อง)", false]];
        return array_merge([
            ['name' => 'pf_hosts', 'write' => false, 'description' => 'รายชื่อเครื่อง pfSense ที่ตั้งค่าไว้ (ใช้เป็นค่า host ของ tool pf_* อื่น)',
             'fn' => fn() => array_map(fn($n, $h) => ['host' => $n, 'url' => $h['url']], array_keys($this->hosts), $this->hosts)],
            ['name' => 'pf_system_status', 'write' => false, 'description' => 'สถานะระบบ pfSense (CPU, RAM, uptime, เวอร์ชัน) — ไม่ระบุ host = ทุกเครื่อง',
             'params' => $all, 'fn' => fn($a) => $this->each($a, '/status/system')],
            ['name' => 'pf_interfaces', 'write' => false, 'description' => 'สถานะ interface ทั้งหมด (WAN/LAN/VLAN)',
             'params' => $all, 'fn' => fn($a) => $this->each($a, '/status/interfaces')],
            ['name' => 'pf_gateways', 'write' => false, 'description' => 'สถานะ gateway / ความหน่วง / packet loss',
             'params' => $all, 'fn' => fn($a) => $this->each($a, '/status/gateways')],
            ['name' => 'pf_firewall_rules', 'write' => false, 'description' => 'รายการ firewall rules ของเครื่องหนึ่ง',
             'params' => $one, 'fn' => fn($a) => $this->get($this->pick($a), '/firewall/rules')],
            ['name' => 'pf_dhcp_leases', 'write' => false, 'description' => 'เครื่องที่ได้ IP จาก DHCP (ค้นหาด้วย IP/MAC/ชื่อได้) — ไม่ระบุ host = ค้นทุกเครื่อง',
             'params' => $all + ['search' => ['string', 'คำค้น (ไม่ใส่ = ทั้งหมด)', false]],
             'fn' => fn($a) => $this->each($a, '/status/dhcp_server/leases', fn($rows) => NetHosts::filter($rows, (string)($a['search'] ?? '')))],
            ['name' => 'pf_firewall_logs', 'write' => false, 'description' => 'log firewall ล่าสุดของเครื่องหนึ่ง',
             'params' => $one + ['limit' => ['integer', 'จำนวนบรรทัด (ค่าเริ่มต้น 50)', false]],
             'fn' => fn($a) => $this->get($this->pick($a), '/status/logs/firewall?limit=' . min(500, max(1, (int)($a['limit'] ?? 50))))],
            ['name' => 'pf_add_block_rule', 'write' => true, 'description' => 'เพิ่ม rule block IP ต้นทางบน interface ที่กำหนด แล้ว apply (มีผลทันทีกับเครื่องที่ระบุ)',
             'params' => $one + ['interface' => ['string', 'เช่น lan, wan, opt1', true], 'source' => ['string', 'IP หรือ subnet ที่จะ block', true],
                          'descr' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) {
                 $h = $this->pick($a);
                 if (!filter_var(explode('/', $a['source'])[0], FILTER_VALIDATE_IP)) throw new \InvalidArgumentException('source ไม่ใช่ IP');
                 $r = $this->api($h)->request('POST', '/firewall/rule', [
                     'type' => 'block', 'interface' => [$a['interface']], 'ipprotocol' => 'inet', 'protocol' => null,
                     'source' => $a['source'], 'destination' => 'any', 'descr' => $a['descr'] ?? 'Blocked by MCP',
                 ]);
                 $this->api($h)->request('POST', '/firewall/apply');
                 return ['host' => $h, 'result' => $r['data'] ?? $r];
             }],
        ], $this->moreTools($one, $all), $this->extraTools($one, $all), $this->portalTools($one));
    }

    /** หา alias ตามชื่อ */
    private function alias(string $h, string $name): array
    {
        foreach ((array)$this->get($h, '/firewall/aliases') as $al) if (strcasecmp((string)($al['name'] ?? ''), $name) === 0) return (array)$al;
        throw new \InvalidArgumentException("ไม่พบ alias \"$name\"");
    }

    private static function ipOrNet(string $v): string
    {
        $v = trim($v);
        [$ip, $bits] = array_pad(explode('/', $v, 2), 2, null);
        if (!filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (!ctype_digit($bits) || (int)$bits > 128))) throw new \InvalidArgumentException("ไม่ใช่ IP/subnet: $v");
        return $v;
    }

    /** tool เพิ่มเติม (pfrest v2 — ยังไม่ได้ทดสอบกับเครื่องจริง: path อาจต่างตามเวอร์ชันแพ็กเกจ) */
    private function moreTools(array $one, array $all): array
    {
        $search = ['search' => ['string', 'คำค้น (ไม่ใส่ = ทั้งหมด)', false]];
        $list = fn(string $path) => fn($a) => $this->each($a, $path, fn($rows) => NetHosts::filter($rows, (string)($a['search'] ?? '')));
        return [
            ['name' => 'pf_system_version', 'write' => false, 'description' => 'เวอร์ชัน pfSense / แพ็กเกจ REST API และมีอัปเดตหรือไม่',
             'params' => $all, 'fn' => fn($a) => $this->each($a, '/system/version')],
            ['name' => 'pf_services', 'write' => false, 'description' => 'service บน pfSense และสถานะ (unbound, dhcpd, openvpn ฯลฯ)',
             'params' => $all + $search, 'fn' => $list('/status/services')],
            ['name' => 'pf_states', 'write' => false, 'description' => 'การเชื่อมต่อที่เปิดอยู่ (state table) — ค้นด้วย IP เพื่อดูว่าเครื่องนี้คุยกับใคร',
             'params' => $one + ['search' => ['string', 'IP หรือพอร์ต (แนะนำให้ใส่ ไม่งั้นข้อมูลเยอะมาก)', false], 'limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 200)', false]],
             'fn' => function ($a) {
                 $h = $this->pick($a);
                 $rows = NetHosts::filter((array)$this->get($h, '/firewall/states?limit=' . min(10000, max(1, (int)($a['limit'] ?? 200)) * 10)), (string)($a['search'] ?? ''));
                 return array_slice($rows, 0, min(1000, max(1, (int)($a['limit'] ?? 200))));
             }],
            ['name' => 'pf_aliases', 'write' => false, 'description' => 'firewall alias (กลุ่ม IP/พอร์ต/URL)',
             'params' => $all + $search, 'fn' => $list('/firewall/aliases')],
            ['name' => 'pf_nat_port_forwards', 'write' => false, 'description' => 'NAT port forward ที่เปิดอยู่ (ตรวจบริการที่เปิดสู่อินเทอร์เน็ต)',
             'params' => $all + $search, 'fn' => $list('/firewall/nat/port_forwards')],
            ['name' => 'pf_dhcp_static_mappings', 'write' => false, 'description' => 'IP ที่ fix ตาม MAC ใน DHCP server',
             'params' => $all + $search, 'fn' => $list('/services/dhcp_server/static_mappings')],
            ['name' => 'pf_arp_table', 'write' => false, 'description' => 'ARP table (IP ↔ MAC ↔ interface)',
             'params' => $all + $search, 'fn' => $list('/diagnostics/arp_table')],
            ['name' => 'pf_routes', 'write' => false, 'description' => 'static route ที่ตั้งไว้',
             'params' => $all, 'fn' => fn($a) => $this->each($a, '/routing/static_routes')],
            ['name' => 'pf_vpn_status', 'write' => false, 'description' => 'สถานะ VPN: OpenVPN (server/client), IPsec SA, WireGuard peer — ใครต่ออยู่',
             'params' => $one, 'fn' => function ($a) {
                 $h = $this->pick($a); $out = ['host' => $h];
                 foreach (['openvpn_servers' => '/status/openvpn/servers', 'openvpn_clients' => '/status/openvpn/clients', 'ipsec_sas' => '/status/ipsec/sas', 'wireguard_peers' => '/vpn/wireguard/peers'] as $k => $p) {
                     try { $out[$k] = $this->get($h, $p); } catch (\Throwable $e) { $out[$k] = 'ไม่มี/อ่านไม่ได้: ' . mb_substr($e->getMessage(), 0, 120); }
                 }
                 return $out;
             }],
            ['name' => 'pf_system_logs', 'write' => false, 'description' => 'system log ล่าสุด (ค้นข้อความได้)',
             'params' => $one + ['limit' => ['integer', 'จำนวนบรรทัด (ค่าเริ่มต้น 100)', false]] + $search,
             'fn' => fn($a) => NetHosts::filter((array)$this->get($this->pick($a), '/status/logs/system?limit=' . min(1000, max(1, (int)($a['limit'] ?? 100)))), (string)($a['search'] ?? ''))],

            ['name' => 'pf_alias_add_ip', 'write' => true, 'description' => 'เพิ่ม IP/subnet เข้า alias (เช่น alias ที่ใช้ block) แล้ว apply — ปลอดภัยกว่าสร้าง rule ใหม่ทุกครั้ง',
             'params' => $one + ['alias' => ['string', 'ชื่อ alias', true], 'address' => ['string', 'IP หรือ subnet', true], 'descr' => ['string', 'คำอธิบายของรายการ', false]],
             'fn' => function ($a) {
                 $h = $this->pick($a); $al = $this->alias($h, (string)$a['alias']); $ip = self::ipOrNet((string)$a['address']);
                 $addr = (array)($al['address'] ?? []); $det = (array)($al['detail'] ?? []);
                 if (in_array($ip, $addr, true)) return ['host' => $h, 'alias' => $al['name'], 'result' => 'มีอยู่แล้ว'];
                 $addr[] = $ip; $det[] = (string)($a['descr'] ?? 'Added by MCP');
                 $this->api($h)->request('PATCH', '/firewall/alias', ['id' => $al['id'], 'address' => $addr, 'detail' => $det]);
                 $this->api($h)->request('POST', '/firewall/apply');
                 return ['host' => $h, 'alias' => $al['name'], 'count' => count($addr)];
             }],
            ['name' => 'pf_alias_remove_ip', 'write' => true, 'description' => 'ลบ IP/subnet ออกจาก alias แล้ว apply',
             'params' => $one + ['alias' => ['string', 'ชื่อ alias', true], 'address' => ['string', 'IP หรือ subnet', true]],
             'fn' => function ($a) {
                 $h = $this->pick($a); $al = $this->alias($h, (string)$a['alias']); $ip = self::ipOrNet((string)$a['address']);
                 $addr = array_values((array)($al['address'] ?? [])); $det = array_values((array)($al['detail'] ?? []));
                 $i = array_search($ip, $addr, true);
                 if ($i === false) return ['host' => $h, 'alias' => $al['name'], 'result' => 'ไม่มีรายการนี้'];
                 array_splice($addr, $i, 1); if (isset($det[$i])) array_splice($det, $i, 1);
                 $this->api($h)->request('PATCH', '/firewall/alias', ['id' => $al['id'], 'address' => $addr, 'detail' => $det]);
                 $this->api($h)->request('POST', '/firewall/apply');
                 return ['host' => $h, 'alias' => $al['name'], 'count' => count($addr)];
             }],
            ['name' => 'pf_remove_rule', 'write' => true, 'description' => 'ลบ firewall rule ที่ระบบนี้สร้าง (เฉพาะ rule ที่คำอธิบายขึ้นต้นด้วย "Blocked by MCP") แล้ว apply',
             'params' => $one + ['id' => ['integer', 'id ของ rule (จาก pf_firewall_rules)', true]],
             'fn' => function ($a) {
                 $h = $this->pick($a);
                 $rule = null;
                 foreach ((array)$this->get($h, '/firewall/rules') as $r) if ((int)($r['id'] ?? -1) === (int)$a['id']) $rule = $r;
                 if (!$rule) throw new \InvalidArgumentException('ไม่พบ rule id ' . (int)$a['id']);
                 if (!str_starts_with((string)($rule['descr'] ?? ''), 'Blocked by MCP')) throw new \InvalidArgumentException('ลบได้เฉพาะ rule ที่ระบบนี้สร้าง (descr ขึ้นต้นด้วย "Blocked by MCP")');
                 $this->api($h)->request('DELETE', '/firewall/rule?id=' . (int)$a['id']);
                 $this->api($h)->request('POST', '/firewall/apply');
                 return ['host' => $h, 'deleted' => $rule['descr']];
             }],
            ['name' => 'pf_service_restart', 'write' => true, 'description' => 'สั่ง start/stop/restart service บน pfSense (เช่น unbound, dhcpd) — บริการนั้นจะสะดุดสักครู่',
             'params' => $one + ['service' => ['string', 'ชื่อ service (จาก pf_services)', true], 'action' => ['string', 'restart | start | stop (ค่าเริ่มต้น restart)', false],
                 'id' => ['integer', 'id จาก pf_services — ใส่เฉพาะเมื่อมี service ชื่อซ้ำกัน (เช่น captive portal หลาย zone)', false]],
             'fn' => function ($a) {
                 $act = in_array($a['action'] ?? 'restart', ['restart', 'start', 'stop'], true) ? ($a['action'] ?? 'restart') : 'restart';
                 if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', (string)$a['service'])) throw new \InvalidArgumentException('ชื่อ service ไม่ถูกต้อง');
                 $h = $this->pick($a);
                 // pfrest v2 ต้องการ id (ลำดับในรายการ) ซึ่งเปลี่ยนได้เมื่อเพิ่ม/ลบ service — หาใหม่จากชื่อทุกครั้ง
                 $m = array_values(array_filter((array)$this->get($h, '/status/services'), fn($s) => ($s['name'] ?? '') === $a['service'] && (!isset($a['id']) || (int)$s['id'] === (int)$a['id'])));
                 if (!$m) throw new \InvalidArgumentException("ไม่พบ service {$a['service']}" . (isset($a['id']) ? " id {$a['id']}" : '') . " บน $h — ดูชื่อจาก pf_services");
                 if (count($m) > 1) throw new \InvalidArgumentException("มี service ชื่อ {$a['service']} หลายตัว ระบุ id ด้วย: " . implode(', ', array_map(fn($s) => "{$s['id']} = " . ($s['description'] ?? ''), $m)));
                 return ['host' => $h, 'result' => $this->api($h)->request('POST', '/status/service', ['id' => (int)$m[0]['id'], 'action' => $act])['data'] ?? 'ok'];
             }],
            ['name' => 'pf_dhcp_add_static_mapping', 'write' => true, 'description' => 'fix IP ให้เครื่องตาม MAC ใน DHCP server ของ interface',
             'params' => $one + ['interface' => ['string', 'เช่น lan, opt1', true], 'mac' => ['string', 'MAC', true], 'ipaddr' => ['string', 'IP ที่จะ fix', true], 'descr' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) {
                 $mac = strtolower((string)$a['mac']);
                 if (!preg_match('/^([0-9a-f]{2}[:-]){5}[0-9a-f]{2}$/', $mac)) throw new \InvalidArgumentException('MAC ไม่ถูกต้อง');
                 if (!filter_var($a['ipaddr'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new \InvalidArgumentException('IP ไม่ถูกต้อง');
                 $h = $this->pick($a);
                 $r = $this->api($h)->request('POST', '/services/dhcp_server/static_mapping', ['parent_id' => $a['interface'], 'mac' => str_replace('-', ':', $mac), 'ipaddr' => $a['ipaddr'], 'descr' => (string)($a['descr'] ?? 'Added by MCP')]);
                 return ['host' => $h, 'result' => $r['data'] ?? $r];
             }],
        ];
    }
}
