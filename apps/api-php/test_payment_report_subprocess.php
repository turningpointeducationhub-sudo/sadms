<?php declare(strict_types=1);

/**
 * Runs the REAL PaymentReportController::summary() (ends in exit() via
 * Response::json()) in its own process — same technique as
 * test_payment_index_subprocess.php. Invoked via shell_exec from
 * test_payment_report_bootstrap.php's runSummary(); connects to the same
 * already-seeded local MySQL database, so this sees exactly what the
 * parent process just inserted.
 *
 * argv[1]: 'admin' | 'exec1' | 'exec2'
 * argv[2]: URL-encoded query string (may be empty)
 */

require __DIR__ . '/test_payment_report_bootstrap.php';

use App\Http\Controllers\PaymentReportController;

$role = $argv[1] ?? '';
$queryString = $argv[2] ?? '';

match ($role) {
    'admin' => setAdmin(),
    'exec1' => setExecutive(SE_1),
    'exec2' => setExecutive(SE_2),
    default => throw new \RuntimeException("unknown role: $role"),
};

parse_str($queryString, $_GET);
$request = new \App\Core\Request();

(new PaymentReportController())->summary($request);
