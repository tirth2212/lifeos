<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use HouseholdException;
use Illuminate\Http\Request;
use PDO;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The signed-in person's own household: look, create, invite, leave. Always acts as the person, never as Ours
 * (the space guard in BrowserAccount refuses this route in the shared space).
 */
final class HouseholdController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/household.php';
        try {
            $db = $this->database->connection();
            $person = (int) $request->attributes->get('lifeos.account')['id'];
            if ($request->isMethod('GET')) {
                return $this->reply($this->summary($db, $person) + ['csrf' => $request->session()->token()]);
            }
            if (! $request->isMethod('POST')) {
                return $this->reply(['error' => 'Method not allowed.'], 405, ['Allow' => 'GET, POST']);
            }
            if (! $this->csrf($request)) {
                return $this->reply(['error' => 'Reload and try again.'], 403);
            }
            $raw = $this->rawBody($request, 4000);
            $input = strlen($raw) > 4000 ? null : json_decode($raw, true);
            $action = is_array($input) && is_string($input['action'] ?? null) ? $input['action'] : '';

            return match ($action) {
                'create' => $this->created($db, $person),
                'invite' => $this->invited($db, $person),
                'leave' => $this->left($db, $person),
                default => $this->reply(['error' => 'Invalid household action.'], 400),
            };
        } catch (HouseholdException $error) {
            return $this->reply(['error' => $error->getMessage()], $error->status);
        } catch (Throwable $error) {
            error_log('LifeOS household failed: '.get_class($error));

            return $this->reply(['error' => 'Unable to reach your household. Try again.'], 503);
        }
    }

    private function created(PDO $db, int $person): Response
    {
        household_create($db, $person);

        return $this->reply($this->summary($db, $person), 201);
    }

    private function invited(PDO $db, int $person): Response
    {
        // The link is shown once; only its hash is kept.
        $token = household_invite_create($db, $person);

        return $this->reply(['link' => '/join/'.$token, 'expires_in' => HOUSEHOLD_INVITE_SECONDS], 201);
    }

    private function left(PDO $db, int $person): Response
    {
        household_leave($db, $person);

        return $this->reply($this->summary($db, $person));
    }

    /** Never exposes the hidden household account id: the server resolves the space itself. */
    private function summary(PDO $db, int $person): array
    {
        $household = household_for_user($db, $person);
        if (! $household) {
            return ['household' => null];
        }
        $marks = implode(',', array_fill(0, count($household['member_ids']), '?'));
        $query = $db->prepare("SELECT id, username FROM app_users WHERE id IN ($marks) AND kind = 'user'");
        $query->execute($household['member_ids']);
        $names = array_column($query->fetchAll(), 'username', 'id');

        return ['household' => ['members' => array_map(
            fn (int $id) => ['username' => $names[$id] ?? '', 'is_you' => $id === $person],
            $household['member_ids']
        )]];
    }
}
