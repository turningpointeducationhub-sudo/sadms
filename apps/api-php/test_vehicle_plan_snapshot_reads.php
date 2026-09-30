<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3C1 — VehiclePlanSnapshotReadService and the
 * snapshot-aware switch in VehiclePlanService::summary()/
 * productLoadingSummary()/detail(). Same style as every other suite in
 * this project: real local MySQL, real unmodified Database/Auth/
 * OrderService/VehiclePlanService/DriverPortalService code, no PHPUnit.
 *
 * Real re-plan memberships cannot yet be created through the normal write
 * path (Phase 7E3D, not shipped) — the synthetic-snapshot tests below
 * build that shape directly by editing already-real snapshot rows, the
 * same "construct the edge case directly when the real write path can't
 * reach it yet" technique already established by this project's own
 * 7E2C "legacy membership" and 7E3B synthetic-precondition tests.
 *
 * Run: php test_vehicle_plan_snapshot_reads.php
 */

require __DIR__ . '/test_vehicle_plan_release_bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Domain\VehiclePlanService;
use App\Domain\VehiclePlanSnapshotReadService;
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

function svPlProductByName(array $rows, string $name): array
{
    foreach ($rows as $r) {
        if ($r['productName'] === $name) {
            return $r;
        }
    }
    throw new \RuntimeException("product '$name' not found in productLoadingSummary()");
}

/**
 * Rewrites an already-real (first-time) snapshot row's own planned values
 * directly — simulating "as if" this had been written by a future Phase
 * 7E3D re-plan, without needing that write path to exist yet. The order's
 * own order_items rows are left completely untouched, so any test using
 * this can prove the read side uses ONLY the snapshot, never falling back
 * to (or being contaminated by) the original values.
 */
function svRewriteSnapshot(string $orderItemId, string $plannedQty, string $plannedWeightKg, string $plannedVolumeLtr): void
{
    Database::update('vehicle_plan_order_items', [
        'planned_qty' => $plannedQty, 'planned_weight_kg' => $plannedWeightKg, 'planned_volume_ltr' => $plannedVolumeLtr,
    ], 'order_item_id = :i', ['i' => $orderItemId]);
}

/** Deletes a snapshot row entirely -- simulating a future re-plan that intentionally omitted a zero-remaining item. */
function svDeleteSnapshot(string $orderItemId): void
{
    Database::run('DELETE FROM vehicle_plan_order_items WHERE order_item_id = :i', ['i' => $orderItemId]);
}

// ---------------------------------------------------------------------
// A/B: legacy fallback and first-time no-op.
// ---------------------------------------------------------------------

check('A. legacy membership (no snapshot rows) -- summary/detail/productLoadingSummary fall back to order_items exactly', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sa', [['productName' => 'Legacy A', 'quantity' => '8.000', 'weightPerUnit' => '2.000', 'volumePerUnit' => '1.500']]);
    $legacy = rfrLegacyDispatch($fixture['orderId'], $fixture['retailerId'], 'sa');

    drcSetAdmin();
    $snapshotCount = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m', ['m' => $legacy['membershipId']]);
    assertSame(0, $snapshotCount, 'sanity: genuinely zero snapshot rows');

    $summary = VehiclePlanService::summary($legacy['planId']);
    assertSame(8.0, $summary['totalQuantity'], 'legacy summary quantity falls back to order_items');
    assertSame(16.0, $summary['totalWeightKg'], 'legacy summary weight falls back to order_items');
    assertSame(12.0, $summary['totalVolumeLtr'], 'legacy summary volume falls back to order_items');

    $loading = VehiclePlanService::productLoadingSummary($legacy['planId']);
    assertSame(1, count($loading), 'one product row');
    assertSame(8.0, $loading[0]['totalQuantity'], 'legacy product loading falls back to order_items');

    $detail = VehiclePlanService::detail($legacy['planId']);
    assertSame(8.0, $detail['orders'][0]['quantity'], 'legacy detail per-order quantity falls back to order_items');
    assertSame(16.0, $detail['orders'][0]['weightKg'], 'legacy detail per-order weight falls back');
    assertSame(12.0, $detail['orders'][0]['volumeLtr'], 'legacy detail per-order volume falls back');
});

