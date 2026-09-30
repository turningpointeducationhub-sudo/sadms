<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Domain\OrderFilter;
use App\Support\Money;

/**
 * Payment / Collection Summary.
 *
 * A flat, one-row-per-order report — deliberately its own controller rather
 * than a thirteenth dimension bolted onto ReportController. That engine
 * groups order_items into aggregate buckets (retailer-wise, product-wise,
 * date-wise); this shows individual orders with their payment state, which
 * is a different shape of question ("which orders are outstanding") than
 * "how much did we sell, sliced by X" — forcing it through GROUP BY would
 * mean either a fake single-row "dimension" or losing the per-order grain
 * the whole report exists to show.
 *
 * Source of truth for every PAYMENT figure here remains orders.paid_amount /
 * orders.payment_status — the transactionally-maintained cache
 * PaymentService keeps in sync on every create/reverse — never a fresh
 * SUM(payments) aggregation per row, and never touched by credit notes
 * (RETAILER_OUTSTANDING_CREDIT_NOTE_POLICY/PAYMENT_STATUS_MUTATED=NO, both
 * unchanged from the Phase 7G2 audit).
 *
 * Vehicle Planning Phase 7G2 — "outstanding"/"balance" now additionally
 * subtracts ISSUED credit notes (REPORT_SCOPE_7G2=COLLECTION_SUMMARY_ONLY;
 * Sales Report/ReportController remains deliberately untouched, still
 * gross, still deferred). total_sales stays GROSS
 * (TOTAL_SALES_POLICY=A — an existing, already-consumed field is never
 * silently redefined) and total_received stays actual cash collected,
 * unreduced by credit notes either way. The status filter and the five
 * status counts read orders.payment_status, which since 2026-09-26 is the
 * SETTLEMENT status (OrderFinancialPosition::settlementStatus(): UNPAID,
 * PARTIAL, PAID, REFUND_DUE, CREDITED — credit-note- and refund-aware,
 * refreshed inside every payment/credit-note/refund write). This supersedes
 * the earlier cash-only PAYMENT_STATUS_COUNT_POLICY, under which an order
 * settled at its net invoice after a credit note showed PARTIAL beside a
 * ₹0.00 balance.
 *
 * Per-order zero floor (Phase 7G2 monetary-safety audit's own
 * COLLECTION_ORDER_NET_FORMULA/COLLECTION_ORDER_OUTSTANDING_FORMULA):
 * netReceivable = GREATEST(total_amount - SUM(ISSUED credit_notes.total_amount), 0);
 * outstanding = GREATEST(netReceivable - paid_amount, 0). The floor is
 * applied PER ORDER, before summing across the filtered set — summing raw
 * (possibly negative, over-paid) balances first and flooring once at the
 * end is provably wrong (two orders, one net-negative/overpaid, one
 * net-positive, would understate the true total_outstanding).
 *
 * The credit-note total is read via a correlated SCALAR subquery
 * (self::ISSUED_CREDIT_SUBQUERY), the exact same technique this file
 * already uses for last_payment_date — never a JOIN to credit_notes, which
 * would multiply order rows the moment an order has more than one ISSUED
 * note.
 *
 * "Which orders count" is OrderFilter::build() — the same tenant/status/
 * date/role/entity WHERE clause Sales Reports and the Order Summary Excel
 * export already share, so this report's numbers can never quietly define
 * "a sale" differently than those two.
 */
final class PaymentReportController
{
    /** = OrderFinancialPosition::SETTLEMENT_STATUSES (2026-09-26: + REFUND_DUE, CREDITED). */
    private const PAYMENT_STATUSES = ['UNPAID', 'PARTIAL', 'PAID', 'REFUND_DUE', 'CREDITED'];

    /**
     * Correlated scalar subquery — total ISSUED credit-note value against
     * one order, aliased `o` in every query site below. Returns exactly
     * one row per outer order regardless of how many credit_notes rows
     * exist for it (zero row multiplication), COALESCEd to 0 so an order
     * with no credit notes contributes nothing rather than NULL-poisoning
     * an arithmetic expression built around it.
     */
    private const ISSUED_CREDIT_SUBQUERY = "COALESCE((SELECT SUM(cn.total_amount) FROM credit_notes cn WHERE cn.order_id = o.id AND cn.status = 'ISSUED'), 0)";

    /**
     * 2026-09-25 refund register — completed (non-corrected) refunds against
     * one order, same correlated-scalar technique as above. Outstanding is
     * computed from net money retained (paid_amount − this), exactly
     * OrderFinancialPosition's formula; orders.paid_amount itself, and
     * therefore totalReceived, stays the raw money-received figure, never
     * reduced by a refund.
     */
    /**
     * 2026-09-26 — billing basis: the issued invoice's own frozen total once
     * the order is invoiced (uq_invoice_order: at most one), the order total
     * before. Same rule as OrderFinancialPosition::collectibleExact(), so this
     * report's balance equals the amount PaymentService will actually accept.
     * totalSales deliberately stays the gross ORDER total (TOTAL_SALES_POLICY).
     */
    private const BILLING_BASIS = 'COALESCE((SELECT inv.total_amount FROM invoices inv WHERE inv.order_id = o.id), o.total_amount)';

