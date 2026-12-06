<?php
namespace Mcp\Tools;

use Mcp\{Config, HttpClient};

/**
 * Proxmox VE — รองรับหลายเครื่อง (ไม่ได้อยู่ใน cluster เดียวกัน)
 * config: 'PVE_HOSTS' => ['pve1' => ['url' => ..., 'token_id' => ..., 'token_secret' => ..., 'verify_ssl' => false], ...]
 * ยังรองรับค่าเดิม PVE_URL / PVE_TOKEN_ID / PVE_TOKEN_SECRET (ใช้ชื่อเครื่อง "default")
 */
final class Proxmox
{
    use ProxmoxExtra;

    /** @var array<string, HttpClient> */
    private array $http = [];
    /** @var array<string, array{url:string,token_id:string,token_secret:string,verify_ssl:bool}> */
    private array $hosts;

    public function __construct(private Config $c)
    {
        $this->hosts = self::hosts($c);
    }

    /** รวมรายการเครื่องจาก PVE_HOSTS + ค่าเดิม PVE_URL */
    public static function hosts(Config $c): array
    {
        $out = [];
        foreach ((array)$c->get('PVE_HOSTS', []) as $name => $h) {
            if (!is_array($h) || empty($h['url'])) continue;
            $out[(string)$name] = [
                'url' => rtrim((string)$h['url'], '/'), 'token_id' => (string)($h['token_id'] ?? ''),
                'token_secret' => (string)($h['token_secret'] ?? ''), 'verify_ssl' => (bool)($h['verify_ssl'] ?? false),
                'ssh' => (string)($h['ssh'] ?? ''), 'ssh_key' => (string)($h['ssh_key'] ?? ''),
            ];
        }
        $legacy = (string)$c->get('PVE_URL', '');
        if ($legacy !== '' && (string)$c->get('PVE_TOKEN_SECRET', '') !== '' && !isset($out['default'])) {
            $out = ['default' => ['url' => rtrim($legacy, '/'), 'token_id' => (string)$c->get('PVE_TOKEN_ID', ''),
                'token_secret' => (string)$c->get('PVE_TOKEN_SECRET', ''), 'verify_ssl' => (bool)$c->get('PVE_VERIFY_SSL', false),
                'ssh' => (string)$c->get('PVE_SSH', ''), 'ssh_key' => (string)$c->get('PVE_SSH_KEY', '')]] + $out;
        }
        return $out;
    }

    public static function client(array $h): HttpClient
    {
        return new HttpClient($h['url'] . '/api2/json', ['Authorization: PVEAPIToken=' . $h['token_id'] . '=' . $h['token_secret']], $h['verify_ssl']);
    }

    /** เลือกเครื่อง: ระบุ host หรือถ้ามีเครื่องเดียวใช้เครื่องนั้น */
    private function pick(array $a): string
    {
        if (!$this->hosts) throw new \RuntimeException('ยังไม่ได้ตั้งค่าเครื่อง Proxmox (PVE_HOSTS ใน config.php หรือหน้า admin > Proxmox)');
        $h = trim((string)($a['host'] ?? ''));
        if ($h === '') {
            if (count($this->hosts) === 1) return array_key_first($this->hosts);
            throw new \InvalidArgumentException('มี Proxmox หลายเครื่อง ต้องระบุ host: ' . implode(', ', array_keys($this->hosts)));
        }
        if (!isset($this->hosts[$h])) throw new \InvalidArgumentException("ไม่รู้จัก host \"$h\" — มี: " . implode(', ', array_keys($this->hosts)));
        return $h;
    }

    private function api(string $host): HttpClient
    {
        return $this->http[$host] ??= self::client($this->hosts[$host]);
    }

    private function get(string $host, string $p): mixed
    {
        return $this->api($host)->request('GET', $p)['data'] ?? null;
    }

    /** ไม่ระบุ host = ดึงจากทุกเครื่อง (ใส่ชื่อ host ในแต่ละแถว; เครื่องที่ต่อไม่ได้แสดง error แยก) */
    private function each(array $a, string $path): array
    {
        $targets = trim((string)($a['host'] ?? '')) !== '' ? [$this->pick($a)] : array_keys($this->hosts);
        if (!$targets) $this->pick($a);   // โยน error "ยังไม่ได้ตั้งค่า"
        $rows = []; $errors = [];
        foreach ($targets as $h) {
            try {
                foreach ((array)$this->get($h, $path) as $r) $rows[] = ['host' => $h] + (array)$r;
            } catch (\Throwable $e) {
                $errors[$h] = $e->getMessage();
            }
        }
        return $errors ? ['items' => $rows, 'errors' => $errors] : $rows;
    }

