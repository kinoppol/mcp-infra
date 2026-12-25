<?php
namespace Mcp;

use Mcp\Tools\{Proxmox, Radius, Pfsense, Omada, Unifi, Mikrotik, CiscoSg, Diagnose};

final class Server
{
    const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
    /** ชนิดอุปกรณ์ที่ admin มอบหมายให้ผู้ใช้ได้: id => [ชื่อ, prefix ของ tool] (prefix ยาวก่อน) */
    public const DEVICE_TYPES = [
        'pve' => ['Proxmox VE', 'pve_'], 'pf' => ['pfSense', 'pf_'], 'mt' => ['MikroTik', 'mt_'], 'sg' => ['Cisco SG', 'sg_'],
        'omada' => ['TP-Link Omada', 'omada_'], 'unifi_cloud' => ['UniFi Site Manager (cloud)', 'unifi_cloud_'], 'unifi' => ['UniFi', 'unifi_'],
        'radius' => ['FreeRADIUS', 'radius_'],
    ];
    /** @var array<string, array{def: array, fn: callable, write: bool}> */
    private array $tools = [];
    /** config ที่ module ใช้ — ถูกจำกัดเหลือเฉพาะเครื่องที่ได้รับมอบหมาย */
    private Config $mcfg;

    /** @param ?array $user ผู้เรียก (Access principal) — null = ภายในระบบ/CLI ไม่จำกัดบทบาท */
    public function __construct(private Config $cfg, private ?array $user = null)
    {
        $off = array_flip((array)$cfg->get('DISABLED_TOOLS', []));
        $canWrite = !$cfg->get('READ_ONLY') && Access::canWrite($user);
        $scoped = isset($user['devices']) && is_array($user['devices']);
        $this->mcfg = $scoped ? self::scoped($cfg, $user['devices']) : $cfg;
        $have = $scoped ? self::devices($this->mcfg) : null;
        foreach (self::modules($this->mcfg) as $module) {
            foreach ($module->tools() as $t) {
                if ($t['write'] && !$canWrite) continue;   // READ_ONLY หรือบทบาท viewer
                if ($have !== null && !self::toolAllowed($t['name'], $have)) continue;   // ไม่มีเครื่องชนิดนี้ที่ได้รับมอบหมาย
                if (isset($off[$t['name']])) continue;   // ปิดไว้ที่หน้า admin › เปิด/ปิด tool
                $this->tools[$t['name']] = [
                    'def' => ['name' => $t['name'], 'description' => $t['description'],
                              'inputSchema' => self::schema($t['params'] ?? [], $t['write'])],
                    'fn' => $t['fn'], 'write' => $t['write'], 'preview' => $t['preview'] ?? null,
                ];
            }
        }
    }

    /** @return array<string, object> ชื่อกลุ่ม => module */
    public static function modules(Config $cfg): array
    {
        return ['Proxmox VE' => new Proxmox($cfg), 'FreeRADIUS' => new Radius($cfg), 'pfSense' => new Pfsense($cfg),
            'TP-Link Omada' => new Omada($cfg), 'UniFi' => new Unifi($cfg), 'MikroTik' => new Mikrotik($cfg), 'Cisco SG' => new CiscoSg($cfg), 'วินิจฉัย' => new Diagnose($cfg)];
    }

    /** อุปกรณ์ทั้งหมดใน config: ชนิด => รายชื่อเครื่อง */
    public static function devices(Config $c): array
    {
        return [
            'pve' => array_keys(Proxmox::hosts($c)), 'pf' => array_keys(Pfsense::hosts($c)), 'mt' => array_keys(Mikrotik::hosts($c)), 'sg' => array_keys(CiscoSg::hosts($c)),
            'omada' => array_keys(Omada::hosts($c)), 'unifi_cloud' => (string)$c->get('UNIFI_SITE_MANAGER_KEY', '') !== '' ? ['cloud'] : [],
            'unifi' => array_keys(Unifi::hosts($c)),
            'radius' => (string)$c->get('DB_HOST', '') !== '' && !$c->get('RADIUS_DENIED') ? ['db'] : [],
        ];
    }

