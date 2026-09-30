<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\Money;

/**
 * 2026-09-25 refund register — the ONE authoritative per-order money
 * calculation, shared by CreditNoteService::eligibilityForOrder() (the read
 * screen) and RefundService (the write path's own re-check inside its
 * locked transaction). Neither ever recomputes this independently — the
 * owner's exact formulas, unmodified:
 *
 *   Net invoice          = original invoice − valid (ISSUED) credit notes
 *   Net money retained   = active (non-reversed) payments − completed
 *                           (non-corrected) refunds
 *   Outstanding          = max(net invoice − net money retained, 0)
 *   Refund due           = max(net money retained − net invoice, 0)
 *
 * Deliberately its own class, not a method on CreditNoteService or
 * RefundService — either of those depending on the OTHER for this figure
 * would make them circular; both instead depend on this one, dependency-
 * free calculator. It queries `payments` and `refunds` directly (both are
 * money tables) but writes to neither and imports neither domain service.
 *
 * `paymentsReceived` is intentionally untouched by refunds — it is exactly
 * PaymentService's own SUM(amount) WHERE reversed_at IS NULL, so an original
 * valid payment receipt never appears to change because a refund happened
 * later (the owner's explicit "not a reversal of the original receipt"
 * requirement). Only `netMoneyRetainedAmount` — a NEW figure — nets the two
 * out for the outstanding/refund-due decision itself.
 */
final class OrderFinancialPosition
{
    /**
     * @return array{grossInvoiceAmount:float,activeCreditNoteAmount:float,netReceivableAmount:float,paymentsReceived:float,completedRefundAmount:float,netMoneyRetainedAmount:float,outstandingAmount:float,excessPaidAmount:float,refundDueAmount:float}
     */
    public static function compute(string $tenantId, string $orderId, string $grossInvoiceAmount, string $activeCreditNoteAmount): array
    {
        $paymentsReceived = (string) (Database::scalar(
            'SELECT COALESCE(SUM(amount), 0) FROM payments
              WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL',
            ['t' => $tenantId, 'o' => $orderId]
        ) ?? '0');

        $completedRefundAmount = self::completedRefundAmount($tenantId, $orderId);

        $netReceivableAmount = Money::sub($grossInvoiceAmount, $activeCreditNoteAmount);
        $netMoneyRetainedAmount = Money::sub($paymentsReceived, $completedRefundAmount);

        $rawOutstanding = Money::sub($netReceivableAmount, $netMoneyRetainedAmount);
        $outstandingAmount = Money::compare($rawOutstanding, '0') > 0 ? $rawOutstanding : '0';
        $refundDueAmount = Money::compare($rawOutstanding, '0') < 0 ? Money::sub($netMoneyRetainedAmount, $netReceivableAmount) : '0';

        return [
            'grossInvoiceAmount' => Money::toFloat($grossInvoiceAmount),
            'activeCreditNoteAmount' => Money::toFloat($activeCreditNoteAmount),
            'netReceivableAmount' => Money::toFloat($netReceivableAmount),
            'paymentsReceived' => Money::toFloat($paymentsReceived),
            'completedRefundAmount' => Money::toFloat($completedRefundAmount),
            'netMoneyRetainedAmount' => Money::toFloat($netMoneyRetainedAmount),
            'outstandingAmount' => Money::toFloat($outstandingAmount),
            // Kept for API/frontend backward compatibility — every caller that
            // read this field before refunds existed gets the identical value
            // it always did (before any refund is ever recorded,
            // completedRefundAmount is 0 and this equals the old
            // payments-only figure exactly). It is now simply an alias of
            // refundDueAmount, computed by the SAME formula, never a second
            // independent calculation.
            'excessPaidAmount' => Money::toFloat($refundDueAmount),
            'refundDueAmount' => Money::toFloat($refundDueAmount),
        ];
    }

