// The platform operator console. Shows firms, seats and storage only: never a firm's matters, time or documents.
const $ = (s) => document.querySelector(s);
const e = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
let csrf = '';

function toast(message, bad = false) {
  const t = $('#toast');
  t.textContent = message; t.className = bad ? 'err' : ''; t.style.display = 'block';
  clearTimeout(toast.timer); toast.timer = setTimeout(() => { t.style.display = 'none'; }, bad ? 6000 : 3000);
}

async function api(method, path, body) {
  const res = await fetch(path, { method, headers: { 'content-type': 'application/json', 'x-csrf-token': csrf }, body: body ? JSON.stringify(body) : undefined });
  const data = await res.json();
  if (res.status === 401 && path !== '/api/operator/login') { showLogin(); throw new Error('Please sign in again'); }
  if (!res.ok) throw new Error(data.error || 'Request failed');
  return data;
}

// A dialog with a text answer. Resolves the text, or null when cancelled.
function ask(title, html) {
  const dlg = $('#dlg'); const form = $('#dlgform');
  form.innerHTML = `<h2>${e(title)}</h2>${html}<div class="row" style="margin-top:12px;justify-content:flex-end"><button class="btn" value="cancel" formnovalidate>Cancel</button><button class="btn primary" value="ok">OK</button></div>`;
  dlg.returnValue = '';
  return new Promise((resolve) => {
    dlg.onclose = () => resolve(dlg.returnValue === 'ok' ? Object.fromEntries(new FormData(form)) : null);
    dlg.showModal();
  });
}
const tell = (title, html) => ask(title, html);

function showLogin() {
  document.body.classList.add('anon');
  $('#loginbox').style.display = ''; $('#console').style.display = 'none'; $('#logout').style.display = 'none'; $('#who').textContent = '';
}

async function load() {
  const firms = await api('GET', '/api/operator/firms');
  $('#firms').innerHTML = `<table><tr><th>Firm</th><th>Address</th><th>Status</th><th>Seats</th><th>Storage</th><th>SSO</th><th></th></tr>${firms.map((f) => `<tr>
    <td>${e(f.name)}</td><td>${e(f.slug)}</td><td>${f.status === 'active' ? 'active' : '<span class="bad">suspended</span>'}</td>
    <td>${f.seats_used} / ${f.seat_limit}</td><td>${f.storage_used_mb} / ${f.storage_limit_mb} MB</td><td>${e(f.sso)}${f.sso_enforced ? ' (required)' : ''}</td>
    <td style="white-space:nowrap"><button class="btn small" data-act="limits" data-id="${e(f.id)}" data-seats="${f.seat_limit}" data-mb="${f.storage_limit_mb}">Limits</button>
      <button class="btn small" data-act="${f.status === 'active' ? 'suspend' : 'activate'}" data-id="${e(f.id)}">${f.status === 'active' ? 'Suspend' : 'Activate'}</button>
      <button class="btn small" data-act="resetPartner" data-id="${e(f.id)}">Reset partner password</button>
      <button class="btn small" data-act="supportAudit" data-id="${e(f.id)}">Support view</button>
      <button class="btn small danger" data-act="deleteFirm" data-id="${e(f.id)}" data-slug="${e(f.slug)}">Delete</button></td></tr>`).join('')}</table>`;
}

async function enter({ operator, csrf: token }) {
  csrf = token;
  document.body.classList.remove('anon');
  $('#loginbox').style.display = 'none'; $('#console').style.display = ''; $('#logout').style.display = '';
  $('#who').textContent = operator.username;
  await load();
}

const actions = {
  async logout() { await api('POST', '/api/operator/logout'); showLogin(); },
  async limits({ id, seats, mb }) {
    const d = await ask('Seats and storage', `<label>Seats</label><input name="seat_limit" type="number" min="1" max="1000" value="${e(seats)}"><label>Storage (MB)</label><input name="storage_limit_mb" type="number" min="100" value="${e(mb)}">`);
    if (!d) return;
    await api('PATCH', `/api/operator/firms/${id}`, { seat_limit: Number(d.seat_limit), storage_limit_mb: Number(d.storage_limit_mb) });
    await load();
  },
  async suspend({ id }) { if (await ask('Suspend this firm?', '<p>Everyone is signed out and cannot sign in until it is activated again. Nothing is deleted.</p>')) { await api('PATCH', `/api/operator/firms/${id}`, { status: 'suspended' }); await load(); } },
  async activate({ id }) { await api('PATCH', `/api/operator/firms/${id}`, { status: 'active' }); await load(); },
  async resetPartner({ id }) {
    const d = await ask('Reset a partner password', '<label>Partner username</label><input name="username" required>');
    if (!d) return;
    const r = await api('POST', `/api/operator/firms/${id}/reset-partner`, { username: d.username });
    await tell('One-time password', `<p>Give it to <strong>${e(d.username)}</strong>. Shown once; they must change it at sign-in.</p><p><code style="font-size:18px;user-select:all">${e(r.temporary_password)}</code></p>`);
  },
  async supportAudit({ id }) {
    try {
      const rows = await api('GET', `/api/operator/firms/${id}/support-audit`);
      await tell('Recent activity (support access granted)', `<div style="max-height:320px;overflow:auto"><table>${rows.map((r) => `<tr><td>${e(r.at)}</td><td>${e(r.entity)}</td><td>${e(r.action)}</td></tr>`).join('')}</table></div>`);
    } catch (err) { toast(err.message, true); }
  },
  async deleteFirm({ id, slug }) {
    const d = await ask('Delete this firm permanently?', `<p class="bad">Every record and file of this firm is erased. This cannot be undone. Make sure the firm has taken its export.</p><label>Type <code>${e(slug)}</code> to confirm</label><input name="confirm_slug" required>`);
    if (!d) return;
    const r = await api('POST', `/api/operator/firms/${id}/delete`, { confirm_slug: d.confirm_slug });
    toast(r.verified ? 'Deleted and verified: nothing is left' : 'Deleted, but some rows remain: check the server log', !r.verified);
    await load();
  },
};

document.addEventListener('click', (ev) => {
  const el = ev.target.closest('[data-act]');
  if (el) actions[el.dataset.act](el.dataset).catch((err) => toast(err.message, true));
});

document.addEventListener('submit', (ev) => {
  if (ev.target.id === 'loginform') {
    ev.preventDefault();
    api('POST', '/api/operator/login', Object.fromEntries(new FormData(ev.target)))
      .then(enter).catch((err) => { $('#loginerr').textContent = err.message; });
  }
  if (ev.target.id === 'newfirm') {
    ev.preventDefault();
    const f = Object.fromEntries(new FormData(ev.target));
    f.seat_limit = Number(f.seat_limit);
    api('POST', '/api/operator/firms', f).then(async (made) => {
      ev.target.reset();
      await load();
      await tell('Firm created', `<p>Sign-in address: <code>${e(made.slug)}</code> · partner <strong>${e(made.partner_username)}</strong></p><p>One-time password (shown once):</p><p><code style="font-size:18px;user-select:all">${e(made.temporary_password)}</code></p>`);
    }).catch((err) => toast(err.message, true));
  }
});

fetch('/api/operator/me').then(async (res) => { if (res.ok) await enter(await res.json()); else showLogin(); });
