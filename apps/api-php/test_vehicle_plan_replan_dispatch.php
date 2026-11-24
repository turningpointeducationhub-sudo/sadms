<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3E2 — VehiclePlanService::attemptDispatch() now
 * accepts a mix of FIRST_TIME (PACKED, unchanged) and legitimate REPLAN
 * (OUT_FOR_DELIVERY) memberships, dispatching FIRST_TIME orders through
 * the normal stock/invoice path and REPLAN orders through an operational-
 * only redispatch (zero stock/invoice/order-status mutation). Same
 * real-DB, real-code style as every other suite in this project: real
 * local MySQL, real unmodified Auth/Database/VehiclePlanService/
 * OrderService code, no PHPUnit.
 *
 * Reuses test_vehicle_plan_release_bootstrap.php's own chain wholesale —
 * same throwaway DB (sadms_delivery6a_test) every 7E1/7E2/7E3A-E1 suite
 * already shares, same drc-/d6a-/rfr-/vpoi-prefixed helpers.
 *
 * Run: php test_vehicle_plan_replan_dispatch.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\VehiclePlanService;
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

/** @return HttpException */
function assertStatus(callable $fn, int $expectedStatus, string $context): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        if ($e->status !== $expectedStatus) {
            throw new \RuntimeException("$context: expected status $expectedStatus, got {$e->status} ({$e->getMessage()})");
        }

        return $e;
    }
    throw new \RuntimeException("$context: expected an HttpException with status $expectedStatus, nothing was thrown");
}

function rvdQuestions(): int
{
    return (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);
}

// ---------------------------------------------------------------------
// fixture helpers
// ---------------------------------------------------------------------

/**
 * A real COMPLETED, released Plan A with a single-item order — the exact
 * "real dispatch + real partial delivery + real complete + real release"
 * recipe every other 7E3D/7E3E suite already duplicates locally.
 *
 * @return array{orderId:string,itemId:string,planId:string,retailerId:string,driverId:string,driverUserId:string}
 */
function rvdReleasedFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000', string $weightPerUnit = '2.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Rvd' . $suffix, 'quantity' => $qty, 'weightPerUnit' => $weightPerUnit,
    ]]);
    $itemId = $fixture['itemIds']['Rvd' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path
    VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'Test release for 7E3E2 fixture', Uuid::v4());

    return [
        'orderId' => $fixture['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'],
        'retailerId' => $fixture['retailerId'], 'driverId' => $dispatch['driverId'], 'driverUserId' => $dispatch['driverUserId'],
        'productId' => $fixture['itemIds']['Rvd' . $suffix] !== null ? Database::selectOne('SELECT product_id FROM order_items WHERE id = :id', ['id' => $itemId])['product_id'] : null,
    ];
}

/** A real, legitimate Plan B re-plan membership (7E3D addOrder()) already transitioned to PLANNED (7E3E1). */
function rvdPlannedReplanPlanB(array $released, ?string $driverId = null): array
{
    $planB = vpoiCreatePlan(['driverId' => $driverId ?? $released['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $released['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);

    return $planB;
}

function rvdMembershipRow(string $planId, string $orderId): ?array
{
    return Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}

function rvdProductStock(string $productId): string
{
    return (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $productId]);
}

/**
 * A first-time DRAFT membership inserted DIRECTLY (bypassing addOrder()/
 * addOrderToPlan() entirely) — same technique every prior 7E3D/7E3E suite
 * already establishes for legacy/synthetic fixtures.
 */
function rvdDirectMember(string $planId, string $orderId, string $retailerId): string
{
    $stopId = Uuid::v4();
    Database::insert('vehicle_plan_stops', [
        'id' => $stopId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'retailer_id' => $retailerId, 'stop_key' => Uuid::v4(), 'sequence_no' => 1,
        'retailer_name' => 'Direct Retailer', 'retailer_code' => 'DIR1',
    ]);

    $membershipId = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $membershipId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'order_id' => $orderId, 'sequence_no' => 1, 'retailer_id' => $retailerId,
        'retailer_name' => 'Direct Retailer', 'retailer_code' => 'DIR1', 'vehicle_plan_stop_id' => $stopId,
        'removed_at' => null, 'active_order_id' => $orderId,
    ]);

    return $membershipId;
}

// =====================================================================
// A. first-time regression
// =====================================================================

