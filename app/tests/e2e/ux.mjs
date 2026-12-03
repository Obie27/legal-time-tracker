import puppeteer from 'puppeteer-core';
import { signIn } from './lib.mjs';
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new' });
const p = await b.newPage();
await p.setViewport({ width: 1400, height: 850 });
const errs = [];
p.on('pageerror', (e) => errs.push('pageerror: ' + e.message));
p.on('console', (m) => { if (m.type() === 'error') errs.push('console: ' + m.text()); });
p.on('response', (r) => { if (r.status() >= 400) errs.push(`HTTP ${r.status()} ${r.url()}`); });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const text = (s) => p.$eval(s, (x) => x.innerText);
await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8097') + '/');
// fee earner: log some time via Alt+T
await signIn(p, 'fee_earner');
await p.click('[data-act=openDoc]'); await wait(1500);
await p.keyboard.down('Alt'); await p.keyboard.press('KeyT'); await p.keyboard.up('Alt'); await wait(2500);
console.log('alt+T started:', await p.$eval('#topclock', (c) => !!c.offsetParent));
await p.keyboard.down('Alt'); await p.keyboard.press('KeyT'); await p.keyboard.up('Alt'); await wait(1500);
console.log('alt+T stopped:', await p.$eval('#topclock', (c) => !c.offsetParent));
await p.click('nav [data-tab=logs]'); await wait(800);
console.log('logs summary:', (await text('#logs')).split('\n').slice(0, 4).join(' | '));
await p.click('#logs [data-act=helpFor]'); await wait(400);
console.log('? modal:', (await text('#dlg')).slice(0, 80));
await p.keyboard.press('Escape'); await wait(300);
// admin: billing tooltip, approve, void text
await signIn(p, 'billing_admin');
await p.click('nav [data-tab=billing]'); await wait(1000);
console.log('why-price:', await p.$$eval('#cards td[title]', (t) => t.map((x) => x.title).slice(0, 2)));
const approve = await p.$('[data-act=approve]:not(:disabled)');
if (approve) {
  await approve.click(); await wait(1200);
  const v = await p.$('[data-act=voidInvoice]');
  if (v) { await v.click(); await wait(600); console.log('void modal:', (await text('#dlg')).slice(0, 200)); await p.keyboard.press('Escape'); }
} else console.log('approve not available');
await p.screenshot({ path: (process.env.SHOT_DIR || '/tmp') + '/ux-billing.png' });
for (const t of ['fees', 'setup']) { await p.click('nav [data-tab=settings]'); await p.click(`[data-sub=${t}]`); await wait(700); await p.click(`#${t} [data-act=helpFor]`); await wait(300); console.log(t, '? modal:', (await text('#dlg')).slice(0, 50)); await p.keyboard.press('Escape'); await wait(200); }
console.log('errors:', JSON.stringify(errs));
await b.close();
