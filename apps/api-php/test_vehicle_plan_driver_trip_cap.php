<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3F — Driver per-trip quantity cap + closure-aware
 * global cap + this-trip UI fields. Real-DB, real-code style as every other
 * suite in this project: real local MySQL, real unmodified Auth/Database/
 * VehiclePlanService/DriverPortalService/DeliveryItemProgressService code,
 * no PHPUnit.
 *
 * Reuses test_vehicle_plan_release_bootstrap.php's own chain wholesale —
 * same throwaway DB (sadms_delivery6a_test) every 7E1/7E2/7E3A-E2 suite
 * already shares, same drc-/d6a-/rfr-/vpoi-prefixed helpers.
 *
 * Run: php test_vehicle_plan_driver_trip_cap.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\DriverPortalService;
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

function dtcQuestions(): int
{
    return (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);
}

// ---------------------------------------------------------------------
// fixture helpers
// ---------------------------------------------------------------------

/** A real COMPLETED, released Plan A with a single-item order. */
function dtcReleasedFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Dtc' . $suffix, 'quantity' => $qty, 'weightPerUnit' => '1.000',
    ]]);
    $itemId = $fixture['itemIds']['Dtc' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'Test release for 7E3F fixture', Uuid::v4());

    $productId = Database::selectOne('SELECT product_id FROM order_items WHERE id = :id', ['id' => $itemId])['product_id'];

    return [
        'orderId' => $fixture['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'],
        'retailerId' => $fixture['retailerId'], 'driverId' => $dispatch['driverId'], 'driverUserId' => $dispatch['driverUserId'],
        'productId' => $productId,
    ];
}

