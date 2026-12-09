<?php
/**
 * Authentication / authorization guard helpers.
 * These are the only functions the rest of the app should use to check
 * "who is logged in" and "are they allowed to be here" (§25 — Authorization).
 */

function current_user_id(): ?int
{
    return $_SESSION['user_id'] ?? null;
}

function current_user_role(): ?string
{
    return $_SESSION['user_role'] ?? null;
}

function is_logged_in(): bool
{
    return current_user_id() !== null;
}

/**
 * Re-checks the logged-in user's row against the database on every
 * protected request. Catches two things a stale session otherwise
 * misses: an admin demoting/promoting someone (session keeps the old
 * role until this runs), and an admin deleting the account entirely
 * (session would otherwise keep working until it expires).
 */
function sync_current_user_session(): void
{
    require_once __DIR__ . '/../config/database.php';

    $pdo = get_db_connection();
    $stmt = $pdo->prepare('SELECT role, email, password_hash FROM users WHERE id = :id');
    $stmt->execute(['id' => current_user_id()]);
    $row = $stmt->fetch();

    if ($row === false) {
        // Account no longer exists -- kill the session outright.
        session_unset();
        session_destroy();
        header('Location: /auth/login.php');
        exit;
    }

    // A password change or reset ends every other session of the account:
    // each session remembers a fingerprint of the password it signed in
    // with. Sessions from before this check adopt the current one.
    $fingerprint = credential_fingerprint($row['password_hash']);
    if (!isset($_SESSION['credential_fp'])) {
        $_SESSION['credential_fp'] = $fingerprint;
    } elseif (!hash_equals((string) $_SESSION['credential_fp'], $fingerprint)) {
        session_unset();
        session_destroy();
        header('Location: /auth/login.php?signed_out=password');
        exit;
    }

    if ($row['role'] !== current_user_role()) {
        $_SESSION['user_role'] = $row['role'];
    }
    if ($row['email'] !== ($_SESSION['user_email'] ?? null)) {
        $_SESSION['user_email'] = $row['email'];   // after a confirmed email change
    }
}

/** Fingerprint of the stored password hash (empty for Google-only accounts). */
function credential_fingerprint(?string $passwordHash): string
{
    return hash('sha256', 'travelease-credential|' . ($passwordHash ?? ''));
}

/**
 * Redirects to login if the user is not authenticated.
 * Call at the top of any page that requires a logged-in user.
 */
function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: /auth/login.php');
        exit;
    }

    sync_current_user_session();
}

/**
 * Redirects/blocks if the user does not have one of the allowed roles.
 * Role is always read from the server-side session — never from
 * anything the client sends (§25).
 *
 * @param string[] $allowedRoles
 */
function require_role(array $allowedRoles): void
{
    require_login();

    if (!in_array(current_user_role(), $allowedRoles, true)) {
        require_once __DIR__ . '/audit_log.php';
        audit_log(get_db_connection(), 'role_access_denied', [
            'outcome' => 'denied',
            'details' => mb_substr(strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'), 0, 120),
        ]);
        http_response_code(403);
        die('You do not have permission to access this page.');
    }
}

/**
 * Dashboard URL for a role. Shared by redirect_dashboard.php and the
 * password sign-in, which already has the role fresh from the database
 * and can skip the extra redirect request. Each dashboard still runs
 * require_role(), so access is re-checked on arrival.
 */
function dashboard_path_for_role(?string $role): string
{
    switch ($role) {
        case 'admin':
            return '/admin/dashboard.php';
        case 'staff':
            return '/staff/dashboard.php';
        case 'customer':
        default:
            return '/customer/dashboard.php';
    }
}