<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3C2 — Admin plan-list batchAggregates() and
 * Driver presentStop()/planDetail() reading snapshot-aware trip totals.
 *
 * Same real-DB, real-code style as every other suite in this project:
 * points at the same throwaway local MySQL database
 * (sadms_delivery6a_test) every 7E1/7E2/7E3A/7E3B/7E3C1 suite already
 * shares, via test_vehicle_plan_release_bootstrap.php's own require chain
 * (the drc-, d6a-, rfr- and vpoi-prefixed helpers are all reused verbatim,
 * zero duplication).
 *
 * The Admin suite goes over a REAL HTTP request against
 * test_delivery6c_router.php (started here via `php -S`) — batchAggregates()
 * is private, reachable only through VehiclePlanController::index(), which
 * exits via Response::paginated(). The Driver suite calls
 * DriverPortalService::planDetail() directly — a plain array-returning
 * method, no HTTP boundary — exactly like every VehiclePlanService::
 * summary()/detail() test in test_vehicle_plan_snapshot_reads.php already
 * does for its own Admin-side reads.
 *
 * Run: php test_vehicle_plan_admin_driver_snapshot_totals.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Domain\DriverPortalService;
use App\Domain\VehiclePlanService;
use App\Domain\VehiclePlanSnapshotReadService;
use App\Support\Money;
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
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context = ''): void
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

// ---------------------------------------------------------------------
// server lifecycle (Admin HTTP suite only)
// ---------------------------------------------------------------------

const STT_PORT = 8103;
const STT_BASE = 'http://127.0.0.1:' . STT_PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', STT_PORT, escapeshellarg(__DIR__ . '/test_delivery6c_router.php')),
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
    $ch = curl_init(STT_BASE . '/vehicle-plans');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A]]);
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

/** @return array{status:int,body:array} */
function sttHttp(string $method, string $path, ?string $role = 'SUPER_ADMIN', ?string $tenant = D6A_TENANT_A): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
    }
    if ($tenant !== null) {
        $headers[] = "X-Test-Tenant: $tenant";
    }
    $headers[] = 'X-Test-User: ' . D6A_ADMIN_ID;

    $ch = curl_init(STT_BASE . $path);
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

/** Fetches the whole (single-page) plan list and returns one row by id, or null. */
function sttListRow(string $planId): ?array
{
    $res = sttHttp('GET', '/vehicle-plans?perPage=100');
    foreach ($res['body']['data'] ?? [] as $row) {
        if ($row['planId'] === $planId) {
            return $row;
        }
    }

    return null;
}

// ---------------------------------------------------------------------
// fixture helpers
// ---------------------------------------------------------------------

/**
 * A real DISPATCHED plan with a legacy (no vehicle_plan_order_items rows)
 * single-item membership — order_items must be the source of every trip
 * total.
 *
 * @return array{orderId:string,retailerId:string,itemId:string,planId:string,driverId:string,driverUserId:string,membershipId:string}
 */
function sttLegacyFixture(string $suffix, string $qty, string $weightPerUnit, string $volumePerUnit): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Leg' . $suffix, 'quantity' => $qty,
        'weightPerUnit' => $weightPerUnit, 'volumePerUnit' => $volumePerUnit,
    ]]);
    $legacy = rfrLegacyDispatch($fixture['orderId'], $fixture['retailerId'], $suffix);

    return array_merge($fixture, $legacy, ['itemId' => $fixture['itemIds']['Leg' . $suffix]]);
}

/**
 * A real DISPATCHED plan built through the actual addOrder()/
 * addOrderToPlan() write path — carries a genuine 7E2C snapshot,
 * first-time-identical to the original order_items.
 *
 * @return array{orderId:string,retailerId:string,itemId:string,planId:string,driverId:string,driverUserId:string,membershipId:string}
 */
