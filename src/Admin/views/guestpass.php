<?php
use Mcp\GuestPass;
$csrf = '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">';
$on = array_filter($o['profiles'], fn($p) => $p['enabled']);
$age = isset($st['time']) ? time() - (int)$st['time'] : null;
$late = $on && ($age === null || $age >= 180);
$cron = '* * * * * www-data php ' . str_replace('\\', '/', $root) . '/bin/guest-pass.php --loop >/dev/null 2>&1';
$p = $edit !== null ? ($o['profiles'][$edit] ?? GuestPass::PROFILE) : null;
?>
<h1>แขก WiFi</h1>
<p class="help">ให้เครื่องที่ต่อ SSID แขก (มีรหัส WiFi) ใช้อินเทอร์เน็ตได้โดยไม่ต้องล็อกอิน Captive Portal — ระบบอ่าน MAC จาก UniFi แล้วบันทึกลง RADIUS แบบมีวันหมดอายุ
  · ผู้ใช้ SSID อื่นยังต้องล็อกอินเหมือนเดิม · ปิดโปรไฟล์เมื่อไม่ใช้ได้ การตั้งค่ายังอยู่</p>

<div class="card <?= !$on ? '' : (!$late && !empty($st['ok']) ? 'ok' : 'err') ?>">
  <b><?= $on ? 'เปิดใช้อยู่ ' . count($on) . ' โปรไฟล์' : 'ปิดอยู่' ?></b>
  <span class="small"> · <?= $age === null ? 'ยังไม่เคยซิงก์' : 'ซิงก์ล่าสุด ' . h(date('d/m/Y H:i:s', (int)$st['time'])) . (empty($st['ok']) ? ' ผิดพลาด: ' . h($st['error'] ?? '') : ' · ต่ออยู่ ' . (int)($st['connected'] ?? 0) . ' เครื่อง') ?></span>
  <?php if (!empty($st['warning'])): ?><p class="warntext small"><?= h($st['warning']) ?></p><?php endif; ?>
  <?php if ($late): ?><p class="warntext small">งานทุกนาทียังไม่ทำงาน — ทำตามขั้นที่ 3 ด้านล่าง</p><?php endif; ?>
  <div class="btns">
    <a class="btn sec" href="<?= h($app->url('guestpass', ['check' => 1])) ?>">ตรวจสถานะ</a>
    <?php if ($on): ?><form method="post" action="<?= h($app->url('guestpassrun')) ?>" class="inline"><?= $csrf ?><button class="btn sec">ซิงก์ตอนนี้</button></form><?php endif; ?>
  </div>
</div>

