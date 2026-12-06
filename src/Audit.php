<?php
namespace Mcp;

use Mcp\Admin\Store;

final class Audit
{
    /** บันทึกการเรียก tool ที่แก้ไขระบบ: logs/audit.log, ตาราง mcp_audit และประวัติในหน้า admin (เรียกผ่าน MCP endpoint) */
    public static function log(Config $cfg, string $tool, array $args, string $status, ?array $user = null): void
    {
        unset($args['password'], $args['confirm']);
        $who = $user['username'] ?? 'cli';
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        $line = json_encode(['time' => date('c'), 'ip' => $ip, 'user' => $who, 'via' => $user['via'] ?? 'cli',
            'tool' => $tool, 'args' => $args, 'status' => $status], JSON_UNESCAPED_UNICODE);
        @file_put_contents($cfg->root . '/logs/audit.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        $json = json_encode($args, JSON_UNESCAPED_UNICODE);
        try {
            try {
                Db::pdo($cfg)->prepare('INSERT INTO mcp_audit (tool, args, status, client_ip, username) VALUES (?,?,?,?,?)')
                    ->execute([$tool, $json, $status, $ip, $who]);
            } catch (\PDOException) {   // ตารางเดิมยังไม่มีคอลัมน์ username
                Db::pdo($cfg)->prepare('INSERT INTO mcp_audit (tool, args, status, client_ip) VALUES (?,?,?,?)')
                    ->execute([$tool, $json, $status . " [$who]", $ip]);
            }
        } catch (\Throwable) { /* ไม่มีตาราง/DB ก็ข้าม */ }

        // ผู้ช่วย AI ในหน้าเว็บ (via=session) บันทึกประวัติเองอยู่แล้ว
        if ($user !== null && ($user['via'] ?? '') !== 'session' && Store::configured($cfg)) {
            try {
                (new Store(Store::connect($cfg)))->log($who, 'mcp_tool_run', $tool . ($status === 'ok' ? '' : ' (error)') . ' · ' . $user['via'],
                    $status === 'ok' ? 0 : 1, $json . ($status === 'ok' ? '' : "\n" . $status));
            } catch (\Throwable) {}
        }
    }
}
