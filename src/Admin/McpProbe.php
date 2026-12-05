<?php
declare(strict_types=1);

namespace Mcp\Admin;

/** ทดสอบ MCP Server จริง: initialize → tools/list (รองรับ http และ stdio) */
final class McpProbe
{
    private const PROTO = '2025-03-26';

    /** @return array{ok:bool,message:string,server:string,tools:list<string>,ms:int} */
    public static function test(array $s): array
    {
        $t0 = microtime(true);
        try {
            $r = $s['transport'] === 'http' ? self::http($s) : self::stdio($s);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'message' => $e->getMessage(), 'server' => '', 'tools' => []];
        }
        $r['ms'] = (int)((microtime(true) - $t0) * 1000);
        return $r;
    }

    private static function initMsg(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => self::PROTO, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'mcp-manager', 'version' => '1.0']]];
    }

    private static function summary(array $init, array $list): array
    {
        $info = $init['result']['serverInfo'] ?? [];
        $tools = array_values(array_filter(array_map(fn($t) => $t['name'] ?? null, $list['result']['tools'] ?? [])));
        $srv = trim(($info['name'] ?? '?') . ' ' . ($info['version'] ?? ''));
        return ['ok' => true, 'message' => 'เชื่อมต่อสำเร็จ (protocol ' . ($init['result']['protocolVersion'] ?? '?') . ')', 'server' => $srv, 'tools' => $tools];
    }

    // ------------------------------------------------------------------ http
    private static function http(array $s): array
    {
        if (!preg_match('#^https?://#i', $s['url'])) throw new \RuntimeException('URL ต้องขึ้นต้นด้วย http:// หรือ https://');
        [$st, $h, $body] = self::post($s, self::initMsg(), null);
        if ($st === 401) throw new \RuntimeException('HTTP 401 — ต้องยืนยันตัวตน (ตรวจ header Authorization)');
        $init = self::decode($body, $h['content-type'] ?? '', 1);
        if ($st >= 400 || !$init || isset($init['error'])) {
            throw new \RuntimeException("HTTP $st — " . ($init['error']['message'] ?? mb_substr(trim(strip_tags($body)), 0, 200)));
        }
        $sid = $h['mcp-session-id'] ?? null;
        self::post($s, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $sid);
        [, $h2, $b2] = self::post($s, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new \stdClass()], $sid);
        $list = self::decode($b2, $h2['content-type'] ?? '', 2) ?: [];
        return self::summary($init, $list);
    }

    /** @return array{0:int,1:array<string,string>,2:string} */
    private static function post(array $s, array $msg, ?string $sid): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'MCP-Protocol-Version: ' . self::PROTO];
        if ($sid) $headers[] = 'Mcp-Session-Id: ' . $sid;
        foreach ($s['headers'] as $k => $v) $headers[] = "$k: $v";
        $rh = [];
        $ch = curl_init($s['url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($msg), CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => $s['verify_ssl'], CURLOPT_SSL_VERIFYHOST => $s['verify_ssl'] ? 2 : 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$rh) {
                if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $rh[strtolower(trim($k))] = trim($v); }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        if ($body === false) { $e = curl_error($ch); curl_close($ch); throw new \RuntimeException('เชื่อมต่อไม่ได้: ' . $e); }
        $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$st, $rh, (string)$body];
    }

    private static function decode(string $body, string $ctype, int $id): ?array
    {
        if (stripos($ctype, 'text/event-stream') !== false) {
            foreach (preg_split('/\R/', $body) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $j = json_decode(trim(substr($line, 5)), true);
                    if (is_array($j) && ($j['id'] ?? null) === $id) return $j;
                }
            }
            return null;
        }
        $j = json_decode($body, true);
        return is_array($j) ? $j : null;
    }

    // ----------------------------------------------------------------- stdio
    private static function stdio(array $s): array
    {
        if (!Env::procAvailable()) throw new \RuntimeException('proc_open ถูกปิดใน php.ini จึงทดสอบ stdio ไม่ได้');
        if ($s['command'] === '') throw new \RuntimeException('ยังไม่ได้ระบุ command');
        $argv = [$s['command'], ...$s['args']];
        if (PHP_OS_FAMILY === 'Windows') $argv = ['cmd', '/c', ...$argv];   // ให้หา npx.cmd ฯลฯ ได้

        $out = tempnam(sys_get_temp_dir(), 'mcpo');
        $err = tempnam(sys_get_temp_dir(), 'mcpe');
        $env = Env::childEnv($s['env']);
        $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, null, $env);
        if (!is_resource($proc)) { @unlink($out); @unlink($err); throw new \RuntimeException('เริ่มโปรเซสไม่ได้: ' . $s['command']); }

        try {
            fwrite($pipes[0], json_encode(self::initMsg()) . "\n");
            $init = self::await($proc, $out, 1, 30);
            if ($init === null) {
                $e = trim((string)@file_get_contents($err));
                throw new \RuntimeException('ไม่มีการตอบกลับจาก initialize' . ($e !== '' ? ': ' . mb_substr($e, -300) : ' (ครั้งแรกของ npx/uvx อาจใช้เวลาดาวน์โหลดนาน ลองอีกครั้ง)'));
            }
            if (isset($init['error'])) throw new \RuntimeException($init['error']['message'] ?? 'initialize error');
            fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) . "\n");
            fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new \stdClass()]) . "\n");
            $list = self::await($proc, $out, 2, 10) ?: [];
            return self::summary($init, $list);
        } finally {
            @fclose($pipes[0]);
            Env::kill($proc);
            @proc_close($proc);
            @unlink($out);
            @unlink($err);
        }
    }

    /** @param resource $proc */
    private static function await($proc, string $file, int $id, int $timeout): ?array
    {
        $deadline = microtime(true) + $timeout;
        do {
            foreach (preg_split('/\R/', (string)@file_get_contents($file)) as $line) {
                $j = json_decode(trim($line), true);
                if (is_array($j) && ($j['id'] ?? null) === $id) return $j;
            }
            if (!proc_get_status($proc)['running']) break;
            usleep(100000);
        } while (microtime(true) < $deadline);
        return null;
    }
}
