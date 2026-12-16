<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/account_security.php';
require_once __DIR__ . '/../includes/audit_log.php';

// Opening the link only shows the form; the token is used when the form is
// sent, so mail scanners that open links cannot use it up.
$token = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['token'] ?? '') : ($_GET['token'] ?? '');
$token = is_string($token) ? $token : '';
$errors = [];
$pdo = get_db_connection();
$account = find_password_reset($pdo, $token);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $account) {
    foreach (['password', 'confirm_password'] as $field) {
        if (isset($_POST[$field]) && !is_string($_POST[$field])) {
            http_response_code(400);
            exit('Invalid form input. Reload the page and try again.');
        }
    }
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        if ($err = validate_password($password, (string) $account['email'], (string) $account['name'])) $errors[] = $err;
        if ($password !== $confirm)              $errors[] = 'Passwords do not match.';
        if (!$errors) {
            try {
                if (complete_password_reset($pdo, $token, $password)) {
                    audit_log($pdo, 'password_reset', [
                        'actor_id' => (int) $account['id'], 'actor_role' => null,
                        'target_type' => 'user', 'target_id' => (int) $account['id'],
                    ]);
                    // Any session this browser had belongs to the old password.
                    $_SESSION = [];
                    session_regenerate_id(true);
                    header('Location: /auth/login.php?password_reset=1', true, 303);
                    exit;
                }
                $account = null;   // used or expired while the form was open
            } catch (PDOException $e) {
                error_log('TravelEase: password reset failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
                $errors[] = 'We could not update your password right now. Please try again.';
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
    <title>Choose a New Password — TravelEase</title>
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
        <?php if (!$account): ?>
            <h1>This link doesn't work</h1>
            <p class="notice notice-warning" role="status">This password reset link is invalid, was already used, or has expired. Links last <?= PASSWORD_RESET_TTL_MINUTES ?> minutes and work once.</p>
            <p class="auth-alt-action"><a href="/auth/forgot_password.php">Send a new reset link</a></p>
            <p class="auth-alt-action"><a href="/auth/login.php">Back to sign in</a></p>
        <?php else: ?>
            <h1>Choose a new password</h1>
            <p class="auth-hint">For <strong><?= htmlspecialchars($account['email'], ENT_QUOTES, 'UTF-8') ?></strong>. You'll be signed out everywhere else.</p>
            <?php if ($errors): ?>
                <ul class="form-errors" role="alert"><?php foreach ($errors as $error): ?><li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <form method="post" action="/auth/reset_password.php" novalidate data-live-validate data-sequential>
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                <input type="text" name="username" value="<?= htmlspecialchars($account['email'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" hidden>
                <label for="password">New password</label>
                <input type="password" id="password" name="password" required minlength="<?= PASSWORD_MIN_LENGTH ?>" data-strength data-name-value="<?= htmlspecialchars((string) $account['name'], ENT_QUOTES, 'UTF-8') ?>" data-email-value="<?= htmlspecialchars((string) $account['email'], ENT_QUOTES, 'UTF-8') ?>"
                       data-rule="password" data-label="New password" autocomplete="new-password"
                       data-differs-value="<?= htmlspecialchars($account['email'], ENT_QUOTES, 'UTF-8') ?>"
                       data-hint="<?= PASSWORD_MIN_LENGTH ?>–<?= PASSWORD_MAX_BYTES ?> characters, with at least one letter and one number.">
                <label for="confirm_password">Confirm new password</label>
                <input type="password" id="confirm_password" name="confirm_password" required data-no-paste
                       data-match="password" data-label="Confirm new password" autocomplete="new-password">
                <button type="submit">Update password</button>
            </form>
        <?php endif; ?>
    </main></div>
    <script src="/assets/js/form-validation.js" defer></script>
</body>
</html>
