<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Money;
use App\Support\Uuid;

/**
 * Vehicle Planning Phase 7F2 — physical rejected-return / write-off write
 * path.
 *
 * Standalone from DeliveryReconciliationService on purpose — see the Phase
 * 7F2 pre-implementation audit's own explicit recommendation: this service
 * owns real inventory mutation (products.stock_qty via Stock::increase()),
 * which is a materially different transactional concern from
 * DeliveryReconciliationService's read-heavy aggregation (plus its own
 * narrow closeRemaining() write, which never touches stock). Folding this
 * in would make one service own two unrelated domains.
 *
 * The "authoritative pending return" calculation below is DELIBERATELY a
 * narrow, independent duplicate of the same formula
 * DeliveryReconciliationService::forOrder() already implements for its own
 * read model — per the Phase 7F2 implementation task's own explicit
 * instruction: prefer a small duplicated domain calculation over coupling
 * this write service to a presentation-oriented read service.
 * delivery_event_items.return_status is, as of Phase 7F1, a non-
 * authoritative display roll-up only — every quantity decision here is
 * computed fresh from delivery_rejection_returns facts (with the same
 * legacy fallback for any event-item that predates 7F1's fact table),
 * never trusted from that column directly.
 *
 * IMPORTANT — explicitly NOT implemented here, per the Phase 7F2 audit's
 * own "Correction A": there is no comparison against the order item's own
 * remainingQty anywhere in this file. Permanent closure (7E4) and physical
 * return (7F2) are independent dimensions; a CLOSED_WITH_SHORTFALL order
 * with remainingQty=0 may still have real, outstanding physical goods to
 * receive back, and this service must accept that return exactly as
 * readily as any other order state.
 */
final class DeliveryReturnService
{
    /**
     * POST /orders/{id}/delivery-reconciliation/returns
     *
     * @param mixed $items
     */
    public static function receiveReturn(string $orderId, string $reason, mixed $items, string $idempotencyKey): array
    {
        // Pure-payload validation before the transaction ever opens — a
        // malformed items array is a client error, never a transient DB
        // condition, and must never acquire the order lock. Mirrors
        // DeliveryReconciliationService::closeRemaining()'s own established
        // ordering.
        $normalizedItems = self::assertAndNormalizeReturnItems($items);

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw HttpException::validation(['reason' => ['A reason is required to record a physical return.']]);
        }

        $tenantId = Auth::tenantId();
        $userId = Auth::id();

        // One fingerprint for the WHOLE logical request — every row this
        // request inserts carries this exact same value, alongside the
        // exact same literal idempotencyKey. Canonical payload:
        // {orderId, reason, items:[{deliveryEventItemId,returnQty,disposition} sorted]}.
        $fingerprint = self::buildReturnFingerprint($orderId, $trimmedReason, $normalizedItems);

