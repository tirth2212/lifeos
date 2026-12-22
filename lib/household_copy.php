<?php
declare(strict_types=1);

require_once __DIR__ . '/household.php';
require_once __DIR__ . '/state_store.php';

/**
 * Sharing a note, a notepad page or a board means copying it into Ours. The original stays in the person's own
 * space, is never changed, and the two go their own ways afterwards.
 */

const HOUSEHOLD_COPY_TYPES = [
    'note' => ['key' => 'edi_notes_v1', 'list' => 'notes', 'empty' => ['notes' => [], 'connections' => []]],
    'page' => ['key' => 'edi_notepad_v1', 'list' => 'notes', 'empty' => ['notes' => [], 'activeId' => '', 'sort' => 'manual']],
    'board' => ['key' => 'kanban_boards_v1', 'list' => 'boards', 'empty' => ['boards' => [], 'activeBoardId' => '', 'allProjects' => false]],
];

/** Which original became which copy. Kept apart because the editors drop fields they do not know. */
const HOUSEHOLD_COPY_LEDGER = 'household_copies_v1';

/**
 * @param callable(string, string):void $copyFile copies an attachment's bytes from one id to another
 * @param callable(string):void $removeFile removes bytes again when the copy is rolled back
 */
function household_copy(PDO $db, int $personId, string $type, string $id, callable $copyFile, callable $removeFile): void
{
    $kind = HOUSEHOLD_COPY_TYPES[$type] ?? throw new HouseholdException(400, 'Invalid household action.');
    $household = household_for_user($db, $personId) ?? throw new HouseholdException(403, 'You are not in a household.');
    $store = new StateStore($db);

    $item = household_copy_as($personId, function () use ($store, $kind, $id): ?array {
        foreach ($store->get($kind['key'], $kind['empty'])[$kind['list']] ?? [] as $candidate) {
            if (is_array($candidate) && (string) ($candidate['id'] ?? '') === $id) return $candidate;
        }
        return null;
    }) ?? throw new HouseholdException(404, 'That item no longer exists. Save it and try again.');
    if (($item['secret'] ?? false) === true) throw new HouseholdException(409, 'Secret notes stay private. Turn off secret mode to copy it.');

    $source = $type . ':' . $personId . ':' . $id;
    $newId = bin2hex(random_bytes(16));
    $files = [];
    try {
        household_copy_as($household['space_user_id'], fn () => $store->mutate(
            [$kind['key'] => $kind['empty'], HOUSEHOLD_COPY_LEDGER => []],
            function (array &$documents) use ($db, $kind, $type, $item, $source, $newId, $personId, $household, $id, $copyFile, &$files): void {
                $document = $documents[$kind['key']];
                $earlier = $documents[HOUSEHOLD_COPY_LEDGER][$source] ?? null;
                foreach ($document[$kind['list']] ?? [] as $existing) {
                    if ($earlier !== null && ($existing['id'] ?? null) === $earlier) throw new HouseholdException(409, 'This is already in Ours.');
                }
                $documents[HOUSEHOLD_COPY_LEDGER][$source] = $newId;
                $copy = [...$item, 'id' => $newId];
                if ($type === 'page') {
                    $copy['updatedAt'] = (int) floor(microtime(true) * 1000);
                    if (($document['activeId'] ?? '') === '') $document['activeId'] = $newId;
                }
                if ($type === 'board') {
                    if (($document['activeBoardId'] ?? '') === '') $document['activeBoardId'] = $newId;
                    household_copy_attachments($db, $personId, $id, $household['space_user_id'], $newId, $copyFile, $files);
                }
                $document[$kind['list']] = [...($document[$kind['list']] ?? []), $copy];
                $documents[$kind['key']] = $document;
            }
        ));
    } catch (Throwable $error) {
        foreach ($files as $file) $removeFile($file);
        throw $error;
    }
}

/** Attachment rows are written inside the document's transaction, so both happen or neither does. */
function household_copy_attachments(PDO $db, int $from, string $fromBoard, int $to, string $toBoard, callable $copyFile, array &$files): void
{
    $query = $db->prepare('SELECT attachment_id, card_id, filename, byte_size FROM card_attachments WHERE user_id = ? AND board_id = ?');
    $query->execute([$from, $fromBoard]);
    $insert = $db->prepare('INSERT INTO card_attachments (user_id, attachment_id, board_id, card_id, filename, byte_size) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($query->fetchAll() as $row) {
        $attachment = bin2hex(random_bytes(16));
        $files[] = $attachment;
        $copyFile((string) $row['attachment_id'], $attachment);
        $insert->execute([$to, $attachment, $toBoard, $row['card_id'], $row['filename'], $row['byte_size']]);
    }
}

/** StateStore follows the acting account; set it for one operation and put it back. */
function household_copy_as(int $accountId, callable $operation): mixed
{
    $had = array_key_exists('life_os_request_user_id', $GLOBALS);
    $previous = $GLOBALS['life_os_request_user_id'] ?? null;
    $GLOBALS['life_os_request_user_id'] = $accountId;
    try {
        return $operation();
    } finally {
        if ($had) $GLOBALS['life_os_request_user_id'] = $previous;
        else unset($GLOBALS['life_os_request_user_id']);
    }
}
