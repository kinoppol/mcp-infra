<?php
declare(strict_types=1);

namespace Mcp\Admin;

/** เทมเพลต MCP Server ยอดนิยม — กดแล้วเติมฟอร์มให้ทันที */
final class Presets
{
    /** @return array<string,array<string,mixed>> */
    public static function all(string $publicUrl = '', string $token = ''): array
    {
        $win = PHP_OS_FAMILY === 'Windows';
        $dir = $win ? 'C:\\Users\\Public' : '/tmp';
        return [
            'infra' => [
                'title' => 'infra-mcp (ตัวนี้ — Proxmox/RADIUS/pfSense)', 'needs' => [],
                'name' => 'infra', 'description' => 'MCP Server ของโปรเจกต์นี้', 'transport' => 'http',
                'url' => $publicUrl, 'headers' => ['Authorization' => 'Bearer ' . $token], 'verify_ssl' => true,
            ],
            'filesystem' => [
                'title' => 'Filesystem — อ่าน/เขียนไฟล์ในโฟลเดอร์ที่กำหนด', 'needs' => ['npx'],
                'name' => 'filesystem', 'description' => 'เข้าถึงไฟล์ในโฟลเดอร์ที่อนุญาต', 'transport' => 'stdio',
                'command' => 'npx', 'args' => ['-y', '@modelcontextprotocol/server-filesystem', $dir],
            ],
            'memory' => [
                'title' => 'Memory — ความจำแบบ knowledge graph', 'needs' => ['npx'],
                'name' => 'memory', 'description' => 'เก็บความจำระหว่างบทสนทนา', 'transport' => 'stdio',
                'command' => 'npx', 'args' => ['-y', '@modelcontextprotocol/server-memory'],
            ],
            'sequential-thinking' => [
                'title' => 'Sequential Thinking — แก้ปัญหาเป็นขั้นตอน', 'needs' => ['npx'],
                'name' => 'sequential-thinking', 'description' => 'ช่วยคิดเป็นลำดับขั้น', 'transport' => 'stdio',
                'command' => 'npx', 'args' => ['-y', '@modelcontextprotocol/server-sequential-thinking'],
            ],
            'playwright' => [
                'title' => 'Playwright — ควบคุมเบราว์เซอร์', 'needs' => ['npx'],
                'name' => 'playwright', 'description' => 'ทดสอบ/ควบคุมเว็บเบราว์เซอร์', 'transport' => 'stdio',
                'command' => 'npx', 'args' => ['-y', '@playwright/mcp@latest'],
            ],
            'fetch' => [
                'title' => 'Fetch — ดึงหน้าเว็บเป็น Markdown', 'needs' => ['uvx'],
                'name' => 'fetch', 'description' => 'ดึงเนื้อหาจาก URL', 'transport' => 'stdio',
                'command' => 'uvx', 'args' => ['mcp-server-fetch'],
            ],
            'git' => [
                'title' => 'Git — อ่าน/ค้นประวัติ repository', 'needs' => ['uvx', 'git'],
                'name' => 'git', 'description' => 'จัดการ git repository', 'transport' => 'stdio',
                'command' => 'uvx', 'args' => ['mcp-server-git', '--repository', $dir],
            ],
        ];
    }
}
