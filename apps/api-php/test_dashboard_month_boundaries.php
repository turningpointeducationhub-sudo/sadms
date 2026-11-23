<?php declare(strict_types=1);

/**
 * Dashboard month and trend boundaries in Asia/Kolkata (P24, 2026-10-11).
 *
 * order_date / approved_at are stored in UTC. Every month-scoped dashboard widget must use IST business boundaries —
 * [00:00 IST on the 1st, 00:00 IST on the next 1st) — converted to UTC, and the trend must bucket orders by IST date.
 * Each widget keeps its existing definition (only dates moved):
 *   Monthly Sale     territory · APPROVED…DELIVERED · order_date  · SUM(total_amount)
 *   Approved Bills   territory · any current status · approved_at · COUNT / SUM(total_amount)
 *   MoM (both)       same metric over last month's first N days, N = today's IST day of month (capped)
 *   Sales trend      territory · not CANCELLED/REJECTED (PENDING included) · per IST day
 *   Top products     territory · APPROVED…DELIVERED · order_date · SUM(order_items.line_total), by revenue
 *   Top retailers    territory · APPROVED…DELIVERED · order_date · COUNT, SUM(total_amount), by revenue
 *   Top executives   WHOLE COMPANY (also for an executive) · APPROVED…DELIVERED · order_date · by weight
 *   Status donut     territory · every status · order_date · COUNT per status
 * Today's Approved Sales (executive, own-placed, approved, IST today) must be unchanged.
 *
 * "Now" is pinned per request (X-Test-Now, honoured by the TEST ROUTER only) at IST midnights: month end (31 Oct →
 * 1 Nov), December → January, February in a leap year (29 Feb 2028 → 1 Mar) and a common year, and the 29th–31st
 * where Clock::monthStart('-1 month') used to overflow into the current month. Fixture orders sit 1 ms either side of
 * each boundary and just inside the old 05:30 IST boundary; a second tenant trades in the same instants. Expected
 * values come from an independent PHP oracle that buckets each fixture by its own IST calendar date — not from the
 * code under test. Widgets are reconciled with each other only where their scope, status, date and amount
 * definitions match; legitimate differences are asserted as differences.
 *
 * Real HTTP through test_dashboard_today_approved_router.php. Build once:
 *   mysql -uroot -e "CREATE DATABASE sadms_dashboard_month_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysqldump -uroot --no-data sadms_retailer_exposure_test | mysql -uroot sadms_dashboard_month_test
 *
 * Run: php test_dashboard_month_boundaries.php
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_dashboard_month_test');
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
function near(float $e, float $a, string $c): void { if (abs($e - $a) > 0.004) { throw new \RuntimeException("$c: expected $e, got $a"); } }
function same(mixed $e, mixed $a, string $c): void { if ($e !== $a) { throw new \RuntimeException("$c: expected " . var_export($e, true) . ', got ' . var_export($a, true)); } }

const PORT = 8993;
const DB = 'sadms_dashboard_month_test';
const T = 'aaaaaaaa-0000-0000-0000-0000000000e1';
const ADMIN = 'a1000000-0000-0000-0000-0000000000e1';
const SE1_USER = 'a1000000-0000-0000-0000-0000000000e2';
const SE2_USER = 'a1000000-0000-0000-0000-0000000000e3';
const RET_USER = 'a1000000-0000-0000-0000-0000000000e4';
const RET2_USER = 'a1000000-0000-0000-0000-0000000000e6';
const DRV_USER = 'a1000000-0000-0000-0000-0000000000e5';
const SE1 = 'c1000000-0000-0000-0000-0000000000e2';
const SE2 = 'c1000000-0000-0000-0000-0000000000e3';
const R1 = 'd1000000-0000-0000-0000-0000000000e1';
const R2 = 'd1000000-0000-0000-0000-0000000000e2';
const T2 = 'bbbbbbbb-0000-0000-0000-0000000000e1';           // a second tenant trading at the same instants
const ADMIN_B = 'a2000000-0000-0000-0000-0000000000e1';
const SEB_USER = 'a2000000-0000-0000-0000-0000000000e2';
const SEB = 'c2000000-0000-0000-0000-0000000000e2';
const RB = 'd2000000-0000-0000-0000-0000000000e1';
const PRODUCTS = ['A' => 'e1000000-0000-0000-0000-0000000000a1', 'B' => 'e1000000-0000-0000-0000-0000000000b1', 'C' => 'e2000000-0000-0000-0000-0000000000c1'];
const UNIT_OF = [T => 'e1000000-0000-0000-0000-0000000000f1', T2 => 'e2000000-0000-0000-0000-0000000000f1'];
const TAX_OF = [T => 'e1000000-0000-0000-0000-0000000000f2', T2 => 'e2000000-0000-0000-0000-0000000000f2'];
const FULFILLED = ['APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'];

Database::run('SET FOREIGN_KEY_CHECKS=0');
foreach (['order_items', 'orders', 'products', 'units', 'tax_rates', 'retailers', 'sales_executives', 'users', 'tenants'] as $t) { Database::run("DELETE FROM `$t`"); }
Database::run('SET FOREIGN_KEY_CHECKS=1');
foreach ([[T, 'Month Tenant', 'dash-month'], [T2, 'Other Tenant', 'dash-month-b']] as [$t, $name, $slug]) {
    Database::insert('tenants', ['id' => $t, 'name' => $name, 'slug' => $slug, 'state_code' => '27', 'is_active' => 1]);
    Database::insert('units', ['id' => UNIT_OF[$t], 'tenant_id' => $t, 'code' => 'PCS', 'name' => 'Piece', 'decimal_places' => 0]);
    Database::insert('tax_rates', ['id' => TAX_OF[$t], 'tenant_id' => $t, 'name' => 'GST 0', 'rate' => '0.00']);
}
foreach (['A' => T, 'B' => T, 'C' => T2] as $k => $t) {
    Database::insert('products', ['id' => PRODUCTS[$k], 'tenant_id' => $t, 'sku' => "SKU-$k", 'name' => "Product $k", 'hsn_code' => '0902',
        'unit_id' => UNIT_OF[$t], 'tax_rate_id' => TAX_OF[$t], 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00',
        'purchase_price' => '100.00', 'weight_kg' => '1.000', 'min_order_qty' => '1.000', 'stock_qty' => '1000.000', 'is_active' => 1]);
}
foreach ([[ADMIN, T, 'SUPER_ADMIN'], [SE1_USER, T, 'SALES_EXECUTIVE'], [SE2_USER, T, 'SALES_EXECUTIVE'], [RET_USER, T, 'RETAILER'],
          [DRV_USER, T, 'DRIVER'], [RET2_USER, T, 'RETAILER'], [ADMIN_B, T2, 'SUPER_ADMIN'], [SEB_USER, T2, 'SALES_EXECUTIVE']] as [$id, $t, $role]) {
    Database::insert('users', ['id' => $id, 'tenant_id' => $t, 'name' => "$role " . substr($id, -2), 'role' => $role, 'password_hash' => 'x']);
}
foreach ([[SE1, T, SE1_USER, 'SE-1'], [SE2, T, SE2_USER, 'SE-2'], [SEB, T2, SEB_USER, 'SE-B']] as [$se, $t, $u, $code]) {
    Database::insert('sales_executives', ['id' => $se, 'tenant_id' => $t, 'user_id' => $u, 'employee_code' => $code, 'is_active' => 1]);
}
foreach ([[R1, T, SE1, RET_USER], [R2, T, SE2, RET2_USER], [RB, T2, SEB, null]] as [$r, $t, $se, $u]) {
    Database::insert('retailers', ['id' => $r, 'tenant_id' => $t, 'code' => 'R-' . substr($r, -2), 'shop_name' => 'Shop ' . substr($r, -2),
        'user_id' => $u, 'sales_executive_id' => $se, 'phone' => '9000000099', 'credit_limit' => '0.00', 'outstanding_amount' => '0.00',
        'allow_direct_ordering' => 1, 'is_active' => 1]);
}

// ----------------------------------------------------------------------------------------------------- fixtures
$IST = new DateTimeZone('Asia/Kolkata');
$ist = static fn (string $s): DateTimeImmutable => new DateTimeImmutable($s, $IST);
$fixtures = [];
$seq = 0;
/**
 * One order. $at / $approvedAt are IST instants; stored as UTC like the application stores them. Every order has line
 * items whose line totals add up to total_amount minus the order's round-off (odd orders carry a 0.01 round-off), as
 * real orders do — so top products (line totals) legitimately differ from order-total widgets by the round-off.
 */
