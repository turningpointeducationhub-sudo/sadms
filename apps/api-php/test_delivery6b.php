<?php declare(strict_types=1);

/**
 * Driver Delivery Actions (Vehicle Planning Phase 6B) test harness.
 *
 * Real HTTP calls through test_delivery6b_router.php (started here via
 * `php -S`), exercising the REAL, unmodified DriverPortalService write
 * methods, OrderService::transition(), and the delivery_events schema
 * from Phase 6A — nothing here is mocked.
 *
 * Run: php test_delivery6b.php
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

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

function assertNull(mixed $value, string $context): void
{
    if ($value !== null) {
        throw new \RuntimeException("$context: expected null, got " . var_export($value, true));
    }
}

// ---- server lifecycle ------------------------------------------------

const PORT = 8098;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_delivery6b_router.php')),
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
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200,
        CURLOPT_HTTPHEADER => ['X-Test-Role: DRIVER']]);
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
function d6bHttp(string $method, string $path, ?array $body, ?string $role, ?string $tenant = D6A_TENANT_A, ?string $driverId = null, ?string $user = null): array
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
    if ($user !== null) {
        $headers[] = "X-Test-User: $user";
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

/**
 * Fresh driver + retailer + one PACKED order + a DISPATCHED plan (one
 * stop). Every check() below calls this itself for full isolation — no
 * shared mutable state between tests, mirroring test_godown_controller.php's
 * own convention for a write-heavy suite.
 *
 * @return array{planId:string,stopId:string,orderId:string,driverId:string,driverUserId:string,retailerId:string}
 */
function d6bFixture(string $suffix, int $orderCount = 1, bool $resetBase = true): array
{
    // d6aSeedBase() truncates every shared table — a test that needs TWO
    // coexisting fixtures (e.g. to prove a reused idempotency key against
    // a DIFFERENT plan is a genuine conflict, or that another plan's stop
    // id is unreachable) must build the second one with $resetBase=false
    // so the first fixture's rows survive.
    if ($resetBase) {
        d6aSeedBase();
    }

    $driverUserId = 'u' . $suffix . '00-0000-0000-0000-000000000001';
    d6aSeedDriverUser($driverUserId);
    $driverId = 'dr' . $suffix . '0-0000-0000-0000-000000000001';
    // Explicit unique code/phone: d6aSeedDriver()'s own defaults derive
    // from the last 4 characters of $id, which collide across different
    // fixtures under this suite's own id-generation scheme (every id ends
    // in "0001"). Only matters when two fixtures coexist ($resetBase =
    // false), but applied unconditionally for simplicity.
    d6aSeedDriver($driverId, $driverUserId, ['code' => 'DRV-' . strtoupper($suffix), 'phone' => '9' . str_pad((string) (crc32($suffix) % 1_000_000_000), 9, '0', STR_PAD_LEFT)]);

    $retailerId = 'r' . $suffix . '00-0000-0000-0000-000000000001';
    d6aSeedRetailer($retailerId);

    $orderIds = [];
    for ($i = 1; $i <= $orderCount; $i++) {
        $orderId = sprintf('a%s0-0000-0000-0000-00000000000%d', $suffix, $i);
        d6aSeedOrder($orderId, $retailerId, null, ['status' => 'PACKED']);
        $orderIds[] = $orderId;
    }

    $planId = 'p' . $suffix . '00-0000-0000-0000-000000000001';
    // Explicit unique plan_number for the same reason as the driver
    // code/phone above — d6aBuildAssignedPlan()'s own default derives it
    // from the last 4 characters of $planId, which collide across
    // different fixtures under this suite's id-generation scheme.
    d6aBuildAssignedPlan($planId, $driverId, $orderIds, 'DISPATCHED', ['plan_number' => 'VP-' . strtoupper($suffix)]);
    $stopId = d6aStopIdForOrder($orderIds[0]);

    return [
        'planId' => $planId, 'stopId' => $stopId, 'orderId' => $orderIds[0], 'orderIds' => $orderIds,
        'driverId' => $driverId, 'driverUserId' => $driverUserId, 'retailerId' => $retailerId,
    ];
}

