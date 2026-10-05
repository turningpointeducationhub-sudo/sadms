<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7G2 — credit-note ISSUE write path
 * (CreditNoteService::issue()): idempotency, Model-C cumulative monetary
 * allocation, historical-integrity hard guards, VALIDATE-ALL-FIRST,
 * document numbering, audit, and real-HTTP concurrency.
 *
 * Every fixture goes through real write paths (real dispatch, real Driver
 * rejection, real closeRemaining()) except pre-existing credit-note facts,
 * which are direct Database::insert()s exactly like
 * test_delivery7b.php/test_credit_note_eligibility.php's own established
 * convention — the one exception being CreditNoteService::issue() itself,
 * which is the real, unmodified application code under test throughout.
 *
 * Run: php test_credit_note_issue.php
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
use App\Core\HttpException;
use App\Domain\CreditNoteService;
use App\Support\Money;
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

function assertStatus(callable $fn, int $expectedStatus, string $context): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        if ($e->status !== $expectedStatus) {
            throw new \RuntimeException("$context: expected status $expectedStatus, got {$e->status} ({$e->getMessage()})");
        }

        return $e;
    }
    throw new \RuntimeException("$context: expected an HttpException with status $expectedStatus, nothing was thrown");
}

function cinInvoiceFor(string $orderId): array
{
    $invoice = Database::selectOne('SELECT id, total_amount FROM invoices WHERE order_id = :o', ['o' => $orderId]);
    assertTrue($invoice !== null, "invoice must exist for order $orderId");

    return $invoice;
}

/** Direct, test-only insert into credit_notes/credit_note_items — mirrors test_credit_note_eligibility.php's own cnSeedCreditNote() exactly, duplicated locally per this codebase's established narrow-duplication-over-coupling convention between sibling test files. */
function cinSeedCreditNote(string $orderId, string $invoiceId, string $retailerId, array $items, array $overrides = []): array
{
    $creditNoteId = Uuid::v4();
    $row = array_merge([
        'id' => $creditNoteId, 'tenant_id' => D6A_TENANT_A, 'order_id' => $orderId, 'invoice_id' => $invoiceId,
        'retailer_id' => $retailerId, 'credit_note_number' => 'CN-TEST-' . substr($creditNoteId, -8),
        'status' => 'ISSUED', 'reason' => 'Permanent delivery shortfall', 'total_amount' => '0.00',
        'created_by_user_id' => D6A_ADMIN_ID,
    ], $overrides);
    Database::insert('credit_notes', $row);

    foreach ($items as $item) {
        Database::insert('credit_note_items', array_merge([
            'id' => Uuid::v4(), 'credit_note_id' => $creditNoteId, 'order_item_id' => $item['orderItemId'],
            'quantity' => $item['quantity'], 'rate' => $item['rate'] ?? '100.00', 'tax_rate' => $item['taxRate'] ?? '0.00',
            'taxable_amount' => $item['taxableAmount'] ?? '0.00', 'cgst_amount' => $item['cgstAmount'] ?? '0.00',
            'sgst_amount' => $item['sgstAmount'] ?? '0.00', 'line_total' => $item['lineTotal'] ?? '0.00',
        ], $item['fieldOverrides'] ?? []));
    }

    return ['id' => $creditNoteId] + $row;
}

function cinOrderFixture(string $suffix, string $qty = '10.000', string $unitPrice = '100.00'): array
{
    drcSetAdmin();
    $f = drcSeedOrderWithItems($suffix, [['productName' => "Cin$suffix", 'quantity' => $qty, 'unitPrice' => $unitPrice]]);
    $itemId = $f['itemIds']["Cin$suffix"];
    drcDispatch($f['orderId'], $suffix);
    $invoice = cinInvoiceFor($f['orderId']);

    return ['orderId' => $f['orderId'], 'retailerId' => $f['retailerId'], 'itemId' => $itemId, 'invoice' => $invoice];
}

// =====================================================================
// Basic issue / trace tests
// =====================================================================

