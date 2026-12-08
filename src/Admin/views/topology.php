<p class="help">ผัง topology ของอุปกรณ์ที่ระบบเชื่อมต่ออยู่ แยกตาม site ตามข้อมูลจาก controller/อุปกรณ์จริง · ความหนาของเส้น = ปริมาณการจราจรขณะนี้ · สีเส้น = สัดส่วนการใช้ความเร็วลิงก์ · ชี้ที่อุปกรณ์หรือเส้นเพื่อดูรายละเอียด · ลากเพื่อเลื่อนผัง, Ctrl + ล้อเมาส์เพื่อย่อ/ขยาย
  · <b>การจัด site:</b> UniFi ใช้ site ของ controller · pfSense/MikroTik จัดเข้า site ที่พบ MAC อุปกรณ์ในตาราง ARP มากที่สุด ถ้าไม่พบใช้ชื่อเครื่อง</p>

<!-- แถวเดียว: แท็บ site (ซ้าย) · สถานะ + ปุ่ม (ขวา) -->
<div class="topo-bar">
  <div class="topo-tabslot" data-topo-tabslot><span class="skel-tab"></span><span class="skel-tab" style="width:80px"></span><span class="skel-tab" style="width:95px"></span></div>
  <span class="small muted topo-status" data-topo-status>กำลังโหลด…</span>
  <!-- ความถี่อัปเดตสถานะอัตโนมัติ: ลูกศร 3/2/1 ตัว = เร็ว/ปานกลาง/ช้า -->
  <div class="topo-rate" role="radiogroup" aria-label="ความถี่อัปเดตสถานะอัตโนมัติ">
    <?php foreach (['fast' => ['เร็ว', 'ทุก 1 นาที', 3], 'medium' => ['ปานกลาง', 'ทุก 3 นาที', 2], 'slow' => ['ช้า', 'ทุก 10 นาที', 1]] as $k => [$label, $every, $n]): ?>
      <button type="button" role="radio" aria-checked="false" data-topo-rate="<?= $k ?>" title="อัปเดตสถานะ<?= $label ?> — <?= $every ?>" aria-label="<?= $label ?> (<?= $every ?>)">
        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><?php for ($i = 0; $i < $n; $i++): $x = 12 - ($n - 1) * 3 + $i * 6; ?><path d="M<?= $x - 3 ?> 7l5 5-5 5"/><?php endfor; ?></svg>
      </button>
    <?php endforeach; ?>
  </div>
  <button type="button" class="btn sm" data-topo-refresh title="ดึงข้อมูลจากอุปกรณ์ใหม่">โหลดใหม่</button>
  <details class="menu">
    <summary class="btn sm sec">ตัวเลือก</summary>
    <div class="menu-list topo-opts">
      <label class="check small"><input type="checkbox" data-topo-anim checked> ภาพเคลื่อนไหวการจราจร</label>
      <label class="check small"><input type="checkbox" data-topo-aps checked> แสดง AP</label>
      <label class="check small"><input type="checkbox" data-topo-offline checked> แสดงเครื่องที่ออฟไลน์</label>
    </div>
  </details>
  <details class="menu">
    <summary class="btn sm sec">สัญลักษณ์</summary>
    <div class="menu-list topo-legend" aria-label="คำอธิบายเส้น">
      <b class="small">สีเส้น = ใช้ความเร็วลิงก์</b>
      <span><svg width="28" height="10" aria-hidden="true"><line x1="0" y1="5" x2="28" y2="5" stroke="var(--flow-1)" stroke-width="3"/></svg>&lt; 10%</span>
      <span><svg width="28" height="10" aria-hidden="true"><line x1="0" y1="5" x2="28" y2="5" stroke="var(--flow-2)" stroke-width="3"/></svg>10–50%</span>
      <span><svg width="28" height="10" aria-hidden="true"><line x1="0" y1="5" x2="28" y2="5" stroke="var(--flow-3)" stroke-width="3"/></svg>50–80%</span>
      <span><svg width="28" height="10" aria-hidden="true"><line x1="0" y1="5" x2="28" y2="5" stroke="var(--flow-4)" stroke-width="3"/></svg>&gt; 80% (ใกล้เต็ม)</span>
      <span><svg width="28" height="10" aria-hidden="true"><line x1="0" y1="5" x2="28" y2="5" stroke="var(--rule2)" stroke-width="2"/></svg>ไม่มีการจราจร</span>
      <span><svg width="28" height="10" aria-hidden="true"><line x1="0" y1="5" x2="28" y2="5" stroke="var(--mut)" stroke-width="2" stroke-dasharray="2 4"/></svg>ไร้สาย (mesh)</span>
      <span><svg width="28" height="10" aria-hidden="true"><line x1="0" y1="5" x2="28" y2="5" stroke="var(--mut)" stroke-width="2" stroke-dasharray="7 4"/></svg>อนุมาน / ออฟไลน์</span>
      <span class="small muted">ความหนา = ปริมาณข้อมูล · จุดวิ่ง = ทิศทางและความเร็วการไหล</span>
      <b class="small" style="margin-top:6px">แถบซ้ายของ AP = ผู้ใช้ / ที่แนะนำของรุ่น</b>
      <span><i class="lg-swatch" style="background:var(--ok)"></i>&lt; 60% ปกติ</span>
      <span><i class="lg-swatch" style="background:var(--warn)"></i>60–90% ค่อนข้างแน่น</span>
      <span><i class="lg-swatch" style="background:var(--bad)"></i>≥ 90% เต็ม / เกินที่แนะนำ</span>
      <span class="small muted">ตัวเลข เช่น 16/40 = ผู้ใช้ตอนนี้ / ที่แนะนำ (ปรับได้ด้วย UNIFI_AP_CAPACITY ใน config)</span>
    </div>
  </details>
  <details class="menu">
    <summary class="btn sm sec">พิมพ์</summary>
    <div class="menu-list">
      <a href="#" data-topo-print="one">พิมพ์ site นี้ <span class="muted small">A4 แนวนอน</span></a>
      <a href="#" data-topo-print="all">พิมพ์ทุก site <span class="muted small">หน้าละ site</span></a>
    </div>
  </details>
