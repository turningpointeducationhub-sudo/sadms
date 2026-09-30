<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 6E3B — POD Discoverability in Orders test harness.
 * Same real-DB, real-code, real-HTTP-router approach as test_delivery6c.php.
 *
 * Run: php test_delivery6e3b.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\DriverPortalService;
use App\Domain\PodEvidenceService;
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

function assertThrows(string $expectedClass, callable $fn, string $context): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if (!($e instanceof $expectedClass)) {
            throw new \RuntimeException("$context: expected $expectedClass, got " . get_class($e) . ' (' . $e->getMessage() . ')');
        }

        return;
    }

    throw new \RuntimeException("$context: expected $expectedClass, nothing was thrown");
}

// ---- server lifecycle ------------------------------------------------

const PORT_6E3B = 8996;
const BASE_6E3B = 'http://127.0.0.1:' . PORT_6E3B;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT_6E3B, escapeshellarg(__DIR__ . '/test_delivery6e3b_router.php')),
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
    $ch = curl_init(BASE_6E3B . '/orders');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: a0000000-0000-0000-0000-000000000001']]);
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

function e3bHttp(string $method, string $path, string $role, string $tenant = D6A_TENANT_A, array $extraHeaders = []): array
{
    $ch = curl_init(BASE_6E3B . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['X-Test-Role: ' . $role, 'X-Test-Tenant: ' . $tenant, 'X-Test-User: a0000000-0000-0000-0000-000000000001'], $extraHeaders),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

// =========================================================================
// PodEvidenceService::adminEvidenceForOrderOnly() — direct service tests
// =========================================================================

check('1. an order with active plan membership resolves the same podStatus/evidence as the plan-scoped endpoint', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a1');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);
    PodEvidenceService::finalize(PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg())['evidenceId']);
    PodEvidenceService::finalize(PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'SIGNATURE', Uuid::v4(), d6e1SignaturePng())['evidenceId']);

    Auth::set(['id' => 'a0000000-0000-0000-0000-000000000001', 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'SUPER_ADMIN']);
    $viaPlan = PodEvidenceService::adminEvidenceForOrder($f['planId'], $f['orderId']);
    $viaOrder = PodEvidenceService::adminEvidenceForOrderOnly($f['orderId']);

    assertSame($viaPlan['podStatus'], $viaOrder['podStatus'], 'podStatus agrees');
    assertSame(count($viaPlan['evidence']), count($viaOrder['evidence']), 'evidence count agrees');
    assertSame('COMPLETE', $viaOrder['podStatus'], 'sanity: genuinely COMPLETE');
});

check('2. an order REMOVED from its plan after delivery still resolves via delivery_events.vehicle_plan_id, not active membership', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a2');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);
    PodEvidenceService::finalize(PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg())['evidenceId']);

    // Simulate the order having since lost its active plan membership —
    // direct DB manipulation, not a real app action (no legitimate flow
    // removes an order from a DISPATCHED plan), matching real production
    // data where such orders genuinely exist regardless of how they got
    // that way.
    Database::run('UPDATE vehicle_plan_orders SET removed_at = NOW(), active_order_id = NULL WHERE order_id = ?', [$f['orderId']]);

    Auth::set(['id' => 'a0000000-0000-0000-0000-000000000001', 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'SUPER_ADMIN']);
    $result = PodEvidenceService::adminEvidenceForOrderOnly($f['orderId']);

    assertSame('PARTIAL', $result['podStatus'], 'podStatus still resolves correctly with no active membership');
    assertSame(1, count($result['evidence']), 'evidence still readable');
    assertTrue(($result['events'][0]['planNumber'] ?? null) !== null, 'historical plan number still resolved from delivery_events.vehicle_plan_id');
});

check('3. a DELIVERED order with ZERO delivery_events rows (never went through Vehicle Planning) reports MISSING, not an error', function (): void {
    d6e1SeedBase();
    $ret = d6aSeedRetailer('e3b00000-0000-0000-0000-000000000031');
    $addr = d6aSeedAddress('e3b00000-0000-0000-0000-000000000032', $ret['id']);
    $order = d6aSeedOrder('e3b00000-0000-0000-0000-000000000033', $ret['id'], $addr['id'], ['status' => 'DELIVERED']);

    Auth::set(['id' => 'a0000000-0000-0000-0000-000000000001', 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'SUPER_ADMIN']);
    $result = PodEvidenceService::adminEvidenceForOrderOnly($order['id']);

    assertSame('MISSING', $result['podStatus'], 'no history at all -> MISSING, never an error');
    assertSame(0, count($result['events']), 'no events');
    assertSame(0, count($result['evidence']), 'no evidence');
});