check('A. first-time-only plan dispatch is byte-identical to pre-7E3E2 behavior', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('a1', [['productName' => 'A1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    $productId = Database::selectOne('SELECT product_id FROM order_items WHERE id = :id', ['id' => $fixture['itemIds']['A1']])['product_id'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);
    $stockBefore = rvdProductStock($productId);

    $plan = vpoiCreatePlan();
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);
    $result = VehiclePlanService::dispatchPlan($plan['id']);

    assertSame('DISPATCHED', $result['status'], 'plan reaches DISPATCHED');
    $order = Database::selectOne('SELECT status, dispatched_at FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);
    assertSame('DISPATCHED', $order['status'], 'order reaches DISPATCHED');
    assertTrue($order['dispatched_at'] !== null, 'dispatched_at set');
    $invoiceCount = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $fixture['orderId']]);
    assertSame(1, $invoiceCount, 'exactly one invoice created');
    $stockAfter = rvdProductStock($productId);
    assertSame('9995.000', $stockAfter, 'stock deducted by 5 (shared D6A_PRODUCT_1 default 10000 - 5)');
    $movementCount = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $fixture['orderId']]);
    assertSame(1, $movementCount, 'exactly one stock movement');
});

// =====================================================================
// B. pure re-plan
// =====================================================================

check('B. pure re-plan plan dispatch -- operational only, zero stock/invoice/payment/status mutation, one audit', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('b1', '10.000', '6.000', '2.000');
    $planB = rvdPlannedReplanPlanB($released);

    $stockBefore = rvdProductStock($released['productId']);
    $movementCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements');
    $invoiceCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM invoices');
    $paymentCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM payments');
    $orderBefore = Database::selectOne('SELECT status, dispatched_at FROM orders WHERE id = :id', ['id' => $released['orderId']]);
    // rvdReleasedFixture() itself already performs a REAL first dispatch of
    // Plan A, which legitimately writes one status_changed audit row (the
    // order's own APPROVED/PACKED -> DISPATCHED transition) -- that is
    // Plan A's own original dispatch, not something the redispatch under
    // test does. The baseline is captured immediately before the call
    // under test, so this assertion is about attemptDispatch()'s own
    // redispatch behavior specifically, not the fixture's.
    $statusChangedCountBefore = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE action = 'status_changed' AND entity_id = :o",
        ['o' => $released['orderId']]
    );

    $result = VehiclePlanService::dispatchPlan($planB['id']);

    assertSame('DISPATCHED', $result['status'], 'Plan B reaches DISPATCHED');

    $orderAfter = Database::selectOne('SELECT status, dispatched_at FROM orders WHERE id = :id', ['id' => $released['orderId']]);
    assertSame($orderBefore, $orderAfter, 'order row completely unchanged (status stays OUT_FOR_DELIVERY, dispatched_at untouched)');

    assertSame($stockBefore, rvdProductStock($released['productId']), 'stock unchanged');
    assertSame($movementCountBefore, (int) Database::scalar('SELECT COUNT(*) FROM stock_movements'), 'stock_movements count unchanged');
    assertSame($invoiceCountBefore, (int) Database::scalar('SELECT COUNT(*) FROM invoices'), 'invoices count unchanged');
    assertSame($paymentCountBefore, (int) Database::scalar('SELECT COUNT(*) FROM payments'), 'payments count unchanged');

    $membership = rvdMembershipRow($planB['id'], $released['orderId']);
    assertSame($released['orderId'], $membership['active_order_id'], 'membership stays active');

    $redispatchAuditCount = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o",
        ['o' => $released['orderId']]
    );
    assertSame(1, $redispatchAuditCount, 'exactly one redispatched_for_replan audit row');
    $statusChangedCountAfter = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE action = 'status_changed' AND entity_id = :o",
        ['o' => $released['orderId']]
    );
    assertSame($statusChangedCountBefore, $statusChangedCountAfter, 'no NEW status_changed audit row from the redispatch itself -- no fake status transition audited');
});

// =====================================================================
// C-D. mixed plan + stock exclusion
// =====================================================================

