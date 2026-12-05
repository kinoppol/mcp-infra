<?php /* partial: ตารางผลตรวจ — ต้องมี $req, $cmds */
$icon = ['ok' => '✔', 'warn' => '▲', 'fail' => '✖'];
$group = null;
foreach ($req as $r):
    if ($r['group'] !== $group): $group = $r['group']; ?>
      <h3><?= h($group) ?></h3>
    <?php endif; ?>
    <div class="req <?= h($r['status']) ?>">
      <div class="req-h">
        <span class="ico"><?= $icon[$r['status']] ?></span>
        <b><?= h($r['label']) ?></b>
        <?php if ($r['level'] === 'optional'): ?><span class="tag">ไม่บังคับ</span><?php endif; ?>
        <span class="muted"><?= h($r['detail']) ?></span>
      </div>
      <?php foreach ($r['fixes'] as $fid): if (!isset($cmds[$fid])) continue; $c = $cmds[$fid]; require __DIR__ . '/_cmd.php'; endforeach; ?>
    </div>
<?php endforeach; ?>
