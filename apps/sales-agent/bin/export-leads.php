<?php

declare(strict_types=1);

/* Writes all leads as CSV to stdout:  php bin/export-leads.php > leads.csv */

use SalesAgent\Admin\LeadsAdmin;

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

/** @var \SalesAgent\App $app */
$app = require __DIR__ . '/../src/bootstrap.php';

$columns = ['created_at', 'name', 'phone', 'email', 'business_name', 'city', 'salesmen_count', 'drivers_count', 'retailers_count',
    'interest_level', 'consent_to_contact', 'demo_requested', 'demo_preferred_time', 'handoff_requested', 'notes', 'channel', 'conversation_id'];
echo implode(',', array_map([LeadsAdmin::class, 'csvCell'], $columns)), "\n";
foreach ($app->leads->latest(1000) as $lead) {
    echo implode(',', array_map(static fn (string $c): string => LeadsAdmin::csvCell($lead[$c] ?? ''), $columns)), "\n";
}
