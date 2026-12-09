<?php
/**
 * Server-side validation helpers.
 * Client-side validation (in the HTML forms) is for usability only —
 * these are the checks that actually matter (§14 — Input Validation).
 */

const NAME_MIN_LENGTH = 2;
const NAME_MAX_LENGTH = 60;
const PASSWORD_MIN_LENGTH = 8;
const PASSWORD_MAX_BYTES = 72; // bcrypt ignores anything after 72 bytes

/**
 * Full name for a new password account. The sign-up form checks the same
 * rules live (assets/js/form-validation.js, data-rule="name").
 */
function validate_name(string $name): ?string
{
    $name = trim($name);

    if ($name === '') {
        return 'Full name is required.';
    }
    if (mb_strlen($name) < NAME_MIN_LENGTH) {
        return 'Full name must be at least ' . NAME_MIN_LENGTH . ' characters.';
    }
    if (mb_strlen($name) > NAME_MAX_LENGTH) {
        return 'Full name must be ' . NAME_MAX_LENGTH . ' characters or fewer.';
    }
    if (!preg_match("/^[\\p{L}\\p{M}][\\p{L}\\p{M} .'\\-]*$/u", $name)) {
        return 'Full name can only use letters, spaces, periods, apostrophes and hyphens.';
    }
    return null;
}

/**
 * Normalizes an email address for storage and lookup.
 * Lowercasing avoids case-variant duplicate accounts and keeps future
 * Google-provided emails directly comparable to stored ones.
 */
function normalize_email(string $email): string
{
    return mb_strtolower(trim($email));
}

/** Fewest characters allowed before the @ in a new email address. */
const EMAIL_MIN_LOCAL_LENGTH = 3;

/**
 * $newAddress: true when the address is being registered or changed to; it
 * must then have at least EMAIL_MIN_LOCAL_LENGTH characters before the @
 * (a@gmail.com is refused). Existing accounts can still sign in and reset.
 */
function validate_email_format(string $email, bool $newAddress = false): ?string
{
    $email = trim($email);

    if ($email === '') {
        return 'Email is required.';
    }
    if (mb_strlen($email) > 254) {
        return 'Email must be 254 characters or fewer.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'Please enter a valid email address.';
    }
    if ($newAddress && mb_strlen(strstr($email, '@', true)) < EMAIL_MIN_LOCAL_LENGTH) {
        return 'Use at least ' . EMAIL_MIN_LOCAL_LENGTH . ' characters before the @ in your email address.';
    }
    if ($suggestion = email_typo_suggestion($email)) {
        return 'Check your email address. Did you mean ' . $suggestion . '?';
    }
    return null;
}

/**
 * Common misspellings of big email providers (a live sign-up went to
 * "gmail.con", a real domain that is not Gmail). Returns the corrected
 * address, or null. The sign-up form shows the same hint live
 * (assets/js/form-validation.js, data-email-typo).
 */
const EMAIL_DOMAIN_TYPOS = [
    'gmail.co' => 'gmail.com', 'gmail.cm' => 'gmail.com', 'gmail.om' => 'gmail.com', 'gmail.comm' => 'gmail.com',
    'gmial.com' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gamil.com' => 'gmail.com', 'gmal.com' => 'gmail.com',
    'gmaill.com' => 'gmail.com', 'gnail.com' => 'gmail.com', 'gmali.com' => 'gmail.com', 'gimail.com' => 'gmail.com',
    'yaho.com' => 'yahoo.com', 'yahooo.com' => 'yahoo.com', 'yahoo.cm' => 'yahoo.com',
    'hotmial.com' => 'hotmail.com', 'hotmal.com' => 'hotmail.com', 'hotmail.co' => 'hotmail.com', 'hotmai.com' => 'hotmail.com',
    'outlok.com' => 'outlook.com', 'outllok.com' => 'outlook.com', 'outlook.co' => 'outlook.com',
    'iclod.com' => 'icloud.com', 'icoud.com' => 'icloud.com', 'icloud.co' => 'icloud.com',
];

function email_typo_suggestion(string $email): ?string
{
    $at = strrpos($email, '@');
    if ($at === false) {
        return null;
    }
    $local = substr($email, 0, $at);
    $domain = strtolower(substr($email, $at + 1));
    if (isset(EMAIL_DOMAIN_TYPOS[$domain])) {
        return $local . '@' . EMAIL_DOMAIN_TYPOS[$domain];
    }
    // ".con", ".cmo", ".ocm" and ".comm" are not real endings; ".com" was meant.
    if (preg_match('/^(.+)\.(con|cmo|ocm|comm|vom|xom)$/', $domain, $m)) {
        $fixed = $m[1] . '.com';
        return $local . '@' . (EMAIL_DOMAIN_TYPOS[$fixed] ?? $fixed);
    }
    return null;
}

/**
 * Words a password must not contain: each 3+ letter part of the user's name
 * and the part of the email before the @ (3+ characters).
 */
function password_personal_words(?string $email, ?string $name): array
{
    $words = [];
    foreach (preg_split('/[^\p{L}]+/u', mb_strtolower((string) $name)) ?: [] as $w) {
        if (mb_strlen($w) >= 3) $words[] = $w;
    }
    $local = preg_replace('/[^a-z0-9]/', '', strtolower((string) strstr((string) $email, '@', true)));
    if (strlen($local) >= 3) $words[] = $local;
    return array_values(array_unique($words));
}

/** $email, $name: the account's; a password containing them is refused. */
function validate_password(string $password, ?string $email = null, ?string $name = null): ?string
{
    if ($password === '') {
        return 'Password is required.';
    }
    if (mb_strlen($password) < PASSWORD_MIN_LENGTH) {
        return 'Password must be at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    }
    if (strlen($password) > PASSWORD_MAX_BYTES) {
        return 'Password is too long. Use 72 characters or fewer.';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\\d/', $password)) {
        return 'Password needs at least one letter and one number.';
    }
    if ($email !== null && trim($email) !== '' && strcasecmp(trim($password), trim($email)) === 0) {
        return 'Password must not be the same as your email address.';
    }
    $lower = mb_strtolower($password);
    foreach (password_personal_words($email, $name) as $word) {
        if (str_contains($lower, $word)) {
            return 'Password must not contain your name or email name ("' . $word . '").';
        }
    }
    return null;
}
