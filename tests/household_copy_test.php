<?php
declare(strict_types=1);

// Copying one of your own things into Ours. Run only against an explicitly supplied disposable local MySQL port.
$port = (int) ($argv[1] ?? 0);
if ($port < 1024 || $port > 65535) throw new RuntimeException('Supply a dedicated local MySQL test port.');
$password = getenv('LIFEOS_TEST_DB_PASSWORD') ?: '';
$server = new PDO('mysql:host=127.0.0.1;port=' . $port, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$fixture = sys_get_temp_dir() . '/lifeos_copy_' . bin2hex(random_bytes(6));
mkdir($fixture);
copy(dirname(__DIR__) . '/db.php', $fixture . '/db.php');
$config = ['db_host' => '127.0.0.1', 'db_name' => 'unused', 'db_user' => 'root', 'db_password' => '', 'username' => bin2hex(random_bytes(8)), 'password' => bin2hex(random_bytes(32))];
file_put_contents($fixture . '/config.php', '<?php return ' . var_export($config, true) . ';');
require $fixture . '/db.php';
require dirname(__DIR__) . '/lib/schema.php';
require dirname(__DIR__) . '/lib/household_copy.php';

$name = 'lifeos_copy_test_' . bin2hex(random_bytes(6));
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
function put(PDO $db, int $owner, string $key, string $value): void {
    $db->prepare('INSERT INTO app_state (user_id, state_key, state_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)')->execute([$owner, $key, $value]);
}
function raw(PDO $db, int $owner, string $key): string {
    $query = $db->prepare('SELECT state_value FROM app_state WHERE user_id = ? AND state_key = ?');
    $query->execute([$owner, $key]);
    return (string) $query->fetchColumn();
}
try {
    $db = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $name, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    life_os_migrate($db);
    $alex = person($db, 'alex');
    $sam = person($db, 'sam');
    $files = [];
    $store = function (string $from, string $to) use (&$files): void { $files[] = [$from, $to]; };
    $drop = function (string $id) use (&$files): void { $files = array_values(array_filter($files, fn ($pair) => $pair[1] !== $id)); };
    $copy = fn (int $who, string $type, string $id) => household_copy($db, $who, $type, $id, $store, $drop);

    put($db, $alex, 'edi_notes_v1', json_encode(['notes' => [
        ['id' => 'n1', 'title' => 'Groceries', 'body' => 'eggs', 'secret' => false],
        ['id' => 'n2', 'title' => 'Diary', 'body' => 'hidden text', 'secret' => true],
    ], 'connections' => [['a' => 'n1', 'b' => 'n2']]]));
    put($db, $alex, 'edi_notepad_v1', json_encode(['notes' => [['id' => 'p1', 'title' => 'Trip', 'body' => 'plan', 'format' => 'markdown', 'updatedAt' => 1]], 'activeId' => 'p1', 'sort' => 'manual']));
    $boards = '{"boards":[{"id":"b1","name":"Home","meta":{},"columns":[{"id":"c","name":"Todo","cards":[{"id":"k1","title":"Paint"}]}]}],"activeBoardId":"b1","allProjects":false}';
    put($db, $alex, 'kanban_boards_v1', $boards);
    $db->prepare('INSERT INTO card_attachments (user_id, attachment_id, board_id, card_id, filename, byte_size) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$alex, str_repeat('a', 32), 'b1', 'k1', 'plan.pdf', 10]);

    check(refused(fn () => $copy($alex, 'note', 'n1')) === 403, 'no household, nothing to copy into');
    household_create($db, $alex);
    household_join($db, household_invite_create($db, $alex), $sam);
    $space = household_for_user($db, $alex)['space_user_id'];

    $copy($alex, 'note', 'n1');
    $ours = json_decode(raw($db, $space, 'edi_notes_v1'), true);
    check(count($ours['notes']) === 1 && $ours['notes'][0]['title'] === 'Groceries' && $ours['notes'][0]['id'] !== 'n1', 'note copied under a new id');
    check($ours['connections'] === [], 'links to other private notes are not copied');
    check(count(json_decode(raw($db, $alex, 'edi_notes_v1'), true)['notes']) === 2, 'the original stays');
    check(refused(fn () => $copy($alex, 'note', 'n1')) === 409, 'the same note is not copied twice');
    // Saving in Ours rewrites every note with only the fields the editor knows.
    put($db, $space, 'edi_notes_v1', json_encode(['notes' => [['id' => $ours['notes'][0]['id'], 'title' => 'Groceries and more']], 'connections' => []]));
    check(refused(fn () => $copy($alex, 'note', 'n1')) === 409, 'an edited copy still counts');
    put($db, $space, 'edi_notes_v1', json_encode(['notes' => [], 'connections' => []]));
    $copy($alex, 'note', 'n1');
    check(count(json_decode(raw($db, $space, 'edi_notes_v1'), true)['notes']) === 1, 'a deleted copy can be copied again');
    check(refused(fn () => $copy($alex, 'note', 'n2')) === 409, 'a secret note is never copied');
    check(!str_contains(raw($db, $space, 'edi_notes_v1'), 'hidden text'), 'secret text never reaches Ours');
    check(refused(fn () => $copy($sam, 'note', 'n1')) === 404, "a partner cannot pull the other person's note");
    check(refused(fn () => $copy($alex, 'note', 'missing')) === 404, 'unknown item');
    check(refused(fn () => $copy($alex, 'mail', 'n1')) === 400, 'unknown type');

    $copy($alex, 'page', 'p1');
    $pages = json_decode(raw($db, $space, 'edi_notepad_v1'), true);
    check($pages['notes'][0]['title'] === 'Trip' && $pages['activeId'] === $pages['notes'][0]['id'] && $pages['sort'] === 'manual', 'notepad page copied into a usable book');

    $copy($alex, 'board', 'b1');
    $shared = raw($db, $space, 'kanban_boards_v1');
    $board = json_decode($shared, true)['boards'][0];
    check($board['name'] === 'Home' && $board['id'] !== 'b1' && $board['columns'][0]['cards'][0]['title'] === 'Paint', 'board copied');
    check(str_contains($shared, '"meta":{}'), 'empty objects stay objects');
    check(raw($db, $alex, 'kanban_boards_v1') === $boards, 'the original board is untouched');
    $rows = $db->query("SELECT attachment_id, board_id, card_id, filename FROM card_attachments WHERE user_id = $space")->fetchAll();
    check(count($rows) === 1 && $rows[0]['board_id'] === $board['id'] && $rows[0]['card_id'] === 'k1' && $rows[0]['filename'] === 'plan.pdf', 'attachment row copied');
    check($files === [[str_repeat('a', 32), $rows[0]['attachment_id']]], 'attachment bytes copied under a new id');

    // A file that cannot be copied leaves nothing half-shared.
    put($db, $alex, 'kanban_boards_v1', str_replace('"b1"', '"b2"', $boards));
    $db->exec("UPDATE card_attachments SET board_id = 'b2' WHERE user_id = $alex");
    $failed = false;
    try { household_copy($db, $alex, 'board', 'b2', fn () => throw new RuntimeException('disk full'), $drop); }
    catch (RuntimeException) { $failed = true; }
    check($failed && raw($db, $space, 'kanban_boards_v1') === $shared, 'a failed file copy rolls the board back');
    check((int) $db->query("SELECT COUNT(*) FROM card_attachments WHERE user_id = $space")->fetchColumn() === 1, 'and its rows');

    check(!isset($GLOBALS['life_os_request_user_id']), 'the acting account is restored');
    echo "household copy tests: $checks PASS\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    @unlink($fixture . '/config.php');
    @unlink($fixture . '/db.php');
    @rmdir($fixture);
}
