<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;

/**
 * Vehicle Planning Phase 7E3C1 — the single, shared answer to one question:
 * "what quantity/weight/volume was assigned to THIS SPECIFIC vehicle-plan
 * membership?" (a historical, trip-scoped fact).
 *
 * It does NOT answer "what quantity is globally remaining right now for
 * this order?" — that is a completely different question, already
 * correctly owned by RemainingQuantityService (Phase 7E2A/B), which this
 * class never calls and never duplicates. The two classes are
 * complementary, never overlapping, for the same reason
 * DeliveryItemProgressService and DeliveryProgressClassifier (Phase 6C/7B)
 * already coexist without overlapping: "what happened on this one trip,
 * historically" and "what is true globally, right now" are different
 * questions that must never quietly collapse into one.
 *
 * Entirely READ-ONLY, by design and by construction — this file contains
 * no Database::insert()/update()/delete(), no Audit::record(), no call
 * into OrderService or any other write path, and never will. It exists
 * purely to stop VehiclePlanService::summary()/productLoadingSummary()/
 * detail() (and, in later sub-phases, VehiclePlanController::
 * batchAggregates(), DriverPortalService's own read paths, and
 * VehiclePlanSummaryController's report) from each re-implementing the
 * identical legacy/snapshot fallback rule independently — the exact
 * "same rule duplicated in six places, one of them inevitably drifts"
 * risk the Phase 7E3C pre-implementation audit flagged explicitly.
 *
 * ---------------------------------------------------------------------
 * THE CORE FALLBACK RULE (Phase 7E3C audit, section 2 — re-implemented
 * here exactly, not reinterpreted)
 * ---------------------------------------------------------------------
 *
 * For a given vehicle_plan_orders membership:
 *
 *   IF it has one or more vehicle_plan_order_items rows:
 *     the snapshot is AUTHORITATIVE for that membership's trip
 *     quantity/weight/volume — planned_qty/planned_weight_kg/
 *     planned_volume_ltr, summed across exactly the rows that exist.
 *
 *   IF it has zero vehicle_plan_order_items rows (a "legacy" membership —
 *   every membership created before Phase 7E2C shipped, structurally
 *   guaranteed to have none, per that phase's own atomic write proof):
 *     fall back entirely to order_items.quantity/weight_kg/volume_ltr for
 *     every line on that order.
 *
 * This branch is decided ONCE PER MEMBERSHIP, never per item. A snapshot-
 * backed membership that intentionally omitted a zero-remaining item (an
 * item genuinely not planned for this trip — Phase 7E2C's own
 * snapshotOrderItems() only ever writes a row when remainingQty > 0) must
 * NEVER have that omission "corrected" by falling back to the item's
 * original order_items quantity — that would silently resurrect an item
 * that is not actually on this trip. This is why every query below is
 * built as a membership-level UNION ALL (legacy branch UNION ALL snapshot
 * branch, chosen via NOT EXISTS against vehicle_plan_order_items), never
 * a per-item LEFT JOIN + COALESCE(vpoi.planned_qty, oi.quantity) — that
 * pattern would get exactly this case wrong.
 *
 * ---------------------------------------------------------------------
 * AMOUNT IS DELIBERATELY OUT OF SCOPE
 * ---------------------------------------------------------------------
 *
 * This class has no method returning any amount/value field, and none is
 * planned. The Phase 7E3C audit's own concrete evidence (the Vehicle Plan
 * Summary XLSX Summary sheet has no amount column at all; its Order
 * Details sheet's one amount column is already order-level, never
 * line-level) confirmed that plan-level "amount" has never represented
 * trip-proportional commercial value in this codebase — it is the
 * original order's own financial figure, a reference fact tied to the
 * one real invoice (raised once, in full, at first dispatch, never
 * adjusted per-trip). Every caller of this class keeps reading
 * orders.total_amount directly for that figure, completely independent
 * of anything here.
 *
 * ---------------------------------------------------------------------
 * TENANT SAFETY
 * ---------------------------------------------------------------------
 *
 * The plan-scoped methods (totalsForPlan()/totalsByOrderForPlan()/
 * productLoadingForPlan()) take an explicit $tenantId and filter
 * vehicle_plan_orders.tenant_id directly — defence in depth alongside the
 * caller's own existing obligation (matching summary()/
 * productLoadingSummary()'s own long-established convention) to have
 * already tenant-verified $planId itself before calling in. This never
 * trusts a bare planId alone to imply tenant safety.
 *
 * membershipsWithSnapshots() additionally REQUIRES $tenantId and filters
 * vehicle_plan_order_items.tenant_id explicitly — the one method here
 * that accepts a raw list of membership ids from a caller, rather than a
 * single already-scoped plan id, so it is held to the stricter standard
 * the Phase 7E3C audit's own section 4 asks for explicitly: never trust
 * caller-supplied ids without ownership filtering.
 *
 * ---------------------------------------------------------------------
 * QUERY SHAPE
 * ---------------------------------------------------------------------
 *
 * Every method below issues exactly ONE query, regardless of how many
 * memberships/items/products the plan has — the legacy/snapshot branch
 * decision (NOT EXISTS) and the aggregation both happen inside that one
 * query, never as a separate existence pre-check plus a second aggregate
 * query, and never inside a PHP-level per-membership/per-item/per-product
 * loop. membershipsWithSnapshots() is the one exception with an
 * IN (...) list — still a single batched query, never one per id.
 */
