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
 * P21 — money at the door for a driver's Full/Partial delivery, and what the office sees afterwards.
 *
 * Nothing here is a new billing formula. Every figure is built from existing sources:
 *   - the invoice position (invoice − issued credit notes − (payments − refunds)) is
 *     OrderFinancialPosition::collectibleExact(), the same rule every payment screen and PaymentService use;
 *   - the value of delivered goods is OrderService::proratedLineValue() over each line's frozen line_total, the same
 *     formula OrderService::creditDeliveredQuantities() credits for every quantity-aware delivery attempt.
 *
 * What the driver may collect now ("collectible") is the value of the goods delivered so far (including this
 * attempt) less money already retained on the order and less cheques still waiting to clear — and never more than the
 * invoice balance. The invoice balance itself is NOT reduced for goods that were not accepted: the issued invoice is
 * never changed, and only an office decision (close the remainder → credit note, or release it for redelivery) changes
 * what is owed. Until then that difference is shown as "awaiting office adjustment", never as a reduced balance.
 *
 * Payment choice (delivery_collections, migration M10):
 *   CASH / UPI  → a normal payments row via PaymentService::create(), in the SAME transaction as the delivery, with the
 *                 driver's own user as `received_by` (never a client-supplied identity). UPI is the driver's entry, not
 *                 a bank/gateway confirmation, and is labelled that way.
 *   CHEQUE      → no payments row until an admin marks it cleared (clearCheque); bounced cheques never become payments.
 *                 A pending cheque is reserved against further collection so the same balance is never collected twice.
 *   BALANCE     → nothing collected, nothing written to payments; the order simply stays unpaid.
 */
final class DeliveryCollectionService
{
    public const METHODS = ['CASH', 'UPI', 'CHEQUE', 'BALANCE'];

    /**
     * The money position of one order for a driver's delivery screen, as exact decimal strings.
     *
     * @param array<string,mixed> $order the orders row (locked, inside a write)
     * @param list<array{lineTotal:string,orderedQty:string,deliveredQty:string}> $lines every order line, cumulative
     *        delivered quantity as of the point being described (before or after this attempt)
     * @param bool $fullyDelivered every line delivered in full — the delivered value is then the billed total itself
     * @return array<string,mixed>
     */
    public static function position(string $tenantId, array $order, array $lines, bool $fullyDelivered): array
    {
        $invoice = OrderFinancialPosition::collectibleExact($tenantId, $order);
        $pendingCheques = self::pendingChequeTotal($tenantId, (string) $order['id']);

        $deliveredValue = '0.00';
        foreach ($lines as $line) {
            $deliveredValue = Money::add($deliveredValue, OrderService::proratedLineValue($line['lineTotal'], $line['deliveredQty'], $line['orderedQty']));
        }
        if ($fullyDelivered) {
            $deliveredValue = $invoice['basis'];
        }
        $deliveredValue = Money::money($deliveredValue);

        $dueForDelivered = Money::sub($deliveredValue, $invoice['retained']);
        $cap = Money::compare($dueForDelivered, $invoice['outstanding']) < 0 ? $dueForDelivered : $invoice['outstanding'];
        $collectible = Money::sub($cap, $pendingCheques);
        $collectible = Money::compare($collectible, '0') > 0 ? Money::money($collectible) : '0.00';

        $notDelivered = Money::sub($invoice['basis'], $deliveredValue);

        return [
            'invoiced' => $invoice['invoiced'],
            'invoiceNumber' => self::invoiceNumber($tenantId, (string) $order['id']),
            'billedAmount' => $invoice['basis'],
            'creditNotesIssued' => Money::money(Money::sub($invoice['basis'], $invoice['netInvoice'])),
            'paymentsReceived' => $invoice['received'],
            'refundsPaid' => $invoice['refunded'],
            'moneyRetained' => $invoice['retained'],
            'pendingCheques' => $pendingCheques,
            'invoiceOutstanding' => $invoice['outstanding'],
            'refundDue' => $invoice['refundDue'],
            'deliveredValueToDate' => $deliveredValue,
            'notYetDeliveredValue' => Money::compare($notDelivered, '0') > 0 ? Money::money($notDelivered) : '0.00',
            'collectibleNow' => $collectible,
        ];
    }

