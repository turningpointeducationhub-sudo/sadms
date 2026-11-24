<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Vehicle Plan (Phase 2) test harness. Same
 * approach as test_vehicle_bootstrap.php/test_payment_bootstrap.php: points
 * the REAL, unmodified core classes at an isolated throwaway local MySQL
 * database (sadms_vehicle_plan_test, schema in test_vehicle_plan_schema.sql)
 * and calls VehiclePlanService/VehiclePlanController exactly as production
 * would.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_vehicle_plan_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');

require __DIR__ . '/src/Core/Config.php';
require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Database.php';
require __DIR__ . '/src/Core/Router.php';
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
require __DIR__ . '/src/Domain/DocumentNumber.php';
require __DIR__ . '/src/Domain/DeliveryProgressClassifier.php';
require __DIR__ . '/src/Domain/VehiclePlanSnapshotReadService.php'; // Vehicle Planning Phase 7E3C1 -- summary()/productLoadingSummary()/detail() now use this.
require __DIR__ . '/src/Domain/VehiclePlanService.php';
require __DIR__ . '/src/Domain/PodEvidenceService.php'; // Vehicle Planning Phase 6E3 -- VehiclePlanService::detail() now calls PodEvidenceService::attachedEvidenceTypesByOrder()/derivePodStatus() for the podStatus field.
require __DIR__ . '/src/Domain/DeliveryItemProgressService.php'; // Vehicle Planning Phase 7E2B -- VehiclePlanController::eligibleOrders() now calls RemainingQuantityService, which calls this primitive.
require __DIR__ . '/src/Domain/RemainingQuantityService.php'; // Vehicle Planning Phase 7E2B -- see eligibleOrders()'s own additive remainingQuantity/remainingWeightKg fields.
require __DIR__ . '/src/Http/Controllers/VehiclePlanController.php';

use App\Core\Auth;
use App\Core\Database;
use App\Support\Uuid;

const VP_TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const VP_TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const VP_ADMIN_ID = 'a0000000-0000-0000-0000-000000000001';
const VP_SE_ID = '50000000-0000-0000-0000-000000000001';
const VP_USER_SE = '50000000-0000-0000-0000-000000000002';
const VP_AREA_1 = 'a0000000-0000-0000-0000-00000000a001';
const VP_AREA_2 = 'a0000000-0000-0000-0000-00000000a002';
const VP_ROUTE_1 = 'b0000000-0000-0000-0000-00000000b001';
const VP_ROUTE_2 = 'b0000000-0000-0000-0000-00000000b002';
const VP_RETAILER_1 = 'c0000000-0000-0000-0000-00000000c001';
const VP_RETAILER_2 = 'c0000000-0000-0000-0000-00000000c002';
const VP_VEHICLE_1 = 'd0000000-0000-0000-0000-00000000d001';
const VP_VEHICLE_INACTIVE = 'd0000000-0000-0000-0000-00000000d0ff';