    public function tools(): array
    {
        $names = implode(', ', array_keys($this->hosts)) ?: '(ยังไม่ได้ตั้งค่า)';
        $host = ['host' => ['string', "ชื่อเครื่อง Proxmox: $names (มีเครื่องเดียวไม่ต้องระบุ)", false]];
        $hostAll = ['host' => ['string', "ชื่อเครื่อง Proxmox: $names (ไม่ระบุ = ทุกเครื่อง)", false]];
        return array_merge([
            ['name' => 'pve_hosts', 'write' => false, 'description' => 'รายชื่อเครื่อง Proxmox ที่ตั้งค่าไว้ (ใช้เป็นค่า host ของ tool pve_* อื่น)',
             'fn' => fn() => array_map(fn($n, $h) => ['host' => $n, 'url' => $h['url']], array_keys($this->hosts), $this->hosts)],
            ['name' => 'pve_nodes', 'write' => false, 'description' => 'รายชื่อ node พร้อม CPU/RAM/สถานะ ของเครื่อง Proxmox (ไม่ระบุ host = ทุกเครื่อง)',
             'params' => $hostAll,
             'fn' => fn($a) => $this->each($a, '/nodes')],
            ['name' => 'pve_list_guests', 'write' => false, 'description' => 'รายการ VM และ LXC พร้อมสถานะ (ไม่ระบุ host = ทุกเครื่อง)',
             'params' => $hostAll,
             'fn' => fn($a) => $this->each($a, '/cluster/resources?type=vm')],
            ['name' => 'pve_guest_status', 'write' => false, 'description' => 'สถานะละเอียดของ VM/LXC หนึ่งตัว',
             'params' => $host + ['node' => ['string', 'ชื่อ node', true], 'vmid' => ['integer', 'VMID', true],
                          'type' => ['string', 'qemu หรือ lxc (ค่าเริ่มต้น qemu)', false]],
             'fn' => fn($a) => $this->get($this->pick($a), sprintf('/nodes/%s/%s/%d/status/current', rawurlencode($a['node']), $this->type($a), $a['vmid']))],
            ['name' => 'pve_storage', 'write' => false, 'description' => 'พื้นที่ storage ของ node',
             'params' => $host + ['node' => ['string', 'ชื่อ node', true]],
             'fn' => fn($a) => $this->get($this->pick($a), '/nodes/' . rawurlencode($a['node']) . '/storage')],
            ['name' => 'pve_guest_action', 'write' => true, 'description' => 'start / shutdown / stop / reboot VM หรือ LXC',
             'params' => $host + ['node' => ['string', 'ชื่อ node', true], 'vmid' => ['integer', 'VMID', true],
                          'action' => ['string', 'start | shutdown | stop | reboot', true],
                          'type' => ['string', 'qemu หรือ lxc (ค่าเริ่มต้น qemu)', false]],
             'fn' => function ($a) {
                 if (!in_array($a['action'], ['start', 'shutdown', 'stop', 'reboot'], true)) throw new \InvalidArgumentException('action ไม่ถูกต้อง');
                 return $this->api($this->pick($a))->request('POST', sprintf('/nodes/%s/%s/%d/status/%s', rawurlencode($a['node']), $this->type($a), $a['vmid'], $a['action']))['data'] ?? 'ok';
             }],
            ['name' => 'pve_snapshot', 'write' => true, 'description' => 'สร้าง snapshot ของ VM/LXC',
             'params' => $host + ['node' => ['string', 'ชื่อ node', true], 'vmid' => ['integer', 'VMID', true],
                          'name' => ['string', 'ชื่อ snapshot (a-z0-9_-)', true], 'type' => ['string', 'qemu หรือ lxc', false]],
             'fn' => function ($a) {
                 if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{1,39}$/', $a['name'])) throw new \InvalidArgumentException('ชื่อ snapshot ไม่ถูกต้อง');
                 return $this->api($this->pick($a))->request('POST', sprintf('/nodes/%s/%s/%d/snapshot', rawurlencode($a['node']), $this->type($a), $a['vmid']), ['snapname' => $a['name']], true)['data'] ?? 'ok';
             }],
            ['name' => 'pve_snapshots', 'write' => false, 'description' => 'รายการ snapshot ของ VM/LXC หนึ่งตัว',
             'params' => $host + ['node' => ['string', 'ชื่อ node', true], 'vmid' => ['integer', 'VMID', true], 'type' => ['string', 'qemu หรือ lxc', false]],
             'fn' => fn($a) => array_values(array_filter((array)$this->get($this->pick($a), sprintf('/nodes/%s/%s/%d/snapshot', rawurlencode($a['node']), $this->type($a), $a['vmid'])),
                 fn($s) => ($s['name'] ?? '') !== 'current'))],
            ['name' => 'pve_snapshot_delete', 'write' => true, 'description' => 'ลบ snapshot ของ VM/LXC (ลบแล้วกู้คืนไม่ได้)',
             'params' => $host + ['node' => ['string', 'ชื่อ node', true], 'vmid' => ['integer', 'VMID', true],
                          'name' => ['string', 'ชื่อ snapshot', true], 'type' => ['string', 'qemu หรือ lxc', false]],
             'fn' => function ($a) {
                 if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{1,39}$/', $a['name'])) throw new \InvalidArgumentException('ชื่อ snapshot ไม่ถูกต้อง');
                 return $this->api($this->pick($a))->request('DELETE', sprintf('/nodes/%s/%s/%d/snapshot/%s', rawurlencode($a['node']), $this->type($a), $a['vmid'], rawurlencode($a['name'])))['data'] ?? 'ok';
             }],
            ['name' => 'pve_backup_status', 'write' => false,
             'description' => 'สถานะ backup: งาน backup ที่ตั้งไว้, งาน vzdump ล่าสุด (สำเร็จ/ล้มเหลว), และเครื่องที่ไม่มี backup หรือ backup เก่ากว่า max_age_hours (ไม่ระบุ host = ทุกเครื่อง)',
             'params' => $hostAll + ['max_age_hours' => ['integer', 'ถือว่า backup เก่าเกินเมื่อเกินกี่ชั่วโมง (ค่าเริ่มต้น 36)', false]],
             'fn' => fn($a) => $this->backupStatus($a)],
        ], $this->moreTools($host, $hostAll), $this->lxcCreateTools(), $this->ctTools(), $this->extraTools($host, $hostAll));
    }

    // ------------------------------------------------------------------
    // tool เพิ่มเติม: ข้อมูล node/cluster, งาน (task), config, อัปเดต, ดิสก์, ไฟร์วอลล์, HA และงานจัดการ VM/LXC
    // ------------------------------------------------------------------
    private function gpath(array $a, string $sub = ''): string
    {
        return sprintf('/nodes/%s/%s/%d', rawurlencode((string)$a['node']), $this->type($a), (int)$a['vmid']) . $sub;
    }

    private function npath(array $a, string $sub = ''): string
    {
        return '/nodes/' . rawurlencode((string)$a['node']) . $sub;
    }

