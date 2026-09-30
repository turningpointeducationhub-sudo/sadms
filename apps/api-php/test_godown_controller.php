<?php declare(strict_types=1);

/**
 * Godown / Dispatch Location (Vehicle Planning Phase 5E) test harness.
 * Same real-DB, real-HTTP approach as every prior Vehicle Planning suite —
 * every scenario goes through test_godown_router.php (started here via
 * `php -S`), which runs the REAL, unmodified
 * GodownController/VehiclePlanService/DriverPortalService.
 *
 * Run: php test_godown_controller.php
 */

require __DIR__ . '/test_godown_bootstrap.php';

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

const PORT = 8096;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_godown_router.php')),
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
    $ch = curl_init(BASE . '/godowns');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . GD_TENANT_A]]);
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
function gdHttp(string $method, string $path, ?array $body = null, ?string $role = 'SUPER_ADMIN', ?string $tenant = GD_TENANT_A, ?string $driverId = null): array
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
    $headers[] = 'X-Test-User: ' . GD_ADMIN_ID;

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

// ============================================================================
// Godown Master
// ============================================================================

check('1. SUPER_ADMIN can create a godown', function (): void {
    gdSeedBase();
    $resp = gdHttp('POST', '/godowns', ['code' => 'GDN-1', 'name' => 'Main Warehouse', 'address' => '1 Depot Road']);
    assertSame(201, $resp['status'], 'create -- ' . json_encode($resp['body']));
    assertSame('GDN-1', $resp['body']['data']['code'], 'code echoed');
    assertTrue($resp['body']['data']['isActive'], 'active by default');
});

check('2. edit updates name/address', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000002');
    $resp = gdHttp('PATCH', "/godowns/{$g['id']}", ['name' => 'Renamed Godown']);
    assertSame(200, $resp['status'], 'edit -- ' . json_encode($resp['body']));
    assertSame('Renamed Godown', $resp['body']['data']['name'], 'name updated');
});

check('3. deactivate sets isActive=false', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000003');
    $resp = gdHttp('PATCH', "/godowns/{$g['id']}", ['isActive' => false]);
    assertSame(false, $resp['body']['data']['isActive'], 'deactivated');
});

check('4. duplicate code within the same tenant is rejected', function (): void {
    gdSeedBase();
    gdSeedGodown('f0000000-0000-0000-0000-000000000004', ['code' => 'DUP-1']);
    $resp = gdHttp('POST', '/godowns', ['code' => 'DUP-1', 'name' => 'Second']);
    assertSame(409, $resp['status'], 'duplicate code rejected');
});

check('5. the same code is allowed in a different tenant', function (): void {
    gdSeedBase();
    gdSeedGodown('f0000000-0000-0000-0000-000000000005', ['code' => 'SHARED-1', 'tenant_id' => GD_TENANT_A]);
    $resp = gdHttp('POST', '/godowns', ['code' => 'SHARED-1', 'name' => 'Tenant B Godown'], 'SUPER_ADMIN', GD_TENANT_B);
    assertSame(201, $resp['status'], 'cross-tenant same code allowed -- ' . json_encode($resp['body']));
});

check('6. cross-tenant read/update/delete are all blocked (404)', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000006', ['tenant_id' => GD_TENANT_A]);
    assertSame(404, gdHttp('GET', "/godowns/{$g['id']}", null, 'SUPER_ADMIN', GD_TENANT_B)['status'], 'cross-tenant read');
    assertSame(404, gdHttp('PATCH', "/godowns/{$g['id']}", ['name' => 'x'], 'SUPER_ADMIN', GD_TENANT_B)['status'], 'cross-tenant update');
    assertSame(404, gdHttp('DELETE', "/godowns/{$g['id']}", null, 'SUPER_ADMIN', GD_TENANT_B)['status'], 'cross-tenant delete');
});

check('7. GPS is optional — a godown with no coordinates is created successfully', function (): void {
    gdSeedBase();
    $resp = gdHttp('POST', '/godowns', ['code' => 'NOGPS-1', 'name' => 'No GPS Yet']);
    assertSame(201, $resp['status'], 'create without GPS -- ' . json_encode($resp['body']));
    assertNull($resp['body']['data']['latitude'], 'latitude null');
    assertNull($resp['body']['data']['longitude'], 'longitude null');
});

