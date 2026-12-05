<div class="wide">
<h1>ติดตั้งระบบจัดการ MCP Server</h1>
<p class="muted">ขั้นที่ 1: ตรวจเครื่องมือที่จำเป็น · ขั้นที่ 2: เชื่อมต่อ MariaDB และสร้างผู้ดูแลระบบ</p>

<h2>1) ตรวจสภาพแวดล้อม</h2>
<?php require __DIR__ . '/_req.php'; ?>

<h2>2) ฐานข้อมูลและผู้ดูแล</h2>
<?php if ($manual): ?>
  <div class="card ok">
    <b>สร้างฐานข้อมูลและผู้ดูแลเรียบร้อย แต่เขียน config.php ไม่ได้</b>
    <p>บันทึกเนื้อหาด้านล่างเป็นไฟล์ <code><?= h($manual['path']) ?></code> แล้วเปิดหน้านี้ใหม่เพื่อเข้าสู่ระบบ</p>
    <pre class="code"><?= h($manual['content']) ?></pre>
    <button type="button" class="btn sm" data-copy>คัดลอก</button>
  </div>
<?php else: ?>
<form method="post" class="card">
  <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
  <?php if ($err): ?><p class="errtext"><?= h($err) ?></p><?php endif; ?>
  <?php if ($needKey): ?>
    <label>Setup key (อ่านจากไฟล์ <code>logs/setup-key.txt</code> บนเซิร์ฟเวอร์ — เพราะคุณไม่ได้เข้าจาก localhost)
      <input name="setup_key" required autocomplete="off"></label>
  <?php endif; ?>
  <div class="grid">
    <label>DB host<input name="host" value="<?= h($f['host']) ?>" required></label>
    <label>Port<input name="port" value="<?= h($f['port']) ?>" required inputmode="numeric"></label>
    <label>ชื่อฐานข้อมูล (สร้างให้ถ้ายังไม่มี)<input name="name" value="<?= h($f['name']) ?>" required pattern="[A-Za-z0-9_]+"></label>
    <label>DB user<input name="user" value="<?= h($f['user']) ?>" required autocomplete="off"></label>
    <label>DB password<input type="password" name="pass" autocomplete="new-password"></label>
  </div>
  <p class="muted">XAMPP: ค่าเริ่มต้นคือ user <code>root</code> รหัสผ่านว่าง — ใช้งานจริงแนะนำสร้างผู้ใช้เฉพาะ:
    <code>CREATE USER 'mcpmgr'@'localhost' IDENTIFIED BY '…'; GRANT ALL ON mcp_manager.* TO 'mcpmgr'@'localhost';</code></p>
  <hr>
  <div class="grid">
    <label>ชื่อผู้ดูแลระบบ<input name="admin" value="<?= h($f['admin']) ?>" required></label>
    <label>รหัสผ่านผู้ดูแล (≥ 8 ตัว)<input type="password" name="admin_pass" required minlength="8" autocomplete="new-password"></label>
  </div>
  <p class="muted">ระบบจะสร้างไฟล์ <code>config.php</code> และ <code>MCP_TOKEN</code> แบบสุ่มให้อัตโนมัติ</p>
  <button class="btn" type="submit">ติดตั้ง</button>
</form>
<?php endif; ?>
</div>
