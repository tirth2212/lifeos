<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use HouseholdException;
use Illuminate\Http\Request;
use LifeOS\Infrastructure\AttachmentStorage;
use LifeOS\Infrastructure\Database;
use PDO;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The signed-in person's own household: look, create, invite, leave. Always acts as the person, never as Ours
 * (the space guard in BrowserAccount refuses this route in the shared space).
 */
final class HouseholdController extends BrowserEndpoint
{
    public function __construct(Database $database, private AttachmentStorage $storage)
    {
        parent::__construct($database);
    }

    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/household_view.php';
        require_once dirname(__DIR__, 4).'/lib/api_response.php';
        try {
            $db = $this->database->connection();
            $person = (int) $request->attributes->get('lifeos.account')['id'];
            if ($request->isMethod('GET')) {
                $payload = $request->query('view') === 'us'
                    ? ['us' => household_us($db, $person, api_today())]
                    : $this->summary($db, $person);

                return $this->reply($payload + ['csrf' => $request->session()->token()]);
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
                'share_habit', 'score_sharing', 'score', 'dismiss_departed' => $this->shared($db, $person, $action, $input),
                'copy' => $this->copied($db, $person, $input),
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

    private function copied(PDO $db, int $person, array $input): Response
    {
        require_once dirname(__DIR__, 4).'/lib/household_copy.php';
        $type = $input['type'] ?? null;
        $id = $input['id'] ?? null;
        if (! is_string($type) || ! is_string($id) || $id === '' || strlen($id) > 100) {
            return $this->reply(['error' => 'Invalid household action.'], 400);
        }
        household_copy($db, $person, $type, $id, $this->storage->copy(...), $this->storage->remove(...));

        return $this->reply(['copied' => true], 201);
    }

    /** What the signed-in person lets their partner see. Every value is checked here before it is stored. */
    private function shared(PDO $db, int $person, string $action, array $input): Response
    {
        $flag = $input['shared'] ?? $input['enabled'] ?? null;
        $number = $input['id'] ?? $input['score'] ?? null;
        $valid = match ($action) {
            'share_habit' => is_bool($flag) && is_int($number) && $number > 0,
            'score_sharing' => is_bool($flag),
            'score' => is_int($number),
            default => true,
        };
        if (! $valid) {
            return $this->reply(['error' => 'Invalid household action.'], 400);
        }
        match ($action) {
            'share_habit' => household_share_habit($db, $person, $number, $flag),
            'score_sharing' => household_set_score_sharing($db, $person, $flag),
            'score' => household_publish_score($db, $person, $number, api_today()),
            'dismiss_departed' => household_dismiss_departed($db, $person),
        };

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

        $context = household_context($db, $person);

        return ['household' => [
            'members' => array_map(
                fn (int $id) => ['username' => $names[$id] ?? '', 'is_you' => $id === $person],
                $household['member_ids']
            ),
            // Goals are marked shared inside the person's own document with this key; it rotates on leave.
            'share_key' => $context['share_key'] ?? '',
            'shared_habits' => household_shared_habits($db, $person),
            'share_score' => $context['members'][$person]['shares'] ?? false,
        ]];
    }
}
