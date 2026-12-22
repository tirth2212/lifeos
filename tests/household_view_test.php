<?php
declare(strict_types=1);

// The only cross-person read path. Run only against an explicitly supplied disposable local MySQL port.
$port = (int) ($argv[1] ?? 0);
if ($port < 1024 || $port > 65535) throw new RuntimeException('Supply a dedicated local MySQL test port.');
$password = getenv('LIFEOS_TEST_DB_PASSWORD') ?: '';
$server = new PDO('mysql:host=127.0.0.1;port=' . $port, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$fixture = sys_get_temp_dir() . '/lifeos_view_' . bin2hex(random_bytes(6));
mkdir($fixture);
copy(dirname(__DIR__) . '/db.php', $fixture . '/db.php');
$config = ['db_host' => '127.0.0.1', 'db_name' => 'unused', 'db_user' => 'root', 'db_password' => '', 'username' => bin2hex(random_bytes(8)), 'password' => bin2hex(random_bytes(32))];
file_put_contents($fixture . '/config.php', '<?php return ' . var_export($config, true) . ';');
require $fixture . '/db.php';
require dirname(__DIR__) . '/lib/schema.php';
require dirname(__DIR__) . '/lib/household.php';
require dirname(__DIR__) . '/lib/household_view.php';

$name = 'lifeos_view_test_' . bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
$checks = 0;
function check(bool $value, string $label): void { global $checks; if (!$value) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function refused(callable $operation): ?int {
    try { $operation(); } catch (HouseholdException $error) { return $error->status; }
    return null;
}
function person(PDO $db, string $username): int {
    $db->prepare("INSERT INTO app_users (username, password_hash, role, active) VALUES (?, ?, 'user', 1)")
        ->execute([$username, password_hash('a-long-fixture-password', PASSWORD_DEFAULT)]);
    return (int) $db->lastInsertId();
}
function document(PDO $db, int $owner, string $key, array|string $value): void {
    $db->prepare('INSERT INTO app_state (user_id, state_key, state_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)')
        ->execute([$owner, $key, is_string($value) ? $value : json_encode($value)]);
}
function habit(PDO $db, int $owner, string $title, array $days = []): int {
    $db->prepare('INSERT INTO habits (user_id, name, category, color, icon, created_at) VALUES (?, ?, \'\', \'#39e6ad\', \'\', ?)')
        ->execute([$owner, $title, '2026-01-01T00:00:00Z']);
    $id = (int) $db->lastInsertId();
    foreach ($days as $day) {
        $db->prepare('INSERT INTO habit_logs (user_id, habit_id, log_date, done, created_at) VALUES (?, ?, ?, 1, ?)')->execute([$owner, $id, $day, '2026-01-01T00:00:00Z']);
    }
    return $id;
}
try {
    $db = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $name, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    life_os_migrate($db);
    $today = '2026-03-10';
    $alex = person($db, 'alex');
    $sam = person($db, 'sam');
    $stranger = person($db, 'stranger');

    check(household_us($db, $alex, $today) === ['state' => 'none'], 'no household, nothing to show');
    household_create($db, $alex);
    $solo = household_us($db, $alex, $today);
    check($solo['state'] === 'solo' && $solo['goals'] === [] && $solo['habits'] === [] && $solo['list'] === [], 'solo household is empty');
    $mine = habit($db, $alex, 'Solo');
    check(refused(fn () => household_share_habit($db, $alex, $mine, true)) === 409, 'nothing can be shared before a partner joins');

    household_join($db, household_invite_create($db, $alex), $sam);
    $space = household_for_user($db, $alex)['space_user_id'];
    $key = household_share_key($db, $alex);
    check(is_string($key) && strlen($key) === 32, 'a share key exists');

    $run = habit($db, $sam, 'Run', ['2026-03-10', '2026-03-08', '2026-03-01']);
    habit($db, $sam, 'Sam private');
    $read = habit($db, $alex, 'Read');
    check(refused(fn () => household_share_habit($db, $alex, $run, true)) === 404, "cannot share a partner's habit");
    household_share_habit($db, $sam, $run, true);
    household_share_habit($db, $alex, $read, true);
    household_share_habit($db, $alex, $read, true);
    check(household_shared_habits($db, $sam) === [$run], 'own shared habits are listed');

    document($db, $sam, 'edi_goals_v1', ['goals' => [
        ['id' => 'a', 'title' => 'Shared trip', 'sharedKey' => $key, 'deadline' => '2026-03-14', 'notes' => 'private note', 'tasks' => [['done' => true], ['done' => false]]],
        ['id' => 'b', 'title' => 'Secret goal', 'tasks' => []],
        ['id' => 'c', 'title' => 'Stale share', 'sharedKey' => str_repeat('0', 32), 'tasks' => []],
        ['id' => 'd', 'title' => 'Archived', 'sharedKey' => $key, 'status' => 'archived'],
        'not-a-goal',
    ]]);
    document($db, $space, 'edi_goals_v1', ['goals' => [['id' => 'o', 'title' => 'Ours goal', 'tasks' => []]]]);
    document($db, $space, 'edi_todos_v1', ['tasks' => [
        ['id' => '1', 'title' => 'Buy milk', 'done' => false, 'due' => '2026-03-11'],
        ['id' => '2', 'title' => 'Done already', 'done' => true, 'due' => ''],
    ]]);
    document($db, $sam, 'edi_todos_v1', ['tasks' => [['id' => '9', 'title' => 'Sam private task', 'done' => false]]]);

    $us = household_us($db, $alex, $today);
    check($us['state'] === 'together' && $us['partner'] === 'sam', 'partner is named');
    check(array_column($us['list'], 'title') === ['Buy milk'], 'only open items of the shared list');
    $titles = array_column($us['goals'], 'title');
    sort($titles);
    check($titles === ['Ours goal', 'Shared trip'], 'only shared and Ours goals');
    $trip = array_column($us['goals'], null, 'title')['Shared trip'];
    check($trip['owner'] === 'sam' && $trip['is_you'] === false && $trip['percent'] === 50 && $trip['due_soon'] === true, 'shared goal summary');
    check(array_keys($trip) === ['title', 'owner', 'is_you', 'deadline', 'due_soon', 'percent'], 'no other goal fields leak');
    $habits = array_column($us['habits'], null, 'name');
    check(count($habits) === 2 && isset($habits['Run'], $habits['Read']), 'only shared habits');
    check($habits['Run']['days'] === [false, false, false, false, true, false, true], 'last seven days, oldest first');
    check(!str_contains(json_encode($us), 'private') && !str_contains(json_encode($us), 'Secret'), 'nothing private appears');

    // Scores are opt-in.
    $score = fn (string $day = '2026-03-10') => array_column(household_us($db, $alex, $day)['scores'], null, 'username')['sam'];
    household_publish_score($db, $sam, 82, $today);
    check($score()['shares'] === false && $score()['score'] === null, 'a score is private until opted in');
    household_set_score_sharing($db, $sam, true);
    household_publish_score($db, $sam, 82, $today);
    check($score()['shares'] === true && $score()['score'] === 82, 'an opted-in score shows');
    check($score('2026-03-11')['score'] === null, "yesterday's score is not shown");
    check(refused(fn () => household_publish_score($db, $sam, 101, $today)) === 400, 'score range is checked');
    household_set_score_sharing($db, $sam, false);
    household_set_score_sharing($db, $sam, true);
    check($score()['score'] === null, 'turning sharing off forgets the score');

    // Malformed partner data is skipped, not fatal.
    document($db, $sam, 'edi_goals_v1', '{broken');
    check(array_column(household_us($db, $alex, $today)['goals'], 'title') === ['Ours goal'], 'broken partner document is skipped');

    check(household_us($db, $stranger, $today) === ['state' => 'none'], 'a stranger sees nothing');

    // Leaving: nothing stays shared with whoever comes next.
    household_leave($db, $sam);
    $after = household_us($db, $alex, $today);
    check($after['state'] === 'solo' && $after['departed'] === 'sam', 'partner-left state names who left');
    check($after['habits'] === [] && household_shared_habits($db, $alex) === [], 'shares are reset when someone leaves');
    check(household_share_key($db, $alex) !== $key, 'the share key is rotated');
    household_dismiss_departed($db, $alex);
    check(household_us($db, $alex, $today)['departed'] === null, 'the notice can be dismissed');
    household_join($db, household_invite_create($db, $alex), $stranger);
    check(household_us($db, $stranger, $today)['habits'] === [], 'a new partner starts with nothing shared');

    echo "household view tests: $checks PASS\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    @unlink($fixture . '/config.php');
    @unlink($fixture . '/db.php');
    @rmdir($fixture);
}
