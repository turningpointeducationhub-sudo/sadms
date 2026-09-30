<?php declare(strict_types=1);

/**
 * Order placement role gate (2026-09-28 completion assessment).
 *
 * POST /orders is registered for every authenticated role (['*']) in src/routes.php. OrderController::store() scoped
 * RETAILER (own shop) and SALES_EXECUTIVE (assigned shops) but had no rule for DRIVER — a role added later (Phase 5A).
 * A driver could therefore place an order for ANY shop; OrderService::create() books it against that shop's own sales
 * executive (sales, target credit and incentive go to them) with placed_by = the driver.
 *
 * Real HTTP through test_order_create_role_gate_router.php (routes registered exactly as in src/routes.php) against a
 * full production-structure database. Build once:
 *   mysql -uroot -e "CREATE DATABASE sadms_order_role_gate_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysqldump -uroot --no-data sadms_retailer_exposure_test | mysql -uroot sadms_order_role_gate_test
 *
 * Run: php test_order_create_role_gate.php
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_order_role_gate_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';

use App\Core\Database;

$pass = 0;
$fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n"; $fail++; }
}
function assertSame(mixed $e, mixed $a, string $c = ''): void { if ($e !== $a) { throw new \RuntimeException("$c: expected " . var_export($e, true) . ', got ' . var_export($a, true)); } }

const PORT = 8998;
const T = 'aaaaaaaa-0000-0000-0000-00000000000a';
const ADMIN = 'a1000000-0000-0000-0000-000000000001';
const SE1_USER = 'a1000000-0000-0000-0000-000000000011';
const SE2_USER = 'a1000000-0000-0000-0000-000000000012';
const SE1 = 'c1000000-0000-0000-0000-000000000011';
const SE2 = 'c1000000-0000-0000-0000-000000000012';
const RET_USER = 'a1000000-0000-0000-0000-000000000021';
const DRV_USER = 'a1000000-0000-0000-0000-000000000031';
const DRV = 'b1000000-0000-0000-0000-000000000031';
const R1 = 'd1000000-0000-0000-0000-000000000001';   // assigned to SE1
const R2 = 'd1000000-0000-0000-0000-000000000002';   // assigned to SE2
const UNIT = 'e1000000-0000-0000-0000-000000000001';
const TAX = 'e1000000-0000-0000-0000-000000000002';
const PRODUCT = 'e1000000-0000-0000-0000-000000000003';
const T2 = 'bbbbbbbb-0000-0000-0000-00000000000b';          // a second tenant
const ADMIN2 = 'a2000000-0000-0000-0000-000000000001';
const SE_T2_USER = 'a2000000-0000-0000-0000-000000000011';
const SE_T2 = 'c2000000-0000-0000-0000-000000000011';

// --- the scenario must be the LIVE one: POST /orders is registered for ['*'] in src/routes.php ------------------------
$routes = file_get_contents(__DIR__ . '/src/routes.php');
if (!preg_match("#\\\$router->post\\('/orders', \\[\\\$\\w+, 'store'\\], \\['\\*'\\]\\);#", $routes)) {
    fwrite(STDERR, "src/routes.php no longer registers POST /orders for ['*'] — update this test's router first.\n");
    exit(2);
}

foreach (['refunds', 'payments', 'order_status_history', 'notifications', 'stock_movements', 'invoices', 'order_items', 'orders',
          'drivers', 'products', 'retailer_addresses', 'retailers', 'sales_executives', 'units', 'tax_rates', 'number_sequences',
          'audit_logs', 'document_seller_snapshots', 'users', 'tenants'] as $t) {
    Database::run("DELETE FROM `$t`");
}
Database::insert('tenants', ['id' => T, 'name' => 'Role Gate Tenant', 'slug' => 'role-gate', 'state_code' => '27', 'is_active' => 1]);
foreach ([[ADMIN, 'SUPER_ADMIN'], [SE1_USER, 'SALES_EXECUTIVE'], [SE2_USER, 'SALES_EXECUTIVE'], [RET_USER, 'RETAILER'], [DRV_USER, 'DRIVER']] as [$id, $role]) {
    Database::insert('users', ['id' => $id, 'tenant_id' => T, 'name' => $role . ' ' . substr($id, -2), 'role' => $role, 'password_hash' => 'x']);
}
Database::insert('sales_executives', ['id' => SE1, 'tenant_id' => T, 'user_id' => SE1_USER, 'employee_code' => 'SE-1', 'is_active' => 1]);
Database::insert('sales_executives', ['id' => SE2, 'tenant_id' => T, 'user_id' => SE2_USER, 'employee_code' => 'SE-2', 'is_active' => 1]);
Database::insert('drivers', ['id' => DRV, 'tenant_id' => T, 'user_id' => DRV_USER, 'code' => 'D-1', 'name' => 'Driver', 'phone' => '9000000001', 'is_active' => 1]);
foreach ([[R1, SE1], [R2, SE2]] as [$r, $se]) {
    Database::insert('retailers', ['id' => $r, 'tenant_id' => T, 'code' => 'R-' . substr($r, -1), 'shop_name' => 'Shop ' . substr($r, -1),
        'sales_executive_id' => $se, 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'is_active' => 1]);
}
Database::insert('tenants', ['id' => T2, 'name' => 'Other Tenant', 'slug' => 'role-gate-2', 'state_code' => '27', 'is_active' => 1]);
Database::insert('users', ['id' => ADMIN2, 'tenant_id' => T2, 'name' => 'Admin T2', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
Database::insert('users', ['id' => SE_T2_USER, 'tenant_id' => T2, 'name' => 'SE T2', 'role' => 'SALES_EXECUTIVE', 'password_hash' => 'x']);
Database::insert('sales_executives', ['id' => SE_T2, 'tenant_id' => T2, 'user_id' => SE_T2_USER, 'employee_code' => 'SE-T2', 'is_active' => 1]);
Database::insert('units', ['id' => UNIT, 'tenant_id' => T, 'code' => 'PCS', 'name' => 'Pieces']);
Database::insert('tax_rates', ['id' => TAX, 'tenant_id' => T, 'name' => 'GST 0', 'rate' => '0.00']);
Database::insert('products', ['id' => PRODUCT, 'tenant_id' => T, 'sku' => 'RG-1', 'name' => 'Role Gate Product', 'unit_id' => UNIT,
    'tax_rate_id' => TAX, 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'stock_qty' => '1000.000']);

$server = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_order_create_role_gate_router.php')),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100000); }
register_shutdown_function(function () use ($server): void { if (is_resource($server)) { proc_terminate($server); proc_close($server); } });

function post(string $path, array $identity, array $body): array
{
    $h = ['Content-Type: application/json'];
    if ($identity !== []) { $h[] = 'X-Test-Tenant: ' . ($identity['Tenant'] ?? T); unset($identity['Tenant']); }
    foreach ($identity as $k => $v) { $h[] = "X-Test-$k: $v"; }
    $ch = curl_init('http://127.0.0.1:' . PORT . $path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => json_encode($body)]);
    $raw = (string) curl_exec($ch);
    return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => json_decode($raw, true) ?? ['raw' => $raw]];
}
function placeOrder(array $identity, string $retailerId): array
{
    return post('/orders', $identity, ['retailerId' => $retailerId, 'items' => [['productId' => PRODUCT, 'quantity' => 2]]]);
}
function assertTrue(bool $c, string $m): void { if (!$c) { throw new \RuntimeException($m); } }
function orders(): int { return (int) Database::scalar('SELECT COUNT(*) FROM orders'); }
$ADMIN = ['Role' => 'SUPER_ADMIN', 'User' => ADMIN];
$SE1 = ['Role' => 'SALES_EXECUTIVE', 'User' => SE1_USER, 'SE' => SE1];
$RET1 = ['Role' => 'RETAILER', 'User' => RET_USER, 'Retailer' => R1];
$DRIVER = ['Role' => 'DRIVER', 'User' => DRV_USER, 'Driver' => DRV];

check('G1. A DRIVER cannot place an order (403) — for any shop — and nothing is written', function () use ($DRIVER): void {
    $n = orders(); $a = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    foreach ([R1, R2] as $r) {
        $res = placeOrder($DRIVER, $r);
        assertSame(403, $res['status'], "driver ordering for $r (" . json_encode($res['body']) . ')');
    }
    assertSame($n, orders(), 'no order row');
    assertSame($a, (int) Database::scalar('SELECT COUNT(*) FROM audit_logs'), 'no audit row');
});

check('G2. SUPER_ADMIN still places an order for any shop (201), booked to that shop\'s executive', function () use ($ADMIN): void {
    $res = placeOrder($ADMIN, R2);
    assertSame(201, $res['status'], json_encode($res['body']));
    assertSame(SE2, (string) Database::scalar('SELECT sales_executive_id FROM orders ORDER BY created_at DESC LIMIT 1'));
});

check('G3. SALES_EXECUTIVE still places an order for an assigned shop (201) and is refused for a colleague\'s shop (403)', function () use ($SE1): void {
    assertSame(201, placeOrder($SE1, R1)['status'], 'own shop');
    assertSame(403, placeOrder($SE1, R2)['status'], 'colleague shop');
});

check('G4. RETAILER still orders for its own shop (201) and is refused for another shop (403)', function () use ($RET1): void {
    assertSame(201, placeOrder($RET1, R1)['status'], 'own shop');
    assertSame(403, placeOrder($RET1, R2)['status'], 'other shop');
});

check('G5. A DRIVER still cannot change an order\'s status through the generic route (unchanged)', function () use ($DRIVER): void {
    $id = (string) Database::scalar('SELECT id FROM orders ORDER BY created_at ASC LIMIT 1');
    $res = post("/orders/$id/status", $DRIVER, ['status' => 'CANCELLED', 'reason' => 'x']);
    assertSame(403, $res['status'], json_encode($res['body']));
});

check('G6. An unauthenticated request is refused (401) and nothing is written', function (): void {
    $n = orders();
    $res = placeOrder([], R1);
    assertSame(401, $res['status'], json_encode($res['body']));
    assertSame($n, orders(), 'no order row');
});

check('G7. Another tenant\'s admin and executive cannot order for this tenant\'s shop; nothing is written', function (): void {
    $n = orders();
    $admin2 = placeOrder(['Role' => 'SUPER_ADMIN', 'User' => ADMIN2, 'Tenant' => T2], R1);
    assertSame(404, $admin2['status'], 'other tenant admin: ' . json_encode($admin2['body']));
    $se2 = placeOrder(['Role' => 'SALES_EXECUTIVE', 'User' => SE_T2_USER, 'SE' => SE_T2, 'Tenant' => T2], R1);
    assertTrue(in_array($se2['status'], [403, 404], true), 'other tenant executive refused, got ' . $se2['status']);
    assertSame($n, orders(), 'no order row');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
