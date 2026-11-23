<?php declare(strict_types=1);

/**
 * P6 (release for re-planning) × P4 × P5 × P11 × P12 — focused integration checks with the capability set production
 * will have AFTER P6: RECORD_REFUND, CLOSE_REMAINING, RECEIVE_RETURN, RELEASE_FOR_REPLAN. Synthetic local data only,
 * through the real services: real dispatch (invoice), real driver delivery, real completion, real receiveReturn(),
 * closeRemaining(), releaseForReplan(), addOrder(), dispatchPlan(), CreditNoteService, PaymentService, RefundService.
 * Detailed stock/dispatch/snapshot/auth behaviour is covered by the existing test_vehicle_plan_release*.php and
 * test_vehicle_plan_replan_*.php suites, re-run alongside this file.
 *
 * Run: php test_p6_integration.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';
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
use App\Domain\PaymentService;
use App\Domain\RefundService;
use App\Domain\RetailerExposure;
use App\Domain\VehiclePlanService;
use App\Support\Capabilities;
use App\Support\Money;
use App\Support\Uuid;

drcSeedBase();

Capabilities::reset();
foreach ([Capabilities::RECORD_REFUND, Capabilities::CLOSE_REMAINING, Capabilities::RECEIVE_RETURN, Capabilities::RELEASE_FOR_REPLAN] as $c) {
    Capabilities::enable($c);
}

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
function assertRefused(callable $fn, string $context): HttpException
{
    try { $fn(); } catch (HttpException $e) { if ($e->status >= 400 && $e->status < 500) { return $e; } throw $e; }
    throw new \RuntimeException("$context: expected a 4xx refusal, nothing thrown");
}

/** 10 × ₹100 (₹1,000 invoice), real trip 1: delivered/rejected as given, trip completed. Optional payment before delivery. */
function p6Fixture(string $suffix, string $delivered, string $rejected, ?string $paid = null): array
{
    drcSetAdmin();
    $f = drcSeedOrderWithItems($suffix, [['productName' => "P6$suffix", 'quantity' => '10.000', 'unitPrice' => '100.00', 'weightPerUnit' => '1.000']]);
    $itemId = $f['itemIds']["P6$suffix"];
    $dispatch = rfrRealDispatch($f['orderId'], $suffix);
    if ($paid !== null) {
        drcSetAdmin();
        PaymentService::create($f['orderId'], ['amount' => $paid, 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4()]);
    }
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => $delivered, 'rejected' => $rejected, 'reason' => 'Shop refused']]);
    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bMarkCompletedBeforeGoLive($dispatch['planId']); // P28b: this suite tests the legacy (pre-go-live) untouched-remainder path

    return [
        'orderId' => $f['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'], 'retailerId' => $f['retailerId'],
        'driverId' => $dispatch['driverId'], 'driverUserId' => $dispatch['driverUserId'],
        'productId' => (string) Database::scalar('SELECT product_id FROM order_items WHERE id = :i', ['i' => $itemId]),
        'eventItemId' => drcLatestEventItemId($itemId),
    ];
}
function p6Release(array $f, ?string $key = null): array { drcSetAdmin(); return VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Send the remainder on the next trip', $key ?? Uuid::v4()); }
function p6PlanB(array $f): array
{
    drcSetAdmin();
    $plan = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($plan['id'], $f['orderId']);

    return $plan;
}
function p6SnapshotQty(string $planId, string $orderId): string
{
    return Money::weight((string) Database::scalar(
        'SELECT COALESCE(SUM(vpoi.planned_qty),0) FROM vehicle_plan_order_items vpoi JOIN vehicle_plan_orders vpo ON vpo.id = vpoi.vehicle_plan_order_id WHERE vpo.vehicle_plan_id = :p AND vpo.order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    ));
}
function p6Stock(array $f): string { return Money::weight((string) Database::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => $f['productId']])); }
function p6Counts(array $f): array
{
    $o = ['o' => $f['orderId']];

    return [
        'invoices' => (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', $o),
        'invoice' => Database::selectOne('SELECT id, invoice_number, total_amount FROM invoices WHERE order_id = :o', $o),
        'invoiceSnapshots' => (int) Database::scalar("SELECT COUNT(*) FROM document_seller_snapshots WHERE document_type = 'INVOICE' AND document_id IN (SELECT id FROM invoices WHERE order_id = :o)", $o),
        'payments' => Database::select('SELECT id, amount, reversed_at FROM payments WHERE order_id = :o ORDER BY id', $o),
        'refunds' => (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', $o),
        'creditNotes' => (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', $o),
    ];
}
function p6Status(string $orderId): string
{
    $order = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $orderId]);
    $rule = OrderFinancialPosition::settlementStatus(OrderFinancialPosition::collectibleExact(D6A_TENANT_A, $order));
    assertSame($rule, (string) $order['payment_status'], 'stored = rule');

    return $rule;
}
function p6DeliverOnPlan(array $f, string $planId, string $qty): void
{
    drcAsDriver(['driverUserId' => $f['driverUserId'], 'driverId' => $f['driverId']]);
    drcDeliverAttempt($planId, $f['orderId'], [$f['itemId'] => ['delivered' => $qty, 'rejected' => '0.000']]);
    drcSetAdmin();
}

// ---------------------------------------------------------------------------------------------------------------

check('P6-1. FULL SEQUENCE: paid ₹1,000 → trip 1 delivers 5, rejects 3 (2 untouched) → release → rejected units excluded until returned → RESTOCK 3 → plan B carries exactly 5 → dispatch deducts only the 3 re-stocked units, no second invoice → final delivery → DELIVERED; invoice, exposure, receipts, snapshots and P12 status all correct', function () {
    $f = p6Fixture('e1', '5.000', '3.000', '1000.00');
    $before = p6Counts($f);
    assertSame('PAID', p6Status($f['orderId']), 'paid in full up front');

    $rel = p6Release($f);
    assertTrue(Database::scalar('SELECT released_for_replan_at FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o', ['p' => $f['planId'], 'o' => $f['orderId']]) !== null, 'released');
    assertSame('OUT_FOR_DELIVERY', (string) Database::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $f['orderId']]), 'release keeps order status');

    // Single-item order whose only item has 3 pending-return units: nothing can be snapshotted yet → add refused.
    assertRefused(fn () => p6PlanB($f), 'pending return must be resolved before re-planning that item');

    DeliveryReturnService::receiveReturn($f['orderId'], 'Rejected goods back at godown', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '3.000', 'disposition' => 'RESTOCK']], Uuid::v4());
    $stockAfterReturn = p6Stock($f);

    $planB = p6PlanB($f);
    assertSame('5.000', p6SnapshotQty($planB['id'], $f['orderId']), 'plan B carries only the eligible remaining (2 untouched + 3 returned)');
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);
    assertSame(Money::weight(Money::sub($stockAfterReturn, '3')), p6Stock($f), 'redispatch re-consumes only the 3 re-stocked units (untouched 2 never re-deducted)');
    // By design the re-dispatch movement is per product per plan (reference = plan number); the order link is the
    // delivery_return_reconsumptions allocation row.
    $planNumber = (string) Database::scalar('SELECT plan_number FROM vehicle_plans WHERE id = :p', ['p' => $planB['id']]);
    $mv = Database::select("SELECT quantity FROM stock_movements WHERE type = 'RETURN_REDISPATCH' AND reference = :r AND product_id = :pr", ['r' => $planNumber, 'pr' => $f['productId']]);
    assertSame(1, count($mv), 'one re-dispatch movement for plan B');
    assertSame('-3.000', Money::weight((string) $mv[0]['quantity']));
    assertSame('3.000', Money::weight((string) Database::scalar('SELECT COALESCE(SUM(qty),0) FROM delivery_return_reconsumptions WHERE order_id = :o', ['o' => $f['orderId']])), 'allocation ties the 3 re-consumed units to this order');

    p6DeliverOnPlan($f, $planB['id'], '5.000');
    assertSame('DELIVERED', (string) Database::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $f['orderId']]));
    $after = p6Counts($f);
    assertSame($before, $after, 'no second invoice/snapshot, receipts/refunds/credit notes unchanged');
    assertSame('1000.00', (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :r', ['r' => $f['retailerId']]), 'retailer ledger credited exactly the delivered value once (1,000, not 1,500)');
    assertSame('0.00', RetailerExposure::forRetailer(D6A_TENANT_A, $f['retailerId'])['exposure'], 'fully delivered and fully paid → no exposure');
    assertSame('PAID', p6Status($f['orderId']));
});

