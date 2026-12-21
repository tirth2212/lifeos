<?php
declare(strict_types=1);

final class AccessDenied extends RuntimeException
{
    public function __construct(public readonly int $status = 403, string $message = "You can't open that space.")
    {
        parent::__construct($message);
    }
}

/**
 * Decides which account a request acts as. "mine" is the signed-in person; "ours" is their household's hidden row,
 * and only while they are a member right now. The result is assigned to the same request-wide id that
 * life_os_user_id() reads, so existing queries need no change. Client-supplied ids are never read; anything other
 * than the two known space names is refused.
 */
final class Access
{
    public static function resolve(PDO $db, int $personId, ?string $space): int
    {
        if ($space === null || $space === 'mine') return $personId;
        if ($space !== 'ours') throw new AccessDenied();
        $query = $db->prepare("SELECT h.space_user_id FROM household_members m
            JOIN households h ON h.id = m.household_id
            JOIN app_users u ON u.id = h.space_user_id AND u.kind = 'household'
            WHERE m.user_id = ?");
        $query->execute([$personId]);
        $id = $query->fetchColumn();
        if ($id === false) throw new AccessDenied();
        return (int) $id;
    }

    /** Routes that may run in the shared space. Everything else, including every secret, is refused. */
    public static function oursAllows(string $path): bool
    {
        return in_array(trim($path, '/'), ['state.php', 'kanban.php', 'attachments.php', 'finance-obligations.php', 'habittify/api.php'], true);
    }
}
