<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/account_security.php';
require_once __DIR__ . '/../includes/audit_log.php';

// Opening the link shows a Confirm button; the change happens on POST, so
// mail scanners that open links cannot apply it.
$token = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['token'] ?? '') : ($_GET['token'] ?? '');
$token = is_string($token) ? $token : '';
$pdo = get_db_connection();
$status = null;
$error = null;
$newEmail = find_email_change($pdo, $token);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please press Confirm again.';
    } else {
        try {
            $result = confirm_email_change($pdo, $token);
            $status = $result['status'];
            if ($status === 'invalid') {
                $newEmail = null;
            }
            if ($status === 'changed') {
                $newEmail = $result['new_email'];
                audit_log($pdo, 'email_changed', [
                    'actor_id' => (int) $result['user_id'], 'target_type' => 'user', 'target_id' => (int) $result['user_id'],
                ]);
                if ((int) current_user_id() === $result['user_id']) {
                    $_SESSION['user_email'] = $result['new_email'];
                }
            }
        } catch (PDOException $e) {
            error_log('TravelEase: email change failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
            $error = 'We could not change your email right now. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirm New Email — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/auth.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body class="auth-page">
    <div class="auth-shell"><?php require __DIR__ . '/../includes/partials/auth_panel.php'; ?>
    <main class="auth-container" id="main-content">
        <?php if ($status === 'changed'): ?>
            <h1>Email changed</h1>
            <p class="success-message" role="status">Your TravelEase account now uses <strong><?= htmlspecialchars($newEmail, ENT_QUOTES, 'UTF-8') ?></strong>. Use it the next time you sign in.</p>
            <p class="auth-alt-action"><a href="<?= is_logged_in() ? '/profile.php' : '/auth/login.php?email_changed=1' ?>"><?= is_logged_in() ? 'Back to your profile' : 'Sign in' ?></a></p>
        <?php elseif ($status === 'taken'): ?>
            <h1>That email is taken</h1>
            <p class="notice notice-warning" role="status">Another TravelEase account started using this address, so your email was not changed. You can choose a different one on your profile.</p>
            <p class="auth-alt-action"><a href="/profile.php#email">Go to your profile</a></p>
        <?php elseif ($newEmail === null): ?>
            <h1>This link doesn't work</h1>
            <p class="notice notice-warning" role="status">This confirmation link is invalid, was already used, or has expired. Links last <?= EMAIL_CHANGE_TTL_HOURS ?> hours and work once. Your email was not changed.</p>
            <p class="auth-alt-action"><a href="/profile.php#email">Request a new link from your profile</a></p>
        <?php else: ?>
            <h1>Confirm your new email</h1>
            <?php if ($error): ?><p class="form-errors" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <p>Change your TravelEase email to <strong><?= htmlspecialchars($newEmail, ENT_QUOTES, 'UTF-8') ?></strong>?</p>
            <form method="post" action="/auth/confirm_email_change.php">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit">Confirm new email</button>
            </form>
            <p class="auth-alt-action"><a href="/public/index.php">Cancel</a></p>
        <?php endif; ?>
    </main></div>
    <script src="/assets/js/form-validation.js" defer></script>
</body>
</html>
