<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 7E3C3 — VehiclePlanSummaryController's additive
 * "Planned This Trip Quantity"/"Planned This Trip Weight (KG)" fields (JSON
 * and both XLSX sheets). Same real-DB, real-code style as
 * test_vehicle_plan_summary.php, sharing its own bootstrap and DB
 * (sadms_vps_test) — this file only adds the fixtures/assertions specific
 * to the new snapshot-aware planned columns.
 *
 * This bootstrap's own vpsSeedPlanWithOneOrder() inserts every row
 * directly (never through VehiclePlanService/addOrderToPlan()), so every
 * fixture it builds is, by construction, a "legacy" (zero
 * vehicle_plan_order_items rows) membership — exactly what this file's own
 * legacy-plan test needs with no extra setup. Snapshot-backed, released,
 * and removed shapes are built the same "construct the edge case directly"
 * way every prior Vehicle Planning phase's tests already establish, via a
 * few small local helpers below.
 *
 * Run: php test_vehicle_plan_summary_planned_trip.php
 */

require __DIR__ . '/test_vehicle_plan_summary_bootstrap.php';

use App\Core\Database;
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
        echo "FAIL: $label -- " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context): void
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

// ---------------------------------------------------------------------
// fixture helpers
// ---------------------------------------------------------------------

function vptMembershipId(string $planId, string $orderId): string
{
    $row = Database::selectOne(
        'SELECT id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $orderId]
    );

    return $row['id'] ?? throw new \RuntimeException('missing membership');
}

/** Attaches a real vehicle_plan_order_items row for one order_item — makes the membership snapshot-backed. */
function vptAttachSnapshot(string $planId, string $orderId, string $tenant, string $orderItemId, string $plannedQty, string $plannedWeight, string $plannedVolume = '0.000'): void
{
    Database::insert('vehicle_plan_order_items', [
        'id' => Uuid::v4(), 'tenant_id' => $tenant, 'vehicle_plan_order_id' => vptMembershipId($planId, $orderId),
        'vehicle_plan_id' => $planId, 'order_id' => $orderId, 'order_item_id' => $orderItemId,
        'planned_qty' => $plannedQty, 'planned_weight_kg' => $plannedWeight, 'planned_volume_ltr' => $plannedVolume,
    ]);
}

/** A second order_items line on an already-seeded order. */
function vptAddSecondItem(string $orderId, string $productName, string $qty, string $weight): string
{
    $itemId = Uuid::v4();
    Database::insert('order_items', [
        'id' => $itemId, 'order_id' => $orderId, 'product_id' => Uuid::v4(),
        'product_name' => $productName, 'sku' => 'SKU-' . substr($itemId, -4), 'unit_code' => 'PCS',
        'quantity' => $qty, 'weight_kg' => $weight, 'volume_ltr' => '0.000',
    ]);

    return $itemId;
}

/** Turns an ACTIVE membership into the RELEASED_POST_COMPLETION shape directly (real releaseForReplan() isn't reachable from this read-only, service-bypassing bootstrap). */
function vptReleaseMembership(string $planId, string $orderId): void
{
    Database::update('vehicle_plan_orders', [
        'active_order_id' => null,
        'released_for_replan_at' => date('Y-m-d H:i:s'),
        'released_by_user_id' => VPS_ADMIN_ID,
        'release_reason' => 'Test release fixture for Phase 7E3C3',
        'release_idempotency_key' => Uuid::v4(),
        'release_request_fingerprint' => hash('sha256', Uuid::v4()),
    ], 'vehicle_plan_id = :p AND order_id = :o', ['p' => $planId, 'o' => $orderId]);
}

/** Turns an ACTIVE membership into the REMOVED_PRE_DISPATCH shape directly. */
function vptRemoveMembership(string $planId, string $orderId): void
{
    Database::update('vehicle_plan_orders', [
        'active_order_id' => null,
        'removed_at' => date('Y-m-d H:i:s'),
    ], 'vehicle_plan_id = :p AND order_id = :o', ['p' => $planId, 'o' => $orderId]);
}

function vptQuestions(): int
{
    return (int) (Database::selectOne("SHOW GLOBAL STATUS LIKE 'Questions'")['Value'] ?? 0);
}

$today = date('Y-m-d');

// =====================================================================
// A. Existing headers stay stable — new columns strictly appended
// =====================================================================

