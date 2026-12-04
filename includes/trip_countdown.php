<?php
/**
 * "Starts in 12 days" style label, using today's date in the trip's time
 * zone. Null for cancelled trips.
 */
function trip_countdown(string $startDate, string $endDate, string $zone, string $status, ?DateTimeImmutable $now = null): ?string
{
    if ($status === 'cancelled') {
        return null;
    }
    $tz = in_array($zone, DateTimeZone::listIdentifiers(), true) ? new DateTimeZone($zone) : new DateTimeZone('UTC');
    $today = ($now ?? new DateTimeImmutable('now'))->setTimezone($tz)->format('Y-m-d');
    $diff = fn(string $a, string $b) => (int) (new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->format('%r%a');
    if ($today < $startDate) {
        $days = $diff($today, $startDate);
        return $days === 1 ? 'Starts tomorrow' : 'Starts in ' . $days . ' days';
    }
    if ($today <= $endDate) {
        $day = $diff($startDate, $today) + 1;
        $total = $diff($startDate, $endDate) + 1;
        return 'Happening now · day ' . $day . ' of ' . $total;
    }
    $ago = $diff($endDate, $today);
    return $ago === 1 ? 'Ended yesterday' : 'Ended ' . $ago . ' days ago';
}
