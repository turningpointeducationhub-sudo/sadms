<?php declare(strict_types=1);

/**
 * Vehicle Plan (Phase 2) test harness. No PHPUnit in this project — same
 * real-DB, real-code harness every other *_test.php file here uses.
 *
 * Every scenario goes through a REAL HTTP request against
 * test_vehicle_plan_router.php (started here via `php -S`) — same reasoning
 * as test_vehicle_controller.php: every VehiclePlanController method exits
 * via Response::json()/created()/noContent(), so only a real HTTP response
 * can observe a success path, and several endpoints take a JSON body.
 *
 * Run: php test_vehicle_plan_controller.php
 */

require __DIR__ . '/test_vehicle_plan_bootstrap.php';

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

const PORT = 8098;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_vehicle_plan_router.php')),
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
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . VP_TENANT_A]]);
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
function vpHttp(string $method, string $path, ?array $body = null, ?string $role = 'SUPER_ADMIN', ?string $tenant = VP_TENANT_A): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
    }
    if ($tenant !== null) {
        $headers[] = "X-Test-Tenant: $tenant";
    }
    $headers[] = 'X-Test-User: ' . VP_ADMIN_ID;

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

function vpCreatePlan(array $overrides = []): array
{
    return vpHttp('POST', '/vehicle-plans', array_merge([
        'planDate' => '2026-09-10',
        'vehicleId' => VP_VEHICLE_1,
    ], $overrides));
}

// Test-local order id constants — hex-only so the `orderId` field passes
// Validator's `uuid` rule wherever it's checked (addOrder(), unlike
// create()'s array field, does validate the format).
const ORDER_1 = 'e0000000-0000-0000-0000-00000000e001';
const ORDER_2 = 'e0000000-0000-0000-0000-00000000e002';
const ORDER_3 = 'e0000000-0000-0000-0000-00000000e003';
const ORDER_TENANT_B = 'e0000000-0000-0000-0000-00000000e0b1';

// ==================================================================
// ELIGIBILITY
// ==================================================================

check('1-2. PACKED orders are eligible; APPROVED (not packed yet) is not (P35)', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['status' => 'APPROVED']);
    vpSeedOrder(ORDER_2, ['status' => 'PACKED', 'order_number' => 'SO/TEST/E002']);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders');
    assertSame(200, $res['status'], 'status');
    $ids = array_column($res['body']['data'], 'orderId');
    assertTrue(!in_array(ORDER_1, $ids, true), 'APPROVED order not listed');
    assertTrue(in_array(ORDER_2, $ids, true), 'PACKED order present');
});

check('3-5. PENDING/DISPATCHED/CANCELLED orders are excluded', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['status' => 'PENDING']);
    vpSeedOrder(ORDER_2, ['status' => 'DISPATCHED', 'order_number' => 'SO/TEST/E002']);
    vpSeedOrder(ORDER_3, ['status' => 'CANCELLED', 'order_number' => 'SO/TEST/E003']);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders');
    assertSame(0, count($res['body']['data']), 'none eligible');
});

check('6. actively-assigned order is excluded', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpCreatePlan(['orderIds' => [ORDER_1]]);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders');
    assertSame(0, count($res['body']['data']), 'assigned order excluded');
});

check('7. a released order becomes eligible again', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    vpHttp('DELETE', "/vehicle-plans/$planId/orders/" . ORDER_1);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders');
    assertSame(1, count($res['body']['data']), 'released order eligible again');
});

check('8. tenant isolation', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['tenant_id' => VP_TENANT_A]);
    // vpSeedBase() already inserts VP_TENANT_B — no extra seeding needed.
    $res = vpHttp('GET', '/vehicle-plans/eligible-orders', null, 'SUPER_ADMIN', VP_TENANT_B);
    assertSame(0, count($res['body']['data']), 'tenant B sees none of tenant A\'s orders');
});

