<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\{Config, Server};

/** วนรอบสนทนา: ส่งให้โมเดล → รัน tool → ส่งผลกลับ; tool ที่แก้ไขระบบหยุดรอผู้ใช้อนุมัติ */
final class AiAgent
{
    private const MAX_STEPS = 30;   // ไล่รีสตาร์ททีละตัว (สั่ง + รอ) ใช้หลายรอบ
    private const MAX_TOOL_TEXT = 20000;
    private Server $server;
    /** @var ?\Closure(array $event):void แจ้งความคืบหน้าระหว่างทำงาน (หน้าเว็บแสดง กำลังคิด / กำลังเรียก tool) */
    public ?\Closure $progress = null;

    /** @param \Closure(string $action, string $detail, string $output):void $log */
    public function __construct(private AiStore $ai, private Config $cfg, private \Closure $log)
    {
        $this->server = new Server($cfg);
    }

    private function emit(array $e): void
    {
        if ($this->progress) ($this->progress)($e);
    }

    /** ระบบที่ตั้งค่าไว้จริง: prefix ของ tool => รายชื่อเครื่อง */
    private function configured(): array
    {
        $c = $this->cfg;
        return [
            'pve_' => array_keys(\Mcp\Tools\Proxmox::hosts($c)),
            'pf_' => array_keys(\Mcp\Tools\Pfsense::hosts($c)),
            'omada_' => array_keys(\Mcp\Tools\Omada::hosts($c)),
            'unifi_cloud_' => (string)$c->get('UNIFI_SITE_MANAGER_KEY', '') !== '' ? ['cloud'] : [],
            'unifi_' => array_keys(\Mcp\Tools\Unifi::hosts($c)),
            'radius_' => (string)$c->get('DB_HOST', '') !== '' ? ['db'] : [],
        ];
    }

    /** ส่งเฉพาะ tool ของระบบที่ตั้งค่าไว้ (ลด token และกันโมเดลเรียก tool ของระบบที่ไม่มี) */
    private function toolsForModel(): array
    {
        $conf = $this->configured();
        $wifi = $conf['omada_'] || $conf['unifi_'];
        return array_values(array_filter($this->server->aiTools(), function ($t) use ($conf, $wifi) {
            $n = $t['name'];
            if ($n === 'wifi_find_client') return $wifi;
            foreach ($conf as $prefix => $names) if (str_starts_with($n, $prefix)) return (bool)$names;
            return true;
        }));
    }

    private function system(): string
    {
        return "คุณคือผู้ช่วยดูแลระบบโครงสร้างพื้นฐานขององค์กร (Proxmox VE, FreeRADIUS, pfSense, WiFi controller TP-Link Omada / UniFi) ตอบเป็นภาษาไทย กระชับ ชัดเจน\n"
            . "- ใช้ tool เพื่อดูข้อมูลจริงก่อนตอบเสมอ อย่าเดาสถานะระบบ\n"
            . "- tool ที่แก้ไขระบบ ระบบหน้าเว็บจะขออนุมัติจากผู้ใช้ให้เองก่อนรัน ไม่ต้องส่งพารามิเตอร์ confirm และไม่ต้องถามยืนยันซ้ำในข้อความ\n"
            . "- ก่อนอัปเดตหรือแก้ไข container/VM ที่สำคัญ ให้เสนอ snapshot ก่อน\n"
            . "- ถ้า tool ล้มเหลว ให้อธิบายสาเหตุและวิธีแก้ อย่าลองซ้ำแบบเดิมหลายครั้ง\n"
            . "- หลังสั่งรีสตาร์ท/อัปเดต/power-cycle อุปกรณ์ ให้เรียก tool *_wait_device รอจนกลับมาออนไลน์ก่อนสรุปหรือไปตัวถัดไป อย่าเช็กสถานะทันทีแล้วสรุปว่าค้าง — ถ้า wait หมดเวลา ค่อยรายงานและเสนอทางเลือก\n"
            . "- การตั้งค่าและสถานะระบบเปลี่ยนได้ตลอด: ทุกครั้งที่ผู้ใช้ถามเรื่องสถานะ ให้เรียก tool ใหม่ อย่าคัดลอกคำตอบหรือ error เดิมจากข้อความก่อนหน้าในห้องนี้\n"
            . "- ระบบที่ตั้งค่าไว้ (ใช้เฉพาะ tool ของระบบเหล่านี้ ถ้าผู้ใช้ถามถึงระบบที่ไม่มี ให้บอกว่ายังไม่ได้ตั้งค่า):\n" . $this->inventory()
            . '- วันที่ปัจจุบัน: ' . date('Y-m-d');
    }

