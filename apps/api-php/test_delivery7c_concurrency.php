<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7C — quantity-aware delivery concurrency test
 * harness. Genuine concurrent HTTP requests only — never simulated
 * sequentially. Mirrors test_delivery6d_concurrency.php's exact,
 * already-proven technique (php -S with PHP_CLI_SERVER_WORKERS=4 +
 * curl_multi against real worker processes/DB connections), reusing
 * test_delivery6e1_router.php's own already-registered
 * /driver/vehicle-plans/{id}/orders/{orderId}/delivered route verbatim —
 * no new router file needed.
 *
 * Run: php test_delivery7c_concurrency.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';
// DeliveryItemProgressService.php is already required by test_delivery6a_bootstrap.php (Vehicle Planning Phase 7E2C) -- requiring it again here would fatal with "Cannot redeclare class".

use App\Core\Database;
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

// ---- fixture --------------------------------------------------------------

const F7C_RETAILER = 'f7c00000-0000-0000-0000-000000000001';
const F7C_ADDRESS = 'f7c00000-0000-0000-0000-000000000002';
const F7C_DRIVER_USER = '97000000-0000-0000-0000-000000000001';
const F7C_DRIVER = '97000000-0000-0000-0000-000000000002';

d6e1SeedBase();
d6aSeedRetailer(F7C_RETAILER);
d6aSeedAddress(F7C_ADDRESS, F7C_RETAILER);
d6aSeedDriverUser(F7C_DRIVER_USER);
d6aSeedDriver(F7C_DRIVER, F7C_DRIVER_USER);

// ---- server lifecycle -------------------------------------------------

const PORT = 8994;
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
        CURLOPT_HTTPHEADER => ['X-Test-Role: DRIVER', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-Driver-Id: ' . F7C_DRIVER]]);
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
            'X-Test-User: ' . F7C_DRIVER_USER, 'X-Test-Driver-Id: ' . F7C_DRIVER,
        ],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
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

function f7cBuildOrder(string $suffix, string $qty, string $unitPrice): array
{
    $orderId = 'f7c10000-0000-0000-0000-0000000o' . $suffix;
    $itemId = Uuid::v4();
    $lineTotal = Money::money(Money::mul($qty, $unitPrice));

    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => F7C_RETAILER,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => F7C_ADDRESS, 'order_number' => 'ORD-CC-' . $suffix,
        'status' => 'PACKED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => $lineTotal, 'total_quantity' => $qty, 'total_weight_kg' => $qty, 'total_volume_ltr' => '0.000',
    ]);
    Database::insert('order_items', [
        'id' => $itemId, 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
        'product_name' => 'CC Product', 'sku' => 'CC', 'unit_code' => 'PCS',
        'quantity' => $qty, 'unit_price' => $unitPrice, 'mrp' => $unitPrice,
        'tax_rate' => '0.00', 'taxable_amount' => $lineTotal, 'line_total' => $lineTotal, 'weight_kg' => $qty,
    ]);

    $planId = 'f7c20000-0000-0000-0000-0000000p' . $suffix;
    d6aBuildAssignedPlan($planId, F7C_DRIVER, [$orderId], 'DISPATCHED');

    return ['orderId' => $orderId, 'itemId' => $itemId, 'planId' => $planId];
}

// =========================================================================
// F. Concurrent over-delivery — two attempts race for the same remaining qty
// =========================================================================