check('9-10. route and area filters', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['retailer_id' => VP_RETAILER_1]); // route 1 / area 1
    vpSeedOrder(ORDER_2, ['retailer_id' => VP_RETAILER_2, 'order_number' => 'SO/TEST/E002']); // route 2 / area 2

    $byRoute = vpHttp('GET', '/vehicle-plans/eligible-orders?routeId=' . VP_ROUTE_1);
    assertSame(1, count($byRoute['body']['data']), 'route filter narrows to one');
    assertSame(ORDER_1, $byRoute['body']['data'][0]['orderId'], 'correct order for route filter');

    $byArea = vpHttp('GET', '/vehicle-plans/eligible-orders?areaId=' . VP_AREA_2);
    assertSame(1, count($byArea['body']['data']), 'area filter narrows to one');
    assertSame(ORDER_2, $byArea['body']['data'][0]['orderId'], 'correct order for area filter');
});

check('11. salesperson filter', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['sales_executive_id' => VP_SE_ID]);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders?salesExecutiveId=' . VP_SE_ID);
    assertSame(1, count($res['body']['data']), 'matches assigned salesperson');

    $none = vpHttp('GET', '/vehicle-plans/eligible-orders?salesExecutiveId=' . VP_TENANT_B);
    assertSame(0, count($none['body']['data']), 'no match for a different salesperson id');
});

check('12. retailer filter', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['retailer_id' => VP_RETAILER_1]);
    vpSeedOrder(ORDER_2, ['retailer_id' => VP_RETAILER_2, 'order_number' => 'SO/TEST/E002']);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders?retailerId=' . VP_RETAILER_2);
    assertSame(1, count($res['body']['data']), 'only that retailer\'s order');
    assertSame(ORDER_2, $res['body']['data'][0]['orderId'], 'correct order');
});

check('13. search by order number / retailer name / code', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['order_number' => 'SO/FINDME/001']);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/OTHER/002']);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders?search=FINDME');
    assertSame(1, count($res['body']['data']), 'search narrows to one');
    assertSame(ORDER_1, $res['body']['data'][0]['orderId'], 'correct order found');
});

check('14. pagination', function () {
    vpSeedBase();
    for ($i = 1; $i <= 3; $i++) {
        vpSeedOrder(sprintf('e0000000-0000-0000-0000-00000000e%03d', $i), ['order_number' => "SO/TEST/E00$i"]);
    }

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders?perPage=2&page=1');
    assertSame(2, count($res['body']['data']), 'page 1 has 2');
    assertSame(3, $res['body']['meta']['total'], 'total is 3');
    assertSame(2, $res['body']['meta']['totalPages'], 'two pages');
});

// ==================================================================
// CREATE
// ==================================================================

check('15. creates a DRAFT plan', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    assertSame(201, $res['status'], 'status');
    assertSame('DRAFT', $res['body']['data']['status'], 'status is DRAFT');
});

check('16. plan numbering is correct and increments', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002']);

    $first = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $second = vpCreatePlan(['orderIds' => [ORDER_2]]);

    assertTrue((bool) preg_match('#^VP/\d{4}-\d{2}/00001$#', $first['body']['data']['planNumber']), 'first plan number format');
    assertTrue((bool) preg_match('#^VP/\d{4}-\d{2}/00002$#', $second['body']['data']['planNumber']), 'second plan number increments');
});

check('17. vehicle snapshot copied', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    assertSame('MH12AB1234', $res['body']['data']['vehicleRegistrationNumber'], 'registration snapshot');
    assertSame(1000.0, (float) $res['body']['data']['vehicleMaxWeightKg'], 'max weight snapshot');
    assertSame(500.0, (float) $res['body']['data']['vehicleMaxVolumeLtr'], 'max volume snapshot');
});

check('18. driver default copied when omitted', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    assertSame('Ramesh', $res['body']['data']['driverName'], 'default driver name copied');
    assertSame('9876543210', $res['body']['data']['driverPhone'], 'default driver phone copied');
});

check('19. custom driver is stored, not the vehicle default', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);

    $res = vpCreatePlan(['orderIds' => [ORDER_1], 'driverName' => 'Suresh', 'driverPhone' => '9123456780']);
    assertSame('Suresh', $res['body']['data']['driverName'], 'custom driver name');
    assertSame('9123456780', $res['body']['data']['driverPhone'], 'custom driver phone');
});

