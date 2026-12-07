<?php
namespace Mcp;

final class Config
{
    private function __construct(private array $v, public readonly string $root) {}

    public static function load(string $root): self
    {
        $file = $root . '/config.php';
        $v = is_file($file) ? require $file : require $root . '/config.example.php';
        foreach ($v as $k => $def) {               // env ทับค่าในไฟล์ (เหมาะกับ LAMP/Docker)
            $env = getenv($k);
            if ($env !== false) $v[$k] = is_bool($def) ? filter_var($env, FILTER_VALIDATE_BOOL) : $env;
        }
        // เวลาที่แสดงทั้งระบบ (tool, ผู้ช่วย AI, log) — php.ini ของ XAMPP มักตั้ง Europe/Berlin
        $tz = (string)($v['TIMEZONE'] ?? '') ?: 'Asia/Bangkok';
        if (!@date_default_timezone_set($tz)) date_default_timezone_set('Asia/Bangkok');
        return new self($v, $root);
    }

    public function get(string $k, mixed $default = null): mixed { return $this->v[$k] ?? $default; }

    /** สำเนาที่ทับบางค่า (ใช้จำกัดเครื่องตามที่ผู้ใช้ได้รับมอบหมาย) */
    public function with(array $override): self { return new self(array_replace($this->v, $override), $this->root); }
}