function sttSnapshotFixture(string $suffix, string $qty, string $weightPerUnit, string $volumePerUnit): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Snap' . $suffix, 'quantity' => $qty,
        'weightPerUnit' => $weightPerUnit, 'volumePerUnit' => $volumePerUnit,
    ]]);
    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    $membership = vpoiMembershipRow($dispatch['planId'], $fixture['orderId']);

    return array_merge($fixture, $dispatch, [
        'itemId' => $fixture['itemIds']['Snap' . $suffix],
        'membershipId' => $membership['id'],
    ]);
}

/** Rewrites an already-real snapshot row's own planned values directly — same technique test_vehicle_plan_snapshot_reads.php established. */
function sttRewriteSnapshot(string $orderItemId, string $plannedQty, string $plannedWeightKg, string $plannedVolumeLtr): void
{
    Database::update('vehicle_plan_order_items', [
        'planned_qty' => $plannedQty, 'planned_weight_kg' => $plannedWeightKg, 'planned_volume_ltr' => $plannedVolumeLtr,
    ], 'order_item_id = :i', ['i' => $orderItemId]);
}

/** Deletes a snapshot row entirely — simulating a future re-plan that intentionally omitted a zero-remaining item. */
function sttDeleteSnapshot(string $orderItemId): void
{
    Database::run('DELETE FROM vehicle_plan_order_items WHERE order_item_id = :i', ['i' => $orderItemId]);
}

/**
 * A real COMPLETED plan with one partially-delivered order, then genuinely
 * released for re-planning via the real VehiclePlanService::
 * releaseForReplan() write path — same recipe test_vehicle_plan_release.php's
 * own rfrBuildReleasableFixture() uses.
 */
function sttReleasedFixture(string $suffix, string $qty, string $deliveredQty, string $weightPerUnit, string $volumePerUnit): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Rel' . $suffix, 'quantity' => $qty,
        'weightPerUnit' => $weightPerUnit, 'volumePerUnit' => $volumePerUnit,
    ]]);
    $itemId = $fixture['itemIds']['Rel' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'Test release for 7E3C2 fixture', Uuid::v4());

    $membership = vpoiMembershipRow($dispatch['planId'], $fixture['orderId']);

    return array_merge($fixture, $dispatch, ['itemId' => $itemId, 'membershipId' => $membership['id']]);
}

/**
 * Two orders sharing one retailer (thus one physical stop), added to the
 * SAME plan — order A inserted directly with zero snapshot rows (legacy),
 * order B added through the real addOrder() write path (real snapshot).
 * Used by the "multi-order same stop" proof (§T).
 */
function sttMultiOrderSameStopFixture(string $suffix): array
{
    drcSetAdmin();

    $retailerId = 'd7e00000-0000-0000-0000-0000000r' . $suffix;
    $addressId = 'd7e10000-0000-0000-0000-0000000a' . $suffix;
    d6aSeedRetailer($retailerId, ['tenant_id' => D6A_TENANT_A]);
    d6aSeedAddress($addressId, $retailerId);

    $fixtureA = drcSeedOrderWithItems($suffix . 'a', [[
        'productName' => 'MOA' . $suffix, 'quantity' => '6.000', 'weightPerUnit' => '2.000', 'volumePerUnit' => '1.000',
    ]], ['retailer_id' => $retailerId, 'delivery_address_id' => $addressId]);
    $fixtureB = drcSeedOrderWithItems($suffix . 'b', [[
        'productName' => 'MOB' . $suffix, 'quantity' => '10.000', 'weightPerUnit' => '3.000', 'volumePerUnit' => '2.000',
    ]], ['retailer_id' => $retailerId, 'delivery_address_id' => $addressId]);

    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixtureA['orderId']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixtureB['orderId']]);

    $driverUserId = 'stt00000-0000-0000-0000-0000000d' . $suffix;
    $driverId = 'stt10000-0000-0000-0000-0000000d' . $suffix;
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    $planId = 'stt20000-0000-0000-0000-0000000p' . $suffix;
    // Real addOrder() for B first — creates the stop for this retailer.
    d6aBuildAssignedPlan($planId, $driverId, [$fixtureB['orderId']], 'DRAFT');

    $membershipB = vpoiMembershipRow($planId, $fixtureB['orderId']);
    $stopId = $membershipB['vehicle_plan_stop_id'];

    // Order A — inserted directly onto the SAME stop, zero snapshot rows.
    $membershipIdA = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $membershipIdA, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'order_id' => $fixtureA['orderId'], 'sequence_no' => 2, 'retailer_id' => $retailerId,
        'retailer_name' => 'Test Retailer', 'retailer_code' => 'STT1', 'vehicle_plan_stop_id' => $stopId,
        'removed_at' => null, 'active_order_id' => $fixtureA['orderId'],
    ]);

    VehiclePlanService::transitionToPlanned($planId);
    VehiclePlanService::dispatchPlan($planId);

    return [
        'planId' => $planId, 'driverId' => $driverId, 'driverUserId' => $driverUserId,
        'orderA' => $fixtureA, 'orderB' => $fixtureB, 'stopId' => $stopId,
    ];
}

