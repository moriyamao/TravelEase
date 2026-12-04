<?php
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/trip_membership.php';
require_once __DIR__ . '/../../includes/trip_packing.php';

require_role(['customer']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST'); http_response_code(405); exit('Method not allowed.');
}
$token = $_POST['csrf_token'] ?? null;
if (!is_string($token) || !csrf_verify($token)) {
    http_response_code(403); exit('Your session expired. Reload and try again.');
}
$tripId = filter_var($_POST['trip_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$action = $_POST['action'] ?? null;
if (!$tripId || !in_array($action, ['add', 'pack', 'unpack', 'remove'], true)) {
    http_response_code(400); exit('Choose a valid trip and packing action.');
}
$pdo = get_db_connection();
$me = (int) current_user_id();
require_trip_permission($pdo, $tripId, 'view');   // 404 for non-members before anything else

$back = function (string $key, string $message) use ($tripId): void {
    $_SESSION[$key][$tripId] = $message;
    header('Location: /customer/trips/packing.php?id=' . $tripId, true, 303);
    exit;
};

try {
    $pdo->beginTransaction();
    $role = lock_trip_and_require_permission($pdo, $tripId, 'view');
    $canManage = trip_role_can($role, 'edit_itinerary');

    if ($action === 'add') {
        if (!$canManage) {
            $pdo->rollBack();
            http_response_code(403); exit('Your role on this trip does not allow this action.');
        }
        $label = $_POST['label'] ?? null;
        if (!is_string($label)) {
            throw new InvalidArgumentException('Item is required.');
        }
        if ($err = validate_packing_label($label)) {
            throw new InvalidArgumentException($err);
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM trip_packing_items WHERE trip_id = :trip_id');
        $stmt->execute(['trip_id' => $tripId]);
        if ((int) $stmt->fetchColumn() >= PACKING_MAX_ITEMS) {
            throw new InvalidArgumentException('A packing list can have up to ' . PACKING_MAX_ITEMS . ' items.');
        }
        $assignee = null;
        $rawAssignee = $_POST['assignee_id'] ?? '';
        if ($rawAssignee !== '') {
            $assignee = filter_var($rawAssignee, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$assignee || !trip_member_is_assignable($pdo, $tripId, $assignee)) {
                throw new InvalidArgumentException('Choose someone who is on this trip.');
            }
        }
        $stmt = $pdo->prepare('INSERT INTO trip_packing_items (trip_id, label, assignee_id, created_by) VALUES (:trip_id, :label, :assignee, :me)');
        $stmt->execute(['trip_id' => $tripId, 'label' => trim($label), 'assignee' => $assignee, 'me' => $me]);
        $pdo->commit();
        $back('packing_notice', 'Added "' . trim($label) . '".');
    }

    $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $stmt = $pdo->prepare('SELECT id, assignee_id FROM trip_packing_items WHERE id = :id AND trip_id = :trip_id FOR UPDATE');
    $stmt->execute(['id' => $itemId ?: 0, 'trip_id' => $tripId]);
    $item = $stmt->fetch();
    if (!$item) {
        throw new InvalidArgumentException('That item is no longer on the list.');
    }
    if ($action === 'remove') {
        if (!$canManage) {
            $pdo->rollBack();
            http_response_code(403); exit('Your role on this trip does not allow this action.');
        }
        $stmt = $pdo->prepare('DELETE FROM trip_packing_items WHERE id = :id');
        $stmt->execute(['id' => $item['id']]);
    } else {
        if (!$canManage && (int) $item['assignee_id'] !== $me) {
            $pdo->rollBack();
            http_response_code(403); exit('Only the owner, editors or the person bringing this item can tick it.');
        }
        $stmt = $action === 'pack'
            ? $pdo->prepare('UPDATE trip_packing_items SET packed_at = UTC_TIMESTAMP(), packed_by = :me WHERE id = :id')
            : $pdo->prepare('UPDATE trip_packing_items SET packed_at = NULL, packed_by = NULL WHERE id = :id');
        $stmt->execute($action === 'pack' ? ['me' => $me, 'id' => $item['id']] : ['id' => $item['id']]);
    }
    $pdo->commit();
    header('Location: /customer/trips/packing.php?id=' . $tripId, true, 303);
    exit;
} catch (InvalidArgumentException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $back('packing_error', $e->getMessage());
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('TravelEase: packing action failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    $back('packing_error', 'The packing list could not be updated. Please try again.');
}
