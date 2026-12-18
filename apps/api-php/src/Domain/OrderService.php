<?php declare(strict_types=1);

namespace App\Domain;

use App\Support\Clock;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Gst;
use App\Support\Money;
use App\Support\Uuid;

// Loaded explicitly (not only via the autoloader) because several test harnesses require OrderService.php
// directly without registering src/autoload.php; raiseInvoice() needs this class on every dispatch.
require_once __DIR__ . '/InvoiceIssueSnapshot.php';

/**
 * Order lifecycle.
 *
 * Two rules shape everything here:
 *
 *  1. AN ORDER IS A SNAPSHOT. Prices, GST rates, weights and names are copied
 *     onto the line at the moment of ordering. Referencing the live product
 *     instead would mean editing a price silently rewrites the value of every
 *     historical invoice.
 *
 *  2. SIDE EFFECTS BELONG TO TRANSITIONS, NOT TO EDITS. Stock moves on
 *     dispatch; target achievement moves on delivery; an invoice is raised
 *     once. Each happens inside the same transaction as the status change, so
 *     a crash cannot leave stock deducted for an order that never shipped.
 */
final class OrderService
{
    /**
     * @param array<int,array{productId:string,quantity:string,discountPercent?:string}> $items
     * @param ?string $submissionKey P29b — one key per intended order, chosen by the form. Stored on the order (unique per
     *        company), so a retry of a request whose answer never arrived finds the order it already created
     *        (findSubmission()) instead of placing it twice. Null: no key, behaviour exactly as before.
     */
    public static function create(string $retailerId, array $items, ?string $notes, ?string $expectedDate, ?string $submissionKey = null): string
    {
        if ($items === []) {
            throw HttpException::businessRule('items', 'An order must contain at least one product.');
        }

        $productIds = array_column($items, 'productId');
        if (count(array_unique($productIds)) !== count($productIds)) {
            // Two lines for the same product each pass the stock check
            // individually and fail it in aggregate.
            throw HttpException::businessRule('items', 'The same product appears more than once. Combine the quantities.');
        }

        return Database::transaction(static function () use ($retailerId, $items, $notes, $expectedDate, $submissionKey): string {
            $tenantId = Auth::tenantId();

            $retailer = Database::selectOne(
                'SELECT r.*, pl.id AS price_list_id_resolved
                   FROM retailers r
                   LEFT JOIN price_lists pl ON pl.id = r.price_list_id AND pl.deleted_at IS NULL
                  WHERE r.id = :id AND r.tenant_id = :t AND r.deleted_at IS NULL',
                ['id' => $retailerId, 't' => $tenantId]
            );

            if ($retailer === null) {
                throw HttpException::notFound('Retailer');
            }
            if ((int) $retailer['is_active'] !== 1) {
                throw HttpException::businessRule('retailerId', 'This retailer is inactive and cannot be ordered for.');
            }

            $tenant = Database::selectOne('SELECT state_code FROM tenants WHERE id = :id', ['id' => $tenantId]);

            $address = Database::selectOne(
                'SELECT * FROM retailer_addresses WHERE retailer_id = :id ORDER BY is_default DESC LIMIT 1',
                ['id' => $retailerId]
            );

            // Place of supply decides CGST+SGST versus IGST.
            $deliveryState = $address['state_code'] ?? $tenant['state_code'];
            $interState = Gst::isInterState($tenant['state_code'], $deliveryState);

            $lines = [];

            // P28c (D-2) — lock the ordered products' rows, in id order, before measuring availability. A trip
            // reconciliation correction that reduces stock holds the same row lock from its availability check to its
            // commit, so the two serialise: whichever commits first is seen by the other's check, and an order is never
            // accepted against stock a correction is removing (nor a correction allowed to remove stock an order in
            // flight has just been promised). Id order keeps two orders for the same products from deadlocking.
            $lockIds = array_values(array_unique(array_map(static fn ($i): string => (string) ($i['productId'] ?? ''), $items)));
            sort($lockIds, SORT_STRING);
            Database::select(
                'SELECT id FROM products WHERE tenant_id = ? AND id IN (' . implode(',', array_fill(0, count($lockIds), '?')) . ') ORDER BY id FOR UPDATE',
                array_merge([$tenantId], $lockIds)
            );

            foreach ($items as $item) {
                $product = Database::selectOne(
                    'SELECT p.*, u.code AS unit_code, tr.rate AS tax_rate, tr.cess_rate
                       FROM products p
                       JOIN units u ON u.id = p.unit_id
                       JOIN tax_rates tr ON tr.id = p.tax_rate_id
                      WHERE p.id = :id AND p.tenant_id = :t AND p.deleted_at IS NULL',
                    ['id' => $item['productId'], 't' => $tenantId]
                );

                if ($product === null) {
                    throw HttpException::businessRule('items', 'One of the selected products is unavailable.');
                }
                if ((int) $product['is_active'] !== 1) {
                    throw HttpException::businessRule('items', '"' . $product['name'] . '" is not currently active.');
                }

                $quantity = (string) $item['quantity'];

                if (Money::compare($quantity, '0') <= 0) {
                    throw HttpException::businessRule('items', 'Quantity must be greater than zero.');
                }
                if (Money::compare($quantity, (string) $product['min_order_qty']) < 0) {
                    throw HttpException::businessRule('items',
                        '"' . $product['name'] . '" has a minimum order quantity of ' . $product['min_order_qty'] . '.');
                }
                /*
                 * Measured against what is free to sell, not what is on the
                 * shelf. stock_qty does not move until dispatch, so checking
                 * it accepts the same quantity from as many orders as care to
                 * ask for it and defers the collision to the warehouse.
                 *
                 * Inside the order transaction, so two orders racing for the
                 * last of something cannot both read "enough" before either
                 * writes its items.
                 */
                $available = Stock::availableFor((string) $product['id'], $tenantId);

                if (Money::compare($available, $quantity) < 0) {
                    throw HttpException::conflict(
                        'Only ' . Money::weight($available) . ' of "' . $product['name']
                        . '" is available. ' . $product['stock_qty'] . ' is in stock, the rest is on orders'
                        . ' waiting to be dispatched.');
                }

                // A price list attached to the retailer overrides the default.
                $override = $retailer['price_list_id']
                    ? Database::scalar(
                        'SELECT price FROM price_list_items WHERE price_list_id = :pl AND product_id = :p',
                        ['pl' => $retailer['price_list_id'], 'p' => $product['id']])
                    : null;

                $unitPrice = (string) ($override ?? $product['retailer_price']);
                $discountPercent = (string) ($item['discountPercent'] ?? '0');

                $gross = Money::mul($quantity, $unitPrice);
                $discountAmount = Money::money(Money::div(Money::mul($gross, $discountPercent), '100'));

                $tax = Gst::line(
                    $quantity, $unitPrice, $discountAmount,
                    (string) $product['tax_rate'], (string) $product['cess_rate'],
                    (int) $product['is_tax_inclusive'] === 1, $interState
                );

                $lineWeight = Money::weight(Money::mul($quantity, (string) $product['weight_kg']));
                $lineVolume = Money::weight(Money::mul($quantity, (string) $product['volume_ltr']));

                $lines[] = [
                    'id' => Uuid::v4(),
                    'product_id' => $product['id'],
                    // Snapshot: these must not change when the product does.
                    'product_name' => $product['name'],
                    'sku' => $product['sku'],
                    'hsn_code' => $product['hsn_code'],
                    'unit_code' => $product['unit_code'],
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'mrp' => $product['mrp'],
                    'discount_percent' => $discountPercent,
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $product['tax_rate'],
                    'cess_rate' => $product['cess_rate'],
                    'taxable_amount' => $tax['taxableAmount'],
                    'cgst_amount' => $tax['cgstAmount'],
                    'sgst_amount' => $tax['sgstAmount'],
                    'igst_amount' => $tax['igstAmount'],
                    'cess_amount' => $tax['cessAmount'],
                    'line_total' => $tax['lineTotal'],
                    'weight_kg' => $lineWeight,
                    'volume_ltr' => $lineVolume,
                    // Bag-equivalence snapshot: whatever the product's config
                    // says right now, frozen onto the line. A later edit to
                    // the product's Bag size must never reach back and change
                    // what this order already sold.
                    'bag_size_kg' => $product['bag_size_kg'],
                    'bag_size_pieces' => $product['bag_size_pieces'],
                ];
            }

            $totals = self::aggregateTotals($lines);

            // Credit limit, checked at capture rather than at dispatch: the
            // time to refuse an order is while the rep is still in the shop.
            //
            // Checked against EXPOSURE (RetailerExposure::forRetailer(), 2026-09-22), never the raw
            // retailers.outstanding_amount column directly: that column is a lifetime, never-decreasing
            // total of delivered value (see addOutstanding()/creditDeliveredQuantities() below), so
            // comparing IT to the limit meant a retailer who had fully paid every order they were ever
            // delivered could still be refused a new one. Exposure = outstanding_amount minus this
            // retailer's own active (non-reversed) payments, floored at zero — see that class's own
            // docblock for why credit notes are deliberately NOT part of this subtraction.
            $limit = (string) $retailer['credit_limit'];
            if (Money::compare($limit, '0') > 0) {
                // $retailer was already found above, in this same transaction, so this cannot be null.
                $exposureRow = RetailerExposure::forRetailer($tenantId, $retailerId);
                if ($exposureRow === null) {
                    throw HttpException::notFound('Retailer');
                }
                $projected = Money::add($exposureRow['exposure'], $totals['total']);

                if (Money::compare($projected, $limit) > 0) {
                    throw HttpException::businessRule('retailerId',
                        'This order takes ' . $retailer['shop_name'] . ' to ' . Money::money($projected)
                        . ' against a credit limit of ' . Money::money($limit)
                        . '. Collect payment or raise the limit first.');
                }
            }

            $orderId = Uuid::v4();

            Database::insert('orders', [
                'id' => $orderId,
                'tenant_id' => $tenantId,
                'retailer_id' => $retailerId,
                'sales_executive_id' => Auth::role() === 'SALES_EXECUTIVE'
                    ? Auth::salesExecutiveId()
                    : $retailer['sales_executive_id'],
                'placed_by_user_id' => Auth::id(),
                'delivery_address_id' => $address['id'] ?? null,
                'order_number' => DocumentNumber::next($tenantId, 'PURCHASE_ORDER', 'SO'),
                'status' => 'PENDING',
                'source' => match (Auth::role()) {
                    'RETAILER' => 'RETAILER_DIRECT',
                    'SALES_EXECUTIVE' => 'SALES_EXECUTIVE',
                    default => 'ADMIN',
                },
                'expected_date' => $expectedDate,
                'subtotal' => Money::money($totals['subtotal']),
                'discount_amount' => Money::money($totals['discount']),
                'taxable_amount' => Money::money($totals['taxable']),
                'cgst_amount' => Money::money($totals['cgst']),
                'sgst_amount' => Money::money($totals['sgst']),
                'igst_amount' => Money::money($totals['igst']),
                'cess_amount' => Money::money($totals['cess']),
                'round_off' => $totals['roundOff'],
                'total_amount' => $totals['total'],
                'total_weight_kg' => Money::weight($totals['weight']),
                'total_volume_ltr' => Money::weight($totals['volume']),
                'total_quantity' => Money::weight($totals['quantity']),
                'item_count' => count($lines),
                'notes' => $notes,
            ] + ($submissionKey === null ? [] : ['submission_key' => $submissionKey]));

            foreach ($lines as $line) {
                Database::insert('order_items', ['order_id' => $orderId] + $line);
            }

            Database::insert('order_status_history', [
                'id' => Uuid::v4(),
                'order_id' => $orderId,
                'changed_by_user_id' => Auth::id(),
                'from_status' => null,
                'to_status' => 'PENDING',
                'remarks' => 'Order placed',
            ]);

            return $orderId;
        });
    }

