<div class="bar">
  <h1>MCP Servers</h1>
  <span>
    <button type="button" class="btn sm sec" data-test-all>ทดสอบทั้งหมด</button>
    <a class="btn sm sec" href="<?= h($app->url('exportjson')) ?>">ส่งออก .mcp.json</a>
    <a class="btn sm" href="<?= h($app->url('serverform')) ?>">+ เพิ่ม</a>
  </span>
</div>
<?php $list = $servers; require __DIR__ . '/_serverlist.php'; ?>