$order = function (DateTimeImmutable $at, string $status, string $who, ?DateTimeImmutable $approvedAt, bool $deleted = false)
    use (&$fixtures, &$seq): void {
    $seq++;
    $total = round(100 + $seq * 1.37, 2);                       // distinct per order, so no total can match by accident
    [$tenant, $shop, $se, $placer] = match ($who) {
        'se1' => [T, R1, SE1, SE1_USER], 'admin_for_se1' => [T, R1, SE1, ADMIN], 'se2' => [T, R2, SE2, SE2_USER], 'seB' => [T2, RB, SEB, SEB_USER],
    };
    $roundOff = $seq % 2 === 1 ? 0.01 : 0.0;
    $lines = $tenant === T2
        ? [['C', 1 + $seq % 4, round($total - $roundOff, 2)]]
        : [['A', 1 + $seq % 3, $a = round($total * 0.6, 2)], ['B', 2, round($total - $a - $roundOff, 2)]];
    $fixtures[] = ['seq' => $seq, 'tenant' => $tenant, 'at' => $at, 'status' => $status, 'who' => $who, 'approvedAt' => $approvedAt,
        'total' => $total, 'weight' => round($total / 100, 3), 'roundOff' => $roundOff, 'lines' => $lines,
        'shop' => $shop, 'se' => $se, 'placer' => $placer, 'deleted' => $deleted];
};

