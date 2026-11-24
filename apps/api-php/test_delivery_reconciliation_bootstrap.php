<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Vehicle Planning Phase 7E1 (Delivery
 * Reconciliation) test harness. Reuses test_delivery6a_bootstrap.php
 * wholesale (same isolated throwaway local MySQL database,
 * sadms_delivery6a_test, same tenant/user/vehicle/product/retailer/order/
 * plan fixtures, same real OrderService/VehiclePlanService/
 * DriverPortalService code) — every delivery attempt fixture in this suite
 * goes through the REAL, unmodified DriverPortalService::deliverOrder()
 * and OrderService::transition(), never a direct delivery_events/
 * delivery_event_items insert, so the reconciliation numbers under test are
 * always reading what production code actually wrote, not a hand-crafted
 * shortcut of it. partial_delivery_closures rows ARE inserted directly —
 * Phase 7E1 ships no write endpoint for that table, so there is no "real"
 * path to go through yet.
 *
 * Same DB the Phase 7E1 migration (database/migrations/
 * 2026_09_12_partial_delivery_closures.sql) was applied against by hand
 * before this suite was written — see the release-gate turn for that
 * verification. This bootstrap does not re-apply it; a developer running
 * this suite fresh must run that migration against sadms_delivery6a_test
 * first (mirrors this codebase's existing convention: no test bootstrap
 * anywhere auto-applies migrations, e.g. test_vehicle_plan_stops_bootstrap.php's
 * own schema is a hand-maintained snapshot, not a migration replay).
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';
// DeliveryItemProgressService.php is already required by
// test_delivery6a_bootstrap.php (Vehicle Planning Phase 7E2C) — requiring
// it again here would fatal with "Cannot redeclare class".
require_once __DIR__ . '/src/Support/Capabilities.php';
require __DIR__ . '/src/Domain/DeliveryReconciliationService.php';
require __DIR__ . '/src/Http/Controllers/DeliveryReconciliationController.php';

use App\Core\Auth;
use App\Core\Database;
use App\Domain\DriverPortalService;
use App\Support\Money;
use App\Support\Uuid;

