<?php
use Mcp\Access;
$csrf = '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">';
$roleOpts = function (string $cur) {
    $o = '';
    foreach (Access::ROLES as $k => $label) $o .= '<option value="' . $k . '"' . ($k === $cur ? ' selected' : '') . '>' . h($label) . ' (' . $k . ')</option>';
    return $o;
};
$devTotal = array_sum(array_map('count', $devices));
/** ฟอร์มเลือกอุปกรณ์ที่มอบหมาย */
$devPicker = function (string $scope, array $mine) use ($devices, $devTotal) {
    ob_start(); ?>
  <fieldset class="devpick" data-devpick>
    <legend>อุปกรณ์ที่ดูแล <span class="muted small">(admin ดูแลทุกเครื่องเสมอ)</span></legend>
    <label class="check"><input type="radio" name="device_scope" value="all"<?= $scope !== 'assigned' ? ' checked' : '' ?>> ทุกเครื่อง</label>
    <label class="check"><input type="radio" name="device_scope" value="assigned"<?= $scope === 'assigned' ? ' checked' : '' ?>> เฉพาะเครื่องที่เลือก
      <span class="muted small">— เครื่องอื่นจะไม่ปรากฏทั้งใน Claude, ผู้ช่วย AI และหน้าอุปกรณ์เครือข่าย</span></label>
    <div class="devlist">
    <?php if (!$devTotal): ?><p class="muted small">ยังไม่มีอุปกรณ์ — เพิ่มได้ที่หน้า อุปกรณ์เครือข่าย</p><?php endif; ?>
    <?php foreach ($devices as $t => $names): if (!$names) continue; ?>
      <div class="devgroup"><b class="small"><?= h(\Mcp\Server::DEVICE_TYPES[$t][0]) ?></b>
      <?php foreach ($names as $n): ?>
        <label class="check"><input type="checkbox" name="dev[]" value="<?= h($t . ':' . $n) ?>"<?= in_array($n, $mine[$t] ?? [], true) ? ' checked' : '' ?>> <?= h($n === 'db' && $t === 'radius' ? 'ฐานข้อมูล RADIUS' : $n) ?></label>
      <?php endforeach; ?></div>
    <?php endforeach; ?>
    </div>
  </fieldset>
    <?php return (string)ob_get_clean();
};
$MCP = \Mcp\Admin\Store::MCP_DTYPE;
/** ฟอร์มเลือก MCP Server ที่ผู้ปฏิบัติงานเชื่อมต่อได้ (แยกจากขอบเขตอุปกรณ์ — ค่าตั้งต้นคือไม่ได้สักตัว) */
$mcpPicker = function (array $mine) use ($mcpServers, $MCP, $app) {
    ob_start(); ?>
  <fieldset class="devpick">
    <legend>MCP Server ที่เชื่อมต่อได้ <span class="muted small">(เฉพาะผู้ปฏิบัติงาน · admin ได้ทุกตัว)</span></legend>
    <?php if (!$mcpServers): ?><p class="muted small">ยังไม่มี MCP Server — เพิ่มได้ที่หน้า <a href="<?= h($app->url('servers')) ?>">MCP Server</a></p><?php else: ?>
    <div class="devlist"><div class="devgroup">
    <?php foreach ($mcpServers as $n => $on): ?>
      <label class="check"><input type="checkbox" name="dev[]" value="<?= h($MCP . ':' . $n) ?>"<?= in_array((string)$n, $mine, true) ? ' checked' : '' ?>> <?= h((string)$n) ?><?= $on ? '' : ' <span class="muted small">(ปิดอยู่)</span>' ?></label>
    <?php endforeach; ?>
    </div></div>
    <p class="help">ผู้ปฏิบัติงานจะเห็นเซิร์ฟเวอร์ที่เลือกในเมนู MCP Server พร้อมคำสั่งเชื่อม Claude — <b>รวม header/env (เช่น API key) ของเซิร์ฟเวอร์นั้น</b>
      ยกเว้น token ของระบบนี้ ซึ่งถูกแทนด้วย token ส่วนตัวของผู้ใช้ (สิทธิ์ตามบทบาทและอุปกรณ์ที่ดูแล)</p>
    <?php endif; ?>
  </fieldset>
    <?php return (string)ob_get_clean();
};
$devSummary = function (array $u) use ($assigned, $MCP) {
    $a = $assigned[(int)$u['id']] ?? [];
    $mcp = $u['role'] === 'operator' && !empty($a[$MCP]) ? '<br><span class="small">MCP Server: ' . h(implode(', ', $a[$MCP])) . '</span>' : '';
    unset($a[$MCP]);
    if ($u['role'] === 'admin' || ($u['device_scope'] ?? 'all') !== 'assigned') return '<span class="muted">ทุกเครื่อง</span>' . $mcp;
    if (!$a) return '<span class="warntext">ยังไม่ได้มอบหมาย</span>' . $mcp;
    $parts = [];
    foreach ($a as $t => $names) $parts[] = h(\Mcp\Server::DEVICE_TYPES[$t][0] ?? $t) . ': ' . h(implode(', ', $names));
    return '<span class="small">' . implode('<br>', $parts) . '</span>' . $mcp;
};
?>
<h1>ผู้ใช้งาน</h1>
<p class="help">ทุกคนล็อกอินด้วยบัญชีของตัวเอง ทั้งหน้าจัดการนี้, ผู้ช่วย AI, Claude เว็บ/มือถือ (OAuth) และ Claude Code/Desktop (token ส่วนตัวที่หน้า บัญชีผู้ใช้)
  · ประวัติการทำงานและ audit log บันทึกชื่อผู้ใช้ทุกครั้ง · ปิดใช้งาน/เปลี่ยนบทบาทมีผลทันที</p>

