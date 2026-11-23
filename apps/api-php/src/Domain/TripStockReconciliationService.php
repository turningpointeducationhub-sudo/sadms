<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Money;

/**
 * P28a — read-only, vehicle/trip-wise view of goods taken out, delivered and come back.
 *
 * Answers, for ONE vehicle plan (trip), per order line and per product+unit: planned for this trip, delivered on this
 * trip, not accepted at this trip's attempts, of that how much was restocked / written off / is still pending return,
 * and how much of the planned load no attempt line accounts for ("not attempted").
 *
 * Strictly read-only: no write, no lock, no audit row. Every figure is derived from existing facts —
 * vehicle_plan_order_items (planned snapshot), delivery_events/delivery_event_items (this trip's attempts) and
 * delivery_rejection_returns (physical-return facts), using the SAME authoritative pending-return formula as
 * DeliveryReconciliationService::forOrder() / DeliveryReturnService (fact-based, legacy return_status fallback for an
 * attempt line with no fact rows). Deliberately its own service so forOrder()'s output stays exactly as it is.
 *
 * Honesty rules (P28 design §9, owner decision D4):
 *  - Loading is NOT recorded in this version: every quantity is labelled "planned", never "loaded/confirmed".
 *  - "Not attempted" is a calculation (planned − delivered − not accepted on this trip), not a return record. Nothing
 *    can be received against it in P28a; no expected-return row is created or invented.
 *  - A cancelled order's quantity was credited back to stock by the cancellation itself (restoreStock), without a
 *    physical receipt; it is shown as such and never as outstanding or received.
 *  - Quantities that break the whole-unit rule (e.g. a 0.5 BAG return recorded before P28a) are shown exactly as
 *    recorded and listed in unitRuleExceptions — never rounded or modified.
 *
 * Every query is tenant-scoped; a plan of another tenant is the same 404 as a missing one.
 */
final class TripStockReconciliationService
{
    public const LINE_DELIVERED = 'DELIVERED';
    public const LINE_ACCOUNTED = 'ACCOUNTED';
    public const LINE_AWAITING_RETURN = 'AWAITING_RETURN';
    public const LINE_NOT_ATTEMPTED = 'NOT_ATTEMPTED';
    public const LINE_ON_VEHICLE = 'ON_VEHICLE';
    public const LINE_CANCELLED = 'ORDER_CANCELLED';
    public const LINE_INCONSISTENT = 'INCONSISTENT';
    public const LINE_MISSING = 'MISSING';                       // P28c: declared shortage, under investigation
    public const LINE_DAMAGED_UNDECIDED = 'DAMAGED_UNDECIDED';   // P28c: damaged goods held, awaiting a decision