function drcSetAdmin(string $tenant = D6A_TENANT_A): void
{
    Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/** Fresh state for every scenario — includes partial_delivery_closures, which d6aSeedBase() predates. */
function drcSeedBase(): void
{
    // Vehicle Planning Phase 7F1 — deleted in FK-safe child-before-parent
    // order, before d6aSeedBase() resets orders/delivery_event_items/
    // stock_movements/vehicle_plan_orders underneath them, exactly
    // mirroring partial_delivery_closures' own pre-existing reset here.
    Database::run('DELETE FROM `delivery_return_reconsumptions`');
    Database::run('DELETE FROM `delivery_rejection_returns`');
    Database::run('DELETE FROM `partial_delivery_closures`');
    d6aSeedBase();
}

/**
 * A fully-controlled multi-item order (APPROVED, tenant A unless
 * overridden), one product_id per line so each line's delivered/rejected
 * quantity is independently attributable to a specific SKU/name.
 *
 * @param list<array{productName:string,quantity:string,unitPrice?:string,weightPerUnit?:string,sku?:string}> $itemSpecs
 * @return array{orderId:string,retailerId:string,itemIds:array<string,string>,totalAmount:string,totalWeight:string}
 */
function drcSeedOrderWithItems(string $suffix, array $itemSpecs, array $orderOverrides = []): array
{
    $tenant = $orderOverrides['tenant_id'] ?? D6A_TENANT_A;
    drcSetAdmin($tenant);

    $retailerId = 'd7e00000-0000-0000-0000-0000000r' . $suffix;
    $addressId = 'd7e10000-0000-0000-0000-0000000a' . $suffix;
    d6aSeedRetailer($retailerId, ['tenant_id' => $tenant]);
    d6aSeedAddress($addressId, $retailerId);

    $orderId = 'd7e20000-0000-0000-0000-0000000o' . $suffix;

    $totalAmount = '0';
    $totalWeight = '0';
    $totalQty = '0';
    $itemIds = [];

    $totalVolume = '0';
    foreach ($itemSpecs as $spec) {
        $qty = $spec['quantity'];
        $unitPrice = $spec['unitPrice'] ?? '100.00';
        $weightPerUnit = $spec['weightPerUnit'] ?? '1.000';
        // Vehicle Planning Phase 7E2C — volumePerUnit is opt-in and defaults
        // to '0.000', so every pre-existing caller of this helper (which
        // never passes it) gets byte-identical volume_ltr=0.000 rows to
        // before this parameter existed.
        $volumePerUnit = $spec['volumePerUnit'] ?? '0.000';
        $lineTotal = Money::money(Money::mul($qty, $unitPrice));
        $lineWeight = Money::weight(Money::mul($qty, $weightPerUnit));
        $lineVolume = Money::weight(Money::mul($qty, $volumePerUnit));

        $itemId = Uuid::v4();
        Database::insert('order_items', [
            'id' => $itemId, 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
            'product_name' => $spec['productName'], 'sku' => $spec['sku'] ?? $spec['productName'], 'unit_code' => 'PCS',
            'quantity' => $qty, 'unit_price' => $unitPrice, 'mrp' => $unitPrice,
            'tax_rate' => '0.00', 'taxable_amount' => $lineTotal, 'line_total' => $lineTotal,
            'weight_kg' => $lineWeight, 'volume_ltr' => $lineVolume,
        ]);
        $itemIds[$spec['productName']] = $itemId;

        $totalAmount = Money::add($totalAmount, $lineTotal);
        $totalWeight = Money::add($totalWeight, $lineWeight);
        $totalVolume = Money::add($totalVolume, $lineVolume);
        $totalQty = Money::add($totalQty, $qty);
    }

    Database::insert('orders', array_merge([
        'id' => $orderId, 'tenant_id' => $tenant, 'retailer_id' => $retailerId,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => $addressId, 'order_number' => 'ORD-' . substr($orderId, -4),
        'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => Money::money($totalAmount), 'total_quantity' => Money::weight($totalQty),
        'total_weight_kg' => Money::weight($totalWeight), 'total_volume_ltr' => Money::weight($totalVolume),
    ], $orderOverrides));

    return ['orderId' => $orderId, 'retailerId' => $retailerId, 'itemIds' => $itemIds,
        'totalAmount' => Money::money($totalAmount), 'totalWeight' => Money::weight($totalWeight)];
}

/**
 * PACKED -> a real DISPATCHED plan, through the real, unmodified dispatch
 * path. Tenant A only — d6aBuildAssignedPlan() itself calls d6aSetAdmin()
 * with no tenant argument internally, so it is only ever usable for Tenant
 * A fixtures; the tenant-isolation test (§O) needs no dispatched plan at
 * all for its Tenant B fixture (a plain order is enough — see that test).
 */
function drcDispatch(string $orderId, string $suffix): array
{
    drcSetAdmin();

    $driverUserId = 'd7e30000-0000-0000-0000-0000000d' . $suffix;
    $driverId = 'd7e40000-0000-0000-0000-0000000d' . $suffix;
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $orderId]);

    $planId = 'd7e50000-0000-0000-0000-0000000p' . $suffix;
    d6aBuildAssignedPlan($planId, $driverId, [$orderId], 'DISPATCHED');

    return ['planId' => $planId, 'driverId' => $driverId, 'driverUserId' => $driverUserId];
}

