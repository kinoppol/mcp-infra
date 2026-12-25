<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\{Config, Server};

/** วนรอบสนทนา: ส่งให้โมเดล → รัน tool → ส่งผลกลับ; tool ที่แก้ไขระบบหยุดรอผู้ใช้อนุมัติ */
final class AiAgent
{
    private const MAX_STEPS = 30;   // ไล่รีสตาร์ททีละตัว (สั่ง + รอ) ใช้หลายรอบ
    private const MAX_TOOL_TEXT = 400000;   // เก็บผลเต็ม (JSON ต้องไม่ขาดกลาง) — AiContext ย่อก่อนส่งให้โมเดลเอง
    private Server $server;
    /** @var ?\Closure(array $event):void แจ้งความคืบหน้าระหว่างทำงาน (หน้าเว็บแสดง กำลังคิด / กำลังเรียก tool) */
    public ?\Closure $progress = null;

    /** @param \Closure(string $action, string $detail, string $output):void $log */
    /** @param ?array $user ผู้ใช้ที่สนทนา (Access principal) — บทบาท viewer จะไม่ได้รับ tool ที่แก้ไขระบบ */
    public function __construct(private AiStore $ai, private Config $cfg, private \Closure $log, ?array $user = null)
    {
        $this->server = new Server($cfg, $user);
    }

    private function emit(array $e): void
    {
        if ($this->progress) ($this->progress)($e);
    }

