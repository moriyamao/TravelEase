const { chromium } = require('playwright');
const { BASE, SHOTS, MAIL, STORAGE_KEYS, OUT, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const { execSync } = require('child_process');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);
const day = n => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);
(async () => {
  const hash = passwordHash();
  sql(`INSERT INTO users (name,email,password_hash,email_verified_at,role) VALUES ('Fe','fe@example.com','${hash}',UTC_TIMESTAMP(),'customer')`);
  const U = sql(`SELECT id FROM users WHERE email='fe@example.com'`);
  sql(`INSERT INTO trips (user_id,name,destination,start_date,end_date,status,budget_currency,time_zone) VALUES (${U},'Cebu','Cebu','${day(10)}','${day(14)}','planning','PHP','Asia/Manila')`);
  const T = sql(`SELECT id FROM trips WHERE name='Cebu'`);
  sql(`INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (${T},${U},'owner')`);
  const b = await chromium.launch();
  // Google's sign-in script is never loaded in tests.
  const _newContext = b.newContext.bind(b);
  b.newContext = async (o) => { const ctx = await _newContext(o); await ctx.route(/accounts\.google\.com/, r => r.abort()); return ctx; }; const c = await b.newContext(); await c.route(/google|unpkg|tile/, r => r.abort());
  const p = await c.newPage(); const errors = []; p.on('pageerror', e => errors.push(e.message));
  await p.goto(BASE + '/auth/login.php'); await p.fill('#email', 'fe@example.com'); await p.fill('#password', 'pass1234');
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();

  // Add activity
  await p.goto(`${BASE}/customer/trips/view.php?id=${T}`);
  const form = p.locator('form[action="/customer/trips/itinerary_add.php"]').first();
  await p.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  const save = form.locator('button[type=submit]');
  ok(await save.isDisabled(), 'add activity disabled when empty');
  await p.fill('#title', 'Island hopping'); await p.fill('#item_date', day(30));
  ok((await p.locator('#item_date-feedback').innerText()).includes(`between ${day(10)} and ${day(14)}`), 'date outside trip flagged live');
  await p.fill('#item_date', day(11));
  await p.fill('#end_time', '10:00');
  ok((await p.locator('#end_time-feedback').innerText()).includes('start time before'), 'end time without start flagged');
  await p.fill('#item_time', '11:00');
  ok((await p.locator('#end_time-feedback').innerText()).includes('later than the start'), 'end before start flagged');
  await p.fill('#end_time', '13:00');
  await p.fill('#estimated_cost', '1,500.5x');
  ok((await p.locator('#estimated_cost-feedback').innerText()).includes('number'), 'bad cost flagged');
  await p.fill('#estimated_cost', '1,500');
  ok(await save.isEnabled(), 'add activity enabled when valid');
  await save.click(); await p.waitForLoadState();
  ok(sql(`SELECT estimated_cost FROM itinerary_items WHERE trip_id=${T}`) === '1500.00', 'cost "1,500" saved as 1500.00');
  const itemId = sql(`SELECT id FROM itinerary_items WHERE trip_id=${T}`);

  // Edit activity
  await p.goto(`${BASE}/customer/trips/itinerary_edit.php?id=${itemId}`);
  const esave = p.locator('form[action^="/customer/trips/itinerary_edit.php"] button[type=submit]');
  ok(await esave.isEnabled(), 'edit enabled for valid activity');
  await p.fill('#end_time', '09:00');
  ok(await esave.isDisabled() && (await p.locator('#end_time-feedback').innerText()).includes('later'), 'edit flags end before start');

  // Invite
  await p.goto(`${BASE}/customer/trips/view.php?id=${T}`);
  await p.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  await p.fill('#invite-email', 'not-an-email');
  ok((await p.locator('#invite-email-feedback').innerText()).includes('valid email'), 'invite email flagged');

  // Expenses
  await p.goto(`${BASE}/customer/trips/expenses.php?id=${T}`);
  await p.fill('#expense-title', 'Boat'); await p.fill('#expense-amount', '1,200');
  ok((await p.locator('#expense-amount-feedback').innerText()).includes('no commas'), 'expense amount comma flagged');
  await p.fill('#expense-receipt', 'http://x.com');
  ok((await p.locator('#expense-receipt-feedback').innerText()).includes('https://'), 'receipt http flagged');

  // Bookings
  await p.goto(`${BASE}/customer/trips/references.php?id=${T}`);
  await p.fill('#new-title', 'Ferry'); await p.fill('#new-start', day(12)); await p.fill('#new-end', day(11));
  ok((await p.locator('#new-end-feedback').innerText()).includes('cannot be before'), 'booking end before start flagged');

  // Reminders
  await p.goto(`${BASE}/customer/trips/reminders.php?id=${T}`);
  await p.fill('#reminder-title', 'Check in'); await p.fill('#reminder-due', '2020-01-01T10:00');
  ok((await p.locator('#reminder-due-feedback').innerText()).includes('future'), 'past reminder flagged');

  // Places
  await p.goto(`${BASE}/customer/trips/places.php?id=${T}`);
  await p.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  const psave = p.locator('form[action="/customer/trips/place_action.php"]:has(#new-name) button[type=submit]');
  ok(await psave.isDisabled(), 'manual place disabled until name');
  await p.fill('#new-name', 'Kawasan Falls');
  ok(await psave.isEnabled(), 'manual place enabled with name');
  await p.fill('#new-lat', '95');
  ok((await p.locator('#new-lat-feedback').innerText()).includes('-90 to 90'), 'latitude out of range flagged');
  await p.fill('#new-lat', '9.8');
  ok((await p.locator('#new-lon-feedback').innerText()).includes('both latitude and longitude'), 'latitude without longitude flagged');
  await p.fill('#new-lon', '123.4');
  ok(await psave.isEnabled(), 'valid coordinates accepted');
  await psave.click(); await p.waitForLoadState();
  // Editing a saved place
  await p.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  const placeId = sql(`SELECT id FROM trip_places WHERE trip_id=${T} LIMIT 1`);
  await p.fill(`#lon-${placeId}`, '200');
  ok((await p.locator(`#lon-${placeId}-feedback`).innerText()).includes('-180 to 180'), 'edit place flags bad longitude');
  ok(await p.locator(`form:has(#lon-${placeId}) button[type=submit]`).isDisabled(), 'edit place save disabled while invalid');
  // Search box (sent by the page's own script)
  const searchBtn = p.locator('#place-search-form button[type=submit]');
  if (await searchBtn.count()) {
    await p.fill('#place-q', 'K');
    ok(await searchBtn.isDisabled(), 'place search needs 2 characters');
  }

  // Comment box on an activity
  await p.goto(`${BASE}/customer/trips/view.php?id=${T}`);
  await p.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  const commentBtn = p.locator('form.comment-form button[type=submit]').first();
  ok(await commentBtn.isDisabled(), 'comment button disabled when empty');
  await p.locator('form.comment-form textarea').first().fill('Looks great');
  ok(await commentBtn.isEnabled(), 'comment button enabled with text');

  // Booking attachment: size and type checked before upload
  sql(`INSERT INTO trip_references (trip_id, created_by, title, kind, status, visibility) VALUES (${T}, ${U}, 'Ferry ticket', 'transport', 'pending', 'members')`);
  await p.goto(`${BASE}/customer/trips/references.php?id=${T}`);
  await p.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  const fileInput = p.locator('input[type=file][name=document]').first();
  if (await fileInput.count()) {
    await fileInput.setInputFiles({ name: 'big.pdf', mimeType: 'application/pdf', buffer: Buffer.alloc(3 * 1024 * 1024, 1) });
    const fid = await fileInput.getAttribute('id');
    ok((await p.locator('#' + fid + '-feedback').innerText()).includes('too large'), 'oversized attachment flagged before upload');
    await fileInput.setInputFiles({ name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('hi') });
    ok((await p.locator('#' + fid + '-feedback').innerText()).includes('PDF, JPEG or PNG'), 'wrong file type flagged');
  } else {
    ok(false, 'attachment form not found');
  }

  // Profile: a saved name that predates the rules is kept; a new name follows them
  sql(`UPDATE users SET name='Fe 2nd' WHERE id=${U}`);
  await p.goto(`${BASE}/profile.php`);
  const profileSave = p.locator('form[action="/profile.php"] button[type=submit]');
  ok(await profileSave.isEnabled(), 'saved name with a digit is still accepted');
  await p.fill('#name', 'F');
  ok((await p.locator('#name-feedback').innerText()).includes('at least 2') && await profileSave.isDisabled(), 'new too-short name flagged');
  await p.fill('#name', 'Fe 2nd');
  ok(await profileSave.isEnabled(), 'putting the saved name back is accepted');
  await p.setInputFiles('#profile_picture', { name: 'big.png', mimeType: 'image/png', buffer: Buffer.alloc(3 * 1024 * 1024, 1) });
  ok((await p.locator('#profile_picture-feedback').innerText()).includes('too large'), 'oversized picture flagged before upload');
  await p.setInputFiles('#profile_picture', { name: 'doc.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF') });
  ok((await p.locator('#profile_picture-feedback').innerText()).includes('JPG, PNG or WEBP'), 'wrong picture type flagged');
  const nameCsrf = await p.locator('form[action="/profile.php"] input[name=csrf_token]').inputValue();
  const badName = await p.request.post(`${BASE}/profile.php`, { multipart: { csrf_token: nameCsrf, name: 'X1' } });
  ok((await badName.text()).includes('Full name can only use letters'), 'server applies sign-up rules to a changed name');

  // Radio buttons keep their natural size, so their label text is readable
  await p.goto(`${BASE}/customer/trips/share_links.php?id=${T}`);
  const radio = await p.locator('input[name=kind][value=join]').boundingBox();
  const label = await p.locator('label.share-choice').first().boundingBox();
  ok(radio && radio.width < 30 && label.height < 60, 'share link type radios sit beside their text: ' + (radio && radio.width) + 'px wide, label ' + (label && label.height) + 'px tall');

  // Delete account: disabled until password and DELETE; cancelling the confirm leaves the form usable
  await p.goto(`${BASE}/profile.php#delete-account`);
  const delBtn = p.locator('form[action="/account/delete.php"] button[type=submit]');
  ok(await delBtn.isDisabled(), 'delete disabled when empty');
  await p.fill('#delete-password', 'pass1234'); await p.fill('#delete-confirm', 'delete');
  ok((await p.locator('#delete-confirm-feedback').innerText()).includes('capital letters') && await delBtn.isDisabled(), 'lowercase delete flagged');
  await p.fill('#delete-confirm', 'DELETE');
  ok(await delBtn.isEnabled(), 'delete enabled when confirmed');
  p.once('dialog', d => d.dismiss());
  await delBtn.click();
  await p.waitForTimeout(300);
  ok(await delBtn.isEnabled() && (await delBtn.innerText()).includes('Delete my account'), 'cancelling the confirm does not lock the button');
  ok(sql(`SELECT COUNT(*) FROM users WHERE id=${U}`) === '1', 'account still exists after cancel');

  ok(errors.length === 0, 'no page JS errors: ' + errors.join(' | '));
  console.log(results.join('\n')); await b.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