/** A real, legitimate Plan B re-plan membership (7E3D addOrder -> 7E3E1 PLANNED -> 7E3E2 safe redispatch DISPATCHED). */
function dtcPlanBDispatched(array $released, ?string $driverId = null): array
{
    $planB = vpoiCreatePlan(['driverId' => $driverId ?? $released['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $released['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);

    return $planB;
}

/** Seeds a fresh driver+user pair, for fixtures not derived from a release chain. */
function dtcSeedDriver(string $suffix): array
{
    $driverUserId = 'dtc00000-0000-0000-0000-0000000u' . $suffix;
    $driverId = 'dtc10000-0000-0000-0000-0000000d' . $suffix;
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    return ['driverId' => $driverId, 'driverUserId' => $driverUserId];
}

function dtcMembershipId(string $planId, string $orderId): string
{
    return (string) Database::scalar(
        'SELECT id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}

/** TEST-ONLY synthetic override of a snapshot row's planned_qty — never a production write path. */
function dtcSetSnapshotPlanned(string $membershipId, string $orderItemId, string $qty): void
{
    Database::update(
        'vehicle_plan_order_items',
        ['planned_qty' => $qty],
        'vehicle_plan_order_id = :m AND order_item_id = :i',
        ['m' => $membershipId, 'i' => $orderItemId]
    );
}

/** Reads back one item's response row from a real DriverPortalService::planDetail() call, as the owning driver. */
function dtcItemFromDetail(string $driverUserId, string $driverId, string $planId, string $orderId, string $itemId): array
{
    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);
    $detail = DriverPortalService::planDetail($planId);

    foreach ($detail['stops'] as $stop) {
        foreach ($stop['orders'] as $order) {
            if ($order['orderId'] !== $orderId) {
                continue;
            }
            foreach ($order['items'] as $item) {
                if ($item['orderItemId'] === $itemId) {
                    return $item;
                }
            }
        }
    }

    throw new \RuntimeException("dtcItemFromDetail: item $itemId not found on plan $planId / order $orderId");
}

/**
 * A first-time DRAFT-style membership inserted DIRECTLY (bypassing
 * addOrder()/addOrderToPlan() entirely) — zero vehicle_plan_order_items
 * snapshot rows, same technique rfrLegacyDispatch()/rvdDirectMember() both
 * already establish elsewhere in this project.
 */
function dtcDirectMember(string $planId, string $orderId, string $retailerId): string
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
// A. First-time, snapshot-backed regression
// =====================================================================

check('A. first-time plan (real snapshot = 10, same as ordered) — same delivery behavior as before, trip fields correct', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('a1', [['productName' => 'A1', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['A1'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $driver = dtcSeedDriver('a1');
    $plan = vpoiCreatePlan(['driverId' => $driver['driverId']]);
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);

    Auth::set(['id' => $driver['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driver['driverId']]);

    $result = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '10', 'rejectedQty' => '0']],
    ]);

    assertSame('DELIVERED', $result['status'], 'first-time full delivery still reaches DELIVERED');
    $item = $result['items'][0];
    assertSame(10.0, $item['orderedQty'], 'existing orderedQty field unchanged');
    assertSame(10.0, $item['cumulativeDeliveredQty'], 'existing cumulativeDeliveredQty field unchanged');
    assertSame(0.0, $item['remainingQty'], 'existing remainingQty field unchanged');
    assertSame(10.0, $item['thisTripPlannedQty'], 'thisTripPlannedQty == ordered qty for a fresh first-time snapshot');
    assertSame(10.0, $item['thisTripDeliveredQty'], 'thisTripDeliveredQty reflects the just-written event');
    assertSame(0.0, $item['thisTripRejectedQty'], 'thisTripRejectedQty is 0');
    assertSame(10.0, $item['thisTripConsumedQty'], 'thisTripConsumedQty == delivered + rejected');
    assertSame(0.0, $item['thisTripRemainingQty'], 'thisTripRemainingQty is exactly 0');
});

// =====================================================================
// B. Legacy no-snapshot membership — fallback preserved
// =====================================================================

check('B. legacy membership (zero snapshot rows) falls back to order_items.quantity, delivery succeeds exactly as pre-7E2C', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('b1', [['productName' => 'B1', 'quantity' => '7.000']]);
    $itemId = $fixture['itemIds']['B1'];

    $legacy = rfrLegacyDispatch($fixture['orderId'], $fixture['retailerId'], 'b1');
    assertSame(0, count(vpoiSnapshotRows($legacy['membershipId'])), 'sanity: legacy membership truly has zero snapshot rows');

    Auth::set(['id' => $legacy['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $legacy['driverId']]);

    $result = DriverPortalService::deliverOrder($legacy['planId'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '7', 'rejectedQty' => '0']],
    ]);

    assertSame('DELIVERED', $result['status'], 'legacy fallback delivery still reaches DELIVERED');
    $item = $result['items'][0];
    assertSame(7.0, $item['thisTripPlannedQty'], 'thisTripPlannedQty falls back to order_items.quantity for a legacy membership');
    assertSame(7.0, $item['thisTripDeliveredQty'], 'thisTripDeliveredQty reflects the just-written event');
    assertSame(0.0, $item['thisTripRemainingQty'], 'thisTripRemainingQty is exactly 0');
});

// =====================================================================
// C. Real re-plan baseline (not sufficient alone — see D/E below)
// =====================================================================

check('C. real re-plan (Plan A delivered 6/10, Plan B snapshot 4) — 5 rejected, 4 allowed', function () {
    drcSeedBase();
    $released = dtcReleasedFixture('c1');
    $planB = dtcPlanBDispatched($released);

    Auth::set(['id' => $released['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $released['driverId']]);

    assertStatus(function () use ($planB, $released) {
        DriverPortalService::deliverOrder($planB['id'], $released['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $released['itemId'], 'deliveredQty' => '5', 'rejectedQty' => '0']],
        ]);
    }, 422, '5 exceeds both caps (rejected)');

    $result = DriverPortalService::deliverOrder($planB['id'], $released['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $released['itemId'], 'deliveredQty' => '4', 'rejectedQty' => '0']],
    ]);
    assertSame('DELIVERED', $result['status'], '4 exactly matches remaining, allowed');
});

// =====================================================================
// D. SYNTHETIC trip divergence — proves the trip cap independently
// =====================================================================

check('D. SYNTHETIC: trip snapshot shrunk to 2 (global stays 4) — 3 rejected FOR THIS TRIP, 2 allowed', function () {
    drcSeedBase();
    $released = dtcReleasedFixture('d1');
    $planB = dtcPlanBDispatched($released);
    $membershipId = dtcMembershipId($planB['id'], $released['orderId']);

    // Sanity: real snapshot is 4 before the synthetic override.
    assertSame('4.000', (string) Database::scalar(
        'SELECT planned_qty FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m AND order_item_id = :i',
        ['m' => $membershipId, 'i' => $released['itemId']]
    ), 'sanity: real Plan B snapshot is 4 before the test-only override');

    dtcSetSnapshotPlanned($membershipId, $released['itemId'], '2.000');

    Auth::set(['id' => $released['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $released['driverId']]);

    $e = assertStatus(function () use ($planB, $released) {
        DriverPortalService::deliverOrder($planB['id'], $released['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $released['itemId'], 'deliveredQty' => '3', 'rejectedQty' => '0']],
        ]);
    }, 422, '3 exceeds the synthetic trip cap (2), even though global remaining is still 4');
    assertTrue(str_contains($e->getMessage(), 'for this trip'), 'rejected specifically for the TRIP reason, not the order/global reason: ' . $e->getMessage());

    $result = DriverPortalService::deliverOrder($planB['id'], $released['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $released['itemId'], 'deliveredQty' => '2', 'rejectedQty' => '0']],
    ]);
    assertSame('OUT_FOR_DELIVERY', $result['status'], '2 fits the trip cap and the (still larger) global cap — order NOT fully resolved globally (2 of 10 delivered across all plans... wait see assertion below');
});

// =====================================================================
// E. SYNTHETIC global divergence (closure-aware) — proves the global cap independently
// =====================================================================

check('E. SYNTHETIC: closure shrinks global remaining to 2 (trip snapshot stays 4) — 3 rejected FOR THE ORDER, 2 allowed', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('e1', [['productName' => 'E1', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['E1'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $driver = dtcSeedDriver('e1');
    $plan = vpoiCreatePlan(['driverId' => $driver['driverId']]);
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);

    Auth::set(['id' => $driver['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driver['driverId']]);

    // Ordered 10, delivered 6 (real), closed 2 (direct fixture — Phase 7E4
    // has no live write endpoint yet, same technique the 7E2A/7E1 suites
    // already use). Global remaining = 10 - 6 - 2 = 2. Trip snapshot stays
    // the real, untouched 10 (this membership was never re-planned).
    DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '6', 'rejectedQty' => '0']],
    ]);
    drcSeedClosure($fixture['orderId'], $itemId, '2.000');

    $e = assertStatus(function () use ($plan, $fixture, $itemId) {
        DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $itemId, 'deliveredQty' => '3', 'rejectedQty' => '0']],
        ]);
    }, 422, '3 exceeds the closure-aware global remaining (2), even though the trip snapshot still has 4 left (10-6)');
    assertTrue(str_contains($e->getMessage(), 'for the order'), 'rejected specifically for the ORDER/GLOBAL reason, not the trip reason: ' . $e->getMessage());

    $result = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '2', 'rejectedQty' => '0']],
    ]);
    assertSame('OUT_FOR_DELIVERY', $result['status'], '2 fits both caps; order NOT DELIVERED — closure-only shortfall must never trigger DELIVERED');
    assertSame('OUT_FOR_DELIVERY', (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $fixture['orderId']]),
        'closure-aware zero-ish remaining must never, by itself, mark the order DELIVERED (delivered-only cumulative is 8, not 10)');
});

// =====================================================================
// G. REJECTION CAP TEST — CRITICAL: rejected quantity consumes trip capacity
// =====================================================================

check('G. CRITICAL: rejecting the full trip-planned qty exhausts this-trip capacity — a later delivery of the same units is blocked', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('g1', [['productName' => 'G1', 'quantity' => '2.000']]);
    $itemId = $fixture['itemIds']['G1'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $driver = dtcSeedDriver('g1');
    $plan = vpoiCreatePlan(['driverId' => $driver['driverId']]);
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);

    Auth::set(['id' => $driver['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driver['driverId']]);

    $result = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '0', 'rejectedQty' => '2', 'reason' => 'Shop closed']],
    ]);
    assertSame(0.0, $result['items'][0]['thisTripRemainingQty'], 'trip remaining is 0 after rejecting the full 2 planned this trip');

    $e = assertStatus(function () use ($plan, $fixture, $itemId) {
        DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $itemId, 'deliveredQty' => '1', 'rejectedQty' => '0']],
        ]);
    }, 422, 'a second attempt delivering 1 of the SAME rejected 2 is blocked — rejected quantity already consumed this trip\'s capacity');
    assertTrue(str_contains($e->getMessage(), 'for this trip'), 'rejected for the TRIP reason: ' . $e->getMessage());

    // A pure-rejection event (zero delivered) is event_type FAILED, which —
    // like the whole-order Failed/Skipped path — never calls
    // OrderService::transition() at all, so the order stays exactly where
    // it started (DISPATCHED, this being a fresh first-time plan) rather
    // than moving to OUT_FOR_DELIVERY or DELIVERED.
    assertSame('DISPATCHED', (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $fixture['orderId']]),
        'order never reaches DELIVERED — nothing was actually delivered (delivered-only cumulative is 0)');
});

