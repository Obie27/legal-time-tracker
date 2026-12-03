import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { billableMinutes, hourlyCents, pagesFromWords, priceLogs, bundleTierFor, totals } from '../src/pricing.js';
import { openDb, rollbackLatest, migrate, loadFees } from '../src/db.js';
import { createApp } from '../src/server.js';

// ---------- pricing: examples taken from the Schedule of Fees ----------
const fees = loadFees(openDb(':memory:')); // a fresh database holds the shipped schedule
test('rounding: each log rounds up to the next whole minute', () => {
  assert.equal(billableMinutes(1), 1);
  assert.equal(billableMinutes(60), 1);
  assert.equal(billableMinutes(61), 2);
});

test('hourly: R1,750/h priced exactly per minute, rounded to the cent', () => {
  assert.equal(hourlyCents(60, 175000), 175000);
  assert.equal(hourlyCents(15, 175000), 43750);
  assert.equal(hourlyCents(1, 175000), 2917);
});

test('pages: 450 words per page, nearest half page, minimum half', () => {
  assert.equal(pagesFromWords(450, 450), 1);
  assert.equal(pagesFromWords(700, 450), 1.5);
  assert.equal(pagesFromWords(20, 450), 0.5);
});

test('bundle tiers and VAT', () => {
  assert.equal(bundleTierFor(1, fees.tiers), null);
  assert.equal(bundleTierFor(2, fees.tiers).rate_cents, 180000);
  assert.equal(bundleTierFor(6, fees.tiers).rate_cents, 160000);
  assert.equal(bundleTierFor(12, fees.tiers).rate_cents, 150000);
  assert.deepEqual(totals(100000, 0.15), { subtotal_cents: 100000, vat_cents: 15000, total_cents: 115000 });
});

const mk = (o) => ({
  id: 'x', date: '2026-11-03', started_at: '2026-11-03T08:00:00.000Z', duration_seconds: 600, words: null,
  document_id: 'd1', rate_cents: 175000, matter_ref: 'M-1', contract: null, activity: 'short_drafting', ...o,
});

test('short drafting under 15 min total on a document bills per page; flagged without words', () => {
  const [line] = priceLogs([mk({ id: 'a', words: 900 }), mk({ id: 'b', duration_seconds: 120 })], fees);
  assert.equal(line.kind, 'per_page');
  assert.equal(line.qty, 2);
  assert.equal(line.amount_cents, 37000);
  assert.ok(priceLogs([mk({ id: 'c' })], fees)[0].flag);
});

test('short drafting reaching 15 min total goes hourly per log', () => {
  const lines = priceLogs([mk({ id: 'a', duration_seconds: 600 }), mk({ id: 'b', duration_seconds: 300 })], fees);
  assert.deepEqual(lines.map((l) => l.kind), ['hourly', 'hourly']);
});

test('fixed-fee contract time is covered until the hourly notice, then hourly', () => {
  const contract = { hourly_notice_at: '2026-11-10T00:00:00.000Z' };
  const early = priceLogs([mk({ activity: 'standard_contract', contract })], fees)[0];
  const late = priceLogs([mk({ activity: 'standard_contract', contract, started_at: '2026-11-11T08:00:00.000Z' })], fees)[0];
  assert.equal(early.kind, 'covered');
  assert.equal(early.amount_cents, 0);
  assert.equal(late.kind, 'hourly');
});

test('non-billable time is never priced', () => {
  assert.deepEqual(priceLogs([mk({ activity: 'non_billable' })], fees), []);
});