check('20. geography snapshot copied onto the plan order', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['retailer_id' => VP_RETAILER_1]);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $order = $res['body']['data']['orders'][0];
    assertSame('Route One', $order['route']['name'], 'route snapshot');
    assertSame('North Zone', $order['area']['name'], 'area snapshot');
});

check('21. retailer snapshot copied onto the plan order', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['retailer_id' => VP_RETAILER_1]);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $order = $res['body']['data']['orders'][0];
    assertSame('Shop One', $order['retailer']['name'], 'retailer name snapshot');
    assertSame('SHOP1', $order['retailer']['code'], 'retailer code snapshot');
});

check('22. active_order_id equals order_id on the active row', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $res['body']['data']['id'];

    $row = vpoRow($planId, ORDER_1);
    assertTrue($row !== null, 'row exists');
    assertSame(null, $row['removed_at'], 'removed_at is null');
    assertSame(ORDER_1, $row['active_order_id'], 'active_order_id equals order_id');
});

check('23. duplicate active assignment across plans is rejected', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpCreatePlan(['orderIds' => [ORDER_1]]);

    $second = vpCreatePlan(['orderIds' => [ORDER_1]]);
    assertSame(409, $second['status'], 'second plan creation conflicts');
    assertTrue(isset($second['body']['error']['details']['orderIds']), 'field-targeted detail present');
});

check('24. an order in another tenant is unaffected by this tenant\'s assignment', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpCreatePlan(['orderIds' => [ORDER_1]]);

    // A different order, different tenant, seeded directly (production
    // schema has no tenant-scoped uniqueness on orders.id, only a global
    // PK, so this must be a distinct id — the assertion that matters is
    // that tenant B's own eligible-orders view is untouched by tenant A's
    // plan activity).
    Database::insert('retailers', ['id' => 'c0000000-0000-0000-0000-00000000c0b1', 'tenant_id' => VP_TENANT_B, 'shop_name' => 'Tenant B Shop', 'code' => 'TBSHOP']);
    Database::insert('orders', [
        'id' => ORDER_TENANT_B, 'tenant_id' => VP_TENANT_B, 'retailer_id' => 'c0000000-0000-0000-0000-00000000c0b1',
        'order_number' => 'SO/TENANTB/001', 'status' => 'PACKED', 'order_date' => '2026-09-01 10:00:00',
        'total_amount' => '500.00', 'total_quantity' => '5.000', 'total_weight_kg' => '10.000', 'total_volume_ltr' => '5.000',
    ]);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders', null, 'SUPER_ADMIN', VP_TENANT_B);
    assertSame(1, count($res['body']['data']), 'tenant B\'s own order still eligible');
    assertSame(ORDER_TENANT_B, $res['body']['data'][0]['orderId'], 'correct order');
});

check('25. an inactive vehicle is rejected', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);

    $res = vpCreatePlan(['vehicleId' => VP_VEHICLE_INACTIVE, 'orderIds' => [ORDER_1]]);
    assertSame(422, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['vehicleId']), 'vehicleId error present');
});

check('26. a soft-deleted vehicle is rejected', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    Database::update('vehicles', ['deleted_at' => '2026-09-01 00:00:00'], 'id = :id', ['id' => VP_VEHICLE_1]);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    assertSame(422, $res['status'], 'status');
});

check('27. an order with an invalid status is rejected', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['status' => 'PENDING']);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    assertSame(422, $res['status'], 'status');
    assertTrue(isset($res['body']['error']['details']['orderIds']), 'orderIds error present');
});

check('28. the whole creation rolls back if one order is invalid', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['status' => 'PACKED']);
    vpSeedOrder(ORDER_2, ['status' => 'PENDING', 'order_number' => 'SO/TEST/E002']);

    $res = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2]]);
    assertSame(422, $res['status'], 'status');

    $planCount = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plans');
    assertSame(0, $planCount, 'no plan row left behind');
    $vpoCount = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_orders');
    assertSame(0, $vpoCount, 'no vehicle_plan_orders row left behind, not even for the valid order');
});

