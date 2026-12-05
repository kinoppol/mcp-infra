<?php
$en = array_filter($servers, fn($s) => $s['enabled']);
$online = count(array_filter($servers, fn($s) => $s['last_status'] === 'online'));
?>
<h1>แดชบอร์ด</h1>
<p class="help">สรุปสถานะ MCP Server ที่ลงทะเบียนไว้และผลตรวจสภาพแวดล้อมของเครื่องนี้ · ปุ่ม <b>ทดสอบ</b> จะเชื่อมต่อจริงและดึงรายชื่อ tools</p>
<div class="stats">
  <div class="stat"><span><?= count($servers) ?></span>MCP Server ทั้งหมด</div>
  <div class="stat"><span><?= count($en) ?></span>เปิดใช้งาน</div>
  <div class="stat ok"><span><?= $online ?></span>ตอบสนอง (ทดสอบล่าสุด)</div>
  <div class="stat <?= $sum['fail'] ? 'bad' : ($sum['warn'] ? 'warnbox' : 'ok') ?>"><span><?= $sum['fail'] ?>/<?= $sum['warn'] ?></span>ต้องแก้ / เตือน</div>
</div>

<?php if ($sum['fail'] || $sum['warn']): ?>
<div class="card <?= $sum['fail'] ? 'err' : 'warn' ?>">
  <b>พบรายการที่ควรจัดการ</b>
  <ul>
  <?php foreach ($req as $r): if ($r['status'] === 'ok') continue; ?>
    <li><?= $r['status'] === 'fail' ? '✖' : '▲' ?> <?= h($r['label']) ?> — <span class="muted"><?= h($r['detail']) ?></span></li>
  <?php endforeach; ?>
  </ul>
  <a class="btn sm" href="<?= h($app->url('requirements')) ?>">ดูคำสั่งแก้ไข / ติดตั้ง</a>
</div>
<?php endif; ?>

<div class="bar">
  <h2>MCP Server</h2>
  <span>
    <button type="button" class="btn sm sec" data-test-all>ทดสอบทั้งหมด</button>
    <a class="btn sm" href="<?= h($app->url('serverform')) ?>">+ เพิ่ม</a>
  </span>
</div>
<?php $list = $servers; require __DIR__ . '/_serverlist.php'; ?>