    /** config ที่เหลือเฉพาะเครื่องใน $allow (ชนิด => รายชื่อ) — เครื่องอื่นเหมือนไม่มีอยู่ */
    public static function scoped(Config $c, array $allow): Config
    {
        $keep = fn(string $key, string $t) => array_intersect_key((array)$c->get($key, []), array_flip(array_map('strval', $allow[$t] ?? [])));
        $has = fn(string $t, string $n) => in_array($n, $allow[$t] ?? [], true);
        $o = ['PVE_HOSTS' => $keep('PVE_HOSTS', 'pve'), 'PFSENSE_HOSTS' => $keep('PFSENSE_HOSTS', 'pf'), 'MIKROTIK_HOSTS' => $keep('MIKROTIK_HOSTS', 'mt'), 'CISCO_SWITCHES' => $keep('CISCO_SWITCHES', 'sg'),
            'OMADA_CONTROLLERS' => $keep('OMADA_CONTROLLERS', 'omada'), 'UNIFI_CONSOLES' => $keep('UNIFI_CONSOLES', 'unifi')];
        if (!$has('pve', 'default')) $o['PVE_URL'] = '';        // ค่าเดิมแบบเครื่องเดียว (ชื่อ default)
        if (!$has('pf', 'default')) $o['PFSENSE_URL'] = '';
        if (!$has('unifi_cloud', 'cloud')) $o['UNIFI_SITE_MANAGER_KEY'] = '';
        if (!$has('radius', 'db')) $o['RADIUS_DENIED'] = true;
        return $c->with($o);
    }

    /** tool นี้ใช้ได้ไหมเมื่อมีเครื่องตาม $have */
    private static function toolAllowed(string $name, array $have): bool
    {
        if ($name === 'wifi_find_client' || $name === 'wifi_rf_overview') return (bool)($have['omada'] || $have['unifi']);
        if ($name === 'diagnose_user') return (bool)$have['radius'];   // เริ่มจากบัญชีใน RADIUS
        foreach (self::DEVICE_TYPES as $t => [, $prefix]) if (str_starts_with($name, $prefix)) return (bool)$have[$t];
        return true;   // tool วินิจฉัยรวม ใช้เฉพาะระบบที่เข้าถึงได้อยู่แล้ว
    }

    /** config ที่ module ใช้ (จำกัดตามการมอบหมายแล้ว) */
    public function config(): Config
    {
        return $this->mcfg;
    }

    /** ทุก tool (รวมที่ปิดไว้) สำหรับหน้า admin: กลุ่ม => [[name, description, write]] */
    public static function catalog(Config $cfg): array
    {
        $out = [];
        foreach (self::modules($cfg) as $g => $m) foreach ($m->tools() as $t) $out[$g][] = ['name' => $t['name'], 'description' => $t['description'], 'write' => $t['write']];
        return $out;
    }

    /** รายการ tool สำหรับผู้ช่วย AI ในหน้าเว็บ (ตัด confirm ออก — หน้าเว็บขออนุมัติจากผู้ใช้เอง) */
    public function aiTools(): array
    {
        $out = [];
        foreach ($this->tools as $name => $t) {
            $s = $t['def']['inputSchema'];
            if (is_array($s['properties'])) unset($s['properties']['confirm']);
            if (empty((array)$s['properties'])) $s['properties'] = new \stdClass();
            $out[] = ['name' => $name, 'description' => $t['def']['description'], 'schema' => $s, 'write' => $t['write']];
        }
        return $out;
    }

    public function isWrite(string $name): bool
    {
        return (bool)($this->tools[$name]['write'] ?? false);
    }