    private function moreTools(array $host, array $hostAll): array
    {
        $node = ['node' => ['string', 'ชื่อ node', true]];
        $guest = $host + $node + ['vmid' => ['integer', 'VMID', true], 'type' => ['string', 'qemu หรือ lxc (ค่าเริ่มต้น qemu)', false]];
        $g = fn(array $a, string $p) => $this->get($this->pick($a), $p);
        $post = fn(array $a, string $p, array $b = []) => $this->api($this->pick($a))->request('POST', $p, $b ?: null, true)['data'] ?? 'ok';
        $put = fn(array $a, string $p, array $b) => $this->api($this->pick($a))->request('PUT', $p, $b, true)['data'] ?? 'ok';
        $vmidOk = fn($v) => is_numeric($v) && (int)$v >= 100 && (int)$v <= 999999999;
        return [
            // ---------------- อ่านอย่างเดียว
            ['name' => 'pve_cluster_status', 'write' => false, 'description' => 'สถานะ cluster / quorum และ node ที่ online (ไม่ระบุ host = ทุกเครื่อง)',
             'params' => $hostAll, 'fn' => fn($a) => $this->each($a, '/cluster/status')],
            ['name' => 'pve_node_status', 'write' => false, 'description' => 'สถานะละเอียดของ node: CPU, RAM, swap, load, kernel, เวอร์ชัน PVE, uptime',
             'params' => $host + $node, 'fn' => fn($a) => $g($a, $this->npath($a, '/status'))],
            ['name' => 'pve_tasks', 'write' => false, 'description' => 'งาน (task) ล่าสุดของ node เช่น backup, migrate, start — กรองเฉพาะที่ผิดพลาด / ตามชนิด / VMID ได้',
             'params' => $host + $node + ['limit' => ['integer', 'จำนวน (ค่าเริ่มต้น 30)', false], 'errors' => ['boolean', 'เฉพาะงานที่ผิดพลาด', false],
                          'typefilter' => ['string', 'ชนิด เช่น vzdump, qmstart, vzmigrate', false], 'vmid' => ['integer', 'เฉพาะ VMID นี้', false]],
             'fn' => fn($a) => $g($a, $this->npath($a, '/tasks?' . http_build_query(array_filter(['limit' => min(500, (int)($a['limit'] ?? 30)),
                 'errors' => !empty($a['errors']) ? 1 : null, 'typefilter' => $a['typefilter'] ?? null, 'vmid' => $a['vmid'] ?? null]))))],
            ['name' => 'pve_task_log', 'write' => false, 'description' => 'log ของ task หนึ่งงาน (ใช้ UPID จาก pve_tasks)',
             'params' => $host + $node + ['upid' => ['string', 'UPID', true], 'limit' => ['integer', 'จำนวนบรรทัด (ค่าเริ่มต้น 200)', false]],
             'fn' => fn($a) => implode("\n", array_column((array)$g($a, $this->npath($a, '/tasks/' . rawurlencode($a['upid']) . '/log?limit=' . min(5000, (int)($a['limit'] ?? 200)))), 't'))],
            ['name' => 'pve_guest_config', 'write' => false, 'description' => 'config ของ VM/LXC (CPU, RAM, ดิสก์, network, onboot ฯลฯ)',
             'params' => $guest, 'fn' => fn($a) => $g($a, $this->gpath($a, '/config'))],
            ['name' => 'pve_guest_rrd', 'write' => false, 'description' => 'สถิติการใช้งานย้อนหลังของ VM/LXC (CPU/RAM/ดิสก์/เน็ต) สรุปค่าเฉลี่ยและสูงสุด',
             'params' => $guest + ['timeframe' => ['string', 'hour | day | week | month (ค่าเริ่มต้น day)', false]],
             'fn' => function ($a) use ($g) {
                 $tf = in_array($a['timeframe'] ?? 'day', ['hour', 'day', 'week', 'month', 'year'], true) ? ($a['timeframe'] ?? 'day') : 'day';
                 $rows = (array)$g($a, $this->gpath($a, '/rrddata?timeframe=' . $tf));
                 $sum = [];
                 foreach (['cpu', 'mem', 'maxmem', 'netin', 'netout', 'diskread', 'diskwrite'] as $k) {
                     $v = array_values(array_filter(array_column($rows, $k), 'is_numeric'));
                     if ($v) $sum[$k] = ['avg' => round(array_sum($v) / count($v), 4), 'max' => round(max($v), 4)];
                 }
                 return ['timeframe' => $tf, 'points' => count($rows), 'summary' => $sum];
             }],
            ['name' => 'pve_storage_content', 'write' => false, 'description' => 'ไฟล์ใน storage: backup, ISO, template, ดิสก์ (กรองชนิดได้)',
             'params' => $host + $node + ['storage' => ['string', 'ชื่อ storage', true], 'content' => ['string', 'backup | iso | vztmpl | images | rootdir', false], 'vmid' => ['integer', 'เฉพาะ VMID นี้', false]],
             'fn' => fn($a) => $g($a, $this->npath($a, '/storage/' . rawurlencode($a['storage']) . '/content?' . http_build_query(array_filter(['content' => $a['content'] ?? null, 'vmid' => $a['vmid'] ?? null]))))],
            ['name' => 'pve_node_updates', 'write' => false, 'description' => 'แพ็กเกจที่รออัปเดตบน node (ต้องมีสิทธิ์ Sys.Audit)',
             'params' => $host + $node,
             'fn' => fn($a) => array_map(fn($p) => array_intersect_key((array)$p, array_flip(['Package', 'OldVersion', 'Version', 'Priority', 'Section'])), (array)$g($a, $this->npath($a, '/apt/update')))],
            ['name' => 'pve_node_services', 'write' => false, 'description' => 'service ของ Proxmox บน node และสถานะ (pveproxy, pvedaemon, corosync ฯลฯ)',
             'params' => $host + $node, 'fn' => fn($a) => $g($a, $this->npath($a, '/services'))],
            ['name' => 'pve_node_network', 'write' => false, 'description' => 'network interface / bridge / bond / VLAN ของ node',
             'params' => $host + $node, 'fn' => fn($a) => $g($a, $this->npath($a, '/network'))],
            ['name' => 'pve_node_disks', 'write' => false, 'description' => 'ดิสก์จริงของ node พร้อมสุขภาพ SMART (PASSED/FAILED) และอายุการใช้งาน',
             'params' => $host + $node, 'fn' => fn($a) => $g($a, $this->npath($a, '/disks/list'))],
            ['name' => 'pve_disk_smart', 'write' => false, 'description' => 'ค่า SMART ละเอียดของดิสก์หนึ่งลูก',
             'params' => $host + $node + ['disk' => ['string', 'เช่น /dev/sda', true]],
             'fn' => fn($a) => $g($a, $this->npath($a, '/disks/smart?disk=' . rawurlencode($a['disk'])))],
            ['name' => 'pve_node_syslog', 'write' => false, 'description' => 'syslog ล่าสุดของ node (ค้นข้อความได้)',
             'params' => $host + $node + ['limit' => ['integer', 'จำนวนบรรทัด (ค่าเริ่มต้น 100)', false], 'search' => ['string', 'คำค้น', false]],
             'fn' => function ($a) use ($g) {
                 $lines = array_column((array)$g($a, $this->npath($a, '/syslog?limit=' . min(5000, (int)($a['limit'] ?? 100)))), 't');
                 $q = strtolower(trim((string)($a['search'] ?? '')));
                 return implode("\n", $q === '' ? $lines : array_filter($lines, fn($l) => str_contains(strtolower($l), $q)));
             }],
            ['name' => 'pve_firewall_rules', 'write' => false, 'description' => 'firewall rules ของ Proxmox ระดับ cluster (ไม่ระบุ vmid) หรือของ VM/LXC',
             'params' => $host + ['node' => ['string', 'ชื่อ node (เมื่อระบุ vmid)', false], 'vmid' => ['integer', 'VMID (ไม่ระบุ = ระดับ cluster)', false], 'type' => ['string', 'qemu หรือ lxc', false]],
             'fn' => fn($a) => !empty($a['vmid']) ? $g($a, $this->gpath($a, '/firewall/rules')) : $g($a, '/cluster/firewall/rules')],
            ['name' => 'pve_ha_status', 'write' => false, 'description' => 'สถานะ High Availability: manager, resource ที่ HA ดูแล',
             'params' => $hostAll, 'fn' => fn($a) => $this->each($a, '/cluster/ha/status/current')],
            ['name' => 'pve_replication', 'write' => false, 'description' => 'งาน storage replication และสถานะล่าสุด',
             'params' => $hostAll, 'fn' => fn($a) => $this->each($a, '/cluster/replication')],
            ['name' => 'pve_pools', 'write' => false, 'description' => 'resource pool และสมาชิก',
             'params' => $hostAll, 'fn' => fn($a) => $this->each($a, '/pools')],
            ['name' => 'pve_users', 'write' => false, 'description' => 'ผู้ใช้ของ Proxmox (realm, เปิดใช้, วันหมดอายุ) — ไม่มีรหัสผ่าน',
             'params' => $hostAll, 'fn' => fn($a) => $this->each($a, '/access/users')],
            ['name' => 'pve_next_vmid', 'write' => false, 'description' => 'VMID ว่างตัวถัดไป',
             'params' => $host, 'fn' => fn($a) => $g($a, '/cluster/nextid')],
            ['name' => 'pve_ceph_status', 'write' => false, 'description' => 'สถานะ Ceph (ถ้าใช้ Ceph)',
             'params' => $host, 'fn' => fn($a) => $g($a, '/cluster/ceph/status')],

            // ---------------- แก้ไขระบบ
            ['name' => 'pve_snapshot_rollback', 'write' => true, 'description' => 'ย้อน VM/LXC กลับไปที่ snapshot (ข้อมูลหลัง snapshot จะหาย) — แจ้งผู้ใช้ก่อน',
             'params' => $guest + ['name' => ['string', 'ชื่อ snapshot', true]],
             'fn' => function ($a) use ($post) {
                 if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{1,39}$/', $a['name'])) throw new \InvalidArgumentException('ชื่อ snapshot ไม่ถูกต้อง');
                 return $post($a, $this->gpath($a, '/snapshot/' . rawurlencode($a['name']) . '/rollback'));
             }],
            ['name' => 'pve_backup_now', 'write' => true, 'description' => 'สั่ง backup (vzdump) VM/LXC ทันที ไปยัง storage ที่กำหนด (โหมด snapshot ไม่หยุดเครื่อง)',
             'params' => $host + $node + ['vmid' => ['string', 'VMID หรือหลายตัวคั่นด้วยจุลภาค', true], 'storage' => ['string', 'storage ปลายทาง (เช่น pbs-ve)', true],
                          'mode' => ['string', 'snapshot | suspend | stop (ค่าเริ่มต้น snapshot)', false]],
             'fn' => function ($a) use ($post) {
                 if (!preg_match('/^\d+(,\d+)*$/', (string)$a['vmid'])) throw new \InvalidArgumentException('vmid ไม่ถูกต้อง');
                 $mode = in_array($a['mode'] ?? 'snapshot', ['snapshot', 'suspend', 'stop'], true) ? ($a['mode'] ?? 'snapshot') : 'snapshot';
                 return ['upid' => $post($a, $this->npath($a, '/vzdump'), ['vmid' => $a['vmid'], 'storage' => $a['storage'], 'mode' => $mode, 'notes-template' => '{{guestname}}'])];
             }],
            ['name' => 'pve_restore', 'write' => true, 'description' => 'กู้ backup เป็น VMID ใหม่ (ไม่ทับเครื่องเดิม, ไม่ start อัตโนมัติ, MAC ใหม่)',
             'params' => $host + $node + ['archive' => ['string', 'volid ของ backup (จาก pve_storage_content)', true], 'vmid' => ['integer', 'VMID ใหม่ (ต้องยังไม่มี)', true],
                          'storage' => ['string', 'storage สำหรับดิสก์ เช่น local-lvm', true], 'type' => ['string', 'qemu หรือ lxc', true]],
             'fn' => function ($a) use ($post, $vmidOk) {
                 if (!$vmidOk($a['vmid'])) throw new \InvalidArgumentException('vmid ไม่ถูกต้อง');
                 $h = $this->pick($a);
                 foreach ((array)$this->get($h, '/cluster/resources?type=vm') as $r) if ((int)$r['vmid'] === (int)$a['vmid']) throw new \InvalidArgumentException("VMID {$a['vmid']} มีอยู่แล้ว — ใช้ pve_next_vmid");
                 $b = $this->type($a) === 'lxc'
                     ? ['vmid' => (int)$a['vmid'], 'ostemplate' => $a['archive'], 'restore' => 1, 'storage' => $a['storage'], 'unique' => 1, 'start' => 0]
                     : ['vmid' => (int)$a['vmid'], 'archive' => $a['archive'], 'storage' => $a['storage'], 'unique' => 1, 'start' => 0];
                 return ['upid' => $post($a, $this->npath($a, '/' . $this->type($a)), $b)];
             }],
            ['name' => 'pve_clone', 'write' => true, 'description' => 'clone VM/LXC เป็น VMID ใหม่ (full clone เป็นค่าเริ่มต้น)',
             'params' => $guest + ['newid' => ['integer', 'VMID ใหม่', true], 'name' => ['string', 'ชื่อ/hostname ใหม่', false],
                          'target' => ['string', 'node ปลายทาง (ไม่ระบุ = node เดิม)', false], 'full' => ['boolean', 'full clone (ค่าเริ่มต้น true)', false]],
             'fn' => function ($a) use ($post, $vmidOk) {
                 if (!$vmidOk($a['newid'])) throw new \InvalidArgumentException('newid ไม่ถูกต้อง');
                 $b = ['newid' => (int)$a['newid'], 'full' => ($a['full'] ?? true) ? 1 : 0];
                 if (!empty($a['name'])) $b[$this->type($a) === 'lxc' ? 'hostname' : 'name'] = $a['name'];
                 if (!empty($a['target'])) $b['target'] = $a['target'];
                 return ['upid' => $post($a, $this->gpath($a, '/clone'), $b)];
             }],
            ['name' => 'pve_migrate', 'write' => true, 'description' => 'ย้าย VM/LXC ไป node อื่นใน cluster เดียวกัน (VM ที่รันอยู่ใช้ online migration, LXC ใช้ restart)',
             'params' => $guest + ['target' => ['string', 'node ปลายทาง', true]],
             'fn' => fn($a) => ['upid' => $post($a, $this->gpath($a, '/migrate'), $this->type($a) === 'lxc' ? ['target' => $a['target'], 'restart' => 1] : ['target' => $a['target'], 'online' => 1])]],
            ['name' => 'pve_guest_set', 'write' => true, 'description' => 'แก้ค่า VM/LXC: จำนวน CPU (cores), RAM (memory MB), onboot, description',
             'params' => $guest + ['cores' => ['integer', 'จำนวน core', false], 'memory' => ['integer', 'RAM (MB)', false], 'onboot' => ['boolean', 'เปิดเครื่องอัตโนมัติเมื่อ host บูต', false], 'description' => ['string', 'คำอธิบาย', false]],
             'fn' => function ($a) use ($put) {
                 $b = [];
                 if (isset($a['cores'])) $b['cores'] = max(1, min(256, (int)$a['cores']));
                 if (isset($a['memory'])) $b['memory'] = max(64, (int)$a['memory']);
                 if (isset($a['onboot'])) $b['onboot'] = $a['onboot'] ? 1 : 0;
                 if (isset($a['description'])) $b['description'] = (string)$a['description'];
                 if (!$b) throw new \InvalidArgumentException('ไม่มีค่าที่จะแก้');
                 return $put($a, $this->gpath($a, '/config'), $b);
             }],
            ['name' => 'pve_disk_resize', 'write' => true, 'description' => 'ขยายดิสก์ของ VM/LXC (ขยายได้อย่างเดียว ลดไม่ได้)',
             'params' => $guest + ['disk' => ['string', 'เช่น scsi0, virtio0, rootfs, mp0', true], 'grow_gb' => ['integer', 'เพิ่มกี่ GB', true]],
             'fn' => function ($a) use ($put) {
                 if (!preg_match('/^(scsi|virtio|sata|ide|efidisk|tpmstate)\d+$|^rootfs$|^mp\d+$/', (string)$a['disk'])) throw new \InvalidArgumentException('ชื่อดิสก์ไม่ถูกต้อง');
                 $gb = (int)$a['grow_gb'];
                 if ($gb < 1 || $gb > 10000) throw new \InvalidArgumentException('grow_gb ต้อง 1–10000');
                 return $put($a, $this->gpath($a, '/resize'), ['disk' => $a['disk'], 'size' => '+' . $gb . 'G']);
             }],
            ['name' => 'pve_guest_delete', 'write' => true, 'description' => 'ลบ VM/LXC ถาวรพร้อมดิสก์ (กู้คืนไม่ได้ ยกเว้นจาก backup) — เครื่องต้องหยุดอยู่ และต้องพิมพ์ชื่อเครื่องยืนยัน',
             'params' => $guest + ['confirm_name' => ['string', 'ชื่อ VM/hostname ของเครื่องนี้ (ต้องตรงทุกตัวอักษร)', true]],
             'fn' => function ($a) use ($g) {
                 $st = (array)$g($a, $this->gpath($a, '/status/current'));
                 if (($st['status'] ?? '') !== 'stopped') throw new \InvalidArgumentException('ต้องหยุดเครื่องก่อน (ตอนนี้ ' . ($st['status'] ?? '?') . ')');
                 if (($st['name'] ?? '') === '' || ($st['name'] ?? '') !== (string)$a['confirm_name']) throw new \InvalidArgumentException('confirm_name ไม่ตรงกับชื่อเครื่อง (' . ($st['name'] ?? '?') . ')');
                 return ['upid' => $this->api($this->pick($a))->request('DELETE', $this->gpath($a, '?purge=1&destroy-unreferenced-disks=1'))['data'] ?? 'ok'];
             }],
            ['name' => 'pve_task_stop', 'write' => true, 'description' => 'หยุด task ที่กำลังรัน (เช่น backup ที่ค้าง)',
             'params' => $host + $node + ['upid' => ['string', 'UPID', true]],
             'fn' => fn($a) => $this->api($this->pick($a))->request('DELETE', $this->npath($a, '/tasks/' . rawurlencode($a['upid'])))['data'] ?? 'ok'],
            ['name' => 'pve_node_apt_refresh', 'write' => true, 'description' => 'รีเฟรชรายการแพ็กเกจ (apt update) ของ node — ไม่ติดตั้งอะไร',
             'params' => $host + $node, 'fn' => fn($a) => ['upid' => $post($a, $this->npath($a, '/apt/update'))]],
        ];
    }

