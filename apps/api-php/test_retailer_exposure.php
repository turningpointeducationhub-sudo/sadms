<?php declare(strict_types=1);

/**
 * RetailerExposure — the retailer-credit-exposure fix (2026-09-22).
 *
 * Runs against a FULL production-structure database (not one of the hand-maintained minimal stub schemas
 * the vehicle-planning test suite uses — those have no `retailer_price`/`unit_id`/`tax_rate_id` on
 * `products`, so `OrderService::create()`'s real product-price lookup cannot run against them). Build once:
 *
 *   mysql -uroot -e "CREATE DATABASE sadms_retailer_exposure_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysql -uroot sadms_retailer_exposure_test < .release-audit/release-packages/prod_schema_structure_2026-09-21.sql
 *   mysql -uroot sadms_retailer_exposure_test < database/migrations/2026_09_14_vehicle_plan_order_items.sql
 *   mysql -uroot sadms_retailer_exposure_test < database/migrations/2026_09_14_vehicle_plan_replan_release_state.sql
 *   mysql -uroot sadms_retailer_exposure_test < database/migrations/2026_09_17_partial_delivery_closures_composite_idempotency.sql
 *   mysql -uroot sadms_retailer_exposure_test < database/migrations/2026_09_18_delivery_rejection_returns.sql
 *   mysql -uroot sadms_retailer_exposure_test < database/migrations/2026_09_22_stock_movement_types.sql
 *   mysql -uroot sadms_retailer_exposure_test < database/migrations/2026_09_25_refunds.sql
 *
 * (mirrors this codebase's existing convention: no test bootstrap here auto-applies migrations.)
 *
 * Every scenario goes through the REAL, unmodified OrderService::create()/transition(), PaymentService,
 * DeliveryReconciliationService::closeRemaining(), CreditNoteService::issue() and RetailerExposure — never a
 * hand-crafted shortcut of the credit-limit decision itself. Run: php test_retailer_exposure.php
 */

// The literal 'DB_HOST=127.0.0.1' (not a getenv()-built string) is deliberate — it is what
// scripts/run_backend_tests.sh's --port rewrite and rehearsal/run_slice.sh's own tree-copy rewrite both
// grep for verbatim to retarget every test file at once; a getenv()-based default here would silently keep
// resolving to 127.0.0.1 inside a container, exactly like a mistyped hostname would.
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_retailer_exposure_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/src/Support/Capabilities.php';
require __DIR__ . '/src/Domain/Stock.php';
require __DIR__ . '/src/Domain/DeliveryReconciliationService.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require_once __DIR__ . '/src/Domain/PaymentService.php'; // 2026-09-26: CreditNoteService::issue() refreshes the settlement status.
require_once __DIR__ . '/src/Domain/DeliveryCollectionService.php'; // P21b: PaymentService::create() reserves pending driver cheques.
require __DIR__ . '/src/Domain/CreditNoteService.php';
require_once __DIR__ . '/src/Domain/OrderFinancialPosition.php';
require __DIR__ . '/src/Domain/RefundService.php';
require __DIR__ . '/src/Domain/RetailerExposure.php';

use App\Core\Auth; use App\Core\Config; use App\Core\Database; use App\Core\HttpException;
use App\Domain\CreditNoteService; use App\Domain\DeliveryReconciliationService; use App\Domain\DriverPortalService;
use App\Domain\OrderService; use App\Domain\PaymentService; use App\Domain\RefundService; use App\Domain\RetailerExposure; use App\Domain\VehiclePlanService;
use App\Support\Money; use App\Support\Uuid;
Config::load('/nonexistent.env');

$pass = 0; $fail = 0;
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
function assertTrue(bool $cond, string $message): void { if (!$cond) { throw new \RuntimeException($message); } }
function money2(string $v): string { return Money::money($v); }

// =============================================================================
// Fresh tenants/fixtures for THIS run — every test below builds its own retailer, so tests never interfere.
// =============================================================================
// refunds first: self-referencing FK (supersedes_refund_id), and it references orders/credit_notes/users.
Database::run('UPDATE refunds SET supersedes_refund_id = NULL');
Database::run('DELETE FROM refunds');
foreach (['delivery_rejection_returns', 'partial_delivery_closures', 'credit_note_items', 'credit_notes', 'delivery_event_items',
    'delivery_events', 'vehicle_plan_order_items', 'vehicle_plan_orders', 'vehicle_plan_stops', 'vehicle_plans', 'drivers', 'vehicles',
    'payments', 'order_status_history', 'notifications', 'stock_movements', 'invoices', 'order_items', 'orders', 'products',
    'retailer_addresses', 'retailers', 'units', 'tax_rates', 'number_sequences', 'audit_logs', 'refresh_tokens', 'login_attempts',
    'document_seller_snapshots', // Document history (2026-09-22) -- FK into tenants.
    'users', 'tenants'] as $t) { Database::run("DELETE FROM `$t`"); }