    /** เรียก tool โดยตรง (ใช้หลังผู้ใช้อนุมัติแล้วสำหรับ tool ที่แก้ไขระบบ) → ['text' => JSON, 'isError' => bool] */
    public function callTool(string $name, array $args, bool $approved): array
    {
        if ($this->isWrite($name)) { if ($approved) $args['confirm'] = true; else unset($args['confirm']); }
        try {
            $r = $this->call(['name' => $name, 'arguments' => $args]);
        } catch (RpcError $e) {
            return ['text' => json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE), 'isError' => true];
        }
        return ['text' => $r['content'][0]['text'] ?? '', 'isError' => (bool)$r['isError']];
    }

    /** params: ['vmid' => ['integer', 'คำอธิบาย', required?]] */
    private static function schema(array $params, bool $write): array
    {
        $props = []; $req = [];
        foreach ($params as $name => [$type, $desc, $required]) {
            $props[$name] = ['type' => $type, 'description' => $desc];
            if ($required) $req[] = $name;
        }
        if ($write) $props['confirm'] = ['type' => 'boolean', 'description' => 'ต้องเป็น true จึงจะทำจริง (เรียกครั้งแรกโดยไม่ใส่เพื่อดูตัวอย่าง)'];
        $s = ['type' => 'object', 'properties' => $props ?: new \stdClass()];
        if ($req) $s['required'] = $req;
        return $s;
    }

    public function dispatch(array $msg): ?array
    {
        if (!isset($msg['method'])) return null;              // response จาก client
        $id = $msg['id'] ?? null;
        $isNotification = !array_key_exists('id', $msg);
        try {
            $result = match ($msg['method']) {
                'initialize' => $this->initialize($msg['params'] ?? []),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => array_values(array_map(fn($t) => $t['def'], $this->tools))],
                'tools/call' => $this->call($msg['params'] ?? []),
                default => $isNotification ? null : throw new RpcError(-32601, 'Method not found: ' . $msg['method']),
            };
        } catch (RpcError $e) {
            return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $e->getCode(), 'message' => $e->getMessage()]];
        }
        return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function initialize(array $p): array
    {
        $v = $p['protocolVersion'] ?? self::PROTOCOL_VERSIONS[0];
        return [
            'protocolVersion' => in_array($v, self::PROTOCOL_VERSIONS, true) ? $v : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'infra-mcp-php', 'version' => '1.0.0'],
            'instructions' => 'จัดการ Proxmox VE, FreeRADIUS, pfSense, MikroTik (router/สวิตช์) และ WiFi controller (TP-Link Omada, UniFi). Tool ที่แก้ไขระบบต้องส่ง confirm=true หลังได้รับการยืนยันจากผู้ใช้.',
        ];
    }

    private function call(array $p): array
    {
        $name = $p['name'] ?? '';
        $args = $p['arguments'] ?? [];
        if (!isset($this->tools[$name])) throw new RpcError(-32602, "Unknown tool: $name");
        $t = $this->tools[$name];
        try {
            if ($t['write'] && empty($args['confirm'])) {
                $shown = $args; if (isset($shown['password'])) $shown['password'] = '******';
                $data = ['preview' => true, 'message' => "จะเรียก $name ด้วยค่า " . json_encode($shown, JSON_UNESCAPED_UNICODE) . ' — ยืนยันกับผู้ใช้แล้วเรียกซ้ำด้วย confirm=true'];
                if ($t['preview']) $data['plan'] = ($t['preview'])($args);   // แผนจริง (อ่านอย่างเดียว): เครื่องไหนเปลี่ยนค่าอะไร จาก → เป็น
            } else {
                $data = ($t['fn'])($args);
                if ($t['write']) Audit::log($this->cfg, $name, $args, 'ok', $this->user);
            }
            $isError = false;
        } catch (\Throwable $e) {
            $data = ['error' => $e->getMessage()];
            $isError = true;
            if ($t['write']) Audit::log($this->cfg, $name, $args, 'error: ' . $e->getMessage(), $this->user);
        }
        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'isError' => $isError,
        ];
    }
}
