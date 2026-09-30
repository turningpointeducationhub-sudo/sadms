<?php declare(strict_types=1);

/**
 * Payment / Collection Summary report — test harness. No PHPUnit in this
 * project (see test_retailer_destroy_bootstrap.php); same real-DB, real-code
 * approach every other *_test.php file here uses. PaymentReportController
 * ends in Response::json()/exit(), so every scenario runs via
 * runSummary()'s subprocess (test_payment_report_subprocess.php) rather
 * than in-process.
 *
 * Run: php test_payment_report.php
 */

require __DIR__ . '/test_payment_report_bootstrap.php';

use App\Core\Database;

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

function rowIds(array $result): array
{
    return array_map(static fn (array $r) => $r['orderNumber'], $result['rows']);
}

// =======================================================================
// 1-4: default FULFILLED scope excludes PENDING/CANCELLED/REJECTED
// =======================================================================

check('1-4. Default scope includes only FULFILLED statuses, excludes PENDING/CANCELLED/REJECTED', function () {
    seedBase();
    $statuses = ['PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED'];
    foreach ($statuses as $i => $status) {
        seedOrder(sprintf('ord00000-0000-0000-0000-0000000001%02d', $i), [
            'status' => $status, 'order_number' => "SO/STATUS/$status",
        ]);
    }
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'perPage' => 50]);
    $numbers = array_column($result['rows'], 'orderNumber');

    foreach (['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $expected) {
        assertTrue(in_array("SO/STATUS/$expected", $numbers, true), "$expected must appear by default");
    }
    foreach (['PENDING', 'CANCELLED', 'REJECTED'] as $excluded) {
        assertTrue(!in_array("SO/STATUS/$excluded", $numbers, true), "$excluded must NOT appear by default");
    }
    assertSame(5, count($result['rows']), 'exactly the 5 FULFILLED statuses appear');
});

// =======================================================================
// 5-7: role scoping and tenant isolation
// =======================================================================

check('5. SUPER_ADMIN sees tenant-wide data (both executives\' orders)', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000201', ['order_number' => 'SO/SE1/001', 'sales_executive_id' => SE_1]);
    seedOrder('ord00000-0000-0000-0000-000000000202', ['order_number' => 'SO/SE2/001', 'sales_executive_id' => SE_2]);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(2, count($result['rows']), 'admin sees both');
});

check('6. SALES_EXECUTIVE sees only their own orders', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000301', ['order_number' => 'SO/SE1/001', 'sales_executive_id' => SE_1]);
    seedOrder('ord00000-0000-0000-0000-000000000302', ['order_number' => 'SO/SE2/001', 'sales_executive_id' => SE_2]);

    $result = runSummary('exec1', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(1, count($result['rows']), 'executive 1 sees only their own order');
    assertSame('SO/SE1/001', $result['rows'][0]['orderNumber'], 'the visible order is theirs');
});

check('7. Tenant isolation — an order in another tenant never appears', function () {
    seedBase();
    Database::insert('retailers', ['id' => 'rTENANTB-0000-0000-0000-000000000000', 'tenant_id' => TENANT_B, 'shop_name' => 'Other tenant shop', 'code' => 'OTB1']);
    seedOrder('ord00000-0000-0000-0000-000000000401', [
        'tenant_id' => TENANT_B, 'retailer_id' => 'rTENANTB-0000-0000-0000-000000000000',
        'sales_executive_id' => null, 'order_number' => 'SO/TENANTB/001',
    ]);
    seedOrder('ord00000-0000-0000-0000-000000000402', ['order_number' => 'SO/TENANTA/001']);
    setAdmin(); // tenant A admin

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(1, count($result['rows']), 'only the tenant-A order is visible');
    assertSame('SO/TENANTA/001', $result['rows'][0]['orderNumber'], 'not the tenant-B order');
});

// =======================================================================
// 8-10: paymentStatus filter
// =======================================================================

check('8. paymentStatus=UNPAID filters correctly', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000501', ['order_number' => 'SO/UNPAID', 'payment_status' => 'UNPAID']);
    seedOrder('ord00000-0000-0000-0000-000000000502', ['order_number' => 'SO/PARTIAL', 'payment_status' => 'PARTIAL', 'paid_amount' => '400.00']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'paymentStatus' => 'UNPAID']);
    assertSame(1, count($result['rows']), 'only the unpaid order');
    assertSame('SO/UNPAID', $result['rows'][0]['orderNumber'], 'it is the right one');
});

