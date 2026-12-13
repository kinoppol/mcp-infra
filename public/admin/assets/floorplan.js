'use strict';
/* ผังติดตั้ง AP: วาง AP บนแปลน ตั้งสเกล แล้วแสดงระยะห่าง (ผลวิเคราะห์คำนวณที่เซิร์ฟเวอร์ — src/Floorplan.php) */
(() => {
  const root = document.querySelector('[data-fp]');
  if (!root) return;
  const $ = s => root.querySelector(s), $$ = s => [...root.querySelectorAll(s)];
  const canEdit = root.dataset.edit === '1', NS = 'http://www.w3.org/2000/svg', W = 1000;   // หน่วยในผัง: กว้าง 1000 เสมอ
  const svg = $('[data-fp-svg]'), siteSel = $('[data-fp-site]'), planSel = $('[data-fp-plan]'), status = $('[data-fp-status]');
  let data = null, planId = 0, sel = null, zoom = 1, seq = 0;
  let mode = null;        // null | {type:'place', mac} | {type:'scale', pts:[]}
  let drag = null, skipClick = false, nudge = null;

  const store = { get: k => { try { return localStorage.getItem('fp.' + k); } catch (_) { return null; } }, set: (k, v) => { try { localStorage.setItem('fp.' + k, v); } catch (_) {} } };
  const el = (tag, attrs = {}, parent) => { const e = document.createElementNS(NS, tag); for (const k in attrs) e.setAttribute(k, attrs[k]); if (parent) parent.appendChild(e); return e; };
  const h = (tag, cls = '', text = '') => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== '') e.textContent = text; return e; };
  const fmt = m => (m >= 100 ? Math.round(m) : Math.round(m * 10) / 10) + ' ม.';

  const plan = () => data?.plans.find(p => p.id === planId);
  const ap = mac => data.aps[mac] || { name: mac, online: false, radios: {}, missing: true };
  const row = mac => data.analysis?.aps.find(r => r.mac === mac);
  const H = p => W * p.img_h / p.img_w;
  const dist = (p, a, b) => p.width_m ? Math.hypot((a.x - b.x) * p.width_m, (a.y - b.y) * p.height_m) : null;
  const chans = a => [a.radios?.['2g']?.channel ?? '–', a.radios?.['5g']?.channel ?? '–'].join(' / ');
  const level = mac => {
    if (!ap(mac).online) return 'mut';
    const t = (row(mac)?.issues || []).map(i => i.type);
    return t.includes('near') ? 'bad' : t.some(x => x !== 'far') ? 'warn' : t.includes('far') ? 'sig' : 'ok';
  };

  // ---------- ข้อมูล
  function crit() {
    const o = {};
    for (const i of $$('[data-fp-crit]')) if (i.value) o[i.dataset.fpCrit] = i.value;
    return o;
  }
  async function call(page, d, busy) {
    const my = ++seq;
    status.className = 'small muted fp-status'; status.textContent = busy;
    let r;
    try { r = await post(page, { site: siteSel.value, ...crit(), ...d }); }
    catch (e) { r = { ok: false, message: e.message }; }
    if (my !== seq) return r;   // มีคำขอใหม่กว่าแล้ว — ใช้ผลของคำขอนั้นแทน
    if (!r.ok) { status.className = 'small errtext fp-status'; status.textContent = r.message || 'ผิดพลาด'; return r; }
    data = r;
    if (Array.isArray(data.aps)) data.aps = {};
    if (r.id) planId = r.id;
    if (!plan()) planId = data.plans[0]?.id || 0;
    if (planId) store.set('plan.' + siteSel.value, planId);
    const t = r.at ? new Date(r.at * 1000).toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit' }) : '';
    if (r.apError) { status.className = 'small errtext fp-status'; status.textContent = 'ดึงข้อมูล AP ไม่ได้: ' + r.apError + (t ? ` (ใช้ข้อมูล ${t})` : ''); }
    else status.textContent = t ? 'ข้อมูล AP เวลา ' + t : '';
    render();
    return r;
  }
  function loadSite(fresh) {
    planId = +(store.get('plan.' + siteSel.value) || 0); sel = null; setMode(null);
    return call('plandata', fresh ? { fresh: 1 } : {}, 'กำลังโหลด…');
  }
  async function place(mac, x, y) {
    const old = data.placed, oldPlan = planId;
    data.placed = old.filter(p => p.mac !== mac).concat({ mac, plan_id: planId, x, y });   // ขยับให้เห็นทันที แล้วรอผลวิเคราะห์
    draw();
    const r = await call('planplace', { id: planId, mac, x: x.toFixed(6), y: y.toFixed(6) }, 'กำลังบันทึก…');
    if (!r.ok && oldPlan === planId) { data.placed = old; render(); }
  }

  // ---------- โหมด (วาง AP / ตั้งสเกล)
  function setMode(m) {
    mode = m;
    const box = $('[data-fp-hint]');
    box.hidden = !m;
    if (m) box.firstElementChild.textContent = m.type === 'place' ? `คลิกบนแปลนตรงจุดที่ติดตั้ง ${ap(m.mac).name}`
      : m.pts.length ? 'คลิกจุดที่สอง' : 'คลิกสองจุดที่รู้ระยะจริง เช่น หัว–ท้ายทางเดิน หรือความกว้างห้อง (ยิ่งไกลยิ่งแม่น)';
    svg.classList.toggle('picking', !!m);
    if (data) { list(); draw(); }
  }

  // ---------- แสดงผล
  function render() {
    const has = data.plans.length > 0;
    $('[data-fp-empty]').hidden = has; $('[data-fp-main]').hidden = !has;
    planSel.hidden = !has;
    for (const s of ['[data-fp-edit]', '[data-fp-scale]']) if ($(s)) $(s).hidden = !has;
    planSel.replaceChildren(...data.plans.map(p => {
      const o = new Option((p.building && !p.name.includes(p.building) ? p.building + ' · ' : '') + p.name + ` (${data.placed.filter(a => a.plan_id === p.id).length} AP)`, p.id);
      o.selected = p.id === planId; return o;
    }));
    if (!has) return;
    if (sel && !data.placed.some(p => p.mac === sel && p.plan_id === planId)) sel = null;
    stats(); list(); draw(); side(); table();
  }

  function stats() {
    const s = data.analysis.plans.find(p => p.plan_id === planId), macs = new Set(data.placed.filter(p => p.plan_id === planId).map(p => p.mac));
    const bad = data.analysis.problem_pairs.filter(p => macs.has(p.a_mac) || macs.has(p.b_mac)).length;
    const items = [['AP ในแปลน', s.aps], ['ขนาด', s.size_m ? s.size_m + ' ม.' : 'ยังไม่ตั้งสเกล'], ['ห่างกันเฉลี่ย', s.nearest_avg_m !== null ? fmt(s.nearest_avg_m) : '–'],
      ['ใกล้สุด – ไกลสุด', s.nearest_min_m !== null ? `${s.nearest_min_m} – ${s.nearest_max_m} ม.` : '–'], [`พื้นที่ในรัศมี ${data.analysis.criteria.radius_m} ม.`, s.coverage_pct !== null ? s.coverage_pct + '%' : '–'], ['คู่ที่ควรตรวจ', bad]];
    $('[data-fp-stats]').replaceChildren(...items.map(([k, v]) => { const d = h('div'); d.append(h('b', '', String(v)), h('span', '', k)); return d; }));
  }

  function list() {
    const on = new Map(data.placed.map(p => [p.mac, p])), q = $('[data-fp-search]').value.trim().toLowerCase();
    const all = Object.entries(data.aps).filter(([m]) => !on.has(m)).sort((a, b) => (b[1].online - a[1].online) || a[1].name.localeCompare(b[1].name, 'th', { numeric: true }));
    $('[data-fp-count]').textContent = all.length;
    const items = all.filter(([m, a]) => !q || a.name.toLowerCase().includes(q) || m.includes(q)).map(([m, a]) => {
      const b = h('button', 'fp-item' + (mode?.mac === m ? ' on' : '')); b.type = 'button'; b.disabled = !canEdit;
      b.append(h('span', 'dot ' + (a.online ? 'ok' : 'mut')), h('span', 'nm', a.name), h('span', 'small muted', a.online ? chans(a) : 'ออฟไลน์'));
      b.onclick = () => { sel = null; setMode(mode?.mac === m ? null : { type: 'place', mac: m }); side(); if (mode) $('[data-fp-scroll]').scrollIntoView({ block: 'nearest' }); };
      return b;
    });
    $('[data-fp-list]').replaceChildren(...(items.length ? items : [h('p', 'small muted', all.length ? 'ไม่พบ AP ที่ค้นหา' : Object.keys(data.aps).length ? 'วางครบทุกตัวแล้ว' : 'ไม่มีข้อมูล AP')]));
  }

  function side() {
    const box = $('[data-fp-sel]'), me = data.placed.find(p => p.mac === sel && p.plan_id === planId), p = plan();
    box.hidden = !me;
    if (!me) return;
    const a = ap(sel), r = row(sel), near = neighbors(me).slice(0, 5), mac = sel;
    const close = h('button', 'iconbtn fp-x', '×'); close.type = 'button'; close.setAttribute('aria-label', 'ปิด'); close.onclick = () => { sel = null; draw(); side(); };
    box.replaceChildren(h('b', '', a.name), close, h('p', 'small muted', a.missing ? 'ไม่พบ AP นี้ใน controller แล้ว' : `${a.model ? a.model + ' · ' : ''}ช่อง ${chans(a)} · ${a.online ? a.clients + ' ผู้ใช้' : 'ออฟไลน์'}`));
    if (!p.width_m) box.append(h('p', 'small errtext', 'ยังไม่ได้ตั้งสเกล จึงยังบอกระยะไม่ได้'));
    else if (near.length) {
      const t = h('ul', 'fp-near');
      for (const n of near) { const li = h('li'); li.append(h('span', 'nm', ap(n.mac).name), h('b', '', fmt(n.d))); t.append(li); }
      box.append(h('p', 'small muted', 'AP ที่ใกล้ที่สุดในแปลน'), t);
    } else box.append(h('p', 'small muted', 'ยังไม่มี AP อื่นในแปลนนี้'));
    for (const i of r?.issues || []) box.append(h('p', 'fp-issue ' + i.type, i.text));
    if (canEdit) {
      const b = h('button', 'btn sm sec', 'เอาออกจากผัง'); b.type = 'button';
      b.onclick = () => { sel = null; call('planplace', { id: planId, mac, remove: 1 }, 'กำลังบันทึก…'); };
      box.append(h('p', 'small muted', 'ลากเพื่อย้าย หรือใช้ปุ่มลูกศรขยับทีละนิด'), b);
    }
  }
  const neighbors = me => data.placed.filter(o => o.plan_id === me.plan_id && o.mac !== me.mac).map(o => ({ ...o, d: dist(plan(), me, o) })).filter(o => o.d !== null).sort((a, b) => a.d - b.d);

  function table() {
    const rows = data.analysis.aps.filter(r => r.plan_id === planId), p = plan();
    const body = $('[data-fp-rows]');
    if (!rows.length) {
      const td = h('td', 'muted', p.width_m ? 'ยังไม่ได้วาง AP ในแปลนนี้' : 'ยังไม่ได้ตั้งสเกล — กด "ตั้งสเกล" แล้วคลิกสองจุดที่รู้ระยะจริง'); td.colSpan = 4;
      const tr = h('tr'); tr.append(td); body.replaceChildren(tr); return;
    }
    body.replaceChildren(...rows.map(r => {
      const tr = h('tr'), c1 = h('td'), c4 = h('td'), b = h('button', 'linkbtn', r.ap);
      b.type = 'button'; b.onclick = () => { sel = r.mac; setMode(null); side(); $('[data-fp-scroll]').scrollIntoView({ block: 'center' }); };
      c1.append(b); if (!r.online) c1.append(' ', h('span', 'tag', 'ออฟไลน์'));
      if (r.issues.length) for (const i of r.issues) c4.append(h('p', 'fp-issue ' + i.type, i.text));
      else c4.append(h('span', 'muted', r.nearest_m === null ? 'มี AP ตัวเดียวในแปลน' : 'ระยะเหมาะสม'));
      tr.append(c1, h('td', 'mono', chans(ap(r.mac))), h('td', '', r.nearest_m === null ? '–' : `${fmt(r.nearest_m)} (${r.nearest})`), c4);
      return tr;
    }));
  }

  /** วาดผังใหม่ทั้งหมด — ขนาดจุดและตัวอักษรคงที่ตามจอ (k = หน่วยผังต่อ 1 px) */
  function draw() {
    const p = plan();
    if (!p || $('[data-fp-main]').hidden) return;
    const HH = H(p), opt = Object.fromEntries($$('[data-fp-opt]').map(i => [i.dataset.fpOpt, i.checked]));
    svg.setAttribute('viewBox', `0 0 ${W} ${HH}`); svg.style.width = zoom * 100 + '%';
    $('[data-fp-zoomval]').textContent = Math.round(zoom * 100) + '%';
    const k = W / (svg.clientWidth || W), u = p.width_m ? W / p.width_m : 0;   // u = หน่วยผังต่อเมตร
    const focus = document.activeElement?.closest?.('[data-mac]')?.dataset.mac;
    const X = a => a.x * W, Y = a => a.y * HH;
    const g = document.createDocumentFragment();
    if (p.image_type) el('image', { href: `index.php?p=planimage&id=${p.id}&v=${p.ver}`, width: W, height: HH, preserveAspectRatio: 'none' }, g);
    else {
      const step = [1, 5, 10, 50, 100, 500].find(s => p.width_m / s <= 40) || 1000;
      for (let x = step; x < p.width_m; x += step) el('line', { x1: x * u, x2: x * u, y1: 0, y2: HH, class: 'fp-grid' + (Math.round(x / step) % 5 ? '' : ' major') }, g);
      for (let y = step; y < p.height_m; y += step) el('line', { y1: y * u, y2: y * u, x1: 0, x2: W, class: 'fp-grid' + (Math.round(y / step) % 5 ? '' : ' major') }, g);
    }
    const here = data.placed.filter(a => a.plan_id === p.id), by = Object.fromEntries(here.map(a => [a.mac, a]));
    if (opt.cover && u) for (const a of here) el('circle', { cx: X(a), cy: Y(a), r: data.analysis.criteria.radius_m * u, class: 'fp-cover' + (ap(a.mac).online ? '' : ' off') }, g);
    if (opt.ghost && p.building) for (const o of data.plans.filter(o => o.id !== p.id && o.building === p.building && o.width_m && u)) {
      for (const a of data.placed.filter(a => a.plan_id === o.id)) {
        const x = a.x * o.width_m * u, y = a.y * o.height_m * u;
        if (x > W || y > HH) continue;
        el('circle', { cx: x, cy: y, r: 8 * k, class: 'fp-ghost', 'stroke-width': 1.5 * k }, g);
        label(g, x, y + 21 * k, `${ap(a.mac).name} (ชั้น ${o.floor})`, 10 * k, 'ghost');
      }
    }
    const line = (a, b, cls, txt) => {
      el('line', { x1: X(a), y1: Y(a), x2: X(b), y2: Y(b), class: 'fp-line ' + cls, 'stroke-width': 2 * k }, g);
      if (txt) label(g, (X(a) + X(b)) / 2, (Y(a) + Y(b)) / 2 + 4 * k, txt, 11 * k, 'dist');
    };
    if (opt.pairs && !drag) for (const q of data.analysis.problem_pairs) {
      const a = by[q.a_mac], b = by[q.b_mac];
      if (a && b && a.mac !== sel && b.mac !== sel) line(a, b, q.issues.near ? 'bad' : 'warn', here.length <= 12 || q.issues.near ? fmt(q.distance_m) : '');
    }
    if (sel && by[sel]) for (const n of neighbors(by[sel]).slice(0, 4)) line(by[sel], n, 'sel', fmt(n.d));
    for (const a of here) {
      const i = ap(a.mac), m = el('g', { class: 'fp-ap ' + level(a.mac) + (a.mac === sel ? ' on' : ''), 'data-mac': a.mac, tabindex: 0, role: 'button', 'aria-label': `${i.name} ช่อง ${chans(i)}`, transform: `translate(${X(a)} ${Y(a)})` }, g);
      el('circle', { r: 18 * k, class: 'hit' }, m);
      el('circle', { r: 11 * k, class: 'dot', 'stroke-width': 2 * k }, m);
      el('path', { d: 'M-5 -1.5a7 7 0 0 1 10 0M-2.6 1.2a3.6 3.6 0 0 1 5.2 0M0 4h.01', transform: `scale(${k})`, class: 'wave' }, m);
      label(m, 0, 25 * k, i.name.length > 24 ? i.name.slice(0, 23) + '…' : i.name, 11 * k, '');
      label(m, 0, 38 * k, chans(i), 10 * k, 'ch');
    }
    if (mode?.type === 'scale') mode.pts.forEach((a, n) => {
      el('circle', { cx: X(a), cy: Y(a), r: 5 * k, class: 'fp-pt' }, g);
      if (n) el('line', { x1: X(mode.pts[0]), y1: Y(mode.pts[0]), x2: X(a), y2: Y(a), class: 'fp-line sel', 'stroke-width': 2 * k }, g);
    });
    if (u) {   // ไม้บรรทัดมุมล่างซ้าย
      const m = [1, 2, 5, 10, 20, 50, 100, 200, 500, 1000].find(m => m * u / k >= 60) || 1000, x = 12 * k, y = HH - 12 * k;
      el('path', { d: `M${x} ${y - 5 * k}V${y}H${x + m * u}V${y - 5 * k}`, class: 'fp-ruler', 'stroke-width': 2 * k }, g);
      label(g, x + m * u / 2, y - 6 * k, m + ' ม.', 11 * k, 'dist');
    }
    svg.replaceChildren(g);
    if (focus) svg.querySelector(`[data-mac="${CSS.escape(focus)}"]`)?.focus({ preventScroll: true });
  }
  function label(parent, x, y, text, size, cls) {
    el('text', { x, y, 'font-size': size, 'stroke-width': size / 3.5, class: 'fp-label ' + cls }, parent).textContent = text;
  }

  // ---------- เมาส์/นิ้ว/คีย์บอร์ดบนผัง
  const at = e => { const r = svg.getBoundingClientRect(); return { x: Math.min(1, Math.max(0, (e.clientX - r.left) / r.width)), y: Math.min(1, Math.max(0, (e.clientY - r.top) / r.height)) }; };
  svg.addEventListener('pointerdown', e => {
    const m = e.target.closest('[data-mac]');
    skipClick = false;
    if (!m || mode || e.button) return;
    const a = data.placed.find(p => p.mac === m.dataset.mac), c = at(e);
    drag = { mac: a.mac, dx: a.x - c.x, dy: a.y - c.y, x0: e.clientX, y0: e.clientY, from: { x: a.x, y: a.y }, moved: false };
    svg.setPointerCapture(e.pointerId);
  });
  svg.addEventListener('pointermove', e => {
    if (!drag || !canEdit) return;
    if (!drag.moved && Math.hypot(e.clientX - drag.x0, e.clientY - drag.y0) < 4) return;
    const c = at(e), a = data.placed.find(p => p.mac === drag.mac);
    if (!a) return;
    drag.moved = true; sel = drag.mac;
    a.x = Math.min(1, Math.max(0, c.x + drag.dx)); a.y = Math.min(1, Math.max(0, c.y + drag.dy));
    draw(); side();
  });
  const endDrag = cancel => {
    if (!drag) return;
    const d = drag, a = data.placed.find(p => p.mac === d.mac); drag = null; skipClick = true;
    if (cancel && a) { Object.assign(a, d.from); draw(); side(); return; }
    sel = d.mac;
    if (d.moved && a) place(d.mac, a.x, a.y); else { draw(); side(); }
  };
  svg.addEventListener('pointerup', () => endDrag(false));
  svg.addEventListener('pointercancel', () => endDrag(true));
  svg.addEventListener('click', e => {
    if (skipClick) { skipClick = false; return; }
    const c = at(e);
    if (mode?.type === 'place') { const mac = mode.mac; sel = mac; setMode(null); place(mac, c.x, c.y); return; }
    if (mode?.type === 'scale') {
      mode.pts.push(c); setMode(mode);
      if (mode.pts.length === 2) { $('[data-fp-serr]').hidden = true; $('[data-fp-sform]').reset(); $('[data-fp-sdlg]').showModal(); }
      return;
    }
    if (sel) { sel = null; draw(); side(); }
  });
  svg.addEventListener('keydown', e => {
    const mac = e.target.closest('[data-mac]')?.dataset.mac, a = mac && data.placed.find(p => p.mac === mac);
    if (!a || mode) return;
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); sel = mac; draw(); side(); return; }
    const v = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key], p = plan();
    if (!v || !canEdit) return;
    e.preventDefault(); sel = mac;
    const s = p.width_m ? 0.5 / p.width_m : 0.005;   // ครั้งละ 0.5 เมตร
    a.x = Math.min(1, Math.max(0, a.x + v[0] * s)); a.y = Math.min(1, Math.max(0, a.y + v[1] * s * p.img_w / p.img_h));
    draw(); side(); clearTimeout(nudge); nudge = setTimeout(() => place(mac, a.x, a.y), 600);
  });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && mode && !document.querySelector('dialog[open]')) setMode(null); });

  // ---------- แถบเครื่องมือ
  siteSel.value = store.get('site') || siteSel.value;
  if (siteSel.selectedIndex < 0) siteSel.selectedIndex = 0;
  siteSel.addEventListener('change', () => { store.set('site', siteSel.value); loadSite(); });
  planSel.addEventListener('change', () => { planId = +planSel.value; store.set('plan.' + siteSel.value, planId); sel = null; zoom = 1; setMode(null); render(); });
  $('[data-fp-refresh]').addEventListener('click', () => call('plandata', { fresh: 1 }, 'กำลังดึงข้อมูลจาก controller…'));
  $('[data-fp-cancel]').addEventListener('click', () => setMode(null));
  $('[data-fp-search]').addEventListener('input', () => data && list());
  for (const i of $$('[data-fp-opt]')) { const v = store.get('opt.' + i.dataset.fpOpt); if (v !== null) i.checked = v === '1'; i.addEventListener('change', () => { store.set('opt.' + i.dataset.fpOpt, i.checked ? '1' : '0'); draw(); }); }
  for (const i of $$('[data-fp-crit]')) { i.value = store.get('crit.' + i.dataset.fpCrit) || ''; i.addEventListener('change', () => { store.set('crit.' + i.dataset.fpCrit, i.value); call('plandata', {}, 'กำลังวิเคราะห์…'); }); }
  for (const b of $$('[data-fp-zoom]')) b.addEventListener('click', () => { zoom = Math.min(5, Math.max(1, zoom + b.dataset.fpZoom * 0.5)); draw(); });
  new ResizeObserver(() => data && !drag && draw()).observe($('[data-fp-scroll]'));

  // ---------- ฟอร์มแปลน
  if (canEdit) {
    const dlg = $('[data-fp-dlg]'), form = $('[data-fp-form]'), err = $('[data-fp-err]'), sdlg = $('[data-fp-sdlg]'), sform = $('[data-fp-sform]');
    const syncBlank = () => { $('[data-fp-hm]').hidden = form.file.files.length > 0 || (!!form.elements.id.value && !!plan()?.image_type); };
    const open = p => {
      form.reset(); err.hidden = true;
      form.elements.id.value = p ? p.id : '';
      const last = data?.plans.at(-1);
      if (p) for (const k of ['name', 'building', 'floor', 'floor_height', 'width_m', 'height_m']) form.elements[k].value = p[k] ?? '';
      else if (last) { form.building.value = last.building; form.floor_height.value = last.floor_height; }
      $('[data-fp-dlgtitle]').textContent = p ? 'แก้ไขแปลน' : 'เพิ่มแปลน'; $('[data-fp-del]').hidden = !p;
      syncBlank(); dlg.showModal();
    };
    form.file.addEventListener('change', syncBlank);
    for (const b of $$('[data-fp-new]')) b.addEventListener('click', () => open(null));
    $('[data-fp-edit]').addEventListener('click', () => open(plan()));
    for (const b of $$('[data-fp-close]')) b.addEventListener('click', () => b.closest('dialog').close());
    $('[data-fp-del]').addEventListener('click', async () => {
      const p = plan();
      if (!confirm(`ลบแปลน "${p.name}" และตำแหน่ง AP ทั้งหมดในแปลนนี้? ย้อนกลับไม่ได้`)) return;
      const r = await call('plandelete', { id: p.id }, 'กำลังลบ…');
      if (r.ok) dlg.close(); else { err.textContent = r.message; err.hidden = false; }
    });
    form.addEventListener('submit', async e => {
      e.preventDefault();
      const btn = $('[data-fp-submit]'); btn.disabled = true; err.hidden = true;
      try {
        const d = {};
        for (const k of ['id', 'name', 'building', 'floor', 'floor_height', 'width_m', 'height_m']) d[k] = form.elements[k].value;
        if (form.file.files[0]) d.image = await shrink(form.file.files[0]);
        const r = await call('plansave', d, 'กำลังบันทึก…');
        if (!r.ok) throw new Error(r.message);
        dlg.close();
        if (!plan().width_m) startScale();
      } catch (x) { err.textContent = x.message; err.hidden = false; }
      btn.disabled = false;
    });
    const startScale = () => { sel = null; side(); setMode({ type: 'scale', pts: [] }); };
    $('[data-fp-scale]').addEventListener('click', startScale);
    sdlg.addEventListener('close', () => mode?.type === 'scale' && setMode(null));
    sform.addEventListener('submit', async e => {
      e.preventDefault();
      const p = plan(), [a, b] = mode.pts, f = Math.hypot(a.x - b.x, (a.y - b.y) * p.img_h / p.img_w);   // สัดส่วนของความกว้างแปลน
      const r = f < 0.005 ? { ok: false, message: 'สองจุดใกล้กันเกินไป — ยกเลิกแล้วเลือกจุดใหม่' } : await call('planscale', { id: p.id, width_m: +sform.m.value / f }, 'กำลังตั้งสเกล…');
      if (r.ok) sdlg.close(); else { $('[data-fp-serr]').textContent = r.message; $('[data-fp-serr]').hidden = false; }
    });
  }

  /** ย่อรูปในเบราว์เซอร์ให้ไม่เกิน ~700 KB (พอดีกับ max_allowed_packet 1 MB หลังเข้ารหัส base64) */
  async function shrink(file) {
    let bmp;
    try { bmp = await createImageBitmap(file); } catch (_) { throw new Error('เปิดรูปนี้ไม่ได้ — ใช้ไฟล์ JPG, PNG หรือ WebP'); }
    for (let side = 2400, q = .85; ; side = Math.round(side * .8), q = Math.max(.6, q - .07)) {
      const s = Math.min(1, side / Math.max(bmp.width, bmp.height)), c = document.createElement('canvas');
      c.width = Math.max(1, Math.round(bmp.width * s)); c.height = Math.max(1, Math.round(bmp.height * s));
      const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(bmp, 0, 0, c.width, c.height);
      const b = await new Promise(r => c.toBlob(r, 'image/jpeg', q));
      if (b && (b.size <= 700000 || side < 700)) return b;
    }
  }

  loadSite();
})();
