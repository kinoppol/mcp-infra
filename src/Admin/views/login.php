<?php
$ssoOn ??= false; $showForm ??= true; $adminOnly ??= false;
?>
<div class="narrow">
  <h1>MCP <b>Manager</b></h1>
  <div class="card">
    <?php if ($err): ?><p class="errtext"><?= h($err) ?></p><?php endif; ?>
    <?php if (!empty($step2)): ?>
    <form method="post">
      <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
      <label>รหัส 6 หลักจากแอป Authenticator
        <input name="code" required autofocus autocomplete="one-time-code" inputmode="numeric" maxlength="12" style="font-family:var(--mono);font-size:1.3rem;letter-spacing:.25em"></label>
      <p class="note">มือถือไม่อยู่? ใส่รหัสสำรอง (xxxx-xxxx) แทนได้</p>
      <div class="btns"><button class="btn" type="submit">ยืนยัน</button><a class="btn sec" href="<?= h($app->url('login', ['cancel' => 1])) ?>">ยกเลิก</a></div>
    </form>
    <?php else: ?>
      <?php if ($ssoOn): ?>
      <a class="btn ssobtn" href="<?= h($app->url('sso')) ?>">ลงชื่อเข้าใช้ผ่านระบบ RVC-ONE</a>
      <?php endif; ?>
      <?php if ($showForm): ?>
        <?php if ($ssoOn): ?><p class="ssodiv"><span><?= $adminOnly ? 'สำหรับผู้ดูแลระบบ (กรณี SSO มีปัญหา)' : 'หรือใช้ชื่อผู้ใช้และรหัสผ่าน' ?></span></p><?php endif; ?>
      <form method="post"<?= $adminOnly ? ' action="' . h($app->url('login', ['admin' => 1])) . '"' : '' ?>>
        <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
        <label>ชื่อผู้ใช้<input name="username" autocomplete="username" required<?= $ssoOn ? '' : ' autofocus' ?>></label>
        <label>รหัสผ่าน<input type="password" name="password" autocomplete="current-password" required></label>
        <button class="btn<?= $ssoOn ? ' sec' : '' ?>" type="submit">เข้าสู่ระบบ</button>
      </form>
      <?php else: ?>
      <p class="small muted ssoalt"><a href="<?= h($app->url('login', ['admin' => 1])) ?>">ผู้ดูแลระบบ: เข้าสู่ระบบด้วยรหัสผ่าน (กรณี SSO มีปัญหา)</a></p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
