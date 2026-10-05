<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7G1 — read-only credit-note eligibility/history
 * model (schema foundation + CreditNoteService::eligibilityForOrder()).
 *
 * credit_notes/credit_note_items remain entirely dormant in this phase —
 * every credit-note row this file inserts is a direct Database::insert(),
 * exactly the same "bypass the not-yet-built write service, only the
 * scenario under test exercises real code" convention test_delivery7b.php
 * already established for these exact two tables. The one piece of REAL,
 * unmodified application code exercised here is
 * App\Domain\CreditNoteService — the new Phase 7G1 read-only service.
 *
 * Run: php test_credit_note_eligibility.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require_once __DIR__ . '/src/Domain/PaymentService.php'; // 2026-09-26: CreditNoteService::issue() refreshes the settlement status.
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php'; // Document history (2026-09-22) -- CreditNoteService::issue() now calls DocumentSellerSnapshot::captureAtIssue(), which needs this.
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';

use App\Core\Auth;
use App\Core\Database;
use App\Domain\CreditNoteService;
use App\Support\Uuid;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;

    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

/** Locate one item's eligibility row by orderItemId, or null if absent (not a creditable candidate). */
function cnItem(array $result, string $orderItemId): ?array
{
    foreach ($result['items'] as $item) {
        if ($item['orderItemId'] === $orderItemId) {
            return $item;
        }
    }

    return null;
}

function cnInvoiceFor(string $orderId): array
{
    $invoice = Database::selectOne('SELECT id, total_amount FROM invoices WHERE order_id = :o', ['o' => $orderId]);
    assertTrue($invoice !== null, "invoice must exist for order $orderId (real dispatch path raises it)");

    return $invoice;
}

/**
 * Direct, test-only insert into the still-dormant credit_notes/
 * credit_note_items tables — mirrors test_delivery7b.php's own established
 * convention exactly. `items` is a list of
 * [orderItemId, quantity, rate?, taxRate?, taxableAmount?, lineTotal?].
 */
function cnSeedCreditNote(string $orderId, string $invoiceId, string $retailerId, array $items, array $overrides = []): array
{
    $creditNoteId = Uuid::v4();
    $row = array_merge([
        'id' => $creditNoteId,
        'tenant_id' => D6A_TENANT_A,
        'order_id' => $orderId,
        'invoice_id' => $invoiceId,
        'retailer_id' => $retailerId,
        'credit_note_number' => 'CN-TEST-' . substr($creditNoteId, -8),
        'status' => 'ISSUED',
        'reason' => 'Permanent delivery shortfall',
        'total_amount' => '0.00',
        'created_by_user_id' => D6A_ADMIN_ID,
    ], $overrides);
    Database::insert('credit_notes', $row);

    foreach ($items as $item) {
        Database::insert('credit_note_items', array_merge([
            'id' => Uuid::v4(),
            'credit_note_id' => $creditNoteId,
            'order_item_id' => $item['orderItemId'],
            'quantity' => $item['quantity'],
            'rate' => $item['rate'] ?? '100.00',
            'tax_rate' => $item['taxRate'] ?? '0.00',
            'taxable_amount' => $item['taxableAmount'] ?? '0.00',
            'line_total' => $item['lineTotal'] ?? '0.00',
        ], $item['fieldOverrides'] ?? []));
    }

    return ['id' => $creditNoteId] + $row;
}

// =====================================================================
// A-C. Schema shape + migration idempotency
// =====================================================================

check('A. credit_notes has idempotency_key + request_fingerprint + a unique index tolerant of NULL', function () {
    $columns = Database::select(
        "SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_notes'
            AND COLUMN_NAME IN ('idempotency_key', 'request_fingerprint')"
    );
    assertSame(2, count($columns), 'both new columns present');
    foreach ($columns as $col) {
        assertSame('YES', $col['IS_NULLABLE'], $col['COLUMN_NAME'] . ' must be nullable');
    }

    $index = Database::select(
        "SELECT COLUMN_NAME FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_notes' AND INDEX_NAME = 'uq_credit_notes_idempotency'
          ORDER BY SEQ_IN_INDEX"
    );
    assertSame(['tenant_id', 'idempotency_key'], array_column($index, 'COLUMN_NAME'), 'unique index is exactly (tenant_id, idempotency_key)');
});

