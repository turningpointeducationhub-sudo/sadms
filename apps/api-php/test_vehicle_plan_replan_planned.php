<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3E1 — VehiclePlanService::transitionToPlanned()
 * now accepts a mix of FIRST_TIME (APPROVED/PACKED, unchanged) and
 * legitimate REPLAN (OUT_FOR_DELIVERY, Phase 7E3D) memberships. Same
 * real-DB, real-code style as every other suite in this project: real
 * local MySQL, real unmodified Auth/Database/VehiclePlanService code, no
 * PHPUnit.
 *
 * Reuses test_vehicle_plan_release_bootstrap.php's own chain wholesale —
 * same throwaway DB (sadms_delivery6a_test) every 7E1/7E2/7E3A-D suite
 * already shares, same drc-/d6a-/rfr-/vpoi-prefixed helpers. No HTTP
 * server needed — transitionToPlanned() is a plain service method, never
 * Response::json()/exit(), so every scenario calls it directly.
 *
 * Run: php test_vehicle_plan_replan_planned.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';
require_once __DIR__ . '/test_p28b_receive_helper.php';

use App\Core\Database;
use App\Core\HttpException;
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

function rvpQuestions(): int
{
    return (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);
}

// ---------------------------------------------------------------------
// fixture helpers
// ---------------------------------------------------------------------

/**
 * A real COMPLETED, released Plan A with a single-item order — same
 * "real dispatch + real partial delivery + real complete + real release"
 * recipe every other 7E3D/7E3E suite already duplicates locally.
 *
 * @return array{orderId:string,itemId:string,planId:string,retailerId:string,driverId:string,driverUserId:string}
 */
function rvpReleasedFixture(string $suffix, string $qty = '10.000', string $deliveredQty = '6.000'): array
{
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems($suffix, [[
        'productName' => 'Rvp' . $suffix, 'quantity' => $qty, 'weightPerUnit' => '2.000', 'volumePerUnit' => '1.000',
    ]]);
    $itemId = $fixture['itemIds']['Rvp' . $suffix];

    $dispatch = rfrRealDispatch($fixture['orderId'], $suffix);
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => $deliveredQty, 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);
    p28bReceiveExpectedReturns($dispatch['planId']); // P28b, D2: receive never-attempted goods before re-planning
    VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'Test release for 7E3E1 fixture', Uuid::v4());

    return [
        'orderId' => $fixture['orderId'], 'itemId' => $itemId, 'planId' => $dispatch['planId'],
        'retailerId' => $fixture['retailerId'], 'driverId' => $dispatch['driverId'], 'driverUserId' => $dispatch['driverUserId'],
    ];
}

/** A real, legitimate Plan B re-plan membership via the real Phase 7E3D addOrder() write path. */
function rvpReplanPlanB(array $released): array
{
    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $released['orderId']);

    return $planB;
}

function rvpMembershipRow(string $planId, string $orderId): ?array
{
    return Database::selectOne(
        'SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );
}

/**
 * A first-time DRAFT membership inserted DIRECTLY (bypassing addOrder()/
 * addOrderToPlan() entirely) — simulating a pre-7E2C legacy membership
 * with zero vehicle_plan_order_items rows, exactly like every prior
 * phase's own "rfrLegacyDispatch()"-style direct-insert technique, but
 * staying DRAFT rather than progressing to DISPATCHED.
 */
function rvpLegacyFirstTimeMember(string $planId, string $orderId, string $retailerId): string
{
    $stopId = Uuid::v4();
    Database::insert('vehicle_plan_stops', [
        'id' => $stopId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'retailer_id' => $retailerId, 'stop_key' => Uuid::v4(), 'sequence_no' => 1,
        'retailer_name' => 'Legacy Retailer', 'retailer_code' => 'LEG1',
    ]);

    $membershipId = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $membershipId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $planId,
        'order_id' => $orderId, 'sequence_no' => 1, 'retailer_id' => $retailerId,
        'retailer_name' => 'Legacy Retailer', 'retailer_code' => 'LEG1', 'vehicle_plan_stop_id' => $stopId,
        'removed_at' => null, 'active_order_id' => $orderId,
    ]);

    return $membershipId;
}

$today = date('Y-m-d');

// =====================================================================
// A-C. transition outcomes
// =====================================================================

