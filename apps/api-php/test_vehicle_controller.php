<?php declare(strict_types=1);

/**
 * Vehicle Master (VehicleController) test harness. No PHPUnit in this
 * project — same real-DB, real-code harness every other *_test.php file
 * here uses.
 *
 * Every scenario goes through a REAL HTTP request against
 * test_vehicle_router.php (started here via `php -S`), rather than calling
 * VehicleController in-process. Unlike PaymentService (tested in-process in
 * test_payment_service.php by calling its methods with plain PHP arguments),
 * every VehicleController method reads its payload via $request->all(), and
 * this session already confirmed PHP's CLI SAPI never populates
 * php://input regardless of piped stdin — an in-process `new Request()`
 * would always see an empty body, making it impossible to distinguish "code
 * missing" from "registrationNumber missing" from "negative weight supplied"
 * in-process. A real HTTP server is the only way to exercise this
 * controller's actual validation paths, not just its happy path.
 *
 * Run: php test_vehicle_controller.php
 */

require __DIR__ . '/test_vehicle_bootstrap.php';

use App\Core\Database;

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

// ---- server lifecycle ---------------------------------------------------

const PORT = 8091;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_vehicle_router.php')),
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
    $ch = curl_init(BASE . '/vehicles');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . V_TENANT_A]]);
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
function vHttp(string $method, string $path, ?array $body = null, ?string $role = 'SUPER_ADMIN', ?string $tenant = V_TENANT_A): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
    }
    if ($tenant !== null) {
        $headers[] = "X-Test-Tenant: $tenant";
    }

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

function vBaseVehicle(array $overrides = []): array
{
    return array_merge([
        'code' => 'VEH-001',
        'registrationNumber' => 'MH12AB1234',
        'vehicleType' => 'TRUCK',
        'maxWeightKg' => 1200,
        'maxVolumeLtr' => 800,
        'defaultDriverName' => 'Ramesh Kumar',
        'defaultDriverPhone' => '9876543210',
        'notes' => 'Test vehicle',
    ], $overrides);
}

// ---- scenarios --------------------------------------------------------

check('1. SUPER_ADMIN create vehicle', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle());
    assertSame(201, $res['status'], 'status');
    assertSame('VEH-001', $res['body']['data']['code'] ?? null, 'code');
    assertSame('MH12AB1234', $res['body']['data']['registrationNumber'] ?? null, 'registrationNumber');
    assertSame(1, vCount(), 'row count');
});

check('2. required code', function () {
    vSeedBase();
    $payload = vBaseVehicle();
    unset($payload['code']);
    $res = vHttp('POST', '/vehicles', $payload);
    assertSame(422, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['code']), 'code error present');
});

check('3. required registration', function () {
    vSeedBase();
    $payload = vBaseVehicle();
    unset($payload['registrationNumber']);
    $res = vHttp('POST', '/vehicles', $payload);
    assertSame(422, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['registrationNumber']), 'registrationNumber error present');
});

check('4. duplicate code same tenant rejected', function () {
    vSeedBase();
    vHttp('POST', '/vehicles', vBaseVehicle());
    $res = vHttp('POST', '/vehicles', vBaseVehicle(['registrationNumber' => 'MH12ZZ9999']));
    assertSame(409, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['code']), 'code conflict detail present');
    assertSame(1, vCount(), 'no second row created');
});

check('5. same code different tenant allowed', function () {
    vSeedBase();
    $a = vHttp('POST', '/vehicles', vBaseVehicle(), 'SUPER_ADMIN', V_TENANT_A);
    $b = vHttp('POST', '/vehicles', vBaseVehicle(['registrationNumber' => 'GJ01CD5678']), 'SUPER_ADMIN', V_TENANT_B);
    assertSame(201, $a['status'], 'tenant A status');
    assertSame(201, $b['status'], 'tenant B status');
    assertSame(2, vCount(), 'both rows created');
});

check('6. duplicate registration same tenant rejected', function () {
    vSeedBase();
    vHttp('POST', '/vehicles', vBaseVehicle());
    $res = vHttp('POST', '/vehicles', vBaseVehicle(['code' => 'VEH-002']));
    assertSame(409, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['registrationNumber']), 'registrationNumber conflict detail present');
    assertSame(1, vCount(), 'no second row created');
});

