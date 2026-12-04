<?php
/**
 * Password reset, password change and confirmed email change.
 *
 * Tokens are 32 random bytes sent only in the email; the database keeps
 * their SHA-256 hash (migration 031). Reset links last 60 minutes and email
 * change links 24 hours, and each works once. Pages that call these show one
 * generic message where an outcome would reveal whether an account exists.
 */
require_once __DIR__ . '/transactional_mail.php';
require_once __DIR__ . '/rate_limit.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/auth.php';

const PASSWORD_RESET_TTL_MINUTES = 60;
const EMAIL_CHANGE_TTL_HOURS = 24;

function account_token_pair(): array
{
    $token = bin2hex(random_bytes(32));
    return [$token, hash('sha256', $token)];
}

function account_token_hash(string $token): ?string
{
    return preg_match('/^[a-f0-9]{64}$/D', $token) === 1 ? hash('sha256', $token) : null;
}

/**
 * Emails a reset link when the address belongs to an account. Limits: 10
 * requests per IP address and 3 per email address per hour, and one email per
 * account per minute. Accounts without a password (Google sign-in) can use
 * this to add one. Returns nothing: the caller always shows the same message.
 */
function request_password_reset(PDO $pdo, string $email): void
{
    try {
        $wait = max(
            rate_limit_reserve($pdo, rate_limit_ip_key('reset_ip'), 10, 3600),
            rate_limit_reserve($pdo, rate_limit_key('reset_email', $email), 3, 3600)
        );
        if ($wait > 0) {
            return;
        }
        $stmt = $pdo->prepare('SELECT id, name, email FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();
        if (!$user) {
            return;
        }
        $cooldownKey = rate_limit_key('reset_user', (string) $user['id']);
        $cooldownWindow = null;
        if (rate_limit_reserve($pdo, $cooldownKey, 1, 60, $cooldownWindow) > 0) {
            return;
        }
        $config = transactional_mail_config();
        if ($config === null) {
            error_log('TravelEase: password reset email not sent; mail settings are missing or invalid.');
            rate_limit_refund($pdo, $cooldownKey, $cooldownWindow);
            return;
        }

        [$token, $hash] = account_token_pair();
        // A new link replaces any earlier unused one.
        $stmt = $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = :user_id OR expires_at <= UTC_TIMESTAMP()');
        $stmt->execute(['user_id' => $user['id']]);
        $stmt = $pdo->prepare(
            'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at)
             VALUES (:user_id, :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . PASSWORD_RESET_TTL_MINUTES . ' MINUTE))'
        );
        $stmt->execute(['user_id' => $user['id'], 'token_hash' => $hash]);

        $link = $config['base_url'] . '/auth/reset_password.php?token=' . $token;
        $result = send_transactional_email($user['email'], $user['name'], 'Reset your TravelEase password',
            "Hello {$user['name']},\n\nSomeone asked to reset the password for your TravelEase account. To choose a new password, open this link:\n{$link}\n\nThe link expires in " . PASSWORD_RESET_TTL_MINUTES . " minutes and works once. If you didn't ask for this, ignore this email; your password stays the same.\n");
        if ($result !== 'sent') {
            $stmt = $pdo->prepare('DELETE FROM password_reset_tokens WHERE token_hash = :token_hash');
            $stmt->execute(['token_hash' => $hash]);
            rate_limit_refund($pdo, $cooldownKey, $cooldownWindow);
        }
    } catch (PDOException $e) {
        error_log('TravelEase: password reset request failed (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    }
}

/** The account a usable reset token belongs to, or null. */
function find_password_reset(PDO $pdo, string $token): ?array
{
    $hash = account_token_hash($token);
    if ($hash === null) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT u.id, u.name, u.email
         FROM password_reset_tokens t JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = :token_hash AND t.used_at IS NULL AND t.expires_at > UTC_TIMESTAMP()
         LIMIT 1'
    );
    $stmt->execute(['token_hash' => $hash]);
    return $stmt->fetch() ?: null;
}

/**
 * Sets the new password if the token is still usable, and uses the token up.
 * Opening the link proves the person controls the inbox, so an unverified
 * address becomes verified. Other sessions of the account end on their next
 * request (see sync_current_user_session()). Returns the account or null.
 */
function complete_password_reset(PDO $pdo, string $token, string $newPassword): ?array
{
    $hash = account_token_hash($token);
    if ($hash === null) {
        return null;
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT t.id AS token_id, u.id, u.name, u.email
             FROM password_reset_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :token_hash AND t.used_at IS NULL AND t.expires_at > UTC_TIMESTAMP()
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute(['token_hash' => $hash]);
        $user = $stmt->fetch();
        if (!$user) {
            $pdo->rollBack();
            return null;
        }
        $stmt = $pdo->prepare(
            'UPDATE users SET password_hash = :password_hash,
                    email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP())
             WHERE id = :id'
        );
        $stmt->execute(['password_hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $user['id']]);
        $stmt = $pdo->prepare('UPDATE password_reset_tokens SET used_at = UTC_TIMESTAMP() WHERE id = :id');
        $stmt->execute(['id' => $user['token_id']]);
        $stmt = $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = :user_id AND id <> :id');
        $stmt->execute(['user_id' => $user['id'], 'id' => $user['token_id']]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    send_password_changed_notice($user['email'], $user['name']);
    return $user;
}

function send_password_changed_notice(string $email, string $name): void
{
    send_transactional_email($email, $name, 'Your TravelEase password was changed',
        "Hello {$name},\n\nThe password for your TravelEase account was just changed, and other signed-in devices were signed out.\n\nIf this wasn't you, reset your password right away from the sign-in page (\"Forgot password?\") and contact TravelEase support.\n", 5);
}

/**
 * Starts an email change: the new address gets a confirmation link, and the
 * account keeps its current email until the link is opened. At most 5
 * requests per account per hour. Returns 'sent', 'taken', 'limited' or
 * 'failed'.
 */
function request_email_change(PDO $pdo, int $userId, string $name, string $newEmail): string
{
    $limitKey = rate_limit_key('email_change_user', (string) $userId);
    $window = null;
    if (rate_limit_reserve($pdo, $limitKey, 5, 3600, $window) > 0) {
        return 'limited';
    }
    $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = :email AND id <> :id LIMIT 1');
    $stmt->execute(['email' => $newEmail, 'id' => $userId]);
    if ($stmt->fetchColumn() !== false) {
        return 'taken';
    }
    $config = transactional_mail_config();
    if ($config === null) {
        error_log('TravelEase: email change link not sent; mail settings are missing or invalid.');
        rate_limit_refund($pdo, $limitKey, $window);
        return 'failed';
    }
    [$token, $hash] = account_token_pair();
    $stmt = $pdo->prepare('DELETE FROM email_change_requests WHERE user_id = :user_id OR expires_at <= UTC_TIMESTAMP()');
    $stmt->execute(['user_id' => $userId]);
    $stmt = $pdo->prepare(
        'INSERT INTO email_change_requests (user_id, new_email, token_hash, expires_at)
         VALUES (:user_id, :new_email, :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . EMAIL_CHANGE_TTL_HOURS . ' HOUR))'
    );
    $stmt->execute(['user_id' => $userId, 'new_email' => $newEmail, 'token_hash' => $hash]);

    $link = $config['base_url'] . '/auth/confirm_email_change.php?token=' . $token;
    $result = send_transactional_email($newEmail, $name, 'Confirm your new TravelEase email',
        "Hello {$name},\n\nTo use this address for your TravelEase account, open this link and press Confirm:\n{$link}\n\nThe link expires in " . EMAIL_CHANGE_TTL_HOURS . " hours and works once. Until then your account keeps its current email. If you didn't ask for this, ignore this email.\n");
    if ($result !== 'sent') {
        $stmt = $pdo->prepare('DELETE FROM email_change_requests WHERE token_hash = :token_hash');
        $stmt->execute(['token_hash' => $hash]);
        rate_limit_refund($pdo, $limitKey, $window);
        return 'failed';
    }
    return 'sent';
}

/** The pending, unexpired email change for an account, or null. */
function pending_email_change(PDO $pdo, int $userId): ?string
{
    $stmt = $pdo->prepare(
        'SELECT new_email FROM email_change_requests
         WHERE user_id = :user_id AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute(['user_id' => $userId]);
    $email = $stmt->fetchColumn();
    return $email === false ? null : (string) $email;
}

/** The new address a usable email change token would set, or null. */
function find_email_change(PDO $pdo, string $token): ?string
{
    $hash = account_token_hash($token);
    if ($hash === null) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT new_email FROM email_change_requests
         WHERE token_hash = :token_hash AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() LIMIT 1'
    );
    $stmt->execute(['token_hash' => $hash]);
    $email = $stmt->fetchColumn();
    return $email === false ? null : (string) $email;
}

/**
 * Applies a confirmed email change. Returns ['status' => 'changed'|'invalid'|'taken', ...].
 * The old address is told about the change.
 */
function confirm_email_change(PDO $pdo, string $token): array
{
    $hash = account_token_hash($token);
    if ($hash === null) {
        return ['status' => 'invalid'];
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT r.id AS request_id, r.new_email, u.id, u.name, u.email
             FROM email_change_requests r JOIN users u ON u.id = r.user_id
             WHERE r.token_hash = :token_hash AND r.used_at IS NULL AND r.expires_at > UTC_TIMESTAMP()
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute(['token_hash' => $hash]);
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->rollBack();
            return ['status' => 'invalid'];
        }
        $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = :email AND id <> :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['email' => $row['new_email'], 'id' => $row['id']]);
        if ($stmt->fetchColumn() !== false) {
            $pdo->rollBack();
            return ['status' => 'taken'];
        }
        $stmt = $pdo->prepare('UPDATE users SET email = :email, email_verified_at = UTC_TIMESTAMP() WHERE id = :id');
        $stmt->execute(['email' => $row['new_email'], 'id' => $row['id']]);
        $stmt = $pdo->prepare('UPDATE email_change_requests SET used_at = UTC_TIMESTAMP() WHERE id = :id');
        $stmt->execute(['id' => $row['request_id']]);
        $stmt = $pdo->prepare('DELETE FROM email_change_requests WHERE user_id = :user_id AND id <> :id');
        $stmt->execute(['user_id' => $row['id'], 'id' => $row['request_id']]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {   // taken by a sign-up in the meantime
            return ['status' => 'taken'];
        }
        throw $e;
    }
    send_transactional_email($row['email'], $row['name'], 'Your TravelEase email was changed',
        "Hello {$row['name']},\n\nYour TravelEase account now uses {$row['new_email']} instead of this address.\n\nIf this wasn't you, contact TravelEase support right away.\n", 5);
    return ['status' => 'changed', 'user_id' => (int) $row['id'], 'new_email' => $row['new_email']];
}
