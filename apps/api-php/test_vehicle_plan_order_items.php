<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E2C — vehicle_plan_order_items snapshot schema +
 * atomic item-snapshot write inside VehiclePlanService::addOrderToPlan().
 * Same style as test_remaining_quantity.php: real local MySQL, real
 * unmodified Database/Auth/OrderService/VehiclePlanService/
 * DriverPortalService/RemainingQuantityService code, no PHPUnit in this
 * project.
 *
 * Run: php test_vehicle_plan_order_items.php
 */

require __DIR__ . '/test_vehicle_plan_order_items_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\RemainingQuantityService;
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

function assertThrowsPdo(callable $fn, string $context): void
{
    try {
        $fn();
    } catch (\PDOException $e) {
        return;
    }
    throw new \RuntimeException("$context: expected a PDOException, nothing was thrown");
}

function rowByItemId(array $rows, string $orderItemId): array
{
    foreach ($rows as $row) {
        if ($row['order_item_id'] === $orderItemId) {
            return $row;
        }
    }
    throw new \RuntimeException("no snapshot row for order_item_id $orderItemId");
}

// ---------------------------------------------------------------------
// A-C: migration.
// ---------------------------------------------------------------------

check('A. migration applies cleanly', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_14_vehicle_plan_order_items.sql') . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('migration produced output/errors: ' . $out);
    }
});

check('B. migration applies twice cleanly (idempotent)', function () {
    $out = shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_14_vehicle_plan_order_items.sql') . ' 2>&1');
    if (trim((string) $out) !== '') {
        throw new \RuntimeException('second run produced output/errors: ' . $out);
    }
});

check('C. table/constraints/FKs/unique correct', function () {
    $columns = Database::select('SHOW COLUMNS FROM vehicle_plan_order_items');
    $names = array_column($columns, 'Field');
    $expected = [
        'id', 'tenant_id', 'vehicle_plan_order_id', 'vehicle_plan_id', 'order_id', 'order_item_id',
        'planned_qty', 'planned_weight_kg', 'planned_volume_ltr', 'created_at',
    ];
    foreach ($expected as $col) {
        if (!in_array($col, $names, true)) {
            throw new \RuntimeException("missing column: $col");
        }
    }

    $fks = Database::select(
        "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_order_items' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    );
    $fkNames = array_column($fks, 'CONSTRAINT_NAME');
    foreach (['fk_vpoi_tenant', 'fk_vpoi_membership', 'fk_vpoi_plan', 'fk_vpoi_order', 'fk_vpoi_order_item'] as $fk) {
        if (!in_array($fk, $fkNames, true)) {
            throw new \RuntimeException("missing FK: $fk");
        }
    }

    $unique = Database::select(
        "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_order_items' AND NON_UNIQUE = 0 AND INDEX_NAME = 'uq_vpoi_membership_item'"
    );
    if ($unique === []) {
        throw new \RuntimeException('missing UNIQUE(vehicle_plan_order_id, order_item_id)');
    }

    // CHECK constraints actually reject bad rows — a direct, deliberately
    // invalid insert bypassing all application logic.
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('c', [['productName' => 'Chk Product', 'quantity' => '10.000']]);
    $itemId = $fixture['itemIds']['Chk Product'];
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];

    assertThrowsPdo(function () use ($fixture, $itemId, $membershipId) {
        Database::insert('vehicle_plan_order_items', [
            'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_order_id' => $membershipId,
            'vehicle_plan_id' => Uuid::v4(), 'order_id' => $fixture['orderId'], 'order_item_id' => $itemId,
            'planned_qty' => '0.000', 'planned_weight_kg' => '1.000', 'planned_volume_ltr' => '1.000',
        ]);
    }, 'planned_qty=0 should violate chk_vpoi_qty_positive');

    assertThrowsPdo(function () use ($fixture, $itemId, $membershipId) {
        Database::insert('vehicle_plan_order_items', [
            'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_order_id' => $membershipId,
            'vehicle_plan_id' => Uuid::v4(), 'order_id' => $fixture['orderId'], 'order_item_id' => $itemId,
            'planned_qty' => '1.000', 'planned_weight_kg' => '-1.000', 'planned_volume_ltr' => '1.000',
        ]);
    }, 'negative planned_weight_kg should violate chk_vpoi_weight_non_negative');

    assertThrowsPdo(function () use ($fixture, $itemId, $membershipId) {
        // Same (vehicle_plan_order_id, order_item_id) pair as the real row
        // addOrderToPlan() already wrote for this membership — violates
        // uq_vpoi_membership_item.
        Database::insert('vehicle_plan_order_items', [
            'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_order_id' => $membershipId,
            'vehicle_plan_id' => Uuid::v4(), 'order_id' => $fixture['orderId'], 'order_item_id' => $itemId,
            'planned_qty' => '1.000', 'planned_weight_kg' => '1.000', 'planned_volume_ltr' => '1.000',
        ]);
    }, 'duplicate (vehicle_plan_order_id, order_item_id) should violate uq_vpoi_membership_item');
});

