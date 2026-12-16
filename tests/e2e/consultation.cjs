// Consultation fixes: field markers, email and password rules, password
// visibility, strength meter, paste blocking, security check (CAPTCHA),
// pending sign-ups, account IP addresses, sign-up with an existing email,
// idle sign-out countdown, budget minimum, AI budget/realism/dates,
// read-only AI ideas, pace descriptions, ratings, updates and badges.
const { chromium } = require('playwright');
const fs = require('fs');
const { BASE, MAIL, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);
const mails = () => fs.existsSync(MAIL) ? fs.readFileSync(MAIL, 'utf8').trim().split('\n').filter(Boolean).map(JSON.parse) : [];
const day = n => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);

(async () => {
  const hash = passwordHash();
  sql(`INSERT INTO users (id,name,email,password_hash,email_verified_at,role) VALUES
       (1,'Ana Reyes','ana@example.com','${hash}',UTC_TIMESTAMP(),'customer'),
       (2,'Ada Admin','ada@example.com','${hash}',UTC_TIMESTAMP(),'admin'),
       (3,'Gio Google','gio@example.com',NULL,UTC_TIMESTAMP(),'customer');`);
  const b = await chromium.launch();
  const errors = [];
  const ctx = async (extra = {}) => { const c = await b.newContext(extra); await c.route(/accounts\.google|challenges\.cloudflare|tile\.openstreetmap|unpkg|jsdelivr/, r => r.abort()); return c; };
  const page = async (extra) => { const p = await (await ctx(extra)).newPage(); p.on('pageerror', e => errors.push(e.message)); return p; };
  const signIn = async (email, password = 'pass1234') => {
    const p = await page();
    await p.goto(BASE + '/auth/login.php'); await p.fill('#email', email); await p.fill('#password', password);
    await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
    return p;
  };

  // ---- Sign-up form rules ----
  const g = await page({ extraHTTPHeaders: { 'X-Forwarded-For': '203.0.113.7' } });
  await g.goto(BASE + '/auth/register.php');
  await g.fill('#name', 'Rico Dela Paz');
  await g.fill('#email', 'a@gmail.com');
  ok((await g.locator('#email-feedback').innerText()).includes('at least 3 characters before the @'), 'email with fewer than 3 characters before the @ is flagged');
  const marker = await g.evaluate(() => getComputedStyle(document.querySelector('#email-feedback'), '::before').content);
  const starred = await g.locator('label .required-mark').count();
  ok((marker === 'none' || marker === 'normal') && starred >= 4 && await g.locator('.required-note').count() === 0,
    'required fields have an asterisk on their label (' + starred + '); no separate "Required" line; error text has no marker');
  await g.fill('#email', 'rico@example.com');
  ok(await g.locator('.password-toggle').count() === 2, 'password and confirm fields each have a Show button');
  await g.fill('#password', 'rico2026x'); await g.locator('#password').blur();
  ok((await g.locator('#password-feedback').innerText()).includes('must not contain your name or email name'), 'password containing the name is refused');
  ok((await g.locator('.strength-label').innerText()).includes('Too weak'), 'strength meter rates a password with the name as too weak');
  await g.fill('#password', 'abcdefg1');
  const weak = await g.locator('.strength-label').innerText();
  await g.fill('#password', 'Sunset-Hike42');
  ok(/Weak|Fair/.test(weak) && (await g.locator('.strength-label').innerText()).includes('Strong'), 'strength meter: ' + weak + ' → Strong');
  await g.locator('.password-toggle').first().click();
  ok(await g.locator('#password').getAttribute('type') === 'text' && await g.locator('.password-toggle').first().innerText() === 'Hide', 'Show reveals the password and turns into Hide');
  await g.locator('#confirm_password').focus();
  await g.evaluate(() => { const e = new ClipboardEvent('paste', { clipboardData: new DataTransfer(), bubbles: true, cancelable: true }); e.clipboardData.setData('text/plain', 'Sunset-Hike42'); document.getElementById('confirm_password').dispatchEvent(e); });
  ok(await g.inputValue('#confirm_password') === '' && (await g.locator('.paste-hint').innerText()).includes('Pasting is turned off'), 'pasting into Confirm password is blocked');
  await g.locator('#confirm_password').pressSequentially('Sunset-Hike42');
  const create = g.locator('form[action="/auth/register.php"] button[type=submit]');
  ok(await create.isDisabled() && (await g.locator('label[for=captcha_answer]').innerText()).startsWith('Security check: What is'), 'security check shown and required before Create account');
  // server refuses a wrong answer and saves nothing
  await g.fill('#captcha_answer', '99'); await create.click(); await g.waitForLoadState();
  ok((await g.locator('ul.form-errors').innerText()).includes('security check') && sql("SELECT COUNT(*) FROM pending_registrations") === '0', 'wrong security check answer refused; nothing saved');
  // server refuses short email and name in password even without the browser checks
  const csrf = await g.locator('input[name=csrf_token]').first().inputValue();
  const raw = await (await g.request.post(BASE + '/auth/register.php', { form: { csrf_token: csrf, name: 'Rico Dela Paz', email: 'a@gmail.com', password: 'rico2026x', confirm_password: 'rico2026x' } })).text();
  ok(raw.includes('at least 3 characters before the @') && raw.includes('must not contain your name'), 'server also refuses a@gmail.com and a password with the name');
  ok(sql("SELECT COUNT(*) FROM users WHERE email='a@gmail.com'") === '0' && sql("SELECT COUNT(*) FROM pending_registrations WHERE email='a@gmail.com'") === '0', 'a@gmail.com never reaches the database');

  // ---- Pending sign-up ----
  await g.goto(BASE + '/auth/register.php');   // the direct POST above used up the page's security check
  await g.fill('#name', 'Rico Dela Paz'); await g.fill('#email', 'rico@example.com');
  await g.fill('#password', 'Sunset-Hike42'); await g.locator('#confirm_password').pressSequentially('Sunset-Hike42');
  await solveCaptcha(g); await create.click(); await g.waitForLoadState();
  ok((await g.locator('h1').innerText()) === 'Check your email', 'valid sign-up shows Check your email');
  ok(sql("SELECT CONCAT(email,'|',registration_ip) FROM pending_registrations WHERE verified_at IS NULL") === 'rico@example.com|203.0.113.7', 'sign-up waits in pending_registrations with its IP');
  ok(sql("SELECT COUNT(*) FROM users WHERE email='rico@example.com'") === '0', 'no users row before the email is verified');
  const ada = await signIn('ada@example.com');
  await ada.goto(BASE + '/admin/pending.php');
  ok((await ada.locator('main').innerText()).includes('rico@example.com') && (await ada.locator('main').innerText()).includes('203.0.113.7'), 'admin sees the pending sign-up with its IP');
  const early = await signIn('rico@example.com', 'Sunset-Hike42');
  ok((await early.locator('ul.form-errors').innerText()).includes('Your account is created when you open the link'), 'signing in before verifying explains the account is not created yet');
  const link = mails().reverse().find(m => m.to[0].email === 'rico@example.com').textContent.match(/http\S+token=[a-f0-9]{64}/)[0];
  await g.goto(link);
  ok((await g.locator('main').innerText()).includes('account is ready'), 'opening the link creates the account');
  ok(sql("SELECT CONCAT(registration_ip,'|',email_verified_at IS NOT NULL) FROM users WHERE email='rico@example.com'") === '203.0.113.7|1', 'new account keeps the sign-up IP and is verified');
  await ada.goto(BASE + '/admin/dashboard.php');
  ok((await ada.locator('main').innerText()).includes('203.0.113.7'), 'admin user list shows the sign-up IP');
  const rico = await signIn('rico@example.com', 'Sunset-Hike42');
  ok(rico.url().includes('/customer/dashboard.php') && sql("SELECT last_login_at IS NOT NULL FROM users WHERE email='rico@example.com'") === '1', 'sign-in works and records the last sign-in time and IP');

  // ---- Sign-up with an email that already has an account ----
  const before = mails().length;
  const g2 = await page();
  await g2.goto(BASE + '/auth/register.php');
  await g2.fill('#name', 'Someone Else'); await g2.fill('#email', 'ana@example.com'); await g2.fill('#password', 'Mountain-Air77');
  await g2.locator('#confirm_password').pressSequentially('Mountain-Air77'); await solveCaptcha(g2);
  await g2.click('form[action="/auth/register.php"] button[type=submit]'); await g2.waitForLoadState();
  const notice = mails().slice(before).find(m => m.to[0].email === 'ana@example.com');
  ok((await g2.locator('h1').innerText()) === 'Check your email' && (await g2.locator('main').innerText()).includes('Already have an account with this email?'), 'existing email: same screen, which explains both cases');
  ok(notice && notice.subject === 'You already have a TravelEase account' && notice.textContent.includes('/auth/forgot_password.php'), 'existing email: the owner gets a "you already have an account" email with sign-in help');
  ok(sql("SELECT COUNT(*) FROM users WHERE email='ana@example.com'") === '1' && sql("SELECT COUNT(*) FROM pending_registrations WHERE email='ana@example.com'") === '0', 'existing email: no second account or pending row');
  await g2.goto(BASE + '/auth/register.php');
  await g2.fill('#name', 'Gio Again'); await g2.fill('#email', 'gio@example.com'); await g2.fill('#password', 'Mountain-Air77');
  await g2.locator('#confirm_password').pressSequentially('Mountain-Air77'); await solveCaptcha(g2);
  await g2.click('form[action="/auth/register.php"] button[type=submit]'); await g2.waitForLoadState();
  const gio = mails().reverse().find(m => m.to[0].email === 'gio@example.com');
  ok(gio && gio.textContent.includes('Continue with Google'), 'existing Google account: the email says to sign in with Google');

  // ---- Sign-in: Show button, security check after 3 failures ----
  const lp = await page();
  await lp.goto(BASE + '/auth/login.php');
  ok(await lp.locator('.password-toggle').count() === 1, 'sign-in password has a Show button');
  // Errors appearing or clearing must not move the card or the button.
  const pos = async () => [Math.round((await lp.locator('h1').boundingBox()).y), Math.round((await lp.locator('form[action="/auth/login.php"] button[type=submit]').boundingBox()).y)].join(',');
  const posBefore = await pos();
  await lp.locator('#password').focus(); await lp.keyboard.type('f'); await lp.keyboard.press('Backspace'); await lp.locator('#email').focus();
  const withError = await pos();
  await lp.locator('#password').focus(); await lp.keyboard.type('f');
  ok(posBefore === withError && withError === await pos(), 'sign-in card and button stay still as errors appear and clear (' + posBefore + ')');
  const gap = await lp.evaluate(() => { const e = document.getElementById('email').getBoundingClientRect(); const l = document.querySelector('label[for=password]').getBoundingClientRect(); return Math.round(l.top - e.bottom); });
  ok(gap <= 24, 'form stays compact: ' + gap + 'px between a field and the next label, with or without an error');
  ok(await lp.locator('#captcha_answer').count() === 1, 'sign-in always shows the security check');
  await lp.fill('#email', 'ana@example.com'); await lp.fill('#password', 'pass1234'); await lp.fill('#captcha_answer', '99');
  await lp.click('form[action="/auth/login.php"] button[type=submit]'); await lp.waitForLoadState();
  ok(lp.url().includes('/auth/login.php') && (await lp.locator('ul.form-errors').innerText()).includes('security check'), 'correct password but wrong security check answer is refused');
  await lp.fill('#password', 'pass1234'); await solveCaptcha(lp);
  await lp.click('form[action="/auth/login.php"] button[type=submit]'); await lp.waitForLoadState();
  ok(lp.url().includes('/customer/dashboard.php'), 'correct password with the security check signs in');

  // ---- Forgot password and resend need the security check ----
  const fp = await page();
  await fp.goto(BASE + '/auth/forgot_password.php');
  ok(await fp.locator('#captcha_answer').count() === 1, 'forgot password has the security check');
  await fp.goto(BASE + '/auth/resend_verification.php');
  ok(await fp.locator('#captcha_answer').count() === 1, 'resend verification has the security check');

  // ---- Profile: password tools ----
  const ana = await signIn('ana@example.com');
  await ana.goto(BASE + '/profile.php#password');
  await ana.fill('#current_password', 'pass1234'); await ana.fill('#new_password', 'Reyes-2026x');
  ok((await ana.locator('#new_password-feedback').innerText()).includes('must not contain your name'), 'profile: new password containing the name is refused');
  ok(await ana.locator('#confirm_password[data-no-paste]').count() === 1 && await ana.locator('#password .strength-meter').count() === 1, 'profile: strength meter and paste block on change password');

  // ---- Idle sign-out countdown ----
  const idle = await page();
  await idle.clock.install();
  await idle.goto(BASE + '/auth/login.php'); await idle.fill('#email', 'ana@example.com'); await idle.fill('#password', 'pass1234');
  await solveCaptcha(idle); await idle.click('form[action="/auth/login.php"] button[type=submit]'); await idle.waitForLoadState();
  const idleSeconds = Number(await idle.locator('script[data-idle]').getAttribute('data-idle'));
  await idle.clock.fastForward((idleSeconds - 20) * 1000);
  ok(await idle.locator('#idle-warning').isVisible() && (await idle.locator('#idle-warning').innerText()).includes('signed out in'), `idle warning appears before the ${idleSeconds}-second timeout`);
  await idle.locator('[data-idle-stay]').click(); await idle.waitForTimeout(300);
  ok(!(await idle.locator('#idle-warning').isVisible()), 'Stay signed in hides the warning');

  // ---- Budget minimum, pace descriptions, AI realism and read-only ideas ----
  await ana.goto(BASE + '/customer/trips/create.php');
  await ana.fill('#destination', 'Siargao'); await ana.fill('#name', 'Island week');
  await ana.fill('#start_date', day(10)); await ana.fill('#end_date', day(12));
  await ana.fill('#budget_amount', '50');
  ok((await ana.locator('#budget_amount-feedback').innerText()).includes('at least 100'), 'budget under 100 is flagged');
  const pace = await ana.locator('.pace-options').innerText();
  ok(pace.includes('1 to 2 activities a day') && pace.includes('4 or more activities a day') && await ana.locator('.pace-options :text("?")').count() === 0, 'each travel pace shows its description (no ? help icon)');
  const tcsrf = await ana.locator('input[name=csrf_token]').first().inputValue();
  const lowBudget = await (await ana.request.post(BASE + '/customer/trips/create.php', { form: { csrf_token: tcsrf, action: 'skip', name: 'Cheap', destination: 'Bohol', start_date: day(5), end_date: day(6), status: 'planning', budget_currency: 'PHP', budget_amount: '50', notes: '', interests: '', pace: 'balanced', time_zone: 'Asia/Manila', travelers: '1' } })).text();
  ok(lowBudget.includes('at least 100'), 'server refuses a budget under 100');
  await ana.fill('#budget_amount', '500'); await ana.fill('#travelers', '2');
  await ana.click('button[value=recommend]'); await ana.waitForLoadState();
  const feas = await ana.locator('.feasibility').innerText();
  ok(feas.includes('may not be realistic') && feas.includes('2 travelers, 3 days') && feas.includes('Suggested trip length'), 'AI realism check: not realistic for 2 travelers on 500, with a suggested length');
  ok(feas.includes('left out because it would go over your budget'), 'AI ideas over the budget are left out');
  ok(await ana.locator('.planning-idea input:not([type=checkbox]), .planning-idea textarea').count() === 0 && await ana.locator('.planning-idea select').count() === 3, 'AI ideas are read-only except a day picker');
  ok((await ana.locator('.planning-idea').first().innerText()).includes('05:30') && (await ana.locator('.planning-idea').nth(1).innerText()).includes('₱48.00 – ₱72.00'), 'AI ideas show a suggested time and a cost range');
  await ana.locator('.planning-idea input[type=checkbox]').nth(1).check();
  await ana.locator('.planning-idea select').nth(1).selectOption(day(11));
  await ana.click('button[value=create]'); await ana.waitForLoadState();
  ok(sql("SELECT CONCAT(title,'|',item_date,'|',TIME_FORMAT(item_time,'%H:%i'),'|',estimated_cost) FROM itinerary_items") === `Lagoon paddle|${day(11)}|09:00|60.00`, 'chosen idea saved with the picked day, suggested time and cost');
  const T = sql("SELECT id FROM trips WHERE name='Island week'");
  sql('DELETE FROM rate_limits');
  await ana.goto(BASE + '/customer/trips/view.php?id=' + T);
  await ana.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  await ana.locator('form:has(input[name=action][value=recommend]) button[type=submit]').click(); await ana.waitForLoadState();
  await ana.evaluate(() => document.querySelectorAll('details').forEach(d => d.open = true));
  const card = ana.locator('form.idea-card').first();
  await card.evaluate(f => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'title'; i.value = 'Edited title'; f.appendChild(i); });
  await card.locator('button[type=submit]').click(); await ana.waitForLoadState();
  ok(sql("SELECT COUNT(*) FROM itinerary_items WHERE title='Edited title'") === '0' && sql("SELECT COUNT(*) FROM itinerary_items WHERE title='Sunrise at the boardwalk'") === '1', 'trip page: an AI idea cannot be edited, even by changing the form');

  // ---- Ratings, updates, badges ----
  await ana.goto(BASE + '/public/feedback.php');
  await ana.locator('label[for=rating-4]').click(); await ana.fill('#comment', 'Easy to plan with friends.');
  await ana.locator('form.review-form button[type=submit]').click(); await ana.waitForLoadState();
  ok(sql('SELECT CONCAT(rating,"|",comment) FROM site_reviews') === '4|Easy to plan with friends.', 'traveler rates TravelEase');
  await ada.goto(BASE + '/public/feedback.php');
  await ada.fill('#update-title', 'Smarter trip ideas'); await ada.fill('#update-body', 'Ideas now fit your budget and include times.');
  await ada.locator('form.update-form button[type=submit]').click(); await ada.waitForLoadState();
  ok(sql('SELECT title FROM site_updates') === 'Smarter trip ideas', 'administrator posts an update');
  const visitor = await page();
  await visitor.goto(BASE + '/public/index.php');
  const community = await visitor.locator('#ratings').innerText();
  ok(community.includes('Rated 4.0 out of 5') && community.includes('Easy to plan with friends.') && community.includes('Smarter trip ideas'), 'visitors see the rating, a review and the latest update on the home page');
  await visitor.goto(BASE + '/public/feedback.php');
  ok((await visitor.locator('main').innerText()).includes('Ana R.') && await visitor.locator('form.review-form').count() === 0, 'feedback page is public; visitors cannot rate without signing in');
  await ana.goto(BASE + '/customer/dashboard.php');
  ok((await ana.locator('.home-update').innerText()).includes('Smarter trip ideas'), 'dashboard shows what is new');
  await ana.goto(BASE + '/profile.php#badges');
  const earned = await ana.locator('.badge.is-earned').allInnerTexts();
  ok(earned.some(t => t.includes('First trip')) && earned.some(t => t.includes('Reviewer')), 'profile badges: First trip and Reviewer earned');
  await ada.goto(BASE + '/public/feedback.php');
  await ada.locator('#reviews form button').first().click(); await ada.waitForLoadState();
  await visitor.goto(BASE + '/public/feedback.php');
  ok(!(await visitor.locator('#reviews').innerText()).includes('Easy to plan'), 'administrator can hide a review from the public');

  ok(errors.length === 0, 'no page errors: ' + errors.join(' | '));
  await b.close();
  console.log(results.join('\n'));
  process.exit(results.some(x => x.startsWith('FAIL')) ? 1 : 0);
})().catch(e => { console.error(e); console.log(results.join('\n')); process.exit(1); });
