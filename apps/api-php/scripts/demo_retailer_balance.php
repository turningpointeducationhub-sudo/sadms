<?php declare(strict_types=1);

/**
 * Dev/audit tool (never run against production): follows synthetic retailers' balances through the real services on a database that has
 * PRODUCTION'S REAL SCHEMA (structure only, incl. M1-M5) and SYNTHETIC seed data.  php scripts/demo_retailer_balance.php
 * Env: DB_HOST/DB_PORT/DB_NAME/DB_USER (defaults to the MariaDB rehearsal container's `synthetic_balance`).
 *
 * Part 1 (retailer R1): payment + reversal + credit-limit check, as before.
 * Part 2 (retailer R2, new 2026-09-22): partial delivery -> Close remaining quantity -> credit note, the one writer/reader
 * combination Part 1 did not exercise, and the "displayed balance" a SUPER_ADMIN actually sees (not just the stored column).
 *
 * Every row prints, for the SAME retailer at that moment:
 *   stored      = retailers.outstanding_amount (the raw column every writer touches)
 *   payments    = SUM(payments.amount) WHERE reversed_at IS NULL (active payments)
 *   exposure*   = PROPOSED read-side measure max(stored - payments, 0); nothing in the current code computes or stores this
 *   dash.avail  = DashboardController.php's OWN computation, replicated verbatim from its source: max(0, limit - stored)
 *                 (DashboardController.php ~line 213: 'available' => max(0, $limit - $outstanding)) — what a SUPER_ADMIN's
 *                 own dashboard shows as "credit available" today, reading the SAME raw stored column
 *   web.remain  = NewOrderPage.tsx's OWN client-side computation, replicated verbatim from its source: limit - stored
 *                 (NewOrderPage.tsx ~line 452: 'const creditRemaining = creditLimit - outstanding') — what Sales/Admin see
 *                 on the New Order screen BEFORE submitting, computed client-side from the same raw field, independently
 *                 of the backend gate at OrderService.php:180
 */

putenv('DB_HOST=' . (getenv('DB_HOST') ?: 'sadms-mariadb-rehearsal')); putenv('DB_PORT=' . (getenv('DB_PORT') ?: '3306'));
putenv('DB_NAME=' . (getenv('DB_NAME') ?: 'synthetic_balance')); putenv('DB_USER=' . (getenv('DB_USER') ?: 'root')); putenv('DB_PASS=');
putenv('APP_ENV=testing'); putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/../src/Support/Capabilities.php';
require __DIR__ . '/../src/Domain/Stock.php';
require __DIR__ . '/../src/Domain/DeliveryReconciliationService.php';
require __DIR__ . '/../src/Domain/CreditNoteService.php';

use App\Core\Auth; use App\Core\Config; use App\Core\Database; use App\Core\HttpException;
use App\Domain\CreditNoteService; use App\Domain\DeliveryReconciliationService; use App\Domain\DriverPortalService;
use App\Domain\OrderService; use App\Domain\PaymentService; use App\Domain\VehiclePlanService;
use App\Support\Money; use App\Support\Uuid;
Config::load('/nonexistent.env');

$T = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'; $ADMIN = 'a0000000-0000-0000-0000-000000000001'; $R = 'c0000000-0000-0000-0000-00000000c001';
$R2 = 'c0000000-0000-0000-0000-00000000c002'; $VEH = 'f0000000-0000-0000-0000-00000000f001';
$DRV_USER = 'b0000000-0000-0000-0000-00000000b001'; $DRV = 'b0000000-0000-0000-0000-00000000b002';
$UNIT = 'd0000000-0000-0000-0000-00000000d001'; $TAX = 'd0000000-0000-0000-0000-00000000d002'; $P = 'e0000000-0000-0000-0000-00000000e001';
foreach (['delivery_rejection_returns','partial_delivery_closures','credit_note_items','credit_notes','delivery_event_items','delivery_events',
    'vehicle_plan_order_items','vehicle_plan_orders','vehicle_plan_stops','vehicle_plans','drivers','vehicles',
    'payments','order_status_history','notifications','stock_movements','invoices','order_items','orders','products','retailers',
    'units','tax_rates','number_sequences','audit_logs','refresh_tokens','login_attempts','users','tenants'] as $t) { Database::run("DELETE FROM `$t`"); }