function vpSetAdmin(string $tenant = VP_TENANT_A): void
{
    Auth::set(['id' => VP_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

function vpSetExecutive(): void
{
    Auth::set(['id' => VP_USER_SE, 'tenant_id' => VP_TENANT_A, 'role' => 'SALES_EXECUTIVE', 'sales_executive_id' => VP_SE_ID]);
}

function vpSetRetailer(): void
{
    Auth::set(['id' => 'retailer-user', 'tenant_id' => VP_TENANT_A, 'role' => 'RETAILER', 'retailer_id' => VP_RETAILER_1]);
}

/** Fresh state for every scenario. */
function vpSeedBase(): void
{
    // Vehicle Planning Phase 7F1/7F2 — deleted FIRST, same leaf-table
    // reasoning as test_delivery6a_bootstrap.php's d6aSeedBase(), and
    // guarded the same way: this database (sadms_vehicle_plan_test) is a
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
        // Vehicle Planning Phase 7E2B/7E2C — deleted first, same reasoning
        // d6aSeedBase() documents for its own identical ordering: all three
        // carry a plain (RESTRICT) FK into vehicle_plan_orders/order_items/
        // orders, so deleting those parents first would fail once any test
        // in this file starts inserting rows here.
        'vehicle_plan_order_items', 'partial_delivery_closures', 'delivery_event_items',
        'vehicle_plan_orders', 'vehicle_plan_stops', 'vehicle_plans', 'vehicles', 'order_items', 'orders',
        'retailer_addresses', 'retailers', 'routes', 'areas', 'sales_executives',
        'number_sequences', 'audit_logs', 'document_seller_snapshots', 'users', 'tenants', // Document history (2026-09-22) -- FK into tenants.
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => VP_TENANT_A, 'name' => 'Tenant A']);
    Database::insert('tenants', ['id' => VP_TENANT_B, 'name' => 'Tenant B']);
    Database::insert('users', ['id' => VP_ADMIN_ID, 'tenant_id' => VP_TENANT_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN']);
    Database::insert('users', ['id' => VP_USER_SE, 'tenant_id' => VP_TENANT_A, 'name' => 'Asha Patil', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('sales_executives', ['id' => VP_SE_ID, 'tenant_id' => VP_TENANT_A, 'user_id' => VP_USER_SE, 'employee_code' => 'EMP001']);

    Database::insert('areas', ['id' => VP_AREA_1, 'tenant_id' => VP_TENANT_A, 'code' => 'AR1', 'name' => 'North Zone']);
    Database::insert('areas', ['id' => VP_AREA_2, 'tenant_id' => VP_TENANT_A, 'code' => 'AR2', 'name' => 'South Zone']);
    Database::insert('routes', ['id' => VP_ROUTE_1, 'tenant_id' => VP_TENANT_A, 'area_id' => VP_AREA_1, 'code' => 'RT1', 'name' => 'Route One']);
    Database::insert('routes', ['id' => VP_ROUTE_2, 'tenant_id' => VP_TENANT_A, 'area_id' => VP_AREA_2, 'code' => 'RT2', 'name' => 'Route Two']);

    Database::insert('retailers', ['id' => VP_RETAILER_1, 'tenant_id' => VP_TENANT_A, 'route_id' => VP_ROUTE_1, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
    Database::insert('retailers', ['id' => VP_RETAILER_2, 'tenant_id' => VP_TENANT_A, 'route_id' => VP_ROUTE_2, 'shop_name' => 'Shop Two', 'code' => 'SHOP2']);
    Database::insert('retailer_addresses', ['id' => Uuid::v4(), 'retailer_id' => VP_RETAILER_1, 'address_line1' => '12 MG Road', 'city' => 'Pune', 'pincode' => '411001', 'is_default' => 1]);

    Database::insert('vehicles', [
        'id' => VP_VEHICLE_1, 'tenant_id' => VP_TENANT_A, 'code' => 'VEH-1', 'registration_number' => 'MH12AB1234',
        'max_weight_kg' => '1000.000', 'max_volume_ltr' => '500.000',
        'default_driver_name' => 'Ramesh', 'default_driver_phone' => '9876543210', 'is_active' => 1,
    ]);
    Database::insert('vehicles', [
        'id' => VP_VEHICLE_INACTIVE, 'tenant_id' => VP_TENANT_A, 'code' => 'VEH-OFF', 'registration_number' => 'MH12ZZ0000',
        'max_weight_kg' => '500.000', 'max_volume_ltr' => '300.000', 'is_active' => 0,
    ]);
}

/** @param array<string,mixed> $overrides */
function vpSeedOrder(string $id, array $overrides = []): void
{
    $order = array_merge([
        'id' => $id,
        'tenant_id' => VP_TENANT_A,
        'retailer_id' => VP_RETAILER_1,
        'sales_executive_id' => VP_SE_ID,
        'order_number' => 'SO/TEST/' . substr($id, -5),
        'status' => 'PACKED', // P35: only Packed orders can be planned (was APPROVED)
        'order_date' => '2026-09-01 10:00:00',
        'total_amount' => '1000.00',
        'total_quantity' => '10.000',
        'total_weight_kg' => '50.000',
        'total_volume_ltr' => '20.000',
    ], $overrides);

    Database::insert('orders', $order);

    // Vehicle Planning Phase 7E3C1 — the single order_items line's own
    // quantity/weight_kg/volume_ltr must stay consistent with whatever
    // total_quantity/total_weight_kg/total_volume_ltr overrides the caller
    // passed above: VehiclePlanService::summary()/productLoadingSummary()/
    // detail() now read trip totals from order_items (via
    // VehiclePlanSnapshotReadService's legacy-fallback branch, since this
    // helper never calls addOrderToPlan() with a real snapshot), not from
    // orders.total_* directly — a caller overriding one without the other
    // would silently create an internally-inconsistent fixture that this
    // phase's own read-source switch would then correctly, if confusingly,
    // expose.
    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $id, 'product_id' => 'prod0001-0000-0000-0000-000000000001',
        'product_name' => 'Test Product', 'sku' => 'SKU1', 'unit_code' => 'KG',
        'quantity' => $order['total_quantity'], 'weight_kg' => $order['total_weight_kg'], 'volume_ltr' => $order['total_volume_ltr'],
    ]);
}

function vpoRow(string $planId, string $orderId): ?array
{
    return Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}

function vpPlanRow(string $planId): array
{
    return Database::selectOne('SELECT * FROM vehicle_plans WHERE id = :id', ['id' => $planId])
        ?? throw new \RuntimeException('missing plan');
}
