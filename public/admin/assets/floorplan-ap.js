'use strict';
/*
 * สัญลักษณ์ AP รูปร่างเหมือนตัวเครื่องจริงตามรุ่น (วาดเอง ไม่ใช้รูปของผู้ผลิต) — ใช้ทั้งแปลน 2 มิติ ภาพตัด และ 3 มิติ
 *   ตัวเครื่องสีขาว · ไฟและขอบใช้สีสถานะ (--c) · หน่วยวาด ±13 แล้วคูณ k
 */
const FpAp = (() => {
  const NS = 'http://www.w3.org/2000/svg';
  const el = (tag, at, parent) => { const e = document.createElementNS(NS, tag); for (const k in at) e.setAttribute(k, at[k]); parent.appendChild(e); return e; };
  const KIND = { disc: 'ทรงกลมแบน', square: 'ทรงเหลี่ยมมน', mesh: 'มีเสาสองข้าง', tube: 'ทรงกระบอก', plate: 'แผ่นผนัง' };
  /** รูปทรงจากชื่อรุ่น (UniFi ส่งมาได้ทั้งรหัส เช่น U7MSH และชื่อ เช่น AC Mesh) ไม่รู้จัก = ทรงที่พบบ่อยของยี่ห้อนั้น */
  function kind(ap) {
    const m = ap?.model || '';
    if (/in.?wall|[- ]?\bIW\b|IW(HD|P)?$|^U7IW|^UAL6IW|EAP\d+.*wall|^(U7MP|U7MSHP)|mesh pro/i.test(m)) return 'plate';
    if (/flex ?HD|^UFLHD|^U6M$|U6.?mesh|^U6EXT|extender/i.test(m)) return 'tube';
    if (/mesh|^U7MSH|outdoor|^UAP.?outdoor/i.test(m)) return 'mesh';
    return ap?.system === 'omada' || /^EAP/i.test(m) ? 'square' : 'disc';
  }
  const upright = k => k === 'mesh' || k === 'tube';      // ตั้งตรงเสมอ ไม่ว่าแขวนหรือติดผนัง

  function body(g, k, cls) {
    if (k === 'disc') el('circle', { r: 12.5, class: cls }, g);
    else if (k === 'square') el('rect', { x: -12, y: -12, width: 24, height: 24, rx: 6.5, class: cls }, g);
    else if (k === 'plate') el('rect', { x: -8.5, y: -12.5, width: 17, height: 25, rx: 3, class: cls }, g);
    else if (k === 'tube') el('rect', { x: -5.5, y: -13, width: 11, height: 26, rx: 5.5, class: cls }, g);
    else el('rect', { x: -4.5, y: -8, width: 9, height: 22, rx: 3.5, class: cls }, g);
  }
  /** หน้าเครื่อง (ด้านที่มีไฟ) */
  function face(parent, k, transform) {
    const g = el('g', { transform, class: 'fp-dev' }, parent);
    if (k === 'mesh') { el('path', { d: 'M-4.5 8H-8.5V-14M4.5 8H8.5V-14', class: 'ant o' }, g); el('path', { d: 'M-4.5 8H-8.5V-14M4.5 8H8.5V-14', class: 'ant' }, g); }
    body(g, k, 'mk');
    if (k === 'disc') el('circle', { r: 6.6, class: 'led thin' }, g);
    else if (k === 'square') { el('path', { d: 'M-12 2.5Q0 9 12 2.5', class: 'seam' }, g); el('path', { d: 'M-3.5 -3.5H3.5', class: 'led' }, g); }
    else if (k === 'plate') el('path', { d: 'M-4 7.5H4', class: 'led' }, g);
    else if (k === 'tube') el('path', { d: 'M-5.5 -6H5.5', class: 'led flat' }, g);
    else el('path', { d: 'M0 -3.5V1.5', class: 'led' }, g);
    return g;
  }
  return {
    kind, KIND,
    /** มองตรงจากด้านหน้า (แปลน 2 มิติ) */
    flat(parent, k, s) { return face(parent, k, `scale(${s})`); },
    /** มองจากด้านข้าง (ภาพตัดแนวตั้ง) */
    side(parent, k, s, wall) {
      if (upright(k)) return face(parent, k, `scale(${s * .8})`);
      const g = el('g', { transform: `scale(${s})` + (wall ? ' rotate(90)' : ''), class: 'fp-dev' }, parent);
      el('path', { d: 'M-10 -3H10V-1Q10 4 5 4H-5Q-10 4 -10 -1Z', class: 'mk' }, g); el('path', { d: 'M-3.5 4H3.5', class: 'led' }, g);
      return g;
    },
    /** ตัวเครื่องมีความหนา วางตามมุมกล้อง · cam = {up: cos ของมุมก้ม, flat: sin, u: แนวขวางของหน้าเครื่องบนจอ (ติดผนัง), n: ทิศที่หัน} */
    solid(parent, k, s, cam) {
      if (upright(k)) return face(parent, k, `scale(${s})`);
      let m = [1, 0, 0, Math.max(.45, cam.flat)], off = [0, 5 * cam.up];
      if (cam.u) {
        const x = Math.abs(cam.u[0]) < .4 ? (cam.u[0] < 0 ? -.4 : .4) : cam.u[0], back = cam.n[1] > 0 ? -1 : 1;      // ไม่ให้แคบจนมองไม่เห็นสถานะ
        m = [x, cam.u[1], 0, Math.max(.5, cam.up)]; off = [cam.n[0] * 5 * back, cam.n[1] * 5 * back];
      }
      for (let i = 3; i; i--) body(el('g', { transform: `translate(${off[0] * s * i / 3} ${off[1] * s * i / 3}) matrix(${m.map(v => v * s).join(' ')} 0 0)` }, parent), k, 'rim');
      return face(parent, k, `matrix(${m.map(v => v * s).join(' ')} 0 0)`);
    },
  };
})();
if (typeof module !== 'undefined') module.exports = FpAp;
