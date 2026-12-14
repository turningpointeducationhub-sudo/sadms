<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Money;
use App\Support\Uuid;

// Vehicle Planning Phase 7E3C2 — VehiclePlanSnapshotReadService lives in
// this same App\Domain namespace, so it is referenced below by its bare
// class name; no `use` import is needed.

/**
 * Driver Portal read model — Vehicle Planning Phase 5D.
 *
 * Entirely separate from VehiclePlanService (the Admin service) rather than
 * reusing VehiclePlanService::detail() — that method's response carries
 * fields a Driver has no business seeing today (capacity/utilization,
 * productLoadingSummary, the full per-order route/area breakdown) and, more
 * importantly, is not access-scoped to a driver at all. This class is a
 * narrow, explicit, read-only projection built from scratch: every field
 * returned is named deliberately, nothing is passed through wholesale.
 *
 * No POST/PATCH/DELETE anywhere in this file — Phase 5D is read-only for
 * the Driver by design (no delivery statuses, no POD, no dispatch trigger).
 *
 * Every method starts by resolving and re-validating the calling driver via
 * assertActiveDriver() — never a client-supplied id, never a name/phone
 * string. See that method's own doc comment for why this re-validates
 * against the drivers table directly rather than trusting the JWT alone.
 */
final class DriverPortalService
{
    /**
     * V1 relevant statuses — a driver's "active" work. CANCELLED is
     * deliberately excluded (not a delivery to prepare for or complete);
     * COMPLETED does not exist as a real status transition anywhere in this
     * codebase yet (Phase 4 stops at DISPATCHED), so it is not queried for
     * here either — there is nothing to show.
     */
    private const RELEVANT_STATUSES = ['PLANNED', 'DISPATCHED'];

    /**
     * Bounded, not literally unbounded history — see listAssignedPlans()'s
     * own doc comment for why no date filter narrows this further.
     */
    private const LIST_LIMIT = 50;

    /**
     * Vehicle Planning Phase 6B — Driver delivery actions.
     *
     * Bounded whole-attempt retry count for a genuine transient InnoDB
     * deadlock/lock-wait — the exact same constant value and reasoning as
     * VehiclePlanService::DISPATCH_MAX_ATTEMPTS. Duplicated rather than
     * shared: VehiclePlanService is a protected file this phase, and
     * extracting isTransientDeadlock() to a shared location was evaluated
     * and explicitly deferred during the Phase 6A audit (see that
     * method's own doc comment below) rather than touching it now.
     */
    private const DELIVERY_MAX_ATTEMPTS = 3;

    /**
     * The small, fixed reason set for Failed/Skipped — matches
     * delivery_events.failure_reason (VARCHAR(50), no DB-level enum, so
     * this list is the actual enforcement). Required for Failed, optional
     * for Skipped (a driver may simply run out of time/route order rather
     * than having "a reason" in this sense).
     */
    public const FAILURE_REASONS = [
        'SHOP_CLOSED', 'CUSTOMER_UNAVAILABLE', 'CUSTOMER_REFUSED',
        'ADDRESS_NOT_FOUND', 'GOODS_DAMAGED', 'RESCHEDULE_REQUESTED', 'OTHER',
    ];

    /**
     * Resolves and re-validates the authenticated Driver, never trusting
     * the JWT/session state alone.
     *
     * Auth::driverId() already comes from a server-derived value (the
     * per-request users→drivers join in the front controller / login /
     * refresh flows, not any client-supplied field), so this is not
     * re-deriving identity — it is re-checking that identity is still
     * valid RIGHT NOW: a driver deactivated or soft-deleted after this
     * access token was issued must not keep working with it for the
     * token's remaining lifetime. Mirrors the exact
     * VehiclePlanService::findActiveDriver() pattern used on the Admin
     * side for the same reason.
     *
     * @return array{id:string,tenant_id:string,is_active:int|string}
     */
    private static function assertActiveDriver(): array
    {
        $driverId = Auth::driverId();
        if ($driverId === null) {
            // No linked drivers row at all — a DRIVER-role user account
            // that was never actually turned into a driver profile, or one
            // whose profile was deleted out from under a live session.
            throw HttpException::forbidden('No driver profile is linked to this account.');
        }

        $driver = Database::selectOne(
            'SELECT * FROM drivers WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
            ['id' => $driverId, 't' => Auth::tenantId()]
        );

        if ($driver === null || (int) $driver['is_active'] !== 1) {
            throw HttpException::forbidden('Your driver profile is not active. Please contact your administrator.');
        }

        return $driver;
    }

    /**
     * Vehicle Planning Phase 6D2 — how far back a COMPLETED plan still
     * shows up in a Driver's own list, so a just-closed trip doesn't
     * simply vanish from their dashboard the instant an Admin completes
     * it. Matches this codebase's existing "last N days" convention
     * (DashboardController's own revenue-trend window), and the 7-day
     * default this phase's own brief recommended. Keyed on completed_at,
     * never created_at/plan_date — a plan planned/dispatched weeks ago but
     * only completed yesterday should still show as recent history.
     */
    private const RECENT_COMPLETED_DAYS = 7;

    /**
     * GET /driver/vehicle-plans — this driver's assigned trips.
     *
     * No date filter on PLANNED/DISPATCHED: an undispatched-but-still-
     * relevant plan from yesterday (or a DISPATCHED one still being
     * worked) must never silently disappear just because "today" has
     * since turned over. Bounded instead by LIST_LIMIT + the status filter
     * itself, which is what actually keeps this list small in practice —
     * an active plan leaves the list only by being cancelled, replanned,
     * or (Phase 6D2) completed and then aging past RECENT_COMPLETED_DAYS.
     *
     * COMPLETED plans are additionally included, but ONLY within that
     * bounded recent window — unlike PLANNED/DISPATCHED, a completed
     * trip's presence here is deliberately history, not active work, so it
     * must not accumulate unbounded. tenant/driver/inactive-driver scoping
     * is identical to every other row this query returns — the OR below
     * only widens which STATUSES qualify, never who they belong to.
     *
     * @return list<array<string,mixed>>
     */
    public static function listAssignedPlans(): array
    {
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        $placeholders = implode(',', array_fill(0, count(self::RELEVANT_STATUSES), '?'));

        $rows = Database::select(
            "SELECT vp.id, vp.plan_number, vp.plan_date, vp.status,
                    vp.vehicle_registration_number, vp.vehicle_type,
                    vp.driver_name, vp.driver_phone,
                    rt.name AS route_name, a.name AS area_name
               FROM vehicle_plans vp
               LEFT JOIN routes rt ON rt.id = vp.primary_route_id
               LEFT JOIN areas a ON a.id = vp.primary_area_id
              WHERE vp.driver_id = ?
                AND vp.tenant_id = ?
                AND vp.deleted_at IS NULL
                AND (
                      vp.status IN ($placeholders)
                   OR (vp.status = 'COMPLETED' AND vp.completed_at >= DATE_SUB(NOW(), INTERVAL ? DAY))
                )
              ORDER BY vp.plan_date DESC, vp.created_at DESC
              LIMIT ?",
            array_merge(
                [$driver['id'], $tenantId],
                self::RELEVANT_STATUSES,
                [self::RECENT_COMPLETED_DAYS, self::LIST_LIMIT]
            )
        );

        $planIds = array_column($rows, 'id');
        $aggregates = self::batchAggregates($planIds);

        return array_map(static function (array $row) use ($aggregates): array {
            $agg = $aggregates[$row['id']] ?? null;

            return [
                'id' => $row['id'],
                'planNumber' => $row['plan_number'],
                'planDate' => $row['plan_date'],
                'status' => $row['status'],
                'vehicleRegistrationNumber' => $row['vehicle_registration_number'],
                'vehicleType' => $row['vehicle_type'],
                'driverName' => $row['driver_name'],
                'driverPhone' => $row['driver_phone'],
                'routeName' => $row['route_name'],
                'areaName' => $row['area_name'],
                'stopCount' => $agg['stop_count'] ?? 0,
                'stopsWithGps' => $agg['stops_with_gps'] ?? 0,
                'stopsMissingGps' => $agg['stops_missing_gps'] ?? 0,
                'orderCount' => $agg['order_count'] ?? 0,
                'totalValue' => $agg['total_value'] ?? 0.0,
            ];
        }, $rows);
    }

    /**
     * GET /driver/vehicle-plans/{id} — one assigned trip's full route.
     *
     * The WHERE clause is the entire access-control boundary: tenant_id
     * AND driver_id are both required to match in the same query that
     * fetches the row, so a nonexistent plan, another driver's plan, and
     * another tenant's plan are all indistinguishable 404s — never a
     * separate "not yours" check after an existence check that would leak
     * which ids are real.
     */
    public static function planDetail(string $planId): array
    {
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        $plan = Database::selectOne(
            'SELECT vp.*, rt.name AS route_name, a.name AS area_name
               FROM vehicle_plans vp
               LEFT JOIN routes rt ON rt.id = vp.primary_route_id
               LEFT JOIN areas a ON a.id = vp.primary_area_id
              WHERE vp.id = :id AND vp.tenant_id = :t AND vp.driver_id = :d AND vp.deleted_at IS NULL',
            ['id' => $planId, 't' => $tenantId, 'd' => $driver['id']]
        );

        if ($plan === null) {
            throw HttpException::notFound('Vehicle plan');
        }

        // Active member orders only — a removed (removed_at IS NOT NULL)
        // row was taken off this plan and must not appear on the driver's
        // route, exactly like the Admin side. (Vehicle Planning Phase
        // 7E3C2 — worded "removed", not "released", to avoid confusion
        // with Phase 7E3B's distinct released_for_replan_at state, which
        // this WHERE clause does NOT filter on and correctly keeps
        // visible.) o.status/o.delivered_at are
        // read here (Vehicle Planning Phase 6A) purely to DISPLAY the
        // order's own current, already-authoritative status — nothing in
        // this file ever writes to orders, and this read introduces no
        // second, competing status of its own.
        $orders = Database::select(
            'SELECT vpo.id AS vehicle_plan_order_id, vpo.order_id, vpo.vehicle_plan_stop_id,
                    o.order_number, o.status, o.delivered_at,
                    o.total_amount, o.total_quantity, o.total_weight_kg, o.total_volume_ltr
               FROM vehicle_plan_orders vpo
               JOIN orders o ON o.id = vpo.order_id
              WHERE vpo.vehicle_plan_id = :p AND vpo.removed_at IS NULL',
            ['p' => $planId]
        );

        $orderIds = array_column($orders, 'order_id');

        // Vehicle Planning Phase 7E3F — membership id per order, threaded
        // from the SAME query above (never a second lookup), so
        // itemsByOrder() can attach this-trip fields in its own batched
        // queries below rather than resolving membership per order.
        $membershipIdByOrderId = [];
        foreach ($orders as $row) {
            $membershipIdByOrderId[$row['order_id']] = $row['vehicle_plan_order_id'];
        }

        $itemsByOrder = self::itemsByOrder($orderIds, $planId, $tenantId, $membershipIdByOrderId);

        // Vehicle Planning Phase 7E3C2 — one shared, plan-scoped totals
        // lookup for the whole request (never per-stop/per-order/per-item),
        // reusing VehiclePlanSnapshotReadService::totalsByOrderForPlan()
        // verbatim (already the exact right shape from Phase 7E3C1 — no
        // service extension needed for this Driver read path). Passed into
        // presentStop() below so a released-for-replan historical plan's
        // stop-level quantity/weight/volume stay correctly frozen to this
        // trip's own snapshot, exactly like the Admin side.
        $tripTotalsByOrder = VehiclePlanSnapshotReadService::totalsByOrderForPlan($planId, $tenantId);

        $ordersByStop = [];
        foreach ($orders as $row) {
            if ($row['vehicle_plan_stop_id'] !== null) {
                $ordersByStop[$row['vehicle_plan_stop_id']][] = $row;
            }
        }

        $events = self::eventsForPlan($planId);

        // Stop snapshots — the Phase 5B route source of truth. Deliberately
        // NOT joined against retailers' CURRENT latitude/longitude; only
        // r.phone is read live here (a driver needs a working number to
        // dial today, not a historical one), while location stays frozen
        // exactly as VehiclePlanService::detail() already treats it.
        $stopRows = Database::select(
            'SELECT vps.id, vps.retailer_id, vps.sequence_no, vps.retailer_name, vps.retailer_code,
                    vps.delivery_address, vps.latitude, vps.longitude, r.phone AS retailer_phone
               FROM vehicle_plan_stops vps
               LEFT JOIN retailers r ON r.id = vps.retailer_id
              WHERE vps.vehicle_plan_id = :p
              ORDER BY vps.sequence_no ASC',
            ['p' => $planId]
        );

        $stops = array_map(
            static fn (array $stop): array => self::presentStop(
                $stop, $ordersByStop[$stop['id']] ?? [], $itemsByOrder, $events, $plan['status'], $tripTotalsByOrder
            ),
            $stopRows
        );

        return [
            'id' => $plan['id'],
            'planNumber' => $plan['plan_number'],
            'planDate' => $plan['plan_date'],
            'status' => $plan['status'],
            'vehicleRegistrationNumber' => $plan['vehicle_registration_number'],
            'vehicleType' => $plan['vehicle_type'],
            'driverName' => $plan['driver_name'],
            'driverPhone' => $plan['driver_phone'],
            'routeName' => $plan['route_name'],
            'areaName' => $plan['area_name'],
            'stopCount' => count($stops),
            'orderCount' => count($orders),
            'stops' => $stops,
            'startingLocation' => self::presentStartingLocation($plan),
        ];
    }