    /** ระบบที่ตั้งค่าไว้จริง: prefix ของ tool => รายชื่อเครื่อง */
    private function configured(): array
    {
        $c = $this->server->config();   // จำกัดตามเครื่องที่ผู้ใช้ได้รับมอบหมายแล้ว
        return [
            'pve_' => array_keys(\Mcp\Tools\Proxmox::hosts($c)),
            'pf_' => array_keys(\Mcp\Tools\Pfsense::hosts($c)),
            'omada_' => array_keys(\Mcp\Tools\Omada::hosts($c)),
            'unifi_cloud_' => (string)$c->get('UNIFI_SITE_MANAGER_KEY', '') !== '' ? ['cloud'] : [],
            'unifi_' => array_keys(\Mcp\Tools\Unifi::hosts($c)),
            'mt_' => array_keys(\Mcp\Tools\Mikrotik::hosts($c)),
            'sg_' => array_keys(\Mcp\Tools\CiscoSg::hosts($c)),
            'radius_' => (string)$c->get('DB_HOST', '') !== '' && !$c->get('RADIUS_DENIED') ? ['db'] : [],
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
        return "คุณคือผู้ช่วยดูแลระบบโครงสร้างพื้นฐานขององค์กร (Proxmox VE, FreeRADIUS, pfSense, MikroTik router/สวิตช์, WiFi controller TP-Link Omada / UniFi) ตอบเป็นภาษาไทย กระชับ ชัดเจน\n"
            . "- ใช้ tool เพื่อดูข้อมูลจริงก่อนตอบเสมอ อย่าเดาสถานะระบบ\n"
            . "- tool ที่แก้ไขระบบ ระบบหน้าเว็บจะขออนุมัติจากผู้ใช้ให้เองก่อนรัน ไม่ต้องส่งพารามิเตอร์ confirm และไม่ต้องถามยืนยันซ้ำในข้อความ\n"
            . "- ก่อนอัปเดตหรือแก้ไข container/VM ที่สำคัญ ให้เสนอ snapshot ก่อน\n"
            . "- ปรับค่า WiFi/วิทยุ (unifi_radio_set, unifi_wlan_set, unifi_meshing_set, unifi_igmp_snooping_set — band steering อยู่ใน unifi_radio_set, client isolation/multicast enhancement อยู่ใน unifi_wlan_set): อ่านค่าปัจจุบันก่อน (unifi_radio_settings/unifi_wlans) เสนอทีละการเปลี่ยนแปลง แนะนำให้ลองกับ AP ตัวเดียวและทำนอกเวลาใช้งาน เพราะ client จะหลุดชั่วครู่\n"
            . "- ต่อ WiFi UniFi ได้แต่ไม่ได้ IP หรือเตือน VLAN not tagged: ใช้ unifi_vlan_check หาพอร์ตที่กั้นก่อน แล้วแก้ด้วย unifi_port_set tagged_vlans=\"+เลข VLAN\"\n"
            . "- RF scan/ช่องสัญญาณ: สรุปและแนะนำช่องด้วย unifi_rf_environment (ไม่กระทบผู้ใช้) ก่อน · สแกนใหม่หลาย AP ใช้ unifi_rf_scan_batch เฉพาะเมื่อผู้ใช้ขอ\n"
            . "- ปิด/เปิดคลื่น 2.4/5 GHz ราย AP: unifi_band_disable_impact ก่อน (client ที่จะหลุด/รองรับอีกคลื่นไหม) → unifi_change_snapshot → unifi_radio_enable (แสดงแผนและคำเตือนให้ผู้ใช้) → รอ 10–30 นาที → unifi_change_compare · ย้อนด้วย unifi_change_revert change_id · unifi_radio_enable ปิดด้วย tx_power_mode=disabled และเปิดคืนด้วย tx power เดิม (AP ที่ปิดจากหน้าเว็บไม่มีค่าเดิมใน log — ถามผู้ใช้แล้วส่ง tx_power_mode_on) · หา field ที่หน้าเว็บใช้ได้ด้วย unifi_device_config (save → แก้ในหน้าเว็บ → compare) · Omada ใช้ omada_radio_set enabled_2g/enabled_5g\n"
            . "- AP ที่วิทยุเปิดแต่ไม่มี client (เช่น 5 GHz = 0): unifi_ap_radio_status ดู VAP/BSSID ที่ปล่อยจริง, tx packets, ช่องจริงเทียบที่ตั้ง · AP group: unifi_ap_groups / unifi_ap_group_set · ภาพรวมช่องข้ามยี่ห้อ: wifi_rf_overview\n"
            . "- AP ของ Omada ใช้ tool ชุด omada_ ที่ทำงานเทียบเท่ากัน: omada_radio_settings/omada_radio_set, omada_wlan_set, omada_rf_environment, omada_rf_scan, omada_restart_batch, omada_offline_since · ถ้าแจ้งว่า controller ไม่มี API ให้เรียก omada_api_check · มีทั้ง UniFi และ Omada ในพื้นที่เดียวกัน ให้ดูช่องของทั้งสองระบบ (unifi_ap_spacing) ก่อนเปลี่ยนช่อง\n"
            . "- omada_device_adopt กับสวิตช์ที่ใช้งานอยู่จะเขียนทับ VLAN/พอร์ตในตัวสวิตช์ ต้องเตือนผู้ใช้ก่อนเสมอ\n"
            . "- ถ้า tool ล้มเหลว ให้อธิบายสาเหตุและวิธีแก้ อย่าลองซ้ำแบบเดิมหลายครั้ง\n"
            . "- หลังสั่งรีสตาร์ท/อัปเดต/power-cycle อุปกรณ์ ให้เรียก tool *_wait_device รอจนกลับมาออนไลน์ก่อนสรุปหรือไปตัวถัดไป อย่าเช็กสถานะทันทีแล้วสรุปว่าค้าง — ถ้า wait หมดเวลา ค่อยรายงานและเสนอทางเลือก\n"
            . "- ถ้าผู้ใช้ขอรีสตาร์ทอุปกรณ์หลายตัว และยังไม่ได้บอกวิธี ให้เสนอ 2 แบบให้เลือกก่อน: (ก) อัตโนมัติเป็นชุด — ใช้ unifi_restart_batch / omada_restart_batch สั่งทีละ 2–3 ตัว รอจนกลับมาแล้วทำตัวต่อไปเอง ผู้ใช้ไปทำอย่างอื่นได้ (ข) ทีละตัวโดยผู้ใช้ตอบเองทุกตัว · ถ้าผู้ใช้เลือก (ก) ห้ามถามระหว่างทาง ให้รายงานผลรวมตอนจบ\n"
            . "- อัปเกรด RouterOS ของ MikroTik: เรียก mt_update_check ก่อน แล้วแจ้งเวอร์ชันปัจจุบัน→ใหม่ ผลกระทบ (เครือข่ายที่ผ่านเครื่องนี้หลุด 2–5 นาที) และคำแนะนำใน advice ให้ผู้ใช้ตัดสินใจ · mt_update_install ทำ backup→ดาวน์โหลด→รีบูต→รอ→ตรวจเวอร์ชันให้เองในคำสั่งเดียว · RouterOS v6 ให้ขึ้น v6 long-term ล่าสุดก่อน ห้ามข้ามไป v7 (channel upgrade) โดยผู้ใช้ไม่ได้ขอชัดเจน · อัปเกรดทีละเครื่อง และถ้าเครื่องนั้นเป็นทางที่ MCP ใช้เชื่อมต่อเครื่องอื่น ให้ทำเครื่องนั้นเป็นลำดับสุดท้าย\n"
            . "- ถามว่าอุปกรณ์/site ออฟไลน์ตั้งแต่เมื่อไร ใช้ unifi_offline_since / omada_offline_since (และ unifi_events ถ้าต้องการรายละเอียดเหตุการณ์)\n"
            . "- การตั้งค่าและสถานะระบบเปลี่ยนได้ตลอด: ทุกครั้งที่ผู้ใช้ถามเรื่องสถานะ ให้เรียก tool ใหม่ อย่าคัดลอกคำตอบหรือ error เดิมจากข้อความก่อนหน้าในห้องนี้\n"
            . "- ระบบที่ตั้งค่าไว้ (ใช้เฉพาะ tool ของระบบเหล่านี้ ถ้าผู้ใช้ถามถึงระบบที่ไม่มี ให้บอกว่ายังไม่ได้ตั้งค่า):\n" . $this->inventory()
            . '- เวลาปัจจุบัน: ' . date('Y-m-d H:i') . ' ' . self::tzLabel() . "
"
            . '- เวลาในผลลัพธ์ของ tool ทุกตัวเป็น ' . self::tzLabel() . " (ยกเว้นค่าที่ลงท้ายด้วย Z ซึ่งเป็น UTC ให้แปลงก่อน) — เวลาที่ตอบผู้ใช้ทุกครั้งให้ระบุ time zone เช่น \"00:49 น. (เวลาไทย UTC+7)\"";
    }

    public static function tzLabel(): string
    {
        $tz = date_default_timezone_get();
        return $tz . ' (UTC' . date('P') . ')';
    }

    private function inventory(): string
    {
        $label = ['pve_' => 'Proxmox VE (host)', 'pf_' => 'pfSense (host)', 'omada_' => 'TP-Link Omada (controller)',
            'unifi_' => 'UniFi Network (console) — คำว่า site / AP / WiFi / สวิตช์ ส่วนใหญ่หมายถึง UniFi ใช้ unifi_sites ดูชื่อ site', 'unifi_cloud_' => 'UniFi Site Manager (cloud)', 'mt_' => 'MikroTik RouterOS router/สวิตช์ (router)', 'radius_' => 'FreeRADIUS'];
        $out = '';
        foreach ($this->configured() as $k => $names) {
            if (!$names) continue;
            $out .= '  • ' . $label[$k] . (in_array($k, ['radius_', 'unifi_cloud_'], true) ? '' : ': ' . implode(', ', $names)) . "\n";
            if ($k === 'unifi_' || $k === 'omada_') foreach ($this->siteNames($k) as $ctl => $sites)
                $out .= "      - $ctl (ชื่อ console/controller ไม่ใช่ชื่อ site) มี site: " . implode(', ', $sites) . "\n";
        }
        return $out ?: "  • (ยังไม่ได้ตั้งค่าระบบใด)\n";
    }

    /** @var array<string, array<string, list<string>>> ชื่อ site ต่อ controller (แคชตลอดคำขอนี้) */
    private array $siteCache = [];

    private function siteNames(string $prefix): array
    {
        if (isset($this->siteCache[$prefix])) return $this->siteCache[$prefix];
        $out = [];
        try {
            $r = json_decode($this->server->callTool($prefix === 'unifi_' ? 'unifi_sites' : 'omada_sites', [], false)['text'], true);
            foreach ((array)($r['items'] ?? $r) as $row) {
                $ctl = (string)($row['console'] ?? $row['controller'] ?? '');
                $name = (string)($row['name'] ?? '');
                $ref = (string)($row['internalReference'] ?? '');
                if ($ctl !== '' && $name !== '') $out[$ctl][] = $name . ($ref !== '' && $ref !== $name ? " (ภายในเรียก $ref)" : '');
            }
        } catch (\Throwable) {}
        return $this->siteCache[$prefix] = $out;
    }

    /** ส่งข้อความใหม่ของผู้ใช้ */
    public function send(array $chat, string $text, bool $useTools): array
    {
        if ($chat['pending']) throw new \RuntimeException('มีคำขออนุมัติค้างอยู่ — กดอนุมัติหรือไม่อนุมัติก่อน');
        $first = $this->ai->addMessage($chat['id'], ['role' => 'user', 'text' => $text]);
        // ข้อความใหม่ = งานใหม่ → การอนุมัติล่วงหน้าของงานก่อนหมดอายุ
        if (!empty($chat['auto_approve'])) { $this->ai->updateChat($chat['id'], ['auto_approve' => null]); $chat['auto_approve'] = null; }
        return $this->loop($chat, $useTools, $first);
    }

    /** ผู้ใช้ตัดสินใจคำขออนุมัติ: $decisions = [call_id => bool] */
    public function resolve(array $chat, array $decisions, bool $remember = false): array
    {
        $p = $chat['pending'] ?? throw new \RuntimeException('ไม่มีคำขอที่รออนุมัติ');
        if ($remember) {
            // อนุมัติ tool เหล่านี้ล่วงหน้าจนกว่าผู้ใช้จะส่งข้อความใหม่
            $names = [];
            foreach ($p['calls'] as $c) if ($this->server->isWrite($c['name']) && !empty($decisions[$c['id']])) $names[] = $c['name'];
            if ($names) {
                $auto = ['tools' => array_values(array_unique(array_merge($chat['auto_approve']['tools'] ?? [], $names)))];
                $this->ai->updateChat($chat['id'], ['auto_approve' => $auto]);
                $chat['auto_approve'] = $auto;
                ($this->log)('ai_auto_approve', implode(', ', $auto['tools']), '');
            }
        }
        $results = [];
        foreach ($p['calls'] as $c) {
            $isWrite = $this->server->isWrite($c['name']);
            if ($isWrite && empty($decisions[$c['id']])) {
                $results[] = ['id' => $c['id'], 'name' => $c['name'], 'text' => '{"error":"ผู้ใช้ไม่อนุมัติให้รันคำสั่งนี้"}', 'is_error' => true, 'denied' => true];
                ($this->log)('ai_tool_denied', $c['name'], json_encode($c['args'], JSON_UNESCAPED_UNICODE));
                continue;
            }
            $this->emit(['type' => 'tool_start', 'id' => $c['id'], 'name' => $c['name']]);
            \Mcp\Tools\Progress::$listener = fn(string $t) => $this->emit(['type' => 'tool_progress', 'id' => $c['id'], 'text' => $t]);
            $results[] = $res = $this->exec($c, $isWrite);
            \Mcp\Tools\Progress::$listener = null;
            $this->emit(['type' => 'tool_done', 'id' => $c['id'], 'name' => $c['name'], 'ok' => !$res['is_error']]);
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

    /** context ไม่เกินนี้ถือเป็นโมเดลเล็ก: แบ่งงานเป็นขั้น, ส่งเฉพาะ tool ที่เกี่ยวข้อง, ย่อผลลัพธ์มากขึ้น */
    private const SMALL_CTX = 32768;

    private function loop(array $chat, bool $useTools, int $firstNewId): array
    {
        @set_time_limit(900);
        $model = $this->ai->modelForChat((int)$chat['model_ref'], (int)$chat['user_id']) ?? throw new \RuntimeException('โมเดลของห้องนี้ถูกปิดหรือถูกลบ — เลือกโมเดลใหม่');
        $client = new AiClient($model['kind'], $model['base_url'], $model['api_key'], $model['preset']);
        $ctx = (int)($model['context_window'] ?? 0);
        $allTools = $useTools ? $this->toolsForModel() : [];
        $label = $model['provider'] . ' / ' . $model['model_id'];
        $pending = null;
        $error = null;
        $retried = false;
        $plan = $this->currentPlan($chat['id']);

        // โมเดลเล็ก + ข้อความใหม่ของผู้ใช้: วางแผนแบ่งเป็นขั้นย่อยก่อน
        $first = $this->ai->messages($chat['id']);
        $lastMsg = end($first) ?: [];
        if ($ctx > 0 && $ctx <= self::SMALL_CTX && $useTools && ($lastMsg['role'] ?? '') === 'user' && (int)$lastMsg['id'] === $firstNewId) {
            $plan = $this->makePlan($client, $model, (string)$lastMsg['text'], $chat['id'], $label);
        }

        for ($i = 0; $i < self::MAX_STEPS; $i++) {
            $small = $ctx > 0 && $ctx <= self::SMALL_CTX;
            $msgs = array_values(array_filter($this->ai->messages($chat['id']), fn($m) => empty($m['plan'])));
            $tools = $allTools;
            if ($small && $tools) {
                $lastUser = '';
                foreach (array_reverse($msgs) as $m) if ($m['role'] === 'user') { $lastUser = (string)$m['text']; break; }
                $tools = AiContext::route($tools, $lastUser . ' ' . implode(' ', $plan ?? []), AiContext::recentGroups($msgs), intdiv($ctx, 4))
                    ?? array_values(array_filter($tools, fn($t) => empty($t['write'])));
            }
            $defs = array_map(fn($t) => ['name' => $t['name'], 'description' => $t['description'], 'schema' => $t['schema']], $tools);
            $system = $this->system() . ($small ? $this->smallHints($plan) : '');
            $budget = $ctx > 0 ? $ctx - AiContext::tokens($defs) - AiContext::tokens($system) - min(2500, intdiv($ctx, 6)) : PHP_INT_MAX;
            [$send] = AiContext::fit($msgs, max(1200, $budget), $small);

            $this->emit(['type' => 'thinking', 'step' => $i + 1, 'tools' => count($defs), 'small' => $small]);
            try {
                $r = $client->chat($model['model_id'], $system, $send, $defs);
            } catch (\Throwable $e) {
                // เกินขนาด context: จำขนาดจริงของโมเดลไว้ แล้วลองใหม่แบบโมเดลเล็ก 1 ครั้ง
                if (!$retried && preg_match('/(?:maximum context length|context length|context window|max_model_len)\D{0,30}(\d{4,7})/i', $e->getMessage(), $m)) {
                    $retried = true;
                    $ctx = (int)$m[1];
                    $this->ai->setModelContext((int)$model['id'], $ctx);
                    $this->emit(['type' => 'tool_progress', 'id' => '', 'text' => "โมเดลนี้รับได้ {$ctx} token — กำลังย่อข้อมูลและแบ่งงานให้พอดี…"]);
                    if ($plan === null && $useTools && $ctx <= self::SMALL_CTX) {
                        $q = '';
                        foreach (array_reverse($msgs) as $mm) if ($mm['role'] === 'user') { $q = (string)$mm['text']; break; }
                        if ($q !== '') $plan = $this->makePlan($client, $model, $q, $chat['id'], $label);
                    }
                    $i--;
                    continue;
                }
                $error = $e->getMessage();
                break;
            }
            $am = ['role' => 'assistant', 'text' => $r['text'], 'calls' => $r['calls'], 'raw' => $r['raw'], 'usage' => $r['usage'], 'model' => $label];
            $am['id'] = $this->ai->addMessage($chat['id'], $am);
            $this->emit(['type' => 'message', 'message' => self::present([$am])[0]]);
            $this->ai->updateChat($chat['id'], ['tokens' => $r['usage']]);
            if (!$r['calls']) break;

            $writes = array_filter($r['calls'], fn($c) => $this->server->isWrite($c['name']));
            $autoOk = $writes && !array_filter($writes, fn($c) => !in_array($c['name'], $chat['auto_approve']['tools'] ?? [], true));
            if ($writes && !$autoOk) {
                $pending = ['calls' => $r['calls'], 'use_tools' => $useTools];
                $this->ai->updateChat($chat['id'], ['pending' => $pending]);
                break;
            }
            $results = [];
            foreach ($r['calls'] as $c) {
                $isW = $this->server->isWrite($c['name']);
                $this->emit(['type' => 'tool_start', 'id' => $c['id'], 'name' => $c['name'], 'auto' => $isW, 'label' => $isW ? $this->describeCall($c) : null]);
                \Mcp\Tools\Progress::$listener = fn(string $t) => $this->emit(['type' => 'tool_progress', 'id' => $c['id'], 'text' => $t]);
                $results[] = $res = $this->exec($c, $isW);
                \Mcp\Tools\Progress::$listener = null;
                $this->emit(['type' => 'tool_done', 'id' => $c['id'], 'name' => $c['name'], 'ok' => !$res['is_error']]);
            }
            $tm = ['role' => 'tool', 'results' => $results];
            $tm['id'] = $this->ai->addMessage($chat['id'], $tm);
            $this->emit(['type' => 'message', 'message' => self::present([$tm])[0]]);
            if ($i === self::MAX_STEPS - 1) $error = 'หยุดเพราะเรียก tool ต่อเนื่องเกิน ' . self::MAX_STEPS . ' รอบ — พิมพ์ "ทำต่อ" เพื่อให้ทำต่อ';
        }

        return ['messages' => self::present(array_values(array_filter($this->ai->messages($chat['id']), fn($m) => $m['id'] >= $firstNewId)), $this->server),
                'pending' => $pending ? $this->pendingView($pending) : null, 'error' => $error, 'auto' => $chat['auto_approve']['tools'] ?? []];
    }

    /** @var array<string, array<string,string>> แคชชื่ออุปกรณ์/เครื่อง สำหรับแสดงในการ์ดอนุมัติ */
    private array $nameCache = [];

    /** บอกว่า tool call นี้จะกระทำกับอุปกรณ์/เครื่องชื่ออะไร (ให้ผู้ใช้ตรวจก่อนอนุมัติ — โมเดลเล็กอาจใส่ id ผิด) */
    public function describeCall(array $c): string
    {
        $a = $c['args'] ?? [];
        try {
            if ($c['name'] === 'unifi_restart_batch') {
                $fn = array_column((new \Mcp\Tools\Unifi($this->cfg))->tools(), 'fn', 'name')['unifi_restart_batch'];
                $p = $fn(['dry_run' => true] + $a);
                $go = array_column(array_filter($p['devices'], fn($d) => $d['result'] === 'จะรีสตาร์ท'), 'name');
                $skip = array_filter($p['devices'], fn($d) => $d['result'] !== 'จะรีสตาร์ท');
                return '→ จะรีสตาร์ท ' . count($go) . ' ตัว (ทีละ ' . $p['batch_size'] . '): ' . implode(', ', $go)
                    . ($skip ? ' · ข้าม: ' . implode(', ', array_map(fn($d) => $d['name'] . ' (' . $d['result'] . ')', $skip)) : '');
            }
            if ($c['name'] === 'unifi_rf_scan_batch') {
                $p = array_column((new \Mcp\Tools\Unifi($this->cfg))->tools(), 'preview', 'name')['unifi_rf_scan_batch']($a);
                return '→ จะสแกน ' . $p['will_scan'] . ' AP (ทีละ ' . $p['batch_size'] . ', ราว ' . $p['estimate_minutes'] . ' นาที) client หลุดรวม ' . $p['clients_will_drop'] . ' เครื่อง: ' . implode(', ', $p['aps'])
                    . ($p['skipped'] ? ' · ข้าม: ' . implode(', ', array_map(fn($d) => $d['ap'] . ' ' . $d['result'], $p['skipped'])) : '');
            }
            if (str_starts_with($c['name'], 'unifi_') && (isset($a['device_id']) || isset($a['mac']))) {
                $map = $this->nameCache['unifi'] ??= (function () {
                    $m = [];
                    $r = json_decode($this->server->callTool('unifi_devices', [], false)['text'], true);
                    foreach ((array)($r['items'] ?? $r) as $d) {
                        $label = ($d['name'] ?? '?') . ' (' . ($d['model'] ?? '') . ' · ' . ($d['state'] ?? '') . ' · ' . ($d['site'] ?? '') . ')';
                        if (!empty($d['id'])) $m[$d['id']] = $label;
                        if (!empty($d['macAddress'])) $m[strtolower(preg_replace('/[^0-9a-f]/i', '', $d['macAddress']))] = $label;
                    }
                    return $m;
                })();
                $key = isset($a['device_id']) ? (string)$a['device_id'] : strtolower(preg_replace('/[^0-9a-f]/i', '', (string)$a['mac']));
                return '→ ' . ($map[$key] ?? 'ไม่พบอุปกรณ์ id/MAC นี้') . (isset($a['port']) ? ' พอร์ต ' . (int)$a['port'] : '');
            }
            if (str_starts_with($c['name'], 'pve_') && isset($a['vmid'])) {
                $map = $this->nameCache['pve'] ??= (function () {
                    $m = [];
                    $r = json_decode($this->server->callTool('pve_list_guests', [], false)['text'], true);
                    foreach ((array)($r['items'] ?? $r) as $g) $m[($g['host'] ?? '') . ':' . ($g['vmid'] ?? '')] = ($g['name'] ?? '?') . ' (' . ($g['type'] ?? '') . ' · ' . ($g['status'] ?? '') . ')';
                    return $m;
                })();
                $hosts = array_keys(\Mcp\Tools\Proxmox::hosts($this->cfg));
                $h = (string)($a['host'] ?? (count($hosts) === 1 ? $hosts[0] : ''));
                return '→ ' . ($map[$h . ':' . (int)$a['vmid']] ?? "VMID {$a['vmid']} บน " . ($h ?: '?'));
            }
        } catch (\Throwable) {}
        return '';
    }

    private function smallHints(?array $plan): string
    {
        $h = "- โมเดลนี้มีพื้นที่จำกัด: เรียก tool ครั้งละ 1 ตัว ใช้ตัวกรองของ tool (เช่น site, offline_only, upgradable_only, search) ให้ได้ข้อมูลน้อยที่สุดที่พอตอบ และตอบให้กระชับ\n";
        if ($plan) {
            $h .= "- แผนการทำงาน (ทำทีละขั้นตามลำดับ ดูจากผลลัพธ์ที่ได้แล้วว่าถึงขั้นไหน เมื่อครบทุกขั้นจึงสรุปคำตอบสุดท้ายครั้งเดียว):\n";
            foreach ($plan as $k => $step) $h .= '  ' . ($k + 1) . '. ' . $step . "\n";
        }
        return $h;
    }

    /** แผนของคำถามล่าสุด (ถ้ามี) — ใช้ต่อหลังผู้ใช้กดอนุมัติ */
    private function currentPlan(int $chatId): ?array
    {
        foreach (array_reverse($this->ai->messages($chatId)) as $m) {
            if (!empty($m['plan']) && is_array($m['steps'] ?? null)) return $m['steps'];
            if ($m['role'] === 'user') return null;
        }
        return null;
    }

    /** ให้โมเดลแบ่งคำขอเป็นขั้นย่อย (ไม่ส่ง tool → ใช้ token น้อย) แล้วบันทึกเป็นข้อความแผนให้ผู้ใช้เห็น */
    private function makePlan(AiClient $client, array $model, string $question, int $chatId, string $label): ?array
    {
        $this->emit(['type' => 'tool_progress', 'id' => '', 'text' => 'กำลังแบ่งงานเป็นขั้นย่อย…']);
        $sys = "คุณเป็นผู้วางแผนงานดูแลระบบไอที ระบบที่มี:\n" . $this->inventory()
            . "แบ่งคำขอของผู้ใช้เป็นขั้นตอนย่อย 1–5 ขั้น แต่ละขั้นต้องทำได้ด้วยการเรียก tool 1–2 ครั้ง (เช่น 'ดูรายการ AP ที่ออฟไลน์ใน Site2')\n"
            . "เขียนแต่ละขั้นเป็นภาษาคนสั้น ๆ (ไม่ต้องเขียนชื่อคำสั่งหรือพารามิเตอร์) ใช้ชื่อ site/เครื่องตามที่มีจริงด้านบน\n"
            . "ตอบเฉพาะรายการขั้นตอน บรรทัดละขั้น ขึ้นต้นด้วยตัวเลข ไม่ต้องอธิบาย ถ้าคำของ่ายหรือเป็นการทักทาย ตอบขั้นเดียว";
        try {
            $r = $client->chat($model['model_id'], $sys, [['role' => 'user', 'text' => $question]], []);
        } catch (\Throwable) {
            return null;   // วางแผนไม่ได้ก็ทำแบบปกติ
        }
        $steps = [];
        foreach (preg_split('/\R/', (string)$r['text']) as $line) {
            if (preg_match('/^\s*(?:\d+[.)]|[-*•])\s*(.{4,200})$/u', $line, $m)) $steps[] = trim($m[1], " *");
        }
        $steps = array_slice($steps, 0, 5);
        if (count($steps) < 2) return null;
        $pm = ['role' => 'assistant', 'plan' => true, 'steps' => $steps, 'calls' => [], 'usage' => $r['usage'], 'model' => $label,
            'text' => "**แบ่งงานเป็น " . count($steps) . " ขั้น**\n" . implode("\n", array_map(fn($k, $s) => ($k + 1) . ". $s", array_keys($steps), $steps))];
        $pm['id'] = $this->ai->addMessage($chatId, $pm);
        $this->emit(['type' => 'message', 'message' => self::present([$pm])[0]]);
        return $steps;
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
        if (!$p) return null;
        return array_map(fn($c) => $c + ['label' => $c['write'] ? $this->describeCall($c) : ''], self::presentPending($p, $this->server));
    }
}
