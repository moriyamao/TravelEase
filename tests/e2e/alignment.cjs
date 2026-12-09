// Paper alignment: audit log (UC-17, NFR-14, TC-062), editors editing trip
// details (Phase 3 matrix), invitation emails (FR-08), planning reminders
// (FR-15), the expense disclaimer and the password-differs-from-email rule.
const { chromium } = require('playwright');
const { execSync } = require('child_process');
const fs = require('fs');
const { BASE, MAIL, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);
const mails = () => fs.existsSync(MAIL) ? fs.readFileSync(MAIL, 'utf8').trim().split('\n').filter(Boolean).map(JSON.parse) : [];
const day = n => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);
const runWorker = () => JSON.parse(execSync(`php -r 'require "config/database.php"; require "includes/reminder_worker.php"; echo json_encode(run_due_reminders(get_db_connection()));'`).toString());

async function signIn(browser, email, password = 'pass1234') {
  const ctx = await browser.newContext();
  await ctx.route(/google/, r => r.abort());
  const p = await ctx.newPage();
  await p.goto(BASE + '/auth/login.php');
  await p.fill('#email', email); await p.fill('#password', password);
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
  return p;
}

(async () => {
  const hash = passwordHash();
  sql(`INSERT INTO users (id,name,email,password_hash,email_verified_at,role,notify_email) VALUES
       (1,'Ana','ana@example.com','${hash}',UTC_TIMESTAMP(),'customer',0),
       (2,'Ben','ben@example.com','${hash}',UTC_TIMESTAMP(),'customer',1),
       (3,'Vic','vic@example.com','${hash}',UTC_TIMESTAMP(),'customer',0),
       (4,'Ada','ada@example.com','${hash}',UTC_TIMESTAMP(),'admin',0),
       (5,'Cy','cy@example.com','${hash}',UTC_TIMESTAMP(),'customer',1),
       (6,'Dee','dee@example.com','${hash}',UTC_TIMESTAMP(),'customer',0);
       INSERT INTO trips (id,user_id,name,destination,start_date,end_date,status,time_zone,budget_currency,budget_amount) VALUES
         (1,1,'Siargao Surf','Siargao','${day(1)}','${day(3)}','planning','Asia/Manila','PHP',20000),
         (2,1,'Past Baguio','Baguio','${day(-3)}','${day(0)}','completed','Asia/Manila','PHP',8000);
       INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (1,1,'owner'),(1,2,'editor'),(1,3,'viewer'),(2,1,'owner'),(2,2,'editor');
       INSERT INTO trip_references (id,trip_id,created_by,title,kind,start_date,status,visibility)
         VALUES (1,1,1,'Island hopping boat','booking','${day(2)}','pending','private');
       INSERT INTO trip_expenses (id,trip_id,title,category,currency,amount_minor,payer_id,payer_name,split_mode)
         VALUES (1,2,'Strawberry farm','food','PHP',100000,1,'Ana','equal');
       INSERT INTO trip_expense_shares (expense_id,traveler_id,traveler_name,amount_minor) VALUES (1,1,'Ana',50000),(1,2,'Ben',50000);`);
  const b = await chromium.launch();
  const errors = [];

  // Editors may edit trip details; viewers may not (and the refusal is audited).
  const ben = await signIn(b, 'ben@example.com'); ben.on('pageerror', e => errors.push(e.message));
  await ben.goto(BASE + '/customer/trips/view.php?id=1');
  ok(await ben.locator('a.trip-hero-edit').count() === 1, 'editor sees the Edit trip link');
  let r = await ben.goto(BASE + '/customer/trips/edit.php?id=1');
  ok(r.status() === 200, 'editor opens the trip edit form');
  await ben.fill('#notes', 'Bring reef-safe sunscreen');
  await ben.click('form[action^="/customer/trips/edit.php"] button[type=submit]'); await ben.waitForLoadState();
  ok(sql('SELECT notes FROM trips WHERE id=1') === 'Bring reef-safe sunscreen', 'editor saved trip details');
  ok(sql("SELECT COUNT(*) FROM trip_activity_log WHERE trip_id=1 AND actor_id=2 AND event_type='trip_updated'") === '1', 'editor change is in the trip history');

  const vic = await signIn(b, 'vic@example.com');
  await vic.goto(BASE + '/customer/trips/view.php?id=1');
  ok(await vic.locator('a.trip-hero-edit').count() === 0, 'viewer sees no Edit trip link');
  r = await vic.goto(BASE + '/customer/trips/edit.php?id=1');
  ok(r.status() === 403, 'viewer gets 403 on the edit form');
  ok(sql("SELECT CONCAT(outcome,'|',trip_id,'|',details) FROM audit_logs WHERE action='trip_access_denied' AND actor_id=3") === 'denied|1|edit_details (viewer)', 'viewer refusal is audited');
  const dee = await signIn(b, 'dee@example.com');
  r = await dee.goto(BASE + '/customer/trips/edit.php?id=1');
  ok(r.status() === 404, 'non-member gets 404');
  ok(sql("SELECT details FROM audit_logs WHERE action='trip_access_denied' AND actor_id=6") === 'edit_details (not a member)', 'non-member refusal is audited');
  r = await dee.goto(BASE + '/admin/audit.php');
  ok(r.status() === 403 && sql("SELECT details FROM audit_logs WHERE action='role_access_denied' AND actor_id=6") === '/admin/audit.php', 'customer refused the admin page, audited');

  // Expense disclaimer
  await ben.goto(BASE + '/customer/trips/expenses.php?id=2');
  ok((await ben.locator('.expense-disclaimer').innerText()).includes('does not transfer money'), 'expenses page says balances are for planning only');

  // Invitation email (FR-08): sent to an invitee who allows email, names no trip.
  const ana = await signIn(b, 'ana@example.com'); ana.on('pageerror', e => errors.push(e.message));
  const before = mails().length;
  await ana.goto(BASE + '/customer/trips/view.php?id=1');
  await ana.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  await ana.fill('#invite-email', 'cy@example.com');
  await ana.locator('form[action="/customer/trips/invite.php"] button[type=submit]').click(); await ana.waitForLoadState();
  const inviteMail = mails().slice(before).find(m => (m.to || [{}])[0].email === 'cy@example.com');
  ok(inviteMail && inviteMail.subject === 'You have a TravelEase trip invitation', 'invitee gets an invitation email');
  ok(inviteMail && !inviteMail.textContent.includes('Siargao') && inviteMail.textContent.includes('/customer/dashboard.php'), 'invitation email names no trip and links to the dashboard');
  await ana.goto(BASE + '/customer/trips/view.php?id=1');
  await ana.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  await ana.fill('#invite-email', 'dee@example.com');
  await ana.locator('form[action="/customer/trips/invite.php"] button[type=submit]').click(); await ana.waitForLoadState();
  ok(!mails().some(m => (m.to || [{}])[0].email === 'dee@example.com'), 'no invitation email when the invitee turned email off');

  // AI ideas are audited even when the AI service is not configured.
  await ana.goto(BASE + '/customer/trips/view.php?id=1');
  await ana.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  const recForm = ana.locator('form:has(input[name=action][value=recommend])');
  if (await recForm.count()) {
    await recForm.locator('button[type=submit]').click(); await ana.waitForLoadState();
    ok(sql("SELECT COUNT(*) FROM audit_logs WHERE action='ai_trip_ideas' AND actor_id=1 AND trip_id=1") === '1', 'AI trip ideas request is audited');
  } else ok(false, 'recommend form not found');

  // Planning reminders (FR-15)
  let res = runWorker();
  const keys = sql("SELECT GROUP_CONCAT(CONCAT(user_id,'>',SUBSTRING_INDEX(auto_key,':',2)) ORDER BY user_id, auto_key) FROM trip_reminders WHERE auto_key IS NOT NULL");
  ok(keys === '1>booking:1,1>trip_start:1,2>expenses:2,2>trip_start:1,3>trip_start:1', 'planning reminders seeded for the right people: ' + keys);
  runWorker();
  ok(sql('SELECT COUNT(*) FROM trip_reminders WHERE auto_key IS NOT NULL') === '5', 'a second run creates no duplicates');
  ok(sql("SELECT TIME(CONVERT_TZ(due_at,'+00:00','+08:00')) FROM trip_reminders WHERE auto_key LIKE 'trip_start:%' LIMIT 1") === '09:00:00', 'trip start reminder is due at 09:00 trip time');
  // Ben settles up before his reminder is due (the trip ends today, so it is due
  // tomorrow at 09:00 trip time): it is cancelled, not delivered.
  sql("UPDATE trip_expense_shares SET settled_at = UTC_TIMESTAMP() WHERE traveler_id = 2; UPDATE trip_reminders SET due_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE auto_key = 'expenses:2'");
  runWorker();
  ok(sql("SELECT cancelled_at IS NOT NULL FROM trip_reminders WHERE auto_key='expenses:2'") === '1', 'expense reminder cancelled once the share is settled');
  // A due trip-start reminder is delivered in-app.
  sql("UPDATE trip_reminders SET due_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE auto_key LIKE 'trip_start:%' AND user_id = 3");
  runWorker();
  ok(sql("SELECT COUNT(*) FROM notifications n JOIN trip_reminders r ON r.id = n.reminder_id WHERE r.user_id = 3 AND r.auto_key LIKE 'trip_start:%'") === '1', 'due planning reminder shows in the notification inbox');
  await vic.goto(BASE + '/customer/trips/reminders.php?id=1');
  ok((await vic.locator('main').innerText()).includes('Automatic planning reminder'), 'reminders page labels planning reminders');

  // Password must differ from the email (client and server).
  const guest = await (await b.newContext()).newPage(); await guest.route(/google/, r2 => r2.abort());
  await guest.goto(BASE + '/auth/register.php');
  await guest.fill('#name', 'Eli Santos'); await guest.fill('#email', 'eli99@example.com');
  await guest.fill('#password', 'eli99@example.com'); await guest.locator('#password').blur();
  const pwMsg = await guest.locator('form').innerText();
  ok(pwMsg.includes('must not be the same as your email address') || pwMsg.includes('must not contain your name or email name'), 'sign-up warns when the password equals the email');
  const server = execSync(`php -r 'require "includes/validation.php"; echo validate_password("Eli99@example.com", "eli99@example.com") ?? "ok";'`).toString();
  ok(server.includes('must not be the same'), 'server refuses a password equal to the email');

  // Admin audit log page (TC-062) and audited admin actions.
  const ada = await signIn(b, 'ada@example.com'); ada.on('pageerror', e => errors.push(e.message));
  await ada.goto(BASE + '/admin/dashboard.php');
  ok(await ada.locator('a[href="/admin/audit.php"]').count() >= 1, 'admin navigation links to the audit log');
  await ada.goto(BASE + '/admin/audit.php');
  const sys = await ada.locator('main').innerText();
  ok(sys.includes('Trip access refused') && sys.includes('vic@example.com') && sys.includes('Refused'), 'audit log lists the refused trip access');
  await ada.goto(BASE + '/admin/audit.php?source=trips');
  const trips = await ada.locator('main').innerText();
  ok(trips.includes('Invited a member') && !trips.includes('Siargao'), 'trip events listed without trip names');
  await ada.goto(BASE + '/admin/audit.php?outcome=denied&email=dee@example.com');
  const filtered = await ada.locator('tbody tr').count();
  ok(filtered === 2, 'filter by outcome and person: ' + filtered);
  ok(await ada.locator('form[action*="delete"], button:has-text("Delete")').count() === 0, 'audit page offers no way to edit or delete entries');

  ok(errors.length === 0, 'no page errors: ' + errors.join(' | '));
  await b.close();
  console.log(results.join('\n'));
  process.exit(results.some(x => x.startsWith('FAIL')) ? 1 : 0);
})().catch(e => { console.error(e); console.log(results.join('\n')); process.exit(1); });
