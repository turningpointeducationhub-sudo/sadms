<?php declare(strict_types=1);
/**
 * P28d — loading confirmation before dispatch, and the server-tool-only emergency bypass
 * (design work/P28d_loading_confirmation_design/DESIGN_P28d.md, owner decisions 2026-10-22; checklist
 * work/P28d_loading_confirmation_design/ACCEPTANCE_CHECKLIST.md A1–A13).
 * Real HTTP through test_trip_p28d_router.php with PHP_CLI_SERVER_WORKERS=4 (concurrent cases hit separate workers /
 * DB connections; forced interleavings hold a row lock on a separate connection). Synthetic data only.
 * Database (structure only + migrations M12, M13 and M14):
 *   CREATE DATABASE sadms_p28d_trip_test; mysqldump --no-data <SADMS db with M12 + M13> | mysql sadms_p28d_trip_test;
 *   mysql sadms_p28d_trip_test < database/migrations/2026_10_22_trip_loading_confirmation.sql
 *   php test_trip_p28d.php            (TEST_DB_PORT=3325 for another server)
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
if (getenv('TEST_DB_PORT')) { putenv('DB_PORT=' . getenv('TEST_DB_PORT')); }
putenv('DB_NAME=sadms_p28d_trip_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p28d-trip-loading-00000000000');
putenv('TEST_DB_PORT=' . getenv('DB_PORT'));
putenv('PHP_CLI_SERVER_WORKERS=4');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/vendor/autoload.php';

use App\Core\Database as DB;
use App\Support\Money;
use App\Support\Uuid;

const PORT = 8986;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_trip_p28d_router.php')),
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
/**
 * Forced interleaving with genuinely concurrent connections: a separate DB connection holds $lockSql's row lock; the
 * requests are sent one after another and each is confirmed to be WAITING on that row lock in the database (its locking
 * read visible in information_schema.PROCESSLIST) before the next is sent; then the lock is released and InnoDB grants them in arrival order.
 * Returns [responses, the largest number of simultaneously waiting transactions observed].
 */
