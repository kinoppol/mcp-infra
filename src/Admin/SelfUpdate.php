<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\Config;

/**
 * อัปเดตระบบจาก git (หน้า ระบบ › อัปเดตระบบ — admin เท่านั้น)
 * รันเฉพาะคำสั่ง git ที่กำหนดไว้ (ไม่รับข้อความคำสั่งจากผู้ใช้) · ปิดได้ด้วย SELF_UPDATE => false
 * อัปเดต = git fetch แล้ว reset --hard ไปที่ upstream (config.php / logs/ อยู่ใน .gitignore จึงไม่ถูกแตะ)
 */
final class SelfUpdate
{
    public function __construct(private Config $cfg, private string $root) {}

    /** เหตุผลที่ใช้ไม่ได้ ('' = ใช้ได้) */
    public function unavailable(): string
    {
        $v = $this->cfg->get('SELF_UPDATE', true);
        if ($v === false || $v === '0' || strtolower((string)$v) === 'false') return 'ปิดไว้ใน config.php (SELF_UPDATE => false)';
        if (!is_dir($this->root . '/.git')) return 'โฟลเดอร์ระบบไม่ได้ติดตั้งด้วย git clone (ไม่พบ .git)';
        if (!Env::procAvailable()) return 'proc_open ถูกปิดใน php.ini จึงสั่ง git จากหน้าเว็บไม่ได้';
        $r = $this->git(['--version'], 10);
        if ($r['code'] !== 0) return 'ไม่พบคำสั่ง git บนเซิร์ฟเวอร์ (ติดตั้ง: apt-get install -y git)';
        return '';
    }