/**
 * The book as it stood at $now: an order placed after $now does not exist yet, and one whose approval is still to come
 * is PENDING with no approved_at. The table is rewritten to exactly that before each pinned "now", so no fixture is in
 * the future (which production can never have) and the oracle sees the same rows.
 */
function asOf(array $fixtures, DateTimeImmutable $now): array
{
    $rows = [];
    foreach ($fixtures as $f) {
        if ($f['at'] > $now) continue;
        if ($f['approvedAt'] !== null && $f['approvedAt'] > $now) { $f['status'] = 'PENDING'; $f['approvedAt'] = null; }
        $rows[] = $f;
    }
    return $rows;
}
function materialise(array $rows): void
{
    $utc = new DateTimeZone('UTC');
    Database::run('DELETE oi FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.tenant_id IN (:t, :t2)', ['t' => T, 't2' => T2]);
    Database::run('DELETE FROM orders WHERE tenant_id IN (:t, :t2)', ['t' => T, 't2' => T2]);
    foreach ($rows as $f) {
        $id = sprintf('f0000000-0000-0000-0000-%012d', $f['seq']);
        Database::insert('orders', ['id' => $id, 'tenant_id' => $f['tenant'], 'retailer_id' => $f['shop'],
            'sales_executive_id' => $f['se'], 'placed_by_user_id' => $f['placer'], 'order_number' => 'M-' . $f['seq'], 'status' => $f['status'],
            'order_date' => $f['at']->setTimezone($utc)->format('Y-m-d H:i:s.v'), 'created_at' => $f['at']->setTimezone($utc)->format('Y-m-d H:i:s.v'),
            'approved_at' => $f['approvedAt']?->setTimezone($utc)->format('Y-m-d H:i:s.v'), 'total_amount' => number_format($f['total'], 2, '.', ''),
            'round_off' => number_format($f['roundOff'], 2, '.', ''), 'total_weight_kg' => number_format($f['weight'], 3, '.', ''),
            'deleted_at' => $f['deleted'] ? '2026-01-01 00:00:00' : null]);
        foreach ($f['lines'] as $n => [$p, $qty, $line]) {
            Database::insert('order_items', ['id' => sprintf('f1000000-0000-0000-%04d-%012d', $n, $f['seq']), 'order_id' => $id, 'product_id' => PRODUCTS[$p],
                'product_name' => "Product $p", 'sku' => "SKU-$p", 'unit_code' => 'PCS', 'quantity' => (string) $qty, 'unit_price' => '1.00',
                'mrp' => '1.00', 'tax_rate' => '0.00', 'taxable_amount' => number_format($line, 2, '.', ''), 'line_total' => number_format($line, 2, '.', '')]);
        }
    }
}

