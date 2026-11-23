<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Vehicle Planning Phase 7E2C (vehicle_plan_order_items
 * snapshot) test harness. Reuses test_remaining_quantity_bootstrap.php
 * wholesale — same isolated throwaway local MySQL database
 * (sadms_delivery6a_test), same tenant/user/vehicle/product/retailer/order/
 * plan fixtures, same real OrderService/VehiclePlanService/
 * DriverPortalService/RemainingQuantityService code, same
 * drcSeedOrderWithItems()/drcDispatch()/drcAsDriver()/drcDeliverAttempt()/
 * drcSeedClosure() helpers. VehiclePlanService is already required
 * transitively (via test_delivery6a_bootstrap.php), and now also pulls in
 * DeliveryItemProgressService/RemainingQuantityService (added to that
 * bootstrap this same phase) — addOrderToPlan()'s own new item-snapshot
 * write depends on both.
 */

require __DIR__ . '/test_remaining_quantity_bootstrap.php';

use App\Core\Database;

/** @param array<string,mixed> $overrides */
function vpoiCreatePlan(array $overrides = []): array
{
    // P35 — only Packed orders can be newly planned; a fixture still Approved is packed first, as the godown would.
    foreach ($overrides['orderIds'] ?? [] as $orderId) {
        Database::update('orders', ['status' => 'PACKED'], "id = :id AND status = 'APPROVED'", ['id' => $orderId]);
    }

    return \App\Domain\VehiclePlanService::create(array_merge([
        'planDate' => '2026-09-14',
        'vehicleId' => D6A_VEHICLE_1,
        'driverId' => null,
        'driverName' => null,
        'driverPhone' => null,
        'primaryRouteId' => null,
        'primaryAreaId' => null,
        'notes' => null,
        'orderIds' => [],
    ], $overrides));
}

/** @return list<array<string,mixed>> */
function vpoiSnapshotRows(string $vehiclePlanOrderId): array
{
    return Database::select(
        'SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m ORDER BY created_at ASC, id ASC',
        ['m' => $vehiclePlanOrderId]
    );
}

function vpoiMembershipRow(string $planId, string $orderId): ?array
{
    return Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}
