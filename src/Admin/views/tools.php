<?php $total = 0; $onCount = 0; foreach ($catalog as $ts) foreach ($ts as $t) { $total++; if (!isset($off[$t['name']])) $onCount++; } ?>
<h1>เปิด/ปิด tool</h1>
<p class="help">tool ที่ปิดจะไม่ถูกส่งให้ Claude และผู้ช่วย AI ในหน้าเว็บเลย (เรียกไม่ได้) · tool ที่ <span class="tag">แก้ไข</span> ยังต้องขออนุมัติก่อนทุกครั้งแม้เปิดไว้
  · Claude Desktop / Code ต้องเชื่อมต่อใหม่ (reconnect) จึงเห็นรายการล่าสุด</p>
<?php if ($readOnly): ?><div class="flash warn">READ_ONLY เปิดอยู่ใน config.php — tool แก้ไขทั้งหมดถูกปิดอยู่แล้วไม่ว่าจะติ๊กหรือไม่</div><?php endif; ?>
<form method="post" action="<?= h($app->url('toolssave')) ?>" data-tools-form>
  <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
  <div class="btns">
    <input type="search" placeholder="ค้นหา tool…" data-tool-filter style="max-width:300px">
    <button type="button" class="btn sm sec" data-tool-set="read">เปิดเฉพาะอ่านอย่างเดียว</button>
    <button type="button" class="btn sm sec" data-tool-set="all">เปิดทั้งหมด</button>
    <span class="muted small" data-tool-count>เปิด <?= $onCount ?> / <?= $total ?></span>
  </div>
  <?php foreach ($catalog as $group => $tools):
      $gOn = count(array_filter($tools, fn($t) => !isset($off[$t['name']]))); ?>
  <h2><?= h($group) ?> <span class="muted">· <?= $gOn ?>/<?= count($tools) ?></span></h2>
  <div class="tablewrap"><table class="toollist">
    <thead><tr><th style="width:44px"><input type="checkbox" data-tool-group title="ทั้งกลุ่ม" <?= $gOn === count($tools) ? 'checked' : '' ?>></th><th>tool</th><th>ทำอะไร</th></tr></thead>
    <tbody>
    <?php foreach ($tools as $t): $on = !isset($off[$t['name']]); ?>
      <tr class="<?= $on ? '' : 'off' ?>" data-tool-row data-write="<?= $t['write'] ? 1 : 0 ?>" data-name="<?= h(strtolower($t['name'] . ' ' . $t['description'])) ?>">
        <td><input type="checkbox" name="on[]" value="<?= h($t['name']) ?>" <?= $on ? 'checked' : '' ?>></td>
        <td class="mono"><?= h($t['name']) ?><?= $t['write'] ? ' <span class="tag warntext">แก้ไข</span>' : '' ?></td>
        <td class="small"><?= h($t['description']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endforeach; ?>
  <?php if ($app->isAdmin()): ?><div class="btns savebar"><button class="btn">บันทึก</button><span class="small" data-tool-dirty></span></div>
  <?php else: ?><p class="help">ดูได้อย่างเดียว — เปิด/ปิด tool ได้เฉพาะผู้ดูแลระบบ (admin)</p><?php endif; ?>
</form>
