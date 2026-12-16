// Part B UI updates: glass header, dark mode, calendar, live map hook,
// avatar crop, sign-in "Load more", 5-minute idle default, cost ranges,
// asterisk-only labels, AI place details, categories, trip purpose,
// recommend buttons, Google Maps links, feedback explainer, split preview.
const { chromium } = require('playwright');
const fs = require('fs');
const { BASE, OUT, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);

(async () => {
  const hash = passwordHash();
  sql(`INSERT INTO users (id,name,email,password_hash,email_verified_at,role) VALUES
       (1,'Rosa Reyes','rosa@example.com','${hash}',UTC_TIMESTAMP(),'customer'),
       (2,'Ben Santos','ben@example.com','${hash}',UTC_TIMESTAMP(),'customer');
       INSERT INTO trips (id,user_id,name,destination,start_date,end_date,status,time_zone,budget_currency,budget_amount,notes)
         VALUES (1,1,'Palawan Week','El Nido, Palawan, Philippines','2027-05-01','2027-05-05','planning','Asia/Manila','PHP',45000,'Ana''s birthday trip');
       INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (1,1,'owner'),(1,2,'editor');
       INSERT INTO itinerary_items (trip_id,item_date,title,location,estimated_cost,sort_order) VALUES
         (1,'2027-05-02','Island hopping','Big Lagoon',2000,1),(1,'2027-05-03','Souvenirs',NULL,NULL,1);`);
  for (let i = 1; i <= 7; i++) sql(`INSERT INTO login_events (user_id,method,outcome,ip_address,user_agent,created_at) VALUES (1,'password','success','10.0.0.${i}','Mozilla/5.0 Chrome/120', UTC_TIMESTAMP() - INTERVAL ${i} HOUR)`);
  const b = await chromium.launch();
  const errors = [];
  const ctx = await b.newContext({ viewport: { width: 1280, height: 900 } });
  await ctx.route(url => !url.toString().startsWith(BASE), r => r.abort());
  const p = await ctx.newPage(); p.on('pageerror', e => errors.push(e.message));

  // Theme toggle on the sign-in page, remembered across pages
  await p.goto(BASE + '/auth/login.php');
  ok(await p.evaluate(() => document.documentElement.dataset.theme) === 'light', 'light theme by default');
  await p.locator('[data-theme-toggle]').click(); await p.waitForTimeout(700);
  ok(await p.evaluate(() => document.documentElement.dataset.theme) === 'dark', 'theme button switches to dark');
  ok(await p.locator('#google-signin').count() === 0, 'Google area is left out when no client ID is configured (no empty gap)');
  await p.fill('#email', 'rosa@example.com'); await p.fill('#password', 'pass1234');
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
  ok(await p.evaluate(() => document.documentElement.dataset.theme) === 'dark', 'dark theme is remembered after signing in');
  ok(await p.locator('.app-nav [data-theme-toggle]').count() === 1, 'theme button sits in the header');
  await p.locator('[data-theme-toggle]').click(); await p.waitForTimeout(700);

  // Glass header and idle default
  await p.goto(BASE + '/customer/trips/view.php?id=1');
  const blur = await p.evaluate(() => getComputedStyle(document.querySelector('.app-header')).backdropFilter);
  ok(/blur/.test(blur), 'header uses a frosted-glass blur');
  await p.mouse.wheel(0, 600); await p.waitForTimeout(300);
  ok(await p.locator('.app-header.is-scrolled').count() === 1, 'header changes when the page is scrolled');
  ok(await p.locator('script[data-idle]').getAttribute('data-idle') === '300', 'idle sign-out defaults to 5 minutes');

  // Itinerary
  const first = p.locator('.activity').first();
  ok((await first.innerText()).includes('₱1,600.00 – ₱2,400.00'), 'estimate shown as a range (₱2,000 → ₱1,600–₱2,400)');
  ok(/google\.com\/maps\/search/.test(await first.locator('.maps-link').getAttribute('href')), 'activity location links to Google Maps');
  ok((await first.innerText()).includes('Recommend this trip') && (await first.innerText()).includes('recommend this trip'), 'vote buttons read Recommend / Don\'t recommend this trip');
  ok(await p.locator('.feedback-explainer').count() === 1, 'itinerary explains votes and comments');
  ok(await p.locator('.activity').nth(1).locator('.chip').count() === 0, 'activity with no category shows no "Uncategorized" chip');
  ok((await p.locator('.trip-about').innerText()).includes("Ana's birthday trip"), 'About this trip shows the trip purpose');
  ok(!(await p.locator('main').innerText()).includes('(optional)'), 'no "(optional)" labels; asterisks mark required fields');
  await first.locator('form .vote-up').click(); await p.waitForLoadState();
  ok(await p.locator('.activity').first().locator('.vote-up[aria-pressed=true]').count() === 1, 'recommend button records the vote');

  // Calendar on the add-activity date field
  await p.locator('#add-activity > summary').click();
  await p.locator('#item_date').click();
  ok(await p.locator('.cal-pop').isVisible(), 'clicking a date field opens the calendar');
  await p.locator('.cal-pop [data-day="2027-05-03"]').click();
  ok(await p.inputValue('#item_date') === '2027-05-03' && await p.locator('.cal-pop').count() === 0, 'picking a day fills the field and closes the calendar');
  ok(await p.locator('#category + .field-hint, #category ~ .field-hint').first().innerText().then(t => t.includes('Expenses tab')), 'category field explains what categories are for');

  // Date range on Edit trip
  await p.goto(BASE + '/customer/trips/edit.php?id=1');
  await p.locator('#start_date').click();
  await p.locator('.cal-pop [data-day="2027-05-02"]').click();
  ok(await p.locator('.cal-pop').isVisible() && await p.locator('#end_date[aria-expanded=true]').count() === 1, 'range: after the first day the calendar moves on to the last day');
  ok(await p.locator('.cal-pop [data-day="2027-05-01"]').isDisabled(), 'range: days before the first day cannot be picked as the last day');
  await p.locator('.cal-pop [data-day="2027-05-06"]').click();
  ok((await p.locator('.date-range-summary').innerText()).includes('5 days'), 'range summary shows the trip length');
  ok(await p.locator('[data-destination-map][data-for="destination"]').count() === 1, 'edit page has the live destination map');

  // Expenses split preview
  await p.goto(BASE + '/customer/trips/expenses.php?id=1');
  ok(await p.locator('.split-howto li').count() === 3, 'split explains how sharing works');
  await p.fill('#expense-amount', '1500');
  ok((await p.locator('.split-summary').innerText()).includes('split 2 ways') && (await p.locator('.split-each').first().innerText()).includes('750'), 'equal split preview shows each share');
  await p.locator('input[name=split_mode][value=custom]').check();
  await p.fill('#share-1', '1000'); await p.fill('#share-2', '200');
  ok((await p.locator('.split-summary').innerText()).includes('still to assign'), 'custom split preview shows what is left to assign');

  // Profile: avatar crop and sign-in list
  await p.goto(BASE + '/profile.php');
  ok(await p.locator('[data-avatar-pick]').isVisible() && (await p.locator('#profile_picture').boundingBox()).width <= 1, 'pencil button replaces the plain file field');
  ok(await p.locator('.signin-list > li:visible').count() === 3 && await p.locator('button.load-more').isVisible(), 'sign-in activity shows 3 with Load more');
  await p.locator('button.load-more').click();
  ok(await p.locator('.signin-list > li:visible').count() === 8 && await p.locator('button.load-more').count() === 0, 'Load more reveals the rest');
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAQAAAACCAIAAADwyuo0AAAAFklEQVR4nGP8z8DAwMDAxMDAwMDAAAANHQEDK+mmyAAAAABJRU5ErkJggg==', 'base64');
  fs.writeFileSync(OUT + '/wide.png', png);
  await p.setInputFiles('#avatar-picker', OUT + '/wide.png');
  await p.waitForSelector('#avatar-crop[open]');
  ok(true, 'choosing a photo opens the crop window');
  await Promise.all([p.waitForNavigation(), p.locator('[data-crop-save]').click()]);
  ok(sql("SELECT profile_picture IS NOT NULL FROM users WHERE id=1") === '1', 'cropped picture is uploaded and saved');

  // Feedback page
  await p.goto(BASE + '/public/feedback.php');
  await p.locator('label[for=rating-5]').click();
  ok((await p.locator('.star-caption').evaluate(e => getComputedStyle(e, '::after').content)).includes('Love it'), 'star rating shows a caption');

  // Create page: AI ideas with place details and include switch
  await p.goto(BASE + '/customer/trips/create.php');
  ok(await p.locator('[data-destination-map][data-for="destination"]').count() === 1 && await p.locator('.date-range').count() === 1, 'plan page has the live map and the date range');

  ok(errors.length === 0, 'no page errors' + (errors.length ? ': ' + errors.join(' | ') : ''));
  console.log(results.join('\n')); await b.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
