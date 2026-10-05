<?php declare(strict_types=1);

/**
 * 2026-09-25 refund register — RefundService/OrderFinancialPosition direct
 * write-path tests: the exact owner-specified ₹1,000/₹400 five-payment
 * matrix, excessive/zero/negative rejection, idempotent replay, duplicate-
 * reference detection, the audited correction mechanism (void-only and
 * void+replacement), cross-check against payments/credit-notes/retailer
 * exposure staying untouched. Cross-tenant/wrong-role/real-HTTP-concurrency
 * checks are in test_refund_router.php's own MANDATORY block, the same
 * split test_credit_note_issue.php/test_credit_note_race_router.php already
 * established.
 *
 * Run: php test_refund_service.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php';
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require_once __DIR__ . '/src/Domain/PaymentService.php';
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\CreditNoteService;
use App\Domain\PaymentService;
use App\Domain\RefundService;
use App\Support\Uuid;

// Reset once, up front -- every fixture below uses a unique suffix so
// checks never collide WITHIN one run, but this guarantees the file is
// also safely re-runnable against a database that already has rows from a
// prior run of this or a sibling suite sharing sadms_delivery6a_test.
drcSeedBase();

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

/** 10 units @ ₹100 = ₹1,000 invoice, real dispatch, real invoice — mirrors test_credit_note_issue.php's own cinOrderFixture() exactly, duplicated locally per this codebase's established sibling-test-file convention. */
function rfsOrderFixture(string $suffix): array
{
    drcSetAdmin();
    $f = drcSeedOrderWithItems($suffix, [['productName' => "Rfs$suffix", 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $f['itemIds']["Rfs$suffix"];
    drcDispatch($f['orderId'], $suffix);
    $invoice = Database::selectOne('SELECT id, total_amount FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]);
    assertTrue($invoice !== null, "invoice must exist for order {$f['orderId']}");

    return ['orderId' => $f['orderId'], 'retailerId' => $f['retailerId'], 'itemId' => $itemId, 'invoice' => $invoice];
}

/** The owner's exact fixture: 6 delivered/4 closed -> ₹400 credit note against the ₹1,000 invoice, net receivable ₹600. Optionally paid $paidAmount before the credit note (matches demo_p4_paid_invoice_scenarios.php's own scenario shape). */
function rfsScenario(string $suffix, ?string $paidAmount): array
{
    $f = rfsOrderFixture($suffix);
    if ($paidAmount !== null) {
        PaymentService::create($f['orderId'], [
            'amount' => $paidAmount, 'method' => 'CASH', 'paidOn' => date('Y-m-d'),
            'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4(),
        ]);
    }
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());

    return $f;
}

/** A distinct cash-voucher number per recorded payout — a real payout always has its own. */
function rfsVoucher(): string
{
    return 'CV-' . strtoupper(substr(str_replace('-', '', Uuid::v4()), 0, 10));
}

function rfsPosition(string $orderId): array
{
    return CreditNoteService::eligibilityForOrder($orderId)['financialPosition'];
}

// =====================================================================
// The owner's exact five-payment matrix
// =====================================================================

check('1. Paid 0 -> refund due 0', function () {
    $f = rfsScenario('r1', null);
    $pos = rfsPosition($f['orderId']);
    assertSame(0.0, $pos['refundDueAmount']);
    assertSame(0.0, $pos['completedRefundAmount']);
    assertSame(600.0, $pos['outstandingAmount']);
});

check('2. Paid 500 -> refund due 0', function () {
    $f = rfsScenario('r2', '500.00');
    $pos = rfsPosition($f['orderId']);
    assertSame(0.0, $pos['refundDueAmount']);
    assertSame(100.0, $pos['outstandingAmount']);
});

check('3. Paid 600 (exactly net receivable) -> refund due 0, outstanding 0', function () {
    $f = rfsScenario('r3', '600.00');
    $pos = rfsPosition($f['orderId']);
    assertSame(0.0, $pos['refundDueAmount']);
    assertSame(0.0, $pos['outstandingAmount']);
});

check('4. Paid 800 -> refund due 200', function () {
    $f = rfsScenario('r4', '800.00');
    $pos = rfsPosition($f['orderId']);
    assertSame(200.0, $pos['refundDueAmount']);
    assertSame(0.0, $pos['outstandingAmount']);
    // excessPaidAmount kept as a back-compat alias, same value.
    assertSame(200.0, $pos['excessPaidAmount']);
});

check('5. Paid 1000 (fully prepaid) -> refund due 400', function () {
    $f = rfsScenario('r5', '1000.00');
    $pos = rfsPosition($f['orderId']);
    assertSame(400.0, $pos['refundDueAmount']);
});

// =====================================================================
// Recording, partial-then-remaining, and the exact owner sequence
// =====================================================================

check('6. Recording 100 against the 800-paid case leaves 100 refund due', function () {
    $f = rfsScenario('r6', '800.00');

    $refund = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => 'First partial payout', 'creditNoteId' => null,
        'idempotencyKey' => Uuid::v4(),
    ]);
    assertSame('active', $refund['status']);
    assertSame(100.0, $refund['amount']);

    $pos = rfsPosition($f['orderId']);
    assertSame(100.0, $pos['refundDueAmount']);
    assertSame(100.0, $pos['completedRefundAmount']);
});

check('7. Recording the remaining 100 leaves zero refund due and zero outstanding', function () {
    $f = rfsScenario('r7', '800.00');

    RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);
    RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'BANK_TRANSFER',
        'reference' => 'UTR000111', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    $pos = rfsPosition($f['orderId']);
    assertSame(0.0, $pos['refundDueAmount']);
    assertSame(0.0, $pos['outstandingAmount']);
    assertSame(200.0, $pos['completedRefundAmount']);
    assertSame(600.0, $pos['netMoneyRetainedAmount'], '800 paid - 200 refunded = 600, exactly netReceivable');
});