check('P6-2. Closure + re-plan + credit note: deliver 6 → close 2 → release → plan B carries only 2 → deliver → remaining 0; credit note for the 2 closed → paid ₹1,000 becomes REFUND_DUE ₹200 until a real payout, then PAID', function () {
    $f = p6Fixture('e2', '6.000', '0.000', '1000.00');
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Two will never be delivered', [['orderItemId' => $f['itemId'], 'closeQty' => '2.000']], Uuid::v4());
    p6Release($f);
    $planB = p6PlanB($f);
    assertSame('2.000', p6SnapshotQty($planB['id'], $f['orderId']), 'closed quantity is never re-planned');
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);
    p6DeliverOnPlan($f, $planB['id'], '2.000');
    assertSame(0.0, (float) DeliveryReconciliationService::forOrder($f['orderId'])['items'][0]['remainingQty']);
    CreditNoteService::issue($f['orderId'], 'Permanent shortfall', [['orderItemId' => $f['itemId'], 'quantity' => '2']], Uuid::v4());
    assertSame('REFUND_DUE', p6Status($f['orderId']));
    assertSame(200.0, CreditNoteService::eligibilityForOrder($f['orderId'])['financialPosition']['refundDueAmount']);
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM refunds WHERE order_id = :o', ['o' => $f['orderId']]), 'no automatic refund');
    RefundService::recordCompletedRefund($f['orderId'], ['amount' => '200.00', 'payoutDate' => date('Y-m-d'), 'method' => 'BANK_TRANSFER', 'reference' => 'UTR-P6-2', 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4()]);
    assertSame('PAID', p6Status($f['orderId']));
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]));
});