const T_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const T_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const ADMIN_A = 'a0000000-0000-0000-0000-00000000000a';
const ADMIN_B = 'a0000000-0000-0000-0000-00000000000b';
const UNIT = 'd0000000-0000-0000-0000-00000000d001';
const TAX = 'd0000000-0000-0000-0000-00000000d002';
const PRODUCT = 'e0000000-0000-0000-0000-00000000e001';
const DRV_USER = 'b0000000-0000-0000-0000-00000000b001';
const DRV = 'b0000000-0000-0000-0000-00000000b002';
const VEH = 'f0000000-0000-0000-0000-00000000f001';

Database::insert('tenants', ['id' => T_A, 'name' => 'Tenant A', 'slug' => 'tenant-a-re', 'state_code' => '27', 'is_active' => 1]);
Database::insert('tenants', ['id' => T_B, 'name' => 'Tenant B', 'slug' => 'tenant-b-re', 'state_code' => '27', 'is_active' => 1]);
Database::insert('users', ['id' => ADMIN_A, 'tenant_id' => T_A, 'name' => 'Admin A', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
Database::insert('users', ['id' => ADMIN_B, 'tenant_id' => T_B, 'name' => 'Admin B', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
Database::insert('users', ['id' => DRV_USER, 'tenant_id' => T_A, 'name' => 'Driver', 'role' => 'DRIVER', 'password_hash' => 'x']);
Database::insert('drivers', ['id' => DRV, 'tenant_id' => T_A, 'user_id' => DRV_USER, 'code' => 'D-1', 'name' => 'Driver', 'phone' => '9000000000', 'is_active' => 1]);
Database::insert('vehicles', ['id' => VEH, 'tenant_id' => T_A, 'code' => 'V-1', 'registration_number' => 'RE-0001', 'is_active' => 1]);
Database::insert('units', ['id' => UNIT, 'tenant_id' => T_A, 'code' => 'PCS', 'name' => 'Pieces']);
Database::insert('tax_rates', ['id' => TAX, 'tenant_id' => T_A, 'name' => 'GST 0', 'rate' => '0.00']);
Database::insert('products', ['id' => PRODUCT, 'tenant_id' => T_A, 'sku' => 'RE-1', 'name' => 'Exposure Test Product',
    'unit_id' => UNIT, 'tax_rate_id' => TAX, 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'stock_qty' => '100000.000']);

function asAdmin(): void { Auth::set(['id' => ADMIN_A, 'tenant_id' => T_A, 'role' => 'SUPER_ADMIN']); }
function asDriver(): void { Auth::set(['id' => DRV_USER, 'tenant_id' => T_A, 'role' => 'DRIVER', 'driver_id' => DRV]); }
function seedRetailer(string $id, string $creditLimit, string $outstanding = '0.00'): void
{
    Database::insert('retailers', ['id' => $id, 'tenant_id' => T_A, 'code' => 'R-' . substr($id, -4), 'shop_name' => 'Shop ' . substr($id, -4),
        'credit_limit' => $creditLimit, 'outstanding_amount' => $outstanding, 'is_active' => 1]);
}
function order(string $retailerId, string $qty): string { return OrderService::create($retailerId, [['productId' => PRODUCT, 'quantity' => $qty]], null, null); }
function tryOrder(string $retailerId, string $qty): string
{
    try { return 'ACCEPTED:' . order($retailerId, $qty); }
    catch (HttpException $e) { return 'REFUSED:' . $e->getMessage(); }
}
/** Whole-order legacy delivery, through the real state machine, no vehicle plan involved (matches how orders were delivered pre-7C). */
function deliverLegacy(string $orderId): void
{
    foreach (['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $s) { OrderService::transition($orderId, $s, null); }
}
function pay(string $orderId, string $amount): array
{
    return PaymentService::create($orderId, ['amount' => $amount, 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => null, 'idempotencyKey' => Uuid::v4()]);
}
function orderCount(): int { return (int) Database::scalar('SELECT COUNT(*) FROM orders'); }
function auditCount(): int { return (int) Database::scalar('SELECT COUNT(*) FROM audit_logs'); }
function stockOf(): string { return (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => PRODUCT]); }

asAdmin();

// =============================================================================
// 1. Fully paid eligible retailer can order (the confirmed defect, now fixed)
// =============================================================================

check('1. Fully-paid retailer (limit 1000, delivered+paid 600) can place a new 500 order', function () {
    $r = 'c1000000-0000-0000-0000-000000000001';
    seedRetailer($r, '1000.00');
    $o = order($r, '6'); // 600
    deliverLegacy($o);
    pay($o, '600.00');

    $before = RetailerExposure::forRetailer(T_A, $r);
    assertSame('0.00', $before['exposure'], 'fully paid -> exposure 0');

    $result = tryOrder($r, '5'); // 500, would take raw outstanding_amount (600) + 500 = 1100 > 1000 under the OLD formula
    assertTrue(str_starts_with($result, 'ACCEPTED:'), "expected ACCEPTED, got: $result");
});

// =============================================================================
// 2. Genuine debt still enforces the credit limit
// =============================================================================

check('2. Genuine debt (limit 1000, delivered 600, unpaid) still refuses a 500 order', function () {
    $r = 'c1000000-0000-0000-0000-000000000002';
    seedRetailer($r, '1000.00');
    $o = order($r, '6');
    deliverLegacy($o);
    // no payment

    $result = tryOrder($r, '5');
    assertTrue(str_starts_with($result, 'REFUSED:'), "expected REFUSED, got: $result");
    assertTrue(str_contains($result, 'Collect payment or raise the limit first.'), 'message names the two remedies');
});

check('2b. Same retailer, after a genuine reversal of a full payment, is refused again', function () {
    $r = 'c1000000-0000-0000-0000-000000000003';
    seedRetailer($r, '1000.00');
    $o = order($r, '6');
    deliverLegacy($o);
    $p = pay($o, '600.00');
    assertTrue(str_starts_with(tryOrder($r, '5'), 'ACCEPTED:'), 'accepted while genuinely fully paid');

    PaymentService::reverse((string) $p['id'], 'test reversal');
    $result = tryOrder($r, '5');
    assertTrue(str_starts_with($result, 'REFUSED:'), "expected REFUSED after reversal, got: $result");
});

// =============================================================================
// 3. Partial payment updates exposure correctly
// =============================================================================

check('3. Partial payment (300 of 600) leaves exposure at exactly 300', function () {
    $r = 'c1000000-0000-0000-0000-000000000004';
    seedRetailer($r, '1000.00');
    $o = order($r, '6');
    deliverLegacy($o);
    pay($o, '300.00');

    $e = RetailerExposure::forRetailer(T_A, $r);
    assertSame('300.00', $e['exposure'], 'exposure after a 300 partial payment on 600 owed');
});

// =============================================================================
// 4. Partial delivery -> closure -> credit note -> payment of the true remainder
//    (the case that PROVES credit notes must NOT be subtracted a second time)
// =============================================================================

check('4. Partial delivery/closure/credit-note: exposure reflects only what was DELIVERED, never the still-pending or the closed remainder — no double deduction, no phantom exposure', function () {
    $r = 'c1000000-0000-0000-0000-000000000005';
    seedRetailer($r, '5000.00'); // high enough that nothing here is blocked by the limit itself
    $o = order($r, '10'); // 1000
    $item = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $o]);
    OrderService::transition($o, 'APPROVED', null);
    OrderService::transition($o, 'PACKED', null);
    $plan = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => VEH, 'driverId' => DRV, 'driverName' => null,
        'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$o]]);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);
    asDriver();
    // 6 delivered, 4 rejected — of the 4 rejected, only 2 are closed below; 2 are left genuinely PENDING
    // (neither delivered, closed, nor returned) to distinguish "credited value" from "invoice minus closed".
    DriverPortalService::deliverOrder($plan['id'], $o, Uuid::v4(), ['items' => [
        ['orderItemId' => $item['id'], 'deliveredQty' => '6.000', 'rejectedQty' => '4.000', 'reason' => 'Partial refusal'],
    ]]);
    asAdmin();
    VehiclePlanService::complete($plan['id'], true, 'test');

    $afterDelivery = RetailerExposure::forRetailer(T_A, $r);
    assertSame('600.00', $afterDelivery['exposure'], 'only the 6 delivered units (600) are owed so far — the still-pending 4 are not');

    DeliveryReconciliationService::closeRemaining($o, 'Two units permanently refused', [['orderItemId' => $item['id'], 'closeQty' => '2.000']], Uuid::v4());
    $afterClosure = RetailerExposure::forRetailer(T_A, $r);
    assertSame('600.00', $afterClosure['exposure'], 'closing 2 (never delivered, never credited) must not move exposure at all');

    CreditNoteService::issue($o, 'Permanent shortfall on 2 units', [['orderItemId' => $item['id'], 'quantity' => '2.000']], Uuid::v4());
    $afterCreditNote = RetailerExposure::forRetailer(T_A, $r);
    assertSame('600.00', $afterCreditNote['exposure'],
        'THE DOUBLE-DEDUCTION CHECK: a naive (invoice - creditNotes - payments) calculation would show 1000-200-0=800 '
        . 'here (invoice total minus the credit note, still counting the 2 genuinely-still-pending units as owed); '
        . 'the correct figure is 600 - exactly what was delivered, unaffected by a credit note that only ever '
        . 'applies to quantity that was never credited to outstanding_amount in the first place');

    pay($o, '600.00'); // the TRUE remainder — what was actually delivered
    $afterPayment = RetailerExposure::forRetailer(T_A, $r);
    assertSame('0.00', $afterPayment['exposure'], 'paying the true remainder (600) clears exposure to zero');

    // And retailers.outstanding_amount itself, per the standing instruction, was never touched by the closure
    // or the credit note — it is still exactly the 600 that was ever credited.
    $stored = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :r', ['r' => $r]);
    assertSame('600.00', money2($stored), 'the stored cumulative column itself is untouched by closure/credit-note, as designed');
});

// =============================================================================
// 5. Excess payment stays separate from other unpaid invoices (no auto-reallocation)
// =============================================================================

check('5. Two orders for the same retailer: paying one in full never reduces the OTHER order\'s contribution to exposure', function () {
    $r = 'c1000000-0000-0000-0000-000000000006';
    seedRetailer($r, '5000.00');
    $oA = order($r, '6'); // 600
    $oB = order($r, '4'); // 400
    deliverLegacy($oA);
    deliverLegacy($oB);

    $before = RetailerExposure::forRetailer(T_A, $r);
    assertSame('1000.00', $before['exposure'], 'both orders owed in full: 600 + 400');

    pay($oA, '600.00'); // order A fully paid; PaymentService::create() ties this payment to order A alone
    $after = RetailerExposure::forRetailer(T_A, $r);
    assertSame('400.00', $after['exposure'], 'only order A\'s 600 is cleared; order B\'s 400 is untouched — no cross-order reallocation');

    // Confirm directly: order B has received precisely nothing.
    $bReceived = PaymentService::summaryForOrder(Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $oB]));
    assertSame(0.0, $bReceived['received'], 'order B: zero payments received, exactly as recorded — never inferred from the retailer total');
});

check('5b. Overpaying a single order is refused outright by PaymentService — there is no excess to reallocate', function () {
    $r = 'c1000000-0000-0000-0000-000000000007';
    seedRetailer($r, '5000.00');
    $o = order($r, '6'); // 600
    deliverLegacy($o);

    $threw = false;
    try { pay($o, '700.00'); } catch (HttpException $e) { $threw = true; assertTrue(str_contains($e->getMessage(), 'exceed the remaining balance'), $e->getMessage()); }
    assertTrue($threw, 'a payment beyond the order total must be refused, not silently capped or carried forward');
});

// =============================================================================
// 6. Multiple orders/payments/credit notes: no duplication through a join
// =============================================================================

check('6. Three orders, several payments each, one credit note: RetailerExposure matches an independently-computed shadow total exactly', function () {
    $r = 'c1000000-0000-0000-0000-000000000008';
    seedRetailer($r, '99999.00');
    $orders = [];
    foreach (['4', '3', '5'] as $qty) { $o = order($r, $qty); deliverLegacy($o); $orders[] = $o; }
    pay($orders[0], '150.00'); pay($orders[0], '250.00'); // two payments, order 0 (total 400): 400
    pay($orders[1], '300.00');                              // order 1 (total 300): fully paid
    pay($orders[2], '200.00');                              // order 2 (total 500): partially paid

    // Shadow total, computed independently (a plain PHP loop over each order's own real numbers — never the
    // same SQL RetailerExposure itself runs), to catch a join-fanout bug that a same-formula comparison could
    // not: if RetailerExposure's query double-counted a payment via some join, this would disagree with it.
    $shadowOutstanding = '0'; $shadowPaid = '0';
    foreach ($orders as $o) {
        $row = Database::selectOne('SELECT total_amount, paid_amount FROM orders WHERE id = :o', ['o' => $o]);
        $shadowOutstanding = Money::add($shadowOutstanding, (string) $row['total_amount']);
        $shadowPaid = Money::add($shadowPaid, (string) $row['paid_amount']);
    }
    $shadowExposure = Money::compare(Money::sub($shadowOutstanding, $shadowPaid), '0') > 0 ? money2(Money::sub($shadowOutstanding, $shadowPaid)) : '0.00';

    $e = RetailerExposure::forRetailer(T_A, $r);
    assertSame($shadowExposure, $e['exposure'], 'RetailerExposure must match the independently-computed shadow total exactly');
    // Orders total 400+300+500=1200; payments 150+250+300+200=900; exposure = 1200-900 = 300. A third,
    // by-hand figure, so a mistake shared between RetailerExposure and the shadow computation above could
    // not hide behind an agreement between only those two.
    assertSame('300.00', $e['exposure'], 'by-hand: (400+300+500) total - (150+250+300+200) paid = 300');
});

// =============================================================================
// 7. Existing zero/missing credit-limit semantics unchanged
// =============================================================================

check('7. credit_limit = 0 (unlimited): a huge order is still accepted regardless of exposure, exactly as before', function () {
    $r = 'c1000000-0000-0000-0000-000000000009';
    seedRetailer($r, '0.00');
    $o = order($r, '50'); // 5000
    deliverLegacy($o);
    // no payment -> exposure would be 5000 if a limit were enforced

    $result = tryOrder($r, '100'); // another 10,000
    assertTrue(str_starts_with($result, 'ACCEPTED:'), "credit_limit=0 must mean unlimited, unchanged: got $result");
});

// =============================================================================
// 8. No cross-retailer or cross-tenant data enters the calculation
// =============================================================================

check('8. A retailer id belonging to another tenant resolves to nothing — never that other tenant\'s figures', function () {
    $rB = 'c2000000-0000-0000-0000-000000000001';
    Database::insert('retailers', ['id' => $rB, 'tenant_id' => T_B, 'code' => 'R-B1', 'shop_name' => 'Tenant B Shop',
        'credit_limit' => '1000.00', 'outstanding_amount' => '5000.00', 'is_active' => 1]);
    Database::insert('payments', ['id' => Uuid::v4(), 'tenant_id' => T_B, 'order_id' => null, 'retailer_id' => $rB,
        'received_by_id' => ADMIN_B, 'amount' => '100.00', 'method' => 'CASH', 'paid_on' => date('Y-m-d H:i:s'), 'idempotency_key' => Uuid::v4(), 'created_at' => date('Y-m-d H:i:s')]);

    $result = RetailerExposure::forRetailer(T_A, $rB); // asking as Tenant A for a Tenant B retailer id
    assertSame(null, $result, 'a retailer id from a different tenant must resolve to nothing under this tenant, never leak its figures');
});

check('8b. Two retailers, same tenant: one\'s payments never leak into the other\'s exposure', function () {
    $r1 = 'c1000000-0000-0000-0000-00000000000a';
    $r2 = 'c1000000-0000-0000-0000-00000000000b';
    seedRetailer($r1, '5000.00'); seedRetailer($r2, '5000.00');
    $o1 = order($r1, '6'); deliverLegacy($o1); // 600 owed by r1
    $o2 = order($r2, '6'); deliverLegacy($o2); // 600 owed by r2
    pay($o1, '600.00'); // only r1 pays

    $e1 = RetailerExposure::forRetailer(T_A, $r1);
    $e2 = RetailerExposure::forRetailer(T_A, $r2);
    assertSame('0.00', $e1['exposure'], 'r1 fully paid');
    assertSame('600.00', $e2['exposure'], 'r2 still owes the full 600 — r1\'s payment must not have touched it');
});

// =============================================================================
// 9. Refused order leaves no unintended writes
// =============================================================================

check('9. A refused order leaves zero new order rows, zero stock movement, and no audit trail for it', function () {
    $r = 'c1000000-0000-0000-0000-00000000000c';
    seedRetailer($r, '100.00');
    $o = order($r, '1'); // 100, uses the whole limit
    deliverLegacy($o);
    // no payment -> fully at the limit, exposure = 100

    $ordersBefore = orderCount(); $auditBefore = auditCount(); $stockBefore = stockOf();
    $result = tryOrder($r, '1'); // one more unit -> would take exposure to 200 > 100
    assertTrue(str_starts_with($result, 'REFUSED:'), "expected REFUSED, got: $result");

    assertSame($ordersBefore, orderCount(), 'no new order row from a refused attempt');
    assertSame($auditBefore, auditCount(), 'no audit row from a refused attempt');
    assertSame($stockBefore, stockOf(), 'no stock movement from a refused attempt (stock is untouched until dispatch anyway, but confirm exactly)');
});

// =============================================================================
// 10. Batched (RetailerController::index() path) and single (show()/gate path) computations agree
// =============================================================================

check('10. RetailerExposure::forRetailers() (the batched form index()/options() use) agrees exactly with forRetailer() (the single form the gate/show()/dashboard use)', function () {
    $r = 'c1000000-0000-0000-0000-00000000000d';
    seedRetailer($r, '5000.00');
    $o = order($r, '7'); // 700
    deliverLegacy($o);
    pay($o, '250.00');

    $single = RetailerExposure::forRetailer(T_A, $r);
    $batched = RetailerExposure::forRetailers(T_A, [$r]);

    assertSame($single['exposure'], $batched[$r], 'the batched (list/options) and single (gate/show/dashboard) code paths must compute the identical figure for the same retailer');
    assertSame('450.00', $batched[$r], 'sanity: 700 - 250 = 450');
});

// =============================================================================
// 11 & 12. THE COUNTEREXAMPLE (2026-09-22) — an order's own excess payment must never offset a DIFFERENT
//          order's real, unpaid debt. Reproduced first against the ORIGINAL (retailer-level) formula to
//          confirm it was a real, reachable bug — not a hypothetical — then proven fixed.
// =============================================================================

/** Builds the exact scenario: order A paid in FULL on dispatch (before its delivered outcome is known),
 * order B delivered in full and genuinely unpaid. Returns [$retailerId, $orderA, $orderB]. */
function buildCounterexample(string $suffix, bool $closeAndCreditNoteA): array
{
    $r = 'c3000000-0000-0000-0000-00000000ce' . $suffix;
    seedRetailer($r, '99999.00'); // limit high enough that nothing here is blocked by it
    $oA = order($r, '10'); // 1000
    $itemA = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $oA]);
    OrderService::transition($oA, 'APPROVED', null);
    OrderService::transition($oA, 'PACKED', null);
    $plan = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => VEH, 'driverId' => DRV, 'driverName' => null,
        'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$oA]]);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);
    // Paid IN FULL right after dispatch — a real, legitimate sequence: PaymentService::create() allows a
    // payment up to the order's total_amount from APPROVED onward, long before delivery outcome is known.
    pay($oA, '1000.00');
    asDriver();
    DriverPortalService::deliverOrder($plan['id'], $oA, Uuid::v4(), ['items' => [
        ['orderItemId' => $itemA['id'], 'deliveredQty' => '6.000', 'rejectedQty' => '4.000', 'reason' => 'Shop refused'],
    ]]);
    asAdmin();
    VehiclePlanService::complete($plan['id'], true, 'test');
    if ($closeAndCreditNoteA) {
        DeliveryReconciliationService::closeRemaining($oA, 'Permanently refused', [['orderItemId' => $itemA['id'], 'closeQty' => '4.000']], Uuid::v4());
        CreditNoteService::issue($oA, 'Permanent shortfall', [['orderItemId' => $itemA['id'], 'quantity' => '4.000']], Uuid::v4());
    }
    // Order B: 4 units delivered IN FULL, genuinely unpaid.
    $oB = order($r, '4'); // 400
    deliverLegacy($oB);

    return [$r, $oA, $oB];
}

