<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7C — Quantity-Level Partial Delivery Write
 * Service test harness.
 *
 * Reuses test_delivery6e1_bootstrap.php wholesale (same isolated throwaway
 * local MySQL database, sadms_delivery6a_test, same tenant/user/vehicle/
 * product/retailer/order/plan fixtures, same real DriverPortalService/
 * OrderService code) — every write in this file goes through the REAL,
 * just-modified DriverPortalService::deliverOrder() and
 * OrderService::transition()/creditDeliveredQuantities(), never a direct
 * table insert for the scenario under test (fixture setup only).
 *
 * Run: php test_delivery7c.php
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

// =========================================================================
// Fixtures
// =========================================================================

function d7cSetAdmin(string $tenant = D6A_TENANT_A): void
{
    Auth::set(['id' => D6A_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/**
 * A retailer + address + a fully-controlled multi-item order (APPROVED),
 * with exact, hand-computed line_total/weight_kg per item — no tax, no
 * discount, so every financial assertion below can be verified by hand.
 *
 * @param list<array{productName:string,quantity:string,unitPrice:string,weightPerUnit?:string}> $itemSpecs
 * @return array{orderId:string,retailerId:string,itemIds:array<string,string>,totalAmount:string,totalWeight:string}
 */
function d7cSeedOrderWithItems(string $suffix, array $itemSpecs, array $orderOverrides = []): array
{
    d7cSetAdmin();

    $retailerId = 'c7c00000-0000-0000-0000-0000000r' . $suffix;
    $addressId = 'c7c10000-0000-0000-0000-0000000a' . $suffix;
    d6aSeedRetailer($retailerId);
    d6aSeedAddress($addressId, $retailerId);

    $orderId = 'c7c20000-0000-0000-0000-0000000o' . $suffix;

    $totalAmount = '0';
    $totalWeight = '0';
    $totalQty = '0';
    $itemIds = [];

    foreach ($itemSpecs as $spec) {
        $qty = $spec['quantity'];
        $unitPrice = $spec['unitPrice'];
        $weightPerUnit = $spec['weightPerUnit'] ?? '1.000';
        $lineTotal = Money::money(Money::mul($qty, $unitPrice));
        $lineWeight = Money::weight(Money::mul($qty, $weightPerUnit));

        $itemId = Uuid::v4();
        Database::insert('order_items', [
            'id' => $itemId, 'order_id' => $orderId, 'product_id' => D6A_PRODUCT_1,
            'product_name' => $spec['productName'], 'sku' => $spec['productName'], 'unit_code' => 'PCS',
            'quantity' => $qty, 'unit_price' => $unitPrice, 'mrp' => $unitPrice,
            'tax_rate' => '0.00', 'taxable_amount' => $lineTotal, 'line_total' => $lineTotal,
            'weight_kg' => $lineWeight,
        ]);
        $itemIds[$spec['productName']] = $itemId;

        $totalAmount = Money::add($totalAmount, $lineTotal);
        $totalWeight = Money::add($totalWeight, $lineWeight);
        $totalQty = Money::add($totalQty, $qty);
    }

    Database::insert('orders', array_merge([
        'id' => $orderId, 'tenant_id' => D6A_TENANT_A, 'retailer_id' => $retailerId,
        'placed_by_user_id' => D6A_ADMIN_ID,
        'delivery_address_id' => $addressId, 'order_number' => 'ORD-' . substr($orderId, -4),
        'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => Money::money($totalAmount), 'total_quantity' => Money::weight($totalQty),
        'total_weight_kg' => Money::weight($totalWeight), 'total_volume_ltr' => '0.000',
    ], $orderOverrides));

    return ['orderId' => $orderId, 'retailerId' => $retailerId, 'itemIds' => $itemIds,
        'totalAmount' => Money::money($totalAmount), 'totalWeight' => Money::weight($totalWeight)];
}

/** PACKED -> a real DISPATCHED plan, through the real, unmodified dispatch path (deductStock/raiseInvoice fire for real). */
function d7cDispatch(string $orderId, string $suffix): array
{
    $driverUserId = 'c7c30000-0000-0000-0000-0000000d' . $suffix;
    $driverId = 'c7c40000-0000-0000-0000-0000000d' . $suffix;
    d6aSeedDriverUser($driverUserId);
    d6aSeedDriver($driverId, $driverUserId);

    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $orderId]);

    $planId = 'c7c50000-0000-0000-0000-0000000p' . $suffix;
    d6aBuildAssignedPlan($planId, $driverId, [$orderId], 'DISPATCHED');

    return ['planId' => $planId, 'driverId' => $driverId, 'driverUserId' => $driverUserId];
}

function d7cAsDriver(array $dispatch): void
{
    Auth::set(['id' => $dispatch['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $dispatch['driverId']]);
}

/** A sales executive with one target per metric, covering today. */
function d7cSeedSalesExec(string $suffix): string
{
    $userId = 'c7c60000-0000-0000-0000-0000000u' . $suffix;
    $execId = 'c7c70000-0000-0000-0000-0000000e' . $suffix;

    Database::insert('users', [
        'id' => $userId, 'tenant_id' => D6A_TENANT_A, 'name' => 'Exec ' . $suffix,
        'email' => 'exec' . $suffix . '@test.local', 'password_hash' => 'x', 'role' => 'SALES_EXECUTIVE',
    ]);
    Database::insert('sales_executives', [
        'id' => $execId, 'tenant_id' => D6A_TENANT_A, 'user_id' => $userId, 'employee_code' => 'EMP' . $suffix,
    ]);

    foreach (['WEIGHT_KG', 'REVENUE', 'ORDER_COUNT'] as $metric) {
        Database::insert('targets', [
            'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'sales_executive_id' => $execId,
            'period' => 'MONTHLY', 'metric' => $metric,
            'period_start' => date('Y-m-01'), 'period_end' => date('Y-m-t'),
            'target_value' => '999999.000',
        ]);
    }

    return $execId;
}

function d7cTargetValue(string $execId, string $metric): string
{
    return (string) Database::scalar(
        "SELECT achieved_value FROM targets WHERE sales_executive_id = :e AND metric = :m",
        ['e' => $execId, 'm' => $metric]
    );
}

function d7cOutstanding(string $retailerId): string
{
    return (string) Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $retailerId]);
}

function d7cOrderStatus(string $orderId): string
{
    return (string) Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $orderId]);
}

