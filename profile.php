<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/profile_validation.php';
require_once __DIR__ . '/includes/account_privacy.php';
require_once __DIR__ . '/includes/account_security.php';
require_once __DIR__ . '/includes/profile_picture.php';
require_once __DIR__ . '/includes/signin_history.php';
require_once __DIR__ . '/includes/site_feedback.php';

// Any logged-in role can manage their own profile -- not role-specific.
require_login();

$pdo = get_db_connection();
$userId = current_user_id();

$stmt = $pdo->prepare('SELECT name, email, profile_picture, google_subject, password_hash IS NOT NULL AS has_password, notify_in_app, notify_email FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $userId]);
$user = $stmt->fetch();

if (!$user) {
    // Session points at a user that no longer exists -- treat as logged out.
    header('Location: /auth/login.php');
    exit;
}

$errors = [];
$success = false;
$notificationNotice = $_SESSION['notification_notice'] ?? null;
$notificationError = $_SESSION['notification_error'] ?? null;
unset($_SESSION['notification_notice'], $_SESSION['notification_error']);
$security = [];
foreach (['password_notice', 'password_error', 'email_notice', 'email_error'] as $key) {
    $security[$key] = $_SESSION[$key] ?? null;
    unset($_SESSION[$key]);
}
$pendingEmail = pending_email_change($pdo, (int) $userId);
try {
    $signins = list_login_events($pdo, (int) $userId, 20);
} catch (PDOException $e) {
    $signins = null;   // migration 033 not applied yet
}
$signinPlaces = $signins ? ip_locations($pdo, array_column($signins, 'ip_address')) : [];
$name = $user['name'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        // Form fields must be plain strings; an array (field[]=x) is rejected
        // instead of reaching trim() as a TypeError.
        foreach (['name'] as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                http_response_code(400);
                exit('Invalid form input. Reload the page and try again.');
            }
        }
        $name = trim($_POST['name'] ?? '');

        // The saved name is kept as it is (it may come from Google); a new
        // name follows the sign-up rules: 2-60 letters, spaces, . ' -
        require_once __DIR__ . '/includes/validation.php';
        if ($err = ($name === $user['name'] ? validate_display_name($name) : validate_name($name))) {
            $errors[] = $err;
        }

        $newPicturePath = null;
        $hasFileUpload = isset($_FILES['profile_picture']) && $_FILES['profile_picture']['error'] !== UPLOAD_ERR_NO_FILE;

        if ($hasFileUpload) {
            try {
                $extension = validate_profile_picture_upload($_FILES['profile_picture']);
                // Private storage when configured, so the picture survives redeploys.
                $newPicturePath = save_profile_picture((int) $userId, $_FILES['profile_picture']['tmp_name'], $extension);

            } catch (UploadException $e) {
                $errors[] = $e->getMessage();
            } catch (RuntimeException $e) {
                error_log('TravelEase: profile picture could not be stored.');
                $errors[] = 'Could not save the uploaded image. Please try again.';
            }
        }

        if (empty($errors)) {
            try {
                if ($newPicturePath !== null) {
                    $stmt = $pdo->prepare(
                        'UPDATE users SET name = :name, profile_picture = :picture WHERE id = :id'
                    );
                    $stmt->execute(['name' => $name, 'picture' => $newPicturePath, 'id' => $userId]);

                    // Clean up the old picture now that the DB points at the new one.
                    remove_profile_picture($user['profile_picture']);

                    $user['profile_picture'] = $newPicturePath;
                } else {
                    $stmt = $pdo->prepare('UPDATE users SET name = :name WHERE id = :id');
                    $stmt->execute(['name' => $name, 'id' => $userId]);
                }

                // Keep the session's cached display name in sync immediately.
                $_SESSION['user_name'] = $name;
                $user['name'] = $name;
                $success = true;

            } catch (PDOException $e) {
                if ($newPicturePath !== null) {
                    remove_profile_picture($newPicturePath);   // not saved, so not kept
                }
                error_log('TravelEase: profile update failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
                $errors[] = 'Something went wrong while saving your profile. Please try again.';
            }
        }
    }
}

