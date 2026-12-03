// Fork A front end: our own PDF viewer with the timer panel beside it. Vanilla JS, no build step.
// Every dynamic value goes through e() before it is put into HTML.

const $ = (selector) => document.querySelector(selector);
const e = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
let FIRM_TZ = 'Africa/Johannesburg'; // set from the firm's settings at sign-in
let CURRENCY = 'R';
const rand = (cents) => CURRENCY + ' ' + (cents / 100).toLocaleString('en-ZA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const pad = (n) => String(n).padStart(2, '0');
const hms = (sec) => `${Math.floor(sec / 3600)}:${pad(Math.floor(sec / 60) % 60)}:${pad(sec % 60)}`;
// SAST has no daylight saving: a fixed +02:00 offset is exact.
// Times are shown in the firm's own time zone (set in Settings > Firm; Johannesburg unless changed). The server keeps UTC.
const localFmt = () => new Intl.DateTimeFormat('sv-SE', { timeZone: FIRM_TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
const sastLocal = (iso) => localFmt().format(new Date(iso)).replace(' ', 'T'); // "YYYY-MM-DDTHH:MM"
const fromLocal = (v) => { // wall-clock time in the firm's zone to an ISO instant
  const t0 = Date.parse(v + ':00Z');
  const offset = Date.parse(sastLocal(new Date(t0).toISOString()) + ':00Z') - t0;
  return new Date(t0 - offset).toISOString();
};
const sastTime = (iso) => sastLocal(iso).slice(11);
// Dates are shown DD/MM/YYYY (house style); the API and the date pickers keep ISO.
const fmtDate = (ymd) => (ymd ? `${ymd.slice(8, 10)}/${ymd.slice(5, 7)}/${ymd.slice(0, 4)}` : '');
const fmtDateTime = (iso) => `${fmtDate(sastLocal(iso).slice(0, 10))} ${sastTime(iso)}`;
const OFFICE_ROLES = ['partner', 'billing_admin'];
const IDLE_MS = Number(localStorage.getItem('idleSeconds') || 300) * 1000;
const STALE_HEARTBEAT_MS = 90e3;

const state = {
  user: null, csrf: '', firm: {}, setup: null, docId: null, pdfToken: 0,
  src: 'docs', precStatus: [], prec: { stack: [], items: [], open: null },
  timer: { log: null, offset: 0 }, draft: { matter_id: '', activity: 'consultation', contract_id: '' },
  logMonth: sastLocal(new Date().toISOString()).slice(0, 7), onlyMine: false,
  billMonth: sastLocal(new Date().toISOString()).slice(0, 7), preview: [], overrides: {},
};

// ---------- plumbing ----------
async function api(method, path, body) {
  const res = await fetch(path, {
    method,
    headers: { 'content-type': 'application/json', 'x-csrf-token': state.csrf },
    body: body ? JSON.stringify(body) : undefined,
  });
  if (res.status === 401) { showLogin(); throw new Error('Please sign in again'); } // session expired or signed out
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
  const res = await fetch('/api/me');
  if (!res.ok) return showLogin();
  await startSession(await res.json());
}

// White-label: the firm's name, logo and colour on the sign-in page, header and title.
function applyBrand(brand) {
  state.firm = brand;
  FIRM_TZ = brand.timezone || 'Africa/Johannesburg';
  CURRENCY = brand.currency_symbol || 'R';
  document.title = brand.name;
  document.querySelector('header h1 .name').textContent = brand.name;
  const mark = document.querySelector('header h1 .mark');
  mark.innerHTML = brand.has_logo ? '<img src="/api/brand/logo" alt="" style="height:26px;max-width:120px;object-fit:contain">' : mark.dataset.default;
  const root = document.documentElement.style;
  const hex = brand.brand_color;
  if (hex) {
    const lum = (parseInt(hex.slice(1, 3), 16) * 0.299 + parseInt(hex.slice(3, 5), 16) * 0.587 + parseInt(hex.slice(5, 7), 16) * 0.114) / 255;
    root.setProperty('--accent', hex);
    if (lum < 0.5) root.setProperty('--head-bg', hex); // light colours stay as the accent only: the header text is light
    else root.removeProperty('--head-bg');
  } else { root.removeProperty('--accent'); root.removeProperty('--head-bg'); }
}

async function showLogin() {
  document.body.classList.add('anon');
  state.user = null;
  state.timer = { log: null, offset: 0 };
  $('#loginbox').style.display = '';
  $('#loginform').reset();
  $('#loginform').elements.password.type = 'password';
  $('#loginerr').textContent = new URLSearchParams(location.search).get('sso') === 'error' ? 'Single sign-on did not work. Try again or use your password.' : '';
  const brand = await (await fetch('/api/brand')).json();
  applyBrand(brand);
  $('#brandline').textContent = brand.name;
  $('#demohint').style.display = brand.demo ? '' : 'none';
  const sso = brand.sso !== 'none';
  $('#ssobtn').style.display = sso ? '' : 'none';
  $('#ssobtn').textContent = 'Sign in with ' + (brand.sso === 'google' ? 'Google' : 'Microsoft');
  $('#pwfields').style.display = brand.sso_enforced ? 'none' : '';
  $('#loginform').elements.username.focus();
}

async function startSession({ user, csrf, firm }) {
  state.user = user;
  state.csrf = csrf;
  applyBrand(firm);
  state.docId = null;
  document.body.classList.remove('anon');
  $('#loginbox').style.display = 'none';
  $('#who').textContent = `${user.name} (${user.role.replace('_', ' ')})`;
  $('#viewer').innerHTML = '<p class="muted">Select a document.</p>';
  if (user.must_change_password) await forcePasswordChange();
  const back = new URLSearchParams(location.search).get('xero'); // returning from Xero's sign-in
  if (back && user.role === 'partner') {
    history.replaceState(null, '', '/');
    state.sub = 'xero';
    await showTab('settings');
    toast(back === 'connected' ? 'Connected to Xero' : 'Xero sign-in failed. See the server log.', back !== 'connected');
  } else {
    await showTab('docs');
  }
  await loadAll();
}

async function loadAll() {
  $('#tab-billing').style.display = isOffice() ? '' : 'none';
  $('#tab-reports').style.display = isOffice() ? '' : 'none';
  $('#tab-settings').style.display = isOffice() ? '' : 'none';
  document.querySelectorAll('[data-partner]').forEach((b) => { b.style.display = state.user.role === 'partner' ? '' : 'none'; });
  if (!isOffice() && ['billing', 'reports', 'settings'].includes(document.querySelector('nav .on').dataset.tab)) await showTab('docs');
  await loadSetup();
  state.precStatus = await api('GET', '/api/precedents/status');
  if (!state.precStatus.some((p) => p.provider === state.src && p.connected)) state.src = 'docs';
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
  if (tab === 'reports') await renderReports();
  if (tab === 'settings') await showSub(state.sub || 'setup');
  if (tab === 'help') await renderHelp();
}

async function showSub(sub) {
  state.sub = sub;
  document.querySelectorAll('[data-sub]').forEach((b) => b.classList.toggle('on', b.dataset.sub === sub));
  $('#setup').style.display = sub === 'setup' ? '' : 'none';
  $('#fees').style.display = sub === 'fees' ? '' : 'none';
  $('#precedents').style.display = sub === 'precedents' ? '' : 'none';
  $('#xero').style.display = sub === 'xero' ? '' : 'none';
  for (const id of ['firm', 'users', 'sso']) $('#' + id).style.display = sub === id ? '' : 'none';
  if (sub === 'firm') await renderFirm();
  if (sub === 'users') await renderUsers();
  if (sub === 'sso') await renderSso();
  if (sub === 'setup') renderSetup();
  if (sub === 'fees') await renderFees();
  if (sub === 'precedents') await renderPrecedentSettings();
  if (sub === 'xero') await renderXero();
}

// ---------- documents + viewer ----------
function sourceSwitcher() {
  const connected = state.precStatus.filter((p) => p.connected);
  if (!connected.length) return '';
  const chip = (id, label) => `<button class="btn small ${state.src === id ? 'on' : ''}" data-act="source" data-id="${e(id)}">${e(label)}</button>`;
  return `<div class="chips">${chip('docs', 'Matter documents')}${connected.map((p) => chip(p.provider, p.label)).join('')}</div>`;
}

async function loadPrec(folderId = '') {
  const data = await api('GET', `/api/precedents/${state.src}/browse?item=${encodeURIComponent(folderId)}`);
  if (data.is_root) state.prec.stack = [{ id: data.folder_id, name: data.root_name }];
  else if (!state.prec.stack.some((f) => f.id === data.folder_id)) state.prec.stack.push({ id: data.folder_id, name: '…' });
  state.prec.items = data.items;
  renderDocList();
}

function renderPrecList() {
  const { stack, items, open } = state.prec;
  const here = stack[stack.length - 1];
  const rows = items.map((i) => i.folder
    ? `<button class="doc" data-act="precFolder" data-id="${e(i.id)}" data-name="${e(i.name)}">📁 ${e(i.name)}</button>`
    : i.viewable
      ? `<button class="doc ${open && open.id === i.id ? 'on' : ''}" data-act="precOpen" data-id="${e(i.id)}" data-name="${e(i.name)}">${e(i.name)}</button>`
      : `<span class="doc muted" title="This file type cannot be previewed">${e(i.name)}</span>`).join('');
  $('#doclist').innerHTML = `${sourceSwitcher()}<h2>Precedents</h2>
    <p class="muted">${stack.map((f) => e(f.name)).join(' / ')}</p>
    ${stack.length > 1 ? '<p><button class="btn small" data-act="precUp">← Up</button></p>' : ''}
    ${rows || '<p class="muted">This folder is empty.</p>'}
    <p class="muted">Read-only. To bill time, open a precedent, choose the matter and start the timer.</p>`;
  void here;
}

function renderDocList() {
  if (state.src !== 'docs') return renderPrecList();
  const { matters, documents } = state.setup;
  const groups = matters.map((m) => {
    const docs = documents.filter((d) => d.matter_id === m.id);
    if (!docs.length) return '';
    return `<h3>${e(matterLabel(m))}</h3>` + docs.map((d) =>
      `<button class="doc ${d.id === state.docId ? 'on' : ''}" data-act="openDoc" data-id="${e(d.id)}">${e(d.title)}</button>`).join('');
  }).join('');
  $('#doclist').innerHTML = `${sourceSwitcher()}<h2>Documents</h2>${groups || `<p class="muted">No documents yet.${isOffice() ? ' Upload a file below.' : ' Ask a billing admin to upload one under Settings > Setup.'}</p>`}
    <h3>Upload a PDF or Word file</h3>
    <form data-form="upload">
      <label>Matter</label><select name="matter_id" required>${options(matters, (m) => m.id, matterLabel, '')}</select>
      <label>Title</label><input name="title" required maxlength="120">
      <label>File (PDF or Word, max 20 MB)</label><input type="file" name="file" accept="application/pdf,.docx" required>
      <p><button class="btn primary">Upload</button></p>
    </form>`;
}

let pdfjs;
async function renderPdf(path) {
  const token = ++state.pdfToken;
  const viewer = $('#viewer');
  viewer.innerHTML = '<p class="muted">Loading…</p>';
  pdfjs ??= await import('/vendor/pdf.min.js');
  pdfjs.GlobalWorkerOptions.workerSrc = '/vendor/pdf.worker.min.js';
  const res = await fetch(path);
  if (!res.ok) {
    const msg = (await res.json().catch(() => ({}))).error || 'The file could not be opened';
    if (token === state.pdfToken) viewer.innerHTML = `<p class="bad">${e(msg)}</p>`;
    return;
  }
  const bytes = await res.arrayBuffer();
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
    <p class="muted">${doc ? 'Document: ' + e(doc.title) : state.prec.open ? 'Precedent: ' + e(state.prec.open.name) + ' (choose the matter to bill)' : 'No document selected: time will be logged against the matter only.'}</p>
    <label>Matter</label>
    <select data-draft="matter_id" ${doc ? 'disabled' : ''}>${options(setup.matters, (m) => m.id, matterLabel, matter_id, 'Choose a matter')}</select>
    <label>Activity</label><select data-draft="activity">${activityOptions(activity)}</select>
    ${needsContract ? `<label>Contract</label><select data-draft="contract_id">${options(contracts, (k) => k.id, (k) => k.title, contract_id, 'Choose a contract')}</select>` : ''}
    <p><button class="btn primary" data-act="start" ${matter_id ? '' : 'disabled'}>Start timer</button></p>`;
  tickClock();
}

function tickClock() {
  const { log, offset } = state.timer || {};
  const top = $('#topclock');
  top.style.display = log ? '' : 'none';
  if (!log) return;
  const text = hms(Math.max(0, Math.floor((Date.now() + offset - Date.parse(log.started_at)) / 1000)));
  top.textContent = `● ${state.setup.activities[log.activity].label} ${text}`;
  if ($('#clock')) $('#clock').textContent = text;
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
      <td>${e(fmtDateTime(l.started_at))}</td><td>${e(l.user_name)}</td>
      <td>${e(l.client_name)}<br><span class="muted">${e(l.matter_ref)}${l.document_title ? ' · ' + e(l.document_title) : ''}${l.precedent_title ? ' · Precedent: ' + e(l.precedent_title) : ''}</span></td>
      <td>${e(state.setup.activities[l.activity]?.label || l.activity)}${l.source === 'manual' ? ' <span class="badge">manual</span>' : ''}</td>
      <td>${dur}</td><td class="num">${l.words ?? ''}</td><td>${status}${l.edits ? ` <span class="badge">${l.edits} change(s)</span>` : ''}</td>
      <td style="white-space:nowrap">${editable ? `<button class="btn small" data-act="editLog" data-id="${e(l.id)}">Edit</button>
        <button class="btn small danger" data-act="voidLog" data-id="${e(l.id)}">Void</button>` : ''}
        <button class="btn small" data-act="history" data-id="${e(l.id)}">History</button></td></tr>`;
  }).join('');
  const today = sastLocal(new Date().toISOString()).slice(0, 10);
  const mine = logs.filter((l) => l.user_id === state.user.id && l.ended_at && !l.voided_at);
  const hours = (list) => (list.reduce((s, l) => s + l.duration_seconds, 0) / 3600).toFixed(1);
  const todayLogs = mine.filter((l) => sastLocal(l.started_at).slice(0, 10) === today);
  const unbilled = mine.filter((l) => !l.invoice_id);
  box.innerHTML = `<div class="row" style="margin-bottom:12px"><h2 style="margin:0">Time logs</h2>${helpBtn('rounding')}</div>
    <div class="row" style="margin-bottom:12px"><span class="badge">Today: ${hours(todayLogs)} h</span>
      <span class="badge">Your unbilled this month: ${hours(unbilled)} h</span></div>
    <div class="row" style="margin-bottom:12px">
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
  async source({ id }) {
    state.src = id;
    state.prec = { stack: [], items: [], open: null };
    if (id === 'docs') renderDocList(); else await loadPrec();
    renderTimer();
  },
  async precFolder({ id, name }) {
    state.prec.stack.push({ id, name });
    await loadPrec(id);
  },
  async precUp() {
    state.prec.stack.pop();
    await loadPrec(state.prec.stack[state.prec.stack.length - 1].id);
  },
  async precOpen({ id, name }) {
    state.docId = null;
    state.prec.open = { provider: state.src, id, name };
    renderDocList();
    renderTimer();
    await renderPdf(`/api/precedents/${state.src}/file?item=${encodeURIComponent(id)}`);
  },
  async savePrecRoot({ provider }) {
    await api('PUT', `/api/precedents/${provider}/root`, { link: $(`#plink_${provider}`).value, reason: $(`#preason_${provider}`).value });
    toast('Precedent folder saved');
    state.precStatus = await api('GET', '/api/precedents/status');
    await renderPrecedentSettings();
  },
  async gotoDocs() { await showTab('docs'); },
  async logout() { await api('POST', '/api/logout'); showLogin(); },
  async sub({ sub }) { await showSub(sub); },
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
  async xeroTenant() { await api('POST', '/api/xero/tenant', { tenant_id: $('#xerotenant').value }); await renderXero(); },
  async xeroRefresh() { await api('POST', '/api/xero/refresh-reference'); toast('Refreshed'); await renderXero(); },
  async xeroSaveMap() {
    await api('POST', '/api/xero/mappings', { sales_account: $('#xeroaccount').value, tax_type: $('#xerotax').value });
    toast('Mapping saved');
    await renderXero();
  },
  async xeroSend() {
    state.xeroResults = await api('POST', '/api/xero/send');
    toast(`${state.xeroResults.length} invoice(s) processed`);
    await renderXero();
  },
  async helpFor({ id }) {
    await loadHelp();
    const item = helpItems.find((i) => i.id === id);
    await modal({ title: item.q, html: `<p>${e(item.a)}</p>`, actions: [] });
  },
  async openDoc({ id }) {
    state.docId = id;
    state.prec.open = null;
    renderDocList();
    renderTimer();
    await renderPdf(`/api/documents/${id}/file`);
  },

  async start() {
    const { matter_id, activity, contract_id } = state.draft;
    try {
      const { log, now } = await api('POST', '/api/timer/start', {
        matter_id, activity, contract_id: contract_id || null,
        document_id: currentDoc() && currentDoc().matter_id === matter_id ? state.docId : null,
        precedent_provider: state.prec.open ? state.prec.open.provider : null, precedent_item_id: state.prec.open ? state.prec.open.id : null,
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
      return `<tr><td>${e(fmtDateTime(a.at))}</td><td>${e(a.user_name)}</td><td>${e(a.action)}</td><td>${changes.split('<br>').map(e).join('<br>')}${a.reason ? `<br><em>${e(a.reason)}</em>` : ''}</td></tr>`;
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
    const rows = inv.lines.map((l) => `<tr><td>${e(fmtDate(l.date))}</td><td>${e(l.description)}${l.override_reason ? `<br><em class="muted">Adjusted: ${e(l.override_reason)}</em>` : ''}</td><td class="num">${l.minutes ?? ''}</td><td class="num">${rand(l.amount_cents)}</td></tr>`).join('');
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
  async markPaid({ id, paid }) {
    await api('POST', `/api/invoices/${id}/paid`, { paid: paid === '1' });
    toast(paid === '1' ? 'Marked paid' : 'Marked unpaid');
    await renderBilling();
  },
  async reportPick({ name }) { state.report.name = name; await renderReports(); },
  async reportCsv() {
    const blob = await api('GET', reportUrl('&format=csv'));
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${state.report.name}-report.csv`;
    a.click();
    URL.revokeObjectURL(a.href);
  },
  async voidInvoice({ id }) {
    const inv = await api('GET', `/api/invoices/${id}`);
    const { value, data } = await modal({
      title: `Void invoice ${inv.number}?`,
      html: `<p>This cancels the invoice (${rand(inv.total_cents)} incl. VAT, ${inv.lines.length} line(s)). Its time, contracts, bundles and disbursements become billable again, and the number is not reused. It cannot be undone.</p><label>Reason</label><input name="reason" required minlength="3">`,
      actions: [{ label: 'Void invoice', value: 'ok', primary: true }],
    });
    if (value !== 'ok') return;
    const res = await api('POST', `/api/invoices/${id}/void`, { reason: data.reason });
    toast(res.xero_warning || 'Invoice voided', Boolean(res.xero_warning));
    await renderBilling();
  },
};

// ---------- reports tab ----------
const REPORTS = [['wip', 'Unbilled work'], ['billed', 'Billed per month'], ['utilisation', 'Utilisation'], ['profitability', 'Client value'], ['ageing', 'Debtor ageing']];
const REPORT_HELP = { wip: 'rep-wip', billed: 'rep-billed', utilisation: 'rep-util', profitability: 'rep-value', ageing: 'rep-ageing' };
const monthsAgo = (ym, n) => { const d = new Date(Date.UTC(+ym.slice(0, 4), +ym.slice(5, 7) - 1 - n, 1)); return d.toISOString().slice(0, 7); };
state.report = { name: 'wip', from: monthsAgo(state.billMonth, 11), to: state.billMonth };
const reportUrl = (extra = '') => `/api/reports/${state.report.name}?from=${state.report.from}&to=${state.report.to}${extra}`;
const reportCell = (col, v) => {
  if (v === null || v === undefined) return '–';
  if (col.type === 'cents') return rand(v);
  if (col.type === 'minutes') return `${Math.floor(v / 60)}h ${pad(v % 60)}m`;
  if (col.type === 'pct') return `${v}%`;
  if (col.type === 'date') return fmtDate(v);
  return e(v);
};
async function renderReports() {
  if (!isOffice()) { $('#reports').innerHTML = '<p class="muted">Reports are for billing admins and partners.</p>'; return; }
  const r = await api('GET', reportUrl());
  const ranged = r.params.from !== undefined;
  const numeric = (c) => ['int', 'minutes', 'cents', 'pct'].includes(c.type);
  const head = r.columns.map((c) => `<th${numeric(c) ? ' class="num"' : ''}>${e(c.label)}</th>`).join('');
  const body = r.rows.map((row) => `<tr>${r.columns.map((c) => `<td${numeric(c) ? ' class="num"' : ''}>${reportCell(c, row[c.key])}</td>`).join('')}</tr>`).join('');
  const foot = r.rows.length ? `<tr><th>Total</th>${r.columns.slice(1).map((c) => `<th${numeric(c) ? ' class="num"' : ''}>${r.totals[c.key] === undefined ? '' : reportCell(c, r.totals[c.key])}</th>`).join('')}</tr>` : '';
  $('#reports').innerHTML = `<div class="chips">${REPORTS.map(([id, label]) => `<button class="btn small ${state.report.name === id ? 'on' : ''}" data-act="reportPick" data-name="${id}">${e(label)}</button>`).join('')}</div>
    <div class="row" style="margin:12px 0"><h2 style="margin:0">${e(r.title)}</h2>${helpBtn(REPORT_HELP[state.report.name])}
      ${ranged ? `<label class="muted">From <input type="month" id="repfrom" value="${e(state.report.from)}" style="width:auto"></label><label class="muted">to <input type="month" id="repto" value="${e(state.report.to)}" style="width:auto"></label>` : `<span class="muted">As at ${fmtDate(r.params.as_at)}</span>`}
      <button class="btn small" data-act="reportCsv" style="margin-left:auto">Export CSV</button></div>
    <table><thead><tr>${head}</tr></thead><tbody>${body || `<tr><td colspan="${r.columns.length}" class="muted">Nothing to show.</td></tr>`}</tbody><tfoot>${foot}</tfoot></table>
    <p class="muted" style="font-size:12px;max-width:80ch">${e(r.note)}</p>`;
}

// ---------- billing tab ----------
async function renderBilling() {
  if (!isOffice()) { $('#billing').innerHTML = '<p class="muted">Billing is for billing admins and partners.</p>'; return; }
  state.preview = await api('GET', `/api/billing/preview?month=${state.billMonth}`);
  const invoices = await api('GET', '/api/invoices');
  const invRows = invoices.map((i) => `<tr><td>${e(i.number)}</td><td>${e(i.client_name)}</td><td>${e(i.period)}</td>
    <td class="num">${rand(i.total_cents)}</td><td>${i.status === 'void' ? '<span class="badge">void</span>' : (i.paid_at ? `paid ${fmtDate(sastLocal(i.paid_at).slice(0, 10))}` : 'approved')}</td>
    <td>${i.xero_status ? `<span class="badge" title="${e(i.xero_error)}">Xero: ${e(i.xero_status)}</span>` : ''}</td>
    <td style="white-space:nowrap"><button class="btn small" data-act="viewInvoice" data-id="${e(i.id)}">View</button>
      <button class="btn small" data-act="csv" data-id="${e(i.id)}" data-number="${e(i.number)}">CSV</button>
      ${i.status === 'approved' ? `<button class="btn small" data-act="markPaid" data-id="${e(i.id)}" data-paid="${i.paid_at ? '' : '1'}">${i.paid_at ? 'Mark unpaid' : 'Mark paid'}</button>
      <button class="btn small danger" data-act="voidInvoice" data-id="${e(i.id)}">Void</button>` : ''}</td></tr>`).join('');
  $('#billing').innerHTML = `<div class="row" style="margin-bottom:12px"><h2 style="margin:0">Billing run</h2>${helpBtn('run')}
      <input type="month" id="billmonth" value="${e(state.billMonth)}" style="width:auto"></div>
    <div id="cards"></div>
    <h2>Invoices</h2><table><thead><tr><th>Number</th><th>Client</th><th>Period</th><th class="num">Total incl. VAT</th><th>Status</th><th>Xero</th><th></th></tr></thead>
    <tbody>${invRows || '<tr><td colspan="7" class="muted">None yet.</td></tr>'}</tbody></table>`;
  renderBillingCards();
}

function whyPrice(l) {
  if (l.kind === 'hourly') return `Hourly: ${l.minutes} min at ${rand(l.unit_cents)} per hour, rounded to the cent.`;
  if (l.kind === 'per_page') return `Short drafting: ${l.qty} page(s) at ${rand(l.unit_cents)} per page, because total time on this document is under the short-drafting limit.`;
  return 'Covered by a fixed fee or bundle: time is recorded but not billed hourly.';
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
      return `<tr class="${unresolved ? 'flag' : ''}"><td>${e(fmtDate(l.date))}</td>
        <td>${e(l.description)}${unresolved ? `<br><span class="bad">${e(l.flag)}</span>` : ''}${o ? `<br><span class="badge">${o.exclude ? 'written off' : 'adjusted'}: ${e(o.reason)}</span>` : ''}</td>
        <td title="${e(whyPrice(l))}" style="cursor:help">${e(qty)}</td><td class="num">${l.unit_cents === null ? '' : rand(l.unit_cents)}</td>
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

  $('#fees').innerHTML = `<div class="row" style="margin-bottom:12px"><h2 style="margin:0">Fees</h2>${helpBtn('fees')}</div>${partner ? '' : '<p class="warn">Only a partner can change fees. You can see the current schedule.</p>'}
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
    <td>${k.hourly_notice_at ? `hourly from ${e(fmtDateTime(k.hourly_notice_at))}` : ''}</td>
    <td style="white-space:nowrap"><button class="btn small" data-act="revision" data-id="${e(k.id)}">+ Revision</button>
      ${k.hourly_notice_at ? '' : `<button class="btn small" data-act="hourlyNotice" data-id="${e(k.id)}">Hourly notice</button>`}</td></tr>`).join('');
  const bundleRows = bundles.map((b) => `<tr><td>${e(b.client_name)}</td><td>${b.contracts_total}</td><td>${b.remaining} left</td>
    <td>${rand(b.price_cents)}</td><td>${e(fmtDate(b.expires_at.slice(0, 10)))}${b.expired ? ' <span class="bad">expired</span>' : ''}</td></tr>`).join('');
  const disbRows = disbursements.map((d) => `<tr><td>${e(fmtDate(d.date))}</td><td>${e(d.matter_ref)}</td><td>${e(d.description)}</td><td>${rand(d.amount_cents)}</td>
    <td>${d.client_approved_at ? 'client approved' : `<button class="btn small" data-act="approveDisb" data-id="${e(d.id)}">Record client approval</button>`}${d.invoice_id ? ' · invoiced' : ''}</td></tr>`).join('');

  $('#setup').innerHTML = `<div class="row" style="margin-bottom:12px"><h2 style="margin:0">Setup</h2>${helpBtn('roles')}</div><div class="forms">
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
    const res = await fetch(`/api/documents?${query}`, { method: 'POST', headers: { 'x-csrf-token': state.csrf }, body: file });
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
  if (ev.target.id === 'loginform') {
    ev.preventDefault();
    const f = Object.fromEntries(new FormData(ev.target));
    fetch('/api/login', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(f) })
      .then(async (res) => {
        const data = await res.json();
        if (!res.ok) { $('#loginerr').textContent = data.error; return; }
        await startSession(data);
      })
      .catch((err) => { $('#loginerr').textContent = 'Could not sign in. Try again.'; console.error(err); });
    return;
  }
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
  if (t.id === 'showpw') $('#loginform').elements.password.type = t.checked ? 'text' : 'password';
  if (t.dataset.draft) { state.draft[t.dataset.draft] = t.value; renderTimer(); }
  if (t.id === 'logmonth' && t.value) { state.logMonth = t.value; run(renderLogs); }
  if (t.id === 'onlymine') { state.onlyMine = t.checked; run(renderLogs); }
  if ((t.id === 'repfrom' || t.id === 'repto') && t.value) { state.report[t.id === 'repfrom' ? 'from' : 'to'] = t.value; run(renderReports); }
  if (t.id === 'billmonth' && t.value) { state.billMonth = t.value; state.overrides = {}; run(renderBilling); }
});

// ---------- password, firm settings, users, single sign-on ----------
const pwForm = `<label>Current password</label><input name="current" type="password" autocomplete="current-password" required>
  <label>New password (at least 12 characters)</label><input name="new" type="password" autocomplete="new-password" minlength="12" required>
  <label>New password again</label><input name="again" type="password" autocomplete="new-password" minlength="12" required>`;

async function changePasswordDialog(cancel) {
  for (;;) {
    const { value, data } = await modal({ title: cancel ? 'Change your password' : 'Choose a new password', html: (cancel ? '' : '<p class="muted">You signed in with a one-time password. Choose your own before you continue.</p>') + pwForm, cancel });
    if (value !== 'ok') { if (cancel) return false; continue; }
    if (data.new !== data.again) { toast('The two new passwords are not the same', true); continue; }
    try { await api('POST', '/api/password', { current: data.current, new: data.new }); } catch (err) { toast(err.message, true); continue; }
    toast('Password changed');
    return true;
  }
}
const forcePasswordChange = () => changePasswordDialog(false);

// A one-time password is shown once, in a dialog, and is not kept anywhere in the page afterwards.
const showOneTime = (title, username, password) => modal({ title, cancel: false, actions: [{ label: 'I have copied it', value: 'ok', primary: true }],
  html: `<p>Give this to <strong>${e(username)}</strong> now. It is shown only once and must be changed at first sign-in.</p><p><code style="font-size:18px;user-select:all">${e(password)}</code></p>` });

const seatMeter = (used, limit) => `<p class="${used >= limit ? 'warn' : 'muted'}">Seats in use: <strong>${used}</strong> of <strong>${limit}</strong></p>`;

async function renderFirm() {
  const f = await api('GET', '/api/firm/settings');
  const zones = (Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : ['Africa/Johannesburg']).filter((z) => z.startsWith('Africa/') || z === f.timezone);
  const grants = f.support_grants.map((g) => `<tr><td>${fmtDateTime(g.created_at.replace(' ', 'T') + 'Z')}</td><td>${e(g.reason)}</td><td>${g.revoked_at ? 'revoked' : fmtDateTime(g.expires_at.replace(' ', 'T') + 'Z')}</td></tr>`).join('');
  $('#firm').innerHTML = `<div class="forms">
    <form class="card" data-firmform="settings"><h2>Branding and settings</h2>
      <label>Firm name shown to everyone</label><input name="display_name" value="${e(f.display_name || f.name)}" required maxlength="190">
      <label>Brand colour (header and accents)</label><input name="brand_color" type="color" value="${e(f.brand_color || '#14213d')}">
      <label>Letterhead (address lines for invoices)</label><textarea name="letterhead" rows="3" maxlength="500">${e(f.letterhead || '')}</textarea>
      <label>Time zone (decides which day and month time belongs to)</label><select name="timezone">${zones.map((z) => `<option ${z === f.timezone ? 'selected' : ''}>${e(z)}</option>`).join('')}</select>
      <label>Currency symbol</label><input name="currency_symbol" value="${e(f.currency_symbol)}" maxlength="8" required>
      <p><button class="btn primary">Save</button></p></form>
    <div class="card"><h2>Logo</h2><p class="muted">PNG or JPEG, up to 512 KB. Shown on the sign-in page and in the header.</p>
      ${f.has_logo ? '<p><img src="/api/brand/logo?v=' + Date.now() + '" alt="Current logo" style="max-height:60px;max-width:220px"></p>' : ''}
      <input type="file" id="logofile" accept="image/png,image/jpeg"><p><button class="btn" data-act="uploadLogo">Upload logo</button></p>
      ${seatMeter(f.seats_used, f.seat_limit)}</div>
    <div class="card"><h2>Your data</h2>
      <p><button class="btn" data-act="exportData">Download everything (zip)</button></p>
      <p class="muted">All tables and documents. Passwords and stored credentials are not included. Once an hour.</p>
      <p id="auditstate" class="${f.audit.ok ? 'ok' : 'bad'}">${f.audit.ok ? `Audit log verified: ${f.audit.checked} entries are intact.` : `Audit log check FAILED at entry ${f.audit.broken_at}. Contact support.`}</p></div>
    <div class="card"><h2>Support access</h2>
      <p class="muted">The platform operator cannot see your matters, time or documents. You can let them read your audit log (who did what, when) for a few hours to help with a problem. Every read is recorded.</p>
      <form data-firmform="grant"><label>Reason</label><input name="reason" required minlength="3">
        <label>Hours (1 to 72)</label><input name="hours" type="number" min="1" max="72" value="2" required>
        <p class="row"><button class="btn primary">Allow support access</button><button type="button" class="btn danger" data-act="revokeSupport">Revoke now</button></p></form>
      ${grants ? `<table><tr><th>Granted</th><th>Reason</th><th>Until</th></tr>${grants}</table>` : ''}</div></div>`;
}

async function renderUsers() {
  const { users, seat_limit, seats_used } = await api('GET', '/api/users');
  const roles = ['fee_earner', 'billing_admin', 'partner'];
  const rows = users.map((u) => `<tr><td>${e(u.name)}</td><td>${e(u.username || '')}</td><td>${e(u.email || '')}</td>
    <td><select data-roleuser="${e(u.id)}">${roles.map((r) => `<option value="${r}" ${r === u.role ? 'selected' : ''}>${r.replace('_', ' ')}</option>`).join('')}</select></td>
    <td>${u.disabled ? '<span class="bad">disabled</span>' : u.must_change_password ? 'must change password' : 'active'}${u.sso_linked ? ' · SSO' : ''}</td>
    <td style="white-space:nowrap">${u.disabled ? `<button class="btn small" data-act="enableUser" data-id="${e(u.id)}">Enable</button>` : `<button class="btn small danger" data-act="disableUser" data-id="${e(u.id)}">Disable</button>`}
      <button class="btn small" data-act="resetUser" data-id="${e(u.id)}" data-name="${e(u.username || u.name)}">Reset password</button></td></tr>`).join('');
  $('#users').innerHTML = `<div class="card"><div class="row"><h2 style="margin:0">Users</h2>${helpBtn('users')}</div>${seatMeter(seats_used, seat_limit)}
    <table><tr><th>Name</th><th>Username</th><th>Email</th><th>Role</th><th>Status</th><th></th></tr>${rows}</table></div>
    <form class="card" data-firmform="adduser"><h2>Add a user</h2>
      <p class="muted">They get a one-time password to change at first sign-in. If your firm uses single sign-on, the email must match their work account.</p>
      <label>Name</label><input name="name" required minlength="2"><label>Username</label><input name="username" required pattern="[a-z0-9._\\-]{3,60}" title="3 to 60 lowercase letters, numbers, dots, hyphens">
      <label>Email</label><input name="email" type="email"><label>Role</label><select name="role">${roles.map((r) => `<option value="${r}">${r.replace('_', ' ')}</option>`).join('')}</select>
      <p><button class="btn primary" ${seats_used >= seat_limit ? 'disabled' : ''}>Add user</button></p></form>`;
}

async function renderSso() {
  const f = await api('GET', '/api/firm/settings');
  $('#sso').innerHTML = `<form class="card" data-firmform="sso"><div class="row"><h2 style="margin:0">Single sign-on</h2>${helpBtn('sso')}</div>
    <p class="muted">Let people sign in with your firm's own Microsoft or Google account (your own multi-factor rules apply). Register an app in your Microsoft Entra or Google Cloud console with this redirect address, then enter its details here:</p>
    <p><code>${e(location.origin)}/api/sso/callback</code></p>
    <label>Provider</label><select name="provider">${['none', 'microsoft', 'google'].map((p) => `<option value="${p}" ${p === f.sso ? 'selected' : ''}>${p === 'none' ? 'Off' : p === 'microsoft' ? 'Microsoft' : 'Google'}</option>`).join('')}</select>
    <label>Client id</label><input name="client_id" value="${e(f.sso_client_id || '')}" autocomplete="off">
    <label>Microsoft directory (tenant) id, or your Google Workspace domain</label><input name="tenant" value="${e(f.sso_tenant || '')}" autocomplete="off">
    <label>Client secret (never shown again: enter it each time you save)</label><input name="client_secret" type="password" autocomplete="new-password">
    <p><button class="btn primary">Save</button></p></form>
  ${f.sso !== 'none' ? `<div class="card"><h2>Require single sign-on</h2>
    <p>${f.sso_verified ? '<span class="ok">A partner has signed in with SSO: it works.</span>' : 'To switch passwords off, a partner must first sign in once using the SSO button on the sign-in page, as proof it works.'}</p>
    <p>${f.sso_enforced ? 'Passwords are <strong>off</strong>: everyone signs in with SSO.' : 'Passwords and SSO both work.'}</p>
    <p><button class="btn ${f.sso_enforced ? '' : 'primary'}" data-act="ssoEnforce" data-on="${f.sso_enforced ? '0' : '1'}" ${f.sso_verified || f.sso_enforced ? '' : 'disabled'}>${f.sso_enforced ? 'Allow passwords again' : 'Require SSO for everyone'}</button></p></div>` : ''}`;
}

Object.assign(actions, {
  async changePassword() { await changePasswordDialog(true); },
  async uploadLogo() {
    const file = $('#logofile').files[0];
    if (!file) throw new Error('Choose a PNG or JPEG file first');
    const res = await fetch('/api/firm/logo', { method: 'POST', headers: { 'x-csrf-token': state.csrf }, body: file });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error);
    applyBrand((await api('GET', '/api/me')).firm);
    toast('Logo saved');
    await renderFirm();
  },
  async exportData() {
    const blob = await api('GET', '/api/export');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'firm-export.zip';
    a.click();
    URL.revokeObjectURL(a.href);
  },
  async revokeSupport() { await api('POST', '/api/support/revoke'); toast('Support access revoked'); await renderFirm(); },
  async disableUser({ id }) { await api('POST', `/api/users/${id}/disable`); await renderUsers(); },
  async enableUser({ id }) { await api('POST', `/api/users/${id}/enable`); await renderUsers(); },
  async resetUser({ id, name }) {
    const { value } = await modal({ title: 'Reset password?', html: `<p>${e(name)} is signed out everywhere and gets a new one-time password.</p>`, actions: [{ label: 'Reset', value: 'ok', primary: true }] });
    if (value !== 'ok') return;
    const { temporary_password } = await api('POST', `/api/users/${id}/reset-password`);
    await showOneTime('New one-time password', name, temporary_password);
    await renderUsers();
  },
  async ssoEnforce({ on }) { await api('POST', '/api/firm/sso/enforce', { on: on === '1' }); await renderSso(); },
  async removeCreds({ provider }) {
    const { value } = await modal({ title: 'Remove credentials?', html: '<p>The chosen folder is forgotten too. Nothing is deleted in your drive.</p>', actions: [{ label: 'Remove', value: 'ok', primary: true }] });
    if (value !== 'ok') return;
    await api('DELETE', `/api/precedents/${provider}/credentials`);
    await loadAll();
    await renderPrecedentSettings();
  },
});

document.addEventListener('submit', (ev) => {
  const form = ev.target;
  if (form.dataset.creds) {
    ev.preventDefault();
    const body = Object.fromEntries(new FormData(form));
    run(async () => { await api('PUT', `/api/precedents/${form.dataset.creds}/credentials`, body); toast('Credentials saved'); await loadAll(); await renderPrecedentSettings(); });
  }
  if (form.dataset.firmform) {
    ev.preventDefault();
    const f = Object.fromEntries(new FormData(form));
    run(async () => {
      if (form.dataset.firmform === 'settings') {
        await api('PUT', '/api/firm/settings', f);
        applyBrand((await api('GET', '/api/me')).firm);
        toast('Saved');
        await renderFirm();
      } else if (form.dataset.firmform === 'grant') {
        await api('POST', '/api/support/grant', { reason: f.reason, hours: Number(f.hours) });
        toast('Support access allowed');
        await renderFirm();
      } else if (form.dataset.firmform === 'adduser') {
        const made = await api('POST', '/api/users', f);
        await showOneTime('User added', made.username, made.temporary_password);
        await renderUsers();
      } else if (form.dataset.firmform === 'sso') {
        await api('PUT', '/api/firm/sso', { provider: f.provider, client_id: f.client_id, tenant: f.tenant, client_secret: f.client_secret });
        toast('Saved');
        await renderSso();
      }
    });
  }
});

document.addEventListener('change', (ev) => {
  const sel = ev.target.closest('[data-roleuser]');
  if (sel) run(async () => { await api('PUT', `/api/users/${sel.dataset.roleuser}/role`, { role: sel.value }); toast('Role changed'); await renderUsers(); });
});

run(init);

// ---------- help centre ----------
let helpItems;
const helpBtn = (id) => `<button class="btn small" data-act="helpFor" data-id="${id}" title="Help" aria-label="Help">?</button>`;
async function loadHelp() {
  if (!helpItems) {
    const [items, { fees }] = await Promise.all([fetch('/help.json').then((r) => r.json()), api('GET', '/api/fees')]);
    const vars = { hourly: rand(fees.default_hourly_cents), vat: `${+(fees.vat_rate * 100).toFixed(2)}%`, short_limit: fees.short_limit_minutes, page: rand(fees.per_page_cents), flat: rand(fees.flat_fee_cents), rounds: fees.max_revision_rounds };
    helpItems = items.map((i) => ({ ...i, a: i.a.replace(/\{\{(\w+)\}\}/g, (_, k) => vars[k] ?? '') }));
  }
}

async function renderHelp(topic = 'All', query = '') {
  await loadHelp();
  const mine = helpItems.filter((i) => i.role === 'all' || (i.role === 'office' ? isOffice() : i.role === state.user.role));
  const topics = ['All', ...new Set(mine.map((i) => i.topic))];
  const shown = mine.filter((i) => (topic === 'All' || i.topic === topic) && (i.q + ' ' + i.a).toLowerCase().includes(query.toLowerCase()));
  $('#help').innerHTML = `<h2>Help centre</h2>
    <input id="helpq" type="search" placeholder="Search, e.g. rounding, void, idle" value="${e(query)}" style="max-width:420px">
    <div class="chips">${topics.map((t) => `<button class="btn small ${t === topic ? 'on' : ''}" data-topic="${e(t)}">${e(t)}</button>`).join('')}</div>
    ${shown.map((i) => `<details id="faq-${e(i.id)}"><summary>${e(i.q)}</summary><p>${e(i.a)}</p></details>`).join('') || '<p class="muted">No answers match. Try a shorter search.</p>'}`;
  $('#helpq').oninput = (ev) => { renderHelp(topic, ev.target.value).then(() => { const q = $('#helpq'); q.focus(); q.setSelectionRange(q.value.length, q.value.length); }); };
  document.querySelectorAll('[data-topic]').forEach((b) => { b.onclick = () => renderHelp(b.dataset.topic, query); });
}

// Alt+T starts the timer when one can be started, or focuses Stop when running.
addEventListener('keydown', (ev) => {
  if (!ev.altKey || ev.code !== 'KeyT') return;
  const btn = document.querySelector('[data-act=start]:not(:disabled), [data-act=stop]');
  if (btn) btn.click();
});

// ---------- settings: precedent banks ----------
const credentialForm = (provider) => provider === 'microsoft'
  ? `<form data-creds="microsoft"><p class="muted">From your Azure app registration (Sites.Selected or Files.Read.All, admin consent granted).</p>
      <label>Directory (tenant) id</label><input name="tenant_id" autocomplete="off" required>
      <label>Application (client) id</label><input name="client_id" autocomplete="off" required>
      <label>Client secret value</label><input name="client_secret" type="password" autocomplete="new-password" required>
      <p><button class="btn primary">Save credentials</button></p></form>`
  : `<form data-creds="google"><p class="muted">The whole JSON key file of a service account that has Drive API access.</p>
      <label>Service account JSON</label><textarea name="service_account_json" rows="5" autocomplete="off" required></textarea>
      <p><button class="btn primary">Save credentials</button></p></form>`;

async function renderPrecedentSettings() {
  state.precStatus = await api('GET', '/api/precedents/status');
  const partner = state.user.role === 'partner';
  const card = (p) => `<div class="card"><h2>${e(p.label)}</h2>
    ${!p.configured ? `<p class="warn">Not connected yet. ${partner ? 'Enter your firm\'s own credentials below.' : 'A partner can connect it.'}</p>${partner ? credentialForm(p.provider) : ''}`
      : `${partner ? `<p class="row"><span class="ok">Credentials saved (encrypted, never shown again).</span> <button class="btn small danger" data-act="removeCreds" data-provider="${e(p.provider)}">Remove</button></p>` : ''}<p>${p.connected ? `Connected to folder <strong>${e(p.root_name)}</strong>. Read-only.` : 'No folder chosen yet.'}</p>
         ${p.share_with ? `<p class="muted">Share the Drive folder with <code>${e(p.share_with)}</code> as Viewer first.</p>` : ''}
         ${partner ? `<label>Link to the precedents folder</label><input id="plink_${e(p.provider)}" placeholder="https://…">
           <label>Reason (kept in the audit trail)</label><input id="preason_${e(p.provider)}" minlength="3">
           <p><button class="btn primary" data-act="savePrecRoot" data-provider="${e(p.provider)}">Save folder</button></p>` : '<p class="muted">Only a partner can change this.</p>'}`}
    </div>`;
  $('#precedents').innerHTML = `<div class="row" style="margin-bottom:12px"><h2 style="margin:0">Precedent banks</h2>${helpBtn('precedents')}</div>
    <p class="muted">Connect a Microsoft 365 or Google Drive folder of precedents. People can browse and view it read-only; nothing is copied into this system.</p>
    <div class="forms">${state.precStatus.map(card).join('')}</div>`;
}

// ---------- xero (Settings > Xero) ----------
async function renderXero() {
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
  $('#xero').innerHTML = `<div class="row" style="margin-bottom:12px"><h2 style="margin:0">Xero</h2>${helpBtn('xero')}</div><div class="forms">
    ${x.configured ? '' : `<div class="card"><h2>Not configured</h2><p>Xero credentials are not set on this server. Copy the Xero lines from <code>.env.example</code> into <code>.env</code>, fill them in and restart.
      The redirect URI registered in Xero must be <code>${e(x.redirect_uri || 'http://127.0.0.1:8097/api/xero/callback')}</code>.</p></div>`}
    <div class="card"><h2>1. POPIA acknowledgement</h2>
      ${x.consented ? '<p class="ok">Recorded.</p>' : `<p>Invoice records (client names, contact details, invoice lines) will be sent to Xero, which stores them outside South Africa.</p>
        <label style="display:flex;gap:8px"><input type="checkbox" id="xeroack" style="width:auto"> The firm is the responsible party, chooses to send these records to its own Xero organisation, and has read Xero's terms and data processing addendum.</label>
        <p><button class="btn primary" data-act="xeroConsent" ${partner ? '' : 'disabled'}>Record acknowledgement</button>${partner ? '' : ' <span class="muted">Partner only</span>'}</p>`}</div>
    <div class="card"><h2>2. Connection</h2>
      <p>Status: <span class="badge">${e(x.status.replace('_', ' '))}</span>${x.tenant_name ? ' · ' + e(x.tenant_name) : ''}</p>
      ${x.last_error ? `<p class="bad">${e(x.last_error)}</p>` : ''}${tenantPicker}
      <p class="row"><button class="btn primary" data-act="xeroConnect" ${x.configured && x.consented && partner ? '' : 'disabled'}>${connected ? 'Reconnect' : 'Connect to Xero'}</button>
        ${connected ? `<button class="btn danger" data-act="xeroDisconnect" ${partner ? '' : 'disabled'}>Disconnect</button>` : ''}</p></div>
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