check('B. migration applies twice cleanly (idempotent, no-op second time)', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_18_credit_notes_idempotency.sql') . ' 2>&1; echo "EXIT:$?"');
    assertTrue($out !== null && str_contains($out, 'EXIT:0'), 'second application must exit 0: ' . $out);
});

check('C. Vehicle Planning Phase 7G2 — issue() is the ONLY write-shaped public method on CreditNoteService (no second, unapproved write path snuck in alongside it)', function () {
    $publicMethods = get_class_methods(CreditNoteService::class);
    $writeShaped = array_values(array_filter($publicMethods, static fn (string $m): bool =>
        str_starts_with(strtolower($m), 'issue') || str_starts_with(strtolower($m), 'create')
        || str_starts_with(strtolower($m), 'update') || str_starts_with(strtolower($m), 'delete')
    ));
    assertSame(['issue'], $writeShaped, 'exactly one write-shaped public method, named issue, nothing else');
});

// =====================================================================
// D-G. Creditable quantity — basic, multiple closures, multiple credit
// notes, over-credit inconsistency
// =====================================================================

check('D. creditableQty = closed - credited, basic single closure/single credit', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnd', [['productName' => 'CnD', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnD'];
    drcDispatch($f['orderId'], 'cnd');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '4.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [
        ['orderItemId' => $itemId, 'quantity' => '1.500'],
    ]);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertTrue($item !== null, 'item present as a creditable candidate');
    assertSame(4.0, $item['permanentlyClosedQty']);
    assertSame(1.5, $item['alreadyCreditedQty']);
    assertSame(2.5, $item['creditableQty']);
    assertSame([], $result['inconsistencies']);
});

check('35. MANDATORY — multiple closures on the same item aggregate correctly (1.5 + 2.5 = 4.0 closed)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnmc', [['productName' => 'CnMc', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnMc'];
    drcDispatch($f['orderId'], 'cnmc');
    cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '1.500');
    drcSeedClosure($f['orderId'], $itemId, '2.500');

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertSame(4.0, $item['permanentlyClosedQty'], 'two active closures sum to 4.0');
    assertSame(4.0, $item['creditableQty'], 'nothing credited yet, fully creditable');
});

check('37. MANDATORY — multiple credit notes on one item aggregate correctly (1 + 1.5 = 2.5 credited, 1.5 remains creditable)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnmn', [['productName' => 'CnMn', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnMn'];
    drcDispatch($f['orderId'], 'cnmn');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '4.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '1.000']]);
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '1.500']]);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertSame(2, count($result['creditNotes']), 'both credit notes appear in history, no one-note-per-order assumption');
    assertSame(2.5, $item['alreadyCreditedQty']);
    assertSame(1.5, $item['creditableQty']);
});

check('38. MANDATORY — over-credit surfaces an explicit inconsistency, never a silent negative creditable', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnoc', [['productName' => 'CnOc', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnOc'];
    drcDispatch($f['orderId'], 'cnoc');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '2.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '3.000']]);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertSame(0.0, $item['creditableQty'], 'clamped to 0 for display, never -1');
    assertSame(1, count($result['inconsistencies']));
    assertSame('OVER_CREDITED', $result['inconsistencies'][0]['type']);
    assertSame($itemId, $result['inconsistencies'][0]['orderItemId']);
    assertSame(2.0, $result['inconsistencies'][0]['permanentlyClosedQty']);
    assertSame(3.0, $result['inconsistencies'][0]['alreadyCreditedQty']);
});