function sttQuestions(): int
{
    return (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);
}

// =====================================================================
// ADMIN — VehiclePlanController::batchAggregates()  (A-M)
// =====================================================================

check('A. legacy plan — Admin list totalWeightKg/totalVolumeLtr fall back to order_items exactly', function () {
    drcSeedBase();
    $f = sttLegacyFixture('a01', '8.000', '2.000', '1.500');

    $row = sttListRow($f['planId']);
    assertTrue($row !== null, 'plan appears in the list');
    assertSame(16.0, (float) $row['totalWeightKg'], 'legacy weight falls back to order_items (8 * 2.000)');
    assertSame(12.0, (float) $row['totalVolumeLtr'], 'legacy volume falls back to order_items (8 * 1.500)');
});

check('B. first-time snapshot — Admin list totals identical to the original (real addOrderToPlan(), no synthetic edits)', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('b01', '5.000', '4.000', '2.000');

    $row = sttListRow($f['planId']);
    assertSame(20.0, (float) $row['totalWeightKg'], 'first-time snapshot weight equals original (5 * 4.000)');
    assertSame(10.0, (float) $row['totalVolumeLtr'], 'first-time snapshot volume equals original (5 * 2.000)');
});

check('C. synthetic reduced snapshot — Admin list uses the SNAPSHOT weight/volume, not the original order_items', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('c01', '10.000', '5.000', '3.000');
    // Original: 10 * 5.000 = 50 kg, 10 * 3.000 = 30 L. Reduce the snapshot
    // to a re-plan-shaped remainder of 4 units.
    sttRewriteSnapshot($f['itemId'], '4.000', '20.000', '12.000');

    $row = sttListRow($f['planId']);
    assertSame(20.0, (float) $row['totalWeightKg'], 'weight comes from the reduced snapshot (20), not original (50)');
    assertSame(12.0, (float) $row['totalVolumeLtr'], 'volume comes from the reduced snapshot (12), not original (30)');
});

check('D. totalValue stays the original order amount even when the snapshot is reduced (never prorated)', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('d01', '10.000', '5.000', '3.000');
    sttRewriteSnapshot($f['itemId'], '4.000', '20.000', '12.000');

    $row = sttListRow($f['planId']);
    // drcSeedOrderWithItems() prices each unit at 100.00 by default -> 1000.00 total for qty 10.
    assertSame(1000.0, (float) $row['totalValue'], 'totalValue unaffected by the reduced snapshot');
});

check('E. orderCount stays a membership count — many item snapshots on one order still count as 1 order', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('e01', [
        ['productName' => 'E1a', 'quantity' => '3.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'E1b', 'quantity' => '4.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'E1c', 'quantity' => '5.000', 'weightPerUnit' => '1.000'],
    ]);
    $dispatch = rfrRealDispatch($fixture['orderId'], 'e01');

    $row = sttListRow($dispatch['planId']);
    assertSame(1, $row['orderCount'], 'one order, regardless of how many item-level snapshot rows it produced');
});

