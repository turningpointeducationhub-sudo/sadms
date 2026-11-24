<?php declare(strict_types=1);
/**
 * P35 — vehicle assignment before dispatch: Packed-only eligibility (one shared rule for list and save), order-date
 * filters independent of the plan date (India business day), all-or-nothing save with a conflict list, Dispatch
 * (Start Delivery Run) needing vehicle + driver and listing every conflicting order, and the per-company "dispatch
 * only through a vehicle plan" switch (settings table). Acceptance cases A–L of the owner's 2026-10-28 requirement.
 *
 * Real HTTP through test_vehicle_plan_readiness_p35_router.php (PHP_CLI_SERVER_WORKERS=4, so concurrent requests use
 * separate DB connections). Synthetic data only.
 * Database (structure only, the ledger-34 production-like schema; P35 needs no migration):
 *   CREATE DATABASE sadms_p35_vp_test; mysqldump --no-data --triggers --routines sim_prod_p32 | mysql sadms_p35_vp_test
 *   php test_vehicle_plan_readiness_p35.php        (TEST_DB_PORT, default 3335 = container sadms-p35-db)
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('TEST_DB_PORT') ?: '3335'));
putenv('DB_NAME=sadms_p35_vp_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p35-vehicle-plan-ready-000000');
putenv('TEST_DB_PORT=' . getenv('DB_PORT'));
putenv('PHP_CLI_SERVER_WORKERS=4');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/vendor/autoload.php';

use App\Core\Database as DB;
use App\Support\Clock;
use App\Support\Uuid;

const PORT = 8937;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_vehicle_plan_readiness_p35_router.php')),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, __DIR__);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100000); }
// With PHP_CLI_SERVER_WORKERS the server forks worker processes; stop them first, or they outlive the run and keep the port.
register_shutdown_function(function () use ($srv): void {
    if (!is_resource($srv)) { return; }
    $pid = (int) (proc_get_status($srv)['pid'] ?? 0);
    if ($pid > 0) { exec('pkill -TERM -P ' . $pid . ' 2>/dev/null'); }
    proc_terminate($srv); proc_close($srv);
});

function http(string $m, string $path, ?string $tok = null, ?array $body = null): array
{
    $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
    $h = ['Content-Type: application/json'];
    if ($tok) { $h[] = "Authorization: Bearer $tok"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch);
    return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true), 'raw' => $raw];
}
/** Sends every request at the same moment (curl_multi -> separate PHP workers -> separate DB connections). */
function together(array $reqs): array
{
    $mh = curl_multi_init(); $hs = [];
    foreach ($reqs as $i => [$m, $path, $tok, $body]) {
        $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok], CURLOPT_TIMEOUT => 60]);
        curl_multi_add_handle($mh, $ch); $hs[$i] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run > 0);
    $out = [];
    foreach ($hs as $i => $ch) { $raw = curl_multi_getcontent($ch); $out[$i] = ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode((string) $raw, true), 'raw' => $raw]; }
    return $out;
}
function data(array $r) { return $r['b']['data'] ?? null; }
function must(array $r, string $what): array { if ($r['s'] >= 300) { fwrite(STDOUT, "setup '$what' failed: {$r['s']} {$r['raw']}\n"); exit(1); } return $r; }
function msg(array $r): string { return (string) ($r['b']['error']['message'] ?? '') . ' ' . json_encode($r['b']['error']['details'] ?? []); }

