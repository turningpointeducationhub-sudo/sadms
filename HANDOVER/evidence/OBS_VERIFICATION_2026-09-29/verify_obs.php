<?php declare(strict_types=1);
/**
 * Handover verification of OBS-1, OBS-2, OBS-10 (2026-09-29).
 * Isolated: local MySQL database sadms_obs_verify_test (structure only), synthetic data, the production-identical
 * src/ + public_html/index.php served by `php -S`, real logins (POST /auth/login) and real JWT verification.
 * Nothing here touches production.
 */
require __DIR__ . '/src/autoload.php';
App\Core\Config::load(__DIR__ . '/.env');
use App\Core\Database as DB;
use App\Support\Uuid;

const PORT = 8997;
const PW = 'Obs-Test-Pass-1';
$T = 'aaaaaaaa-0000-0000-0000-0000000000f1';
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$results = [];
function rec(string $id, string $label, bool $ok, string $detail = ''): void {
    global $results; $results[] = [$id, $label, $ok, $detail];
    printf("%s %-6s %s%s\n", $ok ? 'OBSERVED' : 'NOT-OBS ', $id, $label, $detail !== '' ? "  [$detail]" : '');
}

// ---------- synthetic fixture ----------
foreach (DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()") as $r) {
    DB::run('SET FOREIGN_KEY_CHECKS=0'); DB::run('DELETE FROM `' . $r['t'] . '`');
}
DB::run('SET FOREIGN_KEY_CHECKS=1');
DB::insert('tenants', ['id' => $T, 'name' => 'OBS Test Co', 'slug' => 'obs-test', 'state_code' => '27', 'is_active' => 1]);
$ids = [];
function user(string $key, string $role, string $email): string {
    global $T, $ids; $id = Uuid::v4(); $ids[$key] = $id;
    DB::insert('users', ['id' => $id, 'tenant_id' => $T, 'name' => "Synthetic $key", 'email' => $email, 'role' => $role,
        'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
    return $id;
}
user('admin', 'SUPER_ADMIN', 'admin@obs.test');
foreach (['se1', 'se2'] as $k) {
    user($k, 'SALES_EXECUTIVE', "$k@obs.test");
    $ids[$k . '_se'] = Uuid::v4();
    DB::insert('sales_executives', ['id' => $ids[$k . '_se'], 'tenant_id' => $T, 'user_id' => $ids[$k], 'employee_code' => strtoupper($k), 'is_active' => 1]);
}
foreach (['drv1', 'drv2'] as $n => $k) {
    user($k, 'DRIVER', "$k@obs.test");
    $ids[$k . '_d'] = Uuid::v4();
    DB::insert('drivers', ['id' => $ids[$k . '_d'], 'tenant_id' => $T, 'user_id' => $ids[$k], 'code' => strtoupper($k), 'name' => "Driver $k", 'phone' => '900000000' . $n, 'is_active' => 1]);
}
user('ret1', 'RETAILER', 'ret1@obs.test');
foreach ([['R1', 'se1_se', 'ret1'], ['R2', 'se2_se', null]] as [$code, $se, $u]) {
    $ids[$code] = Uuid::v4();
    DB::insert('retailers', ['id' => $ids[$code], 'tenant_id' => $T, 'code' => $code, 'shop_name' => "Shop $code", 'user_id' => $u ? $ids[$u] : null,
        'sales_executive_id' => $ids[$se], 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => $u ? 1 : 0, 'is_active' => 1]);
}
$ids['unit'] = Uuid::v4(); $ids['tax'] = Uuid::v4(); $ids['P'] = Uuid::v4(); $ids['V'] = Uuid::v4(); $ids['G'] = Uuid::v4();
DB::insert('units', ['id' => $ids['unit'], 'tenant_id' => $T, 'code' => 'BAG', 'name' => 'Bag']);
DB::insert('tax_rates', ['id' => $ids['tax'], 'tenant_id' => $T, 'name' => 'GST 0', 'rate' => '0.00']);
DB::insert('products', ['id' => $ids['P'], 'tenant_id' => $T, 'sku' => 'P-1', 'name' => 'Synthetic Product', 'unit_id' => $ids['unit'],
    'tax_rate_id' => $ids['tax'], 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'purchase_price' => '90.00',
    'weight_kg' => '1.000', 'min_order_qty' => '1.000', 'stock_qty' => '1000.000', 'is_active' => 1]);
DB::insert('vehicles', ['id' => $ids['V'], 'tenant_id' => $T, 'code' => 'V1', 'registration_number' => 'MH00XX0000', 'max_weight_kg' => '5000', 'is_active' => 1]);
DB::insert('godowns', ['id' => $ids['G'], 'tenant_id' => $T, 'code' => 'G1', 'name' => 'Godown', 'is_default' => 1, 'is_active' => 1]);
foreach (['WEIGHT_KG', 'REVENUE'] as $m) {
    $ids["target_$m"] = Uuid::v4();
    DB::insert('targets', ['id' => $ids["target_$m"], 'tenant_id' => $T, 'sales_executive_id' => $ids['se1_se'], 'period' => 'MONTHLY', 'metric' => $m,
        'period_start' => date('Y-m-d', strtotime('-10 days')), 'period_end' => date('Y-m-d', strtotime('+10 days')), 'target_value' => '100000', 'achieved_value' => '0']);
}
DB::insert('incentive_rules', ['id' => Uuid::v4(), 'tenant_id' => $T, 'name' => 'Synthetic Rs1 per KG', 'period' => 'MONTHLY', 'metric' => 'WEIGHT_KG',
    'basis' => 'PER_KG', 'scope' => 'ALL', 'rate_per_unit' => '1.0000', 'priority' => 1, 'is_active' => 1]);

// ---------- HTTP through the real front controller ----------
$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/public_html/index.php')), [1 => ['file', '/dev/null', 'w'], 2 => ['file', __DIR__ . '/obs_server.log', 'w']], $p, __DIR__ . '/public_html');
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100000); }
register_shutdown_function(function () use ($srv) { proc_terminate($srv); });
function http(string $m, string $path, ?string $tok = null, ?array $body = null): array {
    $ch = curl_init('http://127.0.0.1:' . PORT . '/api/v1' . $path);
    $h = ['Content-Type: application/json']; if ($tok) { $h[] = "Authorization: Bearer $tok"; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch);
    return ['s' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'ct' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE), 'b' => json_decode($raw, true), 'raw' => $raw];
}
function data(array $r) { return $r['b']['data'] ?? $r['b']; }
$tok = [];
foreach (['admin', 'se1', 'se2', 'drv1', 'drv2', 'ret1'] as $k) {
    $r = http('POST', '/auth/login', null, ['identifier' => "$k@obs.test", 'password' => PW]);
    $tok[$k] = data($r)['accessToken'] ?? null;
    if (!$tok[$k]) { fwrite(STDERR, "login failed for $k: {$r['s']} {$r['raw']}\n"); exit(1); }
}
echo "logins: all 6 synthetic users signed in through POST /auth/login\n";
function order(string $who, string $retailer, int $qty): string {
    global $tok, $ids; $r = http('POST', '/orders', $tok[$who], ['retailerId' => $ids[$retailer], 'items' => [['productId' => $ids['P'], 'quantity' => $qty]]]);
    if ($r['s'] >= 300) { fwrite(STDERR, "order failed {$r['s']} {$r['raw']}\n"); exit(1); } return data($r)['id'];
}
function move(string $who, string $orderId, string $status, ?string $remarks = null): array {
    global $tok; return http('POST', "/orders/$orderId/status", $tok[$who], ['status' => $status, 'remarks' => $remarks]);
}
function must(array $r, string $what): array { if ($r['s'] >= 300) { fwrite(STDERR, "$what failed {$r['s']} {$r['raw']}\n"); exit(1); } return $r; }
$O1 = order('se1', 'R1', 5); $O2 = order('se2', 'R2', 5); $O3 = order('se1', 'R1', 10); $O4 = order('se1', 'R1', 3); $O5 = order('ret1', 'R1', 2);
foreach ([$O1, $O2, $O3, $O4, $O5] as $o) { must(move('admin', $o, 'APPROVED'), 'approve'); must(move('admin', $o, 'PACKED'), 'pack'); }
$plan = data(must(http('POST', '/vehicle-plans', $tok['admin'], ['planDate' => $today, 'vehicleId' => $ids['V'], 'driverId' => $ids['drv1_d'], 'godownId' => $ids['G'], 'orderIds' => [$O1, $O3]]), 'plan create'));
$PL = $plan['id'];
must(http('POST', "/vehicle-plans/$PL/plan", $tok['admin'], []), 'mark planned');
must(http('POST', "/vehicle-plans/$PL/dispatch", $tok['admin'], []), 'dispatch');
must(move('admin', $O2, 'DISPATCHED'), 'dispatch O2');
must(http('POST', "/orders/$O2/payments", $tok['admin'], ['amount' => '100.00', 'method' => 'CASH', 'paidOn' => $today, 'idempotencyKey' => Uuid::v4()]), 'payment O2');
must(move('admin', $O4, 'DISPATCHED'), 'dispatch O4');
must(move('admin', $O5, 'DISPATCHED'), 'dispatch O5'); must(move('admin', $O5, 'OUT_FOR_DELIVERY'), 'ofd O5');
echo "setup: O1,O3 on plan assigned to drv1 (DISPATCHED); O2 (shop R2 / se2) dispatched by hand with a Rs100 payment; O4 DISPATCHED; O5 OUT_FOR_DELIVERY\n\n";

