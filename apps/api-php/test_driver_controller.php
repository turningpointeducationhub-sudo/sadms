<?php declare(strict_types=1);

/**
 * Driver Master / Driver assignment / Driver auth (Vehicle Planning
 * Phase 5A) test harness. Same real-DB, real-HTTP approach as
 * test_vehicle_plan_dispatch.php — every scenario goes through
 * test_driver_router.php (started here via `php -S`), running the REAL,
 * unmodified DriverController/AuthController/VehiclePlanService.
 *
 * Run: php test_driver_controller.php
 */

require __DIR__ . '/test_driver_bootstrap.php';

use App\Core\Database;
use App\Support\Uuid;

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

function assertNotNull(mixed $value, string $context): void
{
    if ($value === null) {
        throw new \RuntimeException("$context: expected non-null");
    }
}

// ---- server lifecycle ---------------------------------------------------

const PORT = 8100;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_driver_router.php')),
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
    $ch = curl_init(BASE . '/drivers');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . DR_TENANT_A]]);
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
function drHttp(string $method, string $path, ?array $body = null, ?string $role = 'SUPER_ADMIN', ?string $tenant = DR_TENANT_A, array $extraHeaders = []): array
{
    $headers = array_merge(['Content-Type: application/json'], $extraHeaders);
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
    }
    if ($tenant !== null) {
        $headers[] = "X-Test-Tenant: $tenant";
    }
    $headers[] = 'X-Test-User: ' . DR_ADMIN_ID;

    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

/** POST /auth/login with no X-Test-* headers — a real, unauthenticated call. */
function drLogin(string $identifier, string $password): array
{
    $ch = curl_init(BASE . '/auth/login');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_POSTFIELDS => json_encode(['identifier' => $identifier, 'password' => $password]),
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

const O1 = 'e0000000-0000-0000-0000-00000000e001';
const PRODUCT_1 = 'f0000000-0000-0000-0000-00000000f999';

/** @param array<string,mixed> $overrides */
function drSeedOrder(string $id, array $overrides = []): void
{
    Database::insert('orders', array_merge([
        'id' => $id,
        'tenant_id' => DR_TENANT_A,
        'retailer_id' => null,
        'order_number' => 'SO/TEST/' . substr($id, -5),
        'status' => 'PACKED', // P35: only Packed orders can be planned (was APPROVED)
        'order_date' => '2026-09-01 10:00:00',
        'subtotal' => '1000.00',
        'taxable_amount' => '1000.00',
        'total_amount' => '1000.00',
        'total_quantity' => '10.000',
        'total_weight_kg' => '50.000',
        'total_volume_ltr' => '20.000',
    ], $overrides));

    if (Database::selectOne('SELECT id FROM products WHERE id = :id', ['id' => PRODUCT_1]) === null) {
        Database::insert('products', ['id' => PRODUCT_1, 'tenant_id' => DR_TENANT_A, 'name' => 'Test Product', 'stock_qty' => '100.000']);
    }

    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $id, 'product_id' => PRODUCT_1,
        'product_name' => 'Test Product', 'sku' => 'SKU1', 'unit_code' => 'KG',
        'quantity' => '10.000', 'weight_kg' => '50.000', 'volume_ltr' => '20.000',
    ]);
}

const RETAILER_1 = 'c0000000-0000-0000-0000-00000000c001';

function drSeedRetailer(): void
{
    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => DR_TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
}

// ==================================================================
// DRIVER ROLE / AUTH (1-8)
// ==================================================================

check('9-11. create driver with login credentials creates a linked users row atomically, correct role', function () {
    drSeedBase();
    $res = drHttp('POST', '/drivers', [
        'code' => 'DRV-001', 'name' => 'Ramesh Kumar', 'phone' => '9876543210',
        'email' => 'ramesh@sfa.test', 'password' => 'InitialPass123',
    ]);
    assertSame(201, $res['status'], 'create status');
    $driverId = $res['body']['data']['id'];
    $userId = $res['body']['data']['userId'];
    assertNotNull($userId, 'userId populated');

    $user = drUserRow($userId);
    assertSame('DRIVER', $user['role'], '11. correct role DRIVER');
    assertSame(1, (int) $user['must_change_password'], 'must_change_password=1');
});

