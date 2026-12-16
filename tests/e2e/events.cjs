// Event mode (migration 036): Trip or Event choice, event wording
// (Schedule, Checklist, Guests, Venue), event programme from the AI, guest
// list with no-account RSVP links, permissions and link replacement.
const { chromium } = require('playwright');
const { BASE, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);
const day = n => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);

(async () => {
  const hash = passwordHash();
  sql(`INSERT INTO users (id,name,email,password_hash,email_verified_at,role) VALUES
       (1,'Ana Reyes','ana@example.com','${hash}',UTC_TIMESTAMP(),'customer'),
       (2,'Ben Cruz','ben@example.com','${hash}',UTC_TIMESTAMP(),'customer'),
       (3,'Vic Lim','vic@example.com','${hash}',UTC_TIMESTAMP(),'customer'),
       (4,'Nora Out','nora@example.com','${hash}',UTC_TIMESTAMP(),'customer');`);
  const b = await chromium.launch();
  const errors = [];
  const page = async () => {
    const c = await b.newContext();
    await c.route(/accounts\.google|challenges\.cloudflare|tile\.openstreetmap|unpkg|jsdelivr/, r => r.abort());
    const p = await c.newPage(); p.on('pageerror', e => errors.push(e.message)); return p;
  };
  const signIn = async email => {
    const p = await page();
    await p.goto(BASE + '/auth/login.php'); await p.fill('#email', email); await p.fill('#password', 'pass1234');
    await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
    return p;
  };
  const text = async (p, sel = 'main') => p.locator(sel).first().innerText();

  // ---- Create form: Trip or Event ----
  const ana = await signIn('ana@example.com');
  await ana.goto(BASE + '/customer/trips/create.php?kind=event');
  ok(await ana.locator('input[name=kind][value=event]').isChecked(), '?kind=event opens the form with Event chosen');
  ok((await ana.locator('label[for=destination]').innerText()).startsWith('Venue') && (await text(ana, '#planning-heading')) === 'Where is it happening?',
    'event form says Venue and "Where is it happening?"');
  await ana.locator('input[name=kind][value=trip]').check();
  ok((await ana.locator('label[for=destination]').innerText()).startsWith('Destination') && await ana.getAttribute('#destination', 'placeholder') === 'A city, region, or country'
    && (await ana.locator('label[for=travelers]').innerText()).startsWith('How many travelers?'), 'choosing Trip switches the wording live');
  await ana.locator('input[name=kind][value=event]').check();
  ok((await ana.locator('label[for=travelers]').innerText()).startsWith('How many guests?') && await ana.getAttribute('#name', 'data-label') === 'Event name',
    'choosing Event switches labels and validation names back');

  await ana.fill('#destination', 'Casa Verde Events Hall, Quezon City');
  await ana.fill('#name', 'Mia 30th birthday');
  await ana.fill('#start_date', day(10)); await ana.fill('#end_date', day(10));
  ok((await text(ana, '.date-range-summary')).includes('1 day')
    && await ana.locator('[data-destination-map][data-for="destination"]').count() === 1,
    'event form keeps the date-range summary and destination map');
  await ana.fill('#budget_amount', '60000'); await ana.fill('#travelers', '40');
  await ana.click('button[value=recommend]'); await ana.waitForLoadState();
  const review = await text(ana);
  ok(review.includes('Guest arrival and registration') && review.includes('Dinner buffet'), 'AI suggests an event programme (event prompt sent)');
  ok(review.includes('40 guests') && review.includes('Suggested event length'), 'realism check speaks of guests and event length');
  ok(await ana.locator('button[value=create]').innerText() === 'Create my event →' || (await ana.locator('button[value=create]').innerText()).startsWith('Create my event'), 'review step button says Create my event');
  await ana.locator('input[name="ideas[0][selected]"]').check();
  ok(await ana.locator('.include-toggle').first().getByText('Included in my schedule', { exact: true }).isVisible(),
    'event ideas use the consultation toggle with schedule wording');
  await ana.click('button[value=create]'); await ana.waitForLoadState();
  const eventId = sql("SELECT id FROM trips WHERE name='Mia 30th birthday'");
  ok(sql(`SELECT kind FROM trips WHERE id=${eventId}`) === 'event' && sql(`SELECT COUNT(*) FROM itinerary_items WHERE trip_id=${eventId}`) === '1', 'event saved with kind=event and the chosen programme item');

  // ---- Event wording on the plan ----
  const tabs = await text(ana, 'nav.trip-tabs');
  ok(tabs.includes('Schedule') && tabs.includes('Checklist') && tabs.includes('Guests') && !tabs.includes('Itinerary') && !tabs.includes('Packing'),
    'event tabs: Schedule, Checklist, Guests (no Itinerary or Packing)');
  ok((await text(ana, '#itinerary-title')) === 'Schedule' && (await text(ana, '.trip-hero-tags')).includes('Event'), 'event page heading says Schedule and shows an Event tag');
  ok((await text(ana, '.trip-summary')).toUpperCase().includes('GUESTS GOING'), 'summary shows Guests going');
  ok((await text(ana, '#members-title')) === 'Organizers', 'plan members are called Organizers for events');
  await ana.goto(BASE + `/customer/trips/packing.php?id=${eventId}`);
  ok((await text(ana, 'h1')) === 'Checklist' && (await ana.title()).startsWith('Checklist'), 'packing page is the Checklist for events');
  const nav = await text(ana, 'header');
  ok(nav.includes('My plans'), 'main navigation says My plans');

  // ---- Guest list ----
  sql(`INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (${eventId},2,'editor'),(${eventId},3,'viewer')`);
  await ana.goto(BASE + `/customer/trips/guests.php?id=${eventId}`);
  await ana.fill('#guest-name', 'Lia Santos'); await ana.fill('#party-size', '3');
  await ana.click('form[action="/customer/trips/guest_action.php"] button.btn-primary'); await ana.waitForLoadState();
  const url1 = await ana.inputValue('#new-rsvp-url');
  const token1 = url1.split('#')[1] || '';
  ok(/\/public\/rsvp\.php#[0-9a-f]{64}$/.test(url1), 'adding a guest shows their RSVP link once (secret in the fragment)');
  ok(sql("SELECT COUNT(*) FROM event_guests WHERE name='Lia Santos' AND party_size=3 AND rsvp='pending'") === '1'
    && sql(`SELECT COUNT(*) FROM event_guests WHERE token_hash='${token1}'`) === '0' && sql(`SELECT COUNT(*) FROM event_guests WHERE token_hash=SHA2('${token1}',256)`) === '1',
    'only the SHA-256 hash of the link is stored');
  await ana.reload();
  ok(await ana.locator('#new-rsvp-url').count() === 0, 'the link is not shown again after reload');
  sql(`INSERT INTO itinerary_items (trip_id,item_date,item_time,title) VALUES (${eventId},'${day(10)}','16:30','Doors open')`);

  // ---- Guest replies without an account ----
  const guest = await page();
  const resp = await guest.goto(url1); await guest.waitForSelector('#rsvp-heading');
  ok(guest.url().endsWith('/public/rsvp.php') && !guest.url().includes(token1), 'the secret is removed from the address bar');
  const rsvpText = await guest.locator('main').evaluate(e => e.textContent);
  ok(rsvpText.includes('Mia 30th birthday') && rsvpText.includes('Casa Verde Events Hall') && rsvpText.includes('starts 16:30') && rsvpText.includes('Lia Santos'),
    'guest sees event name, venue, start time and their name');
  ok(!rsvpText.includes('60,000') && !rsvpText.includes('Guest arrival') && !rsvpText.includes('Ana Reyes'), 'guest does not see the budget, programme or organizers');
  const csp = (await resp.allHeaders())['content-security-policy'] || '';
  ok(csp.includes("default-src 'none'") && csp.includes("frame-ancestors 'none'"), 'RSVP page sends a strict Content-Security-Policy');
  await guest.locator('input[name=rsvp][value=going]').check();
  await guest.selectOption('#party_size', '2');
  await guest.fill('#note', 'See you there!');
  await guest.click('button:has-text("Send reply")'); await guest.waitForLoadState();
  ok((await text(guest)).includes('Thanks! Your reply was sent.') && (await text(guest)).includes('Going (2)'), 'guest reply is confirmed on the page');
  ok(sql("SELECT CONCAT(rsvp,'|',attending,'|',party_size,'|',guest_note) FROM event_guests WHERE name='Lia Santos'") === 'going|2|3|See you there!', 'reply saved: going, 2 of 3, with the message');
  // tampered party size above the invitation is refused
  await guest.evaluate(() => { const s = document.getElementById('party_size'); const o = document.createElement('option'); o.value = '9'; s.appendChild(o); s.value = '9'; });
  await guest.click('button:has-text("Send reply")'); await guest.waitForLoadState();
  ok((await text(guest)).includes('from 1 to 3') && sql("SELECT attending FROM event_guests WHERE name='Lia Santos'") === '2', 'server refuses more people than invited');
  // can change back up to the full invitation
  await guest.selectOption('#party_size', '3'); await guest.click('button:has-text("Send reply")'); await guest.waitForLoadState();
  ok(sql("SELECT attending FROM event_guests WHERE name='Lia Santos'") === '3', 'guest can later raise the count back to the full invitation');

  // ---- Organizer sees the reply ----
  await ana.goto(BASE + `/customer/trips/guests.php?id=${eventId}`);
  const gl = await text(ana);
  ok(/GOING\s*3/i.test(await text(ana, '.guest-totals')) && gl.includes('See you there!') && gl.includes('Going (3)'), 'organizer sees totals, the reply and the message');
  await ana.goto(BASE + `/customer/trips/history.php?id=${eventId}`);
  ok((await text(ana)).includes('RSVP: Lia Santos: Going (3)') && (await text(ana)).includes('added Lia Santos to the guest list'), 'history records the guest and the reply');

  // ---- New link replaces the old one ----
  await ana.goto(BASE + `/customer/trips/guests.php?id=${eventId}`);
  await ana.click('button:has-text("New link")'); await ana.waitForLoadState();
  const url2 = await ana.inputValue('#new-rsvp-url');
  const g2 = await page(); await g2.goto(url1); await g2.waitForSelector('.share-error');
  ok((await text(g2)).includes('not valid'), 'old link stops working after New link');
  await g2.goto(url2); await g2.waitForSelector('#rsvp-heading');
  ok((await text(g2)).includes('Your reply: Going (3)'), 'new link opens the same guest with their reply');
  const g3 = await page(); await g3.goto(BASE + '/public/rsvp.php#abc'); await g3.waitForTimeout(300);
  ok((await text(g3)).includes('incomplete'), 'a broken link explains it is incomplete');

  // ---- Organizer sets a reply by hand, removes a guest ----
  await ana.fill('#guest-name', 'Tito Ramon'); await ana.click('form[action="/customer/trips/guest_action.php"] button.btn-primary'); await ana.waitForLoadState();
  const tito = sql("SELECT id FROM event_guests WHERE name='Tito Ramon'");
  await ana.selectOption(`#rsvp-${tito}`, 'declined'); await ana.click(`form.guest-set:has(#rsvp-${tito}) button`); await ana.waitForLoadState();
  ok(sql(`SELECT rsvp FROM event_guests WHERE id=${tito}`) === 'declined' && /CAN’T GO\s*1/i.test(await text(ana, '.guest-totals')), 'organizer can record a reply given in person');
  await ana.click('button.link-danger:has-text("Tito Ramon")'); await ana.waitForLoadState();
  ok(sql(`SELECT COUNT(*) FROM event_guests WHERE id=${tito}`) === '0', 'organizer can remove a guest');

  // ---- Permissions ----
  const ben = await signIn('ben@example.com');
  await ben.goto(BASE + `/customer/trips/guests.php?id=${eventId}`);
  ok((await text(ben)).includes('Lia Santos'), 'an editor manages the guest list');
  const vic = await signIn('vic@example.com');
  await vic.goto(BASE + `/customer/trips/guests.php?id=${eventId}`);
  const vicText = await text(vic);
  ok(/going/i.test(vicText) && !vicText.includes('Lia Santos') && vicText.includes('The owner or an editor manages the guest list'), 'a viewer sees totals but not names');
  const vicCsrf = await vic.locator('meta[name=csrf-token], input[name=csrf_token]').first().evaluate(e => e.content || e.value).catch(() => '');
  const vicPost = await vic.request.post(BASE + '/customer/trips/guest_action.php', { form: { csrf_token: vicCsrf, trip_id: eventId, action: 'add', name: 'Sneaky' }, maxRedirects: 0 });
  ok([403, 404].includes(vicPost.status()) && sql("SELECT COUNT(*) FROM event_guests WHERE name='Sneaky'") === '0', 'a viewer cannot add guests (' + vicPost.status() + ')');
  const nora = await signIn('nora@example.com');
  const noraResp = await nora.goto(BASE + `/customer/trips/guests.php?id=${eventId}`);
  ok(noraResp.status() === 404, 'non-members get 404 for the guest list');

  // ---- Trips keep trip wording ----
  sql(`INSERT INTO trips (id,user_id,name,destination,start_date,end_date,budget_amount) VALUES (900,1,'Siargao week','Siargao','${day(20)}','${day(24)}',30000)`);
  sql(`INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (900,1,'owner')`);
  await ana.goto(BASE + '/customer/trips/view.php?id=900');
  const tripTabs = await text(ana, 'nav.trip-tabs');
  ok(tripTabs.includes('Itinerary') && tripTabs.includes('Packing') && !tripTabs.includes('Guests') && (await text(ana, '#members-title')) === 'Travelers', 'trips keep Itinerary, Packing and Travelers');
  await ana.goto(BASE + '/customer/trips/guests.php?id=900');
  ok((await text(ana)).includes('Guest lists are for events'), 'guest page on a trip explains it is for events');

  // ---- Edit: switch kind ----
  await ana.goto(BASE + '/customer/trips/edit.php?id=900');
  ok((await text(ana, 'h1')) === 'Edit trip', 'edit page title follows the kind');
  await ana.locator('input[name=kind][value=event]').check();
  ok((await ana.locator('label[for=destination]').innerText()).startsWith('Venue'), 'edit form wording switches live');
  await ana.click('form[action^="/customer/trips/edit.php"] button[type=submit]'); await ana.waitForLoadState();
  ok(sql('SELECT kind FROM trips WHERE id=900') === 'event' && sql("SELECT details FROM trip_activity_log WHERE trip_id=900 AND event_type='trip_updated' ORDER BY id DESC LIMIT 1").includes('type'),
    'switching a trip to an event saves and is recorded in history');

  // ---- Cancelled and past events close replies ----
  sql(`UPDATE trips SET status='cancelled' WHERE id=${eventId}`);
  const g4 = await page(); await g4.goto(url2); await g4.waitForSelector('#rsvp-heading');
  ok((await text(g4)).includes('This event was cancelled') && await g4.locator('button:has-text("Send reply")').count() === 0, 'cancelled event closes replies');
  sql(`UPDATE trips SET status='planning', start_date='${day(-3)}', end_date='${day(-2)}' WHERE id=${eventId}`);
  sql(`UPDATE itinerary_items SET item_date='${day(-3)}' WHERE trip_id=${eventId}`);
  await g4.goto(BASE + '/public/rsvp.php'); await g4.goto(url2); await g4.waitForSelector('#rsvp-heading');
  ok((await text(g4)).includes('This event has ended'), 'past event closes replies');

  // ---- Phone width ----
  const phone = await b.newContext({ viewport: { width: 375, height: 800 } });
  const pp = await phone.newPage(); await pp.goto(url2); await pp.waitForSelector('#rsvp-heading');
  ok(await pp.evaluate(() => document.documentElement.scrollWidth <= 375), 'RSVP page fits a phone screen');

  ok(errors.length === 0, 'no JavaScript errors' + (errors.length ? ': ' + errors.join(' | ') : ''));
  await b.close();
  console.log(results.join('\n'));
  process.exit(results.some(r => r.startsWith('FAIL')) ? 1 : 0);
})().catch(e => { console.log(results.join('\n')); console.log('FAIL crashed: ' + e.message); process.exit(1); });
