<?php declare(strict_types=1);

/**
 * P5 (receive return) × P4 (close remaining) × P11 (refund register) × P12 (settlement status) — focused
 * integration checks with the capability set production will have AFTER P5 only: RECORD_REFUND, CLOSE_REMAINING,
 * RECEIVE_RETURN on; RELEASE_FOR_REPLAN (P6) off. All business transactions use synthetic local data through the
 * real services (real dispatch → invoice, real driver delivery with a rejection, real plan completion, real
 * receiveReturn()/closeRemaining()/CreditNoteService::issue()/PaymentService/RefundService). Real-HTTP concurrency
 * for returns is covered by test_delivery_return_write_path.php and test_delivery_return_dispatch_race.php, re-run
 * alongside this file.
 *
 * Run: php test_p5_integration.php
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
require_once __DIR__ . '/src/Domain/Stock.php';
require_once __DIR__ . '/src/Domain/DeliveryReturnService.php';

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\CreditNoteService;
use App\Domain\DeliveryReconciliationService;
use App\Domain\DeliveryReturnService;
use App\Domain\OrderFinancialPosition;
use App\Domain\OrderService;
use App\Domain\PaymentService;
use App\Domain\RefundService;
use App\Domain\RetailerExposure;
use App\Support\Capabilities;
use App\Support\Uuid;

drcSeedBase();

Capabilities::reset();
Capabilities::enable(Capabilities::RECORD_REFUND);
Capabilities::enable(Capabilities::CLOSE_REMAINING);
Capabilities::enable(Capabilities::RECEIVE_RETURN);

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
function assertRefused(callable $fn, string $context): void
{
    try { $fn(); } catch (HttpException $e) { if ($e->status >= 400 && $e->status < 500) { return; } throw $e; }
    throw new \RuntimeException("$context: expected a 4xx refusal, nothing thrown");
}

/** 10 × ₹100; real dispatch (invoice ₹1,000); driver delivers 6 and REJECTS 4 (pending return); plan completed. */
function p5Fixture(string $suffix, ?string $paid = null): array
{
    drcSetAdmin();
    $f = drcSeedOrderWithItems($suffix, [['productName' => "P5$suffix", 'quantity' => '10.000', 'unitPrice' => '100.00', 'weightPerUnit' => '1.000']]);
    $itemId = $f['itemIds']["P5$suffix"];
    $dispatch = rfrRealDispatch($f['orderId'], $suffix);
    if ($paid !== null) {
        drcSetAdmin();
        PaymentService::create($f['orderId'], ['amount' => $paid, 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4()]);
    }
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '4.000', 'reason' => 'Shop refused 4']]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);

    return [
        'orderId' => $f['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'], 'retailerId' => $f['retailerId'],
        'productId' => (string) Database::scalar('SELECT product_id FROM order_items WHERE id = :i', ['i' => $itemId]),
        'eventItemId' => drcLatestEventItemId($itemId),
    ];
}

function p5Return(array $f, string $qty, string $disposition, ?string $key = null): array
{
    return DeliveryReturnService::receiveReturn($f['orderId'], 'Goods physically back at the godown', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => $qty, 'disposition' => $disposition]], $key ?? Uuid::v4());
}

