<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Delivery Execution Foundation (Vehicle
 * Planning Phase 6A) test harness. Same real-DB, real-code approach as
 * every prior Vehicle Planning test harness: points the REAL, unmodified
 * core classes at an isolated throwaway local MySQL database
 * (sadms_delivery6a_test, schema in test_delivery6a_schema.sql).
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_delivery6a_test');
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
require __DIR__ . '/src/Domain/DriverPortalService.php';
require __DIR__ . '/src/Http/Controllers/VehiclePlanController.php';
require __DIR__ . '/src/Http/Controllers/DriverController.php';
require __DIR__ . '/src/Http/Controllers/DriverPortalController.php';

use App\Core\Auth;
use App\Core\Database;
use App\Support\Uuid;

const D6A_TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const D6A_TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const D6A_ADMIN_ID = 'a0000000-0000-0000-0000-000000000001';
const D6A_VEHICLE_1 = 'd0000000-0000-0000-0000-00000000d001';
const D6A_PRODUCT_1 = 'e0000000-0000-0000-0000-00000000e001';

function d6aSetAdmin(string $tenant = D6A_TENANT_A): void
{
    Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/** Fresh state for every scenario. */
function d6aSeedBase(): void
{
    // Vehicle Planning Phase 7F1/7F2 — delivery_return_reconsumptions/
    // delivery_rejection_returns deleted FIRST of all, same reasoning as
    // every other entry in the list below: both are leaf tables nothing
    // else references (reconsumptions holds a plain FK into
    // rejection_returns itself, so it must go before it), and both hold
    // plain FKs into delivery_event_items/vehicle_plan_orders/orders/
    // order_items/products/stock_movements — every one of which is deleted
    // later in this same function. Without this, a stray row left by a
    // sibling suite sharing this same database (e.g. any of the Phase 7F2
    // delivery-return test files) would fail the `delivery_event_items`
    // delete below with a real integrity-constraint violation.
    //
    // Guarded by an existence check (unlike every other table in this
    // function) because this database (sadms_delivery6a_test) is one of
    // SEVERAL separate per-suite throwaway databases this codebase's test
    // files use, and Phase 7F1's migration was only ever applied to this
    // one — an unconditional DELETE would break every other suite's own
    // isolated database, which never had these two tables created at all.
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

    // 2026-09-25 refund register — same guarded-existence reasoning as
    // delivery_rejection_returns above (this migration may not be applied
    // to every database this bootstrap file could in principle be pointed
    // at). Two statements, not one: refunds.supersedes_refund_id is a
    // SELF-referencing FK, so a plain `DELETE FROM refunds` fails the
    // moment ANY corrected-with-replacement row exists from a prior run
    // sharing this database (confirmed directly -- a bare full-table
    // DELETE throws "Cannot delete or update a parent row" on
    // fk_refunds_supersedes) -- the UPDATE breaks every self-reference
    // first, so the DELETE that follows has nothing left to violate.
    $refundsTableExists = (int) Database::scalar(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'refunds'"
    ) > 0;
    if ($refundsTableExists) {
        Database::run('UPDATE refunds SET supersedes_refund_id = NULL');
        Database::run('DELETE FROM refunds');
    }

    foreach ([
        // Vehicle Planning Phase 7B — credit_note_items/credit_notes/
        // delivery_event_items first, for the exact same reason pod_evidence
        // is first below: each carries a plain (RESTRICT, or CASCADE-from-
        // credit_notes for credit_note_items) FK into a table deleted later
        // in this same list (invoices, orders, delivery_events, order_items),
        // so deleting those parents first would fail with a real integrity-
        // constraint violation the moment ANY sibling suite sharing this same
        // database (e.g. test_delivery7b.php) has left rows behind.
        // Vehicle Planning Phase 7E2C — vehicle_plan_order_items/
        // partial_delivery_closures deleted here too, same RESTRICT-FK
        // ordering reasoning: both hold a plain FK into vehicle_plan_orders/
        // orders/order_items, deleted later in this same list. Without this,
        // a stray row left by a sibling suite sharing this database (e.g.
        // test_remaining_quantity.php) would leak into any addOrderToPlan()
        // call's own remaining-quantity calculation.
        'vehicle_plan_order_items', 'partial_delivery_closures',
        'credit_note_items', 'credit_notes', 'delivery_event_items',
        // pod_evidence first — it holds a plain (RESTRICT) FK into
        // delivery_events, so deleting delivery_events first would fail
        // with a real integrity-constraint violation the moment an earlier
        // scenario (in this file or a sibling suite sharing this same
        // database, e.g. test_delivery6e1.php/test_delivery6e3.php) has
        // left any pod_evidence rows behind. Mirrors d6e1SeedBase()'s own
        // identical ordering and reasoning in test_delivery6e1_bootstrap.php.
        'pod_evidence',
        'delivery_events', 'vehicle_plan_orders', 'vehicle_plan_stops', 'vehicle_plans', 'vehicles', 'drivers', 'godowns',
        'targets', 'payments', 'order_status_history', 'notifications', 'stock_movements', 'invoices',
        'order_items', 'orders', 'products',
        'retailer_addresses', 'retailers', 'routes', 'areas',
        'sales_executives', 'number_sequences', 'audit_logs',
        'refresh_tokens', 'login_attempts', 'document_seller_snapshots', 'users', 'tenants', // Document history (2026-09-22) -- FK into tenants.
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => D6A_TENANT_A, 'name' => 'Tenant A', 'slug' => 'tenant-a', 'is_active' => 1]);
    Database::insert('tenants', ['id' => D6A_TENANT_B, 'name' => 'Tenant B', 'slug' => 'tenant-b', 'is_active' => 1]);
    Database::insert('users', [
        'id' => D6A_ADMIN_ID, 'tenant_id' => D6A_TENANT_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN',
        'password_hash' => password_hash('adminpass', PASSWORD_BCRYPT),
    ]);

    Database::insert('vehicles', [
        'id' => D6A_VEHICLE_1, 'tenant_id' => D6A_TENANT_A, 'code' => 'VEH-1', 'registration_number' => 'MH12AB1234',
        'max_weight_kg' => '5000.000', 'max_volume_ltr' => '5000.000',
        'default_driver_name' => 'Vehicle Default Driver', 'default_driver_phone' => '9000000000', 'is_active' => 1,
    ]);

    Database::insert('products', [
        'id' => D6A_PRODUCT_1, 'tenant_id' => D6A_TENANT_A, 'name' => 'Test Product', 'stock_qty' => '10000.000',
    ]);
}

/** @param array<string,mixed> $overrides */
function d6aSeedDriver(string $id, string $userId, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'tenant_id' => D6A_TENANT_A,
        'user_id' => $userId,
        'code' => 'DRV-' . substr($id, -4),
        'name' => 'Test Driver',
        'phone' => '9123456780',
        'is_active' => 1,
        'deleted_at' => null,
    ], $overrides);

    Database::insert('drivers', $row);

    return $row;
}