function d7cStockQty(string $productId = D6A_PRODUCT_1): string
{
    return (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $productId]);
}

// =========================================================================
// A. Legacy whole-order request — behavior exactly unchanged
// =========================================================================

check('A. legacy request (no items) reaches DELIVERED and credits full order once, exactly as before Phase 7C', function (): void {
    d6e1SeedBase();
    $exec = d7cSeedSalesExec('a1');
    $f = d7cSeedOrderWithItems('a1', [
        ['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00'],
    ], ['sales_executive_id' => $exec]);
    $dispatch = d7cDispatch($f['orderId'], 'a1');
    d7cAsDriver($dispatch);

    $before = d7cOutstanding($f['retailerId']);

    $result = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), []);

    assertSame('DELIVERED', d7cOrderStatus($f['orderId']), 'order reaches DELIVERED');
    assertTrue(!array_key_exists('deliveryProgress', $result), 'legacy response has no quantity-aware fields');
    assertTrue(!array_key_exists('items', $result), 'legacy response has no items field');

    $after = d7cOutstanding($f['retailerId']);
    assertSame($f['totalAmount'], Money::money(Money::sub($after, $before)), 'full order amount credited once');
    assertSame('10.000', d7cTargetValue($exec, 'WEIGHT_KG'), 'full weight credited');
    assertSame($f['totalAmount'], Money::money(d7cTargetValue($exec, 'REVENUE')), 'full revenue credited');
    assertSame('1.000', d7cTargetValue($exec, 'ORDER_COUNT'), 'order counted exactly once');
});

// =========================================================================
// B. Full quantity-aware delivery in one attempt
// =========================================================================