check('94. MANDATORY (7G2) — OVER_CREDITED_AMOUNT surfaces when a stored ISSUED monetary component exceeds its legitimate cumulative ceiling, even though the quantity itself is not over-credited', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnca', [['productName' => 'CnCa', 'quantity' => '10.000', 'unitPrice' => '10.00']]);
    $itemId = $f['itemIds']['CnCa'];
    drcDispatch($f['orderId'], 'cnca');
    $invoice = cnInvoiceFor($f['orderId']);
    // orderedQty=10, taxable=100.00 (10 x 10.00, tax_rate=0). closedQty=2 ->
    // allowed ceiling at qty2 is Money::money(100.00 * 2/10) = 20.00.
    drcSeedClosure($f['orderId'], $itemId, '2.000');
    // Quantity itself is NOT over-credited (2 issued == 2 closed), but the
    // stored taxable_amount (25.00) exceeds the 20.00 the closed quantity
    // could ever legitimately allow — a corruption only a component-level
    // check can catch.
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [
        ['orderItemId' => $itemId, 'quantity' => '2.000', 'taxableAmount' => '25.00'],
    ]);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertSame(0.0, $item['creditableQty'], 'quantity-wise fully credited, not itself flagged as OVER_CREDITED');

    $amountInconsistencies = array_values(array_filter($result['inconsistencies'], fn ($i) => $i['type'] === 'OVER_CREDITED_AMOUNT'));
    assertSame(1, count($amountInconsistencies), 'exactly one OVER_CREDITED_AMOUNT entry');
    assertSame($itemId, $amountInconsistencies[0]['orderItemId']);
    assertSame('taxable_amount', $amountInconsistencies[0]['component']);
    assertSame(20.0, $amountInconsistencies[0]['allowedAmount']);
    assertSame(25.0, $amountInconsistencies[0]['actualIssuedAmount']);
});

check('39. MANDATORY — a CANCELLED credit note does not consume active creditable quantity', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cncc', [['productName' => 'CnCc', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnCc'];
    drcDispatch($f['orderId'], 'cncc');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '4.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '2.000']], ['status' => 'CANCELLED']);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertSame(0.0, $item['alreadyCreditedQty'], 'CANCELLED note contributes nothing to the active ledger');
    assertSame(4.0, $item['creditableQty'], 'full closed quantity remains creditable');
    assertSame(1, count($result['creditNotes']), 'the CANCELLED note still appears in history, never dropped');
    assertSame('CANCELLED', $result['creditNotes'][0]['status']);
});

check('14/18. MANDATORY (7G1 final gate) — a DRAFT credit note does NOT count toward the active ledger (ACTIVE_CREDIT_POLICY=ISSUED_ONLY)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cndr', [['productName' => 'CnDr', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnDr'];
    drcDispatch($f['orderId'], 'cndr');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '4.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '1.000']], ['status' => 'DRAFT']);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertSame(0.0, $item['alreadyCreditedQty'], 'DRAFT does not consume the ledger — not yet legally issued');
    assertSame(4.0, $item['creditableQty'], 'full closed quantity remains available for a genuine ISSUE action');
});

// =====================================================================
// 24-27. MANDATORY (7G1 final gate) — DRAFT / ISSUED / CANCELLED /
// combined financial traces, proving ACTIVE_CREDIT_POLICY=ISSUED_ONLY end
// to end.
// =====================================================================

check('24. TRACE — DRAFT credit note 200: activeCreditNoteAmount 0, net receivable unchanged at 1000, outstanding 1000, qty NOT consumed', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cntd', [['productName' => 'CnTd', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']['CnTd'];
    drcDispatch($f['orderId'], 'cntd');
    $invoice = cnInvoiceFor($f['orderId']);
    assertSame('1000.00', (string) $invoice['total_amount']);

    drcSeedClosure($f['orderId'], $itemId, '2.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '2.000']], ['status' => 'DRAFT', 'total_amount' => '200.00']);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $pos = $result['financialPosition'];
    assertSame(0.0, $pos['activeCreditNoteAmount'], 'a draft is not yet legally issued');
    assertSame(1000.0, $pos['netReceivableAmount'], 'unchanged from the gross invoice amount');
    assertSame(1000.0, $pos['outstandingAmount']);
    assertSame(2.0, cnItem($result, $itemId)['creditableQty'], 'draft does not consume creditable quantity either');
});

check('25. TRACE — ISSUED credit note 200: net receivable 800, outstanding 800 (no payment)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnti', [['productName' => 'CnTi', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']['CnTi'];
    drcDispatch($f['orderId'], 'cnti');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '2.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '2.000']], ['status' => 'ISSUED', 'total_amount' => '200.00']);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $pos = $result['financialPosition'];
    assertSame(200.0, $pos['activeCreditNoteAmount']);
    assertSame(800.0, $pos['netReceivableAmount']);
    assertSame(800.0, $pos['outstandingAmount']);
    assertSame(2.0, cnItem($result, $itemId)['alreadyCreditedQty']);
});

check('26. TRACE — CANCELLED credit note 200: net receivable unchanged at 1000, quantity not consumed', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cntc', [['productName' => 'CnTc', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']['CnTc'];
    drcDispatch($f['orderId'], 'cntc');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '2.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '2.000']], ['status' => 'CANCELLED', 'total_amount' => '200.00']);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $pos = $result['financialPosition'];
    assertSame(0.0, $pos['activeCreditNoteAmount']);
    assertSame(1000.0, $pos['netReceivableAmount']);
    assertSame(2.0, cnItem($result, $itemId)['creditableQty'], 'cancelled note never consumes the ledger');
});

