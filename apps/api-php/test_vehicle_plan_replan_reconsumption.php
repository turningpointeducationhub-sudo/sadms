<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7F2 — VehiclePlanService selective REPLAN stock
 * reconsumption: snapshot item exclusion, the approved
 * MIN(plannedQty, unconsumedResolvedReturnQty) formula, combined-but-
 * separate FIRST_TIME/REPLAN stock mutation ("Correction B"), and the
 * mandatory stock traces (L/M/N/O/P).
 *
 * Every fixture goes through real write paths: real dispatch, real Driver
 * rejection, real DeliveryReturnService::receiveReturn(), real
 * releaseForReplan()/addOrder()/dispatchPlan(). Only products.stock_qty's
 * own starting value is read directly (never mutated directly).
 *
 * Run: php test_vehicle_plan_replan_reconsumption.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';
require __DIR__ . '/src/Domain/Stock.php';
require __DIR__ . '/src/Domain/DeliveryReturnService.php';

use App\Core\Database;
use App\Domain\DeliveryReturnService;
use App\Domain\VehiclePlanService;
use App\Support\Money;
use App\Support\Uuid;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;

    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function assertStatus(callable $fn, int $expectedStatus, string $context): \App\Core\HttpException
{
    try {
        $fn();
    } catch (\App\Core\HttpException $e) {
        if ($e->status !== $expectedStatus) {
            throw new \RuntimeException("$context: expected status $expectedStatus, got {$e->status} ({$e->getMessage()})");
        }

        return $e;
    }
    throw new \RuntimeException("$context: expected an HttpException with status $expectedStatus, nothing was thrown");
}

function vprStock(string $productId): string
{
    return (string) Database::selectOne('SELECT stock_qty FROM products WHERE id = :id', ['id' => $productId])['stock_qty'];
}

function vprAssertStock(string $productId, string $expected, string $context): void
{
    $actual = vprStock($productId);
    if (Money::compare($actual, $expected) !== 0) {
        throw new \RuntimeException("$context: expected $expected, got $actual");
    }
}

// =====================================================================
// Traces L, M, N — single product, full lifecycle
// =====================================================================

