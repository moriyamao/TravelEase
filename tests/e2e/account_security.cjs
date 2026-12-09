const { chromium } = require('playwright');
const { BASE, SHOTS, MAIL, STORAGE_KEYS, OUT, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const fs = require('fs');
const { execSync } = require('child_process');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);
const mails = () => fs.readFileSync(MAIL, 'utf8').trim().split('\n').filter(Boolean).map(JSON.parse);
const lastLink = (re) => { const m = mails().reverse().find(x => re.test(x.textContent)); return m ? m.textContent.match(re)[0] : null; };

(async () => {
  const b = await chromium.launch();
  // Google's sign-in script is never loaded in tests.
  const _newContext = b.newContext.bind(b);
  b.newContext = async (o) => { const ctx = await _newContext(o); await ctx.route(/accounts\.google\.com/, r => r.abort()); return ctx; };
  const errors = [];
  const newPage = async (ctx) => { const p = await ctx.newPage(); p.on('pageerror', e => { if (!/gis is not defined/.test(e.message)) errors.push(e.message); }); return p; };
  await b.newContext().then(async c => { await c.route(/google/, r => r.abort()); });
  const A = await b.newContext(); await A.route(/accounts\.google/, r => r.abort());
  const p = await newPage(A);

  // Create + verify an account
  await p.goto(BASE + '/auth/register.php');
  await p.fill('#name', 'Maria Santos'); await p.fill('#email', 'maria@example.com');
  await p.fill('#password', 'oldpass123'); await p.fill('#confirm_password', 'oldpass123');
  await solveCaptcha(p);
  await p.click('form[action="/auth/register.php"] button[type=submit]'); await p.waitForLoadState();
  await p.goto(lastLink(/http\S+verify_email\.php\?token=[a-f0-9]{64}/));

  // Login page has forgot link
  await p.goto(BASE + '/auth/login.php');
  ok(await p.locator('a[href="/auth/forgot_password.php"]').isVisible(), 'login shows Forgot password? link');

  // Forgot password: unknown email gives same message, no mail
  await p.click('a[href="/auth/forgot_password.php"]'); await p.waitForURL(/forgot_password/); await p.waitForLoadState();
  const send = p.locator('form button[type=submit]');
  ok(await send.isDisabled(), 'forgot: button disabled when empty');
  await p.fill('#email', 'ghost@example.com'); await solveCaptcha(p); await send.click(); await p.waitForLoadState();
  const ghostMsg = await p.locator('.success-message').innerText();
  ok(ghostMsg.includes('If an account uses'), 'forgot: generic message for unknown email');
  ok(!mails().some(m => m.to[0].email === 'ghost@example.com'), 'forgot: no email to unknown address');
  await p.fill('#email', 'maria@example.com'); await solveCaptcha(p); await p.click('form button[type=submit]'); await p.waitForLoadState();
  const resetLink = lastLink(/http\S+reset_password\.php\?token=[a-f0-9]{64}/);
  ok(!!resetLink, 'forgot: reset email sent to real account');
  await p.screenshot({ path: SHOTS + '/forgot-sent.png' });

  // Another device signed in with old password
  const B = await b.newContext(); await B.route(/accounts\.google/, r => r.abort());
  const other = await newPage(B);
  await other.goto(BASE + '/auth/login.php');
  await other.fill('#email', 'maria@example.com'); await other.fill('#password', 'oldpass123');
  await solveCaptcha(other); await other.click('form[action="/auth/login.php"] button[type=submit]'); await other.waitForLoadState();
  ok(other.url().includes('/customer/dashboard.php'), 'second device signed in');

  // Scanner opens link first (GET must not consume)
  const S = await b.newContext(); const sp = await S.newPage(); await sp.goto(resetLink); await S.close();
  await p.goto(resetLink);
  ok((await p.locator('h1').innerText()) === 'Choose a new password', 'reset link still works after scanner GET');
  const upd = p.locator('form button[type=submit]');
  ok(await upd.isDisabled() && await p.locator('#confirm_password').isDisabled(), 'reset: gated until valid');
  await p.fill('#password', 'short');
  ok((await p.locator('#password-feedback').innerText()).includes('at least 8'), 'reset: live password error');
  await p.fill('#password', 'newpass456'); await p.fill('#confirm_password', 'newpass456');
  await p.screenshot({ path: SHOTS + '/reset-form.png' });
  await upd.click(); await p.waitForLoadState();
  ok(p.url().includes('password_reset=1') && (await p.locator('.success-message').innerText()).includes('updated'), 'reset: redirected to sign in with success');
  ok(mails().some(m => m.subject === 'Your TravelEase password was changed'), 'reset: password changed notice emailed');
  await p.goto(resetLink);
  ok((await p.locator('h1').innerText()).includes("doesn't work"), 'reset link cannot be reused');

  // Old session kicked out
  await other.goto(BASE + '/customer/dashboard.php');
  ok(other.url().includes('signed_out=password'), 'other device signed out after reset');
  ok((await other.locator('.notice').innerText()).includes('password was changed'), 'signed-out notice shown');

  // Old password fails, new works
  await p.goto(BASE + '/auth/login.php');
  await p.fill('#email', 'maria@example.com'); await p.fill('#password', 'oldpass123');
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
  ok(await p.locator('text=Incorrect email or password').count() === 1, 'old password rejected');
  await p.fill('#password', 'newpass456');
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
  ok(p.url().includes('/customer/dashboard.php'), 'new password works');

  // Device B signs in again for the change-password check
  await other.goto(BASE + '/auth/login.php');
  await other.fill('#email', 'maria@example.com'); await other.fill('#password', 'newpass456');
  await solveCaptcha(other); await other.click('form[action="/auth/login.php"] button[type=submit]'); await other.waitForLoadState();

  // Change password from profile
  await p.goto(BASE + '/profile.php#password');
  const chg = p.locator('form[action="/account/password.php"] button[type=submit]');
  ok(await chg.isDisabled(), 'change password: disabled initially');
  await p.fill('#current_password', 'wrongpass1'); await p.fill('#new_password', 'third789x'); await p.fill('#confirm_password', 'third789x');
  await chg.click(); await p.waitForLoadState();
  ok((await p.locator('#password .form-errors').innerText()).includes('not correct'), 'change password: wrong current rejected');
  await p.fill('#current_password', 'newpass456'); await p.fill('#new_password', 'third789x'); await p.fill('#confirm_password', 'third789x');
  await p.locator('form[action="/account/password.php"] button[type=submit]').click(); await p.waitForLoadState();
  ok((await p.locator('#password .success-message').innerText()).includes('Password changed'), 'change password: success, still signed in');
  await p.screenshot({ path: SHOTS + '/profile-security.png', fullPage: true });
  await p.goto(BASE + '/customer/dashboard.php');
  ok(p.url().includes('/customer/dashboard.php'), 'current session survives own password change');
  await other.goto(BASE + '/customer/dashboard.php');
  ok(other.url().includes('signed_out=password'), 'other device signed out after profile change');

  // Change email
  await p.goto(BASE + '/profile.php#email');
  const em = p.locator('form[action="/account/email.php"] button[type=submit]');
  ok(await em.isDisabled() && await p.locator('#email_current_password').isDisabled(), 'change email: gated');
  await p.fill('#new_email', 'juan@example'); 
  ok((await p.locator('#new_email-feedback').innerText()).includes('valid email'), 'change email: live format error');
  await p.fill('#new_email', 'maria.new@example.com'); await p.fill('#email_current_password', 'third789x');
  await em.click(); await p.waitForLoadState();
  ok((await p.locator('#email .success-message').innerText()).includes('maria.new@example.com'), 'change email: confirmation sent message');
  ok(sql("SELECT email FROM users WHERE name='Maria Santos'") === 'maria@example.com', 'email unchanged before confirming');
  const confirmLink = lastLink(/http\S+confirm_email_change\.php\?token=[a-f0-9]{64}/);
  const S2 = await b.newContext(); const sp2 = await S2.newPage(); await sp2.goto(confirmLink); await S2.close();
  ok(sql("SELECT email FROM users WHERE name='Maria Santos'") === 'maria@example.com', 'scanner GET does not change email');
  await p.goto(confirmLink);
  await p.screenshot({ path: SHOTS + '/confirm-email.png' });
  await p.click('form button[type=submit]'); await p.waitForLoadState();
  ok((await p.locator('h1').innerText()) === 'Email changed', 'email change confirmed');
  ok(sql("SELECT email FROM users WHERE name='Maria Santos'") === 'maria.new@example.com', 'email updated in DB');
  ok(mails().some(m => m.to[0].email === 'maria@example.com' && m.subject === 'Your TravelEase email was changed'), 'old address notified');
  await p.goto(BASE + '/profile.php');
  ok(await p.locator('text=maria.new@example.com').count() > 0, 'profile shows new email');

  // Email taken
  sql("INSERT INTO users (name,email,password_hash,email_verified_at,role) VALUES ('Other','taken@example.com','x',UTC_TIMESTAMP(),'customer')");
  await p.goto(BASE + '/profile.php#email');
  await p.fill('#new_email', 'taken@example.com'); await p.fill('#email_current_password', 'third789x');
  await p.locator('form[action="/account/email.php"] button[type=submit]').click(); await p.waitForLoadState();
  ok((await p.locator('#email .form-errors').innerText()).includes('already uses'), 'change email: taken address refused');

  ok(errors.length === 0, 'no page JS errors: ' + errors.join(' | '));
  console.log(results.join('\n'));
  await b.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