check('11. THE COUNTEREXAMPLE, through closure + credit note: order B keeps its full ₹400 exposure — order A\'s ₹400 excess payment never offsets it', function () {
    [$r, $oA, $oB] = buildCounterexample('1', true);

    $rowA = Database::selectOne('SELECT total_amount, paid_amount FROM orders WHERE id = :o', ['o' => $oA]);
    assertSame('1000.00', money2((string) $rowA['paid_amount']), 'order A really is paid in full — the excess is real, not a test artifact');
    $rowB = Database::selectOne('SELECT total_amount, paid_amount FROM orders WHERE id = :o', ['o' => $oB]);
    assertSame('0.00', money2((string) $rowB['paid_amount']), 'order B really is unpaid');

    $stored = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :r', ['r' => $r]);
    assertSame('1000.00', money2($stored), 'stored outstanding_amount: 600 (A, delivered) + 400 (B, delivered) = 1000, untouched by this fix');

    $e = RetailerExposure::forRetailer(T_A, $r);
    assertSame('400.00', $e['exposure'],
        'CORRECT: order A owes max(600-1000,0)=0 (its excess is floored, not reallocated); order B owes max(400-0,0)=400; '
        . 'total 400. The ORIGINAL (retailer-level) formula gave 0 here — proven separately in the standalone '
        . 'counterexample script kept for the record; this assertion is what replaces that wrong answer.');

    // Same figure through every surface a human or the gate can see:
    $single = RetailerExposure::forRetailer(T_A, $r);
    $batched = RetailerExposure::forRetailers(T_A, [$r]);
    assertSame($single['exposure'], $batched[$r], 'single and batched forms agree');
    assertSame('400.00', $batched[$r], 'batched form also gives the correct 400');
});

