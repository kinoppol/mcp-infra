'use strict';
// หน้า ผู้ช่วย AI และ ผู้ให้บริการ AI (ใช้ post() / csrf จาก app.js)

const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };
const esc = s => s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/** markdown อย่างง่ายแบบปลอดภัย (escape ก่อนเสมอ): ```code```, `code`, **bold**, หัวข้อ, ลิสต์ */
function renderText(text) {
  const box = el('div', 'md');
  String(text || '').split(/```/).forEach((part, i) => {
    if (i % 2 === 1) { const pre = el('pre', 'code', part.replace(/^[\w-]*\n/, '')); box.append(pre); return; }
    if (!part.trim()) return;
    const html = esc(part)
      .replace(/`([^`\n]+)`/g, '<code>$1</code>')
      .replace(/\*\*([^*\n]+)\*\*/g, '<b>$1</b>')
      .replace(/^#{1,4} (.+)$/gm, '<b class="mdh">$1</b>')
      .replace(/^\s*[-*] (.+)$/gm, '• $1');
    const d = el('div', 'mdtext'); d.innerHTML = html; box.append(d);
  });
  return box;
}

function pretty(text) {
  try { return JSON.stringify(JSON.parse(text), null, 2); } catch (_) { return text; }
}

// ======================================================= หน้า ผู้ให้บริการ AI
document.addEventListener('click', async e => {
  const t = e.target.closest('[data-ai-test]');
  if (!t) return;
  const card = t.closest('[data-provider]'), msg = card.querySelector('.msg');
  t.disabled = true; msg.textContent = 'กำลังเชื่อมต่อ…'; msg.className = 'small msg muted';
  try {
    const r = await post('aiprovidertest', { id: t.dataset.aiTest });
    msg.textContent = (r.ok ? '✔ ' : '✖ ') + r.message; msg.className = 'small msg ' + (r.ok ? '' : 'errtext');
    if (r.ok) setTimeout(() => location.reload(), 700);
  } catch (err) { msg.textContent = '✖ ' + err.message; msg.className = 'small msg errtext'; }
  t.disabled = false;
});

// เลือกโมเดล: ติ๊กแล้วกด "บันทึกการเลือกโมเดล" (ไม่บันทึกทันที)
const modelForm = document.querySelector('[data-model-form]');
const filterBox = document.querySelector('[data-model-filter]'), onlyOn = document.querySelector('[data-model-onlyon]');
const boxes = () => [...document.querySelectorAll('.modellist input[name="models[]"]')];
const initial = new Map(boxes().map(b => [b.value, b.checked]));
let saving = false;

function refreshModels() {
  if (!modelForm) return;
  const q = filterBox.value.trim().toLowerCase();
  let shown = 0, on = 0, changed = 0;
  document.querySelectorAll('.modellist .model').forEach(l => {
    const b = l.querySelector('input');
    if (b.checked) on++;
    if (initial.get(b.value) !== b.checked) changed++;
    const vis = (!q || l.dataset.name.includes(q)) && (!onlyOn.checked || b.checked);
    l.hidden = !vis; if (vis) shown++;
  });
  document.querySelector('[data-model-count]').textContent = `แสดง ${shown} · เลือก ${on}`;
  const dirty = document.querySelector('[data-model-dirty]');
  dirty.textContent = changed ? `● มีการเปลี่ยนแปลง ${changed} รายการที่ยังไม่ได้บันทึก` : 'บันทึกแล้ว';
  dirty.className = 'small ' + (changed ? 'warntext' : 'muted');
  modelForm.dataset.dirty = changed ? '1' : '';
}

if (modelForm) {
  modelForm.addEventListener('change', e => { if (e.target.name === 'models[]' || e.target === onlyOn) refreshModels(); });
  filterBox.addEventListener('input', refreshModels);
  filterBox.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });   // Enter ในช่องค้นหาไม่ส่งฟอร์ม
  modelForm.addEventListener('click', e => {
    const all = e.target.closest('[data-model-all]');
    if (!all) return;
    document.querySelectorAll('.modellist .model:not([hidden]) input').forEach(b => { b.checked = all.dataset.modelAll === '1'; });
    refreshModels();
  });
  modelForm.addEventListener('submit', () => { saving = true; });
  window.addEventListener('beforeunload', e => { if (modelForm.dataset.dirty && !saving) { e.preventDefault(); e.returnValue = ''; } });
  refreshModels();
}

// ============================================================ หน้า ผู้ช่วย AI
const log = document.getElementById('ailog');
const form = document.getElementById('aiform');
const pendBox = document.getElementById('aipending');
const status = document.getElementById('aistatus');
let busy = false;

