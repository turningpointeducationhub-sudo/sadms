<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Money;
use App\Support\Uuid;

/**
 * Physical returns: the ONLY writer of delivery_rejection_returns (Vehicle Planning Phase 7F2; P28b).
 *
 * Two entry points, one core:
 *  - receiveReturn()       POST /orders/{id}/delivery-reconciliation/returns  (order level, the 7F2 contract)
 *  - receiveTripReceipt()  POST /vehicle-plans/{id}/stock-reconciliation/receipts  (P28b, trip level)
 * Both resolve every source server-side, apply the SAME pending limit, whole-unit rule, idempotency (client key +
 * payload fingerprint, UNIQUE(tenant, key, source, disposition)), stock posting and audit, via recordLocked().
 *
 * A record has exactly one SOURCE (P28b, M12):
 *  - ATTEMPT_LINE  delivery_event_items row with rejected_qty > 0 (not accepted at a delivery attempt)
 *  - EXPECTATION   trip_return_expectations row (planned on a trip, never actioned, recorded at Complete Plan)
 * pending(source) = source quantity − active records of that source (any disposition). For an attempt line with no
 * record at all the pre-7F1 return_status roll-up stays authoritative (legacy fallback).
 *
 * Dispositions: RESTOCK (saleable, +stock once via Stock::increase REJECTED_RETURN), DAMAGED_RECEIVED (physically back,
 * NOT saleable, no stock movement — held until a decision, P28c). WRITTEN_OFF (never back, no stock movement) is no longer
 * accepted from either entry point (P28c, O1): TripReconciliationActionsService::approveLoss() writes it, always linked to
 * a declared shortage; exact replays of earlier write-off requests still answer; historical write-offs stay as recorded.
 *
 * Permanent closure (7E4) and physical return are independent: a CLOSED_WITH_SHORTFALL order may still receive goods.
 * A CANCELLED order refuses every return (P26, finding G2): its cancellation already credited the full quantity.
 */
final class DeliveryReturnService
{
    public const DISPOSITIONS = ['RESTOCK', 'WRITTEN_OFF', 'DAMAGED_RECEIVED'];
    private const MAX_ATTEMPTS = 3;

    // =================================================================================================================
    // P28b control row (M12 trip_reconciliation_control, id = 1) — changed only by the server tools
    // (tools/4_install_backend.sh sets go_live_at; tools/7_reconciliation_mode.sh pauses/resumes and records the
    // owner's legacy-exception decision). Never written by the application.
    // =================================================================================================================

    public const WRITES_ACTIVE = 'ACTIVE';
    public const WRITES_RECEIPTS_PAUSED = 'RECEIPTS_PAUSED';
    public const WRITES_ALL_PAUSED = 'ALL_PAUSED';

    /**
     * Recovery mode reads this on every P28b write. With $lockShared (inside the write's transaction) the read takes a
     * shared lock on the row, so the tool's UPDATE that pauses waits for writes already in flight and every write that
     * starts after it sees the pause — the barrier tools/9_rollback.sh relies on before it counts P28b records.
     * A missing row or table (never the case after M12) reads as: writes active, legacy exception disabled, no go-live.
     *
     * @return array{writesMode:string,legacyCancelException:string,goLiveAt:?string,note:?string}
     */
    public static function control(bool $lockShared = false): array
    {
        try {
            $row = Database::selectOne('SELECT go_live_at, writes_mode, legacy_cancel_exception, note FROM trip_reconciliation_control WHERE id = 1'
                . ($lockShared ? ' LOCK IN SHARE MODE' : ''));
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42S02') {
                throw $e;
            }
            $row = null;
        }