    /**
     * P29b — the order an earlier attempt of this same submission already created, or null if none did.
     *
     * A phone that loses the answer to "Place order" (timeout, dropped connection, the screen failing mid-save) cannot
     * know whether the order exists; the form retries with the same key and gets that order back. The key is only
     * honoured for the same person, the same shop and the same lines — anything else carrying it is refused, never
     * answered with another order.
     *
     * @param array<int,array{productId:string,quantity:string}> $items
     */
    public static function findSubmission(string $submissionKey, string $retailerId, array $items): ?string
    {
        $order = Database::selectOne(
            'SELECT id, retailer_id, placed_by_user_id FROM orders WHERE tenant_id = :t AND submission_key = :k',
            ['t' => Auth::tenantId(), 'k' => $submissionKey]
        );

        if ($order === null) {
            return null;
        }

        $stored = [];
        foreach (Database::select('SELECT product_id, quantity FROM order_items WHERE order_id = :o', ['o' => $order['id']]) as $line) {
            $stored[(string) $line['product_id']] = number_format((float) $line['quantity'], 3, '.', '');
        }

        $sent = [];
        foreach ($items as $item) {
            $sent[(string) ($item['productId'] ?? '')] = number_format((float) ($item['quantity'] ?? 0), 3, '.', '');
        }

        ksort($stored);
        ksort($sent);

        if ($order['placed_by_user_id'] !== Auth::id() || $order['retailer_id'] !== $retailerId || $stored !== $sent) {
            throw new HttpException('SUBMISSION_KEY_REUSED',
                'This order form was already used for a different order. Reload the page and enter the order again.', 409);
        }

        return (string) $order['id'];
    }

