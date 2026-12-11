<?php
/**
 * Event guest list with RSVP links (migration 036).
 *
 * Guests need no account. Each guest has a private link whose secret sits
 * in the URL fragment (/public/rsvp.php#secret), so it never reaches server
 * logs or Referer headers; only its SHA-256 hash is stored. A new link
 * replaces the old one. Owners and editors manage the list.
 */
const GUESTS_MAX = 500;
const GUEST_NAME_MAX = 100;
const GUEST_PARTY_MAX = 20;
const GUEST_NOTE_MAX = 300;
const RSVP_LABELS = ['pending' => 'No reply yet', 'going' => 'Going', 'maybe' => 'Maybe', 'declined' => 'Can’t go'];

function rsvp_url(string $token): string
{
    require_once __DIR__ . '/trip_shares.php';
    // Same site-address checks as share links.
    return preg_replace('~/public/share\.php#~', '/public/rsvp.php#', trip_share_url($token), 1);
}

function new_rsvp_token(): array
{
    $token = bin2hex(random_bytes(32));
    return [$token, hash('sha256', $token)];
}

function validate_guest_name(string $name): ?string
{
    if ($name === '') return 'Enter the guest’s name.';
    if (mb_strlen($name) > GUEST_NAME_MAX) return 'Guest names must be ' . GUEST_NAME_MAX . ' characters or fewer.';
    if (preg_match('/[\x00-\x1F\x7F]/u', $name) || !mb_check_encoding($name, 'UTF-8')) return 'Guest names cannot contain control characters.';
    return null;
}

function validate_party_size(string $size): ?string
{
    return preg_match('/^[1-9]\d?$/', $size) && (int) $size <= GUEST_PARTY_MAX
        ? null : 'Party size must be between 1 and ' . GUEST_PARTY_MAX . '.';
}

function list_event_guests(PDO $pdo, int $tripId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, name, party_size, attending, rsvp, guest_note, responded_at, token_hash IS NOT NULL AS has_link
         FROM event_guests WHERE trip_id = :trip ORDER BY name, id'
    );
    $stmt->execute(['trip' => $tripId]);
    return $stmt->fetchAll();
}

/**
 * People per RSVP answer: "going" and "maybe" count the people the guest
 * said are coming, the others count the invitation's party size. "invited"
 * is the total the invitations cover; "rows" the number of guests.
 */
function event_guest_totals(PDO $pdo, int $tripId): array
{
    $totals = ['pending' => 0, 'going' => 0, 'maybe' => 0, 'declined' => 0, 'invited' => 0, 'rows' => 0];
    try {
        $stmt = $pdo->prepare('SELECT rsvp, SUM(IF(rsvp IN (\'going\', \'maybe\'), COALESCE(attending, party_size), party_size)) AS people,
                    SUM(party_size) AS invited, COUNT(*) AS n
             FROM event_guests WHERE trip_id = :trip GROUP BY rsvp');
        $stmt->execute(['trip' => $tripId]);
        foreach ($stmt->fetchAll() as $row) {
            $totals[$row['rsvp']] = (int) $row['people'];
            $totals['invited'] += (int) $row['invited'];
            $totals['rows'] += (int) $row['n'];
        }
    } catch (PDOException $e) {
        // Before migration 036 the table does not exist; show no guests.
    }
    return $totals;
}