<div class="card">
  <b>บทบาท</b>
  <ul class="small" style="margin:.4rem 0 0 1.1rem">
    <li><b>ผู้ดูแลระบบ (admin)</b> — ทุกอย่าง: ตั้งค่าอุปกรณ์/ผู้ให้บริการ AI, เปิด/ปิด tool, จัดการผู้ใช้</li>
    <li><b>ผู้ปฏิบัติงาน (operator)</b> — ใช้ tool ทั้งหมด (tool แก้ไขระบบยังต้องอนุมัติทุกครั้ง), ดูรายการอุปกรณ์และกดทดสอบได้ แต่แก้การตั้งค่าไม่ได้ · เชื่อม Claude กับ MCP Server ที่ได้รับมอบหมาย</li>
    <li><b>ดูอย่างเดียว (viewer)</b> — เห็นเฉพาะ tool อ่านอย่างเดียว ทั้งใน Claude และผู้ช่วย AI</li>
    <li><b>ผู้เยี่ยมชม (guest)</b> — ดูได้เฉพาะสถานะอุปกรณ์ (แดชบอร์ด) และผังเครือข่าย · ผู้ใช้ที่เข้าผ่าน RVC-ONE ครั้งแรกได้บทบาทนี้ — เปลี่ยนบทบาทเพื่อมอบหมายให้ใช้ส่วนอื่น</li>
  </ul>
  <p class="help">มอบหมายอุปกรณ์: ผู้ปฏิบัติงาน/ผู้ดูที่ตั้งเป็น "เฉพาะเครื่องที่เลือก" จะใช้ tool ได้กับเครื่องเหล่านั้นเท่านั้น (Proxmox ทั้ง cluster ของเครื่องนั้น, router, firewall, controller WiFi)</p>
</div>

<div class="tablewrap"><table>
  <thead><tr><th>ผู้ใช้</th><th>บทบาท</th><th>อุปกรณ์ที่ดูแล</th><th>2FA</th><th>token</th><th>ล็อกอินล่าสุด</th><th>สถานะ</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): $self = (int)$u['id'] === $meId; ?>
    <tr class="<?= $u['disabled'] ? 'off' : '' ?>">
      <td><b><?= h($u['username']) ?></b><?= $self ? ' <span class="tag">คุณ</span>' : '' ?><?= !empty($u['sso_id']) ? ' <span class="tag" title="RVC-ONE #' . h($u['sso_id']) . '">RVC-ONE</span>' : '' ?><?php if ($u['display_name'] !== ''): ?><br><span class="muted small"><?= h($u['display_name']) ?></span><?php endif; ?></td>
      <td><?= $u['role'] === 'guest' ? '<span class="warntext" title="ยังไม่ได้มอบหมายสิทธิ์">' . h(Access::ROLES['guest']) . '</span>' : h(Access::ROLES[$u['role']] ?? $u['role']) ?></td>
      <td><?= $devSummary($u) ?></td>
      <td><?= $u['totp_secret'] ? '<span class="badge online">เปิด</span>' : '<span class="badge">ปิด</span>' ?></td>
      <td class="mono"><?= (int)$u['tokens'] ?></td>
      <td class="small"><?= h($u['last_login_at'] ?? '—') ?></td>
      <td><?= $u['disabled'] ? '<span class="badge error">ปิดใช้งาน</span>' : '<span class="badge online">ใช้งาน</span>' ?></td>
      <td class="actions">
        <a class="btn sm sec" href="<?= h($app->url('users', ['edit' => $u['id']])) ?>#form">แก้ไข</a>
        <?php if (!$self): ?>
        <form method="post" action="<?= h($app->url('userdelete')) ?>" class="inline" data-confirm="ลบผู้ใช้ <?= h($u['username']) ?>? token, การเชื่อม Claude และห้องสนทนา AI ของเขาจะถูกลบด้วย (ถ้าแค่ไม่ให้เข้า ใช้ ปิดใช้งาน แทน)">
          <?= $csrf ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><button class="btn sm danger">ลบ</button></form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>