    /** รวมสถานะ backup ต่อเครื่อง — token ที่ไม่มีสิทธิ์อ่านบางส่วนจะได้ notes แทน error ทั้งหมด */
    private function backupStatus(array $a): array
    {
        $targets = trim((string)($a['host'] ?? '')) !== '' ? [$this->pick($a)] : array_keys($this->hosts);
        if (!$targets) $this->pick($a);
        $maxAge = max(1, (int)($a['max_age_hours'] ?? 36)) * 3600;
        $now = time();
        $out = [];
        foreach ($targets as $h) {
            $r = ['host' => $h, 'jobs' => [], 'recent_tasks' => [], 'guests' => [], 'notes' => []];
            try {
                foreach ((array)$this->get($h, '/cluster/backup') as $j) {
                    $r['jobs'][] = array_intersect_key((array)$j, array_flip(['id', 'enabled', 'schedule', 'storage', 'mode', 'all', 'vmid', 'exclude', 'node', 'next-run']));
                }
                $guests = [];
                foreach ((array)$this->get($h, '/cluster/resources?type=vm') as $g) {
                    if (!empty($g['template'])) continue;
                    $guests[(int)$g['vmid']] = ['vmid' => (int)$g['vmid'], 'name' => $g['name'] ?? '', 'type' => $g['type'] ?? '', 'node' => $g['node'] ?? '', 'status' => $g['status'] ?? '', 'last_backup' => null, 'storage' => null];
                }
                $seen = []; $readable = false;
                foreach ((array)$this->get($h, '/cluster/resources?type=storage') as $s) {
                    if (!str_contains((string)($s['content'] ?? ''), 'backup') || ($s['status'] ?? '') !== 'available') continue;
                    $key = !empty($s['shared']) ? $s['storage'] : $s['node'] . '/' . $s['storage'];
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                    try {
                        $items = (array)$this->get($h, sprintf('/nodes/%s/storage/%s/content?content=backup', rawurlencode($s['node']), rawurlencode($s['storage'])));
                        if (!$items) $r['notes'][] = "storage {$s['storage']}: ไม่มีรายการ (ว่าง หรือ token ไม่มีสิทธิ์ Datastore.Audit)";
                        if ($items) $readable = true;
                        foreach ($items as $it) {
                            $id = (int)($it['vmid'] ?? 0); $t = (int)($it['ctime'] ?? 0);
                            if (isset($guests[$id]) && $t > (int)$guests[$id]['last_backup']) { $guests[$id]['last_backup'] = $t; $guests[$id]['storage'] = $s['storage']; }
                        }
                    } catch (\Throwable $e) { $r['notes'][] = "storage {$s['storage']}: " . $e->getMessage(); }
                }
                foreach ($guests as $g) {
                    $t = $g['last_backup'];
                    $g['state'] = $t === null ? ($readable ? 'none' : 'unknown') : ($now - $t > $maxAge ? 'stale' : 'ok');
                    if ($t !== null) { $g['age_hours'] = round(($now - $t) / 3600, 1); $g['last_backup'] = date('Y-m-d H:i', $t); }
                    $r['guests'][] = $g;
                }
                usort($r['guests'], fn($x, $y) => [$x['state'] === 'ok', $x['vmid']] <=> [$y['state'] === 'ok', $y['vmid']]);
                foreach ((array)$this->get($h, '/nodes') as $n) {
                    try {
                        foreach ((array)$this->get($h, '/nodes/' . rawurlencode($n['node']) . '/tasks?typefilter=vzdump&limit=10') as $t) {
                            $r['recent_tasks'][] = ['node' => $n['node'], 'start' => date('Y-m-d H:i', (int)($t['starttime'] ?? 0)),
                                'end' => isset($t['endtime']) ? date('Y-m-d H:i', (int)$t['endtime']) : null, 'vmid' => $t['id'] ?? '', 'status' => $t['status'] ?? 'running', 'user' => $t['user'] ?? ''];
                        }
                    } catch (\Throwable $e) { $r['notes'][] = "tasks {$n['node']}: " . $e->getMessage(); }
                }
                if (!$readable) $r['notes'][] = 'อ่านรายการ backup ไม่ได้เลย — สถานะของแต่ละเครื่องเป็น unknown (ไม่ได้แปลว่าไม่มี backup)';
                if (!$r['recent_tasks']) $r['notes'][] = 'ไม่เห็นงาน vzdump — ยังไม่เคยรัน หรือ token ไม่มีสิทธิ์ Sys.Audit บน /nodes/<node>';
                $r['summary'] = ['guests' => count($r['guests']),
                    'ok' => count(array_filter($r['guests'], fn($g) => $g['state'] === 'ok')),
                    'stale' => count(array_filter($r['guests'], fn($g) => $g['state'] === 'stale')),
                    'none' => count(array_filter($r['guests'], fn($g) => $g['state'] === 'none')),
                    'unknown' => count(array_filter($r['guests'], fn($g) => $g['state'] === 'unknown')),
                    'failed_tasks' => count(array_filter($r['recent_tasks'], fn($t) => !in_array($t['status'], ['OK', 'running'], true)))];
            } catch (\Throwable $e) {
                $r['error'] = $e->getMessage();
            }
            $out[] = $r;
        }
        return $out;
    }

