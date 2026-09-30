<?php declare(strict_types=1);

/**
 * Standalone worker process for the Phase 6B concurrency safety gate
 * (test_delivery6b_safety_concurrency.php, scenario 4D) — launched via
 * proc_open as a genuinely separate OS process/PDO connection, calling the
 * SAME real, unmodified OrderService::transition() an Admin-facing
 * controller would, racing a concurrent Driver HTTP request for the SAME
 * order id (passed as argv[1]).
 *
 * Not a synthetic identity: SUPER_ADMIN is exactly who is allowed to move
 * an order to CANCELLED per OrderStatus::PERMITTED_BY_ROLE, and this calls
 * the one authoritative transition method directly, exactly as
 * OrderController::transition() does after its own role check passes.
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';

use App\Core\Auth;
use App\Domain\OrderService;

$orderId = $argv[1] ?? null;
if ($orderId === null) {
    fwrite(STDERR, "Usage: php test_delivery6b_safety_admin_cancel_worker.php <orderId>\n");
    exit(1);
}

d6aSetAdmin();

try {
    OrderService::transition($orderId, 'CANCELLED', 'Admin cancel (concurrency race test)');
    echo "ADMIN_CANCEL_WON\n";
} catch (\Throwable $e) {
    echo 'ADMIN_CANCEL_REJECTED: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}