check('8. Refunds cannot be recorded where none is due (0-paid case)', function () {
    $f = rfsScenario('r8', null);
    assertStatus(function () use ($f) {
        RefundService::recordCompletedRefund($f['orderId'], [
            'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
            'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
        ]);
    }, 422, 'no refund due at all must be refused');
});

check('9. Excessive amount (more than currently due) is rejected, zero write', function () {
    $f = rfsScenario('r9', '800.00'); // due = 200
    $before = (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]);

    assertStatus(function () use ($f) {
        RefundService::recordCompletedRefund($f['orderId'], [
            'amount' => '250.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
            'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
        ]);
    }, 409, 'exceeding the due amount must be refused');

    assertSame($before, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]), 'zero rows written on refusal');
});

check('10. Zero and negative amounts rejected', function () {
    $f = rfsScenario('r10', '800.00');
    foreach (['0.00', '-10.00'] as $bad) {
        assertStatus(function () use ($f, $bad) {
            RefundService::recordCompletedRefund($f['orderId'], [
                'amount' => $bad, 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
                'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
            ]);
        }, 422, "amount $bad must be refused");
    }
});

check('11. BANK_TRANSFER without a reference is rejected', function () {
    $f = rfsScenario('r11', '800.00');
    assertStatus(function () use ($f) {
        RefundService::recordCompletedRefund($f['orderId'], [
            'amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'BANK_TRANSFER',
            'reference' => null, 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
        ]);
    }, 422, 'bank transfer requires a reference');
});

check('12. Future payout date is rejected', function () {
    $f = rfsScenario('r12', '800.00');
    assertStatus(function () use ($f) {
        RefundService::recordCompletedRefund($f['orderId'], [
            'amount' => '100.00', 'payoutDate' => date('Y-m-d', strtotime('+2 days')), 'method' => 'CASH',
            'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
        ]);
    }, 422, 'a future payout date must be refused');
});

// =====================================================================
// Idempotent replay / duplicate-reference detection
// =====================================================================

check('13. Exact retry (same key, same payload — reference typed with different spacing/case) replays the original row; a changed payload under the same key is refused', function () {
    $f = rfsScenario('r13', '800.00');
    $key = Uuid::v4();

    $first = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => 'cv 13-a', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => $key,
    ]);
    $second = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '100', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => '  CV   13-A ', 'notes' => '', 'creditNoteId' => null, 'idempotencyKey' => $key,
    ]);
    assertSame($first['id'], $second['id'], 'idempotent replay returns the SAME row');
    assertSame('CV 13-A', $first['reference'], 'stored normalized');

    assertStatus(fn () => RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '150.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => 'CV 13-A', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => $key,
    ]), 409, 'same key, changed amount');
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]));
});

check('14. Duplicate bank reference on the same order is rejected; a different reference for a genuine second partial payout is allowed', function () {
    $f = rfsScenario('r14', '1000.00'); // due = 400

    RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '150.00', 'payoutDate' => date('Y-m-d'), 'method' => 'BANK_TRANSFER',
        'reference' => 'UTR-DUP-1', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    assertStatus(function () use ($f) {
        RefundService::recordCompletedRefund($f['orderId'], [
            'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'BANK_TRANSFER',
            'reference' => 'UTR-DUP-1', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
        ]);
    }, 409, 'reusing the same reference must be refused as a likely duplicate');

    // A genuinely separate partial payout, different reference -- allowed.
    $second = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'BANK_TRANSFER',
        'reference' => 'UTR-DUP-2', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);
    assertSame('active', $second['status']);
});

// =====================================================================
// Audited correction mechanism
// =====================================================================

check('15. Void-only correction: original excluded from totals, nothing new written', function () {
    $f = rfsScenario('r15', '800.00'); // due 200

    $refund = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);
    assertSame(0.0, rfsPosition($f['orderId'])['refundDueAmount'], 'fully refunded, due 0');

    $result = RefundService::correctRefund($refund['id'], 'Recorded by mistake -- no payout actually made', null);
    assertSame('corrected', $result['corrected']['status']);
    assertTrue($result['replacement'] === null, 'void-only writes no replacement row');

    $pos = rfsPosition($f['orderId']);
    assertSame(200.0, $pos['refundDueAmount'], 'the mistaken row no longer counts -- due is back to 200');
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]), 'still exactly one row -- nothing deleted, nothing added');

    // The original row's own amount/date/method are untouched -- never edited.
    $raw = Database::selectOne('SELECT amount, method FROM refunds WHERE id = :id', ['id' => $refund['id']]);
    assertSame('200.00', (string) $raw['amount'], 'original amount never edited');
});

