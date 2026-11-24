<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 6C — Admin Delivery Progress and Exception
 * Management test harness. Same real-DB, real-code approach as every
 * prior Vehicle Planning suite: points the REAL, unmodified core classes
 * (plus the new DeliveryProgressClassifier and the Phase 6C extensions to
 * VehiclePlanService/VehiclePlanController) at the shared
 * sadms_delivery6a_test scratch database, driving everything that matters
 * through a real HTTP request against test_delivery6c_router.php.
 *
 * Run: php test_delivery6c.php
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Database;
use App\Domain\DriverPortalService;
use App\Domain\OrderService;
use App\Domain\VehiclePlanService;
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

// ---- server lifecycle ------------------------------------------------

const PORT = 8992;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_delivery6c_router.php')),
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
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300,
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
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
});

function adminHttp(string $method, string $path, string $tenant = D6A_TENANT_A): array
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . $tenant, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'raw' => $raw, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

function driverHttp(string $method, string $path, string $driverId, string $userId): array
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . $userId, 'X-Test-Driver-Id: ' . $driverId],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

// ---- shared fixture ----------------------------------------------------

const C_RETAILER = 'c6000000-0000-0000-0000-000000000001';
const C_ADDRESS = 'c6000000-0000-0000-0000-000000000002';
const C_DRIVER_USER = '96000000-0000-0000-0000-000000000001';
const C_DRIVER = '96000000-0000-0000-0000-000000000002';

function c6ResetFixture(): array
{
    d6aSeedBase();
    d6aSeedRetailer(C_RETAILER);
    d6aSeedAddress(C_ADDRESS, C_RETAILER);
    d6aSeedDriverUser(C_DRIVER_USER);
    $driver = d6aSeedDriver(C_DRIVER, C_DRIVER_USER);

    return $driver;
}

// =========================================================================
// 1. Exclusive progress invariant + multi-order mixed outcomes
// =========================================================================

check('1. progress totals are exclusive: delivered+cancelled+exceptions+pending === totalOrders, across a genuine mix', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000001';
    $oDelivered = 'e6000000-0000-0000-0000-000000000001';
    $oCancelled = 'e6000000-0000-0000-0000-000000000002';
    $oException = 'e6000000-0000-0000-0000-000000000003';
    $oPending = 'e6000000-0000-0000-0000-000000000004';

    foreach ([$oDelivered, $oCancelled, $oException, $oPending] as $id) {
        d6aSeedOrder($id, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    }
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oDelivered, $oCancelled, $oException, $oPending], 'DISPATCHED');

    d6aSetDriver(C_DRIVER_USER, C_DRIVER);
    DriverPortalService::deliverOrder($planId, $oDelivered, Uuid::v4(), []);
    DriverPortalService::failOrder($planId, $oException, Uuid::v4(), 'SHOP_CLOSED', null);

    d6aSetAdmin();
    p28bPreGoLiveCancel($oCancelled, 'test cancel'); // P28b: a pre-go-live cancellation (fixture)

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    assertSame(200, $detail['status'], 'detail status');
    $progress = $detail['body']['data']['deliveryProgress'];

    assertSame(4, $progress['totalOrders'], 'totalOrders');
    assertSame(1, $progress['delivered'], 'delivered');
    assertSame(1, $progress['cancelled'], 'cancelled');
    assertSame(1, $progress['exceptions'], 'exceptions');
    assertSame(1, $progress['pending'], 'pending');
    assertSame(
        $progress['totalOrders'],
        $progress['delivered'] + $progress['cancelled'] + $progress['exceptions'] + $progress['pending'],
        'exclusive-bucket invariant'
    );
    assertSame(4, count($detail['body']['data']['orders']), 'orders[] length matches totalOrders');
});

check('2. multi-order stop: one DELIVERED + one FAILED at the SAME stop, counted independently', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000002';
    $o1 = 'e6000000-0000-0000-0000-000000000011';
    $o2 = 'e6000000-0000-0000-0000-000000000012';
    d6aSeedOrder($o1, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aSeedOrder($o2, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$o1, $o2], 'DISPATCHED');

    d6aSetDriver(C_DRIVER_USER, C_DRIVER);
    DriverPortalService::deliverOrder($planId, $o1, Uuid::v4(), []);
    DriverPortalService::failOrder($planId, $o2, Uuid::v4(), 'CUSTOMER_UNAVAILABLE', null);

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $progress = $detail['body']['data']['deliveryProgress'];
    assertSame(1, $progress['delivered'], 'one delivered');
    assertSame(1, $progress['exceptions'], 'one exception');
    assertSame(1, count($detail['body']['data']['stops']), 'both orders share exactly one physical stop');
});

