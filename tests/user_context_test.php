<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/user_context.php';

// Isolation depends on this one function. In CLI it must never guess an account:
// a worker with no explicit user would otherwise read and write the first account's data.
$checks = 0;
function check(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
}
function fails_closed(callable $action, string $label): void
{
    try { $action(); } catch (RuntimeException) { check(true, $label); return; }
    throw new RuntimeException('FAIL: expected RuntimeException: ' . $label);
}

check(PHP_SAPI === 'cli', 'this suite runs in CLI');

unset($GLOBALS['life_os_request_user_id']);
fails_closed(fn () => life_os_user_id(), 'CLI without an explicit user fails closed');

foreach ([0, -1, '2', 2.0, true, null] as $bad) {
    $GLOBALS['life_os_request_user_id'] = $bad;
    fails_closed(fn () => life_os_user_id(), 'invalid user ' . var_export($bad, true) . ' is rejected');
}

$GLOBALS['life_os_request_user_id'] = 2;
check(life_os_user_id() === 2, 'an explicit integer user is returned');
$GLOBALS['life_os_request_user_id'] = 1;
check(life_os_user_id() === 1, 'user 1 must also be explicit');

unset($GLOBALS['life_os_request_user_id']);
fails_closed(fn () => life_os_user_id(), 'clearing the user fails closed again');

echo "PASS: $checks user context assertions\n";
