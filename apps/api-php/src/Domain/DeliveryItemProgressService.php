<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\Money;

/**
 * Vehicle Planning Phase 7B — read-only quantity-level delivery progress,
 * derived entirely from `order_items` + `delivery_event_items`. Exists
 * only to prove the Phase 7B schema is queryable in the shape the Phase 7A
 * design (docs/PHASE7A_PARTIAL_DELIVERY_DESIGN.md, section 10) requires;
 * nothing in the codebase calls this class yet, and it has no write
 * method, no route, and no dependency on it from any controller.
 *
 * Deliberately a DIFFERENT class from DeliveryProgressClassifier (Phase
 * 6C) — that one classifies a whole ORDER's status against
 * delivery_events for a plan-level dashboard (delivered/cancelled/
 * exceptions/pending, lowercase, order-level only) and is untouched by
 * this phase. This class is quantity-level (per order_item, then rolled
 * up per order) and answers a different question: "of what was ordered,
 * how much has actually been accepted so far." The two are complementary,
 * not overlapping, and neither calls the other.
 *
 * orders.status remains the single authoritative lifecycle value (Phase
 * 7A, Option 2 — no PARTIALLY_DELIVERED status was added). deliveryProgress()
 * below is a purely computed DISPLAY value, mirroring
 * PodEvidenceService::derivePodStatus()'s own established pattern of
 * deriving a read-time status from evidence rows rather than storing a
 * second, competing status column.
 *
 * ---------------------------------------------------------------------
 * How remaining quantity is derived (Phase 7B design requirement #2):
 *
 *   remaining_qty(order_item) = order_items.quantity
 *                                - SUM(delivery_event_items.delivered_qty
 *                                      WHERE order_item_id = that item)
 *
 * Only DELIVERED_QTY reduces "remaining" — a rejected_qty recorded on an
 * attempt does NOT by itself remove that quantity from what is still
 * eligible for a later delivery attempt (Phase 7A scenario D: attempt 1
 * delivers 6/10, rejects nothing yet just leaves 4 unresolved; attempt 2
 * later delivers the remaining 4). A PERMANENT rejection (Phase 7A
 * scenario E, an explicit future Admin closure action, not built in this
 * phase) is expected to itself be recorded as one more
 * delivery_event_items row whose rejected_qty consumes exactly what was
 * still remaining — at that point remaining naturally reaches zero through
 * the same formula, with no special case needed here.
 *
 * order_items.quantity itself is read fresh from `order_items` each call
 * (never cached, never taken from a delivery_event_items.ordered_qty
 * snapshot) because it is the single live source of "how much was
 * ordered" for a still-open item; the snapshot column on
 * delivery_event_items exists for each attempt's own historical honesty
 * (see the migration's own doc comment), not as this class's input.
 * ---------------------------------------------------------------------
 */
final class DeliveryItemProgressService
{
    public const NONE = 'NONE';
    public const PENDING = 'PENDING';
    public const PARTIAL = 'PARTIAL';
    public const FULL = 'FULL';

    /**
     * Cumulative delivered quantity for one order_item, across every
     * delivery_event_items row recorded against it (any number of
     * attempts). Zero if no attempt has ever delivered anything for this
     * item, including the case where the item has zero delivery_event_items
     * rows at all.
     */
    public static function deliveredQtyForItem(string $orderItemId): string
    {
        $sum = Database::scalar(
            'SELECT COALESCE(SUM(delivered_qty), 0) FROM delivery_event_items WHERE order_item_id = :i',
            ['i' => $orderItemId]
        );

        return (string) $sum;
    }

    /**
     * order_items.quantity minus cumulative delivered_qty for that item.
     * Never negative in a schema-valid database — the per-row CHECK
     * constraint (delivered_qty + rejected_qty <= ordered_qty, where
     * ordered_qty is a snapshot of the same order_items.quantity this
     * method reads live) makes it structurally impossible for the SUM of
     * delivered_qty alone to exceed order_items.quantity, PROVIDED the
     * (not-yet-built, Phase 7C) write path also enforces the cross-attempt
     * cumulative check described in this class's own top doc comment —
     * this read-only method does not and cannot enforce that itself.
     */
    public static function remainingQtyForItem(string $orderItemId): string
    {
        $item = Database::selectOne('SELECT quantity FROM order_items WHERE id = :i', ['i' => $orderItemId]);

        if ($item === null) {
            throw new \RuntimeException("DeliveryItemProgressService: order_item $orderItemId not found");
        }

        $ordered = (float) $item['quantity'];
        $delivered = (float) self::deliveredQtyForItem($orderItemId);

        return number_format(max(0.0, $ordered - $delivered), 3, '.', '');
    }