function d6bArrive(array $f, ?string $key = null): array
{
    return d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/stops/{$f['stopId']}/arrived",
        ['idempotencyKey' => $key ?? Uuid::v4()], 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
}

function d6bDeliver(array $f, string $orderId, ?string $key = null, array $extra = []): array
{
    return d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/orders/$orderId/delivered",
        ['idempotencyKey' => $key ?? Uuid::v4()] + $extra, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
}

function d6bFail(array $f, string $orderId, string $reason = 'CUSTOMER_UNAVAILABLE', ?string $key = null, array $extra = []): array
{
    return d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/orders/$orderId/failed",
        ['idempotencyKey' => $key ?? Uuid::v4(), 'reason' => $reason] + $extra, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
}

function d6bSkip(array $f, string $orderId, ?string $reason = null, ?string $key = null): array
{
    $body = ['idempotencyKey' => $key ?? Uuid::v4()];
    if ($reason !== null) {
        $body['reason'] = $reason;
    }

    return d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/orders/$orderId/skipped",
        $body, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
}

function orderStatus(string $orderId): string
{
    return (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]);
}

function eventCount(string $orderId, ?string $eventType = null): int
{
    if ($eventType === null) {
        return (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $orderId]);
    }

    return (int) Database::scalar(
        'SELECT COUNT(*) FROM delivery_events WHERE order_id = :o AND event_type = :t',
        ['o' => $orderId, 't' => $eventType]
    );
}

function historyCount(string $orderId): int
{
    return (int) Database::scalar('SELECT COUNT(*) FROM order_status_history WHERE order_id = :o', ['o' => $orderId]);
}

function retailerOutstanding(string $retailerId): string
{
    return (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $retailerId]);
}

// ============================================================================
// Arrived
// ============================================================================

check('1. Arrived: first call succeeds and records a server timestamp', function (): void {
    $f = d6bFixture('a1');
    $resp = d6bArrive($f);
    assertSame(200, $resp['status'], json_encode($resp['body']));
    assertSame($f['stopId'], $resp['body']['data']['stopId'], 'stopId echoed');
    assertTrue($resp['body']['data']['arrivedAt'] !== null, 'arrivedAt set');
});

check('2. Arrived: same idempotency key replay returns the original result, no duplicate row', function (): void {
    $f = d6bFixture('a2');
    $key = Uuid::v4();
    $first = d6bArrive($f, $key);
    $second = d6bArrive($f, $key);
    assertSame($first['body']['data']['arrivedAt'], $second['body']['data']['arrivedAt'], 'identical arrivedAt on replay');
    $count = (int) Database::scalar("SELECT COUNT(*) FROM delivery_events WHERE vehicle_plan_stop_id = :s AND event_type = 'ARRIVED'", ['s' => $f['stopId']]);
    assertSame(1, $count, 'exactly one ARRIVED row');
});

check('3. Arrived: a genuinely different key on an already-arrived stop is a harmless no-op, not a conflict', function (): void {
    $f = d6bFixture('a3');
    $first = d6bArrive($f);
    $second = d6bArrive($f); // fresh key each call
    assertSame(200, $second['status'], 'no 409 for a second distinct arrival attempt');
    assertSame($first['body']['data']['arrivedAt'], $second['body']['data']['arrivedAt'], 'original arrivedAt returned, not overwritten');
    $count = (int) Database::scalar("SELECT COUNT(*) FROM delivery_events WHERE vehicle_plan_stop_id = :s AND event_type = 'ARRIVED'", ['s' => $f['stopId']]);
    assertSame(1, $count, 'still exactly one ARRIVED row — once-per-stop holds across different keys');
});