    /**
     * Godown / Dispatch Location — Vehicle Planning Phase 5E. Built ONLY
     * from this plan's own snapshot columns (dispatch_location_name/
     * address/latitude/longitude), never a live join to `godowns` — the
     * exact same historical-snapshot rule Phase 5B's stop coordinates and
     * Phase 5A's driver_name/driver_phone already both rely on. A legacy
     * plan (godown_id NULL, predating this phase, or one where the admin
     * simply never selected a godown) safely returns null here — the
     * Driver Portal frontend renders that as "Not Set", never inventing a
     * location. No godowns-table field beyond name/address/lat/lng is
     * ever read, so there is nothing inventory/stock-shaped to leak even
     * by omission — the table itself carries no such field.
     */
    private static function presentStartingLocation(array $plan): ?array
    {
        if ($plan['godown_id'] === null) {
            return null;
        }

        $latitude = $plan['dispatch_latitude'] !== null ? (float) $plan['dispatch_latitude'] : null;
        $longitude = $plan['dispatch_longitude'] !== null ? (float) $plan['dispatch_longitude'] : null;

        return [
            'name' => $plan['dispatch_location_name'],
            'address' => $plan['dispatch_address'],
            'latitude' => $latitude,
            'longitude' => $longitude,
            'locationAvailable' => $latitude !== null && $longitude !== null,
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $memberOrders
     * @param array<string,list<array<string,mixed>>> $itemsByOrder
     * @param array{arrivedByStop:array<string,string>,latestEventByOrder:array<string,array<string,mixed>>} $events
     * @param array<string,array{totalQuantity:string,totalWeightKg:string,totalVolumeLtr:string}> $tripTotalsByOrder
     *        Vehicle Planning Phase 7E3C2 — precomputed once by planDetail()
     *        via VehiclePlanSnapshotReadService::totalsByOrderForPlan(),
     *        never queried here. `value` stays sourced from
     *        `$o['total_amount']` (the original order amount, never
     *        prorated); `quantity`/`weightKg`/`volumeLtr` now come from this
     *        map instead of `$o['total_quantity']`/`total_weight_kg`/
     *        `total_volume_ltr` — an order with no entry here (should not
     *        occur; every membership row has either a snapshot or a legacy
     *        order_items fallback) defaults to '0', the same nullable-
     *        aggregate convention this class already uses elsewhere.
     */
    private static function presentStop(array $stop, array $memberOrders, array $itemsByOrder, array $events, string $planStatus, array $tripTotalsByOrder = []): array
    {
        $latitude = $stop['latitude'] !== null ? (float) $stop['latitude'] : null;
        $longitude = $stop['longitude'] !== null ? (float) $stop['longitude'] : null;

        $value = '0';
        $quantity = '0';
        $weightKg = '0';
        $volumeLtr = '0';
        foreach ($memberOrders as $o) {
            $value = Money::add($value, (string) $o['total_amount']);
            $orderTotals = $tripTotalsByOrder[$o['order_id']] ?? ['totalQuantity' => '0', 'totalWeightKg' => '0', 'totalVolumeLtr' => '0'];
            $quantity = Money::add($quantity, $orderTotals['totalQuantity']);
            $weightKg = Money::add($weightKg, $orderTotals['totalWeightKg']);
            $volumeLtr = Money::add($volumeLtr, $orderTotals['totalVolumeLtr']);
        }

        return [
            'id' => $stop['id'],
            'sequence' => (int) $stop['sequence_no'],
            'retailer' => ['id' => $stop['retailer_id'], 'name' => $stop['retailer_name'], 'code' => $stop['retailer_code']],
            'deliveryAddress' => $stop['delivery_address'],
            'latitude' => $latitude,
            'longitude' => $longitude,
            'locationAvailable' => $latitude !== null && $longitude !== null,
            'retailerPhone' => $stop['retailer_phone'],
            // Vehicle Planning Phase 6A — null on every plan today (no
            // Phase 6B write endpoint exists yet to ever set it), and null
            // forever on a legacy/historical plan that predates Phase 6A
            // entirely. Never absent — always present as an explicit null,
            // so the frontend never needs to special-case "old" plans.
            'arrivedAt' => $events['arrivedByStop'][$stop['id']] ?? null,
            // Vehicle Planning Phase 6B — DRAFT/PLANNED/CANCELLED plans
            // never allow recording an arrival (only DISPATCHED does), and
            // a stop that already has an ARRIVED event has nothing left
            // to allow either. The server-side write path enforces this
            // independently — this is a display hint only, never trusted
            // as the actual authorization boundary.
            'canRecordArrival' => $planStatus === 'DISPATCHED' && ($events['arrivedByStop'][$stop['id']] ?? null) === null,
            'orders' => array_map(
                static fn (array $o): array => self::presentDeliveryOrder($o, $itemsByOrder, $events, $planStatus),
                $memberOrders
            ),
            'orderCount' => count($memberOrders),
            'value' => Money::toFloat($value),
            'quantity' => Money::toFloat($quantity),
            'weightKg' => Money::toFloat($weightKg),
            'volumeLtr' => Money::toFloat($volumeLtr),
        ];
    }

    /**
     * One order's delivery-relevant view — Vehicle Planning Phase 6A.
     *
     * `status`/`deliveredAt` are read straight off `orders` (the one
     * authoritative source, unchanged); `latestEvent` is supporting
     * evidence from `delivery_events`, never the other way around. A
     * FAILED/SKIPPED order with no status movement since is surfaced as
     * `needsReconciliation` so the driver (and, via the Admin block below,
     * the office) can see it is not simply "done" — nothing here resolves
     * that on its own; only an explicit Admin action (a later phase) does.
     *
     * @param array<string,mixed> $order
     * @param array<string,list<array<string,mixed>>> $itemsByOrder
     * @param array{arrivedByStop:array<string,string>,latestEventByOrder:array<string,array<string,mixed>>} $events
     */
    private static function presentDeliveryOrder(array $order, array $itemsByOrder, array $events, string $planStatus): array
    {
        $latest = $events['latestEventByOrder'][$order['order_id']] ?? null;
        $status = $order['status'];

        return [
            'orderId' => $order['order_id'],
            'orderNumber' => $order['order_number'],
            'items' => $itemsByOrder[$order['order_id']] ?? [],
            'status' => $status,
            // Vehicle Planning Phase 6B — a display hint only; the write
            // endpoints independently re-derive and re-check this exact
            // condition under lock, never trusting what the client last
            // saw here.
            'allowedActions' => self::allowedActionsFor($planStatus, $status),
            'deliveredAt' => $order['delivered_at'],
            'latestEvent' => $latest === null ? null : [
                'type' => $latest['event_type'],
                'occurredAt' => $latest['created_at'],
                'reason' => $latest['failure_reason'],
                'notes' => $latest['notes'],
                // P21 — FULL/PARTIAL/CANCELLED from the Delivered screen; null for older events.
                'outcome' => $latest['delivery_outcome'] ?? null,
                'outcomeReason' => $latest['delivery_outcome_reason'] ?? null,
            ],
            'needsReconciliation' => $latest !== null
                && in_array($latest['event_type'], ['FAILED', 'SKIPPED'], true)
                && in_array($status, ['DISPATCHED', 'OUT_FOR_DELIVERY'], true),
        ];
    }

    /**
     * Vehicle Planning Phase 6B — which of DELIVERED/FAILED/SKIPPED (if
     * any) a driver may currently attempt for one order. Deliberately the
     * SAME condition the write endpoints re-check for themselves under
     * lock (self::attemptDeliverOrder()/attemptRecordExceptionEvent()) —
     * kept here as one named source both sides call, rather than two
     * copies of "DISPATCHED plan + DISPATCHED-or-OUT_FOR_DELIVERY order"
     * that could quietly drift apart.
     *
     * @return list<'DELIVERED'|'FAILED'|'SKIPPED'>
     */
    private static function allowedActionsFor(string $planStatus, string $orderStatus): array
    {
        if ($planStatus !== 'DISPATCHED' || !in_array($orderStatus, ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
            return [];
        }

        return ['DELIVERED', 'FAILED', 'SKIPPED'];
    }

    /**
     * One extra query for the whole plan, not one per stop/order — same
     * "batch by id" shape as batchAggregates() below. Every existing
     * DISPATCHED/historical plan simply has zero rows here until Phase 6B
     * ships a write endpoint; both maps below come back empty, and every
     * caller already treats "no entry" as "nothing recorded yet", never
     * an error.
     *
     * @return array{arrivedByStop:array<string,string>,latestEventByOrder:array<string,array<string,mixed>>}
     */
    private static function eventsForPlan(string $planId): array
    {
        $rows = Database::select(
            'SELECT order_id, vehicle_plan_stop_id, event_type, failure_reason, notes, created_at,
                    delivery_outcome, delivery_outcome_reason
               FROM delivery_events
              WHERE vehicle_plan_id = :p
              ORDER BY created_at ASC, order_event_seq ASC, id ASC',
            ['p' => $planId]
        );

        $arrivedByStop = [];
        $latestEventByOrder = [];

        foreach ($rows as $row) {
            if ($row['event_type'] === 'ARRIVED') {
                // At most one row can ever exist per stop — enforced by
                // uq_delivery_events_stop_arrival, not re-derived here.
                $arrivedByStop[$row['vehicle_plan_stop_id']] = $row['created_at'];

                continue;
            }

            // Ascending order + plain overwrite: the last row seen for a
            // given order_id is, by construction, the latest one.
            $latestEventByOrder[$row['order_id']] = $row;
        }

        return ['arrivedByStop' => $arrivedByStop, 'latestEventByOrder' => $latestEventByOrder];
    }

    /**
     * Product name/SKU/unit/quantity, plus (Vehicle Planning Phase 7D)
     * three additive, read-only fields the quantity-aware Delivered dialog
     * needs: `orderItemId` (to submit in the Phase 7C `items[].orderItemId`
     * request field — this table's own primary key was never previously
     * selected here at all), `cumulativeDeliveredQty`, and `remainingQty`.
     * order_items still carries unit_price/mrp/tax/line_total columns too,
     * none of which are selected here — there is no cost_price/
     * purchase_price column on this table at all (checked directly against
     * the schema, not assumed), so there is nothing margin-shaped to
     * accidentally leak even by selecting *, and this addition does not
     * change that: no financial column is added.
     *
     * Cumulative delivered is read via ONE additional batched query
     * (`order_item_id IN (...)`, grouped), never one query per item — the
     * same "batch by id" shape `batchAggregates()` already uses elsewhere
     * in this file, avoiding N+1 for a plan with many stops/orders/items.
     * `remainingQty = quantity - cumulativeDeliveredQty`, computed here in
     * PHP from the two already-fetched values — the exact same formula
     * `DeliveryItemProgressService::remainingQtyForItem()` uses (Vehicle
     * Planning Phase 7B/7C), not re-implemented independently; duplicated
     * rather than called directly only because that class operates
     * per-order-item one at a time and would reintroduce the very N+1
     * pattern this batched query exists to avoid.
     *
     * Read-only throughout — no write, no lock, nothing here changes any
     * Phase 7C write-path behavior.
     *
     * Vehicle Planning Phase 7E3F — `quantity`/`cumulativeDeliveredQty`/
     * `remainingQty` above keep their EXACT pre-existing global (delivered-
     * only, not closure-aware) meaning and formula, unchanged — this is a
     * DISPLAY convention only, deliberately left alone so the currently-
     * deployed Driver UI's existing reading of these fields never shifts.
     * Five new additive fields (`thisTripPlannedQty`/`thisTripDeliveredQty`/
     * `thisTripRejectedQty`/`thisTripConsumedQty`/`thisTripRemainingQty`)
     * are computed via two more batched queries for the WHOLE plan (never
     * per order/item): membership snapshot rows, and same-plan delivered+
     * rejected totals. The write path's own actual validation authority
     * (writeQuantityAwareDelivery()) is separately switched to the
     * closure-aware DeliveryItemProgressService::forOrderItems() — that
     * change is NOT mirrored into this read-only display formula.
     *
     * @param list<string> $orderIds
     * @param array<string,string> $membershipIdByOrderId order_id => vehicle_plan_order_id, for THIS plan (never re-queried here)
     * @return array<string,list<array<string,mixed>>> order_id => items
     */
    private static function itemsByOrder(array $orderIds, string $planId, string $tenantId, array $membershipIdByOrderId): array
    {
        if ($orderIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $items = Database::select(
            "SELECT id, order_id, product_name, sku, unit_code, quantity
               FROM order_items
              WHERE order_id IN ($placeholders)
              ORDER BY product_name ASC",
            $orderIds
        );

        $itemIds = array_column($items, 'id');
        $cumulativeById = [];
        if ($itemIds !== []) {
            $itemPlaceholders = implode(',', array_fill(0, count($itemIds), '?'));
            $rows = Database::select(
                "SELECT order_item_id, COALESCE(SUM(delivered_qty), 0) AS delivered
                   FROM delivery_event_items WHERE order_item_id IN ($itemPlaceholders) GROUP BY order_item_id",
                $itemIds
            );
            foreach ($rows as $row) {
                $cumulativeById[$row['order_item_id']] = (string) $row['delivered'];
            }
        }

        // Vehicle Planning Phase 7E3F — snapshot rows for every membership
        // on this plan, ONE batched query regardless of stop/order/item
        // count. A membership present here (any row) is snapshot-backed;
        // one absent entirely is legacy (falls back to order_items.quantity
        // per item, the same membership-level rule the write path uses).
        $membershipIds = array_values(array_unique(array_values($membershipIdByOrderId)));
        $snapshotBackedMembershipIds = [];
        $plannedByMembershipItem = [];
        if ($membershipIds !== []) {
            $membershipPlaceholders = implode(',', array_fill(0, count($membershipIds), '?'));
            $snapshotRows = Database::select(
                "SELECT vehicle_plan_order_id, order_item_id, planned_qty
                   FROM vehicle_plan_order_items
                  WHERE tenant_id = ? AND vehicle_plan_order_id IN ($membershipPlaceholders)",
                array_merge([$tenantId], $membershipIds)
            );
            foreach ($snapshotRows as $row) {
                $snapshotBackedMembershipIds[$row['vehicle_plan_order_id']] = true;
                $plannedByMembershipItem[$row['vehicle_plan_order_id']][$row['order_item_id']] = (string) $row['planned_qty'];
            }
        }

        // Vehicle Planning Phase 7E3F — same-plan delivered+rejected
        // totals, ONE batched query for the whole plan (vehicle_plan_id
        // scoping alone already excludes every other plan's events —
        // Plan A's delivery never pollutes Plan B's trip counters here).
        $tripDeliveredById = [];
        $tripRejectedById = [];
        if ($itemIds !== []) {
            $tripRows = Database::select(
                'SELECT dei.order_item_id,
                        COALESCE(SUM(dei.delivered_qty), 0) AS delivered,
                        COALESCE(SUM(dei.rejected_qty), 0) AS rejected
                   FROM delivery_event_items dei
                   JOIN delivery_events de ON de.id = dei.delivery_event_id
                  WHERE de.vehicle_plan_id = ? AND dei.tenant_id = ?
                  GROUP BY dei.order_item_id',
                [$planId, $tenantId]
            );
            foreach ($tripRows as $row) {
                $tripDeliveredById[$row['order_item_id']] = (string) $row['delivered'];
                $tripRejectedById[$row['order_item_id']] = (string) $row['rejected'];
            }
        }

        $out = [];
        foreach ($items as $item) {
            $ordered = (string) $item['quantity'];
            $delivered = $cumulativeById[$item['id']] ?? '0';
            $remaining = Money::compare($ordered, $delivered) > 0 ? Money::sub($ordered, $delivered) : '0';

            $membershipId = $membershipIdByOrderId[$item['order_id']] ?? null;
            $isSnapshotBacked = $membershipId !== null && isset($snapshotBackedMembershipIds[$membershipId]);
            $tripPlanned = $isSnapshotBacked
                ? ($plannedByMembershipItem[$membershipId][$item['id']] ?? '0')
                : $ordered;
            $tripDelivered = $tripDeliveredById[$item['id']] ?? '0';
            $tripRejected = $tripRejectedById[$item['id']] ?? '0';
            $tripConsumed = Money::add($tripDelivered, $tripRejected);
            $tripRemaining = Money::compare($tripPlanned, $tripConsumed) > 0 ? Money::sub($tripPlanned, $tripConsumed) : '0';

            $out[$item['order_id']][] = [
                'orderItemId' => $item['id'],
                'productName' => $item['product_name'],
                'sku' => $item['sku'],
                'unit' => $item['unit_code'],
                'quantity' => Money::toFloat($ordered),
                'cumulativeDeliveredQty' => Money::toFloat($delivered),
                'remainingQty' => Money::toFloat($remaining),
                'thisTripPlannedQty' => Money::toFloat($tripPlanned),
                'thisTripDeliveredQty' => Money::toFloat($tripDelivered),
                'thisTripRejectedQty' => Money::toFloat($tripRejected),
                'thisTripConsumedQty' => Money::toFloat($tripConsumed),
                'thisTripRemainingQty' => Money::toFloat($tripRemaining),
            ];
        }

        return $out;
    }

    /**
     * One extra pair of queries for the whole page of plans, not one per
     * plan — same "batch by id" shape as VehiclePlanController's own
     * batchAggregates() for the Admin list.
     *
     * @param list<string> $planIds
     * @return array<string,array{stop_count:int,stops_with_gps:int,stops_missing_gps:int,order_count:int,total_value:float}>
     */
    private static function batchAggregates(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($planIds), '?'));

        $stopRows = Database::select(
            "SELECT vehicle_plan_id,
                    COUNT(*) AS stop_count,
                    SUM(CASE WHEN latitude IS NOT NULL AND longitude IS NOT NULL THEN 1 ELSE 0 END) AS stops_with_gps
               FROM vehicle_plan_stops
              WHERE vehicle_plan_id IN ($placeholders)
              GROUP BY vehicle_plan_id",
            $planIds
        );

        $orderRows = Database::select(
            "SELECT vpo.vehicle_plan_id,
                    COUNT(*) AS order_count,
                    COALESCE(SUM(o.total_amount), 0) AS total_value
               FROM vehicle_plan_orders vpo
               JOIN orders o ON o.id = vpo.order_id
              WHERE vpo.vehicle_plan_id IN ($placeholders) AND vpo.removed_at IS NULL
              GROUP BY vpo.vehicle_plan_id",
            $planIds
        );

        $out = [];
        foreach ($stopRows as $row) {
            $out[$row['vehicle_plan_id']]['stop_count'] = (int) $row['stop_count'];
            $out[$row['vehicle_plan_id']]['stops_with_gps'] = (int) $row['stops_with_gps'];
            $out[$row['vehicle_plan_id']]['stops_missing_gps'] = (int) $row['stop_count'] - (int) $row['stops_with_gps'];
        }
        foreach ($orderRows as $row) {
            $out[$row['vehicle_plan_id']]['order_count'] = (int) $row['order_count'];
            $out[$row['vehicle_plan_id']]['total_value'] = Money::toFloat((string) $row['total_value']);
        }

        return $out;
    }

    // =======================================================================
    // Vehicle Planning Phase 6B — Driver delivery actions (writes)
    // =======================================================================
    //
    // Every method below follows the identical shape: a public, retried
    // entry point wrapping a private `attempt*()` that opens ONE outer
    // Database::transaction() and, inside it:
    //   1. re-validates the Driver (assertActiveDriver()),
    //   2. locks the PLAN row first (self::lockOwnedDispatchedPlan()) —
    //      the same plan-row-before-order-row order VehiclePlanService's
    //      dispatchPlan()/attemptDispatch() already use, which is also
    //      what makes two concurrent actions against the SAME plan
    //      serialize safely rather than race past each other,
    //   3. locks/validates the target stop or order,
    //   4. checks idempotency (exact-key replay, or Arrived's separate
    //      once-per-stop rule) BEFORE any write,
    //   5. does the actual write(s),
    //   6. returns a small, explicit read-shaped result.
    //
    // Failed/Skipped never call OrderService::transition() at all — see
    // recordExceptionEvent()'s own doc comment. Delivered calls it once or
    // twice, always the existing, unmodified method, never a second
    // independent stock/invoice/target/outstanding mutation.

    /**
     * POST /driver/vehicle-plans/{id}/stops/{stopId}/arrived
     *
     * Stop-level, order_id NULL, idempotent both by exact-key replay and
     * (independently) by the once-per-stop rule: a second, genuinely
     * distinct arrival request for an already-arrived stop is a harmless
     * no-op that returns the ORIGINAL arrivedAt, never a 409 — arriving
     * "again" is not a conflicting fact, unlike a same-key/different-
     * payload replay, which is.
     */
    public static function recordArrival(string $planId, string $stopId, string $idempotencyKey): array
    {
        for ($attempt = 1; $attempt <= self::DELIVERY_MAX_ATTEMPTS; $attempt++) {
            try {
                return self::attemptRecordArrival($planId, $stopId, $idempotencyKey);
            } catch (\PDOException $e) {
                if (!self::isTransientDeadlock($e)) {
                    throw $e;
                }
                if ($attempt === self::DELIVERY_MAX_ATTEMPTS) {
                    throw HttpException::conflict('Could not record arrival because of a temporary database conflict. Please try again.');
                }
                usleep(50_000 * $attempt);
            }
        }

        // Unreachable — the loop above always returns or throws.
        throw HttpException::conflict('Could not record arrival because of a temporary database conflict. Please try again.');
    }

    private static function attemptRecordArrival(string $planId, string $stopId, string $idempotencyKey): array
    {
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $stopId, $idempotencyKey, $driver, $tenantId): array {
            self::lockOwnedDispatchedPlan($planId, $driver['id'], $tenantId);
            $stop = self::findPlanStop($planId, $stopId);

            $fingerprint = self::buildFingerprint(['action' => 'arrived', 'stopId' => $stopId]);

            $existingByKey = self::findIdempotentEvent($tenantId, $idempotencyKey);
            if ($existingByKey !== null) {
                self::assertFingerprintMatches($existingByKey, $fingerprint);

                return ['stopId' => $stop['id'], 'arrivedAt' => $existingByKey['created_at']];
            }

            $existingArrival = Database::selectOne(
                "SELECT created_at FROM delivery_events WHERE vehicle_plan_stop_id = :s AND event_type = 'ARRIVED'",
                ['s' => $stopId]
            );
            if ($existingArrival !== null) {
                return ['stopId' => $stop['id'], 'arrivedAt' => $existingArrival['created_at']];
            }

            $eventId = Uuid::v4();
            Database::insert('delivery_events', [
                'id' => $eventId,
                'tenant_id' => $tenantId,
                'vehicle_plan_id' => $planId,
                'vehicle_plan_stop_id' => $stopId,
                'order_id' => null,
                'event_type' => 'ARRIVED',
                'stop_arrival_flag' => 1,
                'recorded_by_driver_id' => $driver['id'],
                'recorded_by_user_id' => Auth::id(),
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
            ]);

            Audit::record('delivery_arrived', 'vehicle_plan_stop', $stopId, 'Driver marked arrival at stop ' . $stop['retailer_name']);

            $row = Database::selectOne('SELECT created_at FROM delivery_events WHERE id = :id', ['id' => $eventId]);

            return ['stopId' => $stop['id'], 'arrivedAt' => $row['created_at']];
        });
    }

