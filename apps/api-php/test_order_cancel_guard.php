<?php declare(strict_types=1);

/**
 * OrderService::transition() — cancellation guard (2026-09-22).
 *
 * Problem this replaces (staged-rollout rehearsal, real-data restore): restoreStock() always credits the FULL
 * ordered quantity back to stock. That is only correct when nothing has happened to the dispatched stock since —
 * it silently over-restores once any quantity has actually been delivered, physically returned, or formally
 * closed as an undeliverable shortfall, because each of those already accounts for part of the ordered quantity
 * outside restoreStock()'s all-or-nothing assumption.
 *
 * Reuses the real, unmodified OrderService::transition() (this suite adds no test-only branch to it) via
 * test_delivery_reconciliation_bootstrap.php's real fixtures/dispatch/delivery helpers — never a hand-crafted
 * shortcut of the delivery/return/closure tables. See test_order_cancel_guard_concurrency.php for the
 * genuinely-concurrent races (two real OS processes); this file is deterministic, one call at a time.
 *
 * Run: php test_order_cancel_guard.php
 */

require __DIR__ . '/test_delivery_reconciliation_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

/*
 * P28b — every dispatched order in this suite went out on a vehicle trip. P28b refuses to cancel such an order (receive
 * the goods, then Close Remaining Quantity + credit note) except on the legacy path: all of its trips were completed
 * BEFORE P28b went live and nothing is pending on an attempt line, with an explicit physical-return confirmation. The
 * P26 rules this suite covers (delivered / returned / closed blocks cancellation) now apply exactly on that path, so
 * each dispatched scenario completes its trip, models it as pre-go-live, and cancels with the confirmation.
 * Where P28b is deliberately stricter (goods still pending on an attempt line, scenarios 4, 7, 8) the expectation is
 * updated and says so.
 */
function ocgLegacyTrip(array $dispatch): void
{
    drcSetAdmin();
    \App\Domain\VehiclePlanService::complete($dispatch['planId'], true, 'Trip closed for test purposes.');
    p28bMarkCompletedBeforeGoLive($dispatch['planId']);
    p28bSetLegacyCancelException(true); // these cases exercise the owner-approved legacy path
}

use App\Core\Database;
use App\Domain\OrderService;
use App\Domain\OrderStatus;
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

/** @return array{status:string,stock:string,historyCount:int,paymentTotal:string,cancelledAt:mixed} */
function ocgSnapshot(string $orderId, string $productId): array
{
    $order = Database::selectOne('SELECT status, cancelled_at FROM orders WHERE id = :id', ['id' => $orderId]);
    $stock = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $productId]);
    $historyCount = (int) Database::scalar('SELECT COUNT(*) FROM order_status_history WHERE order_id = :id', ['id' => $orderId]);
    $paymentTotal = (string) Database::scalar(
        'SELECT COALESCE(SUM(amount), 0) FROM payments WHERE order_id = :id AND reversed_at IS NULL', ['id' => $orderId]
    );

    return ['status' => $order['status'], 'stock' => $stock, 'historyCount' => $historyCount,
        'paymentTotal' => $paymentTotal, 'cancelledAt' => $order['cancelled_at']];
}

function ocgAssertRefused(string $orderId, string $productId, callable $doCancel, string $label): void
{
    $before = ocgSnapshot($orderId, $productId);

    $threw = false;
    try {
        $doCancel();
    } catch (\App\Core\HttpException $e) {
        $threw = true;
        assertSame(409, $e->status, "$label: refusal must be a 409 conflict");
        // P26 wording ("Close remaining quantity or Receive return") or P28b wording ("Receive them … then use Close
        // Remaining Quantity"): either way both supported workflows are named.
        assertTrue(
            stripos($e->getMessage(), 'close remaining') !== false && stripos($e->getMessage(), 'receive') !== false,
            "$label: message must name both supported workflows, got: " . $e->getMessage()
        );
    }
    assertTrue($threw, "$label: cancellation must be refused");

    $after = ocgSnapshot($orderId, $productId);
    assertSame($before, $after, "$label: a refused cancellation must leave stock/status/history/payments byte-identical");
}

// =============================================================================
// 1. Ordinary cancellation still works — nothing dispatched yet
// =============================================================================

check('1. PENDING order: cancel still works, no stock movement (nothing was ever deducted)', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('c1', [['productName' => 'C1', 'quantity' => '5.000']], ['status' => 'PENDING']);
    $before = ocgSnapshot($f['orderId'], D6A_PRODUCT_1);

    OrderService::transition($f['orderId'], 'CANCELLED', 'no longer needed');

    $after = ocgSnapshot($f['orderId'], D6A_PRODUCT_1);
    assertSame('CANCELLED', $after['status'], 'status');
    assertSame($before['stock'], $after['stock'], 'stock must be untouched (nothing was ever deducted)');
});

// =============================================================================
// 2. Ordinary cancellation still works — dispatched, nothing delivered/returned/closed
// =============================================================================

