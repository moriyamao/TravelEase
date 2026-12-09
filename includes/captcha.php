<?php
/**
 * CAPTCHA for the public forms (sign-up, sign-in after failed attempts,
 * forgot password, resend verification). Keeps bots and scripted sign-ups
 * from filling the database.
 *
 * Uses Cloudflare Turnstile when TURNSTILE_SITE_KEY and TURNSTILE_SECRET_KEY
 * are set. Without them, a built-in arithmetic challenge is used, so the
 * forms are never left unprotected. The answer lives only in the session
 * and every challenge works once.
 */
require_once __DIR__ . '/rate_limit.php';

function captcha_mode(): string
{
    return (getenv('TURNSTILE_SITE_KEY') ?: '') !== '' && (getenv('TURNSTILE_SECRET_KEY') ?: '') !== '' ? 'turnstile' : 'builtin';
}

/** A new built-in challenge for $form; returns the question text. */
function captcha_new_question(string $form): string
{
    $a = random_int(2, 9);
    $b = random_int(1, 9);
    $plus = random_int(0, 1) === 1 || $a <= $b;
    $_SESSION['captcha'][$form] = ['answer' => (string) ($plus ? $a + $b : $a - $b), 'at' => time()];
    return 'What is ' . $a . ($plus ? ' plus ' : ' minus ') . $b . '?';
}

/** HTML for the CAPTCHA inside a form. */
function captcha_field(string $form): string
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    if (captcha_mode() === 'turnstile') {
        return '<div class="captcha-box"><div class="cf-turnstile" data-sitekey="' . $h(getenv('TURNSTILE_SITE_KEY')) . '" data-theme="light"></div></div>'
            . '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
    }
    $question = captcha_new_question($form);
    return '<div class="captcha-box">'
        . '<label for="captcha_answer">Security check: ' . $h($question) . '</label>'
        . '<input type="text" id="captcha_answer" name="captcha_answer" inputmode="numeric" autocomplete="off" required maxlength="3"'
        . ' pattern="-?[0-9]{1,2}" data-pattern-message="Enter the answer as a number." data-label="Security check"'
        . ' data-hint="This keeps automated sign-ups out.">'
        . '</div>';
}

/** True when the CAPTCHA sent with this request was solved. Each challenge works once. */
function captcha_verify(string $form): bool
{
    if (captcha_mode() === 'turnstile') {
        $token = is_string($_POST['cf-turnstile-response'] ?? null) ? $_POST['cf-turnstile-response'] : '';
        if ($token === '' || strlen($token) > 2048) {
            return false;
        }
        $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
        $override = getenv('TURNSTILE_VERIFY_URL') ?: '';
        if ($override !== '') {
            // Test-only: a local stub under the PHP CLI or built-in server.
            $parts = parse_url($override);
            if (!is_array($parts) || !in_array(PHP_SAPI, ['cli', 'cli-server'], true)
                || ($parts['scheme'] ?? '') !== 'http' || !in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
                return false;
            }
            $url = $override;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_POSTFIELDS => http_build_query(array_filter([
                'secret' => getenv('TURNSTILE_SECRET_KEY'), 'response' => $token, 'remoteip' => client_ip(),
            ])),
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            error_log('TravelEase: CAPTCHA verification unavailable (HTTP ' . (int) $code . ').');
            return false;
        }
        $data = json_decode((string) $body, true);
        return is_array($data) && ($data['success'] ?? false) === true;
    }
    $saved = $_SESSION['captcha'][$form] ?? null;
    unset($_SESSION['captcha'][$form]);   // one try per challenge
    $given = is_string($_POST['captcha_answer'] ?? null) ? trim($_POST['captcha_answer']) : '';
    return is_array($saved) && time() - (int) $saved['at'] <= 1800
        && $given !== '' && hash_equals((string) $saved['answer'], $given);
}

const CAPTCHA_ERROR = 'Please complete the security check.';
