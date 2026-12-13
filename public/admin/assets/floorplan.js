'use strict';
/* ผังติดตั้ง AP: วาง AP บนแปลน ตั้งสเกล แก้ห้อง/ผนัง แล้วแสดงระยะห่างและรัศมีสัญญาณ
   ผลวิเคราะห์ระยะคำนวณที่เซิร์ฟเวอร์ (src/Floorplan.php) · แบบจำลองสัญญาณอยู่ที่ floorplan-rf.js · ตัววาด 3 มิติอยู่ที่ floorplan-3d.js */
(() => {
  const root = document.querySelector('[data-fp]');
  if (!root) return;
  const $ = s => root.querySelector(s), $$ = s => [...root.querySelectorAll(s)];
  const canEdit = root.dataset.edit === '1', NS = 'http://www.w3.org/2000/svg', W = 1000;   // หน่วยในผัง: กว้าง 1000 เสมอ
  const svg = $('[data-fp-svg]'), siteSel = $('[data-fp-site]'), planSel = $('[data-fp-plan]'), status = $('[data-fp-status]');
  let data = null, planId = 0, sel = null, zoom = 1, seq = 0;
  let mode = null;        // null | {type:'place', mac} | {type:'scale', pts:[]}
  let drag = null, skipClick = false, nudge = null;
  let lvl = null, lastLv = null, hold = [];      // ชั้นที่เลือกวางบนแปลนนี้ (null = ชั้นของแปลน) · ชั้นล่าสุดที่วาง · ชั้นที่ต้องคงไว้ระหว่างลาก 3 มิติ
  let v3 = null;          // ตัววาด 3 มิติเมื่อเปิดมุมมอง 3 มิติอยู่
  let tab = 'plan', lastMap = 'plan';      // plan | 3d | sec (ภาพตัดแนวตั้ง) | an (ผลวิเคราะห์) · แปลน/3 มิติที่ดูล่าสุด
  const full = () => root.classList.contains('full');
  const stage = () => $(v3 ? '[data-fp-3d]' : '[data-fp-scroll]');

  const store = { get: k => { try { return localStorage.getItem('fp.' + k); } catch (_) { return null; } }, set: (k, v) => { try { localStorage.setItem('fp.' + k, v); } catch (_) {} } };
  const el = (tag, attrs = {}, parent) => { const e = document.createElementNS(NS, tag); for (const k in attrs) e.setAttribute(k, attrs[k]); if (parent) parent.appendChild(e); return e; };
  const h = (tag, cls = '', text = '') => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== '') e.textContent = text; return e; };
  const fmt = m => (m >= 100 ? Math.round(m) : Math.round(m * 10) / 10) + ' ม.';

  const plan = () => data?.plans.find(p => p.id === planId);
  const ap = mac => data.aps[mac] || { name: mac, online: false, radios: {}, missing: true };
  const row = mac => data.analysis?.aps.find(r => r.mac === mac);
  const fno = a => { const p = data.plans.find(p => p.id === a.plan_id); return p ? FpRf.floorNo(p, a) : null; };
  /** แปลนของชั้นนี้ในอาคารเดียวกัน (ไม่มี = null) */
  const planAt = (p, f) => p.floor === f ? p : (p.building && data.plans.find(q => q.building === p.building && q.floor === f)) || null;
  const H = p => W * p.img_h / p.img_w;
  const dist = (p, a, b) => p.width_m ? Math.hypot((a.x - b.x) * p.width_m, (a.y - b.y) * p.height_m) : null;
  const chans = a => [a.radios?.['2g']?.channel ?? '–', a.radios?.['5g']?.channel ?? '–'].join(' / ');
  const level = mac => {
    if (!ap(mac).online) return 'mut';
    const t = (row(mac)?.issues || []).map(i => i.type);
    return t.includes('near') ? 'bad' : t.some(x => x !== 'far') ? 'warn' : t.includes('far') ? 'sig' : 'ok';
  };

  // ---------- ผังบริเวณ: AP จากแปลนอาคารที่วางไว้บนผัง (layout.links) ฉายลงมาเป็นสำเนาที่แก้ไม่ได้ — from = แปลนจริง
  const isSite = p => !!p && !p.building && !!p.width_m;
  const bplans = b => data.plans.filter(p => p.building === b && p.width_m).sort((a, c) => a.floor - c.floor);
  const links = p => isSite(p) ? p.layout.links || [] : [];
  let azMemo = new Map();
  function wallAz(q, a) {      // ทิศอัตโนมัติคิดจากผนังของแปลนอาคารจริง
    const key = [a.mac, q.id, a.x, a.y, fno(a), data.at, rev].join();
    if (!azMemo.has(key)) { if (azMemo.size > 500) azMemo = new Map(); azMemo.set(key, FpRf.autoAzimuth(FpRf.scene(data.plans, q, data.placed), fno(a), a.x * q.width_m, a.y * q.height_m)); }
    return azMemo.get(key);
  }
  function guests() {
    const s = plan(), out = [];
    for (const l of links(s)) for (const q of bplans(l.b)) for (const a of data.placed) if (a.plan_id === q.id) {
      const [x, y] = FpSite.to(l, s, a.x * q.width_m, a.y * q.height_m), az = a.mount === 'wall' ? a.azimuth ?? wallAz(q, a) : null;
      out.push({ ...a, plan_id: s.id, x: x / s.width_m, y: y / s.height_m, floor: fno(a), height_m: FpRf.heightOf(q, a), azimuth: az === null ? null : ((az + l.r) % 360 + 360) % 360, from: q });
    }
    return out;
  }
  const shown = () => data.placed.concat(guests());
  let only = null;      // แสดงเฉพาะ AP ชั้นนี้บนแปลน (null = ทุกชั้น) ใช้เมื่อแปลนเดียวมี AP หลายชั้น เช่น ผังบริเวณ
  function floorShow() {
    const fs = [...new Set(shown().filter(a => a.plan_id === planId).map(fno))].sort((a, b) => a - b), box = $('[data-fp-fshow]'), s = box.lastElementChild;
    if (only && (only.plan !== planId || !fs.includes(only.f))) only = null;
    box.hidden = fs.length < 2;
    s.replaceChildren(new Option('ทุกชั้น', ''), ...fs.map(f => new Option('ชั้น ' + f, f))); s.value = only ? only.f : '';
  }
  const onHere = mac => shown().find(a => a.mac === mac && a.plan_id === planId);
  const locked = mac => !!onHere(mac)?.from;

  // ---------- ข้อมูล
  function crit() {
    const o = {};
    for (const i of $$('[data-fp-crit]')) if (i.value) o[i.dataset.fpCrit] = i.value;
    return o;
  }
  /** หน้ารอระหว่างเปลี่ยน site — ซ่อนแปลนเดิมไว้ก่อน จะได้ไม่เข้าใจผิดว่าเป็นของ site ใหม่ · on = true กำลังโหลด, ข้อความ = โหลดไม่ได้, false = เสร็จ */
  let loadT = [];
  function loading(on) {
    const fp = siteSel.closest('[data-fp]'), name = siteSel.selectedOptions[0]?.text || '', t = $('[data-fp-loadt]'), s = $('[data-fp-loads]'), bad = typeof on === 'string';
    loadT.forEach(clearTimeout); loadT = [];
    fp.classList.toggle('loading', !!on); fp.classList.toggle('loadbad', bad); $('[data-fp-retry]').hidden = !bad;
    for (const e of $$('.fp-bar > *')) if (e !== siteSel && e !== status) e.inert = !!on;      // ปุ่มพวกนี้ยังอ้างถึงแปลนของ site เดิม
    if (!on) return;
    planSel.replaceChildren(new Option(bad ? '—' : 'กำลังโหลดแปลน…'));
    t.textContent = bad ? `โหลดแปลนของ ${name} ไม่ได้` : `กำลังโหลดแปลนของ ${name}…`;
    s.textContent = bad ? on : 'กำลังอ่านแปลนและตำแหน่ง AP';
    if (!bad) loadT = [[2500, 'กำลังดึงช่องและสัญญาณของ AP จาก controller'], [12000, 'controller ตอบช้ากว่าปกติ รออีกสักครู่']].map(([ms, m]) => setTimeout(() => { s.textContent = m; }, ms));
  }
  /** รอรูปแปลนโหลดเสร็จ (ไม่เกิน 15 วินาที) จะได้ไม่เห็นผังว่าง */
  const imageReady = p => p?.image_type ? new Promise(ok => {
    const i = new Image(); i.onload = i.onerror = ok; setTimeout(ok, 15000); i.src = `index.php?p=planimage&id=${p.id}&v=${p.ver}`;
  }) : null;
  async function call(page, d, busy) {
    if (saveId) await flush();   // ห้องที่เพิ่งแก้ต้องถึงเซิร์ฟเวอร์ก่อน เพราะคำตอบจะมาแทนข้อมูลในหน้า
    const my = ++seq;
    status.className = 'small muted fp-status busy'; status.textContent = busy;
    let r;
    try { r = await post(page, { site: siteSel.value, ...crit(), ...d }); }
    catch (e) { r = { ok: false, message: e.message }; }
    if (my !== seq) return r;   // มีคำขอใหม่กว่าแล้ว — ใช้ผลของคำขอนั้นแทน
    const wait = siteSel.closest('[data-fp]').classList.contains('loading');
    if (!r.ok) {
      status.className = 'small errtext fp-status'; status.textContent = wait ? '' : r.message || 'ผิดพลาด';
      if (wait) loading(r.message || 'ผิดพลาด');
      return r;
    }
    const was = planId; data = r; rev++;
    if (Array.isArray(data.aps)) data.aps = {};
    if (r.id) planId = r.id;
    if (!plan()) planId = data.plans[0]?.id || 0;
    if (planId !== was) lvl = null;
    if (planId) store.set('plan.' + siteSel.value, planId);
    if (wait) { await imageReady(plan()); if (my !== seq) return r; loading(false); }
    status.className = 'small muted fp-status';
    const t = r.at ? new Date(r.at * 1000).toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit' }) : '';
    if (r.apError) { status.className = 'small errtext fp-status'; status.textContent = 'ดึงข้อมูล AP ไม่ครบ: ' + r.apError + (t ? ` (ใช้ข้อมูล ${t})` : ''); }
    else status.textContent = t ? 'ข้อมูล AP เวลา ' + t : '';
    render();
    return r;
  }
  function loadSite(fresh) {
    if (ed) editRooms(false);
    planId = +(store.get('plan.' + siteSel.value) || 0); sel = null; cut = null; setMode(null); loading(true);
    return call('plandata', fresh ? { fresh: 1 } : {}, 'กำลังโหลด…');
  }
  async function place(mac, x, y, how = {}, back = null) {      // back = สถานะก่อนลาก ใช้คืนเมื่อบันทึกไม่ได้
    const old = back || data.placed, oldPlan = planId, was = old.find(p => p.mac === mac) || { place: '', mount: 'ceiling', height_m: null, azimuth: null, floor: null };
    data.placed = old.filter(p => p.mac !== mac).concat({ ...was, ...how, mac, plan_id: planId, x, y });   // ขยับให้เห็นทันที แล้วรอผลวิเคราะห์
    draw();
    const r = await call('planplace', { id: planId, mac, x: x.toFixed(6), y: y.toFixed(6), ...Object.fromEntries(Object.entries(how).map(([k, v]) => [k, v ?? ''])) }, 'กำลังบันทึก…');
    if (!r.ok && oldPlan === planId) { data.placed = old; render(); }
  }

  // ---------- โหมด (วาง AP / ตั้งสเกล)
  function setMode(m) {
    if (m && ed) editRooms(false);
    mode = m; if (!m) lvl = null;
    if (m?.type === 'scale') setTab('plan');      // ตั้งสเกลต้องจิ้มบนแปลนตรง ๆ
    hint();
    svg.classList.toggle('picking', !!m);
    if (data) { list(); draw(); }
  }
  function hint() {
    const m = mode, box = $('[data-fp-hint]'), put = m?.type === 'place', s = $('[data-fp-lv]');
    box.hidden = !m; s.parentElement.hidden = !put;
    if (!m) return;
    box.firstElementChild.textContent = put ? `คลิกบน${v3 ? 'พื้นชั้น ' + curF() + ' ' : 'แปลน'}ตรงจุดที่ติดตั้ง ${ap(m.mac).name}`
      : m.pts.length ? 'คลิกจุดที่สอง' : 'คลิกสองจุดที่รู้ระยะจริง เช่น หัว–ท้ายทางเดิน หรือความกว้างห้อง (ยิ่งไกลยิ่งแม่น)';
    if (put) { s.replaceChildren(...floorOpts(plan()).map(([v, t]) => new Option(t, v))); s.value = curF(); }
  }
  /** ชั้นที่กำลังดูอยู่: ของ AP ที่เลือก > ชั้นที่เลือกวาง > ชั้นของแปลน */
  const curF = () => { const a = sel && !mode && onHere(sel); return a ? fno(a) : lvl ?? plan().floor; };
  /** ชั้นที่เลือกได้: 1–10 เป็นอย่างน้อย และเผื่อเหนือชั้นสูงสุดที่ใช้อยู่อีก 2 ชั้น */
  function floorOpts(p) {
    const own = data.plans.filter(q => q.id === p.id || (p.building && q.building === p.building)), ids = new Set(own.map(q => q.id));
    const used = [...own.map(q => q.floor), ...shown().filter(a => ids.has(a.plan_id)).map(fno)], lo = Math.min(1, ...used), hi = Math.max(10, Math.max(...used) + 2);
    return Array.from({ length: hi - lo + 1 }, (_, i) => [lo + i, `ชั้น ${lo + i}` + (own.length > 1 && !planAt(p, lo + i) ? ' (ไม่มีแปลน)' : '')]);
  }
  function pickFloor(f) {
    const q = planAt(plan(), f); sel = null;
    if (q && q.id !== planId) toPlan(q); else lvl = q ? null : f;
    hint(); render();
  }

  // ---------- แสดงผล
  function render() {
    if (!links0.has(data)) links0.set(data, linkKey());
    const has = data.plans.length > 0;
    $('[data-fp-empty]').hidden = has; $('[data-fp-main]').hidden = !has;
    planSel.hidden = !has;
    for (const s of ['[data-fp-edit]', '[data-fp-scale]', '[data-fp-rooms]', '[data-fp-export]']) if ($(s)) $(s).hidden = !has;
    planSel.replaceChildren(...data.plans.map(p => {
      const o = new Option((p.building && !p.name.includes(p.building) ? p.building + ' · ' : '') + p.name + ` (${data.placed.filter(a => a.plan_id === p.id).length} AP)`, p.id);
      o.selected = p.id === planId; return o;
    }));
    if (!has) return;
    if (sel && !onHere(sel)) sel = null;
    if ($('[data-fp-links]')) $('[data-fp-links]').hidden = !isSite(plan()) || !buildings().length || (!!ed && ed.tool === 'link');
    floorShow(); stats(); list(); draw(); side(); table(); channels();
    if (ed) edPanel();
  }

  function stats() {
    const s = data.analysis.plans.find(p => p.plan_id === planId), macs = new Set(shown().filter(p => p.plan_id === planId).map(p => p.mac));
    const bad = data.analysis.problem_pairs.filter(p => macs.has(p.a_mac) || macs.has(p.b_mac)).length;
    const cv = coverage();
    const bb = $('[data-fp-bad]'); bb.hidden = !bad; bb.textContent = bad;
    const items = [[s.aps_linked ? `AP บนผัง (จากแปลนอาคาร ${s.aps_linked})` : 'AP ในแปลน', s.aps + (s.aps_linked || 0)], ['ขนาด', s.size_m ? s.size_m + ' ม.' : 'ยังไม่ตั้งสเกล'], ['ห่างกันเฉลี่ย', s.nearest_avg_m !== null ? fmt(s.nearest_avg_m) : '–'],
      ['ใกล้สุด – ไกลสุด', s.nearest_min_m !== null ? `${s.nearest_min_m} – ${s.nearest_max_m} ม.` : '–'], [`พื้นที่ที่ได้ ≥ ${set('thr').replace('-', '−')} dBm (${FpRf.BANDS[set('band')].label}${$('[data-fp-fshow]').hidden ? '' : ' ชั้น ' + (only?.f ?? plan().floor)})`, cv !== null ? cv + '%' : '–'], ['คู่ที่ควรตรวจ', bad]];
    $('[data-fp-stats]').replaceChildren(...items.map(([k, v]) => { const d = h('div'); d.append(h('b', '', String(v)), h('span', '', k)); return d; }));
  }

  function list() {
    const on = new Map(data.placed.map(p => [p.mac, p])), q = $('[data-fp-search]').value.trim().toLowerCase();
    const all = Object.entries(data.aps).filter(([m]) => !on.has(m)).sort((a, b) => (b[1].online - a[1].online) || a[1].name.localeCompare(b[1].name, 'th', { numeric: true }));
    $('[data-fp-count]').textContent = all.length;
    const hit = (m, a) => !q || a.name.toLowerCase().replace(/\s+/g, ' ').includes(q.replace(/\s+/g, ' ')) || m.includes(q);
    const pick = m => { sel = null; if (mode?.mac === m) setMode(null); else { if (!mode && lastLv?.plan === planId) lvl = lastLv.f; setMode({ type: 'place', mac: m }); } side(); if (mode) stage().scrollIntoView({ block: 'nearest' }); };
    const items = all.filter(([m, a]) => hit(m, a)).map(([m, a]) => {
      const b = h('button', 'fp-item' + (mode?.mac === m ? ' on' : '')); b.type = 'button'; b.disabled = !canEdit;
      b.append(h('span', 'dot ' + (a.online ? 'ok' : 'mut')), h('span', 'nm', a.name), ...(a.system === 'omada' ? [h('span', 'tag', 'Omada')] : []), h('span', 'small muted', a.online ? chans(a) : 'ออฟไลน์'));
      b.onclick = () => pick(m);
      return b;
    });
    // ตัวที่วางแล้ว: แสดงตัวที่อยู่แปลนอื่นเสมอ ส่วนตัวในแปลนนี้แสดงเมื่อค้นหา — คลิกเพื่อไปที่ตัวนั้น
    const found = data.placed.filter(p => hit(p.mac, ap(p.mac))).sort((a, b) => ap(a.mac).name.localeCompare(ap(b.mac).name, 'th', { numeric: true }));
    const via = new Set(guests().map(p => p.mac));
    const row = p => {
      const a = ap(p.mac), d = h('div', 'fp-row'), b = h('button', 'fp-item' + (mode?.mac === p.mac || sel === p.mac ? ' on' : '')), n = h('span', 'nm', a.name), other = p.plan_id !== planId && !via.has(p.mac);
      b.type = 'button'; n.append(h('span', 'small muted', [p.plan_id !== planId && data.plans.find(q => q.id === p.plan_id)?.name, (p.plan_id === planId || p.floor !== null) && 'ชั้น ' + fno(p)].filter(Boolean).join(' · ')));
      b.append(h('span', 'dot ' + (a.online ? 'ok' : 'mut')), n); b.title = 'ไปที่ AP ตัวนี้';
      b.onclick = () => { if (mode) setMode(null); if (other) toPlan({ id: p.plan_id }); sel = p.mac; render(); side(); };
      d.append(b);
      if (other && canEdit) { const v = h('button', 'btn sm sec', mode?.mac === p.mac ? 'ยกเลิก' : 'ย้ายมา'); v.type = 'button'; v.title = 'ย้ายจากแปลนเดิมมาวางบนแปลนนี้'; v.onclick = () => pick(p.mac); d.append(v); }
      return d;
    };
    const here = q ? found.filter(p => p.plan_id === planId) : [], away = found.filter(p => p.plan_id !== planId && !via.has(p.mac)), linked = found.filter(p => via.has(p.mac)), out = [...items];
    if (here.length) out.push(h('p', 'small muted fp-lh', `อยู่ในแปลนนี้ (${here.length})`), ...here.map(row));
    if (linked.length) out.push(h('p', 'small muted fp-lh', `แสดงจากแปลนอาคาร (${linked.length})`), ...linked.map(row));
    if (away.length) out.push(h('p', 'small muted fp-lh', `วางไว้ในแปลนอื่น (${away.length})`), ...away.map(row));
    if (!items.length && !(q && out.length)) out.unshift(h('p', 'small muted', q ? 'ไม่พบ AP ที่ค้นหา' : Object.keys(data.aps).length ? 'วางครบทุกตัวแล้ว' : 'ไม่มีข้อมูล AP'));
    const wait = canEdit && isSite(plan()) ? data.placed.filter(p => waiting().includes(data.plans.find(q => q.id === p.plan_id)?.building)).length : 0;
    if (wait) {
      const c = h('div', 'fp-wait'); c.append(h('p', 'small', `มี AP ${wait} ตัวอยู่ในแปลนอาคาร ยังไม่แสดงบนผังนี้`), button('แสดง AP จากแปลนอาคาร', 'btn sm', () => { editRooms(true, 'link'); autoLinks(); }));
      out.unshift(c);
    }
    $('[data-fp-list]').replaceChildren(...out);
  }

  function side() {
    const box = $('[data-fp-sel]'), me = onHere(sel), p = plan(), own = me?.from && data.placed.find(a => a.mac === sel);
    box.hidden = !me || tab === 'an';
    if (!me) return;
    const a = ap(sel), r = row(sel), near = neighbors(me).slice(0, 5), mac = sel;
    const close = h('button', 'iconbtn fp-x', '×'); close.type = 'button'; close.setAttribute('aria-label', 'ปิด'); close.onclick = () => { sel = null; draw(); side(); };
    box.replaceChildren(h('b', '', a.name), close, h('p', 'small muted', a.missing ? 'ไม่พบ AP นี้ใน controller แล้ว' : `${a.system === 'omada' ? 'Omada · ' : ''}${a.model ? a.model + ' · ' : ''}ช่อง ${chans(a)} · ${a.online ? a.clients + ' ผู้ใช้' : 'ออฟไลน์'}`));
    for (const b of ['2g', '5g']) { const x = a.online && a.radios?.[b]; if (x?.tx) box.append(h('p', 'small', `${FpRf.BANDS[b].label}: ส่ง ${x.tx} จากสูงสุด${x.tx_max_est ? 'ประมาณ' : ''} ${x.tx_max} dBm` + (x.tx_est ? ` (ไม่ทราบค่าจริง ประมาณจาก${x.tx_mode ? 'โหมด ' + x.tx_mode : 'รุ่น'})` : ''))); }
    box.append(h('p', 'small', 'ติดตั้ง: ' + (own ? `${me.from.name} · ${installText(me.from, own)}` : installText(p, me))));
    if (own) box.append(button(canEdit ? 'เปิดแปลนอาคารเพื่อแก้ไข' : 'เปิดแปลนอาคาร', 'btn sm sec', () => { toPlan(me.from); sel = mac; render(); }));
    if (canEdit && !own) {
      const put = how => place(mac, me.x, me.y, how), f = h('div', 'fp-inst'), l = h('label', '', 'สูงจากพื้น (ม.)'), i = h('input');
      Object.assign(i, { type: 'number', min: 0, max: 60, step: .1, value: me.height_m ?? '', placeholder: FpRf.heightOf(p, me).toFixed(1) });
      i.onchange = () => put({ height_m: i.value === '' ? null : +i.value }); l.append(i);
      f.append(select('ชั้นที่ติดตั้ง', floorOpts(p), fno(me), v => toFloor(mac, +v)));
      f.append(select('ตำแหน่ง', [['', 'ตามห้องบนแปลน'], ...Object.entries(PLACE)], me.place, v => put({ place: v })), select('ติดแบบ', [['ceiling', 'ติดเพดาน'], ['wall', 'ติดผนัง']], me.mount, v => put({ mount: v })), l);
      if (me.mount === 'wall') f.append(select('หันหน้าไปทาง', [['', 'ออกจากผนังที่ใกล้สุด'], ...DIRS.map((d, n) => [n * 45, d + 'ของแปลน'])], me.azimuth ?? '', v => put({ azimuth: v === '' ? null : +v })));
      box.append(f);
    }
    if (!p.width_m) box.append(h('p', 'small errtext', 'ยังไม่ได้ตั้งสเกล จึงยังบอกระยะไม่ได้'));
    else if (near.length) {
      const t = h('ul', 'fp-near');
      for (const n of near) { const li = h('li'); li.append(h('span', 'nm', ap(n.mac).name), h('b', '', fmt(n.d))); t.append(li); }
      box.append(h('p', 'small muted', 'AP ที่ใกล้ที่สุดในชั้นเดียวกัน'), t);
    } else box.append(h('p', 'small muted', 'ยังไม่มี AP อื่นในชั้นนี้'));
    for (const i of r?.issues || []) box.append(h('p', 'fp-issue ' + i.type, i.text));
    if (canEdit && !own) {
      const b = h('button', 'btn sm sec', 'เอาออกจากผัง'); b.type = 'button';
      b.onclick = () => { sel = null; call('planplace', { id: planId, mac, remove: 1 }, 'กำลังบันทึก…'); };
      box.append(h('p', 'small muted', v3 ? 'ลากเพื่อย้ายบนชั้นเดิม ลากปุ่มลูกศรเหนือ AP เพื่อปรับความสูงหรือย้ายชั้น' : 'ลากเพื่อย้าย หรือใช้ปุ่มลูกศรขยับทีละนิด'), b);
    }
  }
  const neighbors = me => shown().filter(o => o.plan_id === me.plan_id && o.mac !== me.mac && fno(o) === fno(me)).map(o => ({ ...o, d: dist(plan(), me, o) })).filter(o => o.d !== null).sort((a, b) => a.d - b.d);

  function table() {
    const via = new Map(guests().map(a => [a.mac, a.from])), rows = data.analysis.aps.filter(r => r.plan_id === planId || via.has(r.mac)), p = plan();
    const body = $('[data-fp-rows]');
    if (!rows.length) {
      const td = h('td', 'muted', p.width_m ? 'ยังไม่ได้วาง AP ในแปลนนี้' : 'ยังไม่ได้ตั้งสเกล — กด "ตั้งสเกล" แล้วคลิกสองจุดที่รู้ระยะจริง'); td.colSpan = 5;
      const tr = h('tr'); tr.append(td); body.replaceChildren(tr); return;
    }
    body.replaceChildren(...rows.map(r => {
      const tr = h('tr'), c1 = h('td'), c4 = h('td'), b = h('button', 'linkbtn', r.ap);
      b.type = 'button'; b.onclick = () => { sel = r.mac; setTab(lastMap); setMode(null); side(); stage().scrollIntoView({ block: 'center' }); };
      c1.append(b); if (ap(r.mac).system === 'omada') c1.append(' ', h('span', 'tag', 'Omada')); if (!r.online) c1.append(' ', h('span', 'tag', 'ออฟไลน์'));
      if (r.issues.length) for (const i of r.issues) c4.append(h('p', 'fp-issue ' + i.type, i.text));
      else c4.append(h('span', 'muted', r.nearest_m === null ? 'มี AP ตัวเดียวในชั้นนี้' : 'ระยะเหมาะสม'));
      tr.append(c1, h('td', '', (via.has(r.mac) ? r.plan + ' · ' : '') + installText(via.get(r.mac) || p, data.placed.find(a => a.mac === r.mac) || { x: -1, y: -1 })), h('td', 'mono', chans(ap(r.mac))), h('td', '', r.nearest_m === null ? '–' : `${fmt(r.nearest_m)} (${r.nearest})`), c4);
      return tr;
    }));
  }

  // ---------- รัศมีสัญญาณ (แบบจำลองอยู่ใน floorplan-rf.js)
  // สีตามช่อง: ช่องหลักของแต่ละคลื่นมีสีประจำ ช่องอื่นใช้สีเดียวกันหมดและอ่านจากเลขช่องที่ขอบรัศมี
  const CH = { '2g': { 1: '#257de0', 6: '#f47230', 11: '#00b894', 3: '#f2a600', 9: '#6a4ce2', 13: '#ec4647' },
    '5g': { 36: '#257de0', 40: '#f47230', 44: '#00b894', 48: '#f2a600', 149: '#ee7fac', 153: '#008a17', 157: '#6a4ce2', 161: '#ec4647' } };
  const set = k => $(`[data-fp-set="${k}"]`).value;
  const chColor = ch => CH[set('band')][ch] || '#8a5a2b';
  const opts = () => Object.fromEntries($$('[data-fp-opt]').map(i => [i.dataset.fpOpt, i.checked]));
  let gid = 0, memo = new Map(), memoRev = -1, rev = 0;      // เก็บเส้นขอบที่คำนวณแล้ว ล้างเมื่อห้อง/ผนัง/แปลนเปลี่ยน
  const scene = () => FpRf.scene(data.plans, plan(), shown(), lvl === null ? hold : [...hold, lvl]);
  function contour(sc, s, plane, o) {
    if (memoRev !== rev || memo.size > 600) { memo = new Map(); memoRev = rev; }
    const key = [planId, s.plan, s.x, s.y, s.z, s.face, s.i, o.max ? s.max : s.tx, s.gain, plane.z, plane.axis, plane.at, set('thr'), set('env'), o.wall, o.slab].join();
    if (!memo.has(key)) memo.set(key, FpRf.contour(sc, s, plane, +set('thr'), { wall: o.wall, slab: o.slab, max: o.max, env: set('env') }));
    return memo.get(key);
  }
  const sources = (sc, ids) => shown().filter(a => ids.has(a.plan_id)).map(a => FpRf.source(sc, data.plans.find(p => p.id === a.plan_id), a, ap(a.mac), set('band'))).filter(Boolean);
  /** plane = ระนาบเดียว หรือฟังก์ชันเลือกระนาบของแต่ละแหล่ง · วาดรัศมีของทุกแหล่ง: วงเทา (Tx 100%) อยู่ล่างสุด แล้วจึงวงสีตามช่อง — f แปลงเมตรเป็นหน่วยของภาพ คืนป้ายช่องไว้วาดทีหลัง */
  function covers(g, sc, list, plane, o, f, k, hereFloor) {
    const on = typeof plane === 'function' ? plane : () => plane, d = pts => 'M' + pts.map(p => f(p).map(n => n.toFixed(2)).join(' ')).join('L') + 'Z', tags = [];
    if (o.max) for (const s of list) if (s.max > s.tx) {
      const c = contour(sc, s, on(s), { ...o, max: true });
      if (c) el('path', { d: d(c), class: 'fp-max' }, g);
    }
    for (const s of list) {
      const c = contour(sc, s, on(s), { ...o, max: false });
      if (!c) continue;
      const id = `fpg${++gid}`, color = chColor(s.channel), far = s.f !== hereFloor;
      if (!far) {   // ไล่สีจางออกจากตัว AP
        const gr = el('radialGradient', { id }, g);
        for (const [at, op] of [[0, .3], [.65, .13], [1, .05]]) el('stop', { offset: at, 'stop-color': color, 'stop-opacity': op }, gr);
      }
      el('path', { d: d(c), class: 'fp-cover' + (far ? ' far' : ''), style: `--ch:${color}` + (far ? '' : `;fill:url(#${id})`) }, g);
      const top = c.map(f).reduce((a, b) => b[1] < a[1] ? b : a);
      tags.push([top[0], top[1] + 4 * k, String(s.channel), color]);
    }
    return tags;
  }
  /** เลขช่องบนขอบรัศมี — ข้ามป้ายที่จะทับป้ายอื่นหรือทับตัว AP */
  function chTags(g, tags, k, busy) {
    const used = busy.map(([x, y]) => [x, y, 15 * k, 15 * k]);
    for (const [x, y0, t, color] of tags) {
      const y = Math.max(10 * k, y0 - 4 * k), w = (t.length * 3.3 + 6) * k, h = 8 * k;
      if (used.some(u => Math.abs(u[0] - x) < u[2] + w && Math.abs(u[1] - y) < u[3] + h)) continue;
      used.push([x, y, w, h]);
      const m = el('g', { class: 'fp-chtag', style: `--ch:${color}` }, g);
      el('rect', { x: x - w, y: y - h, width: 2 * w, height: 2 * h, rx: h }, m);
      el('text', { x, y: y + 3.7 * k, 'font-size': 10.5 * k }, m).textContent = t;
    }
  }
  /** ป้ายชื่อ AP ที่ชี้หรือเลือก อยู่บนสุดของภาพ (node = สัญลักษณ์ AP) */
  function tip(sv, node, name, sub, cls) {
    sv.querySelector('.fp-tip.' + cls)?.remove();
    const at = node && /translate\((\S+) (\S+)\)/.exec(node.getAttribute('transform'));
    if (!at) return;
    const vb = sv.viewBox.baseVal, k = vb.width / (sv.clientWidth || vb.width), g = el('g', { class: 'fp-tip ' + cls }, sv), r = el('rect', { rx: 8 }, g);
    const t = [[name, 12.5, 'n'], [sub, 11, 's']].map(([s, z, c], i) => { const e = el('text', { y: i * 16 + 18, x: 10, 'font-size': z, class: c }, g); e.textContent = s; return e; });
    const w = Math.max(...t.map(e => e.getComputedTextLength())) + 20, h = 43;
    r.setAttribute('width', w); r.setAttribute('height', h);
    const up = +at[2] - (24 + h) * k, x = Math.min(vb.width - (w + 4) * k, Math.max(4 * k, +at[1] - w * k / 2));
    g.setAttribute('transform', `translate(${x} ${up > 4 * k ? up : +at[2] + 26 * k}) scale(${k})`);
  }
  const tipOf = (sv, mac, cls) => {
    const n = mac && sv.querySelector(`[data-mac="${CSS.escape(mac)}"],[data-smac="${CSS.escape(mac)}"]`), a = n && shown().find(a => a.mac === mac), i = ap(mac);
    tip(sv, a ? n : null, i?.name || mac, a ? `ชั้น ${fno(a)} · ช่อง ${chans(i)}` : '', cls);
  };
  function channels() {
    const here = new Set([planId, ...scene().ids]), m = new Map(), item = (color, text) => { const s = h('span'), i = h('i'); i.style.background = color; s.append(i, text); return s; };
    for (const a of shown()) if (here.has(a.plan_id)) { const i = ap(a.mac), c = i.online && i.radios?.[set('band')]?.channel; if (c) m.set(c, (m.get(c) || 0) + 1); }
    $('[data-fp-chans]').replaceChildren(h('b', '', FpRf.BANDS[set('band')].label), ...[...m].sort((a, b) => a[0] - b[0]).map(([c, n]) => item(chColor(c), `ช่อง ${c} (${n} ตัว)`)),
      m.size ? item('#cbd5e1', 'ถ้าส่ง Tx 100%') : h('span', '', 'ยังไม่มี AP ออนไลน์ที่ส่งคลื่นนี้'));
  }
  /** % ของพื้นที่ (เฉพาะในห้อง/ทางเดินถ้าวาดไว้) ที่สัญญาณถึงระดับที่เลือก */
  function coverage() {
    const p = plan(), sc = p.width_m && scene(), src = sc ? sources(sc, new Set([p.id])).filter(s => !only || s.f === only.f) : [], lv = only?.f ?? p.floor;
    if (!src.length) return null;
    const o = { wall: opts().wall, slab: true, env: set('env') }, z = (sc.floors.find(f => f.f === lv) || FpRf.floorOf(sc, p)).z0 + FpRf.RX, nx = 60, ny = Math.max(6, Math.round(nx * p.height_m / p.width_m)), thr = +set('thr');
    const rooms = p.layout.rooms.filter(r => r.k !== 'open'), far = src.map(s => FpRf.reach(s, thr, o));
    const own = src.map((s, n) => o.wall ? { ...sc, walls: FpRf.near(sc.walls, s, far[n], [Math.min(s.z, z), Math.max(s.z, z)]) } : sc);
    let all = 0, hit = 0;
    for (let i = 0; i < nx; i++) for (let j = 0; j < ny; j++) {
      const u = (i + .5) / nx, v = (j + .5) / ny;
      if (rooms.length && !rooms.some(r => inside(r.p, u, v))) continue;
      all++;
      const x = u * p.width_m, y = v * p.height_m;
      if (src.some((s, n) => Math.hypot(x - s.x, y - s.y) <= far[n] && FpRf.rssi(own[n], s, x, y, z, o) >= thr)) hit++;
    }
    return all ? Math.round(100 * hit / all) : null;
  }

  // ---------- ห้องและจุดติดตั้ง
  const ROOM = { room: 'ห้อง', corridor: 'ทางเดิน/ระเบียง', stair: 'บันได', building: 'อาคาร', open: 'พื้นที่โล่ง' };
  const PLACE = { room: 'ในห้อง', corridor: 'ระเบียง/ทางเดินหน้าห้อง', outdoor: 'นอกอาคาร' };
  const DIRS = ['ด้านบน', 'มุมขวาบน', 'ด้านขวา', 'มุมขวาล่าง', 'ด้านล่าง', 'มุมซ้ายล่าง', 'ด้านซ้าย', 'มุมซ้ายบน'];
  function inside(p, x, y) {
    let c = false;
    for (let i = 0, j = p.length - 1; i < p.length; j = i++) if ((p[i][1] > y) !== (p[j][1] > y) && x < (p[j][0] - p[i][0]) * (y - p[i][1]) / (p[j][1] - p[i][1]) + p[i][0]) c = !c;
    return c;
  }
  const area = p => Math.abs(p.reduce((s, a, i) => { const b = p[(i + 1) % p.length]; return s + a[0] * b[1] - b[0] * a[1]; }, 0));
  const roomAt = (p, x, y) => p.layout.rooms.filter(r => inside(r.p, x, y)).sort((a, b) => area(a.p) - area(b.p))[0] || null;
  const placeOf = (p, a) => a.place || { corridor: 'corridor', room: 'room' }[roomAt(p, a.x, a.y)?.k] || '';
  const installText = (p, a) => [a.floor != null && a.floor !== p.floor ? 'ชั้น ' + a.floor : '', roomAt(p, a.x, a.y)?.n, PLACE[placeOf(p, a)], a.mount === 'wall' ? 'ติดผนัง' : 'ติดเพดาน'].filter(Boolean).join(' · ');

  function drawRooms(g, p, k, HH, edit) {
    const P = q => [q[0] * W, q[1] * HH];
    p.layout.rooms.forEach((r, i) => {
      const on = edit && ed.sel?.k === 'room' && ed.sel.i === i;
      el('polygon', { points: r.p.map(q => P(q).join()).join(' '), class: `fp-room ${r.k} m-${r.m}` + (on ? ' on' : ''), ...(edit ? { 'data-room': i } : {}) }, g);
    });
    p.layout.walls.forEach((w, i) => {
      const [a, b] = w.p.map(P), on = edit && ed.sel?.k === 'wall' && ed.sel.i === i, at = { x1: a[0], y1: a[1], x2: b[0], y2: b[1] };
      el('line', { ...at, class: `fp-wall m-${w.m}` + (on ? ' on' : '') }, g);
      if (edit) el('line', { ...at, class: 'fp-wallhit', 'stroke-width': 14 * k, 'data-wall': i }, g);
    });
    for (const r of p.layout.rooms) {
      if (!r.n) continue;
      const q = r.p.map(P), xs = q.map(a => a[0]), ys = q.map(a => a[1]), w = Math.max(...xs) - Math.min(...xs), top = Math.min(...ys), hh = Math.max(...ys) - top;
      const size = Math.min(12 * k, w / Math.max(3, r.n.length * .56), hh * .7);      // ย่อให้พอดีห้อง เล็กเกินอ่านไม่ได้ก็ไม่วาด
      if (size < 6 * k && !edit) continue;
      label(g, xs.reduce((a, b) => a + b, 0) / q.length, top + hh * .24 + size * .5, r.n, Math.max(size, 6 * k), 'room');
    }
  }

  // ---------- แก้ไขห้อง/ผนัง (บันทึกอัตโนมัติ)
  let ed = null, edDrag = null, saveT = 0, saveId = 0;      // ed: {tool:'select'|'room'|'wall', sel:{k,i}|null, hist:[]}
  const snap = () => { ed.hist.push(JSON.stringify(plan().layout)); if (ed.hist.length > 60) ed.hist.shift(); };
  function changed(rebuild = true) { rev++; saveId = planId; clearTimeout(saveT); saveT = setTimeout(flush, 500); draw(); if (rebuild) edPanel(); }
  async function flush() {
    clearTimeout(saveT);
    const p = data?.plans.find(p => p.id === saveId); saveId = 0;
    if (!p) return;
    status.className = 'small muted fp-status'; status.textContent = 'กำลังบันทึก…';
    let r; try { r = await post('planlayout', { id: p.id, layout: JSON.stringify(p.layout) }); } catch (e) { r = { ok: false, message: e.message }; }
    if (!r.ok) status.className = 'small errtext fp-status';
    status.textContent = r.ok ? 'บันทึกแล้ว' : 'บันทึกไม่ได้: ' + r.message;
  }
  const links0 = new WeakMap(), linkKey = () => JSON.stringify(data.plans.map(p => p.layout.links || []));      // ตำแหน่งอาคารที่ผลวิเคราะห์ปัจจุบันใช้
  function editRooms(on, tool = 'select') {
    if (!on) Promise.resolve(saveId ? flush() : null).then(() => { if (data && !ed && links0.has(data) && links0.get(data) !== linkKey()) call('plandata', {}, 'กำลังวิเคราะห์…'); });
    if (on) setTab('plan');
    ed = on ? { tool, sel: null, hist: [] } : null; edDrag = null; sel = null; mode = null;
    $('[data-fp-hint]').hidden = true; svg.classList.remove('picking');
    const b = $('[data-fp-rooms]');
    if (b) { b.setAttribute('aria-pressed', !!on); b.textContent = on ? (tool === 'link' ? 'วางอาคารเสร็จแล้ว' : 'แก้ไขห้องเสร็จแล้ว') : 'แก้ไขห้อง'; b.classList.toggle('sec', !on); }
    if ($('[data-fp-links]')) $('[data-fp-links]').hidden = !isSite(plan()) || !buildings().length || (on && tool === 'link');
    $('[data-fp-ed]').hidden = !on; $('[data-fp-unplaced]').hidden = !!on; layout();
    if (data && plan()) { if (on) edPanel(); side(); list(); draw(); if (!on) { stats(); table(); } }
  }
  const button = (text, cls, fn) => { const b = h('button', cls, text); b.type = 'button'; b.onclick = fn; return b; };
  function select(label, items, value, fn) {
    const l = h('label', '', label), s = h('select');
    for (const [v, t] of items) s.append(new Option(t, v, false, String(v) === String(value)));
    s.onchange = () => fn(s.value); l.append(s); return l;
  }
  function edPanel(focus) {
    if (ed.plan !== planId) { ed.plan = planId; ed.hist = []; ed.sel = null; }      // ประวัติเลิกทำเป็นของแปลนเดียว ห้ามข้ามแปลน
    if (ed.tool === 'link') { if (isSite(plan())) { linkPanel(); return; } ed.tool = 'select'; }
    const box = $('[data-fp-ed]'), L = plan().layout, s = ed.sel, it = s && (s.k === 'room' ? L.rooms : L.walls)[s.i], keep = box.querySelector('.fp-rooms')?.scrollTop || 0;
    const tools = h('div', 'fp-seg');
    for (const [t, n] of [['select', 'เลือก/ขยับ'], ['room', 'เพิ่มห้อง'], ['wall', 'เพิ่มผนัง']]) {
      const b = button(n, '', () => { ed.tool = t; ed.sel = null; edPanel(); draw(); }); b.setAttribute('aria-pressed', ed.tool === t); tools.append(b);
    }
    const tip = { select: 'คลิกห้องเพื่อเลือก ลากเพื่อย้าย ลากจุดมุมเพื่อปรับขนาด', room: 'ลากบนแปลนจากมุมหนึ่งไปมุมตรงข้าม', wall: 'ลากบนแปลนจากหัวถึงท้ายผนัง' }[ed.tool];
    box.replaceChildren(h('b', '', 'ห้องและผนัง'), tools, h('p', 'small muted', tip));
    if (it) {
      const f = h('div', 'fp-edsel'), mats = Object.entries(FpRf.WALL).map(([k, v]) => [k, v[0] + (v[1] ? ` (−${v[1]}/−${v[2]} dB)` : '')]);
      if (s.k === 'room') {
        const l = h('label', '', 'ชื่อห้อง'), i = h('input'); i.value = it.n; i.maxLength = 80; i.placeholder = 'เช่น 733 หรือ งานสื่อ';
        i.onfocus = snap; i.oninput = () => { it.n = i.value; const o = box.querySelector(`[data-ri="${s.i}"]`); if (o) o.value = i.value; changed(false); };
        l.append(i); f.append(l, select('ชนิดพื้นที่', Object.entries(ROOM), it.k, v => { snap(); it.k = v; if (v === 'open' || v === 'corridor') it.m = 'none'; changed(); }));
        if (focus) setTimeout(() => i.focus());
      }
      f.append(select(s.k === 'room' ? 'ผนังรอบห้อง' : 'วัสดุผนัง', mats, it.m, v => { snap(); it.m = v; changed(); }), button(s.k === 'room' ? 'ลบห้องนี้' : 'ลบผนังนี้', 'btn sm danger', edDelete));
      box.append(f);
    }
    const undo = button('เลิกทำ', 'btn sm sec', edUndo); undo.disabled = !ed.hist.length; box.append(undo);
    const others = data.plans.filter(p => p.id !== planId && p.layout.rooms.length + p.layout.walls.length);
    if (others.length && !L.rooms.length) box.append(select('คัดลอกห้องจากแปลนอื่น', [['', 'เลือกแปลน…'], ...others.map(p => [p.id, p.name])], '', v => { if (v) copyFrom(others.find(p => p.id === +v)); }));
    if (!L.rooms.length) return;
    const ul = h('div', 'fp-rooms');
    L.rooms.forEach((r, i) => {
      const inp = h('input'); inp.value = r.n; inp.maxLength = 80; inp.placeholder = 'ยังไม่มีชื่อ'; inp.dataset.ri = i; inp.setAttribute('aria-label', 'ชื่อห้องที่ ' + (i + 1));
      const me = s?.k === 'room' && s.i === i;
      if (me) inp.className = 'on';
      inp.onfocus = () => { if (me) { snap(); return; } ed.sel = { k: 'room', i }; ed.tool = 'select'; edPanel(); draw(); box.querySelector(`[data-ri="${i}"]`).focus(); };
      inp.oninput = () => { r.n = inp.value; const o = box.querySelector('.fp-edsel input'); if (o) o.value = inp.value; changed(false); };
      ul.append(inp);
    });
    box.append(h('b', 'small fp-rh', `รายชื่อห้อง (${L.rooms.length})`), ul); ul.scrollTop = keep;
  }
  function copyFrom(src) {   // ตำแหน่งเทียบเป็นเมตรจากมุมซ้ายบน เพราะแต่ละชั้นอาจกว้างไม่เท่ากัน
    const p = plan(), fx = p.width_m && src.width_m ? src.width_m / p.width_m : 1, fy = p.height_m && src.height_m ? src.height_m / p.height_m : 1;
    snap(); const L = { ...JSON.parse(JSON.stringify(src.layout)), links: p.layout.links || [] };
    for (const q of [...L.rooms, ...L.walls]) q.p = q.p.map(([x, y]) => [Math.min(1, x * fx), Math.min(1, y * fy)]);
    p.layout = L; changed();
  }
  // ---------- วางอาคารบนผังบริเวณ
  const buildings = () => [...new Set(data.plans.filter(p => p.building && p.width_m).map(p => p.building))];
  const placedAt = b => data.plans.find(p => links(p).some(l => l.b === b));
  const waiting = () => buildings().filter(b => !placedAt(b));
  function autoLinks() {      // เฉพาะที่จับคู่ชื่อได้ ที่เหลือให้วางเอง
    const p = plan(), add = waiting().map(b => FpSite.auto(b, bplans(b), p)).filter(Boolean), left = waiting().length - add.length;
    if (add.length) { snap(); p.layout.links = links(p).concat(add); }
    ed.note = add.length ? `วางให้แล้ว ${add.length} อาคาร ตรวจตำแหน่งก่อน ถ้าไม่ตรงให้ลากหรือหมุน` + (left ? ` · อีก ${left} อาคารชื่อไม่ตรงกับบนผัง ต้องวางเอง` : '') : 'จับคู่ชื่ออาคารกับบนผังไม่ได้ ให้กดวางทีละอาคารแล้วลากไปตำแหน่งจริง';
    if (add.length) changed(); else edPanel();
  }
  /** หมุนรอบกลางอาคาร */
  function turnLink(l, r) { const p = plan(), c = FpSite.centre(bplans(l.b)); Object.assign(l, FpSite.link(l.b, p, r, c, FpSite.to(l, p, ...c))); }
  function linkPanel() {
    if (ed.plan !== planId) { ed.plan = planId; ed.hist = []; ed.sel = null; }
    const box = $('[data-fp-ed]'), p = plan(), L = links(p), cur = ed.sel?.k === 'link' ? L[ed.sel.i] : null, ul = h('div', 'fp-list');
    box.replaceChildren(h('b', '', 'วางอาคารบนผัง'), h('p', 'small muted', 'ลากอาคารไปตำแหน่งจริง ลากจุดกลมเพื่อหมุน AP ในแปลนของอาคารจะตามไปด้วย'));
    if (ed.note) box.append(h('p', 'small', ed.note));
    if (waiting().length) box.append(button('วางให้อัตโนมัติทุกอาคาร', 'btn sm', autoLinks), ' ');
    const undo = button('เลิกทำ', 'btn sm sec', edUndo); undo.disabled = !ed.hist.length; box.append(undo);
    if (cur) {
      const f = h('div', 'fp-edsel'), w = h('div', 'fp-rotrow'), i = h('input'), go = r => { snap(); turnLink(cur, r); changed(); };
      Object.assign(i, { type: 'number', step: 1, min: -180, max: 180, value: cur.r }); i.setAttribute('aria-label', 'มุมหมุน (องศา)'); i.onchange = () => go(+i.value || 0);
      w.append(button('−5°', 'btn sm sec', () => go(cur.r - 5)), i, button('+5°', 'btn sm sec', () => go(cur.r + 5)), button('กลับด้าน', 'btn sm sec', () => go(cur.r + 180)));
      f.append(h('b', 'small', cur.b), w, button('เอาอาคารนี้ออกจากผัง', 'btn sm danger', edDelete)); box.append(f);
    }
    for (const b of buildings()) {
      const ids = new Set(bplans(b).map(q => q.id)), i = L.findIndex(l => l.b === b), at = placedAt(b), r = h('div', 'fp-row'), t = h('button', 'fp-item' + (cur && i === ed.sel.i ? ' on' : '')), n = h('span', 'nm', b);
      t.type = 'button'; t.disabled = i < 0; n.append(h('span', 'small muted', [`${ids.size} แปลน`, data.placed.filter(a => ids.has(a.plan_id)).length + ' AP', i >= 0 ? '' : at ? 'อยู่บน ' + at.name : 'ยังไม่วาง'].filter(Boolean).join(' · ')));
      t.append(h('span', 'dot ' + (i >= 0 ? 'ok' : 'mut')), n); t.onclick = () => { ed.sel = { k: 'link', i }; edPanel(); draw(); }; r.append(t);
      if (!at) r.append(button('วาง', 'btn sm sec', () => { const pl = bplans(b); snap(); p.layout.links = L.concat(FpSite.auto(b, pl, p) || FpSite.link(b, p, 0, FpSite.centre(pl), [p.width_m / 2, p.height_m / 2])); ed.sel = { k: 'link', i: L.length }; ed.note = ''; changed(); }));
      ul.append(r);
    }
    box.append(ul);
  }
  /** กรอบอาคารบนผังและจุดจับสำหรับหมุน */
  function drawLinks(g, p, k, HH) {
    links(p).forEach((l, i) => {
      const pl = bplans(l.b), on = ed.sel?.k === 'link' && ed.sel.i === i, P = (u, v) => { const [x, y] = FpSite.to(l, p, u, v); return [x / p.width_m * W, y / p.height_m * HH]; };
      if (!pl.length) return;
      const m = el('g', { class: 'fp-bld' + (on ? ' on' : ''), 'data-link': i }, g), c = P(...FpSite.centre(pl));
      for (const o of FpSite.outline(pl)) el('polygon', { points: o.map(q => P(...q).join()).join(' ') }, m);
      label(m, c[0], c[1], l.b.split(' · ')[0], 12 * k, '');
      if (!on) return;
      const t = l.r * Math.PI / 180, q = [c[0] + Math.sin(t) * 60 * k, c[1] - Math.cos(t) * 60 * k];
      el('line', { x1: c[0], y1: c[1], x2: q[0], y2: q[1], class: 'fp-rot', 'stroke-width': 1.5 * k }, g);
      el('circle', { cx: q[0], cy: q[1], r: 8 * k, 'stroke-width': 2 * k, class: 'fp-handle', 'data-rot': i }, g);
    });
  }
  function edDelete() { const L = plan().layout, s = ed.sel; if (!s) return; snap(); (s.k === 'room' ? L.rooms : s.k === 'link' ? L.links : L.walls).splice(s.i, 1); ed.sel = null; changed(); }
  function edUndo() {
    const now = JSON.stringify(plan().layout); let v;
    while ((v = ed.hist.pop()) === now);      // ข้ามสถานะที่ไม่ต่างจากตอนนี้ (คลิกช่องชื่อแต่ไม่ได้แก้)
    if (v) plan().layout = JSON.parse(v);
    ed.sel = null; changed();
  }
  /** ดูดเข้ามุม/แนวผนังที่อยู่ใกล้ (9 px) ยกเว้นรูปที่กำลังขยับ */
  function snapPt(x, y, skip) {
    const p = plan(), HH = H(p), k = W / (svg.clientWidth || W), segs = [];
    let best = 9 * k, out = null;
    p.layout.rooms.forEach(r => r !== skip && r.p.forEach((a, i) => segs.push([a, r.p[(i + 1) % r.p.length]]))); p.layout.walls.forEach(w => w !== skip && segs.push(w.p));
    for (const s of segs) for (const a of s) { const d = Math.hypot((a[0] - x) * W, (a[1] - y) * HH); if (d < best) { best = d; out = [...a]; } }
    if (!out) for (const [a, b] of segs) {
      const dx = (b[0] - a[0]) * W, dy = (b[1] - a[1]) * HH, t = Math.min(1, Math.max(0, ((x - a[0]) * W * dx + (y - a[1]) * HH * dy) / (dx * dx + dy * dy || 1)));
      const q = [a[0] + t * dx / W, a[1] + t * dy / HH], d = Math.hypot((q[0] - x) * W, (q[1] - y) * HH); if (d < best) { best = d; out = q; }
    }
    return out || [x, y];
  }
  const isRect = p => p.length === 4 && p.every((a, i) => { const b = p[(i + 1) % 4]; return Math.abs(a[0] - b[0]) < 1e-4 || Math.abs(a[1] - b[1]) < 1e-4; });
  function edDown(e) {
    if (e.button) return;
    const c = at(e), L = plan().layout, t = e.target, v = t.closest('[data-v]'), copy = it => JSON.parse(JSON.stringify(it.p));
    document.activeElement?.blur?.();
    if (ed.tool === 'link') {
      const r = t.closest('[data-rot]'), b = t.closest('[data-link]'), i = +(r || b)?.dataset[r ? 'rot' : 'link'];
      ed.sel = r || b ? { k: 'link', i } : null;
      if (ed.sel) edDrag = { k: r ? 'rot' : 'lmove', it: L.links[i], l0: { ...L.links[i] }, c };
      edPanel(); draw();
    } else if (ed.tool !== 'select') { const q = snapPt(c.x, c.y); edDrag = { k: 'new', a: q, b: q }; }
    else if (v) { const it = (ed.sel.k === 'room' ? L.rooms : L.walls)[ed.sel.i]; edDrag = { k: 'vertex', it, i: +v.dataset.v, p0: copy(it), rect: ed.sel.k === 'room' && isRect(it.p) }; }
    else {
      const w = t.closest('[data-wall]'), r = t.closest('[data-room]');
      ed.sel = w ? { k: 'wall', i: +w.dataset.wall } : r ? { k: 'room', i: +r.dataset.room } : null;
      if (ed.sel) { const it = (w ? L.walls : L.rooms)[ed.sel.i]; edDrag = { k: 'move', it, c, p0: copy(it) }; }
      edPanel(); draw();
    }
    if (edDrag) { edDrag.before = JSON.stringify(L); edDrag.x0 = e.clientX; edDrag.y0 = e.clientY; svg.setPointerCapture(e.pointerId); }
  }
  function edMove(e) {
    const d = edDrag;
    if (!d || (!d.moved && Math.hypot(e.clientX - d.x0, e.clientY - d.y0) < 4)) return;
    d.moved = true; const c = at(e);
    if (d.k === 'new') d.b = snapPt(c.x, c.y);
    else if (d.k === 'lmove') { d.it.x = d.l0.x + c.x - d.c.x; d.it.y = d.l0.y + c.y - d.c.y; }
    else if (d.k === 'rot') { const p = plan(), o = FpSite.to(d.it, p, ...FpSite.centre(bplans(d.it.b))); turnLink(d.it, Math.round(Math.atan2(c.x * p.width_m - o[0], o[1] - c.y * p.height_m) * 180 / Math.PI)); }
    else if (d.k === 'vertex') {
      const q = snapPt(c.x, c.y, d.it), P = d.p0.map(a => [...a]); P[d.i] = q;
      if (d.rect) for (const n of [(d.i + 1) % 4, (d.i + 3) % 4]) P[n] = Math.abs(d.p0[n][0] - d.p0[d.i][0]) < 1e-4 ? [q[0], d.p0[n][1]] : [d.p0[n][0], q[1]];
      d.it.p = P;
    } else {
      const xs = d.p0.map(a => a[0]), ys = d.p0.map(a => a[1]), cl = (v, a) => Math.min(1 - Math.max(...a), Math.max(-Math.min(...a), v));
      let dx = cl(c.x - d.c.x, xs), dy = cl(c.y - d.c.y, ys);
      for (const a of d.p0) { const q = snapPt(a[0] + dx, a[1] + dy, d.it), mx = q[0] - a[0] - dx, my = q[1] - a[1] - dy; if (mx || my) { dx = cl(dx + mx, xs); dy = cl(dy + my, ys); break; } }
      d.it.p = d.p0.map(a => [a[0] + dx, a[1] + dy]);
    }
    draw();
  }
  function edUp(cancel) {
    const d = edDrag, p = plan(), L = p.layout; edDrag = null;
    if (!d) return;
    if (!d.moved || cancel) { if (d.p0) d.it.p = d.p0; if (d.l0) Object.assign(d.it, d.l0); draw(); return; }
    if (d.k !== 'new') { ed.hist.push(d.before); changed(); return; }
    const { a, b } = d, w = Math.abs(a[0] - b[0]) * W, hh = Math.abs(a[1] - b[1]) * H(p), tiny = 8 * W / (svg.clientWidth || W);
    if (ed.tool === 'room' ? w < tiny || hh < tiny : Math.hypot(w, hh) < tiny) { draw(); return; }
    ed.hist.push(d.before);
    if (ed.tool === 'room') { L.rooms.push({ n: '', k: 'room', m: 'brick', p: [a, [b[0], a[1]], b, [a[0], b[1]]] }); ed.sel = { k: 'room', i: L.rooms.length - 1 }; ed.tool = 'select'; changed(false); edPanel(true); }
    else { L.walls.push({ m: 'brick', p: [a, b] }); ed.sel = { k: 'wall', i: L.walls.length - 1 }; changed(); }
  }

  // ---------- ภาพตัดแนวตั้ง
  let secZoom = 1;
  let cut = null;      // ตำแหน่งแนวตัด (เมตร) · null = กลางอาคาร · เลือก AP อยู่ = ตัดผ่าน AP ตัวนั้น
  function section() {
    const p = plan();
    if (!p.width_m) mini(null);
    if (!p.width_m) { $('[data-fp-secsvg]').replaceChildren(); $('[data-fp-secsvg]').style.width = '0'; $('[data-fp-cross]').replaceChildren(h('p', 'muted', 'แปลนนี้ยังไม่ได้ตั้งสเกล จึงยังแสดงสัญญาณแนวตั้งไม่ได้ กดตั้งสเกลก่อน')); return; }
    const sv = $('[data-fp-secsvg]'), axis = set('axis'), o = opts(), sc = scene(), X = axis === 'x', D = X ? p.height_m : p.width_m;
    const pls = sc.floors.map(f => f.plan).filter(q => q?.width_m);
    const inner = pls.some(q => q.layout.rooms.some(r => ['room', 'corridor', 'stair'].includes(r.k)));      // มีห้องแล้ว ไม่นับกรอบอาคารข้างเคียงเป็นขอบพื้น
    const ext = (i, dim) => { const v = pls.flatMap(q => q.layout.rooms.filter(r => r.k !== 'open' && !(inner && r.k === 'building')).flatMap(r => r.p.map(a => a[i] * q[dim]))); return v.length ? [Math.min(...v), Math.max(...v)] : [0, p[dim]]; };
    const eu = X ? ext(0, 'width_m') : ext(1, 'height_m'), ev = X ? ext(1, 'height_m') : ext(0, 'width_m');
    const pos = (x, y, q) => X ? [x * q.width_m, y * q.height_m] : [y * q.height_m, x * q.width_m];      // [ตามแนวที่แสดง, ตั้งฉาก]
    const me = sel && onHere(sel), mu = me && pos(me.x, me.y, p);
    const v = me ? mu[1] : Math.min(D, Math.max(0, cut ?? (ev[0] + ev[1]) / 2)), r = $('[data-fp-cut]');
    r.max = D; r.value = v; $('[data-fp-cutval]').textContent = fmt(v) + (me ? ' (ผ่าน AP ที่เลือก)' : '');
    // ช่วงที่แสดง: ทั้งอาคาร หรือ ±24 ม. รอบ AP ที่เลือก
    const u0 = me ? Math.max(eu[0] - 4, mu[0] - 24) : eu[0] - 4, u1 = me ? Math.min(eu[1] + 4, mu[0] + 24) : eu[1] + 4, w = Math.max(8, u1 - u0), zt = sc.top + 4;
    // อาคารเตี้ยแต่กว้างมากจะเหลือเป็นแถบบางอ่านไม่ออก จึงยืดเฉพาะแนวตั้งให้สูงอย่างน้อย MINH px (e = จำนวนเท่า)
    const box0 = sv.parentElement, cw = Math.max(box0.clientWidth || 900, 700), big = full() && box0.clientHeight > 200, MINH = big ? box0.clientHeight - 2 : Math.min(520, Math.max(340, innerHeight * .55));
    const flat = (zt + 1.2) / w, lim = big ? MINH : cw * .6, px = (flat * cw > lim ? lim / flat : cw) * secZoom;
    const e = Math.max(1, MINH / (px * flat)), hh = (zt + 1.2) * e, mid = box0.scrollWidth > box0.clientWidth ? (box0.scrollLeft + box0.clientWidth / 2) / box0.scrollWidth : .5;
    sv.setAttribute('viewBox', `0 0 ${w} ${hh}`);
    if (Math.abs(parseFloat(sv.style.width) - px) > 1 || !sv.style.width) { sv.style.width = px + 'px'; box0.scrollLeft = mid * px - box0.clientWidth / 2; }
    $('[data-fp-szval]').textContent = Math.round(secZoom * 100) + '%';
    $('[data-fp-vex]').textContent = e > 1.15 ? `ภาพยืดแนวตั้ง ${e.toFixed(e < 3 ? 1 : 0)} เท่าให้อ่านง่าย` : '';
    const k = w / px, Z = z => (zt - z) * e, g = document.createDocumentFragment(), F = q => [q[0] - u0, Z(q[1])];
    const src = sources(sc, sc.ids), tags = o.cover ? covers(g, sc, src, { axis, at: v }, o, F, k, curF()) : [];
    el('rect', { x: 0, y: Z(0), width: w, height: hh, class: 'fp-ground' }, g);
    for (const f of sc.floors) {
      const s = sc.slabs.find(b => b.z === f.z0);
      if (s) el('rect', { x: eu[0] - u0, y: Z(f.z0) - Math.max(.12 * e, 1.5 * k), width: eu[1] - eu[0], height: Math.max(.24 * e, 3 * k), class: 'fp-slab ' + s.m }, g);
      const fp = f.plan || f.ref;
      if (fp.width_m && o.rooms) for (const rm of fp.layout.rooms) {
        if (rm.k === 'open' || (!f.plan && rm.k !== 'building')) continue;
        const hit = [];
        rm.p.forEach((a, i) => { const b = rm.p[(i + 1) % rm.p.length], [a0, a1] = pos(a[0], a[1], fp), [b0, b1] = pos(b[0], b[1], fp); if ((a1 > v) !== (b1 > v)) hit.push(a0 + (b0 - a0) * (v - a1) / (b1 - a1)); });
        hit.sort((a, b) => a - b);
        for (let i = 0; i + 1 < hit.length; i += 2) {
          if (rm.m !== 'none') for (const n of [hit[i], hit[i + 1]]) el('line', { x1: n - u0, x2: n - u0, y1: Z(f.z0), y2: Z(f.z0 + f.h), class: 'fp-swall' }, g);
          if (rm.n && rm.n.length * 5.6 * k < hit[i + 1] - hit[i]) label(g, (hit[i] + hit[i + 1]) / 2 - u0, Z(f.z0) - 5 * k, rm.n, 10 * k, 'room');
        }
      }
    }
    el('line', { x1: eu[0] - u0, x2: eu[1] - u0, y1: Z(sc.top), y2: Z(sc.top), class: 'fp-roof', 'stroke-width': 2 * k }, g);
    // คู่ AP ต่างชั้นที่ช่องทับกันและยังได้ยินกัน (≥ −82 dBm)
    const ro = { wall: o.wall, slab: o.slab, env: set('env') }, pairs = [];
    for (let i = 0; i < src.length; i++) for (let j = i + 1; j < src.length; j++) {
      const a = src[i], b = src[j];
      if (a.f === b.f || !FpRf.clash(a, b)) continue;
      const s = Math.max(FpRf.rssi(sc, a, b.x, b.y, b.z, ro), FpRf.rssi(sc, b, a.x, a.y, a.z, ro));
      if (s >= -82) pairs.push({ a, b, s, d: Math.hypot(a.x - b.x, a.y - b.y, a.z - b.z) });
    }
    pairs.sort((a, b) => b.s - a.s);
    const uv = s => F([X ? s.x : s.y, s.z]);
    for (const q of pairs) { const [a, b] = [uv(q.a), uv(q.b)]; el('line', { x1: a[0], y1: a[1], x2: b[0], y2: b[1], class: 'fp-line ' + (q.s >= -67 ? 'bad' : 'warn'), 'stroke-width': 2 * k }, g); }
    chTags(g, tags, k, []);
    for (const f of sc.floors) label(g, 4 * k, Z(f.z0 + f.h / 2) + 4 * k, 'ชั้น ' + f.f + (f.plan || pls.length < 2 ? '' : ' (ไม่มีแปลน)'), 11 * k, 'fl' + (f.f === curF() ? ' on' : ''));
    for (const q of pls) for (const a of shown().filter(a => a.plan_id === q.id)) {
      const [u, d] = pos(a.x, a.y, q), near = Math.abs(d - v) <= 3 || a.mac === sel, i = ap(a.mac);
      if (u < u0 || u > u1) continue;
      const m = el('g', { class: 'fp-ap ' + level(a.mac) + (near ? '' : ' dim') + (a.mac === sel ? ' on' : ''), transform: `translate(${u - u0} ${Z(FpRf.floorOf(sc, q, a).z0 + FpRf.heightOf(q, a))})`, 'data-smac': a.mac }, g);
      el('circle', { r: 13 * k, class: 'hit' }, m);
      FpAp.side(m, FpAp.kind(i), k, a.mount === 'wall');
      if (near && o.names) label(m, 0, 17 * k, i.name.length > 18 ? i.name.slice(0, 17) + '…' : i.name, 10 * k, '');
      el('title', {}, m).textContent = `${i.name} · ชั้น ${fno(a)} · ช่อง ${chans(i)} · ${a.from ? a.from.name : installText(q, { ...a, floor: null })}`;
    }
    sv.replaceChildren(g);
    const cx = $('[data-fp-cross]'), wh = FpRf.BANDS[set('band')].label;
    if (pairs.length) {
      const ul = h('ul');
      for (const q of pairs.slice(0, 12)) { const li = h('li'); li.append(h('b', '', `${Math.round(q.s)} dBm`), ` ${ap(q.a.mac).name} (ชั้น ${q.a.f}) กับ ${ap(q.b.mac).name} (ชั้น ${q.b.f}) · ช่อง ${q.a.channel}${q.a.channel !== q.b.channel ? ' / ' + q.b.channel : ''} · ห่าง ${fmt(q.d)}`); ul.append(li); }
      cx.replaceChildren(h('p', '', `${wh}: ${pairs.length} คู่ต่างชั้นใช้ช่องทับกันและน่าจะได้ยินกัน (ยิ่งใกล้ 0 ยิ่งรบกวนมาก)` + (pairs.length > 12 ? ' แสดง 12 คู่แรก' : '')), ul);
    } else cx.replaceChildren(h('p', 'muted', sc.floors.length < 2 ? 'ตอนนี้ AP ทุกตัวอยู่ชั้นเดียวกัน ถ้าบางตัวอยู่ชั้นอื่น ให้คลิก AP แล้วเลือกชั้นที่ติดตั้ง หรือเพิ่มแปลนชั้นอื่นโดยใช้ชื่ออาคารเดียวกัน' : `${wh}: ไม่พบ AP ต่างชั้นที่ช่องทับกันและแรงพอจะรบกวนกัน`));
    for (const [t, x, c] of [['A', 12 * k, 'start'], ['B', w - 12 * k, 'end']]) el('text', { x, y: 18 * k, 'font-size': 13 * k, class: 'fp-ab ' + c }, sv).textContent = t === 'A' ? 'A ◂' : '▸ B';
    mini({ axis, v, u0, w });
  }
  /** แปลนย่อบอกว่าตัดตรงไหนและกำลังเห็นช่วงไหน · c = { axis, v, u0, w } หรือ null = ไม่มีภาพตัด */
  let miniAt = null;
  function mini(c) {
    const box = $('[data-fp-minibox]'), m = $('[data-fp-mini]'), p = plan(), g = document.createDocumentFragment(), HH = H(p);
    miniAt = c; box.hidden = !c || !opts().mini;
    if (box.hidden) return;
    const pw = Math.min((full() && innerHeight < 820 ? 90 : 150) * W / HH, box.clientWidth - 28, 460), k = W / pw, s = W / p.width_m, X = c.axis === 'x';
    m.setAttribute('viewBox', `0 0 ${W} ${HH}`); m.style.width = pw + 'px'; m.style.height = pw * HH / W + 'px';
    if (p.image_type) el('image', { href: `index.php?p=planimage&id=${p.id}&v=${p.ver}`, width: W, height: HH, preserveAspectRatio: 'none', class: 'fp-img' }, g);
    for (const r of p.layout.rooms) el('polygon', { points: r.p.map(q => [q[0] * W, q[1] * HH].join()).join(' '), class: `fp-room ${r.k} m-${r.m}` }, g);
    el('rect', { class: 'fp-view', 'data-fp-view': '' }, g);
    el('line', X ? { x1: 0, x2: W, y1: c.v * s, y2: c.v * s, class: 'fp-cutline' } : { y1: 0, y2: HH, x1: c.v * s, x2: c.v * s, class: 'fp-cutline' }, g);
    for (const a of shown()) if (a.plan_id === p.id) {
      const near = Math.abs((X ? a.y * p.height_m : a.x * p.width_m) - c.v) <= 3 || a.mac === sel;
      el('circle', { cx: a.x * W, cy: a.y * HH, r: (a.mac === sel ? 5.5 : near ? 4 : 2.5) * k, class: 'fp-pt' + (near ? '' : ' far') }, g);
    }
    for (const t of ['A', 'B']) { const e = el('g', { 'data-fp-end': t }, g); el('circle', { r: 8 * k }, e); el('text', { y: 3.8 * k, 'font-size': 11 * k }, e).textContent = t; }
    m.replaceChildren(g);
    $('[data-fp-minititle]').textContent = `${p.name} · แนวตัดที่ ${fmt(c.v)}`;
    miniView();
  }
  /** เลื่อนแถบบนแปลนย่อตามช่วงที่เห็นของภาพตัด (ภาพตัดซูมแล้วเลื่อนได้) */
  function miniView() {
    const m = $('[data-fp-mini]'), b = m.querySelector('[data-fp-view]'), c = miniAt, p = plan();
    if (!c || !b || !p?.width_m) return;
    const bx = $('[data-fp-secsvg]').parentElement, s = W / p.width_m, k = W / (parseFloat(m.style.width) || W), X = c.axis === 'x', end = (X ? p.width_m : p.height_m) * s, half = Math.max(3 * s, 4 * k);
    const at = f => Math.min(end, Math.max(0, (c.u0 + c.w * f) * s)), a = at(bx.scrollLeft / bx.scrollWidth), z = at((bx.scrollLeft + bx.clientWidth) / bx.scrollWidth), r = X ? { x: a, y: c.v * s - half, width: z - a, height: 2 * half } : { y: a, x: c.v * s - half, height: z - a, width: 2 * half };
    for (const n in r) b.setAttribute(n, r[n]);
    const side = Math.min(H(p) - 9 * k, Math.max(9 * k, c.v * s)), sx = Math.min(W - 9 * k, Math.max(9 * k, c.v * s));
    m.querySelectorAll('[data-fp-end]').forEach((e, i) => { const q = i ? z - 9 * k : a + 9 * k; e.setAttribute('transform', `translate(${X ? q : sx} ${X ? side : q})`); });
  }

  /** วาดผังใหม่ทั้งหมด — ขนาดจุดและตัวอักษรคงที่ตามจอ (k = หน่วยผังต่อ 1 px) */
  function draw() {
    const p = plan();
    if (!p || !$('[data-fp-main]').getClientRects().length) return;
    if (tab === 'an') return;
    if (tab === 'sec') { section(); return; }
    if (v3) { draw3(); return; }
    const HH = H(p), opt = opts(), busy = edDrag?.moved, bx = $('[data-fp-scroll]');
    svg.setAttribute('viewBox', `0 0 ${W} ${HH}`);
    svg.style.width = full() && bx.clientHeight > 100 ? Math.floor(Math.min(bx.clientWidth, (bx.clientHeight - 1) * W / HH) * zoom) + 'px' : zoom * 100 + '%';      // เต็มจอ = เห็นทั้งแปลนพอดีจอ
    $('[data-fp-zoomval]').textContent = Math.round(zoom * 100) + '%';
    const k = W / (svg.clientWidth || W), u = p.width_m ? W / p.width_m : 0;   // u = หน่วยผังต่อเมตร
    const focus = document.activeElement?.closest?.('[data-mac]')?.dataset.mac;
    const X = a => a.x * W, Y = a => a.y * HH;
    const g = document.createDocumentFragment();
    if (p.image_type) el('image', { href: `index.php?p=planimage&id=${p.id}&v=${p.ver}`, width: W, height: HH, preserveAspectRatio: 'none', class: 'fp-img' }, g);
    else {
      const step = [1, 5, 10, 50, 100, 500].find(s => p.width_m / s <= 40) || 1000;
      for (let x = step; x < p.width_m; x += step) el('line', { x1: x * u, x2: x * u, y1: 0, y2: HH, class: 'fp-grid' + (Math.round(x / step) % 5 ? '' : ' major') }, g);
      for (let y = step; y < p.height_m; y += step) el('line', { y1: y * u, y2: y * u, x1: 0, x2: W, class: 'fp-grid' + (Math.round(y / step) % 5 ? '' : ' major') }, g);
    }
    const here = shown().filter(a => a.plan_id === p.id && (!only || a.mac === sel || fno(a) === only.f)), multi = here.some(a => fno(a) !== p.floor), by = Object.fromEntries(here.map(a => [a.mac, a]));
    let tags = [];
    if (opt.cover && u && !busy) {
      const sc = scene(), ids = opt.ghost ? sc.ids : new Set([p.id]);
      const z = f => ({ z: sc.floors.find(x => x.f === f).z0 + FpRf.RX });
      tags = covers(g, sc, sources(sc, ids).filter(s => !only || s.plan !== p.id || s.mac === sel || s.f === only.f), s => z(s.plan === p.id ? s.f : p.floor), opt, q => [q[0] * u, q[1] * u], k, p.floor);
    }
    if (opt.rooms || ed) drawRooms(g, p, k, HH, !!ed && ed.tool !== 'link');
    if (ed?.tool === 'link') drawLinks(g, p, k, HH);
    if (opt.ghost && p.building) for (const o of data.plans.filter(o => o.id !== p.id && o.building === p.building && o.width_m && u)) {
      for (const a of data.placed.filter(a => a.plan_id === o.id)) {
        const x = a.x * o.width_m * u, y = a.y * o.height_m * u;
        if (x > W || y > HH) continue;
        el('circle', { cx: x, cy: y, r: 8 * k, class: 'fp-ghost', 'stroke-width': 1.5 * k }, g);
        label(g, x, y + 21 * k, (opt.names ? ap(a.mac).name + ' · ' : '') + `ชั้น ${fno(a)}`, 10 * k, 'ghost');
      }
    }
    chTags(g, tags, k, here.map(a => [X(a), Y(a)]));
    const line = (a, b, cls, txt) => {
      el('line', { x1: X(a), y1: Y(a), x2: X(b), y2: Y(b), class: 'fp-line ' + cls, 'stroke-width': 2 * k }, g);
      if (txt) label(g, (X(a) + X(b)) / 2, (Y(a) + Y(b)) / 2 + 4 * k, txt, 11 * k, 'dist');
    };
    if (opt.pairs && !drag && !ed) for (const q of data.analysis.problem_pairs) {
      const a = by[q.a_mac], b = by[q.b_mac];
      if (a && b && a.mac !== sel && b.mac !== sel) line(a, b, q.issues.near ? 'bad' : 'warn', here.length <= 12 || q.issues.near ? fmt(q.distance_m) : '');
    }
    if (sel && by[sel]) for (const n of neighbors(by[sel]).slice(0, 4)) line(by[sel], n, 'sel', fmt(n.d));
    for (const a of here) {
      const i = ap(a.mac), m = el('g', { class: 'fp-ap ' + level(a.mac) + (a.mac === sel ? ' on' : '') + (ed ? ' dim off' : ''), 'data-mac': a.mac, tabindex: 0, role: 'button', 'aria-label': `${i.name} ชั้น ${fno(a)} ช่อง ${chans(i)}`, transform: `translate(${X(a)} ${Y(a)})` }, g);
      el('circle', { r: 18 * k, class: 'hit' }, m);
      if (a.mount === 'wall') {   // ติดผนัง = ขีดหนาด้านหลัง + ลูกศรทิศที่หัน
        const az = a.azimuth ?? (u ? FpRf.autoAzimuth(scene(), fno(a), a.x * p.width_m, a.y * p.height_m) : null);
        if (az !== null) el('path', { d: 'M-6 -16L0 -24L6 -16Z', transform: `rotate(${az}) scale(${k})`, class: 'dir' }, m);
        el('path', { d: 'M-11 16H11', transform: `rotate(${az ?? 0}) scale(${k})`, class: 'back' }, m);
      }
      FpAp.flat(m, FpAp.kind(i), k);
      if (!opt.names) continue;
      label(m, 0, 27 * k, i.name.length > 24 ? i.name.slice(0, 23) + '…' : i.name, 11 * k, '');
      label(m, 0, 40 * k, (multi ? `ชั้น ${fno(a)} · ` : '') + chans(i), 10 * k, 'ch');
    }
    if (mode?.type === 'scale') mode.pts.forEach((a, n) => {
      el('circle', { cx: X(a), cy: Y(a), r: 5 * k, class: 'fp-pt' }, g);
      if (n) el('line', { x1: X(mode.pts[0]), y1: Y(mode.pts[0]), x2: X(a), y2: Y(a), class: 'fp-line sel', 'stroke-width': 2 * k }, g);
    });
    if (ed) {   // จุดจับของรูปที่เลือก และรูปที่กำลังลากใหม่
      const it = ed.sel && ed.sel.k !== 'link' ? (ed.sel.k === 'room' ? p.layout.rooms : p.layout.walls)[ed.sel.i] : null;
      it?.p.forEach((q, n) => el('circle', { cx: q[0] * W, cy: q[1] * HH, r: 7 * k, 'stroke-width': 2 * k, class: 'fp-handle', 'data-v': n }, g));
      if (edDrag?.k === 'new' && busy) {
        const { a, b } = edDrag;
        if (ed.tool === 'wall') el('line', { x1: a[0] * W, y1: a[1] * HH, x2: b[0] * W, y2: b[1] * HH, class: 'fp-wall on' }, g);
        else el('rect', { x: Math.min(a[0], b[0]) * W, y: Math.min(a[1], b[1]) * HH, width: Math.abs(a[0] - b[0]) * W, height: Math.abs(a[1] - b[1]) * HH, class: 'fp-room on' }, g);
        if (u) label(g, (a[0] + b[0]) / 2 * W, (a[1] + b[1]) / 2 * HH, ed.tool === 'wall' ? fmt(dist(p, { x: a[0], y: a[1] }, { x: b[0], y: b[1] })) : `${(Math.abs(a[0] - b[0]) * p.width_m).toFixed(1)} × ${fmt(Math.abs(a[1] - b[1]) * p.height_m)}`, 12 * k, 'dist');
      }
    }
    if (u) {   // ไม้บรรทัดมุมล่างซ้าย
      const m = [1, 2, 5, 10, 20, 50, 100, 200, 500, 1000].find(m => m * u / k >= 60) || 1000, x = 12 * k, y = HH - 12 * k;
      el('path', { d: `M${x} ${y - 5 * k}V${y}H${x + m * u}V${y - 5 * k}`, class: 'fp-ruler', 'stroke-width': 2 * k }, g);
      label(g, x + m * u / 2, y - 6 * k, m + ' ม.', 11 * k, 'dist');
    }
    svg.classList.toggle('drawing', !!ed && (ed.tool === 'room' || ed.tool === 'wall'));
    svg.replaceChildren(g);
    if (!opt.names && !ed) tipOf(svg, sel, 'sel');
    if (focus) svg.querySelector(`[data-mac="${CSS.escape(focus)}"]`)?.focus({ preventScroll: true });
  }
  function label(parent, x, y, text, size, cls) {
    el('text', { x, y, 'font-size': size, 'stroke-width': size / 3.5, class: 'fp-label ' + cls }, parent).textContent = text;
  }

  // ---------- มุมมอง 3 มิติ
  /** สลับแท็บ (ผู้เรียกสั่งวาดเอง) */
  function setTab(t) {
    if (t === tab) return;
    tab = t; v3 = t === '3d' ? view3 : null; if (t === 'plan' || t === '3d') lastMap = t;
    for (const b of $$('[data-fp-tab]')) b.setAttribute('aria-pressed', b.dataset.fpTab === t);
    for (const e of $$('[data-fp-only]')) e.hidden = !e.dataset.fpOnly.split(' ').includes(t);
    $('[data-fp-probe]').textContent = '';
    $('.fp-crit').open = t === 'an';
    if (!v3) { view3.stop(); $('[data-fp-zoomval]').textContent = Math.round(zoom * 100) + '%'; }
    layout();
  }
  /** แผงข้าง: ซ่อนได้เพื่อให้ผังกว้างขึ้น (เต็มจอเริ่มแบบซ่อน) · ซ่อนแล้วข้อมูลของ AP ที่เลือกยังลอยอยู่มุมผัง */
  const sideKey = () => full() ? 'side.full' : 'side', sideOn = () => (store.get(sideKey()) ?? (full() ? '0' : '1')) === '1';
  function layout() {
    $('.fp-work').classList.toggle('noside', tab !== 'an' && !ed && !sideOn());
    $('[data-fp-sidebtn]').textContent = sideOn() ? 'ซ่อนแผงข้าง' : 'แสดงแผงข้าง';
  }
  function setFull(on) {
    root.classList.toggle('full', on); document.body.classList.toggle('topo-maxed', on);
    $('[data-fp-full]').textContent = on ? 'ออกจากเต็มหน้าจอ' : 'เต็มหน้าจอ';
    layout();
    if (on) root.requestFullscreen?.().catch(() => {});      // เบราว์เซอร์ไม่อนุญาต = ยังขยายเต็มหน้าต่างด้วย CSS
    else if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    if (data && plan()) draw();
  }
  function draw3() {
    const p = plan(), box = $('[data-fp-3d]'), note = $('[data-fp-3note]');
    box.hidden = !p.width_m; note.hidden = !!p.width_m;
    $('[data-fp-zoomval]').textContent = Math.round(view3.zoomed * 100) + '%';
    if (!p.width_m) { view3.stop(); return; }
    const sc = scene(), o = opts(), cur = curF(), how = mode?.type === 'place' && set('show3') === 'all' ? 'below' : set('show3'), show = f => how === 'all' || f === cur || (how === 'below' && f < cur);
    // ชั้นที่ไม่มีแปลนของตัวเอง แสดงเป็นพื้นโล่งกับกรอบอาคารของแปลนที่ AP วางอยู่
    const bare = q => ({ ...q, bare: true, layout: { rooms: q.layout.rooms.filter(r => r.k === 'building'), walls: [] } });
    const floors = sc.floors.map(f => ({ ...f, plan: f.plan || bare(f.ref), show: show(f.f) })), seen = floors.filter(f => f.show && f.plan.width_m), ids = new Map(seen.map(f => [f.f, f]));
    const aps = shown().filter(a => sc.ids.has(a.plan_id) && ids.has(fno(a))).map(a => {
      const f = ids.get(fno(a)), q = data.plans.find(p => p.id === a.plan_id), i = ap(a.mac), x = a.x * q.width_m, y = a.y * q.height_m, height = FpRf.heightOf(q, a);
      return { mac: a.mac, lock: !!a.from, f: f.f, x, y, z: f.z0 + height, height, name: i.name, chans: chans(i), level: level(a.mac), kind: FpAp.kind(i), on: a.mac === sel, az: a.mount === 'wall' ? a.azimuth ?? FpRf.autoAzimuth(sc, f.f, x, y) ?? 0 : null };
    });
    const covers = [];
    if (o.cover) for (const s of sources(sc, sc.ids)) for (const f of ids.has(s.f) ? seen : []) {
      const own = f.f === s.f;
      if (!own && s.mac !== sel) continue;      // รัศมีที่ทะลุไปชั้นอื่น แสดงเฉพาะของ AP ที่เลือก
      for (const max of [true, false]) {
        if (max && (!own || !o.max || s.max <= s.tx)) continue;
        const c = contour(sc, s, { z: f.z0 + FpRf.RX }, { ...o, max });
        if (c) covers.push({ f: f.f, pts: c, color: max ? '#64748b' : chColor(s.channel), max, leak: !own });
      }
    }
    covers.sort((a, b) => b.max - a.max);
    const has = new Set(aps.map(a => a.mac)), lines = [];
    if (o.pairs && !view3.busy) for (const q of data.analysis.problem_pairs) if (has.has(q.a_mac) && has.has(q.b_mac) && q.a_mac !== sel && q.b_mac !== sel) lines.push({ a: q.a_mac, b: q.b_mac, cls: q.issues.near ? 'bad' : 'warn', text: q.issues.near ? fmt(q.distance_m) : '' });
    const me = sel && onHere(sel);
    if (me) for (const n of neighbors(me).slice(0, 4)) lines.push({ a: sel, b: n.mac, cls: 'sel', text: fmt(n.d) });
    view3.draw({ floors, walls: sc.walls, cur, aps, covers, lines, rooms: o.rooms, names: o.names, edit: canEdit, placing: mode?.type === 'place' });
  }
  const toPlan = q => { if (q.id !== planId) lvl = null; planId = q.id; store.set('plan.' + siteSel.value, planId); planSel.value = planId; };
  /** ตำแหน่งเมตรเดิมบนแปลนของอีกชั้น (แต่ละชั้นอาจกว้างไม่เท่ากัน) */
  const onPlan = (q, x, y) => ({ x: Math.min(1, Math.max(0, x / q.width_m)), y: Math.min(1, Math.max(0, y / q.height_m)) });
  function toFloor(mac, f) {
    const a = data.placed.find(p => p.mac === mac), p = data.plans.find(p => p.id === a.plan_id), own = planAt(p, f);
    if (f === fno(a)) return;
    clearTimeout(nudge);
    const q = own?.width_m && p.width_m ? own : p, n = q === p ? a : onPlan(q, a.x * p.width_m, a.y * p.height_m);      // ชั้นที่ไม่มีแปลน: อยู่บนแปลนเดิมแต่จำเลขชั้นไว้
    toPlan(q); sel = mac; place(mac, n.x, n.y, { floor: q.floor === f ? null : f });
  }
  let before = null;      // ตำแหน่งทั้งหมดก่อนเริ่มลากใน 3 มิติ
  const view3 = Fp3d($('[data-fp-3d]'), {
    zoomed: z => { $('[data-fp-zoomval]').textContent = Math.round(z * 100) + '%'; },
    select(mac) {
      const a = mac && data.placed.find(p => p.mac === mac);
      sel = a ? mac : null;
      if (a && a.plan_id !== planId && !locked(mac)) { toPlan({ id: a.plan_id }); render(); } else { draw(); side(); }
    },
    floor(f) { if (f !== curF()) pickFloor(f); },
    put: putAt,
    move(mac, to) {
      const a = data.placed.find(p => p.mac === mac), fl = scene().floors.find(f => f.f === to.f);
      if (!a || !fl || locked(mac)) return;
      const q = fl.plan?.width_m ? fl.plan : data.plans.find(p => p.id === a.plan_id);
      if (!before) { clearTimeout(nudge); before = { placed: data.placed.map(p => ({ ...p })), planId }; hold = scene().floors.map(f => f.f); }
      Object.assign(a, onPlan(q, to.x, to.y), { plan_id: q.id, floor: q.floor === to.f ? null : to.f });
      if (to.height === null) a.height_m = before.placed.find(p => p.mac === mac).height_m;
      else if (to.height !== undefined) { const std = FpRf.heightOf(q, { ...a, height_m: null }); a.height_m = Math.abs(to.height - std) < .25 ? null : to.height; }      // ใกล้ความสูงปกติ = ใช้ค่าปกติ
      sel = mac; if (q.id !== planId) toPlan(q);
      draw(); side();
    },
    drop(mac, cancel) {
      const b = before, a = data.placed.find(p => p.mac === mac); before = null; hold = [];
      if (!b || !a) return;
      if (cancel) { data.placed = b.placed; toPlan({ id: b.planId }); render(); return; }
      place(mac, a.x, a.y, { height_m: a.height_m, floor: a.floor }, b.placed);
    },
    nudge(mac, dx, dy) {
      if (locked(mac)) return;
      const a = data.placed.find(p => p.mac === mac), q = data.plans.find(p => p.id === a.plan_id);
      if (q.id !== planId) toPlan(q);
      sel = mac; Object.assign(a, onPlan(q, a.x * q.width_m + dx * .5, a.y * q.height_m + dy * .5));      // ครั้งละ 0.5 เมตร
      draw(); side(); clearTimeout(nudge); nudge = setTimeout(() => place(mac, a.x, a.y), 600);
    },
    step(mac, n) { if (locked(mac)) return; const f = fno(data.placed.find(p => p.mac === mac)) + n; if (scene().floors.some(x => x.f === f)) toFloor(mac, f); },
  });

  function putAt(x, y) { const mac = mode.mac, floor = lvl; lastLv = { plan: planId, f: floor }; sel = mac; setMode(null); place(mac, x, y, { floor }); }

  // ชี้หรือ Tab ไปที่ AP = เห็นชื่อ แม้ไม่ได้เปิดตัวเลือกแสดงชื่อ
  for (const sv of [svg, $('[data-fp-secsvg]'), $('[data-fp-3d] svg')]) {
    const on = e => { const m = e.target.closest('[data-mac],[data-smac]'), mac = m && (m.dataset.mac || m.dataset.smac); if (!drag && !ed && !e.buttons) tipOf(sv, opts().names || mac === sel ? null : mac, 'hov'); };
    sv.addEventListener('pointerover', on); sv.addEventListener('focusin', on);
    for (const t of ['pointerleave', 'focusout', 'pointerdown']) sv.addEventListener(t, () => sv.querySelector('.fp-tip.hov')?.remove());
  }

  // ---------- เมาส์/นิ้ว/คีย์บอร์ดบนผัง
  const at = e => { const r = svg.getBoundingClientRect(); return { x: Math.min(1, Math.max(0, (e.clientX - r.left) / r.width)), y: Math.min(1, Math.max(0, (e.clientY - r.top) / r.height)) }; };
  svg.addEventListener('pointerdown', e => {
    if (ed) { edDown(e); return; }
    const m = e.target.closest('[data-mac]');
    skipClick = false;
    if (!m || mode || e.button) return;
    const a = data.placed.find(p => p.mac === m.dataset.mac), c = at(e);
    drag = { mac: a.mac, dx: a.x - c.x, dy: a.y - c.y, x0: e.clientX, y0: e.clientY, from: { x: a.x, y: a.y }, moved: false };
    svg.setPointerCapture(e.pointerId);
  });
  svg.addEventListener('pointermove', e => {
    if (ed) { edMove(e); return; }
    if (!drag) probe(e);
    if (!drag || !canEdit || locked(drag.mac)) return;
    if (!drag.moved && Math.hypot(e.clientX - drag.x0, e.clientY - drag.y0) < 4) return;
    const c = at(e), a = data.placed.find(p => p.mac === drag.mac);
    if (!a) return;
    drag.moved = true; sel = drag.mac;
    a.x = Math.min(1, Math.max(0, c.x + drag.dx)); a.y = Math.min(1, Math.max(0, c.y + drag.dy));
    draw(); side();
  });
  const endDrag = cancel => {
    if (ed) { edUp(cancel); return; }
    if (!drag) return;
    const d = drag, a = data.placed.find(p => p.mac === d.mac); drag = null; skipClick = true;
    if (cancel && a) { Object.assign(a, d.from); draw(); side(); return; }
    sel = d.mac;
    if (d.moved && a) place(d.mac, a.x, a.y); else { draw(); side(); }
  };
  svg.addEventListener('pointerup', () => endDrag(false));
  svg.addEventListener('pointercancel', () => endDrag(true));
  /** สัญญาณที่แรงที่สุด ณ จุดที่ชี้ */
  let probeT = 0;
  function probe(e) {
    const c = at(e);
    cancelAnimationFrame(probeT);
    probeT = requestAnimationFrame(() => {
      const p = plan(), out = $('[data-fp-probe]');
      if (!p?.width_m) return;
      const sc = scene(), o = { wall: opts().wall, env: set('env') }, z = FpRf.floorOf(sc, p).z0 + FpRf.RX;
      const best = sources(sc, new Set([p.id])).map(s => [FpRf.rssi(sc, s, c.x * p.width_m, c.y * p.height_m, z, o), s]).sort((a, b) => b[0] - a[0])[0];
      out.textContent = best ? `จุดที่ชี้: ประมาณ ${Math.round(best[0])} dBm จาก ${ap(best[1].mac).name}` + (sc.floors.length > 1 ? ` (ที่ชั้น ${p.floor})` : '') : '';
    });
  }
  svg.addEventListener('pointerleave', () => { cancelAnimationFrame(probeT); $('[data-fp-probe]').textContent = ''; });
  let miniT = 0;
  const miniMove = e => {
    const p = plan(), r = $('[data-fp-mini]').getBoundingClientRect();
    if (!p?.width_m || !(e.buttons & 1)) return;
    cut = set('axis') === 'x' ? (e.clientY - r.top) / r.height * p.height_m : (e.clientX - r.left) / r.width * p.width_m;
    if (sel) { sel = null; side(); }
    cancelAnimationFrame(miniT); miniT = requestAnimationFrame(section);
  };
  $('[data-fp-mini]').addEventListener('pointerdown', e => { e.preventDefault(); try { e.currentTarget.setPointerCapture(e.pointerId); } catch {} miniMove(e); });
  $('[data-fp-mini]').addEventListener('pointermove', miniMove);
  $('[data-fp-secsvg]').parentElement.addEventListener('scroll', miniView, { passive: true });
  $('[data-fp-secsvg]').addEventListener('click', e => {
    const mac = e.target.closest('[data-smac]')?.dataset.smac, a = mac && data.placed.find(p => p.mac === mac);
    if (!a) { if (sel) { sel = null; draw(); side(); } return; }
    sel = mac;
    if (a.plan_id !== planId && !locked(mac)) { toPlan({ id: a.plan_id }); render(); } else { draw(); side(); }
  });
  svg.addEventListener('click', e => {
    if (ed) return;
    if (skipClick) { skipClick = false; return; }
    const c = at(e);
    if (mode?.type === 'place') { putAt(c.x, c.y); return; }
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
    if (!v || !canEdit || locked(mac)) return;
    e.preventDefault(); sel = mac;
    const s = p.width_m ? 0.5 / p.width_m : 0.005;   // ครั้งละ 0.5 เมตร
    a.x = Math.min(1, Math.max(0, a.x + v[0] * s)); a.y = Math.min(1, Math.max(0, a.y + v[1] * s * p.img_w / p.img_h));
    draw(); side(); clearTimeout(nudge); nudge = setTimeout(() => place(mac, a.x, a.y), 600);
  });
  document.addEventListener('keydown', e => {
    if (!ed || document.querySelector('dialog[open]') || e.target.closest?.('input, select, textarea')) return;
    if ((e.key === 'Delete' || e.key === 'Backspace') && ed.sel) { e.preventDefault(); edDelete(); }
    else if (e.key.toLowerCase() === 'z' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); edUndo(); }
    else if (e.key === 'Escape') { ed.sel = null; if (ed.tool !== 'link') ed.tool = 'select'; edPanel(); draw(); }
  });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && mode && !document.querySelector('dialog[open]')) { e.preventDefault(); setMode(null); } });

  // ---------- แถบเครื่องมือ
  siteSel.value = store.get('site') || siteSel.value;
  if (siteSel.selectedIndex < 0) siteSel.selectedIndex = 0;
  siteSel.addEventListener('change', () => { store.set('site', siteSel.value); loadSite(); });
  planSel.addEventListener('change', () => { if (saveId) flush(); if (ed) { ed.sel = null; ed.hist = []; } cut = null; planId = +planSel.value; store.set('plan.' + siteSel.value, planId); sel = null; zoom = 1; setMode(null); render(); });
  $('[data-fp-retry]').addEventListener('click', () => loadSite());
  $('[data-fp-refresh]').addEventListener('click', () => call('plandata', { fresh: 1 }, 'กำลังดึงข้อมูลจาก controller…'));
  $('[data-fp-links]')?.addEventListener('click', () => { if (ed) editRooms(false); editRooms(true, 'link'); if (!links(plan()).length) autoLinks(); });
  $('[data-fp-cancel]').addEventListener('click', () => setMode(null));
  $('[data-fp-lv]').addEventListener('change', e => pickFloor(+e.target.value));
  for (const b of $$('[data-fp-sz]')) b.addEventListener('click', () => { secZoom = Math.min(8, Math.max(1, secZoom * (b.dataset.fpSz > 0 ? 1.5 : 1 / 1.5))); section(); });
  $('[data-fp-fshow] select').addEventListener('change', e => { only = e.target.value === '' ? null : { plan: planId, f: +e.target.value }; stats(); draw(); });
  $('[data-fp-search]').addEventListener('input', () => data && list());
  for (const i of $$('[data-fp-opt]')) { const v = store.get('opt.' + i.dataset.fpOpt); if (v !== null) i.checked = v === '1'; i.addEventListener('change', () => { store.set('opt.' + i.dataset.fpOpt, i.checked ? '1' : '0'); if (data && plan()) { draw(); stats(); } }); }
  for (const i of $$('[data-fp-set]')) {
    const v = store.get('set.' + i.dataset.fpSet); if (v !== null && [...i.options].some(o => o.value === v)) i.value = v;
    i.addEventListener('change', () => { store.set('set.' + i.dataset.fpSet, i.value); if (i.dataset.fpSet === 'axis') cut = null; if (data && plan()) { stats(); channels(); draw(); } });
  }
  $('[data-fp-cut]').addEventListener('input', e => { cut = +e.target.value; if (sel) { sel = null; side(); } draw(); });
  for (const i of $$('[data-fp-crit]')) { i.value = store.get('crit.' + i.dataset.fpCrit) || ''; i.addEventListener('change', () => { store.set('crit.' + i.dataset.fpCrit, i.value); call('plandata', {}, 'กำลังวิเคราะห์…'); }); }
  for (const b of $$('[data-fp-zoom]')) b.addEventListener('click', () => { if (v3) { v3.zoom(+b.dataset.fpZoom); return; } const bx = $('[data-fp-scroll]'), cx = (bx.scrollLeft + bx.clientWidth / 2) / bx.scrollWidth, cy = (bx.scrollTop + bx.clientHeight / 2) / bx.scrollHeight;
    zoom = Math.min(5, Math.max(1, zoom + b.dataset.fpZoom * 0.5)); draw();
    bx.scrollLeft = cx * bx.scrollWidth - bx.clientWidth / 2; bx.scrollTop = cy * bx.scrollHeight - bx.clientHeight / 2;      // คงจุดกลางจอเดิม
  });
  const ro = new ResizeObserver(() => data && plan() && !drag && !v3 && draw()); ro.observe($('[data-fp-scroll]')); ro.observe($('[data-fp-secsvg]').parentElement);
  for (const b of $$('[data-fp-tab]')) b.addEventListener('click', () => {
    const t = b.dataset.fpTab; store.set('tab', t);
    if (t !== 'plan' && ed) editRooms(false);
    if (mode && (t !== 'plan' && mode.type === 'scale' || t === 'sec' || t === 'an')) setMode(null);
    setTab(t); if (data && plan()) { setMode(mode); side(); }
  });
  $('[data-fp-sidebtn]').addEventListener('click', () => { store.set(sideKey(), sideOn() ? '0' : '1'); layout(); if (data && plan()) draw(); });
  $('[data-fp-full]').addEventListener('click', () => setFull(!full()));
  document.addEventListener('fullscreenchange', () => { if (full() && !document.fullscreenElement) setFull(false); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && full() && !document.fullscreenElement && !e.defaultPrevented && !mode && !ed && !document.querySelector('dialog[open]')) setFull(false); });
  for (const b of $$('[data-fp-cam]')) b.addEventListener('click', () => ({ left: () => view3.turn(-1), right: () => view3.turn(1), top: () => view3.top(), reset: () => view3.reset() })[b.dataset.fpCam]());
  const gap = $('[data-fp-gap]'); gap.value = store.get('gap') ?? gap.value; view3.gap(+gap.value);
  gap.addEventListener('input', () => { store.set('gap', gap.value); view3.gap(+gap.value); });
  layout(); if (['3d', 'sec', 'an'].includes(store.get('tab'))) setTab(store.get('tab'));

  // ---------- ฟอร์มแปลน
  if (canEdit) {
    const dlg = $('[data-fp-dlg]'), form = $('[data-fp-form]'), err = $('[data-fp-err]'), sdlg = $('[data-fp-sdlg]'), sform = $('[data-fp-sform]');
    const syncBlank = () => { $('[data-fp-hm]').hidden = form.file.files.length > 0 || (!!form.elements.id.value && !!plan()?.image_type); };
    const open = p => {
      form.reset(); err.hidden = true;
      form.elements.id.value = p ? p.id : '';
      const last = data?.plans.at(-1);
      if (p) for (const k of ['name', 'building', 'floor', 'floor_height', 'width_m', 'height_m', 'slab']) form.elements[k].value = p[k] ?? '';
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
        for (const k of ['id', 'name', 'building', 'floor', 'floor_height', 'width_m', 'height_m', 'slab']) d[k] = form.elements[k].value;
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
    $('[data-fp-rooms]').addEventListener('click', () => editRooms(!ed));
    sdlg.addEventListener('close', () => mode?.type === 'scale' && setMode(null));
    sform.addEventListener('submit', async e => {
      e.preventDefault();
      const p = plan(), [a, b] = mode.pts, f = Math.hypot(a.x - b.x, (a.y - b.y) * p.img_h / p.img_w);   // สัดส่วนของความกว้างแปลน
      const r = f < 0.005 ? { ok: false, message: 'สองจุดใกล้กันเกินไป — ยกเลิกแล้วเลือกจุดใหม่' } : await call('planscale', { id: p.id, width_m: +sform.m.value / f }, 'กำลังตั้งสเกล…');
      if (r.ok) sdlg.close(); else { $('[data-fp-serr]').textContent = r.message; $('[data-fp-serr]').hidden = false; }
    });
  }

  // ---------- เชื่อม site ของ Omada
  if (canEdit) {
    const dlg = $('[data-fp-odlg]'), box = $('[data-fp-olist]'), err = $('[data-fp-oerr]'), go = $('[data-fp-osubmit]');
    const fail = t => { err.textContent = t; err.hidden = !t; };
    let sites = [];
    $('[data-fp-omada]').addEventListener('click', async () => {
      const site = siteSel.value;
      sites = []; fail(''); go.disabled = true; box.replaceChildren(h('p', 'muted', 'กำลังโหลดรายการ site…')); dlg.showModal();
      let r; try { r = await post('planomada', { site }); } catch (e) { r = { ok: false, message: e.message }; }
      if (!r.ok) { box.replaceChildren(); fail(r.message); return; }
      sites = r.sites; go.disabled = !sites.length; fail(r.errors.join(' · '));
      box.replaceChildren(...sites.map((s, n) => { const l = h('label', 'check'), i = h('input'); i.type = 'checkbox'; i.checked = s.on; i.value = n; l.append(i, ` ${s.name} (${s.controller})`); return l; }),
        ...(sites.length || r.errors.length ? [] : [h('p', 'muted', 'ยังไม่ได้ตั้งค่า Omada controller เพิ่มได้ที่แท็บ อุปกรณ์เครือข่าย')]));
    });
    $('[data-fp-oform]').addEventListener('submit', async e => {
      e.preventDefault(); go.disabled = true; fail('');
      const links = [...box.querySelectorAll('input:checked')].map(i => ({ controller: sites[i.value].controller, omada_site: sites[i.value].omada_site }));
      const r = await call('planomada', { links: JSON.stringify(links) }, 'กำลังดึง AP ของ Omada…');
      go.disabled = false; if (r.ok) dlg.close(); else fail(r.message);
    });
  }

  // ---------- นำเข้า/ส่งออก — ไฟล์ชุด: {format:'ap-floorplan', version:1, plans:[{…แปลน, image:base64, layout, aps:[{name, mac, x, y, …}]}]}
  const norm = s => String(s || '').trim().replace(/\s+/g, ' ').toLowerCase();
  const b64blob = (s, type) => new Blob([Uint8Array.from(atob(s), c => c.charCodeAt(0))], { type });
  const toB64 = blob => new Promise((ok, no) => { const r = new FileReader(); r.onload = () => ok(r.result.split(',')[1]); r.onerror = () => no(new Error('อ่านรูปไม่ได้')); r.readAsDataURL(blob); });

  $('[data-fp-export]').addEventListener('click', async e => {
    const btn = e.currentTarget; btn.disabled = true;
    try {
      if (saveId) await flush();
      const plans = [];
      for (const p of data.plans) {
        const o = { name: p.name, building: p.building, floor: p.floor, floor_height: p.floor_height, width_m: p.width_m, height_m: p.height_m, slab: p.slab, layout: p.layout, image_type: p.image_type, image: '' };
        if (p.image_type) { const r = await fetch(`index.php?p=planimage&id=${p.id}&v=${p.ver}`); if (!r.ok) throw new Error('โหลดรูปแปลน ' + p.name + ' ไม่ได้'); o.image = await toB64(await r.blob()); }
        o.aps = data.placed.filter(a => a.plan_id === p.id).map(({ plan_id, ...a }) => ({ name: ap(a.mac).name, ...a }));
        plans.push(o);
      }
      const a = h('a'), url = URL.createObjectURL(new Blob([JSON.stringify({ format: 'ap-floorplan', version: 1, plans })], { type: 'application/json' }));
      a.href = url; a.download = `ผัง AP ${siteSel.selectedOptions[0].text}.json`.replace(/[\\/:*?"<>|]/g, '-'); document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 10000);
    } catch (x) { status.className = 'small errtext fp-status'; status.textContent = 'ส่งออกไม่ได้: ' + x.message; }
    btn.disabled = false;
  });

  if (canEdit) {
    const dlg = $('[data-fp-idlg]'), form = $('[data-fp-iform]'), err = $('[data-fp-ierr]'), body = $('[data-fp-irows]'), go = $('[data-fp-isubmit]');
    const LBL = { name: 'ชื่อแปลน', building: 'อาคาร', floor: 'ชั้น', width_m: 'ความกว้างจริง' };
    let rows = [];
    for (const b of $$('[data-fp-import]')) b.addEventListener('click', () => { if (!data) return; if (ed) editRooms(false); form.reset(); rows = []; err.hidden = true; show(); dlg.showModal(); });
    /** เดาชั้น/ความกว้าง/อาคารจากชื่อไฟล์รูป เช่น "อาคาร 5 ชั้น 2 (กว้าง 63 ม.).png" */
    const guess = file => {
      const name = file.name.replace(/\.\w+$/, ''), w = name.match(/กว้าง\s*([\d.]+)\s*(?:ม|m)/i), f = name.match(/(?:ชั้น(?:ที่)?|floor|fl\.?)\s*(-?\d+)/i);
      const clean = name.replace(/\(?\s*กว้าง[^)]*\)?/, '').trim();
      return { name: clean || name, building: f ? clean.replace(f[0], '').replace(/[\s·_-]+$/, '').trim() : '', floor: f ? +f[1] : 1, width_m: w ? +w[1] : '', file };
    };
    form.elements.files.addEventListener('change', async () => {
      rows = []; err.hidden = true; const bad = [];
      for (const f of form.elements.files.files) {
        if (!/\.json$/i.test(f.name)) { rows.push(guess(f)); continue; }
        try {
          const j = JSON.parse(await f.text());
          if (j.format !== 'ap-floorplan' || !Array.isArray(j.plans)) throw 0;
          rows.push(...j.plans.map(p => ({ ...p })));
        } catch (_) { bad.push(f.name); }
      }
      if (bad.length) { err.textContent = 'ไม่ใช่ไฟล์ชุดแปลนที่ใช้ได้: ' + bad.join(', '); err.hidden = false; }
      show();
    });
    const macOf = a => {   // MAC ตรงก่อน แล้วจึงชื่อ (เฉพาะชื่อที่ไม่ซ้ำ)
      if (a.mac && data.aps[a.mac]) return a.mac;
      const m = Object.entries(data.aps).filter(([, i]) => norm(i.name) === norm(a.name)); return m.length === 1 ? m[0][0] : null;
    };
    const same = r => data.plans.find(p => norm(p.name) === norm(r.name) && norm(p.building) === norm(r.building));
    function show() {
      $('[data-fp-iwrap]').hidden = !rows.length; go.disabled = !rows.length;
      const field = (r, k, type, cls) => { const td = h('td'), i = h('input', cls); i.type = type; if (k === 'width_m') i.step = '0.01'; i.value = r[k] ?? ''; i.setAttribute('aria-label', LBL[k]); i.oninput = () => { r[k] = i.value; }; td.append(i); return td; };
      body.replaceChildren(...rows.map(r => {
        const tr = h('tr'), act = h('select'), old = same(r), c = h('td'), n = (r.layout?.rooms || []).length;
        for (const [v, t] of old ? [['skip', 'ข้าม (มีอยู่แล้ว)'], ['replace', 'แทนที่ของเดิม'], ['add', 'เพิ่มซ้ำ']] : [['add', 'นำเข้า'], ['skip', 'ข้าม']]) act.append(new Option(t, v));
        r.act = act.value; r.old = old?.id; act.setAttribute('aria-label', 'วิธีนำเข้า'); act.onchange = () => { r.act = act.value; };
        c.append(act); r.cell = h('td', 'small muted', [r.file || r.image ? 'รูป' : 'ไม่มีรูป', n ? n + ' ห้อง' : '', r.aps?.length ? r.aps.length + ' AP' : ''].filter(Boolean).join(' · '));
        tr.append(c, field(r, 'name', 'text', ''), field(r, 'building', 'text', ''), field(r, 'floor', 'number', 'num'), field(r, 'width_m', 'number', 'num'), r.cell); return tr;
      }));
      const aps = rows.flatMap(r => r.aps || []), w = $('[data-fp-iapwrap]');
      w.hidden = !aps.length; w.querySelector('span').textContent = `วาง AP ตามไฟล์ด้วย (ตรงกับ AP ใน site นี้ ${aps.filter(macOf).length} จาก ${aps.length} ตัว) ตัวที่วางไว้ในแปลนอื่นแล้วจะไม่ถูกย้าย`;
    }
    form.addEventListener('submit', async e => {
      e.preventDefault();
      go.disabled = true; err.hidden = true; let ok = 0, fail = 0; const done = [];
      if (saveId) await flush();
      for (const r of rows) {
        if (r.act === 'skip' || r.done) continue;
        r.cell.className = 'small'; r.cell.textContent = 'กำลังนำเข้า…';
        try {
          const d = { site: siteSel.value, ...crit() };
          for (const k of ['name', 'building', 'floor', 'floor_height', 'width_m', 'height_m', 'slab']) if (r[k] !== undefined && r[k] !== null) d[k] = r[k];
          if (r.act === 'replace') { d.id = r.old; d.blank = 1; }
          const img = r.file || (r.image ? b64blob(r.image, r.image_type || 'image/png') : null);
          if (img) d.image = r.file || img.size > 700000 ? await shrink(img) : img;
          if (r.layout) d.layout = JSON.stringify(r.layout);
          if (form.elements.aps.checked && r.aps?.length) {
            const busy = new Set(data.placed.filter(a => a.plan_id !== (r.act === 'replace' ? r.old : 0)).map(a => a.mac));
            d.aps = JSON.stringify(r.aps.map(a => ({ ...a, mac: macOf(a) })).filter(a => a.mac && !busy.has(a.mac)));
          }
          const x = await post('plansave', d); if (!x.ok) throw new Error(x.message);
          if (Array.isArray(x.aps)) x.aps = {};
          data = x; done.push(x.id); r.done = true; ok++; r.cell.className = 'small oktext'; r.cell.textContent = 'นำเข้าแล้ว';
        } catch (x) { fail++; r.cell.className = 'small errtext'; r.cell.textContent = x.message; }
      }
      if (done.length) { planId = done.find(id => data.placed.some(a => a.plan_id === id)) || done[0];   // เปิดแปลนแรกที่มี AP
        sel = null; rev++; store.set('plan.' + siteSel.value, planId); render(); status.className = 'small muted fp-status'; status.textContent = `นำเข้า ${ok} แปลนแล้ว`; }
      go.disabled = false;
      if (ok && !fail) dlg.close(); else if (!ok && !fail) { err.textContent = 'ไม่มีแปลนที่เลือกให้นำเข้า'; err.hidden = false; }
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
