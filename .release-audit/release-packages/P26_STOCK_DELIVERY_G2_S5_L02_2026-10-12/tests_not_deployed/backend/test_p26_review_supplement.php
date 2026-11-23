<?php declare(strict_types=1);
/** P26 review supplement (2026-10-12, not deployed): return-then-cancel incl. partial/write-off/closure; truly concurrent cancel+return with each lock order forced; L-02 tenant/role/plan/delivered/closed/pending-return preconditions; injected failure after the status step. Run: P26_DB_PORT=3324 php test_p26_review_supplement.php */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('P26_DB_PORT') ?: '3306'));
putenv('DB_NAME=sadms_p26_stock_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p26-stock-delivery-00000000');
require __DIR__ . '/src/autoload.php';

use App\Core\Database as DB;
use App\Support\Uuid;

const PORT = 8993;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

// ---------------------------------------------------------------- HTTP
$srv = proc_open(sprintf('PHP_CLI_SERVER_WORKERS=4 exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_stock_delivery_remediation_router.php')),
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
function data(array $r) { return $r['b']['data'] ?? null; }
function must(array $r, string $what): array { if ($r['s'] >= 300) { fwrite(STDERR, "setup '$what' failed: {$r['s']} {$r['raw']}\n"); exit(1); } return $r; }