check('2. DISPATCHED order, no delivery attempt yet: cancel still works, full ordered qty restored', function () {
    drcSeedBase();
    $f = drcSeedOrderWithItems('c2', [['productName' => 'C2', 'quantity' => '7.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f['orderId']]);
    drcSetAdmin();
    OrderService::transition($f['orderId'], 'PACKED', null);
    $dispatch = drcDispatch($f['orderId'], 'c2b');
    $stockAfterDispatch = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => D6A_PRODUCT_1]);
    ocgLegacyTrip($dispatch);

    OrderService::transition($f['orderId'], 'CANCELLED', 'route abandoned', false, true);

    $after = ocgSnapshot($f['orderId'], D6A_PRODUCT_1);
    assertSame('CANCELLED', $after['status'], 'status');
    $expected = Money::weight(Money::add($stockAfterDispatch, '7.000'));
    assertSame($expected, $after['stock'], 'the full 7 ordered units must come back — this is the one case restoreStock() is right about');
});

// =============================================================================
// 3. The over-restoration bug this guard closes
// =============================================================================

check('3. Partly delivered order: cancel is refused, stock/status/history/payments unchanged', function () {
    drcSeedBase();
    $f = drcSeedOrderWithItems('c3', [['productName' => 'C3', 'quantity' => '10.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f['orderId']]);
    $itemId = $f['itemIds']['C3'];
    drcSetAdmin();
    OrderService::transition($f['orderId'], 'PACKED', null);
    $dispatch = drcDispatch($f['orderId'], 'c3b');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '4.000']]);
    ocgLegacyTrip($dispatch);

    ocgAssertRefused($f['orderId'], D6A_PRODUCT_1, function () use ($f) {
        OrderService::transition($f['orderId'], 'CANCELLED', 'attempted cancel after partial delivery', false, true);
    }, '3');
});

// =============================================================================
// 4. Precision: fully rejected (0 delivered), nothing else recorded yet — cancel is still fine
// =============================================================================

check('4. Fully rejected (0 delivered), no return recorded yet: P28b refuses — the 8 not-accepted units must be received first', function () {
    drcSeedBase();
    $f = drcSeedOrderWithItems('c4', [['productName' => 'C4', 'quantity' => '8.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f['orderId']]);
    $itemId = $f['itemIds']['C4'];
    drcSetAdmin();
    OrderService::transition($f['orderId'], 'PACKED', null);
    $dispatch = drcDispatch($f['orderId'], 'c4b');
    $stockAfterDispatch = (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => D6A_PRODUCT_1]);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '0.000', 'rejected' => '8.000', 'reason' => 'Shop closed']]);
    ocgLegacyTrip($dispatch);

    // Before P28b this restored the full 8 without anyone counting them. P28b: they are pending return on an attempt
    // line, so they are received (Restock) instead, and the remainder closed — cancellation is refused.
    ocgAssertRefused($f['orderId'], D6A_PRODUCT_1, function () use ($f) {
        OrderService::transition($f['orderId'], 'CANCELLED', 'nothing delivered, nothing returned yet', false, true);
    }, '4');
    assertSame($stockAfterDispatch, (string) Database::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => D6A_PRODUCT_1]), 'no restoration without a receipt');
});

// =============================================================================
// 5. Return-only evidence blocks cancellation (delivered_qty is 0 — isolates the return check)
// =============================================================================

check('5. Fully rejected + return already recorded (0 delivered): cancel is refused', function () {
    drcSeedBase();
    $f = drcSeedOrderWithItems('c5', [['productName' => 'C5', 'quantity' => '9.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f['orderId']]);
    $itemId = $f['itemIds']['C5'];
    drcSetAdmin();
    OrderService::transition($f['orderId'], 'PACKED', null);
    $dispatch = drcDispatch($f['orderId'], 'c5b');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '0.000', 'rejected' => '9.000', 'reason' => 'Shop closed']]);
    drcSetAdmin();
    $eventItemId = drcLatestEventItemId($itemId);
    drcSeedReturn($f['orderId'], $itemId, $eventItemId, D6A_PRODUCT_1, '9.000');
    ocgLegacyTrip($dispatch);

    ocgAssertRefused($f['orderId'], D6A_PRODUCT_1, function () use ($f) {
        OrderService::transition($f['orderId'], 'CANCELLED', 'attempted cancel after a return was recorded', false, true);
    }, '5');
});

// =============================================================================
// 6. Closure-only evidence blocks cancellation
// =============================================================================

check('6. Closure recorded for the remainder: cancel is refused', function () {
    drcSeedBase();
    $f = drcSeedOrderWithItems('c6', [['productName' => 'C6', 'quantity' => '12.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f['orderId']]);
    $itemId = $f['itemIds']['C6'];
    drcSetAdmin();
    OrderService::transition($f['orderId'], 'PACKED', null);
    $dispatch = drcDispatch($f['orderId'], 'c6b');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '5.000', 'rejected' => '7.000', 'reason' => 'Partial refusal']]);
    drcSetAdmin();
    drcSeedClosure($f['orderId'], $itemId, '7.000');
    ocgLegacyTrip($dispatch);

    ocgAssertRefused($f['orderId'], D6A_PRODUCT_1, function () use ($f) {
        OrderService::transition($f['orderId'], 'CANCELLED', 'attempted cancel after closure', false, true);
    }, '6');
});

