<?php
/**
 * Event guest list: who is invited, who is coming, and each guest's private
 * RSVP link. Owners and editors manage it; other members see the totals.
 * Changes happen in guest_action.php.
 */
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/trip_membership.php';
require_once __DIR__ . '/../../includes/plan_kind.php';
require_once __DIR__ . '/../../includes/event_guests.php';

require_role(['customer']);

$tripId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$tripId) {
    http_response_code(400);
    die('Invalid event.');
}
$pdo = get_db_connection();
$role = require_trip_permission($pdo, $tripId, 'view');
$canManage = trip_role_can($role, 'edit_itinerary');
$isEvent = plan_kind_of($pdo, $tripId) === 'event';
$guests = $isEvent && $canManage ? list_event_guests($pdo, $tripId) : [];
$totals = $isEvent ? event_guest_totals($pdo, $tripId) : null;

// The raw link exists only in this one-time flash.
$newLink = $_SESSION['guest_link_new'][$tripId] ?? null;
$notice = $_SESSION['guest_notice'][$tripId] ?? null;
$error = $_SESSION['guest_error'][$tripId] ?? null;
unset($_SESSION['guest_link_new'][$tripId], $_SESSION['guest_notice'][$tripId], $_SESSION['guest_error'][$tripId]);
if (!is_array($newLink) || !is_string($newLink['url'] ?? null)) $newLink = null;
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Guests — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/trips.css">
    <link rel="stylesheet" href="/assets/css/shares.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/trip.css">
    <link rel="stylesheet" href="/assets/css/extras.css">
