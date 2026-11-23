<?php declare(strict_types=1);

/**
 * P43 — Sales Executive dashboard: "Today's Bookings" / "Today's Booking Amount" (the executive's OWN bookings).
 *
 * Same rule as the Admin cards (P32): source SALES_EXECUTIVE + creator a SALES_EXECUTIVE user of the company, order_date
 * in today's Asia/Kolkata day, every status, one row per order at its saved total_amount — plus placed_by_user_id = the
 * signed-in executive. Real HTTP through test_dashboard_se_bookings_router.php. Run: php test_dashboard_se_bookings.php
 * (database sadms_p43_se_bookings_test = the P37 production structure, no data; P43_DB_PORT, default 3306).
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('P43_DB_PORT') ?: '3306'));
putenv('DB_NAME=sadms_p43_se_bookings_test');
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

const PORT = 8943;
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

foreach ([[T, 'Bookings Tenant', 'p43-bookings', UNIT], [T2, 'Other Tenant', 'p43-bookings-2', UNIT2]] as [$t, $name, $slug, $unit]) {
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
$server = proc_open(['php', '-S', '127.0.0.1:' . PORT, __DIR__ . '/test_dashboard_se_bookings_router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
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
function idsIn(array $ids): string { return implode(',', array_fill(0, count($ids), '?')); }

function placeKey(string $who, string $retailer, array $lines, string $key): array
{
    $items = array_map(static fn (array $l): array => ['productId' => $l[0], 'quantity' => (string) $l[1]], $lines);
    return http($who, 'POST', '/orders', ['retailerId' => $retailer, 'items' => $items, 'submissionKey' => $key]);
}
function card(string $who, ?string $now = null): array { return summary($who, $now)['todayBookings']; }
function expectOwn(string $who, array $ids, string $context, ?string $now = null): array
{
    $got = card($who, $now);
    $exp = stored(...$ids);
    assertSame($exp['orders'], $got['orders'], "$context — $who Today's Bookings");
    assertMoney($exp['value'], (float) $got['value'], "$context — $who Today's Booking Amount");
    return $got;
}

$ist = new DateTimeZone('Asia/Kolkata');
$todayIst = (new DateTimeImmutable('now', $ist))->format('Y-m-d');
$istStart = new DateTimeImmutable($todayIst . ' 00:00:00', $ist);
$todayAt = static fn (string $id) => bookedAt($id, $istStart->modify('+11 hours'));
$mine1 = []; $mine2 = [];

check('1. no orders -> 0 and 0.00 with today\'s IST date, for every executive', function () use ($todayIst) {
    foreach (['se1', 'se2', 'seT2'] as $w) {
        $c = card($w);
        assertSame(0, $c['orders'], "$w count"); assertSame(0.0, (float) $c['value'], "$w value"); assertSame($todayIst, $c['date'], "$w date");
    }
});

check('2. two executives in one company see only their own bookings; all eight statuses (cancelled and rejected included) count once at the saved total', function () use (&$mine1, &$mine2, $todayAt) {
    $a = place('se1', R1, [[P_PLAIN, 3], [P_GST, 7]]);
    $b = place('se1', R1, [[P_GST, 1]]); move('admin', $b, 'APPROVED');
    $c = place('se1', R1, [[P_PLAIN, 4]]); move('admin', $c, 'APPROVED', 'PACKED', 'DISPATCHED');
    $d = place('se1', R1, [[P_PLAIN, 1], [P_GST, 1]]); move('admin', $d, 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED');
    $e = place('se1', R1, [[P_PLAIN, 6]]); move('se1', $e, 'CANCELLED');
    $f = place('se1', R1, [[P_PLAIN, 8]]); move('admin', $f, 'REJECTED');
    $g = place('se2', R2, [[P_PLAIN, 1]]);
    $h = place('se2', R2, [[P_PLAIN, 2], [P_GST, 2]]); move('admin', $h, 'APPROVED', 'PACKED');
    $i = place('se2', R2, [[P_GST, 5]]); move('admin', $i, 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY');
    $j = place('se2', R2, [[P_GST, 3]]); move('admin', $j, 'APPROVED', 'CANCELLED');
    $mine1 = [$a, $b, $c, $d, $e, $f]; $mine2 = [$g, $h, $i, $j];
    foreach (array_merge($mine1, $mine2) as $id) { $todayAt($id); }
    $s1 = array_unique(array_column(Database::select('SELECT status FROM orders WHERE id IN (' . idsIn($mine1) . ')', $mine1), 'status'));
    assertSame(6, count($s1), 'six different statuses for SE1');
    expectOwn('se1', $mine1, 'two executives'); expectOwn('se2', $mine2, 'two executives');
    // the executives' figures add up to the Admin cards (one rule, partitioned by booker)
    $adm = card('admin');
    assertSame(count($mine1) + count($mine2), $adm['orders'], 'admin count = se1 + se2');
    assertMoney(stored(...$mine1)['value'] + stored(...$mine2)['value'], (float) $adm['value'], 'admin amount = se1 + se2');
    if (stored(...$mine1)['value'] <= 0 || (float) Database::scalar('SELECT SUM(cgst_amount+sgst_amount+igst_amount) FROM orders WHERE id = ?', [$a]) <= 0) throw new \RuntimeException('fixture: GST/amount expected');
});

check('3. admin- and retailer-created orders for the executive\'s own shop are not theirs; neither is a retailer merely assigned to them', function () use (&$mine1, &$mine2, $todayAt) {
    $x1 = place('admin', R1, [[P_PLAIN, 2]]); $x2 = place('ret', R1, [[P_PLAIN, 5]]); $x3 = place('admin', R2, [[P_GST, 3]]);
    foreach ([$x1, $x2, $x3] as $id) { $todayAt($id); }
    assertSame(3, (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE sales_executive_id IS NOT NULL AND id IN (' . idsIn([$x1, $x2, $x3]) . ')', [$x1, $x2, $x3]), 'fixture: noise orders carry the shop\'s executive');
    expectOwn('se1', $mine1, 'with admin/retailer noise'); expectOwn('se2', $mine2, 'with admin/retailer noise');
});

check('4. ownership is the recorded creator: moving an order\'s sales_executive_id / clearing it does not move it between executives', function () use (&$mine1, &$mine2) {
    Database::run('UPDATE orders SET sales_executive_id = ? WHERE id = ?', [SE1, $mine2[0]]);   // SE2's order now "assigned" to SE1
    Database::run('UPDATE orders SET sales_executive_id = NULL WHERE id = ?', [$mine1[0]]);
    Database::run('UPDATE retailers SET sales_executive_id = ? WHERE id = ?', [SE1, R2]);       // SE2's shop reassigned to SE1
    expectOwn('se1', $mine1, 'after reassignment'); expectOwn('se2', $mine2, 'after reassignment');
    Database::run('UPDATE orders SET sales_executive_id = ? WHERE id = ?', [SE2, $mine2[0]]);
    Database::run('UPDATE orders SET sales_executive_id = ? WHERE id = ?', [SE1, $mine1[0]]);
    Database::run('UPDATE retailers SET sales_executive_id = ? WHERE id = ?', [SE2, R2]);
});

check('5. the server decides whose figures: no request parameter selects another executive or company', function () use (&$mine1, &$mine2) {
    $own = expectOwn('se1', $mine1, 'baseline');
    foreach (['?userId=' . SE2_USER, '?salesExecutiveId=' . SE2, '?tenantId=' . T2, '?placedBy=' . SE2_USER . '&bookedBy=SALES_EXECUTIVE', '?bookedOn=2020-01-01'] as $q) {
        [$c, $j] = http('se1', 'GET', '/dashboard/summary' . $q);
        assertSame(200, $c, "HTTP $q");
        assertSame($own['orders'], $j['data']['todayBookings']['orders'], "count with $q");
        assertMoney((float) $own['value'], (float) $j['data']['todayBookings']['value'], "value with $q");
    }
    assertSame(403, http('ret', 'GET', '/dashboard/summary')[0], 'retailer refused');
});

check('6. another company: its orders never count here, and this company\'s never count there', function () use (&$mine1, &$mine2, $todayAt) {
    $t2 = place('seT2', R_T2, [[P_T2, 5]]); $todayAt($t2);
    $t2b = place('seT2', R_T2, [[P_T2, 2]]); $todayAt($t2b);
    expectOwn('se1', $mine1, 'tenant 2 has orders'); expectOwn('se2', $mine2, 'tenant 2 has orders');
    expectOwn('seT2', [$t2, $t2b], 'tenant 2 executive');
    assertSame(count($mine1) + count($mine2), card('admin')['orders'], 'tenant 1 admin unchanged');
});

check('7. IST midnight: 23:59:59.999 yesterday out; 00:00:00.000 and 23:59:59.999 today in; 00:00 tomorrow out', function () use (&$mine1, $istStart) {
    $before = place('se1', R1, [[P_PLAIN, 1]]); bookedAt($before, $istStart->modify('-1 millisecond'));
    $start = place('se1', R1, [[P_PLAIN, 1]]); bookedAt($start, $istStart);
    $early = place('se1', R1, [[P_PLAIN, 2]]); bookedAt($early, $istStart->modify('+5 hours 29 minutes'));   // still the previous date in UTC
    $end = place('se1', R1, [[P_GST, 1]]); bookedAt($end, $istStart->modify('+1 day -1 millisecond'));
    $next = place('se1', R1, [[P_PLAIN, 1]]); bookedAt($next, $istStart->modify('+1 day'));
    array_push($mine1, $start, $early, $end);
    expectOwn('se1', $mine1, 'IST boundaries');
});

check('8. pinned clock: the card switches day exactly at IST midnight (31 Mar 23:59:59.900 -> 1 Apr 00:00:00)', function () {
    $d = new DateTimeImmutable('2026-03-31 00:00:00', new DateTimeZone('Asia/Kolkata'));
    $x = place('se2', R2, [[P_PLAIN, 2]]); bookedAt($x, $d->modify('+23 hours 59 minutes 59 seconds'));
    $y = place('se2', R2, [[P_GST, 4]]); bookedAt($y, $d->modify('+1 day'));
    $z = place('se2', R2, [[P_PLAIN, 1]]); bookedAt($z, $d->modify('+18 hours 30 minutes'));
    $o = place('se1', R1, [[P_PLAIN, 1]]); bookedAt($o, $d->modify('+12 hours'));   // another executive's
    $late = $d->modify('+23 hours 59 minutes 59 seconds 900 milliseconds')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.vP');
    assertSame('2026-03-31', card('se2', $late)['date'], 'date at 23:59:59.900');
    expectOwn('se2', [$x, $z], '31 Mar', $late);
    $mid = $d->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.vP');
    assertSame('2026-04-01', card('se2', $mid)['date'], 'date at 00:00');
    expectOwn('se2', [$y], '1 Apr', $mid);
    expectOwn('se1', [$o], '31 Mar, se1', $late);
});

check('9. retried submissions: the same key sent three times (and a retry after a lost response) counts ONE order; a new key counts a second', function () use (&$mine1, $todayAt) {
    $key = 'b3a1c0de-0000-4000-8000-00000000a001';
    [$c1, $j1] = placeKey('se1', R1, [[P_PLAIN, 3]], $key); $id = $j1['data']['id'];
    [$c2, $j2] = placeKey('se1', R1, [[P_PLAIN, 3]], $key);
    [$c3, $j3] = placeKey('se1', R1, [[P_PLAIN, 3]], $key);
    assertSame([201, 201, 201], [$c1, $c2, $c3], 'HTTP');
    assertSame([$id, $id, true], [$j2['data']['id'], $j3['data']['id'], $j2['data']['replayed']], 'same order returned');
    assertSame(1, (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE submission_key = ?', [$key]), 'one stored order');
    $todayAt($id); $mine1[] = $id;
    expectOwn('se1', $mine1, 'after three sends of one key');
    [, $j4] = placeKey('se1', R1, [[P_PLAIN, 3]], 'b3a1c0de-0000-4000-8000-00000000a002'); $todayAt($j4['data']['id']); $mine1[] = $j4['data']['id'];
    expectOwn('se1', $mine1, 'a different key is a different order');
});

check('10. failed submissions and unsent drafts are not counted (422 / 403 / unknown product create nothing)', function () use (&$mine1) {
    $before = card('se1');
    assertSame(422, http('se1', 'POST', '/orders', ['retailerId' => R1, 'items' => []])[0], 'empty order refused');
    assertSame(422, http('se1', 'POST', '/orders', ['retailerId' => R1, 'items' => [['productId' => P_PLAIN, 'quantity' => '0']]])[0], 'zero quantity refused');
    $c = http('se1', 'POST', '/orders', ['retailerId' => R1, 'items' => [['productId' => P_T2, 'quantity' => '1']]])[0];
    if ($c < 400) throw new \RuntimeException("other company's product accepted: $c");
    $c = http('se1', 'POST', '/orders', ['retailerId' => R_T2, 'items' => [['productId' => P_PLAIN, 'quantity' => '1']]])[0];
    if ($c < 400) throw new \RuntimeException("other company's retailer accepted: $c");
    $after = card('se1');
    assertSame($before['orders'], $after['orders'], 'count unchanged'); assertMoney((float) $before['value'], (float) $after['value'], 'amount unchanged');
    expectOwn('se1', $mine1, 'after failed submissions');
});

check('11. soft-deleted orders are excluded; one row per order despite invoices, payments, several items', function () use (&$mine1, $todayAt) {
    $gone = place('se1', R1, [[P_PLAIN, 1]]); $todayAt($gone);
    expectOwn('se1', array_merge($mine1, [$gone]), 'before delete');
    Database::run('UPDATE orders SET deleted_at = UTC_TIMESTAMP() WHERE id = ?', [$gone]);
    expectOwn('se1', $mine1, 'after soft delete');
    $dispatched = array_values(array_filter($mine1, fn ($id) => Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = ?', [$id]) > 0));
    if ($dispatched === []) throw new \RuntimeException('fixture: an invoiced order expected');
    Database::insert('payments', ['id' => 'f1000000-0000-0000-0000-0000000000a1', 'tenant_id' => T, 'order_id' => $dispatched[0], 'retailer_id' => R1, 'amount' => '10.00', 'method' => 'CASH']);
    Database::insert('payments', ['id' => 'f1000000-0000-0000-0000-0000000000a2', 'tenant_id' => T, 'order_id' => $dispatched[0], 'retailer_id' => R1, 'amount' => '5.00', 'method' => 'UPI']);
    expectOwn('se1', $mine1, 'with invoices and two payments');
});

check('12. an order placed by an executive later deactivated/deleted still counts for the Admin, and a suspended executive\'s own card is unaffected by status changes of others', function () use (&$mine1, &$mine2) {
    $before = card('admin');
    [$c] = http('admin', 'PATCH', '/sales-executives/' . SE2, ['isActive' => false]);
    assertSame(200, $c, 'deactivate'); assertSame($before, card('admin'), 'admin card unchanged'); expectOwn('se1', $mine1, 'se2 suspended');
    http('admin', 'PATCH', '/sales-executives/' . SE2, ['isActive' => true]);
});

check('13. other roles still get null; existing summary figures are intact and todayApproved is still the executive\'s own approved sales', function () use (&$mine1) {
    $se = summary('se1'); $adm = summary('admin');
    foreach (['today', 'todayApproved', 'month', 'lifetime', 'orderStatus', 'approvedPurchaseOrders', 'retailers', 'products', 'salesExecutives', 'momChange', 'previousMonth'] as $k) {
        assertSame(true, array_key_exists($k, $se), "se1 key $k"); assertSame(true, array_key_exists($k, $adm), "admin key $k");
    }
    assertSame(true, is_array($se['todayApproved']), 'se1 todayApproved still present'); assertSame(null, $adm['todayApproved'], 'admin todayApproved null');
    assertSame(array_keys($adm['todayBookings']), array_keys($se['todayBookings']), 'same shape as the Admin card');
    assertSame(true, is_int($se['todayBookings']['orders']) && is_float($se['todayBookings']['value']), 'types');
});


check('14. WHICH DATE FIELD: the day is orders.order_date — NOT created_at. An order created (created_at) today but dated (order_date) yesterday is out; created yesterday but dated today is in — for the executive card, the Admin card and the Admin list alike', function () use (&$mine1, $istStart) {
    $todayNoon = $istStart->modify('+12 hours'); $yesterdayNoon = $istStart->modify('-12 hours');
    $setBoth = static function (string $id, DateTimeImmutable $orderDate, DateTimeImmutable $createdAt): void {
        $f = static fn (DateTimeImmutable $d): string => $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        Database::run('UPDATE orders SET order_date = :o, created_at = :c WHERE id = :id', ['o' => $f($orderDate), 'c' => $f($createdAt), 'id' => $id]);
    };
    $before = card('se1'); $beforeAdmin = card('admin');
    $createdTodayDatedYesterday = place('se1', R1, [[P_PLAIN, 3]]);
    $setBoth($createdTodayDatedYesterday, $yesterdayNoon, $todayNoon);       // created_at today, order_date yesterday
    $r = Database::selectOne('SELECT order_date, created_at FROM orders WHERE id = ?', [$createdTodayDatedYesterday]);
    if ($r['order_date'] === $r['created_at']) throw new \RuntimeException('fixture: the two columns must differ');
    $a = card('se1'); $aAdmin = card('admin');
    assertSame($before['orders'], $a['orders'], 'created today / dated yesterday: executive count unchanged (NOT counted)');
    assertMoney((float) $before['value'], (float) $a['value'], 'executive amount unchanged');
    assertSame($beforeAdmin['orders'], $aAdmin['orders'], 'Admin count unchanged (NOT counted)');
    $createdYesterdayDatedToday = place('se1', R1, [[P_PLAIN, 5]]);
    $setBoth($createdYesterdayDatedToday, $todayNoon, $yesterdayNoon);       // created_at yesterday, order_date today
    $b = card('se1'); $bAdmin = card('admin');
    assertSame($before['orders'] + 1, $b['orders'], 'created yesterday / dated today: executive count +1 (COUNTED)');
    assertMoney((float) $before['value'] + stored($createdYesterdayDatedToday)['value'], (float) $b['value'], 'executive amount + that order');
    assertSame($beforeAdmin['orders'] + 1, $bAdmin['orders'], 'Admin count +1 (COUNTED)');
    [$meta, $ids] = listAll('admin', $bAdmin['date']);
    assertSame($bAdmin['orders'], $meta['total'], 'the Admin card\'s drill-down list agrees (order_date too)');
    sort($ids); if (in_array($createdTodayDatedYesterday, $ids, true) || !in_array($createdYesterdayDatedToday, $ids, true)) throw new \RuntimeException('list membership follows order_date');
    $mine1[] = $createdYesterdayDatedToday;
});

check('15. CANCELLED and REJECTED orders stay in the booking figures on purpose (bookings taken, not sales completed): excluding them would give a different number', function () use (&$mine1) {
    $cancelledOrRejected = array_column(Database::select("SELECT id FROM orders WHERE status IN ('CANCELLED','REJECTED') AND placed_by_user_id = ? AND id IN (" . idsIn($mine1) . ')', [SE1_USER, ...$mine1]), 'id');
    if (count($cancelledOrRejected) < 2) throw new \RuntimeException('fixture: one cancelled and one rejected order of SE1 expected');
    $others = array_values(array_diff($mine1, $cancelledOrRejected));
    $card = expectOwn('se1', $mine1, 'all statuses');
    $withoutThem = stored(...$others);
    if ((int) $card['orders'] === $withoutThem['orders'] || abs((float) $card['value'] - $withoutThem['value']) < 0.01) throw new \RuntimeException('cancelled/rejected must change the figure');
    // a status change after booking never moves a booking in or out of its day
    move('admin', $mine1[0], 'APPROVED'); expectOwn('se1', $mine1, 'after the status of one order changed');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
