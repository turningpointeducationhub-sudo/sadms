<?php declare(strict_types=1);
/**
 * P28b — expected returns at Complete Plan, physical receipts (order level + trip level, one core), damaged goods
 * held, re-planning stock, and the dispatched-order cancellation guard. Real HTTP through
 * test_trip_returns_p28b_router.php with PHP_CLI_SERVER_WORKERS=4: the "concurrent" cases send requests at the same
 * moment to separate PHP workers, each with its own database connection. Synthetic data only.
 * Database (structure only + migration M12):
 *   CREATE DATABASE sadms_p28b_trip_test; mysqldump --no-data <SADMS db> | mysql sadms_p28b_trip_test;
 *   mysql sadms_p28b_trip_test < database/migrations/2026_10_13_trip_return_expectations.sql
 *   php test_trip_returns_p28b.php            (TEST_DB_PORT=3325 for another server)
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
if (getenv('TEST_DB_PORT')) { putenv('DB_PORT=' . getenv('TEST_DB_PORT')); }
putenv('DB_NAME=sadms_p28b_trip_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p28b-trip-returns-0000000000');
putenv('TEST_DB_PORT=' . getenv('DB_PORT'));
putenv('PHP_CLI_SERVER_WORKERS=4');
require __DIR__ . '/src/autoload.php';

use App\Core\Database as DB;
use App\Support\Uuid;

const PORT = 8982;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_trip_returns_p28b_router.php')),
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
    $pdo = new PDO('mysql:host=127.0.0.1;port=' . getenv('DB_PORT') . ';dbname=sadms_p28b_trip_test;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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
/**
 * P28c: deterministic boundary. completed_at is PHP time truncated to whole seconds (Clock::utc) while go_live_at is DB
 * time in milliseconds; a 5 ms gap flipped "completed before go-live" whenever the Docker VM clock lagged PHP by more
 * than a few ms at the start of a second. Waiting for the next whole second before and after recording go-live keeps
 * trips completed before it and after it in different seconds.
 */
function goLiveNow(): void
{
    $toNextSecond = static function (): void { usleep((int) ((1 - fmod(microtime(true), 1)) * 1_000_000) + 20_000); };
    $toNextSecond(); control(['go_live_at' => DB::scalar('SELECT UTC_TIMESTAMP(3)')]); $toNextSecond();
}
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
echo "-- A. Complete Plan records never-attempted goods once, without inventing an attempt\n";
seed();
$oA = order('R1', ['RICE' => 10, 'ATTA' => 2]);   // partial on RICE, ATTA fully refused at the same attempt
$oB = order('R2', ['RICE' => 6, 'ATTA' => 4]);    // never attempted
$oC = order('R3', ['RICE' => 3]);                 // fully delivered
$p = plan([$oA, $oB, $oC]);
deliver($p, $oA, 'PARTIAL', ['RICE' => 5, 'ATTA' => 0]);
deliver($p, $oC, 'FULL');
$eventsBefore = (int) DB::scalar('SELECT COUNT(*) FROM delivery_events');
check('A completion 200', complete($p)['s'] === 200);
$eB = expectations($oB);
check('A never-attempted order: one expectation per line, RICE 6 KG + ATTA 4 BAG, basis "planned"',
    count($eB) === 2 && array_sum(array_map(fn ($e) => (float) $e['expected_qty'], $eB)) == 10.0
    && $eB[0]['quantity_basis'] === 'PLANNED_LOADING_NOT_RECORDED', json_encode(array_column($eB, 'expected_qty')));
check('A attempted order: NO expectation (its 5 KG + 2 BAG not accepted stay on the attempt lines)', expectations($oA) === []);
check('A delivered order: no expectation', expectations($oC) === []);
check('A no delivery attempt invented (delivery_events unchanged)', (int) DB::scalar('SELECT COUNT(*) FROM delivery_events') === $eventsBefore);
check('A plan marked as completed under trip reconciliation', DB::scalar('SELECT trip_returns_recorded_at FROM vehicle_plans WHERE id = :p', ['p' => $p]) !== null);
check('A a repeated completion writes nothing new', complete($p)['s'] === 200 && (int) DB::scalar('SELECT COUNT(*) FROM trip_return_expectations') === 2);
$t = data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin']));
$bLine = null; foreach ($t['orders'] as $o) { if ($o['orderId'] === $oB) { $bLine = $o['lines'][0]; } }
check('A trip view: never-attempted line is recorded, pending, receivable as an EXPECTATION source',
    $bLine['notAttemptedRecorded'] === true && $bLine['pendingReturnQty'] > 0 && $bLine['notAttemptedQty'] == 0
    && ($bLine['receivableSources'][0]['sourceType'] ?? null) === 'EXPECTATION', json_encode($bLine));
$rc = data(http('GET', "/orders/$oB/delivery-reconciliation", $tok['admin']));
check('A order card: expectedReturns listed, pending counted per item', count($rc['expectedReturns']) === 2
    && array_sum(array_column($rc['items'], 'unresolvedPendingReturnQty')) == 10.0);

// Legacy Failed action (no product lines) + an order with a closure-free partial: U covers exactly the unactioned rest.
seed();
$o = order('R1', ['RICE' => 8]); $p = plan([$o]);
must(http('POST', "/driver/vehicle-plans/$p/orders/$o/failed", $tok['drv1'], ['idempotencyKey' => Uuid::v4(), 'reason' => 'SHOP_CLOSED']), 'failed');
complete($p);
check('A older Failed action (no product lines): the full 8 KG is expected back, no fake attempt line',
    count(expectations($o)) === 1 && (float) expectations($o)[0]['expected_qty'] === 8.0 && attemptLines($o) === []);

// =====================================================================================================================
echo "-- B. Trip receipt: saleable once, damaged held, limits, retry protection, godown, verifier\n";
seed();
$oB = order('R2', ['RICE' => 5, 'ATTA' => 3]); $p = plan([$oB]); complete($p);
$exp = []; foreach (expectations($oB) as $e) { $exp[$e['unit_code']] = $e['id']; }
$key = Uuid::v4();
$lines = [['sourceType' => 'EXPECTATION', 'sourceId' => $exp['KG'], 'saleableQty' => '3', 'damagedQty' => '1']];
$r = tripReceipt($p, $lines, $key);
check('B 3 KG saleable + 1 KG damaged -> 200; stock +3 only (100-5+3 = 98)', $r['s'] === 200 && stock('RICE') === 98.0, $r['raw']);
$rec = records($oB);
// both rows are written in one transaction, often in the same millisecond: order them by disposition, not by time
usort($rec, fn ($a, $b) => strcmp($a['disposition'], $b['disposition']));
check('B two records: RESTOCK 3 (one REJECTED_RETURN movement) and DAMAGED_RECEIVED 1 (no movement)',
    count($rec) === 2 && $rec[1]['disposition'] === 'RESTOCK' && $rec[1]['stock_movement_id'] !== null
    && $rec[0]['disposition'] === 'DAMAGED_RECEIVED' && $rec[0]['stock_movement_id'] === null, json_encode(array_column($rec, 'disposition')));
check('B records carry godown, batch, verifier and the expectation as their source',
    $rec[0]['receiving_godown_id'] === $ids['G'] && $rec[0]['receipt_batch_id'] !== null && $rec[0]['receipt_batch_id'] === $rec[1]['receipt_batch_id']
    && $rec[0]['actor_user_id'] === $ids['admin'] && $rec[0]['trip_return_expectation_id'] === $exp['KG'] && $rec[0]['delivery_event_item_id'] === null);
check('B replay of the same receipt: 200, nothing new, stock still 98', tripReceipt($p, $lines, $key)['s'] === 200 && count(records($oB)) === 2 && stock('RICE') === 98.0);
check('B same key, different content -> 409', tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $exp['KG'], 'saleableQty' => '1']], $key)['s'] === 409);
$r = tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $exp['KG'], 'saleableQty' => '2']]);
check('B 2 KG against 1 pending -> refused (exceeds pending), stock unchanged', $r['s'] === 422 && str_contains(msg($r), 'exceeds pending') && stock('RICE') === 98.0, msg($r));
$r = tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $exp['BAG'], 'saleableQty' => '0.5']]);
check('B 0.5 BAG refused ("whole numbers only")', $r['s'] === 422 && str_contains(msg($r), 'whole numbers only'), msg($r));
check('B the same expectation via the ORDER-level route shares the limit: 2 KG refused, 1 KG Damaged (held) accepted (P28c: no direct write-off)',
    orderReceipt($oB, [['tripReturnExpectationId' => $exp['KG'], 'returnQty' => '2', 'disposition' => 'RESTOCK']])['s'] === 422
    && orderReceipt($oB, [['tripReturnExpectationId' => $exp['KG'], 'returnQty' => '1', 'disposition' => 'DAMAGED_RECEIVED']])['s'] === 200 && stock('RICE') === 98.0);
