<?php
namespace Mcp;

final class HttpClient
{
    public function __construct(private string $base, private array $headers, private bool $verify, private int $timeout = 20) {}

    public function request(string $method, string $path, ?array $body = null, bool $form = false): mixed
    {
        $ch = curl_init(rtrim($this->base, '/') . $path);
        $h = $this->headers;
        $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->timeout,
                 CURLOPT_SSL_VERIFYPEER => $this->verify, CURLOPT_SSL_VERIFYHOST => $this->verify ? 2 : 0];
        if ($body !== null) {
            if ($form) { $opts[CURLOPT_POSTFIELDS] = http_build_query($body); }
            else { $opts[CURLOPT_POSTFIELDS] = json_encode($body ?: new \stdClass()); $h[] = 'Content-Type: application/json'; }
        }
        $opts[CURLOPT_HTTPHEADER] = $h;
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        if ($res === false) throw new \RuntimeException('เชื่อมต่อไม่ได้: ' . curl_error($ch));
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $json = json_decode($res, true);
        if ($code >= 400) throw new \RuntimeException("HTTP $code: " . substr($res, 0, 300));
        return $json ?? $res;
    }
}
