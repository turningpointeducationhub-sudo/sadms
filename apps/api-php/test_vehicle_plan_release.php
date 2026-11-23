<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3B — VehiclePlanService::releaseForReplan()
 * backend action. Same style as every other suite in this project: real
 * local MySQL, real unmodified Database/Auth/OrderService/
 * VehiclePlanService/DriverPortalService/RemainingQuantityService code, no
 * PHPUnit.
 *
 * Route/role wiring is covered separately in
 * test_vehicle_plan_release_auth.php (a real HTTP subprocess is needed to
 * observe Response::json()'s own exit()) — this file calls
 * VehiclePlanService::releaseForReplan() directly, the same "controller is
 * a thin, untested-here pass-through" split every other domain-logic suite
 * in this project already uses.
 *
 * Run: php test_vehicle_plan_release.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\VehiclePlanService;
use App\Support\Clock;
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
            throw new \RuntimeException("$context: expected $expectedClass, got " . get_class($e) . ' -- ' . $e->getMessage());
        }
        return;
    }
    throw new \RuntimeException("$context: expected $expectedClass, nothing was thrown");
}

function assertConflict(callable $fn, string $context): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        assertSame(409, $e->status, "$context: status");
        assertSame('CONFLICT', $e->errorCode, "$context: errorCode (existing convention, no new taxonomy)");
        return $e;
    }
    throw new \RuntimeException("$context: expected a 409 CONFLICT HttpException, nothing was thrown");
}

/**
 * Builds a real COMPLETED plan with a single, single-item order that was
 * genuinely dispatched and partially delivered (via the real
 * DriverPortalService::deliverOrder() write path), leaving a real,
 * positive global remaining quantity and a real OUT_FOR_DELIVERY order —
 * the normal (non-legacy) shape releaseForReplan() targets.
 *
 * @return array{orderId:string,itemId:string,planId:string,retailerId:string}
 */
function rfrBuildReleasableFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [['productName' => 'Rel' . $suffix, 'quantity' => $qty, 'weightPerUnit' => '2.000', 'volumePerUnit' => '1.000']]);
    $itemId = $fixture['itemIds']['Rel' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning

    return ['orderId' => $fixture['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'], 'retailerId' => $fixture['retailerId']];
}

// ---------------------------------------------------------------------
// 41: happy path.
// ---------------------------------------------------------------------

check('41. happy path — release succeeds, exactly the six fields change, everything else untouched', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r41');
    $before = rfrMembershipRow($f['planId'], $f['orderId']);
    assertSame($f['orderId'], $before['active_order_id'], 'sanity: active before release');
    assertSame(null, $before['removed_at'], 'sanity: not removed');
    assertSame(null, $before['released_for_replan_at'], 'sanity: not yet released');

    $result = VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Customer unavailable for remainder', Uuid::v4());

    assertSame($f['orderId'], $result['orderId'], 'response orderId');
    assertSame($f['planId'], $result['vehiclePlanId'], 'response vehiclePlanId');
    assertSame($before['id'], $result['vehiclePlanOrderId'], 'response vehiclePlanOrderId');
    assertTrue($result['released'] === true, 'released=true');
    assertSame(4.0, $result['remainingQuantity'], 'remainingQuantity 10-6=4');
    assertSame(8.0, $result['remainingWeightKg'], 'remainingWeightKg (2kg/unit x 4)');
    assertSame(4.0, $result['remainingVolumeLtr'], 'remainingVolumeLtr (1L/unit x 4)');

    $after = rfrMembershipRow($f['planId'], $f['orderId']);
    assertSame(null, $after['active_order_id'], 'active_order_id cleared');
    assertSame(null, $after['removed_at'], 'removed_at stays NULL');
    assertTrue($after['released_for_replan_at'] !== null, 'released_for_replan_at set');
    assertSame(Auth::id(), $after['released_by_user_id'], 'released_by_user_id = actor');
    assertSame('Customer unavailable for remainder', $after['release_reason'], 'release_reason exact');
    assertTrue($after['release_idempotency_key'] !== null, 'idempotency key stored');
    assertTrue($after['release_request_fingerprint'] !== null, 'fingerprint stored');

    // Nothing else on the row changed.
    foreach (['vehicle_plan_id', 'order_id', 'sequence_no', 'vehicle_plan_stop_id', 'retailer_id', 'retailer_name', 'retailer_code', 'created_at'] as $col) {
        assertSame($before[$col], $after[$col], "column $col unchanged");
    }

    // Order/plan untouched.
    $order = Database::selectOne('SELECT status, dispatched_at FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'order status unchanged');
    $plan = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $f['planId']]);
    assertSame('COMPLETED', $plan['status'], 'plan status unchanged');

    // Snapshot untouched (still exactly the original first-time row).
    $snapshot = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $before['id']]);
    assertSame(1, count($snapshot), 'exactly one snapshot row, still present');
    assertSame('10.000', $snapshot[0]['planned_qty'], 'snapshot planned_qty is still the ORIGINAL first-time value, never touched by release');
});

