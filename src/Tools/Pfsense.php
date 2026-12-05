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

    public function tools(): array
    {
        $names = NetHosts::names($this->hosts);
        $one = ['host' => ['string', "ชื่อเครื่อง pfSense: $names (มีเครื่องเดียวไม่ต้องระบุ)", false]];
        $all = ['host' => ['string', "ชื่อเครื่อง pfSense: $names (ไม่ระบุ = ทุกเครื่อง)", false]];
        return [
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
        ];
    }
}
