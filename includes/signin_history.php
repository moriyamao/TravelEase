<?php
/**
 * Sign-in history (migration 033): each password or Google sign-in attempt
 * for an existing account is recorded with the time, the visitor's IP
 * address, the browser, and the outcome. Attempts for unknown emails are
 * not recorded (no typed email is stored). Events are kept 90 days.
 *
 * IP addresses: when CLIENT_IP_SOURCE gives a trustworthy address (see
 * client_ip()), it is stored as verified. On Render it cannot be verified,
 * so the address the proxy reports in X-Forwarded-For is stored as
 * "reported": fine for a history list, never used for blocking.
 *
 * Locations come from ipapi.co (HTTPS, no key, about 1,000 lookups a day),
 * looked up only when a history page is viewed, at most 10 new addresses per
 * view, and cached for 30 days. Only city, region and country are kept.
 * Private and local addresses are never sent.
 */
require_once __DIR__ . '/rate_limit.php';

const LOGIN_EVENT_RETENTION_DAYS = 90;
const IP_LOCATION_CACHE_DAYS = 30;
const IP_LOOKUPS_PER_VIEW = 10;

/** @return array{ip: ?string, verified: bool} */
function reported_client_ip(): array
{
    $trusted = client_ip();
    if ($trusted !== null) {
        return ['ip' => $trusted, 'verified' => true];
    }
    foreach (explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')) as $hop) {
        $hop = trim($hop);
        if (filter_var($hop, FILTER_VALIDATE_IP)) {
            return ['ip' => $hop, 'verified' => false];   // left-most: the original client, as reported
        }
    }
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return ['ip' => filter_var($remote, FILTER_VALIDATE_IP) ? $remote : null, 'verified' => false];
}

/** Records one sign-in attempt. Never throws: sign-in must work even if this fails. */
function record_login_event(PDO $pdo, int $userId, string $method, string $outcome): void
{
    try {
        $ip = reported_client_ip();
        $agent = mb_substr(preg_replace('/[\x00-\x1f\x7f]/', '', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255);
        $stmt = $pdo->prepare(
            'INSERT INTO login_events (user_id, method, outcome, ip_address, ip_verified, user_agent)
             VALUES (:user_id, :method, :outcome, :ip, :verified, :agent)'
        );
        $stmt->execute(['user_id' => $userId, 'method' => $method, 'outcome' => $outcome,
            'ip' => $ip['ip'], 'verified' => $ip['verified'] ? 1 : 0, 'agent' => $agent !== '' ? $agent : null]);
        $pdo->exec('DELETE FROM login_events WHERE created_at < UTC_TIMESTAMP() - INTERVAL ' . LOGIN_EVENT_RETENTION_DAYS . ' DAY LIMIT 200');
    } catch (Throwable $e) {
        error_log('TravelEase: sign-in event not recorded (' . get_class($e) . ').');
    }
}

function list_login_events(PDO $pdo, int $userId, int $limit = 20): array
{
    $stmt = $pdo->prepare(
        'SELECT id, method, outcome, ip_address, ip_verified, user_agent, created_at
         FROM login_events WHERE user_id = :user_id
         ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(200, $limit))
    );
    $stmt->execute(['user_id' => $userId]);
    return $stmt->fetchAll();
}