check('9. paymentStatus=PARTIAL filters correctly', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000601', ['order_number' => 'SO/UNPAID', 'payment_status' => 'UNPAID']);
    seedOrder('ord00000-0000-0000-0000-000000000602', ['order_number' => 'SO/PARTIAL', 'payment_status' => 'PARTIAL', 'paid_amount' => '400.00']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'paymentStatus' => 'PARTIAL']);
    assertSame(1, count($result['rows']), 'only the partial order');
    assertSame('SO/PARTIAL', $result['rows'][0]['orderNumber'], 'it is the right one');
});

check('10. paymentStatus=PAID filters correctly', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000701', ['order_number' => 'SO/UNPAID', 'payment_status' => 'UNPAID']);
    seedOrder('ord00000-0000-0000-0000-000000000702', ['order_number' => 'SO/PAID', 'payment_status' => 'PAID', 'paid_amount' => '1000.00']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'paymentStatus' => 'PAID']);
    assertSame(1, count($result['rows']), 'only the paid order');
    assertSame('SO/PAID', $result['rows'][0]['orderNumber'], 'it is the right one');
});

// =======================================================================
// 11-15: entity filters and search
// =======================================================================

check('11. retailer filter', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000801', ['order_number' => 'SO/R1', 'retailer_id' => RETAILER_1]);
    seedOrder('ord00000-0000-0000-0000-000000000802', ['order_number' => 'SO/R2', 'retailer_id' => RETAILER_2]);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'retailerId' => RETAILER_2]);
    assertSame(1, count($result['rows']), 'only retailer 2\'s order');
    assertSame('SO/R2', $result['rows'][0]['orderNumber'], 'it is the right one');
});

check('12. salesperson filter', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000000000901', ['order_number' => 'SO/SE1', 'sales_executive_id' => SE_1]);
    seedOrder('ord00000-0000-0000-0000-000000000902', ['order_number' => 'SO/SE2', 'sales_executive_id' => SE_2]);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'salesExecutiveId' => SE_2]);
    assertSame(1, count($result['rows']), 'only SE2\'s order');
    assertSame('SO/SE2', $result['rows'][0]['orderNumber'], 'it is the right one');
});

check('13. date range filter', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000001000001', ['order_number' => 'SO/AUG', 'order_date' => '2026-08-15 10:00:00']);
    seedOrder('ord00000-0000-0000-0000-000001000002', ['order_number' => 'SO/SEP', 'order_date' => '2026-09-15 10:00:00']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(1, count($result['rows']), 'only the September order');
    assertSame('SO/SEP', $result['rows'][0]['orderNumber'], 'it is the right one');
});

check('14. search by order number', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000001100001', ['order_number' => 'SO/FINDME/001']);
    seedOrder('ord00000-0000-0000-0000-000001100002', ['order_number' => 'SO/OTHER/001']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'search' => 'FINDME']);
    assertSame(1, count($result['rows']), 'only the matching order number');
    assertSame('SO/FINDME/001', $result['rows'][0]['orderNumber'], 'it is the right one');
});

check('15. search by retailer name', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000001200001', ['order_number' => 'SO/A', 'retailer_id' => RETAILER_1]); // Shop One
    seedOrder('ord00000-0000-0000-0000-000001200002', ['order_number' => 'SO/B', 'retailer_id' => RETAILER_2]); // Shop Two
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'search' => 'Shop Two']);
    assertSame(1, count($result['rows']), 'only the matching retailer\'s order');
    assertSame('SO/B', $result['rows'][0]['orderNumber'], 'it is the right one');
});

// =======================================================================
// 16-17: pagination and full-dataset summary totals
// =======================================================================

check('16. pagination — page 2 returns different rows than page 1', function () {
    seedBase();
    for ($i = 0; $i < 5; $i++) {
        seedOrder(sprintf('ord00000-0000-0000-0000-0000013000%02d', $i), [
            'order_number' => sprintf('SO/PAGE/%03d', $i),
            'order_date' => sprintf('2026-09-%02d 10:00:00', 10 + $i),
        ]);
    }
    setAdmin();

    $page1 = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'perPage' => 2, 'page' => 1, 'sort' => 'orderNumber', 'order' => 'asc']);
    $page2 = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'perPage' => 2, 'page' => 2, 'sort' => 'orderNumber', 'order' => 'asc']);

    assertSame(2, count($page1['rows']), 'page 1 has 2 rows');
    assertSame(2, count($page2['rows']), 'page 2 has 2 rows');
    assertTrue($page1['rows'][0]['orderNumber'] !== $page2['rows'][0]['orderNumber'], 'pages do not overlap');
    assertSame(5, $page1['pagination']['total'], 'total reflects all 5, not just the page');
    assertSame(3, $page1['pagination']['totalPages'], 'ceil(5/2) = 3');
});

