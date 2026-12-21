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
