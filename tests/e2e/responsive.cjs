// Responsive layout (NFR-15): every main page at 360, 768 and 1280 px wide,
// signed in where needed, with a trip that has real content. A page passes
// when it loads without errors and nothing makes the page scroll sideways.
const { chromium } = require('playwright');
const { BASE, SHOTS, sql, passwordHash, solveCaptcha } = require('./lib.cjs');
const results = []; const ok = (c, m) => results.push((c ? 'PASS ' : 'FAIL ') + m);

(async () => {
  const hash = passwordHash();
  sql(`INSERT INTO users (id,name,email,password_hash,email_verified_at,role) VALUES
       (1,'Rosa Reyes','rosa@example.com','${hash}',UTC_TIMESTAMP(),'customer'),
       (2,'Ben Santos','ben@example.com','${hash}',UTC_TIMESTAMP(),'customer');
       INSERT INTO trips (id,user_id,name,destination,start_date,end_date,status,time_zone,budget_currency,budget_amount,notes)
         VALUES (1,1,'Palawan Island Week with a fairly long trip name','El Nido, Palawan, Philippines','2027-05-01','2027-05-05',
                 'confirmed','Asia/Manila','PHP',45000,'Bring reef-safe sunscreen and cash for the island fees.');
       INSERT INTO trip_memberships (trip_id,user_id,role) VALUES (1,1,'owner'),(1,2,'editor');
       INSERT INTO itinerary_items (trip_id,item_date,item_time,end_time,title,category,location,notes,estimated_cost,sort_order) VALUES
         (1,'2027-05-01','10:30','12:00','Arrive at Lio Airport and take the van transfer','transport','Lio Airport','Flight PR 2961.',3500,1),
         (1,'2027-05-02','08:30','16:30','Island hopping Tour A','activity','Big Lagoon, Secret Lagoon','Bring dry bags.',2400,1),
         (1,'2027-05-02','15:30','17:30','Kayak at Seven Commandos Beach','activity','Seven Commandos Beach',NULL,800,2);
       INSERT INTO trip_places (trip_id,name,address,latitude,longitude,category,source,created_by)
         VALUES (1,'Nacpan Beach','Nacpan, El Nido, Palawan',11.3203,119.4170,'sightseeing','manual',1);
       INSERT INTO trip_expenses (id,trip_id,title,category,currency,amount_minor,payer_id,payer_name,split_mode)
         VALUES (1,1,'Island hopping Tour A for two travelers','activity','PHP',480000,1,'Rosa Reyes','equal');
       INSERT INTO trip_expense_shares (expense_id,traveler_id,traveler_name,amount_minor) VALUES (1,1,'Rosa Reyes',240000),(1,2,'Ben Santos',240000);
       INSERT INTO trip_references (trip_id,created_by,title,kind,provider,confirmation_code,visibility,status)
         VALUES (1,1,'Ferry to Coron','transport','Island Ferry Lines','FERRY-7781-ELNIDO','members','confirmed');
       INSERT INTO trip_packing_items (trip_id,label,created_by) VALUES (1,'Reef-safe sunscreen',1),(1,'Dry bag',1);
       INSERT INTO trip_reminders (trip_id,user_id,title,due_at) VALUES (1,1,'Pay the island environmental fee','2027-04-30 01:00:00');`);

  const pages = {
    guest: ['/public/index.php', '/public/demo.php', '/public/information.php', '/auth/login.php', '/auth/register.php', '/auth/forgot_password.php', '/public/feedback.php'],
    rosa: ['/customer/dashboard.php', '/customer/trips/create.php', '/customer/trips/view.php?id=1', '/customer/trips/edit.php?id=1',
           '/customer/trips/places.php?id=1', '/customer/trips/expenses.php?id=1', '/customer/trips/references.php?id=1',
           '/customer/trips/reminders.php?id=1', '/customer/trips/packing.php?id=1', '/customer/trips/history.php?id=1',
           '/customer/trips/share_links.php?id=1', '/customer/notifications.php', '/profile.php'],
  };
  const browser = await chromium.launch();
  for (const width of [360, 768, 1280]) {
    for (const [who, paths] of Object.entries(pages)) {
      const ctx = await browser.newContext({ viewport: { width, height: 900 } });
      // Third-party scripts and map tiles are not needed to judge layout.
      await ctx.route(url => !url.toString().startsWith(BASE), r => r.abort());
      const page = await ctx.newPage();
      const errors = []; page.on('pageerror', e => errors.push(e.message));
      if (who === 'rosa') {
        await page.goto(BASE + '/auth/login.php');
        await page.fill('#email', 'rosa@example.com'); await page.fill('#password', 'pass1234');
        await solveCaptcha(page); await page.click('form[action="/auth/login.php"] button[type=submit]'); await page.waitForLoadState();
      }
      for (const path of paths) {
        errors.length = 0;
        const res = await page.goto(BASE + path);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (width === 360) {
          await page.screenshot({ path: `${SHOTS}/responsive-${width}-${path.replace(/[^a-z0-9]+/gi, '_')}.png`, fullPage: true });
        }
        ok(res.status() === 200 && overflow <= 0 && errors.length === 0,
           `${width}px ${path}: HTTP ${res.status()}, ${overflow > 0 ? 'scrolls sideways by ' + overflow + 'px' : 'no sideways scroll'}` +
           (errors.length ? ', errors: ' + errors.join(' | ') : ''));
      }
      await ctx.close();
    }
  }
  console.log(results.join('\n')); await browser.close();
})().catch(e => { console.log(results.join('\n')); console.error(e); process.exit(1); });
process.on('exit', () => { if (results.some(r => r.startsWith('FAIL'))) process.exitCode = 1; });
