<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E4 — permanent shortfall closure write path
 * (DeliveryReconciliationService::closeRemaining()). FINAL idempotency
 * model: COMPOSITE UNIQUE KEY (tenant_id, idempotency_key, order_item_id),
 * per the dedicated 7E4 idempotency-blocker audit. The client's own
 * literal idempotencyKey is stored unchanged on every row one logical
 * request inserts — never derived, never hashed.
 *
 * Real-DB, real-code style: every fixture goes through the real write
 * paths (addOrder, transitionToPlanned, dispatchPlan, complete,
 * releaseForReplan, DriverPortalService::deliverOrder,
 * DeliveryReconciliationService::closeRemaining itself).
 *
 * Reuses test_vehicle_plan_release_bootstrap.php's own chain wholesale.
 *
 * Run: php test_delivery_reconciliation_close_remaining.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\DeliveryReconciliationService;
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

/** @return HttpException */
function assertStatus(callable $fn, int $expectedStatus, string $context): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        if ($e->status !== $expectedStatus) {
            throw new \RuntimeException("$context: expected status $expectedStatus, got {$e->status} ({$e->getMessage()})");
        }

        return $e;
    }
    throw new \RuntimeException("$context: expected an HttpException with status $expectedStatus, nothing was thrown");
}

// ---------------------------------------------------------------------
// fixture helpers
// ---------------------------------------------------------------------

/** Real dispatch(qty) -> deliver(deliveredQty) -> complete, single item. Order left OUT_FOR_DELIVERY, plan COMPLETED, active membership still points at it. */
function dcrBaseFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Dcr' . $suffix, 'quantity' => $qty, 'weightPerUnit' => '1.000',
    ]]);
    $itemId = $fixture['itemIds']['Dcr' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning

    $productId = Database::selectOne('SELECT product_id FROM order_items WHERE id = :id', ['id' => $itemId])['product_id'];

    return [
        'orderId' => $fixture['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'],
        'retailerId' => $fixture['retailerId'], 'driverId' => $dispatch['driverId'], 'driverUserId' => $dispatch['driverUserId'],
        'productId' => $productId,
    ];
}

/** Real dispatch(2 items) -> deliver both partially -> complete. */
function dcrMultiItemFixture(string $suffix): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [
        ['productName' => 'DcrA' . $suffix, 'quantity' => '10.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'DcrB' . $suffix, 'quantity' => '8.000', 'weightPerUnit' => '1.000'],
    ]);
    $itemA = $fixture['itemIds']['DcrA' . $suffix];
    $itemB = $fixture['itemIds']['DcrB' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemA => ['delivered' => '4.000', 'rejected' => '0.000'],
        $itemB => ['delivered' => '3.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning

    return [
        'orderId' => $fixture['orderId'], 'itemA' => $itemA, 'itemB' => $itemB, 'planId' => $dispatch['planId'],
        'retailerId' => $fixture['retailerId'], 'driverId' => $dispatch['driverId'], 'driverUserId' => $dispatch['driverUserId'],
    ];
}

function dcrClosureRows(string $orderId): array
{
    return Database::select('SELECT * FROM partial_delivery_closures WHERE order_id = :o ORDER BY order_item_id ASC', ['o' => $orderId]);
}

// =====================================================================
// 43. Full closure test
// =====================================================================

check('43. full closure: ordered 10, delivered 6, close 4 -> closed 4, remaining 0, CLOSED_WITH_SHORTFALL, order OUT_FOR_DELIVERY, zero stock/invoice/payment mutation', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t43');

    $stockBefore = Database::selectOne('SELECT stock_qty FROM products WHERE id = :id', ['id' => $f['productId']])['stock_qty'];
    $invoiceCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]);
    $movementCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $f['orderId']]);
    $retailerBefore = Database::selectOne('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $f['retailerId']]);
    $paymentCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE retailer_id = :r', ['r' => $f['retailerId']]);

    drcSetAdmin();
    $result = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Shop refused remainder permanently', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '4'],
    ], Uuid::v4());

    assertSame(4.0, $result['closedQtyTotal'], 'closed total 4');
    assertSame(0.0, $result['remainingQtyTotal'], 'remaining 0');
    assertSame('CLOSED_WITH_SHORTFALL', $result['resolutionState'], 'resolutionState correct');
    assertSame(1, count($result['closedItems']), 'one closed item in response');
    assertSame(4.0, $result['closedItems'][0]['closedQty'], 'closedItems closedQty correct');
    assertSame(0.0, $result['closedItems'][0]['remainingAfter'], 'closedItems remainingAfter correct');

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'order status unchanged, never DELIVERED');

    $stockAfter = Database::selectOne('SELECT stock_qty FROM products WHERE id = :id', ['id' => $f['productId']])['stock_qty'];
    assertSame($stockBefore, $stockAfter, 'stock_qty unchanged');
    $movementCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame($movementCountBefore, $movementCountAfter, 'stock_movements unchanged');
    $invoiceCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame($invoiceCountBefore, $invoiceCountAfter, 'invoices unchanged');
    $retailerAfter = Database::selectOne('SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $f['retailerId']]);
    assertSame($retailerBefore, $retailerAfter, 'retailer outstanding unchanged');
    $paymentCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE retailer_id = :r', ['r' => $f['retailerId']]);
    assertSame($paymentCountBefore, $paymentCountAfter, 'payments unchanged');

    $rows = dcrClosureRows($f['orderId']);
    assertSame(1, count($rows), 'exactly one closure row');
    assertSame(null, $rows[0]['reversed_at'], 'not reversed');
});