check('4. Arrived: same key, different payload is a 409 conflict', function (): void {
    $f1 = d6bFixture('a4');
    $key = Uuid::v4();
    d6bArrive($f1, $key);
    // Same key reused against a DIFFERENT stop entirely — a materially
    // different request.
    $f2 = d6bFixture('a4b', 1, false);
    $resp = d6bHttp('POST', "/driver/vehicle-plans/{$f2['planId']}/stops/{$f2['stopId']}/arrived",
        ['idempotencyKey' => $key], 'DRIVER', D6A_TENANT_A, $f2['driverId'], $f2['driverUserId']);
    assertSame(409, $resp['status'], 'reused key with a different logical request is rejected');
});

check('5. Arrived: unauthenticated is 401', function (): void {
    $f = d6bFixture('a5');
    $resp = d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/stops/{$f['stopId']}/arrived", ['idempotencyKey' => Uuid::v4()], null);
    assertSame(401, $resp['status'], 'unauthenticated arrival attempt blocked');
});

check('6. Arrived: wrong driver in the same tenant is 404', function (): void {
    $f = d6bFixture('a6');
    $otherUserId = 'u-a6-other-0000-0000-000000000002';
    d6aSeedDriverUser($otherUserId);
    $otherDriverId = 'dr-a6-other0-0000-000000000002';
    d6aSeedDriver($otherDriverId, $otherUserId, ['code' => 'DRV-A6X', 'phone' => '9123456783']);

    $resp = d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/stops/{$f['stopId']}/arrived",
        ['idempotencyKey' => Uuid::v4()], 'DRIVER', D6A_TENANT_A, $otherDriverId, $otherUserId);
    assertSame(404, $resp['status'], "another driver's plan is 404, not 403 (no existence leak)");
});

check('7. Arrived: wrong tenant is 404', function (): void {
    $f = d6bFixture('a7');
    $tenantBUserId = 'u-a7-tb-0000-0000-0000-00000000002';
    d6aSeedDriverUser($tenantBUserId, D6A_TENANT_B);
    $tenantBDriverId = 'dr-a7-tb0-0000-0000-00000000002';
    d6aSeedDriver($tenantBDriverId, $tenantBUserId, ['tenant_id' => D6A_TENANT_B, 'code' => 'DRV-A7X', 'phone' => '9123456784']);

    $resp = d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/stops/{$f['stopId']}/arrived",
        ['idempotencyKey' => Uuid::v4()], 'DRIVER', D6A_TENANT_B, $tenantBDriverId, $tenantBUserId);
    assertSame(404, $resp['status'], 'cross-tenant arrival attempt is 404');
});

check('8. Arrived: inactive driver is blocked (403)', function (): void {
    $f = d6bFixture('a8');
    Database::update('drivers', ['is_active' => 0], 'id = :id', ['id' => $f['driverId']]);
    $resp = d6bArrive($f);
    assertSame(403, $resp['status'], 'a deactivated driver cannot record arrival even for their own plan');
});

check('9. Arrived: DRAFT plan is 409, not silently accepted', function (): void {
    d6aSeedBase();
    $driverUserId = 'u-a9-0000-0000-0000-000000000001';
    d6aSeedDriverUser($driverUserId);
    $driverId = 'dr-a9-0-0000-0000-000000000001';
    d6aSeedDriver($driverId, $driverUserId);
    $retailerId = 'r-a9-00-0000-0000-000000000001';
    d6aSeedRetailer($retailerId);
    $orderId = 'a-a900-0000-0000-0000-000000000001';
    d6aSeedOrder($orderId, $retailerId, null, ['status' => 'PACKED']);
    $planId = 'p-a900-0000-0000-0000-000000000001';
    d6aBuildAssignedPlan($planId, $driverId, [$orderId], 'DRAFT');
    $stopId = d6aStopIdForOrder($orderId);

    $resp = d6bHttp('POST', "/driver/vehicle-plans/$planId/stops/$stopId/arrived",
        ['idempotencyKey' => Uuid::v4()], 'DRIVER', D6A_TENANT_A, $driverId, $driverUserId);
    assertSame(409, $resp['status'], 'a DRAFT plan is not actionable by the driver');
});