// IST midnights under test: 1 Nov 2026 (after a 31-day month), 1 Jan 2027, 1 Mar 2027 (common Feb), 29 Feb 2028, 1 Mar 2028.
$boundaries = ['2026-11-01', '2027-01-01', '2027-03-01', '2028-02-29', '2028-03-01'];
foreach ($boundaries as $b) {
    $B = $ist("$b 00:00:00");
    $order($B->modify('-1 millisecond'), 'APPROVED', 'se1', $B->modify('-1 millisecond'));          // last instant of the old period
    $order($B, 'DELIVERED', 'se1', $B);                                                                 // first instant of the new one
    $order($B->modify('+5 hours 29 minutes 59 seconds'), 'PACKED', 'se1', $B->modify('+5 hours 29 minutes 59 seconds')); // old 05:30 boundary
    $order($B->modify('+1 hour'), 'PENDING', 'se1', null);
    $order($B->modify('+2 hours'), 'CANCELLED', 'se1', $B->modify('+2 hours 10 minutes'));             // approved, then cancelled
    $order($B->modify('-3 hours'), 'REJECTED', 'se1', null);
    $order($B->modify('+3 hours'), 'DISPATCHED', 'admin_for_se1', $B->modify('+3 hours'));            // admin-placed, se1's shop
    $order($B->modify('+4 hours'), 'OUT_FOR_DELIVERY', 'se2', $B->modify('+4 hours'));
    $order($B->modify('-1 millisecond'), 'DELIVERED', 'se2', $B->modify('-1 millisecond'));
    $order($B->modify('+4 hours'), 'APPROVED', 'se2', $B->modify('-2 hours'), true);                  // soft-deleted: never counts
    // Approved on the far side of the boundary from where it was placed (Approved Bills keys on approved_at).
    $order($B->modify('-2 hours'), 'APPROVED', 'se1', $B->modify('+1 hour'));
    // The other tenant, at the same instants: must never appear in tenant A's widgets.
    $order($B, 'DELIVERED', 'seB', $B);
    $order($B->modify('-1 millisecond'), 'APPROVED', 'seB', $B->modify('-1 millisecond'));
}
// Mid-month trade so the month-on-month slices are not empty.
foreach (['2026-09-15', '2026-09-30', '2026-10-15', '2026-10-31', '2026-11-15', '2026-12-01', '2026-12-31', '2027-01-15',
          '2027-02-15', '2027-02-28', '2027-03-15', '2028-01-15', '2028-01-31', '2028-02-15', '2028-03-15', '2028-03-31'] as $d) {
    $order($ist("$d 12:00:00"), 'DELIVERED', 'se1', $ist("$d 12:00:00"));
    $order($ist("$d 13:00:00"), 'PENDING', 'se1', null);
}

// ----------------------------------------------------------------------------------------------------- oracle
const CALLER_TENANT = ['admin' => T, 'se1' => T, 'se2' => T, 'adminB' => T2];
/** Territory scope (Auth::orderScope): admin = own tenant; executive = orders carrying their sales_executive_id. */
function inScope(array $f, string $who): bool
{
    return !$f['deleted'] && $f['tenant'] === CALLER_TENANT[$who] && match ($who) {
        'admin', 'adminB' => true, 'se1' => $f['se'] === SE1, 'se2' => $f['se'] === SE2,
    };
}
function oracle(array $fixtures, DateTimeImmutable $now, string $who): array
{
    $ym = $now->format('Y-m');
    $prev = $now->modify('first day of last month');
    $cap = min((int) $now->format('j'), (int) $prev->format('t'));
    $inPrevSlice = static fn (DateTimeImmutable $d): bool => $d->format('Y-m') === $prev->format('Y-m') && (int) $d->format('j') <= $cap;
    $o = ['monthSales' => 0.0, 'monthBilled' => 0, 'monthReceived' => 0, 'prevSales' => 0.0, 'apprN' => 0, 'apprV' => 0.0, 'prevAppr' => 0,
          'pendingMonth' => 0.0, 'roundOffMonth' => 0.0, 'todayApprovedN' => 0, 'todayApprovedV' => 0.0, 'trend' => [],
          'retailers' => [], 'executives' => [], 'products' => [], 'status' => []];
    foreach ($fixtures as $f) {
        $ful = in_array($f['status'], FULFILLED, true);
        $thisMonth = $f['at']->format('Y-m') === $ym;
        // Top executives: the WHOLE tenant, whoever asks (existing definition), approved-or-later, this IST month.
        if (!$f['deleted'] && $f['tenant'] === CALLER_TENANT[$who] && $ful && $thisMonth) {
            $e = &$o['executives'][$f['se']];
            $e = ['orders' => ($e['orders'] ?? 0) + 1, 'revenue' => ($e['revenue'] ?? 0) + $f['total'], 'weight' => ($e['weight'] ?? 0) + $f['weight']];
            unset($e);
        }
        if (!inScope($f, $who)) continue;
        $at = $f['at'];
        if ($thisMonth) {
            $o['monthReceived']++;
            $o['status'][$f['status']] = ($o['status'][$f['status']] ?? 0) + 1;
            if ($ful) {
                $o['monthSales'] += $f['total']; $o['monthBilled']++; $o['roundOffMonth'] += $f['roundOff'];
                $r = &$o['retailers'][$f['shop']];
                $r = ['orders' => ($r['orders'] ?? 0) + 1, 'revenue' => ($r['revenue'] ?? 0) + $f['total'], 'weight' => ($r['weight'] ?? 0) + $f['weight']];
                unset($r);
                foreach ($f['lines'] as [$p, $qty, $line]) {
                    $q = &$o['products'][PRODUCTS[$p]];
                    $q = ['quantity' => ($q['quantity'] ?? 0) + $qty, 'revenue' => ($q['revenue'] ?? 0) + $line];
                    unset($q);
                }
            }
            if ($f['status'] === 'PENDING') $o['pendingMonth'] += $f['total'];
        }
        if ($ful && $inPrevSlice($at)) $o['prevSales'] += $f['total'];
        if ($f['approvedAt'] !== null && $f['approvedAt']->format('Y-m') === $ym) { $o['apprN']++; $o['apprV'] += $f['total']; }
        if ($f['approvedAt'] !== null && $inPrevSlice($f['approvedAt'])) $o['prevAppr']++;
        if ($who === 'se1' && $f['placer'] === SE1_USER && $ful && $at->format('Y-m-d') === $now->format('Y-m-d')) { $o['todayApprovedN']++; $o['todayApprovedV'] += $f['total']; }
        if (!in_array($f['status'], ['CANCELLED', 'REJECTED'], true)) {
            $d = $at->format('Y-m-d');
            $o['trend'][$d] = ['orders' => ($o['trend'][$d]['orders'] ?? 0) + 1, 'revenue' => ($o['trend'][$d]['revenue'] ?? 0) + $f['total']];
        }
    }
    $o['mom'] = $o['prevSales'] <= 0 ? null : round(($o['monthSales'] - $o['prevSales']) / $o['prevSales'] * 100, 1);

    return $o;
}