    /** Cheques a driver collected that have neither cleared nor bounced — held, not yet money received. */
    public static function pendingChequeTotal(string $tenantId, string $orderId, ?string $exceptCollectionId = null): string
    {
        return Money::money((string) (Database::scalar(
            "SELECT COALESCE(SUM(amount), 0) FROM delivery_collections
              WHERE tenant_id = :t AND order_id = :o AND status = 'CHEQUE_PENDING' AND id <> :x",
            ['t' => $tenantId, 'o' => $orderId, 'x' => $exceptCollectionId ?? '']
        ) ?? '0'));
    }

    /**
     * Validate a driver's payment choice against the server's own collectible figure. Pure: no writes.
     *
     * @param array<string,mixed>|null $payment
     * @return array{method:string,amount:string,reference:?string,chequeBank:?string,chequeDate:?string}
     */
    public static function assertPayment(?array $payment, string $collectible): array
    {
        if ($payment === null) {
            throw HttpException::validation(['payment' => ['Choose how the customer is paying: UPI, Cash, Cheque or Balance.']]);
        }
        $method = is_string($payment['method'] ?? null) ? strtoupper(trim($payment['method'])) : '';
        if (!in_array($method, self::METHODS, true)) {
            throw HttpException::validation(['payment.method' => ['Choose UPI, Cash, Cheque or Balance.']]);
        }

        $text = static function (mixed $v, int $max): ?string {
            $v = is_string($v) ? trim($v) : '';

            return $v === '' ? null : mb_substr($v, 0, $max);
        };
        $reference = $text($payment['reference'] ?? null, 120);
        $chequeBank = $text($payment['chequeBank'] ?? null, 120);
        $chequeDate = $text($payment['chequeDate'] ?? null, 10);

        if ($method === 'BALANCE') {
            $raw = $payment['amount'] ?? '0';
            if (!is_numeric($raw) || !Money::isZero((string) $raw)) {
                throw HttpException::validation(['payment.amount' => ['Balance means nothing is collected now — the amount must be 0.']]);
            }

            return ['method' => 'BALANCE', 'amount' => '0.00', 'reference' => null, 'chequeBank' => null, 'chequeDate' => null];
        }

        $raw = $payment['amount'] ?? null;
        if (!is_numeric($raw) || preg_match('/^\d+(\.\d{1,2})?$/', trim((string) $raw)) !== 1) {
            throw HttpException::validation(['payment.amount' => ['Enter the amount collected in rupees (up to 2 decimals).']]);
        }
        $amount = Money::money((string) $raw);
        if (Money::compare($amount, '0') <= 0) {
            throw HttpException::validation(['payment.amount' => ['The amount collected must be more than 0. Choose Balance if nothing is collected.']]);
        }
        if (Money::compare($amount, $collectible) > 0) {
            throw HttpException::businessRule('payment.amount', Money::isZero($collectible)
                ? 'Nothing is due for the goods delivered — choose Balance. (Money already received or cheques pending cover it.)'
                : 'The amount ' . $amount . ' is more than the ' . $collectible . ' due now. Overpayment cannot be accepted here.');
        }

        if ($method === 'CHEQUE') {
            if ($reference === null) {
                throw HttpException::validation(['payment.reference' => ['A cheque number is required.']]);
            }
            if ($chequeBank === null) {
                throw HttpException::validation(['payment.chequeBank' => ['The bank name is required for a cheque.']]);
            }
            if ($chequeDate === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $chequeDate) !== 1 || strtotime($chequeDate) === false) {
                throw HttpException::validation(['payment.chequeDate' => ['Enter the date written on the cheque.']]);
            }
        } else {
            $chequeBank = null;
            $chequeDate = null;
        }

