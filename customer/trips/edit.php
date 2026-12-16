<?php
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/trip_validation.php';
require_once __DIR__ . '/../../includes/trip_membership.php';
require_once __DIR__ . '/../../includes/trip_activity.php';
require_once __DIR__ . '/../../includes/plan_kind.php';

require_role(['customer']);

$tripId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
if ($tripId === false || $tripId === null) {
    http_response_code(400);
    die('Invalid trip.');
}

$pdo = get_db_connection();

// Owners and editors may change the trip details (Phase 3 matrix). The
// role is checked first (404 for non-members, §26 IDOR prevention; 403
// for commenters and viewers) and again under the trip lock on save.
function load_editable_trip(PDO $pdo, int $tripId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, kind, name, destination, start_date, end_date, status,
                budget_currency, budget_amount, notes, time_zone
         FROM trips
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute(['id' => $tripId]);
    $trip = $stmt->fetch();
    return $trip ?: null;
}

// Fingerprint of exactly the saved fields this form overwrites. The form
// carries the value it was loaded with; if the saved details changed since
// (another tab or device), the save is stopped instead of overwriting them.
function trip_form_fingerprint(array $trip): string
{
    return hash('sha256', json_encode([
        $trip['name'], $trip['destination'], $trip['start_date'], $trip['end_date'], $trip['status'],
        $trip['budget_currency'], $trip['budget_amount'], $trip['notes'], $trip['time_zone'], $trip['kind'],
    ]));
}

require_trip_permission($pdo, $tripId, 'edit_details');
$trip = load_editable_trip($pdo, $tripId);
if (!$trip) {
    http_response_code(404);
    die('Trip not found.');
}