function addMessage(m) {
  if (m.role === 'user') {
    const d = el('div', 'msg user'); d.append(renderText(m.text)); log.append(d); return d;
  }
  if (m.role === 'assistant') {
    const d = el('div', 'msg bot');
    if (m.text) d.append(renderText(m.text));
    (m.calls || []).forEach(c => {
      const det = el('details', 'call');
      det.dataset.call = c.id;
      det.append(el('summary', null, '🔧 ' + c.name));
      det.append(el('pre', 'code', JSON.stringify(c.args, null, 2)));
      d.append(det);
    });
    if (m.model) d.append(el('div', 'meta', m.model + (m.usage ? ` · token ${m.usage[0]}→${m.usage[1]}` : '')));
    log.append(d); return d;
  }
  if (m.role === 'tool') {
    (m.results || []).forEach(r => {
      const target = log.querySelector(`details.call[data-call="${CSS.escape(r.id)}"]`);
      const res = el('div', 'result' + (r.is_error ? ' bad' : ''));
      res.append(el('div', 'small muted', r.denied ? '⛔ ไม่ได้รับอนุมัติ' : (r.is_error ? '✖ ผิดพลาด' : '✔ ผลลัพธ์')));
      res.append(el('pre', 'code', pretty(r.text)));
      if (target) {
        target.append(res);
        target.querySelector('summary').textContent += r.denied ? '  ⛔' : (r.is_error ? '  ✖' : '  ✔');
      } else { const d = el('div', 'msg bot'); d.append(el('b', null, r.name)); d.append(res); log.append(d); }
    });
  }
}

function showPending(list, chatId) {
  pendBox.replaceChildren();
  if (!list || !list.length) return;
  const card = el('div', 'card warn approve');
  card.append(el('b', null, 'ผู้ช่วยขอรันคำสั่งต่อไปนี้ — ตรวจสอบแล้วกดอนุมัติ'));
  list.forEach(c => {
    const row = el('div', 'approw');
    const lab = el('label', 'check');
    const cb = el('input'); cb.type = 'checkbox'; cb.checked = true; cb.dataset.id = c.id;
    if (!c.write) { cb.disabled = true; }
    lab.append(cb, el('span', null, (c.write ? '✏️ ' : '👁 ') + c.name + (c.write ? ' (แก้ไขระบบ)' : ' (อ่านอย่างเดียว)')));
    row.append(lab, el('pre', 'code', JSON.stringify(c.args, null, 2)));
    card.append(row);
  });
  const btns = el('div', 'btns');
  const ok = el('button', 'btn ok', 'อนุมัติที่เลือก'), no = el('button', 'btn danger', 'ไม่อนุมัติทั้งหมด');
  ok.type = no.type = 'button';
  const decide = async all => {
    const dec = {};
    card.querySelectorAll('input[data-id]').forEach(cb => { dec[cb.dataset.id] = all === false ? false : cb.checked; });
    ok.disabled = no.disabled = true;
    await call('aiapprove', { chat: chatId, decisions: JSON.stringify(dec) });
  };
  ok.onclick = () => decide(true);
  no.onclick = () => decide(false);
  btns.append(ok, no); card.append(btns);
  pendBox.append(card);
  card.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
}

function setBusy(on) {
  busy = on;
  form.querySelector('button').disabled = on;
  form.text.disabled = on;
  clearInterval(setBusy.t);
  if (on) {
    const t0 = Date.now();
    status.textContent = 'กำลังทำงาน…';
    setBusy.t = setInterval(() => { status.textContent = `กำลังทำงาน… ${Math.round((Date.now() - t0) / 1000)} วินาที`; }, 1000);
  } else status.textContent = '';
}

async function call(page, data, optimistic) {
  setBusy(true);
  try {
    const r = await post(page, data);
    optimistic?.remove();
    if (r.chat && String(form.chat.value) !== String(r.chat)) {
      form.chat.value = r.chat;
      history.replaceState(null, '', 'index.php?p=ai&chat=' + r.chat);
      log.querySelector('.aiempty')?.remove();
    }
    (r.messages || []).forEach(addMessage);
    showPending(r.pending, r.chat);
    if (!r.ok || r.error) {
      const d = el('div', 'msg err', '✖ ' + r.error); log.append(d);
      if (!r.messages && optimistic) form.text.value = data.text || '';
    }
  } catch (err) {
    log.append(el('div', 'msg err', '✖ ' + err.message + ' (ถ้าใช้เวลานานมาก ให้รีเฟรชหน้าเพื่อดูผลล่าสุด)'));
  }
  setBusy(false);
  log.lastElementChild?.scrollIntoView({ block: 'end', behavior: 'smooth' });
  form.text.focus();
}

if (form) {
  const data = JSON.parse(document.getElementById('aidata').textContent || '{}');
  (data.messages || []).forEach(addMessage);
  showPending(data.pending, form.chat.value);
  log.lastElementChild?.scrollIntoView({ block: 'end' });

  form.addEventListener('submit', e => {
    e.preventDefault();
    const text = form.text.value.trim();
    if (!text || busy) return;
    if (pendBox.childElementCount) { alert('มีคำขออนุมัติค้างอยู่ — กดอนุมัติหรือไม่อนุมัติก่อน'); return; }
    log.querySelector('.aiempty')?.remove();
    const opt = addMessage({ role: 'user', text });
    opt.classList.add('sending');
    form.text.value = '';
    call('aisend', { chat: form.chat.value, text, model: form.model.value, tools: form.tools.checked ? '1' : '0' }, opt);
  });
  form.text.addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); form.requestSubmit(); }
  });
}