check('A. Existing Summary headers unchanged (15, same text/order/index); new columns only at 16-17', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000001', VPS_TENANT_A, ['plan_date' => $today]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Vehicle Plan Summary');

    $expected = [
        'A4' => 'Sr No', 'B4' => 'Vehicle Plan No', 'C4' => 'Plan Date', 'D4' => 'Status',
        'E4' => 'Vehicle Number', 'F4' => 'Vehicle Type', 'G4' => 'Driver Name', 'H4' => 'Driver Mobile',
        'I4' => 'Starting Godown', 'J4' => 'Total Stops', 'K4' => 'Total Orders',
        'L4' => 'Total Ordered Quantity', 'M4' => 'Total Weight (KG)', 'N4' => 'Dispatched At', 'O4' => 'Completed At',
    ];
    foreach ($expected as $cell => $text) {
        assertSame($text, $sheet->getCell($cell)->getValue(), "cell $cell");
    }
    assertSame('Planned This Trip Quantity', $sheet->getCell('P4')->getValue(), 'new column 16');
    assertSame('Planned This Trip Weight (KG)', $sheet->getCell('Q4')->getValue(), 'new column 17');
    assertSame(null, $sheet->getCell('R4')->getValue(), 'nothing beyond column 17');
});

check('A2. Order Details headers -- 2026-09-24 combined-table layout (intentionally changed, not the old per-item sheet)', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000002', VPS_TENANT_A, ['plan_date' => $today]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');

    $expected = [
        'A5' => 'SR. NO.', 'B5' => 'PLAN DATE', 'C5' => 'VEHICLE PLAN NO. / TRIP', 'D5' => 'SALESMAN',
        'E5' => 'INVOICE NO.', 'F5' => 'SHOP NAME',
    ];
    foreach ($expected as $cell => $text) {
        assertSame($text, $sheet->getCell($cell)->getValue(), "cell $cell");
    }
    // One product (the fixture's default "Test Product") -> one product
    // column at G, then BILL AMT. at H, RECEIVED (CASH/ONLINE) merged at
    // I:J, BALANCE/TOTAL/REMARK at K/L/M.
    assertSame('BILL AMT.', $sheet->getCell('H5')->getValue(), 'BILL AMT. header, right after the one product column');
    assertSame('RECEIVED', $sheet->getCell('I4')->getValue(), 'RECEIVED merged header over CASH/ONLINE');
    assertSame('CASH', $sheet->getCell('I5')->getValue(), 'CASH sub-header');
    assertSame('ONLINE', $sheet->getCell('J5')->getValue(), 'ONLINE sub-header');
    assertSame('BALANCE', $sheet->getCell('K5')->getValue(), 'BALANCE header');
    assertSame('TOTAL', $sheet->getCell('L5')->getValue(), 'TOTAL header');
    assertSame('REMARK', $sheet->getCell('M5')->getValue(), 'REMARK header');
});

// =====================================================================
// B. Legacy plan — planned == original everywhere
// =====================================================================

check('B. Legacy plan (no snapshot rows) -- planned equals original in JSON, Summary and Details', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000003', VPS_TENANT_A, ['plan_date' => $today], [
        'total_quantity' => '10.000', 'total_weight_kg' => '25.000',
    ], ['quantity' => '10.000', 'weight_kg' => '25.000']);

    $snapshotRows = (int) Database::scalar(
        'SELECT COUNT(*) FROM vehicle_plan_order_items WHERE vehicle_plan_order_id = :m',
        ['m' => vptMembershipId($f['planId'], $f['orderId'])]
    );
    assertSame(0, $snapshotRows, 'sanity: genuinely legacy');

    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    $row = $report['rows'][0];
    assertSame(10.0, $row['totalQuantity'], 'JSON totalQuantity');
    assertSame(25.0, $row['totalWeightKg'], 'JSON totalWeightKg');
    assertSame(10.0, $row['plannedTripQuantity'], 'JSON plannedTripQuantity equals original for legacy');
    assertSame(25.0, $row['plannedTripWeightKg'], 'JSON plannedTripWeightKg equals original for legacy');
    assertSame(10.0, $report['totals']['plannedTripQuantity'], 'JSON totals.plannedTripQuantity');
    assertSame(25.0, $report['totals']['plannedTripWeightKg'], 'JSON totals.plannedTripWeightKg');

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $summarySheet = $export['spreadsheet']->getSheetByName('Vehicle Plan Summary');
    assertSame(10.0, $summarySheet->getCell('L5')->getValue(), 'Summary Total Ordered Quantity');
    assertSame(25.0, $summarySheet->getCell('M5')->getValue(), 'Summary Total Weight');
    assertSame(10.0, $summarySheet->getCell('P5')->getValue(), 'Summary Planned This Trip Quantity');
    assertSame(25.0, $summarySheet->getCell('Q5')->getValue(), 'Summary Planned This Trip Weight');

    // 2026-09-24 -- the combined Order Details sheet shows only ONE quantity
    // per product column (the planned-this-trip figure, matching the Client
    // Report's own established semantics) -- there is no separate "original
    // quantity" cell any more. One product ("Test Product") -> column G.
    $detailSheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame(10.0, $detailSheet->getCell('G6')->getValue(), 'Details product column shows the planned (== original, legacy) quantity');
});

