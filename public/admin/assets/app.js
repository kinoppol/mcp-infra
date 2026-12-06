'use strict';
const csrf = document.querySelector('meta[name=csrf]')?.content || '';

async function copyText(text) {
  try { await navigator.clipboard.writeText(text); return true; } catch (_) { /* http ที่ไม่ใช่ localhost ไม่มี clipboard API */ }
  const ta = document.createElement('textarea');
  ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
  document.body.appendChild(ta); ta.select();
  let ok = false;
  try { ok = document.execCommand('copy'); } catch (_) {}
  ta.remove();
  return ok;
}

async function post(page, data) {
  const fd = new FormData();
  fd.append('_csrf', csrf);
  for (const [k, v] of Object.entries(data)) fd.append(k, v);
  const r = await fetch('index.php?p=' + page, { method: 'POST', body: fd, headers: { 'X-CSRF-Token': csrf } });
  const t = await r.text();
  try { return JSON.parse(t); } catch (_) { throw new Error('เซิร์ฟเวอร์ตอบกลับผิดรูปแบบ (HTTP ' + r.status + ')'); }
}

function showTestResult(id, r) {
  document.querySelectorAll('[data-server="' + id + '"]').forEach(box => {
    const st = box.querySelector('.status');
    if (st) {
      const b = st.querySelector('.badge');
      if (b) { b.className = 'badge ' + (r.ok ? 'online' : 'error'); b.textContent = r.ok ? 'ออนไลน์' : 'ผิดพลาด'; }
      const m = st.querySelector('.msg');
      if (m) m.textContent = r.message + (r.ms ? ' (' + r.ms + ' ms)' : '');
    }
    const tools = box.querySelector('.tools');
    if (tools) {
      tools.hidden = false;
      tools.replaceChildren();
      const h = document.createElement('b');
      h.textContent = (r.server ? r.server + ' — ' : '') + (r.tools?.length || 0) + ' tools';
      tools.append(h);
      if (r.tools?.length) {
        const ul = document.createElement('div'); ul.className = 'taglist';
        r.tools.forEach(n => { const s = document.createElement('span'); s.className = 'tag'; s.textContent = n; ul.append(s); });
        tools.append(ul);
      } else if (!r.ok) {
        const p = document.createElement('p'); p.className = 'errtext'; p.textContent = r.message; tools.append(p);
      }
    }
  });
}

async function testServer(btn) {
  const id = btn.dataset.test;
  const old = btn.textContent;
  btn.disabled = true; btn.textContent = 'กำลังทดสอบ…';
  try { showTestResult(id, await post('servertest', { id })); }
  catch (e) { showTestResult(id, { ok: false, message: e.message, tools: [] }); }
  btn.disabled = false; btn.textContent = old;
}

document.addEventListener('click', async e => {
  const copy = e.target.closest('[data-copy]');
  if (copy) {
    // คัดลอก <pre> ที่อยู่ติดก่อนกลุ่มปุ่มนี้ (กรณีหลายกล่องในการ์ดเดียว) ไม่งั้นใช้ตัวแรกของการ์ด
    const prev = copy.closest('.btns')?.previousElementSibling;
    const pre = prev?.matches('pre.code') ? prev : copy.closest('.cmd, .card')?.querySelector('pre.code');
    if (pre && await copyText(pre.textContent)) {
      const o = copy.textContent; copy.textContent = 'คัดลอกแล้ว ✔';
      setTimeout(() => (copy.textContent = o), 1500);
    }
    return;
  }

  const run = e.target.closest('[data-run]');
  if (run) {
    const card = run.closest('.cmd');
    const out = card.querySelector('pre.out');
    const cmd = card.querySelector('pre.code')?.textContent || '';
    if (!confirm('ยืนยันรันคำสั่งนี้บนเซิร์ฟเวอร์?\n\n' + cmd)) return;
    run.disabled = true; out.hidden = false; out.textContent = 'กำลังรัน… (อาจใช้เวลาหลายนาที อย่าปิดหน้านี้)';
    try {
      const r = await post('run', { id: run.dataset.run });
      out.textContent = (r.ok ? '✔ ' : '✖ ') + r.msg + (r.out ? '\n\n' + r.out : '');
      out.className = 'out ' + (r.ok ? 'okout' : 'errout');
      if (!r.ok && !r.out) out.textContent += '\n\nคัดลอกคำสั่งด้านบนไปรันเองในเทอร์มินัลได้';
    } catch (err) { out.textContent = '✖ ' + err.message; out.className = 'out errout'; }
    run.disabled = false;
    return;
  }

  const dev = e.target.closest('[data-pve-test], [data-net-test]');
  if (dev) { await testDevice(dev); return; }

  const ta = e.target.closest('[data-dt-testall]');
  if (ta) {
    // ทดสอบทีละเครื่องเฉพาะแถวที่แสดงอยู่ (หลังค้นหา/กรอง/แบ่งหน้า)
    ta.disabled = true;
    const t = document.querySelector('[data-datatable="' + ta.dataset.dtTestall + '"]');
    for (const b of t.querySelectorAll('tbody tr:not([hidden]) :is([data-pve-test],[data-net-test])')) await testDevice(b);
    ta.disabled = false;
    return;
  }

  const th = e.target.closest('.datatable th[data-sort]');
  if (th) { th.closest('table')._dt?.sort(th.cellIndex); return; }

  const tm = e.target.closest('[data-theme-set]');
  if (tm) { setTheme(tm.dataset.themeSet); return; }

  const t = e.target.closest('[data-test]');
  if (t) { testServer(t); return; }

  if (e.target.closest('[data-test-all]')) {
    for (const b of document.querySelectorAll('button[data-test]')) await testServer(b);
  }
});