check('16. Void-with-replacement correction: wrong amount corrected to the right one, in the same audited row family', function () {
    $f = rfsScenario('r16', '800.00'); // due 200

    $mistaken = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '150.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    $result = RefundService::correctRefund($mistaken['id'], 'Typed 150 instead of the actual 180 paid out', [
        'amount' => '180.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => 'Corrected amount', 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    assertSame('corrected', $result['corrected']['status']);
    assertTrue($result['replacement'] !== null, 'replacement row created');
    assertSame($mistaken['id'], $result['replacement']['supersedesRefundId']);
    assertSame(180.0, $result['replacement']['amount']);

    $pos = rfsPosition($f['orderId']);
    assertSame(20.0, $pos['refundDueAmount'], '200 due - 180 correctly refunded (150 excluded)');
    assertSame(180.0, $pos['completedRefundAmount']);

    assertSame(2, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]), 'original + replacement, both preserved');
});

check('17. Correcting an already-corrected row is rejected', function () {
    $f = rfsScenario('r17', '800.00');
    $refund = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);
    RefundService::correctRefund($refund['id'], 'First correction', null);

    assertStatus(function () use ($refund) {
        RefundService::correctRefund($refund['id'], 'Second attempt', null);
    }, 409, 'double correction must be refused');
});

check('18. Refund history includes corrected rows -- full audit trail, nothing hidden', function () {
    $f = rfsScenario('r18', '800.00');
    $refund = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '50.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);
    RefundService::correctRefund($refund['id'], 'Mistake', null);

    $history = RefundService::historyForOrder(D6A_TENANT_A, $f['orderId']);
    assertSame(1, count($history));
    assertSame('corrected', $history[0]['status']);
});

// =====================================================================
// Untouched-by-design guarantees
// =====================================================================

check('19. Original payment receipts are never touched by recording a refund', function () {
    $f = rfsScenario('r19', '800.00');
    $paymentBefore = Database::selectOne('SELECT amount, reversed_at FROM payments WHERE order_id = :o', ['o' => $f['orderId']]);

    RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    $paymentAfter = Database::selectOne('SELECT amount, reversed_at FROM payments WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame($paymentBefore, $paymentAfter, 'payment row is byte-for-byte unchanged -- not a reversal');
});

check('20. orders.paid_amount is never redefined by a refund', function () {
    $f = rfsScenario('r20', '800.00');
    $before = (string) Database::scalar('SELECT paid_amount FROM orders WHERE id = :i', ['i' => $f['orderId']]);
    assertSame('800.00', $before);

    RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    $after = (string) Database::scalar('SELECT paid_amount FROM orders WHERE id = :i', ['i' => $f['orderId']]);
    assertSame($before, $after, 'orders.paid_amount unchanged -- still the raw payments total, refund-unaware by design');
});

check('21. retailers.outstanding_amount is unaffected by a refund (delivered-value counter, not a payment/refund ledger)', function () {
    $f = rfsScenario('r21', '800.00');
    $before = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :i', ['i' => $f['retailerId']]);

    RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    $after = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :i', ['i' => $f['retailerId']]);
    assertSame($before, $after);
});

check('22. Per-order isolation: order A\'s recorded refund does not change order B\'s own refund-due figure', function () {
    $a = rfsScenario('r22a', '800.00'); // due 200
    $b = rfsScenario('r22b', '1000.00'); // due 400

    RefundService::recordCompletedRefund($a['orderId'], [
        'amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    assertSame(0.0, rfsPosition($a['orderId'])['refundDueAmount']);
    assertSame(400.0, rfsPosition($b['orderId'])['refundDueAmount'], 'order B untouched by order A\'s refund');
});

check('23. Invoice/credit-note amounts remain unchanged by a refund', function () {
    $f = rfsScenario('r23', '800.00');
    $invBefore = (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]);
    $cnBefore = (string) Database::scalar("SELECT COALESCE(SUM(total_amount),0) FROM credit_notes WHERE order_id = :o AND status='ISSUED'", ['o' => $f['orderId']]);

    RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
    ]);

    assertSame($invBefore, (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]));
    assertSame($cnBefore, (string) Database::scalar("SELECT COALESCE(SUM(total_amount),0) FROM credit_notes WHERE order_id = :o AND status='ISSUED'", ['o' => $f['orderId']]));
});

check('24. Multiple issued credit notes -- creditNoteId must be specified explicitly, not guessed', function () {
    $f = rfsOrderFixture('r24');
    // Paid in full on the ₹1,000 invoice BEFORE any credit note (after one, the 2026-09-26 limit refuses it).
    PaymentService::create($f['orderId'], [
        'amount' => '1000.00', 'method' => 'CASH', 'paidOn' => date('Y-m-d'),
        'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4(),
    ]);
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    CreditNoteService::issue($f['orderId'], 'First shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '2']], Uuid::v4());
    CreditNoteService::issue($f['orderId'], 'Second shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '2']], Uuid::v4());

    assertStatus(function () use ($f) {
        RefundService::recordCompletedRefund($f['orderId'], [
            'amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
            'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4(),
        ]);
    }, 422, 'ambiguous credit-note linkage must be refused when more than one exists');

    $cn = Database::select("SELECT id FROM credit_notes WHERE order_id = :o AND status='ISSUED' ORDER BY created_at ASC", ['o' => $f['orderId']]);
    $refund = RefundService::recordCompletedRefund($f['orderId'], [
        'amount' => '100.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => rfsVoucher(), 'notes' => null, 'creditNoteId' => $cn[0]['id'], 'idempotencyKey' => Uuid::v4(),
    ]);
    assertSame($cn[0]['id'], $refund['creditNoteId'], 'explicit linkage honored');
});

// =====================================================================
// 2026-09-26 hardening: key reuse, wrong-order correction, audit trail,
// payment-reversal interaction, payment card consistency
// =====================================================================

function rfsRefundInput(string $amount, ?string $key = null, string $method = 'CASH', ?string $reference = null): array
{
    return [
        'amount' => $amount, 'payoutDate' => date('Y-m-d'), 'method' => $method,
        'reference' => $reference ?? rfsVoucher(), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => $key ?? Uuid::v4(),
    ];
}

check('25. An idempotency key already spent on another order is refused, never replayed as this order\'s refund', function () {
    $a = rfsScenario('r25a', '800.00');
    $b = rfsScenario('r25b', '800.00');
    $key = Uuid::v4();
    RefundService::recordCompletedRefund($a['orderId'], rfsRefundInput('50.00', $key));

    assertStatus(fn () => RefundService::recordCompletedRefund($b['orderId'], rfsRefundInput('50.00', $key)), 409, 'cross-order key reuse');
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $b['orderId']]), 'nothing written on order B');
    assertSame(200.0, rfsPosition($b['orderId'])['refundDueAmount'], 'order B still owes its full 200');
});

