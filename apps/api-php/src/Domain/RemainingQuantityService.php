<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\Database;
use App\Support\Money;

/**
 * Vehicle Planning Phase 7E2A — read-only, vehicle-planning-facing wrapper
 * around DeliveryItemProgressService::forOrderItems(), the shared
 * closure-aware remaining-quantity primitive. This class adds exactly two
 * things the primitive deliberately does not: (1) proportional remaining
 * WEIGHT (order_items.weight_kg is a total LINE weight, not per-unit — see
 * WEIGHT FORMULA below), and (2) an order-level rollup batched across many
 * orders at once. Everything else — the actual remaining-quantity math, the
 * tenant-safety boundary — is delegated verbatim to the primitive; this
 * class never recomputes or second-guesses it.
 *
 * A read-model, deliberately not a presentation service: it returns plain
 * per-item/per-order figures, no formatting, no UI-specific shaping. Purely
 * read-only — no write method exists here, and none is planned for this
 * class. A future write (Phase 7E2C's planned_qty snapshot, approved only
 * conceptually so far) belongs inside VehiclePlanService::addOrderToPlan()
 * itself, not here.
 *
 * ---------------------------------------------------------------------
 * WEIGHT FORMULA
 * ---------------------------------------------------------------------
 *
 *   remainingWeightKg = order_items.weight_kg × remainingQty / order_items.quantity
 *
 * order_items.weight_kg is the already-computed TOTAL line weight (qty ×
 * per-unit weight, computed once at order-creation time and stored — see
 * any order-creation fixture in this codebase, e.g.
 * test_delivery_reconciliation_bootstrap.php's own drcSeedOrderWithItems():
 * `weight_kg = qty * weightPerUnit`). It is never a per-unit figure, so
 * remaining weight is derived proportionally against the ORIGINAL ordered
 * quantity — the denominator is always order_items.quantity, never
 * remainingQty itself.
 *
 * Division-by-zero is guarded by Money::div() itself (returns '0' when the
 * divisor is zero) — order_items.quantity should never legitimately be
 * zero, but this class never assumes that instead of checking.
 *
 * ---------------------------------------------------------------------
 * VOLUME FORMULA (Phase 7E2C)
 * ---------------------------------------------------------------------
 *
 *   remainingVolumeLtr = order_items.volume_ltr × remainingQty / order_items.quantity
 *
 * Identical shape to the weight formula, on the same evidence:
 * order_items.volume_ltr is confirmed TOTAL line volume, not per-unit —
 * OrderService.php computes it as `$lineVolume = Money::weight(Money::mul($quantity,
 * (string) $product['volume_ltr']))` (products.volume_ltr is the per-unit
 * figure; order_items.volume_ltr is qty × that, exactly parallel to
 * weight_kg). Same 3dp rounding (Money::WEIGHT_SCALE), same
 * division-by-zero guard via Money::div().
 *
 * Volume support originally existed ONLY for forOrderItemsExact() below
 * (Phase 7E2C's snapshot-write persistence path). Vehicle Planning Phase
 * 7E3D adds remainingVolumeLtr to forOrders()'s own public, float-returning
 * output too — VehiclePlanController::eligibleOrders() now has a real
 * consumer (a re-plan row's capacity preview needs current remaining
 * volume, exactly like remainingWeightKg already did). No new formula: the
 * proportional figure was already computed by rawForOrderItems() for every
 * caller, just not surfaced by forOrders() until now. forOrderItems() (the
 * per-item variant) still omits it — no caller of that specific method
 * needs it yet.
 *
 * ---------------------------------------------------------------------
 * ROUNDING
 * ---------------------------------------------------------------------
 *
 * Every item-level figure is rounded exactly once, at the leaf (3 decimals
 * — Money::WEIGHT_SCALE, the same scale order_items.quantity/weight_kg
 * already use). Order-level rollups then SUM those already-rounded
 * item-level values via Money::add() (exact bcmath addition on strings,
 * never float) rather than re-rounding an accumulated total — repeatedly
 * rounding a running sum would silently drift from the sum of what was
 * actually shown per item. Conversion to float (Money::toFloat) happens
 * only once, at each method's own final return — never mid-calculation.
 *
 * ---------------------------------------------------------------------
 * WHY THIS IS ADDITIVE-ONLY, NEVER WIRED INTO PLAN TOTALS
 * ---------------------------------------------------------------------
 *
 * Phase 7E audit sections 12-13 (docs/PHASE7E_PRE_IMPLEMENTATION_AUDIT.md)
 * identify wiring live remaining-quantity math into
 * VehiclePlanService::summary()/productLoadingSummary()/detail() as a real,
 * necessary FUTURE change (Phase 7E3) — but only once re-planning (a
 * previously-dispatched OUT_FOR_DELIVERY order being accepted back into a
 * new plan) actually exists. Today, every order VehiclePlanService ever
 * aggregates is either still APPROVED/PACKED (untouched by delivery, so
 * remaining == ordered trivially) or already a HISTORICAL, immutable
 * membership row on a plan that has moved past DRAFT — retroactively
 * recomputing that historical row's own contribution from live remaining
 * quantity would silently rewrite what the plan showed at the time it was
 * built, a correctness bug the audit explicitly flags (section 13). This
 * class is therefore never called from VehiclePlanService, by design —
 * VehiclePlanService.php is untouched by this phase — only from
 * VehiclePlanController::eligibleOrders()'s own additive preview fields
 * (Phase 7E2B).
 *
 * ---------------------------------------------------------------------
 * DRIVER CLOSURE-AWARENESS — RESOLVED (Vehicle Planning Phase 7E3F)
 * ---------------------------------------------------------------------
 *
 * DriverPortalService's delivery write-path validation (writeQuantityAwareDelivery())
 * became closure-aware in Phase 7E3F: its global cap now sources
 * remainingQty from DeliveryItemProgressService::forOrderItems() (the same
 * closure-aware primitive this class itself wraps below), never the
 * original delivered-only remainingQtyForItem(). The historical HARD
 * BLOCKER this note used to describe for Phase 7E4 (permanent closure) —
 * a driver being able to submit a delivery against quantity an Admin had
 * already administratively closed — no longer exists.
 *
 * This class (RemainingQuantityService) remains the authority specifically
 * for VEHICLE-PLANNING/RECONCILIATION-facing reads (eligible-orders preview,
 * planning quantity/weight/volume, Admin delivery reconciliation) — it adds
 * proportional weight/volume and order-level rollups DriverPortalService's
 * own per-item validation does not need. The two call sites intentionally
 * remain separate (never one calling the other) for the same reason given
 * above (§ "WHY THIS IS ADDITIVE-ONLY"): each stays in its own correct
 * layer, both built on the same shared DeliveryItemProgressService
 * primitive rather than reimplementing the formula twice.
 */