check('10. Arrived: a stop that does not belong to this plan is 404', function (): void {
    $f1 = d6bFixture('a10');
    $f2 = d6bFixture('a10b', 1, false);
    $resp = d6bHttp('POST', "/driver/vehicle-plans/{$f1['planId']}/stops/{$f2['stopId']}/arrived",
        ['idempotencyKey' => Uuid::v4()], 'DRIVER', D6A_TENANT_A, $f1['driverId'], $f1['driverUserId']);
    assertSame(404, $resp['status'], "another plan's stop id is 404 here");
});

// ============================================================================
// Delivered
// ============================================================================

check('11. Delivered: DISPATCHED order chains to OUT_FOR_DELIVERY then DELIVERED, one event, two history rows', function (): void {
    $f = d6bFixture('d11');
    assertSame('DISPATCHED', orderStatus($f['orderId']), 'starts DISPATCHED');
    // Baseline is 1, not 0 — dispatching the plan itself already wrote one
    // PACKED->DISPATCHED order_status_history row (VehiclePlanService::
    // dispatchPlan() -> OrderService::transition(), unrelated to this
    // action) — every assertion below counts ADDITIONAL rows from here.
    $historyBefore = historyCount($f['orderId']);

    $resp = d6bDeliver($f, $f['orderId']);
    assertSame(200, $resp['status'], json_encode($resp['body']));
    assertSame('DELIVERED', $resp['body']['data']['status'], 'status is now DELIVERED');
    assertSame('DELIVERED', orderStatus($f['orderId']), 'orders.status actually updated');
    assertSame(1, eventCount($f['orderId'], 'DELIVERED'), 'exactly one DELIVERED event');
    assertSame($historyBefore + 2, historyCount($f['orderId']), 'two NEW history rows: ->OUT_FOR_DELIVERY, ->DELIVERED');
});

check('12. Delivered: an order already at OUT_FOR_DELIVERY only needs the final transition', function (): void {
    $f = d6bFixture('d12');
    $historyBefore = historyCount($f['orderId']);
    \App\Domain\OrderService::transition($f['orderId'], 'OUT_FOR_DELIVERY', null);
    assertSame($historyBefore + 1, historyCount($f['orderId']), 'one new history row from the manual pre-step above');

    $resp = d6bDeliver($f, $f['orderId']);
    assertSame(200, $resp['status'], json_encode($resp['body']));
    assertSame('DELIVERED', orderStatus($f['orderId']));
    assertSame($historyBefore + 2, historyCount($f['orderId']), 'exactly one MORE history row — no redundant OUT_FOR_DELIVERY re-transition');
});

check('13. Delivered: retrying on an already-DELIVERED order returns success without repeating financial effects', function (): void {
    $f = d6bFixture('d13');
    $historyBefore = historyCount($f['orderId']);
    d6bDeliver($f, $f['orderId']);
    $historyAfterFirst = historyCount($f['orderId']);
    $before = retailerOutstanding($f['retailerId']);
    $stockBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements');
    $invoicesBefore = (int) Database::scalar('SELECT COUNT(*) FROM invoices');

    // A different idempotency key — a genuinely new request hitting an
    // order that is simply already delivered.
    $resp = d6bDeliver($f, $f['orderId']);
    assertSame(200, $resp['status'], 'idempotent success, not an error');
    assertSame('DELIVERED', $resp['body']['data']['status']);

    assertSame(1, eventCount($f['orderId'], 'DELIVERED'), 'still exactly one DELIVERED event');
    assertSame($historyAfterFirst, historyCount($f['orderId']), 'no additional history rows on the second call');
    assertTrue($historyAfterFirst === $historyBefore + 2, 'sanity: the first call did add exactly two rows');
    assertSame($before, retailerOutstanding($f['retailerId']), 'outstanding balance unchanged on retry');
    assertSame($stockBefore, (int) Database::scalar('SELECT COUNT(*) FROM stock_movements'), 'no new stock movement');
    assertSame($invoicesBefore, (int) Database::scalar('SELECT COUNT(*) FROM invoices'), 'no new invoice');
});

