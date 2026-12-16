<?php
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/trip_validation.php';
require_once __DIR__ . '/../../includes/itinerary_validation.php';
require_once __DIR__ . '/../../includes/trip_recommendations.php';
require_once __DIR__ . '/../../includes/audit_log.php';
require_once __DIR__ . '/../../includes/trip_activity.php';
require_once __DIR__ . '/../../includes/funnel.php';
require_once __DIR__ . '/../../includes/plan_kind.php';

require_role(['customer']);

function plan_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$errors = [];
$notice = null;
$step = 'details';
$draftId = '';
$ideas = [];
$values = [
    'name' => '', 'destination' => '', 'start_date' => '', 'end_date' => '',
    'status' => 'planning', 'budget_currency' => 'PHP', 'budget_amount' => '',
    'notes' => '', 'interests' => '', 'pace' => 'balanced',
    'time_zone' => 'Asia/Manila', 'travelers' => '1', 'kind' => 'trip',
];
// ?kind=event opens the form with Event already chosen (landing page link).
if (($_GET['kind'] ?? '') === 'event') $values['kind'] = 'event';
$feasibility = null;
// Drafts stay in this customer's session, independently for each planning tab.
$drafts = $_SESSION['trip_planning_drafts'] ?? [];
foreach ($drafts as $key => $draft) {
    if (($draft['created_at'] ?? 0) < time() - 7200) unset($drafts[$key]);
}
$_SESSION['trip_planning_drafts'] = $drafts;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $draftId = is_string($_POST['draft_id'] ?? null) ? $_POST['draft_id'] : '';
    $draft = $_SESSION['trip_planning_drafts'][$draftId] ?? null;
    if ($draft) {
        // Drafts saved before trip time zones existed fall back to the default.
        $values = $draft['values'] + ['time_zone' => 'Asia/Manila', 'travelers' => '1', 'kind' => 'trip'];
        $ideas = $draft['ideas'];
        $feasibility = $draft['feasibility'] ?? null;
    }
    // Preserve typed details on a failed validation or expired CSRF token.
    if (in_array($action, ['recommend', 'skip'], true)) {
        foreach ($values as $field => $default) {
            $values[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : $default;
        }
        $values['budget_amount'] = normalize_money_input($values['budget_amount']);
    }
    if (!csrf_verify(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif (in_array($action, ['recommend', 'skip'], true)) {
        foreach ([
            validate_trip_name($values['name']),
            validate_trip_destination($values['destination']),
            validate_trip_dates($values['start_date'], $values['end_date']),
            validate_trip_status($values['status']),
            validate_trip_currency($values['budget_currency']),
            validate_trip_timezone($values['time_zone']),
            validate_trip_budget($values['budget_amount']),
            validate_trip_notes($values['notes']),
        ] as $error) {
            if ($error) $errors[] = $error;
        }
        if (mb_strlen($values['interests']) > 120) $errors[] = 'Interests must be 120 characters or fewer.';
        if (!isset(TRIP_PACES[$values['pace']])) $errors[] = 'Choose a valid travel pace.';
        if (!isset(PLAN_KINDS[$values['kind']])) $errors[] = 'Choose whether you are planning a trip or an event.';
        if (!preg_match('/^[1-9]\d?$/', $values['travelers'])) $errors[] = plan_word($values['kind'], 'people_label') . ' must be between 1 and 50.';
        if (!$errors) {
            $step = 'review';
            $ideas = [];
            $feasibility = null;
            if ($action === 'recommend') {
                $ideaWait = reserve_trip_recommendation(get_db_connection(), (int) current_user_id());
                if ($ideaWait > 0) {
                    $notice = 'Please wait ' . ($ideaWait > 60 ? 'a few minutes' : $ideaWait . ' seconds')
                        . ' before asking for more ideas. You can still create your ' . plan_word($values['kind'], 'noun') . ' below.';
                } else {
                    $result = trip_recommendations($values, $values['interests'], $values['pace'], (int) $values['travelers']);
                    $ideas = $result['ideas'];
                    $feasibility = $result['feasibility'];
                    audit_log(get_db_connection(), 'ai_trip_ideas', [
                        'outcome' => $result['error'] ? 'failed' : 'success', 'details' => 'New trip form',
                    ]);
                    $notice = $result['error'];
                }
            }
            // Replace only the draft belonging to this form, keeping other tabs intact.
            if ($draft) unset($_SESSION['trip_planning_drafts'][$draftId]);
            $draftId = bin2hex(random_bytes(16));
            while (count($_SESSION['trip_planning_drafts']) >= 5) array_shift($_SESSION['trip_planning_drafts']);
            $_SESSION['trip_planning_drafts'][$draftId] = ['values' => $values, 'ideas' => $ideas, 'feasibility' => $feasibility, 'created_at' => time()];
        }
    } elseif (in_array($action, ['back', 'create'], true)) {
        if (!$draft) {
            $errors[] = 'This planning draft expired or was already saved. Please start a new plan.';
        } elseif ($action === 'create') {
            $step = 'review';
            $selected = [];
            $submitted = $_POST['ideas'] ?? [];
            if (!is_array($submitted) || count($submitted) > TRIP_IDEAS_MAX) {
                $errors[] = 'Invalid activity selection.';
            } else {
                foreach ($ideas as $index => $idea) {
                    $entry = $submitted[$index] ?? [];
                    if (!is_array($entry)) { $errors[] = 'Invalid activity selection.'; continue; }
                    // AI ideas are read-only except their day (consultation item 11):
                    // title, place, time, cost and notes come from the saved draft.
                    if (isset($entry['date'])) {
                        if (!is_string($entry['date'])) { $errors[] = 'Invalid activity details.'; continue; }
                        $ideas[$index]['date'] = trim($entry['date']);
                    }
                    $ideas[$index]['selected'] = isset($entry['selected']);
                    if (!$ideas[$index]['selected']) continue;
                    $item = $ideas[$index];
                    foreach ([
                        validate_item_title($item['title']),
                        validate_item_location($item['location']),
                        validate_item_date($item['date'], $values['start_date'], $values['end_date']),
                        validate_item_notes($item['notes']),
                    ] as $error) {
                        if ($error) $errors[] = $error;
                    }
                    $selected[] = $item;
                }
            }
            if (!$errors) {
                $pdo = get_db_connection();
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare(
                        'INSERT INTO trips (user_id, kind, name, destination, start_date, end_date, status, budget_currency, budget_amount, notes, time_zone)
                         VALUES (:user_id, :kind, :name, :destination, :start_date, :end_date, :status, :budget_currency, :budget_amount, :notes, :time_zone)'
                    );
                    $stmt->execute([
                        'user_id' => current_user_id(), 'kind' => plan_kind($values['kind']), 'name' => $values['name'], 'destination' => $values['destination'],
                        'start_date' => $values['start_date'], 'end_date' => $values['end_date'], 'status' => $values['status'],
                        'budget_currency' => $values['budget_currency'],
                        'budget_amount' => $values['budget_amount'] !== '' ? $values['budget_amount'] : null,
                        'notes' => $values['notes'] !== '' ? $values['notes'] : null,
                        'time_zone' => $values['time_zone'],
                    ]);
                    $tripId = (int) $pdo->lastInsertId();
                    $stmt = $pdo->prepare(
                        'INSERT INTO trip_memberships (trip_id, user_id, role)
                         VALUES (:trip_id, :user_id, :role)'
                    );
                    $stmt->execute([
                        'trip_id' => $tripId,
                        'user_id' => current_user_id(),
                        'role' => 'owner',
                    ]);
                    log_trip_activity($pdo, $tripId, 'trip_created');
                    if ($selected) {
                        $stmt = $pdo->prepare(
                            'INSERT INTO itinerary_items (trip_id, item_date, item_time, end_time, title, location, notes, estimated_cost)
                             VALUES (:trip_id, :item_date, :item_time, :end_time, :title, :location, :notes, :cost)'
                        );
                        foreach ($selected as $item) {
                            $stmt->execute([
                                'trip_id' => $tripId, 'item_date' => $item['date'], 'title' => $item['title'],
                                'item_time' => ($item['time'] ?? '') !== '' ? $item['time'] : null,
                                'end_time' => ($item['end_time'] ?? '') !== '' ? $item['end_time'] : null,
                                'location' => $item['location'] !== '' ? $item['location'] : null,
                                'notes' => $item['notes'] !== '' ? $item['notes'] : null,
                                'cost' => isset($item['cost']) && (float) $item['cost'] > 0 ? $item['cost'] : null,
                            ]);
                        }
                    }
                    $pdo->commit();
                    if ($selected) {
                        audit_log($pdo, 'ai_suggestion_applied', [
                            'trip_id' => $tripId, 'target_type' => 'trip', 'target_id' => $tripId,
                            'details' => count($selected) . ' AI idea(s) added on trip creation',
                        ]);
                    }
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM trips WHERE user_id = :user_id');
                    $stmt->execute(['user_id' => current_user_id()]);
                    if ((int) $stmt->fetchColumn() === 1) {
                        record_funnel_event($pdo, 'first_trip');
                    }
                    unset($_SESSION['trip_planning_drafts'][$draftId]);
                    header('Location: /customer/trips/view.php?id=' . $tripId);
                    exit;
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('TravelEase: planning draft save failed (database code ' . (int) ($exception->errorInfo[1] ?? 0) . ').');
                    $errors[] = 'Your plan could not be saved. Please try again.';
                }
            }
        }
    } else {
        $errors[] = 'Choose a planning action to continue.';
    }
}
$dayCount = $values['start_date'] && $values['end_date'] && !validate_trip_dates($values['start_date'], $values['end_date'])
    ? (int) (new DateTime($values['start_date']))->diff(new DateTime($values['end_date']))->days + 1 : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Plan a <?= plan_word($values['kind'], 'noun') ?> — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/trips.css">
    <link rel="stylesheet" href="/assets/css/planning.css?v=20261216-1">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
          integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = 'trips'; require __DIR__ . '/../../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page planning-page" id="main-content" tabindex="-1">
    <div class="planning-layout">
        <aside class="planning-intro">
            <p class="eyebrow">Make room for the memorable</p>
            <h1><?= $step === 'details' ? 'Your next plan starts here.' : 'A few ideas. Your kind of ' . plan_word($values['kind'], 'noun') . '.' ?></h1>
            <p>Trips and events: bring the places, people and things you love into one thoughtful plan.</p>
            <ol class="planning-steps" aria-label="Planning progress">
                <li <?= $step === 'details' ? 'aria-current="step"' : '' ?>><span>01</span><div><strong>Set the scene</strong><small>Where, when, and your style</small></div></li>
                <li <?= $step === 'review' ? 'aria-current="step"' : '' ?>><span>02</span><div><strong>Make it yours</strong><small>Review ideas and create your plan</small></div></li>
            </ol>
            <div class="destination-map planning-postcard" data-destination-map<?= $step === 'details' ? ' data-for="destination"' : '' ?> data-destination="<?= plan_escape($values['destination']) ?>">
                <div class="destination-map-canvas" role="region" aria-label="Map of your destination"></div>
                <div class="destination-map-fallback" aria-hidden="true">
                    <svg viewBox="0 0 320 145" fill="none"><path d="M18 115C70 115 37 36 104 39S177 157 207 76 264 20 299 36" stroke="currentColor" stroke-width="2" stroke-dasharray="5 7"/><circle cx="18" cy="115" r="6" fill="currentColor"/><circle cx="207" cy="76" r="6" fill="currentColor"/><path d="m288 27 21 9-23 6 6-7z" fill="currentColor"/></svg>
                </div>
                <p class="destination-map-caption" aria-live="polite">Leave a little room for discovery.</p>
            </div>
        </aside>
        <section class="planning-panel" aria-labelledby="planning-heading">
            <?php if ($errors): ?><ul class="form-errors" role="alert"><?php foreach (array_unique($errors) as $error): ?><li><?= plan_escape($error) ?></li><?php endforeach; ?></ul><?php endif; ?>
            <?php if ($step === 'details'): ?>
                <p class="eyebrow">Step 01 / Details</p>
                <h2 id="planning-heading"><?= plan_word_live($values['kind'], 'where') ?></h2>
                <p class="planning-subtitle">Start with the essentials. We’ll help with the inspiration.</p>
                <form method="post" action="/customer/trips/create.php" class="planning-form" novalidate data-live-validate data-sequential>
                    <?= csrf_field() ?>
                    <input type="hidden" name="draft_id" value="<?= plan_escape($draftId) ?>">
                    <?= render_kind_options($values['kind']) ?>
                    <label for="destination"><?= plan_word_live($values['kind'], 'Destination') ?></label>
                    <input id="destination" name="destination"<?= plan_field_attrs($values['kind'], 'Destination', 'destination_hint') ?> minlength="<?= TRIP_TEXT_MIN_LENGTH ?>" maxlength="<?= TRIP_TEXT_MAX_LENGTH ?>" required data-hint="<?= TRIP_TEXT_MIN_LENGTH ?>–<?= TRIP_TEXT_MAX_LENGTH ?> characters." value="<?= plan_escape($values['destination']) ?>">
                    <label for="name"><?= plan_word_live($values['kind'], 'name_label') ?></label>
                    <input id="name" name="name"<?= plan_field_attrs($values['kind'], 'Name', 'name_placeholder') ?> minlength="<?= TRIP_TEXT_MIN_LENGTH ?>" maxlength="<?= TRIP_TEXT_MAX_LENGTH ?>" required data-hint="<?= TRIP_TEXT_MIN_LENGTH ?>–<?= TRIP_TEXT_MAX_LENGTH ?> characters." value="<?= plan_escape($values['name']) ?>">
                    <div class="date-range" data-range-summary>
                        <div><label for="start_date"><?= plan_word_live($values['kind'], 'Start') ?></label><input type="date" id="start_date" name="start_date" required min="<?= TRIP_DATE_MIN ?>" max="<?= TRIP_DATE_MAX ?>"<?= plan_field_attrs($values['kind'], 'Start_label') ?> value="<?= plan_escape($values['start_date']) ?>"></div>
                        <span class="date-range-arrow" aria-hidden="true">→</span>
                        <div><label for="end_date"><?= plan_word_live($values['kind'], 'End') ?></label><input type="date" id="end_date" name="end_date" required min="<?= TRIP_DATE_MIN ?>" max="<?= TRIP_DATE_MAX ?>" data-after="start_date" data-max-days="<?= TRIP_MAX_DAYS ?>"<?= plan_field_attrs($values['kind'], 'End_label') ?> value="<?= plan_escape($values['end_date']) ?>"></div>
                        <p class="date-range-summary" aria-live="polite"></p>
                    </div>
                    <div class="form-row">
                        <div><label for="budget_currency">Currency</label><select id="budget_currency" name="budget_currency"><?php foreach (TRIP_ALLOWED_CURRENCIES as $code): ?><option <?= $values['budget_currency'] === $code ? 'selected' : '' ?>><?= $code ?></option><?php endforeach; ?></select></div>
                        <div><label for="budget_amount"><?= plan_word_live($values['kind'], 'Budget') ?></label><input inputmode="decimal" id="budget_amount" name="budget_amount" required data-min-amount="<?= TRIP_BUDGET_MIN ?>" placeholder="Your total budget" data-rule="money"<?= plan_field_attrs($values['kind'], 'Budget') ?> data-hint="At least <?= TRIP_BUDGET_MIN ?>, like 25000 or 25,000.50. The AI plans within it." value="<?= plan_escape($values['budget_amount']) ?>"></div>
                    </div>
                    <label for="time_zone">Time zone</label>
                    <select id="time_zone" name="time_zone" aria-describedby="time-zone-help"><?php foreach (DateTimeZone::listIdentifiers() as $zone): ?><option value="<?= htmlspecialchars($zone, ENT_QUOTES, 'UTF-8') ?>" <?= $values['time_zone'] === $zone ? 'selected' : '' ?>><?= htmlspecialchars(str_replace('_', ' ', $zone), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                    <small id="time-zone-help">Reminder times use this zone. You can change it later.</small>
                    <div class="planning-divider"></div>
                    <h3>A plan that feels like you</h3>
                    <label for="interests">What would you love to do?</label>
                    <input id="interests" name="interests" maxlength="120" data-label="Interests" data-hint="Up to 120 characters."<?= plan_field_attrs($values['kind'], null, 'interests_hint') ?> value="<?= plan_escape($values['interests']) ?>">
                    <label for="travelers"><?= plan_word_live($values['kind'], 'people_question') ?></label>
                    <input type="number" id="travelers" name="travelers" required min="1" max="50" inputmode="numeric" pattern="[1-9][0-9]?" data-pattern-message="Enter a number from 1 to 50." <?= plan_field_attrs($values['kind'], 'people_label') ?> data-hint="Used to check whether the budget is realistic for your group." value="<?= plan_escape($values['travelers']) ?>">
                    <?= render_pace_options($values['pace'], 'Your pace') ?>
                    <details class="planning-extra"><summary>Purpose, notes and status</summary>
                        <label for="notes">Purpose and notes</label><textarea id="notes" name="notes" rows="3" maxlength="5000" data-label="Purpose and notes" data-hint="What is this plan for? Shown on the plan page." placeholder="e.g. Celebrating Ana's 30th with the college barkada"><?= plan_escape($values['notes']) ?></textarea>
                        <label for="status">Status</label><select id="status" name="status"><?php foreach (['planning', 'confirmed', 'completed', 'cancelled'] as $status): ?><option value="<?= $status ?>" <?= $values['status'] === $status ? 'selected' : '' ?>><?= ucfirst($status) ?></option><?php endforeach; ?></select>
                    </details>
                    <button class="planning-primary" name="action" value="recommend"><?= plan_word_live($values['kind'], 'ideas') ?> <span aria-hidden="true">↗</span></button>
                    <button class="planning-secondary" name="action" value="skip"><?= plan_word_live($values['kind'], 'own') ?></button>
                    <p class="planning-disclosure">To suggest activities, we send your plan type, place, dates, budget, number of people, interests, and pace to our AI provider. It keeps the ideas within your budget and checks whether the plan is realistic. You review every idea before saving.</p>
                </form>
                <script src="/assets/js/form-validation.js" defer></script>
                <script src="/assets/js/plan-kind.js" defer></script>
            <?php else: ?>
                <p class="eyebrow">Step 02 / Your starting <?= plan_word($values['kind'], 'itinerary') ?></p>
                <h2 id="planning-heading">Choose what speaks to you.</h2>
                <p class="planning-subtitle">Keep the ideas you like and pick the day for each, or start with an empty <?= plan_word($values['kind'], 'itinerary') ?>.</p>
                <div class="planning-trip-summary"><strong><?= plan_escape($values['name']) ?></strong><span><?= plan_escape($values['destination']) ?> · <?= $dayCount ?> <?= $dayCount === 1 ? 'day' : 'days' ?></span><span><?= plan_escape($values['start_date']) ?> → <?= plan_escape($values['end_date']) ?></span></div>
                <?= render_feasibility($feasibility, $values['budget_currency']) ?>
                <?php if ($notice): ?><p class="planning-notice" role="status"><?= plan_escape($notice) ?> You can continue with an empty itinerary or go back to try again.</p><?php endif; ?>
                <form method="post" action="/customer/trips/create.php" class="planning-form" novalidate data-live-validate>
                    <?= csrf_field() ?><input type="hidden" name="draft_id" value="<?= plan_escape($draftId) ?>">
                    <?php if (!$ideas): ?><div class="planning-empty"><h3>A little space for your own discoveries.</h3><p>Create your <?= plan_word($values['kind'], 'noun') ?> now and add activities from the planner whenever you’re ready.</p></div><?php endif; ?>
                    <?php foreach ($ideas as $index => $idea): ?>
                        <article class="planning-idea">
                            <div class="planning-idea-top"><span class="eyebrow">AI activity idea <?= $index + 1 ?></span><label class="include-toggle"><input type="checkbox" name="ideas[<?= $index ?>][selected]" value="1" <?= !empty($idea['selected']) ? 'checked' : '' ?>><span class="include-off">Include in my <?= plan_word($values['kind'], 'itinerary') ?></span><span class="include-on">Included in my <?= plan_word($values['kind'], 'itinerary') ?></span></label></div>
                            <?= render_idea_details($idea + ['time' => '', 'end_time' => '', 'cost' => '0'], $values['budget_currency'], $values['destination']) ?>
                            <?= render_idea_day_select('idea-date-' . $index, 'ideas[' . $index . '][date]', $values, $idea['date']) ?>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($ideas): ?><p class="planning-disclosure">AI ideas may contain inaccurate place information. Verify availability, travel times, and opening hours before visiting. Nothing is booked through this plan.</p><?php endif; ?>
                    <button class="planning-primary" name="action" value="create"><?= plan_word($values['kind'], 'create') ?> <span aria-hidden="true">→</span></button>
                    <button class="planning-secondary" name="action" value="back" formnovalidate data-skip-validation>← Edit details</button>
                </form>
                <script src="/assets/js/form-validation.js" defer></script>
            <?php endif; ?>
        </section>
    </div>
</main>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
            integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="" defer></script>
    <script src="/assets/js/destination-map.js" defer></script>
</body>
</html>