check('TRACE A — unpaid: invoice 1000, closure 2, issue full credit -> ISSUED note, net 800, outstanding 800', function () {
    drcSetAdmin();
    $f = cinOrderFixture('a');
    assertSame('1000.00', (string) $f['invoice']['total_amount']);
    drcSeedClosure($f['orderId'], $f['itemId'], '2.000');

    $result = CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [
        ['orderItemId' => $f['itemId'], 'quantity' => '2'],
    ], Uuid::v4());

    assertSame('ISSUED', $result['status']);
    assertTrue($result['finalizedAt'] !== null, 'finalizedAt set');
    assertSame(200.0, $result['totalAmount'], '10 x 100 taxable, tax_rate 0 -> 2 units = 200.00');
    assertSame(0.0, $result['roundOff'], 'round_off pinned to 0.00');

    $read = CreditNoteService::eligibilityForOrder($f['orderId']);
    $pos = $read['financialPosition'];
    assertSame(800.0, $pos['netReceivableAmount']);
    assertSame(800.0, $pos['outstandingAmount']);
});

check('76. MISSING INVOICE — 422, zero writes', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnmi', [['productName' => 'CnMi', 'quantity' => '10.000']]);
    $itemId = $f['itemIds']['CnMi'];
    // Deliberately never dispatched -- no invoice exists.
    drcSeedClosure($f['orderId'], $itemId, '2.000');

    $cnBefore = (int) Database::scalar('SELECT COUNT(*) FROM credit_notes');
    $numBefore = Database::select('SELECT * FROM number_sequences');

    assertStatus(function () use ($f, $itemId) {
        CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $itemId, 'quantity' => '2']], Uuid::v4());
    }, 422, 'missing invoice must be refused');

    assertSame($cnBefore, (int) Database::scalar('SELECT COUNT(*) FROM credit_notes'), 'zero credit_notes written');
    assertSame($numBefore, Database::select('SELECT * FROM number_sequences'), 'zero document number consumed');
});

check('77. NO CLOSURE — rejected/replanned-only quantity, 422', function () {
    drcSetAdmin();
    $f = cinOrderFixture('nc');
    // No closure seeded at all.
    assertStatus(function () use ($f) {
        CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '1']], Uuid::v4());
    }, 422, 'no closure at all must be refused');
});

check('78. PARTIAL CREDIT — closed 4, issue 2, creditable 2 remains', function () {
    drcSetAdmin();
    $f = cinOrderFixture('pc');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');

    CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '2']], Uuid::v4());

    $read = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = null;
    foreach ($read['items'] as $i) { if ($i['orderItemId'] === $f['itemId']) $item = $i; }
    assertSame(2.0, $item['creditableQty']);
});

check('79. MULTIPLE NOTES — closed 4, issue 1.5 then 2.5, fully credited, third blocked', function () {
    drcSetAdmin();
    $f = cinOrderFixture('mn');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');

    CreditNoteService::issue($f['orderId'], 'Note A', [['orderItemId' => $f['itemId'], 'quantity' => '1.5']], Uuid::v4());
    CreditNoteService::issue($f['orderId'], 'Note B', [['orderItemId' => $f['itemId'], 'quantity' => '2.5']], Uuid::v4());

    $read = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = null;
    foreach ($read['items'] as $i) { if ($i['orderItemId'] === $f['itemId']) $item = $i; }
    assertTrue($item === null || $item['creditableQty'] === 0.0, 'fully credited');

    assertStatus(function () use ($f) {
        CreditNoteService::issue($f['orderId'], 'Note C', [['orderItemId' => $f['itemId'], 'quantity' => '0.5']], Uuid::v4());
    }, 422, 'third issue must be blocked');
});

check('80. DRAFT ROW PRESENT — ignored, full real credit still succeeds', function () {
    drcSetAdmin();
    $f = cinOrderFixture('dr');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    cinSeedCreditNote($f['orderId'], $f['invoice']['id'], $f['retailerId'], [['orderItemId' => $f['itemId'], 'quantity' => '2.000']], ['status' => 'DRAFT']);

    $result = CreditNoteService::issue($f['orderId'], 'Real issue', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    assertSame('ISSUED', $result['status']);
    assertSame(400.0, $result['totalAmount'], 'DRAFT ignored entirely -- full 4 units credited fresh');
});

check('81. CANCELLED ROW PRESENT — ignored, full real credit still succeeds', function () {
    drcSetAdmin();
    $f = cinOrderFixture('cr');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    cinSeedCreditNote($f['orderId'], $f['invoice']['id'], $f['retailerId'], [['orderItemId' => $f['itemId'], 'quantity' => '2.000']], ['status' => 'CANCELLED']);

    $result = CreditNoteService::issue($f['orderId'], 'Real issue', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    assertSame(400.0, $result['totalAmount'], 'CANCELLED ignored entirely');
});

check('82. DECIMAL — closed 1.250, issue 1.250, exact', function () {
    drcSetAdmin();
    $f = cinOrderFixture('dec');
    drcSeedClosure($f['orderId'], $f['itemId'], '1.250');

    $result = CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '1.250']], Uuid::v4());
    assertSame(1.25, $result['items'][0]['quantity']);
    assertSame(125.0, $result['totalAmount'], '1.25 x 100 unit price = 125.00');
});