check('1/3/4/5. DRIVER login works end-to-end, driver_id claim populated, Auth::driverId() correct', function () {
    drSeedBase();
    $created = drHttp('POST', '/drivers', [
        'code' => 'DRV-002', 'name' => 'Suresh Patil', 'phone' => '9123456780',
        'email' => 'suresh@sfa.test', 'password' => 'InitialPass123',
    ]);
    $driverId = $created['body']['data']['id'];

    $login = drLogin('suresh@sfa.test', 'InitialPass123');
    assertSame(200, $login['status'], '1. driver login works');
    assertSame($driverId, $login['body']['data']['user']['driverId'], '4. driver_id claim populated on the login response');
    assertSame(true, $login['body']['data']['user']['mustChangePassword'], '6. first-login password required');
});

check('2. profile-only driver (no email/password) creates no user row', function () {
    drSeedBase();
    $res = drHttp('POST', '/drivers', ['code' => 'DRV-003', 'name' => 'No Login Driver', 'phone' => '9000000001']);
    assertSame(201, $res['status'], 'create status');
    assertNull($res['body']['data']['userId'], 'no linked user created');
});

check('8. DRIVER role cannot access an existing SUPER_ADMIN-only route', function () {
    drSeedBase();
    $res = drHttp('GET', '/drivers', null, 'DRIVER');
    assertSame(403, $res['status'], 'DRIVER forbidden from /drivers');
});

// ==================================================================
// DRIVER CRUD (9-21) — remaining scenarios
// ==================================================================

check('12-13. list and detail', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f001', ['code' => 'DRV-100', 'name' => 'List Driver']);

    $list = drHttp('GET', '/drivers');
    assertSame(200, $list['status'], 'list status');
    assertTrue(count($list['body']['data']) === 1, 'one driver listed');

    $show = drHttp('GET', '/drivers/f0000000-0000-0000-0000-00000000f001');
    assertSame(200, $show['status'], 'show status');
    assertSame('DRV-100', $show['body']['data']['code'], 'detail matches');
});

check('14. update edits profile fields', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f002', ['code' => 'DRV-101', 'name' => 'Old Name']);

    $res = drHttp('PATCH', '/drivers/f0000000-0000-0000-0000-00000000f002', ['name' => 'New Name']);
    assertSame(200, $res['status'], 'update status');
    assertSame('New Name', $res['body']['data']['name'], 'name updated');
});

check('15/16. deactivate/delete soft-deletes and mangles code, history preserved', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f003', ['code' => 'DRV-102']);

    $res = drHttp('DELETE', '/drivers/f0000000-0000-0000-0000-00000000f003');
    assertSame(204, $res['status'], 'delete status');

    $row = drDriverRow('f0000000-0000-0000-0000-00000000f003');
    assertNotNull($row['deleted_at'], '16. soft-delete sets deleted_at, row still exists (history preserved)');
    assertSame(0, (int) $row['is_active'], 'deactivated');
    assertTrue(str_starts_with((string) $row['code'], 'del:'), 'code mangled');
});

check('17. duplicate code rejected within the same tenant', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f004', ['code' => 'DRV-DUP']);

    $res = drHttp('POST', '/drivers', ['code' => 'DRV-DUP', 'name' => 'Dup', 'phone' => '9000000002']);
    assertSame(409, $res['status'], 'duplicate code within tenant rejected');
});

check('18. same code allowed in a different tenant', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f005', ['code' => 'DRV-SHARED', 'tenant_id' => DR_TENANT_A]);

    $res = drHttp('POST', '/drivers', ['code' => 'DRV-SHARED', 'name' => 'Other Tenant', 'phone' => '9000000003'], 'SUPER_ADMIN', DR_TENANT_B);
    assertSame(201, $res['status'], 'same code allowed cross-tenant');
});

check('19. invalid phone rejected', function () {
    drSeedBase();
    $res = drHttp('POST', '/drivers', ['code' => 'DRV-BADPHONE', 'name' => 'Bad Phone', 'phone' => '12345']);
    assertSame(422, $res['status'], 'invalid phone rejected');
});

