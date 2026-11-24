<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Presenter;
use App\Support\Clock;
use App\Support\Money;
use App\Support\Uuid;

/**
 * Vehicle Plan business logic — Vehicle Planning Phase 2.
 *
 * Deliberately stops at PLANNED. Nothing here dispatches a plan, deducts
 * stock, raises an invoice, or changes an order's own status — that is
 * OrderService's territory, untouched by this file, and a future phase's
 * job to wire up (looping OrderService::transition() once per member order,
 * inside one transaction, per the Phase 1 design-validation decision).
 *
 * Every write here maintains the same active-assignment invariant approved
 * and hardened in production:
 *   ACTIVE:   removed_at IS NULL,     active_order_id = order_id
 *   RELEASED: removed_at IS NOT NULL, active_order_id IS NULL
 * enforced by both this class (clean, field-targeted errors) and the
 * database itself (uq_vpo_active_order + chk_vpo_active_assignment, the
 * actual concurrency/correctness backstop — see that constraint's own
 * migration comment for why the naive CHECK expression was unsafe).
 */
final class VehiclePlanService
{
    /**
     * Statuses a membership may already hold on a DRAFT/PLANNED plan (classification for Mark Planned / Dispatch). APPROVED
     * stays here only so plans saved before P35 keep their existing behaviour; Dispatch itself still requires PACKED.
     */
    private const ORDER_ELIGIBLE_STATUSES = ['APPROVED', 'PACKED'];

    /**
     * P35 — "Ready for Vehicle Assignment": the one status a NEW assignment may start from. Packing is the last
     * preparation step; DISPATCHED is the vehicle leaving with the plan (stock out, invoice), so it is never a readiness
     * stage. Shared by the eligible-orders list (assignmentCandidateSql) and every save path (addOrderToPlan /
     * assignmentConflicts) so the list and the save can never disagree.
     */
    public const READY_FOR_ASSIGNMENT_STATUS = 'PACKED';

    /** P35 — the most orders one "select every matching order" request returns. */
    public const SELECT_ALL_LIMIT = 500;

