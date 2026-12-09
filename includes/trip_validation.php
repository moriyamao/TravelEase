<?php
function validate_trip_timezone(string $zone): ?string
{
    return in_array($zone, DateTimeZone::listIdentifiers(), true) ? null : 'Choose a valid IANA trip time zone.';
}

/**
 * Server-side validation for trip create/edit forms.
 * Client-side validation on the forms is for usability only; the forms check
 * the same limits live (assets/js/form-validation.js).
 */

const TRIP_TEXT_MIN_LENGTH = 2;
const TRIP_TEXT_MAX_LENGTH = 150;
const TRIP_MAX_DAYS = 365;
const TRIP_DATE_MIN = '2000-01-01';
const TRIP_DATE_MAX = '2100-12-31';

function validate_trip_name(string $name): ?string
{
    $name = trim($name);
    if ($name === '') {
        return 'Trip name is required.';
    }
    if (mb_strlen($name) < TRIP_TEXT_MIN_LENGTH) {
        return 'Trip name must be at least ' . TRIP_TEXT_MIN_LENGTH . ' characters.';
    }
    if (mb_strlen($name) > TRIP_TEXT_MAX_LENGTH) {
        return 'Trip name must be 150 characters or fewer.';
    }
    return null;
}

function validate_trip_destination(string $destination): ?string
{
    $destination = trim($destination);
    if ($destination === '') {
        return 'Destination is required.';
    }
    if (mb_strlen($destination) < TRIP_TEXT_MIN_LENGTH) {
        return 'Destination must be at least ' . TRIP_TEXT_MIN_LENGTH . ' characters.';
    }
    if (mb_strlen($destination) > TRIP_TEXT_MAX_LENGTH) {
        return 'Destination must be 150 characters or fewer.';
    }
    return null;
}

/**
 * Validates a date string is in Y-m-d format and represents a real date.
 */
function validate_date_format(string $date, string $fieldLabel): ?string
{
    if ($date === '') {
        return "{$fieldLabel} is required.";
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
        return "{$fieldLabel} must be a valid date.";
    }
    $parsed = DateTime::createFromFormat('Y-m-d', $date);
    $errors = DateTime::getLastErrors();

    if (!$parsed || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        return "{$fieldLabel} must be a valid date.";
    }

    return null;
}

function validate_trip_dates(string $startDate, string $endDate): ?string
{
    if ($err = validate_date_format($startDate, 'Start date')) {
        return $err;
    }
    if ($err = validate_date_format($endDate, 'End date')) {
        return $err;
    }
    if ($startDate < TRIP_DATE_MIN || $startDate > TRIP_DATE_MAX || $endDate < TRIP_DATE_MIN || $endDate > TRIP_DATE_MAX) {
        return 'Trip dates must be between ' . TRIP_DATE_MIN . ' and ' . TRIP_DATE_MAX . '.';
    }
    if ($endDate < $startDate) {
        return 'End date cannot be before start date.';
    }
    $days = (new DateTimeImmutable($startDate))->diff(new DateTimeImmutable($endDate))->days + 1;
    if ($days > TRIP_MAX_DAYS) {
        return 'A trip can be at most ' . TRIP_MAX_DAYS . ' days long.';
    }
    return null;
}

function validate_trip_status(string $status): ?string
{
    $allowed = ['planning', 'confirmed', 'completed', 'cancelled'];
    if (!in_array($status, $allowed, true)) {
        return 'Invalid trip status.';
    }
    return null;
}

function validate_trip_notes(string $notes): ?string
{
    if (mb_strlen($notes) > 5000) {
        return 'Notes must be 5000 characters or fewer.';
    }
    return null;
}

/**
 * A fixed list of common travel currencies, not a currencies lookup
 * table -- this set changes rarely enough that a small allowlist is
 * proportional, and it protects budget_currency from arbitrary junk
 * input without the overhead of a full ISO 4217 table.
 */
const TRIP_ALLOWED_CURRENCIES = [
    'PHP', 'USD', 'EUR', 'GBP', 'JPY', 'KRW', 'CNY', 'HKD', 'SGD',
    'THB', 'VND', 'IDR', 'MYR', 'TWD', 'AUD', 'CAD', 'AED', 'INR',
];

function validate_trip_currency(string $currency): ?string
{
    if (!in_array($currency, TRIP_ALLOWED_CURRENCIES, true)) {
        return 'Please choose a supported currency.';
    }
    return null;
}

/**
 * Shared cost validator for both a trip's overall budget_amount and
 * an itinerary item's estimated_cost / actual_cost -- all-in amounts
 * (tax already included, see migration_006's notes), so the rule is
 * the same wherever a money field appears: optional, non-negative,
 * at most two decimal places, and within what DECIMAL(10,2) can hold.
 */
function validate_money_amount(string $amount, string $fieldLabel): ?string
{
    if ($amount === '') {
        return null; // every cost/budget field in this app is optional
    }
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $amount)) {
        return "{$fieldLabel} must be a non-negative number with at most 2 decimal places.";
    }
    if ((float) $amount > 99999999.99) {
        return "{$fieldLabel} is too large.";
    }
    return null;
}

/** Smallest trip budget, in the trip's currency (₱100 for a peso trip). */
const TRIP_BUDGET_MIN = 100;

/** The trip budget is required and at least TRIP_BUDGET_MIN; the AI plans around it. */
function validate_trip_budget(string $amount): ?string
{
    if ($amount === '') {
        return 'Trip budget is required. Enter at least ' . TRIP_BUDGET_MIN . '.';
    }
    if ($err = validate_money_amount($amount, 'Trip budget')) {
        return $err;
    }
    if ((float) $amount < TRIP_BUDGET_MIN) {
        return 'Trip budget must be at least ' . TRIP_BUDGET_MIN . ' (for example ₱' . TRIP_BUDGET_MIN . ').';
    }
    return null;
}

/** Accepts "25,000.50" as typed and returns "25000.50" for validation and storage. */
function normalize_money_input(string $amount): string
{
    return str_replace([',', ' '], '', trim($amount));
}
