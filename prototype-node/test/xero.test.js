import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createApp } from '../src/server.js';
import { buildPayload, encrypt, decrypt } from '../src/xero.js';

// ---------- a fake Xero (no network) ----------
function fakeXero() {
  const s = {
    access: 'at-0', refresh: 'rt-0', n: 0, refreshCalls: 0, tenants: [{ tenantId: 't1', tenantName: 'Demo Co' }],
    contacts: [], invoices: [], posts: 0, failRefresh: false, skewTotal: 0, fail429Once: false, fail401Once: false,
  };
  const reply = (status, data) => ({ status, headers: { get: () => null }, text: JSON.stringify(data) });
  const http = async (method, url, headers, body) => {
    if (url.includes('identity.xero.com')) {
      const p = new URLSearchParams(body);
      if (p.get('grant_type') === 'refresh_token') {
        s.refreshCalls++;
        if (s.failRefresh || p.get('refresh_token') !== s.refresh) return reply(400, { error: 'invalid_grant' }); // single use
      } else if (p.get('code') !== 'good-code') return reply(400, { error: 'invalid_grant' });
      s.n++;
      s.access = `at-${s.n}`;
      s.refresh = `rt-${s.n}`;
      return reply(200, { access_token: s.access, refresh_token: s.refresh, expires_in: 1800 });
    }
    if (headers.Authorization !== `Bearer ${s.access}` || s.fail401Once) { s.fail401Once = false; return reply(401, {}); }
    if (url.endsWith('/connections')) return reply(200, s.tenants);
    if (url.endsWith('/Accounts')) return reply(200, { Accounts: [
      { Code: '200', Name: 'Sales', Class: 'REVENUE', Status: 'ACTIVE' }, { Code: '400', Name: 'Rent', Class: 'EXPENSE', Status: 'ACTIVE' }] });
    if (url.endsWith('/TaxRates')) return reply(200, { TaxRates: [
      { TaxType: 'OUTPUT3', Name: 'VAT 15%', EffectiveRate: 15, Status: 'ACTIVE', CanApplyToRevenue: true },
      { TaxType: 'INPUT3', Name: 'Input VAT', EffectiveRate: 15, Status: 'ACTIVE', CanApplyToRevenue: false }] });
    if (url.includes('/Contacts')) {
      if (method === 'GET') {
        const number = decodeURIComponent(url).match(/ContactNumber=="([^"]+)"/)[1];
        return reply(200, { Contacts: s.contacts.filter((c) => c.ContactNumber === number) });
      }
      const c = { ...JSON.parse(body).Contacts[0], ContactID: `xc-${s.contacts.length + 1}` };
      s.contacts.push(c);
      return reply(200, { Contacts: [c] });
    }
    if (url.includes('/Invoices')) {
      if (method === 'GET') {
        const number = decodeURIComponent(url.split('InvoiceNumbers=')[1]);
        return reply(200, { Invoices: s.invoices.filter((i) => i.InvoiceNumber === number) });
      }
      if (s.fail429Once) { s.fail429Once = false; return reply(429, {}); }
      s.posts++;
      const inv = JSON.parse(body).Invoices[0];
      const total = inv.LineItems.reduce((sum, l) => sum + l.UnitAmount + l.TaxAmount, 0) + s.skewTotal;
      const saved = { ...inv, InvoiceID: `xi-${s.invoices.length + 1}`, Total: Number(total.toFixed(2)), Status: 'AUTHORISED' };
      s.invoices.push(saved);
      return reply(200, { Invoices: [saved] });
    }
    return reply(404, {});
  };
  return { s, http };
}

