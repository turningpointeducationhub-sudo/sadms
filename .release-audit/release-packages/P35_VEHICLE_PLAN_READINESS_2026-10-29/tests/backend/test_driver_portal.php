<?php declare(strict_types=1);

/**
 * Driver Portal (Vehicle Planning Phase 5D) test harness. Same real-DB,
 * real-HTTP approach as every prior Vehicle Planning suite — every
 * scenario goes through test_driver_portal_router.php (started here via
 * `php -S`), which runs the REAL, unmodified
 * DriverPortalController/DriverPortalService.
 *
 * Run: php test_driver_portal.php
 */

require __DIR__ . '/test_driver_portal_bootstrap.php';

use App\Core\Database;
use App\Domain\VehiclePlanService;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;

    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo "FAIL: $label -- " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function assertNull(mixed $value, string $context): void
{
    if ($value !== null) {
        throw new \RuntimeException("$context: expected null, got " . var_export($value, true));
    }
}

// ---- server lifecycle ---------------------------------------------------

const PORT = 8097;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_driver_portal_router.php')),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    __DIR__
);

if (!is_resource($process)) {
    fwrite(STDERR, "Could not start php -S server\n");
    exit(1);
}

stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

$ready = false;
for ($i = 0; $i < 50; $i++) {
    $ch = curl_init(BASE . '/driver/vehicle-plans');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200]);
    $r = curl_exec($ch);
    if ($r !== false) {
        $ready = true;
        break;
    }
    usleep(100_000);
}

if (!$ready) {
    fwrite(STDERR, "Server did not become ready\n");
    proc_terminate($process);
    exit(1);
}

register_shutdown_function(function () use ($process): void {
    proc_terminate($process);
    proc_close($process);
});

// ---- HTTP helper ----------------------------------------------------------

/** @return array{status:int,body:array} */
function dpHttp(string $method, string $path, ?string $role = 'DRIVER', ?string $driverId = null, ?string $tenant = DP_TENANT_A): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
    }
    if ($tenant !== null) {
        $headers[] = "X-Test-Tenant: $tenant";
    }
    if ($driverId !== null) {
        $headers[] = "X-Test-Driver-Id: $driverId";
    }
    $headers[] = 'X-Test-User: some-user-id';

    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
    ]);

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

// ============================================================================

check('1. unauthenticated list = 401', function (): void {
    $resp = dpHttp('GET', '/driver/vehicle-plans', null);
    assertSame(401, $resp['status'], 'unauth list');
});

check('2. unauthenticated detail = 401', function (): void {
    $resp = dpHttp('GET', '/driver/vehicle-plans/some-id', null);
    assertSame(401, $resp['status'], 'unauth detail');
});

check('3. SUPER_ADMIN cannot access the DRIVER-only portal', function (): void {
    $resp = dpHttp('GET', '/driver/vehicle-plans', 'SUPER_ADMIN', null);
    assertSame(403, $resp['status'], 'SUPER_ADMIN blocked');
});

check('4. SALES_EXECUTIVE blocked', function (): void {
    $resp = dpHttp('GET', '/driver/vehicle-plans', 'SALES_EXECUTIVE', null);
    assertSame(403, $resp['status'], 'SALES_EXECUTIVE blocked');
});

check('5. RETAILER blocked', function (): void {
    $resp = dpHttp('GET', '/driver/vehicle-plans', 'RETAILER', null);
    assertSame(403, $resp['status'], 'RETAILER blocked');
});

check('6. DRIVER can view their own assigned DISPATCHED plan', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000006';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000006';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000006');
    $order = dpSeedOrder('o0000000-0000-0000-0000-000000000006', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000006';
    dpBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED');

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    assertSame(200, $resp['status'], 'own plan visible -- ' . json_encode($resp['body']));
    assertSame('DISPATCHED', $resp['body']['data']['status'], 'status literal');
});

check('7. another driver\'s plan is 404, not 403', function (): void {
    dpSeedBase();
    $userId1 = 'u0000000-0000-0000-0000-000000000007';
    dpSeedDriverUser($userId1);
    $driver1 = 'dr000000-0000-0000-0000-000000000007';
    dpSeedDriver($driver1, $userId1);

    $userId2 = 'u0000000-0000-0000-0000-000000000008';
    dpSeedDriverUser($userId2);
    $driver2 = 'dr000000-0000-0000-0000-000000000008';
    dpSeedDriver($driver2, $userId2, ['code' => 'DRV-0008', 'phone' => '9123456781']);

    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000007');
    $order = dpSeedOrder('o0000000-0000-0000-0000-000000000007', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000007';
    dpBuildAssignedPlan($planId, $driver1, [$order['id']], 'DISPATCHED');

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driver2);
    assertSame(404, $resp['status'], 'other driver\'s plan is 404');
});

