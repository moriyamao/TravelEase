<?php
/**
 * Admin insights: the sign-up funnel (daily counters, no personal data) and
 * one account's sign-in history with approximate locations. Admin only.
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/funnel.php';
require_once __DIR__ . '/../includes/signin_history.php';

require_role(['admin']);
$pdo = get_db_connection();
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$days = (int) ($_GET['days'] ?? 30);
$days = in_array($days, [7, 30, 90], true) ? $days : 30;
$available = true;
try {
    $report = funnel_report($pdo, $days);
} catch (PDOException $e) {
    $available = false;
    $report = ['totals' => array_fill_keys(FUNNEL_EVENTS, 0), 'days' => []];
}
$t = $report['totals'];
$steps = [
    'landing_view' => 'Landing page views',
    'demo_view' => 'Demo trip views',
    'signup' => 'Accounts created',
    'email_verified' => 'Emails verified',
    'first_trip' => 'First trips created',
];
$rate = fn($a, $b) => $b > 0 ? round($a / $b * 100, 1) . '%' : '—';

// Sign-in history lookup by email (exact, case-insensitive like everywhere else).
$lookupEmail = is_string($_GET['email'] ?? null) ? mb_strtolower(trim($_GET['email'])) : '';
$lookupUser = null;
$events = [];
$places = [];
if ($lookupEmail !== '' && $available) {
    $stmt = $pdo->prepare('SELECT id, name, email, role FROM users WHERE email = :email LIMIT 1');
    $stmt->execute(['email' => $lookupEmail]);
    $lookupUser = $stmt->fetch() ?: null;
    if ($lookupUser) {
        $events = list_login_events($pdo, (int) $lookupUser['id'], 50);
        $places = ip_locations($pdo, array_column($events, 'ip_address'));
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Insights — TravelEase Admin</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = 'insights'; require __DIR__ . '/../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <div class="page-head">
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Insights</h1>
            <p class="section-lead">How visitors move from the landing page to their first trip, and sign-in history for any account.</p>
        </div>

        <?php if (!$available): ?>
            <p class="notice notice-warning" role="status">Insights need database migration 033. Run Actions → Database migrations → apply.</p>
        <?php endif; ?>

        <section class="form-card" aria-labelledby="funnel-heading">
            <div class="insights-head">
                <h2 id="funnel-heading">Sign-up funnel</h2>
                <nav class="segmented" aria-label="Period">
                    <?php foreach ([7, 30, 90] as $d): ?>
                        <a href="?days=<?= $d ?>"<?= $d === $days ? ' aria-current="page"' : '' ?>>Last <?= $d ?> days</a>
                    <?php endforeach; ?>
                </nav>
            </div>
            <ol class="funnel-steps">
                <?php $prev = null; foreach ($steps as $key => $label): ?>
                    <li>
                        <span class="funnel-label"><?= $h($label) ?></span>
                        <strong class="funnel-count"><?= number_format($t[$key]) ?></strong>
                        <?php if ($prev !== null): ?><span class="funnel-rate"><?= $rate($t[$key], $t[$prev]) ?> of previous step</span><?php endif; ?>
                    </li>
                <?php $prev = $key; endforeach; ?>
            </ol>
            <p class="field-hint">Overall: <?= $rate($t['first_trip'], $t['landing_view']) ?> of landing page views led to a first trip. Counts are daily totals with no cookies or personal data; obvious bots and uptime checks are skipped, and one person can count more than once. Google sign-ups count as created and verified at once.</p>
            <?php if ($report['days']): ?>
                <details class="insights-days">
                    <summary>Day by day</summary>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead><tr><th scope="col">Day (UTC)</th><?php foreach ($steps as $label): ?><th scope="col"><?= $h($label) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                                <?php foreach ($report['days'] as $day => $counts): ?>
                                    <tr><td><?= $h($day) ?></td><?php foreach (array_keys($steps) as $key): ?><td><?= (int) ($counts[$key] ?? 0) ?></td><?php endforeach; ?></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </details>
            <?php endif; ?>
        </section>

        <section class="form-card" aria-labelledby="signin-lookup-heading">
            <h2 id="signin-lookup-heading">Sign-in history</h2>
            <form method="get" action="/admin/insights.php" class="insights-lookup" novalidate data-live-validate>
                <input type="hidden" name="days" value="<?= $days ?>">
                <label for="lookup-email">Account email</label>
                <input type="email" id="lookup-email" name="email" required maxlength="254" data-label="Email" value="<?= $h($lookupEmail) ?>">
                <button type="submit" class="btn-primary">Show sign-ins</button>
            </form>
            <?php if ($lookupEmail !== '' && $available && !$lookupUser): ?>
                <p class="notice notice-warning" role="status">No account uses that email.</p>
            <?php elseif ($lookupUser): ?>
                <p><strong><?= $h($lookupUser['name']) ?></strong> · <?= $h($lookupUser['email']) ?> · <?= $h(ucfirst($lookupUser['role'])) ?>
                    · <a href="/admin/api/login_events.php?user_id=<?= (int) $lookupUser['id'] ?>">JSON</a></p>
                <?php if (!$events): ?>
                    <p>No sign-ins recorded in the last <?= LOGIN_EVENT_RETENTION_DAYS ?> days.</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead><tr><th scope="col">When (UTC)</th><th scope="col">Result</th><th scope="col">Method</th><th scope="col">IP address</th><th scope="col">Approximate location</th><th scope="col">Device</th></tr></thead>
                            <tbody>
                                <?php foreach ($events as $event): ?>
                                    <tr>
                                        <td><?= $h(gmdate('Y-m-d H:i', strtotime($event['created_at'] . ' UTC'))) ?></td>
                                        <td><?= $h(['success' => 'Signed in', 'wrong_password' => 'Wrong password', 'unverified' => 'Email not verified'][$event['outcome']] ?? $event['outcome']) ?></td>
                                        <td><?= $event['method'] === 'google' ? 'Google' : 'Password' ?></td>
                                        <td class="signin-ip"><?= $h($event['ip_address'] ?? '—') ?><?= $event['ip_address'] !== null && !(int) $event['ip_verified'] ? ' <small>(reported)</small>' : '' ?></td>
                                        <td><?= $h(ip_place_text($event['ip_address'], $places)) ?></td>
                                        <td><?= $h(device_summary($event['user_agent'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <p class="field-hint">IP addresses are personal data: use them only to investigate account security, and don't copy them elsewhere. Events are deleted after <?= LOGIN_EVENT_RETENTION_DAYS ?> days.</p>
        </section>
    </main>
    <script src="/assets/js/form-validation.js" defer></script>
</body>
</html>