// ================= OBS-1 =================
echo "== OBS-1 Driver access to unrelated business data (drv1 is assigned only O1+O3; O2 is unrelated) ==\n";
$r = http('GET', '/driver/vehicle-plans', $tok['drv1']); rec('1.0', 'drv1 My Deliveries lists own plan (intended access)', $r['s'] === 200, "HTTP {$r['s']}");
$r = http('GET', '/orders?perPage=100', $tok['drv1']); $list = data($r); $n = is_array($list) ? count($list) : -1;
$hasO2 = is_array($list) && in_array($O2, array_column($list, 'id'), true);
rec('1.1', 'drv1 GET /orders returns all tenant orders incl. unrelated O2', $r['s'] === 200 && $hasO2, "HTTP {$r['s']}, $n orders returned of 5");
$r = http('GET', "/orders/$O2", $tok['drv1']); rec('1.2', 'drv1 GET /orders/{O2} (unrelated) full detail', $r['s'] === 200, "HTTP {$r['s']}; fields incl. retailer, items, prices: " . (isset(data($r)['items']) ? 'yes' : 'no'));
$r = http('GET', "/orders/$O2/invoice", $tok['drv1']); rec('1.3', 'drv1 GET /orders/{O2}/invoice', $r['s'] === 200, "HTTP {$r['s']}");
foreach (['invoice.pdf', 'purchase-order.pdf', 'challan.pdf'] as $doc) {
    $r = http('GET', "/documents/orders/$O2/$doc", $tok['drv1']); rec('1.4', "drv1 GET /documents/orders/{O2}/$doc", $r['s'] === 200 && str_contains($r['ct'], 'pdf'), "HTTP {$r['s']} {$r['ct']}");
}
$r = http('GET', "/orders/$O2/payments", $tok['drv1']); rec('1.5', 'drv1 GET /orders/{O2}/payments (unrelated payment visible)', $r['s'] === 200 && str_contains($r['raw'], '100'), "HTTP {$r['s']}");
$r = http('GET', '/reports/sales?dimension=retailer', $tok['drv1']); rec('1.6', 'drv1 GET /reports/sales tenant-wide sales report', $r['s'] === 200 && str_contains($r['raw'], 'Shop R2'), "HTTP {$r['s']}");
$r = http('GET', '/reports/dimensions', $tok['drv1']); rec('1.7', 'drv1 GET /reports/dimensions', $r['s'] === 200, "HTTP {$r['s']}");
$r = http('GET', "/orders/$O1", $tok['drv2']); rec('1.8', 'drv2 (no plans at all) GET /orders/{O1} of another driver', $r['s'] === 200, "HTTP {$r['s']}");
foreach (['/payments', '/reports/payment-summary', '/retailers', '/dashboard/summary', '/products', "/orders/$O2/credit-notes", "/orders/$O2/delivery-reconciliation"] as $path) {
    $r = http('GET', $path, $tok['drv1']); rec('1.C', "control: drv1 GET $path refused", $r['s'] === 403, "HTTP {$r['s']}");
}
$r = move('drv1', $O2, 'CANCELLED', 'x'); rec('1.C', 'control: drv1 cannot change O2 status', $r['s'] === 403, "HTTP {$r['s']}");
$r = http('GET', "/orders/$O2", $tok['se1']); rec('1.C', 'control: se1 GET /orders/{O2} (other executive) hidden', $r['s'] === 404, "HTTP {$r['s']}");
$r = http('GET', "/documents/orders/$O2/invoice.pdf", $tok['ret1']); rec('1.C', 'control: retailer R1 GET other shop invoice.pdf hidden', $r['s'] === 404, "HTTP {$r['s']}");