    /**
     * @param bool $skipDeliveredFinancials Vehicle Planning Phase 7C —
     *     quantity-aware partial delivery. Every existing caller omits this
     *     (default false) and gets the exact original, unconditional
     *     full-order credit below — this parameter changes nothing for any
     *     of them. Only DriverPortalService's quantity-aware delivery-write
     *     path ever passes true, and only on the one attempt that resolves
     *     an order's cumulative delivered quantity to its full ordered
     *     quantity. By that point every unit's commercial value has already
     *     been credited incrementally, attempt-by-attempt, via
     *     self::creditDeliveredQuantities() (see that method's own doc
     *     comment for the exact telescoping-value proof that those
     *     increments sum to this order's full total_amount, once, with no
     *     drift). Without this suppression, reaching DELIVERED via the
     *     quantity-aware path would silently ALSO run
     *     creditTargets()/addOutstanding() below for the FULL order total,
     *     double-crediting on top of everything already incrementally
     *     credited — see docs/PHASE7C_PRE_IMPLEMENTATION_AUDIT.md sections
     *     3 and 6 for why this could not safely be left unmodified.
     */
    public static function transition(string $orderId, string $toStatus, ?string $remarks, bool $skipDeliveredFinancials = false, bool $physicalReturnConfirmed = false,
        bool $officeTripResolution = false, bool $vehiclePlanDispatch = false): void
    {
        Database::transaction(static function () use ($orderId, $toStatus, $remarks, $skipDeliveredFinancials, $physicalReturnConfirmed, $officeTripResolution, $vehiclePlanDispatch): void {
            $tenantId = Auth::tenantId();

            /*
             * Lock the order row first.
             *
             * Without it, two requests arriving together both read PACKED,
             * both find PACKED -> DISPATCHED legal, and both proceed: two
             * history rows, two stock movements, one shipment. A double-click
             * is enough to cause it.
             */
            $order = Database::lockRow('orders', $orderId, $tenantId);

            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }

            $from = $order['status'];

            if (!OrderStatus::canTransition($from, $toStatus)) {
                throw HttpException::businessRule('status',
                    'An order cannot move from ' . strtolower(str_replace('_', ' ', $from))
                    . ' to ' . strtolower(str_replace('_', ' ', $toStatus)) . '.');
            }

            /*
             * P28b — an order that went out on vehicle trips is moved to Out for Delivery / Delivered only while it is on
             * a DISPATCHED trip (the driver's screens, inside that trip). Once its trips are over and it is not out again
             * (received back, closed, or released and waiting for the next trip), a manual status change would claim a
             * delivery that did not happen — and Delivered would credit targets and the retailer's outstanding. Checked
             * here, after the order row lock, so no screen (or an old browser tab) can bypass it. The one internal caller
             * allowed past it is advanceAttemptedDispatch(), the status step Close / Release record themselves.
             */
            if (!$officeTripResolution) {
                $tripRefusal = self::tripStatusRefusal($order, $toStatus);
                if ($tripRefusal !== null) {
                    throw HttpException::conflict($tripRefusal);
                }
            }

            /*
             * P28d — once the loading gate is live, an order on a DRAFT or PLANNED vehicle plan leaves only with that plan's
             * Dispatch Vehicle, which checks its loading confirmation. The generic status endpoint (any screen, or an older
             * browser tab) would otherwise send it out — stock and invoice — around the check. Checked after the order row
             * lock; the membership rows are read with a shared lock, so a concurrent Add Order (plan lock, then this order's
             * lock) is either already visible here or waits and then finds the order dispatched and ineligible. Orders never
             * put on a vehicle plan keep the generic Dispatched button exactly as before.
             */
            if ($toStatus === 'DISPATCHED' && !$vehiclePlanDispatch) {
                $planRefusal = self::loadingGatePlanRefusal($order);
                if ($planRefusal !== null) {
                    throw HttpException::conflict($planRefusal);
                }
                // P35 — when THIS order's company has "dispatch only through a vehicle plan" switched on, orders NOT on a
                // plan lose the generic Dispatched button too: an order leaves the godown (stock out, invoice — both at
                // DISPATCHED) only with a vehicle and driver, through its plan's Dispatch Vehicle (Start Delivery Run).
                // Out for Delivery follows Dispatched, so it is covered too. Switch off (the default) = pre-P35 behaviour.
                if (self::vehiclePlanRequired((string) $order['tenant_id'])) {
                    throw HttpException::conflict(self::vehiclePlanRequiredMessage((string) $order['order_number']));
                }
            }

            /*
             * 2026-09-29 handover finding OBS-10 (proposed rule, pending client review): a SALES_EXECUTIVE or RETAILER
             * may cancel only before dispatch and only while no tax invoice exists. Checked here, after the row lock,
             * so a dispatch committing between the controller's read and this point cannot slip through. Office
             * (SUPER_ADMIN) cancellation is unchanged.
             */
            if ($toStatus === 'CANCELLED' && Auth::check() && in_array(Auth::role(), OrderStatus::FIELD_ROLES, true)) {
                $invoiced = Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :id', ['id' => $orderId]);
                if (!in_array($from, OrderStatus::FIELD_CANCELLABLE_FROM, true) || (int) $invoiced > 0) {
                    throw HttpException::forbidden(
                        'This order has already been dispatched or invoiced. Please ask the office to handle it.');
                }
            }

            /*
             * 2026-09-29 handover finding OBS-2: once any item-level delivery quantity is recorded for this order,
             * its delivered value, target achievement and outstanding total have been credited attempt by attempt
             * (creditDeliveredQuantities()). A DELIVERED transition that would credit the WHOLE order again — the
             * generic status endpoint, or the driver's whole-order delivery request — is refused. The item-level
             * driver path passes $skipDeliveredFinancials = true and is unaffected.
             */
            if ($toStatus === 'DELIVERED' && !$skipDeliveredFinancials && self::hasItemLevelDelivery($tenantId, $orderId)) {
                throw HttpException::conflict(
                    'Part of this order was delivered item by item. Finish it through Delivery Reconciliation '
                    . '(deliver the remainder on a trip, or close it) instead of marking the whole order delivered.');
            }

            /*
             * A rate change still awaiting a decision must resolve before the
             * order does — approving the order first would let it move to
             * fulfilment on a price nobody has actually agreed to yet.
             * CANCELLED/REJECTED are deliberately not blocked here: a
             * disputed rate is exactly the kind of order someone may want
             * to cancel outright rather than wait on.
             */
            if ($toStatus === 'APPROVED') {
                $pendingRate = Database::scalar(
                    'SELECT COUNT(*) FROM order_rate_change_requests WHERE order_id = :id AND status = "PENDING"',
                    ['id' => $orderId]
                );

                if ((int) $pendingRate > 0) {
                    throw HttpException::businessRule('status',
                        'This order has a rate change request awaiting a decision.');
                }
            }

            $now = Clock::utc();
            $updates = ['status' => $toStatus];

            if ($toStatus === 'APPROVED') {
                $updates['approved_at'] = $now;
                $updates['approved_by_user_id'] = Auth::id();
            }

            // Stock leaves the building on dispatch, not on approval: an
            // approved order can still be cancelled with nothing having moved.
            if ($toStatus === 'DISPATCHED') {
                $updates['dispatched_at'] = $now;
                self::deductStock($order);
                self::raiseInvoice($order, $now);
            }

            if ($toStatus === 'DELIVERED') {
                $updates['delivered_at'] = $now;
                if (!$skipDeliveredFinancials) {
                    self::creditTargets($order);
                    self::addOutstanding($order);
                }
            }

            /*
             * A cancelled order with money already collected against it
             * would leave that payment attached to nothing meaningful —
             * reverse it first (PaymentService::reverse()), then cancel.
             * REJECTED needs no equivalent check: it is only reachable from
             * PENDING (OrderStatus::TRANSITIONS), and PENDING is not a
             * payment-eligible status (PaymentService::create()), so a
             * rejected order can never have a payment to begin with.
             */
            if ($toStatus === 'CANCELLED') {
                $received = Database::scalar(
                    'SELECT COALESCE(SUM(amount), 0) FROM payments
                      WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL',
                    ['t' => $tenantId, 'o' => $orderId]
                );

                if (Money::compare((string) $received, '0') > 0) {
                    throw HttpException::conflict('Reverse existing payment(s) before cancelling this order.');
                }
            }

            /*
             * restoreStock() below always credits the FULL ordered quantity back — correct only when NOTHING has
             * happened to the dispatched stock since. That stops being true the moment any of these exist for the
             * order, because each already accounts for part of the ordered quantity outside restoreStock()'s
             * all-or-nothing assumption:
             *   - delivery_event_items.delivered_qty > 0 — some quantity is physically with the customer, not in
             *     the warehouse to "restore".
             *   - delivery_rejection_returns, unreversed — a rejected quantity was already resolved, either
             *     physically restocked (RESTOCK — crediting it again here would double it) or destroyed/lost
             *     (WRITTEN_OFF — it was never back in the warehouse to restore at all).
             *   - partial_delivery_closures, unreversed — a remainder was formally written off as an undeliverable
             *     shortfall (Close remaining quantity); it never came back either.
             * Scoped to DISPATCHED/OUT_FOR_DELIVERY, the same "did stock actually leave" condition restoreStock()
             * itself is guarded by below — for any earlier status none of these tables can hold a row for this
             * order, so the extra reads would be pure overhead.
             *
             * The LEGACY delivery path (no `items` in the request — DriverPortalService::deliverOrder(), the only
             * path every currently-deployed Driver app has ever used) cannot produce a state this blocks: it is
             * all-or-nothing, moving DISPATCHED/OUT_FOR_DELIVERY straight to DELIVERED (a status
             * OrderStatus::TRANSITIONS never allows into CANCELLED) in the very same transaction, or leaving a
             * FAILED delivery_events row that writes no delivery_event_items at all. So a plain "reverse the
             * dispatch, nothing has happened since" cancellation — the only kind that legacy path can ever leave
             * behind — is exactly what this check leaves alone.
             *
             * Race safety: every writer of these three tables (this method, DriverPortalService::deliverOrder(),
             * DeliveryReturnService::receiveReturn(), DeliveryReconciliationService::closeRemaining()) locks this
             * SAME `orders` row (Database::lockRow(), above) before touching anything else, so a concurrent
             * delivery/return/closure and a concurrent cancel always serialize on that lock — whichever commits
             * first is what this check (and restoreStock() below) sees; there is no window where a genuinely
             * concurrent request bypasses it.
             */
            /*
             * P28b — dispatched-order cancellation guard (DESIGN §15.5–15.6). restoreStock() below credits the full
             * ordered quantity without anyone counting the goods, so once goods went out on a vehicle trip the
             * physical path is: complete the trip, receive the goods (Trip Stock Reconciliation / Receive Rejected
             * Return), then Close Remaining Quantity and a credit note. Checked under this order's row lock — every
             * receipt locks the same row, so a cancel and a receipt always serialize. The P26 checks below still apply.
             * One exception, so no older order is stranded: an order whose only vehicle trips were completed BEFORE
             * P28b (no expected-return record exists for them) with nothing pending on an attempt line may still be
             * cancelled, but only with an explicit "goods physically back at the godown" confirmation.
             */
            $legacyCancel = null;
            if ($toStatus === 'CANCELLED' && in_array($from, ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
                $guard = self::cancellationGuard($order, true);
                if ($guard['mode'] === 'REFUSED' || ($guard['mode'] === 'LEGACY_CONFIRM' && !$physicalReturnConfirmed)) {
                    throw HttpException::conflict($guard['message']);
                }
                if ($guard['mode'] === 'LEGACY_CONFIRM') {
                    $reason = trim((string) $remarks);
                    if (mb_strlen($reason) < self::LEGACY_CANCEL_REASON_MIN) {
                        throw HttpException::validation(['remarks' => ['Give the reason for cancelling and how the goods were counted (at least '
                            . self::LEGACY_CANCEL_REASON_MIN . ' characters).']]);
                    }
                    $remarks = $reason . ' [Confirmed by admin: goods counted and physically back at the godown]';
                    $legacyCancel = $guard;
                }
            }

            if ($toStatus === 'CANCELLED' && in_array($from, ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
                $deliveredQty = Database::scalar(
                    'SELECT COALESCE(SUM(dei.delivered_qty), 0)
                       FROM delivery_event_items dei
                       JOIN delivery_events de ON de.id = dei.delivery_event_id
                      WHERE de.tenant_id = :t AND de.order_id = :o',
                    ['t' => $tenantId, 'o' => $orderId]
                );
                $returnCount = Database::scalar(
                    'SELECT COUNT(*) FROM delivery_rejection_returns
                      WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL',
                    ['t' => $tenantId, 'o' => $orderId]
                );
                $closureCount = Database::scalar(
                    'SELECT COUNT(*) FROM partial_delivery_closures
                      WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL',
                    ['t' => $tenantId, 'o' => $orderId]
                );

                if (Money::compare((string) $deliveredQty, '0') > 0 || (int) $returnCount > 0 || (int) $closureCount > 0) {
                    throw HttpException::conflict(
                        'Part of this order has already been delivered, returned or closed. Use Close remaining '
                        . 'quantity or Receive return to resolve what is left, instead of cancelling the order.');
                }
            }

            if ($toStatus === 'CANCELLED' || $toStatus === 'REJECTED') {
                $updates['cancelled_at'] = $now;
                $updates['cancel_reason'] = $remarks;

                // Only return stock if it actually left. Cancelling a PENDING
                // order must not credit stock that was never deducted.
                if (in_array($from, ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
                    self::restoreStock($order);
                }
            }

            Database::update('orders', $updates, 'id = :id AND tenant_id = :t',
                ['id' => $orderId, 't' => $tenantId]);

            Database::insert('order_status_history', [
                'id' => Uuid::v4(),
                'order_id' => $orderId,
                'changed_by_user_id' => Auth::id(),
                'from_status' => $from,
                'to_status' => $toStatus,
                'remarks' => $remarks,
            ]);

            // P28b legacy cancellation exception: written in THIS transaction (not the best-effort Audit::record), so
            // the cancellation and its audit entry commit together or not at all.
            if ($legacyCancel !== null) {
                Database::insert('audit_logs', [
                    'id' => Uuid::v4(),
                    'tenant_id' => $tenantId,
                    'user_id' => Auth::id(),
                    'action' => 'order_cancelled_legacy_physical_return_confirmed',
                    'entity_type' => 'order',
                    'entity_id' => $orderId,
                    'description' => mb_substr('Cancelled ' . $order['order_number'] . ' under the pre-P28b trip exception: admin confirmed the goods were counted and are physically back at the godown. Reason: ' . trim((string) $remarks), 0, 500),
                    'changes' => json_encode(['physicalReturnConfirmed' => true, 'fromStatus' => $from, 'trips' => $legacyCancel['trips'],
                        'goLiveAt' => $legacyCancel['goLiveAt'], 'stockRestored' => $legacyCancel['restoreLines']], JSON_THROW_ON_ERROR),
                    'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                ]);
            }

            self::notify($order, $toStatus);
        });
    }

    /**
     * P26, finding L-02. A driver's "Cancel Delivery" (or any attempt that delivered nothing) on the FIRST trip is
     * an attempt only: by design it leaves the order DISPATCHED, with its goods pending return (P21). The office's
     * two follow-ups for that state — Close Remaining Quantity and Release for Re-planning — both require
     * OUT_FOR_DELIVERY, so before this the order could only be unstuck by pressing "Out for Delivery" by hand.
     *
     * True when the order is DISPATCHED and at least one delivery attempt has been recorded for it — the one case
     * those two office actions may now start from. They then call advanceAttemptedDispatch() as their first write,
     * which is exactly that manual step, done inside the office action's own transaction: same transition, same
     * history row, rolled back if the action fails. Never CANCELLED, never a stock, invoice or money change.
     */
    public static function isDispatchedWithAttempt(array $order): bool
    {
        if ($order['status'] !== 'DISPATCHED') {
            return false;
        }

        if (Database::scalar('SELECT 1 FROM delivery_events WHERE tenant_id = :t AND order_id = :o LIMIT 1',
            ['t' => $order['tenant_id'], 'o' => $order['id']]) !== null) {
            return true;
        }

        // P28b — or every vehicle trip it went out on is over and it is not out again (never attempted: recorded as
        // expected back at completion, or completed before P28b). A manual Out for Delivery is refused for such an order
        // (tripStatusRefusal), so Close / Release start from DISPATCHED instead — not while recovery mode pauses all
        // trip-reconciliation writes.
        return self::tripStatusRefusal($order, 'OUT_FOR_DELIVERY') !== null && self::p28bWritesMode() !== 'ALL_PAUSED';
    }

    /**
     * P28b — why a manual Out for Delivery / Delivered is refused for this order, or null when allowed: the order went
     * out on at least one vehicle trip and is not on a DISPATCHED trip now. Orders never put on a vehicle trip (generic
     * Dispatched button) are unchanged.
     */
    public static function tripStatusRefusal(array $order, string $toStatus): ?string
    {
        if (!in_array($toStatus, ['OUT_FOR_DELIVERY', 'DELIVERED'], true)) {
            return null;
        }
        $row = Database::selectOne(
            "SELECT COALESCE(SUM(vp.dispatched_at IS NOT NULL), 0) AS went_out, COALESCE(SUM(vp.status = 'DISPATCHED'), 0) AS out_now,
                    MAX(CASE WHEN vp.dispatched_at IS NOT NULL THEN vp.plan_number END) AS last_trip
               FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = :t AND vpo.order_id = :o AND vpo.removed_at IS NULL",
            ['t' => $order['tenant_id'], 'o' => $order['id']]
        );
        if ((int) ($row['went_out'] ?? 0) === 0 || (int) ($row['out_now'] ?? 0) > 0) {
            return null;
        }

        return 'This order went out on trip ' . $row['last_trip'] . ', which is over, and it is not out on a trip now, so it cannot be marked '
            . ($toStatus === 'DELIVERED' ? 'Delivered' : 'Out for Delivery') . ' by hand. Use Delivery Reconciliation (Close Remaining Quantity, or '
            . 'Release for Re-planning — it is then delivered on its next trip).';
    }

    /**
     * P28d — refusal text when the loading gate is live and this order is an active member of a DRAFT or PLANNED vehicle
     * plan; null otherwise (also on databases without M14, which have no gate). Local, like p28bWritesMode(): older suites
     * load this file on its own.
     */
    private static function loadingGatePlanRefusal(array $order): ?string
    {
        try {
            $gate = Database::scalar('SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1');
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }

            return null;
        }
        if ($gate === null || $gate === false) {
            return null;
        }
        $plan = Database::selectOne(
            "SELECT vp.plan_number, vp.status FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = :t AND vpo.order_id = :o AND vpo.removed_at IS NULL AND vp.status IN ('DRAFT','PLANNED')
              LIMIT 1 LOCK IN SHARE MODE",
            ['t' => $order['tenant_id'], 'o' => $order['id']]
        );
        if ($plan === null) {
            return null;
        }

        return 'Order ' . $order['order_number'] . ' is on vehicle plan ' . $plan['plan_number'] . ' (' . strtolower((string) $plan['status'])
            . '). Dispatch it with that plan (Dispatch Vehicle, after its loading check), or remove it from the plan first.';
    }

    /** P35 — per-company switch in the existing `settings` key/value table: '1' = on; '0' or no row = off (the default). */
    public const VEHICLE_PLAN_REQUIRED_KEY = 'vehicle_planning.required';

    /**
     * P35 — true when the given company requires every order to leave through a vehicle plan's dispatch. Always the
     * order's own company: one company's switch never affects another. A database without the settings table reads as
     * off. Local, like p28bWritesMode(): older suites load this file on its own.
     */
    public static function vehiclePlanRequired(string $tenantId): bool
    {
        return self::vehiclePlanningSetting($tenantId)['required'];
    }

    /** @return array{required:bool,changedAt:?string} */
    public static function vehiclePlanningSetting(string $tenantId): array
    {
        try {
            $row = Database::selectOne('SELECT value, updated_at FROM settings WHERE tenant_id = :t AND `key` = :k',
                ['t' => $tenantId, 'k' => self::VEHICLE_PLAN_REQUIRED_KEY]);
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42S02') {
                throw $e;
            }

            return ['required' => false, 'changedAt' => null];
        }

        return ['required' => ($row['value'] ?? null) === '1', 'changedAt' => $row['updated_at'] ?? null];
    }

    /**
     * P35 — switch the company's own setting (SUPER_ADMIN of that company only: enforced by the route; the tenant comes
     * from the session, never from the request). Changes no order, plan, stock or invoice: it only decides whether the
     * generic Dispatched button is offered from the next request on. The audit row is written in the same transaction,
     * so a change is never left without its history. Saving the current value again changes nothing.
     *
     * @return array{required:bool,changedAt:?string}
     */
    public static function saveVehiclePlanRequired(string $tenantId, bool $required): array
    {
        Database::transaction(static function () use ($tenantId, $required): void {
            $current = Database::selectOne('SELECT value FROM settings WHERE tenant_id = :t AND `key` = :k FOR UPDATE',
                ['t' => $tenantId, 'k' => self::VEHICLE_PLAN_REQUIRED_KEY]);
            $was = ($current['value'] ?? null) === '1';
            if ($current !== null && $was === $required) {
                return;
            }
            Database::run(
                'INSERT INTO settings (id, tenant_id, `key`, value) VALUES (:id, :t, :k, :v) ON DUPLICATE KEY UPDATE value = VALUES(value)',
                ['id' => Uuid::v4(), 't' => $tenantId, 'k' => self::VEHICLE_PLAN_REQUIRED_KEY, 'v' => $required ? '1' : '0']
            );
            Database::insert('audit_logs', [
                'id' => Uuid::v4(), 'tenant_id' => $tenantId, 'user_id' => Auth::check() ? Auth::id() : null,
                'action' => 'updated', 'entity_type' => 'vehicle_planning_settings', 'entity_id' => $tenantId,
                'description' => $required
                    ? 'Dispatch only through a vehicle plan: switched ON (generic Dispatched button no longer offered)'
                    : 'Dispatch only through a vehicle plan: switched OFF (generic Dispatched button offered again)',
                'changes' => json_encode(['from' => ['required' => $was], 'to' => ['required' => $required]]),
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        });

        return self::vehiclePlanningSetting($tenantId);
    }

    /** P35 — refusal text for a generic Dispatched request while vehicle planning is required. */
    public static function vehiclePlanRequiredMessage(string $orderNumber): string
    {
        return 'Order ' . $orderNumber . ' can leave the godown only on a vehicle plan. Assign it to a plan (Vehicle Plans → '
            . 'New Vehicle Plan, once it is Packed) and start the delivery run with Dispatch Vehicle.';
    }

    /** P28b recovery mode as M12's control row says (local copy of DeliveryReturnService::control(): older suites load this file alone). */
    private static function p28bWritesMode(): string
    {
        try {
            return (string) (Database::scalar('SELECT writes_mode FROM trip_reconciliation_control WHERE id = 1') ?? 'ACTIVE');
        } catch (\PDOException $e) {
            if ($e->getCode() !== '42S02') {
                throw $e;
            }

            return 'ACTIVE';
        }
    }

    /** Minimum length of the reason required by the legacy cancellation exception. */
    public const LEGACY_CANCEL_REASON_MIN = 10;

    /**
     * P28b — may this DISPATCHED / OUT_FOR_DELIVERY order be cancelled (restoreStock), and on what condition?
     *   NONE            never on a dispatched vehicle trip (generic status path) — unchanged behaviour
     *   REFUSED         every other case, with the reason (goods out on a trip, a trip completed under P28b, a trip
     *                   completed after go-live without a record, the order on a newer plan, anything delivered /
     *                   returned / closed / pending return / paid / credited, the exception not enabled, recovery mode)
     *   LEGACY_CONFIRM  the owner-approved exception: every vehicle trip of the order was COMPLETED BEFORE the recorded
     *                   P28b go-live (trip_reconciliation_control.go_live_at, set by the install tool) and has no P28b
     *                   completion marker; nothing has happened to the order since dispatch; the exception is ENABLED.
     *                   Cancelling then needs physicalReturnConfirmed + a reason, and restores restoreLines once.
     * Every input is server-side (plans, control row, order facts); the client only supplies the confirmation and the
     * reason. $forWrite = called under the order row lock inside transition() (control row read with a shared lock).
     *
     * @param array<string,mixed> $order
     * @return array{mode:string,message:string,trips:list<string>,goLiveAt:?string,restoreLines:list<array{product:string,qty:string,unit:string}>,reasonMin:int}
     */
    public static function cancellationGuard(array $order, bool $forWrite = false): array
    {
        $t = (string) $order['tenant_id'];
        $o = (string) $order['id'];
        $out = static fn (string $mode, string $message, array $trips = [], ?string $goLive = null, array $lines = []): array =>
            ['mode' => $mode, 'message' => $message, 'trips' => $trips, 'goLiveAt' => $goLive, 'restoreLines' => $lines, 'reasonMin' => self::LEGACY_CANCEL_REASON_MIN];

        $members = Database::select(
            'SELECT vp.plan_number, vp.status, vp.dispatched_at, vp.completed_at, vp.trip_returns_recorded_at
               FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = :t AND vpo.order_id = :o AND vpo.removed_at IS NULL
              ORDER BY COALESCE(vp.dispatched_at, vp.created_at) ASC',
            ['t' => $t, 'o' => $o]
        );
        $dispatched = array_values(array_filter($members, static fn (array $m): bool => $m['dispatched_at'] !== null));
        if ($dispatched === []) {
            return $out('NONE', '');
        }
        $trips = array_column($dispatched, 'plan_number');
        $latest = $trips[count($trips) - 1];
        foreach ($members as $m) {
            if ($m['dispatched_at'] === null && $m['status'] !== 'CANCELLED') {
                return $out('REFUSED', 'This order is on vehicle plan ' . $m['plan_number'] . ', which has not been dispatched yet. Remove it from that plan first.', $trips);
            }
        }
        foreach ($dispatched as $p) {
            if ($p['status'] !== 'COMPLETED') {
                return $out('REFUSED', 'Goods for this order are out on trip ' . $p['plan_number']
                    . '. Complete the trip, receive the goods on Trip Stock Reconciliation, then use Close Remaining Quantity and a credit note instead of cancelling.', $trips);
            }
            if ($p['trip_returns_recorded_at'] !== null) {
                return $out('REFUSED', 'Goods for this order went out on trip ' . $latest
                    . '. Receive them on Trip Stock Reconciliation, then use Close Remaining Quantity or Release for Re-planning instead of cancelling.', $trips);
            }
        }

        // Only trips completed BEFORE the recorded go-live qualify. No cut-off recorded, or a trip completed at/after
        // it without a P28b record (should not happen; would need investigation) -> refused (fail closed).
        $control = DeliveryReturnService::control($forWrite);
        $goLive = $control['goLiveAt'];
        foreach ($dispatched as $p) {
            if ($goLive === null || $p['completed_at'] === null || strcmp((string) $p['completed_at'], (string) $goLive) >= 0) {
                return $out('REFUSED', 'Trip ' . $p['plan_number'] . ' has no trip-reconciliation record and was not completed before trip stock '
                    . 'reconciliation went live, so this order cannot be cancelled here. Please ask for it to be checked.', $trips, $goLive);
            }
        }

        // Nothing may have happened to the dispatched goods since (the P26 facts transition() re-checks), and no money.
        if (Money::compare(DeliveryReturnService::pendingTotalForOrder($o, $t), '0') > 0) {
            return $out('REFUSED', 'Goods for this order are still pending return from trip ' . $latest
                . '. Receive them first, then use Close Remaining Quantity and a credit note instead of cancelling.', $trips, $goLive);
        }
        $facts = Database::selectOne(
            'SELECT (SELECT COALESCE(SUM(dei.delivered_qty), 0) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
                      WHERE de.tenant_id = :t1 AND de.order_id = :o1) AS delivered,
                    (SELECT COUNT(*) FROM delivery_rejection_returns WHERE tenant_id = :t2 AND order_id = :o2 AND reversed_at IS NULL) AS returns_n,
                    (SELECT COUNT(*) FROM partial_delivery_closures WHERE tenant_id = :t3 AND order_id = :o3 AND reversed_at IS NULL) AS closures_n,
                    (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE tenant_id = :t4 AND order_id = :o4 AND reversed_at IS NULL) AS paid,
                    (SELECT COUNT(*) FROM credit_notes WHERE tenant_id = :t5 AND order_id = :o5 AND status = \'ISSUED\') AS credit_notes_n',
            ['t1' => $t, 'o1' => $o, 't2' => $t, 'o2' => $o, 't3' => $t, 'o3' => $o, 't4' => $t, 'o4' => $o, 't5' => $t, 'o5' => $o]
        );
        if (Money::compare((string) $facts['delivered'], '0') > 0 || (int) $facts['returns_n'] > 0 || (int) $facts['closures_n'] > 0) {
            return $out('REFUSED', 'Part of this order has already been delivered, returned or closed. Use Close remaining '
                . 'quantity or Receive return to resolve what is left, instead of cancelling the order.', $trips, $goLive);
        }
        if (Money::compare((string) $facts['paid'], '0') > 0) {
            return $out('REFUSED', 'Reverse existing payment(s) before cancelling this order.', $trips, $goLive);
        }
        if ((int) $facts['credit_notes_n'] > 0) {
            return $out('REFUSED', 'A credit note has been issued for this order, so it cannot be cancelled.', $trips, $goLive);
        }

        if ($control['legacyCancelException'] !== 'ENABLED') {
            return $out('REFUSED', 'This order went out on trip ' . $latest . ', completed before trip stock reconciliation went live, '
                . 'so no return record exists. Cancelling would put its full quantity back into stock without a recorded count; '
                . 'that exception is not enabled. Use Delivery Reconciliation: Release for Re-planning (the goods go out again on the next '
                . 'trip) or Close Remaining Quantity (records a shortfall — it does not put goods back into stock).', $trips, $goLive);
        }
        $paused = DeliveryReturnService::pausedMessage(false, $control);
        if ($paused !== null) {
            return $out('REFUSED', $paused, $trips, $goLive);
        }

        $lines = array_map(static fn (array $r): array => ['product' => (string) $r['name'], 'qty' => (string) $r['quantity'], 'unit' => (string) ($r['unit'] ?? '')],
            Database::select(
                'SELECT p.name, oi.quantity, oi.unit_code AS unit FROM order_items oi JOIN products p ON p.id = oi.product_id
                  WHERE oi.order_id = :o ORDER BY p.name, oi.id',
                ['o' => $o]
            ));

        return $out('LEGACY_CONFIRM', 'This order went out on trip ' . $latest . ', completed before trip stock reconciliation went live, so '
            . 'no return record exists. Cancelling puts the full quantity below back into stock in one step. Count the goods at the '
            . 'godown first: confirm only if all of them are physically back, and give the reason.', $trips, $goLive, $lines);
    }

    /** See isDispatchedWithAttempt(). Caller holds the order row lock and has already checked the precondition. */
    public static function advanceAttemptedDispatch(string $orderId, string $why): void
    {
        self::transition($orderId, 'OUT_FOR_DELIVERY', $why, false, false, true);
    }

    /** True when any item-level (quantity-aware) delivery row exists for the order — OBS-2 guard. */
    public static function hasItemLevelDelivery(string $tenantId, string $orderId): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM delivery_event_items dei
               JOIN delivery_events de ON de.id = dei.delivery_event_id
              WHERE de.tenant_id = :t AND de.order_id = :o',
            ['t' => $tenantId, 'o' => $orderId]
        ) > 0;
    }

    /**
     * Re-sum an order's totals from its current order_items rows.
     *
     * Used after an order-specific rate approval changes exactly one line's
     * unit_price (and that line's own tax/total columns, via Gst::line() —
     * see RateChangeRequestController::approve()): every other line's
     * stored figures are already correct and are not recomputed, only
     * re-summed. Same aggregation create() itself uses on the lines it is
     * about to insert, via the shared aggregateTotals() below — an order's
     * totals are never a second, independently-maintained formula.
     *
     * Caller's responsibility to hold whatever lock/transaction this needs;
     * this function only reads the current rows and writes the sum.
     */
    public static function recalculateTotals(string $orderId): void
    {
        $lines = Database::select('SELECT * FROM order_items WHERE order_id = :id', ['id' => $orderId]);
        $totals = self::aggregateTotals($lines);

        Database::update(
            'orders',
            [
                'subtotal' => Money::money($totals['subtotal']),
                'discount_amount' => Money::money($totals['discount']),
                'taxable_amount' => Money::money($totals['taxable']),
                'cgst_amount' => Money::money($totals['cgst']),
                'sgst_amount' => Money::money($totals['sgst']),
                'igst_amount' => Money::money($totals['igst']),
                'cess_amount' => Money::money($totals['cess']),
                'round_off' => $totals['roundOff'],
                'total_amount' => $totals['total'],
                'total_weight_kg' => Money::weight($totals['weight']),
                'total_volume_ltr' => Money::weight($totals['volume']),
                'total_quantity' => Money::weight($totals['quantity']),
                'item_count' => count($lines),
            ],
            'id = :id',
            ['id' => $orderId]
        );
    }

    // -----------------------------------------------------------------

    /**
     * Sum a set of order-item-shaped rows into order-level totals, gross
     * (pre-discount, pre-tax) through to the final rounded total — the one
     * place this arithmetic exists, called both while create() is still
     * building lines in memory (never yet written) and by
     * recalculateTotals() against rows already in the database. Each line
     * needs only quantity/unit_price/discount_amount/the four tax columns/
     * weight_kg/volume_ltr — exactly the shape both callers already have.
     *
     * @param list<array<string,mixed>> $lines
     * @return array{subtotal:string,discount:string,taxable:string,cgst:string,sgst:string,igst:string,cess:string,weight:string,volume:string,quantity:string,roundOff:string,total:string}
     */
    private static function aggregateTotals(array $lines): array
    {
        $totals = ['subtotal' => '0', 'discount' => '0', 'taxable' => '0',
                   'cgst' => '0', 'sgst' => '0', 'igst' => '0', 'cess' => '0',
                   'weight' => '0', 'volume' => '0', 'quantity' => '0'];

        foreach ($lines as $line) {
            $gross = Money::mul((string) $line['quantity'], (string) $line['unit_price']);

            $totals['subtotal'] = Money::add($totals['subtotal'], $gross);
            $totals['discount'] = Money::add($totals['discount'], (string) $line['discount_amount']);
            $totals['taxable'] = Money::add($totals['taxable'], (string) $line['taxable_amount']);
            $totals['cgst'] = Money::add($totals['cgst'], (string) $line['cgst_amount']);
            $totals['sgst'] = Money::add($totals['sgst'], (string) $line['sgst_amount']);
            $totals['igst'] = Money::add($totals['igst'], (string) $line['igst_amount']);
            $totals['cess'] = Money::add($totals['cess'], (string) $line['cess_amount']);
            $totals['weight'] = Money::add($totals['weight'], (string) $line['weight_kg']);
            $totals['volume'] = Money::add($totals['volume'], (string) $line['volume_ltr']);
            $totals['quantity'] = Money::add($totals['quantity'], (string) $line['quantity']);
        }

        /*
         * The client-approved rule (reversing the earlier whole-rupee-round
         * policy): the payable total is the exact 2-decimal calculated
         * amount — taxable + every tax component — with no adjustment to the
         * nearest rupee. round_off stays a real, always-present column
         * (schema unchanged) but is pinned to 0.00 going forward so it can
         * never be added/subtracted into total_amount again; the "Round
         * off" line on the Tax Invoice PDF (DocumentBuilder::taxInvoice())
         * already only prints when round_off is nonzero, so a 0.00 here
         * makes that line disappear on its own — no PDF change needed for
         * NEW orders. Historical orders already round_off-adjusted are
         * deliberately untouched here; see the round-off historical
         * backfill audit for why that needs separate, explicit approval.
         */
        $totals['total'] = Money::money(Money::add($totals['taxable'], $totals['cgst'], $totals['sgst'],
                                                     $totals['igst'], $totals['cess']));
        $totals['roundOff'] = '0.00';

        return $totals;
    }

    /**
     * Stock moves with a single conditional UPDATE, never read-modify-write.
     *
     * Reading the quantity into PHP, subtracting there and writing an absolute
     * value back looks equivalent and is not: two dispatches that read the same
     * starting figure both write their own answer, and the second erases the
     * first. The `>=` guard makes the oversell check part of the same atomic
     * statement, because checking separately leaves a window.
     */
    private static function deductStock(array $order): void
    {
        $items = Database::select('SELECT * FROM order_items WHERE order_id = :id', ['id' => $order['id']]);

        foreach ($items as $item) {
            $affected = Database::run(
                'UPDATE products SET stock_qty = stock_qty - :qty
                  WHERE id = :id AND tenant_id = :t AND stock_qty >= :qty2',
                ['qty' => $item['quantity'], 'id' => $item['product_id'],
                 't' => $order['tenant_id'], 'qty2' => $item['quantity']]
            )->rowCount();

            if ($affected === 0) {
                $product = Database::selectOne('SELECT name, stock_qty FROM products WHERE id = :id',
                    ['id' => $item['product_id']]);

                throw HttpException::conflict(
                    'Cannot dispatch — only ' . ($product['stock_qty'] ?? 0)
                    . ' of "' . ($product['name'] ?? $item['product_name']) . '" remains.');
            }

            // Safe to read back: this transaction holds the row lock from the
            // update above until it commits.
            $after = Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $item['product_id']]);

            Database::insert('stock_movements', [
                'id' => Uuid::v4(),
                'tenant_id' => $order['tenant_id'],
                'product_id' => $item['product_id'],
                'order_id' => $order['id'],
                'type' => 'SALE',
                'quantity' => '-' . $item['quantity'],
                'balance_after' => $after,
                'reference' => $order['order_number'],
                'remarks' => 'Dispatched against order',
                'created_by_user_id' => Auth::id(),
            ]);
        }
    }