// ---------------------------------------------------------------------
// 42: history remains.
// ---------------------------------------------------------------------

check('42. history remains — summary/detail/productLoadingSummary identical before and after release', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r42');

    $summaryBefore = VehiclePlanService::summary($f['planId']);
    $detailBefore = VehiclePlanService::detail($f['planId']);
    $loadingBefore = VehiclePlanService::productLoadingSummary($f['planId']);

    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'History check', Uuid::v4());

    $summaryAfter = VehiclePlanService::summary($f['planId']);
    $detailAfter = VehiclePlanService::detail($f['planId']);
    $loadingAfter = VehiclePlanService::productLoadingSummary($f['planId']);

    assertSame($summaryBefore, $summaryAfter, 'summary() identical');
    assertSame(count($detailBefore['orders']), count($detailAfter['orders']), 'detail() order count unchanged');
    assertSame($detailBefore['orders'][0]['orderId'], $detailAfter['orders'][0]['orderId'], 'detail() still lists this order');
    assertSame($detailBefore['summary'], $detailAfter['summary'], 'detail() summary unchanged');
    assertSame($loadingBefore, $loadingAfter, 'productLoadingSummary() identical');
});

// ---------------------------------------------------------------------
// 43: no side effects.
// ---------------------------------------------------------------------

check('43. no side effects — stock/invoices/payments/delivery_events/pod_evidence/snapshot/outstanding/targets all unchanged', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r43');

    $before = [
        'orderStatus' => Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]),
        'invoices' => (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]),
        'stockMovements' => (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $f['orderId']]),
        'payments' => (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $f['orderId']]),
        'deliveryEvents' => (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $f['orderId']]),
        'podEvidence' => (int) Database::scalar('SELECT COUNT(*) FROM pod_evidence'),
        'snapshotRows' => (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE order_id = :o', ['o' => $f['orderId']]),
        'outstanding' => Database::scalar(
            'SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $f['retailerId']]
        ),
    ];

    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Side-effect check', Uuid::v4());

    $after = [
        'orderStatus' => Database::scalar('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]),
        'invoices' => (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $f['orderId']]),
        'stockMovements' => (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE order_id = :o', ['o' => $f['orderId']]),
        'payments' => (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $f['orderId']]),
        'deliveryEvents' => (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $f['orderId']]),
        'podEvidence' => (int) Database::scalar('SELECT COUNT(*) FROM pod_evidence'),
        'snapshotRows' => (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE order_id = :o', ['o' => $f['orderId']]),
        'outstanding' => Database::scalar(
            'SELECT outstanding_amount FROM retailers WHERE id = :id', ['id' => $f['retailerId']]
        ),
    ];

    assertSame($before, $after, 'every counted/observed side effect identical before and after release');

    // targets table has no order_id column to scope by — assert row count
    // globally unchanged (release inserts nothing into it at all).
    $targetsCount = (int) Database::scalar('SELECT COUNT(*) FROM targets');
    assertSame(0, $targetsCount, 'zero targets rows exist in this fixture, release creates none');
});