check('F. two genuinely simultaneous requests each claiming 8 of 10 remaining — at most one succeeds, cumulative never exceeds ordered', function (): void {
    d6aSetAdmin();
    $f = f7cBuildOrder('f1', '10.000', '100.00');

    $h1 = driverHandle('/driver/vehicle-plans/' . $f['planId'] . '/orders/' . $f['orderId'] . '/delivered', [
        'idempotencyKey' => Uuid::v4(),
        'items' => [['orderItemId' => $f['itemId'], 'deliveredQty' => '8', 'rejectedQty' => '0']],
    ]);
    $h2 = driverHandle('/driver/vehicle-plans/' . $f['planId'] . '/orders/' . $f['orderId'] . '/delivered', [
        'idempotencyKey' => Uuid::v4(),
        'items' => [['orderItemId' => $f['itemId'], 'deliveredQty' => '8', 'rejectedQty' => '0']],
    ]);

    $results = runConcurrently([$h1, $h2]);

    $successes = array_filter($results, static fn (array $r): bool => $r['status'] === 200);
    $conflicts = array_filter($results, static fn (array $r): bool => $r['status'] >= 400);

    assertSame(1, count($successes), 'exactly one of the two 8-unit requests succeeded');
    assertSame(1, count($conflicts), 'exactly one was rejected (would have pushed cumulative to 16 > 10 ordered)');

    $cumulative = (string) Database::scalar(
        'SELECT COALESCE(SUM(delivered_qty),0) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $f['itemId']]
    );
    assertTrue(Money::compare($cumulative, '10.000') <= 0, 'cumulative delivered (' . $cumulative . ') never exceeds ordered quantity (10.000)');
    assertSame('8.000', $cumulative, 'cumulative delivered is exactly 8 — the winning request\'s own amount, not double-applied');
});

check('F2. two DIFFERENT items on the same order, each within their own remaining — both succeed, no false conflict', function (): void {
    d6aSetAdmin();
    $orderId = 'f7c10000-0000-0000-0000-0000000o' . 'f2';
    $itemA = Uuid::v4();
    $itemB = Uuid::v4();
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => F7C_RETAILER,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => F7C_ADDRESS, 'order_number' => 'ORD-CC-F2',
        'status' => 'PACKED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '2000.00', 'total_quantity' => '15.000', 'total_weight_kg' => '15.000', 'total_volume_ltr' => '0.000',
    ]);
    foreach ([['id' => $itemA, 'name' => 'A', 'qty' => '10.000'], ['id' => $itemB, 'name' => 'B', 'qty' => '5.000']] as $spec) {
        Database::insert('order_items', [
            'id' => $spec['id'], 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
            'product_name' => $spec['name'], 'sku' => $spec['name'], 'unit_code' => 'PCS',
            'quantity' => $spec['qty'], 'unit_price' => '100.00', 'mrp' => '100.00',
            'tax_rate' => '0.00', 'taxable_amount' => '1000.00', 'line_total' => '1000.00', 'weight_kg' => $spec['qty'],
        ]);
    }
    $planId = 'f7c20000-0000-0000-0000-0000000pf2';
    d6aBuildAssignedPlan($planId, F7C_DRIVER, [$orderId], 'DISPATCHED');

    // Genuinely sequential (not concurrent) — same order, but this proves a
    // second, later, unrelated-item attempt is never falsely blocked by the
    // first attempt's own lock/validation once it has committed.
    $r1 = driverHandle('/driver/vehicle-plans/' . $planId . '/orders/' . $orderId . '/delivered', [
        'idempotencyKey' => Uuid::v4(), 'items' => [['orderItemId' => $itemA, 'deliveredQty' => '10', 'rejectedQty' => '0']],
    ]);
    $result1 = runConcurrently([$r1])[0];
    assertSame(200, $result1['status'], 'first item delivery succeeds');

    $r2 = driverHandle('/driver/vehicle-plans/' . $planId . '/orders/' . $orderId . '/delivered', [
        'idempotencyKey' => Uuid::v4(), 'items' => [['orderItemId' => $itemB, 'deliveredQty' => '5', 'rejectedQty' => '0']],
    ]);
    $result2 = runConcurrently([$r2])[0];
    assertSame(200, $result2['status'], 'second item delivery succeeds');
    assertSame('DELIVERED', (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]), 'order reaches DELIVERED once both items are fully accounted for');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
