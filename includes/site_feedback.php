<?php
/**
 * Site ratings, reviews, news updates and badges (migration 035,
 * consultation item 1). Visitors see the average rating, recent reviews and
 * updates on the landing page and on /public/feedback.php; signed-in
 * customers rate the site; administrators post updates and can hide reviews.
 */

const REVIEW_COMMENT_MAX = 500;
const UPDATE_TITLE_MAX = 120;
const UPDATE_BODY_MAX = 2000;

/** ['average' => float|null, 'count' => int, 'stars' => [5 => n, ..., 1 => n]] */
function site_rating_summary(PDO $pdo): array
{
    $stars = array_fill_keys([5, 4, 3, 2, 1], 0);
    try {
        foreach ($pdo->query('SELECT rating, COUNT(*) FROM site_reviews WHERE hidden_at IS NULL GROUP BY rating')->fetchAll(PDO::FETCH_NUM) as [$r, $n]) {
            $stars[(int) $r] = (int) $n;
        }
    } catch (PDOException $e) {
        return ['average' => null, 'count' => 0, 'stars' => $stars, 'available' => false];
    }
    $count = array_sum($stars);
    $sum = 0;
    foreach ($stars as $r => $n) $sum += $r * $n;
    return ['average' => $count ? round($sum / $count, 1) : null, 'count' => $count, 'stars' => $stars, 'available' => true];
}

/** Latest visible reviews; reviewer shown as first name and last initial. */
function site_recent_reviews(PDO $pdo, int $limit = 10, bool $includeHidden = false): array
{
    try {
        $stmt = $pdo->prepare('SELECT r.id, r.user_id, r.rating, r.comment, r.updated_at, r.hidden_at, u.name
            FROM site_reviews r JOIN users u ON u.id = r.user_id
            WHERE ' . ($includeHidden ? '1' : 'r.hidden_at IS NULL') . ' ORDER BY r.updated_at DESC, r.id DESC LIMIT ' . max(1, min(100, $limit)));
        $stmt->execute();
        return array_map(function ($r) { $r['display_name'] = reviewer_display_name($r['name']); unset($r['name']); return $r; }, $stmt->fetchAll());
    } catch (PDOException $e) {
        return [];
    }
}

function reviewer_display_name(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $first = $parts[0] ?? 'Traveler';
    $last = count($parts) > 1 ? mb_substr(end($parts), 0, 1) . '.' : '';
    return trim($first . ' ' . $last);
}

function site_recent_updates(PDO $pdo, int $limit = 10): array
{
    try {
        return $pdo->query('SELECT id, title, body, created_at FROM site_updates ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(50, $limit)))->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

function site_user_review(PDO $pdo, int $userId): ?array
{
    try {
        $stmt = $pdo->prepare('SELECT rating, comment, hidden_at FROM site_reviews WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        return $stmt->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function validate_review(string $rating, string $comment): ?string
{
    if (!preg_match('/^[1-5]$/', $rating)) return 'Choose a rating from 1 to 5 stars.';
    if (mb_strlen($comment) > REVIEW_COMMENT_MAX) return 'Comments can be up to ' . REVIEW_COMMENT_MAX . ' characters.';
    if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $comment) || preg_match('//u', $comment) !== 1) return 'Remove unsupported characters from your comment.';
    return null;
}

function validate_site_update(string $title, string $body): ?string
{
    if ($title === '' || mb_strlen($title) > UPDATE_TITLE_MAX) return 'Title must be 1 to ' . UPDATE_TITLE_MAX . ' characters.';
    if ($body === '' || mb_strlen($body) > UPDATE_BODY_MAX) return 'Message must be 1 to ' . UPDATE_BODY_MAX . ' characters.';
    if (preg_match('//u', $title . $body) !== 1) return 'Remove unsupported characters.';
    return null;
}

/** Five stars as text, for example ★★★★☆ (with an accessible label). */
function star_text(float $rating): string
{
    $full = (int) round($rating);
    return '<span class="stars" role="img" aria-label="' . htmlspecialchars(rtrim(rtrim(number_format($rating, 1), '0'), '.'), ENT_QUOTES, 'UTF-8') . ' out of 5 stars">'
        . str_repeat('★', $full) . '<span class="stars-off">' . str_repeat('★', 5 - $full) . '</span></span>';
}

/**
 * Badges (the rewards part of item 1), earned from what the traveler has
 * done. Computed on the fly, so nothing extra is stored.
 * Returns [key => ['label', 'description', 'earned' => bool]].
 */
function traveler_badges(PDO $pdo, int $userId): array
{
    $count = function (string $sql) use ($pdo, $userId): int {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute(['u' => $userId]);
            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            return 0;
        }
    };
    $trips = $count('SELECT COUNT(*) FROM trips WHERE user_id = :u');
    $group = $count("SELECT COUNT(*) FROM trip_memberships m JOIN trips t ON t.id = m.trip_id WHERE m.role <> 'owner' AND (t.user_id = :u)")
        + $count("SELECT COUNT(*) FROM trip_memberships WHERE user_id = :u AND role <> 'owner'");
    $activities = $count('SELECT COUNT(*) FROM itinerary_items i JOIN trips t ON t.id = i.trip_id WHERE t.user_id = :u');
    $expenses = $count('SELECT COUNT(*) FROM trip_expenses e JOIN trip_memberships m ON m.trip_id = e.trip_id AND m.user_id = :u');
    $places = $count('SELECT COUNT(*) FROM trip_places WHERE created_by = :u');
    $reviewed = $count('SELECT COUNT(*) FROM site_reviews WHERE user_id = :u');
    $done = $count("SELECT COUNT(*) FROM trips WHERE user_id = :u AND status = 'completed'");
    return [
        'first_trip' => ['First trip', 'Created your first trip.', $trips >= 1],
        'group_planner' => ['Group planner', 'Planned a trip together with another traveler.', $group >= 1],
        'organizer' => ['Organizer', 'Added 10 or more activities to your trips.', $activities >= 10],
        'explorer' => ['Explorer', 'Saved 3 or more places.', $places >= 3],
        'budget_keeper' => ['Budget keeper', 'Recorded a shared expense.', $expenses >= 1],
        'globetrotter' => ['Globetrotter', 'Completed a trip.', $done >= 1],
        'reviewer' => ['Reviewer', 'Rated TravelEase.', $reviewed >= 1],
    ];
}
