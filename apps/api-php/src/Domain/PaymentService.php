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
 * Payment / collection tracking.
 *
 * payments is the source of truth; orders.paid_amount and
 * orders.payment_status are a transactionally-maintained cache, recomputed
 * from payments inside the same locked transaction as every write here —
 * never set independently, exactly the way retailers.outstanding_amount is
 * already maintained by OrderService::addOutstanding(). No hard delete: a
 * correction is a reversal (reversed_at/reversed_by_id/reversal_reason),
 * never an UPDATE to amount/method/reference/paid_on/notes and never a
 * DELETE — the original row always states what actually happened.
 */
final class PaymentService
{
    /**
     * The only methods this endpoint accepts as money actually received.
     * CREDIT is deliberately absent: it is a payment TERM, not a receipt —
     * retailers.credit_limit/outstanding_amount already models that
     * relationship, and a payments row with method=CREDIT would double-count
     * it. The live enum still contains 'CREDIT' (production audit
     * confirmed this), so nothing below may assume the DB enforces this —
     * this allow-list is the only thing that does.
     */
    public const METHODS = ['CASH', 'UPI', 'CHEQUE', 'BANK_TRANSFER'];

    /** Cheque and bank transfer are useless for reconciliation without one. */
    private const REFERENCE_REQUIRED_METHODS = ['CHEQUE', 'BANK_TRANSFER'];

    /**
     * @param array{amount:string,method:string,paidOn:string,reference:?string,notes:?string,idempotencyKey:string} $data
     * @return array<string,mixed> the created (or, on an idempotent replay, the original) payment row
     */
    public static function create(string $orderId, array $data): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($orderId, $tenantId, $data): array {
            /*
             * Lock the order first — the same reasoning
             * OrderService::transition() gives for locking before it reads
             * anything: without it, two payments racing each other both read
             * the same "received so far" and both pass the overpayment
             * check, and the order ends up paid twice over.
             */
            $order = Database::lockRow('orders', $orderId, $tenantId);

            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }

            if (!in_array($order['status'], OrderStatus::FULFILLED, true)) {
                throw HttpException::businessRule('orderId',
                    'Payments can only be collected once an order is approved (or later) — this order is '
                    . strtolower(str_replace('_', ' ', (string) $order['status'])) . '.');
            }

            /*
             * Idempotency, checked BEFORE recalculating the received total —
             * deliberately, ahead of where the spec numbered this step.
             * Validating a retry against a balance that already includes the
             * payment from that retry's own earlier, successful attempt
             * would double-count it and reject a safe replay as a false
             * overpayment. A genuine duplicate submission (same key) must
             * short-circuit here, before any of the checks below re-run
             * against state this exact request already changed.
             */
            $existing = Database::selectOne(
                'SELECT * FROM payments WHERE tenant_id = :t AND idempotency_key = :k',
                ['t' => $tenantId, 'k' => $data['idempotencyKey']]
            );

            if ($existing !== null) {
                return self::present($existing);
            }

            $amount = Money::money($data['amount']);

            if (Money::compare($amount, '0') <= 0) {
                throw HttpException::businessRule('amount', 'Amount must be greater than zero.');
            }

            $method = $data['method'];

            if (!in_array($method, self::METHODS, true)) {
                // Reached only if something bypasses the controller's Validator
                // 'in:' rule (which already excludes CREDIT) — kept as a second,
                // independent gate rather than trusting that call site alone.
                throw HttpException::businessRule('method',
                    'CREDIT is not a received-money payment method and cannot be recorded as a payment.');
            }

            $reference = trim((string) ($data['reference'] ?? ''));

            if (in_array($method, self::REFERENCE_REQUIRED_METHODS, true) && $reference === '') {
                throw HttpException::businessRule('reference', $method === 'CHEQUE'
                    ? 'A cheque number is required.'
                    : 'A bank reference (UTR number) is required.');
            }

            $paidOnInput = (string) $data['paidOn'];
            $paidOnDate = substr($paidOnInput, 0, 10);

            if (strtotime($paidOnInput) === false) {
                throw HttpException::businessRule('paidOn', 'Enter a valid payment date.');
            }
            if ($paidOnDate > Clock::businessDate()) {
                throw HttpException::businessRule('paidOn', 'Payment date cannot be in the future.');
            }

            /*
             * 2026-09-26 (owner-authorized): the limit is the amount actually
             * collectible — OrderFinancialPosition::collectibleExact(), the same
             * rule the payment card and Orders list display. Computed here,
             * AFTER the order lock above, from live payments/refunds/credit
             * notes, so two concurrent payments (or a payment racing a refund
             * or credit note, all of which take this same lock) can never
             * jointly exceed it. Before invoicing this is exactly the old rule
             * (received + amount <= order total) — advances are unaffected and
             * never limited by delivered value. Once invoiced, the basis is the
             * issued invoice total minus issued credit notes, net of refunds.
             */
            $position = OrderFinancialPosition::collectibleExact($tenantId, $order);

