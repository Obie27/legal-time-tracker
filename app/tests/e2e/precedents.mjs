// Needs the stub drives and the stub-configured app (run.sh starts both). Uses PREC_URL, default http://127.0.0.1:8096.
import puppeteer from 'puppeteer-core';
import { signIn } from './lib.mjs';
const base = process.env.PREC_URL || 'http://127.0.0.1:8096';
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new' });
const p = await b.newPage();
await p.setViewport({ width: 1400, height: 850 });
const errs = [];
p.on('pageerror', (e) => errs.push('pageerror: ' + e.message));
p.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('403') && !m.text().includes('401')) errs.push('console: ' + m.text()); });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const text = (s) => p.$eval(s, (x) => x.innerText);
const click = async (sel) => { await p.waitForSelector(sel); await p.click(sel); await wait(700); };
const check = (label, ok) => { console.log(ok ? 'ok  ' : 'FAIL', label); if (!ok) process.exitCode = 1; };
await p.goto(base + '/');

// partner connects both folders
await signIn(p, 'partner');
await click('nav [data-tab=settings]'); await click('[data-sub=precedents]');
await p.type('#plink_microsoft', 'https://contoso.sharepoint.com/sites/firm/Precedents'); await p.type('#preason_microsoft', 'Initial connection');
await click('[data-act=savePrecRoot][data-provider=microsoft]');
await p.type('#plink_google', 'https://drive.google.com/drive/folders/GROOT1234'); await p.type('#preason_google', 'Initial connection');
await click('[data-act=savePrecRoot][data-provider=google]');
check('both connected', (await text('#precedents')).split('Connected to folder').length === 3);

// fee earner browses Microsoft, opens a PDF, bills time
await signIn(p, 'fee_earner');
await click('[data-act=source][data-id=microsoft]');
check('root lists a folder and a Word file', (await text('#doclist')).includes('Contracts') && (await text('#doclist')).includes('Mutual NDA.docx'));
check('private file not listed', !(await text('#doclist')).includes('Private'));
await click('[data-act=precFolder]');
await click('[data-act=precOpen]');
await p.waitForSelector('#viewer canvas', { timeout: 15000 });
check('precedent renders in the viewer', true);
await p.select('[data-draft=matter_id]', await p.$eval('[data-draft=matter_id] option:not([value=""])', (o) => o.value)); await wait(300);
await click('[data-act=start]'); await wait(1500);
await click('[data-act=stop]'); await wait(800);
await click('nav [data-tab=logs]');
check('log shows the precedent', (await text('#logs')).includes('Precedent: Supply agreement.pdf'));

// outside the root is refused by the API
const status = await p.evaluate(async () => (await fetch('/api/precedents/microsoft/file?item=OUT01')).status);
check('item outside the folder is 403', status === 403);

// Google
await click('nav [data-tab=docs]');
await click('[data-act=source][data-id=google]');
check('google root lists folder and pdf', (await text('#doclist')).includes('Letters') && (await text('#doclist')).includes('Standard terms.pdf'));
check('Excel file in Drive is greyed out', await p.$eval('#doclist', (d) => [...d.querySelectorAll('span.doc')].some((s) => s.textContent.includes('Budget.xlsx'))));
await click('[data-act=precFolder]');
await click('[data-act=precOpen]');
await p.waitForSelector('#viewer canvas', { timeout: 15000 });
check('google doc renders', true);

// fee earner cannot set a root
const put = await p.evaluate(async () => {
  const { csrf } = await (await fetch('/api/me')).json();
  return (await fetch('/api/precedents/google/root', { method: 'PUT', headers: { 'x-csrf-token': csrf, 'content-type': 'application/json' }, body: JSON.stringify({ link: 'GROOT1234', reason: 'nope' }) })).status;
});
check('fee-earner cannot change the folder', put === 403);
console.log('errors:', JSON.stringify(errs));
if (errs.length) process.exitCode = 1;
await p.screenshot({ path: (process.env.SHOT_DIR || '/tmp') + '/precedents.png' });
await b.close();