document.addEventListener('submit', e => {
  const msg = e.target.dataset?.confirm;
  if (msg && !confirm(msg)) e.preventDefault();
});

// สลับช่องกรอกตามชนิด transport
const sel = document.querySelector('[data-transport]');
if (sel) {
  const apply = () => document.querySelectorAll('[data-show]').forEach(d => (d.hidden = d.dataset.show !== sel.value));
  sel.addEventListener('change', apply); apply();
}

// ปุ่ม "? คำอธิบาย" — ซ่อนคำอธิบาย/วิธีใช้ไว้จนกว่าจะกด (จำค่าไว้ในเบราว์เซอร์)
(() => {
  const btn = document.querySelector('[data-help-toggle]');
  if (!btn) return;
  const set = on => {
    document.body.classList.toggle('show-help', on);
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    btn.textContent = on ? '× ซ่อนคำอธิบาย' : '? คำอธิบาย';
  };
  let on = false;
  try { on = localStorage.getItem('mcp-help') === '1'; } catch (_) {}
  set(on);
  if (!document.querySelector('.help')) btn.hidden = true;
  btn.addEventListener('click', () => {
    on = !on; set(on);
    try { localStorage.setItem('mcp-help', on ? '1' : '0'); } catch (_) {}
  });
})();

// คลิกตัวอย่างคำสั่งในหน้าผู้ช่วย AI เพื่อเติมลงช่องพิมพ์
document.addEventListener('click', e => {
  const ex = e.target.closest('[data-example]');
  if (!ex) return;
  const ta = document.querySelector('#aiform textarea');
  if (ta && !ta.disabled) { ta.value = ex.textContent; ta.focus(); }
});

// ปุ่ม submit ที่ต้องยืนยันก่อน (เช่น ปิด 2FA)
document.addEventListener('click', e => {
  const b = e.target.closest('[data-confirm-click]');
  if (b && !confirm(b.dataset.confirmClick)) e.preventDefault();
});

// หน้าเปิด/ปิด tool
(() => {
  const form = document.querySelector('[data-tools-form]');
  if (!form) return;
  const rows = () => [...form.querySelectorAll('[data-tool-row]')];
  const sync = () => {
    rows().forEach(r => r.classList.toggle('off', !r.querySelector('input').checked));
    form.querySelectorAll('table').forEach(t => {
      const cb = [...t.querySelectorAll('[data-tool-row] input')];
      const g = t.querySelector('[data-tool-group]');
      if (g) { g.checked = cb.every(c => c.checked); g.indeterminate = !g.checked && cb.some(c => c.checked); }
    });
    const all = rows(), on = all.filter(r => r.querySelector('input').checked).length;
    form.querySelector('[data-tool-count]').textContent = 'เปิด ' + on + ' / ' + all.length;
    form.querySelector('[data-tool-dirty]').textContent = 'มีการเปลี่ยนแปลง — กดบันทึก';
  };
  form.addEventListener('change', e => {
    if (e.target.matches('[data-tool-group]')) e.target.closest('table').querySelectorAll('[data-tool-row] input').forEach(c => (c.checked = e.target.checked));
    sync();
  });
  form.querySelectorAll('[data-tool-set]').forEach(b => b.addEventListener('click', () => {
    rows().forEach(r => (r.querySelector('input').checked = b.dataset.toolSet === 'all' || r.dataset.write === '0'));
    sync();
  }));
  form.querySelector('[data-tool-filter]').addEventListener('input', e => {
    const q = e.target.value.toLowerCase().trim();
    rows().forEach(r => (r.hidden = q !== '' && !r.dataset.name.includes(q)));
  });
})();

/* ---------- ทดสอบอุปกรณ์ (Proxmox / เครือข่าย) ---------- */
async function testDevice(btn) {
  const box = btn.closest('tr, .card'), msg = box.querySelector('.msg');
  btn.disabled = true; msg.textContent = 'กำลังทดสอบ…'; msg.className = 'muted small msg';
  try {
    const r = btn.dataset.pveTest !== undefined
      ? await post('proxmoxtest', { name: btn.dataset.pveTest })
      : await post('nettest', { type: btn.dataset.netTest, name: btn.dataset.name });
    msg.textContent = (r.ok ? '✔ ' : '✖ ') + r.message; msg.className = 'small msg ' + (r.ok ? '' : 'errtext');
  } catch (err) { msg.textContent = '✖ ' + err.message; msg.className = 'small msg errtext'; }
  btn.disabled = false;
}