    /**
     * POST /driver/vehicle-plans/{id}/orders/{orderId}/delivered
     *
     * Vehicle Planning Phase 7C — backward-compatible dual contract. If
     * `items` is absent from $payload, this is the ORIGINAL Phase 6E2
     * whole-order request: attemptDeliverOrder() below runs the exact same
     * unmodified legacy branch it always has, byte-for-byte. If `items` is
     * present, this is the new quantity-aware request — validated and
     * canonicalized here, once, before the retry loop (matching
     * assertExceptionPayloadValid()'s own established "client error, never
     * a transient DB condition" placement), then handled by the new
     * writeQuantityAwareDelivery() path. The currently-deployed Driver UI
     * never sends `items` and is therefore completely unaffected by
     * anything below.
     *
     * @param array{recipientName?:?string,recipientPhone?:?string,notes?:?string,items?:list<array<string,mixed>>} $payload
     */
    public static function deliverOrder(string $planId, string $orderId, string $idempotencyKey, array $payload): array
    {
        // Vehicle Planning Phase 6E3A — checked before the retry loop, not
        // inside attemptDeliverOrder(): a malformed exception payload is a
        // client error, never a transient DB condition, so it must never
        // consume a retry attempt or acquire any lock.
        self::assertExceptionPayloadValid($payload);

        if (array_key_exists('items', $payload)) {
            $payload['items'] = self::assertAndNormalizeItemsPayload($payload['items']);
        }

        for ($attempt = 1; $attempt <= self::DELIVERY_MAX_ATTEMPTS; $attempt++) {
            try {
                return self::attemptDeliverOrder($planId, $orderId, $idempotencyKey, $payload);
            } catch (\PDOException $e) {
                if (!self::isTransientDeadlock($e)) {
                    throw $e;
                }
                if ($attempt === self::DELIVERY_MAX_ATTEMPTS) {
                    throw HttpException::conflict('Could not record delivery because of a temporary database conflict. Please try again.');
                }
                usleep(50_000 * $attempt);
            }
        }

        throw HttpException::conflict('Could not record delivery because of a temporary database conflict. Please try again.');
    }

