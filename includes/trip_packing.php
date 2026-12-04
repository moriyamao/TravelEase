<?php
/**
 * Shared packing checklist (migration 032). Every member sees it; owners
 * and editors add, assign and remove items; they and an item's assignee can
 * mark it packed. Authorization always goes through trip_membership.php.
 */
const PACKING_LABEL_MIN = 1;
const PACKING_LABEL_MAX = 120;
const PACKING_MAX_ITEMS = 200;

function validate_packing_label(string $label): ?string
{
    $label = trim($label);
    if ($label === '') {
        return 'Item is required.';
    }
    if (!mb_check_encoding($label, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $label)) {
        return 'Item contains characters that are not allowed.';
    }
    if (mb_strlen($label) > PACKING_LABEL_MAX) {
        return 'Item must be ' . PACKING_LABEL_MAX . ' characters or fewer.';
    }
    return null;
}

function list_packing_items(PDO $pdo, int $tripId): array
{
    $stmt = $pdo->prepare(
        'SELECT p.id, p.label, p.assignee_id, p.packed_at, a.name AS assignee_name, b.name AS packed_by_name
         FROM trip_packing_items p
         LEFT JOIN users a ON a.id = p.assignee_id
         LEFT JOIN users b ON b.id = p.packed_by
         WHERE p.trip_id = :trip_id
         ORDER BY p.packed_at IS NOT NULL, p.id'
    );
    $stmt->execute(['trip_id' => $tripId]);
    return $stmt->fetchAll();
}

/** Current customer members (owner first) who can be given an item. */
function packing_assignable_members(PDO $pdo, int $tripId): array
{
    $stmt = $pdo->prepare(
        'SELECT u.id, u.name
         FROM trips t
         JOIN users u ON u.role = \'customer\'
         LEFT JOIN trip_memberships m ON m.trip_id = t.id AND m.user_id = u.id
         WHERE t.id = :trip_id AND (t.user_id = u.id OR m.role IN (\'editor\', \'commenter\', \'viewer\'))
         ORDER BY t.user_id = u.id DESC, u.name'
    );
    $stmt->execute(['trip_id' => $tripId]);
    return $stmt->fetchAll();
}
