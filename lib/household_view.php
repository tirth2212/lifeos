<?php
declare(strict_types=1);

require_once __DIR__ . '/household.php';
require_once __DIR__ . '/goals.php';

/**
 * The only place one person's data is read for another. It returns what a partner marked as shared, plus what
 * already lives in Ours, and copies out named fields only. Nothing here follows the request's space.
 *
 * "Shared" means the item carries the household's current share key. The key changes whenever someone leaves,
 * so everything goes back to "Just me" without rewriting anyone's documents.
 */

const HOUSEHOLD_VIEW_DAYS = 7;
const HOUSEHOLD_VIEW_LIMIT = 50;
const HOUSEHOLD_MAX_SCORE = 100;

/** @return array{household_id:int, space_user_id:int, share_key:string, departed:?string, members:array<int,array{username:string,shares:bool,score:?int,score_date:?string}>}|null */
function household_context(PDO $db, int $personId): ?array
{
    $household = household_for_user($db, $personId);
    if (!$household) return null;
    $row = $db->prepare('SELECT share_key, departed FROM households WHERE id = ?');
    $row->execute([$household['id']]);
    $details = $row->fetch();
    $query = $db->prepare("SELECT m.user_id, u.username, m.share_score, m.score, m.score_date FROM household_members m
        JOIN app_users u ON u.id = m.user_id AND u.kind = 'user' WHERE m.household_id = ? ORDER BY m.joined_at, m.user_id");
    $query->execute([$household['id']]);
    $members = [];
    foreach ($query->fetchAll() as $member) {
        $members[(int) $member['user_id']] = [
            'username' => (string) $member['username'],
            'shares' => (bool) $member['share_score'],
            'score' => $member['score'] === null ? null : (int) $member['score'],
            'score_date' => $member['score_date'],
        ];
    }
    return [
        'household_id' => $household['id'], 'space_user_id' => $household['space_user_id'],
        'share_key' => (string) $details['share_key'], 'departed' => $details['departed'], 'members' => $members,
    ];
}

function household_share_key(PDO $db, int $personId): ?string
{
    return household_context($db, $personId)['share_key'] ?? null;
}

/** @return list<int> the person's own habits that the partner can see now */
function household_shared_habits(PDO $db, int $personId): array
{
    $key = household_share_key($db, $personId);
    if ($key === null || $key === '') return [];
    $query = $db->prepare('SELECT id FROM habits WHERE user_id = ? AND share_key = ? AND archived = 0 ORDER BY id');
    $query->execute([$personId, $key]);
    return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
}

function household_share_habit(PDO $db, int $personId, int $habitId, bool $shared): void
{
    $context = household_context($db, $personId) ?? throw new HouseholdException(403, 'You are not in a household.');
    if ($shared && count($context['members']) < 2) throw new HouseholdException(409, 'Invite your partner before sharing.');
    $owned = $db->prepare('SELECT 1 FROM habits WHERE id = ? AND user_id = ? AND archived = 0');
    $owned->execute([$habitId, $personId]);
    if ($owned->fetchColumn() === false) throw new HouseholdException(404, 'Habit not found.');
    $db->prepare('UPDATE habits SET share_key = ? WHERE id = ? AND user_id = ?')
        ->execute([$shared ? $context['share_key'] : null, $habitId, $personId]);
}

function household_set_score_sharing(PDO $db, int $personId, bool $enabled): void
{
    if (!household_for_user($db, $personId)) throw new HouseholdException(403, 'You are not in a household.');
    // Turning sharing off also forgets the number already published.
    $db->prepare($enabled
        ? 'UPDATE household_members SET share_score = 1 WHERE user_id = ?'
        : 'UPDATE household_members SET share_score = 0, score = NULL, score_date = NULL WHERE user_id = ?')->execute([$personId]);
}

/** The score is calculated in the person's own browser; it is stored only while they have opted in. */
function household_publish_score(PDO $db, int $personId, int $score, string $today): void
{
    if ($score < 0 || $score > HOUSEHOLD_MAX_SCORE) throw new HouseholdException(400, 'Invalid score.');
    $db->prepare('UPDATE household_members SET score = ?, score_date = ? WHERE user_id = ? AND share_score = 1')
        ->execute([$score, $today, $personId]);
}

function household_dismiss_departed(PDO $db, int $personId): void
{
    $household = household_for_user($db, $personId) ?? throw new HouseholdException(403, 'You are not in a household.');
    $db->prepare('UPDATE households SET departed = NULL WHERE id = ?')->execute([$household['id']]);
}

/** The Us overview for one person. */
function household_us(PDO $db, int $personId, string $today): array
{
    $context = household_context($db, $personId);
    if (!$context) return ['state' => 'none'];
    $members = $context['members'];
    $partner = null;
    foreach ($members as $id => $member) if ($id !== $personId) $partner = $member['username'];
    $scores = [];
    foreach ($members as $id => $member) {
        $current = $member['shares'] && $member['score_date'] === $today;
        $scores[] = ['username' => $member['username'], 'is_you' => $id === $personId, 'shares' => $member['shares'], 'score' => $current ? $member['score'] : null];
    }
    return [
        'state' => $partner === null ? 'solo' : 'together',
        'partner' => $partner,
        'departed' => $context['departed'],
        'list' => household_view_list($db, $context['space_user_id']),
        'goals' => household_view_goals($db, $context, $personId, $today),
        'habits' => household_view_habits($db, $context, $personId, $today),
        'scores' => $scores,
    ];
}

/** A state document's list under $field, or nothing when it is missing or malformed. */
function household_view_items(PDO $db, int $owner, string $key, string $field): array
{
    $query = $db->prepare('SELECT state_value FROM app_state WHERE user_id = ? AND state_key = ?');
    $query->execute([$owner, $key]);
    $raw = $query->fetchColumn();
    if ($raw === false) return [];
    $document = json_decode((string) $raw, true);
    if (!is_array($document) || !is_array($document[$field] ?? null)) {
        error_log('LifeOS household view: skipped an unreadable ' . $key . ' document');
        return [];
    }
    return array_values(array_filter($document[$field], 'is_array'));
}

function household_view_text(mixed $value): string
{
    return is_string($value) ? mb_substr(trim($value), 0, 200) : '';
}

/** Open items on the shared todo list. */
function household_view_list(PDO $db, int $space): array
{
    $open = [];
    foreach (household_view_items($db, $space, 'edi_todos_v1', 'tasks') as $task) {
        $title = household_view_text($task['title'] ?? null);
        if ($title === '' || !empty($task['done'])) continue;
        $open[] = ['title' => $title, 'due' => household_view_text($task['due'] ?? null)];
    }
    // Dated items first, soonest at the top.
    usort($open, fn (array $a, array $b) => ($a['due'] === '' ? '9999' : $a['due']) <=> ($b['due'] === '' ? '9999' : $b['due']));
    return array_slice($open, 0, HOUSEHOLD_VIEW_LIMIT);
}

function household_view_goals(PDO $db, array $context, int $personId, string $today): array
{
    $soon = (new DateTimeImmutable($today))->modify('+' . (HOUSEHOLD_VIEW_DAYS - 1) . ' days')->format('Y-m-d');
    $owners = $context['members'] + [$context['space_user_id'] => null];
    $goals = [];
    foreach ($owners as $owner => $member) {
        foreach (household_view_items($db, $owner, GOALS_KEY, 'goals') as $goal) {
            // Everything in Ours is shared; a person's own goal only when it carries the current key.
            if ($member !== null && ($goal['sharedKey'] ?? null) !== $context['share_key']) continue;
            $title = household_view_text($goal['title'] ?? null);
            if ($title === '' || ($goal['status'] ?? '') === 'archived') continue;
            try {
                $percent = goals_progress($goal)['percent'] ?? null;
            } catch (Throwable $error) {
                error_log('LifeOS household view: skipped goal progress, ' . get_class($error));
                $percent = null;
            }
            $deadline = household_view_text($goal['deadline'] ?? null) ?: null;
            $goals[] = [
                'title' => $title, 'owner' => $member['username'] ?? null, 'is_you' => $owner === $personId,
                'deadline' => $deadline, 'due_soon' => $deadline !== null && $deadline <= $soon, 'percent' => $percent,
            ];
        }
    }
    usort($goals, fn (array $a, array $b) => ($a['deadline'] ?? '9999') <=> ($b['deadline'] ?? '9999'));
    return array_slice($goals, 0, HOUSEHOLD_VIEW_LIMIT);
}

/** Shared habits with the last seven days, oldest first. */
function household_view_habits(PDO $db, array $context, int $personId, string $today): array
{
    $days = [];
    for ($back = HOUSEHOLD_VIEW_DAYS - 1; $back >= 0; $back--) $days[] = (new DateTimeImmutable($today))->modify("-$back days")->format('Y-m-d');
    $owners = $context['members'] + [$context['space_user_id'] => null];
    $habits = [];
    foreach ($owners as $owner => $member) {
        $query = $db->prepare('SELECT id, name FROM habits WHERE user_id = ? AND archived = 0' . ($member !== null ? ' AND share_key = ?' : '') . ' ORDER BY id');
        $query->execute($member !== null ? [$owner, $context['share_key']] : [$owner]);
        $logs = $db->prepare('SELECT log_date FROM habit_logs WHERE user_id = ? AND habit_id = ? AND done = 1 AND log_date >= ? AND log_date <= ?');
        foreach ($query->fetchAll() as $habit) {
            $logs->execute([$owner, $habit['id'], $days[0], $today]);
            $done = $logs->fetchAll(PDO::FETCH_COLUMN);
            $habits[] = [
                'name' => (string) $habit['name'], 'owner' => $member['username'] ?? null, 'is_you' => $owner === $personId,
                'days' => array_map(fn (string $day) => in_array($day, $done, true), $days),
            ];
        }
    }
    return array_slice($habits, 0, HOUSEHOLD_VIEW_LIMIT);
}
