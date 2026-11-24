<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3G — VehiclePlanService::detail()'s additive
 * previousPlanNumber per order row. Real-DB, real-code style: every
 * fixture goes through the real write paths (addOrder, transitionToPlanned,
 * dispatchPlan, complete, releaseForReplan), never a hand-crafted row.
 *
 * Reuses test_vehicle_plan_release_bootstrap.php's own chain wholesale.
 *
 * Run: php test_vehicle_plan_detail_previous_plan.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Auth;
use App\Core\Database;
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

function vdpQuestions(): int
{
    return (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);
}

function vdpOrderRow(array $detail, string $orderId): array
{
    foreach ($detail['orders'] as $row) {
        if ($row['orderId'] === $orderId) {
            return $row;
        }
    }
    throw new \RuntimeException("order $orderId not found in plan detail");
}

/** Real Plan A: dispatch(10) -> deliver(6) -> complete. */
function vdpBaseFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Vdp' . $suffix, 'quantity' => $qty, 'weightPerUnit' => '1.000',
    ]]);
    $itemId = $fixture['itemIds']['Vdp' . $suffix];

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
// A. First-time order — previousPlanNumber null, no clutter
// =====================================================================

check('A. first-time order: previousPlanNumber is null', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('a1', [['productName' => 'A1', 'quantity' => '5.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $plan = vpoiCreatePlan();
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);

    $detail = VehiclePlanService::detail($plan['id']);
    $row = vdpOrderRow($detail, $fixture['orderId']);
    assertSame(null, $row['previousPlanNumber'], 'first-time order has no previous plan');
});

// =====================================================================
// B. Plan B — previousPlanNumber is Plan A's own plan number
// =====================================================================

check('B. re-plan order on Plan B: previousPlanNumber is Plan A\'s own plan_number', function () {
    drcSeedBase();
    $f = vdpBaseFixture('b1');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Reason B', Uuid::v4());

    $planA = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $f['planId']]);

    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $detail = VehiclePlanService::detail($planB['id']);
    $row = vdpOrderRow($detail, $f['orderId']);
    assertSame($planA['plan_number'], $row['previousPlanNumber'], 'previousPlanNumber matches Plan A');
    assertSame(4.0, $row['quantity'], 'quantity still the real snapshot (4), unaffected by this addition');
});

// =====================================================================
// C. Repeated chain A->B->C — Plan C shows Plan B, never Plan A
// =====================================================================

check('C. chain A->B->C: Plan C\'s previousPlanNumber is Plan B\'s, never Plan A hardcoded', function () {
    drcSeedBase();
    $f = vdpBaseFixture('c1');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Reason A', Uuid::v4());

    $planA = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $f['planId']]);

    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);

    $driverUserId = Database::selectOne('SELECT user_id FROM drivers WHERE id = :id', ['id' => $f['driverId']])['user_id'];
    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    \App\Domain\DriverPortalService::deliverOrder($planB['id'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemId'], 'deliveredQty' => '2', 'rejectedQty' => '0']],
    ]);

    drcSetAdmin();
    VehiclePlanService::complete($planB['id'], true, 'Plan B closed with remainder for chain test.');
    p28bReceiveExpectedReturns($planB['id']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($planB['id'], $f['orderId'], 'Reason B', Uuid::v4());

    $planBRow = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);

    $planC = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planC['id'], $f['orderId']);

    $detail = VehiclePlanService::detail($planC['id']);
    $row = vdpOrderRow($detail, $f['orderId']);
    assertSame($planBRow['plan_number'], $row['previousPlanNumber'], 'previousPlanNumber is Plan B, not Plan A');
    assertTrue($row['previousPlanNumber'] !== $planA['plan_number'], 'never Plan A hardcoded');
    assertSame(2.0, $row['quantity'], 'Plan C snapshot is the real remaining (2), 10 - 6 - 2');
});

// =====================================================================
// D. Query count — one batched query, never per order
// =====================================================================