    private function type(array $a): string { return ($a['type'] ?? 'qemu') === 'lxc' ? 'lxc' : 'qemu'; }

    // ------------------------------------------------------------------
    // รันคำสั่งใน LXC: Proxmox API ไม่มี exec ของ LXC จึง SSH เข้าเครื่อง Proxmox แล้วสั่ง `pct exec`
    // ------------------------------------------------------------------

    /** คำสั่งอ่านอย่างเดียว */
    public const CT_CHECKS = [
        'upgradable' => 'if command -v apt-get >/dev/null; then apt-get update -qq >/dev/null 2>&1; apt list --upgradable 2>/dev/null;'
                      . ' elif command -v dnf >/dev/null; then echo "== security =="; dnf -q updateinfo list --security 2>/dev/null; echo "== all =="; dnf -q check-update; [ $? -le 100 ];'
                      . ' elif command -v apk >/dev/null; then apk update -q && apk list -u; else echo "unsupported package manager"; exit 2; fi',
        'disk'       => 'df -h -x tmpfs -x devtmpfs',
        'uptime'     => 'uptime; free -h',
        'os'         => 'cat /etc/os-release',
        'failed'     => 'systemctl --failed --no-pager',
    ];

    /** คำสั่งที่แก้ไขระบบ ({svc} = ชื่อ service ที่ตรวจรูปแบบแล้ว) */
    public const CT_ACTIONS = [
        // รองรับ Debian/Ubuntu (apt), Rocky/Alma/Fedora (dnf), Alpine (apk) — ตรวจเองในแต่ละ container
        'apt_upgrade'      => 'if command -v apt-get >/dev/null; then export DEBIAN_FRONTEND=noninteractive; apt-get update && apt-get -y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold upgrade;'
                            . ' elif command -v dnf >/dev/null; then dnf -y upgrade;'
                            . ' elif command -v apk >/dev/null; then apk update && apk upgrade; else echo "unsupported package manager"; exit 2; fi',
        'security_upgrade' => 'if command -v apt-get >/dev/null; then export DEBIAN_FRONTEND=noninteractive; apt-get update && apt-get install -y unattended-upgrades && unattended-upgrade -v;'
                            . ' elif command -v dnf >/dev/null; then dnf -y upgrade --security;'
                            . ' else echo "security-only upgrade not supported here; use apt_upgrade"; exit 2; fi',
        'restart_service'  => 'systemctl restart {svc} && systemctl --no-pager status {svc} | head -n 5',
    ];

