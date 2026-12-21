<?php
declare(strict_types=1);

/**
 * Request identity is assigned only after session or bearer authentication.
 * CLI has no default account: a worker or script must set the user it acts for
 * (see tools/mail-digest.php), so no job can silently run as the first account.
 */
function life_os_user_id(): int
{
    $id = $GLOBALS['life_os_request_user_id'] ?? null;
    if (!is_int($id) || $id < 1) throw new RuntimeException('Authenticated user context is required.');
    return $id;
}

/**
 * The signed-in person. It differs from life_os_user_id() only in a household's shared space, where the acting
 * account is the hidden household row. Bearer tokens and scripts have no separate person.
 */
function life_os_person_id(): int
{
    $id = $GLOBALS['life_os_request_person_id'] ?? null;
    return is_int($id) && $id >= 1 ? $id : life_os_user_id();
}

/** Language, display and date settings belong to a person, so they follow them into the shared space. */
const LIFE_OS_PERSONAL_STATE_KEYS = [
    'edi_currency_v1', 'edi_language_v1', 'edi_calendar_v1', 'edi_timezone_v1',
    'edi_os_theme', 'edifinance_theme', 'habittify_theme', 'edi_kanban_theme', 'edi_goals_theme', 'edi_notes_theme',
];

/** Whose row a state document lives in: the person for preferences, the acting space for everything else. */
function life_os_state_owner(string $key): int
{
    return in_array($key, LIFE_OS_PERSONAL_STATE_KEYS, true) ? life_os_person_id() : life_os_user_id();
}
