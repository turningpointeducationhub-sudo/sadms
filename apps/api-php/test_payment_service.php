<?php declare(strict_types=1);

/**
 * Payment / Collection tracking V1 — PaymentService/PaymentController/
 * OrderService-cancellation-guard test harness. No PHPUnit in this project
 * (confirmed absent — see test_retailer_destroy_bootstrap.php); this is the
 * same real-DB, real-code harness every other *_test.php file here uses.
 *
 * Most scenarios call PaymentService directly — it never touches Response,
 * so it never exit()s and every case (success or thrown HttpException) can
 * run in-process. A few scenarios are specifically about the CONTROLLER
 * layer (role gate, Auth::orderScope-based 404, Validator wiring) and call
 * PaymentController — safe in-process too as long as the case is expected
 * to throw before reaching Response::*() (Validator errors and business-
 * rule rejections all throw before that point). Only the one truly
 * success-path controller test (list role scope) needs a subprocess,
 * exactly like test_order_summary_csv_subprocess.php.
 *
 * Run: php test_payment_service.php
 */

require __DIR__ . '/test_payment_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\OrderService;
use App\Http\Controllers\PaymentController;
use App\Support\Money;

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
        echo "FAIL: $label -- " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context): void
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

/** @return array<string,mixed> */
function pay(string $orderId, array $overrides = []): array
{
    return \App\Domain\PaymentService::create($orderId, array_merge([
        'amount' => '100.00',
        'method' => 'CASH',
        'paidOn' => '2026-09-01',
        'reference' => null,
        'notes' => null,
        'idempotencyKey' => bin2hex(random_bytes(16)),
    ], $overrides));
}

/**
 * Returns the caught exception so a caller can inspect either ->getMessage()
 * (business-rule/conflict/not-found errors carry it there) or ->details
 * (validation errors carry the field-level message there instead — see
 * HttpException::validation()'s default message).
 */
function expectBlocked(callable $fn, ?string $expectedCode = null): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        if ($expectedCode !== null && $e->errorCode !== $expectedCode) {
            throw new \RuntimeException("expected error code $expectedCode, got {$e->errorCode}: {$e->getMessage()}");
        }
        return $e;
    }

    throw new \RuntimeException('expected a blocked HttpException, none was thrown');
}

// =======================================================================
// 1-2: basic create by SUPER_ADMIN and by a Sales Executive on own order
// =======================================================================

check('1. SUPER_ADMIN creates a payment', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000001', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();

    $payment = pay('ord00000-0000-0000-0000-000000000001', ['amount' => '250.00']);
    assertSame(250.0, $payment['amount'], 'payment amount');
    assertSame(ADMIN_ID, $payment['receivedBy']['id'], 'received by');
});

check('2. Sales Executive creates a payment on own order', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000002', [
        'status' => 'APPROVED', 'total_amount' => '1000.00', 'sales_executive_id' => SE_1,
    ]);
    setExecutive(SE_1);

    $payment = pay('ord00000-0000-0000-0000-000000000002', ['amount' => '250.00']);
    assertSame(USER_SE1, $payment['receivedBy']['id'], 'received by is the executive\'s own user id');
});

// =======================================================================
// 3-4: role/scope blocks — via PaymentController (Auth::orderScope, requireRole)
// =======================================================================

check('3. Sales Executive blocked on another executive\'s order (404, not 403 — existence is a leak)', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000003', ['status' => 'APPROVED', 'sales_executive_id' => SE_1]);
    setExecutive(SE_2);

    $_POST = ['amount' => '100', 'method' => 'CASH', 'paidOn' => '2026-09-01', 'idempotencyKey' => 'k3'];
    $exception = expectBlocked(
        fn () => (new PaymentController())->store(new Request(), ['orderId' => 'ord00000-0000-0000-0000-000000000003']),
        'NOT_FOUND'
    );
    assertTrue(str_contains($exception->getMessage(), 'Order'), 'message names the missing resource');
});

