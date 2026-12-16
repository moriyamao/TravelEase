<?php
/**
 * Public start page. Signed-in people go straight to their dashboard;
 * everyone else sees a preview of what TravelEase does, with sign-in and
 * sign-up calls to action. The trip shown here is sample content written
 * into this page, not data from any account.
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/auth.php';

if (is_logged_in()) {
    header('Location: /includes/redirect_dashboard.php');
    exit;
}
require_once __DIR__ . '/../includes/funnel.php';
funnel_count_view('landing_view');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/site_feedback.php';
// Ratings and news for visitors (consultation item 1). The page still
// works if the database is unreachable.
$siteRating = ['count' => 0]; $siteReviews = []; $siteUpdates = [];
try {
    $landingPdo = get_db_connection();
    $siteRating = site_rating_summary($landingPdo);
    $siteReviews = array_values(array_filter(site_recent_reviews($landingPdo, 10), fn($r) => $r['comment'] !== null && (int) $r['rating'] >= 4));
    $siteReviews = array_slice($siteReviews, 0, 3);
    $siteUpdates = site_recent_updates($landingPdo, 3);
} catch (Throwable $e) {
    error_log('TravelEase: landing ratings unavailable (' . get_class($e) . ').');
}
$lh = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TravelEase — Plan trips and events together, all in one place</title>
    <meta name="description" content="TravelEase keeps trips and events in one calm place: day-by-day plans, budgets, shared expenses, checklists, and a guest list with RSVP links.">
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/landing.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body class="landing">
    <a class="skip-link" href="#main-content">Skip to content</a>

    <header class="landing-header">
        <div class="landing-header-inner">
            <a class="app-brand" href="/public/index.php" aria-label="TravelEase home">
                <img src="/assets/images/travelease-logo-mark.svg" alt="" width="34" height="34">
                <span class="app-wordmark">Travel<span>Ease</span></span>
            </a>
            <nav class="landing-nav" aria-label="Main">
                <a href="#features">Features</a>
                <a href="#how-it-works">How it works</a>
                <a href="/public/demo.php">Demo</a>
                <a class="landing-signin" href="/auth/login.php">Sign in</a>
                <a class="landing-btn landing-btn-small" href="/auth/register.php">Sign up free</a>
            </nav>
        </div>
    </header>

    <main id="main-content" tabindex="-1">
        <section class="landing-hero">
            <div class="landing-hero-copy">
                <p class="landing-kicker">Plan · organize · go</p>
                <h1>Your trips and events, in one calm place.</h1>
                <p class="landing-lead">A weekend away, a birthday, a wedding or a company outing: dates, schedules, budgets, checklists and the people involved. TravelEase replaces the scattered notes, spreadsheets and group chats.</p>
                <div class="landing-cta-row">
                    <a class="landing-btn" href="/auth/register.php">Start planning for free</a>
                    <a class="landing-btn landing-btn-ghost" href="/public/demo.php">See a demo trip</a>
                </div>
                <p class="landing-fineprint landing-signin-line">Already have an account? <a href="/auth/login.php">Sign in</a></p>
                <p class="landing-fineprint">Free to use. Sign up with email or Google.</p>
            </div>

            <div class="landing-preview" aria-label="Preview of a sample trip in TravelEase">
                <div class="preview-window">
                    <div class="preview-bar" aria-hidden="true"><span></span><span></span><span></span></div>
                    <div class="preview-body">
                        <div class="preview-trip-head">
                            <div>
                                <p class="preview-eyebrow">Sample trip</p>
                                <p class="preview-title">A long weekend in Tokyo</p>
                                <p class="preview-meta">Tokyo, Japan · Mar 14 – Mar 17 · 4 days</p>
                            </div>
                            <span class="preview-chip">Planning</span>
                        </div>

                        <div class="preview-budget">
                            <div class="preview-budget-row"><span>Budget used</span><strong>¥86,400 of ¥120,000</strong></div>
                            <div class="preview-meter" aria-hidden="true"><span style="width:72%"></span></div>
                        </div>

                        <p class="preview-day">Day 1 · Friday</p>
                        <ol class="preview-timeline">
                            <li><time>09:00</time><div><strong>Tsukiji Outer Market</strong><small>Breakfast · ¥3,000</small></div><span class="preview-done" aria-label="Done">✓</span></li>
                            <li><time>13:00</time><div><strong>teamLab Planets</strong><small>Activity · ¥3,800</small></div></li>
                            <li><time>18:30</time><div><strong>Shibuya Sky at sunset</strong><small>Sightseeing · ¥2,200</small></div></li>
                        </ol>

                        <div class="preview-members">
                            <span class="preview-avatar" style="background:#bd4d28">M</span>
                            <span class="preview-avatar" style="background:#24745b">A</span>
                            <span class="preview-avatar" style="background:#172b42">J</span>
                            <small>3 travelers editing together</small>
                        </div>
                    </div>
                </div>
                <div class="preview-note" aria-hidden="true">
                    <strong>Heads up</strong>
                    <span>Two activities on Day 2 overlap. Move one?</span>
                </div>
            </div>
        </section>

        <section class="landing-strip" aria-label="Highlights">
            <p><strong>Itineraries</strong> by day</p>
            <p><strong>Budgets</strong> that add up</p>
            <p><strong>Shared</strong> with your group</p>
            <p><strong>RSVPs</strong> for your events</p>
        </section>

        <section class="landing-section" id="features" aria-labelledby="features-heading">
            <p class="landing-kicker">What you get</p>
            <h2 id="features-heading">Everything a plan needs, nothing it doesn't.</h2>
            <div class="landing-features">
                <article>
                    <div class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M7 3v3M17 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z"/></svg></div>
                    <h3>Day-by-day itinerary</h3>
                    <p>Add activities with times, places and costs. TravelEase warns you about overlaps and plans that fall outside your trip dates.</p>
                </article>
                <article>
                    <div class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 7h18v10H3zM3 11h18M7 15h3"/></svg></div>
                    <h3>Budget and shared expenses</h3>
                    <p>Compare planned and actual costs, split expenses equally or your own way, and see who owes what.</p>
                </article>
                <article>
                    <div class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M16 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM8 13a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM2 20c0-3 3-5 6-5s6 2 6 5M14 15c3 0 8 1 8 5"/></svg></div>
                    <h3>Plan together</h3>
                    <p>Invite friends as editors, commenters or viewers. Vote on activities, leave comments and see every change in the trip history.</p>
                </article>
                <article>
                    <div class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 7h16v3a2 2 0 0 0 0 4v3H4v-3a2 2 0 0 0 0-4Z"/><path d="M14 7v10" stroke-dasharray="2 2"/></svg></div>
                    <h3>Events with RSVPs</h3>
                    <p>Plan a party, wedding or reunion with a schedule and checklist. Send each guest a private link; they answer Going, Maybe or Can’t go without an account.</p>
                </article>
                <article>
                    <div class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 21s-7-6.5-7-12a7 7 0 0 1 14 0c0 5.5-7 12-7 12Z"/><circle cx="12" cy="9" r="2.5"/></svg></div>
                    <h3>Places and maps</h3>
                    <p>Save the places you want to visit, see them on a map, and check travel times between back-to-back stops.</p>
                </article>
                <article>
                    <div class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8Z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8Z"/></svg></div>
                    <h3>AI ideas</h3>
                    <p>Get activity ideas for a trip or a programme for an event, within your budget, plus a quick review of your plan. Nothing changes until you pick what to keep.</p>
                </article>
                <article>
                    <div class="feature-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 5h16v11H8l-4 4Z"/></svg></div>
                    <h3>Help when you need it</h3>
                    <p>Ask the built-in assistant, and reach a real person on our support team when it matters.</p>
                </article>
            </div>
        </section>

        <section class="landing-section landing-steps-section" id="how-it-works" aria-labelledby="how-heading">
            <p class="landing-kicker">How it works</p>
            <h2 id="how-heading">From "we should" to "it's happening" in three steps.</h2>
            <ol class="landing-steps">
                <li><span>01</span><h3>Create a trip or event</h3><p>Pick a place, dates and a budget. It takes under a minute.</p></li>
                <li><span>02</span><h3>Build the plan</h3><p>Add activities day by day, or start from a few AI ideas.</p></li>
                <li><span>03</span><h3>Bring your people</h3><p>Invite co-planners to vote and split costs, and send guests their RSVP links.</p></li>
            </ol>
        </section>

        <section class="landing-section landing-community" id="ratings" aria-labelledby="ratings-heading">
            <p class="landing-kicker">Travelers &amp; news</p>
            <h2 id="ratings-heading"><?php if ($siteRating['count'] > 0): ?>Rated <?= $lh(number_format($siteRating['average'], 1)) ?> out of 5 by <?= (int) $siteRating['count'] ?> traveler<?= $siteRating['count'] === 1 ? '' : 's' ?><?php else: ?>What's new on TravelEase<?php endif; ?></h2>
            <div class="landing-community-grid">
                <div>
                    <?php if ($siteRating['count'] > 0): ?><p class="landing-stars"><?= star_text((float) $siteRating['average']) ?></p><?php endif; ?>
                    <?php foreach ($siteReviews as $r): ?>
                        <blockquote class="landing-review"><p>“<?= $lh(mb_strimwidth($r['comment'], 0, 220, '…')) ?>”</p><footer><?= star_text((float) $r['rating']) ?> <?= $lh($r['display_name']) ?></footer></blockquote>
                    <?php endforeach; ?>
                    <?php if (!$siteReviews): ?><p>Reviews from travelers will appear here.</p><?php endif; ?>
                </div>
                <div>
                    <h3>Latest updates</h3>
                    <?php if (!$siteUpdates): ?><p>News about new features will appear here.</p><?php endif; ?>
                    <ul class="landing-updates">
                        <?php foreach ($siteUpdates as $u): ?>
                            <li><span><?= $lh(date('M j, Y', strtotime($u['created_at'] . ' UTC'))) ?></span><strong><?= $lh($u['title']) ?></strong><p><?= $lh(mb_strimwidth($u['body'], 0, 160, '…')) ?></p></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <p><a class="landing-link" href="/public/feedback.php">See all ratings and updates →</a></p>
        </section>

        <section class="landing-final" aria-labelledby="final-heading">
            <h2 id="final-heading">Your next trip or event is waiting.</h2>
            <p>Create a free account and start planning today.</p>
            <div class="landing-cta-row landing-cta-center">
                <a class="landing-btn landing-btn-light" href="/auth/register.php">Create a free account</a>
                <a class="landing-btn landing-btn-outline-light" href="/auth/login.php">Sign in</a>
            </div>
        </section>
    </main>

    <footer class="landing-footer">
        <p>TravelEase is a trip and event planner. It does not take payments or book flights, hotels or venues.</p>
        <p><a href="/public/information.php">Terms, privacy, AI and services</a> · <a href="/public/feedback.php">Ratings &amp; updates</a></p>
    </footer>
</body>
</html>