check('14. Delivered: same-key replay returns the identical result, no duplicate event or transition', function (): void {
    $f = d6bFixture('d14');
    $historyBefore = historyCount($f['orderId']);
    $key = Uuid::v4();
    $first = d6bDeliver($f, $f['orderId'], $key);
    $second = d6bDeliver($f, $f['orderId'], $key);
    assertSame($first['body']['data'], $second['body']['data'], 'identical response on exact replay');
    assertSame(1, eventCount($f['orderId'], 'DELIVERED'), 'exactly one event, not two');
    assertSame($historyBefore + 2, historyCount($f['orderId']), 'exactly two NEW history rows, not four');
});

check('15. Delivered: same key + different payload is a 409 conflict', function (): void {
    $f = d6bFixture('d15');
    $key = Uuid::v4();
    d6bDeliver($f, $f['orderId'], $key, ['notes' => 'left at the counter']);
    $resp = d6bDeliver($f, $f['orderId'], $key, ['notes' => 'handed to the owner']);
    assertSame(409, $resp['status'], 'a reused key with different notes is rejected as a conflict');
});

check('16. Delivered: creditTargets/addOutstanding fire exactly once — outstanding rises by exactly the order total', function (): void {
    $f = d6bFixture('d16');
    $before = (float) retailerOutstanding($f['retailerId']);
    $resp = d6bDeliver($f, $f['orderId']);
    assertSame(200, $resp['status']);
    $after = (float) retailerOutstanding($f['retailerId']);
    $orderTotal = (float) Database::scalar('SELECT total_amount FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertTrue(abs(($after - $before) - $orderTotal) < 0.005, "outstanding rose by exactly the order total ($before -> $after, +$orderTotal expected)");

    // A second, distinct delivery attempt on the same now-DELIVERED order
    // must not move the balance again.
    d6bDeliver($f, $f['orderId']);
    $stillAfter = (float) retailerOutstanding($f['retailerId']);
    assertSame($after, $stillAfter, 'no further change on a repeat attempt');
});

check('17. Delivered: a CANCELLED order is rejected, no event, no transition', function (): void {
    $f = d6bFixture('d17');
    p28bPreGoLiveCancel($f['orderId'], 'test cancel'); // P28b: a pre-go-live cancellation (fixture)
    $resp = d6bDeliver($f, $f['orderId']);
    assertSame(409, $resp['status'], 'a cancelled order cannot be delivered');
    assertSame(0, eventCount($f['orderId'], 'DELIVERED'), 'no delivery event recorded for the rejected attempt');
});

check('18. Delivered: an order removed from the plan is 404', function (): void {
    $f = d6bFixture('d18');
    Database::update('vehicle_plan_orders', ['removed_at' => date('Y-m-d H:i:s.v'), 'active_order_id' => null],
        'vehicle_plan_id = :p AND order_id = :o', ['p' => $f['planId'], 'o' => $f['orderId']]);
    $resp = d6bDeliver($f, $f['orderId']);
    assertSame(404, $resp['status'], 'a released order is unreachable by delivery actions');
});

check('19. Delivered: wrong tenant is 404', function (): void {
    $f = d6bFixture('d19');
    $tenantBUserId = 'u-d19-tb-000-0000-00000000002';
    d6aSeedDriverUser($tenantBUserId, D6A_TENANT_B);
    $tenantBDriverId = 'dr-d19-tb-0-0000-00000000002';
    d6aSeedDriver($tenantBDriverId, $tenantBUserId, ['tenant_id' => D6A_TENANT_B, 'code' => 'DRV-D19X', 'phone' => '9123456785']);

    $resp = d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/orders/{$f['orderId']}/delivered",
        ['idempotencyKey' => Uuid::v4()], 'DRIVER', D6A_TENANT_B, $tenantBDriverId, $tenantBUserId);
    assertSame(404, $resp['status']);
});

