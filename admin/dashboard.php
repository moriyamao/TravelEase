<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_validation.php';

require_role(['admin']);

$name = htmlspecialchars($_SESSION['user_name'] ?? 'Admin', ENT_QUOTES, 'UTF-8');

$pdo = get_db_connection();

// One user per row, with a trip count via LEFT JOIN so users with
// zero trips still show up (INNER JOIN would drop them). This page
// is the one place in the app that legitimately reads across every
// user -- everywhere else in the codebase scopes to the logged-in
// user's own id.
$stmt = $pdo->query(
    'SELECT u.id, u.name, u.email, u.role, u.created_at, u.registration_ip, u.last_login_ip, u.last_login_at,
            COUNT(t.id) AS trip_count
     FROM users u
     LEFT JOIN trips t ON t.user_id = u.id
     GROUP BY u.id, u.name, u.email, u.role, u.created_at, u.registration_ip, u.last_login_ip, u.last_login_at
     ORDER BY u.created_at ASC'
);
$users = $stmt->fetchAll();

$adminErrors = $_SESSION['admin_errors'] ?? [];
unset($_SESSION['admin_errors']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = 'admin-home'; require __DIR__ . '/../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <div class="page-head">
            <p class="eyebrow">Signed in as <?= $name ?></p>
            <h1 class="page-title">User accounts</h1>
        </div>

        <p class="field-hint">Accounts appear here only after their email is verified. Sign-ups still waiting for verification are on <a href="/admin/pending.php">Pending sign-ups</a>.</p>

        <?php if (!empty($adminErrors)): ?>
            <ul class="form-errors" role="alert">
                <?php foreach ($adminErrors as $error): ?>
                    <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <div class="admin-table-wrap">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Trips</th>
                        <th>Joined</th>
                        <th>Sign-up IP</th>
                        <th>Last sign-in</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $user): ?>
                        <?php $isSelf = (int) $user['id'] === current_user_id(); ?>
                        <tr>
                            <td><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?><?= $isSelf ? ' (you)' : '' ?></td>
                            <td><?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <?php if ($isSelf): ?>
                                    <?= htmlspecialchars(ucfirst($user['role']), ENT_QUOTES, 'UTF-8') ?>
                                <?php else: ?>
                                    <form method="post" action="/admin/update_role.php" class="admin-inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                                        <select name="role" onchange="this.form.submit()">
                                            <?php foreach (ADMIN_ASSIGNABLE_ROLES as $roleOption): ?>
                                                <option value="<?= $roleOption ?>" <?= $user['role'] === $roleOption ? 'selected' : '' ?>>
                                                    <?= ucfirst($roleOption) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <td><?= (int) $user['trip_count'] ?></td>
                            <td><?= htmlspecialchars(substr($user['created_at'], 0, 10), ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="signin-ip"><?= htmlspecialchars($user['registration_ip'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="signin-ip"><?= $user['last_login_at'] !== null ? htmlspecialchars(substr($user['last_login_at'], 0, 16) . ' UTC · ' . ($user['last_login_ip'] ?? '—'), ENT_QUOTES, 'UTF-8') : '—' ?></td>
                            <td>
                                <?php if (!$isSelf): ?>
                                    <form method="post" action="/admin/delete_user.php" class="admin-inline-form"
                                          onsubmit="return window.confirm('Delete this account? This also deletes all of their trips. This cannot be undone.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                                        <button type="submit" class="link-danger">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </main>
</body>
</html>