// =====================================================================
// 44. Multi-item atomic test
// =====================================================================

check('44. multi-item atomic: 2 items closed in one request, same literal idempotencyKey on both rows, both commit', function () {
    drcSeedBase();
    $f = dcrMultiItemFixture('t44');
    $key = Uuid::v4();

    drcSetAdmin();
    $result = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Multi-item closure', [
        ['orderItemId' => $f['itemA'], 'closeQty' => '2'],
        ['orderItemId' => $f['itemB'], 'closeQty' => '1'],
    ], $key);

    assertSame(3.0, $result['closedQtyTotal'], 'closed total 3 (2+1)');
    assertSame(2, count($result['closedItems']), 'two closed items in response');

    $rows = dcrClosureRows($f['orderId']);
    assertSame(2, count($rows), 'exactly two closure rows');
    assertSame($key, $rows[0]['idempotency_key'], 'row A carries the LITERAL client key');
    assertSame($key, $rows[1]['idempotency_key'], 'row B carries the SAME literal client key');
    assertSame($rows[0]['request_fingerprint'], $rows[1]['request_fingerprint'], 'both rows share the same request_fingerprint');
});

// =====================================================================
// 46-50. Idempotency / retry semantics
// =====================================================================

check('46. same-key/same-payload retry: same number of closure rows, no new audit, same logical response', function () {
    drcSeedBase();
    $f = dcrMultiItemFixture('t46');
    $key = Uuid::v4();
    $items = [
        ['orderItemId' => $f['itemA'], 'closeQty' => '2'],
        ['orderItemId' => $f['itemB'], 'closeQty' => '1'],
    ];

    drcSetAdmin();
    $auditCountBefore = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'delivery_remaining_closed' AND entity_id = :o", ['o' => $f['orderId']]);
    $r1 = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Repeatable reason', $items, $key);
    $auditCountAfterFirst = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'delivery_remaining_closed' AND entity_id = :o", ['o' => $f['orderId']]);
    assertSame($auditCountBefore + 1, $auditCountAfterFirst, 'exactly one audit row after the first request');

    $r2 = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Repeatable reason', $items, $key);
    $auditCountAfterSecond = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'delivery_remaining_closed' AND entity_id = :o", ['o' => $f['orderId']]);

    assertSame($auditCountAfterFirst, $auditCountAfterSecond, 'no new audit row on replay');
    assertSame($r1['closedQtyTotal'], $r2['closedQtyTotal'], 'same logical response');
    assertSame(2, count(dcrClosureRows($f['orderId'])), 'still exactly two closure rows total, not four');
});