// ---------------------------------------------------------------- fixture (re-seeded per case)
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
    $ids = ['T' => $u()];
    DB::insert('tenants', ['id' => $ids['T'], 'name' => 'Synthetic T', 'slug' => 'p26-' . substr($ids['T'], 0, 6), 'state_code' => '27', 'is_active' => 1]);
    DB::insert('units', ['id' => $ids['U'] = $u(), 'tenant_id' => $ids['T'], 'code' => 'PCS', 'name' => 'Piece', 'decimal_places' => 0]);
    DB::insert('tax_rates', ['id' => $ids['TAX'] = $u(), 'tenant_id' => $ids['T'], 'name' => 'GST 0', 'rate' => '0.00']);
    foreach (['A' => '100.000', 'B' => '50.000'] as $k => $stock) {
        DB::insert('products', ['id' => $ids[$k] = $u(), 'tenant_id' => $ids['T'], 'sku' => "P-$k", 'name' => "Synthetic $k", 'unit_id' => $ids['U'],
            'tax_rate_id' => $ids['TAX'], 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'purchase_price' => '90.00',
            'weight_kg' => '1.000', 'min_order_qty' => '1.000', 'stock_qty' => $stock, 'is_active' => 1]);
    }
    foreach (['admin' => 'SUPER_ADMIN', 'se1' => 'SALES_EXECUTIVE', 'drv1' => 'DRIVER'] as $k => $role) {
        DB::insert('users', ['id' => $ids[$k] = $u(), 'tenant_id' => $ids['T'], 'name' => "Synthetic $k", 'email' => "$k@synthetic.test", 'role' => $role,
            'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
    }
    DB::insert('sales_executives', ['id' => $ids['se1.se'] = $u(), 'tenant_id' => $ids['T'], 'user_id' => $ids['se1'], 'employee_code' => 'SE1', 'is_active' => 1]);
    DB::insert('drivers', ['id' => $ids['drv1.d'] = $u(), 'tenant_id' => $ids['T'], 'user_id' => $ids['drv1'], 'code' => 'D1', 'name' => 'Driver', 'phone' => '9000000001', 'is_active' => 1]);
    DB::insert('vehicles', ['id' => $ids['V'] = $u(), 'tenant_id' => $ids['T'], 'code' => 'V1', 'registration_number' => 'MH00P26' . random_int(100, 999), 'max_weight_kg' => '5000', 'is_active' => 1]);
    DB::insert('godowns', ['id' => $ids['G'] = $u(), 'tenant_id' => $ids['T'], 'code' => 'G1', 'name' => 'Godown', 'is_default' => 1, 'is_active' => 1]);
    DB::insert('retailers', ['id' => $ids['R1'] = $u(), 'tenant_id' => $ids['T'], 'code' => 'R1', 'shop_name' => 'Shop R1', 'sales_executive_id' => $ids['se1.se'],
        'phone' => '9000000099', 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => 0, 'is_active' => 1]);
    DB::insert('retailer_addresses', ['id' => $u(), 'retailer_id' => $ids['R1'], 'address_line1' => 'Road', 'city' => 'Pune', 'state_code' => '27', 'pincode' => '411001', 'is_default' => 1]);
    $tok = [];
    foreach (['admin', 'se1', 'drv1'] as $k) {
        $tok[$k] = data(must(http('POST', '/auth/login', null, ['identifier' => "$k@synthetic.test", 'password' => PW]), "login $k"))['accessToken'];
    }
}
function stock(string $k): float { global $ids; return (float) DB::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $ids[$k]]); }
function status(string $o): string { return (string) DB::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $o]); }
function move(string $o, string $s): array { global $tok; return http('POST', "/orders/$o/status", $tok['admin'], ['status' => $s, 'remarks' => 'Synthetic']); }
function items(string $o): array
{
    global $ids;
    $out = [];
    foreach (DB::select('SELECT id, product_id, quantity FROM order_items WHERE order_id = :o', ['o' => $o]) as $r) { $out[$r['product_id'] === $ids['A'] ? 'A' : 'B'] = $r; }
    return $out;
}
/** Placed (10 A + 4 B), approved, packed, on a dispatched plan; driver arrived. */
function dispatched(): array
{
    global $ids, $tok;
    $o = data(must(http('POST', '/orders', $tok['se1'], ['retailerId' => $ids['R1'], 'items' => [
        ['productId' => $ids['A'], 'quantity' => '10'], ['productId' => $ids['B'], 'quantity' => '4']]]), 'order'))['id'];
    must(move($o, 'APPROVED'), 'approve'); must(move($o, 'PACKED'), 'pack');
    $p = plan([$o]);
    return [$o, $p];
}
function plan(array $orderIds): string
{
    global $ids, $tok;
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $p = data(must(http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids['V'], 'driverId' => $ids['drv1.d'],
        'godownId' => $ids['G'], 'orderIds' => $orderIds]), 'plan create'))['id'];
    must(http('POST', "/vehicle-plans/$p/plan", $tok['admin'], []), 'plan');
    must(http('POST', "/vehicle-plans/$p/dispatch", $tok['admin'], []), 'dispatch');
    foreach (data(must(http('GET', "/driver/vehicle-plans/$p", $tok['drv1']), 'trip'))['stops'] ?? [] as $stop) {
        http('POST', "/driver/vehicle-plans/$p/stops/{$stop['id']}/arrived", $tok['drv1'], ['idempotencyKey' => Uuid::v4()]);
    }
    return $p;
}
/** Driver's Delivered screen. $accepted: [A => qty, B => qty]; omitted lines accept 0. FULL accepts everything. */
function deliver(string $p, string $o, string $outcome, array $accepted = [], ?string $reason = 'SHOP_CLOSED'): array
{
    global $tok;
    $lines = [];
    foreach (items($o) as $k => $it) {
        $q = (float) $it['quantity'];
        $acc = $outcome === 'FULL' ? $q : (float) ($accepted[$k] ?? 0);
        $lines[] = ['orderItemId' => $it['id'], 'acceptedQty' => (string) $acc, 'unacceptedQty' => (string) ($q - $acc)];
    }
    $reason = $outcome === 'FULL' ? null : $reason;
    $quote = data(must(http('POST', "/driver/vehicle-plans/$p/orders/$o/delivery-quote", $tok['drv1'], ['outcome' => $outcome, 'items' => $lines, 'reason' => $reason]), 'quote'));
    $payload = ['idempotencyKey' => Uuid::v4(), 'outcome' => $outcome, 'items' => $lines, 'reason' => $reason];
    if ($outcome !== 'CANCELLED') {
        $payload += ['reviewedCollectibleAmount' => $quote['money']['collectibleNow'] ?? 0, 'payment' => ['method' => 'BALANCE', 'amount' => '0'],
            'photoExceptionFlag' => true, 'photoExceptionReason' => 'Synthetic: no photo in tests'];
    }
    return must(http('POST', "/driver/vehicle-plans/$p/orders/$o/complete-delivery", $tok['drv1'], $payload), "deliver $outcome");
}
function complete(string $p): void
{
    global $tok;
    must(http('POST', "/vehicle-plans/$p/complete", $tok['admin'], ['acknowledged' => true, 'completionNotes' => 'Synthetic: goods back']), 'complete');
}
function returnAll(string $o, string $disposition, ?string $key = null, float $fraction = 1.0): array
{
    global $tok;
    $items = [];
    foreach (DB::select('SELECT dei.id, dei.rejected_qty FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id
                          WHERE de.order_id = :o AND dei.rejected_qty > 0', ['o' => $o]) as $ei) {
        $items[] = ['deliveryEventItemId' => $ei['id'], 'returnQty' => (string) max(1, floor((float) $ei['rejected_qty'] * $fraction)), 'disposition' => $disposition];
    }
    return http('POST', "/orders/$o/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => $key ?? Uuid::v4(), 'items' => $items]);
}

// ================================================================ review supplement (2026-10-12)
$holderDsn = 'mysql:host=127.0.0.1;port=' . (getenv('P26_DB_PORT') ?: '3306') . ';dbname=sadms_p26_stock_test;charset=utf8mb4';
function holder(): PDO { global $holderDsn; return new PDO($holderDsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
function rowCounts(): array
{
    $out = [];
    foreach (DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = "BASE TABLE"') as $r) {
        $out[$r['t']] = (int) DB::scalar('SELECT COUNT(*) FROM `' . $r['t'] . '`');
    }
    return $out;
}
function cancelledReturnRows(string $o): int
{
    return (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND remarks = 'Order cancelled after dispatch'", ['o' => $o]);
}
function fullReturnItems(string $o, string $disposition): array
{
    $items = [];
    foreach (DB::select('SELECT dei.id, dei.rejected_qty FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', ['o' => $o]) as $ei) {
        $items[] = ['deliveryEventItemId' => $ei['id'], 'returnQty' => (string) (float) $ei['rejected_qty'], 'disposition' => $disposition];
    }
    return $items;
}
function pump($mh, float $seconds): void
{
    $until = microtime(true) + $seconds;
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.05); } while (microtime(true) < $until);
}

// ---------------------------------------------------------------- 2. return THEN cancel (partial, write-off, closure)
echo "-- return then cancel\n";
seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
$r = returnAll($o, 'RESTOCK', null, 0.5);
check('R2 partial RESTOCK (5 A, 2 B) while DISPATCHED -> 200, 90/46 -> 95/48', $r['s'] === 200 && stock('A') === 95.0 && stock('B') === 48.0, "HTTP {$r['s']}");
check('R2 cancel after a partial restock -> 409, stock still 95/48, no cancellation credit', move($o, 'CANCELLED')['s'] === 409 && stock('A') === 95.0 && stock('B') === 48.0 && cancelledReturnRows($o) === 0 && status($o) === 'DISPATCHED');
$r = returnAll($o, 'RESTOCK', null, 0.5);
check('R2 the rest restocked -> 100/50 exactly once', $r['s'] === 200 && stock('A') === 100.0 && stock('B') === 50.0, "HTTP {$r['s']}, A " . stock('A'));
check('R2 cancel still refused after the full restock, stock 100/50', move($o, 'CANCELLED')['s'] === 409 && stock('A') === 100.0 && stock('B') === 50.0);
$r = returnAll($o, 'RESTOCK');
check('R2 a further return beyond what was rejected -> refused, stock 100/50', $r['s'] >= 400 && stock('A') === 100.0 && stock('B') === 50.0, "HTTP {$r['s']}");

seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
$r = http('POST', "/orders/$o/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(), 'items' => fullReturnItems($o, 'WRITTEN_OFF')]);
check('R2 full WRITTEN_OFF while DISPATCHED -> 200, stock stays 90/46', $r['s'] === 200 && stock('A') === 90.0 && stock('B') === 46.0, "HTTP {$r['s']}");
check('R2 cancel after a write-off -> 409, nothing credited back (90/46)', move($o, 'CANCELLED')['s'] === 409 && stock('A') === 90.0 && stock('B') === 46.0 && cancelledReturnRows($o) === 0);

seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
$its = items($o); $ei = DB::selectOne('SELECT dei.id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o AND dei.order_item_id = :i', ['o' => $o, 'i' => $its['A']['id']]);
$r = http('POST', "/orders/$o/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['deliveryEventItemId' => $ei['id'], 'returnQty' => '3', 'disposition' => 'WRITTEN_OFF']]]);
check('R2 partial write-off (3 A) -> 200, stock unchanged 90', $r['s'] === 200 && stock('A') === 90.0, "HTTP {$r['s']}");
check('R2 cancel after a partial write-off -> 409, 90/46', move($o, 'CANCELLED')['s'] === 409 && stock('A') === 90.0 && stock('B') === 46.0 && cancelledReturnRows($o) === 0);

seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED'); complete($p);
$its = items($o);
$r = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '4']]]);
check('R2 partial close after a first-trip attempt -> 200 (OUT_FOR_DELIVERY)', $r['s'] === 200 && status($o) === 'OUT_FOR_DELIVERY', "HTTP {$r['s']}");
check('R2 cancel after a closure -> 409, stock 90/46', move($o, 'CANCELLED')['s'] === 409 && stock('A') === 90.0 && stock('B') === 46.0 && cancelledReturnRows($o) === 0);

// ---------------------------------------------------------------- 3. concurrency, each order forced
echo "-- concurrent cancel + return, both lock orders forced (4 server workers, row lock held, then released)\n";
foreach (['cancel first' => ['cancel', 'return'], 'return first' => ['return', 'cancel']] as $label => $sequence) {
    foreach (['RESTOCK', 'WRITTEN_OFF'] as $disp) {
        seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
        $bodies = [
            'cancel' => ["/orders/$o/status", ['status' => 'CANCELLED', 'remarks' => 'race']],
            'return' => ["/orders/$o/delivery-reconciliation/returns", ['reason' => 'race', 'idempotencyKey' => Uuid::v4(), 'items' => fullReturnItems($o, $disp)]],
        ];
        $h = holder(); $h->beginTransaction();
        $h->prepare('SELECT id FROM orders WHERE id = ? FOR UPDATE')->execute([$o]);
        $mh = curl_multi_init(); $hs = [];
        foreach ($sequence as $name) {
            [$path, $body] = $bodies[$name];
            $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok['admin']]]);
            curl_multi_add_handle($mh, $ch); $hs[$name] = $ch;
            pump($mh, 0.7);
        }
        $waiting = (int) $h->query("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->fetchColumn();
        $h->commit();
        do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.1); } while ($run > 0);
        $codes = array_map(fn ($ch) => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $hs);
        $want = $disp === 'RESTOCK' ? [100.0, 50.0] : ($sequence[0] === 'cancel' ? [100.0, 50.0] : [90.0, 46.0]);
        $winner = array_search(200, $codes, true);
        check("R3 $label, $disp: both requests were waiting on the order lock at once",
            $waiting === 2, "lock waits $waiting");
        check("R3 $label, $disp: first in line wins (200), the other 409; stock " . implode('/', $want) . ', no double credit',
            $winner === $sequence[0] && count(array_filter($codes, fn ($c) => $c === 200)) === 1 && in_array(409, $codes, true)
            && stock('A') === $want[0] && stock('B') === $want[1]
            && cancelledReturnRows($o) + (int) DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE order_id = :o AND type = 'REJECTED_RETURN'", ['o' => $o]) <= 2,
            json_encode($codes) . ' A ' . stock('A') . ' B ' . stock('B'));
    }
}