$r = orderReceipt($oB, [['tripReturnExpectationId' => $exp['BAG'], 'returnQty' => '1', 'disposition' => 'DAMAGED_RECEIVED']]);
check('B order-level DAMAGED_RECEIVED: no stock; godown defaults to the trip godown', $r['s'] === 200 && stock('ATTA') === 97.0
    && DB::scalar("SELECT receiving_godown_id FROM delivery_rejection_returns WHERE trip_return_expectation_id = :e", ['e' => $exp['BAG']]) === $ids['G']);
$r = tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $exp['BAG'], 'saleableQty' => '2']], null, $ids['G_OTHER']);
check('B receipt into the second godown recorded with that godown', $r['s'] === 200 && stock('ATTA') === 99.0
    && (int) DB::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE receiving_godown_id = :g', ['g' => $ids['G_OTHER']]) === 1);
$t = data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin']));
$kg = null; foreach ($t['products'] as $pp) { if ($pp['unit'] === 'KG') { $kg = $pp; } }
check('B trip view RICE: expected 5, restocked 3, damaged 2, written off 0, pending 0', $kg['expectedNotAttemptedQty'] == 5 && $kg['restockedQty'] == 3
    && $kg['damagedQty'] == 2 && $kg['writtenOffQty'] == 0 && $kg['pendingReturnQty'] == 0, json_encode($kg));
check('B no record moves damaged goods into stock: RICE movements = SALE -5, REJECTED_RETURN +3',
    array_map(fn ($r) => $r['type'] . ' ' . (float) $r['quantity'], DB::select('SELECT type, quantity FROM stock_movements WHERE product_id = :p ORDER BY created_at', ['p' => $ids['RICE']])) === ['SALE -5', 'REJECTED_RETURN 3']);

// =====================================================================================================================
echo "-- C. Attempt-line goods through the trip route; old order-level requests still replay\n";
seed();
$o = order('R1', ['RICE' => 10]); $p = plan([$o]); deliver($p, $o, 'PARTIAL', ['RICE' => 6]); complete($p);
$ei = attemptLines($o)[0]['id'];
check('C partial attempt: no expectation (4 KG stays on the attempt line)', expectations($o) === []);
$oldKey = Uuid::v4();
$r1 = orderReceipt($o, [['deliveryEventItemId' => $ei, 'returnQty' => '1', 'disposition' => 'RESTOCK']], $oldKey);
check('C order-level 7F2 contract unchanged (1 KG RESTOCK 200, replay 200, stock once)', $r1['s'] === 200
    && orderReceipt($o, [['deliveryEventItemId' => $ei, 'returnQty' => '1', 'disposition' => 'RESTOCK']], $oldKey)['s'] === 200 && stock('RICE') === 91.0);
$r = tripReceipt($p, [['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $ei, 'saleableQty' => '2', 'damagedQty' => '1']]);
check('C trip receipt on the attempt line: +2 stock, 1 damaged, pending 0, return_status RETURN_CONFIRMED', $r['s'] === 200 && stock('RICE') === 93.0
    && DB::scalar('SELECT return_status FROM delivery_event_items WHERE id = :i', ['i' => $ei]) === 'RETURN_CONFIRMED', $r['raw']);

// =====================================================================================================================
echo "-- D. Re-planning: unresolved expected returns block; restocked goods are deducted again once\n";
seed();
$o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
$e = expectations($o)[0]['id'];
check('D unattempted order after a P28b completion can be released (DISPATCHED + expected return)',
    http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()])['s'] === 200
    && status($o) === 'OUT_FOR_DELIVERY');
$r = planCreateReq([$o]);
check('D re-plan refused while 10 KG are not back (message names the product)', $r['s'] === 409 && str_contains(msg($r), 'still not back'), msg($r));
tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $e, 'saleableQty' => '8', 'damagedQty' => '2']]);
check('D after receipt: stock 100-10+8 = 98', stock('RICE') === 98.0);
$p2 = plan([$o]);
check('D re-dispatch deducts the full 10 once (8 restocked + 2 replacing damaged): 98 -> 88, one RETURN_REDISPATCH -10',
    stock('RICE') === 88.0 && (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE type = 'RETURN_REDISPATCH' AND quantity = -10") === 1
    && (int) DB::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions') === 2);
check('D no second invoice', (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $o]) === 1);
function planCreateReq(array $orderIds): array
{
    global $ids, $tok;
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    return http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids['V'], 'driverId' => $ids['drv.d'], 'godownId' => $ids['G'], 'orderIds' => $orderIds]);
}

// =====================================================================================================================
echo "-- E. Cancellation guard (same release as receipts)\n";
seed();
$o = order('R1', ['RICE' => 10]); $p = plan([$o]); deliver($p, $o, 'CANCELLED');
$r = move($o, 'CANCELLED');
check('E trip in progress: cancelling after Cancel Delivery is refused, stock unchanged (90)', $r['s'] === 409 && str_contains(msg($r), 'out on trip') && stock('RICE') === 90.0, msg($r));
$show = data(http('GET', "/orders/$o", $tok['admin']));
check('E order screen: Cancel not offered, reason given', !in_array('CANCELLED', $show['allowedTransitions'], true) && ($show['cancellation']['mode'] ?? null) === 'REFUSED');
complete($p);
$r = move($o, 'CANCELLED', ['physicalReturnConfirmed' => true]);
check('E trip completed under P28b: still refused even with the confirmation', $r['s'] === 409 && stock('RICE') === 90.0, msg($r));
check('E correct path works: receive 10, close remaining, credit note (no cancel)', tripReceipt($p, [['sourceType' => 'ATTEMPT_LINE', 'sourceId' => attemptLines($o)[0]['id'], 'saleableQty' => '10']])['s'] === 200
    && http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
        'items' => [['orderItemId' => DB::scalar('SELECT id FROM order_items WHERE order_id = :o', ['o' => $o]), 'closeQty' => '10']]])['s'] === 200
    && stock('RICE') === 100.0);
// Legacy: a trip completed before P28b (simulated: no marker, no expectation), nothing pending on an attempt line.
seed();
$o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
legacyTrip($p); control(['legacy_cancel_exception' => 'ENABLED']);
$show = data(http('GET', "/orders/$o", $tok['admin']));
check('E legacy trip: Cancel offered with a physical-return confirmation', in_array('CANCELLED', $show['allowedTransitions'], true) && ($show['cancellation']['mode'] ?? null) === 'LEGACY_CONFIRM');
$r = move($o, 'CANCELLED', ['remarks' => 'Shop closed for good; counted 10 KG']);
check('E legacy trip without the confirmation -> 409, stock unchanged', $r['s'] === 409 && str_contains(msg($r), 'physically back') && stock('RICE') === 90.0, msg($r));
$r = cancelLegacy($o);
check('E legacy trip with the confirmation -> cancelled, stock restored once (100), confirmation in the history',
    $r['s'] === 200 && stock('RICE') === 100.0 && str_contains((string) DB::scalar("SELECT remarks FROM order_status_history WHERE order_id = :o AND to_status = 'CANCELLED'", ['o' => $o]), 'physically back'), msg($r));
// Legacy trip but goods still pending on an attempt line -> refused.
seed();
$o = order('R1', ['RICE' => 10]); $p = plan([$o]); deliver($p, $o, 'CANCELLED'); complete($p);
legacyTrip($p); control(['legacy_cancel_exception' => 'ENABLED']);
check('E legacy trip with goods pending on an attempt line -> refused even with confirmation',
    cancelLegacy($o)['s'] === 409 && stock('RICE') === 90.0);
// Dispatched without any vehicle plan (generic status button): unchanged.
seed();
$o = order('R1', ['RICE' => 10]); must(move($o, 'DISPATCHED'), 'dispatch');
check('E dispatched without a vehicle plan: cancellation unchanged (200, stock restored)', move($o, 'CANCELLED')['s'] === 200 && stock('RICE') === 100.0);

// =====================================================================================================================
echo "-- F. Access and ownership\n";
seed();
$o1 = order('R1', ['RICE' => 4]); $p1 = plan([$o1]); complete($p1);
$o2 = order('R2', ['RICE' => 4]); $p2 = plan([$o2]); complete($p2);
$e2 = expectations($o2)[0]['id'];
$r = tripReceipt($p1, [['sourceType' => 'EXPECTATION', 'sourceId' => $e2, 'saleableQty' => '1']]);
check('F a line of another trip -> refused, nothing written', $r['s'] === 422 && str_contains(msg($r), 'does not belong to this trip') && records($o2) === [], msg($r));
check('F Sales Executive -> 403; Driver -> 403', http('POST', "/vehicle-plans/$p2/stock-reconciliation/receipts", $tok['se1'], tripReceiptReq($p2, [])[3])['s'] === 403
    && http('POST', "/vehicle-plans/$p2/stock-reconciliation/receipts", $tok['drv1'], tripReceiptReq($p2, [])[3])['s'] === 403);
