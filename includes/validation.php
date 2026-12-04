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

function validate_email_format(string $email): ?string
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
    return null;
}

function validate_password(string $password): ?string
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
    return null;
}