// ---------------------------------------------------------------- 4. L-02 preconditions
echo "-- L-02 preconditions\n";
seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED'); complete($p);
$ids['T2'] = Uuid::v4();
DB::insert('tenants', ['id' => $ids['T2'], 'name' => 'Synthetic T2', 'slug' => 'p26b-' . substr($ids['T2'], 0, 6), 'state_code' => '27', 'is_active' => 1]);
DB::insert('users', ['id' => $ids['admin2'] = Uuid::v4(), 'tenant_id' => $ids['T2'], 'name' => 'Synthetic admin2', 'email' => 'admin2@synthetic.test', 'role' => 'SUPER_ADMIN',
    'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
$tok['admin2'] = data(must(http('POST', '/auth/login', null, ['identifier' => 'admin2@synthetic.test', 'password' => PW]), 'login admin2'))['accessToken'];
$its = items($o);
$closeAll = ['reason' => 'Synthetic', 'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '10'], ['orderItemId' => $its['B']['id'], 'closeQty' => '4']]];
$before = rowCounts();
$c = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin2'], $closeAll + ['idempotencyKey' => Uuid::v4()]);
$rl = http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin2'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4()]);
check('R4 another tenant\'s admin: close and release -> 404, order still DISPATCHED, no row written', $c['s'] === 404 && $rl['s'] === 404 && status($o) === 'DISPATCHED' && rowCounts() == $before,
    "close {$c['s']}, release {$rl['s']}");
$c = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['se1'], $closeAll + ['idempotencyKey' => Uuid::v4()]);
$rl = http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['se1'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4()]);
check('R4 Sales Executive: close and release -> 403, still DISPATCHED', $c['s'] === 403 && $rl['s'] === 403 && status($o) === 'DISPATCHED', "close {$c['s']}, release {$rl['s']}");
[$o2] = (function () use ($ids, $tok) {
    $x = data(must(http('POST', '/orders', $tok['se1'], ['retailerId' => $ids['R1'], 'items' => [['productId' => $ids['A'], 'quantity' => '1']]]), 'o2'))['id'];
    must(move($x, 'APPROVED'), 'a'); must(move($x, 'PACKED'), 'p');
    return [$x];
})();
$p2 = plan([$o2]); complete($p2);
$rl = http('POST', "/vehicle-plans/$p2/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4()]);
check('R4 release through a plan the order is not on -> 404, still DISPATCHED', $rl['s'] === 404 && status($o) === 'DISPATCHED', "HTTP {$rl['s']}");

seed(); [$o, $p] = dispatched(); deliver($p, $o, 'FULL'); complete($p);
$its = items($o);
$c = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4(), 'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '1']]]);
$rl = http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4()]);
check('R4 fully DELIVERED order: close and release -> 409, still DELIVERED', $c['s'] === 409 && $rl['s'] === 409 && status($o) === 'DELIVERED', "close {$c['s']}, release {$rl['s']}");

seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED'); complete($p);
$its = items($o);
must(http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '10'], ['orderItemId' => $its['B']['id'], 'closeQty' => '4']]]), 'close all');
$c = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'again', 'idempotencyKey' => Uuid::v4(), 'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '1']]]);
$rl = http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4()]);
check('R4 fully closed order: a further close -> 422, release -> 409 (nothing remaining)', $c['s'] === 422 && $rl['s'] === 409
    && (int) DB::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', ['o' => $o]) === 2, "close {$c['s']}, release {$rl['s']}");

seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED'); complete($p);
$rl = http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'redeliver', 'idempotencyKey' => Uuid::v4()]);
check('R4 release with goods still pending return -> 200, OUT_FOR_DELIVERY, stock unchanged 90/46', $rl['s'] === 200 && status($o) === 'OUT_FOR_DELIVERY' && stock('A') === 90.0 && stock('B') === 46.0,
    "HTTP {$rl['s']}");
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$np = http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids['V'], 'driverId' => $ids['drv1.d'], 'godownId' => $ids['G'], 'orderIds' => [$o]]);
check('R4 pending-return restriction kept: re-planning the still-pending goods refused (409), stock 90/46', $np['s'] === 409 && stock('A') === 90.0 && stock('B') === 46.0
    && (int) DB::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE order_id = :o AND vehicle_plan_id <> :p', ['o' => $o, 'p' => $p]) === 0, "HTTP {$np['s']}");

// ---------------------------------------------------------------- 5. injected failure after the status step
echo "-- failure after the internal status step rolls everything back\n";
foreach (['close' => 'BEFORE INSERT ON partial_delivery_closures', 'release' => 'BEFORE UPDATE ON vehicle_plan_orders', 'close, second row' => 'BEFORE INSERT ON partial_delivery_closures'] as $what => $on) {
    seed(); [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED'); complete($p);
    $its = items($o);
    $orderRow = DB::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $o]);
    $before = rowCounts();
    // 'close, second row': the status step AND the first closure row are already written when the second row fails.
    // (Audit writes are deliberately best-effort in P24 — Audit::record() swallows its own failure — so they are not a
    // failure point of the action.)
    $cond = $what === 'close, second row' ? "IF NEW.order_item_id = '{$its['B']['id']}' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'p26 review: injected failure'; END IF"
        : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'p26 review: injected failure'";
    DB::run("CREATE TRIGGER p26_review_fail $on FOR EACH ROW BEGIN $cond; END");
    try {
        $r = $what === 'release'
            ? http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4()])
            : http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4(),
                'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '10'], ['orderItemId' => $its['B']['id'], 'closeQty' => '4']]]);
    } finally {
        DB::run('DROP TRIGGER IF EXISTS p26_review_fail');
    }
    $after = rowCounts();
    $diff = array_keys(array_filter($after, fn ($n, $t) => $n !== ($before[$t] ?? -1), ARRAY_FILTER_USE_BOTH));
    check("R5 $what fails after the status step ($on): 5xx, order row identical (DISPATCHED), every table's row count unchanged",
        $r['s'] >= 500 && DB::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $o]) == $orderRow && $diff === [],
        "HTTP {$r['s']}, status " . status($o) . ', tables changed: ' . implode(',', $diff));
    $r = $what === 'release'
        ? http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4()])
        : http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4(),
            'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '10'], ['orderItemId' => $its['B']['id'], 'closeQty' => '4']]]);
    check("R5 $what then succeeds normally once the fault is gone (one OUT_FOR_DELIVERY history row)", $r['s'] === 200 && status($o) === 'OUT_FOR_DELIVERY'
        && (int) DB::scalar("SELECT COUNT(*) FROM order_status_history WHERE order_id = :o AND to_status = 'OUT_FOR_DELIVERY'", ['o' => $o]) === 1, "HTTP {$r['s']}");
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