// ---------------------------------------------------------------------
// 44: preconditions.
// ---------------------------------------------------------------------

check('44B. DRAFT plan rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r44b', [['productName' => 'B', 'quantity' => '5.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    assertConflict(function () use ($plan, $fixture) {
        VehiclePlanService::releaseForReplan($plan['id'], $fixture['orderId'], 'x', Uuid::v4());
    }, '44B');
});

check('44C. PLANNED plan rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r44c', [['productName' => 'C', 'quantity' => '5.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    VehiclePlanService::transitionToPlanned($plan['id']);

    assertConflict(function () use ($plan, $fixture) {
        VehiclePlanService::releaseForReplan($plan['id'], $fixture['orderId'], 'x', Uuid::v4());
    }, '44C');
});

check('44D. DISPATCHED plan rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r44d', [['productName' => 'D', 'quantity' => '5.000']]);
    $dispatch = rfrRealDispatch($fixture['orderId'], 'r44d');

    assertConflict(function () use ($dispatch, $fixture) {
        VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'x', Uuid::v4());
    }, '44D');
});

check('44E. CANCELLED plan rejected (as not-found -- cancel() itself already soft-removes the membership, exactly like removeOrder() does, so the membership lookup itself finds nothing before the plan-status check is ever reached)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r44e', [['productName' => 'E', 'quantity' => '5.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    VehiclePlanService::cancel($plan['id'], 'test cancel');

    assertThrows(HttpException::class, function () use ($plan, $fixture) {
        VehiclePlanService::releaseForReplan($plan['id'], $fixture['orderId'], 'x', Uuid::v4());
    }, '44E');
});

check('44F. PACKED order (synthetic, against an otherwise-completed plan) rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r44f');
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $f['orderId']]);

    assertConflict(function () use ($f) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'x', Uuid::v4());
    }, '44F');
});

check('44G. DELIVERED order rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r44g');
    Database::update('orders', ['status' => 'DELIVERED'], 'id = :id', ['id' => $f['orderId']]);

    assertConflict(function () use ($f) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'x', Uuid::v4());
    }, '44G');
});

check('44H. CANCELLED order rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r44h');
    Database::update('orders', ['status' => 'CANCELLED'], 'id = :id', ['id' => $f['orderId']]);

    assertConflict(function () use ($f) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'x', Uuid::v4());
    }, '44H');
});

check('44I. remaining = 0 (fully delivered) rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r44i', '5.000', '5.000');
    // Full delivery auto-transitions the order to DELIVERED (existing,
    // unmodified isFullyResolved logic) -- confirm that happened, then
    // confirm release rejects for the (now doubly-true) reason.
    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $f['orderId']]);
    assertSame('DELIVERED', $order['status'], 'sanity: fully delivered order auto-transitions');

    assertConflict(function () use ($f) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'x', Uuid::v4());
    }, '44I');
});

check('44I2. remaining = 0 via delivered+closed, order still OUT_FOR_DELIVERY, rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r44j', [['productName' => 'J', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['J'];
    $dispatch = rfrRealDispatch($fixture['orderId'], 'r44j');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '4.000']]);

    drcSetAdmin();
    drcSeedClosure($fixture['orderId'], $itemId, '4.000', ['remaining_before' => '4.000', 'remaining_after' => '0.000']);
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'sanity: closure alone never auto-transitions order status');

    assertConflict(function () use ($dispatch, $fixture) {
        VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'x', Uuid::v4());
    }, '44I2');
});

check('44K. data-inconsistent order rejected 422', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r44l', [['productName' => 'L', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['L'];
    $dispatch = rfrRealDispatch($fixture['orderId'], 'r44l');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [$itemId => ['delivered' => '8.000', 'rejected' => '2.000']]);

    drcSetAdmin();
    // 8 delivered + 5 closed > 10 ordered -- structurally impossible under
    // a real (not-yet-built, Phase 7E4) closure write endpoint's own
    // cumulative check, but this table has no cross-row CHECK (can't, per
    // its own migration doc comment), so a direct insert can still produce
    // it -- exactly the read-path gap RemainingQuantityService exists to
    // surface, per the same technique test_remaining_quantity.php's own
    // "M. data inconsistency" test already established.
    drcSeedClosure($fixture['orderId'], $itemId, '5.000', ['remaining_before' => '2.000', 'remaining_after' => '0.000']);
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning

    try {
        VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'x', Uuid::v4());
        throw new \RuntimeException('44K: expected an HttpException, nothing was thrown');
    } catch (HttpException $e) {
        assertSame(422, $e->status, '44K: status is 422, not 409 -- distinct from an ordinary state conflict');
    }
});