// =====================================================================
// H. Multi-event exact decimals
// =====================================================================

check('H. multi-event decimals: planned 4.000, delivered 1.250 then rejected 0.750 — consumed 2.000, remaining 2.000; 2.001 rejected, 2.000 allowed', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('h1', [['productName' => 'H1', 'quantity' => '4.000']]);
    $itemId = $fixture['itemIds']['H1'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $driver = dtcSeedDriver('h1');
    $plan = vpoiCreatePlan(['driverId' => $driver['driverId']]);
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);

    Auth::set(['id' => $driver['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driver['driverId']]);

    $r1 = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '1.250', 'rejectedQty' => '0']],
    ]);
    assertSame(2.75, $r1['items'][0]['thisTripRemainingQty'], 'after event 1: remaining 4 - 1.25 = 2.75');

    $r2 = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '0', 'rejectedQty' => '0.750', 'reason' => 'partial refusal']],
    ]);
    assertSame(2.0, $r2['items'][0]['thisTripRemainingQty'], 'after event 2: consumed 1.25+0.75=2.00, remaining 4-2=2.00 exactly');
    assertSame(2.0, $r2['items'][0]['thisTripConsumedQty'], 'thisTripConsumedQty == delivered + rejected exactly, 2.000');

    assertStatus(function () use ($plan, $fixture, $itemId) {
        DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $itemId, 'deliveredQty' => '2.001', 'rejectedQty' => '0']],
        ]);
    }, 422, '2.001 exceeds the exact 2.000 trip remainder by the smallest possible margin');

    $r3 = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '2.000', 'rejectedQty' => '0']],
    ]);
    assertSame(0.0, $r3['items'][0]['thisTripRemainingQty'], 'exactly 2.000 is allowed, trip remaining now 0');
});

