<?php declare(strict_types=1);

/**
 * Phase 6B Final Financial and Concurrency Safety Gate — Sections 2, 3, 6.
 *
 * Exercises DriverPortalService's write path via normal application service
 * calls (not HTTP — see test_delivery6b_safety_concurrency.php for the real
 * concurrent-HTTP scenarios) against the isolated sadms_delivery6a_test
 * scratch database, using the REAL, unmodified OrderService/OrderStatus/
 * Database classes throughout. Every financial figure (retailer outstanding,
 * sales target achieved_value, stock_movements, invoices, payments,
 * order_status_history) is snapshotted before and after each action so a
 * silent duplicate effect cannot hide behind a passing status assertion.
 *
 * Run: php test_delivery6b_safety_financial.php
 */

require __DIR__ . '/test_delivery6a_bootstrap.php';

use App\Core\Database;
use App\Domain\DriverPortalService;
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

// ---- fixture wiring -------------------------------------------------------

const SG_SE_ID = 'f0000000-0000-0000-0000-00000000f001';
const SG_SE_USER = 'f0000000-0000-0000-0000-00000000f002';
const SG_RETAILER = 'c0000000-0000-0000-0000-00000000c001';
const SG_ADDRESS = 'c0000000-0000-0000-0000-00000000c101';
const SG_DRIVER_USER = '90000000-0000-0000-0000-000000000001';
const SG_DRIVER = '90000000-0000-0000-0000-000000000002';
const SG_PLAN = '80000000-0000-0000-0000-000000000001';
const SG_TARGET = '70000000-0000-0000-0000-000000000001';

/**
 * Fresh base state + one SUPER_ADMIN, one Sales Executive with a live
 * REVENUE target for today, one retailer/address, one driver, and one
 * DISPATCHED plan with zero orders on it yet. Every test below seeds its
 * OWN order (via sgOrder()) and adds it to this same plan, so scenarios
 * never share an order and results can never leak between checks.
 */
function sgResetFixture(): void
{
    d6aSeedBase();

    Database::insert('sales_executives', [
        'id' => SG_SE_ID, 'tenant_id' => D6A_TENANT_A, 'user_id' => SG_SE_USER, 'employee_code' => 'EMP-SG', 'is_active' => 1,
    ]);
    Database::insert('users', [
        'id' => SG_SE_USER, 'tenant_id' => D6A_TENANT_A, 'name' => 'Test SE', 'role' => 'SALES_EXECUTIVE',
        'password_hash' => password_hash('x', PASSWORD_BCRYPT),
    ]);
    Database::insert('targets', [
        'id' => SG_TARGET, 'tenant_id' => D6A_TENANT_A, 'sales_executive_id' => SG_SE_ID,
        'period' => 'MONTHLY', 'metric' => 'REVENUE',
        'period_start' => date('Y-m-01'), 'period_end' => date('Y-m-t'),
        'target_value' => '100000.000', 'achieved_value' => '0.000',
    ]);

    d6aSeedRetailer(SG_RETAILER, ['outstanding_amount' => '0.00']);
    d6aSeedAddress(SG_ADDRESS, SG_RETAILER);

    d6aSeedDriverUser(SG_DRIVER_USER);
    d6aSeedDriver(SG_DRIVER, SG_DRIVER_USER);

    d6aBuildAssignedPlan(SG_PLAN, SG_DRIVER, [], 'DRAFT');
}

/**
 * One PACKED order for SG_RETAILER, assigned to SG_SE_ID, added to SG_PLAN.
 * Must be called for every order BEFORE sgDispatchPlanOnce() — Phase 4
 * blocks addOrder() once a plan is already DISPATCHED (confirmed by
 * test_vehicle_plan_dispatch.php test 52), so every order this whole
 * script needs has to be on the plan before the single dispatch below.
 */
function sgOrder(string $id, string $amount = '1000.00'): array
{
    $order = d6aSeedOrder($id, SG_RETAILER, SG_ADDRESS, [
        'status' => 'PACKED',
        'sales_executive_id' => SG_SE_ID,
        'total_amount' => $amount,
        'total_weight_kg' => '10.000',
    ]);

    d6aSetAdmin();
    \App\Domain\VehiclePlanService::addOrder(SG_PLAN, $id);

    return $order;
}