check('83. MULTI-TAX — Item A 5% GST, Item B 18% GST, one request, independent stored splits', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnmt', [
        ['productName' => 'CnMtA', 'quantity' => '10.000'],
        ['productName' => 'CnMtB', 'quantity' => '10.000'],
    ]);
    $itemA = $f['itemIds']['CnMtA'];
    $itemB = $f['itemIds']['CnMtB'];
    Database::update('order_items', ['tax_rate' => '5.00', 'taxable_amount' => '1000.00', 'cgst_amount' => '25.00', 'sgst_amount' => '25.00', 'line_total' => '1050.00'], 'id = :id', ['id' => $itemA]);
    Database::update('order_items', ['tax_rate' => '18.00', 'taxable_amount' => '1000.00', 'cgst_amount' => '90.00', 'sgst_amount' => '90.00', 'line_total' => '1180.00'], 'id = :id', ['id' => $itemB]);
    drcDispatch($f['orderId'], 'cnmt');
    cinInvoiceFor($f['orderId']);
    drcSeedClosure($f['orderId'], $itemA, '10.000');
    drcSeedClosure($f['orderId'], $itemB, '10.000');

    $result = CreditNoteService::issue($f['orderId'], 'Multi-tax', [
        ['orderItemId' => $itemA, 'quantity' => '10'],
        ['orderItemId' => $itemB, 'quantity' => '10'],
    ], Uuid::v4());

    $lineA = null; $lineB = null;
    foreach ($result['items'] as $line) {
        if ($line['orderItemId'] === $itemA) $lineA = $line;
        if ($line['orderItemId'] === $itemB) $lineB = $line;
    }
    assertSame(25.0, $lineA['cgstAmount']);
    assertSame(25.0, $lineA['sgstAmount']);
    assertSame(90.0, $lineB['cgstAmount']);
    assertSame(90.0, $lineB['sgstAmount']);
    assertSame(1050.0, $lineA['lineTotal']);
    assertSame(1180.0, $lineB['lineTotal']);
});

check('75. VALIDATE-ALL-FIRST — item A valid, item B over-credit: zero writes for the whole request', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnva', [
        ['productName' => 'CnVaA', 'quantity' => '10.000', 'unitPrice' => '100.00'],
        ['productName' => 'CnVaB', 'quantity' => '10.000', 'unitPrice' => '100.00'],
    ]);
    $itemA = $f['itemIds']['CnVaA'];
    $itemB = $f['itemIds']['CnVaB'];
    drcDispatch($f['orderId'], 'cnva');
    cinInvoiceFor($f['orderId']);
    drcSeedClosure($f['orderId'], $itemA, '5.000');
    drcSeedClosure($f['orderId'], $itemB, '1.000');

    $cnBefore = (int) Database::scalar('SELECT COUNT(*) FROM credit_notes');
    $cniBefore = (int) Database::scalar('SELECT COUNT(*) FROM credit_note_items');
    $auditBefore = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    $numBefore = Database::select('SELECT * FROM number_sequences');

    assertStatus(function () use ($f, $itemA, $itemB) {
        CreditNoteService::issue($f['orderId'], 'Reason', [
            ['orderItemId' => $itemA, 'quantity' => '2'],
            ['orderItemId' => $itemB, 'quantity' => '5'], // exceeds closed 1
        ], Uuid::v4());
    }, 422, 'item B over-credit must fail the WHOLE request');

    assertSame($cnBefore, (int) Database::scalar('SELECT COUNT(*) FROM credit_notes'), 'zero credit_notes -- item A never written either');
    assertSame($cniBefore, (int) Database::scalar('SELECT COUNT(*) FROM credit_note_items'));
    assertSame($auditBefore, (int) Database::scalar('SELECT COUNT(*) FROM audit_logs'));
    assertSame($numBefore, Database::select('SELECT * FROM number_sequences'));
});

// =====================================================================
// Full-line / partial-line / historical rounding traces
// =====================================================================