check('12. THE COUNTEREXAMPLE reproduces with NO closure and NO credit note at all — an advance payment alone is enough; the bug (and the fix) do not depend on that workflow', function () {
    [$r, $oA, $oB] = buildCounterexample('2', false); // order A's other 4 units left genuinely PENDING — no closure, no credit note, no return

    $e = RetailerExposure::forRetailer(T_A, $r);
    assertSame('400.00', $e['exposure'], 'order A: max(600-1000,0)=0; order B: max(400-0,0)=400; total 400 — identical answer, closure/credit-note irrelevant to this fix');
});

check('13. An advance payment can never offset ANOTHER order\'s debt at ANY point in the paid order\'s own lifecycle — checked immediately after payment, before delivery is even known', function () {
    $r = 'c3000000-0000-0000-0000-00000000ce9';
    seedRetailer($r, '99999.00');
    $oA = order($r, '10'); // 1000
    OrderService::transition($oA, 'APPROVED', null);
    OrderService::transition($oA, 'PACKED', null);
    $plan = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => VEH, 'driverId' => DRV, 'driverName' => null,
        'driverPhone' => null, 'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$oA]]);
    VehiclePlanService::transitionToPlanned($plan['id']);
    VehiclePlanService::dispatchPlan($plan['id']);
    pay($oA, '1000.00'); // paid in full; NOTHING has been delivered yet at all
    $oB = order($r, '4');
    deliverLegacy($oB); // order B: 400 delivered, unpaid

    $e = RetailerExposure::forRetailer(T_A, $r);
    assertSame('400.00', $e['exposure'], 'order A has credited 0 so far (nothing delivered yet) and paid 1000 -> its own term is max(0-1000,0)=0; order B is 400; the advance cannot touch B\'s figure before, during, or after A\'s own delivery is resolved');
});

