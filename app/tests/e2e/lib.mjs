import { createHmac } from 'node:crypto';
// Sign in through the real login form. role: partner | billing_admin | fee_earner (demo users; password = username + "_password").
const USERS = { partner: 'demo_admin', billing_admin: 'demo_billing', fee_earner: 'demo_fee_earner' };
export async function signIn(p, role) {
  await p.waitForFunction(() => document.body.classList.contains('anon') || document.querySelector('#who').textContent);
  if (!(await p.evaluate(() => document.body.classList.contains('anon')))) {
    await p.click('#logout');
    await p.waitForFunction(() => document.body.classList.contains('anon'));
  }
  const name = USERS[role];
  await p.type('#loginform [name=username]', name);
  await p.type('#loginform [name=password]', name + '_password');
  await p.click('#loginform button');
  await p.waitForFunction(() => !document.body.classList.contains('anon'));
  await new Promise((r) => setTimeout(r, 900));
}

// One-time code for the platform operator (RFC 6238), from the secret printed by scripts/operator-create.php.
export function totp(secret, now = Date.now() / 1000) {
  const A = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  const bits = [...secret].map((c) => A.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(now / 30)));
  const h = createHmac('sha1', key).update(counter).digest();
  const o = h[19] & 15;
  const n = ((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3];
  return String(n % 1000000).padStart(6, '0');
}
