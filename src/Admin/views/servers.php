<div class="bar">
  <h1>MCP Server</h1>
  <span>
    <button type="button" class="btn sm sec" data-test-all>ทดสอบทั้งหมด</button>
    <a class="btn sm sec" href="<?= h($app->url('exportjson')) ?>">ส่งออก .mcp.json</a>
    <?php if ($app->isAdmin()): ?><a class="btn sm" href="<?= h($app->url('serverform')) ?>">+ เพิ่ม</a><?php endif; ?>
  </span>
</div>
<?php if (!$app->isAdmin()): ?>
<p class="help">MCP Server ที่ผู้ดูแลระบบมอบหมายให้คุณเชื่อมต่อ — เปิดแต่ละตัวเพื่อดูคำสั่งเพิ่มเข้า Claude Desktop / Claude Code · ส่งออก .mcp.json รวมทุกตัวได้จากปุ่มด้านบน</p>
<?php endif; ?>
<?php $list = $servers; require __DIR__ . '/_serverlist.php'; ?>
