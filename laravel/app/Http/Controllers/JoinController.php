<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use HouseholdException;
use Illuminate\Http\Request;
use LifeOS\Application\BrowserAccounts;
use LifeOS\Infrastructure\Database;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Where an invite link lands. Public until someone joins: a signed-in person joins with their own account, anyone
 * else creates one (a plain member, never an administrator). The link alone proves nothing about household data.
 */
final class JoinController
{
    public function __construct(private Database $database, private BrowserAccounts $accounts) {}

    public function show(Request $request, string $token): Response
    {
        return $this->page($request, $token);
    }

    public function join(Request $request, string $token): Response
    {
        require_once dirname(__DIR__, 4).'/lib/household.php';
        $session = $request->session();
        $given = $request->input('_token');
        if (! is_string($given) || ! hash_equals($session->token(), $given)) {
            return response('Invalid request token.', 403, ['Cache-Control' => 'no-store']);
        }
        try {
            $db = $this->database->connection();
            $account = $this->accounts->current($session);
            if ($account) {
                household_join($db, $token, (int) $account['id']);

                return redirect('/', 303, ['Cache-Control' => 'no-store']);
            }
            $username = $request->input('username');
            $password = $request->input('password');
            $problem = $this->credentialProblem($username, $password, $request->input('confirm_password'));
            if ($problem !== null) {
                return $this->page($request, $token, $problem, 422);
            }
            $hash = password_hash((string) $password, PASSWORD_DEFAULT);
            $joined = household_join_new($db, $token, (string) $username, $hash);
            $session->regenerate(true);
            $this->accounts->refreshCredential($session, ['id' => $joined['user_id'], 'username' => $username, 'password_hash' => $hash]);

            return redirect('/', 303, ['Cache-Control' => 'no-store']);
        } catch (HouseholdException $error) {
            return $this->page($request, $token, $error->getMessage(), $error->status);
        } catch (Throwable $error) {
            error_log('LifeOS join failed: '.get_class($error));

            return $this->page($request, $token, 'Unable to join right now. Try again.', 503);
        }
    }

    private function page(Request $request, string $token, string $error = '', int $status = 200): Response
    {
        require_once dirname(__DIR__, 4).'/lib/household.php';
        $headers = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
        try {
            $invite = household_invite_peek($this->database->connection(), $token);
            $account = $this->accounts->current($request->session());
        } catch (Throwable $e) {
            error_log('LifeOS join page failed: '.get_class($e));

            return response()->view('join', ['state' => 'error', 'inviter' => '', 'signedIn' => null, 'token' => $token, 'error' => 'Unable to open this link right now.'], 503, $headers);
        }
        if ($invite === null) {
            return response()->view('join', ['state' => 'gone', 'inviter' => '', 'signedIn' => null, 'token' => $token, 'error' => ''], 410, $headers);
        }

        return response()->view('join', ['state' => 'ready', 'inviter' => $invite['inviter'], 'signedIn' => $account['username'] ?? null,
            'token' => $token, 'error' => $error], $status, $headers);
    }

    private function credentialProblem(mixed $username, mixed $password, mixed $confirm): ?string
    {
        if (! is_string($username) || ! is_string($password) || ! is_string($confirm)) {
            return 'Enter a username and a password.';
        }
        if ($username === '' || strlen($username) > 190 || preg_match('/[\x00-\x20\x7f]/', $username) || $username !== trim($username)) {
            return 'Use a username of 1–190 characters without spaces.';
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            return 'Use a password of 12–72 bytes.';
        }

        return hash_equals($password, $confirm) ? null : 'The passwords do not match.';
    }
}