/** A DRIVER-role user linked to a driver row, ready for Auth::set(). */
function d6aSeedDriverUser(string $userId, string $tenant = D6A_TENANT_A): array
{
    $row = [
        'id' => $userId, 'tenant_id' => $tenant, 'name' => 'Test Driver', 'role' => 'DRIVER',
        'password_hash' => password_hash('driverpass', PASSWORD_BCRYPT),
    ];
    Database::insert('users', $row);

    return $row;
}

function d6aSetDriver(string $userId, string $driverId, string $tenant = D6A_TENANT_A): void
{
    Auth::set(['id' => $userId, 'tenant_id' => $tenant, 'role' => 'DRIVER', 'driver_id' => $driverId]);
}

/** @param array<string,mixed> $overrides */
function d6aSeedRetailer(string $id, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'tenant_id' => D6A_TENANT_A,
        'route_id' => null,
        'shop_name' => 'Retailer ' . substr($id, -4),
        'code' => 'RET-' . substr($id, -4),
        'phone' => '9988776655',
    ], $overrides);

    Database::insert('retailers', $row);

    return $row;
}

/** @param array<string,mixed> $overrides */
function d6aSeedAddress(string $id, string $retailerId, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'retailer_id' => $retailerId,
        'address_line1' => '123 Main Street',
        'city' => 'Pune',
        'pincode' => '411001',
        'state_code' => '27',
        'latitude' => '18.5204300',
        'longitude' => '73.8567400',
        'is_default' => 1,
    ], $overrides);

    Database::insert('retailer_addresses', $row);

    return $row;
}

