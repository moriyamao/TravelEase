<?php
/**
 * A plan is a trip or an event (migration 036). Both use the same planner;
 * only the wording changes. plan_word($kind, 'itinerary') returns
 * "Itinerary" for a trip and "Schedule" for an event.
 */
const PLAN_KINDS = ['trip' => 'Trip', 'event' => 'Event'];

const PLAN_WORDS = [
    'trip' => [
        'noun' => 'trip', 'Noun' => 'Trip',
        'itinerary' => 'itinerary', 'Itinerary' => 'Itinerary',
        'packing' => 'Packing', 'packing_list' => 'Packing list',
        'packing_lead' => 'One shared checklist for everyone on the trip.',
        'people' => 'travelers', 'People' => 'Travelers',
        'Destination' => 'Destination', 'destination_hint' => 'A city, region, or country',
        'Start' => 'Departure', 'End' => 'Return',
        'name_label' => 'Give your trip a name', 'name_placeholder' => 'A long weekend in Tokyo',
        'Budget' => 'Trip budget', 'Name' => 'Trip name',
        'Start_label' => 'Departure date', 'End_label' => 'Return date',
        'people_question' => 'How many travelers?', 'people_label' => 'Number of travelers',
        'interests_hint' => 'Street food, museums, nature, hidden gems...',
        'where' => 'Where are we headed?', 'create' => 'Create my trip',
        'ideas' => 'Find ideas for my trip', 'own' => 'I’ll build my own itinerary →',
    ],
    'event' => [
        'noun' => 'event', 'Noun' => 'Event',
        'itinerary' => 'schedule', 'Itinerary' => 'Schedule',
        'packing' => 'Checklist', 'packing_list' => 'Checklist',
        'packing_lead' => 'One shared to-do and supplies list for everyone helping.',
        'people' => 'organizers', 'People' => 'Organizers',
        'Destination' => 'Venue', 'destination_hint' => 'A venue, address, or city',
        'Start' => 'Starts', 'End' => 'Ends',
        'name_label' => 'Give your event a name', 'name_placeholder' => 'Mia’s 30th birthday',
        'Budget' => 'Event budget', 'Name' => 'Event name',
        'Start_label' => 'Start date', 'End_label' => 'End date',
        'people_question' => 'How many guests?', 'people_label' => 'Number of guests',
        'interests_hint' => 'Theme, games, live music, catering, photo booth...',
        'where' => 'Where is it happening?', 'create' => 'Create my event',
        'ideas' => 'Suggest a programme', 'own' => 'I’ll build my own schedule →',
    ],
];

function plan_kind(mixed $kind): string
{
    return is_string($kind) && isset(PLAN_KINDS[$kind]) ? $kind : 'trip';
}

function plan_word(mixed $kind, string $key): string
{
    return PLAN_WORDS[plan_kind($kind)][$key] ?? PLAN_WORDS['trip'][$key] ?? $key;
}

/** The kind of a saved plan, 'trip' when unknown (or before migration 036). */
function plan_kind_of(PDO $pdo, int $tripId): string
{
    static $cache = [];
    if (!isset($cache[$tripId])) {
        try {
            $stmt = $pdo->prepare('SELECT kind FROM trips WHERE id = :id');
            $stmt->execute(['id' => $tripId]);
            $cache[$tripId] = plan_kind($stmt->fetchColumn());
        } catch (PDOException $e) {
            $cache[$tripId] = 'trip';
        }
    }
    return $cache[$tripId];
}

/**
 * The word for $key, wrapped so assets/js/plan-kind.js can switch it live
 * when the Trip/Event choice changes on a form.
 */
function plan_word_live(mixed $kind, string $key): string
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    return '<span data-trip="' . $h(plan_word('trip', $key)) . '" data-event="' . $h(plan_word('event', $key)) . '">'
        . $h(plan_word($kind, $key)) . '</span>';
}

/** Attributes that switch a field's placeholder and validation label live. */
function plan_field_attrs(mixed $kind, ?string $labelKey, ?string $placeholderKey = null): string
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $out = '';
    if ($labelKey !== null) {
        $out .= ' data-label="' . $h(plan_word($kind, $labelKey)) . '" data-trip-label="' . $h(plan_word('trip', $labelKey))
            . '" data-event-label="' . $h(plan_word('event', $labelKey)) . '"';
    }
    if ($placeholderKey !== null) {
        $out .= ' placeholder="' . $h(plan_word($kind, $placeholderKey)) . '" data-trip-placeholder="' . $h(plan_word('trip', $placeholderKey))
            . '" data-event-placeholder="' . $h(plan_word('event', $placeholderKey)) . '"';
    }
    return $out;
}

/** Trip or Event choice for the create and edit forms. */
function render_kind_options(mixed $selected): string
{
    $selected = plan_kind($selected);
    $choices = [
        'trip' => 'Travel with an itinerary, packing list and travelers.',
        'event' => 'A birthday, wedding, reunion or outing with a schedule, checklist and guests.',
    ];
    $out = '<fieldset class="kind-options"><legend>What are you planning?</legend>';
    foreach ($choices as $value => $description) {
        $out .= '<label class="kind-option"><input type="radio" name="kind" value="' . $value . '"' . ($selected === $value ? ' checked' : '') . '>'
            . '<span><strong>' . PLAN_KINDS[$value] . '</strong><small>' . $description . '</small></span></label>';
    }
    return $out . '</fieldset>';
}