check('35. MANDATORY — full-line monetary trace: three qty1 notes on orderedQty3, taxable100 -> 33.33+33.34+33.33=100.00 exact', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnfl', [['productName' => 'CnFl', 'quantity' => '3.000']]);
    $itemId = $f['itemIds']['CnFl'];
    Database::update('order_items', ['unit_price' => '33.3333', 'taxable_amount' => '100.00', 'line_total' => '100.00'], 'id = :id', ['id' => $itemId]);
    drcDispatch($f['orderId'], 'cnfl');
    cinInvoiceFor($f['orderId']);
    drcSeedClosure($f['orderId'], $itemId, '3.000');

    $r1 = CreditNoteService::issue($f['orderId'], 'Note 1', [['orderItemId' => $itemId, 'quantity' => '1']], Uuid::v4());
    $r2 = CreditNoteService::issue($f['orderId'], 'Note 2', [['orderItemId' => $itemId, 'quantity' => '1']], Uuid::v4());
    $r3 = CreditNoteService::issue($f['orderId'], 'Note 3', [['orderItemId' => $itemId, 'quantity' => '1']], Uuid::v4());

    assertSame(33.33, $r1['items'][0]['taxableAmount']);
    assertSame(33.34, $r2['items'][0]['taxableAmount']);
    assertSame(33.33, $r3['items'][0]['taxableAmount']);
    $cumulative = Money::add((string) $r1['items'][0]['taxableAmount'], (string) $r2['items'][0]['taxableAmount'], (string) $r3['items'][0]['taxableAmount']);
    assertSame('100.00', Money::money($cumulative), 'cumulative reconciles exactly to the original frozen taxable_amount');
});

check('36. PARTIAL LINE TRACE — ordered3, closed2, taxable100: two qty1 issues cumulative 66.67, third blocked', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnpl', [['productName' => 'CnPl', 'quantity' => '3.000']]);
    $itemId = $f['itemIds']['CnPl'];
    Database::update('order_items', ['unit_price' => '33.3333', 'taxable_amount' => '100.00', 'line_total' => '100.00'], 'id = :id', ['id' => $itemId]);
    drcDispatch($f['orderId'], 'cnpl');
    cinInvoiceFor($f['orderId']);
    drcSeedClosure($f['orderId'], $itemId, '2.000');

    $r1 = CreditNoteService::issue($f['orderId'], 'Note 1', [['orderItemId' => $itemId, 'quantity' => '1']], Uuid::v4());
    $r2 = CreditNoteService::issue($f['orderId'], 'Note 2', [['orderItemId' => $itemId, 'quantity' => '1']], Uuid::v4());

    $cumulative = Money::add((string) $r1['items'][0]['taxableAmount'], (string) $r2['items'][0]['taxableAmount']);
    assertSame('66.67', Money::money($cumulative), 'cumulative matches the closed-qty2 target, not the full line');

    assertStatus(function () use ($f, $itemId) {
        CreditNoteService::issue($f['orderId'], 'Note 3', [['orderItemId' => $itemId, 'quantity' => '1']], Uuid::v4());
    }, 422, 'closure only 2 -- a third unit was never creditable');
});

check('HISTORICAL UNDER-ALLOCATION — prior stored 33.32 (below clean 33.33, internally coherent) -> next issue absorbs the difference exactly', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnua', [['productName' => 'CnUa', 'quantity' => '3.000']]);
    $itemId = $f['itemIds']['CnUa'];
    Database::update('order_items', ['unit_price' => '33.3333', 'taxable_amount' => '100.00', 'line_total' => '100.00'], 'id = :id', ['id' => $itemId]);
    drcDispatch($f['orderId'], 'cnua');
    $invoice = cinInvoiceFor($f['orderId']);
    drcSeedClosure($f['orderId'], $itemId, '2.000');

    // Historical row: qty1, taxable 33.32 (slightly under the clean 33.33
    // target), but internally coherent (line_total = taxable, since tax
    // components are 0 here).
    cinSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [
        ['orderItemId' => $itemId, 'quantity' => '1.000', 'taxableAmount' => '33.32', 'lineTotal' => '33.32'],
    ], ['subtotal' => '33.32', 'taxable_amount' => '33.32', 'total_amount' => '33.32']);

    $result = CreditNoteService::issue($f['orderId'], 'Note 2', [['orderItemId' => $itemId, 'quantity' => '1']], Uuid::v4());
    // new cumulative target at qty2 = 66.67; actual previously issued = 33.32; delta = 33.35.
    assertSame(33.35, $result['items'][0]['taxableAmount']);
    $cumulative = Money::add('33.32', (string) $result['items'][0]['taxableAmount']);
    assertSame('66.67', Money::money($cumulative), 'self-healed to the correct cumulative target despite imprecise history');
});