// ----------------------------------------------------------------------------------------------------- HTTP
$server = proc_open(['php', '-S', '127.0.0.1:' . PORT, __DIR__ . '/test_dashboard_today_approved_router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($server): void { proc_terminate($server); });
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100_000); }

const CALLERS = [
    'admin' => ['SUPER_ADMIN', ADMIN, T, null, null], 'se1' => ['SALES_EXECUTIVE', SE1_USER, T, SE1, null],
    'se2' => ['SALES_EXECUTIVE', SE2_USER, T, SE2, null], 'adminB' => ['SUPER_ADMIN', ADMIN_B, T2, null, null],
    'retailer' => ['RETAILER', RET_USER, T, null, R1], 'driver' => ['DRIVER', DRV_USER, T, null, null],
    'retailer2' => ['RETAILER', RET2_USER, T, null, R2],
    // A tenant-1 session carrying tenant 2's shop id: the tenant predicate must yield nothing.
    'retailerForged' => ['RETAILER', RET_USER, T, null, RB],
];
function request(string $who, string $path, DateTimeImmutable $now): array
{
    [$role, $user, $tenant, $se, $retailer] = CALLERS[$who];
    $h = ["X-Test-Role: $role", "X-Test-User: $user", "X-Test-Tenant: $tenant", 'X-Test-Db: ' . DB, 'X-Test-Now: ' . $now->format('Y-m-d\TH:i:s.vP')];
    if ($se !== null) $h[] = "X-Test-SE: $se";
    if ($retailer !== null) $h[] = "X-Test-Retailer: $retailer";
    $ch = curl_init('http://127.0.0.1:' . PORT . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h]);
    $body = json_decode((string) curl_exec($ch), true);

    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $body];
}
function get(string $who, string $path, DateTimeImmutable $now): array
{
    [$code, $j] = request($who, $path, $now);
    if ($code !== 200 || ($j['success'] ?? false) !== true) throw new \RuntimeException("$path as $who: HTTP $code " . json_encode($j));

    return $j['data'];
}
/** A ranked leaderboard equals the oracle: same members, same figures, and in the widget's own ranking order. */
function sameBoard(array $expected, array $rows, string $idKey, array $fields, string $rankBy, string $label): void
{
    uasort($expected, static fn ($a, $b) => $b[$rankBy] <=> $a[$rankBy]);
    same(array_keys($expected), array_column($rows, $idKey), "$label members in ranking order (by $rankBy)");
    foreach ($rows as $row) {
        foreach ($fields as $api => $key) {
            near((float) $expected[$row[$idKey]][$key], (float) $row[$api], "$label {$row[$idKey]} $api");
        }
    }
}