function raceUnderLock(string $lockSql, array $params, array $reqs): array
{
    $pdo = new PDO('mysql:host=127.0.0.1;port=' . getenv('DB_PORT') . ';dbname=sadms_p28d_trip_test;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->beginTransaction();
    $pdo->prepare($lockSql)->execute($params);
    // A request blocked on the held row shows in the server's processlist executing its locking read (state
    // "Statistics", or "Sending data" for a multi-row lock, statement "... FOR UPDATE") — counted per connection, excluding this test's own connections.
    $holder = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $waits = static fn (): int => (int) DB::scalar(
        "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND ID NOT IN (:h, CONNECTION_ID())
            AND STATE IN ('Statistics', 'Sending data') AND INFO LIKE '%FOR UPDATE%'", ['h' => $holder]);   // P28d: a multi-row FOR UPDATE waits in "Sending data"
    $mh = curl_multi_init(); $hs = []; $max = 0;
    foreach ($reqs as $i => [$m, $path, $tok, $body]) {
        $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok], CURLOPT_TIMEOUT => 60]);
        curl_multi_add_handle($mh, $ch); $hs[$i] = $ch;
        $deadline = microtime(true) + 5;
        do { curl_multi_exec($mh, $run); usleep(20000); $w = $waits(); $max = max($max, $w); } while ($w < $i + 1 && microtime(true) < $deadline);
        if (getenv('RACE_DEBUG')) { fwrite(STDERR, "req $i waits=$w run=$run proc=" . json_encode(DB::select("SELECT ID, STATE, LEFT(INFO,50) i FROM information_schema.PROCESSLIST WHERE DB = DATABASE()")) . "\n"); }
    }
    $pdo->commit();
    do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run > 0);
    $out = [];
    foreach ($hs as $i => $ch) { $raw = curl_multi_getcontent($ch); $out[$i] = ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode((string) $raw, true), 'raw' => $raw]; }
    return [$out, $max];
}
function data(array $r) { return $r['b']['data'] ?? null; }
function must(array $r, string $what): array { if ($r['s'] >= 300) { fwrite(STDERR, "setup '$what' failed: {$r['s']} {$r['raw']}\n"); exit(1); } return $r; }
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
    DB::run('INSERT INTO trip_reconciliation_control (id) VALUES (1)'); // a fresh M12: no go-live, writes active, exception off
    $u = static fn () => Uuid::v4();
    $ids = [];
    foreach (['T' => '', 'T2' => '2'] as $t => $sfx) {
        DB::insert('tenants', ['id' => $ids[$t] = $u(), 'name' => "Synthetic $t", 'slug' => 'p28b' . $sfx . '-' . substr($u(), 0, 6), 'state_code' => '27', 'is_active' => 1]);
        DB::insert('units', ['id' => $ids["KG$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => 'KG', 'name' => 'Kilogram', 'decimal_places' => 3]);
        DB::insert('units', ['id' => $ids["BAG$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => 'BAG', 'name' => 'Bag', 'decimal_places' => 0]);
        DB::insert('tax_rates', ['id' => $ids["TAX$sfx"] = $u(), 'tenant_id' => $ids[$t], 'name' => 'GST 0', 'rate' => '0.00']);
        foreach (['RICE' => ['KG', '1.000'], 'ATTA' => ['BAG', '25.000']] as $k => [$unit, $w]) {
            DB::insert('products', ['id' => $ids["$k$sfx"] = $u(), 'tenant_id' => $ids[$t], 'sku' => "S-$k", 'name' => "Synthetic $k", 'unit_id' => $ids["$unit$sfx"],
                'tax_rate_id' => $ids["TAX$sfx"], 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'purchase_price' => '90.00',
                'weight_kg' => $w, 'min_order_qty' => '1.000', 'stock_qty' => '100.000', 'is_active' => 1]);
        }
        foreach (['admin' => 'SUPER_ADMIN', 'se1' => 'SALES_EXECUTIVE', 'drv1' => 'DRIVER'] as $k => $role) {
            DB::insert('users', ['id' => $ids["$k$sfx"] = $u(), 'tenant_id' => $ids[$t], 'name' => "Synthetic $k$sfx", 'email' => "$k$sfx@p28b.test", 'role' => $role,
                'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
        }
        DB::insert('sales_executives', ['id' => $ids["se$sfx.se"] = $u(), 'tenant_id' => $ids[$t], 'user_id' => $ids["se1$sfx"], 'employee_code' => "SE$sfx", 'is_active' => 1]);
        DB::insert('drivers', ['id' => $ids["drv$sfx.d"] = $u(), 'tenant_id' => $ids[$t], 'user_id' => $ids["drv1$sfx"], 'code' => "D1$sfx", 'name' => "Synthetic Driver$sfx", 'phone' => '900000000' . ($sfx === '' ? '1' : '2'), 'is_active' => 1]);
        DB::insert('vehicles', ['id' => $ids["V$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "V1$sfx", 'registration_number' => 'MH00Q' . random_int(1000, 9999), 'max_weight_kg' => '5000', 'is_active' => 1]);
        DB::insert('godowns', ['id' => $ids["G$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "G1$sfx", 'name' => "Synthetic Godown$sfx", 'is_default' => 1, 'is_active' => 1]);
        foreach (['R1', 'R2', 'R3'] as $r) {
            DB::insert('retailers', ['id' => $ids["$r$sfx"] = $u(), 'tenant_id' => $ids[$t], 'code' => "$r$sfx", 'shop_name' => "Shop $r$sfx", 'sales_executive_id' => $ids["se$sfx.se"],
                'phone' => '90000000' . random_int(10, 99), 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => 0, 'is_active' => 1]);
            DB::insert('retailer_addresses', ['id' => $u(), 'retailer_id' => $ids["$r$sfx"], 'address_line1' => 'Road', 'city' => 'Pune', 'state_code' => '27', 'pincode' => '411001', 'is_default' => 1]);
        }
    }
    DB::insert('godowns', ['id' => $ids['G_OTHER'] = $u(), 'tenant_id' => $ids['T'], 'code' => 'G2', 'name' => 'Second Godown', 'is_default' => 0, 'is_active' => 1]);
    $tok = [];
    foreach (['admin', 'se1', 'drv1', 'admin2'] as $k) {
        $tok[$k] = data(must(http('POST', '/auth/login', null, ['identifier' => "$k@p28b.test", 'password' => PW]), "login $k"))['accessToken'];
    }
}
function stock(string $k): float { global $ids; return (float) DB::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $ids[$k]]); }
function status(string $o): string { return (string) DB::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $o]); }
function move(string $o, string $s, array $extra = []): array { global $tok; return http('POST', "/orders/$o/status", $tok['admin'], array_merge(['status' => $s, 'remarks' => 'Synthetic'], $extra)); }
function order(string $retailer, array $lines): string
{
    global $ids, $tok;
    $items = [];
    foreach ($lines as $k => $q) { $items[] = ['productId' => $ids[$k], 'quantity' => (string) $q]; }
    $o = data(must(http('POST', '/orders', $tok['se1'], ['retailerId' => $ids[$retailer], 'items' => $items]), 'order'))['id'];
    must(move($o, 'APPROVED'), 'approve'); must(move($o, 'PACKED'), 'pack');
    return $o;
}
function planOnly(array $orderIds): string
{
    global $ids, $tok;
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $p = data(must(http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids['V'], 'driverId' => $ids['drv.d'], 'godownId' => $ids['G'], 'orderIds' => $orderIds]), 'plan create'))['id'];
    must(http('POST', "/vehicle-plans/$p/plan", $tok['admin'], []), 'plan');
    must(http('POST', "/vehicle-plans/$p/dispatch", $tok['admin'], []), 'dispatch');
    return $p;
}
function plan(array $orderIds): string
{
    global $tok;
    $p = planOnly($orderIds);
    foreach (data(must(http('GET', "/driver/vehicle-plans/$p", $tok['drv1']), 'trip'))['stops'] ?? [] as $stop) {
        http('POST', "/driver/vehicle-plans/$p/stops/{$stop['id']}/arrived", $tok['drv1'], ['idempotencyKey' => Uuid::v4()]);
    }
    return $p;
}
/** Builds the driver's Delivered-screen request (quote + payload) without sending the final submit. */
function deliveryRequest(string $p, string $o, string $outcome, array $accepted = []): array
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
        $payload += ['reviewedCollectibleAmount' => $quote['money']['collectibleNow'] ?? 0, 'payment' => ['method' => 'BALANCE', 'amount' => '0'], 'photoExceptionFlag' => true, 'photoExceptionReason' => 'Synthetic'];
    }
    return ['POST', "/driver/vehicle-plans/$p/orders/$o/complete-delivery", $tok['drv1'], $payload];
}
function deliver(string $p, string $o, string $outcome, array $accepted = []): void
{
    [$m, $path, $t, $body] = deliveryRequest($p, $o, $outcome, $accepted);
    must(http($m, $path, $t, $body), "deliver $outcome");
}
function completeReq(string $p): array { global $tok; return ['POST', "/vehicle-plans/$p/complete", $tok['admin'], ['acknowledged' => true, 'completionNotes' => 'Synthetic']]; }
function complete(string $p): array { [$m, $path, $t, $b] = completeReq($p); return http($m, $path, $t, $b); }
function expectations(string $o): array { return DB::select('SELECT * FROM trip_return_expectations WHERE order_id = :o ORDER BY created_at', ['o' => $o]); }
function attemptLines(string $o): array
{
    return DB::select('SELECT dei.id, dei.rejected_qty, dei.order_item_id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
                        WHERE de.order_id = :o AND dei.rejected_qty > 0 ORDER BY de.created_at', ['o' => $o]);
}
function tripReceiptReq(string $p, array $lines, ?string $key = null, ?string $godown = null): array
{
    global $tok, $ids;
    return ['POST', "/vehicle-plans/$p/stock-reconciliation/receipts", $tok['admin'],
        ['idempotencyKey' => $key ?? Uuid::v4(), 'receivingGodownId' => $godown ?? $ids['G'], 'note' => 'Synthetic count', 'lines' => $lines]];
}
function tripReceipt(string $p, array $lines, ?string $key = null, ?string $godown = null): array { [$m, $path, $t, $b] = tripReceiptReq($p, $lines, $key, $godown); return http($m, $path, $t, $b); }
function orderReceiptReq(string $o, array $items, ?string $key = null): array
{
    global $tok;
    return ['POST', "/orders/$o/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => $key ?? Uuid::v4(), 'items' => $items]];
}
function orderReceipt(string $o, array $items, ?string $key = null): array { [$m, $path, $t, $b] = orderReceiptReq($o, $items, $key); return http($m, $path, $t, $b); }
function records(string $o): array { return DB::select('SELECT * FROM delivery_rejection_returns WHERE order_id = :o ORDER BY created_at, disposition', ['o' => $o]); }
/** The control row as the server tools set it (tools/4 go-live, tools/7 mode + exception). */
function control(array $set): void
{
    foreach ($set as $col => $v) { DB::run("UPDATE trip_reconciliation_control SET `$col` = :v WHERE id = 1", ['v' => $v]); }
}
/** P28b goes live NOW (as tools/4 records it): every trip completed before this moment is a pre-go-live trip. */
function goLiveNow(): void { usleep(5000); control(['go_live_at' => DB::scalar('SELECT UTC_TIMESTAMP(3)')]); usleep(5000); }
/** A trip completed before P28b: no expected-return record, no marker, completed before the recorded go-live. */
function legacyTrip(string $p): void
{
    DB::run('DELETE FROM trip_return_expectations WHERE vehicle_plan_id = :p', ['p' => $p]);
    DB::run('UPDATE vehicle_plans SET trip_returns_recorded_at = NULL WHERE id = :p', ['p' => $p]);
    goLiveNow();
}
function cancelLegacy(string $o, string $reason = 'Shop closed for good; counted 10 KG at Synthetic Godown', bool $confirm = true): array
{
    return move($o, 'CANCELLED', ['remarks' => $reason, 'physicalReturnConfirmed' => $confirm]);
}

// =====================================================================================================================
// P28d helpers
// =====================================================================================================================
function near(float $a, float $b): bool { return abs($a - $b) < 0.0000001; }
function trip(string $p): array { global $tok; return data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin'])); }
function gateLive(): void { usleep(2000); DB::run('UPDATE trip_reconciliation_control SET loading_gate_go_live_at = UTC_TIMESTAMP(3) WHERE id = 1'); usleep(2000); }
function gateOff(): void { DB::run('UPDATE trip_reconciliation_control SET loading_gate_go_live_at = NULL WHERE id = 1'); }
function draftPlan(array $orderIds, string $veh = 'V'): string
{
    global $ids, $tok;
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    return data(must(http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids[$veh], 'driverId' => $ids['drv.d'], 'godownId' => $ids['G'], 'orderIds' => $orderIds]), 'plan create'))['id'];
}
function planned(array $orderIds): string { global $tok; $p = draftPlan($orderIds); must(http('POST', "/vehicle-plans/$p/plan", $tok['admin'], []), 'mark planned'); return $p; }
function lstate(string $p, string $who = 'admin'): array { global $tok; return data(must(http('GET', "/vehicle-plans/$p/loading-checks", $tok[$who]), 'loading state')); }
/** A loading check request: every planned line at its planned quantity unless $qty(line) says otherwise. */
function checkReq(string $p, ?callable $qty = null, ?int $version = null, ?string $key = null, ?array $state = null): array
{
    global $tok;
    $s = $state ?? lstate($p);
    $lines = [];
    foreach ($s['lines'] as $l) {
        $q = $qty ? $qty($l) : null;
        $lines[] = ['vehiclePlanOrderItemId' => $l['vehiclePlanOrderItemId'], 'loadedQty' => (string) ($q ?? $l['plannedQty'])];
    }
    return ['POST', "/vehicle-plans/$p/loading-checks", $tok['admin'], ['idempotencyKey' => $key ?? Uuid::v4(), 'basedOnContentVersion' => $version ?? $s['contentVersion'], 'note' => 'Synthetic count', 'lines' => $lines]];
}
function recordCheck(string $p, ?callable $qty = null, ?int $version = null, ?string $key = null): array { [$m, $u, $t, $b] = checkReq($p, $qty, $version, $key); return http($m, $u, $t, $b); }
function activeCheckId(string $p): ?string { $v = DB::scalar('SELECT id FROM vehicle_plan_loading_checks WHERE vehicle_plan_id = :p AND active_marker = 1', ['p' => $p]); return $v === null || $v === false ? null : (string) $v; }
function dispatchReq(string $p, ?string $check, ?string $key = null, bool $bypass = false, string $who = 'admin'): array
{
    global $tok;
    $body = ['idempotencyKey' => $key ?? Uuid::v4()];
    if ($check !== null) { $body['loadingCheckId'] = $check; }
    if ($bypass) { $body['emergencyBypass'] = true; }
    return ['POST', "/vehicle-plans/$p/dispatch", $tok[$who], $body];
}
function dispatch(string $p, ?string $check, ?string $key = null, bool $bypass = false): array { [$m, $u, $t, $b] = dispatchReq($p, $check, $key, $bypass); return http($m, $u, $t, $b); }
function sales(string $o): array { return DB::select("SELECT product_id, quantity FROM stock_movements WHERE order_id = :o AND type = 'SALE' ORDER BY product_id", ['o' => $o]); }
function invoiceCount(string $o): int { return (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $o]); }
function planRow(string $p): array { return DB::selectOne('SELECT * FROM vehicle_plans WHERE id = :p', ['p' => $p]); }
/** Fingerprint of everything stock, orders, invoices, money and P28b/P28c/P28d own, plus the audit log count. */
function fp(bool $withChecks = true, bool $withAudit = true): string
{
    $out = [];
    $tables = ['products' => 'id, stock_qty', 'stock_movements' => 'id', 'orders' => 'id, status, payment_status, dispatched_at', 'order_items' => 'id, quantity',
        'invoices' => 'id', 'payments' => 'id', 'credit_notes' => 'id', 'retailers' => 'id, outstanding_amount', 'delivery_return_reconsumptions' => 'id',
        'delivery_rejection_returns' => 'id', 'trip_return_expectations' => 'id', 'trip_return_shortages' => 'id', 'trip_reconciliation_signoffs' => 'id',
        'vehicle_plans' => 'id, status, content_version, loading_evidence, dispatch_loading_check_id, dispatch_bypass_window_id, dispatch_idempotency_key',
        'vehicle_plan_orders' => 'id, removed_at', 'vehicle_plan_order_items' => 'id, planned_qty', 'trip_reconciliation_control_log' => 'id'];
    if ($withChecks) { $tables += ['vehicle_plan_loading_checks' => 'id, active_marker, superseded_reason, used_for_dispatch_at', 'vehicle_plan_loading_check_lines' => 'id']; }
    foreach ($tables as $t => $cols) { $out[$t] = DB::select("SELECT $cols FROM `$t` ORDER BY id"); }
    if ($withAudit) { $out['audit'] = DB::scalar('SELECT COUNT(*) FROM audit_logs'); }
    return md5((string) json_encode($out));
}
function bypassWindow(int $seconds, string $reason = 'loading screen defect after deploy, owner rang 10:05'): string
{
    $id = Uuid::v4();
    DB::run("INSERT INTO loading_gate_bypass_windows (id, enabled_at, expires_at, reason, authorised_by, authorisation_ref, enabled_via)
             VALUES (:id, UTC_TIMESTAMP(3), UTC_TIMESTAMP(3) + INTERVAL :s SECOND, :r, 'Synthetic Owner', 'owner phone call 2026-10-22 10:04', 'test fixture (as tools/7b_loading_bypass.sh)')",
        ['id' => $id, 's' => $seconds, 'r' => $reason]);
    return $id;
}
function endBypass(string $id): void { DB::run("UPDATE loading_gate_bypass_windows SET ended_at = UTC_TIMESTAMP(3), ended_reason = 'DISABLED', ended_via = 'test' WHERE id = :id", ['id' => $id]); }

// =====================================================================================================================
echo "-- A. Before the loading gate's go-live (M14 applied, gate off): dispatch behaves as in P28c\n";
seed();
$oA = order('R1', ['RICE' => 10, 'ATTA' => 2]);
$pA = planned([$oA]);
$s = lstate($pA);
check('A1 gate not live: state says no check is required; the planned lines are listed', $s['gate']['live'] === false && $s['dispatchRequiresCheck'] === false && count($s['lines']) === 2, json_encode($s['gate']));
$r = http('POST', "/vehicle-plans/$pA/dispatch", $tok['admin'], []);
$row = planRow($pA);
check('A2 old-style dispatch (no body) before go-live succeeds; evidence NOT_RECORDED; one SALE per line, one invoice',
    $r['s'] === 200 && $row['status'] === 'DISPATCHED' && $row['loading_evidence'] === 'NOT_RECORDED' && count(sales($oA)) === 2 && invoiceCount($oA) === 1, $r['raw']);
$refSales = array_map(static fn ($m) => [$m['product_id'], (float) $m['quantity']], sales($oA));
$t = trip($pA);
check('A3 trip view of a trip dispatched without a check: "Loading not recorded (dispatched before loading confirmation started)"',
    ($t['loading']['evidence'] ?? '') === 'NOT_RECORDED' && str_contains($t['loading']['label'] ?? '', 'dispatched before loading confirmation started'), json_encode($t['loading'] ?? null));

// =====================================================================================================================
echo "-- B. Gate live: a plan PLANNED before go-live needs a real check; checks never move stock or invoices\n";
$oB = order('R2', ['RICE' => 10, 'ATTA' => 3]);
$pB = planned([$oB]);           // planned BEFORE go-live
gateLive();
$f0 = fp();
$r = http('POST', "/vehicle-plans/$pB/dispatch", $tok['admin'], []);
check('B1 older browser tab (no body) after go-live: 409 "Confirm loaded quantities first … reload", nothing written', $r['s'] === 409 && str_contains(msg($r), 'Confirm loaded quantities first') && str_contains(msg($r), 'reload') && fp() === $f0, msg($r));
$r = dispatch($pB, null);
check('B1 new tab without a check: 409, nothing written', $r['s'] === 409 && fp() === $f0, msg($r));
$s = lstate($pB);
check('B2 state: gate live, no active check, not dispatchable, reason given, can record', $s['gate']['live'] && $s['activeCheck'] === null && !$s['dispatchable'] && $s['canRecordCheck'] && $s['history'] === []
    && $s['dispatchBlockedReason'] === 'Confirm loaded quantities first: no loading check has been recorded for this plan.', json_encode($s['dispatchBlockedReason']));
$fNoCheck = fp(false, false);
$attaShort = static fn (array $l): ?string => $l['unit'] === 'BAG' ? '2' : null;
$r = recordCheck($pB, $attaShort);
$s = data($r);
check('B3 count with Atta 2 of 3 BAG: recorded as LC-1 SHORT; reason names the short line', $r['s'] === 200 && $s['activeCheck']['result'] === 'SHORT' && $s['activeCheck']['label'] === 'LC-1'
    && !$s['dispatchable'] && str_contains(implode(' ', $s['activeCheck']['reasons']), 'Synthetic ATTA 2 of 3 BAG'), json_encode($s['activeCheck'] ?? $r['raw']));
check('B3 a loading check writes no stock, order, order item, invoice, payment, plan or plan-line change', fp(false, false) === $fNoCheck);
$f1 = fp();
$r = dispatch($pB, activeCheckId($pB));
check('B3 dispatch with the SHORT check: 409 "is short", nothing written', $r['s'] === 409 && str_contains(msg($r), 'is short') && fp() === $f1, msg($r));
$lc1 = activeCheckId($pB);
$key = Uuid::v4();
$r = recordCheck($pB, null, null, $key);
$s = data($r);
$lc1Row = DB::selectOne('SELECT * FROM vehicle_plan_loading_checks WHERE id = :c', ['c' => $lc1]);
check('B4 recount after stock arrived: LC-2 MATCHED, dispatchable; LC-1 kept in history, superseded "NEWER_CHECK"', $s['activeCheck']['label'] === 'LC-2' && $s['activeCheck']['result'] === 'MATCHED'
    && $s['dispatchable'] && count($s['history']) === 2 && $lc1Row['superseded_reason'] === 'NEWER_CHECK' && $lc1Row['active_marker'] === null, json_encode($s['history']));
$r2 = recordCheck($pB, null, null, $key);
check('B5 exact replay of the same count: same result, no third check', $r2['s'] === 200 && (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_loading_checks WHERE vehicle_plan_id = :p', ['p' => $pB]) === 2, $r2['raw']);
$r2 = recordCheck($pB, $attaShort, null, $key);
check('B5 same key, different count: 409', $r2['s'] === 409, msg($r2));
$st = lstate($pB);
$over = http(...checkReq($pB, static fn ($l) => $l['unit'] === 'KG' ? '10.5' : null, null, null, $st));
check('B6 more than planned: refused (load only the planned quantity)', $over['s'] === 422 && str_contains(msg($over), 'more than planned'), msg($over));
[$m0, $u0, $t0, $b0] = checkReq($pB, null, null, null, $st); array_pop($b0['lines']);
$r = http($m0, $u0, $t0, $b0);
check('B6 a planned line missing: refused', $r['s'] === 422, msg($r));
[$m0, $u0, $t0, $b0] = checkReq($pB, null, null, null, $st); $b0['lines'][] = ['vehiclePlanOrderItemId' => Uuid::v4(), 'loadedQty' => '1'];
$r = http($m0, $u0, $t0, $b0);
check('B6 a line from elsewhere: refused', $r['s'] === 422, msg($r));
$r = http(...checkReq($pB, static fn ($l) => $l['unit'] === 'BAG' ? '2.5' : null, null, null, $st));
check('B6 2.5 BAG (whole units only): refused', $r['s'] === 422 && str_contains(msg($r), 'decimal'), msg($r));
$r = http(...checkReq($pB, null, $st['contentVersion'] + 7, null, $st));
check('B6 counted on an older plan version: 409 "changed while loading was being counted"', $r['s'] === 409 && str_contains(msg($r), 'changed while loading was being counted'), msg($r));
[$m0, $u0, , $b0] = checkReq($pB, null, null, null, $st);
check('B6 sales executive: 403; other company: 404', http($m0, $u0, $tok['se1'], $b0)['s'] === 403 && http($m0, $u0, $tok['admin2'], $b0)['s'] === 404
    && http('GET', "/vehicle-plans/$pB/loading-checks", $tok['admin2'])['s'] === 404 && http('GET', "/vehicle-plans/$pB/loading-checks", $tok['drv1'])['s'] === 403);
check('B6 none of the refused counts wrote anything (still exactly LC-1, LC-2)', (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_loading_checks WHERE vehicle_plan_id = :p', ['p' => $pB]) === 2);

// =====================================================================================================================
echo "-- C. Plan change after confirmation, then dispatch with the exact check; repeated requests\n";
$lc2 = activeCheckId($pB);
$v0 = (int) planRow($pB)['content_version'];
$oB2 = order('R3', ['RICE' => 4]);
must(http('POST', "/vehicle-plans/$pB/reopen", $tok['admin'], []), 'reopen');
$lc2Row = DB::selectOne('SELECT * FROM vehicle_plan_loading_checks WHERE id = :c', ['c' => $lc2]);
check('C1 Reopen to Draft supersedes LC-2 at once ("PLAN_REOPENED") and bumps the plan version', $lc2Row['superseded_reason'] === 'PLAN_REOPENED' && (int) planRow($pB)['content_version'] === $v0 + 1);
must(http('POST', "/vehicle-plans/$pB/orders", $tok['admin'], ['orderId' => $oB2]), 'add order');
must(http('POST', "/vehicle-plans/$pB/plan", $tok['admin'], []), 're-plan');
$s = lstate($pB);
check('C1 add order bumps again; state: no current check, "Confirm loaded quantities first", 3 lines', (int) $s['contentVersion'] === $v0 + 2 && $s['activeCheck'] === null && !$s['dispatchable'] && count($s['lines']) === 3);
check('C1 reopened with earlier checks in history: "No current valid loading check. Confirm loaded quantities again before dispatch." (never "no loading check has been recorded")',
    $s['dispatchBlockedReason'] === 'No current valid loading check. Confirm loaded quantities again before dispatch.'
    && array_column($s['history'], 'label') === ['LC-2', 'LC-1'], json_encode([$s['dispatchBlockedReason'], array_column($s['history'], 'label')]));
$f2 = fp();
$r = dispatch($pB, $lc2);
check('C2 dispatch with the superseded LC-2: 409 "no longer the current loading check", nothing written', $r['s'] === 409 && str_contains(msg($r), 'no longer the current loading check') && fp() === $f2, msg($r));
$lc3State = data(must(recordCheck($pB), 'LC-3'));
$lc3 = $lc3State['activeCheck']['id'];
$k1 = Uuid::v4();
$stockBefore = [stock('RICE'), stock('ATTA')];
$r = dispatch($pB, $lc3, $k1);
$row = planRow($pB);
check('C3 dispatch with LC-3: 200; evidence CONFIRMED with LC-3; check marked used; stock −14 KG rice, −3 BAG atta; one SALE per line; one invoice per order',
    $r['s'] === 200 && $row['loading_evidence'] === 'CONFIRMED' && $row['dispatch_loading_check_id'] === $lc3
    && DB::scalar('SELECT used_for_dispatch_at FROM vehicle_plan_loading_checks WHERE id = :c', ['c' => $lc3]) !== null
    && near(stock('RICE'), $stockBefore[0] - 14) && near(stock('ATTA'), $stockBefore[1] - 3)
    && count(sales($oB)) === 2 && count(sales($oB2)) === 1 && invoiceCount($oB) === 1 && invoiceCount($oB2) === 1, $r['raw']);
check('C3 dispatch effects identical to a P28c dispatch of the same lines (section A: same SALE movement shape)',
    array_map(static fn ($m) => [$m['product_id'], (float) $m['quantity']], sales($oA)) === $refSales && count(sales($oB)) === count($refSales));
$f3 = fp();
$r = dispatch($pB, $lc3, $k1);
check('C4 network retry with the same key: 200 replay, nothing executed again (no SALE, invoice, audit)', $r['s'] === 200 && (data($r)['dispatchReplayed'] ?? false) === true && fp() === $f3, $r['raw']);
$r = dispatch($pB, $lc3);
check('C4 second tab (new key): 409 "already dispatched … nothing was done again", nothing written', $r['s'] === 409 && str_contains(msg($r), 'already dispatched') && str_contains(msg($r), 'nothing was done again') && fp() === $f3, msg($r));
$r = dispatch($pB, $lc2, $k1);
check('C4 same key with a different check: 409, nothing written', $r['s'] === 409 && fp() === $f3, msg($r));
$t = trip($pB);
check('C5 trip view: "Loaded: confirmed LC-3 by … — every line as planned"', ($t['loading']['evidence'] ?? '') === 'CONFIRMED' && str_contains($t['loading']['label'], 'LC-3') && str_contains($t['loading']['label'], 'every line as planned'), json_encode($t['loading']));

// =====================================================================================================================
echo "-- D. Order cancellation or quantity change after confirmation: the check stops applying (read and dispatch)\n";
$oD1 = order('R1', ['RICE' => 5]); $oD2 = order('R2', ['ATTA' => 1]);
$pD = planned([$oD1, $oD2]);
must(recordCheck($pD), 'LC-1 D');
$lcD = activeCheckId($pD);
$r = http('POST', "/orders/$oD2/status", $tok['se1'], ['status' => 'CANCELLED', 'remarks' => 'shop asked to cancel']);
check('D1 the sales executive can still cancel a PACKED order on a PLANNED plan (existing rule)', $r['s'] === 200 && status($oD2) === 'CANCELLED', $r['raw']);
$s = lstate($pD);
check('D1 next read: LC-1 shown as not applying — "was cancelled after loading was confirmed", not dispatchable, cannot record a new count until removed',
    $s['activeCheck']['applies'] === false && str_contains(implode(' ', $s['activeCheck']['reasons']), 'cancelled after loading was confirmed') && !$s['dispatchable'] && !$s['canRecordCheck'], json_encode($s['activeCheck']['reasons']));
$f4 = fp();
$r = dispatch($pD, $lcD);
check('D1 dispatch with it: 409, nothing written', $r['s'] === 409 && fp() === $f4, msg($r));
$r = recordCheck($pD);
check('D1 a new count while the cancelled order is still on the plan: 409 "Reopen … remove it"', $r['s'] === 409 && str_contains(msg($r), 'remove it'), msg($r));
// quantity change: no application path changes an ordered quantity; simulated directly to prove the fingerprint catches it
$oD3 = order('R3', ['RICE' => 6]);
$pD3 = planned([$oD3]);
must(recordCheck($pD3), 'LC-1 D3');
$lcD3 = activeCheckId($pD3);
$oi = (string) DB::scalar('SELECT id FROM order_items WHERE order_id = :o', ['o' => $oD3]);
DB::run('UPDATE order_items SET quantity = 7.000 WHERE id = :i', ['i' => $oi]);   // SIMULATION (outside the application)
$s = lstate($pD3);
$r = dispatch($pD3, $lcD3);
check('D2 quantity changed after the count (simulated): read shows "quantities changed", dispatch 409', $s['activeCheck']['applies'] === false && str_contains(implode(' ', $s['activeCheck']['reasons']), 'quantities changed') && $r['s'] === 409, msg($r));
DB::run('UPDATE order_items SET quantity = 6.000 WHERE id = :i', ['i' => $oi]);
// office cancel variant
$oD4 = order('R1', ['ATTA' => 2]);
$pD4 = planned([$oD4]);
must(recordCheck($pD4), 'LC-1 D4');
must(move($oD4, 'CANCELLED'), 'office cancel');
check('D3 office cancel after the count: the check no longer applies', lstate($pD4)['activeCheck']['applies'] === false);

// =====================================================================================================================
echo "-- E. Every dispatch entry point: the generic order-status Dispatched is refused for an order on a DRAFT/PLANNED plan\n";
$oE = order('R2', ['RICE' => 2]);
$pE = planned([$oE]);
$f5 = fp();
$r = move($oE, 'DISPATCHED');
check('E1 generic status endpoint (any screen / older tab) for a member of a PLANNED plan: 409 "Dispatch it with that plan", nothing written', $r['s'] === 409 && str_contains(msg($r), 'Dispatch it with that plan') && fp() === $f5, msg($r));
$pE2 = draftPlan([order('R3', ['RICE' => 1])]);
$oE2 = (string) DB::scalar('SELECT order_id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p', ['p' => $pE2]);
check('E1 … and for a member of a DRAFT plan', move($oE2, 'DISPATCHED')['s'] === 409);
$oE3 = order('R1', ['RICE' => 1]);
$r = move($oE3, 'DISPATCHED');
check('E2 an order on no vehicle plan keeps the generic Dispatched button (unchanged): 200, one SALE, one invoice', $r['s'] === 200 && count(sales($oE3)) === 1 && invoiceCount($oE3) === 1, $r['raw']);
gateOff();
$oE4 = order('R2', ['RICE' => 1]); planned([$oE4]);
check('E3 before go-live the generic path is unchanged even for a plan member (P28c behaviour)', move($oE4, 'DISPATCHED')['s'] === 200);
gateLive();

// =====================================================================================================================
echo "-- F. Concurrency with controlled timing (separate connections; a row lock held on its own connection)\n";
$outcomes = [];
foreach (['dispatch first' => 0, 'cancel first' => 1] as $label => $cancelFirst) {
    $o1 = order('R1', ['RICE' => 3]); $o2 = order('R2', ['ATTA' => 1]);
    $p = planned([$o1, $o2]); must(recordCheck($p), 'check F1');
    $c = activeCheckId($p);
    $dReq = dispatchReq($p, $c); $xReq = ['POST', "/orders/$o2/status", $tok['se1'], ['status' => 'CANCELLED', 'remarks' => 'race']];
    [$res, $max] = raceUnderLock('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$o2], $cancelFirst ? [$xReq, $dReq] : [$dReq, $xReq]);
    [$xr, $dr] = $cancelFirst ? [$res[0], $res[1]] : [$res[1], $res[0]];
    $dispatched = planRow($p)['status'] === 'DISPATCHED';
    $ok = $cancelFirst
        ? ($xr['s'] === 200 && $dr['s'] === 409 && !$dispatched && count(sales($o1)) === 0 && invoiceCount($o1) === 0)
        : ($dr['s'] === 200 && $xr['s'] >= 400 && $dispatched && status($o2) === 'DISPATCHED' && count(sales($o2)) === 1);
    check("F1 dispatch vs field cancel ($label; both waited: $max): exactly one wins, no partial dispatch, no stock or invoice for a refused side", $ok && $max >= 2,
        "dispatch {$dr['s']} " . msg($dr) . " | cancel {$xr['s']} " . msg($xr));
}
foreach (['new check first' => 1, 'dispatch first' => 0] as $label => $checkFirst) {
    $o1 = order('R3', ['RICE' => 2]);
    $p = planned([$o1]); must(recordCheck($p), 'check F2');
    $old = activeCheckId($p);
    $cReq = checkReq($p); $dReq = dispatchReq($p, $old);
    [$res, $max] = raceUnderLock('SELECT id FROM vehicle_plans WHERE id = ? FOR UPDATE', [$p], $checkFirst ? [$cReq, $dReq] : [$dReq, $cReq]);
    [$cr, $dr] = $checkFirst ? [$res[0], $res[1]] : [$res[1], $res[0]];
    $ok = $checkFirst ? ($cr['s'] === 200 && $dr['s'] === 409 && planRow($p)['status'] === 'PLANNED' && count(sales($o1)) === 0)
                      : ($dr['s'] === 200 && $cr['s'] === 409 && planRow($p)['loading_evidence'] === 'CONFIRMED' && count(sales($o1)) === 1);
    check("F2 new count vs dispatch on the old count ($label; waited: $max): never dispatched on a superseded check", $ok && $max >= 2, "check {$cr['s']} " . msg($cr) . " | dispatch {$dr['s']} " . msg($dr));
}
foreach (['reopen first' => 1, 'dispatch first' => 0] as $label => $reopenFirst) {
    $o1 = order('R1', ['ATTA' => 1]);
    $p = planned([$o1]); must(recordCheck($p), 'check F3');
    $rReq = ['POST', "/vehicle-plans/$p/reopen", $tok['admin'], []]; $dReq = dispatchReq($p, activeCheckId($p));
    [$res, $max] = raceUnderLock('SELECT id FROM vehicle_plans WHERE id = ? FOR UPDATE', [$p], $reopenFirst ? [$rReq, $dReq] : [$dReq, $rReq]);
    [$rr, $dr] = $reopenFirst ? [$res[0], $res[1]] : [$res[1], $res[0]];
    $ok = $reopenFirst ? ($rr['s'] === 200 && $dr['s'] === 409 && planRow($p)['status'] === 'DRAFT' && count(sales($o1)) === 0)
                       : ($dr['s'] === 200 && $rr['s'] === 409 && planRow($p)['status'] === 'DISPATCHED' && count(sales($o1)) === 1);
    check("F3 plan edit (reopen) vs dispatch ($label; waited: $max): one wins, the other is refused", $ok && $max >= 2, "reopen {$rr['s']} " . msg($rr) . " | dispatch {$dr['s']} " . msg($dr));
}
foreach (['count first' => 1, 'cancel first' => 0] as $label => $countFirst) {
    $o1 = order('R2', ['RICE' => 1]); $o2 = order('R3', ['RICE' => 1]);
    $p = planned([$o1, $o2]);
    $cReq = checkReq($p); $xReq = ['POST', "/orders/$o2/status", $tok['se1'], ['status' => 'CANCELLED', 'remarks' => 'race']];
    [$res, $max] = raceUnderLock('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$o2], $countFirst ? [$cReq, $xReq] : [$xReq, $cReq]);
    [$cr, $xr] = $countFirst ? [$res[0], $res[1]] : [$res[1], $res[0]];
    $s = lstate($p);
    $ok = $countFirst ? ($cr['s'] === 200 && $xr['s'] === 200 && $s['activeCheck']['applies'] === false && !$s['dispatchable'])
                      : ($xr['s'] === 200 && $cr['s'] === 409 && $s['activeCheck'] === null);
    check("F4 confirmation vs order cancellation ($label; waited: $max): a check never shows as current over a cancelled order", $ok && $max >= 2, "count {$cr['s']} " . msg($cr) . " | cancel {$xr['s']} " . msg($xr));
}
// double dispatch, really simultaneous: different keys, then the same key
$o1 = order('R1', ['RICE' => 2]); $p = planned([$o1]); must(recordCheck($p), 'check F5'); $c = activeCheckId($p);
$res = together([dispatchReq($p, $c), dispatchReq($p, $c), dispatchReq($p, $c)]);
$codes = array_map(static fn ($x) => $x['s'], $res); sort($codes);
check('F5 three simultaneous dispatches (different keys): one 200, two 409; exactly one SALE and one invoice', $codes === [200, 409, 409] && count(sales($o1)) === 1 && invoiceCount($o1) === 1, json_encode($codes));
$o1 = order('R2', ['ATTA' => 1]); $p = planned([$o1]); must(recordCheck($p), 'check F6'); $c = activeCheckId($p); $k = Uuid::v4();
$res = together([dispatchReq($p, $c, $k), dispatchReq($p, $c, $k)]);
check('F6 two simultaneous dispatches with the same key: both 200 (one executed, one replay); exactly one SALE and one invoice',
    $res[0]['s'] === 200 && $res[1]['s'] === 200 && count(sales($o1)) === 1 && invoiceCount($o1) === 1, $res[0]['s'] . ' ' . $res[1]['s']);

// =====================================================================================================================
echo "-- G. Emergency bypass (server-tool-only window): explicit, bounded, recorded, never over a counted shortage\n";
$oG = order('R3', ['RICE' => 3]); $pG = planned([$oG]);
$f6 = fp();
$r = dispatch($pG, null, null, true);
check('G1 no window: bypass dispatch refused, nothing written', $r['s'] === 409 && str_contains(msg($r), 'no emergency bypass is in force') && fp() === $f6, msg($r));
$w = bypassWindow(30);
$s = lstate($pG);
check('G2 window in force: state shows it (reason, expiry), dispatch still not "dispatchable" by a check', ($s['bypass']['id'] ?? null) === $w && !$s['dispatchable']);
$r = dispatch($pG, null);
check('G2 a dispatch that does not ask for the bypass is still refused (it must be chosen explicitly)', $r['s'] === 409 && str_contains(msg($r), 'chosen explicitly'), msg($r));
check('G2 the generic order-status Dispatched stays refused under the bypass', move($oG, 'DISPATCHED')['s'] === 409);
$logBefore = (int) DB::scalar("SELECT COUNT(*) FROM trip_reconciliation_control_log WHERE field = 'loading_bypass_used'");
$kG = Uuid::v4();
$r = dispatch($pG, null, $kG, true);
$row = planRow($pG);
check('G3 explicit bypass dispatch: 200; evidence EMERGENCY_BYPASS + window id; one SALE, one invoice; use recorded in the control log and audit',
    $r['s'] === 200 && $row['loading_evidence'] === 'EMERGENCY_BYPASS' && $row['dispatch_bypass_window_id'] === $w && count(sales($oG)) === 1 && invoiceCount($oG) === 1
    && (int) DB::scalar("SELECT COUNT(*) FROM trip_reconciliation_control_log WHERE field = 'loading_bypass_used'") === $logBefore + 1
    && (int) DB::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'trip_loading_bypassed' AND entity_id = :p", ['p' => $pG]) === 1, $r['raw']);
$t = trip($pG);
check('G3 trip view says "Loading not verified — emergency bypass", never Matched/confirmed', ($t['loading']['label'] ?? '') === 'Loading not verified — emergency bypass' && !str_contains(json_encode($t['loading']), 'Matched'));
$f7 = fp();
check('G3 replay of the bypass dispatch: nothing again', dispatch($pG, null, $kG, true)['s'] === 200 && fp() === $f7);
$oG2 = order('R1', ['ATTA' => 3]); $pG2 = planned([$oG2]);
must(recordCheck($pG2, static fn ($l) => '1'), 'short check G');
$f8 = fp();
$r = dispatch($pG2, null, null, true);
check('G4 the bypass never overrides a counted shortage that still applies: 409, nothing written', $r['s'] === 409 && str_contains(msg($r), 'does not override a counted shortage') && fp() === $f8, msg($r));
$oG3 = order('R2', ['RICE' => 1]); $oG4 = order('R3', ['RICE' => 1]); $pG3 = planned([$oG3, $oG4]);
must(http('POST', "/orders/$oG4/status", $tok['se1'], ['status' => 'CANCELLED', 'remarks' => 'cancelled']), 'cancel G4');
$f9 = fp();
$r = dispatch($pG3, null, null, true);
check('G5 the bypass keeps every other safeguard: a cancelled member still refuses the whole dispatch', $r['s'] >= 400 && fp() === $f9, msg($r));
$oG5 = order('R1', ['ATTA' => 1]);
$attaKeep = stock('ATTA');
DB::run("UPDATE products SET stock_qty = 0 WHERE id = :p", ['p' => $ids['ATTA']]);   // as a stock adjustment after the order was taken
$pG5 = planned([$oG5]);
$f10 = fp();
$r = dispatch($pG5, null, null, true);
check('G5 … and insufficient stock still refuses the dispatch under the bypass', $r['s'] === 409 && fp() === $f10, msg($r));
DB::run("UPDATE products SET stock_qty = :q WHERE id = :p", ['q' => $attaKeep, 'p' => $ids['ATTA']]);
// automatic expiry
endBypass($w);
$w2 = bypassWindow(2, 'short window for the expiry test, owner approved');
$oG6 = order('R2', ['RICE' => 1]); $pG6 = planned([$oG6]);
check('G6 a fresh 2-second window is in force', (lstate($pG6)['bypass']['id'] ?? null) === $w2);
for ($i = 0; $i < 60 && (int) DB::scalar('SELECT UTC_TIMESTAMP(3) >= expires_at FROM loading_gate_bypass_windows WHERE id = :w', ['w' => $w2]) !== 1; $i++) { usleep(100000); }
$f11 = fp();
$r = dispatch($pG6, null, null, true);
check('G6 after its expiry time the window lapses by itself (no write needed): bypass dispatch refused, state shows no bypass, nothing written',
    $r['s'] === 409 && str_contains(msg($r), 'expired') && lstate($pG6)['bypass'] === null && fp() === $f11
    && DB::scalar('SELECT ended_at FROM loading_gate_bypass_windows WHERE id = :w', ['w' => $w2]) === null, msg($r));
$refused = false;
try {
    DB::run("INSERT INTO loading_gate_bypass_windows (id, enabled_at, expires_at, reason, authorised_by, authorisation_ref, enabled_via)
             VALUES (:id, UTC_TIMESTAMP(3), UTC_TIMESTAMP(3) + INTERVAL 25 HOUR, 'a window longer than a day', 'Owner', 'phone call ref 123456', 'test')", ['id' => Uuid::v4()]);
} catch (\PDOException $e) { $refused = str_contains($e->getMessage(), 'chk_lgbw_bounded'); }
check('G7 the database itself refuses a window longer than 24 hours (bounded expiry)', $refused);

// =====================================================================================================================
echo "-- H. Go-live boundary and what happens after a confirmed dispatch (P28b/P28c unchanged)\n";
DB::run('UPDATE vehicle_plans SET loading_evidence = NULL WHERE id = :p', ['p' => $pA]);   // as M14 leaves a plan dispatched before it
$t = trip($pA);
check('H1 a trip dispatched before P28d (no evidence recorded): "Loading not recorded (dispatched before loading confirmation started)"; no check invented',
    ($t['loading']['evidence'] ?? '') === 'NOT_RECORDED' && str_contains($t['loading']['label'], 'dispatched before loading confirmation started')
    && (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_loading_checks WHERE vehicle_plan_id = :p', ['p' => $pA]) === 0);
must(complete($pA), 'complete A (nothing attempted)');
check('H1 completed after go-live: its expected returns keep the basis "planned — loading not recorded"',
    expectations($oA) !== [] && array_unique(array_column(expectations($oA), 'quantity_basis')) === ['PLANNED_LOADING_NOT_RECORDED'], json_encode(array_column(expectations($oA), 'quantity_basis')));
foreach (data(must(http('GET', "/driver/vehicle-plans/$pB", $tok['drv1']), 'trip B'))['stops'] ?? [] as $stop) {
    http('POST', "/driver/vehicle-plans/$pB/stops/{$stop['id']}/arrived", $tok['drv1'], ['idempotencyKey' => Uuid::v4()]);
}
deliver($pB, $oB, 'PARTIAL', ['RICE' => 6, 'ATTA' => 3]);
must(complete($pB), 'complete B');
$eB2 = expectations($oB2);
check('H2 confirmed trip completed with an unattempted order: expected return recorded once, basis LOADED_CONFIRMED, same quantity (4 KG)',
    count($eB2) === 1 && $eB2[0]['quantity_basis'] === 'LOADED_CONFIRMED' && near((float) $eB2[0]['expected_qty'], 4.0), json_encode($eB2));
$r0 = stock('RICE');
$ei = attemptLines($oB)[0]['id'];
$r = tripReceipt($pB, [['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $ei, 'saleableQty' => '4', 'damagedQty' => '0']]);
check('H3 P28b receipt on the confirmed trip unchanged: 4 KG restocked once', $r['s'] === 200 && near(stock('RICE'), $r0 + 4), msg($r));
must(http('POST', "/vehicle-plans/$pB/orders/$oB/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]), 'release B');
$pR = planned([$oB]);
$s = lstate($pR);
check('H4 re-planned order: the new plan needs its own check; its line is the remaining 4 KG', !$s['dispatchable'] && count($s['lines']) === 1 && near((float) $s['lines'][0]['plannedQty'], 4.0), json_encode($s['lines']));
must(recordCheck($pR), 'check R');
$redis0 = movements('RETURN_REDISPATCH'); $sale0 = count(sales($oB)); $inv0 = invoiceCount($oB); $r0 = stock('RICE');
$r = dispatch($pR, activeCheckId($pR));
check('H4 re-plan dispatch with its check: one RETURN_REDISPATCH (−4 KG), no new SALE, no new invoice; evidence CONFIRMED',
    $r['s'] === 200 && movements('RETURN_REDISPATCH') === $redis0 + 1 && count(sales($oB)) === $sale0 && invoiceCount($oB) === $inv0 && near(stock('RICE'), $r0 - 4)
    && planRow($pR)['loading_evidence'] === 'CONFIRMED', msg($r));
function movements(string $type): int { return (int) DB::scalar('SELECT COUNT(*) FROM stock_movements WHERE type = :t', ['t' => $type]); }
must(declareShortage($pA, (string) expectations($oA)[0]['id'], '1', 'EXPECTATION', 'not found on the vehicle', 'checking godown'), 'P28c shortage on a pre-P28d trip');
check('H5 P28c shortage workflow on a trip dispatched before P28d still works', (int) DB::scalar('SELECT COUNT(*) FROM trip_return_shortages WHERE order_id = :o', ['o' => $oA]) === 1);
function declareShortage(string $p, string $sid, string $qty, string $type, string $drv, string $why): array
{ global $tok; return http('POST', "/vehicle-plans/$p/stock-reconciliation/shortages", $tok['admin'], ['idempotencyKey' => Uuid::v4(), 'lines' => [['sourceType' => $type, 'sourceId' => $sid, 'qty' => $qty, 'driverExplanation' => $drv, 'adminReason' => $why]]]); }

// =====================================================================================================================
echo "-- J. Activation safeguard: the DATABASE refuses dispatches by old code (stale worker / request in flight)\n";
const OLD_PORT = 8987;
$old = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', OLD_PORT, escapeshellarg(__DIR__ . '/test_trip_p28d_oldcode_router.php')),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipesOld, __DIR__);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', OLD_PORT) === false; $i++) { usleep(100000); }
register_shutdown_function(function () use ($old): void { if (is_resource($old)) { proc_terminate($old); proc_close($old); } });
function oldHttp(string $m, string $path, string $tok, array $body = []): array
{
    $ch = curl_init('http://127.0.0.1:' . OLD_PORT . '/api/v1' . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok]]);
    $raw = (string) curl_exec($ch);
    return ['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true), 'raw' => $raw];
}
/** Holds $lockSql on its own connection, sends $req, waits until it is blocked (processlist), runs $whileWaiting, releases. */
function holdSendRelease(string $lockSql, array $params, callable $send, string $infoLike, callable $whileWaiting): array
{
    $pdo = new PDO('mysql:host=127.0.0.1;port=' . getenv('DB_PORT') . ';dbname=sadms_p28d_trip_test;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->beginTransaction(); $pdo->prepare($lockSql)->execute($params);
    $holder = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    [$mh, $ch] = $send();
    $waited = false; $deadline = microtime(true) + 8;
    do { curl_multi_exec($mh, $run); usleep(20000);
        $waited = (int) DB::scalar("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND ID NOT IN (:h, CONNECTION_ID()) AND INFO LIKE :q", ['h' => $holder, 'q' => $infoLike]) > 0;
    } while (!$waited && microtime(true) < $deadline);
    $whileWaiting();
    $pdo->commit();
    do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run > 0);
    $raw = (string) curl_multi_getcontent($ch);
    return [['s' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true), 'raw' => $raw], $waited];
}
function multiReq(int $port, string $m, string $path, string $tok, array $body): array
{
    $mh = curl_multi_init(); $ch = curl_init("http://127.0.0.1:$port/api/v1$path");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok]]);
    curl_multi_add_handle($mh, $ch);
    return [$mh, $ch];
}
gateLive();
$oJ = order('R1', ['RICE' => 2]); $pJ = planned([$oJ]);
$f = fp();
$r = oldHttp('POST', "/vehicle-plans/$pJ/dispatch", $tok['admin']);
check('J1 P28c code (a stale worker) dispatching a PLANNED plan after go-live: refused by the database, nothing written (no SALE, invoice, status)',
    $r['s'] >= 400 && fp() === $f && planRow($pJ)['status'] === 'PLANNED' && count(sales($oJ)) === 0 && invoiceCount($oJ) === 0, $r['s'] . ' ' . substr($r['raw'], 0, 160));
$r = oldHttp('POST', "/orders/$oJ/status", $tok['admin'], ['status' => 'DISPATCHED', 'remarks' => 'old screen']);
check('J2 P28c code, generic order-status Dispatched of a plan member after go-live: refused by the database, nothing written',
    $r['s'] >= 400 && fp() === $f && status($oJ) === 'PACKED', $r['s'] . ' ' . substr($r['raw'], 0, 160));
$oJ3 = order('R2', ['RICE' => 1]);
$r = oldHttp('POST', "/orders/$oJ3/status", $tok['admin'], ['status' => 'DISPATCHED', 'remarks' => 'no plan']);
check('J3 P28c code, an order on no vehicle plan: generic Dispatched still works (unchanged)', $r['s'] === 200 && count(sales($oJ3)) === 1 && invoiceCount($oJ3) === 1, $r['raw']);
// a request already running old code when the gate is switched on
gateOff();
$oJ4 = order('R3', ['RICE' => 3]); $pJ4 = planned([$oJ4]);
$f = fp(true, false);
[$r, $waited] = holdSendRelease('SELECT id FROM vehicle_plans WHERE id = ? FOR UPDATE', [$pJ4],
    fn () => multiReq(OLD_PORT, 'POST', "/vehicle-plans/$pJ4/dispatch", $tok['admin'], []), '%vehicle_plans%FOR UPDATE%', fn () => gateLive());
check("J4 P28c dispatch already in flight (waiting on the plan row) when the gate is switched on: refused when it reaches its writes; whole dispatch rolled back (waited: " . ($waited ? 'yes' : 'no') . ')',
    $waited && $r['s'] >= 400 && planRow($pJ4)['status'] === 'PLANNED' && status($oJ4) === 'PACKED' && count(sales($oJ4)) === 0 && invoiceCount($oJ4) === 0 && fp(true, false) === $f,
    $r['s'] . ' ' . substr($r['raw'], 0, 160));
// the new code decided "gate off, nothing to check", then the gate went on before its final write
gateOff();
$oJ5 = order('R1', ['ATTA' => 1]); $pJ5 = planned([$oJ5]);
$f = fp(true, false);
[$r, $waited] = holdSendRelease('SELECT id FROM products WHERE id = ? FOR UPDATE', [$ids['ATTA']],
    fn () => multiReq(PORT, 'POST', "/vehicle-plans/$pJ5/dispatch", $tok['admin'], []), '%UPDATE products SET stock_qty%', fn () => gateLive());
$via = str_contains(msg($r), 'loading must be confirmed') ? 'database gate at the plan write' : (str_contains(msg($r), 'Confirm loaded quantities first') ? 'snapshot conflict -> whole-attempt retry -> application gate' : 'other');
check("J5 P28d code past its loading decision (gate was off) when the gate goes on: refused 409 ($via), whole dispatch rolled back (waited: " . ($waited ? 'yes' : 'no') . ')',
    $waited && $r['s'] === 409 && $via !== 'other' && planRow($pJ5)['status'] === 'PLANNED' && status($oJ5) === 'PACKED' && count(sales($oJ5)) === 0
    && invoiceCount($oJ5) === 0 && fp(true, false) === $f, $r['s'] . ' ' . msg($r));
check('J6 the database gate keeps the new-code paths working: confirmed dispatch of the same plan afterwards succeeds once',
    recordCheck($pJ5)['s'] === 200 && dispatch($pJ5, activeCheckId($pJ5))['s'] === 200 && count(sales($oJ5)) === 1 && invoiceCount($oJ5) === 1);
proc_terminate($old);

// =====================================================================================================================
echo "-- I. Read model and audit\n";
$hist = lstate($pB)['history'];
check('I1 history keeps every check of a plan (LC-1 short, LC-2 superseded by reopen, LC-3 used for dispatch), newest first',
    array_column($hist, 'label') === ['LC-3', 'LC-2', 'LC-1'] && $hist[0]['usedForDispatchAt'] !== null && $hist[1]['supersededReason'] === 'PLAN_REOPENED' && $hist[2]['result'] === 'SHORT', json_encode($hist));
check('I2 every recorded check left one audit row "trip_loading_checked"', (int) DB::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'trip_loading_checked' AND entity_id = :p", ['p' => $pB]) === 3);
$s = lstate($pB);
check('I3 a dispatched plan: evidence shown, nothing more to do', $s['planStatus'] === 'DISPATCHED' || $s['planStatus'] === 'COMPLETED');

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
