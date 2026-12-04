<?php
/**
 * JSON API (admin only, same-origin session): one account's sign-in events
 * with approximate locations. GET /admin/api/login_events.php?user_id=N[&limit=50]
 */
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/signin_history.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!is_logged_in()) {
    http_response_code(401);
    exit('{"error":"Sign in as an admin."}');
}
sync_current_user_session();
if (current_user_role() !== 'admin') {
    http_response_code(403);
    exit('{"error":"Admins only."}');
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('{"error":"GET only."}');
}
$userId = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]) ?: 50;
if (!$userId) {
    http_response_code(400);
    exit('{"error":"user_id is required."}');
}
$pdo = get_db_connection();
$stmt = $pdo->prepare('SELECT id, name, email, role FROM users WHERE id = :id');
$stmt->execute(['id' => $userId]);
$user = $stmt->fetch();
if (!$user) {
    http_response_code(404);
    exit('{"error":"No such user."}');
}
try {
    $events = list_login_events($pdo, $userId, $limit);
} catch (PDOException $e) {
    http_response_code(503);
    exit('{"error":"Sign-in history needs migration 033."}');
}
$places = ip_locations($pdo, array_column($events, 'ip_address'));
echo json_encode([
    'user' => ['id' => (int) $user['id'], 'name' => $user['name'], 'email' => $user['email'], 'role' => $user['role']],
    'retention_days' => LOGIN_EVENT_RETENTION_DAYS,
    'events' => array_map(fn($e) => [
        'at' => gmdate('c', strtotime($e['created_at'] . ' UTC')),
        'method' => $e['method'],
        'outcome' => $e['outcome'],
        'ip' => $e['ip_address'],
        'ip_verified' => (bool) $e['ip_verified'],
        'location' => ip_is_public($e['ip_address']) ? ($places[$e['ip_address']] ?? null) : 'local network',
        'device' => device_summary($e['user_agent']),
    ], $events),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
