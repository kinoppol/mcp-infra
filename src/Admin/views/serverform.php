<h1><?= h($title) ?></h1>
<?php if ($presets && !$s['id']): ?>
  <p class="muted">เริ่มจากเทมเพลต:
  <?php foreach ($presets as $k => $p): ?><a class="tag link" href="<?= h($app->url('serverform', ['preset' => $k])) ?>"><?= h($k) ?></a> <?php endforeach; ?></p>
<?php endif; ?>
<form method="post" action="<?= h($app->url('serversave')) ?>" class="card" id="serverform">
  <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
  <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
  <div class="grid">
    <label>ชื่อ (ใช้เป็นชื่อใน Claude)<input name="name" value="<?= h($s['name']) ?>" required pattern="[A-Za-z0-9_\-]{1,64}"></label>
    <label>ชนิดการเชื่อมต่อ
      <select name="transport" data-transport>
        <option value="stdio" <?= $s['transport'] === 'stdio' ? 'selected' : '' ?>>stdio — รันโปรแกรมในเครื่อง</option>
        <option value="http" <?= $s['transport'] === 'http' ? 'selected' : '' ?>>http — Streamable HTTP (remote)</option>
      </select></label>
  </div>
  <label>คำอธิบาย<input name="description" value="<?= h($s['description']) ?>" maxlength="255"></label>

  <div data-show="stdio">
    <label>Command<input name="command" value="<?= h($s['command']) ?>" placeholder="npx"></label>
    <label>Arguments (หนึ่งบรรทัดต่อหนึ่ง argument)<textarea name="args" rows="4" placeholder="-y&#10;@modelcontextprotocol/server-memory"><?= h(implode("\n", $s['args'])) ?></textarea></label>
    <label>Environment (KEY=VALUE หนึ่งบรรทัดต่อหนึ่งตัว)<textarea name="env" rows="3"><?php foreach ($s['env'] as $k => $v) echo h("$k=$v\n"); ?></textarea></label>
  </div>
  <div data-show="http">
    <label>URL<input name="url" value="<?= h($s['url']) ?>" placeholder="https://host/mcp/"></label>
    <label>Headers (Name: value หนึ่งบรรทัดต่อหนึ่งตัว)<textarea name="headers" rows="3" placeholder="Authorization: Bearer xxx"><?php foreach ($s['headers'] as $k => $v) echo h("$k: $v\n"); ?></textarea></label>
    <label class="check"><input type="checkbox" name="verify_ssl" <?= $s['verify_ssl'] ? 'checked' : '' ?>> ตรวจใบรับรอง SSL (ปิดเฉพาะใบรับรอง self-signed ในวง LAN)</label>
  </div>
  <label class="check"><input type="checkbox" name="enabled" <?= $s['enabled'] ? 'checked' : '' ?>> เปิดใช้งาน</label>
  <div class="btns"><button class="btn" type="submit">บันทึก</button><a class="btn sec" href="<?= h($app->url('servers')) ?>">ยกเลิก</a></div>
</form>
