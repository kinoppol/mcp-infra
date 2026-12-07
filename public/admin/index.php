<?php
// หน้าจัดการ MCP Server (Web UI) — เปิดที่ /admin/
// ไฟล์นี้ต้องรันได้บน PHP รุ่นเก่า (ไม่ใช้ไวยากรณ์ใหม่) เพื่อแสดงข้อความแทน HTTP 500
$root = dirname(__DIR__, 2);
function mcp_boot_fail($title, $msg)
{
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>MCP Manager</title><div style="font-family:sans-serif;max-width:640px;margin:10vh auto;padding:24px;border:1px solid #ddd;border-radius:12px">'
        . '<h2>' . htmlspecialchars($title) . '</h2><p>' . $msg . '</p></div>';
    exit;
}
if (version_compare(PHP_VERSION, '8.2.0', '<')) {
    mcp_boot_fail('PHP รุ่นเก่าเกินไป', 'ต้องใช้ PHP 8.2 ขึ้นไป — เครื่องนี้เป็น ' . htmlspecialchars(PHP_VERSION) . ' (' . PHP_SAPI . ')');
}
if (!is_file($root . '/config.php') && !is_file($root . '/config.example.php')) {
    mcp_boot_fail('ไฟล์ไม่ครบ', 'ไม่พบ config.example.php ในโฟลเดอร์ ' . htmlspecialchars($root) . ' — อัปโหลดไฟล์โปรเจกต์ให้ครบ');
}
if (!is_dir($root . '/logs')) @mkdir($root . '/logs', 0775, true);
if (!is_writable($root . '/logs')) {
    mcp_boot_fail('เขียนโฟลเดอร์ logs ไม่ได้', 'ให้เว็บเซิร์ฟเวอร์เขียนได้ เช่น <code>sudo chown -R www-data ' . htmlspecialchars($root) . '/logs</code> (และไฟล์ config.php ถ้ามี)');
}
require $root . '/src/bootstrap.php';
try {
    (new Mcp\Admin\App($root))->run();
} catch (Throwable $e) {
    error_log('[admin boot] ' . $e);
    mcp_boot_fail('เกิดข้อผิดพลาด', htmlspecialchars($e->getMessage()) . '<br><small>รายละเอียดใน logs/admin-error.log</small>');
}