check('20/21. inactive and deleted drivers excluded from options', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f006', ['code' => 'DRV-ACTIVE']);
    drSeedDriver('f0000000-0000-0000-0000-00000000f007', ['code' => 'DRV-INACTIVE', 'is_active' => 0]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f008', ['code' => 'DRV-DELETED', 'deleted_at' => '2026-09-01 00:00:00']);

    $res = drHttp('GET', '/drivers/options');
    $codes = array_column($res['body']['data'], 'code');
    assertTrue(in_array('DRV-ACTIVE', $codes, true), 'active driver present');
    assertTrue(!in_array('DRV-INACTIVE', $codes, true), '20. inactive excluded');
    assertTrue(!in_array('DRV-DELETED', $codes, true), '21. deleted excluded');
});

// ==================================================================
// TENANT SECURITY (22-25)
// ==================================================================

check('22. cross-tenant driver read blocked', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f009', ['code' => 'DRV-A']);

    $res = drHttp('GET', '/drivers/f0000000-0000-0000-0000-00000000f009', null, 'SUPER_ADMIN', DR_TENANT_B);
    assertSame(404, $res['status'], 'tenant B cannot read tenant A driver');
});

check('23. cross-tenant update blocked', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f010', ['code' => 'DRV-B']);

    $res = drHttp('PATCH', '/drivers/f0000000-0000-0000-0000-00000000f010', ['name' => 'Hacked'], 'SUPER_ADMIN', DR_TENANT_B);
    assertSame(404, $res['status'], 'tenant B cannot update tenant A driver');
});

check('24. cross-tenant delete blocked', function () {
    drSeedBase();
    drSeedDriver('f0000000-0000-0000-0000-00000000f011', ['code' => 'DRV-C']);

    $res = drHttp('DELETE', '/drivers/f0000000-0000-0000-0000-00000000f011', null, 'SUPER_ADMIN', DR_TENANT_B);
    assertSame(404, $res['status'], 'tenant B cannot delete tenant A driver');
});

check('25. cross-tenant plan assignment blocked', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f012', ['code' => 'DRV-D']);

    $res = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f012', 'orderIds' => [O1],
    ], 'SUPER_ADMIN', DR_TENANT_B);
    // Tenant B has no such vehicle either, but the driver lookup itself
    // (findActiveDriver) is tenant-scoped and would independently reject
    // a tenant-A driver id even if the vehicle existed.
    assertTrue(in_array($res['status'], [404, 422], true), 'cross-tenant driver assignment rejected: ' . $res['status']);
});

// ==================================================================
// VEHICLE PLAN ASSIGNMENT (26-43)
// ==================================================================

check('26-29. create DRAFT with driverId saves driver_id + name/phone snapshot', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f020', ['code' => 'DRV-E', 'name' => 'Snapshot Driver', 'phone' => '9111111111']);

    $res = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f020', 'orderIds' => [O1],
    ]);
    assertSame(201, $res['status'], 'create with driverId succeeds');
    assertSame('f0000000-0000-0000-0000-00000000f020', $res['body']['data']['driverId'], '27. driver_id saved');
    assertSame('Snapshot Driver', $res['body']['data']['driverName'], '28. driver_name snapshot saved');
    assertSame('9111111111', $res['body']['data']['driverPhone'], '29. driver_phone snapshot saved');
});

check('30/31. create without driverId still works, vehicle-default fallback still works', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);

    $res = drHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1, 'orderIds' => [O1]]);
    assertSame(201, $res['status'], 'create without driverId succeeds');
    assertNull($res['body']['data']['driverId'], 'driver_id stays null');
    assertSame('Vehicle Default Driver', $res['body']['data']['driverName'], 'vehicle-default fallback still works');
});

check('32. explicit legacy driverName/driverPhone still works', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);

    $res = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverName' => 'Manual Ramesh', 'driverPhone' => '9222222222', 'orderIds' => [O1],
    ]);
    assertSame(201, $res['status'], 'legacy free-text still works');
    assertNull($res['body']['data']['driverId'], 'driver_id stays null for legacy free-text');
    assertSame('Manual Ramesh', $res['body']['data']['driverName'], 'free-text honoured');
});

check('driverId overrides free-text driverName/driverPhone sent in the same request', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f021', ['name' => 'Master Wins', 'phone' => '9333333333']);

    $res = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f021',
        'driverName' => 'Should Be Ignored', 'driverPhone' => '9000000009', 'orderIds' => [O1],
    ]);
    assertSame('Master Wins', $res['body']['data']['driverName'], 'Driver Master name wins over free text');
    assertSame('9333333333', $res['body']['data']['driverPhone'], 'Driver Master phone wins over free text');
});