check('17. summary totals reflect the full filtered dataset, not just the current page', function () {
    seedBase();
    for ($i = 0; $i < 5; $i++) {
        seedOrder(sprintf('ord00000-0000-0000-0000-0000014000%02d', $i), [
            'order_number' => sprintf('SO/SUM/%03d', $i),
            'total_amount' => '100.00',
        ]);
    }
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'perPage' => 2]);
    assertSame(2, count($result['rows']), 'only 2 rows on this page');
    assertSame(500.0, (float) $result['summary']['totalSales'], 'summary sums all 5 orders (500), not just the 2 on this page');
});

// =======================================================================
// 18: balance formula
// =======================================================================

check('18. balance = totalAmount - paidAmount, per row', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000001500001', [
        'order_number' => 'SO/BAL', 'total_amount' => '2490.40', 'paid_amount' => '1000.00', 'payment_status' => 'PARTIAL',
    ]);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(1490.4, $result['rows'][0]['balance'], 'exact balance');
});

// =======================================================================
// 19: lastPaymentDate ignores reversed payments
// =======================================================================

check('19. lastPaymentDate reflects only the newest ACTIVE payment, ignoring a later reversed one', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000001600001', ['order_number' => 'SO/LASTPAY', 'paid_amount' => '100.00', 'payment_status' => 'PARTIAL']);
    seedPayment('ord00000-0000-0000-0000-000001600001', '100.00', '2026-09-05 10:00:00');
    // A later payment that was reversed — must not be picked as "last".
    seedPayment('ord00000-0000-0000-0000-000001600001', '50.00', '2026-09-10 10:00:00', '2026-09-10 11:00:00');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertTrue(str_starts_with((string) $result['rows'][0]['lastPaymentDate'], '2026-09-05'), 'last payment date is the active one, not the later reversed one');
});

// =======================================================================
// 20: no duplicate order rows despite multiple payments
// =======================================================================

check('20. an order with multiple payments still produces exactly one row', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000001700001', ['order_number' => 'SO/MULTI', 'paid_amount' => '300.00', 'payment_status' => 'PARTIAL']);
    seedPayment('ord00000-0000-0000-0000-000001700001', '100.00', '2026-09-05 10:00:00');
    seedPayment('ord00000-0000-0000-0000-000001700001', '100.00', '2026-09-06 10:00:00');
    seedPayment('ord00000-0000-0000-0000-000001700001', '100.00', '2026-09-07 10:00:00');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(1, count($result['rows']), 'exactly one row despite three payments');
});

// =======================================================================
// 21: exact decimal totals
// =======================================================================

check('21. exact decimal totals — no floating-point drift across many fractional orders', function () {
    seedBase();
    $amounts = ['10.01', '20.02', '30.03', '5.55', '99.99'];
    foreach ($amounts as $i => $amount) {
        seedOrder(sprintf('ord00000-0000-0000-0000-0000018000%02d', $i), [
            'order_number' => "SO/DEC/$i", 'total_amount' => $amount,
        ]);
    }
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(165.6, round($result['summary']['totalSales'], 2), 'exact sum: 10.01+20.02+30.03+5.55+99.99 = 165.60');
});

// =======================================================================
// 22: zero-result response
// =======================================================================

check('22. a filter matching nothing returns an all-zero summary and an empty row list, not an error', function () {
    seedBase();
    seedOrder('ord00000-0000-0000-0000-000001900001', ['order_number' => 'SO/EXISTS']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'retailerId' => 'r0000000-0000-0000-0000-000000000000']);
    assertSame(0, count($result['rows']), 'no rows');
    assertSame(0.0, (float) $result['summary']['totalSales'], 'zero, not null or an error');
    assertSame(0, $result['summary']['paidCount'], 'zero counts');
    assertSame(0, $result['pagination']['total'], 'zero total');
});

// =======================================================================
// Vehicle Planning Phase 7G2 — Collection Summary credit-note awareness.
// =======================================================================

