<?php
$cur = $chat ? (int)$chat['model_ref'] : 0;
if (!$cur && $models) $cur = (int)($_SESSION['ai_model'] ?? $models[0]['id']);
$examples = ['สรุปสถานะเครื่อง Proxmox ทุกเครื่อง', 'AP ตัวไหนออฟไลน์อยู่บ้าง', 'สรุปสถานะ backup ของทุกเครื่อง', 'ผู้ใช้ที่ล็อกอิน WiFi ไม่ผ่านวันนี้'];
?>
<div class="aiwrap">
  <aside class="aiside">
    <a class="btn ainew" href="<?= h($app->url('ai')) ?>">+ สนทนาใหม่</a>
    <nav>
    <?php foreach ($chats as $c): ?>
      <a class="<?= $chat && (int)$c['id'] === $chat['id'] ? 'on' : '' ?>" href="<?= h($app->url('ai', ['chat' => $c['id']])) ?>" title="<?= h($c['title']) ?>"><?= h($c['title'] ?: '(ไม่มีชื่อ)') ?></a>
    <?php endforeach; ?>
    </nav>
  </aside>

  <section class="aimain">
    <?php if ($chat): ?>
      <div class="aihead">
        <b title="<?= h($chat['title']) ?>"><?= h($chat['title']) ?></b>
        <span class="muted small" title="เวลาที่ผู้ช่วยและ tool แสดงเป็น time zone นี้">🕒 <?= h(Mcp\Admin\AiAgent::tzLabel()) ?> · token เข้า <?= number_format((int)$chat['tokens_in']) ?> · ออก <?= number_format((int)$chat['tokens_out']) ?></span>
        <form method="post" action="<?= h($app->url('aichatdelete')) ?>" class="inline" data-confirm="ลบบทสนทนานี้?">
          <input type="hidden" name="_csrf" value="<?= h($app->csrf()) ?>"><input type="hidden" name="chat" value="<?= (int)$chat['id'] ?>">
          <button class="btn sm sec">ลบ</button>
        </form>
      </div>
    <?php endif; ?>

    <div class="aiscroll">
      <?php if (!$models): ?>
        <div class="card warn">ยังไม่มีโมเดลที่เปิดใช้ — ไปที่ <a href="<?= h($app->url('aiproviders')) ?>">ผู้ให้บริการ AI</a> เพิ่ม API key แล้วเปิดใช้โมเดลอย่างน้อย 1 ตัว</div>
      <?php endif; ?>
      <div id="ailog" class="ailog">
        <?php if (!$chat): ?>
          <div class="aiempty">
            <div class="aiempty-mark">▚</div>
            <h2 class="aiempty-h">มีอะไรให้ช่วยดูแลระบบวันนี้?</h2>
            <p class="muted help">ผู้ช่วยใช้ tool ของ infra ดูข้อมูลจริงให้ · คำสั่งที่แก้ไขระบบจะขึ้นให้กด <b>อนุมัติ</b> ก่อนทุกครั้ง<?= $readOnly ? ' · ตอนนี้เปิด READ_ONLY ใช้ได้เฉพาะ tool อ่านอย่างเดียว' : '' ?></p>
            <div class="aichips">
              <?php foreach ($examples as $ex): ?><button type="button" class="aichip" data-example><?= h($ex) ?></button><?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
      <div id="aipending"></div>
    </div>

    <div id="aiauto" class="aiauto" hidden></div>
    <form id="aiform" class="aiform">
      <input type="hidden" name="chat" value="<?= $chat ? (int)$chat['id'] : 0 ?>">
      <div class="composer">
        <textarea name="text" rows="1" placeholder="ถามหรือสั่งงาน…" <?= $models ? '' : 'disabled' ?>></textarea>
        <div class="composer-bar">
          <select name="model" title="โมเดล">
            <?php $g = null; foreach ($models as $m): $gl = $m['provider'] . ($m['owner_id'] !== null ? ' (ส่วนตัว)' : ''); if ($g !== $gl) { if ($g !== null) echo '</optgroup>'; $g = $gl; echo '<optgroup label="' . h($g) . '">'; } ?>
              <?php $short = preg_replace('~^.*/~', '', (string)$m['model_id']) ?: $m['model_id']; // ตัด prefix เช่น unsloth/ , models/ ออก ?>
              <option value="<?= (int)$m['id'] ?>" title="<?= h($m['model_id']) ?>" <?= (int)$m['id'] === $cur ? 'selected' : '' ?>><?= h($short) ?></option>
            <?php endforeach; if ($g !== null) echo '</optgroup>'; ?>
          </select>
          <label class="check small" title="ให้ผู้ช่วยเรียก tool ดูข้อมูลจริง (ปิดถ้าโมเดลไม่รองรับ tool calling)"><input type="checkbox" name="tools" value="1" checked> tools</label>
          <span class="muted small aihint" title="time zone ของเวลาในคำตอบ">🕒 <?= h(Mcp\Admin\AiAgent::tzLabel()) ?> · Enter ส่ง · Shift+Enter ขึ้นบรรทัด</span>
          <button class="sendbtn" title="ส่ง" aria-label="ส่ง" <?= $models ? '' : 'disabled' ?>>
            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </button>
        </div>
      </div>
    </form>
  </section>
</div>
<script type="application/json" id="aidata"><?= json_encode(['messages' => $messages, 'pending' => $pending, 'auto' => $chat['auto_approve']['tools'] ?? []], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="assets/ai.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/ai.js') ?>" defer></script>