// =============================================================================
// 7 & 8. A REVERSED return/closure does not block — matches the existing `reversed_at IS NULL` convention
//         (payments check just above uses the identical convention)
// =============================================================================

check('7. A reversed return: the 4 units are pending again, so P28b refuses (receive them first)', function () {
    drcSeedBase();
    $f = drcSeedOrderWithItems('c7', [['productName' => 'C7', 'quantity' => '4.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f['orderId']]);
    $itemId = $f['itemIds']['C7'];
    drcSetAdmin();
    OrderService::transition($f['orderId'], 'PACKED', null);
    $dispatch = drcDispatch($f['orderId'], 'c7b');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '0.000', 'rejected' => '4.000', 'reason' => 'Refused']]);
    drcSetAdmin();
    $eventItemId = drcLatestEventItemId($itemId);
    drcSeedReturn($f['orderId'], $itemId, $eventItemId, D6A_PRODUCT_1, '4.000', [
        'reversed_at' => date('Y-m-d H:i:s.000'), 'reversed_by_user_id' => D6A_ADMIN_ID, 'reversal_reason' => 'recorded in error',
    ]);

    ocgLegacyTrip($dispatch);
    ocgAssertRefused($f['orderId'], D6A_PRODUCT_1, function () use ($f) {
        OrderService::transition($f['orderId'], 'CANCELLED', 'the active return record was reversed', false, true);
    }, '7');
});

check('8. A reversed closure: the 6 not-accepted units are still pending, so P28b refuses (receive them first)', function () {
    drcSeedBase();
    $f = drcSeedOrderWithItems('c8', [['productName' => 'C8', 'quantity' => '6.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f['orderId']]);
    $itemId = $f['itemIds']['C8'];
    drcSetAdmin();
    OrderService::transition($f['orderId'], 'PACKED', null);
    $dispatch = drcDispatch($f['orderId'], 'c8b');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $f['orderId'], [$itemId => ['delivered' => '0.000', 'rejected' => '6.000', 'reason' => 'Refused']]);
    drcSetAdmin();
    drcSeedClosure($f['orderId'], $itemId, '6.000', [
        'reversed_at' => date('Y-m-d H:i:s.000'), 'reversed_by_user_id' => D6A_ADMIN_ID, 'reversal_reason' => 'recorded in error',
    ]);

    ocgLegacyTrip($dispatch);
    ocgAssertRefused($f['orderId'], D6A_PRODUCT_1, function () use ($f) {
        OrderService::transition($f['orderId'], 'CANCELLED', 'the active closure record was reversed', false, true);
    }, '8');
});

// =============================================================================
// 9. The legacy (no `items`) delivery path never reaches a state this guard needs to block
// =============================================================================

check('9. Legacy whole-order delivery: order reaches DELIVERED, a terminal status the state machine never lets back to CANCELLED', function () {
    drcSeedBase();
    $f = drcSeedOrderWithItems('c9', [['productName' => 'C9', 'quantity' => '3.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f['orderId']]);
    drcSetAdmin();
    OrderService::transition($f['orderId'], 'PACKED', null);
    $dispatch = drcDispatch($f['orderId'], 'c9b');
    drcAsDriver($dispatch);
    \App\Domain\DriverPortalService::deliverOrder($dispatch['planId'], $f['orderId'], Uuid::v4(), ['recipientName' => 'Legacy path', 'notes' => null]);

    assertSame('DELIVERED', Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]), 'status');
    assertTrue(!OrderStatus::canTransition('DELIVERED', 'CANCELLED'), 'DELIVERED must not be a cancellable status (pre-existing state machine fact, unrelated to this guard)');
    assertSame(
        0,
        (int) Database::scalar(
            'SELECT COUNT(*) FROM delivery_event_items dei JOIN delivery_events de ON de.id = dei.delivery_event_id WHERE de.order_id = :o',
            ['o' => $f['orderId']]
        ),
        'the legacy path writes no delivery_event_items row at all — confirms it can never leave partial-delivery evidence behind'
    );
});

// =============================================================================
// 10. REJECTED is unaffected (never reachable with any of these records present — PENDING only)
// =============================================================================

check('10. REJECTED transition (PENDING only) is unaffected by this guard', function () {
    drcSeedBase();
    drcSetAdmin();
    $f = drcSeedOrderWithItems('c10', [['productName' => 'C10', 'quantity' => '2.000']], ['status' => 'PENDING']);
    OrderService::transition($f['orderId'], 'REJECTED', 'declined');
    assertSame('REJECTED', Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]), 'status');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