check('F Super Admin of another tenant -> 404', http('POST', "/vehicle-plans/$p2/stock-reconciliation/receipts", $tok['admin2'],
    tripReceiptReq($p2, [['sourceType' => 'EXPECTATION', 'sourceId' => $e2, 'saleableQty' => '1']])[3])['s'] === 404 && records($o2) === []);
$godown2 = DB::scalar('SELECT id FROM godowns WHERE tenant_id = :t', ['t' => $ids['T2']]);
check('F a godown of another tenant -> 422', tripReceipt($p2, [['sourceType' => 'EXPECTATION', 'sourceId' => $e2, 'saleableQty' => '1']], null, $godown2)['s'] === 422);
check('F missing godown -> 422', http('POST', "/vehicle-plans/$p2/stock-reconciliation/receipts", $tok['admin'], ['idempotencyKey' => Uuid::v4(), 'lines' => [['sourceType' => 'EXPECTATION', 'sourceId' => $e2, 'saleableQty' => '1']]])['s'] === 422);
check('F order-level route: an expectation of another order -> refused', orderReceipt($o1, [['tripReturnExpectationId' => $e2, 'returnQty' => '1', 'disposition' => 'RESTOCK']])['s'] === 422);

// =====================================================================================================================
echo "-- G0. Forced interleavings (both orders), each request confirmed waiting in InnoDB before release\n";
foreach (['delivery-first' => [0, 1], 'completion-first' => [1, 0]] as $label => $order) {
    seed();
    $o = order('R1', ['RICE' => 10]); $p = plan([$o]);
    $reqs = [deliveryRequest($p, $o, 'PARTIAL', ['RICE' => 4]), completeReq($p)];
    [$res, $max] = raceUnderLock('SELECT id FROM vehicle_plans WHERE id = ? FOR UPDATE', [$p], [$reqs[$order[0]], $reqs[$order[1]]]);
    $res = $order === [0, 1] ? $res : [$res[1], $res[0]];
    $line = DB::selectOne('SELECT COALESCE(SUM(dei.delivered_qty),0) d, COALESCE(SUM(dei.rejected_qty),0) a FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', ['o' => $o]);
    $u = (float) DB::scalar('SELECT COALESCE(SUM(expected_qty),0) FROM trip_return_expectations WHERE order_id = :o', ['o' => $o]);
    $expect = $label === 'delivery-first' ? [200, 0.0, 4.0, 6.0] : [409, 10.0, 0.0, 0.0];
    check("G0 completion vs delivery, $label: both waited together ($max), delivery {$res[0]['s']}, completion {$res[1]['s']}, expected back $u",
        $max >= 2 && $res[0]['s'] === $expect[0] && $res[1]['s'] === 200 && $u === $expect[1] && (float) $line['d'] === $expect[2] && (float) $line['a'] === $expect[3],
        json_encode([$res[0]['s'], $res[1]['s'], $u, $line, $max]));
}
foreach (['receipt-first' => [0, 1], 'cancel-first' => [1, 0]] as $label => $order) {
    seed();
    $o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
    $e = expectations($o)[0]['id'];
    $reqs = [tripReceiptReq($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $e, 'saleableQty' => '10']]),
        ['POST', "/orders/$o/status", $tok['admin'], ['status' => 'CANCELLED', 'remarks' => 'race', 'physicalReturnConfirmed' => true]]];
    [$res, $max] = raceUnderLock('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$o], [$reqs[$order[0]], $reqs[$order[1]]]);
    $res = $order === [0, 1] ? $res : [$res[1], $res[0]];
    check("G0 receipt vs cancellation, $label: both waited together ($max); receipt {$res[0]['s']}, cancel {$res[1]['s']}, stock " . stock('RICE'),
        $max >= 2 && $res[0]['s'] === 200 && $res[1]['s'] === 409 && stock('RICE') === 100.0 && status($o) !== 'CANCELLED', json_encode([$res[0]['s'], $res[1]['s']]));
}
seed();
$o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
$e = expectations($o)[0]['id'];
[$res, $max] = raceUnderLock('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$o], [
    orderReceiptReq($o, [['tripReturnExpectationId' => $e, 'returnQty' => '7', 'disposition' => 'RESTOCK']]),
    tripReceiptReq($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $e, 'saleableQty' => '7']]),
    tripReceiptReq($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $e, 'saleableQty' => '3']])]);
check("G0 three receipts waiting together ($max): order-level 7 wins, trip-level 7 refused (only 3 left), trip-level 3 accepted; stock +10 once",
    $max >= 2 && $res[0]['s'] === 200 && $res[1]['s'] === 422 && $res[2]['s'] === 200 && stock('RICE') === 100.0 && count(records($o)) === 2,
    json_encode(array_column($res, 's')) . " max $max");

echo "-- G. Genuinely concurrent requests (4 PHP workers, separate DB connections)\n";
$bad = []; $winners = [];
for ($i = 1; $i <= 8; $i++) {
    seed();
    $o = order('R1', ['RICE' => 10]); $p = plan([$o]);
    $t0 = microtime(true);
    $res = together([deliveryRequest($p, $o, 'PARTIAL', ['RICE' => 4]), completeReq($p)]);
    $winners[] = ($res[0]['s'] === 200 ? 'delivery-first' : 'completion-first') . sprintf('(%.0fms)', (microtime(true) - $t0) * 1000);
    $line = DB::selectOne('SELECT COALESCE(SUM(dei.delivered_qty),0) d, COALESCE(SUM(dei.rejected_qty),0) a FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', ['o' => $o]);
    $u = (float) DB::scalar('SELECT COALESCE(SUM(expected_qty),0) FROM trip_return_expectations WHERE order_id = :o', ['o' => $o]);
    $sum = (float) $line['d'] + (float) $line['a'] + $u;
    $okShape = ($res[0]['s'] === 200 && $u == 0.0) || ($res[0]['s'] === 409 && $u == 10.0);
    if ($res[1]['s'] !== 200 || $sum != 10.0 || !$okShape) { $bad[] = "round $i: delivery {$res[0]['s']} completion {$res[1]['s']} D+A+U=$sum U=$u"; }
}
echo '  G1 observed order per round: ' . implode(', ', $winners) . "\n";
check('G1 completion vs delivery (8 rounds): delivered + not accepted + expected = 10 exactly; never both', $bad === [], implode('; ', $bad));

$bad = [];
for ($i = 1; $i <= 5; $i++) {
    seed();
    $o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
    $e = expectations($o)[0]['id'];
    $res = together([['POST', "/orders/$o/status", $tok['admin'], ['status' => 'CANCELLED', 'remarks' => 'race', 'physicalReturnConfirmed' => true]],
        tripReceiptReq($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $e, 'saleableQty' => '10']])]);
    if ($res[0]['s'] !== 409 || $res[1]['s'] !== 200 || stock('RICE') !== 100.0 || status($o) === 'CANCELLED') {
        $bad[] = "round $i: cancel {$res[0]['s']} receipt {$res[1]['s']} stock " . stock('RICE');
    }
}
check('G2 receipt vs cancellation (5 rounds): cancel refused, receipt once, stock exactly 100', $bad === [], implode('; ', $bad));

$bad = [];
for ($i = 1; $i <= 5; $i++) {
    seed();
    $o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
    $e = expectations($o)[0]['id'];
    $res = together([tripReceiptReq($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $e, 'saleableQty' => '10']]),
        tripReceiptReq($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $e, 'saleableQty' => '10']]),
        orderReceiptReq($o, [['tripReturnExpectationId' => $e, 'returnQty' => '10', 'disposition' => 'RESTOCK']])]);
    $codes = array_column($res, 's'); $g3[] = implode('/', $codes); sort($codes);
    if ($codes !== [200, 422, 422] || stock('RICE') !== 100.0 || count(records($o)) !== 1) { $bad[] = "round $i: " . json_encode($codes) . ' stock ' . stock('RICE') . ' records ' . count(records($o)); }
}
echo '  G3 per-round status codes (trip, trip, order): ' . implode(', ', $g3) . "\n";
check('G3 three simultaneous receipts of the same 10 KG (two trip-level, one order-level): exactly one succeeds, stock +10 once', $bad === [], implode('; ', $bad));

$bad = [];
for ($i = 1; $i <= 5; $i++) {
    seed();
    $o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
    $e = expectations($o)[0]['id'];
    $req = tripReceiptReq($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $e, 'saleableQty' => '6', 'damagedQty' => '1']], Uuid::v4());
    $res = together([$req, $req]);
    if ($res[0]['s'] !== 200 || $res[1]['s'] !== 200 || stock('RICE') !== 96.0 || count(records($o)) !== 2) { $bad[] = "round $i: {$res[0]['s']}/{$res[1]['s']} stock " . stock('RICE') . ' records ' . count(records($o)); }
}
check('G4 the same receipt sent twice at once (double tap): both answer 200, recorded once, stock +6 once', $bad === [], implode('; ', $bad));