    private const REFUNDED_SUBQUERY = 'COALESCE((SELECT SUM(rf.amount) FROM refunds rf WHERE rf.order_id = o.id AND rf.corrected_at IS NULL), 0)';

    /**
     * Entity filters this report actually supports — narrower than
     * OrderFilter::DEFAULT_ENTITY_COLUMNS (which includes categoryId/
     * brandId/productId, resolved against order_items/products columns this
     * query never joins). Passing the default map here would be safe only
     * as long as nobody ever sends those params; passing this narrower one
     * is safe regardless, per OrderFilter's own docblock.
     */
    private const ENTITY_COLUMNS = [
        'retailerId' => 'o.retailer_id',
        'salesExecutiveId' => 'o.sales_executive_id',
    ];

    /** Sort key => the SQL it actually orders by. Computed/joined columns
     *  (retailerName, balance, lastPaymentDate) can't be a bare backtick-
     *  quoted column the way ListQuery::orderBy() assumes, so this report
     *  resolves its own ORDER BY from this fixed allow-list instead of
     *  calling that method — the same safety property (never interpolate a
     *  caller-provided column name), just satisfied by a lookup table
     *  rather than a backtick wrapper. */
    private const SORT_COLUMNS = [
        'orderDate' => 'o.order_date',
        'orderNumber' => 'o.order_number',
        'retailerName' => 'r.shop_name',
        'salespersonName' => 'u.name',
        'totalAmount' => 'o.total_amount',
        'paidAmount' => 'o.paid_amount',
        'paymentStatus' => 'o.payment_status',
        // Vehicle Planning Phase 7G2 — sorts by the SAME credit-aware,
        // zero-floored balance presentRow() actually displays, never the
        // old raw (total-paid) figure, so sort order can never visibly
        // disagree with what is shown.
        'balance' => 'GREATEST(GREATEST(' . self::BILLING_BASIS . ' - ' . self::ISSUED_CREDIT_SUBQUERY . ', 0) - (o.paid_amount - ' . self::REFUNDED_SUBQUERY . '), 0)',
        'lastPaymentDate' => 'last_payment_date',
    ];

    private const JOINS = '
               FROM orders o
               JOIN retailers r ON r.id = o.retailer_id
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users u ON u.id = se.user_id';

