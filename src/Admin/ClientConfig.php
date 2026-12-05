<?php
declare(strict_types=1);

namespace Mcp\Admin;

/** สร้างคำสั่ง/ไฟล์ตั้งค่าให้ MCP client ต่าง ๆ จากรายการเซิร์ฟเวอร์ */
final class ClientConfig
{
    public static function claudeCode(array $s): string
    {
        $n = self::q($s['name']);
        if ($s['transport'] === 'http') {
            $c = "claude mcp add --transport http $n " . self::q($s['url']);
            foreach ($s['headers'] as $k => $v) $c .= ' --header ' . self::q("$k: $v");
            return $c;
        }
        $c = "claude mcp add $n";
        foreach ($s['env'] as $k => $v) $c .= ' -e ' . self::q("$k=$v");
        return $c . ' -- ' . implode(' ', array_map([self::class, 'q'], [$s['command'], ...$s['args']]));
    }

    /** claude_desktop_config.json (ไม่รองรับ http ตรง ๆ → ใช้ mcp-remote) */
    public static function desktop(array $s): string
    {
        return self::json(['mcpServers' => [$s['name'] => self::desktopEntry($s)]]);
    }

    /** รายการเดียวใต้ mcpServers ของ Claude Desktop */
    public static function desktopEntry(array $s): array
    {
        if ($s['transport'] === 'http') {
            $args = ['-y', 'mcp-remote', $s['url']];
            if (str_starts_with($s['url'], 'http://')) $args[] = '--allow-http';
            foreach ($s['headers'] as $k => $v) array_push($args, '--header', "$k: $v");
            return ['command' => 'npx', 'args' => $args];
        }
        $entry = ['command' => $s['command'], 'args' => $s['args']];
        if ($s['env']) $entry['env'] = (object)$s['env'];
        return $entry;
    }

    /**
     * สคริปต์ PowerShell (Windows): หาไฟล์ config ที่แอปใช้จริง → สำรอง .bak → เพิ่ม/แทนที่เฉพาะรายการนี้ใต้ mcpServers
     * (ไม่ทับค่าอื่นของแอป) ลำดับการหา: Claude-Data (รุ่น Microsoft Store ใหม่) → %APPDATA%\Claude
     */
    public static function desktopMergePs(array $s): string
    {
        $entry = str_replace("'", "''", json_encode(self::desktopEntry($s), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $name = str_replace("'", "''", $s['name']);
        return "\$e = '$entry' | ConvertFrom-Json; "
            . "\$c = @(Get-ChildItem \"\$env:LOCALAPPDATA\\Claude-Data\\claude_*\\claude_desktop_config.json\" -ErrorAction SilentlyContinue | ForEach-Object FullName) + @(\"\$env:APPDATA\\Claude\\claude_desktop_config.json\") | Where-Object { Test-Path \$_ } | Select-Object -First 1; "
            . "if (-not \$c) { New-Item -ItemType Directory -Force \"\$env:APPDATA\\Claude\" | Out-Null; \$c = \"\$env:APPDATA\\Claude\\claude_desktop_config.json\"; [IO.File]::WriteAllText(\$c, '{}') }; "
            . "Copy-Item \$c \"\$c.bak\" -Force; "
            . "\$j = Get-Content \$c -Raw -Encoding UTF8 | ConvertFrom-Json; if (-not \$j) { \$j = [pscustomobject]@{} }; "
            . "if (-not \$j.mcpServers) { \$j | Add-Member -NotePropertyName mcpServers -NotePropertyValue ([pscustomobject]@{}) -Force }; "
            . "\$j.mcpServers | Add-Member -NotePropertyName '$name' -NotePropertyValue \$e -Force; "
            . "[IO.File]::WriteAllText(\$c, (\$j | ConvertTo-Json -Depth 50), (New-Object Text.UTF8Encoding \$false)); "
            . "\"OK: added '$name' to \$c (backup: \$c.bak)\"";
    }

    /** .mcp.json ของโปรเจกต์ (Claude Code) — รวมหลายเซิร์ฟเวอร์ */
    public static function mcpJson(array $servers): string
    {
        $m = [];
        foreach ($servers as $s) {
            if ($s['transport'] === 'http') {
                $e = ['type' => 'http', 'url' => $s['url']];
                if ($s['headers']) $e['headers'] = $s['headers'];
            } else {
                $e = ['type' => 'stdio', 'command' => $s['command'], 'args' => $s['args']];
                if ($s['env']) $e['env'] = $s['env'];
            }
            $m[$s['name']] = $e;
        }
        return self::json(['mcpServers' => (object)$m]);
    }

    private static function json(array $a): string
    {
        return json_encode($a, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function q(string $s): string
    {
        return preg_match('~^[A-Za-z0-9_@%+=:,./-]+$~', $s) ? $s : '"' . addcslashes($s, '"\\$`') . '"';
    }
}