check('F. retailerCount stays unchanged — two orders sharing one retailer still count as 1 retailer', function () {
    drcSeedBase();
    drcSetAdmin();

    $retailerId = 'd7e00000-0000-0000-0000-0000000rf01';
    $addressId = 'd7e10000-0000-0000-0000-0000000af01';
    d6aSeedRetailer($retailerId, ['tenant_id' => D6A_TENANT_A]);
    d6aSeedAddress($addressId, $retailerId);

    $f1 = drcSeedOrderWithItems('f01a', [['productName' => 'F1a', 'quantity' => '2.000', 'weightPerUnit' => '1.000']], ['retailer_id' => $retailerId, 'delivery_address_id' => $addressId]);
    $f2 = drcSeedOrderWithItems('f01b', [['productName' => 'F1b', 'quantity' => '3.000', 'weightPerUnit' => '1.000']], ['retailer_id' => $retailerId, 'delivery_address_id' => $addressId]);

    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $f1['orderId']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $f2['orderId']]);

    $driverUserId = 'stt00000-0000-0000-0000-0000000df1';
    $driverId = 'stt10000-0000-0000-0000-0000000df1';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    $planId = 'stt20000-0000-0000-0000-0000000pf1';
    d6aBuildAssignedPlan($planId, $driverId, [$f1['orderId'], $f2['orderId']], 'DISPATCHED');

    $row = sttListRow($planId);
    assertSame(2, $row['orderCount'], 'sanity: two orders');
    assertSame(1, $row['retailerCount'], 'one distinct retailer');
});

check('G. released-for-replan membership stays included in Admin list totals', function () {
    drcSeedBase();
    $f = sttReleasedFixture('g01', '10.000', '6.000', '2.000', '1.000');

    $membership = vpoiMembershipRow($f['planId'], $f['orderId']);
    assertSame(null, $membership['removed_at'], 'sanity: released, not removed');
    assertTrue($membership['released_for_replan_at'] !== null, 'sanity: genuinely released');

    $row = sttListRow($f['planId']);
    assertTrue($row !== null, 'released historical plan still appears in the list');
    // The trip snapshot was written at real addOrderToPlan() time and is
    // untouched by delivery/release — first-time-identical to the original.
    assertSame(20.0, (float) $row['totalWeightKg'], 'released membership weight still counted (10 * 2.000)');
    assertSame(10.0, (float) $row['totalVolumeLtr'], 'released membership volume still counted (10 * 1.000)');
});

check('H. removed (pre-dispatch) membership stays excluded from Admin list totals', function () {
    drcSeedBase();
    drcSetAdmin();

    $f1 = drcSeedOrderWithItems('h01a', [['productName' => 'H1a', 'quantity' => '2.000', 'weightPerUnit' => '1.000']]);
    $f2 = drcSeedOrderWithItems('h01b', [['productName' => 'H1b', 'quantity' => '3.000', 'weightPerUnit' => '1.000']]);

    $driverUserId = 'stt00000-0000-0000-0000-0000000dh1';
    $driverId = 'stt10000-0000-0000-0000-0000000dh1';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    $planId = 'stt20000-0000-0000-0000-0000000ph1';
    d6aBuildAssignedPlan($planId, $driverId, [$f1['orderId'], $f2['orderId']], 'DRAFT');

    VehiclePlanService::removeOrder($planId, $f2['orderId']);

    $row = sttListRow($planId);
    assertSame(1, $row['orderCount'], 'removed order excluded from the count');
    assertSame(2.0, (float) $row['totalWeightKg'], 'removed order excluded from the weight total (only the 2 * 1.000 remaining order counts)');
});