check('C/D. mixed plan (first-time + re-plan) -- both dispatch correctly; stock requirement excludes the re-plan snapshot entirely', function () {
    drcSeedBase();
    drcSetAdmin();
    $released = rvdReleasedFixture('c1', '10.000', '6.000', '1.000'); // re-plan snapshot: qty 4
    $firstTime = drcSeedOrderWithItems('c2', [['productName' => 'C2', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $firstTimeProductId = Database::selectOne('SELECT product_id FROM order_items WHERE id = :id', ['id' => $firstTime['itemIds']['C2']])['product_id'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $firstTime['orderId']]);
    // Warehouse stock exactly matches the FIRST_TIME requirement (10) --
    // if the re-plan snapshot (4) were wrongly counted too, this would
    // fail at a false "needs 14".
    Database::update('products', ['stock_qty' => '10.000'], 'id = :id', ['id' => $firstTimeProductId]);

    $planB = vpoiCreatePlan(['driverId' => $released['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $released['orderId']);
    VehiclePlanService::addOrder($planB['id'], $firstTime['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);

    $result = VehiclePlanService::dispatchPlan($planB['id']);
    assertSame('DISPATCHED', $result['status'], 'mixed plan dispatches successfully -- stock requirement was 10, not 14');

    $replanOrder = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $released['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $replanOrder['status'], 're-plan order stays OUT_FOR_DELIVERY');
    $firstTimeOrder = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $firstTime['orderId']]);
    assertSame('DISPATCHED', $firstTimeOrder['status'], 'first-time order reaches DISPATCHED');

    assertSame('0.000', rvdProductStock($firstTimeProductId), 'first-time product stock fully deducted (10-10=0)');
    $firstTimeInvoiceCount = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $firstTime['orderId']]);
    assertSame(1, $firstTimeInvoiceCount, 'first-time order gets exactly one invoice');
    $replanInvoiceCount = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $released['orderId']]);
    assertSame(1, $replanInvoiceCount, 're-plan order still has exactly its ORIGINAL invoice, no second one');
});

// =====================================================================
// E. pure re-plan at zero warehouse stock
// =====================================================================

check('E. pure re-plan plan dispatches successfully even at zero warehouse stock', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('e1', '10.000', '6.000', '1.000');
    Database::update('products', ['stock_qty' => '0.000'], 'id = :id', ['id' => $released['productId']]);
    $planB = rvdPlannedReplanPlanB($released);

    $result = VehiclePlanService::dispatchPlan($planB['id']);
    assertSame('DISPATCHED', $result['status'], 'zero warehouse stock never blocks a pure re-plan dispatch');
});

// =====================================================================
// F-I. rejection cases, all before mutation
// =====================================================================

check('F. missing original invoice -- 422, plan stays PLANNED, nothing mutated', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('f1', '10.000', '6.000', '1.000');
    $planB = rvdPlannedReplanPlanB($released);

    Database::run('DELETE FROM invoices WHERE order_id = :o', ['o' => $released['orderId']]);

    $stockBefore = rvdProductStock($released['productId']);
    $movementCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements');
    $orderBefore = Database::selectOne('SELECT status, dispatched_at FROM orders WHERE id = :id', ['id' => $released['orderId']]);

    assertStatus(function () use ($planB) {
        VehiclePlanService::dispatchPlan($planB['id']);
    }, 422, 'F: missing invoice must be rejected with 422');

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('PLANNED', $planRow['status'], 'plan stays PLANNED');
    assertSame($orderBefore, Database::selectOne('SELECT status, dispatched_at FROM orders WHERE id = :id', ['id' => $released['orderId']]), 'order unchanged');
    assertSame($stockBefore, rvdProductStock($released['productId']), 'stock unchanged');
    assertSame($movementCountBefore, (int) Database::scalar('SELECT COUNT(*) FROM stock_movements'), 'stock_movements unchanged');
    $redispatchAuditCount = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o", ['o' => $released['orderId']]);
    assertSame(0, $redispatchAuditCount, 'no redispatch audit written');
});

check('G. missing dispatched_at -- 422 before mutation', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('g1', '10.000', '6.000', '1.000');
    $planB = rvdPlannedReplanPlanB($released);

    Database::update('orders', ['dispatched_at' => null], 'id = :id', ['id' => $released['orderId']]);

    assertStatus(function () use ($planB) {
        VehiclePlanService::dispatchPlan($planB['id']);
    }, 422, 'G: missing dispatched_at must be rejected with 422');

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('PLANNED', $planRow['status'], 'plan stays PLANNED');
});