check('HISTORICAL OVER-ALLOCATION — prior stored 40.00 already exceeds its own qty1 ceiling (33.33): refused, not silently offset', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = drcSeedOrderWithItems('cnoa', [['productName' => 'CnOa', 'quantity' => '3.000']]);
    $itemId = $f['itemIds']['CnOa'];
    Database::update('order_items', ['unit_price' => '33.3333', 'taxable_amount' => '100.00', 'line_total' => '100.00'], 'id = :id', ['id' => $itemId]);
    drcDispatch($f['orderId'], 'cnoa');
    $invoice = cinInvoiceFor($f['orderId']);
    drcSeedClosure($f['orderId'], $itemId, '2.000');

    // Historical row: qty1, taxable 40.00 -- already exceeds
    // Money::money(100*1/3)=33.33, the legitimate ceiling for qty1 alone,
    // even though a naive "new cumulative target(66.67) - 40.00 = 26.67"
    // would still look superficially positive.
    cinSeedCreditNote($f['orderId'], $invoice['id'], $f['retailerId'], [
        ['orderItemId' => $itemId, 'quantity' => '1.000', 'taxableAmount' => '40.00', 'lineTotal' => '40.00'],
    ], ['subtotal' => '40.00', 'taxable_amount' => '40.00', 'total_amount' => '40.00']);

    assertStatus(function () use ($f, $itemId) {
        CreditNoteService::issue($f['orderId'], 'Note 2', [['orderItemId' => $itemId, 'quantity' => '1']], Uuid::v4());
    }, 409, 'historical over-allocation must refuse, never merely test "new delta >= 0"');
});

// =====================================================================
// Historical internal-consistency hard guards
// =====================================================================

check('95. HISTORICAL LINE CORRUPTION — a prior ISSUED row with line_total != taxable+taxes blocks any new issue on that item', function () {
    drcSetAdmin();
    $f = cinOrderFixture('hlc');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    cinSeedCreditNote($f['orderId'], $f['invoice']['id'], $f['retailerId'], [
        ['orderItemId' => $f['itemId'], 'quantity' => '2.000', 'taxableAmount' => '200.00', 'lineTotal' => '999.99'],
    ], ['total_amount' => '999.99']);

    $cnBefore = (int) Database::scalar('SELECT COUNT(*) FROM credit_notes');
    assertStatus(function () use ($f) {
        CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '1']], Uuid::v4());
    }, 409, 'internally-inconsistent historical line must block, not be absorbed');
    assertSame($cnBefore, (int) Database::scalar('SELECT COUNT(*) FROM credit_notes'), 'no new document created');
});

check('96. HISTORICAL HEADER CORRUPTION — a prior ISSUED parent whose header disagrees with its own children blocks any new issue on that item', function () {
    drcSetAdmin();
    $f = cinOrderFixture('hhc');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    // Child is internally coherent (line_total = taxable) but the HEADER's
    // own taxable_amount/total_amount disagree with that single child.
    cinSeedCreditNote($f['orderId'], $f['invoice']['id'], $f['retailerId'], [
        ['orderItemId' => $f['itemId'], 'quantity' => '2.000', 'taxableAmount' => '200.00', 'lineTotal' => '200.00'],
    ], ['taxable_amount' => '500.00', 'total_amount' => '500.00']);

    assertStatus(function () use ($f) {
        CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '1']], Uuid::v4());
    }, 409, 'header/child mismatch must block, never be compensated by the next note');
});

// =====================================================================
// Idempotency
// =====================================================================

check('84. SAME KEY REPLAY — retry exact payload: same note, one number, one parent, one set of children, one audit', function () {
    drcSetAdmin();
    $f = cinOrderFixture('sk');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    $key = Uuid::v4();

    $auditBefore = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    $r1 = CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '2']], $key);
    $auditAfterFirst = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    assertSame($auditBefore + 1, $auditAfterFirst, 'exactly one audit row after the first call');

    $r2 = CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '2']], $key);
    $auditAfterSecond = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');

    assertSame($auditAfterFirst, $auditAfterSecond, 'no new audit row on replay');
    assertSame($r1['id'], $r2['id'], 'same credit note');
    assertSame($r1['creditNoteNumber'], $r2['creditNoteNumber']);
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', ['o' => $f['orderId']]), 'exactly one physical parent row');
});

