<?php
$csrf = '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">';
$cnt = array_count_values(array_column($status, 'state'));
$pending = $cnt['pending'] ?? 0; $changed = $cnt['changed'] ?? 0; $orphan = $cnt['orphan'] ?? 0;
$applied = ($cnt['applied'] ?? 0) + $changed;
$total = count(array_filter($status, fn($s) => $s['state'] !== 'orphan'));
$latest = ''; foreach ($status as $s) if ($s['state'] !== 'pending' && $s['state'] !== 'orphan') $latest = $s['version'];
$drift = count($check['missing_tables']) + count($check['missing_columns']);
$fmtSize = fn(int $b) => $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : number_format($b / 1024, 0) . ' KB';
$label = ['applied' => ['ok', 'รันแล้ว'], 'pending' => ['warn', 'รอรัน'], 'changed' => ['warn', 'ไฟล์ถูกแก้หลังรัน'], 'orphan' => ['bad', 'ไม่พบไฟล์']];
?>
<h1>ฐานข้อมูล</h1>
<p class="help">โครงสร้างฐานข้อมูลของระบบจัดการถูกกำหนดด้วยไฟล์ migration ใน <code>sql/migrations/</code> รันตามลำดับเลขและบันทึกไว้ในตาราง <code>mgr_migrations</code>
  · ทุกไฟล์รันซ้ำได้ปลอดภัย (ไม่ลบข้อมูล) · หลังกู้คืนจาก backup ให้กด <b>รัน migration</b> เพื่อเติมตาราง/คอลัมน์ที่ backup เก่ายังไม่มี
  · ระบบรันรายการใหม่ให้อัตโนมัติตอนล็อกอินด้วย</p>

<div class="stats">
  <div class="stat <?= $pending || $drift ? 'warnbox' : 'ok' ?>"><span><?= $applied ?>/<?= $total ?></span>migration ที่รันแล้ว<?= $latest !== '' ? ' · ล่าสุด ' . h($latest) : '' ?></div>
  <div class="stat <?= $drift ? 'bad' : 'ok' ?>"><span><?= $drift ?: '✓' ?></span><?= $drift ? 'ตาราง/คอลัมน์ที่ขาด' : 'โครงสร้างครบ ' . (int)$check['expected'] . ' ตาราง' ?></div>
  <div class="stat"><span><?= h($fmtSize((int)$info['size'])) ?></span><?= count($info['tables']) ?> ตาราง · <?= number_format(array_sum(array_column($info['tables'], 'rows'))) ?> แถว</div>
  <div class="stat"><span class="small mono" style="font-size:1rem"><?= h($info['name']) ?></span><?= h($info['server']) ?></div>
</div>

<?php if ($pending || $drift): ?>
<div class="card warn">
  <b><?= $pending ? "มี migration รอรัน $pending รายการ" : 'โครงสร้างไม่ครบแม้ migration จะรันแล้ว' ?></b>
  <p class="small"><?= $drift ? 'ขาด: ' . h(implode(', ', array_merge($check['missing_tables'], $check['missing_columns']))) . ' · ' : '' ?>
    แนะนำให้ <b>ดาวน์โหลดไฟล์สำรอง</b> ก่อน แล้วกด <b>รัน migration</b><?= !$pending && $drift ? ' — ถ้ายังขาดอยู่ แสดงว่าตารางถูกแก้นอกระบบ ให้ตรวจไฟล์สำรองที่กู้คืน' : '' ?></p>
</div>
<?php endif; ?>

