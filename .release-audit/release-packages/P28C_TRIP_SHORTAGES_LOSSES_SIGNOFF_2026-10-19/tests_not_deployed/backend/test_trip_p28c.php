<?php declare(strict_types=1);
/**
 * P28c — shortages, loss approval, damaged decisions, linked loss recovery, corrections, sign-off / reopen
 * (design work/P28c_shortage_loss_signoff_design/DESIGN_P28c.md, checklist ACCEPTANCE_CHECKLIST.md sections A–K).
 * Real HTTP through test_trip_p28c_router.php with PHP_CLI_SERVER_WORKERS=4 (concurrent cases hit separate workers /
 * DB connections). Synthetic data only.
 * Database (structure only + migrations M12 and M13):
 *   CREATE DATABASE sadms_p28c_trip_test; mysqldump --no-data <SADMS db with M12> | mysql sadms_p28c_trip_test;
 *   mysql sadms_p28c_trip_test < database/migrations/2026_10_19_trip_shortages_losses_signoff.sql
 *   php test_trip_p28c.php            (TEST_DB_PORT=3325 for another server)
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
if (getenv('TEST_DB_PORT')) { putenv('DB_PORT=' . getenv('TEST_DB_PORT')); }
putenv('DB_NAME=sadms_p28c_trip_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p28c-trip-actions-0000000000');
putenv('TEST_DB_PORT=' . getenv('DB_PORT'));
putenv('PHP_CLI_SERVER_WORKERS=4');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/vendor/autoload.php';

use App\Core\Database as DB;
use App\Support\Money;
use App\Support\Uuid;

const PORT = 8984;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_trip_p28c_router.php')),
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
    $pdo = new PDO('mysql:host=127.0.0.1;port=' . getenv('DB_PORT') . ';dbname=sadms_p28c_trip_test;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->beginTransaction();
    $pdo->prepare($lockSql)->execute($params);
    // A request blocked on the held row shows in the server's processlist executing its locking read (state
    // "Statistics", statement "... FOR UPDATE") — counted per connection, excluding this test's own connections.
    $holder = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $waits = static fn (): int => (int) DB::scalar(
        "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND ID NOT IN (:h, CONNECTION_ID())
            AND STATE = 'Statistics' AND INFO LIKE '%FOR UPDATE%'", ['h' => $holder]);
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
// P28c helpers
// =====================================================================================================================
function actReq(string $p, string $path, array $body): array { global $tok; return ['POST', "/vehicle-plans/$p/stock-reconciliation/$path", $tok['admin'], $body + ['idempotencyKey' => Uuid::v4()]]; }
function act(string $p, string $path, array $body): array { [$m, $u, $t, $b] = actReq($p, $path, $body); return http($m, $u, $t, $b); }
function declareReq(string $p, string $sid, string $qty, string $type = 'ATTEMPT_LINE', string $drv = 'bag fell at stop 3', string $why = 'vehicle being searched', ?string $key = null): array
{
    return actReq($p, 'shortages', ['lines' => [['sourceType' => $type, 'sourceId' => $sid, 'qty' => $qty, 'driverExplanation' => $drv, 'adminReason' => $why]]] + ($key ? ['idempotencyKey' => $key] : []));
}
function declareShortage(string $p, string $sid, string $qty, string $type = 'ATTEMPT_LINE', string $drv = 'bag fell at stop 3', string $why = 'vehicle being searched'): array
{ [$m, $u, $t, $b] = declareReq($p, $sid, $qty, $type, $drv, $why); return http($m, $u, $t, $b); }
function approveReq(string $p, string $sh, string $qty, string $reason = 'searched vehicle and godown, not found', bool $confirm = true, ?string $key = null): array
{ return actReq($p, 'losses', ['reason' => $reason, 'confirm' => $confirm, 'lines' => [['shortageId' => $sh, 'qty' => $qty]]] + ($key ? ['idempotencyKey' => $key] : [])); }
function approve(string $p, string $sh, string $qty, string $reason = 'searched vehicle and godown, not found', bool $confirm = true): array
{ [$m, $u, $t, $b] = approveReq($p, $sh, $qty, $reason, $confirm); return http($m, $u, $t, $b); }
function decideReq(string $p, string $refType, string $refId, string $dispose, string $restock, ?string $note = 'sealed inner pouch intact', ?string $key = null): array
{ return actReq($p, 'damaged-decisions', ['reason' => 'outer bag torn and spilled', 'inspectionNote' => $note, 'lines' => [['refType' => $refType, 'refId' => $refId, 'disposeQty' => $dispose, 'restockQty' => $restock]]] + ($key ? ['idempotencyKey' => $key] : [])); }
function decide(string $p, string $refType, string $refId, string $dispose, string $restock, ?string $note = 'sealed inner pouch intact', ?string $key = null): array
{ [$m, $u, $t, $b] = decideReq($p, $refType, $refId, $dispose, $restock, $note, $key); return http($m, $u, $t, $b); }
function recoverReq(string $p, string $loss, string $s, string $d, ?string $key = null): array
{ return actReq($p, 'recoveries', ['lossFactId' => $loss, 'saleableQty' => $s, 'damagedQty' => $d, 'reason' => 'found behind pallets at godown'] + ($key ? ['idempotencyKey' => $key] : [])); }
function recover(string $p, string $loss, string $s, string $d, ?string $key = null): array { [$m, $u, $t, $b] = recoverReq($p, $loss, $s, $d, $key); return http($m, $u, $t, $b); }
function correctReq(string $p, string $type, string $id, string $reason = 'entered the wrong quantity', ?string $key = null): array
{ return actReq($p, 'corrections', ['entryType' => $type, 'entryId' => $id, 'reason' => $reason] + ($key ? ['idempotencyKey' => $key] : [])); }
function correct(string $p, string $type, string $id, string $reason = 'entered the wrong quantity', ?string $key = null): array { [$m, $u, $t, $b] = correctReq($p, $type, $id, $reason, $key); return http($m, $u, $t, $b); }
function signOffReq(string $p, bool $confirm = true): array { return actReq($p, 'sign-off', ['note' => 'counted with the driver', 'confirm' => $confirm]); }
function signOff(string $p, bool $confirm = true): array { [$m, $u, $t, $b] = signOffReq($p, $confirm); return http($m, $u, $t, $b); }
function reopen(string $p, string $reason = 'lost bag found at the godown'): array { return act($p, 'reopen', ['reason' => $reason, 'confirm' => true]); }
function trip(string $p): array { global $tok; return data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin'])); }
function lineOf(array $trip, string $o, string $sku = 'S-RICE'): ?array
{ foreach ($trip['orders'] as $x) { if ($x['orderId'] === $o) { foreach ($x['lines'] as $l) { if ($l['sku'] === $sku) { return $l; } } } } return null; }
function shortageIdOf(string $o): string { return (string) DB::scalar('SELECT id FROM trip_return_shortages WHERE order_id = :o ORDER BY created_at DESC LIMIT 1', ['o' => $o]); }
function lossOf(string $o): string { return (string) DB::scalar("SELECT id FROM delivery_rejection_returns WHERE order_id = :o AND disposition = 'WRITTEN_OFF' AND reversed_at IS NULL ORDER BY created_at DESC LIMIT 1", ['o' => $o]); }
function factOf(string $o, string $disp): string { return (string) DB::scalar('SELECT id FROM delivery_rejection_returns WHERE order_id = :o AND disposition = :d AND reversed_at IS NULL ORDER BY created_at DESC LIMIT 1', ['o' => $o, 'd' => $disp]); }
function movements(string $type): int { return (int) DB::scalar('SELECT COUNT(*) FROM stock_movements WHERE type = :t', ['t' => $type]); }
function near(float $a, float $b): bool { return abs($a - $b) < 0.0000001; }
/** Fingerprint of every table P28b/P28c or money touches — "nothing was changed". */
function fp(): string
{
    $out = [];
    foreach (['products' => 'id, stock_qty', 'stock_movements' => 'id', 'delivery_rejection_returns' => 'id, reversed_at, returned_qty', 'trip_return_shortages' => 'id',
              'trip_shortage_withdrawals' => 'id', 'trip_loss_recoveries' => 'id, reversed_at', 'damaged_goods_decisions' => 'id, reversed_at',
              'trip_reconciliation_signoffs' => 'id', 'trip_reconciliation_corrections' => 'id', 'orders' => 'id, status, payment_status',
              'payments' => 'id', 'credit_notes' => 'id', 'invoices' => 'id', 'retailers' => 'id, outstanding_amount', 'delivery_return_reconsumptions' => 'id, reversed_at',
              'partial_delivery_closures' => 'id', 'vehicle_plans' => 'id, status, stock_reconciled_at'] as $t => $cols) {
        $out[$t] = DB::select("SELECT $cols FROM `$t` ORDER BY id");
    }
    return md5((string) json_encode($out));
}
/** Design §1 balance on every completed, non-cancelled line: E = R + G + W + M + Aw; G-splits; loss ledger. */
function balanced(array $trip): array
{
    $bad = [];
    foreach ($trip['orders'] as $o) {
        foreach ($o['lines'] as $l) {
            if ($o['cancelledAfterDispatch'] || $l['legacyResolvedQty'] > 0) { continue; }
            $e = $l['notAcceptedQty'] + $l['expectedNotAttemptedQty'];
            $sum = $l['restockedQty'] + $l['damagedQty'] + $l['lostQty'] + $l['missingQty'] + $l['awaitingReturnQty'];
            $g = $l['damagedUndecidedQty'] + $l['damagedDisposedQty'] + $l['damagedRestockedQty'];
            $ledger = $l['recoveredSaleableQty'] + $l['recoveredDamagedQty'] + $l['netLostQty'];
            if (!near($e, $sum) || !near($g, $l['damagedQty'] + $l['recoveredDamagedQty']) || !near($l['lostQty'], $ledger) || !near($l['pendingReturnQty'], $l['missingQty'] + $l['awaitingReturnQty'])) {
                $bad[] = $o['orderNumber'] . ' ' . $l['sku'] . ' ' . json_encode(compact('e', 'sum', 'g', 'ledger') + ['lost' => $l['lostQty'], 'dmg' => $l['damagedQty']]);
            }
        }
    }
    return $bad;
}
/** A write-off as recorded before P28c (test fixture only — the switch the M13 trigger honours; the app never sets it). */
function historicalWriteOff(string $o, string $ei, string $qty, ?string $key = null, ?string $fingerprint = null): string
{
    global $ids;
    $row = DB::selectOne('SELECT dei.order_item_id, dei.rejected_qty, oi.product_id FROM delivery_event_items dei JOIN order_items oi ON oi.id = dei.order_item_id WHERE dei.id = :i', ['i' => $ei]);
    $active = (string) DB::scalar('SELECT COALESCE(SUM(returned_qty), 0) FROM delivery_rejection_returns WHERE source_id = :s AND reversed_at IS NULL', ['s' => $ei]);
    $before = Money::sub((string) $row['rejected_qty'], $active);
    $id = Uuid::v4();
    DB::run('SET @sadms_fixture_historical_write_off = 1');
    DB::insert('delivery_rejection_returns', ['id' => $id, 'tenant_id' => $ids['T'], 'order_id' => $o, 'order_item_id' => $row['order_item_id'], 'delivery_event_item_id' => $ei,
        'product_id' => $row['product_id'], 'returned_qty' => $qty, 'disposition' => 'WRITTEN_OFF', 'reason' => 'Synthetic', 'actor_user_id' => $ids['admin'],
        'stock_movement_id' => null, 'pending_before' => $before, 'pending_after' => Money::sub($before, $qty), 'idempotency_key' => $key ?? Uuid::v4(),
        'request_fingerprint' => $fingerprint ?? str_repeat('0', 64)]);
    DB::run('SET @sadms_fixture_historical_write_off = 0');
    return $id;
}
/** A completed trip: each order delivered partially (given KG of RICE / BAG of ATTA delivered; 0 = Cancel Delivery). */
function tripWith(array $orders, array $deliveredByOrder): array
{
    $p = plan(array_values($orders));
    foreach ($orders as $k => $o) {
        $d = $deliveredByOrder[$k];
        if ($d === []) { deliver($p, $o, 'CANCELLED'); } else { deliver($p, $o, 'PARTIAL', $d); }
    }
    must(complete($p), 'complete');
    $ei = [];
    foreach ($orders as $k => $o) { $ei[$k] = attemptLines($o)[0]['id']; }
    return [$p, $ei];
}
function planCreateReq(array $orderIds): array
{
    global $ids, $tok;
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    return http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids['V'], 'driverId' => $ids['drv.d'], 'godownId' => $ids['G'], 'orderIds' => $orderIds]);
}
$line = static fn (string $ei, string $s, string $d = '0'): array => ['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $ei, 'saleableQty' => $s, 'damagedQty' => $d];

// =====================================================================================================================
echo "-- A. Direct Write Off removed (O1), server and DB\n";
seed();
$o = order('R1', ['RICE' => 10]);
[$p, $ei] = tripWith(['o' => $o], ['o' => ['RICE' => 6]]); $ei = $ei['o'];
$before = fp();
$r = orderReceipt($o, [['deliveryEventItemId' => $ei, 'returnQty' => '1', 'disposition' => 'WRITTEN_OFF']]);
check('A1 order-level Write Off refused (422, points to Declare Shortage), nothing written', $r['s'] === 422 && str_contains(msg($r), 'Declare Shortage') && fp() === $before, msg($r));
$key = Uuid::v4();
$fpPayload = ['orderId' => $o, 'reason' => 'Synthetic', 'items' => [(function () use ($ei) { $i = ['deliveryEventItemId' => $ei, 'returnQty' => Money::weight('1'), 'disposition' => 'WRITTEN_OFF']; ksort($i); return $i; })()]];
ksort($fpPayload);
historicalWriteOff($o, $ei, '1', $key, hash('sha256', (string) json_encode($fpPayload, JSON_THROW_ON_ERROR)));
$n = count(records($o));
$r = orderReceipt($o, [['deliveryEventItemId' => $ei, 'returnQty' => '1', 'disposition' => 'WRITTEN_OFF']], $key);
check('A2 exact replay of a write-off request recorded before P28c still answers 200, nothing new', $r['s'] === 200 && count(records($o)) === $n, msg($r));
$r = orderReceipt($o, [['deliveryEventItemId' => $ei, 'returnQty' => '2', 'disposition' => 'WRITTEN_OFF']], $key);
check('A2 same key, other content -> 409', $r['s'] === 409, msg($r));
$r = tripReceipt($p, [['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $ei, 'saleableQty' => '1', 'damagedQty' => '0', 'disposition' => 'WRITTEN_OFF']]);
check('A3 trip receipt accepts only saleable/damaged (an extra field changes nothing: saleable 1 recorded as RESTOCK)', $r['s'] === 200 && factOf($o, 'RESTOCK') !== '', msg($r));
$trig = false;
try {
    DB::insert('delivery_rejection_returns', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'order_id' => $o, 'order_item_id' => DB::scalar('SELECT order_item_id FROM delivery_event_items WHERE id = :i', ['i' => $ei]),
        'delivery_event_item_id' => $ei, 'product_id' => $ids['RICE'], 'returned_qty' => '1', 'disposition' => 'WRITTEN_OFF', 'reason' => 'x', 'actor_user_id' => $ids['admin'],
        'pending_before' => '2', 'pending_after' => '1', 'idempotency_key' => Uuid::v4(), 'request_fingerprint' => str_repeat('0', 64)]);
} catch (\PDOException $e) { $trig = str_contains($e->getMessage(), 'declared shortage'); }
check('A4 DB trigger: a new WRITTEN_OFF without a shortage is refused even by direct SQL', $trig);
$t = trip($p);
$ret = array_values(array_filter($t['returns'], static fn ($x) => $x['disposition'] === 'WRITTEN_OFF'));
check('A5 historical write-off shown as recorded and flagged historical', count($ret) === 1 && $ret[0]['historicalWriteOff'] === true && near($ret[0]['returnedQty'], 1.0));

// =====================================================================================================================
echo "-- B. Declare Shortage -> Approve Loss (O2)\n";
seed();
$oB = order('R1', ['RICE' => 10]); $oB2 = order('R2', ['RICE' => 5]); $oB3 = order('R3', ['RICE' => 4]); $oB4 = order('R1', ['RICE' => 3]);
$pB0 = plan([$oB]); deliver($pB0, $oB, 'PARTIAL', ['RICE' => 6]);
$eiB0 = attemptLines($oB)[0]['id'];
check('B0 declaring on a trip still out is refused (409)', declareShortage($pB0, $eiB0, '1')['s'] === 409);
must(complete($pB0), 'complete');
[$pB, $eiB] = tripWith(['b2' => $oB2, 'b3' => $oB3, 'b4' => $oB4], ['b2' => ['RICE' => 1], 'b3' => ['RICE' => 1], 'b4' => ['RICE' => 2]]);
must(tripReceipt($pB0, [$line($eiB0, '2', '1')]), 'receipt 2+1');
$s0 = stock('RICE');
$r1 = declareShortage($pB0, $eiB0, '2'); $r2 = declareShortage($pB0, $eiB0, '1', 'ATTEMPT_LINE', ''); $r3 = declareShortage($pB0, $eiB0, '1', 'ATTEMPT_LINE', 'x', 'short');
check('B1 declare above awaiting (2 of 1) / without driver explanation / short admin reason -> 422', $r1['s'] === 422 && $r2['s'] === 422 && $r3['s'] === 422, msg($r1));
$r = declareShortage($pB0, $eiB0, '1');
$sh = DB::selectOne('SELECT * FROM trip_return_shortages WHERE order_id = :o', ['o' => $oB]);
check('B1 declared 1: driver explanation and admin reason stored separately, explanation labelled told to admin', $r['s'] === 200 && $sh['driver_explanation'] === 'bag fell at stop 3'
    && $sh['admin_reason'] === 'vehicle being searched' && $sh['explanation_source'] === 'TOLD_TO_ADMIN', msg($r));
$l = lineOf(trip($pB0), $oB);
check('B2 declaring changes no stock and no write-off; line "Missing", missing 1, awaiting 0', near(stock('RICE'), $s0) && $l['state'] === 'MISSING' && near($l['missingQty'], 1) && near($l['awaitingReturnQty'], 0) && near($l['lostQty'], 0), json_encode($l));
$a1 = approve($pB0, $sh['id'], '1', 'searched vehicle and godown, not found', false); $a2 = approve($pB0, $sh['id'], '2'); $a3 = approve($pB0, $sh['id'], '1', 'short');
check('B3 approve without confirmation / above missing / short reason -> 422', $a1['s'] === 422 && $a2['s'] === 422 && $a3['s'] === 422, msg($a2));
$r = approve($pB0, $sh['id'], '1');
$l = lineOf(trip($pB0), $oB);
$loss = DB::selectOne("SELECT * FROM delivery_rejection_returns WHERE order_id = :o AND disposition = 'WRITTEN_OFF'", ['o' => $oB]);
check('B3 approve 1: WRITTEN_OFF linked to the shortage, no stock change; line lost 1, missing 0, now "Damaged — awaiting decision"', $r['s'] === 200 && $loss['shortage_id'] === $sh['id']
    && near(stock('RICE'), $s0) && near($l['lostQty'], 1) && near($l['missingQty'], 0) && $l['state'] === 'DAMAGED_UNDECIDED', json_encode($l));
$au = DB::select("SELECT action, user_id FROM audit_logs WHERE entity_id = :o AND action IN ('trip_shortage_declared','trip_loss_approved') ORDER BY created_at", ['o' => $oB]);
check('B4 same Super Admin declared and approved, as two separate audited actions', count($au) === 2 && $au[0]['user_id'] === $au[1]['user_id'] && $au[0]['action'] === 'trip_shortage_declared');
// B5: a receipt after declaration lowers Missing automatically
must(declareShortage($pB, $eiB['b2'], '3'), 'declare 3');
must(tripReceipt($pB, [$line($eiB['b2'], '2')]), 'receipt 2');
$l = lineOf(trip($pB), $oB2);
$shB2 = shortageIdOf($oB2);
check('B5 4 not back, 3 declared, then 2 received: missing = min(3, 2) = 2, awaiting 0', near($l['missingQty'], 2) && near($l['awaitingReturnQty'], 0), json_encode($l));
check('B5 approving 3 refused (only 2 still missing); approving 2 accepted', approve($pB, $shB2, '3')['s'] === 422 && approve($pB, $shB2, '2')['s'] === 200);
// B6: withdraw only the open part
must(declareShortage($pB, $eiB['b3'], '2'), 'declare b3');
$shB3 = shortageIdOf($oB3);
$w1 = act($pB, "shortages/$shB3/withdraw", ['qty' => '1', 'reason' => 'driver found one bag in the cabin']);
$l = lineOf(trip($pB), $oB3);
check('B6 withdraw 1 of 2: missing 1, awaiting 2 (3 not back)', $w1['s'] === 200 && near($l['missingQty'], 1) && near($l['awaitingReturnQty'], 2), json_encode($l));
check('B6 withdraw 2 (only 1 open) refused; short reason refused', act($pB, "shortages/$shB3/withdraw", ['qty' => '2', 'reason' => 'driver found one bag'])['s'] === 422
    && act($pB, "shortages/$shB3/withdraw", ['qty' => '1', 'reason' => 'short'])['s'] === 422);
// B7: simultaneous approvals of the same quantity
must(declareShortage($pB, $eiB['b4'], '1'), 'declare b4');
$shB4 = shortageIdOf($oB4);
$res = together([approveReq($pB, $shB4, '1'), approveReq($pB, $shB4, '1')]);
$okN = count(array_filter($res, static fn ($x) => $x['s'] === 200));
check('B7 two simultaneous approvals of the same 1 KG -> exactly one; one loss fact', $okN === 1 && (int) DB::scalar("SELECT COUNT(*) FROM delivery_rejection_returns WHERE order_id = :o AND disposition = 'WRITTEN_OFF'", ['o' => $oB4]) === 1,
    json_encode(array_map(static fn ($x) => $x['s'], $res)));
check('B7 return_status cache: a line resolved only by an approved loss reads WRITTEN_OFF (active facts only)',
    DB::scalar('SELECT return_status FROM delivery_event_items WHERE id = :i', ['i' => $eiB['b4']]) === 'WRITTEN_OFF');
check('B balance holds on every line (trip 1, trip 2)', balanced(trip($pB0)) === [] && balanced(trip($pB)) === [], json_encode([balanced(trip($pB0)), balanced(trip($pB))]));

// =====================================================================================================================
echo "-- C. Damaged decisions (O5)\n";
$dmg = factOf($oB, 'DAMAGED_RECEIVED');
$s0 = stock('RICE'); $mv0 = movements('REJECTED_RETURN');
check('C1 return-to-stock without an inspection note -> 422; 0.5 + 0.6 of 1 -> 422', decide($pB0, 'RECEIPT', $dmg, '0', '0.6', '')['s'] === 422 && decide($pB0, 'RECEIPT', $dmg, '0.5', '0.6')['s'] === 422);
$key = Uuid::v4();
$r = decide($pB0, 'RECEIPT', $dmg, '0.4', '0.6', 'sealed inner pouch intact', $key);
check('C1/C2 split 0.4 dispose + 0.6 back to stock: stock +0.6 once (one movement), disposal moves nothing', $r['s'] === 200 && near(stock('RICE'), $s0 + 0.6) && movements('REJECTED_RETURN') === $mv0 + 1, msg($r));
$r = decide($pB0, 'RECEIPT', $dmg, '0.4', '0.6', 'sealed inner pouch intact', $key);
check('C2 replay of the same decision: 200, nothing new', $r['s'] === 200 && near(stock('RICE'), $s0 + 0.6) && movements('REJECTED_RETURN') === $mv0 + 1);
check('C2 same key, other split -> 409', decide($pB0, 'RECEIPT', $dmg, '0.5', '0.5', 'sealed inner pouch intact', $key)['s'] === 409);
check('C3 nothing left awaiting a decision: a further 0.1 refused', decide($pB0, 'RECEIPT', $dmg, '0.1', '0')['s'] === 422);
$oC = order('R2', ['ATTA' => 3]);
[$pC, $eiC] = tripWith(['c' => $oC], ['c' => ['ATTA' => 1]]);
must(tripReceipt($pC, [$line($eiC['c'], '0', '2')]), 'receipt 2 BAG damaged');
$dmgC = factOf($oC, 'DAMAGED_RECEIVED');
check('C4 whole-unit rule: 0.5 BAG disposal refused', decide($pC, 'RECEIPT', $dmgC, '0.5', '0')['s'] === 422);
check('C3 partial decision: dispose 1 of 2 BAG, the rest stays "Damaged — awaiting decision"', decide($pC, 'RECEIPT', $dmgC, '1', '0')['s'] === 200
    && lineOf(trip($pC), $oC, 'S-ATTA')['state'] === 'DAMAGED_UNDECIDED' && near(lineOf(trip($pC), $oC, 'S-ATTA')['damagedUndecidedQty'], 1));
$res = together([decideReq($pC, 'RECEIPT', $dmgC, '1', '0'), decideReq($pC, 'RECEIPT', $dmgC, '1', '0')]);
check('C5 two simultaneous decisions on the last 1 BAG -> exactly one', count(array_filter($res, static fn ($x) => $x['s'] === 200)) === 1
    && near((float) DB::scalar('SELECT SUM(qty) FROM damaged_goods_decisions WHERE damaged_ref = :r AND reversed_at IS NULL', ['r' => $dmgC]), 2.0));

// =====================================================================================================================
echo "-- D. Linked recovery after loss (O6, Q1, Q2)\n";
$lossB = lossOf($oB);
$lossRow = DB::selectOne('SELECT * FROM delivery_rejection_returns WHERE id = :i', ['i' => $lossB]);
$s0 = stock('RICE');
$r = recover($pB0, $lossB, '0.7', '0.3');
$l = lineOf(trip($pB0), $oB);
check('D1/D2 recovery 0.7 saleable + 0.3 damaged: stock +0.7 only; loss fact byte-identical; lost 1, recovered 1, net lost 0; recovered damaged awaits a decision',
    $r['s'] === 200 && near(stock('RICE'), $s0 + 0.7) && DB::selectOne('SELECT * FROM delivery_rejection_returns WHERE id = :i', ['i' => $lossB]) == $lossRow
    && near($l['lostQty'], 1) && near($l['recoveredSaleableQty'] + $l['recoveredDamagedQty'], 1) && near($l['netLostQty'], 0) && $l['state'] === 'DAMAGED_UNDECIDED', json_encode($l));
check('D3 nothing left of this loss: a further 0.1 refused', recover($pB0, $lossB, '0.1', '0')['s'] === 422);
// double tap / same key other content / simultaneous different keys on oB2's 2 KG loss
$lossB2 = lossOf($oB2);
$s0 = stock('RICE'); $key = Uuid::v4();
$res = together([recoverReq($pB, $lossB2, '1', '0', $key), recoverReq($pB, $lossB2, '1', '0', $key)]);
check('D4 double tap (same key): both 200, one recovery, stock +1 once', $res[0]['s'] === 200 && $res[1]['s'] === 200 && (int) DB::scalar('SELECT COUNT(*) FROM trip_loss_recoveries WHERE loss_fact_id = :l', ['l' => $lossB2]) === 1 && near(stock('RICE'), $s0 + 1),
    json_encode([$res[0]['s'], $res[1]['s']]));
check('D4 same key, other content -> 409', recover($pB, $lossB2, '0.5', '0', $key)['s'] === 409);
$s0 = stock('RICE');
$res = together([recoverReq($pB, $lossB2, '0.5', '0'), recoverReq($pB, $lossB2, '0.5', '0'), recoverReq($pB, $lossB2, '1', '0')]);
$sum = (float) DB::scalar('SELECT SUM(saleable_qty + damaged_qty) FROM trip_loss_recoveries WHERE loss_fact_id = :l AND reversed_at IS NULL', ['l' => $lossB2]);
check('D4 three simultaneous recoveries (0.5, 0.5, 1) of the remaining 1: Σ never above the 2 KG loss; stock credited exactly by what was accepted',
    near($sum, 2.0) && near(stock('RICE') - $s0, $sum - 1.0), json_encode(array_map(static fn ($x) => $x['s'], $res)) . " sum=$sum");
// Q1: recovery before and after replacement dispatch (design §14.3)
$oZ = order('R3', ['ATTA' => 5]);
$a0 = stock('ATTA');
[$pZ, $eiZ] = tripWith(['z' => $oZ], ['z' => []]);
must(tripReceipt($pZ, [$line($eiZ['z'], '2')]), 'receipt 2');
must(declareShortage($pZ, $eiZ['z'], '3'), 'declare 3'); must(approve($pZ, shortageIdOf($oZ), '3'), 'approve 3');
$lossZ = lossOf($oZ);
must(recover($pZ, $lossZ, '1', '0'), 'recover 1 before re-plan');
check('D3 partial recovery before re-plan: stock 100 - 5 + 2 + 1 = 98', near(stock('ATTA'), $a0 - 5 + 2 + 1), (string) stock('ATTA'));
must(http('POST', "/vehicle-plans/$pZ/orders/$oZ/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]), 'release');
$p2 = data(must(planCreateReq([$oZ]), 're-plan'))['id'];
must(http('POST', "/vehicle-plans/$p2/plan", $tok['admin'], []), 'plan2'); must(http('POST', "/vehicle-plans/$p2/dispatch", $tok['admin'], []), 'dispatch2');
$allocBefore = DB::select('SELECT * FROM delivery_return_reconsumptions WHERE order_id = :o ORDER BY id', ['o' => $oZ]);
$redisBefore = DB::select("SELECT id, quantity FROM stock_movements WHERE type = 'RETURN_REDISPATCH' AND product_id = :p ORDER BY id", ['p' => $ids['ATTA']]);
$oiBefore = DB::select('SELECT id, quantity FROM order_items WHERE order_id = :o', ['o' => $oZ]);
$vpoiBefore = DB::select('SELECT * FROM vehicle_plan_order_items WHERE order_id = :o ORDER BY id', ['o' => $oZ]);
$entitle = static fn (string $o): string => json_encode(array_map(static fn ($i) => [$i['orderItemId'] ?? null, $i['remainingQty'] ?? null, $i['deliveredQty'] ?? null],
    data(http('GET', "/orders/$o/delivery-reconciliation", $GLOBALS['tok']['admin']))['items'] ?? []));
$entBefore = $entitle($oZ);
check('D5 replacement trip deducted 5 BAG once (one RETURN_REDISPATCH movement, per product)', near(stock('ATTA'), $a0 - 5 + 2 + 1 - 5) && count($redisBefore) === 1 && near((float) $redisBefore[0]['quantity'], -5.0), (string) stock('ATTA'));
$r = recover($pZ, $lossZ, '1', '1');
$rec = DB::selectOne('SELECT * FROM trip_loss_recoveries WHERE loss_fact_id = :l ORDER BY created_at DESC LIMIT 1', ['l' => $lossZ]);
check('D5 recovery 1 + 1 after replacement dispatch: after_redispatch recorded; allocations, replacement movements, order and plan quantities unchanged; stock +1',
    $r['s'] === 200 && (int) $rec['after_redispatch'] === 1 && DB::select('SELECT * FROM delivery_return_reconsumptions WHERE order_id = :o ORDER BY id', ['o' => $oZ]) == $allocBefore
    && DB::select("SELECT id, quantity FROM stock_movements WHERE type = 'RETURN_REDISPATCH' AND product_id = :p ORDER BY id", ['p' => $ids['ATTA']]) == $redisBefore
    && DB::select('SELECT id, quantity FROM order_items WHERE order_id = :o', ['o' => $oZ]) == $oiBefore
    && DB::select('SELECT * FROM vehicle_plan_order_items WHERE order_id = :o ORDER BY id', ['o' => $oZ]) == $vpoiBefore && near(stock('ATTA'), $a0 - 6), msg($r));
check('D5 no extra delivery entitlement: the order\'s remaining / delivered quantities per line are identical before and after the recovery', $entitle($oZ) === $entBefore, $entBefore . ' vs ' . $entitle($oZ));
check('D3 cumulative recoveries reached the 3 BAG loss: a further 1 refused', recover($pZ, $lossZ, '1', '0')['s'] === 422);
check('D5 recovered damaged 1 BAG: inspection back to stock +1 (final stock = 100 - 5 replacement)', decide($pZ, 'RECOVERY', $rec['id'], '0', '1')['s'] === 200 && near(stock('ATTA'), $a0 - 5), (string) stock('ATTA'));
// Q2: historical write-off — linked recovery yes, correction no
$oH = order('R1', ['ATTA' => 4]);
[$pH, $eiH] = tripWith(['h' => $oH], ['h' => ['ATTA' => 1]]);
$hist = historicalWriteOff($oH, $eiH['h'], '3');
$a1 = stock('ATTA');
check('D6 historical write-off: linked recovery of 2 BAG accepted, stock +2', recover($pH, $hist, '2', '0')['s'] === 200 && near(stock('ATTA'), $a1 + 2));
check('D6 historical write-off: further recovery limited to the 1 BAG left', recover($pH, $hist, '2', '0')['s'] === 422 && recover($pH, $hist, '1', '0')['s'] === 200);
$r = correct($pH, 'RETURN_FACT', $hist);
check('D6 historical write-off cannot be corrected (kept as recorded)', $r['s'] === 409 && str_contains(msg($r), 'kept as recorded'), msg($r));
check('D balance holds on every line', balanced(trip($pB0)) === [] && balanced(trip($pB)) === [] && balanced(trip($pZ)) === [] && balanced(trip($pH)) === [],
    json_encode([balanced(trip($pB0)), balanced(trip($pZ)), balanced(trip($pH))]));

// =====================================================================================================================
echo "-- E. Corrections (§7, D-1, D-2)\n";
$restB2 = factOf($oB2, 'RESTOCK');   // 2 KG saleable receipt of oB2
// E1b availability: an open order holds stock so that only 1 KG is free
$avail = static fn (): float => (float) \App\Domain\Stock::availableFor($ids['RICE'], $ids['T']);
$oHold = order('R3', ['RICE' => (string) ($avail() - 1)]);
$before = fp();
$r = correct($pB, 'RETURN_FACT', $restB2);
check('E1/E6 correcting a 2 KG receipt when only 1 KG is free (open orders hold the rest): refused, explains why, nothing changed, no stock-adjustment advice',
    $r['s'] === 409 && str_contains(msg($r), 'promised to open orders') && !str_contains(strtolower(msg($r)), 'stock adjustment') && fp() === $before, msg($r));
must(move($oHold, 'CANCELLED'), 'release the hold');
$s0 = stock('RICE'); $mv0 = movements('RETURN_CORRECTION'); $key = Uuid::v4();
$r = correct($pB, 'RETURN_FACT', $restB2, 'counted 2, it was 0 — wrong line', $key);
$l = lineOf(trip($pB), $oB2);
check('E1 correction: RETURN_CORRECTION -2 once; fact reversed (kept); its quantity is not back again', $r['s'] === 200 && near(stock('RICE'), $s0 - 2) && movements('RETURN_CORRECTION') === $mv0 + 1
    && DB::scalar('SELECT reversed_at FROM delivery_rejection_returns WHERE id = :i', ['i' => $restB2]) !== null && near($l['pendingReturnQty'], 2), json_encode($l));
check('E1 replay 200 without a second movement; the same entry again (new key) -> 409', correct($pB, 'RETURN_FACT', $restB2, 'counted 2, it was 0 — wrong line', $key)['s'] === 200
    && movements('RETURN_CORRECTION') === $mv0 + 1 && correct($pB, 'RETURN_FACT', $restB2)['s'] === 409);
// E1 simultaneous corrections: two 1 KG receipts, only 1 KG free
$oE1 = order('R1', ['RICE' => 4]); $oE2 = order('R2', ['RICE' => 4]);
[$pE, $eiE] = tripWith(['a' => $oE1, 'b' => $oE2], ['a' => ['RICE' => 3], 'b' => ['RICE' => 3]]);
must(tripReceipt($pE, [$line($eiE['a'], '1'), $line($eiE['b'], '1')]), 'two receipts');
$oHold2 = order('R3', ['RICE' => (string) ($avail() - 1)]);
$res = together([correctReq($pE, 'RETURN_FACT', factOf($oE1, 'RESTOCK')), correctReq($pE, 'RETURN_FACT', factOf($oE2, 'RESTOCK'))]);
check('E1 two simultaneous 1 KG corrections with 1 KG free: exactly one; availability never negative', count(array_filter($res, static fn ($x) => $x['s'] === 200)) === 1 && $avail() >= -0.0000001,
    json_encode(array_map(static fn ($x) => $x['s'], $res)) . ' avail=' . $avail());
must(move($oHold2, 'CANCELLED'), 'release hold 2');
// E2 redispatch guard
$restZ = factOf($oZ, 'RESTOCK');
$r = correct($pZ, 'RETURN_FACT', $restZ);
check('E2 receipt whose goods went out on the replacement trip: refused (allocated), nothing changed', $r['s'] === 409 && str_contains(msg($r), 'allocated'), msg($r));
$oP = order('R1', ['RICE' => 3]);
[$pP, $eiP] = tripWith(['p' => $oP], ['p' => ['RICE' => 1]]);
must(tripReceipt($pP, [$line($eiP['p'], '2')]), 'receipt all');
must(http('POST', "/vehicle-plans/$pP/orders/$oP/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]), 'release P');
data(must(planCreateReq([$oP]), 'draft plan'));
check('E2 order on a later (draft) trip: correction refused', correct($pP, 'RETURN_FACT', factOf($oP, 'RESTOCK'))['s'] === 409);
// E3 damaged receipt with decisions; decision corrections
$r = correct($pB0, 'RETURN_FACT', $dmg);
check('E3 damaged receipt with an active decision: refused ("correct the decision first")', $r['s'] === 409 && str_contains(msg($r), 'decision first'), msg($r));
$dDisp = (string) DB::scalar("SELECT id FROM damaged_goods_decisions WHERE damaged_ref = :r AND decision = 'DISPOSED' AND reversed_at IS NULL", ['r' => $dmg]);
$dRest = (string) DB::scalar("SELECT id FROM damaged_goods_decisions WHERE damaged_ref = :r AND decision = 'RESTOCKED_AFTER_INSPECTION' AND reversed_at IS NULL", ['r' => $dmg]);
$s0 = stock('RICE'); $mv0 = movements('RETURN_CORRECTION');
check('E3 dispose decision corrected: no movement; back to awaiting decision', correct($pB0, 'DECISION', $dDisp)['s'] === 200 && near(stock('RICE'), $s0) && movements('RETURN_CORRECTION') === $mv0);
check('E3 return-to-stock decision corrected: -0.6 once', correct($pB0, 'DECISION', $dRest)['s'] === 200 && near(stock('RICE'), $s0 - 0.6) && movements('RETURN_CORRECTION') === $mv0 + 1);
check('E3 damaged receipt now correctable (no movement)', correct($pB0, 'RETURN_FACT', $dmg)['s'] === 200 && near(stock('RICE'), $s0 - 0.6));
// E4/E5 loss and recovery corrections
$r = correct($pB0, 'RETURN_FACT', $lossB);
check('E4 loss with a linked recovery: refused ("correct the recovery first")', $r['s'] === 409 && str_contains(msg($r), 'recovery first'), msg($r));
$recB = (string) DB::scalar('SELECT id FROM trip_loss_recoveries WHERE loss_fact_id = :l AND reversed_at IS NULL', ['l' => $lossB]);
$s0 = stock('RICE');
check('E5 recovery corrected: -0.7 (its saleable part) once', correct($pB0, 'RECOVERY', $recB)['s'] === 200 && near(stock('RICE'), $s0 - 0.7));
$r = correct($pB0, 'RETURN_FACT', $lossB);
$l = lineOf(trip($pB0), $oB);
check('E4 loss corrected: its 1 KG is Missing again (shortage reopened)', $r['s'] === 200 && near($l['missingQty'], 1) && near($l['lostQty'], 0), json_encode($l));
$recZ = (string) DB::scalar('SELECT id FROM trip_loss_recoveries WHERE loss_fact_id = :l AND damaged_qty > 0 AND reversed_at IS NULL', ['l' => $lossZ]);
$r = correct($pZ, 'RECOVERY', $recZ);
check('E5 recovery whose damaged part has a decision: refused', $r['s'] === 409 && str_contains(msg($r), 'decision'), msg($r));
check('E7 a correction needs a reason of 10+ characters', correct($pB0, 'DECISION', $dDisp, 'short')['s'] === 422);
check('E balance holds on every line', balanced(trip($pB0)) === [] && balanced(trip($pB)) === [] && balanced(trip($pZ)) === [] && balanced(trip($pE)) === [],
    json_encode([balanced(trip($pB0)), balanced(trip($pB)), balanced(trip($pZ)), balanced(trip($pE))]));

// =====================================================================================================================
echo "-- F. Sign-off and Reopen (O4)\n";
seed();
$oF = order('R1', ['RICE' => 10]);
[$pF, $eiF] = tripWith(['f' => $oF], ['f' => ['RICE' => 6]]);
must(tripReceipt($pF, [$line($eiF['f'], '2', '1')]), 'receipt');
must(declareShortage($pF, $eiF['f'], '1'), 'declare');
$r = signOff($pF);
check('F1 sign-off refused while 1 KG missing and 1 KG damaged await; blockers named', $r['s'] === 409 && str_contains(msg($r), 'missing') && str_contains(msg($r), 'damaged awaiting a decision'), msg($r));
must(approve($pF, shortageIdOf($oF), '1'), 'approve'); must(decide($pF, 'RECEIPT', factOf($oF, 'DAMAGED_RECEIVED'), '1', '0'), 'dispose');
check('F2 sign-off needs the confirmation', signOff($pF, false)['s'] === 422);
$r = signOff($pF);
$t = trip($pF);
check('F2 signed off: recorded with fingerprint; screen data: SIGNED_OFF, signedOff true, by the admin', $r['s'] === 200 && $t['tripState'] === 'SIGNED_OFF' && $t['reconciliation']['signedOff'] === true
    && strlen((string) DB::scalar("SELECT facts_fingerprint FROM trip_reconciliation_signoffs WHERE vehicle_plan_id = :p AND action = 'SIGN_OFF'", ['p' => $pF])) === 64, msg($r));
$before = fp();
$r1 = declareShortage($pF, $eiF['f'], '1'); $r2 = correct($pF, 'RETURN_FACT', factOf($oF, 'RESTOCK')); $r3 = recover($pF, lossOf($oF), '1', '0');
$r4 = decide($pF, 'RECEIPT', factOf($oF, 'DAMAGED_RECEIVED'), '0', '0.5');
check('F3 while signed off: declare, correct, recover, decide all refused ("Reopen first"), nothing changed', $r1['s'] === 409 && $r2['s'] === 409 && $r3['s'] === 409 && $r4['s'] === 409
    && str_contains(msg($r3), 'Reopen') && fp() === $before, json_encode([$r1['s'], $r2['s'], $r3['s'], $r4['s']]));
check('F3 reopen needs a reason of 10+ characters', reopen($pF, 'short')['s'] === 422);
check('F3 reopen; recovery then allowed; history keeps sign-off and reopen', reopen($pF)['s'] === 200 && recover($pF, lossOf($oF), '1', '0')['s'] === 200
    && count(trip($pF)['reconciliation']['history']) === 2);
check('F2 sign-off again after the recovery', signOff($pF)['s'] === 200 && count(trip($pF)['reconciliation']['history']) === 3);
// F4: sign-off racing a correction
must(reopen($pF), 'reopen 2');
$res = together([signOffReq($pF), correctReq($pF, 'RETURN_FACT', factOf($oF, 'RESTOCK'))]);
$signed = DB::scalar('SELECT stock_reconciled_at FROM vehicle_plans WHERE id = :p', ['p' => $pF]) !== null;
$corrected = DB::scalar("SELECT COUNT(*) FROM delivery_rejection_returns WHERE order_id = :o AND disposition = 'RESTOCK' AND reversed_at IS NOT NULL", ['o' => $oF]) > 0;
check('F4 sign-off and a correction at the same moment: exactly one wins; never signed off with goods awaiting', count(array_filter($res, static fn ($x) => $x['s'] === 200)) === 1 && ($signed xor $corrected),
    json_encode(array_map(static fn ($x) => $x['s'], $res)));
$t = trip($pF);
check('F5 commercial panel shown separately (ordered, delivered, closed, credited, payment status)', isset($t['commercial'][0]['lines'][0]['creditedQty'], $t['commercial'][0]['paymentStatus'])
    && near($t['commercial'][0]['lines'][0]['deliveredQty'], 6));

// =====================================================================================================================
echo "-- G. Commercial versus physical (§9)\n";
seed();
$oG = order('R1', ['RICE' => 10]); $oG2 = order('R2', ['RICE' => 3]);
[$pG, $eiG] = tripWith(['g' => $oG, 'g2' => $oG2], ['g' => ['RICE' => 6], 'g2' => ['RICE' => 1]]);
must(tripReceipt($pG, [$line($eiG['g'], '2')]), 'receipt 2');
$r = http('POST', "/orders/$oG/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => DB::scalar('SELECT id FROM order_items WHERE order_id = :o', ['o' => $oG]), 'closeQty' => '4']]]);
$l = lineOf(trip($pG), $oG);
$so = signOff($pG);
check('G1 Close Remaining 4 KG with 2 KG still not back: closure recorded, the 2 KG stay "Awaiting return", sign-off still refused',
    $r['s'] === 200 && near($l['awaitingReturnQty'], 2) && $l['state'] === 'AWAITING_RETURN' && $so['s'] === 409 && str_contains(msg($so), 'awaiting return'), msg($r) . ' ' . msg($so));
$cm = trip($pG)['commercial'];
check('G1 commercial panel shows the closure separately (closed 4)', near($cm[0]['lines'][0]['closedQty'], 4) || near($cm[1]['lines'][0]['closedQty'], 4));
$elig0 = data(http('GET', "/orders/$oG/credit-notes", $tok['admin']));
must(declareShortage($pG, $eiG['g'], '2'), 'declare');
$money = static fn (): string => md5((string) json_encode([DB::select('SELECT id, status, payment_status FROM orders ORDER BY id'), DB::select('SELECT * FROM payments ORDER BY id'),
    DB::select('SELECT * FROM credit_notes ORDER BY id'), DB::select('SELECT id, total_amount FROM invoices ORDER BY id'), DB::select('SELECT id, outstanding_amount FROM retailers ORDER BY id'),
    DB::select('SELECT * FROM partial_delivery_closures ORDER BY id')]));
$m0 = $money();
must(approve($pG, shortageIdOf($oG), '2'), 'approve');
check('G3 Approve Loss changes no order status, payment, credit note, invoice, outstanding or closure', $money() === $m0);
check('G2 credit-note eligibility identical before and after shortage + loss', data(http('GET', "/orders/$oG/credit-notes", $tok['admin'])) == $elig0);
must(declareShortage($pG, $eiG['g2'], '2'), 'declare g2');
$rel = http('POST', "/vehicle-plans/$pG/orders/$oG2/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]);
$r1 = planCreateReq([$oG2]);
must(approve($pG, shortageIdOf($oG2), '2'), 'approve g2');
$r2 = planCreateReq([$oG2]);
check('G4 re-planning (adding the order to a new trip) refused while goods are Missing; allowed once the loss is approved (Release itself unchanged from P28b)',
    $rel['s'] === 200 && $r1['s'] >= 400 && $r2['s'] === 201 || ($rel['s'] === 200 && $r1['s'] >= 400 && $r2['s'] === 200), $rel['s'] . ' ' . $r1['s'] . ' ' . $r2['s'] . ' ' . msg($r1));

// =====================================================================================================================
echo "-- H. Worked example §14.1 / §14.2 (KG = 2 decimals): stock and balance\n";
seed();
DB::run("UPDATE units SET decimal_places = 2 WHERE code = 'KG' AND tenant_id = :t", ['t' => $ids['T']]);
$s100 = stock('RICE');
$oX = order('R1', ['RICE' => 10]);
[$pX, $eiX] = tripWith(['x' => $oX], ['x' => ['RICE' => 6]]);
$st = static fn (): float => round(stock('RICE') - $s100, 6);
$steps = [];
$steps['0 dispatch'] = $st();
must(tripReceipt($pX, [$line($eiX['x'], '2', '1')]), 'receipt'); $steps['1 receipt 2+1'] = $st();
must(declareShortage($pX, $eiX['x'], '1'), 'declare'); $steps['2 declare'] = $st();
must(approve($pX, shortageIdOf($oX), '1'), 'approve'); $steps['3 approve'] = $st();
must(decide($pX, 'RECEIPT', factOf($oX, 'DAMAGED_RECEIVED'), '0.40', '0.60'), 'split'); $steps['4 split'] = $st();
must(signOff($pX), 'sign off'); $steps['5 sign off'] = $st();
$r6 = recover($pX, lossOf($oX), '0.70', '0.30');
must(reopen($pX), 'reopen');
must(recover($pX, lossOf($oX), '0.70', '0.30'), 'recover'); $steps['8 recovery'] = $st();
$recX = (string) DB::scalar('SELECT id FROM trip_loss_recoveries WHERE loss_fact_id = :l', ['l' => lossOf($oX)]);
must(decide($pX, 'RECOVERY', $recX, '0.30', '0'), 'dispose recovered'); $steps['9 dispose'] = $st();
must(signOff($pX), 'sign off again');
check('H3 §14.1/14.2 stock path: -10, -8, -8, -8, -7.40, -7.40, then (recovery refused until Reopen) -6.70, -6.70',
    $steps === ['0 dispatch' => -10.0, '1 receipt 2+1' => -8.0, '2 declare' => -8.0, '3 approve' => -8.0, '4 split' => -7.4, '5 sign off' => -7.4, '8 recovery' => -6.7, '9 dispose' => -6.7]
    && $r6['s'] === 409, json_encode($steps) . ' r6=' . $r6['s']);
$l = lineOf(trip($pX), $oX);
check('H4 loss ledger: lost 1 = recovered 0.70 + 0.30 + net lost 0; disposed 0.40 + 0.30; back to stock 0.60', near($l['lostQty'], 1) && near($l['recoveredSaleableQty'], 0.7)
    && near($l['recoveredDamagedQty'], 0.3) && near($l['netLostQty'], 0) && near($l['damagedDisposedQty'], 0.7) && near($l['damagedRestockedQty'], 0.6), json_encode($l));
check('H1 balance after every step (final)', balanced(trip($pX)) === [], json_encode(balanced(trip($pX))));
must(reopen($pX), 'reopen for the other branch');
must(correct($pX, 'DECISION', (string) DB::scalar("SELECT id FROM damaged_goods_decisions WHERE damaged_ref = :r AND reversed_at IS NULL", ['r' => $recX])), 'undo dispose');
must(decide($pX, 'RECOVERY', $recX, '0', '0.30'), 'back to stock instead');
check('H3 other branch (recovered damaged returned to stock after inspection): -6.40', near($st(), -6.4), (string) $st());
check('H2 KG 2-decimal rule: 0.125 KG decision refused', decide($pX, 'RECEIPT', factOf($oX, 'DAMAGED_RECEIVED'), '0.125', '0')['s'] === 422);

// =====================================================================================================================
echo "-- I. Recovery-mode matrix (design §12)\n";
seed();
$oI = order('R1', ['RICE' => 10]); $oI2 = order('R2', ['RICE' => 2]);
[$pI, $eiI] = tripWith(['i' => $oI], ['i' => ['RICE' => 4]]);
$pI2 = plan([$oI2]); deliver($pI2, $oI2, 'FULL'); must(complete($pI2), 'complete I2');
must(tripReceipt($pI, [$line($eiI['i'], '2', '1')]), 'receipt');
must(declareShortage($pI, $eiI['i'], '1'), 'declare'); must(approve($pI, shortageIdOf($oI), '1'), 'approve');
must(signOff($pI2), 'sign off I2');
$dmgI = factOf($oI, 'DAMAGED_RECEIVED'); $restI = factOf($oI, 'RESTOCK'); $lossI = lossOf($oI);
must(decide($pI, 'RECEIPT', $dmgI, '0.5', '0'), 'dispose 0.5 (ACTIVE)');
$dispI = (string) DB::scalar("SELECT id FROM damaged_goods_decisions WHERE damaged_ref = :r AND decision = 'DISPOSED'", ['r' => $dmgI]);
control(['writes_mode' => 'RECEIPTS_PAUSED']);
$b = fp();
$m = ['receipt' => tripReceipt($pI, [$line($eiI['i'], '1')])['s'], 'recovery' => recover($pI, $lossI, '0.5', '0')['s'], 'decision restock' => decide($pI, 'RECEIPT', $dmgI, '0', '0.5')['s'],
      'stock-reducing correction' => correct($pI, 'RETURN_FACT', $restI)['s'], 'sign-off' => signOff($pI)['s']];
$blockedOk = $m === ['receipt' => 409, 'recovery' => 409, 'decision restock' => 409, 'stock-reducing correction' => 409, 'sign-off' => 409] && fp() === $b;
$a = ['declare' => declareShortage($pI, $eiI['i'], '1')['s'], 'dispose-only' => decide($pI, 'RECEIPT', $dmgI, '0.5', '0')['s'], 'non-stock correction' => correct($pI, 'DECISION', $dispI)['s'],
      'approve' => approve($pI, shortageIdOf($oI), '1')['s'], 'reopen' => reopen($pI2)['s']];
check('I1 RECEIPTS_PAUSED: stock-moving writes and sign-off refused with nothing written', $blockedOk, json_encode($m));
check('I1 RECEIPTS_PAUSED: declare, dispose-only, non-stock correction, approve, reopen allowed', $a === ['declare' => 200, 'dispose-only' => 200, 'non-stock correction' => 200, 'approve' => 200, 'reopen' => 200], json_encode($a));
control(['writes_mode' => 'ACTIVE']); must(signOff($pI2), 'sign off I2 again');
must(declareShortage($pI, $eiI['i'], '1'), 'declare last');
control(['writes_mode' => 'ALL_PAUSED']);
$b = fp();
$z = [declareShortage($pI, $eiI['i'], '1')['s'], approve($pI, shortageIdOf($oI), '1')['s'], decide($pI, 'RECEIPT', $dmgI, '0.5', '0')['s'],
      act($pI, 'shortages/' . shortageIdOf($oI) . '/withdraw', ['qty' => '1', 'reason' => 'driver found it in the cabin'])['s'], reopen($pI2)['s'], recover($pI, $lossI, '0.5', '0')['s']];
$xl = http('GET', "/vehicle-plans/$pI/stock-reconciliation/report.xlsx", $tok['admin']);
check('I1 ALL_PAUSED: every write refused, nothing written; reads and Excel still work', $z === [409, 409, 409, 409, 409, 409] && fp() === $b
    && http('GET', "/vehicle-plans/$pI/stock-reconciliation", $tok['admin'])['s'] === 200 && $xl['s'] === 200, json_encode($z));
control(['writes_mode' => 'ACTIVE']);

// =====================================================================================================================
echo "-- J. Legacy trips (O7, Q3)\n";
seed();
$oJ = order('R1', ['RICE' => 5]); $oJ2 = order('R2', ['RICE' => 4]);
$pJ = plan([$oJ, $oJ2]); deliver($pJ, $oJ, 'PARTIAL', ['RICE' => 2]); must(complete($pJ), 'complete');
legacyTrip($pJ);
$eiJ = attemptLines($oJ)[0]['id'];
$t = trip($pJ);
check('J1 legacy trip: labelled legacy, no expected-back rows, never-attempted 4 KG a calculation', $t['reconciliation']['legacy'] === true
    && (int) DB::scalar('SELECT COUNT(*) FROM trip_return_expectations WHERE vehicle_plan_id = :p', ['p' => $pJ]) === 0 && near(lineOf($t, $oJ2)['notAttemptedQty'], 4));
$rFake1 = declareShortage($pJ, Uuid::v4(), '1', 'EXPECTATION'); $rFake2 = declareShortage($pJ, Uuid::v4(), '1');
check('J3 a shortage on never-attempted legacy quantity (no recorded pending-return line) is refused; nothing created', $rFake1['s'] === 422 && $rFake2['s'] === 422
    && (int) DB::scalar('SELECT COUNT(*) FROM trip_return_shortages') === 0);
$s0 = stock('RICE');
check('J2 existing pending-return line on a legacy trip: declare 2 -> approve 2 -> recover 1 (stock +1)', declareShortage($pJ, $eiJ, '2')['s'] === 200 && approve($pJ, shortageIdOf($oJ), '2')['s'] === 200
    && recover($pJ, lossOf($oJ), '1', '0')['s'] === 200 && near(stock('RICE'), $s0 + 1));
check('J2 its remaining 1 KG still receivable as before (order-level Receive Rejected Return)', orderReceipt($oJ, [['deliveryEventItemId' => $eiJ, 'returnQty' => '1', 'disposition' => 'RESTOCK']])['s'] === 200);
$r = signOff($pJ);
check('J1 legacy trip cannot be signed off; still no expected-back rows', $r['s'] === 409 && str_contains(msg($r), 'legacy') && (int) DB::scalar('SELECT COUNT(*) FROM trip_return_expectations') === 0, msg($r));

// =====================================================================================================================
echo "-- K. Reports: Excel wording = screen and print (O8)\n";
$xlsx = http('GET', "/vehicle-plans/$pJ/stock-reconciliation/report.xlsx", $tok['admin']);
$file = tempnam(sys_get_temp_dir(), 'p28c') . '.xlsx'; file_put_contents($file, $xlsx['raw']);
$book = \PhpOffice\PhpSpreadsheet\IOFactory::load($file); @unlink($file);
$names = $book->getSheetNames();
$allText = '';
foreach ($book->getAllSheets() as $sh) { foreach ($sh->toArray(null, false, false, false) as $row) { $allText .= ' ' . implode(' ', array_map('strval', $row)); } }
$states = [];
$ol = $book->getSheetByName('Order Lines');
for ($r = 7; $r <= $ol->getHighestRow(); $r++) { $v = (string) $ol->getCell('W' . $r)->getValue(); if ($v !== '') { $states[] = $v; } }
$screenWords = ['Delivered', 'Resolved', 'Awaiting return', 'Missing — under investigation', 'Damaged — awaiting decision', 'Not attempted', 'Trip in progress', 'Order cancelled', 'Inconsistent'];
check('K1 Excel: History sheet; state words = screen words; new columns; legacy label; no "Accounted"', in_array('History', $names, true) && $states !== []
    && array_diff($states, $screenWords) === [] && str_contains($allText, 'Lost (approved)') && str_contains($allText, 'Net lost') && str_contains($allText, 'Legacy trip')
    && !str_contains($allText, 'Accounted'), json_encode([$names, $states]));
check('K2 "return quantities resolved" never presented as a sign-off; sign-off says "not a financial settlement"',
    str_contains(\App\Http\Controllers\TripStockReconciliationController::tripStateLabel(['tripState' => 'ALL_ACCOUNTED', 'reconciliation' => ['signedOff' => false]]), 'not signed off')
    && str_contains(\App\Http\Controllers\TripStockReconciliationController::tripStateLabel(['tripState' => 'SIGNED_OFF', 'reconciliation' => ['signedOff' => true, 'signedOffAt' => '2026-10-19 10:00:00', 'signedOffByName' => 'A']]), 'not a financial settlement'));

// =====================================================================================================================
echo "-- L. Correction vs order creation (D-2: reversing a receipt must preserve stock committed to open orders)\n";
// Controlled interleavings with separate DB connections. "reserved" = PENDING/APPROVED/PACKED order quantity
// (Stock::committedSql), "available" = stock − reserved. Requirement: after both requests, reserved <= stock.
$pdoT = static fn (): PDO => new PDO('mysql:host=127.0.0.1;port=' . getenv('DB_PORT') . ';dbname=sadms_p28c_trip_test;charset=utf8mb4', 'root', '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$snap = static function () use (&$ids): array {
    $stock = (float) DB::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => $ids['RICE']]);
    $res = (float) DB::scalar("SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
        WHERE oi.product_id = :p AND o.status IN ('PENDING','APPROVED','PACKED')", ['p' => $ids['RICE']]);
    return ['stock' => $stock, 'reserved' => $res, 'available' => round($stock - $res, 3)];
};
$async = static function (array $req) {
    [$m, $path, $tok, $body] = $req;
    $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok], CURLOPT_TIMEOUT => 60]);
    $mh = curl_multi_init(); curl_multi_add_handle($mh, $ch); curl_multi_exec($mh, $run);
    return [$mh, $ch];
};
$pump = static function (array $h, float $secs): void { $end = microtime(true) + $secs; do { curl_multi_exec($h[0], $run); usleep(20000); } while ($run > 0 && microtime(true) < $end); };
$finish = static function (array $h): array { do { curl_multi_exec($h[0], $run); curl_multi_select($h[0], 0.1); } while ($run > 0);
    $raw = (string) curl_multi_getcontent($h[1]); return ['s' => (int) curl_getinfo($h[1], CURLINFO_HTTP_CODE), 'b' => json_decode($raw, true), 'raw' => $raw]; };
$stockSeenUncommitted = static function () use ($pdoT, &$ids): float { $u = $pdoT(); $u->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
    return (float) $u->query("SELECT stock_qty FROM products WHERE id = " . $u->quote($ids['RICE']))->fetchColumn(); };
$orderReq = static function (string $qty) use (&$tok, &$ids): array { return ['POST', '/orders', $tok['se1'], ['retailerId' => $ids['R2'], 'items' => [['productId' => $ids['RICE'], 'quantity' => $qty]]]]; };

// L1 — correction first: it passes its check and reduces stock, then (held) has not committed when the order is placed.
seed();
$oL = order('R1', ['RICE' => 10]);
[$pL, $eiL] = tripWith(['l' => $oL], ['l' => ['RICE' => 2]]);         // 8 not accepted
must(tripReceipt($pL, [$line($eiL['l'], '8')]), 'receipt 8');
DB::run('UPDATE products SET stock_qty = 10 WHERE id = :p', ['p' => $ids['RICE']]);   // known starting point: 10 in stock, nothing reserved
$factL = factOf($oL, 'RESTOCK');
// The holding row must not reference this trip: its foreign-key check would share-lock the trip row and stop the
// correction at its first step. An unrelated draft plan holds it; the clash is only on UNIQUE(entry_type, entry_id).
$pOther = data(must(planCreateReq([order('R3', ['ATTA' => 1])]), 'unrelated plan'))['id'];
$before1 = $snap();
$T = $pdoT(); $T->beginTransaction();
$T->prepare('INSERT INTO trip_reconciliation_corrections (id, tenant_id, vehicle_plan_id, entry_type, entry_id, order_id, reason, actor_user_id, idempotency_key, request_fingerprint)
    VALUES (:id, :t, :p, :ty, :e, :o, :r, :a, :k, :f)')->execute(['id' => Uuid::v4(), 't' => $ids['T'], 'p' => $pOther, 'ty' => 'RETURN_FACT', 'e' => $factL, 'o' => $oL,
    'r' => 'race fixture (rolled back)', 'a' => $ids['admin'], 'k' => Uuid::v4(), 'f' => str_repeat('0', 64)]);
$hc = $async(correctReq($pL, 'RETURN_FACT', $factL, 'counted wrong, reversing the 8 KG'));
$deadline = microtime(true) + 10; do { $pump($hc, 0.1); } while ($stockSeenUncommitted() > 2.0001 && microtime(true) < $deadline);
$midStock = $stockSeenUncommitted();
$ho = $async($orderReq('9'));
$pump($ho, 1.5);
$T->rollBack();                                                         // the correction now commits
$rc = $finish($hc); $ro = $finish($ho);
$after1 = $snap();
echo '  L1 before ' . json_encode($before1) . ' · correction held at stock ' . $midStock . ' (uncommitted) · correction ' . $rc['s'] . ' · order(9) ' . $ro['s'] . ' · after ' . json_encode($after1) . "\n";
check('L1 correction first, order placed while it is in flight: reserved stays within stock (available >= 0)', $after1['available'] >= -0.0000001,
    json_encode(['correction' => $rc['s'], 'order' => $ro['s'], 'order_msg' => msg($ro), 'after' => $after1]));

// L2 — order first: it has passed its availability check and (held at its number allocation) has not committed when the correction runs.
seed();
$oL = order('R1', ['RICE' => 10]);
[$pL, $eiL] = tripWith(['l' => $oL], ['l' => ['RICE' => 2]]);
must(tripReceipt($pL, [$line($eiL['l'], '8')]), 'receipt 8');
DB::run('UPDATE products SET stock_qty = 10 WHERE id = :p', ['p' => $ids['RICE']]);
$factL = factOf($oL, 'RESTOCK');
$before2 = $snap();
$T = $pdoT(); $T->beginTransaction();
$seqRows = $T->query("SELECT id FROM number_sequences WHERE document_type = 'PURCHASE_ORDER' FOR UPDATE")->fetchAll();
$ho = $async($orderReq('9'));
$deadline = microtime(true) + 10; $waiting = 0;
do { $pump($ho, 0.1); $waiting = (int) DB::scalar("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND INFO LIKE '%number_sequences%FOR UPDATE%' AND ID <> CONNECTION_ID()"); }
while ($waiting < 2 && microtime(true) < $deadline);                   // our own lock statement + the waiting order
$hc = $async(correctReq($pL, 'RETURN_FACT', $factL, 'counted wrong, reversing the 8 KG'));
$pump($hc, 1.5);
$T->rollBack();                                                         // the order now commits
$ro = $finish($ho); $rc = $finish($hc);
$after2 = $snap();
echo '  L2 before ' . json_encode($before2) . ' · order held at number allocation (sequence rows ' . count($seqRows) . ', waiting ' . $waiting . ') · order(9) ' . $ro['s'] . ' · correction ' . $rc['s'] . ' · after ' . json_encode($after2) . "\n";
check('L2 order first, correction while the order is in flight: reserved stays within stock (available >= 0)', $after2['available'] >= -0.0000001,
    json_encode(['order' => $ro['s'], 'correction' => $rc['s'], 'correction_msg' => msg($rc), 'after' => $after2]));

// L3 — what happens later to the order accepted in L2 (acceptance vs dispatch). Only when the race let it through.
if ($ro['s'] === 201 && $rc['s'] === 200) {
    $oRace = $ro['b']['data']['id'];
    $ap = move($oRace, 'APPROVED')['s']; $pk = move($oRace, 'PACKED')['s'];
    $pRace = data(must(planCreateReq([$oRace]), 'plan race order'))['id'];
    must(http('POST', "/vehicle-plans/$pRace/plan", $tok['admin'], []), 'plan');
    $d = http('POST', "/vehicle-plans/$pRace/dispatch", $tok['admin'], []);
    echo '  L3 the over-committed order: approve ' . $ap . ', pack ' . $pk . ', dispatch ' . $d['s'] . ' (' . substr(msg($d), 0, 120) . ') · stock ' . stock('RICE') . "\n";
    check('L3 later guard: dispatch refuses the over-committed order (no negative stock) — but only at dispatch, after acceptance, approval and packing',
        $d['s'] === 409 && stock('RICE') >= 0, msg($d));
} else {
    echo "  L3 not applicable: the race was prevented at acceptance (order {$ro['s']}, correction {$rc['s']})\n";
}

// L1/L2 with the fix: say which side won (the other must have been refused with its reason).
check('L1/L2 exactly one side wins; the other is refused at its own availability check',
    !($ro['s'] === 201 && $rc['s'] === 200), json_encode([$ro['s'], $rc['s']]));
// L4 — the same lock serialises two simultaneous orders for the last stock (the window existed before P28c too).
seed();
DB::run('UPDATE products SET stock_qty = 5 WHERE id = :p', ['p' => $ids['RICE']]);
$res = together([$orderReq('5'), $orderReq('5')]);
$s4 = $snap();
check('L4 two simultaneous orders for the last 5 KG: exactly one accepted, reserved never above stock', count(array_filter($res, static fn ($x) => $x['s'] === 201)) === 1 && $s4['available'] >= -0.0000001,
    json_encode([array_map(static fn ($x) => $x['s'], $res), $s4]));

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
