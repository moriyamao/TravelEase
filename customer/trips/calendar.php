<?php
/** Download a trip's itinerary as an .ics file (any trip member). */
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/trip_membership.php';
require_once __DIR__ . '/../../includes/trip_export.php';

require_role(['customer']);
$tripId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$tripId) {
    http_response_code(400);
    die('Invalid trip.');
}
$pdo = get_db_connection();
require_trip_permission($pdo, $tripId, 'view');
$trip = load_trip_for_export($pdo, $tripId);
if (!$trip) {
    http_response_code(404);
    die('Trip not found.');
}
$base = rtrim(getenv('APP_URL') ?: '', '/');
if (!filter_var($base, FILTER_VALIDATE_URL)) {
    $base = 'https://travelease.invalid';
}
$ics = build_trip_ics($trip, load_itinerary_for_export($pdo, $tripId), $base);
$slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($trip['name'])), '-') ?: 'trip';
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="' . substr($slug, 0, 60) . '.ics"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $ics;
