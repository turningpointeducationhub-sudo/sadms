<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Money;
use App\Support\Uuid;

/**
 * P28c — the trip-reconciliation actions after receipt (design work/P28c_shortage_loss_signoff_design/DESIGN_P28c.md):
 * Declare / withdraw shortage, Approve loss, Damaged decision, Linked loss recovery, Correct, Sign off, Reopen.
 *
 * Every action runs on the trip route: plan row lock → order rows (id ascending) → the entry row being acted on →
 * product rows. Idempotency key + payload fingerprint on every row written (exact replay returns the original result,
 * same key with other content → 409), replay before any state check, bounded deadlock retry, P28b recovery mode read
 * with the shared lock inside the transaction (stock-moving actions pause on RECEIPTS_PAUSED, all on ALL_PAUSED),
 * audit row in the same transaction. Quantities obey the unit's decimals with P28b's exact-remainder exception
 * (same-source fractional history only). Nothing here changes an invoice, payment, credit note or order quantity.
 */
final class TripReconciliationActionsService
{
    private const MAX_ATTEMPTS = 3;

    // =================================================================================================================
    // Declare shortage — classification only ("missing — under investigation"), no stock, no write-off
    // =================================================================================================================

    /** Payload: {idempotencyKey, lines:[{sourceType, sourceId, qty, driverExplanation, adminReason}]} */
    public static function declareShortage(string $planId, array $payload): array
    {
        $key = self::key($payload);
        $lines = self::list($payload['lines'] ?? null, 'lines', 'Enter at least one missing quantity.');
        $norm = [];
        $seen = [];
        foreach ($lines as $l) {
            $type = $l['sourceType'] ?? null;
            $id = is_string($l['sourceId'] ?? null) ? trim($l['sourceId']) : '';
            if (!in_array($type, ['ATTEMPT_LINE', 'EXPECTATION'], true) || $id === '') {
                throw HttpException::validation(['lines' => ['Each line needs a sourceType (ATTEMPT_LINE or EXPECTATION) and a sourceId.']]);
            }
            if (isset($seen[$id])) {
                throw HttpException::validation(['lines' => ['A line is listed twice.']]);
            }
            $seen[$id] = true;
            $norm[] = [
                'sourceType' => $type, 'sourceId' => $id, 'qty' => self::qty($l['qty'] ?? null, 'lines'),
                'driverExplanation' => self::text($l['driverExplanation'] ?? null, 'driverExplanation', 'Record the driver\'s explanation (as told to you).', 1),
                'adminReason' => self::text($l['adminReason'] ?? null, 'adminReason', 'Give your reason (at least 10 characters).', 10),
            ];
        }
        usort($norm, static fn (array $a, array $b): int => $a['sourceId'] <=> $b['sourceId']);
        $fp = self::fingerprint(['action' => 'declare-shortage', 'planId' => $planId, 'lines' => $norm]);

        return self::run(static function () use ($planId, $key, $norm, $fp): array {
            $t = Auth::tenantId();
            $plan = self::lockPlan($planId, $t);
            if (self::replay('trip_return_shortages', $t, $key, $fp)) {
                return ['shortageIds' => array_column(Database::select('SELECT id FROM trip_return_shortages WHERE tenant_id = :t AND idempotency_key = :k ORDER BY source_id', ['t' => $t, 'k' => $key]), 'id'), 'replayed' => true];
            }
            DeliveryReturnService::assertWritesAllowed(false);
            self::assertCompleted($plan, 'A shortage can be declared once the trip is completed.');
            self::assertNotSignedOff($plan);
            $sources = [];
            foreach ($norm as $n) {
                $sources[] = self::resolveSource($t, $n['sourceType'], $n['sourceId'], $planId);
            }
            self::lockOrders($t, array_column($sources, 'order_id'));
            $ids = [];
            foreach ($norm as $i => $n) {
                $s = $sources[$i];
                $st = self::sourceState($t, $s);
                if (Money::compare($st['awaiting'], '0') <= 0) {
                    throw HttpException::businessRule('lines', $s['product_name'] . ' on ' . $s['order_number'] . ': nothing is awaiting return on this line — there is no recorded pending-return quantity to declare.');
                }
                if (Money::compare($n['qty'], $st['awaiting']) > 0) {
                    throw HttpException::businessRule('lines', $s['product_name'] . ' on ' . $s['order_number'] . ': only ' . Money::weight($st['awaiting']) . ' ' . $s['unit_code'] . ' are awaiting return.');
                }
                self::assertPrecision([$n['qty']], $st['decimals'], $st['awaiting'], $st['historyFractional'], $s);
                $id = Uuid::v4();
                Database::insert('trip_return_shortages', [
                    'id' => $id, 'tenant_id' => $t, 'vehicle_plan_id' => $planId, 'order_id' => $s['order_id'], 'order_item_id' => $s['order_item_id'],
                    'product_id' => $s['product_id'], 'source_id' => $s['source_id'], 'source_type' => $s['source_type'], 'declared_qty' => $n['qty'],
                    'driver_explanation' => $n['driverExplanation'], 'explanation_source' => 'TOLD_TO_ADMIN', 'admin_reason' => $n['adminReason'],
                    'declared_by_user_id' => Auth::id(), 'idempotency_key' => $key, 'request_fingerprint' => $fp,
                ]);
                Audit::record('trip_shortage_declared', 'order', $s['order_id'], 'Shortage declared on ' . $s['order_number'] . ' (' . $plan['plan_number'] . ')',
                    ['shortageId' => $id, 'sourceId' => $s['source_id'], 'qty' => $n['qty'], 'driverExplanation' => $n['driverExplanation'],
                     'explanationSource' => 'TOLD_TO_ADMIN', 'adminReason' => $n['adminReason'], 'vehiclePlanId' => $planId]);
                $ids[] = $id;
            }

            return ['shortageIds' => $ids, 'replayed' => false];
        });
    }