// ============================================================================
// Failed / Skipped
// ============================================================================

check('20. Failed: valid reason inserts an event only — orders.status untouched', function (): void {
    $f = d6bFixture('f20');
    $historyBefore = historyCount($f['orderId']);
    $stockBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements');
    $invoicesBefore = (int) Database::scalar('SELECT COUNT(*) FROM invoices');
    $paymentsBefore = (int) Database::scalar('SELECT COUNT(*) FROM payments');
    $outstandingBefore = retailerOutstanding($f['retailerId']);

    $resp = d6bFail($f, $f['orderId'], 'SHOP_CLOSED');
    assertSame(200, $resp['status'], json_encode($resp['body']));
    assertSame('DISPATCHED', $resp['body']['data']['status'], 'status field in the response is unchanged');
    assertSame('DISPATCHED', orderStatus($f['orderId']), 'orders.status genuinely untouched');
    assertSame(1, eventCount($f['orderId'], 'FAILED'));
    assertSame($historyBefore, historyCount($f['orderId']), 'no NEW order_status_history row — no transition occurred at all');
    assertSame($stockBefore, (int) Database::scalar('SELECT COUNT(*) FROM stock_movements'), 'no stock effect');
    assertSame($invoicesBefore, (int) Database::scalar('SELECT COUNT(*) FROM invoices'), 'no invoice effect');
    assertSame($paymentsBefore, (int) Database::scalar('SELECT COUNT(*) FROM payments'), 'no payment effect');
    assertSame($outstandingBefore, retailerOutstanding($f['retailerId']), 'no outstanding-balance effect');
});

