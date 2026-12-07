<?php
declare(strict_types=1);

namespace Mcp\Admin;

/** เขียน config.php (ผสานค่าเดิมจาก config.php หรือ config.example.php) */
final class ConfigWriter
{
    /** @return array<string,mixed> */
    public static function merged(string $root, array $changes): array
    {
        $file = is_file($root . '/config.php') ? $root . '/config.php' : $root . '/config.example.php';
        $v = (array)require $file;
        return array_replace($v, $changes);
    }

    public static function render(array $v): string
    {
        return "<?php\n// สร้างโดยหน้า Setup ของ MCP Manager — แก้ไขเองได้\nreturn " . var_export($v, true) . ";\n";
    }

    /** @return bool true ถ้าเขียนไฟล์ได้ */
    public static function save(string $root, array $changes): bool
    {
        $php = self::render(self::merged($root, $changes));
        $file = $root . '/config.php';
        if (@file_put_contents($file, $php, LOCK_EX) === false) return false;
        // OPcache (เปิดเป็นค่าเริ่มต้นบน LAMP) จะคืนไฟล์เวอร์ชันเก่าจนกว่าจะครบ revalidate_freq → ล้างทันที
        if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
        clearstatcache(true, $file);
        return true;
    }
}
