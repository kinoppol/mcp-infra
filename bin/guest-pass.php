<?php
// งานทุกนาที: ปล่อยแขก WiFi ผ่าน Captive Portal (ดู src/GuestPass.php)
//   * * * * * www-data php /var/www/mcp-infra/bin/guest-pass.php --loop >/dev/null 2>&1
// --loop = ทำซ้ำทุก 15 วินาทีจนครบนาที เพื่อให้แขกที่เพิ่งต่อรอไม่นาน · ปิดทุกโปรไฟล์แล้ว = ไม่ทำอะไร (ทิ้ง cron ไว้ได้)
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';

$root = dirname(__DIR__);
$lock = @fopen($root . '/logs/guest-pass.lock', 'c');
if (!$lock) { fwrite(STDERR, "เขียนโฟลเดอร์ logs ไม่ได้ — รันด้วยบัญชีเว็บเซิร์ฟเวอร์ (www-data)\n"); exit(1); }
if (!flock($lock, LOCK_EX | LOCK_NB)) { echo "รอบก่อนยังทำงานอยู่\n"; exit(0); }

$loop = in_array('--loop', $argv, true); $end = time() + 50; $ok = true;
while (true) {
    $t = time();
    $gp = new Mcp\GuestPass(Mcp\Config::load($root));   // อ่านใหม่ทุกรอบ: ปิดโปรไฟล์จากหน้าเว็บแล้วมีผลทันที
    if (!$gp->hasWork()) { echo "ไม่มีโปรไฟล์ที่เปิดใช้\n"; break; }
    $r = $gp->run(); $ok = $r['ok'];
    echo date('H:i:s ') . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    $wait = max(1, 15 - (time() - $t));
    if (!$loop || !$gp->enabled() || time() + $wait > $end) break;
    sleep($wait);
}
exit($ok ? 0 : 1);