check('8. latitude without longitude is rejected (must be both or neither)', function (): void {
    gdSeedBase();
    $resp = gdHttp('POST', '/godowns', ['code' => 'PARTIAL-1', 'name' => 'Partial', 'latitude' => 18.52]);
    assertSame(422, $resp['status'], 'partial pair rejected');
});

check('9. out-of-range latitude is rejected', function (): void {
    gdSeedBase();
    $resp = gdHttp('POST', '/godowns', ['code' => 'BADLAT-1', 'name' => 'Bad Lat', 'latitude' => 200, 'longitude' => 73.85]);
    assertSame(422, $resp['status'], 'out-of-range latitude rejected');
});

check('10. out-of-range longitude is rejected', function (): void {
    gdSeedBase();
    $resp = gdHttp('POST', '/godowns', ['code' => 'BADLNG-1', 'name' => 'Bad Lng', 'latitude' => 18.52, 'longitude' => 400]);
    assertSame(422, $resp['status'], 'out-of-range longitude rejected');
});

check('11. (0, 0) is rejected as an invalid/unavailable location', function (): void {
    gdSeedBase();
    $resp = gdHttp('POST', '/godowns', ['code' => 'ZERO-1', 'name' => 'Zero Zero', 'latitude' => 0, 'longitude' => 0]);
    assertSame(422, $resp['status'], '(0,0) rejected');
});

check('12. setting a new default clears the previous default', function (): void {
    gdSeedBase();
    $g1 = gdSeedGodown('f0000000-0000-0000-0000-000000000012', ['is_default' => 1]);
    $g2 = gdSeedGodown('f0000000-0000-0000-0000-000000000013');

    $resp = gdHttp('PATCH', "/godowns/{$g2['id']}", ['isDefault' => true]);
    assertSame(200, $resp['status'], 'set new default');

    assertSame(0, (int) gdGodownRow($g1['id'])['is_default'], 'old default cleared');
    assertSame(1, (int) gdGodownRow($g2['id'])['is_default'], 'new default set');
});

check('13. two sequential default-set calls leave exactly one default (invariant holds under repeated switching)', function (): void {
    gdSeedBase();
    $g1 = gdSeedGodown('f0000000-0000-0000-0000-000000000014');
    $g2 = gdSeedGodown('f0000000-0000-0000-0000-000000000015');
    $g3 = gdSeedGodown('f0000000-0000-0000-0000-000000000016');

    gdHttp('PATCH', "/godowns/{$g1['id']}", ['isDefault' => true]);
    gdHttp('PATCH', "/godowns/{$g2['id']}", ['isDefault' => true]);
    gdHttp('PATCH', "/godowns/{$g3['id']}", ['isDefault' => true]);

    $defaultCount = (int) Database::scalar(
        'SELECT COUNT(*) FROM godowns WHERE tenant_id = :t AND is_default = 1',
        ['t' => GD_TENANT_A]
    );
    assertSame(1, $defaultCount, 'exactly one default after repeated switching');
    assertSame(1, (int) gdGodownRow($g3['id'])['is_default'], 'the LAST one set is the current default');
});

check('14. deactivating the current default clears its own default flag, promotes nobody', function (): void {
    gdSeedBase();
    $g1 = gdSeedGodown('f0000000-0000-0000-0000-000000000017', ['is_default' => 1]);
    $g2 = gdSeedGodown('f0000000-0000-0000-0000-000000000018');

    $resp = gdHttp('PATCH', "/godowns/{$g1['id']}", ['isActive' => false]);
    assertSame(200, $resp['status'], 'deactivate the default');

    assertSame(0, (int) gdGodownRow($g1['id'])['is_default'], 'its own default flag cleared');
    assertSame(0, (int) gdGodownRow($g2['id'])['is_default'], 'no auto-promotion of another godown');
});

