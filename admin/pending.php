<?php
/**
 * Pending sign-ups (migration 035): email/password sign-ups that have not
 * opened their verification link yet. They are not accounts: nothing here
 * can sign in or own data. Administrators can remove suspicious entries;
 * unverified entries are removed automatically after 48 hours.
 */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/pending_registration.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/signin_history.php';

require_role(['admin']);
$pdo = get_db_connection();
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$notice = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        exit('Your session expired. Reload the page and try again.');
    }
    $id = filter_var($_POST['pending_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id) {
        $stmt = $pdo->prepare('DELETE FROM pending_registrations WHERE id = :id AND verified_at IS NULL');
        $stmt->execute(['id' => $id]);
        if ($stmt->rowCount() === 1) {
            audit_log($pdo, 'admin_pending_removed', ['target_type' => 'pending_registration', 'target_id' => $id]);
            $notice = 'The pending sign-up was removed. Its verification link no longer works.';
        }
    }
}

$available = true;
$rows = [];
$counts = ['pending' => 0, 'verified_week' => 0];
try {
    pending_registration_cleanup($pdo);
    $rows = $pdo->query(
        'SELECT id, name, email, registration_ip, user_agent, send_count, created_at, last_sent_at, token_expires_at,
                token_expires_at IS NOT NULL AND token_expires_at <= UTC_TIMESTAMP() AS link_expired
         FROM pending_registrations WHERE verified_at IS NULL ORDER BY created_at DESC LIMIT 200'
    )->fetchAll();
    $counts['pending'] = count($rows);
    $counts['verified_week'] = (int) $pdo->query('SELECT COUNT(*) FROM pending_registrations WHERE verified_at IS NOT NULL')->fetchColumn();
} catch (PDOException $e) {
    $available = false;
}
$byIp = array_count_values(array_filter(array_column($rows, 'registration_ip')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pending sign-ups — TravelEase Admin</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = 'pending'; require __DIR__ . '/../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <div class="page-head">
            <p class="eyebrow">Admin</p>
            <h1 class="page-title">Pending sign-ups</h1>
            <p class="section-lead">New email sign-ups wait here until the person opens the verification link. Only then is an account created, so fake or mistyped addresses never reach the user list.</p>
        </div>
        <?php if (!$available): ?>
            <p class="notice notice-warning" role="status">This page needs database migration 035. Run Actions → Database migrations → apply.</p>
        <?php endif; ?>
        <?php if ($notice): ?><p class="notice notice-success" role="status"><?= $h($notice) ?></p><?php endif; ?>
        <section class="form-card" aria-labelledby="pending-heading">
            <h2 id="pending-heading"><?= (int) $counts['pending'] ?> waiting for verification</h2>
            <p class="field-hint"><?= (int) $counts['verified_week'] ?> sign-up<?= $counts['verified_week'] === 1 ? '' : 's' ?> verified in the last 7 days. Unverified entries are deleted automatically after <?= PENDING_REGISTRATION_TTL_HOURS ?> hours. Every sign-up also passed the security check.</p>
            <?php if (!$rows && $available): ?>
                <p class="empty-state">No pending sign-ups.</p>
            <?php elseif ($rows): ?>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead><tr><th scope="col">Signed up (UTC)</th><th scope="col">Name</th><th scope="col">Email</th><th scope="col">IP address</th><th scope="col">Emails sent</th><th scope="col">Link</th><th scope="col">Device</th><th scope="col"></th></tr></thead>
                        <tbody>
                            <?php foreach ($rows as $r): ?>
                                <tr>
                                    <td><?= $h(substr($r['created_at'], 0, 16)) ?></td>
                                    <td><?= $h($r['name']) ?></td>
                                    <td><?= $h($r['email']) ?></td>
                                    <td class="signin-ip"><?= $h($r['registration_ip'] ?? '—') ?><?= ($r['registration_ip'] && ($byIp[$r['registration_ip']] ?? 0) > 2) ? ' <strong class="audit-denied">(' . (int) $byIp[$r['registration_ip']] . ' from this IP)</strong>' : '' ?></td>
                                    <td><?= (int) $r['send_count'] ?></td>
                                    <td><?= $r['token_expires_at'] === null ? 'Not sent' : ((int) $r['link_expired'] ? 'Expired' : 'Active') ?></td>
                                    <td><?= $h(device_summary($r['user_agent'])) ?></td>
                                    <td>
                                        <form method="post" action="/admin/pending.php" onsubmit="return window.confirm('Remove this pending sign-up? Its link will stop working.');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="pending_id" value="<?= (int) $r['id'] ?>">
                                            <button type="submit" class="btn-danger btn-sm">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="field-hint">Names, emails and IP addresses here are personal data: use them only to spot spam or abuse.</p>
        </section>
    </main>
</body>
</html>
