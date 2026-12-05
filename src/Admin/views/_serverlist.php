<?php /* partial: ตารางเซิร์ฟเวอร์ — ต้องมี $list */ ?>
<?php if (!$list): ?>
  <div class="card">ยังไม่มี MCP Server — <a href="<?= h($app->url('presets')) ?>">เลือกจากเทมเพลต</a> หรือ <a href="<?= h($app->url('serverform')) ?>">เพิ่มเอง</a></div>
<?php else: ?>
<div class="tablewrap"><table>
  <thead><tr><th>ชื่อ</th><th>ชนิด</th><th>ปลายทาง</th><th>สถานะ</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($list as $s): ?>
    <tr class="<?= $s['enabled'] ? '' : 'off' ?>" data-server="<?= (int)$s['id'] ?>">
      <td><a href="<?= h($app->url('server', ['id' => $s['id']])) ?>"><b><?= h($s['name']) ?></b></a><br><span class="muted"><?= h($s['description']) ?></span></td>
      <td><span class="tag"><?= h($s['transport']) ?></span></td>
      <td class="mono"><?= h($s['transport'] === 'http' ? $s['url'] : trim($s['command'] . ' ' . implode(' ', $s['args']))) ?></td>
      <td class="status">
        <span class="badge <?= h($s['last_status']) ?>"><?= ['online' => 'ออนไลน์', 'error' => 'ผิดพลาด', 'unknown' => 'ยังไม่ทดสอบ'][$s['last_status']] ?? h($s['last_status']) ?></span>
        <span class="muted small"><?= $s['last_tools'] ? $s['last_tools'] . ' tools' : '' ?></span>
        <div class="muted small msg"><?= h($s['last_message']) ?></div>
      </td>
      <td class="actions">
        <button type="button" class="btn sm sec" data-test="<?= (int)$s['id'] ?>">ทดสอบ</button>
        <a class="btn sm sec" href="<?= h($app->url('serverform', ['id' => $s['id']])) ?>">แก้ไข</a>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
