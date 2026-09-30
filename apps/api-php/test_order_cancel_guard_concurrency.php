<?php declare(strict_types=1);

/**
 * OrderService::transition() cancellation guard — REAL concurrency, mirroring
 * test_delivery6b_safety_concurrency.php scenario 4D exactly (same router,
 * same admin-cancel worker script, unmodified): Admin cancellation as a
 * genuinely separate OS process/PDO connection (proc_open, calling the same
 * unmodified OrderService::transition() any controller would) racing a real
 * concurrent Driver HTTP request (curl) for the SAME order, via a real
 * `php -S` server. Never simulated sequentially. Correctness is verified
 * afterward by reading the isolated scratch database directly.
 *
 * The one thing 4D did not cover: the Driver request here is the Phase 7C
 * quantity-aware ('items') delivery, which is what can leave delivery
 * evidence for a partial delivery — the exact condition the new guard
 * (test_order_cancel_guard.php) blocks a LATER, non-racing cancel on.
 *
 * Run: php test_order_cancel_guard_concurrency.php
 */

require __DIR__ . '/test_delivery_reconciliation_bootstrap.php';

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

function ocgcOrderStatus(string $orderId): string
{
    return (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]);
}

function ocgcDeliveredQty(string $orderId): string
{
    return (string) Database::scalar(
        'SELECT COALESCE(SUM(dei.delivered_qty), 0) FROM delivery_event_items dei
           JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o',
        ['o' => $orderId]
    );
}

// ---- fixture: one dispatched order per race, single item, qty 10 --------

drcSeedBase();
drcSetAdmin();

const OCGC_DRIVER_USER = '90000000-0000-0000-0000-0000000000d1';
const OCGC_DRIVER = '90000000-0000-0000-0000-0000000000d2';
d6aSeedDriverUser(OCGC_DRIVER_USER);
d6aSeedDriver(OCGC_DRIVER, OCGC_DRIVER_USER);

// d6aBuildAssignedPlan (the same helper test_delivery6b_safety_concurrency.php's own fixture uses) takes an order
// straight to a DISPATCHED plan in one call — reused verbatim here.
function ocgcSeedDispatchedOrder(string $suffix): array
{
    $f = drcSeedOrderWithItems($suffix, [['productName' => 'RACE' . $suffix, 'quantity' => '10.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $f['orderId']]);
    $planId = 'd7e50000-0000-0000-0000-0000000p' . $suffix;
    d6aBuildAssignedPlan($planId, OCGC_DRIVER, [$f['orderId']], 'DISPATCHED');

    return ['orderId' => $f['orderId'], 'itemId' => $f['itemIds']['RACE' . $suffix], 'planId' => $planId];
}

$raceA = ocgcSeedDispatchedOrder('ra');
$raceB = ocgcSeedDispatchedOrder('rb');
$raceC = ocgcSeedDispatchedOrder('rc');

// ---- server lifecycle (test_delivery6b_router.php, unmodified — already wires the items-aware delivered route) ----

const OCGC_PORT = 8993;
const OCGC_BASE = 'http://127.0.0.1:' . OCGC_PORT;

$env = array_merge($_ENV, getenv() === false ? [] : getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']);
$server = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', OCGC_PORT, escapeshellarg(__DIR__ . '/test_delivery6b_router.php')),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, $env
);
if (!is_resource($server)) {
    fwrite(STDERR, "Could not start php -S server\n");
    exit(1);
}
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

$ready = false;
for ($i = 0; $i < 50; $i++) {
    $ch = curl_init(OCGC_BASE . '/vehicle-plans/x');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300, CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN']]);
    if (curl_exec($ch) !== false) { $ready = true; break; }
    usleep(100_000);
}
if (!$ready) {
    proc_terminate($server);
    fwrite(STDERR, "Server did not become ready\n");
    exit(1);
}

function ocgcDeliverHandle(string $planId, string $orderId, string $itemId): \CurlHandle
{
    $ch = curl_init(OCGC_BASE . '/driver/vehicle-plans/' . $planId . '/orders/' . $orderId . '/delivered');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A,
            'X-Test-User: ' . OCGC_DRIVER_USER, 'X-Test-Driver-Id: ' . OCGC_DRIVER],
        CURLOPT_POSTFIELDS => json_encode([
            'idempotencyKey' => Uuid::v4(),
            'items' => [['orderItemId' => $itemId, 'deliveredQty' => '6.000', 'rejectedQty' => '4.000', 'reason' => 'Shop refused']],
        ], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

function ocgcRun(\CurlHandle $ch): array
{
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $ch);
    $running = null;
    do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running > 0);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $body = json_decode((string) curl_multi_getcontent($ch), true);
    curl_multi_remove_handle($mh, $ch);
    curl_multi_close($mh);

    return ['status' => $status, 'body' => $body];
}

// =============================================================================
// Race 1 — Admin cancel vs Driver partial ('items') delivery, SAME order, neither has happened yet
// =============================================================================

/**
 * Fires the admin-cancel worker and the driver's partial-delivery HTTP request concurrently ($headStartUs of
 * usleep before the driver call gives the admin side a head start on the SAME `orders`-row lock — still two
 * genuinely independent, real, concurrently-running processes/connections; the delay only shifts which one is
 * MORE LIKELY to reach the lock first, exactly as real request timing would, it never makes either side wait
 * for the other's response). Asserts the ordering-independent invariants either way, then reports which one won
 * so the caller can require a specific outcome actually occurred (not just "one of them, in theory").
 */
function ocgcRaceCancelVsDeliver(array $race, int $headStartUs): string
{
    $stockBefore = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => D6A_PRODUCT_1]);
    $adminScript = __DIR__ . '/test_delivery6b_safety_admin_cancel_worker.php';
    $adminProcess = proc_open(
        sprintf('exec php %s %s', escapeshellarg($adminScript), escapeshellarg($race['orderId'])),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $adminPipes
    );
    assertTrue(is_resource($adminProcess), 'admin-cancel worker process must start');
    if ($headStartUs > 0) {
        usleep($headStartUs);
    }

    $driverResult = ocgcRun(ocgcDeliverHandle($race['planId'], $race['orderId'], $race['itemId']));

    $adminStdout = stream_get_contents($adminPipes[1]);
    $adminStderr = stream_get_contents($adminPipes[2]);
    fclose($adminPipes[1]);
    fclose($adminPipes[2]);
    proc_close($adminProcess);

    $status = ocgcOrderStatus($race['orderId']);
    $driverWon = $status === 'OUT_FOR_DELIVERY' && ocgcDeliveredQty($race['orderId']) === '6.000';
    $adminWon = $status === 'CANCELLED';
    assertTrue($driverWon || $adminWon, "final status must be a real, expected outcome of one side winning cleanly — got $status (admin stdout: $adminStdout / stderr: $adminStderr)");

    $stockNow = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => D6A_PRODUCT_1]);

    if ($driverWon) {
        assertSame(200, $driverResult['status'], 'if Delivered won, the HTTP call must have reported success: ' . json_encode($driverResult['body']));
        assertTrue(str_contains($adminStdout, 'ADMIN_CANCEL_REJECTED'), "the losing Admin cancel must have been cleanly rejected, not silently ignored: $adminStdout$adminStderr");
        // Stock: dispatch already deducted 10 (before this check ran); delivery does not move stock further.
        assertSame($stockBefore, $stockNow, 'Delivered won: no further stock movement from the (correctly refused) cancel attempt');

        return 'driver';
    }

    assertTrue(str_contains($adminStdout, 'ADMIN_CANCEL_WON'), "if Cancel won, the worker must report it: $adminStdout$adminStderr");
    assertTrue(in_array($driverResult['status'], [404, 409], true), 'the losing Driver request must have received a clean conflict/not-found, not a 200: got ' . $driverResult['status'] . ' / ' . json_encode($driverResult['body']));
    assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o', ['o' => $race['orderId']]), 'Cancel won: the losing Delivered attempt left no delivery_event_items row — no partial effect');
    // Cancel won BEFORE any delivery evidence existed, so the full-restore restoreStock() performed here is correct: +10 back.
    $expected = \App\Support\Money::weight(\App\Support\Money::add($stockBefore, '10.000'));
    assertSame($expected, $stockNow, 'Cancel won: exactly the ordered 10 units restored once, no double count');

    return 'admin';
}