<div class="bar">
  <h2>Migration</h2>
  <span class="btns" style="margin:0">
    <form method="post" action="<?= h($app->url('dbbackup')) ?>" class="inline"><?= $csrf ?><button class="btn sm sec" title="โครงสร้าง + ข้อมูลทั้งหมด (มี hash รหัสผ่านและ API key ที่เข้ารหัส — เก็บให้ปลอดภัย)">ดาวน์โหลดไฟล์สำรอง (.sql)</button></form>
    <form method="post" action="<?= h($app->url('dbmigrate')) ?>" class="inline" data-confirm="<?= $pending ? 'รัน migration ที่รอ ' . $pending . ' รายการ' : 'รันทุกไฟล์ migration ซ้ำเพื่อซ่อมโครงสร้าง' ?>? (ควรดาวน์โหลดไฟล์สำรองก่อน — DDL ของ MariaDB ย้อนกลับไม่ได้)">
      <?= $csrf ?><?php if (!$pending && $drift): ?><input type="hidden" name="repair" value="1"><button class="btn sm" title="รันทุกไฟล์ซ้ำเพื่อเติมตาราง/คอลัมน์ที่ขาด (ไม่ลบข้อมูล)">ซ่อมโครงสร้าง</button>
      <?php else: ?><button class="btn sm"<?= $pending ? '' : ' disabled title="ไม่มีรายการที่ต้องรัน"' ?>>รัน migration<?= $pending ? " ($pending)" : '' ?></button><?php endif; ?></form>
  </span>
</div>
<div class="tablewrap"><table>
  <thead><tr><th>เวอร์ชัน</th><th>ชื่อ</th><th>สถานะ</th><th>รันเมื่อ</th><th>โดย</th><th class="num">ใช้เวลา</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($status as $s): [$cls, $txt] = $label[$s['state']]; ?>
    <tr<?= $s['state'] === 'pending' ? ' class="off"' : '' ?>>
      <td class="mono"><b><?= h($s['version']) ?></b></td>
      <td><?= h(str_replace('_', ' ', $s['name'])) ?><?php if ($s['file'] !== ''): ?><br><span class="muted small mono"><?= h($s['file']) ?></span><?php endif; ?></td>
      <td><span class="legend status" style="margin:0"><span><b class="dot <?= $cls ?>"></b><?= $txt ?></span></span></td>
      <td class="small mono"><?= h($s['applied_at'] ?? '—') ?></td>
      <td class="small"><?= h($s['applied_by'] ?: '—') ?></td>
      <td class="num small"><?= $s['applied_at'] ? (int)$s['duration_ms'] . ' ms' : '' ?></td>
      <td class="actions"><?php if ($s['state'] === 'changed'): ?>
        <form method="post" action="<?= h($app->url('dbaccept')) ?>" class="inline" data-confirm="ยืนยันว่าโครงสร้างตรงกับไฟล์ <?= h($s['file']) ?> แล้ว และบันทึก checksum ใหม่?">
          <?= $csrf ?><input type="hidden" name="version" value="<?= h($s['version']) ?>"><button class="btn sm sec" title="ไฟล์ถูกแก้หลังรัน — ระบบไม่รันซ้ำให้อัตโนมัติ">ยอมรับไฟล์ใหม่</button></form>
      <?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php if (!$hasTable): ?><p class="small muted">ยังไม่มีตาราง <code>mgr_migrations</code> (ฐานข้อมูลก่อนมีระบบ migration หรือเพิ่งกู้คืน) — กด รัน migration ระบบจะตรวจและบันทึกทุกรายการ ข้อมูลเดิมไม่ถูกลบ</p><?php endif; ?>
<?php if ($orphan): ?><p class="small muted">"ไม่พบไฟล์" = มีบันทึกว่ารันแล้วแต่ไฟล์ถูกลบจาก <code>sql/migrations/</code> (เช่น กู้คืนฐานข้อมูลจากเวอร์ชันโปรแกรมที่ใหม่กว่า) — ตรวจว่าโปรแกรมเป็นเวอร์ชันล่าสุด</p><?php endif; ?>

