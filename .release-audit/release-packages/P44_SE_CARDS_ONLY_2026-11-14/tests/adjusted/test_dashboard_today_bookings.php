<?php declare(strict_types=1);

/**
 * Admin dashboard — "Today's Bookings" / "Today's Booking Amount" (P32, 2026-10-24) and their drill-down,
 * GET /orders?bookedOn=<IST date>&bookedBy=SALES_EXECUTIVE.
 *
 * Rule: every order of the caller's company BOOKED BY A SALESPERSON (source = SALES_EXECUTIVE and created by a
 * SALES_EXECUTIVE user — any salesperson, even one later deactivated or deleted; admin- and retailer-created orders
 * excluded) whose order_date (the creation instant, UTC) falls on today's Asia/Kolkata business day, in EVERY status
 * (cancelled and rejected included), counted once at its saved total_amount. SUPER_ADMIN only; null for every other
 * role. GET /orders?bookedOn=<date>&bookedBy=SALES_EXECUTIVE must return exactly the same orders, and its meta.total /
 * meta.totalAmount must equal the cards across all pages.
 *
 * Real HTTP through test_dashboard_today_bookings_router.php (routes as in src/routes.php). "Booked at" instants are
 * set by moving a test order's order_date; the dashboard clock is pinned with X-Test-Now only for the midnight checks.
 * Build once (P32_DB_PORT, default 3325):
 *   CREATE DATABASE sadms_p32_today_bookings_test; mysqldump --no-data sadms_dashboard_today_test | mysql … that db
 *
 * Run: php test_dashboard_today_bookings.php
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('P32_DB_PORT') ?: '3325'));
putenv('DB_NAME=sadms_p32_today_bookings_test');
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
function assertMoney(float $e, float $a, string $c): void { if (abs($e - $a) > 0.004) { throw new \RuntimeException("$c: expected $e, got $a"); } }

const PORT = 8987;
const T = 'aaaaaaaa-0000-0000-0000-0000000000e1';
const ADMIN = 'a1000000-0000-0000-0000-0000000000e1';
const SE1_USER = 'a1000000-0000-0000-0000-0000000000e2';
const SE2_USER = 'a1000000-0000-0000-0000-0000000000e3';
const RET_USER = 'a1000000-0000-0000-0000-0000000000e4';
const SE1 = 'c1000000-0000-0000-0000-0000000000e2';
const SE2 = 'c1000000-0000-0000-0000-0000000000e3';
const R1 = 'd1000000-0000-0000-0000-0000000000e1';   // SE1's shop, with its own retailer login
const R2 = 'd1000000-0000-0000-0000-0000000000e2';   // SE2's shop
const UNIT = 'e1000000-0000-0000-0000-0000000000e1';
const TAX0 = 'e1000000-0000-0000-0000-0000000000e2';
const TAX5 = 'e1000000-0000-0000-0000-0000000000e4';
const P_PLAIN = 'e1000000-0000-0000-0000-0000000000e3';  // ₹100, 0% GST
const P_GST = 'e1000000-0000-0000-0000-0000000000e5';    // ₹33.33, 5% GST (paise + tax + round-off in the saved total)
const T2 = 'bbbbbbbb-0000-0000-0000-0000000000e1';
const ADMIN2 = 'a2000000-0000-0000-0000-0000000000e1';
const SE_T2_USER = 'a2000000-0000-0000-0000-0000000000e2';
const SE_T2 = 'c2000000-0000-0000-0000-0000000000e2';
const R_T2 = 'd2000000-0000-0000-0000-0000000000e1';
const UNIT2 = 'e2000000-0000-0000-0000-0000000000e1';
const TAX2 = 'e2000000-0000-0000-0000-0000000000e2';
const P_T2 = 'e2000000-0000-0000-0000-0000000000e3';

// --- the scenario must be the LIVE one ----------------------------------------------------------------------------------
$routes = file_get_contents(__DIR__ . '/src/routes.php');
foreach (["\$router->get('/dashboard/summary', [\$dashboard, 'summary'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);",
          "\$orderReaders = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER'];",
          "\$router->get('/orders', [\$orders, 'index'], \$orderReaders);",
          "\$router->patch('/sales-executives/{id}', [\$executives, 'update'], ['SUPER_ADMIN']);",
          "\$router->delete('/sales-executives/{id}', [\$executives, 'destroy'], ['SUPER_ADMIN']);"] as $line) {
    if (!str_contains($routes, $line)) {
        fwrite(STDERR, "src/routes.php no longer contains: $line — update this test's router first.\n");
        exit(2);
    }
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

foreach ([[T, 'Bookings Tenant', 'p32-bookings', UNIT], [T2, 'Other Tenant', 'p32-bookings-2', UNIT2]] as [$t, $name, $slug, $unit]) {
    Database::insert('tenants', ['id' => $t, 'name' => $name, 'slug' => $slug, 'state_code' => '27', 'is_active' => 1]);
    Database::insert('units', ['id' => $unit, 'tenant_id' => $t, 'code' => 'PCS', 'name' => 'Piece', 'decimal_places' => 0]);
}
Database::insert('tax_rates', ['id' => TAX0, 'tenant_id' => T, 'name' => 'GST 0', 'rate' => '0.00']);
Database::insert('tax_rates', ['id' => TAX5, 'tenant_id' => T, 'name' => 'GST 5', 'rate' => '5.00']);
Database::insert('tax_rates', ['id' => TAX2, 'tenant_id' => T2, 'name' => 'GST 0', 'rate' => '0.00']);
foreach ([[P_PLAIN, T, UNIT, TAX0, '100.00'], [P_GST, T, UNIT, TAX5, '33.33'], [P_T2, T2, UNIT2, TAX2, '100.00']] as [$id, $t, $unit, $tax, $price]) {
    Database::insert('products', ['id' => $id, 'tenant_id' => $t, 'sku' => 'BK-' . substr($id, -4), 'name' => 'Product ' . substr($id, -2), 'hsn_code' => '0902',
        'unit_id' => $unit, 'tax_rate_id' => $tax, 'mrp' => $price, 'distributor_price' => $price, 'retailer_price' => $price,
        'purchase_price' => $price, 'weight_kg' => '1.000', 'min_order_qty' => '1.000', 'stock_qty' => '100000.000', 'is_active' => 1]);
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
$server = proc_open(['php', '-S', '127.0.0.1:' . PORT, __DIR__ . '/test_dashboard_today_bookings_router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($server): void { proc_terminate($server); });
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100_000); }

const WHO = [
    'admin' => ['SUPER_ADMIN', ADMIN, T, null, null], 'se1' => ['SALES_EXECUTIVE', SE1_USER, T, SE1, null],
    'se2' => ['SALES_EXECUTIVE', SE2_USER, T, SE2, null], 'ret' => ['RETAILER', RET_USER, T, null, R1],
    'admin2' => ['SUPER_ADMIN', ADMIN2, T2, null, null], 'seT2' => ['SALES_EXECUTIVE', SE_T2_USER, T2, SE_T2, null],
];
function http(string $who, string $method, string $path, ?array $body = null, ?string $now = null): array
{
    [$role, $user, $tenant, $se, $retailer] = WHO[$who];
    $headers = ["X-Test-Role: $role", "X-Test-User: $user", "X-Test-Tenant: $tenant", 'Content-Type: application/json'];
    if ($se !== null) $headers[] = "X-Test-SE: $se";
    if ($retailer !== null) $headers[] = "X-Test-Retailer: $retailer";
    if ($now !== null) $headers[] = "X-Test-Now: $now";
    $ch = curl_init('http://127.0.0.1:' . PORT . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
    $raw = (string) curl_exec($ch);

    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true)];
}
/** @param array<int,array{0:string,1:int}> $lines product id, quantity */
function place(string $who, string $retailer, array $lines): string
{
    $items = array_map(static fn (array $l): array => ['productId' => $l[0], 'quantity' => (string) $l[1]], $lines);
    [$c, $j] = http($who, 'POST', '/orders', ['retailerId' => $retailer, 'items' => $items]);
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
function summary(string $who, ?string $now = null): array
{
    [$c, $j] = http($who, 'GET', '/dashboard/summary', null, $now);
    if ($c !== 200) throw new \RuntimeException("summary as $who: HTTP $c " . json_encode($j));
    return $j['data'];
}
/** The figure the cards must show: COUNT and SUM(total_amount) of exactly these orders as stored. */
function stored(string ...$ids): array
{
    if ($ids === []) return ['orders' => 0, 'value' => 0.0];
    $row = Database::selectOne('SELECT COUNT(*) AS n, COALESCE(SUM(total_amount),0) AS v FROM orders WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
    return ['orders' => (int) $row['n'], 'value' => (float) $row['v']];
}
function bookedAt(string $id, DateTimeImmutable $utc): void
{
    $at = $utc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    Database::run('UPDATE orders SET order_date = :d, created_at = :c WHERE id = :id', ['d' => $at, 'c' => $at, 'id' => $id]);
}
/** Every page of GET /orders?bookedOn=…&bookedBy=SALES_EXECUTIVE (the cards' drill-down): [meta of page 1, ids, row sum, rows]. */
function listAll(string $who, string $date, int $perPage = 100, string $extra = '&bookedBy=SALES_EXECUTIVE'): array
{
    $ids = []; $sum = 0.0; $first = null; $rows = [];
    for ($page = 1; ; $page++) {
        [$c, $j] = http($who, 'GET', "/orders?bookedOn=$date&perPage=$perPage&page=$page$extra");
        if ($c !== 200) throw new \RuntimeException("list as $who: HTTP $c " . json_encode($j));
        $first ??= $j['meta'];
        foreach ($j['data'] as $row) { $ids[] = $row['id']; $sum += (float) $row['totalAmount']; $rows[$row['id']] = $row; }
        if ($page >= max(1, $j['meta']['totalPages'])) break;
    }
    return [$first, $ids, $sum, $rows];
}
function expectCards(array $expected, string $context, ?string $now = null): array
{
    $got = summary('admin', $now)['todayBookings'];
    assertSame($expected['orders'], $got['orders'] ?? null, "$context — Today's Bookings");
    assertMoney($expected['value'], (float) $got['value'], "$context — Today's Booking Amount");
    return $got;
}
/** The cards and their drill-down must agree: same count, same amount, and the list's rows are exactly $ids. */
function expectCardEqualsList(array $ids, string $context, ?string $now = null): void
{
    $card = expectCards(stored(...$ids), $context, $now);
    foreach ([100, 2] as $perPage) {
        [$meta, $listed, $rowSum] = listAll('admin', $card['date'], $perPage);
        assertSame($card['orders'], $meta['total'], "$context — list meta.total (perPage $perPage)");
        assertMoney((float) $card['value'], (float) $meta['totalAmount'], "$context — list meta.totalAmount (perPage $perPage)");
        assertMoney((float) $card['value'], $rowSum, "$context — sum of every listed row (perPage $perPage)");
        $a = $listed; sort($a); $b = $ids; sort($b);
        assertSame($b, $a, "$context — listed order ids (perPage $perPage, each once)");
    }
}
function Clock_range(): array { return \App\Support\Clock::businessDayRangeUtc((new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d')); }
function idsIn(array $ids): string { return implode(',', array_fill(0, count($ids), '?')); }

$ist = new DateTimeZone('Asia/Kolkata');
$todayIst = (new DateTimeImmutable('now', $ist))->format('Y-m-d');
$istStart = new DateTimeImmutable($todayIst . ' 00:00:00', $ist);
// "Booked now" orders are moved to 11:00 IST today, so the run does not depend on what time of day it executes.
// P43: each fixture order gets its own millisecond. Identical instants make the unchanged list's ORDER BY order_date tie, and
// MySQL 9 (local rig) then pages ties unstably (sums differ run to run, in the unmodified baseline too). Production has ms precision.
$tick = 0;
$todayAt = static function (string $id) use ($istStart, &$tick) { bookedAt($id, $istStart->modify('+11 hours')->modify('+' . (++$tick * 7) . ' milliseconds')); };
$booked = [];      // salesperson bookings today: what the cards must count
$notBooked = [];   // today's orders that are NOT salesperson bookings

check('1. no bookings -> 0 and 0.00, for today\'s IST date; the drill-down is empty with totals 0', function () use ($todayIst) {
    $card = expectCards(stored(), 'empty');
    assertSame($todayIst, $card['date'], 'card date = IST business date');
    [$meta, $ids] = listAll('admin', $todayIst);
    assertSame(0, $meta['total'], 'list total'); assertSame(0.0, (float) $meta['totalAmount'], 'list amount'); assertSame([], $ids, 'rows');
});

check('2. salesperson-created orders in all eight statuses from two salespeople, multi-item, GST: each counted once at its saved total', function () use (&$booked, $todayAt) {
    $multi = place('se1', R1, [[P_PLAIN, 3], [P_GST, 7]]);                 // 2 lines, 5% GST on one of them
    $pending = place('se2', R2, [[P_PLAIN, 1]]);
    $approved = place('se1', R1, [[P_GST, 1]]); move('admin', $approved, 'APPROVED');
    $packed = place('se2', R2, [[P_PLAIN, 2], [P_GST, 2]]); move('admin', $packed, 'APPROVED', 'PACKED');
    $dispatched = place('se1', R1, [[P_PLAIN, 4]]); move('admin', $dispatched, 'APPROVED', 'PACKED', 'DISPATCHED');
    $ofd = place('se2', R2, [[P_GST, 5]]); move('admin', $ofd, 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY');
    $delivered = place('se1', R1, [[P_PLAIN, 1], [P_GST, 1]]); move('admin', $delivered, 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED');
    $cancelled = place('se1', R1, [[P_PLAIN, 6]]); move('se1', $cancelled, 'CANCELLED');
    $cancelledLate = place('se2', R2, [[P_GST, 3]]); move('admin', $cancelledLate, 'APPROVED', 'CANCELLED');
    $rejected = place('se2', R2, [[P_PLAIN, 8]]); move('admin', $rejected, 'REJECTED');
    $booked = [$multi, $pending, $approved, $packed, $dispatched, $ofd, $delivered, $cancelled, $cancelledLate, $rejected];
    foreach ($booked as $id) { $todayAt($id); }

    $statuses = array_column(Database::select('SELECT DISTINCT status FROM orders WHERE id IN (' . idsIn($booked) . ')', $booked), 'status');
    sort($statuses);   // status is an ENUM: ORDER BY would sort by enum position
    assertSame(['APPROVED', 'CANCELLED', 'DELIVERED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'PACKED', 'PENDING', 'REJECTED'], $statuses, 'all eight statuses present');
    assertSame(10, (int) Database::scalar("SELECT COUNT(*) FROM orders WHERE source = 'SALES_EXECUTIVE' AND placed_by_user_id IN (?, ?) AND id IN (" . idsIn($booked) . ')', [SE1_USER, SE2_USER, ...$booked]),
        'recorded as source SALES_EXECUTIVE, placed by the executive users');
    assertSame(2, (int) Database::scalar('SELECT COUNT(*) FROM order_items WHERE order_id = ?', [$multi]), 'multi-item order has 2 lines');
    // The saved grand total is the order's own figure after discount, GST and round-off (prices are tax-inclusive here:
    // taxable + GST + cess + round-off), which is what the cards and the list sum — never recomputed from prices.
    $m = Database::selectOne('SELECT taxable_amount, cgst_amount + sgst_amount + igst_amount + cess_amount AS tax, round_off, total_amount FROM orders WHERE id = ?', [$multi]);
    if ((float) $m['tax'] <= 0) throw new \RuntimeException('expected GST on the multi-item order');
    assertMoney((float) $m['taxable_amount'] + (float) $m['tax'] + (float) $m['round_off'], (float) $m['total_amount'], 'stored total = taxable + tax + round-off');
    expectCardEqualsList($booked, 'ten salesperson bookings in eight statuses');
});

check('3. admin-created and retailer-created orders are excluded, in every status — even for a salesperson\'s shop (assigned executive is not the booker)', function () use (&$booked, &$notBooked, $todayAt) {
    $a1 = place('admin', R1, [[P_PLAIN, 2]]);
    $a2 = place('admin', R2, [[P_GST, 3]]); move('admin', $a2, 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED');
    $a3 = place('admin', R1, [[P_PLAIN, 1]]); move('admin', $a3, 'REJECTED');
    $r1 = place('ret', R1, [[P_PLAIN, 5]]);
    $r2 = place('ret', R1, [[P_GST, 1]]); move('admin', $r2, 'APPROVED', 'CANCELLED');
    $notBooked = [$a1, $a2, $a3, $r1, $r2];
    foreach ($notBooked as $id) { $todayAt($id); }
    assertSame(3, (int) Database::scalar("SELECT COUNT(*) FROM orders WHERE source = 'ADMIN' AND id IN (" . idsIn($notBooked) . ')', $notBooked), 'admin source');
    assertSame(2, (int) Database::scalar("SELECT COUNT(*) FROM orders WHERE source = 'RETAILER_DIRECT' AND id IN (" . idsIn($notBooked) . ')', $notBooked), 'retailer source');
    assertSame(5, (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE sales_executive_id IS NOT NULL AND id IN (' . idsIn($notBooked) . ')', $notBooked),
        'all five carry the shop\'s assigned executive — which must not make them salesperson bookings');
    expectCardEqualsList($booked, 'with admin- and retailer-created noise');
    // Without bookedBy the same day lists everything (the filter is what narrows it).
    [$meta] = listAll('admin', summary('admin')['todayBookings']['date'], 100, '');
    assertSame(count($booked) + count($notBooked), $meta['total'], 'bookedOn alone = every order of the day');
});

check('4. the list names the salesperson who booked each order (creator), even when the assigned executive differs', function () use (&$booked) {
    Database::run('UPDATE orders SET sales_executive_id = :e WHERE id = :id', ['e' => SE2, 'id' => $booked[0]]);   // reassigned
    [, , , $rows] = listAll('admin', summary('admin')['todayBookings']['date']);
    assertSame('SALES_EXECUTIVE e2', $rows[$booked[0]]['placedBy']['name'], 'booker of a reassigned order');
    assertSame(SE1_USER, $rows[$booked[0]]['placedBy']['id'], 'booker id');
    Database::run('UPDATE orders SET sales_executive_id = NULL WHERE id = :id', ['id' => $booked[1]]);              // link cleared (FK SET NULL)
    expectCardEqualsList($booked, 'after reassigning one order and clearing another\'s executive');
    Database::run('UPDATE orders SET sales_executive_id = :e WHERE id = :id', ['e' => SE1, 'id' => $booked[0]]);
    Database::run('UPDATE orders SET sales_executive_id = :e WHERE id = :id', ['e' => SE2, 'id' => $booked[1]]);
});

check('5. a salesperson DEACTIVATED through the app (PATCH /sales-executives/{id} isActive=false: profile inactive, login suspended) keeps their bookings', function () use (&$booked) {
    [$c, $j] = http('admin', 'PATCH', '/sales-executives/' . SE2, ['isActive' => false]);
    assertSame(200, $c, 'deactivate via the app: ' . json_encode($j));
    assertSame('0|SUSPENDED', Database::scalar("SELECT CONCAT(se.is_active, '|', u.status) FROM sales_executives se JOIN users u ON u.id = se.user_id WHERE se.id = ?", [SE2]), 'what the app wrote');
    expectCardEqualsList($booked, 'SE2 deactivated through the app');
    [$c] = http('admin', 'PATCH', '/sales-executives/' . SE2, ['isActive' => true]);
    assertSame(200, $c, 'reactivate via the app (so later checks can keep using SE2)');
});

check('6. both recorded facts are required: source SALES_EXECUTIVE with a non-salesperson creator (DB default / legacy row) is not a booking, nor is an executive-created row marked ADMIN', function () use (&$booked, &$notBooked, $todayAt) {
    $forgedAdmin = place('admin', R1, [[P_PLAIN, 7]]); $todayAt($forgedAdmin);
    Database::run("UPDATE orders SET source = 'SALES_EXECUTIVE' WHERE id = ?", [$forgedAdmin]);
    $forgedSe = place('se1', R1, [[P_PLAIN, 7]]); $todayAt($forgedSe);
    Database::run("UPDATE orders SET source = 'ADMIN' WHERE id = ?", [$forgedSe]);
    array_push($notBooked, $forgedAdmin, $forgedSe);
    expectCardEqualsList($booked, 'with inconsistent source/creator rows');
});

check('7. invoices (raised at dispatch) and payments do not repeat an order; card = list', function () use (&$booked) {
    assertSame(3, (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id IN (' . idsIn($booked) . ')', $booked), 'three invoices');
    Database::insert('payments', ['id' => 'f1000000-0000-0000-0000-0000000000e1', 'tenant_id' => T, 'order_id' => $booked[6], 'retailer_id' => R1, 'amount' => '10.00', 'method' => 'CASH']);
    Database::insert('payments', ['id' => 'f1000000-0000-0000-0000-0000000000e2', 'tenant_id' => T, 'order_id' => $booked[6], 'retailer_id' => R1, 'amount' => '5.00', 'method' => 'UPI']);
    expectCardEqualsList($booked, 'with invoices and two payments');
});

check('8. an order changing status stays included while its booking date is today (pending -> dispatched; approved -> cancelled)', function () use (&$booked) {
    move('admin', $booked[1], 'APPROVED', 'PACKED', 'DISPATCHED');
    expectCardEqualsList($booked, 'after pending order moved to dispatched');
    move('admin', $booked[2], 'CANCELLED');
    expectCardEqualsList($booked, 'after approved order cancelled');
});

check('9. booked by a salesperson yesterday (12:00 IST) and approved/delivered today -> not a booking today', function () use (&$booked, $istStart) {
    $old = place('se1', R1, [[P_PLAIN, 9]]); bookedAt($old, $istStart->modify('-12 hours'));
    move('admin', $old, 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED');
    expectCardEqualsList($booked, 'with yesterday order approved today');
});

check('10. IST midnight: 23:59:59.999 yesterday excluded, 00:00:00.000 and 23:59:59.999 today included, 00:00 tomorrow excluded', function () use (&$booked, $istStart) {
    $before = place('se1', R1, [[P_PLAIN, 1]]); bookedAt($before, $istStart->modify('-1 millisecond'));
    $atStart = place('se2', R2, [[P_GST, 1]]); bookedAt($atStart, $istStart);
    $early = place('se1', R1, [[P_PLAIN, 2]]); bookedAt($early, $istStart->modify('+5 hours 29 minutes'));   // 23:59 UTC the previous date
    $atEnd = place('se2', R2, [[P_PLAIN, 1]]); bookedAt($atEnd, $istStart->modify('+1 day -1 millisecond'));
    $tomorrow = place('se1', R1, [[P_PLAIN, 1]]); bookedAt($tomorrow, $istStart->modify('+1 day'));
    array_push($booked, $atStart, $early, $atEnd);
    expectCardEqualsList($booked, 'IST boundaries');
});

check('11. pinned clock at 23:59:59.900 and 00:00:00.000 IST: the card switches day exactly at IST midnight, list agrees', function () {
    $d = new DateTimeImmutable('2026-03-31 00:00:00', new DateTimeZone('Asia/Kolkata'));
    $x = place('se1', R1, [[P_PLAIN, 2]]); bookedAt($x, $d->modify('+23 hours 59 minutes 59 seconds'));   // 31 Mar 23:59:59 IST
    $y = place('se2', R2, [[P_GST, 4]]); bookedAt($y, $d->modify('+1 day'));                               // 1 Apr 00:00:00 IST
    $z = place('se1', R1, [[P_PLAIN, 1]]); bookedAt($z, $d->modify('+18 hours 30 minutes'));              // 31 Mar 18:30 IST = 13:00 UTC
    $adm = place('admin', R1, [[P_PLAIN, 1]]); bookedAt($adm, $d->modify('+12 hours'));                   // admin, 31 Mar: excluded
    $late = $d->modify('+23 hours 59 minutes 59 seconds 900 milliseconds')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.vP');
    $card = summary('admin', $late)['todayBookings'];
    assertSame('2026-03-31', $card['date'], 'date at 23:59:59.900 IST');
    expectCardEqualsList([$x, $z], '31 Mar (pinned 23:59:59.900 IST)', $late);
    $midnight = $d->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.vP');
    assertSame('2026-04-01', summary('admin', $midnight)['todayBookings']['date'], 'date at 00:00 IST');
    expectCardEqualsList([$y], '1 Apr (pinned 00:00 IST)', $midnight);
});

check('12. company isolation: another company\'s salesperson bookings today never count; its admin sees only its own', function () use (&$booked, $todayAt) {
    $t2 = place('seT2', R_T2, [[P_T2, 5]]); $todayAt($t2);
    $t2admin = place('admin2', R_T2, [[P_T2, 1]]); $todayAt($t2admin);
    expectCardEqualsList($booked, 'tenant 1 unchanged');
    $other = summary('admin2')['todayBookings'];
    assertSame(1, $other['orders'], 'tenant 2 count (its admin-created order excluded)'); assertMoney(stored($t2)['value'], (float) $other['value'], 'tenant 2 value');
    [$meta] = listAll('admin2', $other['date']);
    assertSame(1, $meta['total'], 'tenant 2 list');
});

check('13. permissions: todayBookings is null for executives; RETAILER cannot read the summary; executive list stays scoped', function () use (&$booked, $todayIst) {
    // P43: an executive now gets ONLY their own bookings under the same key (see test_dashboard_se_bookings.php); never the company total.
    $se1Own = (int) Database::scalar("SELECT COUNT(*) FROM orders WHERE tenant_id = ? AND placed_by_user_id = ? AND source = 'SALES_EXECUTIVE' AND deleted_at IS NULL AND order_date >= ? AND order_date < ?", [T, SE1_USER, ...Clock_range()]);
    assertSame($se1Own, summary('se1')['todayBookings']['orders'], 'se1 sees only their own bookings, not the company total');
    $t2Own = (int) Database::scalar("SELECT COUNT(*) FROM orders WHERE tenant_id = ? AND placed_by_user_id = ? AND source = 'SALES_EXECUTIVE' AND deleted_at IS NULL AND order_date >= ? AND order_date < ?", [T2, SE_T2_USER, ...Clock_range()]);
    assertSame($t2Own, summary('seT2')['todayBookings']['orders'], 'seT2 sees only their own (none of this company\'s)');
    assertSame(403, http('ret', 'GET', '/dashboard/summary')[0], 'retailer refused');
    [$meta, $ids] = listAll('se1', $todayIst);
    $own = (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE id IN (' . idsIn($booked) . ') AND sales_executive_id = ?', [...$booked, SE1]);
    assertSame($own, $meta['total'], 'se1 list only its own book (existing scope)');
    assertSame($own, count($ids), 'se1 rows');
});

check('14. soft-deleted orders are excluded from both the card and the list', function () use (&$booked, $todayAt) {
    $gone = place('se1', R1, [[P_PLAIN, 1]]); $todayAt($gone);
    Database::run('UPDATE orders SET deleted_at = UTC_TIMESTAMP() WHERE id = ?', [$gone]);
    expectCardEqualsList($booked, 'with a soft-deleted booking');
});

check('15. invalid bookedOn / bookedBy are refused (422), never silently ignored', function () {
    foreach (['2026-02-30', '24-10-2026', 'today', '2026-10-24%20OR%201'] as $bad) {
        assertSame(422, http('admin', 'GET', "/orders?bookedOn=$bad")[0], "bookedOn=$bad");
    }
    foreach (['ADMIN', 'sales_executive', 'RETAILER_DIRECT', ''] as $bad) {
        assertSame(422, http('admin', 'GET', "/orders?bookedBy=$bad")[0], "bookedBy=$bad");
    }
});

check('16. existing figures unchanged: today.ordersReceived still counts every order of the day; Today\'s sales rule unchanged; todayApproved null for admin', function () use (&$booked, &$notBooked, $istStart) {
    $s = summary('admin');
    [$a, $b] = [$istStart->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $istStart->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
    $all = (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE tenant_id = ? AND deleted_at IS NULL AND order_date >= ? AND order_date < ?', [T, $a, $b]);
    assertSame(count($booked) + count($notBooked), $all, 'fixture: every order of the day');
    assertSame($all, $s['today']['ordersReceived'], 'today.ordersReceived = all orders of the day (unchanged, any creator)');
    $fulfilled = Database::selectOne("SELECT COUNT(*) AS n, COALESCE(SUM(total_amount),0) AS v FROM orders WHERE tenant_id = ? AND deleted_at IS NULL AND order_date >= ? AND order_date < ?
        AND status IN ('APPROVED','PACKED','DISPATCHED','OUT_FOR_DELIVERY','DELIVERED')", [T, $a, $b]);
    assertSame((int) $fulfilled['n'], $s['today']['ordersBilled'], "Today's sales: approved-or-later only, any creator (unchanged rule)");
    assertMoney((float) $fulfilled['v'], (float) $s['today']['sales'], "Today's sales value (unchanged rule)");
    assertSame(null, $s['todayApproved'], 'admin todayApproved');
    foreach (['today', 'month', 'lifetime', 'orderStatus', 'approvedPurchaseOrders', 'retailers', 'products', 'salesExecutives', 'momChange', 'previousMonth'] as $k) {
        assertSame(true, array_key_exists($k, $s), "summary key $k");
    }
});

check('17. the list without bookedOn/bookedBy is unchanged in shape (page/perPage/total/totalPages) and still lists every order', function () {
    [$c, $j] = http('admin', 'GET', '/orders?perPage=5');
    assertSame(200, $c, 'HTTP');
    foreach (['page', 'perPage', 'total', 'totalPages'] as $k) assertSame(true, array_key_exists($k, $j['meta']), "meta.$k");
    assertSame((int) Database::scalar('SELECT COUNT(*) FROM orders WHERE tenant_id = ? AND deleted_at IS NULL', [T]), $j['meta']['total'], 'all tenant orders');
});

check('18. a salesperson DELETED through the app (DELETE /sales-executives/{id} — the only deletion the app offers: soft delete of the profile and the login) keeps every booking; a hard delete of the login is refused by the database', function () use (&$booked) {
    $before = summary('admin')['todayBookings'];
    $mine = (int) Database::scalar("SELECT COUNT(*) FROM orders WHERE placed_by_user_id = ? AND deleted_at IS NULL", [SE2_USER]);
    if ($mine === 0) throw new \RuntimeException('fixture: SE2 must have bookings');
    [$c, $j] = http('admin', 'DELETE', '/sales-executives/' . SE2);
    assertSame(204, $c, 'delete via the app: ' . json_encode($j));
    $row = Database::selectOne("SELECT se.deleted_at IS NOT NULL AS se_del, se.is_active, u.deleted_at IS NOT NULL AS u_del, u.status, u.role
        FROM sales_executives se JOIN users u ON u.id = se.user_id WHERE se.id = ?", [SE2]);
    assertSame([1, 0, 1, 'SUSPENDED', 'SALES_EXECUTIVE'], [(int) $row['se_del'], (int) $row['is_active'], (int) $row['u_del'], $row['status'], $row['role']],
        'soft delete: profile and login marked deleted, role unchanged, rows kept');
    assertSame($mine, (int) Database::scalar("SELECT COUNT(*) FROM orders WHERE placed_by_user_id = ? AND deleted_at IS NULL", [SE2_USER]), 'their orders are untouched');
    assertSame($before, summary('admin')['todayBookings'], 'cards unchanged by the deletion');
    expectCardEqualsList($booked, 'SE2 deleted through the app');
    $rule = Database::scalar("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_orders_placedby'");
    assertSame('RESTRICT', $rule, 'fk_orders_placedby delete rule');
    $refused = false;
    try { Database::run('DELETE FROM users WHERE id = ?', [SE2_USER]); } catch (\PDOException $e) { $refused = str_contains($e->getMessage(), '1451'); }
    assertSame(true, $refused, 'hard DELETE of a login that created orders is refused (FK error 1451)');
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM users WHERE id = ?', [SE2_USER]), 'login row still there');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
