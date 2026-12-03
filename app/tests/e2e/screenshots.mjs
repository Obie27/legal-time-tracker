// Makes the README screenshots in $SHOT_DIR (default docs/screenshots). Fills the demo firm with a few months of invented
// time first, so it CHANGES DEMO DATA: reseed afterwards (tests/e2e/run.sh does that). The operator screen is only taken when
// OP_PASSWORD and OP_SECRET are set (see run.sh).
import puppeteer from 'puppeteer-core';
import { execSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { signIn, totp } from './lib.mjs';
const BASE = process.env.BASE_URL || 'http://127.0.0.1:8097';
const DIR = process.env.SHOT_DIR || fileURLToPath(new URL('../../../docs/screenshots', import.meta.url));
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new', args: ['--host-resolver-rules=MAP *.localhost 127.0.0.1'] });
const p = await b.newPage();
await p.setViewport({ width: 1400, height: 820 });
await p.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'dark' }]);
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const shot = async (name, el) => { await wait(500); await p.screenshot({ path: `${DIR}/${name}.png` }); console.log('shot', name); };
const api = (method, path, body) => p.evaluate(async (method, path, body) => {
  const { csrf } = await (await fetch('/api/me')).json();
  const res = await fetch(path, { method, headers: { 'content-type': 'application/json', 'x-csrf-token': csrf }, body: body ? JSON.stringify(body) : undefined });
  return res.json();
}, method, path, body);
const tab = async (t) => { await p.click(`nav [data-tab=${t}]`); await wait(900); };

await p.goto(BASE + '/');
await signIn(p, 'partner');

// ---- invented history: October and November billed, December still open
const people = { partner: 'complex_drafting', billing_admin: 'consultation', fee_earner: 'research' };
const plan = [ // [month-day, minutes, matter index]
  ['2026-10-06', 90, 0], ['2026-10-13', 45, 1], ['2026-10-21', 120, 0], ['2026-11-04', 60, 1], ['2026-11-11', 150, 0], ['2026-11-18', 30, 1], ['2026-11-25', 75, 0],
  ['2026-12-01', 105, 0], ['2026-12-02', 40, 1],
];
for (const [role, activity] of Object.entries(people)) {
  await signIn(p, role);
  const { matters } = await api('GET', '/api/setup');
  for (const [i, [day, minutes, m]] of plan.entries()) {
    if (i % 3 !== Object.keys(people).indexOf(role) && role !== 'partner') continue; // spread the work over the people
    await api('POST', '/api/logs', { matter_id: matters[m].id, activity, started_at: `${day}T09:00:00+02:00`, minutes, reason: 'Sample data for screenshots' });
  }
}
await signIn(p, 'partner');
for (const month of ['2026-10', '2026-11']) {
  for (const draft of await api('GET', `/api/billing/preview?month=${month}`)) {
    const inv = await api('POST', '/api/billing/approve', { month, client_id: draft.client_id });
    if (month === '2026-10' && inv.number === 'INV-00001') await api('POST', `/api/invoices/${inv.id}/paid`, { paid: true });
  }
}
// Invoices are dated when they are approved (today), so the ageing screen would show nothing aged. Backdate three of them in the demo database.
const backdate = { 'INV-00002': '2026-08-20 08:00:00', 'INV-00003': '2026-10-05 08:00:00' };
for (const [number, at] of Object.entries(backdate)) {
  execSync(`php -r 'require "vendor/autoload.php"; App\\Core\\Env::load(getcwd()."/.env"); App\\Core\\Db::pdo()->prepare("UPDATE invoice SET created_at = ? WHERE number = ?")->execute([$argv[1], $argv[2]]);' "${at}" ${number}`, { cwd: fileURLToPath(new URL('../..', import.meta.url)) });
}

// ---- documents + timer (fee-earner)
await signIn(p, 'fee_earner');
await p.waitForSelector('[data-act=openDoc]');
await p.click('[data-act=openDoc]');
await p.waitForSelector('#viewer canvas', { timeout: 15000 });
await p.click('[data-act=start]');
await wait(2500);
await shot('01-documents-and-timer');
await p.click('[data-act=stop]'); await wait(800);
await tab('logs'); await shot('02-time-logs');

// ---- billing and reports (partner)
await signIn(p, 'partner');
await tab('billing'); await shot('03-billing-run');
await tab('reports');
for (const [id, file] of [['wip', '04-report-unbilled-work'], ['billed', '05-report-billed-per-month'], ['utilisation', '06-report-utilisation'], ['profitability', '07-report-client-value'], ['ageing', '08-report-debtor-ageing']]) {
  await p.click(`[data-act=reportPick][data-name=${id}]`); await wait(800);
  await shot(file);
}
await tab('settings'); await p.click('[data-sub=users]'); await wait(900); await shot('09-users-and-seats');
await p.click('[data-sub=firm]'); await wait(900); await shot('10-firm-settings');

// ---- the same screen in the light theme
await tab('billing');
await p.click('#theme'); await wait(300);
await shot('11-billing-light-theme');
await p.click('#theme');

// ---- the platform operator: two firms, counts only
if (process.env.OP_SECRET) {
  const op = await b.newPage();
  await op.setViewport({ width: 1400, height: 820 });
  await op.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'dark' }]);
  await op.goto(BASE + '/operator');
  await op.type('#loginform [name=username]', 'op.e2e');
  await op.type('#loginform [name=password]', process.env.OP_PASSWORD);
  await op.type('#loginform [name=code]', totp(process.env.OP_SECRET));
  await op.click('#loginform button');
  await op.waitForSelector('#console', { visible: true });
  for (const [n, v] of [['name', 'Acme Law'], ['slug', 'acme'], ['partner_name', 'Acme Partner'], ['partner_username', 'acme.partner']]) await op.type(`#newfirm [name=${n}]`, v);
  await op.click('#newfirm button');
  await op.waitForSelector('#dlg[open] code'); await op.click('#dlgform button[value=ok]'); await wait(900);
  await op.screenshot({ path: `${DIR}/12-operator-console.png` }); console.log('shot 12-operator-console');
  await op.click('[data-act=deleteFirm][data-slug=acme]');
  await op.type('#dlg [name=confirm_slug]', 'acme');
  await op.click('#dlgform button[value=ok]'); await wait(900);
}
await b.close();
