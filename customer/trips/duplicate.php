<?php
/**
 * Copy a trip the current customer is a member of (any role) into a new
 * planning trip that they own, with a new start date. Copies the trip details, the itinerary (dates shifted,
 * not done, unassigned, without actual costs or linked places) and the
 * packing list (unpacked, unassigned). Members, expenses, bookings,
 * documents, reminders, comments and votes are not copied.
 */
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/trip_membership.php';
require_once __DIR__ . '/../../includes/trip_validation.php';
require_once __DIR__ . '/../../includes/trip_activity.php';
require_once __DIR__ . '/../../includes/rate_limit.php';

require_role(['customer']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST'); http_response_code(405); exit('Method not allowed.');
}
$token = $_POST['csrf_token'] ?? null;
if (!is_string($token) || !csrf_verify($token)) {
    http_response_code(403); exit('Your session expired. Reload and try again.');
}
$tripId = filter_var($_POST['trip_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$tripId) {
    http_response_code(400); exit('Invalid trip.');
}
$pdo = get_db_connection();
$me = (int) current_user_id();
require_trip_permission($pdo, $tripId, 'view');

$fail = function (string $message) use ($tripId): void {
    $_SESSION['duplicate_error'][$tripId] = $message;
    header('Location: /customer/trips/view.php?id=' . $tripId . '#duplicate-heading', true, 303);
    exit;
};

$newStart = is_string($_POST['start_date'] ?? null) ? trim($_POST['start_date']) : '';
if ($err = validate_date_format($newStart, 'New start date')) {
    $fail($err);
}

$limitKey = rate_limit_key('duplicate_trip', (string) $me);
$window = null;
if (rate_limit_reserve($pdo, $limitKey, 10, 3600, $window) > 0) {
    $fail('You can duplicate up to 10 trips per hour. Please try again later.');
}

try {
    $pdo->beginTransaction();
    lock_trip_and_require_permission($pdo, $tripId, 'view');
    $stmt = $pdo->prepare('SELECT * FROM trips WHERE id = :id');
    $stmt->execute(['id' => $tripId]);
    $trip = $stmt->fetch();

    $oldStart = new DateTimeImmutable($trip['start_date']);
    $shiftDays = (int) $oldStart->diff(new DateTimeImmutable($newStart))->format('%r%a');
    $shift = fn(string $date) => (new DateTimeImmutable($date))->modify(($shiftDays >= 0 ? '+' : '') . $shiftDays . ' days')->format('Y-m-d');
    $newEnd = $shift($trip['end_date']);
    if ($err = validate_trip_dates($newStart, $newEnd)) {
        throw new InvalidArgumentException($err);
    }
    $name = mb_substr('Copy of ' . $trip['name'], 0, TRIP_TEXT_MAX_LENGTH);

    $stmt = $pdo->prepare(
        'INSERT INTO trips (user_id, kind, name, destination, start_date, end_date, status, budget_currency, budget_amount, notes, time_zone)
         VALUES (:user_id, :kind, :name, :destination, :start_date, :end_date, \'planning\', :currency, :budget, :notes, :zone)'
    );
    $stmt->execute([
        'user_id' => $me, 'kind' => ($trip['kind'] ?? 'trip') === 'event' ? 'event' : 'trip', 'name' => $name, 'destination' => $trip['destination'],
        'start_date' => $newStart, 'end_date' => $newEnd, 'currency' => $trip['budget_currency'],
        'budget' => $trip['budget_amount'], 'notes' => $trip['notes'], 'zone' => $trip['time_zone'],
    ]);
    $newId = (int) $pdo->lastInsertId();
    $stmt = $pdo->prepare('INSERT INTO trip_memberships (trip_id, user_id, role) VALUES (:trip_id, :user_id, \'owner\')');
    $stmt->execute(['trip_id' => $newId, 'user_id' => $me]);

    $stmt = $pdo->prepare(
        'SELECT item_date, item_time, end_time, title, location, category, sort_order, notes, estimated_cost
         FROM itinerary_items WHERE trip_id = :trip_id ORDER BY item_date, sort_order, id'
    );
    $stmt->execute(['trip_id' => $tripId]);
    $insert = $pdo->prepare(
        'INSERT INTO itinerary_items (trip_id, item_date, item_time, end_time, title, location, category, sort_order, notes, estimated_cost)
         VALUES (:trip_id, :item_date, :item_time, :end_time, :title, :location, :category, :sort_order, :notes, :estimated_cost)'
    );
    $copied = 0;
    foreach ($stmt->fetchAll() as $item) {
        $insert->execute([
            'trip_id' => $newId, 'item_date' => $shift($item['item_date']), 'item_time' => $item['item_time'],
            'end_time' => $item['end_time'], 'title' => $item['title'], 'location' => $item['location'],
            'category' => $item['category'], 'sort_order' => $item['sort_order'], 'notes' => $item['notes'],
            'estimated_cost' => $item['estimated_cost'],
        ]);
        $copied++;
    }
    $stmt = $pdo->prepare(
        'INSERT INTO trip_packing_items (trip_id, label, created_by)
         SELECT :new_id, label, :me FROM trip_packing_items WHERE trip_id = :trip_id ORDER BY id'
    );
    $stmt->execute(['new_id' => $newId, 'me' => $me, 'trip_id' => $tripId]);
    log_trip_activity($pdo, $newId, 'trip_created');
    $pdo->commit();
    $_SESSION['trip_notice'][$newId] = 'This is a copy of "' . $trip['name'] . '" with ' . $copied . ' ' . ($copied === 1 ? 'activity' : 'activities') . ' moved to the new dates. Rename it in Edit trip.';
    header('Location: /customer/trips/view.php?id=' . $newId, true, 303);
    exit;
} catch (InvalidArgumentException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    rate_limit_refund($pdo, $limitKey, $window);
    $fail($e->getMessage());
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    rate_limit_refund($pdo, $limitKey, $window);
    error_log('TravelEase: trip duplicate failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    $fail('The trip could not be duplicated. Please try again.');
}