<?php if ($edit): $self = (int)$edit['id'] === $meId; ?>
<form method="post" action="<?= h($app->url('usersave')) ?>" class="card" id="form" style="max-width:560px">
  <?= $csrf ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
  <div class="addhead"><b>แก้ไข <?= h($edit['username']) ?></b><a class="x" href="<?= h($app->url('users')) ?>" aria-label="ปิด">×</a></div>
  <label>ชื่อที่แสดง<input name="display_name" value="<?= h($edit['display_name']) ?>" maxlength="120" placeholder="ชื่อ-นามสกุล / หน่วยงาน"></label>
  <label>บทบาท<select name="role"<?= $self ? ' disabled' : '' ?>><?= $roleOpts($edit['role']) ?></select></label>
  <?php if ($self): ?><input type="hidden" name="role" value="<?= h($edit['role']) ?>"><p class="help">เปลี่ยนบทบาท/ปิดบัญชีของตัวเองไม่ได้ — ให้ admin คนอื่นทำ</p><?php endif; ?>
  <label>ตั้งรหัสผ่านใหม่ <span class="muted small">(เว้นว่าง = ไม่เปลี่ยน · ตั้งแล้ว Claude เว็บ/มือถือที่เชื่อมไว้ต้องล็อกอินใหม่)</span>
    <input type="password" name="password" minlength="8" autocomplete="new-password"></label>
  <?= $devPicker((string)($edit['device_scope'] ?? 'all'), $assigned[(int)$edit['id']] ?? []) ?>
  <?= $mcpPicker($assigned[(int)$edit['id']][$MCP] ?? []) ?>
  <?php if ($edit['totp_secret']): ?><label class="check"><input type="checkbox" name="reset2fa" value="1"> ปิด 2FA ของบัญชีนี้ <span class="muted small">(กรณีเจ้าของทำมือถือหายและไม่มีรหัสสำรอง)</span></label><?php endif; ?>
  <?php if (!$self): ?><label class="check"><input type="checkbox" name="disabled" value="1"<?= $edit['disabled'] ? ' checked' : '' ?>> ปิดใช้งานบัญชี <span class="muted small">(ล็อกอินไม่ได้, token และการเชื่อม Claude ใช้ไม่ได้ทันที — เปิดคืนได้)</span></label><?php endif; ?>
  <div class="btns"><button class="btn">บันทึก</button><a class="btn sec" href="<?= h($app->url('users')) ?>">ยกเลิก</a></div>
</form>
<?php else: ?>
<details class="addform" id="form"<?= $add ? ' open' : '' ?>>
<summary class="btn sm">+ เพิ่มผู้ใช้</summary>
<form method="post" action="<?= h($app->url('usersave')) ?>" class="card" style="max-width:560px">
  <?= $csrf ?><input type="hidden" name="id" value="0">
  <div class="addhead"><b>เพิ่มผู้ใช้</b><button type="button" class="x" data-addform-close aria-label="ปิด">×</button></div>
  <label>ชื่อผู้ใช้ (ใช้ล็อกอิน)<input name="username" required pattern="[A-Za-z0-9_.\-]{3,64}" autocomplete="off" placeholder="เช่น somchai"></label>
  <label>ชื่อที่แสดง<input name="display_name" maxlength="120" placeholder="ชื่อ-นามสกุล / หน่วยงาน"></label>
  <label>บทบาท<select name="role"><?= $roleOpts('viewer') ?></select></label>
  <?= $devPicker('assigned', []) ?>
  <?= $mcpPicker([]) ?>
  <label>รหัสผ่านเริ่มต้น (อย่างน้อย 8 ตัว)<input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
  <p class="help">แจ้งรหัสเริ่มต้นให้เจ้าของบัญชีทางช่องทางที่ปลอดภัย แล้วให้เปลี่ยนรหัสและเปิด 2FA ที่หน้า บัญชีผู้ใช้ หลังล็อกอินครั้งแรก</p>
  <div class="btns"><button class="btn">เพิ่มผู้ใช้</button><button type="button" class="btn sec" data-addform-close>ยกเลิก</button></div>
