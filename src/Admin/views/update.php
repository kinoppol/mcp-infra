<?php
$csrf = '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">';
?>
<h1>อัปเดตระบบ</h1>
<p class="help">ดึงโค้ดรุ่นล่าสุดจาก git (<code>git fetch</code> แล้ว <code>git reset --hard</code> ไปที่ branch ต้นทาง) และรัน migration ฐานข้อมูลให้ต่อทันที
  · <code>config.php</code> และโฟลเดอร์ <code>logs/</code> ไม่อยู่ใน git จึงไม่ถูกแตะ · ไฟล์ในระบบที่แก้เองบนเซิร์ฟเวอร์จะถูกทับ</p>

<?php if ($res): ?>
<div class="card <?= $res['ok'] ? 'ok' : 'err' ?>">
  <b><?= h($res['msg']) ?></b>
  <?php if (!empty($res['items'])): ?>
  <ul class="small" style="margin:.5rem 0 0 1.1rem">
    <?php foreach ($res['items'] as $c): ?><li><span class="mono"><?= h($c['hash']) ?></span> <?= h($c['subject']) ?> <span class="muted">· <?= h(substr($c['date'], 0, 16)) ?></span></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (trim((string)($res['out'] ?? '')) !== ''): ?><details><summary class="small">ผลลัพธ์จาก git</summary><pre class="small"><?= h($res['out']) ?></pre></details><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($why !== ''): ?>
<div class="card warn"><b>อัปเดตจากหน้าเว็บไม่ได้</b><p class="small"><?= h($why) ?></p>
  <p class="small muted">อัปเดตเองในเทอร์มินัล: <code>cd <?= h(dirname(__DIR__, 3)) ?> &amp;&amp; git fetch origin &amp;&amp; git reset --hard origin/main</code></p></div>
<?php else: ?>
<div class="card">
  <table class="kv">
    <tr><th>รุ่นปัจจุบัน</th><td><span class="mono"><?= h($status['hash']) ?></span> <?= h($status['subject']) ?><br><span class="muted small"><?= h($status['date']) ?></span></td></tr>
    <tr><th>branch</th><td class="mono"><?= h($status['branch']) ?> → <?= h($status['upstream']) ?></td></tr>
    <?php if ($status['dirty']): ?>
    <tr><th>ไฟล์ที่แก้บนเครื่องนี้</th><td><span class="warntext small">จะถูกทับเมื่ออัปเดต:</span><pre class="small"><?= h(implode("\n", array_slice($status['dirty'], 0, 30))) ?></pre></td></tr>
    <?php endif; ?>
  </table>
  <?php if ($perm !== ''): ?><p class="warntext small">⚠ <?= h($perm) ?></p><?php endif; ?>
  <div class="btns">
    <form method="post" action="<?= h($app->url('updatecheck')) ?>" class="inline"><?= $csrf ?><button class="btn sec">ตรวจอัปเดต</button></form>
    <form method="post" action="<?= h($app->url('updaterun')) ?>" class="inline"><?= $csrf ?>
      <button class="btn" data-confirm-click="อัปเดตระบบเป็นรุ่นล่าสุดจาก <?= h($status['upstream']) ?>?<?= $status['dirty'] ? ' ไฟล์ที่แก้บนเครื่องนี้ ' . count($status['dirty']) . ' ไฟล์จะถูกทับ' : '' ?>">อัปเดตตอนนี้</button></form>
  </div>
</div>
<?php endif; ?>

<?php if ($history): ?>
<h2>ประวัติการอัปเดต</h2>
<div class="tablewrap"><table>
  <thead><tr><th>เวลา</th><th>ผู้ใช้</th><th>ผล</th></tr></thead>
  <tbody>
  <?php foreach (array_slice($history, 0, 20) as $r): ?>
    <tr><td class="small"><?= h($r['created_at']) ?></td><td><?= h($r['username']) ?></td><td class="<?= (int)$r['exit_code'] === 0 ? '' : 'errtext' ?>"><?= h($r['detail']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
