<?php
declare(strict_types=1);

// Run only against an explicitly supplied disposable local MySQL port.
$port = (int) ($argv[1] ?? 0);
if ($port < 1024 || $port > 65535) throw new RuntimeException('Supply a dedicated local MySQL test port.');
$password = getenv('LIFEOS_TEST_DB_PASSWORD') ?: '';
$server = new PDO('mysql:host=127.0.0.1;port=' . $port, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$fixture = sys_get_temp_dir() . '/lifeos_household_' . bin2hex(random_bytes(6));
mkdir($fixture);
copy(dirname(__DIR__) . '/db.php', $fixture . '/db.php');
$config = ['db_host' => '127.0.0.1', 'db_name' => 'unused', 'db_user' => 'root', 'db_password' => '', 'username' => bin2hex(random_bytes(8)), 'password' => bin2hex(random_bytes(32))];
file_put_contents($fixture . '/config.php', '<?php return ' . var_export($config, true) . ';');
require $fixture . '/db.php';
require dirname(__DIR__) . '/lib/schema.php';
require dirname(__DIR__) . '/lib/state_store.php';
require dirname(__DIR__) . '/lib/household.php';
require dirname(__DIR__) . '/lib/access.php';

$name = 'lifeos_household_test_' . bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
$checks = 0;
function check(bool $value, string $label): void { global $checks; if (!$value) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function status_of(callable $operation): int {
    try { $operation(); } catch (HouseholdException | AccessDenied $error) { return $error->status; }
    return 0;
}
function person(PDO $db, string $username): int {
    $db->prepare("INSERT INTO app_users (username, password_hash, role, active) VALUES (?, ?, 'user', 1)")
        ->execute([$username, password_hash('a-long-fixture-password', PASSWORD_DEFAULT)]);
    return (int) $db->lastInsertId();
}
try {
    $db = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $name, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    life_os_migrate($db);
    check(life_os_schema_version($db) === LIFE_OS_SCHEMA_VERSION && LIFE_OS_SCHEMA_VERSION >= 6, 'Schema includes the household version');
    check(life_os_migrate($db) === 0, 'Version 6 migration is not re-applied');
    check($db->query("SELECT kind FROM app_users WHERE id = 1")->fetchColumn() === 'user', 'Existing accounts keep kind user');
    foreach (['households', 'household_members', 'household_invites'] as $table)
        check((int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$table'")->fetchColumn() === 1, "$table exists");
    $db->exec('DELETE FROM schema_migrations WHERE version >= 6');
    check(life_os_migrate($db) === LIFE_OS_SCHEMA_VERSION - 5, 'A partly applied version 6 and later can be resumed');

    $now = 1_800_000_000;
    $ana = 1; $ben = person($db, 'ben'); $cy = person($db, 'cy');

    // Create a household.
    $household = household_create($db, $ana);
    check($household['member_ids'] === [$ana], 'Creator is the first member');
    $space = $household['space_user_id'];
    $row = $db->query("SELECT username, role, active, kind, password_hash FROM app_users WHERE id = $space")->fetch();
    check($row['kind'] === 'household' && (int) $row['active'] === 0 && $row['role'] === 'user', 'Household row is an inactive household account');
    check(!password_verify('', $row['password_hash']) && !password_verify($row['username'], $row['password_hash']) && !password_verify('!', $row['password_hash']), 'Household row has no usable password');
    $login = $db->prepare("SELECT id FROM app_users WHERE username = ? AND active = 1 AND kind = 'user'");
    $login->execute([$row['username']]);
    check($login->fetchColumn() === false, 'Household row cannot be found by the sign-in query');
    check(status_of(fn () => household_create($db, $ana)) === 409, 'A member cannot create a second household');
    check(household_for_user($db, $ben) === null, 'A stranger has no household');

    // Invites.
    $token = household_invite_create($db, $ana, $now);
    check(preg_match('/^[0-9a-f]{64}$/D', $token) === 1, 'Invite token is 32 random bytes in hex');
    check((int) $db->query("SELECT COUNT(*) FROM household_invites WHERE token_hash = '$token'")->fetchColumn() === 0, 'The token itself is not stored');
    check((int) $db->query('SELECT COUNT(*) FROM household_invites WHERE token_hash = "' . hash('sha256', $token) . '"')->fetchColumn() === 1, 'Its hash is stored');
    check(status_of(fn () => household_invite_create($db, $ben, $now)) === 403, 'A non-member cannot invite');
    check(household_invite_peek($db, $token, $now) !== null, 'A valid token can be previewed');
    check(household_invite_peek($db, str_repeat('0', 64), $now) === null && household_invite_peek($db, 'nonsense', $now) === null, 'Unknown tokens preview as nothing');
    check(status_of(fn () => household_join($db, str_repeat('0', 64), $ben, $now)) === 410, 'An unknown token is gone');
    check(status_of(fn () => household_join($db, $token, $ben, $now + HOUSEHOLD_INVITE_SECONDS + 1)) === 410, 'An expired token is gone');
    check(status_of(fn () => household_join($db, $token, $ana, $now)) === 409, 'A member cannot join their own household');

    // Join.
    $joined = household_join($db, $token, $ben, $now);
    check($joined['member_ids'] === [$ana, $ben], 'Ben joined');
    check(status_of(fn () => household_join($db, $token, $cy, $now)) === 410, 'A used token cannot be reused');
    $second = household_invite_create($db, $ana, $now);
    check(status_of(fn () => household_join($db, $second, $cy, $now)) === 409, 'A household holds two people');
    check(household_for_user($db, $cy) === null, 'The rejected joiner is not a member');
    check((int) $db->query('SELECT COUNT(*) FROM household_invites WHERE used_at IS NULL')->fetchColumn() === 1, 'A rejected join does not burn the token');

    // Another household, and a person already in one.
    $dee = person($db, 'dee'); $eli = person($db, 'eli');
    household_create($db, $dee);
    $deeToken = household_invite_create($db, $dee, $now);
    check(status_of(fn () => household_join($db, $deeToken, $ben, $now)) === 409, 'Someone in a household must leave first');
    check(household_join($db, $deeToken, $eli, $now)['member_ids'] === [$dee, $eli], 'A second household works independently');

    // Space resolution.
    check(Access::resolve($db, $ana, null) === $ana && Access::resolve($db, $ana, 'mine') === $ana, 'Mine resolves to the person');
    check(Access::resolve($db, $ana, 'ours') === $space && Access::resolve($db, $ben, 'ours') === $space, 'Both members resolve ours to the household row');
    check(status_of(fn () => Access::resolve($db, $cy, 'ours')) === 403, 'A stranger cannot open ours');
    foreach (['OURS', '5', (string) $space, ' ours', 'ours,mine', '', 'household'] as $forged)
        check(status_of(fn () => Access::resolve($db, $cy, $forged)) === 403 && status_of(fn () => Access::resolve($db, $ana, $forged)) === 403, 'Forged space "' . $forged . '" is rejected');
    check(Access::resolve($db, $ana, 'ours') !== Access::resolve($db, $dee, 'ours'), 'Households resolve to different rows');

    // Shared data lives under the household row; leaving cuts access without moving rows.
    $GLOBALS['life_os_request_user_id'] = $space;
    $shared = new StateStore($db);
    $shared->compareAndSwap('edi_todos_v1', '{"tasks":[{"title":"shared"}]}', null);
    $GLOBALS['life_os_request_user_id'] = $ben;
    $mine = new StateStore($db);
    $mine->compareAndSwap('edi_todos_v1', '{"tasks":[{"title":"ben private"}]}', null);
    unset($GLOBALS['life_os_request_user_id']);
    $before = $db->query("SELECT user_id, state_key, state_value FROM app_state ORDER BY user_id, state_key")->fetchAll();

    household_leave($db, $ben);
    check(household_for_user($db, $ben) === null, 'Ben left');
    check(status_of(fn () => Access::resolve($db, $ben, 'ours')) === 403, 'After leaving, ours is closed at once');
    check(Access::resolve($db, $ana, 'ours') === $space, 'Ana still has ours');
    check($db->query("SELECT user_id, state_key, state_value FROM app_state ORDER BY user_id, state_key")->fetchAll() === $before, 'Leaving moves, copies and deletes no rows');
    check(status_of(fn () => household_leave($db, $ben)) === 409, 'Leaving twice is refused');
    check(household_join($db, $second, $ben, $now)['member_ids'] === [$ana, $ben], 'Ben can be invited back');

    // The last seat goes to one person only; the household never exceeds two.
    household_leave($db, $ben);
    $a = household_invite_create($db, $ana, $now); $b = household_invite_create($db, $ana, $now);
    $results = [status_of(fn () => household_join($db, $a, $ben, $now)), status_of(fn () => household_join($db, $b, $cy, $now))];
    check($results === [0, 409], 'Only one person takes the last seat');
    check(count(household_for_user($db, $ana)['member_ids']) === 2, 'The household never exceeds two people');
    try {
        $db->prepare('INSERT INTO household_members (user_id, household_id, joined_at) VALUES (?, ?, ?)')->execute([$ben, $household['id'] + 100, $now]);
        check(false, 'A person cannot hold two memberships');
    } catch (PDOException $error) { check(true, 'The database refuses a second membership'); }

    // Joining with a new account is one transaction: nothing is left behind when the seat is refused.
    $hash = password_hash('a-long-fixture-password', PASSWORD_DEFAULT);
    $full = household_invite_create($db, $ana, $now);
    $accountsBefore = (int) $db->query('SELECT COUNT(*) FROM app_users')->fetchColumn();
    check(status_of(fn () => household_join_new($db, $full, 'fay', $hash, $now)) === 409, 'A full household refuses a new account');
    check((int) $db->query('SELECT COUNT(*) FROM app_users')->fetchColumn() === $accountsBefore, 'No stray account is left behind');
    check(status_of(fn () => household_join_new($db, 'nonsense', 'fay', $hash, $now)) === 410, 'A bad link creates no account');
    household_leave($db, $ben);
    check(status_of(fn () => household_join_new($db, $full, 'ben', $hash, $now)) === 409, 'A taken username is refused');
    check((int) $db->query('SELECT COUNT(*) FROM household_invites WHERE used_at IS NULL')->fetchColumn() >= 1, 'A refused username does not burn the invite');
    $new = household_join_new($db, $full, 'fay', $hash, $now);
    check($new['household']['member_ids'] === [$ana, $new['user_id']], 'The new account joined the household');
    check($db->query('SELECT role FROM app_users WHERE id = ' . $new['user_id'])->fetchColumn() === 'user', 'A new partner is a member, never an administrator');
    check(status_of(fn () => household_join_new($db, $full, 'gus', $hash, $now)) === 410, 'The invite is single use for new accounts too');

    // Household rows stay hidden from the administrator's account list.
    $visible = household_visible_accounts($db);
    check(count($visible) === (int) $db->query("SELECT COUNT(*) FROM app_users WHERE kind = 'user'")->fetchColumn(), 'Account lists exclude household rows');
    check(!in_array($space, array_column($visible, 'id'), true), 'The household row is not listed');
    echo "PASS: $checks household checks\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS `' . $name . '`');
}
