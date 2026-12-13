<?php
namespace Mcp\Tools;

/**
 * เครือข่าย, log และไฟหาตัวเครื่องของ TP-Link Omada — ใช้ใน class Omada
 */
trait OmadaExtra
{
    private function extraTools(array $one): array
    {
        $site = ['site' => ['string', 'ชื่อ site (มี site เดียวไม่ต้องระบุ)', false]];
        $log = ['hours' => ['integer', 'ย้อนหลังกี่ชั่วโมง (ค่าเริ่มต้น 24, สูงสุด 720)', false], 'limit' => ['integer', 'จำนวนสูงสุด (ค่าเริ่มต้น 100, สูงสุด 1000)', false]];
        return [
            ['name' => 'omada_networks', 'write' => false, 'description' => 'เครือข่าย LAN/VLAN ของ site Omada: ชื่อ, VLAN, subnet, DHCP',
             'params' => $one + $site,
             'fn' => function ($a) { [$c, $s] = $this->ctx($a); return array_map(fn($n) => self::noSecrets((array)$n), $this->networks($c, $s)); }],
            ['name' => 'omada_events', 'write' => false, 'description' => 'event log ของ site Omada (อุปกรณ์ต่อ/หลุด, client roam, การตั้งค่า) ใหม่สุดก่อน',
             'params' => $one + $site + $log, 'fn' => fn($a) => $this->logs($a, 'events')],
            ['name' => 'omada_alerts', 'write' => false, 'description' => 'แจ้งเตือนของ site Omada (AP หลุด, rogue AP ฯลฯ) ใหม่สุดก่อน',
             'params' => $one + $site + $log, 'fn' => fn($a) => $this->logs($a, 'alerts')],
            ['name' => 'omada_device_locate', 'write' => true, 'description' => 'สั่งไฟ LED ของอุปกรณ์ Omada กระพริบเพื่อหาตัวเครื่อง (on = เริ่ม, off = หยุด) — ไม่กระทบผู้ใช้',
             'params' => $one + $site + ['mac' => ['string', 'ชื่อ (บางส่วนได้) หรือ MAC ของอุปกรณ์', true], 'on' => ['boolean', 'ค่าเริ่มต้น true', false]],
             'fn' => function ($a) {
                 [$c, $s] = $this->ctx($a); $d = $this->device($c, $s, (string)$a['mac']); $on = (bool)($a['on'] ?? true);
                 $this->req($c, 'POST', "$s/devices/" . self::mac((string)$d['mac']) . '/locate', ['locateEnable' => $on]);
                 return ['controller' => $c, 'device' => $d['name'] ?? $d['mac'], 'locate' => $on];
             }],
        ];
    }

    /** log ของ site — ต้องระบุช่วงเวลา และหน้าละไม่เกิน 100 */
    private function logs(array $a, string $kind): array
    {
        [$c, $s] = $this->ctx($a); $end = time(); $start = $end - 3600 * max(1, min(720, (int)($a['hours'] ?? 24))); $max = max(1, min(1000, (int)($a['limit'] ?? 100))); $out = [];
        for ($p = 1; count($out) < $max; $p++) {
            $r = (array)$this->req($c, 'GET', "$s/logs/$kind?page=$p&pageSize=100&filters.timeStart={$start}000&filters.timeEnd={$end}000");
            foreach ($l = (array)($r['data'] ?? []) as $x) $out[] = ['time' => self::when($x['time'] ?? 0)] + self::pickKeys((array)$x, ['level', 'module', 'content', 'key']);
            if (count($l) < 100) break;
        }
        usort($out, fn($x, $y) => strcmp((string)$y['time'], (string)$x['time']));
        return ['controller' => $c, 'from' => self::when($start), 'total' => $r['totalRows'] ?? count($out), $kind => array_slice($out, 0, $max)];
    }
}