check('7. same registration different tenant allowed', function () {
    vSeedBase();
    $a = vHttp('POST', '/vehicles', vBaseVehicle(), 'SUPER_ADMIN', V_TENANT_A);
    $b = vHttp('POST', '/vehicles', vBaseVehicle(['code' => 'VEH-TENANT-B']), 'SUPER_ADMIN', V_TENANT_B);
    assertSame(201, $a['status'], 'tenant A status');
    assertSame(201, $b['status'], 'tenant B status');
    assertSame(2, vCount(), 'both rows created');
});

check('8. negative weight rejected', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle(['maxWeightKg' => -5]));
    assertSame(422, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['maxWeightKg']), 'maxWeightKg error present');
    assertSame(0, vCount(), 'no row created');
});

check('9. negative volume rejected', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle(['maxVolumeLtr' => -1]));
    assertSame(422, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['maxVolumeLtr']), 'maxVolumeLtr error present');
});

check('10. zero capacity allowed', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle(['maxWeightKg' => 0, 'maxVolumeLtr' => 0]));
    assertSame(201, $res['status'], 'status');
    // json_encode() drops the trailing .0 on a whole-number float, so
    // json_decode() hands back an int here — cast before comparing, same as
    // every other JSON-round-trip assertion in this codebase's test suites.
    assertSame(0.0, (float) ($res['body']['data']['maxWeightKg'] ?? null), 'maxWeightKg');
    assertSame(0.0, (float) ($res['body']['data']['maxVolumeLtr'] ?? null), 'maxVolumeLtr');
});

check('11. decimal capacity preserved exactly', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle(['maxWeightKg' => 1234.567, 'maxVolumeLtr' => 89.125]));
    assertSame(201, $res['status'], 'status');
    assertSame(1234.567, $res['body']['data']['maxWeightKg'] ?? null, 'maxWeightKg exact');
    assertSame(89.125, $res['body']['data']['maxVolumeLtr'] ?? null, 'maxVolumeLtr exact');
});

check('12. valid optional driver', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle(['defaultDriverName' => 'Suresh', 'defaultDriverPhone' => '9123456780']));
    assertSame(201, $res['status'], 'status');
    assertSame('Suresh', $res['body']['data']['defaultDriverName'] ?? null, 'driver name');
    assertSame('9123456780', $res['body']['data']['defaultDriverPhone'] ?? null, 'driver phone');
});

check('13. invalid driver phone rejected', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle(['defaultDriverPhone' => '12345']));
    assertSame(422, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['defaultDriverPhone']), 'defaultDriverPhone error present');
});

check('14. update vehicle', function () {
    vSeedBase();
    $created = vHttp('POST', '/vehicles', vBaseVehicle());
    $id = $created['body']['data']['id'];

    $res = vHttp('PATCH', "/vehicles/$id", ['vehicleType' => 'TEMPO', 'maxWeightKg' => 500]);
    assertSame(200, $res['status'], 'status');
    assertSame('TEMPO', $res['body']['data']['vehicleType'] ?? null, 'vehicleType updated');
    assertSame(500.0, (float) ($res['body']['data']['maxWeightKg'] ?? null), 'maxWeightKg updated');
    assertSame('VEH-001', $res['body']['data']['code'] ?? null, 'code unchanged');
});

check('15. list tenant scoped', function () {
    vSeedBase();
    vHttp('POST', '/vehicles', vBaseVehicle(), 'SUPER_ADMIN', V_TENANT_A);
    vHttp('POST', '/vehicles', vBaseVehicle(['code' => 'VEH-B']), 'SUPER_ADMIN', V_TENANT_B);

    $res = vHttp('GET', '/vehicles', null, 'SUPER_ADMIN', V_TENANT_A);
    assertSame(200, $res['status'], 'status');
    assertSame(1, count($res['body']['data'] ?? []), 'only tenant A row returned');
    assertSame('VEH-001', $res['body']['data'][0]['code'] ?? null, 'correct row');
});