/* ---------- ตารางแบบ datatable: ค้นหา, กรอง, เรียงตามคอลัมน์, แบ่งหน้า (ไม่ใช้ไลบรารีภายนอก) ---------- */
function initDataTable(table) {
  const key = table.dataset.datatable, tbody = table.tBodies[0];
  const rows = [...tbody.rows];
  const $ = sel => document.querySelector('[' + sel + '="' + key + '"]');
  const search = $('data-dt-search'), filter = $('data-dt-filter'), foot = $('data-dt-foot');
  const size = foot?.querySelector('[data-dt-size]'), info = foot?.querySelector('[data-dt-info]');
  const prev = foot?.querySelector('[data-dt-prev]'), next = foot?.querySelector('[data-dt-next]');
  const store = 'dt:' + key;
  let st = { page: 0, col: -1, dir: 1, q: '', f: '', n: size ? size.value : '25' };
  try { Object.assign(st, JSON.parse(sessionStorage.getItem(store) || '{}')); } catch (_) {}
  if (search) search.value = st.q;
  if (filter && [...filter.options].some(o => o.value === st.f)) filter.value = st.f;
  if (size && [...size.options].some(o => o.value === String(st.n))) size.value = st.n;
  const cell = (r, i) => (r.cells[i]?.textContent || '').trim();

  function render() {
    st.q = search?.value || ''; st.f = filter?.value || ''; st.n = size?.value || '0';
    const q = st.q.trim().toLowerCase(), fc = +(filter?.dataset.col || 0);
    const list = rows.filter(r => (!q || r.textContent.toLowerCase().includes(q)) && (!st.f || cell(r, fc) === st.f));
    if (st.col >= 0) list.sort((a, b) => cell(a, st.col).localeCompare(cell(b, st.col), 'th', { numeric: true, sensitivity: 'base' }) * st.dir);
    const per = +st.n || list.length || 1, pages = Math.max(1, Math.ceil(list.length / per));
    st.page = Math.min(Math.max(0, st.page), pages - 1);
    const from = st.page * per, shown = new Set(list.slice(from, from + per));
    for (const r of list) tbody.append(r);   // ย้ายแถว (ไม่สร้างใหม่ ผลทดสอบในแถวยังอยู่)
    for (const r of rows) r.hidden = !shown.has(r);
    for (const h of table.tHead.rows[0].cells) h.removeAttribute('aria-sort');
    if (st.col >= 0) table.tHead.rows[0].cells[st.col]?.setAttribute('aria-sort', st.dir > 0 ? 'ascending' : 'descending');
    if (info) info.textContent = list.length
      ? 'แสดง ' + (from + 1) + '–' + Math.min(list.length, from + per) + ' จาก ' + list.length + (list.length < rows.length ? ' (ทั้งหมด ' + rows.length + ')' : '')
      : (rows.length ? 'ไม่พบรายการที่ตรงกับการค้นหา' : 'ไม่มีรายการ');
    if (prev) prev.disabled = st.page === 0;
    if (next) next.disabled = st.page >= pages - 1;
    if (foot) foot.hidden = !rows.length;
    try { sessionStorage.setItem(store, JSON.stringify(st)); } catch (_) {}
  }
  table._dt = { sort(i) { st.dir = st.col === i ? -st.dir : 1; st.col = i; render(); } };
  search?.addEventListener('input', () => { st.page = 0; render(); });
  filter?.addEventListener('change', () => { st.page = 0; render(); });
  size?.addEventListener('change', () => { st.page = 0; render(); });
  prev?.addEventListener('click', () => { st.page--; render(); });
  next?.addEventListener('click', () => { st.page++; render(); });
  render();
}
document.querySelectorAll('table[data-datatable]').forEach(initDataTable);

/* ---------- โหมดแสดงผล: สว่าง / มืด / ตามระบบ (เก็บใน cookie ให้ PHP ใส่ data-theme ตั้งแต่โหลดหน้า ไม่กะพริบ) ---------- */
function setTheme(mode) {
  const root = document.documentElement;
  if (mode === 'light' || mode === 'dark') root.dataset.theme = mode; else { delete root.dataset.theme; mode = 'system'; }
  document.cookie = 'theme=' + mode + '; path=/; max-age=31536000; samesite=strict';
  document.querySelectorAll('[data-theme-set]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.themeSet === mode)));
}
// ปิดเมนู <details class="menu"> เมื่อคลิกที่อื่น
document.addEventListener('click', e => {
  document.querySelectorAll('details.menu[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; });
});
