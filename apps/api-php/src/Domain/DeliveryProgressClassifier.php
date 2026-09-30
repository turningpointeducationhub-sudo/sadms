<?php declare(strict_types=1);

namespace App\Domain;

/**
 * Vehicle Planning Phase 6C — the single per-order delivery-progress rule,
 * shared by VehiclePlanService::deliveryProgress() (one plan,
 * GET /vehicle-plans/{id}) and VehiclePlanController's new batched list
 * aggregation (many plans at once, GET /vehicle-plans). Extracted so these
 * two call sites can never quietly drift apart, the same reasoning
 * DriverPortalService::allowedActionsFor() already established for its own
 * two call sites.
 *
 * orders.status remains the one authoritative lifecycle source; this class
 * reads it (plus, only when status doesn't already decide the answer,
 * delivery_events' latest event) and computes a display classification —
 * it never writes anything and never introduces a second, competing status.
 *
 * DriverPortalService.php intentionally still carries its own inline copy
 * of the reconciliation predicate (presentDeliveryOrder()/
 * presentSingleOrderOutcome()) rather than being refactored to call this
 * class — that file is out of scope for Phase 6C by explicit instruction,
 * exactly the same "duplicated, not shared, because the other side is a
 * protected/out-of-scope file this phase" reasoning already used for
 * isTransientDeadlock() between VehiclePlanService and DriverPortalService.
 */
final class DeliveryProgressClassifier
{
    public const DELIVERED = 'delivered';
    public const CANCELLED = 'cancelled';
    public const EXCEPTION = 'exceptions';
    public const PENDING = 'pending';

    /**
     * Priority, in order:
     *   1. orders.status === DELIVERED               -> delivered
     *   2. orders.status IN (CANCELLED, REJECTED)     -> cancelled
     *   3. latest event IN (FAILED, SKIPPED)          -> exceptions
     *   4. otherwise (no order, or no matching event) -> pending
     *
     * Status is checked BEFORE event history on purpose: a later Delivered
     * or Cancelled transition must resolve an earlier Failed/Skipped
     * exception without ever touching or deleting that event row — the old
     * row simply stops being "the latest thing that matters" once
     * orders.status has moved past it. This is also why `exceptions` is a
     * strictly exclusive bucket, never a subset of `pending`: an order only
     * ever lands in exactly one of the four buckets below.
     */
    public static function classify(string $orderStatus, ?string $latestEventType): string
    {
        if ($orderStatus === 'DELIVERED') {
            return self::DELIVERED;
        }

        if (in_array($orderStatus, ['CANCELLED', 'REJECTED'], true)) {
            return self::CANCELLED;
        }

        if (in_array($latestEventType, ['FAILED', 'SKIPPED'], true)) {
            return self::EXCEPTION;
        }

        return self::PENDING;
    }

    /**
     * The exact same predicate as DriverPortalService's own
     * needsReconciliation field — reused verbatim here for the Admin side
     * so the two never define "unresolved" differently.
     */
    public static function needsReconciliation(string $orderStatus, ?string $latestEventType): bool
    {
        return in_array($latestEventType, ['FAILED', 'SKIPPED'], true)
            && in_array($orderStatus, ['DISPATCHED', 'OUT_FOR_DELIVERY'], true);
    }

    /**
     * Reduces a list of delivery_events rows (order-level only —
     * ARRIVED's order_id is always NULL and is skipped) into "the latest
     * full event row per order". The caller must supply the rows already
     * ordered ascending by created_at — a plain last-write-wins overwrite
     * then always leaves the true latest event for each order, identical
     * to the technique DriverPortalService::eventsForPlan() already uses.
     * Kept as one full-row reduction (not a type-only variant) so both a
     * classification caller (which reads only ['event_type']) and a
     * presentation caller (which also wants failure_reason/notes/
     * created_at for a "latest attempt" display) share the exact same
     * reduction instead of two near-identical loops.
     *
     * @param list<array{order_id:?string,event_type:string}> $eventRowsAscending
     * @return array<string,array<string,mixed>> order_id => latest event row
     */
    public static function latestEventByOrder(array $eventRowsAscending): array
    {
        $out = [];
        foreach ($eventRowsAscending as $row) {
            if ($row['order_id'] === null) {
                continue;
            }
            $out[$row['order_id']] = $row;
        }

        return $out;
    }

    /**
     * Tallies a list of already-classify()'d buckets into the four counts
     * every progress summary (single-plan or batched-list) returns.
     * Deliberately does NOT also return totalOrders — callers already have
     * count($orders)/count($classifications) and the four numbers here sum
     * to it by construction (one classify() call per order, one bucket
     * incremented), so a fifth returned total here would just be a second
     * place that invariant could silently drift.
     *
     * @param list<string> $classifications one of self::DELIVERED/CANCELLED/EXCEPTION/PENDING per order
     * @return array{delivered:int,cancelled:int,exceptions:int,pending:int}
     */
    public static function tally(array $classifications): array
    {
        $out = [self::DELIVERED => 0, self::CANCELLED => 0, self::EXCEPTION => 0, self::PENDING => 0];

        foreach ($classifications as $bucket) {
            $out[$bucket]++;
        }

        return $out;
    }
}