    /** The mirror of deductStock, and atomic for the same reason. */
    private static function restoreStock(array $order): void
    {
        $items = Database::select('SELECT * FROM order_items WHERE order_id = :id', ['id' => $order['id']]);

        foreach ($items as $item) {
            Database::run(
                'UPDATE products SET stock_qty = stock_qty + :qty WHERE id = :id AND tenant_id = :t',
                ['qty' => $item['quantity'], 'id' => $item['product_id'], 't' => $order['tenant_id']]
            );

            $after = Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $item['product_id']]);

            Database::insert('stock_movements', [
                'id' => Uuid::v4(),
                'tenant_id' => $order['tenant_id'],
                'product_id' => $item['product_id'],
                'order_id' => $order['id'],
                'type' => 'RETURN',
                'quantity' => $item['quantity'],
                'balance_after' => $after,
                'reference' => $order['order_number'],
                'remarks' => 'Order cancelled after dispatch',
                'created_by_user_id' => Auth::id(),
            ]);
        }
    }

    /** One invoice per order, enforced here and by a unique key. */
    private static function raiseInvoice(array $order, string $issuedAtUtc): void
    {
        $existing = Database::scalar('SELECT id FROM invoices WHERE order_id = :id', ['id' => $order['id']]);

        // Re-dispatching must not mint a second tax document for the same
        // supply.
        if ($existing !== null) {
            return;
        }

        $tenant = Database::selectOne('SELECT state_code FROM tenants WHERE id = :id', ['id' => $order['tenant_id']]);

        $address = $order['delivery_address_id']
            ? Database::selectOne('SELECT state_code FROM retailer_addresses WHERE id = :id',
                ['id' => $order['delivery_address_id']])
            : null;

        $placeOfSupply = $address['state_code'] ?? $tenant['state_code'];
        $invoiceId = Uuid::v4();

        Database::insert('invoices', [
            'id' => $invoiceId,
            'tenant_id' => $order['tenant_id'],
            'order_id' => $order['id'],
            'retailer_id' => $order['retailer_id'],
            'invoice_number' => DocumentNumber::next($order['tenant_id'], 'INVOICE', 'INV'),
            // Explicit UTC issue instant — the same Clock::utc() value written to orders.dispatched_at. Previously
            // omitted, so the column's DEFAULT CURRENT_TIMESTAMP stored the MySQL SESSION's local wall time (a
            // DATETIME is never converted), which differs between servers. (2026-10-05, local candidate.)
            'invoice_date' => $issuedAtUtc,
            'is_inter_state' => Gst::isInterState($tenant['state_code'], $placeOfSupply) ? 1 : 0,
            'place_of_supply' => $placeOfSupply,
            'subtotal' => $order['subtotal'],
            'discount_amount' => $order['discount_amount'],
            'taxable_amount' => $order['taxable_amount'],
            'cgst_amount' => $order['cgst_amount'],
            'sgst_amount' => $order['sgst_amount'],
            'igst_amount' => $order['igst_amount'],
            'cess_amount' => $order['cess_amount'],
            'round_off' => $order['round_off'],
            'total_amount' => $order['total_amount'],
        ]);

        // Document history (2026-09-22, owner-authorized, protected file) — freezes exactly the seller
        // fields DocumentBuilder prints, at the moment this invoice is raised, inside this SAME transaction
        // (raiseInvoice() is only ever called from inside transition()'s own Database::transaction()), so the
        // invoice and its snapshot are persisted atomically: one commits, or neither does. See
        // DocumentSellerSnapshot's own docblock for the concurrency/idempotency guarantees this relies on.
        DocumentSellerSnapshot::captureAtIssue($order['tenant_id'], 'INVOICE', $invoiceId);

        // Buyer details + India business date (2026-10-05, local candidate) — frozen at issue in this SAME
        // transaction, so the PDF and the CA export never re-read a later-edited retailer for this invoice.
        // See InvoiceIssueSnapshot's docblock and database/migrations/2026_10_05_invoice_issue_snapshots.sql.
        InvoiceIssueSnapshot::captureAtIssue($order['tenant_id'], $invoiceId, $order['retailer_id'], $order['delivery_address_id']);
    }

    /**
     * Delivered volume credits the executive's live targets.
     *
     * Maintained incrementally rather than recomputed on every dashboard load
     * — the dashboard is the most-requested endpoint in the system.
     */
    private static function creditTargets(array $order): void
    {
        if ($order['sales_executive_id'] === null) {
            return;
        }

        // "Today" is the business (IST) date, not the database server's UTC CURDATE(): between 00:00 and 05:30 IST
        // on the 1st of a month CURDATE() is still the last day of the previous month, so an order placed then was
        // credited to last month's target (2026-12-18 bug check). Two placeholders: a named one cannot repeat.
        $today = Clock::businessDate();
        $targets = Database::select(
            'SELECT * FROM targets
              WHERE sales_executive_id = :e AND period_start <= :today_a AND period_end >= :today_b',
            ['e' => $order['sales_executive_id'], 'today_a' => $today, 'today_b' => $today]
        );

        foreach ($targets as $target) {
            $contribution = match ($target['metric']) {
                'WEIGHT_KG' => (string) $order['total_weight_kg'],
                'REVENUE' => (string) $order['total_amount'],
                'ORDER_COUNT' => '1',
                default => '0',
            };

            if (Money::isZero($contribution)) {
                continue;
            }

            Database::run(
                'UPDATE targets SET achieved_value = achieved_value + :c WHERE id = :id',
                ['c' => $contribution, 'id' => $target['id']]
            );
        }
    }

    private static function addOutstanding(array $order): void
    {
        Database::run(
            'UPDATE retailers SET outstanding_amount = outstanding_amount + :amt WHERE id = :id',
            ['amt' => $order['total_amount'], 'id' => $order['retailer_id']]
        );
    }

    /**
     * Vehicle Planning Phase 7C — incremental financial crediting for ONE
     * quantity-aware delivery attempt. Called by DriverPortalService, from
     * inside its own already-open transaction with the `orders` row already
     * locked, once per attempt that delivers a nonzero quantity — never for
     * a zero-delivered (FAILED) attempt. Narrowly scoped: touches ONLY
     * `targets.achieved_value` and `retailers.outstanding_amount`, for
     * exactly the commercial value THIS attempt newly delivered. Never
     * touches payment_status, stock, invoices, or credit notes.
     *
     * Telescoping-value design — NOT "per-unit value * deliveredQty in
     * isolation". For each item this attempt touched:
     *
     *   valueBefore = round(lineTotal * cumulativeQtyBefore / orderedQty)
     *   valueAfter  = round(lineTotal * cumulativeQtyAfter  / orderedQty)
     *   thisAttemptValue = valueAfter - valueBefore
     *
     * each rounded independently to Money::money()/Money::weight()
     * precision from the item's own IMMUTABLE line_total/weight_kg and
     * ordered quantity — never inferred from retailers.outstanding_amount
     * (mutable, and never a record of how much of THIS order was already
     * credited). This telescopes exactly: because valueAfter always rounds
     * to precisely lineTotal the moment cumulativeQtyAfter equals
     * orderedQty (round(lineTotal * 1) = lineTotal, and both are already
     * <=2dp, so no rounding actually occurs at that boundary), the LAST
     * attempt for an item automatically absorbs whatever fractional-paisa
     * remainder independent per-attempt rounding would otherwise have left
     * — no "is this the final attempt" special case is needed for
     * per-item correctness. Summed across every attempt for an item, the
     * increments telescope to exactly valueAfter(final) - valueBefore(first)
     * = lineTotal - 0 = lineTotal, exactly once, by construction — the same
     * proof the Phase 7C pre-implementation audit (section 3) relies on for
     * why full completion via this path never double-credits once
     * transition()'s $skipDeliveredFinancials suppresses the legacy
     * full-order credit.
     *
     * ORDER_COUNT has no natural per-quantity analog, so it is credited
     * exactly once, only when $isFinalCompletion is true (the attempt that
     * resolves the order's cumulative delivered quantity to its full
     * ordered quantity) — never on an intermediate partial attempt.
     *
     * @param list<array{lineTotal:string,weightKg:string,orderedQty:string,cumulativeQtyBefore:string,cumulativeQtyAfter:string}> $itemDeltas
     */
    public static function creditDeliveredQuantities(array $order, array $itemDeltas, bool $isFinalCompletion): void
    {
        if ($itemDeltas === []) {
            return;
        }

        $acceptedValue = '0';
        $acceptedWeight = '0';

        foreach ($itemDeltas as $item) {
            $orderedQty = (string) $item['orderedQty'];
            if (Money::isZero($orderedQty)) {
                continue;
            }

            $valueBefore = self::proratedLineValue((string) $item['lineTotal'], (string) $item['cumulativeQtyBefore'], $orderedQty);
            $valueAfter = self::proratedLineValue((string) $item['lineTotal'], (string) $item['cumulativeQtyAfter'], $orderedQty);
            $acceptedValue = Money::add($acceptedValue, Money::sub($valueAfter, $valueBefore));

            $weightBefore = Money::weight(Money::div(Money::mul((string) $item['weightKg'], (string) $item['cumulativeQtyBefore']), $orderedQty));
            $weightAfter = Money::weight(Money::div(Money::mul((string) $item['weightKg'], (string) $item['cumulativeQtyAfter']), $orderedQty));
            $acceptedWeight = Money::add($acceptedWeight, Money::sub($weightAfter, $weightBefore));
        }

        if (Money::compare($acceptedValue, '0') > 0) {
            Database::run(
                'UPDATE retailers SET outstanding_amount = outstanding_amount + :amt WHERE id = :id',
                ['amt' => $acceptedValue, 'id' => $order['retailer_id']]
            );
        }

        if ($order['sales_executive_id'] === null) {
            return;
        }

        // "Today" is the business (IST) date, not the database server's UTC CURDATE(): between 00:00 and 05:30 IST
        // on the 1st of a month CURDATE() is still the last day of the previous month, so an order placed then was
        // credited to last month's target (2026-12-18 bug check). Two placeholders: a named one cannot repeat.
        $today = Clock::businessDate();
        $targets = Database::select(
            'SELECT * FROM targets
              WHERE sales_executive_id = :e AND period_start <= :today_a AND period_end >= :today_b',
            ['e' => $order['sales_executive_id'], 'today_a' => $today, 'today_b' => $today]
        );

        foreach ($targets as $target) {
            $contribution = match ($target['metric']) {
                'WEIGHT_KG' => $acceptedWeight,
                'REVENUE' => $acceptedValue,
                'ORDER_COUNT' => $isFinalCompletion ? '1' : '0',
                default => '0',
            };

            if (Money::isZero($contribution)) {
                continue;
            }

            Database::run(
                'UPDATE targets SET achieved_value = achieved_value + :c WHERE id = :id',
                ['c' => $contribution, 'id' => $target['id']]
            );
        }
    }

    /**
     * The value of `$qty` units of one order line: round(lineTotal × qty ÷ orderedQty) to paise, from the line's own
     * frozen line_total (rate, discount and GST already applied when the order was placed). The ONE formula behind
     * creditDeliveredQuantities() above and the driver's delivery quote (P21) — differences of two such values
     * telescope, so the accepted value of every attempt for a line sums to exactly its line_total.
     */
    public static function proratedLineValue(string $lineTotal, string $qty, string $orderedQty): string
    {
        if (Money::isZero($orderedQty)) {
            return '0.00';
        }

        return Money::money(Money::div(Money::mul($lineTotal, $qty), $orderedQty));
    }

    /** The retailer's own login and the executive who owns the shop. */
    private static function notify(array $order, string $status): void
    {
        $recipients = Database::select(
            'SELECT DISTINCT u.id FROM users u
              WHERE u.id IN (
                    SELECT user_id FROM retailers WHERE id = :r
                    UNION
                    SELECT se.user_id FROM sales_executives se WHERE se.id = :e
              ) AND u.deleted_at IS NULL',
            ['r' => $order['retailer_id'], 'e' => $order['sales_executive_id'] ?? '__none__']
        );

        $type = match ($status) {
            'APPROVED' => 'ORDER_APPROVED',
            'DISPATCHED' => 'ORDER_DISPATCHED',
            'DELIVERED' => 'ORDER_DELIVERED',
            'CANCELLED', 'REJECTED' => 'ORDER_CANCELLED',
            default => 'GENERAL',
        };

        foreach ($recipients as $recipient) {
            Database::insert('notifications', [
                'id' => Uuid::v4(),
                'tenant_id' => $order['tenant_id'],
                'user_id' => $recipient['id'],
                'type' => $type,
                'title' => 'Order ' . $order['order_number'] . ' ' . strtolower(str_replace('_', ' ', $status)),
                'message' => 'Now ' . strtolower(str_replace('_', ' ', $status)) . '.',
                'link_url' => '/orders/' . $order['id'],
            ]);
        }
    }
}