check('26. Correcting a refund through a different order\'s URL is refused as not found, and changes nothing', function () {
    $a = rfsScenario('r26a', '800.00');
    $b = rfsScenario('r26b', '800.00');
    $refund = RefundService::recordCompletedRefund($a['orderId'], rfsRefundInput('50.00'));

    assertStatus(fn () => RefundService::correctRefund($refund['id'], 'wrong order', null, $b['orderId']), 404, 'wrong order id');
    assertTrue(Database::scalar('SELECT corrected_at FROM refunds WHERE id = :id', ['id' => $refund['id']]) === null, 'still uncorrected');

    // The right order id works.
    $ok = RefundService::correctRefund($refund['id'], 'right order', null, $a['orderId']);
    assertSame('corrected', $ok['corrected']['status']);
});

check('27. A replacement that reuses an existing idempotency key is refused and the whole correction rolls back', function () {
    $f = rfsScenario('r27', '800.00');
    $original = RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('50.00'));
    $other = RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('20.00'));

    $replacement = rfsRefundInput('60.00', $other['idempotencyKey']);
    assertStatus(fn () => RefundService::correctRefund($original['id'], 'typo', $replacement), 409, 'reused replacement key');

    assertTrue(Database::scalar('SELECT corrected_at FROM refunds WHERE id = :id', ['id' => $original['id']]) === null, 'original NOT corrected — rolled back');
    assertTrue(Database::scalar('SELECT supersedes_refund_id FROM refunds WHERE id = :id', ['id' => $other['id']]) === null, 'the unrelated row was never stamped as a replacement');
    assertSame(2, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]));
    assertSame(130.0, rfsPosition($f['orderId'])['refundDueAmount'], '200 − 50 − 20');
});

check('28. Recording and correcting both leave an audit_logs entry; the correction reason is recorded', function () {
    $f = rfsScenario('r28', '800.00');
    $refund = RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('70.00'));
    RefundService::correctRefund($refund['id'], 'Amount keyed wrongly', rfsRefundInput('75.00'));

    $actions = array_column(Database::select(
        "SELECT action FROM audit_logs WHERE entity_type = 'refund' AND entity_id = :id",
        ['id' => $refund['id']]
    ), 'action');
    sort($actions); // both rows can share a created_at millisecond — order is not what is under test
    assertSame(['corrected', 'recorded'], $actions, 'audit trail for the original row');
    assertSame('Amount keyed wrongly', (string) Database::scalar('SELECT correction_reason FROM refunds WHERE id = :id', ['id' => $refund['id']]));
    $replacementId = (string) Database::scalar('SELECT id FROM refunds WHERE supersedes_refund_id = :id', ['id' => $refund['id']]);
    assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'refund' AND entity_id = :id AND action = 'recorded'", ['id' => $replacementId]), 'replacement has its own audit entry');
});

check('29. Payment reversed after a refund: refund stays recorded, outstanding includes the money paid back, no further refund allowed', function () {
    $f = rfsScenario('r29', '800.00'); // due 200
    $refund = RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('200.00'));
    $paymentId = (string) Database::scalar('SELECT id FROM payments WHERE order_id = :o', ['o' => $f['orderId']]);
    PaymentService::reverse($paymentId, 'Cheque bounced');

    assertSame('active', RefundService::historyForOrder(D6A_TENANT_A, $f['orderId'])[0]['status'], 'refund not silently invalidated');
    $pos = rfsPosition($f['orderId']);
    assertSame(0.0, $pos['paymentsReceived']);
    assertSame(-200.0, $pos['netMoneyRetainedAmount']);
    assertSame(800.0, $pos['outstandingAmount'], 'net invoice 600 + 200 already paid back');
    assertSame(0.0, $pos['refundDueAmount']);
    assertStatus(fn () => RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('1.00')), 422, 'nothing due any more');
});

check('30. Owner sequence end to end: 800 paid → 100 → 100 → a third payout is refused; receipts and invoice unchanged throughout', function () {
    $f = rfsScenario('r30', '800.00');
    $payment = Database::selectOne('SELECT * FROM payments WHERE order_id = :o', ['o' => $f['orderId']]);
    $invoice = (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]);

    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('100.00'));
    assertSame(100.0, rfsPosition($f['orderId'])['refundDueAmount']);
    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('100.00', null, 'BANK_TRANSFER', 'UTR-R30'));
    $pos = rfsPosition($f['orderId']);
    assertSame(0.0, $pos['refundDueAmount']);
    assertSame(0.0, $pos['outstandingAmount']);
    assertStatus(fn () => RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('0.01')), 422, 'third payout refused');

    assertSame($payment, Database::selectOne('SELECT * FROM payments WHERE order_id = :o', ['o' => $f['orderId']]), 'receipt byte-for-byte unchanged');
    assertSame($invoice, (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]));
});

