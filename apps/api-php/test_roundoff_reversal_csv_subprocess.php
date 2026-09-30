<?php declare(strict_types=1);

/**
 * Runs the REAL ReportController::exportCsv() (ends in exit()) in its own
 * process against the exact-total fixture, for test_roundoff_reversal.php's
 * CSV-contract check. Same pattern as test_order_summary_csv_subprocess.php.
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

seedExactTotal();
setAdmin();

$_GET = ['dimension' => 'retailer', 'from' => '2026-09-10', 'to' => '2026-09-10'];
$request = new \App\Core\Request();

(new \App\Http\Controllers\ReportController())->exportCsv($request);