    /**
     * One row per order_item: id, ordered_qty (live), delivered_qty
     * (cumulative), remaining_qty. Read-only aggregation, tenant-unaware
     * by design (callers are expected to have already tenant-scoped
     * $orderId themselves, exactly as every other per-order read in this
     * codebase does via the orders row itself).
     *
     * @return list<array{order_item_id:string,ordered_qty:string,delivered_qty:string,remaining_qty:string}>
     */
    public static function itemProgressForOrder(string $orderId): array
    {
        $items = Database::select(
            'SELECT oi.id, oi.quantity,
                    COALESCE((SELECT SUM(dei.delivered_qty) FROM delivery_event_items dei WHERE dei.order_item_id = oi.id), 0) AS delivered
               FROM order_items oi
              WHERE oi.order_id = :o
              ORDER BY oi.created_at ASC, oi.id ASC',
            ['o' => $orderId]
        );

        $out = [];

        foreach ($items as $row) {
            $ordered = (float) $row['quantity'];
            $delivered = (float) $row['delivered'];

            $out[] = [
                'order_item_id' => $row['id'],
                'ordered_qty' => number_format($ordered, 3, '.', ''),
                'delivered_qty' => number_format($delivered, 3, '.', ''),
                'remaining_qty' => number_format(max(0.0, $ordered - $delivered), 3, '.', ''),
            ];
        }

        return $out;
    }