function p5Stock(array $f): string { return (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => $f['productId']]); }
/** This order's REJECTED_RETURN movements (fixtures share one product, so scope by order). */
function p5Movements(array $f): array { return Database::select("SELECT type, quantity FROM stock_movements WHERE order_id = :o AND type = 'REJECTED_RETURN'", ['o' => $f['orderId']]); }
function p5Pending(array $f): string
{
    return \App\Support\Money::weight(\App\Support\Money::sub(
        (string) Database::scalar('SELECT rejected_qty FROM delivery_event_items WHERE id = :i', ['i' => $f['eventItemId']]),
        (string) Database::scalar('SELECT COALESCE(SUM(returned_qty),0) FROM delivery_rejection_returns WHERE delivery_event_item_id = :i AND reversed_at IS NULL', ['i' => $f['eventItemId']])
    ));
}
function p5Money(array $f): array
{
    $o = ['o' => $f['orderId']];

    return [
        'payments' => Database::select('SELECT id, amount, reversed_at FROM payments WHERE order_id = :o ORDER BY id', $o),
        'paid' => (string) Database::scalar('SELECT paid_amount FROM orders WHERE id = :o', $o),
        'paymentStatus' => (string) Database::scalar('SELECT payment_status FROM orders WHERE id = :o', $o),
        'orderStatus' => (string) Database::scalar('SELECT status FROM orders WHERE id = :o', $o),
        'refunds' => (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', $o),
        'creditNotes' => (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', $o),
        'invoice' => Database::selectOne('SELECT id, total_amount, invoice_number FROM invoices WHERE order_id = :o', $o),
        'invoiceSnapshot' => Database::selectOne("SELECT * FROM document_seller_snapshots WHERE document_type = 'INVOICE' AND document_id = (SELECT id FROM invoices WHERE order_id = :o)", $o),
        'closures' => (int) Database::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', $o),
        'delivered' => (string) Database::scalar('SELECT COALESCE(SUM(dei.delivered_qty),0) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', $o),
        'retailerOutstanding' => (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = (SELECT retailer_id FROM orders WHERE id = :o)', $o),
    ];
}
function p5Status(string $orderId): string
{
    $order = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $orderId]);
    $rule = OrderFinancialPosition::settlementStatus(OrderFinancialPosition::collectibleExact(D6A_TENANT_A, $order));
    assertSame($rule, (string) $order['payment_status'], 'stored = rule');

    return $rule;
}

// ---------------------------------------------------------------------------------------------------------------

check('P5-1. Capabilities after P5 only: receiveReturn + closeRemaining ON, releaseForReplan OFF; a return works without P6', function () {
    $f = p5Fixture('c1');
    $caps = DeliveryReconciliationService::forOrder($f['orderId'])['capabilities'];
    assertSame([true, true, false, true], [$caps['receiveReturn'], $caps['closeRemaining'], $caps['releaseForReplan'], $caps['recordRefund']]);
    assertSame('4.000', p5Pending($f), 'pending return before');
    p5Return($f, '4.000', 'RESTOCK');
    assertSame('0.000', p5Pending($f));
});

check('P5-2. RESTOCK adds exactly the returned quantity to saleable stock, once, with one REJECTED_RETURN movement; same-key replay adds nothing', function () {
    $f = p5Fixture('c2');
    $stock0 = p5Stock($f);
    $key = Uuid::v4();
    p5Return($f, '4.000', 'RESTOCK', $key);
    p5Return($f, '4.000', 'RESTOCK', $key);
    assertSame(\App\Support\Money::weight(\App\Support\Money::add($stock0, '4')), \App\Support\Money::weight(p5Stock($f)), 'stock +4 exactly once');
    $mv = p5Movements($f);
    assertSame(1, count($mv), 'one movement');
    assertSame('4.000', \App\Support\Money::weight((string) $mv[0]['quantity']));
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE delivery_event_item_id = :i', ['i' => $f['eventItemId']]));
});

check('P5-3. P28c: a direct WRITTEN_OFF is refused (Declare Shortage → Approve Loss replaces it) — nothing recorded, no stock, still pending; DAMAGED_RECEIVED records without a stock movement', function () {
    $f = p5Fixture('c3');
    $stock0 = p5Stock($f);
    assertRefused(fn () => p5Return($f, '4.000', 'WRITTEN_OFF'), 'direct write-off');
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE delivery_event_item_id = :i', ['i' => $f['eventItemId']]));
    assertSame('4.000', p5Pending($f));
    p5Return($f, '4.000', 'DAMAGED_RECEIVED');
    assertSame($stock0, p5Stock($f));
    assertSame(0, count(p5Movements($f)));
    assertSame('0.000', p5Pending($f));
});

check('P5-4. Split disposition (2 RESTOCK + 2 DAMAGED_RECEIVED; P28c: no direct write-off): stock +2 only; then nothing left — further/excessive returns refused with zero writes', function () {
    $f = p5Fixture('c4');
    $stock0 = p5Stock($f);
    p5Return($f, '2.000', 'RESTOCK');
    p5Return($f, '2.000', 'DAMAGED_RECEIVED');
    assertSame(\App\Support\Money::weight(\App\Support\Money::add($stock0, '2')), \App\Support\Money::weight(p5Stock($f)));
    $rows = (int) Database::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE delivery_event_item_id = :i', ['i' => $f['eventItemId']]);
    assertRefused(fn () => p5Return($f, '0.001', 'RESTOCK'), 'nothing pending');
    assertSame($rows, (int) Database::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE delivery_event_item_id = :i', ['i' => $f['eventItemId']]));
    assertSame(\App\Support\Money::weight(\App\Support\Money::add($stock0, '2')), \App\Support\Money::weight(p5Stock($f)));
});

check('P5-5. Invalid requests refused before any write: more than rejected, zero/negative, bad disposition, an item from another order, same key with a changed payload', function () {
    $f = p5Fixture('c5');
    $g = p5Fixture('c5b');
    $stock0 = p5Stock($f);
    assertRefused(fn () => p5Return($f, '4.001', 'RESTOCK'), 'over rejected');
    assertRefused(fn () => p5Return($f, '0', 'RESTOCK'), 'zero');
    assertRefused(fn () => p5Return($f, '-1', 'RESTOCK'), 'negative');
    assertRefused(fn () => p5Return($f, '1.000', 'SELL_AGAIN'), 'unsupported disposition');
    assertRefused(fn () => DeliveryReturnService::receiveReturn($f['orderId'], 'x', [['deliveryEventItemId' => $g['eventItemId'], 'returnQty' => '1', 'disposition' => 'RESTOCK']], Uuid::v4()), 'other order item');
    $key = Uuid::v4();
    p5Return($f, '1.000', 'RESTOCK', $key);
    assertRefused(fn () => p5Return($f, '2.000', 'RESTOCK', $key), 'same key, changed payload');
    assertSame(\App\Support\Money::weight(\App\Support\Money::add($stock0, '1')), \App\Support\Money::weight(p5Stock($f)), 'only the one valid return counted');
});

check('P5-6. A return creates no credit note, refund, payment or invoice change; P12 status, receipts, invoice snapshot, delivered qty, order status and retailer ledger unchanged', function () {
    $f = p5Fixture('c6', '500.00');
    $before = p5Money($f);
    p5Return($f, '4.000', 'RESTOCK');
    assertSame($before, p5Money($f));
    assertSame('PARTIAL', p5Status($f['orderId']));
    assertSame('OUT_FOR_DELIVERY', $before['orderStatus']);
});

check('P5-7. Closure does not change physical-return eligibility (pending 4 before and after closing the 4), and closure → return both succeed', function () {
    $f = p5Fixture('c7');
    $pending = p5Pending($f);
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Remainder will never be delivered', [['orderItemId' => $f['itemId'], 'closeQty' => '4.000']], Uuid::v4());
    assertSame($pending, p5Pending($f), 'closure is commercial, return is physical');
    $stock0 = p5Stock($f);
    p5Return($f, '4.000', 'RESTOCK');
    assertSame(\App\Support\Money::weight(\App\Support\Money::add($stock0, '4')), \App\Support\Money::weight(p5Stock($f)));
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', ['o' => $f['orderId']]), 'closure untouched');
});

check('P5-8. Return → closure also succeeds, and a return never changes what can be closed or credited', function () {
    $f = p5Fixture('c8');
    $creditableBefore = CreditNoteService::eligibilityForOrder($f['orderId']);
    p5Return($f, '4.000', 'DAMAGED_RECEIVED'); // P28c: no direct write-off
    assertSame($creditableBefore['items'], CreditNoteService::eligibilityForOrder($f['orderId'])['items'], 'credit eligibility unchanged by a return');
    $remainingBefore = DeliveryReconciliationService::forOrder($f['orderId'])['items'][0]['remainingQty'];
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Will not deliver', [['orderItemId' => $f['itemId'], 'closeQty' => '4.000']], Uuid::v4());
    assertSame(4.0, (float) $remainingBefore, 'remaining to close was not reduced by the return');
});

check('P5-9. Full P11/P12 chain with a paid order: paid ₹800 → closure → credit note → REFUND_DUE ₹200 → RESTOCK return changes nothing financial → refund recorded → PAID', function () {
    $f = p5Fixture('c9', '800.00');
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Will not deliver', [['orderItemId' => $f['itemId'], 'closeQty' => '4.000']], Uuid::v4());
    CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '4']], Uuid::v4());
    assertSame('REFUND_DUE', p5Status($f['orderId']));
    $pos = CreditNoteService::eligibilityForOrder($f['orderId'])['financialPosition'];
    p5Return($f, '4.000', 'RESTOCK');
    assertSame($pos, CreditNoteService::eligibilityForOrder($f['orderId'])['financialPosition'], 'balances identical after the return');
    assertSame('REFUND_DUE', p5Status($f['orderId']));
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]), 'no automatic refund');
    RefundService::recordCompletedRefund($f['orderId'], ['amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'CASH', 'reference' => 'CV-P5-9', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4()]);
    assertSame('PAID', p5Status($f['orderId']));
});

