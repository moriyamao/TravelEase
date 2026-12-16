<?php
/**
 * Ratings, reviews and news (consultation item 1). Everyone, signed in or
 * not, sees the average rating, recent reviews and site updates. Signed-in
 * customers rate TravelEase (one review each, editable). Administrators post
 * updates and can hide abusive reviews.
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/site_feedback.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/rate_limit.php';

$pdo = get_db_connection();
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$signedIn = is_logged_in();
if ($signedIn) {
    sync_current_user_session();
}
$role = $signedIn ? current_user_role() : null;
$userId = $signedIn ? (int) current_user_id() : 0;
$notice = $_SESSION['feedback_notice'] ?? null;
$error = $_SESSION['feedback_error'] ?? null;
unset($_SESSION['feedback_notice'], $_SESSION['feedback_error']);
$back = function (string $key, string $text, string $anchor = '') {
    $_SESSION[$key] = $text;
    header('Location: /public/feedback.php' . $anchor, true, 303);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$signedIn) {
        header('Location: /auth/login.php');
        exit;
    }
    if (!csrf_verify(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        $back('feedback_error', 'Your session expired. Please try again.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    try {
        if ($action === 'review' && $role === 'customer') {
            $rating = is_string($_POST['rating'] ?? null) ? $_POST['rating'] : '';
            $comment = is_string($_POST['comment'] ?? null) ? trim(str_replace("\r\n", "\n", $_POST['comment'])) : '';
            if ($err = validate_review($rating, $comment)) {
                $back('feedback_error', $err, '#rate');
            }
            if (rate_limit_reserve($pdo, rate_limit_key('site_review', (string) $userId), 10, 3600) > 0) {
                $back('feedback_error', 'Too many changes. Please try again later.', '#rate');
            }
            $stmt = $pdo->prepare('INSERT INTO site_reviews (user_id, rating, comment) VALUES (:u, :r, :c)
                ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment)');
            $stmt->execute(['u' => $userId, 'r' => (int) $rating, 'c' => $comment !== '' ? $comment : null]);
            $back('feedback_notice', 'Thank you. Your rating is saved.', '#rate');
        } elseif ($action === 'delete_review' && $role === 'customer') {
            $pdo->prepare('DELETE FROM site_reviews WHERE user_id = :u')->execute(['u' => $userId]);
            $back('feedback_notice', 'Your review was removed.', '#rate');
        } elseif ($action === 'post_update' && $role === 'admin') {
            $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
            $body = is_string($_POST['body'] ?? null) ? trim(str_replace("\r\n", "\n", $_POST['body'])) : '';
            if ($err = validate_site_update($title, $body)) {
                $back('feedback_error', $err, '#updates');
            }
            $pdo->prepare('INSERT INTO site_updates (title, body, created_by) VALUES (:t, :b, :u)')->execute(['t' => $title, 'b' => $body, 'u' => $userId]);
            audit_log($pdo, 'admin_update_posted', ['target_type' => 'site_update', 'target_id' => (int) $pdo->lastInsertId(), 'details' => mb_substr($title, 0, 120)]);
            $back('feedback_notice', 'Update posted. Visitors see it on the home page and here.', '#updates');
        } elseif ($action === 'delete_update' && $role === 'admin') {
            $id = filter_var($_POST['update_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id) {
                $pdo->prepare('DELETE FROM site_updates WHERE id = :id')->execute(['id' => $id]);
                audit_log($pdo, 'admin_update_deleted', ['target_type' => 'site_update', 'target_id' => $id]);
            }
            $back('feedback_notice', 'Update deleted.', '#updates');
        } elseif ($action === 'toggle_review' && $role === 'admin') {
            $id = filter_var($_POST['review_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id) {
                $pdo->prepare('UPDATE site_reviews SET hidden_at = IF(hidden_at IS NULL, UTC_TIMESTAMP(), NULL), updated_at = updated_at WHERE id = :id')->execute(['id' => $id]);
                audit_log($pdo, 'admin_review_hidden', ['target_type' => 'site_review', 'target_id' => $id]);
            }
            $back('feedback_notice', 'Review visibility changed.', '#reviews');
        } else {
            http_response_code(403);
            exit('This action is not allowed for your account.');
        }
    } catch (PDOException $e) {
        error_log('TravelEase: feedback action failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
        $back('feedback_error', 'This feature needs database migration 035, or something went wrong. Please try again.');
    }
}

$summary = site_rating_summary($pdo);
$reviews = site_recent_reviews($pdo, 30, $role === 'admin');
$updates = site_recent_updates($pdo, 20);
$mine = $role === 'customer' ? site_user_review($pdo, $userId) : null;
$fmtDate = fn($ts) => $h(date('F j, Y', strtotime($ts . ' UTC')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ratings & updates — TravelEase</title>
    <meta name="description" content="What travelers think of TravelEase, and the latest news and updates.">
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/information.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php if ($signedIn): ?>
        <?php $navCurrent = 'feedback'; require __DIR__ . '/../includes/partials/app_header.php'; ?>
    <?php endif; ?>
    <main class="<?= $signedIn ? 'app-page legacy-page' : 'info-page' ?> feedback-page" id="main-content" tabindex="-1">
        <?php if (!$signedIn): ?>
            <header class="info-header">
                <a class="info-brand-mark" href="/public/index.php"><img src="/assets/images/travelease-logo-mark.svg" alt="" width="32" height="32"><span class="app-wordmark">Travel<span>Ease</span></span></a>
                <a href="/auth/login.php">Sign in</a>
            </header>
        <?php endif; ?>
        <section class="fb-hero" aria-labelledby="fb-title">
            <div class="fb-hero-copy">
                <p class="eyebrow">Community</p>
                <h1 class="page-title" id="fb-title">Ratings &amp; updates</h1>
                <p class="section-lead">What travelers think of TravelEase, and what is new on the site. Your rating helps other travelers and tells the team what to improve.</p>
                <p class="fb-hero-links"><a href="#rate" class="btn-primary btn-sm"><?= $role === 'customer' ? ($mine ? 'Edit my rating' : 'Rate TravelEase') : 'How to rate' ?></a> <a href="#updates" class="btn-secondary btn-sm">See what&rsquo;s new</a></p>
            </div>
            <div class="fb-hero-score rating-summary" id="rating-overview" aria-labelledby="rating-heading">
                <h2 id="rating-heading" class="sr-only">Overall rating</h2>
            <?php if ($summary['count'] > 0): ?>
                    <p class="rating-big"><strong><?= $h(number_format($summary['average'], 1)) ?></strong> <?= star_text($summary['average']) ?>
                        <span class="muted"><?= (int) $summary['count'] ?> rating<?= $summary['count'] === 1 ? '' : 's' ?></span></p>
                    <ul class="rating-bars">
                        <?php foreach ($summary['stars'] as $stars => $n): ?>
                            <li><span><?= $stars ?> star<?= $stars === 1 ? '' : 's' ?></span><span class="rating-bar"><span style="width: <?= $summary['count'] ? round($n / $summary['count'] * 100) : 0 ?>%"></span></span><span><?= (int) $n ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="empty-state">No ratings yet. Be the first to rate TravelEase.</p>
                <?php endif; ?>
            </div>
        </section>
        <?php if ($notice): ?><p class="notice notice-success" role="status"><?= $h($notice) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="notice notice-error" role="alert"><?= $h($error) ?></p><?php endif; ?>

        <div class="fb-layout">
            <div class="fb-main">
        <section class="form-card fb-card fb-rate" id="rate" aria-labelledby="rate-heading">
            <h2 id="rate-heading"><?= $mine ? 'Your rating' : 'Rate TravelEase' ?></h2>
            <?php if ($role === 'customer'): ?>
                <?php if ($mine && $mine['hidden_at'] !== null): ?><p class="notice notice-warning">An administrator hid your review from the public list. You can still edit it.</p><?php endif; ?>
                <form method="post" action="/public/feedback.php" novalidate data-live-validate class="review-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="review">
                    <fieldset class="star-input">
                        <legend>Your rating</legend>
                        <?php for ($s = 5; $s >= 1; $s--): ?>
                            <input type="radio" id="rating-<?= $s ?>" name="rating" value="<?= $s ?>" required <?= (int) ($mine['rating'] ?? 0) === $s ? 'checked' : '' ?>>
                            <label for="rating-<?= $s ?>" title="<?= $s ?> star<?= $s === 1 ? '' : 's' ?>"><span aria-hidden="true">★</span><span class="sr-only"><?= $s ?> star<?= $s === 1 ? '' : 's' ?></span></label>
                        <?php endfor; ?>
                    </fieldset>
                    <p class="star-caption" aria-hidden="true"></p>
                    <label for="comment">Comment</label>
                    <textarea id="comment" name="comment" rows="3" maxlength="<?= REVIEW_COMMENT_MAX ?>" data-label="Comment" data-hint="Up to <?= REVIEW_COMMENT_MAX ?> characters. Shown with your first name and last initial."><?= $h($mine['comment'] ?? '') ?></textarea>
                    <button type="submit" class="btn-primary"><?= $mine ? 'Update my rating' : 'Submit rating' ?></button>
                </form>
                <?php if ($mine): ?>
                    <form method="post" action="/public/feedback.php" onsubmit="return window.confirm('Remove your rating?');">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete_review">
                        <button type="submit" class="text-button">Remove my rating</button>
                    </form>
                <?php endif; ?>
            <?php elseif (!$signedIn): ?>
                <p><a href="/auth/login.php">Sign in</a> or <a href="/auth/register.php">create an account</a> to rate TravelEase.</p>
            <?php else: ?>
                <p class="muted">Ratings come from travelers (customer accounts).</p>
            <?php endif; ?>
        </section>
        <section class="form-card fb-card" id="reviews" aria-labelledby="reviews-heading">
            <h2 id="reviews-heading">Recent reviews</h2>
            <?php if (!$reviews): ?>
                <p class="empty-state">No reviews yet.</p>
            <?php else: ?>
                <ul class="review-list">
                    <?php foreach ($reviews as $r): ?>
                        <li class="review<?= $r['hidden_at'] !== null ? ' is-hidden' : '' ?>">
                            <p class="review-head"><span class="review-avatar" aria-hidden="true"><?= $h(mb_strtoupper(mb_substr($r['display_name'], 0, 1))) ?></span><span class="review-who"><strong><?= $h($r['display_name']) ?></strong> <span class="muted"><?= $fmtDate($r['updated_at']) ?></span></span> <?= star_text((float) $r['rating']) ?>
                                <?= $r['hidden_at'] !== null ? '<span class="audit-denied">Hidden</span>' : '' ?></p>
                            <?php if ($r['comment'] !== null): ?><p class="review-body"><?= nl2br($h($r['comment'])) ?></p><?php endif; ?>
                            <?php if ($role === 'admin'): ?>
                                <form method="post" action="/public/feedback.php"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_review"><input type="hidden" name="review_id" value="<?= (int) $r['id'] ?>">
                                    <button type="submit" class="text-button"><?= $r['hidden_at'] !== null ? 'Show again' : 'Hide from public' ?></button></form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
            </div>
            <aside class="fb-side">
        <section class="form-card fb-card fb-updates" id="updates" aria-labelledby="updates-heading">
            <h2 id="updates-heading">News &amp; updates</h2>
            <?php if ($role === 'admin'): ?>
                <form method="post" action="/public/feedback.php" novalidate data-live-validate class="update-form">
                    <?= csrf_field() ?><input type="hidden" name="action" value="post_update">
                    <label for="update-title">Title</label>
                    <input id="update-title" name="title" required maxlength="<?= UPDATE_TITLE_MAX ?>" data-label="Title">
                    <label for="update-body">Message</label>
                    <textarea id="update-body" name="body" rows="3" required maxlength="<?= UPDATE_BODY_MAX ?>" data-label="Message"></textarea>
                    <button type="submit" class="btn-primary">Post update</button>
                </form>
            <?php endif; ?>
            <?php if (!$updates): ?>
                <p class="empty-state">No updates yet.</p>
            <?php else: ?>
                <ul class="update-list">
                    <?php foreach ($updates as $u): ?>
                        <li class="update">
                            <p class="update-date"><?= $fmtDate($u['created_at']) ?></p>
                            <h3><?= $h($u['title']) ?></h3>
                            <p><?= nl2br($h($u['body'])) ?></p>
                            <?php if ($role === 'admin'): ?>
                                <form method="post" action="/public/feedback.php" onsubmit="return window.confirm('Delete this update?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete_update"><input type="hidden" name="update_id" value="<?= (int) $u['id'] ?>"><button type="submit" class="text-button">Delete</button></form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
            </aside>
        </div>
    </main>
    <script src="/assets/js/form-validation.js" defer></script>
</body>
</html>
