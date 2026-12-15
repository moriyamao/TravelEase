<?php
/**
 * Database migration check and runner for the deployed app.
 *
 * Render's free plan has no shell, and the database/ folder is not in the
 * Docker image, so this job carries the SQL for the migrations it may apply.
 * It is protected by the same secret as the reminder job and is started from
 * GitHub (Actions > Database migrations > Run workflow).
 *
 *   X-Migrate-Apply: 0 (default)  report only; nothing is changed
 *   X-Migrate-Apply: 1            also apply the migrations listed in
 *                                 MIGRATE_APPLY that are missing
 *
 * Every migration from 002 is checked against information_schema and
 * reported. Only the migrations in MIGRATE_APPLY are ever applied, each only
 * when its check shows it missing and its prerequisite is present, so running
 * the job twice is safe. Keep the SQL below identical to the files in
 * database/.
 */
require_once __DIR__ . '/../config/env.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$apply = false;
if (PHP_SAPI === 'cli') {
    $apply = in_array('--apply', $argv, true);
} else {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST'); http_response_code(405); exit('{"error":"POST required"}');
    }
    $secret = getenv('REMINDER_JOB_SECRET') ?: '';
    if (strlen($secret) < 32) { http_response_code(503); exit('{"error":"Job is not configured"}'); }
    $provided = $_SERVER['HTTP_X_REMINDER_KEY'] ?? '';
    if (!is_string($provided) || !hash_equals($secret, $provided)) { http_response_code(403); exit('{"error":"Forbidden"}'); }
    $apply = ($_SERVER['HTTP_X_MIGRATE_APPLY'] ?? '0') === '1';
}
require_once __DIR__ . '/../config/database.php';
ignore_user_abort(true);
set_time_limit(120);

/** What each migration leaves behind: [table] or [table, column]. 014 changes data only. */
const MIGRATE_CHECKS = [
    '002' => [['users', 'google_subject']],
    '003' => [['trips']],
    '004' => [['users', 'profile_picture']],
    '005' => [['itinerary_items']],
    '006' => [['trips', 'budget_amount'], ['itinerary_items', 'estimated_cost']],
    '007' => [['escalations']],
    '008' => [['escalations', 'staff_reply']],
    '009' => [['escalation_messages']],
    '010' => [['users', 'email_verified_at'], ['email_verification_tokens']],
    '011' => [['email_verification_resend_limits']],
    '012' => [['trip_memberships']],
    '013' => [['trip_invitations']],
    '015' => [['trip_invite_attempts'], ['trip_invitations', 'issue_no']],
    '016' => [['itinerary_item_votes'], ['itinerary_item_comments']],
    '017' => [['trip_activity_log']],
    '018' => [['itinerary_items', 'sort_order'], ['itinerary_items', 'completed_at']],
    '019' => [['trip_places'], ['itinerary_items', 'place_id']],
    '020' => [['trip_expenses'], ['trip_expense_shares']],
    '021' => [['trip_references']],
    '022' => [['users', 'notify_in_app'], ['notifications']],
    '023' => [['trips', 'time_zone'], ['trip_reminders']],
    '024' => [['support_trip_shares']],
    '025' => [['itinerary_item_comments', 'author_name']],
    '026' => [['trip_share_links']],
    '027' => [['trip_documents']],
    '028' => [['trips', 'archived_at']],
    '029' => [['rate_limits']],
    '030' => [['itinerary_items', 'version']],
    '031' => [['password_reset_tokens'], ['email_change_requests']],
    '032' => [['trip_packing_items']],
    '033' => [['login_events'], ['ip_locations'], ['funnel_daily']],
    '034' => [['audit_logs'], ['trip_reminders', 'auto_key']],
    '035' => [['pending_registrations'], ['users', 'registration_ip'], ['site_reviews'], ['site_updates']],
    '036' => [['trips', 'kind'], ['event_guests']],
];

