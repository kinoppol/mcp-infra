<?php
namespace Mcp;

/** MCP Streamable HTTP (แบบ stateless ตอบเป็น application/json) */
final class HttpTransport
{
    public function __construct(private Config $cfg, private Server $server) {}

    public function handle(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        // 0) OAuth 2.1 (Claude Custom Connector บนเว็บ/Android/iOS): metadata, register, authorize, token
        $oauth = new OAuth($this->cfg);
        $sub = OAuth::subPath();
        if ($sub !== '') {
            if ($oauth->route($sub)) exit;
            $this->out(404, ['error' => 'not found']);
        }

        // 1) ตรวจ Origin กัน DNS rebinding
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin !== null && !in_array(rtrim($origin, '/'), (array)$this->cfg->get('ALLOWED_ORIGINS', []), true)) {
            $this->out(403, ['error' => 'origin not allowed']);
        }
        if ($origin) {
            header("Access-Control-Allow-Origin: $origin");
            header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version');
            header('Access-Control-Allow-Methods: POST, GET, DELETE, OPTIONS');
        }
        if ($method === 'OPTIONS') { http_response_code(204); exit; }

        // 2) ตรวจ Bearer token
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        $token = (string)$this->cfg->get('MCP_TOKEN');
        $static = $token !== '' && $token !== 'change-me' && hash_equals('Bearer ' . $token, $auth);
        $bearer = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
        if (!$static && !$oauth->validate($bearer)) {
            header('WWW-Authenticate: ' . $oauth->challengeHeader());
            $this->out(401, ['error' => 'unauthorized']);
        }

        // 3) ไม่ใช้ SSE stream / session → GET, DELETE ตอบ 405
        if ($method !== 'POST') {
            header('Allow: POST');
            $this->out(405, ['error' => 'method not allowed']);
        }

        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) {
            $this->out(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
        }

        $batch = array_is_list($body) ? $body : [$body];
        $responses = [];
        foreach ($batch as $msg) {
            $r = $this->server->dispatch($msg);
            if ($r !== null) $responses[] = $r;
        }
        if (!$responses) { http_response_code(202); exit; }   // notification/response อย่างเดียว
        $this->out(200, array_is_list($body) ? $responses : $responses[0]);
    }

    private function out(int $code, array $data): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
