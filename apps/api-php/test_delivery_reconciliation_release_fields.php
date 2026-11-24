<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3G — additive release/active-plan metadata on
 * DeliveryReconciliationService::forOrder(): activeVehiclePlanId/Number/
 * Status, releasedForReplanAt/releaseReason/releasedByUserName/
 * releasedFromPlanNumber. Real-DB, real-code style: every fixture goes
 * through the real VehiclePlanService write paths (addOrder,
 * transitionToPlanned, dispatchPlan, complete, releaseForReplan), never a
 * hand-crafted vehicle_plan_orders row standing in for one of them.
 *
 * Reuses test_vehicle_plan_release_bootstrap.php's own chain wholesale.
 *
 * Run: php test_delivery_reconciliation_release_fields.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Auth;
use App\Core\Database;
use App\Domain\DeliveryReconciliationService;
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

/** Real Plan A: dispatch(10) -> deliver(6) -> complete. Order stays OUT_FOR_DELIVERY, unreleased. */
function drfBaseFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Drf' . $suffix, 'quantity' => $qty, 'weightPerUnit' => '1.000',
    ]]);
    $itemId = $fixture['itemIds']['Drf' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning

    return [
        'orderId' => $fixture['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'],
        'retailerId' => $fixture['retailerId'], 'driverId' => $dispatch['driverId'],
    ];
}

// =====================================================================
// A. Before release — active plan is the just-completed Plan A
// =====================================================================

check('A. before release: activeVehiclePlanId/Number/Status point at the COMPLETED Plan A; release fields all null', function () {
    drcSeedBase();
    $f = drfBaseFixture('a1');

    $result = DeliveryReconciliationService::forOrder($f['orderId']);

    assertSame($f['planId'], $result['activeVehiclePlanId'], 'activeVehiclePlanId is the completed source plan');
    assertSame('COMPLETED', $result['activeVehiclePlanStatus'], 'activeVehiclePlanStatus is COMPLETED');
    assertSame(true, $result['activeVehiclePlanNumber'] !== null, 'activeVehiclePlanNumber is populated');
    assertSame(null, $result['releasedForReplanAt'], 'never released yet');
    assertSame(null, $result['releaseReason'], 'never released yet');
    assertSame(null, $result['releasedByUserName'], 'never released yet');
    assertSame(null, $result['releasedFromPlanNumber'], 'never released yet');
});

// =====================================================================
// B. After release, before re-add — no active plan, release info present
// =====================================================================

check('B. after release, before re-add: activeVehiclePlanId is null; releasedForReplanAt/reason/by/from populated', function () {
    drcSeedBase();
    $f = drfBaseFixture('b1');

    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Retailer requested a later delivery date', Uuid::v4());

    $result = DeliveryReconciliationService::forOrder($f['orderId']);

    assertSame(null, $result['activeVehiclePlanId'], 'no active membership after release, before re-add');
    assertSame(null, $result['activeVehiclePlanNumber'], 'no active membership after release, before re-add');
    assertSame(null, $result['activeVehiclePlanStatus'], 'no active membership after release, before re-add');
    assertSame(true, $result['releasedForReplanAt'] !== null, 'releasedForReplanAt now populated');
    assertSame('Retailer requested a later delivery date', $result['releaseReason'], 'exact release reason surfaced');
    assertSame('Admin', $result['releasedByUserName'], 'released-by user name resolved via join');
    assertSame($result['releasedFromPlanNumber'] !== null, true, 'releasedFromPlanNumber is Plan A\'s own plan_number');
});

// =====================================================================
// C. After re-add to Plan B — active plan now points at Plan B; release
//    history from Plan A remains visible
// =====================================================================

