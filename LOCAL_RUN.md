# Run TravelEase on your own computer (no GitHub, no Render)

Everything runs on your laptop: PHP serves the site and XAMPP's MySQL holds the data.
Nothing is pushed to GitHub and the live Render site is not touched.

These changes need **no database migration**, so an existing local database keeps working.

## 1. One-time setup (Windows + XAMPP)

1. Unzip the project to `C:\xampp\htdocs\TravelEase` (replace the old files; keep your existing `.env` if you have one).
2. Open the **XAMPP Control Panel as Administrator** and press **Start** next to **MySQL**. (Apache is not needed.)
3. Create the `.env` file if you don't have one: copy `.env.example` to `.env` and set at least

   ```
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_NAME=travelease
   DB_USER=root
   DB_PASS=
   APP_SECRET=any-long-random-text-at-least-32-characters
   APP_ENV=development
   APP_URL=http://localhost:8000
   ```

   Optional, copied from Render's **Environment** tab: `GROQ_API_KEY` (AI ideas and plan review), `GOOGLE_CLIENT_ID`
   (Google button; `http://localhost:8000` must be an authorized JavaScript origin), `BREVO_API_KEY` + `MAIL_FROM_EMAIL`
   (verification emails), `GEOAPIFY_API_KEY` (place search). Never commit `.env`.

4. Only if you have **no** local `travelease` database yet, open a terminal in the project folder and run:

   ```
   C:\xampp\mysql\bin\mysql -u root < database\schema.sql
   for %m in (007 008 009 024) do C:\xampp\mysql\bin\mysql -u root travelease < database\migration_%m_*.sql
   ```

   (Or in phpMyAdmin: import `database/schema.sql`, then the four migration files 007, 008, 009 and 024.)

## 2. Start the site

Double-click **`start-local.bat`**, or in a terminal in the project folder:

```
php -S localhost:8000
```

Then open **http://localhost:8000/public/index.php**. Keep the terminal open; press `Ctrl+C` to stop.
Run it from the project folder itself, not from Apache under `/TravelEase/`, or the links break.

## 3. A test account without email

Without Brevo keys, sign-up emails are not sent. Use an existing local account, or create one and mark it verified
(phpMyAdmin > `travelease` > SQL):

```sql
-- after signing up with test@example.com, move it from pending to a real account:
INSERT INTO users (name, email, password_hash, email_verified_at, role)
SELECT name, email, password_hash, UTC_TIMESTAMP(), 'customer' FROM pending_registrations WHERE email = 'test@example.com';
DELETE FROM pending_registrations WHERE email = 'test@example.com';
```

## Notes

- Idle sign-out is now 5 minutes (`SESSION_IDLE_SECONDS=300` by default). Typing or clicking counts as activity.
  For a quick demo of the warning, set `SESSION_IDLE_SECONDS=60` in `.env`.
- The live destination map and weather need internet access (OpenStreetMap, Open-Meteo). Without it the page still works
  and shows the illustration instead of the map.
- To publish later, commit and push as usual; Render redeploys from GitHub. If Render has `SESSION_IDLE_SECONDS`
  set in its Environment tab, that value wins over the new 5-minute default.
