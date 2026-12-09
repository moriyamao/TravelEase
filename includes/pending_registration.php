<?php
/**
 * Pending sign-ups (migration 035). An email/password sign-up is stored in
 * pending_registrations, not in users, until its email link is opened. Fake
 * or mistyped addresses therefore never become accounts, and unverified
 * rows are deleted after 48 hours. Administrators can review the pending
 * list (admin/pending.php).
 */
require_once __DIR__ . '/transactional_mail.php';
require_once __DIR__ . '/signin_history.php';

const PENDING_REGISTRATION_TTL_HOURS = 48;
const PENDING_LINK_TTL_HOURS = 24;
const PENDING_RESEND_SECONDS = 60;

function pending_registration_cleanup(PDO $pdo): void
{
    $pdo->exec('DELETE FROM pending_registrations WHERE verified_at IS NULL AND created_at < UTC_TIMESTAMP() - INTERVAL ' . PENDING_REGISTRATION_TTL_HOURS . ' HOUR LIMIT 200');
    $pdo->exec('DELETE FROM pending_registrations WHERE verified_at IS NOT NULL AND verified_at < UTC_TIMESTAMP() - INTERVAL 7 DAY LIMIT 200');
}

function pending_registration_find(PDO $pdo, string $email): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM pending_registrations WHERE email = :email AND verified_at IS NULL LIMIT 1');
    $stmt->execute(['email' => $email]);
    return $stmt->fetch() ?: null;
}

/**
 * Saves (or refreshes) a pending sign-up and emails a new link, at most once
 * per 60 seconds per address. The newest form wins: name and password are
 * replaced on each sign-up. Returns 'sent', 'cooldown' or 'failed'.
 */
function pending_registration_save(PDO $pdo, string $name, string $email, string $passwordHash): string
{
    pending_registration_cleanup($pdo);
    $ip = reported_client_ip()['ip'];
    $agent = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $stmt = $pdo->prepare(
        'INSERT INTO pending_registrations (name, email, password_hash, registration_ip, user_agent)
         VALUES (:name, :email, :hash, :ip, :agent)
         ON DUPLICATE KEY UPDATE
            name = IF(verified_at IS NULL, VALUES(name), name),
            password_hash = IF(verified_at IS NULL, VALUES(password_hash), password_hash),
            registration_ip = IF(verified_at IS NULL, VALUES(registration_ip), registration_ip),
            user_agent = IF(verified_at IS NULL, VALUES(user_agent), user_agent)'
    );
    $stmt->execute(['name' => $name, 'email' => $email, 'hash' => $passwordHash, 'ip' => $ip, 'agent' => $agent !== '' ? $agent : null]);
    return pending_registration_send($pdo, $email);
}

/** Emails a new verification link for an unverified pending sign-up. */
function pending_registration_send(PDO $pdo, string $email): string
{
    $config = transactional_mail_config();
    if ($config === null) {
        error_log('TravelEase: verification email not sent; mail settings are missing.');
        return 'failed';
    }
    $token = bin2hex(random_bytes(32));
    // Claim the send slot and store the new token in one statement, so two
    // quick requests cannot both send.
    $stmt = $pdo->prepare(
        'UPDATE pending_registrations
         SET token_hash = :hash, token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . PENDING_LINK_TTL_HOURS . ' HOUR),
             last_sent_at = UTC_TIMESTAMP(), send_count = send_count + 1
         WHERE email = :email AND verified_at IS NULL
           AND (last_sent_at IS NULL OR last_sent_at <= UTC_TIMESTAMP() - INTERVAL ' . PENDING_RESEND_SECONDS . ' SECOND)'
    );
    $stmt->execute(['hash' => hash('sha256', $token), 'email' => $email]);
    if ($stmt->rowCount() !== 1) {
        return 'cooldown';
    }
    $row = pending_registration_find($pdo, $email);
    $link = $config['base_url'] . '/auth/verify_email.php?token=' . urlencode($token);
    $result = send_transactional_email($email, (string) $row['name'], 'Verify your TravelEase email address',
        "Hello {$row['name']},\n\nPlease verify your TravelEase account by opening this link:\n{$link}\n\n"
        . "This link expires in " . PENDING_LINK_TTL_HOURS . " hours and can only be used once. Your account is created when you open it.\n"
        . "If you did not sign up, ignore this email and nothing will be created.\n");
    if ($result !== 'sent') {
        // No usable link for an email that never went out; allow a retry at once.
        $stmt = $pdo->prepare('UPDATE pending_registrations SET token_hash = NULL, token_expires_at = NULL, last_sent_at = NULL WHERE email = :email AND verified_at IS NULL');
        $stmt->execute(['email' => $email]);
        return 'failed';
    }
    return 'sent';
}

