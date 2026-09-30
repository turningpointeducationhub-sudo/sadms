<?php declare(strict_types=1);

/**
 * Delivery Stops / Retailer GPS Snapshots (Vehicle Planning Phase 5B) test
 * harness. Same real-DB, real-HTTP approach as test_vehicle_plan_dispatch.php
 * — every scenario goes through test_vehicle_plan_stops_router.php (started
 * here via `php -S`), which runs the REAL, unmodified
 * VehiclePlanController/VehiclePlanService.
 *
 * Run: php test_vehicle_plan_stops.php
 */

require __DIR__ . '/test_vehicle_plan_stops_bootstrap.php';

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

const PORT = 8098;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_vehicle_plan_stops_router.php')),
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
    $ch = curl_init(BASE . '/vehicle-plans');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . SP_TENANT_A]]);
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
function spHttp(string $method, string $path, ?array $body = null, ?string $role = 'SUPER_ADMIN', ?string $tenant = SP_TENANT_A): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
    }
    if ($tenant !== null) {
        $headers[] = "X-Test-Tenant: $tenant";
    }
    $headers[] = 'X-Test-User: ' . SP_ADMIN_ID;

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

/** Create a DRAFT plan holding the given order ids. @return string planId */
function spCreatePlan(array $orderIds, array $overrides = []): string
{
    $created = spHttp('POST', '/vehicle-plans', array_merge([
        'planDate' => '2026-09-10',
        'vehicleId' => SP_VEHICLE_1,
        'orderIds' => $orderIds,
    ], $overrides));
    assertSame(201, $created['status'], 'setup: plan create must succeed -- ' . json_encode($created['body']));

    return $created['body']['data']['id'];
}

// ============================================================================

// ---- Group 1: stop creation & grouping -----------------------------------

check('1. adding one order creates exactly one stop', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000001');
    $addr = spSeedAddress('ad000000-0000-0000-0000-000000000001', $ret['id']);
    $order = spSeedOrder('o0000000-0000-0000-0000-000000000001', $ret['id'], $addr['id']);

    $planId = spCreatePlan([$order['id']]);
    $stops = spStopRows($planId);

    assertSame(1, count($stops), 'stop count');
    assertSame($addr['id'], $stops[0]['stop_key'], 'stop_key = delivery_address_id');
    assertSame($addr['id'], $stops[0]['delivery_address_id'], 'delivery_address_id column');
});

check('2. order without delivery_address_id falls back to retailer_id as stop_key', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000002');
    $order = spSeedOrder('o0000000-0000-0000-0000-000000000002', $ret['id'], null);

    $planId = spCreatePlan([$order['id']]);
    $stops = spStopRows($planId);

    assertSame(1, count($stops), 'stop count');
    assertSame($ret['id'], $stops[0]['stop_key'], 'stop_key = retailer_id');
    assertNull($stops[0]['delivery_address_id'], 'delivery_address_id column stays null');
});

check('3. two orders, same retailer + same address, group into ONE stop', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000003');
    $addr = spSeedAddress('ad000000-0000-0000-0000-000000000003', $ret['id']);
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000003', $ret['id'], $addr['id']);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-000000000004', $ret['id'], $addr['id']);

    $planId = spCreatePlan([$o1['id'], $o2['id']]);
    $stops = spStopRows($planId);

    assertSame(1, count($stops), 'stop count');
    $vpo1 = spVpoRow($planId, $o1['id']);
    $vpo2 = spVpoRow($planId, $o2['id']);
    assertSame($stops[0]['id'], $vpo1['vehicle_plan_stop_id'], 'order 1 linked to the stop');
    assertSame($stops[0]['id'], $vpo2['vehicle_plan_stop_id'], 'order 2 linked to the same stop');
});

check('4. two orders, same retailer, DIFFERENT address, become TWO stops', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000005');
    $addrA = spSeedAddress('ad000000-0000-0000-0000-000000000005', $ret['id'], ['address_line1' => 'Address A']);
    $addrB = spSeedAddress('ad000000-0000-0000-0000-000000000006', $ret['id'], ['address_line1' => 'Address B']);
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000005', $ret['id'], $addrA['id']);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-000000000006', $ret['id'], $addrB['id']);

    $planId = spCreatePlan([$o1['id'], $o2['id']]);
    $stops = spStopRows($planId);

    assertSame(2, count($stops), 'two distinct stops');
});

