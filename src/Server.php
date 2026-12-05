<?php
namespace Mcp;

use Mcp\Tools\{Proxmox, Radius, Pfsense, Omada, Unifi, Diagnose};

final class Server
{
    const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
    /** @var array<string, array{def: array, fn: callable, write: bool}> */
    private array $tools = [];

    public function __construct(private Config $cfg)
    {
        $off = array_flip((array)$cfg->get('DISABLED_TOOLS', []));
        foreach (self::modules($cfg) as $module) {
            foreach ($module->tools() as $t) {
                if ($t['write'] && $cfg->get('READ_ONLY')) continue;
                if (isset($off[$t['name']])) continue;   // ปิดไว้ที่หน้า admin › เปิด/ปิด tool
                $this->tools[$t['name']] = [
                    'def' => ['name' => $t['name'], 'description' => $t['description'],
                              'inputSchema' => self::schema($t['params'] ?? [], $t['write'])],
                    'fn' => $t['fn'], 'write' => $t['write'],
                ];
            }
        }
    }

    /** @return array<string, object> ชื่อกลุ่ม => module */
    public static function modules(Config $cfg): array
    {
        return ['Proxmox VE' => new Proxmox($cfg), 'FreeRADIUS' => new Radius($cfg), 'pfSense' => new Pfsense($cfg),
            'TP-Link Omada' => new Omada($cfg), 'UniFi' => new Unifi($cfg), 'วินิจฉัย' => new Diagnose($cfg)];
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
            'instructions' => 'จัดการ Proxmox VE, FreeRADIUS, pfSense และ WiFi controller (TP-Link Omada, UniFi). Tool ที่แก้ไขระบบต้องส่ง confirm=true หลังได้รับการยืนยันจากผู้ใช้.',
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
            } else {
                $data = ($t['fn'])($args);
                if ($t['write']) Audit::log($this->cfg, $name, $args, 'ok');
            }
            $isError = false;
        } catch (\Throwable $e) {
            $data = ['error' => $e->getMessage()];
            $isError = true;
            if ($t['write']) Audit::log($this->cfg, $name, $args, 'error: ' . $e->getMessage());
        }
        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]],
            'isError' => $isError,
        ];
    }
}