/** @param array<string,mixed> $overrides */
function d6aSeedOrder(string $id, string $retailerId, ?string $addressId, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'tenant_id' => D6A_TENANT_A,
        'retailer_id' => $retailerId,
        // production's `orders.placed_by_user_id` is NOT NULL with no
        // default (an order always has a placer) -- defaulted here to the
        // always-seeded admin user so every existing caller of this helper
        // keeps working without having to know about this column; a caller
        // testing placed-by-specific behavior can still override it.
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => $addressId,
        'order_number' => 'ORD-' . substr($id, -4),
        'status' => 'APPROVED',
        'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '1000.00',
        'total_quantity' => '10.000',
        'total_weight_kg' => '10.000',
        'total_volume_ltr' => '10.000',
    ], $overrides);

    Database::insert('orders', $row);

    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $id, 'product_id' => D6A_PRODUCT_1,
        'product_name' => 'Test Product', 'sku' => 'SKU-1', 'unit_code' => 'PCS',
        'quantity' => '10.000', 'weight_kg' => '10.000', 'volume_ltr' => '10.000',
    ]);

    return $row;
}

/**
 * Directly inserts a DRAFT plan already assigned to a driver and moves it
 * to the requested status — bypassing the HTTP layer for setup speed, the
 * same shortcut every prior Vehicle Planning test harness takes for
 * fixture construction (only the scenario UNDER TEST goes through the
 * real controller/router).
 *
 * @param list<string> $orderIds
 */
function d6aBuildAssignedPlan(string $planId, string $driverId, array $orderIds, string $status = 'DISPATCHED', array $overrides = []): void
{
    d6aSetAdmin();

    Database::insert('vehicle_plans', array_merge([
        'id' => $planId,
        'tenant_id' => D6A_TENANT_A,
        'plan_number' => 'VP-' . substr($planId, -4),
        'plan_date' => date('Y-m-d'),
        'vehicle_id' => D6A_VEHICLE_1,
        'driver_name' => 'Test Driver',
        'driver_phone' => '9123456780',
        'driver_id' => $driverId,
        'vehicle_registration_number' => 'MH12AB1234',
        'status' => 'DRAFT',
        'created_by_user_id' => D6A_ADMIN_ID,
    ], $overrides));

    // P35 — only Packed orders can be newly planned; a fixture still Approved is packed first, as the godown would.
    foreach ($orderIds as $orderId) {
        Database::update('orders', ['status' => 'PACKED'], "id = :id AND status = 'APPROVED'", ['id' => $orderId]);
    }

    foreach ($orderIds as $orderId) {
        \App\Domain\VehiclePlanService::addOrder($planId, $orderId);
    }

    if ($status !== 'DRAFT') {
        \App\Domain\VehiclePlanService::transitionToPlanned($planId);
    }
    if ($status === 'DISPATCHED') {
        \App\Domain\VehiclePlanService::dispatchPlan($planId);
    }
    if ($status === 'CANCELLED') {
        \App\Domain\VehiclePlanService::cancel($planId, 'Test cancellation');
    }
}

/**
 * Returns the vehicle_plan_stops.id for the (only) stop d6aBuildAssignedPlan's
 * addOrder() calls create for a given order — the real, unmodified
 * addOrder()/stop-grouping logic already assigns one, this just reads it
 * back for a test to reference.
 */
function d6aStopIdForOrder(string $orderId): string
{
    $stopId = Database::scalar(
        'SELECT vehicle_plan_stop_id FROM vehicle_plan_orders WHERE order_id = :o',
        ['o' => $orderId]
    );

    if ($stopId === null) {
        throw new \RuntimeException("No stop resolved for order $orderId — was it added to a plan?");
    }

    return (string) $stopId;
}

/**
 * Directly inserts a delivery_events row — bypassing the (not-yet-built,
 * Phase 6B) write endpoint entirely, exactly like d6aBuildAssignedPlan()
 * bypasses the HTTP layer for fixture setup. Every column defaults to a
 * valid, constraint-satisfying value; overrides let a scenario deliberately
 * break one field to prove a specific constraint fires.
 *
 * @param array<string,mixed> $overrides
 */
function d6aSeedEvent(string $planId, string $stopId, ?string $orderId, string $eventType, string $driverId, string $userId, array $overrides = []): array
{
    $row = array_merge([
        'id' => Uuid::v4(),
        'tenant_id' => D6A_TENANT_A,
        'vehicle_plan_id' => $planId,
        'vehicle_plan_stop_id' => $stopId,
        'order_id' => $orderId,
        'event_type' => $eventType,
        'stop_arrival_flag' => $eventType === 'ARRIVED' ? 1 : null,
        'recorded_by_driver_id' => $driverId,
        'recorded_by_user_id' => $userId,
        'idempotency_key' => Uuid::v4(),
        'request_fingerprint' => hash('sha256', Uuid::v4()),
        'failure_reason' => in_array($eventType, ['FAILED', 'SKIPPED'], true) ? 'CUSTOMER_UNAVAILABLE' : null,
    ], $overrides);

    Database::insert('delivery_events', $row);

    return $row;
}
