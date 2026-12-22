<?php

declare(strict_types=1);

function api_configured_token(array $config): string
{
    $environment = getenv('LIFEOS_API_TOKEN');
    return $environment !== false ? $environment : (string) ($config['api_token'] ?? '');
}

function api_token_valid(string $authorization, string $expected): bool
{
    // Fail closed when the token is unset or still the documented placeholder.
    if (strlen($expected) < 32 || $expected === 'replace-with-a-long-random-token') return false;
    return preg_match('/^Bearer ([^\s]+)$/iD', $authorization, $match) === 1 && hash_equals($expected, $match[1]);
}

/**
 * A person's own token. Each person has at most one; a new one replaces it. The token is returned once and only
 * its SHA-256 is stored.
 */
function api_user_token_create(PDO $db, int $userId, ?int $now = null): string
{
    $token = 'lifeos_' . bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO api_tokens (user_id, token_hash, created_at) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), created_at = VALUES(created_at)')
        ->execute([$userId, hash('sha256', $token), $now ?? time()]);
    return $token;
}

/** The active person this Authorization header belongs to, or null. */
function api_user_token_account(PDO $db, string $authorization): ?int
{
    if (preg_match('/^Bearer (lifeos_[0-9a-f]{64})$/D', $authorization, $match) !== 1) return null;
    $query = $db->prepare("SELECT u.id FROM api_tokens t JOIN app_users u ON u.id = t.user_id
        WHERE t.token_hash = ? AND u.active = 1 AND u.kind = 'user'");
    $query->execute([hash('sha256', $match[1])]);
    $id = $query->fetchColumn();
    return $id === false ? null : (int) $id;
}

function api_user_token_created_at(PDO $db, int $userId): ?int
{
    $query = $db->prepare('SELECT created_at FROM api_tokens WHERE user_id = ?');
    $query->execute([$userId]);
    $created = $query->fetchColumn();
    return $created === false ? null : (int) $created;
}

function api_user_token_revoke(PDO $db, int $userId): void
{
    $db->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([$userId]);
}