check('4. Retailer cannot create a payment', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000004', ['status' => 'APPROVED']);
    setRetailer(RETAILER_1);

    $_POST = ['amount' => '100', 'method' => 'CASH', 'paidOn' => '2026-09-01', 'idempotencyKey' => 'k4'];
    expectBlocked(
        fn () => (new PaymentController())->store(new Request(), ['orderId' => 'ord00000-0000-0000-0000-000000000004']),
        'FORBIDDEN'
    );
});

// =======================================================================
// 5-7: partial / full / multiple payments
// =======================================================================

check('5. Partial payment leaves status PARTIAL', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000005', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();

    pay('ord00000-0000-0000-0000-000000000005', ['amount' => '400.00']);
    $order = orderRow('ord00000-0000-0000-0000-000000000005');
    assertSame('PARTIAL', $order['payment_status'], 'status');
    assertSame('400.00', $order['paid_amount'], 'paid_amount');
});

check('6. Full payment sets status PAID', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000006', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();

    pay('ord00000-0000-0000-0000-000000000006', ['amount' => '1000.00']);
    $order = orderRow('ord00000-0000-0000-0000-000000000006');
    assertSame('PAID', $order['payment_status'], 'status');
});

check('7. Multiple payments sum correctly', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000007', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();

    pay('ord00000-0000-0000-0000-000000000007', ['amount' => '300.00']);
    pay('ord00000-0000-0000-0000-000000000007', ['amount' => '300.00']);
    $order = orderRow('ord00000-0000-0000-0000-000000000007');
    assertSame('600.00', $order['paid_amount'], 'paid_amount after two payments');
    assertSame('PARTIAL', $order['payment_status'], 'status');
});

// =======================================================================
// 8-11: overpayment / zero / negative / CREDIT rejected
// =======================================================================

check('8. Overpayment blocked', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000008', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();

    pay('ord00000-0000-0000-0000-000000000008', ['amount' => '900.00']);
    $exception = expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000008', ['amount' => '200.00']), 'CONFLICT');
    assertTrue(str_contains($exception->getMessage(), 'exceed'), 'message explains the rejection');
    assertSame('900.00', orderRow('ord00000-0000-0000-0000-000000000008')['paid_amount'], 'rejected payment must not change paid_amount');
});

check('9. Zero amount blocked', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000009', ['status' => 'APPROVED']);
    setAdmin();

    expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000009', ['amount' => '0.00']), 'BUSINESS_RULE_VIOLATION');
});

check('9b. Zero amount blocked at the Validator layer too (min:0.01)', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000109', ['status' => 'APPROVED']);
    setAdmin();

    $_POST = ['amount' => '0', 'method' => 'CASH', 'paidOn' => '2026-09-01', 'idempotencyKey' => 'k9b'];
    expectBlocked(
        fn () => (new PaymentController())->store(new Request(), ['orderId' => 'ord00000-0000-0000-0000-000000000109']),
        'VALIDATION_ERROR'
    );
});

check('10. Negative amount blocked (Validator min:0.01)', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000010', ['status' => 'APPROVED']);
    setAdmin();

    $_POST = ['amount' => '-50', 'method' => 'CASH', 'paidOn' => '2026-09-01', 'idempotencyKey' => 'k10'];
    expectBlocked(
        fn () => (new PaymentController())->store(new Request(), ['orderId' => 'ord00000-0000-0000-0000-000000000010']),
        'VALIDATION_ERROR'
    );
});

check('11. CREDIT rejected at the Validator layer', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000011', ['status' => 'APPROVED']);
    setAdmin();

    $_POST = ['amount' => '100', 'method' => 'CREDIT', 'paidOn' => '2026-09-01', 'idempotencyKey' => 'k11'];
    $exception = expectBlocked(
        fn () => (new PaymentController())->store(new Request(), ['orderId' => 'ord00000-0000-0000-0000-000000000011']),
        'VALIDATION_ERROR'
    );
    assertTrue(str_contains($exception->details['method'][0] ?? '', 'Method'), 'field-level message names the offending field');
});

check('11b. CREDIT rejected by PaymentService even if it somehow bypassed the Validator', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000111', ['status' => 'APPROVED']);
    setAdmin();

    expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000111', ['method' => 'CREDIT']), 'BUSINESS_RULE_VIOLATION');
});

