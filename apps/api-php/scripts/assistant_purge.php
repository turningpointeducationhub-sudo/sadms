<?php declare(strict_types=1);

/**
 * P22 — Ask SADMS retention. Deletes assistant conversations (and their messages) not updated for
 * ASSISTANT_RETENTION_DAYS (default 90), and usage-meter rows older than 400 days (they hold numbers only).
 * Touches ONLY the assistant_* tables. Dry run by default.
 *
 *   php scripts/assistant_purge.php            # report what would be deleted
 *   php scripts/assistant_purge.php --apply    # delete (suggested: daily cron)
 *
 * A single user's history can be removed at any time from the panel ("New conversation" keeps old ones in
 * "Recent questions"; DELETE /assistant/conversations/{id} removes one), and all of a user's rows go when the user
 * row is deleted (ON DELETE CASCADE).
 */
require dirname(__DIR__) . '/src/autoload.php';

use App\Assistant\AssistantConfig;
use App\Core\Database;

$apply = in_array('--apply', $argv, true);
$days = AssistantConfig::retentionDays();
$cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
$usageCutoff = gmdate('Y-m-d H:i:s', time() - 400 * 86400);

$conv = (int) Database::scalar('SELECT COUNT(*) FROM assistant_conversations WHERE updated_at < :c', ['c' => $cutoff]);
$msgs = (int) Database::scalar('SELECT COUNT(*) FROM assistant_messages m JOIN assistant_conversations c ON c.id = m.conversation_id WHERE c.updated_at < :c', ['c' => $cutoff]);
$usage = (int) Database::scalar('SELECT COUNT(*) FROM assistant_usage WHERE created_at < :c', ['c' => $usageCutoff]);
echo ($apply ? 'Deleting' : 'Would delete') . ": $conv conversation(s), $msgs message(s) older than $days days; $usage usage row(s) older than 400 days.\n";

if ($apply) {
    Database::transaction(static function () use ($cutoff, $usageCutoff): void {
        Database::run('DELETE m FROM assistant_messages m JOIN assistant_conversations c ON c.id = m.conversation_id WHERE c.updated_at < :c', ['c' => $cutoff]);
        Database::run('DELETE FROM assistant_conversations WHERE updated_at < :c', ['c' => $cutoff]);
        Database::run('DELETE FROM assistant_usage WHERE created_at < :c', ['c' => $usageCutoff]);
    });
    echo "Done.\n";
}