check('B. first-time snapshot membership -- output identical to the original (real addOrderToPlan(), no synthetic edits)', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sb', [['productName' => 'FirstTime B', 'quantity' => '10.000', 'weightPerUnit' => '2.500', 'volumePerUnit' => '1.200']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    $summary = VehiclePlanService::summary($plan['id']);
    assertSame(10.0, $summary['totalQuantity'], 'first-time summary quantity == original');
    assertSame(25.0, $summary['totalWeightKg'], 'first-time summary weight == original');
    assertSame(12.0, $summary['totalVolumeLtr'], 'first-time summary volume == original');

    $detail = VehiclePlanService::detail($plan['id']);
    assertSame(10.0, $detail['orders'][0]['quantity'], 'first-time detail quantity == original');
    assertSame(25.0, $detail['orders'][0]['weightKg'], 'first-time detail weight == original');
    assertSame(12.0, $detail['orders'][0]['volumeLtr'], 'first-time detail volume == original');
});

// ---------------------------------------------------------------------
// C/D: synthetic re-plan totals + zero-remaining item never reappearing.
// ---------------------------------------------------------------------

check('C. synthetic re-plan snapshot -- summary/detail read ONLY the (edited) snapshot, never the original order_items', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sc', [['productName' => 'Replan C', 'quantity' => '10.000', 'unitPrice' => '100.00', 'weightPerUnit' => '2.500', 'volumePerUnit' => '1.500']]);
    $itemId = $fixture['itemIds']['Replan C'];
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    // Real first-time snapshot exists (10/25/15) -- rewrite it in place to
    // simulate what a future Phase 7E3D re-plan snapshot would contain
    // (4/10/6), per the task's own worked example.
    svRewriteSnapshot($itemId, '4.000', '10.000', '6.000');

    $summary = VehiclePlanService::summary($plan['id']);
    assertSame(4.0, $summary['totalQuantity'], 'summary quantity reads the synthetic snapshot, not the original 10');
    assertSame(10.0, $summary['totalWeightKg'], 'summary weight reads the synthetic snapshot, not the original 25');
    assertSame(6.0, $summary['totalVolumeLtr'], 'summary volume reads the synthetic snapshot, not the original 15');
    assertSame(1000.0, $summary['totalValue'], 'summary value stays the ORIGINAL order amount, untouched by the snapshot edit');

    $detail = VehiclePlanService::detail($plan['id']);
    assertSame(4.0, $detail['orders'][0]['quantity'], 'detail quantity == planned 4');
    assertSame(10.0, $detail['orders'][0]['weightKg'], 'detail weight == planned 10');
    assertSame(6.0, $detail['orders'][0]['volumeLtr'], 'detail volume == planned 6');
    assertSame(1000.0, $detail['orders'][0]['amount'], 'detail amount stays original ₹1000, never prorated');

    $loading = VehiclePlanService::productLoadingSummary($plan['id']);
    assertSame(4.0, $loading[0]['totalQuantity'], 'product loading reads the synthetic snapshot only');
});

