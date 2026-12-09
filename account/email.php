<?php
/**
 * Start changing the signed-in account's email (any role). Requires the
 * current password, or for Google-only accounts a sign-in within the last 10
 * minutes. The new address must confirm through the emailed link before the
 * account changes; the old address is told when it does.
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/account_security.php';

require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}
$back = function (string $key, string $message): void {
    $_SESSION[$key] = $message;
    header('Location: /profile.php#email', true, 303);
    exit;
};
if (!csrf_verify(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
    $back('email_error', 'Your session expired. Please try again.');
}
foreach (['new_email', 'current_password'] as $field) {
    if (!is_string($_POST[$field] ?? '')) {
        http_response_code(400);
        exit('Invalid form input. Reload the page and try again.');
    }
}
$newEmail = normalize_email($_POST['new_email'] ?? '');
$password = $_POST['current_password'] ?? '';
if ($err = validate_email_format($newEmail, true)) {
    $back('email_error', $err);
}

$pdo = get_db_connection();
$userId = (int) current_user_id();
$stmt = $pdo->prepare('SELECT name, email, password_hash FROM users WHERE id = :id');
$stmt->execute(['id' => $userId]);
$user = $stmt->fetch();
if (!$user) {
    header('Location: /auth/login.php');
    exit;
}
if ($newEmail === $user['email']) {
    $back('email_error', 'That is already your email address.');
}

if ($user['password_hash'] !== null) {
    if ($password === '') {
        $back('email_error', 'Enter your current password.');
    }
    $reauthKey = rate_limit_key('reauth_user', (string) $userId);
    $reauthWindow = null;
    if (rate_limit_reserve($pdo, $reauthKey, REAUTH_MAX_FAILURES, REAUTH_WINDOW_SECONDS, $reauthWindow) > 0) {
        $back('email_error', 'Too many password attempts. Please wait a few minutes and try again.');
    }
    if (!password_verify($password, $user['password_hash'])) {
        $back('email_error', 'Your current password is not correct.');   // the slot stays counted
    }
    rate_limit_refund($pdo, $reauthKey, $reauthWindow);
} elseif ((int) ($_SESSION['authenticated_at'] ?? 0) < time() - 600) {
    $back('email_error', 'For your security, sign out and sign in with Google again, then change your email within 10 minutes.');
}

try {
    $result = request_email_change($pdo, $userId, $user['name'], $newEmail);
} catch (PDOException $e) {
    error_log('TravelEase: email change request failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    $result = 'failed';
}
switch ($result) {
    case 'sent':
        $back('email_notice', 'We sent a confirmation link to ' . $newEmail . '. Your email stays ' . $user['email'] . ' until you open it (within ' . EMAIL_CHANGE_TTL_HOURS . ' hours).');
    case 'taken':
        $back('email_error', 'Another TravelEase account already uses that email.');
    case 'limited':
        $back('email_error', 'Too many email change requests. Please try again later.');
    default:
        $back('email_error', 'We could not send the confirmation email right now. Please try again in a few minutes.');
}
