<?php $csrf = '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">'; ?>
<h1>บัญชีผู้ใช้ <span class="tag"><?= h($u['username']) ?></span> <span class="tag"><?= h(\Mcp\Access::ROLES[$u['role'] ?? 'admin'] ?? $u['role']) ?></span></h1>
<p class="help">บัญชีนี้ใช้ทั้งเข้าหน้าจัดการ และยืนยันตัวตนตอนเชื่อม Claude (OAuth) — 2FA ที่เปิดไว้จะถูกถามในทั้งสองที่</p>

<h2 id="tokens">Token สำหรับ Claude Code / Desktop</h2>
<?php if ($newToken): ?>
  <div class="card ok">
    <b>Token "<?= h($newToken['name']) ?>" — แสดงครั้งเดียว</b>
    <p class="note">คัดลอกเก็บตอนนี้ ระบบเก็บเฉพาะค่า hash จึงดูซ้ำไม่ได้ · ใช้แทน MCP_TOKEN กลาง โดยสิทธิ์เท่ากับบทบาทของคุณ</p>
    <pre class="code"><?= h($newToken['token']) ?></pre>
    <div class="btns"><button type="button" class="btn sm" data-copy>คัดลอก token</button></div>
    <p class="note">เพิ่มใน Claude Code:</p>
    <pre class="code">claude mcp add --transport http infra <?= h($mcpUrl) ?> --header "Authorization: Bearer <?= h($newToken['token']) ?>"</pre>
    <div class="btns"><button type="button" class="btn sm sec" data-copy>คัดลอกคำสั่ง</button></div>
  </div>
<?php endif; ?>
<div class="card">
  <p class="help">token ส่วนตัวผูกกับบัญชีนี้ — ประวัติการใช้ tool บันทึกเป็นชื่อคุณ, ยกเลิกได้ทีละตัว และใช้ไม่ได้ทันทีเมื่อบัญชีถูกปิด
    · สร้างแยกต่อเครื่อง/โปรแกรม เพื่อยกเลิกเฉพาะเครื่องที่หายได้ · Claude เว็บ/มือถือไม่ต้องใช้ token (ล็อกอินผ่าน OAuth)</p>
  <?php if ($tokens): ?>
  <div class="tablewrap"><table>
    <thead><tr><th>ชื่อ</th><th>ลงท้าย</th><th>สร้าง</th><th>หมดอายุ</th><th>ใช้ล่าสุด</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tokens as $t): ?>
      <tr class="<?= $t['expired'] ? 'off' : '' ?>">
        <td><b><?= h($t['name']) ?></b></td>
        <td class="mono">…<?= h($t['hint']) ?></td>
        <td class="small"><?= h($t['created_at']) ?></td>
        <td class="small"><?= $t['expired'] ? '<span class="badge error">หมดอายุแล้ว</span>' : h($t['expires_at'] ?? 'ไม่หมดอายุ') ?></td>
        <td class="small"><?= $t['last_used_at'] ? h($t['last_used_at']) . ' <span class="muted">' . h($t['last_ip']) . '</span>' : '<span class="muted">ยังไม่เคยใช้</span>' ?></td>
        <td class="actions"><form method="post" action="<?= h($app->url('tokendelete')) ?>" class="inline" data-confirm="ยกเลิก token <?= h($t['name']) ?>? client ที่ใช้อยู่จะเชื่อมต่อไม่ได้ทันที">
          <?= $csrf ?><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="name" value="<?= h($t['name']) ?>"><button class="btn sm danger">ยกเลิก</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <details class="addform"<?= $tokens ? '' : ' open' ?>>
  <summary class="btn sm">+ สร้าง token</summary>
  <form method="post" action="<?= h($app->url('tokencreate')) ?>" class="btns">
    <?= $csrf ?>
    <input name="name" required maxlength="64" placeholder="ชื่อ token เช่น Claude Code โน้ตบุ๊ก" style="max-width:280px">
    <select name="days" style="max-width:160px">
      <option value="30">หมดอายุ 30 วัน</option><option value="90" selected>หมดอายุ 90 วัน</option><option value="365">หมดอายุ 1 ปี</option><option value="0">ไม่หมดอายุ</option>
    </select>
    <button class="btn sm">สร้าง token</button>
    <button type="button" class="btn sm sec" data-addform-close>ยกเลิก</button>
  </form>
  </details>
</div>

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
<details class="addform">
<summary class="btn sm sec">เปลี่ยนรหัสผ่าน</summary>
<form method="post" class="card" style="max-width:480px">
  <div class="addhead"><b>เปลี่ยนรหัสผ่าน</b><button type="button" class="x" data-addform-close aria-label="ปิด">×</button></div>
  <?= $csrf ?><input type="hidden" name="act" value="password">
  <label>รหัสผ่านเดิม<input type="password" name="old" required autocomplete="current-password"></label>
  <label>รหัสผ่านใหม่ (อย่างน้อย 8 ตัว)<input type="password" name="new" required minlength="8" autocomplete="new-password"></label>
  <label>ยืนยันรหัสผ่านใหม่<input type="password" name="new2" required minlength="8" autocomplete="new-password"></label>
  <div class="btns"><button class="btn">เปลี่ยนรหัสผ่าน</button><button type="button" class="btn sec" data-addform-close>ยกเลิก</button></div>
</form>
</details>
