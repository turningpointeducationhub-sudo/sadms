<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Money;
use App\Support\Uuid;

/**
 * Vehicle Planning Phase 7E1 — read-only Admin delivery reconciliation,
 * extended by Phase 7E4 with exactly one write method: closeRemaining()
 * (permanent shortfall closure).
 *
 * Answers one question: "of what was ordered, how much has actually been
 * delivered, how much is permanently closed, and how much is still
 * outstanding — attempt by attempt." forOrder() itself remains entirely
 * read-only. closeRemaining() calls no OrderService/VehiclePlanService/
 * DriverPortalService write path either, and never touches stock, payments,
 * targets, or invoices — it writes only to partial_delivery_closures and
 * audit_logs.
 *
 * Deliberately its own service, not folded into OrderService or
 * DeliveryItemProgressService — OrderService already carries every order
 * write path and the Phase 7E audit explicitly calls for a focused service
 * rather than overloading it; DeliveryItemProgressService stays exactly
 * what it already is (the shared delivered/remaining-qty primitive this
 * class calls into, never duplicates) so the two can never quietly define
 * "remaining" differently. Vehicle Planning Phase 7E4's own pre-
 * implementation audit's explicit write-ownership recommendation: closure
 * is a reconciliation-domain write, colocated with the read model it
 * extends, not VehiclePlanService (no vehicle-plan mutation at all) and not
 * DriverPortalService (SUPER_ADMIN-only, no Driver involvement).
 *
 * Every query here is tenant-scoped explicitly (never trusting a bare FK
 * join alone) — the order row itself is the tenant gate, matching every
 * other per-order Admin read in this codebase (PodEvidenceService's own
 * adminEvidenceForOrderOnly() is the direct precedent this class mirrors).
 */
final class DeliveryReconciliationService
{
    public const OPEN = 'OPEN';
    public const PARTIAL = 'PARTIAL';
    public const FULLY_DELIVERED = 'FULLY_DELIVERED';
    public const CLOSED_WITH_SHORTFALL = 'CLOSED_WITH_SHORTFALL';