check('47. shrunk retry (same key, item B omitted on retry): direct lookup discovers BOTH original A+B rows, then 409 -- proves the reconstruction weakness of the old derived-key design is gone', function () {
    drcSeedBase();
    $f = dcrMultiItemFixture('t47');
    $key = Uuid::v4();

    drcSetAdmin();
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Original reason', [
        ['orderItemId' => $f['itemA'], 'closeQty' => '2'],
        ['orderItemId' => $f['itemB'], 'closeQty' => '1'],
    ], $key);

    $e = assertStatus(function () use ($f, $key) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Original reason', [
            ['orderItemId' => $f['itemA'], 'closeQty' => '2'],
        ], $key);
    }, 409, 'shrunk retry (A only) under the same key must conflict, not silently succeed with a partial view');

    assertTrue(str_contains($e->getMessage(), 'different request'), 'clear conflict message: ' . $e->getMessage());
    assertSame(2, count(dcrClosureRows($f['orderId'])), 'still exactly the original two rows -- no new row inserted by the rejected shrunk retry');
});

check('48. expanded retry (same key, item B added on retry): 409, no new rows', function () {
    drcSeedBase();
    $f = dcrMultiItemFixture('t48');
    $key = Uuid::v4();

    drcSetAdmin();
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Original reason', [
        ['orderItemId' => $f['itemA'], 'closeQty' => '2'],
    ], $key);

    assertStatus(function () use ($f, $key) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Original reason', [
            ['orderItemId' => $f['itemA'], 'closeQty' => '2'],
            ['orderItemId' => $f['itemB'], 'closeQty' => '1'],
        ], $key);
    }, 409, 'expanded retry (A+B) under a key already used for A-only must conflict');

    assertSame(1, count(dcrClosureRows($f['orderId'])), 'still exactly the original one row');
});

check('49. changed-qty retry (same key, same items, different closeQty): 409, no new rows', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t49');
    $key = Uuid::v4();

    drcSetAdmin();
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Reason', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '2'],
    ], $key);

    assertStatus(function () use ($f, $key) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Reason', [
            ['orderItemId' => $f['itemId'], 'closeQty' => '3'],
        ], $key);
    }, 409, 'same key, different closeQty must conflict');

    assertSame(1, count(dcrClosureRows($f['orderId'])), 'still exactly one row, qty unchanged');
    assertSame('2.000', (string) dcrClosureRows($f['orderId'])[0]['qty'], 'original qty untouched');
});

check('50. changed-reason retry (same key, same items/qty, different reason): 409, no new rows', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t50');
    $key = Uuid::v4();

    drcSetAdmin();
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Reason A', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '2'],
    ], $key);

    assertStatus(function () use ($f, $key) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Reason B', [
            ['orderItemId' => $f['itemId'], 'closeQty' => '2'],
        ], $key);
    }, 409, 'same key, different reason must conflict');

    assertSame(1, count(dcrClosureRows($f['orderId'])), 'still exactly one row');
});

// =====================================================================
// 12/CORRUPT. Corrupt mixed fingerprint defense
// =====================================================================

check('CORRUPT. rows sharing one (tenant,key) with disagreeing request_fingerprint values -- fail hard, never guess', function () {
    drcSeedBase();
    $f = dcrMultiItemFixture('tcx');
    $key = Uuid::v4();

    // Structurally impossible via the real write path (closeRemaining()
    // always stores the SAME fingerprint on every row of one request) --
    // constructed directly here, the same "construct the edge case
    // directly when the real write path can't reach it yet" technique
    // used throughout this project for defense-in-depth proofs.
    drcSetAdmin();
    drcSeedClosure($f['orderId'], $f['itemA'], '1.000', ['idempotency_key' => $key, 'request_fingerprint' => hash('sha256', 'fingerprint-one')]);
    drcSeedClosure($f['orderId'], $f['itemB'], '1.000', ['idempotency_key' => $key, 'request_fingerprint' => hash('sha256', 'fingerprint-two')]);

    $e = assertStatus(function () use ($f, $key) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Any reason', [
            ['orderItemId' => $f['itemA'], 'closeQty' => '1'],
        ], $key);
    }, 409, 'mixed fingerprints under one key must fail hard');
    assertTrue(str_contains($e->getMessage(), 'inconsistent'), 'message identifies the inconsistency: ' . $e->getMessage());
});

