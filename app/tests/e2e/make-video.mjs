// Renders docs/marketing/video.html to MP4, frame by frame (deterministic). Usage: node make-video.mjs <1|2|3> [outdir]
// Needs Google Chrome and ffmpeg. No sound: the videos carry captions only.
import puppeteer from 'puppeteer-core';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';
const n = process.argv[2] || '1';
const out = process.argv[3] || fileURLToPath(new URL('../../../docs/marketing', import.meta.url));
const page = fileURLToPath(new URL('../../../docs/marketing/video.html', import.meta.url));
const FPS = 30;
const b = await puppeteer.launch({ executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new', args: ['--allow-file-access-from-files'] });
const p = await b.newPage();
await p.setViewport({ width: 1920, height: 1080 });
await p.goto(`file://${page}?v=${n}`);
await p.evaluate(() => Promise.all([...document.images].map((i) => i.decode())));
const total = await p.evaluate(() => window.TOTAL);
const name = await p.evaluate((n) => ({ 1: 'timer-to-invoice', 2: 'many-firms-one-system', 3: 'five-reports' })[n], n);
const dir = mkdtempSync(`${tmpdir()}/vid-`);
const frames = Math.round(total * FPS);
for (let f = 0; f < frames; f++) {
  await p.evaluate((t) => window.seek(t), f / FPS);
  await p.screenshot({ path: `${dir}/${String(f).padStart(5, '0')}.jpg`, type: 'jpeg', quality: 92 });
}
await b.close();
const file = `${out}/${name}.mp4`;
execFileSync('ffmpeg', ['-y', '-loglevel', 'error', '-framerate', String(FPS), '-i', `${dir}/%05d.jpg`, '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-crf', '18', '-movflags', '+faststart', file]);
rmSync(dir, { recursive: true });
console.log(`${file}: ${total}s, ${frames} frames`);
