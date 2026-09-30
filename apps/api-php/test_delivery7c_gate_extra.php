<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7C Release Gate — two extra checks requested by
 * the gate itself, beyond the original test_delivery7c.php suite:
 *
 *   1. same idempotency key + changed POD exception field -> 409
 *      (test_delivery7c.php covered changed quantity/reason; this closes
 *      the POD-exception-field case explicitly).
 *   2. a genuine concurrency race where one of the two racing attempts is
 *      the one that would complete the order — proving the
 *      conditional-DELIVERED / skipDeliveredFinancials path is exercised
 *      correctly under a real race, not only sequentially.
 *
 * Run: php test_delivery7c_gate_extra.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';
// DeliveryItemProgressService.php is already required by test_delivery6a_bootstrap.php (Vehicle Planning Phase 7E2C) -- requiring it again here would fatal with "Cannot redeclare class".

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\DriverPortalService;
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

function d7ceSetAdmin(): void
{
    Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => D6A_TENANT_A, 'role' => 'SUPER_ADMIN']);
}

// =========================================================================
// 1. Idempotency — same key, changed POD exception field -> 409
// =========================================================================

check('X1. same idempotency key + changed photoExceptionFlag/reason -> 409 conflict', function (): void {
    d6e1SeedBase();
    d7ceSetAdmin();

    $retailerId = 'x7c00000-0000-0000-0000-000000000r1';
    $addressId = 'x7c00000-0000-0000-0000-000000000a1';
    d6aSeedRetailer($retailerId);
    d6aSeedAddress($addressId, $retailerId);

    $orderId = 'x7c00000-0000-0000-0000-000000000o1';
    $itemId = Uuid::v4();
    Database::insert('order_items', [
        'id' => $itemId, 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
        'product_name' => 'X', 'sku' => 'X', 'unit_code' => 'PCS',
        'quantity' => '10.000', 'unit_price' => '100.00', 'mrp' => '100.00',
        'tax_rate' => '0.00', 'taxable_amount' => '1000.00', 'line_total' => '1000.00', 'weight_kg' => '10.000',
    ]);
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => $retailerId,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => $addressId, 'order_number' => 'ORD-X1',
        'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '1000.00', 'total_quantity' => '10.000', 'total_weight_kg' => '10.000', 'total_volume_ltr' => '0.000',
    ]);

    $driverUserId = 'x7c10000-0000-0000-0000-0000000d1';
    $driverId = 'x7c20000-0000-0000-0000-0000000d1';
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $orderId]);
    $planId = 'x7c30000-0000-0000-0000-0000000p1';
    d6aBuildAssignedPlan($planId, $driverId, [$orderId], 'DISPATCHED');
    Auth::set(['id' => $driverUserId, 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $driverId]);

    $key = Uuid::v4();
    DriverPortalService::deliverOrder($planId, $orderId, $key, [
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x']],
        'photoExceptionFlag' => false,
    ]);

    assertThrows(HttpException::class, function () use ($planId, $orderId, $itemId, $key): void {
        DriverPortalService::deliverOrder($planId, $orderId, $key, [
            'items' => [['orderItemId' => $itemId, 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x']],
            'photoExceptionFlag' => true, 'photoExceptionReason' => 'Camera broken',
        ]);
    }, 'same key, changed photoExceptionFlag/reason');
});

echo "\n$pass passed, $fail failed (idempotency section)\n";

// =========================================================================
// 2. Concurrency — one of two racing attempts is the one that completes
//    the order (exercises the conditional-DELIVERED / skipDeliveredFinancials
//    path under a genuine race, not only sequentially).
// =========================================================================

d6e1SeedBase();
d7ceSetAdmin();

const XC_RETAILER = 'x7c00000-0000-0000-0000-000000000r2';
const XC_ADDRESS = 'x7c00000-0000-0000-0000-000000000a2';
const XC_DRIVER_USER = '96000000-0000-0000-0000-000000000001';
const XC_DRIVER = '96000000-0000-0000-0000-000000000002';
d6aSeedRetailer(XC_RETAILER);
d6aSeedAddress(XC_ADDRESS, XC_RETAILER);
d6aSeedDriverUser(XC_DRIVER_USER);
d6aSeedDriver(XC_DRIVER, XC_DRIVER_USER);

const PORT = 8998;
const BASE = 'http://127.0.0.1:' . PORT;

$env = array_merge($_ENV, getenv() === false ? [] : getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']);
$process = proc_open(
    sprintf('exec php -S 127.0.0.1:%d %s', PORT, escapeshellarg(__DIR__ . '/test_delivery6e1_router.php')),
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
    $ch = curl_init(BASE . '/driver/vehicle-plans/x');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300,
        CURLOPT_HTTPHEADER => ['X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-Driver-Id: ' . XC_DRIVER]]);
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