$bad = [];
for ($i = 1; $i <= 3; $i++) {
    seed();
    $oX = order('R1', ['RICE' => 5, 'ATTA' => 2]); $oY = order('R2', ['ATTA' => 3, 'RICE' => 4]); $p = plan([$oX, $oY]); complete($p);
    $l1 = []; $l2 = [];
    foreach (expectations($oX) as $e) { $l1[] = ['sourceType' => 'EXPECTATION', 'sourceId' => $e['id'], 'saleableQty' => (string) (float) $e['expected_qty']]; }
    foreach (expectations($oY) as $e) { $l2[] = ['sourceType' => 'EXPECTATION', 'sourceId' => $e['id'], 'saleableQty' => (string) (float) $e['expected_qty']]; }
    $res = together([tripReceiptReq($p, $l1), tripReceiptReq($p, $l2)]);
    if ($res[0]['s'] !== 200 || $res[1]['s'] !== 200 || stock('RICE') !== 100.0 || stock('ATTA') !== 100.0) { $bad[] = "round $i: {$res[0]['s']}/{$res[1]['s']} " . $res[0]['raw'] . $res[1]['raw']; }
}
check('G5 two receipts for different orders touching the same two products at once: both succeed, no deadlock left unhandled', $bad === [], implode('; ', $bad));

// =====================================================================================================================
echo "-- H. Preserved: P26 G2, closure path, reports\n";
seed();
$o = order('R1', ['RICE' => 10]); must(move($o, 'DISPATCHED'), 'd'); must(move($o, 'CANCELLED'), 'c');
check('H P26 G2: no receipt can be recorded against a cancelled order', orderReceipt($o, [['deliveryEventItemId' => Uuid::v4(), 'returnQty' => '1', 'disposition' => 'RESTOCK']])['s'] >= 400 && stock('RICE') === 100.0);
seed();
$o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
$r = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => DB::scalar('SELECT id FROM order_items WHERE order_id = :o', ['o' => $o]), 'closeQty' => '10']]]);
check('H unattempted order after a P28b completion can be closed (was refused before P28b); no stock change', $r['s'] === 200 && stock('RICE') === 90.0, msg($r));
check('H closure does not touch the expected return (goods still to be received)', count(expectations($o)) === 1
    && (float) data(http('GET', "/orders/$o/delivery-reconciliation", $tok['admin']))['expectedReturns'][0]['pendingReturnQty'] === 10.0);
$x = http('GET', "/vehicle-plans/$p/stock-reconciliation/report.xlsx", $tok['admin']);
check('H trip Excel still builds (200)', $x['s'] === 200);
check('H Vehicle Plan Summary still builds (200)', http('GET', '/reports/vehicle-plan-summary?from=' . date('Y-m-d', strtotime('-2 days')) . '&to=' . date('Y-m-d', strtotime('+2 days')), $tok['admin'])['s'] === 200);

// =====================================================================================================================
echo "-- R. Recovery mode (tools/7_reconciliation_mode.sh): writes paused, reads and protections intact\n";
seed();
$oA = order('R1', ['RICE' => 10]); $oB = order('R2', ['ATTA' => 4]); $p = plan([$oA, $oB]);
deliver($p, $oA, 'PARTIAL', ['RICE' => 6]); complete($p);
$eB = expectations($oB)[0]['id']; $eiA = attemptLines($oA)[0]['id'];
check('R setup: damaged held + restock on A (P28b records exist)', tripReceipt($p, [['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $eiA, 'saleableQty' => '1', 'damagedQty' => '1']])['s'] === 200
    && stock('RICE') === 91.0);
$replayKey = Uuid::v4();
must(tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $eB, 'saleableQty' => '1']], $replayKey), 'receipt before pause');
$before = ['rec' => count(DB::select('SELECT id FROM delivery_rejection_returns')), 'mv' => (int) DB::scalar('SELECT COUNT(*) FROM stock_movements'), 'rice' => stock('RICE'), 'atta' => stock('ATTA')];
control(['writes_mode' => 'RECEIPTS_PAUSED', 'note' => 'Synthetic check']);
$r1 = tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $eB, 'saleableQty' => '1']]);
$r2 = orderReceipt($oA, [['deliveryEventItemId' => $eiA, 'returnQty' => '1', 'disposition' => 'RESTOCK']]);
check('R RECEIPTS_PAUSED: trip receipt and order-level receipt both refused (409, pause message), nothing written',
    $r1['s'] === 409 && $r2['s'] === 409 && str_contains(msg($r1), 'paused') && str_contains(msg($r2), 'Synthetic check')
    && count(DB::select('SELECT id FROM delivery_rejection_returns')) === $before['rec'] && (int) DB::scalar('SELECT COUNT(*) FROM stock_movements') === $before['mv']
    && stock('RICE') === $before['rice'] && stock('ATTA') === $before['atta'], msg($r1) . msg($r2));
check('R RECEIPTS_PAUSED: a retry of a receipt recorded BEFORE the pause still replays (200), nothing new',
    tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $eB, 'saleableQty' => '1']], $replayKey)['s'] === 200 && stock('ATTA') === $before['atta']);
$trip = data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin']));
$recon = data(http('GET', "/orders/$oB/delivery-reconciliation", $tok['admin']));
$atta = array_values(array_filter($trip['products'], fn ($x) => $x['sku'] === 'S-ATTA'))[0];
$rice = array_values(array_filter($trip['products'], fn ($x) => $x['sku'] === 'S-RICE'))[0];
check('R reads continue: trip view 200 with the pause message, Record Receipt not allowed; expected 4 BAG, 1 restocked, 3 pending; 1 KG damaged (held) labelled',
    $trip['receiptsAllowed'] === false && str_contains((string) $trip['receiptsPausedMessage'], 'paused')
    && (float) $atta['expectedNotAttemptedQty'] === 4.0 && (float) $atta['restockedQty'] === 1.0 && (float) $atta['pendingReturnQty'] === 3.0
    && (float) $rice['damagedQty'] === 1.0 && count(array_filter($trip['returns'], fn ($x) => $x['disposition'] === 'DAMAGED_RECEIVED')) === 1);
check('R reads continue: order card 200 shows the expected return (3 pending) and the pause message',
    (float) $recon['expectedReturns'][0]['pendingReturnQty'] === 3.0 && str_contains((string) $recon['receiptsPausedMessage'], 'paused'));
check('R Excel still builds while paused', http('GET', "/vehicle-plans/$p/stock-reconciliation/report.xlsx", $tok['admin'])['s'] === 200);
$r = cancelLegacy($oB);
check('R cancellation guard unchanged while paused: refused, stock unchanged', $r['s'] === 409 && stock('ATTA') === $before['atta'], msg($r));
// ALL_PAUSED also stops Complete Plan and Close/Release that rely only on an expected return.
$oC = order('R3', ['RICE' => 2]); $p2 = plan([$oC]);
control(['writes_mode' => 'ALL_PAUSED']);
$r = complete($p2);
check('R ALL_PAUSED: Complete Plan refused (409), no expected return, no marker, plan still DISPATCHED', $r['s'] === 409 && expectations($oC) === []
    && DB::scalar('SELECT status FROM vehicle_plans WHERE id = :p', ['p' => $p2]) === 'DISPATCHED' && DB::scalar('SELECT trip_returns_recorded_at FROM vehicle_plans WHERE id = :p', ['p' => $p2]) === null, msg($r));
$r = http('POST', "/vehicle-plans/$p/orders/$oB/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]);
check('R ALL_PAUSED: Release for an order known only by its expected return refused; order still DISPATCHED', $r['s'] === 409 && status($oB) === 'DISPATCHED', msg($r));
control(['writes_mode' => 'ACTIVE', 'note' => null]);
check('R resume: Complete Plan works and records the never-attempted 2 KG', complete($p2)['s'] === 200 && (float) (expectations($oC)[0]['expected_qty'] ?? 0) === 2.0);
$rr = tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $eB, 'saleableQty' => '3']]);
check('R resume: the refused receipt sent again records once (+3 BAG), a repeat with its key replays, over-receipt refused',
    $rr['s'] === 200 && stock('ATTA') === $before['atta'] + 3
    && tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $eB, 'saleableQty' => '3']], (string) DB::scalar('SELECT idempotency_key FROM delivery_rejection_returns ORDER BY created_at DESC LIMIT 1'))['s'] === 200
    && tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => $eB, 'saleableQty' => '1']])['s'] >= 400 && stock('ATTA') === $before['atta'] + 3, $rr['raw']);