check('D. no existing row changed by the migration', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('md', [['productName' => 'Unchanged Product', 'quantity' => '5.000']]);
    $before = Database::selectOne('SELECT * FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);

    shell_exec('mysql -u root sadms_delivery6a_test < ' . escapeshellarg(__DIR__ . '/database/migrations/2026_09_14_vehicle_plan_order_items.sql') . ' 2>&1');

    $after = Database::selectOne('SELECT * FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);
    assertSame($before, $after, 'order row must be byte-identical after re-running the migration');
});

// ---------------------------------------------------------------------
// D-F (task numbering): first-time snapshot, multi-item, decimals.
// ---------------------------------------------------------------------

check('E1. first-time single-item snapshot == original ordered values', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('e1', [
        ['productName' => 'Solo', 'quantity' => '10.000', 'unitPrice' => '50.00', 'weightPerUnit' => '2.500', 'volumePerUnit' => '1.200'],
    ]);
    $itemId = $fixture['itemIds']['Solo'];

    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];
    $rows = vpoiSnapshotRows($membershipId);

    assertSame(1, count($rows), 'exactly one snapshot row for one item');
    $row = $rows[0];
    assertSame($itemId, $row['order_item_id'], 'order_item_id');
    assertSame($fixture['orderId'], $row['order_id'], 'order_id');
    assertSame($plan['id'], $row['vehicle_plan_id'], 'vehicle_plan_id');
    assertSame(D6A_TENANT_A, $row['tenant_id'], 'tenant_id');
    assertSame('10.000', $row['planned_qty'], 'planned_qty == original ordered qty');
    assertSame('25.000', $row['planned_weight_kg'], 'planned_weight_kg == original line weight (10 x 2.5)');
    assertSame('12.000', $row['planned_volume_ltr'], 'planned_volume_ltr == original line volume (10 x 1.2)');
});

check('E2. first-time multi-item snapshot — exactly N rows, correct per-item values', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('e2', [
        ['productName' => 'ItemA', 'quantity' => '10.000', 'weightPerUnit' => '2.000'],
        ['productName' => 'ItemB', 'quantity' => '3.000', 'weightPerUnit' => '0.500'],
    ]);
    $itemA = $fixture['itemIds']['ItemA'];
    $itemB = $fixture['itemIds']['ItemB'];

    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];
    $rows = vpoiSnapshotRows($membershipId);

    assertSame(2, count($rows), 'exactly two snapshot rows for two items');
    $rowA = rowByItemId($rows, $itemA);
    $rowB = rowByItemId($rows, $itemB);
    assertSame('10.000', $rowA['planned_qty'], 'ItemA planned_qty');
    assertSame('20.000', $rowA['planned_weight_kg'], 'ItemA planned_weight_kg');
    assertSame('3.000', $rowB['planned_qty'], 'ItemB planned_qty');
    assertSame('1.500', $rowB['planned_weight_kg'], 'ItemB planned_weight_kg');
});

