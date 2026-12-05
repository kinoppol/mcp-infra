<?php $csrf = '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">'; ?>
<h1>บัญชีผู้ใช้ <span class="tag"><?= h($u['username']) ?></span></h1>
<p class="help">บัญชีนี้ใช้ทั้งเข้าหน้าจัดการ และยืนยันตัวตนตอนเชื่อม Claude (OAuth) — 2FA ที่เปิดไว้จะถูกถามในทั้งสองที่</p>

<h2>ยืนยันตัวตนสองขั้น (2FA)</h2>
<?php if ($newCodes): ?>
  <div class="card ok">
    <b>รหัสสำรอง — แสดงครั้งเดียว</b>
    <p class="note">ใช้แทนรหัสจากแอปได้รหัสละ 1 ครั้ง เมื่อมือถือหายหรือเปลี่ยนเครื่อง เก็บไว้นอกเครื่องนี้ (เช่น password manager หรือพิมพ์เก็บ)</p>
    <pre class="code"><?= h(implode("\n", $newCodes)) ?></pre>
    <div class="btns"><button type="button" class="btn sm" data-copy>คัดลอกรหัสสำรอง</button></div>
  </div>
<?php endif; ?>

<?php if ($on2fa): ?>
  <div class="card ok">
    <div class="bar"><span><span class="badge online">เปิดอยู่</span> ล็อกอินต้องใส่รหัส 6 หลักจากแอป Authenticator</span>
      <span class="muted small">รหัสสำรองเหลือ <b class="<?= $recLeft <= 2 ? 'warntext' : '' ?>"><?= $recLeft ?></b> ชุด</span></div>
    <form method="post" class="grid">
      <?= $csrf ?>
      <label>รหัสผ่าน<input type="password" name="password" required autocomplete="current-password"></label>
      <label>รหัสจากแอป หรือรหัสสำรอง<input name="code" required autocomplete="one-time-code" inputmode="numeric" maxlength="12"></label>
      <div class="btns" style="grid-column:1/-1">
        <button class="btn sec" name="act" value="2fa_recovery">สร้างรหัสสำรองชุดใหม่</button>
        <button class="btn danger" name="act" value="2fa_disable" data-confirm-click="ปิด 2FA? บัญชีจะเหลือแค่รหัสผ่านอย่างเดียว">ปิด 2FA</button>
      </div>
    </form>
  </div>
<?php elseif ($setup): ?>
  <div class="card">
    <div class="twofa">
      <div class="qr"><?= $setup['qr'] ?></div>
      <div>
        <ol class="howto">
          <li>เปิดแอป Authenticator (Google, Microsoft, Authy ฯลฯ) → เพิ่มบัญชี → <b>สแกน QR</b></li>
          <li class="sub">สแกนไม่ได้: เลือกใส่คีย์เอง <span class="muted small">(แบบตามเวลา)</span>
            <pre class="code"><?= h($setup['secret']) ?></pre></li>
          <li>ใส่รหัส 6 หลักที่แอปแสดง เพื่อยืนยัน</li>
        </ol>
        <form method="post" class="btns">
          <?= $csrf ?>
          <input name="code" required autofocus autocomplete="one-time-code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" placeholder="123456" style="max-width:150px;font-family:var(--mono);font-size:1.2rem;letter-spacing:.2em">
          <button class="btn" name="act" value="2fa_confirm">ยืนยันและเปิดใช้</button>
          <button class="btn sec" name="act" value="2fa_cancel" formnovalidate>ยกเลิก</button>
        </form>
      </div>
    </div>
  </div>
<?php else: ?>
  <div class="card">
    <div class="bar"><span><span class="badge">ปิดอยู่</span> ล็อกอินด้วยรหัสผ่านอย่างเดียว</span>
      <form method="post" class="inline"><?= $csrf ?><button class="btn" name="act" value="2fa_start">เปิดใช้ 2FA</button></form></div>
    <p class="help">ใช้แอปที่สร้างรหัส 6 หลักตามเวลา (TOTP) เช่น Google Authenticator, Microsoft Authenticator, Authy หรือ 1Password
      · ถ้าเข้าไม่ได้และไม่มีรหัสสำรอง ผู้ดูแลฐานข้อมูลปิดได้ด้วย <code>UPDATE mgr_users SET totp_secret=NULL WHERE username='…'</code></p>
  </div>
<?php endif; ?>

<h2>รหัสผ่าน</h2>
<form method="post" class="card" style="max-width:480px">
  <?= $csrf ?><input type="hidden" name="act" value="password">
  <label>รหัสผ่านเดิม<input type="password" name="old" required autocomplete="current-password"></label>
  <label>รหัสผ่านใหม่ (อย่างน้อย 8 ตัว)<input type="password" name="new" required minlength="8" autocomplete="new-password"></label>
  <label>ยืนยันรหัสผ่านใหม่<input type="password" name="new2" required minlength="8" autocomplete="new-password"></label>
  <button class="btn">เปลี่ยนรหัสผ่าน</button>
</form>
