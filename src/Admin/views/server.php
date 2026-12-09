<div class="bar">
  <h1><?= h($s['name']) ?> <span class="tag"><?= h($s['transport']) ?></span> <?= $s['enabled'] ? '' : '<span class="tag">ปิดอยู่</span>' ?></h1>
  <?php if ($app->isAdmin()): ?>
  <span>
    <a class="btn sm sec" href="<?= h($app->url('serverform', ['id' => $s['id']])) ?>">แก้ไข</a>
    <form method="post" action="<?= h($app->url('servertoggle')) ?>" class="inline">
      <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
      <button class="btn sm sec"><?= $s['enabled'] ? 'ปิดใช้งาน' : 'เปิดใช้งาน' ?></button>
    </form>
    <form method="post" action="<?= h($app->url('serverdelete')) ?>" class="inline" data-confirm="ลบ <?= h($s['name']) ?> ?">
      <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
      <button class="btn sm danger">ลบ</button>
    </form>
  </span>
  <?php endif; ?>
</div>
<p class="muted"><?= h($s['description']) ?></p>

<div class="card" data-server="<?= (int)$s['id'] ?>">
  <div class="tablewrap"><table class="kv">
    <?php if ($s['transport'] === 'http'): ?>
      <tr><th>URL</th><td class="mono"><?= h($s['url']) ?></td></tr>
      <?php foreach ($s['headers'] as $k => $v): ?><tr><th><?= h($k) ?></th><td class="mono">••••••••</td></tr><?php endforeach; ?>
    <?php else: ?>
      <tr><th>Command</th><td class="mono"><?= h($s['command']) ?></td></tr>
      <tr><th>Args</th><td class="mono"><?= h(implode(' ', $s['args'])) ?></td></tr>
      <?php foreach ($s['env'] as $k => $v): ?><tr><th>env <?= h($k) ?></th><td class="mono">••••••••</td></tr><?php endforeach; ?>
    <?php endif; ?>
    <tr><th>ทดสอบล่าสุด</th><td class="status">
      <span class="badge <?= h($s['last_status']) ?>"><?= h($s['last_status']) ?></span>
      <span class="muted small"><?= h($s['last_checked_at'] ?? '') ?></span>
      <div class="muted small msg"><?= h($s['last_message']) ?></div></td></tr>
  </table></div>
  <?php if ($app->isAdmin() || $s['transport'] === 'http'): ?>
  <button type="button" class="btn" data-test="<?= (int)$s['id'] ?>">ทดสอบการเชื่อมต่อ + ดึงรายชื่อ tools</button>
  <?php endif; ?>
  <?php if ($s['transport'] === 'stdio' && !$canRun): ?><p class="help">การทดสอบ stdio จะรันโปรแกรมบนเซิร์ฟเวอร์ จึงเปิดเฉพาะ<?= $app->isAdmin() ? 'เมื่อเรียกจาก localhost' : 'ผู้ดูแลระบบ — เพิ่มเข้า Claude แล้วตรวจด้วย <code>claude mcp list</code> แทน' ?></p><?php endif; ?>
  <div class="tools" hidden></div>
</div>

<h2>นำไปใช้กับ Claude</h2>
<?php
$n = h($s['name']);
$ask = 'ตอนนี้คุณเชื่อมต่อ MCP server ชื่อ "' . $s['name'] . '" อยู่หรือไม่ และมี tools อะไรบ้าง?';
$needs = $s['transport'] === 'http' ? 'Node.js' : h($s['command']);

/** กล่องคำสั่งพร้อมปุ่มคัดลอก */
$box = function (string $code): string {
    return '<pre class="code">' . h($code) . '</pre><div class="btns"><button type="button" class="btn sm" data-copy>คัดลอก</button></div>';
};
?>
<?php if (!empty($s['own_token'])): ?>
<div class="card"><b class="warntext">ใช้ token ส่วนตัวของคุณ</b> — แทน <code>&lt;TOKEN-ส่วนตัว&gt;</code> ในคำสั่งด้านล่างด้วย token จากหน้า
  <a href="<?= h($app->url('account')) ?>#tokens">บัญชีผู้ใช้</a> (<code>mcpu_…</code>) · Claude จะเห็นเฉพาะ tool และอุปกรณ์ตามสิทธิ์ของบัญชีคุณ</div>
<?php endif; ?>
<p class="warntext small">คำสั่งด้านล่างมี token ฝังอยู่ — อย่าส่งต่อให้คนอื่น</p>

<div class="cmd">
  <div class="cmd-h"><b>Claude Desktop (Windows)</b></div>
  <ol class="howto">
    <li>ปิด Claude Desktop: คลิกขวาไอคอน Claude ที่มุมขวาล่างของจอ → <b>Quit</b></li>
    <li>วางคำสั่งนี้ใน PowerShell — ต้องขึ้น <code>OK: added '<?= $n ?>'</code>
      <?= $box(Mcp\Admin\ClientConfig::desktopMergePs($s)) ?></li>
    <li>เปิด Claude Desktop แล้วถามในแชต — ต้องได้รายชื่อ tools
      <?= $box($ask) ?></li>
  </ol>
  <details>
    <summary class="muted">ถ้าไม่ได้ผล</summary>
    <ul class="howto">
      <li>เครื่องนี้ต้องมี <?= $needs ?> — ติดตั้งแล้วรีสตาร์ตเครื่องหนึ่งครั้ง</li>
      <li>เปิดโฟลเดอร์ log แล้วดูไฟล์ <code>mcp-server-<?= $n ?>.log</code>
        <?= $box('explorer "$env:LOCALAPPDATA\Claude\Logs"') ?></li>
      <li>macOS: เพิ่มรายการนี้ใต้ <code>mcpServers</code> ใน <code>~/Library/Application Support/Claude/claude_desktop_config.json</code> แล้ว Quit/เปิดแอปใหม่
        <?= $box($desk) ?></li>
    </ul>
  </details>
</div>

<div class="cmd">
  <div class="cmd-h"><b>Claude Code (เทอร์มินัล)</b></div>
  <ol class="howto">
    <li>วางคำสั่งนี้ในเทอร์มินัล
      <?= $box($cc) ?></li>
    <li>ตรวจด้วย <code>claude mcp list</code> — ต้องเห็น <code><?= $n ?>: … ✓ Connected</code></li>
  </ol>
  <details>
    <summary class="muted">ไม่มีคำสั่ง claude / ต้องการตั้งเฉพาะโปรเจกต์</summary>
    <ul class="howto">
      <li>บันทึกเนื้อหานี้เป็นไฟล์ <code>.mcp.json</code> ที่รากโปรเจกต์ แล้วเปิด Claude Code ในโฟลเดอร์นั้นและกดอนุมัติ (อย่า commit ไฟล์นี้ขึ้น Git)
        <?= $box($mj) ?></li>
    </ul>
  </details>
</div>

<p class="muted">Claude บน Android / iOS / เว็บ: ดูเมนู <a href="<?= h($app->url('mobile')) ?>">Claude มือถือ</a></p>