check('27. TRACE — DRAFT 1.5 + ISSUED 1 on closed 4: creditable 3 (only ISSUED consumed), financially credited 1, net receivable reduced by the ISSUED amount only', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cntx', [['productName' => 'CnTx', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']['CnTx'];
    drcDispatch($f['orderId'], 'cntx');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '4.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '1.500']], ['status' => 'DRAFT', 'total_amount' => '150.00']);
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '1.000']], ['status' => 'ISSUED', 'total_amount' => '100.00']);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    // Available quantity for a further real ISSUE action: the DRAFT does
    // not reserve anything under ISSUED_ONLY — closed 4 - ISSUED 1 = 3.
    assertSame(1.0, $item['alreadyCreditedQty'], 'financially credited: ISSUED only');
    assertSame(3.0, $item['creditableQty'], 'available for a new credit action: DRAFT does not reserve');
    $pos = $result['financialPosition'];
    assertSame(100.0, $pos['activeCreditNoteAmount'], 'only the ISSUED 100 reduces net receivable, never the DRAFT 150');
    assertSame(900.0, $pos['netReceivableAmount']);
});

// =====================================================================
// H-I. Missing invoice / no closure at all
// =====================================================================

check('40. MANDATORY — closed qty exists but the order was never dispatched (no invoice): explicit inconsistency, no substitution', function () {
    drcSetAdmin();
    drcSeedBase();
    // Deliberately NOT dispatched — no invoice will exist. Closure is
    // inserted directly (the real write path cannot reach this order-item
    // at all without a dispatch/delivery attempt first), constructing the
    // otherwise-unreachable "closed but uninvoiced" edge case on purpose.
    $f = drcSeedOrderWithItems('cnmi', [['productName' => 'CnMi', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnMi'];

    drcSeedClosure($f['orderId'], $itemId, '2.000');

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    assertTrue($result['invoice'] === null, 'no invoice present');
    $item = cnItem($result, $itemId);
    assertTrue($item !== null, 'item still listed (it does have a closure)');
    assertSame(2.0, $item['permanentlyClosedQty']);
    assertSame(0.0, $item['creditablePreview']['totalAmount'], 'no financial preview computed without an invoice to adjust');
    assertTrue($result['financialPosition'] === null, 'no financial position without an invoice');
    $types = array_column($result['inconsistencies'], 'type');
    assertTrue(in_array('INVOICE_MISSING', $types, true), 'INVOICE_MISSING inconsistency surfaced');
});

check('91. TEST TRACE K — no closure at all: merely-rejected/replanned quantity is blocked (item absent from creditable candidates)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnnc', [['productName' => 'CnNc', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnNc'];
    $dispatch = drcDispatch($f['orderId'], 'cnnc');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '4.000', 'rejected' => '3.000']]);
    drcSetAdmin();

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    assertTrue(cnItem($result, $itemId) === null, 'rejected-but-not-closed quantity is not a creditable candidate at all');
});

// =====================================================================
// J. Decimal precision
// =====================================================================

check('42. MANDATORY — decimal quantity exact: closed 1.250, credited 0.500 -> creditable 0.750', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cndc', [['productName' => 'CnDc', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnDc'];
    drcDispatch($f['orderId'], 'cndc');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '1.250');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '0.500']]);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertSame(0.75, $item['creditableQty']);
});

// =====================================================================
// K. Multi-tax-rate order
// =====================================================================