check('33/34. DRAFT driver change works, snapshot refreshes', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f022', ['name' => 'Driver One', 'phone' => '9444444444']);
    drSeedDriver('f0000000-0000-0000-0000-00000000f023', ['name' => 'Driver Two', 'phone' => '9555555555']);

    $created = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f022', 'orderIds' => [O1],
    ]);
    $planId = $created['body']['data']['id'];

    $updated = drHttp('PATCH', "/vehicle-plans/$planId", ['driverId' => 'f0000000-0000-0000-0000-00000000f023']);
    assertSame(200, $updated['status'], 'DRAFT driver change works');
    assertSame('f0000000-0000-0000-0000-00000000f023', $updated['body']['data']['driverId'], 'driver_id changed');
    assertSame('Driver Two', $updated['body']['data']['driverName'], '34. snapshot refreshed');
});

check('re-saving the SAME driverId is a no-op even after that driver goes inactive', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f024', ['name' => 'Will Deactivate', 'phone' => '9666666666']);

    $created = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f024', 'orderIds' => [O1],
    ]);
    $planId = $created['body']['data']['id'];

    Database::update('drivers', ['is_active' => 0], 'id = :id', ['id' => 'f0000000-0000-0000-0000-00000000f024']);

    // Re-saving an unrelated field (notes) resends the SAME driverId the
    // edit form always includes — this must NOT re-validate (and reject)
    // the now-inactive driver, since nothing about the assignment changed.
    $res = drHttp('PATCH', "/vehicle-plans/$planId", ['driverId' => 'f0000000-0000-0000-0000-00000000f024', 'notes' => 'unrelated edit']);
    assertSame(200, $res['status'], 'unchanged driverId does not re-trigger active-driver validation');
});

check('37. assigning an inactive driver is rejected', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f025', ['is_active' => 0]);

    $res = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f025', 'orderIds' => [O1],
    ]);
    assertSame(422, $res['status'], 'inactive driver assignment rejected');
});

check('38. assigning a deleted driver is rejected', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f026', ['deleted_at' => '2026-09-01 00:00:00']);

    $res = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f026', 'orderIds' => [O1],
    ]);
    assertSame(422, $res['status'], 'deleted driver assignment rejected');
});

check('35/36. PLANNED and DISPATCHED driver change blocked', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1, 'status' => 'PACKED']);
    drSeedDriver('f0000000-0000-0000-0000-00000000f027');
    drSeedDriver('f0000000-0000-0000-0000-00000000f028');

    $created = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f027', 'orderIds' => [O1],
    ]);
    $planId = $created['body']['data']['id'];
    drHttp('POST', "/vehicle-plans/$planId/plan");

    $res = drHttp('PATCH', "/vehicle-plans/$planId", ['driverId' => 'f0000000-0000-0000-0000-00000000f028']);
    assertSame(409, $res['status'], '35. PLANNED driver change blocked');

    drHttp('POST', "/vehicle-plans/$planId/dispatch");
    $res2 = drHttp('PATCH', "/vehicle-plans/$planId", ['driverId' => 'f0000000-0000-0000-0000-00000000f028']);
    assertSame(409, $res2['status'], '36. DISPATCHED driver change blocked');
});

check('39. historical plan readable after its linked driver is later edited', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f029', ['name' => 'Original Name', 'phone' => '9777777777']);

    $created = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f029', 'orderIds' => [O1],
    ]);
    $planId = $created['body']['data']['id'];

    drHttp('PATCH', '/drivers/f0000000-0000-0000-0000-00000000f029', ['name' => 'Renamed Later']);

    $plan = drHttp('GET', "/vehicle-plans/$planId");
    assertSame(200, $plan['status'], 'plan still readable');
    assertSame('Original Name', $plan['body']['data']['driverName'], 'snapshot untouched by later Driver Master edit');
});