<?php if ($status): ?>
<div class="card">
  <table class="kv">
    <tr><th>ฐานข้อมูล RADIUS</th><td><?= h($status['radius']) ?></td></tr>
    <?php foreach ($status['profiles'] as $r) if ($r['enabled']): ?><tr><th><?= h($r['profile']) ?></th><td><?= isset($r['error']) ? '<span class="errtext">' . h($r['error']) . '</span>' : 'ต่ออยู่ ' . (int)$r['connected'] . ' เครื่อง' ?></td></tr><?php endif; ?>
    <?php if (!empty($status['todo'])): ?><tr><th>ที่ยังต้องทำ</th><td><?= implode('<br>', array_map(fn($t) => h($t), $status['todo'])) ?></td></tr><?php endif; ?>
  </table>
  <?php if (!empty($status['passes'])): ?>
  <div class="tablewrap"><table>
    <thead><tr><th>MAC</th><th>โปรไฟล์</th><th>เครื่อง</th><th>SSID ตอนนี้</th><th>หมดอายุ</th><th>pfSense ถามล่าสุด</th></tr></thead>
    <tbody><?php foreach ($status['passes'] as $r): ?>
      <tr><td class="mono small"><?= h($r['mac']) ?></td><td><?= h($r['profile']) ?></td><td><?= h($r['name'] ?? '') ?></td><td><?= h($r['connected_ssid'] ?? '-') ?></td><td class="small"><?= h($r['expires'] ?? '-') ?></td><td class="small"><?= h($r['pfsense_last_check']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<h2>1. ฐานข้อมูล RADIUS</h2>
<form method="post" action="<?= h($app->url('radiusdbsave')) ?>" class="card">
  <?= $csrf ?>
  <p class="help">ฐานข้อมูลที่ FreeRADIUS ใช้ (โมดูล sql) — บัญชีนี้ต้องมีสิทธิ์ SELECT, INSERT, UPDATE, DELETE และอนุญาตให้ต่อจากเครื่องนี้</p>
  <div class="grid">
    <label>Host<input name="host" value="<?= h($db['host']) ?>" required></label>
    <label>Port<input name="port" type="number" min="1" max="65535" value="<?= (int)$db['port'] ?>" required></label>
    <label>ชื่อฐานข้อมูล<input name="name" value="<?= h($db['name']) ?>" required></label>
    <label>ผู้ใช้<input name="user" value="<?= h($db['user']) ?>" required autocomplete="off"></label>
    <label>รหัสผ่าน<?= $db['has'] ? ' <span class="muted small">(มีค่าแล้ว เว้นว่าง = ใช้ค่าเดิม)</span>' : '' ?><input type="password" name="pass" autocomplete="new-password"></label>
  </div>
  <div class="btns"><button class="btn">บันทึกและทดสอบ</button></div>
</form>

<h2>2. โปรไฟล์</h2>
<?php if ($o['profiles']): ?>
<div class="tablewrap"><table>
  <thead><tr><th>ชื่อ</th><th>Site</th><th>SSID</th><th>นาน</th><th>สถานะ</th><th></th></tr></thead>
  <tbody><?php foreach ($o['profiles'] as $n => $r): ?>
    <tr><td><b><?= h((string)$n) ?></b></td><td><?= h($r['site']) ?></td><td><?= h(implode(', ', $r['ssids'])) ?></td><td><?= (int)$r['hours'] ?> ชม.</td><td><?= $r['enabled'] ? 'เปิด' : '<span class="muted">ปิด</span>' ?></td>
      <td class="btns">
        <form method="post" action="<?= h($app->url('guestpasstoggle')) ?>" class="inline"><?= $csrf ?><input type="hidden" name="name" value="<?= h((string)$n) ?>"><input type="hidden" name="on" value="<?= $r['enabled'] ? '0' : '1' ?>">
          <button class="btn sm<?= $r['enabled'] ? ' sec' : '' ?>"<?= $r['enabled'] ? ' data-confirm-click="ปิดโปรไฟล์ ' . h((string)$n) . '? แขกที่ต่อใหม่จะต้องล็อกอิน (การตั้งค่ายังอยู่)"' : '' ?>><?= $r['enabled'] ? 'ปิด' : 'เปิดใช้' ?></button></form>
        <a class="btn sm sec" href="<?= h($app->url('guestpass', ['edit' => $n])) ?>#gpform">แก้ไข</a>
        <form method="post" action="<?= h($app->url('guestpassdelete')) ?>" class="inline"><?= $csrf ?><input type="hidden" name="name" value="<?= h((string)$n) ?>"><button class="btn sm sec" data-confirm-click="ลบโปรไฟล์ <?= h((string)$n) ?>?">ลบ</button></form>
      </td></tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
<?php if ($p === null): ?>
<p><a class="btn" href="<?= h($app->url('guestpass', ['edit' => ''])) ?>#gpform">+ เพิ่มโปรไฟล์</a></p>
<?php else: ?>
<form method="post" action="<?= h($app->url('guestpasssave')) ?>" class="card" id="gpform">
  <?= $csrf ?><input type="hidden" name="orig" value="<?= h($edit) ?>">
  <div class="grid">
    <label>ชื่อโปรไฟล์<input name="name" value="<?= h($edit) ?>" required pattern="[a-z0-9][a-z0-9_\-]{0,31}" placeholder="เช่น hotel"<?= $edit !== '' ? ' readonly' : '' ?>></label>
    <label>UniFi console<select name="console"><?php foreach ($consoles as $c): ?><option<?= (string)$c === $p['console'] ? ' selected' : '' ?>><?= h((string)$c) ?></option><?php endforeach; ?></select></label>
    <label>Site<input name="site" value="<?= h($p['site']) ?>" required placeholder="เช่น Default"></label>
    <label>ปล่อยผ่านนาน (ชั่วโมง)<input name="hours" type="number" min="1" max="720" value="<?= (int)$p['hours'] ?>"></label>
  </div>
  <label>SSID (บรรทัดละชื่อ ต้องตรงทุกตัวอักษรและมีรหัส WiFi)<textarea name="ssids" rows="3" required><?= h(implode("\n", $p['ssids'])) ?></textarea></label>
  <p class="help">ต่ออายุให้เองตลอดเวลาที่เครื่องยังต่อ SSID อยู่</p>
  <label class="check"><input type="checkbox" name="enabled"<?= $p['enabled'] ? ' checked' : '' ?>> เปิดใช้</label>
  <div class="btns"><button class="btn">บันทึก</button><a class="btn sec" href="<?= h($app->url('guestpass')) ?>">ยกเลิก</a></div>
</form>
<?php endif; ?>

<h2>3. งานทุกนาที</h2>
<div class="card">
  <p class="small">สร้างไฟล์ <code>/etc/cron.d/mcp-guest-pass</code> บนเซิร์ฟเวอร์นี้ (ด้วย root) ใส่บรรทัดนี้และขึ้นบรรทัดใหม่ท้ายไฟล์ · ทิ้งไว้ได้แม้ปิดทุกโปรไฟล์</p>
  <pre class="small" style="white-space:pre-wrap;word-break:break-all"><?= h($cron) ?></pre>
</div>

<h2>4. pfSense</h2>
<div class="card">
  <?php if ($o['secret'] === ''): ?><p class="small">บันทึกโปรไฟล์ก่อน ระบบจะสร้าง MAC secret ให้</p><?php else: ?>
  <ol class="small" style="margin-left:1.1rem">
    <li>ตรวจก่อนว่าผู้ใช้ใน zone นี้ล็อกอินด้วย RADIUS อยู่แล้ว — ถ้าใช้ Local Database อย่าเปลี่ยน เพราะบัญชีเดิมจะล็อกอินไม่ได้</li>
    <li>Services › Captive Portal › เลือก zone › Configuration</li>
    <li>Authentication Method = <b>Use RADIUS MAC Authentication</b> และเลือก RADIUS server ตัวเดิม</li>
    <li>RADIUS MAC Secret: <details><summary>แสดง secret</summary><code><?= h($o['secret']) ?></code></details></li>
    <li>MAC Address Format = <b><?= h(GuestPass::FORMATS[$o['mac_format']]) ?></b></li>
    <li>เปิด <b>Login page Fallback</b> — ถ้าไม่เปิด ผู้ใช้ปกติจะไม่มีหน้าล็อกอิน</li>
    <li><b>ถ้าใช้หน้าล็อกอินที่ทำเอง:</b> เมื่อ MAC ไม่ผ่าน pfSense จะแสดง <b>Auth error page</b> ไม่ใช่ Portal page — หน้านี้จึงต้องมีฟอร์มล็อกอินด้วย วิธีง่ายสุดคือดาวน์โหลด Current Portal Page แล้วอัปโหลดไฟล์เดียวกันที่ช่อง Auth error page contents ไม่อย่างนั้นผู้ใช้ปกติจะวนอยู่ที่หน้าแจ้งข้อผิดพลาด</li>
    <li>ช่อง <b>Disable MAC filtering</b> ต้องไม่ติ๊ก (pfSense ไม่ให้ใช้ร่วมกัน) และแนะนำให้ติ๊ก <b>Session timeout</b> (Use RADIUS Session-Timeout) เพื่อให้แขกหลุดเองเมื่อหมดอายุ</li>
  </ol>
  <p class="help">เมื่อปิดทุกโปรไฟล์ ไม่ต้องแก้ pfSense กลับ: MAC จะไม่พบใน RADIUS และทุกคนเจอหน้าล็อกอินตามเดิม</p>
  <details><summary class="small">เปลี่ยน MAC Address Format หรือสร้าง secret ใหม่</summary>
  <form method="post" action="<?= h($app->url('guestpasssecret')) ?>"><?= $csrf ?>
    <label>MAC Address Format<select name="mac_format"><?php foreach (GuestPass::FORMATS as $k => $l): ?><option value="<?= h($k) ?>"<?= $k === $o['mac_format'] ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
    <label class="check"><input type="checkbox" name="newsecret"> สร้าง MAC secret ใหม่ (ต้องแก้ใน pfSense ด้วย)</label>
    <div class="btns"><button class="btn sec">บันทึก</button></div>
  </form></details>
  <?php endif; ?>
</div>
