<?php
/**
 * Append-only audit log (migration 034, NFR-14, UC-17). Records who did a
 * security-relevant or administrative action, on what, the outcome and the
 * reported IP address. Never stores passwords, tokens, prompts or message
 * text. Writing an entry never breaks the action being logged.
 *
 * Collaboration events inside a trip (invitations, role changes, removals,
 * share links, edits) are kept in each trip's activity log
 * (trip_activity_log); the admin Audit log page shows both.
 */
require_once __DIR__ . '/signin_history.php';

const AUDIT_ACTIONS = [
    'admin_role_changed' => 'Changed a user role',
    'admin_user_deleted' => 'Deleted a user account',
    'admin_action_denied' => 'Administrator action refused',
    'admin_pending_removed' => 'Removed a pending sign-up',
    'admin_update_posted' => 'Posted a site update',
    'admin_update_deleted' => 'Deleted a site update',
    'admin_review_hidden' => 'Hid or showed a review',
    'staff_replied' => 'Replied to a support request',
    'staff_resolved' => 'Resolved a support request',
    'support_escalated' => 'Support request escalated to staff',
    'ai_trip_ideas' => 'Requested AI trip ideas',
    'ai_plan_review' => 'Requested an AI plan review',
    'ai_suggestion_applied' => 'Applied an AI suggestion',
    'trip_access_denied' => 'Trip access refused',
    'role_access_denied' => 'Page refused for this system role',
    'account_deleted' => 'Deleted own account',
    'password_changed' => 'Changed password',
    'password_reset' => 'Reset password by email',
    'email_changed' => 'Changed email address',
];

function audit_log(PDO $pdo, string $action, array $context = []): void
{
    try {
        $ip = reported_client_ip();
        $details = isset($context['details']) ? mb_substr(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string) $context['details']), 0, 255) : null;
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (actor_id, actor_role, action, target_type, target_id, trip_id, details, outcome, ip_address)
             VALUES (:actor, :role, :action, :target_type, :target_id, :trip, :details, :outcome, :ip)'
        );
        $stmt->execute([
            'actor' => $context['actor_id'] ?? (isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null),
            'role' => $context['actor_role'] ?? ($_SESSION['user_role'] ?? null),
            'action' => $action,
            'target_type' => $context['target_type'] ?? null,
            'target_id' => $context['target_id'] ?? null,
            'trip' => $context['trip_id'] ?? null,
            'details' => $details,
            'outcome' => $context['outcome'] ?? 'success',
            'ip' => $ip['ip'],
        ]);
    } catch (Throwable $e) {
        error_log('TravelEase: audit entry not recorded (' . get_class($e) . ').');
    }
}
