import http from 'node:http';
import { randomUUID } from 'node:crypto';
import { readFileSync, existsSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, extname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { openDb, loadFees } from './db.js';
import { createXero, XeroError, CONSENT_VERSION } from './xero.js';
import { BASES, bundleTierFor, priceLogs, totals } from './pricing.js';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const MAX_UPLOAD_BYTES = 20 * 1024 * 1024;
const MAX_LOG_SECONDS = 16 * 3600; // sanity cap on a single log
const OFFICE_ROLES = ['partner', 'billing_admin'];

class HttpError extends Error {
  constructor(status, message, extra = {}) {
    super(message);
    this.status = status;
    this.extra = extra;
  }
}
const fail = (status, message, extra) => { throw new HttpError(status, message, extra); };

// SAST has no daylight saving, so a fixed +02:00 offset is exact.
const sastDate = (iso) => new Date(Date.parse(iso) + 2 * 3600e3).toISOString().slice(0, 10);
function monthRange(month) {
  if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(month || '')) fail(400, 'month must be YYYY-MM');
  const [y, m] = month.split('-').map(Number);
  const from = new Date(Date.UTC(y, m - 1, 1) - 2 * 3600e3);
  const to = new Date(Date.UTC(y, m, 1) - 2 * 3600e3);
  return { from: from.toISOString(), to: to.toISOString(), nextMonthFirstDay: sastDate(to.toISOString()) };
}
function toIso(value, label) {
  const ms = Date.parse(value);
  if (!value || Number.isNaN(ms)) fail(400, `${label} is not a valid date/time`);
  return new Date(ms).toISOString();
}
const needText = (value, label, min = 3) => {
  if (typeof value !== 'string' || value.trim().length < min) fail(400, `${label} is required (at least ${min} characters)`);
  return value.trim();
};

