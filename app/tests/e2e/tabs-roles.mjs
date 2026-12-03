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
await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8097') + '/');
await p.waitForSelector('#loginform', { visible: true });
await p.type('#loginform [name=username]', 'demo_admin'); await p.type('#loginform [name=password]', 'wrong');
await p.click('#loginform button'); await wait(1000);
console.log('wrong password message:', await p.$eval('#loginerr', (x) => x.textContent));
await p.evaluate(() => document.getElementById('loginform').reset());
const users = [['partner', 'Anke partner'], ['billing_admin', 'Pieter billing'], ['fee_earner', 'Thandi fee earner']];
for (const [role, name] of users) {
  await signIn(p, role);
  const tabs = await p.$$eval('nav [data-tab]', (t) => t.filter((x) => x.offsetParent).map((x) => x.dataset.tab));
  console.log(name, 'tabs:', tabs.join(','));
  for (const t of tabs) {
    errs.length = 0;
    await p.click(`nav [data-tab=${t}]`); await wait(700);
    const toast = await p.evaluate(() => document.querySelector('#toast')?.style.display === 'block' ? document.querySelector('#toast').textContent : '');
    const len = await p.evaluate((t) => document.getElementById(t).innerText.length, t);
    console.log('  ', t, 'text', len, toast ? 'TOAST: ' + toast : '', errs.length ? JSON.stringify(errs) : 'clean');
    await p.screenshot({ path: (process.env.SHOT_DIR || '/tmp') + `/tab-${name.split(' ')[0]}-${t}.png` });
  }
  if (tabs.includes('help')) {
    await p.click('nav [data-tab=help]'); await wait(300);
    await p.type('#helpq', 'round'); await wait(500);
    console.log('   help hits for "round":', await p.$$eval('#help details', (d) => d.length), 'unreplaced tokens:', await p.evaluate(() => document.getElementById('help').innerText.includes('{{')));
  }
}
await signIn(p, 'fee_earner');
await p.click('nav [data-tab=docs]'); await wait(300);
await p.click('[data-act=openDoc]'); await wait(1500);
await p.click('[data-act=start]'); await wait(1500);
await p.click('nav [data-tab=help]'); await wait(1200);
console.log('top clock on Help tab:', await p.$eval('#topclock', (c) => c.offsetParent ? c.textContent : 'hidden'));
await p.click('nav [data-tab=docs]'); await wait(300);
await p.click('[data-act=stop]'); await wait(1500);
console.log('top clock after stop:', await p.$eval('#topclock', (c) => c.offsetParent ? c.textContent : 'hidden'));
await b.close();