// =======================================================================
// 12-13: CASH / UPI accepted
// =======================================================================

check('12. CASH accepted with no reference', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000012', ['status' => 'APPROVED']);
    setAdmin();

    $payment = pay('ord00000-0000-0000-0000-000000000012', ['method' => 'CASH', 'reference' => null]);
    assertSame('CASH', $payment['method'], 'method');
});

check('13. UPI accepted with no reference', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000013', ['status' => 'APPROVED']);
    setAdmin();

    $payment = pay('ord00000-0000-0000-0000-000000000013', ['method' => 'UPI', 'reference' => null]);
    assertSame('UPI', $payment['method'], 'method');
});

// =======================================================================
// 14-15: BANK_TRANSFER / CHEQUE require a reference
// =======================================================================

check('14. BANK_TRANSFER requires a reference', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000014', ['status' => 'APPROVED']);
    setAdmin();

    expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000014', ['method' => 'BANK_TRANSFER', 'reference' => null]), 'BUSINESS_RULE_VIOLATION');
    $payment = pay('ord00000-0000-0000-0000-000000000014', ['method' => 'BANK_TRANSFER', 'reference' => 'UTR123']);
    assertSame('UTR123', $payment['reference'], 'reference stored');
});

check('15. CHEQUE requires a reference', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000015', ['status' => 'APPROVED']);
    setAdmin();

    expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000015', ['method' => 'CHEQUE', 'reference' => null]), 'BUSINESS_RULE_VIOLATION');
    $payment = pay('ord00000-0000-0000-0000-000000000015', ['method' => 'CHEQUE', 'reference' => 'CHQ-9981']);
    assertSame('CHQ-9981', $payment['reference'], 'reference stored');
});

// =======================================================================
// 16-17: received_by / retailer_id are server-derived, never client input
// =======================================================================

check('16. received_by is always the authenticated user, never client input', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000016', ['status' => 'APPROVED', 'sales_executive_id' => SE_1]);
    setExecutive(SE_1);

    // PaymentService::create()'s $data array has no receivedById key at all —
    // structurally impossible to inject one; this proves the output anyway.
    $payment = pay('ord00000-0000-0000-0000-000000000016');
    assertSame(USER_SE1, $payment['receivedBy']['id'], 'received by is the caller, not anything client-supplied');
});

check('17. retailer_id is always derived from the locked order, never client input', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000017', ['status' => 'APPROVED', 'retailer_id' => RETAILER_2]);
    setAdmin();

    pay('ord00000-0000-0000-0000-000000000017');
    $row = Database::selectOne('SELECT retailer_id FROM payments WHERE order_id = :o', ['o' => 'ord00000-0000-0000-0000-000000000017']);
    assertSame(RETAILER_2, $row['retailer_id'], 'retailer_id matches the order\'s retailer, not a default');
});

// =======================================================================
// 18-20: order-status eligibility
// =======================================================================

check('18. Payment allowed on every FULFILLED status', function () {
    foreach (['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $i => $status) {
        seedBase();
        $id = sprintf('ord00000-0000-0000-0000-0000000018%02d', $i);
        seedOrder($id, ['status' => $status, 'total_amount' => '1000.00']);
        setAdmin();
        pay($id, ['amount' => '100.00']);
        assertSame('PARTIAL', orderRow($id)['payment_status'], "payment accepted while order is $status");
    }
});

check('19. PENDING blocked', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000019', ['status' => 'PENDING']);
    setAdmin();

    expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000019'), 'BUSINESS_RULE_VIOLATION');
});

check('20. CANCELLED blocked', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000020', ['status' => 'CANCELLED']);
    setAdmin();

    expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000020'), 'BUSINESS_RULE_VIOLATION');
});

// =======================================================================
// 21-22: idempotency
// =======================================================================