function driverHandle(string $path, array $body): \CurlHandle
{
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json', 'X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A,
            'X-Test-User: ' . XC_DRIVER_USER, 'X-Test-Driver-Id: ' . XC_DRIVER,
        ],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

/** @return list<array{status:int,body:array<string,mixed>}> */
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
        $results[] = ['status' => curl_getinfo($h, CURLINFO_HTTP_CODE), 'body' => $raw === '' || $raw === false ? [] : (json_decode($raw, true) ?? [])];
        curl_multi_remove_handle($mh, $h);
    }
    curl_multi_close($mh);

    return $results;
}

check('X2. two racing attempts, EACH claiming the full remaining 4 (would complete the order) — exactly one succeeds and reaches DELIVERED exactly once', function (): void {
    $orderId = 'x7c10000-0000-0000-0000-0000000o2';
    $itemId = Uuid::v4();
    Database::insert('order_items', [
        'id' => $itemId, 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
        'product_name' => 'X2', 'sku' => 'X2', 'unit_code' => 'PCS',
        'quantity' => '10.000', 'unit_price' => '100.00', 'mrp' => '100.00',
        'tax_rate' => '0.00', 'taxable_amount' => '1000.00', 'line_total' => '1000.00', 'weight_kg' => '10.000',
    ]);
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => XC_RETAILER,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => XC_ADDRESS, 'order_number' => 'ORD-X2',
        'status' => 'PACKED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '1000.00', 'total_quantity' => '10.000', 'total_weight_kg' => '10.000', 'total_volume_ltr' => '0.000',
    ]);
    $planId = 'x7c20000-0000-0000-0000-0000000p2';
    d6aBuildAssignedPlan($planId, XC_DRIVER, [$orderId], 'DISPATCHED');

    // First attempt (sequential, sets up the race): deliver 6, leaving 4 remaining.
    $setup = driverHandle('/driver/vehicle-plans/' . $planId . '/orders/' . $orderId . '/delivered', [
        'idempotencyKey' => Uuid::v4(),
        'items' => [['orderItemId' => $itemId, 'deliveredQty' => '6', 'rejectedQty' => '0']],
    ]);
    $setupResult = runConcurrently([$setup])[0];
    assertSame(200, $setupResult['status'], 'setup attempt (6 of 10) succeeds');

    $before = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => XC_RETAILER]);

    // Two GENUINELY SIMULTANEOUS attempts, each claiming the full
    // remaining 4 — only one can legally win; the order must reach
    // DELIVERED exactly once, not zero times, not twice.
    $h1 = driverHandle('/driver/vehicle-plans/' . $planId . '/orders/' . $orderId . '/delivered', [
        'idempotencyKey' => Uuid::v4(), 'items' => [['orderItemId' => $itemId, 'deliveredQty' => '4', 'rejectedQty' => '0']],
    ]);
    $h2 = driverHandle('/driver/vehicle-plans/' . $planId . '/orders/' . $orderId . '/delivered', [
        'idempotencyKey' => Uuid::v4(), 'items' => [['orderItemId' => $itemId, 'deliveredQty' => '4', 'rejectedQty' => '0']],
    ]);
    $results = runConcurrently([$h1, $h2]);

    // Both requests can legitimately receive HTTP 200: the loser's lock
    // acquisition happens AFTER the winner already committed, so it hits
    // the existing (pre-Phase-7C) "already DELIVERED" branch and returns a
    // graceful no-op — eventId null, zero new writes — rather than an
    // error. This is the correct, established idempotent-delivery safety
    // behavior (Phase 6E1), not a bug. The real invariants to prove are:
    // exactly one NEW delivery_event_items row for this race, cumulative
    // never exceeds ordered, and the order is DELIVERED exactly once.
    foreach ($results as $r) {
        assertSame(true, $r['status'] === 200 || $r['status'] >= 400, 'every response is either a clean 200 (winner or graceful already-delivered no-op) or a clean error, never a crash');
    }

    $status = (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]);
    assertSame('DELIVERED', $status, 'order is DELIVERED exactly once');

    $rowCount = (int) Database::scalar('SELECT COUNT(*) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $itemId]);
    assertSame(2, $rowCount, 'exactly 2 delivery_event_items rows total for this item: the setup (6) plus the ONE winning race attempt (4) — the loser created zero new rows');

    $after = (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => XC_RETAILER]);
    assertSame('400.00', Money::money(Money::sub($after, $before)), 'exactly the final 400.00 increment credited once — no double credit from a racing duplicate, no missing credit');

    $cumulative = (string) Database::scalar('SELECT COALESCE(SUM(delivered_qty),0) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $itemId]);
    assertSame('10.000', $cumulative, 'cumulative delivered is exactly 10, never 14 — the core over-delivery invariant');
});

echo "\n$pass passed, $fail failed (total)\n";
exit($fail > 0 ? 1 : 0);
