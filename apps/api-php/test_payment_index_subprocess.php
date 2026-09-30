<?php declare(strict_types=1);

/**
 * Runs the REAL PaymentController::index() (which ends in exit() via
 * Response::paginated()) in its own process, so the parent test script
 * survives it — same technique as test_order_summary_csv_subprocess.php.
 * Invoked via shell_exec from test_payment_service.php; connects to the
 * same already-seeded local MySQL database, so this sees exactly what the
 * parent process just inserted.
 *
 * argv[1]: 'admin' | 'exec_se1'
 */

require __DIR__ . '/test_payment_bootstrap.php';

use App\Http\Controllers\PaymentController;

$scenario = $argv[1] ?? '';

match ($scenario) {
    'admin' => setAdmin(),
    'exec_se1' => setExecutive(SE_1),
    default => throw new \RuntimeException("unknown scenario: $scenario"),
};

$_GET = [];
$request = new \App\Core\Request();

(new PaymentController())->index($request);