check('4. a Driver cannot use the order-level admin endpoint', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a4');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);

    assertThrows(HttpException::class, function () use ($f): void {
        PodEvidenceService::adminEvidenceForOrderOnly($f['orderId']);
    }, 'driver rejected from order-level admin endpoint');
});

check('5. cross-tenant denial for the order-level admin endpoint', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a5');

    $tenantBAdmin = 'b0000000-0000-0000-0000-00000000e35';
    Database::insert('users', ['id' => $tenantBAdmin, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'name' => 'Tenant B Admin', 'role' => 'SUPER_ADMIN', 'password_hash' => password_hash('x', PASSWORD_BCRYPT)]);
    Auth::set(['id' => $tenantBAdmin, 'tenant_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb', 'role' => 'SUPER_ADMIN']);

    assertThrows(HttpException::class, function () use ($f): void {
        PodEvidenceService::adminEvidenceForOrderOnly($f['orderId']);
    }, 'cross-tenant order-level read rejected');
});

check('6. private fields never present in the order-level admin response', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('a6');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);
    PodEvidenceService::finalize(PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg())['evidenceId']);

    Auth::set(['id' => 'a0000000-0000-0000-0000-000000000001', 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'SUPER_ADMIN']);
    $result = PodEvidenceService::adminEvidenceForOrderOnly($f['orderId']);

    $forbidden = ['storageKey', 'storage_key', 'sha256', 'uploadToken', 'upload_token', 'requestFingerprint', 'request_fingerprint', 'uploadedByUserId', 'uploaded_by_user_id'];
    foreach ($result['evidence'] as $item) {
        foreach ($forbidden as $key) {
            assertTrue(!array_key_exists($key, $item), "evidence item must not contain $key");
        }
    }
});

// =========================================================================
// OrderController — batched podStatus in list/detail, over real HTTP
// =========================================================================

function e3bSeedDeliveredOrderWithEvidence(string $suffix, bool $withSignatureToo = true): array
{
    $f = d6e1BuildDispatchedPlanWithOrder($suffix);
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $eventId = d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);
    PodEvidenceService::finalize(PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg())['evidenceId']);
    if ($withSignatureToo) {
        PodEvidenceService::finalize(PodEvidenceService::stage($f['planId'], $f['orderId'], $eventId, 'SIGNATURE', Uuid::v4(), d6e1SignaturePng())['evidenceId']);
    }

    return $f;
}

check('7. Orders list — a Delivered order with full evidence shows podStatus COMPLETE for an Admin caller', function (): void {
    d6e1SeedBase();
    $f = e3bSeedDeliveredOrderWithEvidence('b1');

    $resp = e3bHttp('GET', '/orders', 'SUPER_ADMIN');
    assertSame(200, $resp['status'], 'list request succeeds');
    $row = null;
    foreach ($resp['body']['data'] as $r) {
        if ($r['id'] === $f['orderId']) $row = $r;
    }
    assertTrue($row !== null, 'order present in list');
    assertSame('COMPLETE', $row['podStatus'], 'podStatus COMPLETE');
});

check('8. Orders list — a Delivered order with only a photo shows podStatus PARTIAL', function (): void {
    d6e1SeedBase();
    $f = e3bSeedDeliveredOrderWithEvidence('b2', withSignatureToo: false);

    $resp = e3bHttp('GET', '/orders', 'SUPER_ADMIN');
    $row = null;
    foreach ($resp['body']['data'] as $r) { if ($r['id'] === $f['orderId']) $row = $r; }
    assertSame('PARTIAL', $row['podStatus'], 'podStatus PARTIAL');
});

check('9. Orders list — a Delivered order with zero evidence shows podStatus MISSING', function (): void {
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder('b3');
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);

    $resp = e3bHttp('GET', '/orders', 'SUPER_ADMIN');
    $row = null;
    foreach ($resp['body']['data'] as $r) { if ($r['id'] === $f['orderId']) $row = $r; }
    assertSame('MISSING', $row['podStatus'], 'podStatus MISSING');
});

