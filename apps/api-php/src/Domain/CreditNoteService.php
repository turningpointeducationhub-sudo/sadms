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
 * Vehicle Planning Phase 7G1 (read model) / 7G2 (issue write path) —
 * credit-note eligibility, history, and issuance.
 *
 * Answers "of this order's permanently closed quantity, how much is still
 * financially creditable, and what would crediting it be worth?" (read) and
 * "issue a credit note for a specific quantity, now" (write). credit_notes/
 * credit_note_items are written ONLY by issue() below, and ONLY as a
 * directly-ISSUED row (status='ISSUED', finalized_at set, in the SAME
 * INSERT) — no DRAFT row is ever created by this class, per the Phase 7G
 * audit's own ISSUE_MODEL conclusion (a draft-then-approve workflow is
 * structurally unreachable given credit_note_number's own NOT NULL
 * constraint, and was explicitly rejected).
 *
 * Deliberately its own service, not folded into DeliveryReconciliationService/
 * DeliveryReturnService/PaymentService — this answers a financial-adjustment
 * question, a different domain than delivery reconciliation or physical
 * return, and PaymentService's own doc comment already establishes payments
 * as the untouchable source of truth this class must read but never write.
 *
 * Financial source of truth, per the Phase 7G pre-implementation audit:
 *   - permanently closed quantity comes ONLY from partial_delivery_closures
 *     (active rows, reversed_at IS NULL) — never rejected qty, pending
 *     return, RESTOCK/WRITTEN_OFF disposition, released-for-replan qty,
 *     ordinary remaining qty, or delivered qty.
 *   - already-credited quantity/amounts come ONLY from credit_note_items
 *     belonging to a credit_notes row with status = 'ISSUED'
 *     (ACTIVE_CREDIT_POLICY=ISSUED_ONLY, the Phase 7G1 final release-gate
 *     correction). DRAFT/CANCELLED never count, anywhere in this file.
 *   - price/tax basis comes from order_items' own frozen per-line columns —
 *     never current product price, never today's GST config, never a
 *     client-supplied value. No invoice_items table exists; order_items IS
 *     the line-item source.
 *   - the original invoice (invoices, one row per order, immutable since
 *     OrderService::raiseInvoice()'s single INSERT) is REQUIRED for any
 *     item to be creditable at all.
 *
 * MONETARY_ALLOCATION_MODEL=C (Phase 7G2 monetary-safety audit): every
 * protected monetary component (discount_amount, taxable_amount,
 * cgst_amount, sgst_amount, igst_amount, cess_amount) is allocated to a new
 * credit-note line as
 *
 *     thisNoteComponent = cumulativeTarget(newCumulativeQty) − actualPreviouslyIssued
 *
 * — never an independent per-note proportional rounding (which provably
 * drifts: 100.00 split 3 ways at qty1 each independently rounds to
 * 33.33+33.33+33.33=99.99, not 100.00). actualPreviouslyIssued is read from
 * the REAL stored ISSUED rows, not recomputed/assumed, so this self-heals
 * any historical row that was not itself produced by this exact formula
 * (e.g. a directly-seeded test fixture) — and a resulting negative delta is
 * the signal that history already exceeds its own ceiling, refused rather
 * than silently repaired. round_off is pinned to '0.00' on every credit
 * note, matching OrderService::aggregateTotals()'s own live, explicitly
 * approved "no whole-rupee rounding, ever" policy exactly — credit notes
 * invent no independent rounding step of their own.
 *
 * subtotal (header-only; credit_note_items has no subtotal column) is
 * DELIBERATELY NOT put through the same cumulative-delta-with-history-
 * validation treatment as the 6 protected components: order_items itself
 * stores no per-line "gross" ceiling to validate against without a schema
 * change (out of scope this phase), and — critically — subtotal never
 * feeds into total_amount (which is taxable+cgst+sgst+igst+cess only), so
 * it carries zero financial-correctness risk to the actual credited
 * amount. It is computed per-note as the exact product Money::money(
 * requestedQty * rate) (pure multiplication, no division, so none of the
 * repeating-decimal drift that motivated Model C for the other 6
 * components can occur here in practice).
 *
 * Every read/write below is tenant-scoped explicitly — never a bare FK join
 * alone.
 */
final class CreditNoteService
{
    /** order_items column => credit_note_items column, for every monetary component allocated via Model C. Order matters only for iteration determinism. */
    private const PROTECTED_COMPONENTS = ['discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount'];

    /**
     * Full eligibility + history payload for one order. Read-only.
     *
     * @return array<string,mixed>
     */
    public static function eligibilityForOrder(string $orderId): array
    {
        $tenantId = Auth::tenantId();

        $order = Database::selectOne(
            'SELECT id, order_number FROM orders WHERE id = :o AND tenant_id = :t AND deleted_at IS NULL',
            ['o' => $orderId, 't' => $tenantId]
        );
        if ($order === null) {
            throw HttpException::notFound('Order');
        }

        $invoice = Database::selectOne(
            'SELECT id, invoice_number, invoice_date, is_inter_state, place_of_supply, total_amount
               FROM invoices WHERE order_id = :o AND tenant_id = :t',
            ['o' => $orderId, 't' => $tenantId]
        );

        $orderItems = Database::select(
            'SELECT id, product_id, product_name, sku, unit_code, quantity, unit_price,
                    discount_amount, tax_rate, cess_rate, taxable_amount,
                    cgst_amount, sgst_amount, igst_amount, cess_amount, line_total
               FROM order_items
              WHERE order_id = :o
              ORDER BY created_at ASC, id ASC',
            ['o' => $orderId]
        );

        $closedByItem = self::closedQtyByItem($tenantId, $orderId);
        $historicalByItem = self::historicalTotalsByItem($tenantId, $orderId, array_column($orderItems, 'id'));

        [$creditNoteRows, $itemsByCreditNote] = self::creditNoteHistory($tenantId, $orderId);

        $activeCreditNoteAmount = '0';
        foreach ($creditNoteRows as $cn) {
            if ($cn['status'] === 'ISSUED') {
                $activeCreditNoteAmount = Money::add($activeCreditNoteAmount, (string) $cn['total_amount']);
            }
        }

        $financialPosition = $invoice === null ? null : OrderFinancialPosition::compute(
            $tenantId, $orderId, (string) $invoice['total_amount'], $activeCreditNoteAmount
        );

        $items = [];
        $inconsistencies = [];
        $totals = ['creditableQty' => '0', 'discount_amount' => '0', 'taxable_amount' => '0', 'cgst_amount' => '0', 'sgst_amount' => '0', 'igst_amount' => '0', 'cess_amount' => '0', 'lineTotal' => '0'];

        foreach ($orderItems as $oi) {
            $itemId = $oi['id'];
            $closedQty = $closedByItem[$itemId] ?? '0';
            if (Money::compare($closedQty, '0') <= 0) {
                continue;
            }

            $hist = $historicalByItem[$itemId] ?? self::zeroHistoricalTotals();
            $creditedQty = $hist['quantity'];
            $rawCreditable = Money::sub($closedQty, $creditedQty);

            if (Money::compare($rawCreditable, '0') < 0) {
                $inconsistencies[] = [
                    'type' => 'OVER_CREDITED',
                    'orderItemId' => $itemId,
                    'permanentlyClosedQty' => Money::toFloat($closedQty),
                    'alreadyCreditedQty' => Money::toFloat($creditedQty),
                ];
                $creditableQty = '0';
            } else {
                $creditableQty = $rawCreditable;
            }

            // Phase 7G2 — OVER_CREDITED_AMOUNT: for each protected
            // component, the actual stored ISSUED sum must never exceed
            // what the closed quantity alone would ever legitimately
            // allow, independent of whether a NEW note is ever attempted.
            // Surfaced here (read time) so an Admin can see the corruption
            // before ever attempting an issue that would then be refused.
            foreach (self::PROTECTED_COMPONENTS as $column) {
                $allowed = self::modelCTarget((string) $oi[$column], $closedQty, (string) $oi['quantity']);
                $actual = $hist[$column];
                if (Money::compare($actual, $allowed) > 0) {
                    $inconsistencies[] = [
                        'type' => 'OVER_CREDITED_AMOUNT',
                        'orderItemId' => $itemId,
                        'component' => $column,
                        'allowedAmount' => Money::toFloat($allowed),
                        'actualIssuedAmount' => Money::toFloat($actual),
                    ];
                }
            }

            $orderedQty = (string) $oi['quantity'];
            $lineBasisAvailable = $invoice !== null && Money::compare($orderedQty, '0') > 0;

            if ($lineBasisAvailable && Money::compare($creditableQty, '0') > 0) {
                // Shared Model-C allocator — the SAME code the issue path
                // uses, evaluated at targetQty = previousIssuedQty +
                // creditableQty (i.e. "if every currently-creditable unit
                // were credited right now"). Proven algebraically
                // (Phase 7G2 monetary-safety audit) to produce identical
                // values to the simple independent-proportional formula
                // this preview used before, for this specific "full
                // remaining quantity" case — extracted into one shared
                // method purely so preview and issue can never diverge for
                // any OTHER quantity a future caller might ask about.
                $targetQty = Money::add($creditedQty, $creditableQty);
                $allocation = self::computeAllocation($oi, $targetQty, $hist);

                $preview = [
                    'discountAmount' => Money::toFloat($allocation['discount_amount']),
                    'taxableAmount' => Money::toFloat($allocation['taxable_amount']),
                    'cgstAmount' => Money::toFloat($allocation['cgst_amount']),
                    'sgstAmount' => Money::toFloat($allocation['sgst_amount']),
                    'igstAmount' => Money::toFloat($allocation['igst_amount']),
                    'cessAmount' => Money::toFloat($allocation['cess_amount']),
                    'totalAmount' => Money::toFloat($allocation['lineTotal']),
                ];

                $totals['creditableQty'] = Money::add($totals['creditableQty'], $creditableQty);
                foreach (self::PROTECTED_COMPONENTS as $column) {
                    $totals[$column] = Money::add($totals[$column], $allocation[$column]);
                }
                $totals['lineTotal'] = Money::add($totals['lineTotal'], $allocation['lineTotal']);
            } else {
                $preview = ['discountAmount' => 0.0, 'taxableAmount' => 0.0, 'cgstAmount' => 0.0, 'sgstAmount' => 0.0, 'igstAmount' => 0.0, 'cessAmount' => 0.0, 'totalAmount' => 0.0];
            }

            $items[] = [
                'orderItemId' => $itemId,
                'productId' => $oi['product_id'],
                'productName' => $oi['product_name'],
                'sku' => $oi['sku'],
                'unit' => $oi['unit_code'],
                'orderedQty' => Money::toFloat($orderedQty),
                'permanentlyClosedQty' => Money::toFloat($closedQty),
                'alreadyCreditedQty' => Money::toFloat($creditedQty),
                'creditableQty' => Money::toFloat($creditableQty),
                'unitPrice' => Money::toFloat((string) $oi['unit_price']),
                'taxRate' => Money::toFloat((string) $oi['tax_rate']),
                'cessRate' => Money::toFloat((string) $oi['cess_rate']),
                'creditablePreview' => $preview,
            ];
        }

        if ($invoice === null && $items !== []) {
            $inconsistencies[] = ['type' => 'INVOICE_MISSING', 'orderId' => $orderId];
        }

        return [
            'orderId' => $order['id'],
            'orderNumber' => $order['order_number'],
            'invoice' => $invoice === null ? null : [
                'invoiceId' => $invoice['id'],
                'invoiceNumber' => $invoice['invoice_number'],
                'invoiceDate' => $invoice['invoice_date'],
                'isInterState' => (bool) $invoice['is_inter_state'],
                'placeOfSupply' => $invoice['place_of_supply'],
            ],
            'items' => $items,
            'totals' => [
                'creditableQty' => Money::toFloat($totals['creditableQty']),
                'creditableTaxableAmount' => Money::toFloat($totals['taxable_amount']),
                'creditableCgstAmount' => Money::toFloat($totals['cgst_amount']),
                'creditableSgstAmount' => Money::toFloat($totals['sgst_amount']),
                'creditableIgstAmount' => Money::toFloat($totals['igst_amount']),
                'creditableCessAmount' => Money::toFloat($totals['cess_amount']),
                'creditableTotalAmount' => Money::toFloat($totals['lineTotal']),
            ],
            'financialPosition' => $financialPosition,
            'inconsistencies' => $inconsistencies,
            'creditNotes' => array_map(
                static fn (array $cn): array => self::presentCreditNote($cn, $itemsByCreditNote[$cn['id']] ?? []),
                $creditNoteRows
            ),
            // 2026-09-25 refund register — kept on the SAME read screen as
            // financialPosition rather than a separate endpoint, since a
            // refund is only ever meaningful next to the credit-note
            // position that created the need for it. RefundService owns
            // the query; CreditNoteService only embeds it.
            'refunds' => RefundService::historyForOrder($tenantId, $orderId),
            // 2026-09-26 — which refund mutations THIS deployment exposes
            // (enabled only on the routes.php line that registers them). The
            // screen offers "Record completed refund"/"Correct" only when
            // recordRefund is true, so removing those route lines (the
            // recovery kill switch) hides the actions while every balance
            // above stays refund-aware.
            'capabilities' => \App\Support\Capabilities::all(),
        ];
    }

    /**
     * Vehicle Planning Phase 7G2 — POST /orders/{id}/credit-notes.
     *
     * Direct-issue-only: on success, exactly one credit_notes row is
     * inserted with status='ISSUED' and finalized_at set in the SAME
     * statement, plus one credit_note_items row per requested item. No
     * DRAFT row is ever written by this method, on any path, including a
     * failed/refused request (which writes nothing at all).
     *
     * @param mixed $items
     */
    public static function issue(string $orderId, string $reason, mixed $items, string $idempotencyKey): array
    {
        // Pure-payload validation before the transaction ever opens — a
        // malformed request is a client error, never worth acquiring the
        // order lock for. Mirrors DeliveryReturnService::receiveReturn()'s
        // own established ordering exactly.
        $normalizedItems = self::assertAndNormalizeCreditItems($items);

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw HttpException::validation(['reason' => ['A reason is required to issue a credit note.']]);
        }
        if (mb_strlen($trimmedReason) > 500) {
            throw HttpException::validation(['reason' => ['Reason must be 500 characters or fewer.']]);
        }

        $tenantId = Auth::tenantId();
        $userId = Auth::id();

        // One fingerprint for the whole logical request. Canonical payload:
        // {orderId, reason, items:[{orderItemId, quantity} sorted by
        // orderItemId]} — quantity already canonicalized to its exact 3dp
        // Money::weight() string by assertAndNormalizeCreditItems() above,
        // so "1.5" and "1.500" fingerprint identically and a retry with
        // either spelling replays rather than conflicting.
        $fingerprint = self::buildCreditFingerprint($orderId, $trimmedReason, $normalizedItems);

        return Database::transaction(function () use (
            $orderId, $trimmedReason, $normalizedItems, $tenantId, $userId, $fingerprint, $idempotencyKey
        ): array {
            // Order row locked FIRST — identical prefix to every other
            // Phase 7 write path (PaymentService::create()/reverse(),
            // DeliveryReturnService::receiveReturn(),
            // DeliveryReconciliationService::closeRemaining()), so this
            // path can never invert a lock against a concurrent payment
            // write on the same order.
            $order = Database::lockRow('orders', $orderId, $tenantId);
            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }

            // ---------------------------------------------------------------
            // Idempotency — direct lookup, checked BEFORE any mutable-state
            // (creditable quantity/money) validation. A legitimate retry of
            // an already-successful issue must replay cleanly even though
            // the creditable balance has since dropped — re-validating
            // creditability before checking for a replay would incorrectly
            // refuse a valid retry of the very request that consumed it.
            // ---------------------------------------------------------------
            $existing = Database::selectOne(
                'SELECT id, request_fingerprint FROM credit_notes WHERE tenant_id = :t AND idempotency_key = :k',
                ['t' => $tenantId, 'k' => $idempotencyKey]
            );

            if ($existing !== null) {
                if (!hash_equals((string) $existing['request_fingerprint'], $fingerprint)) {
                    throw HttpException::conflict('This idempotency key was already used for a different request.');
                }

                // Exact replay — re-read fresh, never recalculate money,
                // never touch DocumentNumber, never write a second audit
                // row.
                return self::presentIssuedNoteById((string) $existing['id'], $tenantId);
            }

            // ---------------------------------------------------------------
            // Genuinely new request — resolve + validate every item BEFORE
            // any write (VALIDATE-ALL-FIRST).
            // ---------------------------------------------------------------
            $invoice = Database::selectOne(
                'SELECT id, invoice_number, is_inter_state, place_of_supply FROM invoices WHERE order_id = :o AND tenant_id = :t',
                ['o' => $orderId, 't' => $tenantId]
            );
            if ($invoice === null) {
                throw HttpException::businessRule('orderId', 'No invoice exists for this order — a credit note cannot be issued.');
            }

            $orderItemIds = array_column($normalizedItems, 'orderItemId');
            $placeholders = implode(',', array_fill(0, count($orderItemIds), '?'));
            $orderItemRows = Database::select(
                "SELECT oi.id, oi.product_id, oi.product_name, oi.sku, oi.unit_code, oi.quantity, oi.unit_price,
                        oi.discount_amount, oi.tax_rate, oi.cess_rate, oi.taxable_amount,
                        oi.cgst_amount, oi.sgst_amount, oi.igst_amount, oi.cess_amount, oi.line_total
                   FROM order_items oi
                   WHERE oi.order_id = ? AND oi.id IN ($placeholders)",
                array_merge([$orderId], $orderItemIds)
            );
            $orderItemsById = [];
            foreach ($orderItemRows as $row) {
                $orderItemsById[$row['id']] = $row;
            }
            foreach ($orderItemIds as $id) {
                if (!isset($orderItemsById[$id])) {
                    throw HttpException::validation(['items' => ['Order item ' . $id . ' does not belong to this order.']]);
                }
            }

            $closedByItem = self::closedQtyByItem($tenantId, $orderId);
            $historicalByItem = self::historicalTotalsByItem($tenantId, $orderId, $orderItemIds);

            // Phase 7G2 hard guards — verify the INTERNAL coherence of
            // every prior ISSUED row this request is about to build on,
            // before trusting any of it as Model-C history. A corrupted
            // historical document must block a new issue, never be
            // silently absorbed/repaired by one.
            self::assertHistoricalIntegrity($tenantId, $orderId, $orderItemIds);

            $prepared = [];
            foreach ($normalizedItems as $item) {
                $itemId = $item['orderItemId'];
                $oi = $orderItemsById[$itemId];
                $orderedQty = (string) $oi['quantity'];
                if (Money::compare($orderedQty, '0') <= 0) {
                    throw HttpException::validation(['items' => ['Order item ' . $itemId . ' has no ordered quantity.']]);
                }

                $closedQty = $closedByItem[$itemId] ?? '0';
                $hist = $historicalByItem[$itemId] ?? self::zeroHistoricalTotals();
                $previousIssuedQty = $hist['quantity'];

                // Historical ceiling — OVER_CREDITED_AMOUNT — checked
                // BEFORE this item's own new allocation, using the
                // quantity that was ACTUALLY issued historically, not the
                // quantity this new request is about to add.
                foreach (self::PROTECTED_COMPONENTS as $column) {
                    $historicalAllowed = self::modelCTarget((string) $oi[$column], $previousIssuedQty, $orderedQty);
                    if (Money::compare($hist[$column], $historicalAllowed) > 0) {
                        throw HttpException::conflict(
                            'Order item ' . $itemId . ' has a pre-existing financial inconsistency (' . $column . ' already exceeds its allowed cumulative amount) and cannot accept a new credit note until this is resolved.'
                        );
                    }
                }

                $requestedQty = $item['quantity'];
                $newCumulativeQty = Money::add($previousIssuedQty, $requestedQty);

                if (Money::compare($newCumulativeQty, $closedQty) > 0) {
                    throw HttpException::businessRule('items',
                        'Order item ' . $itemId . ': requested ' . $requestedQty . ' exceeds the creditable balance ('
                        . Money::sub($closedQty, $previousIssuedQty) . ' of ' . $closedQty . ' permanently closed, '
                        . $previousIssuedQty . ' already issued).');
                }

                $allocation = self::computeAllocation($oi, $newCumulativeQty, $hist);
                foreach (self::PROTECTED_COMPONENTS as $column) {
                    if (Money::compare($allocation[$column], '0') < 0) {
                        // Should be structurally unreachable given the
                        // historical-ceiling check just above (which
                        // already refuses if history exceeds ITS OWN
                        // ceiling at previousIssuedQty) — defense in depth
                        // only, never expected to fire in practice.
                        throw HttpException::conflict(
                            'Order item ' . $itemId . ': computing ' . $column . ' for this request would produce a negative amount, indicating a financial inconsistency. Refusing to issue.'
                        );
                    }
                }

                // Subtotal — deliberately NOT Model-C-protected (see this
                // class's own doc comment) — a plain, exact per-note
                // product of the requested quantity and the frozen rate.
                $lineSubtotal = Money::money(Money::mul($requestedQty, (string) $oi['unit_price']));

                $prepared[] = [
                    'orderItemId' => $itemId,
                    'productId' => $oi['product_id'],
                    'quantity' => $requestedQty,
                    'rate' => (string) $oi['unit_price'],
                    'taxRate' => (string) $oi['tax_rate'],
                    'cessRate' => (string) $oi['cess_rate'],
                    'subtotal' => $lineSubtotal,
                    'discountAmount' => $allocation['discount_amount'],
                    'taxableAmount' => $allocation['taxable_amount'],
                    'cgstAmount' => $allocation['cgst_amount'],
                    'sgstAmount' => $allocation['sgst_amount'],
                    'igstAmount' => $allocation['igst_amount'],
                    'cessAmount' => $allocation['cess_amount'],
                    'lineTotal' => $allocation['lineTotal'],
                ];
            }

            // ---------------------------------------------------------------
            // Every item validated. Header totals are SUM(these prepared
            // lines) only — never a second, independent proportional
            // computation (Phase 7G2 monetary-safety audit's own
            // HEADER_TOTAL_MODEL). round_off pinned to '0.00', matching
            // OrderService::aggregateTotals()'s own live policy exactly.
            // ---------------------------------------------------------------
            $headerSubtotal = '0';
            $headerDiscount = '0';
            $headerTaxable = '0';
            $headerCgst = '0';
            $headerSgst = '0';
            $headerIgst = '0';
            $headerCess = '0';
            foreach ($prepared as $p) {
                $headerSubtotal = Money::add($headerSubtotal, $p['subtotal']);
                $headerDiscount = Money::add($headerDiscount, $p['discountAmount']);
                $headerTaxable = Money::add($headerTaxable, $p['taxableAmount']);
                $headerCgst = Money::add($headerCgst, $p['cgstAmount']);
                $headerSgst = Money::add($headerSgst, $p['sgstAmount']);
                $headerIgst = Money::add($headerIgst, $p['igstAmount']);
                $headerCess = Money::add($headerCess, $p['cessAmount']);
            }
            $headerTotal = Money::money(Money::add($headerTaxable, $headerCgst, $headerSgst, $headerIgst, $headerCess));

            // Only now, after every item and the header have fully
            // validated, consume a document number.
            $creditNoteNumber = DocumentNumber::next($tenantId, 'CREDIT_NOTE', 'CN');
            $creditNoteId = Uuid::v4();
            $now = Clock::utc();

            Database::insert('credit_notes', [
                'id' => $creditNoteId,
                'tenant_id' => $tenantId,
                'order_id' => $orderId,
                'invoice_id' => $invoice['id'],
                'retailer_id' => $order['retailer_id'],
                'credit_note_number' => $creditNoteNumber,
                'status' => 'ISSUED',
                'reason' => $trimmedReason,
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
                'is_inter_state' => $invoice['is_inter_state'],
                'place_of_supply' => $invoice['place_of_supply'],
                'subtotal' => $headerSubtotal,
                'discount_amount' => $headerDiscount,
                'taxable_amount' => $headerTaxable,
                'cgst_amount' => $headerCgst,
                'sgst_amount' => $headerSgst,
                'igst_amount' => $headerIgst,
                'cess_amount' => $headerCess,
                'round_off' => '0.00',
                'total_amount' => $headerTotal,
                'created_by_user_id' => $userId,
                'finalized_at' => $now,
            ]);

            foreach ($prepared as $p) {
                Database::insert('credit_note_items', [
                    'id' => Uuid::v4(),
                    'credit_note_id' => $creditNoteId,
                    'order_item_id' => $p['orderItemId'],
                    'delivery_event_item_id' => null,
                    'quantity' => $p['quantity'],
                    'rate' => $p['rate'],
                    'discount_amount' => $p['discountAmount'],
                    'tax_rate' => $p['taxRate'],
                    'cess_rate' => $p['cessRate'],
                    'taxable_amount' => $p['taxableAmount'],
                    'cgst_amount' => $p['cgstAmount'],
                    'sgst_amount' => $p['sgstAmount'],
                    'igst_amount' => $p['igstAmount'],
                    'cess_amount' => $p['cessAmount'],
                    'line_total' => $p['lineTotal'],
                ]);
            }

            // Document history (2026-09-22, owner-authorized) — same guarantee as
            // OrderService::raiseInvoice()'s own call: freezes exactly the seller fields DocumentBuilder
            // prints, at the moment this credit note is issued, inside this SAME already-open transaction —
            // the credit note and its snapshot are persisted atomically. A retry of this request never
            // reaches this line at all (the idempotency-key lookup above returns early, before any write).
            DocumentSellerSnapshot::captureAtIssue($tenantId, 'CREDIT_NOTE', $creditNoteId);

            // 2026-09-26 — a credit note lowers the net invoice, so the order's settlement status can change
            // (PARTIAL → PAID / REFUND_DUE / CREDITED). Refreshed here, under the order lock taken above.
            // Money records are untouched: this rewrites only the orders.paid_amount/payment_status cache.
            PaymentService::refreshPaymentState($tenantId, $order);

            Audit::record(
                'credit_note_issued', 'order', $orderId,
                'Credit note ' . $creditNoteNumber . ' issued against invoice ' . $invoice['invoice_number'],
                [
                    'creditNoteId' => $creditNoteId,
                    'creditNoteNumber' => $creditNoteNumber,
                    'invoiceId' => $invoice['id'],
                    'items' => array_map(static fn (array $p): array => [
                        'orderItemId' => $p['orderItemId'],
                        'quantity' => Money::toFloat($p['quantity']),
                        'lineTotal' => Money::toFloat($p['lineTotal']),
                    ], $prepared),
                    'totalAmount' => Money::toFloat($headerTotal),
                    'reason' => $trimmedReason,
                    'actorUserId' => $userId,
                ]
            );

            return self::presentIssuedNoteById($creditNoteId, $tenantId);
        });
    }

    // =========================================================================
    // Shared helpers — used by BOTH eligibilityForOrder() (read/preview) and
    // issue() (write), so the two can never diverge.
    // =========================================================================

    /** @return array<string,string> order_item_id => active closed qty */
    private static function closedQtyByItem(string $tenantId, string $orderId): array
    {
        $rows = Database::select(
            'SELECT order_item_id, COALESCE(SUM(qty), 0) AS closed
               FROM partial_delivery_closures
              WHERE tenant_id = :t AND order_id = :o AND reversed_at IS NULL
              GROUP BY order_item_id',
            ['t' => $tenantId, 'o' => $orderId]
        );
        $result = [];
        foreach ($rows as $row) {
            $result[$row['order_item_id']] = (string) $row['closed'];
        }

        return $result;
    }

    /**
     * Financially active (status='ISSUED' only) historical totals per order
     * item — quantity plus every protected monetary component, batched in
     * one query regardless of item count. This is the ONE place either
     * read or write path learns "what has actually already been issued."
     *
     * @param list<string> $orderItemIds
     * @return array<string,array<string,string>>
     */
    private static function historicalTotalsByItem(string $tenantId, string $orderId, array $orderItemIds): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        $rows = Database::select(
            "SELECT cni.order_item_id,
                    COALESCE(SUM(cni.quantity), 0) AS quantity,
                    COALESCE(SUM(cni.discount_amount), 0) AS discount_amount,
                    COALESCE(SUM(cni.taxable_amount), 0) AS taxable_amount,
                    COALESCE(SUM(cni.cgst_amount), 0) AS cgst_amount,
                    COALESCE(SUM(cni.sgst_amount), 0) AS sgst_amount,
                    COALESCE(SUM(cni.igst_amount), 0) AS igst_amount,
                    COALESCE(SUM(cni.cess_amount), 0) AS cess_amount
               FROM credit_note_items cni
               JOIN credit_notes cn ON cn.id = cni.credit_note_id
              WHERE cn.tenant_id = :t AND cn.order_id = :o AND cn.status = 'ISSUED'
              GROUP BY cni.order_item_id",
            ['t' => $tenantId, 'o' => $orderId]
        );

        $result = [];
        foreach ($rows as $row) {
            $result[$row['order_item_id']] = [
                'quantity' => (string) $row['quantity'],
                'discount_amount' => (string) $row['discount_amount'],
                'taxable_amount' => (string) $row['taxable_amount'],
                'cgst_amount' => (string) $row['cgst_amount'],
                'sgst_amount' => (string) $row['sgst_amount'],
                'igst_amount' => (string) $row['igst_amount'],
                'cess_amount' => (string) $row['cess_amount'],
            ];
        }

        return $result;
    }

    private static function zeroHistoricalTotals(): array
    {
        return ['quantity' => '0', 'discount_amount' => '0', 'taxable_amount' => '0', 'cgst_amount' => '0', 'sgst_amount' => '0', 'igst_amount' => '0', 'cess_amount' => '0'];
    }

    /** Model-C target: Money::money(originalComponent * targetQty / orderedQty). */
    private static function modelCTarget(string $originalComponent, string $targetQty, string $orderedQty): string
    {
        if (Money::compare($orderedQty, '0') <= 0) {
            return '0';
        }

        return Money::money(Money::mul($originalComponent, Money::div($targetQty, $orderedQty)));
    }

    /**
     * The shared Model-C delta allocator. Given one order_items row, a
     * target CUMULATIVE quantity (previousIssuedQty + qty-being-considered,
     * whether that is a real request or a preview's own full-remaining
     * figure), and the actual historical totals already issued for this
     * item, returns this note's own share of every protected component
     * plus the derived lineTotal — exactly mirroring Gst::line()'s own
     * lineTotal formula (taxable+cgst+sgst+igst+cess), never an
     * independent calculation of its own.
     *
     * @return array<string,string>
     */
    private static function computeAllocation(array $orderItemRow, string $targetCumulativeQty, array $historicalTotals): array
    {
        $orderedQty = (string) $orderItemRow['quantity'];
        $allocation = [];
        foreach (self::PROTECTED_COMPONENTS as $column) {
            $target = self::modelCTarget((string) $orderItemRow[$column], $targetCumulativeQty, $orderedQty);
            $allocation[$column] = Money::sub($target, $historicalTotals[$column]);
        }

        $allocation['lineTotal'] = Money::money(Money::add(
            $allocation['taxable_amount'], $allocation['cgst_amount'], $allocation['sgst_amount'],
            $allocation['igst_amount'], $allocation['cess_amount']
        ));

        return $allocation;
    }

    /**
     * Phase 7G2 hard guards — verify every prior ISSUED credit_note_items
     * row touching these order items is internally coherent BEFORE this
     * request trusts any of it as Model-C history. Two independent checks:
     *
     *   (1) per-row: stored line_total must equal Money::money(taxable+
     *       cgst+sgst+igst+cess) for that exact row.
     *   (2) per-header: a prior ISSUED credit_notes row's own stored
     *       header totals must equal SUM(ALL of its own children, across
     *       every order_item it touches, not just the ones this new
     *       request happens to touch).
     *
     * A violation of either throws — a corrupted historical document must
     * block a new issue, never be silently absorbed/repaired by one.
     */
    private static function assertHistoricalIntegrity(string $tenantId, string $orderId, array $orderItemIds): void
    {
        if ($orderItemIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($orderItemIds), '?'));

        // Which ISSUED credit_notes are even involved with these items?
        $involvedIds = Database::select(
            "SELECT DISTINCT cn.id
               FROM credit_notes cn
               JOIN credit_note_items cni ON cni.credit_note_id = cn.id
              WHERE cn.tenant_id = ? AND cn.order_id = ? AND cn.status = 'ISSUED' AND cni.order_item_id IN ($placeholders)",
            array_merge([$tenantId, $orderId], $orderItemIds)
        );
        if ($involvedIds === []) {
            return;
        }
        $creditNoteIds = array_column($involvedIds, 'id');
        $cnPlaceholders = implode(',', array_fill(0, count($creditNoteIds), '?'));

        $headers = Database::select(
            "SELECT id, subtotal, discount_amount, taxable_amount, cgst_amount, sgst_amount, igst_amount, cess_amount, round_off, total_amount
               FROM credit_notes WHERE id IN ($cnPlaceholders)",
            $creditNoteIds
        );

        // ALL children of every involved note — not just the ones on the
        // order_items this request happens to touch, so a multi-item
        // historical note's own header reconciliation is checked against
        // its true, complete child set.
        $allChildren = Database::select(
            "SELECT credit_note_id, discount_amount, taxable_amount, cgst_amount, sgst_amount, igst_amount, cess_amount, line_total
               FROM credit_note_items WHERE credit_note_id IN ($cnPlaceholders)",
            $creditNoteIds
        );

        // Guard (1) — per-row line_total coherence.
        foreach ($allChildren as $row) {
            $expected = Money::money(Money::add(
                (string) $row['taxable_amount'], (string) $row['cgst_amount'], (string) $row['sgst_amount'],
                (string) $row['igst_amount'], (string) $row['cess_amount']
            ));
            if (Money::compare((string) $row['line_total'], $expected) !== 0) {
                throw HttpException::conflict(
                    'A prior issued credit-note line for this order has an internally inconsistent stored line_total and cannot be safely used as financial history. Issue refused.'
                );
            }
        }

        // Guard (2) — per-header reconciliation against its own full child set.
        $childrenByNote = [];
        foreach ($allChildren as $row) {
            $noteId = $row['credit_note_id'];
            foreach (['discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount'] as $col) {
                $childrenByNote[$noteId][$col] = Money::add($childrenByNote[$noteId][$col] ?? '0', (string) $row[$col]);
            }
        }

        foreach ($headers as $header) {
            $sums = $childrenByNote[$header['id']] ?? ['discount_amount' => '0', 'taxable_amount' => '0', 'cgst_amount' => '0', 'sgst_amount' => '0', 'igst_amount' => '0', 'cess_amount' => '0'];
            foreach (['discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount'] as $col) {
                if (Money::compare((string) $header[$col], $sums[$col]) !== 0) {
                    throw HttpException::conflict(
                        'A prior issued credit note\'s own header totals do not reconcile to its child lines and cannot be safely used as financial history. Issue refused.'
                    );
                }
            }
            if (Money::compare((string) $header['round_off'], '0.00') !== 0) {
                throw HttpException::conflict(
                    'A prior issued credit note carries a non-zero round_off, inconsistent with the current no-rounding policy, and cannot be safely used as financial history. Issue refused.'
                );
            }
            $expectedTotal = Money::money(Money::add($sums['taxable_amount'], $sums['cgst_amount'], $sums['sgst_amount'], $sums['igst_amount'], $sums['cess_amount']));
            if (Money::compare((string) $header['total_amount'], $expectedTotal) !== 0) {
                throw HttpException::conflict(
                    'A prior issued credit note\'s own total_amount does not reconcile to its tax components and cannot be safely used as financial history. Issue refused.'
                );
            }
        }
    }

    /** @return array{0:list<array<string,mixed>>,1:array<string,list<array<string,mixed>>>} */
    private static function creditNoteHistory(string $tenantId, string $orderId): array
    {
        $creditNoteRows = Database::select(
            'SELECT cn.id, cn.credit_note_number, cn.status, cn.reason, cn.is_inter_state,
                    cn.place_of_supply, cn.subtotal, cn.discount_amount, cn.taxable_amount,
                    cn.cgst_amount, cn.sgst_amount, cn.igst_amount, cn.cess_amount,
                    cn.round_off, cn.total_amount, cn.created_at, cn.finalized_at,
                    u.name AS created_by_name
               FROM credit_notes cn
               LEFT JOIN users u ON u.id = cn.created_by_user_id
              WHERE cn.tenant_id = :t AND cn.order_id = :o
              ORDER BY cn.created_at ASC, cn.id ASC',
            ['t' => $tenantId, 'o' => $orderId]
        );

        $itemsByCreditNote = [];
        if ($creditNoteRows !== []) {
            $creditNoteIds = array_column($creditNoteRows, 'id');
            $placeholders = implode(',', array_fill(0, count($creditNoteIds), '?'));
            $cniRows = Database::select(
                "SELECT id, credit_note_id, order_item_id, delivery_event_item_id, quantity,
                        rate, discount_amount, tax_rate, cess_rate, taxable_amount,
                        cgst_amount, sgst_amount, igst_amount, cess_amount, line_total
                   FROM credit_note_items
                  WHERE credit_note_id IN ($placeholders)",
                $creditNoteIds
            );
            foreach ($cniRows as $row) {
                $itemsByCreditNote[$row['credit_note_id']][] = $row;
            }
        }

        return [$creditNoteRows, $itemsByCreditNote];
    }

    /** Shape shared by GET history entries, the fresh issue response, and a replay — so no second, divergent representation ever exists. */
    private static function presentCreditNote(array $cn, array $lines): array
    {
        return [
            'id' => $cn['id'],
            'creditNoteNumber' => $cn['credit_note_number'],
            'status' => $cn['status'],
            'reason' => $cn['reason'],
            'isInterState' => (bool) $cn['is_inter_state'],
            'placeOfSupply' => $cn['place_of_supply'],
            'subtotal' => Money::toFloat((string) $cn['subtotal']),
            'discountAmount' => Money::toFloat((string) $cn['discount_amount']),
            'taxableAmount' => Money::toFloat((string) $cn['taxable_amount']),
            'cgstAmount' => Money::toFloat((string) $cn['cgst_amount']),
            'sgstAmount' => Money::toFloat((string) $cn['sgst_amount']),
            'igstAmount' => Money::toFloat((string) $cn['igst_amount']),
            'cessAmount' => Money::toFloat((string) $cn['cess_amount']),
            'roundOff' => Money::toFloat((string) $cn['round_off']),
            'totalAmount' => Money::toFloat((string) $cn['total_amount']),
            'createdByUserName' => $cn['created_by_name'],
            'createdAt' => $cn['created_at'],
            'finalizedAt' => $cn['finalized_at'],
            'items' => array_map(static fn (array $line): array => [
                'id' => $line['id'],
                'orderItemId' => $line['order_item_id'],
                'deliveryEventItemId' => $line['delivery_event_item_id'],
                'quantity' => Money::toFloat((string) $line['quantity']),
                'rate' => Money::toFloat((string) $line['rate']),
                'discountAmount' => Money::toFloat((string) $line['discount_amount']),
                'taxRate' => Money::toFloat((string) $line['tax_rate']),
                'cessRate' => Money::toFloat((string) $line['cess_rate']),
                'taxableAmount' => Money::toFloat((string) $line['taxable_amount']),
                'cgstAmount' => Money::toFloat((string) $line['cgst_amount']),
                'sgstAmount' => Money::toFloat((string) $line['sgst_amount']),
                'igstAmount' => Money::toFloat((string) $line['igst_amount']),
                'cessAmount' => Money::toFloat((string) $line['cess_amount']),
                'lineTotal' => Money::toFloat((string) $line['line_total']),
            ], $lines),
        ];
    }

    private static function presentIssuedNoteById(string $creditNoteId, string $tenantId): array
    {
        $cn = Database::selectOne(
            'SELECT cn.*, u.name AS created_by_name
               FROM credit_notes cn
               LEFT JOIN users u ON u.id = cn.created_by_user_id
              WHERE cn.id = :i AND cn.tenant_id = :t',
            ['i' => $creditNoteId, 't' => $tenantId]
        );
        $lines = Database::select(
            'SELECT id, credit_note_id, order_item_id, delivery_event_item_id, quantity,
                    rate, discount_amount, tax_rate, cess_rate, taxable_amount,
                    cgst_amount, sgst_amount, igst_amount, cess_amount, line_total
               FROM credit_note_items WHERE credit_note_id = :c',
            ['c' => $creditNoteId]
        );

        return self::presentCreditNote($cn, $lines);
    }

    private static function buildCreditFingerprint(string $orderId, string $reason, array $normalizedItems): string
    {
        $payload = [
            'orderId' => $orderId,
            'reason' => $reason,
            'items' => array_map(static function (array $item): array {
                ksort($item);

                return $item;
            }, $normalizedItems),
        ];
        ksort($payload);

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * Pure-payload validation, no DB access, checked before the
     * transaction ever opens. Quantity is canonicalized to its exact 3dp
     * Money::weight() string HERE — the same string is used for the
     * fingerprint AND the actually-stored quantity, so "1.5"/"1.50"/"1.500"
     * are indistinguishable from this point on.
     *
     * @return list<array{orderItemId:string,quantity:string}>
     */
    private static function assertAndNormalizeCreditItems(mixed $items): array
    {
        if (!is_array($items) || $items === []) {
            throw HttpException::validation(['items' => ['At least one item is required to issue a credit note.']]);
        }

        $seen = [];
        $normalized = [];

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['orderItemId']) || !is_string($item['orderItemId']) || $item['orderItemId'] === '') {
                throw HttpException::validation(['items' => ['Each item must include a valid orderItemId.']]);
            }

            $orderItemId = $item['orderItemId'];
            if (isset($seen[$orderItemId])) {
                throw HttpException::validation(['items' => ['Duplicate orderItemId "' . $orderItemId . '" in the same request.']]);
            }
            $seen[$orderItemId] = true;

            $quantityRaw = $item['quantity'] ?? null;
            if (!is_numeric($quantityRaw)) {
                throw HttpException::validation(['items' => ['quantity must be a number for item ' . $orderItemId . '.']]);
            }

            $quantity = Money::weight((string) $quantityRaw);
            if (Money::compare($quantity, '0') <= 0) {
                throw HttpException::validation(['items' => ['quantity must be greater than zero for item ' . $orderItemId . '.']]);
            }

            $normalized[] = ['orderItemId' => $orderItemId, 'quantity' => $quantity];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['orderItemId'] <=> $b['orderItemId']);

        return $normalized;
    }
}