check('multi-tax-rate order: Item A (GST 5%) and Item B (GST 18%) computed independently, no blended rate', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnmt', [
        ['productName' => 'CnMtA', 'quantity' => '10.000'],
        ['productName' => 'CnMtB', 'quantity' => '10.000'],
    ]);
    $itemA = $f['itemIds']['CnMtA'];
    $itemB = $f['itemIds']['CnMtB'];

    // Direct fixture override — drcSeedOrderWithItems() always writes
    // tax_rate=0.00; this test's own subject is independent per-line tax
    // fidelity, so the two lines are given genuinely different GST rates
    // and matching taxable/tax amounts here, exactly like every other
    // Phase 7 test that needed a fixture shape its shared helper does not
    // produce by default.
    Database::update('order_items', ['tax_rate' => '5.00', 'taxable_amount' => '1000.00', 'cgst_amount' => '25.00', 'sgst_amount' => '25.00', 'line_total' => '1050.00'], 'id = :id', ['id' => $itemA]);
    Database::update('order_items', ['tax_rate' => '18.00', 'taxable_amount' => '1000.00', 'cgst_amount' => '90.00', 'sgst_amount' => '90.00', 'line_total' => '1180.00'], 'id = :id', ['id' => $itemB]);

    drcDispatch($f['orderId'], 'cnmt');
    cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemA, '10.000');
    drcSeedClosure($f['orderId'], $itemB, '10.000');

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $rowA = cnItem($result, $itemA);
    $rowB = cnItem($result, $itemB);

    assertSame(5.0, $rowA['taxRate']);
    assertSame(18.0, $rowB['taxRate']);
    // Fully closed and uncredited -> ratio 1, preview equals the full line.
    assertSame(1000.0, $rowA['creditablePreview']['taxableAmount']);
    assertSame(25.0, $rowA['creditablePreview']['cgstAmount']);
    assertSame(25.0, $rowA['creditablePreview']['sgstAmount']);
    assertSame(1000.0, $rowB['creditablePreview']['taxableAmount']);
    assertSame(90.0, $rowB['creditablePreview']['cgstAmount']);
    assertSame(90.0, $rowB['creditablePreview']['sgstAmount']);
});

// =====================================================================
// L-N. Money traces — unpaid / partial payment / overpaid
// =====================================================================

check('43. TEST TRACE — unpaid: invoice 1000, active credit 200, payments 0 -> net 800, outstanding 800, excess 0', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnu', [['productName' => 'CnU', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']['CnU'];
    drcDispatch($f['orderId'], 'cnu');
    $invoice = cnInvoiceFor($f['orderId']);
    assertSame('1000.00', (string) $invoice['total_amount'], 'sanity: 10 x 100');

    drcSeedClosure($f['orderId'], $itemId, '2.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '2.000']], ['total_amount' => '200.00']);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $pos = $result['financialPosition'];
    assertSame(1000.0, $pos['grossInvoiceAmount']);
    assertSame(200.0, $pos['activeCreditNoteAmount']);
    assertSame(800.0, $pos['netReceivableAmount']);
    assertSame(0.0, $pos['paymentsReceived']);
    assertSame(800.0, $pos['outstandingAmount']);
    assertSame(0.0, $pos['excessPaidAmount']);
});

check('44. TEST TRACE — partial payment: invoice 1000, credit 200, payment 600 -> net 800, outstanding 200, excess 0', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnp', [['productName' => 'CnP', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']['CnP'];
    drcDispatch($f['orderId'], 'cnp');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '2.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '2.000']], ['total_amount' => '200.00']);
    Database::insert('payments', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'order_id' => $f['orderId'], 'retailer_id' => $f['retailerId'],
        'received_by_id' => D6A_ADMIN_ID, 'amount' => '600.00', 'method' => 'CASH',
    ]);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $pos = $result['financialPosition'];
    assertSame(800.0, $pos['netReceivableAmount']);
    assertSame(600.0, $pos['paymentsReceived']);
    assertSame(200.0, $pos['outstandingAmount']);
    assertSame(0.0, $pos['excessPaidAmount']);
});