check('10. Orders list — a non-Delivered order shows podStatus NOT_APPLICABLE', function (): void {
    d6e1SeedBase();
    $ret = d6aSeedRetailer('e3b00000-0000-0000-0000-000000000101');
    $addr = d6aSeedAddress('e3b00000-0000-0000-0000-000000000102', $ret['id']);
    $order = d6aSeedOrder('e3b00000-0000-0000-0000-000000000103', $ret['id'], $addr['id'], ['status' => 'APPROVED']);

    $resp = e3bHttp('GET', '/orders', 'SUPER_ADMIN');
    $row = null;
    foreach ($resp['body']['data'] as $r) { if ($r['id'] === $order['id']) $row = $r; }
    assertSame('NOT_APPLICABLE', $row['podStatus'], 'podStatus NOT_APPLICABLE');
});

check('11. Orders list — a non-Admin caller never receives a podStatus key at all', function (): void {
    d6e1SeedBase();
    $f = e3bSeedDeliveredOrderWithEvidence('b4');

    // P18 (2026-09-29): the non-Admin reader is the order's own RETAILER. A DRIVER previously served here now sees
    // no orders at all through this list (handover finding OBS-1, default-deny row scope).
    $retailerId = (string) Database::scalar('SELECT retailer_id FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    $resp = e3bHttp('GET', '/orders', 'RETAILER', D6A_TENANT_A, ['X-Test-Retailer-Id: ' . $retailerId]);
    $row = null;
    foreach ($resp['body']['data'] as $r) { if ($r['id'] === $f['orderId']) $row = $r; }
    assertTrue($row !== null, 'order present in list for the non-Admin caller too');
    assertTrue(!array_key_exists('podStatus', $row), 'podStatus key absent entirely for a non-Admin caller');
    $drv = e3bHttp('GET', '/orders', 'DRIVER');
    assertTrue(array_filter($drv['body']['data'] ?? [], fn ($r) => $r['id'] === $f['orderId']) === [], 'a DRIVER receives no orders from the list (P18)');
});

check('12. Order Detail — a Delivered order returns podStatus for an Admin caller', function (): void {
    d6e1SeedBase();
    $f = e3bSeedDeliveredOrderWithEvidence('b5');

    $resp = e3bHttp('GET', '/orders/' . $f['orderId'], 'SUPER_ADMIN');
    assertSame(200, $resp['status'], 'detail request succeeds');
    assertSame('COMPLETE', $resp['body']['data']['podStatus'], 'podStatus present and correct');
});

check('13. Order Detail — podStatus absent for a non-Admin caller', function (): void {
    d6e1SeedBase();
    $f = e3bSeedDeliveredOrderWithEvidence('b6');

    $retailerId = (string) Database::scalar('SELECT retailer_id FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    $resp = e3bHttp('GET', '/orders/' . $f['orderId'], 'RETAILER', D6A_TENANT_A, ['X-Test-Retailer-Id: ' . $retailerId]);
    assertSame(200, $resp['status'], 'the order\'s own retailer can open it');
    assertTrue(!array_key_exists('podStatus', $resp['body']['data']), 'podStatus absent for non-Admin');
    assertSame(404, e3bHttp('GET', '/orders/' . $f['orderId'], 'DRIVER')['status'], 'a DRIVER cannot open it (P18)');
});

check('14. Orders list batching is a fixed query count, independent of page size (no N+1)', function (): void {
    d6e1SeedBase();

    $questions = fn (): int => (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);

    e3bSeedDeliveredOrderWithEvidence('c1');
    e3bSeedDeliveredOrderWithEvidence('c2');
    $before2 = $questions();
    e3bHttp('GET', '/orders', 'SUPER_ADMIN');
    $delta2 = $questions() - $before2;

    e3bSeedDeliveredOrderWithEvidence('c3');
    e3bSeedDeliveredOrderWithEvidence('c4');
    e3bSeedDeliveredOrderWithEvidence('c5');
    e3bSeedDeliveredOrderWithEvidence('c6');
    $before6 = $questions();
    e3bHttp('GET', '/orders', 'SUPER_ADMIN');
    $delta6 = $questions() - $before6;

    assertTrue(
        abs($delta6 - $delta2) <= 3,
        "query count must not scale with order count: 2-order-delta page used $delta2 queries, 6-order-delta page used $delta6"
    );
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
