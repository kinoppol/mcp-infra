<?php
declare(strict_types=1);

namespace Mcp\Admin;

/**
 * เรียก LLM ได้ 2 รูปแบบ API (เรียกด้วย HTTP โดยตรง เพราะโปรเจกต์นี้ไม่ใช้ Composer):
 *  - anthropic : Claude Messages API (POST /v1/messages, GET /v1/models)
 *  - openai    : OpenAI-compatible (POST /chat/completions, GET /models) — OpenAI, OpenRouter, Google Gemini, Ollama และผู้ให้บริการไทย
 * ข้อความในระบบเก็บเป็นรูปแบบกลาง: user{text} / assistant{text, calls[], raw} / tool{results[]}
 */
final class AiClient
{
    /** ค่าเริ่มต้นของผู้ให้บริการ (แก้ base URL ได้เสมอ) */
    public const PRESETS = [
        'anthropic'  => ['label' => 'Claude (Anthropic)', 'kind' => 'anthropic', 'base' => 'https://api.anthropic.com', 'key' => true,
                         'help' => 'สร้าง key ที่ platform.claude.com › API Keys'],
        'openai'     => ['label' => 'OpenAI', 'kind' => 'openai', 'base' => 'https://api.openai.com/v1', 'key' => true,
                         'help' => 'สร้าง key ที่ platform.openai.com › API keys'],
        'openrouter' => ['label' => 'OpenRouter', 'kind' => 'openai', 'base' => 'https://openrouter.ai/api/v1', 'key' => true,
                         'help' => 'key เดียวใช้ได้หลายร้อยโมเดล — openrouter.ai › Keys'],
        'google'     => ['label' => 'Google Gemini', 'kind' => 'openai', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'key' => true,
                         'help' => 'สร้าง key ที่ aistudio.google.com › Get API key'],
        'thaillm'    => ['label' => 'ThaiLLM', 'kind' => 'openai', 'base' => 'https://thaillm.or.th/api/v1', 'key' => true,
                         'help' => 'โมเดลภาษาไทยแห่งชาติ (OpenThaiGPT, Typhoon, Pathumma, THaLLE) — ขอ API key ที่ thaillm.or.th'],
        'tokenme'    => ['label' => 'TokenMe', 'kind' => 'openai', 'base' => 'https://api.tokenme.limited/api/v1', 'key' => true,
                         'help' => 'สร้าง API key ที่หน้าบัญชีของ tokenme.limited'],
        'ollama'     => ['label' => 'Ollama (ในเครื่อง)', 'kind' => 'openai', 'base' => 'http://localhost:11434/v1', 'key' => false,
                         'help' => 'โมเดลที่รันในเครื่องด้วย Ollama ไม่ต้องใช้ key'],
        'custom'     => ['label' => 'อื่น ๆ (OpenAI-compatible)', 'kind' => 'openai', 'base' => '', 'key' => true,
                         'help' => 'ผู้ให้บริการใดก็ได้ที่มี /chat/completions และ /models แบบ OpenAI'],
    ];

    public function __construct(private string $kind, private string $base, private string $key, private string $preset = 'custom') {}

    public static function normalizeBase(string $kind, string $base): string
    {
        $base = rtrim(trim($base), '/');
        return $kind === 'anthropic' ? (string)preg_replace('#/v1$#', '', $base) : $base;
    }

    // ------------------------------------------------------------------ HTTP
    /** แชร์ DNS cache ระหว่าง request ในรอบเดียวกัน (agent เรียกโมเดลหลายรอบต่อคำถาม) */
    private static function share(): \CurlShareHandle
    {
        static $sh = null;
        if ($sh === null) { $sh = curl_share_init(); curl_share_setopt($sh, CURLSHOPT_SHARE, CURL_LOCK_DATA_DNS); }
        return $sh;
    }

    /** ตัดส่วนคิด <think>…</think> ของโมเดลแนว reasoning (Qwen3, DeepSeek-R1, Pathumma-think) ออกจากคำตอบ */
    public static function stripThink(string $t): string
    {
        $t = (string)preg_replace('~<think>.*?(</think>|$)~s', '', $t);
        if (($p = strpos($t, '</think>')) !== false) $t = substr($t, $p + 8);   // บาง server ตัด <think> เปิดทิ้ง เหลือแต่ปิด
        return ltrim($t);
    }

