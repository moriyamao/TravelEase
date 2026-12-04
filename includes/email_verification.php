<?php
require_once __DIR__ . '/transactional_mail.php';
require_once __DIR__ . '/rate_limit.php';

function reserve_email_verification_resend(PDO $pdo, int $userId, string $ipAddress): bool
{
    $stmt = $pdo->prepare(
        'INSERT INTO email_verification_resend_limits (user_id, ip_address, last_sent_at)
         VALUES (:user_id, :ip_address, NULL)
         ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)'
    );
    $stmt->execute(['user_id' => $userId, 'ip_address' => $ipAddress]);

    $stmt = $pdo->prepare(
        'UPDATE email_verification_resend_limits
         SET last_sent_at = UTC_TIMESTAMP()
         WHERE user_id = :user_id AND ip_address = :ip_address
           AND (last_sent_at IS NULL OR last_sent_at <= UTC_TIMESTAMP() - INTERVAL 60 SECOND)'
    );
    $stmt->execute(['user_id' => $userId, 'ip_address' => $ipAddress]);

    return $stmt->rowCount() === 1;
}

function create_email_verification_token(PDO $pdo, int $userId): string
{
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);

    $stmt = $pdo->prepare('DELETE FROM email_verification_tokens WHERE expires_at <= UTC_TIMESTAMP()');
    $stmt->execute();

    $stmt = $pdo->prepare(
        'INSERT INTO email_verification_tokens (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR))'
    );
    $stmt->execute(['user_id' => $userId, 'token_hash' => $hash]);

    return $token;
}

function release_email_verification_resend(PDO $pdo, int $userId, string $ipAddress): void
{
    $stmt = $pdo->prepare(
        'UPDATE email_verification_resend_limits SET last_sent_at = NULL
         WHERE user_id = :user_id AND ip_address = :ip_address'
    );
    $stmt->execute(['user_id' => $userId, 'ip_address' => $ipAddress]);
}

/**
 * Sends a new verification link to an unverified account, within the same
 * limits as the resend page: one send per 60 seconds per account and address,
 * and at most three accepted sends per account per hour. Refused or failed
 * attempts give their reservations back. Callers show one generic message
 * whatever happens here, so no outcome reveals whether an account exists.
 */
function request_email_verification_resend(PDO $pdo, array $user): void
{
    if (($user['email_verified_at'] ?? null) !== null) {
        return;
    }
    $key = rate_limit_key('resend_user', (string) $user['id']);
    $window = null;
    try {
        if (rate_limit_reserve($pdo, $key, 3, 3600, $window) === 0) {
            $ipAddress = client_ip() ?? '0.0.0.0';
            if (!reserve_email_verification_resend($pdo, (int) $user['id'], $ipAddress)) {
                rate_limit_refund($pdo, $key, $window);
            } elseif (!send_email_verification($pdo, (int) $user['id'], $user['email'], $user['name'])) {
                release_email_verification_resend($pdo, (int) $user['id'], $ipAddress);
                rate_limit_refund($pdo, $key, $window);
            }
        }
    } catch (PDOException $e) {
        error_log('TravelEase: verification resend unavailable (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    }
}

/**
 * Sends the verification link through Brevo's HTTPS API (Render blocks
 * outbound SMTP). Returns true only when Brevo accepts the message.
 * Links always use the configured APP_URL, never the request's Host
 * header, so a forged Host cannot redirect a token elsewhere.
 */
function send_email_verification(PDO $pdo, int $userId, string $email, string $name): bool
{
    $config = transactional_mail_config();
    if ($config === null) {
        error_log('TravelEase: verification email not sent; APP_URL, BREVO_API_KEY or MAIL_FROM_EMAIL is missing or invalid.');
        return false;
    }
    $baseUrl = $config['base_url'];

    $token = create_email_verification_token($pdo, $userId);
    $link = $baseUrl . '/auth/verify_email.php?token=' . urlencode($token);
    $result = send_transactional_email($email, $name, 'Verify your TravelEase email address',
        "Hello {$name},\n\nPlease verify your TravelEase account by opening this link:\n{$link}\n\nThis link expires in 24 hours and can only be used once.\n");
    if ($result !== 'sent') {
        // Don't leave a usable token behind for an email that never went out.
        $stmt = $pdo->prepare('DELETE FROM email_verification_tokens WHERE token_hash = :token_hash');
        $stmt->execute(['token_hash' => hash('sha256', $token)]);
        return false;
    }
    return true;
}
