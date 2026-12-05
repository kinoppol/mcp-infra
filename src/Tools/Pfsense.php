<?php
namespace Mcp\Tools;

use Mcp\{Config, HttpClient};

/** pfSense REST API v2 (แพ็กเกจ pfrest) */
final class Pfsense
{
    private ?HttpClient $http = null;
    public function __construct(private Config $c) {}

    private function api(): HttpClient
    {
        return $this->http ??= new HttpClient($this->c->get('PFSENSE_URL') . '/api/v2',
            ['X-API-Key: ' . $this->c->get('PFSENSE_API_KEY')], (bool)$this->c->get('PFSENSE_VERIFY_SSL'));
    }
    private function get(string $p): mixed { return $this->api()->request('GET', $p)['data'] ?? null; }

    public function tools(): array
    {
        return [
            ['name' => 'pf_system_status', 'write' => false, 'description' => 'สถานะระบบ pfSense (CPU, RAM, uptime, เวอร์ชัน)',
             'fn' => fn() => $this->get('/status/system')],
            ['name' => 'pf_interfaces', 'write' => false, 'description' => 'สถานะ interface ทั้งหมด (WAN/LAN/VLAN)',
             'fn' => fn() => $this->get('/status/interfaces')],
            ['name' => 'pf_gateways', 'write' => false, 'description' => 'สถานะ gateway / ความหน่วง / packet loss',
             'fn' => fn() => $this->get('/status/gateways')],
            ['name' => 'pf_firewall_rules', 'write' => false, 'description' => 'รายการ firewall rules',
             'fn' => fn() => $this->get('/firewall/rules')],
            ['name' => 'pf_dhcp_leases', 'write' => false, 'description' => 'เครื่องที่ได้ IP จาก DHCP (ค้นหาด้วย IP/MAC/ชื่อได้)',
             'params' => ['search' => ['string', 'คำค้น (ไม่ใส่ = ทั้งหมด)', false]],
             'fn' => function ($a) {
                 $rows = $this->get('/status/dhcp_server/leases') ?? [];
                 $q = strtolower($a['search'] ?? '');
                 return $q === '' ? $rows : array_values(array_filter($rows, fn($r) => str_contains(strtolower(json_encode($r)), $q)));
             }],
            ['name' => 'pf_firewall_logs', 'write' => false, 'description' => 'log firewall ล่าสุด',
             'params' => ['limit' => ['integer', 'จำนวนบรรทัด (ค่าเริ่มต้น 50)', false]],
             'fn' => fn($a) => $this->get('/status/logs/firewall?limit=' . min(500, (int)($a['limit'] ?? 50)))],
            ['name' => 'pf_add_block_rule', 'write' => true, 'description' => 'เพิ่ม rule block IP ต้นทางบน interface ที่กำหนด แล้ว apply',
             'params' => ['interface' => ['string', 'เช่น lan, wan, opt1', true], 'source' => ['string', 'IP หรือ subnet ที่จะ block', true],
                          'descr' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) {
                 if (!filter_var(explode('/', $a['source'])[0], FILTER_VALIDATE_IP)) throw new \InvalidArgumentException('source ไม่ใช่ IP');
                 $r = $this->api()->request('POST', '/firewall/rule', [
                     'type' => 'block', 'interface' => [$a['interface']], 'ipprotocol' => 'inet', 'protocol' => null,
                     'source' => $a['source'], 'destination' => 'any', 'descr' => $a['descr'] ?? 'Blocked by MCP',
                 ]);
                 $this->api()->request('POST', '/firewall/apply');
                 return $r['data'] ?? $r;
             }],
        ];
    }
}