check('85. EQUIVALENT DECIMAL RETRY — "1.5" then "1.500" under the same key must replay, not 409', function () {
    drcSetAdmin();
    $f = cinOrderFixture('ed');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    $key = Uuid::v4();

    $r1 = CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '1.5']], $key);
    $r2 = CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '1.500']], $key);

    assertSame($r1['id'], $r2['id'], 'canonicalized to the identical fingerprint -- replay, not conflict');
});

check('86. SAME KEY DIFFERENT PAYLOAD — different reason/items/quantity -> 409', function () {
    drcSetAdmin();
    $f = cinOrderFixture('dp');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    $key = Uuid::v4();

    CreditNoteService::issue($f['orderId'], 'Reason A', [['orderItemId' => $f['itemId'], 'quantity' => '2']], $key);

    assertStatus(function () use ($f, $key) {
        CreditNoteService::issue($f['orderId'], 'Reason B', [['orderItemId' => $f['itemId'], 'quantity' => '2']], $key);
    }, 409, 'different reason under the same key must conflict');

    assertStatus(function () use ($f, $key) {
        CreditNoteService::issue($f['orderId'], 'Reason A', [['orderItemId' => $f['itemId'], 'quantity' => '1']], $key);
    }, 409, 'materially different quantity under the same key must conflict');
});

// =====================================================================
// Document number
// =====================================================================

check('91. DOCUMENT NUMBER FORMAT — CN/<financial year>/<sequence>, using DocumentNumber::financialYear()', function () {
    drcSetAdmin();
    $f = cinOrderFixture('dn');
    drcSeedClosure($f['orderId'], $f['itemId'], '2.000');

    $result = CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '2']], Uuid::v4());
    $expectedYear = \App\Domain\DocumentNumber::financialYear();
    assertTrue((bool) preg_match('#^CN/' . preg_quote($expectedYear, '#') . '/\d{5}$#', $result['creditNoteNumber']), 'unexpected format: ' . $result['creditNoteNumber']);
});

check('92/93. ISSUE STATUS — every created row is ISSUED, finalized_at non-null, round_off=0.00, no DRAFT ever created', function () {
    drcSetAdmin();
    $f = cinOrderFixture('is');
    drcSeedClosure($f['orderId'], $f['itemId'], '2.000');

    CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '2']], Uuid::v4());

    $row = Database::selectOne('SELECT status, finalized_at, round_off FROM credit_notes WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame('ISSUED', $row['status']);
    assertTrue($row['finalized_at'] !== null, 'finalized_at non-null');
    assertSame('0.00', (string) $row['round_off']);
    assertSame(0, (int) Database::scalar("SELECT COUNT(*) FROM credit_notes WHERE order_id = :o AND status = 'DRAFT'", ['o' => $f['orderId']]), 'zero DRAFT rows ever created by issue()');
});

// =====================================================================
// GET after issue
// =====================================================================

check('54. GET AFTER ISSUE — immediately reflects the new note, updated creditedQty/creditableQty/financial position', function () {
    drcSetAdmin();
    $f = cinOrderFixture('ga');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');

    CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '1.5']], Uuid::v4());

    $read = CreditNoteService::eligibilityForOrder($f['orderId']);
    $item = null;
    foreach ($read['items'] as $i) { if ($i['orderItemId'] === $f['itemId']) $item = $i; }
    assertSame(1.5, $item['alreadyCreditedQty']);
    assertSame(2.5, $item['creditableQty']);
    assertSame(1, count($read['creditNotes']));
    assertSame('ISSUED', $read['creditNotes'][0]['status']);
    assertSame(150.0, $read['financialPosition']['activeCreditNoteAmount']);
});

// =====================================================================
// Zero side effects on every failure path
// =====================================================================

