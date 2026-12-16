<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_verification.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/funnel.php';
require_once __DIR__ . '/../includes/captcha.php';
require_once __DIR__ . '/../includes/pending_registration.php';

// Already logged in? No need to register again.
if (is_logged_in()) {
    header('Location: /includes/redirect_dashboard.php');
    exit;
}

$errors = [];
$name   = '';
$email  = '';

// After a successful sign-up the browser is redirected here (POST, then GET),
// so refreshing the "check your email" screen never re-submits the form.
$checkEmail = null;
if (isset($_GET['check_email']) && is_string($_SESSION['pending_verification_email'] ?? null)) {
    $checkEmail = $_SESSION['pending_verification_email'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        // Form fields must be plain strings; an array (field[]=x) is rejected
        // instead of reaching trim() or password hashing as a TypeError.
        foreach (['name', 'email', 'password', 'confirm_password'] as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                http_response_code(400);
                exit('Invalid form input. Reload the page and try again.');
            }
        }
        $name     = trim($_POST['name'] ?? '');
        $email    = normalize_email($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';

        if ($err = validate_name($name))            $errors[] = $err;
        if ($err = validate_email_format($email, true)) $errors[] = $err;
        if ($err = validate_password($password, $email, $name)) $errors[] = $err;
        if ($password !== $confirm)                  $errors[] = 'Passwords do not match.';
        if (!captcha_verify('register'))             $errors[] = CAPTCHA_ERROR;

        if (empty($errors)) {
            $pdo = get_db_connection();
            // Each attempt can send an email (Brevo quota), so cap attempts in the
            // database: 10 per IP address and 3 per email address per hour.
            $wait = max(
                rate_limit_reserve($pdo, rate_limit_ip_key('register_ip'), 10, 3600),
                rate_limit_reserve($pdo, rate_limit_key('register_email', $email), 3, 3600)
            );

            // Check whether an account with this email already exists.
            $stmt = $pdo->prepare('SELECT id, name, email, email_verified_at, password_hash IS NOT NULL AS has_password FROM users WHERE email = :email LIMIT 1');
            $stmt->execute(['email' => $email]);
            $existing = $stmt->fetch();
            $registered = false;

            if ($wait > 0) {
                $errors[] = 'Too many sign-up attempts. Please try again in about ' . max(1, (int) ceil($wait / 60)) . ' minutes.';
            } elseif ($existing && $existing['email_verified_at'] !== null) {
                // The address already has an account. The screen is the same
                // as for a new sign-up (so this form cannot reveal who has an
                // account), but the owner gets an email saying so, with how to
                // sign in. Something always arrives in the inbox.
                send_account_exists_notice((string) $existing['email'], (string) $existing['name'], (bool) $existing['has_password']);
                $registered = true;
            } elseif ($existing) {
                // An older account that was never verified: send a fresh link.
                request_email_verification_resend($pdo, $existing);
                $registered = true;
            } else {
                // New address: wait in pending_registrations until the link is
                // opened; no users row exists before that.
                try {
                    $isNew = pending_registration_find($pdo, $email) === null;
                    $result = pending_registration_save($pdo, $name, $email, password_hash($password, PASSWORD_DEFAULT));
                    if ($result === 'failed') {
                        error_log('TravelEase: verification email not sent after registration.');
                    }
                    if ($isNew) {
                        record_funnel_event($pdo, 'signup');
                    }
                    $registered = true;
                } catch (PDOException $e) {
                    error_log('TravelEase registration failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
                    $errors[] = 'Something went wrong while creating your account. Please try again.';
                }
            }

            if ($registered) {
                $_SESSION['pending_verification_email'] = $email;
                header('Location: /auth/register.php?check_email=1', true, 303);
                exit;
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
    <title>Create Account — TravelEase</title>
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml"><link rel="stylesheet" href="/assets/css/auth.css"><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body class="auth-page">
    <div class="auth-shell"><aside class="auth-panel"><a class="auth-panel-brand" href="/public/index.php"><img src="/assets/images/travelease-logo-mark-light.svg" alt="" width="40" height="40"><span class="app-wordmark">Travel<span>Ease</span></span></a><div class="auth-panel-copy"><p class="auth-panel-kicker">Plan · organize · go</p><p class="auth-panel-title">Every route, date and plan in one calm place.</p></div><svg class="auth-panel-route" viewBox="0 0 600 260" aria-hidden="true" focusable="false"><path d="M20 230C300 230 300 60 560 60" fill="none" stroke="#f6f2e8" stroke-opacity=".9" stroke-width="10" stroke-linecap="round"/><path d="M20 250H580" fill="none" stroke="#f6f2e8" stroke-opacity=".18" stroke-width="3" stroke-linecap="round" stroke-dasharray="1 14"/><circle cx="20" cy="230" r="13" fill="#f6f2e8"/><path d="M560 92c-12-16-24-27-24-44a24 24 0 1 1 48 0c0 17-12 28-24 44Z" fill="#bd4d28"/><circle cx="560" cy="48" r="9" fill="#f6f2e8"/></svg></aside>
    <main class="auth-container" id="main-content">
        <?php if ($checkEmail !== null): ?>
            <h1>Check your email</h1>
            <p>We sent an email to <strong><?= htmlspecialchars($checkEmail, ENT_QUOTES, 'UTF-8') ?></strong>.</p>
            <ul class="auth-steps">
                <li><strong>New to TravelEase?</strong> It has a verification link. Your account is created when you open it. The link works once and expires in 24 hours.</li>
                <li><strong>Already have an account with this email?</strong> It tells you so, with how to sign in or reset your password. No second account is made.</li>
            </ul>
            <p class="auth-hint">Can't find it? Check your spam or promotions folder.</p>

            <form method="post" action="/auth/resend_verification.php" data-submit-once class="auth-resend-form">
                <?= csrf_field() ?>
                <input type="hidden" name="email" value="<?= htmlspecialchars($checkEmail, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="auth-secondary-button">Resend verification email</button>
            </form>

            <p class="auth-alt-action"><a href="/auth/login.php">Go to sign in</a></p>
            <p class="auth-alt-action">Wrong email? <a href="/auth/register.php">Create the account again</a></p>
        <?php else: ?>
        <h1>Create your TravelEase account</h1>

        <?php if (!empty($errors)): ?>
            <ul class="form-errors" role="alert">
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <form method="post" action="/auth/register.php" novalidate data-live-validate data-sequential>
            <?= csrf_field() ?>

            <label for="name">Full name</label>
            <input type="text" id="name" name="name" required minlength="<?= NAME_MIN_LENGTH ?>" maxlength="<?= NAME_MAX_LENGTH ?>"
                   data-rule="name" data-label="Full name" autocomplete="name"
                   data-hint="<?= NAME_MIN_LENGTH ?>–<?= NAME_MAX_LENGTH ?> characters. Letters, spaces, periods, apostrophes and hyphens."
                   value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">

            <label for="email">Email</label>
            <input type="email" id="email" name="email" required maxlength="254" autocomplete="email" data-email-typo data-min-local="3"
                   data-label="Email" data-hint="We'll send a verification link here."
                   value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>">

            <label for="password">Password</label>
            <input type="password" id="password" name="password" required minlength="<?= PASSWORD_MIN_LENGTH ?>" data-strength data-name-source="name" data-email-source="email"
                   data-rule="password" data-label="Password" data-differs="email" autocomplete="new-password"
                   data-hint="<?= PASSWORD_MIN_LENGTH ?>–<?= PASSWORD_MAX_BYTES ?> characters, with at least one letter and one number.">

            <label for="confirm_password">Confirm password</label>
            <input type="password" id="confirm_password" name="confirm_password" required data-no-paste
                   data-match="password" data-label="Confirm password" autocomplete="new-password">

            <?= captcha_field('register') ?>

            <p class="auth-agreement" data-show-when-valid hidden>
                By creating an account, you agree to the TravelEase
                <a href="/public/information.php#terms" target="_blank" rel="noopener">Terms of Service</a>
                and acknowledge our <a href="/public/information.php#privacy" target="_blank" rel="noopener">Privacy Policy</a>
                and <a href="/public/information.php#ai" target="_blank" rel="noopener">AI disclaimer</a>.
            </p>

            <button type="submit">Create account</button>
        </form>

        <p class="auth-alt-action">
            Already have an account? <a href="/auth/login.php">Sign in</a>
        </p>
        <?php endif; ?>
    </main></div>
    <script src="/assets/js/form-validation.js" defer></script>
</body>
</html>
