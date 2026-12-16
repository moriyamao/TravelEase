<?php
/**
 * Secure session bootstrap.
 * Include this at the top of every PHP entry point BEFORE any output.
 *
 * Background polling endpoints define TE_PASSIVE_REQUEST before including
 * this file: they still end an idle session, but they do not count as
 * activity, so an open tab that polls cannot keep an unattended session alive.
 */

// Signed-in sessions end after 5 minutes without user activity.
require_once __DIR__ . '/../config/env.php';

// Idle sign-out after this many seconds without a request. Set
// SESSION_IDLE_SECONDS (60 to 86400) to change it, for example 120 for a
// two-minute demo; the default is 5 minutes (consultation item 8).
define('SESSION_IDLE_SECONDS', (static function (): int {
    $v = filter_var(getenv('SESSION_IDLE_SECONDS'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 60, 'max_range' => 86400]]);
    return $v === false ? 300 : $v;
})());

if (session_status() === PHP_SESSION_NONE) {
    // Render terminates TLS at its proxy and forwards plain HTTP, so HTTPS is
    // empty there; the proxy reports the original scheme in X-Forwarded-Proto.
    // APP_ENV=production forces Secure regardless. (A forged header can only
    // make the cookie stricter, never weaker.)
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || getenv('APP_ENV') === 'production';

    // Strict mode refuses session IDs the server did not create, so a visitor
    // cannot be handed an ID chosen by someone else (session fixation).
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    // PHP's own cleanup must not delete a session before the idle limit below.
    ini_set('session.gc_maxlifetime', (string) (SESSION_IDLE_SECONDS * 2));

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,      // only sent over HTTPS in production
        'httponly' => true,          // not accessible to JavaScript
        'samesite' => 'Lax',         // CSRF mitigation for cross-site requests
    ]);

    session_start();

    if (isset($_SESSION['user_id'])) {
        $lastActivity = $_SESSION['last_activity'] ?? null;
        if (is_int($lastActivity) && time() - $lastActivity > SESSION_IDLE_SECONDS) {
            // Idle too long: sign out and start a fresh, empty session that
            // only carries the notice for the sign-in page.
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['auth_notice'] = 'idle_timeout';
        } elseif (!is_int($lastActivity) || !defined('TE_PASSIVE_REQUEST')) {
            // Sessions created before this check existed start counting now.
            $_SESSION['last_activity'] = time();
        }
    }
}
