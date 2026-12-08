<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';

require_role(['customer']);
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

if (mb_strlen($message) > 1000) {
    http_response_code(400);
    echo json_encode(['error' => 'Message is too long.']);
    exit;
}

$pdo = get_db_connection();

// 20 messages per 5 minutes per account, counted in the database so a new
// session does not reset it. Fails closed if the limit cannot be checked.
try {
    $sendWait = rate_limit_reserve($pdo, rate_limit_key('support_send_customer', (string) current_user_id()), 20, 300);
} catch (PDOException $e) {
    error_log('TravelEase: support message limit unavailable (code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    http_response_code(503);
    echo json_encode(['error' => 'Messages cannot be sent right now. Please try again later.']);
    exit;
}
if ($sendWait > 0) {
    http_response_code(429);
    header('Retry-After: ' . $sendWait);
    echo json_encode(['error' => 'Too many messages. Please wait a moment before sending more.']);
    exit;
}

// Ownership check: the escalation must belong to this customer AND
// still be open. A resolved ticket can't be reopened by messaging it.
$stmt = $pdo->prepare(
    'SELECT id FROM escalations WHERE id = :id AND user_id = :user_id AND status = "open"'
);
$stmt->execute(['id' => $escalationId, 'user_id' => current_user_id()]);

if (!$stmt->fetch()) {
    http_response_code(403);
    echo json_encode(['error' => 'This conversation is not available.']);
    exit;
}

$stmt = $pdo->prepare(
    'INSERT INTO escalation_messages (escalation_id, sender_type, sender_id, message)
     VALUES (:id, "customer", :sender_id, :message)'
);
$stmt->execute([
    'id'        => $escalationId,
    'sender_id' => current_user_id(),
    'message'   => $message,
]);

echo json_encode(['ok' => true]);