$dashboardByRole = [
    'customer' => '/customer/dashboard.php',
    'staff'    => '/staff/dashboard.php',
    'admin'    => '/admin/dashboard.php',
];
$backLink = $dashboardByRole[current_user_role()] ?? '/public/index.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile Settings — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/trips.css">
    <link rel="stylesheet" href="/assets/css/auth.css">
    <link rel="stylesheet" href="/assets/css/profile.css">
    <link rel="stylesheet" href="/assets/css/notifications.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = 'profile'; require __DIR__ . '/includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <div class="page-head">
            <p class="eyebrow">Your account</p>
            <h1 class="page-title">Profile settings</h1>
            <p class="page-head-links"><a href="#email">Email</a> <a href="#password">Password</a> <a href="#signin-activity">Sign-in activity</a> <a href="#notification-preferences">Notification preferences</a> <a href="/public/information.php">Terms &amp; privacy</a></p>
        </div>

        <div class="form-card">
            <?php if ($success): ?>
                <p class="success-message">Profile updated.</p>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <ul class="form-errors" role="alert">
                    <?php foreach ($errors as $error): ?>
                        <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <div class="profile-picture-current avatar-editor" data-avatar-editor>
                <div class="avatar-frame">
                    <?php $pictureSrc = profile_picture_src($user['profile_picture']); ?>
                    <?php if ($pictureSrc !== null): ?>
                        <img src="<?= htmlspecialchars($pictureSrc, ENT_QUOTES, 'UTF-8') ?>" alt="Your profile picture" class="profile-picture-img">
                    <?php else: ?>
                        <div class="profile-picture-placeholder">
                            <?= htmlspecialchars(mb_substr($user['name'], 0, 1), ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    <?php endif; ?>
                    <button type="button" class="avatar-edit" data-avatar-pick title="Change profile picture">
                        <svg viewBox="0 0 24 24" width="17" height="17" aria-hidden="true" focusable="false"><path fill="currentColor" d="M3 17.25V21h3.75L17.8 9.94l-3.75-3.75L3 17.25Zm17.7-10.2a1 1 0 0 0 0-1.42l-2.33-2.33a1 1 0 0 0-1.42 0l-1.83 1.83 3.75 3.75 1.83-1.83Z"/></svg>
                        <span class="sr-only">Change profile picture</span>
                    </button>
                </div>
                <p class="avatar-caption">JPG, PNG or WEBP. Use the pencil to choose a photo and crop it.</p>
                <p class="avatar-message field-error" role="alert" hidden></p>
                <input type="file" id="avatar-picker" accept="image/jpeg,image/png,image/webp" class="visually-hidden" tabindex="-1" aria-hidden="true">
            </div>

            <form method="post" action="/profile.php" enctype="multipart/form-data" novalidate data-live-validate>
                <?= csrf_field() ?>

                <label for="name">Name</label>
                <input type="text" id="name" name="name" required maxlength="<?= NAME_MAX_LENGTH ?>" minlength="<?= NAME_MIN_LENGTH ?>" data-rule="name" data-label="Full name"
                       data-original="<?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?>"
                       value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">

                <label>Email</label>
                <p class="profile-email"><?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?></p>

                <div class="avatar-fallback">
                    <label for="profile_picture">Profile picture</label>
                    <input type="file" id="profile_picture" name="profile_picture" accept="image/jpeg,image/png,image/webp" data-max-bytes="2097152" data-label="Profile picture" data-type-message="Choose a JPG, PNG or WEBP image.">
                    <p class="field-hint">JPG, PNG, or WEBP. Max 2MB.</p>
                </div>

                <button type="submit">Save changes</button>
            </form>
            <dialog class="avatar-dialog" id="avatar-crop" aria-labelledby="avatar-crop-title">
                <h2 id="avatar-crop-title">Crop your picture</h2>
                <p class="field-hint">Drag to move it. Zoom with the slider or your mouse wheel. The circle is what others see.</p>
                <div class="avatar-crop-stage"><canvas width="320" height="320" tabindex="0" aria-label="Picture to crop. Use the arrow keys to move it and plus or minus to zoom."></canvas></div>
                <label for="avatar-zoom" class="avatar-zoom-label"><span aria-hidden="true">−</span><span class="sr-only">Zoom</span>
                    <input type="range" id="avatar-zoom" min="1" max="4" step="0.01" value="1"><span aria-hidden="true">+</span></label>
                <div class="avatar-dialog-actions">
                    <button type="button" class="btn-secondary" data-crop-cancel>Cancel</button>
                    <button type="button" class="btn-primary" data-crop-save>Save picture</button>
                </div>
            </dialog>
        </div>
        <section class="form-card" id="email" aria-labelledby="email-heading">
            <h2 id="email-heading">Email address</h2>
            <?php if ($security['email_notice']): ?><p class="success-message" role="status"><?= htmlspecialchars($security['email_notice'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($security['email_error']): ?><p class="form-errors" role="alert"><?= htmlspecialchars($security['email_error'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <p>You sign in with <strong><?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?></strong>.</p>
            <?php if ($pendingEmail !== null && !$security['email_notice']): ?>
                <p class="field-hint">Waiting for you to confirm <strong><?= htmlspecialchars($pendingEmail, ENT_QUOTES, 'UTF-8') ?></strong> from the link we emailed there.</p>
            <?php endif; ?>
            <form method="post" action="/account/email.php" novalidate data-live-validate data-sequential>
                <?= csrf_field() ?>
                <label for="new_email">New email</label>
                <input type="email" id="new_email" name="new_email" required maxlength="254" autocomplete="email" data-email-typo data-min-local="3" data-label="New email"
                       data-hint="We'll send a confirmation link to this address. Your email changes only after you open it.">
                <?php if ((int) $user['has_password'] === 1): ?>
                    <label for="email_current_password">Current password</label>
                    <input type="password" id="email_current_password" name="current_password" required autocomplete="current-password" data-label="Current password">
                <?php else: ?>
                    <p class="field-hint">You sign in with Google, so we'll ask for a recent sign-in (within 10 minutes) instead of a password.</p>
                <?php endif; ?>
                <button type="submit">Send confirmation link</button>
            </form>
        </section>
        <section class="form-card" id="password" aria-labelledby="password-heading">
            <h2 id="password-heading">Password</h2>
            <?php if ($security['password_notice']): ?><p class="success-message" role="status"><?= htmlspecialchars($security['password_notice'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($security['password_error']): ?><p class="form-errors" role="alert"><?= htmlspecialchars($security['password_error'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ((int) $user['has_password'] === 1): ?>
                <form method="post" action="/account/password.php" novalidate data-live-validate data-sequential>
                    <?= csrf_field() ?>
                    <input type="text" name="username" value="<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" hidden>
                    <label for="current_password">Current password</label>
                    <input type="password" id="current_password" name="current_password" required autocomplete="current-password" data-label="Current password">
                    <label for="new_password">New password</label>
                    <input type="password" id="new_password" name="new_password" required minlength="<?= PASSWORD_MIN_LENGTH ?>" data-strength data-name-value="<?= htmlspecialchars((string) $user['name'], ENT_QUOTES, 'UTF-8') ?>" data-email-value="<?= htmlspecialchars((string) $user['email'], ENT_QUOTES, 'UTF-8') ?>"
                           data-rule="password" data-label="New password" autocomplete="new-password"
                           data-differs-value="<?= htmlspecialchars((string) $user['email'], ENT_QUOTES, 'UTF-8') ?>"
                           data-hint="<?= PASSWORD_MIN_LENGTH ?>–<?= PASSWORD_MAX_BYTES ?> characters, with at least one letter and one number.">
                    <label for="confirm_password">Confirm new password</label>
                    <input type="password" id="confirm_password" name="confirm_password" required data-no-paste
                           data-match="new_password" data-label="Confirm new password" autocomplete="new-password">
                    <p class="field-hint">Changing your password signs you out on other devices.</p>
                    <button type="submit">Change password</button>
                </form>
                <p class="field-hint">Forgot your current password? <a href="/auth/forgot_password.php?email=<?= rawurlencode($user['email']) ?>">Reset it by email</a>.</p>
            <?php else: ?>
                <p>You sign in with Google and have no TravelEase password.</p>
                <p class="field-hint">To add one, <a href="/auth/forgot_password.php?email=<?= rawurlencode($user['email']) ?>">get a password link by email</a>. You can then sign in either way.</p>
            <?php endif; ?>
        </section>
        <?php if (current_user_role() === 'customer'): ?>
        <?php $badges = traveler_badges($pdo, (int) current_user_id()); $earned = count(array_filter($badges, fn($b) => $b[2])); ?>
        <section class="form-card" id="badges" aria-labelledby="badges-heading">
            <h2 id="badges-heading">Your badges</h2>
            <p class="field-hint">Rewards for planning with TravelEase. You have earned <?= $earned ?> of <?= count($badges) ?>.</p>
            <ul class="badge-grid">
                <?php foreach ($badges as $key => [$label, $description, $isEarned]): ?>
                    <li class="badge<?= $isEarned ? ' is-earned' : '' ?>" data-badge="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>">
                        <strong><?= $isEarned ? '★ ' : '' ?><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></strong>
                        <small><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?><?= $isEarned ? '' : ' (not yet)' ?></small>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (!$badges['reviewer'][2]): ?><p><a href="/public/feedback.php#rate">Rate TravelEase</a> to earn the Reviewer badge.</p><?php endif; ?>
        </section>
        <?php endif; ?>

        <section class="form-card" id="signin-activity" aria-labelledby="signin-heading">
            <h2 id="signin-heading">Sign-in activity</h2>
            <p class="field-hint">Your last 20 sign-in attempts in the past <?= LOGIN_EVENT_RETENTION_DAYS ?> days. If you don't recognize one, change your password.</p>
            <?php if ($signins === null): ?>
                <p>Sign-in activity isn't available yet.</p>
            <?php elseif (!$signins): ?>
                <p>No sign-ins recorded yet. Your next sign-in will appear here.</p>
            <?php else: ?>
                <ul class="signin-list" id="signin-list" data-load-more="3" data-load-step="5" data-load-noun="sign-ins">
                    <?php foreach ($signins as $event): ?>
                        <li class="signin-<?= htmlspecialchars($event['outcome'], ENT_QUOTES, 'UTF-8') ?>">
                            <div>
                                <strong><?= htmlspecialchars(['success' => 'Signed in', 'wrong_password' => 'Wrong password', 'unverified' => 'Blocked: email not verified'][$event['outcome']] ?? $event['outcome'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <span class="signin-method"><?= $event['method'] === 'google' ? 'with Google' : 'with password' ?></span>
                            </div>
                            <div class="signin-meta">
                                <span><?= htmlspecialchars(gmdate('M j, Y g:i A', strtotime($event['created_at'] . ' UTC')), ENT_QUOTES, 'UTF-8') ?> UTC</span>
                                <span><?= htmlspecialchars(device_summary($event['user_agent']), ENT_QUOTES, 'UTF-8') ?></span>
                                <span><?= htmlspecialchars(ip_place_text($event['ip_address'], $signinPlaces), ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="signin-ip"><?= htmlspecialchars($event['ip_address'] ?? 'No IP', ENT_QUOTES, 'UTF-8') ?><?= $event['ip_address'] !== null && !(int) $event['ip_verified'] ? ' (reported)' : '' ?></span>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="field-hint">"Reported" means our host passed the address along but it can't be independently confirmed. Locations are approximate (city level).</p>
            <?php endif; ?>
        </section>
        <section class="form-card" id="notification-preferences" aria-labelledby="notification-preferences-heading">
            <h2 id="notification-preferences-heading">Notification preferences</h2>
            <?php if ($notificationNotice): ?><p class="success-message" role="status"><?= htmlspecialchars($notificationNotice, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($notificationError): ?><p class="form-errors" role="alert"><?= htmlspecialchars($notificationError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <form method="post" action="/customer/notification_action.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="preferences">
                <input type="hidden" name="return_to" value="profile">
                <input type="hidden" name="enabled" value="0">
                <label><input type="checkbox" name="enabled" value="1"<?= (int) $user['notify_in_app'] === 1 ? ' checked' : '' ?>> Show in-app notifications</label>
                <input type="hidden" name="email_enabled" value="0">
                <label><input type="checkbox" name="email_enabled" value="1"<?= (int) $user['notify_email'] === 1 ? ' checked' : '' ?>> Email me when a reminder is due</label>
                <p class="field-hint">Changes apply to future notifications.</p>
                <button type="submit">Save preferences</button>
            </form>
        </section>
        <?php if ($user['google_subject'] === null): ?>
        <div class="form-card">
            <h2>Link Google account</h2>
            <p class="field-hint">Use your TravelEase password and a Google account with the same email address.</p>
            <label for="google-link-password">TravelEase password</label>
            <input type="password" id="google-link-password" required>
            <div id="google-link-error" class="form-errors" role="alert" style="display:none"></div>
            <div id="google-link-button"></div>
        </div>
        <script src="https://accounts.google.com/gsi/client" async defer></script>
        <script>
            window.onload = function () {
                if (!window.google || !google.accounts || !google.accounts.id) return;
                google.accounts.id.initialize({
                    client_id: <?= json_encode(getenv('GOOGLE_CLIENT_ID') ?: '', JSON_UNESCAPED_SLASHES) ?>,
                    callback: function (response) {
                        const errorBox = document.getElementById('google-link-error');
                        const data = new URLSearchParams();
                        data.set('credential', response.credential);
                        data.set('password', document.getElementById('google-link-password').value);
                        data.set('csrf_token', <?= json_encode(csrf_token()) ?>);
                        fetch('/auth/google_link.php', { method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: data.toString() })
                            .then(async res => { const body = await res.json(); if (!res.ok) throw new Error(body.error || 'Google linking failed.'); return body; })
                            .then(() => window.location.reload())
                            .catch(error => { errorBox.textContent = error.message; errorBox.style.display = 'block'; });
                    }
                });
                google.accounts.id.renderButton(document.getElementById('google-link-button'), {theme: 'outline', size: 'large', width: 320});
            };
        </script>
        <?php endif; ?>

        <?php
        $accountError = $_SESSION['account_error'] ?? null;
        unset($_SESSION['account_error']);
        $isCustomer = current_user_role() === 'customer';
        $deletionBlockers = $isCustomer ? account_deletion_blockers($pdo, $userId) : [];
        ?>
        <section class="form-card account-privacy" id="your-data" aria-labelledby="your-data-heading">
            <h2 id="your-data-heading">Your data</h2>
            <?php if ($accountError): ?><p class="form-errors" role="alert"><?= htmlspecialchars($accountError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <p>
                Download a copy of your account, the trips you own or belong to (as your role shows them), and your own comments,
                votes, reminders, notifications, invitations and support requests, as one JSON file. Other members' email addresses
                and anything you can't see in TravelEase are not included.
            </p>
            <form method="post" action="/account/export.php">
                <?= csrf_field() ?>
                <button type="submit">Download my data</button>
            </form>
        </section>

        <?php if ($isCustomer): ?>
        <section class="form-card account-privacy" id="delete-account" aria-labelledby="delete-heading">
            <h2 id="delete-heading">Delete my account</h2>
            <p>
                This permanently deletes your account and cannot be undone. Trips you own alone are deleted with it, and you are
                removed from trips you belong to. Your reminders, notifications, invitations and support requests are deleted.
                Comments you wrote and expense entries keep showing your name to the other travelers.
            </p>
            <?php if ($deletionBlockers): ?>
                <p class="form-errors">
                    You own trips that other people are on. Transfer ownership to another member or delete these trips first:
                    <?php foreach ($deletionBlockers as $blockerId => $blockerName): ?>
                        <a href="/customer/trips/view.php?id=<?= (int) $blockerId ?>"><?= htmlspecialchars($blockerName, ENT_QUOTES, 'UTF-8') ?></a><?= $blockerName !== end($deletionBlockers) ? ',' : '' ?>
                    <?php endforeach; ?>
                </p>
            <?php else: ?>
                <form method="post" action="/account/delete.php" novalidate data-live-validate onsubmit="return window.confirm('Permanently delete your TravelEase account? This cannot be undone.');">
                    <?= csrf_field() ?>
                    <?php if ((int) $user['has_password'] === 1): ?>
                        <label for="delete-password">Your password</label>
                        <input type="password" id="delete-password" name="password" required autocomplete="current-password" data-label="Your password">
                    <?php else: ?>
                        <p>You sign in with Google. If you signed in more than 10 minutes ago, sign out and sign in again first.</p>
                    <?php endif; ?>
                    <label for="delete-confirm">Type DELETE to confirm</label>
                    <input id="delete-confirm" name="confirm" required pattern="DELETE" autocomplete="off" data-label="Confirmation" data-pattern-message="Type DELETE in capital letters.">
                    <button type="submit" class="btn-danger">Delete my account</button>
                </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </main>
    <script src="/assets/js/form-validation.js" defer></script>
<script src="/assets/js/avatar-crop.js" defer></script>
<script src="/assets/js/load-more.js" defer></script>
</body>
</html>
