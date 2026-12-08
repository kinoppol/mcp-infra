<?php
declare(strict_types=1);

namespace Mcp\Admin;

/** ตรวจ OS + รันโปรเซสย่อยแบบข้ามแพลตฟอร์ม (Windows/Linux) พร้อม timeout */
final class Env
{
    public static function os(): string
    {
        return match (PHP_OS_FAMILY) {
            'Windows' => 'windows',
            'Darwin'  => 'mac',
            'Linux'   => preg_match('/^(ID|ID_LIKE)=.*\b(debian|ubuntu)\b/mi', self::osRelease()) ? 'debian' : 'linux',
            default   => 'other',
        };
    }

    public static function osRelease(): string
    {
        return PHP_OS_FAMILY === 'Linux' ? (string)@file_get_contents('/etc/os-release') : '';
    }

    public static function isUbuntu(): bool
    {
        return (bool)preg_match('/^ID=("?)ubuntu\1$/mi', self::osRelease());
    }

    public static function osLabel(): string
    {
        if (PHP_OS_FAMILY === 'Linux' && preg_match('/^PRETTY_NAME="?([^"\n]+)/m', self::osRelease(), $m)) return $m[1];
        return php_uname('s') . ' ' . php_uname('r');
    }

    public static function procAvailable(): bool
    {
        if (!function_exists('proc_open')) return false;
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        return !in_array('proc_open', $disabled, true);
    }

    public static function isLoopback(): bool
    {
        return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    }