    /**
     * Full reconciliation payload for one order: summary + per-item
     * breakdown + full attempt history + (Vehicle Planning Phase 7E3G)
     * additive release/active-plan metadata + (Vehicle Planning Phase 7E4)
     * closure history + (Vehicle Planning Phase 7F1) physical-return
     * history and an authoritative pending-return figure. Eleven fixed
     * queries regardless of how many items/attempts/closures/returns the
     * order has — never one query per item/event/closure/return — of
     * which one (the reconsumption-sum query) is skipped entirely when
     * the order has no return history at all, mirroring the pre-existing
     * empty-input-skip convention the attempts/event-items query already
     * established.
     *
     * @return array<string,mixed>
     */
    public static function forOrder(string $orderId): array
    {
        $tenantId = Auth::tenantId();

        // Query 1 — the order itself, and the tenant gate every other
        // query below relies on implicitly (an order_item_id/delivery_
        // event_id that didn't come from THIS order's own rows below can
        // never be reached, so no further explicit tenant check is needed
        // per row — same reasoning PodEvidenceService::adminEvidenceForOrderOnly()
        // already documents for its own identical shape).
        $order = Database::selectOne(
            'SELECT id, order_number, status FROM orders WHERE id = :o AND tenant_id = :t AND deleted_at IS NULL',
            ['o' => $orderId, 't' => $tenantId]
        );
        if ($order === null) {
            throw HttpException::notFound('Order');
        }

        // Query 2 — every line on this order.
        $orderItems = Database::select(
            'SELECT oi.id, oi.product_name, oi.sku, oi.unit_code, oi.quantity,
                    (SELECT MIN(u.decimal_places) FROM units u
                      WHERE u.tenant_id = :t AND u.code = oi.unit_code AND u.deleted_at IS NULL) AS decimal_places
               FROM order_items oi
              WHERE oi.order_id = :o
              ORDER BY oi.created_at ASC, oi.id ASC',
            ['o' => $orderId, 't' => $tenantId]
        );
        // P28a — whole-unit rule per line (same default/cap as the driver screen); additive output only.
        $unitDecimalsByItem = [];
        foreach ($orderItems as $oi) {
            $unitDecimalsByItem[$oi['id']] = $oi['decimal_places'] === null ? 3 : max(0, min(3, (int) $oi['decimal_places']));
        }

        // Query 3 — cumulative delivered/rejected per item, batched via the
        // delivery_events -> order_id link (delivery_event_items itself
        // carries no order_id column) and tenant-scoped through that join.
        //
        // Vehicle Planning Phase 7F1 — this query no longer also computes a
        // pending_return column: delivery_event_items.return_status is now
        // documented as a non-authoritative roll-up/display cache only (see
        // the Phase 7F reconsumption-allocation audit §20-21), and the
        // authoritative pending-return figure is computed further below
        // (search "Phase 7F1 — authoritative pending-return") from the new
        // delivery_rejection_returns fact table, with a legacy fallback to
        // this exact same return_status-based formula for any event-item
        // that predates 7F1 (has rejected_qty>0 but zero fact rows yet).
        $deliveredRows = Database::select(
            'SELECT dei.order_item_id,
                    COALESCE(SUM(dei.delivered_qty), 0) AS delivered,
                    COALESCE(SUM(dei.rejected_qty), 0) AS rejected
               FROM delivery_event_items dei
               JOIN delivery_events de ON de.id = dei.delivery_event_id
              WHERE de.tenant_id = :t AND de.order_id = :o
              GROUP BY dei.order_item_id',
            ['t' => $tenantId, 'o' => $orderId]
        );
        $deliveredByItem = [];
        foreach ($deliveredRows as $row) {
            $deliveredByItem[$row['order_item_id']] = $row;
        }
        $hasAnyAttemptRows = $deliveredRows !== [];

        // Query 4 — active (never-reversed) permanent closures per item.
        $closureRows = Database::select(
            'SELECT order_item_id, COALESCE(SUM(qty), 0) AS closed
               FROM partial_delivery_closures
              WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL
              GROUP BY order_item_id',
            ['t' => $tenantId, 'o' => $orderId]
        );
        $closedByItem = [];
        foreach ($closureRows as $row) {
            $closedByItem[$row['order_item_id']] = (string) $row['closed'];
        }

        // Query 5 — every attempt on this order, in order. Moved here
        // (Phase 7F1) from its original position after the per-item loop
        // below, because the authoritative pending-return computation that
        // loop now needs (via $eventItemRows just below) has zero
        // dependency on anything the loop itself produces — same content,
        // same result, just executed earlier so its own output can feed
        // the loop instead of only $attempts further down.
        $eventRows = Database::select(
            'SELECT de.id, de.event_type, de.created_at, de.recipient_name, de.notes, de.failure_reason,
                    de.vehicle_plan_id, vp.plan_number,
                    d.name AS driver_name, d.code AS driver_code
               FROM delivery_events de
               LEFT JOIN vehicle_plans vp ON vp.id = de.vehicle_plan_id
               LEFT JOIN drivers d ON d.id = de.recorded_by_driver_id
              WHERE de.tenant_id = :t AND de.order_id = :o
              ORDER BY de.created_at ASC, de.order_event_seq ASC, de.id ASC',
            ['t' => $tenantId, 'o' => $orderId]
        );

        // Query 6 — every delivery_event_items row for those attempts,
        // batched by delivery_event_id IN (...) rather than one query per
        // attempt. Vehicle Planning Phase 7F1 — now also selects `id`
        // (previously unselected) so this exact result can be reused below
        // for the authoritative pending-return computation, instead of a
        // second, redundant query fetching the same rows again.
        $itemsByEvent = [];
        $eventItemRows = [];
        if ($eventRows !== []) {
            $eventIds = array_column($eventRows, 'id');
            $placeholders = implode(',', array_fill(0, count($eventIds), '?'));
            $eventItemRows = Database::select(
                "SELECT id, delivery_event_id, order_item_id, delivered_qty, rejected_qty, rejection_reason, return_status
                   FROM delivery_event_items
                  WHERE delivery_event_id IN ($placeholders)",
                $eventIds
            );
            foreach ($eventItemRows as $row) {
                $itemsByEvent[$row['delivery_event_id']][] = $row;
            }
        }

        // Query 7 — Vehicle Planning Phase 7F1: every physical-return/
        // write-off fact for this order (both active and reversed —
        // reversed rows still appear in returnHistory[] below, mirroring
        // partial_delivery_closures'/closures[]'s own established
        // convention of never dropping a reversed row from history).
        $returnRows = Database::select(
            'SELECT drr.id, drr.delivery_event_item_id, drr.trip_return_expectation_id, drr.order_item_id, drr.product_id,
                    drr.returned_qty, drr.disposition, drr.reason, drr.created_at, drr.reversed_at,
                    drr.stock_movement_id, drr.receiving_godown_id, drr.receipt_batch_id, g.name AS receiving_godown_name,
                    u.name AS received_by_name
               FROM delivery_rejection_returns drr
               LEFT JOIN users u ON u.id = drr.actor_user_id
               LEFT JOIN godowns g ON g.id = drr.receiving_godown_id
              WHERE drr.tenant_id = :t AND drr.order_id = :o
              ORDER BY drr.created_at ASC, drr.id ASC',
            ['t' => $tenantId, 'o' => $orderId]
        );

        // Query 8 — Vehicle Planning Phase 7F1: active (never-reversed)
        // reconsumption SUM per return fact, batched by
        // delivery_rejection_return_id IN (...). Skipped entirely when
        // $returnRows is empty (no return history for this order at all),
        // mirroring Query 6's own established empty-input-skip convention
        // immediately above — never a query per return fact.
        $reconsumedByReturn = [];
        if ($returnRows !== []) {
            $returnIds = array_column($returnRows, 'id');
            $returnPlaceholders = implode(',', array_fill(0, count($returnIds), '?'));
            $reconsumptionRows = Database::select(
                "SELECT delivery_rejection_return_id, COALESCE(SUM(qty), 0) AS reconsumed
                   FROM delivery_return_reconsumptions
                  WHERE tenant_id = ? AND reversed_at IS NULL AND delivery_rejection_return_id IN ($returnPlaceholders)
                  GROUP BY delivery_rejection_return_id",
                array_merge([$tenantId], $returnIds)
            );
            foreach ($reconsumptionRows as $row) {
                $reconsumedByReturn[$row['delivery_rejection_return_id']] = (string) $row['reconsumed'];
            }
        }

        // Vehicle Planning Phase 7F1 — authoritative pending-return
        // quantity, per order_item, plus return-domain data-inconsistency
        // detection. Superseds delivery_event_items.return_status as the
        // source of truth the MOMENT any delivery_rejection_returns row
        // exists for a given delivery_event_item (return_status stays the
        // authoritative answer ONLY for an event-item with rejected_qty>0
        // and literally zero fact rows — a pre-7F1 historical row, or one
        // 7F1's own fixtures/tests never touched) — see the Phase 7F
        // pre-implementation audit §28-31 legacy-fallback decision.
        //
        // active returned/reconsumed SUMs both use reversed_at IS NULL
        // (a reversed fact contributes nothing to either side), computed
        // entirely from $returnRows/$reconsumedByReturn above — zero
        // additional queries.
        $activeReturnedByEventItem = [];
        $hasFactRowsByEventItem = [];
        $activeReturnedByExpectation = [];
        foreach ($returnRows as $row) {
            // P28b — a record of a trip expectation (goods never attempted) has no attempt line.
            if ($row['delivery_event_item_id'] === null) {
                if ($row['reversed_at'] === null) {
                    $activeReturnedByExpectation[$row['trip_return_expectation_id']] = Money::add(
                        $activeReturnedByExpectation[$row['trip_return_expectation_id']] ?? '0', (string) $row['returned_qty']);
                }
                continue;
            }
            $hasFactRowsByEventItem[$row['delivery_event_item_id']] = true;
            if ($row['reversed_at'] === null) {
                $activeReturnedByEventItem[$row['delivery_event_item_id']] = Money::add(
                    $activeReturnedByEventItem[$row['delivery_event_item_id']] ?? '0',
                    (string) $row['returned_qty']
                );
            }
        }

        $pendingReturnByOrderItem = [];
        // Vehicle Planning Phase 7F3 — the same per-event-item authoritative
        // pending figure this loop already computes below is also needed,
        // UN-aggregated, by the Admin return-receipt dialog (it must submit
        // deliveryEventItemId-scoped requests, never an order-item-level
        // guess). Retained here instead of being discarded after the
        // order-item SUM — zero additional queries, this loop already walks
        // every event-item exactly once.
        $pendingByEventItem = [];
        $returnDataInconsistencies = [];
        foreach ($eventItemRows as $ei) {
            $eventItemId = $ei['id'];
            $itemIdForPending = $ei['order_item_id'];
            $rejectedQtyForPending = (string) $ei['rejected_qty'];

            if (isset($hasFactRowsByEventItem[$eventItemId])) {
                $activeReturned = $activeReturnedByEventItem[$eventItemId] ?? '0';
                $rawPending = Money::sub($rejectedQtyForPending, $activeReturned);
                if (Money::compare($rawPending, '0') < 0) {
                    // active returned/write-off sum exceeds what was ever
                    // rejected on this event-item — structurally impossible
                    // once 7F2's own locked cumulative check ships, but this
                    // is a read path: report it, never hide it behind a
                    // silent clamp (same discipline the existing
                    // delivered+closed>ordered check above already uses).
                    $returnDataInconsistencies[] = [
                        'type' => 'OVER_RESOLVED_RETURN',
                        'deliveryEventItemId' => $eventItemId,
                        'orderItemId' => $itemIdForPending,
                        'rejectedQty' => Money::toFloat($rejectedQtyForPending),
                        'activeReturnedQty' => Money::toFloat($activeReturned),
                    ];
                    $pendingForEventItem = '0';
                } else {
                    $pendingForEventItem = $rawPending;
                }
            } else {
                // Legacy fallback — no delivery_rejection_returns row has
                // ever been written for this event-item, so the pre-7F1
                // return_status roll-up remains authoritative for it alone.
                $pendingForEventItem = $ei['return_status'] === 'PENDING_RETURN' ? $rejectedQtyForPending : '0';
            }

            $pendingByEventItem[$eventItemId] = $pendingForEventItem;

            $pendingReturnByOrderItem[$itemIdForPending] = Money::add(
                $pendingReturnByOrderItem[$itemIdForPending] ?? '0',
                $pendingForEventItem
            );
        }

        // P28b — expected returns: planned on a trip, never actioned, recorded at Complete Plan. Their pending quantity
        // joins the same per-item pending figure (and so the same Receive Rejected Return dialog and the same
        // re-plan gate); an over-resolved one is reported, never hidden.
        $expectationRows = Database::select(
            'SELECT tre.id, tre.order_item_id, tre.vehicle_plan_id, tre.expected_qty, tre.planned_qty, tre.created_at,
                    tre.quantity_basis, vp.plan_number
               FROM trip_return_expectations tre
               JOIN vehicle_plans vp ON vp.id = tre.vehicle_plan_id
              WHERE tre.tenant_id = :t AND tre.order_id = :o
              ORDER BY tre.created_at ASC, tre.id ASC',
            ['t' => $tenantId, 'o' => $orderId]
        );
        $expectedReturns = [];
        foreach ($expectationRows as $tre) {
            $raw = Money::sub((string) $tre['expected_qty'], $activeReturnedByExpectation[$tre['id']] ?? '0');
            if (Money::compare($raw, '0') < 0) {
                $returnDataInconsistencies[] = [
                    'type' => 'OVER_RESOLVED_EXPECTED_RETURN',
                    'tripReturnExpectationId' => $tre['id'],
                    'orderItemId' => $tre['order_item_id'],
                    'expectedQty' => Money::toFloat((string) $tre['expected_qty']),
                    'activeReturnedQty' => Money::toFloat($activeReturnedByExpectation[$tre['id']] ?? '0'),
                ];
                $raw = '0';
            }
            $pendingReturnByOrderItem[$tre['order_item_id']] = Money::add($pendingReturnByOrderItem[$tre['order_item_id']] ?? '0', $raw);
            $expectedReturns[] = [
                'tripReturnExpectationId' => $tre['id'],
                'orderItemId' => $tre['order_item_id'],
                'vehiclePlanId' => $tre['vehicle_plan_id'],
                'vehiclePlanNumber' => $tre['plan_number'],
                'expectedQty' => Money::toFloat((string) $tre['expected_qty']),
                'pendingReturnQty' => Money::toFloat($raw),
                'recordedAt' => $tre['created_at'],
                'basis' => $tre['quantity_basis'],
            ];
        }

        // Reconsumption-side inconsistency: an active reconsumption SUM
        // exceeding its own return fact's returned_qty — structurally
        // impossible once 7F2's own locked application-level SUM invariant
        // ships (delivery_return_reconsumptions.qty is never CHECK-
        // constrained against returned_qty at the DB level, since MySQL/
        // MariaDB CHECK constraints cannot reference other rows), but a
        // read path must still surface it if fixture/historical data ever
        // produces it, never hide it.
        foreach ($returnRows as $row) {
            if ($row['reversed_at'] !== null) {
                continue;
            }
            $reconsumedForRow = $reconsumedByReturn[$row['id']] ?? '0';
            if (Money::compare($reconsumedForRow, (string) $row['returned_qty']) > 0) {
                $returnDataInconsistencies[] = [
                    'type' => 'OVER_ALLOCATED_RECONSUMPTION',
                    'deliveryRejectionReturnId' => $row['id'],
                    'returnedQty' => Money::toFloat((string) $row['returned_qty']),
                    'reconsumedQty' => Money::toFloat($reconsumedForRow),
                ];
            }
        }

        $items = [];
        $orderedTotal = '0';
        $deliveredTotal = '0';
        $closedTotal = '0';
        $remainingTotal = '0';
        $inconsistencies = [];

        foreach ($orderItems as $oi) {
            $ordered = (string) $oi['quantity'];
            $delivered = (string) ($deliveredByItem[$oi['id']]['delivered'] ?? '0');
            $rejected = (string) ($deliveredByItem[$oi['id']]['rejected'] ?? '0');
            $pendingReturn = $pendingReturnByOrderItem[$oi['id']] ?? '0';
            $closed = $closedByItem[$oi['id']] ?? '0';

            // remaining = ordered - delivered - closed (Phase 7E design
            // section 9). Rejected quantity never reduces remaining — it is
            // informational only until either redelivered or permanently
            // closed (Phase 7E1 design principle, section 12).
            $rawRemaining = Money::sub(Money::sub($ordered, $delivered), $closed);

            // Never silently mask bad historical data. A negative raw
            // remaining means delivered+closed exceeds ordered, which
            // should be structurally impossible once Phase 7E4's own
            // locked cumulative check ships — but this is a READ path, and
            // a read path must report an inconsistency it finds, not hide
            // it behind a clamp. The clamp still happens (a UI cannot
            // render a negative quantity meaningfully), but the raw fact is
            // surfaced alongside it.
            $isInconsistent = Money::compare($rawRemaining, '0') < 0;
            if ($isInconsistent) {
                $inconsistencies[] = [
                    'orderItemId' => $oi['id'],
                    'orderedQty' => Money::toFloat($ordered),
                    'deliveredQty' => Money::toFloat($delivered),
                    'closedQty' => Money::toFloat($closed),
                    'rawRemainingQty' => Money::toFloat($rawRemaining),
                ];
            }
            $remaining = $isInconsistent ? '0' : $rawRemaining;

            $orderedTotal = Money::add($orderedTotal, $ordered);
            $deliveredTotal = Money::add($deliveredTotal, $delivered);
            $closedTotal = Money::add($closedTotal, $closed);
            $remainingTotal = Money::add($remainingTotal, $remaining);

            $items[] = [
                'orderItemId' => $oi['id'],
                'productName' => $oi['product_name'],
                'sku' => $oi['sku'],
                'unit' => $oi['unit_code'],
                'unitDecimals' => $unitDecimalsByItem[$oi['id']],
                'orderedQty' => Money::toFloat($ordered),
                'cumulativeDeliveredQty' => Money::toFloat($delivered),
                'cumulativeRejectedQty' => Money::toFloat($rejected),
                'activeClosedQty' => Money::toFloat($closed),
                'remainingQty' => Money::toFloat($remaining),
                'unresolvedPendingReturnQty' => Money::toFloat($pendingReturn),
                'dataInconsistent' => $isInconsistent,
            ];
        }

        // Legacy compatibility (Phase 7E1 design section 17 / audit section
        // 22): an order with zero delivery_event_items rows at all predates
        // Phase 7B, or simply has no attempt yet. A DELIVERED order in that
        // state was always all-or-nothing before this feature existed —
        // this is a pure DISPLAY override (never writes a synthetic
        // delivery_event_items row), the exact same rule
        // DeliveryItemProgressService::deliveryProgress() already
        // establishes and this method deliberately reuses rather than
        // re-deriving.
        if (!$hasAnyAttemptRows && $order['status'] === 'DELIVERED') {
            $deliveredTotal = $orderedTotal;
            $remainingTotal = '0';
            foreach ($items as &$item) {
                $item['cumulativeDeliveredQty'] = $item['orderedQty'];
                $item['remainingQty'] = 0.0;
            }
            unset($item);
        }

        $resolutionState = self::resolutionState(
            $orderedTotal, $deliveredTotal, $closedTotal, $remainingTotal, $hasAnyAttemptRows, $order['status']
        );

        // $eventRows/$itemsByEvent were already fetched above (Query 5/6,
        // moved up in Phase 7F1 to also feed the authoritative
        // pending-return computation) — reused here unmodified for
        // $attempts, never re-queried.
        $productById = [];
        foreach ($orderItems as $oi) {
            $productById[$oi['id']] = ['productName' => $oi['product_name'], 'sku' => $oi['sku']];
        }

        $attempts = array_map(
            static function (array $event) use ($itemsByEvent, $productById, $pendingByEventItem): array {
                $lines = $itemsByEvent[$event['id']] ?? [];

                return [
                    'eventId' => $event['id'],
                    'eventType' => $event['event_type'],
                    'occurredAt' => $event['created_at'],
                    'driverName' => $event['driver_name'],
                    'driverCode' => $event['driver_code'],
                    'vehiclePlanId' => $event['vehicle_plan_id'],
                    'vehiclePlanNumber' => $event['plan_number'],
                    'recipientName' => $event['recipient_name'],
                    'notes' => $event['notes'],
                    'failureReason' => $event['failure_reason'],
                    // POD is deliberately NOT resolved here — the existing,
                    // unmodified PodEvidenceViewer already resolves every
                    // event's own evidence by exact delivery_event_id via
                    // GET /orders/{orderId}/pod-evidence (Phase 7E1 design
                    // section 11: "reuse existing exact-event association
                    // concept... rather than duplicating binary/content
                    // logic"). Duplicating that lookup here would be a
                    // second place "which evidence belongs to which event"
                    // could drift from PodEvidenceService's own answer.
                    'items' => array_map(
                        // Vehicle Planning Phase 7F3 — deliveryEventItemId
                        // and pendingReturnQty added additively. `id` was
                        // already selected by Query 6 above (just never
                        // returned here before); pendingReturnQty is read
                        // from $pendingByEventItem, computed by the SAME
                        // authoritative loop that already produces
                        // items[].unresolvedPendingReturnQty — never
                        // re-derived from rejectedQty/returnStatus alone.
                        static fn (array $line): array => [
                            'deliveryEventItemId' => $line['id'],
                            'orderItemId' => $line['order_item_id'],
                            'productName' => $productById[$line['order_item_id']]['productName'] ?? null,
                            'deliveredQty' => Money::toFloat((string) $line['delivered_qty']),
                            'rejectedQty' => Money::toFloat((string) $line['rejected_qty']),
                            'rejectionReason' => $line['rejection_reason'],
                            'returnStatus' => $line['return_status'],
                            'pendingReturnQty' => Money::toFloat($pendingByEventItem[$line['id']] ?? '0'),
                        ],
                        $lines
                    ),
                ];
            },
            $eventRows
        );

        // Query 9 — Vehicle Planning Phase 7E3G: the CURRENT active
        // membership for this order (active_order_id = order_id), if any —
        // at most one row, per the existing UNIQUE(tenant_id,
        // active_order_id) invariant (Phase 7E3A). This single field triple
        // is deliberately reused for BOTH of two different points in the
        // release/re-plan lifecycle, never two separate flags: before a
        // release it identifies the just-COMPLETED source plan (the "release
        // from" target and the exact planId the release POST needs); after
        // Admin re-adds the order to a new plan, the SAME fields point at
        // that new plan instead — activeVehiclePlanStatus alone tells the
        // caller which situation it is. Read-only — no write, no lock.
        $activeMembership = Database::selectOne(
            'SELECT vp.id AS vehicle_plan_id, vp.plan_number, vp.status
               FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = :t AND vpo.order_id = :o AND vpo.active_order_id = vpo.order_id',
            ['t' => $tenantId, 'o' => $orderId]
        );

        // Query 10 — the MOST RECENT release, across every historical
        // membership this order has ever had (a repeated re-plan chain can
        // have several). Tiebreak is `vpo.created_at DESC`, NOT `vpo.id
        // DESC`: released_for_replan_at is stamped via Clock::utc() (SECOND
        // precision only — see that class's own doc comment), so two
        // releases of the same order within one second (easily hit in a
        // fast automated test, not impossible in production) would tie on
        // released_for_replan_at alone; `id` is a random UUIDv4 with zero
        // correlation to real chronology, but `created_at` is MySQL's own
        // DEFAULT CURRENT_TIMESTAMP(3) — genuinely millisecond-precise, and
        // a later-created membership (the one belonging to Plan B) is
        // structurally always created after the one it replaced (Plan A's),
        // so this tiebreak is reliably chronological. Independent of
        // $activeMembership above: this can be non-null even when an active
        // membership currently exists (Plan A's own release stays visible
        // as history even after Plan B is added), and null-out only when
        // this order has literally never been released.
        $latestRelease = Database::selectOne(
            'SELECT vpo.released_for_replan_at, vpo.release_reason, vp.plan_number, ru.name AS released_by_name
               FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
               LEFT JOIN users ru ON ru.id = vpo.released_by_user_id
              WHERE vpo.tenant_id = :t AND vpo.order_id = :o AND vpo.released_for_replan_at IS NOT NULL
              ORDER BY vpo.released_for_replan_at DESC, vpo.created_at DESC
              LIMIT 1',
            ['t' => $tenantId, 'o' => $orderId]
        );

        // Query 11 — Vehicle Planning Phase 7E4: closure HISTORY (every row,
        // including reversed ones — reversed_at is returned per row so a
        // caller/UI can show "this one was later reversed" rather than
        // silently dropping it; the aggregate activeClosedQty above already
        // excludes reversed rows on its own, independently, via query 4's
        // own WHERE clause — this history list never feeds back into any
        // quantity total).
        //
        // ORDER BY created_at ASC, id ASC — deterministic (MySQL never
        // returns these rows in a genuinely random order across repeated
        // reads of the same data) but NOT a claimed strict chronological
        // guarantee under a same-millisecond tie between two closures on
        // the same order (id is a random UUIDv4, no chronological
        // correlation — the exact class of bug the Phase 7E3 cleanup turn
        // fixed elsewhere for released_for_replan_at ordering). Accepted
        // here specifically because this ordering is PURE DISPLAY
        // CONVENIENCE — nothing in this service or elsewhere ever consults
        // "which closure came first" for a business decision (unlike, e.g.,
        // "the most recently released plan", which does drive real
        // eligibility/audit logic and therefore uses the created_at-based
        // fix). If a future phase ever needs strict same-millisecond
        // closure ordering as a business fact, revisit this the same way.
        $closureHistoryRows = Database::select(
            'SELECT pdc.id, pdc.order_item_id, pdc.qty, pdc.reason, pdc.created_at, pdc.reversed_at,
                    u.name AS closed_by_name
               FROM partial_delivery_closures pdc
               LEFT JOIN users u ON u.id = pdc.actor_user_id
              WHERE pdc.tenant_id = :t AND pdc.order_id = :o
              ORDER BY pdc.created_at ASC, pdc.id ASC',
            ['t' => $tenantId, 'o' => $orderId]
        );
        $closures = array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'orderItemId' => $row['order_item_id'],
            'qty' => Money::toFloat((string) $row['qty']),
            'reason' => $row['reason'],
            'closedByUserName' => $row['closed_by_name'],
            'createdAt' => $row['created_at'],
            'reversedAt' => $row['reversed_at'],
        ], $closureHistoryRows);

        // Vehicle Planning Phase 7F1 — physical-return history, built from
        // $returnRows/$reconsumedByReturn already fetched above (Query 7/8)
        // — zero additional queries. reconsumedQty/unconsumedQty are
        // included per the Phase 7F reconsumption-allocation audit's own
        // recommendation ("YES, if it costs one batched aggregate query and
        // materially improves audit visibility" — it costs zero additional
        // queries here, since Query 8 already computed the sums this needs).
        // A negative raw unconsumed value is clamped to 0 for display only
        // AFTER the corresponding OVER_ALLOCATED_RECONSUMPTION entry has
        // already been recorded above — same discipline every other
        // inconsistency-surfacing clamp in this method already follows.
        $returnHistory = array_map(static function (array $row) use ($reconsumedByReturn, $unitDecimalsByItem): array {
            $returnedQty = (string) $row['returned_qty'];
            $reconsumedQty = $reconsumedByReturn[$row['id']] ?? '0';
            $rawUnconsumed = Money::sub($returnedQty, $reconsumedQty);
            $unconsumedQty = Money::compare($rawUnconsumed, '0') < 0 ? '0' : $rawUnconsumed;

            return [
                'id' => $row['id'],
                'deliveryEventItemId' => $row['delivery_event_item_id'],
                'tripReturnExpectationId' => $row['trip_return_expectation_id'],
                'orderItemId' => $row['order_item_id'],
                'productId' => $row['product_id'],
                'receivingGodownId' => $row['receiving_godown_id'],
                'receivingGodownName' => $row['receiving_godown_name'],
                'receiptBatchId' => $row['receipt_batch_id'],
                'returnedQty' => Money::toFloat($returnedQty),
                'disposition' => $row['disposition'],
                'reason' => $row['reason'],
                'receivedByUserName' => $row['received_by_name'],
                'createdAt' => $row['created_at'],
                'reversedAt' => $row['reversed_at'],
                'stockMovementId' => $row['stock_movement_id'],
                'reconsumedQty' => Money::toFloat($reconsumedQty),
                'unconsumedQty' => Money::toFloat($unconsumedQty),
                // P28a — a quantity recorded before the whole-unit check (e.g. 0.5 BAG) is shown as recorded and
                // flagged; it is never rounded or rewritten.
                'breaksWholeUnitRule' => !self::fitsUnitDecimals($returnedQty, $unitDecimalsByItem[$row['order_item_id']] ?? 3),
            ];
        }, $returnRows);

        return [
            'orderId' => $order['id'],
            'orderNumber' => $order['order_number'],
            'orderStatus' => $order['status'],
            'deliveryProgress' => DeliveryItemProgressService::deliveryProgress($orderId),
            'resolutionState' => $resolutionState,
            'orderedQtyTotal' => Money::toFloat($orderedTotal),
            'deliveredQtyTotal' => Money::toFloat($deliveredTotal),
            'closedQtyTotal' => Money::toFloat($closedTotal),
            'remainingQtyTotal' => Money::toFloat($remainingTotal),
            'items' => $items,
            'attempts' => $attempts,
            // Present only when non-empty — never a source of alarm for the
            // overwhelming common case where the data is perfectly
            // consistent. A non-empty list here always means Phase 7E4's
            // own locked cumulative check has not shipped yet or historical
            // data predates it; it never means this READ introduced the
            // problem.
            'dataInconsistencies' => $inconsistencies,
            // Vehicle Planning Phase 7F1 — physical-return history and its
            // own, separately-shaped inconsistency list (deliberately NOT
            // merged into dataInconsistencies[] above: that array's entries
            // have a fixed delivered/closed/ordered shape describing the
            // delivered+closed>ordered check; a return-domain inconsistency
            // describes a structurally different fact — over-resolved
            // rejection or over-allocated reconsumption — and forcing it
            // into the same shape would make both harder to consume
            // correctly than two small, clearly-named arrays).
            'returnHistory' => $returnHistory,
            // P28b — expected returns of never-attempted goods (additive).
            'expectedReturns' => $expectedReturns,
            // P28b recovery mode: Receive Rejected Return refuses while paused (null = receipts open).
            'receiptsPausedMessage' => self::p28bReceiptsPausedMessage(),
            'returnDataInconsistencies' => $returnDataInconsistencies,
            // Vehicle Planning Phase 7E3G — additive planning/release
            // metadata only. Never affects deliveryProgress/resolutionState/
            // any quantity total above; release is a planning-eligibility
            // fact, not a reconciliation-math fact.
            'activeVehiclePlanId' => $activeMembership['vehicle_plan_id'] ?? null,
            'activeVehiclePlanNumber' => $activeMembership['plan_number'] ?? null,
            'activeVehiclePlanStatus' => $activeMembership['status'] ?? null,
            'releasedForReplanAt' => $latestRelease['released_for_replan_at'] ?? null,
            'releaseReason' => $latestRelease['release_reason'] ?? null,
            'releasedByUserName' => $latestRelease['released_by_name'] ?? null,
            'releasedFromPlanNumber' => $latestRelease['plan_number'] ?? null,
            // Vehicle Planning Phase 7E4 — closure history, additive.
            'closures' => $closures,
            // Which mutation routes THIS deployment actually exposes (see
            // Support\Capabilities). The frontend requires this AND the data.
            'capabilities' => \App\Support\Capabilities::all(),
        ];
    }

    // =======================================================================
    // Vehicle Planning Phase 7E4 — permanent shortfall closure (write path)
    // =======================================================================

    /**
     * POST /orders/{id}/delivery-reconciliation/close-remaining
     *
     * Permanently closes some or all of an order's still-remaining
     * undelivered quantity, per item, with explicit quantities — the
     * remaining undelivered quantity will not be delivered on any future
     * trip. Never marks the order DELIVERED, never mutates
     * orders.status/vehicle_plans/vehicle_plan_orders/vehicle_plan_order_items/
     * invoices/stock/payments — this method's only writes are to
     * partial_delivery_closures and audit_logs.
     *
     * VALIDATE-ALL-FIRST, single transaction, order-row lock only (the same
     * shared lock releaseForReplan()/addOrderToPlan()/
     * DriverPortalService::lockActivePlanOrder() all already use — this is
     * what serializes closure against a concurrent release, re-plan add, or
     * (structurally, since Driver writes require a DISPATCHED plan and
     * closure requires the active plan to NOT be DISPATCHED) makes a
     * genuine concurrent Driver-delivery-vs-closure race unreachable by
     * construction rather than merely arbitrated by this lock).
     *
     * Vehicle Planning Phase 7E4 idempotency-blocker audit — FINAL MODEL:
     * COMPOSITE UNIQUE KEY. partial_delivery_closures carries UNIQUE(
     * tenant_id, idempotency_key, order_item_id) (widened from the
     * original two-column key by the 2026_09_17 migration). The client's
     * own single, literal idempotencyKey is stored UNCHANGED on every row
     * this request inserts — never derived, never hashed, never
     * per-item-transformed. This is what makes "find every row belonging
     * to this logical request" a single direct query
     * (WHERE tenant_id = ? AND idempotency_key = ?), with no need to
     * already know the request's own item list to look it up — the
     * property that made the earlier derived-key design rejected: that
     * design could only rediscover a request's rows by re-deriving keys
     * from the CURRENT retry's own item list, which silently under-
     * reconstructs a shrunk/expanded retry instead of detecting it as a
     * payload conflict. Direct lookup fixes that structurally, not just
     * for the common case.
     *
     * @param list<array{orderItemId:mixed,closeQty:mixed}> $items raw, unvalidated
     * @return array{orderId:string,closedItems:list<array{orderItemId:string,closedQty:float,remainingAfter:float}>,closedQtyTotal:float,remainingQtyTotal:float,resolutionState:string,closedAt:?string,closedByUserName:?string,reason:?string}
     */
    public static function closeRemaining(string $orderId, string $reason, mixed $items, string $idempotencyKey): array
    {
        // Vehicle Planning Phase 7C precedent (DriverPortalService::
        // deliverOrder()/assertAndNormalizeItemsPayload()) — pure-payload
        // shape validation happens BEFORE the transaction ever opens: a
        // malformed items array is a client error, never a transient DB
        // condition, so it must never acquire the order lock.
        $normalizedItems = self::assertAndNormalizeCloseItems($items);

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw HttpException::validation(['reason' => ['A reason is required to close remaining quantity.']]);
        }

        $tenantId = Auth::tenantId();
        $userId = Auth::id();

        // One fingerprint for the WHOLE logical request — every row this
        // request inserts carries this exact same value, alongside the
        // exact same literal idempotencyKey. Canonical payload:
        // {orderId, reason, items:[{orderItemId,closeQty} sorted]} — items
        // are already orderItemId-sorted by assertAndNormalizeCloseItems().
        $fingerprint = self::buildCloseFingerprint($orderId, $trimmedReason, $normalizedItems);

        return Database::transaction(function () use (
            $orderId, $trimmedReason, $normalizedItems, $tenantId, $userId, $fingerprint, $idempotencyKey
        ): array {
            // Order row locked FIRST — the same shared lock every other
            // mutation touching this order's remaining-quantity-relevant
            // state already uses.
            $order = Database::lockRow('orders', $orderId, $tenantId);
            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }

            // Idempotency lookup — DIRECT, by the literal (tenant_id,
            // idempotency_key) pair, never by a derived per-item key set.
            // Every row sharing this exact key belongs to the SAME logical
            // request, full stop — sorted by order_item_id for a
            // deterministic reconstruction order (never insertion order).
            // Checked BEFORE any other validation, matching
            // VehiclePlanService::releaseForReplan()'s own established
            // placement (a genuine retry must succeed even if, say, the
            // order's status has since moved on for an unrelated reason).
            $existingRows = Database::select(
                'SELECT order_item_id, request_fingerprint FROM partial_delivery_closures
                  WHERE tenant_id = :t AND idempotency_key = :k
                  ORDER BY order_item_id ASC',
                ['t' => $tenantId, 'k' => $idempotencyKey]
            );

            if ($existingRows !== []) {
                // CORRUPT MIXED FINGERPRINT DEFENSE — every row sharing one
                // (tenant_id, idempotency_key) was, by construction, always
                // written by the SAME closeRemaining() call with the SAME
                // $fingerprint value (this method never writes two
                // different fingerprints under one key). Rows disagreeing
                // with EACH OTHER should therefore be structurally
                // impossible; if it is ever observed, this is corrupted
                // historical data, not a normal conflict — fail hard rather
                // than guess which row represents the "real" request.
                $distinctFingerprints = array_unique(array_column($existingRows, 'request_fingerprint'));
                if (count($distinctFingerprints) > 1) {
                    throw HttpException::conflict(
                        'This idempotency key is associated with inconsistent historical closure records and cannot be safely replayed.'
                    );
                }

                // Same key, single stored fingerprint — compare against
                // THIS request's own freshly computed fingerprint. Any
                // difference (a changed reason, a changed closeQty, an
                // added or removed item — every one of these changes the
                // canonical payload and therefore the fingerprint) means
                // this key was already used for a genuinely different
                // request. Detected here directly, without needing to
                // reconcile item sets one by one — the fingerprint already
                // encodes the WHOLE payload.
                if (!hash_equals($distinctFingerprints[array_key_first($distinctFingerprints)], $fingerprint)) {
                    throw HttpException::conflict('This idempotency key was already used for a different request.');
                }

                // Exact replay — re-read fresh rather than trust in-memory
                // state, matching presentReleaseOutcome()'s own established
                // philosophy. No new row, no new audit.
                return self::presentCloseOutcome($orderId, $tenantId, $idempotencyKey);
            }

            // P26, finding L-02: a DISPATCHED order whose delivery was attempted (first-trip Cancel Delivery) may be
            // closed too; it is moved to OUT_FOR_DELIVERY below, once the trip precondition has passed.
            $advanceFromDispatched = OrderService::isDispatchedWithAttempt($order);

            if ($order['status'] !== 'OUT_FOR_DELIVERY' && !$advanceFromDispatched) {
                throw HttpException::conflict(
                    'Only an order that is OUT_FOR_DELIVERY, or DISPATCHED with a recorded delivery attempt, can have '
                    . 'remaining quantity closed. This order is '
                    . strtolower(str_replace('_', ' ', (string) $order['status'])) . '.'
                );
            }

            // Vehicle Planning Phase 7E4 audit section 13-17/45 — the
            // active-plan precondition. Reuses the exact same active-
            // membership query shape forOrder()'s own activeVehiclePlanId/
            // Number/Status fields already established (Phase 7E3G) —
            // allowed when no active membership exists (released, not yet
            // re-added) OR the active membership's own plan is COMPLETED
            // (the normal post-trip state, since complete() never clears
            // active_order_id); blocked while the active plan is DRAFT/
            // PLANNED/DISPATCHED, since that plan's own snapshot/load is
            // already committed/frozen or currently operational and must
            // never be silently invalidated by a closure shrinking global
            // remaining underneath it.
            $activeMembership = Database::selectOne(
                'SELECT vp.id AS vehicle_plan_id, vp.plan_number, vp.status
                   FROM vehicle_plan_orders vpo
                   JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
                  WHERE vpo.tenant_id = :t AND vpo.order_id = :o AND vpo.active_order_id = vpo.order_id',
                ['t' => $tenantId, 'o' => $orderId]
            );
            if ($activeMembership !== null && $activeMembership['status'] !== 'COMPLETED') {
                throw HttpException::conflict(
                    'Remaining quantity cannot be closed while the order is active on vehicle plan '
                    . $activeMembership['plan_number'] . ' (' . $activeMembership['status'] . ').'
                );
            }

            // Rolled back with everything else if the item validation below refuses the closure.
            if ($advanceFromDispatched) {
                OrderService::advanceAttemptedDispatch($orderId,
                    'Office closing remaining quantity: the trip delivered nothing of this order (Delivery Reconciliation)');
            }

            // Item ownership — every requested orderItemId must belong to
            // THIS order (DeliveryItemProgressService::forOrderItems()'s
            // own tenant safety model only proves tenant ownership, not
            // order ownership, since it has no order_id filter of its
            // own — a different order's item in the SAME tenant would
            // otherwise silently pass through).
            $orderItemIds = array_column($normalizedItems, 'orderItemId');
            $itemPlaceholders = implode(',', array_fill(0, count($orderItemIds), '?'));
            $ownedRows = Database::select(
                "SELECT id FROM order_items WHERE order_id = ? AND id IN ($itemPlaceholders)",
                array_merge([$orderId], $orderItemIds)
            );
            $ownedIds = array_flip(array_column($ownedRows, 'id'));
            foreach ($normalizedItems as $item) {
                if (!isset($ownedIds[$item['orderItemId']])) {
                    throw HttpException::validation(['items' => ['Order item ' . $item['orderItemId'] . ' does not belong to this order.']]);
                }
            }

            // Fresh, closure-aware progress — read/reused only, never
            // duplicated or recomputed independently.
            $progress = DeliveryItemProgressService::forOrderItems($orderItemIds, $tenantId);

            // VALIDATE every requested item BEFORE any insert.
            $inserts = [];
            foreach ($normalizedItems as $item) {
                $itemProgress = $progress[$item['orderItemId']] ?? null;
                if ($itemProgress === null) {
                    // Defensive only — the ownership check above already
                    // guarantees tenant+order ownership; forOrderItems()'s
                    // own tenant gate can never disagree with it.
                    throw HttpException::validation(['items' => ['Order item ' . $item['orderItemId'] . ' could not be resolved.']]);
                }
                if ($itemProgress['dataInconsistent']) {
                    throw HttpException::validation(
                        ['items' => ['Order item ' . $item['orderItemId'] . '\'s delivered/closed history is inconsistent and cannot be safely closed further.']],
                        'Delivery quantity history is inconsistent for this order.'
                    );
                }

                $remainingBefore = $itemProgress['remainingQty'];
                if (Money::compare($item['closeQty'], $remainingBefore) > 0) {
                    throw HttpException::businessRule('items',
                        'Order item ' . $item['orderItemId'] . ': requested close ' . $item['closeQty']
                        . ' exceeds remaining ' . $remainingBefore . '.');
                }

                $remainingAfter = Money::sub($remainingBefore, $item['closeQty']);

                $inserts[] = [
                    'id' => Uuid::v4(),
                    'tenant_id' => $tenantId,
                    'order_id' => $orderId,
                    'order_item_id' => $item['orderItemId'],
                    'qty' => $item['closeQty'],
                    'reason' => $trimmedReason,
                    // Vehicle Planning Phase 7E4 audit section 26 — populated
                    // only when a current COMPLETED active membership
                    // exists (an unambiguous, authoritative source); NULL
                    // otherwise (no active membership at all) rather than
                    // guessing at a historical plan. source_delivery_event_id/
                    // source_delivery_event_item_id are never fabricated —
                    // this closure is not tied to one exact delivery
                    // attempt, so both stay NULL.
                    'source_vehicle_plan_id' => $activeMembership['vehicle_plan_id'] ?? null,
                    'source_delivery_event_id' => null,
                    'source_delivery_event_item_id' => null,
                    'actor_user_id' => $userId,
                    'remaining_before' => $remainingBefore,
                    'remaining_after' => $remainingAfter,
                    // Vehicle Planning Phase 7E4 — the LITERAL client
                    // idempotencyKey, unchanged, identical across every row
                    // this request inserts. Safe under the composite
                    // UNIQUE(tenant_id, idempotency_key, order_item_id) key
                    // (2026_09_17 migration) precisely because each row's
                    // own order_item_id differs — the DB's own unique index
                    // is still the real race backstop under concurrency
                    // (two transactions racing to insert the SAME
                    // (tenant, key, item) triple), not merely an
                    // application-level check-then-insert.
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                ];
            }

            // Only now, after every requested item has validated, write.
            // Append-only — never an UPDATE/DELETE against an existing
            // closure row; reversal columns are never touched here (no
            // reversal endpoint exists in this phase).
            foreach ($inserts as $insert) {
                Database::insert('partial_delivery_closures', $insert);
            }

            Audit::record(
                'delivery_remaining_closed', 'order', $orderId,
                'Remaining quantity closed on order ' . $order['order_number'],
                [
                    'items' => array_map(static fn (array $i): array => [
                        'orderItemId' => $i['order_item_id'],
                        'closeQty' => Money::toFloat($i['qty']),
                        'remainingBefore' => Money::toFloat($i['remaining_before']),
                        'remainingAfter' => Money::toFloat($i['remaining_after']),
                    ], $inserts),
                    'reason' => $trimmedReason,
                    'closedByUserId' => $userId,
                ]
            );

            return self::presentCloseOutcome($orderId, $tenantId, $idempotencyKey);
        });
    }

    /**
     * Same canonicalization DriverPortalService::buildFingerprint()/
     * VehiclePlanService::buildReleaseFingerprint() already establish —
     * ksort() (top-level and per-item) then json_encode() then sha256,
     * never re-derived differently here. Items are already orderItemId-
     * sorted by assertAndNormalizeCloseItems() before this is called, so
     * array submission order can never affect the fingerprint.
     *
     * @param list<array{orderItemId:string,closeQty:string}> $normalizedItems
     */
    private static function buildCloseFingerprint(string $orderId, string $reason, array $normalizedItems): string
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
     * Vehicle Planning Phase 7C precedent (DriverPortalService::
     * assertAndNormalizeItemsPayload()) — pure-payload validation, no DB
     * access, checked before the transaction ever opens. Deliberately does
     * NOT check "belongs to this order" or "within remaining quantity" —
     * both require a DB read against the specific order, which must happen
     * inside the transaction, under the order-row lock, against freshly
     * read state (closeRemaining() itself).
     *
     * @return list<array{orderItemId:string,closeQty:string}>
     */
    private static function assertAndNormalizeCloseItems(mixed $items): array
    {
        if (!is_array($items) || $items === []) {
            throw HttpException::validation(['items' => ['At least one item is required to close remaining quantity.']]);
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

            $closeQtyRaw = $item['closeQty'] ?? null;
            if (!is_numeric($closeQtyRaw)) {
                throw HttpException::validation(['items' => ['closeQty must be a number for item ' . $orderItemId . '.']]);
            }

            $closeQty = Money::weight((string) $closeQtyRaw);
            if (Money::compare($closeQty, '0') <= 0) {
                throw HttpException::validation(['items' => ['closeQty must be greater than zero for item ' . $orderItemId . '.']]);
            }

            $normalized[] = ['orderItemId' => $orderItemId, 'closeQty' => $closeQty];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['orderItemId'] <=> $b['orderItemId']);

        return $normalized;
    }

    /**
     * The close-action response shape — re-read fresh (within the same
     * still-open transaction on the success path; against already-committed
     * state on the idempotent-replay path) rather than assembled from
     * in-memory state, so it can never drift from what a subsequent GET
     * reconciliation would show. Vehicle Planning Phase 7E4 (composite
     * unique key model) — $idempotencyKey is the literal client-supplied
     * value; a single DIRECT lookup (tenant_id, idempotency_key) finds
     * every row belonging to THIS logical request, with no need to already
     * know its item list — never "the latest N closures" (which could
     * include an unrelated concurrent closure on the same order).
     */
    private static function presentCloseOutcome(string $orderId, string $tenantId, string $idempotencyKey): array
    {
        $rows = Database::select(
            'SELECT pdc.order_item_id, pdc.qty, pdc.remaining_after, pdc.reason, pdc.created_at, u.name AS closed_by_name
               FROM partial_delivery_closures pdc
               LEFT JOIN users u ON u.id = pdc.actor_user_id
              WHERE pdc.tenant_id = :t AND pdc.idempotency_key = :k
              ORDER BY pdc.order_item_id ASC',
            ['t' => $tenantId, 'k' => $idempotencyKey]
        );

        $closedItems = array_map(static fn (array $row): array => [
            'orderItemId' => $row['order_item_id'],
            'closedQty' => Money::toFloat((string) $row['qty']),
            'remainingAfter' => Money::toFloat((string) $row['remaining_after']),
        ], $rows);

        // Reuses forOrder() verbatim for the aggregate figures — never a
        // second, independently-computed closedQtyTotal/remainingQtyTotal/
        // resolutionState that could drift from what GET reconciliation
        // itself would show immediately afterward.
        $reconciliation = self::forOrder($orderId);

        return [
            'orderId' => $orderId,
            'closedItems' => $closedItems,
            'closedQtyTotal' => $reconciliation['closedQtyTotal'],
            'remainingQtyTotal' => $reconciliation['remainingQtyTotal'],
            'resolutionState' => $reconciliation['resolutionState'],
            'closedAt' => $rows[0]['created_at'] ?? null,
            'closedByUserName' => $rows[0]['closed_by_name'] ?? null,
            'reason' => $rows[0]['reason'] ?? null,
        ];
    }

    /**
     * Phase 7E design section 10, implemented exactly as specified.
     * Legacy DELIVERED orders with no attempt rows are folded in by the
     * caller before this is invoked (deliveredTotal/remainingTotal already
     * reflect the legacy override), so this method itself needs no legacy
     * special case beyond the explicit $hasAnyAttemptRows/$orderStatus
     * guard for the "untouched, never dispatched" OPEN case.
     */
    private static function resolutionState(
        string $orderedTotal, string $deliveredTotal, string $closedTotal, string $remainingTotal,
        bool $hasAnyAttemptRows, string $orderStatus
    ): string {
        $remainingIsZero = Money::compare($remainingTotal, '0') <= 0;
        $closedIsPositive = Money::compare($closedTotal, '0') > 0;
        $deliveredIsPositive = Money::compare($deliveredTotal, '0') > 0;

        if ($remainingIsZero && Money::compare($orderedTotal, '0') > 0) {
            return $closedIsPositive ? self::CLOSED_WITH_SHORTFALL : self::FULLY_DELIVERED;
        }

        if ($deliveredIsPositive || $closedIsPositive) {
            return self::PARTIAL;
        }

        // Nothing delivered, nothing closed. An order simply out for
        // delivery with zero attempts yet is still OPEN — deliveryProgress
        // (PENDING) already carries the "goods are out" nuance separately;
        // resolutionState answers only the quantity question.
        return self::OPEN;
    }

    /**
     * P28a — true when $qty has no more significant decimals than the unit allows (trailing zeros ignored). A narrow
     * duplicate of TripStockReconciliationService::fitsDecimals(), kept local so this file depends on no new class
     * (the codebase's own small-duplication convention between services).
     */
    private static function fitsUnitDecimals(string $qty, int $decimals): bool
    {
        $qty = trim($qty);
        if (!str_contains($qty, '.')) {
            return true;
        }

        return strlen(rtrim(substr($qty, strpos($qty, '.') + 1), '0')) <= $decimals;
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

    /** Same text as DeliveryReturnService::pausedMessage(true). */
    private static function p28bReceiptsPausedMessage(): ?string
    {
        $c = self::p28bWritesControl(false);
        if ($c['writes_mode'] === 'ACTIVE') {
            return null;
        }

        return 'Receiving goods is paused while trip stock reconciliation is checked. Nothing was recorded; everything already '
            . 'recorded stays as it is. Try again once the office has resumed it.' . (($c['note'] ?? '') !== '' ? ' (' . $c['note'] . ')' : '');
    }
}