function ip_is_public(?string $ip): bool
{
    return $ip !== null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Locations for the given IP addresses: [ip => "City, Region, Country"].
 * Cached rows are used; up to IP_LOOKUPS_PER_VIEW missing public addresses
 * are looked up. Unknown or failed lookups map to null.
 */
function ip_locations(PDO $pdo, array $ips): array
{
    $ips = array_values(array_unique(array_filter($ips, 'ip_is_public')));
    $out = [];
    if (!$ips) {
        return $out;
    }
    try {
        $placeholders = implode(',', array_fill(0, count($ips), '?'));
        $stmt = $pdo->prepare(
            'SELECT ip_address, city, region, country FROM ip_locations
             WHERE ip_address IN (' . $placeholders . ') AND looked_up_at > UTC_TIMESTAMP() - INTERVAL ' . IP_LOCATION_CACHE_DAYS . ' DAY'
        );
        $stmt->execute($ips);
        foreach ($stmt->fetchAll() as $row) {
            $out[$row['ip_address']] = ip_location_label($row);
        }
        $lookups = 0;
        foreach ($ips as $ip) {
            if (array_key_exists($ip, $out) || $lookups >= IP_LOOKUPS_PER_VIEW) {
                continue;
            }
            $lookups++;
            $row = ip_location_lookup($ip);
            // Failures are cached too (all nulls), so one bad address is not retried on every view.
            $stmt = $pdo->prepare(
                'INSERT INTO ip_locations (ip_address, city, region, country, country_code, looked_up_at)
                 VALUES (:ip, :city, :region, :country, :code, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE city = VALUES(city), region = VALUES(region), country = VALUES(country),
                     country_code = VALUES(country_code), looked_up_at = VALUES(looked_up_at)'
            );
            $stmt->execute(['ip' => $ip] + $row);
            $out[$ip] = ip_location_label($row);
        }
        $pdo->exec('DELETE FROM ip_locations WHERE looked_up_at < UTC_TIMESTAMP() - INTERVAL ' . IP_LOCATION_CACHE_DAYS . ' DAY LIMIT 200');
    } catch (Throwable $e) {
        error_log('TravelEase: IP locations unavailable (' . get_class($e) . ').');
    }
    return $out;
}

function ip_location_label(array $row): ?string
{
    $parts = array_values(array_unique(array_filter([$row['city'] ?? null, $row['region'] ?? null, $row['country'] ?? null])));
    return $parts ? implode(', ', $parts) : null;
}

/** @return array{city: ?string, region: ?string, country: ?string, code: ?string} */
function ip_location_lookup(string $ip): array
{
    $empty = ['city' => null, 'region' => null, 'country' => null, 'code' => null];
    $base = getenv('GEOIP_API_URL') ?: 'https://ipapi.co';
    // A local HTTP stub is accepted only for development tests, like the other providers.
    $local = in_array(PHP_SAPI, ['cli', 'cli-server'], true) && getenv('APP_ENV') === 'development'
        && preg_match('#^http://127\.0\.0\.1:[0-9]{2,5}$#D', $base) === 1;
    if ($base !== 'https://ipapi.co' && !$local) {
        return $empty;
    }
    $ch = curl_init(rtrim($base, '/') . '/' . rawurlencode($ip) . '/json/');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'TravelEase/1.0',
        CURLOPT_PROTOCOLS => $local ? CURLPROTO_HTTP : CURLPROTO_HTTPS]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $data = is_string($body) && $status === 200 ? json_decode($body, true) : null;
    if (!is_array($data) || !empty($data['error'])) {
        return $empty;
    }
    $clean = fn($v, $len) => is_string($v) && $v !== '' ? mb_substr(preg_replace('/[\x00-\x1f\x7f]/', '', $v), 0, $len) : null;
    $code = $clean($data['country_code'] ?? null, 2);
    return ['city' => $clean($data['city'] ?? null, 100), 'region' => $clean($data['region'] ?? null, 100),
        'country' => $clean($data['country_name'] ?? null, 100),
        'code' => $code !== null && preg_match('/^[A-Z]{2}$/', $code) ? $code : null];
}

/** "Chrome on Windows" style summary of a user agent (best effort). */
function device_summary(?string $agent): string
{
    if ($agent === null || $agent === '') {
        return 'Unknown device';
    }
    $browser = 'Browser';
    foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox/' => 'Firefox',
              'CriOS' => 'Chrome', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'] as $needle => $name) {
        if (str_contains($agent, $needle)) { $browser = $name; break; }
    }
    $os = 'unknown system';
    foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows',
              'Mac OS X' => 'macOS', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux'] as $needle => $name) {
        if (str_contains($agent, $needle)) { $os = $name; break; }
    }
    return $browser . ' on ' . $os;
}

/** Text for an IP address's place, for display. */
function ip_place_text(?string $ip, array $locations): string
{
    if ($ip === null) {
        return 'Unknown location';
    }
    if (!ip_is_public($ip)) {
        return 'This computer or a local network';
    }
    return $locations[$ip] ?? 'Location unavailable';
}

/** Stores the latest successful sign-in time and IP on the account (migration 035). */
function record_last_login(PDO $pdo, int $userId): void
{
    try {
        $stmt = $pdo->prepare('UPDATE users SET last_login_ip = :ip, last_login_at = UTC_TIMESTAMP() WHERE id = :id');
        $stmt->execute(['ip' => reported_client_ip()['ip'], 'id' => $userId]);
    } catch (PDOException $e) {
        error_log('TravelEase: last sign-in not recorded (database code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    }
}

