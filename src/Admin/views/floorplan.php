<p class="help">วาง AP ลงบนแปลนอาคารเพื่อดูระยะห่างจริงระหว่าง AP · <b>ขั้นตอน:</b> เพิ่มแปลน (รูป หรือพื้นที่เปล่าตามขนาดจริง) → ตั้งสเกลโดยคลิกสองจุดที่รู้ระยะ → เลือก AP จากรายการแล้วคลิกตำแหน่งบนแปลน
  · แปลนที่ใช้ชื่ออาคารเดียวกันจะคิดการรบกวนข้ามชั้นให้ด้วย โดยถือว่ามุมซ้ายบนของทุกชั้นตรงกัน · ระยะไม่ได้คิดผนัง ให้ใช้เป็นแนวทางร่วมกับผลวัดสัญญาณจริง
  · ถามผู้ช่วย AI ได้ เช่น "วิเคราะห์ระยะห่าง AP อาคาร 5"</p>

<?php if (!$sites): ?>
<div class="card muted">ยังไม่มี UniFi console ที่ใช้งานได้ — เพิ่มที่แท็บ อุปกรณ์เครือข่าย</div>
<?php else: ?>
<div class="fp" data-fp data-edit="<?= $canEdit ? 1 : 0 ?>">
  <div class="fp-bar">
    <select data-fp-site aria-label="site">
      <?php foreach ($sites as $s): ?><option value="<?= h($s['id']) ?>"><?= h($s['name']) ?></option><?php endforeach; ?>
    </select>
    <select data-fp-plan aria-label="แปลน"></select>
    <?php if ($canEdit): ?>
    <button type="button" class="btn sm" data-fp-new>เพิ่มแปลน</button>
    <button type="button" class="btn sm sec" data-fp-edit>แก้ไขแปลน</button>
    <button type="button" class="btn sm sec" data-fp-scale>ตั้งสเกล</button>
    <?php endif; ?>
    <span class="small muted fp-status" data-fp-status role="status">กำลังโหลด…</span>
    <button type="button" class="btn sm sec" data-fp-refresh title="ดึงช่องและสัญญาณของ AP จาก controller ใหม่">โหลดใหม่</button>
  </div>

  <div class="fp-empty card" data-fp-empty hidden>
    <b>site นี้ยังไม่มีแปลน</b>
    <p class="muted">เพิ่มรูปแปลนของแต่ละชั้น หรือสร้างพื้นที่เปล่าตามขนาดจริง แล้ววาง AP ลงไปเพื่อดูระยะห่าง</p>
    <?php if ($canEdit): ?><button type="button" class="btn" data-fp-new>เพิ่มแปลนแรก</button><?php else: ?><p class="muted small">ต้องให้ผู้ดูแลระบบหรือผู้ปฏิบัติงานเป็นผู้เพิ่ม</p><?php endif; ?>
  </div>

  <div data-fp-main hidden>
    <div class="fp-stats" data-fp-stats></div>
    <div class="fp-hint" data-fp-hint hidden><span></span><button type="button" class="btn sm sec" data-fp-cancel>ยกเลิก</button></div>
    <div class="fp-work">
      <div class="fp-stage">
        <div class="fp-tools">
          <label class="check small"><input type="checkbox" data-fp-opt="cover" checked> รัศมีครอบคลุม</label>
          <label class="check small"><input type="checkbox" data-fp-opt="pairs" checked> เส้นคู่ที่มีปัญหา</label>
          <label class="check small"><input type="checkbox" data-fp-opt="ghost"> AP ชั้นอื่น</label>
          <span class="fp-zoom">
            <button type="button" class="iconbtn" data-fp-zoom="-1" aria-label="ย่อ">−</button>
            <span class="small muted" data-fp-zoomval>100%</span>
            <button type="button" class="iconbtn" data-fp-zoom="1" aria-label="ขยาย">+</button>
          </span>
        </div>
        <div class="fp-scroll" data-fp-scroll><svg data-fp-svg xmlns="http://www.w3.org/2000/svg" role="group" aria-label="แปลนและตำแหน่ง AP"></svg></div>
        <div class="fp-legend small">
          <span><i style="background:var(--ok)"></i>ปกติ</span><span><i style="background:var(--bad)"></i>ใกล้กันเกินไป</span><span><i style="background:var(--warn)"></i>ช่องทับกัน / ควรตรวจ</span>
          <span><i style="background:var(--sig)"></i>ห่างเกินไป</span><span><i style="background:var(--mut)"></i>ออฟไลน์</span>
        </div>
      </div>
      <aside class="fp-side">
        <div class="card fp-sel" data-fp-sel hidden></div>
        <div class="card">
          <b>ยังไม่ได้วาง <span class="muted" data-fp-count></span></b>
          <input type="search" placeholder="ค้นหา AP…" data-fp-search aria-label="ค้นหา AP">
          <div class="fp-list" data-fp-list></div>
        </div>
        <details class="card fp-crit">
          <summary>เกณฑ์วิเคราะห์ (เมตร)</summary>
          <label>ใกล้กว่านี้ = ใกล้เกินไป<input type="number" min="1" max="200" step="0.5" data-fp-crit="near" placeholder="<?= \Mcp\Floorplan::NEAR ?>"></label>
          <label>AP ใกล้สุดไกลกว่านี้ = ห่างเกินไป<input type="number" min="2" max="500" step="0.5" data-fp-crit="far" placeholder="<?= \Mcp\Floorplan::FAR ?>"></label>
          <label>รัศมีครอบคลุมต่อ AP<input type="number" min="2" max="200" step="0.5" data-fp-crit="radius" placeholder="<?= \Mcp\Floorplan::RADIUS ?>"></label>
          <p class="small muted">ค่าตั้งต้นเป็นค่าประมาณทั่วไปสำหรับในอาคาร ห้องที่คนหนาแน่นหรือผนังหนาควรใช้ระยะสั้นลง</p>
        </details>
      </aside>
    </div>
    <h2>ผลวิเคราะห์ระยะห่าง</h2>
    <div class="tablewrap"><table>
      <thead><tr><th>AP</th><th>ช่อง 2.4 / 5 GHz</th><th>AP ใกล้สุดในแปลน</th><th>ผลวิเคราะห์</th></tr></thead>
      <tbody data-fp-rows></tbody>
    </table></div>
  </div>

  <?php if ($canEdit): ?>
  <dialog class="fp-dlg" data-fp-dlg>
    <form data-fp-form>
      <h2 data-fp-dlgtitle>เพิ่มแปลน</h2>
      <input type="hidden" name="id">
      <label>ชื่อแปลน<input name="name" required maxlength="120" placeholder="เช่น อาคาร 5 ชั้น 2"></label>
      <div class="grid">
        <label>อาคาร<input name="building" maxlength="120" placeholder="ใช้ชื่อเดียวกันทุกชั้น"></label>
        <label>ชั้น<input name="floor" type="number" min="-10" max="200" value="1"></label>
        <label>ความสูงต่อชั้น (ม.)<input name="floor_height" type="number" min="2" max="20" step="0.1" value="3.5"></label>
      </div>
      <label>รูปแปลน (JPG, PNG, WebP)<input name="file" type="file" accept="image/jpeg,image/png,image/webp"></label>
      <p class="small muted">ไม่เลือกรูป = พื้นที่เปล่าตามขนาดด้านล่าง · แปลนที่เป็น PDF ให้บันทึกเป็นรูปก่อน · รูปใหญ่จะถูกย่อให้อัตโนมัติ</p>
      <div class="grid">
        <label>ความกว้างจริง (ม.)<input name="width_m" type="number" min="1" max="5000" step="0.01" placeholder="ไม่รู้ก็เว้นไว้ แล้วตั้งสเกลทีหลัง"></label>
        <label data-fp-hm>ความยาวจริง (ม.)<input name="height_m" type="number" min="1" max="5000" step="0.01" placeholder="เฉพาะพื้นที่เปล่า"></label>
      </div>
      <p class="errtext small" data-fp-err role="alert" hidden></p>
      <div class="btns"><button class="btn" data-fp-submit>บันทึก</button><button type="button" class="btn sec" data-fp-close>ยกเลิก</button>
        <button type="button" class="btn danger" data-fp-del style="margin-left:auto" hidden>ลบแปลน</button></div>
    </form>
  </dialog>
  <dialog class="fp-dlg" data-fp-sdlg>
    <form data-fp-sform>
      <h2>ระยะจริงระหว่างสองจุด</h2>
      <label>ระยะ (เมตร)<input name="m" type="number" min="0.1" max="5000" step="0.01" required></label>
      <p class="errtext small" data-fp-serr role="alert" hidden></p>
      <div class="btns"><button class="btn">ตั้งสเกล</button><button type="button" class="btn sec" data-fp-close>ยกเลิก</button></div>
    </form>
  </dialog>
  <?php endif; ?>
</div>
<script src="assets/floorplan.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/floorplan.js') ?>" defer></script>
<?php endif; ?>
