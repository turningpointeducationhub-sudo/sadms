<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3E2 — real, end-to-end release-gate proof of
 * the driver-safety invariant the Phase 7E3E audit's own reasoning
 * (sections 57-61) originally rested on, per that audit's explicit §42-44
 * instruction: "Do NOT simply repeat audit reasoning... Build a real
 * end-to-end fixture." Zero application code is modified by this file —
 * it only exercises already-existing, unmodified write paths.
 *
 * Updated for Phase 7E3E2 (§42-44 of that phase's own implementation
 * task): Plan B now reaches DISPATCHED via the REAL, unmodified
 * VehiclePlanService::dispatchPlan() — the earlier direct SQL status flip
 * (used only because attemptDispatch() had no redispatch branch yet) has
 * been removed entirely, exactly as that task's own §43 requires: "No
 * test should rely on direct SQL for final E2 safety proof."
 *
 * Run: php test_vehicle_plan_e3e2_driver_safety_audit.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\DriverPortalService;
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

// =====================================================================
// The real end-to-end fixture, exactly as specified in §42:
//   Original order qty = 10
//   Plan A: dispatch 10, deliver 6, complete, release remaining 4
//   Plan B: 7E3D snapshot must equal 4; 7E3E1 -> PLANNED; synthetic ->
//           DISPATCHED (standing in for 7E3E2, not yet implemented)
// =====================================================================

check('SETUP. Plan A real dispatch(10) -> deliver(6) -> complete -> release(4)', function () {
    global $orderId, $itemId, $planAId, $driverId, $driverUserId, $retailerId;

    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('e3e2', [[
        'productName' => 'DriverSafety', 'quantity' => '10.000', 'weightPerUnit' => '1.000',
    ]]);
    $orderId = $fixture['orderId'];
    $itemId = $fixture['itemIds']['DriverSafety'];
    $retailerId = $fixture['retailerId'];

    $dispatch = rfrRealDispatch($orderId, 'e3e2');
    $planAId = $dispatch['planId'];
    $driverId = $dispatch['driverId'];
    $driverUserId = $dispatch['driverUserId'];

    drcAsDriver($dispatch);
    drcDeliverAttempt($planAId, $orderId, [$itemId => ['delivered' => '6.000', 'rejected' => '0.000']]);

    drcSetAdmin();
    rfrCompletePlan($planAId);
    p28bReceiveExpectedReturns($planAId); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($planAId, $orderId, 'Phase 7E3E2 audit driver-safety fixture', Uuid::v4());

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'sanity: order released, still OUT_FOR_DELIVERY');
});

check('§43. BINDING SAFETY CONDITION: Plan B\'s real 7E3D snapshot equals global remaining exactly (4), via the real write path, no synthetic shrinkage', function () {
    global $orderId, $itemId, $planBId, $membershipBId, $driverId;

    drcSetAdmin();
    $planB = vpoiCreatePlan(['driverId' => $driverId]);
    $planBId = $planB['id'];
    VehiclePlanService::addOrder($planBId, $orderId);

    $membershipB = Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planBId, 'o' => $orderId]
    );
    $membershipBId = $membershipB['id'];
    assertSame($orderId, $membershipB['active_order_id'], 'sanity: Plan B is the active owner');

    $snapshot = Database::selectOne(
        'SELECT planned_qty FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m',
        ['m' => $membershipBId]
    );

    // Independently computed global remaining, via the same primitive
    // RemainingQuantityService/releaseForReplan() itself already trusts --
    // not re-derived by hand, so this is a genuine cross-check, not a
    // tautology.
    $globalRemaining = \App\Domain\RemainingQuantityService::forOrderItems([$itemId])[$itemId]['remainingQty'];

    assertSame('4.000', (string) $snapshot['planned_qty'], 'Plan B snapshot planned_qty is exactly 4 (10 ordered - 6 delivered)');
    assertSame(4.0, $globalRemaining, 'global remaining, independently computed via RemainingQuantityService, is also exactly 4');
    assertSame(4.0, (float) $snapshot['planned_qty'], 'Plan B snapshot == global remaining, proven via the real 7E3D write path, not a synthetic construction');
});

check('SETUP. Plan B: 7E3E1 transitionToPlanned() -> PLANNED', function () {
    global $planBId;

    drcSetAdmin();
    $result = VehiclePlanService::transitionToPlanned($planBId);
    assertSame('PLANNED', $result['status'], 'Plan B reaches PLANNED via the real, unmodified 7E3E1 code');
});

check('SETUP. Plan B: REAL Phase 7E3E2 dispatchPlan() -> DISPATCHED (operational redispatch, no direct SQL)', function () {
    global $planBId, $orderId;

    $orderBefore = Database::selectOne('SELECT status, dispatched_at FROM orders WHERE id = :id', ['id' => $orderId]);
    $invoiceCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $orderId]);
    $movementCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $orderId]);

    $result = VehiclePlanService::dispatchPlan($planBId);
    assertSame('DISPATCHED', $result['status'], 'Plan B reaches DISPATCHED via the real, unmodified 7E3E2 operational redispatch path');

    $orderAfter = Database::selectOne('SELECT status, dispatched_at FROM orders WHERE id = :id', ['id' => $orderId]);
    assertSame($orderBefore, $orderAfter, 'the real operational redispatch touches nothing on the order itself -- status stays OUT_FOR_DELIVERY, dispatched_at unchanged');

    $invoiceCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $orderId]);
    $movementCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $orderId]);
    assertSame($invoiceCountBefore, $invoiceCountAfter, 'zero new invoices from the redispatch');
    assertSame($movementCountBefore, $movementCountAfter, 'zero new stock movements from the redispatch');

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planBId]);
    assertSame('DISPATCHED', $planRow['status'], 'Plan B now DISPATCHED, driver actions structurally reachable');
});

// =====================================================================
// §42. THE DECISIVE TEST: driver over-snapshot delivery attempt
// =====================================================================

check('§42. Driver attempts to deliver 5 on Plan B (snapshot is 4) -- MUST be rejected', function () {
    global $planBId, $orderId, $itemId, $driverUserId, $driverId;

    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);

    $threw = false;
    $message = '';
    try {
        DriverPortalService::deliverOrder($planBId, $orderId, Uuid::v4(), [
            'items' => [['orderItemId' => $itemId, 'deliveredQty' => '5.000', 'rejectedQty' => '0.000']],
        ]);
    } catch (HttpException $e) {
        $threw = true;
        $message = $e->getMessage();
    }

    assertTrue($threw, 'DECISIVE: a real, unmodified DriverPortalService::deliverOrder() call for 5 units on a 4-unit Plan B snapshot must be rejected');
    assertTrue(str_contains($message, 'exceeds remaining'), 'rejected for the expected reason (exceeds remaining), not some unrelated error: ' . $message);

    // Confirm literally nothing was written by the rejected attempt.
    $eventCount = (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE vehicle_plan_id = :p', ['p' => $planBId]);
    assertSame(0, $eventCount, 'zero delivery_events rows written by the rejected over-delivery attempt');
});

check('§42. Driver then delivers exactly 4 on Plan B -- MUST succeed (the full, correct remaining amount)', function () {
    global $planBId, $orderId, $itemId, $driverUserId, $driverId;

    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);

    $result = DriverPortalService::deliverOrder($planBId, $orderId, Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '4.000', 'rejectedQty' => '0.000']],
    ]);

    assertTrue(isset($result['orderId']), 'the exact-remaining delivery succeeds');

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]);
    assertSame('DELIVERED', $order['status'], 'order now fully resolved -- DELIVERED, correctly, since 6+4=10=original ordered');
});

// ---------------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