check('I. cancelled plan — totals stay zero, same as before this phase', function () {
    drcSeedBase();
    drcSetAdmin();

    $fixture = drcSeedOrderWithItems('i01', [['productName' => 'I1', 'quantity' => '5.000', 'weightPerUnit' => '2.000']]);
    $driverUserId = 'stt00000-0000-0000-0000-0000000di1';
    $driverId = 'stt10000-0000-0000-0000-0000000di1';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    $planId = 'stt20000-0000-0000-0000-0000000pi1';
    d6aBuildAssignedPlan($planId, $driverId, [$fixture['orderId']], 'CANCELLED');

    $row = sttListRow($planId);
    assertTrue($row !== null, 'cancelled plan is still listed');
    assertSame(0, $row['orderCount'], 'cancel() soft-removes every membership -- zero orders');
    assertSame(0.0, (float) $row['totalWeightKg'], 'zero weight — snapshot rows existing does not resurrect a soft-removed membership');
});

check('J. omitted (zero-remaining) snapshot item is never reintroduced via legacy fallback', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('j01', [
        ['productName' => 'J1a', 'quantity' => '10.000', 'weightPerUnit' => '2.000'],
        ['productName' => 'J1b', 'quantity' => '5.000', 'weightPerUnit' => '3.000'],
    ]);
    $dispatch = rfrRealDispatch($fixture['orderId'], 'j01');

    // Simulate a future re-plan that planned J1a (reduced to 4) and
    // intentionally omitted J1b entirely (zero remaining for this trip).
    sttRewriteSnapshot($fixture['itemIds']['J1a'], '4.000', '8.000', '0.000');
    sttDeleteSnapshot($fixture['itemIds']['J1b']);

    $row = sttListRow($dispatch['planId']);
    // Membership has >=1 snapshot row (J1a's), so it is snapshot-authoritative
    // in full -- J1b must NOT be resurrected from order_items.
    assertSame(8.0, (float) $row['totalWeightKg'], 'only J1a\'s reduced snapshot weight (8), never 8+15=23');
});

check('K. multi-plan batch — one call to the list endpoint gets correct totals for 10+ mixed-shape plans at once', function () {
    drcSeedBase();
    $plans = [];
    $plans['legacy1'] = sttLegacyFixture('k01', '3.000', '1.000', '0.500');
    $plans['legacy2'] = sttLegacyFixture('k02', '4.000', '1.000', '0.500');
    $plans['snap1'] = sttSnapshotFixture('k03', '5.000', '1.000', '0.500');
    $plans['snap2'] = sttSnapshotFixture('k04', '6.000', '1.000', '0.500');
    $plans['reduced1'] = sttSnapshotFixture('k05', '10.000', '1.000', '0.500');
    sttRewriteSnapshot($plans['reduced1']['itemId'], '2.000', '2.000', '1.000');
    $plans['reduced2'] = sttSnapshotFixture('k06', '8.000', '1.000', '0.500');
    sttRewriteSnapshot($plans['reduced2']['itemId'], '3.000', '3.000', '1.500');
    $plans['released1'] = sttReleasedFixture('k07', '10.000', '6.000', '1.000', '0.500');
    $plans['released2'] = sttReleasedFixture('k08', '9.000', '5.000', '1.000', '0.500');
    $plans['legacy3'] = sttLegacyFixture('k09', '7.000', '1.000', '0.500');
    $plans['snap3'] = sttSnapshotFixture('k10', '11.000', '1.000', '0.500');

    $res = sttHttp('GET', '/vehicle-plans?perPage=100');
    $rows = $res['body']['data'] ?? [];
    assertTrue(count($rows) >= 10, 'all 10 plans are on the single page (' . count($rows) . ' found)');

    $byId = [];
    foreach ($rows as $r) {
        $byId[$r['planId']] = $r;
    }

    assertSame(3.0, (float) $byId[$plans['legacy1']['planId']]['totalWeightKg'], 'legacy1 weight');
    assertSame(4.0, (float) $byId[$plans['legacy2']['planId']]['totalWeightKg'], 'legacy2 weight');
    assertSame(5.0, (float) $byId[$plans['snap1']['planId']]['totalWeightKg'], 'snap1 weight');
    assertSame(6.0, (float) $byId[$plans['snap2']['planId']]['totalWeightKg'], 'snap2 weight');
    assertSame(2.0, (float) $byId[$plans['reduced1']['planId']]['totalWeightKg'], 'reduced1 weight uses the reduced snapshot');
    assertSame(3.0, (float) $byId[$plans['reduced2']['planId']]['totalWeightKg'], 'reduced2 weight uses the reduced snapshot');
    assertSame(10.0, (float) $byId[$plans['released1']['planId']]['totalWeightKg'], 'released1 weight still included');
    assertSame(9.0, (float) $byId[$plans['released2']['planId']]['totalWeightKg'], 'released2 weight still included');
    assertSame(7.0, (float) $byId[$plans['legacy3']['planId']]['totalWeightKg'], 'legacy3 weight');
    assertSame(11.0, (float) $byId[$plans['snap3']['planId']]['totalWeightKg'], 'snap3 weight');
});