check('21. Duplicate idempotency-key retry does not insert twice', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000021', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();

    $key = 'retry-key-21';
    $first = pay('ord00000-0000-0000-0000-000000000021', ['amount' => '400.00', 'idempotencyKey' => $key]);
    $second = pay('ord00000-0000-0000-0000-000000000021', ['amount' => '400.00', 'idempotencyKey' => $key]);

    assertSame($first['id'], $second['id'], 'retry returns the original payment');
    $count = (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => 'ord00000-0000-0000-0000-000000000021']);
    assertSame(1, $count, 'exactly one row was inserted');
    assertSame('400.00', orderRow('ord00000-0000-0000-0000-000000000021')['paid_amount'], 'paid_amount reflects one payment, not two');
});

check('22. Same amount/date with a different idempotency key is a second, real payment', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000022', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();

    pay('ord00000-0000-0000-0000-000000000022', ['amount' => '400.00', 'paidOn' => '2026-09-01', 'idempotencyKey' => 'key-a']);
    pay('ord00000-0000-0000-0000-000000000022', ['amount' => '400.00', 'paidOn' => '2026-09-01', 'idempotencyKey' => 'key-b']);

    $count = (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => 'ord00000-0000-0000-0000-000000000022']);
    assertSame(2, $count, 'two independent payments recorded');
    assertSame('800.00', orderRow('ord00000-0000-0000-0000-000000000022')['paid_amount'], 'both counted');
});

// =======================================================================
// 23: concurrent overpayment — sequential proxy (see note)
// =======================================================================

check('23. Overpayment prevented across sequential calls that would race for the same balance', function () {
    // A true concurrent test needs two real processes hitting the same row
    // lock at once; this hand-rolled harness (no PHPUnit, no thread/process
    // orchestration — see the bootstrap docblock) cannot drive that
    // directly. What IS verified here: the balance check re-reads
    // SUM(payments) fresh from the DB on every call rather than trusting
    // any in-memory total, which is the actual property that makes the row
    // lock effective under real concurrency — two real concurrent
    // transactions would serialize on Database::lockRow()'s FOR UPDATE and
    // the second would see this same fresh, now-updated sum.
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000023', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();

    pay('ord00000-0000-0000-0000-000000000023', ['amount' => '700.00']);
    expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000023', ['amount' => '700.00']), 'CONFLICT');
    assertSame('700.00', orderRow('ord00000-0000-0000-0000-000000000023')['paid_amount'], 'second, over-limit call left paid_amount untouched');
});

// =======================================================================
// 24-26: status thresholds
// =======================================================================

check('24. Status UNPAID with no payments', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000024', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    assertSame('UNPAID', orderRow('ord00000-0000-0000-0000-000000000024')['payment_status'], 'default status');
});

check('25. Status PARTIAL between 0 and total', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000025', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    pay('ord00000-0000-0000-0000-000000000025', ['amount' => '1.00']);
    assertSame('PARTIAL', orderRow('ord00000-0000-0000-0000-000000000025')['payment_status'], 'status');
});

check('26. Status PAID at exactly total_amount', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000026', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    pay('ord00000-0000-0000-0000-000000000026', ['amount' => '1000.00']);
    assertSame('PAID', orderRow('ord00000-0000-0000-0000-000000000026')['payment_status'], 'status');
});

// =======================================================================
// 27, 38: exact 2-decimal money, no rounding creep
// =======================================================================

check('27. Balance is exact to 2 decimals for a non-round total', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000027', ['status' => 'APPROVED', 'total_amount' => '2490.40']);
    setAdmin();
    pay('ord00000-0000-0000-0000-000000000027', ['amount' => '1000.00']);

    $summary = \App\Domain\PaymentService::summaryForOrder(orderRow('ord00000-0000-0000-0000-000000000027'));
    assertSame(1490.4, $summary['balance'], 'balance');
    assertSame('PARTIAL', $summary['paymentStatus'], 'status');
});

check('38. Exact-decimal order total is respected end to end (no whole-rupee rounding)', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000038', ['status' => 'APPROVED', 'total_amount' => '2490.40']);
    setAdmin();
    pay('ord00000-0000-0000-0000-000000000038', ['amount' => '2490.40']);

    $order = orderRow('ord00000-0000-0000-0000-000000000038');
    assertSame('PAID', $order['payment_status'], 'status');
    assertSame('2490.40', $order['paid_amount'], 'paid_amount matches the exact decimal total, not 2490.00 or 2491.00');
});

