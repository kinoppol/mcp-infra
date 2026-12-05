<?php /* partial: การ์ดคำสั่ง — ต้องมีตัวแปร $c (จาก Commands) */ ?>
<div class="cmd" data-cmd-id="<?= h($c['id']) ?>">
  <div class="cmd-h"><b><?= h($c['title']) ?></b><span class="muted help"> — <?= h($c['desc']) ?></span></div>
  <?php if ($c['cmd'] !== null): ?>
    <pre class="code"><?= h($c['cmd']) ?></pre>
    <div class="btns">
      <button type="button" class="btn sm" data-copy>คัดลอกคำสั่ง</button>
      <?php if ($c['runnable']): ?>
        <button type="button" class="btn sm ok" data-run="<?= h($c['id']) ?>" <?= $app->canRun() ? '' : 'title="การรันถูกปิด — จะแสดงคำแนะนำแทน"' ?>>▶ รันเลย<?= $app->canRun() ? '' : ' (แสดงคำแนะนำ)' ?></button>
      <?php else: ?>
        <span class="muted">ต้องรันเองด้วยสิทธิ์ผู้ดูแล</span>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if ($c['note'] !== ''): ?><p class="note help">ℹ <?= h($c['note']) ?></p><?php endif; ?>
  <pre class="out" hidden></pre>
</div>