    private static function attemptDeliverOrder(string $planId, string $orderId, string $idempotencyKey, array $payload): array
    {
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $orderId, $idempotencyKey, $payload, $driver, $tenantId): array {
            self::lockOwnedDispatchedPlan($planId, $driver['id'], $tenantId);
            $order = self::lockActivePlanOrder($planId, $orderId, $tenantId);

            // Vehicle Planning Phase 7C — null means the legacy Phase 6E2
            // whole-order request; a (already validated/canonicalized,
            // non-empty) list means the new quantity-aware request. Every
            // branch below keys off this exact same variable so the two
            // contracts can never partially blend.
            $items = $payload['items'] ?? null;

            // Canonical fingerprint payload — Vehicle Planning Phase 7C
            // extends buildFingerprint()'s existing top-level ksort() with
            // per-item key sorting, so client array order (and, via
            // assertAndNormalizeItemsPayload()'s own orderItemId sort,
            // submission order) never changes the hash for the same
            // logical request.
            $fingerprintPayload = ['action' => 'delivered', 'orderId' => $orderId] + $payload;
            if ($items !== null) {
                $fingerprintPayload['items'] = array_map(static function (array $item): array {
                    ksort($item);

                    return $item;
                }, $items);
            }
            $fingerprint = self::buildFingerprint($fingerprintPayload);

            $existingByKey = self::findIdempotentEvent($tenantId, $idempotencyKey);
            if ($existingByKey !== null) {
                self::assertFingerprintMatches($existingByKey, $fingerprint);

                // Exact, not guessed — this IS the row the earlier attempt
                // committed (found by its own idempotency key), so its own
                // id is returned as-is. Vehicle Planning Phase 6E1.
                return $items !== null
                    ? self::presentQuantityAwareOutcome($planId, $orderId, 'DISPATCHED', $existingByKey['id'])
                    : self::presentSingleOrderOutcome($orderId, 'DISPATCHED', $existingByKey['id']);
            }

            $status = $order['status'];

            // Already delivered — by this exact flow on an earlier attempt
            // that committed but whose response was lost, or by any other
            // path (e.g. an Admin using the pre-existing generic status
            // endpoint). Either way: never call OrderService::transition()
            // again, never insert a second DELIVERED event, never re-run
            // creditTargets()/addOutstanding() (or, Phase 7C,
            // creditDeliveredQuantities()) a second time for this order.
            //
            // eventId is deliberately null here, never a "latest DELIVERED
            // event for this order" lookup — Vehicle Planning Phase 6E1.
            // THIS request did not create or exact-match any row, so it has
            // no exact row of its own to report. A caller that needs the
            // exact id for a delivery it didn't just perform itself (e.g.
            // Proof-of-Delivery evidence attached after the fact) resolves
            // it through a dedicated, separately-authorized, uniqueness-
            // asserting lookup instead of this response ever fabricating one.
            if ($status === 'DELIVERED') {
                return $items !== null
                    ? self::presentQuantityAwareOutcome($planId, $orderId, 'DISPATCHED', null)
                    : self::presentSingleOrderOutcome($orderId, 'DISPATCHED', null);
            }

            if (!in_array($status, ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
                throw HttpException::conflict(
                    'This order is ' . strtolower(str_replace('_', ' ', $status)) . ' and cannot be marked delivered.'
                );
            }

            $notes = $payload['notes'] ?? null;

            // ============================================================
            // Vehicle Planning Phase 7C — quantity-aware path. Kept as a
            // fully separate branch, not interleaved with the legacy code
            // below, so the legacy branch's behavior is trivially provable
            // as byte-for-byte unchanged (see LEGACY PATH comment below).
            // ============================================================
            if ($items !== null) {
                return self::writeQuantityAwareDelivery(
                    $planId, $orderId, $idempotencyKey, $fingerprint, $items, $notes, $payload, $order, $driver, $tenantId, $status
                );
            }

            // ============================================================
            // LEGACY PATH — Vehicle Planning Phase 6E2/6E3A. Byte-for-byte
            // identical to the pre-Phase-7C implementation: every statement
            // below is unchanged, in the same order, with the same
            // arguments. The currently-deployed Driver UI never sends
            // `items`, so it only ever reaches this branch.
            // ============================================================

            // DISPATCHED -> OUT_FOR_DELIVERY -> DELIVERED, chaining the two
            // EXISTING, unmodified OrderService::transition() calls inside
            // this same outer transaction — Database::transaction() is
            // depth-counted (only the outermost frame actually commits/
            // rolls back; see that method's own doc comment), so nesting
            // here is safe with zero new locking primitives. An order
            // already at OUT_FOR_DELIVERY only needs the second call.
            if ($status === 'DISPATCHED') {
                OrderService::transition($orderId, 'OUT_FOR_DELIVERY', null);
            }
            OrderService::transition($orderId, 'DELIVERED', $notes);

            // Captured into a variable, not left inline — Vehicle Planning
            // Phase 6E1. This IS the exact row this request is about to
            // commit, so it is what gets reported back; nothing downstream
            // ever needs to re-derive or guess it from a timestamp.
            $eventId = Uuid::v4();
            Database::insert('delivery_events', [
                'id' => $eventId,
                'tenant_id' => $tenantId,
                'vehicle_plan_id' => $planId,
                'vehicle_plan_stop_id' => $order['_vehicle_plan_stop_id'],
                'order_id' => $orderId,
                'order_event_seq' => self::nextOrderEventSeq($tenantId, $orderId),
                'event_type' => 'DELIVERED',
                'stop_arrival_flag' => null,
                'recorded_by_driver_id' => $driver['id'],
                'recorded_by_user_id' => Auth::id(),
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
                'recipient_name' => $payload['recipientName'] ?? null,
                'recipient_phone' => $payload['recipientPhone'] ?? null,
                'notes' => $notes,
                // Vehicle Planning Phase 6E3A — structured POD evidence
                // exceptions. assertExceptionPayloadValid() (called in
                // deliverOrder(), before this transaction ever opened) has
                // already guaranteed reason is non-empty exactly when its
                // flag is true, and null exactly when false/absent — the
                // same invariant chk_delivery_events_photo_exception_reason/
                // chk_delivery_events_signature_exception_reason enforce at
                // the database level as defense in depth.
                // Plain 1/0, never a native PHP bool — mirrors
                // stop_arrival_flag's own existing binding convention on
                // this same table/insert path (PDO's default emulated-
                // prepare binding writes `false` as an empty string, not 0).
                'photo_exception_flag' => filter_var($payload['photoExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'photo_exception_reason' => filter_var($payload['photoExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN) ? trim((string) $payload['photoExceptionReason']) : null,
                'signature_exception_flag' => filter_var($payload['signatureExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'signature_exception_reason' => filter_var($payload['signatureExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN) ? trim((string) $payload['signatureExceptionReason']) : null,
            ]);

            Audit::record('delivery_delivered', 'order', $orderId, 'Driver marked order delivered');

            return self::presentSingleOrderOutcome($orderId, 'DISPATCHED', $eventId);
        });
    }

    /**
     * Vehicle Planning Phase 7C — the quantity-aware delivery write path.
     * Called from inside attemptDeliverOrder()'s already-open transaction,
     * with the plan and order rows already locked (the same lock order
     * VehiclePlanService::attemptComplete() also uses, per the Phase 7C
     * pre-implementation audit's own concurrency section) — no new lock is
     * acquired here. `$items` has already been shape-validated and
     * canonicalized (orderItemId-ascending, numeric quantities normalized)
     * by assertAndNormalizeItemsPayload() before the retry loop began.
     *
     * Vehicle Planning Phase 7E3F — DUAL CAP. Every submitted item must now
     * satisfy BOTH:
     *   (a) requestedQty <= globalRemainingQty — now CLOSURE-AWARE, sourced
     *       from DeliveryItemProgressService::forOrderItems() (the shared,
     *       tenant-safe, 3-fixed-query primitive), replacing the ad hoc
     *       delivered-only SUM this method used before this phase.
     *   (b) requestedQty <= thisTripRemainingQty — NEW: planned (from this
     *       membership's vehicle_plan_order_items snapshot, or the
     *       membership-level legacy fallback) minus this-plan-only
     *       delivered+rejected consumption. A rejected unit is not globally
     *       "delivered", but it HAS consumed physical capacity from this
     *       trip's planned load — see thisTripConsumedQty below.
     * Both checks are independent; effectively `allowed = min(global, trip)`.
     *
     * The pre-existing DELIVERED-transition trigger below (`$isFullyResolved`)
     * deliberately keeps using `$cumulativeBefore` sourced from
     * `$globalProgress[...]['deliveredQty']` — the SAME delivered-only
     * formula as before this phase, never `remainingQty` — so a closure
     * that shrinks `remainingQty` to zero can never, by itself, trigger a
     * DELIVERED transition (section 36/45 of this phase's own task: closure
     * is a permanent-shortfall concept, never "goods delivered").
     *
     * @param list<array{orderItemId:string,deliveredQty:string,rejectedQty:string,reason:?string}> $items
     */
    private static function writeQuantityAwareDelivery(
        string $planId, string $orderId, string $idempotencyKey, string $fingerprint,
        array $items, ?string $notes, array $payload, array $order, array $driver, string $tenantId, string $status,
        array $extraEventColumns = []
    ): array {
        // Every order_item for this order — needed both to reject a
        // submitted orderItemId that does not belong here, and to
        // determine (after this attempt) whether EVERY item, not only the
        // ones this attempt touched, has now reached its full ordered
        // quantity.
        $orderItems = Database::select(
            'SELECT id, quantity, line_total, weight_kg FROM order_items WHERE order_id = :o',
            ['o' => $orderId]
        );
        $orderItemsById = [];
        foreach ($orderItems as $oi) {
            $orderItemsById[$oi['id']] = $oi;
        }
        $orderItemIds = array_column($orderItems, 'id');

        // ---- Vehicle Planning Phase 7E3F — VALIDATE-ALL-FIRST loads ----
        // Every read below happens inside the already-held order-row lock
        // (the same lock this whole design's concurrency safety has always
        // depended on — Phase 7C audit section 11) and BEFORE any write, so
        // a second concurrent attempt blocks on that lock until this
        // transaction commits, then re-reads and sees these exact
        // committed values fresh.

        // (a) GLOBAL — closure-aware, via the shared primitive. Exactly 3
        // fixed batched queries internally, never one per item.
        $globalProgress = DeliveryItemProgressService::forOrderItems($orderItemIds, $tenantId);

        // Delivered-only cumulative (NOT remainingQty) — feeds ONLY the
        // pre-existing DELIVERED-transition trigger below, unaffected by
        // closures. See this method's own doc comment above.
        $cumulativeBefore = [];
        foreach ($orderItems as $oi) {
            $cumulativeBefore[$oi['id']] = $globalProgress[$oi['id']]['deliveredQty'] ?? '0';
        }
        $cumulativeAfter = $cumulativeBefore;

        // (b) TRIP — this membership's planned qty (snapshot or
        // membership-level legacy fallback), narrow corruption guard, then
        // this-plan-only delivered+rejected consumption.
        $membershipId = $order['_vehicle_plan_order_id'];
        $tripPlanned = self::tripPlannedForMembership($membershipId, $tenantId, $orderItems);
        if (!$tripPlanned['snapshotBacked']) {
            self::assertNotCorruptReplanMembership($membershipId, $orderId, $status, $tenantId);
        }
        $plannedByItemId = $tripPlanned['plannedByItemId'];
        $tripProgress = self::tripProgressForItems($planId, $tenantId, $orderItemIds);

        $itemDeltas = [];
        $totalDeliveredThisAttempt = '0';

        foreach ($items as $submitted) {
            $orderItemId = $submitted['orderItemId'];
            $orderItem = $orderItemsById[$orderItemId] ?? null;

            if ($orderItem === null) {
                throw HttpException::businessRule('items', 'Order item ' . $orderItemId . ' does not belong to this order.');
            }

            $orderedQty = (string) $orderItem['quantity'];
            $requested = Money::add($submitted['deliveredQty'], $submitted['rejectedQty']);

            // (a) GLOBAL cap — never trust the client's own remainingQty,
            // recomputed fresh, under lock, every single time. Closure-aware.
            $globalRemaining = $globalProgress[$orderItemId]['remainingQty'] ?? '0';
            if (Money::compare($requested, $globalRemaining) > 0) {
                throw HttpException::businessRule('items',
                    'Order item ' . $orderItemId . ': requested ' . $requested . ' exceeds remaining ' . $globalRemaining . ' for the order.');
            }

            // (b) TRIP cap — independent of (a). thisTripConsumedQty already
            // includes prior rejected_qty from THIS plan's own earlier
            // attempts (section 13 — a rejected unit still consumed
            // physical capacity from this trip's planned load).
            $tripPlannedQty = $plannedByItemId[$orderItemId] ?? '0';
            $tripConsumedBefore = Money::add(
                $tripProgress[$orderItemId]['delivered'] ?? '0',
                $tripProgress[$orderItemId]['rejected'] ?? '0'
            );
            $tripRemaining = Money::compare($tripPlannedQty, $tripConsumedBefore) > 0
                ? Money::sub($tripPlannedQty, $tripConsumedBefore)
                : '0';
            if (Money::compare($requested, $tripRemaining) > 0) {
                throw HttpException::businessRule('items',
                    'Order item ' . $orderItemId . ': requested ' . $requested . ' exceeds remaining ' . $tripRemaining . ' for this trip.');
            }

            $before = $cumulativeBefore[$orderItemId];
            $after = Money::add($before, $submitted['deliveredQty']);
            $cumulativeAfter[$orderItemId] = $after;
            $totalDeliveredThisAttempt = Money::add($totalDeliveredThisAttempt, $submitted['deliveredQty']);

            $itemDeltas[] = [
                'orderItemId' => $orderItemId,
                'lineTotal' => (string) $orderItem['line_total'],
                'weightKg' => (string) $orderItem['weight_kg'],
                'orderedQty' => $orderedQty,
                'cumulativeQtyBefore' => $before,
                'cumulativeQtyAfter' => $after,
                'deliveredQty' => $submitted['deliveredQty'],
                'rejectedQty' => $submitted['rejectedQty'],
                'reason' => $submitted['reason'],
            ];
        }

        $isFullyResolved = true;
        foreach ($orderItems as $oi) {
            if (Money::compare($cumulativeAfter[$oi['id']], (string) $oi['quantity']) < 0) {
                $isFullyResolved = false;
                break;
            }
        }

        // Zero delivered across every submitted item -> FAILED, mirroring
        // recordExceptionEvent()'s existing semantics for a driver-reported
        // failure: no transition() call at all, order status left exactly
        // as it was, no financial effect. Nonzero -> DELIVERED, this
        // attempt's own event type (never SKIPPED — that remains a
        // separate, unrelated driver action).
        $eventType = Money::compare($totalDeliveredThisAttempt, '0') > 0 ? 'DELIVERED' : 'FAILED';

        $eventId = Uuid::v4();
        // P21 — $extraEventColumns (delivery_outcome/delivery_outcome_reason/failure_reason from completeDelivery()) is
        // merged last; every existing caller passes none, so its insert is unchanged.
        Database::insert('delivery_events', array_merge([
            'id' => $eventId,
            'tenant_id' => $tenantId,
            'vehicle_plan_id' => $planId,
            'vehicle_plan_stop_id' => $order['_vehicle_plan_stop_id'],
            'order_id' => $orderId,
            'order_event_seq' => self::nextOrderEventSeq($tenantId, $orderId),
            'event_type' => $eventType,
            'stop_arrival_flag' => null,
            'recorded_by_driver_id' => $driver['id'],
            'recorded_by_user_id' => Auth::id(),
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => $fingerprint,
            'recipient_name' => $payload['recipientName'] ?? null,
            'recipient_phone' => $payload['recipientPhone'] ?? null,
            'notes' => $notes,
            // No single top-level failure_reason code is submitted by this
            // contract (unlike failOrder()'s driver-selected
            // FAILURE_REASONS value) — each item's own rejection_reason in
            // delivery_event_items already records WHY, per line, more
            // precisely than one shared top-level code could. Left null
            // rather than guessed.
            'failure_reason' => null,
            'photo_exception_flag' => filter_var($payload['photoExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'photo_exception_reason' => filter_var($payload['photoExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN) ? trim((string) $payload['photoExceptionReason']) : null,
            'signature_exception_flag' => filter_var($payload['signatureExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'signature_exception_reason' => filter_var($payload['signatureExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN) ? trim((string) $payload['signatureExceptionReason']) : null,
        ], $extraEventColumns));

        foreach ($itemDeltas as $delta) {
            Database::insert('delivery_event_items', [
                'id' => Uuid::v4(),
                'tenant_id' => $tenantId,
                'delivery_event_id' => $eventId,
                'order_item_id' => $delta['orderItemId'],
                'ordered_qty' => $delta['orderedQty'],
                'delivered_qty' => $delta['deliveredQty'],
                'rejected_qty' => $delta['rejectedQty'],
                'rejection_reason' => $delta['reason'],
                // Rejected quantity is physically still outside the
                // warehouse (Phase 7A/7B design) — PENDING_RETURN only,
                // never an immediate stock write. Phase 7F alone restores
                // stock, after physical confirmation.
                'return_status' => Money::compare($delta['rejectedQty'], '0') > 0 ? 'PENDING_RETURN' : 'NONE',
            ]);
        }

        if ($eventType === 'DELIVERED') {
            // This attempt's own incremental accepted-value credit — see
            // OrderService::creditDeliveredQuantities()'s own doc comment
            // for the telescoping-value proof that this can never
            // double-credit, including on the attempt that also reaches
            // full completion below.
            OrderService::creditDeliveredQuantities($order, $itemDeltas, $isFullyResolved);

            if ($status === 'DISPATCHED') {
                OrderService::transition($orderId, 'OUT_FOR_DELIVERY', null);
            }

            if ($isFullyResolved) {
                // Reuses the existing, unmodified transition machinery for
                // the status change itself (same canTransition() graph,
                // same delivered_at timestamp, same order_status_history
                // row, same notify()) — only the legacy DELIVERED-branch
                // financial triggers are suppressed via the new
                // $skipDeliveredFinancials parameter, because this attempt
                // (and every attempt before it) has already incrementally
                // credited the exact same commercial value above.
                OrderService::transition($orderId, 'DELIVERED', $notes, true);
            }
        }
        // FAILED (zero delivered): no transition() call at all — order
        // status untouched, no financial effect, matching
        // recordExceptionEvent()'s existing FAILED/SKIPPED semantics.

        Audit::record(
            $eventType === 'DELIVERED' ? 'delivery_delivered' : 'delivery_failed',
            'order', $orderId,
            'Driver recorded a quantity-aware delivery attempt (' . $eventType . ')'
        );

        return self::presentQuantityAwareOutcome($planId, $orderId, 'DISPATCHED', $eventId);
    }

    /**
     * Vehicle Planning Phase 7E3F — this membership's planned qty per order
     * item, membership-level rule (matches the established Phase 7E3C
     * convention exactly): ZERO `vehicle_plan_order_items` rows for the
     * WHOLE membership -> every item falls back to `order_items.quantity`
     * (LEGACY, preserves pre-7E2C behavior). >=1 snapshot row -> SNAPSHOT-
     * BACKED: every item uses ONLY its own snapshot row, missing -> '0' —
     * NEVER `COALESCE(planned_qty, order_items.quantity)` on a
     * snapshot-backed membership. One batched query, never per item.
     *
     * @param list<array{id:string,quantity:string}> $orderItems
     * @return array{plannedByItemId:array<string,string>,snapshotBacked:bool}
     */
    private static function tripPlannedForMembership(string $membershipId, string $tenantId, array $orderItems): array
    {
        $rows = Database::select(
            'SELECT order_item_id, planned_qty FROM vehicle_plan_order_items
              WHERE vehicle_plan_order_id = :m AND tenant_id = :t',
            ['m' => $membershipId, 't' => $tenantId]
        );

        if ($rows === []) {
            $planned = [];
            foreach ($orderItems as $oi) {
                $planned[$oi['id']] = (string) $oi['quantity'];
            }

            return ['plannedByItemId' => $planned, 'snapshotBacked' => false];
        }

        $planned = [];
        foreach ($orderItems as $oi) {
            $planned[$oi['id']] = '0';
        }
        foreach ($rows as $row) {
            $planned[$row['order_item_id']] = (string) $row['planned_qty'];
        }

        return ['plannedByItemId' => $planned, 'snapshotBacked' => true];
    }

    /**
     * Vehicle Planning Phase 7E3F — narrow corruption guard, NOT a full
     * FIRST_TIME/REPLAN classification (that logic lives only inside
     * VehiclePlanService, untouched by this phase, and is never duplicated
     * here). Fires ONLY when ALL of:
     *   - the current active membership has ZERO snapshot rows (checked by
     *     the caller before this is invoked — never re-queried here), AND
     *   - the order is OUT_FOR_DELIVERY, AND
     *   - a DIFFERENT historical membership for the same order/tenant
     *     already exists with released_for_replan_at set.
     * That combination means this order was legitimately released for
     * re-plan at some point, yet its CURRENT active membership was somehow
     * never given a snapshot — the one state Phase 7E3D/7E3E1's own write
     * paths should already make unreachable (every legitimate re-plan
     * membership gets a snapshot at add time via addOrderToPlan()). A
     * first-time legacy membership (pre-7E2C, order never released) never
     * matches this condition — no released_for_replan_at row exists for it
     * at all — so its legacy fallback stays exactly as before this phase.
     */
    private static function assertNotCorruptReplanMembership(string $membershipId, string $orderId, string $orderStatus, string $tenantId): void
    {
        if ($orderStatus !== 'OUT_FOR_DELIVERY') {
            return;
        }

        $hasReleasedHistory = Database::scalar(
            'SELECT 1 FROM vehicle_plan_orders
              WHERE tenant_id = :t AND order_id = :o AND id <> :m AND released_for_replan_at IS NOT NULL
              LIMIT 1',
            ['t' => $tenantId, 'o' => $orderId, 'm' => $membershipId]
        );

        if ($hasReleasedHistory !== null) {
            throw HttpException::businessRule('items',
                "This order's current trip assignment is missing its planned-quantity snapshot and cannot be actioned. Please contact support.");
        }
    }

    /**
     * Vehicle Planning Phase 7E3F — same-plan-only delivered+rejected
     * totals per order item, ONE batched query regardless of item count.
     * `vehicle_plan_id` scoping alone already excludes every OTHER plan's
     * events — a previous Plan A's delivery/rejection never counts toward
     * a later Plan B's (or Plan C's, across a repeated re-plan chain) trip
     * consumption; only events actually recorded against THIS plan do.
     *
     * @param list<string> $orderItemIds
     * @return array<string,array{delivered:string,rejected:string}>
     */
    private static function tripProgressForItems(string $planId, string $tenantId, array $orderItemIds): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        $rows = Database::select(
            'SELECT dei.order_item_id,
                    COALESCE(SUM(dei.delivered_qty), 0) AS delivered,
                    COALESCE(SUM(dei.rejected_qty), 0) AS rejected
               FROM delivery_event_items dei
               JOIN delivery_events de ON de.id = dei.delivery_event_id
              WHERE de.vehicle_plan_id = :p AND dei.tenant_id = :t
              GROUP BY dei.order_item_id',
            ['p' => $planId, 't' => $tenantId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['order_item_id']] = ['delivered' => (string) $row['delivered'], 'rejected' => (string) $row['rejected']];
        }

        return $out;
    }

    /**
     * Vehicle Planning Phase 7C — pure-payload validation for the
     * quantity-aware `items` array: no DB access, checked before the retry
     * loop (mirrors assertExceptionPayloadValid()'s own placement/
     * reasoning exactly). Also performs the "normalize numeric decimal
     * representation" and canonical-ordering half of the idempotency
     * fingerprint design (section 10 of the Phase 7C pre-implementation
     * audit) — sorted by orderItemId ascending, so array submission order
     * can never affect the fingerprint.
     *
     * Deliberately does NOT check "belongs to this order" or "within
     * remaining quantity" here — both require a DB read against the
     * specific order, which is a business-rule check that must happen
     * inside the transaction, under the order-row lock, against freshly
     * read state (writeQuantityAwareDelivery()).
     *
     * @return list<array{orderItemId:string,deliveredQty:string,rejectedQty:string,reason:?string}>
     */
    private static function assertAndNormalizeItemsPayload(mixed $items): array
    {
        if (!is_array($items) || $items === []) {
            throw HttpException::validation(['items' => ['At least one item is required for a quantity-aware delivery.']]);
        }

        $seen = [];
        $normalized = [];

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['orderItemId']) || !is_string($item['orderItemId']) || $item['orderItemId'] === '') {
                throw HttpException::validation(['items' => ['Each item must include a valid orderItemId.']]);
            }

            $orderItemId = $item['orderItemId'];
            if (isset($seen[$orderItemId])) {
                throw HttpException::validation(['items' => ['Duplicate orderItemId "' . $orderItemId . '" in the same request.']]);
            }
            $seen[$orderItemId] = true;

            $deliveredRaw = $item['deliveredQty'] ?? null;
            $rejectedRaw = $item['rejectedQty'] ?? null;

            if (!is_numeric($deliveredRaw) || !is_numeric($rejectedRaw)) {
                throw HttpException::validation(['items' => ['deliveredQty and rejectedQty must both be numbers for item ' . $orderItemId . '.']]);
            }

            $delivered = Money::weight((string) $deliveredRaw);
            $rejected = Money::weight((string) $rejectedRaw);

            if (Money::compare($delivered, '0') < 0 || Money::compare($rejected, '0') < 0) {
                throw HttpException::validation(['items' => ['Quantities cannot be negative for item ' . $orderItemId . '.']]);
            }

            if (Money::isZero($delivered) && Money::isZero($rejected)) {
                throw HttpException::validation(['items' => ['Item ' . $orderItemId . ' must have a nonzero delivered or rejected quantity, or be omitted from this request.']]);
            }

            $reasonRaw = $item['reason'] ?? null;
            $reason = is_string($reasonRaw) ? trim($reasonRaw) : '';

            if (Money::compare($rejected, '0') > 0 && $reason === '') {
                throw HttpException::validation(['items' => ['A reason is required when rejecting quantity for item ' . $orderItemId . '.']]);
            }
            if (Money::isZero($rejected) && $reason !== '') {
                throw HttpException::validation(['items' => ['A reason can only be given when rejecting quantity for item ' . $orderItemId . '.']]);
            }

            $normalized[] = [
                'orderItemId' => $orderItemId,
                'deliveredQty' => $delivered,
                'rejectedQty' => $rejected,
                'reason' => $reason !== '' ? $reason : null,
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['orderItemId'] <=> $b['orderItemId']);

        return $normalized;
    }