function drcAsDriver(array $dispatch): void
{
    Auth::set(['id' => $dispatch['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $dispatch['driverId']]);
}

/**
 * One real quantity-aware delivery attempt via the actual, unmodified
 * DriverPortalService::deliverOrder() — never a direct table insert.
 *
 * @param array<string,array{delivered:string,rejected:string,reason?:string}> $itemOutcomes keyed by orderItemId
 */
function drcDeliverAttempt(string $planId, string $orderId, array $itemOutcomes): array
{
    $items = [];
    foreach ($itemOutcomes as $orderItemId => $outcome) {
        $items[] = [
            'orderItemId' => $orderItemId,
            'deliveredQty' => $outcome['delivered'],
            'rejectedQty' => $outcome['rejected'],
            'reason' => Money::compare($outcome['rejected'], '0') > 0 ? ($outcome['reason'] ?? 'Shop refused') : null,
        ];
    }

    return DriverPortalService::deliverOrder($planId, $orderId, Uuid::v4(), ['items' => $items]);
}

/** Direct insert into partial_delivery_closures — 7E1 has no write endpoint yet (see file docblock). */
function drcSeedClosure(string $orderId, string $orderItemId, string $qty, array $overrides = []): array
{
    $row = array_merge([
        'id' => Uuid::v4(),
        'tenant_id' => D6A_TENANT_A,
        'order_id' => $orderId,
        'order_item_id' => $orderItemId,
        'qty' => $qty,
        'reason' => 'Shop closed permanently, will not accept redelivery.',
        'actor_user_id' => D6A_ADMIN_ID,
        'remaining_before' => $qty,
        'remaining_after' => '0.000',
        'idempotency_key' => Uuid::v4(),
        'request_fingerprint' => hash('sha256', Uuid::v4()),
    ], $overrides);

    Database::insert('partial_delivery_closures', $row);

    return $row;
}

/**
 * Vehicle Planning Phase 7F1 — direct insert into delivery_rejection_returns.
 * No write endpoint exists yet (7F2), so tests seed fact rows directly,
 * exactly as drcSeedClosure() already does for partial_delivery_closures.
 */
function drcSeedReturn(string $orderId, string $orderItemId, string $deliveryEventItemId, string $productId, string $returnedQty, array $overrides = []): array
{
    $row = array_merge([
        'id' => Uuid::v4(),
        'tenant_id' => D6A_TENANT_A,
        'order_id' => $orderId,
        'order_item_id' => $orderItemId,
        'delivery_event_item_id' => $deliveryEventItemId,
        'product_id' => $productId,
        'returned_qty' => $returnedQty,
        'disposition' => 'RESTOCK',
        'reason' => 'Received back at warehouse in sellable condition.',
        'actor_user_id' => D6A_ADMIN_ID,
        'stock_movement_id' => null,
        'pending_before' => $returnedQty,
        'pending_after' => '0.000',
        'idempotency_key' => Uuid::v4(),
        'request_fingerprint' => hash('sha256', Uuid::v4()),
    ], $overrides);

    // P28c: a seeded WRITTEN_OFF stands for a historical (pre-P28c) write-off — the M13 trigger's test-fixture switch.
    Database::run('SET @sadms_fixture_historical_write_off = 1');
    Database::insert('delivery_rejection_returns', $row);
    Database::run('SET @sadms_fixture_historical_write_off = 0');

    return $row;
}

/**
 * Vehicle Planning Phase 7F1 — a minimal, directly-inserted stock_movements
 * row, needed only to satisfy delivery_return_reconsumptions.stock_movement_id's
 * NOT NULL FK in fixtures (no write endpoint produces a real one yet).
 */
function drcSeedStockMovement(string $productId, string $qty, array $overrides = []): array
{
    $row = array_merge([
        'id' => Uuid::v4(),
        'tenant_id' => D6A_TENANT_A,
        'product_id' => $productId,
        'order_id' => null,
        'type' => 'REJECTED_RETURN',
        'quantity' => $qty,
        'balance_after' => '0.000',
        'reference' => null,
        'remarks' => 'Phase 7F1 fixture',
        'created_by_user_id' => D6A_ADMIN_ID,
    ], $overrides);

    Database::insert('stock_movements', $row);

    return $row;
}

/**
 * Vehicle Planning Phase 7F1 — direct insert into
 * delivery_return_reconsumptions. No write endpoint exists yet (7F2).
 */
function drcSeedReconsumption(
    string $returnId, string $orderId, string $orderItemId,
    string $vehiclePlanId, string $vehiclePlanOrderId, string $qty, array $overrides = []
): array {
    $movement = drcSeedStockMovement(D6A_PRODUCT_1, $qty);

    $row = array_merge([
        'id' => Uuid::v4(),
        'tenant_id' => D6A_TENANT_A,
        'delivery_rejection_return_id' => $returnId,
        'order_id' => $orderId,
        'order_item_id' => $orderItemId,
        'vehicle_plan_id' => $vehiclePlanId,
        'vehicle_plan_order_id' => $vehiclePlanOrderId,
        'qty' => $qty,
        'stock_movement_id' => $movement['id'],
    ], $overrides);

    Database::insert('delivery_return_reconsumptions', $row);

    return $row;
}

/**
 * The delivery_event_items.id most recently written for this order_item —
 * used by fixtures to correlate a real Driver rejection attempt (via
 * drcDeliverAttempt()) with a Phase 7F1 return fact, without
 * DriverPortalService itself ever returning that id.
 */
function drcLatestEventItemId(string $orderItemId): string
{
    $id = Database::scalar(
        'SELECT id FROM delivery_event_items WHERE order_item_id = :i ORDER BY created_at DESC, id DESC LIMIT 1',
        ['i' => $orderItemId]
    );

    if ($id === null) {
        throw new \RuntimeException("drcLatestEventItemId: no delivery_event_items row exists for order_item $orderItemId");
    }

    return (string) $id;
}

/**
 * Vehicle Planning Phase 7F2 — real dispatch(qty) -> deliver(deliveredQty)/
 * reject(rejectedQty) via the real Driver write path, plan completed
 * (release-eligible). Shared by every 7F-phase test file that requires
 * test_vehicle_plan_release_bootstrap.php's own chain (which is what
 * actually supplies rfrRealDispatch()/rfrCompletePlan() this function
 * calls — safe because PHP resolves a function call at call time, and
 * every caller of this helper has already loaded that full chain before
 * any test runs).
 */
function drrBaseFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000', string $rejectedQty = '4.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Drr' . $suffix, 'quantity' => $qty, 'weightPerUnit' => '1.000',
    ]]);
    $itemId = $fixture['itemIds']['Drr' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => $rejectedQty],
    ]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);

    $productId = Database::selectOne('SELECT product_id FROM order_items WHERE id = :id', ['id' => $itemId])['product_id'];
    $eventItemId = drcLatestEventItemId($itemId);

    return [
        'orderId' => $fixture['orderId'], 'itemId' => $itemId, 'eventItemId' => $eventItemId,
        'productId' => $productId, 'planId' => $dispatch['planId'], 'retailerId' => $fixture['retailerId'],
        'driverId' => $dispatch['driverId'], 'driverUserId' => $dispatch['driverUserId'],
    ];
}

