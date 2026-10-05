<?php declare(strict_types=1);

/**
 * P4 (close remaining) × P11 (refund register) × P12 (settlement status) — focused integration checks, run with
 * the capability set production will have AFTER P4 only: RECORD_REFUND + CLOSE_REMAINING on, P5 (RECEIVE_RETURN)
 * and P6 (RELEASE_FOR_REPLAN) off. Every business transaction uses synthetic local data through the real services:
 * real dispatch (invoice raised), real driver delivery, real plan completion, real closeRemaining(), real
 * CreditNoteService::issue(), PaymentService, RefundService. Concurrency/duplicate HTTP races for closure are
 * covered by test_delivery_reconciliation_close_remaining.php (checks 55/56) and are re-run alongside this file.
 *
 * Run: php test_p4_integration.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require_once __DIR__ . '/src/Domain/PaymentService.php';
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require_once __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php';
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require_once __DIR__ . '/src/Domain/RefundService.php';
require_once __DIR__ . '/src/Domain/RetailerExposure.php';

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\CreditNoteService;
use App\Domain\DeliveryReconciliationService;
use App\Domain\OrderFinancialPosition;
use App\Domain\OrderService;
use App\Domain\PaymentService;
use App\Domain\RefundService;
use App\Domain\RetailerExposure;
use App\Domain\VehiclePlanService;
use App\Support\Capabilities;
use App\Support\Uuid;

drcSeedBase();

// Production state after a P4-only deployment.
Capabilities::reset();
Capabilities::enable(Capabilities::RECORD_REFUND);
Capabilities::enable(Capabilities::CLOSE_REMAINING);

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo 'FAIL: ' . $label . ' -- ' . get_class($e) . ': ' . $e->getMessage() . "\n"; $fail++; }
}
function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) { throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true)); }
}
function assertTrue(bool $c, string $m): void { if (!$c) { throw new \RuntimeException($m); } }
function assertStatus(callable $fn, int $status, string $context): void
{
    try { $fn(); } catch (HttpException $e) {
        if ($e->status !== $status) { throw new \RuntimeException("$context: expected $status, got {$e->status} ({$e->getMessage()})"); }
        return;
    }
    throw new \RuntimeException("$context: expected HTTP $status, nothing thrown");
}

/** 10 × ₹100 → ₹1,000 invoice; real dispatch; driver delivers 6; plan completed. Optionally paid before closure. */
function p4Fixture(string $suffix, ?string $paid = null): array
{
    drcSetAdmin();
    $f = drcSeedOrderWithItems($suffix, [['productName' => "P4$suffix", 'quantity' => '10.000', 'unitPrice' => '100.00', 'weightPerUnit' => '1.000']]);
    $itemId = $f['itemIds']["P4$suffix"];
    $dispatch = rfrRealDispatch($f['orderId'], $suffix);
    if ($paid !== null) {
        drcSetAdmin();
        PaymentService::create($f['orderId'], ['amount' => $paid, 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4()]);
    }
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '0.000']]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    $productId = (string) Database::scalar('SELECT product_id FROM order_items WHERE id = :i', ['i' => $itemId]);

    return ['orderId' => $f['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'], 'retailerId' => $f['retailerId'], 'productId' => $productId];
}

function p4Close(array $f, string $qty = '4.000', ?string $key = null): array
{
    return DeliveryReconciliationService::closeRemaining($f['orderId'], 'Shop permanently refused the remainder', [['orderItemId' => $f['itemId'], 'closeQty' => $qty]], $key ?? Uuid::v4());
}