// ==================================================================
// EDIT
// ==================================================================

check('29. DRAFT plan can be edited', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('PATCH', "/vehicle-plans/$planId", ['notes' => 'Updated note', 'planDate' => '2026-09-12']);
    assertSame(200, $res['status'], 'status');
    assertSame('Updated note', $res['body']['data']['notes'], 'notes updated');
    assertSame('2026-09-12', $res['body']['data']['planDate'], 'planDate updated');
});

check('30. changing vehicle refreshes the snapshot', function () {
    vpSeedBase();
    Database::insert('vehicles', [
        'id' => 'd0000000-0000-0000-0000-00000000d002', 'tenant_id' => VP_TENANT_A, 'code' => 'VEH-2',
        'registration_number' => 'GJ01CD5678', 'max_weight_kg' => '2000.000', 'max_volume_ltr' => '900.000',
        'default_driver_name' => 'Suresh', 'default_driver_phone' => '9123456780', 'is_active' => 1,
    ]);
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('PATCH', "/vehicle-plans/$planId", ['vehicleId' => 'd0000000-0000-0000-0000-00000000d002']);
    assertSame(200, $res['status'], 'status');
    assertSame('GJ01CD5678', $res['body']['data']['vehicleRegistrationNumber'], 'registration refreshed');
    assertSame(2000.0, (float) $res['body']['data']['vehicleMaxWeightKg'], 'max weight refreshed');
    assertSame('Suresh', $res['body']['data']['driverName'], 'driver refreshed from new vehicle default');
});

check('31. a PLANNED plan cannot be edited', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];
    vpHttp('POST', "/vehicle-plans/$planId/plan");

    $res = vpHttp('PATCH', "/vehicle-plans/$planId", ['notes' => 'should not apply']);
    assertSame(409, $res['status'], 'edit blocked while PLANNED');
});

// ==================================================================
// REMOVE / RE-ADD
// ==================================================================

check('32-33. remove sets removed_at and clears active_order_id', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('DELETE', "/vehicle-plans/$planId/orders/" . ORDER_1);
    assertSame(204, $res['status'], 'status');

    $row = vpoRow($planId, ORDER_1);
    assertTrue($row['removed_at'] !== null, 'removed_at set');
    assertSame(null, $row['active_order_id'], 'active_order_id cleared');
});

check('34. a removed order becomes eligible again (endpoint-level)', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];
    vpHttp('DELETE', "/vehicle-plans/$planId/orders/" . ORDER_1);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders');
    assertSame(1, count($res['body']['data']), 'eligible again');
});

check('35. re-adding to the same plan reactivates the existing row', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];
    vpHttp('DELETE', "/vehicle-plans/$planId/orders/" . ORDER_1);

    $countBefore = (int) Database::scalar(
        'SELECT COUNT(*) FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => ORDER_1]
    );
    assertSame(1, $countBefore, 'exactly one historical row before re-add');

    $res = vpHttp('POST', "/vehicle-plans/$planId/orders", ['orderId' => ORDER_1]);
    assertSame(201, $res['status'], 're-add succeeds');

    $countAfter = (int) Database::scalar(
        'SELECT COUNT(*) FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => ORDER_1]
    );
    assertSame(1, $countAfter, 'still exactly one row — reactivated, not duplicated');

    $row = vpoRow($planId, ORDER_1);
    assertSame(null, $row['removed_at'], 'reactivated row is active again');
    assertSame(ORDER_1, $row['active_order_id'], 'active_order_id restored');
});

check('36. every vehicle_plan_orders row satisfies the CHECK invariant after a mix of operations', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002']);
    $created = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2]]);
    $planId = $created['body']['data']['id'];
    vpHttp('DELETE', "/vehicle-plans/$planId/orders/" . ORDER_1);

    $rows = Database::select('SELECT * FROM vehicle_plan_orders', []);
    assertTrue(count($rows) >= 2, 'at least the two seeded rows exist');
    foreach ($rows as $row) {
        $activeShape = $row['removed_at'] === null && $row['active_order_id'] === $row['order_id'];
        $releasedShape = $row['removed_at'] !== null && $row['active_order_id'] === null;
        assertTrue($activeShape || $releasedShape, 'row ' . $row['id'] . ' satisfies the invariant');
    }
});

