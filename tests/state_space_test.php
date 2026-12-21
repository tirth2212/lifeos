<?php
declare(strict_types=1);

// Run only against an explicitly supplied disposable local MySQL port.
$port = (int) ($argv[1] ?? 0);
if ($port < 1024 || $port > 65535) throw new RuntimeException('Supply a dedicated local MySQL test port.');
$password = getenv('LIFEOS_TEST_DB_PASSWORD') ?: '';
$server = new PDO('mysql:host=127.0.0.1;port=' . $port, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$fixture = sys_get_temp_dir() . '/lifeos_state_space_' . bin2hex(random_bytes(6));
mkdir($fixture);
copy(dirname(__DIR__) . '/db.php', $fixture . '/db.php');
$config = ['db_host' => '127.0.0.1', 'db_name' => 'unused', 'db_user' => 'root', 'db_password' => '', 'username' => bin2hex(random_bytes(8)), 'password' => bin2hex(random_bytes(32))];
file_put_contents($fixture . '/config.php', '<?php return ' . var_export($config, true) . ';');
require $fixture . '/db.php';
require dirname(__DIR__) . '/lib/schema.php';
require dirname(__DIR__) . '/lib/state_store.php';
require dirname(__DIR__) . '/lib/household.php';

$name = 'lifeos_state_space_test_' . bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
$checks = 0;
function check(bool $value, string $label): void { global $checks; if (!$value) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function person(PDO $db, string $username): int {
    $db->prepare("INSERT INTO app_users (username, password_hash, role, active) VALUES (?, ?, 'user', 1)")
        ->execute([$username, password_hash('a-long-fixture-password', PASSWORD_DEFAULT)]);
    return (int) $db->lastInsertId();
}
/** Run as a signed-in person acting in a space, the way BrowserAccount sets a request up. */
function acting(int $person, int $space, callable $operation): mixed {
    $GLOBALS['life_os_request_user_id'] = $space;
    $GLOBALS['life_os_request_person_id'] = $person;
    try { return $operation(); } finally { unset($GLOBALS['life_os_request_user_id'], $GLOBALS['life_os_request_person_id']); }
}
function owners(PDO $db, string $key): array {
    $query = $db->prepare('SELECT user_id FROM app_state WHERE state_key = ? ORDER BY user_id');
    $query->execute([$key]);
    return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
}
try {
    $db = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $name, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    life_os_migrate($db);
    $now = 1_800_000_000;
    $ana = 1; $ben = person($db, 'ben');
    $space = household_create($db, $ana, $now)['space_user_id'];
    household_join($db, household_invite_create($db, $ana, $now), $ben, $now);
    $store = new StateStore($db);

    // The rule itself.
    $GLOBALS['life_os_request_user_id'] = 7;
    check(life_os_person_id() === 7, 'Without a signed-in person set, the person is the acting account');
    check(life_os_state_owner('edi_language_v1') === 7, 'Without a person, every key belongs to the acting account');
    unset($GLOBALS['life_os_request_user_id']);
    foreach (LIFE_OS_PERSONAL_STATE_KEYS as $key)
        check(acting($ana, $space, fn () => life_os_state_owner($key)) === $ana, "$key is personal in the shared space");
    foreach (['edi_todos_v1', 'kanban_boards_v1', 'edi_notes_v1', 'legacy_backup_' . str_repeat('a', 32)] as $key)
        check(acting($ana, $space, fn () => life_os_state_owner($key)) === $space, "$key stays in the shared space");
    check(count(LIFE_OS_PERSONAL_STATE_KEYS) === 10, 'Language, currency, calendar, timezone and six themes are personal');

    // Writes: content goes to Ours, preferences stay with the person.
    check(acting($ana, $space, fn () => $store->compareAndSwap('edi_todos_v1', '{"tasks":[]}', null)) === hash('sha256', '{"tasks":[]}'), 'A shared document saves in Ours');
    check(owners($db, 'edi_todos_v1') === [$space], 'The shared document belongs to the household row');
    acting($ana, $space, fn () => $store->compareAndSwap('edi_language_v1', 'fa', null));
    check(owners($db, 'edi_language_v1') === [$ana], 'A language chosen while in Ours is saved to the person, not the household');
    acting($ana, $space, fn () => $store->compareAndSwap('edi_timezone_v1', 'America/New_York', null));
    check(owners($db, 'edi_timezone_v1') === [$ana], 'So is the timezone');

    // Reads: each person sees their own preferences while in Ours.
    check(acting($ana, $space, fn () => $store->raw('edi_language_v1')) === 'fa', 'Ana reads her own language in Ours');
    check(acting($ben, $space, fn () => $store->raw('edi_language_v1')) === null, 'Ben does not inherit Ana\'s language in Ours');
    check(acting($ben, $space, fn () => $store->raw('edi_todos_v1')) === '{"tasks":[]}', 'Ben reads the shared document in Ours');
    check(acting($ana, $space, fn () => life_os_workspace_dates($store)['timezone']) === 'America/New_York', 'Server date logic in Ours follows the person\'s timezone');
    check(acting($ben, $space, fn () => life_os_workspace_dates($store)['timezone']) === life_os_timezone(), 'Ben\'s date logic falls back to the server default');

    // The personal space is unchanged: everything is the person's own.
    acting($ana, $ana, fn () => $store->compareAndSwap('edi_todos_v1', '{"tasks":[1]}', null));
    check(owners($db, 'edi_todos_v1') === [$ana, $space], 'In her own space Ana\'s documents stay under her id');
    check(acting($ana, $ana, fn () => $store->raw('edi_todos_v1')) === '{"tasks":[1]}', 'Her own space does not show the shared document');
    check(acting($ana, $space, fn () => $store->raw('edi_todos_v1')) === '{"tasks":[]}', 'Ours does not show her own document');
    echo "PASS: $checks state space checks\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS `' . $name . '`');
}