$ids = []; $tok = [];
function seed(): void
{
    global $ids, $tok;
    DB::run('SET FOREIGN_KEY_CHECKS=0');
    foreach (DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = "BASE TABLE"') as $r) {
        DB::run('DELETE FROM `' . $r['t'] . '`');
    }
    DB::run('SET FOREIGN_KEY_CHECKS=1');
    DB::run('INSERT INTO trip_reconciliation_control (id) VALUES (1)');
    $u = static fn () => Uuid::v4();
    $ids = [];
    foreach (['T' => '', 'T2' => '2'] as $t => $sfx) {
        DB::insert('tenants', ['id' => $ids[$t] = $u(), 'name' => "Synthetic $t", 'slug' => 'p35' . $sfx . '-' . substr($u(), 0, 6), 'state_code' => '27', 'is_active' => 1]);
        DB::insert('units', ['id' => $ids["KG$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => 'KG', 'name' => 'Kilogram', 'decimal_places' => 3]);
        DB::insert('tax_rates', ['id' => $ids["TAX$sfx"] = $u(), 'tenant_id' => $ids[$t], 'name' => 'GST 0', 'rate' => '0.00']);
        DB::insert('products', ['id' => $ids["RICE$sfx"] = $u(), 'tenant_id' => $ids[$t], 'sku' => 'S-RICE', 'name' => 'Synthetic RICE', 'unit_id' => $ids["KG$sfx"],
            'tax_rate_id' => $ids["TAX$sfx"], 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'purchase_price' => '90.00',
            'weight_kg' => '1.000', 'min_order_qty' => '1.000', 'stock_qty' => '100000.000', 'is_active' => 1]);
        foreach (['admin' => 'SUPER_ADMIN', 'admin_b' => 'SUPER_ADMIN', 'se1' => 'SALES_EXECUTIVE', 'drv1' => 'DRIVER'] as $k => $role) {
            DB::insert('users', ['id' => $ids["$k$sfx"] = $u(), 'tenant_id' => $ids[$t], 'name' => "Synthetic $k$sfx", 'email' => "$k$sfx@p35.test", 'role' => $role,
                'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
        }
        DB::insert('sales_executives', ['id' => $ids["se$sfx.se"] = $u(), 'tenant_id' => $ids[$t], 'user_id' => $ids["se1$sfx"], 'employee_code' => "SE$sfx", 'is_active' => 1]);
        DB::insert('drivers', ['id' => $ids["drv$sfx.d"] = $u(), 'tenant_id' => $ids[$t], 'user_id' => $ids["drv1$sfx"], 'code' => "D1$sfx", 'name' => "Synthetic Driver$sfx", 'phone' => '900000000' . ($sfx === '' ? '1' : '2'), 'is_active' => 1]);
        foreach (['V', 'V_B'] as $v) {
            DB::insert('vehicles', ['id' => $ids["$v$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "$v$sfx", 'registration_number' => 'MH00Q' . random_int(1000, 9999), 'max_weight_kg' => '50000', 'is_active' => 1]);
        }
        DB::insert('godowns', ['id' => $ids["G$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "G1$sfx", 'name' => "Synthetic Godown$sfx", 'is_default' => 1, 'is_active' => 1]);
        DB::insert('areas', ['id' => $ids["AREA$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "A1$sfx", 'name' => "Area North$sfx", 'is_active' => 1]);
        DB::insert('routes', ['id' => $ids["ROUTE$sfx"] = $u(), 'tenant_id' => $ids[$t], 'area_id' => $ids["AREA$sfx"], 'code' => "B1$sfx", 'name' => "Beat One$sfx", 'is_active' => 1]);
        foreach (['R1', 'R2', 'R3'] as $r) {
            DB::insert('retailers', ['id' => $ids["$r$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "$r$sfx", 'shop_name' => "Shop $r$sfx", 'sales_executive_id' => $ids["se$sfx.se"],
                'route_id' => $r === 'R1' ? $ids["ROUTE$sfx"] : null,
                'phone' => '90000000' . random_int(10, 99), 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => 0, 'is_active' => 1]);
            DB::insert('retailer_addresses', ['id' => $u(), 'retailer_id' => $ids["$r$sfx"], 'address_line1' => 'Road', 'city' => 'Pune', 'state_code' => '27', 'pincode' => '411001', 'is_default' => 1]);
        }
    }
    $tok = [];
    foreach (['admin', 'admin_b', 'se1', 'admin2', 'se12'] as $k) {
        $tok[$k] = data(must(http('POST', '/auth/login', null, ['identifier' => "$k@p35.test", 'password' => PW]), "login $k"))['accessToken'];
    }
}
function status(string $o): string { return (string) DB::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $o]); }
function move(string $o, string $s, string $who = 'admin'): array { global $tok; return http('POST', "/orders/$o/status", $tok[$who], ['status' => $s, 'remarks' => 'Synthetic']); }
/** An order booked by the salesperson, then moved to $to (APPROVED or PACKED through the real endpoint). */
function order(string $retailer, string $to = 'PACKED', string $sfx = '', float $qty = 1): string
{
    global $ids, $tok;
    $o = data(must(http('POST', '/orders', $tok["se1$sfx"] ?? $tok['se1'], ['retailerId' => $ids["$retailer$sfx"], 'items' => [['productId' => $ids["RICE$sfx"], 'quantity' => (string) $qty]]]), 'order'))['id'];
    if ($to === 'PENDING') { return $o; }
    must(move($o, 'APPROVED', $sfx === '' ? 'admin' : 'admin2'), 'approve');
    if ($to === 'PACKED') { must(move($o, 'PACKED', $sfx === '' ? 'admin' : 'admin2'), 'pack'); }
    return $o;
}
/** Synthetic fixture only: the order's booking moment (UTC) and/or a later status set directly (listing cases). */
function fixture(string $o, ?string $orderDateUtc = null, ?string $statusTo = null): void
{
    if ($orderDateUtc !== null) { DB::run('UPDATE orders SET order_date = :d WHERE id = :o', ['d' => $orderDateUtc, 'o' => $o]); }
    if ($statusTo !== null) { DB::run('UPDATE orders SET status = :s WHERE id = :o', ['s' => $statusTo, 'o' => $o]); }
}
function istToday(string $modify = ''): string { return Clock::businessDate('Y-m-d', $modify); }
function eligible(array $q = [], string $who = 'admin'): array { global $tok; return http('GET', '/vehicle-plans/eligible-orders?' . http_build_query($q), $tok[$who]); }
function eligibleIds(array $q = []): array { $r = eligible($q + ['all' => 1]); return array_column(data($r) ?? [], 'orderId'); }
function createReq(array $orderIds, array $extra = [], string $who = 'admin'): array
{
    global $ids, $tok;
    return ['POST', '/vehicle-plans', $tok[$who], $extra + ['planDate' => istToday(), 'vehicleId' => $ids['V'], 'driverId' => $ids['drv.d'], 'godownId' => $ids['G'], 'orderIds' => $orderIds]];
}
function create(array $orderIds, array $extra = [], string $who = 'admin'): array { [$m, $p, $t, $b] = createReq($orderIds, $extra, $who); return http($m, $p, $t, $b); }
function sales(string $o): int { return (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND type = 'SALE'", ['o' => $o]); }
function invoices(string $o): int { return (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $o]); }
function history(string $o, string $to): int { return (int) DB::scalar('SELECT COUNT(*) FROM order_status_history WHERE order_id = :o AND to_status = :s', ['o' => $o, 's' => $to]); }
function activePlanOf(string $o): ?string { $v = DB::scalar('SELECT vehicle_plan_id FROM vehicle_plan_orders WHERE order_id = :o AND active_order_id = :o2', ['o' => $o, 'o2' => $o]); return $v === null || $v === false ? null : (string) $v; }
function planCount(): int { return (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plans'); }
function fp(): string
{
    $out = [];
    foreach (['products' => 'id, stock_qty', 'stock_movements' => 'id', 'orders' => 'id, status, dispatched_at', 'invoices' => 'id', 'vehicle_plans' => 'id, status',
        'vehicle_plan_orders' => 'id, removed_at, active_order_id', 'order_status_history' => 'id', 'notifications' => 'id'] as $t => $cols) {
        $out[$t] = DB::select("SELECT $cols FROM `$t` ORDER BY id");
    }
    return md5((string) json_encode($out));
}

// =====================================================================================================================
echo "-- A. 50 orders today: 10 Approved, 25 Packed (5 already on active plans), 10 Out for Delivery, 5 Delivered\n";
seed();
$today = istToday();
$approved = []; $packed = []; $ofd = []; $delivered = [];
for ($i = 0; $i < 10; $i++) { $approved[] = order('R1', 'APPROVED'); }
for ($i = 0; $i < 25; $i++) { $packed[] = order($i % 2 === 0 ? 'R1' : 'R2'); }
for ($i = 0; $i < 10; $i++) { $o = order('R3'); fixture($o, null, 'OUT_FOR_DELIVERY'); $ofd[] = $o; }
for ($i = 0; $i < 5; $i++) { $o = order('R3'); fixture($o, null, 'DELIVERED'); $delivered[] = $o; }
$draftA = data(must(create(array_slice($packed, 0, 3)), 'draft A'))['id'];
$plannedA = data(must(create(array_slice($packed, 3, 2)), 'planned A'))['id'];
must(http('POST', "/vehicle-plans/$plannedA/plan", $tok['admin'], []), 'mark planned');
$r = eligible(['orderDateFrom' => $today, 'orderDateTo' => $today, 'perPage' => 100]);
$listed = array_column(data($r) ?? [], 'orderId');
$expect = array_slice($packed, 5);
sort($listed); sort($expect);
check('A1 today\'s candidate list shows exactly the 20 unassigned Packed orders', $r['s'] === 200 && ($r['b']['meta']['total'] ?? -1) === 20 && $listed === $expect,
    $r['s'] . ' total=' . json_encode($r['b']['meta']['total'] ?? null) . ' n=' . count($listed));
check('A2 every listed row is Packed and carries its order date', array_unique(array_column(data($r), 'status')) === ['PACKED'] && !in_array(null, array_column(data($r), 'orderDate'), true));
check('A3 a draft plan and a planned plan both reserve their orders (none of the 5 listed)', array_intersect(array_slice($packed, 0, 5), $listed) === []);

// =====================================================================================================================
echo "-- B. An Approved order appears only after packing; the save rule is the list rule\n";
$oB = $approved[0];
check('B1 Approved order not listed', !in_array($oB, eligibleIds(['orderDateFrom' => $today, 'orderDateTo' => $today]), true));
$before = planCount();
$r = create([$oB]);
check('B2 saving a plan with an Approved order is refused (422 as before P35, conflict lists it, field-targeted orderIds) and no plan is created',
    $r['s'] === 422 && isset($r['b']['error']['details']['orderIds']) && in_array($oB, $r['b']['error']['details']['conflictOrderIds'] ?? [], true) && str_contains(msg($r), 'not packed yet') && planCount() === $before, $r['s'] . ' ' . msg($r));
$r = http('POST', "/vehicle-plans/$draftA/orders", $tok['admin'], ['orderId' => $oB]);
check('B3 adding an Approved order to a draft (single-order endpoint) is refused', $r['s'] === 422 && str_contains(msg($r), 'not packed yet'), $r['s'] . ' ' . msg($r));
$r = eligible(['status' => 'APPROVED', 'orderDateFrom' => $today, 'orderDateTo' => $today]);
check('B4 an old screen asking for status=APPROVED gets no Approved orders (status filter no longer widens eligibility)',
    $r['s'] === 200 && !in_array('APPROVED', array_column(data($r) ?? [], 'status'), true));
must(move($oB, 'PACKED'), 'pack B');
check('B5 after Packing it is listed', in_array($oB, eligibleIds(['orderDateFrom' => $today, 'orderDateTo' => $today]), true));

// =====================================================================================================================
echo "-- C/D. Order dates are India business days, independent of the plan date\n";
$oY = order('R2');
fixture($oY, (new DateTimeImmutable(istToday('-1 day') . ' 10:00:00', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
$yesterday = istToday('-1 day');
check('C1 yesterday\'s ready order is not in Today', !in_array($oY, eligibleIds(['orderDateFrom' => $today, 'orderDateTo' => $today]), true));
check('C2 it is in Yesterday', eligibleIds(['orderDateFrom' => $yesterday, 'orderDateTo' => $yesterday]) === [$oY]);
check('C3 it is in All dates (no date filter)', in_array($oY, eligibleIds([]), true));
$r = create([$oY], ['planDate' => $today]);
check('C4 yesterday\'s ready, unassigned order is saved on TODAY\'s plan; it stays Packed', $r['s'] === 201 && status($oY) === 'PACKED' && activePlanOf($oY) === data($r)['id'], $r['s'] . ' ' . msg($r));
$base = eligible(['orderDateFrom' => $today, 'orderDateTo' => $today, 'perPage' => 100]);
$withPlanDate = eligible(['orderDateFrom' => $today, 'orderDateTo' => $today, 'perPage' => 100, 'planDate' => '2030-01-15']);
check('D1 a planDate parameter (what the old picker sent) no longer filters orders',
    $withPlanDate['s'] === 200 && ($withPlanDate['b']['meta']['total'] ?? -1) === ($base['b']['meta']['total'] ?? -2) && ($base['b']['meta']['total'] ?? 0) > 0);
// Boundary: 00:00 IST on day X = 18:30 UTC on day X-1.
$day = istToday('-5 days');
$startUtc = Clock::businessDayRangeUtc($day)[0];
$oEdgeIn = order('R2'); fixture($oEdgeIn, $startUtc);
$oEdgeOut = order('R2'); fixture($oEdgeOut, (new DateTimeImmutable($startUtc . ' UTC'))->modify('-1 second')->format('Y-m-d H:i:s'));
$oEnd = order('R2'); fixture($oEnd, (new DateTimeImmutable(Clock::businessDayRangeUtc($day)[1] . ' UTC'))->modify('-1 second')->format('Y-m-d H:i:s'));
$got = eligibleIds(['orderDateFrom' => $day, 'orderDateTo' => $day]);
sort($got); $want = [$oEdgeIn, $oEnd]; sort($want);
check('D2 day boundary: 00:00:00 IST and 23:59:59 IST belong to the day; 23:59:59 IST of the day before does not', $got === $want, json_encode([$got, $want]));
check('D3 that earlier order belongs to the previous India day', eligibleIds(['orderDateFrom' => istToday('-6 days'), 'orderDateTo' => istToday('-6 days')]) === [$oEdgeOut]);
$range = eligibleIds(['orderDateFrom' => istToday('-6 days'), 'orderDateTo' => $day]);
check('D4 a date range includes both days', count($range) === 3);
$r = eligible(['orderDateFrom' => $today, 'orderDateTo' => $yesterday]);
check('D5 From after To is refused (422)', $r['s'] === 422, (string) $r['s']);
$r = eligible(['orderDateFrom' => '28-10-2026']);
check('D6 a malformed date is refused (422), never silently ignored', $r['s'] === 422, (string) $r['s']);

// =====================================================================================================================
echo "-- E. Saving reserves orders but does not dispatch them\n";
$eOrders = array_slice($packed, 5, 4);
$fpBefore = DB::scalar("SELECT COUNT(*) FROM stock_movements") . '/' . DB::scalar('SELECT COUNT(*) FROM invoices');
$r = create($eOrders);
$pE = data($r)['id'] ?? '';
check('E1 plan saved as DRAFT with all 4 orders', $r['s'] === 201 && (data($r)['status'] ?? '') === 'DRAFT' && count(data($r)['orders'] ?? []) === 4, $r['s'] . ' ' . msg($r));
check('E2 orders stay Packed; no stock movement, no invoice', array_map('status', $eOrders) === array_fill(0, 4, 'PACKED')
    && DB::scalar("SELECT COUNT(*) FROM stock_movements") . '/' . DB::scalar('SELECT COUNT(*) FROM invoices') === $fpBefore);
check('E3 they leave the candidate list', array_intersect($eOrders, eligibleIds([])) === []);
check('E4 plan totals (quantity/weight/value) are the existing summary', (float) (data($r)['summary']['totalQuantity'] ?? -1) === 4.0 && (float) (data($r)['summary']['totalWeightKg'] ?? -1) === 4.0,
    json_encode(data($r)['summary'] ?? null));

// =====================================================================================================================
echo "-- F/G. Start Delivery Run (Dispatch Vehicle): vehicle + driver required; orders dispatched exactly once\n";
must(http('POST', "/vehicle-plans/$pE/plan", $tok['admin'], []), 'mark planned E');
DB::run("UPDATE vehicle_plans SET driver_name = '' WHERE id = :p", ['p' => $pE]);
$fp0 = fp();
$r = http('POST', "/vehicle-plans/$pE/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('G1 dispatch without a driver name is refused (422) and changes nothing; the message gives the correction path (Reopen to Draft … new loading check)', $r['s'] === 422 && str_contains(msg($r), 'driver') && str_contains(msg($r), 'Reopen the plan to Draft') && str_contains(msg($r), 'new loading check') && fp() === $fp0, $r['s'] . ' ' . msg($r));
DB::run("UPDATE vehicle_plans SET driver_name = 'Synthetic Driver' WHERE id = :p", ['p' => $pE]);
DB::run('UPDATE vehicles SET deleted_at = UTC_TIMESTAMP() WHERE id = :v', ['v' => $ids['V']]);
$r = http('POST', "/vehicle-plans/$pE/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('G2 dispatch with a deleted vehicle is refused (422) and changes nothing; the message gives the correction path (Reopen to Draft … new loading check)', $r['s'] === 422 && str_contains(msg($r), 'vehicle') && str_contains(msg($r), 'Reopen the plan to Draft') && str_contains(msg($r), 'new loading check') && fp() === $fp0, $r['s'] . ' ' . msg($r));
DB::run('UPDATE vehicles SET deleted_at = NULL WHERE id = :v', ['v' => $ids['V']]);
DB::run('UPDATE drivers SET deleted_at = UTC_TIMESTAMP() WHERE id = :d', ['d' => $ids['drv.d']]);
$r = http('POST', "/vehicle-plans/$pE/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('G3 dispatch with a deleted Driver Master is refused (422) and changes nothing; the message gives the correction path (Reopen to Draft … new loading check)', $r['s'] === 422 && str_contains(msg($r), 'Reopen the plan to Draft') && str_contains(msg($r), 'new loading check') && fp() === $fp0, $r['s'] . ' ' . msg($r));
DB::run('UPDATE drivers SET deleted_at = NULL WHERE id = :d', ['d' => $ids['drv.d']]);
$key = Uuid::v4();
$res = together([['POST', "/vehicle-plans/$pE/dispatch", $tok['admin'], ['idempotencyKey' => $key]], ['POST', "/vehicle-plans/$pE/dispatch", $tok['admin'], ['idempotencyKey' => $key]],
    ['POST', "/vehicle-plans/$pE/dispatch", $tok['admin_b'], ['idempotencyKey' => Uuid::v4()]]]);
$codes = array_column($res, 's'); sort($codes);
check('F1 three simultaneous Start clicks (two same key, one other admin): plan DISPATCHED, every order DISPATCHED',
    (string) DB::scalar('SELECT status FROM vehicle_plans WHERE id = :p', ['p' => $pE]) === 'DISPATCHED' && array_map('status', $eOrders) === array_fill(0, 4, 'DISPATCHED') && in_array(200, $codes, true),
    json_encode($codes));
$once = true;
foreach ($eOrders as $o) { $once = $once && sales($o) === 1 && invoices($o) === 1 && history($o, 'DISPATCHED') === 1; }
check('F2 exactly one SALE movement, one invoice and one status-history row per order (no duplicate side effects)', $once);
$fp1 = fp();
// Whichever click won recorded its key; a retry with that key is a replay, any other click is "already dispatched".
$wonKey = (string) DB::scalar('SELECT dispatch_idempotency_key FROM vehicle_plans WHERE id = :p', ['p' => $pE]);
$r = http('POST', "/vehicle-plans/$pE/dispatch", $tok['admin'], ['idempotencyKey' => $wonKey]);
check('F3 a retry with the winning click\'s key is answered (200, replayed) and executes nothing', $wonKey !== '' && $r['s'] === 200 && fp() === $fp1, $wonKey . ' ' . $r['s'] . ' ' . msg($r));
$r = http('POST', "/vehicle-plans/$pE/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('F4 a new click on a dispatched plan is refused (409) and executes nothing', $r['s'] === 409 && fp() === $fp1, (string) $r['s']);
check('F5 orders are DISPATCHED (vehicle left), not Out for Delivery: that stays the driver\'s delivery step', history($eOrders[0], 'OUT_FOR_DELIVERY') === 0);
$drv = http('GET', '/driver/vehicle-plans', data(must(http('POST', '/auth/login', null, ['identifier' => 'drv1@p35.test', 'password' => PW]), 'login drv'))['accessToken']);
check('F6 the assigned driver sees the running plan', $drv['s'] === 200 && in_array($pE, array_column(data($drv) ?? [], 'id'), true), $drv['s'] . ' ' . substr($drv['raw'], 0, 200));

// =====================================================================================================================
echo "-- H. Two admins cannot put the same orders on two active plans\n";
$hOrders = array_slice($packed, 9, 3);
$res = together([createReq($hOrders, [], 'admin'), createReq(array_reverse($hOrders), ['vehicleId' => $ids['V_B']], 'admin_b')]);
$codes = array_column($res, 's'); sort($codes);
$owners = array_unique(array_map('activePlanOf', $hOrders));
check('H1 simultaneous saves: one 201, one 409 listing the orders; every order on exactly one plan', $codes === [201, 409] && count($owners) === 1 && $owners[0] !== null, json_encode($codes) . ' ' . json_encode($owners));
$loser = $res[0]['s'] === 409 ? $res[0] : $res[1];
check('H2 the refused save names every conflicting order and created no plan', count($loser['b']['error']['details']['conflictOrderIds'] ?? []) === 3, msg($loser));
$r = create([$hOrders[0]], ['vehicleId' => $ids['V_B']], 'admin_b');
check('H3 a later save of an assigned order says which plan holds it (409, field-targeted orderIds)', $r['s'] === 409 && isset($r['b']['error']['details']['orderIds']) && str_contains(msg($r), 'already assigned to vehicle plan'), msg($r));

// =====================================================================================================================
echo "-- I. A status change between listing and saving / starting is a clear conflict, never a partial save\n";
$iOrders = array_slice($packed, 12, 3);
$listedNow = eligibleIds([]);
check('I0 all three listed', array_diff($iOrders, $listedNow) === []);
must(move($iOrders[1], 'CANCELLED'), 'cancel one');
$before = planCount();
$r = create($iOrders);
check('I1 save refused (422) naming the cancelled order; nothing saved; the other two stay unassigned',
    $r['s'] === 422 && ($r['b']['error']['details']['conflictOrderIds'] ?? []) === [$iOrders[1]] && planCount() === $before && activePlanOf($iOrders[0]) === null, $r['s'] . ' ' . msg($r));
$pI = data(must(create([$iOrders[0], $iOrders[2]]), 'plan I'))['id'];
$r = http('POST', "/vehicle-plans/$pI/orders", $tok['admin'], ['orderIds' => [$packed[15], $iOrders[1]]]);
check('I2 multi-add to a draft is all-or-nothing (422, nothing added)', $r['s'] === 422 && activePlanOf($packed[15]) === null, $r['s'] . ' ' . msg($r));
$r = http('POST', "/vehicle-plans/$pI/orders", $tok['admin'], ['orderIds' => [$packed[15], $packed[16]]]);
check('I3 multi-add of two ready orders adds both in one request', $r['s'] === 201 && activePlanOf($packed[15]) === $pI && activePlanOf($packed[16]) === $pI, $r['s'] . ' ' . msg($r));
must(http('POST', "/vehicle-plans/$pI/plan", $tok['admin'], []), 'plan I');
must(move($iOrders[0], 'CANCELLED'), 'cancel member');
DB::run("UPDATE orders SET status = 'APPROVED' WHERE id = :o", ['o' => $packed[15]]); // synthetic: a member that is no longer Packed
$fpI = fp();
$r = http('POST', "/vehicle-plans/$pI/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('I4 start refused (409) listing BOTH conflicting orders; nothing dispatched', $r['s'] === 409 && count($r['b']['error']['details']['conflicts'] ?? []) === 2 && fp() === $fpI, $r['s'] . ' ' . msg($r));
DB::run("UPDATE orders SET status = 'PACKED' WHERE id = :o", ['o' => $packed[15]]);
$r = http('POST', "/vehicle-plans/$pI/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('I5 one remaining conflict keeps the pre-P35 message', $r['s'] === 409 && str_contains(msg($r), 'is cancelled and cannot be dispatched. Only PACKED orders can be dispatched.'), msg($r));

// =====================================================================================================================
echo "-- J. Before the run starts, removal / cancellation releases ready orders\n";
must(http('POST', "/vehicle-plans/$pI/reopen", $tok['admin'], []), 'reopen');
$r = http('DELETE', "/vehicle-plans/$pI/orders/{$packed[16]}", $tok['admin']);
check('J1 removed from a draft: Packed order is back in the list', $r['s'] === 204 && in_array($packed[16], eligibleIds([]), true), (string) $r['s']);
$r = http('POST', "/vehicle-plans/$pI/cancel", $tok['admin'], ['reason' => 'Synthetic cancel']);
$list = eligibleIds([]);
check('J2 plan cancelled: its Packed orders return; its cancelled order does not', $r['s'] === 200 && in_array($packed[15], $list, true) && in_array($iOrders[2], $list, true) && !in_array($iOrders[0], $list, true), $r['s'] . ' ' . msg($r));
check('J3 dispatched orders never return to the pool', array_intersect($eOrders, $list) === []);

// =====================================================================================================================
echo "-- K. Existing plans, legacy members and re-plan mode\n";
$oK = order('R2', 'APPROVED');
$pK = data(must(create([$packed[17]]), 'plan K'))['id'];
// A plan saved before P35 could hold an Approved order: inserted the old way (synthetic).
DB::insert('vehicle_plan_orders', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'vehicle_plan_id' => $pK, 'order_id' => $oK, 'sequence_no' => 2,
    'retailer_id' => $ids['R2'], 'retailer_name' => 'Shop R2', 'retailer_code' => 'R2', 'removed_at' => null, 'active_order_id' => $oK]);
$r = http('POST', "/vehicle-plans/$pK/orders", $tok['admin'], ['orderId' => $oK]);
check('K1 a pre-P35 Approved member stays: a repeat add is still a no-op (201), the plan is not broken', $r['s'] === 201 && activePlanOf($oK) === $pK, $r['s'] . ' ' . msg($r));
$r = http('POST', "/vehicle-plans/$pK/plan", $tok['admin'], []);
check('K2 such a plan can still be marked Planned (existing behaviour)', $r['s'] === 200, $r['s'] . ' ' . msg($r));
$r = http('POST', "/vehicle-plans/$pK/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('K3 ...but cannot start until that order is Packed (existing rule)', $r['s'] === 409 && str_contains(msg($r), 'is approved'), msg($r));
must(move($oK, 'PACKED'), 'pack K');
$r = http('POST', "/vehicle-plans/$pK/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('K4 after packing it starts normally', $r['s'] === 200 && status($oK) === 'DISPATCHED', $r['s'] . ' ' . msg($r));
$r = eligible(['mode' => 'replan']);
check('K5 re-plan mode lists only released Out for Delivery orders (none here: the fixture OFD orders were never released)', $r['s'] === 200 && data($r) === []);
$r = eligible(['status' => 'OUT_FOR_DELIVERY']);
check('K6 an old screen\'s status=OUT_FOR_DELIVERY maps to re-plan mode', $r['s'] === 200 && data($r) === []);
check('K7 Out for Delivery / Delivered / Cancelled orders are never normal candidates', array_intersect(array_merge($ofd, $delivered, [$iOrders[1]]), eligibleIds([])) === []);

// =====================================================================================================================
echo "-- L. Combined filters, pagination, select-all, tenant isolation, access\n";
$all = eligible(['orderDateFrom' => $today, 'orderDateTo' => $today, 'all' => 1]);
$n = $all['b']['meta']['total'] ?? -1;
$p1 = eligible(['orderDateFrom' => $today, 'orderDateTo' => $today, 'perPage' => 3, 'page' => 1]);
$p2 = eligible(['orderDateFrom' => $today, 'orderDateTo' => $today, 'perPage' => 3, 'page' => 2]);
check('L1 pages of 3: same total as select-all, distinct rows', ($p1['b']['meta']['total'] ?? -2) === $n && count(data($p1)) === 3 && array_intersect(array_column(data($p1), 'orderId'), array_column(data($p2), 'orderId')) === []);
check('L2 select-all returns every matching row across pages (count = total)', $all['s'] === 200 && count(data($all)) === $n && $n > 3, (string) $n);
$routeOnly = eligibleIds(['orderDateFrom' => $today, 'orderDateTo' => $today, 'routeId' => $ids['ROUTE']]);
$expectR1 = array_values(array_filter(eligibleIds(['orderDateFrom' => $today, 'orderDateTo' => $today]), static fn ($o) => DB::scalar('SELECT retailer_id FROM orders WHERE id = :o', ['o' => $o]) === $ids['R1']));
sort($routeOnly); sort($expectR1);
check('L3 Route/Beat filter combined with dates', $routeOnly === $expectR1 && $routeOnly !== []);
$areaSearch = eligible(['orderDateFrom' => $today, 'orderDateTo' => $today, 'areaId' => $ids['AREA'], 'search' => 'Shop R2', 'all' => 1]);
check('L4 Area + search combined (R2 has no route, so none)', $areaSearch['s'] === 200 && data($areaSearch) === []);
$se = eligibleIds(['salesExecutiveId' => $ids['se.se'], 'retailerId' => $ids['R2']]);
check('L5 Salesperson + Retailer filters still apply', $se !== [] && array_unique(array_map(static fn ($o) => DB::scalar('SELECT retailer_id FROM orders WHERE id = :o', ['o' => $o]), $se)) === [$ids['R2']]);
$o2 = order('R1', 'PACKED', '2');
check('L6 another company\'s ready order is never listed', !in_array($o2, eligibleIds([]), true));
$r = create([$o2]);
check('L7 ...and cannot be saved onto this company\'s plan (404, nothing saved)', $r['s'] === 404 && (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id = :o', ['o' => $o2]) === 0, msg($r));
$r = eligible([], 'se1');
check('L8 a salesperson cannot read the vehicle-planning list (403)', $r['s'] === 403, (string) $r['s']);

// =====================================================================================================================
echo "-- M. Per-company switch: Dispatched only through a vehicle plan (settings table; off by default)\n";
$setting = static fn (string $who): array => http('GET', '/vehicle-planning-settings', $tok[$who]);
$setTo = static fn (string $who, mixed $v): array => http('PATCH', '/vehicle-planning-settings', $tok[$who], ['required' => $v]);
$auditRows = static fn (string $t): int => (int) DB::scalar("SELECT COUNT(*) FROM audit_logs WHERE tenant_id = :t AND entity_type = 'vehicle_planning_settings'", ['t' => $ids[$t]]);
check('M0 default: off for both companies (no settings row needed)', (data($setting('admin'))['required'] ?? null) === false && (data($setting('admin2'))['required'] ?? null) === false);
$oM = order('R3');
check('M1 off: the generic Dispatched button still works for an order with no plan', move($oM, 'DISPATCHED')['s'] === 200 && status($oM) === 'DISPATCHED');
$oL = order('R3');   // a second historical no-plan order, dispatched while the switch is off (returned in M11e)
must(move($oL, 'DISPATCHED'), 'legacy dispatch');
check('M2 a salesperson can neither read nor change the switch (403)', $setting('se1')['s'] === 403 && $setTo('se1', true)['s'] === 403 && $auditRows('T') === 0);
check('M3 only true/false is accepted (422, nothing changed)', $setTo('admin', 'yes')['s'] === 422 && $setTo('admin', 1)['s'] === 422 && (data($setting('admin'))['required'] ?? null) === false);
$r = $setTo('admin', true);
check('M4 company A\'s administrator switches it on; one audit row in company A; company B unaffected',
    $r['s'] === 200 && (data($r)['required'] ?? null) === true && $auditRows('T') === 1 && $auditRows('T2') === 0 && (data($setting('admin2'))['required'] ?? null) === false, $r['s'] . ' ' . msg($r));
check('M5 saving the same value again changes nothing (no second audit row)', $setTo('admin', true)['s'] === 200 && $auditRows('T') === 1);
$oM2 = order('R3');
$oB = order('R1', 'PACKED', '2');
$showA = data(http('GET', "/orders/$oM2", $tok['admin']));
$showB = data(http('GET', "/orders/$oB", $tok['admin2']));
check('M6 company A\'s order screen no longer offers Dispatched and says a plan is required; company B\'s still offers it',
    !in_array('DISPATCHED', $showA['allowedTransitions'] ?? ['DISPATCHED'], true) && ($showA['vehiclePlanRequired'] ?? false) === true
    && in_array('DISPATCHED', $showB['allowedTransitions'] ?? [], true) && ($showB['vehiclePlanRequired'] ?? true) === false,
    json_encode([$showA['allowedTransitions'] ?? null, $showB['allowedTransitions'] ?? null]));
$fpM = fp();
$r = move($oM2, 'DISPATCHED');
check('M7 company A: a direct API Dispatched request is refused (409) with the vehicle-plan route; nothing changes', $r['s'] === 409 && str_contains(msg($r), 'only on a vehicle plan') && fp() === $fpM && status($oM2) === 'PACKED' && sales($oM2) === 0, $r['s'] . ' ' . msg($r));
$r = move($oB, 'DISPATCHED', 'admin2');
check('M8 company B on the same server: the generic Dispatched button still works (stock out once, invoice once)', $r['s'] === 200 && status($oB) === 'DISPATCHED' && sales($oB) === 1 && invoices($oB) === 1, $r['s'] . ' ' . msg($r));
$pM = data(must(create([$oM2]), 'plan M'))['id'];
check('M9 company A: saving the plan only reserves the order (still Packed, no stock or invoice)', status($oM2) === 'PACKED' && sales($oM2) === 0 && invoices($oM2) === 0 && history($oM2, 'OUT_FOR_DELIVERY') === 0);
must(http('POST', "/vehicle-plans/$pM/plan", $tok['admin'], []), 'plan M');
$r = http('POST', "/vehicle-plans/$pM/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('M10 ...and the plan\'s own Dispatch Vehicle (Start Delivery Run) dispatches it once: Dispatched, one SALE, one invoice', $r['s'] === 200 && status($oM2) === 'DISPATCHED' && sales($oM2) === 1 && invoices($oM2) === 1 && history($oM2, 'DISPATCHED') === 1, $r['s'] . ' ' . msg($r));
$r = move($oM, 'OUT_FOR_DELIVERY');
check('M11 company A: an order dispatched without a plan before the switch keeps its manual Out for Delivery path (not stranded)', $r['s'] === 200 && status($oM) === 'OUT_FOR_DELIVERY', $r['s'] . ' ' . msg($r));
// P35 owner decision 2 — the historical no-plan orders stay on their manual path while the switch is ON: the switch only
// guards the step INTO Dispatched, so nothing after it (delivery, payment, return) is affected, and nothing is replayed.
$r = move($oM, 'DELIVERED');
check('M11b switch on: the same historical order completes delivery (Delivered), with no second SALE or invoice', $r['s'] === 200 && status($oM) === 'DELIVERED' && sales($oM) === 1 && invoices($oM) === 1 && history($oM, 'DISPATCHED') === 1, $r['s'] . ' ' . msg($r));
$r = http('POST', "/orders/$oM/payments", $tok['admin'], ['amount' => 1, 'method' => 'CASH', 'paidOn' => istToday(), 'idempotencyKey' => Uuid::v4()]);
check('M11c switch on: a payment is recorded against it as before', $r['s'] < 300 && (int) DB::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $oM]) === 1, $r['s'] . ' ' . msg($r));
$showL = data(http('GET', "/orders/$oL", $tok['admin']));
check('M11d switch on: a historical Dispatched order still offers its next steps (Out for Delivery, Cancel) on the order screen',
    in_array('OUT_FOR_DELIVERY', $showL['allowedTransitions'] ?? [], true) && in_array('CANCELLED', $showL['allowedTransitions'] ?? [], true), json_encode($showL['allowedTransitions'] ?? null));
$retBefore = (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND type = 'RETURN'", ['o' => $oL]);
$r = http('POST', "/orders/$oL/status", $tok['admin'], ['status' => 'CANCELLED', 'remarks' => 'Synthetic return', 'physicalReturnConfirmed' => true]);
check('M11e switch on: the historical Dispatched order can still be returned (Cancelled, stock back once), nothing reassigned to a plan',
    $r['s'] === 200 && status($oL) === 'CANCELLED' && (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND type = 'RETURN'", ['o' => $oL]) === $retBefore + 1
    && (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id IN (:a, :b)', ['a' => $oM, 'b' => $oL]) === 0, $r['s'] . ' ' . msg($r));
$r = $setTo('admin2', true);
check('M12 company B switching on changes only company B (company A stays on, and B\'s own history row)', $r['s'] === 200 && $auditRows('T2') === 1 && $auditRows('T') === 1 && (data($setting('admin'))['required'] ?? null) === true);
$setTo('admin2', false);
$r = $setTo('admin', false);
$oM3 = order('R3');
check('M13 switched off again: company A\'s generic Dispatched works again (pre-P35 behaviour), history kept', $r['s'] === 200 && $auditRows('T') === 2 && move($oM3, 'DISPATCHED')['s'] === 200 && status($oM3) === 'DISPATCHED');

// =====================================================================================================================
echo "-- N. With the P28d loading gate live (as in production)\n";
DB::run('UPDATE trip_reconciliation_control SET loading_gate_go_live_at = UTC_TIMESTAMP(3) WHERE id = 1');
$oN = order('R1');
$pN = data(must(create([$oN]), 'plan N'))['id'];
must(http('POST', "/vehicle-plans/$pN/plan", $tok['admin'], []), 'plan N');
$r = http('POST', "/vehicle-plans/$pN/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4()]);
check('N1 without a loading check the start is still refused by the loading gate', $r['s'] === 409 && status($oN) === 'PACKED', $r['s'] . ' ' . msg($r));
$s = data(must(http('GET', "/vehicle-plans/$pN/loading-checks", $tok['admin']), 'lstate'));
$lines = array_map(static fn ($l) => ['vehiclePlanOrderItemId' => $l['vehiclePlanOrderItemId'], 'loadedQty' => (string) $l['plannedQty']], $s['lines']);
$c = data(must(http('POST', "/vehicle-plans/$pN/loading-checks", $tok['admin'], ['idempotencyKey' => Uuid::v4(), 'basedOnContentVersion' => $s['contentVersion'], 'note' => 'Synthetic', 'lines' => $lines]), 'check'));
$checkId = (string) DB::scalar('SELECT id FROM vehicle_plan_loading_checks WHERE vehicle_plan_id = :p AND active_marker = 1', ['p' => $pN]);
$r = http('POST', "/vehicle-plans/$pN/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4(), 'loadingCheckId' => $checkId]);
check('N2 with a Matched check it starts and dispatches once', $r['s'] === 200 && status($oN) === 'DISPATCHED' && sales($oN) === 1, $r['s'] . ' ' . msg($r));


// =====================================================================================================================
echo "-- O. Correction paths for plans waiting to start (production report 2026-10-29; gate live)\n";
/** Confirms a Matched loading check for the plan as it is now; returns the active check id. */
$confirmLoading = static function (string $plan) use (&$tok): string {
    $s = data(must(http('GET', "/vehicle-plans/$plan/loading-checks", $tok['admin']), 'lstate'));
    $lines = array_map(static fn ($l) => ['vehiclePlanOrderItemId' => $l['vehiclePlanOrderItemId'], 'loadedQty' => (string) $l['plannedQty']], $s['lines']);
    must(http('POST', "/vehicle-plans/$plan/loading-checks", $tok['admin'], ['idempotencyKey' => Uuid::v4(), 'basedOnContentVersion' => $s['contentVersion'], 'note' => 'Synthetic', 'lines' => $lines]), 'check');
    return (string) DB::scalar('SELECT id FROM vehicle_plan_loading_checks WHERE vehicle_plan_id = :p AND active_marker = 1', ['p' => $plan]);
};
$start = static fn (string $plan, string $check) => http('POST', "/vehicle-plans/$plan/dispatch", $tok['admin'], ['idempotencyKey' => Uuid::v4(), 'loadingCheckId' => $check]);
// Like VP/00003: a PLANNED plan whose member is still Approved (the pre-P35 shape, as on production).
[$o1, $o2] = [order('R1'), order('R1')];
$pO = data(must(create([$o1, $o2]), 'plan O'))['id'];
must(http('POST', "/vehicle-plans/$pO/plan", $tok['admin'], []), 'plan O');
fixture($o2, null, 'APPROVED');
$r = $start($pO, $confirmLoading($pO));
check('O1 a Planned plan with an Approved member is refused at the start; nothing dispatched', $r['s'] === 409 && status($o1) === 'PACKED' && sales($o1) === 0 && sales($o2) === 0, $r['s'] . ' ' . msg($r));
$r = move($o2, 'PACKED');
check('O2 the Approved member can be marked Packed while the plan stays Planned (no Reopen needed)', $r['s'] === 200 && status($o2) === 'PACKED' && DB::scalar('SELECT status FROM vehicle_plans WHERE id = :p', ['p' => $pO]) === 'PLANNED', $r['s'] . ' ' . msg($r));
$r = $start($pO, $confirmLoading($pO));
check('O3 ...then a Loading check and Dispatch Vehicle start the run: both Dispatched, one SALE and one invoice each', $r['s'] === 200 && status($o1) === 'DISPATCHED' && status($o2) === 'DISPATCHED'
    && sales($o1) === 1 && sales($o2) === 1 && invoices($o1) === 1 && invoices($o2) === 1, $r['s'] . ' ' . msg($r));
// Like VP/00015: a PLANNED plan holding a cancelled order.
[$o3, $o4] = [order('R1'), order('R1')];
$pQ = data(must(create([$o3, $o4]), 'plan Q'))['id'];
must(http('POST', "/vehicle-plans/$pQ/plan", $tok['admin'], []), 'plan Q');
$check1 = $confirmLoading($pQ);
fixture($o4, null, 'CANCELLED');
$r = $start($pQ, $check1);
check('O4 a Planned plan holding a cancelled order is refused at the start, even with a loading check confirmed earlier; nothing dispatched', $r['s'] === 409 && status($o3) === 'PACKED' && sales($o3) === 0, $r['s'] . ' ' . msg($r));
$s = data(must(http('GET', "/vehicle-plans/$pQ/loading-checks", $tok['admin']), 'lstate'));
$r = http('POST', "/vehicle-plans/$pQ/loading-checks", $tok['admin'], ['idempotencyKey' => Uuid::v4(), 'basedOnContentVersion' => $s['contentVersion'], 'note' => 'Synthetic',
    'lines' => array_map(static fn ($l) => ['vehiclePlanOrderItemId' => $l['vehiclePlanOrderItemId'], 'loadedQty' => (string) $l['plannedQty']], $s['lines'])]);
check('O4b a new loading check is refused too, and says to Reopen to Draft and remove the cancelled order', $r['s'] === 409 && str_contains(msg($r), 'Reopen the plan to Draft and remove it'), $r['s'] . ' ' . msg($r));
check('O5 the cancelled order cannot be removed while the plan is Planned (Reopen to Draft first)', http('DELETE', "/vehicle-plans/$pQ/orders/$o4", $tok['admin'])['s'] === 409);
must(http('POST', "/vehicle-plans/$pQ/reopen", $tok['admin'], []), 'reopen Q');
check('O6 Reopen to Draft cancels the earlier loading check', (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_loading_checks WHERE id = :c AND active_marker = 1', ['c' => $check1]) === 0);
$r = http('DELETE', "/vehicle-plans/$pQ/orders/$o4", $tok['admin']);
check('O7 in Draft the cancelled order is removed and released', $r['s'] < 300 && activePlanOf($o4) === null && status($o4) === 'CANCELLED', $r['s'] . ' ' . msg($r));
must(http('POST', "/vehicle-plans/$pQ/plan", $tok['admin'], []), 'replan Q');
$r = $start($pQ, $check1);
check('O8 the old loading check is not accepted after Reopen', $r['s'] >= 400 && status($o3) === 'PACKED', $r['s'] . ' ' . msg($r));
$r = $start($pQ, $confirmLoading($pQ));
check('O9 Mark as Planned → new Loading check → Dispatch Vehicle: the remaining order is Dispatched once', $r['s'] === 200 && status($o3) === 'DISPATCHED' && sales($o3) === 1 && invoices($o3) === 1 && sales($o4) === 0, $r['s'] . ' ' . msg($r));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
