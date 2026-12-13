'use strict';
/*
 * วางแปลนอาคารลงบนผังบริเวณ (ไม่แตะ DOM — ใช้จาก floorplan.js)
 *   ตำแหน่งอาคาร l = {b: ชื่ออาคาร, x, y: มุมซ้ายบนของแปลนอาคาร (สัดส่วนของผังบริเวณ), r: หมุนตามเข็ม (องศา)}
 *   ทุกแปลนตั้งสเกลแล้ว จึงมีแค่เลื่อนกับหมุน ไม่มีย่อขยาย · สูตรเดียวกับ Floorplan::siteFrames() ฝั่ง PHP
 */
const FpSite = (() => {
  const rot = (u, v, r) => { const c = Math.cos(r * Math.PI / 180), s = Math.sin(r * Math.PI / 180); return [u * c - v * s, u * s + v * c]; };
  /** เมตรบนแปลนอาคาร → เมตรบนผังบริเวณ */
  const to = (l, site, u, v) => { const [a, b] = rot(u, v, l.r); return [l.x * site.width_m + a, l.y * site.height_m + b]; };
  const metres = (p, q) => q.map(([x, y]) => [x * p.width_m, y * p.height_m]);
  const inside = (p, x, y) => { let c = false; for (let i = 0, j = p.length - 1; i < p.length; j = i++) if ((p[i][1] > y) !== (p[j][1] > y) && x < (p[j][0] - p[i][0]) * (y - p[i][1]) / (p[j][1] - p[i][1]) + p[i][0]) c = !c; return c; };
  const mean = a => [0, 1].map(i => a.reduce((s, p) => s + p[i], 0) / a.length);
  /** กรอบของอาคาร (เมตร): ห้องของชั้นล่างสุดที่มีห้อง · มีห้องแล้วไม่นับกรอบอาคารข้างเคียง · ไม่มีอะไรเลยใช้ทั้งแปลน */
  function outline(plans) {
    for (const want of [['room', 'corridor', 'stair'], ['building']]) for (const p of plans) {
      const a = p.layout.rooms.filter(r => want.includes(r.k)).map(r => metres(p, r.p));
      if (a.length) return a;
    }
    const p = plans[0];
    return [metres(p, [[0, 0], [1, 0], [1, 1], [0, 1]])];
  }
  function samples(polys, n = 900) {
    const all = polys.flat(), [x0, y0] = [0, 1].map(i => Math.min(...all.map(p => p[i]))), [x1, y1] = [0, 1].map(i => Math.max(...all.map(p => p[i])));
    const d = Math.sqrt((x1 - x0) * (y1 - y0) / n) || 1, out = [];
    for (let x = x0 + d / 2; x < x1; x += d) for (let y = y0 + d / 2; y < y1; y += d) if (polys.some(p => inside(p, x, y))) out.push([x, y]);
    return { pts: out.length ? out : all, area: out.length * d * d };
  }
  const centre = plans => mean(samples(outline(plans)).pts);
  /** "อาคาร 4-7" → 4,5,6,7 · "อาคาร A · …" / "A · …" → A */
  function tokens(name) {
    const m = String(name).trim().match(/^(?:อาคาร\s*)?(?:([A-Za-z])(?![A-Za-z])|(\d+)(?:\s*[-–]\s*(\d+))?)/);
    if (!m) return [];
    if (m[1]) return [m[1].toUpperCase()];
    const a = +m[2], b = m[3] ? +m[3] : a;
    return b >= a && b - a < 30 ? Array.from({ length: b - a + 1 }, (_, i) => String(a + i)) : [String(a)];
  }
  const link = (b, site, r, from, at) => { const [u, v] = rot(from[0], from[1], r); return { b, x: (at[0] - u) / site.width_m, y: (at[1] - v) / site.height_m, r: Math.round(((r + 540) % 360 - 180) * 10) / 10 }; };
  /** หาตำแหน่งให้เอง: จับคู่ชื่อ/เลขห้องก่อน (521 = อาคาร 5) ไม่พอจึงเทียบรูปทรงกับกรอบอาคารที่ชื่อตรงกัน · หาไม่ได้ = null */
  function auto(b, plans, site) {
    const boxes = site.layout.rooms.filter(r => r.k === 'building' && r.n).map(r => ({ n: r.n.trim(), t: tokens(r.n)[0], p: metres(site, r.p) })), tk = tokens(b);
    const mine = boxes.filter(x => x.n === b || (x.t && tk.includes(x.t))), pairs = [];
    if (!mine.length) return null;
    for (const x of mine) if (/^\d$/.test(x.t || '')) {
      const c = plans.flatMap(p => p.layout.rooms.filter(r => new RegExp('^' + x.t + '\\d\\d(?!\\d)').test(r.n)).map(r => mean(metres(p, r.p))));
      if (c.length) pairs.push([mean(c), mean(samples([x.p]).pts)]);
    }
    for (const x of boxes) if (x.n.length > 2) for (const p of plans) { const r = p.layout.rooms.find(r => r.k === 'building' && r.n.trim() === x.n); if (r) { pairs.push([mean(metres(p, r.p)), mean(x.p)]); break; } }
    if (pairs.length > 1) {
      const a = mean(pairs.map(q => q[0])), c = mean(pairs.map(q => q[1])); let sin = 0, cos = 0, far = 0;
      for (const [p, q] of pairs) { const [px, py, qx, qy] = [p[0] - a[0], p[1] - a[1], q[0] - c[0], q[1] - c[1]]; cos += px * qx + py * qy; sin += px * qy - py * qx; far = Math.max(far, Math.hypot(px, py)); }
      if (far > 5) {
        const r = Math.atan2(sin, cos) * 180 / Math.PI, miss = pairs.reduce((s, [p, q]) => { const [u, v] = rot(p[0] - a[0], p[1] - a[1], r); return s + Math.hypot(u + c[0] - q[0], v + c[1] - q[1]); }, 0) / pairs.length;
        if (miss < Math.max(8, far * .3)) return link(b, site, r, a, c);
      }
    }
    const from = samples(outline(plans)), goal = samples(mine.map(x => x.p)), c = mean(from.pts), g = mean(goal.pts), poly = mine.map(x => x.p);
    const fit = r => { let n = 0; for (const p of from.pts) { const [u, v] = rot(p[0] - c[0], p[1] - c[1], r); if (poly.some(q => inside(q, u + g[0], v + g[1]))) n++; } return n / from.pts.length; };
    let best = null;
    for (let r = -180; r < 180; r += 2) { const s = fit(r) - Math.abs(r) / 180 * .04; if (!best || s > best.s) best = { r, s }; }      // รูปทรงสมมาตร: เลือกมุมที่หมุนน้อยกว่า
    for (let r = best.r - 2, c0 = best.r; r <= c0 + 2; r += .5) { const s = fit(r) - Math.abs(r) / 180 * .04; if (s > best.s) best = { r, s }; }
    return link(b, site, best.r, c, g);
  }
  return { to, rot, outline, centre, auto, link, tokens };
})();
if (typeof module !== 'undefined') module.exports = FpSite;