</head>
<body>
    <?php $navCurrent = null; require __DIR__ . '/../../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <?php $tripId = (int) $tripId; $tripTab = 'guests'; $tripPageTitle = 'Guests'; $tripPageLead = 'Invite guests with a private RSVP link. They reply without making an account.'; require __DIR__ . '/../../includes/partials/trip_header.php'; ?>

        <?php if ($notice): ?><p class="success-message" role="status"><?= $h($notice) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="form-errors" role="alert"><?= $h($error) ?></p><?php endif; ?>

        <?php if (!$isEvent): ?>
            <section class="form-card"><p class="empty-state">Guest lists are for events. To use one, open <a href="/customer/trips/edit.php?id=<?= $tripId ?>">Edit</a> and choose <strong>Event</strong>.</p></section>
        <?php else: ?>
            <section class="trip-summary guest-totals" aria-label="RSVP totals">
                <div class="summary-tile"><span class="summary-label">Going</span><strong><?= (int) $totals['going'] ?></strong><span class="summary-sub">people, with companions</span></div>
                <div class="summary-tile"><span class="summary-label">Maybe</span><strong><?= (int) $totals['maybe'] ?></strong></div>
                <div class="summary-tile"><span class="summary-label">Can’t go</span><strong><?= (int) $totals['declined'] ?></strong></div>
                <div class="summary-tile"><span class="summary-label">No reply yet</span><strong><?= (int) $totals['pending'] ?></strong><span class="summary-sub"><?= (int) $totals['invited'] ?> invited in total</span></div>
            </section>

            <?php if ($newLink !== null): ?>
                <section class="form-card share-new" aria-labelledby="new-link-heading">
                    <h2 id="new-link-heading">RSVP link for <?= $h($newLink['name'] ?? 'your guest') ?></h2>
                    <p><strong>Copy it now. It is shown only once.</strong> Send it by message or email. Anyone with the link can answer for this guest, so send it only to them. If it is lost, make a new link.</p>
                    <div class="share-copy">
                        <label class="visually-hidden" for="new-rsvp-url">RSVP link</label>
                        <input id="new-rsvp-url" type="text" readonly value="<?= $h($newLink['url']) ?>" data-share-copy-source>
                        <button type="button" class="share-button" data-share-copy hidden>Copy link</button>
                    </div>
                    <p class="share-copy-status" data-share-copy-status role="status" aria-live="polite"></p>
                </section>
            <?php endif; ?>

            <?php if ($canManage): ?>
                <section class="form-card" aria-labelledby="add-guest-heading">
                    <h2 id="add-guest-heading">Add a guest</h2>
                    <?php if (count($guests) >= GUESTS_MAX): ?>
                        <p class="field-hint">This event has <?= GUESTS_MAX ?> guests, the most allowed.</p>
                    <?php else: ?>
                        <form method="post" action="/customer/trips/guest_action.php" class="packing-add" novalidate data-live-validate>
                            <?= csrf_field() ?>
                            <input type="hidden" name="trip_id" value="<?= $tripId ?>">
                            <input type="hidden" name="action" value="add">
                            <div class="packing-add-row">
                                <div class="packing-add-label">
                                    <label for="guest-name">Name</label>
                                    <input id="guest-name" name="name" required maxlength="<?= GUEST_NAME_MAX ?>" placeholder="Ana Santos, or The Reyes family" data-label="Guest name" autocomplete="off">
                                </div>
                                <div>
                                    <label for="party-size">Party size</label>
                                    <input type="number" id="party-size" name="party_size" min="1" max="<?= GUEST_PARTY_MAX ?>" value="1" inputmode="numeric" data-label="Party size" data-hint="The guest plus anyone coming with them.">
                                </div>
                                <button type="submit" class="btn-primary">Add</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </section>

                <section class="form-card" aria-labelledby="guest-list-heading">
                    <h2 id="guest-list-heading">Guest list (<?= count($guests) ?>)</h2>
                    <?php if (!$guests): ?>
                        <p class="empty-state">No guests yet. Add the first one above.</p>
                    <?php else: ?>
                        <ul class="guest-list">
                            <?php foreach ($guests as $guest): ?>
                                <li class="guest-row rsvp-<?= $h($guest['rsvp']) ?>">
                                    <div class="guest-text">
                                        <strong><?= $h($guest['name']) ?></strong>
                                        <small>Invited: <?= (int) $guest['party_size'] === 1 ? '1 person' : (int) $guest['party_size'] . ' people' ?> · <span class="guest-rsvp"><?= $h(RSVP_LABELS[$guest['rsvp']]) ?><?= in_array($guest['rsvp'], ['going', 'maybe'], true) && $guest['attending'] !== null ? ' (' . (int) $guest['attending'] . ')' : '' ?></span></small>
                                        <?php if ($guest['guest_note'] !== null && $guest['guest_note'] !== ''): ?><p class="guest-note">“<?= $h($guest['guest_note']) ?>”</p><?php endif; ?>
                                    </div>
                                    <div class="guest-actions">
                                        <form method="post" action="/customer/trips/guest_action.php" class="guest-set">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="trip_id" value="<?= $tripId ?>">
                                            <input type="hidden" name="guest_id" value="<?= (int) $guest['id'] ?>">
                                            <input type="hidden" name="action" value="set">
                                            <label class="visually-hidden" for="rsvp-<?= (int) $guest['id'] ?>">Reply for <?= $h($guest['name']) ?></label>
                                            <select id="rsvp-<?= (int) $guest['id'] ?>" name="rsvp">
                                                <?php foreach (RSVP_LABELS as $value => $label): ?><option value="<?= $value ?>" <?= $guest['rsvp'] === $value ? 'selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn-secondary btn-sm">Save<span class="visually-hidden"> reply for <?= $h($guest['name']) ?></span></button>
                                        </form>
                                        <form method="post" action="/customer/trips/guest_action.php">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="trip_id" value="<?= $tripId ?>">
                                            <input type="hidden" name="guest_id" value="<?= (int) $guest['id'] ?>">
                                            <input type="hidden" name="action" value="link">
                                            <button type="submit" class="btn-secondary btn-sm">New link<span class="visually-hidden"> for <?= $h($guest['name']) ?></span></button>
                                        </form>
                                        <form method="post" action="/customer/trips/guest_action.php">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="trip_id" value="<?= $tripId ?>">
                                            <input type="hidden" name="guest_id" value="<?= (int) $guest['id'] ?>">
                                            <input type="hidden" name="action" value="remove">
                                            <button type="submit" class="link-danger">Remove<span class="visually-hidden"> <?= $h($guest['name']) ?></span></button>
                                        </form>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>
                <section class="form-card">
                    <h2>How RSVP links work</h2>
                    <ul class="share-facts">
                        <li>Each guest gets their own link. They see the event name, dates, venue and start time, and answer Going, Maybe or Can’t go, with an optional message.</li>
                        <li>They do not need an account. They never see the guest list, budget, notes or anything else in this plan.</li>
                        <li>A link is shown only once, when you make it. If it is lost, press <strong>New link</strong>; the old one stops working.</li>
                        <li>If a guest replies in person, set their answer here yourself.</li>
                    </ul>
                </section>
            <?php else: ?>
                <p class="empty-state">The owner or an editor manages the guest list.</p>
            <?php endif; ?>
        <?php endif; ?>
    </main>
    <script src="/assets/js/form-validation.js" defer></script>
    <script src="/assets/js/trip-share.js" defer></script>
</body>
</html>
