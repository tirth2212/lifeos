<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use Illuminate\Http\Request;
use PDO;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A signed-in person's own API token. Session only and never in the shared space: a token is a long-lived way into
 * that person's account, so making or revoking one asks for their password again.
 */
final class ApiTokenController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/api_token.php';

        try {
            $db = $this->database->connection();
            $userId = (int) $request->attributes->get('lifeos.account')['id'];
            if ($request->isMethod('GET')) {
                return $this->reply(['token' => $this->summary($db, $userId), 'csrf' => $request->session()->token()]);
            }
            if (! $request->isMethod('POST')) {
                return $this->reply(['error' => 'Method not allowed.'], 405, ['Allow' => 'GET, POST']);
            }

            return $this->change($request, $db, $userId);
        } catch (Throwable $error) {
            error_log('LifeOS API token request failed: '.get_class($error));

            return $this->reply(['error' => 'Unable to manage the API token. Try again.'], 503);
        }
    }

    private function change(Request $request, PDO $db, int $userId): Response
    {
        if (! $this->csrf($request)) {
            return $this->reply(['error' => 'Refresh the page and try again.'], 403);
        }
        $input = json_decode($this->rawBody($request, 4000), true);
        $action = is_array($input) ? ($input['action'] ?? null) : null;
        $password = is_array($input) ? ($input['current_password'] ?? null) : null;
        if (! in_array($action, ['create', 'revoke'], true) || ! is_string($password)) {
            return $this->reply(['error' => 'Invalid request.'], 400);
        }
        $query = $db->prepare('SELECT password_hash FROM app_users WHERE id = ?');
        $query->execute([$userId]);
        if (! password_verify($password, (string) $query->fetchColumn())) {
            return $this->reply(['error' => 'Your current password is incorrect.'], 403);
        }
        if ($action === 'revoke') {
            api_user_token_revoke($db, $userId);

            return $this->reply(['token' => null]);
        }

        // The only time the token itself is ever sent.
        $token = api_user_token_create($db, $userId);

        return $this->reply(['token' => $token] + $this->summary($db, $userId), 201);
    }

    private function summary(PDO $db, int $userId): ?array
    {
        $created = api_user_token_created_at($db, $userId);

        return $created === null ? null : ['created_at' => $created];
    }
}
