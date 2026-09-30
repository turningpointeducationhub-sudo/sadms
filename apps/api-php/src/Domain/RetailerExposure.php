<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\Money;

/**
 * A retailer's credit EXPOSURE: what they currently owe against their credit limit — as distinct from
 * `retailers.outstanding_amount`, which is a lifetime, never-decreasing running total of DELIVERED value
 * (written only by `OrderService::addOutstanding()` / `creditDeliveredQuantities()`; see those methods'
 * own docblocks). That column is correct as what it is; the defect was reading it as if it were live debt
 * in three places — the credit-limit gate (`OrderService::create()`) and two display surfaces
 * (`DashboardController`'s "Credit available", `RetailerController`'s data feeding `NewOrderPage`'s
 * "Credit remaining"). This class is the ONE place that turns the cumulative column into the derived,
 * point-in-time figure all three now read — never a second stored value, never a second writer.
 *
 * ---------------------------------------------------------------------------------------------------
 * THE CALCULATION IS PER ORDER, FLOORED PER ORDER, THEN SUMMED (2026-09-22 correction — never a single
 * retailer-level subtraction):
 *
 *   exposure(retailer) = Σ over each of the retailer's orders o: GREATEST(creditedValue(o) − retained(o), 0)
 *   retained(o)        = orders.paid_amount(o) − completed (non-corrected) refunds(o)   [2026-09-25 refund register]
 *   creditedValue(o) is capped at net invoice(o) once invoiced                          [2026-09-26 billing basis]
 *
 * An earlier version of this class computed `GREATEST(outstanding_amount − Σ ALL active payments, 0)` once at
 * the retailer level. That is wrong: `PaymentService::create()` allows a payment up to an order's FULL
 * `total_amount` as soon as the order is APPROVED-or-later — well before its actual delivered outcome is
 * known. A retailer can legitimately pay an order in full in advance (e.g. up front, or on dispatch), and
 * then have that order's delivered value come up SHORT (a partial delivery, closed and credit-noted for the
 * remainder). That order now has an "excess" — paid more than it was ever credited with. Reproduced with the
 * real handlers (`test_retailer_exposure.php` checks 11–12): order A paid ₹1,000 in full on dispatch, delivered
 * only ₹600 (closed+credit-noted for the other ₹400); order B delivered ₹400 in full, genuinely unpaid. The
 * retailer-level formula summed to `outstanding 1000 − paid 1000 = 0`, silently letting order A's excess
 * offset order B's real, separate ₹400 debt — a direct violation of "no automatic cross-order allocation." The
 * bug does not need a closure or a credit note to reproduce; an advance payment alone, with the remaining
 * quantity still genuinely pending (no closure, no credit note, no return), already causes it (check 12).
 *
 * The per-order floor fixes this structurally, not by a special case: order A's own term is
 * `GREATEST(600 − 1000, 0) = 0` (its excess is real and stays visible in `payments`, but can never reduce
 * anything else); order B's own term is `GREATEST(400 − 0, 0) = 400`; the sum is 400 — order B's debt is never
 * touched by order A's advance, and no advance ever offsets a DIFFERENT order's debt, at any point in that
 * order's lifecycle, closure or credit note or not.
 *
 * ---------------------------------------------------------------------------------------------------
 * creditedValue(order) — computed fresh at read time, using the ESTABLISHED delivered-value/rounding
 * semantics `OrderService::creditDeliveredQuantities()` itself already uses, never re-invented:
 *
 *   - `OrderService::transition()`'s `$skipDeliveredFinancials` flag makes the two writers of
 *     `outstanding_amount` strictly mutually exclusive per order: a LEGACY whole-order delivery (no `items` in
 *     the driver's request) always credits the full `orders.total_amount` via `addOutstanding()` and writes NO
 *     `delivery_event_items` rows at all (the legacy path is provably all-or-nothing — see the cancellation
 *     guard's own docblock in `OrderService.php`); a QUANTITY-AWARE delivery credits only the accepted value,
 *     incrementally, via `creditDeliveredQuantities()`, and suppresses `addOutstanding()` on the attempt that
 *     completes it. So: if an order has ANY `delivery_event_items` rows, ALL of its credited value came from
 *     the quantity-aware path; if it has NONE, its credited value (if any) came entirely from the legacy path.
 *   - Quantity-aware credited value, per item: `creditDeliveredQuantities()` credits
 *     `Money::money(Money::div(Money::mul(lineTotal, cumulativeQtyAfter), orderedQty))` minus the same formula
 *     at `cumulativeQtyBefore`, once per delivery attempt. Those per-attempt deltas telescope exactly (each
 *     term is rounded by the identical formula the previous attempt's "after" value used as its own "before"),
 *     so recomputing the SAME formula ONCE from the item's FINAL cumulative delivered quantity —
 *     `SUM(delivery_event_items.delivered_qty)` for that item, exactly the quantity
 *     `DeliveryItemProgressService::forOrderItems()` already trusts as "delivered so far" — reproduces the
 *     exact total ever credited, with no rounding drift, across any number of delivery attempts/trips.
 *   - Legacy credited value: `orders.total_amount`, exactly what `addOutstanding()` itself adds.
 *   - Neither RESTOCK returns (7F2) nor closures (7E4) nor credit notes ever change `delivered_qty` on an
 *     existing `delivery_event_items` row (immutable once written) or `orders.total_amount` — none of them
 *     needs, or gets, a special case in this formula.
 *
 * paidValue(order) = `orders.paid_amount` — the SAME transactionally-maintained cache
 * `PaymentService::syncOrderCache()` writes inside the same transaction as every payment create/reverse (its
 * own docblock: "never set independently... recomputed from payments"), so it is always in sync by the time
 * any other transaction can read it. Reading it directly (one column on the already-fetched `orders` row)
 * avoids a second aggregate over `payments` entirely, and per-order-scoped by construction — a payment can
 * never migrate to, or be double-counted against, a different order (`payments.order_id`/`retailer_id` are
 * set once, from the locked order row, at `PaymentService::create()` time, and never reassigned).
 *
 * (2026-09-26: credit notes now enter ONLY through the net-invoice cap above, which never binds in the normal
 * case — the reasoning below still holds for the subtraction itself.)
 * Credit notes remain deliberately excluded from the subtraction, for the same reason established for the
 * retailer-level formula: `DeliveryReconciliationService::closeRemaining()` computes
 * `remaining = ordered − delivered − closed` and requires `closeQty <= remaining`; `CreditNoteService::issue()`
 * requires the cumulative issued quantity to stay `<= closedQty`. A credit note can therefore only ever apply
 * to quantity that was NEVER credited in the first place (only delivered quantity is credited) — subtracting
 * it again would double-credit the retailer for value never charged to `outstanding_amount`.
 *
 * Cancellation needs no special case: `OrderService::transition()`'s CANCELLED branch already refuses to
 * cancel an order with any active payment (pre-existing guard) OR any delivered/returned/closed evidence (the
 * 2026-09-22 cancellation guard) — a cancelled order therefore never has a non-zero `creditedValue` or a
 * non-zero `paidValue`, and contributes exactly 0 to the sum either way.
 *
 * Legacy data: an order created before any of this existed still fits — it either reached DELIVERED with no
 * `delivery_event_items` (legacy credited value = its `total_amount`, exactly what was actually added at the
 * time) or never reached DELIVERED (credited value 0). No historical allocation is invented anywhere in this
 * class; every figure is read from a record that already exists.
 *
 * Query shape: exactly SIX queries regardless of order/retailer count — (1) this tenant's relevant orders
 * (id, retailer_id, total_amount, paid_amount, status), (2) their order_items (id, order_id, quantity,
 * line_total), (3) `SUM(delivered_qty) GROUP BY order_item_id` over `delivery_event_items` for those orders'
 * items only, (4–6) OrderFinancialPosition::collectibleForOrders() — invoices, issued credit-note sums and non-corrected refund sums, each grouped by order. Every value is then combined in PHP with `Money`'s own bcmath helpers — never a multi-row JOIN
 * across `orders`/`order_items`/`delivery_event_items` in one statement, so there is no one-to-many fan-out to
 * double-count through. All three queries are `tenant_id`-scoped, and (for the batched form) additionally
 * constrained to the caller-supplied, already-tenant-scoped retailer id set — no cross-retailer or
 * cross-tenant row can enter any of them.
 * ---------------------------------------------------------------------------------------------------
 */