check('B. quantity-aware full delivery in one attempt — reaches DELIVERED, exact total credited once, no double credit', function (): void {
    d6e1SeedBase();
    $exec = d7cSeedSalesExec('b1');
    $f = d7cSeedOrderWithItems('b1', [
        ['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00', 'weightPerUnit' => '1.000'],
        ['productName' => 'B', 'quantity' => '5.000', 'unitPrice' => '200.00', 'weightPerUnit' => '2.000'],
    ], ['sales_executive_id' => $exec]);
    $dispatch = d7cDispatch($f['orderId'], 'b1');
    d7cAsDriver($dispatch);

    $before = d7cOutstanding($f['retailerId']);

    $result = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [
            ['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '10', 'rejectedQty' => '0'],
            ['orderItemId' => $f['itemIds']['B'], 'deliveredQty' => '5', 'rejectedQty' => '0'],
        ],
    ]);

    assertSame('DELIVERED', d7cOrderStatus($f['orderId']), 'order reaches DELIVERED');
    assertSame('FULL', $result['deliveryProgress'], 'deliveryProgress FULL');

    $after = d7cOutstanding($f['retailerId']);
    assertSame($f['totalAmount'], Money::money(Money::sub($after, $before)), 'exact order total credited, once — proves no double credit against the legacy DELIVERED-branch trigger');
    assertSame($f['totalWeight'], Money::weight(d7cTargetValue($exec, 'WEIGHT_KG')), 'full weight credited');
    assertSame($f['totalAmount'], Money::money(d7cTargetValue($exec, 'REVENUE')), 'full revenue credited');
    assertSame('1.000', d7cTargetValue($exec, 'ORDER_COUNT'), 'order counted exactly once, on the completing attempt');
});

// =========================================================================
// C. Partial delivery
// =========================================================================

check('C. partial delivery (deliver 6, reject 4 of 10) — OUT_FOR_DELIVERY, remaining 4, only accepted value credited', function (): void {
    d6e1SeedBase();
    $exec = d7cSeedSalesExec('c1');
    $f = d7cSeedOrderWithItems('c1', [
        ['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00'],
    ], ['sales_executive_id' => $exec]);
    $dispatch = d7cDispatch($f['orderId'], 'c1');
    d7cAsDriver($dispatch);

    $before = d7cOutstanding($f['retailerId']);

    $result = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'Shop declined']],
    ]);

    assertSame('OUT_FOR_DELIVERY', d7cOrderStatus($f['orderId']), 'order stays OUT_FOR_DELIVERY');
    assertSame('PARTIAL', $result['deliveryProgress'], 'deliveryProgress PARTIAL');
    assertSame(4.0, $result['items'][0]['remainingQty'], 'remaining is 4, not 0 — rejected_qty does not reduce remaining');

    $after = d7cOutstanding($f['retailerId']);
    assertSame('600.00', Money::money(Money::sub($after, $before)), 'only the 6/10 accepted portion credited (600.00 of 1000.00)');

    $row = Database::selectOne('SELECT return_status FROM delivery_event_items WHERE order_item_id = :i', ['i' => $f['itemIds']['A']]);
    assertSame('PENDING_RETURN', $row['return_status'], 'rejected quantity recorded PENDING_RETURN');
});

// =========================================================================
// D. Later completion — second attempt delivers the remainder
// =========================================================================

check('D. second attempt delivers the remaining 4 — DELIVERED, cumulative credit equals line_total exactly, no double credit', function (): void {
    d6e1SeedBase();
    $exec = d7cSeedSalesExec('d1');
    $f = d7cSeedOrderWithItems('d1', [
        ['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00'],
    ], ['sales_executive_id' => $exec]);
    $dispatch = d7cDispatch($f['orderId'], 'd1');
    d7cAsDriver($dispatch);

    // First attempt delivers 6 and leaves 4 genuinely UNRESOLVED (no
    // rejection) — the original Phase 7A "scenario D" wording exactly
    // ("attempt 1 delivers 6/10, rejects nothing yet just leaves 4
    // unresolved; attempt 2 later delivers the remaining 4"). Vehicle
    // Planning Phase 7E3F's new this-trip cap treats delivered+rejected as
    // consumed trip capacity (see test_vehicle_plan_driver_trip_cap.php's
    // own "rejection cap" test for that proof) — rejecting the 4 here
    // instead would now correctly block a later re-delivery of that SAME
    // 4 within this same trip, which is not what this test is about.
    DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '0']],
    ]);
    $afterFirst = d7cOutstanding($f['retailerId']);

    $result = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '4', 'rejectedQty' => '0']],
    ]);
    $afterSecond = d7cOutstanding($f['retailerId']);

    assertSame('DELIVERED', d7cOrderStatus($f['orderId']), 'order reaches DELIVERED on the second attempt');
    assertSame('FULL', $result['deliveryProgress'], 'deliveryProgress FULL');
    assertSame('10.000', (string) Database::scalar(
        'SELECT SUM(delivered_qty) FROM delivery_event_items WHERE order_item_id = :i', ['i' => $f['itemIds']['A']]
    ), 'cumulative delivered across both attempts is exactly 10');

    $secondCredit = Money::money(Money::sub($afterSecond, $afterFirst));
    assertSame('400.00', $secondCredit, 'second attempt credits exactly the remaining 400.00 (1000.00 - 600.00)');

    // Total across both attempts equals the item's line_total exactly
    // (starting outstanding was 0, so afterSecond alone is the cumulative credit).
    assertSame('1000.00', Money::money($afterSecond), 'cumulative financial credit equals original line_total exactly');
});