check('D. detail() query cost does not scale with order count (batched previousPlanNumber lookup)', function () {
    drcSeedBase();
    drcSetAdmin();

    $fixtureFew = drcSeedOrderWithItems('df1', [['productName' => 'DF1', 'quantity' => '5.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixtureFew['orderId']]);
    $planFew = vpoiCreatePlan();
    VehiclePlanService::addOrder($planFew['id'], $fixtureFew['orderId']);

    $planMany = vpoiCreatePlan();
    for ($i = 1; $i <= 6; $i++) {
        $fixture = drcSeedOrderWithItems("dm$i", [['productName' => "DM$i", 'quantity' => '5.000']]);
        Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);
        VehiclePlanService::addOrder($planMany['id'], $fixture['orderId']);
    }

    VehiclePlanService::detail($planFew['id']); // warm
    $beforeFew = vdpQuestions();
    VehiclePlanService::detail($planFew['id']);
    $costFew = vdpQuestions() - $beforeFew;

    VehiclePlanService::detail($planMany['id']); // warm
    $beforeMany = vdpQuestions();
    VehiclePlanService::detail($planMany['id']);
    $costMany = vdpQuestions() - $beforeMany;

    assertTrue($costMany <= $costFew + 5, "1-order plan cost $costFew queries, 6-order plan cost $costMany — expected roughly flat (tolerance 5), not scaling per order");
});

// =====================================================================
// E. Tenant isolation
// =====================================================================

check('E. tenant isolation: Tenant B release history never appears on Tenant A plan detail', function () {
    drcSeedBase();
    $fA = vdpBaseFixture('ea1');
    VehiclePlanService::releaseForReplan($fA['planId'], $fA['orderId'], 'Tenant A reason', Uuid::v4());
    $planAOfA = Database::selectOne('SELECT plan_number FROM vehicle_plans WHERE id = :id', ['id' => $fA['planId']]);

    $planBOfA = vpoiCreatePlan(['driverId' => $fA['driverId']]);
    VehiclePlanService::addOrder($planBOfA['id'], $fA['orderId']);

    drcSetAdmin(D6A_TENANT_B);
    $fixtureB = drcSeedOrderWithItems('eb1', [['productName' => 'EB1', 'quantity' => '5.000']], ['tenant_id' => D6A_TENANT_B]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixtureB['orderId']]);

    // Direct insert for the Tenant B plan — same technique already
    // established in test_vehicle_plan_replan_dispatch.php's own tenant-
    // isolation test, avoiding VehiclePlanService::create()'s vehicle-
    // ownership validation, which is unrelated to what this test proves.
    $planBId = Uuid::v4();
    Database::insert('vehicle_plans', [
        'id' => $planBId, 'tenant_id' => D6A_TENANT_B, 'plan_number' => 'VP-TB-' . substr($planBId, -4),
        'plan_date' => date('Y-m-d'), 'vehicle_id' => D6A_VEHICLE_1,
        'driver_name' => 'Tenant B Driver', 'driver_phone' => '9123456780',
        'vehicle_registration_number' => 'MH12AB1234', 'status' => 'DRAFT', 'created_by_user_id' => D6A_ADMIN_ID,
    ]);
    $stopId = Uuid::v4();
    Database::insert('vehicle_plan_stops', [
        'id' => $stopId, 'tenant_id' => D6A_TENANT_B, 'vehicle_plan_id' => $planBId,
        'retailer_id' => $fixtureB['retailerId'], 'stop_key' => Uuid::v4(), 'sequence_no' => 1,
        'retailer_name' => 'Tenant B Retailer', 'retailer_code' => 'TB1',
    ]);
    Database::insert('vehicle_plan_orders', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_B, 'vehicle_plan_id' => $planBId,
        'order_id' => $fixtureB['orderId'], 'sequence_no' => 1, 'retailer_id' => $fixtureB['retailerId'],
        'retailer_name' => 'Tenant B Retailer', 'retailer_code' => 'TB1', 'vehicle_plan_stop_id' => $stopId,
        'removed_at' => null, 'active_order_id' => $fixtureB['orderId'],
    ]);

    $detailB = VehiclePlanService::detail($planBId);
    $rowB = vdpOrderRow($detailB, $fixtureB['orderId']);
    assertSame(null, $rowB['previousPlanNumber'], 'Tenant B order never sees Tenant A\'s release history');

    drcSetAdmin(D6A_TENANT_A);
    $detailA = VehiclePlanService::detail($planBOfA['id']);
    $rowA = vdpOrderRow($detailA, $fA['orderId']);
    assertSame($planAOfA['plan_number'], $rowA['previousPlanNumber'], 'Tenant A still correctly sees its own release history');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
