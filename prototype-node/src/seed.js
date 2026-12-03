// Demo data for the showcase: invented people, clients and a generated PDF. Safe to re-run (skips if users exist).
import { randomUUID } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { openDb } from './db.js';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const docsDir = join(ROOT, 'data', 'docs');
mkdirSync(docsDir, { recursive: true });
const db = openDb(join(ROOT, 'data', 'tracker.db'));

if (db.prepare('SELECT COUNT(*) AS n FROM users').get().n > 0) {
  console.log('Already seeded.');
  process.exit(0);
}

/** Smallest valid multi-page PDF: one Helvetica text block per page. */
function makePdf(title, pageTexts) {
  const objs = ['<< /Type /Catalog /Pages 2 0 R >>', null, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
  const kids = [];
  pageTexts.forEach((text, i) => {
    const pageNo = 4 + i * 2;
    kids.push(`${pageNo} 0 R`);
    const lines = [`(${title} - page ${i + 1}) Tj`, ...text.map((t) => `0 -22 Td (${t}) Tj`)].join('\n');
    const stream = `BT /F1 13 Tf 60 760 Td\n${lines}\nET`;
    objs.push(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents ${pageNo + 1} 0 R >>`);
    objs.push(`<< /Length ${stream.length} >>\nstream\n${stream}\nendstream`);
  });
  objs[1] = `<< /Type /Pages /Kids [${kids.join(' ')}] /Count ${pageTexts.length} >>`;
  let out = '%PDF-1.4\n';
  const offsets = [];
  objs.forEach((o, i) => { offsets.push(out.length); out += `${i + 1} 0 obj\n${o}\nendobj\n`; });
  const xref = out.length;
  out += `xref\n0 ${objs.length + 1}\n0000000000 65535 f \n` + offsets.map((o) => String(o).padStart(10, '0') + ' 00000 n \n').join('');
  out += `trailer\n<< /Size ${objs.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF`;
  return Buffer.from(out, 'latin1');
}

const users = [['Thandi Nkosi', 'fee_earner'], ['Pieter van Wyk', 'billing_admin'], ['Anke Botha', 'partner']];
const userIds = users.map(([name, role]) => {
  const id = randomUUID();
  db.prepare('INSERT INTO users (id, name, role) VALUES (?,?,?)').run(id, name, role);
  return id;
});

const clients = ['Fynbos Foods (Pty) Ltd', 'Karoo Logistics (Pty) Ltd'].map((name) => {
  const id = randomUUID();
  db.prepare('INSERT INTO clients (id, name, email) VALUES (?,?,?)').run(id, name, 'accounts@example.invalid');
  return id;
});
const matters = [['M-2026-001', 'General commercial', clients[0]], ['M-2026-002', 'Supplier terms', clients[1]]].map(([ref, title, clientId]) => {
  const id = randomUUID();
  db.prepare('INSERT INTO matters (id, client_id, ref, title) VALUES (?,?,?,?)').run(id, clientId, ref, title);
  return id;
});

const demoDocs = [
  ['Mutual NDA (draft)', matters[0], ['This Agreement is made between Fynbos Foods and the Counterparty.', 'Confidential Information means all non-public information.', 'The Recipient shall keep it confidential for five years.']],
  ['Supply terms and conditions', matters[1], ['1. Definitions and interpretation.', '2. Orders and delivery.', '3. Price and payment: 30 days from invoice.']],
];
for (const [title, matterId, text] of demoDocs) {
  const id = randomUUID();
  const pdf = makePdf(title, [text, text.map((t) => t + ' (continued)')]);
  writeFileSync(join(docsDir, `${id}.pdf`), pdf);
  db.prepare('INSERT INTO documents (id, matter_id, title, stored_name, size_bytes, uploaded_by, uploaded_at) VALUES (?,?,?,?,?,?,?)')
    .run(id, matterId, title, `${id}.pdf`, pdf.length, userIds[0], new Date().toISOString());
}
console.log('Seeded 3 users (Thandi = fee-earner, Pieter = billing admin, Anke = partner), 2 clients, 2 matters, 2 PDFs.');