$errors = [];
$name        = $trip['name'];
$destination = $trip['destination'];
$startDate   = $trip['start_date'];
$endDate     = $trip['end_date'];
$status      = $trip['status'];
$currency    = $trip['budget_currency'];
$budget      = $trip['budget_amount'] !== null ? (string) $trip['budget_amount'] : '';
$notes       = $trip['notes'] ?? '';
$timeZone    = $trip['time_zone'];
$kind        = plan_kind($trip['kind']);
$formFingerprint = trip_form_fingerprint($trip);
$staleConflict = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Keep the fingerprint the form was loaded with; only the 409 path below
    // advances it to the current details, which makes "Save again" explicit.
    $formFingerprint = is_string($_POST['fingerprint'] ?? null) ? $_POST['fingerprint'] : '';

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        foreach (['name', 'destination', 'start_date', 'end_date', 'status',
                  'budget_currency', 'budget_amount', 'notes', 'kind'] as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                http_response_code(400);
                exit('Invalid form input. Reload the page and try again.');
            }
        }
        $name        = trim($_POST['name'] ?? '');
        $destination = trim($_POST['destination'] ?? '');
        $startDate   = trim($_POST['start_date'] ?? '');
        $endDate     = trim($_POST['end_date'] ?? '');
        $status      = trim($_POST['status'] ?? 'planning');
        $currency    = trim($_POST['budget_currency'] ?? 'PHP');
        $budget      = normalize_money_input($_POST['budget_amount'] ?? '');
        $notes       = trim($_POST['notes'] ?? '');
        // An older form without the time zone field keeps the current zone (resolved under the lock).
        $postedZone  = array_key_exists('time_zone', $_POST) ? (is_string($_POST['time_zone']) ? trim($_POST['time_zone']) : "") : null;
        if ($postedZone !== null) $timeZone = $postedZone;
        // An older form without the Trip/Event choice keeps the current kind.
        $postedKind  = isset($_POST['kind']) ? trim($_POST['kind']) : null;
        if ($postedKind !== null) $kind = $postedKind;
        if ($postedKind !== null && !isset(PLAN_KINDS[$postedKind])) $errors[] = 'Choose whether this is a trip or an event.';

        if ($err = validate_trip_name($name))               $errors[] = $err;
        if ($err = validate_trip_destination($destination))  $errors[] = $err;
        if ($err = validate_trip_dates($startDate, $endDate)) $errors[] = $err;
        if ($err = validate_trip_status($status))            $errors[] = $err;
        if ($err = validate_trip_currency($currency))        $errors[] = $err;
        if ($err = validate_trip_budget($budget)) $errors[] = $err;
        if ($err = validate_trip_notes($notes))              $errors[] = $err;
        if ($postedZone !== null && ($err = validate_trip_timezone($postedZone))) $errors[] = $err;

        if (empty($errors)) {
            try {
                // FR-18: lock the trip (the same lock member changes take)
                // and re-check ownership, so the update and its history
                // entry commit together.
                $pdo->beginTransaction();
                lock_trip_and_require_permission($pdo, $tripId, 'edit_details');
                // Compare against the row as it is now (under the lock),
                // not as it was when the form loaded.
                $current = load_editable_trip($pdo, $tripId);
                if (!$current) {
                    $pdo->rollBack();
                    http_response_code(404);
                    die('Trip not found.');
                }
                if (!hash_equals(trip_form_fingerprint($current), $formFingerprint)) {
                    $formFingerprint = trip_form_fingerprint($current);
                    $staleConflict = true;
                    http_response_code(409);
                    throw new DomainException(
                        'This trip changed after you opened it. Your changes were not saved. '
                        . 'Save again to replace the current details, or load the latest version.'
                    );
                }
                $timeZone = $postedZone ?? $current['time_zone'];
                $kind = plan_kind($postedKind ?? $current['kind']);

                if ($startDate !== $current['start_date'] || $endDate !== $current['end_date']) {
                    // A locking read sees activities committed while this
                    // request waited for the trip lock, not an older snapshot.
                    $stmt = $pdo->prepare(
                        'SELECT id FROM itinerary_items
                         WHERE trip_id = :trip_id AND (item_date < :start_date OR item_date > :end_date)
                         LIMIT 1 FOR UPDATE'
                    );
                    $stmt->execute(['trip_id' => $tripId, 'start_date' => $startDate, 'end_date' => $endDate]);
                    if ($stmt->fetchColumn() !== false) {
                        throw new DomainException('Trip dates must include all itinerary activities. Move or delete activities outside the new dates first.');
                    }
                }

                // The role was re-checked under the trip lock above.
                $stmt = $pdo->prepare(
                    'UPDATE trips
                     SET name = :name, destination = :destination,
                         start_date = :start_date, end_date = :end_date,
                         status = :status, budget_currency = :budget_currency,
                         budget_amount = :budget_amount, notes = :notes,
                         time_zone = :time_zone, kind = :kind
                     WHERE id = :id'
                );
                $stmt->execute([
                    'name'            => $name,
                    'destination'     => $destination,
                    'start_date'      => $startDate,
                    'end_date'        => $endDate,
                    'status'          => $status,
                    'budget_currency' => $currency,
                    'budget_amount'   => $budget !== '' ? $budget : null,
                    'notes'           => $notes !== '' ? $notes : null,
                    'time_zone'       => $timeZone,
                    'kind'            => $kind,
                    'id'              => $tripId,
                ]);

                // Changed fields for the history entry. Line breaks are
                // compared without CR, since browsers submit CRLF.
                $lf = fn($text) => str_replace("\r\n", "\n", (string) $text);
                $changed = [];
                $comparisons = [
                    [$current['name'], $name, 'name'],
                    [$current['destination'], $destination, 'destination'],
                    [$current['start_date'] . '/' . $current['end_date'], $startDate . '/' . $endDate, 'dates'],
                    [$current['status'], $status, 'status'],
                    [$current['budget_currency'], $currency, 'currency'],
                    [$current['time_zone'], $timeZone, 'time zone'],
                    [$current['kind'], $kind, 'type'],
                    [$lf($current['notes'] ?? ''), $lf($notes), 'notes'],
                ];
                foreach ($comparisons as [$old, $new, $label]) {
                    if ((string) $old !== (string) $new) {
                        $changed[] = $label;
                    }
                }
                $oldBudget = $current['budget_amount'] === null ? null : (float) $current['budget_amount'];
                $newBudget = $budget === '' ? null : (float) $budget;
                if ($oldBudget !== $newBudget) {
                    $changed[] = 'budget';
                }
                if ($changed) {
                    log_trip_activity($pdo, $tripId, 'trip_updated', null, implode(', ', $changed));
                }
                $pdo->commit();

                header('Location: /customer/trips/view.php?id=' . $tripId);
                exit;

            } catch (DomainException $e) {
                $pdo->rollBack();
                $errors[] = $e->getMessage();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('TravelEase: trip update failed (code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
                $errors[] = 'Something went wrong while saving your changes. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Trip — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/trips.css">
    <link rel="stylesheet" href="/assets/css/auth.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
          integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = null; require __DIR__ . '/../../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <?php $tripId = (int) $tripId; $tripTab = null; $tripPageTitle = 'Edit ' . plan_word($kind, 'noun'); $tripPageLead = null; require __DIR__ . '/../../includes/partials/trip_header.php'; ?>

        <div class="form-card">
            <a href="/customer/trips/view.php?id=<?= (int) $tripId ?>" class="logout-link" style="display: inline-block; margin-bottom: 1.25rem;">&larr; Cancel</a>

            <?php if (!empty($errors)): ?>
                <ul class="form-errors" role="alert">
                    <?php foreach ($errors as $error): ?>
                        <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <form method="post" action="/customer/trips/edit.php?id=<?= (int) $tripId ?>" novalidate data-live-validate data-sequential>
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $tripId ?>">
                <input type="hidden" name="fingerprint" value="<?= htmlspecialchars($formFingerprint, ENT_QUOTES, 'UTF-8') ?>">

                <?php if ($staleConflict): ?>
                    <p><a href="/customer/trips/edit.php?id=<?= (int) $tripId ?>">Load the latest version instead</a></p>
                <?php endif; ?>

                <?= render_kind_options($kind) ?>

                <label for="name"><?= plan_word_live($kind, 'Name') ?></label>
                <input type="text" id="name" name="name" required minlength="<?= TRIP_TEXT_MIN_LENGTH ?>" maxlength="<?= TRIP_TEXT_MAX_LENGTH ?>"
                      <?= plan_field_attrs($kind, 'Name') ?> data-hint="<?= TRIP_TEXT_MIN_LENGTH ?>–<?= TRIP_TEXT_MAX_LENGTH ?> characters."
                       value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">

                <label for="destination"><?= plan_word_live($kind, 'Destination') ?></label>
                <input type="text" id="destination" name="destination" required minlength="<?= TRIP_TEXT_MIN_LENGTH ?>" maxlength="<?= TRIP_TEXT_MAX_LENGTH ?>"
                      <?= plan_field_attrs($kind, 'Destination') ?> data-hint="<?= TRIP_TEXT_MIN_LENGTH ?>–<?= TRIP_TEXT_MAX_LENGTH ?> characters."
                       value="<?= htmlspecialchars($destination, ENT_QUOTES, 'UTF-8') ?>">
                <div class="destination-map destination-map-inline" data-destination-map data-for="destination">
                    <div class="destination-map-canvas" role="region" aria-label="Map of the destination"></div>
                    <p class="destination-map-caption" aria-live="polite"></p>
                </div>

                <div class="date-range" data-range-summary>
                    <div>
                        <label for="start_date">Start date</label>
                        <input type="date" id="start_date" name="start_date" required min="<?= TRIP_DATE_MIN ?>" max="<?= TRIP_DATE_MAX ?>" data-label="Start date"
                               value="<?= htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <span class="date-range-arrow" aria-hidden="true">→</span>
                    <div>
                        <label for="end_date">End date</label>
                        <input type="date" id="end_date" name="end_date" required min="<?= TRIP_DATE_MIN ?>" max="<?= TRIP_DATE_MAX ?>"
                               data-after="start_date" data-max-days="<?= TRIP_MAX_DAYS ?>" data-label="End date"
                               value="<?= htmlspecialchars($endDate, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <p class="date-range-summary" aria-live="polite"></p>
                </div>

                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="planning"  <?= $status === 'planning'  ? 'selected' : '' ?>>Planning</option>
                    <option value="confirmed" <?= $status === 'confirmed' ? 'selected' : '' ?>>Confirmed</option>
                    <option value="completed" <?= $status === 'completed' ? 'selected' : '' ?>>Completed</option>
                    <option value="cancelled" <?= $status === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                </select>

                <div class="form-row">
                    <div>
                        <label for="budget_currency">Currency</label>
                        <select id="budget_currency" name="budget_currency">
                            <?php foreach (TRIP_ALLOWED_CURRENCIES as $code): ?>
                                <option value="<?= $code ?>" <?= $currency === $code ? 'selected' : '' ?>><?= $code ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="budget_amount">Budget</label>
                        <input type="text" inputmode="decimal" id="budget_amount" name="budget_amount" required data-min-amount="<?= TRIP_BUDGET_MIN ?>"
                               placeholder="e.g. 25000.00" data-rule="money" data-label="Budget" data-hint="At least <?= TRIP_BUDGET_MIN ?>."
                               value="<?= htmlspecialchars($budget, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>

                <label for="time_zone">Time zone</label>
                <select id="time_zone" name="time_zone" aria-describedby="time-zone-help"><?php foreach (DateTimeZone::listIdentifiers() as $zone): ?><option value="<?= htmlspecialchars($zone, ENT_QUOTES, 'UTF-8') ?>" <?= $timeZone === $zone ? 'selected' : '' ?>><?= htmlspecialchars(str_replace('_', ' ', $zone), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                <small id="time-zone-help">Automatic reminders that have not been sent move with a new zone. Custom reminders keep the moment you saved; only how they are shown changes.</small>

                <label for="notes">Purpose and notes</label>
                <textarea id="notes" name="notes" rows="4" maxlength="5000" data-label="Purpose and notes" data-hint="What is this plan for? Shown on the plan page." placeholder="e.g. Celebrating Ana's 30th with the college barkada"><?= htmlspecialchars($notes, ENT_QUOTES, 'UTF-8') ?></textarea>

                <button type="submit"><?= $staleConflict ? 'Save changes again' : 'Save Changes' ?></button>
            </form>
        </div>
    </main>
    <script src="/assets/js/form-validation.js" defer></script>
    <script src="/assets/js/plan-kind.js" defer></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
            integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="" defer></script>
    <script src="/assets/js/destination-map.js" defer></script>
</body>
</html>