check('15. soft-delete mangles the code, freeing it for reuse', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000019', ['code' => 'REUSE-1']);
    $resp = gdHttp('DELETE', "/godowns/{$g['id']}");
    assertSame(204, $resp['status'], 'soft delete');

    $row = gdGodownRow($g['id']);
    assertNotNull($row['deleted_at'], 'deleted_at set');
    assertTrue(str_starts_with((string) $row['code'], 'del:'), 'code mangled');

    $reuse = gdHttp('POST', '/godowns', ['code' => 'REUSE-1', 'name' => 'Reused Code']);
    assertSame(201, $reuse['status'], 'code reused successfully -- ' . json_encode($reuse['body']));
});

check('16. role isolation: DRIVER/SALES_EXECUTIVE/RETAILER/unauthenticated are all denied', function (): void {
    gdSeedBase();
    assertSame(403, gdHttp('GET', '/godowns', null, 'DRIVER')['status'], 'DRIVER denied');
    assertSame(403, gdHttp('GET', '/godowns', null, 'SALES_EXECUTIVE')['status'], 'SALES_EXECUTIVE denied');
    assertSame(403, gdHttp('GET', '/godowns', null, 'RETAILER')['status'], 'RETAILER denied');
    assertSame(401, gdHttp('GET', '/godowns', null, null)['status'], 'unauthenticated denied');
});

check('17. options() returns only active, non-deleted godowns', function (): void {
    gdSeedBase();
    gdSeedGodown('f0000000-0000-0000-0000-000000000020', ['code' => 'ACT-1']);
    gdSeedGodown('f0000000-0000-0000-0000-000000000021', ['code' => 'INACT-1', 'is_active' => 0]);
    gdSeedGodown('f0000000-0000-0000-0000-000000000022', ['code' => 'DEL-1', 'deleted_at' => date('Y-m-d H:i:s')]);

    $resp = gdHttp('GET', '/godowns/options');
    $codes = array_column($resp['body']['data'], 'code');
    assertTrue(in_array('ACT-1', $codes, true), 'active included');
    assertTrue(!in_array('INACT-1', $codes, true), 'inactive excluded');
    assertTrue(!in_array('DEL-1', $codes, true), 'deleted excluded');
});

// ============================================================================
// Vehicle Plan + Godown
// ============================================================================

check('18. creating a plan with godownId snapshots name/address/lat/lng correctly', function (): void {
    gdSeedBase();
    gdSetAdmin();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000030', [
        'name' => 'Central Warehouse', 'address' => '99 Depot Lane', 'latitude' => '19.0760000', 'longitude' => '72.8777000',
    ]);
    $resp = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g['id'], 'orderIds' => []]);
    assertSame(201, $resp['status'], 'create with godown -- ' . json_encode($resp['body']));
    $data = $resp['body']['data'];
    assertSame($g['id'], $data['godownId'], 'godownId saved');
    assertSame('Central Warehouse', $data['dispatchLocationName'], 'name snapshotted');
    assertSame('99 Depot Lane', $data['dispatchAddress'], 'address snapshotted');
    assertTrue(abs($data['dispatchLatitude'] - 19.076) < 0.0001, 'latitude snapshotted as a number');
    assertTrue(abs($data['dispatchLongitude'] - 72.8777) < 0.0001, 'longitude snapshotted as a number');
});

check('19. creating a plan WITHOUT godownId still works (legacy-shaped)', function (): void {
    gdSeedBase();
    $resp = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'orderIds' => []]);
    assertSame(201, $resp['status'], 'create without godown -- ' . json_encode($resp['body']));
    assertNull($resp['body']['data']['godownId'], 'godownId null');
    assertNull($resp['body']['data']['dispatchLocationName'], 'no snapshot');
});

check('20. a cross-tenant godownId is rejected', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000031', ['tenant_id' => GD_TENANT_B]);
    $resp = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g['id'], 'orderIds' => []]);
    assertSame(422, $resp['status'], 'cross-tenant godown rejected -- ' . json_encode($resp['body']));
});

check('21. an inactive godown cannot be newly assigned', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000032', ['is_active' => 0]);
    $resp = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g['id'], 'orderIds' => []]);
    assertSame(422, $resp['status'], 'inactive godown rejected');
});

check('22. a soft-deleted godown cannot be newly assigned', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000033', ['deleted_at' => date('Y-m-d H:i:s')]);
    $resp = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g['id'], 'orderIds' => []]);
    assertSame(422, $resp['status'], 'deleted godown rejected');
});

