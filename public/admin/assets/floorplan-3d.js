'use strict';
/*
 * มุมมอง 3 มิติของหน้าผังติดตั้ง AP — วาดอย่างเดียว ข้อมูลและการบันทึกอยู่ที่ floorplan.js
 *   canvas = พื้น แปลน ผนัง รัศมีสัญญาณ · svg ซ้อนบน = AP และป้ายชั้น (คลิก ลาก โฟกัสด้วยคีย์บอร์ดได้)
 * ฉายแบบขนาน (orthographic): แปลนแต่ละชั้นจึงวาดด้วย affine ตรง ๆ และแปลงจุดบนจอกลับเป็นเมตรได้แม่น
 * หน่วยเมตร: x ขวา, y ลงตามแปลน, z ขึ้น (ตรงกับ floorplan-rf.js)
 */
const Fp3d = (box, cb) => {
  const NS = 'http://www.w3.org/2000/svg', cv = box.querySelector('canvas'), sv = box.querySelector('svg'), ctx = cv.getContext('2d');
  const DEF = { rot: -.5, pitch: .62, zoom: 1, px: 0, py: 0 }, MIN = .2, MAX = Math.PI / 2;
  const WALL = { brick: '71,85,105', light: '148,163,184', glass: '56,163,199', concrete: '30,41,59', metal: '124,63,0' };
  const LINE = { bad: '#dc2626', warn: '#b45309', sel: '#4f46e5' };
  let cam = { ...DEF }, S = null, gap = 0, frame = 0, act = null, w = 0, h = 0, base = 1;
  const touch = new Map(), imgs = new Map();

  const el = (tag, at, parent, text) => { const e = document.createElementNS(NS, tag); for (const k in at) e.setAttribute(k, at[k]); if (text) e.textContent = text; parent?.appendChild(e); return e; };
  const lift = f => gap * S.floors.findIndex(q => q.f === f);          // ระยะที่ยกชั้นนี้ออกจากตำแหน่งจริง (แยกชั้น)

  // ---------- กล้อง
  const turn = (x, y, c) => { const s = Math.sin(c.rot), o = Math.cos(c.rot); return [x * o - y * s, x * s + y * o]; };
  const proj = (x, y, z) => {
    const [u, v] = turn(x - S.cx, y - S.cy, cam), s = base * cam.zoom;
    return [w / 2 + cam.px + s * u, h / 2 + cam.py + s * (v * Math.sin(cam.pitch) - (z - S.cz) * Math.cos(cam.pitch)), v];
  };
  /** จุดบนจอ → เมตร บนระนาบความสูง z */
  const unproj = (sx, sy, z) => {
    const s = base * cam.zoom, u = (sx - w / 2 - cam.px) / s, v = ((sy - h / 2 - cam.py) / s + (z - S.cz) * Math.cos(cam.pitch)) / Math.sin(cam.pitch);
    const [x, y] = turn(u, v, { rot: -cam.rot });
    return [x + S.cx, y + S.cy];
  };
  /** จัดกึ่งกลางและหาสเกลที่เห็นทั้งอาคารพอดีจอจากมุมเริ่มต้น (หมุนแล้วขนาดไม่เปลี่ยน) */
  function fit() {
    const pts = S.floors.flatMap(f => f.plan ? f.plan.layout.rooms.filter(m => m.k !== 'open').flatMap(m => m.p.map(q => [q[0] * f.plan.width_m, q[1] * f.plan.height_m])) : []);
    if (!pts.length) for (const f of S.floors) if (f.plan) pts.push([0, 0], [f.plan.width_m, f.plan.height_m]);      // ยังไม่มีห้อง ใช้ทั้งแปลน
    const lo = i => Math.min(...pts.map(p => p[i])) - 2, hi = i => Math.max(...pts.map(p => p[i])) + 2, x0 = lo(0), y0 = lo(1), W = hi(0) - x0, H = hi(1) - y0;
    const vis = S.floors.filter(f => f.show), z0 = vis[0].z0 + lift(vis[0].f), z1 = vis.at(-1).z0 + vis.at(-1).h + lift(vis.at(-1).f);
    Object.assign(S, { cx: x0 + W / 2, cy: y0 + H / 2, cz: (z0 + z1) / 2 });
    const c = [[0, 0], [W, 0], [0, H], [W, H]].map(p => turn(p[0] - W / 2, p[1] - H / 2, DEF)), ext = i => Math.max(...c.map(p => p[i])) - Math.min(...c.map(p => p[i]));
    base = Math.min((w - 70) / ext(0), (h - 80) / (ext(1) * Math.sin(DEF.pitch) + (z1 - z0) * Math.cos(DEF.pitch)));
  }
  function size() { w = box.clientWidth; h = box.clientHeight; if (w && h) fit(); return w && h; }
  function image(p) {
    const key = p.id + '.' + p.ver;
    if (!imgs.has(key)) { const i = new Image(); i.onload = redraw; i.src = `index.php?p=planimage&id=${p.id}&v=${p.ver}`; imgs.set(key, i); }
    const i = imgs.get(key);
    return i.complete && i.naturalWidth ? i : null;
  }

  // ---------- วาด
  function redraw() { if (S && !frame) frame = requestAnimationFrame(() => { frame = 0; paint(); }); }
  function poly(pts) { ctx.beginPath(); pts.forEach((p, i) => i ? ctx.lineTo(p[0], p[1]) : ctx.moveTo(p[0], p[1])); ctx.closePath(); }
  function text(t, x, y, size, color) {
    ctx.font = `600 ${size}px ${getComputedStyle(box).fontFamily}`; ctx.textAlign = 'center'; ctx.lineJoin = 'round';
    ctx.lineWidth = size / 3.5; ctx.strokeStyle = '#fff'; ctx.strokeText(t, x, y); ctx.fillStyle = color; ctx.fillText(t, x, y);
  }
  function paint() {
    if (!S || !size()) return;
    const r = window.devicePixelRatio || 1;
    if (cv.width !== Math.round(w * r) || cv.height !== Math.round(h * r)) { cv.width = Math.round(w * r); cv.height = Math.round(h * r); }
    ctx.setTransform(r, 0, 0, r, 0, 0); ctx.clearRect(0, 0, w, h);
    const vis = S.floors.filter(f => f.show), many = vis.filter(f => f.plan).length > 1;
    for (const f of vis) if (f.plan) floor(f, f.f === S.cur || !many, r);
    const pos = new Map(S.aps.map(a => [a.mac, proj(a.x, a.y, a.z + lift(a.f))]));
    for (const l of S.lines) {
      const a = pos.get(l.a), b = pos.get(l.b);
      if (!a || !b) continue;
      ctx.strokeStyle = LINE[l.cls]; ctx.lineWidth = 2; ctx.globalAlpha = l.cls === 'warn' ? .5 : .9;
      ctx.beginPath(); ctx.moveTo(a[0], a[1]); ctx.lineTo(b[0], b[1]); ctx.stroke(); ctx.globalAlpha = 1;
      if (l.text) text(l.text, (a[0] + b[0]) / 2, (a[1] + b[1]) / 2 + 4, 11, '#0f172a');
    }
    overlay(pos, vis);
  }
  function floor(f, main, r) {
    const p = f.plan, Z = f.z0 + lift(f.f), W = p.width_m, H = p.height_m, P = (x, y, z = Z) => proj(x, y, z), a = P(0, 0), b = P(W, 0), c = P(0, H), d = P(W, H);
    ctx.fillStyle = `rgba(255,255,255,${main ? .82 : .55})`; poly([a, b, d, c]); ctx.fill();
    const img = p.image_type && !p.bare && image(p);
    if (img) {
      ctx.save(); ctx.globalAlpha = main ? 1 : .4; ctx.globalCompositeOperation = 'multiply';      // ขาวของแปลนโปร่ง เห็นเฉพาะเส้น
      const iw = img.naturalWidth, ih = img.naturalHeight;
      ctx.transform((b[0] - a[0]) / iw, (b[1] - a[1]) / iw, (c[0] - a[0]) / ih, (c[1] - a[1]) / ih, a[0], a[1]);
      ctx.drawImage(img, 0, 0); ctx.restore();
    } else if (!p.image_type) {
      const step = [1, 5, 10, 50, 100, 500].find(s => W / s <= 40) || 1000;
      ctx.strokeStyle = '#dfe3ea'; ctx.lineWidth = 1; ctx.beginPath();
      for (let x = step; x < W; x += step) { const [q, t] = [P(x, 0), P(x, H)]; ctx.moveTo(q[0], q[1]); ctx.lineTo(t[0], t[1]); }
      for (let y = step; y < H; y += step) { const [q, t] = [P(0, y), P(W, y)]; ctx.moveTo(q[0], q[1]); ctx.lineTo(t[0], t[1]); }
      ctx.stroke();
    }
    ctx.strokeStyle = main ? '#818cf8' : '#cbd5e1'; ctx.lineWidth = main ? 1.5 : 1; poly([a, b, d, c]); ctx.stroke();
    for (const v of S.covers) if (v.f === f.f) {
      poly(v.pts.map(q => P(q[0], q[1])));
      ctx.globalAlpha = v.max ? .06 : main ? .16 : .1; ctx.fillStyle = v.color; ctx.fill();
      ctx.globalAlpha = v.max ? .45 : main || v.leak ? .95 : .5; ctx.strokeStyle = v.color; ctx.lineWidth = v.max ? 1 : 1.8; ctx.setLineDash(v.leak ? [6, 4] : []); ctx.stroke();
      ctx.setLineDash([]); ctx.globalAlpha = 1;
    }
    for (const t of S.aps) if (t.f === f.f) {      // เส้นดิ่งจาก AP ลงพื้น บอกตำแหน่งจริงบนแปลน
      const u = P(t.x, t.y), v = P(t.x, t.y, t.z + lift(f.f));
      ctx.strokeStyle = t.on ? '#4f46e5' : '#64748b'; ctx.globalAlpha = main || t.on ? .9 : .5; ctx.lineWidth = t.on ? 2 : 1; ctx.setLineDash([3, 3]);
      ctx.beginPath(); ctx.moveTo(u[0], u[1]); ctx.lineTo(v[0], v[1]); ctx.stroke(); ctx.setLineDash([]);
      ctx.fillStyle = ctx.strokeStyle; ctx.beginPath(); ctx.ellipse(u[0], u[1], 4, 4 * Math.sin(cam.pitch), 0, 0, 7); ctx.fill(); ctx.globalAlpha = 1;
    }
    if (!S.rooms) return;
    const up = lift(f.f), walls = S.walls.filter(q => q.f === f.f).map(q => ({ q, v: turn(q.x1 + q.dx / 2 - S.cx, q.y1 + q.dy / 2 - S.cy, cam)[1] })).sort((x, y) => x.v - y.v);
    for (const { q } of walls) {
      const x2 = q.x1 + q.dx, y2 = q.y1 + q.dy, t1 = P(q.x1, q.y1, q.z1 + up), t2 = P(x2, y2, q.z1 + up), rgb = WALL[q.m] || WALL.brick;
      poly([P(q.x1, q.y1), P(x2, y2), t2, t1]);
      ctx.fillStyle = `rgba(${rgb},${main ? .13 : .06})`; ctx.fill();
      ctx.strokeStyle = `rgba(${rgb},${main ? .45 : .2})`; ctx.lineWidth = 1; ctx.stroke();
      ctx.strokeStyle = `rgba(${rgb},${main ? .9 : .4})`; ctx.beginPath(); ctx.moveTo(t1[0], t1[1]); ctx.lineTo(t2[0], t2[1]); ctx.stroke();
    }
    if (!p.building) for (const m of p.layout.rooms) if (m.k === 'building') {      // ผังบริเวณ: ปิดหลังคาให้เห็นเป็นก้อนอาคาร
      poly(m.p.map(q => P(q[0] * W, q[1] * H, Z + f.h))); ctx.fillStyle = 'rgba(99,102,241,.14)'; ctx.fill();
    }
    if (main) for (const m of p.layout.rooms) if (m.n && (!p.bare || !p.building)) {
      const q = m.p.map(v => P(v[0] * W, v[1] * H)), xs = q.map(v => v[0]), ys = q.map(v => v[1]), size = Math.min(12, (Math.max(...xs) - Math.min(...xs)) / Math.max(3, m.n.length * .6));
      if (size >= 7.5) text(m.n, xs.reduce((x, y) => x + y, 0) / q.length, ys.reduce((x, y) => x + y, 0) / q.length + size / 3, size, '#475569');
    }
  }
  function overlay(pos, vis) {
    const keep = document.activeElement?.closest?.('svg') === sv ? { m: document.activeElement.dataset.mac, f: document.activeElement.dataset.floor } : null;
    const g = document.createDocumentFragment();
    sv.setAttribute('viewBox', `0 0 ${w} ${h}`);
    for (const f of vis) {
      if (!f.plan) continue;
      const Z = f.z0 + lift(f.f), c = [[0, 0], [f.plan.width_m, 0], [0, f.plan.height_m], [f.plan.width_m, f.plan.height_m]].map(q => proj(q[0], q[1], Z)).reduce((a, b) => b[0] < a[0] ? b : a);
      el('text', { x: Math.max(8, c[0] - 8), y: Math.min(h - 10, Math.max(18, c[1] + 4)), 'font-size': 13, 'stroke-width': 4, class: 'fp-label fp-ftag' + (c[0] < 80 ? ' in' : '') + (f.f === S.cur ? ' on' : ''), 'data-floor': f.f, tabindex: 0, role: 'button', 'aria-label': `ไปที่ชั้น ${f.f}` }, g, 'ชั้น ' + f.f);
    }
    const order = S.aps.map(a => ({ a, p: pos.get(a.mac) })).sort((x, y) => (x.a.on - y.a.on) || ((x.a.f === S.cur) - (y.a.f === S.cur)) || x.p[2] - y.p[2]);
    for (const { a, p } of order) {
      const near = a.f === S.cur || a.on, k = near ? 1 : .68;
      const m = el('g', { class: `fp-ap ${a.level}` + (a.on ? ' on' : '') + (near ? '' : ' far'), 'data-mac': a.mac, tabindex: 0, role: 'button', 'aria-label': `${a.name} ชั้น ${a.f} ช่อง ${a.chans}`, transform: `translate(${p[0]} ${p[1]})` }, g);
      el('title', {}, m, `${a.name} · ชั้น ${a.f} · ช่อง ${a.chans} · สูง ${a.height.toFixed(1)} ม.`);
      el('circle', { r: 18 * k, class: 'hit' }, m);
      if (a.az !== null) {
        const t = a.az * Math.PI / 180, q = proj(a.x + Math.sin(t) * 2, a.y - Math.cos(t) * 2, a.z + lift(a.f)), dx = q[0] - p[0], dy = q[1] - p[1];
        if (Math.hypot(dx, dy) > 1) el('path', { d: 'M-6 -13L0 -21L6 -13Z', transform: `rotate(${Math.atan2(dx, -dy) * 180 / Math.PI}) scale(${k})`, class: 'dir' }, m);
      }
      const look = { up: Math.cos(cam.pitch), flat: Math.sin(cam.pitch) }, t = a.az * Math.PI / 180;
      const dir = (x, y) => { const [u, v] = turn(x, y, cam); return [u, v * look.flat]; };
      FpAp.solid(m, a.kind, k, a.az === null ? look : { ...look, u: dir(Math.cos(t), Math.sin(t)), n: dir(Math.sin(t), -Math.cos(t)) });
      if (near) el('text', { y: 25, 'font-size': 11, 'stroke-width': 3, class: 'fp-label' }, m, a.name.length > 24 ? a.name.slice(0, 23) + '…' : a.name);
      if (a.on && S.edit && !a.lock && Math.cos(cam.pitch) > .2) {      // ที่จับลากขึ้น–ลง
        const v = el('g', { class: 'fp-vert', 'data-vert': a.mac, transform: 'translate(0 -42)' }, m);
        el('title', {}, v, 'ลากขึ้น–ลงเพื่อปรับความสูงหรือย้ายชั้น');
        el('rect', { x: -14, y: -19, width: 28, height: 38, rx: 14, 'stroke-width': 1.5 }, v); el('path', { d: 'M-5 -6L0 -12L5 -6M0 -12V12M-5 6L0 12L5 6' }, v);
      }
    }
    sv.classList.toggle('picking', S.placing);
    sv.replaceChildren(g);
    if (keep) sv.querySelector(keep.m ? `[data-mac="${CSS.escape(keep.m)}"]` : `[data-floor="${CSS.escape(keep.f || '')}"]`)?.focus({ preventScroll: true });
  }

  // ---------- เมาส์/นิ้ว
  const at = e => { const r = sv.getBoundingClientRect(); return [e.clientX - r.left, e.clientY - r.top]; };
  const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
  function zoomAt(z, x, y) { z = clamp(z, .5, 12); const f = z / cam.zoom, ox = x - w / 2, oy = y - h / 2; cam.px = ox - (ox - cam.px) * f; cam.py = oy - (oy - cam.py) * f; cam.zoom = z; redraw(); cb.zoomed(z); }
  sv.addEventListener('contextmenu', e => e.preventDefault());
  sv.addEventListener('pointerdown', e => {
    if (!S || e.button > 2) return;
    const c = at(e);
    touch.set(e.pointerId, c); sv.setPointerCapture(e.pointerId);
    if (touch.size === 2) {      // นิ้วที่สอง: ซูมและเลื่อน
      if (act?.type === 'ap' && act.moved) cb.drop(act.mac, true);
      const [a, b] = [...touch.values()]; act = { type: 'pinch', d: Math.hypot(a[0] - b[0], a[1] - b[1]), m: [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2], zoom: cam.zoom, moved: true };
      return;
    }
    if (touch.size > 2) return;
    const v = e.target.closest('[data-vert]'), m = e.target.closest('[data-mac]'), a = !S.placing && !e.button && m && S.aps.find(q => q.mac === m.dataset.mac);
    act = { type: 'cam', c, last: c, moved: false, pan: e.button > 0 || e.shiftKey, floor: e.target.closest('[data-floor]')?.dataset.floor };
    if (a) { const p = proj(a.x, a.y, a.z + lift(a.f)); act = { type: 'ap', mac: a.mac, f0: a.f, vert: !!v, c, dx: p[0] - c[0], dy: p[1] - c[1], moved: false }; }
  });
  sv.addEventListener('pointermove', e => {
    if (!act || !S || !touch.has(e.pointerId)) return;
    const c = at(e); touch.set(e.pointerId, c);
    if (act.type === 'pinch') {
      if (touch.size < 2) return;
      const [a, b] = [...touch.values()], m = [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2];
      cam.px += m[0] - act.m[0]; cam.py += m[1] - act.m[1]; act.m = m;
      zoomAt(act.zoom * Math.hypot(a[0] - b[0], a[1] - b[1]) / Math.max(1, act.d), ...m); return;
    }
    if (!act.moved && Math.hypot(c[0] - act.c[0], c[1] - act.c[1]) < 4) return;
    act.moved = true;
    if (act.type === 'cam') {
      const dx = c[0] - act.last[0], dy = c[1] - act.last[1]; act.last = c;
      if (act.pan) { cam.px += dx; cam.py += dy; } else { cam.rot -= dx * .008; cam.pitch = clamp(cam.pitch + dy * .006, MIN, MAX); }
      redraw(); return;
    }
    if (!S.edit) return;
    const a = S.aps.find(q => q.mac === act.mac);
    if (!a || a.lock) return;      // AP จากแปลนอาคาร แก้ที่แปลนของอาคารนั้น
    const sx = c[0] + act.dx, sy = c[1] + act.dy;
    if (!act.vert) { const [x, y] = unproj(sx, sy, a.z + lift(a.f)); cb.move(a.mac, { f: a.f, x, y }); return; }
    // แนวตั้ง: x,y คงเดิม หาชั้นที่ความสูงตรงกับเมาส์ที่สุด
    const z = a.z + lift(a.f) + (proj(a.x, a.y, a.z + lift(a.f))[1] - sy) / (base * cam.zoom * Math.cos(cam.pitch));
    const best = S.floors.filter(f => f.show && f.plan?.width_m).map(f => { const v = z - f.z0 - lift(f.f), hh = clamp(v, .1, f.h - .1); return { f: f.f, height: hh, miss: Math.abs(v - hh) }; }).sort((p, q) => p.miss - q.miss)[0];
    if (best) cb.move(a.mac, { f: best.f, x: a.x, y: a.y, height: best.f === act.f0 ? Math.round(best.height * 10) / 10 : null });      // ข้ามชั้น = คงความสูงจากพื้นเดิม
  });
  const end = (e, cancel) => {
    if (!touch.delete(e.pointerId) || !act) return;
    const d = act;
    if (d.type === 'pinch') { if (!touch.size) act = null; return; }
    act = null;
    if (d.type === 'ap') { if (d.moved && S.edit && !S.aps.find(q => q.mac === d.mac)?.lock) cb.drop(d.mac, cancel); else if (!cancel) cb.select(d.mac); return; }
    if (d.moved || cancel || d.pan) return;
    if (d.floor !== undefined) { cb.floor(+d.floor); return; }
    const f = S.floors.find(q => q.f === S.cur);
    if (S.placing) { const [x, y] = unproj(d.c[0], d.c[1], f.z0 + lift(f.f)); if (x >= 0 && y >= 0 && x <= f.plan.width_m && y <= f.plan.height_m) cb.put(x / f.plan.width_m, y / f.plan.height_m); return; }
    cb.select(null);
  };
  sv.addEventListener('pointerup', e => end(e, false));
  sv.addEventListener('pointercancel', e => end(e, true));
  sv.addEventListener('wheel', e => { if (!e.ctrlKey && !e.metaKey) return; e.preventDefault(); zoomAt(cam.zoom * Math.exp(-e.deltaY * .002), ...at(e)); }, { passive: false });
  sv.addEventListener('keydown', e => {
    const mac = e.target.closest('[data-mac]')?.dataset.mac, f = e.target.closest('[data-floor]')?.dataset.floor;
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); if (f !== undefined) cb.floor(+f); else if (mac) cb.select(mac); return; }
    if (!mac || !S.edit || S.placing) return;
    const v = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key], n = { PageUp: 1, PageDown: -1 }[e.key];
    if (!v && !n) return;
    e.preventDefault();
    if (n) { cb.step(mac, n); return; }
    const [x, y] = turn(v[0], v[1], { rot: -cam.rot });      // ทิศตามที่เห็นบนจอ ปัดเข้าแกนของแปลนที่ใกล้ที่สุด
    cb.nudge(mac, ...(Math.abs(x) >= Math.abs(y) ? [Math.sign(x), 0] : [0, Math.sign(y)]));
  });
  new ResizeObserver(redraw).observe(box);

  return {
    /** S: {floors:[{f,z0,h,plan,show}], walls, cur, aps, covers, lines, rooms, edit, placing} */
    draw(state) { S = { ...state }; size(); redraw(); },      // คำนวณกล้องทันที เพราะเมาส์อาจขยับก่อนภาพรอบถัดไป
    stop() { S = null; act = null; touch.clear(); },
    zoom(n) { zoomAt(cam.zoom * (n > 0 ? 1.3 : 1 / 1.3), w / 2, h / 2); },
    turn(n) { cam.rot += n * Math.PI / 8; redraw(); },
    top() { cam.pitch = MAX; cam.rot = 0; redraw(); },
    reset() { cam = { ...DEF }; redraw(); cb.zoomed(1); },
    gap(v) { gap = v; if (S) size(); redraw(); },
    get busy() { return act?.type === 'ap' && act.moved; },
    get zoomed() { return cam.zoom; },
  };
};