final class RemainingQuantityService
{
    /**
     * Per-item remaining quantity/weight for an explicit list of
     * order_item ids, tenant-scoped via
     * DeliveryItemProgressService::forOrderItems() (see that method's own
     * TENANT SAFETY MODEL doc) — a foreign/bogus id is silently absent from
     * the result, never guessed at.
     *
     * @param list<string> $orderItemIds
     * @return array<string,array{orderItemId:string,orderedQty:float,deliveredQty:float,closedQty:float,remainingQty:float,orderedWeightKg:float,remainingWeightKg:float,dataInconsistent:bool}>
     */
    public static function forOrderItems(array $orderItemIds): array
    {
        $out = [];
        foreach (self::rawForOrderItems($orderItemIds) as $itemId => $r) {
            $out[$itemId] = [
                'orderItemId' => $itemId,
                'orderedQty' => Money::toFloat($r['orderedQty']),
                'deliveredQty' => Money::toFloat($r['deliveredQty']),
                'closedQty' => Money::toFloat($r['closedQty']),
                'remainingQty' => Money::toFloat($r['remainingQty']),
                'orderedWeightKg' => Money::toFloat($r['orderedWeightKg']),
                'remainingWeightKg' => Money::toFloat($r['remainingWeightKg']),
                'dataInconsistent' => $r['dataInconsistent'],
            ];
        }

        return $out;
    }