// =========================================================================
// E. Complete refusal
// =========================================================================

check('E. complete refusal (deliver 0, reject 10) — FAILED event, order not DELIVERED, no credit, remaining still 10, PENDING_RETURN', function (): void {
    d6e1SeedBase();
    $exec = d7cSeedSalesExec('e1');
    $f = d7cSeedOrderWithItems('e1', [
        ['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00'],
    ], ['sales_executive_id' => $exec]);
    $dispatch = d7cDispatch($f['orderId'], 'e1');
    d7cAsDriver($dispatch);

    $before = d7cOutstanding($f['retailerId']);

    $result = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '0', 'rejectedQty' => '10', 'reason' => 'Customer refused everything']],
    ]);

    // FAILED performs zero transition() calls (mirrors recordExceptionEvent()'s
    // existing semantics) — status stays exactly whatever it was BEFORE this
    // attempt, which is DISPATCHED here since this is the order's first-ever
    // attempt (never transitioned to OUT_FOR_DELIVERY).
    assertSame('DISPATCHED', d7cOrderStatus($f['orderId']), 'order NOT delivered — status untouched by a zero-delivered attempt');
    assertSame(10.0, $result['items'][0]['remainingQty'], 'remaining still 10');

    $after = d7cOutstanding($f['retailerId']);
    assertSame('0.00', Money::money(Money::sub($after, $before)), 'zero financial credit');

    $event = Database::selectOne('SELECT event_type, failure_reason FROM delivery_events WHERE id = :i', ['i' => $result['eventId']]);
    assertSame('FAILED', $event['event_type'], 'event_type is FAILED for a zero-delivered attempt');

    $row = Database::selectOne('SELECT return_status, rejected_qty FROM delivery_event_items WHERE order_item_id = :i', ['i' => $f['itemIds']['A']]);
    assertSame('PENDING_RETURN', $row['return_status'], 'full rejected quantity recorded PENDING_RETURN');
    assertSame('10.000', $row['rejected_qty'], 'rejected_qty recorded as the full 10');
});

// =========================================================================
// G. Idempotency
// =========================================================================

check('G1. same key + same payload (items reordered) replays the original outcome, no new rows', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('g1', [
        ['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00'],
        ['productName' => 'B', 'quantity' => '5.000', 'unitPrice' => '200.00'],
    ]);
    $dispatch = d7cDispatch($f['orderId'], 'g1');
    d7cAsDriver($dispatch);

    $key = Uuid::v4();
    $payloadAB = ['items' => [
        ['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x'],
        ['orderItemId' => $f['itemIds']['B'], 'deliveredQty' => '5', 'rejectedQty' => '0'],
    ]];
    $r1 = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], $key, $payloadAB);

    // Same logical payload, items array REORDERED (B before A) — must
    // still be recognized as the identical request (Phase 7C design
    // section 10/4: canonical ordering by orderItemId).
    $payloadBA = ['items' => [
        ['orderItemId' => $f['itemIds']['B'], 'deliveredQty' => '5', 'rejectedQty' => '0'],
        ['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x'],
    ]];
    $r2 = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], $key, $payloadBA);

    assertSame($r1['eventId'], $r2['eventId'], 'reordered-item replay returns the SAME eventId');

    $count = (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame(1, $count, 'no second delivery_events row was created by the replay');
});

check('G2. same key + changed quantity — 409 conflict', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('g2', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'g2');
    d7cAsDriver($dispatch);

    $key = Uuid::v4();
    DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], $key, [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x']],
    ]);

    assertThrows(HttpException::class, function () use ($dispatch, $f, $key): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], $key, [
            'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '7', 'rejectedQty' => '3', 'reason' => 'x']],
        ]);
    }, 'same key, different deliveredQty');
});

check('G3. same key + changed rejection reason — 409 conflict', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('g3', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'g3');
    d7cAsDriver($dispatch);

    $key = Uuid::v4();
    DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], $key, [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'Shop declined']],
    ]);

    assertThrows(HttpException::class, function () use ($dispatch, $f, $key): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], $key, [
            'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'Different reason']],
        ]);
    }, 'same key, different rejection reason');
});

