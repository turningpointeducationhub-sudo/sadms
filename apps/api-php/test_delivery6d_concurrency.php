<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 6D1 — Vehicle Plan Completion concurrency test
 * harness. Genuine concurrent requests only — never simulated
 * sequentially. Every scenario fires real, simultaneous HTTP requests (via
 * curl_multi, against a `php -S` server started with
 * PHP_CLI_SERVER_WORKERS=4 so concurrent connections are actually handled
 * by separate worker processes/DB connections) or a genuinely separate OS
 * process (proc_open) for the Admin-cancel race — mirroring
 * test_delivery6b_safety_concurrency.php's exact, already-proven
 * technique.
 *
 * Also covers the HTTP-level role rejection for the /complete route,
 * since role enforcement lives entirely in the controller
 * (Auth::requireRole()), never inside VehiclePlanService itself, and so is
 * only honestly provable over real HTTP.
 *
 * Run: php test_delivery6d_concurrency.php
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';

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

// ---- fixture ------------------------------------------------------------

const CC_RETAILER = 'd7c00000-0000-0000-0000-000000000001';
const CC_ADDRESS = 'd7c00000-0000-0000-0000-000000000002';
const CC_DRIVER_USER = '98000000-0000-0000-0000-000000000001';
const CC_DRIVER = '98000000-0000-0000-0000-000000000002';

d6aSeedBase();
d6aSeedRetailer(CC_RETAILER);
d6aSeedAddress(CC_ADDRESS, CC_RETAILER);
d6aSeedDriverUser(CC_DRIVER_USER);
d6aSeedDriver(CC_DRIVER, CC_DRIVER_USER);

// ---- server lifecycle -----------------------------------------------------

const PORT = 8993;
const BASE = 'http://127.0.0.1:' . PORT;

$env = array_merge($_ENV, getenv() === false ? [] : getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']);
$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_delivery6d_router.php')),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    __DIR__,
    $env
);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start php -S server\n");
    exit(1);
}
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

$ready = false;
for ($i = 0; $i < 50; $i++) {
    $ch = curl_init(BASE . '/vehicle-plans/x');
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

function adminHandle(string $method, string $path, array $body = []): \CurlHandle
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

function driverHandle(string $method, string $path, array $body = []): \CurlHandle
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json', 'X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A,
            'X-Test-User: ' . CC_DRIVER_USER, 'X-Test-Driver-Id: ' . CC_DRIVER,
        ],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

function httpSync(string $method, string $path, array $headers, array $body = []): array
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

/**
 * @param list<\CurlHandle> $handles
 * @return list<array{status:int,body:array<string,mixed>}>
 */
function runConcurrently(array $handles): array
{
    $mh = curl_multi_init();
    foreach ($handles as $h) {
        curl_multi_add_handle($mh, $h);
    }

    $active = null;
    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) {
            curl_multi_select($mh);
        }
    } while ($active && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $h) {
        $raw = curl_multi_getcontent($h);
        $results[] = [
            'status' => curl_getinfo($h, CURLINFO_HTTP_CODE),
            'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? []),
        ];
        curl_multi_remove_handle($mh, $h);
    }
    curl_multi_close($mh);

    return $results;
}

function buildPlan(string $planId, string $orderId, string $amount = '999.00'): void
{
    d6aSetAdmin();
    d6aSeedOrder($orderId, CC_RETAILER, CC_ADDRESS, ['status' => 'PACKED', 'total_amount' => $amount]);
    d6aBuildAssignedPlan($planId, CC_DRIVER, [$orderId], 'DISPATCHED');
}

function planStatus(string $planId): string
{
    return (string) Database::scalar('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planId]);
}

function orderStatus(string $orderId): string
{
    return (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]);
}

function completedCount(string $planId): int
{
    return (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE entity_type='vehicle_plan' AND entity_id=:id AND action='completed'",
        ['id' => $planId]
    );
}

// =========================================================================
// Role/tenant HTTP-level checks (only honestly provable over real HTTP —
// role enforcement lives in the controller, not VehiclePlanService itself)
// =========================================================================