</form>
</details>
<?php endif; ?>

<?php $L = $login; $c = $L['cfg']; $secretSet = (string)$c->get('OA_CLIENT_SECRET', '') !== ''; ?>
<form method="post" action="<?= h($app->url('loginsave')) ?>" class="card" id="login" style="max-width:720px;margin-top:28px">
  <?= $csrf ?>
  <b>วิธีเข้าสู่ระบบ</b>
  <div class="loginmodes">
  <?php foreach (\Mcp\Admin\Sso::MODES as $k => $label): ?>
    <label class="check"><input type="radio" name="login_mode" value="<?= $k ?>"<?= $L['mode'] === $k ? ' checked' : '' ?>> <?= h($label) ?></label>
  <?php endforeach; ?>
  </div>
  <p class="help">SSO อย่างเดียว: หน้าเข้าสู่ระบบมีเฉพาะปุ่ม RVC-ONE และลิงก์สำรองให้ <b>admin</b> ใช้ชื่อผู้ใช้/รหัสผ่านได้ (เผื่อ SSO มีปัญหา) — ผู้ใช้อื่นต้องเข้าผ่าน SSO
    · ผู้ใช้ที่เข้าผ่าน SSO ครั้งแรกจะได้บทบาท <b>ผู้เยี่ยมชม</b> (ดูสถานะอุปกรณ์ + ผังเครือข่าย) จนกว่าจะเปลี่ยนบทบาทในตารางด้านบน</p>
  <details<?= $L['configured'] ? '' : ' open' ?>>
    <summary class="small"><b>ค่าการเชื่อมต่อ RVC-ONE</b> <?= $L['configured'] ? '<span class="badge online">ครบ</span>' : '<span class="badge">ยังไม่ครบ</span>' ?></summary>
    <div class="grid">
      <label>client_id<input name="OA_CLIENT_ID" value="<?= h((string)$c->get('OA_CLIENT_ID', '')) ?>" autocomplete="off" placeholder="cl_…"></label>
      <label>client_secret <span class="muted small"><?= $secretSet ? '(ตั้งไว้แล้ว — เว้นว่าง = ใช้ค่าเดิม)' : '' ?></span>
        <input type="password" name="OA_CLIENT_SECRET" autocomplete="new-password" placeholder="<?= $secretSet ? '••••••••' : 'คัดลอกจากหน้าแก้ไขแอปใน RVC-ONE' ?>"></label>
    </div>
    <label>redirect_uri <span class="muted small">(ต้องตรงกับที่ลงทะเบียนไว้ทุกตัวอักษร)</span><input name="OA_REDIRECT_URI" value="<?= h((string)$c->get('OA_REDIRECT_URI', '')) ?>" placeholder="https://…/public/auth/callback"></label>
    <div class="grid">
      <?php foreach (['OA_AUTHORIZE_URL' => 'Authorization endpoint', 'OA_VERIFY_URL' => 'Token verify endpoint'] as $k => $lbl): $def = \Mcp\Admin\Sso::DEFAULTS[$k]; $val = \Mcp\Admin\Sso::value($c, $k); ?>
      <label><?= $lbl ?><input name="<?= $k ?>" value="<?= h($val) ?>" placeholder="<?= h($def) ?>">
        <?php if ($val !== $def): ?><span class="small warntext">ต่างจากค่ามาตรฐาน: <?= h($def) ?></span><?php endif; ?></label>
      <?php endforeach; ?>
    </div>
    <p class="help">URL เริ่ม SSO ของแอป (กรอกที่หน้าแก้ไขแอปใน RVC-ONE ให้ไทล์ใน Workspace เข้าได้ในคลิกเดียว):<br><span class="ssourl"><?= h($L['startUrl']) ?></span>
      <br>client_secret เก็บใน config.php (ไม่อยู่ใน git) หรือตั้งเป็น env <code>OA_CLIENT_SECRET</code></p>
  </details>
  <div class="btns"><button class="btn">บันทึกวิธีเข้าสู่ระบบ</button></div>
</form>
