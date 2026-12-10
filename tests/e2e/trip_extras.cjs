const { chromium } = require('playwright');
const { BASE, SHOTS, MAIL, STORAGE_KEYS, OUT, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const fs = require('fs');
const { execSync } = require('child_process');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);
const day = n => { const d = new Date(Date.now() + n * 86400000); return d.toISOString().slice(0, 10); };
// The trip uses Asia/Manila (UTC+8, no DST): its "today" can be a day ahead of UTC.
const manilaToday = new Date(Date.now() + 8 * 3600000).toISOString().slice(0, 10);
const daysUntil = d => Math.round((Date.parse(d) - Date.parse(manilaToday)) / 86400000);
const startsIn = n => (n === 1 ? 'Starts tomorrow' : 'Starts in ' + n + ' days');
const expectedCountdown = startsIn(daysUntil(day(3)));
const hash = passwordHash();

(async () => {
  // Fixtures: owner A, viewer B, outsider C, one trip starting in 3 days
  for (const [n, e] of [['Ana Owner', 'a@example.com'], ['Ben Viewer', 'b@example.com'], ['Cy Outsider', 'c@example.com']])
    sql(`INSERT INTO users (name,email,password_hash,email_verified_at,role) VALUES ('${n}','${e}','${hash}',UTC_TIMESTAMP(),'customer')`);
  const A = sql(`SELECT id FROM users WHERE email='a@example.com'`), B = sql(`SELECT id FROM users WHERE email='b@example.com'`);
  sql(`INSERT INTO trips (user_id,name,destination,start_date,end_date,status,budget_currency,budget_amount,time_zone) VALUES (${A},'Tokyo spring','Tokyo, Japan','${day(3)}','${day(6)}','planning','PHP',50000,'Asia/Manila')`);
  const T = sql(`SELECT id FROM trips WHERE name='Tokyo spring'`);
  sql(`INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (${T},${A},'owner'),(${T},${B},'viewer')`);
  sql(`INSERT INTO itinerary_items (trip_id,item_date,item_time,end_time,title,location,notes,estimated_cost) VALUES (${T},'${day(3)}','09:00','10:30','Tsukiji, breakfast','Chuo City','Line 1\\nLine 2',3000),(${T},'${day(4)}',NULL,NULL,'Free day',NULL,NULL,NULL)`);

  const b = await chromium.launch();
  // Google's sign-in script is never loaded in tests.
  const _newContext = b.newContext.bind(b);
  b.newContext = async (o) => { const ctx = await _newContext(o); await ctx.route(/accounts\.google\.com/, r => r.abort()); return ctx; };
  const errors = [];
  const login = async (email) => {
    const ctx = await b.newContext(); await ctx.route(/accounts\.google/, r => r.abort());
    await ctx.route(/geocoding-api\.open-meteo\.com/, r => r.fulfill({ json: { results: [{ name: 'Tokyo', admin1: 'Tokyo', country: 'Japan', country_code: 'JP', latitude: 35.68, longitude: 139.69 }] }, headers: { 'access-control-allow-origin': '*' } }));
    await ctx.route(/^https:\/\/api\.open-meteo\.com/, r => { const t = [...Array(16)].map((_, i) => day(i)); r.fulfill({ json: { daily: { time: t, weather_code: t.map((_, i) => [0, 3, 61, 95][i % 4]), temperature_2m_max: t.map(() => 18.4), temperature_2m_min: t.map(() => 9.6), precipitation_probability_max: t.map(() => 40) } }, headers: { 'access-control-allow-origin': '*' } }); });
    await ctx.route(/api\.frankfurter\.dev/, r => r.request().url().includes('base=VND') ? r.fulfill({ status: 404, json: { message: 'not found' }, headers: { 'access-control-allow-origin': '*' } }) : r.fulfill({ json: { base: 'PHP', date: '2026-12-03', rates: { USD: 0.017, JPY: 2.6, EUR: 0.016 } }, headers: { 'access-control-allow-origin': '*' } }));
    await ctx.route(/open\.er-api\.com/, r => r.fulfill({ json: r.request().url().endsWith('/VND') ? { result: 'success', rates: { PHP: 0.0023, USD: 0.00004 } } : { result: 'success', rates: { VND: 430, TWD: 0.55, AED: 0.063, USD: 0.0171 } }, headers: { 'access-control-allow-origin': '*' } }));
    const p = await ctx.newPage(); p.on('pageerror', e => errors.push(email + ': ' + e.message));
    await p.goto(BASE + '/auth/login.php'); await p.fill('#email', email); await p.fill('#password', 'pass1234');
    await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
    return p;
  };

  const a = await login('a@example.com');
  ok((await a.locator('.journey-countdown').first().innerText()) === expectedCountdown, 'dashboard card countdown');
  await a.goto(`${BASE}/customer/trips/view.php?id=${T}`);
  ok((await a.locator('.trip-hero-facts').innerText()).includes(expectedCountdown), 'trip hero countdown');
  ok(await a.locator('a[href^="/customer/trips/calendar.php"]').isVisible() && await a.locator('a[href^="/customer/trips/print.php"]').isVisible(), 'calendar + print links');
  await a.waitForSelector('#trip-weather:not([hidden])', { timeout: 5000 }).catch(() => {});
  ok(await a.locator('#trip-weather').isVisible(), 'weather section shown for upcoming trip');
  ok(await a.locator('.trip-weather-days li').count() === 4, 'weather limited to 4 trip days: ' + await a.locator('.trip-weather-days li').count());
  await a.waitForSelector('.currency-convert:not([hidden])', { timeout: 5000 }).catch(() => {});
  ok(await a.locator('.currency-convert').isVisible(), 'currency converter shown');
  await a.selectOption('#convert-to', 'USD');
  const conv = await a.locator('.currency-convert-results').innerText();
  ok(await a.locator('#convert-to option[value=VND]').count() === 1, 'VND offered via fallback');
  ok((await a.locator('.currency-convert-note').innerText()).includes('Rates By Exchange Rate API'), 'fallback attribution shown');
  ok(conv.includes('850') && conv.includes('Total budget'), 'budget converted (50000 PHP * 0.017 = $850): ' + conv.replace(/\n/g, ' '));
  await a.screenshot({ path: SHOTS + '/trip-extras.png', fullPage: true });

  const ics = await a.request.get(`${BASE}/customer/trips/calendar.php?id=${T}`);
  const icsText = await ics.text();
  ok(ics.headers()['content-type'].startsWith('text/calendar'), 'ics content type');
  ok((icsText.match(/BEGIN:VEVENT/g) || []).length === 3, 'ics has trip + 2 activities');
  ok(icsText.includes('DTSTART:' + day(3).replace(/-/g, '') + 'T010000Z') && icsText.includes('T023000Z'), '09:00-10:30 Manila converted to 01:00-02:30Z');
  ok(icsText.includes('SUMMARY:Tsukiji\\, breakfast') && icsText.includes('DESCRIPTION:Line 1\\nLine 2'), 'ics text escaped');
  ok(icsText.includes('DTSTART;VALUE=DATE:' + day(4).replace(/-/g, '')), 'untimed activity is all-day');
  ok(/\r\n/.test(icsText), 'ics uses CRLF');

  await a.goto(`${BASE}/customer/trips/print.php?id=${T}`);
  ok((await a.locator('.print-sheet').innerText()).includes('Tsukiji, breakfast') && await a.locator('#print-button').isVisible(), 'print page renders');
  await a.screenshot({ path: SHOTS + '/print.png', fullPage: true });

  // Packing as owner
  await a.goto(`${BASE}/customer/trips/packing.php?id=${T}`);
  const add = a.locator('form.packing-add button[type=submit]');
  ok(await add.isDisabled(), 'packing add disabled when empty');
  await a.fill('#label', 'Passport'); await a.selectOption('#assignee_id', B); await add.click(); await a.waitForLoadState();
  await a.fill('#label', 'Charger'); await a.locator('form.packing-add button[type=submit]').click(); await a.waitForLoadState();
  ok(await a.locator('.packing-list li').count() === 2, 'two packing items added');
  ok((await a.locator('.packing-list li').first().innerText()).includes('Ben Viewer'), 'assignee shown');
  await a.locator('.packing-list li', { hasText: 'Charger' }).locator('.packing-check').click(); await a.waitForLoadState();
  ok((await a.locator('.packing-progress').innerText()).includes('1 of 2'), 'owner ticked an item');
  await a.screenshot({ path: SHOTS + '/packing.png', fullPage: true });

  // Viewer B
  const bp = await login('b@example.com');
  await bp.goto(`${BASE}/customer/trips/packing.php?id=${T}`);
  ok(await bp.locator('form.packing-add').count() === 0 && await bp.locator('button:has-text("Remove")').count() === 0, 'viewer cannot add/remove');
  ok(await bp.locator('.packing-list li', { hasText: 'Charger' }).locator('button.packing-check').count() === 0, 'viewer cannot tick unassigned item');
  await bp.locator('.packing-list li', { hasText: 'Passport' }).locator('.packing-check').click(); await bp.waitForLoadState();
  ok(sql(`SELECT packed_by FROM trip_packing_items WHERE label='Passport'`) === B, 'assignee can tick own item');
  const csrf = await bp.locator('input[name=csrf_token]').first().inputValue();
  const forged = await bp.request.post(`${BASE}/customer/trips/packing_action.php`, { form: { csrf_token: csrf, trip_id: T, action: 'add', label: 'Hack' } });
  ok(forged.status() === 403, 'viewer forged add refused (403)');
  await bp.goto(`${BASE}/customer/trips/view.php?id=${T}`);
  ok((await bp.locator('.duplicate-form button[type=submit]').innerText()) === 'Save a copy for myself', 'viewer sees copy form');
  await bp.fill('#duplicate-start', day(40)); await bp.locator('.duplicate-form button[type=submit]').click(); await bp.waitForLoadState();
  const bCopy = (bp.url().match(/id=(\d+)/) || [])[1];
  ok(bCopy && sql(`SELECT user_id FROM trips WHERE id=${bCopy}`) === B && sql(`SELECT COUNT(*) FROM trip_memberships WHERE trip_id=${bCopy}`) === '1', 'viewer copy is their own private trip');
  ok(sql(`SELECT user_id FROM trips WHERE id=${T}`) === A, 'original trip unchanged');

  // Outsider C
  const cp = await login('c@example.com');
  for (const path of ['packing.php', 'calendar.php', 'print.php']) {
    ok((await cp.request.get(`${BASE}/customer/trips/${path}?id=${T}`)).status() === 404, `outsider gets 404 on ${path}`);
  }

  // Duplicate as owner
  await a.goto(`${BASE}/customer/trips/view.php?id=${T}`);
  const dup = a.locator('.duplicate-form button[type=submit]');
  ok(await dup.isDisabled(), 'duplicate disabled until date chosen');
  await a.fill('#duplicate-start', day(30)); await dup.click(); await a.waitForLoadState();
  const newId = (a.url().match(/id=(\d+)/) || [])[1];
  ok(newId && newId !== T, 'duplicate opened new trip');
  ok((await a.locator('.notice-success').first().innerText()).includes('2 activities'), 'duplicate notice');
  ok(sql(`SELECT CONCAT(start_date,'/',end_date,'/',status,'/',name) FROM trips WHERE id=${newId}`) === `${day(30)}/${day(33)}/planning/Copy of Tokyo spring`, 'new trip dates shifted');
  ok(sql(`SELECT GROUP_CONCAT(item_date ORDER BY item_date) FROM itinerary_items WHERE trip_id=${newId}`) === `${day(30)},${day(31)}`, 'activities shifted');
  ok(sql(`SELECT COUNT(*) FROM trip_packing_items WHERE trip_id=${newId} AND packed_at IS NULL AND assignee_id IS NULL`) === '2', 'packing copied unpacked/unassigned');
  ok(sql(`SELECT COUNT(*) FROM trip_memberships WHERE trip_id=${newId}`) === '1', 'members not copied');

  // Trip budgeted in VND: ECB has no VND, fallback supplies all rates
  sql(`INSERT INTO trips (user_id,name,destination,start_date,end_date,status,budget_currency,budget_amount,time_zone) VALUES (${A},'Hanoi','Hanoi, Vietnam','${day(60)}','${day(63)}','planning','VND',10000000,'Asia/Ho_Chi_Minh')`);
  const V = sql(`SELECT id FROM trips WHERE name='Hanoi'`);
  sql(`INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (${V},${A},'owner')`);
  await a.goto(`${BASE}/customer/trips/view.php?id=${V}`);
  await a.waitForSelector('.currency-convert:not([hidden])', { timeout: 5000 }).catch(() => {});
  ok(await a.locator('.currency-convert').isVisible(), 'VND trip still gets converter');
  await a.selectOption('#convert-to', 'PHP');
  ok((await a.locator('.currency-convert-results').innerText()).includes('23,000'), 'VND budget converted to PHP');
  ok(!(await a.locator('#trip-weather').isVisible()), 'no weather for trip 60 days away');

  // Remove item
  await a.goto(`${BASE}/customer/trips/packing.php?id=${T}`);
  await a.locator('.packing-list li', { hasText: 'Charger' }).locator('button:has-text("Remove")').click(); await a.waitForLoadState();
  ok(await a.locator('.packing-list li').count() === 1, 'owner removed item');

  // Demo + landing
  const g = await b.newContext({ viewport: { width: 390, height: 844 } });
  const gp = await g.newPage(); gp.on('pageerror', e => errors.push('guest: ' + e.message));
  await gp.goto(BASE + '/public/index.php');
  await gp.click('.landing-cta-row a[href="/public/demo.php"]'); await gp.waitForLoadState();
  ok((await gp.locator('h1').innerText()) === 'A long weekend in Tokyo' && await gp.locator('.demo-banner').isVisible(), 'demo page from landing');
  ok(!(await gp.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)), 'demo no horizontal scroll on phone');
  await gp.screenshot({ path: SHOTS + '/demo-mobile.png', fullPage: true });
  const gd = await (await b.newContext({ viewport: { width: 1280, height: 900 } })).newPage();
  await gd.goto(BASE + '/public/demo.php'); await gd.screenshot({ path: SHOTS + '/demo-desktop.png', fullPage: true });

  ok(errors.length === 0, 'no page JS errors: ' + errors.join(' | '));
  console.log(results.join('\n'));
  await b.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