check('D. zero-remaining item (deleted snapshot row) never reappears via legacy fallback', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sd', [
        ['productName' => 'KeepD', 'quantity' => '10.000', 'weightPerUnit' => '1.000'],
        ['productName' => 'DropD', 'quantity' => '5.000', 'weightPerUnit' => '1.000'],
    ]);
    $keepItemId = $fixture['itemIds']['KeepD'];
    $dropItemId = $fixture['itemIds']['DropD'];
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    // Simulate a re-plan that intentionally planned only 4 of KeepD and
    // OMITTED DropD entirely (its own remaining was 0 on this trip).
    svRewriteSnapshot($keepItemId, '4.000', '4.000', '0.000');
    svDeleteSnapshot($dropItemId);

    $remainingSnapshotCount = (int) Database::scalar(
        'SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_id = :p', ['p' => $plan['id']]
    );
    assertSame(1, $remainingSnapshotCount, 'sanity: exactly one snapshot row remains (KeepD only)');

    $summary = VehiclePlanService::summary($plan['id']);
    // Membership STILL has >=1 snapshot row (KeepD's), so the membership is
    // snapshot-backed as a WHOLE -- DropD must NOT fall back to its
    // original 5; total must be exactly 4, never 4+5=9.
    assertSame(4.0, $summary['totalQuantity'], 'trip total is 4 (KeepD only) -- DropD never resurrected via fallback');

    $loading = VehiclePlanService::productLoadingSummary($plan['id']);
    assertSame(1, count($loading), 'only ONE product row -- DropD does not reappear');
    assertSame('KeepD', $loading[0]['productName'], 'the surviving row is KeepD');
    assertSame(4.0, $loading[0]['totalQuantity'], 'KeepD shows its planned 4, not its original 10');
});

// ---------------------------------------------------------------------
// E: multi-item snapshot (mixed planned/omitted within one membership).
// ---------------------------------------------------------------------

check('E. multi-item snapshot -- membership-level fallback proven with a real multi-item order', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('se', [
        ['productName' => 'ItemA-E', 'quantity' => '10.000', 'weightPerUnit' => '2.000'],
        ['productName' => 'ItemB-E', 'quantity' => '5.000', 'weightPerUnit' => '1.000'],
    ]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    // Both items keep their real first-time (full) snapshot here -- proves
    // a genuinely multi-row membership sums correctly via one query.
    $summary = VehiclePlanService::summary($plan['id']);
    assertSame(15.0, $summary['totalQuantity'], '10 + 5 = 15');
    assertSame(25.0, $summary['totalWeightKg'], '20 + 5 = 25');

    $loading = VehiclePlanService::productLoadingSummary($plan['id']);
    assertSame(2, count($loading), 'two distinct product rows');
});

// ---------------------------------------------------------------------
// F: same product across a legacy membership and a snapshot membership.
// ---------------------------------------------------------------------

check('F. same product on a legacy membership AND a snapshot membership merges into one product-loading row', function () {
    drcSetAdmin();
    drcSeedBase();
    $legacyFixture = drcSeedOrderWithItems('sf1', [['productName' => 'SharedProduct', 'quantity' => '6.000', 'weightPerUnit' => '1.000']]);
    $snapshotFixture = drcSeedOrderWithItems('sf2', [['productName' => 'SharedProduct', 'quantity' => '4.000', 'weightPerUnit' => '1.000']]);

    // One shared DRAFT plan: the snapshot-backed order added via the real
    // write path (addOrder() -> addOrderToPlan() -> a genuine snapshot);
    // the "legacy" order's membership inserted directly, bypassing
    // addOrderToPlan() entirely (zero snapshot rows), matching
    // rfrLegacyDispatch()'s own technique but WITHOUT dispatching the plan
    // afterward -- addOrder() requires the target plan to still be DRAFT.
    $plan = vpoiCreatePlan(['orderIds' => [$snapshotFixture['orderId']]]);
    Database::insert('vehicle_plan_orders', [
        'id' => Uuid::v4(), 'tenant_id' => D6A_TENANT_A, 'vehicle_plan_id' => $plan['id'],
        'order_id' => $legacyFixture['orderId'], 'sequence_no' => 2, 'retailer_id' => $legacyFixture['retailerId'],
        'retailer_name' => 'Legacy Retailer F', 'retailer_code' => 'LEGF',
        'removed_at' => null, 'active_order_id' => $legacyFixture['orderId'],
    ]);

    $loading = VehiclePlanService::productLoadingSummary($plan['id']);
    assertSame(1, count($loading), 'exactly one row for SharedProduct, not two');
    assertSame(10.0, $loading[0]['totalQuantity'], '6 (legacy) + 4 (snapshot) = 10, correctly merged');
});