check('5. two orders, same retailer, BOTH missing address, group into ONE stop', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000007');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000007', $ret['id'], null);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-000000000008', $ret['id'], null);

    $planId = spCreatePlan([$o1['id'], $o2['id']]);
    $stops = spStopRows($planId);

    assertSame(1, count($stops), 'one stop (both fall back to the same retailer_id key)');
});

check('6. two orders for different retailers create two stops in add order', function (): void {
    spSeedBase();
    $ret1 = spSeedRetailer('r0000000-0000-0000-0000-000000000009');
    $ret2 = spSeedRetailer('r0000000-0000-0000-0000-00000000000a');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000009', $ret1['id'], null);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-00000000000a', $ret2['id'], null);

    $planId = spCreatePlan([$o1['id'], $o2['id']]);
    $stops = spStopRows($planId);

    assertSame(2, count($stops), 'two stops');
    assertSame(1, (int) $stops[0]['sequence_no'], 'first stop sequence');
    assertSame(2, (int) $stops[1]['sequence_no'], 'second stop sequence');
});

// ---- Group 2: snapshot-once semantics --------------------------------------

check('7. a stop snapshot is captured once and is NOT refreshed by a later order joining it', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-00000000000b', ['shop_name' => 'Original Name']);
    $o1 = spSeedOrder('o0000000-0000-0000-0000-00000000000b', $ret['id'], null);

    $planId = spCreatePlan([$o1['id']]);
    $stopsBefore = spStopRows($planId);
    assertSame('Original Name', $stopsBefore[0]['retailer_name'], 'stop captured original name');

    // Rename the retailer directly (simulating a Retailer Master edit
    // between the two adds), then add a second order for the SAME retailer
    // (no address on either — same stop_key).
    Database::update('retailers', ['shop_name' => 'Renamed Later'], 'id = :id', ['id' => $ret['id']]);
    $o2 = spSeedOrder('a0000000-0000-0000-0000-00000000000c', $ret['id'], null);
    $added = spHttp('POST', "/vehicle-plans/$planId/orders", ['orderId' => $o2['id']]);
    assertSame(201, $added['status'], 'add second order -- ' . json_encode($added['body']));

    $stopsAfter = spStopRows($planId);
    assertSame(1, count($stopsAfter), 'still exactly one stop');
    assertSame('Original Name', $stopsAfter[0]['retailer_name'], 'stop snapshot NOT refreshed');

    // But the per-order vehicle_plan_orders snapshot for order 2 DOES use
    // the fresh name — existing Phase 2 behaviour, untouched.
    $vpo2 = spVpoRow($planId, $o2['id']);
    assertSame('Renamed Later', $vpo2['retailer_name'], 'per-order snapshot still refreshes normally');
});

// ---- Group 3: empty-stop cleanup -------------------------------------------

check('8. removing the only order linked to a stop hard-deletes the stop', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-00000000000d');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-00000000000d', $ret['id'], null);

    $planId = spCreatePlan([$o1['id']]);
    assertSame(1, count(spStopRows($planId)), 'stop exists before removal');

    $removed = spHttp('DELETE', "/vehicle-plans/$planId/orders/{$o1['id']}");
    assertSame(204, $removed['status'], 'remove order');

    assertSame(0, count(spStopRows($planId)), 'stop hard-deleted once empty');
});

check('9. removing one of two orders sharing a stop keeps the stop', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-00000000000e');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-00000000000e', $ret['id'], null);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-00000000000f', $ret['id'], null);

    $planId = spCreatePlan([$o1['id'], $o2['id']]);
    assertSame(1, count(spStopRows($planId)), 'one shared stop');

    $removed = spHttp('DELETE', "/vehicle-plans/$planId/orders/{$o1['id']}");
    assertSame(204, $removed['status'], 'remove one order');

    $stops = spStopRows($planId);
    assertSame(1, count($stops), 'stop still exists');

    $vpo2 = spVpoRow($planId, $o2['id']);
    assertSame($stops[0]['id'], $vpo2['vehicle_plan_stop_id'], 'remaining order still linked');
});

check('10. re-adding a fully-removed order creates a NEW stop id, not reusing the old one', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000010');
    $o1 = spSeedOrder('a0000000-0000-0000-0000-000000000010', $ret['id'], null);

    $planId = spCreatePlan([$o1['id']]);
    $oldStopId = spStopRows($planId)[0]['id'];

    spHttp('DELETE', "/vehicle-plans/$planId/orders/{$o1['id']}");
    assertSame(0, count(spStopRows($planId)), 'stop deleted after removal');

    $readded = spHttp('POST', "/vehicle-plans/$planId/orders", ['orderId' => $o1['id']]);
    assertSame(201, $readded['status'], 're-add order -- ' . json_encode($readded['body']));

    $newStops = spStopRows($planId);
    assertSame(1, count($newStops), 'one stop again');
    assertTrue($newStops[0]['id'] !== $oldStopId, 'new stop has a different id than the deleted one');
});