check('C. after re-add to Plan B: activeVehiclePlanId points at Plan B; release history still shows Plan A\'s own release', function () {
    drcSeedBase();
    $f = drfBaseFixture('c1');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Reason C', Uuid::v4());

    $planA = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $f['planId']]);

    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $result = DeliveryReconciliationService::forOrder($f['orderId']);

    assertSame($planB['id'], $result['activeVehiclePlanId'], 'active membership now Plan B');
    assertSame('DRAFT', $result['activeVehiclePlanStatus'], 'Plan B still DRAFT');
    assertSame($planA['plan_number'], $result['releasedFromPlanNumber'], 'release history still correctly attributes to Plan A, not Plan B');
    assertSame('Reason C', $result['releaseReason'], 'release reason unchanged by the re-add');

    VehiclePlanService::transitionToPlanned($planB['id']);
    $result2 = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame('PLANNED', $result2['activeVehiclePlanStatus'], 'reflects PLANNED after transition');

    VehiclePlanService::dispatchPlan($planB['id']);
    $result3 = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame('DISPATCHED', $result3['activeVehiclePlanStatus'], 'reflects DISPATCHED after real safe redispatch');
    assertSame($planB['id'], $result3['activeVehiclePlanId'], 'still Plan B');
});

// =====================================================================
// D. Repeated chain — A released, B released — latest release is B's
// =====================================================================

check('D. repeated chain A->B: latest release info is Plan B\'s own, never Plan A hardcoded', function () {
    drcSeedBase();
    $f = drfBaseFixture('d1');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Reason A', Uuid::v4());

    $planA = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $f['planId']]);

    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);

    Auth::set(['id' => Database::selectOne('SELECT user_id FROM drivers WHERE id = :id', ['id' => $f['driverId']])['user_id'],
        'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    \App\Domain\DriverPortalService::deliverOrder($planB['id'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemId'], 'deliveredQty' => '2', 'rejectedQty' => '0']],
    ]);

    drcSetAdmin();
    VehiclePlanService::complete($planB['id'], true, 'Plan B closed with remainder for chain test.');
    p28bReceiveExpectedReturns($planB['id']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($planB['id'], $f['orderId'], 'Reason B', Uuid::v4());

    $planBRow = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);

    $result = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame('Reason B', $result['releaseReason'], 'latest release reason is B\'s, not A\'s');
    assertSame($planBRow['plan_number'], $result['releasedFromPlanNumber'], 'releasedFromPlanNumber is Plan B, not Plan A');
    assertSame(true, $result['releasedFromPlanNumber'] !== $planA['plan_number'], 'never Plan A hardcoded');
    assertSame(null, $result['activeVehiclePlanId'], 'no active membership yet — released again, not re-added to Plan C');
});

// =====================================================================
// E. First-time order — never released, all fields null except current active plan
// =====================================================================

check('E. first-time order (never released): release fields all null, active plan reflects the single plan it is on', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('e1', [['productName' => 'E1', 'quantity' => '5.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $plan = vpoiCreatePlan();
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);

    $result = DeliveryReconciliationService::forOrder($fixture['orderId']);
    assertSame($plan['id'], $result['activeVehiclePlanId'], 'first-time order still correctly shows its own active plan');
    assertSame('DRAFT', $result['activeVehiclePlanStatus'], 'DRAFT');
    assertSame(null, $result['releasedForReplanAt'], 'never released');
    assertSame(null, $result['releaseReason'], 'never released');
    assertSame(null, $result['releasedByUserName'], 'never released');
    assertSame(null, $result['releasedFromPlanNumber'], 'never released');
});

// =====================================================================
// F. Tenant isolation
// =====================================================================

check('F. tenant isolation: Tenant B\'s active plan/release history never appears on a Tenant A order lookup', function () {
    drcSeedBase();
    $fA = drfBaseFixture('fa1');
    VehiclePlanService::releaseForReplan($fA['planId'], $fA['orderId'], 'Tenant A reason', Uuid::v4());

    drcSetAdmin(D6A_TENANT_B);
    $fixtureB = drcSeedOrderWithItems('fb1', [['productName' => 'FB1', 'quantity' => '5.000']], ['tenant_id' => D6A_TENANT_B]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixtureB['orderId']]);

    drcSetAdmin(D6A_TENANT_A);
    $resultA = DeliveryReconciliationService::forOrder($fA['orderId']);
    assertSame('Tenant A reason', $resultA['releaseReason'], 'Tenant A sees its own release');

    drcSetAdmin(D6A_TENANT_B);
    $resultB = DeliveryReconciliationService::forOrder($fixtureB['orderId']);
    assertSame(null, $resultB['releasedForReplanAt'], 'Tenant B order has no release history of its own');
    assertSame(null, $resultB['releaseReason'], 'Tenant B never sees Tenant A\'s release reason');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