check('31. Payment card (PaymentService::summaryForOrder) agrees with the credit-note card for every matrix case, before and after refunds', function () {
    $cases = [['q0', null, 600.0, 0.0], ['q5', '500.00', 100.0, 0.0], ['q6', '600.00', 0.0, 0.0], ['q8', '800.00', 0.0, 200.0], ['qa', '1000.00', 0.0, 400.0]];
    foreach ($cases as [$suffix, $paid, $outstanding, $due]) {
        $f = rfsScenario($suffix, $paid);
        $order = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $f['orderId']]);
        $summary = PaymentService::summaryForOrder($order);
        $pos = rfsPosition($f['orderId']);
        assertSame($outstanding, $summary['outstanding'], "paid $paid outstanding");
        assertSame($due, $summary['refundDue'], "paid $paid refund due");
        assertSame($pos['outstandingAmount'], $summary['outstanding']);
        assertSame($pos['refundDueAmount'], $summary['refundDue']);
        if ($due > 0) {
            RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('50.00'));
            $after = PaymentService::summaryForOrder($order);
            assertSame($due - 50.0, $after['refundDue'], "paid $paid after a 50 refund");
            assertSame(rfsPosition($f['orderId'])['refundDueAmount'], $after['refundDue']);
        }
    }
});

// =====================================================================
// 2026-09-26 corrections: required payout reference, duplicate payouts,
// server-side payment limit, invoice billing basis
// =====================================================================

check('33. A CASH refund without a voucher number is refused (blank and whitespace-only too); nothing is generated in its place', function () {
    $f = rfsScenario('r33', '800.00');
    foreach ([null, '', '   '] as $blank) {
        $e = assertStatus(fn () => RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('50.00', null, 'CASH', $blank ?? '')), 422, 'cash without voucher');
        assertTrue(str_contains($e->getMessage(), 'voucher') || str_contains(json_encode($e->errors ?? []), 'voucher'), 'message names the voucher');
    }
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]));
});

check('34. The same payout reference is refused on another order of the same tenant (normalized), in the other method it is a different namespace', function () {
    $a = rfsScenario('r34a', '800.00');
    $b = rfsScenario('r34b', '800.00');
    RefundService::recordCompletedRefund($a['orderId'], rfsRefundInput('50.00', null, 'BANK_TRANSFER', 'UTR 34 XYZ'));
    assertStatus(fn () => RefundService::recordCompletedRefund($b['orderId'], rfsRefundInput('50.00', null, 'BANK_TRANSFER', ' utr  34 xyz')), 409, 'same UTR on another order');
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $b['orderId']]));
    // A cash voucher that happens to carry the same characters is a different document.
    RefundService::recordCompletedRefund($b['orderId'], rfsRefundInput('50.00', null, 'CASH', 'UTR 34 XYZ'));
});

check('35. Correcting a record keeps its genuine reference: replacement reuses it, only the replacement counts', function () {
    $f = rfsScenario('r35', '800.00'); // due 200
    $wrong = RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('150.00', null, 'BANK_TRANSFER', 'UTR-35'));
    $result = RefundService::correctRefund($wrong['id'], 'Amount keyed as 150, transfer was 120', rfsRefundInput('120.00', null, 'BANK_TRANSFER', 'UTR-35'));
    assertSame('UTR-35', $result['replacement']['reference']);
    $pos = rfsPosition($f['orderId']);
    assertSame(120.0, $pos['completedRefundAmount'], 'one counted refund, not two');
    assertSame(80.0, $pos['refundDueAmount']);
    // …and the same payout still cannot be counted a second time.
    assertStatus(fn () => RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('50.00', null, 'BANK_TRANSFER', 'UTR-35')), 409, 'still one payout');
});

check('36. Exact retry of a correction returns the same result; a different correction of the same row is refused', function () {
    $f = rfsScenario('r36', '800.00');
    $row = RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('60.00', null, 'CASH', 'CV-36'));
    $replacement = rfsRefundInput('50.00', null, 'CASH', 'CV-36');
    $first = RefundService::correctRefund($row['id'], 'Typo', $replacement);
    $again = RefundService::correctRefund($row['id'], 'Typo', $replacement);
    assertSame($first['replacement']['id'], $again['replacement']['id'], 'replayed, not re-applied');
    assertSame(2, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]));
    assertStatus(fn () => RefundService::correctRefund($row['id'], 'Typo', rfsRefundInput('40.00', $replacement['idempotencyKey'], 'CASH', 'CV-36')), 409, 'changed replacement');
    assertStatus(fn () => RefundService::correctRefund($row['id'], 'Other reason', null), 409, 'different correction');
});