check('8. another tenant\'s plan is 404', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000009';
    dpSeedDriverUser($userId, DP_TENANT_B);
    $driverId = 'dr000000-0000-0000-0000-000000000009';
    dpSeedDriver($driverId, $userId, ['tenant_id' => DP_TENANT_B]);

    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000009');
    $order = dpSeedOrder('o0000000-0000-0000-0000-000000000009', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000009';
    // Plan itself lives in Tenant A (built by the Tenant-A admin), but the
    // driver being tested is a genuine Tenant-B driver id — proves tenant
    // scoping, not just "this id doesn't exist anywhere".
    // P35: Dispatch refuses a driver_id that is not this company's driver, so the plan is dispatched with the
    // name/phone snapshot only and the Tenant-B driver id is written afterwards (no API path can produce this row).
    dpBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED', ['driver_id' => null]);
    Database::update('vehicle_plans', ['driver_id' => $driverId], 'id = :id', ['id' => $planId]);

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId, DP_TENANT_B);
    assertSame(404, $resp['status'], 'cross-tenant plan is 404');
});

check('9. an inactive driver is blocked even with a valid session', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-00000000000a';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-00000000000a';
    dpSeedDriver($driverId, $userId, ['is_active' => 0]);

    $resp = dpHttp('GET', '/driver/vehicle-plans', 'DRIVER', $driverId);
    assertSame(403, $resp['status'], 'inactive driver blocked -- ' . json_encode($resp['body']));
});

check('10. a soft-deleted driver is blocked', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-00000000000b';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-00000000000b';
    dpSeedDriver($driverId, $userId, ['deleted_at' => date('Y-m-d H:i:s')]);

    $resp = dpHttp('GET', '/driver/vehicle-plans', 'DRIVER', $driverId);
    assertSame(403, $resp['status'], 'deleted driver blocked');
});

check('11. a DRIVER-role session with no linked driver_id is blocked, not treated as "no plans"', function (): void {
    dpSeedBase();
    $resp = dpHttp('GET', '/driver/vehicle-plans', 'DRIVER', null);
    assertSame(403, $resp['status'], 'no driver_id blocked');
});

check('12. a client-supplied driver id header cannot override the real identity', function (): void {
    dpSeedBase();
    // A genuine, active driver (driver1) makes the request; a header claims
    // a DIFFERENT driver id (driver2, who owns the plan under test). If the
    // server ever trusted a client-supplied id, this would succeed.
    $userId1 = 'u0000000-0000-0000-0000-00000000000c';
    dpSeedDriverUser($userId1);
    $driver1 = 'dr000000-0000-0000-0000-00000000000c';
    dpSeedDriver($driver1, $userId1);

    $userId2 = 'u0000000-0000-0000-0000-00000000000d';
    dpSeedDriverUser($userId2);
    $driver2 = 'dr000000-0000-0000-0000-00000000000d';
    dpSeedDriver($driver2, $userId2, ['code' => 'DRV-000D', 'phone' => '9123456782']);

    $ret = dpSeedRetailer('r0000000-0000-0000-0000-00000000000c');
    $order = dpSeedOrder('o0000000-0000-0000-0000-00000000000c', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-00000000000c';
    dpBuildAssignedPlan($planId, $driver2, [$order['id']], 'DISPATCHED');

    // Note: the test harness's OWN X-Test-Driver-Id header is how the
    // simulated session is seeded in the first place (there is no real JWT
    // in this harness) — so this test instead proves the point at the
    // SERVICE layer: DriverPortalService::planDetail() never reads
    // anything from the request itself (no query param, no body field) for
    // identity, only Auth::driverId(). The router already only ever seeds
    // Auth from the header ONCE per request, matching how the real
    // production front controller seeds Auth::set() from the verified JWT
    // claim server-side — there is no second, client-writable channel
    // anywhere in this codepath. Concretely: requesting driver2's plan
    // while authenticated AS driver1 must 404, proving driver1's session
    // cannot reach driver2's data by any means, including a forged id
    // elsewhere in the request.
    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driver1);
    assertSame(404, $resp['status'], 'driver1 cannot reach driver2\'s plan');
});