        return [
            'writesMode' => (string) ($row['writes_mode'] ?? self::WRITES_ACTIVE),
            'legacyCancelException' => (string) ($row['legacy_cancel_exception'] ?? 'DISABLED'),
            'goLiveAt' => $row['go_live_at'] ?? null,
            'note' => $row['note'] ?? null,
        ];
    }

    /** Message shown when a write is refused by recovery mode (null = not paused for this kind of write). */
    public static function pausedMessage(bool $receipt, ?array $control = null): ?string
    {
        $c = $control ?? self::control();
        $paused = $receipt ? $c['writesMode'] !== self::WRITES_ACTIVE : $c['writesMode'] === self::WRITES_ALL_PAUSED;
        if (!$paused) {
            return null;
        }
        $what = $receipt ? 'Receiving goods' : 'This trip-reconciliation action';

        return $what . ' is paused while trip stock reconciliation is checked. Nothing was recorded; everything already '
            . 'recorded stays as it is. Try again once the office has resumed it.' . ($c['note'] !== null && $c['note'] !== '' ? ' (' . $c['note'] . ')' : '');
    }

    /** Inside a write transaction: refuse when recovery mode pauses this kind of write (shared lock — see control()). */
    public static function assertWritesAllowed(bool $receipt): void
    {
        $msg = self::pausedMessage($receipt, self::control(true));
        if ($msg !== null) {
            throw HttpException::conflict($msg);
        }
    }

    // =================================================================================================================
    // Order level — POST /orders/{id}/delivery-reconciliation/returns
    // =================================================================================================================

    /**
     * Items: [{deliveryEventItemId | tripReturnExpectationId, returnQty, disposition}], one row per source.
     *
     * @param mixed $items
     */
    public static function receiveReturn(string $orderId, string $reason, mixed $items, string $idempotencyKey, ?string $receivingGodownId = null): array
    {
        $normalizedItems = self::assertAndNormalizeReturnItems($items);
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw HttpException::validation(['reason' => ['A reason is required to record a physical return.']]);
        }
        $godown = $receivingGodownId !== null && trim($receivingGodownId) !== '' ? trim($receivingGodownId) : null;
        $fingerprint = self::buildReturnFingerprint($orderId, $trimmedReason, $normalizedItems, $godown);
        $tenantId = Auth::tenantId();
        $userId = Auth::id();

        return self::withDeadlockRetry(static function () use ($orderId, $trimmedReason, $normalizedItems, $idempotencyKey, $godown, $fingerprint, $tenantId, $userId): array {
            return Database::transaction(static function () use ($orderId, $trimmedReason, $normalizedItems, $idempotencyKey, $godown, $fingerprint, $tenantId, $userId): array {
                // Order row locked FIRST — the global lock-order prefix (orders -> products) every writer shares.
                $order = Database::lockRow('orders', $orderId, $tenantId);
                if ($order === null || $order['deleted_at'] !== null) {
                    throw HttpException::notFound('Order');
                }

                // Idempotency BEFORE any state check: a retry of a request that already succeeded replays even
                // though nothing is pending any more.
                if (self::replayCheck($tenantId, $idempotencyKey, $fingerprint)) {
                    return self::presentReturnOutcome($orderId, $tenantId, $idempotencyKey, $trimmedReason);
                }
                // P28b recovery mode: a replay above writes nothing and still answers; a new receipt waits for resume.
                self::assertWritesAllowed(true);
                // P28c (owner decision O1): no direct Write Off any more — goods that did not come back are declared as a
                // shortage and the loss approved on Trip Stock Reconciliation. An exact replay of an earlier write-off
                // request was answered above; historical write-offs stay as recorded.
                foreach ($normalizedItems as $i) {
                    if ($i['disposition'] === 'WRITTEN_OFF') {
                        throw HttpException::validation(['items' => ['Write Off has been replaced: declare a shortage and approve the loss on Trip Stock Reconciliation. Nothing was recorded.']],
                            'Write Off has been replaced by Declare Shortage → Approve Loss on Trip Stock Reconciliation.');
                    }
                }
                if ($godown !== null) {
                    self::assertGodown($godown, $tenantId);
                }

                $rows = array_map(static fn (array $i): array => [
                    'sourceType' => isset($i['deliveryEventItemId']) ? 'ATTEMPT_LINE' : 'EXPECTATION',
                    'sourceId' => $i['deliveryEventItemId'] ?? $i['tripReturnExpectationId'],
                    'qty' => $i['returnQty'],
                    'disposition' => $i['disposition'],
                ], $normalizedItems);

                self::recordLocked($tenantId, $userId, [$orderId => $order], $rows, $trimmedReason, $idempotencyKey, $fingerprint,
                    $godown, null, Uuid::v4(), 'ORDER');

                return self::presentReturnOutcome($orderId, $tenantId, $idempotencyKey, $trimmedReason);
            });
        });
    }

    // =================================================================================================================
    // Trip level — POST /vehicle-plans/{id}/stock-reconciliation/receipts (P28b)
    // =================================================================================================================

    /**
     * Payload: {idempotencyKey, receivingGodownId, note, lines:[{sourceType: ATTEMPT_LINE|EXPECTATION, sourceId,
     * saleableQty, damagedQty}]}. One Verify & Approve: nothing is written unless every line validates; the saleable
     * part restocks once, the damaged part is recorded as held (no stock).
     */
    public static function receiveTripReceipt(string $planId, array $payload): array
    {
        $key = is_string($payload['idempotencyKey'] ?? null) ? trim($payload['idempotencyKey']) : '';
        if ($key === '') {
            throw HttpException::validation(['idempotencyKey' => ['A request key is required.']]);
        }
        $godown = is_string($payload['receivingGodownId'] ?? null) ? trim($payload['receivingGodownId']) : '';
        if ($godown === '') {
            throw HttpException::validation(['receivingGodownId' => ['Choose the godown where the goods were received.']]);
        }
        $note = is_string($payload['note'] ?? null) ? trim($payload['note']) : '';
        if (mb_strlen($note) > 500) {
            throw HttpException::validation(['note' => ['At most 500 characters.']]);
        }
        $reason = $note !== '' ? $note : 'Physically received at the godown';
        $lines = self::assertAndNormalizeTripLines($payload['lines'] ?? null);
        $fpPayload = ['action' => 'trip-receipt', 'planId' => $planId, 'receivingGodownId' => $godown, 'note' => $note, 'lines' => $lines];
        ksort($fpPayload);
        $fingerprint = hash('sha256', (string) json_encode($fpPayload, JSON_THROW_ON_ERROR));
        $tenantId = Auth::tenantId();
        $userId = Auth::id();

        return self::withDeadlockRetry(static function () use ($planId, $key, $godown, $reason, $lines, $fingerprint, $tenantId, $userId): array {
            return Database::transaction(static function () use ($planId, $key, $godown, $reason, $lines, $fingerprint, $tenantId, $userId): array {
                // Plan row FIRST (the plan -> orders -> products prefix Complete Plan and every driver write share).
                $plan = Database::lockRow('vehicle_plans', $planId, $tenantId);
                if ($plan === null || $plan['deleted_at'] !== null) {
                    throw HttpException::notFound('Vehicle plan');
                }
                if (self::replayCheck($tenantId, $key, $fingerprint)) {
                    return ['receiptBatchId' => self::batchIdForKey($tenantId, $key), 'replayed' => true];
                }
                self::assertWritesAllowed(true);
                if (!in_array($plan['status'], ['DISPATCHED', 'COMPLETED'], true)) {
                    throw HttpException::conflict('Goods can be received only for a dispatched or completed trip.');
                }
                self::assertGodown($godown, $tenantId);

                $rows = [];
                foreach ($lines as $l) {
                    if (Money::compare($l['saleableQty'], '0') > 0) {
                        $rows[] = ['sourceType' => $l['sourceType'], 'sourceId' => $l['sourceId'], 'qty' => $l['saleableQty'], 'disposition' => 'RESTOCK'];
                    }
                    if (Money::compare($l['damagedQty'], '0') > 0) {
                        $rows[] = ['sourceType' => $l['sourceType'], 'sourceId' => $l['sourceId'], 'qty' => $l['damagedQty'], 'disposition' => 'DAMAGED_RECEIVED'];
                    }
                }

                // Resolve the orders behind the sources (unlocked read), then lock them in id order. recordLocked()
                // re-resolves every source under those locks, so this first read only decides WHICH rows to lock.
                $orderIds = self::orderIdsForSources($tenantId, $rows);
                sort($orderIds, SORT_STRING);
                $orders = [];
                foreach ($orderIds as $oid) {
                    $o = Database::lockRow('orders', $oid, $tenantId);
                    if ($o === null || $o['deleted_at'] !== null) {
                        throw HttpException::notFound('Order');
                    }
                    $orders[$oid] = $o;
                }

                $batchId = Uuid::v4();
                self::recordLocked($tenantId, $userId, $orders, $rows, $reason, $key, $fingerprint, $godown, $planId, $batchId, 'TRIP');

                return ['receiptBatchId' => $batchId, 'replayed' => false];
            });
        });
    }

    // =================================================================================================================
    // The shared core
    // =================================================================================================================

    /**
     * Validate-all-first, then write. Caller holds the row lock of every order in $orders and has already ruled out
     * an idempotent replay. $planScope (trip route) restricts every source to that plan.
     *
     * @param array<string,array<string,mixed>> $orders locked order rows by id
     * @param list<array{sourceType:string,sourceId:string,qty:string,disposition:string}> $rows
     */
    private static function recordLocked(string $tenantId, string $userId, array $orders, array $rows, string $reason,
        string $idempotencyKey, string $fingerprint, ?string $godownId, ?string $planScope, string $batchId, string $entry): void
    {
        $sources = self::resolveSources($tenantId, $rows);

        // Every source must belong to one of the locked orders (and to the plan, on the trip route). An id of another
        // order, plan or tenant resolves to nothing or fails here — the same refusal as a missing one.
        foreach ($rows as $r) {
            $s = $sources[$r['sourceType'] . ':' . $r['sourceId']] ?? null;
            if ($s === null || !isset($orders[$s['order_id']]) || ($planScope !== null && $s['vehicle_plan_id'] !== $planScope)) {
                $label = $r['sourceType'] === 'ATTEMPT_LINE' ? 'Delivery event item ' : 'Expected return ';
                throw HttpException::validation(['items' => [$label . $r['sourceId'] . ($planScope !== null ? ' does not belong to this trip.' : ' does not belong to this order.')]]);
            }
        }

        // P28c — a trip whose physical stock reconciliation is signed off takes no further entry until it is reopened.
        $planIds = array_values(array_unique(array_filter(array_map(static fn (array $s): ?string => $s['vehicle_plan_id'], $sources))));
        if ($planIds !== []) {
            $ph = implode(',', array_fill(0, count($planIds), '?'));
            $signed = Database::selectOne("SELECT plan_number FROM vehicle_plans WHERE tenant_id = ? AND id IN ($ph) AND stock_reconciled_at IS NOT NULL LIMIT 1", array_merge([$tenantId], $planIds));
            if ($signed !== null) {
                throw HttpException::conflict('Trip ' . $signed['plan_number'] . ' is signed off. Reopen the reconciliation first; nothing was changed.');
            }
        }

        // P26, finding G2 — a CANCELLED order's full quantity was already credited back by the cancellation.
        foreach ($orders as $o) {
            if ($o['status'] === 'CANCELLED') {
                throw HttpException::conflict(
                    'This order was cancelled and its full quantity was already returned to stock by the cancellation. '
                    . 'Nothing can be returned against it again. Record damaged or missing goods as a stock adjustment instead.');
            }
        }

        // Every record (active and reversed) of these sources — pending is computed fresh, under the order locks. A
        // LOCKING read on purpose: it always sees the latest committed records, under READ COMMITTED (production) and
        // REPEATABLE READ alike, so a receipt that waited for an order lock never works from an older snapshot.
        $sourceIds = array_values(array_unique(array_map(static fn (array $s): string => $s['source_id'], $sources)));
        $ph = implode(',', array_fill(0, count($sourceIds), '?'));
        $facts = Database::select(
            "SELECT source_id, returned_qty, disposition, reversed_at FROM delivery_rejection_returns
              WHERE tenant_id = ? AND source_id IN ($ph) FOR UPDATE",
            array_merge([$tenantId], $sourceIds)
        );
        $hasAnyFact = [];
        $active = [];
        $activeQtys = [];
        $physicallyBack = [];
        foreach ($facts as $f) {
            $hasAnyFact[$f['source_id']] = true;
            if ($f['reversed_at'] !== null) {
                continue;
            }
            $active[$f['source_id']] = Money::add($active[$f['source_id']] ?? '0', (string) $f['returned_qty']);
            $activeQtys[$f['source_id']][] = (string) $f['returned_qty'];
            if ($f['disposition'] !== 'WRITTEN_OFF') {
                $physicallyBack[$f['source_id']] = true;
            }
        }

        // Deterministic write order: product, then source, then disposition — stock rows are always updated in the
        // same order by every writer, so two receipts cannot deadlock on products.
        usort($rows, static function (array $a, array $b) use ($sources): int {
            $sa = $sources[$a['sourceType'] . ':' . $a['sourceId']];
            $sb = $sources[$b['sourceType'] . ':' . $b['sourceId']];

            return [$sa['product_id'], $sa['source_id'], $a['disposition']] <=> [$sb['product_id'], $sb['source_id'], $b['disposition']];
        });

        // Per source, this receipt's total and its number of entries finer than the unit allows (a trip receipt may carry
        // a saleable and a damaged entry for the same source; the order-level route carries one entry per source).
        $receiptTotal = [];
        $offPrecision = [];
        foreach ($rows as $r) {
            $s = $sources[$r['sourceType'] . ':' . $r['sourceId']];
            $receiptTotal[$s['source_id']] = Money::add($receiptTotal[$s['source_id']] ?? '0', $r['qty']);
            $d = $s['decimal_places'] === null ? 3 : max(0, min(3, (int) $s['decimal_places']));
            $offPrecision[$s['source_id']] = ($offPrecision[$s['source_id']] ?? 0) + (self::fitsUnitDecimals($r['qty'], $d) ? 0 : 1);
        }

        $running = [];
        $startPending = [];
        $prepared = [];
        foreach ($rows as $r) {
            $s = $sources[$r['sourceType'] . ':' . $r['sourceId']];
            $sid = $s['source_id'];
            $sourceQty = (string) $s['source_qty'];
            if ($s['source_type'] === 'ATTEMPT_LINE' && Money::compare($sourceQty, '0') <= 0) {
                throw HttpException::validation(['items' => ['Delivery event item ' . $sid . ' has no rejected quantity and cannot be returned.']]);
            }
            if (!isset($running[$sid])) {
                if ($s['source_type'] === 'EXPECTATION' || isset($hasAnyFact[$sid])) {
                    $pending = Money::sub($sourceQty, $active[$sid] ?? '0');
                    if (Money::compare($pending, '0') < 0) {
                        throw HttpException::validation(
                            ['items' => [($s['source_type'] === 'ATTEMPT_LINE' ? 'Delivery event item ' : 'Expected return ') . $sid . '\'s return history is inconsistent and cannot be safely extended.']],
                            'Return quantity history is inconsistent for this order.'
                        );
                    }
                } else {
                    // Legacy fallback (attempt line, no record ever): the pre-7F1 roll-up decides.
                    $pending = $s['return_status'] === 'PENDING_RETURN' ? $sourceQty : '0';
                }
                $running[$sid] = $pending;
                $startPending[$sid] = $pending;
            }
            $pendingBefore = $running[$sid];
            if (Money::compare($r['qty'], $pendingBefore) > 0) {
                $label = $s['source_type'] === 'ATTEMPT_LINE' ? 'Delivery event item ' : 'Expected return ';
                throw HttpException::businessRule('items', $label . $sid . ': requested return ' . $r['qty'] . ' exceeds pending ' . $pendingBefore . '.');
            }

            // Whole-unit rule (P28a, narrowed; owner rule 2026-10-17 for expected-back rows): BAG/PCS whole numbers, KG
            // at most the unit's decimals (units.decimal_places, default 3). An entry finer than that is accepted only
            // when records of this SAME source already break the rule — the pending figure is fractional AND the
            // source's own recorded quantity (rejected quantity / expected-back quantity) or an active record of it is
            // fractional — and this receipt resolves exactly that remaining pending quantity for the source, with at
            // most one such entry (e.g. 1 BAG saleable + 0.5 BAG damaged of 1.5 pending, in either box). Another
            // source's history never qualifies a clean one. With one entry per source this is P28a's rule unchanged.
            // Nothing is closed or written off to absorb a fraction. Existing records are never modified.
            $decimals = $s['decimal_places'] === null ? 3 : max(0, min(3, (int) $s['decimal_places']));
            if (!self::fitsUnitDecimals($r['qty'], $decimals)) {
                $legacyFractional = !self::fitsUnitDecimals($startPending[$sid], $decimals)
                    && (!self::fitsUnitDecimals($sourceQty, $decimals)
                        || array_filter($activeQtys[$sid] ?? [], static fn (string $q): bool => !self::fitsUnitDecimals($q, $decimals)) !== []);
                if (!$legacyFractional || $offPrecision[$sid] !== 1 || Money::compare($receiptTotal[$sid], $startPending[$sid]) !== 0) {
                    throw HttpException::validation(['items' => [$s['product_name'] . ' is counted in ' . $s['unit_code']
                        . ($decimals === 0 ? ' — whole numbers only.' : ' — at most ' . $decimals . ' decimal places.')]]);
                }
            }

            $pendingAfter = Money::sub($pendingBefore, $r['qty']);
            $running[$sid] = $pendingAfter;
            if ($r['disposition'] !== 'WRITTEN_OFF') {
                $physicallyBack[$sid] = true;
            }
            $prepared[] = $r + ['source' => $s, 'pendingBefore' => $pendingBefore, 'pendingAfter' => $pendingAfter];
        }

        // ---- writes (only after every row validated)
        $inserted = [];
        foreach ($prepared as $p) {
            $s = $p['source'];
            $order = $orders[$s['order_id']];
            $movementId = null;
            if ($p['disposition'] === 'RESTOCK') {
                $movement = Stock::increase($tenantId, $s['product_id'], $p['qty'], 'REJECTED_RETURN', $s['order_id'], $order['order_number'],
                    $s['source_type'] === 'EXPECTATION'
                        ? 'Not-attempted goods physically returned to warehouse (' . ($s['plan_number'] ?? 'trip') . ')'
                        : 'Rejected quantity physically returned to warehouse');
                $movementId = $movement['movementId'];
            }
            $row = [
                'id' => Uuid::v4(),
                'tenant_id' => $tenantId,
                'order_id' => $s['order_id'],
                'order_item_id' => $s['order_item_id'],
                'delivery_event_item_id' => $s['source_type'] === 'ATTEMPT_LINE' ? $s['source_id'] : null,
                'trip_return_expectation_id' => $s['source_type'] === 'EXPECTATION' ? $s['source_id'] : null,
                'source_id' => $s['source_id'],
                'product_id' => $s['product_id'],
                'returned_qty' => $p['qty'],
                'disposition' => $p['disposition'],
                'reason' => $reason,
                'actor_user_id' => $userId,
                // Every new record names the godown: the one entered, else the trip's own godown.
                'receiving_godown_id' => $godownId ?? $s['plan_godown_id'],
                'receipt_batch_id' => $batchId,
                'stock_movement_id' => $movementId,
                'pending_before' => $p['pendingBefore'],
                'pending_after' => $p['pendingAfter'],
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
            ];
            Database::insert('delivery_rejection_returns', $row);
            $inserted[] = $row;
        }

        // return_status display cache on attempt lines (never read back as authority).
        foreach ($running as $sid => $after) {
            $s = null;
            foreach ($sources as $cand) {
                if ($cand['source_id'] === $sid) { $s = $cand; break; }
            }
            if ($s === null || $s['source_type'] !== 'ATTEMPT_LINE') {
                continue;
            }
            $status = Money::compare($after, '0') > 0 ? 'PENDING_RETURN' : (isset($physicallyBack[$sid]) ? 'RETURN_CONFIRMED' : 'WRITTEN_OFF');
            Database::update('delivery_event_items', ['return_status' => $status], 'id = :id', ['id' => $sid]);
        }

        $byOrder = [];
        foreach ($inserted as $i) {
            $byOrder[$i['order_id']][] = $i;
        }
        foreach ($byOrder as $oid => $list) {
            Audit::record(
                'delivery_rejected_return_received', 'order', $oid,
                'Goods physically resolved on order ' . $orders[$oid]['order_number'] . ($entry === 'TRIP' ? ' (trip receipt)' : ''),
                [
                    'entry' => $entry,
                    'receiptBatchId' => $batchId,
                    'receivingGodownId' => $list[0]['receiving_godown_id'],
                    'items' => array_map(static fn (array $i): array => [
                        'deliveryEventItemId' => $i['delivery_event_item_id'],
                        'tripReturnExpectationId' => $i['trip_return_expectation_id'],
                        'orderItemId' => $i['order_item_id'],
                        'returnQty' => Money::toFloat((string) $i['returned_qty']),
                        'disposition' => $i['disposition'],
                        'pendingBefore' => Money::toFloat((string) $i['pending_before']),
                        'pendingAfter' => Money::toFloat((string) $i['pending_after']),
                        'stockMovementId' => $i['stock_movement_id'],
                    ], $list),
                    'reason' => $reason,
                    'actorUserId' => $userId,
                ]
            );
        }
    }

    /**
     * Server-side resolution of every source: order, order item, product, unit, decimals, source quantity, trip and
     * its godown — the client never supplies any of these.
     *
     * @param list<array{sourceType:string,sourceId:string}> $rows
     * @return array<string,array<string,mixed>> keyed "TYPE:id"
     */
    private static function resolveSources(string $tenantId, array $rows): array
    {
        $attemptIds = [];
        $expectationIds = [];
        foreach ($rows as $r) {
            if ($r['sourceType'] === 'ATTEMPT_LINE') { $attemptIds[$r['sourceId']] = true; } else { $expectationIds[$r['sourceId']] = true; }
        }
        $out = [];
        $unit = '(SELECT MIN(u.decimal_places) FROM units u WHERE u.tenant_id = oi_t AND u.code = oi.unit_code AND u.deleted_at IS NULL)';
        if ($attemptIds !== []) {
            $ids = array_keys($attemptIds);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            foreach (Database::select(
                "SELECT dei.id AS source_id, 'ATTEMPT_LINE' AS source_type, de.order_id, dei.order_item_id, oi.product_id, oi.product_name,
                        oi.unit_code, dei.rejected_qty AS source_qty, dei.return_status, de.vehicle_plan_id, vp.plan_number, vp.godown_id AS plan_godown_id,
                        " . str_replace('oi_t', 'de.tenant_id', $unit) . " AS decimal_places
                   FROM delivery_event_items dei
                   JOIN delivery_events de ON de.id = dei.delivery_event_id
                   JOIN order_items oi ON oi.id = dei.order_item_id
                   LEFT JOIN vehicle_plans vp ON vp.id = de.vehicle_plan_id
                  WHERE de.tenant_id = ? AND dei.id IN ($ph)",
                array_merge([$tenantId], $ids)
            ) as $s) {
                $out['ATTEMPT_LINE:' . $s['source_id']] = $s;
            }
        }
        if ($expectationIds !== []) {
            $ids = array_keys($expectationIds);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            foreach (Database::select(
                "SELECT tre.id AS source_id, 'EXPECTATION' AS source_type, tre.order_id, tre.order_item_id, tre.product_id, oi.product_name,
                        oi.unit_code, tre.expected_qty AS source_qty, NULL AS return_status, tre.vehicle_plan_id, vp.plan_number, vp.godown_id AS plan_godown_id,
                        " . str_replace('oi_t', 'tre.tenant_id', $unit) . " AS decimal_places
                   FROM trip_return_expectations tre
                   JOIN order_items oi ON oi.id = tre.order_item_id
                   JOIN vehicle_plans vp ON vp.id = tre.vehicle_plan_id
                  WHERE tre.tenant_id = ? AND tre.id IN ($ph)",
                array_merge([$tenantId], $ids)
            ) as $s) {
                $out['EXPECTATION:' . $s['source_id']] = $s;
            }
        }

        return $out;
    }

    /** @param list<array{sourceType:string,sourceId:string}> $rows @return list<string> */
    private static function orderIdsForSources(string $tenantId, array $rows): array
    {
        $ids = [];
        foreach (self::resolveSources($tenantId, $rows) as $s) {
            $ids[$s['order_id']] = true;
        }
        if ($ids === []) {
            throw HttpException::validation(['lines' => ['None of these lines belongs to this trip.']]);
        }

        return array_keys($ids);
    }

    /** True = exact replay (caller returns the original result). Throws 409 on a reused key with different content. */
    private static function replayCheck(string $tenantId, string $key, string $fingerprint): bool
    {
        $existing = Database::select(
            'SELECT DISTINCT request_fingerprint FROM delivery_rejection_returns WHERE tenant_id = :t AND idempotency_key = :k',
            ['t' => $tenantId, 'k' => $key]
        );
        if ($existing === []) {
            return false;
        }
        if (count($existing) > 1) {
            throw HttpException::conflict('This idempotency key is associated with inconsistent historical return records and cannot be safely replayed.');
        }
        if (!hash_equals((string) $existing[0]['request_fingerprint'], $fingerprint)) {
            throw HttpException::conflict('This idempotency key was already used for a different request.');
        }

        return true;
    }

    private static function batchIdForKey(string $tenantId, string $key): ?string
    {
        $v = Database::scalar('SELECT receipt_batch_id FROM delivery_rejection_returns WHERE tenant_id = :t AND idempotency_key = :k LIMIT 1', ['t' => $tenantId, 'k' => $key]);

        return $v === null ? null : (string) $v;
    }

    private static function assertGodown(string $godownId, string $tenantId): void
    {
        $ok = Database::scalar('SELECT 1 FROM godowns WHERE id = :g AND tenant_id = :t AND deleted_at IS NULL AND is_active = 1', ['g' => $godownId, 't' => $tenantId]);
        if ($ok === null) {
            throw HttpException::validation(['receivingGodownId' => ['Choose an active godown of this business.']]);
        }
    }

    /** Whole-transaction retry on a transient InnoDB deadlock / lock wait (same pattern as dispatch and driver writes). */
    private static function withDeadlockRetry(callable $attempt): array
    {
        for ($i = 1; $i <= self::MAX_ATTEMPTS; $i++) {
            try {
                return $attempt();
            } catch (\PDOException $e) {
                $code = $e->errorInfo[1] ?? null;
                // 1062: two simultaneous submissions of the SAME key — the loser's insert hits uq_drr_idem_source and its
                // transaction rolls back; retrying runs the replay check, which now finds the winner's rows and returns
                // the original result (or 409 if the content differs).
                $transient = $e->getCode() === '40001' || $code === 1213 || $code === 1205 || $code === 1062;
                if (!$transient || $i === self::MAX_ATTEMPTS) {
                    throw $e;
                }
                usleep(50_000 * $i);
            }
        }

        throw HttpException::conflict('Could not record the receipt because of a temporary database conflict. Please try again.');
    }

    /**
     * The 7F2 canonical fingerprint, unchanged for attempt-line items without a godown, so a retry of a request recorded
     * before P28b still replays. Expectation items and an explicit godown extend the payload.
     *
     * @param list<array<string,string>> $normalizedItems
     */
    private static function buildReturnFingerprint(string $orderId, string $reason, array $normalizedItems, ?string $godown): string
    {
        $payload = [
            'orderId' => $orderId,
            'reason' => $reason,
            'items' => array_map(static function (array $item): array {
                ksort($item);

                return $item;
            }, $normalizedItems),
        ];
        if ($godown !== null) {
            $payload['receivingGodownId'] = $godown;
        }
        ksort($payload);

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string,string>> */
    private static function assertAndNormalizeReturnItems(mixed $items): array
    {
        if (!is_array($items) || $items === []) {
            throw HttpException::validation(['items' => ['At least one item is required to record a physical return.']]);
        }
        $seen = [];
        $normalized = [];
        foreach ($items as $item) {
            $dei = is_array($item) && is_string($item['deliveryEventItemId'] ?? null) && $item['deliveryEventItemId'] !== '' ? $item['deliveryEventItemId'] : null;
            $tre = is_array($item) && is_string($item['tripReturnExpectationId'] ?? null) && $item['tripReturnExpectationId'] !== '' ? $item['tripReturnExpectationId'] : null;
            if (($dei === null) === ($tre === null)) {
                throw HttpException::validation(['items' => ['Each item must include a valid deliveryEventItemId.']]);
            }
            $sourceId = $dei ?? $tre;
            if (isset($seen[$sourceId])) {
                throw HttpException::validation(['items' => ['Duplicate deliveryEventItemId "' . $sourceId . '" in the same request.']]);
            }
            $seen[$sourceId] = true;
            $raw = $item['returnQty'] ?? null;
            if (!is_numeric($raw)) {
                throw HttpException::validation(['items' => ['returnQty must be a number for item ' . $sourceId . '.']]);
            }
            $qty = Money::weight((string) $raw);
            if (Money::compare($qty, '0') <= 0) {
                throw HttpException::validation(['items' => ['returnQty must be greater than zero for item ' . $sourceId . '.']]);
            }
            $disposition = $item['disposition'] ?? null;
            if (!in_array($disposition, self::DISPOSITIONS, true)) {
                throw HttpException::validation(['items' => ['disposition must be RESTOCK, DAMAGED_RECEIVED or WRITTEN_OFF for item ' . $sourceId . '.']]);
            }
            $normalized[] = ($dei !== null ? ['deliveryEventItemId' => $dei] : ['tripReturnExpectationId' => $tre])
                + ['returnQty' => $qty, 'disposition' => $disposition];
        }
        usort($normalized, static fn (array $a, array $b): int => ($a['deliveryEventItemId'] ?? $a['tripReturnExpectationId']) <=> ($b['deliveryEventItemId'] ?? $b['tripReturnExpectationId']));

        return $normalized;
    }

    /** @return list<array{sourceType:string,sourceId:string,saleableQty:string,damagedQty:string}> */
    private static function assertAndNormalizeTripLines(mixed $lines): array
    {
        if (!is_array($lines) || $lines === []) {
            throw HttpException::validation(['lines' => ['Enter at least one received quantity.']]);
        }
        $seen = [];
        $out = [];
        foreach ($lines as $l) {
            $type = is_array($l) ? ($l['sourceType'] ?? null) : null;
            $id = is_array($l) && is_string($l['sourceId'] ?? null) ? trim($l['sourceId']) : '';
            if (!in_array($type, ['ATTEMPT_LINE', 'EXPECTATION'], true) || $id === '') {
                throw HttpException::validation(['lines' => ['Each line needs a sourceType (ATTEMPT_LINE or EXPECTATION) and a sourceId.']]);
            }
            if (isset($seen[$id])) {
                throw HttpException::validation(['lines' => ['A line is listed twice.']]);
            }
            $seen[$id] = true;
            $q = [];
            foreach (['saleableQty', 'damagedQty'] as $k) {
                $raw = $l[$k] ?? 0;
                if ($raw === '' || $raw === null) { $raw = 0; }
                if (!is_numeric($raw) || (float) $raw < 0) {
                    throw HttpException::validation(['lines' => ['Quantities must be numbers of 0 or more.']]);
                }
                $q[$k] = Money::weight((string) $raw);
            }
            if (Money::isZero($q['saleableQty']) && Money::isZero($q['damagedQty'])) {
                continue;
            }
            $out[] = ['sourceType' => $type, 'sourceId' => $id, 'saleableQty' => $q['saleableQty'], 'damagedQty' => $q['damagedQty']];
        }
        if ($out === []) {
            throw HttpException::validation(['lines' => ['Enter at least one received quantity.']]);
        }
        usort($out, static fn (array $a, array $b): int => $a['sourceId'] <=> $b['sourceId']);

        return $out;
    }

    /** The order-level response shape (7F2), re-read fresh; tripReturnExpectationId added. */
    private static function presentReturnOutcome(string $orderId, string $tenantId, string $idempotencyKey, string $reason): array
    {
        $rows = Database::select(
            'SELECT drr.delivery_event_item_id, drr.trip_return_expectation_id, drr.order_item_id, drr.returned_qty, drr.disposition,
                    drr.pending_before, drr.pending_after, drr.stock_movement_id, drr.created_at, drr.receiving_godown_id,
                    u.name AS received_by_name
               FROM delivery_rejection_returns drr
               LEFT JOIN users u ON u.id = drr.actor_user_id
              WHERE drr.tenant_id = :t AND drr.idempotency_key = :k
              ORDER BY drr.source_id ASC, drr.disposition ASC',
            ['t' => $tenantId, 'k' => $idempotencyKey]
        );

        return [
            'orderId' => $orderId,
            'returnedItems' => array_map(static fn (array $row): array => [
                'deliveryEventItemId' => $row['delivery_event_item_id'],
                'tripReturnExpectationId' => $row['trip_return_expectation_id'],
                'orderItemId' => $row['order_item_id'],
                'returnQty' => Money::toFloat((string) $row['returned_qty']),
                'disposition' => $row['disposition'],
                'pendingBefore' => Money::toFloat((string) $row['pending_before']),
                'pendingAfter' => Money::toFloat((string) $row['pending_after']),
                'stockMovementId' => $row['stock_movement_id'],
                'receivingGodownId' => $row['receiving_godown_id'],
            ], $rows),
            'pendingReturnQtyTotal' => Money::toFloat(self::pendingTotalForOrder($orderId, $tenantId)),
            'receivedAt' => $rows !== [] ? $rows[0]['created_at'] : null,
            'receivedByUserName' => $rows !== [] ? $rows[0]['received_by_name'] : null,
            'reason' => $reason,
        ];
    }

    /** Authoritative pending across the whole order: attempt lines (fact-based, legacy fallback) + expectations. */
    public static function pendingTotalForOrder(string $orderId, string $tenantId): string
    {
        $sources = Database::select(
            "SELECT dei.id AS source_id, 'ATTEMPT_LINE' AS t, dei.rejected_qty AS qty, dei.return_status
               FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
              WHERE de.tenant_id = :t AND de.order_id = :o AND dei.rejected_qty > 0
             UNION ALL
             SELECT tre.id, 'EXPECTATION', tre.expected_qty, NULL FROM trip_return_expectations tre WHERE tre.tenant_id = :t2 AND tre.order_id = :o2",
            ['t' => $tenantId, 'o' => $orderId, 't2' => $tenantId, 'o2' => $orderId]
        );
        if ($sources === []) {
            return '0';
        }
        $ph = implode(',', array_fill(0, count($sources), '?'));
        $hasAny = [];
        $act = [];
        foreach (Database::select("SELECT source_id, returned_qty, reversed_at FROM delivery_rejection_returns WHERE tenant_id = ? AND source_id IN ($ph)",
            array_merge([$tenantId], array_column($sources, 'source_id'))) as $f) {
            $hasAny[$f['source_id']] = true;
            if ($f['reversed_at'] === null) {
                $act[$f['source_id']] = Money::add($act[$f['source_id']] ?? '0', (string) $f['returned_qty']);
            }
        }
        $total = '0';
        foreach ($sources as $s) {
            if ($s['t'] === 'EXPECTATION' || isset($hasAny[$s['source_id']])) {
                $p = Money::sub((string) $s['qty'], $act[$s['source_id']] ?? '0');
                $p = Money::compare($p, '0') < 0 ? '0' : $p;
            } else {
                $p = $s['return_status'] === 'PENDING_RETURN' ? (string) $s['qty'] : '0';
            }
            $total = Money::add($total, $p);
        }

        return $total;
    }

    /**
     * True when $qty has no more significant decimals than the unit allows (trailing zeros ignored). A narrow duplicate
     * of TripStockReconciliationService::fitsDecimals(), kept local so this file depends on no other new class.
     */
    private static function fitsUnitDecimals(string $qty, int $decimals): bool
    {
        $qty = trim($qty);
        if (!str_contains($qty, '.')) {
            return true;
        }

        return strlen(rtrim(substr($qty, strpos($qty, '.') + 1), '0')) <= $decimals;
    }
}