            if (Money::compare($amount, $position['outstanding']) > 0) {
                throw HttpException::conflict(Money::compare($position['outstanding'], '0') === 0
                    ? 'Nothing is outstanding on this order — this payment of ' . Money::money($amount) . ' cannot be accepted.'
                    : 'This payment of ' . Money::money($amount) . ' would exceed the remaining balance of '
                        . $position['outstanding'] . '.');
            }

            /*
             * P21b — a cheque a driver collected at the door (delivery_collections, CHEQUE_PENDING) is not money
             * received yet, but it already covers part of this balance. Without this check the office/Sales Executive
             * could record a second payment for the same amount, and the cheque could then never be recorded when it
             * clears. The cheque being cleared right now (DeliveryCollectionService::clearCheque) is the one exception.
             * Same order lock as every other money write, so this cannot race a driver submit or another payment.
             */
            $pendingCheques = DeliveryCollectionService::pendingChequeTotal($tenantId, $orderId, $data['clearingCollectionId'] ?? null);
            if (Money::compare($pendingCheques, '0') > 0) {
                $available = Money::sub($position['outstanding'], $pendingCheques);
                if (Money::compare($amount, $available) > 0) {
                    throw HttpException::conflict(
                        Money::money($pendingCheques) . ' of this balance is covered by a cheque a driver collected that is still waiting '
                        . 'to clear. Mark that cheque cleared or bounced first (Order → Driver deliveries). At most '
                        . (Money::compare($available, '0') > 0 ? Money::money($available) : '0.00') . ' can be recorded now.'
                    );
                }
            }

            $id = Uuid::v4();

            Database::insert('payments', [
                'id' => $id,
                'tenant_id' => $tenantId,
                'order_id' => $orderId,
                // Never trusted from the client — the locked order row is the
                // only source for who this money belongs to.
                'retailer_id' => $order['retailer_id'],
                // Never trusted from the client — always the authenticated
                // caller, exactly as placed_by_user_id is derived in
                // OrderService::create().
                'received_by_id' => Auth::id(),
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference !== '' ? $reference : null,
                // Preserves the calendar day the rep actually chose while
                // keeping same-day payments ordered by when they were
                // entered — paid_on is DATETIME(3), not DATE.
                'paid_on' => $paidOnDate . ' ' . substr(Clock::utc(), 11),
                'notes' => ($data['notes'] ?? '') !== '' ? $data['notes'] : null,
                'idempotency_key' => $data['idempotencyKey'],
                'created_at' => Clock::utc(),
            ]);

            self::refreshPaymentState($tenantId, $order);

            Audit::record('created', 'payment', $id, sprintf(
                'Recorded %s payment of %s for order %s',
                $method, $amount, $order['order_number']
            ));

