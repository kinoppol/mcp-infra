<?php
$cur = $chat ? (int)$chat['model_ref'] : 0;
if (!$cur && $models) $cur = (int)($_SESSION['ai_model'] ?? $models[0]['id']);
?>
<div class="aiwrap">
  <aside class="aiside">
    <a class="btn" href="<?= h($app->url('ai')) ?>">+ สนทนาใหม่</a>
    <nav>
    <?php foreach ($chats as $c): ?>
      <a class="<?= $chat && (int)$c['id'] === $chat['id'] ? 'on' : '' ?>" href="<?= h($app->url('ai', ['chat' => $c['id']])) ?>"><?= h($c['title'] ?: '(ไม่มีชื่อ)') ?></a>
    <?php endforeach; ?>
    </nav>
  </aside>

  <section class="aimain">
    <?php if (!$models): ?>
      <div class="card warn">ยังไม่มีโมเดลที่เปิดใช้ — ไปที่ <a href="<?= h($app->url('aiproviders')) ?>">ผู้ให้บริการ AI</a> เพิ่ม API key แล้วเปิดใช้โมเดลอย่างน้อย 1 ตัว</div>
    <?php endif; ?>
    <?php if ($chat): ?>
      <div class="bar aihead">
        <b><?= h($chat['title']) ?></b>
        <span class="muted small">token: เข้า <?= number_format((int)$chat['tokens_in']) ?> · ออก <?= number_format((int)$chat['tokens_out']) ?>
          <form method="post" action="<?= h($app->url('aichatdelete')) ?>" class="inline" data-confirm="ลบบทสนทนานี้?">
            <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="chat" value="<?= (int)$chat['id'] ?>">
            <button class="btn sm sec">ลบ</button>
          </form></span>
      </div>
    <?php endif; ?>

    <div id="ailog" class="ailog">
      <?php if (!$chat): ?>
        <div class="aiempty muted">
          <p><b>ผู้ช่วยดูแลระบบ</b></p><p class="help">สั่งงานด้วยภาษาธรรมดา ผู้ช่วยจะใช้ tool ของ infra (Proxmox, RADIUS, pfSense) ดูข้อมูลจริงให้</p>
          <p><span class="tag" data-example>ดู LXC ทุกตัวบน pve และตัวไหนมีแพ็กเกจรออัปเดต</span> <span class="tag" data-example>สรุปสถานะ backup ของทุกเครื่อง Proxmox</span> <span class="tag" data-example>ผู้ใช้ที่ล็อกอิน WiFi ไม่ผ่านวันนี้</span> <span class="tag" data-example>สรุปสถานะ gateway ของ pfSense</span></p>
          <p class="small help">คำสั่งที่แก้ไขระบบ (start/stop, snapshot, อัปเดต, เพิ่มผู้ใช้ ฯลฯ) จะขึ้นให้กด <b>อนุมัติ</b> ก่อนทุกครั้ง<?= $readOnly ? ' · ตอนนี้เปิด READ_ONLY อยู่ จึงใช้ได้เฉพาะ tool อ่านอย่างเดียว' : '' ?></p>
        </div>
      <?php endif; ?>
    </div>
    <div id="aipending"></div>

    <form id="aiform" class="aiform">
      <input type="hidden" name="chat" value="<?= $chat ? (int)$chat['id'] : 0 ?>">
      <textarea name="text" rows="3" placeholder="พิมพ์คำสั่งหรือคำถาม… (Enter = ส่ง, Shift+Enter = ขึ้นบรรทัดใหม่)" <?= $models ? '' : 'disabled' ?>></textarea>
      <div class="btns">
        <select name="model" style="max-width:360px">
          <?php $g = null; foreach ($models as $m): if ($g !== $m['provider']) { if ($g !== null) echo '</optgroup>'; $g = $m['provider']; echo '<optgroup label="' . h($g) . '">'; } ?>
            <option value="<?= (int)$m['id'] ?>" <?= (int)$m['id'] === $cur ? 'selected' : '' ?>><?= h($m['model_id']) ?></option>
          <?php endforeach; if ($g !== null) echo '</optgroup>'; ?>
        </select>
        <label class="check small"><input type="checkbox" name="tools" value="1" checked> ใช้ tools ของ infra</label>
        <button class="btn" <?= $models ? '' : 'disabled' ?>>ส่ง</button>
        <span class="muted small" id="aistatus"></span>
      </div>
    </form>
  </section>
</div>
<script type="application/json" id="aidata"><?= json_encode(['messages' => $messages, 'pending' => $pending], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="assets/ai.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/ai.js') ?>" defer></script>
