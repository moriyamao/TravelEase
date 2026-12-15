# TravelEase — Handoff Notes

Read this first when picking the project up (a new teammate, a new
conversation, or a reviewer). The README lists every feature in detail; this
file explains how the project is put together, how it is deployed, and the
decisions that should not be undone by accident. The source is always the
final authority. Last refreshed December 4, 2026.

## Who and what

- **Team project:** Mapúa University BSCS, led by Mori (Morish Alfonso
  Macayan). Direct, no fluff, wants clean intentional code; "just give me
  the code" means code blocks without explanation.
- **What it is:** a web-based trip planner. Customers plan trips (itinerary,
  budget, shared expenses, places and maps, bookings, reminders, packing
  list) and collaborate with other travelers; staff handle support
  escalations; admins manage accounts. It does **not** take payments or book
  flights or hotels.
- **Not** a clone of "Mayi – Travel Buddy": study concepts, never copy its UX
  or branding.

## Stack (fixed: do not change without explicit instruction)

PHP 8.2+ with PDO and MySQL, plain HTML/CSS/JS, no framework, no build step,
no Composer. "Apply the system prompt" to this project means apply its
*principles* (validation, error handling, no hardcoded secrets, tests), not
its tools.

## Layout

| Path | What lives there |
| --- | --- |
| `public/` | Landing page for guests (`index.php`), public demo trip (`demo.php`), information page (terms/privacy/AI/services), view-only share links |
| `auth/` | Sign-up, sign-in, Google sign-in and linking, email verification, forgot/reset password, email change confirmation |
| `account/` | Signed-in account actions: change password/email, data export, account deletion, own avatar |
| `customer/` | Dashboard, notifications, support messages; `customer/trips/` has every trip page and action endpoint |
| `staff/`, `admin/` | Support queue; user and role management |
| `includes/` | All shared logic: auth/session guards, CSRF, validation, trip permissions, storage, mail, AI, rate limits; `partials/` holds shared markup |
| `config/` | `.env` loading and the PDO connection (UTC, sql_mode fix for Aiven) |
| `jobs/` | Secret-protected endpoints run from GitHub Actions: reminders, document cleanup, database migrations |
| `database/` | `schema.sql` (fresh installs) and numbered migrations 002–033 |
| `assets/` | CSS (`tokens.css` design tokens, `app.css` shared layer, per-area files) and JS (`form-validation.js` live validation, `trip-extras.js` weather/currency) |
| `tests/` | `e2e/` browser suites that run in CI; older Windows/XAMPP baseline scripts |

## Production

| Piece | Where | Notes |
| --- | --- | --- |
| App | Render web service **TravelEase** (Docker, free plan), `https://travelease-zp7o.onrender.com` | Auto-deploys every push to `main`. Free plan sleeps when idle: the first request can take 30–50 s, so open the site before a demo. No shell. The service **TravelEase-1** is an old suspended copy. |
| Database | Aiven MySQL 8.4 (`travelease`) | TLS required in production (`DB_SSL_CA_FILE`). |
| Files | Supabase Storage, private bucket `travelease-documents` | Trip documents and profile pictures. Render's disk is wiped on every deploy, so nothing may be stored there. |
| Email | Brevo HTTPS API | Verification, password reset, email change, reminders. Render blocks SMTP. |
| Scheduled work | GitHub Actions | `reminders.yml` (every ~5 min), `migrate.yml` (manual), `tests.yml` (every PR and push to `main`). Jobs authenticate with the `REMINDER_JOB_SECRET` repository secret, which must match Render's. |
| Other services | Google Identity, Groq (via server), Geoapify (via server), ipapi.co (via server, sign-in locations), OpenStreetMap/Leaflet, Open-Meteo, Frankfurter, ExchangeRate-API, EmailJS | Each is listed on `public/information.php`. |

Settings live in Render's Environment tab and in `.env` locally (copy
`.env.example`; `.env` is never committed or exported).

## Changing the database

1. Add `database/migration_NNN_description.sql`, and the same change to
   `schema.sql` for fresh installs.
2. Render has no shell and the Docker image leaves out `database/`, so the
   live database is changed through `jobs/migrate.php`. Add the migration's
   check to `MIGRATE_CHECKS`, and its SQL (identical to the file) to
   `MIGRATE_APPLY` if the job may apply it.
