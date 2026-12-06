<?php
namespace Mcp\Tools;

/**
 * RouterOS API ดั้งเดิม (TCP 8728, TLS 8729) — ใช้ได้ทั้ง RouterOS v6 และ v7
 * แปลงคำขอรูปแบบ REST (GET/POST/PUT/PATCH/DELETE + path) เป็นคำสั่ง API เพื่อให้ tool ชุดเดียวกันใช้ได้ทั้งสองแบบ
 */
final class RouterOsApi
{
    /** @var array<string, resource> การเชื่อมต่อที่ล็อกอินแล้ว (ใช้ซ้ำตลอดคำขอนี้) */
    private static array $conn = [];

    /** path ที่เป็นค่าเดี่ยว (REST คืน object ไม่ใช่ list) */
    private const SINGLE = ['/system/resource', '/system/identity', '/system/routerboard', '/system/clock', '/ip/dns',
        '/system/package/update', '/ip/cloud', '/snmp', '/system/ntp/client', '/ip/settings', '/interface/bridge/settings'];

    public static function call(array $h, string $method, string $path, ?array $body = null): mixed
    {
        $body = (array)$body;
        $segs = array_map('rawurldecode', explode('/', trim($path, '/')));
        $last = (string)end($segs);
        $id = str_starts_with($last, '*') ? $last : null;
        $base = '/' . implode('/', $id !== null ? array_slice($segs, 0, -1) : $segs);
        $attrs = fn(array $b) => array_map(fn($k, $v) => '=' . $k . '=' . (is_bool($v) ? ($v ? 'true' : 'false') : (string)$v), array_keys($b), $b);

        switch ($method) {
            case 'GET':
                if ($id !== null) {
                    $r = self::run($h, [$base . '/print', '?.id=' . $id]);
                    if (!$r) throw new \RuntimeException("RouterOS HTTP 404: no such item ($id)");
                    return $r[0];
                }
                $r = self::run($h, [$base . '/print']);
                return in_array($base, self::SINGLE, true) ? ($r[0] ?? []) : $r;
            case 'POST':   // คำสั่ง เช่น /system/reboot, /interface/ethernet/monitor
                return self::run($h, array_merge([$base], $attrs($body)));
            case 'PUT':    // เพิ่มรายการ
                $ret = self::run($h, array_merge([$base . '/add'], $attrs($body)), $done);
                return ['.id' => $done['ret'] ?? ''] + $body;
            case 'PATCH':
                if ($id === null) return self::run($h, array_merge([$base . '/set'], $attrs($body)));
                return self::run($h, array_merge([$base . '/set', '=.id=' . $id], $attrs($body)));
            case 'DELETE':
                return self::run($h, [$base . '/remove', '=.id=' . (string)$id]);
        }
        throw new \InvalidArgumentException("method $method ไม่รองรับ");
    }

    /** ส่งคำสั่งแล้วอ่านผลจนเจอ !done — คืน list ของ !re (attribute => value) */
    private static function run(array $h, array $words, ?array &$done = null): array
    {
        $key = $h['host'] . ':' . $h['port'] . '/' . $h['username'];
        for ($try = 0; ; $try++) {
            $s = self::$conn[$key] ??= self::open($h);
            try {
                stream_set_timeout($s, Mikrotik::slow($words[0]) ? 600 : 30);
                self::write($s, $words);
                return self::read($s, $done);
            } catch (ConnectionLost $e) {
                unset(self::$conn[$key]);
                if ($try === 0 && $e->beforeReply) continue;   // การเชื่อมต่อเก่าหลุด ลองเปิดใหม่ 1 ครั้ง
                throw new \RuntimeException('RouterOS API: connection closed (' . $e->getMessage() . ')');
            }
        }
    }