check('A. first-time-only plan unchanged -- APPROVED/PACKED members transition exactly as before', function () use ($today) {
    drcSeedBase();
    drcSetAdmin();
    $f1 = drcSeedOrderWithItems('a1', [['productName' => 'A1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f1['orderId']]);
    $f2 = drcSeedOrderWithItems('a2', [['productName' => 'A2', 'quantity' => '3.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $f2['orderId']]);

    // P35 — a new member must be PACKED, so the APPROVED member is the pre-P35 shape: added while packable, then left
    // APPROVED as plans saved before P35 hold it. Such existing plans must still reach PLANNED.
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $f1['orderId']]);
    $plan = vpoiCreatePlan();
    VehiclePlanService::addOrder($plan['id'], $f1['orderId']);
    VehiclePlanService::addOrder($plan['id'], $f2['orderId']);
    Database::update('orders', ['status' => 'APPROVED'], 'id = :id', ['id' => $f1['orderId']]);

    $result = VehiclePlanService::transitionToPlanned($plan['id']);
    assertSame('PLANNED', $result['status'], 'plan reaches PLANNED');
});

check('B. pure re-plan plan -- transitionToPlanned() succeeds, order stays OUT_FOR_DELIVERY', function () {
    drcSeedBase();
    $released = rvpReleasedFixture('b1', '10.000', '6.000');
    $planB = rvpReplanPlanB($released);

    $result = VehiclePlanService::transitionToPlanned($planB['id']);
    assertSame('PLANNED', $result['status'], 'Plan B reaches PLANNED');

    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $released['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'order status untouched');
});

check('C. mixed plan (PACKED first-time + legitimate re-plan) -- transition succeeds, neither order status changes', function () {
    drcSeedBase();
    drcSetAdmin();
    $released = rvpReleasedFixture('c1', '10.000', '6.000');
    $firstTime = drcSeedOrderWithItems('c2', [['productName' => 'C2', 'quantity' => '4.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $firstTime['orderId']]);

    $planB = vpoiCreatePlan();
    VehiclePlanService::addOrder($planB['id'], $released['orderId']);
    VehiclePlanService::addOrder($planB['id'], $firstTime['orderId']);

    $result = VehiclePlanService::transitionToPlanned($planB['id']);
    assertSame('PLANNED', $result['status'], 'mixed plan reaches PLANNED');

    $replanOrder = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $released['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $replanOrder['status'], 're-plan order status untouched');
    $firstTimeOrder = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $firstTime['orderId']]);
    assertSame('PACKED', $firstTimeOrder['status'], 'first-time order status untouched');
});

// =====================================================================
// D-F. rejection cases
// =====================================================================

check('D. missing snapshot -- released history exists, but current membership has zero snapshot rows -- 422, plan stays DRAFT', function () {
    drcSeedBase();
    $released = rvpReleasedFixture('d1', '10.000', '6.000');
    $planB = rvpReplanPlanB($released);
    $membershipB = rvpMembershipRow($planB['id'], $released['orderId']);

    // Delete the real snapshot the real write path just wrote -- the
    // established "construct the edge case directly" technique this
    // project uses when the real write path structurally cannot reach a
    // given corrupt/edge state (addOrderToPlan()'s own
    // assertSnapshotNonEmpty() guard makes an empty re-plan snapshot
    // unreachable any other way).
    Database::run('DELETE FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);

    assertStatus(function () use ($planB) {
        VehiclePlanService::transitionToPlanned($planB['id']);
    }, 422, 'D: missing snapshot must be rejected with 422');

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('DRAFT', $planRow['status'], 'Plan B stays DRAFT');
});

check('E. missing release history -- snapshot exists, order OUT_FOR_DELIVERY, active membership, but no release history anywhere -- 422', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('e1', [['productName' => 'E1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'OUT_FOR_DELIVERY', 'dispatched_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $fixture['orderId']]);

    $planB = vpoiCreatePlan();
    $membershipId = rvpLegacyFirstTimeMember($planB['id'], $fixture['orderId'], $fixture['retailerId']);
    // A real snapshot row exists for this membership, but NO historical
    // released row exists anywhere for this order -- structurally
    // unreachable via any real write path (addOrderToPlan()'s own
    // assertReplanEligible() would have refused the add), constructed
    // directly to prove transitionToPlanned() itself independently
    // enforces the release-history requirement.
    Database::insert('vehicle_plan_order_items', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_order_id' => $membershipId,
        'vehicle_plan_id' => $planB['id'], 'order_id' => $fixture['orderId'], 'order_item_id' => $fixture['itemIds']['E1'],
        'planned_qty' => '5.000', 'planned_weight_kg' => '5.000', 'planned_volume_ltr' => '0.000',
    ]);

    $historyCount = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_orders WHERE order_id = :o AND released_for_replan_at IS NOT NULL', ['o' => $fixture['orderId']]);
    assertSame(0, $historyCount, 'sanity: genuinely zero release history for this order');

    assertStatus(function () use ($planB) {
        VehiclePlanService::transitionToPlanned($planB['id']);
    }, 422, 'E: missing release history must be rejected with 422');

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('DRAFT', $planRow['status'], 'Plan B stays DRAFT');
});

check('F. invalid status (DELIVERED) -- rejected with 409, not silently treated as first-time or re-plan', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('f1', [['productName' => 'F1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'DELIVERED'], 'id = :id', ['id' => $fixture['orderId']]);

    $plan = vpoiCreatePlan();
    rvpLegacyFirstTimeMember($plan['id'], $fixture['orderId'], $fixture['retailerId']);

    assertStatus(function () use ($plan) {
        VehiclePlanService::transitionToPlanned($plan['id']);
    }, 409, 'F: DELIVERED member must be rejected with 409');
});

check('F2. self-history does not satisfy its own release-history requirement (defense-in-depth, structurally unreachable today)', function () {
    drcSeedBase();
    drcSetAdmin();
    // Constructs the exact loophole the Phase 7E3E audit's own section 4
    // warns against: a membership whose OWN row is (synthetically) both
    // "active-looking" and carries released_for_replan_at, to prove the
    // batched release-history query's own `id NOT IN (current membership
    // ids)` exclusion is real, not merely asserted. The three-state CHECK
    // makes this combination impossible via any real write path (an
    // ACTIVE row can never itself carry released_for_replan_at) --
    // verified here by confirming the direct INSERT itself is rejected by
    // the DB, which is the strongest possible proof the loophole cannot
    // exist in this schema at all.
    $fixture = drcSeedOrderWithItems('f2', [['productName' => 'F2', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'OUT_FOR_DELIVERY', 'dispatched_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $fixture['orderId']]);
    $plan = vpoiCreatePlan();

    $threw = false;
    try {
        Database::insert('vehicle_plan_orders', [
            'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $plan['id'],
            'order_id' => $fixture['orderId'], 'sequence_no' => 1, 'retailer_id' => $fixture['retailerId'],
            'retailer_name' => 'Self', 'retailer_code' => 'SELF',
            'removed_at' => null, 'active_order_id' => $fixture['orderId'],
            'released_for_replan_at' => date('Y-m-d H:i:s'), 'released_by_user_id' => D6A_ADMIN_ID,
            'release_reason' => 'self-history test', 'release_idempotency_key' => Uuid::v4(),
            'release_request_fingerprint' => hash('sha256', Uuid::v4()),
        ]);
    } catch (\Throwable $e) {
        $threw = true;
    }
    assertTrue($threw, 'the three-state CHECK itself refuses an ACTIVE + released_for_replan_at row -- the self-history loophole cannot exist in this schema');
});

// =====================================================================
// G. legacy first-time, no snapshot required
// =====================================================================

check('G. legacy first-time membership with zero snapshot rows still transitions -- no snapshot requirement for FIRST_TIME', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('g1', [['productName' => 'G1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);

    $plan = vpoiCreatePlan();
    $membershipId = rvpLegacyFirstTimeMember($plan['id'], $fixture['orderId'], $fixture['retailerId']);

    $snapshotCount = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipId]);
    assertSame(0, $snapshotCount, 'sanity: genuinely zero snapshot rows');

    $result = VehiclePlanService::transitionToPlanned($plan['id']);
    assertSame('PLANNED', $result['status'], 'legacy first-time membership transitions without any snapshot');
});

// =====================================================================
// H-I. immutability
// =====================================================================

check('H. Plan A historical membership/snapshot byte-identical before and after Plan B transitions to PLANNED', function () {
    drcSeedBase();
    $released = rvpReleasedFixture('h1', '10.000', '6.000');
    $planB = rvpReplanPlanB($released);

    $planAMembershipBefore = rvpMembershipRow($released['planId'], $released['orderId']);
    $snapshotBefore = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $planAMembershipBefore['id']]);

    VehiclePlanService::transitionToPlanned($planB['id']);

    $planAMembershipAfter = rvpMembershipRow($released['planId'], $released['orderId']);
    $snapshotAfter = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $planAMembershipAfter['id']]);
    assertSame($planAMembershipBefore, $planAMembershipAfter, 'Plan A membership row byte-identical');
    assertSame($snapshotBefore, $snapshotAfter, 'Plan A snapshot rows byte-identical');
});

check('I. Plan B snapshot byte-identical before and after its own transition to PLANNED', function () {
    drcSeedBase();
    $released = rvpReleasedFixture('i1', '10.000', '6.000');
    $planB = rvpReplanPlanB($released);
    $membershipB = rvpMembershipRow($planB['id'], $released['orderId']);

    $snapshotBefore = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);
    VehiclePlanService::transitionToPlanned($planB['id']);
    $snapshotAfter = Database::select('SELECT * FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $membershipB['id']]);

    assertSame($snapshotBefore, $snapshotAfter, 'Plan B snapshot rows byte-identical -- transitionToPlanned() never mutates vehicle_plan_order_items');
});

// =====================================================================
// J. tenant isolation
// =====================================================================

check('J. tenant isolation -- a wrong-tenant release-history row never satisfies the classification', function () {
    drcSeedBase();
    drcSetAdmin();
    $fixture = drcSeedOrderWithItems('j1', [['productName' => 'J1', 'quantity' => '5.000', 'weightPerUnit' => '1.000']]);
    Database::update('orders', ['status' => 'OUT_FOR_DELIVERY', 'dispatched_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $fixture['orderId']]);

    $plan = vpoiCreatePlan();
    $membershipId = rvpLegacyFirstTimeMember($plan['id'], $fixture['orderId'], $fixture['retailerId']);
    Database::insert('vehicle_plan_order_items', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_order_id' => $membershipId,
        'vehicle_plan_id' => $plan['id'], 'order_id' => $fixture['orderId'], 'order_item_id' => $fixture['itemIds']['J1'],
        'planned_qty' => '5.000', 'planned_weight_kg' => '5.000', 'planned_volume_ltr' => '0.000',
    ]);

    // A "release history" row exists for this exact order_id, but under
    // the WRONG tenant, on a SEPARATE plan (a real historical release
    // always lives on a different, completed plan -- never the same DRAFT
    // plan under test, and UNIQUE(vehicle_plan_id, order_id) forbids a
    // second row for this order on $plan itself anyway) -- constructible
    // only in a test (order_id collision across tenants never happens in
    // real data), same reasoning eligibleOrders()'s own doc comment
    // already establishes.
    $wrongTenantPlanId = Uuid::v4();
    Database::insert('vehicle_plans', [
        'id' => $wrongTenantPlanId, 'tenant_id' => D6A_TENANT_B, 'plan_number' => 'VP-WT-' . substr($wrongTenantPlanId, -4),
        'plan_date' => date('Y-m-d'), 'vehicle_id' => D6A_VEHICLE_1,
        'driver_name' => 'Wrong Tenant Driver', 'driver_phone' => '9123456780',
        'vehicle_registration_number' => 'MH12AB1234', 'status' => 'COMPLETED', 'created_by_user_id' => D6A_ADMIN_ID,
    ]);
    Database::insert('vehicle_plan_orders', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_B, 'vehicle_plan_id' => $wrongTenantPlanId,
        'order_id' => $fixture['orderId'], 'sequence_no' => 1, 'retailer_id' => $fixture['retailerId'],
        'retailer_name' => 'Wrong Tenant', 'retailer_code' => 'WT1',
        'removed_at' => null, 'active_order_id' => null,
        'released_for_replan_at' => date('Y-m-d H:i:s'), 'released_by_user_id' => D6A_ADMIN_ID,
        'release_reason' => 'wrong-tenant test row', 'release_idempotency_key' => Uuid::v4(),
        'release_request_fingerprint' => hash('sha256', Uuid::v4()),
    ]);

    assertStatus(function () use ($plan) {
        VehiclePlanService::transitionToPlanned($plan['id']);
    }, 422, 'J: a Tenant B release-history row must never authorize a Tenant A membership');
});

// =====================================================================
// K. fixed query count
// =====================================================================

check('K. transitionToPlanned() query count stays fixed, independent of member count', function () {
    drcSeedBase();
    $released1 = rvpReleasedFixture('k1', '5.000', '2.000');
    $planB1 = rvpReplanPlanB($released1);
    $before1 = rvpQuestions();
    VehiclePlanService::transitionToPlanned($planB1['id']);
    $delta1 = rvpQuestions() - $before1;

    drcSeedBase();
    drcSetAdmin();
    $releasedBig = rvpReleasedFixture('k2', '5.000', '2.000');
    $planBBig = vpoiCreatePlan();
    VehiclePlanService::addOrder($planBBig['id'], $releasedBig['orderId']);
    for ($i = 1; $i <= 9; $i++) {
        $fixture = drcSeedOrderWithItems('k2f' . $i, [['productName' => 'K2F' . $i, 'quantity' => '2.000', 'weightPerUnit' => '1.000']]);
        Database::update('orders', ['status' => 'PACKED'], 'id = :id', ['id' => $fixture['orderId']]);
        VehiclePlanService::addOrder($planBBig['id'], $fixture['orderId']);
    }
    $before10 = rvpQuestions();
    VehiclePlanService::transitionToPlanned($planBBig['id']);
    $delta10 = rvpQuestions() - $before10;

    assertTrue(
        abs($delta10 - $delta1) <= 3,
        "query count must not scale with member count: 1-replan-member transition used $delta1 queries, 10-member (1 replan + 9 first-time) transition used $delta10"
    );
});

// =====================================================================
// L-N. zero stock/invoice/payment side effects
// =====================================================================

check('L. zero stock side effects', function () {
    drcSeedBase();
    // rvpReleasedFixture() itself performs a REAL first dispatch of Plan A
    // (via rfrRealDispatch()), which legitimately deducts stock and writes
    // one real SALE stock_movements row -- that is Plan A's own original
    // dispatch, not something transitionToPlanned() does. The baseline is
    // therefore captured AFTER that fixture setup, immediately before the
    // call under test, so this assertion is about transitionToPlanned()'s
    // own side effects specifically, not the fixture's.
    $released = rvpReleasedFixture('l1', '10.000', '6.000');
    $planB = rvpReplanPlanB($released);

    $stockBefore = Database::select('SELECT id, stock_qty FROM products ORDER BY id');
    $movementCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements');
    VehiclePlanService::transitionToPlanned($planB['id']);
    $stockAfter = Database::select('SELECT id, stock_qty FROM products ORDER BY id');
    $movementCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements');

    assertSame($stockBefore, $stockAfter, 'products.stock_qty completely unchanged by transitionToPlanned()');
    assertSame($movementCountBefore, $movementCountAfter, 'stock_movements row count unchanged by transitionToPlanned()');
});

check('M. zero invoice side effects', function () {
    drcSeedBase();
    $released = rvpReleasedFixture('m1', '10.000', '6.000');
    $planB = rvpReplanPlanB($released);

    $invoiceCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM invoices');
    VehiclePlanService::transitionToPlanned($planB['id']);
    $invoiceCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM invoices');

    assertSame($invoiceCountBefore, $invoiceCountAfter, 'invoice count unchanged by transitionToPlanned()');
});

check('N. zero payment side effects', function () {
    drcSeedBase();
    $released = rvpReleasedFixture('n1', '10.000', '6.000');
    $planB = rvpReplanPlanB($released);

    $paymentCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM payments');
    VehiclePlanService::transitionToPlanned($planB['id']);
    $paymentCountAfter = (int) Database::scalar('SELECT COUNT(*) FROM payments');

    assertSame($paymentCountBefore, $paymentCountAfter, 'payment count unchanged by transitionToPlanned()');
});

// =====================================================================
// O. attemptDispatch() genuinely unchanged
// =====================================================================

// O: superseded by Vehicle Planning Phase 7E3E2. This test originally
// proved that Phase 7E3E1 ALONE (transitionToPlanned() only,
// attemptDispatch() deliberately untouched) kept a legitimate re-plan
// Plan B PLANNED-only -- a deliberate, documented boundary of that
// phase. Phase 7E3E2's own explicit job is to widen attemptDispatch()
// to accept exactly this shape (dispatched_at present, invoice present,
// snapshot present, release history present) as an operational
// redispatch -- so the original "still rejected" assertion is now
// intentionally, correctly false. Updated rather than deleted;
// test_vehicle_plan_replan_dispatch.php (Phase 7E3E2's own dedicated
// suite) covers this shape with fuller stock/invoice/audit assertions.
check('O. Phase 7E3E2: attemptDispatch() now accepts a PLANNED plan containing a legitimate re-plan (OUT_FOR_DELIVERY) member', function () {
    drcSeedBase();
    $released = rvpReleasedFixture('o1', '10.000', '6.000');
    $planB = rvpReplanPlanB($released);
    VehiclePlanService::transitionToPlanned($planB['id']);

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('PLANNED', $planRow['status'], 'sanity: Plan B really did reach PLANNED via 7E3E1');

    $result = VehiclePlanService::dispatchPlan($planB['id']);
    assertSame('DISPATCHED', $result['status'], 'O (Phase 7E3E2): attemptDispatch() now accepts a legitimate re-plan member');

    $planRowAfter = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $planB['id']]);
    assertSame('DISPATCHED', $planRowAfter['status'], 'plan reaches DISPATCHED');
    $order = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $released['orderId']]);
    assertSame('OUT_FOR_DELIVERY', $order['status'], 'order status untouched by the operational redispatch');
});

// ---------------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
