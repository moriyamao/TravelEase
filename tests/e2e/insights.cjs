const { chromium } = require('playwright');
const { BASE, SHOTS, MAIL, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const fs = require('fs');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);
// A normal desktop browser string: headless Chromium's own string is skipped as a bot.
const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
const count = ev => Number(sql(`SELECT COALESCE(SUM(count),0) FROM funnel_daily WHERE event='${ev}'`));
const mails = () => fs.readFileSync(MAIL, 'utf8').trim().split('\n').filter(Boolean).map(JSON.parse);

(async () => {
  const b = await chromium.launch();
  const ctx = async (extra = {}) => { const c = await b.newContext({ userAgent: UA, ...extra }); await c.route(/accounts\.google\.com/, r => r.abort()); return c; };
  const errors = [];

  // Funnel: views from a browser count, bots do not
  const guest = await (await ctx()).newPage(); guest.on('pageerror', e => errors.push(e.message));
  await guest.goto(BASE + '/public/index.php'); await guest.goto(BASE + '/public/demo.php');
  ok(count('landing_view') === 1 && count('demo_view') === 1, 'landing and demo views counted');
  const bot = await (await b.newContext({ userAgent: 'Googlebot/2.1' })).newPage();
  await bot.goto(BASE + '/public/index.php');
  ok(count('landing_view') === 1, 'bot view not counted');

  // Sign up + verify + first trip, signing in "from" a public IP
  const c = await ctx({ extraHTTPHeaders: { 'X-Forwarded-For': '8.8.8.8, 10.0.0.1' } });
  const p = await c.newPage(); p.on('pageerror', e => errors.push(e.message));
  await p.goto(BASE + '/auth/register.php');
  await p.fill('#name', 'Lia Cruz'); await p.fill('#email', 'lia@example.com'); await p.fill('#password', 'Trip2026go'); await p.fill('#confirm_password', 'Trip2026go');
  await solveCaptcha(p);
  await p.click('form[action="/auth/register.php"] button[type=submit]'); await p.waitForLoadState();
  ok(count('signup') === 1, 'signup counted');
  const link = mails().reverse()[0].textContent.match(/http\S+token=[a-f0-9]{64}/)[0];
  await p.goto(link); await p.goto(link);
  ok(count('email_verified') === 1, 'verification counted once (second open not counted)');

  await p.goto(BASE + '/auth/login.php');
  await p.fill('#email', 'lia@example.com'); await p.fill('#password', 'wrongpass9');
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
  await p.fill('#password', 'Trip2026go');
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
  const ev = sql(`SELECT GROUP_CONCAT(CONCAT(outcome,'|',ip_address,'|',ip_verified) ORDER BY id) FROM login_events`);
  ok(ev === 'wrong_password|8.8.8.8|0,success|8.8.8.8|0', 'sign-ins recorded with reported IP: ' + ev);

  // Onboarding
  ok((await p.locator('#getting-started .eyebrow').textContent()).includes('0 of 3'), 'new user sees getting started 0 of 3');
  await p.screenshot({ path: SHOTS + '/onboarding.png' });
  await p.click('#getting-started a[href="/customer/trips/create.php"]'); await p.waitForLoadState();
  await p.fill('#destination', 'Bohol'); await p.fill('#name', 'Bohol trip');
  const d = n => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);
  await p.fill('#start_date', d(20)); await p.fill('#end_date', d(22)); await p.fill('#budget_amount', '15000');
  await p.click('button[value=skip]'); await p.waitForLoadState(); await p.click('button[value=create]'); await p.waitForLoadState();
  ok(count('first_trip') === 1, 'first trip counted');
  await p.goto(BASE + '/customer/dashboard.php');
  ok((await p.locator('#getting-started .eyebrow').textContent()).includes('1 of 3'), 'getting started shows 1 of 3');
  await p.click('[data-onboarding-hide]');
  await p.reload();
  ok(!(await p.locator('#getting-started').isVisible()), 'hidden after Hide, stays hidden');

  // Profile sign-in activity with location
  await p.goto(BASE + '/profile.php#signin-activity');
  const act = await p.locator('#signin-activity').innerText();
  ok(act.includes('Mountain View, California, United States') && act.includes('8.8.8.8 (reported)'), 'profile shows location and reported IP');
  ok(act.includes('Wrong password') && act.includes('Chrome on Linux'), 'profile shows failed attempt and device');
  ok(sql(`SELECT city FROM ip_locations WHERE ip_address='8.8.8.8'`) === 'Mountain View', 'location cached');
  await p.screenshot({ path: SHOTS + '/signin-activity.png', fullPage: false });

  // Export includes history
  const exp = await p.request.post(BASE + '/account/export.php', { form: { csrf_token: await p.locator('input[name=csrf_token]').first().inputValue() } });
  const json = JSON.parse(await exp.text());
  ok(Array.isArray(json.sign_in_history) && json.sign_in_history.length === 2, 'data export includes sign-in history');

  // A customer cannot use the admin API
  ok((await p.request.get(BASE + '/admin/api/login_events.php?user_id=1')).status() === 403, 'customer gets 403 from admin API');
  ok((await (await b.newContext()).request.get(BASE + '/admin/api/login_events.php?user_id=1')).status() === 401, 'guest gets 401 from admin API');

  // Admin insights
  sql(`INSERT INTO users (name,email,password_hash,email_verified_at,role) VALUES ('Ada Admin','admin@example.com','${passwordHash()}',UTC_TIMESTAMP(),'admin')`);
  const a = await (await ctx()).newPage(); a.on('pageerror', e => errors.push(e.message));
  await a.goto(BASE + '/auth/login.php'); await a.fill('#email', 'admin@example.com'); await a.fill('#password', 'pass1234');
  await solveCaptcha(a); await a.click('form[action="/auth/login.php"] button[type=submit]'); await a.waitForLoadState();
  await a.click('a[href="/admin/insights.php"]'); await a.waitForLoadState();
  const counts = await a.locator('.funnel-count').allInnerTexts();
  ok(counts.join(',') === '1,1,1,1,1', 'funnel totals shown: ' + counts.join(','));
  await a.fill('#lookup-email', 'lia@example.com'); await a.click('.insights-lookup button'); await a.waitForLoadState();
  const table = await a.locator('table').last().innerText();
  ok(table.includes('Mountain View') && table.includes('Wrong password'), 'admin sees sign-in history');
  await a.screenshot({ path: SHOTS + '/insights.png', fullPage: true });
  const liaId = sql(`SELECT id FROM users WHERE email='lia@example.com'`);
  const api = await a.request.get(`${BASE}/admin/api/login_events.php?user_id=${liaId}`);
  const data = await api.json();
  ok(api.status() === 200 && data.events.length === 2 && data.events[0].location === 'Mountain View, California, United States' && data.events[0].ip_verified === false, 'admin JSON API returns events with location');
  const adminRow = await a.request.get(`${BASE}/admin/api/login_events.php?user_id=${sql(`SELECT id FROM users WHERE email='admin@example.com'`)}`);
  ok((await adminRow.json()).events[0].location === 'local network', 'local IP labelled local network, not looked up');

  ok(errors.length === 0, 'no page JS errors: ' + errors.join(' | '));
  console.log(results.join('\n')); await b.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