// =========================================================================
// H. Multi-item order — mixed full/partial
// =========================================================================

check('H. multi-item order — one item fully delivered, one genuinely partial, in the same attempt', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('h1', [
        ['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00'],
        ['productName' => 'B', 'quantity' => '5.000', 'unitPrice' => '200.00'],
    ]);
    $dispatch = d7cDispatch($f['orderId'], 'h1');
    d7cAsDriver($dispatch);

    $result = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [
            ['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x'],
            ['orderItemId' => $f['itemIds']['B'], 'deliveredQty' => '5', 'rejectedQty' => '0'],
        ],
    ]);

    assertSame('OUT_FOR_DELIVERY', d7cOrderStatus($f['orderId']), 'order stays OUT_FOR_DELIVERY (A still has remaining)');
    assertSame('PARTIAL', $result['deliveryProgress'], 'order-level PARTIAL (11 of 15 delivered)');

    $count = (int) Database::scalar('SELECT COUNT(*) FROM delivery_event_items WHERE delivery_event_id = :e', ['e' => $result['eventId']]);
    assertSame(2, $count, 'both items recorded in one delivery event');
});

// =========================================================================
// I. Rounding — cumulative final credit equals original order total exactly
// =========================================================================

check('I. fractional per-unit value (100.00 / 3) — three attempts, cumulative credit equals line_total exactly', function (): void {
    d6e1SeedBase();
    $exec = d7cSeedSalesExec('i1');
    $f = d7cSeedOrderWithItems('i1', [
        ['productName' => 'A', 'quantity' => '3.000', 'unitPrice' => '33.333333'],
    ], ['sales_executive_id' => $exec]);
    // line_total was rounded to 2dp at fixture time (Money::money(3 * 33.333333) = 100.00).
    $lineTotal = Database::scalar('SELECT line_total FROM order_items WHERE id = :i', ['i' => $f['itemIds']['A']]);
    assertSame('100.00', (string) $lineTotal, 'fixture line_total is exactly 100.00');

    $dispatch = d7cDispatch($f['orderId'], 'i1');
    d7cAsDriver($dispatch);

    foreach ([1, 2, 3] as $n) {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '1', 'rejectedQty' => '0']],
        ]);
    }

    assertSame('DELIVERED', d7cOrderStatus($f['orderId']), 'order reaches DELIVERED after 3 one-unit attempts');
    assertSame('100.00', Money::money(d7cOutstanding($f['retailerId'])), 'cumulative credit across 3 attempts equals 100.00 exactly — no rounding drift, remainder absorbed by the final attempt');
});

// =========================================================================
// J. Targets — revenue proportional, weight proportional, order count once
// =========================================================================

check('J. targets: revenue and weight are proportional per attempt; order count credited exactly once, on FULL', function (): void {
    d6e1SeedBase();
    $exec = d7cSeedSalesExec('j1');
    $f = d7cSeedOrderWithItems('j1', [
        ['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00', 'weightPerUnit' => '2.000'],
    ], ['sales_executive_id' => $exec]);
    $dispatch = d7cDispatch($f['orderId'], 'j1');
    d7cAsDriver($dispatch);

    // Vehicle Planning Phase 7E3F — no rejection in the first attempt (see
    // test D's own updated doc comment above for why): this test is about
    // proportional target crediting across multiple attempts, not about
    // the new this-trip rejection cap.
    DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '0']],
    ]);

    assertSame('12.000', Money::weight(d7cTargetValue($exec, 'WEIGHT_KG')), 'weight target credited proportionally: 6/10 * 20kg = 12kg');
    assertSame('600.00', Money::money(d7cTargetValue($exec, 'REVENUE')), 'revenue target credited proportionally: 600.00');
    assertSame('0.000', d7cTargetValue($exec, 'ORDER_COUNT'), 'order count NOT incremented on a partial attempt');

    DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '4', 'rejectedQty' => '0']],
    ]);

    assertSame('1.000', d7cTargetValue($exec, 'ORDER_COUNT'), 'order count incremented exactly once, on the attempt that completes the order');
});

// =========================================================================
// K. Payment unaffected
// =========================================================================

