<?php
/**
 * Public RSVP page for an event guest (migration 036). No account needed.
 *
 * The link's secret is in the URL fragment (/public/rsvp.php#secret), which
 * browsers never send, so it stays out of request URLs, logs and Referer
 * headers. rsvp.js copies it into the form below and submits it by POST.
 * The guest sees only the event's name, dates, venue and first start time,
 * and their own reply. Only a hash of the secret is stored.
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';   // current_user_id() is null here: guests are anonymous
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/trip_activity.php';
require_once __DIR__ . '/../includes/event_guests.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; "
    . "base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$state = 'opening';   // opening | invalid | limited | form | ended | cancelled | error
$guest = null;
$message = null;
$errors = [];
$token = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = is_string($_POST['token'] ?? null) ? trim($_POST['token']) : '';
    $action = $_POST['action'] ?? '';
    try {
        $pdo = get_db_connection();
        if (!csrf_verify(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
            $state = 'invalid';
            $message = 'This page expired. Open your RSVP link again.';
        } elseif (rate_limit_reserve($pdo, rate_limit_ip_key('rsvp'), 60, 3600) > 0) {
            $state = 'limited';
        } elseif (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            $state = 'invalid';
        } else {
            $load = function () use ($pdo, $token) {
                $stmt = $pdo->prepare(
                    'SELECT g.id, g.trip_id, g.name AS guest_name, g.party_size, g.attending, g.rsvp, g.guest_note,
                            t.name, t.destination, t.start_date, t.end_date, t.status, t.kind, t.time_zone,
                            (SELECT MIN(i.item_time) FROM itinerary_items i WHERE i.trip_id = t.id AND i.item_date = t.start_date) AS first_time
                     FROM event_guests g JOIN trips t ON t.id = g.trip_id
                     WHERE g.token_hash = :hash'
                );
                $stmt->execute(['hash' => hash('sha256', $token)]);
                return $stmt->fetch() ?: null;
            };
            $guest = $load();
            if (!$guest || $guest['kind'] !== 'event') {
                $state = 'invalid';
            } elseif ($guest['status'] === 'cancelled') {
                $state = 'cancelled';
            } elseif ($guest['end_date'] < (new DateTimeImmutable('now', new DateTimeZone($guest['time_zone'])))->format('Y-m-d')) {
                $state = 'ended';
            } else {
                $state = 'form';
                if ($action === 'respond') {
                    $rsvp = is_string($_POST['rsvp'] ?? null) ? $_POST['rsvp'] : '';
                    $size = is_string($_POST['party_size'] ?? null) ? trim($_POST['party_size']) : '';
                    $note = is_string($_POST['note'] ?? null) ? trim(str_replace("\r\n", "\n", $_POST['note'])) : '';
                    if (!in_array($rsvp, ['going', 'maybe', 'declined'], true)) $errors[] = 'Choose Going, Maybe or Can’t go.';
                    // A guest may bring fewer people than invited, never more.
                    if ($rsvp !== 'declined' && (!preg_match('/^[1-9]\d?$/', $size) || (int) $size > (int) $guest['party_size'])) {
                        $errors[] = 'Choose how many are coming, from 1 to ' . (int) $guest['party_size'] . '.';
                    }
                    if (mb_strlen($note) > GUEST_NOTE_MAX || !mb_check_encoding($note, 'UTF-8')) $errors[] = 'Messages must be ' . GUEST_NOTE_MAX . ' characters or fewer.';
                    if (!$errors) {
                        $pdo->beginTransaction();
                        // Re-check by hash: a new link or removal since loading the page stops the reply.
                        $stmt = $pdo->prepare(
                            'UPDATE event_guests SET rsvp = :rsvp, attending = :size,
                                    guest_note = :note, responded_at = UTC_TIMESTAMP()
                             WHERE id = :id AND token_hash = :hash'
                        );
                        $stmt->execute([
                            'rsvp' => $rsvp, 'size' => $rsvp === 'declined' ? null : (int) $size,
                            'note' => $note !== '' ? $note : null, 'id' => $guest['id'], 'hash' => hash('sha256', $token),
                        ]);
                        if ($stmt->rowCount() === 0 && !$load()) {
                            $pdo->rollBack();
                            $state = 'invalid';
                        } else {
                            log_trip_activity($pdo, (int) $guest['trip_id'], 'guest_rsvp', null,
                                $guest['guest_name'] . ': ' . RSVP_LABELS[$rsvp] . ($rsvp !== 'declined' ? ' (' . (int) $size . ')' : ''), true);
                            $pdo->commit();
                            $guest = $load();
                            $message = $rsvp === 'declined' ? 'Thanks for letting them know.' : 'Thanks! Your reply was sent.';
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('TravelEase: RSVP page failed (' . get_class($e) . ').');
        $state = 'error';
    }
}

$fmtDate = fn(string $d) => (new DateTimeImmutable($d))->format('D, M j, Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $state === 'form' ? 'RSVP: ' . $h($guest['name']) : 'RSVP' ?> — TravelEase</title>
    <link rel="stylesheet" href="/assets/css/shares.css">
</head>
<body class="share-public">
    <main class="share-page">
        <header class="share-header">
            <span class="share-brand"><svg class="share-brand-mark" viewBox="0 0 512 512" width="30" height="30" aria-hidden="true" focusable="false"><rect width="512" height="512" rx="120" fill="#152b43"/><path d="M112 388C236 388 238 252 352 252" fill="none" stroke="#f6f2e8" stroke-width="42" stroke-linecap="round"/><circle cx="112" cy="388" r="30" fill="#f6f2e8"/><path d="M370 290C336 244 306 214 306 166a64 64 0 1 1 128 0c0 48-30 78-64 124Z" fill="#bd4d28"/><circle cx="370" cy="166" r="25" fill="#f6f2e8"/></svg><span>Travel<span class="share-brand-accent">Ease</span></span></span>
            <a href="/public/information.php" target="_blank" rel="noopener noreferrer">Privacy</a>
        </header>

        <?php if ($state === 'opening'): ?>
            <p class="share-status" data-rsvp-status role="status" aria-live="polite">Opening your invitation…</p>
            <noscript><p class="share-error">This page needs JavaScript to open an RSVP link.</p></noscript>
        <?php elseif ($state === 'form' || $state === 'ended' || $state === 'cancelled'): ?>
            <section class="share-panel" aria-labelledby="rsvp-heading">
                <p class="share-eyebrow">You’re invited, <?= $h($guest['guest_name']) ?></p>
                <h1 id="rsvp-heading"><?= $h($guest['name']) ?></h1>
                <p class="share-dates"><?= $h($fmtDate($guest['start_date'])) ?><?= $guest['end_date'] !== $guest['start_date'] ? ' to ' . $h($fmtDate($guest['end_date'])) : '' ?><?= $guest['first_time'] !== null ? ', starts ' . $h(substr($guest['first_time'], 0, 5)) : '' ?></p>
                <p class="share-zone">Venue: <?= $h($guest['destination']) ?></p>

                <?php if ($state === 'cancelled'): ?>
                    <p class="share-error">This event was cancelled.</p>
                <?php elseif ($state === 'ended'): ?>
                    <p class="share-note">This event has ended. Replies are closed.</p>
                <?php else: ?>
                    <?php if ($message): ?><p class="share-status" role="status"><?= $h($message) ?></p><?php endif; ?>
                    <?php if ($errors): ?><ul class="share-error" role="alert"><?php foreach ($errors as $error): ?><li><?= $h($error) ?></li><?php endforeach; ?></ul><?php endif; ?>
                    <p>Your reply: <strong><?= $h(RSVP_LABELS[$guest['rsvp']]) ?></strong><?= in_array($guest['rsvp'], ['going', 'maybe'], true) ? ' (' . (int) ($guest['attending'] ?? $guest['party_size']) . ')' : '' ?>. You can change it any time with this link.</p>
                    <form method="post" action="/public/rsvp.php" class="share-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="respond">
                        <input type="hidden" name="token" value="<?= $h($token) ?>">
                        <fieldset>
                            <legend>Will you come?</legend>
                            <?php foreach (['going' => 'Going', 'maybe' => 'Maybe', 'declined' => 'Can’t go'] as $value => $label): ?>
                                <label class="share-choice"><input type="radio" name="rsvp" value="<?= $value ?>" <?= $guest['rsvp'] === $value ? 'checked' : '' ?> required> <?= $h($label) ?></label>
                            <?php endforeach; ?>
                        </fieldset>
                        <?php if ((int) $guest['party_size'] > 1): ?>
                            <label for="party_size">How many are coming (including you)?</label>
                            <select id="party_size" name="party_size">
                                <?php for ($n = 1; $n <= (int) $guest['party_size']; $n++): ?><option value="<?= $n ?>" <?= $n === (int) ($guest['attending'] ?? $guest['party_size']) ? 'selected' : '' ?>><?= $n ?></option><?php endfor; ?>
                            </select>
                        <?php else: ?>
                            <input type="hidden" name="party_size" value="1">
                        <?php endif; ?>
                        <label for="note">Message for the hosts (optional)</label>
                        <textarea id="note" name="note" rows="3" maxlength="<?= GUEST_NOTE_MAX ?>" class="rsvp-note"><?= $h($guest['guest_note'] ?? '') ?></textarea>
                        <button type="submit" class="share-button">Send reply</button>
                    </form>
                    <p class="share-note">The hosts see your reply, party size and message. You don’t need an account.</p>
                <?php endif; ?>
            </section>
        <?php elseif ($state === 'limited'): ?>
            <p class="share-status share-error" role="alert">Too many tries from this connection. Please wait a while and open your link again.</p>
        <?php elseif ($state === 'error'): ?>
            <p class="share-status share-error" role="alert">Something went wrong. Please try your link again in a moment.</p>
        <?php else: ?>
            <p class="share-status share-error" role="alert"><?= $h($message ?? 'This RSVP link is not valid. It may have been replaced with a new one. Ask the host for your current link.') ?></p>
        <?php endif; ?>
        <?php // Opens a link pasted into this tab later, too (only the fragment changes then). ?>
        <form method="post" action="/public/rsvp.php" data-rsvp-open hidden>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="open">
            <input type="hidden" name="token" value="" data-rsvp-token>
        </form>
    </main>
    <script src="/assets/js/rsvp.js" defer></script>
</body>
</html>
