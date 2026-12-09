// Abuse limits and support-reply rules: support messages, staff replies,
// AI trip ideas (counted in the database, so a new session does not reset
// them) and readable placeholder text.
const { chromium } = require('playwright');
const { BASE, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);

async function signIn(browser, email) {
  const ctx = await browser.newContext();
  await ctx.route(/google/, r => r.abort());
  const p = await ctx.newPage();
  await p.goto(BASE + '/auth/login.php');
  await p.fill('#email', email); await p.fill('#password', 'pass1234');
  await solveCaptcha(p); await p.click('form[action="/auth/login.php"] button[type=submit]'); await p.waitForLoadState();
  return p;
}

(async () => {
  const hash = passwordHash();
  sql(`INSERT INTO users (id,name,email,password_hash,email_verified_at,role) VALUES
       (1,'Cara','cara@example.com','${hash}',UTC_TIMESTAMP(),'customer'),
       (2,'Sam','sam@example.com','${hash}',UTC_TIMESTAMP(),'staff');
       INSERT INTO escalations (id,user_id,message,status) VALUES (1,1,'Need help with my trip','open'),(2,1,'Old question','resolved');
       INSERT INTO trips (id,user_id,name,destination,start_date,end_date,status,time_zone,budget_currency)
         VALUES (1,1,'Limits Trip','Cebu City','2027-05-01','2027-05-03','planning','Asia/Manila','PHP');
       INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (1,1,'owner');`);
  const b = await chromium.launch();

  // Placeholder text meets WCAG AA contrast (4.5:1) on the white input.
  const guest = await (await b.newContext()).newPage();
  await guest.route(/google/, r => r.abort());
  await guest.goto(BASE + '/auth/register.php');
  // getComputedStyle cannot read ::placeholder, so read the rule the page applies.
  const placeholder = await guest.evaluate(() => {
    for (const sheet of document.styleSheets) {
      for (const rule of sheet.cssRules) {
        if (rule.selectorText && rule.selectorText.includes('input::placeholder')) return rule.style.color;
      }
    }
    return null;
  });
  ok(placeholder === 'rgb(111, 109, 100)', 'placeholder colour is the AA-contrast #6f6d64: ' + placeholder);

  // Customer support messages: 20 per 5 minutes per account.
  const cara = await signIn(b, 'cara@example.com');
  await cara.goto(BASE + '/customer/dashboard.php');
  const csrf = await cara.locator('input[name=csrf_token]').first().inputValue();
  const send = (escalation_id, message) => cara.request.post(BASE + '/customer/send_escalation_message.php',
    { data: { escalation_id, message, csrf_token: csrf } });
  let allowed = 0;
  for (let i = 1; i <= 20; i++) if ((await send(1, 'Message ' + i)).status() === 200) allowed++;
  const over = await send(1, 'Message 21');
  ok(allowed === 20, 'customer can send 20 support messages in 5 minutes');
  ok(over.status() === 429 && Number(over.headers()['retry-after']) > 0, 'the 21st message is refused with Retry-After');
  ok(sql(`SELECT COUNT(*) FROM escalation_messages WHERE escalation_id=1 AND sender_type='customer'`) === '20', 'refused message is not saved');
  ok((await cara.request.post(BASE + '/customer/send_escalation_message.php',
      { data: { escalation_id: 1, message: ['not', 'text'], csrf_token: csrf } })).status() === 400, 'a non-text message is rejected');

  // Staff replies: only to an open request that exists.
  const sam = await signIn(b, 'sam@example.com');
  await sam.goto(BASE + '/staff/escalations.php');
  const staffCsrf = await sam.evaluate(() => csrfToken);
  const reply = (escalation_id, message) => sam.request.post(BASE + '/staff/send_escalation_message.php',
    { data: { escalation_id, message, csrf_token: staffCsrf } });
  ok((await reply(1, 'Hello from support')).status() === 200, 'staff replies to an open request');
  ok((await reply(2, 'Late reply')).status() === 404, 'staff cannot reply to a resolved request');
  ok((await reply(999, 'Nobody')).status() === 404, 'staff cannot reply to a request that does not exist');
  ok(sql(`SELECT COUNT(*) FROM escalation_messages WHERE sender_type='staff'`) === '1', 'only the valid reply is saved');

  // A refused reply keeps the typed text and says why.
  await sam.click('.escalation-row[data-escalation-id="1"] .escalation-summary');
  sql(`UPDATE escalations SET status='resolved' WHERE id=1`);
  const box = sam.locator('.escalation-row[data-escalation-id="1"] .escalation-reply-form input');
  await box.fill('This reply will be refused');
  await box.press('Enter');
  await sam.waitForFunction(() => document.querySelector('.escalation-row[data-escalation-id="1"] .escalation-reply-form input').validationMessage !== '');
  ok(await box.inputValue() === 'This reply will be refused', 'a refused staff reply stays in the box');
  ok((await box.evaluate(el => el.validationMessage)).includes('not open'), 'the staff member sees why it was not sent');

  // AI trip ideas: one request per 30 seconds per account, across sessions.
  const ideas = async (page) => {
    await page.goto(BASE + '/customer/trips/view.php?id=1');
    const token = await page.locator('form:has(input[name=action][value=recommend]) input[name=csrf_token]').inputValue();
    const res = await page.request.post(BASE + '/customer/trips/view.php?id=1',
      { form: { csrf_token: token, action: 'recommend', interests: 'food', pace: 'balanced' } });
    return (await res.text()).includes('Please wait a moment before requesting more ideas.');
  };
  ok(!(await ideas(cara)), 'first idea request is allowed');
  ok(await ideas(cara), 'a second request within 30 seconds is refused');
  const caraAgain = await signIn(b, 'cara@example.com');
  ok(await ideas(caraAgain), 'signing in again (a new session) does not reset the limit');

  console.log(results.join('\n')); await b.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