// ==================================================================
// SEQUENCE
// ==================================================================

check('37. resequence succeeds', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002']);
    vpSeedOrder(ORDER_3, ['order_number' => 'SO/TEST/E003']);
    $created = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2, ORDER_3]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('PATCH', "/vehicle-plans/$planId/sequence", ['orderIds' => [ORDER_3, ORDER_1, ORDER_2]]);
    assertSame(200, $res['status'], 'status');

    assertSame(1, (int) vpoRow($planId, ORDER_3)['sequence_no'], 'order 3 is first');
    assertSame(2, (int) vpoRow($planId, ORDER_1)['sequence_no'], 'order 1 is second');
    assertSame(3, (int) vpoRow($planId, ORDER_2)['sequence_no'], 'order 2 is third');
});

check('38. resequence with partial membership is rejected', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002']);
    $created = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('PATCH', "/vehicle-plans/$planId/sequence", ['orderIds' => [ORDER_1]]);
    assertSame(422, $res['status'], 'rejected — missing order_2');
});

check('39. resequence with duplicates is rejected', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('PATCH', "/vehicle-plans/$planId/sequence", ['orderIds' => [ORDER_1, ORDER_1]]);
    assertSame(422, $res['status'], 'rejected — duplicate');
});

check('40. resequence is blocked once PLANNED', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002']);
    $created = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2]]);
    $planId = $created['body']['data']['id'];
    vpHttp('POST', "/vehicle-plans/$planId/plan");

    $res = vpHttp('PATCH', "/vehicle-plans/$planId/sequence", ['orderIds' => [ORDER_2, ORDER_1]]);
    assertSame(409, $res['status'], 'blocked while PLANNED');
});

// ==================================================================
// STATUS
// ==================================================================

check('41. DRAFT to PLANNED', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('POST', "/vehicle-plans/$planId/plan");
    assertSame(200, $res['status'], 'status');
    assertSame('PLANNED', $res['body']['data']['status'], 'now PLANNED');
    assertTrue($res['body']['data']['plannedAt'] !== null, 'plannedAt set');
});

check('42. at least one active order is required to plan', function () {
    vpSeedBase();
    $created = vpCreatePlan(['orderIds' => []]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('POST', "/vehicle-plans/$planId/plan");
    assertSame(422, $res['status'], 'rejected — no orders');
});

check('43. PLANNED freezes content — add order blocked too', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['status' => 'PACKED', 'order_number' => 'SO/TEST/E002']);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];
    vpHttp('POST', "/vehicle-plans/$planId/plan");

    $res = vpHttp('POST', "/vehicle-plans/$planId/orders", ['orderId' => ORDER_2]);
    assertSame(409, $res['status'], 'add blocked while PLANNED');
});

check('44. PLANNED back to DRAFT', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];
    vpHttp('POST', "/vehicle-plans/$planId/plan");

    $res = vpHttp('POST', "/vehicle-plans/$planId/reopen");
    assertSame(200, $res['status'], 'status');
    assertSame('DRAFT', $res['body']['data']['status'], 'back to DRAFT');
    assertSame(null, $res['body']['data']['plannedAt'], 'plannedAt cleared');
});

check('45. cancel from DRAFT', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => 'Test cancellation']);
    assertSame(200, $res['status'], 'status');
    assertSame('CANCELLED', $res['body']['data']['status'], 'cancelled');
});

check('46. cancel from PLANNED', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];
    vpHttp('POST', "/vehicle-plans/$planId/plan");

    $res = vpHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => 'Test cancellation']);
    assertSame(200, $res['status'], 'status');
    assertSame('CANCELLED', $res['body']['data']['status'], 'cancelled');
});

