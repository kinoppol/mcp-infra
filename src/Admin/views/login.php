<div class="narrow">
  <h1>▚ MCP<b>Manager</b></h1>
  <form method="post" class="card">
    <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
    <?php if ($err): ?><p class="errtext"><?= h($err) ?></p><?php endif; ?>
    <?php if (!empty($step2)): ?>
      <label>รหัส 6 หลักจากแอป Authenticator
        <input name="code" required autofocus autocomplete="one-time-code" inputmode="numeric" maxlength="12" style="font-family:var(--mono);font-size:1.3rem;letter-spacing:.25em"></label>
      <p class="note">มือถือไม่อยู่? ใส่รหัสสำรอง (xxxx-xxxx) แทนได้</p>
      <div class="btns"><button class="btn" type="submit">ยืนยัน</button><a class="btn sec" href="<?= h($app->url('login', ['cancel' => 1])) ?>">ยกเลิก</a></div>
    <?php else: ?>
      <label>ชื่อผู้ใช้<input name="username" autocomplete="username" required autofocus></label>
      <label>รหัสผ่าน<input type="password" name="password" autocomplete="current-password" required></label>
      <button class="btn" type="submit">เข้าสู่ระบบ</button>
    <?php endif; ?>
  </form>
</div>