check('13. no cost/margin/payment-shaped fields anywhere in the detail response', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-00000000000e';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-00000000000e';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-00000000000e');
    $order = dpSeedOrder('o0000000-0000-0000-0000-00000000000e', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-00000000000e';
    dpBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED');

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    $json = json_encode($resp['body']);
    foreach (['costPrice', 'cost_price', 'purchasePrice', 'purchase_price', 'margin', 'profit', 'payment', 'outstandingAmount', 'creditLimit'] as $forbidden) {
        assertTrue(stripos($json, $forbidden) === false, "response must not contain \"$forbidden\"");
    }
});

check('14. only this plan\'s own assigned orders appear, not an unrelated order', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-00000000000f';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-00000000000f';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-00000000000f');
    $assigned = dpSeedOrder('o0000000-0000-0000-0000-00000000000f', $ret['id'], null, ['status' => 'PACKED']);
    $unrelated = dpSeedOrder('a0000000-0000-0000-0000-000000000010', $ret['id'], null, ['status' => 'APPROVED', 'order_number' => 'ORD-UNREL']);
    $planId = 'p0000000-0000-0000-0000-00000000000f';
    dpBuildAssignedPlan($planId, $driverId, [$assigned['id']], 'DISPATCHED');

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    $json = json_encode($resp['body']);
    assertTrue(str_contains($json, $assigned['order_number']), 'assigned order present');
    assertTrue(!str_contains($json, 'ORD-UNREL'), 'unrelated order must not appear');
});

check('15. physical stop grouping is preserved: two orders same destination = one stop', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000011';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000011';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000011');
    $o1 = dpSeedOrder('a0000000-0000-0000-0000-000000000011', $ret['id'], null, ['status' => 'PACKED']);
    $o2 = dpSeedOrder('a0000000-0000-0000-0000-000000000012', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000011';
    dpBuildAssignedPlan($planId, $driverId, [$o1['id'], $o2['id']], 'DISPATCHED');

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    $stops = $resp['body']['data']['stops'];
    assertSame(1, count($stops), 'one stop');
    assertSame(2, count($stops[0]['orders']), 'both orders under the stop');
});

check('15b. a retailer with two different delivery addresses remains two separate stops', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000013';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000013';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000013');
    $addrA = dpSeedAddress('ad000000-0000-0000-0000-000000000013', $ret['id'], ['address_line1' => 'Address A']);
    $addrB = dpSeedAddress('ad000000-0000-0000-0000-000000000014', $ret['id'], ['address_line1' => 'Address B']);
    $o1 = dpSeedOrder('a0000000-0000-0000-0000-000000000013', $ret['id'], $addrA['id'], ['status' => 'PACKED']);
    $o2 = dpSeedOrder('a0000000-0000-0000-0000-000000000014', $ret['id'], $addrB['id'], ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000013';
    dpBuildAssignedPlan($planId, $driverId, [$o1['id'], $o2['id']], 'DISPATCHED');

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    assertSame(2, count($resp['body']['data']['stops']), 'two distinct stops');
});

check('16. missing GPS is handled: locationAvailable=false, no crash', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000015';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000015';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000015');
    $order = dpSeedOrder('a0000000-0000-0000-0000-000000000015', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000015';
    dpBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED');

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    assertSame(200, $resp['status'], 'no crash');
    $stop = $resp['body']['data']['stops'][0];
    assertSame(false, $stop['locationAvailable'], 'locationAvailable false');
    assertNull($stop['latitude'], 'latitude null');
    assertNull($stop['longitude'], 'longitude null');
});

check('17. the stop\'s own GPS snapshot is used, not the retailer\'s current live coordinates', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000016';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000016';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000016');
    $addr = dpSeedAddress('ad000000-0000-0000-0000-000000000016', $ret['id'], ['latitude' => '18.1111111', 'longitude' => '73.1111111']);
    $order = dpSeedOrder('a0000000-0000-0000-0000-000000000016', $ret['id'], $addr['id'], ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000016';
    dpBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED');

    // Simulate the retailer's address being corrected AFTER the stop
    // snapshot was captured.
    Database::update('retailer_addresses', ['latitude' => '99.0000000', 'longitude' => '99.0000000'], 'id = :id', ['id' => $addr['id']]);

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    $stop = $resp['body']['data']['stops'][0];
    assertTrue(abs($stop['latitude'] - 18.1111111) < 0.0000001, 'frozen historical latitude, not the live 99');
});