// =====================================================================
// C. First-time snapshot -- planned == original, genuinely via the snapshot branch
// =====================================================================

check('C. First-time snapshot (snapshot mirrors original) -- planned equals original, no discrepancy', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000004', VPS_TENANT_A, ['plan_date' => $today], [
        'total_quantity' => '10.000', 'total_weight_kg' => '25.000',
    ], ['quantity' => '10.000', 'weight_kg' => '25.000']);
    $itemId = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $f['orderId']])['id'];
    vptAttachSnapshot($f['planId'], $f['orderId'], VPS_TENANT_A, $itemId, '10.000', '25.000');

    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    $row = $report['rows'][0];
    assertSame(10.0, $row['totalQuantity'], 'JSON totalQuantity');
    assertSame(10.0, $row['plannedTripQuantity'], 'JSON plannedTripQuantity, via the snapshot branch this time');
    assertSame(25.0, $row['plannedTripWeightKg'], 'JSON plannedTripWeightKg, via the snapshot branch');

    // 2026-09-24 -- one product column (G) shows the planned quantity, which
    // equals the original here (first-time snapshot mirrors it exactly).
    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $detailSheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame(10.0, $detailSheet->getCell('G6')->getValue(), 'Details product column shows the planned (== original here) quantity');
});

// =====================================================================
// D. Synthetic re-plan -- planned genuinely differs from original
// =====================================================================

check('D. Synthetic re-plan (qty 10->4, weight 25->10) -- JSON, Summary and Details all show both figures correctly', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000005', VPS_TENANT_A, ['plan_date' => $today], [
        'total_quantity' => '10.000', 'total_weight_kg' => '25.000',
    ], ['quantity' => '10.000', 'weight_kg' => '25.000']);
    $itemId = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $f['orderId']])['id'];
    vptAttachSnapshot($f['planId'], $f['orderId'], VPS_TENANT_A, $itemId, '4.000', '10.000');

    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    $row = $report['rows'][0];
    assertSame(10.0, $row['totalQuantity'], 'JSON original quantity unaffected');
    assertSame(25.0, $row['totalWeightKg'], 'JSON original weight unaffected');
    assertSame(4.0, $row['plannedTripQuantity'], 'JSON planned quantity reflects the reduced snapshot');
    assertSame(10.0, $row['plannedTripWeightKg'], 'JSON planned weight reflects the reduced snapshot');

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $summarySheet = $export['spreadsheet']->getSheetByName('Vehicle Plan Summary');
    assertSame(10.0, $summarySheet->getCell('L5')->getValue(), 'Summary original quantity');
    assertSame(25.0, $summarySheet->getCell('M5')->getValue(), 'Summary original weight');
    assertSame(4.0, $summarySheet->getCell('P5')->getValue(), 'Summary planned quantity');
    assertSame(10.0, $summarySheet->getCell('Q5')->getValue(), 'Summary planned weight');

    // 2026-09-24 -- Order Details shows only the PLANNED figure (4), never
    // the original (10) -- there is no separate "original quantity" cell in
    // the combined sheet at all any more.
    $detailSheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame(4.0, $detailSheet->getCell('G6')->getValue(), 'Details product column shows the reduced PLANNED quantity, not the original 10');
});

