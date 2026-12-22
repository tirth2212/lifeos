<?php

declare(strict_types=1);

namespace LifeOS\Http\Middleware;

use Access;
use AccessDenied;
use Closure;
use Illuminate\Http\Request;
use LifeOS\Application\AccountScope;
use LifeOS\Application\BrowserAccounts;
use LifeOS\Infrastructure\Database;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class BrowserAccount
{
    public function __construct(private BrowserAccounts $accounts, private AccountScope $scope, private Database $database) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $row = $this->accounts->current($request->session());
        } catch (Throwable $error) {
            error_log('LifeOS browser identity unavailable: '.get_class($error));
            $row = null;
        }
        if (! $row) {
            if ($request->expectsJson() || in_array($request->path(), ['habittify/api.php', 'state.php', 'credentials.php', 'api-token.php'], true)) {
                return response()->json(['error' => 'Authentication required.'], 401)->header('Cache-Control', 'no-store');
            }

            return redirect('/login.php?redirect='.rawurlencode($request->getRequestUri()))->header('Cache-Control', 'no-store');
        }

        require_once dirname(__DIR__, 4).'/lib/user_context.php';
        require_once dirname(__DIR__, 4).'/lib/access.php';
        $request->attributes->set('lifeos.account', $row);

        // Decide which account this request acts as before any controller runs. The client may only ask for the
        // named spaces; its ids are never read, and membership is checked against the database on every request.
        try {
            $space = $request->headers->get('X-Space');
            $actingAs = Access::resolve($this->database->connection(), (int) $row['id'], $space);
            if ($actingAs !== (int) $row['id'] && ! Access::oursAllows($request->path())) {
                throw new AccessDenied();
            }
        } catch (AccessDenied $denied) {
            return response()->json(['error' => $denied->getMessage()], 403)->header('Cache-Control', 'no-store');
        }

        // In the shared space the person is still the signed-in one: their language and date settings follow them.
        return $this->scope->run($actingAs, fn () => $next($request), (int) $row['id']);
    }
}