check('R1. SALES_EXECUTIVE is denied the complete endpoint (403)', function (): void {
    $planId = 'd7c10000-0000-0000-0000-0000000000r1';
    $orderId = 'e7c10000-0000-0000-0000-0000000000r1';
    buildPlan($planId, $orderId);

    $result = httpSync('POST', "/vehicle-plans/$planId/complete",
        ['X-Test-Role: SALES_EXECUTIVE', 'X-Test-Tenant: ' . D6A_TENANT_A], ['acknowledged' => true, 'completionNotes' => 'x']);
    assertSame(403, $result['status'], 'SALES_EXECUTIVE denied');
});

check('R2. DRIVER is denied the complete endpoint (403)', function (): void {
    $planId = 'd7c10000-0000-0000-0000-0000000000r2';
    $orderId = 'e7c10000-0000-0000-0000-0000000000r2';
    buildPlan($planId, $orderId);

    $result = driverHandle('POST', "/vehicle-plans/$planId/complete", ['acknowledged' => true, 'completionNotes' => 'x']);
    $sent = runConcurrently([$result])[0];
    assertSame(403, $sent['status'], 'DRIVER denied');
});

check('R3. unauthenticated is 401', function (): void {
    $planId = 'd7c10000-0000-0000-0000-0000000000r3';
    $orderId = 'e7c10000-0000-0000-0000-0000000000r3';
    buildPlan($planId, $orderId);

    $ch = curl_init(BASE . "/vehicle-plans/$planId/complete");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_POSTFIELDS => '{}', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    curl_exec($ch);
    assertSame(401, curl_getinfo($ch, CURLINFO_HTTP_CODE), 'unauthenticated denied');
});

// =========================================================================
// A. Genuine concurrent Driver Delivered vs Complete
// =========================================================================

check('A. real concurrent Driver-Delivered vs Admin-Complete: exactly one authoritative outcome, no torn snapshot, no double financial effect', function (): void {
    $planId = 'd7c20000-0000-0000-0000-00000000000a';
    $orderId = 'e7c20000-0000-0000-0000-00000000000a';
    buildPlan($planId, $orderId, '500.00');
    $stopId = d6aStopIdForOrder($orderId);

    $before = Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => CC_RETAILER]);

    $results = runConcurrently([
        driverHandle('POST', "/driver/vehicle-plans/$planId/orders/$orderId/delivered", ['idempotencyKey' => Uuid::v4(), 'recipientName' => 'Race A']),
        adminHandle('POST', "/vehicle-plans/$planId/complete", ['acknowledged' => true, 'completionNotes' => 'Racing Delivered']),
    ]);
    [$driverResult, $completeResult] = $results;

    assertSame('COMPLETED', planStatus($planId), 'plan always ends COMPLETED regardless of ordering');
    $finalOrderStatus = orderStatus($orderId);
    assertTrue(in_array($finalOrderStatus, ['DISPATCHED', 'DELIVERED'], true), 'order ends in exactly one legitimate state');

    $deliveredEvents = (int) Database::scalar("SELECT COUNT(*) FROM delivery_events WHERE order_id=:o AND event_type='DELIVERED'", ['o' => $orderId]);
    $after = Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => CC_RETAILER]);

    if ($finalOrderStatus === 'DELIVERED') {
        assertSame(200, $driverResult['status'], 'Driver won: its own request succeeded');
        assertSame(1, $deliveredEvents, 'exactly one DELIVERED event');
        assertSame(bcadd((string) $before, '500.00', 2), (string) $after, 'outstanding rose by exactly the order total, once');
        assertSame([], $completeResult['body']['data']['completionSnapshot'] ?? [], 'Complete (having lost the race, or completing after) sees this order already resolved — clean, no unresolved entry for it');
    } else {
        assertSame(409, $driverResult['status'], 'Driver lost: cleanly rejected once the plan was already COMPLETED, not a partial Delivered');
        assertSame(0, $deliveredEvents, 'zero DELIVERED events — the loser left no trace');
        assertSame((string) $before, (string) $after, 'outstanding untouched — no financial effect from the losing Delivered attempt');
        $snapshot = $completeResult['body']['data']['completionSnapshot'] ?? null;
        assertTrue(is_array($snapshot) && count($snapshot) === 1 && $snapshot[0]['orderId'] === $orderId, 'the order is correctly captured as unresolved in the completion snapshot');
    }
});