/** Migrations this job may apply: prerequisite migration and statements. */
const MIGRATE_APPLY = [
    '030' => [
        'requires' => '018',
        'sql' => [
            'ALTER TABLE itinerary_items
                ADD COLUMN version INT UNSIGNED NOT NULL DEFAULT 1 AFTER sort_order,
                ADD CONSTRAINT chk_itinerary_items_version CHECK (version > 0)',
        ],
    ],
    '031' => [
        'requires' => '010',
        'sql' => [
            'CREATE TABLE IF NOT EXISTS password_reset_tokens (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at TIMESTAMP NOT NULL,
                used_at TIMESTAMP NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_password_reset_token_hash (token_hash),
                INDEX idx_password_reset_user (user_id),
                CONSTRAINT fk_password_reset_user
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS email_change_requests (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                new_email VARCHAR(255) NOT NULL,
                token_hash CHAR(64) NOT NULL,
                expires_at TIMESTAMP NOT NULL,
                used_at TIMESTAMP NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_email_change_token_hash (token_hash),
                INDEX idx_email_change_user (user_id),
                CONSTRAINT fk_email_change_user
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
    ],
    '032' => [
        'requires' => '003',
        'sql' => [
            'CREATE TABLE IF NOT EXISTS trip_packing_items (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                trip_id INT UNSIGNED NOT NULL,
                label VARCHAR(120) NOT NULL,
                assignee_id INT UNSIGNED NULL,
                packed_at TIMESTAMP NULL,
                packed_by INT UNSIGNED NULL,
                created_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_packing_trip (trip_id),
                CONSTRAINT fk_packing_trip FOREIGN KEY (trip_id) REFERENCES trips(id) ON DELETE CASCADE,
                CONSTRAINT fk_packing_assignee FOREIGN KEY (assignee_id) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_packing_packed_by FOREIGN KEY (packed_by) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_packing_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
    ],
    '033' => [
        'requires' => '010',
        'sql' => [
            'CREATE TABLE IF NOT EXISTS login_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                method ENUM(\'password\', \'google\') NOT NULL,
                outcome ENUM(\'success\', \'wrong_password\', \'unverified\') NOT NULL,
                ip_address VARCHAR(45) NULL,
                ip_verified TINYINT(1) NOT NULL DEFAULT 0,
                user_agent VARCHAR(255) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_login_events_user (user_id, created_at),
                INDEX idx_login_events_created (created_at),
                CONSTRAINT fk_login_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS ip_locations (
                ip_address VARCHAR(45) NOT NULL PRIMARY KEY,
                city VARCHAR(100) NULL,
                region VARCHAR(100) NULL,
                country VARCHAR(100) NULL,
                country_code CHAR(2) NULL,
                looked_up_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ip_locations_looked_up (looked_up_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS funnel_daily (
                day DATE NOT NULL,
                event ENUM(\'landing_view\', \'demo_view\', \'signup\', \'email_verified\', \'first_trip\') NOT NULL,
                count INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (day, event)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
    ],
    '034' => [
        'requires' => '033',
        'sql' => [
            'CREATE TABLE IF NOT EXISTS audit_logs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                actor_id INT UNSIGNED NULL,
                actor_role VARCHAR(20) NULL,
                action VARCHAR(50) NOT NULL,
                target_type VARCHAR(30) NULL,
                target_id INT UNSIGNED NULL,
                trip_id INT UNSIGNED NULL,
                details VARCHAR(255) NULL,
                outcome ENUM(\'success\', \'denied\', \'failed\') NOT NULL DEFAULT \'success\',
                ip_address VARCHAR(45) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_audit_created (created_at),
                INDEX idx_audit_action (action, created_at),
                INDEX idx_audit_actor (actor_id, created_at),
                CONSTRAINT fk_audit_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'ALTER TABLE trip_reminders
                ADD COLUMN auto_key VARCHAR(60) NULL AFTER itinerary_item_id,
                ADD UNIQUE KEY uq_reminders_auto (user_id, auto_key)',
        ],
    ],
    '035' => [
        'requires' => '034',
        'sql' => [
            'CREATE TABLE IF NOT EXISTS pending_registrations (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                email VARCHAR(255) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                token_hash CHAR(64) NULL,
                token_expires_at DATETIME NULL,
                registration_ip VARCHAR(45) NULL,
                user_agent VARCHAR(255) NULL,
                send_count INT UNSIGNED NOT NULL DEFAULT 0,
                last_sent_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                verified_at DATETIME NULL,
                user_id INT UNSIGNED NULL,
                UNIQUE KEY uq_pending_email (email),
                UNIQUE KEY uq_pending_token (token_hash),
                INDEX idx_pending_created (verified_at, created_at),
                CONSTRAINT fk_pending_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'ALTER TABLE users
                ADD COLUMN registration_ip VARCHAR(45) NULL AFTER notify_email,
                ADD COLUMN last_login_ip VARCHAR(45) NULL AFTER registration_ip,
                ADD COLUMN last_login_at DATETIME NULL AFTER last_login_ip',
            'CREATE TABLE IF NOT EXISTS site_reviews (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                rating TINYINT UNSIGNED NOT NULL CHECK (rating BETWEEN 1 AND 5),
                comment VARCHAR(500) NULL,
                hidden_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_site_reviews_user (user_id),
                INDEX idx_site_reviews_visible (hidden_at, updated_at),
                CONSTRAINT fk_site_reviews_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS site_updates (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(120) NOT NULL,
                body VARCHAR(2000) NOT NULL,
                created_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_site_updates_created (created_at),
                CONSTRAINT fk_site_updates_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
    ],
    '036' => [
        'requires' => '035',
        'sql' => [
            'CREATE TABLE IF NOT EXISTS event_guests (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                trip_id INT UNSIGNED NOT NULL,
                name VARCHAR(100) NOT NULL,
                party_size TINYINT UNSIGNED NOT NULL DEFAULT 1,
                attending TINYINT UNSIGNED NULL,
                rsvp ENUM(\'pending\', \'going\', \'maybe\', \'declined\') NOT NULL DEFAULT \'pending\',
                guest_note VARCHAR(300) NULL,
                token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                responded_at DATETIME NULL,
                created_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_event_guests_token (token_hash),
                INDEX idx_event_guests_trip (trip_id, name),
                CONSTRAINT fk_event_guests_trip FOREIGN KEY (trip_id) REFERENCES trips(id) ON DELETE CASCADE,
                CONSTRAINT fk_event_guests_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            "ALTER TABLE trips ADD COLUMN kind ENUM('trip', 'event') NOT NULL DEFAULT 'trip' AFTER user_id",
        ],
    ],
];

function migrate_present(PDO $pdo, string $migration): bool
{
    foreach (MIGRATE_CHECKS[$migration] as $check) {
        if (count($check) === 1) {
            $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
            $stmt->execute(['t' => $check[0]]);
        } else {
            $stmt = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
            $stmt->execute(['t' => $check[0], 'c' => $check[1]]);
        }
        if ($stmt->fetchColumn() === false) {
            return false;
        }
    }
    return true;
}

$result = ['mode' => $apply ? 'apply' : 'check', 'present' => [], 'missing' => [], 'applied' => [], 'skipped' => [], 'errors' => []];
$pdo = null;
$locked = false;
try {
    $pdo = get_db_connection();
    $locked = (int) $pdo->query("SELECT GET_LOCK('travelease_migrate', 10)")->fetchColumn() === 1;
    if (!$locked) {
        http_response_code(409);
        exit('{"error":"Another migration run is in progress"}');
    }
    foreach (array_keys(MIGRATE_CHECKS) as $migration) {
        $present = migrate_present($pdo, $migration);
        if ($present) {
            $result['present'][] = $migration;
            continue;
        }
        if (!$apply || !isset(MIGRATE_APPLY[$migration])) {
            $result['missing'][] = $migration;
            continue;
        }
        $plan = MIGRATE_APPLY[$migration];
        if (!migrate_present($pdo, $plan['requires'])) {
            $result['missing'][] = $migration;
            $result['skipped'][] = $migration . ' (needs ' . $plan['requires'] . ' first)';
            continue;
        }
        try {
            foreach ($plan['sql'] as $sql) {
                $pdo->exec($sql);   // DDL commits on its own in MySQL
            }
            $result['applied'][] = $migration;
        } catch (PDOException $e) {
            $result['missing'][] = $migration;
            $result['errors'][] = $migration . ': database error ' . (int) ($e->errorInfo[1] ?? 0);
            error_log('TravelEase: migration ' . $migration . ' failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
            break;   // later migrations may depend on this one
        }
    }
    $result['not_checkable'] = ['014 (data-only update)'];
    if ($result['errors']) {
        http_response_code(500);
    }
    echo json_encode($result);
} catch (Throwable $e) {
    error_log('TravelEase: migration job failed (' . get_class($e) . ').');
    http_response_code(500);
    echo '{"error":"Migration job failed"}';
    if (PHP_SAPI === 'cli') { exit(1); }
} finally {
    if ($pdo !== null && $locked) {
        $pdo->query("SELECT RELEASE_LOCK('travelease_migrate')");
    }
}
