<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';

require_role(['staff', 'admin']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];

if (!csrf_verify($input['csrf_token'] ?? null)) {
    http_response_code(403);
    echo json_encode(['error' => 'Your session expired. Please refresh the page.']);
    exit;
}

$escalationId = filter_var($input['escalation_id'] ?? null, FILTER_VALIDATE_INT);
$message      = is_string($input['message'] ?? null) ? trim($input['message']) : '';

if ($escalationId === false || $escalationId === null || $message === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request.']);
    exit;
}

if (mb_strlen($message) > 2000) {
    http_response_code(400);
    echo json_encode(['error' => 'Message is too long.']);
    exit;
}

$pdo = get_db_connection();

// 60 replies per 5 minutes per staff account (staff answer several threads),
// counted in the database. Fails closed if the limit cannot be checked.
try {
    $sendWait = rate_limit_reserve($pdo, rate_limit_key('support_send_staff', (string) current_user_id()), 60, 300);
} catch (PDOException $e) {
    error_log('TravelEase: staff reply limit unavailable (code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    http_response_code(503);
    echo json_encode(['error' => 'Replies cannot be sent right now. Please try again later.']);
    exit;
}
if ($sendWait > 0) {
    http_response_code(429);
    header('Retry-After: ' . $sendWait);
    echo json_encode(['error' => 'Too many replies. Please wait a moment before sending more.']);
    exit;
}

// Replies go only to a support request that exists and is still open;
// resolved conversations are frozen, the same rule customers follow.
$stmt = $pdo->prepare('SELECT id FROM escalations WHERE id = :id AND status = "open"');
$stmt->execute(['id' => $escalationId]);
if (!$stmt->fetch()) {
    http_response_code(404);
    echo json_encode(['error' => 'This conversation is not open.']);
    exit;
}

$stmt = $pdo->prepare(
    'INSERT INTO escalation_messages (escalation_id, sender_type, sender_id, message)
     VALUES (:id, "staff", :sender_id, :message)'
);
$stmt->execute([
    'id'        => $escalationId,
    'sender_id' => current_user_id(),
    'message'   => $message,
]);

require_once __DIR__ . '/../includes/audit_log.php';
audit_log($pdo, 'staff_replied', ['target_type' => 'escalation', 'target_id' => (int) $escalationId]);
echo json_encode(['ok' => true]);