check('K. order-level payment fields (total_amount/paid_amount/payment_status) are untouched by a partial delivery', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('k1', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'k1');
    d7cAsDriver($dispatch);

    $before = Database::selectOne('SELECT total_amount, paid_amount, payment_status FROM orders WHERE id = :id', ['id' => $f['orderId']]);

    DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x']],
    ]);

    $after = Database::selectOne('SELECT total_amount, paid_amount, payment_status FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertSame($before, $after, 'total_amount/paid_amount/payment_status identical before and after');
});

// =========================================================================
// L. Stock unaffected
// =========================================================================

check('L. no stock_movements row and no products.stock_qty change from a delivery attempt (stock already moved at dispatch)', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('l1', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'l1');
    d7cAsDriver($dispatch);

    $stockAfterDispatch = d7cStockQty();
    $movementCountAfterDispatch = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame(1, $movementCountAfterDispatch, 'exactly one SALE movement was recorded at dispatch (sanity check on the fixture)');

    DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x']],
    ]);

    assertSame($stockAfterDispatch, d7cStockQty(), 'products.stock_qty unchanged by the delivery attempt');
    $movementCountAfterDelivery = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame(1, $movementCountAfterDelivery, 'still exactly one stock_movements row — zero new rows from the delivery attempt');
});

// =========================================================================
// M. POD — exact eventId still returned
// =========================================================================

check('M. quantity-aware response still returns an exact, usable eventId for POD attachment', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('m1', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'm1');
    d7cAsDriver($dispatch);

    $result = DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4', 'reason' => 'x']],
    ]);

    assertTrue(is_string($result['eventId']) && $result['eventId'] !== '', 'eventId is a non-empty string');
    $row = Database::selectOne('SELECT id FROM delivery_events WHERE id = :i', ['i' => $result['eventId']]);
    assertTrue($row !== null, 'eventId resolves to a real, committed delivery_events row');
});

// =========================================================================
// Validation
// =========================================================================

check('V1. deliveredQty + rejectedQty > remaining is rejected (server never trusts client remaining)', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('v1', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'v1');
    d7cAsDriver($dispatch);

    assertThrows(HttpException::class, function () use ($dispatch, $f): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '8', 'rejectedQty' => '5']],
        ]);
    }, 'requested 13 > ordered 10');
});

check('V2. a second attempt cannot claim more than what actually remains after the first', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('v2', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'v2');
    d7cAsDriver($dispatch);

    DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '0']],
    ]);

    assertThrows(HttpException::class, function () use ($dispatch, $f): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '5', 'rejectedQty' => '0']],
        ]);
    }, '5 more would push cumulative to 11 > ordered 10 (only 4 remain)');
});

check('V3. duplicate orderItemId in one request is rejected', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('v3', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'v3');
    d7cAsDriver($dispatch);

    assertThrows(HttpException::class, function () use ($dispatch, $f): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
            'items' => [
                ['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '3', 'rejectedQty' => '0'],
                ['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '3', 'rejectedQty' => '0'],
            ],
        ]);
    }, 'duplicate orderItemId');
});

check('V4. an orderItemId not belonging to this order is rejected', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('v4', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'v4');
    d7cAsDriver($dispatch);

    assertThrows(HttpException::class, function () use ($dispatch, $f): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => Uuid::v4(), 'deliveredQty' => '1', 'rejectedQty' => '0']],
        ]);
    }, 'orderItemId from nowhere');
});

check('V5. empty items array is rejected', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('v5', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'v5');
    d7cAsDriver($dispatch);

    assertThrows(HttpException::class, function () use ($dispatch, $f): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), ['items' => []]);
    }, 'empty items array');
});

check('V6. rejectedQty > 0 without a reason is rejected', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('v6', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'v6');
    d7cAsDriver($dispatch);

    assertThrows(HttpException::class, function () use ($dispatch, $f): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '6', 'rejectedQty' => '4']],
        ]);
    }, 'missing reason for rejected qty');
});

check('V7. negative quantity is rejected', function (): void {
    d6e1SeedBase();
    $f = d7cSeedOrderWithItems('v7', [['productName' => 'A', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $dispatch = d7cDispatch($f['orderId'], 'v7');
    d7cAsDriver($dispatch);

    assertThrows(HttpException::class, function () use ($dispatch, $f): void {
        DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), [
            'items' => [['orderItemId' => $f['itemIds']['A'], 'deliveredQty' => '-1', 'rejectedQty' => '0']],
        ]);
    }, 'negative deliveredQty');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