function rfsPay(string $orderId, string $amount): array
{
    return PaymentService::create($orderId, ['amount' => $amount, 'method' => 'CASH', 'paidOn' => date('Y-m-d'),
        'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4()]);
}

check('37. Payment limit — net invoice 600, paid 500: ₹100 accepted, anything more refused', function () {
    $f = rfsScenario('p37', '500.00');
    assertStatus(fn () => rfsPay($f['orderId'], '100.01'), 409, 'over by a paisa');
    rfsPay($f['orderId'], '100.00');
    assertSame(0.0, rfsPosition($f['orderId'])['outstandingAmount']);
    assertStatus(fn () => rfsPay($f['orderId'], '0.01'), 409, 'nothing left');
});

check('38. Payment limit — net invoice 600, paid 800: another payment refused; after refunding 200, outstanding stays 0 and payment still refused', function () {
    $f = rfsScenario('p38', '800.00');
    assertStatus(fn () => rfsPay($f['orderId'], '1.00'), 409, 'already over-paid');
    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('200.00'));
    assertSame(0.0, rfsPosition($f['orderId'])['outstandingAmount']);
    assertStatus(fn () => rfsPay($f['orderId'], '1.00'), 409, 'settled after refund');
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $f['orderId']]));
});

check('39. Payment limit — a reversal that creates genuine debt lets exactly that debt be collected', function () {
    $f = rfsScenario('p39', '800.00');
    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('200.00'));
    $paymentId = (string) Database::scalar('SELECT id FROM payments WHERE order_id = :o', ['o' => $f['orderId']]);
    PaymentService::reverse($paymentId, 'Cheque bounced');
    // net invoice 600, retained 0 − 200 → 800 genuinely owed.
    assertStatus(fn () => rfsPay($f['orderId'], '800.01'), 409, 'more than the debt');
    rfsPay($f['orderId'], '800.00');
    $pos = rfsPosition($f['orderId']);
    assertSame(0.0, $pos['outstandingAmount']);
    assertSame(0.0, $pos['refundDueAmount']);
});

check('40. Before invoicing, advances follow the original rule (up to the order total), never a delivered-value limit', function () {
    drcSetAdmin();
    $o = drcSeedOrderWithItems('p40', [['productName' => 'Rfsp40', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    Database::run("UPDATE orders SET status = 'APPROVED' WHERE id = :o", ['o' => $o['orderId']]);
    assertTrue(Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $o['orderId']]) == 0, 'not invoiced');
    rfsPay($o['orderId'], '600.00');
    rfsPay($o['orderId'], '400.00'); // full advance, nothing delivered
    assertStatus(fn () => rfsPay($o['orderId'], '0.01'), 409, 'beyond the order total');
    assertSame('PAID', (string) Database::scalar('SELECT payment_status FROM orders WHERE id = :o', ['o' => $o['orderId']]));
});

/** Invoiced ₹1,000 order whose frozen invoice total is then set to $invoiceTotal — the 35 round-off orders' shape. */
function rfsRoundOffOrder(string $suffix, string $invoiceTotal): array
{
    $f = rfsOrderFixture($suffix);
    Database::run('UPDATE invoices SET total_amount = :t WHERE order_id = :o', ['t' => $invoiceTotal, 'o' => $f['orderId']]);

    return $f;
}

check('41. Rounding basis, invoice BELOW order total (999.80 vs 1000.00, like 29 live orders): collectible and status use the invoice', function () {
    $f = rfsRoundOffOrder('p41', '999.80');
    $order = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $f['orderId']]);
    $summary = PaymentService::summaryForOrder($order);
    assertSame(1000.0, $summary['orderTotal'], 'order total unchanged, not rewritten');
    assertSame(999.8, $summary['billingTotal']);
    assertSame(999.8, $summary['balance'], 'button/dialog/server all 999.80');
    assertStatus(fn () => rfsPay($f['orderId'], '1000.00'), 409, 'the 0.20 difference is not collectible');
    rfsPay($f['orderId'], '999.80');
    assertSame('PAID', (string) Database::scalar('SELECT payment_status FROM orders WHERE id = :o', ['o' => $f['orderId']]), 'settled against the invoice');
    assertSame('1000.00', (string) Database::scalar('SELECT total_amount FROM orders WHERE id = :o', ['o' => $f['orderId']]), 'order total never rewritten');
    assertSame('999.80', (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]), 'invoice never rewritten');
    assertSame(0.0, PaymentService::summaryForOrder($order)['balance']);
    assertSame(0.0, PaymentService::summaryForOrder($order)['refundDue'], 'no phantom refund due');
});

check('42. Rounding basis, invoice ABOVE order total (1000.40 vs 1000.00, like 3 live orders): the invoiced amount is collectible in full', function () {
    $f = rfsRoundOffOrder('p42', '1000.40');
    $order = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $f['orderId']]);
    assertSame(1000.4, PaymentService::summaryForOrder($order)['balance']);
    rfsPay($f['orderId'], '1000.00');
    assertSame('PARTIAL', (string) Database::scalar('SELECT payment_status FROM orders WHERE id = :o', ['o' => $f['orderId']]), '0.40 still billed');
    rfsPay($f['orderId'], '0.40');
    assertSame('PAID', (string) Database::scalar('SELECT payment_status FROM orders WHERE id = :o', ['o' => $f['orderId']]));
    assertStatus(fn () => rfsPay($f['orderId'], '0.01'), 409, 'nothing beyond the invoice');
});