check('70. COLLECTION TRACE A — invoice 1000, paid 1000, issued credit 200: totalSales 1000, totalReceived 1000, totalOutstanding 0 (not -200)', function () {
    seedBase();
    $orderId = 'ord00000-0000-0000-0000-000002000001';
    seedOrder($orderId, ['order_number' => 'SO/CTA', 'total_amount' => '1000.00', 'paid_amount' => '1000.00', 'payment_status' => 'PAID']);
    seedPayment($orderId, '1000.00', '2026-09-05 10:00:00');
    $invoiceId = \App\Support\Uuid::v4();
    seedInvoiceForOrder($invoiceId, $orderId, '1000.00');
    seedCreditNote($orderId, $invoiceId, '200.00');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(1000.0, (float) $result['summary']['totalSales'], 'gross, unchanged');
    assertSame(1000.0, (float) $result['summary']['totalReceived'], 'actual cash collected, unchanged by the credit note');
    assertSame(0.0, (float) $result['summary']['totalOutstanding'], 'zero-floored, never -200');
    assertSame(0.0, (float) $result['rows'][0]['balance'], 'per-row balance also zero-floored');
    assertSame(200.0, (float) $result['rows'][0]['issuedCreditAmount'], 'issued credit surfaced on the row');
});

check('71. COLLECTION TRACE B — Order A (1000/1000/credit200) + Order B (500/0/0): total_outstanding 500, never the naive raw-SUM 300', function () {
    seedBase();
    $orderA = 'ord00000-0000-0000-0000-000002100001';
    $orderB = 'ord00000-0000-0000-0000-000002100002';
    seedOrder($orderA, ['order_number' => 'SO/CTB-A', 'total_amount' => '1000.00', 'paid_amount' => '1000.00', 'payment_status' => 'PAID']);
    seedPayment($orderA, '1000.00', '2026-09-05 10:00:00');
    $invoiceA = \App\Support\Uuid::v4();
    seedInvoiceForOrder($invoiceA, $orderA, '1000.00');
    seedCreditNote($orderA, $invoiceA, '200.00');

    seedOrder($orderB, ['order_number' => 'SO/CTB-B', 'total_amount' => '500.00', 'paid_amount' => '0.00', 'payment_status' => 'UNPAID']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(500.0, (float) $result['summary']['totalOutstanding'], 'per-order floor applied before summing -- never the naive raw-SUM 300');
});

check('72. COLLECTION TRACE C — invoice 1000, paid 600, credit 200: outstanding 200', function () {
    seedBase();
    $orderId = 'ord00000-0000-0000-0000-000002200001';
    seedOrder($orderId, ['order_number' => 'SO/CTC', 'total_amount' => '1000.00', 'paid_amount' => '600.00', 'payment_status' => 'PARTIAL']);
    seedPayment($orderId, '600.00', '2026-09-05 10:00:00');
    $invoiceId = \App\Support\Uuid::v4();
    seedInvoiceForOrder($invoiceId, $orderId, '1000.00');
    seedCreditNote($orderId, $invoiceId, '200.00');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(200.0, (float) $result['summary']['totalOutstanding'], 'exact');
    assertSame(600.0, (float) $result['summary']['totalReceived'], 'unchanged by the credit note');
});

check('73. COLLECTION TRACE D — invoice 1000, paid 0, credit 200: outstanding 800', function () {
    seedBase();
    $orderId = 'ord00000-0000-0000-0000-000002300001';
    seedOrder($orderId, ['order_number' => 'SO/CTD', 'total_amount' => '1000.00', 'paid_amount' => '0.00', 'payment_status' => 'UNPAID']);
    $invoiceId = \App\Support\Uuid::v4();
    seedInvoiceForOrder($invoiceId, $orderId, '1000.00');
    seedCreditNote($orderId, $invoiceId, '200.00');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(800.0, (float) $result['summary']['totalOutstanding'], 'exact');
});

check('74. DRAFT/CANCELLED credit notes have zero report effect — only ISSUED counts', function () {
    seedBase();
    $orderId = 'ord00000-0000-0000-0000-000002400001';
    seedOrder($orderId, ['order_number' => 'SO/DC', 'total_amount' => '1000.00', 'paid_amount' => '0.00', 'payment_status' => 'UNPAID']);
    $invoiceId = \App\Support\Uuid::v4();
    seedInvoiceForOrder($invoiceId, $orderId, '1000.00');
    seedCreditNote($orderId, $invoiceId, '300.00', 'DRAFT');
    seedCreditNote($orderId, $invoiceId, '400.00', 'CANCELLED');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(1000.0, (float) $result['summary']['totalOutstanding'], 'neither DRAFT nor CANCELLED reduces outstanding');
    assertSame(0.0, (float) $result['rows'][0]['issuedCreditAmount'], 'neither draft nor cancelled surfaced as issued');
});

check('69. ROW MULTIPLICATION — one order, multiple ISSUED credit notes, multiple payments: summary counts the order exactly once', function () {
    seedBase();
    $orderId = 'ord00000-0000-0000-0000-000002500001';
    seedOrder($orderId, ['order_number' => 'SO/RM', 'total_amount' => '1000.00', 'paid_amount' => '700.00', 'payment_status' => 'PARTIAL']);
    seedPayment($orderId, '400.00', '2026-09-05 10:00:00');
    seedPayment($orderId, '300.00', '2026-09-06 10:00:00');
    $invoiceId = \App\Support\Uuid::v4();
    seedInvoiceForOrder($invoiceId, $orderId, '1000.00');
    seedCreditNote($orderId, $invoiceId, '100.00');
    seedCreditNote($orderId, $invoiceId, '50.00');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(1, count($result['rows']), 'exactly one row for this order, despite 2 credit notes and 2 payments');
    assertSame(1000.0, (float) $result['summary']['totalSales'], 'not multiplied');
    assertSame(700.0, (float) $result['summary']['totalReceived'], 'not multiplied (payments cache, not a raw SUM join)');
    assertSame(150.0, (float) $result['rows'][0]['issuedCreditAmount'], '100 + 50');
    assertSame(150.0, (float) $result['summary']['totalOutstanding'], '1000 - 150 credit - 700 paid');
});

// =====================================================================
// Refund register (2026-09-25) — outstanding uses net money retained
// (paid − completed refunds); totalReceived/paidAmount stay raw receipts.
// =====================================================================

/** Invoice 1000, credit note 400, paid $paid; returns the order id. */
function refundCase(string $suffix, string $paid, string $status): string
{
    $orderId = 'ord00000-0000-0000-0000-0000031000' . $suffix;
    seedOrder($orderId, ['order_number' => 'SO/RF' . $suffix, 'total_amount' => '1000.00', 'paid_amount' => $paid, 'payment_status' => $status]);
    if ($paid !== '0.00') {
        seedPayment($orderId, $paid, '2026-09-05 10:00:00');
    }
    $invoiceId = \App\Support\Uuid::v4();
    seedInvoiceForOrder($invoiceId, $orderId, '1000.00');
    seedCreditNote($orderId, $invoiceId, '400.00');

    return $orderId;
}

check('80. REFUND — paid 800, credit 400, refunded 100: balance 0, refundDue 100; totalReceived still 800', function () {
    seedBase();
    $orderId = refundCase('01', '800.00', 'PARTIAL');
    seedRefund($orderId, '100.00');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame(800.0, (float) $result['summary']['totalReceived'], 'receipts never reduced by a refund');
    assertSame(0.0, (float) $result['summary']['totalOutstanding'], 'nothing owed');
    assertSame(100.0, (float) $result['summary']['totalRefundDue'], '200 excess − 100 already paid back');
    assertSame(800.0, (float) $result['rows'][0]['paidAmount'], 'refund report');
    assertSame(100.0, (float) $result['rows'][0]['completedRefundAmount'], 'refund report');
    assertSame(0.0, (float) $result['rows'][0]['balance'], 'refund report');
    assertSame(100.0, (float) $result['rows'][0]['refundDue'], 'refund report');
});

check('81. REFUND — payment reversed after a 200 refund: balance 800 (600 net + 200 paid back), in row, sort and summary', function () {
    seedBase();
    $orderId = 'ord00000-0000-0000-0000-000003100002';
    seedOrder($orderId, ['order_number' => 'SO/RF02', 'total_amount' => '1000.00', 'paid_amount' => '0.00', 'payment_status' => 'UNPAID']);
    seedPayment($orderId, '800.00', '2026-09-05 10:00:00', '2026-09-07 10:00:00');
    $invoiceId = \App\Support\Uuid::v4();
    seedInvoiceForOrder($invoiceId, $orderId, '1000.00');
    seedCreditNote($orderId, $invoiceId, '400.00');
    seedRefund($orderId, '200.00');
    $other = 'ord00000-0000-0000-0000-000003100003';
    seedOrder($other, ['order_number' => 'SO/RF03', 'total_amount' => '500.00']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'sort' => 'balance', 'order' => 'desc']);
    assertSame(1300.0, (float) $result['summary']['totalOutstanding'], '800 + 500');
    assertSame(0.0, (float) $result['summary']['totalRefundDue'], 'refund report');
    assertSame($orderId, $result['rows'][0]['orderId'], 'sort uses the same refund-aware balance that is displayed');
    assertSame(800.0, (float) $result['rows'][0]['balance'], 'refund report');
});

