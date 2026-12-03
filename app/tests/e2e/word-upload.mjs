// Uploads a .docx through the form (DOCX_FILE, made by run.sh) and checks it renders in the viewer as a converted PDF.
import puppeteer from 'puppeteer-core';
import { signIn } from './lib.mjs';
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new' });
const p = await b.newPage();
await p.setViewport({ width: 1400, height: 850 });
const errs = [];
p.on('pageerror', (e) => errs.push('pageerror: ' + e.message));
p.on('console', (m) => { if (m.type() === 'error' && !/401/.test(m.text())) errs.push('console: ' + m.text()); });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
await p.goto((process.env.BASE_URL || 'http://127.0.0.1:8097') + '/');
await signIn(p, 'billing_admin');
await p.type('form[data-form=upload] [name=title]', 'Word engagement letter');
await (await p.$('form[data-form=upload] input[type=file]')).uploadFile(process.env.DOCX_FILE);
await p.click('form[data-form=upload] button.primary'); await wait(8000);
const row = await p.$$eval('[data-act=openDoc]', (b) => b.find((x) => x.textContent === 'Word engagement letter') ? true : false);
console.log(row ? 'ok   docx uploaded and listed' : 'FAIL docx not listed');
if (row) {
  await p.evaluate(() => [...document.querySelectorAll('[data-act=openDoc]')].find((x) => x.textContent === 'Word engagement letter').click());
  await p.waitForSelector('#viewer canvas', { timeout: 15000 });
  console.log('ok   converted PDF renders in the viewer');
} else process.exitCode = 1;
console.log('errors:', JSON.stringify(errs));
if (errs.length) process.exitCode = 1;
await b.close();
