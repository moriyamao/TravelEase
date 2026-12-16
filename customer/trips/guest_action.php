<?php
/**
 * Event guest list changes (POST, owners and editors): add a guest, make a
 * new RSVP link, set a reply by hand (for guests who answered in person) and
 * remove a guest. A new link's address is shown once, from a session flash.
 */
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/trip_membership.php';
require_once __DIR__ . '/../../includes/trip_activity.php';
require_once __DIR__ . '/../../includes/plan_kind.php';
require_once __DIR__ . '/../../includes/event_guests.php';

require_role(['customer']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST'); http_response_code(405); exit('Method not allowed.');
}
$token = $_POST['csrf_token'] ?? null;
if (!is_string($token) || !csrf_verify($token)) {
    http_response_code(403); exit('Your session expired. Reload and try again.');
}
$tripId = filter_var($_POST['trip_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$action = $_POST['action'] ?? null;
if (!$tripId || !in_array($action, ['add', 'link', 'set', 'remove'], true)) {
    http_response_code(400); exit('Choose a valid event and guest action.');
}
$pdo = get_db_connection();
require_trip_permission($pdo, $tripId, 'edit_itinerary');   // 404 for non-members, 403 for other roles

$back = function (string $key, string $message) use ($tripId): void {
    $_SESSION[$key][$tripId] = $message;
    header('Location: /customer/trips/guests.php?id=' . $tripId, true, 303);
    exit;
};
$str = fn(string $field): string => is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';

try {
    $pdo->beginTransaction();
    lock_trip_and_require_permission($pdo, $tripId, 'edit_itinerary');
    if (plan_kind_of($pdo, $tripId) !== 'event') {
        throw new InvalidArgumentException('Guest lists are for events. Change this plan to an event first.');
    }
    $guestId = filter_var($_POST['guest_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $guest = null;
    if ($action !== 'add') {
        $stmt = $pdo->prepare('SELECT id, name FROM event_guests WHERE id = :id AND trip_id = :trip FOR UPDATE');
        $stmt->execute(['id' => $guestId ?: 0, 'trip' => $tripId]);
        $guest = $stmt->fetch();
        if (!$guest) throw new InvalidArgumentException('That guest is no longer on the list.');
    }

    if ($action === 'add') {
        $name = $str('name');
        $size = $str('party_size') === '' ? '1' : $str('party_size');
        if ($err = validate_guest_name($name) ?? validate_party_size($size)) throw new InvalidArgumentException($err);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM event_guests WHERE trip_id = :trip');
        $stmt->execute(['trip' => $tripId]);
        if ((int) $stmt->fetchColumn() >= GUESTS_MAX) throw new InvalidArgumentException('This event has ' . GUESTS_MAX . ' guests, the most allowed.');
        [$raw, $hash] = new_rsvp_token();
        $url = rsvp_url($raw);   // fails before saving if the site address is not configured
        $stmt = $pdo->prepare('INSERT INTO event_guests (trip_id, name, party_size, token_hash, created_by) VALUES (:trip, :name, :size, :hash, :me)');
        $stmt->execute(['trip' => $tripId, 'name' => $name, 'size' => (int) $size, 'hash' => $hash, 'me' => current_user_id()]);
        log_trip_activity($pdo, $tripId, 'guest_added', null, $name);
        $pdo->commit();
        $_SESSION['guest_link_new'][$tripId] = ['url' => $url, 'name' => $name];
        $back('guest_notice', $name . ' was added. Copy their RSVP link below and send it to them.');
    }
    if ($action === 'link') {
        [$raw, $hash] = new_rsvp_token();
        $url = rsvp_url($raw);
        $pdo->prepare('UPDATE event_guests SET token_hash = :hash WHERE id = :id')->execute(['hash' => $hash, 'id' => $guest['id']]);
        log_trip_activity($pdo, $tripId, 'guest_link_created', null, $guest['name']);
        $pdo->commit();
        $_SESSION['guest_link_new'][$tripId] = ['url' => $url, 'name' => $guest['name']];
        $back('guest_notice', 'New RSVP link for ' . $guest['name'] . '. Their old link no longer works.');
    }
    if ($action === 'set') {
        $rsvp = $str('rsvp');
        if (!isset(RSVP_LABELS[$rsvp])) throw new InvalidArgumentException('Choose a valid reply.');
        $pdo->prepare('UPDATE event_guests SET rsvp = :rsvp, attending = IF(:rsvp2 IN (\'going\', \'maybe\'), COALESCE(attending, party_size), NULL),
                    responded_at = IF(:rsvp3 = \'pending\', NULL, UTC_TIMESTAMP()) WHERE id = :id')
            ->execute(['rsvp' => $rsvp, 'rsvp2' => $rsvp, 'rsvp3' => $rsvp, 'id' => $guest['id']]);
        $pdo->commit();
        $back('guest_notice', $guest['name'] . ': ' . RSVP_LABELS[$rsvp] . '.');
    }
    // remove
    $pdo->prepare('DELETE FROM event_guests WHERE id = :id')->execute(['id' => $guest['id']]);
    log_trip_activity($pdo, $tripId, 'guest_removed', null, $guest['name']);
    $pdo->commit();
    $back('guest_notice', $guest['name'] . ' was removed. Their RSVP link no longer works.');
} catch (InvalidArgumentException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $back('guest_error', $e->getMessage());
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('TravelEase: guest list change failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    $back('guest_error', 'The guest list could not be changed. Please try again.');
}
