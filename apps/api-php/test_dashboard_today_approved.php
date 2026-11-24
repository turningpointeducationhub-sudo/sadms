<?php declare(strict_types=1);

/**
 * Sales Executive dashboard — "Today's Approved Sales" (P24, 2026-10-11).
 *
 * Rule: orders the signed-in executive PLACED today (Asia/Kolkata business day) that the office has approved, counted
 * once at their stored total_amount, and kept through packing/dispatch/out-for-delivery/delivery. Pending, rejected
 * and cancelled orders never count; nor do another executive's, another tenant's, admin-created or retailer-placed
 * orders for the executive's shops, or an order placed yesterday and approved today. Invoices, payments and delivery
 * attempts must not repeat an order.
 *
 * Also pins the root cause of the "0 orders received · 0 billed" report: order_date is stored in UTC and the old
 * `DATE(o.order_date) = <IST date>` test put the day boundary at 05:30 IST — the `today` block must now use the IST day.
 *
 * Real HTTP through test_dashboard_today_approved_router.php (routes as in src/routes.php) against a full
 * production-structure database. "Placed at" instants are set by moving a test order's order_date (the clock itself
 * is not faked). Build once:
 *   mysql -uroot -e "CREATE DATABASE sadms_dashboard_today_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysqldump -uroot --no-data sadms_retailer_exposure_test | mysql -uroot sadms_dashboard_today_test
 *
 * Run: php test_dashboard_today_approved.php
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_dashboard_today_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';

use App\Core\Database;

$pass = 0;
$fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n"; $fail++; }
}
function assertSame(mixed $e, mixed $a, string $c = ''): void { if ($e !== $a) { throw new \RuntimeException("$c: expected " . var_export($e, true) . ', got ' . var_export($a, true)); } }

const PORT = 8994;
const T = 'aaaaaaaa-0000-0000-0000-0000000000d1';
const ADMIN = 'a1000000-0000-0000-0000-0000000000d1';
const SE1_USER = 'a1000000-0000-0000-0000-0000000000d2';
const SE2_USER = 'a1000000-0000-0000-0000-0000000000d3';
const RET_USER = 'a1000000-0000-0000-0000-0000000000d4';
const SE1 = 'c1000000-0000-0000-0000-0000000000d2';
const SE2 = 'c1000000-0000-0000-0000-0000000000d3';
const R1 = 'd1000000-0000-0000-0000-0000000000d1';   // SE1's shop, with its own retailer login
const R2 = 'd1000000-0000-0000-0000-0000000000d2';   // SE2's shop
const UNIT = 'e1000000-0000-0000-0000-0000000000d1';
const TAX = 'e1000000-0000-0000-0000-0000000000d2';
const PRODUCT = 'e1000000-0000-0000-0000-0000000000d3';
const T2 = 'bbbbbbbb-0000-0000-0000-0000000000d1';
const ADMIN2 = 'a2000000-0000-0000-0000-0000000000d1';
const SE_T2_USER = 'a2000000-0000-0000-0000-0000000000d2';
const SE_T2 = 'c2000000-0000-0000-0000-0000000000d2';
const R_T2 = 'd2000000-0000-0000-0000-0000000000d1';
const UNIT2 = 'e2000000-0000-0000-0000-0000000000d1';
const TAX2 = 'e2000000-0000-0000-0000-0000000000d2';
const PRODUCT2 = 'e2000000-0000-0000-0000-0000000000d3';

// --- the scenario must be the LIVE one ----------------------------------------------------------------------------------
$routes = file_get_contents(__DIR__ . '/src/routes.php');
if (!preg_match("#\\\$router->get\\('/dashboard/summary', \\[\\\$dashboard, 'summary'\\], \\['SUPER_ADMIN', 'SALES_EXECUTIVE'\\]\\);#", $routes)) {
    fwrite(STDERR, "src/routes.php no longer registers GET /dashboard/summary for SUPER_ADMIN + SALES_EXECUTIVE — update this test's router first.\n");
    exit(2);
}

Database::run('SET FOREIGN_KEY_CHECKS=0');
foreach (['delivery_events', 'refunds', 'payments', 'invoice_issue_snapshots', 'order_status_history', 'notifications', 'stock_movements', 'invoices',
          'order_items', 'orders', 'products', 'retailer_addresses', 'retailers', 'sales_executives', 'units', 'tax_rates',
          'number_sequences', 'audit_logs', 'document_seller_snapshots', 'users', 'tenants'] as $t) {
    if (Database::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $t])) {
        Database::run("DELETE FROM `$t`");
    }
}
Database::run('SET FOREIGN_KEY_CHECKS=1');

foreach ([[T, 'Dashboard Tenant', 'dash-today', UNIT, TAX, PRODUCT], [T2, 'Other Tenant', 'dash-today-2', UNIT2, TAX2, PRODUCT2]] as [$t, $name, $slug, $unit, $tax, $product]) {
    Database::insert('tenants', ['id' => $t, 'name' => $name, 'slug' => $slug, 'state_code' => '27', 'is_active' => 1]);
    Database::insert('units', ['id' => $unit, 'tenant_id' => $t, 'code' => 'PCS', 'name' => 'Piece', 'decimal_places' => 0]);
    Database::insert('tax_rates', ['id' => $tax, 'tenant_id' => $t, 'name' => 'GST 0', 'rate' => '0.00']);
    Database::insert('products', ['id' => $product, 'tenant_id' => $t, 'sku' => 'DT-' . substr($t, 0, 4), 'name' => 'Test product', 'hsn_code' => '0902',
        'unit_id' => $unit, 'tax_rate_id' => $tax, 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00',
        'purchase_price' => '100.00', 'weight_kg' => '1.000', 'min_order_qty' => '1.000', 'stock_qty' => '100000.000', 'is_active' => 1]);
}
foreach ([[ADMIN, T, 'SUPER_ADMIN'], [SE1_USER, T, 'SALES_EXECUTIVE'], [SE2_USER, T, 'SALES_EXECUTIVE'], [RET_USER, T, 'RETAILER'],
          [ADMIN2, T2, 'SUPER_ADMIN'], [SE_T2_USER, T2, 'SALES_EXECUTIVE']] as [$id, $t, $role]) {
    Database::insert('users', ['id' => $id, 'tenant_id' => $t, 'name' => $role . ' ' . substr($id, -2), 'role' => $role, 'password_hash' => 'x']);
}
foreach ([[SE1, T, SE1_USER], [SE2, T, SE2_USER], [SE_T2, T2, SE_T2_USER]] as [$se, $t, $u]) {
    Database::insert('sales_executives', ['id' => $se, 'tenant_id' => $t, 'user_id' => $u, 'employee_code' => 'SE-' . substr($se, -2), 'is_active' => 1]);
}
foreach ([[R1, T, SE1, RET_USER], [R2, T, SE2, null], [R_T2, T2, SE_T2, null]] as [$r, $t, $se, $u]) {
    Database::insert('retailers', ['id' => $r, 'tenant_id' => $t, 'code' => 'R-' . substr($r, -2), 'shop_name' => 'Shop ' . substr($r, -2),
        'user_id' => $u, 'sales_executive_id' => $se, 'phone' => '9000000099', 'credit_limit' => '0.00', 'outstanding_amount' => '0.00',
        'allow_direct_ordering' => 1, 'is_active' => 1]);
}

// --- HTTP ---------------------------------------------------------------------------------------------------------------
$server = proc_open(['php', '-S', '127.0.0.1:' . PORT, __DIR__ . '/test_dashboard_today_approved_router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($server): void { proc_terminate($server); });
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100_000); }

const WHO = [
    'admin' => ['SUPER_ADMIN', ADMIN, T, null, null], 'se1' => ['SALES_EXECUTIVE', SE1_USER, T, SE1, null],
    'se2' => ['SALES_EXECUTIVE', SE2_USER, T, SE2, null], 'ret' => ['RETAILER', RET_USER, T, null, R1],
    'admin2' => ['SUPER_ADMIN', ADMIN2, T2, null, null], 'seT2' => ['SALES_EXECUTIVE', SE_T2_USER, T2, SE_T2, null],
];
function http(string $who, string $method, string $path, ?array $body = null): array
{
    [$role, $user, $tenant, $se, $retailer] = WHO[$who];
    $headers = ["X-Test-Role: $role", "X-Test-User: $user", "X-Test-Tenant: $tenant", 'Content-Type: application/json'];
    if ($se !== null) $headers[] = "X-Test-SE: $se";
    if ($retailer !== null) $headers[] = "X-Test-Retailer: $retailer";
    $ch = curl_init('http://127.0.0.1:' . PORT . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
    $raw = (string) curl_exec($ch);

    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true)];
}
function place(string $who, string $retailer, int $qty): string
{
    $product = WHO[$who][2] === T2 ? PRODUCT2 : PRODUCT;
    [$c, $j] = http($who, 'POST', '/orders', ['retailerId' => $retailer, 'items' => [['productId' => $product, 'quantity' => (string) $qty]]]);
    if ($c !== 201) throw new \RuntimeException("place as $who: HTTP $c " . json_encode($j));
    return $j['data']['id'];
}
function move(string $who, string $id, string ...$statuses): void
{
    foreach ($statuses as $s) {
        [$c, $j] = http($who, 'POST', "/orders/$id/status", ['status' => $s]);
        if ($c !== 200) throw new \RuntimeException("$id -> $s as $who: HTTP $c " . json_encode($j));
    }
}
function summary(string $who): array
{
    [$c, $j] = http($who, 'GET', '/dashboard/summary');
    if ($c !== 200) throw new \RuntimeException("summary as $who: HTTP $c " . json_encode($j));
    return $j['data'];
}
/** The figure the card must show: COUNT and SUM(total_amount) of exactly these orders as stored. */
function stored(string ...$ids): array
{
    if ($ids === []) return ['orders' => 0, 'value' => 0.0];
    $row = Database::selectOne('SELECT COUNT(*) AS n, COALESCE(SUM(total_amount),0) AS v FROM orders WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
    return ['orders' => (int) $row['n'], 'value' => (float) $row['v']];
}
function placedAt(string $id, DateTimeImmutable $utc): void
{
    $at = $utc->format('Y-m-d H:i:s.v');
    Database::run('UPDATE orders SET order_date = :d, created_at = :c WHERE id = :id', ['d' => $at, 'c' => $at, 'id' => $id]);
}
function expectToday(string $who, array $expected, string $context): void
{
    $got = summary($who)['todayApproved'];
    assertSame($expected['orders'], $got['orders'] ?? null, "$context — orders");
    if (abs($expected['value'] - (float) $got['value']) > 0.004) {
        throw new \RuntimeException("$context — value: expected {$expected['value']}, got {$got['value']}");
    }
}

$istStart = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'));
// Orders "placed now" are moved to 06:00 IST today, so the run does not depend on what time of day it executes.
$todayAt = static fn (string $id) => placedAt($id, $istStart->modify('+6 hours'));
$o = [];

check('1. four orders placed, none approved -> 0 orders, 0 value', function () use (&$o, $todayAt) {
    foreach ([2, 3, 4, 5] as $i => $qty) { $o[$i] = place('se1', R1, $qty); $todayAt($o[$i]); }
    expectToday('se1', stored(), 'all pending');
});

check('2. admin approves two -> 2 orders, their combined stored value', function () use (&$o) {
    move('admin', $o[0], 'APPROVED'); move('admin', $o[1], 'APPROVED');
    expectToday('se1', stored($o[0], $o[1]), 'two approved');
});

check('3. admin approves the other two -> 4 orders, combined value of all four', function () use (&$o) {
    move('admin', $o[2], 'APPROVED'); move('admin', $o[3], 'APPROVED');
    expectToday('se1', stored(...$o), 'four approved');
});

check('4. packing, dispatch (invoice), out for delivery, delivery, a payment and delivery attempts: still 4, counted once', function () use (&$o) {
    move('admin', $o[0], 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED');
    move('admin', $o[1], 'PACKED');
    move('admin', $o[2], 'PACKED', 'DISPATCHED');
    move('admin', $o[3], 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY');
    assertSame(3, (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id IN (?,?,?,?)', $o), 'invoices raised at dispatch');
    Database::insert('payments', ['id' => 'f1000000-0000-0000-0000-0000000000d1', 'tenant_id' => T, 'order_id' => $o[0], 'retailer_id' => R1, 'amount' => '100.00', 'method' => 'CASH']);
    Database::insert('payments', ['id' => 'f1000000-0000-0000-0000-0000000000d2', 'tenant_id' => T, 'order_id' => $o[0], 'retailer_id' => R1, 'amount' => '50.00', 'method' => 'UPI']);
    Database::run('SET FOREIGN_KEY_CHECKS=0');
    foreach ([1, 2] as $n) {
        Database::run("INSERT INTO delivery_events (id, tenant_id, vehicle_plan_id, vehicle_plan_stop_id, order_id, event_type, recorded_by_driver_id,
                              recorded_by_user_id, idempotency_key, request_fingerprint)
                       VALUES (UUID(), :t, UUID(), UUID(), :o, 'FAILED', UUID(), :u, UUID(), SHA2(UUID(), 256))", ['t' => T, 'o' => $o[3], 'u' => ADMIN]);
    }
    Database::run('SET FOREIGN_KEY_CHECKS=1');
    expectToday('se1', stored(...$o), 'after fulfilment, invoices, 2 payments, 2 failed attempts');
});

check('5. pending, rejected, cancelled-after-approval and executive-cancelled orders never count', function () use (&$o, $todayAt) {
    $pending = place('se1', R1, 6); $todayAt($pending);
    $rejected = place('se1', R1, 7); $todayAt($rejected); move('admin', $rejected, 'REJECTED');
    $cancelled = place('se1', R1, 8); $todayAt($cancelled); move('admin', $cancelled, 'APPROVED', 'CANCELLED');
    $ownCancel = place('se1', R1, 9); $todayAt($ownCancel); move('se1', $ownCancel, 'CANCELLED');
    expectToday('se1', stored(...$o), 'with pending/rejected/cancelled noise');
});

check("6. admin-created and retailer-placed orders for the executive's shop do not count (placed_by, not the shop's executive)", function () use (&$o, $todayAt) {
    $byAdmin = place('admin', R1, 10); $todayAt($byAdmin); move('admin', $byAdmin, 'APPROVED');
    $byShop = place('ret', R1, 11); $todayAt($byShop); move('admin', $byShop, 'APPROVED');
    assertSame(2, (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE id IN (?,?) AND sales_executive_id = ?', [$byAdmin, $byShop, SE1]),
        "both carry SE1's sales_executive_id (the shop's executive)");
    expectToday('se1', stored(...$o), 'with admin-created and retailer-placed orders');
});

check('7. another executive and another tenant: each sees only their own; neither leaks into SE1', function () use (&$o, $todayAt) {
    $se2 = place('se2', R2, 12); $todayAt($se2); move('admin', $se2, 'APPROVED');
    $t2 = place('seT2', R_T2, 13); $todayAt($t2); move('admin2', $t2, 'APPROVED');
    expectToday('se1', stored(...$o), 'SE1 unchanged');
    expectToday('se2', stored($se2), 'SE2 own only');
    expectToday('seT2', stored($t2), 'other tenant own only');
});

check('8. placed yesterday (12:00 IST), approved today -> not counted', function () use (&$o, $istStart) {
    $y = place('se1', R1, 14); placedAt($y, $istStart->modify('-12 hours')); move('admin', $y, 'APPROVED');
    expectToday('se1', stored(...$o), 'yesterday approved today');
});

check('9. IST midnight: 23:59:59.999 IST yesterday excluded; 00:00:00.000 and 00:30 IST today included', function () use (&$o, $istStart) {
    $before = place('se1', R1, 1); placedAt($before, $istStart->modify('-1 millisecond'));
    $atMidnight = place('se1', R1, 1); placedAt($atMidnight, $istStart);
    $halfPast = place('se1', R1, 1); placedAt($halfPast, $istStart->modify('+30 minutes'));
    move('admin', $before, 'APPROVED'); move('admin', $atMidnight, 'APPROVED'); move('admin', $halfPast, 'APPROVED');
    $o[] = $atMidnight; $o[] = $halfPast;
    expectToday('se1', stored(...$o), 'IST boundary');
});

check('10. root cause: the shared `today` block uses the IST day — 00:00–05:30 IST orders are no longer missing', function () use (&$o) {
    $t = summary('se1')['today'];
    // `today` stays territory-scoped (orders for SE1's shops, whoever placed them): the 6 counted above + pending +
    // rejected + 2 cancelled + admin-created + retailer-placed = 12 received; 6 + those last 2 = 8 approved or later.
    // Both include the 00:00 and 00:30 IST orders, which the old DATE(order_date) test dropped.
    assertSame(12, $t['ordersReceived'], 'today.ordersReceived');
    assertSame(8, $t['ordersBilled'], 'today.ordersBilled (approved or later)');
});

check('11. admin: summary unchanged in shape, todayApproved is null; RETAILER is refused', function () {
    $s = summary('admin');
    assertSame(true, array_key_exists('todayApproved', $s) && $s['todayApproved'] === null, 'admin todayApproved null');
    foreach (['today', 'month', 'lifetime', 'orderStatus', 'approvedPurchaseOrders', 'retailers', 'products', 'salesExecutives', 'momChange', 'previousMonth'] as $k) {
        assertSame(true, array_key_exists($k, $s), "admin summary key $k");
    }
    [$c] = http('ret', 'GET', '/dashboard/summary');
    assertSame(403, $c, 'retailer');
});

check("12. retailer reassignment: the executive's own approved orders stay credited to them; order and retailer access unchanged", function () use ($todayAt) {
    $mine = place('se1', R1, 15); $todayAt($mine); move('admin', $mine, 'APPROVED');
    $before1 = summary('se1')['todayApproved'];
    $before2 = summary('se2')['todayApproved'];
    assertSame(200, http('se1', 'GET', "/orders/$mine")[0], 'se1 can open its order before the move');

    // The office moves shop R1 to SE2 (the retailers column an admin edit changes; nothing rewrites existing orders).
    Database::run('UPDATE retailers SET sales_executive_id = :e WHERE id = :r', ['e' => SE2, 'r' => R1]);
    assertSame(SE1, Database::scalar('SELECT sales_executive_id FROM orders WHERE id = :id', ['id' => $mine]), "the order keeps its recorded executive");
    assertSame($before1, summary('se1')['todayApproved'], "se1's Today's Approved Sales unchanged after the shop moved away");
    assertSame($before2, summary('se2')['todayApproved'], "se2 gains nothing: it did not place the order");
    assertSame(200, http('se1', 'GET', "/orders/$mine")[0], 'se1 still opens its own order (recorded executive) — unchanged behaviour');
    assertSame(404, http('se2', 'GET', "/orders/$mine")[0], 'se2 does not gain access to the order through the move — unchanged behaviour');
    [$c] = http('se1', 'POST', '/orders', ['retailerId' => R1, 'items' => [['productId' => PRODUCT, 'quantity' => '1']]]);
    assertSame(403, $c, 'se1 can no longer order for the moved shop (existing rule)');
    $theirs = place('se2', R1, 16); $todayAt($theirs); move('admin', $theirs, 'APPROVED');
    $after2 = summary('se2')['todayApproved'];
    assertSame($before2['orders'] + 1, $after2['orders'], "se2's own new order for the shop counts for se2");
    assertSame($before1, summary('se1')['todayApproved'], '… and not for se1');

    // Out-of-band: the order's executive link cleared (what fk_orders_exec ON DELETE SET NULL does if an executive row
    // is hard-deleted). The creator still gets the credit; order-detail access is NOT widened by that.
    Database::run('UPDATE orders SET sales_executive_id = NULL WHERE id = :id', ['id' => $mine]);
    assertSame($before1, summary('se1')['todayApproved'], "se1 still credited when the order's executive link is NULL");
    assertSame(404, http('se1', 'GET', "/orders/$mine")[0], 'order detail stays governed by the existing scope (not broadened)');
    Database::run('UPDATE orders SET sales_executive_id = :e WHERE id = :id', ['e' => SE1, 'id' => $mine]);
    Database::run('UPDATE retailers SET sales_executive_id = :e WHERE id = :r', ['e' => SE1, 'r' => R1]);
});

check('13. other tenant: an executive of tenant 2 placing orders is never counted for tenant 1, and vice versa', function () use ($todayAt) {
    $a = summary('se1')['todayApproved'];
    $b = summary('seT2')['todayApproved'];
    $t2 = place('seT2', R_T2, 17); $todayAt($t2); move('admin2', $t2, 'APPROVED');
    assertSame($a, summary('se1')['todayApproved'], 'tenant 1 unchanged');
    assertSame($b['orders'] + 1, summary('seT2')['todayApproved']['orders'], 'tenant 2 counts its own');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
