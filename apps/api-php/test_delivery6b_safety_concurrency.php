<?php declare(strict_types=1);

/**
 * Phase 6B Final Financial and Concurrency Safety Gate — Section 4.
 *
 * Genuine concurrent requests only — never simulated sequentially. Every
 * scenario below fires real, simultaneous HTTP requests (via curl_multi,
 * against a `php -S` test server started with PHP_CLI_SERVER_WORKERS=4 so
 * concurrent connections are actually handled by separate worker
 * processes/DB connections, not queued behind one single-threaded
 * listener) or a genuinely separate OS process (proc_open) for the
 * Admin-cancel-vs-Driver-deliver race. Correctness is verified afterward
 * by reading the real, isolated scratch database directly — never by
 * trusting the HTTP responses alone.
 *
 * Run: php test_delivery6b_safety_concurrency.php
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

// ---- fixture ----------------------------------------------------------

const CC_RETAILER = 'c0000000-0000-0000-0000-00000000cc01';
const CC_ADDRESS = 'c0000000-0000-0000-0000-00000000cc02';
const CC_DRIVER_USER = '90000000-0000-0000-0000-0000000000c1';
const CC_DRIVER = '90000000-0000-0000-0000-0000000000c2';
const CC_PLAN = '80000000-0000-0000-0000-0000000000c1';

d6aSeedBase();
d6aSeedRetailer(CC_RETAILER, ['outstanding_amount' => '0.00']);
d6aSeedAddress(CC_ADDRESS, CC_RETAILER);
d6aSeedDriverUser(CC_DRIVER_USER);
d6aSeedDriver(CC_DRIVER, CC_DRIVER_USER);

const ORDER_A = 'e2000000-0000-0000-0000-00000000000a'; // same key + same payload
const ORDER_B = 'e2000000-0000-0000-0000-00000000000b'; // same key + different payload
const ORDER_C = 'e2000000-0000-0000-0000-00000000000c'; // different keys, same order
const ORDER_D = 'e2000000-0000-0000-0000-00000000000d'; // Admin cancel vs Driver deliver

d6aSetAdmin();
d6aBuildAssignedPlan(CC_PLAN, CC_DRIVER, [], 'DRAFT'); // plan row first — addOrder() below needs it to already exist
foreach ([ORDER_A, ORDER_B, ORDER_C, ORDER_D] as $orderId) {
    d6aSeedOrder($orderId, CC_RETAILER, CC_ADDRESS, ['status' => 'PACKED', 'total_amount' => '999.00']);
    \App\Domain\VehiclePlanService::addOrder(CC_PLAN, $orderId);
}
\App\Domain\VehiclePlanService::transitionToPlanned(CC_PLAN);
\App\Domain\VehiclePlanService::dispatchPlan(CC_PLAN);

// ---- server lifecycle ----------------------------------------------------

const PORT = 8991;
const BASE = 'http://127.0.0.1:' . PORT;

$env = array_merge($_ENV, getenv() === false ? [] : getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']);
$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_delivery6b_router.php')),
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
    $ch = curl_init(BASE . '/driver/vehicle-plans');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300]);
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

/** One driver-authenticated cURL handle, not yet executed. */
function driverHandle(string $path, array $body): \CurlHandle
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-Test-Role: DRIVER',
            'X-Test-Tenant: ' . D6A_TENANT_A,
            'X-Test-User: ' . CC_DRIVER_USER,
            'X-Test-Driver-Id: ' . CC_DRIVER,
        ],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