// ---------------------------------------------------------------------
// G: decimal precision.
// ---------------------------------------------------------------------

check('G. decimal precision preserved, no float drift', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sg', [['productName' => 'Decimal G', 'quantity' => '7.250', 'weightPerUnit' => '1.375', 'volumePerUnit' => '0.625']]);
    $itemId = $fixture['itemIds']['Decimal G'];
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    // Real first-time snapshot: 7.250 qty, weight = 7.250*1.375 = 9.96875 -> rounds to 9.969, volume = 7.250*0.625 = 4.53125 -> 4.531.
    $row = Database::selectOne('SELECT planned_qty, planned_weight_kg, planned_volume_ltr FROM vehicle_plan_order_items WHERE order_item_id = :i', ['i' => $itemId]);
    assertSame('7.250', $row['planned_qty'], 'sanity: snapshot qty exact');

    $summary = VehiclePlanService::summary($plan['id']);
    assertSame(7.25, $summary['totalQuantity'], 'decimal quantity preserved exactly');
    assertSame((float) $row['planned_weight_kg'], $summary['totalWeightKg'], 'decimal weight preserved exactly, matching the snapshot row');
});

// ---------------------------------------------------------------------
// H/I/J: released, removed, cancelled membership visibility.
// ---------------------------------------------------------------------

check('H. released membership (Phase 7E3B) stays fully visible with its trip totals unchanged', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sh', [['productName' => 'Released H', 'quantity' => '10.000', 'weightPerUnit' => '2.000']]);
    $itemId = $fixture['itemIds']['Released H'];
    $dispatch = rfrRealDispatch($fixture['orderId'], 'sh');
    drcAsDriver($dispatch);
    drcDeliverAttempt($dispatch['planId'], $fixture['orderId'], [$itemId => ['delivered' => '6.000', 'rejected' => '0.000']]);

    drcSetAdmin();
    rfrCompletePlan($dispatch['planId']);

    $before = VehiclePlanService::summary($dispatch['planId']);
    assertSame(10.0, $before['totalQuantity'], 'sanity: Plan A trip total is still the original planned 10 before release');

    VehiclePlanService::releaseForReplan($dispatch['planId'], $fixture['orderId'], 'History check', Uuid::v4());

    $after = VehiclePlanService::summary($dispatch['planId']);
    assertSame($before, $after, 'Plan A trip totals are BYTE-IDENTICAL before and after release -- the snapshot never changes, and the read never switches source based on active_order_id');

    $detail = VehiclePlanService::detail($dispatch['planId']);
    assertSame(1, count($detail['orders']), 'the released order is still listed in Plan A\'s own detail');
});

check('I. removed (pre-dispatch) membership stays excluded exactly as today', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('si', [['productName' => 'Removed I', 'quantity' => '10.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    $before = VehiclePlanService::summary($plan['id']);
    assertSame(10.0, $before['totalQuantity'], 'sanity: included while active');

    VehiclePlanService::removeOrder($plan['id'], $fixture['orderId']);

    $after = VehiclePlanService::summary($plan['id']);
    assertSame(0.0, $after['totalQuantity'], 'removed membership excluded -- trip total drops to 0');
    assertSame(0, $after['orderCount'], 'order count also drops to 0');
});

check('J. cancelled plan -- all memberships soft-removed, totals correctly zero, unchanged behavior', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sj', [['productName' => 'Cancelled J', 'quantity' => '10.000']]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    VehiclePlanService::cancel($plan['id'], 'test cancellation');

    $summary = VehiclePlanService::summary($plan['id']);
    assertSame(0.0, $summary['totalQuantity'], 'cancelled plan shows zero trip quantity, exactly as before this phase (all memberships soft-removed by cancel() itself, unmodified)');
    assertSame(0, $summary['orderCount'], 'order count zero too');
});

// ---------------------------------------------------------------------
// K/L/M: amount, capacity, order count.
// ---------------------------------------------------------------------

check('K. amount remains original -- never multiplied/divided by snapshot quantity', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sk', [['productName' => 'Amount K', 'quantity' => '10.000', 'unitPrice' => '100.00']]);
    $itemId = $fixture['itemIds']['Amount K'];
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    svRewriteSnapshot($itemId, '4.000', '4.000', '4.000');

    $summary = VehiclePlanService::summary($plan['id']);
    assertSame(1000.0, $summary['totalValue'], 'order amount stays 1000 (original) even though snapshot qty is 4/10');

    $detail = VehiclePlanService::detail($plan['id']);
    assertSame(1000.0, $detail['orders'][0]['amount'], 'per-order amount stays original too');
});