    private function inventory(): string
    {
        $label = ['pve_' => 'Proxmox VE (host)', 'pf_' => 'pfSense (host)', 'omada_' => 'TP-Link Omada (controller)',
            'unifi_' => 'UniFi Network (console) — คำว่า site / AP / WiFi / สวิตช์ ส่วนใหญ่หมายถึง UniFi ใช้ unifi_sites ดูชื่อ site', 'unifi_cloud_' => 'UniFi Site Manager (cloud)', 'radius_' => 'FreeRADIUS'];
        $out = '';
        foreach ($this->configured() as $k => $names) {
            if (!$names) continue;
            $out .= '  • ' . $label[$k] . (in_array($k, ['radius_', 'unifi_cloud_'], true) ? '' : ': ' . implode(', ', $names)) . "\n";
        }
        return $out ?: "  • (ยังไม่ได้ตั้งค่าระบบใด)\n";
    }

    /** ส่งข้อความใหม่ของผู้ใช้ */
    public function send(array $chat, string $text, bool $useTools): array
    {
        if ($chat['pending']) throw new \RuntimeException('มีคำขออนุมัติค้างอยู่ — กดอนุมัติหรือไม่อนุมัติก่อน');
        $first = $this->ai->addMessage($chat['id'], ['role' => 'user', 'text' => $text]);
        return $this->loop($chat, $useTools, $first);
    }

    /** ผู้ใช้ตัดสินใจคำขออนุมัติ: $decisions = [call_id => bool] */
    public function resolve(array $chat, array $decisions): array
    {
        $p = $chat['pending'] ?? throw new \RuntimeException('ไม่มีคำขอที่รออนุมัติ');
        $results = [];
        foreach ($p['calls'] as $c) {
            $isWrite = $this->server->isWrite($c['name']);
            if ($isWrite && empty($decisions[$c['id']])) {
                $results[] = ['id' => $c['id'], 'name' => $c['name'], 'text' => '{"error":"ผู้ใช้ไม่อนุมัติให้รันคำสั่งนี้"}', 'is_error' => true, 'denied' => true];
                ($this->log)('ai_tool_denied', $c['name'], json_encode($c['args'], JSON_UNESCAPED_UNICODE));
                continue;
            }
            $results[] = $this->exec($c, $isWrite);
        }
        $first = $this->ai->addMessage($chat['id'], ['role' => 'tool', 'results' => $results]);
        $this->ai->updateChat($chat['id'], ['pending' => null]);
        $chat['pending'] = null;
        return $this->loop($chat, (bool)$p['use_tools'], $first);
    }

    private function exec(array $c, bool $isWrite): array
    {
        $r = $this->server->callTool($c['name'], $c['args'], $isWrite);
        $text = $r['text'];
        if (mb_strlen($text) > self::MAX_TOOL_TEXT) $text = mb_substr($text, 0, self::MAX_TOOL_TEXT) . "\n…(ตัดผลลัพธ์ที่ยาวเกิน)";
        if ($isWrite) ($this->log)('ai_tool_run', $c['name'] . ($r['isError'] ? ' (error)' : ''), json_encode($c['args'], JSON_UNESCAPED_UNICODE) . "\n" . $text);
        return ['id' => $c['id'], 'name' => $c['name'], 'text' => $text, 'is_error' => $r['isError']];
    }