// =========================================================================
// 3-5. Exception lifecycle
// =========================================================================

check('3. latest Failed/Skipped while DISPATCHED marks needsReconciliation, with reason and timestamp', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000003';
    $oId = 'e6000000-0000-0000-0000-000000000021';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(C_DRIVER_USER, C_DRIVER);
    DriverPortalService::failOrder($planId, $oId, Uuid::v4(), 'ADDRESS_NOT_FOUND', 'Could not locate shop');

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $order = $detail['body']['data']['orders'][0];
    assertSame(true, $order['needsReconciliation'], 'needsReconciliation true');
    assertSame('FAILED', $order['latestEvent']['type'], 'latest event type');
    assertSame('ADDRESS_NOT_FOUND', $order['latestEvent']['reason'], 'latest event reason');
    assertTrue($order['latestEvent']['occurredAt'] !== null, 'latest event has a server timestamp');
    assertSame(1, $detail['body']['data']['deliveryProgress']['exceptions'], 'counted as exception');
});

check('4. a LATER Delivered resolves the exception without deleting the earlier Failed event', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000004';
    $oId = 'e6000000-0000-0000-0000-000000000022';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(C_DRIVER_USER, C_DRIVER);
    DriverPortalService::failOrder($planId, $oId, Uuid::v4(), 'CUSTOMER_UNAVAILABLE', 'Try again later');
    DriverPortalService::deliverOrder($planId, $oId, Uuid::v4(), ['recipientName' => 'Shop Owner']);

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $order = $detail['body']['data']['orders'][0];
    assertSame('DELIVERED', $order['status'], 'status now DELIVERED');
    assertSame(false, $order['needsReconciliation'], 'no longer needs reconciliation');
    assertSame(0, $detail['body']['data']['deliveryProgress']['exceptions'], 'zero exceptions');
    assertSame(1, $detail['body']['data']['deliveryProgress']['delivered'], 'one delivered');

    $eventTypes = array_column($detail['body']['data']['deliveryEvents']['events'], 'eventType');
    assertTrue(in_array('FAILED', $eventTypes, true), 'the earlier FAILED event is still in history, not deleted');
    assertTrue(in_array('DELIVERED', $eventTypes, true), 'the DELIVERED event is also present');
    assertSame(2, count($eventTypes), 'exactly two events total — nothing overwritten or removed');
});

check('5. a LATER Admin Cancelled resolves the exception the same way', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000005';
    $oId = 'e6000000-0000-0000-0000-000000000023';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(C_DRIVER_USER, C_DRIVER);
    DriverPortalService::failOrder($planId, $oId, Uuid::v4(), 'GOODS_DAMAGED', null);

    d6aSetAdmin();
    p28bPreGoLiveCancel($oId, 'Goods damaged in transit — cancelling'); // P28b: a pre-go-live cancellation (fixture)

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $order = $detail['body']['data']['orders'][0];
    assertSame('CANCELLED', $order['status'], 'status now CANCELLED');
    assertSame(false, $order['needsReconciliation'], 'no longer needs reconciliation');
    assertSame(1, $detail['body']['data']['deliveryProgress']['cancelled'], 'counted as cancelled, not exception');
    assertSame(0, $detail['body']['data']['deliveryProgress']['exceptions'], 'zero exceptions');
});

