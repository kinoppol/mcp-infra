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

  const pv = e.target.closest('[data-pve-test]');
  if (pv) {
    const row = pv.closest('tr'), msg = row.querySelector('.msg');
    pv.disabled = true; msg.textContent = 'กำลังทดสอบ…'; msg.className = 'muted small msg';
    try {
      const r = await post('proxmoxtest', { name: pv.dataset.pveTest });
      msg.textContent = (r.ok ? '✔ ' : '✖ ') + r.message; msg.className = 'small msg ' + (r.ok ? '' : 'errtext');
    } catch (err) { msg.textContent = '✖ ' + err.message; msg.className = 'small msg errtext'; }
    pv.disabled = false;
    return;
  }

  const nt = e.target.closest('[data-net-test]');
  if (nt) {
    const box = nt.closest('tr, .card'), msg = box.querySelector('.msg');
    nt.disabled = true; msg.textContent = 'กำลังทดสอบ…'; msg.className = 'muted small msg';
    try {
      const r = await post('nettest', { type: nt.dataset.netTest, name: nt.dataset.name });
      msg.textContent = (r.ok ? '✔ ' : '✖ ') + r.message; msg.className = 'small msg ' + (r.ok ? '' : 'errtext');
    } catch (err) { msg.textContent = '✖ ' + err.message; msg.className = 'small msg errtext'; }
    nt.disabled = false;
    return;
  }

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
