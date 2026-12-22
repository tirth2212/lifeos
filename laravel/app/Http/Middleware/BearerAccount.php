<?php

declare(strict_types=1);

namespace LifeOS\Http\Middleware;

use Access;
use AccessDenied;
use Closure;
use Illuminate\Http\Request;
use LifeOS\Application\AccountScope;
use LifeOS\Http\ApiResponses;
use LifeOS\Infrastructure\Database;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class BearerAccount
{
    public function __construct(private Database $database, private AccountScope $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        require_once dirname(__DIR__, 4).'/lib/api_token.php';
        require_once dirname(__DIR__, 4).'/lib/access.php';

        try {
            $person = $this->person((string) $request->header('Authorization'));
            if ($person === null) {
                return ApiResponses::error(401, 'unauthorized', 'A valid API bearer token is required.')
                    ->header('WWW-Authenticate', 'Bearer realm="LifeOS"');
            }
            // Same rule as the browser: only "mine" or "ours", and membership is checked on every request.
            $space = $request->headers->get('X-Space');
            $actingAs = $space === null ? $person : Access::resolve($this->database->connection(), $person, $space);
        } catch (AccessDenied $denied) {
            return ApiResponses::error(403, 'forbidden', $denied->getMessage());
        } catch (PDOException $error) {
            error_log('LifeOS API database failure ('.$error->getCode().').');

            return ApiResponses::error(503, 'database_unavailable', 'Database unavailable.');
        } catch (Throwable $error) {
            error_log('LifeOS API authentication failure: '.get_class($error));

            return ApiResponses::error(500, 'internal_error', 'Unable to process this request.');
        }

        return $this->scope->run($actingAs, fn () => $next($request), $person);
    }

    /** The active person behind the header: the server's configured token, or someone's own token. */
    private function person(string $authorization): ?int
    {
        $config = $this->database->config();
        if (api_token_valid($authorization, api_configured_token($config))) {
            $id = filter_var($config['api_user_id'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                return null;
            }
            $query = $this->database->connection()->prepare("SELECT id FROM app_users WHERE id = ? AND active = 1 AND kind = 'user'");
            $query->execute([$id]);

            return $query->fetchColumn() ? $id : null;
        }

        // Only a header shaped like a personal token is worth a database lookup.
        return str_starts_with($authorization, 'Bearer lifeos_')
            ? api_user_token_account($this->database->connection(), $authorization)
            : null;
    }
}