check('23. DRAFT: godown can be changed', function (): void {
    gdSeedBase();
    $g1 = gdSeedGodown('f0000000-0000-0000-0000-000000000034', ['name' => 'Godown One']);
    $g2 = gdSeedGodown('f0000000-0000-0000-0000-000000000035', ['name' => 'Godown Two']);
    $created = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g1['id'], 'orderIds' => []]);
    $planId = $created['body']['data']['id'];

    $resp = gdHttp('PATCH', "/vehicle-plans/$planId", ['godownId' => $g2['id']]);
    assertSame(200, $resp['status'], 'change godown -- ' . json_encode($resp['body']));
    assertSame('Godown Two', $resp['body']['data']['dispatchLocationName'], 'snapshot refreshed to the new godown');
});

check('24. DRAFT: explicit null clears the FK and every snapshot field together', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000036');
    $created = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g['id'], 'orderIds' => []]);
    $planId = $created['body']['data']['id'];

    $resp = gdHttp('PATCH', "/vehicle-plans/$planId", ['godownId' => null]);
    assertSame(200, $resp['status'], 'clear godown -- ' . json_encode($resp['body']));
    $data = $resp['body']['data'];
    assertNull($data['godownId'], 'FK cleared');
    assertNull($data['dispatchLocationName'], 'name cleared');
    assertNull($data['dispatchAddress'], 'address cleared');
    assertNull($data['dispatchLatitude'], 'latitude cleared');
    assertNull($data['dispatchLongitude'], 'longitude cleared');
});

check('25. omitting godownId entirely on PATCH preserves the existing assignment and snapshot', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000037', ['name' => 'Stays Assigned']);
    $created = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g['id'], 'orderIds' => []]);
    $planId = $created['body']['data']['id'];

    $resp = gdHttp('PATCH', "/vehicle-plans/$planId", ['notes' => 'unrelated field edit']);
    assertSame(200, $resp['status'], 'unrelated edit -- ' . json_encode($resp['body']));
    assertSame($g['id'], $resp['body']['data']['godownId'], 'godownId still present');
    assertSame('Stays Assigned', $resp['body']['data']['dispatchLocationName'], 'snapshot still present');
});

check('26. PLANNED freezes the whole plan, including godown (409, not a silent no-op)', function (): void {
    gdSeedBase();
    gdSetAdmin();
    $ret = gdSeedRetailer('r0000000-0000-0000-0000-000000000038');
    $order = gdSeedOrder('a0000000-0000-0000-0000-000000000038', $ret['id'], null, ['status' => 'APPROVED']);
    $g1 = gdSeedGodown('f0000000-0000-0000-0000-000000000038');
    $g2 = gdSeedGodown('f0000000-0000-0000-0000-000000000039');
    $created = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g1['id'], 'orderIds' => [$order['id']]]);
    $planId = $created['body']['data']['id'];
    gdHttp('POST', "/vehicle-plans/$planId/plan");

    $resp = gdHttp('PATCH', "/vehicle-plans/$planId", ['godownId' => $g2['id']]);
    assertSame(409, $resp['status'], 'PLANNED blocks godown change');
});

check('27. DISPATCHED freezes godown the same way', function (): void {
    gdSeedBase();
    gdSetAdmin();
    $ret = gdSeedRetailer('r0000000-0000-0000-0000-000000000040');
    $order = gdSeedOrder('a0000000-0000-0000-0000-000000000040', $ret['id'], null, ['status' => 'PACKED']);
    $g1 = gdSeedGodown('f0000000-0000-0000-0000-000000000040');
    $g2 = gdSeedGodown('f0000000-0000-0000-0000-000000000041');
    $created = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g1['id'], 'orderIds' => [$order['id']]]);
    $planId = $created['body']['data']['id'];
    gdHttp('POST', "/vehicle-plans/$planId/plan");
    $dispatched = gdHttp('POST', "/vehicle-plans/$planId/dispatch");
    assertSame(200, $dispatched['status'], 'dispatch succeeds with a godown present -- ' . json_encode($dispatched['body']));

    $resp = gdHttp('PATCH', "/vehicle-plans/$planId", ['godownId' => $g2['id']]);
    assertSame(409, $resp['status'], 'DISPATCHED blocks godown change');
});

