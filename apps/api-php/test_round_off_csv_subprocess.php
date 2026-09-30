<?php declare(strict_types=1);

/**
 * Runs the REAL ReportController::exportCsv() (ends in exit()) in its own
 * process against the round-off fixture, for the CSV-contract-unchanged /
 * revenue-value-consistency check in test_round_off_consistency.php. Same
 * pattern as test_order_summary_csv_subprocess.php.
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

seedRoundOff();
setAdmin();

$_GET = ['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04'];
$request = new \App\Core\Request();

(new \App\Http\Controllers\ReportController())->exportCsv($request);
