<h1>ประวัติการทำงาน</h1>
<p class="help">บันทึกการกระทำในหน้าจัดการนี้ (ล็อกอิน, บันทึก, รันคำสั่ง) — การเรียก tool ผ่าน MCP ถูกเก็บแยกใน audit log</p>
<?php if (!$rows): ?><div class="card">ยังไม่มีข้อมูล</div><?php else: ?>
<div class="tablewrap"><table>
  <thead><tr><th>เวลา</th><th>ผู้ใช้</th><th>การกระทำ</th><th>รายละเอียด</th><th>exit</th><th>IP</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td class="mono"><?= h($r['created_at']) ?></td><td><?= h($r['username']) ?></td><td><span class="tag"><?= h($r['action']) ?></span></td>
      <td><?= h($r['detail']) ?>
        <?php if ($r['output']): ?><details><summary>ผลลัพธ์</summary><pre class="out"><?= h($r['output']) ?></pre></details><?php endif; ?></td>
      <td><?= h($r['exit_code'] ?? '') ?></td><td class="mono"><?= h($r['client_ip']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