// Barrier: pausing waits for a receipt already in flight, so after the tool's UPDATE returns no P28b write can still
// commit (tools/9_rollback.sh counts records only after that). The receipt is held mid-transaction on a product row.
$pdoHold = new PDO('mysql:host=127.0.0.1;port=' . getenv('DB_PORT') . ';dbname=sadms_p28b_trip_test', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdoHold->beginTransaction();
$pdoHold->prepare('SELECT stock_qty FROM products WHERE id = :p FOR UPDATE')->execute(['p' => $ids['RICE']]);
[$m, $path, $t, $b] = tripReceiptReq($p, [['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $eiA, 'saleableQty' => '1']]);
$mh = curl_multi_init(); $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($b),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $t], CURLOPT_TIMEOUT => 60]);
curl_multi_add_handle($mh, $ch);
$deadline = microtime(true) + 5; $waiting = 0;
do { curl_multi_exec($mh, $run); usleep(20000);
    // the receipt has passed the pause check and waits on the held product row (its stock posting)
    $waiting = (int) DB::scalar("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND ID <> CONNECTION_ID() AND INFO LIKE 'UPDATE products SET stock_qty%'");
} while ($waiting < 1 && microtime(true) < $deadline);
$pdoTool = new PDO('mysql:host=127.0.0.1;port=' . getenv('DB_PORT') . ';dbname=sadms_p28b_trip_test', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdoTool->exec('SET SESSION innodb_lock_wait_timeout = 1');
$blocked = false;
try { $pdoTool->exec("UPDATE trip_reconciliation_control SET writes_mode = 'ALL_PAUSED' WHERE id = 1"); } catch (PDOException $e) { $blocked = str_contains($e->getMessage(), '1205'); }
$pdoHold->commit();
do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run > 0);
$inflight = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$pdoTool->exec("UPDATE trip_reconciliation_control SET writes_mode = 'ALL_PAUSED' WHERE id = 1");
$after = tripReceipt($p, [['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $eiA, 'saleableQty' => '1']]);
check('R barrier: while a receipt is in flight the pause waits (lock wait 1205), the receipt commits (200), every receipt after the pause is refused (409)',
    $waiting === 1 && $blocked && $inflight === 200 && $after['s'] === 409, json_encode([$waiting, $blocked, $inflight, $after['s']]));
control(['writes_mode' => 'ACTIVE', 'note' => null]);

// =====================================================================================================================
echo "-- L. Legacy cancellation exception: eligibility is server-side, explicit, audited, once\n";
$legacyFixture = function (array $lines = ['RICE' => 10]): array {
    seed(); $o = order('R1', $lines); $p = plan([$o]); complete($p); legacyTrip($p);
    return [$o, $p];
};
[$o, $p] = $legacyFixture();
$g = data(http('GET', "/orders/$o", $tok['admin']))['cancellation'];
check('L exception DISABLED (the default): refused even with the confirmation; the screen says it is not enabled',
    $g['mode'] === 'REFUSED' && str_contains($g['message'], 'not enabled') && cancelLegacy($o)['s'] === 409 && stock('RICE') === 90.0, json_encode($g));
control(['legacy_cancel_exception' => 'ENABLED']);
$g = data(http('GET', "/orders/$o", $tok['admin']))['cancellation'];
check('L ENABLED: LEGACY_CONFIRM lists exactly what is restored (Synthetic RICE +10.000 KG), reason minimum 10',
    $g['mode'] === 'LEGACY_CONFIRM' && $g['restoreLines'] === [['product' => 'Synthetic RICE', 'qty' => '10.000', 'unit' => 'KG']] && $g['reasonMin'] === 10, json_encode($g));
$r = cancelLegacy($o, 'gone');
check('L reason required: a short reason is refused (422), nothing changes', $r['s'] === 422 && status($o) === 'DISPATCHED' && stock('RICE') === 90.0, msg($r));
$r = move($o, 'CANCELLED', ['remarks' => 'Shop closed for good; counted 10 KG']);
check('L confirmation required: without physicalReturnConfirmed -> 409', $r['s'] === 409 && stock('RICE') === 90.0);
$r = cancelLegacy($o);
$audit = DB::selectOne("SELECT * FROM audit_logs WHERE entity_id = :o AND action = 'order_cancelled_legacy_physical_return_confirmed'", ['o' => $o]);
$ch = json_decode((string) ($audit['changes'] ?? '{}'), true);
check('L confirmed + reason: cancelled, +10 once (one RETURN movement), audit entry with the admin, reason, trip, go-live and restored lines',
    $r['s'] === 200 && stock('RICE') === 100.0 && (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND type = 'RETURN'", ['o' => $o]) === 1
    && $audit !== null && $audit['user_id'] === $ids['admin'] && str_contains((string) $audit['description'], 'counted 10 KG')
    && ($ch['physicalReturnConfirmed'] ?? null) === true && ($ch['trips'] ?? []) !== [] && ($ch['goLiveAt'] ?? null) !== null && ($ch['stockRestored'][0]['qty'] ?? null) === '10.000', msg($r));
check('L cannot run twice: a second cancel is refused, stock still 100', cancelLegacy($o)['s'] >= 400 && stock('RICE') === 100.0);
// Simultaneous: two admins cancel the same legacy order at the same moment.
[$o, $p] = $legacyFixture(); control(['legacy_cancel_exception' => 'ENABLED']);
$req = ['POST', "/orders/$o/status", $tok['admin'], ['status' => 'CANCELLED', 'remarks' => 'Shop closed; counted 10 KG', 'physicalReturnConfirmed' => true]];
$res = together([$req, $req]);
$codes = [$res[0]['s'], $res[1]['s']]; sort($codes);
check('L two simultaneous legacy cancels: one 200, one refused; stock +10 exactly once', $codes[0] === 200 && $codes[1] >= 400 && stock('RICE') === 100.0
    && (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND type = 'RETURN'", ['o' => $o]) === 1, json_encode($codes));
// Cut-off: only trips completed BEFORE the recorded go-live.
seed(); $o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p);
DB::run('DELETE FROM trip_return_expectations'); DB::run('UPDATE vehicle_plans SET trip_returns_recorded_at = NULL'); control(['legacy_cancel_exception' => 'ENABLED']);
$g1 = data(http('GET', "/orders/$o", $tok['admin']))['cancellation'];
control(['go_live_at' => DB::scalar('SELECT DATE_SUB(completed_at, INTERVAL 1 SECOND) FROM vehicle_plans WHERE id = :p', ['p' => $p])]);
$g2 = data(http('GET', "/orders/$o", $tok['admin']))['cancellation'];
check('L no go-live recorded -> refused; trip completed AFTER go-live without a record -> refused (fail closed, never the client)',
    $g1['mode'] === 'REFUSED' && $g2['mode'] === 'REFUSED' && str_contains($g2['message'], 'not completed before') && cancelLegacy($o)['s'] === 409 && stock('RICE') === 90.0, json_encode([$g1, $g2]));
seed(); $o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p); goLiveNow(); control(['legacy_cancel_exception' => 'ENABLED']);
check('L a trip completed under P28b (marker set): physicalReturnConfirmed from the client changes nothing -> refused',
    cancelLegacy($o)['s'] === 409 && stock('RICE') === 90.0);
// A new trip: the order released and added to a newer plan.
[$o, $p] = $legacyFixture(); control(['legacy_cancel_exception' => 'ENABLED']);
must(http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]), 'release');
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$p2 = data(must(http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids['V'], 'driverId' => $ids['drv.d'], 'godownId' => $ids['G'], 'orderIds' => [$o]]), 're-plan'))['id'];
$g = data(http('GET', "/orders/$o", $tok['admin']))['cancellation'];
check('L order on a newer plan not yet dispatched -> refused ("remove it from that plan first")', $g['mode'] === 'REFUSED' && str_contains($g['message'], 'not been dispatched') && cancelLegacy($o)['s'] === 409, json_encode($g));
must(http('POST', "/vehicle-plans/$p2/plan", $tok['admin'], []), 'plan2'); must(http('POST', "/vehicle-plans/$p2/dispatch", $tok['admin'], []), 'dispatch2');
check('L order out on the newer trip -> refused', cancelLegacy($o)['s'] === 409);
// Existing no-delivery / no-return / no-closure and money guards, now reported by the screen too.
[$o, $p] = $legacyFixture(); control(['legacy_cancel_exception' => 'ENABLED']);
must(http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => DB::scalar('SELECT id FROM order_items WHERE order_id = :o', ['o' => $o]), 'closeQty' => '1']]]), 'close 1');
$g = data(http('GET', "/orders/$o", $tok['admin']))['cancellation'];
check('L a closure exists -> refused before the dialog (P26 rule), cancel 409', ($g['mode'] ?? 'REFUSED') === 'REFUSED' && cancelLegacy($o)['s'] === 409 && stock('RICE') === 90.0, json_encode($g));
[$o, $p] = $legacyFixture(); control(['legacy_cancel_exception' => 'ENABLED']);
DB::insert('payments', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'order_id' => $o, 'retailer_id' => $ids['R1'], 'amount' => '50.00', 'method' => 'CASH',
    'received_by_id' => $ids['admin']]);
