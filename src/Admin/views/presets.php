<?php
$have = [];
foreach ($req as $r) if (str_starts_with($r['id'], 'tool_')) $have[substr($r['id'], 5)] = $r['status'] === 'ok';
?>
<h1>เทมเพลต MCP Server</h1>
<p class="muted">เลือกเทมเพลตเพื่อเติมฟอร์มให้อัตโนมัติ แล้วตรวจแก้ค่า (เช่น โฟลเดอร์ของ filesystem) ก่อนบันทึก</p>
<div class="cards">
<?php foreach ($presets as $k => $p):
    $missing = array_values(array_filter($p['needs'], fn($n) => isset($have[$n]) && !$have[$n])); ?>
  <div class="card">
    <b><?= h($p['title']) ?></b>
    <p class="muted"><?= h($p['description']) ?> · <span class="tag"><?= h($p['transport']) ?></span></p>
    <?php if ($p['transport'] === 'stdio'): ?><pre class="code small"><?= h($p['command'] . ' ' . implode(' ', $p['args'])) ?></pre><?php endif; ?>
    <?php if ($missing): ?>
      <p class="errtext">ยังไม่พบ <?= h(implode(', ', $missing)) ?> — <a href="<?= h($app->url('requirements')) ?>">ดูคำสั่งติดตั้ง</a></p>
    <?php endif; ?>
    <a class="btn sm" href="<?= h($app->url('serverform', ['preset' => $k])) ?>">ใช้เทมเพลตนี้</a>
  </div>
<?php endforeach; ?>
</div>
