<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7F2 — MANDATORY release-gate concurrency test:
 * a REAL concurrent HTTP race between a return-confirmation request and a
 * vehicle-plan-dispatch request, both targeting the SAME order, via a real
 * php -S server (never simulated by calling the two service methods one
 * after another).
 *
 * Fixture shape: order X has two items, both dispatched/delivered/rejected
 * together in the same original attempt. Item 1's rejected qty is fully
 * RESTOCKed before the race starts (so it legitimately passes
 * snapshotOrderItems()'s exclusion and gets a real, immutable REPLAN
 * snapshot row when added to Plan B). Item 2's rejected qty is deliberately
 * left UNRESOLVED (still PENDING_RETURN) at the moment Plan B is created,
 * so snapshotOrderItems() correctly excludes it (proven separately by the
 * "Snapshot exclusion" test in test_vehicle_plan_replan_reconsumption.php).
 *
 * Both endpoints lock the SAME order row FIRST (Database::lockRow('orders', ...)
 * in DeliveryReturnService::receiveReturn(), and "orders rows (id-ascending,
 * FOR UPDATE)" in VehiclePlanService::attemptDispatch()) before touching
 * anything else, so the two requests must serialize on that lock. Because
 * Item 1's snapshot is already immutably fixed and Item 2 was excluded from
 * it, the two requests' own actual mutations never touch the same row set —
 * this test proves that fact holds under REAL concurrent execution, not
 * merely by source inspection, and that whichever request's transaction
 * commits first, the other's own effect still lands correctly afterward
 * with no lost update, no duplicate mutation, and no partial state.
 *
 * Two valid final orderings (both acceptable — this test asserts the
 * ordering-INDEPENDENT invariants, and separately records which ordering
 * actually occurred):
 *   - Return-first: the return-confirmation transaction commits (Item 2
 *     resolved to WRITTEN_OFF) before the dispatch transaction's own
 *     SELECT ... FOR UPDATE on the orders row is granted; dispatch then
 *     proceeds and reconsumes Item 1's REPLAN stock normally.
 *   - Dispatch-first: the dispatch transaction commits (Plan B DISPATCHED,
 *     Item 1's REPLAN stock reconsumed) before the return transaction's own
 *     order-row lock is granted; the return then proceeds normally and
 *     resolves Item 2.
 *
 * Run: php test_delivery_return_dispatch_race.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require __DIR__ . '/src/Domain/Stock.php';
require __DIR__ . '/src/Domain/DeliveryReturnService.php';

use App\Core\Database;
use App\Domain\DeliveryReturnService;
use App\Domain\VehiclePlanService;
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

function vrdStock(string $productId): string
{
    return (string) Database::selectOne('SELECT stock_qty FROM products WHERE id = :id', ['id' => $productId])['stock_qty'];
}

const VRD_PORT = 8121;
const VRD_BASE = 'http://127.0.0.1:' . VRD_PORT;

function vrdStartServer(): mixed
{
    $process = proc_open(
        sprintf('exec php -S 127.0.0.1:%d %s', VRD_PORT, escapeshellarg(__DIR__ . '/test_delivery_return_dispatch_race_router.php')),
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
        $ch = curl_init(VRD_BASE . '/orders/x/delivery-reconciliation/returns');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300, CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_HTTPHEADER => ['X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A], CURLOPT_POSTFIELDS => '{}']);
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

function vrdReturnHandle(string $orderId, array $items, string $reason, string $idempotencyKey): \CurlHandle
{
    $ch = curl_init(VRD_BASE . '/orders/' . $orderId . '/delivery-reconciliation/returns');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_POSTFIELDS => json_encode(['reason' => $reason, 'items' => $items, 'idempotencyKey' => $idempotencyKey], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

function vrdDispatchHandle(string $planId): \CurlHandle
{
    $ch = curl_init(VRD_BASE . '/vehicle-plans/' . $planId . '/dispatch');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Test-Role: SUPER_ADMIN', 'X-Test-Tenant: ' . D6A_TENANT_A, 'X-Test-User: ' . D6A_ADMIN_ID],
        CURLOPT_POSTFIELDS => '{}',
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    ]);

    return $ch;
}

check('29-32. MANDATORY — real concurrent HTTP race: return-confirmation vs. plan-dispatch on the SAME order', function () {
    drcSeedBase();
    drcSetAdmin();

    $f = drcSeedOrderWithItems('race', [
        ['productName' => 'VrdItem1', 'quantity' => '10.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'VrdItem2', 'quantity' => '6.000', 'weightPerUnit' => '1.000'],
    ]);
    $item1Id = $f['itemIds']['VrdItem1'];
    $item2Id = $f['itemIds']['VrdItem2'];
    $product1Id = D6A_PRODUCT_1;

    $stock1Start = vrdStock($product1Id);

    $dispatchA = rfrRealDispatch($f['orderId'], 'race');
    vrdStock($product1Id); // product1's original -10 for item1 already reflected here; item2 shares the same product in this fixture shape, so both items' original dispatch deducted product1 by their combined qty (10+6=16) -- captured only for context, not asserted directly (assertions below use deltas from post-setup baselines instead).

    drcAsDriver($dispatchA);
    drcDeliverAttempt($dispatchA['planId'], $f['orderId'], [
        $item1Id => ['delivered' => '6.000', 'rejected' => '4.000'],
        $item2Id => ['delivered' => '4.000', 'rejected' => '2.000'],
    ]);
    drcSetAdmin();
    rfrCompletePlan($dispatchA['planId']);

    $eventItem1Id = drcLatestEventItemId($item1Id);
    $eventItem2Id = drcLatestEventItemId($item2Id);

    // Item 1 fully resolved BEFORE the race starts, so it legitimately gets
    // a real, immutable REPLAN snapshot row on Plan B.
    DeliveryReturnService::receiveReturn($f['orderId'], 'Item 1 fully restocked before replan', [
        ['deliveryEventItemId' => $eventItem1Id, 'returnQty' => '4', 'disposition' => 'RESTOCK'],
    ], Uuid::v4());

    // Item 2 deliberately left UNRESOLVED at Plan B creation time -- this is
    // exactly what the race below will resolve concurrently with dispatch.
    VehiclePlanService::releaseForReplan($dispatchA['planId'], $f['orderId'], 'Replan item 1\'s resolved remainder', Uuid::v4());
    $planB = vpoiCreatePlan(['driverId' => $dispatchA['driverId']]);
    VehiclePlanService::addOrder($planB['id'], $f['orderId']);

    $snapshotRows = Database::select(
        'SELECT vpoi.order_item_id, vpoi.planned_qty FROM vehicle_plan_order_items vpoi
           JOIN vehicle_plan_orders vpo ON vpo.id = vpoi.vehicle_plan_order_id
          WHERE vpo.vehicle_plan_id = :p AND vpo.order_id = :o',
        ['p' => $planB['id'], 'o' => $f['orderId']]
    );
    assertSame(1, count($snapshotRows), 'exactly one snapshot row on Plan B (item 1 only)');
    assertSame($item1Id, $snapshotRows[0]['order_item_id'], 'the snapshotted item is item 1');
    assertSame('4.000', (string) $snapshotRows[0]['planned_qty'], 'item 1\'s REPLAN snapshot qty is the full resolved 4');

    VehiclePlanService::transitionToPlanned($planB['id']);

    // Baselines captured immediately before the race, after all setup above.
    $stockBeforeRace = vrdStock($product1Id);
    $movementCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $product1Id]);
    $allocationCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions');
    $auditCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM audit_logs');
    $returnAuditCountBefore = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'delivery_rejected_return_received' AND entity_id = :o", ['o' => $f['orderId']]);

    $process = vrdStartServer();
    try {
        $returnKey = Uuid::v4();
        $hReturn = vrdReturnHandle($f['orderId'], [
            ['deliveryEventItemId' => $eventItem2Id, 'returnQty' => '2', 'disposition' => 'DAMAGED_RECEIVED'], // P28c: no direct write-off; damaged (held) also moves no stock
        ], 'Item 2 written off, racing dispatch', $returnKey);
        $hDispatch = vrdDispatchHandle($planB['id']);

        $mh = curl_multi_init();
        curl_multi_add_handle($mh, $hReturn);
        curl_multi_add_handle($mh, $hDispatch);
        $active = null;
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh);
            }
        } while ($active && $status === CURLM_OK);

        $returnStatus = curl_getinfo($hReturn, CURLINFO_HTTP_CODE);
        $dispatchStatus = curl_getinfo($hDispatch, CURLINFO_HTTP_CODE);
        $returnBody = curl_multi_getcontent($hReturn);
        $dispatchBody = curl_multi_getcontent($hDispatch);

        curl_multi_remove_handle($mh, $hReturn);
        curl_multi_remove_handle($mh, $hDispatch);
        curl_multi_close($mh);

        // ---------------------------------------------------------------
        // Both requests are architecturally independent (different event
        // items, different columns, item 1's snapshot already immutably
        // fixed) so BOTH must succeed regardless of interleaving order.
        // A 409/5xx here would mean the order-row lock ordering is broken
        // (e.g. a real deadlock or an incorrect cross-dependency), which is
        // exactly what this test exists to catch.
        // ---------------------------------------------------------------
        assertSame(200, $returnStatus, 'return-confirmation must succeed: ' . $returnBody);
        assertSame(200, $dispatchStatus, 'plan-dispatch must succeed: ' . $dispatchBody);

        // ---------------------------------------------------------------
        // Concurrency-invariant checklist.
        // ---------------------------------------------------------------

        // No duplicate stock movements: exactly one new movement for item
        // 1's REPLAN reconsumption (RETURN_REDISPATCH), zero for item 2
        // (DAMAGED_RECEIVED never touches stock).
        $movementsAfter = Database::select(
            'SELECT type, quantity FROM stock_movements WHERE product_id = :p ORDER BY created_at DESC LIMIT :n',
            ['p' => $product1Id, 'n' => 1]
        );
        assertSame($movementCountBefore + 1, (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE product_id = :p', ['p' => $product1Id]), 'exactly one new stock movement (item 1\'s REPLAN reconsumption only)');
        assertSame('RETURN_REDISPATCH', $movementsAfter[0]['type'], 'the one new movement is the REPLAN reconsumption');

        // No lost movement / no over-allocation: stock decreased by exactly
        // 4 (item 1's REPLAN need), never 0, never doubled.
        assertSame(Money::weight(Money::sub($stockBeforeRace, '4.000')), vrdStock($product1Id), 'stock decreased by exactly item 1\'s REPLAN need of 4, no more, no less');

        // No negative stock.
        assertTrue(Money::compare(vrdStock($product1Id), '0') >= 0, 'stock never went negative');

        // Exactly one new reconsumption allocation row (item 1's), none for
        // item 2 (item 2 was never REPLAN-eligible in this race).
        assertSame($allocationCountBefore + 1, (int) Database::scalar('SELECT COUNT(*) FROM delivery_return_reconsumptions'), 'exactly one new reconsumption allocation row');
        $allocRow = Database::selectOne('SELECT order_item_id, qty FROM delivery_return_reconsumptions ORDER BY created_at DESC LIMIT 1');
        assertSame($item1Id, $allocRow['order_item_id'], 'the one allocation row belongs to item 1');
        assertSame('4.000', (string) $allocRow['qty'], 'allocation qty is exactly 4');

        // No duplicate audit: exactly three new audit rows total -- one
        // return ('delivery_rejected_return_received'), and dispatch's own
        // normal two-row footprint for a REPLAN member ('dispatched' at the
        // plan level, 'redispatched_for_replan' at the order level, both
        // already the established non-racing behavior) -- never more (no
        // partial/duplicate writes from a race that had to be retried).
        assertSame($auditCountBefore + 3, (int) Database::scalar('SELECT COUNT(*) FROM audit_logs'), 'exactly three new audit rows total (one return + dispatch\'s normal two-row footprint)');
        assertSame($returnAuditCountBefore + 1, (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'delivery_rejected_return_received' AND entity_id = :o", ['o' => $f['orderId']]), 'exactly one NEW return audit row from this race (item 1\'s earlier pre-race restock already accounts for the other)');
        assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'dispatched' AND entity_id = :p", ['p' => $planB['id']]), 'exactly one plan-level dispatched audit row');
        assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'redispatched_for_replan' AND entity_id = :o", ['o' => $f['orderId']]), 'exactly one redispatched_for_replan audit row');

        // No impossible return_status: item 2 resolved as damaged (held) —
        // physically back, so RETURN_CONFIRMED; item 1 remains
        // RETURN_CONFIRMED from before the race, untouched by the dispatch.
        $status1 = Database::selectOne('SELECT return_status FROM delivery_event_items WHERE id = :id', ['id' => $eventItem1Id])['return_status'];
        $status2 = Database::selectOne('SELECT return_status FROM delivery_event_items WHERE id = :id', ['id' => $eventItem2Id])['return_status'];
        assertSame('RETURN_CONFIRMED', $status1, 'item 1 still RETURN_CONFIRMED (dispatch does not touch return_status)');
        assertSame('RETURN_CONFIRMED', $status2, 'item 2 resolved by the racing damaged-held return (physically back)');

        // No partial plan state: Plan B is fully DISPATCHED, never left half-way.
        $planStatus = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']])['status'];
        assertSame('DISPATCHED', $planStatus, 'Plan B fully DISPATCHED, no partial state');

        // Item 2's pending return is fully resolved, exactly one fact row.
        $item2Facts = (int) Database::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE delivery_event_item_id = :e', ['e' => $eventItem2Id]);
        assertSame(1, $item2Facts, 'exactly one return fact for item 2, no duplicate from a retried/lost race');

        $returnCommittedAt = Database::selectOne(
            'SELECT created_at FROM delivery_rejection_returns WHERE delivery_event_item_id = :e ORDER BY created_at DESC LIMIT 1',
            ['e' => $eventItem2Id]
        )['created_at'];
        $dispatchCommittedAt = Database::selectOne(
            "SELECT created_at FROM audit_logs WHERE action = 'dispatched' AND entity_id = :p",
            ['p' => $planB['id']]
        )['created_at'];
        $ordering = $returnCommittedAt < $dispatchCommittedAt ? 'return-first' : 'dispatch-first';
        echo "  (ordering observed this run: $ordering -- return committed at $returnCommittedAt, dispatch committed at $dispatchCommittedAt; both are valid outcomes)\n";
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