check('P6-3. Eligibility refusals, zero writes: trip not completed, fully delivered, fully closed, already released, other tenant', function () {
    // Trip still DISPATCHED.
    drcSetAdmin();
    $o = drcSeedOrderWithItems('e3a', [['productName' => 'P6e3a', 'quantity' => '10.000', 'unitPrice' => '100.00', 'weightPerUnit' => '1.000']]);
    $d = rfrRealDispatch($o['orderId'], 'e3a');
    assertRefused(fn () => VehiclePlanService::releaseForReplan($d['planId'], $o['orderId'], 'x', Uuid::v4()), 'plan not completed');
    // Fully delivered.
    $full = p6Fixture('e3b', '10.000', '0.000');
    assertRefused(fn () => p6Release($full), 'nothing remains');
    // Fully closed.
    $closed = p6Fixture('e3c', '6.000', '0.000');
    DeliveryReconciliationService::closeRemaining($closed['orderId'], 'Never', [['orderItemId' => $closed['itemId'], 'closeQty' => '4.000']], Uuid::v4());
    assertRefused(fn () => p6Release($closed), 'closed quantity cannot be released');
    // Already released (different key).
    $rel = p6Fixture('e3d', '6.000', '0.000');
    p6Release($rel);
    assertRefused(fn () => p6Release($rel), 'second release');
    // Other tenant.
    $t = p6Fixture('e3e', '6.000', '0.000');
    \App\Core\Auth::set(['id' => 'x', 'tenant_id' => D6A_TENANT_B, 'role' => 'SUPER_ADMIN']);
    assertRefused(fn () => VehiclePlanService::releaseForReplan($t['planId'], $t['orderId'], 'x', Uuid::v4()), 'other tenant');
    drcSetAdmin();
    foreach ([$full, $closed, $t] as $x) {
        assertTrue(Database::scalar('SELECT released_for_replan_at FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o', ['p' => $x['planId'], 'o' => $x['orderId']]) === null, 'nothing released');
    }
});

