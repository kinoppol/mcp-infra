<?php
namespace Mcp\Tools;

/** tool เพิ่มเติมของ Proxmox VE — ใช้ใน class Proxmox */
trait ProxmoxExtra
{
    private function extraTools(array $host, array $hostAll): array
    {
        $node = ['node' => ['string', 'ชื่อ node', true]];
        $vm = $host + $node + ['vmid' => ['integer', 'VMID ของ VM (qemu)', true]];
        $g = fn(array $a, string $p) => $this->get($this->pick($a), $p);
        return [
            ['name' => 'pve_backup_jobs', 'write' => false, 'description' => 'งาน backup ที่ตั้งเวลาไว้ใน cluster: รอบเวลา, storage, โหมด, เครื่องที่รวม/ยกเว้น, เปิดอยู่ไหม',
             'params' => $hostAll, 'fn' => fn($a) => $this->each($a, '/cluster/backup')],
            ['name' => 'pve_cluster_log', 'write' => false, 'description' => 'log ของ cluster (เหตุการณ์ล่าสุดจากทุก node: งานสำเร็จ/ล้มเหลว, ผู้ใช้ล็อกอิน) — ค้นคำได้',
             'params' => $host + ['max' => ['integer', 'จำนวนรายการ (ค่าเริ่มต้น 100)', false], 'search' => ['string', 'คำค้น', false]],
             'fn' => fn($a) => NetHosts::filter((array)$g($a, '/cluster/log?max=' . max(1, min(1000, (int)($a['max'] ?? 100)))), (string)($a['search'] ?? ''))],
            ['name' => 'pve_guest_agent', 'write' => false, 'description' => 'ข้อมูลจาก QEMU guest agent ใน VM: ระบบปฏิบัติการ, IP ของทุก interface, พื้นที่ดิสก์ในเครื่อง (ต้องติดตั้ง/เปิด qemu-guest-agent)',
             'params' => $vm,
             'fn' => function ($a) use ($g) {
                 $base = sprintf('/nodes/%s/qemu/%d/agent', rawurlencode((string)$a['node']), (int)$a['vmid']);
                 $o = [];
                 foreach (['os' => '/get-osinfo', 'network' => '/network-get-interfaces', 'filesystems' => '/get-fsinfo'] as $k => $p) {
                     try { $o[$k] = $g($a, $base . $p)['result'] ?? null; } catch (\Throwable $e) { $o[$k] = 'อ่านไม่ได้: ' . mb_substr($e->getMessage(), 0, 120); }
                 }
                 if (is_array($o['network'])) $o['network'] = array_map(fn($i) => ['name' => $i['name'] ?? '', 'mac' => $i['hardware-address'] ?? '',
                     'ips' => array_map(fn($x) => ($x['ip-address'] ?? '') . '/' . ($x['prefix'] ?? ''), (array)($i['ip-addresses'] ?? []))], $o['network']);
                 if (is_array($o['filesystems'])) $o['filesystems'] = array_map(fn($f) => ['mount' => $f['mountpoint'] ?? '', 'type' => $f['type'] ?? '',
                     'used_gb' => isset($f['used-bytes']) ? round($f['used-bytes'] / 1073741824, 1) : null, 'total_gb' => isset($f['total-bytes']) ? round($f['total-bytes'] / 1073741824, 1) : null], $o['filesystems']);
                 return $o;
             }],
            ['name' => 'pve_certificates', 'write' => false, 'description' => 'ใบรับรอง HTTPS ของ node (หน้าเว็บ :8006) พร้อมวันหมดอายุและเหลือกี่วัน',
             'params' => $host + $node,
             'fn' => fn($a) => array_map(fn($c) => ['file' => $c['filename'] ?? '', 'subject' => $c['subject'] ?? '', 'issuer' => $c['issuer'] ?? '',
                 'valid_to' => isset($c['notafter']) ? date('Y-m-d', (int)$c['notafter']) : '', 'days_left' => isset($c['notafter']) ? (int)floor(((int)$c['notafter'] - time()) / 86400) : null,
                 'san' => $c['san'] ?? []], (array)$g($a, '/nodes/' . rawurlencode((string)$a['node']) . '/certificates/info'))],
            ['name' => 'pve_subscription', 'write' => false, 'description' => 'สถานะ subscription ของ node (ใช้ repo enterprise ได้ไหม, หมดอายุเมื่อไร)',
             'params' => $host + $node,
             'fn' => fn($a) => array_diff_key((array)$g($a, '/nodes/' . rawurlencode((string)$a['node']) . '/subscription'), ['key' => 1, 'serverid' => 1])],
            ['name' => 'pve_node_power', 'write' => true, 'description' => 'รีบูตหรือปิด node Proxmox ทั้งเครื่อง — VM/LXC บน node นั้นถูก shutdown ตามลำดับ (เว้นแต่ HA ย้ายไป node อื่น) · ผลกระทบสูงมาก แจ้งผู้ใช้ก่อนเสมอ',
             'params' => $host + $node + ['command' => ['string', 'reboot หรือ shutdown', true]],
             'preview' => function ($a) use ($g) {
                 $run = array_values(array_filter((array)$g($a, '/cluster/resources?type=vm'), fn($v) => ($v['node'] ?? '') === $a['node'] && ($v['status'] ?? '') === 'running'));
                 return ['node' => $a['node'], 'command' => $a['command'], 'running_guests' => array_map(fn($v) => ($v['vmid'] ?? '') . ' ' . ($v['name'] ?? ''), $run),
                     'impact' => count($run) . ' เครื่องที่รันอยู่จะถูก shutdown' . ($a['command'] === 'reboot' ? ' แล้วเปิดใหม่ (ถ้าตั้ง start at boot)' : '')];
             },
             'fn' => function ($a) {
                 if (!in_array($a['command'] ?? '', ['reboot', 'shutdown'], true)) throw new \InvalidArgumentException('command: reboot หรือ shutdown');
                 return ['node' => $a['node'], 'command' => $a['command'],
                     'result' => $this->api($this->pick($a))->request('POST', '/nodes/' . rawurlencode((string)$a['node']) . '/status', ['command' => $a['command']], true)['data'] ?? 'ok'];
             }],
        ];
    }
}
