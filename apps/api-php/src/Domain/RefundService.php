<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Clock;
use App\Support\Money;
use App\Support\Uuid;

/**
 * 2026-09-25 refund register (owner policy: minimal in-system record of a
 * COMPLETED, EXTERNAL cash/bank payout; no payment gateway, no automated
 * transfer, no reversal of the original payment receipt).
 *
 * `refunds` is the source of truth for money paid back, exactly the same
 * relationship PaymentService's own doc comment establishes for `payments`
 * and money received — this class writes only `refunds` + `audit_logs`,
 * never `payments`, `orders.paid_amount`, `credit_notes`, or
 * `retailers.outstanding_amount`. The one shared calculation both this
 * class and CreditNoteService's read screen depend on lives in
 * OrderFinancialPosition, never duplicated here.
 *
 * SUPER_ADMIN only, enforced at the route AND re-checked in
 * RefundController — matching PaymentService::reverse()'s own stated
 * reasoning for the same double gate on a financial-adjustment write.
 */
final class RefundService
{
    public const METHODS = ['CASH', 'BANK_TRANSFER'];

    /**
     * Record a completed external payout. Idempotent (checked before any
     * recalculation, exactly like PaymentService::create()); the available
     * refund amount is recalculated INSIDE the transaction, under the same
     * order row lock every other financial write on this order already
     * takes — two concurrent recordings (or a double-click) cannot both
     * see the same "due so far" and both pass the excessive-amount check.
     *
     * 2026-09-26: the payout reference is REQUIRED for both methods (cash-
     * voucher number / bank transaction reference) and is never generated
     * here; it is normalized, and one real payout can be counted only once
     * per tenant — checked here for a clear message, and enforced by the
     * uq_refunds_active_payout key for the concurrent cross-order case.
     *
     * @param array{amount:string,payoutDate:string,method:string,reference:?string,notes:?string,creditNoteId:?string,idempotencyKey:string} $data
     * @return array<string,mixed>
     */
    public static function recordCompletedRefund(string $orderId, array $data): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($orderId, $tenantId, $data): array {
            $order = Database::lockRow('orders', $orderId, $tenantId);

            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }

            $fingerprint = self::fingerprint($orderId, $data);

            // Idempotency FIRST — see PaymentService::create()'s own comment
            // for why: validating a retry against a due-amount that already
            // reflects that retry's own earlier successful attempt would
            // double-count it and reject a safe replay as "excessive".
            $existing = self::findByKey($tenantId, (string) $data['idempotencyKey']);
            if ($existing !== null) {
                return self::replayOrRefuse($existing, $orderId, $fingerprint);
            }

            $amount = Money::money($data['amount']);
            if (Money::compare($amount, '0') <= 0) {
                throw HttpException::businessRule('amount', 'Amount must be greater than zero.');
            }

            $method = $data['method'];
            if (!in_array($method, self::METHODS, true)) {
                throw HttpException::businessRule('method', 'Refunds can only be recorded as CASH or BANK_TRANSFER.');
            }

            $reference = self::normalizeReference($data['reference'] ?? null);
            if ($reference === '') {
                throw HttpException::businessRule('reference', $method === 'CASH'
                    ? 'The cash-voucher number of the actual payout is required.'
                    : 'The bank transaction reference (UTR) of the actual payout is required.');
            }

            $payoutDateInput = (string) $data['payoutDate'];
            $payoutDate = substr($payoutDateInput, 0, 10);
            if (strtotime($payoutDateInput) === false) {
                throw HttpException::businessRule('payoutDate', 'Enter a valid payout date.');
            }
            if ($payoutDate > Clock::businessDate()) {
                throw HttpException::businessRule('payoutDate', 'Payout date cannot be in the future.');
            }

            $invoice = Database::selectOne(
                'SELECT total_amount FROM invoices WHERE order_id = :o AND tenant_id = :t',
                ['o' => $orderId, 't' => $tenantId]
            );
            if ($invoice === null) {
                throw HttpException::businessRule('orderId', 'No invoice exists for this order — there is nothing to refund against.');
            }