    /**
     * Vehicle Planning Phase 7C — the quantity-aware response shape,
     * strictly additive over presentSingleOrderOutcome()'s existing
     * fields: `deliveryProgress` and `items` are new keys layered on top,
     * never a replacement. Only ever called from the `items !== null`
     * branches above — a legacy request never reaches this method, so its
     * response is untouched by anything added here.
     *
     * Reuses DeliveryItemProgressService (Vehicle Planning Phase 7B,
     * already shipped and tested) rather than recomputing progress/
     * remaining-quantity logic a second time — both read fresh, within
     * this same still-open transaction, exactly like
     * presentSingleOrderOutcome() itself already does.
     *
     * Vehicle Planning Phase 7E3F — five additive `thisTrip*` fields per
     * item, resolved FRESH here (never passed in from a caller) so this
     * response is correct regardless of which of the three call sites
     * reached it: a brand-new write (values include the event just
     * inserted, since this still runs inside that same open transaction),
     * an idempotent-key replay, or an already-DELIVERED short-circuit —
     * mirrors presentSingleOrderOutcome()'s own "re-read fresh, never trust
     * in-memory state" rule. `quantity`/`cumulativeDeliveredQty`/
     * `remainingQty` above (`orderedQty`/`cumulativeDeliveredQty`/
     * `remainingQty` in this response) keep their exact pre-existing
     * meaning, untouched.
     */
    private static function presentQuantityAwareOutcome(string $planId, string $orderId, string $planStatus, ?string $eventId): array
    {
        $base = self::presentSingleOrderOutcome($orderId, $planStatus, $eventId);
        $tenantId = Auth::tenantId();

        $progress = DeliveryItemProgressService::itemProgressForOrder($orderId);

        $membershipId = Database::scalar(
            'SELECT id FROM vehicle_plan_orders
              WHERE vehicle_plan_id = :p AND order_id = :o AND removed_at IS NULL AND active_order_id = :o2',
            ['p' => $planId, 'o' => $orderId, 'o2' => $orderId]
        );

        $orderItemsForTrip = array_map(
            static fn (array $row): array => ['id' => $row['order_item_id'], 'quantity' => $row['ordered_qty']],
            $progress
        );
        $orderItemIds = array_column($orderItemsForTrip, 'id');

        $plannedByItemId = $membershipId !== null
            ? self::tripPlannedForMembership((string) $membershipId, $tenantId, $orderItemsForTrip)['plannedByItemId']
            : array_fill_keys($orderItemIds, '0');
        $tripProgress = self::tripProgressForItems($planId, $tenantId, $orderItemIds);

        $base['deliveryProgress'] = DeliveryItemProgressService::deliveryProgress($orderId);
        $base['items'] = array_map(static function (array $row) use ($plannedByItemId, $tripProgress): array {
            $itemId = $row['order_item_id'];
            $tripPlanned = $plannedByItemId[$itemId] ?? '0';
            $tripDelivered = $tripProgress[$itemId]['delivered'] ?? '0';
            $tripRejected = $tripProgress[$itemId]['rejected'] ?? '0';
            $tripConsumed = Money::add($tripDelivered, $tripRejected);
            $tripRemaining = Money::compare($tripPlanned, $tripConsumed) > 0 ? Money::sub($tripPlanned, $tripConsumed) : '0';

            return [
                'orderItemId' => $itemId,
                'orderedQty' => Money::toFloat($row['ordered_qty']),
                'cumulativeDeliveredQty' => Money::toFloat($row['delivered_qty']),
                'remainingQty' => Money::toFloat($row['remaining_qty']),
                'thisTripPlannedQty' => Money::toFloat($tripPlanned),
                'thisTripDeliveredQty' => Money::toFloat($tripDelivered),
                'thisTripRejectedQty' => Money::toFloat($tripRejected),
                'thisTripConsumedQty' => Money::toFloat($tripConsumed),
                'thisTripRemainingQty' => Money::toFloat($tripRemaining),
            ];
        }, $progress);

        return $base;
    }

    /** POST /driver/vehicle-plans/{id}/orders/{orderId}/failed — reason required. */
    public static function failOrder(string $planId, string $orderId, string $idempotencyKey, string $reason, ?string $notes): array
    {
        self::assertValidReason($reason);

        return self::recordExceptionEvent('FAILED', $planId, $orderId, $idempotencyKey, $reason, $notes);
    }

    /** POST /driver/vehicle-plans/{id}/orders/{orderId}/skipped — reason optional. */
    public static function skipOrder(string $planId, string $orderId, string $idempotencyKey, ?string $reason, ?string $notes): array
    {
        if ($reason !== null) {
            self::assertValidReason($reason);
        }

        return self::recordExceptionEvent('SKIPPED', $planId, $orderId, $idempotencyKey, $reason, $notes);
    }

    private static function assertValidReason(string $reason): void
    {
        if (!in_array($reason, self::FAILURE_REASONS, true)) {
            throw HttpException::validation(['reason' => ['Choose one of the listed reasons.']]);
        }
    }

