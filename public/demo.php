<?php
/**
 * Public, read-only demo trip. Everything here is sample content written
 * into this page; no account, database or form is involved.
 */
$days = [
    ['Fri, Mar 14', [
        ['09:00', '10:30', 'Tsukiji Outer Market breakfast', 'Tsukiji, Chuo City', 'Food', 3000, true],
        ['13:00', '15:00', 'teamLab Planets', 'Toyosu, Koto City', 'Activity', 3800, true],
        ['18:30', '20:00', 'Shibuya Sky at sunset', 'Shibuya Scramble Square', 'Sightseeing', 2200, false],
    ]],
    ['Sat, Mar 15', [
        ['08:30', '11:00', 'Meiji Jingu and Yoyogi Park', 'Shibuya City', 'Sightseeing', 0, false],
        ['12:00', null, 'Ramen in Harajuku', 'Takeshita Street', 'Food', 1500, false],
        ['16:00', '19:00', 'Akihabara and Ueno', 'Taito City', 'Shopping', 8000, false],
    ]],
    ['Sun, Mar 16', [
        ['07:30', '17:30', 'Day trip to Hakone', 'Hakone-Yumoto', 'Transport', 6100, false],
    ]],
    ['Mon, Mar 17', [
        [null, null, 'Pack up and fly home', 'Haneda Airport', 'Transport', null, false],
    ]],
];
$packing = [['Passport', 'Maria', true], ['Power adapter (Type A)', 'Ana', true], ['Suica card', 'Maria', false], ['Rain jacket', 'Anyone', false], ['Portable charger', 'Jun', false]];
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
require_once __DIR__ . '/../includes/funnel.php';
funnel_count_view('demo_view');   // a daily counter only; no cookie or personal data
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Demo trip — TravelEase</title>
    <meta name="description" content="Look around a sample TravelEase trip: a day-by-day itinerary, budget, packing list and travel group.">
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/landing.css">
    <link rel="stylesheet" href="/assets/css/extras.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body class="landing demo-page">
    <a class="skip-link" href="#main-content">Skip to content</a>
    <header class="landing-header">
        <div class="landing-header-inner">
            <a class="app-brand" href="/public/index.php" aria-label="TravelEase home">
                <img src="/assets/images/travelease-logo-mark.svg" alt="" width="34" height="34">
                <span class="app-wordmark">Travel<span>Ease</span></span>
            </a>
            <nav class="landing-nav" aria-label="Main">
                <a class="landing-signin" href="/auth/login.php">Sign in</a>
                <a class="landing-btn landing-btn-small" href="/auth/register.php">Sign up free</a>
            </nav>
        </div>
    </header>

    <main id="main-content" tabindex="-1" class="demo-main">
        <p class="demo-banner" role="note"><strong>Demo trip.</strong> This is sample content you can look around; nothing here is saved. <a href="/auth/register.php">Create a free account</a> to plan your own.</p>

        <section class="demo-hero" aria-labelledby="demo-title">
            <p class="demo-tags"><span class="chip">Planning</span><span class="chip chip-dark">3 travelers</span></p>
            <h1 id="demo-title">A long weekend in Tokyo</h1>
            <p class="demo-destination">Tokyo, Japan</p>
            <dl class="demo-facts">
                <div><dt>Dates</dt><dd>Mar 14 – 17</dd></div>
                <div><dt>Length</dt><dd>4 days</dd></div>
                <div><dt>Times shown in</dt><dd>Asia/Tokyo</dd></div>
            </dl>
        </section>

        <div class="demo-grid">
            <section class="demo-card demo-itinerary" aria-labelledby="demo-itin">
                <h2 id="demo-itin">Itinerary</h2>
                <?php foreach ($days as $i => [$label, $items]): ?>
                    <h3 class="demo-day">Day <?= $i + 1 ?> <span><?= $h($label) ?></span></h3>
                    <ol class="preview-timeline">
                        <?php foreach ($items as [$start, $end, $title, $where, $cat, $cost, $done]): ?>
                            <li>
                                <time><?= $start ? $h($start) : '—' ?></time>
                                <div><strong><?= $h($title) ?></strong><small><?= $h($cat) ?> · <?= $h($where) ?><?= $end ? ' · until ' . $h($end) : '' ?><?= $cost ? ' · ¥' . number_format($cost) : '' ?></small></div>
                                <?php if ($done): ?><span class="preview-done" aria-label="Done">✓</span><?php else: ?><span></span><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endforeach; ?>
            </section>

            <div class="demo-side">
                <section class="demo-card" aria-labelledby="demo-budget">
                    <h2 id="demo-budget">Budget</h2>
                    <div class="preview-budget-row"><span>Planned</span><strong>¥24,600</strong></div>
                    <div class="preview-budget-row"><span>Spent so far</span><strong>¥6,800</strong></div>
                    <div class="preview-budget-row"><span>Total budget</span><strong>¥120,000</strong></div>
                    <div class="preview-meter" aria-hidden="true"><span style="width:21%"></span></div>
                    <p class="demo-note">Shared expenses split the group's costs and show who owes whom.</p>
                </section>

                <section class="demo-card" aria-labelledby="demo-packing">
                    <h2 id="demo-packing">Packing list <small>2 of 5 packed</small></h2>
                    <ul class="packing-list demo-packing">
                        <?php foreach ($packing as [$item, $who, $packed]): ?>
                            <li class="<?= $packed ? 'is-packed' : '' ?>"><span class="packing-check is-static" aria-hidden="true"><?= $packed ? '✓' : '' ?></span><div class="packing-text"><span class="packing-label"><?= $h($item) ?><?= $packed ? '<span class="sr-only"> (packed)</span>' : '' ?></span><small><?= $h($who) ?></small></div></li>
                        <?php endforeach; ?>
                    </ul>
                </section>

                <section class="demo-card" aria-labelledby="demo-people">
                    <h2 id="demo-people">Travelers</h2>
                    <ul class="demo-people">
                        <li><span class="preview-avatar" style="background:#bd4d28">M</span> Maria <small>Owner</small></li>
                        <li><span class="preview-avatar" style="background:#24745b">A</span> Ana <small>Editor</small></li>
                        <li><span class="preview-avatar" style="background:#172b42">J</span> Jun <small>Commenter</small></li>
                    </ul>
                </section>
            </div>
        </div>

        <section class="landing-final" aria-labelledby="demo-cta">
            <h2 id="demo-cta">Like what you see?</h2>
            <p>Your own trips get maps, reminders, bookings, calendar export and more.</p>
            <div class="landing-cta-row landing-cta-center">
                <a class="landing-btn landing-btn-light" href="/auth/register.php">Create a free account</a>
                <a class="landing-btn landing-btn-outline-light" href="/auth/login.php">Sign in</a>
            </div>
        </section>
    </main>
    <footer class="landing-footer">
        <p><a href="/public/index.php">Back to the TravelEase home page</a> · <a href="/public/information.php">Terms, privacy, AI and services</a></p>
    </footer>
</body>
</html>
