<?php declare(strict_types=1);

/**
 * Runs the REAL ReportController::exportCsv() (which ends in exit()) in its
 * own process, so the parent test script survives it. Invoked via shell_exec
 * from test_order_summary.php; connects to the same already-seeded local
 * MySQL database (seed() commits immediately, no open transaction), so this
 * sees exactly what the parent process just inserted.
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

setAdmin();

$_GET = ['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30'];
$request = new \App\Core\Request();

(new \App\Http\Controllers\ReportController())->exportCsv($request);
