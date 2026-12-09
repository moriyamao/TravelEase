<?php
/**
 * "Stay signed in" button of the idle warning: any signed-in request resets
 * the idle timer (includes/session.php), so this just answers 204.
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/auth.php';
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_logged_in()) {
    http_response_code(401);
    exit;
}
http_response_code(204);