// ---- Group 4: read API (detail()) ------------------------------------------

check('11. detail() returns a stops array grouping order ids correctly', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000011');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000011', $ret['id'], null);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-000000000012', $ret['id'], null);

    $planId = spCreatePlan([$o1['id'], $o2['id']]);
    $detail = spHttp('GET', "/vehicle-plans/$planId");
    assertSame(200, $detail['status'], 'get detail');

    $stops = $detail['body']['data']['stops'];
    assertSame(1, count($stops), 'one stop in response');
    assertSame(2, count($stops[0]['orderIds']), 'both order ids grouped under the stop');
    assertTrue(in_array($o1['id'], $stops[0]['orderIds'], true), 'order 1 present');
    assertTrue(in_array($o2['id'], $stops[0]['orderIds'], true), 'order 2 present');
});

check('12. detail() orders array shape is unchanged aside from the approved Phase 6C/6E3 additions', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000013');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000013', $ret['id'], null);

    $planId = spCreatePlan([$o1['id']]);
    $detail = spHttp('GET', "/vehicle-plans/$planId");

    $orderRow = $detail['body']['data']['orders'][0];
    // Original Phase 3 shape plus deliveredAt/latestEvent/needsReconciliation
    // (Vehicle Planning Phase 6C, Admin Delivery Progress), podStatus
    // (Vehicle Planning Phase 6E3, Admin POD Review), and previousPlanNumber
    // (Vehicle Planning Phase 7E3G, Admin re-plan clarity) — all intentional,
    // approved additions, not regressions. This assertion still locks the
    // shape against any FUTURE unintended field drift.
    $expectedKeys = ['sequence', 'orderId', 'orderNumber', 'status', 'retailer', 'route', 'area',
        'deliveryAddress', 'amount', 'quantity', 'weightKg', 'volumeLtr',
        'deliveredAt', 'latestEvent', 'needsReconciliation', 'podStatus', 'previousPlanNumber'];
    sort($expectedKeys);
    $actualKeys = array_keys($orderRow);
    sort($actualKeys);
    assertSame($expectedKeys, $actualKeys, 'orders[] row keys unchanged aside from the approved Phase 6C/6E3 fields');
});

check('13. stop with valid coordinates returns them as floats', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000014');
    $addr = spSeedAddress('ad000000-0000-0000-0000-000000000014', $ret['id'], ['latitude' => '19.0760000', 'longitude' => '72.8777000']);
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000014', $ret['id'], $addr['id']);

    $planId = spCreatePlan([$o1['id']]);
    $detail = spHttp('GET', "/vehicle-plans/$planId");
    $stop = $detail['body']['data']['stops'][0];

    assertTrue(abs($stop['latitude'] - 19.076) < 0.0001, 'latitude round-trips');
    assertTrue(abs($stop['longitude'] - 72.8777) < 0.0001, 'longitude round-trips');
});

// ---- Group 5: coordinate validation ----------------------------------------

check('14. (0,0) coordinates are normalized to null (no-GPS-fix placeholder)', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000015');
    $addr = spSeedAddress('ad000000-0000-0000-0000-000000000015', $ret['id'], ['latitude' => '0.0000000', 'longitude' => '0.0000000']);
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000015', $ret['id'], $addr['id']);

    $planId = spCreatePlan([$o1['id']]);
    $stops = spStopRows($planId);
    assertNull($stops[0]['latitude'], 'lat normalized to null');
    assertNull($stops[0]['longitude'], 'lng normalized to null');
});

check('15. out-of-range coordinates are normalized to null', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000016');
    $addr = spSeedAddress('ad000000-0000-0000-0000-000000000016', $ret['id'], ['latitude' => '200.0000000', 'longitude' => '72.0000000']);
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000016', $ret['id'], $addr['id']);

    $planId = spCreatePlan([$o1['id']]);
    $stops = spStopRows($planId);
    assertNull($stops[0]['latitude'], 'out-of-range lat normalized to null');
    assertNull($stops[0]['longitude'], 'out-of-range lng normalized to null (paired)');
});