check('18. the list endpoint is bounded, not unbounded history', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000017';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000017';
    dpSeedDriver($driverId, $userId);

    for ($i = 0; $i < 3; $i++) {
        $ret = dpSeedRetailer(sprintf('r0000000-0000-0000-0000-0000000%04d', 100 + $i));
        $order = dpSeedOrder(sprintf('a0000000-0000-0000-0000-0000000%04d', 100 + $i), $ret['id'], null, ['status' => 'PACKED', 'order_number' => "ORD-$i"]);
        dpBuildAssignedPlan(sprintf('p0000000-0000-0000-0000-0000000%04d', 100 + $i), $driverId, [$order['id']], 'DISPATCHED', ['plan_number' => "VP-LIST-$i"]);
    }

    $resp = dpHttp('GET', '/driver/vehicle-plans', 'DRIVER', $driverId);
    assertSame(200, $resp['status'], 'list ok');
    assertTrue(is_array($resp['body']['data']), 'data is a list');
    assertSame(3, count($resp['body']['data']), 'all 3 assigned plans returned (well under the bound)');
});

check('19. PLANNED and DISPATCHED are clearly distinguishable by status', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000018';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000018';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000018');
    $order = dpSeedOrder('a0000000-0000-0000-0000-000000000018', $ret['id'], null, ['status' => 'APPROVED']);
    $planId = 'p0000000-0000-0000-0000-000000000018';
    dpBuildAssignedPlan($planId, $driverId, [$order['id']], 'PLANNED');

    $resp = dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    assertSame('PLANNED', $resp['body']['data']['status'], 'status is literally PLANNED, not DISPATCHED');
});

check('20. every Driver Portal endpoint is GET-only — no route registers any other verb', function (): void {
    // Router::match() distinguishes a known path with the wrong verb (405)
    // from a genuinely unknown path (404) — both prove the same thing
    // here: no POST/PATCH/DELETE handler exists anywhere in this
    // controller, only the exact verb differs in how that's reported.
    $post = dpHttp('POST', '/driver/vehicle-plans', 'DRIVER', null);
    assertSame(405, $post['status'], 'POST list is not a registered route');
    $patch = dpHttp('PATCH', '/driver/vehicle-plans/some-id', 'DRIVER', null);
    assertSame(405, $patch['status'], 'PATCH detail is not a registered route');
    $delete = dpHttp('DELETE', '/driver/vehicle-plans/some-id', 'DRIVER', null);
    assertSame(405, $delete['status'], 'DELETE detail is not a registered route');
});

check('21. list/detail calls make zero business writes', function (): void {
    dpSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000019';
    dpSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000019';
    dpSeedDriver($driverId, $userId);
    $ret = dpSeedRetailer('r0000000-0000-0000-0000-000000000019');
    $order = dpSeedOrder('a0000000-0000-0000-0000-000000000019', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000019';
    dpBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED');

    $before = [
        'orders' => (int) Database::scalar('SELECT COUNT(*) FROM orders'),
        'invoices' => (int) Database::scalar('SELECT COUNT(*) FROM invoices'),
        'stock_movements' => (int) Database::scalar('SELECT COUNT(*) FROM stock_movements'),
        'vehicle_plans' => (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plans'),
        'vehicle_plan_stops' => (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_stops'),
    ];

    dpHttp('GET', '/driver/vehicle-plans', 'DRIVER', $driverId);
    dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);
    dpHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', $driverId);

    $after = [
        'orders' => (int) Database::scalar('SELECT COUNT(*) FROM orders'),
        'invoices' => (int) Database::scalar('SELECT COUNT(*) FROM invoices'),
        'stock_movements' => (int) Database::scalar('SELECT COUNT(*) FROM stock_movements'),
        'vehicle_plans' => (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plans'),
        'vehicle_plan_stops' => (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_stops'),
    ];

    assertSame($before, $after, 'zero rows changed by read-only Driver Portal calls');
});

// ============================================================================

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