    /** บัญชีเว็บเซิร์ฟเวอร์เขียน .git และไฟล์โปรเจกต์ได้ไหม ('' = ได้) */
    public function permissionProblem(): string
    {
        // ตรวจทุกโฟลเดอร์ + ทุกไฟล์ใน .git (ไฟล์ที่ root สร้างไว้ตอนสั่ง git ด้วย root เช่น .git/FETCH_HEAD ทำให้ fetch ล้ม)
        $bad = [];
        $root = rtrim($this->root, '/\\');
        if (!is_writable($root)) $bad[] = '.';
        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            fn(\SplFileInfo $f) => !($f->isDir() && in_array($f->getFilename(), ['logs', 'node_modules'], true) && dirname($f->getPathname()) === $root)
        ), \RecursiveIteratorIterator::SELF_FIRST);
        // Linux: ไฟล์ทุกตัวต้องเป็นของบัญชีเว็บ (object ของ git เป็นไฟล์อ่านอย่างเดียวโดยปกติ จึงดูเจ้าของแทนสิทธิ์เขียน)
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        foreach ($it as $f) {
            if ($f->isLink()) continue;
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
            $wrong = $uid !== null ? @fileowner($f->getPathname()) !== $uid
                : ($f->isDir() || (str_starts_with($rel, '.git/') && !str_starts_with($rel, '.git/objects/'))) && !is_writable($f->getPathname());
            if ($wrong) {
                $bad[] = $rel;
                if (count($bad) >= 200) break;
            }
        }
        if (!$bad) return '';
        $who = 'www-data'; $grp = 'www-data';
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $who = posix_getpwuid(posix_geteuid())['name'] ?? $who;
            $grp = function_exists('posix_getgrgid') ? (posix_getgrgid(posix_getegid())['name'] ?? $who) : $who;
        }
        return "$who เขียนไฟล์ของระบบได้ไม่ครบ (เช่น " . $bad[0] . (count($bad) > 1 ? ' และอีก ' . (count($bad) - 1) . (count($bad) >= 200 ? '+' : '') . ' รายการ' : '')
            . ') มักเกิดจากเคยสั่ง git ด้วย root — แก้ครั้งเดียวบนเซิร์ฟเวอร์: chown -R ' . $who . ':' . $grp . ' ' . $root
            . ' · ต่อไปให้อัปเดตผ่านปุ่มนี้ หรือสั่งด้วย sudo -u ' . $who . ' git -C ' . $root . ' pull';
    }

    /** สถานะปัจจุบัน (ไม่ใช้เครือข่าย) */
    public function status(): array
    {
        $head = $this->git(['log', '-1', '--format=%h%x09%s%x09%ci'], 10);
        [$hash, $subject, $date] = explode("\t", trim($head['out'])) + ['', '', ''];
        $branch = trim($this->git(['rev-parse', '--abbrev-ref', 'HEAD'], 10)['out']);
        $dirty = array_values(array_filter(explode("\n", rtrim($this->git(['status', '--porcelain', '--untracked-files=no'], 20)['out']))));
        return ['hash' => $hash, 'subject' => $subject, 'date' => $date, 'branch' => $branch, 'upstream' => $this->upstream(), 'dirty' => $dirty];
    }

    /** ดึงข้อมูลจาก remote แล้วบอก commit ที่ยังไม่มี */
    public function check(): array
    {
        if (($p = $this->permissionProblem()) !== '') return ['ok' => false, 'msg' => $p, 'out' => ''];
        $f = $this->fetch();
        if (!$f['ok']) return $f;
        $up = $this->upstream();
        $log = $this->git(['log', '--format=%h%x09%s%x09%ci', 'HEAD..' . $up], 20);
        $items = [];
        foreach (array_filter(explode("\n", trim($log['out']))) as $l) {
            [$h, $s, $d] = explode("\t", $l) + ['', '', ''];
            $items[] = ['hash' => $h, 'subject' => $s, 'date' => $d];
        }
        return ['ok' => true, 'msg' => $items ? 'มีอัปเดต ' . count($items) . ' รายการจาก ' . $up : 'เป็นรุ่นล่าสุดแล้ว (' . $up . ')', 'items' => $items, 'out' => $f['out']];
    }

    /** fetch + reset --hard upstream */
    public function update(): array
    {
        if (($p = $this->permissionProblem()) !== '') return ['ok' => false, 'msg' => $p, 'out' => ''];
        $before = trim($this->git(['rev-parse', '--short', 'HEAD'], 10)['out']);
        $f = $this->fetch();
        if (!$f['ok']) return $f;
        $up = $this->upstream();
        $r = $this->git(['reset', '--hard', $up], 120);
        $out = $f['out'] . "\n" . $r['out'];
        if ($r['code'] !== 0) return ['ok' => false, 'msg' => 'git reset ล้มเหลว (exit ' . $r['code'] . ')', 'out' => $out];
        $after = trim($this->git(['rev-parse', '--short', 'HEAD'], 10)['out']);
        if (function_exists('opcache_reset')) @opcache_reset();
        return ['ok' => true, 'msg' => $before === $after ? "เป็นรุ่นล่าสุดอยู่แล้ว ($after)" : "อัปเดตแล้ว $before → $after", 'out' => trim($out), 'before' => $before, 'after' => $after];
    }

    private function fetch(): array
    {
        // DNS ของบางเครือข่ายแปลงชื่อพลาดเป็นครั้งคราว → ลองซ้ำอีก 2 ครั้งก่อนแจ้งว่าล้มเหลว
        for ($i = 0; $i < 3; $i++) {
            if ($i) sleep(2);
            $r = $this->git(['fetch', '--prune', 'origin'], 120);
            if ($r['code'] === 0 || !str_contains($r['out'], 'Could not resolve host')) break;
        }
        if ($r['code'] === 0) return ['ok' => true, 'msg' => '', 'out' => $r['out']];
        $hint = preg_match('/Could not resolve host:\s*([A-Za-z0-9.-]+)/', $r['out'], $m) ? ' — ' . $this->dnsHint($m[1])
            : (preg_match('/Authentication|could not read Username|Permission denied \(publickey\)/i', $r['out'])
            ? ' — บัญชีเว็บเซิร์ฟเวอร์ไม่มีสิทธิ์ดึงจาก remote (repo ส่วนตัวต้องตั้ง deploy key/credential ให้บัญชีนี้)'
            : (preg_match('/Permission denied|unable to (create|write)|insufficient permission/i', $r['out']) ? ' — ' . ($this->permissionProblem() ?: 'สิทธิ์เขียนไฟล์ไม่พอ') : ''));
        return ['ok' => false, 'msg' => ($r['timeout'] ? 'git fetch หมดเวลา' : 'git fetch ล้มเหลว (exit ' . $r['code'] . ')') . $hint, 'out' => $r['out']];
    }

    /** หาสาเหตุที่ git (รันด้วยบัญชีเว็บ) แปลงชื่อโฮสต์ไม่ได้ */
    private function dnsHint(string $host): string
    {
        $who = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data') : 'บัญชีเว็บเซิร์ฟเวอร์';
        $notes = [];
        foreach (['/etc/resolv.conf', '/etc/nsswitch.conf', '/etc/hosts'] as $f) {
            if (PHP_OS_FAMILY !== 'Windows' && file_exists($f) && !is_readable($f)) $notes[] = "$who อ่าน $f ไม่ได้ (แก้: chmod 644 " . (realpath($f) ?: $f) . ')';
        }
        if ($notes) return implode(' · ', $notes);
        $ip = @gethostbyname($host);
        if ($ip !== $host) {
            return "PHP แปลง $host ได้ ($ip) แต่ git ที่รันจากเว็บแปลงไม่ได้ — มักเกิดจาก php-fpm ถูกจำกัดเครือข่ายใน systemd หรือเครื่องต้องออกเน็ตผ่าน proxy"
                . ' (ทดสอบบนเซิร์ฟเวอร์: sudo -u ' . $who . ' git -C ' . $this->root . ' fetch)';
        }
        $ns = [];
        if (is_readable('/etc/resolv.conf') && preg_match_all('/^\s*nameserver\s+(\S+)/m', (string)@file_get_contents('/etc/resolv.conf'), $mm)) $ns = $mm[1];
        return "เซิร์ฟเวอร์แปลงชื่อ $host ไม่ได้ในขณะนี้" . ($ns ? ' (DNS: ' . implode(', ', $ns) . ')' : ' (ไม่พบ nameserver ใน /etc/resolv.conf)')
            . ' — ตรวจ DNS ของเครื่อง/ไฟร์วอลล์ แล้วลองใหม่ · ทดสอบบนเซิร์ฟเวอร์: sudo -u ' . $who . ' getent hosts ' . $host;
    }

    private function upstream(): string
    {
        $r = $this->git(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}'], 10);
        $u = trim($r['out']);
        return $r['code'] === 0 && $u !== '' ? $u : 'origin/main';
    }

    /** @return array{code:int,out:string,timeout:bool} */
    private function git(array $args, int $timeout): array
    {
        $home = is_dir($this->root . '/logs') ? $this->root . '/logs' : sys_get_temp_dir();
        return Env::run(['git', '-c', 'safe.directory=' . $this->root, '-c', 'core.quotepath=off', ...$args], $timeout, $this->root,
            ['GIT_TERMINAL_PROMPT' => '0', 'HOME' => getenv('HOME') ?: $home, 'LC_ALL' => 'C']);
    }
}
