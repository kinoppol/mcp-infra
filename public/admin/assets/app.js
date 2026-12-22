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
    // เปลี่ยนเฉพาะข้อความ (คงไอคอนไว้) — จอเล็กซ่อนข้อความเหลือแต่ไอคอน
    const t = btn.querySelector('span');
    if (t) t.textContent = on ? 'ซ่อนคำอธิบาย' : 'คำอธิบาย';
    btn.setAttribute('aria-label', on ? 'ซ่อนคำอธิบาย' : 'แสดงคำอธิบาย');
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
/* ---------- กระดิ่งแจ้งเตือน: ปัญหาที่ยังค้างอยู่ (เก็บผลไว้ 60 วินาทีต่อแท็บ) ---------- */
(() => {
  const box = document.querySelector('[data-alerts]');
  if (!box) return;
  const list = box.querySelector('[data-alerts-list]'), badge = box.querySelector('[data-alerts-count]');
  const KEY = 'alerts', TTL = 60000;
  const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };
  const ago = t => { const m = Math.round((Date.now() / 1000 - t) / 60); return m < 1 ? 'เมื่อสักครู่' : m < 60 ? m + ' นาทีที่แล้ว' : m < 1440 ? Math.round(m / 60) + ' ชม. ที่แล้ว' : Math.round(m / 1440) + ' วันที่แล้ว'; };

  function paint(d) {
    const items = d.items || [], bad = items.filter(i => i.level === 'bad').length;
    box.classList.toggle('has-bad', bad > 0);
    box.classList.toggle('has-warn', !bad && items.length > 0);
    badge.hidden = !items.length; badge.textContent = items.length > 99 ? '99+' : items.length;
    box.querySelector('summary').setAttribute('aria-label', items.length ? 'การแจ้งเตือน ' + items.length + ' รายการ' : 'การแจ้งเตือน — ไม่มีปัญหาค้าง');
    const nodes = items.map(i => {
      const a = el('a', 'alertitem'); a.href = i.href;
      a.append(el('i', 'dot ' + (i.level === 'bad' ? 'bad' : 'warn')), el('b', '', i.title));
      const sm = el('small', '', (i.at ? ago(i.at) + ' · ' : '') + (i.detail || '')); sm.title = i.detail || '';
      a.append(sm); return a;
    });
    if (!nodes.length) nodes.push(el('p', 'muted small alertempty', '✓ ไม่มีปัญหาค้างอยู่'));
    list.replaceChildren(...nodes);
    box.querySelector('.alertfoot')?.remove();
    const foot = el('div', 'alertfoot', d.devtest ? 'สถานะอุปกรณ์มาจากการทดสอบล่าสุด · ตรวจเมื่อ ' + new Date(d.at).toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit' })
      : 'ยังไม่มีผลทดสอบอุปกรณ์ — กด ตรวจใหม่ ที่แผงสถานะอุปกรณ์ในแดชบอร์ด');
    box.querySelector('.alertpanel').append(foot);
  }

  async function load(force) {
    if (!force) {
      try { const c = JSON.parse(sessionStorage.getItem(KEY) || 'null'); if (c && Date.now() - c.at < TTL) return paint(c); } catch (_) {}
    }
    const btn = box.querySelector('[data-alerts-refresh]'); btn.disabled = true;
    try {
      const j = await post('alerts', force ? { fresh: 1 } : {});
      if (!j.ok) throw new Error(j.message || 'ผิดพลาด');
      j.at = Date.now();
      try { sessionStorage.setItem(KEY, JSON.stringify(j)); } catch (_) {}
      paint(j);
    } catch (e) {
      list.replaceChildren(el('p', 'muted small alertempty', 'ตรวจไม่สำเร็จ: ' + e.message));
    } finally { btn.disabled = false; }
  }

  box.querySelector('[data-alerts-refresh]').addEventListener('click', e => { e.preventDefault(); load(true); });
  document.addEventListener('alerts:refresh', () => load(true));
  load(false);
})();
/* ---------- ฟอร์มเพิ่ม (details.addform): เปิดแล้วโฟกัสช่องแรก, ปุ่ม × / ยกเลิก ปิดกลับ ---------- */
document.addEventListener('toggle', e => {
  const d = e.target;
  if (!(d instanceof HTMLDetailsElement) || !d.classList.contains('addform') || !d.open) return;
  const f = d.querySelector('input:not([type=hidden]):not([type=checkbox]),select,textarea');
  if (f) f.focus({ preventScroll: true });
  d.scrollIntoView({ block: 'nearest', behavior: 'instant' });
}, true);
document.addEventListener('click', e => {
  const b = e.target.closest('[data-addform-close]');
  if (!b) return;
  const d = b.closest('details.addform');
  if (!d) return;
  e.preventDefault(); d.open = false; d.querySelector('summary')?.focus();
});
/* ---------- ปุ่มเมนู: จอกว้าง = ยุบเหลือแถบไอคอน (จำไว้ใน cookie), จอแคบ = เปิด/ปิดเมนูแบบลิ้นชัก ---------- */
document.addEventListener('click', e => {
  const t = e.target.closest('[data-nav-toggle],[data-nav-close]');
  if (!t) return;
  const btn = document.querySelector('[data-nav-toggle]');
  if (t.matches('[data-nav-toggle]') && matchMedia('(min-width: 901px)').matches) {
    const rail = document.body.classList.toggle('nav-rail');
    document.cookie = 'nav=' + (rail ? 'rail' : '') + ';path=/;max-age=31536000;samesite=lax';
    btn?.setAttribute('aria-expanded', String(!rail));
    return;
  }
  const open = t.matches('[data-nav-toggle]') && !document.body.classList.contains('nav-open');
  document.body.classList.toggle('nav-open', open);
  btn?.setAttribute('aria-expanded', String(open));
});
document.addEventListener('keydown', e => { if (e.key === 'Escape') document.body.classList.remove('nav-open'); });