check('1. Real concurrent race, no head start: Admin cancel vs Driver partial delivery — exactly one wins, no double stock effect', function () use ($raceA) {
    ocgcRaceCancelVsDeliver($raceA, 0);
});

check('1B. Real concurrent race, admin given a head start on the SAME order-row lock: admin must win this time, and the guard-adjacent invariants above still hold', function () use ($raceC) {
    // 25ms is comfortably inside "php -S already warm, curl already connecting" territory but well past a bare
    // `exec php <script>` process's own fork+exec+bootstrap+DB-connect time on this machine (measured: the
    // undelayed race above already has the admin worker LOSE every time, i.e. driver's curl reaches the lock
    // first with zero head start) — so this reliably forces the ADMIN side to reach Database::lockRow() first,
    // proving that branch's invariants are actually exercised, not just theoretically reachable.
    $winner = ocgcRaceCancelVsDeliver($raceC, 60_000);
    assertSame('admin', $winner, 'with a real head start on the same lock, the admin cancel must be the one to win — proves the driver-loses branch above is not dead code');
});

// =============================================================================
// Race 2 — two concurrent cancel attempts on the SAME clean dispatched order (duplicate-request protection)
// =============================================================================

check('2. Real concurrent race: two Admin cancel attempts on the same order — exactly one succeeds, stock restored exactly once', function () use ($raceB) {
    $stockBefore = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => D6A_PRODUCT_1]);
    $adminScript = __DIR__ . '/test_delivery6b_safety_admin_cancel_worker.php';
    $p1 = proc_open(sprintf('exec php %s %s', escapeshellarg($adminScript), escapeshellarg($raceB['orderId'])), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    $p2 = proc_open(sprintf('exec php %s %s', escapeshellarg($adminScript), escapeshellarg($raceB['orderId'])), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
    assertTrue(is_resource($p1) && is_resource($p2), 'both worker processes must start');

    $out1 = stream_get_contents($pipes1[1]); fclose($pipes1[1]); fclose($pipes1[2]); proc_close($p1);
    $out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]); fclose($pipes2[2]); proc_close($p2);

    $wins = (str_contains($out1, 'ADMIN_CANCEL_WON') ? 1 : 0) + (str_contains($out2, 'ADMIN_CANCEL_WON') ? 1 : 0);
    assertSame(1, $wins, "exactly one of the two duplicate cancel attempts may win: [$out1] [$out2]");
    assertSame('CANCELLED', ocgcOrderStatus($raceB['orderId']), 'status');

    $stockNow = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => D6A_PRODUCT_1]);
    $expected = \App\Support\Money::weight(\App\Support\Money::add($stockBefore, '10.000'));
    assertSame($expected, $stockNow, 'the ordered 10 units were restored exactly once, not twice, from the two duplicate requests');
});

proc_terminate($server);
proc_close($server);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