check('P5-10. Retailer exposure is unchanged by a return (it tracks delivered value and money, not stock)', function () {
    $f = p5Fixture('d0');
    $before = RetailerExposure::forRetailer(D6A_TENANT_A, $f['retailerId'])['exposure'];
    p5Return($f, '4.000', 'RESTOCK');
    assertSame($before, RetailerExposure::forRetailer(D6A_TENANT_A, $f['retailerId'])['exposure']);
});

check('P5-11. An order with a recorded return cannot be cancelled (no double stock restore); P6 stays unavailable', function () {
    $f = p5Fixture('d1');
    p5Return($f, '4.000', 'RESTOCK');
    $stock = p5Stock($f);
    assertRefused(fn () => OrderService::transition($f['orderId'], 'CANCELLED', 'test'), 'cancel refused');
    assertSame($stock, p5Stock($f));
    assertSame(false, DeliveryReconciliationService::forOrder($f['orderId'])['capabilities']['releaseForReplan']);
});

check('P5-12. Over real HTTP (same route definition as the P5 patch): no role / DRIVER / SALES_EXECUTIVE → 403, other tenant → 404; nothing written', function () {
    $f = p5Fixture('d2');
    $port = 8148;
    $proc = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', $port, escapeshellarg(__DIR__ . '/test_delivery_return_router.php')), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
    try {
        $post = function (?string $role, string $tenant) use ($f, $port): int {
            $h = ['Content-Type: application/json', 'X-Test-Tenant: ' . $tenant, 'X-Test-User: ' . D6A_ADMIN_ID];
            if ($role !== null) { $h[] = 'X-Test-Role: ' . $role; }
            $ch = curl_init("http://127.0.0.1:$port/orders/{$f['orderId']}/delivery-reconciliation/returns");
            curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $h,
                CURLOPT_POSTFIELDS => json_encode(['reason' => 'x', 'idempotencyKey' => Uuid::v4(), 'items' => [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '1', 'disposition' => 'RESTOCK']]])]);
            curl_exec($ch);

            return (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        };
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) { usleep(100000); }
        assertSame(403, $post(null, D6A_TENANT_A), 'no role');
        assertSame(403, $post('DRIVER', D6A_TENANT_A), 'driver');
        assertSame(403, $post('SALES_EXECUTIVE', D6A_TENANT_A), 'sales executive');
        assertSame(404, $post('SUPER_ADMIN', D6A_TENANT_B), 'other tenant');
        assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE delivery_event_item_id = :i', ['i' => $f['eventItemId']]), 'nothing written');
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
