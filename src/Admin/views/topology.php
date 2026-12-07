<p class="help">ผัง topology ของอุปกรณ์ที่ระบบเชื่อมต่ออยู่ แยกตาม site ตามข้อมูลจาก controller/อุปกรณ์จริง · ความหนาของเส้น = ปริมาณการจราจรขณะนี้ · สีเส้น = สัดส่วนการใช้ความเร็วลิงก์ · ชี้ที่อุปกรณ์หรือเส้นเพื่อดูรายละเอียด · ลากเพื่อเลื่อนผัง, Ctrl + ล้อเมาส์เพื่อย่อ/ขยาย
  · <b>การจัด site:</b> UniFi ใช้ site ของ controller · pfSense/MikroTik จัดเข้า site ที่พบ MAC อุปกรณ์ในตาราง ARP มากที่สุด ถ้าไม่พบใช้ชื่อเครื่อง</p>

<!-- แถวเดียว: แท็บ site (ซ้าย) · สถานะ + ปุ่ม (ขวา) -->
<div class="topo-bar">
  <div class="topo-tabslot" data-topo-tabslot></div>
  <span class="small muted topo-status" data-topo-status>กำลังโหลด…</span>
  <button type="button" class="btn sm" data-topo-refresh title="ดึงข้อมูลจากอุปกรณ์ใหม่">โหลดใหม่</button>
  <details class="menu">
    <summary class="btn sm sec">ตัวเลือก</summary>
    <div class="menu-list topo-opts">
      <label class="check small"><input type="checkbox" data-topo-auto> อัปเดตอัตโนมัติทุก 30 วินาที</label>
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

<div data-topo class="topo-sites"></div>
<div class="topo-tip" data-topo-tip hidden></div>