check('L. tenant isolation — totalsForPlans() never leaks another tenant\'s plan into the batch', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('l01', '5.000', '2.000', '1.000');

    // Ask for this Tenant-A plan's totals AS Tenant B.
    $totals = VehiclePlanSnapshotReadService::totalsForPlans([$f['planId']], D6A_TENANT_B);
    assertSame([], $totals, 'a wrong-tenant plan id contributes zero rows, not another tenant\'s figures');

    // Sanity: the correct tenant still sees it.
    $correct = VehiclePlanSnapshotReadService::totalsForPlans([$f['planId']], D6A_TENANT_A);
    assertTrue(isset($correct[$f['planId']]), 'the correct tenant does see the plan');
});

check('M. Admin list query count stays fixed, independent of how many plans are on the page', function () {
    drcSeedBase();
    for ($i = 1; $i <= 2; $i++) {
        sttLegacyFixture('m0' . $i, '3.000', '1.000', '0.500');
    }
    $before2 = sttQuestions();
    sttHttp('GET', '/vehicle-plans?perPage=100');
    $delta2 = sttQuestions() - $before2;

    for ($i = 3; $i <= 8; $i++) {
        sttLegacyFixture('m0' . $i, '3.000', '1.000', '0.500');
    }
    $before8 = sttQuestions();
    sttHttp('GET', '/vehicle-plans?perPage=100');
    $delta8 = sttQuestions() - $before8;

    assertTrue(
        abs($delta8 - $delta2) <= 3,
        "query count must not scale with plan count: 2-plan page used $delta2 queries, 8-plan page used $delta8"
    );
});

// =====================================================================
// DRIVER — DriverPortalService::presentStop() / planDetail()  (N-X)
// =====================================================================

/** @return array{stop:array,order:array} the one stop and the one order on it, for a single-order plan. */
function sttDriverDetail(array $dispatch, string $orderId): array
{
    drcAsDriver($dispatch);
    $detail = DriverPortalService::planDetail($dispatch['planId']);
    assertTrue(count($detail['stops']) === 1, 'sanity: exactly one stop');
    $stop = $detail['stops'][0];
    $order = null;
    foreach ($stop['orders'] as $o) {
        if ($o['orderId'] === $orderId) {
            $order = $o;
        }
    }

    return ['stop' => $stop, 'order' => $order, 'detail' => $detail];
}

check('N. legacy stop — Driver quantity/weightKg/volumeLtr fall back to order_items exactly', function () {
    drcSeedBase();
    $f = sttLegacyFixture('n01', '8.000', '2.000', '1.500');

    $seen = sttDriverDetail($f, $f['orderId']);
    assertSame(8.0, $seen['stop']['quantity'], 'legacy quantity falls back');
    assertSame(16.0, $seen['stop']['weightKg'], 'legacy weight falls back (8*2.000)');
    assertSame(12.0, $seen['stop']['volumeLtr'], 'legacy volume falls back (8*1.500)');
});

check('O. first-time snapshot — Driver stop totals identical to the original', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('o01', '5.000', '4.000', '2.000');

    $seen = sttDriverDetail($f, $f['orderId']);
    assertSame(5.0, $seen['stop']['quantity'], 'first-time quantity equals original');
    assertSame(20.0, $seen['stop']['weightKg'], 'first-time weight equals original (5*4.000)');
    assertSame(10.0, $seen['stop']['volumeLtr'], 'first-time volume equals original (5*2.000)');
});

