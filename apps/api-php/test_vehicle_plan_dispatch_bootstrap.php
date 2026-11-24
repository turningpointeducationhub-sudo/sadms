<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Vehicle Plan DISPATCH (Phase 4) test harness.
 * Same approach as test_vehicle_plan_bootstrap.php: points the REAL,
 * unmodified core classes at an isolated throwaway local MySQL database
 * (sadms_vehicle_plan_dispatch_test, schema in
 * test_vehicle_plan_dispatch_schema.sql) and calls
 * VehiclePlanService::dispatchPlan() exactly as production would — which
 * means it also pulls in the REAL, unmodified OrderService/OrderStatus, so
 * dispatch is exercised through the actual stock/invoice/notification code,
 * not a stub.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_vehicle_plan_dispatch_test');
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

use App\Core\Auth;
use App\Core\Database;
use App\Support\Uuid;

const VPD_TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const VPD_TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const VPD_ADMIN_ID = 'a0000000-0000-0000-0000-000000000001';
const VPD_SE_ID = '50000000-0000-0000-0000-000000000001';
const VPD_USER_SE = '50000000-0000-0000-0000-000000000002';
const VPD_AREA_1 = 'a0000000-0000-0000-0000-00000000a001';
const VPD_ROUTE_1 = 'b0000000-0000-0000-0000-00000000b001';
const VPD_RETAILER_1 = 'c0000000-0000-0000-0000-00000000c001';
const VPD_VEHICLE_1 = 'd0000000-0000-0000-0000-00000000d001';
const VPD_PRODUCT_1 = 'f0000000-0000-0000-0000-00000000f001';
const VPD_PRODUCT_2 = 'f0000000-0000-0000-0000-00000000f002';

function vpdSetAdmin(string $tenant = VPD_TENANT_A): void
{
    Auth::set(['id' => VPD_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/** Fresh state for every scenario. */
function vpdSeedBase(): void
{
    // Vehicle Planning Phase 7F1/7F2 — deleted FIRST, same leaf-table
    // reasoning as test_delivery6a_bootstrap.php's d6aSeedBase(), and
    // guarded the same way: this database (sadms_vehicle_plan_dispatch_test)
    // is a separate, isolated per-suite database that never had the Phase
    // 7F1 migration applied, so an unconditional DELETE would fail with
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
        'vehicle_plan_orders', 'vehicle_plan_stops', 'vehicle_plans', 'vehicles',
        'order_status_history', 'notifications', 'stock_movements', 'invoices',
        'order_items', 'orders', 'products',
        'retailer_addresses', 'retailers', 'routes', 'areas', 'sales_executives',
        'number_sequences', 'audit_logs', 'document_seller_snapshots', 'users', 'tenants', // Document history (2026-09-22) -- FK into tenants.
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => VPD_TENANT_A, 'name' => 'Tenant A', 'state_code' => '27']);
    Database::insert('tenants', ['id' => VPD_TENANT_B, 'name' => 'Tenant B', 'state_code' => '27']);
    Database::insert('users', ['id' => VPD_ADMIN_ID, 'tenant_id' => VPD_TENANT_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN']);
    Database::insert('users', ['id' => VPD_USER_SE, 'tenant_id' => VPD_TENANT_A, 'name' => 'Asha Patil', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('sales_executives', ['id' => VPD_SE_ID, 'tenant_id' => VPD_TENANT_A, 'user_id' => VPD_USER_SE, 'employee_code' => 'EMP001']);

    Database::insert('areas', ['id' => VPD_AREA_1, 'tenant_id' => VPD_TENANT_A, 'code' => 'AR1', 'name' => 'North Zone']);
    Database::insert('routes', ['id' => VPD_ROUTE_1, 'tenant_id' => VPD_TENANT_A, 'area_id' => VPD_AREA_1, 'code' => 'RT1', 'name' => 'Route One']);
    Database::insert('retailers', ['id' => VPD_RETAILER_1, 'tenant_id' => VPD_TENANT_A, 'route_id' => VPD_ROUTE_1, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);

    Database::insert('vehicles', [
        'id' => VPD_VEHICLE_1, 'tenant_id' => VPD_TENANT_A, 'code' => 'VEH-1', 'registration_number' => 'MH12AB1234',
        'max_weight_kg' => '1000.000', 'max_volume_ltr' => '500.000',
        'default_driver_name' => 'Ramesh', 'default_driver_phone' => '9876543210', 'is_active' => 1,
    ]);

    Database::insert('products', ['id' => VPD_PRODUCT_1, 'tenant_id' => VPD_TENANT_A, 'name' => 'Product One', 'stock_qty' => '100.000']);
    Database::insert('products', ['id' => VPD_PRODUCT_2, 'tenant_id' => VPD_TENANT_A, 'name' => 'Product Two', 'stock_qty' => '100.000']);
}

/** @param array<string,mixed> $overrides */
function vpdSeedOrder(string $id, array $overrides = []): void
{
    Database::insert('orders', array_merge([
        'id' => $id,
        'tenant_id' => VPD_TENANT_A,
        'retailer_id' => VPD_RETAILER_1,
        'sales_executive_id' => VPD_SE_ID,
        'order_number' => 'SO/TEST/' . substr($id, -5),
        'status' => 'PACKED',
        'order_date' => '2026-09-01 10:00:00',
        'payment_status' => 'UNPAID',
        'subtotal' => '1000.00',
        'taxable_amount' => '1000.00',
        'total_amount' => '1000.00',
        'total_quantity' => '10.000',
        'total_weight_kg' => '50.000',
        'total_volume_ltr' => '20.000',
    ], $overrides));

    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $id, 'product_id' => VPD_PRODUCT_1,
        'product_name' => 'Product One', 'sku' => 'SKU1', 'unit_code' => 'KG',
        'quantity' => '10.000', 'weight_kg' => '50.000', 'volume_ltr' => '20.000',
    ]);
}

/** A second order_items line against a chosen product — used by the
 *  aggregate-stock-preflight scenarios. */
function vpdAddOrderItem(string $orderId, string $productId, string $quantity): void
{
    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $orderId, 'product_id' => $productId,
        'product_name' => 'Extra Item', 'sku' => 'SKU-X', 'unit_code' => 'KG',
        'quantity' => $quantity, 'weight_kg' => '0.000', 'volume_ltr' => '0.000',
    ]);
}

function vpdOrderRow(string $orderId): array
{
    return Database::selectOne('SELECT * FROM orders WHERE id = :id', ['id' => $orderId])
        ?? throw new \RuntimeException('missing order');
}

function vpdPlanRow(string $planId): array
{
    return Database::selectOne('SELECT * FROM vehicle_plans WHERE id = :id', ['id' => $planId])
        ?? throw new \RuntimeException('missing plan');
}

function vpoRow(string $planId, string $orderId): ?array
{
    return Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}

function vpdProductRow(string $productId): array
{
    return Database::selectOne('SELECT * FROM products WHERE id = :id', ['id' => $productId])
        ?? throw new \RuntimeException('missing product');
}
