import { DatabaseSync } from 'node:sqlite';
import { DEFAULT_FEES } from './pricing.js';

// Versioned migrations, each with a tested rollback (see test/core.test.js).
const MIGRATIONS = [
  {
    version: 1,
    up: `
      CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT NOT NULL,
        role TEXT NOT NULL CHECK (role IN ('fee_earner','billing_admin','partner')),
        rate_cents INTEGER NOT NULL DEFAULT 175000);
      CREATE TABLE clients (id TEXT PRIMARY KEY, name TEXT NOT NULL, email TEXT, vat_number TEXT);
      CREATE TABLE matters (id TEXT PRIMARY KEY, client_id TEXT NOT NULL REFERENCES clients(id),
        ref TEXT NOT NULL UNIQUE, title TEXT NOT NULL);
      CREATE TABLE documents (id TEXT PRIMARY KEY, matter_id TEXT NOT NULL REFERENCES matters(id),
        title TEXT NOT NULL, stored_name TEXT NOT NULL, size_bytes INTEGER NOT NULL,
        uploaded_by TEXT NOT NULL, uploaded_at TEXT NOT NULL);
      CREATE TABLE bundles (id TEXT PRIMARY KEY, client_id TEXT NOT NULL REFERENCES clients(id),
        contracts_total INTEGER NOT NULL, price_cents INTEGER NOT NULL,
        purchased_at TEXT NOT NULL, expires_at TEXT NOT NULL, invoice_id TEXT);
      CREATE TABLE contracts (id TEXT PRIMARY KEY, matter_id TEXT NOT NULL REFERENCES matters(id),
        title TEXT NOT NULL, fee_cents INTEGER NOT NULL, revision_rounds INTEGER NOT NULL DEFAULT 0,
        hourly_notice_at TEXT, hourly_notice_by TEXT, bundle_id TEXT REFERENCES bundles(id),
        invoice_id TEXT, created_at TEXT NOT NULL);
      CREATE TABLE time_logs (id TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(id),
        matter_id TEXT NOT NULL REFERENCES matters(id), document_id TEXT REFERENCES documents(id),
        contract_id TEXT REFERENCES contracts(id), activity TEXT NOT NULL,
        started_at TEXT NOT NULL, ended_at TEXT, last_seen_at TEXT, duration_seconds INTEGER,
        words INTEGER, source TEXT NOT NULL CHECK (source IN ('timer','manual')), note TEXT,
        voided_at TEXT, voided_reason TEXT, invoice_id TEXT);
      CREATE UNIQUE INDEX one_running_timer_per_user ON time_logs(user_id)
        WHERE ended_at IS NULL AND voided_at IS NULL;
      CREATE INDEX time_logs_started ON time_logs(started_at);
      CREATE TABLE disbursements (id TEXT PRIMARY KEY, matter_id TEXT NOT NULL REFERENCES matters(id),
        date TEXT NOT NULL, description TEXT NOT NULL, amount_cents INTEGER NOT NULL,
        client_approved_at TEXT, invoice_id TEXT);
      CREATE TABLE invoices (id TEXT PRIMARY KEY, number TEXT NOT NULL UNIQUE,
        client_id TEXT NOT NULL REFERENCES clients(id), period TEXT NOT NULL,
        status TEXT NOT NULL CHECK (status IN ('approved','void')),
        subtotal_cents INTEGER NOT NULL, vat_cents INTEGER NOT NULL, total_cents INTEGER NOT NULL,
        created_by TEXT NOT NULL, created_at TEXT NOT NULL, voided_at TEXT, voided_reason TEXT);
      CREATE TABLE invoice_lines (id TEXT PRIMARY KEY, invoice_id TEXT NOT NULL REFERENCES invoices(id),
        kind TEXT NOT NULL, date TEXT NOT NULL, description TEXT NOT NULL, minutes INTEGER, qty REAL,
        unit_cents INTEGER, amount_cents INTEGER NOT NULL, original_cents INTEGER NOT NULL, override_reason TEXT);
      CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, user_id TEXT NOT NULL,
        entity TEXT NOT NULL, entity_id TEXT NOT NULL, action TEXT NOT NULL,
        before_json TEXT, after_json TEXT, reason TEXT);
      CREATE INDEX audit_entity ON audit_log(entity, entity_id);
    `,
    down: `
      DROP TABLE audit_log; DROP TABLE invoice_lines; DROP TABLE invoices; DROP TABLE disbursements;
      DROP TABLE time_logs; DROP TABLE contracts; DROP TABLE bundles; DROP TABLE documents;
      DROP TABLE matters; DROP TABLE clients; DROP TABLE users;
    `,
  },
  {
    version: 2,
    up: `
      CREATE TABLE xero_connection (id INTEGER PRIMARY KEY CHECK (id = 1), tenant_id TEXT, tenant_name TEXT,
        access_enc TEXT, refresh_enc TEXT, access_expires_at TEXT, refresh_expires_at TEXT,
        status TEXT NOT NULL CHECK (status IN ('connected','needs_reconnect','disconnected')), last_error TEXT);
      CREATE TABLE xero_consents (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT NOT NULL, version INTEGER NOT NULL, at TEXT NOT NULL);
      CREATE TABLE xero_ref (tenant_id TEXT NOT NULL, kind TEXT NOT NULL, code TEXT NOT NULL, name TEXT NOT NULL, rate REAL,
        PRIMARY KEY (tenant_id, kind, code));
      CREATE TABLE xero_settings (tenant_id TEXT NOT NULL, key TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY (tenant_id, key));
      CREATE TABLE xero_sync (entity TEXT NOT NULL CHECK (entity IN ('contact','invoice')), local_id TEXT NOT NULL, tenant_id TEXT NOT NULL,
        xero_id TEXT, xero_total_cents INTEGER, status TEXT NOT NULL CHECK (status IN ('sent','flagged','error')),
        last_error TEXT, sent_at TEXT, PRIMARY KEY (entity, local_id, tenant_id));
    `,
    down: `DROP TABLE xero_sync; DROP TABLE xero_settings; DROP TABLE xero_ref; DROP TABLE xero_consents; DROP TABLE xero_connection;`,
  },
  {
    version: 3,
    up: `
      CREATE TABLE fee_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
      CREATE TABLE fee_activities (key TEXT PRIMARY KEY, label TEXT NOT NULL,
        basis TEXT NOT NULL CHECK (basis IN ('hourly','short_drafting','flat','non_billable')),
        active INTEGER NOT NULL DEFAULT 1, sort INTEGER NOT NULL);
      CREATE TABLE fee_tiers (contracts INTEGER PRIMARY KEY, name TEXT NOT NULL, discount TEXT NOT NULL,
        rate_cents INTEGER NOT NULL, months INTEGER NOT NULL);
      ALTER TABLE invoices ADD COLUMN vat_rate REAL NOT NULL DEFAULT 0.15;
    `,
    down: `DROP TABLE fee_tiers; DROP TABLE fee_activities; DROP TABLE fee_settings; ALTER TABLE invoices DROP COLUMN vat_rate;`,
  },
];

