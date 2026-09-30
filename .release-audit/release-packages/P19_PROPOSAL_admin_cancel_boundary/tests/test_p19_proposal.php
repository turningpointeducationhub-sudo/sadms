<?php declare(strict_types=1);
/**
 * Handover safeguards (2026-09-29, package P18) — regression tests for the confirmed findings:
 *   OBS-1  Driver must not read unrelated order data (9 read routes; default-deny row scope).
 *   OBS-10 Sales Executive / Retailer may cancel only before dispatch and before any invoice.
 *   OBS-2  A whole-order DELIVERED must not re-credit an order that has item-level deliveries.
 *
 * Real HTTP through test_p19_router.php (= public_html/index.php + src/routes.php), real logins,
 * real JWTs, two tenants, synthetic data only. Build the database once:
 *   mysql -uroot -e "CREATE DATABASE sadms_p19_proposal_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysqldump -uroot --no-data --set-gtid-purged=OFF sadms_order_role_gate_test | mysql -uroot sadms_p19_proposal_test
 * Run: php test_handover_safeguards.php
 */
putenv('APP_ENV=testing');
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_p19_proposal_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('JWT_SECRET=test-only-secret-handover-safeguards-000000');
require __DIR__ . '/src/autoload.php';

use App\Core\Database as DB;
use App\Support\Uuid;

const PORT = 8995;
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
$srv = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_p19_router.php')),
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


function sales(string $shop): array
{
    global $tok, $ids, $today;
    $r = http('GET', "/reports/sales?dimension=retailer&from=$today&to=$today", $tok['admin']);
    foreach ((data($r)['rows'] ?? []) as $row) { if (($row['name'] ?? '') === "Shop $shop") { return ['revenue' => $row['revenue'], 'weightKg' => $row['weightKg']]; } }
    return ['revenue' => 0, 'weightKg' => 0, 'http' => $r['s']];
}
function money(string $o): array
{
    global $tok; $r = http('GET', "/orders/$o/credit-notes", $tok['admin']); $d = data($r);
    $f = fn ($k) => $d[$k] ?? ($d['financialPosition'][$k] ?? ($d['position'][$k] ?? null));
    return ['invoice' => (string) DB::scalar('SELECT total_amount FROM invoices WHERE order_id = :o', ['o' => $o]),
        'credit_notes' => (string) DB::scalar("SELECT COALESCE(SUM(total_amount),0) FROM credit_notes WHERE order_id = :o AND status = 'ISSUED'", ['o' => $o]),
        'payment_status' => (string) DB::scalar('SELECT payment_status FROM orders WHERE id = :o', ['o' => $o])];
}
echo "== P19 proposal: no cancellation after dispatch or invoice, any role ==\n";
foreach (['PENDING' => [], 'APPROVED' => ['APPROVED'], 'PACKED' => ['APPROVED', 'PACKED']] as $st => $steps) {
    $o = order('se1', 'R1', 1); foreach ($steps as $s) { must(move('admin', $o, $s), $s); }
    $s0 = stock(); $r = move('admin', $o, 'CANCELLED', 'synthetic');
    check("admin cancels a $st order (allowed)", $r['s'] === 200 && stock() === $s0, "HTTP {$r['s']}");
}
$OD = order('se1', 'R1', 3); toPacked($OD); must(move('admin', $OD, 'DISPATCHED'), 'dispatch');
$r = http('GET', "/orders/$OD", $tok['admin']);
check('admin buttons on a DISPATCHED order = [OUT_FOR_DELIVERY] (no Cancel)', (data($r)['allowedTransitions'] ?? null) === ['OUT_FOR_DELIVERY'], json_encode(data($r)['allowedTransitions'] ?? null));
$b = snapshot($OD); $r = move('admin', $OD, 'CANCELLED', 'synthetic'); $a = snapshot($OD);
check('admin CANNOT cancel a DISPATCHED order; nothing changed', $r['s'] === 403 && $a === $b, "HTTP {$r['s']} " . ($r['b']['error']['message'] ?? ''));
must(move('admin', $OD, 'OUT_FOR_DELIVERY'), 'ofd');
$b = snapshot($OD); $r = move('admin', $OD, 'CANCELLED', 'synthetic'); $a = snapshot($OD);
check('admin CANNOT cancel an OUT_FOR_DELIVERY order; nothing changed', $r['s'] === 403 && $a === $b, "HTTP {$r['s']}");
$OI = order('se1', 'R1', 1); toPacked($OI);
DB::insert('invoices', ['id' => Uuid::v4(), 'tenant_id' => $ids['T'], 'order_id' => $OI, 'retailer_id' => $ids['R1'], 'invoice_number' => 'INV/SYN/00009',
    'is_inter_state' => 0, 'place_of_supply' => '27', 'subtotal' => '100.00', 'discount_amount' => '0.00', 'taxable_amount' => '100.00', 'cgst_amount' => '0.00',
    'sgst_amount' => '0.00', 'igst_amount' => '0.00', 'cess_amount' => '0.00', 'round_off' => '0.00', 'total_amount' => '100.00']);