check('F. decimal qty/weight/volume preserved exactly', function () {
    drcSetAdmin();
    drcSeedBase();
    // weightPerUnit/volume chosen so the computed line weight/volume land
    // on exact, non-repeating decimals — this test is about DECIMAL
    // precision preservation, not proportional-rounding behaviour (see
    // G/H below for that).
    $fixture = drcSeedOrderWithItems('f', [
        ['productName' => 'Decimal', 'quantity' => '2.500', 'weightPerUnit' => '1.750', 'volumePerUnit' => '0.450'],
    ]);
    $itemId = $fixture['itemIds']['Decimal'];

    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];
    $row = vpoiSnapshotRows($membershipId)[0];

    assertSame('2.500', $row['planned_qty'], 'exact decimal qty');
    assertSame('4.375', $row['planned_weight_kg'], 'exact decimal weight (2.5 x 1.75)');
    assertSame('1.125', $row['planned_volume_ltr'], 'exact decimal volume (2.5 x 0.45)');
});

// ---------------------------------------------------------------------
// G/H (task numbering: section 20/3): proportional weight+volume math,
// service layer only — no OUT_FOR_DELIVERY membership ever created.
// ---------------------------------------------------------------------

check('G/H. proportional weight+volume math via RemainingQuantityService::forOrderItemsExact() (math/service layer only)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('gh', [
        ['productName' => 'Proportional', 'quantity' => '10.000', 'weightPerUnit' => '2.500', 'volumePerUnit' => '1.500'],
    ]);
    $itemId = $fixture['itemIds']['Proportional'];
    // Real order-level delivery (via the actual, unmodified DriverPortalService),
    // NEVER a re-plan/second vehicle-plan membership — proves the math
    // independent of any (not-yet-built) re-plan eligibility.
    $dispatch = drcDispatch($fixture['orderId'], 'gh');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemId => ['delivered' => '6.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    $result = RemainingQuantityService::forOrderItemsExact([$itemId]);

    assertSame('4.000', $result[$itemId]['remainingQty'], 'remaining 10-6=4');
    // 25.000 (line weight) x 4 / 10 = 10.000
    assertSame('10.000', $result[$itemId]['remainingWeightKg'], 'proportional weight');
    // 15.000 (line volume) x 4 / 10 = 6.000
    assertSame('6.000', $result[$itemId]['remainingVolumeLtr'], 'proportional volume');
});

// ---------------------------------------------------------------------
// I (task numbering: section 21): zero-remaining filter, data layer only.
// ---------------------------------------------------------------------

check('I. zero-remaining item data is correctly zero (the exact input the snapshot filter relies on) — no re-plan membership created', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('zr', [
        ['productName' => 'PartialLeft', 'quantity' => '4.000'],
        ['productName' => 'FullyGone', 'quantity' => '5.000'],
    ]);
    $itemPartial = $fixture['itemIds']['PartialLeft'];
    $itemGone = $fixture['itemIds']['FullyGone'];
    $dispatch = drcDispatch($fixture['orderId'], 'zr');

    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [
        $itemPartial => ['delivered' => '1.000', 'rejected' => '0.000'],
        $itemGone => ['delivered' => '5.000', 'rejected' => '0.000'],
    ]);

    drcSetAdmin();
    $result = RemainingQuantityService::forOrderItemsExact([$itemPartial, $itemGone]);

    assertSame('3.000', $result[$itemPartial]['remainingQty'], 'partial item still has remaining > 0');
    assertSame('0.000', $result[$itemGone]['remainingQty'], 'fully delivered item has remaining == 0 — the snapshot builder would omit this one');

    // Confirm the exact filter condition addOrderToPlan()'s own
    // snapshotOrderItems() uses (remainingQty > 0) against this real data.
    assertTrue(
        \App\Support\Money::compare($result[$itemPartial]['remainingQty'], '0') > 0,
        'PartialLeft passes the > 0 filter'
    );
    assertTrue(
        \App\Support\Money::compare($result[$itemGone]['remainingQty'], '0') <= 0,
        'FullyGone fails the > 0 filter, exactly as the snapshot builder requires'
    );
});

