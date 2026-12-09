<?php
/**
 * Change the signed-in account's password (any role). Requires the current
 * password; wrong guesses count against the shared re-check limit (5 per 15
 * minutes). Other sessions of the account end on their next request; this
 * one continues with a new session ID. Accounts without a password (Google
 * sign-in) add one through "Forgot password?".
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/account_security.php';
require_once __DIR__ . '/../includes/audit_log.php';

require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}
$back = function (string $key, string $message): void {
    $_SESSION[$key] = $message;
    header('Location: /profile.php#password', true, 303);
    exit;
};
if (!csrf_verify(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
    $back('password_error', 'Your session expired. Please try again.');
}
foreach (['current_password', 'new_password', 'confirm_password'] as $field) {
    if (!is_string($_POST[$field] ?? '')) {
        http_response_code(400);
        exit('Invalid form input. Reload the page and try again.');
    }
}
$current = $_POST['current_password'] ?? '';
$new = $_POST['new_password'] ?? '';
$confirm = $_POST['confirm_password'] ?? '';

if ($err = validate_password($new, (string) ($_SESSION['user_email'] ?? ''), (string) ($_SESSION['user_name'] ?? ''))) {
    $back('password_error', $err);
}
if ($new !== $confirm) {
    $back('password_error', 'New passwords do not match.');
}
if ($current === '') {
    $back('password_error', 'Enter your current password.');
}

$pdo = get_db_connection();
$userId = (int) current_user_id();
$reauthKey = rate_limit_key('reauth_user', (string) $userId);
$reauthWindow = null;
if (rate_limit_reserve($pdo, $reauthKey, REAUTH_MAX_FAILURES, REAUTH_WINDOW_SECONDS, $reauthWindow) > 0) {
    $back('password_error', 'Too many password attempts. Please wait a few minutes and try again.');
}

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('SELECT name, email, password_hash FROM users WHERE id = :id FOR UPDATE');
    $stmt->execute(['id' => $userId]);
    $user = $stmt->fetch();
    if (!$user || $user['password_hash'] === null) {
        $pdo->rollBack();
        rate_limit_refund($pdo, $reauthKey, $reauthWindow);
        $back('password_error', 'Your account signs in with Google. Use "Forgot password?" on the sign-in page to add a password.');
    }
    if (!password_verify($current, $user['password_hash'])) {
        $pdo->rollBack();   // the reserved slot stays counted: a wrong guess
        $back('password_error', 'Your current password is not correct.');
    }
    if (password_verify($new, $user['password_hash'])) {
        $pdo->rollBack();
        rate_limit_refund($pdo, $reauthKey, $reauthWindow);
        $back('password_error', 'Choose a password that is different from your current one.');
    }
    $hash = password_hash($new, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
    $stmt->execute(['hash' => $hash, 'id' => $userId]);
    $stmt = $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = :id');
    $stmt->execute(['id' => $userId]);
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    rate_limit_refund($pdo, $reauthKey, $reauthWindow);
    error_log('TravelEase: password change failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    $back('password_error', 'Your password could not be changed. Please try again.');
}
rate_limit_refund($pdo, $reauthKey, $reauthWindow);   // a correct password is not a failure
audit_log($pdo, 'password_changed', ['target_type' => 'user', 'target_id' => $userId]);

// Keep this session (with a fresh ID); every other session now mismatches.
session_regenerate_id(true);
$_SESSION['credential_fp'] = credential_fingerprint($hash);
$_SESSION['authenticated_at'] = time();
send_password_changed_notice($user['email'], $user['name']);
$back('password_notice', 'Password changed. Other devices were signed out.');
