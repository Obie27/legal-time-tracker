// One-way sync of approved invoices to ONE Xero organisation. Design follows the Business Dashboard integration
// (docs/integrations/int-xero-v1.md there): single-use refresh tokens, encrypted token storage, check-before-create,
// idempotency keys, a totals check, and never editing an invoice that is already in Xero.
import { createCipheriv, createDecipheriv, createHash, randomBytes } from 'node:crypto';

export const CONSENT_VERSION = 1;
const SCOPE = 'offline_access accounting.contacts accounting.settings accounting.invoices'; // least privilege
const URLS = {
  auth: 'https://login.xero.com/identity/connect/authorize',
  token: 'https://identity.xero.com/connect/token',
  connections: 'https://api.xero.com/connections',
  api: 'https://api.xero.com/api.xro/2.0',
};
const SEND_BATCH_LIMIT = 25;
const MAX_ATTEMPTS = 4;

export class XeroError extends Error {}

// ---------- token vault: AES-256-GCM, never stored or logged in clear ----------
const keyBytes = (key) => createHash('sha256').update(key).digest();
export function encrypt(text, key) {
  const iv = randomBytes(12);
  const cipher = createCipheriv('aes-256-gcm', keyBytes(key), iv);
  const body = Buffer.concat([cipher.update(text, 'utf8'), cipher.final()]);
  return 'v1:' + Buffer.concat([iv, cipher.getAuthTag(), body]).toString('base64');
}
export function decrypt(stored, key) {
  const raw = Buffer.from(stored.replace(/^v1:/, ''), 'base64');
  const decipher = createDecipheriv('aes-256-gcm', keyBytes(key), raw.subarray(0, 12));
  decipher.setAuthTag(raw.subarray(12, 28));
  return Buffer.concat([decipher.update(raw.subarray(28)), decipher.final()]).toString('utf8');
}

const rand = (cents) => Number((cents / 100).toFixed(2));
const sastDate = (iso) => new Date(Date.parse(iso) + 2 * 3600e3).toISOString().slice(0, 10);

/**
 * Xero invoice body. Quantity is always 1 and UnitAmount the line amount, so each line equals ours to the cent.
 * Xero rounds tax per line while we round on the invoice, so the difference is put on the largest taxed line
 * through TaxAmount: the Xero total then equals ours.
 */
export function buildPayload(invoice, lines, contactId, mappings) {
  const taxes = lines.map((l) => Math.round(l.amount_cents * invoice.vat_rate));
  const diff = invoice.vat_cents - taxes.reduce((a, b) => a + b, 0);
  if (diff !== 0) {
    let target = -1;
    lines.forEach((l, i) => { if (l.amount_cents > 0 && (target < 0 || l.amount_cents >= lines[target].amount_cents)) target = i; });
    if (target >= 0) taxes[target] += diff;
  }
  const date = sastDate(invoice.created_at);
  return {
    Type: 'ACCREC',
    Contact: { ContactID: contactId },
    InvoiceNumber: invoice.number,
    Reference: invoice.period,
    Date: date,
    DueDate: sastDate(new Date(Date.parse(date) + 7 * 86400e3).toISOString()),
    CurrencyCode: 'ZAR',
    Status: 'AUTHORISED',
    LineAmountTypes: 'Exclusive',
    LineItems: lines.map((l, i) => ({
      Description: l.description, Quantity: 1, UnitAmount: rand(l.amount_cents),
      AccountCode: mappings.sales_account, TaxType: mappings.tax_type, TaxAmount: rand(taxes[i]),
    })),
  };
}

const defaultHttp = async (method, url, headers, body) => {
  const res = await fetch(url, { method, headers, body });
  return { status: res.status, headers: res.headers, text: await res.text() };
};