// =====================================================================
// E. Omitted item -- row preserved, planned = 0, Summary excludes it from the planned sum
// =====================================================================

check('E. Omitted item -- 2026-09-24: Item B has zero planned qty everywhere in the export, so its column is COMPLETELY OMITTED (per the dynamic-column rule); Item A still shows its planned 4', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000006', VPS_TENANT_A, ['plan_date' => $today], [
        'total_quantity' => '15.000', 'total_weight_kg' => '30.000',
    ], ['product_name' => 'Item A', 'quantity' => '10.000', 'weight_kg' => '20.000']);
    $itemBId = vptAddSecondItem($f['orderId'], 'Item B', '5.000', '10.000');
    $itemARow = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o AND product_name = :n', ['o' => $f['orderId'], 'n' => 'Item A']);
    // Only Item A gets a snapshot row -- Item B is intentionally omitted (a future re-plan that dropped it entirely).
    vptAttachSnapshot($f['planId'], $f['orderId'], VPS_TENANT_A, $itemARow['id'], '4.000', '8.000');

    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    $row = $report['rows'][0];
    assertSame(15.0, $row['totalQuantity'], 'original total: both items (10+5)');
    assertSame(30.0, $row['totalWeightKg'], 'original total: both items (20+10)');
    assertSame(4.0, $row['plannedTripQuantity'], 'planned total: only Item A, B excluded entirely');
    assertSame(8.0, $row['plannedTripWeightKg'], 'planned total: only Item A, B excluded entirely');

    // Combined sheet: ONE row for this order (not one per item); Item A's
    // product column shows 4 (its planned qty); Item B has NO column at all
    // anywhere in the workbook, since its resolved planned qty is 0 in
    // every exported row -- exactly the "completely omit products with no
    // exported quantity" rule.
    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame(1, $sheet->getCell('A6')->getValue(), 'exactly one order row');
    assertSame('TOTAL', $sheet->getCell('A7')->getValue(), 'row 7 is TOTAL -- confirms only one order row');
    assertSame(4.0, $sheet->getCell('G6')->getValue(), 'Item A planned quantity in its own column');
    $headerG = (string) $sheet->getCell('G5')->getValue();
    assertTrue(str_starts_with($headerG, 'Item A'), "column G must be Item A's column, got: $headerG");
    $itemBColumn = null;
    foreach (['G', 'H', 'I'] as $letter) {
        if (str_starts_with((string) $sheet->getCell($letter . '5')->getValue(), 'Item B')) { $itemBColumn = $letter; }
    }
    assertSame(null, $itemBColumn, 'Item B must have NO column anywhere -- it never rides on any exported trip with a non-zero planned quantity');
});

// =====================================================================
// F. Released membership -- stays visible, planned reflects the frozen trip
// =====================================================================

check('F. Released-for-replan membership stays visible with its frozen trip planned total', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000007', VPS_TENANT_A, ['plan_date' => $today, 'status' => 'COMPLETED'], [
        'total_quantity' => '10.000', 'total_weight_kg' => '20.000',
    ], ['quantity' => '10.000', 'weight_kg' => '20.000']);
    $itemId = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $f['orderId']])['id'];
    vptAttachSnapshot($f['planId'], $f['orderId'], VPS_TENANT_A, $itemId, '10.000', '20.000');
    vptReleaseMembership($f['planId'], $f['orderId']);

    $membership = Database::selectOne('SELECT * FROM vehicle_plan_orders WHERE vehicle_plan_id = :p', ['p' => $f['planId']]);
    assertSame(null, $membership['removed_at'], 'sanity: released, not removed');
    assertTrue($membership['released_for_replan_at'] !== null, 'sanity: genuinely released');

    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    assertSame(1, count($report['rows']), 'released plan still appears');
    $row = $report['rows'][0];
    assertSame(1, $row['orderCount'], 'released order still counted');
    assertSame(10.0, $row['plannedTripQuantity'], 'planned total reflects the frozen trip snapshot');
    assertSame(20.0, $row['plannedTripWeightKg'], 'planned total reflects the frozen trip snapshot');
});

// =====================================================================
// G. Removed membership -- excluded exactly as today, not resurrected
// =====================================================================