        return ['method' => $method, 'amount' => $amount, 'reference' => $reference, 'chequeBank' => $chequeBank, 'chequeDate' => $chequeDate];
    }

    /**
     * Record the payment choice for one just-written delivery event. Runs INSIDE the caller's transaction, with the
     * plan and order rows already locked, so the delivery and the collection commit together or not at all.
     *
     * @param array<string,mixed> $order the locked orders row
     * @param array{method:string,amount:string,reference:?string,chequeBank:?string,chequeDate:?string} $payment
     * @param array<string,string> $figures accepted/unaccepted/deliveredToDate/collectible/outstandingBefore
     */
    public static function record(
        string $tenantId, array $order, string $planId, string $eventId, array $driver, string $planNumber,
        string $idempotencyKey, array $payment, array $figures, ?string $notes
    ): void {
        $paymentId = null;
        if ($payment['method'] === 'CASH' || $payment['method'] === 'UPI') {
            $created = PaymentService::create((string) $order['id'], [
                'amount' => $payment['amount'],
                'method' => $payment['method'],
                'paidOn' => Clock::businessDate(),
                'reference' => $payment['reference'],
                'notes' => mb_substr('Collected by driver ' . $driver['name'] . ' at delivery (' . $planNumber . ')'
                    . ($payment['method'] === 'UPI' ? ' — UPI reference entered by the driver, not bank-verified' : ''), 0, 500),
                // Derived from the delivery's own key: a retry of the same submission can never create a second payment.
                'idempotencyKey' => 'p21-' . $idempotencyKey,
            ]);
            $paymentId = (string) $created['id'];
        }

        $status = match ($payment['method']) {
            'CASH', 'UPI' => 'RECORDED',
            'CHEQUE' => 'CHEQUE_PENDING',
            default => 'NO_COLLECTION',
        };

        $after = OrderFinancialPosition::collectibleExact($tenantId, Database::selectOne('SELECT * FROM orders WHERE id = :id', ['id' => $order['id']]) ?? $order);

        Database::insert('delivery_collections', [
            'id' => Uuid::v4(),
            'tenant_id' => $tenantId,
            'order_id' => $order['id'],
            'vehicle_plan_id' => $planId,
            'delivery_event_id' => $eventId,
            'driver_id' => $driver['id'],
            'recorded_by_user_id' => Auth::id(),
            'method' => $payment['method'],
            'amount' => $payment['amount'],
            'reference' => $payment['reference'],
            'cheque_bank' => $payment['chequeBank'],
            'cheque_date' => $payment['chequeDate'],
            'status' => $status,
            'payment_id' => $paymentId,
            'accepted_value' => $figures['accepted'],
            'unaccepted_value' => $figures['unaccepted'],
            'delivered_value_to_date' => $figures['deliveredToDate'],
            'collectible_amount' => $figures['collectible'],
            'invoice_outstanding_before' => $figures['outstandingBefore'],
            'invoice_outstanding_after' => $after['outstanding'],
            'notes' => $notes,
            'idempotency_key' => $idempotencyKey,
            'created_at' => Clock::utc(),
        ]);

        Audit::record('delivery_collection', 'order', (string) $order['id'], sprintf(
            'Driver %s recorded %s%s at delivery (%s)',
            $driver['name'],
            $payment['method'],
            $payment['method'] === 'BALANCE' ? ' (nothing collected)' : ' of ' . $payment['amount'],
            $status
        ));
    }

    /** Admin: a driver-collected cheque has cleared — it now becomes a real payment (with the normal balance check). */
    public static function clearCheque(string $orderId, string $collectionId, string $clearedOn, ?string $note): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($orderId, $collectionId, $clearedOn, $note, $tenantId): array {
            $order = Database::lockRow('orders', $orderId, $tenantId);
            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }
            $row = self::lockCollection($tenantId, $orderId, $collectionId);

            if ($row['status'] === 'CHEQUE_CLEARED') {
                return self::presentCollection($row); // already done — a repeated click changes nothing
            }
            if ($row['status'] !== 'CHEQUE_PENDING') {
                throw HttpException::conflict('Only a cheque that is still pending can be marked cleared.');
            }

            $payment = PaymentService::create($orderId, [
                'amount' => (string) $row['amount'],
                'method' => 'CHEQUE',
                'paidOn' => $clearedOn,
                'reference' => (string) $row['reference'],
                'notes' => mb_substr('Cheque collected by driver at delivery, cleared'
                    . ($row['cheque_bank'] ? ' — ' . $row['cheque_bank'] : '')
                    . ($row['cheque_date'] ? ', dated ' . $row['cheque_date'] : ''), 0, 500),
                'idempotencyKey' => 'p21c-' . $collectionId,
                // P21b — this cheque is the one being cleared, so it must not count against itself.
                'clearingCollectionId' => $collectionId,
            ]);

            Database::update('delivery_collections', [
                'status' => 'CHEQUE_CLEARED',
                'payment_id' => $payment['id'],
                'resolved_at' => Clock::utc(),
                'resolved_by_user_id' => Auth::id(),
                'resolution_note' => $note,
            ], 'id = :id AND tenant_id = :t', ['id' => $collectionId, 't' => $tenantId]);

            Audit::record('cheque_cleared', 'order', $orderId, 'Driver-collected cheque ' . $row['reference'] . ' of ' . $row['amount'] . ' marked cleared');

            return self::presentCollection(self::lockCollection($tenantId, $orderId, $collectionId));
        });
    }

    /** Admin: a driver-collected cheque bounced — nothing was ever counted as received, so nothing is reversed. */
    public static function bounceCheque(string $orderId, string $collectionId, string $reason): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($orderId, $collectionId, $reason, $tenantId): array {
            $order = Database::lockRow('orders', $orderId, $tenantId);
            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }
            $row = self::lockCollection($tenantId, $orderId, $collectionId);

            if ($row['status'] === 'CHEQUE_BOUNCED') {
                return self::presentCollection($row);
            }
            if ($row['status'] !== 'CHEQUE_PENDING') {
                throw HttpException::conflict($row['status'] === 'CHEQUE_CLEARED'
                    ? 'This cheque was already marked cleared and counted as a payment. Reverse that payment from the payments list instead.'
                    : 'Only a cheque that is still pending can be marked bounced.');
            }

            Database::update('delivery_collections', [
                'status' => 'CHEQUE_BOUNCED',
                'resolved_at' => Clock::utc(),
                'resolved_by_user_id' => Auth::id(),
                'resolution_note' => $reason,
            ], 'id = :id AND tenant_id = :t', ['id' => $collectionId, 't' => $tenantId]);

            Audit::record('cheque_bounced', 'order', $orderId, 'Driver-collected cheque ' . $row['reference'] . ' of ' . $row['amount'] . ' marked bounced: ' . $reason);

            return self::presentCollection(self::lockCollection($tenantId, $orderId, $collectionId));
        });
    }

    /**
     * Admin / Sales Executive: every driver delivery attempt on one order with its quantities, reason, driver, time,
     * payment choice and the documents involved. `$order` has already passed Auth::orderScope() in the controller, so
     * a Sales Executive only ever reaches orders of their own shops, and nobody reaches another tenant's.
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>
     */
    public static function outcomesForOrder(array $order): array
    {
        $tenantId = (string) $order['tenant_id'];
        $orderId = (string) $order['id'];

        $events = Database::select(
            "SELECT de.id, de.event_type, de.delivery_outcome, de.delivery_outcome_reason, de.failure_reason, de.notes,
                    de.recipient_name, de.created_at, de.vehicle_plan_id, vp.plan_number, d.name AS driver_name
               FROM delivery_events de
               JOIN vehicle_plans vp ON vp.id = de.vehicle_plan_id
               LEFT JOIN drivers d ON d.id = de.recorded_by_driver_id
              WHERE de.tenant_id = :t AND de.order_id = :o AND de.event_type IN ('DELIVERED','FAILED','SKIPPED')
              ORDER BY de.created_at ASC, de.order_event_seq ASC, de.id ASC",
            ['t' => $tenantId, 'o' => $orderId]
        );
        $eventIds = array_column($events, 'id');

        $itemsByEvent = [];
        $collectionsByEvent = [];
        if ($eventIds !== []) {
            $ph = implode(',', array_fill(0, count($eventIds), '?'));
            foreach (Database::select(
                "SELECT dei.id, dei.delivery_event_id, dei.order_item_id, dei.ordered_qty, dei.delivered_qty, dei.rejected_qty,
                        dei.rejection_reason, dei.return_status, oi.product_name, oi.sku, oi.unit_code
                   FROM delivery_event_items dei
                   JOIN order_items oi ON oi.id = dei.order_item_id
                  WHERE dei.tenant_id = ? AND dei.delivery_event_id IN ($ph)
                  ORDER BY oi.product_name ASC",
                array_merge([$tenantId], $eventIds)
            ) as $row) {
                $itemsByEvent[$row['delivery_event_id']][] = [
                    'orderItemId' => $row['order_item_id'],
                    'productName' => $row['product_name'],
                    'sku' => $row['sku'],
                    'unit' => $row['unit_code'],
                    'orderedQty' => Money::toFloat((string) $row['ordered_qty']),
                    'acceptedQty' => Money::toFloat((string) $row['delivered_qty']),
                    'notAcceptedQty' => Money::toFloat((string) $row['rejected_qty']),
                    'notAcceptedReason' => $row['rejection_reason'],
                    'returnStatus' => $row['return_status'],
                ];
            }
            foreach (Database::select(
                "SELECT dc.*, u.name AS resolved_by_name, COALESCE(d.name, ru.name) AS responsible_name,
                        pay.reversed_at AS payment_reversed_at, pay.reversal_reason AS payment_reversal_reason
                   FROM delivery_collections dc
                   LEFT JOIN payments pay ON pay.id = dc.payment_id
                   LEFT JOIN users u ON u.id = dc.resolved_by_user_id
                   LEFT JOIN drivers d ON d.id = dc.driver_id
                   LEFT JOIN users ru ON ru.id = dc.recorded_by_user_id
                  WHERE dc.tenant_id = ? AND dc.delivery_event_id IN ($ph)",
                array_merge([$tenantId], $eventIds)
            ) as $row) {
                $collectionsByEvent[$row['delivery_event_id']] = self::presentCollection($row);
            }
        }

        $attempts = array_map(static function (array $e) use ($itemsByEvent, $collectionsByEvent): array {
            $outcome = $e['delivery_outcome'] ?? match ($e['event_type']) {
                'DELIVERED' => 'DELIVERED_LEGACY',
                'FAILED' => 'FAILED',
                default => 'SKIPPED',
            };

            return [
                'eventId' => $e['id'],
                'eventType' => $e['event_type'],
                'outcome' => $outcome,
                'reason' => $e['delivery_outcome_reason'] ?? $e['failure_reason'],
                'notes' => $e['notes'],
                'recipientName' => $e['recipient_name'],
                'recordedAt' => $e['created_at'],
                'driverName' => $e['driver_name'],
                'planId' => $e['vehicle_plan_id'],
                'planNumber' => $e['plan_number'],
                'items' => $itemsByEvent[$e['id']] ?? [],
                'collection' => $collectionsByEvent[$e['id']] ?? null,
            ];
        }, $events);

        $creditNotes = array_map(static fn (array $r): array => [
            'id' => $r['id'],
            'number' => $r['credit_note_number'],
            'status' => $r['status'],
            'totalAmount' => Money::toFloat((string) $r['total_amount']),
            'issuedAt' => $r['finalized_at'] ?? $r['created_at'],
        ], Database::select(
            'SELECT id, credit_note_number, status, total_amount, finalized_at, created_at FROM credit_notes
              WHERE tenant_id = :t AND order_id = :o ORDER BY created_at ASC',
            ['t' => $tenantId, 'o' => $orderId]
        ));

        $invoice = OrderFinancialPosition::collectibleExact($tenantId, $order);

        // Per product, across every trip: what is delivered, closed for good (office), physically back in the godown,
        // still out pending return, and still open (redelivery or a decision pending) — never one blended figure.
        $orderItems = Database::select(
            'SELECT id, product_name, sku, unit_code, quantity FROM order_items WHERE order_id = :o ORDER BY product_name ASC, id ASC',
            ['o' => $orderId]
        );
        $progress = DeliveryItemProgressService::forOrderItems(array_column($orderItems, 'id'), $tenantId);
        $returns = [];
        foreach (Database::select(
            "SELECT dei.order_item_id,
                    COALESCE(SUM(CASE WHEN dei.return_status = 'PENDING_RETURN' THEN dei.rejected_qty ELSE 0 END), 0) AS pending
               FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
              WHERE dei.tenant_id = :t AND de.order_id = :o GROUP BY dei.order_item_id",
            ['t' => $tenantId, 'o' => $orderId]
        ) as $r) {
            $returns[$r['order_item_id']]['pending'] = (string) $r['pending'];
        }
        $hasReturnsTable = (int) Database::scalar(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'delivery_rejection_returns'"
        ) > 0;
        if ($hasReturnsTable) {
            foreach (Database::select(
                'SELECT drr.order_item_id, COALESCE(SUM(drr.returned_qty), 0) AS returned
                   FROM delivery_rejection_returns drr
                  WHERE drr.tenant_id = :t AND drr.order_id = :o AND drr.reversed_at IS NULL GROUP BY drr.order_item_id',
                ['t' => $tenantId, 'o' => $orderId]
            ) as $r) {
                $returns[$r['order_item_id']]['returned'] = (string) $r['returned'];
            }
        }
        $itemSummary = array_map(static fn (array $oi): array => [
            'orderItemId' => $oi['id'],
            'productName' => $oi['product_name'],
            'sku' => $oi['sku'],
            'unit' => $oi['unit_code'],
            'orderedQty' => Money::toFloat((string) $oi['quantity']),
            'deliveredQty' => Money::toFloat((string) ($progress[$oi['id']]['deliveredQty'] ?? '0')),
            'closedQty' => Money::toFloat((string) ($progress[$oi['id']]['activeClosedQty'] ?? '0')),
            'returnedQty' => Money::toFloat($returns[$oi['id']]['returned'] ?? '0'),
            'pendingReturnQty' => Money::toFloat($returns[$oi['id']]['pending'] ?? '0'),
            'openQty' => Money::toFloat((string) ($progress[$oi['id']]['remainingQty'] ?? '0')),
        ], $orderItems);

        return [
            'orderId' => $orderId,
            'itemSummary' => $itemSummary,
            'deliveryProgress' => DeliveryItemProgressService::deliveryProgress($orderId),
            'invoiceNumber' => self::invoiceNumber($tenantId, $orderId),
            'billedAmount' => Money::toFloat($invoice['basis']),
            'invoiceOutstanding' => Money::toFloat($invoice['outstanding']),
            'pendingCheques' => Money::toFloat(self::pendingChequeTotal($tenantId, $orderId)),
            'creditNotes' => $creditNotes,
            'attempts' => $attempts,
        ];
    }

    /** @return array<string,mixed> */
    public static function presentCollection(array $row): array
    {
        return [
            'id' => $row['id'],
            'method' => $row['method'],
            'amount' => Money::toFloat((string) $row['amount']),
            'status' => $row['status'],
            'reference' => $row['reference'],
            'chequeBank' => $row['cheque_bank'],
            'chequeDate' => $row['cheque_date'],
            'paymentId' => $row['payment_id'],
            'acceptedValue' => Money::toFloat((string) $row['accepted_value']),
            'unacceptedValue' => Money::toFloat((string) $row['unaccepted_value']),
            'deliveredValueToDate' => Money::toFloat((string) $row['delivered_value_to_date']),
            'collectibleAmount' => Money::toFloat((string) $row['collectible_amount']),
            'invoiceOutstandingBefore' => Money::toFloat((string) $row['invoice_outstanding_before']),
            'invoiceOutstandingAfter' => Money::toFloat((string) $row['invoice_outstanding_after']),
            'recordedAt' => $row['created_at'],
            // P21 — "Payment responsible person": the authenticated driver who recorded this choice (also for Balance,
            // where nothing was collected). Server-resolved; never a submitted name.
            'responsiblePersonName' => $row['responsible_name'] ?? null,
            'responsibleUserId' => $row['recorded_by_user_id'],
            // P21b display fix — derived from the LINKED payment, never stored here: a CASH/UPI (or cleared-cheque)
            // payment later reversed by an Admin shows as reversed; `status` keeps the original collection history.
            'paymentReversedAt' => $row['payment_reversed_at'] ?? null,
            'paymentReversalReason' => $row['payment_reversal_reason'] ?? null,
            'resolvedAt' => $row['resolved_at'],
            'resolvedByName' => $row['resolved_by_name'] ?? null,
            'resolutionNote' => $row['resolution_note'],
        ];
    }

    private static function invoiceNumber(string $tenantId, string $orderId): ?string
    {
        $n = Database::scalar('SELECT invoice_number FROM invoices WHERE tenant_id = :t AND order_id = :o', ['t' => $tenantId, 'o' => $orderId]);

        return $n === null ? null : (string) $n;
    }

    /** @return array<string,mixed> */
    private static function lockCollection(string $tenantId, string $orderId, string $collectionId): array
    {
        $row = Database::selectOne(
            'SELECT dc.*, u.name AS resolved_by_name, COALESCE(d.name, ru.name) AS responsible_name,
                    pay.reversed_at AS payment_reversed_at, pay.reversal_reason AS payment_reversal_reason
               FROM delivery_collections dc
               LEFT JOIN payments pay ON pay.id = dc.payment_id
               LEFT JOIN users u ON u.id = dc.resolved_by_user_id
               LEFT JOIN drivers d ON d.id = dc.driver_id
               LEFT JOIN users ru ON ru.id = dc.recorded_by_user_id
              WHERE dc.id = :id AND dc.tenant_id = :t AND dc.order_id = :o FOR UPDATE',
            ['id' => $collectionId, 't' => $tenantId, 'o' => $orderId]
        );

        return $row ?? throw HttpException::notFound('Collection');
    }
}