/**
 * Fires $handles truly concurrently via curl_multi (all added before the
 * first curl_multi_exec() call), returns [http_status, decoded_body] per
 * handle in the same order.
 *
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

function orderSnapshot(string $orderId): array
{
    $order = Database::selectOne('SELECT status, delivered_at, retailer_id FROM orders WHERE id = :id', ['id' => $orderId]);

    return [
        'status' => $order['status'],
        'deliveredAt' => $order['delivered_at'],
        'outstanding' => Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $order['retailer_id']]),
        'deliveredEvents' => (int) Database::scalar("SELECT COUNT(*) FROM delivery_events WHERE order_id = :id AND event_type = 'DELIVERED'", ['id' => $orderId]),
        'totalEvents' => (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :id', ['id' => $orderId]),
        'historyCount' => (int) Database::scalar('SELECT COUNT(*) FROM order_status_history WHERE order_id = :id', ['id' => $orderId]),
    ];
}

// =============================================================================
// Scenario A — same idempotency key + same payload, fired concurrently
// =============================================================================

check('4A. same key + same payload, N=5 genuinely concurrent requests: exactly one financial effect, one DELIVERED event', function (): void {
    $before = orderSnapshot(ORDER_A);
    $key = Uuid::v4();
    $body = ['recipientName' => 'Concurrent Tester', 'notes' => 'race A'];

    $handles = [];
    for ($i = 0; $i < 5; $i++) {
        $handles[] = driverHandle("/driver/vehicle-plans/" . CC_PLAN . "/orders/" . ORDER_A . "/delivered", array_merge($body, ['idempotencyKey' => $key]));
    }
    $results = runConcurrently($handles);

    foreach ($results as $i => $r) {
        assertTrue(in_array($r['status'], [200, 201], true), "request $i must succeed (same key/same payload is always a safe replay), got {$r['status']}: " . json_encode($r['body']));
        assertSame('DELIVERED', $r['body']['data']['status'] ?? null, "request $i final status in response");
    }

    $after = orderSnapshot(ORDER_A);
    assertSame('DELIVERED', $after['status'], 'order ended DELIVERED');
    assertSame(1, $after['deliveredEvents'], 'exactly one DELIVERED event despite 5 concurrent identical requests');
    assertSame(1, $after['totalEvents'], 'exactly one delivery_events row total');
    assertSame($before['historyCount'] + 2, $after['historyCount'], 'exactly 2 new history rows, not 10');
    $expectedOutstanding = bcadd((string) $before['outstanding'], '999.00', 2);
    assertSame($expectedOutstanding, (string) $after['outstanding'], 'outstanding rose by exactly one order total, not five');
});

// =============================================================================
// Scenario B — same key + DIFFERENT payload, fired concurrently
// =============================================================================

check('4B. same key + different payload, concurrent: exactly one wins, the other gets a clean conflict, one financial effect', function (): void {
    $before = orderSnapshot(ORDER_B);
    $key = Uuid::v4();

    $handles = [
        driverHandle("/driver/vehicle-plans/" . CC_PLAN . "/orders/" . ORDER_B . "/delivered", ['idempotencyKey' => $key, 'recipientName' => 'Name One', 'notes' => 'payload one']),
        driverHandle("/driver/vehicle-plans/" . CC_PLAN . "/orders/" . ORDER_B . "/delivered", ['idempotencyKey' => $key, 'recipientName' => 'Name Two', 'notes' => 'payload two — deliberately different']),
    ];
    $results = runConcurrently($handles);

    $statuses = array_column($results, 'status');
    sort($statuses);
    assertSame([200, 409], $statuses, 'exactly one 200 (or 201) and one 409 — never two successes, never two failures. Got: ' . json_encode($statuses));

    $after = orderSnapshot(ORDER_B);
    assertSame('DELIVERED', $after['status'], 'order ended DELIVERED exactly once');
    assertSame(1, $after['deliveredEvents'], 'exactly one DELIVERED event — the conflicting payload never got its own row');
    assertSame($before['historyCount'] + 2, $after['historyCount'], 'exactly 2 new history rows — the loser never reached OrderService::transition() a second time');
    $expectedOutstanding = bcadd((string) $before['outstanding'], '999.00', 2);
    assertSame($expectedOutstanding, (string) $after['outstanding'], 'outstanding rose by exactly one order total, not two — no duplicate financial effect from the conflicting request');
});

// =============================================================================
// Scenario C — different keys, same order, fired concurrently
// =============================================================================

check('4C. two genuinely DIFFERENT idempotency keys delivering the SAME order concurrently: one financial effect, one event, both requests succeed', function (): void {
    $before = orderSnapshot(ORDER_C);

    $handles = [
        driverHandle("/driver/vehicle-plans/" . CC_PLAN . "/orders/" . ORDER_C . "/delivered", ['idempotencyKey' => Uuid::v4(), 'recipientName' => 'Driver Attempt 1', 'notes' => null]),
        driverHandle("/driver/vehicle-plans/" . CC_PLAN . "/orders/" . ORDER_C . "/delivered", ['idempotencyKey' => Uuid::v4(), 'recipientName' => 'Driver Attempt 2', 'notes' => null]),
    ];
    $results = runConcurrently($handles);

    foreach ($results as $i => $r) {
        assertTrue(in_array($r['status'], [200, 201], true), "request $i: different keys on the same order must both resolve successfully (the second is a safe already-delivered no-op), got {$r['status']}: " . json_encode($r['body']));
        assertSame('DELIVERED', $r['body']['data']['status'] ?? null, "request $i final status");
    }

    $after = orderSnapshot(ORDER_C);
    assertSame('DELIVERED', $after['status'], 'order ended DELIVERED exactly once');
    assertSame(1, $after['deliveredEvents'], 'exactly one DELIVERED event — the second key never inserted a duplicate (it observed the order already DELIVERED under its own lock and short-circuited)');
    assertSame($before['historyCount'] + 2, $after['historyCount'], 'exactly 2 new history rows, not 4');
    $expectedOutstanding = bcadd((string) $before['outstanding'], '999.00', 2);
    assertSame($expectedOutstanding, (string) $after['outstanding'], 'outstanding rose by exactly one order total — the second distinct key never duplicated the financial effect');
});

// =============================================================================
// Scenario D — Admin order-level CANCELLED racing a Driver DELIVERED, real separate OS process
// =============================================================================

check('4D. Admin cancellation (via the existing, unmodified OrderService::transition) racing a Driver Delivered on the same order: exactly one authoritative final status, never both effects', function (): void {
    $before = orderSnapshot(ORDER_D);

    // The Admin side runs as a genuinely separate PHP CLI process (its own
    // PDO connection), calling the SAME unmodified OrderService::transition()
    // any Admin-facing controller would — not a synthetic status write, not
    // a modified file, just launched from the command line instead of HTTP
    // so it can be started asynchronously alongside the Driver's real HTTP
    // request below.
    $adminScript = __DIR__ . '/test_delivery6b_safety_admin_cancel_worker.php';
    $adminProcess = proc_open(
        sprintf('exec php %s %s', escapeshellarg($adminScript), escapeshellarg(ORDER_D)),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $adminPipes
    );
    assertTrue(is_resource($adminProcess), 'admin-cancel worker process must start');

    // Fired immediately after — both sides now race for the SAME orders-row
    // FOR UPDATE lock from two independent OS processes/connections.
    $driverResult = runConcurrently([
        driverHandle("/driver/vehicle-plans/" . CC_PLAN . "/orders/" . ORDER_D . "/delivered", ['idempotencyKey' => Uuid::v4(), 'recipientName' => 'Race D', 'notes' => null]),
    ])[0];

    $adminStdout = stream_get_contents($adminPipes[1]);
    $adminStderr = stream_get_contents($adminPipes[2]);
    fclose($adminPipes[1]);
    fclose($adminPipes[2]);
    proc_close($adminProcess);

    $after = orderSnapshot(ORDER_D);

    $driverWon = $after['status'] === 'DELIVERED';
    $adminWon = $after['status'] === 'CANCELLED';
    assertTrue($driverWon || $adminWon, 'final status must be a real, expected outcome of one side winning cleanly — got ' . $after['status'] . " (admin stdout: $adminStdout / stderr: $adminStderr)");

    if ($driverWon) {
        assertSame(200, $driverResult['status'], 'if Delivered won, the HTTP call must have reported success');
        assertSame(1, $after['deliveredEvents'], 'exactly one DELIVERED event');
        $expectedOutstanding = bcadd((string) $before['outstanding'], '999.00', 2);
        assertSame($expectedOutstanding, (string) $after['outstanding'], 'Delivered won: outstanding rose by exactly the order total');
        assertTrue(str_contains($adminStdout, 'REJECTED') || str_contains($adminStdout, 'businessRule') || $adminStderr !== '', 'the losing Admin cancel must have been cleanly rejected, not silently ignored: ' . $adminStdout . $adminStderr);
    } else {
        assertSame(0, $after['deliveredEvents'], 'Cancel won: zero DELIVERED events — Driver was cleanly rejected, not partially applied');
        assertSame((string) $before['outstanding'], (string) $after['outstanding'], 'Cancel won: outstanding untouched — no financial effect from the losing Delivered attempt');
        assertTrue(in_array($driverResult['status'], [404, 409], true), 'the losing Driver request must have received a clean conflict/not-found, not a 200: got ' . $driverResult['status'] . ' / ' . json_encode($driverResult['body']));
    }
});

check('4E. bounded retry only applies to genuine transient deadlocks, never to a real business conflict (reflection, mirrors Phase 4\'s own technique)', function (): void {
    $ref = new \ReflectionMethod(\App\Domain\DriverPortalService::class, 'isTransientDeadlock');

    $deadlock1 = new \PDOException('deadlock');
    $deadlock1->errorInfo = ['40001', 1213, 'Deadlock found'];
    assertTrue($ref->invoke(null, $deadlock1) === true, 'MySQL deadlock (1213) classified as transient');

    $lockWait = new \PDOException('lock wait');
    $lockWait->errorInfo = ['HY000', 1205, 'Lock wait timeout'];
    assertTrue($ref->invoke(null, $lockWait) === true, 'lock wait timeout (1205) classified as transient');

    $duplicateKey = new \PDOException('duplicate');
    $duplicateKey->errorInfo = ['23000', 1062, 'Duplicate entry'];
    assertTrue($ref->invoke(null, $duplicateKey) === false, 'a real constraint violation (1062) is NEVER classified as transient — it must propagate immediately, not be silently retried');

    // A 409 HttpException thrown deliberately (e.g. "order already cancelled")
    // is not even a PDOException — the public recordArrival()/deliverOrder()/
    // recordExceptionEvent() retry loops only catch \PDOException, so a
    // business-rule HttpException from inside attempt*() always propagates
    // on the FIRST attempt, confirmed directly against the source: every
    // `catch (\PDOException $e)` in src/Domain/DriverPortalService.php
    // (lines 592, 666, 792) is the only catch clause in each retry loop.
    assertSame(3, substr_count(file_get_contents(__DIR__ . '/src/Domain/DriverPortalService.php'), 'catch (\PDOException $e)'), 'exactly 3 retry loops, each catching PDOException only — a business HttpException is never caught and retried');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
