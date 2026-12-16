<?php
/**
 * Public information page (no sign-in needed): Terms of Service, Privacy
 * Policy, AI disclaimer and third-party services.
 *
 * DRAFT FOR LEGAL REVIEW: written to describe what the service actually
 * does. Have a lawyer review it, especially for the Data Privacy Act of 2012
 * (RA 10173), before relying on it commercially.
 *
 * The operator name and contact addresses come from BUSINESS_NAME,
 * SUPPORT_EMAIL and PRIVACY_EMAIL, so a new owner can change them without
 * editing this page.
 */
require_once __DIR__ . '/../config/env.php';
$updated = 'December 11, 2026';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$operator = getenv('BUSINESS_NAME') ?: 'TravelEase';
$supportEmail = filter_var(getenv('SUPPORT_EMAIL') ?: '', FILTER_VALIDATE_EMAIL) ?: null;
$privacyEmail = filter_var(getenv('PRIVACY_EMAIL') ?: '', FILTER_VALIDATE_EMAIL) ?: $supportEmail;
$mailto = fn(?string $e, string $fallback) => $e !== null ? '<a href="mailto:' . $h($e) . '">' . $h($e) . '</a>' : $fallback;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Information — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/information.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <main class="info-page">
        <header class="info-header">
            <a class="info-brand-mark" href="/public/index.php"><img src="/assets/images/travelease-logo-mark.svg" alt="" width="32" height="32"><span class="app-wordmark">Travel<span>Ease</span></span></a>
            <a href="/auth/login.php">Sign in</a>
        </header>

        <h1>Terms of Service and Privacy Policy</h1>
        <p class="info-updated">Last updated: <?= htmlspecialchars($updated, ENT_QUOTES, 'UTF-8') ?></p>
        <p class="info-lead">
            TravelEase is an online planner for trips and group plans, operated by <?= $h($operator) ?> ("we", "us").
            It helps individuals and the people they invite organize schedules, budgets, shared expenses, places
            and reminders. It does not sell or book travel or tickets, take payments or move money. By creating an
            account or using TravelEase you agree to these Terms of Service, and you acknowledge how we handle your
            information as described in the Privacy Policy below. If you do not agree, please do not use the service.
        </p>

        <nav class="info-toc" aria-label="On this page">
            <a href="#terms">Terms of Service</a>
            <a href="#privacy">Privacy Policy</a>
            <a href="#ai">AI disclaimer</a>
            <a href="#services">Third-party services</a>
            <a href="#requests">Your requests and contact</a>
        </nav>

        <section id="terms" aria-labelledby="terms-heading">
            <h2 id="terms-heading">Terms of Service</h2>
            <h3>Who can use TravelEase</h3>
            <p>
                You must be at least 18 years old, or have the permission of a parent or guardian who agrees to these terms
                for you. You must give accurate account information and keep it up to date.
            </p>
            <h3>What the service is</h3>
            <p>
                You can create trips, plan a day-by-day itinerary, track a budget and shared expenses, save places on a map,
                keep bookings, set reminders and invite other TravelEase users to collaborate. Expense balances are
                informational only: TravelEase never sends, receives or holds money. Bookings are notes you enter;
                TravelEase does not make, change or verify bookings.
            </p>
            <h3>Your account</h3>
            <p>
                You sign up with an email address and password, which must be verified by email, or with Google Sign-In.
                Keep your password private. You are responsible for what is done through your account.
            </p>
            <h3>Private collaboration</h3>
            <p>
                Trips are private, not a public feed. A trip owner can invite another verified TravelEase user by their exact
                email address and give them a role: Editor (changes the itinerary, expenses, places and references), Commenter
                (votes and comments) or Viewer (read only). Everyone on a trip can see its shared details, such as the
                itinerary, comments, expenses, saved places and activity history, except bookings marked as limited
                or private, and other members' personal reminders. The owner can change roles, remove members and transfer
                ownership. Access ends as soon as someone is removed or leaves.
            </p>
            <h3>Acceptable use</h3>
            <p>
                Don't use TravelEase to harass others, store unlawful content, try to access trips or accounts that aren't
                yours, or overload or attack the service. Accounts that do may be suspended or deleted by an administrator.
            </p>
            <h3>Your content</h3>
            <p>
                You keep ownership of what you add to TravelEase. You give us permission to store, process and display it only
                as needed to run the service for you and the people you share it with. You are responsible for having the right
                to share what you upload, including other people's details.
            </p>
            <h3>Service availability and disclaimer</h3>
            <p>
                TravelEase is provided "as is" and "as available". We work to keep it running, but features may change or be
                removed, the service may be temporarily unavailable, and reminders and emails can be late or not arrive. AI
                suggestions, place details, weather and exchange rates come from third parties and may be wrong. Keep your own
                copies of anything important, such as tickets, booking confirmations and travel documents, and check details
                yourself before relying on them.
            </p>
            <h3>Limitation of liability</h3>
            <p>
                To the extent allowed by law, we are not liable for indirect or consequential losses, or for losses caused by
                information you or other users enter, by third-party services, or by events outside our reasonable control.
                Nothing in these terms limits rights you have under Philippine consumer protection law that cannot be waived.
            </p>
            <h3>Suspension and termination</h3>
            <p>
                You can stop using TravelEase and delete your account at any time from your Profile page. We may suspend or
                close accounts that break these terms or put other users or the service at risk.
            </p>
            <h3>Changes to these terms</h3>
            <p>
                We may update these terms. The date at the top shows the latest version. For significant changes we will give
                notice in the app before they take effect. Continuing to use TravelEase after a change means you accept it.
            </p>
            <h3>Governing law</h3>
            <p>These terms are governed by the laws of the Republic of the Philippines.</p>
        </section>

        <section id="privacy" aria-labelledby="privacy-heading">
            <h2 id="privacy-heading">Privacy Policy</h2>
            <p>
                <?= $h($operator) ?> is the personal information controller for TravelEase. We process personal information in line
                with the Data Privacy Act of 2012 (Republic Act No. 10173) and its implementing rules.
            </p>
            <h3>What is stored</h3>
            <ul>
                <li>Your account: name, email address, a hashed password (or your Google account ID), role, email-verification status and notification settings.</li>
                <li>An optional profile picture you upload, stored in private file storage (Supabase) and shown only to you.</li>
                <li>Sign-in history: for each sign-in attempt to your account, the time, whether it worked, the method (password or Google), your IP address and your browser's description. It is kept for 90 days. You can see your own history on your Profile page, and it is included in "Download my data". An approximate city-level location is looked up for display (see ipapi.co below) and cached for 30 days.</li>
                <li>Daily totals of landing page views, demo views, sign-ups, verified emails and first trips. These are counts only, with no cookies, IP addresses or account links.</li>
                <li>Trip content you and your co-travellers enter: trip details and time zone, itinerary activities, votes and comments, budgets and expenses, saved places, bookings, reminders and invitations.</li>
                <li>An activity history for each trip, and in-app notifications. These use general wording and do not copy comment text, booking codes or reminder titles.</li>
                <li>Support conversations that are passed to staff (see the AI disclaimer).</li>
            </ul>
            <h3>Who can see it</h3>
            <ul>
                <li>Trip members see a trip's shared content according to their role, as described above.</li>
                <li>Personal reminders are visible only to the person they belong to, not even the trip owner.</li>
                <li>Support staff see the support conversations passed to them and how many trips that customer is on. They see a trip's details and itinerary only if its owner shares it from an open support request, read-only and only until the owner stops sharing, the request is resolved or the trip changes owner. They never see comments, expenses, bookings, reminders or other members' identities, and cannot change trips.</li>
                <li>Administrators can list user accounts, change roles and delete accounts, see the daily sign-up totals, and look up an account's sign-in history (times, IP addresses, approximate locations and browsers) to investigate account security.</li>
            </ul>
            <h3>Private attachments</h3>
            <p>
                Travel-document attachments are stored in a private Supabase Storage bucket. They follow their booking
                reference's visibility; every download checks current membership and permissions. Public share links,
                support staff, administrators and the AI assistant do not receive these files. Allowed types are PDF,
                JPEG and PNG up to 2 MB. File-type checks are not malware scanning; download only files you trust.
                Removing an attachment, its reference, its trip or its uploader account immediately ends access through
                TravelEase. The scheduled cleanup then removes the stored file, normally within a few minutes; outages
                or delayed schedules can postpone physical deletion. Downloaded copies cannot be recalled.
                Account exports include visible attachment metadata; download the files separately before deleting your account.
            </p>
            <h3>Share links</h3>
            <p>
                A trip's owner can create share links that last 1 or 7 days. Anyone who has a link can use it until it expires
                or the owner revokes it. Transferring the trip's ownership or removing a member also revokes all of that trip's
                links. A <strong>view-only link</strong> shows, without signing in, the destination, the trip dates, the time zone
                and each activity's date, times, title and location. It never shows the trip name, notes, costs, budgets,
                comments, votes, members, bookings or reminders. A <strong>join link</strong> shows the destination and
                dates, and lets a signed-in, verified customer join the trip as a Viewer after confirming.
            </p>
            <p>
                The secret part of a link sits after the <code>#</code>, which browsers don't send to the server, so it stays out
                of server logs. Only a scrambled (hashed) copy is stored, so TravelEase can't show a link again after it is
                created. The share page loads nothing from other sites and asks browsers and search engines not to keep or
                index it. To limit guessing, each network can open share links only a limited number of times per minute.
            </p>
            <h3>Cookies</h3>
            <p>
                TravelEase uses one session cookie to keep you signed in. It ends when you close your browser and cannot be read by
                page scripts. TravelEase does not use advertising or analytics cookies. Google's sign-in script, loaded on the
                sign-in and profile pages, is covered by Google's own policies.
            </p>
            <h3>Storage and security</h3>
            <p>
                Passwords are hashed, pages are served over HTTPS, sign-up and sign-in are protected by a security check, and
                every trip page checks your access. Sign-ups that are never verified are deleted after 48 hours. We have not yet
                had an independent security audit. If a personal data breach occurs that the law requires us to report, we will
                notify the National Privacy Commission and affected users within the period the law sets.
            </p>
            <h3>Email</h3>
            <p>
                Email is used to verify your address and, only if you turn it on in your notification settings, to tell you a
                reminder is due. Reminder emails are off by default and say only that a reminder is due, with a link to sign in.
                TravelEase does not send marketing email.
            </p>
            <h3>Why we use your information</h3>
            <ul>
                <li>To provide the service you signed up for: your account, your plans and sharing them with the people you choose.</li>
                <li>To keep accounts and the service secure: sign-in history, security checks, rate limits and the audit log.</li>
                <li>With your consent, which you can withdraw at any time in your settings: optional reminder emails.</li>
            </ul>
            <h3>How long we keep it</h3>
            <p>
                Account and plan content stays until you delete it or your account. Sign-in history is kept for 90 days, cached
                approximate locations for 30 days, and unverified sign-ups for 48 hours. Our hosting providers keep their own
                backups for limited periods under their policies.
            </p>
            <h3>Information sent abroad</h3>
            <p>
                Our hosting, database, file storage, email and AI providers are mostly in the United States, so your information
                is processed there under their security and privacy commitments (see Third-party services).
            </p>
            <h3>Your rights</h3>
            <p>
                Under the Data Privacy Act you have the right to be informed, to access your information, to object, to have
                errors corrected, to have your information erased or blocked, to data portability, and to claim damages. You can
                use most of these yourself: edit your profile, download your data as a file, and delete your account on your
                Profile page. For anything else, contact us (see below). You may also file a complaint with the National Privacy
                Commission (privacy.gov.ph).
            </p>
        </section>

        <section id="ai" aria-labelledby="ai-heading">
            <h2 id="ai-heading">AI disclaimer</h2>
            <p>TravelEase uses Groq, a third-party AI service, for three features. AI answers can be wrong, out of date or incomplete.</p>
            <h3>Support assistant</h3>
            <p>
                When you send a message to the support chat, that message is sent to Groq to draft an answer. Earlier messages are
                not sent with it. Some topics, and requests the assistant can't answer, are passed to human support staff. When that
                happens, your message is saved so staff can read and reply to it. Don't put passwords, payment details or other
                sensitive information in the chat.
            </p>
            <h3>Trip ideas</h3>
            <p>
                When you ask for activity ideas, only the trip's destination, dates, currency, budget, and the interests and pace you
                choose are sent to Groq. Names, emails, notes, comments, expenses, bookings and reminders are not sent.
                Ideas are drafts: nothing is added to your trip until someone with permission reviews it and chooses to add it.
                Check opening hours, prices, safety and travel requirements yourself before relying on any suggestion.
            </p>
            <h3>Plan review</h3>
            <p>
                When an owner or editor presses "Review my plan", Groq receives the trip's destination, dates, time zone, currency,
                budget and cost totals, and for each activity its title, date, start and end time, category, saved place name and
                estimated cost, plus the app's own schedule warnings. Notes, comments, votes, expenses, bookings,
                reminders and member names or emails are not sent. Groq returns budget tips, ideas and suggested time changes.
                A time change is only made when someone with permission presses Apply on it. It is refused if the trip or any of its
                activities changed after the review, and applying one change ends that review. Suggestions are not saved; they disappear after 30 minutes. Each account can request up
                to five reviews an hour.
            </p>
        </section>

        <section id="services" aria-labelledby="services-heading">
            <h2 id="services-heading">Third-party services</h2>
            <dl class="info-services">
                <dt>Render</dt>
                <dd>Hosts the TravelEase web application, in the United States.</dd>
                <dt>Aiven</dt>
                <dd>Hosts the MySQL database that stores the information described above, in the United States.</dd>
                <dt>Supabase Storage</dt>
                <dd>Stores uploaded travel-document files in a private bucket in the United States. Our PHP server sends and retrieves the files; your browser receives an authorized download from TravelEase, not a public storage link.</dd>
                <dt>Groq</dt>
                <dd>AI service for the support assistant, trip ideas and plan review (see the AI disclaimer).</dd>
                <dt>Brevo</dt>
                <dd>Sends verification emails and, if you opt in, reminder emails. It receives your name, email address and the email's content.</dd>
                <dt>EmailJS and jsDelivr</dt>
                <dd>The support chat loads the EmailJS browser library from jsDelivr, so your browser contacts that CDN directly. After a support message is saved for staff, your browser also attempts an optional email notification through EmailJS, sending your name, email address, message and a timestamp generated by your browser to EmailJS and its connected email provider. These browser connections expose connection information such as your IP address to the services contacted. Email failure does not remove the saved support conversation.</dd>
                <dt>Google Sign-In</dt>
                <dd>Optional sign-in. Google confirms your account and shares your name, email address and Google account ID with TravelEase.</dd>
                <dt>Geoapify</dt>
                <dd>Place search, nearby search and travel-time estimates. It receives only the search text you type, a saved place's coordinates for a nearby search, or two saved places' coordinates when a member checks travel times, from our server. Trip notes, activity titles and member details are not sent.</dd>
                <dt>OpenStreetMap and Leaflet</dt>
                <dd>The Places &amp; map page and the destination map on the Plan a trip and Edit trip pages load the Leaflet map library from unpkg.com and map images from OpenStreetMap's tile servers. Your browser connects to them directly, so they receive your IP address and the map area you view. Directions links open OpenStreetMap in a new tab. Place names in the itinerary and in AI ideas link to Google Maps, which opens in a new tab only when you click one.</dd>
                <dt>Open-Meteo</dt>
                <dd>When a trip's dates fall within the next 16 days, the trip page asks Open-Meteo for a weather forecast. While you type a destination on the Plan a trip or Edit trip page, your browser also sends the place name to Open-Meteo to find it on the map. Your browser sends it the trip's destination text, then the matching place's coordinates. Nothing else about the trip or its members is sent, and your browser's connection exposes your IP address.</dd>
                <dt>Frankfurter</dt>
                <dd>The trip page's budget card loads European Central Bank exchange rates from Frankfurter to show totals in another currency. Your browser sends only the currency codes; amounts are converted on your device.</dd>
                <dt>ExchangeRate-API</dt>
                <dd>Supplies exchange rates for currencies the European Central Bank does not publish (Vietnamese dong, New Taiwan dollar and UAE dirham). Your browser sends only the trip's currency code.</dd>
                <dt>ipapi.co</dt>
                <dd>Gives the approximate city, region and country for the IP address of a sign-in, when you or an administrator view sign-in history. Our server sends it only that IP address. Private and local addresses are never sent, and results are cached for 30 days.</dd>
                <dt>GitHub Actions</dt>
                <dd>A scheduled job calls TravelEase regularly to process due reminders and remove retired document files, and an administrator can run a database migration check the same way. The calls carry only a secret job key, not personal information.</dd>
            </dl>
            <p>Each service handles information under its own terms and privacy policy.</p>
        </section>

        <section id="requests" aria-labelledby="requests-heading">
            <h2 id="requests-heading">Your requests and contact</h2>
            <p>
                You can edit your profile, notification settings and trip content yourself, and leave trips you don't own.
                On your Profile page you can download a copy of your data as a JSON file, and customers can delete their own
                account after confirming their password (or a recent Google sign-in). Deleting is permanent: trips you own alone
                are deleted, you are removed from other trips, and your reminders, notifications, invitations and support requests
                are deleted. Comments and expense entries keep your name so other travelers' records stay complete. If you own a
                trip that other people are on, transfer it or delete it first. Staff and administrator accounts are removed by an
                administrator.
            </p>
            <p>
                Signed-in users can reach our support team through the support chat. You can also email
                <?= $mailto($supportEmail, 'us through the support chat') ?>.
            </p>
            <p>
                <strong>Privacy and data protection requests:</strong> contact our Data Protection Officer at
                <?= $mailto($privacyEmail, 'the support chat (marked "Privacy request")') ?>. We answer requests within the
                period the law sets.
            </p>
            <p>
                This page may change as the service changes. The date at the top shows when it was last updated.
            </p>
        </section>
    </main>
</body>
</html>