<h2>ตรวจโครงสร้าง</h2>
<div class="card">
  <?php if (!$drift && !$check['extra_tables']): ?>
    <p style="margin:0"><b class="dot ok"></b> ตารางและคอลัมน์ครบตามที่ migration กำหนด (<?= (int)$check['expected'] ?> ตาราง)</p>
  <?php else: ?>
    <?php if ($check['missing_tables']): ?><p><b class="dot bad"></b> ตารางที่ขาด: <span class="mono"><?= h(implode(', ', $check['missing_tables'])) ?></span></p><?php endif; ?>
    <?php if ($check['missing_columns']): ?><p><b class="dot bad"></b> คอลัมน์ที่ขาด: <span class="mono"><?= h(implode(', ', $check['missing_columns'])) ?></span></p><?php endif; ?>
    <?php if ($check['extra_tables']): ?><p class="small muted">ตาราง mgr_* ที่ไม่อยู่ใน migration (ไม่กระทบการทำงาน): <span class="mono"><?= h(implode(', ', $check['extra_tables'])) ?></span></p><?php endif; ?>
  <?php endif; ?>
  <details>
    <summary>ตารางทั้งหมดในฐานข้อมูล</summary>
    <div class="tablewrap"><table>
      <thead><tr><th>ตาราง</th><th class="num">แถว</th><th class="num">ขนาด</th><th>Engine / Collation</th><th>สร้างเมื่อ</th></tr></thead>
      <tbody>
      <?php foreach ($info['tables'] as $t): ?>
        <tr><td class="mono"><?= h($t['n']) ?></td><td class="num"><?= number_format($t['rows']) ?></td><td class="num small"><?= h($fmtSize((int)$t['sz'])) ?></td>
          <td class="small"><?= h($t['e'] . ' / ' . $t['co']) ?></td><td class="small mono"><?= h((string)$t['ct']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <p class="small muted">เชื่อมต่อที่ <span class="mono"><?= h($cfgDb['user']) ?>@<?= h($cfgDb['host']) ?>:<?= (int)$cfgDb['port'] ?></span> (ตั้งใน config.php) · เวลา "สร้างเมื่อ" ของตารางเปลี่ยนเมื่อกู้คืนจาก backup</p>
  </details>
</div>

<h2>ประวัติ</h2>
<?php if (!$history): ?><p class="muted small">ยังไม่มีการรัน migration / สำรองข้อมูลจากหน้านี้ (การรันอัตโนมัติตอนล็อกอินดูได้ในตาราง Migration คอลัมน์ "โดย")</p><?php else: ?>
<div class="tablewrap"><table>
  <thead><tr><th>เวลา</th><th>ผู้ใช้</th><th>การกระทำ</th><th>รายละเอียด</th></tr></thead>
  <tbody>
  <?php foreach (array_slice($history, 0, 20) as $r): ?>
    <tr><td class="mono small"><?= h($r['created_at']) ?></td><td><?= h($r['username']) ?></td>
      <td><span class="tag"><?= h(['db_migrate' => 'รัน migration', 'db_backup' => 'สำรองข้อมูล', 'db_accept' => 'ยอมรับไฟล์'][$r['action']] ?? $r['action']) ?></span></td>
      <td><?= h($r['detail']) ?><?php if ($r['output']): ?><details><summary>ผลลัพธ์</summary><pre class="out"><?= h($r['output']) ?></pre></details><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>

<details>
  <summary class="muted">เพิ่ม migration ใหม่ (สำหรับผู้พัฒนา)</summary>
  <ol class="howto">
    <li>สร้างไฟล์ <code>sql/migrations/NNNN_ชื่อ.sql</code> เลขถัดจากล่าสุด (เช่น <code><?= h(sprintf('%04d', (int)($status ? max(array_column($status, 'version')) : 0) + 1)) ?>_add_something.sql</code>) ชื่อใช้ a-z 0-9 _</li>
    <li>เขียนให้รันซ้ำได้: <code>CREATE TABLE IF NOT EXISTS</code>, <code>ALTER TABLE … ADD COLUMN IF NOT EXISTS</code> — ห้ามแก้ไฟล์ที่รันไปแล้ว ให้เพิ่มไฟล์ใหม่แทน</li>
    <li>แก้ <code>sql/manager.sql</code> (ไฟล์ import แบบเต็ม) ให้ตรงกัน แล้วเปิดหน้านี้ › รัน migration</li>
  </ol>
</details>