// ---------------------------------------------------------------------
// J/K: remove/cancel preserve snapshots.
// ---------------------------------------------------------------------

check('J. removed membership retains its snapshot rows', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('j', [['productName' => 'RemoveMe', 'quantity' => '7.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];
    $before = vpoiSnapshotRows($membershipId);
    assertSame(1, count($before), 'one snapshot row before removal');

    VehiclePlanService::removeOrder($plan['id'], $fixture['orderId']);

    $membershipAfter = vpoiMembershipRow($plan['id'], $fixture['orderId']);
    assertTrue($membershipAfter['removed_at'] !== null, 'membership row itself is soft-removed, not deleted');
    $after = vpoiSnapshotRows($membershipId);
    assertSame($before, $after, 'snapshot rows byte-identical after removeOrder() — untouched');
});

check('K. cancelled plan retains its snapshot rows', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('k', [['productName' => 'CancelMe', 'quantity' => '9.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];
    $before = vpoiSnapshotRows($membershipId);
    assertSame(1, count($before), 'one snapshot row before cancel');

    VehiclePlanService::cancel($plan['id'], 'no longer needed');

    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $plan['id']]);
    assertSame('CANCELLED', $planRow['status'], 'plan is cancelled');
    $after = vpoiSnapshotRows($membershipId);
    assertSame($before, $after, 'snapshot rows byte-identical after cancel() — untouched, no orphaning');
});

// ---------------------------------------------------------------------
// L: duplicate retry protection.
// ---------------------------------------------------------------------

check('L1. adding an already-active order to the same plan again does not duplicate snapshots', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('l1', [['productName' => 'NoDup', 'quantity' => '6.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];
    $before = vpoiSnapshotRows($membershipId);

    // Repeat add — addOrderToPlan()'s own existing no-op branch (unchanged
    // by this phase) returns before ever reaching snapshot code.
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);

    $after = vpoiSnapshotRows($membershipId);
    assertSame($before, $after, 'no duplicate snapshot rows from a repeat add() on the same plan');
});

check('L2. remove then re-add on the SAME plan (reactivation) does not duplicate or alter snapshots', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('l2', [['productName' => 'Reactivate', 'quantity' => '8.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $membershipId = vpoiMembershipRow($plan['id'], $fixture['orderId'])['id'];
    $originalRows = vpoiSnapshotRows($membershipId);
    assertSame(1, count($originalRows), 'one snapshot row originally');

    VehiclePlanService::removeOrder($plan['id'], $fixture['orderId']);
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);

    // Reactivation reuses the SAME vehicle_plan_orders.id (audit finding) —
    // confirm that here, then confirm the snapshot is untouched.
    $reactivated = vpoiMembershipRow($plan['id'], $fixture['orderId']);
    assertSame($membershipId, $reactivated['id'], 'reactivation reuses the same vehicle_plan_orders.id');
    assertTrue($reactivated['removed_at'] === null, 'membership is active again');

    $afterRows = vpoiSnapshotRows($membershipId);
    assertSame($originalRows, $afterRows, 'snapshot rows byte-identical after remove+re-add — never re-derived');
});

// ---------------------------------------------------------------------
// M: transaction rollback if the snapshot insert fails.
// ---------------------------------------------------------------------

check('M. membership insert succeeds but snapshot insert fails -> ENTIRE transaction rolls back', function () {
    drcSetAdmin();
    drcSeedBase();
    // Deliberate local failure fixture: a hand-crafted order_item with a
    // NEGATIVE weight_kg, inserted directly (bypassing OrderService's own
    // validation, exactly like other edge-case fixtures in this codebase)
    // — order_items.weight_kg itself carries no positivity CHECK, but
    // vehicle_plan_order_items.planned_weight_kg does
    // (chk_vpoi_weight_non_negative), so the proportional snapshot value
    // (negative, since remainingQty==quantity here) will violate it on
    // insert, AFTER the vehicle_plan_orders membership row has already
    // been written in the same transaction.
    $fixture = drcSeedOrderWithItems('m', [['productName' => 'BadWeight', 'quantity' => '5.000']]);
    Database::update('order_items', ['weight_kg' => '-3.000'], 'id = :id', ['id' => $fixture['itemIds']['BadWeight']]);

    assertThrows(\PDOException::class, function () use ($fixture) {
        vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    }, 'snapshot insert must throw when planned_weight_kg would be negative');

    // No vehicle_plans row (create() itself rolled back), no
    // vehicle_plan_orders row, no vehicle_plan_order_items row — full
    // rollback, not a partial state.
    $anyPlan = Database::selectOne(
        "SELECT vp.id FROM vehicle_plans vp
           JOIN vehicle_plan_orders vpo ON vpo.vehicle_plan_id = vp.id
          WHERE vpo.order_id = :o",
        ['o' => $fixture['orderId']]
    );
    assertTrue($anyPlan === null, 'no vehicle_plans/vehicle_plan_orders row survives the rollback');

    $anySnapshot = Database::selectOne(
        'SELECT id FROM vehicle_plan_order_items WHERE order_id = :o',
        ['o' => $fixture['orderId']]
    );
    assertTrue($anySnapshot === null, 'no vehicle_plan_order_items row survives the rollback');
});

check('M2. same failure via addOrder() onto an already-existing DRAFT plan — plan itself survives, membership does not', function () {
    drcSetAdmin();
    drcSeedBase();
    $goodFixture = drcSeedOrderWithItems('m2g', [['productName' => 'Good', 'quantity' => '2.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$goodFixture['orderId']]]);

    $badFixture = drcSeedOrderWithItems('m2b', [['productName' => 'BadWeight2', 'quantity' => '5.000']], ['status' => 'PACKED']);
    Database::update('order_items', ['weight_kg' => '-1.000'], 'id = :id', ['id' => $badFixture['itemIds']['BadWeight2']]);

    assertThrows(\PDOException::class, function () use ($plan, $badFixture) {
        VehiclePlanService::addOrder($plan['id'], $badFixture['orderId']);
    }, 'snapshot insert failure must roll back addOrder() too');

    // The plan itself (created before this call, in its own earlier
    // transaction) is untouched; the FIRST order's own membership/snapshot
    // (already committed) survives; the BAD order never got a membership row.
    $planRow = Database::selectOne('SELECT status FROM vehicle_plans WHERE id = :id', ['id' => $plan['id']]);
    assertSame('DRAFT', $planRow['status'], 'plan itself untouched');
    $badMembership = vpoiMembershipRow($plan['id'], $badFixture['orderId']);
    assertTrue($badMembership === null, 'bad order never got a vehicle_plan_orders row');
    $goodMembership = vpoiMembershipRow($plan['id'], $goodFixture['orderId']);
    assertTrue($goodMembership !== null && $goodMembership['removed_at'] === null, 'earlier good membership unaffected');
});

// ---------------------------------------------------------------------
// N: tenant isolation.
// ---------------------------------------------------------------------

check('N. tenant isolation — Tenant A cannot create snapshot rows via a Tenant B order', function () {
    drcSetAdmin();
    drcSeedBase();
    $tenantAOrder = drcSeedOrderWithItems('n-a', [['productName' => 'TenantAItem', 'quantity' => '4.000']]);
    $tenantBOrder = drcSeedOrderWithItems('n-b', [['productName' => 'TenantBItem', 'quantity' => '4.000']], ['tenant_id' => D6A_TENANT_B]);

    drcSetAdmin(D6A_TENANT_A);
    $plan = vpoiCreatePlan(['orderIds' => [$tenantAOrder['orderId']]]);

    // Tenant A's own session tries to add Tenant B's order — the existing,
    // unmodified order-row lock (Database::lockRow('orders', $orderId,
    // $tenantId)) already rejects this before addOrderToPlan() reaches any
    // snapshot code.
    assertThrows(HttpException::class, function () use ($plan, $tenantBOrder) {
        VehiclePlanService::addOrder($plan['id'], $tenantBOrder['orderId']);
    }, 'Tenant A adding a Tenant B order must be rejected');

    $crossTenantSnapshot = Database::selectOne(
        'SELECT id FROM vehicle_plan_order_items WHERE order_id = :o',
        ['o' => $tenantBOrder['orderId']]
    );
    assertTrue($crossTenantSnapshot === null, 'no snapshot row was ever created for the Tenant B order');

    // The Tenant A order's own snapshot row is correctly tenant_id = A.
    $membershipId = vpoiMembershipRow($plan['id'], $tenantAOrder['orderId'])['id'];
    $row = vpoiSnapshotRows($membershipId)[0];
    assertSame(D6A_TENANT_A, $row['tenant_id'], 'snapshot tenant_id matches the owning tenant');
});

// ---------------------------------------------------------------------
// O: concurrent same-order/two-plan collision behaviour unchanged.
// ---------------------------------------------------------------------

check('O. same-order two-plan collision (activeElsewhere) still rejected before any snapshot is created', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('o', [['productName' => 'Contested', 'quantity' => '3.000']]);
    $planA = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    $planB = vpoiCreatePlan();

    assertThrows(HttpException::class, function () use ($planB, $fixture) {
        VehiclePlanService::addOrder($planB['id'], $fixture['orderId']);
    }, 'adding an order already active on Plan A into Plan B must still 409');

    $membershipB = vpoiMembershipRow($planB['id'], $fixture['orderId']);
    assertTrue($membershipB === null, 'Plan B never got a membership row for the contested order');
    $snapshotForB = Database::selectOne(
        "SELECT vpoi.id FROM vehicle_plan_order_items vpoi
           JOIN vehicle_plan_orders vpo ON vpo.id = vpoi.vehicle_plan_order_id
          WHERE vpo.vehicle_plan_id = :p",
        ['p' => $planB['id']]
    );
    assertTrue($snapshotForB === null, 'Plan B has zero snapshot rows for the contested order');

    // Plan A's own snapshot is untouched.
    $membershipA = vpoiMembershipRow($planA['id'], $fixture['orderId']);
    assertSame(1, count(vpoiSnapshotRows($membershipA['id'])), 'Plan A keeps its own single snapshot row');
});

// ---------------------------------------------------------------------
// P: legacy membership (no snapshot rows) reactivation creates a fresh
// snapshot once.
// ---------------------------------------------------------------------

check('P. legacy pre-7E2C membership (no snapshot rows) safely reactivated -> snapshot created once', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('p', [['productName' => 'Legacy', 'quantity' => '6.000', 'weightPerUnit' => '1.200']], ['status' => 'PACKED']);
    $itemId = $fixture['itemIds']['Legacy'];

    $plan = vpoiCreatePlan();

    // Simulate a pre-7E2C membership: a hand-crafted, already-REMOVED
    // vehicle_plan_orders row with NO snapshot rows — exactly what every
    // real production membership created before this phase shipped looks
    // like (confirmed in the Phase 7E2C audit's own production read).
    $legacyMembershipId = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $legacyMembershipId, 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $plan['id'],
        'order_id' => $fixture['orderId'], 'sequence_no' => 1, 'retailer_id' => $fixture['retailerId'],
        'retailer_name' => 'Legacy Retailer', 'retailer_code' => 'LEG1',
        'removed_at' => \App\Support\Clock::utc(), 'active_order_id' => null,
    ]);
    assertSame(0, count(vpoiSnapshotRows($legacyMembershipId)), 'legacy membership starts with zero snapshot rows');

    // Real reactivation, through the real write path.
    VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);

    $reactivated = vpoiMembershipRow($plan['id'], $fixture['orderId']);
    assertSame($legacyMembershipId, $reactivated['id'], 'reactivation reuses the legacy row\'s own id');
    assertTrue($reactivated['removed_at'] === null, 'membership active again');

    $rows = vpoiSnapshotRows($legacyMembershipId);
    assertSame(1, count($rows), 'snapshot created fresh, once, on this safe reactivation');
    assertSame($itemId, $rows[0]['order_item_id'], 'order_item_id');
    assertSame('6.000', $rows[0]['planned_qty'], 'planned_qty == current first-time remaining (== full ordered qty)');
    assertSame('7.200', $rows[0]['planned_weight_kg'], 'planned_weight_kg == current first-time remaining weight');
});

// ---------------------------------------------------------------------
// Q: existing plan totals unchanged.
// ---------------------------------------------------------------------

check('Q. plan totals (summary/detail) unaffected by the new snapshot table', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('q', [
        ['productName' => 'TotalsA', 'quantity' => '10.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'TotalsB', 'quantity' => '5.000', 'weightPerUnit' => '2.000'],
    ]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    $summary = VehiclePlanService::summary($plan['id']);
    // 15 total qty, 10x1 + 5x2 = 20 weight — computed from orders.total_*
    // exactly as before this phase, never from the new snapshot table.
    assertSame(15.0, $summary['totalQuantity'], 'totalQuantity unchanged (live orders column)');
    assertSame(20.0, $summary['totalWeightKg'], 'totalWeightKg unchanged (live orders column)');

    $loading = VehiclePlanService::productLoadingSummary($plan['id']);
    assertSame(2, count($loading), 'productLoadingSummary still reads order_items directly, one row per product');
});

// ---------------------------------------------------------------------
// R: eligibility statuses unchanged.
// ---------------------------------------------------------------------

check('R1. OUT_FOR_DELIVERY order is still rejected — no eligibility widening', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('r1', [['productName' => 'OfdBlocked', 'quantity' => '4.000']], ['status' => 'OUT_FOR_DELIVERY']);
    $plan = vpoiCreatePlan();

    assertThrows(HttpException::class, function () use ($plan, $fixture) {
        VehiclePlanService::addOrder($plan['id'], $fixture['orderId']);
    }, 'OUT_FOR_DELIVERY must still be rejected by addOrderToPlan()');

    assertTrue(vpoiMembershipRow($plan['id'], $fixture['orderId']) === null, 'no membership row created');
});

check('R2. ORDER_ELIGIBLE_STATUSES constant is still exactly APPROVED/PACKED (source-verified)', function () {
    $source = file_get_contents(__DIR__ . '/src/Domain/VehiclePlanService.php');
    if (!preg_match("/private const ORDER_ELIGIBLE_STATUSES = \['APPROVED', 'PACKED'\];/", $source)) {
        throw new \RuntimeException('ORDER_ELIGIBLE_STATUSES changed from its Phase 7E2C-audited value');
    }
});

// ---------------------------------------------------------------------
// T: no stock/invoice/order-status side effect from addOrderToPlan().
// ---------------------------------------------------------------------

check('T. addOrder() has zero stock/invoice/order-status side effects', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('t', [['productName' => 'SideEffect', 'quantity' => '4.000']], ['status' => 'PACKED']);
    $orderBefore = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);
    assertSame('PACKED', $orderBefore['status'], 'sanity: order starts PACKED (P35: the only plannable status)');

    vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    $orderAfter = Database::selectOne('SELECT status FROM orders WHERE id = :id', ['id' => $fixture['orderId']]);
    assertSame('PACKED', $orderAfter['status'], 'order status untouched by addOrderToPlan()');

    $stockMovements = (int) Database::scalar('SELECT COUNT(*) FROM stock_movements WHERE 1=1');
    assertSame(0, $stockMovements, 'zero stock_movements rows from adding to a plan');
    $invoices = (int) Database::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $fixture['orderId']]);
    assertSame(0, $invoices, 'zero invoices from adding to a plan');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