check('44L. removed (pre-dispatch) membership rejected as not-found', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r44m', [['productName' => 'M', 'quantity' => '5.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    VehiclePlanService::removeOrder($plan['id'], $fixture['orderId']);

    assertThrows(HttpException::class, function () use ($plan, $fixture) {
        VehiclePlanService::releaseForReplan($plan['id'], $fixture['orderId'], 'x', Uuid::v4());
    }, '44L');
});

check('44M. already-released membership rejected on a fresh (non-replay) attempt', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r44n');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'first release', Uuid::v4());

    assertConflict(function () use ($f) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'first release', Uuid::v4());
    }, '44M (fresh key, same reason, already released)');
});

check('44N. dispatched_at NULL (synthetic) rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r44o');
    Database::update('orders', ['dispatched_at' => null], 'id = :id', ['id' => $f['orderId']]);

    assertConflict(function () use ($f) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'x', Uuid::v4());
    }, '44N');
});

check('44 wrong tenant -> not found, never a cross-tenant leak', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r44p');

    drcSetAdmin(D6A_TENANT_B);
    assertThrows(HttpException::class, function () use ($f) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'x', Uuid::v4());
    }, '44: Tenant B must not be able to act on Tenant A\'s plan/order');
    drcSetAdmin(D6A_TENANT_A);
});

// ---------------------------------------------------------------------
// 33-35: idempotency.
// ---------------------------------------------------------------------

check('33. idempotent replay — same key/same payload returns the original result, no new mutation', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r33');
    $key = Uuid::v4();

    $auditCountBefore = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'released_for_replan'");

    $first = VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Replay test', $key);
    $rowAfterFirst = rfrMembershipRow($f['planId'], $f['orderId']);

    $second = VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Replay test', $key);
    $rowAfterSecond = rfrMembershipRow($f['planId'], $f['orderId']);

    assertSame($first, $second, 'identical response both times');
    assertSame($rowAfterFirst, $rowAfterSecond, 'row byte-identical, including timestamp, after the replay');

    $auditCountAfter = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'released_for_replan'");
    assertSame($auditCountBefore + 1, $auditCountAfter, 'exactly one audit row total, never a second one from the replay');
});

check('34a. idempotency conflict — same key, different reason -> 409', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r34a');
    $key = Uuid::v4();
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Reason A', $key);

    $f2 = rfrBuildReleasableFixture('r34z');
    assertConflict(function () use ($f2, $key) {
        VehiclePlanService::releaseForReplan($f2['planId'], $f2['orderId'], 'Reason B', $key);
    }, '34a');
});

check('34b. idempotency conflict — same key, different order -> 409', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r34b');
    $key = Uuid::v4();
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Same reason', $key);

    $f2 = rfrBuildReleasableFixture('r34c');
    assertConflict(function () use ($f2, $key) {
        VehiclePlanService::releaseForReplan($f2['planId'], $f2['orderId'], 'Same reason', $key);
    }, '34b');
});

check('35. fresh key on an already-released membership -> 409, metadata never overwritten', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r35');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Original reason', Uuid::v4());
    $rowAfterFirst = rfrMembershipRow($f['planId'], $f['orderId']);

    assertConflict(function () use ($f) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'A completely different reason', Uuid::v4());
    }, '35');

    $rowAfterSecondAttempt = rfrMembershipRow($f['planId'], $f['orderId']);
    assertSame($rowAfterFirst, $rowAfterSecondAttempt, 'release metadata is immutable -- the rejected attempt changed nothing');
});