/**
 * Opens a verification link. Returns ['status' => 'created'|'already'|'exists'|'invalid', 'user_id' => ?int].
 * 'created': the account was created now; 'already': the link was opened
 * before (for example by a mail scanner) and the account exists; 'exists':
 * the email got an account another way in the meantime (Google sign-in).
 */
function pending_registration_verify(PDO $pdo, string $token): array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return ['status' => 'invalid', 'user_id' => null];
    }
    $hash = hash('sha256', $token);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM pending_registrations WHERE token_hash = :hash LIMIT 1 FOR UPDATE');
        $stmt->execute(['hash' => $hash]);
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->rollBack();
            return ['status' => 'invalid', 'user_id' => null];
        }
        if ($row['verified_at'] !== null) {
            $pdo->rollBack();
            return ['status' => 'already', 'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null];
        }
        $stmt = $pdo->prepare('SELECT token_expires_at > UTC_TIMESTAMP() FROM pending_registrations WHERE id = :id');
        $stmt->execute(['id' => $row['id']]);
        if ((int) $stmt->fetchColumn() !== 1) {
            $pdo->rollBack();
            return ['status' => 'invalid', 'user_id' => null];
        }
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1 FOR UPDATE');
        $stmt->execute(['email' => $row['email']]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false) {
            $stmt = $pdo->prepare('UPDATE pending_registrations SET verified_at = UTC_TIMESTAMP(), user_id = :uid WHERE id = :id');
            $stmt->execute(['uid' => $existing, 'id' => $row['id']]);
            $pdo->commit();
            return ['status' => 'exists', 'user_id' => (int) $existing];
        }
        $stmt = $pdo->prepare(
            "INSERT INTO users (name, email, password_hash, email_verified_at, role, registration_ip)
             VALUES (:name, :email, :hash, UTC_TIMESTAMP(), 'customer', :ip)"
        );
        $stmt->execute(['name' => $row['name'], 'email' => $row['email'], 'hash' => $row['password_hash'], 'ip' => $row['registration_ip']]);
        $userId = (int) $pdo->lastInsertId();
        // Keep the row (without the password hash) a few days so a second
        // open of the link can say "already verified"; cleanup removes it.
        $stmt = $pdo->prepare("UPDATE pending_registrations SET verified_at = UTC_TIMESTAMP(), user_id = :uid, password_hash = '' WHERE id = :id");
        $stmt->execute(['uid' => $userId, 'id' => $row['id']]);
        $pdo->commit();
        return ['status' => 'created', 'user_id' => $userId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Sign-up attempt with an address that already has a verified account: tell
 * the owner instead of creating anything. Best effort; the sign-up limits
 * (3 per address per hour) also cap these emails.
 */
function send_account_exists_notice(string $email, string $name, bool $hasPassword): void
{
    $config = transactional_mail_config();
    if ($config === null) {
        return;
    }
    $how = $hasPassword
        ? "Sign in with your email and password:\n{$config['base_url']}/auth/login.php\n\nForgot your password? Reset it here:\n{$config['base_url']}/auth/forgot_password.php\n"
        : "Your account uses Google sign-in. Open the sign-in page and choose \"Continue with Google\":\n{$config['base_url']}/auth/login.php\n";
    send_transactional_email($email, $name, 'You already have a TravelEase account',
        "Hello {$name},\n\nSomeone (probably you) tried to create a TravelEase account with this email address, but you already have one, so no new account was made.\n\n"
        . $how . "\nIf this wasn't you, you can ignore this email. Your account has not changed.\n", 5);
}

