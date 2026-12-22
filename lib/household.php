<?php
declare(strict_types=1);

/**
 * Couples: a household of at most two people, with one hidden "Ours" account row that owns their shared data.
 * Membership is read from the database on every request, never cached, so leaving closes access at once.
 */

const HOUSEHOLD_INVITE_SECONDS = 604800;
const HOUSEHOLD_MAX_MEMBERS = 2;

final class HouseholdException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

/** @return array{id:int, space_user_id:int, member_ids:list<int>}|null */
function household_for_user(PDO $db, int $userId): ?array
{
    $query = $db->prepare('SELECT h.id, h.space_user_id FROM household_members m JOIN households h ON h.id = m.household_id WHERE m.user_id = ?');
    $query->execute([$userId]);
    $row = $query->fetch();
    if (!$row) return null;
    $members = $db->prepare('SELECT user_id FROM household_members WHERE household_id = ? ORDER BY joined_at, user_id');
    $members->execute([$row['id']]);
    return ['id' => (int) $row['id'], 'space_user_id' => (int) $row['space_user_id'], 'member_ids' => array_map('intval', $members->fetchAll(PDO::FETCH_COLUMN))];
}

/** Accounts a person may see in the administrator's list: never the hidden household rows. */
function household_visible_accounts(PDO $db): array
{
    return $db->query("SELECT id, username, role, active, created_at FROM app_users WHERE kind = 'user' ORDER BY id")->fetchAll();
}