    /**
     * The exact decimal-string figures (never floats) a caller needs to
     * validate a new refund amount against, inside its own locked
     * transaction — RefundService::recordCompletedRefund() calls this, not
     * compute() above, because it must compare against precise DECIMAL
     * strings, never a float round-tripped through JSON.
     *
     * @return array{netReceivableAmount:string,netMoneyRetainedAmount:string,refundDueAmount:string}
     */
    public static function computeExact(string $tenantId, string $orderId, string $grossInvoiceAmount, string $activeCreditNoteAmount): array
    {
        $paymentsReceived = (string) (Database::scalar(
            'SELECT COALESCE(SUM(amount), 0) FROM payments
              WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL',
            ['t' => $tenantId, 'o' => $orderId]
        ) ?? '0');

        $completedRefundAmount = self::completedRefundAmount($tenantId, $orderId);

        $netReceivableAmount = Money::sub($grossInvoiceAmount, $activeCreditNoteAmount);
        $netMoneyRetainedAmount = Money::sub($paymentsReceived, $completedRefundAmount);
        $rawOutstanding = Money::sub($netReceivableAmount, $netMoneyRetainedAmount);
        $refundDueAmount = Money::compare($rawOutstanding, '0') < 0 ? Money::sub($netMoneyRetainedAmount, $netReceivableAmount) : '0';

        return [
            'netReceivableAmount' => $netReceivableAmount,
            'netMoneyRetainedAmount' => $netMoneyRetainedAmount,
            'refundDueAmount' => $refundDueAmount,
        ];
    }

    /**
     * 2026-09-26 — the collectible position of ONE order, from its own row, as
     * exact decimal strings. The single rule every payment-side surface uses
     * (PaymentService::create()'s limit, the payment card, the Orders list):
     *
     *   basis       = invoices.total_amount once the order is invoiced (the
     *                 frozen, issued billing figure — never the live order
     *                 total, which the 2026-09-05 round-off backfill moved for
     *                 35 historical orders); orders.total_amount before that,
     *                 exactly the pre-invoice advance-payment rule that
     *                 always applied (no credit note or refund can exist
     *                 before an invoice, so nothing else changes there)
     *   net invoice = basis − ISSUED credit notes
     *   retained    = active payments − completed refunds
     *   outstanding = max(net invoice − retained, 0)
     *   refund due  = max(retained − net invoice, 0)
     *
     * Reads payments live (never the paid_amount cache), so it is correct
     * inside a write transaction that has just changed them.
     *
     * @param array{id:string,total_amount:string|float|int} $order
     * @return array{basis:string,invoiced:bool,netInvoice:string,received:string,refunded:string,retained:string,outstanding:string,refundDue:string}
     */
    public static function collectibleExact(string $tenantId, array $order): array
    {
        $orderId = (string) $order['id'];
        $invoiceTotal = Database::scalar(
            'SELECT total_amount FROM invoices WHERE tenant_id = :t AND order_id = :o',
            ['t' => $tenantId, 'o' => $orderId]
        );
        $creditNotes = (string) (Database::scalar(
            "SELECT COALESCE(SUM(total_amount), 0) FROM credit_notes
              WHERE tenant_id = :t AND order_id = :o AND status = 'ISSUED'",
            ['t' => $tenantId, 'o' => $orderId]
        ) ?? '0');
        $received = Money::money((string) (Database::scalar(
            'SELECT COALESCE(SUM(amount), 0) FROM payments
              WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL',
            ['t' => $tenantId, 'o' => $orderId]
        ) ?? '0'));

        return self::position(
            $invoiceTotal === null ? (string) $order['total_amount'] : (string) $invoiceTotal,
            $invoiceTotal !== null,
            $creditNotes,
            $received,
            self::completedRefundAmount($tenantId, $orderId)
        );
    }