        return Database::transaction(function () use (
            $orderId, $trimmedReason, $normalizedItems, $tenantId, $userId, $fingerprint, $idempotencyKey
        ): array {
            // Order row locked FIRST — same global lock-order prefix
            // (orders -> products -> return/reconsumption rows) both the
            // Phase 7F stock-lifecycle audit and the reconsumption-
            // allocation audit settled on, and the same one
            // VehiclePlanService::attemptDispatch()'s own REPLAN branch
            // uses, so neither service can ever invert the other.
            $order = Database::lockRow('orders', $orderId, $tenantId);
            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }

            // ---------------------------------------------------------------
            // Idempotency — DIRECT lookup, checked BEFORE any mutable-state
            // (pending-return) validation. Per the Phase 7F2 implementation
            // task's own explicit ordering requirement: a legitimate retry
            // of an already-successful RESTOCK must replay cleanly even
            // though the pending-return figure has since dropped to zero —
            // re-validating "is there still pending to return" before
            // checking for a replay would incorrectly 422 a valid retry.
            // ---------------------------------------------------------------
            $existingRows = Database::select(
                'SELECT delivery_event_item_id, request_fingerprint FROM delivery_rejection_returns
                  WHERE tenant_id = :t AND idempotency_key = :k
                  ORDER BY delivery_event_item_id ASC',
                ['t' => $tenantId, 'k' => $idempotencyKey]
            );

            if ($existingRows !== []) {
                // CORRUPT MIXED FINGERPRINT DEFENSE — every row sharing one
                // (tenant_id, idempotency_key) was, by construction, always
                // written by the SAME receiveReturn() call with the SAME
                // $fingerprint (this method never writes two different
                // fingerprints under one key). Rows disagreeing with EACH
                // OTHER should therefore be structurally impossible; if
                // ever observed, this is corrupted historical data, not a
                // normal conflict — fail hard rather than guess.
                $distinctFingerprints = array_unique(array_column($existingRows, 'request_fingerprint'));
                if (count($distinctFingerprints) > 1) {
                    throw HttpException::conflict(
                        'This idempotency key is associated with inconsistent historical return records and cannot be safely replayed.'
                    );
                }

                if (!hash_equals($distinctFingerprints[array_key_first($distinctFingerprints)], $fingerprint)) {
                    throw HttpException::conflict('This idempotency key was already used for a different request.');
                }

                // Exact replay — re-read fresh, never trust in-memory state.
                return self::presentReturnOutcome($orderId, $tenantId, $idempotencyKey, $trimmedReason);
            }

            // ---------------------------------------------------------------
            // 2026-12-14 (doc review point 1) — no new return on a CANCELLED
            // order. Cancelling a DISPATCHED/OUT_FOR_DELIVERY order runs
            // OrderService::restoreStock(), which credits the FULL ordered
            // quantity back to stock — the rejected goods included. A later
            // RESTOCK here would add those same goods a second time (and a
            // WRITTEN_OFF would record goods as lost that stock already
            // counts as back). The cancellation guard already refuses the
            // opposite order (cancel after a return); this closes the gap.
            // Checked after the replay lookup above, so a genuine retry of a
            // return recorded before the cancel still replays cleanly.
            // ---------------------------------------------------------------
            if ($order['status'] === 'CANCELLED') {
                throw HttpException::conflict(
                    'This order was cancelled, and cancelling it already put its full quantity back into stock. '
                    . 'Do not receive the return as well, or the same goods would be counted twice.'
                );
            }

            // ---------------------------------------------------------------
            // Genuinely new request — resolve + validate every item BEFORE
            // any write (VALIDATE-ALL-FIRST).
            // ---------------------------------------------------------------

            $eventItemIds = array_column($normalizedItems, 'deliveryEventItemId');
            $placeholders = implode(',', array_fill(0, count($eventItemIds), '?'));

            // Ownership + server-side derivation of order_item_id/product_id
            // in one batched query — the client never supplies either, and
            // this join (via delivery_events.order_id) is also the tenant/
            // order ownership gate: an id from a different order or tenant
            // simply produces no row here.
            $ownedRows = Database::select(
                "SELECT dei.id, dei.order_item_id, dei.rejected_qty, dei.return_status, oi.product_id
                   FROM delivery_event_items dei
                   JOIN delivery_events de ON de.id = dei.delivery_event_id
                   JOIN order_items oi ON oi.id = dei.order_item_id
                  WHERE de.tenant_id = ? AND de.order_id = ? AND dei.id IN ($placeholders)",
                array_merge([$tenantId, $orderId], $eventItemIds)
            );
            $ownedByEventItemId = [];
            foreach ($ownedRows as $row) {
                $ownedByEventItemId[$row['id']] = $row;
            }

            // Every fact row (active AND reversed) ever written for these
            // exact event-items — batched, never one query per item. Used
            // both to distinguish "no facts at all yet" (legacy fallback)
            // from "facts exist" (fact-based authority), and to compute the
            // current active-returned sum.
            $factRows = Database::select(
                "SELECT delivery_event_item_id, returned_qty, disposition, reversed_at
                   FROM delivery_rejection_returns
                  WHERE tenant_id = ? AND delivery_event_item_id IN ($placeholders)",
                array_merge([$tenantId], $eventItemIds)
            );
            $hasAnyFact = [];
            $activeReturnedByEventItem = [];
            $hasPriorActiveRestockByEventItem = [];
            foreach ($factRows as $row) {
                $hasAnyFact[$row['delivery_event_item_id']] = true;
                if ($row['reversed_at'] === null) {
                    $activeReturnedByEventItem[$row['delivery_event_item_id']] = Money::add(
                        $activeReturnedByEventItem[$row['delivery_event_item_id']] ?? '0',
                        (string) $row['returned_qty']
                    );
                    if ($row['disposition'] === 'RESTOCK') {
                        $hasPriorActiveRestockByEventItem[$row['delivery_event_item_id']] = true;
                    }
                }
            }

            $prepared = [];
            foreach ($normalizedItems as $item) {
                $eventItemId = $item['deliveryEventItemId'];
                $owned = $ownedByEventItemId[$eventItemId] ?? null;
                if ($owned === null) {
                    throw HttpException::validation(
                        ['items' => ['Delivery event item ' . $eventItemId . ' does not belong to this order.']]
                    );
                }

                $rejectedQty = (string) $owned['rejected_qty'];
                if (Money::compare($rejectedQty, '0') <= 0) {
                    throw HttpException::validation(
                        ['items' => ['Delivery event item ' . $eventItemId . ' has no rejected quantity and cannot be returned.']]
                    );
                }

                if (isset($hasAnyFact[$eventItemId])) {
                    $activeReturned = $activeReturnedByEventItem[$eventItemId] ?? '0';
                    $pendingBefore = Money::sub($rejectedQty, $activeReturned);
                    if (Money::compare($pendingBefore, '0') < 0) {
                        // OVER-RESOLUTION — already-active-returned exceeds
                        // rejected_qty for this event-item, from prior data.
                        // Refuse rather than compound an existing
                        // inconsistency.
                        throw HttpException::validation(
                            ['items' => ['Delivery event item ' . $eventItemId . '\'s return history is inconsistent and cannot be safely extended.']],
                            'Return quantity history is inconsistent for this order.'
                        );
                    }
                } else {
                    // Legacy fallback — no fact row has ever been written
                    // for this event-item, so the pre-7F1 return_status
                    // roll-up remains authoritative for it alone (never for
                    // the whole order, never for sibling event-items).
                    $pendingBefore = $owned['return_status'] === 'PENDING_RETURN' ? $rejectedQty : '0';
                }

                if (Money::compare($item['returnQty'], $pendingBefore) > 0) {
                    throw HttpException::businessRule('items',
                        'Delivery event item ' . $eventItemId . ': requested return ' . $item['returnQty']
                        . ' exceeds pending ' . $pendingBefore . '.');
                }

                $pendingAfter = Money::sub($pendingBefore, $item['returnQty']);

                $prepared[] = [
                    'deliveryEventItemId' => $eventItemId,
                    'orderItemId' => $owned['order_item_id'],
                    'productId' => $owned['product_id'],
                    'returnQty' => $item['returnQty'],
                    'disposition' => $item['disposition'],
                    'pendingBefore' => $pendingBefore,
                    'pendingAfter' => $pendingAfter,
                ];
            }

            // ---------------------------------------------------------------
            // Only now, after every requested item has fully validated,
            // write. Disposition governs the ONLY branch point: RESTOCK
            // increases stock via Stock::increase() (one movement per item,
            // never combined); WRITTEN_OFF never touches stock at all.
            // ---------------------------------------------------------------
            $inserts = [];
            foreach ($prepared as $p) {
                $stockMovementId = null;
                if ($p['disposition'] === 'RESTOCK') {
                    $movement = Stock::increase(
                        $tenantId, $p['productId'], $p['returnQty'], 'REJECTED_RETURN',
                        $orderId, $order['order_number'], 'Rejected quantity physically returned to warehouse'
                    );
                    $stockMovementId = $movement['movementId'];
                }

                $inserts[] = [
                    'id' => Uuid::v4(),
                    'tenant_id' => $tenantId,
                    'order_id' => $orderId,
                    'order_item_id' => $p['orderItemId'],
                    'delivery_event_item_id' => $p['deliveryEventItemId'],
                    'product_id' => $p['productId'],
                    'returned_qty' => $p['returnQty'],
                    'disposition' => $p['disposition'],
                    'reason' => $trimmedReason,
                    'actor_user_id' => $userId,
                    'stock_movement_id' => $stockMovementId,
                    'pending_before' => $p['pendingBefore'],
                    'pending_after' => $p['pendingAfter'],
                    // Literal client idempotencyKey, identical across every
                    // row this request writes — safe under
                    // UNIQUE(tenant_id, idempotency_key, delivery_event_item_id)
                    // precisely because each row's own delivery_event_item_id
                    // differs (Phase 7E4 composite-unique model, reused
                    // verbatim per the Phase 7F2 audit's own instruction).
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                ];
            }

            foreach ($inserts as $insert) {
                Database::insert('delivery_rejection_returns', $insert);
            }

            // return_status roll-up — display cache only, computed here
            // once per touched event-item (never trusted back by any
            // validation above or by any future request's own read of this
            // column). A single request can touch one event-item at most
            // once (duplicates rejected during normalization), so each
            // item's own freshly-computed pendingAfter IS the final live
            // pending for that event-item after this write — no second
            // query needed to recompute it.
            foreach ($prepared as $p) {
                $eventItemId = $p['deliveryEventItemId'];

                // Every request touches a given event-item at most once
                // (duplicates rejected during normalization), so combining
                // this request's own disposition with the prior-facts map
                // already built above (zero additional queries) fully
                // determines the roll-up — no re-read needed.
                $anyActiveRestock = ($hasPriorActiveRestockByEventItem[$eventItemId] ?? false) || $p['disposition'] === 'RESTOCK';
                $newStatus = Money::compare($p['pendingAfter'], '0') > 0
                    ? 'PENDING_RETURN'
                    : ($anyActiveRestock ? 'RETURN_CONFIRMED' : 'WRITTEN_OFF');

                Database::update('delivery_event_items', ['return_status' => $newStatus], 'id = :id', ['id' => $eventItemId]);
            }

            Audit::record(
                'delivery_rejected_return_received', 'order', $orderId,
                'Rejected quantity physically resolved on order ' . $order['order_number'],
                [
                    'items' => array_map(static fn (array $i): array => [
                        'deliveryEventItemId' => $i['delivery_event_item_id'],
                        'orderItemId' => $i['order_item_id'],
                        'returnQty' => Money::toFloat((string) $i['returned_qty']),
                        'disposition' => $i['disposition'],
                        'pendingBefore' => Money::toFloat((string) $i['pending_before']),
                        'pendingAfter' => Money::toFloat((string) $i['pending_after']),
                        'stockMovementId' => $i['stock_movement_id'],
                    ], $inserts),
                    'reason' => $trimmedReason,
                    'actorUserId' => $userId,
                ]
            );

            return self::presentReturnOutcome($orderId, $tenantId, $idempotencyKey, $trimmedReason);
        });
    }

    /**
     * Same canonicalization DeliveryReconciliationService::buildCloseFingerprint()/
     * DriverPortalService::buildFingerprint() already establish — ksort()
     * (top-level and per-item) then json_encode() then sha256. Items are
     * already deliveryEventItemId-sorted by assertAndNormalizeReturnItems()
     * before this is called, so submission order can never affect the hash.
     *
     * @param list<array{deliveryEventItemId:string,returnQty:string,disposition:string}> $normalizedItems
     */
    private static function buildReturnFingerprint(string $orderId, string $reason, array $normalizedItems): string
    {
        $payload = [
            'orderId' => $orderId,
            'reason' => $reason,
            'items' => array_map(static function (array $item): array {
                ksort($item);

                return $item;
            }, $normalizedItems),
        ];
        ksort($payload);

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * Pure-payload validation, no DB access, checked before the
     * transaction ever opens — mirrors assertAndNormalizeCloseItems()'s own
     * established shape exactly. Deliberately does NOT check ownership or
     * pending-quantity limits (both require a DB read under the order lock,
     * inside receiveReturn() itself). productId/orderItemId/stockQty/
     * pendingQty are never read from the payload even if present — every
     * one of those is derived server-side.
     *
     * @return list<array{deliveryEventItemId:string,returnQty:string,disposition:string}>
     */
    private static function assertAndNormalizeReturnItems(mixed $items): array
    {
        if (!is_array($items) || $items === []) {
            throw HttpException::validation(['items' => ['At least one item is required to record a physical return.']]);
        }

        $seen = [];
        $normalized = [];

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['deliveryEventItemId']) || !is_string($item['deliveryEventItemId']) || $item['deliveryEventItemId'] === '') {
                throw HttpException::validation(['items' => ['Each item must include a valid deliveryEventItemId.']]);
            }

            $eventItemId = $item['deliveryEventItemId'];
            if (isset($seen[$eventItemId])) {
                throw HttpException::validation(['items' => ['Duplicate deliveryEventItemId "' . $eventItemId . '" in the same request.']]);
            }
            $seen[$eventItemId] = true;

            $returnQtyRaw = $item['returnQty'] ?? null;
            if (!is_numeric($returnQtyRaw)) {
                throw HttpException::validation(['items' => ['returnQty must be a number for item ' . $eventItemId . '.']]);
            }

            $returnQty = Money::weight((string) $returnQtyRaw);
            if (Money::compare($returnQty, '0') <= 0) {
                throw HttpException::validation(['items' => ['returnQty must be greater than zero for item ' . $eventItemId . '.']]);
            }

            $disposition = $item['disposition'] ?? null;
            if (!in_array($disposition, ['RESTOCK', 'WRITTEN_OFF'], true)) {
                throw HttpException::validation(['items' => ['disposition must be RESTOCK or WRITTEN_OFF for item ' . $eventItemId . '.']]);
            }

            $normalized[] = ['deliveryEventItemId' => $eventItemId, 'returnQty' => $returnQty, 'disposition' => $disposition];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['deliveryEventItemId'] <=> $b['deliveryEventItemId']);

        return $normalized;
    }

    /**
     * The return-action response shape — re-read fresh (within the same
     * still-open transaction on the success path; against already-
     * committed state on the idempotent-replay path) rather than assembled
     * from in-memory state. $idempotencyKey is the literal client-supplied
     * value; a single DIRECT lookup (tenant_id, idempotency_key) finds
     * every row belonging to THIS logical request.
     *
     * pendingReturnQtyTotal is the authoritative, POST-write total for the
     * WHOLE order (every rejected event-item, not just the ones this
     * request touched) — computed via the same narrow duplicated formula
     * used during validation above, never a stale pre-transaction figure.
     */
    private static function presentReturnOutcome(string $orderId, string $tenantId, string $idempotencyKey, string $reason): array
    {
        $rows = Database::select(
            'SELECT drr.delivery_event_item_id, drr.order_item_id, drr.returned_qty, drr.disposition,
                    drr.pending_before, drr.pending_after, drr.stock_movement_id, drr.created_at,
                    u.name AS received_by_name
               FROM delivery_rejection_returns drr
               LEFT JOIN users u ON u.id = drr.actor_user_id
              WHERE drr.tenant_id = :t AND drr.idempotency_key = :k
              ORDER BY drr.delivery_event_item_id ASC',
            ['t' => $tenantId, 'k' => $idempotencyKey]
        );

        $returnedItems = array_map(static fn (array $row): array => [
            'deliveryEventItemId' => $row['delivery_event_item_id'],
            'orderItemId' => $row['order_item_id'],
            'returnQty' => Money::toFloat((string) $row['returned_qty']),
            'disposition' => $row['disposition'],
            'pendingBefore' => Money::toFloat((string) $row['pending_before']),
            'pendingAfter' => Money::toFloat((string) $row['pending_after']),
            'stockMovementId' => $row['stock_movement_id'],
        ], $rows);

        $receivedAt = $rows !== [] ? $rows[0]['created_at'] : null;
        $receivedByUserName = $rows !== [] ? $rows[0]['received_by_name'] : null;

        return [
            'orderId' => $orderId,
            'returnedItems' => $returnedItems,
            'pendingReturnQtyTotal' => Money::toFloat(self::authoritativePendingReturnTotalForOrder($orderId, $tenantId)),
            'receivedAt' => $receivedAt,
            'receivedByUserName' => $receivedByUserName,
            'reason' => $reason,
        ];
    }

    /**
     * Authoritative pending-return total across the WHOLE order — a
     * narrow, independent duplicate of DeliveryReconciliationService::
     * forOrder()'s own per-event-item formula (fact-based with legacy
     * fallback), computed here rather than by calling into that
     * presentation-oriented service, per the Phase 7F2 implementation
     * task's own explicit instruction. Two batched queries, never one per
     * event-item.
     */
    private static function authoritativePendingReturnTotalForOrder(string $orderId, string $tenantId): string
    {
        $eventItemRows = Database::select(
            'SELECT dei.id, dei.rejected_qty, dei.return_status
               FROM delivery_event_items dei
               JOIN delivery_events de ON de.id = dei.delivery_event_id
              WHERE de.tenant_id = :t AND de.order_id = :o AND dei.rejected_qty > 0',
            ['t' => $tenantId, 'o' => $orderId]
        );

        if ($eventItemRows === []) {
            return '0';
        }

        $eventItemIds = array_column($eventItemRows, 'id');
        $placeholders = implode(',', array_fill(0, count($eventItemIds), '?'));

        // One query for BOTH "has any fact ever existed" and the active
        // SUM — fetches all rows (active and reversed), exactly mirroring
        // the main write path's own single-query approach above.
        $factRows = Database::select(
            "SELECT delivery_event_item_id, returned_qty, reversed_at
               FROM delivery_rejection_returns
              WHERE tenant_id = ? AND delivery_event_item_id IN ($placeholders)",
            array_merge([$tenantId], $eventItemIds)
        );
        $hasAnyFact = [];
        $activeReturnedByEventItem = [];
        foreach ($factRows as $row) {
            $hasAnyFact[$row['delivery_event_item_id']] = true;
            if ($row['reversed_at'] === null) {
                $activeReturnedByEventItem[$row['delivery_event_item_id']] = Money::add(
                    $activeReturnedByEventItem[$row['delivery_event_item_id']] ?? '0',
                    (string) $row['returned_qty']
                );
            }
        }

        $total = '0';
        foreach ($eventItemRows as $ei) {
            $rejectedQty = (string) $ei['rejected_qty'];

            if (isset($hasAnyFact[$ei['id']])) {
                $pending = Money::sub($rejectedQty, $activeReturnedByEventItem[$ei['id']] ?? '0');
                $pending = Money::compare($pending, '0') < 0 ? '0' : $pending;
            } else {
                $pending = $ei['return_status'] === 'PENDING_RETURN' ? $rejectedQty : '0';
            }

            $total = Money::add($total, $pending);
        }

        return $total;
    }
}