// =========================================================================
// B. Genuine concurrent Admin Cancel vs Complete
// =========================================================================

check('B. real concurrent Admin-Cancel (separate OS process) vs Admin-Complete: Cancel always eventually succeeds, snapshot internally consistent either way', function (): void {
    $planId = 'd7c20000-0000-0000-0000-00000000000b';
    $orderId = 'e7c20000-0000-0000-0000-00000000000b';
    buildPlan($planId, $orderId);

    $cancelScript = __DIR__ . '/test_delivery6d_admin_cancel_worker.php';
    $cancelProcess = proc_open(
        sprintf('exec php %s %s', escapeshellarg($cancelScript), escapeshellarg($orderId)),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $cancelPipes
    );
    assertTrue(is_resource($cancelProcess), 'cancel worker process must start');

    $completeResult = runConcurrently([
        adminHandle('POST', "/vehicle-plans/$planId/complete", ['acknowledged' => true, 'completionNotes' => 'Racing Admin cancel']),
    ])[0];

    $cancelStdout = stream_get_contents($cancelPipes[1]);
    fclose($cancelPipes[1]);
    fclose($cancelPipes[2]);
    proc_close($cancelProcess);

    assertTrue(str_contains($cancelStdout, 'ADMIN_CANCEL_WON'), "the cancel must eventually succeed regardless of ordering (order-status CAN still change after completion): $cancelStdout");
    assertSame('CANCELLED', orderStatus($orderId), 'order ends CANCELLED');
    assertSame('COMPLETED', planStatus($planId), 'plan ends COMPLETED');
    assertSame(200, $completeResult['status'], 'the completion call itself always succeeds (cancelled is a resolved bucket either way)');

    $snapshot = $completeResult['body']['data']['completionSnapshot'] ?? null;
    // Whichever committed first, the result is internally consistent: EITHER
    // completion saw the order already cancelled (clean, null snapshot) OR
    // completion saw it still dispatched (one unresolved entry) and the
    // cancel merely happened afterward — never a torn/partial snapshot.
    $consistent = $snapshot === null || (is_array($snapshot) && count($snapshot) === 1 && $snapshot[0]['orderId'] === $orderId);
    assertTrue($consistent, 'snapshot reflects exactly one coherent ordering, never a corrupted partial state: ' . json_encode($snapshot));
});

// =========================================================================
// C. Genuine simultaneous Complete requests
// =========================================================================

check('C. two genuinely simultaneous Complete requests: exactly one write, one audit row, identical completedAt in both responses', function (): void {
    $planId = 'd7c20000-0000-0000-0000-00000000000c';
    $orderId = 'e7c20000-0000-0000-0000-00000000000c';
    buildPlan($planId, $orderId);

    d6aSetDriver(CC_DRIVER_USER, CC_DRIVER);
    \App\Domain\DriverPortalService::deliverOrder($planId, $orderId, Uuid::v4(), []);
    d6aSetAdmin();

    $results = runConcurrently([
        adminHandle('POST', "/vehicle-plans/$planId/complete", []),
        adminHandle('POST', "/vehicle-plans/$planId/complete", []),
    ]);

    foreach ($results as $i => $r) {
        assertSame(200, $r['status'], "request $i must succeed");
        assertSame('COMPLETED', $r['body']['data']['status'] ?? null, "request $i status");
    }
    assertSame(
        $results[0]['body']['data']['completedAt'],
        $results[1]['body']['data']['completedAt'],
        'both concurrent requests observe the exact same completedAt — one of them performed the write, the other saw the already-COMPLETED result'
    );
    assertSame(1, completedCount($planId), 'exactly one completion audit row despite two simultaneous requests');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
