<p class="help">วาง AP ลงบนแปลนอาคารเพื่อดูระยะห่างจริงระหว่าง AP · <b>ขั้นตอน:</b> เพิ่มแปลน (รูป หรือพื้นที่เปล่าตามขนาดจริง) → ตั้งสเกลโดยคลิกสองจุดที่รู้ระยะ → แก้ไขห้องเพื่อใส่ชื่อห้องและผนัง → เลือก AP จากรายการแล้วคลิกตำแหน่งบนแปลน
  · มี AP ของ Omada ในอาคารเดียวกัน กดเชื่อม Omada เพื่อวางบนผังเดียวกัน
  · เปิดแท็บ อาคาร 3 มิติ เพื่อดูทุกชั้นของอาคารซ้อนกันและลากย้าย AP ได้
  · ชั้นที่ไม่มีแปลนแยก เช่น วางบนผังบริเวณ ให้เลือกชั้นที่ติดตั้งตอนวาง หรือคลิก AP แล้วเปลี่ยนชั้นที่แผงด้านขวา
  · ผังบริเวณ (แปลนที่เว้นช่องอาคารว่าง) แสดง AP จากแปลนของทุกอาคารได้ กดวางอาคารบนผังแล้วจัดตำแหน่งครั้งเดียว
  · มีแปลนหลายชั้นหรือไฟล์ชุดแปลน (.json) ใช้ปุ่มนำเข้าไฟล์
  · แปลนที่ใช้ชื่ออาคารเดียวกันจะคิดการรบกวนข้ามชั้นให้ด้วย โดยถือว่ามุมซ้ายบนของทุกชั้นตรงกัน · รัศมีสัญญาณเป็นค่าประมาณจากกำลังส่ง ระยะทาง ผนัง และพื้น ของจริงต่างได้หลายเมตร ให้ใช้เป็นแนวทางร่วมกับผลวัดจริง
  · ถามผู้ช่วย AI ได้ เช่น "วิเคราะห์ระยะห่าง AP อาคาร 5"</p>

