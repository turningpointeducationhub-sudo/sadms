<?php declare(strict_types=1);
/**
 * Handover safeguards (2026-09-29, package P18) — regression tests for the confirmed findings:
 *   OBS-1  Driver must not read unrelated order data (9 read routes; default-deny row scope).
 *   OBS-10 Sales Executive / Retailer may cancel only before dispatch and before any invoice.
 *   OBS-2  A whole-order DELIVERED must not re-credit an order that has item-level deliveries.
 *
 * Real HTTP through test_handover_safeguards_router.php (= public_html/index.php + src/routes.php), real logins,
 * real JWTs, two tenants, synthetic data only. Build the database once:
 *   mysql -uroot -e "CREATE DATABASE sadms_handover_safeguards_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysqldump -uroot --no-data --set-gtid-purged=OFF sadms_order_role_gate_test | mysql -uroot sadms_handover_safeguards_test
 * Run: php test_handover_safeguards.php
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_handover_safeguards_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-handover-safeguards-000000');
require __DIR__ . '/src/autoload.php';

use App\Core\Database as DB;
use App\Support\Uuid;

const PORT = 8996;
const PW = 'Synthetic-Pass-1';
$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
    else { $fail++; echo "FAIL: $label" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}

// ---------------------------------------------------------------- fixture
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
DB::run('SET FOREIGN_KEY_CHECKS=0');
foreach (DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()') as $r) {
    DB::run('DELETE FROM `' . $r['t'] . '`');
}
DB::run('SET FOREIGN_KEY_CHECKS=1');

$ids = [];
function tenant(string $key): string
{
    global $ids; $ids[$key] = Uuid::v4();
    DB::insert('tenants', ['id' => $ids[$key], 'name' => "Synthetic $key", 'slug' => strtolower($key) . '-' . substr($ids[$key], 0, 6), 'state_code' => '27', 'is_active' => 1]);
    $ids["$key.unit"] = Uuid::v4(); $ids["$key.tax"] = Uuid::v4(); $ids["$key.P"] = Uuid::v4(); $ids["$key.V"] = Uuid::v4(); $ids["$key.G"] = Uuid::v4();
    DB::insert('units', ['id' => $ids["$key.unit"], 'tenant_id' => $ids[$key], 'code' => 'BAG', 'name' => 'Bag']);
    DB::insert('tax_rates', ['id' => $ids["$key.tax"], 'tenant_id' => $ids[$key], 'name' => 'GST 0', 'rate' => '0.00']);
    DB::insert('products', ['id' => $ids["$key.P"], 'tenant_id' => $ids[$key], 'sku' => 'P-1', 'name' => 'Synthetic Product', 'unit_id' => $ids["$key.unit"],
        'tax_rate_id' => $ids["$key.tax"], 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'purchase_price' => '90.00',
        'weight_kg' => '1.000', 'min_order_qty' => '1.000', 'stock_qty' => '1000.000', 'is_active' => 1]);
    DB::insert('vehicles', ['id' => $ids["$key.V"], 'tenant_id' => $ids[$key], 'code' => 'V1', 'registration_number' => 'MH00XX' . random_int(1000, 9999), 'max_weight_kg' => '5000', 'is_active' => 1]);
    DB::insert('godowns', ['id' => $ids["$key.G"], 'tenant_id' => $ids[$key], 'code' => 'G1', 'name' => 'Godown', 'is_default' => 1, 'is_active' => 1]);
    return $ids[$key];
}
function user(string $t, string $key, string $role): string
{
    global $ids; $ids[$key] = Uuid::v4();
    DB::insert('users', ['id' => $ids[$key], 'tenant_id' => $ids[$t], 'name' => "Synthetic $key", 'email' => "$key@synthetic.test", 'role' => $role,
        'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
    if ($role === 'SALES_EXECUTIVE') {
        $ids["$key.se"] = Uuid::v4();
        DB::insert('sales_executives', ['id' => $ids["$key.se"], 'tenant_id' => $ids[$t], 'user_id' => $ids[$key], 'employee_code' => strtoupper($key), 'is_active' => 1]);
        foreach (['WEIGHT_KG', 'REVENUE'] as $m) {
            $ids["$key.target.$m"] = Uuid::v4();
            DB::insert('targets', ['id' => $ids["$key.target.$m"], 'tenant_id' => $ids[$t], 'sales_executive_id' => $ids["$key.se"], 'period' => 'MONTHLY', 'metric' => $m,
                'period_start' => date('Y-m-d', strtotime('-10 days')), 'period_end' => date('Y-m-d', strtotime('+10 days')), 'target_value' => '100000', 'achieved_value' => '0']);
        }
    }
    if ($role === 'DRIVER') {
        $ids["$key.d"] = Uuid::v4();
        DB::insert('drivers', ['id' => $ids["$key.d"], 'tenant_id' => $ids[$t], 'user_id' => $ids[$key], 'code' => strtoupper($key), 'name' => "Driver $key", 'phone' => '9' . str_pad((string) random_int(0, 999999999), 9, '0'), 'is_active' => 1]);
    }
    return $ids[$key];
}
function shop(string $t, string $key, string $seKey, ?string $userKey = null): void
{
    global $ids; $ids[$key] = Uuid::v4();
    DB::insert('retailers', ['id' => $ids[$key], 'tenant_id' => $ids[$t], 'code' => $key, 'shop_name' => "Shop $key", 'user_id' => $userKey ? $ids[$userKey] : null,
        'sales_executive_id' => $ids["$seKey.se"], 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => $userKey ? 1 : 0, 'is_active' => 1]);
}
tenant('T'); tenant('T2');
user('T', 'admin', 'SUPER_ADMIN');
foreach (['se1', 'se2', 'seA', 'seB', 'seC'] as $k) { user('T', $k, 'SALES_EXECUTIVE'); }
user('T', 'drv1', 'DRIVER'); user('T', 'drv2', 'DRIVER'); user('T', 'ret1', 'RETAILER');
shop('T', 'R1', 'se1', 'ret1'); shop('T', 'R2', 'se2'); shop('T', 'RA', 'seA'); shop('T', 'RB', 'seB'); shop('T', 'RC', 'seC');
user('T2', 'admin2', 'SUPER_ADMIN'); user('T2', 'se21', 'SALES_EXECUTIVE'); user('T2', 'drv21', 'DRIVER'); shop('T2', 'R21', 'se21');
// One tenant-wide synthetic scheme (Rs 1 per delivered KG); incentives are calculated per executive.
DB::insert('incentive_rules', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'name' => 'Synthetic Rs1/kg', 'period' => 'MONTHLY', 'metric' => 'WEIGHT_KG',
    'basis' => 'PER_KG', 'scope' => 'ALL', 'rate_per_unit' => '1.0000', 'priority' => 1, 'is_active' => 1]);

// ---------------------------------------------------------------- HTTP
$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_handover_safeguards_router.php')),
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
function data(array $r) { return $r['b']['data'] ?? $r['b']; }
$tok = [];
foreach (['admin', 'se1', 'se2', 'seA', 'seB', 'seC', 'drv1', 'drv2', 'ret1', 'admin2', 'se21', 'drv21'] as $k) {
    $r = http('POST', '/auth/login', null, ['identifier' => "$k@synthetic.test", 'password' => PW]);
    $tok[$k] = data($r)['accessToken'] ?? null;
    if (!$tok[$k]) { fwrite(STDERR, "login failed for $k: {$r['s']} {$r['raw']}\n"); exit(1); }
}
function must(array $r, string $what): array { if ($r['s'] >= 300) { fwrite(STDERR, "setup step '$what' failed: {$r['s']} {$r['raw']}\n"); exit(1); } return $r; }
function order(string $who, string $shop, int $qty, string $t = 'T'): string
{
    global $tok, $ids;
    return data(must(http('POST', '/orders', $tok[$who], ['retailerId' => $ids[$shop], 'items' => [['productId' => $ids["$t.P"], 'quantity' => $qty]]]), "order $shop"))['id'];
}
function move(string $who, string $o, string $status, ?string $remarks = null): array
{
    global $tok; return http('POST', "/orders/$o/status", $tok[$who], ['status' => $status, 'remarks' => $remarks]);
}
function toPacked(string $o, string $admin = 'admin'): void { must(move($admin, $o, 'APPROVED'), 'approve'); must(move($admin, $o, 'PACKED'), 'pack'); }
function plan(array $orderIds, string $driverKey, string $t = 'T', string $admin = 'admin'): string
{
    global $tok, $ids, $today;
    $p = data(must(http('POST', '/vehicle-plans', $tok[$admin], ['planDate' => $today, 'vehicleId' => $ids["$t.V"], 'driverId' => $ids["$driverKey.d"],
        'godownId' => $ids["$t.G"], 'orderIds' => $orderIds]), 'plan create'))['id'];
    must(http('POST', "/vehicle-plans/$p/plan", $tok[$admin], []), 'plan');
    must(http('POST', "/vehicle-plans/$p/dispatch", $tok[$admin], []), 'dispatch');
    return $p;
}
function item(string $o): string { return (string) DB::scalar('SELECT id FROM order_items WHERE order_id = :o', ['o' => $o]); }
function deliver(string $plan, string $o, string $delivered, string $rejected = '0', ?string $key = null, string $driver = 'drv1'): array
{
    global $tok;
    $item = ['orderItemId' => item($o), 'deliveredQty' => $delivered, 'rejectedQty' => $rejected];
    if ($rejected !== '0') { $item['reason'] = 'synthetic damaged'; }
    return http('POST', "/driver/vehicle-plans/$plan/orders/$o/delivered", $tok[$driver], ['idempotencyKey' => $key ?? Uuid::v4(), 'items' => [$item],
        'photoExceptionFlag' => true, 'photoExceptionReason' => 'synthetic', 'signatureExceptionFlag' => true, 'signatureExceptionReason' => 'synthetic']);
}
function status(string $o): string { return (string) DB::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $o]); }
function stock(string $t = 'T'): string { global $ids; return (string) DB::scalar('SELECT stock_qty FROM products WHERE id = :p', ['p' => $ids["$t.P"]]); }
function figures(string $se, string $shop, string $o): array
{
    global $ids, $tok, $today;
    $inc = http('GET', "/incentives/calculate?from=$today&to=$today", $tok[$se]);
    preg_match_all('/"amount":\s*([0-9.]+)/', $inc['raw'], $m);
    return [
        'status' => status($o),
        'delivered_qty' => (string) DB::scalar('SELECT COALESCE(SUM(dei.delivered_qty),0) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', ['o' => $o]),
        'target_kg' => (string) DB::scalar('SELECT achieved_value FROM targets WHERE id = :t', ['t' => $ids["$se.target.WEIGHT_KG"]]),
        'target_revenue' => (string) DB::scalar('SELECT achieved_value FROM targets WHERE id = :t', ['t' => $ids["$se.target.REVENUE"]]),
        'shop_outstanding_column' => (string) DB::scalar('SELECT outstanding_amount FROM retailers WHERE id = :r', ['r' => $ids[$shop]]),
        'incentive' => array_sum(array_map('floatval', $m[1])),
    ];
}
function snapshot(string $o): array
{
    global $ids;
    return [status($o), stock(), (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $o]),
        (string) DB::scalar('SELECT COALESCE(SUM(amount),0) FROM payments WHERE order_id = :o AND reversed_at IS NULL', ['o' => $o]),
        (string) DB::scalar('SELECT outstanding_amount FROM retailers WHERE id = (SELECT retailer_id FROM orders WHERE id = :o)', ['o' => $o]),
        (int) DB::scalar('SELECT COUNT(*) FROM order_status_history WHERE order_id = :o', ['o' => $o]),
        (int) DB::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $o])];
}

// ================================================================ OBS-1
echo "== OBS-1 driver authorisation ==\n";
$routes = file_get_contents(__DIR__ . '/src/routes.php');
preg_match_all("#\\\$router->(get|post|patch|delete)\\('([^']+)'[^\\n]*\\['\\*'\\]\\);#", $routes, $wild, PREG_SET_ORDER);
$wildcard = array_map(fn ($m) => strtoupper($m[1]) . ' ' . $m[2], $wild);
$expectedWildcard = ['GET /auth/me', 'POST /auth/logout-all', 'POST /auth/change-password', 'POST /orders', 'POST /orders/{id}/status', 'GET /events'];
// the two notification closures are multi-line; count them separately
$closureWild = preg_match_all("#\\}, \\['\\*'\\]\\);#", $routes);
sort($wildcard); $e = $expectedWildcard; sort($e);
check('route inventory: the only any-signed-in-user routes are auth self-service, notifications, events, order placement and status change (each role-checked in its handler)',
    $wildcard === $e && $closureWild === 2, 'found: ' . implode(', ', $wildcard) . " + $closureWild notification closures");
check('route inventory: public routes are exactly login, refresh, logout',
    preg_match_all("#\\\$router->(get|post)\\('([^']+)', \\[\\\$auth, '[a-zA-Z]+'\\]\\);#", $routes, $pub) === 3);

$O1 = order('se1', 'R1', 5); toPacked($O1);          // on drv1's trip
$O2 = order('se2', 'R2', 5); toPacked($O2);          // unrelated to any driver
$O21 = order('se21', 'R21', 5, 'T2'); toPacked($O21, 'admin2');
$PL1 = plan([$O1], 'drv1');
$PL21 = plan([$O21], 'drv21', 'T2', 'admin2');
must(move('admin', $O2, 'DISPATCHED'), 'dispatch O2');
must(http('POST', "/orders/$O2/payments", $tok['admin'], ['amount' => '100.00', 'method' => 'CASH', 'paidOn' => $today, 'idempotencyKey' => Uuid::v4()]), 'payment O2');

$nine = fn (string $o) => ['GET /orders' => '/orders', "GET /orders/{id}" => "/orders/$o", 'GET /orders/{id}/invoice' => "/orders/$o/invoice",
    'GET invoice.pdf' => "/documents/orders/$o/invoice.pdf", 'GET purchase-order.pdf' => "/documents/orders/$o/purchase-order.pdf",
    'GET challan.pdf' => "/documents/orders/$o/challan.pdf", 'GET /orders/{id}/payments' => "/orders/$o/payments",
    'GET /reports/sales' => '/reports/sales?dimension=retailer', 'GET /reports/dimensions' => '/reports/dimensions'];
foreach (['drv1' => [$O1, 'own-trip order'], 'drv2' => [$O1, "another driver's trip order"], 'drv21' => [$O1, 'cross-tenant order']] as $drv => [$o, $what]) {
    foreach ($nine($o) as $label => $path) {
        $r = http('GET', $path, $tok[$drv]);
        check("$drv → $label ($what) refused", $r['s'] === 403, "HTTP {$r['s']}");
    }
}
foreach ($nine($O2) as $label => $path) {
    $r = http('GET', $path, $tok['drv1']);
    check("drv1 → $label (unrelated order) refused", $r['s'] === 403, "HTTP {$r['s']}");
}
// Legitimate driver workflow is preserved
$r = http('GET', '/driver/vehicle-plans', $tok['drv1']);
check('drv1 My Deliveries lists its own trip', $r['s'] === 200 && str_contains($r['raw'], $PL1), "HTTP {$r['s']}");
$r = http('GET', "/driver/vehicle-plans/$PL1", $tok['drv1']);
check('drv1 opens its own trip', $r['s'] === 200, "HTTP {$r['s']}");
$r = http('GET', "/driver/vehicle-plans/$PL1", $tok['drv2']);
check("drv2 cannot open drv1's trip", in_array($r['s'], [403, 404], true), "HTTP {$r['s']}");
$r = http('GET', "/driver/vehicle-plans/$PL1", $tok['drv21']);
check('cross-tenant driver cannot open the trip', in_array($r['s'], [403, 404], true), "HTTP {$r['s']}");
foreach (['/auth/me', '/notifications'] as $p) {
    $r = http('GET', $p, $tok['drv1']); check("drv1 still reaches $p", $r['s'] === 200, "HTTP {$r['s']}");
}
$r = deliver($PL1, $O1, '5');
check('drv1 records delivery on its own trip (workflow preserved)', $r['s'] === 200 && status($O1) === 'DELIVERED', "HTTP {$r['s']}, status " . status($O1));
$r = http('POST', '/orders', $tok['drv1'], ['retailerId' => $ids['R1'], 'items' => [['productId' => $ids['T.P'], 'quantity' => 1]]]);
check('drv1 still cannot place orders (P16 unchanged)', $r['s'] === 403, "HTTP {$r['s']}");
// Other roles keep access, with their existing scope
foreach ($nine($O2) as $label => $path) {
    $r = http('GET', $path, $tok['admin']); check("admin → $label", $r['s'] === 200, "HTTP {$r['s']}");
}
foreach ($nine($O1) as $label => $path) {
    if (str_contains($label, 'invoice') || str_contains($label, 'payments') || str_contains($label, 'pdf') || str_contains($label, '{id}')) {
        $r = http('GET', $path, $tok['se1']); check("se1 → $label (own order)", $r['s'] === 200, "HTTP {$r['s']}");
        $r = http('GET', $path, $tok['ret1']); check("ret1 → $label (own shop)", $r['s'] === 200, "HTTP {$r['s']}");
    }
}
foreach (["/orders/$O2", "/documents/orders/$O2/invoice.pdf", "/orders/$O2/payments"] as $p) {
    $r = http('GET', $p, $tok['se1']); check("se1 → $p (other executive) hidden", $r['s'] === 404, "HTTP {$r['s']}");
    $r = http('GET', $p, $tok['ret1']); check("ret1 → $p (other shop) hidden", $r['s'] === 404, "HTTP {$r['s']}");
    $r = http('GET', $p, $tok['admin2']); check("other-tenant admin → $p hidden", $r['s'] === 404, "HTTP {$r['s']}");
}
$r = http('GET', '/orders', $tok['se1']); $n = count(data($r) ?? []);
check('se1 list shows only own orders', $r['s'] === 200 && $n === 1, "$n orders");
$r = http('GET', '/reports/sales?dimension=retailer', $tok['se1']);
check('se1 sales report excludes other executive shops', $r['s'] === 200 && !str_contains($r['raw'], 'Shop R2'), "HTTP {$r['s']}");

// ================================================================ OBS-10
echo "\n== OBS-10 cancellation boundary ==\n";
$st = fn () => stock();
$OP = order('se1', 'R1', 1);                                  // PENDING
$r = http('GET', "/orders/$OP", $tok['se1']);
check('se1 buttons on own PENDING order = [CANCELLED] only', (data($r)['allowedTransitions'] ?? null) === ['CANCELLED'], json_encode(data($r)['allowedTransitions'] ?? null));
$r = move('se1', $OP, 'CANCELLED', 'synthetic'); check('se1 cancels own PENDING order', $r['s'] === 200 && status($OP) === 'CANCELLED', "HTTP {$r['s']}");
$OA = order('se1', 'R1', 1); must(move('admin', $OA, 'APPROVED'), 'approve');
$r = move('se1', $OA, 'CANCELLED', 'synthetic'); check('se1 cancels own APPROVED order', $r['s'] === 200, "HTTP {$r['s']}");
$OK = order('ret1', 'R1', 1); toPacked($OK); $s0 = $st();
$r = http('GET', "/orders/$OK", $tok['ret1']);
check('retailer buttons on own PACKED order = [CANCELLED]', (data($r)['allowedTransitions'] ?? null) === ['CANCELLED'], json_encode(data($r)['allowedTransitions'] ?? null));
$r = move('ret1', $OK, 'CANCELLED', 'synthetic'); check('retailer cancels own PACKED order; stock unchanged (never deducted)', $r['s'] === 200 && $st() === $s0, "HTTP {$r['s']}");
$r = move('se2', order('se1', 'R1', 1), 'CANCELLED', 'x'); check('se2 cannot cancel se1 order (ownership kept)', $r['s'] === 404, "HTTP {$r['s']}");

$OD = order('se1', 'R1', 3); toPacked($OD); must(move('admin', $OD, 'DISPATCHED'), 'dispatch');
must(http('POST', "/orders/$OD/payments", $tok['admin'], ['amount' => '50.00', 'method' => 'CASH', 'paidOn' => $today, 'idempotencyKey' => Uuid::v4()]), 'pay OD');
$r = http('GET', "/orders/$OD", $tok['se1']);
check('se1 buttons on own DISPATCHED order = [] (no refused buttons)', (data($r)['allowedTransitions'] ?? null) === [], json_encode(data($r)['allowedTransitions'] ?? null));
$before = snapshot($OD); $r = move('se1', $OD, 'CANCELLED', 'synthetic'); $after = snapshot($OD);
check('se1 CANNOT cancel own DISPATCHED order', $r['s'] === 403, "HTTP {$r['s']} " . ($r['b']['error']['message'] ?? ''));
check('…and status, stock, invoice, payments, balance, history, stock movements are unchanged', $before === $after, json_encode($after));
must(move('admin', $OD, 'OUT_FOR_DELIVERY'), 'ofd');
$before = snapshot($OD); $r = move('se1', $OD, 'CANCELLED', 'synthetic'); $after = snapshot($OD);
check('se1 CANNOT cancel own OUT_FOR_DELIVERY order; nothing changed', $r['s'] === 403 && $before === $after, "HTTP {$r['s']}");
$OR = order('ret1', 'R1', 2); toPacked($OR); must(move('admin', $OR, 'DISPATCHED'), 'dispatch'); must(move('admin', $OR, 'OUT_FOR_DELIVERY'), 'ofd');
$before = snapshot($OR); $r = move('ret1', $OR, 'CANCELLED', 'synthetic'); $after = snapshot($OR);
check('retailer CANNOT cancel own OUT_FOR_DELIVERY order; nothing changed', $r['s'] === 403 && $before === $after, "HTTP {$r['s']}");
// Invoice boundary independent of status (synthetic anomaly: a PACKED order that already has an invoice row)
$OI = order('se1', 'R1', 1); toPacked($OI);
DB::insert('invoices', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'order_id' => $OI, 'retailer_id' => $ids['R1'], 'invoice_number' => 'INV/SYN/00001',
    'is_inter_state' => 0, 'place_of_supply' => '27', 'subtotal' => '100.00', 'discount_amount' => '0.00', 'taxable_amount' => '100.00', 'cgst_amount' => '0.00',
    'sgst_amount' => '0.00', 'igst_amount' => '0.00', 'cess_amount' => '0.00', 'round_off' => '0.00', 'total_amount' => '100.00']);
$r = http('GET', "/orders/$OI", $tok['se1']);
check('se1 buttons on a PACKED order that has an invoice = []', (data($r)['allowedTransitions'] ?? null) === [], json_encode(data($r)['allowedTransitions'] ?? null));
$before = snapshot($OI); $r = move('se1', $OI, 'CANCELLED', 'synthetic'); $after = snapshot($OI);
check('se1 CANNOT cancel an invoiced order even before dispatch; nothing changed', $r['s'] === 403 && $before === $after, "HTTP {$r['s']}");
// Pending order that already has an invoice row (synthetic anomaly; production had none on 2026-09-29): no Cancel, no Approved
$OPI = order('se1', 'R1', 1);
DB::insert('invoices', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'order_id' => $OPI, 'retailer_id' => $ids['R1'], 'invoice_number' => 'INV/SYN/00002',
    'is_inter_state' => 0, 'place_of_supply' => '27', 'subtotal' => '100.00', 'discount_amount' => '0.00', 'taxable_amount' => '100.00', 'cgst_amount' => '0.00',
    'sgst_amount' => '0.00', 'igst_amount' => '0.00', 'cess_amount' => '0.00', 'round_off' => '0.00', 'total_amount' => '100.00']);
$r = http('GET', "/orders/$OPI", $tok['se1']);
check('S2x se1 buttons on a PENDING order that has an invoice = [] (no Cancel, no Approved)', (data($r)['allowedTransitions'] ?? null) === [], json_encode(data($r)['allowedTransitions'] ?? null));
$before = snapshot($OPI); $r = move('se1', $OPI, 'CANCELLED', 'synthetic'); $after = snapshot($OPI);
check('S2x se1 CANNOT cancel a PENDING order that has an invoice; nothing changed', $r['s'] === 403 && $before === $after, "HTTP {$r['s']}");
$r = move('se1', $OPI, 'APPROVED'); check('S2x se1 cannot approve (server refuses)', $r['s'] === 403 && status($OPI) === 'PENDING', "HTTP {$r['s']}");
// Office workflow unchanged (reported, not redesigned)
$r = http('GET', "/orders/$OD", $tok['admin']);
check('admin buttons on OUT_FOR_DELIVERY order unchanged = [DELIVERED, CANCELLED]', (data($r)['allowedTransitions'] ?? null) === ['DELIVERED', 'CANCELLED'], json_encode(data($r)['allowedTransitions'] ?? null));
must(http('POST', '/payments/' . DB::scalar('SELECT id FROM payments WHERE order_id = :o', ['o' => $OD]) . '/reverse', $tok['admin'], ['reason' => 'synthetic']), 'reverse');
$s0 = $st(); $r = move('admin', $OD, 'CANCELLED', 'synthetic office cancel');
check('admin can still cancel an OUT_FOR_DELIVERY order (existing office workflow; stock restored)', $r['s'] === 200 && (float) $st() === (float) $s0 + 3, "HTTP {$r['s']}, stock $s0 -> " . $st());

// ================================================================ OBS-2
echo "\n== OBS-2 partial delivery completion paths ==\n";
// Scenario A: partial, then the remainder on the same trip
$OAx = order('seA', 'RA', 10); toPacked($OAx); $PA = plan([$OAx], 'drv1');
$f0 = figures('seA', 'RA', $OAx);
$k1 = Uuid::v4(); $r = deliver($PA, $OAx, '6', '0', $k1); $f1 = figures('seA', 'RA', $OAx);
check('A1 driver delivers 6 of 10 → Out for Delivery; kg 6, revenue 600, shop column 600, incentive 0', $r['s'] === 200 && $f1['status'] === 'OUT_FOR_DELIVERY'
    && (float) $f1['target_kg'] === 6.0 && (float) $f1['target_revenue'] === 600.0 && (float) $f1['shop_outstanding_column'] === 600.0 && $f1['incentive'] == 0, json_encode($f1));
$r = http('GET', "/orders/$OAx", $tok['admin']);
check('A2 admin is no longer offered Delivered for the partially delivered order', !in_array('DELIVERED', data($r)['allowedTransitions'] ?? [], true), json_encode(data($r)['allowedTransitions'] ?? null));
$r = move('admin', $OAx, 'DELIVERED', 'manual'); $f2 = figures('seA', 'RA', $OAx);
check('A3 manual Delivered refused (409) and figures unchanged', $r['s'] === 409 && $f2 === $f1, "HTTP {$r['s']} " . json_encode($f2));
$r = http('POST', "/driver/vehicle-plans/$PA/orders/$OAx/delivered", $tok['drv1'], ['idempotencyKey' => Uuid::v4(),
    'photoExceptionFlag' => true, 'photoExceptionReason' => 's', 'signatureExceptionFlag' => true, 'signatureExceptionReason' => 's']);
$f3 = figures('seA', 'RA', $OAx);
check("A4 driver's whole-order delivery request (API, no items) refused and figures unchanged", $r['s'] === 409 && $f3 === $f1, "HTTP {$r['s']} " . json_encode($f3));
$r = deliver($PA, $OAx, '6', '0', $k1); $f4 = figures('seA', 'RA', $OAx);
check('A5 replay of the first attempt (same key) changes nothing', $r['s'] === 200 && $f4 === $f1, "HTTP {$r['s']}");
$r = deliver($PA, $OAx, '4'); $f5 = figures('seA', 'RA', $OAx);
check('A6 driver delivers the remaining 4 on the same trip → Delivered; kg 10, revenue 1000, shop column 1000, incentive 10', $r['s'] === 200 && $f5['status'] === 'DELIVERED'
    && (float) $f5['target_kg'] === 10.0 && (float) $f5['target_revenue'] === 1000.0 && (float) $f5['shop_outstanding_column'] === 1000.0 && abs($f5['incentive'] - 10) < 0.001, json_encode($f5));
$r = deliver($PA, $OAx, '1'); $f6 = figures('seA', 'RA', $OAx);
check('A7 a further delivery attempt after completion changes nothing', $f6 === $f5, "HTTP {$r['s']}");
$r = move('admin', $OAx, 'DELIVERED'); check('A8 repeated manual Delivered on a Delivered order refused', $r['s'] >= 400 && figures('seA', 'RA', $OAx) === $f5, "HTTP {$r['s']}");

// Scenario B: partial with rejection, trip completed, rejected goods returned, remainder closed
$OB = order('seB', 'RB', 10); toPacked($OB); $PB = plan([$OB], 'drv1');
$r = deliver($PB, $OB, '6', '4'); $fb1 = figures('seB', 'RB', $OB);
check('B1 6 delivered + 4 rejected → Out for Delivery; kg 6, revenue 600', $r['s'] === 200 && $fb1['status'] === 'OUT_FOR_DELIVERY' && (float) $fb1['target_kg'] === 6.0, json_encode($fb1));
must(http('POST', "/vehicle-plans/$PB/complete", $tok['admin'], ['acknowledged' => true, 'completionNotes' => 'synthetic: remainder unresolved']), 'complete B');
$dei = (string) DB::scalar('SELECT dei.id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o AND dei.rejected_qty > 0', ['o' => $OB]);
$s0 = stock();
$r = http('POST', "/orders/$OB/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['deliveryEventItemId' => $dei, 'returnQty' => '4', 'disposition' => 'RESTOCK']]]);
check('B2 receive rejected return 4 RESTOCK → stock +4, no financial change', $r['s'] === 200 && (float) stock() === (float) $s0 + 4 && figures('seB', 'RB', $OB) === $fb1, "HTTP {$r['s']} " . substr($r['raw'], 0, 160));
$r = http('POST', "/orders/$OB/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => item($OB), 'closeQty' => '4']]]);
$fb2 = figures('seB', 'RB', $OB);
check('B3 close remaining 4 → order stays Out for Delivery; figures unchanged', $r['s'] === 200 && $fb2 === $fb1, "HTTP {$r['s']} " . json_encode($fb2));
$r = move('admin', $OB, 'DELIVERED'); $fb3 = figures('seB', 'RB', $OB);
check('B4 manual Delivered after closure refused; kg 6, revenue 600, shop column 600, incentive 0 (order never Delivered — policy gap)', $r['s'] === 409 && $fb3 === $fb1, "HTTP {$r['s']} " . json_encode($fb3));

// Scenario C: partial, trip completed, remainder released and delivered on a new trip
$OC = order('seC', 'RC', 10); toPacked($OC); $PC = plan([$OC], 'drv1');
$r = deliver($PC, $OC, '6'); must(http('POST', "/vehicle-plans/$PC/complete", $tok['admin'], ['acknowledged' => true, 'completionNotes' => 'synthetic: remainder unresolved']), 'complete C');
$s0 = stock();
// P28b (owner decision D2): the 4 never-attempted units were recorded as expected back at completion; they are received
// at the godown before re-planning (+4), and the new trip takes them out again (−4) — stock ends where it was.
$tre = (string) DB::scalar('SELECT id FROM trip_return_expectations WHERE order_id = :o', ['o' => $OC]);
$r = http('POST', "/orders/$OC/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'synthetic: back at the godown', 'idempotencyKey' => Uuid::v4(),
    'items' => [['tripReturnExpectationId' => $tre, 'returnQty' => '4', 'disposition' => 'RESTOCK']]]);
check('C0 the 4 never-attempted units are received before re-planning (stock +4)', $r['s'] === 200 && (float) stock() === (float) $s0 + 4, "HTTP {$r['s']} " . substr($r['raw'], 0, 160));
$r = http('POST', "/vehicle-plans/$PC/orders/$OC/release-for-replan", $tok['admin'], ['reason' => 'synthetic', 'idempotencyKey' => Uuid::v4()]);
check('C1 release remaining 4 for re-planning', $r['s'] === 200, "HTTP {$r['s']} " . substr($r['raw'], 0, 160));
$PC2 = plan([$OC], 'drv2');
check('C2 re-plan dispatch takes the received 4 out again once (stock back to its value before the receipt) and raises no second invoice', stock() === $s0
    && (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $OC]) === 1, 'stock ' . stock());
$r = deliver($PC2, $OC, '4', '0', null, 'drv2'); $fc = figures('seC', 'RC', $OC);
check('C3 remainder delivered on the new trip → Delivered; kg 10, revenue 1000, incentive 10', $r['s'] === 200 && $fc['status'] === 'DELIVERED'
    && (float) $fc['target_kg'] === 10.0 && (float) $fc['target_revenue'] === 1000.0 && abs($fc['incentive'] - 10) < 0.001, json_encode($fc));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