final class VehiclePlanSnapshotReadService
{
    /**
     * Which of the given membership ids currently have at least one
     * vehicle_plan_order_items row — the standalone, reusable primitive
     * the Phase 7E3C audit's own section 3/6 asks for explicitly, for
     * future callers (Phase 7E3C2/7E3C3) that need just this boolean fact
     * rather than full totals.
     *
     * @param list<string> $membershipIds vehicle_plan_orders.id values
     * @return array<string,bool> every input id present, true if it has >=1 snapshot row
     */
    public static function membershipsWithSnapshots(array $membershipIds, string $tenantId): array
    {
        $out = [];
        foreach ($membershipIds as $id) {
            $out[$id] = false;
        }

        if ($membershipIds === []) {
            return $out;
        }

        $ids = array_values(array_unique($membershipIds));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $rows = Database::select(
            "SELECT DISTINCT vehicle_plan_order_id
               FROM vehicle_plan_order_items
              WHERE tenant_id = ? AND vehicle_plan_order_id IN ($placeholders)",
            array_merge([$tenantId], $ids)
        );

        foreach ($rows as $row) {
            $out[$row['vehicle_plan_order_id']] = true;
        }

        return $out;
    }

    /**
     * Plan-level trip totals across every active (removed_at IS NULL)
     * membership — released memberships (removed_at NULL, active_order_id
     * NULL) are deliberately included, exactly like every other historical
     * read in this codebase; this method never filters on active_order_id.
     *
     * @return array{totalQuantity:string,totalWeightKg:string,totalVolumeLtr:string} bcmath-precise decimal strings, never floats
     */
    public static function totalsForPlan(string $planId, string $tenantId): array
    {
        $row = Database::selectOne(
            'SELECT COALESCE(SUM(qty), 0) AS total_quantity,
                    COALESCE(SUM(weight_kg), 0) AS total_weight_kg,
                    COALESCE(SUM(volume_ltr), 0) AS total_volume_ltr
               FROM (' . self::unionAllForPlan() . ') combined',
            ['p1' => $planId, 't1' => $tenantId, 'p2' => $planId, 't2' => $tenantId]
        );

        return [
            'totalQuantity' => (string) $row['total_quantity'],
            'totalWeightKg' => (string) $row['total_weight_kg'],
            'totalVolumeLtr' => (string) $row['total_volume_ltr'],
        ];
    }