check('45. TEST TRACE — overpaid: invoice 1000, credit 200, payment 1000 -> net 800, outstanding 0, excess 200, payment row untouched', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cno', [['productName' => 'CnO', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']['CnO'];
    drcDispatch($f['orderId'], 'cno');
    $invoice = cnInvoiceFor($f['orderId']);

    drcSeedClosure($f['orderId'], $itemId, '2.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '2.000']], ['total_amount' => '200.00']);
    $paymentId = Uuid::v4();
    Database::insert('payments', [
        'id' => $paymentId, 'tenant_id' => D6A_TENANT_A, 'order_id' => $f['orderId'], 'retailer_id' => $f['retailerId'],
        'received_by_id' => D6A_ADMIN_ID, 'amount' => '1000.00', 'method' => 'CASH',
    ]);
    $paymentBefore = Database::selectOne('SELECT amount, reversed_at FROM payments WHERE id = :i', ['i' => $paymentId]);

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $pos = $result['financialPosition'];
    assertSame(800.0, $pos['netReceivableAmount']);
    assertSame(1000.0, $pos['paymentsReceived']);
    assertSame(0.0, $pos['outstandingAmount']);
    assertSame(200.0, $pos['excessPaidAmount']);

    $paymentAfter = Database::selectOne('SELECT amount, reversed_at FROM payments WHERE id = :i', ['i' => $paymentId]);
    assertSame($paymentBefore, $paymentAfter, 'payment row completely untouched by a read call');
});

// =====================================================================
// O-P. Independence — return-pending / RESTOCK / WRITTEN_OFF, replan
// =====================================================================

check('92. TEST TRACE L — permanent closure + physical return still pending: still creditable (financial independence from physical resolution)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnrp', [['productName' => 'CnRp', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnRp'];
    $dispatch = drcDispatch($f['orderId'], 'cnrp');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '4.000']]);
    drcSetAdmin();
    // Rejected 4, permanently closed 4 — physical return is deliberately
    // left PENDING (no delivery_rejection_returns row at all).
    drcSeedClosure($f['orderId'], $itemId, '4.000');

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = cnItem($result, $itemId);
    assertSame(4.0, $item['creditableQty'], 'creditable regardless of pending physical return');
});

check('33. MANDATORY — released-for-replan remaining quantity is not creditable (never closed, structurally excluded)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnrl', [['productName' => 'CnRl', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnRl'];
    $dispatch = rfrRealDispatch($f['orderId'], 'cnrl');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '0.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);

    \App\Domain\VehiclePlanService::releaseForReplan($dispatch['planId'], $f['orderId'], 'Replan remaining 4', Uuid::v4());

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    assertTrue(cnItem($result, $itemId) === null, 'released-for-replan remaining qty never appears as a creditable candidate — it was never closed');
});

check('34. MANDATORY — delivered quantity alone is not creditable', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cndl', [['productName' => 'CnDl', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnDl'];
    $dispatch = drcDispatch($f['orderId'], 'cndl');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '10.000', 'rejected' => '0.000']]);
    drcSetAdmin();

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    assertTrue(cnItem($result, $itemId) === null, 'fully delivered quantity is never a creditable candidate');
});

// =====================================================================
// Q. Tenant safety
// =====================================================================

check('48. MANDATORY — cross-tenant order is not accessible', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnts', [['productName' => 'CnTs', 'quantity' => '10.000']], ['tenant_id' => D6A_TENANT_B]);

    Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => D6A_TENANT_A, 'role' => 'SUPER_ADMIN']);
    assertStatus(function () use ($f) {
        CreditNoteService::eligibilityForOrder($f['orderId']);
    }, 404, 'a Tenant B order must be invisible to a Tenant A caller');
});

function assertStatus(callable $fn, int $expectedStatus, string $context): void
{
    try {
        $fn();
    } catch (\App\Core\HttpException $e) {
        assertSame($expectedStatus, $e->status, $context);

        return;
    }
    throw new \RuntimeException("$context: expected an HttpException with status $expectedStatus, nothing was thrown");
}

// =====================================================================
// R. Zero write side effects
// =====================================================================