function p4Snapshot(array $f): array
{
    $o = ['o' => $f['orderId']];

    return [
        'delivered' => (string) Database::scalar('SELECT COALESCE(SUM(dei.delivered_qty),0) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', $o),
        'orderStatus' => (string) Database::scalar('SELECT status FROM orders WHERE id = :o', $o),
        'stock' => (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => $f['productId']]),
        'movements' => (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $f['productId']]),
        'payments' => (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', $o),
        'paid' => (string) Database::scalar('SELECT paid_amount FROM orders WHERE id = :o', $o),
        'refunds' => (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', $o),
        'creditNotes' => (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', $o),
        'invoice' => (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', $o),
        'invoiceSnapshots' => (int) Database::scalar("SELECT COUNT(*) FROM document_seller_snapshots WHERE document_type = 'INVOICE' AND document_id = (SELECT id FROM invoices WHERE order_id = :o)", $o),
        'paymentStatus' => (string) Database::scalar('SELECT payment_status FROM orders WHERE id = :o', $o),
        'retailerOutstanding' => (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = (SELECT retailer_id FROM orders WHERE id = :o)', $o),
    ];
}

function p4Status(string $orderId): string
{
    $order = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $orderId]);
    $rule = OrderFinancialPosition::settlementStatus(OrderFinancialPosition::collectibleExact(D6A_TENANT_A, $order));
    assertSame($rule, (string) $order['payment_status'], 'stored status = rule');
    assertSame($rule, PaymentService::summaryForOrder($order)['paymentStatus'], 'payment card = rule');

    return $rule;
}

// ---------------------------------------------------------------------------------------------------------------

check('P4-1. With only P11+P4 capabilities: reconciliation reports closeRemaining ON, receiveReturn/releaseForReplan OFF, and closure works without P5/P6', function () {
    $f = p4Fixture('a1');
    $caps = DeliveryReconciliationService::forOrder($f['orderId'])['capabilities'];
    assertSame(true, $caps['closeRemaining']);
    assertSame(false, $caps['receiveReturn']);
    assertSame(false, $caps['releaseForReplan']);
    assertSame(true, $caps['recordRefund']);
    p4Close($f);
    assertSame('4.000', (string) Database::scalar('SELECT COALESCE(SUM(qty),0) FROM partial_delivery_closures WHERE order_id = :o AND reversed_at IS NULL', ['o' => $f['orderId']]), 'closed qty');
    $item = DeliveryReconciliationService::forOrder($f['orderId'])['items'][0];
    assertSame(0.0, (float) $item['remainingQty'], 'nothing remains');
});

check('P4-2. Closure changes ONLY closure records: delivered qty, order status, stock, stock movements, payments, refunds, credit notes, invoice, invoice snapshot, retailer ledger and P12 status all unchanged', function () {
    $f = p4Fixture('a2', '500.00');
    $before = p4Snapshot($f);
    $auditBefore = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    p4Close($f);
    $after = p4Snapshot($f);
    assertSame($before, $after, 'everything outside partial_delivery_closures/audit_logs');
    assertSame('OUT_FOR_DELIVERY', $after['orderStatus']);
    assertSame('6.000', $after['delivered']);
    assertSame(1, count(Database::select('SELECT id FROM partial_delivery_closures WHERE order_id = :o', ['o' => $f['orderId']])));
    assertTrue((int) Database::scalar('SELECT COUNT(*) FROM audit_logs') > $auditBefore, 'closure audited');
});

check('P4-3. Duplicate protection: same key replays one row; a second closure with a new key is refused (nothing remains); over-closing refused', function () {
    $f = p4Fixture('a3');
    $key = Uuid::v4();
    p4Close($f, '4.000', $key);
    p4Close($f, '4.000', $key);
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', ['o' => $f['orderId']]), 'replay');
    assertStatus(fn () => p4Close($f, '1.000'), 422, 'nothing left to close');
    $g = p4Fixture('a3b');
    assertStatus(fn () => p4Close($g, '4.001'), 422, 'more than remaining');
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', ['o' => $g['orderId']]));
});

check('P4-4. Closure never issues a credit note; the credit note is a separate, explicit act that then updates balance and P12 status (paid 0 → UNPAID ₹600)', function () {
    $f = p4Fixture('a4');
    p4Close($f);
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', ['o' => $f['orderId']]), 'no automatic credit note');
    assertSame(4.0, CreditNoteService::eligibilityForOrder($f['orderId'])['items'][0]['creditableQty'], 'now creditable');
    assertSame('UNPAID', p4Status($f['orderId']));
    CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    $pos = CreditNoteService::eligibilityForOrder($f['orderId'])['financialPosition'];
    assertSame(600.0, $pos['netReceivableAmount']);
    assertSame(600.0, $pos['outstandingAmount']);
    assertSame('UNPAID', p4Status($f['orderId']));
});

check('P4-5. Paid ₹600 before closure → PARTIAL; after closure + credit note → PAID (not PARTIAL beside ₹0)', function () {
    $f = p4Fixture('a5', '600.00');
    p4Close($f);
    assertSame('PARTIAL', p4Status($f['orderId']), 'closure alone changes nothing');
    CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    assertSame('PAID', p4Status($f['orderId']));
    assertSame(0.0, CreditNoteService::eligibilityForOrder($f['orderId'])['financialPosition']['outstandingAmount']);
});

check('P4-6. Paid ₹800 → closure + credit note → REFUND_DUE ₹200, visible until a real payout is recorded; no refund is created automatically; recording it → PAID', function () {
    $f = p4Fixture('a6', '800.00');
    p4Close($f);
    CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    assertSame('REFUND_DUE', p4Status($f['orderId']));
    assertSame(200.0, CreditNoteService::eligibilityForOrder($f['orderId'])['financialPosition']['refundDueAmount']);
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]), 'no automatic refund');
    assertSame('800.00', (string) Database::scalar('SELECT paid_amount FROM orders WHERE id = :o', ['o' => $f['orderId']]), 'receipt intact');
    assertStatus(fn () => PaymentService::create($f['orderId'], ['amount' => '1.00', 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4()]), 409, 'no further payment');
    RefundService::recordCompletedRefund($f['orderId'], ['amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'CV-P4-6', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4()]);
    assertSame('PAID', p4Status($f['orderId']));
});