check('21. Failed: missing reason is a validation error', function (): void {
    $f = d6bFixture('f21');
    $resp = d6bHttp('POST', "/driver/vehicle-plans/{$f['planId']}/orders/{$f['orderId']}/failed",
        ['idempotencyKey' => Uuid::v4()], 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
    assertSame(422, $resp['status'], 'reason is required for Failed');
});

check('22. Failed: an invalid reason value is rejected', function (): void {
    $f = d6bFixture('f22');
    $resp = d6bFail($f, $f['orderId'], 'NOT_A_REAL_REASON');
    assertSame(422, $resp['status']);
});

check('23. Failed: a repeated attempt with a NEW key creates a second event, preserving history', function (): void {
    $f = d6bFixture('f23');
    d6bFail($f, $f['orderId'], 'SHOP_CLOSED');
    $resp = d6bFail($f, $f['orderId'], 'CUSTOMER_UNAVAILABLE');
    assertSame(200, $resp['status']);
    assertSame(2, eventCount($f['orderId'], 'FAILED'), 'two independent FAILED events preserved');
    assertSame('DISPATCHED', orderStatus($f['orderId']), 'still untouched after two failed attempts');
});

check('24. Failed: same-key replay does not duplicate the event', function (): void {
    $f = d6bFixture('f24');
    $key = Uuid::v4();
    d6bFail($f, $f['orderId'], 'SHOP_CLOSED', $key);
    d6bFail($f, $f['orderId'], 'SHOP_CLOSED', $key);
    assertSame(1, eventCount($f['orderId'], 'FAILED'));
});

check('25. Skipped: reason is optional', function (): void {
    $f = d6bFixture('f25');
    $resp = d6bSkip($f, $f['orderId'], null);
    assertSame(200, $resp['status'], json_encode($resp['body']));
    assertSame(1, eventCount($f['orderId'], 'SKIPPED'));
});

check('26. Skipped: event-only, orders.status untouched, needsReconciliation true afterward', function (): void {
    $f = d6bFixture('f26');
    d6bSkip($f, $f['orderId'], 'RESCHEDULE_REQUESTED');
    assertSame('DISPATCHED', orderStatus($f['orderId']));
    $resp = d6bHttp('GET', "/driver/vehicle-plans/{$f['planId']}", null, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
    $order = $resp['body']['data']['stops'][0]['orders'][0];
    assertSame('SKIPPED', $order['latestEvent']['type']);
    assertSame(true, $order['needsReconciliation']);
});

check('27. Failed/Skipped: a DELIVERED order can no longer be marked Failed', function (): void {
    $f = d6bFixture('f27');
    d6bDeliver($f, $f['orderId']);
    $resp = d6bFail($f, $f['orderId'], 'SHOP_CLOSED');
    assertSame(409, $resp['status'], 'a delivered order is terminal for Failed too');
});

// ============================================================================
// Multi-order stop independence
// ============================================================================

check('28. Multi-order stop: one order Delivered while a sibling at the SAME stop is Failed, fully independent', function (): void {
    $f = d6bFixture('m28', 2);
    [$order1, $order2] = $f['orderIds'];
    $stop1 = d6aStopIdForOrder($order1);
    $stop2 = d6aStopIdForOrder($order2);
    assertSame($stop1, $stop2, 'both orders share the same physical stop (same retailer, null address)');

    d6bDeliver($f, $order1);
    d6bFail($f, $order2, 'CUSTOMER_REFUSED');

    assertSame('DELIVERED', orderStatus($order1));
    assertSame('DISPATCHED', orderStatus($order2), 'sibling order untouched by order1\'s delivery');

    $resp = d6bHttp('GET', "/driver/vehicle-plans/{$f['planId']}", null, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
    $byId = [];
    foreach ($resp['body']['data']['stops'][0]['orders'] as $o) {
        $byId[$o['orderId']] = $o;
    }
    assertSame('DELIVERED', $byId[$order1]['status']);
    assertSame('DISPATCHED', $byId[$order2]['status']);
    assertSame(true, $byId[$order2]['needsReconciliation']);
    assertSame(false, $byId[$order1]['needsReconciliation']);
});

// ============================================================================
// Read DTO — allowedActions / canRecordArrival / no sensitive leakage
// ============================================================================

check('29. Read DTO: allowedActions reflects DISPATCHED-eligible vs. terminal orders correctly', function (): void {
    $f = d6bFixture('r29', 2);
    [$order1, $order2] = $f['orderIds'];
    d6bDeliver($f, $order1);

    $resp = d6bHttp('GET', "/driver/vehicle-plans/{$f['planId']}", null, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
    $byId = [];
    foreach ($resp['body']['data']['stops'][0]['orders'] as $o) {
        $byId[$o['orderId']] = $o;
    }
    assertSame([], $byId[$order1]['allowedActions'], 'a DELIVERED order allows nothing further');
    assertSame(['DELIVERED', 'FAILED', 'SKIPPED'], $byId[$order2]['allowedActions'], 'still-DISPATCHED order allows all three');
});

check('30. Read DTO: canRecordArrival flips false once a stop has arrived', function (): void {
    $f = d6bFixture('r30');
    $before = d6bHttp('GET', "/driver/vehicle-plans/{$f['planId']}", null, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
    assertSame(true, $before['body']['data']['stops'][0]['canRecordArrival']);

    d6bArrive($f);

    $after = d6bHttp('GET', "/driver/vehicle-plans/{$f['planId']}", null, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
    assertSame(false, $after['body']['data']['stops'][0]['canRecordArrival']);
});

check('31. Read DTO: idempotency keys/fingerprints never appear in the public DTO', function (): void {
    $f = d6bFixture('r31');
    d6bArrive($f);
    d6bDeliver($f, $f['orderId']);
    $resp = d6bHttp('GET', "/driver/vehicle-plans/{$f['planId']}", null, 'DRIVER', D6A_TENANT_A, $f['driverId'], $f['driverUserId']);
    $raw = json_encode($resp['body']);
    foreach (['idempotencyKey', 'idempotency_key', 'requestFingerprint', 'request_fingerprint', 'outstandingAmount', 'costPrice'] as $forbidden) {
        assertTrue(stripos($raw, $forbidden) === false, "\"$forbidden\" must never appear in the driver DTO");
    }
});

// ============================================================================
// Architecture / regression locks
// ============================================================================

check('32. Deadlock classification: only genuine transient deadlocks are retried (reflection, mirrors Phase 4\'s own test)', function (): void {
    $ref = new \ReflectionMethod(\App\Domain\DriverPortalService::class, 'isTransientDeadlock');

    $deadlock = new \PDOException('Deadlock found when trying to get lock');
    $deadlock->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
    assertTrue($ref->invoke(null, $deadlock), 'SQLSTATE 40001 / driver 1213 is retried');

    $lockWaitTimeout = new \PDOException('Lock wait timeout exceeded');
    $lockWaitTimeout->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];
    assertTrue($ref->invoke(null, $lockWaitTimeout), 'lock-wait-timeout (1205) is also retryable');

    $uniqueViolation = new \PDOException('Duplicate entry');
    $uniqueViolation->errorInfo = ['23000', 1062, "Duplicate entry 'x' for key 'y'"];
    assertTrue(!$ref->invoke(null, $uniqueViolation), 'a non-deadlock PDOException (e.g. unique violation) is NOT retried');
});

check('33. No Driver write route beyond the four approved delivery actions', function (): void {
    $routes = file_get_contents(__DIR__ . '/src/routes.php');
    $driverPortalLines = array_values(array_filter(
        explode("\n", $routes),
        static fn (string $line): bool => str_contains($line, "'/driver/")
    ));
    // Updated for Phase 6E1: 3 new '/driver/...' routes for Proof-of-
    // Delivery evidence (stage, finalize, DELIVERED-only recovery
    // resolver) — see test_delivery6a.php's own test 19 for the identical
    // update and reasoning. The 4th new Phase 6E1 route (authenticated
    // evidence viewing) is deliberately outside '/driver/' entirely, so it
    // never appears in this count either.
    // Updated for P21 (2026-10-02): +2 approved DRIVER-only routes — POST .../orders/{orderId}/delivery-quote (read-only)
    // and POST .../orders/{orderId}/complete-delivery (the Delivered screen). Still a closed list: any other new route fails.
    assertSame(11, count($driverPortalLines), '2 existing GET + 4 delivery-action POST routes + 3 Proof-of-Delivery routes (Phase 6E1) + 2 P21 routes, nothing more');
    foreach ($driverPortalLines as $line) {
        assertTrue(str_contains($line, "'DRIVER'"), "every Driver Portal route must stay DRIVER-only: $line");
    }
});

check('34. OrderStatus::PERMITTED_BY_ROLE still has no DRIVER key — the generic endpoint remains fully closed', function (): void {
    assertTrue(
        !array_key_exists('DRIVER', \App\Domain\OrderStatus::PERMITTED_BY_ROLE),
        'Phase 6B must never widen this map'
    );
});

check('35. A rejected action leaves the database exactly as it was before the attempt', function (): void {
    $f = d6bFixture('r35');
    p28bPreGoLiveCancel($f['orderId'], 'pre-cancelled for this test'); // P28b: a pre-go-live cancellation (fixture)
    $ordersBefore = (int) Database::scalar('SELECT COUNT(*) FROM orders');
    $eventsBefore = (int) Database::scalar('SELECT COUNT(*) FROM delivery_events');
    $historyBefore = historyCount($f['orderId']);

    $resp = d6bFail($f, $f['orderId'], 'SHOP_CLOSED');
    assertSame(409, $resp['status'], 'a cancelled order cannot be marked Failed either');

    assertSame($ordersBefore, (int) Database::scalar('SELECT COUNT(*) FROM orders'), 'no row count change');
    assertSame($eventsBefore, (int) Database::scalar('SELECT COUNT(*) FROM delivery_events'), 'no event inserted for the rejected attempt');
    assertSame($historyBefore, historyCount($f['orderId']), 'no history row added');
});

// ============================================================================

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