    /** Payload: {idempotencyKey, qty, reason} — withdraws part of the open (unapproved) declared quantity. */
    public static function withdrawShortage(string $planId, string $shortageId, array $payload): array
    {
        $key = self::key($payload);
        $qty = self::qty($payload['qty'] ?? null, 'qty');
        $reason = self::text($payload['reason'] ?? null, 'reason', 'Give the reason for withdrawing (at least 10 characters).', 10);
        $fp = self::fingerprint(['action' => 'withdraw-shortage', 'planId' => $planId, 'shortageId' => $shortageId, 'qty' => $qty, 'reason' => $reason]);

        return self::run(static function () use ($planId, $shortageId, $key, $qty, $reason, $fp): array {
            $t = Auth::tenantId();
            $plan = self::lockPlan($planId, $t);
            if (self::replay('trip_shortage_withdrawals', $t, $key, $fp)) {
                return ['withdrawalId' => Database::scalar('SELECT id FROM trip_shortage_withdrawals WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $t, 'k' => $key]), 'replayed' => true];
            }
            DeliveryReturnService::assertWritesAllowed(false);
            self::assertNotSignedOff($plan);
            $sh = Database::selectOne('SELECT * FROM trip_return_shortages WHERE id = :id AND tenant_id = :t AND vehicle_plan_id = :p', ['id' => $shortageId, 't' => $t, 'p' => $planId]);
            if ($sh === null) {
                throw HttpException::notFound('Shortage');
            }
            self::lockOrders($t, [$sh['order_id']]);
            Database::selectOne('SELECT id FROM trip_return_shortages WHERE id = :id FOR UPDATE', ['id' => $shortageId]);
            $open = self::shortageOpen($t, $sh);
            if (Money::compare($qty, $open) > 0) {
                throw HttpException::businessRule('qty', 'Only ' . Money::weight($open) . ' of this shortage is still open (not approved or withdrawn).');
            }
            $id = Uuid::v4();
            Database::insert('trip_shortage_withdrawals', ['id' => $id, 'tenant_id' => $t, 'shortage_id' => $shortageId, 'qty' => $qty, 'reason' => $reason,
                'actor_user_id' => Auth::id(), 'idempotency_key' => $key, 'request_fingerprint' => $fp]);
            Audit::record('trip_shortage_withdrawn', 'order', $sh['order_id'], 'Shortage withdrawn (' . $plan['plan_number'] . ')',
                ['shortageId' => $shortageId, 'qty' => $qty, 'reason' => $reason]);

            return ['withdrawalId' => $id, 'replayed' => false];
        });
    }

    // =================================================================================================================
    // Approve loss — only for quantity declared missing; writes the WRITTEN_OFF fact (linked to its shortage)
    // =================================================================================================================

    /** Payload: {idempotencyKey, reason, confirm: true, lines:[{shortageId, qty}]} */
    public static function approveLoss(string $planId, array $payload): array
    {
        $key = self::key($payload);
        $reason = self::text($payload['reason'] ?? null, 'reason', 'Give the reason for approving the loss (at least 10 characters).', 10);
        self::confirmed($payload, 'Confirm that these goods are lost (no stock or money changes).');
        $lines = self::list($payload['lines'] ?? null, 'lines', 'Choose at least one shortage.');
        $norm = [];
        foreach ($lines as $l) {
            $sid = is_string($l['shortageId'] ?? null) ? trim($l['shortageId']) : '';
            if ($sid === '') {
                throw HttpException::validation(['lines' => ['Each line needs a shortageId.']]);
            }
            $norm[$sid] = ['shortageId' => $sid, 'qty' => self::qty($l['qty'] ?? null, 'lines')];
        }
        if (count($norm) !== count($lines)) {
            throw HttpException::validation(['lines' => ['A shortage is listed twice.']]);
        }
        ksort($norm);
        $norm = array_values($norm);
        $fp = self::fingerprint(['action' => 'approve-loss', 'planId' => $planId, 'reason' => $reason, 'lines' => $norm]);

        return self::run(static function () use ($planId, $key, $reason, $norm, $fp): array {
            $t = Auth::tenantId();
            $plan = self::lockPlan($planId, $t);
            if (self::replay('delivery_rejection_returns', $t, $key, $fp)) {
                return ['lossFactIds' => array_column(Database::select('SELECT id FROM delivery_rejection_returns WHERE tenant_id = :t AND idempotency_key = :k ORDER BY source_id', ['t' => $t, 'k' => $key]), 'id'), 'replayed' => true];
            }
            DeliveryReturnService::assertWritesAllowed(false);
            self::assertCompleted($plan, 'A loss can be approved once the trip is completed.');
            self::assertNotSignedOff($plan);
            $shortages = [];
            foreach ($norm as $n) {
                $sh = Database::selectOne('SELECT * FROM trip_return_shortages WHERE id = :id AND tenant_id = :t AND vehicle_plan_id = :p', ['id' => $n['shortageId'], 't' => $t, 'p' => $planId]);
                if ($sh === null) {
                    throw HttpException::notFound('Shortage');
                }
                $shortages[] = $sh;
            }
            if (count(array_unique(array_column($shortages, 'source_id'))) !== count($shortages)) {
                throw HttpException::validation(['lines' => ['Approve one shortage per line in one request.']]);
            }
            self::lockOrders($t, array_column($shortages, 'order_id'));
            $ids = [];
            foreach ($norm as $i => $n) {
                $sh = $shortages[$i];
                Database::selectOne('SELECT id FROM trip_return_shortages WHERE id = :id FOR UPDATE', ['id' => $sh['id']]);
                $s = self::resolveSource($t, $sh['source_type'], $sh['source_id'], $planId);
                $st = self::sourceState($t, $s);
                $open = self::shortageOpen($t, $sh);
                $limit = Money::compare($open, $st['missing']) < 0 ? $open : $st['missing'];
                if (Money::compare($limit, '0') <= 0) {
                    throw HttpException::businessRule('lines', $s['product_name'] . ' on ' . $s['order_number'] . ': nothing of this shortage is still missing (received, approved or withdrawn).');
                }
                if (Money::compare($n['qty'], $limit) > 0) {
                    throw HttpException::businessRule('lines', $s['product_name'] . ' on ' . $s['order_number'] . ': only ' . Money::weight($limit) . ' ' . $s['unit_code'] . ' of this shortage are still missing.');
                }
                self::assertPrecision([$n['qty']], $st['decimals'], $limit, $st['historyFractional'], $s);
                $id = Uuid::v4();
                Database::insert('delivery_rejection_returns', [
                    'id' => $id, 'tenant_id' => $t, 'order_id' => $s['order_id'], 'order_item_id' => $s['order_item_id'],
                    'delivery_event_item_id' => $s['source_type'] === 'ATTEMPT_LINE' ? $s['source_id'] : null,
                    'trip_return_expectation_id' => $s['source_type'] === 'EXPECTATION' ? $s['source_id'] : null,
                    'source_id' => $s['source_id'], 'product_id' => $s['product_id'], 'returned_qty' => $n['qty'], 'disposition' => 'WRITTEN_OFF',
                    'reason' => $reason, 'actor_user_id' => Auth::id(), 'receiving_godown_id' => null, 'receipt_batch_id' => null,
                    'shortage_id' => $sh['id'], 'stock_movement_id' => null, 'pending_before' => $st['notBack'],
                    'pending_after' => Money::sub($st['notBack'], $n['qty']), 'idempotency_key' => $key, 'request_fingerprint' => $fp,
                ]);
                self::refreshReturnStatus($t, $s);
                Audit::record('trip_loss_approved', 'order', $s['order_id'], 'Loss approved on ' . $s['order_number'] . ' (' . $plan['plan_number'] . ') — quantities only, no stock or money change',
                    ['lossFactId' => $id, 'shortageId' => $sh['id'], 'qty' => $n['qty'], 'approvalReason' => $reason,
                     'declaredBy' => $sh['declared_by_user_id'], 'adminReason' => $sh['admin_reason'], 'driverExplanation' => $sh['driver_explanation']]);
                $ids[] = $id;
            }

            return ['lossFactIds' => $ids, 'replayed' => false];
        });
    }

    // =================================================================================================================
    // Damaged decision — Dispose (no stock) / Return to saleable stock after inspection (+stock once); splits allowed
    // =================================================================================================================

    /** Payload: {idempotencyKey, reason, inspectionNote, lines:[{refType: RECEIPT|RECOVERY, refId, disposeQty, restockQty}]} */
    public static function decideDamaged(string $planId, array $payload): array
    {
        $key = self::key($payload);
        $reason = self::text($payload['reason'] ?? null, 'reason', 'Give the reason for the decision (at least 10 characters).', 10);
        $note = is_string($payload['inspectionNote'] ?? null) ? trim($payload['inspectionNote']) : '';
        if (mb_strlen($note) > 500) {
            throw HttpException::validation(['inspectionNote' => ['At most 500 characters.']]);
        }
        $lines = self::list($payload['lines'] ?? null, 'lines', 'Enter a decision for at least one damaged line.');
        $norm = [];
        foreach ($lines as $l) {
            $type = $l['refType'] ?? null;
            $id = is_string($l['refId'] ?? null) ? trim($l['refId']) : '';
            if (!in_array($type, ['RECEIPT', 'RECOVERY'], true) || $id === '') {
                throw HttpException::validation(['lines' => ['Each line needs a refType (RECEIPT or RECOVERY) and a refId.']]);
            }
            $d = self::qty($l['disposeQty'] ?? 0, 'lines', true);
            $r = self::qty($l['restockQty'] ?? 0, 'lines', true);
            if (Money::isZero($d) && Money::isZero($r)) {
                continue;
            }
            if (isset($norm[$id])) {
                throw HttpException::validation(['lines' => ['A damaged line is listed twice.']]);
            }
            $norm[$id] = ['refType' => $type, 'refId' => $id, 'disposeQty' => $d, 'restockQty' => $r];
        }
        if ($norm === []) {
            throw HttpException::validation(['lines' => ['Enter a quantity to dispose or to return to stock.']]);
        }
        ksort($norm);
        $norm = array_values($norm);
        $restocks = array_filter($norm, static fn (array $n): bool => !Money::isZero($n['restockQty'])) !== [];
        if ($restocks && $note === '') {
            throw HttpException::validation(['inspectionNote' => ['Record what was inspected for the quantity returned to saleable stock.']]);
        }
        $fp = self::fingerprint(['action' => 'damaged-decision', 'planId' => $planId, 'reason' => $reason, 'inspectionNote' => $note, 'lines' => $norm]);

        return self::run(static function () use ($planId, $key, $reason, $note, $norm, $restocks, $fp): array {
            $t = Auth::tenantId();
            $plan = self::lockPlan($planId, $t);
            if (self::replay('damaged_goods_decisions', $t, $key, $fp)) {
                return ['decisionIds' => array_column(Database::select('SELECT id FROM damaged_goods_decisions WHERE tenant_id = :t AND idempotency_key = :k ORDER BY damaged_ref, decision', ['t' => $t, 'k' => $key]), 'id'), 'replayed' => true];
            }
            DeliveryReturnService::assertWritesAllowed($restocks);
            self::assertNotSignedOff($plan);
            $refs = [];
            foreach ($norm as $n) {
                $refs[] = self::resolveDamagedRef($t, $n['refType'], $n['refId'], $planId);
            }
            self::lockOrders($t, array_column($refs, 'order_id'));
            $ids = [];
            foreach ($norm as $i => $n) {
                $ref = self::lockDamagedRef($t, $refs[$i]);
                $undecided = Money::sub($ref['qty'], self::decidedQty($t, $ref['id']));
                $total = Money::add($n['disposeQty'], $n['restockQty']);
                if (Money::compare($total, $undecided) > 0) {
                    throw HttpException::businessRule('lines', $ref['product_name'] . ': only ' . Money::weight($undecided) . ' ' . $ref['unit_code'] . ' of these damaged goods await a decision.');
                }
                self::assertPrecision(array_values(array_filter([$n['disposeQty'], $n['restockQty']], static fn (string $q): bool => !Money::isZero($q))),
                    $ref['decimals'], $undecided, $ref['historyFractional'], $ref);
                foreach (['DISPOSED' => $n['disposeQty'], 'RESTOCKED_AFTER_INSPECTION' => $n['restockQty']] as $decision => $q) {
                    if (Money::isZero($q)) {
                        continue;
                    }
                    $movementId = null;
                    if ($decision === 'RESTOCKED_AFTER_INSPECTION') {
                        $movementId = Stock::increase($t, $ref['product_id'], $q, 'REJECTED_RETURN', $ref['order_id'], $ref['order_number'],
                            'Damaged goods returned to saleable stock after inspection (' . $plan['plan_number'] . ')')['movementId'];
                    }
                    $id = Uuid::v4();
                    Database::insert('damaged_goods_decisions', [
                        'id' => $id, 'tenant_id' => $t, 'vehicle_plan_id' => $planId, 'order_id' => $ref['order_id'], 'product_id' => $ref['product_id'],
                        'damaged_fact_id' => $ref['type'] === 'RECEIPT' ? $ref['id'] : null, 'recovery_id' => $ref['type'] === 'RECOVERY' ? $ref['id'] : null,
                        'damaged_ref' => $ref['id'], 'decision' => $decision, 'qty' => $q, 'reason' => $reason,
                        'inspection_note' => $decision === 'RESTOCKED_AFTER_INSPECTION' ? $note : ($note !== '' ? $note : null),
                        'stock_movement_id' => $movementId, 'actor_user_id' => Auth::id(), 'idempotency_key' => $key, 'request_fingerprint' => $fp,
                    ]);
                    $ids[] = $id;
                    Audit::record('trip_damage_decided', 'order', $ref['order_id'], ($decision === 'DISPOSED' ? 'Damaged goods disposed' : 'Damaged goods returned to stock after inspection') . ' (' . $plan['plan_number'] . ')',
                        ['decisionId' => $id, 'damagedRef' => $ref['id'], 'refType' => $ref['type'], 'decision' => $decision, 'qty' => $q, 'reason' => $reason,
                         'inspectionNote' => $note, 'stockMovementId' => $movementId]);
                }
            }

            return ['decisionIds' => $ids, 'replayed' => false];
        });
    }

    // =================================================================================================================
    // Linked loss recovery — goods found after an approved loss (or a historical write-off); the loss stays as recorded
    // =================================================================================================================

    /** Payload: {idempotencyKey, lossFactId, saleableQty, damagedQty, reason, receivingGodownId?} */
    public static function recoverLoss(string $planId, array $payload): array
    {
        $key = self::key($payload);
        $lossId = is_string($payload['lossFactId'] ?? null) ? trim($payload['lossFactId']) : '';
        if ($lossId === '') {
            throw HttpException::validation(['lossFactId' => ['Choose the loss the goods belong to.']]);
        }
        $s = self::qty($payload['saleableQty'] ?? 0, 'saleableQty', true);
        $d = self::qty($payload['damagedQty'] ?? 0, 'damagedQty', true);
        if (Money::isZero($s) && Money::isZero($d)) {
            throw HttpException::validation(['saleableQty' => ['Enter the recovered quantity (saleable and/or damaged).']]);
        }
        $reason = self::text($payload['reason'] ?? null, 'reason', 'Give the reason / where the goods were found (at least 10 characters).', 10);
        $godown = is_string($payload['receivingGodownId'] ?? null) && trim($payload['receivingGodownId']) !== '' ? trim($payload['receivingGodownId']) : null;
        $fp = self::fingerprint(['action' => 'loss-recovery', 'planId' => $planId, 'lossFactId' => $lossId, 'saleableQty' => $s, 'damagedQty' => $d, 'reason' => $reason, 'receivingGodownId' => $godown]);

        return self::run(static function () use ($planId, $key, $lossId, $s, $d, $reason, $godown, $fp): array {
            $t = Auth::tenantId();
            $plan = self::lockPlan($planId, $t);
            if (self::replay('trip_loss_recoveries', $t, $key, $fp)) {
                return ['recoveryId' => Database::scalar('SELECT id FROM trip_loss_recoveries WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $t, 'k' => $key]), 'replayed' => true];
            }
            DeliveryReturnService::assertWritesAllowed(true);
            self::assertNotSignedOff($plan);
            $loss = Database::selectOne('SELECT * FROM delivery_rejection_returns WHERE id = :id AND tenant_id = :t', ['id' => $lossId, 't' => $t]);
            if ($loss === null || $loss['disposition'] !== 'WRITTEN_OFF' || $loss['reversed_at'] !== null) {
                throw HttpException::notFound('Approved loss');
            }
            $src = self::resolveSource($t, $loss['delivery_event_item_id'] !== null ? 'ATTEMPT_LINE' : 'EXPECTATION', $loss['source_id'], $planId);
            $orders = self::lockOrders($t, [$src['order_id']]);
            if ($orders[$src['order_id']]['status'] === 'CANCELLED') {
                throw HttpException::conflict('This order was cancelled and its full quantity was already credited back by the cancellation. Nothing can be recovered against it.');
            }
            if ($godown !== null) {
                $ok = Database::scalar('SELECT 1 FROM godowns WHERE id = :g AND tenant_id = :t AND deleted_at IS NULL AND is_active = 1', ['g' => $godown, 't' => $t]);
                if ($ok === null) {
                    throw HttpException::validation(['receivingGodownId' => ['Choose an active godown of this business.']]);
                }
            }
            $loss = Database::selectOne('SELECT * FROM delivery_rejection_returns WHERE id = :id FOR UPDATE', ['id' => $lossId]); // serialises recoveries of this loss
            if ($loss['reversed_at'] !== null) {
                throw HttpException::notFound('Approved loss');
            }
            $recovered = (string) Database::scalar('SELECT COALESCE(SUM(saleable_qty + damaged_qty), 0) FROM trip_loss_recoveries WHERE loss_fact_id = :l AND reversed_at IS NULL', ['l' => $lossId]);
            $u = Money::sub((string) $loss['returned_qty'], $recovered);
            $want = Money::add($s, $d);
            if (Money::compare($want, $u) > 0) {
                throw HttpException::businessRule('saleableQty', 'Only ' . Money::weight($u) . ' ' . $src['unit_code'] . ' of this loss are not yet recovered.');
            }
            $hist = !self::fits((string) $loss['returned_qty'], $src['decimals']) || !self::fits((string) $src['source_qty'], $src['decimals']);
            self::assertPrecision(array_values(array_filter([$s, $d], static fn (string $q): bool => !Money::isZero($q))), $src['decimals'], $u, $hist, $src);
            $afterRedispatch = (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions WHERE tenant_id = :t AND delivery_rejection_return_id = :l AND reversed_at IS NULL', ['t' => $t, 'l' => $lossId]) > 0;
            $movementId = null;
            if (!Money::isZero($s)) {
                $movementId = Stock::increase($t, $src['product_id'], $s, 'REJECTED_RETURN', $src['order_id'], $src['order_number'],
                    'Recovered after approved loss (' . ($src['plan_number'] ?? 'trip') . ')' . ($afterRedispatch ? ' — after replacement dispatch' : ''))['movementId'];
            }
            $id = Uuid::v4();
            Database::insert('trip_loss_recoveries', [
                'id' => $id, 'tenant_id' => $t, 'loss_fact_id' => $lossId, 'source_id' => $src['source_id'], 'vehicle_plan_id' => $planId,
                'order_id' => $src['order_id'], 'order_item_id' => $src['order_item_id'], 'product_id' => $src['product_id'],
                'saleable_qty' => $s, 'damaged_qty' => $d, 'reason' => $reason, 'receiving_godown_id' => $godown ?? $src['plan_godown_id'],
                'after_redispatch' => $afterRedispatch ? 1 : 0, 'stock_movement_id' => $movementId, 'actor_user_id' => Auth::id(),
                'idempotency_key' => $key, 'request_fingerprint' => $fp,
            ]);
            Audit::record('trip_loss_recovered', 'order', $src['order_id'], 'Goods recovered after loss on ' . $src['order_number'] . ' (' . $plan['plan_number'] . ')',
                ['recoveryId' => $id, 'lossFactId' => $lossId, 'historicalWriteOff' => $loss['shortage_id'] === null, 'saleableQty' => $s, 'damagedQty' => $d,
                 'netUnrecoveredAfter' => Money::sub($u, $want), 'afterRedispatch' => $afterRedispatch, 'stockMovementId' => $movementId, 'reason' => $reason]);

            return ['recoveryId' => $id, 'replayed' => false];
        });
    }

    // =================================================================================================================
    // Corrections — reverse one entry; never delete; refusals explain and change nothing
    // =================================================================================================================

    /** Payload: {idempotencyKey, reason, entryType: RETURN_FACT|DECISION|RECOVERY, entryId} */
    public static function correct(string $planId, array $payload): array
    {
        $key = self::key($payload);
        $reason = self::text($payload['reason'] ?? null, 'reason', 'Give the reason for the correction (at least 10 characters).', 10);
        $type = $payload['entryType'] ?? null;
        $entryId = is_string($payload['entryId'] ?? null) ? trim($payload['entryId']) : '';
        if (!in_array($type, ['RETURN_FACT', 'DECISION', 'RECOVERY'], true) || $entryId === '') {
            throw HttpException::validation(['entryType' => ['Choose the entry to correct.']]);
        }
        $fp = self::fingerprint(['action' => 'correct', 'planId' => $planId, 'entryType' => $type, 'entryId' => $entryId, 'reason' => $reason]);

        return self::run(static function () use ($planId, $key, $reason, $type, $entryId, $fp): array {
            $t = Auth::tenantId();
            $plan = self::lockPlan($planId, $t);
            if (self::replay('trip_reconciliation_corrections', $t, $key, $fp)) {
                return ['corrected' => Database::scalar('SELECT entry_id FROM trip_reconciliation_corrections WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $t, 'k' => $key]), 'replayed' => true];
            }
            self::assertNotSignedOff($plan);
            $e = self::resolveEntry($t, $type, $entryId, $planId);
            $orders = self::lockOrders($t, [$e['order_id']]);
            if ($orders[$e['order_id']]['status'] === 'CANCELLED') {
                throw HttpException::conflict('This order was cancelled; its entries are kept as recorded and cannot be corrected.');
            }
            $row = Database::selectOne('SELECT * FROM `' . $e['table'] . '` WHERE id = :id FOR UPDATE', ['id' => $entryId]);
            if ($row['reversed_at'] !== null) {
                throw HttpException::conflict('This entry was already corrected.');
            }
            $reduce = '0';
            if ($type === 'RETURN_FACT') {
                if ($row['disposition'] === 'WRITTEN_OFF' && $row['shortage_id'] === null) {
                    throw HttpException::conflict('A write-off recorded before P28c is kept as recorded and cannot be corrected here. Goods found later can be recorded as a recovery.');
                }
                if ($row['disposition'] === 'WRITTEN_OFF'
                    && (int) Database::scalar('SELECT COUNT(*) FROM trip_loss_recoveries WHERE loss_fact_id = :l AND reversed_at IS NULL', ['l' => $entryId]) > 0) {
                    throw HttpException::conflict('Goods were recovered against this loss. Correct the recovery first; nothing was changed.');
                }
                if ($row['disposition'] === 'DAMAGED_RECEIVED'
                    && (int) Database::scalar('SELECT COUNT(*) FROM damaged_goods_decisions WHERE damaged_ref = :r AND reversed_at IS NULL', ['r' => $entryId]) > 0) {
                    throw HttpException::conflict('A decision was recorded for these damaged goods. Correct the decision first; nothing was changed.');
                }
                self::assertNotRedispatched($t, $entryId, $e);
                if ($row['disposition'] === 'RESTOCK') {
                    $reduce = (string) $row['returned_qty'];
                }
            } elseif ($type === 'DECISION') {
                if ($row['decision'] === 'RESTOCKED_AFTER_INSPECTION') {
                    $reduce = (string) $row['qty'];
                }
            } else { // RECOVERY
                if (!Money::isZero((string) $row['damaged_qty'])
                    && (int) Database::scalar('SELECT COUNT(*) FROM damaged_goods_decisions WHERE damaged_ref = :r AND reversed_at IS NULL', ['r' => $entryId]) > 0) {
                    throw HttpException::conflict('A decision was recorded for the damaged part of this recovery. Correct the decision first; nothing was changed.');
                }
                $reduce = (string) $row['saleable_qty'];
            }
            DeliveryReturnService::assertWritesAllowed(!Money::isZero($reduce));
            $movementId = null;
            if (!Money::isZero($reduce)) {
                $movementId = self::reduceStockGuarded($t, $e, $reduce, $plan['plan_number']);
            }
            $set = ['reversed_at' => gmdate('Y-m-d H:i:s.v'), 'reversed_by_user_id' => Auth::id(), 'reversal_reason' => $reason];
            if ($movementId !== null) {
                $set['correction_movement_id'] = $movementId;
            }
            Database::update($e['table'], $set, 'id = :id', ['id' => $entryId]);
            if ($type === 'RETURN_FACT') {
                self::refreshReturnStatus($t, self::resolveSource($t, $row['delivery_event_item_id'] !== null ? 'ATTEMPT_LINE' : 'EXPECTATION', $row['source_id'], null));
            }
            Database::insert('trip_reconciliation_corrections', ['id' => Uuid::v4(), 'tenant_id' => $t, 'vehicle_plan_id' => $planId, 'entry_type' => $type,
                'entry_id' => $entryId, 'order_id' => $e['order_id'], 'reason' => $reason, 'stock_reduced_qty' => Money::weight($reduce),
                'correction_movement_id' => $movementId, 'actor_user_id' => Auth::id(), 'idempotency_key' => $key, 'request_fingerprint' => $fp]);
            Audit::record('trip_entry_corrected', 'vehicle_plan', $planId, 'Entry corrected on ' . $e['order_number'] . ' (' . $plan['plan_number'] . ')',
                ['entryType' => $type, 'entryId' => $entryId, 'table' => $e['table'], 'reason' => $reason, 'stockReduced' => $reduce,
                 'correctionMovementId' => $movementId, 'orderId' => $e['order_id']]);

            return ['corrected' => $entryId, 'replayed' => false];
        });
    }

    // =================================================================================================================
    // Sign off (physical stock only) / Reopen
    // =================================================================================================================

    /** Payload: {idempotencyKey, note?, confirm: true} */
    public static function signOff(string $planId, array $payload): array
    {
        $key = self::key($payload);
        $note = is_string($payload['note'] ?? null) ? trim($payload['note']) : '';
        if (mb_strlen($note) > 500) {
            throw HttpException::validation(['note' => ['At most 500 characters.']]);
        }
        self::confirmed($payload, 'Confirm the physical stock reconciliation of this trip.');
        $fp = self::fingerprint(['action' => 'sign-off', 'planId' => $planId, 'note' => $note]);

        return self::run(static function () use ($planId, $key, $note, $fp): array {
            $t = Auth::tenantId();
            $plan = self::lockPlan($planId, $t);
            if (self::replay('trip_reconciliation_signoffs', $t, $key, $fp)) {
                return ['signoffId' => Database::scalar('SELECT id FROM trip_reconciliation_signoffs WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $t, 'k' => $key]), 'replayed' => true];
            }
            DeliveryReturnService::assertWritesAllowed(true); // a pause means "being checked": no sign-off meanwhile
            self::assertCompleted($plan, 'Only a completed trip can be signed off.');
            if ($plan['trip_returns_recorded_at'] === null) {
                throw HttpException::conflict('This is a legacy trip — completed before trip reconciliation. It cannot be signed off.');
            }
            if ($plan['stock_reconciled_at'] !== null) {
                throw HttpException::conflict('This trip is already signed off.');
            }
            $orderIds = array_column(Database::select('SELECT DISTINCT order_id FROM vehicle_plan_orders WHERE tenant_id = :t AND vehicle_plan_id = :p AND removed_at IS NULL', ['t' => $t, 'p' => $planId]), 'order_id');
            self::lockOrders($t, $orderIds);
            $data = TripStockReconciliationService::forPlan($planId);
            $blockers = $data['reconciliation']['signOffBlockers'];
            if ($blockers !== []) {
                throw HttpException::conflict('Not ready to sign off: ' . implode('; ', $blockers) . '.');
            }
            $id = Uuid::v4();
            $factsFp = self::factsFingerprint($t, $planId);
            Database::insert('trip_reconciliation_signoffs', ['id' => $id, 'tenant_id' => $t, 'vehicle_plan_id' => $planId, 'action' => 'SIGN_OFF',
                'note' => $note !== '' ? $note : null, 'actor_user_id' => Auth::id(), 'facts_fingerprint' => $factsFp, 'idempotency_key' => $key, 'request_fingerprint' => $fp]);
            Database::update('vehicle_plans', ['stock_reconciled_at' => gmdate('Y-m-d H:i:s.v'), 'stock_reconciled_by_user_id' => Auth::id()], 'id = :id', ['id' => $planId]);
            Audit::record('trip_stock_reconciled', 'vehicle_plan', $planId, 'Physical stock reconciliation signed off (' . $plan['plan_number'] . ') — physical stock only, not a financial settlement',
                ['signoffId' => $id, 'note' => $note, 'factsFingerprint' => $factsFp]);

            return ['signoffId' => $id, 'replayed' => false];
        });
    }

    /** Payload: {idempotencyKey, reason, confirm: true} */
    public static function reopen(string $planId, array $payload): array
    {
        $key = self::key($payload);
        $reason = self::text($payload['reason'] ?? null, 'reason', 'Give the reason for reopening (at least 10 characters).', 10);
        self::confirmed($payload, 'Confirm reopening this trip\'s physical stock reconciliation.');
        $fp = self::fingerprint(['action' => 'reopen', 'planId' => $planId, 'reason' => $reason]);

        return self::run(static function () use ($planId, $key, $reason, $fp): array {
            $t = Auth::tenantId();
            $plan = self::lockPlan($planId, $t);
            if (self::replay('trip_reconciliation_signoffs', $t, $key, $fp)) {
                return ['signoffId' => Database::scalar('SELECT id FROM trip_reconciliation_signoffs WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $t, 'k' => $key]), 'replayed' => true];
            }
            DeliveryReturnService::assertWritesAllowed(false);
            if ($plan['stock_reconciled_at'] === null) {
                throw HttpException::conflict('This trip is not signed off.');
            }
            $id = Uuid::v4();
            Database::insert('trip_reconciliation_signoffs', ['id' => $id, 'tenant_id' => $t, 'vehicle_plan_id' => $planId, 'action' => 'REOPEN',
                'note' => $reason, 'actor_user_id' => Auth::id(), 'facts_fingerprint' => self::factsFingerprint($t, $planId), 'idempotency_key' => $key, 'request_fingerprint' => $fp]);
            Database::update('vehicle_plans', ['stock_reconciled_at' => null, 'stock_reconciled_by_user_id' => null], 'id = :id', ['id' => $planId]);
            Audit::record('trip_stock_reconciliation_reopened', 'vehicle_plan', $planId, 'Physical stock reconciliation reopened (' . $plan['plan_number'] . ')', ['signoffId' => $id, 'reason' => $reason]);

            return ['signoffId' => $id, 'replayed' => false];
        });
    }

    // =================================================================================================================
    // Shared state (read under the caller's locks)
    // =================================================================================================================

    /**
     * Per return source, under the order lock: not back (O), missing (M = min(open declared, O)), awaiting (O − M),
     * precision info. O uses P28b's authoritative formula (facts; legacy return_status fallback for an attempt line with
     * no fact at all).
     */
    private static function sourceState(string $t, array $s): array
    {
        $facts = Database::select('SELECT returned_qty, disposition, reversed_at FROM delivery_rejection_returns WHERE tenant_id = :t AND source_id = :s FOR UPDATE', ['t' => $t, 's' => $s['source_id']]);
        $active = '0';
        $frac = !self::fits((string) $s['source_qty'], $s['decimals']);
        foreach ($facts as $f) {
            if ($f['reversed_at'] === null) {
                $active = Money::add($active, (string) $f['returned_qty']);
                $frac = $frac || !self::fits((string) $f['returned_qty'], $s['decimals']);
            }
        }
        if ($s['source_type'] === 'EXPECTATION' || $facts !== []) {
            $notBack = Money::sub((string) $s['source_qty'], $active);
        } else {
            $notBack = $s['return_status'] === 'PENDING_RETURN' ? (string) $s['source_qty'] : '0';
        }
        if (Money::compare($notBack, '0') < 0) {
            throw HttpException::conflict('The return history of this line is inconsistent and cannot be safely extended.');
        }
        $open = '0';
        foreach (Database::select('SELECT * FROM trip_return_shortages WHERE tenant_id = :t AND source_id = :s FOR UPDATE', ['t' => $t, 's' => $s['source_id']]) as $sh) {
            $open = Money::add($open, self::shortageOpen($t, $sh));
        }
        $missing = Money::compare($open, $notBack) < 0 ? $open : $notBack;

        return ['notBack' => $notBack, 'missing' => $missing, 'awaiting' => Money::sub($notBack, $missing), 'decimals' => $s['decimals'], 'historyFractional' => $frac];
    }

    /** Open (unapproved, unwithdrawn) declared quantity of one shortage. */
    private static function shortageOpen(string $t, array $sh): string
    {
        $approved = (string) Database::scalar('SELECT COALESCE(SUM(returned_qty), 0) FROM delivery_rejection_returns WHERE tenant_id = :t AND shortage_id = :s AND reversed_at IS NULL', ['t' => $t, 's' => $sh['id']]);
        $withdrawn = (string) Database::scalar('SELECT COALESCE(SUM(qty), 0) FROM trip_shortage_withdrawals WHERE tenant_id = :t AND shortage_id = :s', ['t' => $t, 's' => $sh['id']]);
        $open = Money::sub(Money::sub((string) $sh['declared_qty'], $approved), $withdrawn);

        return Money::compare($open, '0') < 0 ? '0' : $open;
    }

    /** One return source of this tenant (and, when $planId is given, of this trip). */
    private static function resolveSource(string $t, string $type, string $sourceId, ?string $planId): array
    {
        $unit = '(SELECT MIN(u.decimal_places) FROM units u WHERE u.tenant_id = %s AND u.code = oi.unit_code AND u.deleted_at IS NULL)';
        if ($type === 'ATTEMPT_LINE') {
            $s = Database::selectOne("SELECT dei.id AS source_id, 'ATTEMPT_LINE' AS source_type, de.order_id, dei.order_item_id, oi.product_id, oi.product_name, oi.unit_code,
                        dei.rejected_qty AS source_qty, dei.return_status, de.vehicle_plan_id, vp.plan_number, vp.godown_id AS plan_godown_id, o.order_number,
                        " . sprintf($unit, 'de.tenant_id') . " AS decimal_places
                   FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id JOIN order_items oi ON oi.id = dei.order_item_id
                   JOIN orders o ON o.id = de.order_id LEFT JOIN vehicle_plans vp ON vp.id = de.vehicle_plan_id
                  WHERE de.tenant_id = :t AND dei.id = :id AND dei.rejected_qty > 0", ['t' => $t, 'id' => $sourceId]);
        } else {
            $s = Database::selectOne("SELECT tre.id AS source_id, 'EXPECTATION' AS source_type, tre.order_id, tre.order_item_id, tre.product_id, oi.product_name, oi.unit_code,
                        tre.expected_qty AS source_qty, NULL AS return_status, tre.vehicle_plan_id, vp.plan_number, vp.godown_id AS plan_godown_id, o.order_number,
                        " . sprintf($unit, 'tre.tenant_id') . " AS decimal_places
                   FROM trip_return_expectations tre JOIN order_items oi ON oi.id = tre.order_item_id JOIN orders o ON o.id = tre.order_id
                   JOIN vehicle_plans vp ON vp.id = tre.vehicle_plan_id
                  WHERE tre.tenant_id = :t AND tre.id = :id", ['t' => $t, 'id' => $sourceId]);
        }
        if ($s === null || ($planId !== null && $s['vehicle_plan_id'] !== $planId)) {
            throw HttpException::validation(['lines' => ['This line does not belong to this trip, or it has no recorded pending-return quantity.']]);
        }
        $s['decimals'] = $s['decimal_places'] === null ? 3 : max(0, min(3, (int) $s['decimal_places']));

        return $s;
    }

    /** A damaged quantity held outside stock: a DAMAGED_RECEIVED fact or the damaged part of a linked recovery. */
    private static function resolveDamagedRef(string $t, string $type, string $id, string $planId): array
    {
        if ($type === 'RECEIPT') {
            $f = Database::selectOne("SELECT * FROM delivery_rejection_returns WHERE id = :id AND tenant_id = :t AND disposition = 'DAMAGED_RECEIVED' AND reversed_at IS NULL", ['id' => $id, 't' => $t]);
            if ($f === null) {
                throw HttpException::notFound('Damaged goods');
            }
            $src = self::resolveSource($t, $f['delivery_event_item_id'] !== null ? 'ATTEMPT_LINE' : 'EXPECTATION', $f['source_id'], $planId);
            $qty = (string) $f['returned_qty'];
        } else {
            $r = Database::selectOne('SELECT * FROM trip_loss_recoveries WHERE id = :id AND tenant_id = :t AND reversed_at IS NULL AND damaged_qty > 0', ['id' => $id, 't' => $t]);
            if ($r === null || $r['vehicle_plan_id'] !== $planId) {
                throw HttpException::notFound('Damaged goods');
            }
            $src = self::resolveSource($t, (int) Database::scalar('SELECT COUNT(*) FROM delivery_event_items WHERE id = :s', ['s' => $r['source_id']]) > 0 ? 'ATTEMPT_LINE' : 'EXPECTATION', $r['source_id'], $planId);
            $qty = (string) $r['damaged_qty'];
        }

        return ['type' => $type, 'id' => $id, 'qty' => $qty, 'order_id' => $src['order_id'], 'order_number' => $src['order_number'], 'product_id' => $src['product_id'],
            'product_name' => $src['product_name'], 'unit_code' => $src['unit_code'], 'decimals' => $src['decimals'],
            'historyFractional' => !self::fits($qty, $src['decimals'])];
    }

    private static function lockDamagedRef(string $t, array $ref): array
    {
        $table = $ref['type'] === 'RECEIPT' ? 'delivery_rejection_returns' : 'trip_loss_recoveries';
        $row = Database::selectOne('SELECT reversed_at FROM `' . $table . '` WHERE id = :id FOR UPDATE', ['id' => $ref['id']]);
        if ($row === null || $row['reversed_at'] !== null) {
            throw HttpException::notFound('Damaged goods');
        }

        return $ref;
    }

    private static function decidedQty(string $t, string $ref): string
    {
        return (string) Database::scalar('SELECT COALESCE(SUM(qty), 0) FROM damaged_goods_decisions WHERE tenant_id = :t AND damaged_ref = :r AND reversed_at IS NULL', ['t' => $t, 'r' => $ref]);
    }

    /** An entry to correct, with its order, product and trip; the trip must be this one. */
    private static function resolveEntry(string $t, string $type, string $id, string $planId): array
    {
        if ($type === 'RETURN_FACT') {
            $f = Database::selectOne('SELECT * FROM delivery_rejection_returns WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $t]);
            if ($f === null) {
                throw HttpException::notFound('Entry');
            }
            $src = self::resolveSource($t, $f['delivery_event_item_id'] !== null ? 'ATTEMPT_LINE' : 'EXPECTATION', $f['source_id'], $planId);
            $table = 'delivery_rejection_returns';
        } elseif ($type === 'DECISION') {
            $d = Database::selectOne('SELECT * FROM damaged_goods_decisions WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $t]);
            if ($d === null || $d['vehicle_plan_id'] !== $planId) {
                throw HttpException::notFound('Entry');
            }
            $src = ['order_id' => $d['order_id'], 'product_id' => $d['product_id'], 'vehicle_plan_id' => $planId,
                'order_number' => (string) Database::scalar('SELECT order_number FROM orders WHERE id = :o', ['o' => $d['order_id']])];
            $table = 'damaged_goods_decisions';
        } else {
            $r = Database::selectOne('SELECT * FROM trip_loss_recoveries WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $t]);
            if ($r === null || $r['vehicle_plan_id'] !== $planId) {
                throw HttpException::notFound('Entry');
            }
            $src = ['order_id' => $r['order_id'], 'product_id' => $r['product_id'], 'vehicle_plan_id' => $planId,
                'order_number' => (string) Database::scalar('SELECT order_number FROM orders WHERE id = :o', ['o' => $r['order_id']])];
            $table = 'trip_loss_recoveries';
        }

        return $src + ['table' => $table];
    }

    /** Redispatch guard: the goods went out again (active allocation) or the order is spoken for by a later trip. */
    private static function assertNotRedispatched(string $t, string $factId, array $e): void
    {
        $alloc = (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions WHERE tenant_id = :t AND delivery_rejection_return_id = :f AND reversed_at IS NULL', ['t' => $t, 'f' => $factId]);
        $later = Database::selectOne("SELECT vp.plan_number FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = :t AND vpo.order_id = :o AND vpo.removed_at IS NULL AND vp.id <> :p AND vp.deleted_at IS NULL
                AND vp.status IN ('DRAFT','PLANNED','DISPATCHED') LIMIT 1", ['t' => $t, 'o' => $e['order_id'], 'p' => $e['vehicle_plan_id']]);
        if ($alloc > 0 || $later !== null) {
            throw HttpException::conflict('These goods are allocated to ' . ($later !== null ? 'trip ' . $later['plan_number'] : 'a later trip')
                . ' and cannot be corrected here. Nothing was changed.');
        }
    }

    /**
     * D-2 — a stock-reducing correction never consumes stock committed to open orders: the product row is locked (the
     * lock order acceptance and dispatch take), then Stock::availableFor (stock − PENDING/APPROVED/PACKED quantities) must
     * cover the reversal; Stock::decrease() then applies it atomically.
     */
    private static function reduceStockGuarded(string $t, array $e, string $qty, string $planNumber): string
    {
        $p = Database::selectOne('SELECT id, name, stock_qty FROM products WHERE id = :id AND tenant_id = :t FOR UPDATE', ['id' => $e['product_id'], 't' => $t]);
        $available = Stock::availableFor($e['product_id'], $t);
        if (Money::compare($available, $qty) < 0 || Money::compare((string) $p['stock_qty'], $qty) < 0) {
            throw HttpException::conflict('Reversing ' . Money::weight($qty) . ' of "' . $p['name'] . '" would use stock promised to open orders or already used (available '
                . Money::weight($available) . ', in stock ' . Money::weight((string) $p['stock_qty']) . '). Nothing was changed.');
        }

        return Stock::decrease($t, $e['product_id'], $qty, 'RETURN_CORRECTION', $e['order_id'], $e['order_number'], 'Correction of a trip reconciliation entry (' . $planNumber . ')')['movementId'];
    }

    /** delivery_event_items.return_status display cache (never authority), as P28b's core keeps it. */
    private static function refreshReturnStatus(string $t, array $s): void
    {
        if ($s['source_type'] !== 'ATTEMPT_LINE') {
            return;
        }
        $active = '0';
        $back = false;
        foreach (Database::select('SELECT returned_qty, disposition FROM delivery_rejection_returns WHERE tenant_id = :t AND source_id = :s AND reversed_at IS NULL', ['t' => $t, 's' => $s['source_id']]) as $f) {
            $active = Money::add($active, (string) $f['returned_qty']);
            $back = $back || $f['disposition'] !== 'WRITTEN_OFF';
        }
        $pending = Money::sub((string) $s['source_qty'], $active);
        $status = Money::compare($pending, '0') > 0 ? 'PENDING_RETURN' : ($back ? 'RETURN_CONFIRMED' : 'WRITTEN_OFF');
        Database::update('delivery_event_items', ['return_status' => $status], 'id = :id', ['id' => $s['source_id']]);
    }

    /** sha256 over every return fact, decision, recovery, shortage and withdrawal of this trip's sources. */
    private static function factsFingerprint(string $t, string $planId): string
    {
        $src = "SELECT dei.id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.tenant_id = :t1 AND de.vehicle_plan_id = :p1
                UNION SELECT tre.id FROM trip_return_expectations tre WHERE tre.tenant_id = :t2 AND tre.vehicle_plan_id = :p2";
        $b = ['t1' => $t, 'p1' => $planId, 't2' => $t, 'p2' => $planId];
        $parts = [
            Database::select("SELECT id, returned_qty, disposition, reversed_at FROM delivery_rejection_returns WHERE source_id IN ($src) ORDER BY id", $b),
            Database::select('SELECT id, qty, decision, reversed_at FROM damaged_goods_decisions WHERE tenant_id = :t AND vehicle_plan_id = :p ORDER BY id', ['t' => $t, 'p' => $planId]),
            Database::select('SELECT id, saleable_qty, damaged_qty, reversed_at FROM trip_loss_recoveries WHERE tenant_id = :t AND vehicle_plan_id = :p ORDER BY id', ['t' => $t, 'p' => $planId]),
            Database::select('SELECT id, declared_qty FROM trip_return_shortages WHERE tenant_id = :t AND vehicle_plan_id = :p ORDER BY id', ['t' => $t, 'p' => $planId]),
            Database::select('SELECT w.id, w.qty FROM trip_shortage_withdrawals w JOIN trip_return_shortages s ON s.id = w.shortage_id WHERE s.tenant_id = :t AND s.vehicle_plan_id = :p ORDER BY w.id', ['t' => $t, 'p' => $planId]),
        ];

        return hash('sha256', (string) json_encode($parts));
    }

    // =================================================================================================================
    // Small helpers
    // =================================================================================================================

    private static function lockPlan(string $planId, string $t): array
    {
        $plan = Database::lockRow('vehicle_plans', $planId, $t);
        if ($plan === null || $plan['deleted_at'] !== null) {
            throw HttpException::notFound('Vehicle plan');
        }

        return $plan;
    }

    /** @param list<string> $ids @return array<string,array<string,mixed>> */
    private static function lockOrders(string $t, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);
        $out = [];
        foreach ($ids as $id) {
            $o = Database::lockRow('orders', $id, $t);
            if ($o === null || $o['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }
            $out[$id] = $o;
        }

        return $out;
    }

    private static function assertCompleted(array $plan, string $msg): void
    {
        if ($plan['status'] !== 'COMPLETED') {
            throw HttpException::conflict($msg);
        }
    }

    private static function assertNotSignedOff(array $plan): void
    {
        if (($plan['stock_reconciled_at'] ?? null) !== null) {
            throw HttpException::conflict('Trip ' . $plan['plan_number'] . ' is signed off. Reopen the reconciliation first; nothing was changed.');
        }
    }

    /**
     * Whole-unit rule with P28b's exact-remainder exception: an entry finer than the unit is accepted only when this
     * same source's history is fractional, the request resolves exactly the remaining quantity, with at most one such entry.
     *
     * @param list<string> $entries
     */
    private static function assertPrecision(array $entries, int $decimals, string $remaining, bool $historyFractional, array $s): void
    {
        $off = array_filter($entries, static fn (string $q): bool => !self::fits($q, $decimals));
        if ($off === []) {
            return;
        }
        $total = array_reduce($entries, static fn (string $c, string $q): string => Money::add($c, $q), '0');
        if ($historyFractional && !self::fits($remaining, $decimals) && count($off) === 1 && Money::compare($total, $remaining) === 0) {
            return;
        }
        throw HttpException::validation(['lines' => [($s['product_name'] ?? 'This product') . ' is counted in ' . ($s['unit_code'] ?? '')
            . ($decimals === 0 ? ' — whole numbers only.' : ' — at most ' . $decimals . ' decimal places.')]]);
    }

    private static function fits(string $qty, int $decimals): bool
    {
        $qty = trim($qty);
        if (!str_contains($qty, '.')) {
            return true;
        }

        return strlen(rtrim(substr($qty, strpos($qty, '.') + 1), '0')) <= $decimals;
    }

    private static function key(array $p): string
    {
        $k = is_string($p['idempotencyKey'] ?? null) ? trim($p['idempotencyKey']) : '';
        if ($k === '' || strlen($k) > 36) {
            throw HttpException::validation(['idempotencyKey' => ['A request key is required.']]);
        }

        return $k;
    }

    private static function qty(mixed $raw, string $field, bool $allowZero = false): string
    {
        if ($raw === '' || $raw === null) {
            $raw = 0;
        }
        if (!is_numeric($raw) || (float) $raw < 0) {
            throw HttpException::validation([$field => ['Quantities must be numbers of 0 or more.']]);
        }
        $q = Money::weight((string) $raw);
        if (!$allowZero && Money::isZero($q)) {
            throw HttpException::validation([$field => ['Enter a quantity greater than zero.']]);
        }

        return $q;
    }

    private static function text(mixed $raw, string $field, string $msg, int $min): string
    {
        $v = is_string($raw) ? trim($raw) : '';
        if (mb_strlen($v) < $min) {
            throw HttpException::validation([$field => [$msg]]);
        }
        if (mb_strlen($v) > 500) {
            throw HttpException::validation([$field => ['At most 500 characters.']]);
        }

        return $v;
    }

    private static function list(mixed $v, string $field, string $msg): array
    {
        if (!is_array($v) || $v === [] || array_filter($v, static fn ($l): bool => !is_array($l)) !== []) {
            throw HttpException::validation([$field => [$msg]]);
        }

        return array_values($v);
    }

    private static function confirmed(array $p, string $msg): void
    {
        if (($p['confirm'] ?? null) !== true) {
            throw HttpException::validation(['confirm' => [$msg]]);
        }
    }

    private static function fingerprint(array $payload): string
    {
        ksort($payload);

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** True = exact replay. 409 on a reused key with different content. */
    private static function replay(string $table, string $t, string $key, string $fp): bool
    {
        $rows = Database::select('SELECT DISTINCT request_fingerprint FROM `' . $table . '` WHERE tenant_id = :t AND idempotency_key = :k', ['t' => $t, 'k' => $key]);
        if ($rows === []) {
            return false;
        }
        if (count($rows) > 1 || !hash_equals((string) $rows[0]['request_fingerprint'], $fp)) {
            throw HttpException::conflict('This idempotency key was already used for a different request.');
        }

        return true;
    }

    /** Whole-transaction retry on deadlock / lock wait / a simultaneous same-key insert (then the replay answers). */
    private static function run(callable $work): array
    {
        for ($i = 1; $i <= self::MAX_ATTEMPTS; $i++) {
            try {
                return Database::transaction($work);
            } catch (\PDOException $e) {
                $code = $e->errorInfo[1] ?? null;
                $transient = $e->getCode() === '40001' || $code === 1213 || $code === 1205 || $code === 1062;
                if (!$transient || $i === self::MAX_ATTEMPTS) {
                    throw $e;
                }
                usleep(50_000 * $i);
            }
        }

        throw HttpException::conflict('Could not record this because of a temporary database conflict. Please try again.');
    }
}
