// Both themes: toggle works, is remembered, and every tab renders. Screenshots go to $SHOT_DIR (default /tmp).
import puppeteer from 'puppeteer-core';
import { signIn } from './lib.mjs';
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new' });
const p = await b.newPage();
await p.setViewport({ width: 1400, height: 850 });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const check = (label, ok) => { console.log(ok ? 'ok  ' : 'FAIL', label); if (!ok) process.exitCode = 1; };
const dir = process.env.SHOT_DIR || '/tmp';
const theme = () => p.evaluate(() => document.documentElement.dataset.theme);
await p.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'dark' }]);
await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8097') + '/');
await p.waitForSelector('#loginform', { visible: true });
check('follows the system (dark) on first visit', (await theme()) === 'dark');
await p.screenshot({ path: `${dir}/login-dark.png` });
await p.click('#theme'); await wait(200);
check('toggle switches to light', (await theme()) === 'light');
await p.screenshot({ path: `${dir}/login-light.png` });
await p.reload(); await p.waitForSelector('#loginform', { visible: true });
check('choice is remembered over the system setting', (await theme()) === 'light');
await signIn(p, 'partner');
for (const mode of ['light', 'dark']) {
  if ((await theme()) !== mode) await p.click('#theme');
  for (const tab of ['docs', 'logs', 'billing', 'settings', 'help']) {
    await p.click(`nav [data-tab=${tab}]`); await wait(600);
    await p.screenshot({ path: `${dir}/${mode}-${tab}.png` });
  }
  await p.click('nav [data-tab=docs]'); await p.click('[data-act=openDoc]'); await wait(1500);
  await p.screenshot({ path: `${dir}/${mode}-viewer.png` });
}
await b.close();
