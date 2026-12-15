<?php
/**
 * Admin audit log (UC-17, NFR-14, TC-062). Two read-only sources:
 *  - audit_logs: administrative, support, AI, account-security and refused
 *    access events (who, what, outcome, reported IP);
 *  - trip_activity_log: collaboration and access events across all trips
 *    (invitations, role changes, removals, share links, ownership, support
 *    access). Only the event type and trip number are shown, never trip
 *    names, activity titles or other trip content.
 * Nothing on this page can edit or delete an entry.
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit_log.php';

require_role(['admin']);
$pdo = get_db_connection();
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

const AUDIT_TRIP_EVENTS = [
    'member_invited' => 'Invited a member',
    'invitation_revoked' => 'Revoked an invitation',
    'invitation_accepted' => 'Accepted an invitation',
    'invitation_declined' => 'Declined an invitation',
    'member_role_changed' => 'Changed a member role',
    'member_removed' => 'Removed a member',
    'member_left' => 'Left a trip',
    'ownership_transferred' => 'Transferred trip ownership',
    'share_link_created' => 'Created a share link',
    'share_link_revoked' => 'Revoked a share link',
    'support_access_shared' => 'Shared a trip with support',
    'support_access_revoked' => 'Stopped sharing a trip with support',
    'trip_archived' => 'Archived a trip',
    'trip_restored' => 'Restored a trip',
];

$source = ($_GET['source'] ?? 'system') === 'trips' ? 'trips' : 'system';
$days = (int) ($_GET['days'] ?? 30);
$days = in_array($days, [1, 7, 30, 90], true) ? $days : 30;
$labels = $source === 'system' ? AUDIT_ACTIONS : AUDIT_TRIP_EVENTS;
$action = is_string($_GET['action'] ?? null) && isset($labels[$_GET['action']]) ? $_GET['action'] : '';
$outcome = in_array($_GET['outcome'] ?? '', ['success', 'denied', 'failed'], true) ? $_GET['outcome'] : '';
$userEmail = is_string($_GET['email'] ?? null) ? mb_substr(mb_strtolower(trim($_GET['email'])), 0, 254) : '';

$rows = [];
$available = true;
$unknownEmail = false;
try {
    $actorId = null;
    if ($userEmail !== '') {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $userEmail]);
        $actorId = $stmt->fetchColumn();
        $unknownEmail = $actorId === false;
    }
    if (!$unknownEmail) {
        $where = ['l.created_at >= UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY'];
        $params = [];
        if ($action !== '') { $where[] = ($source === 'system' ? 'l.action' : 'l.event_type') . ' = :action'; $params['action'] = $action; }
        if ($actorId) { $where[] = 'l.actor_id = :actor'; $params['actor'] = (int) $actorId; }
        if ($source === 'system') {
            if ($outcome !== '') { $where[] = 'l.outcome = :outcome'; $params['outcome'] = $outcome; }
            $sql = 'SELECT l.created_at, l.action, l.outcome, l.actor_role, l.target_type, l.target_id, l.trip_id,
                           l.details, l.ip_address, u.name AS actor_name, u.email AS actor_email
                    FROM audit_logs l LEFT JOIN users u ON u.id = l.actor_id
                    WHERE ' . implode(' AND ', $where) . ' ORDER BY l.id DESC LIMIT 200';
        } else {
            $where[] = 'l.event_type IN (' . implode(',', array_map(fn($k) => $pdo->quote($k), array_keys(AUDIT_TRIP_EVENTS))) . ')';
            $sql = 'SELECT l.created_at, l.event_type AS action, l.trip_id, u.name AS actor_name, u.email AS actor_email, u.role AS actor_role
                    FROM trip_activity_log l LEFT JOIN users u ON u.id = l.actor_id
                    WHERE ' . implode(' AND ', $where) . ' ORDER BY l.id DESC LIMIT 200';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    }
} catch (PDOException $e) {
    $available = false;
}
$outcomeLabels = ['success' => 'Success', 'denied' => 'Refused', 'failed' => 'Failed'];
$query = fn(array $change) => '?' . http_build_query(array_filter(array_merge(
    ['source' => $source, 'days' => $days, 'action' => $action, 'outcome' => $outcome, 'email' => $userEmail], $change), fn($v) => $v !== '' && $v !== null));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit log — TravelEase Admin</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = 'audit'; require __DIR__ . '/../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <div class="page-head">
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Audit log</h1>
            <p class="section-lead">Who did what, when, and whether it was allowed. Entries are read-only and cannot be edited or deleted here.</p>
        </div>
        <?php if (!$available): ?>
            <p class="notice notice-warning" role="status">The audit log needs database migration 034. Run Actions → Database migrations → apply.</p>
        <?php endif; ?>
        <section class="form-card" aria-labelledby="audit-filter-heading">
            <div class="insights-head">
                <h2 id="audit-filter-heading"><?= $source === 'system' ? 'System events' : 'Trip collaboration events' ?></h2>
                <nav class="segmented" aria-label="Log">
                    <a href="<?= $h($query(['source' => 'system', 'action' => '', 'outcome' => ''])) ?>"<?= $source === 'system' ? ' aria-current="page"' : '' ?>>System</a>
                    <a href="<?= $h($query(['source' => 'trips', 'action' => '', 'outcome' => ''])) ?>"<?= $source === 'trips' ? ' aria-current="page"' : '' ?>>Trips</a>
                </nav>
            </div>
            <form method="get" action="/admin/audit.php" class="audit-filters" novalidate data-live-validate>
                <input type="hidden" name="source" value="<?= $h($source) ?>">
                <label for="audit-action">Event</label>
                <select id="audit-action" name="action">
                    <option value="">All events</option>
                    <?php foreach ($labels as $key => $label): ?>
                        <option value="<?= $h($key) ?>"<?= $key === $action ? ' selected' : '' ?>><?= $h($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($source === 'system'): ?>
                    <label for="audit-outcome">Outcome</label>
                    <select id="audit-outcome" name="outcome">
                        <option value="">Any outcome</option>
                        <?php foreach ($outcomeLabels as $key => $label): ?>
                            <option value="<?= $key ?>"<?= $key === $outcome ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <label for="audit-days">Period</label>
                <select id="audit-days" name="days">
                    <?php foreach ([1 => 'Last 24 hours', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'] as $d => $label): ?>
                        <option value="<?= $d ?>"<?= $d === $days ? ' selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="audit-email">Done by (email, optional)</label>
                <input type="email" id="audit-email" name="email" maxlength="254" data-label="Email" value="<?= $h($userEmail) ?>">
                <button type="submit" class="btn-primary">Filter</button>
            </form>
            <?php if ($unknownEmail): ?>
                <p class="notice notice-warning" role="status">No account uses that email.</p>
            <?php elseif ($available && !$rows): ?>
                <p class="empty-state">No matching entries.</p>
            <?php elseif ($rows): ?>
                <div class="admin-table-wrap">
                    <table class="admin-table audit-table">
                        <thead><tr>
                            <th scope="col">When (UTC)</th><th scope="col">Event</th><th scope="col">Done by</th>
                            <?php if ($source === 'system'): ?><th scope="col">Outcome</th><th scope="col">Target</th><th scope="col">Details</th><th scope="col">IP address</th>
                            <?php else: ?><th scope="col">Trip</th><?php endif; ?>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?= $h(gmdate('Y-m-d H:i', strtotime($row['created_at'] . ' UTC'))) ?></td>
                                    <td><?= $h($labels[$row['action']] ?? $row['action']) ?></td>
                                    <td><?php if ($row['actor_email'] !== null): ?><?= $h($row['actor_name']) ?> <small><?= $h($row['actor_email']) ?></small><?php else: ?><span class="muted">Deleted or signed-out user</span><?php endif; ?>
                                        <?php if (!empty($row['actor_role'])): ?><small>· <?= $h(ucfirst($row['actor_role'])) ?></small><?php endif; ?></td>
                                    <?php if ($source === 'system'): ?>
                                        <td><span class="audit-outcome audit-<?= $h($row['outcome']) ?>"><?= $h($outcomeLabels[$row['outcome']] ?? $row['outcome']) ?></span></td>
                                        <td><?= $row['target_type'] !== null ? $h(str_replace('_', ' ', $row['target_type']) . ' #' . $row['target_id']) : ($row['trip_id'] !== null ? 'trip #' . (int) $row['trip_id'] : '—') ?></td>
                                        <td><?= $h($row['details'] ?? '') ?></td>
                                        <td class="signin-ip"><?= $h($row['ip_address'] ?? '—') ?></td>
                                    <?php else: ?>
                                        <td>trip #<?= (int) $row['trip_id'] ?></td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="field-hint">Showing the newest <?= count($rows) ?> entries<?= count($rows) === 200 ? ' (limit reached; narrow the filters to see older ones)' : '' ?>.</p>
            <?php endif; ?>
            <p class="field-hint">Entries never contain passwords, tokens, AI prompts, messages or trip content. IP addresses are personal data: use them only to investigate security issues.</p>
        </section>
    </main>
    <script src="/assets/js/form-validation.js" defer></script>
</body>
</html>