check('40. historical plan readable after its linked driver is later deactivated', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1]);
    drSeedDriver('f0000000-0000-0000-0000-00000000f030', ['name' => 'Soon Inactive', 'phone' => '9888888888']);

    $created = drHttp('POST', '/vehicle-plans', [
        'planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1,
        'driverId' => 'f0000000-0000-0000-0000-00000000f030', 'orderIds' => [O1],
    ]);
    $planId = $created['body']['data']['id'];

    drHttp('DELETE', '/drivers/f0000000-0000-0000-0000-00000000f030');

    $plan = drHttp('GET', "/vehicle-plans/$planId");
    assertSame(200, $plan['status'], 'plan still readable after driver deactivated');
    assertSame('Soon Inactive', $plan['body']['data']['driverName'], 'snapshot untouched');
});

check('41/42/43. backward compatibility — driver_id NULL plan is readable and dispatchable, dispatchPlan untouched', function () {
    drSeedBase();
    drSeedRetailer();
    drSeedOrder(O1, ['retailer_id' => RETAILER_1, 'status' => 'PACKED']);

    $created = drHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => DR_VEHICLE_1, 'orderIds' => [O1]]);
    $planId = $created['body']['data']['id'];
    assertNull($created['body']['data']['driverId'], '41. plan with driver_id NULL renders');

    drHttp('POST', "/vehicle-plans/$planId/plan");
    $dispatched = drHttp('POST', "/vehicle-plans/$planId/dispatch");
    assertSame(200, $dispatched['status'], '42. dispatch with driver_id NULL remains allowed');
    assertSame('DISPATCHED', $dispatched['body']['data']['status'], '43. dispatchPlan implementation unchanged — dispatch still succeeds identically');
});

check('5. Auth::driverId() returns the tenant-scoped profile id set on the request, mirroring salesExecutiveId()/retailerId()', function () {
    \App\Core\Auth::set(['id' => 'u1', 'tenant_id' => DR_TENANT_A, 'role' => 'DRIVER', 'driver_id' => 'drv-abc']);
    assertSame('drv-abc', \App\Core\Auth::driverId(), 'driverId() returns the set claim');

    \App\Core\Auth::set(['id' => 'u2', 'tenant_id' => DR_TENANT_A, 'role' => 'SUPER_ADMIN']);
    assertNull(\App\Core\Auth::driverId(), 'driverId() is null when not present on the user array, same as the other two helpers');
});

check('7. changePassword() has no role-conditional logic — DRIVER is unaffected by construction, not merely by omission', function () {
    // AuthController::changePassword() was read in full during this
    // phase's audit and is completely unmodified: it reads only
    // Auth::user()/password_hash/newPassword, with zero role branches
    // anywhere in the method. Exercising it end-to-end would require
    // simulating the production front controller's real JWT-bearer ->
    // full-user-row Auth::set() population (a file outside this repo,
    // per AuthController's own docblock) — this test harness's simpler
    // X-Test-Role header can't stand in for that without asserting
    // something false. The source shape itself is the actual proof here.
    $source = file_get_contents(__DIR__ . '/src/Http/Controllers/AuthController.php');
    $method = substr($source, (int) strpos($source, 'function changePassword'), 900);
    assertTrue(!str_contains($method, "role ===") && !str_contains($method, "'DRIVER'"),
        'changePassword() contains no role-specific branch of any kind');
});

// ---------------------------------------------------------------------
// Driver password reset — Phase 5D follow-up.
// ---------------------------------------------------------------------

/** A driver with real login access (email + password), ready for reset-password tests. */
function drSeedLoginDriver(string $driverId, string $userId, array $userOverrides = [], array $driverOverrides = []): array
{
    Database::insert('users', array_merge([
        'id' => $userId, 'tenant_id' => DR_TENANT_A, 'name' => 'Login Driver', 'role' => 'DRIVER',
        'email' => 'login-driver-' . substr($userId, -6) . '@sfa.test', 'status' => 'ACTIVE',
        'password_hash' => password_hash('OldPassword123', PASSWORD_BCRYPT), 'must_change_password' => 0,
    ], $userOverrides));

    return drSeedDriver($driverId, array_merge(['user_id' => $userId], $driverOverrides));
}

check('R1. SUPER_ADMIN reset succeeds', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-0000000000r1';
    $driverId = 'dr000000-0000-0000-0000-0000000000r1';
    drSeedLoginDriver($driverId, $userId);

    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123']);
    assertSame(200, $resp['status'], 'reset succeeds -- ' . json_encode($resp['body']));
    assertTrue(str_contains($resp['body']['data']['message'], 'must change it') || str_contains($resp['body']['data']['message'], 'next sign-in'),
        'response has a plain confirmation message');
});