    /**
     * Vehicle Planning Phase 6E3A — structured POD evidence exceptions.
     * Cross-field business rule (Validator::validate() has no
     * required-if-another-field concept — see that class's own docblock),
     * mirrored exactly by chk_delivery_events_photo_exception_reason/
     * chk_delivery_events_signature_exception_reason at the database level:
     * a reason is required (and trimmed non-empty) exactly when its own
     * flag is true, and must be absent when the flag is false or unset.
     * Deliberately does not require photo/signature evidence itself to
     * exist yet — see this class's own top-of-file note (and
     * DriverPortalService::deliverOrder()'s own doc comment) on why POD
     * evidence is necessarily staged AFTER this call in the deployed Phase
     * 6E1 contract, never before it.
     */
    private static function assertExceptionPayloadValid(array $payload): void
    {
        $photoFlag = filter_var($payload['photoExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $photoReason = is_string($payload['photoExceptionReason'] ?? null) ? trim($payload['photoExceptionReason']) : '';

        if ($photoFlag && $photoReason === '') {
            throw HttpException::validation(['photoExceptionReason' => ['A reason is required when a delivery photo could not be captured.']]);
        }
        if (!$photoFlag && $photoReason !== '') {
            throw HttpException::validation(['photoExceptionReason' => ['A reason can only be given when the photo exception is checked.']]);
        }

        $signatureFlag = filter_var($payload['signatureExceptionFlag'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $signatureReason = is_string($payload['signatureExceptionReason'] ?? null) ? trim($payload['signatureExceptionReason']) : '';

        if ($signatureFlag && $signatureReason === '') {
            throw HttpException::validation(['signatureExceptionReason' => ['A reason is required when the recipient is unable to sign.']]);
        }
        if (!$signatureFlag && $signatureReason !== '') {
            throw HttpException::validation(['signatureExceptionReason' => ['A reason can only be given when the signature exception is checked.']]);
        }
    }

    /**
     * Shared by failOrder()/skipOrder() — deliberately does NOT call
     * OrderService::transition() anywhere in this method. orders.status is
     * read only to check eligibility, never written: a driver's Failed/
     * Skipped tap must never cancel the order, restore stock, reverse an
     * invoice/payment, or touch outstanding/sales-target figures — those
     * all stay exactly as they were, pending a separate, later, explicit
     * Admin reconciliation action (out of scope for Phase 6B).
     */
    private static function recordExceptionEvent(string $eventType, string $planId, string $orderId, string $idempotencyKey, ?string $reason, ?string $notes): array
    {
        for ($attempt = 1; $attempt <= self::DELIVERY_MAX_ATTEMPTS; $attempt++) {
            try {
                return self::attemptRecordExceptionEvent($eventType, $planId, $orderId, $idempotencyKey, $reason, $notes);
            } catch (\PDOException $e) {
                if (!self::isTransientDeadlock($e)) {
                    throw $e;
                }
                if ($attempt === self::DELIVERY_MAX_ATTEMPTS) {
                    throw HttpException::conflict('Could not record this outcome because of a temporary database conflict. Please try again.');
                }
                usleep(50_000 * $attempt);
            }
        }

        throw HttpException::conflict('Could not record this outcome because of a temporary database conflict. Please try again.');
    }

    private static function attemptRecordExceptionEvent(string $eventType, string $planId, string $orderId, string $idempotencyKey, ?string $reason, ?string $notes): array
    {
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($eventType, $planId, $orderId, $idempotencyKey, $reason, $notes, $driver, $tenantId): array {
            self::lockOwnedDispatchedPlan($planId, $driver['id'], $tenantId);
            $order = self::lockActivePlanOrder($planId, $orderId, $tenantId);

            $fingerprint = self::buildFingerprint([
                'action' => strtolower($eventType), 'orderId' => $orderId, 'reason' => $reason, 'notes' => $notes,
            ]);

            $existingByKey = self::findIdempotentEvent($tenantId, $idempotencyKey);
            if ($existingByKey !== null) {
                self::assertFingerprintMatches($existingByKey, $fingerprint);

                // Exact, not guessed — same reasoning as deliverOrder()'s
                // own idempotency-key branch above. Vehicle Planning Phase 6E1.
                return self::presentSingleOrderOutcome($orderId, 'DISPATCHED', $existingByKey['id']);
            }

            // A repeated Failed/Skipped attempt (a NEW idempotency key, a
            // genuinely new deliberate retry after another real attempt)
            // is explicitly allowed to append another event — "preserve
            // repeat-attempt history" — the only statuses this ever
            // refuses are ones a driver has no business actioning at all.
            if (!in_array($order['status'], ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
                throw HttpException::conflict(
                    'This order is ' . strtolower(str_replace('_', ' ', $order['status']))
                    . ' and cannot be marked ' . strtolower($eventType) . '.'
                );
            }

            // Captured, not left inline — Vehicle Planning Phase 6E1. Unlike
            // DELIVERED, a single order can legitimately collect MULTIPLE
            // FAILED/SKIPPED rows over repeated attempts (see the doc
            // comment just above), so there is no safe way to later re-
            // resolve "the" Failed/Skipped event for an order from an
            // order_id alone — the exact id from THIS response is the only
            // sound way Proof-of-Delivery evidence can ever attach to one
            // specific exception attempt rather than an ambiguous one.
            $eventId = Uuid::v4();
            Database::insert('delivery_events', [
                'id' => $eventId,
                'tenant_id' => $tenantId,
                'vehicle_plan_id' => $planId,
                'vehicle_plan_stop_id' => $order['_vehicle_plan_stop_id'],
                'order_id' => $orderId,
                'order_event_seq' => self::nextOrderEventSeq($tenantId, $orderId),
                'event_type' => $eventType,
                'stop_arrival_flag' => null,
                'recorded_by_driver_id' => $driver['id'],
                'recorded_by_user_id' => Auth::id(),
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
                'failure_reason' => $reason,
                'notes' => $notes,
            ]);

            Audit::record(
                'delivery_' . strtolower($eventType), 'order', $orderId,
                'Driver marked order ' . strtolower($eventType) . ($reason !== null ? " ($reason)" : '')
            );

            return self::presentSingleOrderOutcome($orderId, 'DISPATCHED', $eventId);
        });
    }

    // =======================================================================
    // P21 — the Delivered screen: Full Delivery / Partial Delivery / Cancel Delivery
    // =======================================================================
    //
    // One Delivered button opens a screen; nothing is written until the driver confirms the final review. Both new
    // endpoints are scoped exactly like every other /driver write: the plan must be this driver's own DISPATCHED plan
    // (lockOwnedDispatchedPlan) and the order an active member of it (lockActivePlanOrder) — another driver, another
    // tenant or a removed order is the same 404.
    //
    //   FULL      every quantity eligible on THIS attempt is accepted (eligible = min(order remaining, closure-aware;
    //             this trip's remaining load)) — never quantities of another plan, already delivered, or closed.
    //   PARTIAL   the driver enters what the customer accepts per product; the rest of this attempt's eligible
    //             quantity is "not accepted this attempt" (automatically). Needs some of each, and a reason.
    //   CANCELLED this attempt only: zero accepted, all eligible quantity not accepted (goods stay on the vehicle and
    //             are marked pending return exactly like any rejected quantity), a reason, and NO payment. The order
    //             itself is never cancelled — the office decides redelivery or closure in Delivery Reconciliation.
    //
    // The quantities are written by the existing writeQuantityAwareDelivery() (same caps, same stock/financial rules,
    // same PENDING_RETURN marking); the payment choice by DeliveryCollectionService, inside the SAME transaction.

    public const DELIVERY_OUTCOMES = ['FULL', 'PARTIAL', 'CANCELLED'];

    /** Mirrors apps/web/src/lib/deliveryReasons.ts — stored as each not-accepted line's rejection_reason text. */
    private const FAILURE_REASON_LABELS = [
        'SHOP_CLOSED' => 'Shop closed', 'CUSTOMER_UNAVAILABLE' => 'Customer unavailable', 'CUSTOMER_REFUSED' => 'Customer refused',
        'ADDRESS_NOT_FOUND' => 'Address not found', 'GOODS_DAMAGED' => 'Goods damaged',
        'RESCHEDULE_REQUESTED' => 'Reschedule requested', 'OTHER' => 'Other',
    ];

    /**
     * POST /driver/vehicle-plans/{id}/orders/{orderId}/delivery-quote — read-only. The server's own figures for the
     * quantities the driver is about to confirm: per-product rate/discount/GST and accepted/not-accepted value, and the
     * money position (what is due now for the goods delivered, what is already paid, the invoice balance). Runs under
     * the same plan/order locks as a submit and writes nothing.
     */
    public static function deliveryQuote(string $planId, string $orderId, array $payload): array
    {
        $outcome = self::assertOutcome($payload['outcome'] ?? null);
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $orderId, $payload, $outcome, $driver, $tenantId): array {
            $plan = self::lockOwnedDispatchedPlan($planId, $driver['id'], $tenantId);
            $order = self::lockActivePlanOrder($planId, $orderId, $tenantId);
            self::assertActionableForCompletion($order);

            $lines = self::eligibilityForOrder($planId, $order, $tenantId);
            $resolved = self::resolveOutcomeQuantities($outcome, $lines, $payload['items'] ?? null, false);

            $quote = self::buildDeliveryQuote($tenantId, $order, $plan, $lines, $resolved, $outcome);
            unset($quote['_exact']);

            // P21 — for the payment screen, both resolved here from the session (never from the request):
            //   upi               — THIS tenant's business UPI details (or configured=false), shown as a payment QR;
            //   responsiblePerson — the logged-in driver, the person the collection is attributed to. It is the same
            //                       identity complete-delivery records (delivery_collections.recorded_by_user_id/
            //                       driver_id, payments.received_by_id, audit_logs.user_id).
            $quote['upi'] = $outcome === 'CANCELLED' ? null : PaymentSettings::forTenant($tenantId);
            $quote['responsiblePerson'] = self::responsiblePerson($driver);

            return $quote;
        });
    }

    /**
     * POST /driver/vehicle-plans/{id}/orders/{orderId}/complete-delivery — the driver's confirmed final review.
     * Delivery quantities + payment choice commit together or not at all. Idempotent on `idempotencyKey` (a retry,
     * double tap or refresh-resubmit of the same review returns the original result); a reused key with different
     * content is refused. If quantities or amounts changed since the driver reviewed them (another attempt, an office
     * closure, a payment recorded meanwhile) the submit is refused with "review again" — never silently adjusted.
     */
    public static function completeDelivery(string $planId, string $orderId, string $idempotencyKey, array $payload): array
    {
        $outcome = self::assertOutcome($payload['outcome'] ?? null);
        $canonical = self::canonicalCompletionPayload($outcome, $payload);

        for ($attempt = 1; $attempt <= self::DELIVERY_MAX_ATTEMPTS; $attempt++) {
            try {
                return self::attemptCompleteDelivery($planId, $orderId, $idempotencyKey, $outcome, $canonical, $payload);
            } catch (\PDOException $e) {
                if (!self::isTransientDeadlock($e)) {
                    throw $e;
                }
                if ($attempt === self::DELIVERY_MAX_ATTEMPTS) {
                    throw HttpException::conflict('Could not record delivery because of a temporary database conflict. Please try again.');
                }
                usleep(50_000 * $attempt);
            }
        }

        throw HttpException::conflict('Could not record delivery because of a temporary database conflict. Please try again.');
    }

    private static function attemptCompleteDelivery(string $planId, string $orderId, string $idempotencyKey, string $outcome, array $canonical, array $payload): array
    {
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $orderId, $idempotencyKey, $outcome, $canonical, $payload, $driver, $tenantId): array {
            $plan = self::lockOwnedDispatchedPlan($planId, $driver['id'], $tenantId);
            $order = self::lockActivePlanOrder($planId, $orderId, $tenantId);

            $fingerprint = self::buildFingerprint(['action' => 'complete-delivery', 'orderId' => $orderId] + $canonical);
            $existing = self::findIdempotentEvent($tenantId, $idempotencyKey);
            if ($existing !== null) {
                self::assertFingerprintMatches($existing, $fingerprint);

                return self::presentCompletion($planId, $orderId, (string) $existing['id']);
            }

            self::assertActionableForCompletion($order);

            $lines = self::eligibilityForOrder($planId, $order, $tenantId);
            $resolved = self::resolveOutcomeQuantities($outcome, $lines, $payload['items'] ?? null, true);
            $quote = self::buildDeliveryQuote($tenantId, $order, $plan, $lines, $resolved, $outcome);

            $payment = null;
            if ($outcome !== 'CANCELLED') {
                $collectible = $quote['_exact']['collectibleNow'];
                if (Money::compare(Money::money((string) $canonical['reviewedCollectibleAmount']), $collectible) !== 0) {
                    throw HttpException::conflict('The amount due changed since you reviewed it (now ' . $collectible
                        . '). Please go back and review the delivery again.');
                }
                $payment = DeliveryCollectionService::assertPayment($canonical['payment'], $collectible);
            }

            $reasonLabel = $canonical['reason'] !== null ? (self::FAILURE_REASON_LABELS[$canonical['reason']] ?? $canonical['reason']) : null;
            $writeItems = [];
            foreach ($lines as $line) {
                $r = $resolved[$line['orderItemId']] ?? null;
                if ($r === null || (Money::isZero($r['accepted']) && Money::isZero($r['unaccepted']))) {
                    continue;
                }
                $writeItems[] = [
                    'orderItemId' => $line['orderItemId'],
                    'deliveredQty' => Money::weight($r['accepted']),
                    'rejectedQty' => Money::weight($r['unaccepted']),
                    'reason' => Money::isZero($r['unaccepted']) ? null : $reasonLabel,
                ];
            }
            usort($writeItems, static fn (array $a, array $b): int => $a['orderItemId'] <=> $b['orderItemId']);

            $result = self::writeQuantityAwareDelivery(
                $planId, $orderId, $idempotencyKey, $fingerprint, $writeItems, $canonical['notes'], $canonical, $order, $driver, $tenantId,
                (string) $order['status'],
                [
                    'delivery_outcome' => $outcome,
                    'delivery_outcome_reason' => $canonical['reason'],
                    // A cancelled attempt IS a failed attempt to every existing reader (badges, reconciliation,
                    // exception evidence) — it carries the reason there too, exactly like the old Failed button.
                    'failure_reason' => $outcome === 'CANCELLED' ? $canonical['reason'] : null,
                ]
            );
            $eventId = (string) $result['eventId'];

            // 2026-12-14 (doc review point 6) — a Cancel Delivery on an order still DISPATCHED used to leave it
            // DISPATCHED (a zero-accepted attempt is written as FAILED, which never moves the status). Yet every
            // office follow-up for goods that came back on the vehicle — Release for re-plan and Close remaining
            // quantity in Delivery Reconciliation — requires OUT_FOR_DELIVERY, so the order was stuck. A
            // PARTIAL attempt already makes this same move (writeQuantityAwareDelivery()); a CANCELLED attempt is
            // the same situation with zero accepted, so it now moves the same way. Same transition machinery,
            // same history row; stock, invoice and money are untouched. Only this Delivered-screen path changes —
            // the retired Failed/Skip endpoints keep their old behaviour.
            if ($outcome === 'CANCELLED' && $order['status'] === 'DISPATCHED') {
                OrderService::transition($orderId, 'OUT_FOR_DELIVERY', null);
            }

            if ($payment !== null) {
                DeliveryCollectionService::record($tenantId, $order, $planId, $eventId, $driver, (string) $plan['plan_number'],
                    $idempotencyKey, $payment, [
                        'accepted' => $quote['_exact']['acceptedValue'],
                        'unaccepted' => $quote['_exact']['unacceptedValue'],
                        'deliveredToDate' => $quote['_exact']['deliveredValueToDate'],
                        'collectible' => $quote['_exact']['collectibleNow'],
                        'outstandingBefore' => $quote['_exact']['invoiceOutstanding'],
                    ], $canonical['notes']);
            }

            Audit::record('delivery_outcome', 'order', $orderId, 'Driver confirmed ' . strtolower($outcome) . ' delivery'
                . ($canonical['reason'] !== null ? ' (' . $canonical['reason'] . ')' : ''));

            return self::presentCompletion($planId, $orderId, $eventId);
        });
    }

    /** @return array{userId:string,driverId:string,name:string} */
    private static function responsiblePerson(array $driver): array
    {
        $userName = Database::scalar('SELECT name FROM users WHERE id = :id AND tenant_id = :t', ['id' => Auth::id(), 't' => Auth::tenantId()]);
        $name = trim((string) ($driver['name'] ?? '')) !== '' ? (string) $driver['name'] : (string) ($userName ?? 'Driver');

        return ['userId' => (string) Auth::id(), 'driverId' => (string) $driver['id'], 'name' => $name];
    }

