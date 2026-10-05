<?php declare(strict_types=1);

/**
 * Delivery Execution Foundation (Vehicle Planning Phase 6A) test harness.
 *
 * Phase 6A ships no write endpoint at all — every scenario here is either
 * (a) a direct-SQL migration/constraint test against the real schema, or
 * (b) a real HTTP GET through test_delivery6a_router.php (started here via
 * `php -S`), exercising the REAL, unmodified DriverPortalService and
 * VehiclePlanService::detail() read paths.
 *
 * Run: php test_delivery6a.php
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';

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

function assertThrows(callable $fn, string $context): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return;
    }
    throw new \RuntimeException("$context: expected an exception, none was thrown");
}

// ============================================================================
// Migration / schema integrity — direct SQL, no HTTP involved
// ============================================================================

check('1. delivery_events table exists with the expected columns', function (): void {
    $cols = Database::select("SHOW COLUMNS FROM delivery_events");
    $names = array_column($cols, 'Field');
    foreach ([
        'id', 'tenant_id', 'vehicle_plan_id', 'vehicle_plan_stop_id', 'order_id', 'event_type',
        'stop_arrival_flag', 'recorded_by_driver_id', 'recorded_by_user_id', 'idempotency_key',
        'request_fingerprint', 'recipient_name', 'recipient_phone', 'notes', 'failure_reason',
        'latitude', 'longitude', 'created_at',
    ] as $expected) {
        assertTrue(in_array($expected, $names, true), "missing column $expected");
    }
});

check('2. FK integrity: plan/stop/order/driver/user/tenant constraints all present', function (): void {
    $constraints = Database::select(
        "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_events' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    );
    $names = array_column($constraints, 'CONSTRAINT_NAME');
    foreach ([
        'fk_delivery_events_tenant', 'fk_delivery_events_plan', 'fk_delivery_events_stop',
        'fk_delivery_events_order', 'fk_delivery_events_driver', 'fk_delivery_events_user',
    ] as $expected) {
        assertTrue(in_array($expected, $names, true), "missing FK $expected");
    }
});

check('3. indexes for plan/order/stop history all present', function (): void {
    $indexes = Database::select("SHOW INDEX FROM delivery_events");
    $names = array_unique(array_column($indexes, 'Key_name'));
    foreach ([
        'ix_delivery_events_plan', 'ix_delivery_events_order', 'ix_delivery_events_stop',
        'uq_delivery_events_idempotency', 'uq_delivery_events_stop_arrival',
    ] as $expected) {
        assertTrue(in_array($expected, $names, true), "missing index $expected");
    }
});

d6aSeedBase();
$driverUser = d6aSeedDriverUser('u0000000-0000-0000-0000-00000000d001');
$driverId = 'dr000000-0000-0000-0000-000000000001';
d6aSeedDriver($driverId, $driverUser['id']);
$retailer = d6aSeedRetailer('r0000000-0000-0000-0000-000000000001');
$order1 = d6aSeedOrder('a0000000-0000-0000-0000-000000000001', $retailer['id'], null, ['status' => 'PACKED']);
// order2 shares order1's retailer and (null) delivery address, so it lands
// on the SAME physical stop — added to the plan here, while still DRAFT,
// specifically so test 8 (multi-order-stop) has two independently
// event-able orders at one stop without needing to add an order to an
// already-DISPATCHED plan (which assertDraft() correctly forbids).
$order2 = d6aSeedOrder('a0000000-0000-0000-0000-000000000002', $retailer['id'], null, ['status' => 'PACKED']);
// A third order at the same stop, reserved for the latest-event-resolution
// test (14) — added up front for the same assertDraft() reason as order2.
$order3 = d6aSeedOrder('a0000000-0000-0000-0000-000000000101', $retailer['id'], null, ['status' => 'PACKED']);
// A fourth, reserved exclusively for the idempotency-duplicate-key test
// (9) — kept entirely separate from order1/order2/order3 so that test's
// extra event never contaminates order1's "latest event" (needed intact
// by tests 13/18).
$order4 = d6aSeedOrder('a0000000-0000-0000-0000-000000000102', $retailer['id'], null, ['status' => 'PACKED']);
$planId = 'p0000000-0000-0000-0000-000000000001';
d6aBuildAssignedPlan($planId, $driverId, [$order1['id'], $order2['id'], $order3['id'], $order4['id']], 'DISPATCHED');
$stopId = d6aStopIdForOrder($order1['id']);

check('4. CHECK constraint rejects an ARRIVED row with a non-null order_id', function () use ($planId, $stopId, $order1, $driverId, $driverUser): void {
    assertThrows(
        fn () => d6aSeedEvent($planId, $stopId, $order1['id'], 'ARRIVED', $driverId, $driverUser['id']),
        'ARRIVED with order_id should violate chk_delivery_events_type_shape'
    );
});

check('5. CHECK constraint rejects a DELIVERED row with a null order_id', function () use ($planId, $stopId, $driverId, $driverUser): void {
    assertThrows(
        fn () => d6aSeedEvent($planId, $stopId, null, 'DELIVERED', $driverId, $driverUser['id']),
        'DELIVERED without order_id should violate chk_delivery_events_type_shape'
    );
});

check('6. a valid ARRIVED event inserts cleanly', function () use ($planId, $stopId, $driverId, $driverUser): void {
    d6aSeedEvent($planId, $stopId, null, 'ARRIVED', $driverId, $driverUser['id'], ['id' => 'e0000000-0000-0000-0000-000000000001']);
    $row = Database::selectOne('SELECT * FROM delivery_events WHERE id = :id', ['id' => 'e0000000-0000-0000-0000-000000000001']);
    assertTrue($row !== null, 'row was inserted');
});

check('7. once-per-stop: a second ARRIVED at the same stop is rejected even with a different idempotency key', function () use ($planId, $stopId, $driverId, $driverUser): void {
    assertThrows(
        fn () => d6aSeedEvent($planId, $stopId, null, 'ARRIVED', $driverId, $driverUser['id']),
        'a second ARRIVED at the same stop should violate uq_delivery_events_stop_arrival'
    );
});

check('8. two DELIVERED/FAILED events for two DIFFERENT orders at the SAME stop are both allowed (arrival uniqueness does not over-constrain order-level events)', function () use ($planId, $stopId, $order1, $order2, $driverId, $driverUser): void {
    $stop2 = d6aStopIdForOrder($order2['id']);
    assertSame($stopId, $stop2, 'both orders resolved to the same physical stop');

    d6aSeedEvent($planId, $stopId, $order1['id'], 'DELIVERED', $driverId, $driverUser['id'], ['id' => 'e0000000-0000-0000-0000-000000000002']);
    d6aSeedEvent($planId, $stopId, $order2['id'], 'FAILED', $driverId, $driverUser['id'], ['id' => 'e0000000-0000-0000-0000-000000000003']);

    $count = (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE vehicle_plan_stop_id = :s', ['s' => $stopId]);
    assertSame(3, $count, 'ARRIVED + 2 order-level events all coexist for the same stop'); // 1 ARRIVED (test 6) + 2 here
});

check('9. request idempotency: a duplicate idempotency_key for the same tenant is rejected', function () use ($planId, $stopId, $order4, $driverId, $driverUser): void {
    // order4 is reserved exclusively for this test — order1/2/3 are relied
    // on by later tests to have exactly one settled event each.
    $key = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
    d6aSeedEvent($planId, $stopId, $order4['id'], 'FAILED', $driverId, $driverUser['id'], ['id' => 'e0000000-0000-0000-0000-000000000004', 'idempotency_key' => $key]);

    assertThrows(
        fn () => d6aSeedEvent($planId, $stopId, $order4['id'], 'FAILED', $driverId, $driverUser['id'], ['id' => 'e0000000-0000-0000-0000-000000000005', 'idempotency_key' => $key]),
        'a duplicate idempotency_key for the same tenant should violate uq_delivery_events_idempotency'
    );
});

check('10. no historical backfill: building a fresh DISPATCHED plan produces zero delivery_events rows for it', function (): void {
    $order = d6aSeedOrder('a0000000-0000-0000-0000-000000000099', $GLOBALS['retailer']['id'], null, ['status' => 'PACKED']);
    $freshPlanId = 'p0000000-0000-0000-0000-000000000099';
    d6aBuildAssignedPlan($freshPlanId, $GLOBALS['driverId'], [$order['id']], 'DISPATCHED');

    $count = (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE vehicle_plan_id = :p', ['p' => $freshPlanId]);
    assertSame(0, $count, 'dispatching a plan must never itself write a delivery_events row');
});

// ============================================================================
// Read-only Driver Portal DTO — real HTTP through the real router
// ============================================================================

const PORT = 8097;
const BASE = 'http://127.0.0.1:' . PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_delivery6a_router.php')),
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
function d6aHttp(string $method, string $path, ?string $role, ?string $tenant = D6A_TENANT_A, ?string $driverId = null, ?string $user = D6A_ADMIN_ID): array
{
    $headers = [];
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

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

check('11. legacy-shaped plan (zero delivery_events beyond what tests above seeded) reads safely: driver DTO', function () use ($planId, $driverUser, $driverId): void {
    $resp = d6aHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', D6A_TENANT_A, $driverId, $driverUser['id']);
    assertSame(200, $resp['status'], 'driver plan detail -- ' . json_encode($resp['body']));
    $stops = $resp['body']['data']['stops'];
    assertTrue(count($stops) >= 1, 'at least one stop present');
    assertTrue(array_key_exists('arrivedAt', $stops[0]), 'arrivedAt key always present');
    assertTrue($stops[0]['arrivedAt'] !== null, 'this stop DID get an ARRIVED event seeded earlier in this run');
});

check('12. a truly fresh plan with zero events shows arrivedAt=null and needsReconciliation=false throughout', function (): void {
    d6aSetAdmin();
    $order = d6aSeedOrder('a0000000-0000-0000-0000-000000000100', $GLOBALS['retailer']['id'], null, ['status' => 'PACKED']);
    $freshPlanId = 'p0000000-0000-0000-0000-000000000100';
    d6aBuildAssignedPlan($freshPlanId, $GLOBALS['driverId'], [$order['id']], 'DISPATCHED');

    $resp = d6aHttp('GET', "/driver/vehicle-plans/$freshPlanId", 'DRIVER', D6A_TENANT_A, $GLOBALS['driverId'], $GLOBALS['driverUser']['id']);
    assertSame(200, $resp['status'], 'fresh plan detail -- ' . json_encode($resp['body']));
    $stop = $resp['body']['data']['stops'][0];
    assertNull($stop['arrivedAt'], 'no ARRIVED event exists for this plan');
    $orderDto = $stop['orders'][0];
    assertSame('DISPATCHED', $orderDto['status'], 'current order status read live from orders.status');
    assertNull($orderDto['deliveredAt'], 'never delivered');
    assertNull($orderDto['latestEvent'], 'no event at all for this order');
    assertSame(false, $orderDto['needsReconciliation'], 'nothing to reconcile with zero events');
});

check('13. multi-order stop: two orders at one stop can have independent outcomes (one DELIVERED, one FAILED and pending reconciliation)', function () use ($planId, $driverUser, $driverId): void {
    $resp = d6aHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', D6A_TENANT_A, $driverId, $driverUser['id']);
    $stop = $resp['body']['data']['stops'][0];
    $byOrderId = [];
    foreach ($stop['orders'] as $o) {
        $byOrderId[$o['orderId']] = $o;
    }

    $delivered = $byOrderId['a0000000-0000-0000-0000-000000000001'];
    assertSame('DELIVERED', $delivered['latestEvent']['type'], 'order 1 latest event is DELIVERED');
    // Note: orders.status itself is still DISPATCHED in this fixture — no
    // Phase 6B write endpoint exists yet to have actually moved it via
    // OrderService::transition(). needsReconciliation is correctly false
    // here regardless, since the rule only fires for FAILED/SKIPPED latest
    // events, never for DELIVERED.
    assertSame(false, $delivered['needsReconciliation'], 'a DELIVERED-latest order is never a reconciliation exception');

    $failed = $byOrderId['a0000000-0000-0000-0000-000000000002'];
    assertSame('FAILED', $failed['latestEvent']['type'], 'order 2 latest event is FAILED');
    assertSame('DISPATCHED', $failed['status'], 'order 2 status untouched by the mere FAILED event — no auto-cancel');
    assertSame(true, $failed['needsReconciliation'], 'FAILED + still DISPATCHED = needs reconciliation');
});

check('14. latest-event resolution: a later SKIPPED event supersedes an earlier FAILED event for the same order', function () use ($planId, $stopId, $order3, $driverId, $driverUser): void {
    // order1/order2 already carry DELIVERED/FAILED events (test 8) —
    // order3 was seeded independently for this test so it stays
    // self-contained and order-independent.
    d6aSeedEvent($planId, $stopId, $order3['id'], 'FAILED', $driverId, $driverUser['id'], ['id' => 'e0000000-0000-0000-0000-000000000010', 'created_at' => '2026-09-08 10:00:00.000']);
    d6aSeedEvent($planId, $stopId, $order3['id'], 'SKIPPED', $driverId, $driverUser['id'], ['id' => 'e0000000-0000-0000-0000-000000000011', 'created_at' => '2026-09-08 11:00:00.000']);

    $resp = d6aHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', D6A_TENANT_A, $driverId, $driverUser['id']);
    $stop = $resp['body']['data']['stops'][0];
    $target = null;
    foreach ($stop['orders'] as $o) {
        if ($o['orderId'] === $order3['id']) {
            $target = $o;
        }
    }
    assertTrue($target !== null, 'order3 is present on the stop');
    assertSame('SKIPPED', $target['latestEvent']['type'], 'the LATER event (SKIPPED) wins over the earlier FAILED one');
});

check('15. tenant isolation: a REAL, active driver in a different tenant still cannot read this plan', function () use ($planId): void {
    // A genuine Tenant B driver (so assertActiveDriver() itself succeeds)
    // is the meaningful case — it proves the plan lookup's own
    // tenant_id/driver_id WHERE clause is what blocks this, not merely
    // "no driver profile at all" (already covered separately by
    // assertActiveDriver()'s own 403 path, which this deliberately avoids
    // triggering).
    $tenantBDriverUser = d6aSeedDriverUser('u0000000-0000-0000-0000-00000000d003', D6A_TENANT_B);
    $tenantBDriverId = 'dr000000-0000-0000-0000-000000000003';
    d6aSeedDriver($tenantBDriverId, $tenantBDriverUser['id'], ['tenant_id' => D6A_TENANT_B, 'code' => 'DRV-0003', 'phone' => '9123456782']);

    $resp = d6aHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', D6A_TENANT_B, $tenantBDriverId, $tenantBDriverUser['id']);
    assertSame(404, $resp['status'], 'cross-tenant driver read is 404, not a data leak');
});

check('16. driver isolation: a different driver in the SAME tenant cannot read this plan', function () use ($planId): void {
    $otherDriverUser = d6aSeedDriverUser('u0000000-0000-0000-0000-00000000d002');
    $otherDriverId = 'dr000000-0000-0000-0000-000000000002';
    d6aSeedDriver($otherDriverId, $otherDriverUser['id'], ['code' => 'DRV-0002', 'phone' => '9123456781']);

    $resp = d6aHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', D6A_TENANT_A, $otherDriverId, $otherDriverUser['id']);
    assertSame(404, $resp['status'], "another driver's plan is 404");
});

check('17. no financial or unrelated-PII field leaks into the driver DTO', function () use ($planId, $driverUser, $driverId): void {
    $resp = d6aHttp('GET', "/driver/vehicle-plans/$planId", 'DRIVER', D6A_TENANT_A, $driverId, $driverUser['id']);
    $raw = json_encode($resp['body']);
    foreach (['costPrice', 'purchasePrice', 'margin', 'outstandingAmount', 'invoice', 'payment', 'idempotencyKey', 'requestFingerprint'] as $forbidden) {
        assertTrue(stripos($raw, $forbidden) === false, "\"$forbidden\" must never appear in the driver DTO");
    }
});

check('18. admin deliveryProgress block is derived and present on GET /vehicle-plans/{id}', function () use ($planId): void {
    $resp = d6aHttp('GET', "/vehicle-plans/$planId", 'SUPER_ADMIN', D6A_TENANT_A, null, D6A_ADMIN_ID);
    assertSame(200, $resp['status'], 'admin plan detail -- ' . json_encode($resp['body']));
    $progress = $resp['body']['data']['deliveryProgress'];
    // This plan carries order1/order2/order3/order4 (one stop, one ARRIVED
    // event). order1's latest event is DELIVERED but its orders.status is
    // still DISPATCHED (no Phase 6B write endpoint exists yet to have
    // actually moved it) -> counts as pending, not delivered —
    // deliveryProgress reads orders.status, never the event log, for that
    // bucket, exactly as designed. order2 (FAILED), order3 (SKIPPED, from
    // test 14) and order4 (FAILED, from test 9) all count as open
    // exceptions.
    assertSame(1, $progress['totalStops'], 'one physical stop on this plan');
    assertSame(1, $progress['stopsArrived'], 'exactly one stop, and it has an ARRIVED event');
    assertSame(4, $progress['totalOrders'], 'order1 + order2 + order3 + order4');
    assertSame(0, $progress['delivered'], 'orders.status itself was never actually moved to DELIVERED in this foundation-only test');
    assertSame(3, $progress['exceptions'], 'order2 + order3 + order4, all still DISPATCHED');
    assertSame(1, $progress['pending'], 'order1: latest event DELIVERED is not an exception, but status is not DELIVERED either');
    assertSame(0, $progress['cancelled'], 'nothing cancelled');
});

check('19. only the approved Driver Portal routes exist in the real routes.php', function (): void {
    // Updated for Phase 6B: this suite predates the four approved
    // delivery-action routes (test_delivery6b.php's own test 33 is the
    // Phase-6B-scoped version of this same lock). At the time THIS suite
    // was written (Phase 6A foundation, read-only), the correct count was
    // 2 GET-only routes; now that Phase 6B has legitimately added the
    // four POST delivery actions, 6 or fewer, all DRIVER-scoped, is the
    // still-meaningful invariant — this still catches a stray extra route.
    $routes = file_get_contents(__DIR__ . '/src/routes.php');
    // '/driver/ (trailing slash) deliberately excludes '/drivers' (Driver
    // Master — plural, admin CRUD, a completely different namespace) while
    // still matching every real Driver Portal route.
    $driverPortalLines = array_values(array_filter(
        explode("\n", $routes),
        static fn (string $line): bool => str_contains($line, "'/driver/")
    ));
    // Updated again for Phase 6E1: 3 new '/driver/...' routes (evidence
    // stage/finalize, plus the DELIVERED-only recovery resolver) — the
    // Proof-of-Delivery foundation's authenticated view endpoint is
    // deliberately NOT under '/driver/' at all (both SUPER_ADMIN and
    // DRIVER reach it), so it never counts here.
    // Updated for P21 (2026-10-02): +2 approved DRIVER-only routes — POST .../orders/{orderId}/delivery-quote (read-only)
    // and POST .../orders/{orderId}/complete-delivery (the Delivered screen). Still a closed list: any other new route fails.
    assertSame(11, count($driverPortalLines), '2 GET (Phase 5D) + 4 POST delivery actions (Phase 6B) + 3 Proof-of-Delivery routes (Phase 6E1) + 2 P21 routes, nothing more');
    foreach ($driverPortalLines as $line) {
        assertTrue(str_contains($line, "'DRIVER'"), "every Driver Portal route must stay DRIVER-only: $line");
    }
});

check('20. OrderStatus::PERMITTED_BY_ROLE still has no DRIVER key — the generic order-status endpoint remains fully closed to drivers', function (): void {
    assertTrue(
        !array_key_exists('DRIVER', \App\Domain\OrderStatus::PERMITTED_BY_ROLE),
        'DRIVER must never become globally permitted for any order status via this map'
    );
});

// ============================================================================

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