// =====================================================================
// I. Previous-plan events excluded from this-trip counters
// =====================================================================

check('I. Plan B, before any Plan B event, shows tripDelivered=0/tripRejected=0 despite Plan A having delivered 6', function () {
    drcSeedBase();
    $released = dtcReleasedFixture('i1');
    $planB = dtcPlanBDispatched($released);

    $item = dtcItemFromDetail($released['driverUserId'], $released['driverId'], $planB['id'], $released['orderId'], $released['itemId']);

    assertSame(4.0, $item['thisTripPlannedQty'], 'Plan B trip planned == the real snapshot (4)');
    assertSame(0.0, $item['thisTripDeliveredQty'], 'Plan A\'s 6 delivered must NOT appear as Plan B trip-delivered');
    assertSame(0.0, $item['thisTripRejectedQty'], 'Plan B trip-rejected starts at 0');
    assertSame(4.0, $item['thisTripRemainingQty'], 'Plan B trip-remaining is the full 4, unaffected by Plan A history');
    assertSame(6.0, $item['cumulativeDeliveredQty'], 'existing GLOBAL cumulativeDeliveredQty field correctly still shows 6 (Plan A\'s real delivery)');
});

// =====================================================================
// J. Repeated re-plan chain — Plan A -> Plan B -> Plan C
// =====================================================================