check('G. Removed (pre-dispatch) membership excluded from planned totals too', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000008', VPS_TENANT_A, ['plan_date' => $today], [
        'total_quantity' => '10.000', 'total_weight_kg' => '20.000',
    ], ['quantity' => '10.000', 'weight_kg' => '20.000']);
    $itemId = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $f['orderId']])['id'];
    vptAttachSnapshot($f['planId'], $f['orderId'], VPS_TENANT_A, $itemId, '10.000', '20.000');
    vptRemoveMembership($f['planId'], $f['orderId']);

    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    $row = $report['rows'][0];
    assertSame(0, $row['orderCount'], 'removed order excluded');
    assertSame(0.0, $row['plannedTripQuantity'], 'planned total zero -- snapshot row existing does not resurrect a removed membership');
});

// =====================================================================
// H. Cancelled plan -- preserved current behaviour
// =====================================================================

check('H. Cancelled plan -- plan row still listed, planned totals zero', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000009', VPS_TENANT_A, ['plan_date' => $today, 'status' => 'CANCELLED']);
    vptRemoveMembership($f['planId'], $f['orderId']);

    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    assertSame(1, count($report['rows']), 'cancelled plan still listed');
    $row = $report['rows'][0];
    assertSame(0, $row['orderCount'], 'cancelled -- zero orders');
    assertSame(0.0, $row['plannedTripQuantity'], 'cancelled -- zero planned quantity');
    assertSame(0.0, $row['plannedTripWeightKg'], 'cancelled -- zero planned weight');
});

// =====================================================================
// I. Mixed report range -- no double counting
// =====================================================================

check('I. Mixed report range (legacy + first-time + released + re-plan + cancelled) -- all totals correct', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();

    $legacy = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-00000000000a', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'MIX-LEG'], [
        'total_quantity' => '3.000', 'total_weight_kg' => '6.000',
    ], ['quantity' => '3.000', 'weight_kg' => '6.000']);

    $firstTime = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-00000000000b', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'MIX-FT'], [
        'total_quantity' => '5.000', 'total_weight_kg' => '9.000',
    ], ['quantity' => '5.000', 'weight_kg' => '9.000']);
    $ftItem = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $firstTime['orderId']])['id'];
    vptAttachSnapshot($firstTime['planId'], $firstTime['orderId'], VPS_TENANT_A, $ftItem, '5.000', '9.000');

    $released = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-00000000000c', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'MIX-REL', 'status' => 'COMPLETED'], [
        'total_quantity' => '7.000', 'total_weight_kg' => '11.000',
    ], ['quantity' => '7.000', 'weight_kg' => '11.000']);
    $relItem = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $released['orderId']])['id'];
    vptAttachSnapshot($released['planId'], $released['orderId'], VPS_TENANT_A, $relItem, '7.000', '11.000');
    vptReleaseMembership($released['planId'], $released['orderId']);

    $replan = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-00000000000d', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'MIX-REPLAN'], [
        'total_quantity' => '10.000', 'total_weight_kg' => '25.000',
    ], ['quantity' => '10.000', 'weight_kg' => '25.000']);
    $rpItem = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $replan['orderId']])['id'];
    vptAttachSnapshot($replan['planId'], $replan['orderId'], VPS_TENANT_A, $rpItem, '4.000', '10.000');

    $cancelled = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-00000000000e', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'MIX-CANC', 'status' => 'CANCELLED']);
    vptRemoveMembership($cancelled['planId'], $cancelled['orderId']);

    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    assertSame(5, count($report['rows']), 'all 5 plans appear');

    $byNumber = [];
    foreach ($report['rows'] as $r) {
        $byNumber[$r['planNumber']] = $r;
    }
    assertSame(3.0, $byNumber['MIX-LEG']['plannedTripQuantity'], 'legacy planned = original');
    assertSame(5.0, $byNumber['MIX-FT']['plannedTripQuantity'], 'first-time planned = original');
    assertSame(7.0, $byNumber['MIX-REL']['plannedTripQuantity'], 'released planned = frozen trip');
    assertSame(4.0, $byNumber['MIX-REPLAN']['plannedTripQuantity'], 'replan planned = reduced snapshot');
    assertSame(0.0, $byNumber['MIX-CANC']['plannedTripQuantity'], 'cancelled planned = 0');

    // No double counting: overall totals are the plain sum of the 5 rows above.
    assertSame(3.0 + 5.0 + 7.0 + 4.0 + 0.0, $report['totals']['plannedTripQuantity'], 'totals.plannedTripQuantity is the exact sum, no double counting');
    assertSame(6.0 + 9.0 + 11.0 + 10.0 + 0.0, $report['totals']['plannedTripWeightKg'], 'totals.plannedTripWeightKg is the exact sum, no double counting');
});