check('6. repeated Failed attempts (new key each time) are all retained in history; the latest drives the badge', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000006';
    $oId = 'e6000000-0000-0000-0000-000000000024';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(C_DRIVER_USER, C_DRIVER);
    DriverPortalService::failOrder($planId, $oId, Uuid::v4(), 'SHOP_CLOSED', 'First attempt');
    DriverPortalService::failOrder($planId, $oId, Uuid::v4(), 'CUSTOMER_UNAVAILABLE', 'Second attempt');
    DriverPortalService::failOrder($planId, $oId, Uuid::v4(), 'RESCHEDULE_REQUESTED', 'Third attempt');

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $order = $detail['body']['data']['orders'][0];
    assertSame('RESCHEDULE_REQUESTED', $order['latestEvent']['reason'], 'badge reflects the latest attempt');
    assertSame(3, $detail['body']['data']['deliveryEvents']['total'], 'all three attempts retained');
    assertSame(1, $detail['body']['data']['deliveryProgress']['exceptions'], 'still exactly one exception, not three');
});

// =========================================================================
// 7. Deterministic ordering
// =========================================================================

check('7. equal-timestamp events are ordered deterministically (created_at DESC, id DESC)', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000007';
    $oId = 'e6000000-0000-0000-0000-000000000025';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');
    $stopId = d6aStopIdForOrder($oId);

    $sameTs = '2026-09-08 10:00:00.000';
    $idLow = 'aaaaaaaa-0000-0000-0000-000000000001';
    $idHigh = 'zzzzzzzz-0000-0000-0000-000000000002';
    d6aSeedEvent($planId, $stopId, $oId, 'FAILED', C_DRIVER, D6A_ADMIN_ID, ['id' => $idLow, 'created_at' => $sameTs, 'failure_reason' => 'SHOP_CLOSED']);
    d6aSeedEvent($planId, $stopId, $oId, 'SKIPPED', C_DRIVER, D6A_ADMIN_ID, ['id' => $idHigh, 'created_at' => $sameTs]);

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $ids = array_column($detail['body']['data']['deliveryEvents']['events'], 'id');
    assertSame([$idHigh, $idLow], $ids, 'id DESC breaks the created_at tie deterministically');
});

// =========================================================================
// 8. Historical zero-event plan
// =========================================================================

check('8. a plan with zero delivery_events reads safely: correct pending count, empty history, no crash', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000008';
    $oId = 'e6000000-0000-0000-0000-000000000026';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    assertSame(200, $detail['status'], 'no crash');
    $progress = $detail['body']['data']['deliveryProgress'];
    assertSame(1, $progress['pending'], 'the untouched order is pending');
    assertSame(0, $progress['delivered'] + $progress['cancelled'] + $progress['exceptions'], 'every other bucket is zero');
    assertSame(0, $detail['body']['data']['deliveryEvents']['total'], 'zero events');
    assertSame([], $detail['body']['data']['deliveryEvents']['events'], 'empty events array');
    assertSame(false, $detail['body']['data']['deliveryEvents']['hasMore'], 'hasMore false');
    assertSame(null, $detail['body']['data']['orders'][0]['latestEvent'], 'latestEvent null');
});

// =========================================================================
// 9/10. Removed assignment vs. historical event visibility
// =========================================================================

check('9/10. a removed order is excluded from active progress, but its historical event is still visible', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000009';
    $oKeep = 'e6000000-0000-0000-0000-000000000031';
    $oRemoved = 'e6000000-0000-0000-0000-000000000032';
    // Same retailer/address as $oKeep so they share one physical stop — the
    // stop survives $oRemoved's removal (cleanupStopIfEmpty only deletes an
    // EMPTY stop), so the seeded event's FK target is never cascade-deleted.
    d6aSeedOrder($oKeep, C_RETAILER, C_ADDRESS, ['status' => 'APPROVED']);
    d6aSeedOrder($oRemoved, C_RETAILER, C_ADDRESS, ['status' => 'APPROVED']);

    d6aSetAdmin();
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oKeep, $oRemoved], 'DRAFT');
    $stopId = d6aStopIdForOrder($oRemoved);
    d6aSeedEvent($planId, $stopId, $oRemoved, 'ARRIVED', C_DRIVER, D6A_ADMIN_ID, ['id' => Uuid::v4(), 'order_id' => null, 'stop_arrival_flag' => 1]);
    d6aSeedEvent($planId, $stopId, $oRemoved, 'FAILED', C_DRIVER, D6A_ADMIN_ID, ['failure_reason' => 'SHOP_CLOSED']);

    VehiclePlanService::removeOrder($planId, $oRemoved);

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $orderIds = array_column($detail['body']['data']['orders'], 'orderId');
    assertTrue(!in_array($oRemoved, $orderIds, true), 'removed order absent from the active orders[] list');
    assertSame(1, $detail['body']['data']['deliveryProgress']['totalOrders'], 'progress totals exclude the removed order');

    $eventOrderIds = array_column($detail['body']['data']['deliveryEvents']['events'], 'orderId');
    assertTrue(in_array($oRemoved, $eventOrderIds, true), 'the removed order\'s historical FAILED event is still visible in the event-history panel');
    assertSame(2, $detail['body']['data']['deliveryEvents']['total'], 'both historical events (ARRIVED + FAILED) preserved');
});

