<?php declare(strict_types=1);
/**
 * P26 (2026-10-12) — stock / delivery regression tests for three findings of the business-rules guide:
 *   G2   Cancelling a dispatched order credits the full ordered quantity back; a later "Receive Rejected Return" for
 *        the same goods must be refused (retry, partial quantity, write-off and a simultaneous request included).
 *   S5   A stock movement's type must agree with the sign of its quantity: Damage/loss never raises stock.
 *   L-02 After a first-trip "Cancel Delivery" (attempt only — the order stays DISPATCHED, not cancelled) the office
 *        can close the remaining quantity or release the order for re-planning once the trip is completed.
 *
 * Real HTTP through test_stock_delivery_remediation_router.php (= public_html/index.php + src/routes.php), real logins,
 * synthetic data only. Build the database once (structure only):
 *   mysql -uroot -e "CREATE DATABASE sadms_p26_stock_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysqldump -uroot --no-data <any SADMS test database> | mysql -uroot sadms_p26_stock_test
 * Run: php test_stock_delivery_remediation.php
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_p26_stock_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-p26-stock-delivery-00000000');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Database as DB;
use App\Support\Uuid;

const PORT = 8992;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

// ---------------------------------------------------------------- HTTP
$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_stock_delivery_remediation_router.php')),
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

// ================================================================ G2
echo "-- G2: cancellation then restock must not return the same stock twice\n";
seed();
[$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
// P28b: the office can no longer cancel while the goods are on the trip (they must be received instead).
check('G2/P28b cancelling while the goods are on the trip is refused, stock unchanged (90/46)', move($o, 'CANCELLED')['s'] === 409 && stock('A') === 90.0 && stock('B') === 46.0);
// The rest of G2 is about an order that WAS cancelled (as could happen before P28b): created through the real
// transition() with the P28b fixture helper, exactly as the pre-P28b route did.
\App\Core\Auth::set(['id' => $ids['admin'], 'tenant_id' => $ids['T'], 'role' => 'SUPER_ADMIN']);
p28bPreGoLiveCancel($o, 'Synthetic');
check('G2 a pre-P28b cancellation after first-trip Cancel Delivery restored the full ordered stock once (100/50)', status($o) === 'CANCELLED' && stock('A') === 100.0 && stock('B') === 50.0);
$key = Uuid::v4();
$r = returnAll($o, 'RESTOCK', $key);
check('G2 RESTOCK on the cancelled order -> 409, stock still 100/50', $r['s'] === 409 && stock('A') === 100.0 && stock('B') === 50.0, "HTTP {$r['s']}, A " . stock('A'));
check('G2 message tells the office what to do instead', str_contains((string) ($r['b']['error']['message'] ?? ''), 'stock adjustment'));
check('G2 retry with the same key -> 409, still 100', returnAll($o, 'RESTOCK', $key)['s'] === 409 && stock('A') === 100.0);
check('G2 partial-quantity RESTOCK -> 409', returnAll($o, 'RESTOCK', null, 0.5)['s'] === 409 && stock('A') === 100.0);
check('G2 WRITTEN_OFF on the cancelled order -> refused (P28c: 422, direct write-off no longer accepted), no return rows', returnAll($o, 'WRITTEN_OFF')['s'] === 422
    && (int) DB::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE order_id = :o', ['o' => $o]) === 0);
$types = array_column(DB::select('SELECT type FROM stock_movements WHERE order_id = :o', ['o' => $o]), 'type');
sort($types);
check('G2 ledger for the order: SALE x2 and RETURN x2 only', $types === ['RETURN', 'RETURN', 'SALE', 'SALE'], json_encode($types));

seed();
[$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
$key = Uuid::v4();
$r = returnAll($o, 'RESTOCK', $key);
check('G2 adjacent: restock while still DISPATCHED works once (90 -> 100)', $r['s'] === 200 && stock('A') === 100.0);
check('G2 adjacent: cancelling after that return stays refused (existing guard, 409)', move($o, 'CANCELLED')['s'] === 409 && stock('A') === 100.0);
check('G2 adjacent: a retry of that earlier return replays cleanly (200), no second restock', returnAll($o, 'RESTOCK', $key)['s'] === 200 && stock('A') === 100.0);

$bad = [];
for ($i = 1; $i <= 4; $i++) {
    seed();
    [$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
    $items = [];
    foreach (DB::select('SELECT dei.id, dei.rejected_qty FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', ['o' => $o]) as $ei) {
        $items[] = ['deliveryEventItemId' => $ei['id'], 'returnQty' => (string) (float) $ei['rejected_qty'], 'disposition' => 'RESTOCK'];
    }
    $mh = curl_multi_init(); $hs = [];
    foreach ([["/orders/$o/status", ['status' => 'CANCELLED', 'remarks' => 'race']],
              ["/orders/$o/delivery-reconciliation/returns", ['reason' => 'race', 'idempotencyKey' => Uuid::v4(), 'items' => $items]]] as $j => [$path, $body]) {
        $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok['admin']]]);
        curl_multi_add_handle($mh, $ch); $hs[$j] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run > 0);
    $codes = array_map(fn ($ch) => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $hs);
    $wins = count(array_filter($codes, fn ($c) => $c === 200));
    if ($wins !== 1 || stock('A') !== 100.0 || stock('B') !== 50.0) { $bad[] = "round $i " . json_encode($codes) . ' A ' . stock('A'); }
}
check('G2 simultaneous cancel + restock (4 rounds): exactly one wins, stock 100/50', $bad === [], implode('; ', $bad));

seed();
[$o, $p] = dispatched(); deliver($p, $o, 'PARTIAL', ['A' => 6, 'B' => 4], 'CUSTOMER_REFUSED');
check('G2 adjacent: restock after a partial delivery unaffected (90 -> 94)', returnAll($o, 'RESTOCK')['s'] === 200 && stock('A') === 94.0);

// ================================================================ S5
echo "-- S5: movement type agrees with the sign of the quantity\n";
seed();
$adj = fn (string $type, $q) => http('POST', "/products/{$ids['A']}/stock", $tok['admin'], ['type' => $type, 'quantity' => $q, 'remarks' => 'Synthetic']);
$r = $adj('DAMAGE', 5);
check('S5 DAMAGE +5 -> 422 on the quantity field, stock unchanged', $r['s'] === 422 && isset($r['b']['error']['details']['quantity']) && stock('A') === 100.0, "HTTP {$r['s']}");
check('S5 DAMAGE -5 removes 5 (100 -> 95)', $adj('DAMAGE', -5)['s'] === 200 && stock('A') === 95.0);
check('S5 PURCHASE -5 -> 422', $adj('PURCHASE', -5)['s'] === 422 && stock('A') === 95.0);
check('S5 PURCHASE +10 adds 10 (95 -> 105)', $adj('PURCHASE', 10)['s'] === 200 && stock('A') === 105.0);
check('S5 RETURN -1 -> 422', $adj('RETURN', -1)['s'] === 422 && stock('A') === 105.0);
check('S5 RETURN +1 adds 1', $adj('RETURN', 1)['s'] === 200 && stock('A') === 106.0);
check('S5 ADJUSTMENT -3 then +2 both accepted (106 -> 105)', $adj('ADJUSTMENT', -3)['s'] === 200 && $adj('ADJUSTMENT', 2)['s'] === 200 && stock('A') === 105.0);
check('S5 zero quantity -> 422 for every type', $adj('ADJUSTMENT', 0)['s'] === 422 && $adj('DAMAGE', 0)['s'] === 422);
check('S5 existing rule kept: damage below zero -> 422', $adj('DAMAGE', -500)['s'] === 422 && stock('A') === 105.0);
$wrong = DB::scalar("SELECT COUNT(*) FROM stock_movements WHERE product_id = :p AND ((type = 'DAMAGE' AND quantity > 0) OR (type IN ('PURCHASE','RETURN') AND quantity < 0))", ['p' => $ids['A']]);
check('S5 ledger has no movement whose type contradicts its sign', (int) $wrong === 0, "rows $wrong");

// ================================================================ L-02
echo "-- L-02: office follow-up after a first-trip Cancel Delivery\n";
seed();
[$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
check('L-02 Cancel Delivery itself: order stays DISPATCHED, no stock change, no payment', status($o) === 'DISPATCHED' && stock('A') === 90.0
    && (int) DB::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $o]) === 0);
$its = items($o);
$closeAll = ['reason' => 'Synthetic: not wanted', 'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '10'], ['orderItemId' => $its['B']['id'], 'closeQty' => '4']]];
$r = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], $closeAll + ['idempotencyKey' => Uuid::v4()]);
check('L-02 close refused while the trip is still running (409), status unchanged', $r['s'] === 409 && status($o) === 'DISPATCHED', "HTTP {$r['s']}");
complete($p);
$bad = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => $its['A']['id'], 'closeQty' => '11']]]);
check('L-02 a refused closure rolls back the status step too (still DISPATCHED)', $bad['s'] >= 400 && status($o) === 'DISPATCHED', "HTTP {$bad['s']}, " . status($o));
$key = Uuid::v4();
$r = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], $closeAll + ['idempotencyKey' => $key]);
check('L-02 after Complete Plan: close accepted, order OUT_FOR_DELIVERY (not CANCELLED)', $r['s'] === 200 && status($o) === 'OUT_FOR_DELIVERY', "HTTP {$r['s']}");
$r2 = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], $closeAll + ['idempotencyKey' => $key]);
check('L-02 close replay: no second closure, one status-history row', $r2['s'] === 200
    && (int) DB::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', ['o' => $o]) === 2
    && (int) DB::scalar("SELECT COUNT(*) FROM order_status_history WHERE order_id = :o AND to_status = 'OUT_FOR_DELIVERY'", ['o' => $o]) === 1);
check('L-02 no stock, invoice or payment change from the close', stock('A') === 90.0 && (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $o]) === 1
    && (int) DB::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $o]) === 0);
$cn = http('POST', "/orders/$o/credit-notes", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => $its['A']['id'], 'quantity' => '10'], ['orderItemId' => $its['B']['id'], 'quantity' => '4']]]);
check('L-02 full credit note then possible -> CREDITED', $cn['s'] < 300 && DB::scalar('SELECT payment_status FROM orders WHERE id = :o', ['o' => $o]) === 'CREDITED', "HTTP {$cn['s']}");
check('L-02 goods restocked once (90 -> 100)', returnAll($o, 'RESTOCK')['s'] === 200 && stock('A') === 100.0 && stock('B') === 50.0);

seed();
[$o, $p] = dispatched(); deliver($p, $o, 'CANCELLED');
$r = http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'Synthetic', 'idempotencyKey' => Uuid::v4()]);
check('L-02 release refused while the trip is still running (409)', $r['s'] === 409 && status($o) === 'DISPATCHED');
complete($p);
returnAll($o, 'RESTOCK');
$r = http('POST', "/vehicle-plans/$p/orders/$o/release-for-replan", $tok['admin'], ['reason' => 'Synthetic: redeliver', 'idempotencyKey' => Uuid::v4()]);
check('L-02 after Complete Plan: release accepted, order OUT_FOR_DELIVERY', $r['s'] === 200 && status($o) === 'OUT_FOR_DELIVERY', "HTTP {$r['s']}");
$p2 = plan([$o]);
$afterRedispatch = stock('A');
deliver($p2, $o, 'FULL');
check('L-02 re-planned trip takes the restocked goods once (100 -> 90) and full delivery -> DELIVERED', $afterRedispatch === 90.0 && stock('A') === 90.0 && status($o) === 'DELIVERED',
    "after redispatch $afterRedispatch, final " . stock('A') . ', ' . status($o));

seed();
$o = data(must(http('POST', '/orders', $tok['se1'], ['retailerId' => $ids['R1'], 'items' => [['productId' => $ids['A'], 'quantity' => '10']]]), 'order'))['id'];
must(move($o, 'APPROVED'), 'a'); must(move($o, 'PACKED'), 'p'); $p = plan([$o]); complete($p);
$r = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => items($o)['A']['id'], 'closeQty' => '10']]]);
// P28b: a trip completed under P28b records the never-attempted 10 as an expected return, so the office can now close
// (or release) the order — the goods stay receivable.
check('L-02/P28b: a DISPATCHED order never attempted on a P28b-completed trip CAN now be closed (200, OUT_FOR_DELIVERY)', $r['s'] === 200 && status($o) === 'OUT_FOR_DELIVERY');
// P28b: for a trip completed BEFORE P28b (no expected-return record) the office's manual "Out for Delivery" is now refused
// (the trip is over — OrderService::tripStatusRefusal), so Close / Release start from DISPATCHED for it as well. Neither
// changes stock: Close records a shortfall, Release re-plans the goods (legacy carry-over, no deduction on re-dispatch).
seed();
$o = data(must(http('POST', '/orders', $tok['se1'], ['retailerId' => $ids['R1'], 'items' => [['productId' => $ids['A'], 'quantity' => '10']]]), 'order'))['id'];
must(move($o, 'APPROVED'), 'a'); must(move($o, 'PACKED'), 'p'); $p = plan([$o]); complete($p);
p28bMarkCompletedBeforeGoLive($p);
$stockBefore = stock('A');
check('L-02/P28b pre-P28b trip: manual Out for Delivery refused (409), order stays DISPATCHED', move($o, 'OUT_FOR_DELIVERY')['s'] === 409 && status($o) === 'DISPATCHED');
$r = http('POST', "/orders/$o/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'x', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => items($o)['A']['id'], 'closeQty' => '10']]]);
check('L-02/P28b pre-P28b trip: Close Remaining starts from DISPATCHED (200), stock unchanged (no receipt path)', $r['s'] === 200 && status($o) === 'OUT_FOR_DELIVERY' && stock('A') === $stockBefore);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