// ---------------------------------------------------------------------
// 36: "concurrent" double release (sequential proof of the same guarantee
// — see this check's own note on what true parallel locking already
// establishes independently, proven in Phase 7C's own concurrency suite
// for the identical row-lock mechanism).
// ---------------------------------------------------------------------

check('36. double release attempt never produces two successful mutations or two audit rows', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r36');

    $keyA = Uuid::v4();
    $keyB = Uuid::v4();

    $resultA = VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'First attempt', $keyA);
    assertTrue($resultA['released'] === true, 'first attempt succeeds');

    assertConflict(function () use ($f, $keyB) {
        VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Second, different attempt', $keyB);
    }, '36 (second attempt, different key, after the first already committed)');

    $auditRows = (int) Database::scalar(
        "SELECT COUNT(*) FROM audit_logs WHERE action = 'released_for_replan' AND entity_id = :p", ['p' => $f['planId']]
    );
    assertSame(1, $auditRows, 'exactly one released_for_replan audit row for this plan, never two');
});

// ---------------------------------------------------------------------
// 39: legacy membership (no 7E2C snapshot).
// ---------------------------------------------------------------------

check('39. legacy membership (no vehicle_plan_order_items snapshot) releases successfully', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r39', [['productName' => 'Legacy', 'quantity' => '8.000']]);
    $itemId = $fixture['itemIds']['Legacy'];
    $legacy = rfrLegacyDispatch($fixture['orderId'], $fixture['retailerId'], 'r39');

    drcAsDriver(['driverUserId' => $legacy['driverUserId'], 'driverId' => $legacy['driverId']]);
    drcDeliverAttempt($legacy['planId'], $fixture['orderId'], [$itemId => ['delivered' => '3.000', 'rejected' => '0.000']]);

    drcSetAdmin();
    $snapshotCount = (int) Database::scalar(
        'SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $legacy['membershipId']]
    );
    assertSame(0, $snapshotCount, 'sanity: this membership genuinely has zero snapshot rows, like every real pre-7E2C row');

    rfrCompletePlan($legacy['planId']);
    p28bReceiveExpectedReturns($legacy['planId']); // P28b, D2: receive never-attempted goods before re-planning

    $result = VehiclePlanService::releaseForReplan($legacy['planId'], $fixture['orderId'], 'Legacy plan release', Uuid::v4());
    assertTrue($result['released'] === true, 'legacy membership releases successfully despite having no snapshot');
    assertSame(5.0, $result['remainingQuantity'], 'remaining computed correctly from RemainingQuantityService regardless of snapshot absence');
});

// ---------------------------------------------------------------------
// 40: zero delivery-event case.
// ---------------------------------------------------------------------

check('40. zero delivery_event rows, order forced OUT_FOR_DELIVERY, plan completed with acknowledgment -- release still succeeds', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r40', [['productName' => 'Zero', 'quantity' => '5.000']]);
    $dispatch = rfrRealDispatch($fixture['orderId'], 'r40');

    // Force OUT_FOR_DELIVERY directly -- the real Driver flow always pairs
    // this transition with a delivery_events row, so a completely
    // event-free OUT_FOR_DELIVERY order can only be constructed this way,
    // matching this task's own "if the existing lifecycle permits the
    // fixture" framing.
    drcSetAdmin();
    Database::update('orders', ['status' => 'OUT_FOR_DELIVERY'], 'id = :id', ['id' => $fixture['orderId']]);

    $eventCount = (int) Database::scalar('SELECT COUNT(*) FROM delivery_events WHERE order_id = :o', ['o' => $fixture['orderId']]);
    assertSame(0, $eventCount, 'sanity: genuinely zero delivery_event rows');

    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning

    $result = VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'No delivery attempt yet', Uuid::v4());
    assertTrue($result['released'] === true, 'release succeeds with zero delivery history -- no delivery-event requirement exists');
    assertSame(5.0, $result['remainingQuantity'], 'remaining is the full original quantity, nothing delivered');
});

