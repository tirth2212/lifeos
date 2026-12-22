<?php
declare(strict_types=1);

// Per-person API tokens. Run only against an explicitly supplied disposable local MySQL port.
$port = (int) ($argv[1] ?? 0);
if ($port < 1024 || $port > 65535) throw new RuntimeException('Supply a dedicated local MySQL test port.');
$password = getenv('LIFEOS_TEST_DB_PASSWORD') ?: '';
$server = new PDO('mysql:host=127.0.0.1;port=' . $port, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$fixture = sys_get_temp_dir() . '/lifeos_token_' . bin2hex(random_bytes(6));
mkdir($fixture);
copy(dirname(__DIR__) . '/db.php', $fixture . '/db.php');
$config = ['db_host' => '127.0.0.1', 'db_name' => 'unused', 'db_user' => 'root', 'db_password' => '', 'username' => bin2hex(random_bytes(8)), 'password' => bin2hex(random_bytes(32))];
file_put_contents($fixture . '/config.php', '<?php return ' . var_export($config, true) . ';');
require $fixture . '/db.php';
require dirname(__DIR__) . '/lib/schema.php';
require dirname(__DIR__) . '/lib/household.php';
require dirname(__DIR__) . '/lib/api_token.php';
require dirname(__DIR__) . '/lib/api_response.php';
require dirname(__DIR__) . '/lib/api_router.php';

$name = 'lifeos_token_test_' . bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
$checks = 0;
function check(bool $value, string $label): void { global $checks; if (!$value) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function person(PDO $db, string $username): int {
    $db->prepare("INSERT INTO app_users (username, password_hash, role, active) VALUES (?, ?, 'user', 1)")
        ->execute([$username, password_hash('a-long-fixture-password', PASSWORD_DEFAULT)]);
    return (int) $db->lastInsertId();
}
try {
    $db = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $name, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    life_os_migrate($db);
    $alex = person($db, 'alex');
    $sam = person($db, 'sam');

    check(api_user_token_created_at($db, $alex) === null, 'No token until one is asked for');
    $first = api_user_token_create($db, $alex, 1000);
    check(strlen($first) >= 32 && !str_contains($first, ' '), 'The token is long enough for the MCP client');
    check($db->query('SELECT token_hash FROM api_tokens')->fetchColumn() === hash('sha256', $first), 'Only the hash is stored');
    check(api_user_token_created_at($db, $alex) === 1000, 'The creation time is reported');
    check(api_user_token_account($db, 'Bearer ' . $first) === $alex, 'The token signs in as its owner');
    $sams = api_user_token_create($db, $sam);
    check(api_user_token_account($db, 'Bearer ' . $sams) === $sam, 'Each person has their own');

    $second = api_user_token_create($db, $alex);
    check(api_user_token_account($db, 'Bearer ' . $first) === null, 'A new token replaces the old one');
    check(api_user_token_account($db, 'Bearer ' . $second) === $alex, 'The new token works');
    foreach (['', 'Bearer ', $second, 'Basic ' . $second, 'Bearer ' . $second . 'x', 'Bearer ' . hash('sha256', $second)] as $header) {
        check(api_user_token_account($db, $header) === null, 'Refused: ' . substr($header, 0, 12));
    }

    api_user_token_revoke($db, $alex);
    check(api_user_token_account($db, 'Bearer ' . $second) === null, 'A revoked token stops working');
    check(api_user_token_account($db, 'Bearer ' . $sams) === $sam, 'Revoking yours leaves your partner alone');

    $db->prepare('UPDATE app_users SET active = 0 WHERE id = ?')->execute([$sam]);
    check(api_user_token_account($db, 'Bearer ' . $sams) === null, 'A disabled account is refused');

    household_create($db, $alex);
    $space = household_for_user($db, $alex)['space_user_id'];
    $hidden = api_user_token_create($db, $space);
    check(api_user_token_account($db, 'Bearer ' . $hidden) === null, 'The hidden Ours account can never sign in');

    // In Ours, secret notes stay refused even where the server allows them for a person's own space.
    $GLOBALS['life_os_request_user_id'] = $space;
    $GLOBALS['life_os_request_person_id'] = $alex;
    $status = null;
    try { api_dispatch($db, 'GET', 'notes', [], ['include_secret' => '1'], ['api_allow_secret_notes' => true]); }
    catch (ApiException $error) { $status = $error->status; }
    check($status === 403, 'Secret notes are never served from Ours');
    echo "api token tests: $checks PASS\n";
} finally {
    $server->exec('DROP DATABASE `' . $name . '`');
    foreach (glob($fixture . '/*') as $file) unlink($file);
    rmdir($fixture);
}