/* ---------- แดชบอร์ด: สถานะอุปกรณ์ (ทดสอบ API ทีละเครื่อง พร้อมกันครั้งละ 4, จำผล 2 นาทีใน sessionStorage) ---------- */
(() => {
  const box = document.querySelector('[data-devstat]');
  if (!box) return;
  const rows = [...box.querySelectorAll('.dsrow')];
  const KEY = 'devstat', TTL = 120000;
  const res = new Map();
  const id = r => r.dataset.devType + ':' + r.dataset.devName;

  function paint() {
    const n = { ok: 0, bad: 0, pending: 0 };
    rows.forEach(r => { const s = r.dataset.state; n[s === 'ok' || s === 'bad' ? s : 'pending']++; });
    for (const k in n) box.querySelector('[data-devstat-n="' + k + '"]').textContent = n[k];
    const meter = box.querySelector('[data-devstat-meter]');
    meter.replaceChildren(...['ok', 'bad', 'pending'].filter(k => n[k]).map(k => { const i = document.createElement('i'); i.className = k; i.style.flex = n[k]; return i; }));
    const max = Math.max(1000, ...[...res.values()].filter(v => v.ok).map(v => v.ms));
    rows.forEach(r => {
      const v = res.get(id(r)), bar = r.querySelector('.dsbar i');
      bar.style.width = v && v.ok ? Math.max(2, v.ms / max * 100) + '%' : '0';
    });
  }

  function show(r, v) {
    r.dataset.state = v.ok ? 'ok' : 'bad';
    r.querySelector('.dspill').textContent = v.ok ? 'เชื่อมต่อได้' : 'ผิดพลาด';
    r.querySelector('.dsms').textContent = v.ok ? (v.ms >= 1000 ? (v.ms / 1000).toFixed(1) + ' s' : v.ms + ' ms') : '—';
    const m = r.querySelector('.dsmsg'); m.textContent = v.message || ''; m.title = v.message || '';
    res.set(id(r), v);
  }

  async function check(r) {
    r.dataset.state = 'run'; r.querySelector('.dspill').textContent = 'กำลังตรวจ…';
    const t0 = performance.now();
    let v;
    try {
      const j = r.dataset.devTest === 'pve'
        ? await post('proxmoxtest', { name: r.dataset.devName })
        : await post('nettest', { type: r.dataset.devType, name: r.dataset.devName });
      v = { ok: !!j.ok, message: j.message || '' };
    } catch (e) { v = { ok: false, message: e.message }; }
    v.ms = Math.round(performance.now() - t0);
    show(r, v); paint();
  }

  async function runAll() {
    const btn = box.querySelector('[data-devstat-run]'); btn.disabled = true;
    res.clear(); rows.forEach(r => { r.dataset.state = 'pending'; r.querySelector('.dspill').textContent = 'รอตรวจ'; r.querySelector('.dsms').textContent = '—'; r.querySelector('.dsmsg').textContent = ''; });
    paint();
    const q = [...rows];
    await Promise.all(Array.from({ length: Math.min(4, q.length) }, async () => { while (q.length) await check(q.shift()); }));
    const at = Date.now();
    try { sessionStorage.setItem(KEY, JSON.stringify({ at, res: [...res] })); } catch (_) {}
    stamp(at); btn.disabled = false;
    document.dispatchEvent(new CustomEvent('alerts:refresh'));
  }

  function stamp(at) { box.querySelector('[data-devstat-time]').textContent = '· ตรวจเมื่อ ' + new Date(at).toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit' }); }

  box.querySelector('[data-devstat-run]').addEventListener('click', runAll);
  let cached = null;
  try { cached = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (_) {}
  if (cached && Date.now() - cached.at < TTL) {
    const m = new Map(cached.res);
    if (rows.every(r => m.has(id(r)))) { rows.forEach(r => show(r, m.get(id(r)))); paint(); stamp(cached.at); return; }
  }
  runAll();
})();

/* ---------- ผังเครือข่าย: วาด topology แยก site (SVG, จัดวางแบบต้นไม้ซ้าย→ขวา) + การจราจรบนลิงก์ ---------- */
(() => {
  const root = document.querySelector('[data-topo]');
  if (!root) return;
  const tip = document.querySelector('[data-topo-tip]'), status = document.querySelector('[data-topo-status]');
  const optAnim = document.querySelector('[data-topo-anim]'), optAps = document.querySelector('[data-topo-aps]'), optOff = document.querySelector('[data-topo-offline]');
  const NS = 'http://www.w3.org/2000/svg', COLW = 300, ROWH = 44, BW = 216, BH = 34;
  // ไอคอนประเภทอุปกรณ์ (เส้น 24×24) แสดงคู่กับชื่อย่อในป้าย
  const ICON = {
    internet: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.6 2.6 3.6 5.6 3.6 9s-1 6.4-3.6 9c-2.6-2.6-3.6-5.6-3.6-9s1-6.4 3.6-9z"/>',
    gateway: '<rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 16.5h.01M11 16.5h.01M8 13l-2-6M16 13l2-6M9.5 6.5a4 4 0 0 1 5 0"/>',
    switch: '<rect x="2.5" y="6" width="19" height="12" rx="2"/><path d="M6 11h2M10 11h2M14 11h2M6 14.5h12"/>',
    ap: '<path d="M5 10.5a10 10 0 0 1 14 0M8 13.5a5.5 5.5 0 0 1 8 0"/><circle cx="12" cy="17" r="1.3"/>',
    other: '<circle cx="12" cy="12" r="7"/>',
  };
  const short = b => !b ? '0' : b >= 1e9 ? (b / 1e9).toFixed(1) + 'G' : b >= 1e6 ? (b / 1e6).toFixed(1) + 'M' : b >= 1e3 ? Math.round(b / 1e3) + 'k' : Math.round(b) + '';
  const KIND = { internet: ['NET', 'อินเทอร์เน็ต'], gateway: ['GW', 'Gateway / Router'], switch: ['SW', 'สวิตช์'], ap: ['AP', 'Access Point'], other: ['•', 'อุปกรณ์'] };
  const ORDER = { internet: 0, gateway: 1, switch: 2, other: 3, ap: 4 };
  let data = null, busy = false, statusBase = '';

  const fmt = b => !b ? '0' : b >= 1e9 ? (b / 1e9).toFixed(2) + ' Gb/s' : b >= 1e6 ? (b / 1e6).toFixed(1) + ' Mb/s' : b >= 1e3 ? Math.round(b / 1e3) + ' kb/s' : Math.round(b) + ' b/s';
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const el = (tag, attrs = {}, parent) => { const e = document.createElementNS(NS, tag); for (const k in attrs) e.setAttribute(k, attrs[k]); parent && parent.appendChild(e); return e; };
  const cut = (s, n) => (s = String(s || '')).length > n ? s.slice(0, n - 1) + '…' : s;
  const util = l => l && l.speed ? Math.max(l.rx_bps, l.tx_bps) / (l.speed * 1e6) : 0;
  // ภาระ AP = ผู้ใช้ปัจจุบัน / ผู้ใช้ที่แนะนำของรุ่น: < 60% ปกติ · 60–90% ค่อนข้างแน่น · ≥ 90% เต็ม/เกิน
  const loadLevel = n => !n.cap ? '' : (n.clients || 0) / n.cap >= .9 ? 'high' : (n.clients || 0) / n.cap >= .6 ? 'mid' : 'low';

  // ดึงทีละอุปกรณ์: แสดงผังจาก cache ทันที แล้วไล่ดึงใหม่ทีละตัว วาดใหม่ทุกครั้งที่ได้ข้อมูล
  // ตัวที่ดึงไม่ได้ใช้ข้อมูลเดิมแล้วข้ามไป — เตือนเมื่อพลาดติดกันตั้งแต่ WARN_AFTER รอบ (นับฝั่งเซิร์ฟเวอร์)
  const tm = t => new Date(t * 1000).toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  function show(r, final) {
    data = r;
    if (r.sites.length) { render(); return; }
    if (!final) return;   // ยังไม่มีข้อมูลเลย → คง skeleton ไว้จนกว่าจะได้ตัวแรก
    const bad = r.sources.filter(s => s.fails);
    document.querySelector('[data-topo-tabslot]').replaceChildren();
    root.innerHTML = bad.length
      ? '<div class="card errtext">ดึงข้อมูลผังเครือข่ายไม่ได้: ' + esc(bad.map(s => s.label + ' — ' + s.error).join(' · ')) + '</div>'
      : '<div class="card muted">ยังไม่มีอุปกรณ์ที่ให้ข้อมูล topology ได้ (รองรับ UniFi, Omada, MikroTik, pfSense) — เพิ่มที่แท็บ อุปกรณ์เครือข่าย</div>';
  }
  function summarize(r) {
    const warn = r.errors.length, stale = r.sources.filter(s => s.fails && !r.errors.some(e => e.startsWith(s.label + ':')));
    const names = l => l.slice(0, 2).map(s => s.label.replace(/^(UniFi|Omada|MikroTik|pfSense) /, '')).join(', ') + (l.length > 2 ? ` +${l.length - 2}` : '');
    statusBase = (r.at ? 'อัปเดต ' + tm(r.at) : 'ยังไม่มีข้อมูล') + (warn ? ' · ⚠ ดึงไม่ได้ ' + warn + ' เครื่อง' : '') + (stale.length ? ' · ใช้ข้อมูลเดิม: ' + names(stale) : '');
    status.title = r.sources.filter(s => s.fails).map(s => `${s.label}: ${s.error} (พลาดติดกัน ${s.fails} รอบ` + (s.at ? ` · ข้อมูลล่าสุด ${tm(s.at)})` : ')')).join('\n');
    status.className = 'small ' + (warn ? 'errtext' : 'muted');
    status.textContent = statusBase;
  }
  async function load() {
    if (busy) return; busy = true;
    let label = 'อุปกรณ์', t0 = Date.now(), step = '';
    const tick = () => { status.textContent = `กำลังดึง ${label}${step} · ${Math.round((Date.now() - t0) / 1000)} วิ`; };
    status.className = 'small muted'; tick();
    const counter = setInterval(tick, 1000);
    try {
      let r = await post('topodata', {});
      if (!r.ok) throw new Error(r.message || 'ผิดพลาด');
      show(r, false);
      // site ที่กำลังเปิดดูอยู่ดึงก่อน แล้วตามด้วยตัวที่ยังไม่มีข้อมูลเลย
      const sel = sessionStorage.getItem('topoSite');
      const list = [...r.sources].sort((a, b) => ((b.site === sel) - (a.site === sel)) || ((!b.at) - (!a.at)));
      for (let i = 0; i < list.length; i++) {
        label = list[i].label; step = ` (${i + 1}/${list.length})`; t0 = Date.now(); tick();
        try { const x = await post('topodata', { src: list[i].id }); if (x.ok) { r = x; show(r, false); } }
        catch (_) { /* เครือข่ายสะดุด — ข้ามไปตัวถัดไป ใช้ข้อมูลเดิม */ }
      }
      show(r, true);
      summarize(r);
    } catch (e) {
      statusBase = '✖ ' + e.message; status.textContent = statusBase; status.className = 'small errtext';   // ลองใหม่เองตามรอบถัดไป
      if (!data) {   // รอบแรกล้ม → เอา skeleton ออก แสดงข้อความแทน
        root.innerHTML = '<div class="card errtext">ดึงข้อมูลผังเครือข่ายไม่ได้: ' + esc(e.message) + ' — กด โหลดใหม่ เพื่อลองอีกครั้ง</div>';
        document.querySelector('[data-topo-tabslot]').replaceChildren();
      }
    }
    clearInterval(counter);
    busy = false;
  }

  // วาดผังแบบไม่กระพริบ: สร้างใหม่เฉพาะ site ที่ข้อมูลหรือตัวเลือกเปลี่ยน และแก้ใน element เดิม
  // (ไม่ย้าย/แทนกล่อง site เดิม — กล่องที่เต็มจออยู่จะไม่หลุดจาก fullscreen, ตำแหน่งเลื่อน/ซูม/tooltip คงเดิม)
  const optSig = () => [optAps.checked, optOff.checked, optAnim.checked].join();
  function render() {
    // ล้างสิ่งที่ไม่ใช่กล่อง site (skeleton, ข้อความ error) และกล่องของ site ที่หายไป
    const keys = new Set(data.sites.map(s => s.key));
    [...root.children].forEach(c => { if (!c.dataset.site || !keys.has(c.dataset.site)) c.remove(); });
    let sel = sessionStorage.getItem('topoSite');
    if (!keys.has(sel)) sel = data.sites[0].key;

    // แท็บ: สร้างใหม่เมื่อรายชื่อ site เปลี่ยน ไม่งั้นแก้แค่ตัวเลข
    const tabSig = data.sites.map(s => s.key + '\u0001' + s.name).join('\u0002');
    const slot = document.querySelector('[data-topo-tabslot]');
    const count = s => { const devs = s.nodes.filter(n => n.kind !== 'internet'), on = devs.filter(n => n.online).length; return [`${on}/${devs.length}`, on < devs.length ? (on ? 'warn' : 'bad') : 'ok']; };
    let newTabs = false;
    if (slot._sig !== tabSig) {
      const tabs = document.createElement('div');
      tabs.className = 'subtabs topo-tabs'; tabs.setAttribute('role', 'tablist'); tabs.setAttribute('aria-label', 'site');
      for (const s of data.sites) {
        const b = document.createElement('a');
        b.href = '#'; b.setAttribute('role', 'tab'); b.dataset.topoTab = s.key;
        b.innerHTML = `${esc(s.name)} <span class="tabcount"></span>`;
        tabs.appendChild(b);
      }
      slot.replaceChildren(tabs); slot._sig = tabSig; newTabs = true;
    }
    for (const s of data.sites) {
      const c = slot.querySelector(`[data-topo-tab="${CSS.escape(s.key)}"] .tabcount`), [txt, cls] = count(s);
      if (c) { c.textContent = txt; c.className = 'tabcount ' + cls; }
    }

    // กล่อง site
    let prev = null;
    for (const s of data.sites) {
      const sig = JSON.stringify(s) + optSig();
      let card = root.querySelector(`:scope > [data-site="${CSS.escape(s.key)}"]`);
      if (!card) {
        card = siteCard(s); card._sig = sig; card.hidden = s.key !== sel;
        root.insertBefore(card, prev ? prev.nextSibling : root.firstChild);
      } else if (card._sig !== sig) {
        patchCard(card, siteCard(s)); card._sig = sig;
      }
      prev = card;
    }
    if (newTabs) selectSite(sel);
  }

  /** ย้ายเนื้อหาจากกล่องที่สร้างใหม่เข้ากล่องเดิม — ผืนผัง (.topo-canvas) ใช้ element เดิม สลับแค่ SVG */
  function patchCard(card, fresh) {
    const ow = card.querySelector('.topo-canvas'), fw = fresh.querySelector('.topo-canvas');
    const sl = ow.scrollLeft, st = ow.scrollTop;
    const open = [...card.querySelectorAll('details')].map(d => d.open);
    const inTip = tip.parentNode === card;
    [...card.childNodes].forEach(n => { if (n !== ow && !n.contains?.(ow) && n !== tip) n.remove(); });
    // วางส่วนอื่นของกล่องใหม่ไว้รอบผืนผังเดิม ตามลำดับเดิม
    const kids = [...fresh.childNodes], at = kids.findIndex(n => n === fw || n.contains?.(fw));
    if (at < 0 || ow.parentNode !== card || fw.parentNode !== fresh) { card.replaceChildren(...fresh.childNodes); if (inTip) card.appendChild(tip); return; }
    kids.slice(0, at).forEach(n => card.insertBefore(n, ow));
    kids.slice(at + 1).forEach(n => card.insertBefore(n, inTip ? tip : null));
    ow.replaceChildren(...fw.childNodes);
    ow._site = fw._site; ow._site.z = zoomOf.get(fw._site.key) || 1;
    ow.scrollLeft = sl; ow.scrollTop = st;
    card.querySelectorAll('details').forEach((d, i) => { if (open[i] !== undefined) d.open = open[i]; });
    if (card.classList.contains('topo-max')) { const b = card.querySelector('[data-topo-fs]'); if (b) b.textContent = 'ออกจากเต็มจอ'; }
  }

  // ---------- ย่อ/ขยาย และเต็มจอ (ขนาด zoom จำไว้ต่อ site แม้โหลดข้อมูลใหม่)
  const zoomOf = new Map(), ZMIN = .2, ZMAX = 3;
  function setZoom(wrap, z, keepCenter = true) {
    const st = wrap._site, svg = wrap.querySelector('svg');
    if (!st || !svg) return;
    z = Math.min(ZMAX, Math.max(ZMIN, Math.round(z * 100) / 100));
    const cx = (wrap.scrollLeft + wrap.clientWidth / 2) / (st.W * (st.z || 1)), cy = (wrap.scrollTop + wrap.clientHeight / 2) / (st.H * (st.z || 1));
    svg.setAttribute('width', Math.round(st.W * z)); svg.setAttribute('height', Math.round(st.H * z));
    st.z = z; zoomOf.set(st.key, z);
    const v = wrap.closest('.topo-site').querySelector('.zoomval'); if (v) v.textContent = Math.round(z * 100) + '%';
    if (keepCenter) { wrap.scrollLeft = cx * st.W * z - wrap.clientWidth / 2; wrap.scrollTop = cy * st.H * z - wrap.clientHeight / 2; }
  }
  const fit = wrap => setZoom(wrap, Math.min(1, (wrap.clientWidth - 4) / wrap._site.W, (wrap.clientHeight - 4) / wrap._site.H), false);
  root.addEventListener('click', e => {
    const b = e.target.closest('[data-zoom], [data-topo-fs]');
    if (!b) return;
    const card = b.closest('.topo-site'), wrap = card.querySelector('.topo-canvas'), z = wrap._site.z || 1;
    if (b.dataset.topoFs !== undefined) { toggleMax(card, !card.classList.contains('topo-max')); return; }
    ({ in: () => setZoom(wrap, z * 1.25), out: () => setZoom(wrap, z / 1.25), reset: () => setZoom(wrap, 1), fit: () => fit(wrap) })[b.dataset.zoom]();
  });
  // ลากเพื่อเลื่อนผัง (คลิกซ้ายค้างแล้วลาก) — ขยับไม่ถึง 4px ถือเป็นการคลิกปกติ
  let drag = null;
  root.addEventListener('pointerdown', e => {
    const wrap = e.target.closest('.topo-canvas');
    if (!wrap || e.button !== 0 || e.pointerType === 'touch') return;
    drag = { wrap, x: e.clientX, y: e.clientY, sl: wrap.scrollLeft, st: wrap.scrollTop, moved: false, id: e.pointerId };
  });
  window.addEventListener('pointermove', e => {
    if (!drag || e.pointerId !== drag.id) return;
    const dx = e.clientX - drag.x, dy = e.clientY - drag.y;
    if (!drag.moved && Math.hypot(dx, dy) < 4) return;
    if (!drag.moved) { drag.moved = true; drag.wrap.classList.add('dragging'); drag.wrap.setPointerCapture?.(e.pointerId); tip.hidden = true; }
    drag.wrap.scrollLeft = drag.sl - dx; drag.wrap.scrollTop = drag.st - dy;
    e.preventDefault();
  });
  const endDrag = () => { if (drag) { drag.wrap.classList.remove('dragging'); drag = null; } };
  window.addEventListener('pointerup', endDrag);
  window.addEventListener('pointercancel', endDrag);

  root.addEventListener('wheel', e => {
    const wrap = e.target.closest('.topo-canvas');
    if (!wrap || !(e.ctrlKey || e.metaKey)) return;
    e.preventDefault();
    setZoom(wrap, (wrap._site.z || 1) * (e.deltaY < 0 ? 1.12 : 1 / 1.12));
  }, { passive: false });
  // เต็มจอ: ขยายเต็มหน้าต่างด้วย CSS เสมอ + ขอ fullscreen จริงจากเบราว์เซอร์ (ถ้าเบราว์เซอร์ไม่อนุญาตก็ยังเต็มหน้าต่าง)
  function toggleMax(card, on) {
    card.classList.toggle('topo-max', on);
    document.body.classList.toggle('topo-maxed', on);
    card.querySelector('[data-topo-fs]').textContent = on ? 'ออกจากเต็มจอ' : 'เต็มจอ';
    tip.hidden = true;
    if (on) { card.requestFullscreen?.().catch(() => {}); }
    else if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    (on ? card : document.body).appendChild(tip);   // tooltip ต้องอยู่ใน element ที่เต็มจอจึงจะมองเห็น
    setTimeout(() => fit(card.querySelector('.topo-canvas')), 80);
  }
  document.addEventListener('fullscreenchange', () => {
    const c = root.querySelector('.topo-max');
    if (c && !document.fullscreenElement) toggleMax(c, false);   // กด Esc ออกจาก fullscreen ของเบราว์เซอร์
  });
  document.addEventListener('keydown', e => {
    const c = root.querySelector('.topo-max');
    if (e.key === 'Escape' && c && !document.fullscreenElement) toggleMax(c, false);
  });

  function selectSite(key) {
    sessionStorage.setItem('topoSite', key);
    document.querySelectorAll('[data-topo-tab]').forEach(t => { const on = t.dataset.topoTab === key; t.classList.toggle('on', on); t.setAttribute('aria-selected', on); });
    root.querySelectorAll('[data-site]').forEach(c => { c.hidden = c.dataset.site !== key; });
    tip.hidden = true;
  }
  document.addEventListener('click', e => {
    const t = e.target.closest('[data-topo-tab]');
    if (t) { e.preventDefault(); selectSite(t.dataset.topoTab); }
  });

  // พิมพ์: site ที่เลือก หรือทุก site (CSS @media print จัดหน้าแนวนอนและย่อผังให้พอดีหน้า)
  document.querySelectorAll('[data-topo-print]').forEach(b => b.addEventListener('click', e => {
    e.preventDefault(); b.closest('details')?.removeAttribute('open');
    if (!data) return;
    const all = b.dataset.topoPrint === 'all';
    document.body.classList.toggle('topo-print-all', all);
    root.querySelectorAll('details').forEach(d => { d.open = true; });
    const txt = ' · ข้อมูลเมื่อ ' + new Date(data.at * 1000).toLocaleString('th-TH') + ' · พิมพ์เมื่อ ' + new Date().toLocaleString('th-TH');
    document.querySelectorAll('[data-topo-printstamp]').forEach(e => { e.textContent = txt; });
    window.print();
  }));
  window.addEventListener('afterprint', () => document.body.classList.remove('topo-print-all'));

  function siteCard(site) {
    const all = site.nodes, byId = new Map(all.map(n => [n.id, n]));
    all.forEach(n => delete n._cycle);
    const devs = all.filter(n => n.kind !== 'internet');
    const online = devs.filter(n => n.online).length, clients = devs.reduce((a, n) => a + (n.clients || 0), 0);
    const gws = all.filter(n => n.kind === 'gateway');
    const hosts = gws.reduce((a, n) => a + (n.hosts || 0), 0);
    const wanRx = gws.reduce((a, n) => a + (n.link?.rx_bps || 0), 0), wanTx = gws.reduce((a, n) => a + (n.link?.tx_bps || 0), 0);

    // กรองตามตัวเลือก (AP ที่ซ่อนจะนับรวมเป็นสรุปบนอุปกรณ์แม่)
    const hidden = new Set(all.filter(n => (!optAps.checked && n.kind === 'ap') || (!optOff.checked && !n.online && n.kind !== 'internet')).map(n => n.id));
    const kids = new Map(), apSum = new Map();
    for (const n of all) {
      if (hidden.has(n.id)) {
        if (n.kind === 'ap' && n.parent) { const a = apSum.get(n.parent) || { n: 0, on: 0, c: 0 }; a.n++; a.on += n.online ? 1 : 0; a.c += n.clients || 0; apSum.set(n.parent, a); }
        continue;
      }
      const p = n.parent && byId.has(n.parent) && !hidden.has(n.parent) ? n.parent : null;
      if (!kids.has(p)) kids.set(p, []);
      kids.get(p).push(n);
    }
    const sortK = a => a.sort((x, y) => (ORDER[x.kind] - ORDER[y.kind]) || x.name.localeCompare(y.name, 'th', { numeric: true }));
    // จัดวาง: ใบไม้เรียงลงทีละแถว, ตัวแม่อยู่กึ่งกลางลูก
    const pos = new Map(); let row = 0, maxD = 0;
    const place = (n, d) => {
      if (pos.has(n.id)) return;   // กันวนซ้ำ (ข้อมูล uplink ของเครื่องที่ออฟไลน์อาจชี้กันเป็นวง)
      pos.set(n.id, { x: d, y: row });
      maxD = Math.max(maxD, d);
      const ch = sortK((kids.get(n.id) || []).filter(c => !pos.has(c.id)));
      if (!ch.length) { pos.set(n.id, { x: d, y: row++ }); return; }
      // ลูกที่มีลูกต่อวางตามปกติ; ลูกปลายทาง (เช่น AP) ถ้ามีหลายตัวให้กระจายเป็นตารางหลายคอลัมน์ ผังจะไม่ยาวลงเป็นแถวเดียว
      const inner = ch.filter(c => (kids.get(c.id) || []).some(k => !pos.has(k.id))), leaves = ch.filter(c => !inner.includes(c));
      inner.forEach(c => place(c, d + 1));
      if (leaves.length > 6) {
        const cols = Math.min(4, Math.ceil(Math.sqrt(leaves.length / 2.5))), rows = Math.ceil(leaves.length / cols);
        if (cols > 1) row += .5;   // เว้นช่องเหนือตารางไว้ให้เส้นแยกไปแต่ละคอลัมน์
        const top = row;
        leaves.forEach((c, i) => { const col = Math.floor(i / rows); pos.set(c.id, { x: d + 1 + col, y: top + i % rows, grid: col, top }); maxD = Math.max(maxD, d + 1 + col); });
        row += rows;
      } else leaves.forEach(c => place(c, d + 1));
      const ys = ch.map(c => pos.get(c.id).y);
      pos.set(n.id, { x: d, y: (Math.min(...ys) + Math.max(...ys)) / 2 });
    };
    sortK(kids.get(null) || []).forEach(n => { place(n, 0); row += .5; });
    // เครื่องที่ไม่มีทางไปถึง root (uplink วนกันเป็นวง) → วางเป็น root ของตัวเอง
    const vis = all.filter(n => !hidden.has(n.id));
    for (let n; (n = sortK(vis.filter(v => !pos.has(v.id)))[0]);) { n._cycle = true; place(n, 0); row += .5; }

    const card = document.createElement('section');
    card.className = 'card topo-site'; card.dataset.site = site.key;
    const top = [...devs].filter(n => n.link && !hidden.has(n.id)).filter(n => n.online && n.link.rx_bps + n.link.tx_bps > 0).sort((a, b) => (b.link.rx_bps + b.link.tx_bps) - (a.link.rx_bps + a.link.tx_bps)).slice(0, 8);
    card.innerHTML = `
      <div class="topo-printhead print-only"><h2>ผังเครือข่าย · ${esc(site.name)}</h2><p class="small muted">${esc(site.source)}<span data-topo-printstamp></span></p></div>
      <div class="topo-head">
        <b class="topo-fsname">${esc(site.name)}</b>
        <div class="topo-kpis" title="${esc(site.source)}">
          <span><b>${online}/${devs.length}</b> ออนไลน์</span>
          <span><b>${clients}</b> ผู้ใช้</span>
          ${hosts ? `<span title="เครื่องที่ router เห็นในตาราง ARP (ต่อสาย + ไร้สาย)"><b>${hosts}</b> เครื่องในเครือข่าย</span>` : ''}
          ${gws.length ? `<span title="ขาอินเทอร์เน็ต (WAN)"><b>↓ ${fmt(wanRx)}</b> <b>↑ ${fmt(wanTx)}</b> อินเทอร์เน็ต</span>` : ''}
          ${devs.length - online ? `<span><b class="errtext">${devs.length - online}</b> ออฟไลน์</span>` : ''}
          ${site.notes.map(t => `<span class="topo-note" title="${esc(t)}">ⓘ มีลิงก์อนุมาน</span>`).join('')}
        </div>
        <div class="topo-tools" role="toolbar" aria-label="ย่อ/ขยายผัง">
          <button type="button" class="iconbtn" data-zoom="out" title="ย่อ (Ctrl + เลื่อนล้อเมาส์)" aria-label="ย่อ">−</button>
          <button type="button" class="zoomval" data-zoom="reset" title="ขนาดจริง 100%">100%</button>
          <button type="button" class="iconbtn" data-zoom="in" title="ขยาย (Ctrl + เลื่อนล้อเมาส์)" aria-label="ขยาย">+</button>
          <button type="button" class="btn sm sec" data-zoom="fit" title="ย่อให้เห็นทั้งผัง">พอดีจอ</button>
          <button type="button" class="btn sm sec" data-topo-fs title="แสดงผังเต็มหน้าจอ (Esc เพื่อออก)">เต็มจอ</button>
        </div>
      </div>
      ${devs.length && !online ? '<div class="topo-alert small">อุปกรณ์ทุกตัวใน site นี้ออฟไลน์ — controller ติดต่อ site นี้ไม่ได้ · ผังเป็นข้อมูลล่าสุดที่ controller จำไว้</div>' : ''}
      <div class="topo-canvas"></div>
      ${top.length ? `<details class="chart-table" open><summary>ลิงก์ที่มีการจราจรสูงสุด</summary><div class="tablewrap"><table><thead><tr><th>อุปกรณ์</th><th>ต่อกับ</th><th class="num">↓ รับ</th><th class="num">↑ ส่ง</th><th class="num">ลิงก์</th><th class="num">ใช้</th></tr></thead><tbody>
        ${top.map(n => { const p = byId.get(n.parent), u = util(n.link); return `<tr><td>${esc(n.name)}</td><td class="muted">${esc(p ? p.name : '-')}${n.link.port > 0 ? ' · พอร์ต ' + n.link.port : ''}${n.link.inferred ? ' (อนุมาน)' : ''}</td><td class="num">${fmt(n.link.rx_bps)}</td><td class="num">${fmt(n.link.tx_bps)}</td><td class="num">${n.link.speed ? n.link.speed + ' Mb/s' : '-'}</td><td class="num">${n.link.speed ? (u * 100).toFixed(u < .01 ? 2 : 0) + '%' : '-'}</td></tr>`; }).join('')}
      </tbody></table></div></details>` : ''}`;

    const W = (maxD + 1) * COLW + 20, H = Math.max(1, row) * ROWH + 20;
    const svg = el('svg', { width: W, height: H, viewBox: `0 0 ${W} ${H}`, preserveAspectRatio: 'xMinYMin meet', role: 'img', 'aria-label': 'ผังเครือข่าย ' + site.name });
    const X = p => 10 + p.x * COLW, Y = p => 10 + p.y * ROWH;
    const gl = el('g', {}, svg), gn = el('g', {}, svg), gt = el('g', {}, svg);
    const maxBps = Math.max(1, ...[...pos.keys()].map(id => byId.get(id).link).filter(Boolean).map(l => l.rx_bps + l.tx_bps));

    for (const [id, p] of pos) {
      const n = byId.get(id), pp = !n._cycle && n.parent && pos.get(n.parent);
      if (!pp || pp.x >= p.x) continue;
      const l = n.link || {}, bps = (l.rx_bps || 0) + (l.tx_bps || 0), u = util(l);
      const x1 = X(pp) + BW, y1 = Y(pp) + BH / 2, x2 = X(p), y2 = Y(p) + BH / 2, mx = (x1 + x2) / 2;
      const w = n.online && bps ? 1.5 + 4.5 * Math.min(1, Math.log10(1 + bps / 1e5) / Math.log10(1 + maxBps / 1e5)) : 1.25;
      // สีตามสัดส่วนการใช้ความเร็วลิงก์ (ไม่รู้ความเร็วลิงก์ = ระดับต่ำ)
      const col = !n.online || !bps ? 'var(--rule2)' : u > .8 ? 'var(--flow-4)' : u > .5 ? 'var(--flow-3)' : u > .1 ? 'var(--flow-2)' : 'var(--flow-1)';
      // ลูกในคอลัมน์ถัดไปของตาราง: เส้นหลักวิ่งในช่องว่างเหนือตาราง แล้วลงตามช่องระหว่างคอลัมน์ (ชิดขอบขวาของกล่องคอลัมน์ก่อนหน้า) ไม่ผ่านใต้กล่องใด ๆ
      const xa = X(pp) + COLW - (COLW - BW) / 2, yt = (Y({ y: p.top - 1.5 }) + BH + Y({ y: p.top })) / 2, xl = x2 - (COLW - BW) + 7, r = 6;
      const ma = (x1 + xa) / 2, d = p.grid ? `M${x1},${y1} C${ma},${y1} ${ma},${yt} ${xa},${yt} L${xl - r},${yt} Q${xl},${yt} ${xl},${yt + r} L${xl},${y2 - r} Q${xl},${y2} ${xl + r},${y2} L${x2},${y2}`
        : `M${x1},${y1} C${mx},${y1} ${mx},${y2} ${x2},${y2}`;
      const path = el('path', { d, fill: 'none', stroke: col, 'stroke-width': w.toFixed(2), 'stroke-linecap': 'round', class: 'topo-link' }, gl);
      if (l.wireless) path.setAttribute('stroke-dasharray', '2 5');
      else if (l.inferred || !n.online) path.setAttribute('stroke-dasharray', '7 5');
      // ภาพเคลื่อนไหว: จุดวิ่งตามสาย — ยิ่งปริมาณมากยิ่งเร็ว, ทิศตามทางที่ข้อมูลไหลมากกว่า (ลง = ไปทางอุปกรณ์ลูก)
      if (n.online && bps > 0 && optAnim.checked) {
        const k = Math.min(1, Math.log10(1 + bps / 1e4) / Math.log10(1 + Math.max(maxBps, 1e6) / 1e4));
        const f = el('path', { d: path.getAttribute('d'), fill: 'none', class: 'topo-flow' + ((l.tx_bps || 0) > (l.rx_bps || 0) ? ' up' : ''),
          'stroke-width': Math.max(1.5, w - .5).toFixed(2), style: `animation-duration:${(3.2 - 2.6 * k).toFixed(2)}s` }, gl);
        f.setAttribute('stroke-dasharray', '1.5 10.5');   // คาบ 12 → offset -48 วนต่อเนื่องไม่กระตุก
      }
      el('path', { d: path.getAttribute('d'), fill: 'none', stroke: 'transparent', 'stroke-width': 12, 'data-tip': id, 'data-tip-link': 1 }, gl);
      if (n.online && bps >= 1e6) {
        const t = el('text', { x: x2 - 8, y: y2 - 6, 'text-anchor': 'end', class: 'topo-rate' }, gt);
        t.textContent = '↓' + short(l.rx_bps) + ' ↑' + short(l.tx_bps);   // ย่อ (หน่วย b/s) ให้พอดีช่องระหว่างคอลัมน์
      }
    }
    for (const [id, p] of pos) {
      const n = byId.get(id), ld = n.online ? loadLevel(n) : '';
      const g = el('g', { transform: `translate(${X(p)},${Y(p)})`, class: 'topo-node' + (n.online ? '' : ' off') + (n.stale ? ' stale' : '') + ' k-' + n.kind + (ld ? ' load-' + ld : ''), 'data-tip': id, tabindex: 0 }, gn);
      el('rect', { width: BW, height: BH, rx: 8, class: 'nb' }, g);
      el('rect', { x: 0, y: 0, width: 4, height: BH, rx: 2, class: 'ns' }, g);
      el('rect', { x: 10, y: 7, width: 46, height: 20, rx: 6, class: 'nk' }, g);
      const ic = el('svg', { x: 14, y: 10, width: 14, height: 14, viewBox: '0 0 24 24', fill: 'none', 'stroke-width': 2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', class: 'nki' }, g);
      ic.innerHTML = ICON[n.kind] || ICON.other;
      const k = el('text', { x: 41, y: 21, 'text-anchor': 'middle', class: 'nkt' }, g); k.textContent = (KIND[n.kind] || KIND.other)[0];
      const t1 = el('text', { x: 64, y: 15, class: 'nt' }, g); t1.textContent = cut(n.name, 22);
      const a = apSum.get(id);
      const sub = n.kind === 'internet' ? 'ผู้ให้บริการ (ISP)'
        : !n.online ? 'ออฟไลน์'
        : n.kind === 'gateway' && n.hosts ? `${n.hosts} เครื่องในเครือข่าย` + (n.model ? ' · ' + n.model : '')
        : [n.cap ? `${n.clients || 0}/${n.cap} ผู้ใช้ (${Math.round((n.clients || 0) / n.cap * 100)}%)` : n.clients ? n.clients + ' ผู้ใช้' : '', a ? `AP ${a.on}/${a.n}` + (a.c ? ` · ${a.c} ผู้ใช้` : '') : '', !n.clients && !a ? n.model : ''].filter(Boolean).join(' · ');
      const t2 = el('text', { x: 64, y: 28, class: 'ns2' }, g); t2.textContent = cut(sub, 27);
    }
    const wrap = card.querySelector('.topo-canvas');
    wrap.appendChild(svg);
    wrap._site = { byId, W, H, key: site.key };
    setZoom(wrap, zoomOf.get(site.key) || 1, false);
    return card;
  }

  function tipHtml(n, byId, link) {
    const L = n.link, p = byId.get(n.parent);
    const rows = [];
    if (!link) {
      rows.push(['ชนิด', (KIND[n.kind] || KIND.other)[1] + (n.source ? ' · ' + n.source : '')]);
      if (n.model) rows.push(['รุ่น', n.model]);
      if (n.ip) rows.push(['IP', n.ip]);
      rows.push(['สถานะ', n.online ? 'ออนไลน์' : 'ออฟไลน์']);
      if (n.cap) rows.push(['ผู้ใช้ที่ต่อ', `${n.clients || 0} จากที่แนะนำ ${n.cap} (${Math.round((n.clients || 0) / n.cap * 100)}%)`]);
      else if (n.clients) rows.push(['ผู้ใช้ที่ต่อ', n.clients]);
      if (n.hosts) rows.push(['เครื่องในเครือข่าย', n.hosts + ' (จากตาราง ARP · ต่อสาย + ไร้สาย)']);
      for (const k in n.info || {}) rows.push([k, n.info[k]]);
      if (n.stale) rows.push(['⚠ ข้อมูลเดิม', (n.stale.at ? 'เมื่อ ' + new Date(n.stale.at * 1000).toLocaleTimeString('th-TH') + ' · ' : '') + `ดึงใหม่ไม่ได้ ${n.stale.fails} รอบ: ${n.stale.error}`]);
    }
    if (L && p) {
      rows.push(['ต่อกับ', p.name + (L.port > 0 ? ' · พอร์ต ' + L.port : '') + (L.wireless ? ' (ไร้สาย)' : '') + (L.inferred ? ' (อนุมาน)' : '')]);
      if (L.label) rows.push(['ขาออก', L.label]);
      rows.push(['↓ รับ / ↑ ส่ง', fmt(L.rx_bps) + ' / ' + fmt(L.tx_bps)]);
      if (L.speed) rows.push(['ความเร็วลิงก์', L.speed + ' Mb/s · ใช้ ' + (util(L) * 100).toFixed(1) + '%']);
    }
    let html = `<b>${esc(n.name)}</b><table>${rows.map(r => `<tr><th>${esc(r[0])}</th><td>${esc(r[1])}</td></tr>`).join('')}</table>`;
    if (!link && n.client_list && n.client_list.length) {
      // client WiFi เรียงจากสัญญาณแย่สุด (หาเครื่องที่ต่อไกล/สัญญาณอ่อน)
      const cl = [...n.client_list].sort((a, b) => (a.signal ?? 0) - (b.signal ?? 0)), max = 15;
      const sig = s => s == null ? '-' : `<span class="${s < -75 ? 'errtext' : ''}">${s} dBm</span>`;
      html += `<div class="small muted" style="margin-top:6px">ผู้ใช้ที่ต่อ (${cl.length}) · สัญญาณ</div><table>${cl.slice(0, max).map(c =>
        `<tr><th>${esc(c.name)}</th><td>${sig(c.signal)} · ${esc(c.band)}${c.ssid ? ' · ' + esc(c.ssid) : ''}</td></tr>`).join('')}</table>`
        + (cl.length > max ? `<div class="small muted">และอีก ${cl.length - max} เครื่อง</div>` : '');
    }
    if (!link && n.ifaces && n.ifaces.some(i => i.rx_bps + i.tx_bps > 0)) {
      const top = n.ifaces.filter(i => i.rx_bps + i.tx_bps > 0).sort((a, b) => (b.rx_bps + b.tx_bps) - (a.rx_bps + a.tx_bps)).slice(0, 8);
      html += `<div class="small muted" style="margin-top:6px">interface (↓ รับ / ↑ ส่ง)</div><table>${top.map(i => `<tr><th>${esc(i.name)}</th><td>${fmt(i.rx_bps)} / ${fmt(i.tx_bps)}</td></tr>`).join('')}</table>`;
    }
    return html;
  }

  root.addEventListener('mousemove', e => {
    const t = e.target.closest('[data-tip]'), wrap = e.target.closest('.topo-canvas');
    if (!t || !wrap || drag?.moved) { tip.hidden = true; return; }
    const n = wrap._site.byId.get(t.dataset.tip);
    if (!n) { tip.hidden = true; return; }
    if (tip.dataset.for !== t.dataset.tip + (t.dataset.tipLink || '')) { tip.innerHTML = tipHtml(n, wrap._site.byId, !!t.dataset.tipLink); tip.dataset.for = t.dataset.tip + (t.dataset.tipLink || ''); }
    tip.hidden = false;
    const r = tip.getBoundingClientRect();
    tip.style.left = Math.min(innerWidth - r.width - 12, e.clientX + 14) + 'px';
    tip.style.top = Math.min(innerHeight - r.height - 12, e.clientY + 14) + 'px';
  });
  root.addEventListener('mouseleave', () => { tip.hidden = true; });

  [optAps, optOff, optAnim].forEach(o => o.addEventListener('change', () => data?.sites.length && render()));
  // ---------- อัปเดตสถานะอัตโนมัติ 3 ระดับ (จำค่าใน localStorage) — นับจากโหลดเสร็จ จึงไม่ซ้อนกันแม้ดึงข้อมูลนาน
  const RATE = { fast: 60, medium: 180, slow: 600 };
  let rate = RATE[localStorage.getItem('topoRate')] ? localStorage.getItem('topoRate') : 'medium', due = 0;
  const rateBtns = [...document.querySelectorAll('[data-topo-rate]')];
  const mmss = s => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
  function schedule() { due = Date.now() + RATE[rate] * 1000; }
  function setRate(r) {
    rate = r; localStorage.setItem('topoRate', r);
    rateBtns.forEach(b => { const on = b.dataset.topoRate === r; b.setAttribute('aria-checked', on); b.classList.toggle('on', on); });
    if (!busy) schedule();
  }
  rateBtns.forEach(b => b.addEventListener('click', () => setRate(b.dataset.topoRate)));
  // ตรวจทุกวินาที: ถึงเวลาและหน้ายังเปิดอยู่ → โหลด · แสดงเวลานับถอยหลังต่อท้ายสถานะ (หน้าซ่อนอยู่ = รอจนกลับมาดู)
  const refresh = () => load().then(schedule);
  setInterval(() => {
    if (busy || !statusBase) return;
    const left = Math.max(0, Math.round((due - Date.now()) / 1000));
    if (left === 0) { if (!document.hidden) refresh(); return; }
    status.textContent = statusBase + ' · ถัดไป ' + mmss(left);
  }, 1000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !busy && due && Date.now() >= due) refresh(); });
  document.querySelector('[data-topo-refresh]').addEventListener('click', refresh);
  setRate(rate);
  load().then(schedule);
})();
