<?php
require_once __DIR__ . '/_charts.php';
$en = array_filter($servers, fn($s) => $s['enabled']);
/** แผงสถานะอุปกรณ์ — app.js เรียก proxmoxtest / nettest ทีละเครื่องแล้วเติมผล */
$deviceStatus = function () use ($devices, $app): void {
    if (!$devices) return; ?>
<section class="card chartcard" data-devstat>
  <div class="charthead">
    <div><h2>สถานะอุปกรณ์</h2><p class="small muted">ทดสอบการเชื่อมต่อ API ของแต่ละเครื่อง (อ่านอย่างเดียว) · แท่ง = เวลาตอบสนอง</p></div>
    <button type="button" class="btn sm sec" data-devstat-run>ตรวจใหม่</button>
  </div>
  <div class="devsum">
    <div class="segmeter" data-devstat-meter aria-hidden="true"><i class="pending" style="flex:1"></i></div>
    <div class="legend status">
      <span><b class="dot ok"></b>เชื่อมต่อได้ <b data-devstat-n="ok">0</b></span>
      <span><b class="dot bad"></b>ผิดพลาด <b data-devstat-n="bad">0</b></span>
      <span><b class="dot pending"></b>รอตรวจ <b data-devstat-n="pending"><?= count($devices) ?></b></span>
      <span class="muted small" data-devstat-time></span>
    </div>
  </div>
  <div class="dslist">
  <?php foreach ($devices as $d): ?>
    <div class="dsrow" data-dev-test="<?= h($d['test']) ?>" data-dev-type="<?= h($d['type']) ?>" data-dev-name="<?= h($d['name']) ?>" data-state="pending">
      <span class="dsname"><b><?= h($d['name']) ?></b><small><?= h($d['label']) ?></small></span>
      <span class="dspill">รอตรวจ</span>
      <span class="dsbar"><i></i></span>
      <span class="dsms">—</span>
      <span class="dsmsg small muted"></span>
    </div>
  <?php endforeach; ?>
  </div>
</section>
<?php };
$online = count(array_filter($servers, fn($s) => $s['last_status'] === 'online'));
?>
<h1>แดชบอร์ด</h1>
<?php if (\Mcp\Access::isGuest($app->me())): $me = $app->me(); ?>
<p class="help">ยินดีต้อนรับ <?= h(($me['display_name'] ?? '') ?: $me['username']) ?> · บัญชีนี้ดูได้เฉพาะสถานะอุปกรณ์และ<a href="<?= h($app->url('topology')) ?>">ผังเครือข่าย</a> — ติดต่อผู้ดูแลระบบหากต้องการใช้งานส่วนอื่น</p>
<?php if (!$devices): ?><div class="card muted">ยังไม่มีอุปกรณ์ให้แสดง</div><?php endif; ?>
<?php $deviceStatus(); return; endif; ?>
<?php if (!$app->isAdmin()): $me = $app->me(); ?>
<p class="help">ยินดีต้อนรับ <?= h(($me['display_name'] ?? '') ?: $me['username']) ?> · บทบาท <b><?= h(\Mcp\Access::ROLES[$me['role']] ?? $me['role']) ?></b><?= \Mcp\Access::canWrite($app->principal()) ? ' — ใช้ tool แก้ไขระบบได้หลังกดอนุมัติ' : ' — ใช้ได้เฉพาะ tool อ่านอย่างเดียว' ?></p>
<div class="card">
  <b>เริ่มใช้งาน</b>
  <ul>
    <li><a href="<?= h($app->url('ai')) ?>">ผู้ช่วย AI</a> — ถามสถานะระบบเป็นภาษาไทยได้ทันทีในหน้าเว็บ</li>
    <li><a href="<?= h($app->url('account')) ?>#tokens">สร้าง token ส่วนตัว</a> — ใช้กับ Claude Code / Claude Desktop</li>
    <li><a href="<?= h($app->url('mobile')) ?>">เชื่อม Claude เว็บ / มือถือ</a> — ล็อกอินด้วยบัญชีนี้ผ่าน OAuth</li>
    <?php if ($servers): ?><li><a href="<?= h($app->url('servers')) ?>">MCP Server ที่ได้รับมอบหมาย</a> (<?= count($servers) ?>) — คำสั่งเชื่อม Claude Desktop / Claude Code</li><?php endif; ?>
    <?php if (!$app->viaSso()): ?><li><a href="<?= h($app->url('account')) ?>">เปิด 2FA และเปลี่ยนรหัสผ่าน</a> — ควรทำตั้งแต่ล็อกอินครั้งแรก</li><?php endif; ?>
  </ul>
</div>
<?php $deviceStatus(); return; endif; ?>
<p class="help">สรุปสถานะ MCP Server ที่ลงทะเบียนไว้และผลตรวจสภาพแวดล้อมของเครื่องนี้ · ปุ่ม <b>ทดสอบ</b> จะเชื่อมต่อจริงและดึงรายชื่อ tools</p>
<div class="stats">
  <div class="stat"><span><?= count($servers) ?></span>MCP Server ทั้งหมด</div>
  <div class="stat"><span><?= count($en) ?></span>เปิดใช้งาน</div>
  <div class="stat ok"><span><?= $online ?></span>ตอบสนอง (ทดสอบล่าสุด)</div>
  <div class="stat <?= $sum['fail'] ? 'bad' : ($sum['warn'] ? 'warnbox' : 'ok') ?>"><span><?= $sum['fail'] ?>/<?= $sum['warn'] ?></span>ต้องแก้ / เตือน</div>
</div>

