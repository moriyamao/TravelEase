<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/trip_countdown.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/site_feedback.php';

require_role(['customer']);

$pdo = get_db_connection();
$showArchived = ($_GET['archived'] ?? null) === '1';
$archiveCondition = $showArchived ? 'IS NOT NULL' : 'IS NULL';
$unreadNotifications = count_unread_notifications($pdo, current_user_id());

// Ownership scoping: only ever fetch trips belonging to the logged-in
// user. There is no code path here that accepts a user_id from the client.
$stmt = $pdo->prepare(
    'SELECT id, kind, name, destination, start_date, end_date, status, time_zone
     FROM trips
     WHERE user_id = :user_id AND archived_at ' . $archiveCondition . '
     ORDER BY start_date ASC'
);
$stmt->execute(['user_id' => current_user_id()]);
$trips = $stmt->fetchAll();

$stmt = $pdo->prepare(
    'SELECT t.id, t.kind, t.name, t.destination, t.start_date, t.end_date, t.status, t.time_zone, m.role
     FROM trip_memberships m
     JOIN trips t ON t.id = m.trip_id
     WHERE m.user_id = :user_id AND m.role <> :owner
       AND t.archived_at ' . $archiveCondition . '
     ORDER BY t.start_date ASC'
);
$stmt->execute(['user_id' => current_user_id(), 'owner' => 'owner']);
$sharedTrips = $stmt->fetchAll();

$stmt = $pdo->prepare(
    'SELECT i.id, i.issue_no, i.role, t.name, t.destination
     FROM trip_invitations i JOIN trips t ON t.id = i.trip_id
     WHERE i.invitee_id = :user_id AND i.status = :status AND i.expires_at > UTC_TIMESTAMP()
     ORDER BY i.created_at DESC'
);
$stmt->execute(['user_id' => current_user_id(), 'status' => 'pending']);
$pendingInvitations = $stmt->fetchAll();