// ---------- migrations ----------
test('migration has a working rollback and can be re-applied', () => {
  const path = join(mkdtempSync(join(tmpdir(), 'ltt-')), 'm.db');
  const db = openDb(path);
  const tables = () => db.prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'clients'").all().length;
  assert.equal(tables(), 1);
  const feeTable = () => db.prepare("SELECT name FROM sqlite_master WHERE name = 'fee_tiers'").all().length;
  assert.equal(feeTable(), 1);
  rollbackLatest(db); // version 3 (fees) goes first
  assert.equal(feeTable(), 0);
  const xeroTable = () => db.prepare("SELECT name FROM sqlite_master WHERE name = 'xero_sync'").all().length;
  assert.equal(xeroTable(), 1);
  rollbackLatest(db); // version 2 (Xero) leaves the core tables alone
  assert.equal(xeroTable(), 0);
  assert.equal(tables(), 1);
  rollbackLatest(db);
  assert.equal(tables(), 0);
  migrate(db);
  assert.equal(tables(), 1);
  assert.equal(xeroTable(), 1);
  assert.equal(feeTable(), 1);
});

// ---------- API flows ----------
async function boot() {
  const dir = mkdtempSync(join(tmpdir(), 'ltt-'));
  const app = createApp({ dbPath: join(dir, 't.db'), docsDir: join(dir, 'docs') });
  await new Promise((r) => app.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${app.address().port}`;
  const db = app.db;
  db.exec(`
    INSERT INTO users (id, name, role) VALUES ('fe', 'Fee Earner', 'fee_earner'), ('fe2', 'Other Earner', 'fee_earner'),
      ('adm', 'Billing Admin', 'billing_admin'), ('ptn', 'Partner', 'partner');
    INSERT INTO clients (id, name) VALUES ('c1', 'Acme');
    INSERT INTO matters (id, client_id, ref, title) VALUES ('m1', 'c1', 'M-1', 'Acme general');
  `);
  const call = async (method, path, body, user = 'fe') => {
    const res = await fetch(base + path, {
      method, headers: { 'x-user-id': user, 'content-type': 'application/json' }, body: body ? JSON.stringify(body) : undefined,
    });
    const type = res.headers.get('content-type') || '';
    return { status: res.status, body: type.includes('json') ? await res.json() : await res.text() };
  };
  return { app, call, db, base, close: () => { app.closeAllConnections(); app.close(); } };
}

const manual = (call, extra = {}, user = 'fe') => call('POST', '/api/logs', {
  matter_id: 'm1', activity: 'consultation', started_at: '2026-01-15T08:00:00+02:00', minutes: 30, reason: 'Call not timed', ...extra,
}, user);

test('timer: one at a time, stop-at clamps, heartbeat', async () => {
  const { call, close } = await boot();
  assert.equal((await call('POST', '/api/timer/start', { matter_id: 'm1', activity: 'consultation' })).status, 200);
  const second = await call('POST', '/api/timer/start', { matter_id: 'm1', activity: 'research' });
  assert.equal(second.status, 409);
  assert.equal((await call('POST', '/api/timer/heartbeat')).body.running, true);
  // "stop at" earlier than the start is clamped to the start: zero seconds, never negative
  const stopped = await call('POST', '/api/timer/stop', { at: '2000-01-01T00:00:00Z', stop_reason: 'idle' });
  assert.equal(stopped.body.duration_seconds, 0);
  assert.equal((await call('GET', '/api/timer')).body.log, null);
  close();
});

test('standard_contract activity needs a contract on the same matter', async () => {
  const { call, close } = await boot();
  const res = await call('POST', '/api/timer/start', { matter_id: 'm1', activity: 'standard_contract' });
  assert.equal(res.status, 400);
  close();
});

test('edit needs a reason, writes an audit trail, and is limited to own logs', async () => {
  const { call, close } = await boot();
  const { body: log } = await manual(call);
  assert.equal((await call('PATCH', `/api/logs/${log.id}`, { note: 'x' })).status, 400); // no reason
  assert.equal((await call('PATCH', `/api/logs/${log.id}`, { note: 'x', reason: 'ok' }, 'fe2')).status, 403);
  const edited = await call('PATCH', `/api/logs/${log.id}`, { ended_at: '2026-01-15T08:45:00+02:00', reason: 'Call ran longer' });
  assert.equal(edited.body.duration_seconds, 45 * 60);
  const audit = (await call('GET', `/api/audit?entity=time_log&id=${log.id}`)).body;
  assert.deepEqual(audit.map((a) => a.action), ['manual_create', 'edit']);
  assert.equal(JSON.parse(audit[1].before_json).duration_seconds, 30 * 60);
  assert.equal(audit[1].reason, 'Call ran longer');
  close();
});

test('billing run: preview, approve, lock, void releases', async () => {
  const { call, close } = await boot();
  const { body: consult } = await manual(call); // 30 min = R875
  await manual(call, { activity: 'short_drafting', minutes: 10, words: 450, started_at: '2026-01-15T10:00:00+02:00' }); // 1 page = R185
  assert.equal((await call('GET', '/api/billing/preview?month=2026-01', null, 'fe')).status, 403);

  const [draft] = (await call('GET', '/api/billing/preview?month=2026-01', null, 'adm')).body;
  assert.equal(draft.subtotal_cents, 106000);
  assert.equal(draft.vat_cents, 15900);

  const approved = await call('POST', '/api/billing/approve', { month: '2026-01', client_id: 'c1' }, 'adm');
  assert.equal(approved.status, 200);
  assert.equal(approved.body.total_cents, 121900);
  assert.equal(approved.body.number, 'INV-00001');

  // locked once invoiced, and not billed twice
  assert.equal((await call('PATCH', `/api/logs/${consult.id}`, { note: 'y', reason: 'try' })).status, 409);
  assert.deepEqual((await call('GET', '/api/billing/preview?month=2026-01', null, 'adm')).body, []);

  const csv = await call('GET', `/api/invoices/${approved.body.id}/csv`, null, 'adm');
  assert.match(csv.body, /Consultation/);

  await call('POST', `/api/invoices/${approved.body.id}/void`, { reason: 'Wrong client' }, 'adm');
  assert.equal((await call('PATCH', `/api/logs/${consult.id}`, { note: 'y', reason: 'now editable' })).status, 200);
  assert.equal((await call('GET', '/api/billing/preview?month=2026-01', null, 'adm')).body[0].lines.length, 2);
  close();
});

test('billing run: missing word count blocks approval until overridden with a reason', async () => {
  const { call, close } = await boot();
  await manual(call, { activity: 'short_drafting', minutes: 5 });
  const approve = (overrides) => call('POST', '/api/billing/approve', { month: '2026-01', client_id: 'c1', overrides }, 'adm');
  assert.equal((await approve({})).status, 400);
  const [draft] = (await call('GET', '/api/billing/preview?month=2026-01', null, 'adm')).body;
  const key = draft.lines[0].key;
  assert.equal((await approve({ [key]: { amount_cents: 18500 } })).status, 400); // no reason
  const ok = await approve({ [key]: { amount_cents: 18500, reason: 'Counted 1 page by hand' } });
  assert.equal(ok.status, 200);
  assert.equal(ok.body.subtotal_cents, 18500);
  close();
});

test('bundle, covered contract and flat-fee contract lines in the billing preview', async () => {
  const { call, close } = await boot();
  const bundle = (await call('POST', '/api/bundles', { client_id: 'c1', contracts: 2 }, 'adm')).body;
  assert.equal(bundle.price_cents, 360000);
  const covered = (await call('POST', '/api/contracts', { matter_id: 'm1', title: 'NDA', bundle_id: bundle.id })).body;
  await call('POST', '/api/contracts', { matter_id: 'm1', title: 'Consulting agreement' });
  await manual(call, { activity: 'standard_contract', contract_id: covered.id, minutes: 20 });

  const month = new Date().toISOString().slice(0, 7);
  const preview = async () => (await call('GET', `/api/billing/preview?month=${month}`, null, 'adm')).body[0];
  const kinds = (await preview()).lines.map((l) => l.kind).sort();
  assert.deepEqual(kinds, ['bundle', 'covered', 'flat']); // time on the covered contract is not in this month's range, so no log line
  close();
});

test('uploads: only real PDFs; file comes back intact', async () => {
  const { base, call, close } = await boot();
  const up = (bytes) => fetch(`${base}/api/documents?matter_id=m1&title=Doc`, { method: 'POST', headers: { 'x-user-id': 'fe' }, body: bytes });
  assert.equal((await up(Buffer.from('<html>nope</html>'))).status, 400);
  const ok = await up(Buffer.from('%PDF-1.4 test'));
  assert.equal(ok.status, 200);
  const { id } = await ok.json();
  const back = await fetch(`${base}/api/documents/${id}/file`, { headers: { 'x-user-id': 'fe' } });
  assert.equal(await back.text(), '%PDF-1.4 test');
  assert.equal((await call('GET', `/api/documents/${id}/file`, null, 'nobody')).status, 401);
  close();
});

test('zero-second logs (e.g. idle stop at the start) never reach the billing preview', async () => {
  const { call, close } = await boot();
  await call('POST', '/api/timer/start', { matter_id: 'm1', activity: 'consultation' });
  await call('POST', '/api/timer/stop', { at: '2000-01-01T00:00:00Z' });
  const month = new Date().toISOString().slice(0, 7);
  assert.deepEqual((await call('GET', `/api/billing/preview?month=${month}`, null, 'adm')).body, []);
  close();
});

test('rounding setting: up, nearest and down per log, minimum one minute', () => {
  assert.equal(billableMinutes(100, 'up'), 2);
  assert.equal(billableMinutes(100, 'nearest'), 2);
  assert.equal(billableMinutes(80, 'nearest'), 1);
  assert.equal(billableMinutes(119, 'down'), 1);
  assert.equal(billableMinutes(10, 'down'), 1);
  assert.equal(billableMinutes(0, 'up'), 0);
});

// ---------- fees settings ----------
const validFees = async (call) => {
  const { body } = await call('GET', '/api/fees', null, 'ptn');
  const f = body.fees;
  return {
    reason: 'Annual fee review',
    settings: { default_hourly_cents: f.default_hourly_cents, per_page_cents: f.per_page_cents, flat_fee_cents: f.flat_fee_cents, words_per_page: f.words_per_page,
      short_limit_minutes: f.short_limit_minutes, max_revision_rounds: f.max_revision_rounds, vat_rate: f.vat_rate, rounding: f.rounding },
    activities: Object.entries(f.activities).map(([key, a]) => ({ key, ...a })),
    tiers: f.tiers,
  };
};

test('fees: default schedule is seeded and anyone can read it; only a partner can change it', async () => {
  const { call, close } = await boot();
  const read = await call('GET', '/api/fees', null, 'fe');
  assert.equal(read.body.fees.per_page_cents, 18500);
  assert.equal(read.body.fees.activities.consultation.basis, 'hourly');
  const form = await validFees(call);
  assert.equal((await call('PUT', '/api/fees', form, 'adm')).status, 403);
  assert.equal((await call('PUT', '/api/fees', form, 'ptn')).status, 200);
  close();
});

test('fees: changes need a reason, are validated, and are audited with before and after', async () => {
  const { call, close } = await boot();
  const form = await validFees(call);
  assert.equal((await call('PUT', '/api/fees', { ...form, reason: '' }, 'ptn')).status, 400);
  assert.equal((await call('PUT', '/api/fees', { ...form, settings: { ...form.settings, vat_rate: 2 } }, 'ptn')).status, 400);
  assert.equal((await call('PUT', '/api/fees', { ...form, settings: { ...form.settings, rounding: 'sideways' } }, 'ptn')).status, 400);
  assert.equal((await call('PUT', '/api/fees', { ...form, tiers: [{ ...form.tiers[0], contracts: 1 }] }, 'ptn')).status, 400);
  assert.equal((await call('PUT', '/api/fees', { ...form, activities: form.activities.map((a) => ({ ...a, active: a.basis === 'non_billable' })) }, 'ptn')).status, 400);
  assert.equal((await call('GET', '/api/fees', null, 'ptn')).body.fees.per_page_cents, 18500); // nothing half-saved

  const ok = await call('PUT', '/api/fees', { ...form, settings: { ...form.settings, per_page_cents: 20000 } }, 'ptn');
  assert.equal(ok.status, 200);
  const { history } = (await call('GET', '/api/fees', null, 'ptn')).body;
  assert.equal(history[0].reason, 'Annual fee review');
  assert.equal(JSON.parse(history[0].before_json).per_page_cents, 18500);
  assert.equal(JSON.parse(history[0].after_json).per_page_cents, 20000);
  close();
});

test('fees: a new per-page rate prices the next billing run; an approved invoice keeps its own amounts and VAT rate', async () => {
  const { call, close } = await boot();
  const logShort = () => manual(call, { activity: 'short_drafting', minutes: 5, words: 450 });
  await logShort();
  const first = await call('POST', '/api/billing/approve', { month: '2026-01', client_id: 'c1' }, 'adm');
  assert.equal(first.body.subtotal_cents, 18500);

  const form = await validFees(call);
  await call('PUT', '/api/fees', { ...form, settings: { ...form.settings, per_page_cents: 25000, vat_rate: 0.1 } }, 'ptn');
  await manual(call, { activity: 'short_drafting', minutes: 5, words: 450, started_at: '2026-01-16T08:00:00+02:00' });
  const second = await call('POST', '/api/billing/approve', { month: '2026-01', client_id: 'c1' }, 'adm');
  assert.equal(second.body.subtotal_cents, 25000);
  assert.equal(second.body.vat_cents, 2500);

  const old = (await call('GET', `/api/invoices/${first.body.id}`, null, 'adm')).body;
  assert.equal(old.subtotal_cents, 18500);
  assert.equal(old.vat_rate, 0.15);
  close();
});

test('fees: a new activity can be added; a deactivated one cannot be started but old logs still price', async () => {
  const { call, close } = await boot();
  const form = await validFees(call);
  const added = await call('PUT', '/api/fees', { ...form, activities: [...form.activities, { label: 'Court appearance', basis: 'hourly', active: true }] }, 'ptn');
  assert.equal(added.status, 200);
  assert.equal(added.body.activities.court_appearance.basis, 'hourly');
  const ok = await manual(call, { activity: 'court_appearance' });
  assert.equal(ok.status, 200);

  const retire = (await validFees(call));
  retire.activities = retire.activities.map((a) => (a.key === 'court_appearance' ? { ...a, active: false } : a));
  await call('PUT', '/api/fees', retire, 'ptn');
  assert.equal((await manual(call, { activity: 'court_appearance', started_at: '2026-01-16T08:00:00+02:00' })).status, 400);
  const [draft] = (await call('GET', '/api/billing/preview?month=2026-01', null, 'adm')).body;
  assert.equal(draft.subtotal_cents, 87500); // the earlier court log still bills
  close();
});

test('fees: a partner can set one fee-earner\'s hourly rate, and billing uses it', async () => {
  const { call, close } = await boot();
  assert.equal((await call('PUT', '/api/users/fe/rate', { rate_cents: 250000, reason: 'Promoted' }, 'adm')).status, 403);
  assert.equal((await call('PUT', '/api/users/fe/rate', { rate_cents: 250000, reason: 'Promoted' }, 'ptn')).status, 200);
  await manual(call, { minutes: 60 });
  const [draft] = (await call('GET', '/api/billing/preview?month=2026-01', null, 'adm')).body;
  assert.equal(draft.subtotal_cents, 250000);
  close();
});