check('97. ZERO SIDE EFFECT — every failed validation path leaves every table unchanged', function () {
    drcSetAdmin();
    $f = cinOrderFixture('zs');
    drcSeedClosure($f['orderId'], $f['itemId'], '2.000');

    $tables = ['credit_notes', 'credit_note_items', 'number_sequences', 'audit_logs', 'payments', 'invoices', 'order_items', 'partial_delivery_closures', 'products', 'stock_movements', 'orders', 'retailers'];
    $before = [];
    foreach ($tables as $t) {
        $before[$t] = (int) Database::scalar("SELECT COUNT(*) FROM `$t`");
    }
    $retailerRowBefore = Database::selectOne('SELECT * FROM retailers WHERE id = :i', ['i' => $f['retailerId']]);
    $orderRowBefore = Database::selectOne('SELECT * FROM orders WHERE id = :i', ['i' => $f['orderId']]);

    // Over-request: closed=2, ask for 5.
    assertStatus(function () use ($f) {
        CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '5']], Uuid::v4());
    }, 422, 'over-request must fail');

    foreach ($tables as $t) {
        assertSame($before[$t], (int) Database::scalar("SELECT COUNT(*) FROM `$t`"), "$t row count changed on a failed issue");
    }
    assertSame($retailerRowBefore, Database::selectOne('SELECT * FROM retailers WHERE id = :i', ['i' => $f['retailerId']]), 'retailers row byte-for-byte unchanged (DO_NOT_MUTATE)');
    assertSame($orderRowBefore, Database::selectOne('SELECT * FROM orders WHERE id = :i', ['i' => $f['orderId']]), 'orders row byte-for-byte unchanged (paid_amount/payment_status untouched)');
});

check('58/93. ORIGINAL INVOICE + PAYMENTS byte-for-byte unchanged after a successful issue', function () {
    drcSetAdmin();
    $f = cinOrderFixture('inv');
    drcSeedClosure($f['orderId'], $f['itemId'], '2.000');
    $invoiceRowBefore = Database::selectOne('SELECT * FROM invoices WHERE id = :i', ['i' => $f['invoice']['id']]);

    $paymentId = Uuid::v4();
    Database::insert('payments', [
        'id' => $paymentId, 'tenant_id' => D6A_TENANT_A, 'order_id' => $f['orderId'], 'retailer_id' => $f['retailerId'],
        'received_by_id' => D6A_ADMIN_ID, 'amount' => '500.00', 'method' => 'CASH',
    ]);
    $paymentRowBefore = Database::selectOne('SELECT * FROM payments WHERE id = :i', ['i' => $paymentId]);

    CreditNoteService::issue($f['orderId'], 'Reason', [['orderItemId' => $f['itemId'], 'quantity' => '2']], Uuid::v4());

    assertSame($invoiceRowBefore, Database::selectOne('SELECT * FROM invoices WHERE id = :i', ['i' => $f['invoice']['id']]), 'invoice byte-for-byte unchanged');
    assertSame($paymentRowBefore, Database::selectOne('SELECT * FROM payments WHERE id = :i', ['i' => $paymentId]), 'payment row byte-for-byte unchanged');
});

// =====================================================================
// 87-89. MANDATORY — real HTTP concurrency (php -S + curl_multi, never two
// sequential method calls).
// =====================================================================

const CIN_PORT = 8130;
const CIN_BASE = 'http://127.0.0.1:' . CIN_PORT;

