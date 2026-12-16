<?php
/** Printable day-by-day itinerary (any trip member). */
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/trip_membership.php';
require_once __DIR__ . '/../../includes/trip_export.php';
require_once __DIR__ . '/../../includes/plan_kind.php';

require_role(['customer']);
$tripId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$tripId) {
    http_response_code(400);
    die('Invalid trip.');
}
$pdo = get_db_connection();
require_trip_permission($pdo, $tripId, 'view');
$trip = load_trip_for_export($pdo, $tripId);
$printWord = plan_word(plan_kind_of($pdo, $tripId), 'Itinerary');
if (!$trip) {
    http_response_code(404);
    die('Trip not found.');
}
$items = load_itinerary_for_export($pdo, $tripId);
$days = [];
foreach ($items as $item) {
    $days[$item['item_date']][] = $item;
}
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$fmtDate = fn(string $d) => (new DateTimeImmutable($d))->format('l, F j, Y');
$fmtTime = fn(?string $t) => $t === null ? '' : (new DateTimeImmutable('2000-01-01 ' . $t))->format('g:i A');
$totalEstimated = array_sum(array_map(fn($i) => (float) ($i['estimated_cost'] ?? 0), $items));
$start = new DateTimeImmutable($trip['start_date']);
$length = $start->diff(new DateTimeImmutable($trip['end_date']))->days + 1;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $h($trip['name']) ?> — <?= $h($printWord) ?> — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/extras.css">
</head>
<body class="print-page">
    <div class="print-toolbar">
        <a href="/customer/trips/view.php?id=<?= (int) $tripId ?>">&larr; Back to trip</a>
        <button type="button" class="btn-primary" id="print-button">Print or save as PDF</button>
    </div>
    <main class="print-sheet" id="main-content">
        <header class="print-header">
            <p class="print-brand">TravelEase <?= $h(strtolower($printWord)) ?></p>
            <h1><?= $h($trip['name']) ?></h1>
            <p class="print-meta"><?= $h($trip['destination']) ?> · <?= $h($start->format('M j')) ?> – <?= $h((new DateTimeImmutable($trip['end_date']))->format('M j, Y')) ?> · <?= $length ?> <?= $length === 1 ? 'day' : 'days' ?> · Times in <?= $h(str_replace('_', ' ', $trip['time_zone'])) ?></p>
        </header>
        <?php if (!$days): ?>
            <p>No activities planned yet.</p>
        <?php endif; ?>
        <?php foreach ($days as $date => $dayItems): $dayNo = $start->diff(new DateTimeImmutable($date))->days + 1; ?>
            <section class="print-day">
                <h2>Day <?= $dayNo ?> <span><?= $h($fmtDate($date)) ?></span></h2>
                <table>
                    <tbody>
                        <?php foreach ($dayItems as $item): ?>
                            <tr>
                                <td class="print-time"><?= $item['item_time'] !== null ? $h($fmtTime($item['item_time'])) . ($item['end_time'] !== null ? '<br><small>to ' . $h($fmtTime($item['end_time'])) . '</small>' : '') : '<small>Any time</small>' ?></td>
                                <td>
                                    <strong><?= $h($item['title']) ?></strong><?= $item['completed_at'] !== null ? ' <small>(done)</small>' : '' ?>
                                    <?php if ($item['location'] || $item['place_name']): ?><div class="print-where"><?= $h($item['location'] ?: $item['place_name']) ?></div><?php endif; ?>
                                    <?php if ($item['notes']): ?><div class="print-notes"><?= nl2br($h($item['notes'])) ?></div><?php endif; ?>
                                </td>
                                <td class="print-cost"><?= $item['estimated_cost'] !== null ? $h($trip['budget_currency'] . ' ' . number_format((float) $item['estimated_cost'], 2)) : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endforeach; ?>
        <footer class="print-footer">
            <?php if ($totalEstimated > 0): ?><p>Estimated activity costs: <strong><?= $h($trip['budget_currency'] . ' ' . number_format($totalEstimated, 2)) ?></strong><?= $trip['budget_amount'] !== null ? ' of a ' . $h($trip['budget_currency'] . ' ' . number_format((float) $trip['budget_amount'], 2)) . ' budget' : '' ?></p><?php endif; ?>
            <p>Printed <?= $h(gmdate('M j, Y')) ?>. Plans can change; check the trip in TravelEase for the latest version.</p>
        </footer>
    </main>
    <script src="/assets/js/print-page.js" defer></script>
</body>
</html>