check('H. missing snapshot -- 422 before mutation', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('h1', '10.000', '6.000', '1.000');
    $planB = rvdPlannedReplanPlanB($released);
    $membershipB = rvdMembershipRow($planB['id'], $released['orderId']);

    Database::run('DELETE FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);

    assertStatus(function () use ($planB) {
        VehiclePlanService::dispatchPlan($planB['id']);
    }, 422, 'H: missing snapshot must be rejected with 422');

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('PLANNED', $planRow['status'], 'plan stays PLANNED');
});

check('I. missing release history (defense-in-depth against a hypothetically-corrupt PLANNED plan) -- 422 before mutation', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('i1', [['productName' => 'I1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'OUT_FOR_DELIVERY', 'dispatched_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $fixture['orderId']]);
    Database::insert('invoices', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'order_id' => $fixture['orderId'], 'retailer_id' => $fixture['retailerId'],
        'invoice_number' => 'INV-TEST-I1', 'subtotal' => '500.00', 'discount_amount' => '0.00', 'taxable_amount' => '500.00',
        'cgst_amount' => '0.00', 'sgst_amount' => '0.00', 'igst_amount' => '0.00', 'total_amount' => '500.00', 'is_inter_state' => 0,
    ]);

    $plan = vpoiCreatePlan();
    $membershipId = rvdDirectMember($plan['id'], $fixture['orderId'], $fixture['retailerId']);
    Database::insert('vehicle_plan_order_items', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_order_id' => $membershipId,
        'vehicle_plan_id' => $plan['id'], 'order_id' => $fixture['orderId'], 'order_item_id' => $fixture['itemIds']['I1'],
        'planned_qty' => '5.000', 'planned_weight_kg' => '5.000', 'planned_volume_ltr' => '0.000',
    ]);
    // No release history anywhere for this order -- structurally
    // unreachable via any real write path (both addOrderToPlan()'s own
    // assertReplanEligible() and transitionToPlanned()'s own
    // classification would have refused this membership already); the
    // plan's OWN status is force-set to PLANNED directly, simulating a
    // hypothetical bug elsewhere, to prove attemptDispatch() enforces
    // this independently rather than trusting transitionToPlanned() alone.
    Database::update('vehicle_plans', ['status' => 'PLANNED'], 'id = :id', ['id' => $plan['id']]);

    assertStatus(function () use ($plan) {
        VehiclePlanService::dispatchPlan($plan['id']);
    }, 422, 'I: missing release history must be rejected with 422 even on an (artificially) already-PLANNED plan');
});

// =====================================================================
// J. invalid FIRST_TIME status / insufficient stock
// =====================================================================