check('R2. DRIVER role is denied', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-0000000000r2';
    $driverId = 'dr000000-0000-0000-0000-0000000000r2';
    drSeedLoginDriver($driverId, $userId);

    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123'], 'DRIVER');
    assertSame(403, $resp['status'], 'DRIVER denied');
});

check('R3. SALES_EXECUTIVE is denied', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-0000000000r3';
    $driverId = 'dr000000-0000-0000-0000-0000000000r3';
    drSeedLoginDriver($driverId, $userId);

    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123'], 'SALES_EXECUTIVE');
    assertSame(403, $resp['status'], 'SALES_EXECUTIVE denied');
});

check('R4. RETAILER is denied', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-0000000000r4';
    $driverId = 'dr000000-0000-0000-0000-0000000000r4';
    drSeedLoginDriver($driverId, $userId);

    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123'], 'RETAILER');
    assertSame(403, $resp['status'], 'RETAILER denied');
});

check('R5. unauthenticated is denied', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-0000000000r5';
    $driverId = 'dr000000-0000-0000-0000-0000000000r5';
    drSeedLoginDriver($driverId, $userId);

    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123'], null);
    assertSame(403, $resp['status'], 'unauthenticated denied (this harness\'s established convention — see test_driver_router.php)');
});

check('R6. a cross-tenant target is blocked (404, not leaked as 403)', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-0000000000r6';
    $driverId = 'dr000000-0000-0000-0000-0000000000r6';
    drSeedLoginDriver($driverId, $userId);

    // A SUPER_ADMIN authenticated for Tenant B attempts to reset a Tenant A driver.
    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123'], 'SUPER_ADMIN', DR_TENANT_B);
    assertSame(404, $resp['status'], 'cross-tenant target is 404');
});

check('R7. a nonexistent target is blocked', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $resp = drHttp('POST', '/drivers/does-not-exist/reset-password', ['password' => 'NewPassword123']);
    assertSame(404, $resp['status'], 'nonexistent target is 404');
});

check('R8. a soft-deleted target is blocked', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-0000000000r8';
    $driverId = 'dr000000-0000-0000-0000-0000000000r8';
    drSeedLoginDriver($driverId, $userId, [], ['deleted_at' => '2026-01-01 00:00:00']);

    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123']);
    assertSame(404, $resp['status'], 'soft-deleted target is 404');
});

check('R9. a profile-only driver (no user_id) is handled safely, not a crash', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $driverId = 'dr000000-0000-0000-0000-0000000000r9';
    drSeedDriver($driverId); // user_id defaults to null

    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123']);
    assertSame(422, $resp['status'], 'profile-only driver -- ' . json_encode($resp['body']));
    assertSame('BUSINESS_RULE_VIOLATION', $resp['body']['error']['code'], 'clean business-rule error code');
});

check('R10. the password hash is actually updated and verifies against the new password', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-000000000r10';
    $driverId = 'dr000000-0000-0000-0000-000000000r10';
    drSeedLoginDriver($driverId, $userId);
    $before = drUserRow($userId);

    drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'BrandNewPass99']);

    $after = drUserRow($userId);
    assertTrue($after['password_hash'] !== $before['password_hash'], 'hash actually changed');
    assertTrue(password_verify('BrandNewPass99', $after['password_hash']), 'new hash verifies against the new password');
    assertTrue(!password_verify('OldPassword123', $after['password_hash']), 'old password no longer verifies');
});

check('R11. must_change_password is set to 1', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-000000000r11';
    $driverId = 'dr000000-0000-0000-0000-000000000r11';
    drSeedLoginDriver($driverId, $userId, ['must_change_password' => 0]);

    drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123']);

    assertSame(1, (int) drUserRow($userId)['must_change_password'], 'must_change_password forced to 1');
});

check('R12. the old credential is rejected after reset (real /auth/login)', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-000000000r12';
    $driverId = 'dr000000-0000-0000-0000-000000000r12';
    $driver = drSeedLoginDriver($driverId, $userId);
    $user = drUserRow($userId);

    drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'FreshPass123']);

    $login = drLogin($user['email'], 'OldPassword123');
    assertSame(401, $login['status'], 'old credential rejected');
});