    /**
     * Derived, order-level display classification — NONE / PENDING /
     * PARTIAL / FULL. Uppercase, matching the existing podStatus
     * (COMPLETE/PARTIAL/MISSING/NOT_APPLICABLE-style) convention this
     * codebase already uses for a display-only derived field, not
     * DeliveryProgressClassifier's own lowercase order/plan-level values.
     *
     * Rule, in priority order:
     *   1. Order has zero delivery_event_items rows at all (covers both
     *      "never attempted" and every pre-Phase-7B historical order):
     *        - orders.status === 'DELIVERED' -> FULL (pre-feature
     *          deliveries were always all-or-nothing; see the migration's
     *          own doc comment and Phase 7A design section 16 — no
     *          backfill needed, this rule derives the same answer).
     *        - orders.status IN ('DISPATCHED','OUT_FOR_DELIVERY') -> PENDING
     *          (goods are out, no item-level outcome recorded yet).
     *        - anything else (PENDING/APPROVED/PACKED/CANCELLED/REJECTED)
     *          -> NONE (delivery hasn't reached the point of having any
     *          quantity outcome to speak of).
     *   2. Order HAS delivery_event_items rows:
     *        - cumulative delivered >= total ordered -> FULL
     *        - 0 < cumulative delivered < total ordered -> PARTIAL
     *        - cumulative delivered == 0 (an attempt happened — e.g.
     *          scenario C, complete refusal — but nothing has been
     *          successfully accepted yet) -> PENDING
     */
    public static function deliveryProgress(string $orderId): string
    {
        $order = Database::selectOne('SELECT status FROM orders WHERE id = :o', ['o' => $orderId]);

        if ($order === null) {
            throw new \RuntimeException("DeliveryItemProgressService: order $orderId not found");
        }

        $hasItemRows = (int) Database::scalar(
            'SELECT COUNT(*) FROM delivery_event_items dei
               JOIN delivery_events de ON de.id = dei.delivery_event_id
              WHERE de.order_id = :o',
            ['o' => $orderId]
        ) > 0;

        if (!$hasItemRows) {
            if ($order['status'] === 'DELIVERED') {
                return self::FULL;
            }

            if (in_array($order['status'], ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
                return self::PENDING;
            }

            return self::NONE;
        }

        $totals = Database::selectOne(
            'SELECT
                COALESCE((SELECT SUM(quantity) FROM order_items WHERE order_id = :o1), 0) AS total_ordered,
                COALESCE((
                  SELECT SUM(dei.delivered_qty)
                    FROM delivery_event_items dei
                    JOIN delivery_events de ON de.id = dei.delivery_event_id
                   WHERE de.order_id = :o2
                ), 0) AS total_delivered',
            ['o1' => $orderId, 'o2' => $orderId]
        );

        $totalOrdered = (float) $totals['total_ordered'];
        $totalDelivered = (float) $totals['total_delivered'];

        if ($totalDelivered >= $totalOrdered && $totalOrdered > 0) {
            return self::FULL;
        }

        if ($totalDelivered > 0) {
            return self::PARTIAL;
        }

        return self::PENDING;
    }

    /**
     * Vehicle Planning Phase 7E2A — the shared, CLOSURE-AWARE, BATCHED
     * remaining-quantity primitive. Additive only: every existing method in
     * this class above (deliveredQtyForItem/remainingQtyForItem/
     * itemProgressForOrder/deliveryProgress) is completely untouched by
     * this addition and keeps its existing delivered-only (not
     * closure-aware) meaning — deliberate, not an oversight: those methods
     * answer "what has actually been delivered so far" (a genuinely
     * different, still-needed question), while THIS method answers "what
     * is still available to act on." See this method's own "DRIVER
     * CLOSURE-AWARE ENFORCEMENT" note below for how DriverPortalService
     * (Phase 7E3F) now uses this one specifically.
     *
     * Formula (Phase 7E audit, docs/PHASE7E_PRE_IMPLEMENTATION_AUDIT.md
     * section 3):
     *
     *   remainingQty = orderedQty
     *                  - SUM(delivery_event_items.delivered_qty)
     *                  - SUM(partial_delivery_closures.qty WHERE reversed_at IS NULL)
     *
     * rejected_qty alone never reduces remaining (unchanged from 7A-7D — a
     * rejection just leaves quantity unresolved, eligible for a later
     * attempt or an explicit future closure). A reversed closure
     * (reversed_at IS NOT NULL) is excluded entirely from the SUM, not
     * merely zeroed — a reversal is indistinguishable from "never closed"
     * to this formula, which is exactly the intended effect.
     *
     * ---------------------------------------------------------------------
     * TENANT SAFETY MODEL — read this before passing caller-influenced ids.
     * ---------------------------------------------------------------------
     *
     * $orderItemIds may come from anywhere (e.g. a caller-assembled list
     * spanning many different orders on one page). This method does NOT
     * trust that every id already belongs to $tenantId. Query 1 below is
     * the actual safety boundary: it joins order_items -> orders (order_items
     * itself carries no tenant_id column) and filters on
     * `orders.tenant_id = :t`, so an id belonging to a different tenant, or
     * a stale/non-existent id, simply produces no row and is silently
     * ABSENT from the returned map — never included with guessed or
     * zeroed-out figures. Queries 2 and 3 (delivery_event_items,
     * partial_delivery_closures) are independently tenant-filtered on their
     * own `tenant_id` column too, as defence in depth, but by construction
     * are only ever asked about ids that already survived query 1's tenant
     * gate within this same call — those two queries alone could never be
     * used to launder a foreign id through.
     *
     * Practical effect for callers: it is always safe to call this with a
     * raw, caller-influenced id list — the worst a foreign/bogus id can do
     * is be silently missing from the result, which every caller
     * (RemainingQuantityService included) must already handle as "unknown",
     * never as "zero".
     * ---------------------------------------------------------------------
     *
     * Exactly 3 batched queries total, regardless of how many ids are
     * passed — never one query per item, never a query inside a loop.
     *
     * ---------------------------------------------------------------------
     * DRIVER CLOSURE-AWARE ENFORCEMENT — RESOLVED (Vehicle Planning Phase 7E3F)
     * ---------------------------------------------------------------------
     *
     * DriverPortalService's delivery write-path (writeQuantityAwareDelivery())
     * now calls THIS method directly for its own global cap — a driver's
     * submitted quantities are validated against this closure-aware
     * remainingQty, never the original delivered-only remainingQtyForItem()
     * above. The historical HARD BLOCKER this note used to describe for
     * Phase 7E4 (permanent closure) — a driver being able to submit a
     * delivery against quantity an Admin had already administratively
     * closed, because the write path had no awareness of
     * partial_delivery_closures at all — no longer exists: closure-aware
     * Driver enforcement itself is no longer outstanding.
     *
     * What remains a genuine future 7E4 concern is unrelated to this
     * primitive: the permanent-shortfall CLOSURE UI/write path itself
     * (an Admin action to actually create a partial_delivery_closures row)
     * still does not exist anywhere in this codebase — this method has
     * always correctly read whatever closure rows exist, zero or many; only
     * the write side is still future work. See RemainingQuantityService's
     * own docblock for the same note from the vehicle-planning side.
     *
     * @param list<string> $orderItemIds
     * @return array<string,array{orderedQty:string,deliveredQty:string,activeClosedQty:string,remainingQty:string,dataInconsistent:bool}>
     */
    public static function forOrderItems(array $orderItemIds, string $tenantId): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        $ids = array_values(array_unique($orderItemIds));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        // Query 1 — tenant ownership gate + live ordered_qty, in one shot.
        // See this method's own TENANT SAFETY MODEL doc above.
        $ownedRows = Database::select(
            "SELECT oi.id, oi.quantity
               FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
              WHERE o.tenant_id = ? AND o.deleted_at IS NULL AND oi.id IN ($placeholders)",
            array_merge([$tenantId], $ids)
        );

        if ($ownedRows === []) {
            return [];
        }

        $ownedIds = array_column($ownedRows, 'id');
        $ownedPlaceholders = implode(',', array_fill(0, count($ownedIds), '?'));

        // Query 2 — cumulative delivered qty. delivery_event_items carries
        // its own tenant_id column directly (Phase 7B), so no join to
        // delivery_events is required to tenant-scope this aggregate.
        $deliveredRows = Database::select(
            "SELECT order_item_id, COALESCE(SUM(delivered_qty), 0) AS delivered
               FROM delivery_event_items
              WHERE tenant_id = ? AND order_item_id IN ($ownedPlaceholders)
              GROUP BY order_item_id",
            array_merge([$tenantId], $ownedIds)
        );
        $deliveredByItem = [];
        foreach ($deliveredRows as $row) {
            $deliveredByItem[$row['order_item_id']] = (string) $row['delivered'];
        }

        // Query 3 — active (never-reversed) permanent closures.
        $closureRows = Database::select(
            "SELECT order_item_id, COALESCE(SUM(qty), 0) AS closed
               FROM partial_delivery_closures
              WHERE tenant_id = ? AND reversed_at IS NULL AND order_item_id IN ($ownedPlaceholders)
              GROUP BY order_item_id",
            array_merge([$tenantId], $ownedIds)
        );
        $closedByItem = [];
        foreach ($closureRows as $row) {
            $closedByItem[$row['order_item_id']] = (string) $row['closed'];
        }

        $out = [];
        foreach ($ownedRows as $row) {
            $ordered = (string) $row['quantity'];
            $delivered = $deliveredByItem[$row['id']] ?? '0';
            $closed = $closedByItem[$row['id']] ?? '0';

            // Never silently mask bad historical data (Phase 7E audit
            // principle, mirrored from DeliveryReconciliationService::forOrder()'s
            // own identical handling): a negative raw remaining means
            // delivered+closed exceeds ordered, which should be
            // structurally impossible once Phase 7E4's own locked
            // cumulative check ships — but this is a read path, and a read
            // path must report an inconsistency it finds, never hide it
            // behind a silent clamp. remainingQty IS still clamped to zero
            // (a caller cannot render a negative operational quantity
            // meaningfully), but only alongside the explicit flag.
            $rawRemaining = Money::sub(Money::sub($ordered, $delivered), $closed);
            $dataInconsistent = Money::compare($rawRemaining, '0') < 0;
            $remaining = $dataInconsistent ? Money::round('0', 3) : Money::round($rawRemaining, 3);

            $out[$row['id']] = [
                'orderedQty' => Money::round($ordered, 3),
                'deliveredQty' => Money::round($delivered, 3),
                'activeClosedQty' => Money::round($closed, 3),
                'remainingQty' => $remaining,
                'dataInconsistent' => $dataInconsistent,
            ];
        }

        return $out;
    }
}