check('P4-7. Document snapshots: the invoice snapshot is untouched by closure/credit note; the credit note gets its own snapshot at issue', function () {
    $f = p4Fixture('a7');
    $invoiceId = (string) Database::scalar('SELECT id FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]);
    $snap = Database::selectOne("SELECT * FROM document_seller_snapshots WHERE document_type = 'INVOICE' AND document_id = :i", ['i' => $invoiceId]);
    p4Close($f);
    $cn = CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    assertSame($snap, Database::selectOne("SELECT * FROM document_seller_snapshots WHERE document_type = 'INVOICE' AND document_id = :i", ['i' => $invoiceId]), 'invoice snapshot byte-identical');
    assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM document_seller_snapshots WHERE document_type = 'CREDIT_NOTE' AND document_id = :c", ['c' => $cn['id']]), 'credit note snapshot captured');
    assertSame('1000.00', (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]), 'invoice total unchanged');
});

check('P4-8. Retailer exposure: only delivered value counts; closure and credit note never add or remove exposure; per-order isolation holds', function () {
    $f = p4Fixture('a8');
    $before = RetailerExposure::forRetailer(D6A_TENANT_A, $f['retailerId'])['exposure'];
    p4Close($f);
    $afterClose = RetailerExposure::forRetailer(D6A_TENANT_A, $f['retailerId'])['exposure'];
    CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    $afterCn = RetailerExposure::forRetailer(D6A_TENANT_A, $f['retailerId'])['exposure'];
    assertSame($before, $afterClose, 'closure');
    assertSame($before, $afterCn, 'credit note');
    PaymentService::create($f['orderId'], ['amount' => '600.00', 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4()]);
    $paid = RetailerExposure::forRetailer(D6A_TENANT_A, $f['retailerId'])['exposure'];
    assertSame(\App\Support\Money::money(\App\Support\Money::sub($before, '600.00')), $paid, 'this order contributes 0 once its 600 delivered value is paid');
});

check('P4-9. Permanently closed quantity cannot be re-planned: release-for-replan (P6 code, route disabled) refuses a fully closed order; closure itself never re-plans', function () {
    $f = p4Fixture('a9');
    p4Close($f);
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id = :o AND vehicle_plan_id <> :p', ['o' => $f['orderId'], 'p' => $f['planId']]), 'no new plan membership');
    assertTrue(Database::scalar('SELECT released_for_replan_at FROM vehicle_plan_orders WHERE order_id = :o', ['o' => $f['orderId']]) === null, 'not released');
    $refused = false;
    try { VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'try to resend closed qty', Uuid::v4()); }
    catch (HttpException $e) { $refused = in_array($e->status, [409, 422], true); }
    assertTrue($refused, 'release of a fully closed order refused');
});

check('P4-10. A partly delivered order with a closure cannot be cancelled (cancellation guard) — so a closure can never be followed by a stock-restoring cancel', function () {
    $f = p4Fixture('b0');
    p4Close($f);
    $stock = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => $f['productId']]);
    $refused = false;
    try { OrderService::transition($f['orderId'], 'CANCELLED', 'test'); }
    catch (HttpException $e) { $refused = true; }
    assertTrue($refused, 'cancel refused');
    assertSame('OUT_FOR_DELIVERY', (string) Database::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $f['orderId']]));
    assertSame($stock, (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => $f['productId']]));
});

check('P4-11. Another tenant admin cannot close this order (404, nothing written); non-admin roles are refused at the route (403) — see test_delivery_reconciliation_close_remaining.php', function () {
    $f = p4Fixture('b1');
    \App\Core\Auth::set(['id' => 'x', 'tenant_id' => D6A_TENANT_B, 'role' => 'SUPER_ADMIN']);
    assertStatus(fn () => p4Close($f), 404, 'another tenant cannot see the order');
    drcSetAdmin();
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', ['o' => $f['orderId']]));
});

check('P4-12. Over real HTTP (same route definition as the P4 patch, SUPER_ADMIN only): no role → 403, DRIVER → 403, SALES_EXECUTIVE → 403, other tenant → 404; nothing written', function () {
    $f = p4Fixture('b2');
    $port = 8147;
    $proc = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', $port, escapeshellarg(__DIR__ . '/test_delivery_reconciliation_close_remaining_router.php')), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
    try {
        $post = function (?string $role, string $tenant) use ($f, $port): int {
            $h = ['Content-Type: application/json', 'X-Test-Tenant: ' . $tenant, 'X-Test-User: ' . D6A_ADMIN_ID];
            if ($role !== null) { $h[] = 'X-Test-Role: ' . $role; }
            $ch = curl_init("http://127.0.0.1:$port/orders/{$f['orderId']}/delivery-reconciliation/close-remaining");
            curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $h,
                CURLOPT_POSTFIELDS => json_encode(['reason' => 'x', 'idempotencyKey' => Uuid::v4(), 'items' => [['orderItemId' => $f['itemId'], 'closeQty' => '1']]])]);
            curl_exec($ch);

            return (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        };
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) { usleep(100000); }
        assertSame(403, $post(null, D6A_TENANT_A), 'no role');
        assertSame(403, $post('DRIVER', D6A_TENANT_A), 'driver');
        assertSame(403, $post('SALES_EXECUTIVE', D6A_TENANT_A), 'sales executive');
        assertSame(404, $post('SUPER_ADMIN', D6A_TENANT_B), 'other tenant');
        assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', ['o' => $f['orderId']]), 'nothing written');
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