    private static function open(array $h)
    {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => $h['verify_ssl'], 'verify_peer_name' => $h['verify_ssl'],
            'allow_self_signed' => !$h['verify_ssl'], 'security_level' => 0]]);
        $uri = ($h['tls'] ? 'tls://' : 'tcp://') . $h['host'] . ':' . $h['port'];
        $s = @stream_socket_client($uri, $errno, $err, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) throw new \RuntimeException("เชื่อมต่อไม่ได้: $uri — " . ($err ?: "error $errno") . ($h['tls'] ? '' : ' (ตรวจว่าเปิด service api และอนุญาต IP ของเครื่องนี้)'));
        stream_set_timeout($s, 30);
        try {
            self::write($s, ['/login', '=name=' . $h['username'], '=password=' . $h['password']]);
            self::read($s, $done);
            if (isset($done['ret'])) {   // RouterOS ก่อน 6.43: challenge-response แบบ MD5
                $resp = '00' . md5("\0" . $h['password'] . pack('H*', $done['ret']));
                self::write($s, ['/login', '=name=' . $h['username'], '=response=' . $resp]);
                self::read($s, $done);
            }
        } catch (ConnectionLost $e) {
            throw new \RuntimeException('RouterOS API: เครื่องตัดการเชื่อมต่อระหว่างล็อกอิน (' . $e->getMessage() . ')');
        } catch (\RuntimeException $e) {
            fclose($s);
            throw new \RuntimeException('RouterOS HTTP 401: ' . $e->getMessage());
        }
        return $s;
    }

    private static function write($s, array $words): void
    {
        $buf = '';
        foreach ($words as $w) $buf .= self::len(strlen($w)) . $w;
        $buf .= "\0";
        for ($o = 0, $n = strlen($buf); $o < $n; $o += $k) {
            $k = @fwrite($s, substr($buf, $o));
            if (!$k) throw new ConnectionLost('write failed', true);
        }
    }

    private static function len(int $l): string
    {
        return match (true) {
            $l < 0x80 => chr($l),
            $l < 0x4000 => pack('n', $l | 0x8000),
            $l < 0x200000 => substr(pack('N', $l | 0xC00000), 1),
            $l < 0x10000000 => pack('N', $l | 0xE0000000),
            default => "\xF0" . pack('N', $l),
        };
    }

    private static function readLen($s, bool $first): int
    {
        $c = self::bytes($s, 1, $first);
        $b = ord($c);
        if ($b < 0x80) return $b;
        if ($b < 0xC0) return (($b & 0x3F) << 8) | ord(self::bytes($s, 1));
        if ($b < 0xE0) { $x = self::bytes($s, 2); return (($b & 0x1F) << 16) | (ord($x[0]) << 8) | ord($x[1]); }
        if ($b < 0xF0) { $x = self::bytes($s, 3); return (($b & 0x0F) << 24) | (ord($x[0]) << 16) | (ord($x[1]) << 8) | ord($x[2]); }
        return unpack('N', self::bytes($s, 4))[1];
    }

    private static function bytes($s, int $n, bool $first = false): string
    {
        $out = '';
        while (strlen($out) < $n) {
            $chunk = @fread($s, $n - strlen($out));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($s);
                throw new ConnectionLost($meta['timed_out'] ? 'timed out' : 'connection reset', $first);
            }
            $out .= $chunk;
        }
        return $out;
    }

    /** อ่านจนเจอ !done · !trap → exception (หลังอ่าน !done ที่ตามมาแล้ว) */
    private static function read($s, ?array &$done = null): array
    {
        $rows = []; $trap = null; $first = true;
        while (true) {
            $words = [];
            while (($l = self::readLen($s, $first)) > 0) { $words[] = self::bytes($s, $l); $first = false; }
            if (!$words) continue;
            $type = array_shift($words);
            $attr = [];
            foreach ($words as $w) {
                if ($w[0] === '=') { $p = strpos($w, '=', 1); $p === false ? $attr[substr($w, 1)] = '' : $attr[substr($w, 1, $p - 1)] = substr($w, $p + 1); }
            }
            if ($type === '!re') $rows[] = $attr;
            elseif ($type === '!trap') $trap ??= $attr['message'] ?? 'error';
            elseif ($type === '!fatal') throw new ConnectionLost($words[0] ?? 'fatal', false);
            elseif ($type === '!done') {
                $done = $attr;
                if ($trap !== null) throw new \RuntimeException(self::hint($trap));
                return $rows;
            }
        }
    }

    private static function hint(string $m): string
    {
        $h = match (true) {
            str_contains($m, 'no such command') => ' (RouterOS รุ่นนี้ไม่มีคำสั่ง/ฟีเจอร์นี้)',
            str_contains($m, 'not enough permissions') => ' (สิทธิ์ของ user ไม่พอ — ต้องมี write/reboot สำหรับคำสั่งแก้ไข)',
            str_contains($m, 'invalid user name or password') || str_contains($m, 'cannot log in') => ' (username/password ไม่ถูกต้อง หรือ user group ไม่มีสิทธิ์ api)',
            default => '',
        };
        return "RouterOS: $m$h";
    }
}

final class ConnectionLost extends \RuntimeException
{
    public function __construct(string $msg, public bool $beforeReply) { parent::__construct($msg); }
}