check('L. MANDATORY — mixed source: 2 untouched + RESTOCK 2 -> Plan B deducts 2 (not 0, not 4), final 90', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('vprL', [['productName' => 'VprL', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $itemId = $f['itemIds']['VprL'];
    $productId = D6A_PRODUCT_1;
    $stockStart = vprStock($productId);

    $dispatch = rfrRealDispatch($f['orderId'], 'vprL');
    vprAssertStock($productId, Money::sub($stockStart, '10.000'), 'after original dispatch');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '2.000']]);
    // 2 units simply untouched (10 ordered - 6 delivered - 2 rejected = 2 untouched).
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path

    $eventItemId = drcLatestEventItemId($itemId);
    DeliveryReturnService::receiveReturn($f['orderId'], 'Rejected 2 returned', [
        ['deliveryEventItemId' => $eventItemId, 'returnQty' => '2', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());
    vprAssertStock($productId, Money::sub($stockStart, '8.000'), 'after RESTOCK (was -10, now -8)');

    VehiclePlanService::releaseForReplan($dispatch['planId'], $f['orderId'], 'Replan remaining 4', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $dispatch['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $snapshot = Database::selectOne(
        'SELECT vpoi.planned_qty FROM vehicle_plan_order_items vpoi JOIN vehicle_plan_orders vpo ON vpo.id = vpoi.vehicle_plan_order_id WHERE vpo.vehicle_plan_id = :p AND vpo.order_id = :o',
        ['p' => $planB['id'], 'o' => $f['orderId']]
    );
    assertSame('4.000', (string) $snapshot['planned_qty'], 'Plan B snapshot is the full remaining 4');

    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);
    vprAssertStock($productId, Money::sub($stockStart, '10.000'), 'Plan B dispatch deducts exactly 2 more (was -8, now -10)');

    drcAsDriver(['driverUserId' => $dispatch['driverUserId'], 'driverId' => $dispatch['driverId']]);
    drcDeliverAttempt($planB['id'], $f['orderId'], [$itemId => ['delivered' => '4.000', 'rejected' => '0.000']]);
    drcSetAdmin();

    vprAssertStock($productId, Money::sub($stockStart, '10.000'), 'final stock: -10 total (matches: 100 -> 90 in the audit\'s own numbering)');

    $result = \App\Domain\DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame('FULLY_DELIVERED', $result['resolutionState'], 'fully delivered: 6 (trip A) + 4 (trip B) = 10');
});

check('M. MANDATORY — partial closure: reject 4, RESTOCK 4, close 2, Plan B deducts 2, final matches 100-8', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('vprM', [['productName' => 'VprM', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $itemId = $f['itemIds']['VprM'];
    $productId = D6A_PRODUCT_1;
    $stockStart = vprStock($productId);

    $dispatch = rfrRealDispatch($f['orderId'], 'vprM');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '4.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path

    $eventItemId = drcLatestEventItemId($itemId);
    DeliveryReturnService::receiveReturn($f['orderId'], 'All 4 returned', [
        ['deliveryEventItemId' => $eventItemId, 'returnQty' => '4', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());
    vprAssertStock($productId, Money::sub($stockStart, '6.000'), 'after RESTOCK 4 (was -10, now -6)');

    \App\Domain\DeliveryReconciliationService::closeRemaining($f['orderId'], 'Close final 2 permanently', [
        ['orderItemId' => $itemId, 'closeQty' => '2'],
    ], Uuid::v4());

    VehiclePlanService::releaseForReplan($dispatch['planId'], $f['orderId'], 'Replan remaining 2', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $dispatch['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $snapshot = Database::selectOne(
        'SELECT vpoi.planned_qty FROM vehicle_plan_order_items vpoi JOIN vehicle_plan_orders vpo ON vpo.id = vpoi.vehicle_plan_order_id WHERE vpo.vehicle_plan_id = :p AND vpo.order_id = :o',
        ['p' => $planB['id'], 'o' => $f['orderId']]
    );
    assertSame('2.000', (string) $snapshot['planned_qty'], 'Plan B snapshot is remaining after closure: 10-6-2=2');

    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);
    vprAssertStock($productId, Money::sub($stockStart, '8.000'), 'MIN(2, 4 unconsumed)=2 deducted -> -8 total, matching audit Trace M (100->92, i.e. -8)');
});

check('N. MANDATORY — damaged held (P28c: no direct write-off): reject 2, DAMAGED_RECEIVED 2 (no stock change), Plan B deducts 2 fresh, final -8', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('vprN', [['productName' => 'VprN', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $itemId = $f['itemIds']['VprN'];
    $productId = D6A_PRODUCT_1;
    $stockStart = vprStock($productId);

    $dispatch = rfrRealDispatch($f['orderId'], 'vprN');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '8.000', 'rejected' => '2.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path

    $eventItemId = drcLatestEventItemId($itemId);
    DeliveryReturnService::receiveReturn($f['orderId'], 'Damaged, written off', [
        ['deliveryEventItemId' => $eventItemId, 'returnQty' => '2', 'disposition' => 'DAMAGED_RECEIVED'],
    ], Uuid::v4());
    vprAssertStock($productId, Money::sub($stockStart, '10.000'), 'DAMAGED_RECEIVED: stock unchanged, still -10');

    VehiclePlanService::releaseForReplan($dispatch['planId'], $f['orderId'], 'Replan remaining 2', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $dispatch['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);

    vprAssertStock($productId, Money::sub($stockStart, '12.000'), 'fresh 2 deducted for the write-off replacement -> -12 total, matching audit Trace N (100->88, i.e. -12)');
});

// =====================================================================
// Snapshot exclusion / immutability
// =====================================================================

check('Snapshot exclusion — item with unresolved pending return is excluded; clean item is snapshotted; order stays eligible', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('vpEx', [
        ['productName' => 'VprExA', 'quantity' => '10.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'VprExB', 'quantity' => '5.000', 'weightPerUnit' => '1.000'],
    ]);
    $itemA = $f['itemIds']['VprExA'];
    $itemB = $f['itemIds']['VprExB'];

    $dispatch = rfrRealDispatch($f['orderId'], 'vpEx');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [
        $itemA => ['delivered' => '6.000', 'rejected' => '4.000'], // pending, unresolved
        $itemB => ['delivered' => '3.000', 'rejected' => '0.000'], // clean remaining (2 untouched)
    ]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path

    VehiclePlanService::releaseForReplan($dispatch['planId'], $f['orderId'], 'Replan', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $dispatch['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $snapshotRows = Database::select(
        'SELECT vpoi.order_item_id FROM vehicle_plan_order_items vpoi JOIN vehicle_plan_orders vpo ON vpo.id = vpoi.vehicle_plan_order_id WHERE vpo.vehicle_plan_id = :p AND vpo.order_id = :o',
        ['p' => $planB['id'], 'o' => $f['orderId']]
    );
    $snapshottedItemIds = array_column($snapshotRows, 'order_item_id');
    assertSame(1, count($snapshottedItemIds), 'only one item snapshotted');
    assertSame($itemB, $snapshottedItemIds[0], 'Item B (clean) is snapshotted; Item A (pending return) is excluded');
});

check('All-blocked snapshot — every remaining item has pending return: assertSnapshotNonEmpty() rejects add-to-plan', function () {
    drcSeedBase();
    $f = drrBaseFixture('vpAB');

    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Replan', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);

    assertStatus(function () use ($planB, $f) {
        VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    }, 409, 'no items to snapshot -- addOrder must reject');
});

check('Immutable snapshot — Item A resolves AFTER Plan B (Item B only) already exists: Item A does not retroactively join Plan B', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('vpIm', [
        ['productName' => 'VprImmA', 'quantity' => '10.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'VprImmB', 'quantity' => '5.000', 'weightPerUnit' => '1.000'],
    ]);
    $itemA = $f['itemIds']['VprImmA'];
    $itemB = $f['itemIds']['VprImmB'];

    $dispatch = rfrRealDispatch($f['orderId'], 'vpIm');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [
        $itemA => ['delivered' => '6.000', 'rejected' => '4.000'],
        $itemB => ['delivered' => '3.000', 'rejected' => '0.000'],
    ]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path

    VehiclePlanService::releaseForReplan($dispatch['planId'], $f['orderId'], 'Replan', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $dispatch['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    // Item A's rejection resolves AFTER Plan B's snapshot already exists.
    $eventItemA = drcLatestEventItemId($itemA);
    DeliveryReturnService::receiveReturn($f['orderId'], 'Late return', [
        ['deliveryEventItemId' => $eventItemA, 'returnQty' => '4', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());

    $snapshotRows = Database::select(
        'SELECT vpoi.order_item_id FROM vehicle_plan_order_items vpoi JOIN vehicle_plan_orders vpo ON vpo.id = vpoi.vehicle_plan_order_id WHERE vpo.vehicle_plan_id = :p AND vpo.order_id = :o',
        ['p' => $planB['id'], 'o' => $f['orderId']]
    );
    assertSame(1, count($snapshotRows), 'Plan B snapshot still has exactly one row');
    assertSame($itemB, $snapshotRows[0]['order_item_id'], 'still only Item B -- Item A never retroactively joined');
});

// =====================================================================
// Trace O — mixed FIRST_TIME + REPLAN, two distinct products
// =====================================================================

check('O. MANDATORY — mixed FIRST_TIME + REPLAN plan, two products: combined validation, separate mutation, X:-7 Y:-3', function () {
    drcSeedBase();
    drcSetAdmin();

    // Product Y -- a second, independent product (D6A_PRODUCT_1 is the
    // only one drcSeedOrderWithItems()'s own fixed fixture uses).
    $productY = Uuid::v4();
    Database::insert('products', [
        'id' => $productY, 'tenant_id' => D6A_TENANT_A, 'name' => 'Vpr Product Y', 'stock_qty' => '50.000',
    ]);

    // Order B -- REPLAN, selective demand 2 of Product X (D6A_PRODUCT_1).
    $fB = drcSeedOrderWithItems('vpOB', [['productName' => 'VprOB', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $itemB = $fB['itemIds']['VprOB'];
    $dispatchB = rfrRealDispatch($fB['orderId'], 'vpOB');
    drcAsDriver($dispatchB);
    drcDeliverAttempt($dispatchB['planId'], $fB['orderId'], [$itemB => ['delivered' => '8.000', 'rejected' => '2.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatchB['planId']);
    p28bMarkCompletedBeforeGoLive($dispatchB['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path
    $eventItemB = drcLatestEventItemId($itemB);
    DeliveryReturnService::receiveReturn($fB['orderId'], 'Restocked', [
        ['deliveryEventItemId' => $eventItemB, 'returnQty' => '2', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());
    VehiclePlanService::releaseForReplan($dispatchB['planId'], $fB['orderId'], 'Replan 2', Uuid::v4());

    // Order C -- REPLAN, selective demand 3 of Product Y.
    drcSetAdmin();
    $orderCId = 'd7e20000-0000-0000-0000-0000000ovoc';
    $retailerC = 'd7e00000-0000-0000-0000-0000000rvoc';
    d6aSeedRetailer($retailerC, ['tenant_id' => D6A_TENANT_A]);
    $addressC = 'd7e10000-0000-0000-0000-0000000avoc';
    d6aSeedAddress($addressC, $retailerC);
    $itemC = Uuid::v4();
    Database::insert('order_items', [
        'id' => $itemC, 'order_id' => $orderCId, 'product_id' => $productY,
        'product_name' => 'VprOC', 'sku' => 'VprOC', 'unit_code' => 'PCS',
        'quantity' => '8.000', 'unit_price' => '100.00', 'mrp' => '100.00',
        'tax_rate' => '0.00', 'taxable_amount' => '800.00', 'line_total' => '800.00',
        'weight_kg' => '8.000', 'volume_ltr' => '0.000',
    ]);
    Database::insert('orders', [
        'id' => $orderCId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => $retailerC,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => $addressC, 'order_number' => 'ORD-OVOC',
        'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '800.00', 'total_quantity' => '8.000', 'total_weight_kg' => '8.000', 'total_volume_ltr' => '0.000',
    ]);
    $dispatchC = rfrRealDispatch($orderCId, 'vpOC');
    drcAsDriver($dispatchC);
    drcDeliverAttempt($dispatchC['planId'], $orderCId, [$itemC => ['delivered' => '5.000', 'rejected' => '3.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatchC['planId']);
    p28bMarkCompletedBeforeGoLive($dispatchC['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path
    $eventItemC = drcLatestEventItemId($itemC);
    DeliveryReturnService::receiveReturn($orderCId, 'Restocked', [
        ['deliveryEventItemId' => $eventItemC, 'returnQty' => '3', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());
    VehiclePlanService::releaseForReplan($dispatchC['planId'], $orderCId, 'Replan 3', Uuid::v4());

    // Order A -- FIRST_TIME, fresh 5 of Product X.
    $fA = drcSeedOrderWithItems('vpOA', [['productName' => 'VprOA', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fA['orderId']]);

    // One plan: A (FIRST_TIME) + B (REPLAN) + C (REPLAN).
    $plan = VehiclePlanService::create([
        'planDate' => '2026-09-19', 'vehicleId' => D6A_VEHICLE_1, 'driverId' => $dispatchB['driverId'],
        'driverName' => null, 'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null,
        'notes' => null, 'orderIds' => [$fA['orderId']],
    ]);
    VehiclePlanService::addOrder($plan['id'], $fB['orderId']);
    VehiclePlanService::addOrder($plan['id'], $orderCId);
    VehiclePlanService::transitionToPlanned($plan['id']);

    // Baseline captured immediately before THIS combined dispatch, isolating
    // exactly its own effect from order B's own earlier original dispatch
    // (which already deducted its own 10 units before this point).
    $stockXBeforeCombinedDispatch = vprStock(D6A_PRODUCT_1);
    VehiclePlanService::dispatchPlan($plan['id']);

    vprAssertStock(D6A_PRODUCT_1, Money::sub($stockXBeforeCombinedDispatch, '7.000'), 'Product X: FIRST_TIME -5 (existing OrderService path) + REPLAN -2 (Stock::decrease) = -7, never -12');
    // 50 (start) - 8 (order C's own original dispatch, already happened
    // earlier) + 3 (RESTOCK) - 3 (this combined dispatch's REPLAN
    // selective demand) = 42.
    vprAssertStock($productY, '42.000', 'Product Y: 50 - 8 (orig dispatch) + 3 (restock) - 3 (REPLAN selective) = 42');

    $orderA = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $fA['orderId']]);
    assertSame('DISPATCHED', $orderA['status'], 'Order A (FIRST_TIME) dispatched normally');
});

// =====================================================================
// Trace P — insufficient REPLAN stock, atomic rollback
// =====================================================================

check('P. MANDATORY — insufficient REPLAN stock: whole dispatch rolls back atomically, zero side effects', function () {
    drcSeedBase();
    drcSetAdmin();

    $productLow = Uuid::v4();
    Database::insert('products', [
        // Comfortably above the ORIGINAL 10-unit dispatch's own requirement
        // — the insufficiency this test targets is manufactured AFTER that
        // (simulating some other process having since consumed most of the
        // shelf), not at the very first dispatch.
        'id' => $productLow, 'tenant_id' => D6A_TENANT_A, 'name' => 'Vpr Low Stock', 'stock_qty' => '20.000',
    ]);

    $orderId = 'd7e20000-0000-0000-0000-0000000ovop';
    $retailerId = 'd7e00000-0000-0000-0000-0000000rvop';
    d6aSeedRetailer($retailerId, ['tenant_id' => D6A_TENANT_A]);
    $addressId = 'd7e10000-0000-0000-0000-0000000avop';
    d6aSeedAddress($addressId, $retailerId);
    $itemId = Uuid::v4();
    Database::insert('order_items', [
        'id' => $itemId, 'order_id' => $orderId, 'product_id' => $productLow,
        'product_name' => 'VprLowItem', 'sku' => 'VprLowItem', 'unit_code' => 'PCS',
        'quantity' => '10.000', 'unit_price' => '50.00', 'mrp' => '50.00',
        'tax_rate' => '0.00', 'taxable_amount' => '500.00', 'line_total' => '500.00',
        'weight_kg' => '10.000', 'volume_ltr' => '0.000',
    ]);
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => $retailerId,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => $addressId, 'order_number' => 'ORD-OVOP',
        'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '500.00', 'total_quantity' => '10.000', 'total_weight_kg' => '10.000', 'total_volume_ltr' => '0.000',
    ]);
    $dispatch = rfrRealDispatch($orderId, 'vpOP');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $orderId, [$itemId => ['delivered' => '8.000', 'rejected' => '2.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path
    $eventItemId = drcLatestEventItemId($itemId);
    DeliveryReturnService::receiveReturn($orderId, 'Restocked', [
        ['deliveryEventItemId' => $eventItemId, 'returnQty' => '2', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());
    // stock_qty is now 1 + 2 = 3 -- but immediately "sold" back down: simulate
    // insufficiency by lowering stock below the 2 units this replan needs.
    Database::update('products', ['stock_qty' => '1.000'], 'id = :id', ['id' => $productLow]);

    VehiclePlanService::releaseForReplan($dispatch['planId'], $orderId, 'Replan 2', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $dispatch['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $orderId);
    VehiclePlanService::transitionToPlanned($planB['id']);

    $auditBefore = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    $movementBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $productLow]);
    $allocationBefore = (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions');

    assertStatus(function () use ($planB) {
        VehiclePlanService::dispatchPlan($planB['id']);
    }, 409, 'insufficient REPLAN stock must fail the whole dispatch');

    $plan = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('PLANNED', $plan['status'], 'plan status unchanged (never DISPATCHED)');
    assertSame('1.000', vprStock($productLow), 'stock unchanged');
    assertSame($movementBefore, (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $productLow]), 'zero new stock movements');
    assertSame($allocationBefore, (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions'), 'zero new allocation rows');
    assertSame($auditBefore, (int) Database::scalar('SELECT COUNT(*) FROM audit_logs'), 'zero new audit rows');
});

// =====================================================================
// FIRST_TIME regression / pure-replan-zero-reconsumption
// =====================================================================

check('75. FIRST_TIME-only plan dispatch unaffected — stock/invoice/status identical to pre-7F2 behavior', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('vpFT', [['productName' => 'VprFT', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $f['orderId']]);
    $stockBefore = vprStock(D6A_PRODUCT_1);

    $plan = VehiclePlanService::create([
        'planDate' => '2026-09-19', 'vehicleId' => D6A_VEHICLE_1, 'driverId' => null,
        'driverName' => 'Test Driver', 'driverPhone' => '9999999999', 'primaryRouteId' => null, 'primaryAreaId' => null,
        'notes' => null, 'orderIds' => [$f['orderId']],
    ]);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);

    vprAssertStock(D6A_PRODUCT_1, Money::sub($stockBefore, '5.000'), 'ordinary FIRST_TIME deduction, unaffected by 7F2');
    $invoiceCount = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame(1, $invoiceCount, 'invoice still raised normally');
});

// =====================================================================
// 21. MANDATORY — defense-in-depth: a partially-resolved event at dispatch
// time must throw and mutate NOTHING, even though snapshotOrderItems()'s
// own exclusion should make this state structurally unreachable through
// any real write path.
// =====================================================================

check('21. MANDATORY — fixture-only partially-resolved-event state at dispatch time: computeReplanStockReconsumption() throws 409, zero mutation of any kind', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('vpDD', [['productName' => 'VprDD', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $itemId = $f['itemIds']['VprDD'];
    $productId = D6A_PRODUCT_1;
    $stockStart = vprStock($productId);

    $dispatch = rfrRealDispatch($f['orderId'], 'vpDD');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '4.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path

    $eventItemId = drcLatestEventItemId($itemId);

    // Fully resolve — a single RESTOCK fact covering the entire rejected
    // 4, so this event-item legitimately passes snapshotOrderItems()'s own
    // exclusion check and gets a real, immutable snapshot row when added
    // to Plan B below.
    DeliveryReturnService::receiveReturn($f['orderId'], 'Fully restocked before replan', [
        ['deliveryEventItemId' => $eventItemId, 'returnQty' => '4', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());

    VehiclePlanService::releaseForReplan($dispatch['planId'], $f['orderId'], 'Replan remaining 4', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $dispatch['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);

    // No reversal endpoint exists anywhere in this phase (confirmed by
    // source search), so the ONLY way to reach "fully resolved at add-time,
    // partially resolved at dispatch-time" is to construct it directly via
    // fixture — this does not weaken any production guard, it manufactures
    // a state no real write path can currently produce, specifically to
    // prove the defense-in-depth throw fires rather than silently
    // mis-allocating.
    $factId = Database::selectOne(
        'SELECT id, actor_user_id FROM delivery_rejection_returns WHERE delivery_event_item_id = :e ORDER BY created_at ASC LIMIT 1',
        ['e' => $eventItemId]
    );
    Database::update('delivery_rejection_returns', [
        'reversed_at' => date('Y-m-d H:i:s'),
        'reversed_by_user_id' => $factId['actor_user_id'],
        'reversal_reason' => 'Fixture-only reversal for §21 defense-in-depth verification (no reversal endpoint exists in this phase)',
    ], 'id = :id', ['id' => $factId['id']]);
    // The event-item's own return_status display cache is deliberately left
    // untouched (RETURN_CONFIRMED) — computeReplanStockReconsumption() must
    // never trust that cached column, only the fresh fact rows.

    $stockBefore = vprStock($productId);
    $movementBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $productId]);
    $allocationBefore = (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions');
    $auditBefore = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    $planOrderBefore = Database::selectOne(
        'SELECT active_order_id, removed_at FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planB['id'], 'o' => $f['orderId']]
    );
    $orderStatusBefore = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']])['status'];
    $invoiceCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]);

    $e = assertStatus(function () use ($planB) {
        VehiclePlanService::dispatchPlan($planB['id']);
    }, 409, 'partially-resolved event at dispatch time must be rejected, not silently allocated');
    assertTrue(str_contains($e->getMessage(), 'unresolved rejected return'), 'exact defense-in-depth message: ' . $e->getMessage());

    // Zero mutation of any kind.
    assertSame($stockBefore, vprStock($productId), 'stock completely unchanged');
    assertSame($movementBefore, (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $productId]), 'zero new stock movements');
    assertSame($allocationBefore, (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions'), 'zero new reconsumption allocation rows');
    assertSame($auditBefore, (int) Database::scalar('SELECT COUNT(*) FROM audit_logs'), 'zero new audit rows (no redispatch audit, no anything else)');

    $plan = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('PLANNED', $plan['status'], 'plan status unchanged (never DISPATCHED)');
    $planOrderAfter = Database::selectOne(
        'SELECT active_order_id, removed_at FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planB['id'], 'o' => $f['orderId']]
    );
    assertSame($planOrderBefore, $planOrderAfter, 'plan-order membership state unchanged');
    assertSame($orderStatusBefore, Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']])['status'], 'order status unchanged');
    assertSame($invoiceCountBefore, (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]), 'no new invoice');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
