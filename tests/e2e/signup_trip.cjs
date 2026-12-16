const { chromium } = require('playwright');
const { BASE, SHOTS, MAIL, STORAGE_KEYS, OUT, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const fs = require('fs');
const results = [];
function ok(cond, msg) { results.push((cond ? 'PASS ' : 'FAIL ') + msg); }
const mails = () => fs.readFileSync(MAIL, 'utf8').trim().split('\n').filter(Boolean).map(JSON.parse);

(async () => {
  const browser = await chromium.launch();
  // Google's sign-in script is never loaded in tests.
  const _newContext = browser.newContext.bind(browser);
  browser.newContext = async (o) => { const ctx = await _newContext(o); await ctx.route(/accounts\.google\.com/, r => r.abort()); return ctx; };
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  page.on('console', m => { if (m.type() === 'error' && !/gsi|google|ERR_|Failed to load/i.test(m.text())) errors.push(m.text()); });

  // Landing
  await page.goto(BASE + '/');
  ok(page.url().endsWith('/public/index.php'), 'root redirects to landing page');
  ok(await page.locator('h1').innerText() === 'Your trips and events, in one calm place.', 'landing hero shown to guests');
  ok(await page.locator('a[href="/auth/register.php"]').count() >= 2 && await page.locator('a[href="/auth/login.php"]').count() >= 2, 'landing has sign up + sign in CTAs');
  await page.screenshot({ path: SHOTS + '/landing-desktop.png', fullPage: true });

  // Login page
  await page.goto(BASE + '/auth/login.php');
  const signIn = page.locator('form[action="/auth/login.php"] button[type=submit]');
  ok(await signIn.isDisabled(), 'sign in button disabled when empty');
  ok(await page.locator('text=Resend verification email').count() === 0, 'no resend link on fresh login page');
  ok(await page.locator('a[href^="/public/information.php"]').count() === 0, 'no terms link on login page');
  await page.fill('#email', 'nobody@example.com');
  ok(await signIn.isDisabled(), 'sign in still disabled with only email');
  await page.fill('#password', 'x');
  ok(await signIn.isDisabled(), 'sign in still disabled until the security check is answered');
  await solveCaptcha(page);
  ok(await signIn.isEnabled(), 'sign in enabled once email, password and security check are filled');

  // Register: sequential + live errors
  await page.goto(BASE + '/auth/register.php');
  const create = page.locator('form[action="/auth/register.php"] button[type=submit]');
  ok(await create.isDisabled(), 'create account disabled initially');
  ok(await page.locator('#email').isDisabled(), 'email locked until name valid');
  ok(!(await page.locator('.auth-agreement').isVisible()), 'terms agreement hidden at start');
  await page.screenshot({ path: SHOTS + '/register-empty.png' });
  await page.fill('#name', 'A');
  ok((await page.locator('#name-feedback').innerText()).includes('at least 2'), 'red error under name when too short: ' + await page.locator('#name-feedback').innerText());
  ok(await page.locator('#name-feedback.field-error').count() === 1, 'name error styled as error');
  ok(await page.locator('#email').isDisabled(), 'email still locked while name invalid');
  await page.fill('#name', 'Juan2');
  ok((await page.locator('#name-feedback').innerText()).includes('letters'), 'name rejects digits');
  await page.fill('#name', 'Juan Dela Cruz');
  ok(await page.locator('#email').isEnabled(), 'email unlocked after valid name');
  ok(await page.locator('#password').isDisabled(), 'password locked until email valid');
  await page.fill('#email', 'juan@');
  ok((await page.locator('#email-feedback').innerText()).includes('valid email'), 'email format error');
  // A live sign-up went to "gmail.con": the form now catches provider typos.
  await page.fill('#email', 'juan@gmail.con');
  ok((await page.locator('#email-feedback').innerText()).includes('Did you mean juan@gmail.com?'), 'email typo hint shown');
  ok(await page.locator('#password').isDisabled(), 'typo blocks the next field');
  await page.click('#email-feedback .field-fix');
  ok((await page.inputValue('#email')) === 'juan@gmail.com', 'one tap fixes the typo');
  // A separate session, so this direct POST does not use up this page's security check.
  const typoPage = await (await browser.newContext()).newPage();
  await typoPage.goto(BASE + '/auth/register.php');
  const typoCsrf = await typoPage.locator('input[name=csrf_token]').first().inputValue();
  const typoPost = await typoPage.request.post(BASE + '/auth/register.php', { form: { csrf_token: typoCsrf, name: 'Juan Dela Cruz', email: 'juan@gmail.con', password: 'abcdefg1', confirm_password: 'abcdefg1' } });
  ok((await typoPost.text()).includes('Did you mean juan@gmail.com?'), 'server also refuses gmail.con');
  await page.fill('#email', 'juan@example.com');
  await page.fill('#password', 'abcdefgh');
  ok((await page.locator('#password-feedback').innerText()).includes('letter and one number'), 'password strength error');
  ok(await page.locator('#confirm_password').isDisabled(), 'confirm locked until password valid');
  await page.fill('#password', 'abcdefg1');
  await page.fill('#confirm_password', 'abcdefg2');
  ok((await page.locator('#confirm_password-feedback').innerText()).includes('do not match'), 'confirm mismatch error');
  ok(await create.isDisabled(), 'create still disabled with mismatch');
  await page.screenshot({ path: SHOTS + '/register-errors.png' });
  await page.fill('#confirm_password', 'abcdefg1');
  ok(await create.isDisabled(), 'create still disabled until the security check is answered');
  await solveCaptcha(page);
  ok(await create.isEnabled(), 'create enabled when all valid');
  ok(await page.locator('.auth-agreement').isVisible(), 'terms agreement shown once form complete');
  await page.screenshot({ path: SHOTS + '/register-valid.png' });
  // Tapping again while the email is being sent must not submit twice.
  let registerPosts = 0;
  const countPosts = r => { if (r.method() === 'POST' && r.url().endsWith('/auth/register.php')) registerPosts++; };
  page.on('request', countPosts);
  await create.dblclick();
  await page.waitForURL(/check_email=1/);
  page.off('request', countPosts);
  ok(registerPosts === 1, 'double tap on Create account sends one request: ' + registerPosts);
  ok(page.url().includes('check_email=1'), 'redirected to check-email screen');
  ok((await page.locator('h1').innerText()) === 'Check your email', 'check email heading');
  ok(await page.locator('text=juan@example.com').count() > 0, 'check email shows address');
  await page.screenshot({ path: SHOTS + '/register-check-email.png' });
  let m = mails();
  ok(m.length === 1 && m[0].to[0].email === 'juan@example.com', 'verification email sent on signup');
  const link = m[0].textContent.match(/http\S+token=[a-f0-9]{64}/)[0];

  // Login before verify
  await page.goto(BASE + '/auth/login.php');
  await page.fill('#email', 'juan@example.com');
  await page.fill('#password', 'abcdefg1');
  await solveCaptcha(page); await signIn.click();
  await page.waitForLoadState();
  ok(await page.locator('text=Please verify your email').count() === 1, 'unverified login error');
  ok(await page.locator('button:has-text("Resend verification email")').isVisible(), 'resend button appears only for unverified error');
  await page.screenshot({ path: SHOTS + '/login-unverified.png' });

  // Re-register same unverified email after cooldown should resend; within cooldown it should not double-send
  // Verify link (simulate a scanner opening it first, then the user)
  const scanner = await browser.newContext();
  const sp = await scanner.newPage();
  await sp.goto(link);
  ok((await sp.locator('main').innerText()).includes('Your email is verified'), 'first open verifies');
  await sp.goto(link);
  ok((await sp.locator('main').innerText()).includes('already verified'), 'second open says already verified (not invalid)');
  await sp.screenshot({ path: SHOTS + '/verify-again.png' });
  await sp.goto(BASE + '/auth/verify_email.php?token=' + '0'.repeat(64));
  ok((await sp.locator('main').innerText()).includes('invalid or has expired'), 'bad token still invalid');
  await scanner.close();

  // Login works
  await page.goto(BASE + '/auth/login.php');
  await page.fill('#email', 'juan@example.com');
  await page.fill('#password', 'abcdefg1');
  await solveCaptcha(page); await signIn.click();
  await page.waitForLoadState();
  ok(page.url().includes('/customer/dashboard.php'), 'verified user signs in to dashboard');
  await page.goto(BASE + '/public/index.php');
  ok(page.url().includes('/customer/dashboard.php'), 'signed-in user skips landing page');

  // Trip create
  await page.goto(BASE + '/customer/trips/create.php');
  const recommend = page.locator('button[value=recommend]');
  const skip = page.locator('button[value=skip]');
  ok(await recommend.isDisabled() && await skip.isDisabled(), 'trip buttons disabled initially');
  ok(await page.locator('#name').isDisabled(), 'trip name locked until destination valid');
  await page.fill('#destination', 'T');
  ok((await page.locator('#destination-feedback').innerText()).includes('at least 2'), 'destination min error');
  await page.fill('#destination', 'Tokyo, Japan');
  await page.fill('#name', 'Tokyo weekend');
  await page.fill('#start_date', '2027-03-17');
  await page.fill('#end_date', '2027-03-14');
  ok((await page.locator('#end_date-feedback').innerText()).includes('cannot be before'), 'return before departure error: ' + await page.locator('#end_date-feedback').innerText());
  ok(await skip.isDisabled(), 'still disabled with bad dates');
  await page.fill('#end_date', '2028-04-14');
  ok((await page.locator('#end_date-feedback').innerText()).includes('365'), 'trip too long error');
  await page.fill('#end_date', '2027-03-20');
  await page.fill('#budget_amount', '25k');
  ok((await page.locator('#budget_amount-feedback').innerText()).includes('number'), 'budget format error');
  await page.screenshot({ path: SHOTS + '/trip-errors.png', fullPage: true });
  await page.fill('#budget_amount', '25,000.50');
  ok(await skip.isEnabled() && await recommend.isEnabled(), 'trip buttons enabled when valid');
  await skip.click();
  await page.waitForLoadState();
  await page.locator('button[value=create]').click();
  await page.waitForLoadState();
  ok(/\/customer\/trips\/view\.php\?id=\d+/.test(page.url()), 'trip created: ' + page.url());
  const tripId = page.url().match(/id=(\d+)/)[1];

  await page.goto(BASE + '/customer/trips/edit.php?id=' + tripId);
  ok((await page.locator('#budget_amount').inputValue()) === '25000.50', 'budget with comma stored normalized');
  const save = page.locator('form[action^="/customer/trips/edit.php"] button[type=submit]');
  ok(await save.isEnabled(), 'edit save enabled for valid existing trip');
  await page.fill('#name', '');
  ok(await save.isDisabled() && (await page.locator('#name-feedback').innerText()).includes('required'), 'edit shows required error live');
  ok(await page.locator('#destination').isDisabled(), 'edit locks later fields while name empty');

  // Stale edits: a second tab cannot silently overwrite newer saved details.
  const editUrl = BASE + '/customer/trips/edit.php?id=' + tripId;
  const saveSel = 'form[action^="/customer/trips/edit.php"] button[type=submit]';
  const notesNow = () => sql(`SELECT notes FROM trips WHERE id=${tripId}`);
  const tabA = await page.context().newPage(); const tabB = await page.context().newPage();
  await tabA.goto(editUrl); await tabB.goto(editUrl);
  await tabA.fill('#notes', 'Saved from tab A'); await tabA.locator(saveSel).click(); await tabA.waitForLoadState();
  ok(notesNow() === 'Saved from tab A', 'first tab saves its change');
  await tabB.fill('#notes', 'Typed in tab B');
  const [stale] = await Promise.all([
    tabB.waitForResponse(r => r.url().includes('/customer/trips/edit.php') && r.request().method() === 'POST'),
    tabB.locator(saveSel).click(),
  ]);
  await tabB.waitForLoadState();
  ok(stale.status() === 409, 'stale tab save returns 409');
  ok((await tabB.locator('.form-errors').innerText()).includes('changed after you opened it'), 'stale tab explains the conflict');
  ok(notesNow() === 'Saved from tab A', 'newer saved details are kept');
  ok((await tabB.locator('#notes').inputValue()) === 'Typed in tab B', 'typed work stays in the stale tab');
  await tabB.locator(saveSel).click(); await tabB.waitForLoadState();
  ok(notesNow() === 'Typed in tab B', 'an explicit second save replaces the details');
  await tabA.close(); await tabB.close();

  // Mobile landing
  const mctx = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2 });
  const mp = await mctx.newPage();
  await mp.goto(BASE + '/public/index.php');
  const overflow = await mp.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
  ok(!overflow, 'landing has no horizontal scroll on phone');
  await mp.screenshot({ path: SHOTS + '/landing-mobile.png', fullPage: true });
  await mp.goto(BASE + '/auth/register.php');
  const overflow2 = await mp.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
  ok(!overflow2, 'register has no horizontal scroll on phone');

  ok(errors.length === 0, 'no JS errors: ' + errors.join(' | '));
  console.log(results.join('\n'));
  await browser.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