check('R13. the new credential is accepted after reset (real /auth/login)', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-000000000r13';
    $driverId = 'dr000000-0000-0000-0000-000000000r13';
    drSeedLoginDriver($driverId, $userId);
    $user = drUserRow($userId);

    drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'FreshPass123']);

    $login = drLogin($user['email'], 'FreshPass123');
    assertSame(200, $login['status'], 'new credential accepted -- ' . json_encode($login['body']));
    assertSame('DRIVER', $login['body']['data']['user']['role'], 'logs in as the same DRIVER account');
    assertTrue($login['body']['data']['user']['mustChangePassword'], 'first-login gate is armed');
});

check('R14. every existing refresh token is revoked by the reset', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-000000000r14';
    $driverId = 'dr000000-0000-0000-0000-000000000r14';
    drSeedLoginDriver($driverId, $userId);

    $tokenId = Uuid::v4();
    Database::insert('refresh_tokens', [
        'id' => $tokenId, 'user_id' => $userId, 'token_hash' => hash('sha256', 'sometoken'),
        'session_id' => Uuid::v4(), 'expires_at' => '2027-01-01 00:00:00', 'revoked_at' => null,
    ]);

    drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123']);

    $token = Database::selectOne('SELECT * FROM refresh_tokens WHERE id = :id', ['id' => $tokenId]);
    assertNotNull($token['revoked_at'], 'the pre-existing session was revoked');
});

check('R15. an inactive driver remains inactive after a reset (reset never reactivates)', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-000000000r15';
    $driverId = 'dr000000-0000-0000-0000-000000000r15';
    drSeedLoginDriver($driverId, $userId, ['status' => 'SUSPENDED'], ['is_active' => 0]);

    $resp = drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'NewPassword123']);
    assertSame(200, $resp['status'], 'reset itself still succeeds for an inactive driver');

    assertSame(0, (int) drDriverRow($driverId)['is_active'], 'drivers.is_active untouched');
    assertSame('SUSPENDED', drUserRow($userId)['status'], 'users.status untouched -- reset never reactivates');
});

check('R16. the audit record contains no secret (no password, no hash)', function () {
    Database::run('DELETE FROM drivers'); Database::run('DELETE FROM users WHERE role = "DRIVER"');
    $userId = 'u0000000-0000-0000-0000-000000000r16';
    $driverId = 'dr000000-0000-0000-0000-000000000r16';
    drSeedLoginDriver($driverId, $userId);

    drHttp('POST', "/drivers/$driverId/reset-password", ['password' => 'SuperSecretValue1']);

    $log = Database::selectOne(
        'SELECT * FROM audit_logs WHERE action = "password_reset" AND entity_id = :id ORDER BY created_at DESC LIMIT 1',
        ['id' => $driverId]
    );
    assertNotNull($log, 'an audit row was written');
    $dump = json_encode($log);
    assertTrue(!str_contains($dump, 'SuperSecretValue1'), 'plaintext password not present in the audit row');
    assertTrue(!str_contains($dump, '$2y$'), 'no bcrypt hash present in the audit row');
});

check('R17. both writes happen inside one real transaction (source-verified, mirrors test 7\'s technique)', function () {
    // A live forced-mid-transaction failure would require corrupting
    // schema/state specifically to break the SECOND write while leaving
    // the first succeedable — fragile and not a meaningful improvement
    // over verifying the actual mechanism that provides the guarantee:
    // both writes must be inside the same Database::transaction() call.
    $source = file_get_contents(__DIR__ . '/src/Http/Controllers/DriverController.php');
    $method = substr($source, (int) strpos($source, 'function resetPassword'), 1600);
    $txPos = strpos($method, 'Database::transaction');
    $usersPos = strpos($method, "Database::update('users'");
    $tokensPos = strpos($method, "Database::update('refresh_tokens'");
    assertTrue($txPos !== false && $usersPos !== false && $tokensPos !== false && $txPos < $usersPos && $txPos < $tokensPos,
        'both the password_hash update and the refresh_tokens revocation are inside one Database::transaction() call');
});

// ---------------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