    private function loop(array $chat, bool $useTools, int $firstNewId): array
    {
        @set_time_limit(600);
        $model = $this->ai->modelForChat((int)$chat['model_ref']) ?? throw new \RuntimeException('โมเดลของห้องนี้ถูกปิดหรือถูกลบ — เลือกโมเดลใหม่');
        $client = new AiClient($model['kind'], $model['base_url'], $model['api_key'], $model['preset']);
        $tools = $useTools ? array_map(fn($t) => ['name' => $t['name'], 'description' => $t['description'], 'schema' => $t['schema']], $this->toolsForModel()) : [];
        $pending = null;
        $error = null;

        for ($i = 0; $i < self::MAX_STEPS; $i++) {
            $this->emit(['type' => 'thinking', 'step' => $i + 1]);
            try {
                $r = $client->chat($model['model_id'], $this->system(), $this->ai->messages($chat['id']), $tools);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
                break;
            }
            $am = ['role' => 'assistant', 'text' => $r['text'], 'calls' => $r['calls'], 'raw' => $r['raw'],
                'usage' => $r['usage'], 'model' => $model['provider'] . ' / ' . $model['model_id']];
            $am['id'] = $this->ai->addMessage($chat['id'], $am);
            $this->emit(['type' => 'message', 'message' => self::present([$am])[0]]);
            $this->ai->updateChat($chat['id'], ['tokens' => $r['usage']]);
            if (!$r['calls']) break;

            if (array_filter($r['calls'], fn($c) => $this->server->isWrite($c['name']))) {
                $pending = ['calls' => $r['calls'], 'use_tools' => $useTools];
                $this->ai->updateChat($chat['id'], ['pending' => $pending]);
                break;
            }
            $results = [];
            foreach ($r['calls'] as $c) {
                $this->emit(['type' => 'tool_start', 'id' => $c['id'], 'name' => $c['name']]);
                \Mcp\Tools\Progress::$listener = fn(string $t) => $this->emit(['type' => 'tool_progress', 'id' => $c['id'], 'text' => $t]);
                $results[] = $res = $this->exec($c, false);
                \Mcp\Tools\Progress::$listener = null;
                $this->emit(['type' => 'tool_done', 'id' => $c['id'], 'name' => $c['name'], 'ok' => !$res['is_error']]);
            }
            $tm = ['role' => 'tool', 'results' => $results];
            $tm['id'] = $this->ai->addMessage($chat['id'], $tm);
            $this->emit(['type' => 'message', 'message' => self::present([$tm])[0]]);
            if ($i === self::MAX_STEPS - 1) $error = 'หยุดเพราะเรียก tool ต่อเนื่องเกิน ' . self::MAX_STEPS . ' รอบ — พิมพ์ "ทำต่อ" เพื่อให้ทำต่อ';
        }

        return ['messages' => self::present(array_values(array_filter($this->ai->messages($chat['id']), fn($m) => $m['id'] >= $firstNewId)), $this->server),
                'pending' => $pending ? self::presentPending($pending, $this->server) : null, 'error' => $error];
    }

    /** แปลงข้อความเป็นข้อมูลสำหรับหน้าเว็บ (ไม่ส่ง raw/thinking ออกไป) */
    public static function present(array $msgs, ?Server $srv = null): array
    {
        return array_map(function ($m) {
            $o = ['id' => $m['id'], 'role' => $m['role']];
            if ($m['role'] === 'user') $o['text'] = $m['text'];
            if ($m['role'] === 'assistant') {
                $o['text'] = $m['text'] ?? '';
                $o['calls'] = array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'args' => $c['args']], $m['calls'] ?? []);
                $o['model'] = $m['model'] ?? '';
                $o['usage'] = $m['usage'] ?? [0, 0];
            }
            if ($m['role'] === 'tool') $o['results'] = array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'text' => $r['text'], 'is_error' => $r['is_error'], 'denied' => !empty($r['denied'])], $m['results'] ?? []);
            return $o;
        }, $msgs);
    }

    public static function presentPending(array $p, Server $srv): array
    {
        return array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'args' => $c['args'], 'write' => $srv->isWrite($c['name'])], $p['calls']);
    }

    public function pendingView(?array $p): ?array
    {
        return $p ? self::presentPending($p, $this->server) : null;
    }
}
