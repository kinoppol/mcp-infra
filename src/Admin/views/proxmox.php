<h1>เครื่อง Proxmox</h1>
<p class="help">เพิ่มเครื่อง Proxmox ที่แยกกัน (ไม่ได้อยู่ใน cluster เดียวกัน) ได้หลายเครื่อง — ถ้าเครื่องอยู่ใน cluster เดียวกัน เพิ่มแค่เครื่องเดียวก็เห็นทุก node</p>
<?php if (!$writable): ?><div class="flash err">เว็บเซิร์ฟเวอร์เขียน config.php ไม่ได้ — บันทึกจากหน้านี้จะไม่สำเร็จ</div><?php endif; ?>

<?php if ($hosts || $legacy): ?>
<div class="tablewrap"><table>
  <thead><tr><th>ชื่อ (host)</th><th>URL</th><th>Token ID</th><th>สถานะ</th><th></th></tr></thead>
  <tbody>
  <?php if ($legacy): ?>
    <tr data-pve="default"><td><b>default</b><br><span class="muted small">จาก PVE_URL ใน config.php</span></td><td class="mono"><?= h($legacy) ?></td><td class="mono">—</td>
      <td class="status"><span class="muted small msg"></span></td>
      <td class="actions"><button type="button" class="btn sm sec" data-pve-test="default">ทดสอบ</button></td></tr>
  <?php endif; ?>
  <?php foreach ($hosts as $name => $hst): ?>
    <tr data-pve="<?= h($name) ?>">
      <td><b><?= h($name) ?></b></td><td class="mono"><?= h($hst['url'] ?? '') ?></td><td class="mono"><?= h($hst['token_id'] ?? '') ?></td>
      <td class="status"><span class="muted small msg"></span></td>
      <td class="actions">
        <button type="button" class="btn sm sec" data-pve-test="<?= h($name) ?>">ทดสอบ</button>
        <a class="btn sm sec" href="<?= h($app->url('proxmox', ['edit' => $name])) ?>">แก้ไข</a>
        <form method="post" action="<?= h($app->url('proxmoxdelete')) ?>" class="inline" data-confirm="ลบเครื่อง <?= h($name) ?> ?">
          <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="name" value="<?= h($name) ?>">
          <button class="btn sm danger">ลบ</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>

<?php $isEdit = $f['orig'] !== ''; ?>
<details class="addform" id="form"<?= $isEdit || $add || (!$hosts && !$legacy) ? ' open' : '' ?>>
<summary class="btn sm">+ เพิ่มเครื่อง</summary>
<form method="post" action="<?= h($app->url('proxmoxsave')) ?>" class="card">
  <div class="addhead"><b><?= $isEdit ? 'แก้ไข ' . h($f['orig']) : 'เพิ่มเครื่อง Proxmox' ?></b>
    <?php if ($isEdit): ?><a class="x" href="<?= h($app->url('proxmox')) ?>" aria-label="ปิด">×</a><?php else: ?><button type="button" class="x" data-addform-close aria-label="ปิด">×</button><?php endif; ?></div>
  <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
  <input type="hidden" name="orig" value="<?= h($f['orig']) ?>">
  <div class="grid">
    <label>ชื่อเครื่อง (Claude ใช้เรียก เช่น pve2)<input name="name" value="<?= h($f['name']) ?>" required pattern="[A-Za-z0-9_\-]{1,32}"></label>
    <label>URL<input name="url" value="<?= h($f['url']) ?>" required placeholder="https://192.168.1.11:8006"></label>
    <label>Token ID<input name="token_id" value="<?= h($f['token_id']) ?>" required placeholder="mcp@pve!mcp"></label>
    <label>Token Secret<?= $f['orig'] !== '' ? ' (เว้นว่าง = ใช้ค่าเดิม)' : '' ?><input type="password" name="token_secret" autocomplete="new-password" <?= $f['orig'] !== '' ? '' : 'required' ?>></label>
  </div>
  <label class="check"><input type="checkbox" name="verify_ssl" <?= !empty($f['verify_ssl']) ? 'checked' : '' ?>> ตรวจใบรับรอง SSL (ปิดไว้ถ้า Proxmox ใช้ใบรับรอง self-signed ตามค่าเริ่มต้น)</label>
  <h4>SSH (ไม่บังคับ — ใช้เมื่อต้องการให้ Claude รันคำสั่งใน LXC เช่น apt upgrade)</h4>
  <div class="grid">
    <label>SSH user@host (เว้นว่าง = root@ host ของ URL)<input name="ssh" value="<?= h($f['ssh'] ?? '') ?>" placeholder="root@192.168.1.11"></label>
    <label>ไฟล์ SSH private key<input name="ssh_key" value="<?= h($f['ssh_key'] ?? '') ?>" placeholder="<?= h($keyPath) ?>"></label>
  </div>
  <div class="btns"><button class="btn" type="submit">บันทึก</button><?php if ($isEdit): ?><a class="btn sec" href="<?= h($app->url('proxmox')) ?>">ยกเลิก</a><?php else: ?><button type="button" class="btn sec" data-addform-close>ยกเลิก</button><?php endif; ?></div>
