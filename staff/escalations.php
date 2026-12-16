<?php
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/support_access.php';

require_role(['staff', 'admin']);

$name = htmlspecialchars($_SESSION['user_name'] ?? 'Staff', ENT_QUOTES, 'UTF-8');

// Toggle between open (default) and archived (resolved) tickets.
// Kept as a simple GET param -- no new table, no schema change,
// `status` already tracks exactly what we need.
$view = ($_GET['view'] ?? 'open') === 'archived' ? 'archived' : 'open';

$pdo = get_db_connection();

$stmt = $pdo->prepare('
    SELECT
        e.id, e.user_id, e.status, e.created_at, e.resolved_at,
        u.name AS customer_name, u.email AS customer_email
    FROM escalations e
    JOIN users u ON u.id = e.user_id
    WHERE e.status = :status
    ORDER BY
        CASE WHEN :status2 = "open" THEN e.created_at END DESC,
        CASE WHEN :status3 = "archived" THEN e.resolved_at END DESC
');
$statusFilter = $view === 'archived' ? 'resolved' : 'open';
$stmt->execute([
    'status'  => $statusFilter,
    'status2' => $view,
    'status3' => $view,
]);
$escalations = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support Queue — TravelEase</title>
    <link rel="icon" href="/assets/images/travelease-logo-mark.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/tokens.css">
    <link rel="stylesheet" href="/assets/css/dashboard.css">
    <link rel="stylesheet" href="/assets/css/chat-widget.css">
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/pages.css">
    <style>
        .escalation-row { border: 1px solid var(--line); border-radius: 8px; margin-bottom: 1rem; background: var(--paper-white); overflow: hidden; }
        .escalation-summary { display: flex; justify-content: space-between; align-items: center; padding: 0.9rem 1.1rem; cursor: pointer; }
        .escalation-summary:hover { background: rgba(0,0,0,0.02); }
        .escalation-thread { display: none; border-top: 1px solid var(--line); padding: 1rem 1.1rem; }
        .escalation-thread.open { display: block; }
        .escalation-messages { max-height: 260px; overflow-y: auto; display: flex; flex-direction: column; gap: 0.5rem; margin-bottom: 0.75rem; }
        .escalation-reply-form { display: flex; gap: 0.5rem; }
        .escalation-reply-form input { flex: 1; }
        .view-tabs { display: flex; gap: 0.5rem; margin-bottom: 1.25rem; }
        .view-tabs a { padding: 0.4rem 0.9rem; border-radius: 6px; text-decoration: none; font-size: 0.85rem; font-weight: 600; color: var(--ink-muted); border: 1px solid var(--line); }
        .view-tabs a.active { background: var(--ink); color: #fff; border-color: var(--ink); }
        .escalation-trip-context { margin-bottom: 0.75rem; padding: 0.6rem 0.8rem; border: 1px dashed var(--line); border-radius: 6px; font-size: 0.85rem; color: var(--ink-muted); }
        .escalation-trip-context p, .escalation-trip-context ul { margin: 0; }
        .escalation-trip-context ul { margin-top: 0.4rem; padding-left: 1.1rem; }
        .escalation-trip-context a { color: var(--stamp-dark); font-weight: 700; }
    </style>
    <link rel="stylesheet" href="/assets/css/theme.css">
    <script src="/assets/js/theme.js"></script>
</head>
<body>
    <?php $navCurrent = 'queue'; require __DIR__ . '/../includes/partials/app_header.php'; ?>
    <main class="app-page legacy-page" id="main-content" tabindex="-1">
        <div class="page-head">
            <p class="eyebrow">Signed in as <?= $name ?></p>
            <h1 class="page-title">Support queue</h1>
        </div>

        <div class="view-tabs">
            <a href="/staff/escalations.php?view=open" class="<?= $view === 'open' ? 'active' : '' ?>">Open</a>
            <a href="/staff/escalations.php?view=archived" class="<?= $view === 'archived' ? 'active' : '' ?>">Archived</a>
        </div>

        <?php if (empty($escalations)): ?>
            <p class="empty-state"><?= $view === 'archived' ? 'No resolved tickets yet.' : 'No open support requests.' ?></p>
        <?php endif; ?>

        <?php foreach ($escalations as $item): ?>
            <div class="escalation-row" data-escalation-id="<?= (int) $item['id'] ?>">
                <div class="escalation-summary" onclick="toggleThread(<?= (int) $item['id'] ?>)">
                    <div>
                        <strong><?= htmlspecialchars($item['customer_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <small style="color: var(--ink-muted);"> — <?= htmlspecialchars($item['customer_email'], ENT_QUOTES, 'UTF-8') ?></small>
                        <br>
                        <small style="color: var(--ink-muted);">
                            <?= $view === 'archived'
                                ? 'Resolved ' . htmlspecialchars(date('M j, Y g:ia', strtotime($item['resolved_at'])), ENT_QUOTES, 'UTF-8')
                                : htmlspecialchars(date('M j, Y g:ia', strtotime($item['created_at'])), ENT_QUOTES, 'UTF-8') ?>
                        </small>
                    </div>
                    <div>
                        <span class="status-badge status-<?= $item['status'] === 'open' ? 'planning' : 'completed' ?>">
                            <?= $item['status'] === 'open' ? 'Open' : 'Resolved' ?>
                        </span>
                        <?php if ($item['status'] === 'open'): ?>
                            <form method="POST" action="/staff/resolve_escalation.php" class="admin-inline-form" style="display: inline;" onclick="event.stopPropagation();">
                                <?= csrf_field() ?>
                                <input type="hidden" name="escalation_id" value="<?= (int) $item['id'] ?>">
                                <button type="submit" class="link-danger">Mark resolved</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="escalation-thread" id="thread-<?= (int) $item['id'] ?>">
                    <?php $tripCount = customer_trip_count($pdo, (int) $item['user_id']); $shares = $item['status'] === 'open' ? viewable_support_shares($pdo, (int) $item['id']) : []; ?>
                    <div class="escalation-trip-context">
                        <p>Customer is on <?= $tripCount ?> trip<?= $tripCount === 1 ? '' : 's' ?>. Trip details are hidden unless the owner shares a trip from this request.</p>
                        <?php if ($shares): ?>
                            <ul>
                                <?php foreach ($shares as $share): ?>
                                    <li><a href="/staff/shared_trip.php?escalation_id=<?= (int) $item['id'] ?>&amp;trip_id=<?= (int) $share['trip_id'] ?>"><?= htmlspecialchars($share['name'], ENT_QUOTES, 'UTF-8') ?></a> &middot; shared trip (read-only)</li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <div class="escalation-messages" id="messages-<?= (int) $item['id'] ?>">
                        <p style="color: var(--ink-muted);">Loading...</p>
                    </div>
                    <?php if ($item['status'] === 'open'): ?>
                        <form class="escalation-reply-form" onsubmit="return sendReply(event, <?= (int) $item['id'] ?>)">
                            <input type="text" placeholder="Type a reply..." maxlength="2000" required>
                            <button type="submit">Send</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </main>

    <script>
        const csrfToken = <?= json_encode(csrf_token()) ?>;
        const openThreads = new Set();

        async function loadMessages(escalationId) {
            const res = await fetch('/staff/escalation_messages.php?escalation_id=' + escalationId);
            const data = await res.json();
            const container = document.getElementById('messages-' + escalationId);
            container.innerHTML = '';
            (data.messages || []).forEach((msg) => {
                const el = document.createElement('div');
                el.className = 'te-chat-message te-chat-message--' + (msg.sender_type === 'staff' ? 'user' : 'bot');
                el.textContent = msg.message;
                container.appendChild(el);
            });
            container.scrollTop = container.scrollHeight;
        }

        function toggleThread(escalationId) {
            const thread = document.getElementById('thread-' + escalationId);
            const isOpen = thread.classList.toggle('open');
            if (isOpen) {
                openThreads.add(escalationId);
                loadMessages(escalationId);
            } else {
                openThreads.delete(escalationId);
            }
        }

        async function sendReply(event, escalationId) {
            event.preventDefault();
            const input = event.target.querySelector('input');
            const message = input.value.trim();
            if (!message) return false;

            input.disabled = true;
            let problem = '';
            try {
                const res = await fetch('/staff/send_escalation_message.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ escalation_id: escalationId, message: message, csrf_token: csrfToken }),
                });
                if (res.ok) {
                    input.value = '';
                    await loadMessages(escalationId);
                } else {
                    const data = await res.json().catch(() => ({}));
                    problem = data.error || 'The reply was not sent. Please try again.';
                }
            } catch (err) {
                problem = 'The reply was not sent. Check your connection and try again.';
            } finally {
                input.disabled = false;
                input.focus();
            }
            if (problem) {
                // Keep the typed reply and show why it was not sent.
                input.setCustomValidity(problem);
                input.reportValidity();
                input.addEventListener('input', () => input.setCustomValidity(''), { once: true });
            }
            return false;
        }

        // Poll open threads every 4 seconds for new customer messages.
        // Only matters on the Open view -- archived tickets are frozen.
        setInterval(() => {
            openThreads.forEach(loadMessages);
        }, 4000);
    </script>
</body>
</html>