check('47. cancel releases every active assignment', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002']);
    $created = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2]]);
    $planId = $created['body']['data']['id'];

    vpHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => 'Test cancellation']);

    assertTrue(vpoRow($planId, ORDER_1)['removed_at'] !== null, 'order 1 released');
    assertTrue(vpoRow($planId, ORDER_2)['removed_at'] !== null, 'order 2 released');
    assertSame(null, vpoRow($planId, ORDER_1)['active_order_id'], 'order 1 active_order_id cleared');
});

check('48. released orders become eligible again after cancel', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    vpHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => 'Test cancellation']);

    $res = vpHttp('GET', '/vehicle-plans/eligible-orders');
    assertSame(1, count($res['body']['data']), 'eligible again after cancel');
});

check('49. cancel requires a reason', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => '']);
    assertSame(422, $res['status'], 'rejected — empty reason');
});

check('50. CANCELLED is terminal', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];
    vpHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => 'Test cancellation']);

    assertSame(409, vpHttp('POST', "/vehicle-plans/$planId/plan")['status'], 'cannot plan a cancelled plan');
    assertSame(409, vpHttp('POST', "/vehicle-plans/$planId/reopen")['status'], 'cannot reopen a cancelled plan');
    assertSame(409, vpHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => 'again'])['status'], 'cannot cancel again');
});

// ==================================================================
// SUMMARY
// ==================================================================

check('51-56. summary totals are exact', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, [
        'retailer_id' => VP_RETAILER_1, 'total_amount' => '1000.50', 'total_quantity' => '10.000',
        'total_weight_kg' => '50.250', 'total_volume_ltr' => '20.000',
    ]);
    vpSeedOrder(ORDER_2, [
        'retailer_id' => VP_RETAILER_1, 'order_number' => 'SO/TEST/E002', 'total_amount' => '500.25',
        'total_quantity' => '5.000', 'total_weight_kg' => '25.125', 'total_volume_ltr' => '10.000',
    ]);

    $res = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2]]);
    $summary = $res['body']['data']['summary'];

    assertSame(2, $summary['orderCount'], '51. orderCount');
    assertSame(1, $summary['retailerCount'], '52. retailerCount is distinct (both orders share Retailer 1)');
    assertSame(1500.75, $summary['totalValue'], '53. totalValue exact');
    // json_encode drops the trailing .0 on a whole-number float, so
    // json_decode hands back an int here — cast before comparing, same as
    // every other JSON-round-trip assertion in this codebase's test suites.
    assertSame(15.0, (float) $summary['totalQuantity'], '54. totalQuantity');
    assertSame(75.375, $summary['totalWeightKg'], '55. totalWeightKg');
    assertSame(30.0, (float) $summary['totalVolumeLtr'], '56. totalVolumeLtr');
});

check('57. capacity is N/A when the vehicle has no configured limit', function () {
    vpSeedBase();
    Database::update('vehicles', ['max_weight_kg' => '0.000', 'max_volume_ltr' => '0.000'], 'id = :id', ['id' => VP_VEHICLE_1]);
    vpSeedOrder(ORDER_1);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    assertSame(null, $res['body']['data']['capacity']['weightUtilization'], 'weightUtilization is null, not a divide-by-zero');
    assertSame(null, $res['body']['data']['capacity']['volumeUtilization'], 'volumeUtilization is null');
    assertSame(false, $res['body']['data']['capacity']['weightOverCapacity'], '0 capacity is never "over capacity"');
});

check('58. over-capacity is a warning, not a block', function () {
    vpSeedBase();
    Database::update('vehicles', ['max_weight_kg' => '10.000'], 'id = :id', ['id' => VP_VEHICLE_1]);
    vpSeedOrder(ORDER_1, ['total_weight_kg' => '50.000']);

    $res = vpCreatePlan(['orderIds' => [ORDER_1]]);
    assertSame(201, $res['status'], 'creation still succeeds despite exceeding capacity');
    assertSame(true, $res['body']['data']['capacity']['weightOverCapacity'], 'flagged as over capacity');
});