check('P. synthetic reduced snapshot — Driver stop uses the SNAPSHOT quantity/weight/volume', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('p01', '10.000', '2.500', '1.500');
    sttRewriteSnapshot($f['itemId'], '4.000', '10.000', '6.000');

    $seen = sttDriverDetail($f, $f['orderId']);
    assertSame(4.0, $seen['stop']['quantity'], 'quantity comes from the reduced snapshot, not original 10');
    assertSame(10.0, $seen['stop']['weightKg'], 'weight comes from the reduced snapshot, not original 25');
    assertSame(6.0, $seen['stop']['volumeLtr'], 'volume comes from the reduced snapshot, not original 15');
});

check('Q. Driver stop value stays the original order amount, never sourced from the snapshot', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('q01', '10.000', '2.500', '1.500');
    sttRewriteSnapshot($f['itemId'], '4.000', '10.000', '6.000');

    $seen = sttDriverDetail($f, $f['orderId']);
    // drcSeedOrderWithItems() prices at 100.00/unit by default -> 1000.00 for qty 10.
    assertSame(1000.0, $seen['stop']['value'], 'value unaffected by the reduced snapshot');
});

check('R. released COMPLETED history — Driver still sees the frozen trip snapshot for the released order', function () {
    drcSeedBase();
    $f = sttReleasedFixture('r01', '10.000', '6.000', '2.000', '1.000');

    drcAsDriver($f);
    $detail = DriverPortalService::planDetail($f['planId']);
    assertSame('COMPLETED', $detail['status'], 'sanity: this plan really is COMPLETED');
    assertTrue(count($detail['stops']) === 1, 'the released order\'s stop is still visible as history');
    $stop = $detail['stops'][0];
    assertSame(10.0, $stop['quantity'], 'released membership quantity still reflects the frozen trip snapshot');
    assertSame(20.0, $stop['weightKg'], 'released membership weight still reflects the frozen trip snapshot (10*2.000)');
    assertSame(10.0, $stop['volumeLtr'], 'released membership volume still reflects the frozen trip snapshot (10*1.000)');
});

check('S. removed (pre-dispatch) membership excluded from the Driver stop entirely', function () {
    drcSeedBase();
    drcSetAdmin();

    $f1 = drcSeedOrderWithItems('s01a', [['productName' => 'S1a', 'quantity' => '2.000', 'weightPerUnit' => '1.000']]);
    $f2 = drcSeedOrderWithItems('s01b', [['productName' => 'S1b', 'quantity' => '3.000', 'weightPerUnit' => '1.000']]);

    $driverUserId = 'stt00000-0000-0000-0000-0000000ds1';
    $driverId = 'stt10000-0000-0000-0000-0000000ds1';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    $planId = 'stt20000-0000-0000-0000-0000000ps1';
    d6aBuildAssignedPlan($planId, $driverId, [$f1['orderId'], $f2['orderId']], 'DRAFT');
    VehiclePlanService::removeOrder($planId, $f2['orderId']);

    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);
    $detail = DriverPortalService::planDetail($planId);
    assertSame(1, $detail['orderCount'], 'removed order excluded from orderCount');
    assertSame(2.0, $detail['stops'][0]['weightKg'], 'removed order excluded from the stop weight total');
});

