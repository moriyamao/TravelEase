<?php
/**
 * Profile picture storage. Render's disk is wiped on every deploy, so when
 * Supabase Storage is configured (the same private bucket as trip
 * documents) pictures are stored there under a random key and served only
 * to their owner through /account/avatar.php. Without Supabase (local
 * development) they are saved in uploads/profile_pictures as before.
 *
 * users.profile_picture holds either "storage:<64 hex key>:<jpg|png|webp>"
 * or a legacy "/uploads/profile_pictures/<file>" path.
 */
require_once __DIR__ . '/private_storage.php';

const PROFILE_PICTURE_MIME = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

function profile_picture_storage_enabled(): bool
{
    try {
        private_storage_config();
        return true;
    } catch (RuntimeException $e) {
        return false;
    }
}

/** @return array{0: string, 1: string}|null [object key, extension] for a stored picture */
function profile_picture_storage_ref(?string $value): ?array
{
    if (is_string($value) && preg_match('/^storage:([a-f0-9]{64}):(jpg|png|webp)$/D', $value, $m)) {
        return [$m[1], $m[2]];
    }
    return null;
}

/** Saves an already validated upload and returns the value for users.profile_picture. */
function save_profile_picture(int $userId, string $tmpPath, string $extension): string
{
    if (profile_picture_storage_enabled()) {
        $bytes = file_get_contents($tmpPath);
        if ($bytes === false) {
            throw new RuntimeException('Could not read the uploaded image.');
        }
        $key = bin2hex(random_bytes(32));
        private_storage_upload($key, $bytes, PROFILE_PICTURE_MIME[$extension]);
        return 'storage:' . $key . ':' . $extension;
    }
    $filename = 'user_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(16)) . '.' . $extension;
    if (!move_uploaded_file($tmpPath, __DIR__ . '/../uploads/profile_pictures/' . $filename)) {
        throw new RuntimeException('Could not save the uploaded image.');
    }
    return '/uploads/profile_pictures/' . $filename;
}

/** Image URL for the owner, or null when there is no picture (or a legacy file was lost in a deploy). */
function profile_picture_src(?string $value): ?string
{
    if ($ref = profile_picture_storage_ref($value)) {
        return '/account/avatar.php?v=' . substr($ref[0], 0, 12);
    }
    if (is_string($value) && preg_match('#^/uploads/profile_pictures/([A-Za-z0-9_.-]+)$#D', $value, $m)
        && is_file(__DIR__ . '/../uploads/profile_pictures/' . $m[1])) {
        return $value;
    }
    return null;
}

/** Best-effort removal of a replaced or deleted picture; never throws. */
function remove_profile_picture(?string $value): void
{
    try {
        if ($ref = profile_picture_storage_ref($value)) {
            private_storage_delete($ref[0]);
        } elseif (is_string($value) && preg_match('#^/uploads/profile_pictures/([A-Za-z0-9_.-]+)$#D', $value, $m)) {
            $path = __DIR__ . '/../uploads/profile_pictures/' . $m[1];
            if (is_file($path)) {
                @unlink($path);
            }
        }
    } catch (RuntimeException $e) {
        error_log('TravelEase: old profile picture could not be removed.');
    }
}
