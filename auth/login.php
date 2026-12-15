<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/signin_history.php';
require_once __DIR__ . '/../includes/captcha.php';
require_once __DIR__ . '/../includes/pending_registration.php';


if (is_logged_in()) {
    header('Location: /includes/redirect_dashboard.php');
    exit;
}

$errors = [];
$email  = '';
$notice = null;
$needsVerification = false;   // shows the resend button only for this error
if (($_SESSION['auth_notice'] ?? null) === 'idle_timeout') {
    unset($_SESSION['auth_notice']);
    $idleMinutes = SESSION_IDLE_SECONDS >= 120 ? intdiv(SESSION_IDLE_SECONDS, 60) . ' minutes' : SESSION_IDLE_SECONDS . ' seconds';
    $notice = 'You were signed out after ' . $idleMinutes . ' of inactivity. Please sign in again.';
}
$success = null;
if (($_GET['signed_out'] ?? null) === 'password') {
    $notice = 'Your password was changed, so you were signed out. Sign in with your new password.';
} elseif (isset($_GET['password_reset'])) {
    $success = 'Your password was updated. Sign in with your new password.';
} elseif (isset($_GET['email_changed'])) {
    $success = 'Your email was changed. Sign in with your new email address.';
}

// Failed sign-ins are limited in the database (survives new sessions and
// dropped cookies): 10 per email address and 50 per IP address in 15 minutes.
// The IP limit is looser because many people can share one address.
// Each attempt reserves a slot atomically BEFORE the password check, so
// parallel requests cannot all pass the last free slot; the slot is given
// back when the attempt is refused or turns out not to be a failure.
const LOGIN_WINDOW_SECONDS = 900;
const LOGIN_MAX_FAILURES_PER_EMAIL = 10;
const LOGIN_MAX_FAILURES_PER_IP = 50;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        // Form fields must be plain strings; an array (field[]=x) is rejected
        // instead of reaching trim()/password_verify() as a TypeError.
        foreach (['email', 'password'] as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                http_response_code(400);
                exit('Invalid form input. Reload the page and try again.');
            }
        }
        $email    = normalize_email($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $pdo = get_db_connection();
        $emailKey = rate_limit_key('login_email', $email);
        $ipKey = rate_limit_ip_key('login_ip');   // null: per-IP limit skipped

        $emailWindow = $ipWindow = null;   // the windows the reservations were counted in
        $refundSlots = function () use ($pdo, $emailKey, $ipKey, &$emailWindow, &$ipWindow): void {
            rate_limit_refund($pdo, $emailKey, $emailWindow);
            rate_limit_refund($pdo, $ipKey, $ipWindow);
        };

        if ($email === '' || $password === '') {
            $errors[] = 'Please enter both email and password.';
        } elseif (max(rate_limit_reserve($pdo, $emailKey, LOGIN_MAX_FAILURES_PER_EMAIL, LOGIN_WINDOW_SECONDS, $emailWindow),
                      rate_limit_reserve($pdo, $ipKey, LOGIN_MAX_FAILURES_PER_IP, LOGIN_WINDOW_SECONDS, $ipWindow)) > 0) {
            $refundSlots();   // a refused attempt is not counted as a failure
            $errors[] = 'Too many sign-in attempts. Please wait a few minutes and try again.';
        } else {

            $stmt = $pdo->prepare(
                'SELECT id, name, email, password_hash, email_verified_at, role FROM users WHERE email = :email LIMIT 1'
            );
            $stmt->execute(['email' => $email]);
            $user = $stmt->fetch();

            // Generic error message regardless of which part failed,
            // so we don't reveal whether the email exists.
            // password_hash can be NULL for a future Google-only account
            // (no password set) — treat that the same as a failed login
            // here rather than passing null into password_verify().
            $pending = !$user ? pending_registration_find($pdo, $email) : null;
            // Every password sign-in needs the security check (Google sign-in
            // is verified by Google instead).
            if (!captcha_verify('login')) {
                $refundSlots();   // not a password guess
                $errors[] = CAPTCHA_ERROR;
            } elseif ($pending && password_verify($password, (string) $pending['password_hash'])) {
                // Signed up but never opened the email link: no account yet.
                $refundSlots();
                $needsVerification = true;
                $_SESSION['pending_verification_email'] = $email;
                $errors[] = 'Please verify your email address before signing in. Your account is created when you open the link we emailed you. You can send a new one below.';
            } elseif (!$user || $user['password_hash'] === null) {
                // Do the same hashing work as a real password check, so the
                // response time does not reveal whether the email has an account.
                password_hash($password, PASSWORD_DEFAULT);
                if ($user) {
                    record_login_event($pdo, (int) $user['id'], 'password', 'wrong_password');   // Google-only account
                }
                // The reserved slots stay counted: this is a failure.
                $errors[] = 'Incorrect email or password.';
            } elseif (!password_verify($password, $user['password_hash'])) {
                record_login_event($pdo, (int) $user['id'], 'password', 'wrong_password');
                // The reserved slots stay counted: this is a failure.
                $errors[] = 'Incorrect email or password.';
            } elseif ($user['email_verified_at'] === null) {
                $refundSlots();   // correct password: not a failure
                record_login_event($pdo, (int) $user['id'], 'password', 'unverified');
                $needsVerification = true;
                $_SESSION['pending_verification_email'] = $email;
                $errors[] = 'Please verify your email address before signing in. Open the link we emailed you, or send a new one below.';
            } else {
                $refundSlots();   // successful sign-in: not a failure
                record_login_event($pdo, (int) $user['id'], 'password', 'success');
                record_last_login($pdo, (int) $user['id']);
                session_regenerate_id(true);
                unset($_SESSION['csrf_token']);   // a new form token for the signed-in session
               $_SESSION['user_id']    = (int) $user['id'];
               $_SESSION['user_role']  = $user['role'];
               $_SESSION['user_name']  = $user['name'];
               $_SESSION['user_email'] = $user['email'];
               $_SESSION['authenticated_at'] = time(); // FR-34: recent sign-in check for account deletion
               $_SESSION['last_activity'] = time();
               $_SESSION['credential_fp'] = credential_fingerprint($user['password_hash']);

                // Go straight to the role's dashboard (role was just read
                // from the database above); that page re-checks access.
                header('Location: ' . dashboard_path_for_role($user['role']));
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
    <title>Sign In — TravelEase</title>
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml"><link rel="stylesheet" href="/assets/css/auth.css"><link rel="stylesheet" href="/assets/css/app.css"><link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body class="auth-page">
    <div class="auth-shell"><aside class="auth-panel"><a class="auth-panel-brand" href="/public/index.php"><img src="/assets/images/travelease-logo-mark-light.svg" alt="" width="40" height="40"><span class="app-wordmark">Travel<span>Ease</span></span></a><div class="auth-panel-copy"><p class="auth-panel-kicker">Plan · organize · go</p><p class="auth-panel-title">Every route, date and plan in one calm place.</p></div><svg class="auth-panel-route" viewBox="0 0 600 260" aria-hidden="true" focusable="false"><path d="M20 230C300 230 300 60 560 60" fill="none" stroke="#f6f2e8" stroke-opacity=".9" stroke-width="10" stroke-linecap="round"/><path d="M20 250H580" fill="none" stroke="#f6f2e8" stroke-opacity=".18" stroke-width="3" stroke-linecap="round" stroke-dasharray="1 14"/><circle cx="20" cy="230" r="13" fill="#f6f2e8"/><path d="M560 92c-12-16-24-27-24-44a24 24 0 1 1 48 0c0 17-12 28-24 44Z" fill="#bd4d28"/><circle cx="560" cy="48" r="9" fill="#f6f2e8"/></svg></aside>
    <main class="auth-container" id="main-content">
        <?php if (isset($_GET['account_deleted'])): ?>
            <p class="success-message" role="status">Your account was deleted.</p>
        <?php endif; ?>
        <?php if ($success): ?>
            <p class="success-message" role="status"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($notice): ?>
            <p class="notice notice-warning" role="status"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <h1>Sign in to TravelEase</h1>

        <?php if (!empty($errors)): ?>
            <ul class="form-errors" role="alert">
                <?php foreach ($errors as $error): ?>
                    <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($needsVerification): ?>
            <form method="post" action="/auth/resend_verification.php" data-submit-once class="auth-resend-form auth-resend-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="auth-secondary-button">Resend verification email</button>
            </form>
        <?php endif; ?>

        <form method="post" action="/auth/login.php" novalidate data-live-validate>
            <?= csrf_field() ?>

            <label for="email">Email</label>
            <input type="email" id="email" name="email" required maxlength="254" autocomplete="email" data-label="Email"
                   value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>">

            <label for="password">Password</label>
            <input type="password" id="password" name="password" required autocomplete="current-password" data-label="Password">
            <p class="auth-forgot"><a href="/auth/forgot_password.php">Forgot password?</a></p>
            <?= captcha_field('login') ?>

            <button type="submit">Sign in</button>
        </form>

        <?php if ((getenv('GOOGLE_CLIENT_ID') ?: '') !== ''): ?>
        <div class="google-signin" id="google-signin">
            <div class="auth-divider"><span>or</span></div>
            <div id="google-signin-error" class="form-errors" role="alert" style="display:none;"></div>
            <!-- Google's official button renders here via Identity Services. -->
            <div id="google-signin-button" class="google-signin-slot" aria-busy="true"></div>
            <p class="google-signin-note">We only receive your name, email address and Google account ID.</p>
        </div>
        <?php endif; ?>

        <p class="auth-alt-action">
            Don't have an account? <a href="/auth/register.php">Create account</a>
        </p>
    </main></div>

    <script src="/assets/js/form-validation.js" defer></script>
    <script src="https://accounts.google.com/gsi/client" async defer></script>
    <script>
        window.onload = function () {
            // Ad blockers or a bad connection can stop Google's script loading;
            // password sign-in must keep working without it, so the Google
            // area is removed instead of leaving an empty gap.
            var area = document.getElementById('google-signin');
            var slot = document.getElementById('google-signin-button');
            if (!area || !slot) return;
            if (!window.google || !google.accounts || !google.accounts.id) { area.remove(); return; }
            google.accounts.id.initialize({
                client_id: <?= json_encode(getenv('GOOGLE_CLIENT_ID') ?: '', JSON_UNESCAPED_SLASHES) ?>,
                callback: handleGoogleCredential
            });
            var render = function () {
                slot.innerHTML = '';
                var dark = document.documentElement.getAttribute('data-theme') === 'dark';
                google.accounts.id.renderButton(slot, {
                    type: 'standard', theme: dark ? 'filled_black' : 'outline', size: 'large', shape: 'rectangular',
                    text: 'continue_with', logo_alignment: 'center',
                    width: Math.min(400, Math.max(200, Math.round(slot.getBoundingClientRect().width)))
                });
                slot.removeAttribute('aria-busy');
            };
            render();
            document.addEventListener('travelease:theme', render);
        };

        function handleGoogleCredential(response) {
            const errorBox = document.getElementById('google-signin-error');
            errorBox.style.display = 'none';

            const formData = new URLSearchParams();
            formData.set('credential', response.credential);
            formData.set('csrf_token', <?= json_encode(csrf_token()) ?>);

            fetch('/auth/google_login.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
                .then(async (res) => {
                    const data = await res.json();
                    if (!res.ok) {
                        throw new Error(data.error || 'Google sign-in failed.');
                    }
                    window.location.href = data.redirect;
                })
                .catch((err) => {
                    errorBox.textContent = err.message;
                    errorBox.style.display = 'block';
                });
        }
    </script>
</body>
</html>
