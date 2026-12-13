'use strict';
/*
 * แบบจำลองสัญญาณโดยประมาณของหน้าผังติดตั้ง AP (ไม่แตะ DOM — ใช้จาก floorplan.js)
 *   สัญญาณ (dBm) = กำลังส่ง + กำลังขยายเสา − ระยะทาง (log-distance) − ด้านหลังเสา − ผนัง − พื้น
 * หน่วยเมตร: x ขวา, y ลงตามแปลน, z ขึ้น (0 = พื้นชั้นล่างสุดที่มีแปลนในอาคาร)
 */
const FpRf = (() => {
  const BANDS = { '2g': { i: 0, pl1: 40.2, label: '2.4 GHz' }, '5g': { i: 1, pl1: 47.3, label: '5 GHz' } };   // pl1 = loss ที่ 1 ม.
  const ENV = { open: 2.4, normal: 2.8, dense: 3.3 };      // เลขชี้กำลังของระยะทาง: โถงโล่ง / ห้องทั่วไป / ของและคนหนาแน่น
  const MARGIN = 8, BACK = 8, RX = 1.2;                    // เผื่อสัญญาณแกว่ง+ตัวคนบัง (dB), ด้านหลังเสาอ่อนลงสูงสุด (dB), ความสูงของเครื่องผู้ใช้ (ม.)
  // ลดทอนต่อชั้นวัสดุ (dB) [2.4 GHz, 5 GHz] — ค่ากลางที่ใช้วางแผนทั่วไป ของจริงต่างกันได้หลาย dB
  const WALL = { brick: ['อิฐ/ฉาบปูน', 6, 10], light: ['ผนังเบา/ไม้', 3, 4], glass: ['กระจก', 2, 3], concrete: ['คอนกรีต', 12, 20], metal: ['โลหะ', 20, 28], none: ['ไม่มีผนัง', 0, 0] };
  const SLAB = { concrete: ['คอนกรีต', 15, 22], light: ['พื้นเบา/ไม้', 6, 9], none: ['เปิดโล่ง', 0, 0] };

  const heightOf = (p, a) => a.height_m ?? (a.mount === 'wall' ? Math.min(2.5, p.floor_height - .4) : p.floor_height - .4);
  const omni = model => /mesh(?! pro)|msh/i.test(model || '');   // เสารอบตัว ไม่มีด้านหลัง

  const floorNo = (p, a) => a?.floor ?? p.floor;      // ชั้นที่ AP ติดตั้งจริง (ไม่ระบุ = ชั้นของแปลน)

  /** เรขาคณิตของทั้งอาคารที่แปลนนี้อยู่: ชั้น, ผนัง (เมตร), พื้นระหว่างชั้น
   *  ชั้นที่ไม่มีแปลน (มาจากชั้นของ AP หรือ extra) ใช้กรอบอาคารของ ref แทน */
  function scene(plans, plan, placed = [], extra = []) {
    const by = new Map([[plan.floor, plan]]);
    if (plan.building) for (const p of plans) if (p.building === plan.building && p.width_m && !by.has(p.floor)) by.set(p.floor, p);
    const on = new Map([...by.values()].map(p => [p.id, p])), refs = new Map(extra.map(f => [f, plan]));
    for (const a of placed) if (on.has(a.plan_id)) refs.set(floorNo(on.get(a.plan_id), a), on.get(a.plan_id));
    const nums = [...new Set([...by.keys(), ...refs.keys()])].sort((a, b) => a - b), floors = [], slabs = [], walls = [];
    let z = 0, h = (by.get(nums[0]) || refs.get(nums[0])).floor_height;
    for (let f = nums[0]; f <= nums.at(-1); f++) {
      const own = by.get(f) || null, p = own || refs.get(f) || plan;
      if (own) h = own.floor_height;
      floors.push({ f, z0: z, h, plan: own, ref: own ? null : p });
      if (f > nums[0]) slabs.push({ z, m: own ? own.slab : 'concrete' });
      if (p.width_m) {
        const add = (a, b, m) => {
          if (!WALL[m] || m === 'none') return;
          const x1 = a[0] * p.width_m, y1 = a[1] * p.height_m, x2 = b[0] * p.width_m, y2 = b[1] * p.height_m, l = Math.hypot(x2 - x1, y2 - y1);
          if (l > .05) walls.push({ x1, y1, dx: x2 - x1, dy: y2 - y1, nx: (y2 - y1) / l, ny: -(x2 - x1) / l, z0: z, z1: z + h, db: WALL[m], m, f });
        };
        for (const r of p.layout.rooms) if (own || r.k === 'building') r.p.forEach((a, i) => add(a, r.p[(i + 1) % r.p.length], r.m));
        if (own) for (const w of p.layout.walls) add(w.p[0], w.p[1], w.m);
      }
      z += h;
    }
    return { floors, slabs, walls, top: z, ids: new Set(floors.filter(f => f.plan).map(f => f.plan.id)) };
  }
  const floorOf = (sc, p, a) => sc.floors.find(f => f.f === floorNo(p, a));

  /** ทิศตั้งฉากออกจากผนังที่ใกล้ที่สุด (องศา 0 = ขึ้นบนแปลน ตามเข็ม) — ใช้เมื่อติดผนังแต่ไม่ได้ระบุทิศ */
  function autoAzimuth(sc, f, x, y) {
    let best = null, min = 3;
    for (const w of sc.walls) {
      if (w.f !== f) continue;
      const t = Math.min(1, Math.max(0, ((x - w.x1) * w.dx + (y - w.y1) * w.dy) / (w.dx ** 2 + w.dy ** 2)));
      const ex = x - w.x1 - t * w.dx, ey = y - w.y1 - t * w.dy, d = Math.hypot(ex, ey);
      if (d < min) { min = d; const s = ex * w.nx + ey * w.ny >= 0 ? 1 : -1; best = [w.nx * s, w.ny * s]; }
    }
    return best ? Math.round((Math.atan2(best[0], -best[1]) * 180 / Math.PI + 360) % 360) : null;
  }

  /** แหล่งสัญญาณของ AP หนึ่งตัวในคลื่นที่เลือก (null = ไม่มีคลื่นนี้/ออฟไลน์) */
  function source(sc, p, a, ap, band) {
    const r = ap?.radios?.[band], fl = floorOf(sc, p, a);
    if (!r || !ap.online || !fl || !r.tx) return null;
    const s = { mac: a.mac, plan: p.id, f: fl.f, x: a.x * p.width_m, y: a.y * p.height_m, z: fl.z0 + heightOf(p, a), channel: r.channel, block: r.block, tx: r.tx, max: r.tx_max, est: r.tx_est, gain: r.gain, i: BANDS[band].i, pl1: BANDS[band].pl1, face: null };
    if (a.mount === 'wall') {
      const az = a.azimuth ?? autoAzimuth(sc, fl.f, s.x, s.y);
      if (az !== null) {
        const t = az * Math.PI / 180, fx = Math.sin(t), fy = -Math.cos(t);
        if (!omni(ap.model)) s.face = [fx, fy, 0];
        s.az = az; s.x += fx * .3; s.y += fy * .3;         // ให้ตัวส่งอยู่ฝั่งที่หันหน้า ไม่คาอยู่ในเส้นผนัง
      }
    } else if (!omni(ap.model)) s.face = [0, 0, -1];
    return s;
  }

  /** สัญญาณโดยประมาณ (dBm) ที่จุด x,y,z · o: {wall, slab, env, max} */
  function rssi(sc, s, x, y, z, o) {
    const dx = x - s.x, dy = y - s.y, dz = z - s.z, d = Math.hypot(dx, dy, dz);
    let v = (o.max ? s.max : s.tx) + s.gain - MARGIN - s.pl1 - 10 * ENV[o.env || 'normal'] * Math.log10(Math.max(1, d));
    if (s.face && d > .01) { const c = (dx * s.face[0] + dy * s.face[1] + dz * s.face[2]) / d; if (c < 0) v += BACK * c; }
    if (o.slab) for (const b of sc.slabs) if ((b.z - s.z) * (b.z - z) < 0) v -= SLAB[b.m][1 + s.i];
    if (o.wall) v -= wallLoss(sc, s, dx, dy, dz);
    return v;
  }
  function wallLoss(sc, s, dx, dy, dz) {
    const L = Math.hypot(dx, dy), hit = [];
    if (L < .05) return 0;
    for (const w of sc.walls) {
      const den = dx * w.dy - dy * w.dx;
      if (Math.abs(den) < 1e-9) continue;
      const ex = w.x1 - s.x, ey = w.y1 - s.y, t = (ex * w.dy - ey * w.dx) / den, u = (ex * dy - ey * dx) / den;
      if (t <= 0 || t >= 1 || u < 0 || u > 1) continue;
      const z = s.z + t * dz;
      if (z < w.z0 || z >= w.z1) continue;
      // ผนังร่วมของสองห้องถูกวาดซ้อนกัน (ขนานและห่างกันไม่ถึง 0.4 ม.) นับเป็นผนังเดียว ใช้ค่าที่ลดทอนมากกว่า
      const same = hit.find(h => Math.abs(h.w.nx * w.nx + h.w.ny * w.ny) > .97 && Math.abs(h.t - t) * Math.abs(dx * w.nx + dy * w.ny) < .4);
      if (same) same.db = Math.max(same.db, w.db[1 + s.i]); else hit.push({ w, t, db: w.db[1 + s.i] });
    }
    return hit.reduce((n, h) => n + h.db, 0);
  }

  /** เส้นขอบที่สัญญาณเหลือ thr บนระนาบแนวราบ {z} หรือแนวตั้ง {axis:'x'|'y', at} → [[u,v]…] (เมตร) หรือ null ถ้าไปไม่ถึง */
  function contour(sc, s, plane, thr, o) {
    const flat = plane.z !== undefined, lift = flat ? plane.z - s.z : plane.at - (plane.axis === 'x' ? s.y : s.x);
    const c = flat ? [s.x, s.y] : [plane.axis === 'x' ? s.x : s.y, s.z];
    const sig = (u, v) => flat ? rssi(sc, s, u, v, plane.z, o) : plane.axis === 'x' ? rssi(sc, s, u, plane.at, v, o) : rssi(sc, s, plane.at, u, v, o);
    const max = reach(s, thr, o);
    if (o.wall) sc = { ...sc, walls: near(sc.walls, s, max, flat ? [Math.min(s.z, plane.z), Math.max(s.z, plane.z)] : [s.z - max, s.z + max]) };
    if (sig(c[0], c[1]) < thr) return null;
    const r0 = Math.sqrt(Math.max(0, max * max - lift * lift)), n = flat ? 120 : 90, out = [];
    for (let k = 0; k < n; k++) {
      const t = k / n * 2 * Math.PI, ux = Math.cos(t), uy = Math.sin(t);
      let lo = 0, hi = r0;
      for (let j = 0; j < 10; j++) { const m = (lo + hi) / 2; if (sig(c[0] + ux * m, c[1] + uy * m) >= thr) lo = m; else hi = m; }
      out.push([c[0] + ux * lo, c[1] + uy * lo]);
    }
    return out;
  }
  /** เฉพาะผนังที่อยู่ในระยะ r เมตรและช่วงความสูงที่เกี่ยวข้อง (ตัดงานคำนวณ) */
  const near = (walls, s, r, [z0, z1]) => walls.filter(w => w.z0 <= z1 && w.z1 > z0 && Math.min(w.x1, w.x1 + w.dx) <= s.x + r && Math.max(w.x1, w.x1 + w.dx) >= s.x - r && Math.min(w.y1, w.y1 + w.dy) <= s.y + r && Math.max(w.y1, w.y1 + w.dy) >= s.y - r);
  /** ระยะไกลสุดในที่ไม่มีอะไรกั้น (เมตร) */
  const reach = (s, thr, o) => Math.max(1, 10 ** (((o.max ? s.max : s.tx) + s.gain - MARGIN - s.pl1 - thr) / (10 * ENV[o.env || 'normal'])));

  /** ช่องของสอง AP ทับกันไหม */
  const clash = (a, b) => a.i === 0 ? Math.abs(a.channel - b.channel) < 4 : a.block.some(c => b.block.includes(c));

  return { BANDS, near, WALL, SLAB, RX, scene, floorNo, floorOf, source, rssi, contour, reach, clash, heightOf, autoAzimuth };
})();
if (typeof module !== 'undefined') module.exports = FpRf;
