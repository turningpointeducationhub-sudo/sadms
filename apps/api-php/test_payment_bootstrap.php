<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Payment / Collection tracking local test harness.
 *
 * Same approach as test_retailer_destroy_bootstrap.php / test_order_summary_
 * bootstrap.php: no PHPUnit exists in this project, so this points the REAL,
 * unmodified Database.php/Auth.php/Config.php/Request.php/Response.php/
 * Audit.php/Clock.php/Uuid.php/Money.php/OrderStatus.php/OrderService.php at
 * an isolated throwaway local MySQL database (sadms_payment_test, schema in
 * test_payment_schema.sql — the exact live production `payments` shape plus
 * the additive migration columns) and calls PaymentService/PaymentController
 * exactly as production would.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_payment_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');

require __DIR__ . '/src/Core/Config.php';
require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Database.php';
require __DIR__ . '/src/Core/Auth.php';
require __DIR__ . '/src/Core/Request.php';
require __DIR__ . '/src/Core/Response.php';
require __DIR__ . '/src/Core/Validator.php';
require __DIR__ . '/src/Core/ListQuery.php';
require __DIR__ . '/src/Core/Presenter.php';
require __DIR__ . '/src/Core/Audit.php';
require __DIR__ . '/src/Support/Clock.php';
require __DIR__ . '/src/Support/Money.php';
require __DIR__ . '/src/Support/Uuid.php';
require __DIR__ . '/src/Domain/OrderStatus.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php'; // Refund register (2026-09-25) -- PaymentService::summaryForOrder() reads the shared calculation.
require_once __DIR__ . '/src/Domain/PaymentService.php';
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require __DIR__ . '/src/Domain/OrderService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php'; // Document history (2026-09-22) -- raiseInvoice() now calls DocumentSellerSnapshot::captureAtIssue(), which needs this.
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require __DIR__ . '/src/Http/Controllers/PaymentController.php';

use App\Core\Auth;
use App\Core\Database;

const TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

const ADMIN_ID = 'admin000-0000-0000-0000-000000000001';

const SE_1 = 'se111111-1111-1111-1111-111111111111';
const SE_2 = 'se222222-2222-2222-2222-222222222222';
const USER_SE1 = 'use11111-1111-1111-1111-111111111111';
const USER_SE2 = 'use22222-2222-2222-2222-222222222222';

const RETAILER_1 = 'r1111111-1111-1111-1111-111111111111';
const RETAILER_2 = 'r2222222-2222-2222-2222-222222222222';

function setAdmin(): void
{
    Auth::set(['id' => ADMIN_ID, 'tenant_id' => TENANT_A, 'role' => 'SUPER_ADMIN']);
}

function setExecutive(string $salesExecutiveId): void
{
    $userId = $salesExecutiveId === SE_1 ? USER_SE1 : USER_SE2;
    Auth::set([
        'id' => $userId, 'tenant_id' => TENANT_A, 'role' => 'SALES_EXECUTIVE',
        'sales_executive_id' => $salesExecutiveId,
    ]);
}

function setRetailer(string $retailerId): void
{
    Auth::set([
        'id' => 'retailer-user-id', 'tenant_id' => TENANT_A, 'role' => 'RETAILER',
        'retailer_id' => $retailerId,
    ]);
}

/** Fresh state for every scenario — every test file using this bootstrap seeds its own orders on top of this base data. */
function seedBase(): void
{
    // Refund register (2026-09-25): refunds reference orders/users, and supersedes_refund_id is self-referencing,
    // so break self-references then clear them first. Guarded — not every database this bootstrap can point at has
    // the migration (same pattern as test_delivery6a_bootstrap.php).
    if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'refunds'") > 0) {
        Database::run('UPDATE refunds SET supersedes_refund_id = NULL');
        Database::run('DELETE FROM refunds');
    }
    foreach (['payments', 'order_status_history', 'orders', 'sales_executives', 'retailers', 'document_seller_snapshots', 'users', 'tenants', 'audit_logs'] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('tenants', ['id' => TENANT_B, 'name' => 'Tenant B']);

    Database::insert('users', ['id' => USER_SE1, 'tenant_id' => TENANT_A, 'name' => 'Asha Patil', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('users', ['id' => USER_SE2, 'tenant_id' => TENANT_A, 'name' => 'Ravi Shah', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('users', ['id' => ADMIN_ID, 'tenant_id' => TENANT_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN']);

    Database::insert('sales_executives', ['id' => SE_1, 'tenant_id' => TENANT_A, 'user_id' => USER_SE1, 'employee_code' => 'EMP001']);
    Database::insert('sales_executives', ['id' => SE_2, 'tenant_id' => TENANT_A, 'user_id' => USER_SE2, 'employee_code' => 'EMP002']);

    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
    Database::insert('retailers', ['id' => RETAILER_2, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop Two', 'code' => 'SHOP2']);
}

/** @param array<string,mixed> $overrides */
function seedOrder(string $id, array $overrides = []): void
{
    Database::insert('orders', array_merge([
        'id' => $id,
        'tenant_id' => TENANT_A,
        'retailer_id' => RETAILER_1,
        'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/' . substr($id, -5),
        'status' => 'APPROVED',
        'order_date' => '2026-09-01 10:00:00',
        'total_amount' => '1000.00',
    ], $overrides));
}

function orderRow(string $id): array
{
    return Database::selectOne('SELECT * FROM orders WHERE id = :id', ['id' => $id]) ?? throw new \RuntimeException('missing order');
}

function paymentCount(): int
{
    return (int) Database::scalar('SELECT COUNT(*) FROM payments');
}