    /** POSIX single-quote สำหรับ shell ฝั่ง Proxmox */
    private static function sq(string $s): string
    {
        return "'" . str_replace("'", "'\\''", $s) . "'";
    }

    /** รัน `pct exec <vmid> -- sh -c '<cmd>'` ผ่าน SSH */
    /** รันคำสั่งบนเครื่อง Proxmox ผ่าน SSH (key เท่านั้น ไม่ถามรหัสผ่าน) */
    public static function ssh(array $h, string $root, string $remote, int $timeout): array
    {
        if ($h['ssh_key'] === '') throw new \RuntimeException('ยังไม่ได้ตั้ง SSH key ของเครื่องนี้ (หน้า admin > Proxmox > แก้ไข)');
        if (!is_file($h['ssh_key'])) throw new \RuntimeException("ไม่พบไฟล์ SSH key: {$h['ssh_key']}");
        if (!\Mcp\Admin\Env::procAvailable()) throw new \RuntimeException('proc_open ถูกปิดใน php.ini จึงใช้ SSH ไม่ได้');
        $target = $h['ssh'] !== '' ? $h['ssh'] : 'root@' . parse_url($h['url'], PHP_URL_HOST);
        if (!preg_match('/^[A-Za-z0-9._-]+@[A-Za-z0-9.:_-]+$/', $target)) throw new \InvalidArgumentException('ค่า SSH ต้องเป็น user@host');
        @set_time_limit($timeout + 30);
        return \Mcp\Admin\Env::run(['ssh', '-i', $h['ssh_key'], '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=8', '-o', 'LogLevel=ERROR',
            '-o', 'StrictHostKeyChecking=accept-new', '-o', 'UserKnownHostsFile=' . $root . '/logs/known_hosts',
            $target, $remote], $timeout);
    }