            $activeCreditNoteAmount = (string) (Database::scalar(
                "SELECT COALESCE(SUM(total_amount), 0) FROM credit_notes
                  WHERE tenant_id = :t AND order_id = :o AND status = 'ISSUED'",
                ['t' => $tenantId, 'o' => $orderId]
            ) ?? '0');

            // Recalculated fresh, inside the lock — never trusted from an
            // earlier read (e.g. the screen the admin is looking at, which
            // may be stale by the time they click Save).
            $position = OrderFinancialPosition::computeExact(
                $tenantId, $orderId, (string) $invoice['total_amount'], $activeCreditNoteAmount
            );
            $refundDue = $position['refundDueAmount'];

            if (Money::compare($refundDue, '0') <= 0) {
                throw HttpException::businessRule('amount', 'No refund is due on this order — nothing to record.');
            }
            if (Money::compare($amount, $refundDue) > 0) {
                throw HttpException::conflict(
                    'This refund of ' . Money::money($amount) . ' would exceed the remaining refund due of '
                    . Money::money($refundDue) . '.'
                );
            }

            // One real payout is counted once, tenant-wide: the same voucher/
            // transaction reference already counted anywhere (this order or
            // another) is a double entry. Separate partial payouts carry their
            // own references. A corrected row no longer counts, so correcting
            // a record keeps its genuine reference.
            self::refuseDuplicatePayout($tenantId, $method, $reference);

            $creditNoteId = self::resolveCreditNoteId($tenantId, $orderId, $data['creditNoteId'] ?? null);

            $id = Uuid::v4();

            try {
                Database::insert('refunds', [
                    'id' => $id,
                    'tenant_id' => $tenantId,
                    'order_id' => $orderId,
                    'retailer_id' => $order['retailer_id'],
                    'credit_note_id' => $creditNoteId,
                    'amount' => $amount,
                    'payout_date' => $payoutDate,
                    'method' => $method,
                    'reference' => $reference,
                    'notes' => self::normalizeNotes($data['notes'] ?? null),
                    'recorded_by_id' => Auth::id(),
                    'recorded_at' => Clock::utc(),
                    'idempotency_key' => $data['idempotencyKey'],
                    'request_fingerprint' => $fingerprint,
                    'created_at' => Clock::utc(),
                ]);
            } catch (\PDOException $e) {
                // Only reachable when a concurrent request on ANOTHER order (a
                // different lock) committed first with the same key or payout.
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
                $winner = self::findByKey($tenantId, (string) $data['idempotencyKey']);
                if ($winner !== null) {
                    return self::replayOrRefuse($winner, $orderId, $fingerprint);
                }
                self::refuseDuplicatePayout($tenantId, $method, $reference);
                throw $e;
            }

            // Money paid back changes the settlement status (e.g. REFUND_DUE → PAID); refresh the cached
            // orders.payment_status under the order lock already held. orders.paid_amount is unchanged.
            PaymentService::refreshPaymentState($tenantId, $order);

            Audit::record('recorded', 'refund', $id, sprintf(
                'Recorded a completed %s refund of %s for order %s (reference %s)',
                $method, $amount, $order['order_number'], $reference
            ));

