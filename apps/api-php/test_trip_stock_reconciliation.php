<?php declare(strict_types=1);
/**
 * P28a — trip-wise stock reconciliation (read-only view + report) and the whole-unit rule on Receive Rejected Return.
 *
 * Real HTTP through test_trip_stock_reconciliation_router.php (= public_html/index.php + src/routes.php), real logins,
 * synthetic data only. Build the database once (structure only), then run:
 *   mysql -uroot -e "CREATE DATABASE sadms_p28a_trip_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysqldump -uroot --no-data <any SADMS test database> | mysql -uroot sadms_p28a_trip_test
 *   php test_trip_stock_reconciliation.php            (TEST_DB_PORT=3324 for another server)
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
if (getenv('TEST_DB_PORT')) { putenv('DB_PORT=' . getenv('TEST_DB_PORT')); }
putenv('DB_NAME=sadms_p28a_trip_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p28a-trip-reconciliation-0000');
putenv('TEST_DB_PORT=' . getenv('DB_PORT'));
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Database as DB;
use App\Support\Uuid;

const PORT = 8981;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_trip_stock_reconciliation_router.php')),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, __DIR__);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100000); }
register_shutdown_function(function () use ($srv): void { if (is_resource($srv)) { proc_terminate($srv); proc_close($srv); } });

function http(string $m, string $path, ?string $tok = null, ?array $body = null): array
{
    $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
    $h = ['Content-Type: application/json'];
    if ($tok) { $h[] = "Authorization: Bearer $tok"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch);
    return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true), 'raw' => $raw,
        'type' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
}
function data(array $r) { return $r['b']['data'] ?? null; }
function must(array $r, string $what): array { if ($r['s'] >= 300) { fwrite(STDERR, "setup '$what' failed: {$r['s']} {$r['raw']}\n"); exit(1); } return $r; }

$ids = []; $tok = [];
function seed(): void
{
    global $ids, $tok;
    DB::run('SET FOREIGN_KEY_CHECKS=0');
    foreach (DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = "BASE TABLE"') as $r) {
        DB::run('DELETE FROM `' . $r['t'] . '`');
    }
    DB::run('SET FOREIGN_KEY_CHECKS=1');
    $u = static fn () => Uuid::v4();
    $ids = [];
    foreach (['T' => 'p28a-a', 'T2' => 'p28a-b'] as $k => $slug) {
        DB::insert('tenants', ['id' => $ids[$k] = $u(), 'name' => "Synthetic $k", 'slug' => $slug . '-' . substr($u(), 0, 6), 'state_code' => '27', 'is_active' => 1]);
    }
    foreach (['T' => '', 'T2' => '2'] as $t => $sfx) {
        DB::insert('units', ['id' => $ids["KG$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => 'KG', 'name' => 'Kilogram', 'decimal_places' => 3]);
        DB::insert('units', ['id' => $ids["BAG$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => 'BAG', 'name' => 'Bag', 'decimal_places' => 0]);
        DB::insert('tax_rates', ['id' => $ids["TAX$sfx"] = $u(), 'tenant_id' => $ids[$t], 'name' => 'GST 0', 'rate' => '0.00']);
        foreach (['RICE' => ['KG', '1.000'], 'ATTA' => ['BAG', '25.000']] as $k => [$unit, $w]) {
            DB::insert('products', ['id' => $ids["$k$sfx"] = $u(), 'tenant_id' => $ids[$t], 'sku' => "S-$k", 'name' => "Synthetic $k", 'unit_id' => $ids["$unit$sfx"],
                'tax_rate_id' => $ids["TAX$sfx"], 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'purchase_price' => '90.00',
                'weight_kg' => $w, 'min_order_qty' => '1.000', 'stock_qty' => '100.000', 'is_active' => 1]);
        }
        foreach (['admin' => 'SUPER_ADMIN', 'se1' => 'SALES_EXECUTIVE', 'drv1' => 'DRIVER'] as $k => $role) {
            DB::insert('users', ['id' => $ids["$k$sfx"] = $u(), 'tenant_id' => $ids[$t], 'name' => "Synthetic $k$sfx", 'email' => "$k$sfx@p28a.test", 'role' => $role,
                'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
        }
        DB::insert('sales_executives', ['id' => $ids["se$sfx.se"] = $u(), 'tenant_id' => $ids[$t], 'user_id' => $ids["se1$sfx"], 'employee_code' => "SE$sfx", 'is_active' => 1]);
        DB::insert('drivers', ['id' => $ids["drv$sfx.d"] = $u(), 'tenant_id' => $ids[$t], 'user_id' => $ids["drv1$sfx"], 'code' => "D1$sfx", 'name' => "Synthetic Driver$sfx", 'phone' => '900000000' . ($sfx === '' ? '1' : '2'), 'is_active' => 1]);
        DB::insert('vehicles', ['id' => $ids["V$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "V1$sfx", 'registration_number' => 'MH00P' . random_int(1000, 9999), 'max_weight_kg' => '5000', 'is_active' => 1]);
        DB::insert('godowns', ['id' => $ids["G$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "G1$sfx", 'name' => "Synthetic Godown$sfx", 'is_default' => 1, 'is_active' => 1]);
        foreach (['R1', 'R2'] as $r) {
            DB::insert('retailers', ['id' => $ids["$r$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "$r$sfx", 'shop_name' => "Shop $r$sfx", 'sales_executive_id' => $ids["se$sfx.se"],
                'phone' => '90000000' . random_int(10, 99), 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => 0, 'is_active' => 1]);
            DB::insert('retailer_addresses', ['id' => $u(), 'retailer_id' => $ids["$r$sfx"], 'address_line1' => 'Road', 'city' => 'Pune', 'state_code' => '27', 'pincode' => '411001', 'is_default' => 1]);
        }
    }
    $tok = [];
    foreach (['admin', 'se1', 'drv1', 'admin2'] as $k) {
        $tok[$k] = data(must(http('POST', '/auth/login', null, ['identifier' => "$k@p28a.test", 'password' => PW]), "login $k"))['accessToken'];
    }
}
function stock(string $k): float { global $ids; return (float) DB::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $ids[$k]]); }
function status(string $o): string { return (string) DB::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $o]); }
function move(string $o, string $s): array { global $tok; return http('POST', "/orders/$o/status", $tok['admin'], ['status' => $s, 'remarks' => 'Synthetic']); }
function order(string $retailer, array $lines): string
{
    global $ids, $tok;
    $items = [];
    foreach ($lines as $k => $q) { $items[] = ['productId' => $ids[$k], 'quantity' => (string) $q]; }
    $o = data(must(http('POST', '/orders', $tok['se1'], ['retailerId' => $ids[$retailer], 'items' => $items]), 'order'))['id'];
    must(move($o, 'APPROVED'), 'approve'); must(move($o, 'PACKED'), 'pack');
    return $o;
}
function planCreate(array $orderIds): array
{
    global $ids, $tok;
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    return http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids['V'], 'driverId' => $ids['drv.d'], 'godownId' => $ids['G'], 'orderIds' => $orderIds]);
}
function plan(array $orderIds): string
{
    global $tok;
    $p = data(must(planCreate($orderIds), 'plan create'))['id'];
    must(http('POST', "/vehicle-plans/$p/plan", $tok['admin'], []), 'plan');
    must(http('POST', "/vehicle-plans/$p/dispatch", $tok['admin'], []), 'dispatch');
    foreach (data(must(http('GET', "/driver/vehicle-plans/$p", $tok['drv1']), 'trip'))['stops'] ?? [] as $stop) {
        http('POST', "/driver/vehicle-plans/$p/stops/{$stop['id']}/arrived", $tok['drv1'], ['idempotencyKey' => Uuid::v4()]);
    }
    return $p;
}
function deliver(string $p, string $o, string $outcome, array $accepted = []): void
{
    global $tok, $ids;
    $reason = $outcome === 'FULL' ? null : ($outcome === 'CANCELLED' ? 'SHOP_CLOSED' : 'CUSTOMER_REFUSED');
    $probe = data(must(http('POST', "/driver/vehicle-plans/$p/orders/$o/delivery-quote", $tok['drv1'], ['outcome' => 'FULL', 'items' => [], 'reason' => null]), 'probe'));
    $lines = [];
    foreach ($probe['lines'] ?? [] as $l) {
        $k = array_search(DB::scalar('SELECT product_id FROM order_items WHERE id = :i', ['i' => $l['orderItemId']]), $ids, true);
        $e = (float) $l['eligibleQty'];
        if ($e <= 0) { continue; }
        $acc = $outcome === 'FULL' ? $e : ($outcome === 'CANCELLED' ? 0.0 : (float) ($accepted[$k] ?? 0));
        $lines[] = ['orderItemId' => $l['orderItemId'], 'acceptedQty' => (string) $acc, 'unacceptedQty' => (string) ($e - $acc)];
    }
    $quote = data(must(http('POST', "/driver/vehicle-plans/$p/orders/$o/delivery-quote", $tok['drv1'], ['outcome' => $outcome, 'items' => $lines, 'reason' => $reason]), 'quote'));
    $payload = ['idempotencyKey' => Uuid::v4(), 'outcome' => $outcome, 'items' => $lines, 'reason' => $reason];
    if ($outcome !== 'CANCELLED') {
        $payload += ['reviewedCollectibleAmount' => $quote['money']['collectibleNow'] ?? 0, 'payment' => ['method' => 'BALANCE', 'amount' => '0'],
            'photoExceptionFlag' => true, 'photoExceptionReason' => 'Synthetic'];
    }
    must(http('POST', "/driver/vehicle-plans/$p/orders/$o/complete-delivery", $tok['drv1'], $payload), "deliver $outcome");
}
function complete(string $p): void
{
    global $tok;
    must(http('POST', "/vehicle-plans/$p/complete", $tok['admin'], ['acknowledged' => true, 'completionNotes' => 'Synthetic']), 'complete');
}
function trip(string $p, ?string $who = 'admin'): array { global $tok; return http('GET', "/vehicle-plans/$p/stock-reconciliation", $who === null ? null : $tok[$who]); }
function line(array $trip, string $orderId, string $product): ?array
{
    global $ids;
    foreach ($trip['orders'] as $o) { if ($o['orderId'] === $orderId) { foreach ($o['lines'] as $l) { if ($l['productId'] === $ids[$product]) { return $l; } } } }
    return null;
}
function prod(array $trip, string $product): ?array
{
    global $ids;
    foreach ($trip['products'] as $p) { if ($p['productId'] === $ids[$product]) { return $p; } }
    return null;
}
function pendingEventItems(string $o): array
{
    return DB::select('SELECT dei.id, dei.rejected_qty, dei.order_item_id, de.vehicle_plan_id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
                        WHERE de.order_id = :o AND dei.rejected_qty > 0 ORDER BY de.created_at', ['o' => $o]);
}
function receive(string $o, string $ei, string $qty, string $disp, ?string $key = null): array
{
    global $tok;
    return http('POST', "/orders/$o/delivery-reconciliation/returns", $tok['admin'],
        ['reason' => 'Synthetic', 'idempotencyKey' => $key ?? Uuid::v4(), 'items' => [['deliveryEventItemId' => $ei, 'returnQty' => $qty, 'disposition' => $disp]]]);
}
function fingerprintTables(): string
{
    $parts = [];
    foreach (['products' => 'id, stock_qty', 'stock_movements' => 'id, quantity', 'delivery_rejection_returns' => 'id, returned_qty, reversed_at',
                 'orders' => 'id, status', 'invoices' => 'id', 'payments' => 'id', 'audit_logs' => 'id', 'vehicle_plans' => 'id, status'] as $t => $cols) {
        $parts[] = $t . ':' . md5(json_encode(DB::select("SELECT $cols FROM `$t` ORDER BY id")));
    }
    return implode('|', $parts);
}

// =====================================================================================================================
echo "-- A. owner example: 10 KG planned, 5 delivered, 5 not accepted, 4 received, 1 outstanding\n";
seed();
$o = order('R1', ['RICE' => 10]);
$p = plan([$o]);
$t = data(trip($p));
check('A while dispatched: tripState IN_TRANSIT, line ON_VEHICLE, planned 10 from trip snapshot',
    $t['tripState'] === 'IN_TRANSIT' && line($t, $o, 'RICE')['state'] === 'ON_VEHICLE' && line($t, $o, 'RICE')['plannedQty'] == 10
    && line($t, $o, 'RICE')['plannedSource'] === 'TRIP_SNAPSHOT');
check('A loading is never labelled confirmed (NOT_RECORDED)', $t['loading']['evidence'] === 'NOT_RECORDED' && $t['readOnly'] === true);
deliver($p, $o, 'PARTIAL', ['RICE' => 5]);
$t = data(trip($p));
$l = line($t, $o, 'RICE');
check('A after partial: delivered 5, not accepted 5, pending 5, not attempted 0, AWAITING_RETURN',
    $l['deliveredQty'] == 5 && $l['notAcceptedQty'] == 5 && $l['pendingReturnQty'] == 5 && $l['notAttemptedQty'] == 0 && $l['state'] === 'AWAITING_RETURN', json_encode($l));
complete($p);
$ei = pendingEventItems($o)[0]['id'];
check('A receive 4 KG RESTOCK (unchanged behaviour) -> 200, stock 94', receive($o, $ei, '4', 'RESTOCK')['s'] === 200 && stock('RICE') === 94.0);
$before = fingerprintTables();
$t = data(trip($p));
trip($p); http('GET', "/vehicle-plans/$p/stock-reconciliation/report.xlsx", $tok['admin']);
check('A GET view + report write nothing (products, movements, returns, orders, invoices, payments, audit, plans unchanged)', fingerprintTables() === $before);
$l = line($t, $o, 'RICE'); $pr = prod($t, 'RICE');
check('A line: restocked 4, pending 1, outstanding, tripState OUTSTANDING',
    $l['restockedQty'] == 4 && $l['pendingReturnQty'] == 1 && $l['outstanding'] === true && $t['tripState'] === 'OUTSTANDING', json_encode($l));
check('A product summary RICE/KG: planned 10, delivered 5, not accepted 5, restocked 4, pending 1, weight 10 KG',
    $pr['unit'] === 'KG' && $pr['plannedQty'] == 10 && $pr['deliveredQty'] == 5 && $pr['notAcceptedQty'] == 5 && $pr['restockedQty'] == 4
    && $pr['pendingReturnQty'] == 1 && abs($pr['plannedWeightKg'] - 10) < 0.0001, json_encode($pr));
check('A return history row shown, recorded by the admin, not flagged', count($t['returns']) === 1 && $t['returns'][0]['returnedQty'] == 4
    && $t['returns'][0]['breaksWholeUnitRule'] === false && $t['returns'][0]['receivedByUserName'] === 'Synthetic admin');
must(http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]), 'release');
$r = planCreate([$o]);
check('A re-plan while 1 KG is still not back -> 409 naming the product, not "remaining changed to zero"',
    $r['s'] === 409 && str_contains((string) ($r['b']['error']['message'] ?? ''), 'Synthetic RICE (KG)')
    && str_contains((string) $r['b']['error']['message'], 'still not back') && !str_contains((string) $r['b']['error']['message'], 'changed to zero'),
    (string) ($r['b']['error']['message'] ?? $r['raw']));
check('A the refused re-plan left no plan behind (transaction rolled back)', (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plans') === 1);
check('A restock last 1 KG -> 200, stock 95 (P28c: no direct write-off)', receive($o, $ei, '1', 'RESTOCK')['s'] === 200 && stock('RICE') === 95.0);
$t = data(trip($p)); $l = line($t, $o, 'RICE');
check('A fully accounted: written off 0, pending 0, ACCOUNTED, tripState ALL_ACCOUNTED',
    $l['writtenOffQty'] == 0 && $l['pendingReturnQty'] == 0 && $l['state'] === 'ACCOUNTED' && $t['tripState'] === 'ALL_ACCOUNTED', json_encode([$l, $t['tripState']]));

// =====================================================================================================================
echo "-- B. unattempted stop, multiple orders with the same product, BAG and KG kept apart\n";
seed();
$o1 = order('R1', ['RICE' => 10, 'ATTA' => 2]); $o2 = order('R2', ['RICE' => 6, 'ATTA' => 4]);
$p = plan([$o1, $o2]);
deliver($p, $o1, 'FULL');
complete($p);
$t = data(trip($p));
$l2 = line($t, $o2, 'RICE');
// P28b: the never-attempted 6 KG is RECORDED at completion (expected return), receivable, pending 6 — not a bare figure.
check('B/P28b stop never attempted: 6 KG recorded as expected back, pending 6, AWAITING_RETURN, no attempts listed',
    $l2['state'] === 'AWAITING_RETURN' && $l2['notAttemptedRecorded'] === true && $l2['expectedNotAttemptedQty'] == 6 && $l2['notAttemptedQty'] == 0
    && $l2['pendingReturnQty'] == 6 && count($t['orders'][1]['attempts']) === 0, json_encode($l2));
check('B no delivery attempt is invented (delivery_events for order 2: 0)',
    (int) DB::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $o2]) === 0);
$rice = prod($t, 'RICE'); $atta = prod($t, 'ATTA');
check('B RICE (KG) summed across the two orders: planned 16, delivered 10, not attempted (recorded) 6',
    $rice['plannedQty'] == 16 && $rice['deliveredQty'] == 10 && $rice['expectedNotAttemptedQty'] == 6 && $rice['notAttemptedQty'] == 0 && $rice['orderCount'] === 2, json_encode($rice));
check('B ATTA (BAG) is its own row: planned 6 BAG, weight 150 KG from the order snapshot, not added to KG',
    $atta['unit'] === 'BAG' && $atta['plannedQty'] == 6 && abs($atta['plannedWeightKg'] - 150) < 0.0001 && count($t['products']) === 2, json_encode($atta));
check('B tripState OUTSTANDING, both never-attempted lines awaiting return', $t['tripState'] === 'OUTSTANDING' && $t['counts']['awaitingReturnLines'] === 2, json_encode($t['counts']));
// The P28a reading (a calculation, no record) still applies to a trip completed before P28b.
p28bMarkCompletedBeforeGoLive($p);
$t = data(trip($p)); $l2 = line($t, $o2, 'RICE');
check('B pre-P28b trip: NOT_ATTEMPTED 6 KG as a calculation, pending 0, counts.notAttemptedLines 2',
    $l2['state'] === 'NOT_ATTEMPTED' && $l2['notAttemptedQty'] == 6 && $l2['pendingReturnQty'] == 0 && $t['counts']['notAttemptedLines'] === 2, json_encode([$l2, $t['counts']]));

// =====================================================================================================================
echo "-- C. two trips for one order: each trip shows only its own attempts and returns\n";
seed();
$o = order('R1', ['RICE' => 10]);
$p1 = plan([$o]); deliver($p1, $o, 'PARTIAL', ['RICE' => 4]); complete($p1);
foreach (pendingEventItems($o) as $e) { must(receive($o, $e['id'], (string) (float) $e['rejected_qty'], 'RESTOCK'), 'restock trip 1'); }
must(http('POST', "/vehicle-plans/$p1/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]), 'release');
$p2 = plan([$o]); deliver($p2, $o, 'PARTIAL', ['RICE' => 2]);
$t1 = data(trip($p1)); $t2 = data(trip($p2));
$a = line($t1, $o, 'RICE'); $b = line($t2, $o, 'RICE');
check('C trip 1: planned 10, delivered 4, not accepted 6, restocked 6, pending 0, ACCOUNTED',
    $a['plannedQty'] == 10 && $a['deliveredQty'] == 4 && $a['notAcceptedQty'] == 6 && $a['restockedQty'] == 6 && $a['pendingReturnQty'] == 0 && $a['state'] === 'ACCOUNTED', json_encode($a));
check('C trip 2: planned 6 (snapshot), delivered 2, not accepted 4, pending 4 — trip 1 return not counted here',
    $b['plannedQty'] == 6 && $b['deliveredQty'] == 2 && $b['notAcceptedQty'] == 4 && $b['restockedQty'] == 0 && $b['pendingReturnQty'] == 4, json_encode($b));
check('C returns listed per trip (trip 1: 1, trip 2: 0); trip 1 membership shown as released',
    count($t1['returns']) === 1 && count($t2['returns']) === 0 && $t1['orders'][0]['releasedForReplanAt'] !== null);

// =====================================================================================================================
echo "-- D. cancel delivery then office cancels the order (P26 path, unchanged)\n";
seed();
$o = order('R1', ['RICE' => 10]); $p = plan([$o]); deliver($p, $o, 'CANCELLED');
check('D/P28b cancelling while the goods are on the trip is refused', move($o, 'CANCELLED')['s'] === 409 && stock('RICE') === 90.0);
\App\Core\Auth::set(['id' => $ids['admin'], 'tenant_id' => $ids['T'], 'role' => 'SUPER_ADMIN']);
p28bPreGoLiveCancel($o, 'Synthetic'); // an order cancelled before P28b (fixture), shown as such
check('D a pre-P28b cancellation restored the stock (100)', stock('RICE') === 100.0);
$t = data(trip($p)); $l = line($t, $o, 'RICE'); $pr = prod($t, 'RICE');
check('D line ORDER_CANCELLED, pending 0 (not receivable), cancelled qty 10 shown separately, not outstanding',
    $l['state'] === 'ORDER_CANCELLED' && $l['pendingReturnQty'] == 0 && $l['outstanding'] === false && $pr['cancelledOrderQty'] == 10, json_encode([$l, $pr]));

// =====================================================================================================================
echo "-- E. whole-unit rule on Receive Rejected Return; historical fractional rows displayed, not modified\n";
seed();
$o = order('R1', ['ATTA' => 4, 'RICE' => 3]); $p = plan([$o]); deliver($p, $o, 'PARTIAL', ['ATTA' => 1, 'RICE' => 1]); complete($p);
$eis = [];
foreach (pendingEventItems($o) as $e) { $eis[DB::scalar('SELECT unit_code FROM order_items WHERE id = :i', ['i' => $e['order_item_id']])] = $e['id']; }
$r = receive($o, $eis['BAG'], '0.5', 'RESTOCK');
check('E 0.5 BAG -> 422 "whole numbers only", stock unchanged (100 - 4 = 96)', $r['s'] === 422
    && str_contains(json_encode($r['b']['error'] ?? []), 'whole numbers only') && stock('ATTA') === 96.0, $r['raw']);
check('E 1.5 BAG WRITTEN_OFF also refused (rule applies to both dispositions)', receive($o, $eis['BAG'], '1.5', 'WRITTEN_OFF')['s'] === 422);
check('E 1 BAG -> 200 (whole number), stock 97', receive($o, $eis['BAG'], '1', 'RESTOCK')['s'] === 200 && stock('ATTA') === 97.0);
check('E 0.5 KG -> 200 (KG allows 3 decimals)', receive($o, $eis['KG'], '0.5', 'RESTOCK')['s'] === 200 && abs(stock('RICE') - 97.5) < 0.0001);
check('E 0.25 KG -> 200; mixed request with a bad BAG line refused as a whole',
    receive($o, $eis['KG'], '0.25', 'RESTOCK')['s'] === 200
    && http('POST', "/orders/$o/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4(), 'items' => [
        ['deliveryEventItemId' => $eis['KG'], 'returnQty' => '0.25', 'disposition' => 'RESTOCK'],
        ['deliveryEventItemId' => $eis['BAG'], 'returnQty' => '0.5', 'disposition' => 'RESTOCK']]])['s'] === 422
    && abs(stock('RICE') - 97.75) < 0.0001);
// A fractional BAG return recorded before P28a (inserted directly, with the exact fingerprint the old code wrote).
$key = Uuid::v4();
$items = [['deliveryEventItemId' => $eis['BAG'], 'disposition' => 'RESTOCK', 'returnQty' => '0.500']];
$fp = ['items' => $items, 'orderId' => $o, 'reason' => 'Legacy fractional'];
ksort($fp);
$fingerprint = hash('sha256', json_encode($fp, JSON_THROW_ON_ERROR));
$legacyId = Uuid::v4();
DB::insert('delivery_rejection_returns', ['id' => $legacyId, 'tenant_id' => $ids['T'], 'order_id' => $o, 'order_item_id' => DB::scalar('SELECT order_item_id FROM delivery_event_items WHERE id = :i', ['i' => $eis['BAG']]),
    'delivery_event_item_id' => $eis['BAG'], 'product_id' => $ids['ATTA'], 'returned_qty' => '0.500', 'disposition' => 'RESTOCK', 'reason' => 'Legacy fractional',
    'actor_user_id' => $ids['admin'], 'stock_movement_id' => null, 'pending_before' => '2.000', 'pending_after' => '1.500', 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint]);
$rowBefore = json_encode(DB::selectOne('SELECT * FROM delivery_rejection_returns WHERE id = :i', ['i' => $legacyId]));
$r = http('POST', "/orders/$o/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'Legacy fractional', 'idempotencyKey' => $key,
    'items' => [['deliveryEventItemId' => $eis['BAG'], 'returnQty' => '0.5', 'disposition' => 'RESTOCK']]]);
check('E retry of a pre-P28a fractional request still replays (200), no new row, no stock change',
    $r['s'] === 200 && (int) DB::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE idempotency_key = :k', ['k' => $key]) === 1 && stock('ATTA') === 97.0, $r['raw']);
check('E pending is now 1.5 BAG (fractional from history): receiving 1 BAG works', receive($o, $eis['BAG'], '1', 'RESTOCK')['s'] === 200 && stock('ATTA') === 98.0);
check('E 0.25 BAG still refused (not the exact remaining 0.5)', receive($o, $eis['BAG'], '0.25', 'RESTOCK')['s'] === 422 && stock('ATTA') === 98.0);
check('E the exact remaining 0.5 BAG is accepted, so the old record is not stranded (pending 0; damaged held — P28c: no direct write-off)', receive($o, $eis['BAG'], '0.5', 'DAMAGED_RECEIVED')['s'] === 200 && stock('ATTA') === 98.0
    && DB::scalar("SELECT return_status FROM delivery_event_items WHERE id = :i", ['i' => $eis['BAG']]) === 'RETURN_CONFIRMED');
$t = data(trip($p));
$flagged = array_values(array_filter($t['returns'], fn ($x) => $x['id'] === $legacyId));
check('E trip view shows the 0.5 BAG row exactly as recorded and flags it; listed in unitRuleExceptions',
    count($flagged) === 1 && $flagged[0]['returnedQty'] == 0.5 && $flagged[0]['breaksWholeUnitRule'] === true
    && count(array_filter($t['unitRuleExceptions'], fn ($x) => ($x['returnId'] ?? null) === $legacyId)) === 1);
$rc = data(http('GET', "/orders/$o/delivery-reconciliation", $tok['admin']));
$hist = array_values(array_filter($rc['returnHistory'], fn ($x) => $x['id'] === $legacyId));
check('E order Delivery Reconciliation: same flag on the history row; unitDecimals BAG 0 / KG 3 (additive fields)',
    count($hist) === 1 && $hist[0]['breaksWholeUnitRule'] === true
    && in_array(0, array_column($rc['items'], 'unitDecimals'), true) && in_array(3, array_column($rc['items'], 'unitDecimals'), true));
check('E the historical row is byte-for-byte unchanged', json_encode(DB::selectOne('SELECT * FROM delivery_rejection_returns WHERE id = :i', ['i' => $legacyId])) === $rowBefore);
check('E existing order-reconciliation keys still present', count(array_diff(['orderId', 'items', 'attempts', 'returnHistory', 'closures', 'capabilities', 'resolutionState'], array_keys($rc))) === 0);

// =====================================================================================================================
echo "-- F. access: wrong role, wrong tenant, unknown plan\n";
check('F Sales Executive -> 403', trip($p, 'se1')['s'] === 403);
check('F Driver -> 403', trip($p, 'drv1')['s'] === 403);
check('F no token -> 401', trip($p, null)['s'] === 401);
check('F Super Admin of another tenant -> 404 (same as missing)', trip($p, 'admin2')['s'] === 404);
check('F unknown plan id -> 404', http('GET', '/vehicle-plans/' . Uuid::v4() . '/stock-reconciliation', $tok['admin'])['s'] === 404);
check('F Excel: another tenant -> 404, Sales Executive -> 403',
    http('GET', "/vehicle-plans/$p/stock-reconciliation/report.xlsx", $tok['admin2'])['s'] === 404
    && http('GET', "/vehicle-plans/$p/stock-reconciliation/report.xlsx", $tok['se1'])['s'] === 403);

// =====================================================================================================================
echo "-- G. Excel report\n";
$x = http('GET', "/vehicle-plans/$p/stock-reconciliation/report.xlsx", $tok['admin']);
check('G 200 with the xlsx content type', $x['s'] === 200 && str_contains($x['type'], 'spreadsheetml'), $x['type']);
$tmp = tempnam(sys_get_temp_dir(), 'p28a') . '.xlsx'; file_put_contents($tmp, $x['raw']);
$book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp); @unlink($tmp);
check('G five sheets: Product Summary, Order Lines, Delivery Attempts, Returns, History (P28c)',
    $book->getSheetNames() === ['Product Summary', 'Order Lines', 'Delivery Attempts', 'Returns', 'History'], json_encode($book->getSheetNames()));
$s = $book->getSheetByName('Product Summary');
$units = []; for ($r = 7; $s->getCell("A$r")->getValue() !== null && !str_starts_with((string) $s->getCell("A$r")->getValue(), 'Note:'); $r++) { $units[] = $s->getCell("C$r")->getValue(); }
sort($units);
check('G product rows per unit (BAG, KG), no total row', $units === ['BAG', 'KG'], json_encode($units));
$headers = $s->rangeToArray('A6:N6')[0];
check('G quantity header says Planned; no column claims a loaded/confirmed quantity', $s->getCell('D6')->getValue() === 'Planned'
    && count(array_filter($headers, fn ($h) => preg_match('/load|confirm/i', (string) $h))) === 0, json_encode($headers));
$ret = $book->getSheetByName('Returns');
$found = false; for ($r = 7; $ret->getCell("A$r")->getValue() !== null; $r++) { if (str_contains((string) $ret->getCell("L$r")->getValue(), 'whole-unit')) { $found = true; } }
check('G the fractional historical return carries its note in the Returns sheet', $found);
$ol = $book->getSheetByName('Order Lines');
$cellOk = false;
for ($r = 7; $ol->getCell("A$r")->getValue() !== null; $r++) {
    // P28b layout: K = expected back (not attempted), L = restocked.
    if ($ol->getCell("F$r")->getValue() === 'BAG' && abs((float) $ol->getCell("L$r")->getValue() - 2.5) < 0.0001) {
        $cellOk = $ol->getStyle("L$r")->getNumberFormat()->getFormatCode() === '#,##0.000' && $ol->getStyle("G$r")->getNumberFormat()->getFormatCode() === '#,##0';
    }
}
check('G a 2.5 BAG restocked total keeps 3 decimals in Excel (never rounded to 3); whole BAG cells stay whole-number', $cellOk);
// Formatting fix (P28b, owner report 2026-10-15): widths come from the table, not from the title / note lines, so
// column A is no longer ~175 characters wide; the title lines are still there, unchanged.
$widthsOk = true; $wDetail = [];
foreach ($book->getAllSheets() as $sh) {
    $w = $sh->getColumnDimension('A')->getWidth(); $wDetail[] = $sh->getTitle() . ' A=' . $w;
    $widthsOk = $widthsOk && $w > 0 && $w <= 60 && str_starts_with((string) $sh->getCell('A1')->getValue(), 'Trip Stock Reconciliation');
}
check('G every sheet: column A width from the table (<= 60), title line A1 still present', $widthsOk, implode('; ', $wDetail));

echo "-- H. narrow exception: exact fractional remainder only with legacy support\n";
// Legacy fractional REJECTED quantity (e.g. an old attempt line of 1.5 BAG, before the driver screen enforced whole
// units), no return record yet: only the exact 1.5 is accepted; 0.5 and 1 + 0.5 splits stay refused for new entries.
seed();
$o = order('R1', ['ATTA' => 4]); $p = plan([$o]); deliver($p, $o, 'PARTIAL', ['ATTA' => 2]); complete($p);
$ei = pendingEventItems($o)[0]['id'];
DB::run("UPDATE delivery_event_items SET rejected_qty = '1.500', delivered_qty = '2.000' WHERE id = :i", ['i' => $ei]);
check('E legacy 1.5 BAG line: 0.5 refused (not the exact remainder)', receive($o, $ei, '0.5', 'RESTOCK')['s'] === 422);
check('E legacy 1.5 BAG line: 1 BAG accepted, leaving 0.5', receive($o, $ei, '1', 'RESTOCK')['s'] === 200);
check('E legacy line: exact remaining 0.5 accepted (supported by the legacy 1.5 record)', receive($o, $ei, '0.5', 'RESTOCK')['s'] === 200);
$o2 = order('R2', ['ATTA' => 3]); $p2 = plan([$o2]); deliver($p2, $o2, 'PARTIAL', ['ATTA' => 1]); complete($p2);
$ei2 = pendingEventItems($o2)[0]['id'];
check('E clean 2 BAG line: exact-looking 2.0 is fine, any fractional is refused (no general bypass)',
    receive($o2, $ei2, '1.5', 'RESTOCK')['s'] === 422 && receive($o2, $ei2, '2.0', 'RESTOCK')['s'] === 200);

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
