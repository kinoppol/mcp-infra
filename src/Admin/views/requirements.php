<?php $sum = Mcp\Admin\Requirements::summary($req); ?>
<h1>ตรวจสอบ Package และการติดตั้ง</h1>
<p class="muted">ระบบปฏิบัติการ: <?= h(Mcp\Admin\Env::osLabel()) ?> · PHP <?= h(PHP_VERSION) ?> · ผลตรวจ: ✔ <?= $sum['ok'] ?> · ▲ <?= $sum['warn'] ?> · ✖ <?= $sum['fail'] ?>
  · <a href="<?= h($app->url('requirements', ['fresh' => 1])) ?>">ตรวจใหม่</a></p>
<?php if (!$app->canRun()): ?><div class="flash warn">ปุ่ม "รันเลย" จะแสดงเป็นคำแนะนำ เพราะคุณไม่ได้เรียกจาก localhost (ตั้ง <code>ALLOW_RUN</code> เป็น true ใน config.php เพื่อเปิด)</div><?php endif; ?>
<?php require __DIR__ . '/_req.php'; ?>
<div class="card help">
  <b>หมายเหตุ</b>
  <ul>
    <li>คำสั่งที่รันได้มีเฉพาะที่กำหนดไว้ในระบบ (ไม่รับคำสั่งจากฟอร์ม) และต้องล็อกอินก่อน</li>
    <li>คำสั่งติดตั้งต้องใช้สิทธิ์ root/sudo บัญชีของ Apache ปกติไม่มีสิทธิ์ ให้กด "คัดลอกคำสั่ง" ไปรันเองในเทอร์มินัล</li>
    <li>ตรวจ PATH ตามที่เว็บเซิร์ฟเวอร์เห็น ซึ่งอาจต่างจากเทอร์มินัลของคุณ</li>
  </ul>
</div>
