<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Delivery Stops / Retailer GPS Snapshots
 * (Vehicle Planning Phase 5B) test harness. Same real-DB, real-code
 * approach as test_driver_bootstrap.php: points the REAL, unmodified core
 * classes at an isolated throwaway local MySQL database
 * (sadms_stops_test, schema in test_vehicle_plan_stops_schema.sql).
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_stops_test');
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

use App\Core\Auth;
use App\Core\Database;
use App\Support\Uuid;

const SP_TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const SP_TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const SP_ADMIN_ID = 'a0000000-0000-0000-0000-000000000001';
const SP_VEHICLE_1 = 'd0000000-0000-0000-0000-00000000d001';
const SP_PRODUCT_1 = 'e0000000-0000-0000-0000-00000000e001';

function spSetAdmin(string $tenant = SP_TENANT_A): void
{
    Auth::set(['id' => SP_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/** Fresh state for every scenario. */
function spSeedBase(): void
{
    // Vehicle Planning Phase 7F1/7F2 — deleted FIRST, same leaf-table
    // reasoning as test_delivery6a_bootstrap.php's d6aSeedBase(), and
    // guarded the same way: this database (sadms_stops_test) is a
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

    Database::insert('tenants', ['id' => SP_TENANT_A, 'name' => 'Tenant A', 'slug' => 'tenant-a', 'is_active' => 1]);
    Database::insert('tenants', ['id' => SP_TENANT_B, 'name' => 'Tenant B', 'slug' => 'tenant-b', 'is_active' => 1]);
    Database::insert('users', [
        'id' => SP_ADMIN_ID, 'tenant_id' => SP_TENANT_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN',
        'password_hash' => password_hash('adminpass', PASSWORD_BCRYPT),
    ]);

    Database::insert('vehicles', [
        'id' => SP_VEHICLE_1, 'tenant_id' => SP_TENANT_A, 'code' => 'VEH-1', 'registration_number' => 'MH12AB1234',
        'max_weight_kg' => '5000.000', 'max_volume_ltr' => '5000.000',
        'default_driver_name' => 'Vehicle Default Driver', 'default_driver_phone' => '9000000000', 'is_active' => 1,
    ]);

    Database::insert('products', [
        'id' => SP_PRODUCT_1, 'tenant_id' => SP_TENANT_A, 'name' => 'Test Product', 'stock_qty' => '10000.000',
    ]);
}

/** @param array<string,mixed> $overrides */
function spSeedRetailer(string $id, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'tenant_id' => SP_TENANT_A,
        'route_id' => null,
        'shop_name' => 'Retailer ' . substr($id, -4),
        'code' => 'RET-' . substr($id, -4),
    ], $overrides);

    Database::insert('retailers', $row);

    return $row;
}

/** @param array<string,mixed> $overrides */
function spSeedAddress(string $id, string $retailerId, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'retailer_id' => $retailerId,
        'address_line1' => '123 Main Street',
        'city' => 'Pune',
        'pincode' => '411001',
        'latitude' => '18.5204300',
        'longitude' => '73.8567400',
        'is_default' => 1,
    ], $overrides);

    Database::insert('retailer_addresses', $row);

    return $row;
}

/** @param array<string,mixed> $overrides */
function spSeedOrder(string $id, string $retailerId, ?string $addressId, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'tenant_id' => SP_TENANT_A,
        'retailer_id' => $retailerId,
        'delivery_address_id' => $addressId,
        'order_number' => 'ORD-' . substr($id, -4),
        'status' => 'PACKED', // P35: only Packed orders can be planned (was APPROVED)
        'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '1000.00',
        'total_quantity' => '10.000',
        'total_weight_kg' => '10.000',
        'total_volume_ltr' => '10.000',
    ], $overrides);

    Database::insert('orders', $row);

    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $id, 'product_id' => SP_PRODUCT_1,
        'product_name' => 'Test Product', 'sku' => 'SKU-1', 'unit_code' => 'PCS',
        'quantity' => '10.000', 'weight_kg' => '10.000', 'volume_ltr' => '10.000',
    ]);

    return $row;
}

function spPlanRow(string $planId): array
{
    return Database::selectOne('SELECT * FROM vehicle_plans WHERE id = :id', ['id' => $planId])
        ?? throw new \RuntimeException('missing plan');
}

function spStopRows(string $planId): array
{
    return Database::select(
        'SELECT * FROM vehicle_plan_stops WHERE vehicle_plan_id = :p ORDER BY sequence_no ASC',
        ['p' => $planId]
    );
}

function spVpoRow(string $planId, string $orderId): ?array
{
    return Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}
