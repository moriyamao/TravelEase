<?php
/**
 * Packing checklist for a trip. Members see it; owners and editors manage
 * it; an item's assignee can tick their own item.
 */
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/trip_membership.php';
require_once __DIR__ . '/../../includes/trip_packing.php';
require_once __DIR__ . '/../../includes/plan_kind.php';

require_role(['customer']);

$tripId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$tripId) {
    http_response_code(400);
    die('Invalid trip.');
}
$pdo = get_db_connection();
$role = require_trip_permission($pdo, $tripId, 'view');
$canManage = trip_role_can($role, 'edit_itinerary');
$me = (int) current_user_id();
$items = list_packing_items($pdo, $tripId);
$members = $canManage ? packing_assignable_members($pdo, $tripId) : [];
$packed = count(array_filter($items, fn($i) => $i['packed_at'] !== null));
$notice = $_SESSION['packing_notice'][$tripId] ?? null;
$error = $_SESSION['packing_error'][$tripId] ?? null;
unset($_SESSION['packing_notice'][$tripId], $_SESSION['packing_error'][$tripId]);
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$packKind = plan_kind_of($pdo, $tripId);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $h(plan_word($packKind, 'packing_list')) ?> — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/trips.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/extras.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = null; require __DIR__ . '/../../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <?php $tripId = (int) $tripId; $tripTab = 'packing'; $tripPageTitle = plan_word($packKind, 'packing_list'); $tripPageLead = plan_word($packKind, 'packing_lead'); require __DIR__ . '/../../includes/partials/trip_header.php'; ?>

        <?php if ($notice): ?><p class="success-message" role="status"><?= $h($notice) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="form-errors" role="alert"><?= $h($error) ?></p><?php endif; ?>

        <section class="form-card packing-card" aria-labelledby="packing-heading">
            <div class="packing-head">
                <h2 id="packing-heading">Checklist</h2>
                <?php if ($items): ?>
                    <p class="packing-progress"><strong><?= $packed ?></strong> of <?= count($items) ?> <?= $packKind === 'event' ? 'done' : 'packed' ?></p>
                <?php endif; ?>
            </div>
            <?php if ($items): ?>
                <div class="meter" aria-hidden="true"><span style="width: <?= (int) round($packed / count($items) * 100) ?>%"></span></div>
            <?php endif; ?>

            <?php if ($canManage): ?>
                <?php if (count($items) < PACKING_MAX_ITEMS): ?>
                <form method="post" action="/customer/trips/packing_action.php" class="packing-add" novalidate data-live-validate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="trip_id" value="<?= $tripId ?>">
                    <input type="hidden" name="action" value="add">
                    <div class="packing-add-row">
                        <div class="packing-add-label">
                            <label for="label">Add an item</label>
                            <input id="label" name="label" required maxlength="<?= PACKING_LABEL_MAX ?>" placeholder="<?= $packKind === 'event' ? 'Cake, balloons, speakers…' : 'Passport, charger, sunscreen…' ?>" data-label="Item" autocomplete="off">
                        </div>
                        <div>
                            <label for="assignee_id">Who brings it</label>
                            <select id="assignee_id" name="assignee_id">
                                <option value="">Anyone</option>
                                <?php foreach ($members as $member): ?>
                                    <option value="<?= (int) $member['id'] ?>"><?= $h($member['name']) ?><?= (int) $member['id'] === $me ? ' (you)' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn-primary">Add</button>
                    </div>
                </form>
                <?php else: ?>
                    <p class="field-hint">This list has reached <?= PACKING_MAX_ITEMS ?> items. Remove some to add more.</p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (!$items): ?>
                <p class="empty-state"><?= $canManage ? 'Nothing on the list yet. Add the first item above.' : 'Nothing on the list yet. The owner or an editor can add items.' ?></p>
            <?php else: ?>
                <ul class="packing-list">
                    <?php foreach ($items as $item): $mine = (int) $item['assignee_id'] === $me; $canTick = $canManage || $mine; ?>
                        <li class="<?= $item['packed_at'] !== null ? 'is-packed' : '' ?>">
                            <?php if ($canTick): ?>
                                <form method="post" action="/customer/trips/packing_action.php" class="packing-toggle">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="trip_id" value="<?= $tripId ?>">
                                    <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
                                    <input type="hidden" name="action" value="<?= $item['packed_at'] !== null ? 'unpack' : 'pack' ?>">
                                    <button type="submit" class="packing-check" aria-label="<?= $item['packed_at'] !== null ? 'Mark not packed: ' : 'Mark packed: ' ?><?= $h($item['label']) ?>"><?= $item['packed_at'] !== null ? '✓' : '' ?></button>
                                </form>
                            <?php else: ?>
                                <span class="packing-check is-static" aria-hidden="true"><?= $item['packed_at'] !== null ? '✓' : '' ?></span>
                            <?php endif; ?>
                            <div class="packing-text">
                                <span class="packing-label"><?= $h($item['label']) ?><?php if ($item['packed_at'] !== null): ?><span class="sr-only"> (packed)</span><?php endif; ?></span>
                                <small><?= $item['assignee_name'] !== null ? $h($item['assignee_name']) . ($mine ? ' (you)' : '') : 'Anyone' ?><?= $item['packed_at'] !== null && $item['packed_by_name'] !== null ? ' · packed by ' . $h($item['packed_by_name']) : '' ?></small>
                            </div>
                            <?php if ($canManage): ?>
                                <form method="post" action="/customer/trips/packing_action.php">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="trip_id" value="<?= $tripId ?>">
                                    <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
                                    <input type="hidden" name="action" value="remove">
                                    <button type="submit" class="link-danger">Remove<span class="sr-only"> <?= $h($item['label']) ?></span></button>
                                </form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </main>
    <script src="/assets/js/form-validation.js" defer></script>
</body>
</html>
