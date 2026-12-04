<?php
/** Shared loading for the calendar (.ics) and printable itinerary exports. */

function load_trip_for_export(PDO $pdo, int $tripId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, name, destination, start_date, end_date, status, budget_currency, budget_amount, notes, time_zone
         FROM trips WHERE id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $tripId]);
    return $stmt->fetch() ?: null;
}

function load_itinerary_for_export(PDO $pdo, int $tripId): array
{
    $stmt = $pdo->prepare(
        'SELECT i.id, i.item_date, i.item_time, i.end_time, i.title, i.location, i.notes, i.category,
                i.estimated_cost, i.completed_at, tp.name AS place_name
         FROM itinerary_items i
         LEFT JOIN trip_places tp ON tp.id = i.place_id AND tp.trip_id = i.trip_id
         WHERE i.trip_id = :trip_id
         ORDER BY i.item_date, i.sort_order, i.item_time IS NULL, i.item_time, i.id'
    );
    $stmt->execute(['trip_id' => $tripId]);
    return $stmt->fetchAll();
}

/** RFC 5545 text escaping. */
function ics_text(string $value): string
{
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\\,', '\\n'], $value);
}

/** Folds a content line to 75 octets without splitting UTF-8 characters. */
function ics_fold(string $line): string
{
    $out = '';
    while (strlen($line) > 75) {
        $cut = 75;
        while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
            $cut--;
        }
        $out .= substr($line, 0, $cut) . "\r\n ";
        $line = substr($line, $cut);
    }
    return $out . $line . "\r\n";
}

/** A local date + time in the trip's zone as a UTC iCalendar stamp. */
function ics_utc(string $date, string $time, string $zone): string
{
    $local = new DateTimeImmutable($date . ' ' . $time, new DateTimeZone($zone));
    return $local->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
}

function build_trip_ics(array $trip, array $items, string $baseUrl): string
{
    $zone = in_array($trip['time_zone'], DateTimeZone::listIdentifiers(), true) ? $trip['time_zone'] : 'UTC';
    $stamp = gmdate('Ymd\THis\Z');
    $host = parse_url($baseUrl, PHP_URL_HOST) ?: 'travelease';
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//TravelEase//Trip itinerary//EN', 'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH', 'X-WR-CALNAME:' . ics_text($trip['name'])];

    $tripEnd = (new DateTimeImmutable($trip['end_date']))->modify('+1 day')->format('Ymd');
    array_push($lines, 'BEGIN:VEVENT', 'UID:trip-' . (int) $trip['id'] . '@' . $host, 'DTSTAMP:' . $stamp,
        'DTSTART;VALUE=DATE:' . str_replace('-', '', $trip['start_date']), 'DTEND;VALUE=DATE:' . $tripEnd,
        'SUMMARY:' . ics_text($trip['name'] . ' (' . $trip['destination'] . ')'),
        'URL:' . $baseUrl . '/customer/trips/view.php?id=' . (int) $trip['id'], 'TRANSP:TRANSPARENT', 'END:VEVENT');

    foreach ($items as $item) {
        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'UID:activity-' . (int) $item['id'] . '@' . $host;
        $lines[] = 'DTSTAMP:' . $stamp;
        if ($item['item_time'] !== null) {
            $lines[] = 'DTSTART:' . ics_utc($item['item_date'], $item['item_time'], $zone);
            $end = $item['end_time'] !== null && $item['end_time'] > $item['item_time']
                ? ics_utc($item['item_date'], $item['end_time'], $zone)
                : (new DateTimeImmutable($item['item_date'] . ' ' . $item['item_time'], new DateTimeZone($zone)))
                    ->modify('+1 hour')->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
            $lines[] = 'DTEND:' . $end;
        } else {
            $lines[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', $item['item_date']);
            $lines[] = 'DTEND;VALUE=DATE:' . (new DateTimeImmutable($item['item_date']))->modify('+1 day')->format('Ymd');
            $lines[] = 'TRANSP:TRANSPARENT';
        }
        $lines[] = 'SUMMARY:' . ics_text($item['title']);
        $where = $item['location'] ?: $item['place_name'];
        if ($where) {
            $lines[] = 'LOCATION:' . ics_text($where);
        }
        if ($item['notes']) {
            $lines[] = 'DESCRIPTION:' . ics_text($item['notes']);
        }
        $lines[] = 'END:VEVENT';
    }
    $lines[] = 'END:VCALENDAR';
    return implode('', array_map('ics_fold', $lines));
}