async function boot(fake = fakeXero()) {
  const dir = mkdtempSync(join(tmpdir(), 'ltt-x-'));
  const app = createApp({
    dbPath: join(dir, 't.db'), docsDir: join(dir, 'docs'), xeroHttp: fake.http, xeroSleep: async () => {},
    xeroConfig: { clientId: 'cid', clientSecret: 'secret', redirectUri: 'http://127.0.0.1/cb', tokenKey: 'k'.repeat(32) },
  });
  await new Promise((r) => app.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${app.address().port}`;
  app.db.exec(`
    INSERT INTO users (id, name, role) VALUES ('fe', 'Fee Earner', 'fee_earner'), ('adm', 'Billing Admin', 'billing_admin'), ('ptn', 'Partner', 'partner');
    INSERT INTO clients (id, name, email) VALUES ('c1', 'Acme', 'a@example.invalid');
    INSERT INTO matters (id, client_id, ref, title) VALUES ('m1', 'c1', 'M-1', 'Acme general');
  `);
  const call = async (method, path, body, user = 'ptn') => {
    const res = await fetch(base + path, { method, redirect: 'manual', headers: { 'x-user-id': user, 'content-type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
    const type = res.headers.get('content-type') || '';
    return { status: res.status, location: res.headers.get('location'), body: type.includes('json') ? await res.json() : await res.text() };
  };
  const connect = async () => {
    await call('POST', '/api/xero/consent', { accept: true });
    const { body } = await call('POST', '/api/xero/connect');
    const state = new URL(body.url).searchParams.get('state');
    return call('GET', `/api/xero/callback?code=good-code&state=${state}`);
  };
  const ready = async () => {
    await connect();
    await call('POST', '/api/xero/refresh-reference');
    return call('POST', '/api/xero/mappings', { sales_account: '200', tax_type: 'OUTPUT3' });
  };
  const approveInvoice = async (minutes = 30) => {
    await call('POST', '/api/logs', { matter_id: 'm1', activity: 'consultation', started_at: '2026-01-15T08:00:00+02:00', minutes, reason: 'Call not timed' }, 'adm');
    return (await call('POST', '/api/billing/approve', { month: '2026-01', client_id: 'c1' }, 'adm')).body;
  };
  return { app, call, connect, ready, approveInvoice, fake, close: () => { app.closeAllConnections(); app.close(); } };
}

// ---------- pure parts ----------
test('payload: Xero line totals add up to our invoice exactly, even when per-line VAT rounding differs', () => {
  const lines = [{ description: 'a', amount_cents: 10, date: 'd' }, { description: 'b', amount_cents: 10, date: 'd' }, { description: 'c', amount_cents: 10, date: 'd' }];
  const invoice = { number: 'INV-1', period: '2026-01', created_at: '2026-01-31T10:00:00Z', vat_rate: 0.15, subtotal_cents: 30, vat_cents: 5, total_cents: 35 };
  const payload = buildPayload(invoice, lines, 'contact', { sales_account: '200', tax_type: 'OUTPUT3' });
  const total = payload.LineItems.reduce((sum, l) => sum + Math.round((l.UnitAmount + l.TaxAmount) * 100), 0);
  assert.equal(total, 35); // naive per-line rounding would give 33
  assert.equal(payload.DueDate, '2026-02-07');
});

test('token vault round-trips and rejects a wrong key', () => {
  const stored = encrypt('secret-token', 'k'.repeat(32));
  assert.ok(stored.startsWith('v1:') && !stored.includes('secret-token'));
  assert.equal(decrypt(stored, 'k'.repeat(32)), 'secret-token');
  assert.throws(() => decrypt(stored, 'x'.repeat(32)));
});

// ---------- connection ----------
test('connect needs the POPIA acknowledgement and a partner; scopes are least privilege', async () => {
  const { call, close } = await boot();
  assert.equal((await call('POST', '/api/xero/connect')).status, 502); // no consent yet
  assert.equal((await call('POST', '/api/xero/consent', { accept: true }, 'adm')).status, 403);
  await call('POST', '/api/xero/consent', { accept: true });
  const { body } = await call('POST', '/api/xero/connect');
  const scope = new URL(body.url).searchParams.get('scope');
  assert.match(scope, /accounting\.invoices/);
  assert.doesNotMatch(scope, /payments|banktransactions|payroll/);
  close();
});

test('callback: unknown or reused state is refused; good state connects and picks the only organisation', async () => {
  const { call, connect, close } = await boot();
  await call('POST', '/api/xero/consent', { accept: true });
  assert.equal((await call('GET', '/api/xero/callback?code=good-code&state=forged')).location, '/?xero=error');
  assert.equal((await call('GET', '/api/xero/status')).body.status, 'disconnected');
  assert.equal((await connect()).location, '/?xero=connected');
  const status = (await call('GET', '/api/xero/status')).body;
  assert.equal(status.status, 'connected');
  assert.equal(status.tenant_name, 'Demo Co');
  close();
});

test('tokens are stored encrypted, never in clear', async () => {
  const { app, connect, close } = await boot();
  await connect();
  const row = app.db.prepare('SELECT * FROM xero_connection').get();
  assert.ok(row.access_enc.startsWith('v1:'));
  assert.ok(!JSON.stringify(row).includes('at-1'));
  close();
});

// ---------- sending ----------
test('mappings must come from Xero\'s own lists; fee-earners cannot send', async () => {
  const { call, connect, close } = await boot();
  await connect();
  await call('POST', '/api/xero/refresh-reference');
  assert.equal((await call('POST', '/api/xero/mappings', { sales_account: '400', tax_type: 'OUTPUT3' })).status, 502); // expense account
  assert.equal((await call('POST', '/api/xero/mappings', { sales_account: '200', tax_type: 'INPUT3' })).status, 502); // purchases-only rate
  assert.equal((await call('POST', '/api/xero/send', null, 'fe')).status, 403);
  close();
});

test('send: contact created once, invoice sent once, totals match, repeat send is a no-op', async () => {
  const fake = fakeXero();
  const { call, ready, approveInvoice, close } = await boot(fake);
  assert.equal((await ready()).status, 200);
  const invoice = await approveInvoice(); // 30 min = R875 + VAT = R1,006.25
  const first = (await call('POST', '/api/xero/send')).body;
  assert.deepEqual(first.map((r) => r.status), ['sent']);
  assert.equal(fake.s.invoices[0].Total, 1006.25);
  assert.equal(fake.s.invoices[0].InvoiceNumber, invoice.number);
  assert.equal(fake.s.invoices[0].Contact.ContactID, 'xc-1');
  assert.deepEqual((await call('POST', '/api/xero/send')).body, []);
  assert.equal(fake.s.posts, 1);
  assert.equal(fake.s.contacts.length, 1);
  assert.equal((await call('GET', '/api/invoices')).body[0].xero_status, 'sent');
  close();
});

test('send: an invoice already in Xero (lost reply) is linked, not duplicated', async () => {
  const fake = fakeXero();
  const { call, ready, approveInvoice, close } = await boot(fake);
  await ready();
  const invoice = await approveInvoice();
  fake.s.invoices.push({ InvoiceNumber: invoice.number, InvoiceID: 'xi-old', Total: 1006.25, Status: 'AUTHORISED' });
  const [result] = (await call('POST', '/api/xero/send')).body;
  assert.equal(result.status, 'sent');
  assert.equal(fake.s.posts, 0);
  close();
});

test('send: a voided Xero number is flagged and never retried; a total mismatch is flagged', async () => {
  const fake = fakeXero();
  const { call, ready, approveInvoice, close } = await boot(fake);
  await ready();
  const invoice = await approveInvoice();
  fake.s.invoices.push({ InvoiceNumber: invoice.number, InvoiceID: 'xi-v', Total: 0, Status: 'VOIDED' });
  assert.equal((await call('POST', '/api/xero/send')).body[0].status, 'flagged');
  assert.deepEqual((await call('POST', '/api/xero/send')).body, []); // flagged: waits for a person

  const fake2 = fakeXero();
  fake2.s.skewTotal = 0.5;
  const b = await boot(fake2);
  await b.ready();
  await b.approveInvoice();
  const [r] = (await b.call('POST', '/api/xero/send')).body;
  assert.equal(r.status, 'flagged');
  assert.match(r.message, /Totals differ/);
  close(); b.close();
});

test('refresh tokens are single use: an expired access token is refreshed once and rotated, even with two sends at once', async () => {
  const fake = fakeXero();
  const { app, call, ready, approveInvoice, close } = await boot(fake);
  await ready();
  await approveInvoice();
  app.db.exec("UPDATE xero_connection SET access_expires_at = '2000-01-01T00:00:00.000Z'");
  const before = fake.s.refreshCalls;
  const [a, b] = await Promise.all([call('POST', '/api/xero/send'), call('POST', '/api/xero/send')]);
  assert.equal(a.status, 200);
  assert.equal(b.status, 200);
  assert.equal(fake.s.refreshCalls - before, 1);
  close();
});

test('a 401 triggers one refresh and a retry; 429 is retried', async () => {
  const fake = fakeXero();
  const { call, ready, approveInvoice, close } = await boot(fake);
  await ready();
  await approveInvoice();
  fake.s.fail401Once = true;
  fake.s.fail429Once = true;
  assert.equal((await call('POST', '/api/xero/send')).body[0].status, 'sent');
  assert.equal(fake.s.posts, 1);
  close();
});

test('a refused refresh token marks the connection as needing a reconnect', async () => {
  const fake = fakeXero();
  const { app, call, ready, approveInvoice, close } = await boot(fake);
  await ready();
  await approveInvoice();
  app.db.exec("UPDATE xero_connection SET access_expires_at = '2000-01-01T00:00:00.000Z'");
  fake.s.failRefresh = true;
  const [result] = (await call('POST', '/api/xero/send')).body;
  assert.equal(result.status, 'error');
  assert.match(result.message, /reconnect/i);
  assert.equal((await call('GET', '/api/xero/status')).body.status, 'needs_reconnect');
  close();
});

test('voiding an invoice that is already in Xero warns that it must be voided there', async () => {
  const fake = fakeXero();
  const { call, ready, approveInvoice, close } = await boot(fake);
  await ready();
  const invoice = await approveInvoice();
  await call('POST', '/api/xero/send');
  const res = await call('POST', `/api/invoices/${invoice.id}/void`, { reason: 'Wrong client' }, 'adm');
  assert.match(res.body.xero_warning, /void it there/);
  close();
});