final class RetailerExposure
{
    /**
     * One retailer. Returns null if the retailer does not exist for this tenant (never guesses).
     *
     * @return array{exposure:string}|null
     */
    public static function forRetailer(string $tenantId, string $retailerId): ?array
    {
        $exists = Database::scalar('SELECT 1 FROM retailers WHERE id = :r AND tenant_id = :t', ['r' => $retailerId, 't' => $tenantId]);
        if ($exists === null) {
            return null;
        }

        return ['exposure' => self::forRetailers($tenantId, [$retailerId])[$retailerId] ?? '0.00'];
    }

    /**
     * Many retailers in ONE fixed set of queries (no N+1 across a paginated list).
     *
     * @param list<string> $retailerIds
     * @return array<string,string> retailerId => exposure. Every id in the input is present in the output
     *         (a retailer with no orders, or an id that does not exist under this tenant, maps to '0.00').
     */
    public static function forRetailers(string $tenantId, array $retailerIds): array
    {
        $out = [];
        foreach (array_values(array_unique($retailerIds)) as $id) {
            $out[$id] = '0.00';
        }
        if ($out === []) {
            return $out;
        }

        $ids = array_keys($out);
        $idPh = implode(',', array_fill(0, count($ids), '?'));

        $orders = Database::select(
            "SELECT id, retailer_id, total_amount, paid_amount, status FROM orders
              WHERE tenant_id = ? AND retailer_id IN ($idPh) AND deleted_at IS NULL",
            array_merge([$tenantId], $ids)
        );
        if ($orders === []) {
            return $out;
        }
        $orderIds = array_column($orders, 'id');
        $orderPh = implode(',', array_fill(0, count($orderIds), '?'));

        $items = Database::select(
            "SELECT id, order_id, quantity, line_total FROM order_items WHERE order_id IN ($orderPh)",
            $orderIds
        );
        $itemsByOrder = [];
        foreach ($items as $item) {
            $itemsByOrder[$item['order_id']][] = $item;
        }

        // SUM(delivered_qty) per order_item — the SAME cumulative-delivered figure
        // DeliveryItemProgressService::forOrderItems() already trusts, scoped to only this batch's orders.
        $deliveredRows = Database::select(
            "SELECT dei.order_item_id, SUM(dei.delivered_qty) AS qty
               FROM delivery_event_items dei
               JOIN delivery_events de ON de.id = dei.delivery_event_id
              WHERE de.tenant_id = ? AND de.order_id IN ($orderPh)
              GROUP BY dei.order_item_id",
            array_merge([$tenantId], $orderIds)
        );
        $deliveredByItem = [];
        foreach ($deliveredRows as $row) {
            $deliveredByItem[$row['order_item_id']] = (string) $row['qty'];
        }

        // 2026-09-25/26 refund register — the shared per-order money rule (OrderFinancialPosition): money
        // retained = paid_amount − completed refunds, and, once invoiced, the net invoice (issued invoice
        // total − issued credit notes). Per order, so one order's refund or excess never touches another's.
        $positions = OrderFinancialPosition::collectibleForOrders($tenantId, $orders);

        foreach ($orders as $order) {
            $orderItems = $itemsByOrder[$order['id']] ?? [];
            $creditedValue = '0';
            $anyDelivered = false;

            foreach ($orderItems as $item) {
                $delivered = $deliveredByItem[$item['id']] ?? null;
                if ($delivered === null) {
                    continue;
                }
                $anyDelivered = true;
                if (Money::compare((string) $item['quantity'], '0') <= 0) {
                    continue; // a zero-quantity line item cannot contribute a value share
                }
                $itemValue = Money::money(Money::div(Money::mul((string) $item['line_total'], $delivered), (string) $item['quantity']));
                $creditedValue = Money::add($creditedValue, $itemValue);
            }

            if (!$anyDelivered) {
                // No delivery_event_items at all for this order -> nothing came from the quantity-aware
                // path. Only a legacy DELIVERED order has ever been credited (its full total_amount);
                // anything earlier in its lifecycle has been credited nothing yet.
                $creditedValue = $order['status'] === 'DELIVERED' ? Money::money((string) $order['total_amount']) : '0.00';
            } else {
                $creditedValue = Money::money($creditedValue);
            }

            $position = $positions[$order['id']];
            // Never expose more than can actually be collected: once invoiced, delivered value is capped at the
            // net invoice. In the normal case delivered value <= net invoice and this changes nothing; it only
            // bites where the frozen invoice total is below the live order total (2026-09-05 round-off orders).
            if ($position['invoiced'] && Money::compare($creditedValue, $position['netInvoice']) > 0) {
                $creditedValue = $position['netInvoice'];
            }
            $orderExposure = self::floor(Money::sub($creditedValue, $position['retained']));

            $out[$order['retailer_id']] = Money::add($out[$order['retailer_id']] ?? '0.00', $orderExposure);
        }

        foreach ($out as $id => $value) {
            $out[$id] = Money::money($value);
        }

        return $out;
    }

    private static function floor(string $value): string
    {
        return Money::compare($value, '0') > 0 ? Money::money($value) : '0.00';
    }
}
