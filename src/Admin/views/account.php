<h1>บัญชีผู้ใช้</h1>
<form method="post" class="card narrow">
  <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
  <p>ผู้ใช้: <b><?= h($_SESSION['user']) ?></b> — บัญชีนี้ใช้ยืนยันตัวตนตอนเชื่อม Claude (OAuth) ด้วย</p>
  <label>รหัสผ่านเดิม<input type="password" name="old" required autocomplete="current-password"></label>
  <label>รหัสผ่านใหม่ (อย่างน้อย 8 ตัว)<input type="password" name="new" required minlength="8" autocomplete="new-password"></label>
  <label>ยืนยันรหัสผ่านใหม่<input type="password" name="new2" required minlength="8" autocomplete="new-password"></label>
  <button class="btn">เปลี่ยนรหัสผ่าน</button>
</form>
