# End-to-end browser tests

Eleven Playwright suites cover the main flows: sign-up/sign-in and trip forms
(`signup_trip`), password reset and email change (`account_security`),
packing/exports/copy/weather/currency/demo (`trip_extras`), live validation on
the trip forms (`forms`), profile pictures in private storage (`avatar`),
abuse limits and support-reply rules (`limits`), every main page at 360,
768 and 1280 px without sideways scrolling (`responsive`), and sign-in
history, the funnel counts, admin insights and onboarding (`insights`), and
the audit log, editor permissions, invitation emails, planning reminders and
the password-differs-from-email rule (`alignment`), and the consultation fixes:
security check, pending sign-ups, password tools, idle countdown, budget
minimum, AI realism and read-only ideas, ratings, updates and badges (`consultation`), and the interface updates: dark mode, glass header, calendar, avatar crop, Load more, cost ranges, Google Maps links and the split preview (`ui_updates`).

They run automatically in GitHub Actions (`.github/workflows/tests.yml`) on
every pull request and push to `main`, against MySQL 8.4 and fake mail and
storage servers. Nothing real is emailed or stored.

## Running them locally (Linux/macOS)

`run.sh` **drops and recreates the `travelease` database** before each suite.
Use a disposable local database only.

1. Install PHP 8.2+, a local MySQL/MariaDB, Python 3 and Node 22, then
   `npm install --no-save playwright@1.63.0 && npx playwright install chromium`.
2. Create `.env` pointing at the disposable database with `APP_ENV=development`,
   `APP_URL=http://localhost:8000`, `BREVO_API_KEY=fake`,
   `BREVO_API_URL=http://127.0.0.1:8099/send`, `MAIL_FROM_EMAIL=noreply@example.com`,
   `SUPABASE_URL=http://127.0.0.1:8098`, `SUPABASE_SECRET_KEY=sb_secret_fake`
   `GEOIP_API_URL=http://127.0.0.1:8097`, `CLIENT_IP_SOURCE=none` (see the workflow for the full list).
3. Start the fake services and the app:
   ```sh
   mkdir -p work/e2e
   python3 tests/e2e/fake_mail.py work/e2e/mail.log &
   E2E_STORAGE_KEYS=$PWD/work/e2e/storage_keys.txt python3 tests/e2e/fake_storage.py &
   python3 tests/e2e/fake_geoip.py &
   python3 tests/e2e/fake_groq.py &      # with GROQ_API_KEY=fake and GROQ_API_URL=http://127.0.0.1:8096 in .env
   php -S localhost:8000 -t . &
   ```
4. Run `E2E_MYSQL_ARGS="-uroot" tests/e2e/run.sh`. Results and screenshots go
   to `work/e2e/`.

Weather and currency calls are answered by mocked responses inside the tests;
the real Open-Meteo, Frankfurter and ExchangeRate-API services are not contacted.