$verify = function (DateTimeImmutable $now, string $who) use ($fixtures): void {
    $rows = asOf($fixtures, $now);
    materialise($rows);
    $s = get($who, '/dashboard/summary', $now);
    $o = oracle($rows, $now, $who);
    near($o['monthSales'], $s['month']['sales'], 'Monthly Sale value');
    same($o['monthBilled'], $s['month']['ordersBilled'], 'Monthly Sale orders (approved or later)');
    same($o['monthReceived'], $s['month']['ordersReceived'], 'orders received this month (all statuses)');
    near($o['prevSales'], $s['previousMonth']['sales'], 'last month, same days (MoM base)');
    // JSON turns -100.0 into -100: compare numerically, null strictly (no percentage when last month was zero).
    $o['mom'] === null ? same(null, $s['momChange']['sales'], 'MoM % Monthly Sale') : near($o['mom'], (float) $s['momChange']['sales'], 'MoM % Monthly Sale');
    same($o['apprN'], $s['approvedPurchaseOrders']['count'], 'Approved Bills count');
    near($o['apprV'], $s['approvedPurchaseOrders']['value'], 'Approved Bills value');
    same($o['prevAppr'], $s['previousMonth']['approvedPurchaseOrders'], 'Approved Bills last month, same days');
    if ($who === 'se1') {
        same($o['todayApprovedN'], $s['todayApproved']['orders'], "Today's Approved Sales orders");
        near($o['todayApprovedV'], $s['todayApproved']['value'], "Today's Approved Sales value");
    }
    // Trend: every IST day equals the oracle; the current IST month's points reconcile with Monthly Sale + pending.
    $trend = get($who, '/dashboard/sales-trend?days=45', $now);
    same(45, count($trend), 'trend length');
    same($now->format('Y-m-d'), end($trend)['date'], 'trend ends on the IST date of now');
    $monthRev = 0.0;
    foreach ($trend as $pt) {
        $e = $o['trend'][$pt['date']] ?? ['orders' => 0, 'revenue' => 0.0];
        same($e['orders'], $pt['orders'], "trend orders on {$pt['date']}");
        near($e['revenue'], $pt['revenue'], "trend revenue on {$pt['date']}");
        if (str_starts_with($pt['date'], $now->format('Y-m'))) $monthRev += $pt['revenue'];
    }
    // Different status definitions (the trend includes PENDING): reconciled through that difference, not forced equal.
    near($s['month']['sales'] + $o['pendingMonth'], $monthRev, "trend points in this IST month = Monthly Sale + this month's pending orders");

    // Top performers and the status donut (limit 20 > number of members, so every member is listed).
    $t = get($who, '/dashboard/top-performers?limit=20', $now);
    sameBoard($o['retailers'], $t['topRetailers'], 'retailerId', ['orders' => 'orders', 'revenue' => 'revenue', 'weightKg' => 'weight'], 'revenue', 'top retailers');
    sameBoard($o['products'], $t['topProducts'], 'productId', ['quantity' => 'quantity', 'revenue' => 'revenue'], 'revenue', 'top products');
    sameBoard($o['executives'], $t['topExecutives'], 'salesExecutiveId', ['orders' => 'orders', 'revenue' => 'revenue', 'weightKg' => 'weight'], 'weight', 'top executives');
    $donut = array_column($t['statusBreakdown'], 'count', 'status');
    ksort($donut); $exp = $o['status']; ksort($exp);
    same($exp, $donut, 'order status donut');

    // Reconciliations, only where scope, statuses, dates and amounts are the same definition:
    // top retailers ≡ Monthly Sale (territory · approved-or-later · order_date · total_amount) — equal.
    near($s['month']['sales'], array_sum(array_column($t['topRetailers'], 'revenue')), 'Σ top retailers revenue = Monthly Sale');
    same($s['month']['ordersBilled'], array_sum(array_column($t['topRetailers'], 'orders')), 'Σ top retailers orders = Monthly Sale orders');
    // donut ≡ orders received this month (territory · every status · order_date) — equal; its approved-or-later slices = Monthly Sale orders.
    same($s['month']['ordersReceived'], array_sum($donut), 'Σ donut = orders received this month');
    same($s['month']['ordersBilled'], array_sum(array_intersect_key($donut, array_flip(FULFILLED))), 'Σ donut approved-or-later slices = Monthly Sale orders');
    // top products use line totals, which exclude the order-level round-off: a legitimate, exact difference.
    near($s['month']['sales'] - $o['roundOffMonth'], array_sum(array_column($t['topProducts'], 'revenue')), 'Σ top products revenue = Monthly Sale − round-off');
};

