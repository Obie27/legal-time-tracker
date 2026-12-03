import puppeteer from 'puppeteer-core';
import { signIn } from './lib.mjs';
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new' });
const p = await b.newPage();
await p.setViewport({ width: 1300, height: 1500 });
const errs = [];
p.on('pageerror', (e) => errs.push(e.message));
p.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('404')) errs.push(m.text()); });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8097') + '/');
await signIn(p, 'partner');
await p.click('nav [data-tab=settings]'); await p.click('[data-sub=fees]');
await p.waitForSelector('#f_page');
// change per-page rate, add an activity and a tier, save
await p.$eval('#f_page', (i) => { i.value = '200'; });
await p.click('[data-act=addActivity]');
await p.$eval('#acttable tbody tr:last-child .a-label', (i) => { i.value = 'Court appearance'; });
await p.click('[data-act=addTier]');
await p.$eval('#tiertable tbody tr:last-child', (tr) => {
  tr.querySelector('.t-contracts').value = 20; tr.querySelector('.t-name').value = 'Mega'; tr.querySelector('.t-discount').value = '30%';
  tr.querySelector('.t-rate').value = '1400'; tr.querySelector('.t-months').value = 12;
});
await p.type('#f_reason', 'Demo fee review');
await p.click('[data-act=saveFees]');
await p.waitForFunction(() => document.querySelector('#toast').textContent.startsWith('Fees saved'), { timeout: 5000 });
await wait(600);
console.log('per-page now:', await p.$eval('#f_page', (i) => i.value));
console.log('activities:', await p.$$eval('#acttable tbody tr', (r) => r.length), 'tiers:', await p.$$eval('#tiertable tbody tr', (r) => r.length));
console.log('history:', await p.$eval('#fees .card:last-child', (c) => c.textContent.replace(/\s+/g, ' ').slice(0, 200)));
await p.screenshot({ path: (process.env.SHOT_DIR || '/tmp') + '/fees.png', fullPage: true });
// timer panel now offers the new activity
await p.click('nav [data-tab=docs]');
await wait(400);
console.log('new activity on timer:', await p.$$eval('[data-draft=activity] option', (o) => o.some((x) => x.textContent === 'Court appearance')));
console.log('errors:', JSON.stringify(errs));
await b.close();
