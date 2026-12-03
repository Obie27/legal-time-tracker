// The Reports tab: all five reports render for a partner, export as CSV, and a fee-earner has no Reports tab.
// Marking an invoice paid moves it out of Debtor ageing.
import puppeteer from 'puppeteer-core';
import { signIn } from './lib.mjs';
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new' });
const p = await b.newPage();
await p.setViewport({ width: 1400, height: 850 });
const errs = [];
p.on('pageerror', (e) => errs.push('pageerror: ' + e.message));
p.on('console', (m) => { if (m.type() === 'error' && !/401/.test(m.text())) errs.push('console: ' + m.text()); });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const check = (label, ok) => { console.log(ok ? 'ok  ' : 'FAIL', label); if (!ok) process.exitCode = 1; };
const heads = () => p.$$eval('#reports thead th', (t) => t.map((x) => x.textContent));
try {
  await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8097') + '/');
  await signIn(p, 'partner');

  // an invoice to report on: a 30 minute manual log for this month, approved in the Billing tab
  await p.evaluate(async () => {
    const { csrf } = await (await fetch('/api/me')).json();
    const { matters } = await (await fetch('/api/setup')).json();
    const h = { 'content-type': 'application/json', 'x-csrf-token': csrf };
    const started_at = new Date(Date.now() - 3 * 3600e3).toISOString();
    await fetch('/api/logs', { method: 'POST', headers: h, body: JSON.stringify({ matter_id: matters[0].id, activity: 'consultation', started_at, minutes: 30, reason: 'e2e report data' }) });
  });
  await p.click('#tab-billing'); await wait(900);
  await p.click('[data-act=approve]:not(:disabled)'); await wait(1200);
  check('an invoice was approved for the report data', (await p.$('[data-act=markPaid]')) !== null);

  await p.click('#tab-reports'); await wait(900);
  check('Unbilled work opens first', (await heads()).includes('Value ex VAT'));
  for (const [id, header] of [['billed', 'Outstanding'], ['utilisation', 'Billable share'], ['profitability', 'Realisation'], ['ageing', 'Over 90']]) {
    await p.click(`[data-act=reportPick][data-name=${id}]`); await wait(700);
    check(`${id} renders`, (await heads()).includes(header));
  }
  await p.click('[data-act=reportPick][data-name=billed]'); await wait(700);
  const csv = await p.evaluate(async () => (await fetch('/api/reports/billed?from=2026-01&to=2026-12&format=csv')).text());
  check('CSV export has the header row', csv.startsWith('"Month","Invoices"'));

  // the invoice is owed, then marked paid and gone from ageing
  await p.click('[data-act=reportPick][data-name=ageing]'); await wait(700);
  check('the new invoice is in Debtor ageing', (await p.$eval('#reports', (x) => x.innerText)).includes('INV-'));
  await p.click('#tab-billing'); await wait(800);
  await p.click('[data-act=markPaid][data-paid="1"]'); await wait(900);
  check('the invoice shows as paid', (await p.$eval('#billing', (x) => x.innerText)).includes('paid '));
  await p.click('#tab-reports'); await wait(700);
  await p.click('[data-act=reportPick][data-name=ageing]'); await wait(700);
  check('a paid invoice is not in Debtor ageing', !(await p.$eval('#reports', (x) => x.innerText)).includes('INV-'));

  const bill = await b.newPage();
  await bill.setViewport({ width: 1400, height: 850 });
  await bill.goto((process.env.BASE_URL || 'http://127.0.0.1:8097') + '/');
  await signIn(bill, 'fee_earner');
  check('a fee-earner has no Reports tab', !(await bill.$eval('#tab-reports', (x) => x.offsetParent !== null)));
  const status = await bill.evaluate(async () => (await fetch('/api/reports/wip')).status);
  check('and the API refuses them', status === 403);
} catch (err) {
  console.log('FAIL', err.message);
  process.exitCode = 1;
}
console.log('errors:', JSON.stringify(errs));
if (errs.length) process.exitCode = 1;
await b.close();