    public static function isRoot(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    public static function isHttps(): bool
    {
        return ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    /**
     * รันคำสั่ง (แบบ array ไม่ผ่าน shell) แล้วรอจบ/หมดเวลา
     * @return array{code:int,out:string,timeout:bool}
     */
    /** @param ?array<string,string> $env ตัวแปรเพิ่มเติม (รวมกับ environment เดิม) */
    public static function run(array $argv, int $timeout = 30, ?string $cwd = null, ?array $env = null): array
    {
        if (!self::procAvailable()) return ['code' => -1, 'out' => 'proc_open ถูกปิดใช้งานใน php.ini (disable_functions)', 'timeout' => false];

        $tmp = tempnam(sys_get_temp_dir(), 'mcp');
        $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['file', $tmp, 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env === null ? null : array_merge(getenv(), $env));
        if (!is_resource($proc)) {
            @unlink($tmp);
            return ['code' => -1, 'out' => 'เริ่มโปรเซสไม่ได้: ' . $argv[0], 'timeout' => false];
        }
        fclose($pipes[0]);

        $deadline = microtime(true) + $timeout;
        $timedOut = false;
        $exit = -1;
        while (true) {
            $st = proc_get_status($proc);
            if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
            if (microtime(true) > $deadline) { $timedOut = true; self::kill($proc); break; }
            usleep(50000);
        }
        proc_close($proc);

        $out = (string)@file_get_contents($tmp);
        @unlink($tmp);
        return ['code' => $timedOut ? -1 : $exit, 'out' => self::clean($out), 'timeout' => $timedOut];
    }

    /** @param resource $proc */
    public static function kill($proc): void
    {
        $pid = (int)(proc_get_status($proc)['pid'] ?? 0);
        if ($pid > 0 && PHP_OS_FAMILY === 'Windows' && function_exists('exec')) {
            @exec('taskkill /F /T /PID ' . $pid . ' >NUL 2>&1');
        }
        @proc_terminate($proc);
    }

    /** ตัดข้อมูลที่ไม่ใช่ UTF-8 / รหัสสี ANSI / จำกัดขนาด */
    public static function clean(string $s, int $max = 40000): string
    {
        $s = preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $s) ?? $s;
        if (!mb_check_encoding($s, 'UTF-8')) {
            // เอาต์พุต Windows มักเป็น code page ท้องถิ่น (Thai = CP874)
            $conv = function_exists('iconv') ? @iconv('CP874', 'UTF-8//IGNORE', $s) : false;
            $s = $conv !== false ? $conv : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        return strlen($s) > $max ? substr($s, 0, $max) . "\n… (ตัดผลลัพธ์)" : $s;
    }

    /** หา path ของโปรแกรมจาก PATH ของเว็บเซิร์ฟเวอร์ */
    public static function which(string $bin): ?string
    {
        $argv = PHP_OS_FAMILY === 'Windows' ? ['where.exe', $bin] : ['sh', '-c', 'command -v ' . escapeshellarg($bin)];
        $r = self::run($argv, 8);
        if ($r['code'] !== 0) return null;
        $first = trim((string)strtok($r['out'], "\r\n"));
        return $first !== '' ? $first : null;
    }

    /**
     * Windows: หาจากตำแหน่งติดตั้งมาตรฐาน เมื่อ PATH ของ Apache ยังไม่อัปเดต (ติดตั้งหลัง Apache เริ่มทำงาน)
     */
    public static function whichFallback(string $bin): ?string
    {
        foreach (self::extraPathDirs() as $d) foreach (['.exe', '.cmd'] as $ext) {
            if (is_file("$d\\$bin$ext")) return "$d\\$bin$ext";
        }
        return null;
    }

    /** ตำแหน่งติดตั้งมาตรฐานบน Windows ที่มีอยู่จริง (ใช้เติมให้ PATH ของโปรเซสลูก) */
    public static function extraPathDirs(): array
    {
        if (PHP_OS_FAMILY !== 'Windows') return [];
        $dirs = array_filter([
            (getenv('ProgramFiles') ?: 'C:\\Program Files') . '\\nodejs',
            (getenv('ProgramFiles(x86)') ?: 'C:\\Program Files (x86)') . '\\nodejs',
            (getenv('ProgramFiles') ?: 'C:\\Program Files') . '\\Git\\cmd',
            getenv('LOCALAPPDATA') ? getenv('LOCALAPPDATA') . '\\Microsoft\\WinGet\\Links' : null,
            getenv('LOCALAPPDATA') ? getenv('LOCALAPPDATA') . '\\Programs\\uv' : null,
            getenv('USERPROFILE') ? getenv('USERPROFILE') . '\\.local\\bin' : null,
            getenv('USERPROFILE') ? getenv('USERPROFILE') . '\\.cargo\\bin' : null,
            getenv('APPDATA') ? getenv('APPDATA') . '\\Python\\Scripts' : null,
        ]);
        return array_values(array_filter($dirs, 'is_dir'));
    }

    /** environment ของโปรเซสลูก โดยต่อท้าย PATH ด้วยตำแหน่งมาตรฐาน (แก้ปัญหา PATH เก่าหลังติดตั้งโปรแกรม) */
    public static function childEnv(array $extra = []): array
    {
        $env = getenv() ?: [];
        $key = 'PATH';
        foreach (array_keys($env) as $k) if (strcasecmp((string)$k, 'PATH') === 0) { $key = (string)$k; break; }
        $add = self::extraPathDirs();
        if ($add) $env[$key] = ($env[$key] ?? '') . PATH_SEPARATOR . implode(PATH_SEPARATOR, $add);
        return array_merge($env, array_map('strval', $extra));
    }

    public static function version(string $bin, string $arg = '--version'): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $argv = str_ends_with(strtolower($bin), '.exe') ? [$bin, $arg] : ['cmd', '/c', $bin, $arg];
        } else {
            $argv = [$bin, $arg];
        }
        $r = self::run($argv, 10);
        return trim((string)strtok($r['out'], "\r\n"));
    }

    /** sudo ใช้ได้แบบไม่ถามรหัสผ่านหรือไม่ */
    public static function canSudo(): bool
    {
        if (PHP_OS_FAMILY === 'Windows') return false;
        return self::isRoot() || self::run(['sudo', '-n', 'true'], 5)['code'] === 0;
    }
}