check('14. THE COUNTEREXAMPLE reaches the actual credit-limit GATE, not just the helper: a tight limit correctly refuses a new order the OLD (retailer-level) formula would have wrongly accepted', function () {
    [$r, $oA, $oB] = buildCounterexample('4', true);
    // Real exposure is 400 (order B, unpaid). Set the limit to exactly 400 AFTER the fact (credit_limit can
    // be edited independently of existing orders) so a genuinely-over-limit new order is unambiguous.
    Database::run('UPDATE retailers SET credit_limit = :l WHERE id = :r', ['l' => '400.00', 'r' => $r]);

    $result = tryOrder($r, '1'); // one more unit (100) -> a correct gate must refuse: 400 + 100 = 500 > 400
    assertTrue(str_starts_with($result, 'REFUSED:'),
        "the gate must refuse — real exposure is 400, a 100 order takes it to 500 > the 400 limit. The OLD "
        . "(retailer-level) formula would have computed exposure=0 here and wrongly ACCEPTED this order. Got: $result");
});

// =============================================================================
// 2026-09-25 refund register — exposure uses net money retained (paid − completed refunds), per order.
// =============================================================================

function recordRefund(string $orderId, string $amount): array
{
    return RefundService::recordCompletedRefund($orderId, ['amount' => $amount, 'payoutDate' => date('Y-m-d'), 'method' => 'CASH',
        'reference' => 'CV-' . substr(Uuid::v4(), 0, 8), 'notes' => null, 'creditNoteId' => null, 'idempotencyKey' => Uuid::v4()]);
}