$b = snapshot($OI); $r = move('admin', $OI, 'CANCELLED', 'synthetic'); $a = snapshot($OI);
check('admin CANNOT cancel an invoiced PACKED order (synthetic anomaly); nothing changed', $r['s'] === 403 && $a === $b, "HTTP {$r['s']}");

echo "\n== Supported alternative for a hand-dispatched order that never shipped (10 bags) ==\n";
$OX = order('seA', 'RA', 10); toPacked($OX); $s0 = stock(); must(move('admin', $OX, 'DISPATCHED'), 'dispatch'); must(move('admin', $OX, 'OUT_FOR_DELIVERY'), 'ofd');
$m0 = money($OX); $sl0 = sales('RA');
check('X1 after dispatch: stock -10, invoice 1000, UNPAID', (float) stock() === (float) $s0 - 10 && (float) $m0['invoice'] === 1000.0 && $m0['payment_status'] === 'UNPAID', json_encode($m0) . ' sales=' . json_encode($sl0));
$r = http('POST', "/orders/$OX/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'synthetic: never shipped', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => item($OX), 'closeQty' => '10']]]);
check('X2 Close Remaining Quantity 10 works for an order never on a trip', $r['s'] === 200 && status($OX) === 'OUT_FOR_DELIVERY', "HTTP {$r['s']} " . substr($r['raw'], 0, 140));
$r = http('POST', "/orders/$OX/credit-notes", $tok['admin'], ['reason' => 'synthetic: supply did not happen', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => item($OX), 'quantity' => '10']]]);
$m1 = money($OX); $sl1 = sales('RA');
check('X3 credit note for 10 issued; invoice unchanged; payment status CREDITED', $r['s'] < 300 && (float) $m1['credit_notes'] === 1000.0 && (float) $m1['invoice'] === 1000.0 && $m1['payment_status'] === 'CREDITED', "HTTP {$r['s']} " . json_encode($m1));
check('X4 stock is NOT restored by closure or credit note', (float) stock() === (float) $s0 - 10, 'stock ' . stock());
$r = http('POST', "/products/{$ids['T.P']}/stock", $tok['admin'], ['quantity' => '10', 'type' => 'ADJUSTMENT', 'remarks' => 'synthetic: goods never left, see order']);
check('X5 manual stock Adjustment +10 restores stock (separate, recorded movement)', $r['s'] < 300 && (float) stock() === (float) $s0, "HTTP {$r['s']}, stock " . stock());
check('X6 sales report still counts the order (status Out for Delivery; credit note not deducted)', (float) ($sl1['revenue'] ?? 0) === (float) ($sl0['revenue'] ?? 0) && (float) ($sl1['revenue'] ?? 0) >= 1000, 'before CN ' . json_encode($sl0) . ' after CN ' . json_encode($sl1));

echo "\n== Closed shortfall example: ordered 10 kg, delivered 6 kg, closed 4 kg (existing behaviour, P18 tree) ==\n";
$OB = order('seB', 'RB', 10); toPacked($OB); $s0 = stock(); $PB = plan([$OB], 'drv1');
$r = deliver($PB, $OB, '6', '4');
must(http('POST', "/vehicle-plans/$PB/complete", $tok['admin'], ['acknowledged' => true, 'completionNotes' => 'synthetic']), 'complete');
$dei = (string) DB::scalar('SELECT dei.id FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o AND dei.rejected_qty > 0', ['o' => $OB]);
must(http('POST', "/orders/$OB/delivery-reconciliation/returns", $tok['admin'], ['reason' => 'synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['deliveryEventItemId' => $dei, 'returnQty' => '4', 'disposition' => 'RESTOCK']]]), 'return');
must(http('POST', "/orders/$OB/delivery-reconciliation/close-remaining", $tok['admin'], ['reason' => 'synthetic', 'idempotencyKey' => Uuid::v4(),
    'items' => [['orderItemId' => item($OB), 'closeQty' => '4']]]), 'close');
$fB = figures('seB', 'RB', $OB); $mB = money($OB); $sB = sales('RB');
$r = http('POST', "/orders/$OB/credit-notes", $tok['admin'], ['reason' => 'synthetic', 'idempotencyKey' => Uuid::v4(), 'items' => [['orderItemId' => item($OB), 'quantity' => '4']]]);
$fB2 = figures('seB', 'RB', $OB); $mB2 = money($OB); $sB2 = sales('RB');
echo 'EXAMPLE stock: before dispatch ' . $s0 . ', after dispatch -10, after RESTOCK +4 → now ' . stock() . "\n";
echo 'EXAMPLE before credit note: ' . json_encode($fB + $mB + ['sales_report' => $sB]) . "\n";
echo 'EXAMPLE after credit note 4: ' . json_encode($fB2 + $mB2 + ['sales_report' => $sB2]) . " (HTTP {$r['s']})\n";
check('closed-shortfall example recorded', $fB2['status'] === 'OUT_FOR_DELIVERY' && (float) $mB2['credit_notes'] === 400.0);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