export function openDb(path) {
  const db = new DatabaseSync(path);
  db.exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL;');
  migrate(db);
  ensureFeeDefaults(db);
  return db;
}

/** A fresh database starts with the firm's Schedule of Fees; from then on the Fees page owns these rows. */
export function ensureFeeDefaults(db) {
  if (db.prepare('SELECT COUNT(*) AS n FROM fee_settings').get().n > 0) return;
  const setting = db.prepare('INSERT INTO fee_settings (key, value) VALUES (?, ?)');
  for (const [key, value] of Object.entries(DEFAULT_FEES.settings)) setting.run(key, String(value));
  const activity = db.prepare('INSERT INTO fee_activities (key, label, basis, sort) VALUES (?,?,?,?)');
  DEFAULT_FEES.activities.forEach((a, i) => activity.run(a.key, a.label, a.basis, i));
  const tier = db.prepare('INSERT INTO fee_tiers (contracts, name, discount, rate_cents, months) VALUES (?,?,?,?,?)');
  for (const t of DEFAULT_FEES.tiers) tier.run(t.contracts, t.name, t.discount, t.rate_cents, t.months);
}

/** Current fees as one plain object: numeric settings at the top level, activities keyed, tiers ascending. */
export function loadFees(db) {
  const fees = {};
  for (const { key, value } of db.prepare('SELECT key, value FROM fee_settings').all()) {
    fees[key] = key === 'rounding' ? value : Number(value);
  }
  fees.activities = {};
  for (const a of db.prepare('SELECT key, label, basis, active FROM fee_activities ORDER BY sort, key').all()) {
    fees.activities[a.key] = { label: a.label, basis: a.basis, active: Boolean(a.active) };
  }
  fees.tiers = db.prepare('SELECT contracts, name, discount, rate_cents, months FROM fee_tiers ORDER BY contracts').all();
  return fees;
}

function currentVersion(db) {
  db.exec('CREATE TABLE IF NOT EXISTS schema_version (version INTEGER NOT NULL)');
  const row = db.prepare('SELECT MAX(version) AS v FROM schema_version').get();
  return row.v || 0;
}

export function migrate(db) {
  for (const m of MIGRATIONS) {
    if (m.version <= currentVersion(db)) continue;
    db.exec('BEGIN');
    try {
      db.exec(m.up);
      db.prepare('INSERT INTO schema_version (version) VALUES (?)').run(m.version);
      db.exec('COMMIT');
    } catch (err) {
      db.exec('ROLLBACK');
      throw err;
    }
  }
}

/** Reverses the latest migration. Destroys data: only run after a backup of the .db file. */
export function rollbackLatest(db) {
  const v = currentVersion(db);
  const m = MIGRATIONS.find((x) => x.version === v);
  if (!m) return;
  db.exec('BEGIN');
  try {
    db.exec(m.down);
    db.prepare('DELETE FROM schema_version WHERE version = ?').run(v);
    db.exec('COMMIT');
  } catch (err) {
    db.exec('ROLLBACK');
    throw err;
  }
}