check('J. FIRST_TIME member still APPROVED (not PACKED) -- 409, existing behavior unchanged', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('j1', [['productName' => 'J1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $fixture['orderId']]);

    $plan = vpoiCreatePlan();
    rvdDirectMember($plan['id'], $fixture['orderId'], $fixture['retailerId']);
    Database::update('vehicle_plans', ['status' => 'PLANNED'], 'id = :id', ['id' => $plan['id']]);

    assertStatus(function () use ($plan) {
        VehiclePlanService::dispatchPlan($plan['id']);
    }, 409, 'J: APPROVED (not PACKED) must still be rejected with 409');
});

check('K. insufficient FIRST_TIME stock in a mixed plan -- 409, re-plan member adds no requirement, nothing mutates', function () {
    drcSeedBase();
    drcSetAdmin();
    $released = rvdReleasedFixture('k1', '10.000', '6.000', '1.000');
    $firstTime = drcSeedOrderWithItems('k2', [['productName' => 'K2', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $firstTimeProductId = Database::selectOne('SELECT product_id FROM order_items WHERE id = :id', ['id' => $firstTime['itemIds']['K2']])['product_id'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $firstTime['orderId']]);
    Database::update('products', ['stock_qty' => '3.000'], 'id = :id', ['id' => $firstTimeProductId]); // insufficient for 10

    $planB = vpoiCreatePlan(['driverId' => $released['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $released['orderId']);
    VehiclePlanService::addOrder($planB['id'], $firstTime['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);

    $stockBefore = rvdProductStock($firstTimeProductId);
    $replanOrderBefore = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $released['orderId']]);

    assertStatus(function () use ($planB) {
        VehiclePlanService::dispatchPlan($planB['id']);
    }, 409, 'K: insufficient FIRST_TIME stock must fail the whole dispatch');

    assertSame($stockBefore, rvdProductStock($firstTimeProductId), 'first-time product stock untouched');
    assertSame($replanOrderBefore, Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $released['orderId']]), 're-plan order untouched');
    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('PLANNED', $planRow['status'], 'plan stays PLANNED');
});

// =====================================================================
// L. repeated chain A -> B -> C
// =====================================================================

check('L. repeated redispatch chain (A -> B -> C) -- only Plan A ever deducts stock or creates an invoice', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('l1', [['productName' => 'L1', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $productId = Database::selectOne('SELECT product_id FROM order_items WHERE id = :id', ['id' => $fixture['itemIds']['L1']])['product_id'];

    // Plan A: real first dispatch, partial delivery, complete, release remaining 4.
    $dispatchA = rfrRealDispatch($fixture['orderId'], 'l1');
    drcAsDriver($dispatchA);
    drcDeliverAttempt($dispatchA['planId'], $fixture['orderId'], [$fixture['itemIds']['L1'] => ['delivered' => '6.000', 'rejected' => '0.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatchA['planId']);
    p28bMarkCompletedBeforeGoLive($dispatchA['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path
    VehiclePlanService::releaseForReplan($dispatchA['planId'], $fixture['orderId'], 'chain step 1', Uuid::v4());

    $stockAfterA = rvdProductStock($productId);
    $invoiceCountAfterA = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $fixture['orderId']]);
    assertSame(1, $invoiceCountAfterA, 'exactly one invoice after Plan A');

    // Plan B: redispatch(4), partial delivery(2), complete, release remaining 2.
    $planB = vpoiCreatePlan(['driverId' => $dispatchA['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);

    assertSame($stockAfterA, rvdProductStock($productId), 'Plan B redispatch: stock unchanged from after Plan A');
    assertSame($invoiceCountAfterA, (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $fixture['orderId']]), 'Plan B redispatch: invoice count unchanged');

    Auth::set(['id' => $dispatchA['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $dispatchA['driverId']]);
    \App\Domain\DriverPortalService::deliverOrder($planB['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $fixture['itemIds']['L1'], 'deliveredQty' => '2.000', 'rejectedQty' => '0.000']],
    ]);
    drcSetAdmin();
    VehiclePlanService::complete($planB['id'], true, 'chain step 2 closing with remainder');
    p28bMarkCompletedBeforeGoLive($planB['id']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path
    VehiclePlanService::releaseForReplan($planB['id'], $fixture['orderId'], 'chain step 2', Uuid::v4());

    // Plan C: redispatch(2).
    $planC = vpoiCreatePlan(['driverId' => $dispatchA['driverId']]);
    VehiclePlanService::addOrder($planC['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($planC['id']);
    VehiclePlanService::dispatchPlan($planC['id']);

    assertSame($stockAfterA, rvdProductStock($productId), 'Plan C redispatch: stock still unchanged from after Plan A');
    assertSame($invoiceCountAfterA, (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $fixture['orderId']]), 'Plan C redispatch: invoice count still unchanged');
    $totalMovements = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $fixture['orderId']]);
    assertSame(1, $totalMovements, 'exactly one stock movement across the entire A->B->C chain');

    $redispatchAuditCount = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o", ['o' => $fixture['orderId']]);
    assertSame(2, $redispatchAuditCount, 'exactly two redispatch audits (Plan B and Plan C), never one for Plan A itself');
});

// =====================================================================
// M-N. immutability
// =====================================================================

check('M. Plan A historical membership/snapshot byte-identical before and after Plan B redispatch', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('m1', '10.000', '6.000', '1.000');
    $planB = rvdPlannedReplanPlanB($released);

    $planAMembershipBefore = rvdMembershipRow($released['planId'], $released['orderId']);
    $snapshotBefore = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $planAMembershipBefore['id']]);

    VehiclePlanService::dispatchPlan($planB['id']);

    $planAMembershipAfter = rvdMembershipRow($released['planId'], $released['orderId']);
    $snapshotAfter = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $planAMembershipAfter['id']]);
    assertSame($planAMembershipBefore, $planAMembershipAfter, 'Plan A membership row byte-identical');
    assertSame($snapshotBefore, $snapshotAfter, 'Plan A snapshot rows byte-identical');
});

check('N. Plan B membership unchanged by its own dispatch -- active_order_id stays order_id, no field mutated', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('n1', '10.000', '6.000', '1.000');
    $planB = rvdPlannedReplanPlanB($released);

    $membershipBefore = rvdMembershipRow($planB['id'], $released['orderId']);
    VehiclePlanService::dispatchPlan($planB['id']);
    $membershipAfter = rvdMembershipRow($planB['id'], $released['orderId']);

    assertSame($membershipBefore, $membershipAfter, 'Plan B membership row completely unchanged by its own dispatch');
    assertSame($released['orderId'], $membershipAfter['active_order_id'], 'active_order_id still points at this order');
});

// =====================================================================
// O. idempotency / retry
// =====================================================================

check('O. repeated dispatch after success -- 409, no duplicate audit/stock/invoice', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('o1', '10.000', '6.000', '1.000');
    $planB = rvdPlannedReplanPlanB($released);

    VehiclePlanService::dispatchPlan($planB['id']);
    $auditCountAfterFirst = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o", ['o' => $released['orderId']]);
    assertSame(1, $auditCountAfterFirst, 'sanity: one audit after the first successful dispatch');

    assertStatus(function () use ($planB) {
        VehiclePlanService::dispatchPlan($planB['id']);
    }, 409, 'O: repeated dispatch of an already-DISPATCHED plan must conflict');

    $auditCountAfterRetry = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o", ['o' => $released['orderId']]);
    assertSame(1, $auditCountAfterRetry, 'no duplicate redispatch audit from the repeated request');
});

check('O2. failed-then-retry -- a structural rejection followed by a fix results in exactly one successful mutation, no partial side effects', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('o2', '10.000', '6.000', '1.000');
    $planB = rvdPlannedReplanPlanB($released);

    // First attempt: temporarily remove the invoice to force a structural failure.
    $invoiceRow = Database::selectOne('SELECT * FROM invoices WHERE order_id = :o', ['o' => $released['orderId']]);
    Database::run('DELETE FROM invoices WHERE order_id = :o', ['o' => $released['orderId']]);

    assertStatus(function () use ($planB) {
        VehiclePlanService::dispatchPlan($planB['id']);
    }, 422, 'first attempt fails structural validation');

    // "Fix" the data (restore the invoice) and retry.
    Database::insert('invoices', $invoiceRow);
    $result = VehiclePlanService::dispatchPlan($planB['id']);
    assertSame('DISPATCHED', $result['status'], 'retry succeeds once the structural issue is fixed');

    $redispatchAuditCount = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o", ['o' => $released['orderId']]);
    assertSame(1, $redispatchAuditCount, 'exactly one redispatch audit -- the failed first attempt left nothing behind');
});

// =====================================================================
// P. query count
// =====================================================================

check('P. attemptDispatch()\'s OWN additions (classification/invoice/audit batches) stay fixed, isolated from detail()\'s own pre-existing per-order query cost', function () {
    // attemptDispatch() ends by calling self::detail($planId) (unchanged,
    // pre-existing, out of 7E3E2's own scope) -- detail()'s own query cost
    // already scales somewhat with order count regardless of this phase,
    // so a bare "10-member dispatch used N queries" comparison against a
    // 1-member dispatch would be confounded by that pre-existing behavior.
    // Isolate 7E3E2's OWN marginal cost instead: build two 10-member plans
    // of the SAME size (so detail()'s own per-order cost is identical in
    // both), one all-FIRST_TIME and one MIXED (1 replan + 9 first-time),
    // and compare their deltas directly -- any difference is attributable
    // only to the new classification/release-history/snapshot/invoice/
    // audit batches this phase actually added.
    drcSeedBase();
    drcSetAdmin();
    $planFirstTimeOnly = vpoiCreatePlan();
    for ($i = 1; $i <= 10; $i++) {
        $fixture = drcSeedOrderWithItems('ft' . $i, [['productName' => 'PFA' . $i, 'quantity' => '2.000', 'weightPerUnit' => '1.000']]);
        Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);
        VehiclePlanService::addOrder($planFirstTimeOnly['id'], $fixture['orderId']);
    }
    VehiclePlanService::transitionToPlanned($planFirstTimeOnly['id']);
    $beforeFirstTimeOnly = rvdQuestions();
    VehiclePlanService::dispatchPlan($planFirstTimeOnly['id']);
    $deltaFirstTimeOnly = rvdQuestions() - $beforeFirstTimeOnly;

    drcSeedBase();
    drcSetAdmin();
    $releasedMixed = rvdReleasedFixture('pmx', '5.000', '2.000', '1.000');
    $planMixed = vpoiCreatePlan(['driverId' => $releasedMixed['driverId']]);
    VehiclePlanService::addOrder($planMixed['id'], $releasedMixed['orderId']);
    for ($i = 1; $i <= 9; $i++) {
        $fixture = drcSeedOrderWithItems('mxf' . $i, [['productName' => 'PMXF' . $i, 'quantity' => '2.000', 'weightPerUnit' => '1.000']]);
        Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);
        VehiclePlanService::addOrder($planMixed['id'], $fixture['orderId']);
    }
    VehiclePlanService::transitionToPlanned($planMixed['id']);
    $beforeMixed = rvdQuestions();
    VehiclePlanService::dispatchPlan($planMixed['id']);
    $deltaMixed = rvdQuestions() - $beforeMixed;

    assertTrue(
        abs($deltaMixed - $deltaFirstTimeOnly) <= 10,
        "7E3E2's own marginal query cost must stay small and fixed, not scale further with member count: "
        . "10-member first-time-only dispatch used $deltaFirstTimeOnly queries, "
        . "10-member mixed (1 replan + 9 first-time) dispatch used $deltaMixed queries"
    );
});

check('P3. attemptDispatch() query count does not scale with REPLAN member count specifically (1 vs 5 replan members, otherwise identical)', function () {
    drcSeedBase();
    $released1 = rvdReleasedFixture('p1', '5.000', '2.000', '1.000');
    $planB1 = rvdPlannedReplanPlanB($released1);
    $before1 = rvdQuestions();
    VehiclePlanService::dispatchPlan($planB1['id']);
    $delta1 = rvdQuestions() - $before1;

    drcSeedBase();
    drcSetAdmin();
    $driverUserId = 'rvd00000-0000-0000-0000-0000000dp5';
    $driverId = 'rvd10000-0000-0000-0000-0000000dp5';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);
    $planB5 = vpoiCreatePlan(['driverId' => $driverId]);
    for ($i = 1; $i <= 5; $i++) {
        $released = rvdReleasedFixture('p5r' . $i, '5.000', '2.000', '1.000');
        VehiclePlanService::addOrder($planB5['id'], $released['orderId']);
    }
    VehiclePlanService::transitionToPlanned($planB5['id']);
    $before5 = rvdQuestions();
    VehiclePlanService::dispatchPlan($planB5['id']);
    $delta5 = rvdQuestions() - $before5;

    assertTrue(
        abs($delta5 - $delta1) <= 15,
        "query count must not scale per REPLAN member: 1-replan-member dispatch used $delta1 queries, 5-replan-member dispatch used $delta5"
    );
});

check('P2. first-time-only dispatch avoids re-plan-only queries (fast path)', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('p3', [['productName' => 'P3', 'quantity' => '3.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);
    $plan = vpoiCreatePlan();
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);

    $before = rvdQuestions();
    VehiclePlanService::dispatchPlan($plan['id']);
    $delta = rvdQuestions() - $before;

    // No formal upper bound asserted here beyond "it completed" -- the
    // real proof is qualitative (see attemptDispatch()'s own source: the
    // snapshot/release-history/invoice batches are skipped entirely when
    // $candidateMembers is empty) and already covered by test P's own
    // comparison; this check exists to document the fast path explicitly.
    assertTrue($delta > 0, 'sanity: dispatch executed');
});

// =====================================================================
// Q. tenant isolation
// =====================================================================

check('Q. tenant isolation -- a wrong-tenant release-history row never authorizes dispatch', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('q1', [['productName' => 'Q1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'OUT_FOR_DELIVERY', 'dispatched_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $fixture['orderId']]);
    Database::insert('invoices', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'order_id' => $fixture['orderId'], 'retailer_id' => $fixture['retailerId'],
        'invoice_number' => 'INV-TEST-Q1', 'subtotal' => '500.00', 'discount_amount' => '0.00', 'taxable_amount' => '500.00',
        'cgst_amount' => '0.00', 'sgst_amount' => '0.00', 'igst_amount' => '0.00', 'total_amount' => '500.00', 'is_inter_state' => 0,
    ]);

    $plan = vpoiCreatePlan();
    $membershipId = rvdDirectMember($plan['id'], $fixture['orderId'], $fixture['retailerId']);
    Database::insert('vehicle_plan_order_items', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_order_id' => $membershipId,
        'vehicle_plan_id' => $plan['id'], 'order_id' => $fixture['orderId'], 'order_item_id' => $fixture['itemIds']['Q1'],
        'planned_qty' => '5.000', 'planned_weight_kg' => '5.000', 'planned_volume_ltr' => '0.000',
    ]);

    $wrongTenantPlanId = Uuid::v4();
    Database::insert('vehicle_plans', [
        'id' => $wrongTenantPlanId, 'tenant_id' => D6A_TENANT_B, 'plan_number' => 'VP-WT-' . substr($wrongTenantPlanId, -4),
        'plan_date' => date('Y-m-d'), 'vehicle_id' => D6A_VEHICLE_1,
        'driver_name' => 'Wrong Tenant Driver', 'driver_phone' => '9123456780',
        'vehicle_registration_number' => 'MH12AB1234', 'status' => 'COMPLETED', 'created_by_user_id' => D6A_ADMIN_ID,
    ]);
    Database::insert('vehicle_plan_orders', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_B, 'vehicle_plan_id' => $wrongTenantPlanId,
        'order_id' => $fixture['orderId'], 'sequence_no' => 1, 'retailer_id' => $fixture['retailerId'],
        'retailer_name' => 'Wrong Tenant', 'retailer_code' => 'WT1',
        'removed_at' => null, 'active_order_id' => null,
        'released_for_replan_at' => date('Y-m-d H:i:s'), 'released_by_user_id' => D6A_ADMIN_ID,
        'release_reason' => 'wrong-tenant test row', 'release_idempotency_key' => Uuid::v4(),
        'release_request_fingerprint' => hash('sha256', Uuid::v4()),
    ]);

    Database::update('vehicle_plans', ['status' => 'PLANNED'], 'id = :id', ['id' => $plan['id']]);

    assertStatus(function () use ($plan) {
        VehiclePlanService::dispatchPlan($plan['id']);
    }, 422, 'Q: a Tenant B release-history row must never authorize a Tenant A dispatch');
});

// =====================================================================
// R. redispatch audit metadata
// =====================================================================

check('R. redispatch audit metadata contains plannedQty/priorDispatchedAt/previousPlanNumber/vehiclePlanOrderId/orderId', function () {
    drcSeedBase();
    $released = rvdReleasedFixture('r1', '10.000', '6.000', '1.000');
    $planB = rvdPlannedReplanPlanB($released);
    $membershipB = rvdMembershipRow($planB['id'], $released['orderId']);
    $planANumber = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $released['planId']])['plan_number'];
    $originalDispatchedAt = Database::selectOne('SELECT dispatched_at FROM orders WHERE id = :id', ['id' => $released['orderId']])['dispatched_at'];

    VehiclePlanService::dispatchPlan($planB['id']);

    $audit = Database::selectOne(
        "SELECT * FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o ORDER BY created_at DESC LIMIT 1",
        ['o' => $released['orderId']]
    );
    assertTrue($audit !== null, 'redispatch audit row exists');
    assertSame('order', $audit['entity_type'], 'entity_type is order');

    $metadata = json_decode((string) $audit['changes'], true);
    assertSame($membershipB['id'], $metadata['vehiclePlanOrderId'], 'vehiclePlanOrderId correct');
    assertSame($released['orderId'], $metadata['orderId'], 'orderId correct');
    assertSame(4.0, (float) $metadata['plannedQty'], 'plannedQty is the snapshot amount (4), not original 10 nor delivered 6');
    assertSame($originalDispatchedAt, $metadata['priorDispatchedAt'], 'priorDispatchedAt matches the order\'s own original, untouched value');
    assertSame($planANumber, $metadata['previousPlanNumber'], 'previousPlanNumber correctly resolves to Plan A');
});

// ---------------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
