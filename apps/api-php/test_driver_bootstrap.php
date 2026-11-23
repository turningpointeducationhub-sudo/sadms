<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Driver Master / Driver assignment / Driver auth
 * (Vehicle Planning Phase 5A) test harness. Same real-DB, real-code approach
 * as test_vehicle_plan_bootstrap.php: points the REAL, unmodified core
 * classes at an isolated throwaway local MySQL database
 * (sadms_driver_test, schema in test_driver_schema.sql).
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_driver_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');

require __DIR__ . '/src/Core/Config.php';
require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Database.php';
require __DIR__ . '/src/Core/Router.php';
require __DIR__ . '/src/Core/Jwt.php';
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
require __DIR__ . '/src/Support/Gst.php';
require __DIR__ . '/src/Domain/DocumentNumber.php';
require __DIR__ . '/src/Domain/OrderStatus.php';
require __DIR__ . '/src/Domain/OrderService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php'; // Document history (2026-09-22) -- raiseInvoice() now calls DocumentSellerSnapshot::captureAtIssue(), which needs this.
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require __DIR__ . '/src/Domain/DeliveryProgressClassifier.php';
require __DIR__ . '/src/Domain/DeliveryItemProgressService.php'; // Vehicle Planning Phase 7E2C -- VehiclePlanService::addOrderToPlan() now calls RemainingQuantityService, which calls this primitive.
require __DIR__ . '/src/Domain/RemainingQuantityService.php'; // Vehicle Planning Phase 7E2C -- addOrderToPlan()'s own item-snapshot write.
require __DIR__ . '/src/Domain/VehiclePlanSnapshotReadService.php'; // Vehicle Planning Phase 7E3C1 -- summary()/productLoadingSummary()/detail() now use this.
require __DIR__ . '/src/Domain/VehiclePlanService.php';
require __DIR__ . '/src/Domain/PodEvidenceService.php'; // Vehicle Planning Phase 6E3 -- VehiclePlanService::detail() now calls PodEvidenceService::attachedEvidenceTypesByOrder()/derivePodStatus() for the podStatus field.
require __DIR__ . '/src/Http/Controllers/VehiclePlanController.php';
require __DIR__ . '/src/Http/Controllers/DriverController.php';
require __DIR__ . '/src/Http/Controllers/AuthController.php';

use App\Core\Auth;
use App\Core\Database;
use App\Support\Uuid;

const DR_TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const DR_TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const DR_ADMIN_ID = 'a0000000-0000-0000-0000-000000000001';
const DR_VEHICLE_1 = 'd0000000-0000-0000-0000-00000000d001';

function drSetAdmin(string $tenant = DR_TENANT_A): void
{
    Auth::set(['id' => DR_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/** Fresh state for every scenario. */
function drSeedBase(): void
{
    // Vehicle Planning Phase 7F1/7F2 — deleted FIRST, same leaf-table
    // reasoning as test_delivery6a_bootstrap.php's d6aSeedBase(), and
    // guarded the same way: this database (sadms_driver_test) is a
    // separate, isolated per-suite database that never had the Phase 7F1
    // migration applied, so an unconditional DELETE would fail with
    // "table doesn't exist" here even though it's needed for
    // sadms_delivery6a_test.
    $returnTablesExist = (int) Database::scalar(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'delivery_rejection_returns'"
    ) > 0;
    foreach (($returnTablesExist ? ['delivery_return_reconsumptions', 'delivery_rejection_returns'] : []) as $table) {
        Database::run("DELETE FROM `$table`");
    }
    // P28b — trip_return_expectations (written by Complete Plan) references vehicle_plan_orders/orders/order_items,
    // all deleted below; cleared right after the return records that reference it. Guarded like the tables above.
    if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations'") > 0) {
        Database::run('DELETE FROM trip_return_expectations');
        // P28b control row back to a fresh M12 (go-live not recorded, writes active, legacy exception disabled).
        if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_reconciliation_control'") > 0) {
            Database::run('REPLACE INTO trip_reconciliation_control (id) VALUES (1)');
        }
    }

    foreach ([
        // Vehicle Planning Phase 7E2C — deleted first, same RESTRICT-FK
        // ordering reasoning d6aSeedBase() documents for itself: each holds
        // a plain FK into vehicle_plan_orders/orders/order_items, deleted
        // later in this same list.
        'vehicle_plan_order_items', 'partial_delivery_closures', 'delivery_event_items',
        'vehicle_plan_orders', 'vehicle_plan_stops', 'vehicle_plans', 'vehicles', 'drivers',
        'order_status_history', 'notifications', 'stock_movements', 'invoices',
        'order_items', 'orders', 'products',
        'retailer_addresses', 'retailers', 'routes', 'areas',
        'sales_executives', 'number_sequences', 'audit_logs',
        'refresh_tokens', 'login_attempts', 'document_seller_snapshots', 'users', 'tenants', // Document history (2026-09-22) -- FK into tenants.
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => DR_TENANT_A, 'name' => 'Tenant A', 'slug' => 'tenant-a', 'is_active' => 1]);
    Database::insert('tenants', ['id' => DR_TENANT_B, 'name' => 'Tenant B', 'slug' => 'tenant-b', 'is_active' => 1]);
    Database::insert('users', [
        'id' => DR_ADMIN_ID, 'tenant_id' => DR_TENANT_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN',
        'password_hash' => password_hash('adminpass', PASSWORD_BCRYPT),
    ]);

    Database::insert('vehicles', [
        'id' => DR_VEHICLE_1, 'tenant_id' => DR_TENANT_A, 'code' => 'VEH-1', 'registration_number' => 'MH12AB1234',
        'max_weight_kg' => '1000.000', 'max_volume_ltr' => '500.000',
        'default_driver_name' => 'Vehicle Default Driver', 'default_driver_phone' => '9000000000', 'is_active' => 1,
    ]);
}

/** @param array<string,mixed> $overrides */
function drSeedDriver(string $id, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'tenant_id' => DR_TENANT_A,
        'user_id' => null,
        'code' => 'DRV-' . substr($id, -4),
        'name' => 'Test Driver',
        'phone' => '9123456780',
        'license_number' => null,
        'notes' => null,
        'is_active' => 1,
        'deleted_at' => null,
    ], $overrides);

    Database::insert('drivers', $row);

    return $row;
}

function drDriverRow(string $id): ?array
{
    return Database::selectOne('SELECT * FROM drivers WHERE id = :id', ['id' => $id]);
}

function drPlanRow(string $planId): array
{
    return Database::selectOne('SELECT * FROM vehicle_plans WHERE id = :id', ['id' => $planId])
        ?? throw new \RuntimeException('missing plan');
}

function drUserRow(string $id): ?array
{
    return Database::selectOne('SELECT * FROM users WHERE id = :id', ['id' => $id]);
}