    private static function assertOutcome(mixed $outcome): string
    {
        $outcome = is_string($outcome) ? strtoupper(trim($outcome)) : '';
        if (!in_array($outcome, self::DELIVERY_OUTCOMES, true)) {
            throw HttpException::validation(['outcome' => ['Choose Full Delivery, Partial Delivery or Cancel Delivery.']]);
        }

        return $outcome;
    }

    /** Only an order still out for delivery can be completed from the Delivered screen. */
    private static function assertActionableForCompletion(array $order): void
    {
        if ($order['status'] === 'DELIVERED') {
            throw HttpException::conflict('This order is already fully delivered.');
        }
        if (!in_array($order['status'], ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
            throw HttpException::conflict('This order is ' . strtolower(str_replace('_', ' ', (string) $order['status'])) . ' and cannot be delivered.');
        }
    }

    /**
     * Validated, canonical copy of everything that defines one submission — the idempotency fingerprint is built from
     * exactly this (never from raw client formatting), and the transaction reads only this.
     *
     * @return array<string,mixed>
     */
    private static function canonicalCompletionPayload(string $outcome, array $payload): array
    {
        $text = static function (mixed $v, int $max): ?string {
            $v = is_string($v) ? trim($v) : '';

            return $v === '' ? null : mb_substr($v, 0, $max);
        };

        $reason = $text($payload['reason'] ?? null, 50);
        $notes = $text($payload['notes'] ?? null, 500);
        if ($outcome === 'FULL') {
            if ($reason !== null) {
                throw HttpException::validation(['reason' => ['A full delivery has no reason.']]);
            }
        } else {
            if ($reason === null) {
                throw HttpException::validation(['reason' => [$outcome === 'PARTIAL'
                    ? 'Choose why part of the order was not accepted.'
                    : 'Choose why this delivery is being cancelled.']]);
            }
            self::assertValidReason($reason);
            if ($reason === 'OTHER' && $notes === null) {
                throw HttpException::validation(['notes' => ['Please write a short note explaining the reason.']]);
            }
        }

        $items = $payload['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw HttpException::validation(['items' => ['The products and quantities you reviewed are missing. Please go back and review again.']]);
        }
        $canonicalItems = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['orderItemId'] ?? null) || $item['orderItemId'] === '') {
                throw HttpException::validation(['items' => ['Each product must include its orderItemId.']]);
            }
            foreach (['acceptedQty', 'unacceptedQty'] as $k) {
                $raw = $item[$k] ?? null;
                if (!is_numeric($raw) || preg_match('/^\d+(\.\d+)?$/', trim((string) $raw)) !== 1) {
                    throw HttpException::validation(['items' => ['Quantities must be numbers of 0 or more.']]);
                }
            }
            $canonicalItems[$item['orderItemId']] = [
                'orderItemId' => $item['orderItemId'],
                'acceptedQty' => Money::weight(trim((string) $item['acceptedQty'])),
                'unacceptedQty' => Money::weight(trim((string) $item['unacceptedQty'])),
            ];
        }
        if (count($canonicalItems) !== count($items)) {
            throw HttpException::validation(['items' => ['A product is listed twice.']]);
        }
        ksort($canonicalItems);

        $flag = static fn (string $k): bool => filter_var($payload[$k] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($outcome === 'CANCELLED') {
            if ($flag('photoExceptionFlag') || $flag('signatureExceptionFlag')) {
                throw HttpException::validation(['outcome' => ['A cancelled delivery has no proof-of-delivery exceptions.']]);
            }
            if (($payload['payment'] ?? null) !== null) {
                throw HttpException::validation(['payment' => ['No payment is collected when a delivery is cancelled.']]);
            }
        } else {
            self::assertExceptionPayloadValid($payload);
            $reviewed = $payload['reviewedCollectibleAmount'] ?? null;
            if (!is_numeric($reviewed)) {
                throw HttpException::validation(['reviewedCollectibleAmount' => ['The amount due you reviewed is missing. Please review again.']]);
            }
        }

        $payment = null;
        if ($outcome !== 'CANCELLED' && is_array($payload['payment'] ?? null)) {
            $p = $payload['payment'];
            $payment = [
                'method' => is_string($p['method'] ?? null) ? strtoupper(trim($p['method'])) : null,
                // Kept as sent (trimmed): DeliveryCollectionService::assertPayment() refuses more than 2 decimals rather
                // than this silently rounding it.
                'amount' => is_scalar($p['amount'] ?? null) ? trim((string) $p['amount']) : null,
                'reference' => $text($p['reference'] ?? null, 120),
                'chequeBank' => $text($p['chequeBank'] ?? null, 120),
                'chequeDate' => $text($p['chequeDate'] ?? null, 10),
            ];
        }

        return [
            'outcome' => $outcome,
            'reason' => $reason,
            'notes' => $notes,
            'items' => array_values($canonicalItems),
            'payment' => $payment,
            'reviewedCollectibleAmount' => $outcome === 'CANCELLED' ? null : Money::money((string) $payload['reviewedCollectibleAmount']),
            'recipientName' => $text($payload['recipientName'] ?? null, 160),
            'photoExceptionFlag' => $outcome === 'CANCELLED' ? false : $flag('photoExceptionFlag'),
            'photoExceptionReason' => $outcome === 'CANCELLED' ? null : $text($payload['photoExceptionReason'] ?? null, 200),
            'signatureExceptionFlag' => $outcome === 'CANCELLED' ? false : $flag('signatureExceptionFlag'),
            'signatureExceptionReason' => $outcome === 'CANCELLED' ? null : $text($payload['signatureExceptionReason'] ?? null, 200),
        ];
    }

    /**
     * Every line of the order with what THIS attempt may action: eligible = min(order remaining — closure-aware, the
     * same DeliveryItemProgressService primitive the write path uses; this trip's planned load minus what this trip
     * already delivered/rejected). Read under the order lock, so it is exactly what writeQuantityAwareDelivery() will
     * re-check a moment later.
     *
     * @return list<array<string,mixed>>
     */
    private static function eligibilityForOrder(string $planId, array $order, string $tenantId): array
    {
        $orderItems = Database::select(
            'SELECT oi.id, oi.product_name, oi.sku, oi.unit_code, oi.quantity, oi.unit_price, oi.discount_percent,
                    oi.tax_rate, oi.line_total, oi.is_free_item,
                    (SELECT MIN(u.decimal_places) FROM units u
                      WHERE u.tenant_id = :t AND u.code = oi.unit_code AND u.deleted_at IS NULL) AS decimal_places
               FROM order_items oi
              WHERE oi.order_id = :o
              ORDER BY oi.product_name ASC, oi.id ASC',
            ['t' => $tenantId, 'o' => $order['id']]
        );
        $ids = array_column($orderItems, 'id');
        $global = DeliveryItemProgressService::forOrderItems($ids, $tenantId);

        $membershipId = (string) $order['_vehicle_plan_order_id'];
        $trip = self::tripPlannedForMembership($membershipId, $tenantId, array_map(
            static fn (array $oi): array => ['id' => $oi['id'], 'quantity' => (string) $oi['quantity']], $orderItems
        ));
        if (!$trip['snapshotBacked']) {
            self::assertNotCorruptReplanMembership($membershipId, (string) $order['id'], (string) $order['status'], $tenantId);
        }
        $tripProgress = self::tripProgressForItems($planId, $tenantId, $ids);

        $lines = [];
        foreach ($orderItems as $oi) {
            $id = $oi['id'];
            $globalRemaining = $global[$id]['remainingQty'] ?? '0';
            $planned = $trip['plannedByItemId'][$id] ?? '0';
            $consumed = Money::add($tripProgress[$id]['delivered'] ?? '0', $tripProgress[$id]['rejected'] ?? '0');
            $tripRemaining = Money::compare($planned, $consumed) > 0 ? Money::sub($planned, $consumed) : '0';
            $eligible = Money::compare($globalRemaining, $tripRemaining) < 0 ? $globalRemaining : $tripRemaining;
            if (Money::compare($eligible, '0') < 0) {
                $eligible = '0';
            }

            $lines[] = [
                'orderItemId' => $id,
                'productName' => $oi['product_name'],
                'sku' => $oi['sku'],
                'unit' => $oi['unit_code'],
                'unitDecimals' => $oi['decimal_places'] === null ? 3 : max(0, min(3, (int) $oi['decimal_places'])),
                'orderedQty' => Money::weight((string) $oi['quantity']),
                'deliveredQty' => Money::weight((string) ($global[$id]['deliveredQty'] ?? '0')),
                'closedQty' => Money::weight((string) ($global[$id]['activeClosedQty'] ?? '0')),
                'thisTripPlannedQty' => Money::weight($planned),
                'eligibleQty' => Money::weight($eligible),
                'unitPrice' => Money::money((string) $oi['unit_price']),
                'discountPercent' => (string) $oi['discount_percent'],
                'taxRate' => (string) $oi['tax_rate'],
                'lineTotal' => Money::money((string) $oi['line_total']),
                'isFreeItem' => (int) $oi['is_free_item'] === 1,
            ];
        }

        return $lines;
    }

    /**
     * accepted / not-accepted quantity per eligible line for the chosen outcome. For FULL and CANCELLED the server
     * decides the quantities itself (all eligible, or none); for PARTIAL the driver's accepted quantity is validated
     * and the not-accepted part is calculated. With $strict (a submit), the quantities the driver reviewed must equal
     * what the server calculates NOW — a change in between is refused, never silently applied.
     *
     * @param list<array<string,mixed>> $lines
     * @return array<string,array{accepted:string,unaccepted:string}>
     */
    private static function resolveOutcomeQuantities(string $outcome, array $lines, mixed $submitted, bool $strict): array
    {
        $eligibleLines = array_values(array_filter($lines, static fn (array $l): bool => Money::compare($l['eligibleQty'], '0') > 0));
        if ($eligibleLines === []) {
            throw HttpException::conflict('Nothing is left to deliver for this order on this trip. The office will follow up on any remaining quantity.');
        }

        $byId = [];
        if (is_array($submitted)) {
            foreach ($submitted as $item) {
                if (is_array($item) && is_string($item['orderItemId'] ?? null)) {
                    $byId[$item['orderItemId']] = $item;
                }
            }
        }
        $stale = static fn () => HttpException::conflict('The quantities for this delivery changed since you reviewed them. Please go back and review again.');

        $known = array_column($lines, null, 'orderItemId');
        foreach ($byId as $id => $item) {
            if (!isset($known[$id])) {
                throw HttpException::businessRule('items', 'A product in this request does not belong to this order.');
            }
        }

        $out = [];
        $sumAccepted = '0';
        $sumUnaccepted = '0';
        foreach ($eligibleLines as $line) {
            $id = $line['orderItemId'];
            $eligible = $line['eligibleQty'];
            $sent = $byId[$id] ?? null;

            if ($outcome === 'FULL' || $outcome === 'CANCELLED') {
                $accepted = $outcome === 'FULL' ? $eligible : '0.000';
                $unaccepted = $outcome === 'FULL' ? '0.000' : $eligible;
                if ($strict && ($sent === null
                    || Money::compare(Money::weight((string) $sent['acceptedQty']), $accepted) !== 0
                    || Money::compare(Money::weight((string) $sent['unacceptedQty']), $unaccepted) !== 0)) {
                    throw $stale();
                }
            } else {
                if ($sent === null || !is_numeric($sent['acceptedQty'] ?? null)
                    || preg_match('/^\d+(\.\d+)?$/', trim((string) $sent['acceptedQty'])) !== 1) {
                    throw HttpException::validation(['items' => ['Enter the quantity accepted for ' . $line['productName'] . ' (0 or more).']]);
                }
                $raw = trim((string) $sent['acceptedQty']);
                $decimals = str_contains($raw, '.') ? strlen(rtrim(substr($raw, strpos($raw, '.') + 1), '0')) : 0;
                if ($decimals > $line['unitDecimals']) {
                    throw HttpException::validation(['items' => [$line['productName'] . ' is sold in ' . $line['unit']
                        . ($line['unitDecimals'] === 0 ? ' — whole numbers only.' : ' — at most ' . $line['unitDecimals'] . ' decimal places.')]]);
                }
                $accepted = Money::weight($raw);
                if (Money::compare($accepted, $eligible) > 0) {
                    throw HttpException::businessRule('items', 'Accepted quantity for ' . $line['productName'] . ' cannot be more than '
                        . rtrim(rtrim($eligible, '0'), '.') . ' ' . $line['unit'] . ' on this delivery.');
                }
                $unaccepted = Money::weight(Money::sub($eligible, $accepted));
                if ($strict && Money::compare(Money::weight((string) ($sent['unacceptedQty'] ?? '-1')), $unaccepted) !== 0) {
                    throw $stale();
                }
            }

            $out[$id] = ['accepted' => $accepted, 'unaccepted' => $unaccepted];
            $sumAccepted = Money::add($sumAccepted, $accepted);
            $sumUnaccepted = Money::add($sumUnaccepted, $unaccepted);
        }

        if ($strict) {
            foreach ($byId as $id => $item) {
                if (!isset($out[$id]) && (!Money::isZero(Money::weight((string) ($item['acceptedQty'] ?? '0')))
                    || !Money::isZero(Money::weight((string) ($item['unacceptedQty'] ?? '0'))))) {
                    throw $stale();
                }
            }
        }

        if ($outcome === 'PARTIAL') {
            if (Money::isZero($sumAccepted)) {
                throw HttpException::businessRule('items', 'Nothing was accepted. Go back and choose Cancel Delivery instead.');
            }
            if (Money::isZero($sumUnaccepted)) {
                throw HttpException::businessRule('items', 'Everything was accepted. Go back and choose Full Delivery instead.');
            }
        }

        return $out;
    }

    /**
     * The quote shown on the summary/review screens, and the exact figures a submit records. `_exact` (decimal
     * strings) is internal and stripped from the response.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<string,array{accepted:string,unaccepted:string}> $resolved
     */
    private static function buildDeliveryQuote(string $tenantId, array $order, array $plan, array $lines, array $resolved, string $outcome): array
    {
        $acceptedValue = '0';
        $unacceptedValue = '0';
        $acceptedQty = '0';
        $unacceptedQty = '0';
        $positionLines = [];
        $fullyAfter = true;
        $outLines = [];

        foreach ($lines as $line) {
            $r = $resolved[$line['orderItemId']] ?? ['accepted' => '0', 'unaccepted' => '0'];
            $before = $line['deliveredQty'];
            $after = Money::add($before, $r['accepted']);
            $lineAccepted = Money::sub(
                OrderService::proratedLineValue($line['lineTotal'], $after, $line['orderedQty']),
                OrderService::proratedLineValue($line['lineTotal'], $before, $line['orderedQty'])
            );
            $lineUnaccepted = Money::sub(
                OrderService::proratedLineValue($line['lineTotal'], Money::add($after, $r['unaccepted']), $line['orderedQty']),
                OrderService::proratedLineValue($line['lineTotal'], $after, $line['orderedQty'])
            );
            $acceptedValue = Money::add($acceptedValue, $lineAccepted);
            $unacceptedValue = Money::add($unacceptedValue, $lineUnaccepted);
            $acceptedQty = Money::add($acceptedQty, $r['accepted']);
            $unacceptedQty = Money::add($unacceptedQty, $r['unaccepted']);
            if (Money::compare($after, $line['orderedQty']) < 0) {
                $fullyAfter = false;
            }
            $positionLines[] = ['lineTotal' => $line['lineTotal'], 'orderedQty' => $line['orderedQty'], 'deliveredQty' => $after];

            $outLines[] = [
                'orderItemId' => $line['orderItemId'],
                'productName' => $line['productName'],
                'sku' => $line['sku'],
                'unit' => $line['unit'],
                'unitDecimals' => $line['unitDecimals'],
                'orderedQty' => Money::toFloat($line['orderedQty']),
                'previouslyDeliveredQty' => Money::toFloat($line['deliveredQty']),
                'closedQty' => Money::toFloat($line['closedQty']),
                'thisTripPlannedQty' => Money::toFloat($line['thisTripPlannedQty']),
                'eligibleQty' => Money::toFloat($line['eligibleQty']),
                'unitPrice' => Money::toFloat($line['unitPrice']),
                'discountPercent' => (float) $line['discountPercent'],
                'taxRate' => (float) $line['taxRate'],
                'lineTotal' => Money::toFloat($line['lineTotal']),
                'isFreeItem' => $line['isFreeItem'],
                'acceptedQty' => Money::toFloat($r['accepted']),
                'unacceptedQty' => Money::toFloat($r['unaccepted']),
                'acceptedValue' => Money::toFloat(Money::money($lineAccepted)),
                'unacceptedValue' => Money::toFloat(Money::money($lineUnaccepted)),
            ];
        }

        $position = DeliveryCollectionService::position($tenantId, $order, $positionLines, $fullyAfter);

        $stop = Database::selectOne(
            'SELECT retailer_name, retailer_code FROM vehicle_plan_stops WHERE id = :s',
            ['s' => $order['_vehicle_plan_stop_id']]
        );

        $exact = [
            'acceptedValue' => Money::money($acceptedValue),
            'unacceptedValue' => Money::money($unacceptedValue),
            'deliveredValueToDate' => $position['deliveredValueToDate'],
            'collectibleNow' => $outcome === 'CANCELLED' ? '0.00' : $position['collectibleNow'],
            'invoiceOutstanding' => $position['invoiceOutstanding'],
        ];

        $money = [];
        foreach ($position as $k => $v) {
            $money[$k] = is_string($v) && is_numeric($v) ? Money::toFloat($v) : $v;
        }
        $money['collectibleNow'] = Money::toFloat($exact['collectibleNow']);

        return [
            'orderId' => $order['id'],
            'orderNumber' => $order['order_number'],
            'planNumber' => $plan['plan_number'],
            'retailer' => ['name' => $stop['retailer_name'] ?? null, 'code' => $stop['retailer_code'] ?? null],
            'outcome' => $outcome,
            'lines' => $outLines,
            'totals' => [
                'acceptedQty' => Money::toFloat($acceptedQty),
                'unacceptedQty' => Money::toFloat($unacceptedQty),
                'acceptedValue' => Money::toFloat($exact['acceptedValue']),
                'unacceptedValue' => Money::toFloat($exact['unacceptedValue']),
            ],
            'money' => $money,
            'paymentAllowed' => $outcome !== 'CANCELLED',
            'fullyDeliveredAfter' => $fullyAfter,
            '_exact' => $exact,
        ];
    }

    /** The response of a (new or replayed) completion: the usual quantity-aware outcome + outcome/collection. */
    private static function presentCompletion(string $planId, string $orderId, string $eventId): array
    {
        $base = self::presentQuantityAwareOutcome($planId, $orderId, 'DISPATCHED', $eventId);
        $event = Database::selectOne(
            'SELECT event_type, delivery_outcome, delivery_outcome_reason FROM delivery_events WHERE id = :id',
            ['id' => $eventId]
        );
        $collection = Database::selectOne(
            'SELECT dc.*, NULL AS resolved_by_name, COALESCE(d.name, ru.name) AS responsible_name,
                    pay.reversed_at AS payment_reversed_at, pay.reversal_reason AS payment_reversal_reason
               FROM delivery_collections dc
               LEFT JOIN payments pay ON pay.id = dc.payment_id
               LEFT JOIN drivers d ON d.id = dc.driver_id
               LEFT JOIN users ru ON ru.id = dc.recorded_by_user_id
              WHERE dc.delivery_event_id = :e',
            ['e' => $eventId]
        );

        $base['eventType'] = $event['event_type'] ?? null;
        $base['outcome'] = $event['delivery_outcome'] ?? null;
        $base['outcomeReason'] = $event['delivery_outcome_reason'] ?? null;
        $base['collection'] = $collection === null ? null : DeliveryCollectionService::presentCollection($collection);

        return $base;
    }

    // ---- Phase 6B shared write-path helpers --------------------------------

    /**
     * 2026-09-27 — the order's next event sequence number (1, 2, 3 …), the authoritative "what happened last" for an
     * order. created_at is only millisecond-precise, so two attempts recorded in the same millisecond used to be
     * ordered by a random UUID — stable, but not necessarily the attempt that actually happened last. Every caller runs
     * inside the transaction that already holds this order's row lock (and the plan lock before it), so attempts on
     * one order are serialized and MAX()+1 reflects their real order; uq_delivery_events_order_seq backstops it.
     * Historical rows keep NULL (their created_at values are all distinct and already order them).
     */
    private static function nextOrderEventSeq(string $tenantId, string $orderId): int
    {
        return (int) Database::scalar(
            'SELECT COALESCE(MAX(order_event_seq), 0) + 1 FROM delivery_events WHERE tenant_id = :t AND order_id = :o',
            ['t' => $tenantId, 'o' => $orderId]
        );
    }

    /**
     * Locks and validates the plan in ONE step: wrong tenant, wrong
     * driver, nonexistent, and soft-deleted are all the same
     * indistinguishable 404 (mirrors planDetail()'s own read-side rule —
     * see that method's doc comment for why). A real plan the driver does
     * own but that is not DISPATCHED is a different, more specific 409 —
     * safe to reveal precisely to the plan's own driver, unlike identity
     * information about a plan that isn't theirs at all.
     *
     * FOR UPDATE locked (Database::lockRow()) — this is always the FIRST
     * lock any Phase 6B write takes, mirroring VehiclePlanService::
     * attemptDispatch()'s own plan-row-first order. Two concurrent
     * delivery actions against the SAME plan (even for different stops/
     * orders) therefore serialize on this lock rather than racing.
     */
    private static function lockOwnedDispatchedPlan(string $planId, string $driverId, string $tenantId): array
    {
        $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);

        if ($plan === null || $plan['deleted_at'] !== null || $plan['driver_id'] !== $driverId) {
            throw HttpException::notFound('Vehicle plan');
        }

        if ($plan['status'] !== 'DISPATCHED') {
            throw HttpException::conflict(
                'This plan is ' . strtolower($plan['status']) . ' — delivery actions are only available once it is dispatched.'
            );
        }

        return $plan;
    }

    /** The stop must belong to THIS plan — never merely exist somewhere. */
    private static function findPlanStop(string $planId, string $stopId): array
    {
        $stop = Database::selectOne(
            'SELECT * FROM vehicle_plan_stops WHERE id = :id AND vehicle_plan_id = :p',
            ['id' => $stopId, 'p' => $planId]
        );

        if ($stop === null) {
            throw HttpException::notFound('Delivery stop');
        }

        return $stop;
    }

    /**
     * The order must be an ACTIVE (removed_at IS NULL) member of THIS
     * plan — a released order must be exactly as unreachable to Driver
     * write actions as it already is to the Admin side. Locks the orders
     * row itself (Database::lockRow(), the identical primitive
     * OrderService::transition() uses internally) so a concurrent action
     * on the SAME order — another delivery attempt, or an Admin using the
     * generic status endpoint — serializes correctly.
     *
     * Vehicle Planning Phase 7E3F — additionally requires
     * `active_order_id = order_id`, not merely `removed_at IS NULL`:
     * operational write ownership, not just historical visibility, mirroring
     * the Admin side's own three-state membership rule (Phase 7E3A). Proven
     * a no-op for every currently-reachable state (a RELEASED_POST_COMPLETION
     * row — removed_at NULL, active_order_id NULL — only ever exists on a
     * COMPLETED source plan, which lockOwnedDispatchedPlan() already refuses
     * before this method ever runs), so this is pure defense-in-depth, not a
     * behavior change for any real scenario.
     *
     * Returns the locked order row with two extra, non-orders-table keys:
     * `_vehicle_plan_stop_id` (unchanged, for the caller's own
     * delivery_events insert) and `_vehicle_plan_order_id` (Phase 7E3F —
     * the membership id, threaded through from this SAME query rather than
     * a second lookup, for the trip-cap helpers below).
     */
    private static function lockActivePlanOrder(string $planId, string $orderId, string $tenantId): array
    {
        $membership = Database::selectOne(
            'SELECT id, vehicle_plan_stop_id FROM vehicle_plan_orders
              WHERE vehicle_plan_id = :p AND order_id = :o AND removed_at IS NULL AND active_order_id = :o2',
            ['p' => $planId, 'o' => $orderId, 'o2' => $orderId]
        );

        if ($membership === null) {
            throw HttpException::notFound('Order');
        }

        if ($membership['vehicle_plan_stop_id'] === null) {
            // Should not happen in practice — every order added to a plan
            // is grouped into a stop by VehiclePlanService::addOrderToPlan()
            // — but delivery_events.vehicle_plan_stop_id is NOT NULL, so
            // this is refused clearly rather than surfacing a raw DB error.
            throw HttpException::conflict('This order has no delivery stop assigned and cannot be actioned.');
        }

        $order = Database::lockRow('orders', $orderId, $tenantId);
        if ($order === null) {
            throw HttpException::notFound('Order');
        }

        $order['_vehicle_plan_stop_id'] = $membership['vehicle_plan_stop_id'];
        $order['_vehicle_plan_order_id'] = $membership['id'];

        return $order;
    }

    /**
     * A canonical, order-independent fingerprint of "this exact logical
     * request" — ksort() first so key order in the caller's array never
     * changes the hash. Used only to tell a genuine retry (same key, same
     * fingerprint — return the original result) apart from a key reused
     * for a materially different request (same key, different fingerprint
     * — reject as a conflict); never treated as encryption or a security
     * boundary of its own.
     */
    private static function buildFingerprint(array $payload): string
    {
        ksort($payload);

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private static function findIdempotentEvent(string $tenantId, string $idempotencyKey): ?array
    {
        return Database::selectOne(
            'SELECT * FROM delivery_events WHERE tenant_id = :t AND idempotency_key = :k',
            ['t' => $tenantId, 'k' => $idempotencyKey]
        );
    }

    private static function assertFingerprintMatches(array $existingEvent, string $fingerprint): void
    {
        if (!hash_equals($existingEvent['request_fingerprint'], $fingerprint)) {
            throw HttpException::conflict('This idempotency key was already used for a different request.');
        }
    }

    /**
     * The single-order result shape every Phase 6B write action returns —
     * re-reads fresh (within the same still-open transaction, so this sees
     * the just-committed-in-this-transaction write) rather than trying to
     * assemble the answer from in-memory state, so it can never drift from
     * what presentDeliveryOrder() would show on the very next GET.
     * Deliberately NOT presentDeliveryOrder() itself — that one is built
     * for the batch read path ($itemsByOrder/$events maps spanning an
     * entire plan) and forcing a single-order write response through that
     * shape would mean rebuilding those maps for one row.
     *
     * `$eventId` (Vehicle Planning Phase 6E1) is an ADDITIVE field, always
     * passed explicitly by the caller — never re-derived here by querying
     * `delivery_events` for "the latest one". Every call site above passes
     * either the exact id it just inserted, the exact id an idempotency-key
     * match returned, or an explicit `null` for the one case (an
     * already-DELIVERED no-op on a new key) where this request has no
     * exact row of its own to report. This method's own job stays
     * unchanged: presenting whatever id it was given, plus the rest of the
     * existing read-shaped outcome.
     */
    private static function presentSingleOrderOutcome(string $orderId, string $planStatus, ?string $eventId = null): array
    {
        $order = Database::selectOne('SELECT status, delivered_at FROM orders WHERE id = :id', ['id' => $orderId]);
        $latest = Database::selectOne(
            'SELECT event_type, failure_reason, notes, created_at, delivery_outcome, delivery_outcome_reason FROM delivery_events
              WHERE order_id = :o ORDER BY created_at DESC, order_event_seq DESC, id DESC LIMIT 1',
            ['o' => $orderId]
        );

        $status = $order['status'];

        return [
            'orderId' => $orderId,
            'status' => $status,
            'allowedActions' => self::allowedActionsFor($planStatus, $status),
            'deliveredAt' => $order['delivered_at'],
            'eventId' => $eventId,
            'latestEvent' => $latest === null ? null : [
                'type' => $latest['event_type'],
                'occurredAt' => $latest['created_at'],
                'reason' => $latest['failure_reason'],
                'notes' => $latest['notes'],
                'outcome' => $latest['delivery_outcome'] ?? null,
                'outcomeReason' => $latest['delivery_outcome_reason'] ?? null,
            ],
            'needsReconciliation' => $latest !== null
                && in_array($latest['event_type'], ['FAILED', 'SKIPPED'], true)
                && in_array($status, ['DISPATCHED', 'OUT_FOR_DELIVERY'], true),
        ];
    }

    /**
     * Mirrors VehiclePlanService::isTransientDeadlock() exactly (same two
     * MySQL/MariaDB error codes, same reasoning) — deliberately duplicated
     * rather than extracted to a shared location. VehiclePlanService.php
     * is a protected file this phase; the smallest real refactor would be
     * lifting this to Database.php as a shared public utility, but
     * Database.php is protected too, so that extraction is left for a
     * later, purely mechanical, zero-risk cleanup rather than done now.
     */
    private static function isTransientDeadlock(\PDOException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;

        return $e->getCode() === '40001' || $driverCode === 1213 || $driverCode === 1205;
    }
}
