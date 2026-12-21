<?php

declare(strict_types=1);

namespace LifeOS\Application;

use InvalidArgumentException;

final class AccountScope
{
    /**
     * Run as the account $id. In a household's shared space $id is the hidden household row, and $person is the
     * signed-in person, whose language and date settings still apply there. Omit $person to leave it as it is.
     */
    public function run(int $id, callable $operation, ?int $person = null): mixed
    {
        if ($id < 1 || ($person !== null && $person < 1)) {
            throw new InvalidArgumentException('An active account is required.');
        }

        // Compatibility with existing framework-independent domain operations.
        $previous = $GLOBALS['life_os_request_user_id'] ?? null;
        $previousPerson = $GLOBALS['life_os_request_person_id'] ?? null;
        $GLOBALS['life_os_request_user_id'] = $id;
        if ($person !== null) {
            $GLOBALS['life_os_request_person_id'] = $person;
        }
        try {
            return $operation();
        } finally {
            if ($previous === null) {
                unset($GLOBALS['life_os_request_user_id']);
            } else {
                $GLOBALS['life_os_request_user_id'] = $previous;
            }
            if ($person !== null) {
                if ($previousPerson === null) {
                    unset($GLOBALS['life_os_request_person_id']);
                } else {
                    $GLOBALS['life_os_request_person_id'] = $previousPerson;
                }
            }
        }
    }
}