$g = data(http('GET', "/orders/$o", $tok['admin']))['cancellation'];
check('L a payment exists -> refused ("reverse payments first")', $g['mode'] === 'REFUSED' && str_contains($g['message'], 'Reverse existing payment') && cancelLegacy($o)['s'] === 409 && stock('RICE') === 90.0, json_encode($g));
[$o, $p] = $legacyFixture(); control(['legacy_cancel_exception' => 'ENABLED', 'writes_mode' => 'ALL_PAUSED']);
check('L recovery mode ALL_PAUSED -> refused', cancelLegacy($o)['s'] === 409 && stock('RICE') === 90.0);

// =====================================================================================================================
echo "-- U. Unattempted order, UI path: Complete Plan -> Record Receipt -> Close Remaining or Release (no manual Out for Delivery)\n";
seed();
$oX = order('R1', ['RICE' => 5]); $oY = order('R2', ['RICE' => 4]); $p = plan([$oX, $oY]);
must(complete($p), 'complete');
$show = data(http('GET', "/orders/$oX", $tok['admin']));
check('U order screen after completion: DISPATCHED, "Out for Delivery" not offered, Cancel not offered (guard)',
    $show['status'] === 'DISPATCHED' && !in_array('OUT_FOR_DELIVERY', $show['allowedTransitions'], true) && !in_array('CANCELLED', $show['allowedTransitions'], true), json_encode($show['allowedTransitions']));
must(tripReceipt($p, [['sourceType' => 'EXPECTATION', 'sourceId' => expectations($oX)[0]['id'], 'saleableQty' => '5'],
                      ['sourceType' => 'EXPECTATION', 'sourceId' => expectations($oY)[0]['id'], 'saleableQty' => '4']]), 'record receipt');
check('U Record Receipt: 9 KG back in stock once (100 - 9 + 9)', stock('RICE') === 100.0);
$r = http('POST', "/orders/$oX/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'Retailer no longer needs it', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => DB::scalar('SELECT id FROM order_items WHERE order_id = :o', ['o' => $oX]), 'closeQty' => '5']]]);
$hist = DB::select("SELECT from_status, to_status, remarks FROM order_status_history WHERE order_id = :o ORDER BY created_at", ['o' => $oX]);
$last = $hist[count($hist) - 1];
check('U Close Remaining straight from DISPATCHED: 200, stock unchanged, the status step is recorded by the action itself (accurate remark)',
    $r['s'] === 200 && stock('RICE') === 100.0 && $last['from_status'] === 'DISPATCHED' && $last['to_status'] === 'OUT_FOR_DELIVERY'
    && str_contains((string) $last['remarks'], 'the trip delivered nothing of this order'), msg($r) . json_encode($last));
$after = data(http('GET', "/orders/$oX", $tok['admin']));
check('U after Close Remaining: no manual "Delivered" / "Out for Delivery" offered (goods are in the godown)',
    !in_array('DELIVERED', $after['allowedTransitions'], true) && !in_array('OUT_FOR_DELIVERY', $after['allowedTransitions'], true), json_encode($after['allowedTransitions']));
$r = http('POST', "/vehicle-plans/$p/orders/$oY/release-for-replan", $tok['admin'], ['reason' => 'Deliver tomorrow', 'idempotencyKey' => Uuid::v4()]);
$after = data(http('GET', "/orders/$oY", $tok['admin']));
check('U Release for Re-planning straight from DISPATCHED: 200; no manual "Delivered" offered while it waits for the next trip', $r['s'] === 200
    && !in_array('DELIVERED', $after['allowedTransitions'], true), msg($r) . json_encode($after['allowedTransitions']));
$p2 = plan([$oY]);
check('U re-planned and dispatched on the next trip: the 4 KG received back are deducted again once (100 -> 96)', stock('RICE') === 96.0);

// =====================================================================================================================
echo "-- S. Manual Out for Delivery / Delivered after the trip is over: refused by the server, nothing changes\n";
$fpS = fn (): string => md5(json_encode([DB::select('SELECT id, status, delivered_at FROM orders ORDER BY id'), DB::scalar('SELECT COUNT(*) FROM order_status_history'),
    DB::scalar('SELECT COUNT(*) FROM stock_movements'), DB::select('SELECT id, stock_qty FROM products ORDER BY id'), DB::select('SELECT id, outstanding_amount FROM retailers ORDER BY id'),
    DB::select('SELECT id, achieved_value FROM targets ORDER BY id'), DB::scalar('SELECT COUNT(*) FROM audit_logs'), DB::scalar('SELECT COUNT(*) FROM notifications')]));
seed();
// a sales target for the order's executive, so a wrong "Delivered" would visibly credit it
DB::insert('targets', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'sales_executive_id' => $ids['se.se'], 'period' => 'MONTHLY', 'metric' => 'REVENUE',
    'period_start' => date('Y-m-01'), 'period_end' => date('Y-m-t'), 'target_value' => '100000', 'achieved_value' => '0']);