// =====================================================================
// 51. Multiple logical closures — new key each time
// =====================================================================

check('51. multiple logical closures on the same item, each its own new idempotency key: activeClosedQty sums both', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t51', '10.000', '2.000');

    drcSetAdmin();
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'First closure', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '3'],
    ], Uuid::v4());
    $result = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Second closure', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '2'],
    ], Uuid::v4());

    assertSame(5.0, $result['closedQtyTotal'], 'closed total sums both closures (3+2)');
    assertSame(3.0, $result['remainingQtyTotal'], 'remaining correct (10-2-5)');
    assertSame(2, count(dcrClosureRows($f['orderId'])), 'two distinct append-only rows, different idempotency keys');
});

// =====================================================================
// 52-53. Release/replan interaction
// =====================================================================

check('52. partial closure then release: remaining 3 released, eligible preview shows 3, Plan B snapshot 3', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t52');

    drcSetAdmin();
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'Partial close before release', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '1'],
    ], Uuid::v4());

    $release = VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Release residual', Uuid::v4());
    assertSame(3.0, $release['remainingQuantity'], 'releaseForReplan releases only the post-closure residual (10-6-1=3)');

    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    $membership = Database::selectOne('SELECT id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o', ['p' => $planB['id'], 'o' => $f['orderId']]);
    $snapshot = Database::selectOne('SELECT planned_qty FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membership['id']]);
    assertSame('3.000', (string) $snapshot['planned_qty'], 'Plan B snapshot uses the post-closure residual (3), not the pre-closure remainder (4)');
});

check('53. release then close (no active plan): remaining 3, eligible preview 3', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t53');

    drcSetAdmin();
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Release first', Uuid::v4());

    $result = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Close after release, no active plan', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '1'],
    ], Uuid::v4());

    assertSame(3.0, $result['remainingQtyTotal'], 'remaining 3: release does not change the global remaining (still 4), the subsequent close(1) reduces it to 3');
});

// =====================================================================
// 54. Active plan block tests
// =====================================================================

check('54a. active DRAFT plan blocks closure (409, no row)', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t54a');
    drcSetAdmin();
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Release', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $e = assertStatus(function () use ($f) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Attempt while DRAFT active', [
            ['orderItemId' => $f['itemId'], 'closeQty' => '1'],
        ], Uuid::v4());
    }, 409, 'DRAFT active plan must block closure');
    assertTrue(str_contains($e->getMessage(), 'DRAFT'), 'message names the status: ' . $e->getMessage());
    assertSame(0, count(dcrClosureRows($f['orderId'])), 'no closure row inserted');
});

check('54b. active PLANNED plan blocks closure (409, no row)', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t54b');
    drcSetAdmin();
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Release', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);

    $e = assertStatus(function () use ($f) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Attempt while PLANNED active', [
            ['orderItemId' => $f['itemId'], 'closeQty' => '1'],
        ], Uuid::v4());
    }, 409, 'PLANNED active plan must block closure');
    assertTrue(str_contains($e->getMessage(), 'PLANNED'), 'message names the status: ' . $e->getMessage());
});

check('54c. active DISPATCHED plan blocks closure (409, no row) -- and a Driver-writable plan can never legally be closed concurrently', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t54c');
    drcSetAdmin();
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Release', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $f['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);
    VehiclePlanService::transitionToPlanned($planB['id']);
    VehiclePlanService::dispatchPlan($planB['id']);

    $e = assertStatus(function () use ($f) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Attempt while DISPATCHED active', [
            ['orderItemId' => $f['itemId'], 'closeQty' => '1'],
        ], Uuid::v4());
    }, 409, 'DISPATCHED active plan must block closure');
    assertTrue(str_contains($e->getMessage(), 'DISPATCHED'), 'message names the status: ' . $e->getMessage());

    // Driver CAN still write against this exact same DISPATCHED plan --
    // proving the block is real and the order was genuinely still
    // Driver-actionable at the moment closure was correctly rejected.
    Auth::set(['id' => $f['driverUserId'], 'tenant_id' => D6A_TENANT_A, 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $delivered = \App\Domain\DriverPortalService::deliverOrder($planB['id'], $f['orderId'], Uuid::v4(), [
        'items' => [['orderItemId' => $f['itemId'], 'deliveredQty' => '1', 'rejectedQty' => '0']],
    ]);
    assertTrue(isset($delivered['orderId']), 'Driver delivery on the still-DISPATCHED plan succeeds -- closure never raced it, it was correctly refused up front');
});