    public function ctExec(string $host, int $vmid, string $cmd, int $timeout): array
    {
        if ($vmid < 100) throw new \InvalidArgumentException('vmid ไม่ถูกต้อง');
        $r = self::ssh($this->hosts[$host], $this->c->root, 'pct exec ' . $vmid . ' -- sh -c ' . self::sq($cmd), $timeout);
        return ['host' => $host, 'vmid' => $vmid, 'exit_code' => $r['code'], 'ok' => $r['code'] === 0 && !$r['timeout'],
                'output' => $r['timeout'] ? "หมดเวลา ($timeout วินาที) — คำสั่งอาจยังทำงานต่อใน container\n" . $r['out'] : $r['out']];
    }

    /** สร้าง LXC: ดู template ที่มี แล้วสร้างผ่าน API (POST /nodes/{node}/lxc) */
    public function lxcCreateTools(): array
    {
        $names = implode(', ', array_keys($this->hosts)) ?: '(ยังไม่ได้ตั้งค่า)';
        $host = ['host' => ['string', "ชื่อเครื่อง Proxmox: $names (มีเครื่องเดียวไม่ต้องระบุ)", false]];
        $id = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/';
        return [
            ['name' => 'pve_lxc_templates', 'write' => false,
             'description' => 'รายการ template ของ LXC ที่ดาวน์โหลดไว้บน storage (ใช้เป็นค่า template ของ pve_create_lxc)',
             'params' => $host + ['node' => ['string', 'ชื่อ node', true], 'storage' => ['string', 'storage ที่เก็บ template (ค่าเริ่มต้น local)', false]],
             'fn' => function ($a) use ($id) {
                 $st = (string)($a['storage'] ?? 'local');
                 if (!preg_match($id, $st)) throw new \InvalidArgumentException('ชื่อ storage ไม่ถูกต้อง');
                 $rows = $this->get($this->pick($a), sprintf('/nodes/%s/storage/%s/content?content=vztmpl', rawurlencode($a['node']), rawurlencode($st)));
                 return array_map(fn($r) => ['template' => $r['volid'] ?? '', 'size_mb' => round(($r['size'] ?? 0) / 1048576)], (array)$rows);
             }],
            ['name' => 'pve_create_lxc', 'write' => true,
             'description' => 'สร้าง LXC container ใหม่ (unprivileged, nesting เปิด) — ดู template ด้วย pve_lxc_templates ก่อน; ไม่ระบุ vmid = ใช้เลขว่างถัดไป',
             'params' => $host + [
                 'node' => ['string', 'ชื่อ node', true],
                 'hostname' => ['string', 'ชื่อเครื่อง (a-z0-9-)', true],
                 'template' => ['string', 'เช่น local:vztmpl/debian-12-standard_12.7-1_amd64.tar.zst', true],
                 'vmid' => ['integer', 'VMID (ไม่ระบุ = เลขว่างถัดไป)', false],
                 'cores' => ['integer', 'จำนวน CPU core (ค่าเริ่มต้น 1)', false],
                 'memory' => ['integer', 'RAM MB (ค่าเริ่มต้น 512)', false],
                 'swap' => ['integer', 'swap MB (ค่าเริ่มต้น 512)', false],
                 'disk_gb' => ['integer', 'ขนาดดิสก์ GB (ค่าเริ่มต้น 8)', false],
                 'storage' => ['string', 'storage ของ rootfs (ค่าเริ่มต้น local-lvm)', false],
                 'bridge' => ['string', 'network bridge (ค่าเริ่มต้น vmbr0)', false],
                 'ip' => ['string', 'dhcp หรือ IP/CIDR เช่น 192.168.1.50/24 (ค่าเริ่มต้น dhcp)', false],
                 'gateway' => ['string', 'gateway เมื่อใช้ IP คงที่', false],
                 'vlan' => ['integer', 'VLAN tag (ไม่บังคับ)', false],
                 'password' => ['string', 'รหัสผ่าน root ของ container (อย่างน้อย 8 ตัว) — ใส่อย่างใดอย่างหนึ่งกับ ssh_public_key', false],
                 'ssh_public_key' => ['string', 'SSH public key สำหรับ root', false],
                 'start' => ['boolean', 'เปิดเครื่องหลังสร้าง (ค่าเริ่มต้น true)', false],
             ],
             'fn' => function ($a) use ($id) {
                 $hn = $this->pick($a);
                 $hostname = (string)$a['hostname'];
                 if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/i', $hostname)) throw new \InvalidArgumentException('hostname ใช้ได้เฉพาะ a-z 0-9 -');
                 $tpl = (string)$a['template'];
                 if (!preg_match('#^[A-Za-z0-9_.-]+:vztmpl/[A-Za-z0-9_.+-]+$#', $tpl)) throw new \InvalidArgumentException('template ต้องเป็นแบบ storage:vztmpl/ไฟล์ (ดูจาก pve_lxc_templates)');
                 $storage = (string)($a['storage'] ?? 'local-lvm');
                 $bridge = (string)($a['bridge'] ?? 'vmbr0');
                 if (!preg_match($id, $storage) || !preg_match('/^[A-Za-z0-9_.-]{1,16}$/', $bridge)) throw new \InvalidArgumentException('storage/bridge ไม่ถูกต้อง');
                 $int = fn($k, $def, $min, $max) => max($min, min($max, (int)($a[$k] ?? $def)));
                 $ip = (string)($a['ip'] ?? 'dhcp');
                 $net = 'name=eth0,bridge=' . $bridge;
                 if ($ip === 'dhcp') {
                     $net .= ',ip=dhcp';
                 } else {
                     [$addr, $cidr] = array_pad(explode('/', $ip, 2), 2, '');
                     if (!filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !ctype_digit($cidr) || (int)$cidr > 32) throw new \InvalidArgumentException('ip ต้องเป็น dhcp หรือ IP/CIDR เช่น 192.168.1.50/24');
                     $net .= ',ip=' . $ip;
                     if (!empty($a['gateway'])) {
                         if (!filter_var($a['gateway'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new \InvalidArgumentException('gateway ไม่ถูกต้อง');
                         $net .= ',gw=' . $a['gateway'];
                     }
                 }
                 if (isset($a['vlan'])) $net .= ',tag=' . $int('vlan', 1, 1, 4094);
                 $pw = (string)($a['password'] ?? '');
                 $key = trim((string)($a['ssh_public_key'] ?? ''));
                 if ($pw === '' && $key === '') throw new \InvalidArgumentException('ต้องใส่ password หรือ ssh_public_key อย่างน้อยหนึ่งอย่าง');
                 if ($pw !== '' && strlen($pw) < 8) throw new \InvalidArgumentException('password ต้องยาวอย่างน้อย 8 ตัว');
                 if ($key !== '' && !preg_match('#^(ssh-(ed25519|rsa)|ecdsa-sha2-nistp\d+) [A-Za-z0-9+/=]+( [^\r\n]*)?$#', $key)) throw new \InvalidArgumentException('ssh_public_key ไม่ถูกต้อง');

                 $api = $this->api($hn);
                 $vmid = isset($a['vmid']) ? (int)$a['vmid'] : (int)($api->request('GET', '/cluster/nextid')['data'] ?? 0);
                 if ($vmid < 100) throw new \InvalidArgumentException('vmid ไม่ถูกต้อง');
                 $body = ['vmid' => $vmid, 'hostname' => $hostname, 'ostemplate' => $tpl,
                          'cores' => $int('cores', 1, 1, 64), 'memory' => $int('memory', 512, 64, 262144), 'swap' => $int('swap', 512, 0, 262144),
                          'rootfs' => $storage . ':' . $int('disk_gb', 8, 1, 4096), 'net0' => $net,
                          'unprivileged' => 1, 'features' => 'nesting=1', 'onboot' => 1,
                          'start' => ($a['start'] ?? true) ? 1 : 0];
                 if ($pw !== '') $body['password'] = $pw;
                 if ($key !== '') $body['ssh-public-keys'] = $key;
                 $task = $api->request('POST', '/nodes/' . rawurlencode($a['node']) . '/lxc', $body, true)['data'] ?? null;
                 return ['host' => $hn, 'vmid' => $vmid, 'hostname' => $hostname, 'net0' => $net, 'task' => $task,
                         'note' => 'Proxmox กำลังสร้างเบื้องหลัง (ประมาณ 10–60 วินาที) ตรวจด้วย pve_guest_status type=lxc'];
             }],
        ];
    }

    /** tool สำหรับรันคำสั่งใน LXC (ต่อท้ายรายการ tools()) */
    public function ctTools(): array
    {
        $names = implode(', ', array_keys($this->hosts)) ?: '(ยังไม่ได้ตั้งค่า)';
        $base = ['host' => ['string', "ชื่อเครื่อง Proxmox: $names (มีเครื่องเดียวไม่ต้องระบุ)", false],
                 'vmid' => ['integer', 'VMID ของ LXC container', true]];
        $allowFree = (bool)$this->c->get('PVE_ALLOW_EXEC', false);
        $actions = implode(' | ', array_keys(self::CT_ACTIONS)) . ($allowFree ? ' | command' : '');
        return [
            ['name' => 'pve_ct_check', 'write' => false,
             'description' => 'ตรวจสถานะภายใน LXC container (รัน pct exec ผ่าน SSH): upgradable = แพ็กเกจที่อัปเดตได้, disk, uptime, os, failed = service ที่ล้มเหลว',
             'params' => $base + ['check' => ['string', implode(' | ', array_keys(self::CT_CHECKS)), true]],
             'fn' => function ($a) {
                 $cmd = self::CT_CHECKS[$a['check'] ?? ''] ?? throw new \InvalidArgumentException('check ต้องเป็น: ' . implode(', ', array_keys(self::CT_CHECKS)));
                 return $this->ctExec($this->pick($a), (int)$a['vmid'], $cmd, 120);
             }],
            ['name' => 'pve_ct_run', 'write' => true,
             'description' => 'สั่งงานภายใน LXC container (pct exec ผ่าน SSH): apt_upgrade = อัปเดตแพ็กเกจทั้งหมด (ตรวจ apt/dnf/apk ให้เอง), security_upgrade = เฉพาะแพตช์ความปลอดภัย (apt/dnf), restart_service'
                . ($allowFree ? ', command = รันคำสั่งที่กำหนดเอง' : '') . ' — ควรสร้าง snapshot ด้วย pve_snapshot ก่อนอัปเดต',
             'params' => $base + ['action' => ['string', $actions, true],
                                  'service' => ['string', 'ชื่อ service (เมื่อ action=restart_service)', false]]
                                + ($allowFree ? ['command' => ['string', 'คำสั่ง shell (เมื่อ action=command)', false]] : []),
             'fn' => function ($a) use ($allowFree) {
                 $act = (string)($a['action'] ?? '');
                 if ($act === 'command') {
                     if (!$allowFree) throw new \InvalidArgumentException('ไม่อนุญาตคำสั่งอิสระ (ตั้ง PVE_ALLOW_EXEC=true ใน config.php เพื่อเปิด)');
                     $cmd = trim((string)($a['command'] ?? ''));
                     if ($cmd === '') throw new \InvalidArgumentException('ต้องระบุ command');
                 } else {
                     $cmd = self::CT_ACTIONS[$act] ?? throw new \InvalidArgumentException('action ต้องเป็น: ' . implode(', ', array_keys(self::CT_ACTIONS)));
                     if (str_contains($cmd, '{svc}')) {
                         $svc = (string)($a['service'] ?? '');
                         if (!preg_match('/^[A-Za-z0-9@._-]{1,80}$/', $svc)) throw new \InvalidArgumentException('ชื่อ service ไม่ถูกต้อง');
                         $cmd = str_replace('{svc}', $svc, $cmd);
                     }
                 }
                 return $this->ctExec($this->pick($a), (int)$a['vmid'], $cmd, 600);
             }],
        ];
    }
}
