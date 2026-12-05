<div class="narrow">
  <h1>▚ MCP<b>Manager</b></h1>
  <form method="post" class="card">
    <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
    <?php if ($err): ?><p class="errtext"><?= h($err) ?></p><?php endif; ?>
    <label>ชื่อผู้ใช้<input name="username" autocomplete="username" required autofocus></label>
    <label>รหัสผ่าน<input type="password" name="password" autocomplete="current-password" required></label>
    <button class="btn" type="submit">เข้าสู่ระบบ</button>
  </form>
</div>
