<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/account_security.php';
require_once __DIR__ . '/../includes/captcha.php';

$errors = [];
$message = null;
$email = is_string($_GET['email'] ?? null) ? normalize_email($_GET['email']) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif (isset($_POST['email']) && !is_string($_POST['email'])) {
        http_response_code(400);
        exit('Invalid form input. Reload the page and try again.');
    } else {
        $email = normalize_email($_POST['email'] ?? '');
        if ($err = validate_email_format($email)) {
            $errors[] = $err;
        } elseif (!captcha_verify('forgot')) {
            $errors[] = CAPTCHA_ERROR;
        } else {
            request_password_reset(get_db_connection(), $email);
            // The same message for every outcome, so this page never reveals
            // whether an account exists.
            $message = 'If an account uses ' . $email . ', we sent it a link to reset the password. The link expires in '
                . PASSWORD_RESET_TTL_MINUTES . ' minutes. Check your spam or promotions folder too.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password — TravelEase</title>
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
        <h1>Forgot your password?</h1>
        <?php if ($message): ?>
            <p class="success-message" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
            <p class="auth-hint">Didn't get it? Wait a minute, then send it again.</p>
        <?php else: ?>
            <p class="auth-hint">Enter the email you use for TravelEase and we'll send you a link to choose a new password.</p>
        <?php endif; ?>
        <?php if ($errors): ?>
            <ul class="form-errors" role="alert"><?php foreach ($errors as $error): ?><li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?></ul>
        <?php endif; ?>
        <form method="post" action="/auth/forgot_password.php" novalidate data-live-validate>
            <?= csrf_field() ?>
            <label for="email">Email</label>
            <input type="email" id="email" name="email" required maxlength="254" autocomplete="email" data-label="Email" data-email-typo
                   value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>">
            <?= captcha_field('forgot') ?>
            <button type="submit"><?= $message ? 'Send the link again' : 'Send reset link' ?></button>
        </form>
        <p class="auth-alt-action"><a href="/auth/login.php">Back to sign in</a></p>
    </main></div>
    <script src="/assets/js/form-validation.js" defer></script>
</body>
</html>