            return self::find($id, $tenantId);
        });
    }

    /**
     * The narrow, audited correction mechanism — a recording mistake, never
     * a claim that money moved again. Marks the original row corrected
     * (never edited, never deleted) and, only if a replacement is supplied,
     * writes ONE new row with the right figures, linked back via
     * `supersedes_refund_id`. A void-only correction (no replacement)
     * writes nothing new.
     *
     * @param array{amount:string,payoutDate:string,method:string,reference:?string,notes:?string,creditNoteId:?string,idempotencyKey:string}|null $replacement
     * @return array{corrected:array<string,mixed>,replacement:?array<string,mixed>}
     */
    public static function correctRefund(string $refundId, string $correctionReason, ?array $replacement, ?string $orderId = null): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($refundId, $tenantId, $correctionReason, $replacement, $orderId): array {
            // Unlocked lookup only to learn which order to lock; everything is
            // re-read under lock below. The ORDER row is locked first — the
            // same lock order recordCompletedRefund() and every payment write
            // take — so a correction and a new recording on one order serialize
            // on a single lock and can never deadlock against each other.
            $owner = Database::selectOne(
                'SELECT order_id FROM refunds WHERE id = :id AND tenant_id = :t',
                ['id' => $refundId, 't' => $tenantId]
            );
            // A refund addressed through the wrong order's URL is treated as not
            // found, never corrected under an order it does not belong to.
            if ($owner === null || ($orderId !== null && (string) $owner['order_id'] !== $orderId)) {
                throw HttpException::notFound('Refund');
            }

            $order = Database::lockRow('orders', (string) $owner['order_id'], $tenantId);
            if ($order === null) {
                throw HttpException::notFound('Order');
            }

            $refund = Database::selectOne(
                'SELECT * FROM refunds WHERE id = :id AND tenant_id = :t FOR UPDATE',
                ['id' => $refundId, 't' => $tenantId]
            );
            if ($refund === null) {
                throw HttpException::notFound('Refund');
            }
            if ($refund['corrected_at'] !== null) {
                // An exact retry of the correction that already happened (same
                // reason, and the same replacement key+payload — or no
                // replacement on both) returns that result; anything else is a
                // second, different correction and is refused.
                $replay = self::correctionReplay($tenantId, $refund, $correctionReason, $replacement);
                if ($replay !== null) {
                    return $replay;
                }
                throw HttpException::conflict('This refund has already been corrected.');
            }

            // The replacement goes through recordCompletedRefund(), whose
            // idempotency short-circuit would otherwise hand back an EXISTING
            // row for a reused key — and this method would then stamp
            // supersedes_refund_id onto that unrelated row. A replacement
            // must always be a brand-new row.
            if ($replacement !== null) {
                $keyUsed = Database::scalar(
                    'SELECT COUNT(*) FROM refunds WHERE tenant_id = :t AND idempotency_key = :k',
                    ['t' => $tenantId, 'k' => $replacement['idempotencyKey']]
                );
                if ((int) $keyUsed > 0) {
                    throw HttpException::conflict('The replacement needs a new idempotency key — this one was already used.');
                }
            }

            Database::update(
                'refunds',
                [
                    'corrected_at' => Clock::utc(),
                    'corrected_by_id' => Auth::id(),
                    'correction_reason' => $correctionReason,
                ],
                'id = :id AND tenant_id = :t',
                ['id' => $refundId, 't' => $tenantId]
            );

            // A voided record stops counting — the status can move back (e.g. PAID → REFUND_DUE).
            PaymentService::refreshPaymentState($tenantId, $order);

            Audit::record('corrected', 'refund', $refundId, sprintf(
                'Corrected refund of %s for order %s: %s',
                $refund['amount'], $order['order_number'], $correctionReason
            ));

            $replacementRow = null;
            if ($replacement !== null) {
                // Re-run the SAME recording path, now that the mistaken row
                // is excluded from every SUM it feeds — a replacement is
                // never a special case with its own weaker validation.
                $replacementRow = self::recordCompletedRefund((string) $refund['order_id'], $replacement);

                Database::update(
                    'refunds',
                    ['supersedes_refund_id' => $refundId],
                    'id = :id AND tenant_id = :t',
                    ['id' => $replacementRow['id'], 't' => $tenantId]
                );
                $replacementRow['supersedesRefundId'] = $refundId;
            }

            return [
                'corrected' => self::find($refundId, $tenantId),
                'replacement' => $replacementRow,
            ];
        });
    }

    /** @return list<array<string,mixed>> newest first, including corrected rows (full audit trail — nothing is hidden from the history screen). */
    public static function historyForOrder(string $tenantId, string $orderId): array
    {
        $rows = Database::select(
            'SELECT rf.*, u.name AS recorded_by_name, cu.name AS corrected_by_name, cn.credit_note_number
               FROM refunds rf
               LEFT JOIN users u ON u.id = rf.recorded_by_id
               LEFT JOIN users cu ON cu.id = rf.corrected_by_id
               LEFT JOIN credit_notes cn ON cn.id = rf.credit_note_id
              WHERE rf.tenant_id = :t AND rf.order_id = :o
              ORDER BY rf.recorded_at DESC, rf.created_at DESC',
            ['t' => $tenantId, 'o' => $orderId]
        );

        return array_map([self::class, 'present'], $rows);
    }

    // -----------------------------------------------------------------

    /** Trimmed, internal whitespace collapsed to one space, upper-cased — so the same voucher/UTR typed differently is one payout. '' if absent. */
    public static function normalizeReference(?string $reference): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim((string) $reference));

        return mb_strtoupper((string) $collapsed, 'UTF-8');
    }

    private static function normalizeNotes(?string $notes): ?string
    {
        $notes = trim((string) $notes);

        return $notes === '' ? null : $notes;
    }

    /** sha256 over the normalized request, so a replay is recognized and a changed payload under the same key is not. */
    private static function fingerprint(string $orderId, array $data): string
    {
        return hash('sha256', json_encode([
            'orderId' => $orderId,
            'amount' => Money::money((string) $data['amount']),
            'payoutDate' => substr((string) $data['payoutDate'], 0, 10),
            'method' => (string) $data['method'],
            'reference' => self::normalizeReference($data['reference'] ?? null),
            'notes' => self::normalizeNotes($data['notes'] ?? null),
            'creditNoteId' => $data['creditNoteId'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    private static function findByKey(string $tenantId, string $key): ?array
    {
        return Database::selectOne(
            'SELECT * FROM refunds WHERE tenant_id = :t AND idempotency_key = :k',
            ['t' => $tenantId, 'k' => $key]
        );
    }

    /** The existing row for this key is returned only for an exact retry — same order, same payload. */
    private static function replayOrRefuse(array $existing, string $orderId, string $fingerprint): array
    {
        if ((string) $existing['order_id'] !== $orderId) {
            throw HttpException::conflict('This idempotency key was already used for a different order.');
        }
        if (!hash_equals((string) $existing['request_fingerprint'], $fingerprint)) {
            throw HttpException::conflict('This idempotency key was already used for a different refund request.');
        }

        return self::find((string) $existing['id'], (string) $existing['tenant_id']);
    }

    private static function refuseDuplicatePayout(string $tenantId, string $method, string $reference): void
    {
        $counted = Database::selectOne(
            'SELECT o.order_number FROM refunds rf JOIN orders o ON o.id = rf.order_id
              WHERE rf.tenant_id = :t AND rf.method = :m AND rf.reference = :r AND rf.corrected_at IS NULL
              LIMIT 1',
            ['t' => $tenantId, 'm' => $method, 'r' => $reference]
        );
        if ($counted !== null) {
            throw HttpException::conflict(
                'This payout (' . ($method === 'CASH' ? 'cash voucher ' : 'bank reference ') . $reference
                . ') is already recorded, on order ' . $counted['order_number']
                . '. A separate partial payout must carry its own voucher number or bank reference.'
            );
        }
    }

    /** @return array{corrected:array<string,mixed>,replacement:?array<string,mixed>}|null */
    private static function correctionReplay(string $tenantId, array $refund, string $correctionReason, ?array $replacement): ?array
    {
        if ((string) $refund['correction_reason'] !== $correctionReason) {
            return null;
        }
        $successor = Database::selectOne(
            'SELECT * FROM refunds WHERE tenant_id = :t AND supersedes_refund_id = :id',
            ['t' => $tenantId, 'id' => $refund['id']]
        );
        if ($replacement === null && $successor === null) {
            return ['corrected' => self::find((string) $refund['id'], $tenantId), 'replacement' => null];
        }
        if ($replacement !== null && $successor !== null
            && (string) $successor['idempotency_key'] === (string) $replacement['idempotencyKey']
            && hash_equals((string) $successor['request_fingerprint'], self::fingerprint((string) $refund['order_id'], $replacement))) {
            return ['corrected' => self::find((string) $refund['id'], $tenantId), 'replacement' => self::find((string) $successor['id'], $tenantId)];
        }

        return null;
    }


    /**
     * NULL if not given and more than one ISSUED credit note exists on this
     * order (ambiguous — the caller must say which one), the order's sole
     * ISSUED credit note if given as null with exactly one, or the given id
     * once validated to belong to this order and be ISSUED.
     */
    private static function resolveCreditNoteId(string $tenantId, string $orderId, ?string $given): ?string
    {
        if ($given !== null) {
            $row = Database::selectOne(
                "SELECT id FROM credit_notes WHERE id = :id AND tenant_id = :t AND order_id = :o AND status = 'ISSUED'",
                ['id' => $given, 't' => $tenantId, 'o' => $orderId]
            );
            if ($row === null) {
                throw HttpException::businessRule('creditNoteId', 'This credit note does not exist, is not issued, or does not belong to this order.');
            }

            return $given;
        }

        $issued = Database::select(
            "SELECT id FROM credit_notes WHERE tenant_id = :t AND order_id = :o AND status = 'ISSUED'",
            ['t' => $tenantId, 'o' => $orderId]
        );
        if (count($issued) === 1) {
            return (string) $issued[0]['id'];
        }
        if (count($issued) > 1) {
            throw HttpException::businessRule('creditNoteId', 'This order has more than one issued credit note — specify which one this refund answers.');
        }

        // Structurally unreachable in practice (refundDue > 0 requires
        // netMoneyRetained > netReceivable, which requires at least one
        // ISSUED credit note to ever bring netReceivable below payments —
        // kept as an explicit, honest NULL rather than a silent assumption
        // if that invariant is ever wrong.
        return null;
    }

    private static function find(string $id, string $tenantId): array
    {
        $row = Database::selectOne(
            'SELECT rf.*, u.name AS recorded_by_name, cu.name AS corrected_by_name, cn.credit_note_number
               FROM refunds rf
               LEFT JOIN users u ON u.id = rf.recorded_by_id
               LEFT JOIN users cu ON cu.id = rf.corrected_by_id
               LEFT JOIN credit_notes cn ON cn.id = rf.credit_note_id
              WHERE rf.id = :id AND rf.tenant_id = :t',
            ['id' => $id, 't' => $tenantId]
        );

        return $row === null ? throw HttpException::notFound('Refund') : self::present($row);
    }

    private static function present(array $row): array
    {
        $out = \App\Core\Presenter::row(array_diff_key($row, [
            'recorded_by_name' => 1, 'corrected_by_name' => 1, 'credit_note_number' => 1,
            'request_fingerprint' => 1, 'active_reference' => 1,
        ]));

        $out['recordedBy'] = $row['recorded_by_id'] === null ? null : [
            'id' => $row['recorded_by_id'],
            'name' => $row['recorded_by_name'] ?? 'Unknown',
        ];
        $out['correctedBy'] = $row['corrected_by_id'] === null ? null : [
            'id' => $row['corrected_by_id'],
            'name' => $row['corrected_by_name'] ?? 'Unknown',
        ];
        $out['creditNoteNumber'] = $row['credit_note_number'] ?? null;
        $out['status'] = $row['corrected_at'] === null ? 'active' : 'corrected';
        unset($out['recordedById'], $out['recordedByName'], $out['correctedById'], $out['correctedByName']);

        return $out;
    }
}