check('28. the plan\'s godown snapshot is stable after the Godown Master row is edited', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000042', ['name' => 'Original Name', 'address' => 'Original Address']);
    $created = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g['id'], 'orderIds' => []]);
    $planId = $created['body']['data']['id'];

    Database::update('godowns', ['name' => 'Renamed Later', 'address' => 'New Address'], 'id = :id', ['id' => $g['id']]);

    $resp = gdHttp('GET', "/vehicle-plans/$planId");
    assertSame('Original Name', $resp['body']['data']['dispatchLocationName'], 'snapshot NOT refreshed from the live godown row');
    assertSame('Original Address', $resp['body']['data']['dispatchAddress'], 'address snapshot also stable');
});

check('29. the plan\'s godown snapshot survives deactivation of that godown', function (): void {
    gdSeedBase();
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000043', ['name' => 'Still Shown']);
    $created = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'godownId' => $g['id'], 'orderIds' => []]);
    $planId = $created['body']['data']['id'];

    Database::update('godowns', ['is_active' => 0], 'id = :id', ['id' => $g['id']]);

    $resp = gdHttp('GET', "/vehicle-plans/$planId");
    assertSame(200, $resp['status'], 'plan still readable -- ' . json_encode($resp['body']));
    assertSame('Still Shown', $resp['body']['data']['dispatchLocationName'], 'snapshot still shown despite deactivation');
});

check('30. a legacy plan (godown_id NULL) remains fully readable, no crash', function (): void {
    gdSeedBase();
    $resp = gdHttp('POST', '/vehicle-plans', ['planDate' => '2026-09-10', 'vehicleId' => GD_VEHICLE_1, 'orderIds' => []]);
    $planId = $resp['body']['data']['id'];

    $detail = gdHttp('GET', "/vehicle-plans/$planId");
    assertSame(200, $detail['status'], 'legacy-shaped plan readable');
    assertNull($detail['body']['data']['godownId'], 'godownId null, no invented value');
});

// ============================================================================
// Driver Portal — startingLocation
// ============================================================================

check('31. the assigned driver sees the correct startingLocation for their own plan', function (): void {
    gdSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000050';
    gdSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000050';
    gdSeedDriver($driverId, $userId);
    $ret = gdSeedRetailer('r0000000-0000-0000-0000-000000000050');
    $order = gdSeedOrder('a0000000-0000-0000-0000-000000000050', $ret['id'], null, ['status' => 'PACKED']);
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000050', ['name' => 'Driver Start Point', 'address' => 'Depot Ave']);
    $planId = 'p0000000-0000-0000-0000-000000000050';
    gdBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED', ['godown_id' => $g['id'], 'dispatch_location_name' => 'Driver Start Point', 'dispatch_address' => 'Depot Ave', 'dispatch_latitude' => '18.5200000', 'dispatch_longitude' => '73.8500000']);

    $resp = gdHttp('GET', "/driver/vehicle-plans/$planId", null, 'DRIVER', GD_TENANT_A, $driverId);
    assertSame(200, $resp['status'], 'own plan -- ' . json_encode($resp['body']));
    $loc = $resp['body']['data']['startingLocation'];
    assertNotNull($loc, 'startingLocation present');
    assertSame('Driver Start Point', $loc['name'], 'name correct');
    assertSame('Depot Ave', $loc['address'], 'address correct');
    assertTrue($loc['locationAvailable'], 'GPS available');
});

check('32. a legacy plan with no godown shows startingLocation=null (never invented)', function (): void {
    gdSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000051';
    gdSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000051';
    gdSeedDriver($driverId, $userId);
    $ret = gdSeedRetailer('r0000000-0000-0000-0000-000000000051');
    $order = gdSeedOrder('a0000000-0000-0000-0000-000000000051', $ret['id'], null, ['status' => 'PACKED']);
    $planId = 'p0000000-0000-0000-0000-000000000051';
    gdBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED');

    $resp = gdHttp('GET', "/driver/vehicle-plans/$planId", null, 'DRIVER', GD_TENANT_A, $driverId);
    assertNull($resp['body']['data']['startingLocation'], 'startingLocation is null, not invented');
});