// =====================================================================
// J. Amount unchanged
// =====================================================================

check('J. Order Total Amount stays original even when the snapshot is reduced -- no planned amount anywhere', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-00000000000f', VPS_TENANT_A, ['plan_date' => $today], [
        'total_amount' => '1000.00', 'total_quantity' => '10.000', 'total_weight_kg' => '25.000',
    ], ['quantity' => '10.000', 'weight_kg' => '25.000']);
    $itemId = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $f['orderId']])['id'];
    vptAttachSnapshot($f['planId'], $f['orderId'], VPS_TENANT_A, $itemId, '4.000', '10.000');

    // 2026-09-24 -- "Order Total Amount" is now "BILL AMT.", the column
    // right after the one product column (G), i.e. H.
    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $detailSheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame(1000.0, $detailSheet->getCell('H6')->getValue(), 'BILL AMT. unaffected by the reduced snapshot');
});

// =====================================================================
// K. Numeric cell types and number formats
// =====================================================================

check('K. New planned cells are genuinely numeric, not text', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000010', VPS_TENANT_A, ['plan_date' => $today]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $summarySheet = $export['spreadsheet']->getSheetByName('Vehicle Plan Summary');
    assertTrue(is_numeric($summarySheet->getCell('P5')->getValue()), 'Summary Planned This Trip Quantity is numeric');
    assertTrue(is_numeric($summarySheet->getCell('Q5')->getValue()), 'Summary Planned This Trip Weight is numeric');

    // 2026-09-24 -- the product column itself (G, the one product in this
    // fixture) is the planned-quantity cell now.
    $detailSheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertTrue(is_numeric($detailSheet->getCell('G6')->getValue()), 'Details product (planned) quantity is numeric');
});

check('K2. Summary planned columns use the #,##0.000 number format, same as existing quantity/weight columns; Order Details product quantity uses a matching numeric format', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000011', VPS_TENANT_A, ['plan_date' => $today]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $summarySheet = $export['spreadsheet']->getSheetByName('Vehicle Plan Summary');
    assertSame('#,##0.000', $summarySheet->getStyle('P5')->getNumberFormat()->getFormatCode(), 'Summary P5 format');
    assertSame('#,##0.000', $summarySheet->getStyle('Q5')->getNumberFormat()->getFormatCode(), 'Summary Q5 format');

    // 2026-09-24 -- Order Details product quantities use a whole-number or
    // 3-decimal format depending on the actual value (buildCombinedOrderDetailSheet()'s
    // own $qtyFormat) -- this fixture's default quantity (10) is a whole
    // number, so the format is '#,##0', not '#,##0.000'.
    $detailSheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame('#,##0', $detailSheet->getStyle('G6')->getNumberFormat()->getFormatCode(), 'Details G6 format for a whole-number planned quantity');
});

// =====================================================================
// L. Unicode survives with the new columns present
// =====================================================================

check('L. Marathi/Hindi product/retailer names survive with the new planned columns present', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $retailerId = 'c1000000-0000-0000-0000-00000000001a';
    vpsSeedRetailer($retailerId, ['tenant_id' => VPS_TENANT_A, 'shop_name' => 'श्री गणेश जनरल स्टोअर']);
    $f = vpsSeedPlanWithOneOrder(
        'p1000000-0000-0000-0000-000000000012', VPS_TENANT_A,
        ['plan_date' => $today, '__retailerId' => $retailerId],
        ['total_quantity' => '10.000', 'total_weight_kg' => '20.000'],
        ['product_name' => 'तूर डाळ', 'quantity' => '10.000', 'weight_kg' => '20.000']
    );
    $itemId = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $f['orderId']])['id'];
    vptAttachSnapshot($f['planId'], $f['orderId'], VPS_TENANT_A, $itemId, '4.000', '8.000');

    // 2026-09-24 -- the product name is now the header of its own column
    // (G, since there's one product), not a per-row cell value; SHOP NAME
    // is column F.
    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $detailSheet = $export['spreadsheet']->getSheetByName('Order Details');
    $header = (string) $detailSheet->getCell('G5')->getValue();
    assertTrue(str_starts_with($header, 'तूर डाळ'), "product column header survives Unicode intact, got: $header");
    assertSame('श्री गणेश जनरल स्टोअर', $detailSheet->getCell('F6')->getValue(), 'retailer/shop name survives Unicode intact');
    assertSame(4.0, $detailSheet->getCell('G6')->getValue(), 'planned quantity correct alongside Unicode text');
});

