<?php declare(strict_types=1);

/**
 * P29b — submission keys on "Place order" (POST /orders) and "Create retailer" (POST /retailers).
 *
 * The field problem (2026-10-23): a phone loses the answer to a save — timeout, dropped connection, or the screen
 * failing mid-save — while the save itself went through; the person taps again. Before P29b that second tap placed a
 * second order / registered a second shop. With a key the server answers a repeat with the record it already made.
 *
 * Real HTTP through test_submission_keys_router.php (routes as in src/routes.php) against a production-structure
 * database (schema of the P29a rehearsal clone + M15), with PHP_CLI_SERVER_WORKERS=4 so the concurrent checks really
 * run in parallel. Build once (MariaDB container sadms-p24-db, port 3324):
 *   mariadb-dump --no-data --triggers sim_prod_p29a | mariadb sadms_p29b_submission_test
 *   mariadb sadms_p29b_submission_test < database/migrations/2026_10_23_submission_keys.sql
 *
 * Run: php test_submission_keys.php      (own port 8961; kills nothing else)
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . (getenv('SADMS_TEST_DB_PORT') ?: '3324'));
putenv('DB_NAME=sadms_p29b_submission_test');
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
function assertTrue(bool $c, string $m): void { if (!$c) { throw new \RuntimeException($m); } }

const PORT = 8961;
const T = 'aaaaaaaa-0000-0000-0000-0000000000b9';
const T2 = 'bbbbbbbb-0000-0000-0000-0000000000b9';
const ADMIN = 'a1000000-0000-0000-0000-0000000000b1';
const SE1_USER = 'a1000000-0000-0000-0000-0000000000b2';
const SE2_USER = 'a1000000-0000-0000-0000-0000000000b3';
const DRV_USER = 'a1000000-0000-0000-0000-0000000000b4';
const ADMIN2 = 'a2000000-0000-0000-0000-0000000000b1';
const SE1 = 'c1000000-0000-0000-0000-0000000000b2';
const SE2 = 'c1000000-0000-0000-0000-0000000000b3';
const DRV = 'b1000000-0000-0000-0000-0000000000b4';
const R1 = 'd1000000-0000-0000-0000-0000000000b1';   // SE1's shop
const R2 = 'd1000000-0000-0000-0000-0000000000b2';   // SE1's second shop
const R3 = 'd1000000-0000-0000-0000-0000000000b3';   // SE2's shop
const UNIT = 'e1000000-0000-0000-0000-0000000000b1';
const TAX = 'e1000000-0000-0000-0000-0000000000b2';
const P1 = 'e1000000-0000-0000-0000-0000000000b3';
const P2 = 'e1000000-0000-0000-0000-0000000000b4';

// the scenario must be the LIVE one
$routes = file_get_contents(__DIR__ . '/src/routes.php');
foreach (["#\\\$router->post\\('/orders', \\[\\\$\\w+, 'store'\\], \\['\\*'\\]\\);#",
          "#\\\$router->post\\('/retailers', \\[\\\$\\w+, 'store'\\], \\['SUPER_ADMIN', 'SALES_EXECUTIVE'\\]\\);#"] as $re) {
    if (!preg_match($re, $routes)) {
        fwrite(STDERR, "src/routes.php no longer registers $re as this test's router does — update the router first.\n");
        exit(2);
    }
}
if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'submission_key' AND TABLE_NAME IN ('orders','retailers')") !== 2) {
    fwrite(STDERR, "M15 is not applied to sadms_p29b_submission_test.\n");
    exit(2);
}

foreach (['order_status_history', 'notifications', 'stock_movements', 'order_items', 'orders', 'drivers', 'products',
          'retailer_addresses', 'retailers', 'sales_executive_routes', 'routes', 'sales_executives', 'units', 'tax_rates',
          'number_sequences', 'audit_logs', 'users', 'tenants'] as $t) {
    Database::run("DELETE FROM `$t`");
}
foreach ([[T, 'P29b Tenant', 'p29b'], [T2, 'Other Tenant', 'p29b-2']] as [$id, $name, $slug]) {
    Database::insert('tenants', ['id' => $id, 'name' => $name, 'slug' => $slug, 'state_code' => '27', 'is_active' => 1]);
}
foreach ([[ADMIN, T, 'SUPER_ADMIN'], [SE1_USER, T, 'SALES_EXECUTIVE'], [SE2_USER, T, 'SALES_EXECUTIVE'], [DRV_USER, T, 'DRIVER'], [ADMIN2, T2, 'SUPER_ADMIN']] as [$id, $t, $role]) {
    Database::insert('users', ['id' => $id, 'tenant_id' => $t, 'name' => $role . ' ' . substr($id, -2), 'role' => $role, 'password_hash' => 'x']);
}
Database::insert('sales_executives', ['id' => SE1, 'tenant_id' => T, 'user_id' => SE1_USER, 'employee_code' => 'SE-B1', 'is_active' => 1]);
Database::insert('sales_executives', ['id' => SE2, 'tenant_id' => T, 'user_id' => SE2_USER, 'employee_code' => 'SE-B2', 'is_active' => 1]);
Database::insert('drivers', ['id' => DRV, 'tenant_id' => T, 'user_id' => DRV_USER, 'code' => 'D-B', 'name' => 'Driver', 'phone' => '9000000009', 'is_active' => 1]);
foreach ([[R1, SE1], [R2, SE1], [R3, SE2]] as [$r, $se]) {
    Database::insert('retailers', ['id' => $r, 'tenant_id' => T, 'code' => 'RB-' . substr($r, -1), 'shop_name' => 'Shop ' . substr($r, -1),
        'sales_executive_id' => $se, 'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'is_active' => 1]);
}
Database::insert('units', ['id' => UNIT, 'tenant_id' => T, 'code' => 'PCS', 'name' => 'Pieces']);
Database::insert('tax_rates', ['id' => TAX, 'tenant_id' => T, 'name' => 'GST 0', 'rate' => '0.00']);
foreach ([[P1, 'PB-1'], [P2, 'PB-2']] as [$p, $sku]) {
    Database::insert('products', ['id' => $p, 'tenant_id' => T, 'sku' => $sku, 'name' => "Product $sku", 'unit_id' => UNIT,
        'tax_rate_id' => TAX, 'mrp' => '100.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'stock_qty' => '1000.000']);
}

$server = proc_open(sprintf('PHP_CLI_SERVER_WORKERS=4 exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_submission_keys_router.php')),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100000); }
register_shutdown_function(function () use ($server): void { if (is_resource($server)) { proc_terminate($server); proc_close($server); } });

function request(string $method, string $path, array $identity, array $body): CurlHandle
{
    $h = ['Content-Type: application/json'];
    if ($identity !== []) { $h[] = 'X-Test-Tenant: ' . ($identity['Tenant'] ?? T); unset($identity['Tenant']); }
    foreach ($identity as $k => $v) { $h[] = "X-Test-$k: $v"; }
    $ch = curl_init('http://127.0.0.1:' . PORT . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => json_encode($body)]);
    return $ch;
}
function result(CurlHandle $ch, ?string $raw = null): array
{
    $raw ??= (string) curl_exec($ch);
    return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => json_decode($raw, true) ?? ['raw' => $raw]];
}
function send(string $method, string $path, array $identity, array $body): array { return result(request($method, $path, $identity, $body)); }
/** @return array<int,array{status:int,body:array}> the same request fired $n times at once */
function parallel(int $n, string $method, string $path, array $identity, array $body): array
{
    $mh = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < $n; $i++) { $handles[] = $ch = request($method, $path, $identity, $body); curl_multi_add_handle($mh, $ch); }
    do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running > 0);
    return array_map(fn (CurlHandle $ch) => result($ch, (string) curl_multi_getcontent($ch)), $handles);
}
function uuid(): string { $b = random_bytes(16); $b[6] = chr(ord($b[6]) & 0x0f | 0x40); $b[8] = chr(ord($b[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }
function count_(string $sql, array $p = []): int { return (int) Database::scalar($sql, $p); }
function orderBody(string $retailer, ?string $key, array $items = [[P1, 2], [P2, 1.5]]): array
{
    $b = ['retailerId' => $retailer, 'items' => array_map(fn ($i) => ['productId' => $i[0], 'quantity' => $i[1]], $items)];
    return $key === null ? $b : $b + ['submissionKey' => $key];
}

$ADMIN = ['Role' => 'SUPER_ADMIN', 'User' => ADMIN];
$SE1 = ['Role' => 'SALES_EXECUTIVE', 'User' => SE1_USER, 'SE' => SE1];
$SE2 = ['Role' => 'SALES_EXECUTIVE', 'User' => SE2_USER, 'SE' => SE2];
$DRIVER = ['Role' => 'DRIVER', 'User' => DRV_USER, 'Driver' => DRV];

// ---------------------------------------------------------------- orders
check('O1. Without a key an order is placed exactly as before (201, replayed false); two taps = two orders (old behaviour kept for old pages)', function () use ($SE1): void {
    $n = count_('SELECT COUNT(*) FROM orders');
    $a = send('POST', '/orders', $SE1, orderBody(R1, null));
    $b = send('POST', '/orders', $SE1, orderBody(R1, null));
    assertSame(201, $a['status'], json_encode($a['body'])); assertSame(201, $b['status']);
    assertSame(false, $a['body']['data']['replayed'] ?? null, 'replayed flag');
    assertSame($n + 2, count_('SELECT COUNT(*) FROM orders'));
});

check('O2. Same key, same order sent again: the SAME order comes back (replayed true) — one order, one audit row, one status-history row, lines once', function () use ($SE1): void {
    $key = uuid();
    $n = count_('SELECT COUNT(*) FROM orders'); $au = count_('SELECT COUNT(*) FROM audit_logs'); $li = count_('SELECT COUNT(*) FROM order_items');
    $first = send('POST', '/orders', $SE1, orderBody(R1, $key));
    assertSame(201, $first['status'], json_encode($first['body']));
    assertSame(false, $first['body']['data']['replayed']);
    for ($i = 0; $i < 3; $i++) {
        $again = send('POST', '/orders', $SE1, orderBody(R1, $key));
        assertSame(201, $again['status'], json_encode($again['body']));
        assertSame(true, $again['body']['data']['replayed'], 'replayed');
        assertSame($first['body']['data']['id'], $again['body']['data']['id'], 'same order id');
        assertSame($first['body']['data']['orderNumber'], $again['body']['data']['orderNumber'], 'same order number');
    }
    assertSame($n + 1, count_('SELECT COUNT(*) FROM orders'), 'orders');
    assertSame($au + 1, count_('SELECT COUNT(*) FROM audit_logs'), 'audit rows');
    assertSame($li + 2, count_('SELECT COUNT(*) FROM order_items'), 'order lines');
    assertSame(1, count_('SELECT COUNT(*) FROM order_status_history WHERE order_id = ?', [$first['body']['data']['id']]), 'history');
    assertSame($key, (string) Database::scalar('SELECT submission_key FROM orders WHERE id = ?', [$first['body']['data']['id']]), 'key stored');
});

check('O3. Same key with a different quantity, product or shop is refused (409 SUBMISSION_KEY_REUSED) and nothing is written', function () use ($SE1): void {
    $key = uuid();
    assertSame(201, send('POST', '/orders', $SE1, orderBody(R1, $key))['status']);
    $n = count_('SELECT COUNT(*) FROM orders');
    foreach ([orderBody(R1, $key, [[P1, 3], [P2, 1.5]]), orderBody(R1, $key, [[P1, 2]]), orderBody(R2, $key)] as $body) {
        $res = send('POST', '/orders', $SE1, $body);
        assertSame(409, $res['status'], json_encode($res['body']));
        assertSame('SUBMISSION_KEY_REUSED', $res['body']['error']['code']);
    }
    assertSame($n, count_('SELECT COUNT(*) FROM orders'), 'no order written');
});

check('O4. Quantity written differently ("2" vs 2.000) and lines in another order are the same submission (replay, not 409)', function () use ($SE1): void {
    $key = uuid();
    $a = send('POST', '/orders', $SE1, orderBody(R1, $key, [[P1, 2], [P2, 1.5]]));
    $b = send('POST', '/orders', $SE1, orderBody(R1, $key, [[P2, '1.500'], [P1, '2']]));
    assertSame(201, $b['status'], json_encode($b['body']));
    assertSame(true, $b['body']['data']['replayed']);
    assertSame($a['body']['data']['id'], $b['body']['data']['id']);
});

check('O5. A key used by one person is never answered with their order for another person (admin, colleague) — 409 or the usual 403, nothing written', function () use ($SE1, $SE2, $ADMIN): void {
    $key = uuid();
    assertSame(201, send('POST', '/orders', $SE1, orderBody(R1, $key))['status']);
    $n = count_('SELECT COUNT(*) FROM orders');
    $admin = send('POST', '/orders', $ADMIN, orderBody(R1, $key));
    assertSame(409, $admin['status'], 'admin: ' . json_encode($admin['body']));
    $se2 = send('POST', '/orders', $SE2, orderBody(R1, $key));
    assertSame(403, $se2['status'], 'colleague still refused by the shop check first: ' . json_encode($se2['body']));
    assertTrue(!isset($se2['body']['data']), 'no order data returned to the colleague');
    assertSame($n, count_('SELECT COUNT(*) FROM orders'));
});

check('O6. Another company using the same key sees nothing of this company (404 for the shop, no replay, nothing written)', function (): void {
    $key = (string) Database::scalar('SELECT submission_key FROM orders WHERE submission_key IS NOT NULL LIMIT 1');
    $n = count_('SELECT COUNT(*) FROM orders');
    $res = send('POST', '/orders', ['Role' => 'SUPER_ADMIN', 'User' => ADMIN2, 'Tenant' => T2], orderBody(R1, $key));
    assertSame(404, $res['status'], json_encode($res['body']));
    assertSame($n, count_('SELECT COUNT(*) FROM orders'));
});

check('O7. Role and shop rules unchanged with a key: DRIVER 403, colleague\'s shop 403, signed out 401, bad key 422', function () use ($DRIVER, $SE1): void {
    $n = count_('SELECT COUNT(*) FROM orders');
    assertSame(403, send('POST', '/orders', $DRIVER, orderBody(R1, uuid()))['status'], 'driver');
    assertSame(403, send('POST', '/orders', $SE1, orderBody(R3, uuid()))['status'], 'colleague shop');
    assertSame(401, send('POST', '/orders', [], orderBody(R1, uuid()))['status'], 'signed out');
    $bad = send('POST', '/orders', $SE1, orderBody(R1, 'not-a-uuid'));
    assertSame(422, $bad['status'], json_encode($bad['body']));
    assertSame($n, count_('SELECT COUNT(*) FROM orders'));
});

check('O8. Six identical taps arriving AT THE SAME TIME (4 PHP workers): exactly one order; every answer is that order', function () use ($SE1): void {
    $key = uuid();
    $n = count_('SELECT COUNT(*) FROM orders'); $au = count_('SELECT COUNT(*) FROM audit_logs');
    $results = parallel(6, 'POST', '/orders', $SE1, orderBody(R2, $key));
    $ids = [];
    foreach ($results as $r) { assertSame(201, $r['status'], json_encode($r['body'])); $ids[] = $r['body']['data']['id']; }
    assertSame(1, count(array_unique($ids)), 'one order id in all answers: ' . json_encode($ids));
    assertSame(1, count(array_filter($results, fn ($r) => $r['body']['data']['replayed'] === false)), 'exactly one answer is the creation');
    assertSame($n + 1, count_('SELECT COUNT(*) FROM orders'), 'orders');
    assertSame($au + 1, count_('SELECT COUNT(*) FROM audit_logs'), 'audit');
});

check('O9. The key is never returned in the API answer', function () use ($SE1): void {
    $res = send('POST', '/orders', $SE1, orderBody(R1, uuid()));
    assertTrue(!array_key_exists('submissionKey', $res['body']['data']), 'submissionKey not in answer');
});

// ---------------------------------------------------------------- retailers
function shopBody(string $name, ?string $key, array $extra = []): array
{
    return ['shopName' => $name, 'phone' => '9876500001', 'shopType' => 'kirana', 'creditLimit' => 0, 'creditDays' => 0]
        + $extra + ($key === null ? [] : ['submissionKey' => $key]);
}

check('R1. Without a key a retailer is created exactly as before (201)', function () use ($SE1): void {
    $res = send('POST', '/retailers', $SE1, shopBody('Plain Shop', null));
    assertSame(201, $res['status'], json_encode($res['body']));
    assertSame(false, $res['body']['data']['replayed'] ?? false);
    assertSame(SE1, (string) Database::scalar('SELECT sales_executive_id FROM retailers WHERE id = ?', [$res['body']['data']['id']]));
});

check('R2. Same key, same shop sent again: the SAME retailer comes back (replayed) — one row, one code, one audit row, address once', function () use ($SE1): void {
    $key = uuid();
    $n = count_('SELECT COUNT(*) FROM retailers'); $au = count_('SELECT COUNT(*) FROM audit_logs'); $ad = count_('SELECT COUNT(*) FROM retailer_addresses');
    $body = shopBody('Sample Test Mart', $key, ['address' => ['addressLine1' => 'Main road', 'city' => 'Pune', 'latitude' => 18.5, 'longitude' => 73.8, 'accuracy' => 12]]);
    $first = send('POST', '/retailers', $SE1, $body);
    assertSame(201, $first['status'], json_encode($first['body']));
    $again = send('POST', '/retailers', $SE1, shopBody('  sample   test mart ', $key) + ['address' => $body['address']]);
    assertSame(201, $again['status'], json_encode($again['body']));
    assertSame(true, $again['body']['data']['replayed']);
    assertSame($first['body']['data']['id'], $again['body']['data']['id']);
    assertSame($first['body']['data']['code'], $again['body']['data']['code']);
    assertSame($n + 1, count_('SELECT COUNT(*) FROM retailers'));
    assertSame($au + 1, count_('SELECT COUNT(*) FROM audit_logs'));
    assertSame($ad + count_('SELECT COUNT(*) FROM retailer_addresses WHERE retailer_id = ?', [$first['body']['data']['id']]),
        count_('SELECT COUNT(*) FROM retailer_addresses'), 'addresses only from the first save');
    assertTrue(!array_key_exists('submissionKey', $again['body']['data']), 'key not in answer');
});

check('R3. Same key for a different shop name, or by another executive / admin: 409, nothing written', function () use ($SE1, $SE2, $ADMIN): void {
    $key = uuid();
    assertSame(201, send('POST', '/retailers', $SE1, shopBody('First Shop', $key))['status']);
    $n = count_('SELECT COUNT(*) FROM retailers');
    foreach ([[$SE1, shopBody('Second Shop', $key)], [$SE2, shopBody('First Shop', $key)], [$ADMIN, shopBody('First Shop', $key)]] as [$who, $body]) {
        $res = send('POST', '/retailers', $who, $body);
        assertSame(409, $res['status'], json_encode($res['body']));
        assertSame('SUBMISSION_KEY_REUSED', $res['body']['error']['code']);
    }
    assertSame($n, count_('SELECT COUNT(*) FROM retailers'));
});

check('R4. Five identical "Create retailer" taps at the same time: exactly one shop', function () use ($SE1): void {
    $key = uuid();
    $n = count_('SELECT COUNT(*) FROM retailers');
    $results = parallel(5, 'POST', '/retailers', $SE1, shopBody('Race Shop', $key));
    $ids = [];
    foreach ($results as $r) { assertSame(201, $r['status'], json_encode($r['body'])); $ids[] = $r['body']['data']['id']; }
    assertSame(1, count(array_unique($ids)), json_encode($ids));
    assertSame($n + 1, count_('SELECT COUNT(*) FROM retailers'));
});

check('R5. Editing a retailer cannot write a key, and rules are unchanged (driver 403, signed out 401, bad key 422)', function () use ($SE1, $DRIVER): void {
    $id = (string) Database::scalar("SELECT id FROM retailers WHERE shop_name = 'Plain Shop'");
    $res = send('PATCH', "/retailers/$id", $SE1, ['ownerName' => 'Owner', 'submissionKey' => uuid()]);
    assertSame(200, $res['status'], json_encode($res['body']));
    assertSame(null, Database::scalar('SELECT submission_key FROM retailers WHERE id = ?', [$id]), 'still no key');
    assertSame(403, send('POST', '/retailers', $DRIVER, shopBody('X', uuid()))['status']);
    assertSame(401, send('POST', '/retailers', [], shopBody('X', uuid()))['status']);
    assertSame(422, send('POST', '/retailers', $SE1, shopBody('X', 'nope'))['status']);
});

check('R6. Two DIFFERENT keys for two shops with the same name both save (keys are per submission, not a name lock)', function () use ($SE1): void {
    $n = count_('SELECT COUNT(*) FROM retailers');
    assertSame(201, send('POST', '/retailers', $SE1, shopBody('Twin Shop', uuid()))['status']);
    assertSame(201, send('POST', '/retailers', $SE1, shopBody('Twin Shop', uuid()))['status']);
    assertSame($n + 2, count_('SELECT COUNT(*) FROM retailers'));
});

check('H1. The server announces submission-key support (X-SADMS-Submission-Keys: 1) on the lists the forms load first and on both creates', function () use ($SE1): void {
    foreach ([['GET', '/retailers/options', []], ['GET', '/retailers', []], ['POST', '/orders', orderBody(R1, uuid())], ['POST', '/retailers', shopBody('Header Shop', uuid())]] as [$m, $path, $body]) {
        $ch = request($m, $path, $SE1, $body);
        curl_setopt($ch, CURLOPT_HEADER, true);
        $raw = (string) curl_exec($ch);
        $head = substr($raw, 0, (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE));
        assertTrue((int) curl_getinfo($ch, CURLINFO_HTTP_CODE) < 300, "$m $path status " . curl_getinfo($ch, CURLINFO_HTTP_CODE));
        assertTrue(preg_match('/^X-SADMS-Submission-Keys: 1\r?$/mi', $head) === 1, "$m $path carries the header");
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