export function createXero({ db, config, audit, http = defaultHttp, now = () => Date.now(), sleep = (ms) => new Promise((r) => setTimeout(r, ms)) }) {
  const states = new Map(); // one-time OAuth state -> expiry. Single process, so memory is enough.
  let refreshing = null; // refresh tokens are single use: never run two refreshes at once

  const configured = () => Boolean(config.clientId && config.clientSecret && config.redirectUri && config.tokenKey && config.tokenKey.length >= 32);
  const connection = () => db.prepare('SELECT * FROM xero_connection WHERE id = 1').get();
  const hasConsent = () => Boolean(db.prepare('SELECT id FROM xero_consents WHERE version = ?').get(CONSENT_VERSION));
  const setting = (key) => db.prepare('SELECT value FROM xero_settings WHERE tenant_id = ? AND key = ?').get(connection().tenant_id, key)?.value;

  function requireReady() {
    const c = connection();
    if (!configured()) throw new XeroError('Xero is not configured on this server (see .env.example).');
    if (!c || c.status === 'disconnected') throw new XeroError('Xero is not connected.');
    if (c.status === 'needs_reconnect') throw new XeroError('Xero needs reconnecting.');
    if (!c.tenant_id) throw new XeroError('Choose the Xero organisation first.');
    return c;
  }

  // ---------- OAuth ----------
  function startConnect() {
    if (!configured()) throw new XeroError('Xero is not configured on this server (see .env.example).');
    if (!hasConsent()) throw new XeroError('Record the POPIA acknowledgement before connecting.');
    const state = randomBytes(24).toString('hex');
    states.set(state, now() + 10 * 60e3);
    const query = new URLSearchParams({ response_type: 'code', client_id: config.clientId, redirect_uri: config.redirectUri, scope: SCOPE, state });
    return `${URLS.auth}?${query}`;
  }

  async function tokenRequest(params) {
    const basic = Buffer.from(`${config.clientId}:${config.clientSecret}`).toString('base64');
    const res = await http('POST', URLS.token, { Authorization: `Basic ${basic}`, 'Content-Type': 'application/x-www-form-urlencoded' }, new URLSearchParams(params).toString());
    let data = {};
    try { data = JSON.parse(res.text); } catch { /* not JSON */ }
    if (res.status >= 200 && res.status < 300 && data.access_token && data.refresh_token) return data;
    console.error(`Xero token request failed: HTTP ${res.status} ${data.error || ''}`); // never the body: it may hold tokens
    if (data.error === 'invalid_grant') {
      db.prepare("UPDATE xero_connection SET status = 'needs_reconnect', last_error = 'Xero refused the refresh token' WHERE id = 1").run();
      throw new XeroError('Xero needs reconnecting.');
    }
    throw new XeroError('Xero did not accept the connection request.');
  }

  function storeTokens(tokens) {
    const t = now();
    db.prepare(`INSERT INTO xero_connection (id, status, access_enc, refresh_enc, access_expires_at, refresh_expires_at, last_error)
                VALUES (1, 'connected', ?, ?, ?, ?, NULL)
                ON CONFLICT(id) DO UPDATE SET status = 'connected', access_enc = excluded.access_enc, refresh_enc = excluded.refresh_enc,
                  access_expires_at = excluded.access_expires_at, refresh_expires_at = excluded.refresh_expires_at, last_error = NULL`)
      .run(encrypt(tokens.access_token, config.tokenKey), encrypt(tokens.refresh_token, config.tokenKey),
        new Date(t + (tokens.expires_in || 1800) * 1000).toISOString(), new Date(t + 60 * 86400e3).toISOString());
  }

  async function finishConnect(code, state) {
    const expiry = states.get(state);
    states.delete(state); // one use only
    if (!code || !expiry || expiry < now()) throw new XeroError('The Xero sign-in expired or was not started here. Try again.');
    storeTokens(await tokenRequest({ grant_type: 'authorization_code', code, redirect_uri: config.redirectUri }));
    const orgs = await tenants();
    if (orgs.length === 1) await chooseTenant(orgs[0].tenantId);
  }

  async function accessToken() {
    const c = connection();
    if (!c || !c.access_enc) throw new XeroError('Xero is not connected.');
    if (c.status === 'needs_reconnect') throw new XeroError('Xero needs reconnecting.');
    if (Date.parse(c.access_expires_at) > now() + 60e3) return decrypt(c.access_enc, config.tokenKey);
    return refreshAccessToken();
  }

  async function refreshAccessToken() {
    refreshing ??= (async () => {
      try {
        const c = connection();
        const tokens = await tokenRequest({ grant_type: 'refresh_token', refresh_token: decrypt(c.refresh_enc, config.tokenKey) });
        storeTokens(tokens); // the old refresh token is spent: the new one must be saved before anything else happens
        return tokens.access_token;
      } finally {
        refreshing = null;
      }
    })();
    return refreshing;
  }

  /** Calls Xero. Retries 429 and 5xx (up to 4 tries); one refresh and retry on 401. */
  async function call(method, url, { body, tenant = true, headers: extra = {} } = {}) {
    let refreshedOn401 = false;
    for (let attempt = 1; ; attempt++) {
      const headers = { Authorization: `Bearer ${await accessToken()}`, Accept: 'application/json', ...extra };
      if (tenant) headers['xero-tenant-id'] = connection().tenant_id;
      if (body) headers['Content-Type'] = 'application/json';
      const res = await http(method, url, headers, body ? JSON.stringify(body) : undefined);
      let data = {};
      try { data = JSON.parse(res.text); } catch { /* empty or non-JSON */ }

      if (res.status >= 200 && res.status < 300) return data;
      if (res.status === 401 && !refreshedOn401) {
        refreshedOn401 = true;
        db.prepare("UPDATE xero_connection SET access_expires_at = '1970-01-01T00:00:00.000Z' WHERE id = 1").run();
        continue;
      }
      if (res.status === 401 || res.status === 403) {
        db.prepare("UPDATE xero_connection SET status = 'needs_reconnect', last_error = ? WHERE id = 1").run(`Xero answered ${res.status}`);
        throw new XeroError('Xero needs reconnecting.');
      }
      if ((res.status === 429 || res.status >= 500) && attempt < MAX_ATTEMPTS) {
        const wait = Math.min(Number(res.headers?.get?.('retry-after')) || attempt, 30);
        await sleep(wait * 1000);
        continue;
      }
      const validation = data.Elements?.flatMap((el) => (el.ValidationErrors || []).map((v) => v.Message)).join('; ');
      console.error(`Xero ${method} ${url.replace(URLS.api, '')} failed: HTTP ${res.status} ${validation || data.Message || ''}`);
      throw new XeroError(validation || data.Message || `Xero answered HTTP ${res.status}`);
    }
  }

  async function tenants() {
    const list = await call('GET', URLS.connections, { tenant: false });
    return list.map((t) => ({ tenantId: t.tenantId, tenantName: t.tenantName }));
  }

  async function chooseTenant(tenantId) {
    const match = (await tenants()).find((t) => t.tenantId === tenantId);
    if (!match) throw new XeroError('That Xero organisation is not available to this connection.');
    db.prepare('UPDATE xero_connection SET tenant_id = ?, tenant_name = ? WHERE id = 1').run(match.tenantId, match.tenantName);
  }

  function disconnect() {
    // Local only: nothing in Xero is deleted. Sync records stay, so reconnecting to the same company resumes cleanly.
    db.prepare("UPDATE xero_connection SET status = 'disconnected', access_enc = NULL, refresh_enc = NULL, access_expires_at = NULL, refresh_expires_at = NULL, tenant_id = NULL, tenant_name = NULL WHERE id = 1").run();
  }

  // ---------- reference data and mappings ----------
  async function refreshReference() {
    const c = requireReady();
    const accounts = (await call('GET', `${URLS.api}/Accounts`)).Accounts || [];
    const rates = (await call('GET', `${URLS.api}/TaxRates`)).TaxRates || [];
    db.exec('BEGIN');
    try {
      db.prepare('DELETE FROM xero_ref WHERE tenant_id = ?').run(c.tenant_id);
      const insert = db.prepare('INSERT INTO xero_ref (tenant_id, kind, code, name, rate) VALUES (?,?,?,?,?)');
      for (const a of accounts) if (a.Status === 'ACTIVE' && a.Class === 'REVENUE' && a.Code) insert.run(c.tenant_id, 'account', a.Code, a.Name, null);
      for (const r of rates) if (r.Status === 'ACTIVE' && r.CanApplyToRevenue) insert.run(c.tenant_id, 'tax_rate', r.TaxType, r.Name, r.EffectiveRate ?? null);
      db.exec('COMMIT');
    } catch (err) {
      db.exec('ROLLBACK');
      throw err;
    }
  }

  function saveMappings({ sales_account, tax_type }) {
    const c = requireReady();
    const known = (kind, code) => db.prepare('SELECT 1 FROM xero_ref WHERE tenant_id = ? AND kind = ? AND code = ?').get(c.tenant_id, kind, code);
    if (!known('account', sales_account)) throw new XeroError('Choose a sales account from the list (refresh from Xero first).');
    if (!known('tax_rate', tax_type)) throw new XeroError('Choose a tax rate from the list (refresh from Xero first).');
    const put = db.prepare('INSERT INTO xero_settings (tenant_id, key, value) VALUES (?,?,?) ON CONFLICT(tenant_id, key) DO UPDATE SET value = excluded.value');
    put.run(c.tenant_id, 'sales_account', sales_account);
    put.run(c.tenant_id, 'tax_type', tax_type);
  }

  // ---------- sending ----------
  const saveSync = (entity, localId, tenantId, fields) =>
    db.prepare(`INSERT INTO xero_sync (entity, local_id, tenant_id, xero_id, xero_total_cents, status, last_error, sent_at)
                VALUES (?,?,?,?,?,?,?,?)
                ON CONFLICT(entity, local_id, tenant_id) DO UPDATE SET xero_id = excluded.xero_id, xero_total_cents = excluded.xero_total_cents,
                  status = excluded.status, last_error = excluded.last_error, sent_at = excluded.sent_at`)
      .run(entity, localId, tenantId, fields.xero_id ?? null, fields.total ?? null, fields.status, fields.error ?? null, new Date(now()).toISOString());

  /** The client's Xero contact: reuse a stored link, else look up by our id as ContactNumber, else create. */
  async function ensureContact(client, tenantId) {
    const linked = db.prepare("SELECT xero_id FROM xero_sync WHERE entity = 'contact' AND local_id = ? AND tenant_id = ? AND status = 'sent'").get(client.id, tenantId);
    if (linked) return linked.xero_id;
    const found = (await call('GET', `${URLS.api}/Contacts?where=${encodeURIComponent(`ContactNumber=="${client.id}"`)}`)).Contacts || [];
    if (found.length > 1) throw new XeroError(`Several Xero contacts match ${client.name}: resolve in Xero first.`);
    let contactId = found[0]?.ContactID;
    if (!contactId) {
      const body = { Contacts: [{ Name: client.name, ContactNumber: client.id, EmailAddress: client.email || undefined, TaxNumber: client.vat_number || undefined }] };
      contactId = (await call('POST', `${URLS.api}/Contacts`, { body, headers: { 'Idempotency-Key': hash(`contact:${tenantId}:${client.id}`) } })).Contacts[0].ContactID;
    }
    saveSync('contact', client.id, tenantId, { xero_id: contactId, status: 'sent' });
    return contactId;
  }

  const hash = (text) => createHash('sha256').update(text).digest('hex');

  async function sendOne(invoice, tenantId, mappings) {
    const lines = db.prepare('SELECT * FROM invoice_lines WHERE invoice_id = ? ORDER BY date, description').all(invoice.id);
    const client = db.prepare('SELECT * FROM clients WHERE id = ?').get(invoice.client_id);
    const contactId = await ensureContact(client, tenantId);

    // A lost reply must not create a duplicate: ask Xero first.
    const existing = ((await call('GET', `${URLS.api}/Invoices?InvoiceNumbers=${encodeURIComponent(invoice.number)}`)).Invoices || [])[0];
    let sent = existing;
    if (existing && existing.Status === 'VOIDED') {
      saveSync('invoice', invoice.id, tenantId, { status: 'flagged', error: 'That invoice number is voided in Xero and cannot be reused' });
      return { status: 'flagged', message: 'That invoice number is voided in Xero and cannot be reused' };
    }
    if (!existing) {
      const payload = buildPayload(invoice, lines, contactId, mappings);
      const key = hash(`invoice:${tenantId}:${invoice.id}:${invoice.total_cents}`);
      sent = (await call('POST', `${URLS.api}/Invoices`, { body: { Invoices: [payload] }, headers: { 'Idempotency-Key': key } })).Invoices[0];
    }

    const xeroCents = Math.round(Number(sent.Total) * 100);
    if (Math.abs(xeroCents - invoice.total_cents) > 1) {
      const message = `Totals differ: ours ${rand(invoice.total_cents)}, Xero ${sent.Total}. Check the tax mapping, then fix in Xero by hand`;
      saveSync('invoice', invoice.id, tenantId, { xero_id: sent.InvoiceID, total: xeroCents, status: 'flagged', error: message });
      return { status: 'flagged', message };
    }
    saveSync('invoice', invoice.id, tenantId, { xero_id: sent.InvoiceID, total: xeroCents, status: 'sent' });
    return { status: 'sent', message: existing ? 'Already in Xero: linked' : 'Sent' };
  }

  /** Sends up to 25 approved invoices that are not yet in Xero. Returns one result per invoice. */
  async function sendInvoices(userId) {
    const c = requireReady();
    const mappings = { sales_account: setting('sales_account'), tax_type: setting('tax_type') };
    if (!mappings.sales_account || !mappings.tax_type) throw new XeroError('Map the sales account and tax rate first.');
    const pending = db.prepare(`
      SELECT i.* FROM invoices i
      LEFT JOIN xero_sync x ON x.entity = 'invoice' AND x.local_id = i.id AND x.tenant_id = ?
      WHERE i.status = 'approved' AND (x.status IS NULL OR x.status = 'error') ORDER BY i.number LIMIT ?`).all(c.tenant_id, SEND_BATCH_LIMIT);
    const results = [];
    for (const invoice of pending) {
      try {
        results.push({ number: invoice.number, ...(await sendOne(invoice, c.tenant_id, mappings)) });
      } catch (err) {
        if (!(err instanceof XeroError)) throw err;
        saveSync('invoice', invoice.id, c.tenant_id, { status: 'error', error: err.message });
        results.push({ number: invoice.number, status: 'error', message: err.message });
        if (connection().status === 'needs_reconnect') break; // the rest cannot succeed
      }
    }
    audit(userId, 'xero', c.tenant_id, 'send_invoices', null, { results: results.map((r) => `${r.number}: ${r.status}`) });
    return results;
  }

  function status() {
    const c = connection();
    const tenantId = c?.tenant_id;
    const ref = (kind) => (tenantId ? db.prepare('SELECT code, name, rate FROM xero_ref WHERE tenant_id = ? AND kind = ? ORDER BY code').all(tenantId, kind) : []);
    return {
      configured: configured(),
      consent_version: CONSENT_VERSION,
      consented: hasConsent(),
      status: c ? c.status : 'disconnected',
      tenant_id: tenantId || null,
      tenant_name: c?.tenant_name || null,
      last_error: c?.last_error || null,
      accounts: ref('account'),
      tax_rates: ref('tax_rate'),
      mappings: tenantId ? { sales_account: setting('sales_account') || '', tax_type: setting('tax_type') || '' } : {},
      redirect_uri: config.redirectUri || null,
    };
  }

  return { configured, hasConsent, startConnect, finishConnect, tenants, chooseTenant, disconnect, refreshReference, saveMappings, sendInvoices, status };
}