function household_create(PDO $db, int $userId, ?int $now = null): array
{
    $now ??= time();
    household_transaction($db, function () use ($db, $userId, $now): void {
        household_require_person($db, $userId);
        if (household_membership_locked($db, $userId)) throw new HouseholdException(409, 'Leave your household first.');
        // The hidden "Ours" row: inactive, a household kind and a password nobody knows.
        $db->prepare("INSERT INTO app_users (username, password_hash, role, active, kind) VALUES (?, ?, 'user', 0, 'household')")
            ->execute(['household-' . bin2hex(random_bytes(8)), password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);
        $space = (int) $db->lastInsertId();
        $db->prepare('INSERT INTO households (space_user_id, created_by, created_at, share_key) VALUES (?, ?, ?, ?)')->execute([$space, $userId, $now, household_new_share_key()]);
        $household = (int) $db->lastInsertId();
        $db->prepare('INSERT INTO household_members (user_id, household_id, joined_at) VALUES (?, ?, ?)')->execute([$userId, $household, $now]);
    });
    return household_for_user($db, $userId) ?? throw new HouseholdException(500, 'Household was not created.');
}

/** Returns the one-time token; only its hash is stored. */
function household_invite_create(PDO $db, int $userId, ?int $now = null): string
{
    $now ??= time();
    $token = bin2hex(random_bytes(32));
    household_transaction($db, function () use ($db, $userId, $now, $token): void {
        $household = household_for_user($db, $userId) ?? throw new HouseholdException(403, 'Create a household first.');
        $db->prepare('DELETE FROM household_invites WHERE household_id = ? AND expires_at < ?')->execute([$household['id'], $now]);
        $db->prepare('INSERT INTO household_invites (household_id, token_hash, created_by, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([$household['id'], hash('sha256', $token), $userId, $now + HOUSEHOLD_INVITE_SECONDS]);
    });
    return $token;
}

/** What a join page may show before anyone signs in: who invited, never any household data. */
function household_invite_peek(PDO $db, string $token, ?int $now = null): ?array
{
    if (!preg_match('/^[0-9a-f]{64}$/D', $token)) return null;
    $query = $db->prepare('SELECT u.username AS inviter FROM household_invites i JOIN app_users u ON u.id = i.created_by
        WHERE i.token_hash = ? AND i.used_at IS NULL AND i.expires_at >= ?');
    $query->execute([hash('sha256', $token), $now ?? time()]);
    $row = $query->fetch();
    return $row ? ['inviter' => (string) $row['inviter']] : null;
}

function household_join(PDO $db, string $token, int $userId, ?int $now = null): array
{
    $now ??= time();
    household_transaction($db, fn () => household_take_seat($db, $token, $userId, $now));
    return household_for_user($db, $userId) ?? throw new HouseholdException(500, 'Household was not joined.');
}

/**
 * The invitee has no account yet: create it (a plain member, never an administrator) and take the seat in one
 * transaction, so a full or expired household leaves no stray account behind.
 */
function household_join_new(PDO $db, string $token, string $username, string $passwordHash, ?int $now = null): array
{
    $now ??= time();
    $userId = 0;
    household_transaction($db, function () use ($db, $token, $username, $passwordHash, $now, &$userId): void {
        // The invite is checked first so a bad link never reveals whether a username exists.
        household_invite_locked($db, $token, $now);
        $taken = $db->prepare('SELECT 1 FROM app_users WHERE username = ? FOR UPDATE');
        $taken->execute([$username]);
        if ($taken->fetchColumn() !== false) throw new HouseholdException(409, 'That username is already in use.');
        $db->prepare("INSERT INTO app_users (username, password_hash, role, active, kind) VALUES (?, ?, 'user', 1, 'user')")->execute([$username, $passwordHash]);
        $userId = (int) $db->lastInsertId();
        household_take_seat($db, $token, $userId, $now);
    });
    return ['user_id' => $userId, 'household' => household_for_user($db, $userId) ?? throw new HouseholdException(500, 'Household was not joined.')];
}

/** @return array{id:int|string, household_id:int|string} the invite row, locked for this transaction */
function household_invite_locked(PDO $db, string $token, int $now): array
{
    if (!preg_match('/^[0-9a-f]{64}$/D', $token)) throw new HouseholdException(410, 'This invite link has expired or was already used.');
    $invite = $db->prepare('SELECT id, household_id FROM household_invites WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ? FOR UPDATE');
    $invite->execute([hash('sha256', $token), $now]);
    return $invite->fetch() ?: throw new HouseholdException(410, 'This invite link has expired or was already used.');
}

function household_take_seat(PDO $db, string $token, int $userId, int $now): void
{
    $row = household_invite_locked($db, $token, $now);
    // Serialise joins to one household, so two people cannot both take the last seat.
    $db->prepare('SELECT id FROM households WHERE id = ? FOR UPDATE')->execute([$row['household_id']]);
    household_require_person($db, $userId);
    if (household_membership_locked($db, $userId)) throw new HouseholdException(409, 'Leave your household first.');
    $count = $db->prepare('SELECT COUNT(*) FROM household_members WHERE household_id = ?');
    $count->execute([$row['household_id']]);
    if ((int) $count->fetchColumn() >= HOUSEHOLD_MAX_MEMBERS) throw new HouseholdException(409, 'This household is full.');
    $db->prepare('INSERT INTO household_members (user_id, household_id, joined_at) VALUES (?, ?, ?)')->execute([$userId, $row['household_id'], $now]);
    $db->prepare('UPDATE household_invites SET used_at = ?, used_by = ? WHERE id = ?')->execute([$now, $userId, $row['id']]);
    $db->prepare('UPDATE households SET departed = NULL WHERE id = ?')->execute([$row['household_id']]);
}

function household_new_share_key(): string
{
    return bin2hex(random_bytes(16));
}

/** Leaving cuts access. Shared rows stay with the household; no data moves or is deleted. */
function household_leave(PDO $db, int $userId): void
{
    household_transaction($db, function () use ($db, $userId): void {
        $mine = $db->prepare('SELECT m.household_id, u.username FROM household_members m JOIN app_users u ON u.id = m.user_id WHERE m.user_id = ? FOR UPDATE');
        $mine->execute([$userId]);
        $membership = $mine->fetch() ?: throw new HouseholdException(409, 'You are not in a household.');
        $db->prepare('DELETE FROM household_members WHERE user_id = ?')->execute([$userId]);
        // A new key turns everything either person shared back to "Just me" before anyone else can join.
        $db->prepare('UPDATE households SET share_key = ?, departed = ? WHERE id = ?')
            ->execute([household_new_share_key(), $membership['username'], $membership['household_id']]);
        $db->prepare('UPDATE household_members SET share_score = 0, score = NULL, score_date = NULL WHERE household_id = ?')
            ->execute([$membership['household_id']]);
        // Links this person handed out must not let someone in after they have gone.
        $db->prepare('DELETE FROM household_invites WHERE created_by = ? AND used_at IS NULL')->execute([$userId]);
    });
}

function household_require_person(PDO $db, int $userId): void
{
    $query = $db->prepare("SELECT id FROM app_users WHERE id = ? AND active = 1 AND kind = 'user' FOR UPDATE");
    $query->execute([$userId]);
    if ($query->fetchColumn() === false) throw new HouseholdException(403, 'An active account is required.');
}

function household_membership_locked(PDO $db, int $userId): bool
{
    $query = $db->prepare('SELECT 1 FROM household_members WHERE user_id = ? FOR UPDATE');
    $query->execute([$userId]);
    return $query->fetchColumn() !== false;
}

function household_transaction(PDO $db, callable $operation): void
{
    $db->beginTransaction();
    try {
        $operation();
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        // UNIQUE(user_id) is the last line of defence when two requests join at once.
        if ($error instanceof PDOException && (string) $error->getCode() === '23000') throw new HouseholdException(409, 'Leave your household first.');
        throw $error;
    }
}