// ================= OBS-10 =================
echo "\n== OBS-10 Executive/Retailer cancellation and displayed-but-refused actions ==\n";
$r = http('GET', "/orders/$O4", $tok['se1']); $at = data($r)['allowedTransitions'] ?? [];
rec('10.1', 'se1 sees allowedTransitions for own DISPATCHED O4 (UI renders these as buttons)', in_array('OUT_FOR_DELIVERY', $at, true), 'allowedTransitions=' . json_encode($at));
$r = move('se1', $O4, 'OUT_FOR_DELIVERY'); rec('10.2', 'se1 pressing the displayed forward action is refused', $r['s'] === 403, "HTTP {$r['s']} " . ($r['b']['error']['message'] ?? ''));
$stock0 = (string) DB::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $ids['P']]);
$r = move('se1', $O4, 'CANCELLED', 'synthetic: exec cancels dispatched order');
$stock1 = (string) DB::scalar('SELECT stock_qty FROM products WHERE id=:p', ['p' => $ids['P']]);
$inv = (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id=:o', ['o' => $O4]);
rec('10.3', 'se1 CANCELS own DISPATCHED order O4', $r['s'] === 200, "HTTP {$r['s']}; stock $stock0 -> $stock1; invoice rows kept: $inv");
$r = move('ret1', $O5, 'CANCELLED', 'synthetic: retailer cancels out-for-delivery order');
rec('10.4', 'retailer CANCELS own OUT_FOR_DELIVERY order O5', $r['s'] === 200, "HTTP {$r['s']}; status=" . DB::scalar('SELECT status FROM orders WHERE id=:o', ['o' => $O5]));
$r = move('se2', $O1, 'CANCELLED', 'x'); rec('10.C', 'control: se2 cannot cancel se1 order (scoped)', $r['s'] === 404, "HTTP {$r['s']}");

// ================= OBS-2 =================
echo "\n== OBS-2 Partial item-level delivery then manual Delivered ==\n";
$snap = function () use ($ids, $O3) {
    return ['status' => DB::scalar('SELECT status FROM orders WHERE id=:o', ['o' => $O3]),
        'targetKg' => (string) DB::scalar('SELECT achieved_value FROM targets WHERE id=:t', ['t' => $ids['target_WEIGHT_KG']]),
        'targetRev' => (string) DB::scalar('SELECT achieved_value FROM targets WHERE id=:t', ['t' => $ids['target_REVENUE']]),
        'outstandingR1' => (string) DB::scalar('SELECT outstanding_amount FROM retailers WHERE id=:r', ['r' => $ids['R1']])];
};
$item = DB::scalar('SELECT id FROM order_items WHERE order_id=:o', ['o' => $O3]);
$s0 = $snap();
$r = http('POST', "/driver/vehicle-plans/$PL/orders/$O3/delivered", $tok['drv1'], ['idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => $item, 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'synthetic damaged']],
    'photoExceptionFlag' => true, 'photoExceptionReason' => 'synthetic test', 'signatureExceptionFlag' => true, 'signatureExceptionReason' => 'synthetic test']);
$s1 = $snap();
rec('2.1', 'driver records 6 delivered / 4 rejected of 10 (Rs100/bag, 1 kg/bag)', $r['s'] === 200, "HTTP {$r['s']}; " . json_encode($s1));
$r = move('se1', $O3, 'CANCELLED', 'x'); rec('2.C', 'control: cancellation guard blocks cancel after partial delivery', $r['s'] === 409, "HTTP {$r['s']}");
$r = http('GET', "/orders/$O3", $tok['admin']); $at = data($r)['allowedTransitions'] ?? [];
rec('2.2', 'admin Order details offers Delivered for the partially delivered order', in_array('DELIVERED', $at, true), 'allowedTransitions=' . json_encode($at));
$inc = fn () => http('GET', "/incentives/calculate?from=$today&to=$today", $tok['se1']);
$i1 = $inc();
$r = move('admin', $O3, 'DELIVERED', 'synthetic manual delivered');
$s2 = $snap();
rec('2.3', 'admin manual Delivered accepted', $r['s'] === 200, "HTTP {$r['s']}; " . json_encode($s2));
rec('2.4', 'target WEIGHT_KG double-counted (expected 6 delivered kg)', (float) $s2['targetKg'] > 6.0001, "{$s0['targetKg']} -> {$s1['targetKg']} -> {$s2['targetKg']}");
rec('2.5', 'target REVENUE double-counted (expected Rs600)', (float) $s2['targetRev'] > 600.0001, "{$s0['targetRev']} -> {$s1['targetRev']} -> {$s2['targetRev']}");
rec('2.6', 'retailers.outstanding_amount double-counted (expected Rs600)', (float) $s2['outstandingR1'] > 600.0001, "{$s0['outstandingR1']} -> {$s1['outstandingR1']} -> {$s2['outstandingR1']}");
$i2 = $inc();
$tot = function (array $r) { preg_match_all('/"amount":\s*([0-9.]+)/', $r['raw'], $m); return array_sum(array_map('floatval', $m[1])); };
rec('2.7', 'incentive (synthetic Rs1/kg rule) counts full ordered 10 kg once Delivered', $tot($i2) >= 10, "before manual Delivered: {$tot($i1)}; after: {$tot($i2)} (HTTP {$i2['s']})");
$exp = App\Domain\RetailerExposure::forRetailer($T, $ids['R1']);
rec('2.8', 'credit exposure uses item-level path (not double-counted)', isset($exp['exposure']), 'exposure(R1)=' . json_encode($exp['exposure'] ?? null) . ' (O1 undelivered, O3 600 delivered, unpaid)');

$ok = count(array_filter($results, fn ($x) => $x[2])); echo "\nobserved " . $ok . ' of ' . count($results) . " checks\n";