check('T. multi-order same stop — legacy order and snapshot-reduced order on one stop sum correctly', function () {
    drcSeedBase();
    $f = sttMultiOrderSameStopFixture('t01');

    // Reduce order B's snapshot after the fact.
    $itemB = $f['orderB']['itemIds']['MOB' . 't01'];
    sttRewriteSnapshot($itemB, '4.000', '12.000', '8.000');

    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $detail = DriverPortalService::planDetail($f['planId']);
    assertSame(1, count($detail['stops']), 'both orders share one physical stop');
    $stop = $detail['stops'][0];
    assertSame(2, $stop['orderCount'], 'sanity: two orders on this stop');
    // Order A (legacy): qty 6, weight 12 (6*2.000), volume 6 (6*1.000).
    // Order B (reduced snapshot): qty 4, weight 12, volume 8.
    assertSame(10.0, $stop['quantity'], 'combined quantity: legacy 6 + reduced-snapshot 4');
    assertSame(24.0, $stop['weightKg'], 'combined weight: legacy 12 + reduced-snapshot 12');
    assertSame(14.0, $stop['volumeLtr'], 'combined volume: legacy 6 + reduced-snapshot 8');
});

check('U. decimal precision — fractional snapshot values sum exactly, no float drift', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('u01', '3.000', '2.333', '1.111');
    sttRewriteSnapshot($f['itemId'], '2.500', '5.833', '2.778');

    $seen = sttDriverDetail($f, $f['orderId']);
    assertSame(2.5, $seen['stop']['quantity'], 'exact decimal quantity');
    assertSame(5.833, $seen['stop']['weightKg'], 'exact decimal weight, no float drift');
    assertSame(2.778, $seen['stop']['volumeLtr'], 'exact decimal volume, no float drift');
});

check('V. per-item response (items array, itemsByOrder()) is completely unaffected by the stop-level switch', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('v01', '10.000', '2.000', '1.000');
    sttRewriteSnapshot($f['itemId'], '4.000', '8.000', '4.000');

    $seen = sttDriverDetail($f, $f['orderId']);
    assertTrue(count($seen['order']['items']) === 1, 'one item line');
    $item = $seen['order']['items'][0];
    // itemsByOrder() reads order_items.quantity directly -- untouched by
    // the vehicle_plan_order_items snapshot reduction above.
    assertSame(10.0, $item['quantity'], 'per-item quantity stays the original order_items value, never the reduced snapshot');
});

check('W. Driver write paths remain functionally unchanged — a real quantity-aware delivery still succeeds end to end', function () {
    drcSeedBase();
    $f = sttSnapshotFixture('w01', '10.000', '2.000', '1.000');

    drcAsDriver($f);
    $result = drcDeliverAttempt($f['planId'], $f['orderId'], [
        $f['itemId'] => ['delivered' => '10.000', 'rejected' => '0.000'],
    ]);
    assertTrue(isset($result['orderId']), 'the real DriverPortalService::deliverOrder() write path still succeeds unmodified');

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertSame('DELIVERED', $order['status'], 'order status transition still happens exactly as before this phase');
});

check('X. Driver plan-detail query count stays fixed, independent of stop/order count', function () {
    drcSeedBase();
    $f1 = sttSnapshotFixture('x01', '3.000', '1.000', '0.500');
    drcAsDriver($f1);
    $before1 = sttQuestions();
    DriverPortalService::planDetail($f1['planId']);
    $delta1 = sttQuestions() - $before1;

    drcSeedBase();
    drcSetAdmin();
    $orderIds = [];
    for ($i = 1; $i <= 5; $i++) {
        $fixture = drcSeedOrderWithItems('x0' . $i, [['productName' => 'X' . $i, 'quantity' => '2.000', 'weightPerUnit' => '1.000']]);
        Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);
        $orderIds[] = $fixture['orderId'];
    }
    $driverUserId = 'stt00000-0000-0000-0000-0000000dx1';
    $driverId = 'stt10000-0000-0000-0000-0000000dx1';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);
    $planId = 'stt20000-0000-0000-0000-0000000px1';
    d6aBuildAssignedPlan($planId, $driverId, $orderIds, 'DISPATCHED');

    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);
    $before5 = sttQuestions();
    DriverPortalService::planDetail($planId);
    $delta5 = sttQuestions() - $before5;

    assertTrue(
        abs($delta5 - $delta1) <= 3,
        "query count must not scale with stop/order count: 1-order plan used $delta1 queries, 5-order plan used $delta5"
    );
});

// ---------------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