$nows = [];
foreach ($boundaries as $b) {
    $B = $ist("$b 00:00:00");
    $nows["last instant before $b 00:00 IST"] = $B->modify('-1 millisecond');
    $nows["$b 00:00:00.000 IST exactly"] = $B;
    $nows["$b 06:00 IST (after the old 05:30 boundary)"] = $B->modify('+6 hours');
}
$nows['2026-10-31 12:00 IST (31st: old prev-month overflow)'] = $ist('2026-10-31 12:00:00');
$nows['2026-12-31 23:59:59.999 IST'] = $ist('2026-12-31 23:59:59.999');
$nows['2027-03-29 00:00 IST (29 Mar, common year: old overflow)'] = $ist('2027-03-29 00:00:00');
$nows['2028-03-31 10:00 IST (31 Mar, leap year: old overflow)'] = $ist('2028-03-31 10:00:00');
$nows['2028-02-29 23:59:59.999 IST (leap day, last instant)'] = $ist('2028-02-29 23:59:59.999');

foreach ($nows as $label => $now) {
    foreach (['admin', 'se1', 'se2', 'adminB'] as $who) {
        check("$label — $who: Monthly Sale, MoM, Approved Bills, today, trend, top products/retailers/executives, status donut", fn () => $verify($now, $who));
    }
}

/**
 * Retailer home (/dashboard/my-orders), existing definitions: the signed-in shop's orders (tenant + retailer), status
 * APPROVED…DELIVERED, SUM(total_amount) / SUM(total_weight_kg) / COUNT — "this month" by order_date in the IST month,
 * "lifetime" undated. Only the month window changed.
 */