    /**
     * The same rule for a page of orders in a FIXED number of queries (never
     * N+1): invoices, issued credit-note sums, and refund sums, each grouped by
     * order. Money received comes from each row's own orders.paid_amount — the
     * cache PaymentService rewrites in the same transaction as every payment
     * write — so a list never needs a payments aggregate.
     *
     * @param list<array<string,mixed>> $orders rows carrying id, total_amount, paid_amount
     * @return array<string,array{basis:string,invoiced:bool,netInvoice:string,received:string,refunded:string,retained:string,outstanding:string,refundDue:string}>
     */
    public static function collectibleForOrders(string $tenantId, array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(fn (array $o): string => (string) $o['id'], $orders)));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([$tenantId], $ids);

        $invoices = [];
        foreach (Database::select("SELECT order_id, total_amount FROM invoices WHERE tenant_id = ? AND order_id IN ($ph)", $params) as $row) {
            $invoices[$row['order_id']] = (string) $row['total_amount'];
        }
        $creditNotes = [];
        foreach (Database::select(
            "SELECT order_id, SUM(total_amount) AS total FROM credit_notes
              WHERE tenant_id = ? AND order_id IN ($ph) AND status = 'ISSUED' GROUP BY order_id",
            $params
        ) as $row) {
            $creditNotes[$row['order_id']] = (string) $row['total'];
        }
        $refunds = [];
        foreach (Database::select(
            "SELECT order_id, SUM(amount) AS total FROM refunds
              WHERE tenant_id = ? AND order_id IN ($ph) AND corrected_at IS NULL GROUP BY order_id",
            $params
        ) as $row) {
            $refunds[$row['order_id']] = (string) $row['total'];
        }

        $out = [];
        foreach ($orders as $order) {
            $id = (string) $order['id'];
            $out[$id] = self::position(
                $invoices[$id] ?? (string) $order['total_amount'],
                isset($invoices[$id]),
                $creditNotes[$id] ?? '0',
                Money::money((string) ($order['paid_amount'] ?? '0')),
                Money::money($refunds[$id] ?? '0')
            );
        }

        return $out;
    }

    /** Every value orders.payment_status can hold (M8 appended the last two). */
    public const SETTLEMENT_STATUSES = ['UNPAID', 'PARTIAL', 'PAID', 'REFUND_DUE', 'CREDITED'];

    /**
     * 2026-09-26 — the order's financial (settlement) status, derived ONLY
     * from a position this class computed — never a second money formula.
     * Kept apart from the order/delivery status. In priority order:
     *
     *   REFUND_DUE  money is owed back to the retailer (refund due > 0),
     *               whatever else is true — a pending refund is never hidden
     *               behind "paid" or "credited".
     *   CREDITED    invoiced, issued credit notes reduced the net invoice to
     *               zero (or below) and no money is retained — nothing was
     *               or is to be collected; never shown as cash "paid".
     *   PAID        nothing left to collect and money retained covers it
     *               (outstanding 0, refund due 0, retained > 0).
     *   PARTIAL     something left to collect and some money retained.
     *   UNPAID      something left to collect and nothing retained (also
     *               retained < 0: refunds exceed payments after a reversal).
     *
     * A zero-value order with no credit note and no payment stays UNPAID —
     * the long-standing behaviour for "no money received" (none exists in
     * production, 2026-09-26).
     *
     * @param array{basis:string,invoiced:bool,netInvoice:string,received:string,refunded:string,retained:string,outstanding:string,refundDue:string} $p
     */
    public static function settlementStatus(array $p): string
    {
        if (Money::compare($p['refundDue'], '0') > 0) {
            return 'REFUND_DUE';
        }
        $credited = Money::compare($p['netInvoice'], $p['basis']) < 0; // at least one issued credit note
        $retained = Money::compare($p['retained'], '0');
        if ($p['invoiced'] && $credited && Money::compare($p['netInvoice'], '0') <= 0 && $retained === 0) {
            return 'CREDITED';
        }
        if (Money::compare($p['outstanding'], '0') === 0 && $retained > 0) {
            return 'PAID';
        }

        return $retained > 0 ? 'PARTIAL' : 'UNPAID';
    }

    /** @return array{basis:string,invoiced:bool,netInvoice:string,received:string,refunded:string,retained:string,outstanding:string,refundDue:string} */
    private static function position(string $basis, bool $invoiced, string $creditNotes, string $received, string $refunded): array
    {
        $netInvoice = Money::sub($basis, $creditNotes);
        $retained = Money::sub($received, $refunded);
        $raw = Money::sub($netInvoice, $retained);

        return [
            'basis' => Money::money($basis),
            'invoiced' => $invoiced,
            'netInvoice' => Money::money($netInvoice),
            'received' => Money::money($received),
            'refunded' => Money::money($refunded),
            'retained' => Money::money($retained),
            'outstanding' => Money::compare($raw, '0') > 0 ? Money::money($raw) : '0.00',
            'refundDue' => Money::compare($raw, '0') < 0 ? Money::money(Money::sub('0', $raw)) : '0.00',
        ];
    }

    /** SUM(amount) over completed, non-corrected refunds only — a corrected row never counts, exactly like a reversed payment. */
    private static function completedRefundAmount(string $tenantId, string $orderId): string
    {
        $sum = Database::scalar(
            'SELECT COALESCE(SUM(amount), 0) FROM refunds
              WHERE tenant_id = :t AND order_id = :o AND corrected_at IS NULL',
            ['t' => $tenantId, 'o' => $orderId]
        );

        return Money::money((string) $sum);
    }
}