// =========================================================================
// 11. Tenant isolation
// =========================================================================

check('11. a plan in another tenant is a 404 to this Admin, both in detail and simply absent from the list', function (): void {
    c6ResetFixture();
    Database::insert('retailers', ['id' => 'c6000000-0000-0000-0000-0000000000b1', 'tenant_id' => D6A_TENANT_B, 'shop_name' => 'Tenant B Shop', 'code' => 'TB1']);
    Database::insert('vehicles', ['id' => 'd6b00000-0000-0000-0000-000000000001', 'tenant_id' => D6A_TENANT_B, 'code' => 'VEHB', 'registration_number' => 'TB1234', 'is_active' => 1]);
    Database::insert('users', ['id' => 'u6b00000-0000-0000-0000-000000000001', 'tenant_id' => D6A_TENANT_B, 'name' => 'B Admin', 'role' => 'SUPER_ADMIN']);
    $planId = 'd6b00000-0000-0000-0000-000000000099';
    Database::insert('vehicle_plans', [
        'id' => $planId, 'tenant_id' => D6A_TENANT_B, 'plan_number' => 'VPB-0001', 'plan_date' => date('Y-m-d'),
        'vehicle_id' => 'd6b00000-0000-0000-0000-000000000001', 'driver_name' => 'B Driver', 'driver_phone' => '9000000001',
        'vehicle_registration_number' => 'TB1234', 'status' => 'DRAFT', 'created_by_user_id' => 'u6b00000-0000-0000-0000-000000000001',
    ]);

    $detail = adminHttp('GET', "/vehicle-plans/$planId", D6A_TENANT_A);
    assertSame(404, $detail['status'], 'cross-tenant plan is a 404, not a 403 or a leaked 200');

    $list = adminHttp('GET', '/vehicle-plans', D6A_TENANT_A);
    $planIds = array_column($list['body']['data'], 'planId');
    assertTrue(!in_array($planId, $planIds, true), 'the other tenant\'s plan never appears in this tenant\'s list');
});

// =========================================================================
// 12. Role isolation
// =========================================================================

check('12. DRIVER is denied both the Admin list and the Admin detail endpoint', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000012';
    $oId = 'e6000000-0000-0000-0000-000000000041';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    $list = driverHttp('GET', '/vehicle-plans', C_DRIVER, C_DRIVER_USER);
    assertSame(403, $list['status'], 'DRIVER denied the Admin plan list');

    $detail = driverHttp('GET', "/vehicle-plans/$planId", C_DRIVER, C_DRIVER_USER);
    assertSame(403, $detail['status'], 'DRIVER denied the Admin plan detail (their own Driver-facing detail lives at a different route)');
});

// =========================================================================
// 13. Event-history limit / hasMore
// =========================================================================

check('13. the event-history cap reports hasMore honestly once genuinely exceeded, without silently truncating below it', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000013';
    $oId = 'e6000000-0000-0000-0000-000000000042';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');
    $stopId = d6aStopIdForOrder($oId);

    // 505 rows — genuinely past VehiclePlanService::HISTORY_LIMIT (500),
    // not merely trusted from reading the source.
    for ($i = 0; $i < 505; $i++) {
        d6aSeedEvent($planId, $stopId, $oId, 'SKIPPED', C_DRIVER, D6A_ADMIN_ID, [
            'created_at' => sprintf('2026-09-08 10:%02d:%02d.000', intdiv($i, 60) % 60, $i % 60),
        ]);
    }

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $history = $detail['body']['data']['deliveryEvents'];
    assertSame(500, $history['total'], 'capped at exactly HISTORY_LIMIT, not silently fewer');
    assertSame(true, $history['hasMore'], 'hasMore correctly reports the cap was exceeded');
    assertSame(500, count($history['events']), 'the events array itself matches total');
    assertTrue(is_string($history['nextCursor']) && $history['nextCursor'] !== '', 'a usable nextCursor is provided when hasMore is true');
});

