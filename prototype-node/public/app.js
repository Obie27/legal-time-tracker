// Fork A front end: our own PDF viewer with the timer panel beside it. Vanilla JS, no build step.
// Every dynamic value goes through e() before it is put into HTML.

const $ = (selector) => document.querySelector(selector);
const e = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
const rand = (cents) => 'R ' + (cents / 100).toLocaleString('en-ZA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const pad = (n) => String(n).padStart(2, '0');
const hms = (sec) => `${Math.floor(sec / 3600)}:${pad(Math.floor(sec / 60) % 60)}:${pad(sec % 60)}`;
// SAST has no daylight saving: a fixed +02:00 offset is exact.
const sastLocal = (iso) => new Date(Date.parse(iso) + 2 * 3600e3).toISOString().slice(0, 16);
const fromLocal = (v) => v + ':00+02:00';
const sastTime = (iso) => sastLocal(iso).slice(11);
const OFFICE_ROLES = ['partner', 'billing_admin'];
const IDLE_MS = Number(localStorage.getItem('idleSeconds') || 300) * 1000;
const STALE_HEARTBEAT_MS = 90e3;

const state = {
  users: [], user: null, setup: null, docId: null, pdfToken: 0,
  timer: { log: null, offset: 0 }, draft: { matter_id: '', activity: 'consultation', contract_id: '' },
  logMonth: sastLocal(new Date().toISOString()).slice(0, 7), onlyMine: false,
  billMonth: sastLocal(new Date().toISOString()).slice(0, 7), preview: [], overrides: {},
};

// ---------- plumbing ----------
async function api(method, path, body) {
  const res = await fetch(path, {
    method,
    headers: { 'content-type': 'application/json', 'x-user-id': state.user.id },
    body: body ? JSON.stringify(body) : undefined,
  });
  const isJson = (res.headers.get('content-type') || '').includes('json');
  const data = isJson ? await res.json() : await res.blob();
  if (!res.ok) throw Object.assign(new Error((isJson && data.error) || 'Request failed'), { data });
  return data;
}

function toast(message, isError = false) {
  const el = $('#toast');
  el.textContent = message;
  el.className = isError ? 'err' : '';
  el.style.display = 'block';
  clearTimeout(toast.timer);
  toast.timer = setTimeout(() => { el.style.display = 'none'; }, isError ? 6000 : 3000);
}

async function run(fn) {
  try { await fn(); } catch (err) { toast(err.message, true); }
}

/** Shows a dialog. Resolves { value, data } where value is the clicked button's value, or null when cancelled. */
function modal({ title, html, actions = [{ label: 'Save', value: 'ok', primary: true }], cancel = true }) {
  const dlg = $('#dlg');
  const form = $('#dlgform');
  const buttons = actions.map((a) => `<button class="btn ${a.primary ? 'primary' : ''}" value="${e(a.value)}">${e(a.label)}</button>`).join('');
  form.innerHTML = `<h2>${e(title)}</h2>${html}<div class="row" style="margin-top:12px;justify-content:flex-end">
    ${cancel ? '<button class="btn" value="cancel" formnovalidate>Cancel</button>' : ''}${buttons}</div>`;
  dlg.returnValue = '';
  return new Promise((resolve) => {
    dlg.onclose = () => resolve({
      value: dlg.returnValue === '' || dlg.returnValue === 'cancel' ? null : dlg.returnValue,
      data: Object.fromEntries(new FormData(form)),
    });
    dlg.showModal();
  });
}

const options = (list, value, label, selected, blank) =>
  (blank !== undefined ? `<option value="">${e(blank)}</option>` : '') +
  list.map((x) => `<option value="${e(value(x))}" ${value(x) === selected ? 'selected' : ''}>${e(label(x))}</option>`).join('');
const activityOptions = (selected) =>
  options(Object.entries(state.setup.activities).filter(([k, a]) => a.active || k === selected), ([k]) => k, ([, a]) => a.label, selected);
const matterLabel = (m) => `${m.ref} · ${m.client_name}`;
const contractLabel = (k) => `${k.title} (${k.matter_ref})`;
const isOffice = () => OFFICE_ROLES.includes(state.user.role);

// ---------- start up ----------
async function init() {
  state.users = await (await fetch('/api/users')).json();
  const saved = localStorage.getItem('userId');
  state.user = state.users.find((u) => u.id === saved) || state.users.find((u) => u.role === 'fee_earner') || state.users[0];
  if (!state.user) {
    document.querySelector('main').innerHTML = '<p>No users yet. Run <code>npm run seed</code>, then reload.</p>';
    return;
  }
  $('#user').innerHTML = options(state.users, (u) => u.id, (u) => `${u.name} (${u.role.replace('_', ' ')})`, state.user.id);
  await loadAll();
  const returned = new URLSearchParams(location.search).get('xero');
  if (returned) {
    history.replaceState(null, '', '/');
    await showTab('xero');
    toast(returned === 'connected' ? 'Connected to Xero' : 'Xero sign-in failed. See the server log.', returned !== 'connected');
  }
}

async function loadAll() {
  $('#tab-billing').style.display = isOffice() ? '' : 'none';
  $('#tab-xero').style.display = isOffice() ? '' : 'none';
  await loadSetup();
  await loadTimer();
  renderDocList();
  renderTimer();
  await showTab(document.querySelector('nav .on').dataset.tab);
  await offerRecovery();
}

async function loadSetup() { state.setup = await api('GET', '/api/setup'); }
async function loadTimer() {
  const { log, now } = await api('GET', '/api/timer');
  state.timer = { log, offset: Date.parse(now) - Date.now() };
}

async function showTab(tab) {
  document.querySelectorAll('nav button').forEach((b) => b.classList.toggle('on', b.dataset.tab === tab));
  document.querySelectorAll('main > section').forEach((s) => s.classList.toggle('on', s.id === tab));
  if (tab === 'logs') await renderLogs();
  if (tab === 'billing') await renderBilling();
  if (tab === 'setup') renderSetup();
  if (tab === 'fees') await renderFees();
  if (tab === 'xero') await renderXero();
}

// ---------- documents + viewer ----------
function renderDocList() {
  const { matters, documents } = state.setup;
  const groups = matters.map((m) => {
    const docs = documents.filter((d) => d.matter_id === m.id);
    if (!docs.length) return '';
    return `<h3>${e(matterLabel(m))}</h3>` + docs.map((d) =>
      `<button class="doc ${d.id === state.docId ? 'on' : ''}" data-act="openDoc" data-id="${e(d.id)}">${e(d.title)}</button>`).join('');
  }).join('');
  $('#doclist').innerHTML = `<h2>Documents</h2>${groups || '<p class="muted">No documents yet.</p>'}
    <h3>Upload a PDF</h3>
    <form data-form="upload">
      <label>Matter</label><select name="matter_id" required>${options(matters, (m) => m.id, matterLabel, '')}</select>
      <label>Title</label><input name="title" required maxlength="120">
      <label>File (PDF, max 20 MB)</label><input type="file" name="file" accept="application/pdf" required>
      <p><button class="btn primary">Upload</button></p>
    </form>`;
}

let pdfjs;
async function renderPdf(id) {
  const token = ++state.pdfToken;
  const viewer = $('#viewer');
  viewer.innerHTML = '<p class="muted">Loading…</p>';
  pdfjs ??= await import('/vendor/pdf.min.mjs');
  pdfjs.GlobalWorkerOptions.workerSrc = '/vendor/pdf.worker.min.mjs';
  const bytes = await (await fetch(`/api/documents/${id}/file`, { headers: { 'x-user-id': state.user.id } })).arrayBuffer();
  const pdf = await pdfjs.getDocument({ data: new Uint8Array(bytes) }).promise;
  if (token !== state.pdfToken) return;
  viewer.innerHTML = '';
  for (let n = 1; n <= Math.min(pdf.numPages, 60); n++) {
    const page = await pdf.getPage(n);
    const viewport = page.getViewport({ scale: 1.3 });
    const canvas = document.createElement('canvas');
    canvas.width = viewport.width;
    canvas.height = viewport.height;
    viewer.append(canvas);
    await page.render({ canvas, viewport }).promise;
    if (token !== state.pdfToken) return;
  }
  if (pdf.numPages > 60) viewer.insertAdjacentHTML('beforeend', '<p class="muted">Showing the first 60 pages.</p>');
}

// ---------- timer panel ----------
const currentDoc = () => state.setup.documents.find((d) => d.id === state.docId);

function renderTimer() {
  const panel = $('#timerpanel');
  const { log } = state.timer;
  const { setup } = state;

  if (log) {
    const matter = setup.matters.find((m) => m.id === log.matter_id);
    const doc = setup.documents.find((d) => d.id === log.document_id);
    const short = setup.activities[log.activity].basis === 'short_drafting';
    panel.innerHTML = `<h2>Timer running</h2>
      <p><strong>${e(setup.activities[log.activity].label)}</strong><br>
         <span class="muted">${e(matter ? matterLabel(matter) : '')}${doc ? ' · ' + e(doc.title) : ''}</span></p>
      <div id="clock">0:00:00</div>
      ${short ? '<label>Word count of what you drafted (for per-page billing)</label><input id="words" type="number" min="0" step="1">' : ''}
      <label>Note (internal, never on the invoice)</label><textarea id="note" rows="2" maxlength="500"></textarea>
      <p class="row"><button class="btn primary" data-act="stop">Stop and save</button>
         <button class="btn danger" data-act="discard">Discard</button></p>
      <p class="muted">Started ${e(sastTime(log.started_at))}. Switching document does not stop the timer.</p>`;
    tickClock();
    return;
  }

  const doc = currentDoc();
  if (doc) state.draft.matter_id = doc.matter_id;
  const { matter_id, activity, contract_id } = state.draft;
  const needsContract = setup.activities[activity].basis === 'flat';
  const contracts = setup.contracts.filter((k) => k.matter_id === matter_id);
  panel.innerHTML = `<h2>Start timer</h2>
    <p class="muted">${doc ? 'Document: ' + e(doc.title) : 'No document selected: time will be logged against the matter only.'}</p>
    <label>Matter</label>
    <select data-draft="matter_id" ${doc ? 'disabled' : ''}>${options(setup.matters, (m) => m.id, matterLabel, matter_id, 'Choose a matter')}</select>
    <label>Activity</label><select data-draft="activity">${activityOptions(activity)}</select>
    ${needsContract ? `<label>Contract</label><select data-draft="contract_id">${options(contracts, (k) => k.id, (k) => k.title, contract_id, 'Choose a contract')}</select>` : ''}
    <p><button class="btn primary" data-act="start" ${matter_id ? '' : 'disabled'}>Start timer</button></p>`;
}

function tickClock() {
  const clock = $('#clock');
  const { log, offset } = state.timer;
  if (!clock || !log) return;
  clock.textContent = hms(Math.max(0, Math.floor((Date.now() + offset - Date.parse(log.started_at)) / 1000)));
}
setInterval(tickClock, 1000);

// Heartbeat lets the server know the page is alive, so a closed browser can be recovered at the last-seen time.
setInterval(() => run(async () => {
  if (!state.timer.log) return;
  const { running } = await api('POST', '/api/timer/heartbeat');
  if (!running) { await loadTimer(); renderTimer(); }
}), 30e3);

// ---------- idle detection and recovery ----------
let lastActivity = Date.now();
let dialogOpen = false;
for (const type of ['mousemove', 'keydown', 'scroll', 'click', 'touchstart', 'wheel']) {
  addEventListener(type, () => { lastActivity = Date.now(); }, { passive: true, capture: true });
}

setInterval(() => run(async () => {
  if (!state.timer.log || dialogOpen || Date.now() - lastActivity < IDLE_MS) return;
  dialogOpen = true;
  const since = new Date(lastActivity);
  const minutes = Math.round((Date.now() - lastActivity) / 60e3);
  const { value } = await modal({
    title: 'Are you still working?',
    html: `<p>No activity since <strong>${e(sastTime(since.toISOString()))}</strong> (${minutes} min ago).</p>`,
    actions: [{ label: `Stop timer at ${sastTime(since.toISOString())}`, value: 'stop' }, { label: 'Keep all the time', value: 'keep', primary: true }],
    cancel: false,
  });
  dialogOpen = false;
  lastActivity = Date.now();
  if (value === 'stop') await stopTimer({ at: since.toISOString(), stop_reason: 'idle' });
}), 5e3);

async function offerRecovery() {
  const { log, offset } = state.timer;
  if (!log || Date.now() + offset - Date.parse(log.last_seen_at) < STALE_HEARTBEAT_MS) return;
  dialogOpen = true;
  const { value } = await modal({
    title: 'A timer was left running',
    html: `<p>This page was closed while a timer was running. Last seen at <strong>${e(sastTime(log.last_seen_at))}</strong>.</p>`,
    actions: [{ label: `Stop at ${sastTime(log.last_seen_at)}`, value: 'stop' }, { label: 'Keep running (count the gap)', value: 'keep', primary: true }],
    cancel: false,
  });
  dialogOpen = false;
  lastActivity = Date.now();
  if (value === 'stop') await stopTimer({ at: log.last_seen_at, stop_reason: 'recovered' });
}

async function stopTimer(body) {
  const saved = await api('POST', '/api/timer/stop', body);
  state.timer.log = null;
  renderTimer();
  toast(`Saved ${Math.ceil(saved.duration_seconds / 60)} min`);
  if (state.setup.activities[saved.activity].basis === 'short_drafting' && !saved.words) toast('Saved. Add a word count in Time logs so this can be billed per page.');
}

// ---------- time logs tab ----------
async function renderLogs() {
  const box = $('#logs');
  const logs = await api('GET', `/api/logs?month=${state.logMonth}${state.onlyMine ? '&mine=1' : ''}`);
  const rows = logs.map((l) => {
    const status = l.voided_at ? '<span class="badge">voided</span>'
      : !l.ended_at ? '<span class="badge">running</span>'
      : l.invoice_number ? `<span class="badge">${e(l.invoice_number)}</span>` : 'unbilled';
    const editable = l.ended_at && !l.voided_at && !l.invoice_id && (l.user_id === state.user.id || isOffice());
    const dur = l.duration_seconds === null ? '' : `${hms(l.duration_seconds)} <span class="muted">(${Math.ceil(l.duration_seconds / 60)} min billed)</span>`;
    return `<tr>
      <td>${e(sastLocal(l.started_at).replace('T', ' '))}</td><td>${e(l.user_name)}</td>
      <td>${e(l.client_name)}<br><span class="muted">${e(l.matter_ref)}${l.document_title ? ' · ' + e(l.document_title) : ''}</span></td>
      <td>${e(state.setup.activities[l.activity]?.label || l.activity)}${l.source === 'manual' ? ' <span class="badge">manual</span>' : ''}</td>
      <td>${dur}</td><td class="num">${l.words ?? ''}</td><td>${status}${l.edits ? ` <span class="badge">${l.edits} change(s)</span>` : ''}</td>
      <td style="white-space:nowrap">${editable ? `<button class="btn small" data-act="editLog" data-id="${e(l.id)}">Edit</button>
        <button class="btn small danger" data-act="voidLog" data-id="${e(l.id)}">Void</button>` : ''}
        <button class="btn small" data-act="history" data-id="${e(l.id)}">History</button></td></tr>`;
  }).join('');
  box.innerHTML = `<div class="row" style="margin-bottom:12px">
      <input type="month" id="logmonth" value="${e(state.logMonth)}" style="width:auto">
      ${isOffice() ? `<label style="margin:0"><input type="checkbox" id="onlymine" style="width:auto" ${state.onlyMine ? 'checked' : ''}> Only mine</label>` : ''}
      <button class="btn primary" data-act="manualLog">Add time manually</button></div>
    <table><thead><tr><th>Started</th><th>Fee-earner</th><th>Client / matter</th><th>Activity</th><th>Duration</th><th class="num">Words</th><th>Status</th><th></th></tr></thead>
    <tbody>${rows || '<tr><td colspan="8" class="muted">No time logged this month.</td></tr>'}</tbody></table>`;
}

function logForm(log) {
  const { matters, contracts } = state.setup;
  return `<label>Matter</label><select name="matter_id" required>${options(matters, (m) => m.id, matterLabel, log?.matter_id || '')}</select>
    <label>Activity</label><select name="activity">${activityOptions(log?.activity)}</select>
    <label>Contract (only for fixed-fee contract time)</label><select name="contract_id">${options(contracts, (k) => k.id, contractLabel, log?.contract_id || '', 'None')}</select>
    <label>Words drafted (for short drafting)</label><input name="words" type="number" min="0" value="${e(log?.words ?? '')}">
    <label>Note (internal)</label><input name="note" maxlength="500" value="${e(log?.note ?? '')}">`;
}

const actions = {
  async openDoc({ id }) {
    state.docId = id;
    renderDocList();
    renderTimer();
    await renderPdf(id);
  },

  async start() {
    const { matter_id, activity, contract_id } = state.draft;
    try {
      const { log, now } = await api('POST', '/api/timer/start', {
        matter_id, activity, contract_id: contract_id || null,
        document_id: currentDoc() && currentDoc().matter_id === matter_id ? state.docId : null,
      });
      state.timer = { log, offset: Date.parse(now) - Date.now() };
      lastActivity = Date.now();
    } catch (err) {
      if (err.data && err.data.running) { await loadTimer(); } else throw err;
    }
    renderTimer();
  },

  async stop() {
    const words = $('#words') && $('#words').value !== '' ? Number($('#words').value) : null;
    await stopTimer({ words, note: $('#note').value });
  },

  async discard() {
    const { value, data } = await modal({ title: 'Discard this timer?', html: '<label>Reason</label><input name="reason" required minlength="3">', actions: [{ label: 'Discard', value: 'ok', primary: true }] });
    if (value !== 'ok') return;
    await api('POST', `/api/logs/${state.timer.log.id}/void`, { reason: data.reason });
    state.timer.log = null;
    renderTimer();
    toast('Timer discarded');
  },

  async manualLog() {
    const startDefault = sastLocal(new Date(Date.now() - 3600e3).toISOString());
    const { value, data } = await modal({
      title: 'Add time manually',
      html: `${logForm(null)}<label>Start</label><input name="started_at" type="datetime-local" required value="${startDefault}">
        <label>Minutes</label><input name="minutes" type="number" min="1" max="960" required>
        <label>Reason (e.g. call not timed)</label><input name="reason" required minlength="3">`,
    });
    if (value !== 'ok') return;
    await api('POST', '/api/logs', {
      matter_id: data.matter_id, activity: data.activity, contract_id: data.contract_id || null,
      words: data.words === '' ? null : Number(data.words), note: data.note || null,
      started_at: fromLocal(data.started_at), minutes: Number(data.minutes), reason: data.reason,
    });
    toast('Time added');
    await renderLogs();
  },

  async editLog({ id }) {
    const log = (await api('GET', `/api/logs?month=${state.logMonth}`)).find((l) => l.id === id);
    const { value, data } = await modal({
      title: 'Edit time log',
      html: `${logForm(log)}<label>Start</label><input name="started_at" type="datetime-local" required value="${sastLocal(log.started_at)}">
        <label>End</label><input name="ended_at" type="datetime-local" required value="${sastLocal(log.ended_at)}">
        <label>Reason for the change (kept in the audit trail)</label><input name="reason" required minlength="3">`,
    });
    if (value !== 'ok') return;
    await api('PATCH', `/api/logs/${id}`, {
      matter_id: data.matter_id, activity: data.activity, contract_id: data.contract_id || null,
      words: data.words === '' ? null : Number(data.words), note: data.note || null,
      started_at: fromLocal(data.started_at), ended_at: fromLocal(data.ended_at), reason: data.reason,
    });
    toast('Time log updated');
    await renderLogs();
  },

  async voidLog({ id }) {
    const { value, data } = await modal({ title: 'Void this time log?', html: '<label>Reason</label><input name="reason" required minlength="3">', actions: [{ label: 'Void', value: 'ok', primary: true }] });
    if (value !== 'ok') return;
    await api('POST', `/api/logs/${id}/void`, { reason: data.reason });
    toast('Time log voided');
    await renderLogs();
  },

  async history({ id }) {
    const trail = await api('GET', `/api/audit?entity=time_log&id=${id}`);
    const rows = trail.map((a) => {
      const before = a.before_json ? JSON.parse(a.before_json) : {};
      const after = a.after_json ? JSON.parse(a.after_json) : {};
      const changes = a.action === 'edit'
        ? Object.keys(after).filter((k) => String(before[k] ?? '') !== String(after[k] ?? '')).map((k) => `${k}: ${before[k] ?? '–'} → ${after[k] ?? '–'}`).join('<br>')
        : '';
      return `<tr><td>${e(sastLocal(a.at).replace('T', ' '))}</td><td>${e(a.user_name)}</td><td>${e(a.action)}</td><td>${changes.split('<br>').map(e).join('<br>')}${a.reason ? `<br><em>${e(a.reason)}</em>` : ''}</td></tr>`;
    }).join('');
    await modal({ title: 'History', html: `<table><tbody>${rows}</tbody></table>`, actions: [], });
  },

  // ----- setup tab -----
  async revision({ id }) {
    const result = await api('POST', `/api/contracts/${id}/revision`);
    toast(result.over_limit ? `Round ${result.revision_rounds}: over the ${state.setup.max_revision_rounds} included. Record the hourly notice.` : `Revision round ${result.revision_rounds} recorded`);
    await refreshSetup();
  },
  async hourlyNotice({ id }) {
    const { value, data } = await modal({
      title: 'Record written notice: further work billed hourly',
      html: '<label>Reason (e.g. third-party negotiation, third revision round)</label><input name="reason" required minlength="3">',
    });
    if (value !== 'ok') return;
    await api('POST', `/api/contracts/${id}/hourly-notice`, { reason: data.reason });
    toast('Notice recorded');
    await refreshSetup();
  },
  async approveDisb({ id }) {
    await api('POST', `/api/disbursements/${id}/approve`);
    await refreshSetup();
  },

  // ----- fees tab -----
  addActivity() {
    $('#acttable tbody').insertAdjacentHTML('beforeend', activityRow({ label: '', basis: 'hourly', active: true }));
  },
  addTier() {
    $('#tiertable tbody').insertAdjacentHTML('beforeend', tierRow({ contracts: '', name: '', discount: '', rate_cents: 0, months: 6 }));
  },
  removeRow(_data, el) { el.closest('tr').remove(); },

  async saveFees() {
    const v = (id) => $(`#${id}`).value;
    const rows = (selector) => [...document.querySelectorAll(selector)];
    const body = {
      reason: v('f_reason'),
      settings: {
        default_hourly_cents: Math.round(Number(v('f_hourly')) * 100), per_page_cents: Math.round(Number(v('f_page')) * 100),
        flat_fee_cents: Math.round(Number(v('f_flat')) * 100), words_per_page: Number(v('f_words')),
        short_limit_minutes: Number(v('f_short')), max_revision_rounds: Number(v('f_rounds')),
        vat_rate: Number(v('f_vat')) / 100, rounding: v('f_rounding'),
      },
      activities: rows('#acttable tbody tr').map((tr) => ({
        key: tr.dataset.key || undefined, label: tr.querySelector('.a-label').value,
        basis: tr.querySelector('.a-basis').value, active: tr.querySelector('.a-active').checked,
      })),
      tiers: rows('#tiertable tbody tr').map((tr) => ({
        contracts: Number(tr.querySelector('.t-contracts').value), name: tr.querySelector('.t-name').value,
        discount: tr.querySelector('.t-discount').value, rate_cents: Math.round(Number(tr.querySelector('.t-rate').value) * 100),
        months: Number(tr.querySelector('.t-months').value),
      })),
    };
    await api('PUT', '/api/fees', body);
    toast('Fees saved. They apply to the next billing run.');
    await loadSetup();
    renderTimer();
    await renderFees();
  },

  async saveRate({ id }) {
    const rand_ = Number($(`#rate_${id}`).value);
    const { value, data } = await modal({ title: 'Change hourly rate', html: '<label>Reason</label><input name="reason" required minlength="3">' });
    if (value !== 'ok') return;
    await api('PUT', `/api/users/${id}/rate`, { rate_cents: Math.round(rand_ * 100), reason: data.reason });
    toast('Rate saved');
    await renderFees();
  },

  // ----- xero tab -----
  async xeroConsent() {
    if (!$('#xeroack').checked) throw new Error('Tick the acknowledgement first');
    await api('POST', '/api/xero/consent', { accept: true });
    await renderXero();
  },
  async xeroConnect() {
    const { url } = await api('POST', '/api/xero/connect');
    location.href = url;
  },
  async xeroDisconnect() {
    const { value } = await modal({ title: 'Disconnect Xero?', html: '<p>Nothing is deleted in Xero or here. Invoices already sent stay in Xero.</p>', actions: [{ label: 'Disconnect', value: 'ok', primary: true }] });
    if (value !== 'ok') return;
    await api('POST', '/api/xero/disconnect');
    await renderXero();
  },
  async xeroTenant() {
    await api('POST', '/api/xero/tenant', { tenant_id: $('#xerotenant').value });
    await renderXero();
  },
  async xeroRefresh() {
    await api('POST', '/api/xero/refresh-reference');
    toast('Accounts and tax rates refreshed');
    await renderXero();
  },
  async xeroSaveMap() {
    await api('POST', '/api/xero/mappings', { sales_account: $('#xeroaccount').value, tax_type: $('#xerotax').value });
    toast('Mapping saved');
    await renderXero();
  },
  async xeroSend() {
    const results = await api('POST', '/api/xero/send');
    state.xeroResults = results;
    toast(results.length ? `${results.filter((r) => r.status === 'sent').length} of ${results.length} sent` : 'Nothing to send');
    await renderXero();
  },

  // ----- billing tab -----
  async adjust({ key }) {
    const { value, data } = await modal({
      title: 'Adjust this line',
      html: '<label>New amount ex VAT (R)</label><input name="amount" type="number" min="0" step="0.01" required><label>Reason</label><input name="reason" required minlength="3">',
    });
    if (value !== 'ok') return;
    state.overrides[key] = { amount_cents: Math.round(Number(data.amount) * 100), reason: data.reason };
    renderBillingCards();
  },
  async writeOff({ key }) {
    const { value, data } = await modal({ title: 'Write this line off', html: '<label>Reason</label><input name="reason" required minlength="3">', actions: [{ label: 'Write off', value: 'ok', primary: true }] });
    if (value !== 'ok') return;
    state.overrides[key] = { exclude: true, reason: data.reason };
    renderBillingCards();
  },
  clearOverride({ key }) { delete state.overrides[key]; renderBillingCards(); },

  async approve({ client }) {
    const draft = state.preview.find((p) => p.client_id === client);
    const overrides = {};
    for (const l of draft.lines) if (state.overrides[l.key]) overrides[l.key] = state.overrides[l.key];
    const invoice = await api('POST', '/api/billing/approve', { month: state.billMonth, client_id: client, overrides });
    toast(`Approved ${invoice.number}: ${rand(invoice.total_cents)} incl. VAT`);
    await renderBilling();
  },
  async viewInvoice({ id }) {
    const inv = await api('GET', `/api/invoices/${id}`);
    const rows = inv.lines.map((l) => `<tr><td>${e(l.date)}</td><td>${e(l.description)}${l.override_reason ? `<br><em class="muted">Adjusted: ${e(l.override_reason)}</em>` : ''}</td><td class="num">${l.minutes ?? ''}</td><td class="num">${rand(l.amount_cents)}</td></tr>`).join('');
    await modal({
      title: `${inv.number} · ${inv.client_name}`,
      html: `<table><thead><tr><th>Date</th><th>Description</th><th class="num">Min</th><th class="num">Amount</th></tr></thead><tbody>${rows}</tbody></table>
        <p class="num">Subtotal ${rand(inv.subtotal_cents)} · VAT ${rand(inv.vat_cents)} · <strong>Total ${rand(inv.total_cents)}</strong></p>`,
      actions: [],
    });
  },
  async csv({ id, number }) {
    const blob = await api('GET', `/api/invoices/${id}/csv`);
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${number}.csv`;
    a.click();
    URL.revokeObjectURL(a.href);
  },
  async voidInvoice({ id }) {
    const { value, data } = await modal({
      title: 'Void this invoice?',
      html: '<p>Its time, contracts and disbursements become billable again.</p><label>Reason</label><input name="reason" required minlength="3">',
      actions: [{ label: 'Void invoice', value: 'ok', primary: true }],
    });
    if (value !== 'ok') return;
    const res = await api('POST', `/api/invoices/${id}/void`, { reason: data.reason });
    toast(res.xero_warning || 'Invoice voided', Boolean(res.xero_warning));
    await renderBilling();
  },
};

// ---------- billing tab ----------
async function renderBilling() {
  if (!isOffice()) { $('#billing').innerHTML = '<p class="muted">Billing is for billing admins and partners.</p>'; return; }
  state.preview = await api('GET', `/api/billing/preview?month=${state.billMonth}`);
  const invoices = await api('GET', '/api/invoices');
  const invRows = invoices.map((i) => `<tr><td>${e(i.number)}</td><td>${e(i.client_name)}</td><td>${e(i.period)}</td>
    <td class="num">${rand(i.total_cents)}</td><td>${i.status === 'void' ? '<span class="badge">void</span>' : 'approved'}</td>
    <td>${i.xero_status ? `<span class="badge" title="${e(i.xero_error)}">Xero: ${e(i.xero_status)}</span>` : ''}</td>
    <td style="white-space:nowrap"><button class="btn small" data-act="viewInvoice" data-id="${e(i.id)}">View</button>
      <button class="btn small" data-act="csv" data-id="${e(i.id)}" data-number="${e(i.number)}">CSV</button>
      ${i.status === 'approved' ? `<button class="btn small danger" data-act="voidInvoice" data-id="${e(i.id)}">Void</button>` : ''}</td></tr>`).join('');
  $('#billing').innerHTML = `<div class="row" style="margin-bottom:12px"><h2 style="margin:0">Billing run</h2>
      <input type="month" id="billmonth" value="${e(state.billMonth)}" style="width:auto"></div>
    <div id="cards"></div>
    <h2>Invoices</h2><table><thead><tr><th>Number</th><th>Client</th><th>Period</th><th class="num">Total incl. VAT</th><th>Status</th><th>Xero</th><th></th></tr></thead>
    <tbody>${invRows || '<tr><td colspan="7" class="muted">None yet.</td></tr>'}</tbody></table>`;
  renderBillingCards();
}

function renderBillingCards() {
  const cards = state.preview.map((draft) => {
    let blocked = draft.warnings.some((w) => w.includes('timer(s) still running'));
    let subtotal = 0;
    const rows = draft.lines.map((l) => {
      const o = state.overrides[l.key];
      const amount = o ? (o.exclude ? 0 : o.amount_cents) : l.amount_cents;
      subtotal += amount;
      const unresolved = l.flag && !o;
      if (unresolved) blocked = true;
      const qty = [l.minutes ? `${l.minutes} min` : '', l.kind === 'per_page' && l.qty ? `${l.qty} pp` : ''].filter(Boolean).join(' · ');
      return `<tr class="${unresolved ? 'flag' : ''}"><td>${e(l.date)}</td>
        <td>${e(l.description)}${unresolved ? `<br><span class="bad">${e(l.flag)}</span>` : ''}${o ? `<br><span class="badge">${o.exclude ? 'written off' : 'adjusted'}: ${e(o.reason)}</span>` : ''}</td>
        <td>${e(qty)}</td><td class="num">${l.unit_cents === null ? '' : rand(l.unit_cents)}</td>
        <td class="num">${o && l.amount_cents !== amount ? `<s class="muted">${rand(l.amount_cents)}</s> ` : ''}${rand(amount)}</td>
        <td style="white-space:nowrap">${o ? `<button class="btn small" data-act="clearOverride" data-key="${e(l.key)}">Undo</button>`
          : `<button class="btn small" data-act="adjust" data-key="${e(l.key)}">Adjust</button><button class="btn small" data-act="writeOff" data-key="${e(l.key)}">Write off</button>`}</td></tr>`;
    }).join('');
    const vat = Math.round(subtotal * draft.vat_rate);
    return `<div class="card"><h2>${e(draft.client_name)}</h2>
      ${draft.warnings.map((w) => `<div class="warn">${e(w)}</div>`).join('')}
      <table><thead><tr><th>Date</th><th>Description</th><th>Time / qty</th><th class="num">Rate</th><th class="num">Amount ex VAT</th><th></th></tr></thead><tbody>${rows}</tbody></table>
      <p class="row" style="justify-content:flex-end">Subtotal ${rand(subtotal)} · VAT ${+(draft.vat_rate * 100).toFixed(2)}% ${rand(vat)} · <strong>Total ${rand(subtotal + vat)}</strong>
        <button class="btn primary" data-act="approve" data-client="${e(draft.client_id)}" ${blocked ? 'disabled' : ''}>Approve invoice</button></p></div>`;
  }).join('');
  $('#cards').innerHTML = cards || '<p class="muted">Nothing to bill for this month.</p>';
}

// ---------- xero tab ----------
async function renderXero() {
  const box = $('#xero');
  if (!isOffice()) { box.innerHTML = '<p class="muted">Xero is for billing admins and partners.</p>'; return; }
  const x = await api('GET', '/api/xero/status');
  const partner = state.user.role === 'partner';
  const connected = x.status === 'connected';
  const ready = connected && x.tenant_id;

  let tenantPicker = '';
  if (connected && !x.tenant_id && partner) {
    const orgs = await api('GET', '/api/xero/tenants');
    tenantPicker = `<label>Xero organisation</label><select id="xerotenant">${options(orgs, (o) => o.tenantId, (o) => o.tenantName, '')}</select>
      <p><button class="btn primary" data-act="xeroTenant">Use this organisation</button></p>`;
  }

  const results = (state.xeroResults || []).map((r) => `<tr><td>${e(r.number)}</td><td>${e(r.status)}</td><td>${e(r.message)}</td></tr>`).join('');
  box.innerHTML = `<div class="forms">
    ${x.configured ? '' : `<div class="card"><h2>Not configured</h2><p>Xero credentials are not set on this server. Copy <code>.env.example</code> to <code>.env</code>, fill in the values and restart.
      The redirect URI registered in Xero must be <code>${e(x.redirect_uri || 'http://127.0.0.1:3100/api/xero/callback')}</code>.</p></div>`}
    <div class="card"><h2>1. POPIA acknowledgement</h2>
      ${x.consented ? '<p class="ok">Recorded.</p>' : `<p>Invoice records (client names, contact details, invoice lines) will be sent to Xero, which stores them outside South Africa.</p>
        <label style="display:flex;gap:8px"><input type="checkbox" id="xeroack" style="width:auto"> The firm is the responsible party, chooses to send these records to its own Xero organisation, and has read Xero's terms and data processing addendum.</label>
        <p><button class="btn primary" data-act="xeroConsent" ${partner ? '' : 'disabled'}>Record acknowledgement</button>${partner ? '' : ' <span class="muted">Partner only</span>'}</p>`}</div>
    <div class="card"><h2>2. Connection</h2>
      <p>Status: <span class="badge">${e(x.status.replace('_', ' '))}</span>${x.tenant_name ? ' · ' + e(x.tenant_name) : ''}</p>
      ${x.last_error ? `<p class="bad">${e(x.last_error)}</p>` : ''}${tenantPicker}
      <p class="row"><button class="btn primary" data-act="xeroConnect" ${x.configured && x.consented && partner ? '' : 'disabled'}>${connected ? 'Reconnect' : 'Connect to Xero'}</button>
        ${connected ? '<button class="btn danger" data-act="xeroDisconnect" ' + (partner ? '' : 'disabled') + '>Disconnect</button>' : ''}</p></div>
    ${ready ? `<div class="card"><h2>3. Map to Xero</h2>
      <p><button class="btn" data-act="xeroRefresh">Refresh accounts and tax rates from Xero</button></p>
      <label>Sales account for invoice lines</label><select id="xeroaccount">${options(x.accounts, (a) => a.code, (a) => `${a.code} · ${a.name}`, x.mappings.sales_account, 'Choose…')}</select>
      <label>Tax rate (15% VAT on sales)</label><select id="xerotax">${options(x.tax_rates, (r) => r.code, (r) => `${r.name} (${r.rate ?? '?'}%)`, x.mappings.tax_type, 'Choose…')}</select>
      <p><button class="btn primary" data-act="xeroSaveMap">Save mapping</button></p></div>
    <div class="card"><h2>4. Send invoices</h2>
      <p class="muted">Sends approved invoices not yet in Xero (up to 25 per click) as authorised invoices. Invoices already in Xero are never changed from here.</p>
      <p><button class="btn primary" data-act="xeroSend" ${x.mappings.sales_account && x.mappings.tax_type ? '' : 'disabled'}>Send approved invoices to Xero</button></p>
      ${results ? `<table><tbody>${results}</tbody></table>` : ''}</div>` : ''}
  </div>`;
}

// ---------- fees tab ----------
const activityRow = (a) => `<tr data-key="${e(a.key || '')}"><td><input class="a-label" value="${e(a.label)}" maxlength="60" style="min-width:260px"></td>
  <td><select class="a-basis">${options(Object.entries(state.bases), ([k]) => k, ([, label]) => label, a.basis)}</select></td>
  <td><input type="checkbox" class="a-active" style="width:auto" ${a.active ? 'checked' : ''}></td></tr>`;
const tierRow = (t) => `<tr><td><input class="t-contracts" type="number" min="2" value="${e(t.contracts)}"></td><td><input class="t-name" value="${e(t.name)}"></td>
  <td><input class="t-discount" value="${e(t.discount)}" placeholder="10%"></td><td><input class="t-rate" type="number" min="0.01" step="0.01" value="${e((t.rate_cents / 100).toFixed(2))}"></td>
  <td><input class="t-months" type="number" min="1" max="36" value="${e(t.months)}"></td><td><button type="button" class="btn small danger" data-act="removeRow">Remove</button></td></tr>`;

function feeChangeSummary(h) {
  const before = h.before_json ? JSON.parse(h.before_json) : {};
  const after = h.after_json ? JSON.parse(h.after_json) : {};
  if (after.name) return `${after.name}'s hourly rate: ${rand(before.rate_cents)} → ${rand(after.rate_cents)}`;
  const changes = Object.keys(after).filter((k) => typeof after[k] !== 'object' && String(before[k]) !== String(after[k])).map((k) => `${k}: ${before[k]} → ${after[k]}`);
  if (JSON.stringify(before.activities) !== JSON.stringify(after.activities)) changes.push('activities changed');
  if (JSON.stringify(before.tiers) !== JSON.stringify(after.tiers)) changes.push('bundle tiers changed');
  return changes.join('; ') || 'no change';
}

async function renderFees() {
  const data = await api('GET', '/api/fees');
  const { fees } = data;
  state.bases = data.bases;
  const partner = state.user.role === 'partner';
  const dis = partner ? '' : 'disabled';
  const money = (cents) => (cents / 100).toFixed(2);
  const activities = Object.entries(fees.activities).map(([key, a]) => activityRow({ key, ...a })).join('');
  const history = data.history.map((h) => `<tr><td>${e(sastLocal(h.at).replace('T', ' '))}</td><td>${e(h.user_name)}</td><td>${e(feeChangeSummary(h))}<br><em class="muted">${e(h.reason)}</em></td></tr>`).join('');
  const userRows = data.users.map((u) => `<tr><td>${e(u.name)}</td><td>${e(u.role.replace('_', ' '))}</td>
    <td><input id="rate_${e(u.id)}" type="number" min="0.01" step="0.01" value="${money(u.rate_cents)}" style="width:120px" ${dis}></td>
    <td>${partner ? `<button class="btn small" data-act="saveRate" data-id="${e(u.id)}">Save</button>` : ''}</td></tr>`).join('');

  $('#fees').innerHTML = `${partner ? '' : '<p class="warn">Only a partner can change fees. You can see the current schedule.</p>'}
    <p class="muted">Changes apply to the next billing run. Invoices already approved keep their amounts and VAT rate.</p>
    <div class="forms">
      <div class="card"><h2>Rates</h2>
        <label>Default hourly rate (R per hour)</label><input id="f_hourly" type="number" min="0.01" step="0.01" value="${money(fees.default_hourly_cents)}" ${dis}>
        <label>Per-page rate for short drafting (R per page)</label><input id="f_page" type="number" min="0.01" step="0.01" value="${money(fees.per_page_cents)}" ${dis}>
        <label>Words per page</label><input id="f_words" type="number" min="50" value="${fees.words_per_page}" ${dis}>
        <label>Short-drafting limit (minutes in total per document, then hourly)</label><input id="f_short" type="number" min="1" value="${fees.short_limit_minutes}" ${dis}>
        <label>Fixed fee per standard contract (R)</label><input id="f_flat" type="number" min="0.01" step="0.01" value="${money(fees.flat_fee_cents)}" ${dis}>
        <label>Revision rounds included in the fixed fee</label><input id="f_rounds" type="number" min="0" value="${fees.max_revision_rounds}" ${dis}>
        <label>VAT (%)</label><input id="f_vat" type="number" min="0" max="30" step="0.1" value="${+(fees.vat_rate * 100).toFixed(2)}" ${dis}>
        <label>Time rounding (applied to each log, minimum one minute)</label>
        <select id="f_rounding" ${dis}>${options([['up', 'Up to the next whole minute'], ['nearest', 'To the nearest minute'], ['down', 'Down to the whole minute']], (r) => r[0], (r) => r[1], fees.rounding)}</select>
      </div>
      <div class="card" style="grid-column: span 2"><h2>Activities</h2>
        <p class="muted">What a fee-earner can pick on the timer, and how the time is priced. Activities are never deleted (old time refers to them): untick Active to retire one.</p>
        <table id="acttable"><thead><tr><th>Name</th><th>Billing</th><th>Active</th></tr></thead><tbody>${activities}</tbody></table>
        ${partner ? '<p><button type="button" class="btn small" data-act="addActivity">+ Add activity</button></p>' : ''}</div>
    </div>
    <div class="card"><h2>Contract bundle tiers</h2>
      <p class="muted">Price per contract and validity for prepaid bundles. A tier applies from its contract count up to the next tier. Bundles already sold keep their price.</p>
      <table id="tiertable"><thead><tr><th>From contracts</th><th>Name</th><th>Discount label</th><th>R per contract</th><th>Months valid</th><th></th></tr></thead>
        <tbody>${fees.tiers.map(tierRow).join('')}</tbody></table>
      ${partner ? '<p><button type="button" class="btn small" data-act="addTier">+ Add tier</button></p>' : ''}</div>
    ${partner ? `<div class="card"><label>Reason for this change (kept in the history)</label><input id="f_reason" minlength="3" style="max-width:420px">
      <p><button class="btn primary" data-act="saveFees">Save fees</button></p></div>` : ''}
    <div class="card"><h2>Fee-earner hourly rates</h2>
      <table><thead><tr><th>Name</th><th>Role</th><th>R per hour</th><th></th></tr></thead><tbody>${userRows}</tbody></table></div>
    <div class="card"><h2>Fee history</h2>
      <table><tbody>${history || '<tr><td class="muted">No changes yet.</td></tr>'}</tbody></table></div>`;
}

// ---------- setup tab ----------
async function refreshSetup() { await loadSetup(); renderDocList(); renderSetup(); }

function renderSetup() {
  const { clients, matters, contracts, bundles, disbursements, tiers, max_revision_rounds } = state.setup;
  const office = isOffice();
  const clientOptions = options(clients, (c) => c.id, (c) => c.name, '');
  const matterOptions = options(matters, (m) => m.id, matterLabel, '');
  const today = sastLocal(new Date().toISOString()).slice(0, 10);

  const contractRows = contracts.map((k) => `<tr><td>${e(k.title)}</td><td>${e(k.matter_ref)}</td>
    <td>${k.bundle_id ? 'bundle credit' : rand(k.fee_cents)}</td>
    <td>${k.revision_rounds}${k.revision_rounds > max_revision_rounds && !k.hourly_notice_at ? ' <span class="bad">over limit</span>' : ''}</td>
    <td>${k.hourly_notice_at ? `hourly from ${e(sastLocal(k.hourly_notice_at).replace('T', ' '))}` : ''}</td>
    <td style="white-space:nowrap"><button class="btn small" data-act="revision" data-id="${e(k.id)}">+ Revision</button>
      ${k.hourly_notice_at ? '' : `<button class="btn small" data-act="hourlyNotice" data-id="${e(k.id)}">Hourly notice</button>`}</td></tr>`).join('');
  const bundleRows = bundles.map((b) => `<tr><td>${e(b.client_name)}</td><td>${b.contracts_total}</td><td>${b.remaining} left</td>
    <td>${rand(b.price_cents)}</td><td>${e(b.expires_at.slice(0, 10))}${b.expired ? ' <span class="bad">expired</span>' : ''}</td></tr>`).join('');
  const disbRows = disbursements.map((d) => `<tr><td>${e(d.date)}</td><td>${e(d.matter_ref)}</td><td>${e(d.description)}</td><td>${rand(d.amount_cents)}</td>
    <td>${d.client_approved_at ? 'client approved' : `<button class="btn small" data-act="approveDisb" data-id="${e(d.id)}">Record client approval</button>`}${d.invoice_id ? ' · invoiced' : ''}</td></tr>`).join('');

  $('#setup').innerHTML = `<div class="forms">
    ${office ? `<form class="card" data-form="client"><h2>New client</h2><label>Name</label><input name="name" required>
      <label>Email</label><input name="email" type="email"><label>VAT number</label><input name="vat"><p><button class="btn primary">Add client</button></p></form>
    <form class="card" data-form="matter"><h2>New matter</h2><label>Client</label><select name="client_id" required>${clientOptions}</select>
      <label>Reference</label><input name="ref" required><label>Title (internal)</label><input name="title" required><p><button class="btn primary">Add matter</button></p></form>
    <form class="card" data-form="bundle"><h2>Sell a contract bundle</h2><label>Client</label><select name="client_id" required>${clientOptions}</select>
      <label>Number of standard contracts (2 or more)</label><input name="contracts" type="number" min="2" required>
      <p class="muted">${tiers.map((t) => `${t.contracts}${t.contracts === 10 ? '+' : ''}: ${t.discount} off, ${rand(t.rate_cents)} each, ${t.months} months`).join('<br>')}</p>
      <p><button class="btn primary">Create bundle</button></p></form>` : ''}
    <form class="card" data-form="contract"><h2>New standard contract</h2><label>Matter</label><select name="matter_id" required>${matterOptions}</select>
      <label>Title (internal)</label><input name="title" required>
      <label>Pay with bundle credit (optional)</label><select name="bundle_id">${options(bundles.filter((b) => !b.expired && b.remaining > 0), (b) => b.id, (b) => `${b.client_name}: ${b.remaining} left`, '', `No: bill ${rand(state.setup.flat_fee_cents)} fixed fee`)}</select>
      <p><button class="btn primary">Add contract</button></p></form>
    <form class="card" data-form="disbursement"><h2>New disbursement</h2><label>Matter</label><select name="matter_id" required>${matterOptions}</select>
      <label>Date</label><input name="date" type="date" required value="${today}"><label>Description</label><input name="description" required>
      <label>Amount (R)</label><input name="amount" type="number" min="0.01" step="0.01" required>
      <label><input type="checkbox" name="approved" style="width:auto"> Client has approved this cost</label>
      <p><button class="btn primary">Add disbursement</button></p></form>
  </div>
  <h2>Contracts</h2><table><thead><tr><th>Title</th><th>Matter</th><th>Fee</th><th>Revisions</th><th>Hourly notice</th><th></th></tr></thead><tbody>${contractRows || '<tr><td colspan="6" class="muted">None.</td></tr>'}</tbody></table>
  <h2 style="margin-top:16px">Bundles</h2><table><thead><tr><th>Client</th><th>Contracts</th><th>Credits</th><th>Price</th><th>Expires</th></tr></thead><tbody>${bundleRows || '<tr><td colspan="5" class="muted">None.</td></tr>'}</tbody></table>
  <h2 style="margin-top:16px">Disbursements</h2><table><thead><tr><th>Date</th><th>Matter</th><th>Description</th><th>Amount</th><th></th></tr></thead><tbody>${disbRows || '<tr><td colspan="5" class="muted">None.</td></tr>'}</tbody></table>`;
}

const forms = {
  client: (f) => api('POST', '/api/clients', { name: f.name, email: f.email || null, vat_number: f.vat || null }),
  matter: (f) => api('POST', '/api/matters', { client_id: f.client_id, ref: f.ref, title: f.title }),
  bundle: (f) => api('POST', '/api/bundles', { client_id: f.client_id, contracts: Number(f.contracts) }),
  contract: (f) => api('POST', '/api/contracts', { matter_id: f.matter_id, title: f.title, bundle_id: f.bundle_id || null }),
  disbursement: (f) => api('POST', '/api/disbursements', {
    matter_id: f.matter_id, date: f.date, description: f.description,
    amount_cents: Math.round(Number(f.amount) * 100), client_approved: f.approved === 'on',
  }),
  async upload(f, form) {
    const file = form.elements.file.files[0];
    if (file.size > 20 * 1024 * 1024) throw new Error('File is too large (20 MB limit)');
    const query = new URLSearchParams({ matter_id: f.matter_id, title: f.title });
    const res = await fetch(`/api/documents?${query}`, { method: 'POST', headers: { 'x-user-id': state.user.id }, body: file });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error);
  },
};

// ---------- events ----------
document.addEventListener('click', (ev) => {
  const tab = ev.target.closest('nav button');
  if (tab) return run(() => showTab(tab.dataset.tab));
  const el = ev.target.closest('[data-act]');
  if (el) run(() => actions[el.dataset.act](el.dataset, el));
});

document.addEventListener('submit', (ev) => {
  const form = ev.target.closest('form[data-form]');
  if (!form) return;
  ev.preventDefault();
  run(async () => {
    await forms[form.dataset.form](Object.fromEntries(new FormData(form)), form);
    toast('Saved');
    await refreshSetup();
  });
});

document.addEventListener('change', (ev) => {
  const t = ev.target;
  if (t.dataset.draft) { state.draft[t.dataset.draft] = t.value; renderTimer(); }
  if (t.id === 'user') {
    state.user = state.users.find((u) => u.id === t.value);
    localStorage.setItem('userId', state.user.id);
    state.docId = null;
    $('#viewer').innerHTML = '<p class="muted">Select a document.</p>';
    run(loadAll);
  }
  if (t.id === 'logmonth' && t.value) { state.logMonth = t.value; run(renderLogs); }
  if (t.id === 'onlymine') { state.onlyMine = t.checked; run(renderLogs); }
  if (t.id === 'billmonth' && t.value) { state.billMonth = t.value; state.overrides = {}; run(renderBilling); }
});

run(init);