check('82. REFUND — a corrected (voided) refund row has no effect; another order\'s refund never moves this order', function () {
    seedBase();
    $a = refundCase('04', '1000.00', 'PAID');
    $b = refundCase('05', '1000.00', 'PAID');
    seedRefund($a, '400.00', '2026-09-08 10:00:00'); // voided
    seedRefund($b, '400.00');
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'sort' => 'orderNumber', 'order' => 'asc']);
    assertSame(400.0, (float) $result['rows'][0]['refundDue'], 'A: voided refund excluded, still owes 400 back');
    assertSame(0.0, (float) $result['rows'][0]['completedRefundAmount'], 'refund report');
    assertSame(0.0, (float) $result['rows'][1]['refundDue'], 'B: fully refunded');
    assertSame(0.0, (float) $result['summary']['totalOutstanding'], 'A\'s refund due never becomes someone else\'s credit');
    assertSame(400.0, (float) $result['summary']['totalRefundDue'], 'refund report');
});

check('83. BILLING BASIS — invoiced orders use the frozen invoice total (both rounding directions); uninvoiced orders the order total; totalSales stays the order total', function () {
    seedBase();
    $below = 'ord00000-0000-0000-0000-000003200001';
    $above = 'ord00000-0000-0000-0000-000003200002';
    $none = 'ord00000-0000-0000-0000-000003200003';
    seedOrder($below, ['order_number' => 'SO/RB1', 'total_amount' => '1245.20']);
    seedInvoiceForOrder(\App\Support\Uuid::v4(), $below, '1245.00');
    seedOrder($above, ['order_number' => 'SO/RB2', 'total_amount' => '1244.50']);
    seedInvoiceForOrder(\App\Support\Uuid::v4(), $above, '1245.00');
    seedOrder($none, ['order_number' => 'SO/RB3', 'total_amount' => '500.30']);
    setAdmin();

    $result = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'sort' => 'orderNumber', 'order' => 'asc']);
    assertSame(1245.0, (float) $result['rows'][0]['balance'], 'below: invoice 1245.00, not 1245.20');
    assertSame(1245.2, (float) $result['rows'][0]['totalAmount'], 'order total still reported, unchanged');
    assertSame(1245.0, (float) $result['rows'][1]['balance'], 'above: invoice 1245.00, not 1244.50');
    assertSame(500.3, (float) $result['rows'][2]['balance'], 'uninvoiced: order total');
    assertSame(2990.0, (float) $result['summary']['totalSales'], 'order totals 1245.20 + 1244.50 + 500.30');
    assertSame(2990.3, (float) $result['summary']['totalOutstanding'], '1245.00 + 1245.00 + 500.30');
});

check('84. SETTLEMENT STATUS — filter and counts cover all five stored values', function () {
    seedBase();
    $n = 0;
    foreach (['UNPAID' => 2, 'PARTIAL' => 1, 'PAID' => 3, 'REFUND_DUE' => 2, 'CREDITED' => 1] as $status => $count) {
        for ($i = 0; $i < $count; $i++) {
            $n++;
            seedOrder(sprintf('ord00000-0000-0000-0000-0000033%05d', $n), ['order_number' => "SO/ST$n", 'payment_status' => $status]);
        }
    }
    setAdmin();
    $all = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    assertSame([2, 1, 3, 2, 1], [$all['summary']['unpaidCount'], $all['summary']['partialCount'], $all['summary']['paidCount'], $all['summary']['refundDueCount'], $all['summary']['creditedCount']], 'counts');
    foreach (['REFUND_DUE' => 2, 'CREDITED' => 1, 'PAID' => 3] as $status => $count) {
        $f = runSummary('admin', ['from' => '2026-09-01', 'to' => '2026-09-30', 'paymentStatus' => $status]);
        assertSame($count, count($f['rows']), "filter $status");
        assertSame([$status], array_values(array_unique(array_column($f['rows'], 'paymentStatus'))), "rows $status");
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