check('13b. history-pagination gate: the remaining events beyond the first 500 are genuinely retrievable via the cursor endpoint, with no gaps or duplicates', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-00000000013b';
    $oId = 'e6000000-0000-0000-0000-00000000013c';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');
    $stopId = d6aStopIdForOrder($oId);

    for ($i = 0; $i < 505; $i++) {
        d6aSeedEvent($planId, $stopId, $oId, 'SKIPPED', C_DRIVER, D6A_ADMIN_ID, [
            'id' => sprintf('e6130000-0000-0000-0000-%012d', $i),
            'created_at' => sprintf('2026-09-08 10:%02d:%02d.000', intdiv($i, 60) % 60, $i % 60),
        ]);
    }

    $page1 = adminHttp('GET', "/vehicle-plans/$planId")['body']['data']['deliveryEvents'];
    assertSame(true, $page1['hasMore'], 'page 1 reports more');

    $page2 = adminHttp('GET', "/vehicle-plans/$planId/delivery-events?cursor=" . urlencode($page1['nextCursor']))['body']['data'];
    assertSame(false, $page2['hasMore'], 'page 2 is the final page — exactly 5 events remain (505 - 500)');
    assertSame(5, $page2['total'], 'exactly the remaining 5 events');
    assertSame(null, $page2['nextCursor'], 'no cursor past the last page');

    $page1Ids = array_column($page1['events'], 'id');
    $page2Ids = array_column($page2['events'], 'id');
    assertSame([], array_intersect($page1Ids, $page2Ids), 'zero overlap between pages');
    assertSame(505, count($page1Ids) + count($page2Ids), 'together the two pages account for every seeded event exactly once');

    // Deterministic ordering carries across the page boundary: the last id
    // of page 1 must sort immediately before the first id of page 2 under
    // the same created_at DESC, id DESC rule the single-page test already
    // proves for ties.
    $allIds = array_merge($page1Ids, $page2Ids);
    $sorted = $allIds;
    usort($sorted, fn ($a, $b) => strcmp($b, $a)); // these ids are monotonically increasing with seed order (oldest->newest), so DESC id sort mirrors DESC created_at here since timestamps are also strictly increasing with $i
    assertSame($sorted, $allIds, 'no gap or reordering across the page boundary');
});

check('13c. history pagination is tenant-scoped and role-scoped identically to the embedded history', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-00000000013d';
    $oId = 'e6000000-0000-0000-0000-00000000013d';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    $fakeCursor = base64_encode('2026-01-01 00:00:00.000|zzzzzzzz-0000-0000-0000-000000000000');

    $crossTenant = adminHttp('GET', "/vehicle-plans/$planId/delivery-events?cursor=" . urlencode($fakeCursor), D6A_TENANT_B);
    assertSame(404, $crossTenant['status'], 'a plan from another tenant is a 404, cursor endpoint included');

    $driverDenied = driverHttp('GET', "/vehicle-plans/$planId/delivery-events?cursor=" . urlencode($fakeCursor), C_DRIVER, C_DRIVER_USER);
    assertSame(403, $driverDenied['status'], 'DRIVER denied the cursor endpoint the same as the embedded history');

    $malformed = adminHttp('GET', "/vehicle-plans/$planId/delivery-events?cursor=not-valid-base64!!!");
    assertSame(422, $malformed['status'], 'a malformed cursor is a clear validation error, never a silent empty page');

    $noSensitive = adminHttp('GET', "/vehicle-plans/$planId/delivery-events?cursor=" . urlencode($fakeCursor));
    assertTrue(!str_contains($noSensitive['raw'], 'idempotencyKey'), 'no idempotencyKey in the paginated response either');
    assertTrue(!str_contains($noSensitive['raw'], 'recipientPhone'), 'no recipientPhone in the paginated response either');
});