check('46. MANDATORY — repeated read calls leave every table byte-for-byte unchanged', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnzw', [['productName' => 'CnZw', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnZw'];
    drcDispatch($f['orderId'], 'cnzw');
    $invoice = cnInvoiceFor($f['orderId']);
    drcSeedClosure($f['orderId'], $itemId, '4.000');
    cnSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [['orderItemId' => $itemId, 'quantity' => '1.000']]);

    $tables = ['credit_notes', 'credit_note_items', 'invoices', 'orders', 'order_items', 'partial_delivery_closures', 'products', 'stock_movements', 'audit_logs', 'number_sequences'];
    $before = [];
    foreach ($tables as $t) {
        $before[$t] = (int) Database::scalar("SELECT COUNT(*) FROM `$t`");
    }
    $invoiceRowBefore = Database::selectOne('SELECT * FROM invoices WHERE id = :i', ['i' => $invoice['id']]);
    $numberSeqBefore = Database::select('SELECT * FROM number_sequences');

    CreditNoteService::eligibilityForOrder($f['orderId']);
    CreditNoteService::eligibilityForOrder($f['orderId']);
    CreditNoteService::eligibilityForOrder($f['orderId']);

    foreach ($tables as $t) {
        assertSame($before[$t], (int) Database::scalar("SELECT COUNT(*) FROM `$t`"), "$t row count changed");
    }
    assertSame($invoiceRowBefore, Database::selectOne('SELECT * FROM invoices WHERE id = :i', ['i' => $invoice['id']]), 'invoice row byte-for-byte unchanged');
    assertSame($numberSeqBefore, Database::select('SELECT * FROM number_sequences'), 'no document number consumed (DOCUMENT_NUMBER_CALLS=0)');
});

// =====================================================================
// S. Query count / no N+1
// =====================================================================

check('47. MANDATORY — fixed query call-site count, none inside a per-item loop', function () {
    // Vehicle Planning Phase 7G2 — the file now has two public entry
    // points (eligibilityForOrder() read, issue() write) sharing several
    // helper methods, so a single whole-file magic-number call-site count
    // is no longer the meaningful signal it was in 7G1 (adding a helper
    // shifts the total without changing per-call-scaling behavior at all).
    // The real property under test — "does this scale with item count" —
    // is instead proven directly: no Database:: call sits inside the
    // per-order-item read loop, none inside the per-requested-item
    // VALIDATION loop in issue() (the SEPARATE, later loop that inserts
    // one credit_note_items row per item is expected and fine — writing N
    // rows for N requested items is not an N+1 read pattern), and a
    // read-call-site count is still asserted as a regression trip-wire.
    // 2026-09-25 refund register — the financialPosition computation's own
    // paymentsReceived query moved OUT of this file into the new
    // OrderFinancialPosition::compute()/computeExact() (shared, refund-
    // aware, called by both this class and RefundService — see that
    // class's own doc comment), so the count here deliberately drops by
    // one, 16 -> 15. OrderFinancialPosition itself is a fixed, non-looped
    // two-query method (verified by inspection, not by a second trip-wire
    // here — it is never called per-item, only once per eligibilityForOrder()
    // or recordCompletedRefund() call), so the "no N+1" property this test
    // exists to protect is preserved, just relocated.
    $source = file_get_contents(__DIR__ . '/src/Domain/CreditNoteService.php');
    $callSites = preg_match_all('/Database::(select|selectOne|scalar)\(/', $source);
    assertSame(15, $callSites, 'expected exactly 15 Database read call sites across the whole file (regression trip-wire — update deliberately if a genuinely new query is added)');

    if (preg_match('/foreach \(\$orderItems as \$oi\) \{[^}]*Database::/s', $source) === 1) {
        throw new \RuntimeException('a Database:: call was found inside the per-order-item loop in eligibilityForOrder()');
    }

    $issueSource = substr($source, (int) strpos($source, 'public static function issue('));
    $validationLoopSource = substr($issueSource, 0, (int) strpos($issueSource, '$prepared[] ='));
    if (preg_match('/foreach \(\$normalizedItems as \$item\) \{.*Database::/s', $validationLoopSource) === 1) {
        throw new \RuntimeException('a Database:: call was found inside the per-item validation loop in issue(), before the prepared[] assignment');
    }

    // Functional confirmation: 6 items, all creditable, completes correctly.
    drcSetAdmin();
    drcSeedBase();
    $specs = [];
    for ($i = 1; $i <= 6; $i++) {
        $specs[] = ['productName' => "CnBulk$i", 'quantity' => '10.000'];
    }
    $f = drcSeedOrderWithItems('cnq', $specs);
    drcDispatch($f['orderId'], 'cnq');
    foreach ($f['itemIds'] as $itemId) {
        drcSeedClosure($f['orderId'], $itemId, '2.000');
    }

    $result = CreditNoteService::eligibilityForOrder($f['orderId']);
    assertSame(6, count($result['items']), 'all 6 closed items present');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