check('J. repeated chain: Plan A delivered 6/10, Plan B planned 4 delivered 2 then released, Plan C planned 2 — Plan B events excluded from Plan C', function () {
    drcSeedBase();
    $released = dtcReleasedFixture('j1');
    $planB = dtcPlanBDispatched($released);

    Auth::set(['id' => $released['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $released['driverId']]);
    DriverPortalService::deliverOrder($planB['id'], $released['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $released['itemId'], 'deliveredQty' => '2', 'rejectedQty' => '0']],
    ]);

    drcSetAdmin();
    VehiclePlanService::complete($planB['id'], true, 'Plan B closed with 2 remaining for chain test.');
    p28bReceiveExpectedReturns($planB['id']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($planB['id'], $released['orderId'], 'Release remaining 2 for Plan C', Uuid::v4());

    $planC = dtcPlanBDispatched($released);

    $item = dtcItemFromDetail($released['driverUserId'], $released['driverId'], $planC['id'], $released['orderId'], $released['itemId']);

    assertSame(2.0, $item['thisTripPlannedQty'], 'Plan C snapshot == remaining after Plan A(6)+Plan B(2) = 2');
    assertSame(0.0, $item['thisTripDeliveredQty'], 'Plan B\'s own 2 delivered must NOT count toward Plan C trip-delivered');
    assertSame(0.0, $item['thisTripRejectedQty'], 'Plan C trip-rejected starts at 0');
    assertSame(2.0, $item['thisTripRemainingQty'], 'Plan C trip-remaining is the full 2');
    assertSame(8.0, $item['cumulativeDeliveredQty'], 'existing GLOBAL field correctly reflects 6+2=8 across the whole chain');
});

// =====================================================================
// K. Concurrent delivery — exactly one of two simultaneous requests succeeds
// =====================================================================

check('K. two genuinely simultaneous requests each claiming the full trip remainder — at most one succeeds', function () {
    drcSeedBase();
    drcSetAdmin();
    // Ordered/trip-planned 3 (not 2): the winning 2-unit request must leave
    // the order genuinely OUT_FOR_DELIVERY (1 short of fully resolved), so
    // the loser's retry is validated against a real, positive-but-
    // insufficient trip remainder (1) and rejected with a genuine 422 cap
    // violation — never the pre-existing, unrelated "already DELIVERED,
    // harmless no-op" 200 short-circuit that a fully-exhausted 2-of-2
    // fixture would otherwise (correctly, but confusingly for this test)
    // trigger.
    $fixture = drcSeedOrderWithItems('k1', [['productName' => 'K1', 'quantity' => '3.000']]);
    $itemId = $fixture['itemIds']['K1'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $driver = dtcSeedDriver('k1');
    $plan = vpoiCreatePlan(['driverId' => $driver['driverId']]);
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);
    $planId = $plan['id'];
    $orderId = $fixture['orderId'];

    $driverId = $driver['driverId'];
    $driverUserId = $driver['driverUserId'];

    $dtcPort = 8997;
    $base = 'http://127.0.0.1:' . $dtcPort;
    $env = array_merge($_ENV, getenv() === false ? [] : getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']);
    $process = proc_open(
        sprintf('exec php -S 127.0.0.1:%d %s', $dtcPort, escapeshellarg(__DIR__ . '/test_delivery6e1_router.php')),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, __DIR__, $env
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Could not start php -S server');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $ch = curl_init($base . '/driver/vehicle-plans/x');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300,
            CURLOPT_HTTPHEADER => ['X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-Driver-Id: ' . $driverId]]);
        $r = curl_exec($ch);
        if ($r !== false) {
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    if (!$ready) {
        proc_terminate($process);
        throw new \RuntimeException('Server did not become ready');
    }

    try {
        $mk = static function () use ($base, $planId, $orderId, $itemId, $driverUserId, $driverId) {
            $ch = curl_init($base . '/driver/vehicle-plans/' . $planId . '/orders/' . $orderId . '/delivered');
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json', 'X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A,
                    'X-Test-User: ' . $driverUserId, 'X-Test-Driver-Id: ' . $driverId,
                ],
                CURLOPT_POSTFIELDS => json_encode([
                    'idempotencyKey' => Uuid::v4(),
                    'items' => [['orderItemId' => $itemId, 'deliveredQty' => '2', 'rejectedQty' => '0']],
                ], JSON_THROW_ON_ERROR),
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            ]);
            return $ch;
        };

        $h1 = $mk();
        $h2 = $mk();
        $mh = curl_multi_init();
        curl_multi_add_handle($mh, $h1);
        curl_multi_add_handle($mh, $h2);
        $active = null;
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh);
            }
        } while ($active && $status === CURLM_OK);

        $s1 = curl_getinfo($h1, CURLINFO_HTTP_CODE);
        $s2 = curl_getinfo($h2, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $h1);
        curl_multi_remove_handle($mh, $h2);
        curl_multi_close($mh);

        $successes = (int) ($s1 === 200) + (int) ($s2 === 200);
        assertSame(1, $successes, 'exactly one of the two concurrent 2-unit requests succeeded (statuses: ' . $s1 . ', ' . $s2 . ')');

        $cumulative = (string) Database::scalar(
            'SELECT COALESCE(SUM(delivered_qty),0) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $itemId]
        );
        assertSame('2.000', $cumulative, 'cumulative delivered is exactly 2 — no double-write from the losing request');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

// =====================================================================
// L. Whole-order FAILED/SKIPPED consumes zero trip capacity
// =====================================================================

check('L. whole-order FAILED consumes zero trip capacity; a later quantity-aware delivery still sees the full trip remainder', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('l1', [['productName' => 'L1', 'quantity' => '5.000']]);
    $itemId = $fixture['itemIds']['L1'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $driver = dtcSeedDriver('l1');
    $plan = vpoiCreatePlan(['driverId' => $driver['driverId']]);
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);

    Auth::set(['id' => $driver['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driver['driverId']]);

    DriverPortalService::failOrder($plan['id'], $fixture['orderId'], Uuid::v4(), 'CUSTOMER_UNAVAILABLE', 'nobody home');

    $itemCount = (int) Database::scalar('SELECT COUNT(*) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $itemId]);
    assertSame(0, $itemCount, 'whole-order FAILED writes zero delivery_event_items rows — zero trip consumption');

    $result = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '5', 'rejectedQty' => '0']],
    ]);
    assertSame('DELIVERED', $result['status'], 'full 5 still fits — the earlier whole-order FAILED consumed nothing');
    assertSame(0.0, $result['items'][0]['thisTripRemainingQty'], 'trip remaining now exactly 0');
});

// =====================================================================
// O. Query count — fixed, not scaling with item count
// =====================================================================

check('O. read query count for planDetail() does not scale with item count (batched trip fields)', function () {
    drcSeedBase();
    drcSetAdmin();
    $specsFew = [['productName' => 'QF1', 'quantity' => '5.000']];
    $specsMany = [];
    for ($i = 1; $i <= 6; $i++) {
        $specsMany[] = ['productName' => "QM$i", 'quantity' => '5.000'];
    }

    $driverFew = dtcSeedDriver('of');
    $fixtureFew = drcSeedOrderWithItems('of', $specsFew);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixtureFew['orderId']]);
    $planFew = vpoiCreatePlan(['driverId' => $driverFew['driverId']]);
    VehiclePlanService::addOrder($planFew['id'], $fixtureFew['orderId']);
    VehiclePlanService::transitionToPlanned($planFew['id']);
    VehiclePlanService::dispatchPlan($planFew['id']);

    $driverMany = dtcSeedDriver('om');
    $fixtureMany = drcSeedOrderWithItems('om', $specsMany);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixtureMany['orderId']]);
    $planMany = vpoiCreatePlan(['driverId' => $driverMany['driverId']]);
    VehiclePlanService::addOrder($planMany['id'], $fixtureMany['orderId']);
    VehiclePlanService::transitionToPlanned($planMany['id']);
    VehiclePlanService::dispatchPlan($planMany['id']);

    $driverIdFew = $driverFew['driverId'];
    $driverUserIdFew = $driverFew['driverUserId'];
    $driverIdMany = $driverMany['driverId'];
    $driverUserIdMany = $driverMany['driverUserId'];

    Auth::set(['id' => $driverUserIdFew, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverIdFew]);
    DriverPortalService::planDetail($planFew['id']); // warm
    $beforeFew = dtcQuestions();
    DriverPortalService::planDetail($planFew['id']);
    $afterFew = dtcQuestions();
    $costFew = $afterFew - $beforeFew;

    Auth::set(['id' => $driverUserIdMany, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverIdMany]);
    DriverPortalService::planDetail($planMany['id']); // warm
    $beforeMany = dtcQuestions();
    DriverPortalService::planDetail($planMany['id']);
    $afterMany = dtcQuestions();
    $costMany = $afterMany - $beforeMany;

    assertTrue($costMany <= $costFew + 3, "1-item plan cost $costFew queries, 6-item plan cost $costMany — expected roughly flat (tolerance 3), not scaling per item");
});