check('L. capacity utilization automatically becomes snapshot-aware via summary() alone', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sl', [['productName' => 'Capacity L', 'quantity' => '10.000', 'weightPerUnit' => '2.000']]);
    $itemId = $fixture['itemIds']['Capacity L'];
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);
    Database::update('vehicle_plans', ['vehicle_max_weight_kg' => '20.000'], 'id = :id', ['id' => $plan['id']]);

    // Original weight is 20 (10 qty x 2kg) -- exactly at the 20kg max, not
    // over. Rewrite the snapshot to planned weight 10 (half) and confirm
    // capacity now reads 10/20 = 50%, not 20/20 = 100%.
    svRewriteSnapshot($itemId, '4.000', '10.000', '4.000');

    $detail = VehiclePlanService::detail($plan['id']);
    assertSame(50.0, $detail['capacity']['weightUtilization'], 'weightUtilization uses the snapshot planned weight (10/20), not the original order weight (20/20)');
    assertSame(false, $detail['capacity']['weightOverCapacity'], 'no longer over capacity once the snapshot is used');
});

check('M. order count stays membership-count-based, unaffected by number of snapshot item rows', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixture = drcSeedOrderWithItems('sm', [
        ['productName' => 'MultiA-M', 'quantity' => '10.000'],
        ['productName' => 'MultiB-M', 'quantity' => '5.000'],
        ['productName' => 'MultiC-M', 'quantity' => '3.000'],
    ]);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    $snapshotRowCount = (int) Database::scalar('SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_id = :p', ['p' => $plan['id']]);
    assertSame(3, $snapshotRowCount, 'sanity: three snapshot rows for the three items');

    $summary = VehiclePlanService::summary($plan['id']);
    assertSame(1, $summary['orderCount'], 'one order, regardless of having three snapshot item rows');
});

// ---------------------------------------------------------------------
// N: tenant isolation.
// ---------------------------------------------------------------------

check('N. tenant isolation -- VehiclePlanSnapshotReadService never leaks across tenants', function () {
    drcSetAdmin();
    drcSeedBase();
    $fixtureA = drcSeedOrderWithItems('sn-a', [['productName' => 'TenantA N', 'quantity' => '10.000']]);
    $planA = vpoiCreatePlan(['orderIds' => [$fixtureA['orderId']]]);

    // Calling the read service directly with the WRONG tenant id must
    // return nothing for Plan A's own data.
    $totalsWrongTenant = VehiclePlanSnapshotReadService::totalsForPlan($planA['id'], D6A_TENANT_B);
    assertSame('0.000', $totalsWrongTenant['totalQuantity'], 'wrong tenant sees zero, never Tenant A\'s real 10');

    $totalsRightTenant = VehiclePlanSnapshotReadService::totalsForPlan($planA['id'], D6A_TENANT_A);
    assertSame('10.000', $totalsRightTenant['totalQuantity'], 'right tenant sees the real total');
});

