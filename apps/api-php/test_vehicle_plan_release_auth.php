<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3B — route/role wiring for
 * POST /vehicle-plans/{id}/orders/{orderId}/release-for-replan, over a
 * REAL HTTP request against test_vehicle_plan_router.php (started here via
 * `php -S`) — same reasoning as test_vehicle_plan_controller.php: every
 * VehiclePlanController method ends in Response::json()/noContent(), which
 * exit()s, so only a real HTTP response can observe it safely.
 *
 * Deep business-logic/precondition/idempotency coverage lives in
 * test_vehicle_plan_release.php (calls VehiclePlanService::releaseForReplan()
 * directly, far cheaper than HTTP) — this file exists ONLY to prove the
 * route is registered with the right method/path and the right role gate.
 * A SUPER_ADMIN request against a deliberately nonexistent plan id is
 * sufficient to prove the request reached the service layer at all (a 404
 * from VehiclePlanService, not a 403 from the router) — full precondition
 * coverage does not need to be repeated here.
 *
 * Run: php test_vehicle_plan_release_auth.php
 */

require __DIR__ . '/test_vehicle_plan_bootstrap.php';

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

const RFRA_PORT = 8101;
const RFRA_BASE = 'http://127.0.0.1:' . RFRA_PORT;

$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', RFRA_PORT, escapeshellarg(__DIR__ . '/test_vehicle_plan_router.php')),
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
    $ch = curl_init(RFRA_BASE . '/vehicle-plans');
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

/** @return array{status:int,body:array} */
function rfraHttp(?string $role, string $planId = 'e0000000-0000-0000-0000-00000000e999', string $orderId = 'e0000000-0000-0000-0000-00000000e998'): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
        $headers[] = 'X-Test-Tenant: ' . VP_TENANT_A;
        $headers[] = 'X-Test-User: ' . VP_ADMIN_ID;
    }

    $ch = curl_init(RFRA_BASE . "/vehicle-plans/$planId/orders/$orderId/release-for-replan");
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_POSTFIELDS => json_encode(['reason' => 'Auth wiring check', 'idempotencyKey' => bin2hex(random_bytes(16))]),
    ]);

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['status' => $status, 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
}

check('unauthenticated is rejected, never reaches the service', function () {
    $res = rfraHttp(null);
    assertSame(403, $res['status'], 'unauthenticated status (this test router does not distinguish 401 from a role mismatch — see file docblock)');
});

check('DRIVER is rejected', function () {
    $res = rfraHttp('DRIVER');
    assertSame(403, $res['status'], 'DRIVER status');
});

check('SALES_EXECUTIVE is rejected', function () {
    $res = rfraHttp('SALES_EXECUTIVE');
    assertSame(403, $res['status'], 'SALES_EXECUTIVE status');
});

check('RETAILER is rejected', function () {
    $res = rfraHttp('RETAILER');
    assertSame(403, $res['status'], 'RETAILER status');
});

check('SUPER_ADMIN passes the role gate and reaches the service (404 on a nonexistent plan, never 403)', function () {
    $res = rfraHttp('SUPER_ADMIN');
    assertSame(404, $res['status'], 'SUPER_ADMIN reaches VehiclePlanService::releaseForReplan(), which 404s a nonexistent plan');
    assertSame('NOT_FOUND', $res['body']['error']['code'] ?? null, 'error code confirms this came from the service, not the router\'s role gate');
});

check('route requires POST -- GET is not registered', function () {
    $ch = curl_init(RFRA_BASE . '/vehicle-plans/e0000000-0000-0000-0000-00000000e999/orders/e0000000-0000-0000-0000-00000000e998/release-for-replan');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'GET', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . VP_TENANT_A, 'X-Test-User: ' . VP_ADMIN_ID],
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // The path matches (POST is registered for it) but the method doesn't
    // -- Router.php's own METHOD_NOT_ALLOWED path (405), distinct from a
    // path that matches nothing at all (404).
    assertSame(405, $status, 'GET on this POST-only path is method-not-allowed, not not-found');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