check('54d. COMPLETED active plan allows closure -- no release required first', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t54d');

    drcSetAdmin();
    $result = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Close directly against COMPLETED active plan', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '2'],
    ], Uuid::v4());
    assertSame(2.0, $result['closedQtyTotal'], 'closure succeeds while the active plan is COMPLETED, no release needed first');
});

check('54e. no active membership allows closure', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t54e');
    drcSetAdmin();
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Release', Uuid::v4());

    $result = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Close with no active membership', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '1'],
    ], Uuid::v4());
    assertSame(1.0, $result['closedQtyTotal'], 'closure succeeds when the order has been released and not yet re-added');
});

// =====================================================================
// 55-56. Concurrency
// =====================================================================

const DCR_PORT = 8115;
const DCR_BASE = 'http://127.0.0.1:' . DCR_PORT;

function dcrStartServer(): mixed
{
    $process = proc_open(
        sprintf('exec php -S 127.0.0.1:%d %s', DCR_PORT, escapeshellarg(__DIR__ . '/test_delivery_reconciliation_close_remaining_router.php')),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, __DIR__
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Could not start php -S server');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $ch = curl_init(DCR_BASE . '/orders/x/delivery-reconciliation');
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
        proc_terminate($process);
        throw new \RuntimeException('Server did not become ready');
    }

    return $process;
}

function dcrCloseHandle(string $orderId, array $items, string $reason, string $idempotencyKey): \CurlHandle
{
    $ch = curl_init(DCR_BASE . '/orders/' . $orderId . '/delivery-reconciliation/close-remaining');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A,
            'X-Test-User: ' . D6A_ADMIN_ID,
        ],
        CURLOPT_POSTFIELDS => json_encode(['reason' => $reason, 'items' => $items, 'idempotencyKey' => $idempotencyKey], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

check('55. concurrent closure, different idempotency keys, remaining 2, both request 2: exactly one succeeds, no negative remaining', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t55', '8.000', '6.000'); // remaining = 2
    $process = dcrStartServer();

    try {
        $h1 = dcrCloseHandle($f['orderId'], [['orderItemId' => $f['itemId'], 'closeQty' => '2']], 'Reason 1', Uuid::v4());
        $h2 = dcrCloseHandle($f['orderId'], [['orderItemId' => $f['itemId'], 'closeQty' => '2']], 'Reason 2', Uuid::v4());

        $mh = curl_multi_init();
        curl_multi_add_handle($mh, $h1);
        curl_multi_add_handle($mh, $h2);
        $active = null;
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh);
            }
        } while ($active && $status === CURLM_OK);
        $s1 = curl_getinfo($h1, CURLINFO_HTTP_CODE);
        $s2 = curl_getinfo($h2, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $h1);
        curl_multi_remove_handle($mh, $h2);
        curl_multi_close($mh);

        $successes = (int) ($s1 === 200) + (int) ($s2 === 200);
        assertSame(1, $successes, "exactly one of the two concurrent closures succeeded (statuses: $s1, $s2)");

        $rows = dcrClosureRows($f['orderId']);
        assertSame(1, count($rows), 'exactly one closure row committed');
        assertSame('2.000', (string) $rows[0]['qty'], 'the single committed row is exactly 2, no double-close');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

