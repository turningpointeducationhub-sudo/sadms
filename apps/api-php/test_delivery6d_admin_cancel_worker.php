<?php declare(strict_types=1);

/**
 * Standalone worker process for the Phase 6D1 concurrency test
 * (test_delivery6d_concurrency.php, "Admin Cancelled vs Complete") —
 * launched via proc_open as a genuinely separate OS process/PDO
 * connection, calling the SAME real, unmodified OrderService::transition()
 * an Admin-facing controller would, racing a concurrent HTTP completion
 * request for the plan the order belongs to. Mirrors
 * test_delivery6b_safety_admin_cancel_worker.php's exact technique.
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';

use App\Domain\OrderService;

$orderId = $argv[1] ?? null;
if ($orderId === null) {
    fwrite(STDERR, "Usage: php test_delivery6d_admin_cancel_worker.php <orderId>\n");
    exit(1);
}

d6aSetAdmin();

try {
    OrderService::transition($orderId, 'CANCELLED', 'Admin cancel (Phase 6D1 concurrency race test)');
    echo "ADMIN_CANCEL_WON\n";
} catch (\Throwable $e) {
    echo 'ADMIN_CANCEL_REJECTED: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}