    private function http(string $method, string $path, ?array $body = null, int $timeout = 240): array
    {
        $url = self::normalizeBase($this->kind, $this->base) . $path;
        $h = ['Accept: application/json'];
        if ($this->kind === 'anthropic') {
            $h[] = 'anthropic-version: 2023-06-01';
            if ($this->key !== '') $h[] = 'x-api-key: ' . $this->key;
        } elseif ($this->key !== '') {
            $h[] = 'Authorization: Bearer ' . $this->key;
        }
        if ($this->preset === 'openrouter') { $h[] = 'X-Title: MCP Manager'; }
        $o = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
              CURLOPT_SHARE => self::share(), CURLOPT_DNS_CACHE_TIMEOUT => 600];
        if ($body !== null) { $o[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); $h[] = 'Content-Type: application/json'; }
        $o[CURLOPT_HTTPHEADER] = $h;
        // DNS/เชื่อมต่อล้มชั่วคราว (เช่น "Resolving timed out", "Could not resolve host") → ลองใหม่ 2 ครั้ง ครั้งหลังบังคับ IPv4
        // (resolver ใน LXC บางเครื่องค้างที่ AAAA) — ไม่ลองใหม่ถ้าเชื่อมต่อได้แล้วแต่รอคำตอบนาน เพราะ request อาจถูกประมวลผลไปแล้ว
        for ($try = 0; ; $try++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, $o + ($try > 0 ? [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4] : []));
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            $errno = curl_errno($ch);
            $connected = (float)curl_getinfo($ch, CURLINFO_CONNECT_TIME) > 0;
            curl_close($ch);
            $transient = $res === false && (in_array($errno, [6, 7], true) || ($errno === 28 && !$connected));
            if (!$transient || $try >= 2) break;
            usleep(($try + 1) * 1500000);
        }
        if ($res === false) {
            $hint = in_array($errno, [6, 28], true) && !$connected ? ' — เครื่องนี้หา IP ของผู้ให้บริการ AI ไม่ได้ (ตรวจ DNS ใน /etc/resolv.conf ของเซิร์ฟเวอร์)' : '';
            throw new \RuntimeException('เชื่อมต่อไม่ได้: ' . $err . ($try ? ' (ลองแล้ว ' . ($try + 1) . ' ครั้ง)' : '') . $hint);
        }
        $j = json_decode((string)$res, true);
        if ($code >= 400 || !is_array($j)) {
            $msg = is_array($j) ? ($j['error']['message'] ?? $j['error'] ?? $j['message'] ?? '') : '';
            if (is_array($msg)) $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
            if ($msg === '') $msg = mb_substr(trim(strip_tags((string)$res)), 0, 300);
            $hint = match (true) {
                $code === 401 || $code === 403 => ' — ตรวจ API key',
                $code === 404 => ' — ตรวจ Base URL หรือชื่อโมเดล',
                $code === 429 => ' — ถูกจำกัดอัตราหรือเครดิตหมด',
                default => '',
            };
            throw new \RuntimeException("HTTP $code: $msg$hint");
        }
        return $j;
    }

    /** @return list<array{id:string,label:string}> */
    public function listModels(): array
    {
        $out = [];
        if ($this->kind === 'anthropic') {
            foreach ((array)($this->http('GET', '/v1/models?limit=1000', null, 30)['data'] ?? []) as $m) {
                $out[] = ['id' => (string)$m['id'], 'label' => (string)($m['display_name'] ?? $m['id'])];
            }
        } else {
            $j = $this->http('GET', '/models', null, 30);
            foreach ((array)($j['data'] ?? $j['models'] ?? []) as $m) {
                $id = (string)($m['id'] ?? $m['name'] ?? '');
                if ($id === '') continue;
                $id = (string)preg_replace('#^models/#', '', $id);   // Google
                $out[] = ['id' => $id, 'label' => (string)($m['name'] ?? $m['display_name'] ?? $id)];
            }
        }
        usort($out, fn($a, $b) => strcmp($a['id'], $b['id']));
        return $out;
    }

    /**
     * ส่งบทสนทนา 1 รอบ
     * @param list<array> $msgs ข้อความรูปแบบกลาง
     * @param list<array{name:string,description:string,schema:array}> $tools
     * @return array{text:string, calls:list<array{id:string,name:string,args:array}>, raw:?array, usage:array{0:int,1:int}, stop:string}
     */
    public function chat(string $model, string $system, array $msgs, array $tools): array
    {
        return $this->kind === 'anthropic' ? $this->chatAnthropic($model, $system, $msgs, $tools) : $this->chatOpenAi($model, $system, $msgs, $tools);
    }

    private static function toolId(string $id): string
    {
        $id = (string)preg_replace('/[^A-Za-z0-9_-]/', '_', $id);
        return $id !== '' ? $id : 'call_' . bin2hex(random_bytes(6));
    }

    // ------------------------------------------------------------- Anthropic
    private function chatAnthropic(string $model, string $system, array $msgs, array $tools): array
    {
        $m = [];
        foreach ($msgs as $x) {
            if ($x['role'] === 'user') {
                $m[] = ['role' => 'user', 'content' => (string)$x['text']];
            } elseif ($x['role'] === 'assistant') {
                // ส่ง content เดิม (รวม thinking block) กลับไปแบบไม่แก้ เมื่อเป็นโมเดลเดิม
                if (($x['raw']['kind'] ?? '') === 'anthropic' && ($x['raw']['model'] ?? '') === $model && !empty($x['raw']['content'])) {
                    $m[] = ['role' => 'assistant', 'content' => $x['raw']['content']];
                    continue;
                }
                $c = [];
                if (trim((string)($x['text'] ?? '')) !== '') $c[] = ['type' => 'text', 'text' => (string)$x['text']];
                foreach ($x['calls'] ?? [] as $call) {
                    $c[] = ['type' => 'tool_use', 'id' => self::toolId($call['id']), 'name' => $call['name'], 'input' => (object)$call['args']];
                }
                if ($c) $m[] = ['role' => 'assistant', 'content' => $c];
            } elseif ($x['role'] === 'tool') {
                $c = [];
                foreach ($x['results'] as $r) {
                    $c[] = ['type' => 'tool_result', 'tool_use_id' => self::toolId($r['id']), 'content' => (string)$r['text'], 'is_error' => (bool)$r['is_error']];
                }
                $m[] = ['role' => 'user', 'content' => $c];
            }
        }
        $body = ['model' => $model, 'max_tokens' => 16000, 'system' => $system, 'messages' => $m];
        if ($tools) {
            $body['tools'] = array_map(fn($t) => ['name' => $t['name'], 'description' => $t['description'], 'input_schema' => $t['schema']], $tools);
        }
        $j = $this->http('POST', '/v1/messages', $body);
        $text = ''; $calls = [];
        foreach ((array)($j['content'] ?? []) as $b) {
            if (($b['type'] ?? '') === 'text') $text .= $b['text'];
            elseif (($b['type'] ?? '') === 'tool_use') $calls[] = ['id' => (string)$b['id'], 'name' => (string)$b['name'], 'args' => (array)($b['input'] ?? [])];
        }
        $stop = (string)($j['stop_reason'] ?? '');
        if ($stop === 'refusal') $text .= ($text !== '' ? "\n\n" : '') . '⚠ โมเดลปฏิเสธคำขอนี้' . (isset($j['stop_details']['explanation']) ? ': ' . $j['stop_details']['explanation'] : '');
        if ($stop === 'max_tokens') $text .= "\n\n⚠ คำตอบถูกตัดเพราะยาวเกินขีดจำกัด";
        return ['text' => $text, 'calls' => $calls, 'stop' => $stop,
                'raw' => ['kind' => 'anthropic', 'model' => $model, 'content' => $j['content'] ?? []],
                'usage' => [(int)($j['usage']['input_tokens'] ?? 0) + (int)($j['usage']['cache_read_input_tokens'] ?? 0), (int)($j['usage']['output_tokens'] ?? 0)]];
    }

    // ------------------------------------------------------- OpenAI-compatible
    private function chatOpenAi(string $model, string $system, array $msgs, array $tools): array
    {
        $m = [['role' => 'system', 'content' => $system]];
        foreach ($msgs as $x) {
            if ($x['role'] === 'user') {
                $m[] = ['role' => 'user', 'content' => (string)$x['text']];
            } elseif ($x['role'] === 'assistant') {
                $a = ['role' => 'assistant', 'content' => (string)($x['text'] ?? '')];
                if (!empty($x['calls'])) {
                    $a['tool_calls'] = array_map(fn($c) => ['id' => $c['id'], 'type' => 'function',
                        'function' => ['name' => $c['name'], 'arguments' => json_encode((object)$c['args'], JSON_UNESCAPED_UNICODE)]], $x['calls']);
                }
                $m[] = $a;
            } elseif ($x['role'] === 'tool') {
                foreach ($x['results'] as $r) $m[] = ['role' => 'tool', 'tool_call_id' => $r['id'], 'content' => (string)$r['text']];
            }
        }
        $body = ['model' => $model, 'messages' => $m];
        if ($tools) {
            $body['tools'] = array_map(fn($t) => ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['schema']]], $tools);
        }
        $j = $this->http('POST', '/chat/completions', $body);
        $msg = $j['choices'][0]['message'] ?? [];
        $calls = [];
        foreach ((array)($msg['tool_calls'] ?? []) as $c) {
            $args = json_decode((string)($c['function']['arguments'] ?? '{}'), true);
            $calls[] = ['id' => (string)($c['id'] ?? ('call_' . bin2hex(random_bytes(6)))), 'name' => (string)($c['function']['name'] ?? ''), 'args' => is_array($args) ? $args : []];
        }
        $text = self::stripThink(is_string($msg['content'] ?? null) ? $msg['content'] : '');
        $stop = (string)($j['choices'][0]['finish_reason'] ?? '');
        if ($stop === 'length') $text .= "\n\n⚠ คำตอบถูกตัดเพราะยาวเกินขีดจำกัด";
        return ['text' => $text, 'calls' => $calls, 'stop' => $stop, 'raw' => null,
                'usage' => [(int)($j['usage']['prompt_tokens'] ?? 0), (int)($j['usage']['completion_tokens'] ?? 0)]];
    }
}
