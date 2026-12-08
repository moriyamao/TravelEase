<?php
/**
 * Sign-up funnel counts (migration 033): one counter per day per step. No
 * cookies, IP addresses or user IDs are stored, so the numbers cannot be
 * tied to a person. Obvious bots and uptime checks are not counted.
 */
const FUNNEL_EVENTS = ['landing_view', 'demo_view', 'signup', 'email_verified', 'first_trip'];

function funnel_request_is_bot(): bool
{
    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $agent === '' || preg_match('/bot|crawl|spider|slurp|preview|monitor|curl|wget|python|go-http-client|headless/i', $agent) === 1;
}

/** Adds one to today's count for $event. Never throws. */
function record_funnel_event(PDO $pdo, string $event): void
{
    if (!in_array($event, FUNNEL_EVENTS, true) || funnel_request_is_bot()) {
        return;
    }
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO funnel_daily (day, event, count) VALUES (UTC_DATE(), :event, 1)
             ON DUPLICATE KEY UPDATE count = count + 1'
        );
        $stmt->execute(['event' => $event]);
    } catch (Throwable $e) {
        error_log('TravelEase: funnel count not recorded (' . get_class($e) . ').');
    }
}

/** Totals per step for the last $days days (including today), plus a per-day table. */
function funnel_report(PDO $pdo, int $days = 30): array
{
    $days = max(1, min(365, $days));
    $stmt = $pdo->prepare(
        'SELECT day, event, count FROM funnel_daily
         WHERE day > UTC_DATE() - INTERVAL ' . $days . ' DAY ORDER BY day DESC'
    );
    $stmt->execute();
    $totals = array_fill_keys(FUNNEL_EVENTS, 0);
    $byDay = [];
    foreach ($stmt->fetchAll() as $row) {
        $totals[$row['event']] += (int) $row['count'];
        $byDay[$row['day']][$row['event']] = (int) $row['count'];
    }
    return ['totals' => $totals, 'days' => $byDay];
}

/** For public pages: counts a view without letting a database problem break the page. */
function funnel_count_view(string $event): void
{
    if (funnel_request_is_bot()) {
        return;
    }
    try {
        require_once __DIR__ . '/../config/database.php';
        record_funnel_event(get_db_connection(), $event);
    } catch (Throwable $e) {
        error_log('TravelEase: funnel view not counted (' . get_class($e) . ').');
    }
}