    /** @return array<string,mixed> */
    public static function forPlan(string $planId): array
    {
        $tenantId = Auth::tenantId();

        $plan = Database::selectOne(
            'SELECT vp.id, vp.plan_number, vp.plan_date, vp.status, vp.vehicle_registration_number, vp.vehicle_type,
                    vp.driver_name, vp.driver_phone, vp.dispatched_at, vp.completed_at, vp.completion_notes,
                    vp.dispatch_location_name, vp.godown_id, vp.trip_returns_recorded_at, g.name AS godown_name, g.code AS godown_code, cu.name AS completed_by_name,
                    vp.stock_reconciled_at, su.name AS stock_reconciled_by_name
               FROM vehicle_plans vp
               LEFT JOIN godowns g ON g.id = vp.godown_id AND g.tenant_id = vp.tenant_id
               LEFT JOIN users cu ON cu.id = vp.completed_by_user_id
               LEFT JOIN users su ON su.id = vp.stock_reconciled_by_user_id
              WHERE vp.id = :p AND vp.tenant_id = :t AND vp.deleted_at IS NULL',
            ['p' => $planId, 't' => $tenantId]
        );
        if ($plan === null) {
            throw HttpException::notFound('Vehicle plan');
        }
        $planStatus = (string) $plan['status'];
        $dispatchedOrLater = in_array($planStatus, ['DISPATCHED', 'COMPLETED'], true);

        // Active memberships (removed_at IS NULL) — released-for-replan rows included: they were on this trip.
        $members = Database::select(
            'SELECT vpo.id, vpo.order_id, vpo.retailer_name, vpo.retailer_code, vpo.released_for_replan_at,
                    vpo.sequence_no, s.sequence_no AS stop_sequence, o.order_number, o.status AS order_status
               FROM vehicle_plan_orders vpo
               JOIN orders o ON o.id = vpo.order_id AND o.tenant_id = vpo.tenant_id
               LEFT JOIN vehicle_plan_stops s ON s.id = vpo.vehicle_plan_stop_id
              WHERE vpo.vehicle_plan_id = :p AND vpo.tenant_id = :t AND vpo.removed_at IS NULL
              ORDER BY COALESCE(s.sequence_no, vpo.sequence_no) ASC, o.order_number ASC',
            ['p' => $planId, 't' => $tenantId]
        );

        $orderIds = array_values(array_unique(array_column($members, 'order_id')));
        $membershipIds = array_column($members, 'id');

        $orderItemsByOrder = [];
        $orderItemsById = [];
        if ($orderIds !== []) {
            $ph = implode(',', array_fill(0, count($orderIds), '?'));
            foreach (Database::select(
                "SELECT oi.id, oi.order_id, oi.product_id, oi.product_name, oi.sku, oi.unit_code, oi.quantity, oi.weight_kg,
                        oi.bag_size_kg, oi.bag_size_pieces,
                        (SELECT MIN(u.decimal_places) FROM units u WHERE u.tenant_id = ? AND u.code = oi.unit_code AND u.deleted_at IS NULL) AS decimal_places
                   FROM order_items oi
                  WHERE oi.order_id IN ($ph)
                  ORDER BY oi.product_name ASC, oi.id ASC",
                array_merge([$tenantId], $orderIds)
            ) as $oi) {
                $orderItemsByOrder[$oi['order_id']][] = $oi;
                $orderItemsById[$oi['id']] = $oi;
            }
        }

        // Planned snapshot per membership (membership-level rule: zero rows -> legacy fallback to the order quantity,
        // exactly DriverPortalService::tripPlannedForMembership()'s convention).
        $snapshotByMembership = [];
        if ($membershipIds !== []) {
            $ph = implode(',', array_fill(0, count($membershipIds), '?'));
            foreach (Database::select(
                "SELECT vehicle_plan_order_id, order_item_id, planned_qty, planned_weight_kg
                   FROM vehicle_plan_order_items
                  WHERE tenant_id = ? AND vehicle_plan_id = ? AND vehicle_plan_order_id IN ($ph)",
                array_merge([$tenantId, $planId], $membershipIds)
            ) as $row) {
                $snapshotByMembership[$row['vehicle_plan_order_id']][$row['order_item_id']] = $row;
            }
        }

        // This trip's attempts (never another trip's) and their lines.
        $events = Database::select(
            'SELECT de.id, de.order_id, de.event_type, de.delivery_outcome, de.delivery_outcome_reason, de.failure_reason,
                    de.notes, de.recipient_name, de.created_at, d.name AS driver_name, d.code AS driver_code
               FROM delivery_events de
               LEFT JOIN drivers d ON d.id = de.recorded_by_driver_id
              WHERE de.tenant_id = :t AND de.vehicle_plan_id = :p AND de.order_id IS NOT NULL
              ORDER BY de.created_at ASC, de.order_event_seq ASC, de.id ASC',
            ['t' => $tenantId, 'p' => $planId]
        );
        $eventItems = [];
        if ($events !== []) {
            $ph = implode(',', array_fill(0, count($events), '?'));
            $eventItems = Database::select(
                "SELECT id, delivery_event_id, order_item_id, delivered_qty, rejected_qty, rejection_reason, return_status
                   FROM delivery_event_items
                  WHERE tenant_id = ? AND delivery_event_id IN ($ph)",
                array_merge([$tenantId], array_column($events, 'id'))
            );
        }
        $eventItemsByEvent = [];
        foreach ($eventItems as $ei) {
            $eventItemsByEvent[$ei['delivery_event_id']][] = $ei;
        }

        // P28b — this trip's expected returns (never-attempted goods recorded at Complete Plan).
        $expectations = Database::select(
            'SELECT id, vehicle_plan_order_id, order_id, order_item_id, expected_qty, planned_qty, quantity_basis, created_at
               FROM trip_return_expectations WHERE tenant_id = :t AND vehicle_plan_id = :p',
            ['t' => $tenantId, 'p' => $planId]
        );
        $expectationByMemberItem = [];
        foreach ($expectations as $tre) {
            $expectationByMemberItem[$tre['vehicle_plan_order_id'] . '|' . $tre['order_item_id']] = $tre;
        }

        // Physical-return records of this trip's sources — attempt lines and expectations (active and reversed;
        // history keeps both).
        $sourceIds = array_merge(array_column($eventItems, 'id'), array_column($expectations, 'id'));
        $facts = [];
        if ($sourceIds !== []) {
            $ph = implode(',', array_fill(0, count($sourceIds), '?'));
            $facts = Database::select(
                "SELECT drr.id, drr.source_id, drr.delivery_event_item_id, drr.trip_return_expectation_id, drr.order_id, drr.order_item_id,
                        drr.returned_qty, drr.disposition, drr.reason, drr.created_at, drr.reversed_at, drr.stock_movement_id,
                        drr.receipt_batch_id, drr.shortage_id, drr.reversal_reason, drr.correction_movement_id,
                        g.name AS receiving_godown_name, u.name AS received_by_name
                   FROM delivery_rejection_returns drr
                   LEFT JOIN users u ON u.id = drr.actor_user_id
                   LEFT JOIN godowns g ON g.id = drr.receiving_godown_id
                  WHERE drr.tenant_id = ? AND drr.source_id IN ($ph)
                  ORDER BY drr.created_at ASC, drr.id ASC",
                array_merge([$tenantId], $sourceIds)
            );
        }
        $factsByEventItem = [];
        foreach ($facts as $f) {
            $factsByEventItem[$f['source_id']][] = $f;
        }
        $resolution = static function (array $sourceFacts): array {
            $r = ['restocked' => '0', 'damaged' => '0', 'writtenOff' => '0'];
            foreach ($sourceFacts as $f) {
                if ($f['reversed_at'] !== null) {
                    continue;
                }
                $k = $f['disposition'] === 'RESTOCK' ? 'restocked' : ($f['disposition'] === 'DAMAGED_RECEIVED' ? 'damaged' : 'writtenOff');
                $r[$k] = Money::add($r[$k], (string) $f['returned_qty']);
            }

            return $r;
        };

        // P28c — shortages, withdrawals, approved losses, linked recoveries, damaged decisions of these sources.
        $p28c = self::p28cRecords($tenantId, $sourceIds, $facts);
        $p28c['signoffs'] = self::rows($tenantId, 'SELECT s.id, s.action, s.note, s.created_at AS createdAt, u.name AS actorName FROM trip_reconciliation_signoffs s
                LEFT JOIN users u ON u.id = s.actor_user_id WHERE s.tenant_id = :t AND s.vehicle_plan_id = :p ORDER BY s.created_at, s.id', ['p' => $planId]);
        $extra = static function (string $sourceId, string $pending) use ($p28c, $factsByEventItem): array {
            $open = '0';
            foreach ($p28c['shortagesBySource'][$sourceId] ?? [] as $sh) {
                $open = Money::add($open, $sh['openQty']);
            }
            $missing = Money::compare($open, $pending) < 0 ? $open : $pending;
            $x = ['m' => $missing, 'gu' => '0', 'gd' => '0', 'gs' => '0', 'rs' => '0', 'rd' => '0', 'rdu' => '0', 'rdd' => '0', 'rds' => '0', 'u' => '0', 'w' => '0'];
            foreach ($factsByEventItem[$sourceId] ?? [] as $f) {
                if ($f['reversed_at'] !== null) {
                    continue;
                }
                if ($f['disposition'] === 'DAMAGED_RECEIVED') {
                    $d = $p28c['decided'][$f['id']] ?? ['DISPOSED' => '0', 'RESTOCKED_AFTER_INSPECTION' => '0'];
                    $x['gd'] = Money::add($x['gd'], $d['DISPOSED']);
                    $x['gs'] = Money::add($x['gs'], $d['RESTOCKED_AFTER_INSPECTION']);
                    $x['gu'] = Money::add($x['gu'], Money::sub(Money::sub((string) $f['returned_qty'], $d['DISPOSED']), $d['RESTOCKED_AFTER_INSPECTION']));
                } elseif ($f['disposition'] === 'WRITTEN_OFF') {
                    $rec = $p28c['recoveredByLoss'][$f['id']] ?? ['s' => '0', 'd' => '0'];
                    $x['rs'] = Money::add($x['rs'], $rec['s']);
                    $x['rd'] = Money::add($x['rd'], $rec['d']);
                    $x['u'] = Money::add($x['u'], Money::sub(Money::sub((string) $f['returned_qty'], $rec['s']), $rec['d']));
                    foreach ($p28c['recoveriesByLoss'][$f['id']] ?? [] as $r) {
                        $d = $p28c['decided'][$r['id']] ?? ['DISPOSED' => '0', 'RESTOCKED_AFTER_INSPECTION' => '0'];
                        $x['rdd'] = Money::add($x['rdd'], $d['DISPOSED']);
                        $x['rds'] = Money::add($x['rds'], $d['RESTOCKED_AFTER_INSPECTION']);
                        $x['rdu'] = Money::add($x['rdu'], Money::sub(Money::sub((string) $r['damaged_qty'], $d['DISPOSED']), $d['RESTOCKED_AFTER_INSPECTION']));
                    }
                }
            }

            return $x;
        };

        // Per attempt line: restocked / written off / legacy-resolved / pending (authoritative formula).
        $perEventItem = [];
        foreach ($eventItems as $ei) {
            $rejected = (string) $ei['rejected_qty'];
            $hasFacts = isset($factsByEventItem[$ei['id']]);
            ['restocked' => $restocked, 'damaged' => $damaged, 'writtenOff' => $writtenOff] = $resolution($factsByEventItem[$ei['id']] ?? []);
            $legacyResolved = '0';
            if ($hasFacts) {
                $pending = Money::sub(Money::sub(Money::sub($rejected, $restocked), $damaged), $writtenOff);
                if (Money::compare($pending, '0') < 0) {
                    $pending = '0';
                }
            } elseif (Money::compare($rejected, '0') > 0 && $ei['return_status'] !== 'PENDING_RETURN') {
                // Resolved before return facts existed (pre-7F1): resolved, disposition not recorded per quantity.
                $pending = '0';
                $legacyResolved = $rejected;
            } else {
                $pending = $ei['return_status'] === 'PENDING_RETURN' ? $rejected : '0';
            }
            $perEventItem[$ei['id']] = compact('restocked', 'damaged', 'writtenOff', 'legacyResolved', 'pending');
        }

        $eventsByOrder = [];
        foreach ($events as $e) {
            $eventsByOrder[$e['order_id']][] = $e;
        }

        // Older whole-order delivery route (the order was marked DELIVERED, no per-line delivery record exists for it on
        // any trip): shown as fully delivered on the trip that carries its DELIVERED event — or on its only dispatched
        // trip when no DELIVERED event exists — exactly the display rule DeliveryReconciliationService::forOrder()
        // applies on the order card. Display only: nothing is written and no stock or return figure changes.
        $legacyWholeOrder = [];
        $deliveredOrderIds = array_values(array_unique(array_map(static fn (array $m): string => (string) $m['order_id'],
            array_filter($members, static fn (array $m): bool => $m['order_status'] === 'DELIVERED'))));
        if ($deliveredOrderIds !== []) {
            $ph = implode(',', array_fill(0, count($deliveredOrderIds), '?'));
            $withLines = array_flip(array_column(Database::select(
                "SELECT DISTINCT de.order_id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
                  WHERE de.tenant_id = ? AND de.order_id IN ($ph)", array_merge([$tenantId], $deliveredOrderIds)), 'order_id'));
            $other = [];
            foreach (Database::select(
                "SELECT x.order_id, COUNT(DISTINCT x.vehicle_plan_id) AS trips,
                        (SELECT COUNT(*) FROM delivery_events de WHERE de.tenant_id = ? AND de.order_id = x.order_id AND de.event_type = 'DELIVERED') AS delivered_events
                   FROM vehicle_plan_orders x JOIN vehicle_plans y ON y.id = x.vehicle_plan_id
                  WHERE x.tenant_id = ? AND x.removed_at IS NULL AND y.dispatched_at IS NOT NULL AND x.order_id IN ($ph) GROUP BY x.order_id",
                array_merge([$tenantId, $tenantId], $deliveredOrderIds)) as $r) {
                $other[$r['order_id']] = $r;
            }
            foreach ($deliveredOrderIds as $oid) {
                if (isset($withLines[$oid])) {
                    continue;
                }
                $hereDelivered = array_filter($eventsByOrder[$oid] ?? [], static fn (array $e): bool => $e['event_type'] === 'DELIVERED') !== [];
                $legacyWholeOrder[$oid] = $hereDelivered
                    || ((int) ($other[$oid]['delivered_events'] ?? 0) === 0 && (int) ($other[$oid]['trips'] ?? 0) === 1);
            }
        }

        $unitRuleExceptions = [];
        $orders = [];
        $productTotals = [];
        $counts = ['lines' => 0, 'linesOutstanding' => 0, 'awaitingReturnLines' => 0, 'notAttemptedLines' => 0, 'inconsistentLines' => 0];
        $blockers = [];

        foreach ($members as $m) {
            $orderId = $m['order_id'];
            $cancelled = $m['order_status'] === 'CANCELLED';
            $snapshot = $snapshotByMembership[$m['id']] ?? [];
            $snapshotBacked = $snapshot !== [];

            // Sum this trip's attempt lines per order item.
            $tripByItem = [];
            foreach ($eventsByOrder[$orderId] ?? [] as $e) {
                foreach ($eventItemsByEvent[$e['id']] ?? [] as $ei) {
                    $t = $tripByItem[$ei['order_item_id']] ?? self::emptyLine();
                    $x = $perEventItem[$ei['id']];
                    $label = 'Not accepted — ' . self::attemptLabel($e);
                    if (Money::compare($x['pending'], '0') > 0) {
                        $t['src'][] = ['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $ei['id'], 'pendingQty' => Money::toFloat($x['pending']),
                            'label' => $label, 'occurredAt' => $e['created_at']];
                    }
                    $t['d'] = Money::add($t['d'], (string) $ei['delivered_qty']);
                    $t['a'] = Money::add($t['a'], (string) $ei['rejected_qty']);
                    $t['r'] = Money::add($t['r'], $x['restocked']);
                    $t['g'] = Money::add($t['g'], $x['damaged']);
                    $t['w'] = Money::add($t['w'], $x['writtenOff']);
                    $t['lg'] = Money::add($t['lg'], $x['legacyResolved']);
                    $t['p'] = Money::add($t['p'], $x['pending']);
                    $t = self::addSourceExtras($t, $extra($ei['id'], $x['pending']), 'ATTEMPT_LINE', $ei['id'], $label, $x['pending'], $p28c, $factsByEventItem);
                    $tripByItem[$ei['order_item_id']] = $t;
                }
            }

            $lines = [];
            foreach ($orderItemsByOrder[$orderId] ?? [] as $oi) {
                $itemId = $oi['id'];
                if ($snapshotBacked && !isset($snapshot[$itemId]) && !isset($tripByItem[$itemId])) {
                    continue; // not on this trip at all
                }
                $planned = $snapshotBacked ? (string) ($snapshot[$itemId]['planned_qty'] ?? '0') : (string) $oi['quantity'];
                $plannedWeight = $snapshotBacked
                    ? (string) ($snapshot[$itemId]['planned_weight_kg'] ?? '0')
                    : (string) $oi['weight_kg'];
                $t = $tripByItem[$itemId] ?? self::emptyLine();
                if (($legacyWholeOrder[$orderId] ?? false) === true) {
                    $t['d'] = $planned; // older whole-order delivery: display rule above (no per-line record exists)
                }
                $consumed = Money::add($t['d'], $t['a']);
                $rawNotAttempted = Money::sub($planned, $consumed);
                $inconsistent = Money::compare($rawNotAttempted, '0') < 0;
                $notAttempted = $inconsistent ? '0' : $rawNotAttempted;
                // P28b — never-attempted quantity recorded at Complete Plan: it is a real return source with its own
                // records. Without one (trip still out, or completed before P28b) "not attempted" stays a calculation.
                $tre = $expectationByMemberItem[$m['id'] . '|' . $itemId] ?? null;
                $expected = '0';
                if ($tre !== null) {
                    $expected = (string) $tre['expected_qty'];
                    $er = $resolution($factsByEventItem[$tre['id']] ?? []);
                    $ePending = Money::sub(Money::sub(Money::sub($expected, $er['restocked']), $er['damaged']), $er['writtenOff']);
                    $ePending = Money::compare($ePending, '0') < 0 ? '0' : $ePending;
                    $t['r'] = Money::add($t['r'], $er['restocked']);
                    $t['g'] = Money::add($t['g'], $er['damaged']);
                    $t['w'] = Money::add($t['w'], $er['writtenOff']);
                    $t['p'] = Money::add($t['p'], $ePending);
                    if (Money::compare($ePending, '0') > 0) {
                        $t['src'][] = ['sourceType' => 'EXPECTATION', 'sourceId' => $tre['id'], 'pendingQty' => Money::toFloat($ePending),
                            'label' => 'Never attempted — recorded at trip completion', 'occurredAt' => $tre['created_at']];
                    }
                    $t = self::addSourceExtras($t, $extra($tre['id'], $ePending), 'EXPECTATION', $tre['id'], 'Never attempted — recorded at trip completion', $ePending, $p28c, $factsByEventItem);
                    $notAttempted = '0'; // now a record, counted under expected / pending, not as an unrecorded figure
                }
                $decimals = $oi['decimal_places'] === null ? 3 : max(0, min(3, (int) $oi['decimal_places']));

                if ($cancelled) {
                    $state = self::LINE_CANCELLED;
                } elseif ($inconsistent) {
                    $state = self::LINE_INCONSISTENT;
                } elseif (!$dispatchedOrLater) {
                    $state = self::LINE_ON_VEHICLE; // not yet dispatched: shown as planned only
                } elseif (Money::compare($notAttempted, '0') > 0) {
                    $state = $planStatus === 'COMPLETED' ? self::LINE_NOT_ATTEMPTED : self::LINE_ON_VEHICLE;
                } elseif (Money::compare(Money::sub($t['p'], $t['m']), '0') > 0) {
                    $state = self::LINE_AWAITING_RETURN;
                } elseif (Money::compare($t['m'], '0') > 0) {
                    $state = self::LINE_MISSING;
                } elseif (Money::compare(Money::add($t['gu'], $t['rdu']), '0') > 0) {
                    $state = self::LINE_DAMAGED_UNDECIDED;
                } elseif (Money::compare($t['a'], '0') > 0 || $tre !== null) {
                    $state = self::LINE_ACCOUNTED;
                } else {
                    $state = self::LINE_DELIVERED;
                }

                $outstanding = !$cancelled && $planStatus === 'COMPLETED'
                    && (Money::compare($t['p'], '0') > 0 || Money::compare($notAttempted, '0') > 0 || Money::compare(Money::add($t['gu'], $t['rdu']), '0') > 0);
                if (!$cancelled && $planStatus === 'COMPLETED') {
                    $what = $oi['product_name'] . ' on ' . $m['order_number'];
                    $u = ' ' . $oi['unit_code'];
                    if (Money::compare(Money::sub($t['p'], $t['m']), '0') > 0) { $blockers[] = $what . ': ' . Money::weight(Money::sub($t['p'], $t['m'])) . $u . ' awaiting return'; }
                    if (Money::compare($t['m'], '0') > 0) { $blockers[] = $what . ': ' . Money::weight($t['m']) . $u . ' missing'; }
                    if (Money::compare(Money::add($t['gu'], $t['rdu']), '0') > 0) { $blockers[] = $what . ': ' . Money::weight(Money::add($t['gu'], $t['rdu'])) . $u . ' damaged awaiting a decision'; }
                    if (Money::compare($notAttempted, '0') > 0) { $blockers[] = $what . ': ' . Money::weight($notAttempted) . $u . ' not attempted with no return record'; }
                    if ($inconsistent) { $blockers[] = $what . ': inconsistent quantities'; }
                }
                $counts['lines']++;
                $counts['linesOutstanding'] += $outstanding ? 1 : 0;
                $counts['awaitingReturnLines'] += !$cancelled && Money::compare($t['p'], '0') > 0 ? 1 : 0;
                $counts['notAttemptedLines'] += !$cancelled && $planStatus === 'COMPLETED' && Money::compare($notAttempted, '0') > 0 ? 1 : 0;
                $counts['inconsistentLines'] += $inconsistent ? 1 : 0;

                foreach (['planned' => $planned, 'delivered' => $t['d'], 'notAccepted' => $t['a']] as $label => $value) {
                    if (!self::fitsDecimals($value, $decimals)) {
                        $unitRuleExceptions[] = ['kind' => 'LINE', 'orderNumber' => $m['order_number'], 'productName' => $oi['product_name'],
                            'unit' => $oi['unit_code'], 'field' => $label, 'qty' => Money::toFloat($value)];
                    }
                }

                $line = [
                    'orderItemId' => $itemId,
                    'productId' => $oi['product_id'],
                    'productName' => $oi['product_name'],
                    'sku' => $oi['sku'],
                    'unit' => $oi['unit_code'],
                    'unitDecimals' => $decimals,
                    'bagSizeKg' => $oi['bag_size_kg'] === null ? null : Money::toFloat((string) $oi['bag_size_kg']),
                    'orderedQty' => Money::toFloat((string) $oi['quantity']),
                    'plannedQty' => Money::toFloat($planned),
                    'plannedSource' => $snapshotBacked ? 'TRIP_SNAPSHOT' : 'ORDER_QUANTITY_LEGACY',
                    'plannedWeightKg' => Money::toFloat($plannedWeight),
                    'deliveredQty' => Money::toFloat($t['d']),
                    'notAcceptedQty' => Money::toFloat($t['a']),
                    'restockedQty' => Money::toFloat($t['r']),
                    'damagedQty' => Money::toFloat($t['g']),
                    'expectedNotAttemptedQty' => $cancelled ? 0.0 : Money::toFloat($expected),
                    'notAttemptedRecorded' => $tre !== null,
                    'receivableSources' => $cancelled ? [] : $t['src'],
                    'writtenOffQty' => Money::toFloat($t['w']),
                    'legacyResolvedQty' => Money::toFloat($t['lg']),
                    'pendingReturnQty' => $cancelled ? 0.0 : Money::toFloat($t['p']),
                    'notAttemptedQty' => $cancelled ? 0.0 : Money::toFloat($notAttempted),
                    'state' => $state,
                    'outstanding' => $outstanding,
                    // P28c
                    'awaitingReturnQty' => $cancelled ? 0.0 : Money::toFloat(Money::sub($t['p'], $t['m'])),
                    'missingQty' => $cancelled ? 0.0 : Money::toFloat($t['m']),
                    'damagedUndecidedQty' => Money::toFloat(Money::add($t['gu'], $t['rdu'])),
                    'damagedDisposedQty' => Money::toFloat(Money::add($t['gd'], $t['rdd'])),
                    'damagedRestockedQty' => Money::toFloat(Money::add($t['gs'], $t['rds'])),
                    'lostQty' => Money::toFloat($t['w']),
                    'recoveredSaleableQty' => Money::toFloat($t['rs']),
                    'recoveredDamagedQty' => Money::toFloat($t['rd']),
                    'netLostQty' => Money::toFloat($t['u']),
                    'shortageSources' => $cancelled || $planStatus !== 'COMPLETED' ? [] : $t['ss'],
                    'shortages' => $t['sh'],
                    'losses' => $t['ls'],
                    'damagedItems' => $t['dm'],
                ];
                $lines[] = $line;

                $key = $oi['product_id'] . '|' . $oi['unit_code'];
                $pt = $productTotals[$key] ?? [
                    'productId' => $oi['product_id'], 'productName' => $oi['product_name'], 'sku' => $oi['sku'], 'unit' => $oi['unit_code'],
                    'unitDecimals' => $decimals, 'plannedQty' => '0', 'plannedWeightKg' => '0', 'deliveredQty' => '0', 'notAcceptedQty' => '0',
                    'restockedQty' => '0', 'damagedQty' => '0', 'expectedNotAttemptedQty' => '0', 'writtenOffQty' => '0', 'legacyResolvedQty' => '0', 'pendingReturnQty' => '0', 'notAttemptedQty' => '0',
                    'cancelledOrderQty' => '0', 'orderCount' => 0, 'outstandingLines' => 0,
                    'awaitingReturnQty' => '0', 'missingQty' => '0', 'damagedUndecidedQty' => '0', 'damagedDisposedQty' => '0', 'damagedRestockedQty' => '0',
                    'lostQty' => '0', 'recoveredSaleableQty' => '0', 'recoveredDamagedQty' => '0', 'netLostQty' => '0',
                ];
                foreach (['damagedUndecidedQty' => Money::add($t['gu'], $t['rdu']), 'damagedDisposedQty' => Money::add($t['gd'], $t['rdd']),
                          'damagedRestockedQty' => Money::add($t['gs'], $t['rds']), 'lostQty' => $t['w'], 'recoveredSaleableQty' => $t['rs'],
                          'recoveredDamagedQty' => $t['rd'], 'netLostQty' => $t['u']] as $k => $v) {
                    $pt[$k] = Money::add($pt[$k], $v);
                }
                if (!$cancelled) {
                    $pt['awaitingReturnQty'] = Money::add($pt['awaitingReturnQty'], Money::sub($t['p'], $t['m']));
                    $pt['missingQty'] = Money::add($pt['missingQty'], $t['m']);
                }
                $pt['plannedQty'] = Money::add($pt['plannedQty'], $planned);
                $pt['plannedWeightKg'] = Money::add($pt['plannedWeightKg'], $plannedWeight);
                $pt['deliveredQty'] = Money::add($pt['deliveredQty'], $t['d']);
                $pt['notAcceptedQty'] = Money::add($pt['notAcceptedQty'], $t['a']);
                $pt['restockedQty'] = Money::add($pt['restockedQty'], $t['r']);
                $pt['damagedQty'] = Money::add($pt['damagedQty'], $t['g']);
                if (!$cancelled) {
                    $pt['expectedNotAttemptedQty'] = Money::add($pt['expectedNotAttemptedQty'], $expected);
                }
                $pt['writtenOffQty'] = Money::add($pt['writtenOffQty'], $t['w']);
                $pt['legacyResolvedQty'] = Money::add($pt['legacyResolvedQty'], $t['lg']);
                if ($cancelled) {
                    $pt['cancelledOrderQty'] = Money::add($pt['cancelledOrderQty'], Money::sub($planned, $t['d']));
                } else {
                    $pt['pendingReturnQty'] = Money::add($pt['pendingReturnQty'], $t['p']);
                    $pt['notAttemptedQty'] = Money::add($pt['notAttemptedQty'], $notAttempted);
                }
                $pt['orderCount']++;
                $pt['outstandingLines'] += $outstanding ? 1 : 0;
                $productTotals[$key] = $pt;
            }

            $attempts = [];
            foreach ($eventsByOrder[$orderId] ?? [] as $e) {
                $attempts[] = [
                    'eventId' => $e['id'],
                    'eventType' => $e['event_type'],
                    'outcome' => $e['delivery_outcome'],
                    'reason' => $e['delivery_outcome_reason'] ?? $e['failure_reason'],
                    'notes' => $e['notes'],
                    'recipientName' => $e['recipient_name'],
                    'occurredAt' => $e['created_at'],
                    'driverName' => $e['driver_name'],
                    'driverCode' => $e['driver_code'],
                    'lines' => array_map(static fn (array $ei): array => [
                        'deliveryEventItemId' => $ei['id'],
                        'orderItemId' => $ei['order_item_id'],
                        'productName' => $orderItemsById[$ei['order_item_id']]['product_name'] ?? null,
                        'unit' => $orderItemsById[$ei['order_item_id']]['unit_code'] ?? null,
                        'deliveredQty' => Money::toFloat((string) $ei['delivered_qty']),
                        'notAcceptedQty' => Money::toFloat((string) $ei['rejected_qty']),
                        'reason' => $ei['rejection_reason'],
                        'pendingReturnQty' => $cancelled ? 0.0 : Money::toFloat($perEventItem[$ei['id']]['pending']),
                    ], $eventItemsByEvent[$e['id']] ?? []),
                ];
            }

            $orders[] = [
                'orderId' => $orderId,
                'orderNumber' => $m['order_number'],
                'orderStatus' => $m['order_status'],
                'retailerName' => $m['retailer_name'],
                'retailerCode' => $m['retailer_code'],
                'stopSequence' => $m['stop_sequence'] !== null ? (int) $m['stop_sequence'] : (int) $m['sequence_no'],
                'releasedForReplanAt' => $m['released_for_replan_at'],
                'cancelledAfterDispatch' => $cancelled,
                'lines' => $lines,
                'attempts' => $attempts,
            ];
        }

        $returns = [];
        foreach ($facts as $f) {
            $oi = $orderItemsById[$f['order_item_id']] ?? null;
            $decimals = $oi === null || $oi['decimal_places'] === null ? 3 : max(0, min(3, (int) $oi['decimal_places']));
            $fits = self::fitsDecimals((string) $f['returned_qty'], $decimals);
            if (!$fits) {
                $unitRuleExceptions[] = ['kind' => 'RETURN', 'returnId' => $f['id'], 'orderNumber' => self::orderNumberFor($members, $f['order_id']),
                    'productName' => $oi['product_name'] ?? null, 'unit' => $oi['unit_code'] ?? null, 'field' => 'returnedQty',
                    'qty' => Money::toFloat((string) $f['returned_qty'])];
            }
            $returns[] = [
                'id' => $f['id'],
                'deliveryEventItemId' => $f['delivery_event_item_id'],
                'tripReturnExpectationId' => $f['trip_return_expectation_id'],
                'receiptBatchId' => $f['receipt_batch_id'],
                'receivingGodownName' => $f['receiving_godown_name'],
                'orderId' => $f['order_id'],
                'orderNumber' => self::orderNumberFor($members, $f['order_id']),
                'orderItemId' => $f['order_item_id'],
                'productName' => $oi['product_name'] ?? null,
                'unit' => $oi['unit_code'] ?? null,
                'returnedQty' => Money::toFloat((string) $f['returned_qty']),
                'disposition' => $f['disposition'],
                'reason' => $f['reason'],
                'receivedByUserName' => $f['received_by_name'],
                'createdAt' => $f['created_at'],
                'reversedAt' => $f['reversed_at'],
                'stockMovementId' => $f['stock_movement_id'],
                'shortageId' => $f['shortage_id'],
                // P28c: a write-off recorded before P28c (no shortage declaration) — kept as recorded, not correctable
                'historicalWriteOff' => $f['disposition'] === 'WRITTEN_OFF' && $f['shortage_id'] === null,
                'reversalReason' => $f['reversal_reason'],
                'sourceId' => $f['source_id'],
                // Recorded before the P28a whole-unit check (e.g. 0.5 BAG): shown exactly as recorded, never modified.
                'breaksWholeUnitRule' => !$fits,
            ];
        }

        $products = array_map(static function (array $pt): array {
            foreach (['plannedQty', 'plannedWeightKg', 'deliveredQty', 'notAcceptedQty', 'restockedQty', 'damagedQty', 'expectedNotAttemptedQty', 'writtenOffQty',
                         'legacyResolvedQty', 'pendingReturnQty', 'notAttemptedQty', 'cancelledOrderQty', 'awaitingReturnQty', 'missingQty', 'damagedUndecidedQty',
                         'damagedDisposedQty', 'damagedRestockedQty', 'lostQty', 'recoveredSaleableQty', 'recoveredDamagedQty', 'netLostQty'] as $k) {
                $pt[$k] = Money::toFloat($pt[$k]);
            }

            return $pt;
        }, array_values($productTotals));
        usort($products, static fn (array $a, array $b): int => [$a['productName'], $a['unit']] <=> [$b['productName'], $b['unit']]);

        $legacy = $planStatus === 'COMPLETED' && $plan['trip_returns_recorded_at'] === null;
        $signedOff = $plan['stock_reconciled_at'] !== null;
        if ($planStatus !== 'COMPLETED') {
            array_unshift($blockers, 'the trip is not completed');
        } elseif ($legacy) {
            $blockers = ['legacy trip — completed before trip reconciliation'];
        }
        if ($signedOff) {
            $blockers = ['already signed off'];
        }
        $control = DeliveryReturnService::control();
        $orderIdsAll = array_values(array_unique(array_column($members, 'order_id')));

        if ($signedOff) {
            $tripState = 'SIGNED_OFF';
        } elseif (!$dispatchedOrLater) {
            $tripState = 'NOT_DISPATCHED';
        } elseif ($planStatus === 'DISPATCHED') {
            $tripState = 'IN_TRANSIT';
        } elseif ($counts['inconsistentLines'] > 0) {
            $tripState = 'INCONSISTENT';
        } else {
            $tripState = $counts['linesOutstanding'] > 0 ? 'OUTSTANDING' : 'ALL_ACCOUNTED';
        }

        return [
            'plan' => [
                'id' => $plan['id'],
                'planNumber' => $plan['plan_number'],
                'planDate' => $plan['plan_date'],
                'status' => $planStatus,
                'vehicleRegistrationNumber' => $plan['vehicle_registration_number'],
                'vehicleType' => $plan['vehicle_type'],
                'driverName' => $plan['driver_name'],
                'driverPhone' => $plan['driver_phone'],
                'godownName' => $plan['godown_name'] ?? $plan['dispatch_location_name'],
                'godownCode' => $plan['godown_code'],
                'dispatchedAt' => $plan['dispatched_at'],
                'completedAt' => $plan['completed_at'],
                'completedByName' => $plan['completed_by_name'],
                'completionNotes' => $plan['completion_notes'],
                'godownId' => $plan['godown_id'],
                // P28b — completed under trip stock reconciliation (never-attempted goods recorded), or before it.
                'returnsRecorded' => $plan['trip_returns_recorded_at'] !== null,
            ],
            'receiptsAllowed' => in_array($planStatus, ['DISPATCHED', 'COMPLETED'], true) && DeliveryReturnService::pausedMessage(true) === null && !$signedOff,
            // P28b recovery mode: receipts (or all trip-reconciliation writes) paused by the office; reads continue.
            'receiptsPausedMessage' => DeliveryReturnService::pausedMessage(true),
            // P28d: what dispatch recorded about loading (confirmed check, emergency bypass, or not recorded). Databases
            // without M14 keep the P28a wording: there, loading is never recorded.
            'loading' => self::loadingFor($planId, $tenantId),
            'tripState' => $tripState,
            'counts' => $counts,
            'products' => $products,
            'orders' => $orders,
            'returns' => $returns,
            'unitRuleExceptions' => $unitRuleExceptions,
            'readOnly' => true,
            // P28c — physical stock reconciliation (never a financial settlement) and its history
            'reconciliation' => [
                'legacy' => $legacy,
                'signedOff' => $signedOff,
                'signedOffAt' => $plan['stock_reconciled_at'],
                'signedOffByName' => $plan['stock_reconciled_by_name'],
                'signOffBlockers' => array_values(array_unique($blockers)),
                'canSignOff' => $blockers === [] && $control['writesMode'] === DeliveryReturnService::WRITES_ACTIVE,
                'history' => $p28c['signoffs'],
            ],
            'actions' => [
                'stockWritesAllowed' => $control['writesMode'] === DeliveryReturnService::WRITES_ACTIVE && !$signedOff,
                'otherWritesAllowed' => $control['writesMode'] !== DeliveryReturnService::WRITES_ALL_PAUSED && !$signedOff,
                'reopenAllowed' => $signedOff && $control['writesMode'] !== DeliveryReturnService::WRITES_ALL_PAUSED,
                'pausedMessage' => DeliveryReturnService::pausedMessage(true, $control),
            ],
            'shortages' => $p28c['shortageList'],
            'decisions' => $p28c['decisionList'],
            'recoveries' => $p28c['recoveryList'],
            'corrections' => self::rows($tenantId, 'SELECT c.id, c.entry_type AS entryType, c.entry_id AS entryId, c.order_id AS orderId, c.reason, c.stock_reduced_qty AS stockReducedQty,
                    c.created_at AS createdAt, u.name AS actorName FROM trip_reconciliation_corrections c LEFT JOIN users u ON u.id = c.actor_user_id
                    WHERE c.tenant_id = :t AND c.vehicle_plan_id = :p ORDER BY c.created_at', ['p' => $planId]),
            'commercial' => self::commercial($tenantId, $orderIdsAll, $members),
        ];
    }

    /** Accumulator for one trip line (P28a/P28b figures + P28c parts). */
    private static function emptyLine(): array
    {
        return ['d' => '0', 'a' => '0', 'r' => '0', 'g' => '0', 'w' => '0', 'lg' => '0', 'p' => '0', 'src' => [],
            'm' => '0', 'gu' => '0', 'gd' => '0', 'gs' => '0', 'rs' => '0', 'rd' => '0', 'rdu' => '0', 'rdd' => '0', 'rds' => '0', 'u' => '0',
            'ss' => [], 'sh' => [], 'ls' => [], 'dm' => []];
    }

    /** Adds one return source's P28c figures and action lists to a line accumulator. */
    private static function addSourceExtras(array $t, array $x, string $type, string $sourceId, string $label, string $pending, array $p28c, array $factsBySource): array
    {
        foreach (['m', 'gu', 'gd', 'gs', 'rs', 'rd', 'rdu', 'rdd', 'rds', 'u'] as $k) {
            $t[$k] = Money::add($t[$k], $x[$k]);
        }
        $awaiting = Money::sub($pending, $x['m']);
        if (Money::compare($awaiting, '0') > 0) {
            $t['ss'][] = ['sourceType' => $type, 'sourceId' => $sourceId, 'awaitingQty' => Money::toFloat($awaiting), 'label' => $label];
        }
        $left = $x['m'];
        foreach ($p28c['shortagesBySource'][$sourceId] ?? [] as $sh) {
            $still = Money::compare($sh['openQty'], $left) < 0 ? $sh['openQty'] : $left;
            $left = Money::sub($left, $still);
            $t['sh'][] = ['id' => $sh['id'], 'sourceType' => $type, 'sourceId' => $sourceId, 'declaredQty' => Money::toFloat($sh['declaredQty']),
                'approvedQty' => Money::toFloat($sh['approvedQty']), 'withdrawnQty' => Money::toFloat($sh['withdrawnQty']), 'openQty' => Money::toFloat($sh['openQty']),
                'stillMissingQty' => Money::toFloat($still), 'recoveredBeforeApprovalQty' => Money::toFloat(Money::sub($sh['openQty'], $still)),
                'driverExplanation' => $sh['driverExplanation'], 'explanationSource' => 'TOLD_TO_ADMIN', 'adminReason' => $sh['adminReason'],
                'declaredAt' => $sh['createdAt'], 'declaredByName' => $sh['declaredByName']];
        }
        foreach ($factsBySource[$sourceId] ?? [] as $f) {
            if ($f['reversed_at'] !== null) {
                continue;
            }
            if ($f['disposition'] === 'WRITTEN_OFF') {
                $rec = $p28c['recoveredByLoss'][$f['id']] ?? ['s' => '0', 'd' => '0'];
                $t['ls'][] = ['factId' => $f['id'], 'qty' => Money::toFloat((string) $f['returned_qty']), 'historical' => $f['shortage_id'] === null,
                    'shortageId' => $f['shortage_id'], 'recoveredQty' => Money::toFloat(Money::add($rec['s'], $rec['d'])),
                    'netQty' => Money::toFloat(Money::sub(Money::sub((string) $f['returned_qty'], $rec['s']), $rec['d'])),
                    'approvedAt' => $f['created_at'], 'reason' => $f['reason']];
                foreach ($p28c['recoveriesByLoss'][$f['id']] ?? [] as $r) {
                    if (Money::compare((string) $r['damaged_qty'], '0') > 0) {
                        $d = $p28c['decided'][$r['id']] ?? ['DISPOSED' => '0', 'RESTOCKED_AFTER_INSPECTION' => '0'];
                        $t['dm'][] = ['refType' => 'RECOVERY', 'refId' => $r['id'], 'qty' => Money::toFloat((string) $r['damaged_qty']),
                            'undecidedQty' => Money::toFloat(Money::sub(Money::sub((string) $r['damaged_qty'], $d['DISPOSED']), $d['RESTOCKED_AFTER_INSPECTION'])),
                            'label' => 'Recovered damaged after loss', 'recordedAt' => $r['created_at']];
                    }
                }
            } elseif ($f['disposition'] === 'DAMAGED_RECEIVED') {
                $d = $p28c['decided'][$f['id']] ?? ['DISPOSED' => '0', 'RESTOCKED_AFTER_INSPECTION' => '0'];
                $t['dm'][] = ['refType' => 'RECEIPT', 'refId' => $f['id'], 'qty' => Money::toFloat((string) $f['returned_qty']),
                    'undecidedQty' => Money::toFloat(Money::sub(Money::sub((string) $f['returned_qty'], $d['DISPOSED']), $d['RESTOCKED_AFTER_INSPECTION'])),
                    'label' => 'Received damaged', 'recordedAt' => $f['created_at']];
            }
        }

        return $t;
    }

    /**
     * P28c records of these sources (read-only): shortages with approved / withdrawn / open quantity, active damaged
     * decisions per damaged reference, linked recoveries per loss fact, sign-off history, and the history lists.
     *
     * @param list<string> $sourceIds @param list<array<string,mixed>> $facts
     */
    private static function p28cRecords(string $t, array $sourceIds, array $facts): array
    {
        $out = ['shortagesBySource' => [], 'decided' => [], 'recoveredByLoss' => [], 'recoveriesByLoss' => [], 'signoffs' => [],
            'shortageList' => [], 'decisionList' => [], 'recoveryList' => []];
        $approvedByShortage = [];
        $lossIds = [];
        $damagedIds = [];
        foreach ($facts as $f) {
            if ($f['disposition'] === 'WRITTEN_OFF') {
                $lossIds[] = $f['id'];
                if ($f['reversed_at'] === null && $f['shortage_id'] !== null) {
                    $approvedByShortage[$f['shortage_id']] = Money::add($approvedByShortage[$f['shortage_id']] ?? '0', (string) $f['returned_qty']);
                }
            } elseif ($f['disposition'] === 'DAMAGED_RECEIVED') {
                $damagedIds[] = $f['id'];
            }
        }
        if ($sourceIds !== []) {
            $ph = implode(',', array_fill(0, count($sourceIds), '?'));
            $shortages = Database::select("SELECT s.*, u.name AS declared_by_name,
                        (SELECT COALESCE(SUM(w.qty), 0) FROM trip_shortage_withdrawals w WHERE w.shortage_id = s.id) AS withdrawn_qty
                   FROM trip_return_shortages s LEFT JOIN users u ON u.id = s.declared_by_user_id
                  WHERE s.tenant_id = ? AND s.source_id IN ($ph) ORDER BY s.created_at, s.id", array_merge([$t], $sourceIds));
            foreach ($shortages as $sh) {
                $approved = $approvedByShortage[$sh['id']] ?? '0';
                $open = Money::sub(Money::sub((string) $sh['declared_qty'], $approved), (string) $sh['withdrawn_qty']);
                $open = Money::compare($open, '0') < 0 ? '0' : $open;
                $row = ['id' => $sh['id'], 'declaredQty' => (string) $sh['declared_qty'], 'approvedQty' => $approved, 'withdrawnQty' => (string) $sh['withdrawn_qty'],
                    'openQty' => $open, 'driverExplanation' => $sh['driver_explanation'], 'adminReason' => $sh['admin_reason'],
                    'createdAt' => $sh['created_at'], 'declaredByName' => $sh['declared_by_name']];
                $out['shortagesBySource'][$sh['source_id']][] = $row;
                $out['shortageList'][] = ['id' => $sh['id'], 'orderId' => $sh['order_id'], 'orderItemId' => $sh['order_item_id'], 'sourceId' => $sh['source_id'],
                    'declaredQty' => Money::toFloat($row['declaredQty']), 'approvedQty' => Money::toFloat($approved), 'withdrawnQty' => Money::toFloat($row['withdrawnQty']),
                    'openQty' => Money::toFloat($open), 'driverExplanation' => $sh['driver_explanation'], 'explanationSource' => 'TOLD_TO_ADMIN',
                    'adminReason' => $sh['admin_reason'], 'declaredAt' => $sh['created_at'], 'declaredByName' => $sh['declared_by_name'],
                    'withdrawals' => self::rows($t, 'SELECT w.qty, w.reason, w.created_at AS createdAt, u.name AS actorName FROM trip_shortage_withdrawals w
                        LEFT JOIN users u ON u.id = w.actor_user_id WHERE w.tenant_id = :t AND w.shortage_id = :s ORDER BY w.created_at', ['s' => $sh['id']])];
            }
        }
        $recoveryIds = [];
        if ($lossIds !== []) {
            $ph = implode(',', array_fill(0, count($lossIds), '?'));
            foreach (Database::select("SELECT r.*, u.name AS actor_name FROM trip_loss_recoveries r LEFT JOIN users u ON u.id = r.actor_user_id
                  WHERE r.tenant_id = ? AND r.loss_fact_id IN ($ph) ORDER BY r.created_at, r.id", array_merge([$t], $lossIds)) as $r) {
                $out['recoveryList'][] = ['id' => $r['id'], 'lossFactId' => $r['loss_fact_id'], 'orderId' => $r['order_id'], 'orderItemId' => $r['order_item_id'],
                    'saleableQty' => Money::toFloat((string) $r['saleable_qty']), 'damagedQty' => Money::toFloat((string) $r['damaged_qty']),
                    'afterRedispatch' => (int) $r['after_redispatch'] === 1, 'reason' => $r['reason'], 'createdAt' => $r['created_at'], 'actorName' => $r['actor_name'],
                    'reversedAt' => $r['reversed_at'], 'reversalReason' => $r['reversal_reason'], 'stockMovementId' => $r['stock_movement_id']];
                if ($r['reversed_at'] !== null) {
                    continue;
                }
                $recoveryIds[] = $r['id'];
                $out['recoveriesByLoss'][$r['loss_fact_id']][] = $r;
                $cur = $out['recoveredByLoss'][$r['loss_fact_id']] ?? ['s' => '0', 'd' => '0'];
                $out['recoveredByLoss'][$r['loss_fact_id']] = ['s' => Money::add($cur['s'], (string) $r['saleable_qty']), 'd' => Money::add($cur['d'], (string) $r['damaged_qty'])];
            }
        }
        $refs = array_merge($damagedIds, $recoveryIds);
        if ($refs !== []) {
            $ph = implode(',', array_fill(0, count($refs), '?'));
            foreach (Database::select("SELECT d.*, u.name AS actor_name FROM damaged_goods_decisions d LEFT JOIN users u ON u.id = d.actor_user_id
                  WHERE d.tenant_id = ? AND d.damaged_ref IN ($ph) ORDER BY d.created_at, d.id", array_merge([$t], $refs)) as $d) {
                $out['decisionList'][] = ['id' => $d['id'], 'refType' => $d['damaged_fact_id'] !== null ? 'RECEIPT' : 'RECOVERY', 'refId' => $d['damaged_ref'],
                    'orderId' => $d['order_id'], 'decision' => $d['decision'], 'qty' => Money::toFloat((string) $d['qty']), 'reason' => $d['reason'],
                    'inspectionNote' => $d['inspection_note'], 'createdAt' => $d['created_at'], 'actorName' => $d['actor_name'],
                    'reversedAt' => $d['reversed_at'], 'reversalReason' => $d['reversal_reason'], 'stockMovementId' => $d['stock_movement_id']];
                if ($d['reversed_at'] !== null) {
                    continue;
                }
                $cur = $out['decided'][$d['damaged_ref']] ?? ['DISPOSED' => '0', 'RESTOCKED_AFTER_INSPECTION' => '0'];
                $cur[$d['decision']] = Money::add($cur[$d['decision']], (string) $d['qty']);
                $out['decided'][$d['damaged_ref']] = $cur;
            }
        }

        return $out;
    }

    /** Commercial status per order line (read-only, existing data) — shown beside, never part of, stock reconciliation. */
    private static function commercial(string $t, array $orderIds, array $members): array
    {
        if ($orderIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($orderIds), '?'));
        $items = Database::select("SELECT oi.id, oi.order_id, oi.product_name, oi.unit_code, oi.quantity,
                    (SELECT COALESCE(SUM(dei.delivered_qty), 0) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
                      WHERE de.tenant_id = o.tenant_id AND dei.order_item_id = oi.id) AS delivered_qty,
                    (SELECT COALESCE(SUM(c.qty), 0) FROM partial_delivery_closures c WHERE c.tenant_id = o.tenant_id AND c.order_item_id = oi.id AND c.reversed_at IS NULL) AS closed_qty,
                    (SELECT COALESCE(SUM(cni.quantity), 0) FROM credit_note_items cni JOIN credit_notes cn ON cn.id = cni.credit_note_id
                      WHERE cn.tenant_id = o.tenant_id AND cni.order_item_id = oi.id AND cn.status = 'ISSUED') AS credited_qty,
                    o.order_number, o.status AS order_status, o.payment_status
               FROM order_items oi JOIN orders o ON o.id = oi.order_id
              WHERE o.tenant_id = ? AND oi.order_id IN ($ph) ORDER BY o.order_number, oi.product_name", array_merge([$t], $orderIds));
        $out = [];
        foreach ($items as $i) {
            $o = $out[$i['order_id']] ?? ['orderId' => $i['order_id'], 'orderNumber' => $i['order_number'], 'orderStatus' => $i['order_status'],
                'paymentStatus' => $i['payment_status'], 'lines' => []];
            $o['lines'][] = ['orderItemId' => $i['id'], 'productName' => $i['product_name'], 'unit' => $i['unit_code'], 'orderedQty' => Money::toFloat((string) $i['quantity']),
                'deliveredQty' => Money::toFloat((string) $i['delivered_qty']), 'closedQty' => Money::toFloat((string) $i['closed_qty']),
                'creditedQty' => Money::toFloat((string) $i['credited_qty'])];
            $out[$i['order_id']] = $o;
        }

        return array_values($out);
    }

    /** @param array<string,string> $params (tenant is bound as :t) @return list<array<string,mixed>> */
    private static function rows(string $t, string $sql, array $params): array
    {
        return Database::select($sql, ['t' => $t] + $params);
    }

    private static function attemptLabel(array $e): string
    {
        return match ($e['delivery_outcome'] ?? null) {
            'FULL' => 'Full Delivery',
            'PARTIAL' => 'Partial Delivery',
            'CANCELLED' => 'Cancel Delivery',
            default => $e['event_type'] === 'FAILED' ? 'Failed' : ($e['event_type'] === 'SKIPPED' ? 'Skipped' : 'Delivery'),
        };
    }

    /** True when $qty has no more significant decimals than the unit allows (trailing zeros ignored). */
    /** P28d — the trip's loading evidence and its wording on screen, print and Excel. */
    private static function loadingFor(string $planId, string $tenantId): array
    {
        try {
            $row = Database::selectOne(
                'SELECT id, dispatched_at, loading_evidence, dispatch_loading_check_id FROM vehicle_plans WHERE id = :p AND tenant_id = :t',
                ['p' => $planId, 't' => $tenantId]
            );
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42S22') {
                throw $e;
            }
            $row = null;
        }
        if ($row === null) {
            return ['evidence' => 'NOT_RECORDED', 'label' => 'Planned quantities only — physical loading is not recorded',
                'excelNote' => '"Planned" is the trip plan. Physical loading is not recorded in this version, so no quantity here is a confirmed load.'];
        }
        $e = TripLoadingService::evidence($row);
        $e['excelNote'] = match ($e['evidence']) {
            'CONFIRMED' => '"Planned" is the trip plan. Loading was confirmed before dispatch (' . $e['checkLabel'] . ') with every line loaded as planned.',
            'EMERGENCY_BYPASS' => '"Planned" is the trip plan. Loading was NOT verified: the trip was dispatched under the emergency bypass, without a loading check.',
            'NOT_RECORDED' => '"Planned" is the trip plan. Physical loading was not recorded for this trip (dispatched before loading confirmation started), so no quantity here is a confirmed load.',
            default => '"Planned" is the trip plan. Loading is checked before dispatch.',
        };

        return $e;
    }

    public static function fitsDecimals(string $qty, int $decimals): bool
    {
        $qty = trim($qty);
        if (!str_contains($qty, '.')) {
            return true;
        }
        $frac = rtrim(substr($qty, strpos($qty, '.') + 1), '0');

        return strlen($frac) <= $decimals;
    }

    /** @param list<array<string,mixed>> $members */
    private static function orderNumberFor(array $members, string $orderId): ?string
    {
        foreach ($members as $m) {
            if ($m['order_id'] === $orderId) {
                return $m['order_number'];
            }
        }

        return null;
    }
}
