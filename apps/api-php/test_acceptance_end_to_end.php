<?php declare(strict_types=1);

/**
 * End-to-end ACCEPTANCE suite (local/isolated data only — never production).
 *
 * Chains the REAL services through whole-order lifecycles and asserts the
 * cross-cutting invariants the individual suites assert only in isolation:
 *   - ordinary delivery
 *   - partial delivery -> physical return -> closure -> credit-note eligibility/issue
 *   - partial delivery -> return -> release -> re-plan -> second trip -> delivered
 *   - invoice immutability, payments untouched, retailer-balance behaviour,
 *     stock counted exactly once, idempotent replays, over-limit refusals, role gates.
 * Values marked INFO are observations recorded for the owner's business decisions,
 * not assertions of a chosen policy.
 *
 * Run: php test_acceptance_end_to_end.php     (databases are shared: run tests SEQUENTIALLY)
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/src/Support/Capabilities.php';
require __DIR__ . '/src/Domain/Stock.php';
require __DIR__ . '/src/Domain/DeliveryReturnService.php';
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php'; // Document history (2026-09-22) -- CreditNoteService::issue() now calls DocumentSellerSnapshot::captureAtIssue(), which needs this.
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require_once __DIR__ . '/src/Domain/PaymentService.php';
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require __DIR__ . '/src/Http/Controllers/DeliveryReturnController.php';
require __DIR__ . '/src/Http/Controllers/CreditNoteController.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\CreditNoteService;
use App\Domain\DeliveryReconciliationService;
use App\Domain\DeliveryReturnService;
use App\Domain\VehiclePlanService;
use App\Support\Money;
use App\Support\Uuid;

$pass = 0;
$fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo "FAIL: $label -- " . $e->getMessage() . "\n"; $fail++; }
}
function same(mixed $expected, mixed $actual, string $ctx): void
{
    if ($expected !== $actual) { throw new \RuntimeException("$ctx: expected " . var_export($expected, true) . ', got ' . var_export($actual, true)); }
}
function truthy(bool $c, string $m): void { if (!$c) { throw new \RuntimeException($m); } }
function info(string $m): void { echo "INFO: $m\n"; }
function throwsStatus(int $status, callable $fn, string $ctx): void
{
    try { $fn(); } catch (HttpException $e) { same($status, $e->status, "$ctx (status)"); return; }
    throw new \RuntimeException("$ctx: expected HttpException $status, nothing thrown");
}

function stock(string $productId): string { return (string) Database::selectOne('SELECT stock_qty FROM products WHERE id = :id', ['id' => $productId])['stock_qty']; }
function outstanding(string $retailerId): string { return (string) Database::selectOne('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $retailerId])['outstanding_amount']; }
function invoiceFingerprint(string $orderId): string
{
    $row = Database::selectOne('SELECT * FROM invoices WHERE order_id = :o', ['o' => $orderId]);
    if ($row === null) { throw new \RuntimeException('no invoice for order'); }
    unset($row['updated_at']);
    ksort($row);

    return md5(json_encode($row));
}
function paymentCount(): int { return (int) Database::scalar('SELECT COUNT(*) FROM payments'); }
function orderStatus(string $orderId): string { return (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]); }

// ---------------------------------------------------------------------------
check('S1. ORDINARY delivery: stock leaves once at dispatch; delivered in full; invoice raised once; no closure, return or credit note involved', function () {
    drcSeedBase(); drcSetAdmin();
    $f = drcSeedOrderWithItems('s1', [['productName' => 'S1', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $item = $f['itemIds']['S1'];
    $start = stock(D6A_PRODUCT_1);

    $d = rfrRealDispatch($f['orderId'], 's1');
    same(Money::weight(Money::sub($start, '10.000')), stock(D6A_PRODUCT_1), 'stock after dispatch');
    $inv = invoiceFingerprint($f['orderId']);

    drcAsDriver($d);
    drcDeliverAttempt($d['planId'], $f['orderId'], [$item => ['delivered' => '10.000', 'rejected' => '0.000']]);
    drcSetAdmin(); rfrCompletePlan($d['planId']);

    same('DELIVERED', orderStatus($f['orderId']), 'order status');
    $r = DeliveryReconciliationService::forOrder($f['orderId']);
    same('FULLY_DELIVERED', $r['resolutionState'], 'resolution'); same(0.0, $r['remainingQtyTotal'], 'remaining'); same([], $r['closures'], 'no closures'); same([], $r['returnHistory'], 'no returns');
    same(Money::weight(Money::sub($start, '10.000')), stock(D6A_PRODUCT_1), 'stock unchanged by delivery');
    same($inv, invoiceFingerprint($f['orderId']), 'invoice unchanged by delivery');
    same(1, (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]), 'exactly one invoice');
    same(0, (int) Database::scalar('SELECT COUNT(*) FROM credit_notes WHERE order_id = :o', ['o' => $f['orderId']]), 'no credit note');
});

// ---------------------------------------------------------------------------
check('S2. PARTIAL -> RETURN -> CLOSURE -> CREDIT NOTE: every step idempotent and bounded; invoice, payments and retailer balance untouched by return, closure and credit note', function () {
    drcSeedBase();
    $f = drrBaseFixture('s2', '10.000', '6.000', '4.000');     // real dispatch, driver delivers 6 / rejects 4, plan completed
    $o = $f['orderId']; $item = $f['itemId']; $product = $f['productId'];
    $stockAfterDispatch = stock($product);
    $inv = invoiceFingerprint($o); $bal = outstanding($f['retailerId']); $pay = paymentCount();
    info("retailer outstanding after the partial delivery = $bal (invoice total " . Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $o]) . ')');

    $r0 = DeliveryReconciliationService::forOrder($o);
    same('PARTIAL', $r0['resolutionState'], 'PARTIAL after 6/4'); same(4.0, $r0['remainingQtyTotal'], 'remaining 4');
    same('OUT_FOR_DELIVERY', orderStatus($o), 'order stays OUT_FOR_DELIVERY');

    // physical return: RESTOCK 3 + DAMAGED_RECEIVED 1 (P28c: no direct write-off); duplicates and excess refused
    drcSetAdmin();
    $key = Uuid::v4();
    $lines = [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '3', 'disposition' => 'RESTOCK']];
    DeliveryReturnService::receiveReturn($o, 'Three returned in good condition', $lines, $key);
    same(Money::weight(Money::add($stockAfterDispatch, '3.000')), stock($product), 'stock +3');
    DeliveryReturnService::receiveReturn($o, 'Three returned in good condition', $lines, $key);   // identical retry
    same(Money::weight(Money::add($stockAfterDispatch, '3.000')), stock($product), 'replay adds NO stock');
    throwsStatus(409, fn () => DeliveryReturnService::receiveReturn($o, 'Different payload same key', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '1', 'disposition' => 'RESTOCK']], $key), 'same key, changed payload');
    $threw = false;
    try { DeliveryReturnService::receiveReturn($o, 'More than is pending', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '2', 'disposition' => 'RESTOCK']], Uuid::v4()); } catch (HttpException $e) { $threw = true; }
    truthy($threw, 'returning more than the pending 1 is refused');
    same(Money::weight(Money::add($stockAfterDispatch, '3.000')), stock($product), 'refused return changed no stock');
    throwsStatus(422, fn () => DeliveryReturnService::receiveReturn($o, 'One damaged', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '1', 'disposition' => 'WRITTEN_OFF']], Uuid::v4()), 'P28c: direct write-off refused');
    DeliveryReturnService::receiveReturn($o, 'One damaged', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '1', 'disposition' => 'DAMAGED_RECEIVED']], Uuid::v4());
    same(Money::weight(Money::add($stockAfterDispatch, '3.000')), stock($product), 'damaged (held) changes no stock');
    same(0.0, DeliveryReconciliationService::forOrder($o)['items'][0]['unresolvedPendingReturnQty'], 'nothing pending return');

    // closure: bounded and idempotent
    $ckey = Uuid::v4();
    throwsStatus(422, fn () => DeliveryReconciliationService::closeRemaining($o, 'too much', [['orderItemId' => $item, 'closeQty' => '5']], Uuid::v4()), 'close 5 > remaining 4');
    $c1 = DeliveryReconciliationService::closeRemaining($o, 'Customer permanently refused the balance', [['orderItemId' => $item, 'closeQty' => '4']], $ckey);
    $c2 = DeliveryReconciliationService::closeRemaining($o, 'Customer permanently refused the balance', [['orderItemId' => $item, 'closeQty' => '4']], $ckey);
    same($c1['closedQtyTotal'], $c2['closedQtyTotal'], 'replay returns the same outcome');
    same(1, (int) Database::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o AND reversed_at IS NULL', ['o' => $o]), 'exactly one closure row');
    $r1 = DeliveryReconciliationService::forOrder($o);
    same('CLOSED_WITH_SHORTFALL', $r1['resolutionState'], 'CLOSED_WITH_SHORTFALL'); same(0.0, $r1['remainingQtyTotal'], 'nothing remains');
    same('OUT_FOR_DELIVERY', orderStatus($o), 'closure does not change order status');
    throwsStatus(422, fn () => DeliveryReconciliationService::closeRemaining($o, 'again', [['orderItemId' => $item, 'closeQty' => '1']], Uuid::v4()), 'closing beyond what remains');

    // credit-note eligibility comes ONLY from the closure
    $el = CreditNoteService::eligibilityForOrder($o);
    same(4.0, $el['totals']['creditableQty'], 'creditable == closed 4');
    $pos0 = $el['financialPosition'];
    $ik = Uuid::v4();
    $cn = CreditNoteService::issue($o, 'Permanent shortfall', [['orderItemId' => $item, 'quantity' => '4']], $ik);
    $cnAgain = CreditNoteService::issue($o, 'Permanent shortfall', [['orderItemId' => $item, 'quantity' => '4']], $ik);
    same(1, (int) Database::scalar("SELECT COUNT(*) FROM credit_notes WHERE order_id = :o AND status = 'ISSUED'", ['o' => $o]), 'one ISSUED credit note despite replay');
    throwsStatus(422, fn () => CreditNoteService::issue($o, 'second', [['orderItemId' => $item, 'quantity' => '1']], Uuid::v4()), 'credit beyond closed quantity');

    $pos = CreditNoteService::eligibilityForOrder($o)['financialPosition'];
    info('financialPosition after issue: ' . json_encode($pos));
    same(Money::toFloat(Money::sub((string) $pos0['grossInvoiceAmount'], (string) $pos['activeCreditNoteAmount'])), $pos['netReceivableAmount'], 'net receivable = gross - credit notes');

    // invariants across the WHOLE chain
    same($inv, invoiceFingerprint($o), 'invoice immutable through return, closure and credit note');
    same($pay, paymentCount(), 'no payment written or changed');
    same($bal, outstanding($f['retailerId']), 'retailer outstanding_amount NOT mutated by return/closure/credit note (current, documented behaviour)');
    same(Money::weight(Money::add($stockAfterDispatch, '3.000')), stock($product), 'stock: only the 3 restocked units, counted once');
});

// ---------------------------------------------------------------------------
check('S3. PARTIAL -> RETURN -> RELEASE -> RE-PLAN -> SECOND TRIP -> DELIVERED: stock consumed exactly once overall, never over-delivered, invoice untouched', function () {
    drcSeedBase(); drcSetAdmin();
    $f = drcSeedOrderWithItems('s3', [['productName' => 'S3', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    $item = $f['itemIds']['S3']; $start = stock(D6A_PRODUCT_1);

    $d = rfrRealDispatch($f['orderId'], 's3');
    same(Money::weight(Money::sub($start, '10.000')), stock(D6A_PRODUCT_1), 'trip A dispatch: -10');
    $inv = invoiceFingerprint($f['orderId']); $pay = paymentCount();

    drcAsDriver($d);
    drcDeliverAttempt($d['planId'], $f['orderId'], [$item => ['delivered' => '6.000', 'rejected' => '4.000']]);
    drcSetAdmin(); rfrCompletePlan($d['planId']);

    // cannot re-plan while goods are still pending return
    throwsStatus(409, function () use ($d, $f) {
        VehiclePlanService::releaseForReplan($d['planId'], $f['orderId'], 'too early', Uuid::v4());
        $p = vpoiCreatePlan(['driverId' => $d['driverId']]);
        VehiclePlanService::addOrder($p['id'], $f['orderId']);
    }, 're-plan while 4 units are still pending return');

    DeliveryReturnService::receiveReturn($f['orderId'], 'All four came back', [['deliveryEventItemId' => drcLatestEventItemId($item), 'returnQty' => '4', 'disposition' => 'RESTOCK']], Uuid::v4());
    same(Money::weight(Money::sub($start, '6.000')), stock(D6A_PRODUCT_1), 'after RESTOCK 4: -6');

    $b = vpoiCreatePlan(['driverId' => $d['driverId']]);
    VehiclePlanService::addOrder($b['id'], $f['orderId']);
    VehiclePlanService::transitionToPlanned($b['id']);
    VehiclePlanService::dispatchPlan($b['id']);
    same(Money::weight(Money::sub($start, '10.000')), stock(D6A_PRODUCT_1), 'trip B dispatch takes the 4 back out: -10 total, not -14');

    drcAsDriver(['driverUserId' => $d['driverUserId'], 'driverId' => $d['driverId']]);
    // a driver cannot deliver more than remains
    $refused = false;
    try { drcDeliverAttempt($b['id'], $f['orderId'], [$item => ['delivered' => '5.000', 'rejected' => '0.000']]); }
    catch (\Throwable $e) { $refused = str_contains($e->getMessage(), 'exceeds remaining'); }
    truthy($refused, 'delivering 5 when 4 remain is refused with an "exceeds remaining" error');
    truthy(orderStatus($f['orderId']) !== 'DELIVERED', 'the refused attempt did not deliver the order');
    drcDeliverAttempt($b['id'], $f['orderId'], [$item => ['delivered' => '4.000', 'rejected' => '0.000']]);
    drcSetAdmin(); rfrCompletePlan($b['id']);

    same('DELIVERED', orderStatus($f['orderId']), 'order DELIVERED');
    same('10.000', (string) Database::scalar('SELECT COALESCE(SUM(delivered_qty),0) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $item]), 'cumulative delivered exactly 10');
    same(Money::weight(Money::sub($start, '10.000')), stock(D6A_PRODUCT_1), 'final stock -10: consumed once overall');
    same('FULLY_DELIVERED', DeliveryReconciliationService::forOrder($f['orderId'])['resolutionState'], 'FULLY_DELIVERED');
    same($inv, invoiceFingerprint($f['orderId']), 'invoice untouched by the re-plan');
    same($pay, paymentCount(), 'payments untouched');
    throwsStatus(409, fn () => DeliveryReconciliationService::closeRemaining($f['orderId'], 'nothing left', [['orderItemId' => $item, 'closeQty' => '1']], Uuid::v4()), 'closure after full delivery');
});

// ---------------------------------------------------------------------------
check('S4. closed quantity cannot be released, re-planned or credited twice', function () {
    drcSeedBase();
    $f = drrBaseFixture('s4', '10.000', '6.000', '4.000');
    drcSetAdmin();
    DeliveryReturnService::receiveReturn($f['orderId'], 'returned', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '4', 'disposition' => 'DAMAGED_RECEIVED']], Uuid::v4()); // P28c: no direct write-off
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'permanent', [['orderItemId' => $f['itemId'], 'closeQty' => '4']], Uuid::v4());
    $threw = false;
    try { VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'should be refused', Uuid::v4()); } catch (HttpException $e) { $threw = true; }
    truthy($threw, 'releasing an order with nothing remaining is refused');
    same(0, (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id = :o AND released_for_replan_at IS NOT NULL', ['o' => $f['orderId']]), 'no release row was written');
});

// ---------------------------------------------------------------------------
check('S5. role gates: every new mutation route is SUPER_ADMIN-only in routes.php', function () {
    $src = (string) file_get_contents(__DIR__ . '/src/routes.php');
    foreach (['/orders/{id}/delivery-reconciliation/close-remaining', '/orders/{id}/delivery-reconciliation/returns', '/vehicle-plans/{id}/orders/{orderId}/release-for-replan', '/orders/{id}/credit-notes', '/company'] as $path) {
        truthy((bool) preg_match('#\$router->(post|patch)\(\'' . preg_quote($path, '#') . '\'.*\[\'SUPER_ADMIN\'\]\);#', $src), "$path is registered SUPER_ADMIN only");
    }
});

check('S6. role gates at the controller: DRIVER and SALES_EXECUTIVE are refused (403) before any work happens', function () {
    drcSeedBase(); drcSetAdmin();
    $f = drcSeedOrderWithItems('s6', [['productName' => 'S6', 'quantity' => '10.000', 'weightPerUnit' => '1.000']]);
    foreach (['DRIVER', 'SALES_EXECUTIVE', 'RETAILER'] as $role) {
        Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => D6A_TENANT_A, 'role' => $role]);
        throwsStatus(403, fn () => (new \App\Http\Controllers\DeliveryReconciliationController())->closeRemaining(new \App\Core\Request(), ['id' => $f['orderId']]), "$role closeRemaining");
        throwsStatus(403, fn () => (new \App\Http\Controllers\DeliveryReturnController())->receiveReturn(new \App\Core\Request(), ['id' => $f['orderId']]), "$role receiveReturn");
        throwsStatus(403, fn () => (new \App\Http\Controllers\CreditNoteController())->issue(new \App\Core\Request(), ['id' => $f['orderId']]), "$role issue credit note");
    }
    drcSetAdmin();
});

// ---------------------------------------------------------------------------
check('S7. OWNER-DECISION EXAMPLE: retailer paid the FULL invoice before a partial delivery; credit note issued for the closed quantity. Records exactly what the system does — reports excess paid, changes nothing else', function () {
    drcSeedBase();
    $f = drrBaseFixture('s7', '10.000', '6.000', '4.000');
    $o = $f['orderId']; $item = $f['itemId'];
    drcSetAdmin();
    $invoiceTotal = (string) Database::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $o]);
    $payment = \App\Domain\PaymentService::create($o, ['amount' => $invoiceTotal, 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => 'paid in full up front', 'idempotencyKey' => Uuid::v4()]);
    DeliveryReturnService::receiveReturn($o, 'returned', [['deliveryEventItemId' => $f['eventItemId'], 'returnQty' => '4', 'disposition' => 'RESTOCK']], Uuid::v4());
    DeliveryReconciliationService::closeRemaining($o, 'permanent', [['orderItemId' => $item, 'closeQty' => '4']], Uuid::v4());
    $balBefore = outstanding($f['retailerId']);
    CreditNoteService::issue($o, 'Permanent shortfall', [['orderItemId' => $item, 'quantity' => '4']], Uuid::v4());

    $pos = CreditNoteService::eligibilityForOrder($o)['financialPosition'];
    info('EXAMPLE invoice ' . $invoiceTotal . ', paid ' . $invoiceTotal . ', 4 of 10 units closed + credited => ' . json_encode($pos));
    truthy($pos['excessPaidAmount'] > 0, 'the excess is REPORTED as excessPaidAmount');
    same(Money::toFloat($invoiceTotal), $pos['paymentsReceived'], 'payment still recorded in full');
    same(0, (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o AND reversed_at IS NOT NULL', ['o' => $o]), 'NO automatic refund/reversal');
    same(1, (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $o]), 'no extra payment row (no automatic refund entry)');
    same($balBefore, outstanding($f['retailerId']), 'retailer outstanding_amount unchanged by the credit note');
    info('retailer outstanding_amount = ' . outstanding($f['retailerId']) . ' (it only ever increases, by accepted delivered value; payments and credit notes never decrease it)');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