    /**
     * Order-level rollup, batched across many orders in one call — the
     * shape VehiclePlanController::eligibleOrders() needs for a whole page
     * of orders at once, never one call per order.
     *
     * Vehicle Planning Phase 7E3D — remainingVolumeLtr is now additionally
     * exposed here (previously internal-only, via forOrderItemsExact()):
     * VehiclePlanCreatePage's capacity preview needs it for a re-plan row,
     * exactly like remainingWeightKg already does. No new formula — the
     * proportional volume figure was already computed by rawForOrderItems()
     * for every caller; this just stops discarding it in the rollup.
     *
     * @param list<string> $orderIds
     * @return array<string,array{orderId:string,orderedQty:float,remainingQty:float,orderedWeightKg:float,remainingWeightKg:float,remainingVolumeLtr:float,dataInconsistent:bool}>
     */
    public static function forOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $tenantId = Auth::tenantId();
        $orderIds = array_values(array_unique($orderIds));
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));

        // One fixed batched query to discover which item ids belong to
        // which order (tenant-scoped), before delegating the actual
        // quantity/weight math to rawForOrderItems() below.
        $itemRows = Database::select(
            "SELECT oi.id, oi.order_id
               FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
              WHERE o.tenant_id = ? AND o.deleted_at IS NULL AND oi.order_id IN ($placeholders)",
            array_merge([$tenantId], $orderIds)
        );

        if ($itemRows === []) {
            return [];
        }

        $orderIdByItemId = [];
        foreach ($itemRows as $row) {
            $orderIdByItemId[$row['id']] = $row['order_id'];
        }

        $rows = self::rawForOrderItems(array_column($itemRows, 'id'));

        $acc = [];
        foreach ($rows as $itemId => $r) {
            $orderId = $orderIdByItemId[$itemId] ?? null;
            if ($orderId === null) {
                continue;
            }

            $acc[$orderId] ??= [
                'orderedQty' => '0', 'remainingQty' => '0',
                'orderedWeightKg' => '0', 'remainingWeightKg' => '0',
                'remainingVolumeLtr' => '0',
                'dataInconsistent' => false,
            ];

            $acc[$orderId]['orderedQty'] = Money::add($acc[$orderId]['orderedQty'], $r['orderedQty']);
            $acc[$orderId]['remainingQty'] = Money::add($acc[$orderId]['remainingQty'], $r['remainingQty']);
            $acc[$orderId]['orderedWeightKg'] = Money::add($acc[$orderId]['orderedWeightKg'], $r['orderedWeightKg']);
            $acc[$orderId]['remainingWeightKg'] = Money::add($acc[$orderId]['remainingWeightKg'], $r['remainingWeightKg']);
            $acc[$orderId]['remainingVolumeLtr'] = Money::add($acc[$orderId]['remainingVolumeLtr'], $r['remainingVolumeLtr']);
            $acc[$orderId]['dataInconsistent'] = $acc[$orderId]['dataInconsistent'] || $r['dataInconsistent'];
        }

        $out = [];
        foreach ($acc as $orderId => $v) {
            $out[$orderId] = [
                'orderId' => $orderId,
                'orderedQty' => Money::toFloat($v['orderedQty']),
                'remainingQty' => Money::toFloat($v['remainingQty']),
                'orderedWeightKg' => Money::toFloat($v['orderedWeightKg']),
                'remainingWeightKg' => Money::toFloat($v['remainingWeightKg']),
                'remainingVolumeLtr' => Money::toFloat($v['remainingVolumeLtr']),
                'dataInconsistent' => $v['dataInconsistent'],
            ];
        }

        return $out;
    }

    /**
     * Vehicle Planning Phase 7E2C — server-side PERSISTENCE variant of
     * forOrderItems(), for exactly one caller:
     * VehiclePlanService::addOrderToPlan()'s own item-snapshot write.
     * Returns the same bcmath-precise DECIMAL STRINGS rawForOrderItems()
     * already computes internally — deliberately NEVER Money::toFloat()'d
     * — because a float round-trip is exactly the precision loss Money's
     * own class docblock warns against, and these values are about to be
     * written to a DECIMAL(14,3) column, not serialized to JSON.
     *
     * Do NOT use this method for anything API/JSON-facing — use
     * forOrderItems()/forOrders() for that. This is also the only method on
     * this class that returns volume (orderedVolumeLtr/remainingVolumeLtr)
     * — see this class's own VOLUME FORMULA doc for why that stays out of
     * the two public read-facing methods.
     *
     * @param list<string> $orderItemIds
     * @return array<string,array{orderedQty:string,deliveredQty:string,closedQty:string,remainingQty:string,orderedWeightKg:string,remainingWeightKg:string,orderedVolumeLtr:string,remainingVolumeLtr:string,dataInconsistent:bool}>
     */
    public static function forOrderItemsExact(array $orderItemIds): array
    {
        return self::rawForOrderItems($orderItemIds);
    }

    /**
     * Shared string-based (bcmath-safe) core for every public method above
     * — computes the primitive's per-item figures plus proportional
     * weight/volume, never converting to float until each read-facing
     * public method's own final return (forOrderItemsExact() above returns
     * this verbatim, strings included, by design). One fixed extra batched
     * query beyond the primitive's own three: order_items.quantity/
     * weight_kg/volume_ltr, restricted to only the ids the primitive
     * already proved this tenant owns (self::forOrderItems()'s own
     * $progress keys) — never the raw, possibly-foreign input list.
     *
     * @param list<string> $orderItemIds
     * @return array<string,array{orderedQty:string,deliveredQty:string,closedQty:string,remainingQty:string,orderedWeightKg:string,remainingWeightKg:string,orderedVolumeLtr:string,remainingVolumeLtr:string,dataInconsistent:bool}>
     */
    private static function rawForOrderItems(array $orderItemIds): array
    {
        $tenantId = Auth::tenantId();
        $progress = DeliveryItemProgressService::forOrderItems($orderItemIds, $tenantId);

        if ($progress === []) {
            return [];
        }

        $verifiedIds = array_keys($progress);
        $placeholders = implode(',', array_fill(0, count($verifiedIds), '?'));
        $weightRows = Database::select(
            "SELECT id, quantity, weight_kg, volume_ltr FROM order_items WHERE id IN ($placeholders)",
            $verifiedIds
        );

        $out = [];
        foreach ($weightRows as $row) {
            $itemId = $row['id'];
            $p = $progress[$itemId];
            $quantity = (string) $row['quantity'];
            $weightKg = (string) $row['weight_kg'];
            $volumeLtr = (string) $row['volume_ltr'];

            // remainingWeightKg = weight_kg * remainingQty / quantity — see
            // this class's own WEIGHT FORMULA doc. Rounded exactly once, at
            // the leaf, per this class's own ROUNDING doc.
            $remainingWeightKg = Money::round(
                Money::div(Money::mul($weightKg, $p['remainingQty']), $quantity),
                Money::WEIGHT_SCALE
            );
            // remainingVolumeLtr = volume_ltr * remainingQty / quantity —
            // see this class's own VOLUME FORMULA doc. Same rounding.
            $remainingVolumeLtr = Money::round(
                Money::div(Money::mul($volumeLtr, $p['remainingQty']), $quantity),
                Money::WEIGHT_SCALE
            );

            $out[$itemId] = [
                'orderedQty' => $p['orderedQty'],
                'deliveredQty' => $p['deliveredQty'],
                'closedQty' => $p['activeClosedQty'],
                'remainingQty' => $p['remainingQty'],
                'orderedWeightKg' => Money::round($weightKg, Money::WEIGHT_SCALE),
                'remainingWeightKg' => $remainingWeightKg,
                'orderedVolumeLtr' => Money::round($volumeLtr, Money::WEIGHT_SCALE),
                'remainingVolumeLtr' => $remainingVolumeLtr,
                'dataInconsistent' => $p['dataInconsistent'],
            ];
        }

        return $out;
    }
}