Database::insert('tenants', ['id' => $T, 'name' => 'SYNTHETIC TENANT', 'slug' => 'synthetic', 'state_code' => '27', 'is_active' => 1]);
Database::insert('users', ['id' => $ADMIN, 'tenant_id' => $T, 'name' => 'Synthetic Admin', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
Database::insert('users', ['id' => $DRV_USER, 'tenant_id' => $T, 'name' => 'Synthetic Driver', 'role' => 'DRIVER', 'password_hash' => 'x']);
Database::insert('drivers', ['id' => $DRV, 'tenant_id' => $T, 'user_id' => $DRV_USER, 'code' => 'SYN-D1', 'name' => 'Synthetic Driver', 'phone' => '9000000000', 'is_active' => 1]);
Database::insert('vehicles', ['id' => $VEH, 'tenant_id' => $T, 'code' => 'SYN-V1', 'registration_number' => 'SYN-0001', 'is_active' => 1]);
Database::insert('units', ['id' => $UNIT, 'tenant_id' => $T, 'code' => 'PCS', 'name' => 'Pieces']);
Database::insert('tax_rates', ['id' => $TAX, 'tenant_id' => $T, 'name' => 'GST 0', 'rate' => '0.00']);
Database::insert('products', ['id' => $P, 'tenant_id' => $T, 'sku' => 'SYN-1', 'name' => 'Synthetic Product', 'unit_id' => $UNIT, 'tax_rate_id' => $TAX, 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'stock_qty' => '1000.000']);
Database::insert('retailers', ['id' => $R, 'tenant_id' => $T, 'code' => 'SYN-R1', 'shop_name' => 'Synthetic Retailer', 'credit_limit' => '1000.00', 'is_active' => 1]);
Database::insert('retailers', ['id' => $R2, 'tenant_id' => $T, 'code' => 'SYN-R2', 'shop_name' => 'Synthetic Retailer 2', 'credit_limit' => '0.00', 'is_active' => 1]);
Auth::set(['id' => $ADMIN, 'tenant_id' => $T, 'role' => 'SUPER_ADMIN']);

function bal(string $R): array
{
    $shop = Database::selectOne('SELECT outstanding_amount, credit_limit FROM retailers WHERE id = :r', ['r' => $R]);
    $o = (string) $shop['outstanding_amount']; $limit = (string) $shop['credit_limit'];
    $pay = (string) Database::scalar('SELECT COALESCE(SUM(amount),0) FROM payments WHERE retailer_id = :r AND reversed_at IS NULL', ['r' => $R]);
    $exp = Money::compare(Money::sub($o, $pay), '0') > 0 ? Money::sub($o, $pay) : '0.00';
    // DashboardController.php's own formula, replicated verbatim (never called via HTTP here — same arithmetic, same source column).
    $dashAvailable = max(0.0, (float) $limit - (float) $o);
    // NewOrderPage.tsx's own formula, replicated verbatim (client-side TS; same arithmetic, same source field, computed independently
    // of the backend's own credit-limit gate at OrderService.php:180 — this is what the SCREEN shows before Save is even clicked).
    $webRemaining = (float) $limit - (float) $o;

    return ['outstanding' => Money::money($o), 'activePayments' => Money::money($pay), 'proposedExposure' => Money::money($exp),
        'dashAvailable' => number_format($dashAvailable, 2), 'webRemaining' => number_format($webRemaining, 2)];
}
function row(string $step, string $R, string $note = ''): void
{
    $b = bal($R);
    printf("| %-58s | %10s | %10s | %10s | %10s | %10s | %s\n", $step, $b['outstanding'], $b['activePayments'], $b['proposedExposure'], $b['dashAvailable'], $b['webRemaining'], $note);
}
function tryOrder(string $R, string $P, string $qty): string
{
    try { $id = OrderService::create($R, [['productId' => $P, 'quantity' => $qty]], null, null); return "ACCEPTED ($id)"; }
    catch (HttpException $e) { return 'REFUSED: ' . $e->getMessage(); }
}
function deliver(string $orderId): void { foreach (['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $s) { OrderService::transition($orderId, $s, null); } }

echo "=== PART 1 — retailer SYN-R1, credit limit Rs.1,000, product Rs.100 each (real OrderService/PaymentService on production's schema) ===\n";
printf("| %-58s | %10s | %10s | %10s | %10s | %10s |\n", 'Step', 'stored', 'payments', 'exposure*', 'dash.avail', 'web.remain');
echo "|", str_repeat('-', 60), "|", str_repeat('-', 12), "|", str_repeat('-', 12), "|", str_repeat('-', 12), "|", str_repeat('-', 12), "|", str_repeat('-', 12), "|\n";
row('0. new retailer', $R);
$A = OrderService::create($R, [['productId' => $P, 'quantity' => '6']], null, null);
row('1. order A created (6 x 100 = 600)', $R, 'created orders do not move the balance');
deliver($A);
row('2. order A approved -> packed -> dispatched -> out for delivery -> DELIVERED', $R, 'balance +600 at delivery');
$pay = PaymentService::create($A, ['amount' => '600.00', 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => 'synthetic', 'idempotencyKey' => Uuid::v4()]);
$paid = Database::selectOne('SELECT paid_amount, payment_status FROM orders WHERE id = :o', ['o' => $A]);
row('3. retailer PAYS Rs.600 in full (order A: ' . $paid['payment_status'] . ')', $R, 'stored balance does NOT change');
$refusal = tryOrder($R, $P, '5');
echo "   >> 4. FULLY-PAID retailer places a new Rs.500 order (limit 1,000): $refusal\n";
row('4. (after the attempt)', $R);
PaymentService::reverse((string) $pay['id'], 'synthetic reversal');
row('5. the Rs.600 payment is REVERSED', $R, 'balance unchanged; payment now inactive');
echo "   >> 6. new Rs.500 order after reversal (600 owed, +500 = 1,100 > 1,000): " . tryOrder($R, $P, '5') . "\n";
echo "* exposure = max(outstanding - active payments, 0): the PROPOSED read-side measure; nothing in the current code computes or stores it.\n";

echo "\n=== PART 2 — retailer SYN-R2: partial delivery -> Close remaining quantity -> credit note (the reader/writer combination Part 1 did not cover) ===\n";
printf("| %-58s | %10s | %10s | %10s | %10s | %10s |\n", 'Step', 'stored', 'payments', 'exposure*', 'dash.avail', 'web.remain');
echo "|", str_repeat('-', 60), "|", str_repeat('-', 12), "|", str_repeat('-', 12), "|", str_repeat('-', 12), "|", str_repeat('-', 12), "|", str_repeat('-', 12), "|\n";
row('7. new retailer (credit limit 0 = unlimited, matches 972/972 in production)', $R2);
$B = OrderService::create($R2, [['productId' => $P, 'quantity' => '10']], null, null);
$itemB = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $B]);
row('8. order B created (10 x 100 = 1,000)', $R2, 'created orders do not move the balance');
OrderService::transition($B, 'APPROVED', null);
OrderService::transition($B, 'PACKED', null);
$plan = VehiclePlanService::create(['planDate' => date('Y-m-d'), 'vehicleId' => $VEH, 'driverId' => $DRV, 'driverName' => null, 'driverPhone' => null,
    'primaryRouteId' => null, 'primaryAreaId' => null, 'notes' => null, 'orderIds' => [$B]]);
VehiclePlanService::transitionToPlanned($plan['id']);
VehiclePlanService::dispatchPlan($plan['id']);
row('9. plan dispatched (stock left the warehouse; balance still untouched)', $R2);
Auth::set(['id' => $DRV_USER, 'tenant_id' => $T, 'role' => 'DRIVER', 'driver_id' => $DRV]);
DriverPortalService::deliverOrder($plan['id'], $B, Uuid::v4(), ['items' => [
    ['orderItemId' => $itemB['id'], 'deliveredQty' => '6.000', 'rejectedQty' => '4.000', 'reason' => 'Shop took only 6'],
]]);
Auth::set(['id' => $ADMIN, 'tenant_id' => $T, 'role' => 'SUPER_ADMIN']);
VehiclePlanService::complete($plan['id'], true, 'synthetic');
row('10. driver delivers 6 of 10, plan completed', $R2, 'balance +600 — ONLY the accepted value, per Phase 7C creditDeliveredQuantities()');
$closure = DeliveryReconciliationService::closeRemaining($B, 'Shop permanently refused the remaining 4', [['orderItemId' => $itemB['id'], 'closeQty' => '4.000']], Uuid::v4());
row('11. admin CLOSES the remaining 4 as an undeliverable shortfall (7E4)', $R2, 'balance UNCHANGED — closeRemaining() never touches retailers.outstanding_amount');
$cn = CreditNoteService::issue($B, 'Permanent shortfall — goods never delivered', [['orderItemId' => $itemB['id'], 'quantity' => '4.000']], Uuid::v4());
row('12. admin ISSUES a credit note for the closed 4 (Rs.400)', $R2, 'balance STILL UNCHANGED — CreditNoteService never touches retailers.outstanding_amount either');
echo "   >> credit note total: Rs." . $cn['totalAmount'] . " ; order B financial position is computed separately (CreditNoteService's own math), never from retailers.outstanding_amount\n";
$pay2 = PaymentService::create($B, ['amount' => '600.00', 'method' => 'CASH', 'paidOn' => date('Y-m-d'), 'reference' => null, 'notes' => 'synthetic', 'idempotencyKey' => Uuid::v4()]);
row('13. retailer pays the correct remaining Rs.600 (1,000 order - Rs.400 credited)', $R2, 'stored balance still shows the FULL 600 — a lifetime delivered-value counter, not a live debt');
echo "\nConclusion: across BOTH retailers, across payment, reversal, closure and credit-note, retailers.outstanding_amount only ever goes up.\n";
echo "\"dash.avail\" and \"web.remain\" read that SAME raw column, so both stay wrong in the same direction the stored value is wrong in —\n";
echo "confirming this is not merely a display-layer quirk: the backend credit-limit gate (OrderService.php:180) and both display\n";
echo "surfaces (DashboardController.php, NewOrderPage.tsx) all derive from the one column that never decreases.\n";
