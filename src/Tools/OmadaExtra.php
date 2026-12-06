<?php
namespace Mcp\Tools;

/**
 * tool เพิ่มเติมของ TP-Link Omada (Open API v1) — ใช้ใน class Omada
 * สถานะ: ยังไม่ได้ทดสอบกับ controller จริง (ยังไม่ได้ตั้งค่า Omada) — path อาจต่างตามเวอร์ชัน controller
 */
trait OmadaExtra
{
    private function extraTools(array $one): array
    {
        $site = ['site' => ['string', 'ชื่อ site', true]];
        $sw = ['mac' => ['string', 'MAC ของสวิตช์', true]];
        $sid = fn(string $c, array $a) => rawurlencode($this->siteId($c, $a));
        return [
            ['name' => 'omada_networks', 'write' => false, 'description' => 'เครือข่าย LAN/VLAN ของ site Omada: ชื่อ, VLAN, subnet, DHCP',
             'params' => $one + $site,
             'fn' => function ($a) use ($sid) {
                 $c = $this->pick($a); $s = $sid($c, $a);
                 try { $rows = $this->list($c, "/sites/$s/lan-networks"); } catch (\Throwable) { $rows = $this->list($c, "/sites/$s/setting/lan/networks"); }
                 return array_map(fn($n) => self::noSecrets((array)$n), $rows);
             }],
            ['name' => 'omada_switch_ports', 'write' => false, 'description' => 'พอร์ตของสวิตช์ Omada: link, ความเร็ว, PoE, VLAN profile',
             'params' => $one + $site + $sw,
             'fn' => function ($a) use ($sid) {
                 $c = $this->pick($a);
                 return $this->list($c, "/sites/{$sid($c, $a)}/switches/" . self::mac((string)$a['mac']) . '/ports');
             }],
            ['name' => 'omada_events', 'write' => false, 'description' => 'event log ของ site Omada (อุปกรณ์ต่อ/หลุด, client roam, การตั้งค่า)',
             'params' => $one + $site + ['limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 100)', false]],
             'fn' => function ($a) use ($sid) {
                 $c = $this->pick($a);
                 return array_slice($this->list($c, "/sites/{$sid($c, $a)}/logs/events"), 0, max(1, min(1000, (int)($a['limit'] ?? 100))));
             }],
            ['name' => 'omada_device_locate', 'write' => true, 'description' => 'สั่งไฟ LED ของอุปกรณ์ Omada กระพริบเพื่อหาตัวเครื่อง (on = เริ่ม, off = หยุด) — ไม่กระทบผู้ใช้',
             'params' => $one + $site + ['mac' => ['string', 'MAC ของอุปกรณ์', true], 'on' => ['boolean', 'ค่าเริ่มต้น true', false]],
             'fn' => function ($a) use ($sid) {
                 $c = $this->pick($a); $mac = self::mac((string)$a['mac']);
                 $this->req($c, 'PUT', "/sites/{$sid($c, $a)}/devices/$mac/locate", ['locateEnable' => (bool)($a['on'] ?? true)]);
                 return ['controller' => $c, 'mac' => $mac, 'locate' => (bool)($a['on'] ?? true)];
             }],
            ['name' => 'omada_port_poe_set', 'write' => true, 'description' => 'เปิด/ปิด PoE ของพอร์ตสวิตช์ Omada (ปิด = อุปกรณ์ที่พอร์ตนั้นดับ)',
             'params' => $one + $site + $sw + ['port' => ['integer', 'หมายเลขพอร์ต', true], 'enabled' => ['boolean', 'true = จ่ายไฟ, false = ตัดไฟ', true]],
             'preview' => function ($a) use ($sid) {
                 $c = $this->pick($a);
                 foreach ($this->list($c, "/sites/{$sid($c, $a)}/switches/" . self::mac((string)$a['mac']) . '/ports') as $p) {
                     if ((int)($p['port'] ?? 0) === (int)$a['port']) return ['port' => $a['port'], 'now' => self::pickKeys((array)$p, ['name', 'linkStatus', 'poe', 'poeMode', 'poePower']), 'set_poe' => (bool)$a['enabled']];
                 }
                 throw new \InvalidArgumentException('ไม่พบพอร์ต ' . (int)$a['port']);
             },
             'fn' => function ($a) use ($sid) {
                 $c = $this->pick($a); $mac = self::mac((string)$a['mac']); $port = (int)$a['port'];
                 $this->req($c, 'PUT', "/sites/{$sid($c, $a)}/switches/$mac/ports/$port/poe-mode", ['poeMode' => $a['enabled'] ? 1 : 0]);
                 return ['controller' => $c, 'switch' => $mac, 'port' => $port, 'poe' => (bool)$a['enabled']];
             }],
        ];
    }
}