function cinStartServer(): mixed
{
    $process = proc_open(
        sprintf('exec php -S 127.0.0.1:%d %s', CIN_PORT, escapeshellarg(__DIR__ . '/test_credit_note_race_router.php')),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, __DIR__
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Could not start php -S server');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $ch = curl_init(CIN_BASE . '/orders/x/credit-notes');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300, CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A], CURLOPT_POSTFIELDS => '{}']);
        $r = curl_exec($ch);
        if ($r !== false) {
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    if (!$ready) {
        proc_terminate($process);
        throw new \RuntimeException('Server did not become ready');
    }

    return $process;
}

function cinIssueHandle(string $orderId, array $items, string $reason, string $idempotencyKey): \CurlHandle
{
    $ch = curl_init(CIN_BASE . '/orders/' . $orderId . '/credit-notes');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_POSTFIELDS => json_encode(['reason' => $reason, 'items' => $items, 'idempotencyKey' => $idempotencyKey], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

function cinPaymentHandle(string $orderId, string $amount, string $idempotencyKey): \CurlHandle
{
    $ch = curl_init(CIN_BASE . '/orders/' . $orderId . '/payments');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_POSTFIELDS => json_encode(['amount' => $amount, 'method' => 'CASH', 'paidOn' => date('c'), 'idempotencyKey' => $idempotencyKey], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

function cinRaceExec(\CurlHandle $h1, \CurlHandle $h2): array
{
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $h1);
    curl_multi_add_handle($mh, $h2);
    $active = null;
    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) {
            curl_multi_select($mh);
        }
    } while ($active && $status === CURLM_OK);
    $s1 = curl_getinfo($h1, CURLINFO_HTTP_CODE);
    $s2 = curl_getinfo($h2, CURLINFO_HTTP_CODE);
    $b1 = curl_multi_getcontent($h1);
    $b2 = curl_multi_getcontent($h2);
    curl_multi_remove_handle($mh, $h1);
    curl_multi_remove_handle($mh, $h2);
    curl_multi_close($mh);

    return [$s1, $s2, $b1, $b2];
}

check('87. MANDATORY — real HTTP concurrency, different keys: closed 2, two simultaneous qty2 issues -> exactly one succeeds, no over-credit', function () {
    drcSetAdmin();
    $f = cinOrderFixture('c87');
    drcSeedClosure($f['orderId'], $f['itemId'], '2.000');

    $process = cinStartServer();
    try {
        $h1 = cinIssueHandle($f['orderId'], [['orderItemId' => $f['itemId'], 'quantity' => '2']], 'Race A', Uuid::v4());
        $h2 = cinIssueHandle($f['orderId'], [['orderItemId' => $f['itemId'], 'quantity' => '2']], 'Race B', Uuid::v4());
        [$s1, $s2] = cinRaceExec($h1, $h2);

        $successes = (int) ($s1 === 200) + (int) ($s2 === 200);
        assertSame(1, $successes, "exactly one of the two concurrent issues succeeded (statuses: $s1, $s2)");
        assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM credit_notes WHERE order_id = :o AND status = 'ISSUED'", ['o' => $f['orderId']]), 'exactly one ISSUED credit note total');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('88. MANDATORY — real HTTP concurrency, SAME key: two identical simultaneous requests -> both succeed via one write + one replay, one number, one audit', function () {
    drcSetAdmin();
    $f = cinOrderFixture('c88');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');

    $process = cinStartServer();
    try {
        $key = Uuid::v4();
        $items = [['orderItemId' => $f['itemId'], 'quantity' => '4']];
        $auditBefore = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');

        $h1 = cinIssueHandle($f['orderId'], $items, 'Same reason', $key);
        $h2 = cinIssueHandle($f['orderId'], $items, 'Same reason', $key);
        [$s1, $s2] = cinRaceExec($h1, $h2);

        assertSame(200, $s1, 'first request succeeds');
        assertSame(200, $s2, 'second (same-key) request succeeds via idempotent replay');
        assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', ['o' => $f['orderId']]), 'exactly one physical note');
        assertSame($auditBefore + 1, (int) Database::scalar('SELECT COUNT(*) FROM audit_logs'), 'exactly one audit row');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('89. MANDATORY — real HTTP concurrency, payment vs. credit-note issue on the SAME order: no lost payment, no double credit, no deadlock', function () {
    drcSetAdmin();
    $f = cinOrderFixture('c89');
    drcSeedClosure($f['orderId'], $f['itemId'], '2.000');

    $process = cinStartServer();
    try {
        $h1 = cinIssueHandle($f['orderId'], [['orderItemId' => $f['itemId'], 'quantity' => '2']], 'Credit', Uuid::v4());
        $h2 = cinPaymentHandle($f['orderId'], '300.00', Uuid::v4());
        [$s1, $s2, $b1, $b2] = cinRaceExec($h1, $h2);

        assertSame(200, $s1, 'credit-note issue succeeds: ' . $b1);
        assertSame(201, $s2, 'payment succeeds (PaymentController::store() returns 201 Created): ' . $b2);

        assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', ['o' => $f['orderId']]), 'no duplicate credit');
        assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $f['orderId']]), 'no lost payment');

        $order = Database::selectOne('SELECT paid_amount FROM orders WHERE id = :i', ['i' => $f['orderId']]);
        assertSame('300.00', (string) $order['paid_amount'], 'payment cache correctly reflects the one real payment');

        $read = CreditNoteService::eligibilityForOrder($f['orderId']);
        assertSame(800.0, $read['financialPosition']['netReceivableAmount'], '1000 - 200 credit (2 units x 100)');
        assertSame(500.0, $read['financialPosition']['outstandingAmount'], '800 net - 300 paid');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