check('16. search', function () {
    vSeedBase();
    vHttp('POST', '/vehicles', vBaseVehicle(['code' => 'FINDME-01']));
    vHttp('POST', '/vehicles', vBaseVehicle(['code' => 'OTHER-02', 'registrationNumber' => 'KA05XY1111']));

    $res = vHttp('GET', '/vehicles?search=FINDME');
    assertSame(200, $res['status'], 'status');
    assertSame(1, count($res['body']['data'] ?? []), 'only matching row');
    assertSame('FINDME-01', $res['body']['data'][0]['code'] ?? null, 'correct row');
});

check('17. options active-only', function () {
    vSeedBase();
    $created = vHttp('POST', '/vehicles', vBaseVehicle());
    $id = $created['body']['data']['id'];
    vHttp('POST', '/vehicles', vBaseVehicle(['code' => 'VEH-INACTIVE', 'registrationNumber' => 'DL01AB0000', 'isActive' => false]));

    $res = vHttp('GET', '/vehicles/options');
    assertSame(200, $res['status'], 'status');
    $codes = array_column($res['body']['data'] ?? [], 'code');
    assertTrue(in_array('VEH-001', $codes, true), 'active vehicle present');
    assertTrue(!in_array('VEH-INACTIVE', $codes, true), 'inactive vehicle excluded');
});

check('18. soft delete', function () {
    vSeedBase();
    $created = vHttp('POST', '/vehicles', vBaseVehicle());
    $id = $created['body']['data']['id'];

    $res = vHttp('DELETE', "/vehicles/$id");
    assertSame(204, $res['status'], 'status');

    $row = vRow($id);
    assertTrue($row['deleted_at'] !== null, 'deleted_at set');
    assertSame(0, (int) $row['is_active'], 'is_active cleared');
    assertTrue(str_starts_with((string) $row['code'], 'del:'), 'code mangled');
    assertTrue(str_starts_with((string) $row['registration_number'], 'del:'), 'registration mangled');
});

check('19. soft-deleted vehicle excluded from active list/options', function () {
    vSeedBase();
    $created = vHttp('POST', '/vehicles', vBaseVehicle());
    $id = $created['body']['data']['id'];
    vHttp('DELETE', "/vehicles/$id");

    $list = vHttp('GET', '/vehicles');
    assertSame(0, count($list['body']['data'] ?? []), 'excluded from list');

    $options = vHttp('GET', '/vehicles/options');
    assertSame(0, count($options['body']['data'] ?? []), 'excluded from options');

    $show = vHttp('GET', "/vehicles/$id");
    assertSame(404, $show['status'], 'show returns 404 after delete');
});

check('20. another tenant cannot access/update/delete vehicle', function () {
    vSeedBase();
    $created = vHttp('POST', '/vehicles', vBaseVehicle(), 'SUPER_ADMIN', V_TENANT_A);
    $id = $created['body']['data']['id'];

    $show = vHttp('GET', "/vehicles/$id", null, 'SUPER_ADMIN', V_TENANT_B);
    assertSame(404, $show['status'], 'cross-tenant show is 404');

    $update = vHttp('PATCH', "/vehicles/$id", ['vehicleType' => 'HACKED'], 'SUPER_ADMIN', V_TENANT_B);
    assertSame(404, $update['status'], 'cross-tenant update is 404');

    $delete = vHttp('DELETE', "/vehicles/$id", null, 'SUPER_ADMIN', V_TENANT_B);
    assertSame(404, $delete['status'], 'cross-tenant delete is 404');

    $row = vRow($id);
    assertTrue($row['deleted_at'] === null, 'row untouched by tenant B attempts');
});

check('21. RETAILER cannot mutate', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle(), 'RETAILER', V_TENANT_A);
    assertSame(403, $res['status'], 'create forbidden');
    assertSame(0, vCount(), 'no row created');
});

check('22. SALES_EXECUTIVE cannot mutate', function () {
    vSeedBase();
    $res = vHttp('POST', '/vehicles', vBaseVehicle(), 'SALES_EXECUTIVE', V_TENANT_A);
    assertSame(403, $res['status'], 'create forbidden');
    assertSame(0, vCount(), 'no row created');
});

// ---- summary --------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
