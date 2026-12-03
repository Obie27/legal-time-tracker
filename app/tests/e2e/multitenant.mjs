// Two firms in one running system. The operator creates a firm; its partner signs in on the firm's own address, is forced to
// choose a password, sees none of the demo firm's data, hits the seat limit, and a cookie from one firm does not work on the other.
import puppeteer from 'puppeteer-core';
import { execSync } from 'node:child_process';
import { signIn, totp } from './lib.mjs';
const OP = 'http://127.0.0.1:8097/operator';
const ACME = 'http://acme.localhost:8097/';
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new', args: ['--host-resolver-rules=MAP *.localhost 127.0.0.1'] });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const check = (label, ok) => { console.log(ok ? 'ok  ' : 'FAIL', label); if (!ok) process.exitCode = 1; };
const errs = [];
const page = async () => {
  const p = await b.newPage();
  await p.setViewport({ width: 1400, height: 850 });
  p.on('pageerror', (e) => errs.push('pageerror: ' + e.message));
  p.on('console', (m) => { if (m.type() === 'error' && !/40[1349]/.test(m.text())) errs.push('console: ' + m.text()); });
  return p;
};
const text = (p, s) => p.$eval(s, (x) => x.innerText);
const click = async (p, sel) => { await p.waitForSelector(sel); await p.click(sel); await wait(700); };
const dialogOk = async (p) => { await p.waitForSelector('#dlg[open]'); await p.click('#dlgform button[value=ok]'); await wait(700); };
const oneTimePassword = async (p) => { await p.waitForSelector('#dlg[open] code'); const pw = await p.$$eval('#dlg code', (c) => c[c.length - 1].innerText); await dialogOk(p); return pw; };

try {
  // ---- operator creates a firm with 2 seats
  const op = await page();
  await op.goto(OP);
  await op.type('#loginform [name=username]', 'op.e2e');
  await op.type('#loginform [name=password]', process.env.OP_PASSWORD);
  await op.type('#loginform [name=code]', totp(process.env.OP_SECRET));
  await op.click('#loginform button');
  await op.waitForSelector('#console', { visible: true });
  check('operator signs in with password and one-time code', true);
  check('operator sees the firm list with counts', (await text(op, '#firms')).includes('Demo firm'));
  for (const [n, v] of [['name', 'Acme Law'], ['slug', 'acme'], ['partner_name', 'Acme Partner'], ['partner_username', 'acme.partner']]) await op.type(`#newfirm [name=${n}]`, v);
  await op.$eval('#newfirm [name=seat_limit]', (i) => { i.value = '2'; });
  await click(op, '#newfirm button');
  const temp = await oneTimePassword(op);
  check('operator got a one-time password for the first partner', temp.length >= 12);

  // ---- the new firm's partner on the firm's own address
  const a = await page();
  await a.goto(ACME);
  await a.waitForFunction(() => document.querySelector('#brandline')?.textContent === 'Acme Law');
  check('the sign-in page carries the firm\'s name', true);
  await a.type('#loginform [name=username]', 'acme.partner');
  await a.type('#loginform [name=password]', temp);
  await a.click('#loginform button');
  await a.waitForSelector('#dlg[open] [name=current]');
  check('a one-time password forces a new one before anything else', true);
  await a.type('#dlg [name=current]', temp);
  await a.type('#dlg [name=new]', 'acme-partner-password-9');
  await a.type('#dlg [name=again]', 'acme-partner-password-9');
  await dialogOk(a);
  await a.waitForFunction(() => document.querySelector('#who').textContent.includes('Acme Partner'));
  check('signed in as the firm partner', true);
  check('the header shows the firm name, not the demo firm', (await text(a, 'header h1 .name')) === 'Acme Law');
  check('none of the demo firm\'s documents are visible', !(await text(a, '#doclist')).includes('Mutual NDA'));

  // ---- the demo firm's records cannot be reached from the other firm, by id
  const demoDoc = execSync(`cd ../.. && php -r 'require "vendor/autoload.php"; App\\Core\\Env::load(".env"); echo App\\Core\\Db::pdo()->query("SELECT id FROM document LIMIT 1")->fetchColumn();'`).toString().trim();
  const status = await a.evaluate(async (id) => (await fetch(`/api/documents/${id}/file`)).status, demoDoc);
  check('a demo document id is 404 from the other firm', status === 404);
  const cookies = await a.cookies();
  const cookieHeader = cookies.map((c) => `${c.name}=${c.value}`).join('; ');
  const replay = await fetch('http://127.0.0.1:8097/api/me', { headers: { cookie: cookieHeader } });
  check('a session cookie replayed on another firm\'s address is refused', replay.status === 401);

  // ---- settings: branding, seat limit
  await click(a, 'nav [data-tab=settings]');
  await click(a, '[data-sub=firm]');
  await a.$eval('#firm [name=display_name]', (i) => { i.value = 'Acme & Partners'; });
  await a.$eval('#firm [name=brand_color]', (i) => { i.value = '#1b4332'; i.dispatchEvent(new Event('input')); });
  await click(a, '#firm form[data-firmform=settings] button');
  check('renaming the firm changes the header', (await text(a, 'header h1 .name')) === 'Acme & Partners');
  check('the audit chain verifies', (await text(a, '#auditstate')).includes('intact'));
  await click(a, '[data-sub=users]');
  for (const [n, v] of [['name', 'Fee Earner One'], ['username', 'fe.one']]) await a.type(`#users [name=${n}]`, v);
  await click(a, '#users form[data-firmform=adduser] button');
  const feTemp = await oneTimePassword(a);
  check('a second user is added with a one-time password', feTemp.length >= 12);
  check('the seat meter shows 2 of 2', (await text(a, '#users')).includes('2') && (await text(a, '#users')).includes('of'));
  check('no seats left: the add button is disabled', await a.$eval('#users form[data-firmform=adduser] button', (x) => x.disabled));


  // ---- the demo firm is untouched and still separate
  const d = await page();
  await d.goto('http://127.0.0.1:8097/');
  await signIn(d, 'partner');
  check('the demo firm still has its own documents', (await text(d, '#doclist')).includes('Mutual NDA'));
  check('the demo firm does not show Acme\'s name', (await text(d, 'header h1 .name')) === 'Demo firm');

  // ---- operator deletes the firm: verified
  await op.bringToFront();
  await click(op, '[data-act=deleteFirm][data-slug=acme]');
  await op.type('#dlg [name=confirm_slug]', 'acme');
  await dialogOk(op);
  await wait(500);
  check('the operator deleted the firm and the check found nothing left', (await text(op, '#toast')).includes('verified'));
  await a.goto(ACME);
  await a.waitForFunction(() => document.querySelector('#brandline')?.textContent === 'Legal Time Tracker');
  check('the firm\'s address no longer leads to a firm', true);
} catch (err) {
  console.log('FAIL', err.message);
  process.exitCode = 1;
}
console.log('errors:', JSON.stringify(errs));
if (errs.length) process.exitCode = 1;
await b.close();
