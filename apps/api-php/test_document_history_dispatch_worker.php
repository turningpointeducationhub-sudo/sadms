<?php declare(strict_types=1);

/**
 * Standalone worker for test_document_history.php's concurrency check (5) — a genuinely separate OS
 * process/PDO connection dispatching a real order (raiseInvoice() -> DocumentSellerSnapshot::captureAtIssue())
 * racing a concurrent company-settings update in test_document_history_settings_worker.php, for the SAME
 * tenant. Mirrors test_delivery6b_safety_admin_cancel_worker.php's own established pattern exactly.
 *
 * Usage: php test_document_history_dispatch_worker.php <orderId> <adminUserId> <tenantId>
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_document_history_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/src/Support/Capabilities.php';
require __DIR__ . '/src/Domain/Stock.php';
require __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';

use App\Core\Auth;
use App\Core\Config;
use App\Domain\OrderService;

Config::load('/nonexistent.env');

[$orderId, $adminUserId, $tenantId] = [$argv[1], $argv[2], $argv[3]];
Auth::set(['id' => $adminUserId, 'tenant_id' => $tenantId, 'role' => 'SUPER_ADMIN']);

try {
    OrderService::transition($orderId, 'DISPATCHED', null);
    echo "DISPATCH_OK\n";
} catch (\Throwable $e) {
    echo 'DISPATCH_FAIL: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}