check('15. Refunding order A\'s ₹400 excess leaves exposure at exactly B\'s ₹400 — no double deduction, B untouched, stored column untouched', function () {
    [$r, $oA, $oB] = buildCounterexample('5', true);
    assertSame(400.0, CreditNoteService::eligibilityForOrder($oA)['financialPosition']['refundDueAmount'], 'A really has 400 refund due');
    recordRefund($oA, '400.00');

    assertSame('400.00', RetailerExposure::forRetailer(T_A, $r)['exposure'], 'A: max(600 − (1000 − 400), 0) = 0; B: 400');
    assertSame('1000.00', money2((string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :r', ['r' => $r])), 'lifetime delivered-value column never moved by a refund');
    assertSame('1000.00', money2((string) Database::scalar('SELECT paid_amount FROM orders WHERE id = :o', ['o' => $oA])), 'paid_amount never redefined');
});

check('16. Payment reversed AFTER its excess was refunded: the refund record survives and exposure counts the refunded money as owed (per-order, matching OrderFinancialPosition)', function () {
    [$r, $oA, $oB] = buildCounterexample('6', true);
    $refund = recordRefund($oA, '400.00');
    $paymentId = (string) Database::scalar('SELECT id FROM payments WHERE order_id = :o', ['o' => $oA]);
    PaymentService::reverse($paymentId, 'Cheque bounced');

    $row = Database::selectOne('SELECT corrected_at, amount FROM refunds WHERE id = :id', ['id' => $refund['id']]);
    assertTrue($row['corrected_at'] === null, 'a payment reversal never silently invalidates a recorded refund');
    assertSame('400.00', (string) $row['amount']);

    $posA = CreditNoteService::eligibilityForOrder($oA)['financialPosition'];
    assertSame(1000.0, $posA['outstandingAmount'], 'A: net invoice 600 − net retained (0 − 400) = 1000');
    assertSame(0.0, $posA['refundDueAmount']);
    assertSame('1400.00', RetailerExposure::forRetailer(T_A, $r)['exposure'],
        'A: max(600 − (0 − 400), 0) = 1000 (delivered 600 + 400 paid back); B: 400. Refund-unaware exposure would have said 1000.');
});

check('17. Voiding a mistaken refund restores exposure to its pre-refund figure', function () {
    [$r, $oA, $oB] = buildCounterexample('7', true);
    $refund = recordRefund($oA, '400.00');
    $paymentId = (string) Database::scalar('SELECT id FROM payments WHERE order_id = :o', ['o' => $oA]);
    PaymentService::reverse($paymentId, 'Cheque bounced');
    RefundService::correctRefund($refund['id'], 'Entered by mistake — no payout was made', null);

    assertSame('1000.00', RetailerExposure::forRetailer(T_A, $r)['exposure'], 'A: max(600 − 0, 0) = 600; B: 400');
    $batched = RetailerExposure::forRetailers(T_A, [$r]);
    assertSame('1000.00', $batched[$r], 'batched form agrees');
});

check('18. Round-off order (frozen invoice 0.20 BELOW the order total), delivered and paid at the invoice: exposure 0 — the uncollectible 0.20 is never exposure', function () {
    $r = 'c3000000-0000-0000-0000-00000000ce18';
    seedRetailer($r, '99999.00');
    $o = order($r, '10'); // 1000.00
    deliverLegacy($o);
    Database::run('UPDATE invoices SET total_amount = :t WHERE order_id = :o', ['t' => '999.80', 'o' => $o]);
    pay($o, '999.80');
    assertSame('0.00', RetailerExposure::forRetailer(T_A, $r)['exposure'], 'collectible basis, not the order total');
    assertTrue(str_starts_with(tryOrder($r, '1'), 'ACCEPTED:'), 'settled retailer can order');
});

check('19. Round-off order (frozen invoice ABOVE the order total), delivered, unpaid: exposure is the delivered value (never inflated to the invoice)', function () {
    $r = 'c3000000-0000-0000-0000-00000000ce19';
    seedRetailer($r, '99999.00');
    $o = order($r, '10');
    deliverLegacy($o);
    Database::run('UPDATE invoices SET total_amount = :t WHERE order_id = :o', ['t' => '1000.40', 'o' => $o]);
    assertSame('1000.00', RetailerExposure::forRetailer(T_A, $r)['exposure']);
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