check('43. Credit-note card, payment card and refund path agree on the invoice basis for a round-off order', function () {
    $f = rfsRoundOffOrder('p43', '999.80');
    rfsPay($f['orderId'], '999.80');
    drcSeedClosure($f['orderId'], $f['itemId'], '4.000');
    CreditNoteService::issue($f['orderId'], 'Shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    $cn = (string) Database::scalar("SELECT total_amount FROM credit_notes WHERE order_id = :o AND status='ISSUED'", ['o' => $f['orderId']]);
    $expectedDue = (float) bcsub('999.80', bcsub('999.80', $cn, 2), 2);
    $order = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $f['orderId']]);
    assertSame($expectedDue, rfsPosition($f['orderId'])['refundDueAmount'], 'credit-note card');
    assertSame($expectedDue, PaymentService::summaryForOrder($order)['refundDue'], 'payment card');
});

check('44. The database itself refuses a second COUNTED row for the same payout (bypassing the application check); a corrected row frees the reference', function () {
    $f = rfsScenario('r44', '800.00');
    $row = RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('10.00', null, 'CASH', 'CV-44'));
    $raw = Database::selectOne('SELECT * FROM refunds WHERE id = :id', ['id' => $row['id']]);
    $clone = array_diff_key($raw, ['active_reference' => 1]);
    $clone['id'] = Uuid::v4();
    $clone['idempotency_key'] = Uuid::v4();
    try {
        Database::insert('refunds', $clone);
        throw new \RuntimeException('duplicate counted payout was accepted by the database');
    } catch (\PDOException $e) {
        assertSame('23000', (string) $e->getCode(), 'unique violation');
    }
    Database::run('UPDATE refunds SET corrected_at = NOW(3), corrected_by_id = recorded_by_id, correction_reason = :r WHERE id = :id', ['r' => 'test', 'id' => $row['id']]);
    Database::insert('refunds', $clone); // allowed once the original no longer counts
    assertSame(2, (int) Database::scalar("SELECT COUNT(*) FROM refunds WHERE reference = 'CV-44'"));
});

check('45. Orders-list batch (collectibleForOrders) equals the single-order rule the payment limit uses, across the matrix, refunds and both rounding directions', function () {
    $ids = [];
    foreach ([['b0', null], ['b5', '500.00'], ['b8', '800.00'], ['ba', '1000.00']] as [$sfx, $paid]) {
        $ids[] = rfsScenario($sfx, $paid)['orderId'];
    }
    RefundService::recordCompletedRefund($ids[2], rfsRefundInput('50.00'));
    $ids[] = rfsRoundOffOrder('bl', '999.80')['orderId'];
    $ids[] = rfsRoundOffOrder('bh', '1000.40')['orderId'];
    $rows = array_map(fn (string $id) => Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $id]), $ids);
    $batch = \App\Domain\OrderFinancialPosition::collectibleForOrders(D6A_TENANT_A, $rows);
    foreach ($rows as $row) {
        $single = \App\Domain\OrderFinancialPosition::collectibleExact(D6A_TENANT_A, $row);
        assertSame($single, $batch[$row['id']], 'order ' . $row['order_number']);
    }
    assertSame('150.00', $batch[$ids[2]]['refundDue'], '800 paid, 50 refunded: 150 still due');
    assertSame('999.80', $batch[$ids[4]]['outstanding']);
    assertSame('1000.40', $batch[$ids[5]]['outstanding']);
});

check('46. Recovery kill switch: with RECORD_REFUND not enabled (refund route lines removed) the screen is told no refund actions exist, while every figure stays refund-aware; payment limit still counts refunds', function () {
    $f = rfsScenario('r46', '800.00');
    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('50.00'));

    \App\Support\Capabilities::reset(); // = routes.php with the three refund lines removed
    $e = CreditNoteService::eligibilityForOrder($f['orderId']);
    assertSame(false, $e['capabilities']['recordRefund']);
    assertSame(50.0, $e['financialPosition']['completedRefundAmount']);
    assertSame(150.0, $e['financialPosition']['refundDueAmount']);
    assertSame(1, count($e['refunds']), 'history still shown');
    assertStatus(fn () => rfsPay($f['orderId'], '1.00'), 409, 'limit still refund-aware');

    \App\Support\Capabilities::enable(\App\Support\Capabilities::RECORD_REFUND);
    assertSame(true, CreditNoteService::eligibilityForOrder($f['orderId'])['capabilities']['recordRefund']);
    \App\Support\Capabilities::reset();
});

// =====================================================================
// 2026-09-26 payment-status consistency: orders.payment_status is the
// settlement status, refreshed by every money write, and every reader agrees
// =====================================================================

/** Stored column, payment card and the rule itself — all three must agree; returns the agreed value. */
function stStatus(string $orderId): string
{
    $order = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $orderId]);
    $stored = (string) $order['payment_status'];
    $card = PaymentService::summaryForOrder($order)['paymentStatus'];
    $rule = \App\Domain\OrderFinancialPosition::settlementStatus(\App\Domain\OrderFinancialPosition::collectibleExact(D6A_TENANT_A, $order));
    assertSame($rule, $stored, "stored column vs rule for {$order['order_number']}");
    assertSame($rule, $card, "payment card vs rule for {$order['order_number']}");

    return $stored;
}

check('47. ₹1,000 invoice / ₹400 credit note, paid 0/500/600/800/1,000 → UNPAID, PARTIAL, PAID, REFUND_DUE, REFUND_DUE (credit note refreshes the status)', function () {
    $expected = [['s0', null, 'UNPAID'], ['s5', '500.00', 'PARTIAL'], ['s6', '600.00', 'PAID'], ['s8', '800.00', 'REFUND_DUE'], ['sa', '1000.00', 'REFUND_DUE']];
    foreach ($expected as [$sfx, $paid, $status]) {
        $f = rfsScenario($sfx, $paid);
        assertSame($status, stStatus($f['orderId']), "paid " . ($paid ?? '0'));
    }
    // Before the credit note the ₹600 case was PARTIAL (₹400 still owed on the ₹1,000 invoice).
    $f = rfsOrderFixture('s6b');
    rfsPay($f['orderId'], '600.00');
    assertSame('PARTIAL', stStatus($f['orderId']), 'before the credit note');
});

