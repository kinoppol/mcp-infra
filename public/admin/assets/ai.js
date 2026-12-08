'use strict';
// หน้า ผู้ช่วย AI และ ผู้ให้บริการ AI (ใช้ post() / csrf จาก app.js)

const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };
const esc = s => s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/** markdown อย่างง่ายแบบปลอดภัย (escape ก่อนเสมอ): ```code```, `code`, **bold**, หัวข้อ, ลิสต์, ตาราง */
const inline = t => esc(t)
  .replace(/`([^`\n]+)`/g, '<code>$1</code>')
  .replace(/\*\*([^*\n]+)\*\*/g, '<b>$1</b>');

function mdTable(lines) {
  const cells = l => l.trim().replace(/^\||\|$/g, '').split('|').map(c => c.trim());
  const rows = lines.filter(l => !/^[\s|:\-]+$/.test(l));   // ตัดบรรทัดคั่น |---|---|
  const wrap = el('div', 'mdtable-wrap');
  const t = el('table', 'mdtable');
  rows.forEach((l, i) => {
    const tr = el('tr');
    cells(l).forEach(c => { const td = el(i === 0 ? 'th' : 'td'); td.innerHTML = inline(c); tr.append(td); });
    (i === 0 ? (t.tHead || t.createTHead()) : (t.tBodies[0] || t.createTBody())).append(tr);
  });
  wrap.append(t);
  return wrap;
}

function mdText(part) {
  const html = inline(part)
    .replace(/^#{1,4} (.+)$/gm, '<b class="mdh">$1</b>')
    .replace(/^\s*[-*] (.+)$/gm, '• $1');
  const d = el('div', 'mdtext'); d.innerHTML = html; return d;
}

function renderText(text) {
  const box = el('div', 'md');
  String(text || '').split(/```/).forEach((part, i) => {
    if (i % 2 === 1) { box.append(el('pre', 'code', part.replace(/^[\w-]*\n/, ''))); return; }
    if (!part.trim()) return;
    // แยกบล็อกตาราง (บรรทัดที่ขึ้นต้นด้วย | ติดกันตั้งแต่ 2 บรรทัด) ออกจากข้อความปกติ
    let buf = [], tbl = [];
    const flushText = () => { const t = buf.join('\n'); if (t.trim()) box.append(mdText(t.replace(/^\n+|\n+$/g, ''))); buf = []; };
    const flushTbl = () => { if (tbl.length >= 2) { flushText(); box.append(mdTable(tbl)); } else buf.push(...tbl); tbl = []; };
    part.split('\n').forEach(l => { if (/^\s*\|.*\|\s*$/.test(l)) tbl.push(l); else { flushTbl(); buf.push(l); } });
    flushTbl(); flushText();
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
const scroller = document.querySelector('.aiscroll');
let busy = false;
let turn = null;            // ช่องคำตอบของผู้ช่วยรอบปัจจุบัน (รวมหลายข้อความ assistant/tool ต่อกัน)

const TOOL_LABEL = { pve: 'Proxmox', pf: 'pfSense', omada: 'Omada', unifi: 'UniFi', radius: 'RADIUS', wifi: 'WiFi', diagnose: 'วินิจฉัย' };
const toolGroup = n => TOOL_LABEL[n.split('_')[0]] || 'tool';
const nearBottom = () => !scroller || scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 140;
const toBottom = (force) => { if (scroller && (force || nearBottom())) scroller.scrollTop = scroller.scrollHeight; };

function svgIcon(kind) {
  const p = { ok: 'M5 12.5l4.5 4.5L19 7.5', bad: 'M6 6l12 12M18 6L6 18', copy: 'M9 9h10v10H9zM5 15V5h10' }[kind];
  const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('width', '14'); s.setAttribute('height', '14');
  s.innerHTML = `<path d="${p}" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>`;
  return s;
}

function newTurn() {
  const t = el('div', 'turn bot');
  t.append(el('div', 'avatar', '▚'));
  const body = el('div', 'tbody');
  t.append(body);
  log.append(t);
  turn = { root: t, body, steps: null, stepMap: new Map(), thinking: null, metaModel: '', usage: [0, 0] };
  return turn;
}

function ensureSteps() {
  if (turn.steps) return turn.steps;
  const det = el('details', 'steps');
  const sum = el('summary');
  sum.append(el('span', 'steps-label', 'กำลังใช้ tool'));
  det.append(sum, el('div', 'steps-list'));
  turn.body.insertBefore(det, turn.thinking || null);
  turn.steps = det;
  return det;
}

function updateStepsLabel() {
  if (!turn?.steps) return;
  const rows = [...turn.stepMap.values()];
  const running = rows.filter(r => r.dataset.state === 'run').length;
  const bad = rows.filter(r => r.dataset.state === 'bad').length;
  const label = turn.steps.querySelector('.steps-label');
  label.textContent = running ? `กำลังใช้ tool (${rows.length - running}/${rows.length})` : `ใช้ tool ${rows.length} ครั้ง` + (bad ? ` · ผิดพลาด ${bad}` : '');
  turn.steps.classList.toggle('live', running > 0);
}

function stepRow(id, name, args) {
  let row = turn.stepMap.get(id);
  if (row) return row;
  const list = ensureSteps().querySelector('.steps-list');
  row = el('details', 'step');
  row.dataset.state = 'wait';
  const sum = el('summary');
  sum.append(el('span', 'step-ico'), el('span', 'step-group', toolGroup(name)), el('span', 'step-name', name));
  row.append(sum);
  if (args && Object.keys(args).length) row.append(el('pre', 'code', JSON.stringify(args, null, 2)));
  list.append(row);
  turn.stepMap.set(id, row);
  updateStepsLabel();
  return row;
}

function setStep(row, state) {
  row.dataset.state = state;
  const ico = row.querySelector('.step-ico');
  ico.replaceChildren();
  if (state === 'ok') ico.append(svgIcon('ok'));
  if (state === 'bad') ico.append(svgIcon('bad'));
  updateStepsLabel();
}

function showThinking(label) {
  if (!turn) newTurn();
  if (!turn.thinking) {
    const t = el('div', 'thinking');
    t.append(el('span', 'dots'), el('span', 'shimmer'), el('span', 'elapsed'));
    t.querySelector('.dots').innerHTML = '<i></i><i></i><i></i>';
    turn.body.append(t);
    turn.thinking = t;
    const t0 = Date.now();
    t._timer = setInterval(() => { const s = Math.round((Date.now() - t0) / 1000); t.querySelector('.elapsed').textContent = s >= 3 ? s + ' วิ' : ''; }, 1000);
  }
  turn.thinking.querySelector('.shimmer').textContent = label;
  turn.body.append(turn.thinking);   // ย้ายไปท้ายสุดเสมอ
  toBottom();
}

function hideThinking() {
  if (!turn?.thinking) return;
  clearInterval(turn.thinking._timer);
  turn.thinking.remove();
  turn.thinking = null;
}

/** แสดงข้อความแบบพิมพ์ทีละส่วน (เฉพาะคำตอบสด ไม่ใช้กับประวัติ) */
function typeInto(box, text, done) {
  const full = String(text || '');
  if (full.length < 40) { box.replaceChildren(renderText(full)); done?.(); return; }
  let n = 0;
  const step = Math.max(3, Math.ceil(full.length / 90));
  const tick = () => {
    n = Math.min(full.length, n + step);
    box.replaceChildren(renderText(full.slice(0, n) + (n < full.length ? ' ▍' : '')));
    toBottom();
    if (n < full.length) setTimeout(tick, 16); else done?.();
  };
  tick();
}

function addMeta(m) {
  turn.root.querySelector('.tmeta')?.remove();
  const meta = el('div', 'tmeta');
  const copy = el('button', 'iconbtn'); copy.type = 'button'; copy.title = 'คัดลอกคำตอบ'; copy.append(svgIcon('copy'));
  copy.onclick = async () => {
    const txt = [...turn.root.querySelectorAll('.answer')].map(a => a.dataset.raw).join('\n\n');
    if (await copyText(txt)) { copy.replaceChildren(svgIcon('ok')); setTimeout(() => copy.replaceChildren(svgIcon('copy')), 1400); }
  };
  meta.append(copy);
  if (m.model) meta.append(el('span', null, m.model + (m.usage ? ` · token ${m.usage[0]}→${m.usage[1]}` : '')));
  turn.body.append(meta);
}

function addMessage(m, live) {
  if (m.role === 'user') {
    hideThinking();
    turn = null;
    const d = el('div', 'turn user');
    d.append(el('div', 'ububble'));
    d.firstChild.append(renderText(m.text));
    log.append(d);
    return d;
  }
  if (!turn) newTurn();
  if (m.role === 'assistant') {
    // ข้อความเก่าที่บันทึกไว้ก่อนตัดส่วนคิด <think>…</think> ของโมเดล reasoning
    if (m.text) m = { ...m, text: m.text.replace(/<think>[\s\S]*?(<\/think>|$)/g, '').replace(/^[\s\S]*?<\/think>/, '').trimStart() };
    (m.calls || []).forEach(c => stepRow(c.id, c.name, c.args));
    if (m.text && m.text.trim()) {
      hideThinking();
      const a = el('div', 'answer'); a.dataset.raw = m.text;
      turn.body.append(a);
      if (live) typeInto(a, m.text); else a.append(renderText(m.text));
    }
    if (m.model && !(m.calls || []).length) addMeta(m);
    if ((m.calls || []).length && live) showThinking('กำลังเตรียมเรียก tool…');
  }
  if (m.role === 'tool') {
    (m.results || []).forEach(r => {
      const row = stepRow(r.id, r.name, null);
      row.querySelector('.result')?.remove();
      const res = el('div', 'result' + (r.is_error ? ' bad' : ''));
      res.append(el('div', 'small muted', r.denied ? 'ไม่ได้รับอนุมัติ' : (r.is_error ? 'ผิดพลาด' : 'ผลลัพธ์')));
      res.append(el('pre', 'code', pretty(r.text)));
      row.append(res);
      setStep(row, r.is_error || r.denied ? 'bad' : 'ok');
    });
  }
  toBottom();
}

function showPending(list, chatId) {
  pendBox.replaceChildren();
  if (!list || !list.length) return;
  hideThinking();
  const card = el('div', 'approve');
  card.append(el('div', 'approve-h', 'ผู้ช่วยขออนุญาตรันคำสั่งต่อไปนี้'));
  list.forEach(c => {
    const row = el('div', 'approw');
    const lab = el('label', 'check');
    const cb = el('input'); cb.type = 'checkbox'; cb.checked = true; cb.dataset.id = c.id;
    if (!c.write) cb.disabled = true;
    lab.append(cb, el('span', 'step-name', c.name), el('span', 'tag' + (c.write ? ' warntext' : ''), c.write ? 'แก้ไขระบบ' : 'อ่านอย่างเดียว'));
    row.append(lab);
    if (c.label) row.append(el('div', 'approve-target' + (/ไม่พบ/.test(c.label) ? ' bad' : ''), c.label));
    const det = el('details', 'approve-args'); det.append(el('summary', null, 'พารามิเตอร์'), el('pre', 'code', JSON.stringify(c.args, null, 2)));
    row.append(det);
    card.append(row);
  });
  const btns = el('div', 'btns');
  const ok = el('button', 'btn ok', 'อนุมัติครั้งนี้'), no = el('button', 'btn danger', 'ไม่อนุมัติ');
  const names = [...new Set(list.filter(c => c.write).map(c => c.name))];
  const always = el('button', 'btn sec', 'อนุมัติตลอดงานนี้');
  always.title = 'ไม่ต้องถามอีกสำหรับ ' + names.join(', ') + ' จนกว่าคุณจะพิมพ์ข้อความใหม่';
  ok.type = no.type = always.type = 'button';
  const decide = async (all, remember) => {
    const dec = {};
    card.querySelectorAll('input[data-id]').forEach(cb => { dec[cb.dataset.id] = all === false ? false : cb.checked; });
    ok.disabled = no.disabled = true;
    pendBox.replaceChildren();
    if (!turn) newTurn();
    showThinking(all === false ? 'กำลังแจ้งผู้ช่วย…' : 'กำลังรันคำสั่งที่อนุมัติ…');
    await call('aiapprove', { chat: chatId, decisions: JSON.stringify(dec), remember: remember ? '1' : '0' });
  };
  ok.onclick = () => decide(true, false);
  always.onclick = () => decide(true, true);
  no.onclick = () => decide(false, false);
  btns.append(ok, always, no);
  card.append(btns);
  if (names.length) card.append(el('div', 'small muted', '"อนุมัติตลอดงานนี้" = ผู้ช่วยรัน ' + names.join(', ') + ' ต่อได้เองโดยไม่ถาม จนกว่าคุณจะพิมพ์ข้อความใหม่ (ยกเลิกได้ทุกเมื่อ) — ตรวจชื่ออุปกรณ์ด้านบนให้ถูกก่อน'));
  pendBox.append(card);
  toBottom(true);
}

function showAuto(list) {
  const bar = document.getElementById('aiauto');
  if (!bar) return;
  bar.replaceChildren();
  bar.hidden = !(list && list.length);
  if (bar.hidden) return;
  bar.append(el('span', null, 'อนุมัติอัตโนมัติอยู่: '), el('b', null, list.join(', ')), el('span', 'muted', ' — จนกว่าจะพิมพ์ข้อความใหม่'));
  const x = el('button', 'btn sm sec', 'ยกเลิก'); x.type = 'button';
  x.onclick = async () => { x.disabled = true; try { await post('aiautoclear', { chat: form.chat.value }); showAuto([]); } catch (_) { x.disabled = false; } };
  bar.append(x);
}

function setBusy(on) {
  busy = on;
  form.querySelector('.sendbtn').disabled = on;
  form.classList.toggle('busy', on);
}

function handleEvent(e, ctx) {
  if (e.type === 'start' || (e.type === 'done' && e.chat)) {
    if (e.chat && String(form.chat.value) !== String(e.chat)) {
      form.chat.value = e.chat;
      history.replaceState(null, '', 'index.php?p=ai&chat=' + e.chat);
    }
  }
  if (e.type === 'thinking') showThinking(e.step > 1 ? 'กำลังวิเคราะห์ผลลัพธ์…' : 'กำลังคิด…');
  if (e.type === 'tool_start') {
    const row = stepRow(e.id, e.name, null);
    if (e.auto && !row.querySelector('.step-auto')) row.querySelector('summary').append(el('span', 'step-auto', 'อนุมัติอัตโนมัติ' + (e.label ? ' ' + e.label : '')));
    setStep(row, 'run');
    turn.steps.open = false;
    showThinking('กำลังเรียก ' + e.name + '…');
  }
  if (e.type === 'tool_progress') showThinking(e.text);
  if (e.type === 'tool_done') { const row = turn?.stepMap.get(e.id); if (row) setStep(row, e.ok ? 'ok' : 'bad'); }
  if (e.type === 'message') { ctx.seen.add(e.message.id); addMessage(e.message, true); }
  if (e.type === 'done') {
    // ข้อความของผู้ใช้แสดงไปแล้วตอนกดส่ง จึงข้าม (กันฟองข้อความซ้ำ)
    (e.messages || []).forEach(m => { if (m.role !== 'user' && !ctx.seen.has(m.id)) addMessage(m, true); });
    hideThinking();
    showPending(e.pending, e.chat);
    showAuto(e.auto || []);
    if (!e.ok || e.error) {
      if (!turn) newTurn();
      turn.body.append(el('div', 'aierr', e.error));
      if (ctx.text && !(e.messages || []).length) form.text.value = ctx.text;
    }
    ctx.done = true;
  }
}

async function call(page, data, text) {
  setBusy(true);
  const ctx = { seen: new Set(), done: false, text };
  try {
    const fd = new FormData();
    fd.append('_csrf', csrf); fd.append('stream', '1');
    for (const [k, v] of Object.entries(data)) fd.append(k, v);
    const r = await fetch('index.php?p=' + page, { method: 'POST', body: fd, headers: { 'X-CSRF-Token': csrf } });
    const ctype = r.headers.get('Content-Type') || '';
    if (ctype.includes('ndjson') && r.body) {
      const reader = r.body.getReader(), dec = new TextDecoder();
      let buf = '';
      for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        buf += dec.decode(value, { stream: true });
        let nl;
        while ((nl = buf.indexOf('\n')) >= 0) {
          const line = buf.slice(0, nl).trim(); buf = buf.slice(nl + 1);
          if (line) { try { handleEvent(JSON.parse(line), ctx); } catch (_) { /* บรรทัดเสีย ข้าม */ } }
        }
      }
      if (buf.trim()) { try { handleEvent(JSON.parse(buf), ctx); } catch (_) {} }
      if (!ctx.done) throw new Error('การเชื่อมต่อขาดก่อนได้ผลลัพธ์');
    } else {
      const t = await r.text();
      let j; try { j = JSON.parse(t); } catch (_) { throw new Error('เซิร์ฟเวอร์ตอบกลับผิดรูปแบบ (HTTP ' + r.status + ')'); }
      handleEvent({ type: 'done', ...j }, ctx);
    }
  } catch (err) {
    hideThinking();
    if (!turn) newTurn();
    turn.body.append(el('div', 'aierr', err.message + ' — งานอาจยังทำต่อบนเซิร์ฟเวอร์ รีเฟรชหน้าเพื่อดูผลล่าสุด'));
  }
  setBusy(false);
  toBottom();
  if (!touch) form.text.focus();   // มือถือ: ไม่เปิดคีย์บอร์ดเองทุกครั้งที่ตอบเสร็จ
}

// มือถือ: Enter = ขึ้นบรรทัด (ส่งด้วยปุ่ม) · หน้าแชทสูงเท่าพื้นที่เหนือคีย์บอร์ด ช่องพิมพ์จึงไม่ถูกบัง
const touch = matchMedia('(pointer:coarse)').matches;
function fitViewport() {
  const vv = window.visualViewport;
  if (!vv || !form) return;
  if (innerWidth > 1000) { document.documentElement.style.removeProperty('--app-h'); return; }
  const stick = nearBottom();
  document.documentElement.style.setProperty('--app-h', Math.round(vv.height) + 'px');
  // iOS เลื่อนทั้งหน้าขึ้นเมื่อคีย์บอร์ดเปิด — ดึงกลับให้หัวหน้าอยู่ที่เดิม
  if (window.scrollY) window.scrollTo(0, 0);
  if (stick) toBottom(true);
}

function autoGrow() {
  const t = form.text;
  t.style.height = 'auto';
  t.style.height = Math.min(t.scrollHeight, 220) + 'px';
}

if (form) {
  const data = JSON.parse(document.getElementById('aidata').textContent || '{}');
  (data.messages || []).forEach(m => addMessage(m, false));
  showPending(data.pending, form.chat.value);
  showAuto(data.auto || []);
  toBottom(true);

  form.addEventListener('submit', e => {
    e.preventDefault();
    const text = form.text.value.trim();
    if (!text || busy) return;
    if (pendBox.childElementCount) { pendBox.querySelector('.approve')?.classList.add('shake'); setTimeout(() => pendBox.querySelector('.approve')?.classList.remove('shake'), 500); return; }
    log.querySelector('.aiempty')?.remove();
    showAuto([]);
    addMessage({ role: 'user', text }, true);
    form.text.value = ''; autoGrow();
    newTurn();
    showThinking('กำลังคิด…');
    toBottom(true);
    call('aisend', { chat: form.chat.value, text, model: form.model.value, tools: form.tools.checked ? '1' : '0' }, text);
  });
  form.text.addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && !touch) { e.preventDefault(); form.requestSubmit(); }
  });
  form.text.addEventListener('input', autoGrow);
  if (window.visualViewport) {
    visualViewport.addEventListener('resize', fitViewport);
    visualViewport.addEventListener('scroll', fitViewport);
    fitViewport();
  }
  form.text.addEventListener('focus', () => setTimeout(() => { fitViewport(); toBottom(true); }, 300));
  document.addEventListener('click', e => {
    const ex = e.target.closest('.aichip');
    if (ex) { form.text.value = ex.textContent; autoGrow(); form.text.focus(); }
  });
}