check('33. an unowned plan is still 404 even with a godown present (regression)', function (): void {
    gdSeedBase();
    $userId1 = 'u0000000-0000-0000-0000-000000000052';
    gdSeedDriverUser($userId1);
    $driver1 = 'dr000000-0000-0000-0000-000000000052';
    gdSeedDriver($driver1, $userId1);
    $userId2 = 'u0000000-0000-0000-0000-000000000053';
    gdSeedDriverUser($userId2);
    $driver2 = 'dr000000-0000-0000-0000-000000000053';
    gdSeedDriver($driver2, $userId2, ['code' => 'DRV-0053', 'phone' => '9123456781']);

    $ret = gdSeedRetailer('r0000000-0000-0000-0000-000000000052');
    $order = gdSeedOrder('a0000000-0000-0000-0000-000000000052', $ret['id'], null, ['status' => 'PACKED']);
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000052');
    $planId = 'p0000000-0000-0000-0000-000000000052';
    gdBuildAssignedPlan($planId, $driver1, [$order['id']], 'DISPATCHED', ['godown_id' => $g['id']]);

    $resp = gdHttp('GET', "/driver/vehicle-plans/$planId", null, 'DRIVER', GD_TENANT_A, $driver2);
    assertSame(404, $resp['status'], 'other driver\'s plan is 404');
});

check('34. the Driver Portal startingLocation DTO contains only name/address/lat/lng/locationAvailable', function (): void {
    gdSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000054';
    gdSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000054';
    gdSeedDriver($driverId, $userId);
    $ret = gdSeedRetailer('r0000000-0000-0000-0000-000000000054');
    $order = gdSeedOrder('a0000000-0000-0000-0000-000000000054', $ret['id'], null, ['status' => 'PACKED']);
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000054');
    $planId = 'p0000000-0000-0000-0000-000000000054';
    gdBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED', ['godown_id' => $g['id'], 'dispatch_location_name' => 'X', 'dispatch_address' => 'Y', 'dispatch_latitude' => '18.5', 'dispatch_longitude' => '73.8']);

    $resp = gdHttp('GET', "/driver/vehicle-plans/$planId", null, 'DRIVER', GD_TENANT_A, $driverId);
    $keys = array_keys($resp['body']['data']['startingLocation']);
    sort($keys);
    assertSame(['address', 'latitude', 'locationAvailable', 'longitude', 'name'], $keys, 'exact minimal DTO shape');
});

check('35. locationAvailable is false when the godown has no captured coordinates', function (): void {
    gdSeedBase();
    $userId = 'u0000000-0000-0000-0000-000000000055';
    gdSeedDriverUser($userId);
    $driverId = 'dr000000-0000-0000-0000-000000000055';
    gdSeedDriver($driverId, $userId);
    $ret = gdSeedRetailer('r0000000-0000-0000-0000-000000000055');
    $order = gdSeedOrder('a0000000-0000-0000-0000-000000000055', $ret['id'], null, ['status' => 'PACKED']);
    // The plan references a real godown row (vehicle_plans.godown_id has a foreign key to godowns in production and
    // here): a godown that genuinely has no captured coordinates, matching the plan's own dispatch snapshot below.
    $g = gdSeedGodown('f0000000-0000-0000-0000-000000000055', ['name' => 'No GPS Godown', 'address' => null, 'latitude' => null, 'longitude' => null]);
    $planId = 'p0000000-0000-0000-0000-000000000055';
    gdBuildAssignedPlan($planId, $driverId, [$order['id']], 'DISPATCHED', ['godown_id' => $g['id'], 'dispatch_location_name' => 'No GPS Godown', 'dispatch_address' => null, 'dispatch_latitude' => null, 'dispatch_longitude' => null]);

    $resp = gdHttp('GET', "/driver/vehicle-plans/$planId", null, 'DRIVER', GD_TENANT_A, $driverId);
    $loc = $resp['body']['data']['startingLocation'];
    assertNotNull($loc, 'startingLocation present (name was set)');
    assertTrue($loc['locationAvailable'] === false, 'locationAvailable false');
});

// ============================================================================

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