check('48. Partial then completed refund: REFUND_DUE → REFUND_DUE → PAID; receipt unchanged throughout', function () {
    $f = rfsScenario('s48', '800.00');
    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('100.00'));
    assertSame('REFUND_DUE', stStatus($f['orderId']), '₹100 still to pay back');
    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('100.00'));
    assertSame('PAID', stStatus($f['orderId']), 'settled: net invoice 600 = retained 600');
    assertSame('800.00', (string) Database::scalar('SELECT paid_amount FROM orders WHERE id = :o', ['o' => $f['orderId']]), 'money received unchanged');
});

check('49. Refund-record correction moves the status both ways (void → REFUND_DUE, replacement → PAID)', function () {
    $f = rfsScenario('s49', '800.00');
    $r = RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('200.00', null, 'CASH', 'CV-S49'));
    assertSame('PAID', stStatus($f['orderId']));
    $fix = RefundService::correctRefund($r['id'], 'Recorded against the wrong voucher', null);
    assertSame('REFUND_DUE', stStatus($f['orderId']), 'voided record no longer counts');
    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('200.00', null, 'CASH', 'CV-S49'));
    assertSame('PAID', stStatus($f['orderId']));
});

check('50. Payment reversed after a completed refund → UNPAID (₹800 owed, nothing retained); collecting it → PAID', function () {
    $f = rfsScenario('s50', '800.00');
    RefundService::recordCompletedRefund($f['orderId'], rfsRefundInput('200.00'));
    $pid = (string) Database::scalar('SELECT id FROM payments WHERE order_id = :o', ['o' => $f['orderId']]);
    PaymentService::reverse($pid, 'Cheque bounced');
    assertSame('UNPAID', stStatus($f['orderId']));
    rfsPay($f['orderId'], '500.00');
    assertSame('PARTIAL', stStatus($f['orderId']), 'retained 300 of 600');
    rfsPay($f['orderId'], '300.00');
    assertSame('PAID', stStatus($f['orderId']));
});

check('51. Full credit, no payment → CREDITED (not PAID); full credit after full payment → REFUND_DUE, then CREDITED once refunded', function () {
    $f = rfsOrderFixture('s51');
    drcSeedClosure($f['orderId'], $f['itemId'], '10.000');
    CreditNoteService::issue($f['orderId'], 'Entire order refused', [['orderItemId' => $f['itemId'], 'quantity' => '10']], Uuid::v4());
    assertSame('CREDITED', stStatus($f['orderId']));
    assertStatus(fn () => rfsPay($f['orderId'], '0.01'), 409, 'nothing collectible on a fully credited invoice');

    $g = rfsOrderFixture('s51b');
    rfsPay($g['orderId'], '1000.00');
    assertSame('PAID', stStatus($g['orderId']));
    drcSeedClosure($g['orderId'], $g['itemId'], '10.000');
    CreditNoteService::issue($g['orderId'], 'Entire order refused', [['orderItemId' => $g['itemId'], 'quantity' => '10']], Uuid::v4());
    assertSame('REFUND_DUE', stStatus($g['orderId']), 'the pending refund is not hidden behind CREDITED');
    RefundService::recordCompletedRefund($g['orderId'], rfsRefundInput('1000.00'));
    assertSame('CREDITED', stStatus($g['orderId']), 'fully credited and fully refunded');
});

check('52. Pre-invoice advances keep the established rule: UNPAID → PARTIAL → PAID against the order total', function () {
    drcSetAdmin();
    $o = drcSeedOrderWithItems('s52', [['productName' => 'Rfss52', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    Database::run("UPDATE orders SET status = 'APPROVED' WHERE id = :o", ['o' => $o['orderId']]);
    assertSame('UNPAID', stStatus($o['orderId']));
    rfsPay($o['orderId'], '600.00');
    assertSame('PARTIAL', stStatus($o['orderId']));
    rfsPay($o['orderId'], '400.00');
    assertSame('PAID', stStatus($o['orderId']));
});

check('53. Rounding-affected invoices: status follows the invoice basis in both directions', function () {
    $lo = rfsRoundOffOrder('s53a', '999.80');
    rfsPay($lo['orderId'], '999.80');
    assertSame('PAID', stStatus($lo['orderId']), 'invoice 999.80 settled although order total is 1000.00');
    $hi = rfsRoundOffOrder('s53b', '1000.40');
    rfsPay($hi['orderId'], '1000.00');
    assertSame('PARTIAL', stStatus($hi['orderId']), '0.40 still billed');
});

check('54. Agreement sweep: for EVERY order in this tenant the stored status (read by the Orders list, filters and report counts) equals the rule and the payment card', function () {
    $n = 0;
    foreach (Database::select('SELECT id FROM orders WHERE tenant_id = :t AND deleted_at IS NULL', ['t' => D6A_TENANT_A]) as $row) {
        stStatus((string) $row['id']);
        $n++;
    }
    assertTrue($n > 40, "swept $n orders");
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
