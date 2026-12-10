const { chromium } = require('playwright');
const { BASE, SHOTS, MAIL, STORAGE_KEYS, OUT, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const { execSync } = require('child_process');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);
// Two tiny PNG fixtures (8x8, red and blue).
const zlib = require('zlib'), fs = require('fs');
const crc = (buf) => { let c, t = []; for (let n = 0; n < 256; n++) { c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } c = 0xffffffff; for (const x of buf) c = t[(c ^ x) & 0xff] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([len, td, c]); };
const png = (rgb) => { const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(8, 0); ihdr.writeUInt32BE(8, 4); ihdr[8] = 8; ihdr[9] = 2; const rows = []; for (let y = 0; y < 8; y++) { rows.push(Buffer.from([0])); for (let x = 0; x < 8; x++) rows.push(Buffer.from(rgb)); } return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(Buffer.concat(rows))), chunk('IEND', Buffer.alloc(0))]); };
fs.writeFileSync(OUT + '/red.png', png([200, 40, 40])); fs.writeFileSync(OUT + '/blue.png', png([40, 40, 200]));
(async () => {
  const hash = passwordHash();
  sql(`INSERT INTO users (name,email,password_hash,email_verified_at,role,profile_picture) VALUES ('Pia','pia@example.com','${hash}',UTC_TIMESTAMP(),'customer','/uploads/profile_pictures/lost_in_deploy.png'),('Other','o@example.com','${hash}',UTC_TIMESTAMP(),'customer',NULL)`);
  const b = await chromium.launch();
  // Google's sign-in script is never loaded in tests.
  const _newContext = b.newContext.bind(b);
  b.newContext = async (o) => { const ctx = await _newContext(o); await ctx.route(/accounts\.google\.com/, r => r.abort()); return ctx; }; const c = await b.newContext(); await c.route(/google/, r => r.abort()); const p = await c.newPage();
  await p.goto(BASE + '/auth/login.php'); await p.fill('#email', 'pia@example.com'); await p.fill('#password', 'pass1234');
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
  await p.goto(BASE + '/profile.php');
  ok(await p.locator('.profile-picture-placeholder').isVisible(), 'lost legacy file shows placeholder, not broken image');
  await p.setInputFiles('#profile_picture', OUT + '/red.png'); await p.locator('form[action="/profile.php"] button[type=submit]').click(); await p.waitForLoadState();
  const v1 = sql(`SELECT profile_picture FROM users WHERE email='pia@example.com'`);
  ok(/^storage:[a-f0-9]{64}:png$/.test(v1), 'picture stored in private storage: ' + v1);
  const src = await p.locator('.profile-picture-img').getAttribute('src');
  ok(src && src.startsWith('/account/avatar.php'), 'img served through avatar endpoint');
  const r = await p.request.get(BASE + src);
  ok(r.status() === 200 && r.headers()['content-type'] === 'image/png', 'avatar endpoint returns the PNG');
  ok(await p.evaluate(() => document.querySelector('.profile-picture-img').naturalWidth) === 8, 'image renders');
  await p.setInputFiles('#profile_picture', OUT + '/blue.png'); await p.locator('form[action="/profile.php"] button[type=submit]').click(); await p.waitForLoadState();
  const v2 = sql(`SELECT profile_picture FROM users WHERE email='pia@example.com'`);
  ok(v2 !== v1, 'replacement stored under a new key');
  const remaining = require('fs').readFileSync(STORAGE_KEYS, 'utf8');
  ok(!remaining.includes(v1.split(':')[1]) && remaining.includes(v2.split(':')[1]), 'old object deleted from storage');
  // Another user cannot see Pia's picture
  const c2 = await b.newContext(); await c2.route(/google/, r => r.abort()); const o = await c2.newPage();
  await o.goto(BASE + '/auth/login.php'); await o.fill('#email', 'o@example.com'); await o.fill('#password', 'pass1234');
  await solveCaptcha(o); await o.click('form[action="/auth/login.php"] button[type=submit]'); await o.waitForLoadState();
  ok((await o.request.get(BASE + '/account/avatar.php')).status() === 404, 'other user gets 404 (no picture of their own)');
  ok((await (await b.newContext()).request.get(BASE + '/account/avatar.php', { maxRedirects: 0 })).status() === 302, 'guest redirected to sign-in');
  console.log(results.join('\n')); await b.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