    /**
     * Per-order (per-membership) trip totals for one plan, all in a single
     * query — order_id is unique among a single plan's own active
     * memberships (UNIQUE(vehicle_plan_id, order_id)), so grouping by
     * order_id alone is sufficient within one plan's own scope.
     *
     * @return array<string,array{totalQuantity:string,totalWeightKg:string,totalVolumeLtr:string}> keyed by order_id
     */
    public static function totalsByOrderForPlan(string $planId, string $tenantId): array
    {
        $rows = Database::select(
            'SELECT order_id,
                    COALESCE(SUM(qty), 0) AS total_quantity,
                    COALESCE(SUM(weight_kg), 0) AS total_weight_kg,
                    COALESCE(SUM(volume_ltr), 0) AS total_volume_ltr
               FROM (' . self::unionAllForPlan(withOrderId: true) . ') combined
              GROUP BY order_id',
            ['p1' => $planId, 't1' => $tenantId, 'p2' => $planId, 't2' => $tenantId]
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['order_id']] = [
                'totalQuantity' => (string) $row['total_quantity'],
                'totalWeightKg' => (string) $row['total_weight_kg'],
                'totalVolumeLtr' => (string) $row['total_volume_ltr'],
            ];
        }

        return $out;
    }

    /**
     * Batched plan-level trip totals across MANY plans in a single query —
     * the Admin plan LIST's own use case
     * (VehiclePlanController::batchAggregates()), where calling
     * totalsForPlan() once per plan would reintroduce exactly the N+1
     * pattern every method in this class exists to avoid. Same
     * membership-level fallback rule, same released-membership inclusion,
     * same private unionAllForPlan() builder as every method above — only
     * the plan-scoping predicate widens from a single `=` to an `IN (...)`
     * list; the qty/weight/volume/NOT EXISTS logic itself is never
     * duplicated a second time.
     *
     * @param list<string> $planIds
     * @return array<string,array{totalQuantity:string,totalWeightKg:string,totalVolumeLtr:string}>
     *         keyed by plan id; a plan id with zero active memberships is
     *         simply absent from the result — the same nullable-aggregate
     *         convention VehiclePlanController::batchAggregates() already
     *         uses for its own SQL.
     */
    public static function totalsForPlans(array $planIds, string $tenantId): array
    {
        if ($planIds === []) {
            return [];
        }

        $ids = array_values(array_unique($planIds));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $rows = Database::select(
            'SELECT vehicle_plan_id,
                    COALESCE(SUM(qty), 0) AS total_quantity,
                    COALESCE(SUM(weight_kg), 0) AS total_weight_kg,
                    COALESCE(SUM(volume_ltr), 0) AS total_volume_ltr
               FROM (' . self::unionAllForPlan(manyPlans: true, planPlaceholders: $placeholders) . ') combined
              GROUP BY vehicle_plan_id',
            array_merge($ids, [$tenantId], $ids, [$tenantId])
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['vehicle_plan_id']] = [
                'totalQuantity' => (string) $row['total_quantity'],
                'totalWeightKg' => (string) $row['total_weight_kg'],
                'totalVolumeLtr' => (string) $row['total_volume_ltr'],
            ];
        }

        return $out;
    }

    /**
     * Per-product loading rows for one plan — product IDENTITY
     * (product_id/product_name/sku/unit_code) always comes from
     * order_items (immune to a later product-master edit, same convention
     * order_items already follows elsewhere in this codebase); trip
     * QUANTITY always comes from the legacy/snapshot branch. A product
     * appearing via both a legacy membership and a snapshot membership
     * merges into one row via the outer GROUP BY — never two.
     *
     * @return list<array{productId:string,productName:string,sku:string,unit:string,totalQuantity:string,totalWeightKg:string,totalVolumeLtr:string}>
     */
    public static function productLoadingForPlan(string $planId, string $tenantId): array
    {
        $rows = Database::select(
            'SELECT product_id, product_name, sku, unit_code,
                    COALESCE(SUM(qty), 0) AS total_quantity,
                    COALESCE(SUM(weight_kg), 0) AS total_weight_kg,
                    COALESCE(SUM(volume_ltr), 0) AS total_volume_ltr
               FROM (' . self::unionAllForPlan(withProduct: true) . ') combined
              GROUP BY product_id, product_name, sku, unit_code
              ORDER BY product_name',
            ['p1' => $planId, 't1' => $tenantId, 'p2' => $planId, 't2' => $tenantId]
        );

        return array_map(static fn (array $r): array => [
            'productId' => $r['product_id'],
            'productName' => $r['product_name'],
            'sku' => $r['sku'],
            'unit' => $r['unit_code'],
            'totalQuantity' => (string) $r['total_quantity'],
            'totalWeightKg' => (string) $r['total_weight_kg'],
            'totalVolumeLtr' => (string) $r['total_volume_ltr'],
        ], $rows);
    }

    /**
     * The one shared UNION ALL shape every method above builds on — legacy
     * branch (order_items directly, only for memberships with zero
     * snapshot rows, via NOT EXISTS — Phase 7E3C audit's own recommended
     * form over NOT IN, though either is NULL-safe here since
     * vehicle_plan_order_id is NOT NULL) UNION ALL snapshot branch
     * (vehicle_plan_order_items, joined to order_items ONLY for product
     * identity when $withProduct is requested, never for quantity).
     * $withOrderId/$withProduct control which extra grouping columns are
     * selected — the qty/weight_kg/volume_ltr columns and the WHERE/NOT
     * EXISTS logic are otherwise identical in both branches, so this one
     * private builder is the single place that logic is ever written.
     *
     * $manyPlans (Phase 7E3C2) widens the plan-scoping predicate from a
     * single `vpo.vehicle_plan_id = :p1/:p2` equality to an
     * `IN ($planPlaceholders)` list, for totalsForPlans()'s own
     * many-plan-at-once use case, and additionally selects
     * `vpo.vehicle_plan_id` itself so the caller can GROUP BY it — every
     * other column and the NOT EXISTS logic stay byte-identical to the
     * single-plan mode. Positional `?` placeholders are used in this mode
     * (matching membershipsWithSnapshots()'s own existing IN(...)
     * convention elsewhere in this class), never mixed with the named
     * `:p1/:t1` style the single-plan mode uses.
     */
    private static function unionAllForPlan(
        bool $withOrderId = false,
        bool $withProduct = false,
        bool $manyPlans = false,
        string $planPlaceholders = ''
    ): string {
        $legacyCols = 'oi.quantity AS qty, oi.weight_kg AS weight_kg, oi.volume_ltr AS volume_ltr';
        $snapshotCols = 'vpoi.planned_qty AS qty, vpoi.planned_weight_kg AS weight_kg, vpoi.planned_volume_ltr AS volume_ltr';

        if ($withOrderId) {
            $legacyCols = 'vpo.order_id, ' . $legacyCols;
            $snapshotCols = 'vpo.order_id, ' . $snapshotCols;
        }
        if ($withProduct) {
            $legacyCols = 'oi.product_id, oi.product_name, oi.sku, oi.unit_code, ' . $legacyCols;
            $snapshotCols = 'oi.product_id, oi.product_name, oi.sku, oi.unit_code, ' . $snapshotCols;
        }
        if ($manyPlans) {
            $legacyCols = 'vpo.vehicle_plan_id, ' . $legacyCols;
            $snapshotCols = 'vpo.vehicle_plan_id, ' . $snapshotCols;
        }

        $legacyPlanFilter = $manyPlans ? "vpo.vehicle_plan_id IN ($planPlaceholders) AND vpo.tenant_id = ?" : 'vpo.vehicle_plan_id = :p1 AND vpo.tenant_id = :t1';
        $snapshotPlanFilter = $manyPlans ? "vpo.vehicle_plan_id IN ($planPlaceholders) AND vpo.tenant_id = ?" : 'vpo.vehicle_plan_id = :p2 AND vpo.tenant_id = :t2';

        return "
            SELECT $legacyCols
              FROM vehicle_plan_orders vpo
              JOIN order_items oi ON oi.order_id = vpo.order_id
             WHERE $legacyPlanFilter AND vpo.removed_at IS NULL
               AND NOT EXISTS (
                     SELECT 1 FROM vehicle_plan_order_items vpoi
                      WHERE vpoi.vehicle_plan_order_id = vpo.id
                   )
            UNION ALL
            SELECT $snapshotCols
              FROM vehicle_plan_orders vpo
              JOIN vehicle_plan_order_items vpoi ON vpoi.vehicle_plan_order_id = vpo.id"
            . ($withProduct ? ' JOIN order_items oi ON oi.id = vpoi.order_item_id' : '') . "
             WHERE $snapshotPlanFilter AND vpo.removed_at IS NULL
        ";
    }
}