check('16. missing address (no delivery_address_id) yields null coordinates on the stop', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000017');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000017', $ret['id'], null);

    $planId = spCreatePlan([$o1['id']]);
    $stops = spStopRows($planId);
    assertNull($stops[0]['latitude'], 'no address -> null lat');
    assertNull($stops[0]['longitude'], 'no address -> null lng');
    assertNull($stops[0]['delivery_address_id'], 'no address -> null delivery_address_id');
});

// ---- Group 6: stop resequencing endpoint -----------------------------------

check('17. PATCH stops/sequence reorders stop sequence_no', function (): void {
    spSeedBase();
    $ret1 = spSeedRetailer('r0000000-0000-0000-0000-000000000018');
    $ret2 = spSeedRetailer('r0000000-0000-0000-0000-000000000019');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000018', $ret1['id'], null);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-000000000019', $ret2['id'], null);

    $planId = spCreatePlan([$o1['id'], $o2['id']]);
    $stops = spStopRows($planId);
    [$stopA, $stopB] = [$stops[0]['id'], $stops[1]['id']];

    $resequenced = spHttp('PATCH', "/vehicle-plans/$planId/stops/sequence", ['stopIds' => [$stopB, $stopA]]);
    assertSame(200, $resequenced['status'], 'resequence stops');

    $after = spStopRows($planId);
    assertSame($stopB, $after[0]['id'], 'stop B now first');
    assertSame($stopA, $after[1]['id'], 'stop A now second');
});

check('18. stop resequence rejects a duplicate stop id', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-00000000001a');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-00000000001a', $ret['id'], null);

    $planId = spCreatePlan([$o1['id']]);
    $stopId = spStopRows($planId)[0]['id'];

    $resequenced = spHttp('PATCH', "/vehicle-plans/$planId/stops/sequence", ['stopIds' => [$stopId, $stopId]]);
    assertSame(422, $resequenced['status'], 'duplicate stop id rejected');
});

check('19. stop resequence rejects an incomplete list', function (): void {
    spSeedBase();
    $ret1 = spSeedRetailer('r0000000-0000-0000-0000-00000000001b');
    $ret2 = spSeedRetailer('r0000000-0000-0000-0000-00000000001c');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-00000000001b', $ret1['id'], null);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-00000000001c', $ret2['id'], null);

    $planId = spCreatePlan([$o1['id'], $o2['id']]);
    $stopId = spStopRows($planId)[0]['id'];

    $resequenced = spHttp('PATCH', "/vehicle-plans/$planId/stops/sequence", ['stopIds' => [$stopId]]);
    assertSame(422, $resequenced['status'], 'incomplete list rejected');
});

check('20. stop resequence is blocked once the plan is PLANNED (not DRAFT)', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-00000000001d');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-00000000001d', $ret['id'], null, ['status' => 'PACKED']);

    $planId = spCreatePlan([$o1['id']]);
    $stopId = spStopRows($planId)[0]['id'];

    $planned = spHttp('POST', "/vehicle-plans/$planId/plan");
    assertSame(200, $planned['status'], 'transition to PLANNED');

    $resequenced = spHttp('PATCH', "/vehicle-plans/$planId/stops/sequence", ['stopIds' => [$stopId]]);
    assertSame(409, $resequenced['status'], 'blocked once not DRAFT');
});

check('21. stop resequence requires authentication', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-00000000001e');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-00000000001e', $ret['id'], null);
    $planId = spCreatePlan([$o1['id']]);
    $stopId = spStopRows($planId)[0]['id'];

    $resp = spHttp('PATCH', "/vehicle-plans/$planId/stops/sequence", ['stopIds' => [$stopId]], null, null);
    assertSame(403, $resp['status'], 'unauthenticated request rejected');
});

check('22. stop resequence rejects a non-SUPER_ADMIN role', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-00000000001f');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-00000000001f', $ret['id'], null);
    $planId = spCreatePlan([$o1['id']]);
    $stopId = spStopRows($planId)[0]['id'];

    $resp = spHttp('PATCH', "/vehicle-plans/$planId/stops/sequence", ['stopIds' => [$stopId]], 'SALES_EXECUTIVE');
    assertSame(403, $resp['status'], 'wrong role rejected');
});

// ---- Group 7: re-resolution on reactivation --------------------------------