check('P6-4. Duplicate protection: same-key replay returns the same release; a released order can hold only ONE active plan assignment (second plan refused; DB key uq_vpo_active_order)', function () {
    $f = p6Fixture('e4', '6.000', '0.000');
    $key = Uuid::v4();
    $a = p6Release($f, $key);
    $b = p6Release($f, $key);
    assertSame($a, $b, 'replay returns the identical outcome');
    p6PlanB($f);
    $e = assertRefused(fn () => p6PlanB($f), 'second active assignment');
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id = :o AND active_order_id IS NOT NULL', ['o' => $f['orderId']]), 'exactly one active membership');
});

check('P6-5. Failed redispatch rolls back completely: insufficient stock for re-stocked units → dispatch refused, plan stays PLANNED, no stock movement, no status/invoice change', function () {
    $f = p6Fixture('e5', '6.000', '4.000');
    DeliveryReturnService::receiveReturn($f['orderId'], 'Back at godown', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '4.000', 'disposition' => 'RESTOCK']], Uuid::v4());
    p6Release($f);
    $planB = p6PlanB($f);
    VehiclePlanService::transitionToPlanned($planB['id']);
    $originalStock = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => $f['productId']]);
    Database::run('UPDATE products SET stock_qty = 1 WHERE id = :p', ['p' => $f['productId']]); // someone else sold the returned stock meanwhile
    try {
    $movements = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $f['orderId']]);
    $counts = p6Counts($f);
    assertRefused(fn () => VehiclePlanService::dispatchPlan($planB['id']), 'insufficient stock');
    assertSame('PLANNED', (string) Database::scalar('SELECT status FROM vehicle_plans WHERE id = :p', ['p' => $planB['id']]));
    assertSame('1.000', p6Stock($f), 'stock untouched');
    assertSame($movements, (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $f['orderId']]));
    assertSame($counts, p6Counts($f));
    } finally {
        Database::run('UPDATE products SET stock_qty = :q WHERE id = :p', ['q' => $originalStock, 'p' => $f['productId']]); // shared fixture product
    }
});

check('P6-6. Capabilities after P6: all four on; release history visible on the reconciliation read; P4/P5 actions still available', function () {
    $f = p6Fixture('e6', '6.000', '0.000');
    p6Release($f);
    $r = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame([true, true, true, true], [$r['capabilities']['releaseForReplan'], $r['capabilities']['closeRemaining'], $r['capabilities']['receiveReturn'], $r['capabilities']['recordRefund']]);
    assertTrue($r['releasedForReplanAt'] !== null, 'release history reported');
});

check('P6-7. RECOVERY: after P6 is disabled (RELEASE_FOR_REPLAN off = route lines commented out), an ALREADY-released order can still be planned, dispatched and delivered on the existing live routes; the release itself is not undone', function () {
    $f = p6Fixture('e7', '6.000', '0.000');
    p6Release($f);
    Capabilities::reset();
    foreach ([Capabilities::RECORD_REFUND, Capabilities::CLOSE_REMAINING, Capabilities::RECEIVE_RETURN] as $c) { Capabilities::enable($c); }
    try {
        assertSame(false, DeliveryReconciliationService::forOrder($f['orderId'])['capabilities']['releaseForReplan'], 'release action hidden');
        assertTrue(Database::scalar('SELECT released_for_replan_at FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o', ['p' => $f['planId'], 'o' => $f['orderId']]) !== null, 'existing release preserved');
        $planB = p6PlanB($f);
        VehiclePlanService::transitionToPlanned($planB['id']);
        VehiclePlanService::dispatchPlan($planB['id']);
        p6DeliverOnPlan($f, $planB['id'], '4.000');
        assertSame('DELIVERED', (string) Database::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $f['orderId']]), 'released order completes its journey');
        assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]));
    } finally {
        Capabilities::enable(Capabilities::RELEASE_FOR_REPLAN);
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