/** Moves SG_PLAN from DRAFT to DISPATCHED via the real, unmodified dispatch flow — every order added so far becomes DISPATCHED at once. */
function sgDispatchPlanOnce(): void
{
    d6aSetAdmin();
    \App\Domain\VehiclePlanService::transitionToPlanned(SG_PLAN);
    \App\Domain\VehiclePlanService::dispatchPlan(SG_PLAN);
}

/** @return array<string,mixed> a full financial/audit snapshot for one order. */
function sgSnapshot(string $orderId): array
{
    $order = Database::selectOne('SELECT status, delivered_at, total_amount, retailer_id, sales_executive_id FROM orders WHERE id = :id', ['id' => $orderId]);

    return [
        'orderStatus' => $order['status'],
        'deliveredAt' => $order['delivered_at'],
        'outstanding' => Database::scalar('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $order['retailer_id']]),
        'targetAchieved' => Database::scalar('SELECT achieved_value FROM targets WHERE id = :id', ['id' => SG_TARGET]),
        'stockMovements' => (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :id', ['id' => $orderId]),
        'invoices' => (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :id', ['id' => $orderId]),
        'payments' => (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :id', ['id' => $orderId]),
        'statusHistory' => (int) Database::scalar('SELECT COUNT(*) FROM order_status_history WHERE order_id = :id', ['id' => $orderId]),
        'deliveryEvents' => (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :id', ['id' => $orderId]),
        'deliveredEvents' => (int) Database::scalar("SELECT COUNT(*) FROM delivery_events WHERE order_id = :id AND event_type = 'DELIVERED'", ['id' => $orderId]),
    ];
}

// One shared fixture for the whole script: four PACKED orders, all added to
// the SAME plan while it is still DRAFT, then ONE dispatch — mirroring how
// a real dispatch actually works (all-or-nothing across every member
// order). Each check() below then acts on exactly one of the four orders,
// so no scenario's writes can leak into another's snapshot.
const ORDER_1 = 'e1000000-0000-0000-0000-000000000001'; // Section 2 — financial exactly-once
const ORDER_2 = 'e1000000-0000-0000-0000-000000000002'; // Section 3 — rollback
const ORDER_3 = 'e1000000-0000-0000-0000-000000000003'; // Section 6 — Failed
const ORDER_4 = 'e1000000-0000-0000-0000-000000000004'; // Section 6 — Skipped

sgResetFixture();
sgOrder(ORDER_1, '2500.00');
sgOrder(ORDER_2, '4000.00');
sgOrder(ORDER_3, '1000.00');
sgOrder(ORDER_4, '1000.00');
sgDispatchPlanOnce();

d6aSetDriver(SG_DRIVER_USER, SG_DRIVER);

// =============================================================================
// SECTION 2 — Financial exactly-once proof
// =============================================================================

$order1Id = ORDER_1;
$before = [];
$afterFirst = [];

check('2.1. baseline captured before delivery: DISPATCHED, no financial effects yet', function () use (&$order1Id, &$before): void {
    $before = sgSnapshot($order1Id);
    assertSame('DISPATCHED', $before['orderStatus'], 'baseline status');
    assertSame(null, $before['deliveredAt'], 'baseline delivered_at');
    assertSame(1, $before['stockMovements'], 'baseline stock movement (from dispatch)');
    assertSame(1, $before['invoices'], 'baseline invoice (from dispatch)');
    assertSame(0, $before['payments'], 'baseline payments');
    assertSame(0, $before['deliveryEvents'], 'baseline delivery_events');
});

$key1 = Uuid::v4();

check('2.2. first delivery: DISPATCHED -> OUT_FOR_DELIVERY -> DELIVERED, one event, one financial effect', function () use (&$order1Id, &$before, &$afterFirst, $key1): void {
    d6aSetDriver(SG_DRIVER_USER, SG_DRIVER);
    $result = DriverPortalService::deliverOrder(SG_PLAN, $order1Id, $key1, ['recipientName' => 'Shop Owner', 'notes' => 'Left at counter']);

    assertSame('DELIVERED', $result['status'], 'result status');

    $afterFirst = sgSnapshot($order1Id);
    assertSame('DELIVERED', $afterFirst['orderStatus'], 'order now DELIVERED');
    assertTrue($afterFirst['deliveredAt'] !== null, 'delivered_at is set');
    assertSame($before['statusHistory'] + 2, $afterFirst['statusHistory'], 'exactly 2 new history rows (OUT_FOR_DELIVERY, DELIVERED)');
    assertSame(1, $afterFirst['deliveryEvents'], 'exactly one delivery_events row');
    assertSame(1, $afterFirst['deliveredEvents'], 'exactly one DELIVERED event');

    $expectedOutstanding = bcadd((string) $before['outstanding'], '2500.00', 2);
    assertSame($expectedOutstanding, (string) $afterFirst['outstanding'], 'outstanding rose by exactly the order total, once');

    $expectedTarget = bcadd((string) $before['targetAchieved'], '2500.000', 3);
    assertSame($expectedTarget, (string) $afterFirst['targetAchieved'], 'target achieved_value rose by exactly the order total, once');

    // Delivered never re-deducts stock or re-raises an invoice — those are
    // dispatch-time-only effects (OrderService::transition() has no
    // deductStock()/raiseInvoice() call under `if ($toStatus === 'DELIVERED')`).
    assertSame($before['stockMovements'], $afterFirst['stockMovements'], 'no second stock deduction');
    assertSame($before['invoices'], $afterFirst['invoices'], 'no second invoice');
    assertSame($before['payments'], $afterFirst['payments'], 'no payment mutation');
});

check('2.3. same-key + same-payload replay: identical result, zero additional effect', function () use (&$order1Id, &$afterFirst, $key1): void {
    d6aSetDriver(SG_DRIVER_USER, SG_DRIVER);
    $result = DriverPortalService::deliverOrder(SG_PLAN, $order1Id, $key1, ['recipientName' => 'Shop Owner', 'notes' => 'Left at counter']);

    assertSame('DELIVERED', $result['status'], 'replay result status');

    $afterReplay = sgSnapshot($order1Id);
    assertSame($afterFirst, $afterReplay, 'no field changed by the replay — byte-identical snapshot');
});

check('2.3b. same-key + DIFFERENT payload is a 409 conflict, zero additional effect', function () use (&$order1Id, &$afterFirst, $key1): void {
    d6aSetDriver(SG_DRIVER_USER, SG_DRIVER);
    $threw = false;
    try {
        DriverPortalService::deliverOrder(SG_PLAN, $order1Id, $key1, ['recipientName' => 'A Different Name', 'notes' => 'Left at counter']);
    } catch (\App\Core\HttpException $e) {
        $threw = true;
        assertSame(409, $e->status, 'conflict status code');
    }
    assertTrue($threw, 'a same-key/different-payload replay must throw');

    assertSame($afterFirst, sgSnapshot($order1Id), 'rejected conflict leaves every figure untouched');
});

check('2.4. a NEW key against the already-DELIVERED order is a safe no-op, zero duplicate financial effect', function () use (&$order1Id, &$afterFirst): void {
    d6aSetDriver(SG_DRIVER_USER, SG_DRIVER);
    $newKey = Uuid::v4();
    $result = DriverPortalService::deliverOrder(SG_PLAN, $order1Id, $newKey, ['recipientName' => 'Someone Else', 'notes' => 'Different note entirely']);

    assertSame('DELIVERED', $result['status'], 'new-key-on-delivered result status');

    $after = sgSnapshot($order1Id);
    assertSame($afterFirst, $after, 'a genuinely new key on an already-delivered order changes nothing — no second event, no financial effect');
});

// =============================================================================
// SECTION 3 — Transaction rollback under a controlled failure
// =============================================================================

check('3.1. a failure at delivery_events insertion (AFTER OrderService::transition() has run) rolls back the ENTIRE outer transaction', function (): void {
    $order2Id = ORDER_2;
    $before2 = sgSnapshot($order2Id);
    assertSame('DISPATCHED', $before2['orderStatus'], 'order 2 baseline');

    // A BEFORE INSERT trigger on the SCRATCH database only — never
    // application code, never a protected file, never production — that
    // raises a genuine SQL error for exactly this order's delivery_events
    // insert. Both OrderService::transition() calls (DISPATCHED ->
    // OUT_FOR_DELIVERY -> DELIVERED, with their stock/invoice/target/
    // outstanding side effects and history rows) will already have executed
    // their writes, inside the SAME outer transaction, by the time this
    // fires — proving whether Database::transaction()'s depth-counted
    // commit/rollback actually protects the whole chain, not just the last
    // statement.
    Database::run('DROP TRIGGER IF EXISTS trg_sg_inject_failure');
    Database::run(
        "CREATE TRIGGER trg_sg_inject_failure BEFORE INSERT ON delivery_events
         FOR EACH ROW
         BEGIN
           IF NEW.order_id = '$order2Id' THEN
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected test failure for Phase 6B rollback verification';
           END IF;
         END"
    );

    $threw = false;
    d6aSetDriver(SG_DRIVER_USER, SG_DRIVER);
    try {
        DriverPortalService::deliverOrder(SG_PLAN, $order2Id, Uuid::v4(), ['notes' => 'should never persist']);
    } catch (\Throwable $e) {
        $threw = true;
    } finally {
        Database::run('DROP TRIGGER IF EXISTS trg_sg_inject_failure');
    }
    assertTrue($threw, 'the injected failure must propagate as an exception, not be swallowed');

    $after2 = sgSnapshot($order2Id);
    assertSame($before2, $after2, 'the ENTIRE outer transaction rolled back: order status, delivered_at, status history count, retailer outstanding, target achieved_value, and delivery_events count are all EXACTLY as they were before the attempt — no partial financial commit');
});

// =============================================================================
// SECTION 6 — Failed / Skipped proof
// =============================================================================

check('6.1. Failed records an event only — zero order/financial mutation', function (): void {
    $order3Id = ORDER_3;
    $before3 = sgSnapshot($order3Id);

    d6aSetDriver(SG_DRIVER_USER, SG_DRIVER);
    $key = Uuid::v4();
    $result = DriverPortalService::failOrder(SG_PLAN, $order3Id, $key, 'CUSTOMER_UNAVAILABLE', 'No one at the shop');

    assertSame('DISPATCHED', $result['status'], 'Failed does not move orders.status');

    $after3 = sgSnapshot($order3Id);
    assertSame($before3['orderStatus'], $after3['orderStatus'], 'order status untouched');
    assertSame($before3['deliveredAt'], $after3['deliveredAt'], 'delivered_at untouched');
    assertSame($before3['statusHistory'], $after3['statusHistory'], 'zero new order_status_history rows');
    assertSame($before3['outstanding'], $after3['outstanding'], 'retailer outstanding untouched');
    assertSame($before3['targetAchieved'], $after3['targetAchieved'], 'sales target untouched');
    assertSame($before3['stockMovements'], $after3['stockMovements'], 'stock untouched');
    assertSame($before3['invoices'], $after3['invoices'], 'invoices untouched');
    assertSame($before3['payments'], $after3['payments'], 'payments untouched');
    assertSame(1, $after3['deliveryEvents'], 'exactly one delivery_events row');

    // Repeated deliberate attempt with a NEW key: history preserved, still
    // zero order mutation.
    $key2 = Uuid::v4();
    DriverPortalService::failOrder(SG_PLAN, $order3Id, $key2, 'SHOP_CLOSED', 'Tried again later');
    $after3b = sgSnapshot($order3Id);
    assertSame(2, $after3b['deliveryEvents'], 'a new deliberate attempt with a new key appends a second event');
    assertSame($before3['statusHistory'], $after3b['statusHistory'], 'still zero order mutation after the second attempt');

    // Same-key replay of the SECOND attempt returns the original, no third row.
    DriverPortalService::failOrder(SG_PLAN, $order3Id, $key2, 'SHOP_CLOSED', 'Tried again later');
    $after3c = sgSnapshot($order3Id);
    assertSame(2, $after3c['deliveryEvents'], 'same-key replay does not append a third row');
});

check('6.2. Skipped (no reason given) records an event only — zero order/financial mutation', function (): void {
    $order4Id = ORDER_4;
    $before4 = sgSnapshot($order4Id);

    d6aSetDriver(SG_DRIVER_USER, SG_DRIVER);
    $result = DriverPortalService::skipOrder(SG_PLAN, $order4Id, Uuid::v4(), null, null);

    assertSame('DISPATCHED', $result['status'], 'Skipped does not move orders.status');

    $after4 = sgSnapshot($order4Id);
    assertSame($before4['orderStatus'], $after4['orderStatus'], 'order status untouched');
    assertSame($before4['statusHistory'], $after4['statusHistory'], 'zero new order_status_history rows');
    assertSame($before4['outstanding'], $after4['outstanding'], 'retailer outstanding untouched');
    assertSame($before4['targetAchieved'], $after4['targetAchieved'], 'sales target untouched');
    assertSame($before4['stockMovements'], $after4['stockMovements'], 'stock untouched');
    assertSame($before4['invoices'], $after4['invoices'], 'invoices untouched');
    assertSame($before4['payments'], $after4['payments'], 'payments untouched');
    assertSame(1, $after4['deliveryEvents'], 'exactly one delivery_events row (SKIPPED, reason null)');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
