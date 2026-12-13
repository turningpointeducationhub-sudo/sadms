<?php

declare(strict_types=1);

/*
 * Deletes chat transcripts older than N days (default 180); leads are kept. Run monthly from cron:
 *   php bin/purge-conversations.php 180
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

/** @var \SalesAgent\App $app */
$app = require __DIR__ . '/../src/bootstrap.php';

$days = max(30, (int) ($argv[1] ?? 180));
$cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
$deleted = $app->conversations->purgeOlderThan($cutoff);
$app->db->run('DELETE FROM sa_processed_messages WHERE created_at < :t', ['t' => time() - 30 * 86400]);
echo "Deleted {$deleted} conversations last updated before {$cutoff} UTC.\n";