<?php if ($sum['fail'] || $sum['warn']): ?>
<div class="card <?= $sum['fail'] ? 'err' : 'warn' ?>">
  <b>พบรายการที่ควรจัดการ</b>
  <ul>
  <?php foreach ($req as $r): if ($r['status'] === 'ok') continue; ?>
    <li><?= $r['status'] === 'fail' ? '✖' : '▲' ?> <?= h($r['label']) ?> — <span class="muted"><?= h($r['detail']) ?></span></li>
  <?php endforeach; ?>
  </ul>
  <a class="btn sm" href="<?= h($app->url('requirements')) ?>">ดูคำสั่งแก้ไข / ติดตั้ง</a>
</div>
<?php endif; ?>

<?php $deviceStatus(); ?>

<?php if ($charts):
  $keys = array_keys($charts['days']);
  $tool = array_column(array_values($charts['days']), 'tool');
  $other = array_column(array_values($charts['days']), 'other');
  $ask = array_column(array_values($charts['days']), 'ai');
  $ai = $charts['ai'];
?>
<div class="chartgrid">
  <section class="card chartcard">
    <div class="charthead"><div><h2>กิจกรรม 14 วันล่าสุด</h2><p class="small muted">รวม <?= number_format(array_sum($tool) + array_sum($other)) ?> รายการ จากประวัติการทำงาน</p></div></div>
    <?= chart_legend(['เรียก tool (MCP / ผู้ช่วย AI)', 'งานในหน้าจัดการ']) ?>
    <?= chart_columns($keys, ['เรียก tool' => $tool, 'งานในหน้าจัดการ' => $other], 'กิจกรรมรายวัน 14 วันล่าสุด') ?>
    <?= chart_table(['วันที่', 'เรียก tool', 'งานในหน้าจัดการ'], array_map(fn($d, $a, $b) => [chart_thai_date($d, true), $a, $b], $keys, $tool, $other)) ?>
  </section>
  <section class="card chartcard">
    <div class="charthead"><div><h2>คำถามถึงผู้ช่วย AI</h2><p class="small muted">จำนวนข้อความที่ผู้ใช้ส่ง ต่อวัน (14 วัน)</p></div></div>
    <div class="minikpis">
      <span><b><?= number_format(array_sum($ask)) ?></b>คำถาม 14 วัน</span>
      <span><b><?= number_format($ai['chats']) ?></b>บทสนทนาทั้งหมด</span>
      <span><b><?= $ai['in'] >= 1e6 ? number_format($ai['in'] / 1e6, 1) . 'M' : number_format($ai['in']) ?></b>token ขาเข้า</span>
      <span><b><?= $ai['out'] >= 1e6 ? number_format($ai['out'] / 1e6, 1) . 'M' : number_format($ai['out']) ?></b>token ขาออก</span>
    </div>
    <?= chart_columns($keys, ['คำถาม' => $ask], 'คำถามถึงผู้ช่วย AI รายวัน 14 วันล่าสุด') ?>
    <?= chart_table(['วันที่', 'คำถาม'], array_map(fn($d, $a) => [chart_thai_date($d, true), $a], $keys, $ask)) ?>
  </section>
  <section class="card chartcard span2">
    <?php $tmax = max(array_map(fn($t) => $t['read'] + $t['write'], $charts['tools']) ?: [1]); $tsum = array_sum(array_map(fn($t) => $t['read'] + $t['write'], $charts['tools'])); ?>
    <div class="charthead"><div><h2>Tool ตามแพลตฟอร์ม</h2><p class="small muted">เปิดใช้ <?= number_format($tsum) ?> tool · <a href="<?= h($app->url('tools')) ?>">จัดการ</a></p></div></div>
    <?= chart_legend(['อ่านอย่างเดียว', 'แก้ไขระบบ (ต้องอนุมัติ)']) ?>
    <div class="hchart" role="img" aria-label="จำนวน tool ตามแพลตฟอร์ม">
    <?php foreach ($charts['tools'] as $g => $t): $n = $t['read'] + $t['write']; ?>
      <div class="hc-row" title="<?= h("$g — อ่าน {$t['read']}, แก้ไข {$t['write']}" . ($t['off'] ? ", ปิดอยู่ {$t['off']}" : '')) ?>" tabindex="0">
        <span class="hc-lbl"><?= h($g) ?></span>
        <span class="hc-track"><span class="hc-bar" style="width:<?= round($n / $tmax * 100, 2) ?>%"><?php if ($t['read']): ?><i class="s1" style="flex:<?= $t['read'] ?>"></i><?php endif; ?><?php if ($t['write']): ?><i class="s2" style="flex:<?= $t['write'] ?>"></i><?php endif; ?></span></span>
        <span class="hc-val"><?= $n ?><?= $t['off'] ? ' <small class="muted">(ปิด ' . $t['off'] . ')</small>' : '' ?></span>
      </div>
    <?php endforeach; ?>
    </div>
    <?= chart_table(['แพลตฟอร์ม', 'อ่าน', 'แก้ไข', 'ปิดอยู่'], array_map(fn($g, $t) => [$g, $t['read'], $t['write'], $t['off']], array_keys($charts['tools']), $charts['tools'])) ?>
  </section>
</div>
<?php endif; ?>

<div class="bar">
  <h2>MCP Server</h2>
  <span>
    <button type="button" class="btn sm sec" data-test-all>ทดสอบทั้งหมด</button>
    <a class="btn sm" href="<?= h($app->url('serverform')) ?>">+ เพิ่ม</a>
  </span>
</div>
<?php $list = $servers; require __DIR__ . '/_serverlist.php'; ?>
