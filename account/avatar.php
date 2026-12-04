<?php
/** The signed-in user's own profile picture, streamed from private storage. */
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/profile_picture.php';

require_login();
$stmt = get_db_connection()->prepare('SELECT profile_picture FROM users WHERE id = :id');
$stmt->execute(['id' => current_user_id()]);
$ref = profile_picture_storage_ref($stmt->fetchColumn() ?: null);
if ($ref === null) {
    http_response_code(404);
    exit;
}
try {
    $bytes = private_storage_download($ref[0]);
} catch (RuntimeException $e) {
    http_response_code(503);
    exit;
}
// The bytes were checked as an image on upload; re-check before sending.
$mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
if ($mime !== PROFILE_PICTURE_MIME[$ref[1]]) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
echo $bytes;