check('59. product loading summary aggregates per product', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002']);

    $res = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2]]);
    $products = $res['body']['data']['productLoadingSummary'];
    assertSame(1, count($products), 'one product row (both orders use the same seeded product)');
    assertSame(20.0, (float) $products[0]['totalQuantity'], 'quantity summed across both orders');
    assertSame(100.0, (float) $products[0]['totalWeightKg'], 'weight summed across both orders');
});

check('60. a removed order\'s figures drop out of the summary', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1, ['total_amount' => '1000.00']);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002', 'total_amount' => '500.00']);
    $created = vpCreatePlan(['orderIds' => [ORDER_1, ORDER_2]]);
    $planId = $created['body']['data']['id'];

    vpHttp('DELETE', "/vehicle-plans/$planId/orders/" . ORDER_2);

    $detail = vpHttp('GET', "/vehicle-plans/$planId");
    assertSame(1, $detail['body']['data']['summary']['orderCount'], 'only the remaining active order counts');
    assertSame(1000.0, (float) $detail['body']['data']['summary']['totalValue'], 'removed order\'s value excluded');
});

// ==================================================================
// SECURITY
// ==================================================================

check('61. SUPER_ADMIN is allowed', function () {
    vpSeedBase();
    $res = vpHttp('GET', '/vehicle-plans');
    assertSame(200, $res['status'], 'allowed');
});

check('62. SALES_EXECUTIVE is blocked', function () {
    vpSeedBase();
    $res = vpHttp('GET', '/vehicle-plans', null, 'SALES_EXECUTIVE');
    assertSame(403, $res['status'], 'blocked');
});

check('63. RETAILER is blocked', function () {
    vpSeedBase();
    $res = vpHttp('GET', '/vehicle-plans', null, 'RETAILER');
    assertSame(403, $res['status'], 'blocked');
});

check('64. a plan is inaccessible from another tenant', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $res = vpHttp('GET', "/vehicle-plans/$planId", null, 'SUPER_ADMIN', VP_TENANT_B);
    assertSame(404, $res['status'], 'cross-tenant access is 404, not 403 — confirming existence is itself a leak');
});

// ==================================================================
// AUDIT
// ==================================================================

check('65. plan creation is audited', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    $count = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'vehicle_plan' AND entity_id = :id AND action = 'created'",
        ['id' => $planId]
    );
    assertSame(1, $count, 'create audit row exists');
});

check('66. add and remove are audited', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    vpSeedOrder(ORDER_2, ['order_number' => 'SO/TEST/E002']);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    vpHttp('POST', "/vehicle-plans/$planId/orders", ['orderId' => ORDER_2]);
    vpHttp('DELETE', "/vehicle-plans/$planId/orders/" . ORDER_2);

    $addCount = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'vehicle_plan' AND entity_id = :id AND action = 'order_added'",
        ['id' => $planId]
    );
    $removeCount = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'vehicle_plan' AND entity_id = :id AND action = 'order_removed'",
        ['id' => $planId]
    );
    assertSame(1, $addCount, 'add audited');
    assertSame(1, $removeCount, 'remove audited');
});

check('67. status transitions are audited', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    vpHttp('POST', "/vehicle-plans/$planId/plan");
    vpHttp('POST', "/vehicle-plans/$planId/reopen");

    $plannedCount = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'vehicle_plan' AND entity_id = :id AND action = 'planned'",
        ['id' => $planId]
    );
    $reopenedCount = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'vehicle_plan' AND entity_id = :id AND action = 'reopened'",
        ['id' => $planId]
    );
    assertSame(1, $plannedCount, 'DRAFT->PLANNED audited');
    assertSame(1, $reopenedCount, 'PLANNED->DRAFT audited');
});

check('68. cancellation is audited', function () {
    vpSeedBase();
    vpSeedOrder(ORDER_1);
    $created = vpCreatePlan(['orderIds' => [ORDER_1]]);
    $planId = $created['body']['data']['id'];

    vpHttp('POST', "/vehicle-plans/$planId/cancel", ['reason' => 'Test cancellation']);

    $count = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'vehicle_plan' AND entity_id = :id AND action = 'cancelled'",
        ['id' => $planId]
    );
    assertSame(1, $count, 'cancel audited');
});

// ---- summary --------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