check('23. re-adding an order whose delivery_address_id changed while removed attaches to the NEW stop', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000020');
    $addrA = spSeedAddress('ad000000-0000-0000-0000-000000000020', $ret['id']);
    $addrB = spSeedAddress('ad000000-0000-0000-0000-000000000021', $ret['id'], ['address_line1' => 'New Address']);
    $o1 = spSeedOrder('a0000000-0000-0000-0000-000000000020', $ret['id'], $addrA['id']);

    $planId = spCreatePlan([$o1['id']]);
    $stopA = spStopRows($planId)[0]['id'];

    spHttp('DELETE', "/vehicle-plans/$planId/orders/{$o1['id']}");
    assertSame(0, count(spStopRows($planId)), 'stop A cleaned up');

    // Simulate the order's delivery address having been changed elsewhere
    // (e.g. via the Orders screen) while it sat outside any plan.
    Database::update('orders', ['delivery_address_id' => $addrB['id']], 'id = :id', ['id' => $o1['id']]);

    $readded = spHttp('POST', "/vehicle-plans/$planId/orders", ['orderId' => $o1['id']]);
    assertSame(201, $readded['status'], 're-add after address change -- ' . json_encode($readded['body']));

    $stops = spStopRows($planId);
    assertSame(1, count($stops), 'one stop');
    assertSame($addrB['id'], $stops[0]['delivery_address_id'], 'new stop keyed on the NEW address');
    assertTrue($stops[0]['id'] !== $stopA, 'a genuinely different stop id than before');
});

// ---- Group 8: regression — dispatch/lifecycle unaffected by stops ---------

check('24. dispatch still succeeds end-to-end with stop rows present', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000022');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000022', $ret['id'], null, ['status' => 'PACKED']);

    $planId = spCreatePlan([$o1['id']]);
    assertSame(1, count(spStopRows($planId)), 'stop exists');

    $planned = spHttp('POST', "/vehicle-plans/$planId/plan");
    assertSame(200, $planned['status'], 'plan');

    $dispatched = spHttp('POST', "/vehicle-plans/$planId/dispatch");
    assertSame(200, $dispatched['status'], 'dispatch succeeds -- ' . json_encode($dispatched['body']));
    assertSame('DISPATCHED', $dispatched['body']['data']['status'], 'plan is DISPATCHED');

    // Stop rows are untouched by dispatch — dispatch never mutates
    // vehicle_plan_stops, by design (Phase 4 protected code, unmodified).
    assertSame(1, count(spStopRows($planId)), 'stop still present after dispatch');
});

check('25. cancel() does not error with stop rows present', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000023');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000023', $ret['id'], null);

    $planId = spCreatePlan([$o1['id']]);
    $cancelled = spHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => 'Test cancellation']);
    assertSame(200, $cancelled['status'], 'cancel succeeds');
    assertSame('CANCELLED', $cancelled['body']['data']['status'], 'plan is CANCELLED');
});

// ---- Group 9: cross-tenant isolation ---------------------------------------

check('26. a stop cannot be resequenced through a different tenant\'s session', function (): void {
    spSeedBase();
    $ret = spSeedRetailer('r0000000-0000-0000-0000-000000000024');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000024', $ret['id'], null);
    $planId = spCreatePlan([$o1['id']]);
    $stopId = spStopRows($planId)[0]['id'];

    $resp = spHttp('PATCH', "/vehicle-plans/$planId/stops/sequence", ['stopIds' => [$stopId]], 'SUPER_ADMIN', SP_TENANT_B);
    assertSame(404, $resp['status'], 'plan not found under a different tenant');
});

// ---- Group 10: sequence numbering & MAX+1 correctness ----------------------

check('27. adding a third distinct-retailer order assigns stop sequence_no = 3', function (): void {
    spSeedBase();
    $ret1 = spSeedRetailer('r0000000-0000-0000-0000-000000000025');
    $ret2 = spSeedRetailer('r0000000-0000-0000-0000-000000000026');
    $ret3 = spSeedRetailer('r0000000-0000-0000-0000-000000000027');
    $o1 = spSeedOrder('o0000000-0000-0000-0000-000000000025', $ret1['id'], null);
    $o2 = spSeedOrder('o0000000-0000-0000-0000-000000000026', $ret2['id'], null);
    $o3 = spSeedOrder('o0000000-0000-0000-0000-000000000027', $ret3['id'], null);

    $planId = spCreatePlan([$o1['id'], $o2['id'], $o3['id']]);
    $stops = spStopRows($planId);

    assertSame(3, count($stops), 'three stops');
    assertSame([1, 2, 3], array_map(static fn ($s) => (int) $s['sequence_no'], $stops), 'sequential 1..3');
});

// ============================================================================

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