    /**
     * P35 — the shared eligibility rule as SQL, for order alias $o. 'ready' = Packed with no active plan assignment (a
     * DRAFT or PLANNED plan reserves its orders from the moment it is saved; active_order_id is the ownership truth, see
     * the class doc). 'replan' = the existing controlled re-plan path (Phase 7E3D): an Out for Delivery order released
     * from a completed trip, never a normal new-plan candidate. Tenant-scoped inside every correlated check.
     */
    public static function assignmentCandidateSql(string $o, string $mode = 'ready'): string
    {
        $noActiveOwner = "NOT EXISTS (SELECT 1 FROM vehicle_plan_orders vpo_a
                          WHERE vpo_a.order_id = $o.id AND vpo_a.tenant_id = $o.tenant_id AND vpo_a.active_order_id = $o.id)";
        if ($mode === 'replan') {
            return "($o.status = 'OUT_FOR_DELIVERY' AND $noActiveOwner AND EXISTS (SELECT 1 FROM vehicle_plan_orders vpo_r
                          WHERE vpo_r.order_id = $o.id AND vpo_r.tenant_id = $o.tenant_id AND vpo_r.released_for_replan_at IS NOT NULL))";
        }

        return "($o.status = '" . self::READY_FOR_ASSIGNMENT_STATUS . "' AND $noActiveOwner)";
    }

    /**
     * P35 — checks EVERY requested order against the shared rule before anything is written, so a save is either
     * complete or refused with the full list of conflicts (never a partial plan). Locks the order rows in id order (the
     * same deterministic order dispatch uses), so two admins saving overlapping selections serialise instead of
     * deadlocking; the database's uq_vpo_active_order stays the final guarantee. Caller must be inside a transaction.
     *
     * @param list<string> $orderIds
     * @return list<array{orderId:string,orderNumber:string,status:string,reason:string,http:int}>
     */
    public static function assignmentConflicts(array $orderIds, string $tenantId, ?string $planId = null): array
    {
        $orderIds = array_values(array_unique($orderIds));
        sort($orderIds, SORT_STRING);
        if ($orderIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($orderIds), '?'));
        $orders = [];
        foreach (Database::select("SELECT * FROM orders WHERE id IN ($in) AND tenant_id = ? ORDER BY id ASC FOR UPDATE",
            array_merge($orderIds, [$tenantId])) as $row) {
            $orders[$row['id']] = $row;
        }
        $owners = [];
        foreach (Database::select(
            "SELECT vpo.order_id, vpo.vehicle_plan_id, vp.plan_number, vp.status FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = ? AND vpo.order_id IN ($in) AND vpo.active_order_id = vpo.order_id",
            array_merge([$tenantId], $orderIds)) as $row) {
            $owners[$row['order_id']] = $row;
        }

        $conflicts = [];
        foreach ($orderIds as $orderId) {
            $order = $orders[$orderId] ?? null;
            if ($order === null || $order['deleted_at'] !== null) {
                // Unknown / another company's id: same 404 as before P35, never a "changed since loaded" conflict.
                throw HttpException::notFound('Order');
            }
            $owner = $owners[$orderId] ?? null;
            if ($owner !== null && $owner['vehicle_plan_id'] === $planId) {
                continue; // already on this plan: a repeat add stays a no-op
            }
            // http keeps the pre-P35 status per kind: 409 owned by another plan, 422 wrong order status.
            $reason = null;
            $http = 422;
            if ($owner !== null) {
                $reason = 'is already assigned to vehicle plan ' . $owner['plan_number'] . ' (' . strtolower((string) $owner['status']) . ')';
                $http = 409;
            } elseif ($order['status'] === 'OUT_FOR_DELIVERY') {
                try {
                    self::assertReplanEligible($tenantId, $orderId, $order);
                } catch (HttpException $e) {
                    $reason = rtrim((string) preg_replace('/^(Order \S+ |Delivery quantity history )/', '', $e->getMessage()), '.');
                    $http = $e->status;
                }
            } elseif ($order['status'] !== self::READY_FOR_ASSIGNMENT_STATUS) {
                $reason = self::notReadyReason((string) $order['status']);
            }
            if ($reason !== null) {
                $conflicts[] = ['orderId' => $orderId, 'orderNumber' => (string) $order['order_number'], 'status' => (string) $order['status'], 'reason' => $reason, 'http' => $http];
            }
        }

        return $conflicts;
    }

    /** P35 — why an order in $status cannot be newly assigned (wording shared by the list check and addOrderToPlan). */
    private static function notReadyReason(string $status): string
    {
        return match ($status) {
            'PENDING', 'APPROVED' => 'is ' . strtolower($status) . ' and not packed yet — only Packed orders are ready for vehicle assignment',
            'DISPATCHED' => 'is already dispatched',
            default => 'is ' . strtolower(str_replace('_', ' ', $status)) . ' and cannot be planned',
        };
    }

    /**
     * P35 — one error listing every conflicting order. Same codes as before P35: 409 CONFLICT if any order is held by
     * another plan (or a re-plan conflict), otherwise 422 BUSINESS_RULE_VIOLATION; details.orderIds stays field-targeted,
     * conflicts / conflictOrderIds are for the screen.
     */
    public static function conflictException(string $lead, array $conflicts): HttpException
    {
        $lines = array_map(static fn (array $c): string => $c['orderNumber'] . ' ' . $c['reason'], $conflicts);
        $status = max(array_map(static fn (array $c): int => (int) ($c['http'] ?? 409), $conflicts));
        $status = $status === 409 ? 409 : 422;

        return new HttpException($status === 409 ? 'CONFLICT' : 'BUSINESS_RULE_VIOLATION', $lead . ' ' . implode('; ', $lines) . '.', $status, [
            'orderIds' => $lines,
            'conflicts' => $lines,
            'conflictOrderIds' => array_column($conflicts, 'orderId'),
        ]);
    }

    /**
     * Bounded retry count for a genuine transient deadlock/lock-wait — see
     * dispatchPlan()'s own doc comment for why this exists and what it does
     * NOT cover (business errors are never retried).
     */
    private const DISPATCH_MAX_ATTEMPTS = 3;

    /**
     * @param array{planDate:string,vehicleId:string,driverId:?string,driverName:?string,driverPhone:?string,primaryRouteId:?string,primaryAreaId:?string,notes:?string,orderIds:list<string>} $data
     */
    public static function create(array $data): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($data, $tenantId): array {
            // P35 — every selected order is re-checked (locked, in id order) before the plan exists: either all are
            // still ready and unassigned, or nothing is saved and the screen gets the full list to resolve. Deliberately
            // the FIRST statement of the transaction: under REPEATABLE READ the read view is taken at the first plain
            // read, so the ownership check inside assignmentConflicts() then sees every assignment committed by
            // whoever held these order locks before us (a second admin saving the same orders gets a clean 409).
            $data['orderIds'] = array_values(array_unique($data['orderIds']));
            $conflicts = self::assignmentConflicts($data['orderIds'], $tenantId);
            if ($conflicts !== []) {
                throw self::conflictException('The plan was not saved. These orders cannot be assigned:', $conflicts);
            }

            $vehicle = self::findUsableVehicle($tenantId, $data['vehicleId']);
            [$driverId, $driverName, $driverPhone] = self::resolveDriverAssignment(
                $tenantId, $data['driverId'] ?? null, $vehicle, $data['driverName'] ?? null, $data['driverPhone'] ?? null
            );
            [$godownId, $dispatchLocationName, $dispatchAddress, $dispatchLatitude, $dispatchLongitude]
                = self::resolveGodownAssignment($tenantId, $data['godownId'] ?? null);

            self::assertRouteAndAreaBelongToTenant($tenantId, $data['primaryRouteId'] ?? null, $data['primaryAreaId'] ?? null);

            $planId = Uuid::v4();
            $planNumber = DocumentNumber::next($tenantId, 'VEHICLE_PLAN', 'VP');

            Database::insert('vehicle_plans', [
                'id' => $planId,
                'tenant_id' => $tenantId,
                'plan_number' => $planNumber,
                'plan_date' => $data['planDate'],
                'vehicle_id' => $vehicle['id'],
                'driver_id' => $driverId,
                'driver_name' => $driverName,
                'driver_phone' => $driverPhone,
                'vehicle_registration_number' => $vehicle['registration_number'],
                'vehicle_type' => $vehicle['vehicle_type'],
                'vehicle_max_weight_kg' => $vehicle['max_weight_kg'],
                'vehicle_max_volume_ltr' => $vehicle['max_volume_ltr'],
                'primary_route_id' => $data['primaryRouteId'] ?? null,
                'primary_area_id' => $data['primaryAreaId'] ?? null,
                'godown_id' => $godownId,
                'dispatch_location_name' => $dispatchLocationName,
                'dispatch_address' => $dispatchAddress,
                'dispatch_latitude' => $dispatchLatitude,
                'dispatch_longitude' => $dispatchLongitude,
                'status' => 'DRAFT',
                'notes' => ($data['notes'] ?? '') !== '' ? $data['notes'] : null,
                'created_by_user_id' => Auth::id(),
            ]);

            // Minimal shape addOrderToPlan() actually needs — the full row
            // isn't loaded again here since nothing else about the plan is
            // read during this loop.
            $planStub = ['id' => $planId, 'tenant_id' => $tenantId, 'plan_number' => $planNumber];

            foreach ($data['orderIds'] as $orderId) {
                self::addOrderToPlan($planStub, $orderId);
            }

            Audit::record('created', 'vehicle_plan', $planId, 'Vehicle plan ' . $planNumber . ' created');

            return self::detail($planId);
        });
    }

    public static function update(string $planId, array $data): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $data, $tenantId): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            self::assertDraft($plan);

            $updates = [];

            if (array_key_exists('planDate', $data)) {
                $updates['plan_date'] = $data['planDate'];
            }
            if (array_key_exists('notes', $data)) {
                $updates['notes'] = $data['notes'] !== '' ? $data['notes'] : null;
            }

            $routeId = array_key_exists('primaryRouteId', $data) ? $data['primaryRouteId'] : $plan['primary_route_id'];
            $areaId = array_key_exists('primaryAreaId', $data) ? $data['primaryAreaId'] : $plan['primary_area_id'];
            if (array_key_exists('primaryRouteId', $data) || array_key_exists('primaryAreaId', $data)) {
                self::assertRouteAndAreaBelongToTenant($tenantId, $routeId, $areaId);
                if (array_key_exists('primaryRouteId', $data)) {
                    $updates['primary_route_id'] = $routeId;
                }
                if (array_key_exists('primaryAreaId', $data)) {
                    $updates['primary_area_id'] = $areaId;
                }
            }

            $driverFieldsSentExplicitly = array_key_exists('driverName', $data) || array_key_exists('driverPhone', $data);

            /*
             * driverId, when the field is present AND actually different
             * from the plan's current value (same "only act on a genuine
             * change" guard the vehicleId block below already uses), is
             * authoritative over free-text driverName/driverPhone: a
             * non-empty new value looks up the Driver Master row and its
             * name/phone WIN, overriding anything else this same request
             * also sent; an explicit null/empty clears the link back to
             * free-text assignment without forcing a name/phone change of
             * its own. driverId absent, OR present but unchanged, leaves
             * the existing link (and name/phone) untouched by this block
             * entirely — critically, re-saving the SAME driverId a form
             * always resends must never re-validate (and potentially
             * reject) an already-assigned driver who has since gone
             * inactive; only a genuine reassignment attempt should.
             */
            $driverMasterWins = false;

            if (array_key_exists('driverId', $data) && $data['driverId'] !== $plan['driver_id']) {
                $newDriverId = $data['driverId'];

                if ($newDriverId !== null && $newDriverId !== '') {
                    $driver = self::findActiveDriver($tenantId, $newDriverId);
                    $updates['driver_id'] = $driver['id'];
                    $updates['driver_name'] = $driver['name'];
                    $updates['driver_phone'] = $driver['phone'];
                    $driverMasterWins = true;
                } else {
                    $updates['driver_id'] = null;
                }
            }

            if (array_key_exists('vehicleId', $data) && $data['vehicleId'] !== $plan['vehicle_id']) {
                $vehicle = self::findUsableVehicle($tenantId, $data['vehicleId']);
                $updates['vehicle_id'] = $vehicle['id'];
                $updates['vehicle_registration_number'] = $vehicle['registration_number'];
                $updates['vehicle_type'] = $vehicle['vehicle_type'];
                $updates['vehicle_max_weight_kg'] = $vehicle['max_weight_kg'];
                $updates['vehicle_max_volume_ltr'] = $vehicle['max_volume_ltr'];

                /*
                 * Refresh the driver from the NEW vehicle's defaults only
                 * when the caller did not also send driver fields in this
                 * same call — an explicit driverName/driverPhone always wins,
                 * so switching vehicles never silently clobbers a trip driver
                 * someone just typed in on the same screen. Skipped entirely
                 * once driverId has already resolved a Driver Master row
                 * above — that assignment is authoritative over a vehicle's
                 * own defaults too.
                 */
                if (!$driverMasterWins && !$driverFieldsSentExplicitly) {
                    [$driverName, $driverPhone] = self::resolveDriver($vehicle, null, null, allowBlank: true);
                    if ($driverName !== '') {
                        $updates['driver_name'] = $driverName;
                    }
                    if ($driverPhone !== '') {
                        $updates['driver_phone'] = $driverPhone;
                    }
                }
            }

            if (!$driverMasterWins && array_key_exists('driverName', $data)) {
                $updates['driver_name'] = trim((string) $data['driverName']);
            }
            if (!$driverMasterWins && array_key_exists('driverPhone', $data)) {
                $updates['driver_phone'] = trim((string) $data['driverPhone']);
            }

            /*
             * godownId, present AND actually different from the plan's
             * current value — same "only act on a genuine change" guard as
             * driverId above, for the exact same reason: a form that
             * always resends the current godownId must never re-validate
             * (and potentially reject) an already-assigned godown that has
             * since gone inactive. Absent entirely leaves the existing
             * assignment and every snapshot field untouched. An explicit
             * null/empty clears the FK and all four snapshot fields
             * together — never a partial clear.
             */
            if (array_key_exists('godownId', $data) && $data['godownId'] !== $plan['godown_id']) {
                $newGodownId = $data['godownId'];

                if ($newGodownId !== null && $newGodownId !== '') {
                    $godown = self::findActiveGodown($tenantId, $newGodownId);
                    $updates['godown_id'] = $godown['id'];
                    $updates['dispatch_location_name'] = $godown['name'];
                    $updates['dispatch_address'] = $godown['address'];
                    $updates['dispatch_latitude'] = $godown['latitude'];
                    $updates['dispatch_longitude'] = $godown['longitude'];
                } else {
                    $updates['godown_id'] = null;
                    $updates['dispatch_location_name'] = null;
                    $updates['dispatch_address'] = null;
                    $updates['dispatch_latitude'] = null;
                    $updates['dispatch_longitude'] = null;
                }
            }

            $finalDriverName = $updates['driver_name'] ?? $plan['driver_name'];
            $finalDriverPhone = $updates['driver_phone'] ?? $plan['driver_phone'];
            if ((string) $finalDriverName === '') {
                throw HttpException::validation(['driverName' => ['Driver name is required.']]);
            }
            if ((string) $finalDriverPhone === '') {
                throw HttpException::validation(['driverPhone' => ['Driver phone is required.']]);
            }

            if ($updates !== []) {
                Database::update('vehicle_plans', $updates, 'id = :id', ['id' => $planId]);
                self::bumpContentVersion($planId, 'PLAN_EDITED');
            }

            Audit::record('updated', 'vehicle_plan', $planId, 'Vehicle plan ' . $plan['plan_number'] . ' updated');

            return self::detail($planId);
        });
    }

    public static function addOrder(string $planId, string $orderId): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $orderId, $tenantId): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            self::assertDraft($plan);

            self::addOrderToPlan($plan, $orderId);
            self::bumpContentVersion($planId, 'PLAN_EDITED');

            Audit::record('order_added', 'vehicle_plan', $planId, 'Order added to vehicle plan ' . $plan['plan_number']);

            return self::detail($planId);
        });
    }

    /**
     * P35 — adds several orders to a DRAFT plan in one transaction: every order is re-checked first
     * (assignmentConflicts) and either all are added or none, with the full conflict list. Same per-order write path as
     * addOrder() (addOrderToPlan), so snapshots, stops and capacity figures are unchanged.
     *
     * @param list<string> $orderIds
     */
    public static function addOrders(string $planId, array $orderIds): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $orderIds, $tenantId): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            self::assertDraft($plan);

            $orderIds = array_values(array_unique($orderIds));
            if ($orderIds === []) {
                throw HttpException::validation(['orderIds' => ['Select at least one order.']]);
            }
            $conflicts = self::assignmentConflicts($orderIds, $tenantId, $planId);
            if ($conflicts !== []) {
                throw self::conflictException('No orders were added. These orders cannot be assigned:', $conflicts);
            }
            foreach ($orderIds as $orderId) {
                self::addOrderToPlan($plan, $orderId);
            }
            self::bumpContentVersion($planId, 'PLAN_EDITED');

            Audit::record('order_added', 'vehicle_plan', $planId, count($orderIds) . ' order(s) added to vehicle plan ' . $plan['plan_number']);

            return self::detail($planId);
        });
    }

    public static function removeOrder(string $planId, string $orderId): void
    {
        $tenantId = Auth::tenantId();

        Database::transaction(function () use ($planId, $orderId, $tenantId): void {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            self::assertDraft($plan);

            $row = Database::selectOne(
                'SELECT id, vehicle_plan_stop_id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o AND removed_at IS NULL',
                ['p' => $planId, 'o' => $orderId]
            );
            if ($row === null) {
                throw HttpException::notFound('Order in this vehicle plan');
            }

            Database::update(
                'vehicle_plan_orders',
                ['removed_at' => Clock::utc(), 'active_order_id' => null],
                'id = :id',
                ['id' => $row['id']]
            );

            self::cleanupStopIfEmpty($planId, $row['vehicle_plan_stop_id']);
            self::bumpContentVersion($planId, 'PLAN_EDITED');

            Audit::record('order_removed', 'vehicle_plan', $planId, 'Order removed from vehicle plan ' . $plan['plan_number']);
        });
    }

    /**
     * Vehicle Planning Phase 7E3B — "Release Remaining for Re-planning."
     * The ONLY way a COMPLETED plan's own membership row ever hands off
     * operational ownership of an unresolved order to a future trip,
     * without touching that row's historical visibility at all. This is
     * deliberately a THIRD, distinct path to clearing active_order_id,
     * alongside removeOrder() (DRAFT-only, pre-dispatch) and cancel()
     * (DRAFT/PLANNED-only) — neither of those is ever reachable here,
     * because this method requires the plan to be COMPLETED, a status
     * neither of them accepts. See vehicle_plan_orders' own three-state
     * CHECK (chk_vpo_active_assignment, Phase 7E3A) for the exact state
     * this method transitions a row into: removed_at stays NULL (the row
     * remains fully visible to every existing removed_at IS NULL
     * historical read — summary()/detail()/productLoadingSummary() and
     * every other consumer audited in the Phase 7E3B pre-implementation
     * audit, none of them touched by this method).
     *
     * Touches EXACTLY six columns on ONE existing row (see the UPDATE
     * below) — never orders.status, never vehicle_plans.status, never
     * vehicle_plan_order_items (the old trip's own snapshot stays the
     * permanent historical truth), never removed_at/created_at/
     * sequence_no/vehicle_plan_stop_id/route/area/retailer snapshot
     * fields, and calls none of cleanupStopIfEmpty()/resequence()/
     * resolveStopForOrder() — release is not removal. Zero calls anywhere
     * in this method to OrderService::transition()/deductStock()/
     * restoreStock()/raiseInvoice(), PaymentService, or any
     * target/outstanding writer — confirmed by this method's own call
     * graph, not merely asserted.
     *
     * active_order_id going to NULL is what a FUTURE addOrderToPlan() call
     * on a DIFFERENT plan would need to succeed — but that future call
     * still requires OUT_FOR_DELIVERY eligibility this phase deliberately
     * does NOT grant (ORDER_ELIGIBLE_STATUSES stays APPROVED/PACKED only,
     * Phase 7E3D's own job), so a released order remains fully inert
     * immediately after this method returns.
     *
     * Idempotent via the same key+fingerprint contract
     * DriverPortalService::buildFingerprint()/findIdempotentEvent()/
     * assertFingerprintMatches() already established for Driver writes —
     * duplicated here, not shared, the same "no cross-service trait
     * exists" convention this codebase already follows for
     * isTransientDeadlock() between this file and that one. The
     * idempotency-key lookup (by tenant_id + release_idempotency_key
     * alone, never scoped to this plan/order) runs BEFORE the
     * "already released" rejection below — a legitimate replay's own row
     * already satisfies that rejection, so checking it first would wrongly
     * 409 a valid retry instead of returning its original result.
     *
     * @return array{orderId:string,vehiclePlanId:string,vehiclePlanOrderId:string,releasedForReplanAt:string,remainingQuantity:float,remainingWeightKg:float,remainingVolumeLtr:float,released:bool}
     */
    public static function releaseForReplan(string $planId, string $orderId, string $reason, string $idempotencyKey): array
    {
        $tenantId = Auth::tenantId();
        $userId = Auth::id();

        return Database::transaction(function () use ($planId, $orderId, $reason, $idempotencyKey, $tenantId, $userId): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }

            $order = Database::lockRow('orders', $orderId, $tenantId);
            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }

            $fingerprint = self::buildReleaseFingerprint(['vehiclePlanId' => $planId, 'orderId' => $orderId, 'reason' => $reason]);

            $existingByKey = Database::selectOne(
                'SELECT * FROM vehicle_plan_orders WHERE tenant_id = :t AND release_idempotency_key = :k',
                ['t' => $tenantId, 'k' => $idempotencyKey]
            );
            if ($existingByKey !== null) {
                if (!hash_equals((string) $existingByKey['release_request_fingerprint'], $fingerprint)) {
                    throw HttpException::conflict('This idempotency key was already used for a different release request.');
                }

                // The exact row this key already released, re-read fresh —
                // matching DriverPortalService::presentSingleOrderOutcome()'s
                // own established replay philosophy ("re-reads fresh...
                // rather than trying to assemble the answer from in-memory
                // state, so it can never drift").
                return self::presentReleaseOutcome($existingByKey);
            }

            $membership = Database::selectOne(
                'SELECT * FROM vehicle_plan_orders
                  WHERE tenant_id = :t AND vehicle_plan_id = :p AND order_id = :o AND removed_at IS NULL',
                ['t' => $tenantId, 'p' => $planId, 'o' => $orderId]
            );
            if ($membership === null) {
                throw HttpException::notFound('Vehicle plan membership');
            }

            if ($membership['released_for_replan_at'] !== null) {
                throw HttpException::conflict('This order has already been released for re-planning from this vehicle plan.');
            }

            // Defensive only — vehicle_plan_orders' own three-state CHECK
            // already makes this combination (removed_at NULL,
            // released_for_replan_at NULL, active_order_id NULL)
            // structurally impossible; the membership query above already
            // filters removed_at IS NULL and the check just above rejects
            // released_for_replan_at NOT NULL, leaving only the ACTIVE
            // state's own invariant (active_order_id = order_id) as valid.
            if ($membership['active_order_id'] === null) {
                throw HttpException::conflict('This order is not currently the active assignment on this vehicle plan.');
            }

            if ($plan['status'] !== 'COMPLETED') {
                throw HttpException::conflict(
                    'Only a COMPLETED vehicle plan\'s membership can be released for re-planning. This plan is '
                    . strtolower(str_replace('_', ' ', (string) $plan['status'])) . '.'
                );
            }

            // P26, finding L-02 — see OrderService::isDispatchedWithAttempt(). The plan is COMPLETED (checked above),
            // so a DISPATCHED order with a recorded attempt is one whose first trip delivered nothing.
            $advanceFromDispatched = OrderService::isDispatchedWithAttempt($order);

            if ($order['status'] !== 'OUT_FOR_DELIVERY' && !$advanceFromDispatched) {
                throw HttpException::conflict(
                    'Only an order that is OUT_FOR_DELIVERY, or DISPATCHED with a recorded delivery attempt, can be '
                    . 'released for re-planning. This order is '
                    . strtolower(str_replace('_', ' ', (string) $order['status'])) . '.'
                );
            }

            // Defense-in-depth (Phase 7E3B pre-implementation audit, section
            // 21) — provably always true for any order that legitimately
            // reached OUT_FOR_DELIVERY (the only path in is DISPATCHED ->
            // OUT_FOR_DELIVERY, and dispatched_at is set once, inside that
            // same DISPATCHED transition, never cleared — OrderService.php,
            // untouched by this phase). Costs no extra query: the order row
            // is already locked and read above.
            if ($order['dispatched_at'] === null) {
                throw HttpException::conflict('This order has no recorded dispatch history and cannot be released for re-planning.');
            }

            $remaining = self::sumRemainingForOrder($orderId);

            if ($remaining['dataInconsistent']) {
                throw HttpException::validation(
                    ['orderId' => ['This order\'s delivered/closed quantity history is inconsistent and cannot be safely released.']],
                    'Delivery quantity history is inconsistent for this order.'
                );
            }

            if (Money::compare($remaining['remainingQty'], '0') <= 0) {
                throw HttpException::conflict('This order has no remaining quantity left to release for re-planning.');
            }

            // Re-planning (addOrderToPlan/dispatch) recognises a released order by OUT_FOR_DELIVERY; this is the
            // same step the office could take by hand, in this transaction.
            if ($advanceFromDispatched) {
                OrderService::advanceAttemptedDispatch($orderId,
                    'Office releasing the order for re-planning: the trip delivered nothing of this order (Delivery Reconciliation)');
            }

            $normalizedReason = trim($reason);

            Database::update('vehicle_plan_orders', [
                'active_order_id' => null,
                'released_for_replan_at' => Clock::utc(),
                'released_by_user_id' => $userId,
                'release_reason' => $normalizedReason,
                'release_idempotency_key' => $idempotencyKey,
                'release_request_fingerprint' => $fingerprint,
            ], 'id = :id', ['id' => $membership['id']]);

            Audit::record(
                'released_for_replan', 'vehicle_plan', $planId,
                'Order ' . $order['order_number'] . ' released for re-planning from ' . $plan['plan_number'],
                [
                    'orderId' => $orderId,
                    'vehiclePlanOrderId' => $membership['id'],
                    'remainingQtyAtRelease' => Money::toFloat($remaining['remainingQty']),
                    'remainingWeightKgAtRelease' => Money::toFloat($remaining['remainingWeightKg']),
                    'remainingVolumeLtrAtRelease' => Money::toFloat($remaining['remainingVolumeLtr']),
                    'releaseReason' => $normalizedReason,
                    'releasedByUserId' => $userId,
                ]
            );

            // Re-read fresh rather than trust the $releasedAt/$remaining
            // values already in scope — the SAME
            // presentReleaseOutcome()/sumRemainingForOrder() path the
            // idempotent-replay branch above uses, so the two can never
            // format a field (e.g. released_for_replan_at's own
            // DATETIME(3)-vs-PHP-string representation) differently between
            // a fresh success and a replay of it.
            $refreshed = Database::selectOne('SELECT * FROM vehicle_plan_orders WHERE id = :id', ['id' => $membership['id']]);

            return self::presentReleaseOutcome($refreshed);
        });
    }

    /** Same canonicalization DriverPortalService::buildFingerprint() already established — ksort() then json_encode(), never re-derived differently here. */
    private static function buildReleaseFingerprint(array $payload): string
    {
        ksort($payload);

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * Sums current remaining qty/weight/volume across every order_item on
     * this order, via RemainingQuantityService's own persistence-precision
     * path — shared by releaseForReplan()'s own precondition check and its
     * idempotent-replay response, so the two can never compute this
     * differently.
     *
     * @return array{remainingQty:string,remainingWeightKg:string,remainingVolumeLtr:string,dataInconsistent:bool}
     */
    private static function sumRemainingForOrder(string $orderId): array
    {
        $orderItemIds = array_column(
            Database::select('SELECT id FROM order_items WHERE order_id = :o', ['o' => $orderId]),
            'id'
        );
        $remainingByItem = RemainingQuantityService::forOrderItemsExact($orderItemIds);

        $remainingQty = '0';
        $remainingWeightKg = '0';
        $remainingVolumeLtr = '0';
        $dataInconsistent = false;
        foreach ($remainingByItem as $r) {
            $remainingQty = Money::add($remainingQty, $r['remainingQty']);
            $remainingWeightKg = Money::add($remainingWeightKg, $r['remainingWeightKg']);
            $remainingVolumeLtr = Money::add($remainingVolumeLtr, $r['remainingVolumeLtr']);
            $dataInconsistent = $dataInconsistent || $r['dataInconsistent'];
        }

        return [
            'remainingQty' => $remainingQty,
            'remainingWeightKg' => $remainingWeightKg,
            'remainingVolumeLtr' => $remainingVolumeLtr,
            'dataInconsistent' => $dataInconsistent,
        ];
    }

    /** @param array<string,mixed> $membership a vehicle_plan_orders row with released_for_replan_at already NOT NULL */
    private static function presentReleaseOutcome(array $membership): array
    {
        $remaining = self::sumRemainingForOrder($membership['order_id']);

        return [
            'orderId' => $membership['order_id'],
            'vehiclePlanId' => $membership['vehicle_plan_id'],
            'vehiclePlanOrderId' => $membership['id'],
            'releasedForReplanAt' => $membership['released_for_replan_at'],
            'remainingQuantity' => Money::toFloat($remaining['remainingQty']),
            'remainingWeightKg' => Money::toFloat($remaining['remainingWeightKg']),
            'remainingVolumeLtr' => Money::toFloat($remaining['remainingVolumeLtr']),
            'released' => true,
        ];
    }

    /** @param list<string> $orderIds exact ordered list — must equal current active membership */
    public static function resequence(string $planId, array $orderIds): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $orderIds, $tenantId): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            self::assertDraft($plan);

            if (count($orderIds) !== count(array_unique($orderIds))) {
                throw HttpException::businessRule('orderIds', 'The sequence lists the same order more than once.');
            }

            $active = Database::select(
                'SELECT id, order_id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND removed_at IS NULL',
                ['p' => $planId]
            );

            $rowIdByOrder = [];
            foreach ($active as $row) {
                $rowIdByOrder[$row['order_id']] = $row['id'];
            }

            $activeOrderIds = array_keys($rowIdByOrder);
            if (array_diff($orderIds, $activeOrderIds) !== [] || array_diff($activeOrderIds, $orderIds) !== []) {
                throw HttpException::businessRule('orderIds',
                    'The sequence must include exactly this plan\'s current active orders — no more, no fewer.');
            }

            foreach ($orderIds as $index => $orderId) {
                Database::update('vehicle_plan_orders', ['sequence_no' => $index + 1],
                    'id = :id', ['id' => $rowIdByOrder[$orderId]]);
            }

            Audit::record('resequenced', 'vehicle_plan', $planId,
                'Delivery sequence updated for vehicle plan ' . $plan['plan_number']);

            return self::detail($planId);
        });
    }

    /**
     * Reorder physical stops — Vehicle Planning Phase 5B. Deliberately
     * separate from resequence() above: stop sequence (delivery-run order)
     * and order sequence (per-order display order within/around a stop)
     * are two independent numbers on two different tables, exactly as
     * designed — reordering stops never touches vehicle_plan_orders.sequence_no
     * and vice versa.
     *
     * @param list<string> $stopIds exact ordered list — must equal this plan's current stops
     */
    public static function resequenceStops(string $planId, array $stopIds): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $stopIds, $tenantId): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            self::assertDraft($plan);

            if (count($stopIds) !== count(array_unique($stopIds))) {
                throw HttpException::businessRule('stopIds', 'The sequence lists the same stop more than once.');
            }

            $stops = Database::select(
                'SELECT id FROM vehicle_plan_stops WHERE vehicle_plan_id = :p',
                ['p' => $planId]
            );

            $existingIds = array_column($stops, 'id');
            if (array_diff($stopIds, $existingIds) !== [] || array_diff($existingIds, $stopIds) !== []) {
                throw HttpException::businessRule('stopIds',
                    'The sequence must include exactly this plan\'s current stops — no more, no fewer.');
            }

            foreach ($stopIds as $index => $stopId) {
                Database::update('vehicle_plan_stops', ['sequence_no' => $index + 1],
                    'id = :id AND vehicle_plan_id = :p', ['id' => $stopId, 'p' => $planId]);
            }

            Audit::record('stops_resequenced', 'vehicle_plan', $planId,
                'Stop sequence updated for vehicle plan ' . $plan['plan_number']);

            return self::detail($planId);
        });
    }

    /**
     * Vehicle Planning Phase 7E3E1 — DRAFT -> PLANNED now accepts a mix of
     * FIRST_TIME (APPROVED/PACKED, unchanged) and legitimate REPLAN
     * (OUT_FOR_DELIVERY, Phase 7E3D) memberships on the same plan. Every
     * active member is still fetched in one query and validated read-only,
     * before any write happens — see assertMembersEligibleForPlanned()'s
     * own doc comment for the exact classification rule. No stock/invoice/
     * dispatch logic here at all (Phase 7E3E2's own job); this method
     * still only ever writes vehicle_plans.status/planned_at and one audit
     * row, exactly as before this phase.
     */
    public static function transitionToPlanned(string $planId): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $tenantId): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            if ($plan['status'] !== 'DRAFT') {
                throw HttpException::conflict('Only a DRAFT plan can be marked PLANNED.');
            }

            $activeMembers = Database::select(
                'SELECT vpo.id AS vehicle_plan_order_id, o.id AS order_id, o.status, o.order_number
                   FROM vehicle_plan_orders vpo
                   JOIN orders o ON o.id = vpo.order_id
                  WHERE vpo.vehicle_plan_id = :p AND vpo.removed_at IS NULL',
                ['p' => $planId]
            );

            if ($activeMembers === []) {
                throw HttpException::businessRule('orderIds',
                    'A plan needs at least one order before it can be marked PLANNED.');
            }

            self::assertMembersEligibleForPlanned($activeMembers, $tenantId);

            Database::update('vehicle_plans', ['status' => 'PLANNED', 'planned_at' => Clock::utc()],
                'id = :id', ['id' => $planId]);

            Audit::record('planned', 'vehicle_plan', $planId, 'Vehicle plan ' . $plan['plan_number'] . ' marked PLANNED');

            return self::detail($planId);
        });
    }

    /**
     * Vehicle Planning Phase 7E3E1 — validates every active membership
     * against the FIRST_TIME/REPLAN/INVALID classification, throwing on
     * the first INVALID member found. Entirely read-only — never writes to
     * orders, vehicle_plan_order_items, or vehicle_plan_orders; this method
     * only decides whether transitionToPlanned()'s own plan-status write
     * may proceed.
     *
     * Both extra lookups (release-history existence, snapshot-row
     * existence) are batched in at most one query each for the WHOLE
     * plan, never once per member, and are skipped entirely when every
     * member's order status already falls within ORDER_ELIGIBLE_STATUSES
     * (the ordinary all-first-time plan) — that common case pays zero
     * extra queries.
     *
     * @param list<array{vehicle_plan_order_id:string,order_id:string,status:string,order_number:string}> $activeMembers
     */
    private static function assertMembersEligibleForPlanned(array $activeMembers, string $tenantId): void
    {
        $candidateMembers = array_values(array_filter(
            $activeMembers,
            static fn (array $m): bool => !in_array($m['status'], self::ORDER_ELIGIBLE_STATUSES, true)
        ));

        $hasSnapshotByMembershipId = [];
        $hasDifferentReleaseHistoryByOrderId = [];

        if ($candidateMembers !== []) {
            $candidateMembershipIds = array_column($candidateMembers, 'vehicle_plan_order_id');
            $candidateOrderIds = array_values(array_unique(array_column($candidateMembers, 'order_id')));

            // Vehicle Planning Phase 7E3E1 — reuses the shared, already-
            // proven snapshot-existence primitive (Phase 7E3C1) rather than
            // reimplementing this SQL a second time.
            $hasSnapshotByMembershipId = VehiclePlanSnapshotReadService::membershipsWithSnapshots($candidateMembershipIds, $tenantId);
            $hasDifferentReleaseHistoryByOrderId = self::orderIdsWithDifferentReleaseHistory($candidateOrderIds, $candidateMembershipIds, $tenantId);
        }

        foreach ($activeMembers as $member) {
            $hasSnapshot = $hasSnapshotByMembershipId[$member['vehicle_plan_order_id']] ?? false;
            $hasDifferentReleaseHistory = $hasDifferentReleaseHistoryByOrderId[$member['order_id']] ?? false;

            $classification = self::classifyMembershipForDispatch($member['status'], $hasSnapshot, $hasDifferentReleaseHistory);

            if ($classification === 'INVALID') {
                self::rejectInvalidMemberForPlanned($member, $hasDifferentReleaseHistory);
            }
        }
    }

    /**
     * Vehicle Planning Phase 7E3E1 — FIRST_TIME/REPLAN/INVALID
     * classification, a pure function over already-fetched/batched facts
     * (never queries itself, never called outside this class). Deliberately
     * never classifies solely from order.status = OUT_FOR_DELIVERY — a
     * REPLAN membership must ALSO have its own real trip snapshot (>=1
     * vehicle_plan_order_items row) AND a genuinely DIFFERENT historical
     * membership that was actually released for re-planning. No legacy or
     * corrupt state that never went through addOrderToPlan()'s own guarded
     * re-plan write path (Phase 7E3D) can satisfy all three facts at once —
     * see that phase's own pre-implementation audit, sections 7-8, for the
     * full proof this rests on.
     *
     * @return 'FIRST_TIME'|'REPLAN'|'INVALID'
     */
    private static function classifyMembershipForDispatch(
        string $orderStatus, bool $hasSnapshot, bool $hasDifferentReleaseHistory
    ): string {
        if (in_array($orderStatus, self::ORDER_ELIGIBLE_STATUSES, true)) {
            return 'FIRST_TIME';
        }

        if ($orderStatus === 'OUT_FOR_DELIVERY' && $hasSnapshot && $hasDifferentReleaseHistory) {
            return 'REPLAN';
        }

        return 'INVALID';
    }

    /**
     * Vehicle Planning Phase 7E3E1 — which of the given order ids have at
     * least one released-for-replan historical membership belonging to a
     * DIFFERENT membership than any in $excludeMembershipIds (the current
     * plan's own candidate membership ids) — the current plan's own
     * membership must never be able to satisfy its own release-history
     * requirement. The three-state CHECK (chk_vpo_active_assignment, Phase
     * 7E3A) already guarantees an ACTIVE row can never itself have
     * released_for_replan_at set, but this exclusion is kept explicit
     * rather than relied on implicitly, per the Phase 7E3E audit's own
     * instruction (section 4).
     *
     * @param list<string> $orderIds
     * @param list<string> $excludeMembershipIds
     * @return array<string,bool> order_id => true if a different released history row exists
     */
    private static function orderIdsWithDifferentReleaseHistory(array $orderIds, array $excludeMembershipIds, string $tenantId): array
    {
        if ($orderIds === []) {
            return [];
        }

        $orderPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
        $params = array_merge([$tenantId], $orderIds);

        $excludeSql = '';
        if ($excludeMembershipIds !== []) {
            $excludePlaceholders = implode(',', array_fill(0, count($excludeMembershipIds), '?'));
            $excludeSql = " AND id NOT IN ($excludePlaceholders)";
            $params = array_merge($params, $excludeMembershipIds);
        }

        $rows = Database::select(
            "SELECT DISTINCT order_id FROM vehicle_plan_orders
              WHERE tenant_id = ? AND order_id IN ($orderPlaceholders) AND released_for_replan_at IS NOT NULL$excludeSql",
            $params
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['order_id']] = true;
        }

        return $out;
    }

    /**
     * Vehicle Planning Phase 7E3E1 — exact error mapping for an INVALID
     * member (Phase 7E3E pre-implementation audit, section 12): a
     * structurally-inconsistent OUT_FOR_DELIVERY member (missing snapshot
     * or missing release history) is a 422 data-inconsistency, matching
     * releaseForReplan()'s/Phase 7E3D's own established
     * HttpException::validation() convention for this exact class of
     * problem; any other unsupported status (DELIVERED/CANCELLED/REJECTED/
     * etc.) stays the existing 409 CONFLICT, byte-identical wording to
     * before this phase.
     */
    private static function rejectInvalidMemberForPlanned(array $member, bool $hasDifferentReleaseHistory): never
    {
        if ($member['status'] === 'OUT_FOR_DELIVERY') {
            $message = $hasDifferentReleaseHistory
                ? 'Order ' . $member['order_number'] . ' is out for delivery but its trip snapshot is missing and cannot be planned.'
                : 'Order ' . $member['order_number'] . ' is out for delivery but was never released for re-planning and cannot be planned.';

            throw HttpException::validation(['orderIds' => [$message]], $message);
        }

        throw HttpException::conflict('Order ' . $member['order_number'] . ' is '
            . strtolower(str_replace('_', ' ', (string) $member['status'])) . ' and can no longer be planned.');
    }

    public static function transitionToDraft(string $planId): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $tenantId): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            if ($plan['status'] !== 'PLANNED') {
                throw HttpException::conflict('Only a PLANNED plan can be reopened to DRAFT.');
            }

            /*
             * planned_at is cleared, not preserved — this codebase's
             * existing *_at columns (orders.approved_at/dispatched_at/...)
             * have no reverse transition to set a precedent either way, but
             * leaving a stale planned_at on a plan that is, right now, back
             * in DRAFT would misreport its actual history if re-read later.
             * A future re-PLANNED sets it fresh.
             */
            Database::update('vehicle_plans', ['status' => 'DRAFT', 'planned_at' => null],
                'id = :id', ['id' => $planId]);
            // P28d — anything may change in DRAFT: the loading check stops applying now, not at the next edit.
            self::bumpContentVersion($planId, 'PLAN_REOPENED');

            Audit::record('reopened', 'vehicle_plan', $planId,
                'Vehicle plan ' . $plan['plan_number'] . ' reopened to DRAFT');

            return self::detail($planId);
        });
    }

    public static function cancel(string $planId, string $reason): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($planId, $tenantId, $reason): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }
            if (!in_array($plan['status'], ['DRAFT', 'PLANNED'], true)) {
                throw HttpException::conflict('This plan cannot be cancelled from its current status.');
            }

            Database::update(
                'vehicle_plan_orders',
                ['removed_at' => Clock::utc(), 'active_order_id' => null],
                'vehicle_plan_id = :p AND removed_at IS NULL',
                ['p' => $planId]
            );

            Database::update('vehicle_plans', [
                'status' => 'CANCELLED',
                'cancelled_at' => Clock::utc(),
                'cancel_reason' => $reason,
            ], 'id = :id', ['id' => $planId]);
            self::bumpContentVersion($planId, 'PLAN_CANCELLED');

            Audit::record('cancelled', 'vehicle_plan', $planId,
                'Vehicle plan ' . $plan['plan_number'] . ' cancelled: ' . $reason);

            return self::detail($planId);
        });
    }

    /**
     * PLANNED -> DISPATCHED — Vehicle Planning Phase 4.
     *
     * All-or-nothing across every active member order: each one is moved
     * PACKED -> DISPATCHED via the EXISTING, untouched
     * OrderService::transition(), looped inside this method's own outer
     * Database::transaction(). Nothing here duplicates OrderService's own
     * stock deduction, invoice raising, status history or notifications —
     * those continue to come from that single call, per order.
     *
     * Safety of this shape rests entirely on Database::transaction()'s
     * depth-counting design (see that method's own doc comment): only the
     * OUTERMOST transaction() call — this one — ever really commits or rolls
     * back. Every nested OrderService::transition() call just participates
     * in the same real PDO transaction, so a failure on order 5 unwinds
     * orders 1-4's stock/invoice/history/notification writes right along
     * with it, with zero SAVEPOINT machinery and zero changes to
     * OrderService.php.
     *
     * A bounded retry wraps the WHOLE attempt (not anything inside it) to
     * absorb a genuine transient InnoDB deadlock/lock-wait — a real,
     * identified risk given deductStock() locks product rows in
     * order_items-insertion order rather than a global sorted order. A
     * deadlock is self-healing here precisely because the failed attempt
     * already rolled back everything: retrying from scratch cannot double
     * anything. Business/validation errors (HttpException) are never
     * PDOException and so are never caught by this retry — they propagate
     * on the first attempt exactly as thrown.
     */
    public static function dispatchPlan(string $planId, ?string $idempotencyKey = null, ?string $loadingCheckId = null, bool $emergencyBypass = false): array
    {
        $tenantId = Auth::tenantId();

        for ($attempt = 1; $attempt <= self::DISPATCH_MAX_ATTEMPTS; $attempt++) {
            try {
                return self::attemptDispatch($planId, $tenantId, $idempotencyKey, $loadingCheckId, $emergencyBypass);
            } catch (\PDOException $e) {
                // P28d — the database-level loading gate (M14 triggers) refused the dispatch; the whole attempt rolled back.
                if (($e->errorInfo[1] ?? null) === 1644 && str_contains((string) ($e->errorInfo[2] ?? ''), 'P28d gate')) {
                    throw HttpException::conflict('Dispatch refused: loading must be confirmed again (the plan, its orders or the loading gate changed while dispatching). Reload the plan.');
                }
                if (!self::isTransientDeadlock($e)) {
                    throw $e;
                }
                if ($attempt === self::DISPATCH_MAX_ATTEMPTS) {
                    throw HttpException::conflict(
                        'Dispatch could not complete because of a temporary database conflict. Please try again.'
                    );
                }
                usleep(50_000 * $attempt);
            }
        }

        // Unreachable — the loop above always returns or throws.
        throw HttpException::conflict(
            'Dispatch could not complete because of a temporary database conflict. Please try again.'
        );
    }

    /**
     * Vehicle Planning Phase 7E3E2 — PLANNED -> DISPATCHED now accepts a mix
     * of FIRST_TIME (PACKED, unchanged) and legitimate REPLAN
     * (OUT_FOR_DELIVERY, Phase 7E3D/7E3E1) memberships. VALIDATE-ALL-FIRST:
     * every member is classified and fully validated (structurally
     * read-only) before ANY mutation happens — see
     * assertMembersEligibleForDispatch()'s own doc comment for the exact
     * per-classification checks. This does not replace the surrounding
     * transaction's own rollback guarantee (still the correctness
     * backstop); it makes rollback the exceptional path rather than the
     * expected one, since a validation failure now essentially never
     * follows a partial mutation.
     *
     * FIRST_TIME members still go through the exact, unmodified
     * OrderService::transition(...,'DISPATCHED',...) call — same stock
     * deduction, invoice creation, stock movement, dispatched_at write,
     * audit. REPLAN members never reach that call at all — see
     * auditRedispatchForReplan()'s own doc comment for the structural
     * (not merely relied-upon-downstream) guarantee this gives against a
     * second stock deduction or invoice.
     */
    private static function attemptDispatch(string $planId, string $tenantId, ?string $idempotencyKey = null, ?string $loadingCheckId = null, bool $emergencyBypass = false): array
    {
        return Database::transaction(function () use ($planId, $tenantId, $idempotencyKey, $loadingCheckId, $emergencyBypass): array {
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }

            // P28d — an exact retry of a dispatch that already succeeded (same key, same loading check / bypass choice)
            // returns the plan as it is: nothing is executed again (no second SALE, RETURN_REDISPATCH, invoice or audit).
            $requestFingerprint = hash('sha256', json_encode(['dispatch', $planId, $loadingCheckId, $emergencyBypass]));
            if ($idempotencyKey !== null && ($plan['dispatch_idempotency_key'] ?? null) === $idempotencyKey) {
                if (!hash_equals((string) $plan['dispatch_request_fingerprint'], $requestFingerprint)) {
                    throw HttpException::conflict('This dispatch request key was already used with a different loading check. Reload the plan.');
                }

                return self::detail($planId) + ['dispatchReplayed' => true];
            }

            // The lock above is also the duplicate/double-click protection:
            // a second concurrent request either waits here and then sees
            // DISPATCHED below, or (if this attempt fails) finds the plan
            // still PLANNED and is free to try again.
            if ($plan['status'] !== 'PLANNED') {
                $already = $plan['dispatched_at'] !== null
                    ? ' It was already dispatched at ' . $plan['dispatched_at'] . ' UTC'
                      . (($plan['loading_evidence'] ?? null) === 'CONFIRMED' ? ' with its loading check' : '') . '; nothing was done again.'
                    : '';
                throw HttpException::conflict('Only a PLANNED vehicle plan can be dispatched.' . $already);
            }

            self::assertCrewReadyForDispatch($plan, $tenantId);

            $activeMembers = Database::select(
                'SELECT id AS vehicle_plan_order_id, order_id FROM vehicle_plan_orders
                  WHERE vehicle_plan_id = :p AND tenant_id = :t AND removed_at IS NULL',
                ['p' => $planId, 't' => $tenantId]
            );
            $orderIds = array_column($activeMembers, 'order_id');
            sort($orderIds, SORT_STRING);

            if ($orderIds === []) {
                throw HttpException::businessRule('orderIds', 'This plan has no active orders to dispatch.');
            }

            // Deterministic id-ascending lock order — the standard mitigation
            // against two concurrent dispatches (or a dispatch racing an
            // unrelated order-status change) acquiring the same set of order
            // row locks in different orders and deadlocking. Unchanged from
            // before this phase.
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            $lockParams = $orderIds;
            $lockParams[] = $tenantId;
            $orders = Database::select(
                "SELECT id, order_number, status, dispatched_at FROM orders
                  WHERE id IN ($placeholders) AND tenant_id = ? AND deleted_at IS NULL
                  ORDER BY id ASC
                    FOR UPDATE",
                $lockParams
            );

            if (count($orders) !== count($orderIds)) {
                throw HttpException::conflict(
                    'One or more orders assigned to this plan could not be found and must be resolved before dispatch.'
                );
            }

            // Merge each now-locked order row with its own membership id —
            // built by iterating $orders (not $activeMembers) so the
            // existing deterministic id-ascending order carries through to
            // both the classification pass and the later mutation loop.
            $membershipIdByOrderId = [];
            foreach ($activeMembers as $m) {
                $membershipIdByOrderId[$m['order_id']] = $m['vehicle_plan_order_id'];
            }
            $members = [];
            foreach ($orders as $order) {
                $members[] = [
                    'vehicle_plan_order_id' => $membershipIdByOrderId[$order['id']],
                    'order_id' => $order['id'],
                    'order_number' => $order['order_number'],
                    'status' => $order['status'],
                    'dispatched_at' => $order['dispatched_at'],
                ];
            }

            // VALIDATE-ALL-FIRST: every member classified and fully checked
            // (structurally read-only) before any mutation below.
            [$firstTimeMembershipIds, $replanMembers] = self::assertMembersEligibleForDispatch($members, $planId, $tenantId);

            // P28d — the loading check (or an explicit emergency bypass), validated now: plan row and every member order
            // row are locked, so the fingerprint is recomputed over exactly what this dispatch is about to send out.
            // Before the loading gate's go-live (and on databases without M14) no check is asked for and nothing new is
            // touched; the dispatch below is unchanged in every case.
            $loading = self::loadingDecision($plan, $tenantId, $loadingCheckId, $emergencyBypass);

            // P28d — marks this transaction as the vehicle-plan dispatch of $planId for the database-level gate
            // (trg_orders_loading_gate lets only this plan's own dispatch move its member orders to DISPATCHED).
            // Session-scoped; cleared below whatever happens.
            Database::run('SET @sadms_p28d_dispatching_plan = :p', ['p' => $planId]);
            try {

                // Vehicle Planning Phase 7F2 — selective REPLAN stock
                // reconsumption. Purely a read/compute pass (zero mutation) —
                // see computeReplanStockReconsumption()'s own doc comment for
                // the exact eligibility/allocation formula. Returns per-product
                // demand (for the COMBINED validation immediately below —
                // "Correction B": combined demand is validated together, but
                // the two portions are ALWAYS mutated through separate paths)
                // and per-membership prepared allocation rows (written after
                // the FIRST_TIME loop, below).
                $reconsumption = self::computeReplanStockReconsumption($replanMembers, $planId, $tenantId);

                self::assertAggregateStockAvailable($firstTimeMembershipIds, $reconsumption['byProduct'], $tenantId);

                $firstTimeMembershipIdSet = array_flip($firstTimeMembershipIds);
                foreach ($members as $member) {
                    if (!isset($firstTimeMembershipIdSet[$member['vehicle_plan_order_id']])) {
                        continue;
                    }

                    // Correction B (Phase 7F2 hard gate) — FIRST_TIME stock
                    // mutation remains completely unchanged: the existing
                    // OrderService::transition()->deductStock() path, for the
                    // FIRST_TIME portion only. Never Stock::decrease(), never a
                    // combined amount.
                    OrderService::transition($member['order_id'], 'DISPATCHED', null, vehiclePlanDispatch: true);

                    // OrderController::transition() normally writes this same
                    // audit row after calling OrderService::transition() — since
                    // this call bypasses that controller entirely, it is
                    // reproduced here so per-order traceability is unchanged.
                    Audit::record('status_changed', 'order', $member['order_id'], $member['order_number'] . ' -> DISPATCHED');
                }

                // Vehicle Planning Phase 7F2 — REPLAN selective stock mutation,
                // entirely separate from the FIRST_TIME loop above (Correction
                // B). ONE Stock::decrease() per product per dispatch (never per
                // allocation row, never per membership) — every allocation row
                // for that product shares the resulting movement id.
                $movementIdByProduct = [];
                foreach ($reconsumption['byProduct'] as $productId => $qty) {
                    if (Money::compare($qty, '0') <= 0) {
                        continue;
                    }
                    $movement = Stock::decrease(
                        $tenantId, $productId, $qty, 'RETURN_REDISPATCH',
                        null, $plan['plan_number'], 'Selective REPLAN stock reconsumption of previously-returned quantity'
                    );
                    $movementIdByProduct[$productId] = $movement['movementId'];
                }

                $allocationIdsByMembership = [];
                $reconsumedQtyByProductByMembership = [];
                foreach ($reconsumption['allocations'] as $alloc) {
                    $allocationId = Uuid::v4();
                    Database::insert('delivery_return_reconsumptions', [
                        'id' => $allocationId,
                        'tenant_id' => $tenantId,
                        'delivery_rejection_return_id' => $alloc['deliveryRejectionReturnId'],
                        'order_id' => $alloc['orderId'],
                        'order_item_id' => $alloc['orderItemId'],
                        'vehicle_plan_id' => $planId,
                        'vehicle_plan_order_id' => $alloc['vehiclePlanOrderId'],
                        'qty' => $alloc['qty'],
                        'stock_movement_id' => $movementIdByProduct[$alloc['productId']],
                    ]);

                    $allocationIdsByMembership[$alloc['vehiclePlanOrderId']][] = $allocationId;
                    $reconsumedQtyByProductByMembership[$alloc['vehiclePlanOrderId']][$alloc['productId']] = Money::add(
                        $reconsumedQtyByProductByMembership[$alloc['vehiclePlanOrderId']][$alloc['productId']] ?? '0',
                        $alloc['qty']
                    );
                }

                foreach ($replanMembers as $replan) {
                    $membershipId = $replan['vehicle_plan_order_id'];
                    $stockQtyByProduct = array_map(
                        static fn (string $qty): float => Money::toFloat($qty),
                        $reconsumedQtyByProductByMembership[$membershipId] ?? []
                    );
                    self::auditRedispatchForReplan($replan, [
                        'stockQtyByProduct' => $stockQtyByProduct,
                        'allocationIds' => $allocationIdsByMembership[$membershipId] ?? [],
                    ]);
                }

                // Assignments (vehicle_plan_orders) are untouched — dispatch is
                // not a release event, only cancel/remove are. This now also
                // covers REPLAN members explicitly: active_order_id stays
                // exactly as it already is, nothing here ever writes to
                // vehicle_plan_orders for either branch.
                // P28d — status and loading evidence in ONE statement: the database gate (trg_vp_loading_gate) checks them together.
                Database::update('vehicle_plans', ['status' => 'DISPATCHED', 'dispatched_at' => Clock::utc()] + ($loading === null ? [] : [
                    'loading_evidence' => $loading['evidence'],
                    'dispatch_loading_check_id' => $loading['checkId'],
                    'dispatch_bypass_window_id' => $loading['bypassWindowId'],
                    'dispatch_idempotency_key' => $idempotencyKey,
                    'dispatch_request_fingerprint' => $idempotencyKey === null ? null : $requestFingerprint,
                ]), 'id = :id', ['id' => $planId]);
            } finally {
                Database::run('SET @sadms_p28d_dispatching_plan = NULL');
            }

            Audit::record('dispatched', 'vehicle_plan', $planId,
                'Vehicle plan ' . $plan['plan_number'] . ' dispatched' . ($loading === null ? '' : ' (loading: ' . $loading['label'] . ')'));

            return self::detail($planId);
        });
    }

    /**
     * Vehicle Planning Phase 7E3E2 — classifies and fully validates every
     * locked member, throwing on the first invalid one found, before
     * attemptDispatch() mutates anything. Reuses classifyMembershipForDispatch()/
     * orderIdsWithDifferentReleaseHistory() verbatim from Phase 7E3E1 —
     * never a second interpretation of REPLAN.
     *
     * FIRST_TIME: must specifically be PACKED at dispatch time (stricter
     * than transitionToPlanned()'s own APPROVED-or-PACKED check — APPROVED
     * cannot dispatch, unchanged from before this phase).
     *
     * REPLAN: in addition to the classification facts (snapshot exists,
     * different release history exists), two dispatch-only preconditions
     * transitionToPlanned() never needed: dispatched_at already set (from
     * the already-locked order row, zero extra query) and the original
     * invoice already exists (one batched query). Both extra lookups
     * (release-history, invoice-existence) plus the reused snapshot-
     * existence lookup are skipped entirely when every member's status
     * already falls within ORDER_ELIGIBLE_STATUSES (the ordinary
     * FIRST_TIME-only plan) — that common case pays zero extra queries.
     *
     * @param list<array{vehicle_plan_order_id:string,order_id:string,order_number:string,status:string,dispatched_at:?string}> $members
     * @return array{0:list<string>,1:list<array{vehicle_plan_order_id:string,order_id:string,order_number:string,plannedQty:string,priorDispatchedAt:?string,previousPlanNumber:?string}>}
     */
    private static function assertMembersEligibleForDispatch(array $members, string $planId, string $tenantId): array
    {
        $candidateMembers = array_values(array_filter(
            $members,
            static fn (array $m): bool => !in_array($m['status'], self::ORDER_ELIGIBLE_STATUSES, true)
        ));

        $hasSnapshotByMembershipId = [];
        $hasDifferentReleaseHistoryByOrderId = [];
        $hasInvoiceByOrderId = [];

        if ($candidateMembers !== []) {
            $candidateMembershipIds = array_column($candidateMembers, 'vehicle_plan_order_id');
            $candidateOrderIds = array_values(array_unique(array_column($candidateMembers, 'order_id')));

            // Reuses the shared, already-proven snapshot-existence primitive
            // (Phase 7E3C1) and the Phase 7E3E1 release-history batch —
            // never reimplemented a second time.
            $hasSnapshotByMembershipId = VehiclePlanSnapshotReadService::membershipsWithSnapshots($candidateMembershipIds, $tenantId);
            $hasDifferentReleaseHistoryByOrderId = self::orderIdsWithDifferentReleaseHistory($candidateOrderIds, $candidateMembershipIds, $tenantId);
            $hasInvoiceByOrderId = self::orderIdsWithInvoice($candidateOrderIds, $tenantId);
        }

        $firstTimeMembershipIds = [];
        $replanCandidates = [];
        // P35 — every member whose status no longer allows dispatch is collected, so the admin sees all of them at once
        // (nothing is dispatched while any remains). A single conflict keeps the exact pre-P35 message.
        $statusConflicts = [];

        foreach ($members as $member) {
            $hasSnapshot = $hasSnapshotByMembershipId[$member['vehicle_plan_order_id']] ?? false;
            $hasDifferentReleaseHistory = $hasDifferentReleaseHistoryByOrderId[$member['order_id']] ?? false;

            $classification = self::classifyMembershipForDispatch($member['status'], $hasSnapshot, $hasDifferentReleaseHistory);

            if ($classification === 'INVALID' && $member['status'] !== 'OUT_FOR_DELIVERY') {
                $statusConflicts[] = $member;

                continue;
            }

            if ($classification === 'FIRST_TIME') {
                if ($member['status'] !== 'PACKED') {
                    $statusConflicts[] = $member;

                    continue;
                }

                $firstTimeMembershipIds[] = $member['vehicle_plan_order_id'];

                continue;
            }

            if ($classification === 'REPLAN') {
                if ($member['dispatched_at'] === null) {
                    $message = 'Order ' . $member['order_number']
                        . ' has no recorded dispatch history and cannot be redispatched.';

                    throw HttpException::validation(['orderIds' => [$message]], $message);
                }

                if (!($hasInvoiceByOrderId[$member['order_id']] ?? false)) {
                    $message = 'Order ' . $member['order_number']
                        . ' is missing its original invoice and cannot be redispatched.';

                    throw HttpException::validation(['orderIds' => [$message]], $message);
                }

                $replanCandidates[] = $member;

                continue;
            }

            // INVALID
            self::rejectInvalidMemberForDispatch($member, $hasDifferentReleaseHistory);
        }

        if ($statusConflicts !== []) {
            $first = $statusConflicts[0];
            $message = 'Order ' . $first['order_number'] . ' is ' . strtolower(str_replace('_', ' ', (string) $first['status']))
                . ' and cannot be dispatched. Only PACKED orders can be dispatched.';
            $lines = array_map(static fn (array $m): string => $m['order_number'] . ' is '
                . strtolower(str_replace('_', ' ', (string) $m['status'])), $statusConflicts);
            if (count($statusConflicts) > 1) {
                $message = count($statusConflicts) . ' orders on this plan cannot be dispatched (only PACKED orders can): '
                    . implode('; ', $lines) . '. Remove them from the plan or resolve them, then dispatch again.';
            }

            throw new HttpException('CONFLICT', $message, 409, [
                'conflicts' => $lines,
                'conflictOrderIds' => array_column($statusConflicts, 'order_id'),
            ]);
        }

        return [$firstTimeMembershipIds, self::buildReplanAuditContext($replanCandidates, $planId, $tenantId)];
    }

    /**
     * Vehicle Planning Phase 7E3E2 — exact error mapping for an INVALID
     * member at dispatch time, mirroring rejectInvalidMemberForPlanned()'s
     * own convention exactly (Phase 7E3E1): a structurally-inconsistent
     * OUT_FOR_DELIVERY member is a 422 data-inconsistency; any other
     * unsupported status stays the existing 409 CONFLICT, with the
     * dispatch-specific wording ("cannot be dispatched") the original
     * hardcoded PACKED-only check already used.
     */
    private static function rejectInvalidMemberForDispatch(array $member, bool $hasDifferentReleaseHistory): never
    {
        if ($member['status'] === 'OUT_FOR_DELIVERY') {
            $message = $hasDifferentReleaseHistory
                ? 'Order ' . $member['order_number'] . ' is out for delivery but its trip snapshot is missing and cannot be dispatched.'
                : 'Order ' . $member['order_number'] . ' is out for delivery but was never released for re-planning and cannot be dispatched.';

            throw HttpException::validation(['orderIds' => [$message]], $message);
        }

        throw HttpException::conflict('Order ' . $member['order_number'] . ' is '
            . strtolower(str_replace('_', ' ', (string) $member['status']))
            . ' and cannot be dispatched. Only PACKED orders can be dispatched.');
    }

    /**
     * Vehicle Planning Phase 7E3E2 — which of the given order ids already
     * have an invoice, batched in one query, never one per order. Enforces
     * the REPLAN precondition that the ORIGINAL invoice (raised at Plan
     * A's own first dispatch) must already exist before an operational
     * redispatch may proceed — see attemptDispatch()'s own doc comment for
     * why this branch never calls raiseInvoice() itself.
     *
     * @param list<string> $orderIds
     * @return array<string,bool>
     */
    private static function orderIdsWithInvoice(array $orderIds, string $tenantId): array
    {
        if ($orderIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $rows = Database::select(
            "SELECT DISTINCT order_id FROM invoices WHERE tenant_id = ? AND order_id IN ($placeholders)",
            array_merge([$tenantId], $orderIds)
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['order_id']] = true;
        }

        return $out;
    }

    /**
     * Vehicle Planning Phase 7E3E2 — resolves the audit-only metadata
     * (plannedQty, previousPlanNumber) for every already-validated REPLAN
     * member, in two batched queries for the WHOLE plan (never one per
     * member). Called only after every member has already passed its own
     * structural validation — this method never rejects anything, it only
     * decorates.
     *
     * @param list<array{vehicle_plan_order_id:string,order_id:string,order_number:string,status:string,dispatched_at:?string}> $replanCandidates
     * @return list<array{vehicle_plan_order_id:string,order_id:string,order_number:string,plannedQty:string,priorDispatchedAt:?string,previousPlanNumber:?string}>
     */
    private static function buildReplanAuditContext(array $replanCandidates, string $planId, string $tenantId): array
    {
        if ($replanCandidates === []) {
            return [];
        }

        // Already-existing, already-proven shared primitive (Phase 7E3C1) —
        // never a per-order SUM query.
        $totalsByOrder = VehiclePlanSnapshotReadService::totalsByOrderForPlan($planId, $tenantId);
        $previousPlanNumberByOrder = self::previousReleasedPlanNumbers(
            array_column($replanCandidates, 'order_id'), $tenantId
        );

        return array_map(static function (array $member) use ($totalsByOrder, $previousPlanNumberByOrder): array {
            return [
                'vehicle_plan_order_id' => $member['vehicle_plan_order_id'],
                'order_id' => $member['order_id'],
                'order_number' => $member['order_number'],
                'plannedQty' => $totalsByOrder[$member['order_id']]['totalQuantity'] ?? '0',
                'priorDispatchedAt' => $member['dispatched_at'],
                'previousPlanNumber' => $previousPlanNumberByOrder[$member['order_id']] ?? null,
            ];
        }, $replanCandidates);
    }

    /**
     * Vehicle Planning Phase 7E3E2 — the most recently released historical
     * membership's own plan number, for every given order id, in one
     * batched query (never one per row). Deterministic tie-break
     * (released_for_replan_at DESC, created_at DESC) — audit-metadata only,
     * never a business-rule input (mirrors VehiclePlanController's own
     * previousPlanNumbers(), written independently here rather than
     * calling into that controller — a small, obviously-correct query in
     * its own correct layer, not a cross-layer dependency).
     *
     * Vehicle Planning Phase 7E3 cleanup — tiebreak changed from `id DESC`
     * to `created_at DESC`: released_for_replan_at is stamped via
     * Clock::utc() (SECOND precision only — see that class's own doc
     * comment), so two releases of the same order within one second (a
     * real scenario, reproduced by the Phase 7E3G repeated-chain tests)
     * would tie on it alone; `id` is a random UUIDv4 with zero correlation
     * to real chronology, but `created_at` is MySQL's own DEFAULT
     * CURRENT_TIMESTAMP(3) — genuinely millisecond-precise, and a
     * later-created membership is structurally always created after the
     * one it replaced. Matches the tiebreak DeliveryReconciliationService::
     * forOrder() and this class's own previousPlanNumbersForOrders()
     * (Phase 7E3G) already established.
     *
     * @param list<string> $orderIds
     * @return array<string,string> order_id => most recently released plan_number
     */
    private static function previousReleasedPlanNumbers(array $orderIds, string $tenantId): array
    {
        if ($orderIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $rows = Database::select(
            "SELECT vpo.order_id, vp.plan_number
               FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = ? AND vpo.order_id IN ($placeholders) AND vpo.released_for_replan_at IS NOT NULL
              ORDER BY vpo.order_id ASC, vpo.released_for_replan_at DESC, vpo.created_at DESC",
            array_merge([$tenantId], $orderIds)
        );

        $out = [];
        foreach ($rows as $row) {
            // First row seen per order_id is the most recent, by the ORDER BY above.
            $out[$row['order_id']] ??= $row['plan_number'];
        }

        return $out;
    }

    /**
     * Vehicle Planning Phase 7E3E2 — the ENTIRE effect of an operational
     * redispatch: one audit row. No call anywhere in this method (or
     * anywhere in the REPLAN branch of attemptDispatch() above) to
     * OrderService::transition(), deductStock(), raiseInvoice(), or any
     * invoices insert — this remains a structural guarantee (the REPLAN
     * branch never reaches that code), never a reliance on deductStock()'s
     * own (nonexistent) idempotency or raiseInvoice()'s existing one.
     * orders/vehicle_plan_orders are untouched: order status stays
     * OUT_FOR_DELIVERY, dispatched_at keeps its original value,
     * active_order_id keeps pointing at this same order.
     *
     * Vehicle Planning Phase 7F2 — $reconsumption (default empty) adds
     * `reconsumedStockQtyByProduct`/`returnAllocationIds` metadata to this
     * SAME audit row rather than creating a second event, per the Phase
     * 7F2 implementation task's own explicit instruction. When empty (the
     * common case — a REPLAN membership with zero eligible resolved-return
     * supply, Phase 7E3E2's original "pure replan" behavior exactly
     * preserved), the message and metadata are byte-identical to before
     * this phase.
     *
     * @param array{stockQtyByProduct?:array<string,float>,allocationIds?:list<string>} $reconsumption
     */
    private static function auditRedispatchForReplan(array $replan, array $reconsumption = []): void
    {
        $stockQtyByProduct = $reconsumption['stockQtyByProduct'] ?? [];
        $allocationIds = $reconsumption['allocationIds'] ?? [];

        $description = $stockQtyByProduct === []
            ? 'Order ' . $replan['order_number'] . ' operationally redispatched (no stock/invoice change)'
            : 'Order ' . $replan['order_number'] . ' operationally redispatched (selective stock reconsumption for previously-returned quantity; no invoice change)';

        Audit::record(
            'redispatched_for_replan', 'order', $replan['order_id'],
            $description,
            [
                'vehiclePlanOrderId' => $replan['vehicle_plan_order_id'],
                'orderId' => $replan['order_id'],
                'plannedQty' => Money::toFloat((string) $replan['plannedQty']),
                'priorDispatchedAt' => $replan['priorDispatchedAt'],
                'previousPlanNumber' => $replan['previousPlanNumber'],
                'reconsumedStockQtyByProduct' => $stockQtyByProduct,
                'returnAllocationIds' => $allocationIds,
            ]
        );
    }

    /**
     * Early, clear rejection for the case where each FIRST_TIME order
     * individually looks fine but their combined demand for one product
     * exceeds stock — a quality/UX improvement only. It does not replace
     * or weaken OrderService::deductStock()'s own atomic conditional
     * UPDATE, which already correctly prevents overselling on its own;
     * this just fails fast with one aggregated message instead of
     * unwinding a partially started loop.
     *
     * Vehicle Planning Phase 7E3E2 — takes an explicit FIRST_TIME
     * membership id list rather than a bare $planId: a REPLAN membership's
     * product demand was already deducted at its own original dispatch and
     * must never be counted again here. Restricting by an explicit id list
     * (rather than re-deriving "which memberships are first-time" via some
     * SQL clause of its own) makes it structurally impossible for this
     * check to accidentally re-include a REPLAN membership — it can only
     * ever see the exact set attemptDispatch()'s own classification pass
     * already computed.
     *
     * Vehicle Planning Phase 7F2 — $replanDemandByProduct (product_id =>
     * qty string) ADDS to this same check without changing its own
     * FIRST_TIME-only behavior when empty (every pre-7F2 caller/test still
     * sees byte-identical results). This is a "Correction B" hard-gate
     * boundary: this method only ever VALIDATES the combined total — it
     * never itself mutates stock for either portion. FIRST_TIME mutation
     * remains OrderService::deductStock() (unchanged, called from
     * attemptDispatch()'s own existing loop); REPLAN mutation is the
     * caller's own separate Stock::decrease() call, never this method's
     * concern.
     *
     * @param list<string> $firstTimeMembershipIds
     * @param array<string,string> $replanDemandByProduct
     */
    private static function assertAggregateStockAvailable(array $firstTimeMembershipIds, array $replanDemandByProduct, string $tenantId): void
    {
        $firstTimeDemandByProduct = [];
        if ($firstTimeMembershipIds !== []) {
            $placeholders = implode(',', array_fill(0, count($firstTimeMembershipIds), '?'));
            $rows = Database::select(
                "SELECT oi.product_id, SUM(oi.quantity) AS required_qty
                   FROM vehicle_plan_orders vpo
                   JOIN order_items oi ON oi.order_id = vpo.order_id
                  WHERE vpo.id IN ($placeholders) AND vpo.tenant_id = ?
                  GROUP BY oi.product_id",
                array_merge($firstTimeMembershipIds, [$tenantId])
            );
            foreach ($rows as $row) {
                $firstTimeDemandByProduct[$row['product_id']] = (string) $row['required_qty'];
            }
        }

        $productIds = array_values(array_unique(array_merge(
            array_keys($firstTimeDemandByProduct), array_keys($replanDemandByProduct)
        )));

        if ($productIds === []) {
            return;
        }

        $productPlaceholders = implode(',', array_fill(0, count($productIds), '?'));
        $products = Database::select(
            "SELECT id, name, stock_qty FROM products WHERE tenant_id = ? AND id IN ($productPlaceholders)",
            array_merge([$tenantId], $productIds)
        );

        $shortage = null;
        foreach ($products as $product) {
            $required = Money::add(
                $firstTimeDemandByProduct[$product['id']] ?? '0',
                $replanDemandByProduct[$product['id']] ?? '0'
            );
            if (Money::compare($required, (string) $product['stock_qty']) > 0) {
                $shortage = ['product_name' => $product['name'], 'stock_qty' => $product['stock_qty'], 'required_qty' => $required];
                break;
            }
        }

        if ($shortage !== null) {
            throw HttpException::conflict(
                'Cannot dispatch — this plan needs ' . $shortage['required_qty'] . ' of "'
                . $shortage['product_name'] . '" across its orders, but only ' . $shortage['stock_qty'] . ' is in stock.'
            );
        }
    }

    /**
     * Vehicle Planning Phase 7F2 — the entire selective REPLAN stock
     * reconsumption computation: which order_item/delivery_event_item
     * combinations have fully-resolved (RESTOCK or WRITTEN_OFF) rejected
     * quantity not yet consumed by an earlier reconsumption, how much of
     * that each REPLAN membership's own immutable planned_qty ceiling
     * should draw, and the resulting per-product totals. Purely read/
     * compute — zero writes, zero locks beyond the row locks already held
     * by attemptDispatch()'s own outer transaction.
     *
     * Approved formula (Phase 7F2 pre-implementation audit, physical-
     * provenance policy):
     *   requiredNewStockOut(order_item) = MIN(planned_qty, unconsumedResolvedReturnQty)
     * where unconsumedResolvedReturnQty only counts delivery_event_items
     * whose ENTIRE rejected_qty is resolved (SUM(active returned_qty) ==
     * rejected_qty) — a partially-resolved event-item contributes ZERO
     * (§54/§55 of that audit). Only items already present in the
     * membership's own immutable vehicle_plan_order_items snapshot are
     * ever considered — never a dynamically-added item.
     *
     * Allocation walk uses the deterministic (non-FIFO-claiming) order
     * delivery_event_items.created_at ASC, delivery_rejection_returns.created_at
     * ASC, delivery_rejection_returns.id ASC, consuming each eligible
     * return fact's own unconsumed remainder in turn.
     *
     * Defense (§55 of the audit): if a snapshot somehow contains an item
     * whose rejection history is NOT fully resolved (should be structurally
     * unreachable given snapshotOrderItems()'s own exclusion), this method
     * fails loudly rather than silently allocating a partial amount.
     *
     * @param list<array{vehicle_plan_order_id:string,order_id:string,order_number:string,plannedQty:string,priorDispatchedAt:?string,previousPlanNumber:?string}> $replanMembers
     * @return array{byProduct:array<string,string>,allocations:list<array{deliveryRejectionReturnId:string,orderId:string,orderItemId:string,vehiclePlanOrderId:string,productId:string,qty:string}>}
     */
    private static function computeReplanStockReconsumption(array $replanMembers, string $planId, string $tenantId): array
    {
        if ($replanMembers === []) {
            return ['byProduct' => [], 'allocations' => []];
        }

        $membershipIds = array_column($replanMembers, 'vehicle_plan_order_id');
        $membershipPlaceholders = implode(',', array_fill(0, count($membershipIds), '?'));

        // Per-item immutable snapshot ceiling for these REPLAN memberships
        // — the ONLY items ever considered (never a dynamically-added one).
        $snapshotRows = Database::select(
            "SELECT vehicle_plan_order_id, order_id, order_item_id, planned_qty
               FROM vehicle_plan_order_items
              WHERE tenant_id = ? AND vehicle_plan_id = ? AND vehicle_plan_order_id IN ($membershipPlaceholders)",
            array_merge([$tenantId, $planId], $membershipIds)
        );
        if ($snapshotRows === []) {
            return ['byProduct' => [], 'allocations' => []];
        }

        $orderItemIds = array_values(array_unique(array_column($snapshotRows, 'order_item_id')));
        $oiPlaceholders = implode(',', array_fill(0, count($orderItemIds), '?'));

        // Every return SOURCE for these order items — not accepted at an attempt, and (P28b) expected back from a
        // trip's never-attempted quantity — with product_id derived server-side. Goods restocked from an expectation
        // must be deducted again when they go out on the next trip, exactly like restocked rejected goods; without this
        // they would leave the godown with no stock movement.
        $eventItemRows = self::returnSourcesForOrderItems($orderItemIds, $tenantId);
        if ($eventItemRows === []) {
            return ['byProduct' => [], 'allocations' => []];
        }

        $eventItemIds = array_column($eventItemRows, 'source_id');
        $eiPlaceholders = implode(',', array_fill(0, count($eventItemIds), '?'));

        // Every return record (active AND reversed) of these sources, deterministically ordered — the exact walk
        // order the allocation loop below relies on.
        $factRows = Database::select(
            "SELECT id, source_id, returned_qty, created_at, reversed_at
               FROM delivery_rejection_returns
              WHERE tenant_id = ? AND source_id IN ($eiPlaceholders)
              ORDER BY created_at ASC, id ASC",
            array_merge([$tenantId], $eventItemIds)
        );

        // Every PRIOR active reconsumption allocation against those same
        // return facts, so "unconsumed" already reflects earlier dispatches.
        $returnFactIds = array_column($factRows, 'id');
        $allocatedByReturnId = [];
        if ($returnFactIds !== []) {
            $rfPlaceholders = implode(',', array_fill(0, count($returnFactIds), '?'));
            $allocRows = Database::select(
                "SELECT delivery_rejection_return_id, COALESCE(SUM(qty), 0) AS allocated
                   FROM delivery_return_reconsumptions
                  WHERE tenant_id = ? AND reversed_at IS NULL AND delivery_rejection_return_id IN ($rfPlaceholders)
                  GROUP BY delivery_rejection_return_id",
                array_merge([$tenantId], $returnFactIds)
            );
            foreach ($allocRows as $row) {
                $allocatedByReturnId[$row['delivery_rejection_return_id']] = (string) $row['allocated'];
            }
        }

        $factsByEventItem = [];
        foreach ($factRows as $row) {
            $factsByEventItem[$row['source_id']][] = $row;
        }

        // Per order_item, the deterministically-ordered list of eligible
        // (fully-resolved source, unconsumed>0) return facts to allocate from.
        $eligibleByOrderItem = [];
        foreach ($eventItemRows as $ei) {
            $eventItemId = $ei['source_id'];
            $rejectedQty = (string) $ei['qty'];
            $facts = $factsByEventItem[$eventItemId] ?? [];

            $activeSum = '0';
            foreach ($facts as $f) {
                if ($f['reversed_at'] === null) {
                    $activeSum = Money::add($activeSum, (string) $f['returned_qty']);
                }
            }

            $isFullyResolved = $facts !== [] && Money::compare($activeSum, $rejectedQty) === 0;

            if ($facts !== [] && !$isFullyResolved) {
                // Defense-in-depth (§55) — structurally unreachable given snapshotOrderItems()'s own exclusion of any
                // item with an unresolved return source; if ever observed, fail the whole dispatch rather than
                // silently allocate a partial/incorrect amount.
                throw HttpException::conflict(
                    'Order item ' . $ei['order_item_id'] . ' has an unresolved rejected return and cannot be dispatched.'
                );
            }

            if (!$isFullyResolved) {
                continue;
            }

            foreach ($facts as $f) {
                if ($f['reversed_at'] !== null) {
                    continue;
                }
                $unconsumed = Money::sub((string) $f['returned_qty'], $allocatedByReturnId[$f['id']] ?? '0');
                if (Money::compare($unconsumed, '0') > 0) {
                    $eligibleByOrderItem[$ei['order_item_id']][] = [
                        'factId' => $f['id'],
                        'unconsumed' => $unconsumed,
                        'productId' => $ei['product_id'],
                    ];
                }
            }
        }

        $byProduct = [];
        $allocations = [];

        foreach ($snapshotRows as $snap) {
            $orderItemId = $snap['order_item_id'];
            $eligible = $eligibleByOrderItem[$orderItemId] ?? [];
            if ($eligible === []) {
                continue;
            }

            $unconsumedTotal = '0';
            foreach ($eligible as $e) {
                $unconsumedTotal = Money::add($unconsumedTotal, $e['unconsumed']);
            }

            $plannedQty = (string) $snap['planned_qty'];
            $needQty = Money::compare($plannedQty, $unconsumedTotal) < 0 ? $plannedQty : $unconsumedTotal;

            if (Money::compare($needQty, '0') <= 0) {
                continue;
            }

            foreach ($eligible as $e) {
                if (Money::compare($needQty, '0') <= 0) {
                    break;
                }
                $take = Money::compare($needQty, $e['unconsumed']) < 0 ? $needQty : $e['unconsumed'];
                if (Money::compare($take, '0') <= 0) {
                    continue;
                }

                $allocations[] = [
                    'deliveryRejectionReturnId' => $e['factId'],
                    'orderId' => $snap['order_id'],
                    'orderItemId' => $orderItemId,
                    'vehiclePlanOrderId' => $snap['vehicle_plan_order_id'],
                    'productId' => $e['productId'],
                    'qty' => $take,
                ];
                $byProduct[$e['productId']] = Money::add($byProduct[$e['productId']] ?? '0', $take);
                $needQty = Money::sub($needQty, $take);
            }
        }

        return ['byProduct' => $byProduct, 'allocations' => $allocations];
    }

    private static function isTransientDeadlock(\PDOException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;

        // 1213 = ER_LOCK_DEADLOCK, 1205 = ER_LOCK_WAIT_TIMEOUT — both
        // transient and safe to retry from scratch given the whole attempt
        // above already rolled back on failure. P28d: 1020 = ER_CHECKREAD
        // ("record has changed since last read"), raised by MariaDB's
        // snapshot isolation when a locking read meets a row another
        // transaction changed after this one's snapshot — equally transient.
        return $e->getCode() === '40001' || $driverCode === 1213 || $driverCode === 1205 || $driverCode === 1020;
    }

    /**
     * Vehicle Planning Phase 6D1 — DISPATCHED -> COMPLETED. An explicit,
     * SUPER_ADMIN-only trip-closure action: it never touches orders,
     * delivery_events, stock, invoices, payments, retailer outstanding, or
     * sales targets — it writes exactly one row, this plan's own.
     *
     * Identity/timestamp are always server-derived ($userId/$now below,
     * from Auth::id()/Clock::utc() in the caller) — never accepted from
     * the client, matching completed_by_user_id's own doc comment.
     *
     * Same bounded whole-attempt retry shape as dispatchPlan() (reusing
     * that method's own DISPATCH_MAX_ATTEMPTS/isTransientDeadlock() rather
     * than duplicating a second identical constant/method in this same
     * file) — only a genuine transient InnoDB deadlock/lock-wait is
     * retried; every HttpException below is thrown on the first attempt
     * exactly as raised, never silently retried.
     */
    public static function complete(string $planId, bool $acknowledged, ?string $completionNotes): array
    {
        $tenantId = Auth::tenantId();
        $userId = Auth::id();

        for ($attempt = 1; $attempt <= self::DISPATCH_MAX_ATTEMPTS; $attempt++) {
            try {
                return self::attemptComplete($planId, $tenantId, $userId, $acknowledged, $completionNotes);
            } catch (\PDOException $e) {
                if (!self::isTransientDeadlock($e)) {
                    throw $e;
                }
                if ($attempt === self::DISPATCH_MAX_ATTEMPTS) {
                    throw HttpException::conflict(
                        'Could not complete this plan because of a temporary database conflict. Please try again.'
                    );
                }
                usleep(50_000 * $attempt);
            }
        }

        // Unreachable — the loop above always returns or throws.
        throw HttpException::conflict('Could not complete this plan because of a temporary database conflict. Please try again.');
    }

    private static function attemptComplete(string $planId, string $tenantId, string $userId, bool $acknowledged, ?string $completionNotes): array
    {
        return Database::transaction(function () use ($planId, $tenantId, $userId, $acknowledged, $completionNotes): array {
            // Plan row locked FIRST — the same plan-row-before-order-row
            // order attemptDispatch() and every DriverPortalService write
            // method already use. This is what makes a concurrent second
            // completion, and a concurrent Driver delivery action (which
            // also locks the plan row first, in lockOwnedDispatchedPlan()),
            // serialize safely against this one rather than racing past it.
            $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
            if ($plan === null) {
                throw HttpException::notFound('Vehicle plan');
            }

            // Idempotent repeat: an already-COMPLETED plan returns the
            // ORIGINAL result verbatim — no second write, no second audit
            // row, and critically no metadata replacement even if THIS
            // call's own acknowledged/completionNotes differ from what was
            // recorded the first time. The completion snapshot is
            // immutable by construction: this early return is the only
            // thing that makes it so.
            if ($plan['status'] === 'COMPLETED') {
                return self::detail($planId);
            }

            if ($plan['status'] !== 'DISPATCHED') {
                throw HttpException::conflict(
                    'Only a DISPATCHED plan can be completed. This plan is '
                    . strtolower(str_replace('_', ' ', (string) $plan['status'])) . '.'
                );
            }

            // P28b recovery mode (ALL_PAUSED): completion writes expected returns and the go-live marker, so it waits.
            $control = self::p28bWritesControl(true);
            if ($control['writes_mode'] === 'ALL_PAUSED') {
                throw HttpException::conflict('This trip-reconciliation action is paused while trip stock reconciliation is checked. Nothing was '
                    . 'recorded; everything already recorded stays as it is. Try again once the office has resumed it.'
                    . (($control['note'] ?? '') !== '' ? ' (' . $control['note'] . ')' : ''));
            }

            $members = Database::select(
                'SELECT order_id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND tenant_id = :t AND removed_at IS NULL',
                ['p' => $planId, 't' => $tenantId]
            );
            $orderIds = array_column($members, 'order_id');
            sort($orderIds, SORT_STRING);

            if ($orderIds === []) {
                // Structurally unreachable today — dispatchPlan() requires
                // at least one PACKED order to ever reach DISPATCHED, and
                // no code path removes a dispatched plan's membership
                // (removeOrder() is DRAFT-only). Defensive guard only, per
                // the approved business rules, not a case this codebase
                // can currently produce.
                throw HttpException::businessRule('orderIds', 'This plan has no active orders and cannot be completed.');
            }

            // Deterministic id-ascending FOR UPDATE — identical technique
            // attemptDispatch() already uses, and load-bearing here for a
            // reason unique to completion: OrderService::transition() (the
            // generic Admin order-status endpoint) locks ONLY the orders
            // row, never vehicle_plans — so it is THIS lock, not the plan
            // lock above, that actually serializes a concurrent Admin
            // cancellation against completion's snapshot calculation. The
            // plan-row lock alone would not prevent a torn read here.
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            $lockParams = $orderIds;
            $lockParams[] = $tenantId;
            $orders = Database::select(
                "SELECT id, order_number, status FROM orders
                  WHERE id IN ($placeholders) AND tenant_id = ? AND deleted_at IS NULL
                    ORDER BY id ASC
                    FOR UPDATE",
                $lockParams
            );

            // Same shared reduction Phase 6C's deliveryProgress() uses,
            // re-queried fresh inside this locked transaction rather than
            // reused from any earlier, unlocked read — this transaction's
            // own locked view is the only one entitled to decide
            // completion.
            $eventRows = Database::select(
                'SELECT order_id, event_type, failure_reason, created_at FROM delivery_events
                  WHERE vehicle_plan_id = :p AND order_id IS NOT NULL
                  ORDER BY created_at ASC, order_event_seq ASC, id ASC',
                ['p' => $planId]
            );
            $latestEventByOrder = DeliveryProgressClassifier::latestEventByOrder($eventRows);

            $unresolved = [];
            $classifications = [];
            foreach ($orders as $order) {
                $latest = $latestEventByOrder[$order['id']] ?? null;
                $bucket = DeliveryProgressClassifier::classify($order['status'], $latest['event_type'] ?? null);
                $classifications[] = $bucket;

                if ($bucket === DeliveryProgressClassifier::PENDING || $bucket === DeliveryProgressClassifier::EXCEPTION) {
                    $unresolved[] = [
                        'orderId' => $order['id'],
                        'orderNumber' => $order['order_number'],
                        'status' => $order['status'],
                        'latestEventType' => $latest['event_type'] ?? null,
                        'latestEventReason' => $latest['failure_reason'] ?? null,
                        'latestEventAt' => $latest['created_at'] ?? null,
                    ];
                }
            }
            $tally = DeliveryProgressClassifier::tally($classifications);
            $clean = $tally[DeliveryProgressClassifier::PENDING] === 0 && $tally[DeliveryProgressClassifier::EXCEPTION] === 0;

            $trimmedNotes = $completionNotes !== null ? trim($completionNotes) : '';

            if (!$clean) {
                $errors = [];
                if (!$acknowledged) {
                    $errors['acknowledged'] = ['This plan has unresolved orders — acknowledge before completing.'];
                }
                if ($trimmedNotes === '') {
                    $errors['completionNotes'] = ['A completion note is required when unresolved orders remain.'];
                }
                if ($errors !== []) {
                    throw HttpException::validation($errors);
                }
            }

            $snapshotJson = $unresolved === [] ? null : json_encode($unresolved, JSON_THROW_ON_ERROR);

            // P28b — expected returns for every planned quantity this trip never actioned (same transaction, same
            // plan + order locks as the completion itself; no driver write can interleave).
            $expected = self::writeTripReturnExpectations($planId, $tenantId, $userId, $orders, $plan['loading_evidence'] ?? null);
            $now = Clock::utc();

            Database::update('vehicle_plans', [
                'status' => 'COMPLETED',
                'completed_at' => $now,
                'completed_by_user_id' => $userId,
                'completion_notes' => $trimmedNotes !== '' ? $trimmedNotes : null,
                'completion_snapshot' => $snapshotJson,
                // P28b go-live boundary marker: this trip's unactioned goods are recorded (possibly none).
                'trip_returns_recorded_at' => $now,
            ], 'id = :id', ['id' => $planId]);

            if ($expected !== []) {
                Audit::record('trip_return_expected', 'vehicle_plan', $planId,
                    'Expected back from ' . $plan['plan_number'] . ': ' . count($expected) . ' line(s) never attempted',
                    ['lines' => $expected]);
            }

            Audit::record(
                'completed', 'vehicle_plan', $planId,
                'Vehicle plan ' . $plan['plan_number'] . ' completed'
                    . ($unresolved !== [] ? ' with ' . count($unresolved) . ' unresolved order(s)' : ''),
                $unresolved !== [] ? ['unresolvedOrders' => $unresolved] : null
            );

            return self::detail($planId);
        });
    }

    /**
     * P28b — at Complete Plan, records what each trip line never actioned:
     *   U = planned (this trip's snapshot; legacy membership fallback = order quantity)
     *       − delivered on THIS trip − not accepted at THIS trip's attempts,
     * one trip_return_expectations row per (membership, order item) with U > 0. Not-accepted quantity keeps its own
     * attempt-linked return records and is never copied here, so nothing is counted twice; no delivery attempt is
     * created. Skipped: cancelled and fully delivered orders, and lines where delivered +
     * not accepted exceed planned (inconsistent history — shown in the trip view, never guessed).
     * Caller holds the plan row lock and every member order's row lock (attemptComplete()).
     *
     * @param list<array<string,mixed>> $orders locked order rows (id, order_number, status)
     * @return list<array<string,mixed>> the rows written (for the audit entry)
     */
    /**
     * P28d — what this dispatch records about loading, or a refusal. Null = nothing to record: the database has no M14
     * (older test databases) and no check or bypass was asked for — dispatch then behaves exactly as before P28d. Kept
     * here (not in TripLoadingService) so suites that load this file without the autoloader never reach the new class
     * unless P28d is in play.
     *
     * @return array{evidence:string,checkId:?string,bypassWindowId:?string,label:string}|null
     */
    private static function loadingDecision(array $plan, string $tenantId, ?string $loadingCheckId, bool $emergencyBypass): ?array
    {
        if (!array_key_exists('loading_evidence', $plan)) {
            if ($loadingCheckId !== null || $emergencyBypass) {
                throw HttpException::conflict('Loading confirmation is not available on this server yet.');
            }

            return null;
        }
        if ($loadingCheckId === null && !$emergencyBypass && self::loadingGateGoLiveAt() === null) {
            return ['evidence' => 'NOT_RECORDED', 'checkId' => null, 'bypassWindowId' => null, 'label' => 'not recorded'];
        }

        return TripLoadingService::decideForDispatch($plan, $tenantId, $loadingCheckId, $emergencyBypass);
    }

    /** P28d — the loading gate's go-live from the P28b control row; null when not live or M14 is absent. */
    private static function loadingGateGoLiveAt(): ?string
    {
        try {
            $v = Database::scalar('SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1');
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }

            return null;
        }

        return $v === null || $v === false ? null : (string) $v;
    }

    /**
     * P28d — every write that can change what the trip carries bumps the plan's content version and supersedes its
     * active loading check, in the same transaction, under the plan row lock the caller already holds. Databases without
     * M14 (older test databases) have neither column nor table: nothing to do there.
     */
    private static function bumpContentVersion(string $planId, string $reason): void
    {
        try {
            Database::run('UPDATE vehicle_plans SET content_version = content_version + 1 WHERE id = :id', ['id' => $planId]);
            Database::run(
                'UPDATE vehicle_plan_loading_checks SET superseded_at = UTC_TIMESTAMP(3), superseded_reason = :r, active_marker = NULL
                  WHERE vehicle_plan_id = :p AND active_marker = 1',
                ['r' => $reason, 'p' => $planId]
            );
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
        }
    }

    /**
     * P28b recovery mode — M12's control row, read exactly like DeliveryReturnService::control() (kept local: older
     * suites load this file on its own). A missing row/table reads as writes active.
     *
     * @return array{writes_mode:string,note:?string}
     */
    private static function p28bWritesControl(bool $lockShared): array
    {
        try {
            $row = Database::selectOne('SELECT writes_mode, note FROM trip_reconciliation_control WHERE id = 1' . ($lockShared ? ' LOCK IN SHARE MODE' : ''));
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42S02') {
                throw $e;
            }
            $row = null;
        }

        return ['writes_mode' => (string) ($row['writes_mode'] ?? 'ACTIVE'), 'note' => $row['note'] ?? null];
    }

    private static function writeTripReturnExpectations(string $planId, string $tenantId, string $userId, array $orders, ?string $loadingEvidence = null): array
    {
        $statusById = array_column($orders, 'status', 'id');
        $members = Database::select(
            'SELECT id, order_id FROM vehicle_plan_orders
              WHERE vehicle_plan_id = :p AND tenant_id = :t AND removed_at IS NULL AND released_for_replan_at IS NULL',
            ['p' => $planId, 't' => $tenantId]
        );
        $written = [];
        foreach ($members as $m) {
            // CANCELLED: the cancellation already credited the stock. DELIVERED: everything ordered reached the customer
            // (also covers the older whole-order Delivered route, which records no product lines).
            if (in_array($statusById[$m['order_id']] ?? null, ['CANCELLED', 'DELIVERED'], true)) {
                continue;
            }
            $items = Database::select(
                'SELECT id, product_id, unit_code, quantity FROM order_items WHERE order_id = :o ORDER BY id',
                ['o' => $m['order_id']]
            );
            $snapshot = [];
            foreach (Database::select(
                'SELECT order_item_id, planned_qty FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m AND tenant_id = :t',
                ['m' => $m['id'], 't' => $tenantId]
            ) as $row) {
                $snapshot[$row['order_item_id']] = (string) $row['planned_qty'];
            }
            $trip = [];
            foreach (Database::select(
                'SELECT dei.order_item_id, COALESCE(SUM(dei.delivered_qty), 0) AS d, COALESCE(SUM(dei.rejected_qty), 0) AS a
                   FROM delivery_event_items dei
                   JOIN delivery_events de ON de.id = dei.delivery_event_id
                  WHERE de.tenant_id = :t AND de.vehicle_plan_id = :p AND de.order_id = :o
                  GROUP BY dei.order_item_id',
                ['t' => $tenantId, 'p' => $planId, 'o' => $m['order_id']]
            ) as $row) {
                $trip[$row['order_item_id']] = $row;
            }
            foreach ($items as $oi) {
                $planned = $snapshot !== [] ? ($snapshot[$oi['id']] ?? '0') : (string) $oi['quantity'];
                $d = (string) ($trip[$oi['id']]['d'] ?? '0');
                $a = (string) ($trip[$oi['id']]['a'] ?? '0');
                $u = Money::sub(Money::sub($planned, $d), $a);
                if (Money::compare($u, '0') <= 0) {
                    continue;
                }
                $row = [
                    'id' => Uuid::v4(),
                    'tenant_id' => $tenantId,
                    'vehicle_plan_id' => $planId,
                    'vehicle_plan_order_id' => $m['id'],
                    'order_id' => $m['order_id'],
                    'order_item_id' => $oi['id'],
                    'product_id' => $oi['product_id'],
                    'unit_code' => $oi['unit_code'],
                    'planned_qty' => Money::weight($planned),
                    'delivered_qty' => Money::weight($d),
                    'not_accepted_qty' => Money::weight($a),
                    'expected_qty' => Money::weight($u),
                    'created_by_user_id' => $userId,
                ];
                // P28d — the trip's loading was confirmed (loaded = planned in v1, so the quantity is the same).
                if ($loadingEvidence === 'CONFIRMED') {
                    $row['quantity_basis'] = 'LOADED_CONFIRMED';
                }
                Database::insert('trip_return_expectations', $row);
                $written[] = ['orderId' => $m['order_id'], 'orderItemId' => $oi['id'], 'expectedQty' => Money::toFloat($u), 'unit' => $oi['unit_code']];
            }
        }

        return $written;
    }

    /**
     * Aggregate totals over this plan's currently-active (removed_at IS
     * NULL) orders — released-for-replan memberships (Phase 7E3B) are
     * included, exactly like every other historical read here; this never
     * filters on active_order_id.
     *
     * Vehicle Planning Phase 7E3C1 — orderCount/retailerCount/totalValue
     * stay membership/order-count and ORIGINAL order-amount semantics,
     * completely unchanged (see VehiclePlanSnapshotReadService's own
     * docblock for why amount is deliberately out of that class's scope).
     * totalQuantity/totalWeightKg/totalVolumeLtr now mean "planned for
     * THIS trip" — sourced from VehiclePlanSnapshotReadService's
     * membership-level legacy/snapshot fallback rule, never from
     * orders.total_quantity/total_weight_kg/total_volume_ltr directly.
     * Proven a byte-identical no-op for every currently-reachable
     * membership (legacy: falls back to the same order_items values this
     * method used to read directly; first-time snapshot: proven equal to
     * the original values at write time, Phase 7E2C) — this is genuinely
     * new information only once a real re-plan membership can exist
     * (Phase 7E3D, not yet).
     */
    public static function summary(string $planId): array
    {
        $tenantId = Auth::tenantId();

        $row = Database::selectOne(
            'SELECT COUNT(DISTINCT vpo.order_id) AS order_count,
                    COUNT(DISTINCT o.retailer_id) AS retailer_count,
                    COALESCE(SUM(o.total_amount), 0) AS total_value
               FROM vehicle_plan_orders vpo
               JOIN orders o ON o.id = vpo.order_id
              WHERE vpo.vehicle_plan_id = :p AND vpo.removed_at IS NULL',
            ['p' => $planId]
        );

        $tripTotals = VehiclePlanSnapshotReadService::totalsForPlan($planId, $tenantId);

        return [
            'orderCount' => (int) $row['order_count'],
            'retailerCount' => (int) $row['retailer_count'],
            'totalValue' => Money::toFloat((string) $row['total_value']),
            'totalQuantity' => Money::toFloat($tripTotals['totalQuantity']),
            'totalWeightKg' => Money::toFloat($tripTotals['totalWeightKg']),
            'totalVolumeLtr' => Money::toFloat($tripTotals['totalVolumeLtr']),
        ];
    }

    /**
     * Grouped by product. Vehicle Planning Phase 7E3C1 — product IDENTITY
     * (product_id/product_name/sku/unit) still always comes from
     * order_items' own snapshot columns (immune to a later product-master
     * edit, unchanged reasoning); trip QUANTITY now comes from
     * VehiclePlanSnapshotReadService's membership-level fallback rule
     * instead of order_items.quantity/weight_kg/volume_ltr directly — see
     * summary()'s own doc comment for the identical no-op proof.
     */
    public static function productLoadingSummary(string $planId): array
    {
        $tenantId = Auth::tenantId();

        $rows = VehiclePlanSnapshotReadService::productLoadingForPlan($planId, $tenantId);

        return array_map(static fn (array $r): array => [
            'productId' => $r['productId'],
            'productName' => $r['productName'],
            'sku' => $r['sku'],
            'unit' => $r['unit'],
            'totalQuantity' => Money::toFloat($r['totalQuantity']),
            'totalWeightKg' => Money::toFloat($r['totalWeightKg']),
            'totalVolumeLtr' => Money::toFloat($r['totalVolumeLtr']),
        ], $rows);
    }

    public static function detail(string $planId): array
    {
        $tenantId = Auth::tenantId();

        $plan = Database::selectOne(
            'SELECT vp.*, r.name AS primary_route_name, a.name AS primary_area_name,
                    cu.name AS completed_by_name
               FROM vehicle_plans vp
               LEFT JOIN routes r ON r.id = vp.primary_route_id
               LEFT JOIN areas a ON a.id = vp.primary_area_id
               LEFT JOIN users cu ON cu.id = vp.completed_by_user_id
              WHERE vp.id = :id AND vp.tenant_id = :t',
            ['id' => $planId, 't' => $tenantId]
        );

        if ($plan === null) {
            throw HttpException::notFound('Vehicle plan');
        }

        $summary = self::summary($planId);
        $maxWeight = (float) $plan['vehicle_max_weight_kg'];
        $maxVolume = (float) $plan['vehicle_max_volume_ltr'];

        $orders = Database::select(
            'SELECT vpo.sequence_no, vpo.order_id, vpo.route_id, vpo.route_name, vpo.area_id, vpo.area_name,
                    vpo.retailer_id, vpo.vehicle_plan_stop_id, vpo.retailer_name, vpo.retailer_code, vpo.delivery_address,
                    o.order_number, o.status AS order_status, o.delivered_at,
                    o.total_amount, o.total_quantity, o.total_weight_kg, o.total_volume_ltr
               FROM vehicle_plan_orders vpo
               JOIN orders o ON o.id = vpo.order_id
              WHERE vpo.vehicle_plan_id = :p AND vpo.removed_at IS NULL
              ORDER BY vpo.sequence_no ASC',
            ['p' => $planId]
        );

        // Vehicle Planning Phase 7E3C1 — per-order TRIP quantity/weight/
        // volume, membership-level legacy/snapshot fallback (see
        // VehiclePlanSnapshotReadService's own docblock). o.total_amount
        // above stays the per-order field source for 'amount' below,
        // unchanged — see that same docblock for why amount is
        // deliberately out of this service's scope.
        $tripTotalsByOrder = VehiclePlanSnapshotReadService::totalsByOrderForPlan($planId, $tenantId);

        // Vehicle Planning Phase 6C — one query, reduced to "latest event
        // per order" and reused by both the per-order fields below AND
        // deliveryProgress()'s classification, rather than each fetching
        // delivery_events separately.
        $eventRows = Database::select(
            'SELECT order_id, event_type, failure_reason, notes, created_at FROM delivery_events
              WHERE vehicle_plan_id = :p AND order_id IS NOT NULL
              ORDER BY created_at ASC, order_event_seq ASC, id ASC',
            ['p' => $planId]
        );
        $latestEventByOrder = DeliveryProgressClassifier::latestEventByOrder($eventRows);

        // Vehicle Planning Phase 6E3 — one extra query, batched across every
        // order on the page rather than N+1'd, exactly like
        // $eventRows/$latestEventByOrder immediately above. See
        // PodEvidenceService::derivePodStatus()'s own doc comment for why
        // this is evidence-count-based only, never inferred from notes.
        $podEvidenceTypesByOrder = PodEvidenceService::attachedEvidenceTypesByOrder(
            array_column($orders, 'order_id'), $tenantId
        );
        // Vehicle Planning Phase 6E3A — structured POD evidence exceptions.
        $podExceptionsByOrder = PodEvidenceService::deliveredExceptionFlagsByOrder(
            array_column($orders, 'order_id'), $tenantId
        );

        // Vehicle Planning Phase 5B — one extra query, grouped in PHP below
        // rather than N+1'd, to attach each stop's member order ids.
        $stopRows = Database::select(
            'SELECT id, retailer_id, delivery_address_id, sequence_no, retailer_name, retailer_code,
                    delivery_address, latitude, longitude
               FROM vehicle_plan_stops
              WHERE vehicle_plan_id = :p
              ORDER BY sequence_no ASC',
            ['p' => $planId]
        );

        $out = Presenter::row($plan);
        // Vehicle Planning Phase 6D1 — Presenter::row() already camelCases
        // completedByUserId/completionNotes/completedByName verbatim from
        // $plan (all part of the SELECT vp.*/JOIN above); completionSnapshot
        // alone needs an explicit override here, from the stored LONGTEXT
        // JSON string to a real decoded array (or null), matching every
        // other structured field this API returns.
        $out['completionSnapshot'] = $plan['completion_snapshot'] !== null
            ? json_decode((string) $plan['completion_snapshot'], true, flags: JSON_THROW_ON_ERROR)
            : null;
        $out['summary'] = $summary;
        $out['capacity'] = [
            'maxWeightKg' => $maxWeight,
            'maxVolumeLtr' => $maxVolume,
            // NULL/N-A, never a divide-by-zero, when capacity isn't configured.
            'weightUtilization' => $maxWeight > 0 ? round($summary['totalWeightKg'] / $maxWeight * 100, 2) : null,
            'volumeUtilization' => $maxVolume > 0 ? round($summary['totalVolumeLtr'] / $maxVolume * 100, 2) : null,
            // Warning-only signal, never a save/PLANNED blocker — see the
            // controller/service: neither create(), update() nor
            // transitionToPlanned() consult this.
            'weightOverCapacity' => $maxWeight > 0 && $summary['totalWeightKg'] > $maxWeight,
            'volumeOverCapacity' => $maxVolume > 0 && $summary['totalVolumeLtr'] > $maxVolume,
        ];
        // Vehicle Planning Phase 7E3G — previousPlanNumber, one batched
        // query for the whole plan (never one per order row), reusing the
        // exact same shape VehiclePlanController::previousPlanNumbers()
        // already established and proved for eligibleOrders(): the most
        // recently released historical membership's own plan number,
        // ORDER BY released_for_replan_at DESC picking the latest release
        // in a chain, never Plan A hardcoded. Purely additive display —
        // never affects quantity/weightKg/volumeLtr (already snapshot-aware
        // since Phase 7E3C1) or any other field above.
        $previousPlanNumberByOrder = self::previousPlanNumbersForOrders(
            array_column($orders, 'order_id'), $tenantId
        );

        $out['orders'] = array_map(static function (array $row) use ($latestEventByOrder, $podEvidenceTypesByOrder, $podExceptionsByOrder, $tripTotalsByOrder, $previousPlanNumberByOrder): array {
            $latest = $latestEventByOrder[$row['order_id']] ?? null;
            // Defensive fallback only — every active membership row here
            // always has a corresponding entry (its order_items always
            // produce at least the legacy branch); never expected to miss.
            $trip = $tripTotalsByOrder[$row['order_id']] ?? ['totalQuantity' => '0', 'totalWeightKg' => '0', 'totalVolumeLtr' => '0'];

            return [
                'sequence' => (int) $row['sequence_no'],
                'orderId' => $row['order_id'],
                'orderNumber' => $row['order_number'],
                'status' => $row['order_status'],
                'retailer' => ['id' => $row['retailer_id'], 'name' => $row['retailer_name'], 'code' => $row['retailer_code']],
                'route' => $row['route_id'] !== null ? ['id' => $row['route_id'], 'name' => $row['route_name']] : null,
                'area' => $row['area_id'] !== null ? ['id' => $row['area_id'], 'name' => $row['area_name']] : null,
                'deliveryAddress' => $row['delivery_address'],
                'amount' => Money::toFloat((string) $row['total_amount']),
                'quantity' => Money::toFloat($trip['totalQuantity']),
                'weightKg' => Money::toFloat($trip['totalWeightKg']),
                'volumeLtr' => Money::toFloat($trip['totalVolumeLtr']),
                // Vehicle Planning Phase 6C — Admin read-only delivery-state
                // fields. deliveredAt/status are the authoritative source
                // (orders table); latestEvent/needsReconciliation are
                // supporting evidence from delivery_events, same convention
                // DriverPortalService's own presentDeliveryOrder() already
                // established for the Driver side.
                'deliveredAt' => $row['delivered_at'],
                'latestEvent' => $latest === null ? null : [
                    'type' => $latest['event_type'],
                    'occurredAt' => $latest['created_at'],
                    'reason' => $latest['failure_reason'],
                    'notes' => $latest['notes'],
                ],
                'needsReconciliation' => DeliveryProgressClassifier::needsReconciliation(
                    $row['order_status'], $latest['event_type'] ?? null
                ),
                // Vehicle Planning Phase 6E3 — Admin POD review. See
                // PodEvidenceService::derivePodStatus()'s own doc comment:
                // evidence-count-based only, never inferred from notes.
                'podStatus' => PodEvidenceService::derivePodStatus(
                    (string) $row['order_status'],
                    $podEvidenceTypesByOrder[$row['order_id']] ?? [],
                    $podExceptionsByOrder[$row['order_id']] ?? []
                ),
                // Vehicle Planning Phase 7E3G — null for a first-time order
                // that was never released/re-planned; the most recently
                // released historical plan's own number otherwise.
                'previousPlanNumber' => $previousPlanNumberByOrder[$row['order_id']] ?? null,
            ];
        }, $orders);

        $orderIdsByStop = [];
        foreach ($orders as $row) {
            if ($row['vehicle_plan_stop_id'] !== null) {
                $orderIdsByStop[$row['vehicle_plan_stop_id']][] = $row['order_id'];
            }
        }

        $out['stops'] = array_map(static fn (array $stop): array => [
            'id' => $stop['id'],
            'sequence' => (int) $stop['sequence_no'],
            'retailer' => ['id' => $stop['retailer_id'], 'name' => $stop['retailer_name'], 'code' => $stop['retailer_code']],
            'deliveryAddressId' => $stop['delivery_address_id'],
            'deliveryAddress' => $stop['delivery_address'],
            'latitude' => $stop['latitude'] !== null ? (float) $stop['latitude'] : null,
            'longitude' => $stop['longitude'] !== null ? (float) $stop['longitude'] : null,
            'orderIds' => $orderIdsByStop[$stop['id']] ?? [],
        ], $stopRows);

        $out['productLoadingSummary'] = self::productLoadingSummary($planId);
        $out['deliveryProgress'] = self::deliveryProgress($planId, $orders, $stopRows, $latestEventByOrder);
        $out['deliveryEvents'] = self::deliveryEvents($planId);

        return $out;
    }

    /**
     * Vehicle Planning Phase 7E3G — the most recently released historical
     * membership's own plan number, for every given order, in one batched
     * query. Similar in spirit to VehiclePlanController::previousPlanNumbers()
     * (that method stays private to the controller and is never called from
     * here — this is a deliberate, small, read-only duplication of an
     * already-proven query shape, not a shared extraction;
     * VehiclePlanController.php is outside this phase's own file scope).
     * ORDER BY released_for_replan_at DESC picks the LATEST release in a
     * repeated re-plan chain, never the original Plan A.
     *
     * Tiebreak is `vpo.created_at DESC`, NOT `vpo.id DESC` — see
     * DeliveryReconciliationService::forOrder()'s own matching doc comment
     * (Phase 7E3G) for why: released_for_replan_at is stamped via
     * Clock::utc() (SECOND precision only), so two releases of the same
     * order within one second would tie on it alone; `id` is a random
     * UUIDv4 with zero correlation to real chronology, but `created_at` is
     * MySQL's own DEFAULT CURRENT_TIMESTAMP(3) and a later-created
     * membership is structurally always created after the one it replaced.
     *
     * @param list<string> $orderIds
     * @return array<string,string> order_id => plan_number, absent entirely for an order never released
     */
    private static function previousPlanNumbersForOrders(array $orderIds, string $tenantId): array
    {
        if ($orderIds === []) {
            return [];
        }

        $orderIds = array_values(array_unique($orderIds));
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));

        $rows = Database::select(
            "SELECT vpo.order_id, vp.plan_number
               FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = ? AND vpo.order_id IN ($placeholders) AND vpo.released_for_replan_at IS NOT NULL
              ORDER BY vpo.order_id ASC, vpo.released_for_replan_at DESC, vpo.created_at DESC",
            array_merge([$tenantId], $orderIds)
        );

        $out = [];
        foreach ($rows as $row) {
            // First row seen per order_id is the most recent, by the ORDER BY above.
            $out[$row['order_id']] ??= $row['plan_number'];
        }

        return $out;
    }

    /**
     * Admin delivery-progress summary — Vehicle Planning Phase 6A
     * foundation. Every figure here is derived live from orders.status
     * (the one authoritative source) and delivery_events (supporting
     * evidence for exceptions/arrival) — never a separately maintained
     * counter that could drift from the truth, matching how every other
     * figure on this page (summary(), capacity) already works. On every
     * plan today this returns all-zero exceptions/delivered/arrived
     * figures (no Phase 6B write endpoint exists yet to produce a
     * delivery_events row, and no order has ever reached DELIVERED via
     * this plan's own driver flow) — that is the correct, honest answer
     * for a plan with no delivery activity recorded yet, not an error.
     *
     * @param list<array<string,mixed>> $orders detail()'s own already-fetched vehicle_plan_orders rows (order_status included)
     * @param list<array<string,mixed>> $stopRows detail()'s own already-fetched vehicle_plan_stops rows
     */
    /**
     * @param array<string,array<string,mixed>> $latestEventByOrder order_id => latest delivery_events row — detail()'s own already-fetched, already-reduced map (DeliveryProgressClassifier::latestEventByOrder()), reused here rather than re-querying.
     */
    private static function deliveryProgress(string $planId, array $orders, array $stopRows, array $latestEventByOrder): array
    {
        $arrivedStops = (int) Database::scalar(
            "SELECT COUNT(*) FROM delivery_events WHERE vehicle_plan_id = :p AND event_type = 'ARRIVED'",
            ['p' => $planId]
        );

        // Classification only, via the shared rule (Vehicle Planning Phase
        // 6C) — VehiclePlanController's new batched list aggregation calls
        // the exact same DeliveryProgressClassifier::classify() so the two
        // can never quietly compute two different answers.
        $classifications = array_map(
            static fn (array $order): string => DeliveryProgressClassifier::classify(
                $order['order_status'], $latestEventByOrder[$order['order_id']]['event_type'] ?? null
            ),
            $orders
        );
        $tally = DeliveryProgressClassifier::tally($classifications);

        return [
            'totalStops' => count($stopRows),
            'stopsArrived' => $arrivedStops,
            'totalOrders' => count($orders),
            'delivered' => $tally[DeliveryProgressClassifier::DELIVERED],
            'pending' => $tally[DeliveryProgressClassifier::PENDING],
            'exceptions' => $tally[DeliveryProgressClassifier::EXCEPTION],
            'cancelled' => $tally[DeliveryProgressClassifier::CANCELLED],
        ];
    }

    /**
     * Vehicle Planning Phase 6C — Admin-facing delivery-event history for
     * one plan. Read-only; tenant scoping is inherited from detail()'s own
     * `vp.tenant_id = :t` lookup — a nonexistent or cross-tenant plan id
     * throws notFound() before this method is ever reached, so no separate
     * tenant check is needed here.
     *
     * Deliberately excludes idempotency_key/request_fingerprint (internal
     * replay-safety plumbing, never any client's business), recorded_by_
     * user_id (redundant with the driver's own name/code below), recipient_
     * phone (more sensitive than the recipient NAME this phase's brief
     * actually asks for, with no demonstrated reconciliation need), and
     * latitude/longitude (columns exist on the table but no Phase 6B write
     * method has ever populated them — always NULL today, nothing to show).
     *
     * Shows EVERY event ever recorded for this plan, including one for an
     * order later removed from the plan (vehicle_plan_orders.removed_at) —
     * a driver genuinely visited/attempted that stop while it was on the
     * trip, and a later administrative removal doesn't erase that history.
     * This is the opposite filter from deliveryProgress()/detail()'s own
     * `orders` array, which DOES exclude removed assignments — active
     * progress counts and historical event visibility are deliberately
     * different questions.
     *
     * HISTORY_LIMIT is a defensive cap, not an expected ceiling — a single
     * plan's real event count (one row per Arrived/Delivered/Failed/
     * Skipped tap across a page's worth of stops) stays far below it in
     * practice. `hasMore` reports honestly if it was ever hit rather than
     * silently truncating.
     */
    private const HISTORY_LIMIT = 500;

    private static function deliveryEvents(string $planId): array
    {
        $rows = self::fetchEventPage($planId, null, self::HISTORY_LIMIT);

        return self::presentEventPage($rows, self::HISTORY_LIMIT);
    }

    /**
     * Vehicle Planning Phase 6C (history-pagination gate) — the read-only
     * retrieval path for events beyond detail()'s own embedded first
     * HISTORY_LIMIT rows. A genuinely separate entry point (not merely
     * detail() with an optional parameter) so re-fetching more history
     * never re-transfers the whole plan (capacity/summary/orders/stops)
     * on every "Load More" — only the events envelope itself.
     *
     * Tenant-scoped independently of detail() (this can be called without
     * ever going through detail() first) — the plan existence/tenant check
     * below is the SAME shape detail() itself uses, not a shortcut.
     *
     * @throws HttpException notFound() for a nonexistent, cross-tenant, or malformed-cursor request — never a silently-empty page, which would look identical to "no more history" and hide a real client bug.
     */
    public static function deliveryEventsPage(string $planId, string $cursor): array
    {
        $tenantId = Auth::tenantId();

        $exists = Database::scalar(
            'SELECT 1 FROM vehicle_plans WHERE id = :id AND tenant_id = :t',
            ['id' => $planId, 't' => $tenantId]
        );
        if ($exists === null) {
            throw HttpException::notFound('Vehicle plan');
        }

        $after = self::decodeEventsCursor($cursor);
        $rows = self::fetchEventPage($planId, $after, self::HISTORY_LIMIT);

        return self::presentEventPage($rows, self::HISTORY_LIMIT);
    }

    /**
     * @param array{createdAt:string,id:string}|null $after decoded cursor — null fetches from the very top (detail()'s own first page)
     * @return list<array<string,mixed>> up to $limit+1 raw rows (the extra row is the hasMore probe, trimmed by presentEventPage())
     */
    private static function fetchEventPage(string $planId, ?array $after, int $limit): array
    {
        $where = 'de.vehicle_plan_id = :p';
        $params = ['p' => $planId];

        if ($after !== null) {
            // Row-value comparison — MySQL/MariaDB both support this
            // directly, and it is exactly "everything strictly after this
            // row in the same created_at DESC, id DESC order", the
            // standard keyset-pagination idiom (no OFFSET, so performance
            // and correctness don't degrade as an Admin pages deeper).
            $where .= ' AND (de.created_at, de.id) < (:cCreatedAt, :cId)';
            $params['cCreatedAt'] = $after['createdAt'];
            $params['cId'] = $after['id'];
        }

        return Database::select(
            sprintf(
                'SELECT de.id, de.event_type, de.order_id, de.vehicle_plan_stop_id,
                        de.created_at, de.failure_reason, de.notes, de.recipient_name,
                        d.name AS driver_name, d.code AS driver_code
                   FROM delivery_events de
                   LEFT JOIN drivers d ON d.id = de.recorded_by_driver_id
                  WHERE %s
                  ORDER BY de.created_at DESC, de.order_event_seq DESC, de.id DESC
                  LIMIT %d',
                $where,
                $limit + 1
            ),
            $params
        );
    }

    private static function presentEventPage(array $rows, int $limit): array
    {
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $events = array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'eventType' => $row['event_type'],
            'orderId' => $row['order_id'],
            'vehiclePlanStopId' => $row['vehicle_plan_stop_id'],
            'driverName' => $row['driver_name'],
            'driverCode' => $row['driver_code'],
            'occurredAt' => $row['created_at'],
            'failureReason' => $row['failure_reason'],
            'notes' => $row['notes'],
            'recipientName' => $row['recipient_name'],
        ], $rows);

        return [
            'total' => count($events),
            'hasMore' => $hasMore,
            'nextCursor' => $hasMore ? self::encodeEventsCursor($rows[count($rows) - 1]) : null,
            'events' => $events,
        ];
    }

    /** Opaque to the client by convention (base64), never parsed client-side — just handed back verbatim as the next page's `cursor`. */
    private static function encodeEventsCursor(array $lastRow): string
    {
        return base64_encode($lastRow['created_at'] . '|' . $lastRow['id']);
    }

    /** @return array{createdAt:string,id:string} */
    private static function decodeEventsCursor(string $cursor): array
    {
        $decoded = base64_decode($cursor, true);
        if ($decoded === false || !str_contains($decoded, '|')) {
            throw HttpException::validation(['cursor' => ['This cursor is invalid or has expired.']]);
        }

        [$createdAt, $id] = explode('|', $decoded, 2);
        if ($createdAt === '' || $id === '') {
            throw HttpException::validation(['cursor' => ['This cursor is invalid or has expired.']]);
        }

        return ['createdAt' => $createdAt, 'id' => $id];
    }

    // -----------------------------------------------------------------

    /**
     * Add (or reactivate) one order onto a plan already known to be DRAFT —
     * shared by create()'s initial batch and the standalone addOrder()
     * endpoint, so both go through the exact same validation, snapshot and
     * invariant-maintenance path.
     *
     * @param array{id:string,tenant_id:string,plan_number:string} $plan minimal shape — only what this needs
     */
    private static function addOrderToPlan(array $plan, string $orderId): void
    {
        $tenantId = $plan['tenant_id'];

        /*
         * Locked before anything else is checked — this is what makes two
         * simultaneous attempts to plan the SAME order serialise on it, so
         * the "already active elsewhere" pre-check below is never racing
         * another request reading the same stale answer. The DB's own
         * UNIQUE(tenant_id, active_order_id) is still the final guarantee;
         * this lock is what turns that into a clean 409 in the common case
         * instead of a raw duplicate-key error.
         */
        $order = Database::lockRow('orders', $orderId, $tenantId);
        if ($order === null || $order['deleted_at'] !== null) {
            throw HttpException::notFound('Order');
        }

        // Vehicle Planning Phase 7E3D — FIRST_TIME (APPROVED/PACKED,
        // ORDER_ELIGIBLE_STATUSES, unchanged) and REPLAN (OUT_FOR_DELIVERY,
        // a released order being re-planned) are two explicit, separate
        // branches — never a single widened status list. See
        // assertReplanEligible()'s own doc comment for exactly what it
        // checks and, just as importantly, what it deliberately leaves to
        // the existing $activeElsewhere/same-plan checks below instead of
        // duplicating them.
        $isReplan = $order['status'] === 'OUT_FOR_DELIVERY';

        // P35 — a new first-time assignment needs the order Packed (READY_FOR_ASSIGNMENT_STATUS), the same rule the
        // eligible-orders list uses; an Approved order is no longer accepted. A repeat add of an order already active on
        // this same plan stays the no-op it always was (checked first, so a plan saved before P35 with an Approved
        // member is not broken by a client retry).
        if (!$isReplan && $order['status'] !== self::READY_FOR_ASSIGNMENT_STATUS) {
            $alreadyHere = Database::scalar(
                'SELECT 1 FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o AND active_order_id = :o2',
                ['p' => $plan['id'], 'o' => $orderId, 'o2' => $orderId]
            ) !== null;
            if ($alreadyHere) {
                return;
            }
            throw HttpException::businessRule('orderIds', 'Order ' . $order['order_number'] . ' '
                . self::notReadyReason((string) $order['status']) . '.');
        }

        if ($isReplan) {
            self::assertReplanEligible($tenantId, $orderId, $order);
        }

        $existingForThisPlan = Database::selectOne(
            'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
            ['p' => $plan['id'], 'o' => $orderId]
        );

        // Already active in this exact plan — treat a repeat add as a no-op
        // rather than an error, so a client retry is always safe. A
        // released-for-replan row (Vehicle Planning Phase 7E3B) does NOT
        // count as "already active" here even though its own removed_at is
        // also NULL — see the explicit rejection immediately below for why.
        if ($existingForThisPlan !== null && $existingForThisPlan['removed_at'] === null
            && $existingForThisPlan['released_for_replan_at'] === null) {
            return;
        }

        // Vehicle Planning Phase 7E3B — narrow defensive hardening, not a
        // live bug fix: a membership already released for re-planning must
        // NEVER be reactivated as a new trip on the SAME plan it was
        // released from — that would silently reuse Plan A's own historical
        // snapshot/sequence/stop for what is operationally a second,
        // different trip, exactly the drift the Phase 7E3 audit's own
        // section 13 warns against. Structurally unreachable today: this
        // plan's own status would have to be DRAFT for addOrderToPlan() to
        // ever be reached (assertDraft(), called by every caller before
        // this method), but releaseForReplan()'s own precondition requires
        // COMPLETED, and a plan can never transition from COMPLETED back to
        // DRAFT (transitionToDraft() only accepts PLANNED) — so this branch
        // can never actually fire under the current, unmodified eligibility
        // graph. Kept as explicit, cheap insurance rather than relying
        // solely on that proof holding forever.
        if ($existingForThisPlan !== null && $existingForThisPlan['released_for_replan_at'] !== null) {
            $message = 'Order ' . $order['order_number']
                . ' was released from this plan for re-planning and cannot be re-added to it. Add it to a different plan.';

            throw new HttpException('CONFLICT', $message, 409, ['orderIds' => [$message]]);
        }

        // Vehicle Planning Phase 7E3D — active_order_id, not removed_at, is
        // the operational-ownership truth: a released-for-replan row
        // (Phase 7E3B) deliberately keeps removed_at NULL so it stays
        // visible on its own historical plan, but its active_order_id is
        // NULL, exactly like a removed-pre-dispatch row — neither should
        // ever block a fresh add. active_order_id = orderId is non-NULL
        // for the one true current owner only (the three-state CHECK,
        // Phase 7E3A guarantees this), so this correctly finds a real
        // current assignment and nothing else.
        $activeElsewhere = Database::selectOne(
            'SELECT vp.plan_number FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = :t AND vpo.order_id = :o AND vpo.active_order_id = :o2',
            ['t' => $tenantId, 'o' => $orderId, 'o2' => $orderId]
        );

        if ($activeElsewhere !== null) {
            $message = 'Order ' . $order['order_number'] . ' is already assigned to vehicle plan '
                . $activeElsewhere['plan_number'] . '.';

            throw new HttpException('CONFLICT', $message, 409, ['orderIds' => [$message]]);
        }

        $geo = Database::selectOne(
            'SELECT r.shop_name AS retailer_name, r.code AS retailer_code,
                    r.route_id, rt.name AS route_name, rt.area_id, a.name AS area_name
               FROM retailers r
               LEFT JOIN routes rt ON rt.id = r.route_id
               LEFT JOIN areas a ON a.id = rt.area_id
              WHERE r.id = :id',
            ['id' => $order['retailer_id']]
        ) ?? [];

        $deliveryAddress = null;
        $latitude = null;
        $longitude = null;
        if ($order['delivery_address_id'] !== null) {
            $address = Database::selectOne(
                'SELECT address_line1, city, pincode, latitude, longitude FROM retailer_addresses WHERE id = :id',
                ['id' => $order['delivery_address_id']]
            );
            if ($address !== null) {
                $deliveryAddress = self::flattenAddress($address);
                [$latitude, $longitude] = self::validCoordinates($address['latitude'] ?? null, $address['longitude'] ?? null);
            }
        }

        // Vehicle Planning Phase 5B — find-or-create the physical stop this
        // order belongs to. Must run before the snapshot fields are built
        // below so vehicle_plan_stop_id can be included in that same array
        // (refreshed on reactivation exactly like every other per-order
        // snapshot field — see resolveStopForOrder()'s own doc comment for
        // why the STOP's own snapshot behaves differently and is NOT
        // refreshed here).
        $stopId = self::resolveStopForOrder(
            $tenantId,
            $plan['id'],
            $order['retailer_id'],
            $order['delivery_address_id'],
            $geo,
            $deliveryAddress,
            $latitude,
            $longitude,
        );

        $nextSequence = (int) Database::scalar(
            'SELECT COALESCE(MAX(sequence_no), 0) + 1 FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND removed_at IS NULL',
            ['p' => $plan['id']]
        );

        $snapshotFields = [
            'route_id' => $geo['route_id'] ?? null,
            'route_name' => $geo['route_name'] ?? null,
            'area_id' => $geo['area_id'] ?? null,
            'area_name' => $geo['area_name'] ?? null,
            'retailer_name' => $geo['retailer_name'] ?? '',
            'retailer_code' => $geo['retailer_code'] ?? '',
            'delivery_address' => $deliveryAddress,
            'vehicle_plan_stop_id' => $stopId,
        ];

        if ($existingForThisPlan !== null) {
            // Reactivating a previously-removed row — refresh the snapshot
            // and sequence rather than trust what was captured last time.
            Database::update('vehicle_plan_orders', $snapshotFields + [
                'removed_at' => null,
                'active_order_id' => $orderId,
                'sequence_no' => $nextSequence,
            ], 'id = :id', ['id' => $existingForThisPlan['id']]);

            self::snapshotOrderItems($tenantId, $existingForThisPlan['id'], $plan['id'], $orderId);

            if ($isReplan) {
                self::assertSnapshotNonEmpty($existingForThisPlan['id'], $order['order_number']);
            }

            return;
        }

        $membershipId = Uuid::v4();

        Database::insert('vehicle_plan_orders', $snapshotFields + [
            'id' => $membershipId,
            'tenant_id' => $tenantId,
            'vehicle_plan_id' => $plan['id'],
            'order_id' => $orderId,
            'sequence_no' => $nextSequence,
            'retailer_id' => $order['retailer_id'],
            'removed_at' => null,
            'active_order_id' => $orderId,
        ]);

        self::snapshotOrderItems($tenantId, $membershipId, $plan['id'], $orderId);

        if ($isReplan) {
            self::assertSnapshotNonEmpty($membershipId, $order['order_number']);
        }
    }

    /**
     * Vehicle Planning Phase 7E3D — re-plan-specific preconditions, checked
     * fresh under the order lock addOrderToPlan() already holds (never
     * trusted from the eligible-orders preview, which computes the same
     * facts only for display). Deliberately does NOT check active
     * ownership — addOrderToPlan()'s own existing $activeElsewhere query
     * (now active_order_id-based) already covers that identically for both
     * FIRST_TIME and REPLAN — nor same-plan reactivation of a released row
     * (the existing Phase 7E3B guard already covers it). Each precondition
     * stays checked in exactly one place.
     */
    private static function assertReplanEligible(string $tenantId, string $orderId, array $order): void
    {
        $releaseHistoryExists = Database::scalar(
            'SELECT 1 FROM vehicle_plan_orders
              WHERE tenant_id = :t AND order_id = :o AND released_for_replan_at IS NOT NULL LIMIT 1',
            ['t' => $tenantId, 'o' => $orderId]
        ) !== null;

        if (!$releaseHistoryExists) {
            $message = 'Order ' . $order['order_number']
                . ' is out for delivery but was never released for re-planning.';

            throw new HttpException('CONFLICT', $message, 409, ['orderIds' => [$message]]);
        }

        // Reuses the same private helper releaseForReplan() already uses
        // for the identical computation — never a second implementation of
        // "remaining quantity for this order" in this class.
        $remaining = self::sumRemainingForOrder($orderId);

        if ($remaining['dataInconsistent']) {
            throw HttpException::validation(
                ['orderId' => ['This order\'s delivered/closed quantity history is inconsistent and cannot be safely re-planned.']],
                'Delivery quantity history is inconsistent for this order.'
            );
        }

        if (Money::compare($remaining['remainingQty'], '0') <= 0) {
            $message = 'Order ' . $order['order_number'] . ' has no remaining quantity left to plan.';

            throw new HttpException('CONFLICT', $message, 409, ['orderIds' => [$message]]);
        }
    }

    /**
     * Vehicle Planning Phase 7E3D — guards against an active re-plan
     * membership with zero vehicle_plan_order_items rows: every item on the
     * order could, in principle, resolve to zero remaining between the
     * eligible-orders preview and this locked write (assertReplanEligible()
     * above only checks the ORDER-level total, not each item). Thrown
     * AFTER snapshotOrderItems() has already run, inside the same
     * transaction as the membership write itself — the exception
     * propagates out of addOrderToPlan()'s own caller's
     * Database::transaction() closure exactly like any other exception
     * here already does, rolling back the membership insert/reactivation
     * right along with it. Never called for a FIRST_TIME membership — an
     * all-zero snapshot is not reachable on that path.
     */
    private static function assertSnapshotNonEmpty(string $vehiclePlanOrderId, string $orderNumber): void
    {
        $hasSnapshot = Database::scalar(
            'SELECT 1 FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m LIMIT 1',
            ['m' => $vehiclePlanOrderId]
        ) !== null;

        if (!$hasSnapshot) {
            $message = 'Order ' . $orderNumber
                . '\'s remaining quantity changed to zero and it can no longer be added to a vehicle plan.';

            // P28a — the usual reason is not "zero remaining" but goods from an earlier trip that are still not back
            // (snapshotOrderItems() skips any item with a pending return). Same rule, clearer message. Read-only.
            $orderId = (string) Database::scalar('SELECT order_id FROM vehicle_plan_orders WHERE id = :m', ['m' => $vehiclePlanOrderId]);
            $items = Database::select('SELECT id, product_name, unit_code FROM order_items WHERE order_id = :o ORDER BY product_name', ['o' => $orderId]);
            $blocked = self::orderItemsWithPendingReturn(array_column($items, 'id'), Auth::tenantId());
            if ($blocked !== []) {
                $names = [];
                foreach ($items as $it) {
                    if (isset($blocked[$it['id']])) {
                        $names[] = $it['product_name'] . ' (' . $it['unit_code'] . ')';
                    }
                }
                $message = 'Order ' . $orderNumber . ' cannot be re-planned yet: ' . implode(', ', $names)
                    . ' from an earlier trip ' . (count($names) === 1 ? 'is' : 'are') . ' still not back. Receive '
                    . (count($names) === 1 ? 'it' : 'them') . ' (Restock) or write off the missing quantity in Delivery '
                    . 'Reconciliation, then add the order again.';
            }

            throw new HttpException('CONFLICT', $message, 409, ['orderIds' => [$message]]);
        }
    }

    /**
     * Vehicle Planning Phase 7E2C — item-level "what was actually assigned
     * to THIS trip" snapshot, written once, immutable thereafter.
     *
     * READ-CONSUMER CONTRACT, now live (Phase 7E3C1-3, unchanged by 7E3D):
     * if vehicle_plan_order_items rows exist for a vehicle_plan_order_id, a
     * consumer uses them as "planned this trip"; if none exist (a legacy
     * pre-7E2C membership), it falls back to order_items.quantity/
     * weight_kg/volume_ltr directly. VehiclePlanService::summary()/
     * productLoadingSummary()/detail(), VehiclePlanController::
     * batchAggregates(), DriverPortalService::presentStop(), and
     * VehiclePlanSummaryController all already read this table via the
     * single shared VehiclePlanSnapshotReadService — this method's own
     * write side needs no change to keep feeding them correctly, for
     * either a FIRST_TIME or a Phase 7E3D REPLAN membership.
     *
     * Called from BOTH branches of addOrderToPlan() immediately after that
     * branch's own vehicle_plan_orders write succeeds, inside the SAME
     * transaction — no nested transaction, no separate commit. A failure
     * here (a CHECK/FK/UNIQUE violation, or any other exception) propagates
     * out of the existing Database::transaction() closure exactly like any
     * other exception in this method already does, rolling back the
     * membership write right along with it. Phase 7E3D's own
     * assertSnapshotNonEmpty() (called by addOrderToPlan() right after this
     * method returns, REPLAN memberships only) relies on exactly this
     * propagation to roll back a membership whose snapshot ended up empty.
     *
     * WRITE-ONCE: if $vehiclePlanOrderId already has snapshot rows (the
     * reactivation branch's own case whenever a PRIOR call to this same
     * method already ran for it), this method is a pure no-op — it never
     * updates, never deletes, never re-derives. This is deliberate, not an
     * oversight, and holds for BOTH branches: a membership can only ever be
     * reactivated BEFORE its own plan could have dispatched (removeOrder()/
     * cancel() are DRAFT/PLANNED-only, and the plan status graph is
     * one-way past DISPATCHED), and — as of this phase — Phase 7E1's
     * partial_delivery_closures table still ships no real write endpoint
     * (test fixtures insert directly; see
     * test_delivery_reconciliation_bootstrap.php's own doc comment), so
     * nothing can alter an order's remaining quantity while its new plan
     * stays undispatched. The order's remaining quantity is therefore
     * PROVABLY unchanged between removal and reactivation, for a
     * FIRST_TIME row exactly as before and now for a REPLAN row too. A
     * legacy (pre-7E2C) membership being reactivated for the first time
     * under this code has zero existing snapshot rows, so it correctly
     * falls through to a fresh snapshot below.
     *
     * Only items with a POSITIVE remaining quantity are snapshotted — an
     * item with nothing left (remainingQty == 0) gets no row at all, never
     * a planned_qty=0 row. For a FIRST_TIME row this omits nothing real
     * (every order_item on a still-APPROVED/PACKED order has remainingQty
     * == its full ordered quantity, always positive). For a Phase 7E3D
     * REPLAN row this is the exact, intended behavior — an item already
     * fully delivered before release must NOT reappear as a zero-planned
     * row on the new plan; addOrderToPlan()'s own assertSnapshotNonEmpty()
     * guards the case where EVERY item on the order resolves this way.
     *
     * Server-derived only: every figure comes from
     * RemainingQuantityService::forOrderItemsExact(), which itself reads
     * only the already-locked order's own order_items/delivery_event_items/
     * partial_delivery_closures rows — never from request input.
     */
    private static function snapshotOrderItems(string $tenantId, string $vehiclePlanOrderId, string $vehiclePlanId, string $orderId): void
    {
        $alreadySnapshotted = (int) Database::scalar(
            'SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m',
            ['m' => $vehiclePlanOrderId]
        ) > 0;

        if ($alreadySnapshotted) {
            return;
        }

        $orderItemIds = array_column(
            Database::select('SELECT id FROM order_items WHERE order_id = :o', ['o' => $orderId]),
            'id'
        );

        if ($orderItemIds === []) {
            return;
        }

        $remaining = RemainingQuantityService::forOrderItemsExact($orderItemIds);

        // Vehicle Planning Phase 7F2 — an item with any unresolved
        // (PENDING_RETURN, per the authoritative fact-based-with-legacy-
        // fallback formula) rejected quantity is skipped from THIS
        // snapshot entirely, exactly like a zero-remaining item already is
        // immediately below — never added with qty 0, never partially
        // included. Batched once for the whole order, never per item.
        $blockedByPendingReturn = self::orderItemsWithPendingReturn($orderItemIds, $tenantId);

        foreach ($remaining as $orderItemId => $r) {
            if (Money::compare($r['remainingQty'], '0') <= 0) {
                continue;
            }

            if (isset($blockedByPendingReturn[$orderItemId])) {
                continue;
            }

            Database::insert('vehicle_plan_order_items', [
                'id' => Uuid::v4(),
                'tenant_id' => $tenantId,
                'vehicle_plan_order_id' => $vehiclePlanOrderId,
                'vehicle_plan_id' => $vehiclePlanId,
                'order_id' => $orderId,
                'order_item_id' => $orderItemId,
                'planned_qty' => $r['remainingQty'],
                'planned_weight_kg' => $r['remainingWeightKg'],
                'planned_volume_ltr' => $r['remainingVolumeLtr'],
            ]);
        }
    }

    /**
     * Vehicle Planning Phase 7F2 — which of the given order_item ids
     * currently have ANY unresolved (PENDING_RETURN) rejected quantity, per
     * the same authoritative fact-based-with-legacy-fallback formula
     * DeliveryReturnService/DeliveryReconciliationService both
     * independently implement for their own domains — narrowly duplicated
     * here rather than calling into either (this is a write-path gate, not
     * a read-model presentation concern; see the Phase 7F2 pre-
     * implementation audit's own explicit instruction on this point).
     *
     * Two batched queries total for the WHOLE candidate item set, never one
     * per item. Returns a set (array<order_item_id,true>) suitable for an
     * isset() check — never a quantity, since snapshotOrderItems()'s own
     * caller only needs a yes/no gate.
     *
     * @param list<string> $orderItemIds
     * @return array<string,true>
     */
    private static function orderItemsWithPendingReturn(array $orderItemIds, string $tenantId): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        // P28b — every return SOURCE of these items: not accepted at an attempt (legacy return_status fallback when no
        // record exists yet) and expected back from a trip's never-attempted quantity. Unresolved either way blocks.
        $sources = self::returnSourcesForOrderItems($orderItemIds, $tenantId);
        if ($sources === []) {
            return [];
        }
        [$hasAnyFact, $activeBySource] = self::activeReturnTotalsBySource(array_column($sources, 'source_id'), $tenantId);

        $blocked = [];
        foreach ($sources as $src) {
            if ($src['source_type'] === 'EXPECTATION' || isset($hasAnyFact[$src['source_id']])) {
                $pending = Money::sub((string) $src['qty'], $activeBySource[$src['source_id']] ?? '0');
            } else {
                $pending = $src['return_status'] === 'PENDING_RETURN' ? (string) $src['qty'] : '0';
            }

            if (Money::compare($pending, '0') > 0) {
                $blocked[$src['order_item_id']] = true;
            }
        }

        return $blocked;
    }

    /**
     * P28b — return sources of the given order items: attempt lines with a not-accepted quantity, and trip
     * expectations. Ordered by creation (the deterministic walk order reconsumption allocation relies on).
     *
     * @param list<string> $orderItemIds
     * @return list<array{source_id:string,source_type:string,order_item_id:string,qty:string,return_status:?string,product_id:string,created_at:string}>
     */
    private static function returnSourcesForOrderItems(array $orderItemIds, string $tenantId): array
    {
        $ph = implode(',', array_fill(0, count($orderItemIds), '?'));

        return Database::select(
            "SELECT * FROM (
               SELECT dei.id AS source_id, 'ATTEMPT_LINE' AS source_type, dei.order_item_id, dei.rejected_qty AS qty,
                      dei.return_status, oi.product_id, dei.created_at
                 FROM delivery_event_items dei JOIN order_items oi ON oi.id = dei.order_item_id
                WHERE dei.tenant_id = ? AND dei.order_item_id IN ($ph) AND dei.rejected_qty > 0
               UNION ALL
               SELECT tre.id, 'EXPECTATION', tre.order_item_id, tre.expected_qty, NULL, tre.product_id, tre.created_at
                 FROM trip_return_expectations tre
                WHERE tre.tenant_id = ? AND tre.order_item_id IN ($ph)
             ) s ORDER BY created_at ASC, source_id ASC",
            array_merge([$tenantId], $orderItemIds, [$tenantId], $orderItemIds)
        );
    }

    /**
     * @param list<string> $sourceIds
     * @return array{0:array<string,true>,1:array<string,string>} [has any record, active returned total] by source id
     */
    private static function activeReturnTotalsBySource(array $sourceIds, string $tenantId): array
    {
        $ph = implode(',', array_fill(0, count($sourceIds), '?'));
        $hasAny = [];
        $active = [];
        foreach (Database::select(
            "SELECT source_id, returned_qty, reversed_at FROM delivery_rejection_returns WHERE tenant_id = ? AND source_id IN ($ph)",
            array_merge([$tenantId], $sourceIds)
        ) as $row) {
            $hasAny[$row['source_id']] = true;
            if ($row['reversed_at'] === null) {
                $active[$row['source_id']] = Money::add($active[$row['source_id']] ?? '0', (string) $row['returned_qty']);
            }
        }

        return [$hasAny, $active];
    }

    private static function assertDraft(array $plan): void
    {
        if ($plan['status'] !== 'DRAFT') {
            throw HttpException::conflict('This plan is ' . $plan['status'] . ' — reopen it to DRAFT before editing.');
        }
    }

    /**
     * P35 — Dispatch (Start Delivery Run) needs a real vehicle and driver, re-read under the plan lock: the plan's
     * vehicle must still exist (not deleted) in this company, a Driver Master link (when set) must still exist, and the
     * driver name and phone the driver screens and documents use must be filled. An inactive vehicle/driver that was
     * valid when assigned is not re-judged here — update() deliberately keeps such an assignment, and refusing it now
     * would strand a loaded vehicle.
     */
    private static function assertCrewReadyForDispatch(array $plan, string $tenantId): void
    {
        $vehicleExists = $plan['vehicle_id'] !== null && Database::scalar(
            'SELECT 1 FROM vehicles WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
            ['id' => $plan['vehicle_id'], 't' => $tenantId]
        ) !== null;
        if (!$vehicleExists) {
            throw HttpException::businessRule('vehicleId', 'This plan has no valid vehicle (it was deleted). Reopen the plan to Draft, choose an active vehicle, mark it Planned again and confirm a new loading check before starting the delivery run.');
        }
        if ($plan['driver_id'] !== null && Database::scalar(
            'SELECT 1 FROM drivers WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
            ['id' => $plan['driver_id'], 't' => $tenantId]
        ) === null) {
            throw HttpException::businessRule('driverId', 'The driver assigned to this plan no longer exists. Reopen the plan to Draft, choose an active driver (or enter the driver name and phone), mark it Planned again and confirm a new loading check before starting the delivery run.');
        }
        if (trim((string) $plan['driver_name']) === '' || trim((string) $plan['driver_phone']) === '') {
            throw HttpException::businessRule('driverName', 'This plan has no driver name and phone. Reopen the plan to Draft, choose a driver (or enter the driver name and phone), mark it Planned again and confirm a new loading check before starting the delivery run.');
        }
    }

    private static function findUsableVehicle(string $tenantId, string $vehicleId): array
    {
        $vehicle = Database::selectOne(
            'SELECT * FROM vehicles WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
            ['id' => $vehicleId, 't' => $tenantId]
        );

        if ($vehicle === null) {
            throw HttpException::businessRule('vehicleId', 'The selected vehicle does not exist.');
        }
        if ((int) $vehicle['is_active'] !== 1) {
            throw HttpException::businessRule('vehicleId', 'The selected vehicle is not active.');
        }

        return $vehicle;
    }

    /**
     * @return array{0:string,1:string} [driverName, driverPhone]
     * @param bool $allowBlank when true, an unset default is returned as ''
     *             rather than thrown — used by update()'s vehicle-change
     *             path, which decides for itself whether an empty result
     *             means "leave the existing driver alone".
     */
    private static function resolveDriver(array $vehicle, ?string $driverName, ?string $driverPhone, bool $allowBlank = false): array
    {
        $name = trim((string) $driverName);
        $phone = trim((string) $driverPhone);

        if ($name === '') {
            $name = trim((string) ($vehicle['default_driver_name'] ?? ''));
        }
        if ($phone === '') {
            $phone = trim((string) ($vehicle['default_driver_phone'] ?? ''));
        }

        if ($allowBlank) {
            return [$name, $phone];
        }

        if ($name === '') {
            throw HttpException::validation(['driverName' => ['Driver name is required — this vehicle has no default driver set.']]);
        }
        if ($phone === '') {
            throw HttpException::validation(['driverPhone' => ['Driver phone is required — this vehicle has no default driver set.']]);
        }

        return [$name, $phone];
    }

    /**
     * Driver Master assignment — Vehicle Planning Phase 5A. Wraps
     * resolveDriver() rather than replacing it: when no driverId is
     * supplied, behaviour is byte-for-byte the existing Phase 1-4
     * vehicle-default / explicit-override resolution, untouched.
     *
     * @return array{0:?string,1:string,2:string} [driverId, driverName, driverPhone]
     */
    private static function resolveDriverAssignment(
        string $tenantId,
        ?string $driverId,
        array $vehicle,
        ?string $driverName,
        ?string $driverPhone,
        bool $allowBlank = false,
    ): array {
        if ($driverId !== null && $driverId !== '') {
            $driver = self::findActiveDriver($tenantId, $driverId);

            // Free-text driverName/driverPhone are deliberately never
            // consulted here — the selected Driver Master row is
            // authoritative the moment a driverId is supplied.
            return [$driver['id'], $driver['name'], $driver['phone']];
        }

        [$name, $phone] = self::resolveDriver($vehicle, $driverName, $driverPhone, $allowBlank);

        return [null, $name, $phone];
    }

    private static function findActiveDriver(string $tenantId, string $driverId): array
    {
        $driver = Database::selectOne(
            'SELECT * FROM drivers WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
            ['id' => $driverId, 't' => $tenantId]
        );

        if ($driver === null) {
            throw HttpException::businessRule('driverId', 'The selected driver does not exist.');
        }
        if ((int) $driver['is_active'] !== 1) {
            throw HttpException::businessRule('driverId', 'The selected driver is not active.');
        }

        return $driver;
    }

    /**
     * Godown Master assignment — Vehicle Planning Phase 5E. Optional
     * throughout: a null/absent godownId simply means no starting
     * location is recorded ("Not Set" in the UI), never a validation
     * error — unlike driver assignment, a plan has no vehicle-default-style
     * fallback to resolve here.
     *
     * @return array{0:?string,1:?string,2:?string,3:?float,4:?float} [godownId, name, address, latitude, longitude]
     */
    private static function resolveGodownAssignment(string $tenantId, ?string $godownId): array
    {
        if ($godownId === null || $godownId === '') {
            return [null, null, null, null, null];
        }

        $godown = self::findActiveGodown($tenantId, $godownId);

        return [
            $godown['id'],
            $godown['name'],
            $godown['address'],
            $godown['latitude'] !== null ? (float) $godown['latitude'] : null,
            $godown['longitude'] !== null ? (float) $godown['longitude'] : null,
        ];
    }

    private static function findActiveGodown(string $tenantId, string $godownId): array
    {
        $godown = Database::selectOne(
            'SELECT * FROM godowns WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
            ['id' => $godownId, 't' => $tenantId]
        );

        if ($godown === null) {
            throw HttpException::businessRule('godownId', 'The selected godown does not exist.');
        }
        if ((int) $godown['is_active'] !== 1) {
            throw HttpException::businessRule('godownId', 'The selected godown is not active.');
        }

        return $godown;
    }

    private static function assertRouteAndAreaBelongToTenant(string $tenantId, ?string $routeId, ?string $areaId): void
    {
        if ($routeId !== null) {
            $exists = Database::scalar(
                'SELECT 1 FROM routes WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
                ['id' => $routeId, 't' => $tenantId]
            );
            if ($exists === null) {
                throw HttpException::businessRule('primaryRouteId', 'The selected route does not exist.');
            }
        }

        if ($areaId !== null) {
            $exists = Database::scalar(
                'SELECT 1 FROM areas WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
                ['id' => $areaId, 't' => $tenantId]
            );
            if ($exists === null) {
                throw HttpException::businessRule('primaryAreaId', 'The selected area does not exist.');
            }
        }
    }

    private static function flattenAddress(array $address): ?string
    {
        $parts = array_filter([$address['address_line1'] ?? null, $address['city'] ?? null, $address['pincode'] ?? null]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * Find-or-create the physical delivery stop (vehicle_plan_stops) that
     * an order resolves to — Vehicle Planning Phase 5B.
     *
     * Physical identity is (vehicle_plan_id, stop_key), where
     * stop_key = the order's own delivery_address_id when it has one, else
     * its retailer_id (orders.retailer_id is never null, so this always
     * yields a usable key — see the migration's own comment for why this
     * is deliberately not a MySQL/MariaDB GENERATED column). Two orders
     * for the same retailer but different delivery addresses are two
     * separate stops; two orders sharing one address (or both lacking one,
     * for the same retailer) collide onto the same stop, by design.
     *
     * A stop's own snapshot (retailer_name/retailer_code/delivery_address/
     * latitude/longitude) is captured ONCE, from whichever order first
     * creates it, and is deliberately never refreshed here by a later
     * order joining the same stop — including a reactivated order whose
     * own per-row snapshot on vehicle_plan_orders DOES still refresh
     * normally (existing, untouched Phase 2 behaviour). A future,
     * explicit, DRAFT-only "Refresh Location" action is the intended way
     * to intentionally update an existing stop's snapshot; nothing here
     * does that implicitly.
     *
     * @param array{route_id?:?string,route_name?:?string,area_id?:?string,area_name?:?string,retailer_name?:string,retailer_code?:string} $geo
     */
    private static function resolveStopForOrder(
        string $tenantId,
        string $planId,
        string $retailerId,
        ?string $deliveryAddressId,
        array $geo,
        ?string $deliveryAddress,
        ?float $latitude,
        ?float $longitude,
    ): string {
        $stopKey = $deliveryAddressId ?? $retailerId;

        $existing = Database::selectOne(
            'SELECT id FROM vehicle_plan_stops WHERE vehicle_plan_id = :p AND stop_key = :k',
            ['p' => $planId, 'k' => $stopKey]
        );

        if ($existing !== null) {
            return $existing['id'];
        }

        $nextSequence = (int) Database::scalar(
            'SELECT COALESCE(MAX(sequence_no), 0) + 1 FROM vehicle_plan_stops WHERE vehicle_plan_id = :p',
            ['p' => $planId]
        );

        $stopId = Uuid::v4();

        Database::insert('vehicle_plan_stops', [
            'id' => $stopId,
            'tenant_id' => $tenantId,
            'vehicle_plan_id' => $planId,
            'retailer_id' => $retailerId,
            'delivery_address_id' => $deliveryAddressId,
            'stop_key' => $stopKey,
            'sequence_no' => $nextSequence,
            'retailer_name' => $geo['retailer_name'] ?? '',
            'retailer_code' => $geo['retailer_code'] ?? '',
            'delivery_address' => $deliveryAddress,
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]);

        return $stopId;
    }

    /**
     * One-shot, idempotent per-row backfill helper for historical
     * (pre-Phase-5B) vehicle_plan_orders rows that predate
     * vehicle_plan_stop_id — used only by the standalone
     * bin/backfill_vehicle_plan_stops.php CLI script, never called from any
     * HTTP-reachable controller. Wraps the exact same resolveStopForOrder()
     * logic every live create()/addOrder() call already goes through, so a
     * backfilled stop is indistinguishable from one created live — same
     * stop_key derivation, same "snapshot captured once" rule.
     *
     * No-ops (safe to call repeatedly / resume after an interruption) once
     * the row already has a vehicle_plan_stop_id, or is historical
     * (removed_at IS NOT NULL — those never got a live stop link either,
     * by design, and backfilling one would misrepresent history).
     *
     * @param array{id:string,tenant_id:string,vehicle_plan_id:string,order_id:string,retailer_id:string,retailer_name:string,retailer_code:string,delivery_address:?string,vehicle_plan_stop_id:?string,removed_at:?string} $vpo
     */
    public static function backfillStopForRow(array $vpo): void
    {
        if ($vpo['vehicle_plan_stop_id'] !== null || $vpo['removed_at'] !== null) {
            return;
        }

        Database::transaction(function () use ($vpo): void {
            $order = Database::selectOne('SELECT delivery_address_id FROM orders WHERE id = :id', ['id' => $vpo['order_id']]);
            $deliveryAddressId = $order['delivery_address_id'] ?? null;

            $latitude = null;
            $longitude = null;
            if ($deliveryAddressId !== null) {
                $address = Database::selectOne(
                    'SELECT latitude, longitude FROM retailer_addresses WHERE id = :id',
                    ['id' => $deliveryAddressId]
                );
                if ($address !== null) {
                    [$latitude, $longitude] = self::validCoordinates($address['latitude'] ?? null, $address['longitude'] ?? null);
                }
            }

            $stopId = self::resolveStopForOrder(
                $vpo['tenant_id'],
                $vpo['vehicle_plan_id'],
                $vpo['retailer_id'],
                $deliveryAddressId,
                ['retailer_name' => $vpo['retailer_name'], 'retailer_code' => $vpo['retailer_code']],
                $vpo['delivery_address'],
                $latitude,
                $longitude,
            );

            Database::update('vehicle_plan_orders', ['vehicle_plan_stop_id' => $stopId], 'id = :id', ['id' => $vpo['id']]);
        });
    }

    /**
     * A stop that no longer has any active member order has no reason to
     * exist — stops carry no independent historical meaning of their own
     * (unlike a removed vehicle_plan_orders row, which is kept forever as
     * a release record), and DRAFT-phase editing is inherently
     * non-historical. Hard-deleted, not soft-released; a later re-add just
     * creates a fresh stop via resolveStopForOrder() above. Any historical
     * (already-removed) vehicle_plan_orders rows that still point at this
     * stop id are left exactly as they are — production's
     * fk_vpo_stop ON DELETE SET NULL clears the now-dangling reference
     * for those without touching the row's own removed_at/history.
     */
    private static function cleanupStopIfEmpty(string $planId, ?string $stopId): void
    {
        if ($stopId === null) {
            return;
        }

        $stillUsed = Database::scalar(
            'SELECT 1 FROM vehicle_plan_orders WHERE vehicle_plan_stop_id = :s AND removed_at IS NULL',
            ['s' => $stopId]
        );

        if ($stillUsed === null) {
            Database::run('DELETE FROM vehicle_plan_stops WHERE id = :id AND vehicle_plan_id = :p', ['id' => $stopId, 'p' => $planId]);
        }
    }

    /**
     * @return array{0:?float,1:?float} normalized [lat, lng] — both null
     *         unless both are present, in-range, and not the (0,0)
     *         placeholder several address-capture UIs default to for "no
     *         GPS fix yet". Never blocks any operation — a stop or order
     *         with unresolvable coordinates simply renders as
     *         missing-location on the (future) map UI.
     */
    private static function validCoordinates(mixed $latitude, mixed $longitude): array
    {
        if ($latitude === null || $longitude === null || $latitude === '' || $longitude === '') {
            return [null, null];
        }

        $lat = (float) $latitude;
        $lng = (float) $longitude;

        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            return [null, null];
        }

        if ($lat === 0.0 && $lng === 0.0) {
            return [null, null];
        }

        return [$lat, $lng];
    }
}