<?php if (!$sites): ?>
<div class="card muted">ยังไม่มี UniFi console ที่ใช้งานได้ — เพิ่มที่แท็บ อุปกรณ์เครือข่าย</div>
<?php else: ?>
<div class="fp loading" data-fp data-edit="<?= $canEdit ? 1 : 0 ?>">
  <div class="fp-bar">
    <select data-fp-site aria-label="site">
      <?php foreach ($sites as $s): ?><option value="<?= h($s['id']) ?>"><?= h($s['name']) ?></option><?php endforeach; ?>
    </select>
    <select data-fp-plan aria-label="แปลน"></select>
    <?php if ($canEdit): ?>
    <button type="button" class="btn sm" data-fp-new>เพิ่มแปลน</button>
    <button type="button" class="btn sm sec" data-fp-edit>แก้ไขแปลน</button>
    <button type="button" class="btn sm sec" data-fp-scale>ตั้งสเกล</button>
    <button type="button" class="btn sm sec" data-fp-rooms aria-pressed="false">แก้ไขห้อง</button>
    <button type="button" class="btn sm sec" data-fp-links title="บอกว่าแต่ละอาคารอยู่ตรงไหนบนผังบริเวณ เพื่อให้เห็น AP ของทุกอาคารพร้อมกัน" hidden>วางอาคารบนผัง</button>
    <button type="button" class="btn sm sec" data-fp-import>นำเข้าไฟล์</button>
    <button type="button" class="btn sm sec" data-fp-omada title="วาง AP ของ Omada บนผังเดียวกับ UniFi">เชื่อม Omada</button>
    <?php endif; ?>
    <button type="button" class="btn sm sec" data-fp-export title="บันทึกทุกแปลนของ site นี้เป็นไฟล์เดียว พร้อมห้องและตำแหน่ง AP">ส่งออก</button>
    <span class="small muted fp-status" data-fp-status role="status">กำลังโหลด…</span>
    <button type="button" class="btn sm sec" data-fp-refresh title="ดึงช่องและสัญญาณของ AP จาก controller ใหม่">โหลดใหม่</button>
  </div>

  <div class="fp-load card" data-fp-load>
    <svg viewBox="0 0 320 180" aria-hidden="true">
      <path class="fp-lw" pathLength="100" d="M20 20H300V160H20Z"/><path class="fp-lw" pathLength="100" d="M110 20V90M210 20V90M20 90H300M160 90V160"/>
      <?php foreach (['65 55', '160 55', '255 55', '90 126', '230 126'] as $i => $at): ?><g transform="translate(<?= $at ?>)" style="--i:<?= $i ?>"><circle class="fp-lr" r="30"/><circle class="fp-lr b" r="30"/><circle class="fp-ld" r="4.5"/></g>
      <?php endforeach; ?>
    </svg>
    <b data-fp-loadt role="status">กำลังโหลดแปลน…</b>
    <p class="small muted" data-fp-loads></p>
    <button type="button" class="btn sm" data-fp-retry hidden>ลองอีกครั้ง</button>
  </div>

  <div class="fp-empty card" data-fp-empty hidden>
    <b>site นี้ยังไม่มีแปลน</b>
    <p class="muted">เพิ่มรูปแปลนของแต่ละชั้น หรือสร้างพื้นที่เปล่าตามขนาดจริง แล้ววาง AP ลงไปเพื่อดูระยะห่าง</p>
    <?php if ($canEdit): ?><div class="btns"><button type="button" class="btn" data-fp-new>เพิ่มแปลนแรก</button><button type="button" class="btn sec" data-fp-import>นำเข้าไฟล์</button></div><?php else: ?><p class="muted small">ต้องให้ผู้ดูแลระบบหรือผู้ปฏิบัติงานเป็นผู้เพิ่ม</p><?php endif; ?>
  </div>

  <div data-fp-main hidden>
    <div class="fp-stats" data-fp-stats></div>
    <div class="fp-tabs">
      <div role="group" aria-label="เลือกเรื่องที่จะดู">
        <button type="button" data-fp-tab="plan" aria-pressed="true">แปลน</button>
        <button type="button" data-fp-tab="3d" aria-pressed="false">อาคาร 3 มิติ</button>
        <button type="button" data-fp-tab="sec" aria-pressed="false">สัญญาณแนวตั้ง</button>
        <button type="button" data-fp-tab="an" aria-pressed="false">ผลวิเคราะห์ <span data-fp-bad hidden></span></button>
      </div>
      <button type="button" class="btn sm sec" data-fp-sidebtn data-fp-only="plan 3d sec">ซ่อนแผงข้าง</button>
      <button type="button" class="btn sm" data-fp-full>เต็มหน้าจอ</button>
    </div>
    <div class="fp-hint" data-fp-hint hidden><span></span><label>ชั้นที่ติดตั้ง <select data-fp-lv></select></label><button type="button" class="btn sm sec" data-fp-cancel>ยกเลิก</button></div>
    <div class="fp-work">
      <div class="fp-stage">
        <div class="fp-tools" data-fp-only="plan 3d sec">
          <select data-fp-set="band" aria-label="คลื่นที่แสดง"><option value="5g">5 GHz</option><option value="2g">2.4 GHz</option></select>
          <select data-fp-set="thr" aria-label="ขอบรัศมีที่ระดับสัญญาณ">
            <option value="-60">แรงมาก (−60 dBm)</option><option value="-67" selected>ใช้งานลื่น (−67 dBm)</option><option value="-75">พอต่อได้ (−75 dBm)</option><option value="-82">ยังรบกวนกันได้ (−82 dBm)</option>
          </select>
          <label class="check small" title="ไม่เปิดก็ดูชื่อได้โดยชี้หรือกดที่ AP"><input type="checkbox" data-fp-opt="names"> ชื่อ AP</label>
          <label class="check small"><input type="checkbox" data-fp-opt="cover" checked> รัศมีสัญญาณ</label>
          <label class="check small"><input type="checkbox" data-fp-opt="max" checked> วงเทา Tx 100%</label>
          <label class="check small"><input type="checkbox" data-fp-opt="wall"> ลดทอนผ่านผนัง</label>
          <label class="check small"><input type="checkbox" data-fp-opt="rooms" checked> ห้องและผนัง</label>
          <label class="check small" data-fp-only="plan 3d"><input type="checkbox" data-fp-opt="pairs" checked> เส้นคู่ที่มีปัญหา</label>
          <label class="small fp-cut" data-fp-only="plan"><span hidden data-fp-fshow>ชั้นที่แสดง <select></select></span></label>
          <label class="check small" data-fp-only="plan"><input type="checkbox" data-fp-opt="ghost"> AP ชั้นอื่น</label>
          <span class="fp-zoom" data-fp-only="plan 3d">
            <button type="button" class="iconbtn" data-fp-zoom="-1" aria-label="ย่อ">−</button>
            <span class="small muted" data-fp-zoomval>100%</span>
            <button type="button" class="iconbtn" data-fp-zoom="1" aria-label="ขยาย">+</button>
          </span>
        </div>
        <div class="fp-tools" data-fp-only="3d" hidden>
          <select data-fp-set="show3" aria-label="ชั้นที่แสดง"><option value="all">ทุกชั้น</option><option value="below">ตั้งแต่ชั้นที่เลือกลงไป</option><option value="one">เฉพาะชั้นที่เลือก</option></select>
          <label class="small fp-cut">แยกชั้น <input type="range" min="0" max="20" step="1" value="6" data-fp-gap></label>
          <span class="fp-zoom">
            <button type="button" class="btn sm sec" data-fp-cam="left" aria-label="หมุนซ้าย" title="หมุนซ้าย">↺</button>
            <button type="button" class="btn sm sec" data-fp-cam="right" aria-label="หมุนขวา" title="หมุนขวา">↻</button>
            <button type="button" class="btn sm sec" data-fp-cam="top">มุมบน</button>
            <button type="button" class="btn sm sec" data-fp-cam="reset">คืนมุมเดิม</button>
          </span>
        </div>
        <div class="fp-pane" data-fp-only="3d" hidden>
          <div class="fp-scroll fp-3d" data-fp-3d><canvas aria-hidden="true"></canvas><svg xmlns="http://www.w3.org/2000/svg" role="group" aria-label="อาคาร 3 มิติและตำแหน่ง AP"></svg></div>
          <p class="fp-3tip small muted" data-fp-3note hidden>แปลนนี้ยังไม่ได้ตั้งสเกล จึงยังสร้างภาพ 3 มิติไม่ได้ กดตั้งสเกลก่อน</p>
          <p class="fp-3tip small muted">ลากพื้นที่ว่างเพื่อหมุน · Shift+ลากหรือปุ่มขวาเพื่อเลื่อน · Ctrl+ล้อเมาส์เพื่อซูม<?php if ($canEdit): ?> · ลาก AP เพื่อย้าย · เลือก AP แล้วลากปุ่มลูกศรเหนือ AP เพื่อปรับความสูงหรือย้ายชั้น<?php endif; ?></p>
        </div>
        <div class="fp-scroll" data-fp-scroll data-fp-only="plan"><svg data-fp-svg xmlns="http://www.w3.org/2000/svg" role="group" aria-label="แปลนและตำแหน่ง AP"></svg></div>
        <div class="fp-pane fp-sec" data-fp-only="sec" hidden>
          <div class="fp-tools">
            <select data-fp-set="axis" aria-label="แนวตัด"><option value="x">ตัดตามแนวซ้าย–ขวาของแปลน</option><option value="y">ตัดตามแนวบน–ล่างของแปลน</option></select>
            <label class="small fp-cut">แนวตัดที่ <input type="range" min="0" max="1" step="0.5" data-fp-cut> <span data-fp-cutval></span></label>
            <label class="check small"><input type="checkbox" data-fp-opt="slab" checked> ลดทอนผ่านพื้น/เพดาน</label>
            <label class="check small"><input type="checkbox" data-fp-opt="mini" checked> ผังย่อ</label>
            <span class="fp-zoom"><span class="small muted" data-fp-vex></span>
              <button type="button" class="iconbtn" data-fp-sz="-1" aria-label="ย่อภาพตัด">−</button><span class="small muted" data-fp-szval>100%</span><button type="button" class="iconbtn" data-fp-sz="1" aria-label="ขยายภาพตัด">+</button>
            </span>
          </div>
          <div class="fp-mini" data-fp-minibox>
            <svg data-fp-mini xmlns="http://www.w3.org/2000/svg" role="img" aria-label="แนวตัดบนแปลน"></svg>
            <div class="small muted"><b data-fp-minititle></b>
              <p>แถบสี = ส่วนที่เห็นในภาพด้านล่าง ปลาย A อยู่ซ้าย ปลาย B อยู่ขวา</p>
              <p>จุดทึบ = AP ใกล้แนวตัดไม่เกิน 3 ม. · คลิกหรือลากบนผังเพื่อย้ายแนวตัด</p></div>
          </div>
          <div class="fp-scroll"><svg data-fp-secsvg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="ภาพตัดแนวตั้งของอาคารและรัศมีสัญญาณ"></svg></div>
          <div class="fp-cross" data-fp-cross></div>
        </div>
        <div class="fp-pane fp-an" data-fp-only="an" hidden>
        <div class="tablewrap"><table>
          <thead><tr><th>AP</th><th>จุดติดตั้ง</th><th>ช่อง 2.4 / 5 GHz</th><th>AP ใกล้สุดในแปลน</th><th>ผลวิเคราะห์</th></tr></thead>
          <tbody data-fp-rows></tbody>
        </table></div>
        </div>
        <div class="fp-legend small" data-fp-only="plan 3d sec" data-fp-chans></div>
        <div class="fp-legend small" data-fp-only="plan 3d sec">
          <span><i style="background:var(--ok)"></i>ปกติ</span><span><i style="background:var(--bad)"></i>ใกล้กันเกินไป</span><span><i style="background:var(--warn)"></i>ช่องทับกัน / ควรตรวจ</span>
          <span><i style="background:var(--sig)"></i>ห่างเกินไป</span><span><i style="background:var(--mut)"></i>ออฟไลน์</span><span>รูปร่าง AP ตามรุ่น · ขีดดำและลูกศร = ติดผนัง</span>
          <span class="fp-probe" data-fp-probe></span>
        </div>
      </div>
      <aside class="fp-side">
        <div class="card fp-ed" data-fp-ed hidden></div>
        <div class="card fp-sel" data-fp-sel hidden></div>
        <div class="card" data-fp-unplaced data-fp-only="plan 3d">
          <b>ยังไม่ได้วาง <span class="muted" data-fp-count></span></b>
          <input type="search" placeholder="ค้นหา AP ทุกแปลน…" data-fp-search aria-label="ค้นหา AP">
          <div class="fp-list" data-fp-list></div>
        </div>
        <details class="card fp-crit">
          <summary>เกณฑ์วิเคราะห์</summary>
          <label>สภาพพื้นที่<select data-fp-set="env"><option value="open">โล่ง เช่น โถง หอประชุม</option><option value="normal" selected>ห้องเรียน/สำนักงานทั่วไป</option><option value="dense">ของหรือคนหนาแน่น</option></select></label>
          <label>ใกล้กว่านี้ (ม.) = ใกล้เกินไป<input type="number" min="1" max="200" step="0.5" data-fp-crit="near" placeholder="<?= \Mcp\Floorplan::NEAR ?>"></label>
          <label>AP ใกล้สุดไกลกว่านี้ (ม.) = ห่างเกินไป<input type="number" min="2" max="500" step="0.5" data-fp-crit="far" placeholder="<?= \Mcp\Floorplan::FAR ?>"></label>
          <p class="small muted">ค่าตั้งต้นเป็นค่าประมาณทั่วไปสำหรับในอาคาร ห้องที่คนหนาแน่นหรือผนังหนาควรใช้ระยะสั้นลง</p>
        </details>
      </aside>
    </div>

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
        <label>พื้นของชั้นนี้<select name="slab"><option value="concrete">คอนกรีต</option><option value="light">พื้นเบา/ไม้</option><option value="none">เปิดโล่ง ไม่มีพื้นกั้น</option></select></label>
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
  <dialog class="fp-dlg fp-imp" data-fp-idlg>
    <form data-fp-iform>
      <h2>นำเข้าไฟล์แปลน</h2>
      <label>เลือกได้หลายไฟล์: ไฟล์ชุดแปลน (.json) หรือรูป JPG, PNG, WebP<input name="files" type="file" multiple accept=".json,application/json,image/jpeg,image/png,image/webp"></label>
      <p class="small muted">ชื่อไฟล์รูปที่มีคำว่า "ชั้น 2" หรือ "กว้าง 63 ม." จะถูกอ่านมาเติมให้ · ไม่ใส่ความกว้างก็ได้ แล้วตั้งสเกลทีหลัง</p>
      <div class="tablewrap" data-fp-iwrap hidden><table>
        <thead><tr><th>นำเข้า</th><th>ชื่อแปลน</th><th>อาคาร</th><th>ชั้น</th><th>กว้างจริง (ม.)</th><th>ข้อมูลในไฟล์</th></tr></thead><tbody data-fp-irows></tbody>
      </table></div>
      <label class="check" data-fp-iapwrap hidden><input type="checkbox" name="aps" checked> <span></span></label>
      <p class="errtext small" data-fp-ierr role="alert" hidden></p>
      <div class="btns"><button class="btn" data-fp-isubmit disabled>นำเข้า</button><button type="button" class="btn sec" data-fp-close>ปิด</button></div>
    </form>
  </dialog>
  <dialog class="fp-dlg" data-fp-odlg>
    <form data-fp-oform>
      <h2>เชื่อม AP ของ Omada</h2>
      <p class="small muted">เลือก site ของ Omada ที่ใช้อาคารเดียวกับผังนี้ AP จะไปอยู่ในรายการ "ยังไม่ได้วาง" และวิเคราะห์ช่องทับกันร่วมกับ UniFi</p>
      <div data-fp-olist></div>
      <p class="errtext small" data-fp-oerr role="alert" hidden></p>
      <div class="btns"><button class="btn" data-fp-osubmit>บันทึก</button><button type="button" class="btn sec" data-fp-close>ยกเลิก</button></div>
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
<script src="assets/floorplan-rf.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/floorplan-rf.js') ?>" defer></script>
<script src="assets/floorplan-site.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/floorplan-site.js') ?>" defer></script>
<script src="assets/floorplan-ap.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/floorplan-ap.js') ?>" defer></script>
<script src="assets/floorplan-3d.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/floorplan-3d.js') ?>" defer></script>
<script src="assets/floorplan.js?v=<?= @filemtime(dirname(__DIR__, 3) . '/public/admin/assets/floorplan.js') ?>" defer></script>
<?php endif; ?>
