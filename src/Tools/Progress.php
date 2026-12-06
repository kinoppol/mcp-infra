<?php
namespace Mcp\Tools;

/** ช่องทางให้ tool ที่ใช้เวลานาน (เช่น รออุปกรณ์รีบูต) รายงานความคืบหน้าให้หน้าเว็บ — ไม่มีผู้ฟังก็ไม่ทำอะไร */
final class Progress
{
    /** @var ?\Closure(string):void */
    public static ?\Closure $listener = null;

    public static function emit(string $text): void
    {
        if (self::$listener) (self::$listener)($text);
    }

    /**
     * วนเช็กจนกว่า $check คืน [true, ข้อความ] หรือหมดเวลา
     * @param callable(int $elapsed):array{0:bool,1:string,2?:array} $check
     */
    public static function poll(int $minWait, int $timeout, int $every, callable $check): array
    {
        $t0 = time();
        @set_time_limit($timeout + 120);
        $last = null; $seenDown = false;
        while (true) {
            $elapsed = time() - $t0;
            try { $r = $check($elapsed); } catch (\Throwable $e) { $r = [false, 'อ่านสถานะไม่ได้: ' . mb_substr($e->getMessage(), 0, 120)]; }
            [$ok, $msg] = $r; $last = $r[2] ?? $last;
            if (!$ok) $seenDown = true;
            self::emit("รออุปกรณ์กลับมา… {$elapsed} วิ · $msg");
            if ($ok && $elapsed >= $minWait) return ['back_online' => true, 'waited_seconds' => $elapsed, 'saw_offline' => $seenDown, 'status' => $msg, 'device' => $last];
            if ($elapsed >= $timeout) return ['back_online' => false, 'waited_seconds' => $elapsed, 'saw_offline' => $seenDown, 'status' => $msg, 'device' => $last,
                'note' => 'ยังไม่กลับมาภายในเวลาที่รอ — อาจยังบูตไม่เสร็จ ลองรออีกครั้ง หรือ power-cycle พอร์ต PoE / ตัดไฟที่หน้างาน'];
            sleep(max(5, $every));
        }
    }
}