// =========================================================================
// 14. No sensitive DTO leakage
// =========================================================================

check('14. idempotency keys, fingerprints, recorded_by_user_id and recipient phone never appear in the Admin DTO', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000014';
    $oId = 'e6000000-0000-0000-0000-000000000043';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(C_DRIVER_USER, C_DRIVER);
    DriverPortalService::deliverOrder($planId, $oId, Uuid::v4(), ['recipientName' => 'Shop Owner', 'recipientPhone' => '9988776655']);

    $detail = adminHttp('GET', "/vehicle-plans/$planId");
    $raw = $detail['raw'];
    assertTrue(!str_contains($raw, 'idempotencyKey'), 'no idempotencyKey field');
    assertTrue(!str_contains($raw, 'requestFingerprint'), 'no requestFingerprint field');
    assertTrue(!str_contains($raw, 'recordedByUserId'), 'no recordedByUserId field');
    assertTrue(!str_contains($raw, 'recipientPhone'), 'no recipientPhone field');
    assertTrue(!str_contains($raw, '9988776655'), 'the actual phone value never leaks either');
    assertTrue(str_contains($raw, 'Shop Owner'), 'recipientName IS present, as designed');
});

// =========================================================================
// 15. Fixed query count / no N+1
// =========================================================================

check('15. the plan-list delivery-progress batching is a fixed query count, independent of page size', function (): void {
    c6ResetFixture();

    $questions = fn (): int => (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);

    // 2 plans, one order each.
    for ($i = 1; $i <= 2; $i++) {
        $oId = sprintf('e6100000-0000-0000-0000-%012d', $i);
        d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
        d6aBuildAssignedPlan(sprintf('d6100000-0000-0000-0000-%012d', $i), C_DRIVER, [$oId], 'DISPATCHED');
    }
    $before2 = $questions();
    adminHttp('GET', '/vehicle-plans');
    $delta2 = $questions() - $before2;

    // 4 more plans (6 total), same shape.
    for ($i = 3; $i <= 6; $i++) {
        $oId = sprintf('e6100000-0000-0000-0000-%012d', $i);
        d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED']);
        d6aBuildAssignedPlan(sprintf('d6100000-0000-0000-0000-%012d', $i), C_DRIVER, [$oId], 'DISPATCHED');
    }
    $before6 = $questions();
    adminHttp('GET', '/vehicle-plans');
    $delta6 = $questions() - $before6;

    assertTrue(
        abs($delta6 - $delta2) <= 3,
        "query count must not scale with plan count: 2-plan page used $delta2 queries, 6-plan page used $delta6"
    );
});

// =========================================================================
// 16. Zero financial mutation from any Phase 6C read path
// =========================================================================

check('16. every new Phase 6C read path causes zero financial or status mutation', function (): void {
    c6ResetFixture();
    $planId = 'd6000000-0000-0000-0000-000000000016';
    $oId = 'e6000000-0000-0000-0000-000000000044';
    d6aSeedOrder($oId, C_RETAILER, C_ADDRESS, ['status' => 'PACKED', 'sales_executive_id' => null]);
    d6aBuildAssignedPlan($planId, C_DRIVER, [$oId], 'DISPATCHED');

    d6aSetDriver(C_DRIVER_USER, C_DRIVER);
    DriverPortalService::failOrder($planId, $oId, Uuid::v4(), 'SHOP_CLOSED', null);

    $snapshot = fn (): array => [
        'orderStatus' => Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $oId]),
        'outstanding' => Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => C_RETAILER]),
        'stockMovements' => (int) Database::scalar('SELECT COUNT(*) FROM stock_movements', []),
        'invoices' => (int) Database::scalar('SELECT COUNT(*) FROM invoices', []),
        'payments' => (int) Database::scalar('SELECT COUNT(*) FROM payments', []),
        'events' => (int) Database::scalar('SELECT COUNT(*) FROM delivery_events', []),
    ];

    $before = $snapshot();

    adminHttp('GET', '/vehicle-plans');
    adminHttp('GET', "/vehicle-plans/$planId");
    adminHttp('GET', "/vehicle-plans/$planId");

    $after = $snapshot();
    assertSame($before, $after, 'reading the Admin list and detail (repeatedly) must never change any of these figures');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