export function createApp({
  dbPath = join(ROOT, 'data', 'tracker.db'), docsDir = join(ROOT, 'data', 'docs'),
  xeroConfig = {
    clientId: process.env.XERO_CLIENT_ID, clientSecret: process.env.XERO_CLIENT_SECRET,
    redirectUri: process.env.XERO_REDIRECT_URI, tokenKey: process.env.XERO_TOKEN_KEY,
  },
  xeroHttp, xeroSleep, // tests pass a fake Xero and a no-wait sleep here
} = {}) {
  mkdirSync(docsDir, { recursive: true });
  const db = openDb(dbPath);

  const nowIso = () => new Date().toISOString();
  const audit = (userId, entity, entityId, action, before, after, reason = null) =>
    db.prepare('INSERT INTO audit_log (at, user_id, entity, entity_id, action, before_json, after_json, reason) VALUES (?,?,?,?,?,?,?,?)')
      .run(nowIso(), userId, entity, entityId, action, before ? JSON.stringify(before) : null, after ? JSON.stringify(after) : null, reason);
  const need = (user, ...roles) => { if (!roles.includes(user.role)) fail(403, 'Your role cannot do this'); };
  const tx = (fn) => {
    db.exec('BEGIN');
    try { const result = fn(); db.exec('COMMIT'); return result; } catch (err) { db.exec('ROLLBACK'); throw err; }
  };

  const xero = createXero({ db, config: xeroConfig, audit, http: xeroHttp, sleep: xeroSleep });

  // ---------- shared lookups ----------
  const getLog = (id) => db.prepare('SELECT * FROM time_logs WHERE id = ?').get(id) || fail(404, 'Time log not found');
  const runningLog = (userId) => db.prepare('SELECT * FROM time_logs WHERE user_id = ? AND ended_at IS NULL AND voided_at IS NULL').get(userId);

  /** Checks matter/document/contract links for a log and returns the cleaned values. */
  function checkLinks({ matter_id, document_id, contract_id, activity }, { keepActivity } = {}) {
    const act = loadFees(db).activities[activity];
    if (!act || (!act.active && activity !== keepActivity)) fail(400, 'Unknown or inactive activity');
    const matter = db.prepare('SELECT id FROM matters WHERE id = ?').get(matter_id);
    if (!matter) fail(400, 'Matter not found');
    if (document_id) {
      const doc = db.prepare('SELECT matter_id FROM documents WHERE id = ?').get(document_id);
      if (!doc || doc.matter_id !== matter_id) fail(400, 'Document does not belong to that matter');
    }
    if (act.basis === 'flat') {
      const contract = contract_id && db.prepare('SELECT matter_id FROM contracts WHERE id = ?').get(contract_id);
      if (!contract || contract.matter_id !== matter_id) fail(400, 'Choose the standard contract this time belongs to');
    }
    return { document_id: document_id || null, contract_id: act.basis === 'flat' ? contract_id : null };
  }

  const cleanWords = (words) => {
    if (words === undefined || words === null || words === '') return null;
    if (!Number.isInteger(words) || words < 0 || words > 1e6) fail(400, 'Word count must be a whole number');
    return words;
  };

  // ---------- routes ----------
  const routes = [];
  // public: no user needed. raw: body is the uploaded file bytes instead of JSON.
  const route = (method, path, handler, { public: isPublic = false, raw = false } = {}) => {
    const pattern = new RegExp('^' + path.replace(/:(\w+)/g, '(?<$1>[^/]+)') + '$');
    routes.push({ method, pattern, handler, isPublic, raw });
  };

  route('GET', '/api/users', () => db.prepare('SELECT id, name, role FROM users ORDER BY name').all(), { public: true });

  route('GET', '/api/setup', () => {
    const bundles = db.prepare(`
      SELECT b.*, c.name AS client_name,
        (SELECT COUNT(*) FROM contracts k WHERE k.bundle_id = b.id) AS used
      FROM bundles b JOIN clients c ON c.id = b.client_id ORDER BY b.purchased_at DESC`).all();
    const now = nowIso();
    for (const b of bundles) { b.remaining = b.contracts_total - b.used; b.expired = b.expires_at < now; }
    const fees = loadFees(db);
    return {
      activities: fees.activities,
      tiers: fees.tiers,
      max_revision_rounds: fees.max_revision_rounds,
      flat_fee_cents: fees.flat_fee_cents,
      clients: db.prepare('SELECT * FROM clients ORDER BY name').all(),
      matters: db.prepare('SELECT m.*, c.name AS client_name FROM matters m JOIN clients c ON c.id = m.client_id ORDER BY m.ref').all(),
      documents: db.prepare('SELECT id, matter_id, title, size_bytes, uploaded_at FROM documents ORDER BY uploaded_at DESC').all(),
      contracts: db.prepare('SELECT k.*, m.ref AS matter_ref FROM contracts k JOIN matters m ON m.id = k.matter_id ORDER BY k.created_at DESC').all(),
      bundles,
      disbursements: db.prepare('SELECT d.*, m.ref AS matter_ref FROM disbursements d JOIN matters m ON m.id = d.matter_id ORDER BY d.date DESC').all(),
    };
  });

  route('POST', '/api/clients', ({ user, body }) => {
    need(user, ...OFFICE_ROLES);
    const client = { id: randomUUID(), name: needText(body.name, 'Name', 2), email: body.email || null, vat_number: body.vat_number || null };
    db.prepare('INSERT INTO clients (id, name, email, vat_number) VALUES (?,?,?,?)').run(client.id, client.name, client.email, client.vat_number);
    audit(user.id, 'client', client.id, 'create', null, client);
    return client;
  });

  route('POST', '/api/matters', ({ user, body }) => {
    need(user, ...OFFICE_ROLES);
    if (!db.prepare('SELECT id FROM clients WHERE id = ?').get(body.client_id)) fail(400, 'Client not found');
    const matter = { id: randomUUID(), client_id: body.client_id, ref: needText(body.ref, 'Reference', 2), title: needText(body.title, 'Title', 2) };
    if (db.prepare('SELECT id FROM matters WHERE ref = ?').get(matter.ref)) fail(409, 'That matter reference already exists');
    db.prepare('INSERT INTO matters (id, client_id, ref, title) VALUES (?,?,?,?)').run(matter.id, matter.client_id, matter.ref, matter.title);
    audit(user.id, 'matter', matter.id, 'create', null, matter);
    return matter;
  });

  // ---------- documents (Fork A source: our own viewer) ----------
  route('POST', '/api/documents', ({ user, query, rawBody }) => {
    if (!db.prepare('SELECT id FROM matters WHERE id = ?').get(query.matter_id)) fail(400, 'Matter not found');
    const title = needText(query.title, 'Title', 1);
    if (rawBody.length === 0) fail(400, 'Empty file');
    if (rawBody.subarray(0, 5).toString('latin1') !== '%PDF-') fail(400, 'Only PDF files are accepted');
    const id = randomUUID();
    writeFileSync(join(docsDir, `${id}.pdf`), rawBody); // stored under a generated name, never the client's filename
    db.prepare('INSERT INTO documents (id, matter_id, title, stored_name, size_bytes, uploaded_by, uploaded_at) VALUES (?,?,?,?,?,?,?)')
      .run(id, query.matter_id, title, `${id}.pdf`, rawBody.length, user.id, nowIso());
    audit(user.id, 'document', id, 'upload', null, { matter_id: query.matter_id, title, size_bytes: rawBody.length });
    return { id, title };
  }, { raw: true });

  route('GET', '/api/documents/:id/file', ({ params }) => {
    const doc = db.prepare('SELECT stored_name FROM documents WHERE id = ?').get(params.id) || fail(404, 'Document not found');
    return { raw: readFileSync(join(docsDir, doc.stored_name)), type: 'application/pdf' };
  });

  // ---------- contracts, bundles, disbursements ----------
  route('POST', '/api/bundles', ({ user, body }) => {
    need(user, ...OFFICE_ROLES);
    const tier = bundleTierFor(body.contracts, loadFees(db).tiers);
    if (!Number.isInteger(body.contracts) || !tier) fail(400, 'A bundle needs at least 2 contracts');
    if (!db.prepare('SELECT id FROM clients WHERE id = ?').get(body.client_id)) fail(400, 'Client not found');
    const now = new Date();
    const expires = new Date(now);
    expires.setUTCMonth(expires.getUTCMonth() + tier.months);
    const bundle = {
      id: randomUUID(), client_id: body.client_id, contracts_total: body.contracts,
      price_cents: body.contracts * tier.rate_cents, purchased_at: now.toISOString(), expires_at: expires.toISOString(),
    };
    db.prepare('INSERT INTO bundles (id, client_id, contracts_total, price_cents, purchased_at, expires_at) VALUES (?,?,?,?,?,?)')
      .run(bundle.id, bundle.client_id, bundle.contracts_total, bundle.price_cents, bundle.purchased_at, bundle.expires_at);
    audit(user.id, 'bundle', bundle.id, 'create', null, { ...bundle, tier: tier.name });
    return bundle;
  });

  route('POST', '/api/contracts', ({ user, body }) => {
    const matter = db.prepare('SELECT id, client_id FROM matters WHERE id = ?').get(body.matter_id) || fail(400, 'Matter not found');
    if (body.bundle_id) {
      const bundle = db.prepare('SELECT * FROM bundles WHERE id = ?').get(body.bundle_id) || fail(400, 'Bundle not found');
      const used = db.prepare('SELECT COUNT(*) AS n FROM contracts WHERE bundle_id = ?').get(bundle.id).n;
      if (bundle.client_id !== matter.client_id) fail(400, 'That bundle belongs to a different client');
      if (bundle.expires_at < nowIso()) fail(400, 'That bundle has expired');
      if (used >= bundle.contracts_total) fail(400, 'That bundle has no credits left');
    }
    const contract = {
      id: randomUUID(), matter_id: body.matter_id, title: needText(body.title, 'Title', 2),
      fee_cents: loadFees(db).flat_fee_cents, bundle_id: body.bundle_id || null, created_at: nowIso(),
    };
    db.prepare('INSERT INTO contracts (id, matter_id, title, fee_cents, bundle_id, created_at) VALUES (?,?,?,?,?,?)')
      .run(contract.id, contract.matter_id, contract.title, contract.fee_cents, contract.bundle_id, contract.created_at);
    audit(user.id, 'contract', contract.id, 'create', null, contract);
    return contract;
  });

  route('POST', '/api/contracts/:id/revision', ({ user, params }) => {
    const contract = db.prepare('SELECT * FROM contracts WHERE id = ?').get(params.id) || fail(404, 'Contract not found');
    const rounds = contract.revision_rounds + 1;
    db.prepare('UPDATE contracts SET revision_rounds = ? WHERE id = ?').run(rounds, contract.id);
    audit(user.id, 'contract', contract.id, 'revision', { revision_rounds: contract.revision_rounds }, { revision_rounds: rounds });
    return { revision_rounds: rounds, over_limit: rounds > loadFees(db).max_revision_rounds };
  });

  // Records the written notice that further work on this contract is billed hourly (schedule: Scope Transition Rule).
  route('POST', '/api/contracts/:id/hourly-notice', ({ user, params, body }) => {
    const contract = db.prepare('SELECT * FROM contracts WHERE id = ?').get(params.id) || fail(404, 'Contract not found');
    if (contract.hourly_notice_at) fail(409, 'Notice already recorded');
    const reason = needText(body.reason, 'Reason (e.g. third-party negotiation, third revision round)');
    const at = nowIso();
    db.prepare('UPDATE contracts SET hourly_notice_at = ?, hourly_notice_by = ? WHERE id = ?').run(at, user.id, contract.id);
    audit(user.id, 'contract', contract.id, 'hourly_notice', null, { hourly_notice_at: at }, reason);
    return { hourly_notice_at: at };
  });

  route('POST', '/api/disbursements', ({ user, body }) => {
    if (!db.prepare('SELECT id FROM matters WHERE id = ?').get(body.matter_id)) fail(400, 'Matter not found');
    if (!/^\d{4}-\d{2}-\d{2}$/.test(body.date || '')) fail(400, 'date must be YYYY-MM-DD');
    if (!Number.isInteger(body.amount_cents) || body.amount_cents <= 0) fail(400, 'Amount must be above zero');
    const row = {
      id: randomUUID(), matter_id: body.matter_id, date: body.date, description: needText(body.description, 'Description', 2),
      amount_cents: body.amount_cents, client_approved_at: body.client_approved ? nowIso() : null,
    };
    db.prepare('INSERT INTO disbursements (id, matter_id, date, description, amount_cents, client_approved_at) VALUES (?,?,?,?,?,?)')
      .run(row.id, row.matter_id, row.date, row.description, row.amount_cents, row.client_approved_at);
    audit(user.id, 'disbursement', row.id, 'create', null, row);
    return row;
  });

  route('POST', '/api/disbursements/:id/approve', ({ user, params }) => {
    const row = db.prepare('SELECT * FROM disbursements WHERE id = ?').get(params.id) || fail(404, 'Disbursement not found');
    db.prepare('UPDATE disbursements SET client_approved_at = ? WHERE id = ?').run(nowIso(), row.id);
    audit(user.id, 'disbursement', row.id, 'client_approved', null, null);
    return { ok: true };
  });

  // ---------- timer ----------
  route('GET', '/api/timer', ({ user }) => ({ log: runningLog(user.id) || null, now: nowIso() }));

  route('POST', '/api/timer/start', ({ user, body }) => {
    const running = runningLog(user.id);
    if (running) fail(409, 'A timer is already running', { running });
    const links = checkLinks(body);
    const now = nowIso();
    const log = {
      id: randomUUID(), user_id: user.id, matter_id: body.matter_id, ...links, activity: body.activity,
      started_at: now, last_seen_at: now, source: 'timer',
    };
    db.prepare(`INSERT INTO time_logs (id, user_id, matter_id, document_id, contract_id, activity, started_at, last_seen_at, source)
                VALUES (?,?,?,?,?,?,?,?,?)`)
      .run(log.id, log.user_id, log.matter_id, log.document_id, log.contract_id, log.activity, log.started_at, log.last_seen_at, 'timer');
    audit(user.id, 'time_log', log.id, 'start', null, log);
    return { log, now };
  });

  route('POST', '/api/timer/heartbeat', ({ user }) => {
    const log = runningLog(user.id);
    if (log) db.prepare('UPDATE time_logs SET last_seen_at = ? WHERE id = ?').run(nowIso(), log.id);
    return { running: Boolean(log), now: nowIso() };
  });

  // body.at (optional) stops the timer at an earlier moment: used for idle time and for recovery after a closed browser.
  route('POST', '/api/timer/stop', ({ user, body }) => {
    const log = runningLog(user.id) || fail(404, 'No timer is running');
    const startMs = Date.parse(log.started_at);
    let endMs = Date.now();
    if (body.at) endMs = Math.min(Math.max(Date.parse(toIso(body.at, 'at')), startMs), endMs);
    const duration = Math.floor((endMs - startMs) / 1000);
    const words = cleanWords(body.words);
    const ended = new Date(endMs).toISOString();
    db.prepare('UPDATE time_logs SET ended_at = ?, duration_seconds = ?, words = ?, note = ? WHERE id = ?')
      .run(ended, duration, words, body.note ? String(body.note).slice(0, 500) : null, log.id);
    audit(user.id, 'time_log', log.id, 'stop', null, { ended_at: ended, duration_seconds: duration, words }, body.stop_reason || null);
    return getLog(log.id);
  });

  // ---------- time logs ----------
  route('GET', '/api/logs', ({ user, query }) => {
    const { from, to } = monthRange(query.month);
    const mineOnly = user.role === 'fee_earner' || query.mine === '1';
    const rows = db.prepare(`
      SELECT l.*, m.ref AS matter_ref, m.title AS matter_title, c.name AS client_name, d.title AS document_title,
             u.name AS user_name, i.number AS invoice_number,
             (SELECT COUNT(*) FROM audit_log a WHERE a.entity = 'time_log' AND a.entity_id = l.id AND a.action IN ('edit','void')) AS edits
      FROM time_logs l
      JOIN matters m ON m.id = l.matter_id JOIN clients c ON c.id = m.client_id JOIN users u ON u.id = l.user_id
      LEFT JOIN documents d ON d.id = l.document_id LEFT JOIN invoices i ON i.id = l.invoice_id
      WHERE l.started_at >= ? AND l.started_at < ? AND (? = 0 OR l.user_id = ?)
      ORDER BY l.started_at DESC`).all(from, to, mineOnly ? 1 : 0, user.id);
    return rows;
  });

  route('POST', '/api/logs', ({ user, body }) => { // manual entry
    const links = checkLinks(body);
    const started = toIso(body.started_at, 'Start');
    const minutes = body.minutes;
    if (!Number.isInteger(minutes) || minutes < 1 || minutes * 60 > MAX_LOG_SECONDS) fail(400, 'Minutes must be a whole number between 1 and 960');
    const endMs = Date.parse(started) + minutes * 60e3;
    if (endMs > Date.now() + 60e3) fail(400, 'Manual time cannot end in the future');
    const reason = needText(body.reason, 'Reason for manual entry');
    const log = {
      id: randomUUID(), user_id: user.id, matter_id: body.matter_id, ...links, activity: body.activity,
      started_at: started, ended_at: new Date(endMs).toISOString(), duration_seconds: minutes * 60,
      words: cleanWords(body.words), note: body.note ? String(body.note).slice(0, 500) : null,
    };
    db.prepare(`INSERT INTO time_logs (id, user_id, matter_id, document_id, contract_id, activity, started_at, ended_at,
                  duration_seconds, words, source, note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)`)
      .run(log.id, log.user_id, log.matter_id, log.document_id, log.contract_id, log.activity, log.started_at, log.ended_at,
        log.duration_seconds, log.words, 'manual', log.note);
    audit(user.id, 'time_log', log.id, 'manual_create', null, log, reason);
    return log;
  });

  route('PATCH', '/api/logs/:id', ({ user, params, body }) => {
    const log = getLog(params.id);
    if (log.user_id !== user.id) need(user, ...OFFICE_ROLES);
    if (log.invoice_id) fail(409, 'This time is on an approved invoice. Void the invoice to change it.');
    if (log.voided_at) fail(409, 'This time log is voided');
    if (!log.ended_at) fail(409, 'Stop the timer before editing');
    const reason = needText(body.reason, 'Reason for the change');

    const next = { ...log };
    for (const field of ['matter_id', 'document_id', 'contract_id', 'activity', 'note']) {
      if (field in body) next[field] = body[field] || null;
    }
    if ('words' in body) next.words = cleanWords(body.words);
    if (body.started_at) next.started_at = toIso(body.started_at, 'Start');
    if (body.ended_at) next.ended_at = toIso(body.ended_at, 'End');
    if (next.matter_id !== log.matter_id && !('document_id' in body)) next.document_id = null;
    Object.assign(next, checkLinks(next, { keepActivity: log.activity }));

    const seconds = Math.floor((Date.parse(next.ended_at) - Date.parse(next.started_at)) / 1000);
    if (seconds < 0) fail(400, 'End must be after start');
    if (seconds > MAX_LOG_SECONDS) fail(400, 'A single log cannot exceed 16 hours');
    if (Date.parse(next.ended_at) > Date.now() + 60e3) fail(400, 'End cannot be in the future');
    next.duration_seconds = seconds;

    db.prepare(`UPDATE time_logs SET matter_id=?, document_id=?, contract_id=?, activity=?, started_at=?, ended_at=?,
                duration_seconds=?, words=?, note=? WHERE id=?`)
      .run(next.matter_id, next.document_id, next.contract_id, next.activity, next.started_at, next.ended_at,
        next.duration_seconds, next.words, next.note, log.id);
    audit(user.id, 'time_log', log.id, 'edit', log, next, reason);
    return getLog(log.id);
  });

  route('POST', '/api/logs/:id/void', ({ user, params, body }) => {
    const log = getLog(params.id);
    if (log.user_id !== user.id) need(user, ...OFFICE_ROLES);
    if (log.invoice_id) fail(409, 'This time is on an approved invoice. Void the invoice first.');
    if (log.voided_at) fail(409, 'Already voided');
    const reason = needText(body.reason, 'Reason');
    db.prepare('UPDATE time_logs SET voided_at = ?, voided_reason = ? WHERE id = ?').run(nowIso(), reason, log.id);
    audit(user.id, 'time_log', log.id, 'void', log, null, reason);
    return { ok: true };
  });

  route('GET', '/api/audit', ({ query }) =>
    db.prepare(`SELECT a.at, u.name AS user_name, a.action, a.before_json, a.after_json, a.reason
                FROM audit_log a JOIN users u ON u.id = a.user_id WHERE a.entity = ? AND a.entity_id = ? ORDER BY a.id`)
      .all(String(query.entity), String(query.id)));

  // ---------- billing run ----------
  /** Draft invoices for a month: pure read, nothing is saved. One entry per client with something to bill. */
  function buildPreview(month) {
    const fees = loadFees(db);
    const { from, to, nextMonthFirstDay } = monthRange(month);
    const byClient = new Map();
    const entry = (clientId, clientName) => {
      if (!byClient.has(clientId)) byClient.set(clientId, { client_id: clientId, client_name: clientName, lines: [], warnings: [] });
      return byClient.get(clientId);
    };

    const logs = db.prepare(`
      SELECT l.id, l.activity, l.started_at, l.duration_seconds, l.words, l.document_id, u.rate_cents, m.ref AS matter_ref,
             c.id AS client_id, c.name AS client_name, k.hourly_notice_at, k.bundle_id
      FROM time_logs l
      JOIN users u ON u.id = l.user_id JOIN matters m ON m.id = l.matter_id JOIN clients c ON c.id = m.client_id
      LEFT JOIN contracts k ON k.id = l.contract_id
      WHERE l.ended_at IS NOT NULL AND l.voided_at IS NULL AND l.invoice_id IS NULL
        AND l.started_at >= ? AND l.started_at < ? AND l.duration_seconds > 0
      ORDER BY l.started_at`).all(from, to);
    const logsByClient = new Map();
    for (const l of logs) {
      l.date = sastDate(l.started_at);
      l.contract = l.hourly_notice_at || l.bundle_id ? { hourly_notice_at: l.hourly_notice_at, bundle_id: l.bundle_id } : null;
      if (fees.activities[l.activity]?.basis === 'flat' && !l.contract) l.contract = {};
      if (!logsByClient.has(l.client_id)) logsByClient.set(l.client_id, []);
      logsByClient.get(l.client_id).push(l);
      entry(l.client_id, l.client_name);
    }
    for (const [clientId, clientLogs] of logsByClient) byClient.get(clientId).lines.push(...priceLogs(clientLogs, fees));

    const contracts = db.prepare(`
      SELECT k.id, k.fee_cents, k.bundle_id, k.created_at, m.ref AS matter_ref, c.id AS client_id, c.name AS client_name
      FROM contracts k JOIN matters m ON m.id = k.matter_id JOIN clients c ON c.id = m.client_id
      WHERE k.invoice_id IS NULL AND k.created_at < ?`).all(to);
    for (const k of contracts) {
      const covered = Boolean(k.bundle_id);
      entry(k.client_id, k.client_name).lines.push({
        key: `contract:${k.id}`, kind: covered ? 'covered' : 'flat', log_ids: [], date: sastDate(k.created_at),
        description: `Standard contract (fixed fee) — ${k.matter_ref}${covered ? ' (covered by bundle credit)' : ''}`,
        minutes: null, qty: 1, unit_cents: covered ? null : k.fee_cents, amount_cents: covered ? 0 : k.fee_cents,
      });
    }

    const bundles = db.prepare(`
      SELECT b.id, b.contracts_total, b.price_cents, b.purchased_at, b.expires_at, c.id AS client_id, c.name AS client_name
      FROM bundles b JOIN clients c ON c.id = b.client_id WHERE b.invoice_id IS NULL AND b.purchased_at < ?`).all(to);
    for (const b of bundles) {
      entry(b.client_id, b.client_name).lines.push({
        key: `bundle:${b.id}`, kind: 'bundle', log_ids: [], date: sastDate(b.purchased_at),
        description: `Contract bundle: ${b.contracts_total} standard contracts, valid to ${sastDate(b.expires_at)}`,
        minutes: null, qty: 1, unit_cents: b.price_cents, amount_cents: b.price_cents,
      });
    }

    const disbursements = db.prepare(`
      SELECT d.id, d.date, d.description, d.amount_cents, d.client_approved_at, m.ref AS matter_ref, c.id AS client_id, c.name AS client_name
      FROM disbursements d JOIN matters m ON m.id = d.matter_id JOIN clients c ON c.id = m.client_id
      WHERE d.invoice_id IS NULL AND d.date < ?`).all(nextMonthFirstDay);
    for (const d of disbursements) {
      const e = entry(d.client_id, d.client_name);
      if (!d.client_approved_at) { e.warnings.push(`Disbursement "${d.description}" is awaiting client approval and was left out`); continue; }
      e.lines.push({
        key: `disb:${d.id}`, kind: 'disbursement', log_ids: [], date: d.date,
        description: `Disbursement: ${d.description} — ${d.matter_ref}`, minutes: null, qty: 1, unit_cents: d.amount_cents, amount_cents: d.amount_cents,
      });
    }

    const running = db.prepare(`
      SELECT c.id AS client_id, c.name AS client_name, COUNT(*) AS n FROM time_logs l
      JOIN matters m ON m.id = l.matter_id JOIN clients c ON c.id = m.client_id
      WHERE l.ended_at IS NULL AND l.voided_at IS NULL AND l.started_at < ? GROUP BY c.id`).all(to);
    for (const r of running) entry(r.client_id, r.client_name).warnings.push(`${r.n} timer(s) still running: stop them before billing`);

    const result = [];
    for (const e of byClient.values()) {
      e.lines.sort((a, b) => a.date.localeCompare(b.date) || a.key.localeCompare(b.key));
      e.vat_rate = fees.vat_rate;
      Object.assign(e, totals(e.lines.reduce((sum, l) => sum + l.amount_cents, 0), fees.vat_rate));
      if (e.lines.length || e.warnings.length) result.push(e);
    }
    return result.sort((a, b) => a.client_name.localeCompare(b.client_name));
  }

  route('GET', '/api/billing/preview', ({ user, query }) => {
    need(user, ...OFFICE_ROLES);
    return buildPreview(query.month);
  });

  route('POST', '/api/billing/approve', ({ user, body }) => {
    need(user, ...OFFICE_ROLES);
    const draft = buildPreview(body.month).find((e) => e.client_id === body.client_id) || fail(404, 'Nothing to bill for that client');
    if (draft.warnings.some((w) => w.includes('timer(s) still running'))) fail(409, 'Stop running timers before approving');
    const overrides = body.overrides || {};

    // The server recomputes everything; the screen can only exclude a line or set its amount, always with a reason.
    const lines = draft.lines.map((line) => {
      const o = overrides[line.key];
      if (!o) {
        if (line.flag) fail(400, `Line needs attention: ${line.description}. ${line.flag}`);
        return { ...line, original_cents: line.amount_cents, override_reason: null };
      }
      const reason = needText(o.reason, `Reason for changing "${line.description}"`);
      if (!o.exclude && (!Number.isInteger(o.amount_cents) || o.amount_cents < 0)) fail(400, 'Override amount must be zero or more');
      return {
        ...line,
        description: o.exclude ? `${line.description} (written off)` : line.description,
        amount_cents: o.exclude ? 0 : o.amount_cents,
        original_cents: line.amount_cents,
        override_reason: reason,
      };
    });
    const sums = totals(lines.reduce((s, l) => s + l.amount_cents, 0), draft.vat_rate);

    return tx(() => {
      const invoice = {
        id: randomUUID(), client_id: draft.client_id, period: body.month, status: 'approved', vat_rate: draft.vat_rate, ...sums,
        created_by: user.id, created_at: nowIso(),
      };
      invoice.number = 'INV-' + String(db.prepare('SELECT COUNT(*) AS n FROM invoices').get().n + 1).padStart(5, '0');
      db.prepare(`INSERT INTO invoices (id, number, client_id, period, status, vat_rate, subtotal_cents, vat_cents, total_cents, created_by, created_at)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?)`)
        .run(invoice.id, invoice.number, invoice.client_id, invoice.period, invoice.status, invoice.vat_rate, invoice.subtotal_cents,
          invoice.vat_cents, invoice.total_cents, invoice.created_by, invoice.created_at);
      const insertLine = db.prepare(`INSERT INTO invoice_lines (id, invoice_id, kind, date, description, minutes, qty, unit_cents,
                                       amount_cents, original_cents, override_reason) VALUES (?,?,?,?,?,?,?,?,?,?,?)`);
      for (const l of lines) {
        insertLine.run(randomUUID(), invoice.id, l.kind, l.date, l.description, l.minutes, l.qty, l.unit_cents,
          l.amount_cents, l.original_cents, l.override_reason);
        for (const logId of l.log_ids) db.prepare('UPDATE time_logs SET invoice_id = ? WHERE id = ?').run(invoice.id, logId);
        const [prefix, id] = l.key.split(':');
        if (prefix === 'contract') db.prepare('UPDATE contracts SET invoice_id = ? WHERE id = ?').run(invoice.id, id);
        if (prefix === 'bundle') db.prepare('UPDATE bundles SET invoice_id = ? WHERE id = ?').run(invoice.id, id);
        if (prefix === 'disb') db.prepare('UPDATE disbursements SET invoice_id = ? WHERE id = ?').run(invoice.id, id);
      }
      const changed = lines.filter((l) => l.override_reason).map((l) => ({ line: l.description, from: l.original_cents, to: l.amount_cents, reason: l.override_reason }));
      audit(user.id, 'invoice', invoice.id, 'approve', null, { ...invoice, lines: lines.length, overrides: changed });
      return invoice;
    });
  });

  route('GET', '/api/invoices', () =>
    db.prepare(`SELECT i.*, c.name AS client_name, x.status AS xero_status, x.last_error AS xero_error
                FROM invoices i JOIN clients c ON c.id = i.client_id
                LEFT JOIN xero_sync x ON x.entity = 'invoice' AND x.local_id = i.id
                  AND x.tenant_id = (SELECT tenant_id FROM xero_connection WHERE id = 1)
                ORDER BY i.number DESC`).all());

  route('GET', '/api/invoices/:id', ({ params }) => {
    const invoice = db.prepare('SELECT i.*, c.name AS client_name FROM invoices i JOIN clients c ON c.id = i.client_id WHERE i.id = ?').get(params.id)
      || fail(404, 'Invoice not found');
    invoice.lines = db.prepare('SELECT * FROM invoice_lines WHERE invoice_id = ? ORDER BY date, description').all(invoice.id);
    return invoice;
  });

  route('POST', '/api/invoices/:id/void', ({ user, params, body }) => {
    need(user, ...OFFICE_ROLES);
    const invoice = db.prepare('SELECT * FROM invoices WHERE id = ?').get(params.id) || fail(404, 'Invoice not found');
    if (invoice.status === 'void') fail(409, 'Already void');
    const reason = needText(body.reason, 'Reason');
    tx(() => {
      db.prepare("UPDATE invoices SET status = 'void', voided_at = ?, voided_reason = ? WHERE id = ?").run(nowIso(), reason, invoice.id);
      for (const table of ['time_logs', 'contracts', 'bundles', 'disbursements']) {
        db.prepare(`UPDATE ${table} SET invoice_id = NULL WHERE invoice_id = ?`).run(invoice.id); // released: billable again
      }
    });
    audit(user.id, 'invoice', invoice.id, 'void', invoice, null, reason);
    const inXero = db.prepare("SELECT 1 FROM xero_sync WHERE entity = 'invoice' AND local_id = ? AND xero_id IS NOT NULL").get(invoice.id);
    return { ok: true, xero_warning: inXero ? `${invoice.number} is already in Xero: void it there by hand. Its number cannot be reused.` : null };
  });

  route('GET', '/api/invoices/:id/csv', ({ params }) => {
    const invoice = db.prepare('SELECT i.*, c.name AS client_name FROM invoices i JOIN clients c ON c.id = i.client_id WHERE i.id = ?').get(params.id)
      || fail(404, 'Invoice not found');
    const lines = db.prepare('SELECT * FROM invoice_lines WHERE invoice_id = ? ORDER BY date, description').all(invoice.id);
    // Cells starting with = + - @ are prefixed so a spreadsheet never runs them as a formula.
    const cell = (v) => {
      const s = String(v ?? '');
      return '"' + (/^[=+\-@]/.test(s) ? "'" + s : s).replace(/"/g, '""') + '"';
    };
    const rows = [['Invoice', 'Client', 'Date', 'Description', 'Minutes', 'Qty', 'Unit (ZAR)', 'Amount ex VAT (ZAR)']];
    for (const l of lines) {
      rows.push([invoice.number, invoice.client_name, l.date, l.description, l.minutes, l.qty,
        l.unit_cents === null ? '' : (l.unit_cents / 100).toFixed(2), (l.amount_cents / 100).toFixed(2)]);
    }
    const csv = rows.map((r) => r.map(cell).join(',')).join('\r\n');
    return { raw: Buffer.from(csv), type: 'text/csv', filename: `${invoice.number}.csv` };
  });

  // ---------- fees (the Fees settings page) ----------
  const FEE_BOUNDS = { // key: [min, max, label]
    default_hourly_cents: [1, 1e8, 'Hourly rate'], per_page_cents: [1, 1e8, 'Per-page rate'], flat_fee_cents: [1, 1e8, 'Fixed fee'],
    words_per_page: [50, 5000, 'Words per page'], short_limit_minutes: [1, 240, 'Short-drafting limit'],
    max_revision_rounds: [0, 20, 'Included revision rounds'], vat_rate: [0, 0.3, 'VAT rate'],
  };
  const feeError = (message) => fail(400, message);

  route('GET', '/api/fees', () => {
    const fees = loadFees(db);
    const history = db.prepare(`SELECT a.at, u.name AS user_name, a.reason, a.before_json, a.after_json
      FROM audit_log a JOIN users u ON u.id = a.user_id WHERE a.entity = 'fees' ORDER BY a.id DESC LIMIT 20`).all();
    return {
      fees, bases: BASES, history,
      users: db.prepare('SELECT id, name, role, rate_cents FROM users ORDER BY name').all(),
    };
  });

  // Replaces the fee settings in one transaction. Approved invoices keep their amounts; only the next billing run changes.
  route('PUT', '/api/fees', ({ user, body }) => {
    need(user, 'partner');
    const reason = needText(body.reason, 'Reason for the change');
    const before = loadFees(db);
    const s = body.settings || {};
    const settings = {};
    for (const [key, [min, max, label]] of Object.entries(FEE_BOUNDS)) {
      const value = Number(s[key]);
      if (!Number.isFinite(value) || value < min || value > max) feeError(`${label} must be between ${min} and ${max}`);
      if (key.endsWith('_cents') || key.endsWith('_minutes') || key.endsWith('_rounds') || key === 'words_per_page') {
        if (!Number.isInteger(value)) feeError(`${label} must be a whole number`);
      }
      settings[key] = value;
    }
    if (!['up', 'nearest', 'down'].includes(s.rounding)) feeError('Rounding must be up, nearest or down');
    settings.rounding = s.rounding;

    const activities = Array.isArray(body.activities) ? body.activities : feeError('Activities are required');
    const seen = new Set();
    const cleanActivities = activities.map((a, i) => {
      const label = needText(a.label, 'Activity name', 2).slice(0, 60);
      if (!BASES[a.basis]) feeError(`Unknown billing basis for ${label}`);
      let key = a.key;
      if (key) {
        if (!before.activities[key]) feeError('Unknown activity');
      } else {
        const base = label.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '') || 'activity';
        key = base;
        for (let n = 2; before.activities[key] || seen.has(key); n++) key = `${base}_${n}`;
      }
      seen.add(key);
      return { key, label, basis: a.basis, active: a.active ? 1 : 0, sort: i };
    });
    // Activities not submitted stay as they are: logs refer to them, so they are never deleted.
    if (!cleanActivities.some((a) => a.active && a.basis !== 'non_billable')) feeError('Keep at least one billable activity active');

    const tiers = Array.isArray(body.tiers) ? body.tiers : feeError('Bundle tiers are required');
    const counts = new Set();
    const cleanTiers = tiers.map((t) => {
      const row = { contracts: Number(t.contracts), name: needText(t.name, 'Tier name', 2).slice(0, 60), discount: String(t.discount || '').slice(0, 20),
        rate_cents: Number(t.rate_cents), months: Number(t.months) };
      if (!Number.isInteger(row.contracts) || row.contracts < 2) feeError('A bundle tier needs at least 2 contracts');
      if (counts.has(row.contracts)) feeError('Two bundle tiers have the same contract count');
      counts.add(row.contracts);
      if (!Number.isInteger(row.rate_cents) || row.rate_cents < 1 || row.rate_cents > 1e8) feeError('Bundle rate must be above zero');
      if (!Number.isInteger(row.months) || row.months < 1 || row.months > 36) feeError('Bundle validity must be 1 to 36 months');
      return row;
    });
    if (!cleanTiers.length) feeError('Keep at least one bundle tier');

    tx(() => {
      const put = db.prepare('INSERT INTO fee_settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
      for (const [key, value] of Object.entries(settings)) put.run(key, String(value));
      const upsert = db.prepare(`INSERT INTO fee_activities (key, label, basis, active, sort) VALUES (?,?,?,?,?)
        ON CONFLICT(key) DO UPDATE SET label = excluded.label, basis = excluded.basis, active = excluded.active, sort = excluded.sort`);
      for (const a of cleanActivities) upsert.run(a.key, a.label, a.basis, a.active, a.sort);
      db.exec('DELETE FROM fee_tiers');
      const insert = db.prepare('INSERT INTO fee_tiers (contracts, name, discount, rate_cents, months) VALUES (?,?,?,?,?)');
      for (const t of cleanTiers) insert.run(t.contracts, t.name, t.discount, t.rate_cents, t.months);
    });
    const after = loadFees(db);
    audit(user.id, 'fees', 'schedule', 'update', before, after, reason);
    return after;
  });

  route('PUT', '/api/users/:id/rate', ({ user, params, body }) => {
    need(user, 'partner');
    const target = db.prepare('SELECT * FROM users WHERE id = ?').get(params.id) || fail(404, 'User not found');
    const reason = needText(body.reason, 'Reason for the change');
    if (!Number.isInteger(body.rate_cents) || body.rate_cents < 1 || body.rate_cents > 1e8) fail(400, 'Rate must be above zero');
    db.prepare('UPDATE users SET rate_cents = ? WHERE id = ?').run(body.rate_cents, target.id);
    audit(user.id, 'fees', `user:${target.id}`, 'update_rate', { name: target.name, rate_cents: target.rate_cents }, { name: target.name, rate_cents: body.rate_cents }, reason);
    return { ok: true };
  });

  // ---------- Xero ----------
  route('GET', '/api/xero/status', ({ user }) => { need(user, ...OFFICE_ROLES); return xero.status(); });

  route('POST', '/api/xero/consent', ({ user, body }) => {
    need(user, 'partner');
    if (body.accept !== true) fail(400, 'Tick the acknowledgement to continue');
    db.prepare('INSERT INTO xero_consents (user_id, version, at) VALUES (?,?,?)').run(user.id, CONSENT_VERSION, nowIso());
    audit(user.id, 'xero', 'consent', 'consent', null, { version: CONSENT_VERSION });
    return { ok: true };
  });

  route('POST', '/api/xero/connect', ({ user }) => { need(user, 'partner'); return { url: xero.startConnect() }; });

  // Xero redirects the browser here: no x-user-id header, so the one-time state is the only credential.
  route('GET', '/api/xero/callback', async ({ query }) => {
    try {
      if (query.error) throw new XeroError(`Xero sign-in was not completed (${query.error})`);
      await xero.finishConnect(query.code, query.state);
      audit('system', 'xero', 'connection', 'connect', null, null);
      return { redirect: '/?xero=connected' };
    } catch (err) {
      console.error('Xero callback failed:', err.message);
      return { redirect: '/?xero=error' };
    }
  }, { public: true });

  route('GET', '/api/xero/tenants', async ({ user }) => { need(user, 'partner'); return xero.tenants(); });

  route('POST', '/api/xero/tenant', async ({ user, body }) => {
    need(user, 'partner');
    await xero.chooseTenant(String(body.tenant_id));
    audit(user.id, 'xero', 'connection', 'choose_tenant', null, { tenant_id: body.tenant_id });
    return { ok: true };
  });

  route('POST', '/api/xero/disconnect', ({ user }) => {
    need(user, 'partner');
    xero.disconnect();
    audit(user.id, 'xero', 'connection', 'disconnect', null, null);
    return { ok: true };
  });

  route('POST', '/api/xero/refresh-reference', async ({ user }) => { need(user, ...OFFICE_ROLES); await xero.refreshReference(); return xero.status(); });

  route('POST', '/api/xero/mappings', ({ user, body }) => {
    need(user, ...OFFICE_ROLES);
    xero.saveMappings({ sales_account: String(body.sales_account || ''), tax_type: String(body.tax_type || '') });
    audit(user.id, 'xero', 'mappings', 'save_mappings', null, { sales_account: body.sales_account, tax_type: body.tax_type });
    return xero.status();
  });

  route('POST', '/api/xero/send', async ({ user }) => { need(user, ...OFFICE_ROLES); return xero.sendInvoices(user.id); });

  // ---------- HTTP plumbing ----------
  const MIME = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.mjs': 'text/javascript', '.css': 'text/css' };
  const VENDOR = { '/vendor/pdf.min.mjs': 'pdf.min.mjs', '/vendor/pdf.worker.min.mjs': 'pdf.worker.min.mjs' };

  function serveStatic(pathname, res) {
    let file;
    if (VENDOR[pathname]) file = join(ROOT, 'node_modules', 'pdfjs-dist', 'build', VENDOR[pathname]);
    else if (/^\/[\w-]+\.(html|js|css)$/.test(pathname) || pathname === '/') file = join(ROOT, 'public', pathname === '/' ? 'index.html' : pathname.slice(1));
    if (!file || !existsSync(file)) return false;
    res.writeHead(200, { 'Content-Type': MIME[extname(file)] || 'application/octet-stream' });
    res.end(readFileSync(file));
    return true;
  }

  async function readBody(req, limit) {
    const chunks = [];
    let size = 0;
    for await (const chunk of req) {
      size += chunk.length;
      if (size > limit) fail(413, 'File is too large (20 MB limit)');
      chunks.push(chunk);
    }
    return Buffer.concat(chunks);
  }

  const server = http.createServer(async (req, res) => {
    res.setHeader('X-Content-Type-Options', 'nosniff');
    res.setHeader('Content-Security-Policy', "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; frame-ancestors 'none'");
    const url = new URL(req.url, 'http://localhost');
    const send = (status, payload, headers = { 'Content-Type': 'application/json' }) => {
      res.writeHead(status, headers);
      res.end(headers['Content-Type'] === 'application/json' ? JSON.stringify(payload) : payload);
    };

    try {
      if (req.method === 'GET' && !url.pathname.startsWith('/api/') && serveStatic(url.pathname, res)) return;
      const match = routes.find((r) => r.method === req.method && r.pattern.test(url.pathname));
      if (!match) return send(404, { error: 'Not found' });

      let user = null;
      if (!match.isPublic) {
        user = db.prepare('SELECT * FROM users WHERE id = ?').get(String(req.headers['x-user-id'] || ''));
        if (!user) return send(401, { error: 'Choose who you are first' });
      }
      let body = {};
      let rawBody = null;
      if (match.raw) rawBody = await readBody(req, MAX_UPLOAD_BYTES);
      else if (['POST', 'PATCH', 'PUT'].includes(req.method)) {
        const text = (await readBody(req, 1e6)).toString('utf8');
        try { body = text ? JSON.parse(text) : {}; } catch { fail(400, 'Request body is not valid JSON'); }
      }
      const params = match.pattern.exec(url.pathname).groups;
      const result = await match.handler({ user, params, query: Object.fromEntries(url.searchParams), body, rawBody });
      if (result && result.redirect) return send(302, '', { Location: result.redirect });
      if (result && result.raw) {
        const headers = { 'Content-Type': result.type };
        if (result.filename) headers['Content-Disposition'] = `attachment; filename="${result.filename}"`;
        return send(200, result.raw, headers);
      }
      send(200, result);
    } catch (err) {
      if (err instanceof HttpError) return send(err.status, { error: err.message, ...err.extra });
      if (err instanceof XeroError) return send(502, { error: err.message });
      console.error('Unhandled error:', err); // full detail stays on the server
      send(500, { error: 'Something went wrong. It has been logged.' });
    }
  });
  server.db = db;
  return server;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const port = Number(process.env.PORT || 3100);
  createApp().listen(port, '127.0.0.1', () => console.log(`Legal Time Tracker on http://127.0.0.1:${port}`));
}