// =======================================================================
// 28-30: reversal
// =======================================================================

check('28. Reversal sets reversed_at/reversed_by/reason and re-syncs the order cache', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000028', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    $payment = pay('ord00000-0000-0000-0000-000000000028', ['amount' => '1000.00']);
    assertSame('PAID', orderRow('ord00000-0000-0000-0000-000000000028')['payment_status'], 'sanity: paid before reversal');

    $reversed = \App\Domain\PaymentService::reverse($payment['id'], 'Cheque bounced');
    assertTrue($reversed['reversedAt'] !== null, 'reversedAt set');
    assertSame(ADMIN_ID, $reversed['reversedById'], 'reversed_by recorded');
    $row = Database::selectOne('SELECT * FROM payments WHERE id = :id', ['id' => $payment['id']]);
    assertSame(ADMIN_ID, $row['reversed_by_id'], 'reversed_by_id column');
    assertSame('Cheque bounced', $row['reversal_reason'], 'reversal_reason column');
    // Original fields untouched.
    assertSame('1000.00', $row['amount'], 'amount unchanged');
    assertSame('CASH', $row['method'], 'method unchanged');
});

check('29. Double reversal blocked', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000029', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    $payment = pay('ord00000-0000-0000-0000-000000000029', ['amount' => '500.00']);
    \App\Domain\PaymentService::reverse($payment['id'], 'entered twice by mistake');

    expectBlocked(fn () => \App\Domain\PaymentService::reverse($payment['id'], 'again'), 'CONFLICT');
});

check('30. Status recalculated back to UNPAID after the only payment is reversed', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000030', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    $payment = pay('ord00000-0000-0000-0000-000000000030', ['amount' => '1000.00']);
    assertSame('PAID', orderRow('ord00000-0000-0000-0000-000000000030')['payment_status'], 'sanity');

    \App\Domain\PaymentService::reverse($payment['id'], 'refunded');
    $order = orderRow('ord00000-0000-0000-0000-000000000030');
    assertSame('UNPAID', $order['payment_status'], 'status back to UNPAID');
    assertSame('0.00', $order['paid_amount'], 'paid_amount back to 0.00');
});

// =======================================================================
// 31-32: cancellation guard
// =======================================================================

check('31. Cancellation blocked while a valid payment exists', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000031', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    pay('ord00000-0000-0000-0000-000000000031', ['amount' => '200.00']);

    $exception = expectBlocked(
        fn () => OrderService::transition('ord00000-0000-0000-0000-000000000031', 'CANCELLED', 'changed mind'),
        'CONFLICT'
    );
    assertTrue(str_contains($exception->getMessage(), 'Reverse existing payment'), 'message tells the admin what to do');
    assertSame('APPROVED', orderRow('ord00000-0000-0000-0000-000000000031')['status'], 'order status unchanged');
});

check('32. Cancellation allowed once all payments are reversed', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000032', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    $payment = pay('ord00000-0000-0000-0000-000000000032', ['amount' => '200.00']);

    expectBlocked(fn () => OrderService::transition('ord00000-0000-0000-0000-000000000032', 'CANCELLED', 'x'));

    \App\Domain\PaymentService::reverse($payment['id'], 'refunded before cancelling');
    OrderService::transition('ord00000-0000-0000-0000-000000000032', 'CANCELLED', 'shop closed');

    assertSame('CANCELLED', orderRow('ord00000-0000-0000-0000-000000000032')['status'], 'cancellation now succeeds');
});

// =======================================================================
// 33: tenant isolation
// =======================================================================

