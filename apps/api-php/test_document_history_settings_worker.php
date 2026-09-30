<?php declare(strict_types=1);

/**
 * Standalone worker for test_document_history.php's concurrency check (5) — a genuinely separate OS
 * process/PDO connection performing the SAME locked read-then-write CompanyController::update() itself does
 * (`SELECT ... FOR UPDATE` on the tenants row, then an UPDATE), racing a concurrent dispatch in
 * test_document_history_dispatch_worker.php for the SAME tenant.
 *
 * Usage: php test_document_history_settings_worker.php <adminUserId> <tenantId>
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_document_history_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;

Config::load('/nonexistent.env');

[$adminUserId, $tenantId] = [$argv[1], $argv[2]];
Auth::set(['id' => $adminUserId, 'tenant_id' => $tenantId, 'role' => 'SUPER_ADMIN']);

try {
    Database::transaction(function () use ($tenantId): void {
        Database::selectOne('SELECT * FROM tenants WHERE id = :id FOR UPDATE', ['id' => $tenantId]);
        Database::update('tenants', ['name' => 'Race After', 'gstin' => '27BBBBB1111B1Z2'], 'id = :id', ['id' => $tenantId]);
    });
    echo "SETTINGS_OK\n";
} catch (\Throwable $e) {
    echo 'SETTINGS_FAIL: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}