</form>
</details>

<h2>วิธีตั้งค่า</h2>
<details>
  <summary class="muted">สร้าง Token ID / Secret บนเครื่อง Proxmox ใหม่</summary>
  <ol class="howto">
    <li>SSH เข้าเครื่อง Proxmox แล้วรันคำสั่งนี้ (สิทธิ์อ่านอย่างเดียว เปลี่ยน <code>PVEAuditor</code> เป็น <code>PVEVMUser</code> ถ้าต้องการสั่ง start/stop/snapshot หรือ <code>PVEAdmin</code> ถ้าต้องการให้สร้าง LXC ได้)
      <pre class="code">pveum user add mcp@pve && pveum aclmod / -user mcp@pve -role PVEAuditor && pveum user token add mcp@pve mcp --privsep 0</pre>
      <div class="btns"><button type="button" class="btn sm" data-copy>คัดลอก</button></div></li>
    <li>คัดลอกค่า <code>value</code> ที่ได้มาใส่ช่อง Token Secret (แสดงครั้งเดียว) · Token ID คือ <code>mcp@pve!mcp</code></li>
  </ol>
</details>

<details>
  <summary class="muted">ตั้ง SSH key เพื่อให้ Claude รันคำสั่งใน LXC (pve_ct_check / pve_ct_run)</summary>
  <p class="small">Proxmox API ไม่มีคำสั่งรันใน container ระบบจึง SSH เข้าเครื่อง Proxmox แล้วสั่ง <code>pct exec</code>
    รันได้เฉพาะคำสั่งที่กำหนดไว้ (ตรวจแพ็กเกจ/ดิสก์/service, apt upgrade, restart service) และต้องยืนยันก่อนทุกครั้ง
    <?= $allowExec ? '· <b>เปิดคำสั่งอิสระอยู่</b> (PVE_ALLOW_EXEC=true)' : '· คำสั่งอิสระปิดอยู่ (เปิดได้ด้วย <code>PVE_ALLOW_EXEC => true</code> ใน config.php)' ?></p>
  <ol class="howto">
    <li>สร้าง key บนเครื่องนี้ (ครั้งเดียว ใช้ได้ทุกเครื่อง Proxmox)<?= $keyExists ? ' — <b>มีไฟล์แล้ว ข้ามได้</b>' : '' ?>
<?php if ($isWin): ?>
      <pre class="code">ssh-keygen -t ed25519 -N '""' -C mcp-infra -f "<?= h($keyPath) ?>"; icacls "<?= h($keyPath) ?>" /inheritance:r /grant:r "${env:USERNAME}:F"</pre>
<?php else: ?>
      <pre class="code">sudo -u www-data ssh-keygen -t ed25519 -N '' -C mcp-infra -f <?= h($keyPath) ?> && sudo chmod 600 <?= h($keyPath) ?></pre>
<?php endif; ?>
      <div class="btns"><button type="button" class="btn sm" data-copy>คัดลอก</button></div></li>
    <li>ส่ง public key ไปที่เครื่อง Proxmox (ถามรหัส root ครั้งเดียว) — เปลี่ยน IP ให้ตรงเครื่อง
<?php if ($isWin): ?>
      <pre class="code">type "<?= h($keyPath) ?>.pub" | ssh root@192.168.1.11 "cat >> ~/.ssh/authorized_keys"</pre>
<?php else: ?>
      <pre class="code">ssh-copy-id -i <?= h($keyPath) ?>.pub root@192.168.1.11</pre>
<?php endif; ?>
      <div class="btns"><button type="button" class="btn sm" data-copy>คัดลอก</button></div></li>
    <li>ใส่ path <code><?= h($keyPath) ?></code> ในช่อง "ไฟล์ SSH private key" ของเครื่องนั้น → บันทึก → กด <b>ทดสอบ</b> ต้องเห็น <code>SSH ✔</code></li>
    <li>Quit แล้วเปิด Claude Desktop ใหม่ จากนั้นสั่งได้เลย เช่น <i>"snapshot แล้ว apt upgrade LXC 105 บน pve2"</i></li>
  </ol>
</details>
