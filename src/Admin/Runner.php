<?php
declare(strict_types=1);

namespace Mcp\Admin;

use Mcp\Config;

/** รันคำสั่งจากแคตตาล็อก (Commands) เท่านั้น */
final class Runner
{
    public function __construct(private Config $cfg, private string $root) {}

    /** @return array{ok:bool,msg:string,out:string,code:int} */
    public function run(string $id): array
    {
        $c = Commands::get($id);
        if ($c === null || $c['cmd'] === null) return $this->fail('ไม่พบคำสั่งนี้สำหรับระบบปฏิบัติการของคุณ');
        if (!Commands::runAllowed($this->cfg)) {
            return $this->fail('การรันจากหน้าเว็บถูกปิดอยู่ (ALLOW_RUN) หรือคุณไม่ได้เรียกจาก localhost — กด "คัดลอก" แล้วไปรันในเทอร์มินัลแทน');
        }
        if (!$c['runnable']) return $this->fail('คำสั่งนี้ต้องรันด้วยสิทธิ์ผู้ดูแลระบบ — กด "คัดลอก" แล้วรันในเทอร์มินัลเอง');
        if (!Env::procAvailable()) return $this->fail('proc_open ถูกปิดใน php.ini จึงรันจากหน้าเว็บไม่ได้');

        $cmd = $c['cmd'];
        if ($c['root']) {
            if (!Env::canSudo()) return $this->fail('บัญชีของเว็บเซิร์ฟเวอร์ใช้ sudo โดยไม่ถามรหัสผ่านไม่ได้ — คัดลอกคำสั่งไปรันเองในเทอร์มินัล');
            if (Env::isRoot()) $cmd = str_replace('sudo ', '', $cmd);
        }

        @set_time_limit(0);
        $argv = PHP_OS_FAMILY === 'Windows'
            ? ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $cmd]
            : ['sh', '-c', $cmd];
        $r = Env::run($argv, 280, $this->root);

        $ok = $r['code'] === 0 && !$r['timeout'];
        $msg = $r['timeout'] ? 'หมดเวลา (280 วินาที) — คำสั่งอาจยังทำงานต่อ ตรวจสอบในเทอร์มินัล' : ($ok ? 'สำเร็จ' : 'ล้มเหลว (exit ' . $r['code'] . ')');
        return ['ok' => $ok, 'msg' => $msg, 'out' => $r['out'], 'code' => $r['code']];
    }

    private function fail(string $m): array
    {
        return ['ok' => false, 'msg' => $m, 'out' => '', 'code' => -1];
    }
}