// ---------------------------------------------------------------------
// 45: superseded by Vehicle Planning Phase 7E3D. This test originally
// proved that Phase 7E3B ALONE (releaseForReplan() only, no eligibility
// widening yet) did not activate re-planning -- a deliberate, documented
// boundary of that phase ("no eligibility change yet", per its own
// release notes). Phase 7E3D's own explicit job is to widen
// addOrderToPlan() to accept exactly this shape (released, remaining > 0,
// no active owner) onto a genuinely NEW DRAFT plan -- so the original
// assertion here is now intentionally, correctly false. Updated rather
// than deleted, so this remains the one place proving addOrderToPlan()'s
// own re-plan branch actually fires end to end via the real write path
// (not just a synthetic fixture) -- test N in
// test_vehicle_plan_replan_add.php covers the same shape independently,
// with fuller assertions on the resulting membership/snapshot.
// ---------------------------------------------------------------------

check('45. Phase 7E3D: released order is now addable to a NEW DRAFT plan (superseded Phase 7E3B-era "still rejected" assertion)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r45');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Inertness check', Uuid::v4());

    $newPlan = vpoiCreatePlan();
    $result = VehiclePlanService::addOrder($newPlan['id'], $f['orderId']);
    assertTrue($result['id'] === $newPlan['id'], '45 (Phase 7E3D): addOrderToPlan() now accepts a released, remaining>0 order onto a new DRAFT plan');

    $membership = rfrMembershipRow($newPlan['id'], $f['orderId']);
    assertTrue($membership !== null, 'a new membership row was created on the new plan');
    assertSame($f['orderId'], $membership['active_order_id'], 'the new membership is the active owner');
    assertSame(null, $membership['removed_at'], 'the new membership is not removed');
    assertSame(null, $membership['released_for_replan_at'], 'the new membership is not itself released -- it is Plan A that was released, not this new Plan B row');
});

check('45b. transitionToPlanned() independently still rejects a non-eligible-status member (defense-in-depth, even if eligibility were somehow bypassed)', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('r45b');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Inertness check 2', Uuid::v4());

    // Simulate a hypothetical eligibility bypass: manually insert an
    // "active" membership row for the released (OUT_FOR_DELIVERY) order
    // directly onto a fresh DRAFT plan (never through addOrderToPlan(),
    // which would correctly refuse this) -- proving transitionToPlanned()
    // carries its OWN independent status re-check, not merely relying on
    // addOrderToPlan() having already gated it once.
    $newPlan = vpoiCreatePlan();
    Database::insert('vehicle_plan_orders', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $newPlan['id'],
        'order_id' => $f['orderId'], 'sequence_no' => 1, 'retailer_id' => $f['retailerId'],
        'retailer_name' => 'X', 'retailer_code' => 'X1', 'removed_at' => null, 'active_order_id' => $f['orderId'],
    ]);

    assertThrows(HttpException::class, function () use ($newPlan) {
        VehiclePlanService::transitionToPlanned($newPlan['id']);
    }, '45b: transitionToPlanned() must independently reject an OUT_FOR_DELIVERY member');
});

// ---------------------------------------------------------------------
// Same-plan guard hardening (task sections 25-26).
// ---------------------------------------------------------------------

check('same-plan guard: a released row is never reactivated as a no-op, and re-adding to the SAME plan is explicitly rejected', function () {
    drcSetAdmin();
    drcSeedBase();
    $f = rfrBuildReleasableFixture('rsp1');
    VehiclePlanService::releaseForReplan($f['planId'], $f['orderId'], 'Same-plan guard check', Uuid::v4());

    // Re-adding the SAME order to the SAME (now-released-from) plan must
    // be rejected -- structurally unreachable via addOrder() today
    // (assertDraft() already rejects a COMPLETED target plan before
    // addOrderToPlan() is ever reached), proven here at the
    // assertDraft()-boundary itself.
    assertThrows(HttpException::class, function () use ($f) {
        VehiclePlanService::addOrder($f['planId'], $f['orderId']);
    }, 'same-plan guard: re-adding to the released-from plan is rejected (via assertDraft(), plan is COMPLETED)');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