    public function summary(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE');

        $filter = OrderFilter::build($request, self::ENTITY_COLUMNS);
        $where = $filter['where'];
        $params = $filter['params'];

        if ($request->query('search') !== null && (string) $request->query('search') !== '') {
            $search = (string) $request->query('search');
            $where[] = '(o.order_number LIKE :s0 OR r.shop_name LIKE :s1 OR r.code LIKE :s2)';
            $params['s0'] = '%' . $search . '%';
            $params['s1'] = '%' . $search . '%';
            $params['s2'] = '%' . $search . '%';
        }

        $paymentStatus = (string) $request->query('paymentStatus', 'ALL');
        if ($paymentStatus !== 'ALL' && in_array($paymentStatus, self::PAYMENT_STATUSES, true)) {
            $where[] = 'o.payment_status = :paymentStatus';
            $params['paymentStatus'] = $paymentStatus;
        }

        $whereSql = implode(' AND ', $where);

        // One aggregate over the full filtered set — never a sum of the
        // current page. total_amount/paid_amount are already exact-decimal
        // DECIMAL columns; a single SQL SUM over them introduces no float
        // error, the same reasoning Money:: exists for is just already
        // satisfied by the column type here.
        //
        // Vehicle Planning Phase 7G2 — total_outstanding is SUM(per-order
        // already-floored outstanding), computed in an inner derived table
        // so GREATEST(...,0) is applied PER ORDER before the outer SUM,
        // never SUM(raw balances) floored once afterward (provably wrong:
        // a net-negative/overpaid order would otherwise silently offset a
        // separate order's own real outstanding balance). total_sales/
        // total_received/the three payment_status counts are completely
        // unaffected by this change — same columns, same meaning as before.
        $summaryRow = Database::selectOne(
            'SELECT
                COALESCE(SUM(t.total_amount), 0) AS total_sales,
                COALESCE(SUM(t.paid_amount), 0) AS total_received,
                COALESCE(SUM(GREATEST(t.net_receivable - (t.paid_amount - t.refunded), 0)), 0) AS total_outstanding,
                COALESCE(SUM(GREATEST((t.paid_amount - t.refunded) - t.net_receivable, 0)), 0) AS total_refund_due,
                COALESCE(SUM(t.payment_status = "PAID"), 0) AS paid_count,
                COALESCE(SUM(t.payment_status = "PARTIAL"), 0) AS partial_count,
                COALESCE(SUM(t.payment_status = "UNPAID"), 0) AS unpaid_count,
                COALESCE(SUM(t.payment_status = "REFUND_DUE"), 0) AS refund_due_count,
                COALESCE(SUM(t.payment_status = "CREDITED"), 0) AS credited_count
             FROM (
                SELECT o.total_amount, o.paid_amount, o.payment_status,
                       GREATEST(' . self::BILLING_BASIS . ' - ' . self::ISSUED_CREDIT_SUBQUERY . ', 0) AS net_receivable,
                       ' . self::REFUNDED_SUBQUERY . ' AS refunded'
                . self::JOINS . "
                WHERE $whereSql
             ) t",
            $params
        ) ?? [];

        $query = new ListQuery($request, array_keys(self::SORT_COLUMNS), 'orderDate', 'desc');
        $sortColumn = self::SORT_COLUMNS[$query->sort ?? 'orderDate'] ?? self::SORT_COLUMNS['orderDate'];
        $direction = strtoupper($query->order) === 'ASC' ? 'ASC' : 'DESC';

        $total = (int) Database::scalar(
            'SELECT COUNT(*)' . self::JOINS . " WHERE $whereSql",
            $params
        );

        $rows = Database::select(
            sprintf(
                'SELECT o.id AS order_id, o.order_number, o.order_date, o.status AS order_status,
                        o.total_amount, o.paid_amount, o.payment_status,
                        %s AS issued_credit_amount,
                        %s AS refunded_amount,
                        %s AS billing_basis,
                        r.id AS retailer_id, r.shop_name AS retailer_name,
                        se.id AS salesperson_id, u.name AS salesperson_name,
                        (SELECT MAX(p.paid_on) FROM payments p
                          WHERE p.order_id = o.id AND p.reversed_at IS NULL) AS last_payment_date
                   %s
                  WHERE %s
                  ORDER BY %s %s, o.id ASC
                  LIMIT %d OFFSET %d',
                self::ISSUED_CREDIT_SUBQUERY,
                self::REFUNDED_SUBQUERY,
                self::BILLING_BASIS,
                self::JOINS,
                $whereSql,
                $sortColumn,
                $direction,
                $query->perPage,
                $query->offset()
            ),
            $params
        );

        Response::json([
            'summary' => [
                'totalSales' => Money::toFloat((string) $summaryRow['total_sales']),
                'totalReceived' => Money::toFloat((string) $summaryRow['total_received']),
                'totalOutstanding' => Money::toFloat((string) $summaryRow['total_outstanding']),
                'totalRefundDue' => Money::toFloat((string) $summaryRow['total_refund_due']),
                'paidCount' => (int) $summaryRow['paid_count'],
                'partialCount' => (int) $summaryRow['partial_count'],
                'unpaidCount' => (int) $summaryRow['unpaid_count'],
                'refundDueCount' => (int) $summaryRow['refund_due_count'],
                'creditedCount' => (int) $summaryRow['credited_count'],
            ],
            'rows' => array_map([$this, 'presentRow'], $rows),
            'pagination' => [
                'page' => $query->page,
                'perPage' => $query->perPage,
                'total' => $total,
                'totalPages' => $query->perPage > 0 ? (int) ceil($total / $query->perPage) : 0,
            ],
        ]);
    }

    private function presentRow(array $row): array
    {
        // Vehicle Planning Phase 7G2 — balance is now GREATEST(GREATEST(
        // total-issuedCredit,0)-paid,0): the same per-order zero-floor
        // formula the aggregate summary above applies, computed here in
        // PHP via Money:: (bcmath) for the single row rather than
        // re-deriving it in SQL a second, potentially-divergent way.
        // issuedCreditAmount is exposed alongside it so a caller can see
        // WHY a balance differs from the plain total-paid figure, never
        // silently.
        $issuedCredit = (string) $row['issued_credit_amount'];
        $basis = (string) $row['billing_basis'];
        $netReceivable = Money::compare(Money::sub($basis, $issuedCredit), '0') > 0
            ? Money::sub($basis, $issuedCredit)
            : '0';
        // 2026-09-25 refund register — net money retained, never paid_amount alone.
        $refunded = (string) $row['refunded_amount'];
        $rawBalance = Money::sub($netReceivable, Money::sub((string) $row['paid_amount'], $refunded));
        $balance = Money::toFloat(Money::money(Money::compare($rawBalance, '0') > 0 ? $rawBalance : '0'));
        $refundDue = Money::toFloat(Money::money(Money::compare($rawBalance, '0') < 0 ? Money::sub('0', $rawBalance) : '0'));

        return [
            'orderId' => $row['order_id'],
            'orderNumber' => $row['order_number'],
            'orderDate' => $row['order_date'],
            'retailerId' => $row['retailer_id'],
            'retailerName' => $row['retailer_name'],
            'salespersonId' => $row['salesperson_id'],
            'salespersonName' => $row['salesperson_name'],
            'orderStatus' => $row['order_status'],
            'totalAmount' => Money::toFloat((string) $row['total_amount']),
            'billingTotal' => Money::toFloat($basis),
            'paidAmount' => Money::toFloat((string) $row['paid_amount']),
            'issuedCreditAmount' => Money::toFloat($issuedCredit),
            'completedRefundAmount' => Money::toFloat($refunded),
            'balance' => $balance,
            'refundDue' => $refundDue,
            'paymentStatus' => $row['payment_status'],
            'lastPaymentDate' => $row['last_payment_date'],
        ];
    }
}