$oR = order('R1', ['RICE' => 5]);   // received back, then closed
$oQ = order('R2', ['RICE' => 4]);   // received back, then released for re-planning
$oP = order('R3', ['ATTA' => 2]);   // received back only
$p = plan([$oR, $oQ, $oP]); must(complete($p), 'complete');
must(tripReceipt($p, array_map(fn ($o) => ['sourceType' => 'EXPECTATION', 'sourceId' => expectations($o)[0]['id'], 'saleableQty' => (string) expectations($o)[0]['expected_qty']], [$oR, $oQ, $oP])), 'receipt');
must(http('POST', "/orders/$oR/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => DB::scalar('SELECT id FROM order_items WHERE order_id = :o', ['o' => $oR]), 'closeQty' => '5']]]), 'close');
must(http('POST', "/vehicle-plans/$p/orders/$oQ/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]), 'release');
$cases = [[$oP, 'OUT_FOR_DELIVERY', 'received back (DISPATCHED)'], [$oR, 'DELIVERED', 'closed (OUT_FOR_DELIVERY)'], [$oQ, 'DELIVERED', 'released, waiting for the next trip']];
foreach ($cases as [$o, $to, $what]) {
    $before = $fpS(); $r = move($o, $to, ['remarks' => 'direct API request (old browser tab)']);
    check("S $what -> $to by direct API: 409, and no order, stock, financial, target, history, audit or notification change",
        $r['s'] === 409 && str_contains(msg($r), 'by hand') && $fpS() === $before, $r['raw']);
}
$planned = planCreateReq([$oQ]); must($planned, 're-plan'); $p2 = data($planned)['id'];
$before = $fpS(); $r = move($oQ, 'DELIVERED');
check('S re-planned but its next plan not yet dispatched: manual Delivered still refused, nothing changes', $r['s'] === 409 && $fpS() === $before, $r['raw']);
must(http('POST', "/vehicle-plans/$p2/plan", $tok['admin'], []), 'plan2'); must(http('POST', "/vehicle-plans/$p2/dispatch", $tok['admin'], []), 'dispatch2');
foreach (data(must(http('GET', "/driver/vehicle-plans/$p2", $tok['drv1']), 'trip2'))['stops'] ?? [] as $stop) {
    http('POST', "/driver/vehicle-plans/$p2/stops/{$stop['id']}/arrived", $tok['drv1'], ['idempotencyKey' => Uuid::v4()]);
}
$outBefore = (float) DB::scalar('SELECT outstanding_amount FROM retailers WHERE id = :r', ['r' => $ids['R2']]);
deliver($p2, $oQ, 'FULL');
check('S after redispatch the driver delivers normally: DELIVERED, retailer outstanding +400 once',
    status($oQ) === 'DELIVERED' && (float) DB::scalar('SELECT outstanding_amount FROM retailers WHERE id = :r', ['r' => $ids['R2']]) === $outBefore + 400.0);
$show = data(http('GET', "/orders/$oP", $tok['admin']));
check('S order screen offers neither (same rule as the server)', !in_array('OUT_FOR_DELIVERY', $show['allowedTransitions'], true) && !in_array('DELIVERED', $show['allowedTransitions'], true));
// Pre-go-live trip, never attempted, exception disabled: no manual status; Close / Release start from DISPATCHED.
seed(); $o = order('R1', ['RICE' => 10]); $p = plan([$o]); complete($p); legacyTrip($p);
$before = $fpS(); $r = move($o, 'OUT_FOR_DELIVERY');
check('S pre-go-live trip: manual Out for Delivery refused, nothing changes', $r['s'] === 409 && $fpS() === $before, $r['raw']);
$r = http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]);
check('S pre-go-live trip: Release for Re-planning starts from DISPATCHED (no stock movement)', $r['s'] === 200 && stock('RICE') === 90.0, msg($r));
// Orders never put on a vehicle trip keep the generic buttons.
seed(); $o = order('R1', ['RICE' => 10]); must(move($o, 'DISPATCHED'), 'd');
check('S dispatched without a vehicle plan: manual Out for Delivery and Delivered unchanged (200, 200)', move($o, 'OUT_FOR_DELIVERY')['s'] === 200 && move($o, 'DELIVERED')['s'] === 200);

// =====================================================================================================================
echo "-- W. Older whole-order delivery (no per-line record): trip view agrees with the order card (display rule)\n";
seed();
$oW = order('R1', ['RICE' => 10, 'ATTA' => 2]); $oV = order('R2', ['RICE' => 6]); $oN = order('R3', ['RICE' => 3, 'ATTA' => 1]);
$p = plan([$oW, $oV, $oN]);   // oW: older whole-order delivery · oV: per-line partial · oN: never attempted
$r = http('POST', "/driver/vehicle-plans/$p/orders/$oW/delivered", $tok['drv1'], ['idempotencyKey' => Uuid::v4(), 'photoExceptionFlag' => true, 'photoExceptionReason' => 'Synthetic']);
check('W setup: the older whole-order route marks the order DELIVERED with no per-line record', $r['s'] === 200 && status($oW) === 'DELIVERED'
    && (int) DB::scalar('SELECT COUNT(*) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', ['o' => $oW]) === 0, $r['raw']);
deliver($p, $oV, 'PARTIAL', ['RICE' => 4]);
$lineOf = function (array $trip, string $o, string $sku) { foreach ($trip['orders'] as $x) { if ($x['orderId'] === $o) { foreach ($x['lines'] as $l) { if ($l['sku'] === $sku) { return $l; } } } } return null; };
$trip = data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin']));
$card = data(http('GET', "/orders/$oW/delivery-reconciliation", $tok['admin']));
$cardDelivered = array_column($card['items'], 'cumulativeDeliveredQty', 'sku');
$lr = $lineOf($trip, $oW, 'S-RICE'); $la = $lineOf($trip, $oW, 'S-ATTA');
check('W trip view: 10 KG + 2 BAG shown delivered, nothing "not attempted", state Delivered — same as the order card',
    (float) $lr['deliveredQty'] === 10.0 && (float) $la['deliveredQty'] === 2.0 && (float) $lr['notAttemptedQty'] === 0.0 && $lr['state'] === 'DELIVERED'
    && (float) ($cardDelivered['S-RICE'] ?? -1) === 10.0 && (float) ($cardDelivered['S-ATTA'] ?? -1) === 2.0, json_encode([$lr, $cardDelivered]));
$lv = $lineOf($trip, $oV, 'S-RICE');
check('W the other order (per-line partial delivery) is unaffected: 4 delivered, 2 not accepted', (float) $lv['deliveredQty'] === 4.0 && (float) $lv['notAcceptedQty'] === 2.0);
must(complete($p), 'complete');
$trip = data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin']));
$lr = $lineOf($trip, $oW, 'S-RICE');
check('W after Complete Plan: no expected return for the delivered order, its lines not outstanding', expectations($oW) === [] && $lr['outstanding'] === false && $lr['state'] === 'DELIVERED');
$expN = []; foreach (expectations($oN) as $e) { $expN[(string) DB::scalar('SELECT sku FROM order_items WHERE id = :i', ['i' => $e['order_item_id']])] = (float) $e['expected_qty']; }
check('W same trip: the genuine never-attempted order gets exactly its planned quantity as expected back (RICE 3 KG, ATTA 1 BAG)',
    $expN == ['S-RICE' => 3.0, 'S-ATTA' => 1.0], json_encode($expN));
check('W same trip: the per-line partial order gets no expected return (its 2 KG not accepted stay on the attempt line)', expectations($oV) === []);
check('W the trip has expected returns only for the never-attempted order (2 rows in total)',
    (int) DB::scalar('SELECT COUNT(*) FROM trip_return_expectations WHERE vehicle_plan_id = :p', ['p' => $p]) === 2
    && (int) DB::scalar('SELECT COUNT(*) FROM trip_return_expectations WHERE vehicle_plan_id = :p AND order_id <> :o', ['p' => $p, 'o' => $oN]) === 0);
$trip = data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin']));
$ln = $lineOf($trip, $oN, 'S-RICE');
check('W trip view after completion: never-attempted RICE 3 KG expected back and pending; delivered order still shown delivered',
    (float) $ln['expectedNotAttemptedQty'] === 3.0 && (float) $ln['pendingReturnQty'] === 3.0 && $ln['state'] === 'AWAITING_RETURN'
    && $lineOf($trip, $oW, 'S-ATTA')['state'] === 'DELIVERED', json_encode($ln));


// =====================================================================================================================
echo "-- P. Precision rule (owner 2026-10-17): exact fractional remainder on expected-back rows, KG configured to 2 decimals\n";
seed();
DB::run("UPDATE units SET decimal_places = 2 WHERE code = 'KG' AND tenant_id = :t", ['t' => $ids['T']]);
$closuresBefore = (int) DB::scalar('SELECT COUNT(*) FROM partial_delivery_closures');
$expBy = static function (string $o): array { $m = []; foreach (expectations($o) as $e) { $m[$e['unit_code']] = $e['id']; } return $m; };
$ln = static fn (string $sid, string $sal, string $dam = '0'): array => ['sourceType' => 'EXPECTATION', 'sourceId' => $sid, 'saleableQty' => $sal, 'damagedQty' => $dam];
$fpP = static fn (): string => json_encode([stock('ATTA'), stock('RICE'), DB::scalar('SELECT COUNT(*) FROM delivery_rejection_returns'),
    DB::scalar('SELECT COUNT(*) FROM stock_movements'), DB::scalar('SELECT COUNT(*) FROM partial_delivery_closures')]);
$activeSum = static fn (string $sid): float => (float) DB::scalar('SELECT COALESCE(SUM(returned_qty), 0) FROM delivery_rejection_returns WHERE source_id = :s AND reversed_at IS NULL', ['s' => $sid]);
$near = static fn (float $a, float $b): bool => abs($a - $b) < 0.0000001;

$oF = order('R1', ['ATTA' => '2.5', 'RICE' => '1.125']);   // fractional order lines (order entry does not check unit precision)
$oC = order('R2', ['ATTA' => '2', 'RICE' => '3']);         // clean lines, same products, same trip
$p = plan([$oF, $oC]); must(complete($p), 'complete');
$eF = $expBy($oF); $eC = $expBy($oC);
$q = static fn (string $id): float => (float) DB::scalar('SELECT expected_qty FROM trip_return_expectations WHERE id = :i', ['i' => $id]);
check('P1 fractional expected-back rows recorded as planned: ATTA 2.5 BAG, RICE 1.125 KG; clean rows 2 BAG / 3 KG',
    $q($eF['BAG']) === 2.5 && $q($eF['KG']) === 1.125 && $q($eC['BAG']) === 2.0 && $q($eC['KG']) === 3.0);
$trip = data(http('GET', "/vehicle-plans/$p/stock-reconciliation", $tok['admin']));
check('P1 trip view gives the receipt screen KG = 2 decimals, BAG = 0', ($lineOf($trip, $oF, 'S-RICE')['unitDecimals'] ?? null) === 2 && ($lineOf($trip, $oF, 'S-ATTA')['unitDecimals'] ?? null) === 0);

$before = $fpP(); $codes = [];
foreach ([[$eF['BAG'], '0.5', '0'], [$eF['BAG'], '1.5', '0'], [$eF['BAG'], '0', '1.5'], [$eF['BAG'], '0.5', '0.5'], [$eF['BAG'], '0.7', '1.8'],
          [$eF['KG'], '0.125', '0'], [$eF['KG'], '1', '0.115']] as [$sid, $sal, $dam]) {
    $r = tripReceipt($p, [$ln($sid, $sal, $dam)]);
    $codes[] = "$sal+$dam:" . $r['s'] . (str_contains(msg($r), 'whole numbers only') || str_contains(msg($r), 'at most 2 decimal places') ? '' : ' (' . msg($r) . ')');
}
check('P2 non-exact invalid fractions refused with the unit message (0.5 / 1.5 / 0+1.5 / 0.5+0.5 / 0.7+1.8 two fractional boxes on 2.5 BAG; 0.125 / 1+0.115 KG on 1.125), nothing written',
    !array_filter($codes, static fn ($c) => !preg_match('/:422$/', $c)) && $fpP() === $before, implode(', ', $codes));
$r1 = tripReceipt($p, [$ln($eF['BAG'], '3')]); $r2 = tripReceipt($p, [$ln($eF['BAG'], '2.5', '0.5')]); $r3 = tripReceipt($p, [$ln($eF['KG'], '1.13')]);
check('P4 over-receipts refused (3 BAG and 2.5+0.5 BAG of 2.5; 1.13 KG of 1.125), nothing written',
    $r1['s'] >= 400 && $r2['s'] >= 400 && $r3['s'] >= 400 && $fpP() === $before, "{$r1['s']} {$r2['s']} {$r3['s']}");

$a0 = stock('ATTA'); $k0 = stock('RICE');
$r = tripReceipt($p, [$ln($eF['BAG'], '2')]);
check('P3 whole-unit receipt first: 2 BAG saleable accepted, stock +2', $r['s'] === 200 && $near(stock('ATTA'), $a0 + 2), msg($r));
$r = tripReceipt($p, [$ln($eF['BAG'], '0', '0.5')]);
check('P3 then the exact fractional remainder: 0.5 BAG damaged accepted, held — saleable stock unchanged, nothing pending',
    $r['s'] === 200 && $near(stock('ATTA'), $a0 + 2) && $near($activeSum($eF['BAG']), 2.5), msg($r));
$r = tripReceipt($p, [$ln($eF['BAG'], '0.5')]);
check('P4 nothing more on the resolved row: a further 0.5 BAG refused (exceeds pending 0)', $r['s'] >= 400 && $near($activeSum($eF['BAG']), 2.5), msg($r));
$r = tripReceipt($p, [$ln($eF['KG'], '1')]); $rb = tripReceipt($p, [$ln($eF['KG'], '0.125')]);
check('P3 KG at 2 decimals: 1 KG then the exact 0.125 KG remainder, stock +1.125 once', $r['s'] === 200 && $rb['s'] === 200 && $near(stock('RICE'), $k0 + 1.125), msg($r) . msg($rb));

$before = $fpP(); $codes = [];
foreach ([[$eC['BAG'], '0.5', '0'], [$eC['BAG'], '1', '0.5'], [$eC['BAG'], '1.5', '0.5'], [$eC['KG'], '0.125', '0'], [$eC['KG'], '2.875', '0.125']] as [$sid, $sal, $dam]) {
    $codes[] = "$sal+$dam:" . tripReceipt($p, [$ln($sid, $sal, $dam)])['s'];
}
$r = orderReceipt($oC, [['tripReturnExpectationId' => $eC['BAG'], 'returnQty' => '0.5', 'disposition' => 'RESTOCK']]);
check('P4 clean rows never take the exception, although the same product on another order of this trip has fractional history (trip and order routes)',
    !array_filter($codes, static fn ($c) => !str_ends_with($c, ':422')) && $r['s'] === 422 && $fpP() === $before, implode(', ', $codes) . " order:{$r['s']}");
$r = tripReceipt($p, [$ln($eC['BAG'], '2'), $ln($eC['KG'], '2.99')]);
check('P4 clean rows: whole BAG and a 2-decimal KG quantity accepted as before', $r['s'] === 200, msg($r));

// Splits, retries, concurrency on fresh fractional rows.
$oS = order('R1', ['ATTA' => '1.5', 'RICE' => '2.375']);
$oS2 = order('R2', ['ATTA' => '1.5']);
$oR = order('R3', ['ATTA' => '1.5']);
$oD = order('R3', ['RICE' => '1.375']);
$p2 = plan([$oS, $oS2, $oR, $oD]); must(complete($p2), 'complete 2');
$eS = $expBy($oS); $eS2 = $expBy($oS2); $eR = $expBy($oR); $eD = $expBy($oD);
$a0 = stock('ATTA'); $k0 = stock('RICE'); $key = Uuid::v4();
$r = tripReceipt($p2, [$ln($eS['BAG'], '1', '0.5')], $key);
check('P5 split, fraction in the damaged box: 1 BAG saleable + 0.5 BAG damaged of 1.5 accepted; stock +1 only (damaged held)',
    $r['s'] === 200 && $near(stock('ATTA'), $a0 + 1) && $near($activeSum($eS['BAG']), 1.5), msg($r));
$n = (int) DB::scalar('SELECT COUNT(*) FROM delivery_rejection_returns');
$r = tripReceipt($p2, [$ln($eS['BAG'], '1', '0.5')], $key);
check('P5 retry with the same key replays: 200, no new record, no second stock credit',
    $r['s'] === 200 && (int) DB::scalar('SELECT COUNT(*) FROM delivery_rejection_returns') === $n && $near(stock('ATTA'), $a0 + 1), msg($r));
$r = tripReceipt($p2, [$ln($eS['BAG'], '1', '0.5')]);
check('P5 the same split under a new key is refused (nothing pending), no stock change', $r['s'] >= 400 && $near(stock('ATTA'), $a0 + 1), msg($r));
$r = tripReceipt($p2, [$ln($eS['KG'], '0.375', '2')]);
check('P5 split, fraction in the saleable box: 0.375 KG saleable + 2 KG damaged of 2.375 accepted; stock +0.375 only',
    $r['s'] === 200 && $near(stock('RICE'), $k0 + 0.375), msg($r));
$before = $fpP();
$ra = tripReceipt($p2, [$ln($eS2['BAG'], '0.7', '0.8')]); $rb = tripReceipt($p2, [$ln($eS2['BAG'], '0.5', '0.5')]);
check('P5 no bypass by splitting: 0.7+0.8 (two fractional boxes) and 0.5+0.5 (not the remainder) refused, nothing written',
    $ra['s'] === 422 && $rb['s'] === 422 && $fpP() === $before, "{$ra['s']} {$rb['s']}");
$a0 = stock('ATTA');
$res = together([tripReceiptReq($p2, [$ln($eR['BAG'], '1', '0.5')]), tripReceiptReq($p2, [$ln($eR['BAG'], '1.5')]), tripReceiptReq($p2, [$ln($eR['BAG'], '0', '1.5')])]);
$ok = array_keys(array_filter($res, static fn ($x) => $x['s'] === 200));
$gain = stock('ATTA') - $a0; $expectGain = [0 => 1.0, 1 => 1.5, 2 => 0.0];
check('P5 three simultaneous receipts of the same fractional 1.5 BAG row (split / saleable / damaged): exactly one succeeds, recorded 1.5 once, stock credited only by the winner\'s saleable part',
    count($ok) === 1 && $near($activeSum($eR['BAG']), 1.5) && $near($gain, $expectGain[$ok[0] ?? 9] ?? -1),
    json_encode(array_map(static fn ($x) => $x['s'], $res)) . " gain=$gain");
$k0 = stock('RICE'); $key = Uuid::v4();
$res = together([tripReceiptReq($p2, [$ln($eD['KG'], '1.375')], $key), tripReceiptReq($p2, [$ln($eD['KG'], '1.375')], $key)]);
check('P5 double tap of the exact 1.375 KG remainder (KG = 2 decimals): both answer 200, recorded once, stock +1.375 once',
    $res[0]['s'] === 200 && $res[1]['s'] === 200 && $near($activeSum($eD['KG']), 1.375) && $near(stock('RICE'), $k0 + 1.375),
    json_encode([$res[0]['s'], $res[1]['s']]));
check('P5 no quantity closed and nothing written off to absorb a fraction (closures unchanged, 0 WRITTEN_OFF records)',
    (int) DB::scalar('SELECT COUNT(*) FROM partial_delivery_closures') === $closuresBefore
    && (int) DB::scalar("SELECT COUNT(*) FROM delivery_rejection_returns WHERE disposition = 'WRITTEN_OFF'") === 0);
$damagedHeld = (float) DB::scalar("SELECT COALESCE(SUM(returned_qty), 0) FROM delivery_rejection_returns WHERE disposition = 'DAMAGED_RECEIVED' AND stock_movement_id IS NOT NULL");
check('P5 damaged records never carry a stock movement', $damagedHeld === 0.0);

// Delivery lines (attempt) keep P28a's rule: one entry = the exact remainder; through the trip route the same split rule applies.
$oA = order('R1', ['ATTA' => 4]); $p3 = plan([$oA]); deliver($p3, $oA, 'PARTIAL', ['ATTA' => 2]); complete($p3);
$ei = attemptLines($oA)[0]['id'];
DB::run("UPDATE delivery_event_items SET rejected_qty = '1.500', delivered_qty = '2.000' WHERE id = :i", ['i' => $ei]);
$at = static fn (string $sal, string $dam = '0'): array => ['sourceType' => 'ATTEMPT_LINE', 'sourceId' => $ei, 'saleableQty' => $sal, 'damagedQty' => $dam];
$r0 = orderReceipt($oA, [['deliveryEventItemId' => $ei, 'returnQty' => '0.5', 'disposition' => 'RESTOCK']]);
$r1 = tripReceipt($p3, [$at('0.5', '0.5')]);
$a0 = stock('ATTA');
$r2 = tripReceipt($p3, [$at('1', '0.5')]);
check('P6 legacy fractional delivery line (1.5 BAG rejected): 0.5 alone refused (order route), 0.5+0.5 refused, 1 + 0.5 damaged accepted (stock +1)',
    $r0['s'] === 422 && $r1['s'] === 422 && $r2['s'] === 200 && $near(stock('ATTA'), $a0 + 1), "{$r0['s']} {$r1['s']} {$r2['s']}");

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