/**
 * Vehicle Planning Phase 7F2 — a real, valid vehicle_plan_order_id to
 * attach reconsumption fixtures to, or to dispatch for real — goes through
 * the REAL releaseForReplan() + addOrder() write path (never a direct
 * vehicle_plan_orders insert), so every membership id under test is one
 * production code actually created.
 */
function drrReplanOnto(array $f, string $reason = 'Send remaining/returned quantity again'): array
{
    drcSetAdmin();
    \App\Domain\VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], $reason, Uuid::v4());
    $plan = vpoiCreatePlan(['driverId' => $f['driverId']]);
    \App\Domain\VehiclePlanService::addOrder($plan['id'], $f['orderId']);
    $membership = Database::selectOne(
        'SELECT id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $plan['id'], 'o' => $f['orderId']]
    );

    return ['planId' => $plan['id'], 'membershipId' => $membership['id']];
}

/**
 * Calls the REAL controller's show() — used ONLY to assert an unauthorized
 * role is rejected (Auth::requireRole() throws before Response::json()'s
 * own exit() is ever reached). Never call this for a SUPER_ADMIN success
 * case — that would hit exit() and kill the test process; use
 * DeliveryReconciliationService::forOrder() directly for those instead,
 * exactly as VehiclePlanSummaryController's own test harness already
 * established for the identical reason.
 */
function drcAssertForbidden(string $orderId): void
{
    $controller = new \App\Http\Controllers\DeliveryReconciliationController();
    $controller->show(new \App\Core\Request(), ['id' => $orderId]);
}
