<?php use Mcp\Admin\AiClient; $P = AiClient::PRESETS;
$uid = (int)$_SESSION['uid'];
$isAdmin = $app->isAdmin();
$canManage = fn(array $p) => $p['owner_id'] === null ? $isAdmin : $p['owner_id'] === $uid;
$scopeTag = fn(array $p) => $p['owner_id'] === null ? '<span class="tag">ส่วนกลาง</span>' : '<span class="tag ok">ส่วนตัว</span>'; ?>
<div class="bar">
  <h1>ผู้ให้บริการ AI</h1>
  <span><a class="btn sec" href="<?= h($app->url('ai')) ?>">ไปหน้าผู้ช่วย AI →</a></span>
</div>
<p class="help">เชื่อมต่อได้หลายราย แต่ละรายเปิด/ปิดได้โดยไม่ต้องลบ · API key เก็บแบบเข้ารหัสและไม่แสดงกลับ ·
  หลังบันทึกให้กด <b>ทดสอบ / ดึงรายชื่อโมเดล</b> แล้วเลือกเปิดโมเดลที่จะใช้<br>
  <b>ส่วนกลาง</b> = ผู้ดูแลระบบตั้งไว้ ทุกคนใช้ได้ (ไม่เห็น key) · <b>ส่วนตัว</b> = ใช้ API key ของคุณเอง เห็นและใช้ได้เฉพาะคุณ</p>

<?php if ($providers): ?>
<div class="tablewrap"><table>
  <thead><tr><th>ประเภท</th><th>ชื่อ</th><th>รูปแบบ API / Base URL</th><th>โมเดลที่เปิด</th><th>สถานะ</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($providers as $p): ?>
    <tr class="<?= $p['enabled'] ? '' : 'off' ?>" data-provider="<?= (int)$p['id'] ?>">
      <td><?= $scopeTag($p) ?></td>
      <td><b><?= h($p['name']) ?></b><br><span class="muted small"><?= h($P[$p['preset']]['label'] ?? $p['preset']) ?> · key <?= $p['has_key'] ? h($p['key_hint']) : 'ไม่มี' ?></span></td>
      <td><span class="tag"><?= $p['kind'] === 'anthropic' ? 'Anthropic' : 'OpenAI-compatible' ?></span><br><span class="mono small"><?= h($p['base_url']) ?></span></td>
      <td><?= (int)$p['model_on'] ?> / <?= (int)$p['model_count'] ?></td>
      <td class="status"><span class="badge <?= $p['enabled'] ? h($p['last_status']) : '' ?>"><?= $p['enabled'] ? ($p['last_status'] === 'online' ? 'ใช้ได้' : ($p['last_status'] === 'error' ? 'ผิดพลาด' : 'ยังไม่ทดสอบ')) : 'ปิดอยู่' ?></span>
        <div class="muted small msg"><?= h($p['last_message']) ?></div></td>
      <td class="actions">
        <?php if (!$canManage($p)): ?><span class="muted small">จัดการโดยผู้ดูแลระบบ</span><?php else: ?>
        <a class="btn sm" href="<?= h($app->url('aiproviders', ['id' => $p['id']])) ?>">โมเดล</a>
        <a class="btn sm sec" href="<?= h($app->url('aiproviders', ['edit' => $p['id']])) ?>">แก้ไข</a>
        <form method="post" action="<?= h($app->url('aiprovidertoggle')) ?>" class="inline">
          <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
          <button class="btn sm <?= $p['enabled'] ? 'sec' : 'ok' ?>"><?= $p['enabled'] ? 'ปิดใช้' : 'เปิดใช้' ?></button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>

<?php if (!$showForm): ?>
<details class="addform" id="addprov"<?= $providers && !isset($_GET['addscope']) ? '' : ' open' ?>>
<summary class="btn sm">+ เพิ่มผู้ให้บริการ</summary>
<div class="card">
  <div class="addhead"><b>เลือกผู้ให้บริการที่จะเพิ่ม<?= $isAdmin ? '' : ' (ส่วนตัว)' ?></b><button type="button" class="x" data-addform-close aria-label="ปิด">×</button></div>
  <?php $central = $isAdmin && ($_GET['addscope'] ?? '') === 'central'; if ($isAdmin): ?>
  <div class="btns"><span class="muted small">เพิ่มเป็น:</span>
    <a class="btn sm <?= $central ? 'sec' : '' ?>" href="<?= h($app->url('aiproviders')) ?>#addprov">ส่วนตัว (key ของฉัน)</a>
    <a class="btn sm <?= $central ? '' : 'sec' ?>" href="<?= h($app->url('aiproviders', ['addscope' => 'central'])) ?>#addprov">ส่วนกลาง (ทุกคนใช้ได้)</a></div>
  <?php endif; ?>
  <div class="presetgrid">
  <?php foreach ($P as $k => $pr): ?>
    <a class="card preset" href="<?= h($app->url('aiproviders', ['preset' => $k] + ($central ? ['scope' => 'central'] : []))) ?>#provform">
      <b><?= h($pr['label']) ?></b>
      <span class="muted small help"><?= h($pr['help']) ?></span>
    </a>
  <?php endforeach; ?>
  </div>
</div>
</details>
<?php endif; ?>