check('56. concurrent SAME literal idempotency key, identical multi-item payload: one logical closure, second resolves as idempotent replay', function () {
    drcSeedBase();
    $f = dcrMultiItemFixture('t56');
    $process = dcrStartServer();

    try {
        $key = Uuid::v4();
        $items = [
            ['orderItemId' => $f['itemA'], 'closeQty' => '1'],
            ['orderItemId' => $f['itemB'], 'closeQty' => '1'],
        ];
        $h1 = dcrCloseHandle($f['orderId'], $items, 'Same reason', $key);
        $h2 = dcrCloseHandle($f['orderId'], $items, 'Same reason', $key);

        $mh = curl_multi_init();
        curl_multi_add_handle($mh, $h1);
        curl_multi_add_handle($mh, $h2);
        $active = null;
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh);
            }
        } while ($active && $status === CURLM_OK);
        $s1 = curl_getinfo($h1, CURLINFO_HTTP_CODE);
        $s2 = curl_getinfo($h2, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $h1);
        curl_multi_remove_handle($mh, $h2);
        curl_multi_close($mh);

        // Both requests are the SAME logical action -- both must report
        // success (200), one via the real write, the other via idempotent
        // replay (after serializing on the order-row lock).
        assertSame(200, $s1, 'first request succeeds');
        assertSame(200, $s2, 'second (same-key) request succeeds via idempotent replay, not a conflict');

        assertSame(2, count(dcrClosureRows($f['orderId'])), 'exactly two rows (one per item), never four');
        $auditCount = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'delivery_remaining_closed' AND entity_id = :o", ['o' => $f['orderId']]);
        assertSame(1, $auditCount, 'exactly one audit row for the one logical request');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

// =====================================================================
// 57. Multi-item failure atomicity
// =====================================================================

check('57. multi-item failure atomicity: one valid item + one over-close -> zero rows committed', function () {
    drcSeedBase();
    $f = dcrMultiItemFixture('t57'); // A remaining 6, B remaining 5

    drcSetAdmin();
    assertStatus(function () use ($f) {
        DeliveryReconciliationService::closeRemaining($f['orderId'], 'Mixed valid/invalid', [
            ['orderItemId' => $f['itemA'], 'closeQty' => '2'],   // valid
            ['orderItemId' => $f['itemB'], 'closeQty' => '999'], // over-close
        ], Uuid::v4());
    }, 422, 'over-close on item B must reject the whole request');

    assertSame(0, count(dcrClosureRows($f['orderId'])), 'zero closure rows -- item A was never committed despite being individually valid');
});

// =====================================================================
// 58. Decimal exactness
// =====================================================================

check('58. exact decimals: remaining 2.500, close 1.250, remaining after 1.250', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t58', '10.000', '7.500'); // remaining 2.500

    drcSetAdmin();
    $result = DeliveryReconciliationService::closeRemaining($f['orderId'], 'Exact decimal close', [
        ['orderItemId' => $f['itemId'], 'closeQty' => '1.250'],
    ], Uuid::v4());
    assertSame(1.25, $result['remainingQtyTotal'], 'remaining after is exactly 1.250, no float drift');

    $rows = dcrClosureRows($f['orderId']);
    assertSame('2.500', (string) $rows[0]['remaining_before'], 'remaining_before stored exactly');
    assertSame('1.250', (string) $rows[0]['remaining_after'], 'remaining_after stored exactly');
});

// =====================================================================
// 59. Tenant isolation
// =====================================================================