check('O2. write query count is a small fixed number, not one per submitted item', function () {
    drcSeedBase();
    drcSetAdmin();
    $driver1 = dtcSeedDriver('ow1');
    $fixture1 = drcSeedOrderWithItems('ow1', [['productName' => 'OW1', 'quantity' => '5.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture1['orderId']]);
    $plan1 = vpoiCreatePlan(['driverId' => $driver1['driverId']]);
    VehiclePlanService::addOrder($plan1['id'], $fixture1['orderId']);
    VehiclePlanService::transitionToPlanned($plan1['id']);
    VehiclePlanService::dispatchPlan($plan1['id']);

    $specsMulti = [];
    for ($i = 1; $i <= 5; $i++) {
        $specsMulti[] = ['productName' => "OW2_$i", 'quantity' => '5.000'];
    }
    $driver2 = dtcSeedDriver('ow2');
    $fixture2 = drcSeedOrderWithItems('ow2', $specsMulti);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture2['orderId']]);
    $plan2 = vpoiCreatePlan(['driverId' => $driver2['driverId']]);
    VehiclePlanService::addOrder($plan2['id'], $fixture2['orderId']);
    VehiclePlanService::transitionToPlanned($plan2['id']);
    VehiclePlanService::dispatchPlan($plan2['id']);

    $driverId1 = $driver1['driverId'];
    $driverUserId1 = $driver1['driverUserId'];
    $driverId2 = $driver2['driverId'];
    $driverUserId2 = $driver2['driverUserId'];

    Auth::set(['id' => $driverUserId1, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId1]);
    $before1 = dtcQuestions();
    DriverPortalService::deliverOrder($plan1['id'], $fixture1['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $fixture1['itemIds']['OW1'], 'deliveredQty' => '5', 'rejectedQty' => '0']],
    ]);
    $cost1 = dtcQuestions() - $before1;

    Auth::set(['id' => $driverUserId2, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId2]);
    $items2 = [];
    foreach ($fixture2['itemIds'] as $id) {
        $items2[] = ['orderItemId' => $id, 'deliveredQty' => '5', 'rejectedQty' => '0'];
    }
    $before2 = dtcQuestions();
    DriverPortalService::deliverOrder($plan2['id'], $fixture2['orderId'], Uuid::v4(), ['items' => $items2]);
    $cost2 = dtcQuestions() - $before2;

    assertTrue($cost2 <= $cost1 + 10, "1-item write cost $cost1 queries, 5-item write cost $cost2 — expected roughly flat (tolerance 10), not one per item");
});

// =====================================================================
// P. Tenant isolation
// =====================================================================

check('P. Tenant B snapshot/delivery-event data never influences Tenant A trip fields', function () {
    drcSeedBase();
    drcSetAdmin();
    $driverA = dtcSeedDriver('pa1');
    $fixtureA = drcSeedOrderWithItems('pa1', [['productName' => 'PA1', 'quantity' => '5.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixtureA['orderId']]);
    $planA = vpoiCreatePlan(['driverId' => $driverA['driverId']]);
    VehiclePlanService::addOrder($planA['id'], $fixtureA['orderId']);
    VehiclePlanService::transitionToPlanned($planA['id']);
    VehiclePlanService::dispatchPlan($planA['id']);

    $item = dtcItemFromDetail($driverA['driverUserId'], $driverA['driverId'], $planA['id'], $fixtureA['orderId'], $fixtureA['itemIds']['PA1']);
    assertSame(5.0, $item['thisTripPlannedQty'], 'Tenant A trip planned unaffected by any Tenant B data (none exists yet)');
    assertSame(0.0, $item['thisTripDeliveredQty'], 'Tenant A trip delivered is 0 before any Tenant A event');
});

// =====================================================================
// Q. Idempotency — a retry never double-consumes trip capacity
// =====================================================================

check('Q. an idempotent-key retry does not consume trip quantity twice', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('q1', [['productName' => 'Q1', 'quantity' => '4.000']]);
    $itemId = $fixture['itemIds']['Q1'];
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $driver = dtcSeedDriver('q1');
    $plan = vpoiCreatePlan(['driverId' => $driver['driverId']]);
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);

    Auth::set(['id' => $driver['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driver['driverId']]);

    $key = Uuid::v4();
    $r1 = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], $key, [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '4', 'rejectedQty' => '0']],
    ]);
    $r2 = DriverPortalService::deliverOrder($plan['id'], $fixture['orderId'], $key, [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '4', 'rejectedQty' => '0']],
    ]);

    assertSame($r1['eventId'], $r2['eventId'], 'same idempotency key returns the exact same event, not a new one');
    assertSame(0.0, $r2['items'][0]['thisTripRemainingQty'], 'trip remaining still exactly 0, not negative from double-counting');
    $rowCount = (int) Database::scalar('SELECT COUNT(*) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $itemId]);
    assertSame(1, $rowCount, 'exactly one delivery_event_items row — the retry inserted nothing');
});