<?php if ($prov): ?>
<h2 id="models">โมเดลของ <?= h($prov['name']) ?> <?= $scopeTag($prov) ?> <?= $prov['enabled'] ? '' : '<span class="badge">ผู้ให้บริการนี้ปิดอยู่</span>' ?></h2>
<div class="card" data-provider="<?= (int)$prov['id'] ?>">
  <div class="btns">
    <button type="button" class="btn" data-ai-test="<?= (int)$prov['id'] ?>">ทดสอบ / ดึงรายชื่อโมเดล</button>
    <span class="small msg muted"><?= h($prov['last_message']) ?></span>
  </div>
  <?php if ($models): ?>
  <form method="post" action="<?= h($app->url('aimodelsave')) ?>" data-model-form>
    <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="provider" value="<?= (int)$prov['id'] ?>">
    <div class="btns">
      <input type="search" placeholder="ค้นหาโมเดล…" data-model-filter style="max-width:320px">
      <label class="check small"><input type="checkbox" data-model-onlyon> แสดงเฉพาะที่เลือก</label>
      <button type="button" class="btn sm sec" data-model-all="1">เลือกทั้งหมดที่แสดง</button>
      <button type="button" class="btn sm sec" data-model-all="0">ไม่เลือกทั้งหมดที่แสดง</button>
      <span class="muted small" data-model-count></span>
    </div>
    <div class="modellist">
    <?php foreach ($models as $m): ?>
      <label class="check model" data-name="<?= h(mb_strtolower($m['model_id'] . ' ' . $m['label'])) ?>">
        <input type="checkbox" name="models[]" value="<?= (int)$m['id'] ?>" <?= $m['enabled'] ? 'checked' : '' ?>>
        <span class="mono"><?= h($m['model_id']) ?></span><?php if ($m['label'] !== '' && $m['label'] !== $m['model_id']): ?> <span class="muted small"><?= h($m['label']) ?></span><?php endif; ?>
      </label>
    <?php endforeach; ?>
    </div>
    <div class="btns savebar">
      <button class="btn" data-model-save>บันทึกการเลือกโมเดล</button>
      <span class="small" data-model-dirty></span>
    </div>
  </form>
  <?php else: ?>
    <p class="muted">ยังไม่มีรายชื่อโมเดล — กดทดสอบเพื่อดึงจากผู้ให้บริการ</p>
  <?php endif; ?>
  <details class="addform">
  <summary class="btn sm sec">+ เพิ่มโมเดลเอง</summary>
  <form method="post" action="<?= h($app->url('aimodeladd')) ?>" class="btns">
    <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="provider" value="<?= (int)$prov['id'] ?>">
    <input name="model_id" placeholder="ชื่อโมเดล (ถ้าไม่อยู่ในรายการ)" style="max-width:320px" required>
    <button class="btn sm">เพิ่มและเปิดใช้</button>
    <button type="button" class="btn sm sec" data-addform-close>ยกเลิก</button>
  </form>
  </details>
</div>
<?php endif; ?>

<?php if ($showForm): $isEdit = (int)$f['id'] > 0; ?>
<form method="post" action="<?= h($app->url('aiprovidersave')) ?>" class="card" id="provform">
  <div class="addhead"><b><?= $isEdit ? 'แก้ไข ' . h($f['name']) : 'เพิ่มผู้ให้บริการ · ' . h($P[$f['preset']]['label'] ?? $f['preset']) ?> <?= $scopeTag($f) ?></b><a class="x" href="<?= h($app->url('aiproviders')) ?>" aria-label="ปิด">×</a></div>
  <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>">
  <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
  <input type="hidden" name="preset" value="<?= h($f['preset']) ?>">
  <input type="hidden" name="scope" value="<?= $f['owner_id'] === null ? 'central' : 'personal' ?>">
  <p class="help"><?= h($P[$f['preset']]['help'] ?? '') ?></p>
  <div class="grid">
    <label>ชื่อที่แสดง<input name="name" value="<?= h($f['name']) ?>" required maxlength="64"></label>
    <label>รูปแบบ API
      <select name="kind">
        <option value="openai" <?= $f['kind'] === 'openai' ? 'selected' : '' ?>>OpenAI-compatible (/chat/completions)</option>
        <option value="anthropic" <?= $f['kind'] === 'anthropic' ? 'selected' : '' ?>>Anthropic (/v1/messages)</option>
      </select></label>
  </div>
  <label>Base URL<input name="base_url" value="<?= h($f['base_url']) ?>" required placeholder="https://.../v1"></label>
  <label>API key<?= $isEdit && $f['has_key'] ? ' (ตอนนี้ ' . h($f['key_hint']) . ' — เว้นว่าง = ใช้ค่าเดิม)' : '' ?>
    <input type="password" name="api_key" autocomplete="new-password" <?= !$isEdit && ($P[$f['preset']]['key'] ?? true) ? 'required' : '' ?>></label>
  <label class="check"><input type="checkbox" name="enabled" <?= !empty($f['enabled']) ? 'checked' : '' ?>> เปิดใช้งาน</label>
  <div class="btns">
    <button class="btn">บันทึก</button>
    <a class="btn sec" href="<?= h($app->url('aiproviders')) ?>">ยกเลิก</a>
    <?php if ($isEdit): ?>
      <button class="btn danger" form="delprov">ลบผู้ให้บริการนี้</button>
    <?php endif; ?>
  </div>
</form>
<?php if ($isEdit): ?>
<form id="delprov" method="post" action="<?= h($app->url('aiproviderdelete')) ?>" data-confirm="ลบ <?= h($f['name']) ?> และรายชื่อโมเดลทั้งหมดของผู้ให้บริการนี้? (ถ้าแค่ไม่ต้องการใช้ชั่วคราว ให้กด ปิดใช้ แทน)">
  <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
</form>
<?php endif; ?>
<?php endif; ?>

<script src="assets/ai.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/ai.js') ?>" defer></script>