// Getting started: shown until a new customer has created a trip, added an
// activity and brought someone along (archived trips count too).
$stmt = $pdo->prepare(
    'SELECT
        (SELECT MIN(t.id) FROM trips t WHERE t.user_id = :u1) AS first_trip_id,
        (SELECT COUNT(*) FROM itinerary_items i JOIN trips t ON t.id = i.trip_id WHERE t.user_id = :u2) AS activities,
        (SELECT COUNT(*) FROM trip_memberships m JOIN trips t ON t.id = m.trip_id WHERE t.user_id = :u3 AND m.user_id <> :u4)
          + (SELECT COUNT(*) FROM trip_invitations v JOIN trips t ON t.id = v.trip_id WHERE t.user_id = :u5)
          + (SELECT COUNT(*) FROM trip_memberships m2 WHERE m2.user_id = :u6 AND m2.role <> \'owner\') AS companions'
);
$me = current_user_id();
$stmt->execute(['u1' => $me, 'u2' => $me, 'u3' => $me, 'u4' => $me, 'u5' => $me, 'u6' => $me]);
$start = $stmt->fetch();
$firstTripId = $start['first_trip_id'] !== null ? (int) $start['first_trip_id'] : null;
$onboardingSteps = [
    ['Create your first trip', 'Pick a destination, dates and a budget.', $firstTripId !== null, '/customer/trips/create.php'],
    ['Add an activity', 'Plan what you will do, day by day.', (int) $start['activities'] > 0, $firstTripId ? '/customer/trips/view.php?id=' . $firstTripId . '#itinerary' : null],
    ['Bring a travel buddy', 'Invite someone to plan with you.', (int) $start['companions'] > 0, $firstTripId ? '/customer/trips/view.php?id=' . $firstTripId . '#invite-email' : null],
];
$onboardingDone = count(array_filter($onboardingSteps, fn($step) => $step[2]));
$showOnboarding = !$showArchived && $onboardingDone < count($onboardingSteps);

$dashboardNotice = $_SESSION['dashboard_notice'] ?? null;
unset($_SESSION['dashboard_notice']);

$name = htmlspecialchars($_SESSION['user_name'] ?? 'Traveler', ENT_QUOTES, 'UTF-8');

$statusLabels = [
    'planning'  => 'Planning',
    'confirmed' => 'Confirmed',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
];
$tripCount = count($trips);
$statusCounts = ['planning' => 0, 'confirmed' => 0, 'completed' => 0, 'cancelled' => 0];
$nextTrip = null;
$today = date('Y-m-d');

foreach ($trips as $trip) {
    $statusCounts[$trip['status']] = ($statusCounts[$trip['status']] ?? 0) + 1;
    if (!$showArchived && $nextTrip === null && $trip['start_date'] >= $today && $trip['status'] !== 'cancelled') {
        $nextTrip = $trip;
    }
}

$daysUntilNextTrip = $nextTrip
    ? max(0, (int) ((strtotime($nextTrip['start_date']) - strtotime($today)) / 86400))
    : null;
$h = fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
// Presentation helpers only (no data access).
$dateRange = function (string $start, string $end): string {
    $s = strtotime($start);
    $e = strtotime($end);
    if (date('Y-m', $s) === date('Y-m', $e)) {
        return date('M j', $s) . ' – ' . date('j, Y', $e);
    }
    return date('Y', $s) === date('Y', $e) ? date('M j', $s) . ' – ' . date('M j, Y', $e) : date('M j, Y', $s) . ' – ' . date('M j, Y', $e);
};
$tripDays = fn(string $start, string $end): int => (int) round((strtotime($end) - strtotime($start)) / 86400) + 1;
$navCurrent = 'trips';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $showArchived ? 'Archived plans' : 'My plans' ?> — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css?v=20261103-2">
    <link rel="stylesheet" href="/assets/css/trips.css">
    <link rel="stylesheet" href="/assets/css/chat-widget.css">
    <link rel="stylesheet" href="/assets/css/notifications.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/home.css">
    <link rel="stylesheet" href="/assets/css/extras.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body class="app-body">
    <?php require __DIR__ . '/../includes/partials/app_header.php'; ?>

    <main class="app-page home" id="main-content" tabindex="-1">
        <?php if ($dashboardNotice): ?>
            <p class="notice notice-success" role="status"><?= $h($dashboardNotice) ?></p>
        <?php endif; ?>

        <?php if ($pendingInvitations): ?>
            <section class="home-attention" aria-labelledby="attention-heading">
                <h2 id="attention-heading" class="eyebrow">Needs your attention</h2>
                <?php foreach ($pendingInvitations as $invitation): ?>
                    <article class="attention-card" id="invitations">
                        <div>
                            <p class="attention-kind">Trip invitation</p>
                            <p class="attention-title"><strong><?= $h($invitation['name']) ?></strong> <span class="muted">· <?= $h($invitation['destination']) ?></span></p>
                            <p class="attention-detail">You're invited to join as <span class="chip chip-role"><?= $h(ucfirst($invitation['role'])) ?></span></p>
                        </div>
                        <form method="post" action="/customer/trips/respond_invitation.php" class="attention-actions">
                            <?= csrf_field() ?>
                            <input type="hidden" name="invitation_id" value="<?= (int) $invitation['id'] ?>">
                            <input type="hidden" name="issue_no" value="<?= (int) $invitation['issue_no'] ?>">
                            <button name="decision" value="accept" class="btn-primary btn-sm">Accept</button>
                            <button name="decision" value="decline" class="btn-secondary btn-sm">Decline</button>
                        </form>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <section class="home-welcome" aria-labelledby="welcome-heading">
            <div>
                <p class="eyebrow">Your travel desk</p>
                <h1 id="welcome-heading"><?= $showArchived ? 'Archived plans' : ($showOnboarding && $onboardingDone === 0 ? 'Welcome, ' : 'Welcome back, ') . $name . '.' ?></h1>
                <p class="section-lead"><?= $showArchived ? 'Trips you filed away. Archiving never deletes a trip, and you can restore it from its page.' : 'Every trip, event, date and plan, kept together in one calm place.' ?></p>
            </div>
            <div class="home-welcome-actions">
                <a href="/customer/trips/create.php" class="btn-primary"><span aria-hidden="true">+</span> Plan a trip</a>
                <a href="/customer/trips/create.php?kind=event" class="btn-secondary"><span aria-hidden="true">+</span> Plan an event</a>
            </div>
        </section>

        <?php $latestUpdate = site_recent_updates($pdo, 1)[0] ?? null; ?>
        <?php if ($latestUpdate && strtotime($latestUpdate['created_at'] . ' UTC') > time() - 14 * 86400): ?>
            <aside class="notice notice-info home-update" aria-label="What's new">
                <strong>What's new:</strong> <?= htmlspecialchars($latestUpdate['title'], ENT_QUOTES, 'UTF-8') ?>.
                <a href="/public/feedback.php#updates">Read the update</a> · <a href="/public/feedback.php#rate">Rate TravelEase</a>
            </aside>
        <?php endif; ?>

        <?php if ($showOnboarding): ?>
            <section class="home-onboarding" id="getting-started" aria-labelledby="onboarding-heading">
                <div class="onboarding-head">
                    <div>
                        <p class="eyebrow">Getting started · <?= $onboardingDone ?> of <?= count($onboardingSteps) ?> done</p>
                        <h2 id="onboarding-heading"><?= $onboardingDone === 0 ? 'Plan your first trip in three steps' : 'Nice start. Keep going.' ?></h2>
                    </div>
                    <button type="button" class="onboarding-hide" data-onboarding-hide hidden>Hide</button>
                </div>
                <ol class="onboarding-steps">
                    <?php foreach ($onboardingSteps as $n => [$title, $text, $done, $href]): ?>
                        <li class="<?= $done ? 'is-done' : '' ?>">
                            <span class="onboarding-num" aria-hidden="true"><?= $done ? '✓' : $n + 1 ?></span>
                            <div>
                                <strong><?php if (!$done && $href !== null): ?><a href="<?= $h($href) ?>"><?= $h($title) ?></a><?php else: ?><?= $h($title) ?><?php endif; ?></strong><?= $done ? '<span class="sr-only"> (done)</span>' : '' ?>
                                <small><?= $h($text) ?></small>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <p class="onboarding-demo">Want to see a finished plan first? <a href="/public/demo.php">Look at the demo trip</a>.</p>
            </section>
            <script>
                (function () {
                    var box = document.getElementById('getting-started');
                    var btn = box && box.querySelector('[data-onboarding-hide]');
                    try { if (localStorage.getItem('te-onboarding-hidden') === '1') { box.hidden = true; return; } } catch (e) {}
                    if (btn) { btn.hidden = false; btn.addEventListener('click', function () { box.hidden = true; try { localStorage.setItem('te-onboarding-hidden', '1'); } catch (e) {} }); }
                })();
            </script>
        <?php endif; ?>

        <?php if ($nextTrip): ?>
            <section class="home-overview" aria-label="Next trip">
                <article class="next-trip">
                    <div class="next-trip-main">
                        <p class="next-trip-label">Next journey<span class="sr-only">, <?= $daysUntilNextTrip === 0 ? 'starts today' : 'in ' . $daysUntilNextTrip . ($daysUntilNextTrip === 1 ? ' day' : ' days') ?></span></p>
                        <h2><?= $h($nextTrip['name']) ?></h2>
                        <p class="next-trip-destination"><?= $h($nextTrip['destination']) ?></p>
                    </div>
                    <dl class="next-trip-facts">
                        <div><dt>Dates</dt><dd><?= $h($dateRange($nextTrip['start_date'], $nextTrip['end_date'])) ?></dd></div>
                        <div><dt>Length</dt><dd><?= $tripDays($nextTrip['start_date'], $nextTrip['end_date']) ?> days</dd></div>
                        <div><dt>Status</dt><dd><?= $h($statusLabels[$nextTrip['status']] ?? $nextTrip['status']) ?></dd></div>
                    </dl>
                    <div class="next-trip-actions">
                        <a class="btn-light" href="/customer/trips/view.php?id=<?= (int) $nextTrip['id'] ?>">Open trip <span aria-hidden="true">→</span></a>
                        <a class="btn-outline-light" href="/customer/trips/expenses.php?id=<?= (int) $nextTrip['id'] ?>">Expenses</a>
                    </div>
                    <div class="next-trip-countdown" aria-hidden="true"><strong><?= $daysUntilNextTrip ?></strong><span><?= $daysUntilNextTrip === 1 ? 'day to go' : 'days to go' ?></span></div>
                </article>

                <aside class="home-stats" aria-label="Your trips by status">
                    <div class="stat"><strong><?= $statusCounts['planning'] ?></strong><span>Planning</span></div>
                    <div class="stat"><strong><?= $statusCounts['confirmed'] ?></strong><span>Confirmed</span></div>
                    <div class="stat"><strong><?= $statusCounts['completed'] ?></strong><span>Completed</span></div>
                    <div class="stat"><strong><?= $tripCount ?></strong><span>Trips you own</span></div>
                </aside>
            </section>
        <?php endif; ?>

        <section class="home-journeys" aria-labelledby="journeys-heading">
            <div class="journeys-toolbar">
                <div>
                    <h2 id="journeys-heading" class="section-title"><?= $showArchived ? 'Archived journeys' : 'Your journeys' ?></h2>
                    <nav class="segmented" aria-label="Trip archive views">
                        <a href="/customer/dashboard.php"<?= !$showArchived ? ' aria-current="page"' : '' ?>>Active</a>
                        <a href="/customer/dashboard.php?archived=1"<?= $showArchived ? ' aria-current="page"' : '' ?>>Archived</a>
                    </nav>
                </div>
                <?php if ($trips || $sharedTrips): ?>
                    <div class="trip-filter-bar" role="search" aria-label="Filter trips">
                        <label class="sr-only" for="trip-search">Search trips</label>
                        <input type="search" id="trip-search" placeholder="Search trips or places">
                        <label class="sr-only" for="trip-status-filter">Filter by status</label>
                        <select id="trip-status-filter">
                            <option value="">All statuses</option>
                            <?php foreach ($statusLabels as $value => $label): ?>
                                <option value="<?= $h($value) ?>"><?= $h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label class="sr-only" for="trip-sort">Sort trips</label>
                        <select id="trip-sort">
                            <option value="date-asc">Soonest first</option>
                            <option value="date-desc">Latest first</option>
                            <option value="name-asc">Name A–Z</option>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <h3 class="list-heading">Trips you own <span class="list-count"><?= $tripCount ?></span></h3>
            <?php if (empty($trips)): ?>
                <div class="home-empty">
                    <img src="/assets/images/travelease-logo-mark.svg" alt="">
                    <h4><?= $showArchived ? 'No archived trips you own.' : 'Your next journey starts here.' ?></h4>
                    <p><?= $showArchived ? 'Archive a trip from its trip page. Archiving never deletes it.' : 'Create your first trip to organize destinations, dates, activities, and budget.' ?></p>
                    <?php if (!$showArchived): ?><a href="/customer/trips/create.php" class="btn-primary">Plan your first trip</a><?php endif; ?>
                </div>
            <?php else: ?>
                <ul class="journey-list" data-trip-list>
                    <?php foreach ($trips as $trip): ?>
                        <?php $start = strtotime($trip['start_date']); ?>
                        <li class="journey"
                            data-name="<?= $h(mb_strtolower($trip['name'])) ?>"
                            data-destination="<?= $h(mb_strtolower($trip['destination'])) ?>"
                            data-status="<?= $h($trip['status']) ?>"
                            data-start="<?= $h($trip['start_date']) ?>">
                            <div class="journey-date journey-<?= $h($trip['status']) ?>" aria-hidden="true">
                                <span><?= $h(date('M', $start)) ?></span><strong><?= $h(date('j', $start)) ?></strong><small><?= $h(date('Y', $start)) ?></small>
                            </div>
                            <div class="journey-body">
                                <h4><a class="journey-link" href="/customer/trips/view.php?id=<?= (int) $trip['id'] ?>"><?= $h($trip['name']) ?></a></h4>
                                <p class="journey-destination"><?= ($trip['kind'] ?? 'trip') === 'event' ? '<span class="chip chip-dark">Event</span> ' : '' ?><?= $h($trip['destination']) ?></p>
                                <p class="journey-meta"><span><?= $h($dateRange($trip['start_date'], $trip['end_date'])) ?></span><span><?= $tripDays($trip['start_date'], $trip['end_date']) ?> days</span><?php if ($cd = trip_countdown($trip['start_date'], $trip['end_date'], $trip['time_zone'], $trip['status'])): ?><span class="journey-countdown"><?= $h($cd) ?></span><?php endif; ?></p>
                            </div>
                            <span class="chip chip-status-<?= $h($trip['status']) ?>"><?= $h($statusLabels[$trip['status']] ?? $trip['status']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($sharedTrips): ?>
                <h3 class="list-heading" id="shared-heading"><?= $showArchived ? 'Archived shared trips' : 'Shared with you' ?> <span class="list-count"><?= count($sharedTrips) ?></span></h3>
                <ul class="journey-list" data-trip-list aria-labelledby="shared-heading">
                    <?php foreach ($sharedTrips as $sharedTrip): ?>
                        <?php $start = strtotime($sharedTrip['start_date']); ?>
                        <li class="journey"
                            data-name="<?= $h(mb_strtolower($sharedTrip['name'])) ?>"
                            data-destination="<?= $h(mb_strtolower($sharedTrip['destination'])) ?>"
                            data-status="<?= $h($sharedTrip['status']) ?>"
                            data-start="<?= $h($sharedTrip['start_date']) ?>">
                            <div class="journey-date journey-<?= $h($sharedTrip['status']) ?>" aria-hidden="true">
                                <span><?= $h(date('M', $start)) ?></span><strong><?= $h(date('j', $start)) ?></strong><small><?= $h(date('Y', $start)) ?></small>
                            </div>
                            <div class="journey-body">
                                <h4><a class="journey-link" href="/customer/trips/view.php?id=<?= (int) $sharedTrip['id'] ?>"><?= $h($sharedTrip['name']) ?></a></h4>
                                <p class="journey-destination"><?= ($sharedTrip['kind'] ?? 'trip') === 'event' ? '<span class="chip chip-dark">Event</span> ' : '' ?><?= $h($sharedTrip['destination']) ?></p>
                                <p class="journey-meta"><span><?= $h($dateRange($sharedTrip['start_date'], $sharedTrip['end_date'])) ?></span><span>Your role: <?= $h(ucfirst($sharedTrip['role'])) ?></span><?php if ($cd = trip_countdown($sharedTrip['start_date'], $sharedTrip['end_date'], $sharedTrip['time_zone'], $sharedTrip['status'])): ?><span class="journey-countdown"><?= $h($cd) ?></span><?php endif; ?></p>
                            </div>
                            <span class="chip chip-status-<?= $h($sharedTrip['status']) ?>"><?= $h($statusLabels[$sharedTrip['status']] ?? $sharedTrip['status']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p id="trip-no-results" class="home-no-results" role="status" hidden>No trips match your search.</p>
        </section>
    </main>

    <?php require __DIR__ . '/../includes/partials/chat_widget.php'; ?>
    <?php require __DIR__ . '/../includes/partials/support_chathead.php'; ?>
    <?php require __DIR__ . '/../includes/partials/support_launcher.php'; ?>

    <script>
        (function () {
            const lists = Array.from(document.querySelectorAll('[data-trip-list]'));
            const cards = lists.flatMap((list) => Array.from(list.querySelectorAll('.journey')));
            if (!cards.length) return;

            const searchInput = document.getElementById('trip-search');
            const statusFilter = document.getElementById('trip-status-filter');
            const sortSelect = document.getElementById('trip-sort');
            const noResults = document.getElementById('trip-no-results');

            function applyFilters() {
                const query = searchInput.value.trim().toLowerCase();
                const status = statusFilter.value;
                let visibleCount = 0;

                cards.forEach((card) => {
                    const matchesQuery = !query || card.dataset.name.includes(query) || card.dataset.destination.includes(query);
                    const matchesStatus = !status || card.dataset.status === status;
                    const visible = matchesQuery && matchesStatus;
                    card.hidden = !visible;
                    if (visible) visibleCount++;
                });

                noResults.hidden = visibleCount !== 0;
            }

            function applySort() {
                const sortBy = sortSelect.value;
                lists.forEach((list) => {
                    const sorted = Array.from(list.querySelectorAll('.journey')).sort((a, b) => {
                        if (sortBy === 'date-asc') return a.dataset.start.localeCompare(b.dataset.start);
                        if (sortBy === 'date-desc') return b.dataset.start.localeCompare(a.dataset.start);
                        if (sortBy === 'name-asc') return a.dataset.name.localeCompare(b.dataset.name);
                        return 0;
                    });
                    sorted.forEach((card) => list.appendChild(card));
                });
            }

            searchInput.addEventListener('input', applyFilters);
            statusFilter.addEventListener('change', applyFilters);
            sortSelect.addEventListener('change', applySort);
        })();
    </script>
</body>
</html>