</div>

<div data-topo class="topo-sites">
  <!-- skeleton ระหว่างรอข้อมูลรอบแรก (render() จะแทนที่ทั้งหมด) -->
  <div class="card topo-site topo-skel" aria-busy="true" aria-label="กำลังดึงข้อมูลผังเครือข่าย">
    <div class="topo-head"><span class="skel-bar" style="width:160px"></span><span class="skel-bar" style="width:90px"></span><span class="skel-bar" style="width:120px"></span><span class="skel-bar" style="width:110px;margin-left:auto"></span></div>
    <div class="topo-canvas skel-canvas"><svg viewBox="0 0 960 320" width="100%" preserveAspectRatio="xMinYMid meet" aria-hidden="true"><path class="skel-line" d="M220 160 C260 160 240 85 280 85"/><path class="skel-line" d="M220 160 C260 160 240 235 280 235"/><path class="skel-line" d="M460 85 C500 85 500 60 540 60"/><path class="skel-line" d="M460 85 C500 85 500 160 540 160"/><path class="skel-line" d="M460 235 C500 235 500 260 540 260"/><path class="skel-line" d="M700 60 C740 60 760 35 800 35"/><path class="skel-line" d="M700 60 C740 60 760 85 800 85"/><path class="skel-line" d="M700 160 C740 160 760 135 800 135"/><path class="skel-line" d="M700 160 C740 160 760 185 800 185"/><path class="skel-line" d="M700 260 C740 260 760 235 800 235"/><path class="skel-line" d="M700 260 C740 260 760 285 800 285"/><rect class="skel-box" x="20" y="143" width="200" height="34" rx="8"/><rect class="skel-box" x="280" y="68" width="180" height="34" rx="8"/><rect class="skel-box" x="280" y="218" width="180" height="34" rx="8"/><rect class="skel-box" x="540" y="43" width="160" height="34" rx="8"/><rect class="skel-box" x="540" y="143" width="160" height="34" rx="8"/><rect class="skel-box" x="540" y="243" width="160" height="34" rx="8"/><rect class="skel-box" x="800" y="18" width="140" height="34" rx="8"/><rect class="skel-box" x="800" y="68" width="140" height="34" rx="8"/><rect class="skel-box" x="800" y="118" width="140" height="34" rx="8"/><rect class="skel-box" x="800" y="168" width="140" height="34" rx="8"/><rect class="skel-box" x="800" y="218" width="140" height="34" rx="8"/><rect class="skel-box" x="800" y="268" width="140" height="34" rx="8"/></svg></div>
    <p class="small muted skel-note">กำลังดึงข้อมูลจาก controller และอุปกรณ์แต่ละตัว — อาจใช้เวลา 10–30 วินาทีเมื่อมีหลาย site</p>
  </div>
</div>
<div class="topo-tip" data-topo-tip hidden></div>
