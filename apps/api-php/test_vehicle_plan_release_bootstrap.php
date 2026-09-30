<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Vehicle Planning Phase 7E3B (Release Remaining
 * for Re-planning backend) test harness. Reuses
 * test_vehicle_plan_order_items_bootstrap.php wholesale — same isolated
 * throwaway local MySQL database (sadms_delivery6a_test, already carrying
 * the 7E3A release-state migration), same real
 * OrderService/VehiclePlanService/DriverPortalService/
 * RemainingQuantityService code, same drcSeedOrderWithItems()/drcDispatch()/
 * drcAsDriver()/drcDeliverAttempt() helpers.
 *
 * Adds fixture helpers for exactly the two COMPLETED-plan shapes 7E3B's own
 * test matrix needs: a normal membership (created via the real
 * addOrder()/addOrderToPlan() path, so it DOES carry a 7E2C snapshot) and a
 * "legacy" membership (inserted directly, bypassing addOrderToPlan()
 * entirely, so it carries NO snapshot rows — exactly what every real
 * pre-7E2C production membership looks like).
 */

require __DIR__ . '/test_vehicle_plan_order_items_bootstrap.php';

use App\Core\Database;
use App\Domain\VehiclePlanService;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * Real dispatch, via the actual, unmodified VehiclePlanService write path
 * (create -> addOrder -> transitionToPlanned -> dispatchPlan) — the
 * resulting membership DOES get a 7E2C snapshot, since addOrderToPlan()
 * itself creates it.
 *
 * @return array{planId:string,driverId:string,driverUserId:string}
 */
function rfrRealDispatch(string $orderId, string $suffix): array
{
    drcSetAdmin();

    $driverUserId = 'rfr00000-0000-0000-0000-0000000d' . $suffix;
    $driverId = 'rfr10000-0000-0000-0000-0000000d' . $suffix;
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $orderId]);

    $planId = 'rfr20000-0000-0000-0000-0000000p' . $suffix;
    d6aBuildAssignedPlan($planId, $driverId, [$orderId], 'DISPATCHED');

    return ['planId' => $planId, 'driverId' => $driverId, 'driverUserId' => $driverUserId];
}

/**
 * "Legacy" dispatch — same real DRAFT->PLANNED->DISPATCHED plan lifecycle,
 * but the membership row is inserted DIRECTLY (bypassing addOrder()/
 * addOrderToPlan() entirely), so it carries ZERO vehicle_plan_order_items
 * snapshot rows, exactly like every membership created before Phase 7E2C
 * shipped.
 *
 * @return array{planId:string,membershipId:string,driverId:string,driverUserId:string}
 */
function rfrLegacyDispatch(string $orderId, string $retailerId, string $suffix): array
{
    drcSetAdmin();

    $driverUserId = 'rfr30000-0000-0000-0000-0000000d' . $suffix;
    $driverId = 'rfr40000-0000-0000-0000-0000000d' . $suffix;
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $orderId]);

    $planId = 'rfr50000-0000-0000-0000-0000000p' . $suffix;
    Database::insert('vehicle_plans', [
        'id' => $planId, 'tenant_id' => D6A_TENANT_A, 'plan_number' => 'VP-LEG-' . substr($planId, -4),
        'plan_date' => date('Y-m-d'), 'vehicle_id' => D6A_VEHICLE_1,
        'driver_name' => 'Legacy Driver', 'driver_phone' => '9123456780', 'driver_id' => $driverId,
        'vehicle_registration_number' => 'MH12AB1234', 'status' => 'DRAFT', 'created_by_user_id' => D6A_ADMIN_ID,
    ]);

    // A real vehicle_plan_stops row too -- addOrderToPlan()'s own
    // resolveStopForOrder() always creates one; the Driver delivery write
    // path requires vehicle_plan_stop_id to be set (findPlanStop()), so a
    // "legacy" fixture that skips addOrderToPlan() must still provide this
    // part by hand. Only the ITEM SNAPSHOT is what this fixture
    // deliberately omits.
    $stopId = Uuid::v4();
    Database::insert('vehicle_plan_stops', [
        'id' => $stopId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'retailer_id' => $retailerId, 'stop_key' => Uuid::v4(), 'sequence_no' => 1,
        'retailer_name' => 'Legacy Retailer', 'retailer_code' => 'LEG1',
    ]);

    $membershipId = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $membershipId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'order_id' => $orderId, 'sequence_no' => 1, 'retailer_id' => $retailerId,
        'retailer_name' => 'Legacy Retailer', 'retailer_code' => 'LEG1', 'vehicle_plan_stop_id' => $stopId,
        'removed_at' => null, 'active_order_id' => $orderId,
    ]);

    VehiclePlanService::transitionToPlanned($planId);
    VehiclePlanService::dispatchPlan($planId);

    return ['planId' => $planId, 'membershipId' => $membershipId, 'driverId' => $driverId, 'driverUserId' => $driverUserId];
}

/** Completes a DISPATCHED plan for real, acknowledging any unresolved orders (the normal shape a partially-delivered order's plan reaches). */
function rfrCompletePlan(string $planId): array
{
    drcSetAdmin();

    return VehiclePlanService::complete($planId, true, 'Trip closed with unresolved remainder for test purposes.');
}

/** Direct row read, for assertions — never via the (not-yet-existing-in-app) releaseForReplan() response alone. */
function rfrMembershipRow(string $planId, string $orderId): ?array
{
    return Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}