// =====================================================================
// M. Fixed query count
// =====================================================================

check('M. Query count stays fixed (6), independent of plan/order/item count', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $f1 = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000013', VPS_TENANT_A, ['plan_date' => $today]);
    $before1 = vptQuestions();
    vpsBuildExport(['from' => $today, 'to' => $today]);
    $delta1 = vptQuestions() - $before1;

    vpsSetAdmin();
    vpsSeedBase();
    for ($i = 1; $i <= 6; $i++) {
        $f = vpsSeedPlanWithOneOrder(sprintf('p1000000-0000-0000-0000-0000000002%02d', $i), VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'BULK-' . $i]);
        $itemId = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $f['orderId']])['id'];
        vptAttachSnapshot($f['planId'], $f['orderId'], VPS_TENANT_A, $itemId, '10.000', '10.000');
    }
    $before6 = vptQuestions();
    vpsBuildExport(['from' => $today, 'to' => $today]);
    $delta6 = vptQuestions() - $before6;

    assertTrue(
        abs($delta6 - $delta1) <= 3,
        "query count must not scale with plan/order/item count: 1-plan export used $delta1 queries, 6-plan export used $delta6"
    );
});

// =====================================================================
// N. Filters still select the same plans; only the new planned data differs
// =====================================================================

check('N. Filters (date/status) still select the same plans as before, with correct additive planned data', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000014', VPS_TENANT_A, ['plan_date' => $today, 'status' => 'DISPATCHED'], [
        'total_quantity' => '6.000', 'total_weight_kg' => '12.000',
    ], ['quantity' => '6.000', 'weight_kg' => '12.000']);
    vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000015', VPS_TENANT_A, ['plan_date' => $today, 'status' => 'DRAFT']);

    $filtered = vpsRunSummary(['from' => $today, 'to' => $today, 'status' => 'DISPATCHED']);
    assertSame(1, count($filtered['rows']), 'status filter still narrows to one plan');
    assertSame(6.0, $filtered['rows'][0]['plannedTripQuantity'], 'planned data present and correct for the filtered plan');

    $unfiltered = vpsRunSummary(['from' => $today, 'to' => $today]);
    assertSame(2, count($unfiltered['rows']), 'no status filter -- both plans appear, unchanged selection behaviour');
});

// =====================================================================
// O. Tenant isolation
// =====================================================================

check('O. Tenant B snapshot data never leaks into a Tenant A report', function () use ($today) {
    vpsSetAdmin(VPS_TENANT_A);
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000016', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'TEN-A'], [
        'total_quantity' => '3.000', 'total_weight_kg' => '6.000',
    ], ['quantity' => '3.000', 'weight_kg' => '6.000']);

    $fB = vpsSeedPlanWithOneOrder('p1000000-0000-0000-0000-000000000017', VPS_TENANT_B, ['plan_date' => $today, 'plan_number' => 'TEN-B'], [
        'total_quantity' => '99.000', 'total_weight_kg' => '99.000',
    ], ['quantity' => '99.000', 'weight_kg' => '99.000']);
    $bItem = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $fB['orderId']])['id'];
    vptAttachSnapshot($fB['planId'], $fB['orderId'], VPS_TENANT_B, $bItem, '99.000', '99.000');

    vpsSetAdmin(VPS_TENANT_A);
    $report = vpsRunSummary(['from' => $today, 'to' => $today]);
    assertSame(1, count($report['rows']), 'Tenant B plan never appears in a Tenant A report');
    assertSame('TEN-A', $report['rows'][0]['planNumber'], 'only the Tenant A plan is present');
    assertSame(3.0, $report['totals']['plannedTripQuantity'], 'totals never include Tenant B\'s planned figures');
});

// ---------------------------------------------------------------------

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
