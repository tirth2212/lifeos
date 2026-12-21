<?php

declare(strict_types=1);

namespace LifeOS\Application;

use LifeOS\Infrastructure\Database;
use StateStore;

final class WorkspaceState
{
    public function __construct(private Database $database, private AccountScope $scope) {}

    /**
     * Every document of the account $accountId. In a household's shared space pass the signed-in $personId too:
     * preferences always come from the person, never from the shared row, so they follow them into Ours.
     */
    public function snapshot(int $accountId, ?int $personId = null): array
    {
        require_once dirname(__DIR__, 3).'/lib/user_context.php';
        $data = $revisions = [];
        foreach ($this->rows($accountId) as $row) {
            if ($personId !== null && $personId !== $accountId && in_array($row['state_key'], LIFE_OS_PERSONAL_STATE_KEYS, true)) {
                continue;
            }
            $data[$row['state_key']] = $row['state_value'];
            $revisions[$row['state_key']] = hash('sha256', $row['state_value']);
        }
        if ($personId !== null && $personId !== $accountId) {
            foreach ($this->rows($personId) as $row) {
                if (in_array($row['state_key'], LIFE_OS_PERSONAL_STATE_KEYS, true)) {
                    $data[$row['state_key']] = $row['state_value'];
                    $revisions[$row['state_key']] = hash('sha256', $row['state_value']);
                }
            }
        }

        return ['data' => (object) $data, 'revisions' => (object) $revisions];
    }

    private function rows(int $accountId): array
    {
        $statement = $this->database->connection()->prepare(
            "SELECT state_key, state_value FROM app_state WHERE user_id = ? AND state_key <> 'edi_time_logs_v1'"
        );
        $statement->execute([$accountId]);

        return $statement->fetchAll();
    }

    public function save(int $accountId, string $key, string $value, ?string $revision): string
    {
        require_once dirname(__DIR__, 3).'/lib/state_store.php';
        $store = new StateStore($this->database->connection());

        return $this->scope->run($accountId, fn () => $store->compareAndSwap($key, $value, $revision));
    }
}