3. Merge the migration **before** the code that needs it. Once Render shows
   the deploy as live, run **Actions → Database migrations → Run workflow**
   with `check` to see what is missing, then `apply`.
4. The job applies only allowlisted migrations, only when missing, and is
   safe to run twice. Migration 014 changes data only and is not checked.

As of December 9, 2026 the live database has every migration through 033; 034 (audit log, planning reminders) is applied right after its PR merges.

## Tests

- **CI:** `.github/workflows/tests.yml` runs a PHP syntax check and eleven
  Playwright suites on every pull request, against MySQL 8.4
  with fake mail and storage servers. A red ✗ on a PR means don't merge.
- **Locally:** see `tests/e2e/README.md`. `run.sh` drops and recreates the
  `travelease` database, so use a disposable one.
- Weather and currency are tested with mocked responses; Google sign-in is not
  tested automatically.

## Decisions already made (don't re-litigate)

- **Security first:** prepared statements only; CSRF on every POST; session
  regenerated at sign-in; 5-minute idle sign-out (typing or clicking counts as activity); IDOR prevention through
  `includes/trip_membership.php` on every trip page and action (non-members
  get 404, members without the permission get 403). Hiding a button is never
  the access check.
- **Trip roles:** Owner (everything), Editor (itinerary, places, expenses,
  packing), Commenter (vote and comment), Viewer (read only). Ownership comes
  from `trips.user_id`. Any member can copy a trip into a new trip they own.
- **Accounts:** emails lowercase everywhere; roles are never taken from the
  client; Google accounts are never auto-linked to a password account by email
  (linking needs the password). A password change or reset signs out every
  other session (credential fingerprint checked on each request).
- **IP addresses** are personal data. Sign-in history stores them for 90 days, labelled "reported" when they come from Render's `X-Forwarded-For` (unverifiable), and they are never used for blocking; per-IP limits use only `client_ip()`. Locations are city level, looked up on view and cached 30 days. The funnel stores counts only.
- **No enumeration:** sign-up, resend verification and forgot password show
  the same message whether or not an account exists.
- **Links in emails** (verification, reset, email change) are single-use,
  stored only as hashes, and survive mail scanners: reset and email-change
  links act only on a form POST; a verification link already used by a scanner
  says "already verified".
- **Validation:** the server always re-checks. Forms opt into live checks with
  `data-live-validate` (`data-sequential` unlocks fields in order); keep the
  client rules identical to the PHP validators. Limits: full name 2–60
  letters; password 8–72 characters with a letter and a number; trip name and
  destination 2–150; trips up to 365 days between 2000 and 2100.
- **Timestamps** are UTC in storage; each trip has an IANA time zone used for
  display, reminders and calendar export.
- **Database types:** `INT UNSIGNED` ids; `utf8mb4_unicode_ci`; role is an
  ENUM (fixed small set).

## Local environment (hard-won details)

- Windows/XAMPP path: `C:\xampp\htdocs\TravelEase`. Run with
  `php -S localhost:8000` from the project root, not Apache under a subfolder
  (root-relative links like `/auth/login.php` break there).
- Two PHP installs on Mori's machine: XAMPP's PHP 8.2 and WinGet PHP 8.4;
  `php -S` uses the WinGet one. Its `php.ini` needs `curl`, `openssl`,
  `fileinfo` and `pdo_mysql` enabled, with `curl.cainfo`/`openssl.cafile`
  pointing at a downloaded `cacert.pem`, or Google and Brevo calls fail with
  SSL errors.
- Start the XAMPP Control Panel **as Administrator**, or MySQL silently fails
  to start.
- Google OAuth must list every origin that shows the sign-in button
  (`http://localhost:8000` and the Render URL) under Authorized JavaScript
  origins in Google Cloud Console; add new origins there first. If the consent
  screen is still in Testing mode, only listed test users can sign in with
  Google.

## Known limitations

- Free Render plan: cold starts, and one instance.
- Profile pictures uploaded before December 4, 2026 were on Render's disk and
  are gone; those users see their initial until they upload again.
- Per-IP rate limits are off on Render (`CLIENT_IP_SOURCE=none`) because the
  visitor's IP cannot be verified there; per-account and per-email limits
  still apply.
- Weather needs a destination Open-Meteo can find; currency conversion is for
  planning only (reference rates, not bank rates).