function retailerOracle(array $rows, DateTimeImmutable $now, string $shop, string $tenant): array
{
    $o = ['month' => ['orders' => 0, 'spend' => 0.0, 'weightKg' => 0.0], 'lifetime' => ['orders' => 0, 'spend' => 0.0, 'weightKg' => 0.0], 'all' => []];
    foreach ($rows as $f) {
        if ($f['deleted'] || $f['shop'] !== $shop || $f['tenant'] !== $tenant) continue;
        $o['all'][] = 'M-' . $f['seq'];
        if (!in_array($f['status'], FULFILLED, true)) continue;
        foreach ($f['at']->format('Y-m') === $now->format('Y-m') ? ['month', 'lifetime'] : ['lifetime'] as $k) {
            $o[$k]['orders']++; $o[$k]['spend'] += $f['total']; $o[$k]['weightKg'] += $f['weight'];
        }
    }
    return $o;
}
$verifyRetailer = function (DateTimeImmutable $now, string $who, string $shop, string $tenant) use ($fixtures): void {
    $rows = asOf($fixtures, $now);
    materialise($rows);
    $d = get($who, '/dashboard/my-orders', $now);
    $o = retailerOracle($rows, $now, $shop, $tenant);
    foreach (['month', 'lifetime'] as $k) {
        same($o[$k]['orders'], $d[$k]['orders'], "$k orders");
        near($o[$k]['spend'], $d[$k]['spend'], "$k spend");
        near($o[$k]['weightKg'], $d[$k]['weightKg'], "$k weight");
    }
    $recent = array_column($d['recentOrders'], 'orderNumber');
    same([], array_values(array_diff($recent, $o['all'])), 'recent orders are all this shop\'s own');
    same(min(10, count($o['all'])), count($recent), 'recent orders count');
};
foreach ($nows as $label => $now) {
    check("$label — retailer home (shop R1)", fn () => $verifyRetailer($now, 'retailer', R1, T));
    check("$label — retailer home (shop R2)", fn () => $verifyRetailer($now, 'retailer2', R2, T));
}
check('retailer home isolation: a tenant-1 session carrying tenant 2\'s shop id sees nothing; other roles are refused', function () use ($ist, $fixtures) {
    $now = $ist('2028-03-01 06:00:00');
    materialise(asOf($fixtures, $now));
    same(true, (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE retailer_id = :r', ['r' => RB]) > 0, 'tenant 2 shop has orders');
    $d = get('retailerForged', '/dashboard/my-orders', $now);
    same(0, $d['month']['orders'], 'month orders'); same(0, $d['lifetime']['orders'], 'lifetime orders');
    same([], $d['recentOrders'], 'recent orders'); same('', $d['shop']['name'], 'shop details');
    same(0, array_sum(array_map('intval', $d['orderStatus'])), 'status counts');
    foreach (['admin', 'se1'] as $who) same(403, request($who, '/dashboard/my-orders', $now)[0], "$who refused /dashboard/my-orders");
});

check('definitions preserved: approved-then-cancelled counts in Approved Bills, not in Monthly Sale; admin-placed counts in the executive territory', function () use ($ist, $fixtures) {
    $now = $ist('2027-01-01 06:00:00');
    materialise(asOf($fixtures, $now));
    $s = get('se1', '/dashboard/summary', $now);
    // 1 Jan 2027 00:00–06:00 IST for se1's territory: DELIVERED(B), PACKED(05:29:59), CANCELLED(approved 02:10), DISPATCHED(admin-placed, 03:00),
    // plus the order placed at 22:00 IST on 31 Dec and approved at 01:00 IST on 1 Jan.
    $rows = Database::select("SELECT status, placed_by_user_id FROM orders WHERE tenant_id = :t AND approved_at >= '2026-12-31 18:30:00' AND approved_at < '2027-01-01 00:30:00' AND sales_executive_id = :e AND deleted_at IS NULL", ['t' => T, 'e' => SE1]);
    same(5, count($rows), 'five se1-territory orders approved 00:00–06:00 IST on 1 Jan');
    same(5, $s['approvedPurchaseOrders']['count'], 'Approved Bills counts all five (incl. the cancelled one and the admin-placed one)');
    same(3, $s['month']['ordersBilled'], 'Monthly Sale: DELIVERED + PACKED + admin-placed DISPATCHED (not the cancelled one, not the one placed in December)');
});

check('access: executives see only their territory in retailers/products/donut; the executive leaderboard is company-wide by existing design; no other tenant ever appears', function () use ($ist, $fixtures) {
    $now = $ist('2028-03-01 06:00:00');
    materialise(asOf($fixtures, $now));
    $a = get('admin', '/dashboard/top-performers?limit=20', $now);
    $s1 = get('se1', '/dashboard/top-performers?limit=20', $now);
    $s2 = get('se2', '/dashboard/top-performers?limit=20', $now);
    $b = get('adminB', '/dashboard/top-performers?limit=20', $now);
    same([R1], array_column($s1['topRetailers'], 'retailerId'), 'se1 retailers');
    same([R2], array_column($s2['topRetailers'], 'retailerId'), 'se2 retailers');
    same($a['topExecutives'], $s1['topExecutives'], 'executive leaderboard is the same company-wide list for admin and se1 (unchanged design)');
    same($a['topExecutives'], $s2['topExecutives'], '… and for se2');
    same([SEB], array_column($b['topExecutives'], 'salesExecutiveId'), 'tenant B leaderboard holds only tenant B');
    foreach ([$a, $s1, $s2] as $board) {
        same(false, in_array(SEB, array_column($board['topExecutives'], 'salesExecutiveId'), true), 'tenant B executive absent from tenant A');
        same(false, in_array(RB, array_column($board['topRetailers'], 'retailerId'), true), 'tenant B shop absent from tenant A');
        same(false, in_array(PRODUCTS['C'], array_column($board['topProducts'], 'productId'), true), 'tenant B product absent from tenant A');
    }
    foreach (['retailer', 'driver'] as $who) {
        foreach (['/dashboard/top-performers', '/dashboard/summary', '/dashboard/sales-trend'] as $path) {
            same(403, request($who, $path, $now)[0], "$who refused $path (route roles unchanged)");
        }
    }
});

check('test clock cannot be set from production code paths: nothing in src/ or public_html/ assigns it or reads a test header', function () {
    $root = __DIR__;
    $hits = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/src", FilesystemIterator::SKIP_DOTS));
    $files = iterator_to_array($it);
    $files[] = new SplFileInfo("$root/public_html/index.php");
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') continue;
        $code = file_get_contents($file->getPathname());
        foreach (['/X-Test/i', '/HTTP_X_TEST/i', '/ReflectionProperty/', '/self::\$now\s*=(?!=)/', '/static::\$now\s*=(?!=)/', '/DashboardController::\$now/'] as $re) {
            if (preg_match($re, $code)) $hits[] = basename($file->getPathname()) . " matches $re";
        }
    }
    same([], $hits, 'no setter, header or reflection in deployable code');
    $c = file_get_contents("$root/src/Http/Controllers/DashboardController.php");
    same(1, preg_match('/private static \?\\\\DateTimeImmutable \$now = null;/', $c), 'declared private static, default null (= real clock)');
    // The only request inputs the controller reads are the existing ?days= and ?limit=.
    preg_match_all('/\$request->(\w+)\(\s*\'([^\']+)\'/', $c, $m, PREG_SET_ORDER);
    same(['query:days', 'query:limit'], array_values(array_unique(array_map(static fn ($x) => "$x[1]:$x[2]", $m))), 'request inputs read by DashboardController');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
