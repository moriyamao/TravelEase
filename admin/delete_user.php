<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_validation.php';

require_once __DIR__ . '/../includes/audit_log.php';
require_role(['admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Method not allowed.');
}

if (!csrf_verify($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    die('Your session expired. Please go back and try again.');
}

$targetUserId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
if ($targetUserId === false || $targetUserId === null) {
    http_response_code(400);
    die('Invalid user.');
}

// An admin cannot delete their own account from this page -- there is
// no "are you sure, really" recovery path if the only admin account
// deletes itself mid-session. If self-deletion is ever genuinely
// needed, it belongs on the account's own settings page, not here.
if ($targetUserId === current_user_id()) {
    $_SESSION['admin_errors'] = ['You cannot delete your own account.'];
    header('Location: /admin/dashboard.php');
    exit;
}

$pdo = get_db_connection();

try {
    // ON DELETE CASCADE on trips.user_id (and itinerary_items.trip_id
    // in turn) takes care of the user's trips and itinerary items --
    // no separate cleanup queries needed here.
    $pdo->beginTransaction();
    $roles = lock_admin_action_rows($pdo, current_user_id(), $targetUserId);
    if (($roles[current_user_id()] ?? null) !== 'admin') {
        // Demoted or deleted by another admin since signing in.
        $pdo->rollBack();
        audit_log($pdo, 'admin_action_denied', ['target_type' => 'user', 'target_id' => $targetUserId, 'outcome' => 'denied', 'details' => 'Acting account is no longer an administrator']);
        http_response_code(403);
        die('Your administrator access has changed. Please sign in again.');
    }
    if (!isset($roles[$targetUserId])) {
        $pdo->rollBack();
        $_SESSION['admin_errors'] = ['That account no longer exists.'];
        header('Location: /admin/dashboard.php');
        exit;
    }
    $stmt = $pdo->prepare('DELETE FROM users WHERE id = :id');
    $stmt->execute(['id' => $targetUserId]);
    $pdo->commit();
    audit_log($pdo, 'admin_user_deleted', ['target_type' => 'user', 'target_id' => $targetUserId, 'details' => 'Former role: ' . ($roles[$targetUserId] ?? '?')]);

    header('Location: /admin/dashboard.php');
    exit;

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('TravelEase: admin user delete failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    $_SESSION['admin_errors'] = ['Something went wrong while deleting the account. Please try again.'];
    header('Location: /admin/dashboard.php');
    exit;
}