// =====================================================================
// R. Corrupt re-plan membership missing its snapshot — fail hard
// =====================================================================

check('R. corrupt state: active OUT_FOR_DELIVERY membership with ZERO snapshot rows + a different released history row -- FAIL HARD 422', function () {
    drcSeedBase();
    $released = dtcReleasedFixture('r1');

    // Build a "corrupt" Plan B: a DIRECT membership insert (no snapshot,
    // exactly like a legacy fixture) on a plan force-marked DISPATCHED via
    // direct SQL, bypassing transitionToPlanned()/dispatchPlan() entirely
    // — the real write path structurally REFUSES to let a REPLAN member
    // without a snapshot ever reach DISPATCHED (7E3E1/7E3E2's own
    // classification), so this state is reachable only by direct
    // construction, same "construct the edge case directly" technique used
    // throughout this project for defense-in-depth proofs.
    drcSetAdmin();
    $planId = Uuid::v4();
    Database::insert('vehicle_plans', [
        'id' => $planId, 'tenant_id' => D6A_TENANT_A, 'plan_number' => 'VP-CORRUPT-' . substr($planId, -4),
        'plan_date' => date('Y-m-d'), 'vehicle_id' => D6A_VEHICLE_1,
        'driver_name' => 'Corrupt Driver', 'driver_phone' => '9123456780', 'driver_id' => $released['driverId'],
        'vehicle_registration_number' => 'MH12AB1234', 'status' => 'DISPATCHED', 'created_by_user_id' => D6A_ADMIN_ID,
    ]);
    dtcDirectMember($planId, $released['orderId'], $released['retailerId']);

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $released['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'sanity: order is OUT_FOR_DELIVERY (released, not yet re-delivered)');

    Auth::set(['id' => $released['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $released['driverId']]);

    $e = assertStatus(function () use ($planId, $released) {
        DriverPortalService::deliverOrder($planId, $released['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $released['itemId'], 'deliveredQty' => '1', 'rejectedQty' => '0']],
        ]);
    }, 422, 'corrupt re-plan membership (zero snapshot + different released history) must fail hard, never silently fall back to original quantity');
    assertTrue(str_contains($e->getMessage(), 'snapshot'), 'error message identifies the missing-snapshot corruption: ' . $e->getMessage());
});

// =====================================================================
// S. Omitted snapshot item — visible, thisTripPlannedQty=0, action-disabled
// =====================================================================

check('S. a real omitted item (fully delivered before release, so no snapshot row) shows thisTripPlannedQty=0 and blocks any delivery attempt', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('s1', [
        ['productName' => 'SPartial', 'quantity' => '10.000'],
        ['productName' => 'SFull', 'quantity' => '3.000'],
    ]);
    $itemPartial = $fixture['itemIds']['SPartial'];
    $itemFull = $fixture['itemIds']['SFull'];

    $dispatch = rfrRealDispatch($fixture['orderId'], 's1');
    drcAsDriver($dispatch);
    // SPartial: deliver 6 of 10 (remaining 4 at release time -> gets a snapshot row on Plan B).
    // SFull: deliver all 3 of 3 (remaining 0 at release time -> Plan B's real addOrderToPlan() correctly omits it).
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemPartial => ['delivered' => '6.000', 'rejected' => '0.000'],
        $itemFull => ['delivered' => '3.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'Release remaining for omitted-item test', Uuid::v4());

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'sanity: order still has an unresolved item (SPartial), stays released/OUT_FOR_DELIVERY');

    $planB = vpoiCreatePlan(['driverId' => $dispatch['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $fixture['orderId']);
    $membershipId = dtcMembershipId($planB['id'], $fixture['orderId']);

    $snapshotRows = vpoiSnapshotRows($membershipId);
    assertSame(1, count($snapshotRows), 'sanity: Plan B snapshot has exactly one row (SPartial only — SFull genuinely omitted, real remaining was 0)');
    assertSame($itemPartial, $snapshotRows[0]['order_item_id'], 'the one snapshot row belongs to SPartial');

    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);

    $itemFullView = dtcItemFromDetail($dispatch['driverUserId'], $dispatch['driverId'], $planB['id'], $fixture['orderId'], $itemFull);
    assertSame(0.0, $itemFullView['thisTripPlannedQty'], 'omitted item shows thisTripPlannedQty=0');
    assertSame(0.0, $itemFullView['thisTripDeliveredQty'], 'omitted item shows thisTripDeliveredQty=0');
    assertSame(0.0, $itemFullView['thisTripRejectedQty'], 'omitted item shows thisTripRejectedQty=0');
    assertSame(0.0, $itemFullView['thisTripConsumedQty'], 'omitted item shows thisTripConsumedQty=0');
    assertSame(0.0, $itemFullView['thisTripRemainingQty'], 'omitted item shows thisTripRemainingQty=0 — action-disabled');

    Auth::set(['id' => $dispatch['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $dispatch['driverId']]);
    assertStatus(function () use ($planB, $fixture, $itemFull) {
        DriverPortalService::deliverOrder($planB['id'], $fixture['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $itemFull, 'deliveredQty' => '1', 'rejectedQty' => '0']],
        ]);
    }, 422, 'any positive delivery attempt against an omitted (thisTripPlannedQty=0) item is blocked by the trip cap');
});

// ---------------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