check('59. tenant isolation: cross-tenant item rejected; cross-tenant same idempotency key allowed independently', function () {
    drcSeedBase();
    $fA = dcrBaseFixture('t59a');

    drcSetAdmin(D6A_TENANT_B);
    $fixtureB = drcSeedOrderWithItems('t59b', [['productName' => 'T59B', 'quantity' => '5.000']], ['tenant_id' => D6A_TENANT_B]);
    $itemB = $fixtureB['itemIds']['T59B'];

    // Cross-tenant item id used against Tenant A's own order -- rejected.
    drcSetAdmin();
    assertStatus(function () use ($fA, $itemB) {
        DeliveryReconciliationService::closeRemaining($fA['orderId'], 'Cross-tenant attempt', [
            ['orderItemId' => $itemB, 'closeQty' => '1'],
        ], Uuid::v4());
    }, 422, 'a Tenant B order_item_id must be rejected against a Tenant A order');
    assertSame(0, count(dcrClosureRows($fA['orderId'])), 'no row inserted');

    // Same literal idempotency key reused independently by a DIFFERENT
    // tenant is allowed -- uniqueness begins with tenant_id.
    $sharedKey = Uuid::v4();
    drcSetAdmin();
    $resultA = DeliveryReconciliationService::closeRemaining($fA['orderId'], 'Tenant A close', [
        ['orderItemId' => $fA['itemId'], 'closeQty' => '1'],
    ], $sharedKey);
    assertSame(1.0, $resultA['closedQtyTotal'], 'Tenant A closure with this key succeeds');

    drcSetAdmin(D6A_TENANT_B);
    Database::update('orders', ['status' => 'OUT_FOR_DELIVERY'], 'id = :id', ['id' => $fixtureB['orderId']]);
    // Tenant B has no active-plan history for this order at all, so the
    // active-plan precondition (no active membership => allowed) is
    // satisfied trivially; this proves the SAME literal key value does not
    // collide across tenants.
    $resultB = DeliveryReconciliationService::closeRemaining($fixtureB['orderId'], 'Tenant B close', [
        ['orderItemId' => $itemB, 'closeQty' => '1'],
    ], $sharedKey);
    assertSame(1.0, $resultB['closedQtyTotal'], 'Tenant B closure with the SAME literal key independently succeeds');
});

// =====================================================================
// 60-61. Closure history read
// =====================================================================

check('60. GET-equivalent (forOrder) closures[] includes each child closure row once, no idempotency/fingerprint leakage', function () {
    drcSeedBase();
    $f = dcrMultiItemFixture('t60');
    drcSetAdmin();
    DeliveryReconciliationService::closeRemaining($f['orderId'], 'History test reason', [
        ['orderItemId' => $f['itemA'], 'closeQty' => '1'],
        ['orderItemId' => $f['itemB'], 'closeQty' => '2'],
    ], Uuid::v4());

    $reconciliation = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(2, count($reconciliation['closures']), 'two closure history entries');
    foreach ($reconciliation['closures'] as $closure) {
        assertTrue(!array_key_exists('idempotencyKey', $closure), 'no idempotencyKey leaked');
        assertTrue(!array_key_exists('requestFingerprint', $closure), 'no requestFingerprint leaked');
        assertTrue(array_key_exists('id', $closure) && array_key_exists('closedByUserName', $closure) && array_key_exists('reversedAt', $closure), 'expected fields present');
    }
});

check('61. reversed closure rows still appear in history with reversedAt populated; active closed total excludes them', function () {
    drcSeedBase();
    $f = dcrBaseFixture('t61');
    drcSetAdmin();

    // Direct fixture-level reversal -- 7E4 ships no reversal endpoint, so
    // this is constructed directly, matching the established "construct
    // the edge case directly" technique.
    $row = drcSeedClosure($f['orderId'], $f['itemId'], '2.000');
    Database::update('partial_delivery_closures', [
        'reversed_at' => \App\Support\Clock::utc(), 'reversed_by_user_id' => D6A_ADMIN_ID, 'reversal_reason' => 'Reversed for test',
    ], 'id = :id', ['id' => $row['id']]);

    $reconciliation = DeliveryReconciliationService::forOrder($f['orderId']);
    assertSame(1, count($reconciliation['closures']), 'reversed row still present in history');
    assertTrue($reconciliation['closures'][0]['reversedAt'] !== null, 'reversedAt populated in history');
    assertSame(0.0, $reconciliation['closedQtyTotal'], 'active closedQtyTotal excludes the reversed row entirely');
    assertSame(4.0, $reconciliation['remainingQtyTotal'], 'remaining unaffected by the reversed closure (10-6=4)');
});

// =====================================================================
// 62. Option C cleanup verification
// =====================================================================

check('62. no derived-key idempotency helper remains in production application code', function () {
    $source = file_get_contents(__DIR__ . '/src/Domain/DeliveryReconciliationService.php');
    assertTrue(!str_contains($source, 'deriveClosureRowKey'), 'deriveClosureRowKey() must not exist anywhere in the file');
    assertTrue(!preg_match('/hash\(.sha256., \$idempotencyKey \. .:. \./', $source), 'no hashing of (client key + item id) for idempotency storage');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