            return self::find($id, $tenantId);
        });
    }

    /**
     * SUPER_ADMIN only, enforced by the controller/route — this method
     * itself does not re-check role, matching how OrderService::transition()
     * trusts OrderController::transition() to have already checked
     * OrderStatus::PERMITTED_BY_ROLE before calling in.
     */
    public static function reverse(string $paymentId, string $reason): array
    {
        $tenantId = Auth::tenantId();

        return Database::transaction(function () use ($paymentId, $tenantId, $reason): array {
            $payment = Database::selectOne(
                'SELECT * FROM payments WHERE id = :id AND tenant_id = :t FOR UPDATE',
                ['id' => $paymentId, 't' => $tenantId]
            );

            if ($payment === null) {
                throw HttpException::notFound('Payment');
            }

            if ($payment['reversed_at'] !== null) {
                throw HttpException::conflict('This payment has already been reversed.');
            }

            if ($payment['order_id'] === null) {
                // V1 only ever creates order-specific payments (see
                // PaymentController::store()), but a payment predating that
                // rule — or one entered directly — must not silently no-op.
                throw HttpException::businessRule('paymentId',
                    'This payment is not linked to an order and cannot be reversed here.');
            }

            $order = Database::lockRow('orders', (string) $payment['order_id'], $tenantId);

            if ($order === null) {
                throw HttpException::notFound('Order');
            }

            Database::update(
                'payments',
                [
                    'reversed_at' => Clock::utc(),
                    'reversed_by_id' => Auth::id(),
                    'reversal_reason' => $reason,
                ],
                'id = :id AND tenant_id = :t',
                ['id' => $paymentId, 't' => $tenantId]
            );

            self::refreshPaymentState($tenantId, $order);

            Audit::record('reversed', 'payment', $paymentId, sprintf(
                'Reversed %s payment of %s for order %s: %s',
                $payment['method'], $payment['amount'], $order['order_number'], $reason
            ));

            return self::find($paymentId, $tenantId);
        });
    }

    /** Order total / received / balance / status — never a fresh SUM outside a write path once orders.paid_amount is trustworthy, but this reads live payments so it is correct even mid-migration. */
    public static function summaryForOrder(array $order): array
    {
        $tenantId = (string) $order['tenant_id'];
        $orderId = (string) $order['id'];
        $totalAmount = (string) $order['total_amount'];
        $received = self::validReceived($tenantId, $orderId);

        // 2026-09-26 — `balance` and `outstanding` are both the collectible
        // amount create() enforces (OrderFinancialPosition::collectibleExact),
        // so the Add-payment button, its dialog limit and the server can never
        // disagree — including for an older frontend that only reads `balance`.
        // `billingTotal` is the basis that figure starts from: the issued
        // invoice once invoiced, the order total before.
        $position = OrderFinancialPosition::collectibleExact($tenantId, $order);

        return [
            'orderTotal' => Money::toFloat($totalAmount),
            'billingTotal' => Money::toFloat($position['basis']),
            'invoiced' => $position['invoiced'],
            'received' => Money::toFloat($received),
            'balance' => Money::toFloat($position['outstanding']),
            'paymentStatus' => OrderFinancialPosition::settlementStatus($position),
            'outstanding' => Money::toFloat($position['outstanding']),
            'refundDue' => Money::toFloat($position['refundDue']),
        ];
    }

    /** @return list<array<string,mixed>> newest first */
    public static function listForOrder(string $tenantId, string $orderId): array
    {
        $rows = Database::select(
            'SELECT p.*, u.name AS received_by_name
               FROM payments p
               LEFT JOIN users u ON u.id = p.received_by_id
              WHERE p.tenant_id = :t AND p.order_id = :o
              ORDER BY p.paid_on DESC, p.created_at DESC',
            ['t' => $tenantId, 'o' => $orderId]
        );

        return array_map([self::class, 'present'], $rows);
    }

    // -----------------------------------------------------------------

    /**
     * Recompute the order's cached payment state — orders.paid_amount (money
     * received, never reduced by refunds) and orders.payment_status (the
     * settlement status, OrderFinancialPosition::settlementStatus()) — from
     * the live records, and write both. Called INSIDE every transaction that
     * changes those records, after it has taken the order lock: payment
     * create/reverse (here), credit-note issue (CreditNoteService) and refund
     * record/correct (RefundService). Filters, counts and badges read the
     * cached column, so it can never lag a money write. The cache, never the truth.
     *
     * @param array{id:string,total_amount:mixed} $order the locked order row
     */
    public static function refreshPaymentState(string $tenantId, array $order): void
    {
        $position = OrderFinancialPosition::collectibleExact($tenantId, $order);

        Database::update(
            'orders',
            [
                'paid_amount' => $position['received'],
                'payment_status' => OrderFinancialPosition::settlementStatus($position),
            ],
            'id = :id AND tenant_id = :t',
            ['id' => (string) $order['id'], 't' => $tenantId]
        );
    }

    /** SUM(amount) over non-reversed payments only — a reversed row never counts toward received. */
    private static function validReceived(string $tenantId, string $orderId): string
    {
        $sum = Database::scalar(
            'SELECT COALESCE(SUM(amount), 0) FROM payments
              WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL',
            ['t' => $tenantId, 'o' => $orderId]
        );

        return Money::money((string) $sum);
    }

    /** Presented shape (camelCase, decimals cast, receivedBy nested) — every caller wants this, never the raw row. */
    private static function find(string $id, string $tenantId): array
    {
        $row = Database::selectOne(
            'SELECT p.*, u.name AS received_by_name
               FROM payments p
               LEFT JOIN users u ON u.id = p.received_by_id
              WHERE p.id = :id AND p.tenant_id = :t',
            ['id' => $id, 't' => $tenantId]
        );

        return $row === null ? throw HttpException::notFound('Payment') : self::present($row);
    }

    private static function present(array $row): array
    {
        $out = \App\Core\Presenter::row($row);

        $out['receivedBy'] = $row['received_by_id'] === null ? null : [
            'id' => $row['received_by_id'],
            'name' => $row['received_by_name'] ?? 'Unknown',
        ];
        unset($out['receivedById'], $out['receivedByName']);

        return $out;
    }
}