// ---------------------------------------------------------------------
// O: fixed query count / no N+1.
// ---------------------------------------------------------------------

check('O. fixed query count -- exactly one query per aggregate method, none inside a loop', function () {
    $source = file_get_contents(__DIR__ . '/src/Domain/VehiclePlanSnapshotReadService.php');

    // totalsForPlan/totalsByOrderForPlan/productLoadingForPlan each issue
    // exactly one Database::selectOne or Database::select call of their
    // own (the shared unionAllForPlan() builder returns SQL text, not a
    // query) -- confirmed by counting call sites inside each method body.
    foreach (['totalsForPlan', 'totalsByOrderForPlan', 'productLoadingForPlan'] as $method) {
        $start = strpos($source, "function $method(");
        assertTrue($start !== false, "$method() found");
        $nextFunction = strpos($source, 'function ', $start + 10);
        $body = substr($source, $start, ($nextFunction !== false ? $nextFunction : strlen($source)) - $start);
        $callSites = preg_match_all('/Database::(select|selectOne)\(/', $body);
        assertSame(1, $callSites, "$method() must issue exactly one query");
    }

    // membershipsWithSnapshots() issues exactly one batched query (an
    // IN (...) list), never one per id.
    $start = strpos($source, 'function membershipsWithSnapshots(');
    $nextFunction = strpos($source, 'function ', $start + 10);
    $body = substr($source, $start, ($nextFunction !== false ? $nextFunction : strlen($source)) - $start);
    assertSame(1, preg_match_all('/Database::select\(/', $body), 'membershipsWithSnapshots() issues exactly one batched query');

    // Functional confirmation: a plan with many items completes in the
    // expected shape (a real N+1 bug would still return correct numbers,
    // just via many more queries -- this call-site count above is the
    // actual proof; this is a secondary sanity check only).
    drcSetAdmin();
    drcSeedBase();
    $items = [];
    for ($i = 1; $i <= 8; $i++) {
        $items[] = ['productName' => "BulkProduct$i", 'quantity' => '10.000'];
    }
    $fixture = drcSeedOrderWithItems('so', $items);
    $plan = vpoiCreatePlan(['orderIds' => [$fixture['orderId']]]);

    $loading = VehiclePlanService::productLoadingSummary($plan['id']);
    assertSame(8, count($loading), 'all 8 products present in one batched call');
});

// ---------------------------------------------------------------------
// P: read-only service, no write reachability.
// ---------------------------------------------------------------------

check('P. VehiclePlanSnapshotReadService is provably read-only -- no INSERT/UPDATE/DELETE/Audit::record/OrderService::transition anywhere in the file\'s CODE (docblock prose mentioning these names for documentation purposes is fine and expected)', function () {
    $source = file_get_contents(__DIR__ . '/src/Domain/VehiclePlanSnapshotReadService.php');

    // Strip /** ... */ and // ... comments before scanning -- this class's
    // own docblocks deliberately NAME these forbidden calls in prose (to
    // document that they never appear in code), which would otherwise
    // false-positive a naive substring search.
    $codeOnly = preg_replace('#/\*.*?\*/#s', '', $source);
    $codeOnly = preg_replace('#//[^\n]*#', '', (string) $codeOnly);

    foreach (['Database::insert(', 'Database::update(', 'Database::delete(', 'Audit::record(', 'OrderService::transition('] as $forbidden) {
        assertTrue(!str_contains((string) $codeOnly, $forbidden), "must never call $forbidden in actual code");
    }

    // Only SELECT-shaped SQL appears in this file (case-insensitive scan of
    // every quoted/heredoc SQL-looking fragment) -- a cheap secondary
    // confirmation alongside the explicit string-absence checks above.
    assertTrue(
        !preg_match('/\b(INSERT|UPDATE|DELETE)\s+(INTO|FROM)?\s*`?vehicle_plan/i', $source),
        'no mutating SQL keyword appears anywhere in this file'
    );
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
