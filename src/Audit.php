<?php
namespace Mcp;

final class Audit
{
    public static function log(Config $cfg, string $tool, array $args, string $status): void
    {
        unset($args['password']);
        $line = json_encode(['time' => date('c'), 'ip' => $_SERVER['REMOTE_ADDR'] ?? 'cli',
            'tool' => $tool, 'args' => $args, 'status' => $status], JSON_UNESCAPED_UNICODE);
        @file_put_contents($cfg->root . '/logs/audit.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        try {
            Db::pdo($cfg)->prepare('INSERT INTO mcp_audit (tool, args, status, client_ip) VALUES (?,?,?,?)')
                ->execute([$tool, json_encode($args, JSON_UNESCAPED_UNICODE), $status, $_SERVER['REMOTE_ADDR'] ?? 'cli']);
        } catch (\Throwable) { /* ไม่มีตาราง/DB ก็ข้าม */ }
    }
}