check('33. Tenant isolation — an order in another tenant is invisible, not just unpayable', function () {
    seedBase();
    Database::insert('retailers', ['id' => 'rTENANTB-0000-0000-0000-000000000000', 'tenant_id' => TENANT_B, 'shop_name' => 'Other tenant shop', 'code' => 'OTB1']);
    seedOrder('ord00000-0000-0000-0000-000000000033', [
        'tenant_id' => TENANT_B, 'retailer_id' => 'rTENANTB-0000-0000-0000-000000000000',
        'sales_executive_id' => null, 'status' => 'APPROVED',
    ]);
    setAdmin(); // an admin of TENANT_A

    expectBlocked(fn () => pay('ord00000-0000-0000-0000-000000000033'), 'NOT_FOUND');
});

// =======================================================================
// 34: payment list role scope — success path, needs a subprocess
// =======================================================================

check('34. Payment list role scope: admin sees all, executive sees only their own', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000341', ['status' => 'APPROVED', 'sales_executive_id' => SE_1, 'total_amount' => '1000.00']);
    seedOrder('ord00000-0000-0000-0000-000000000342', ['status' => 'APPROVED', 'sales_executive_id' => SE_2, 'total_amount' => '1000.00']);

    setExecutive(SE_1);
    pay('ord00000-0000-0000-0000-000000000341', ['amount' => '100.00']);
    setExecutive(SE_2);
    pay('ord00000-0000-0000-0000-000000000342', ['amount' => '200.00']);

    $php = PHP_BINARY !== '' ? PHP_BINARY : 'php';
    $script = escapeshellarg(__DIR__ . '/test_payment_index_subprocess.php');

    $adminOut = shell_exec("$php -d display_errors=stderr $script admin 2>/dev/null");
    $adminJson = json_decode((string) $adminOut, true);
    assertTrue(is_array($adminJson) && $adminJson['success'] === true, 'admin subprocess returned success: ' . $adminOut);
    assertSame(2, count($adminJson['data']), 'admin sees both payments');

    $execOut = shell_exec("$php -d display_errors=stderr $script exec_se1 2>/dev/null");
    $execJson = json_decode((string) $execOut, true);
    assertTrue(is_array($execJson) && $execJson['success'] === true, 'executive subprocess returned success: ' . $execOut);
    assertSame(1, count($execJson['data']), 'executive sees only their own payment');
    assertSame(100.0, (float) $execJson['data'][0]['amount'], 'the one payment is theirs');
});

// =======================================================================
// 35: reversed payments excluded from received total
// =======================================================================

check('35. Reversed payments are excluded from summaryForOrder()\'s received figure', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000035', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    $a = pay('ord00000-0000-0000-0000-000000000035', ['amount' => '300.00']);
    pay('ord00000-0000-0000-0000-000000000035', ['amount' => '200.00']);

    \App\Domain\PaymentService::reverse($a['id'], 'wrong amount entered');

    $summary = \App\Domain\PaymentService::summaryForOrder(orderRow('ord00000-0000-0000-0000-000000000035'));
    assertSame(200.0, $summary['received'], 'only the non-reversed payment counts');
});

// =======================================================================
// 36-37: audit logging
// =======================================================================

check('36. Audit::record is called on payment creation', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000036', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    $payment = pay('ord00000-0000-0000-0000-000000000036', ['amount' => '100.00']);

    $row = Database::selectOne(
        'SELECT * FROM audit_logs WHERE entity_type = "payment" AND entity_id = :id AND action = "created"',
        ['id' => $payment['id']]
    );
    assertTrue($row !== null, 'an audit row was written for the create');
    assertSame(ADMIN_ID, $row['user_id'], 'audit attributes the actor correctly');
});

check('37. Audit::record is called on payment reversal', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000037', ['status' => 'APPROVED', 'total_amount' => '1000.00']);
    setAdmin();
    $payment = pay('ord00000-0000-0000-0000-000000000037', ['amount' => '100.00']);
    \App\Domain\PaymentService::reverse($payment['id'], 'test reversal');

    $row = Database::selectOne(
        'SELECT * FROM audit_logs WHERE entity_type = "payment" AND entity_id = :id AND action = "reversed"',
        ['id' => $payment['id']]
    );
    assertTrue($row !== null, 'an audit row was written for the reversal');
});

// =======================================================================

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
