<?php declare(strict_types=1);

/**
 * 2026-09-24 — the main "Download Excel" export's second sheet is now ONE
 * continuous, date-wise table combining every matching order across every
 * plan/trip (buildCombinedOrderDetailSheet()), replacing the old
 * one-row-per-order-item layout. This file covers the behaviors specific to
 * that combined-table arrangement — continuous numbering across plans,
 * split-order rows, the deduplicated "Unique-order bill total", the two
 * distinct totals rows, empty results, and the per-export plan cap — that
 * reusing clientReport()'s already-tested per-plan grouping logic does not,
 * by itself, exercise.
 *
 * Run: php test_vehicle_plan_summary_combined_export.php
 */

require __DIR__ . '/test_vehicle_plan_summary_bootstrap.php';

use App\Core\Database;
use App\Support\Uuid;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo "FAIL: $label -- " . $e->getMessage() . "\n"; $fail++; }
}
function assertSame(mixed $expected, mixed $actual, string $context): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function assertTrue(bool $condition, string $message): void
{
    if (!$condition) throw new \RuntimeException($message);
}

/**
 * PLAN DATE must be a genuine Excel date: a numeric serial shown as dd/mm/yyyy.
 * Returns it as Y-m-d so the date assertions keep comparing calendar dates.
 */
function cxPlanDate(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $cell): string
{
    $c = $sheet->getCell($cell);
    assertTrue($c->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC, "$cell is not numeric: " . var_export($c->getValue(), true));
    assertSame('dd/mm/yyyy', $c->getStyle()->getNumberFormat()->getFormatCode(), "$cell number format");

    return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $c->getValue())->format('Y-m-d');
}

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$twoDaysAgo = date('Y-m-d', strtotime('-2 days'));

// =====================================================================
// A. Continuous SR NO. across multiple plans/dates, date-wise then plan
//    number then order number -- never reset per plan.
// =====================================================================

check('A. SR. NO. numbers continuously across 3 plans on 3 different dates, in date-then-plan-then-order order', function () use ($today, $yesterday, $twoDaysAgo) {
    vpsSetAdmin();
    vpsSeedBase();
    // Seeded out of chronological order on purpose -- the sheet must still
    // come out date-wise ascending, not insertion order.
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-000000000001', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'SEQ-C']);
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-000000000002', VPS_TENANT_A, ['plan_date' => $twoDaysAgo, 'plan_number' => 'SEQ-A']);
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-000000000003', VPS_TENANT_A, ['plan_date' => $yesterday, 'plan_number' => 'SEQ-B']);

    $export = vpsBuildExport(['from' => $twoDaysAgo, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');

    assertSame(1, $sheet->getCell('A6')->getValue(), 'row 6 SR. NO. 1');
    assertSame($twoDaysAgo, cxPlanDate($sheet, 'B6'), 'row 6 is the two-days-ago plan (earliest date)');
    assertSame('SEQ-A', $sheet->getCell('C6')->getValue(), 'row 6 plan number');

    assertSame(2, $sheet->getCell('A7')->getValue(), 'row 7 SR. NO. 2, continuing, not reset');
    assertSame($yesterday, cxPlanDate($sheet, 'B7'), 'row 7 is yesterday\'s plan');
    assertSame('SEQ-B', $sheet->getCell('C7')->getValue(), 'row 7 plan number');

    assertSame(3, $sheet->getCell('A8')->getValue(), 'row 8 SR. NO. 3, continuing');
    assertSame($today, cxPlanDate($sheet, 'B8'), 'row 8 is today\'s plan (latest date)');
    assertSame('SEQ-C', $sheet->getCell('C8')->getValue(), 'row 8 plan number');

    assertSame('TOTAL', $sheet->getCell('A9')->getValue(), 'row 9 is TOTAL -- confirms exactly 3 data rows');
});

// =====================================================================
// B. Split order across two trips -- two separate dated rows, each with
//    its own trip's planned quantity, both marked with the split note.
// =====================================================================

check('B. Split order: two dated trip rows, each its own allocation, both marked; TOTAL sums both, but the order counts ONCE in the unique-order bill total', function () use ($today, $yesterday) {
    vpsSetAdmin();
    vpsSeedBase();

    $retailer = Uuid::v4();
    vpsSeedRetailer($retailer, ['tenant_id' => VPS_TENANT_A, 'shop_name' => 'Split Shop']);
    $orderId = Uuid::v4();
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => VPS_TENANT_A, 'retailer_id' => $retailer,
        'order_number' => 'ORD-SPLIT', 'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '1000.00', 'total_quantity' => '10.000', 'total_weight_kg' => '10.000', 'total_volume_ltr' => '10.000',
    ]);
    $itemId = Uuid::v4();
    Database::insert('order_items', [
        'id' => $itemId, 'order_id' => $orderId, 'product_id' => Uuid::v4(),
        'product_name' => 'Split Product', 'sku' => 'SKU-SPLIT', 'unit_code' => 'PCS',
        'quantity' => '10.000', 'weight_kg' => '10.000', 'volume_ltr' => '10.000',
    ]);

    // Trip 1 (yesterday): 6 units, with a snapshot row.
    $planId1 = 'p2000000-0000-0000-0000-000000000004';
    Database::insert('vehicle_plans', [
        'id' => $planId1, 'tenant_id' => VPS_TENANT_A, 'plan_number' => 'SPLIT-1', 'plan_date' => $yesterday,
        'vehicle_id' => Uuid::v4(), 'driver_name' => 'D1', 'driver_phone' => '9000000001',
        'vehicle_registration_number' => 'MH12AB0001', 'status' => 'DISPATCHED', 'created_by_user_id' => VPS_ADMIN_ID,
    ]);
    $membership1 = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $membership1, 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_id' => $planId1, 'order_id' => $orderId,
        'sequence_no' => 1, 'retailer_id' => $retailer, 'retailer_name' => 'Split Shop', 'retailer_code' => 'SPLIT',
        'active_order_id' => $orderId,
    ]);
    Database::insert('vehicle_plan_order_items', [
        'id' => Uuid::v4(), 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_order_id' => $membership1,
        'vehicle_plan_id' => $planId1, 'order_id' => $orderId, 'order_item_id' => $itemId,
        'planned_qty' => '6.000', 'planned_weight_kg' => '6.000', 'planned_volume_ltr' => '0.000',
    ]);
    // Released for re-plan -- active_order_id cleared (NULL, so the unique
    // active-order constraint allows a second plan to pick the order back
    // up), removed_at stays NULL so the membership remains visible on trip 1.
    Database::update('vehicle_plan_orders', [
        'active_order_id' => null, 'released_for_replan_at' => date('Y-m-d H:i:s'), 'released_by_user_id' => VPS_ADMIN_ID,
        'release_reason' => 'Remainder re-planned', 'release_idempotency_key' => Uuid::v4(), 'release_request_fingerprint' => hash('sha256', Uuid::v4()),
    ], 'id = :id', ['id' => $membership1]);

    // Trip 2 (today): remaining 4 units, with a snapshot row -- the same
    // order, re-planned onto a second membership on a different plan/date.
    $planId2 = 'p2000000-0000-0000-0000-000000000005';
    Database::insert('vehicle_plans', [
        'id' => $planId2, 'tenant_id' => VPS_TENANT_A, 'plan_number' => 'SPLIT-2', 'plan_date' => $today,
        'vehicle_id' => Uuid::v4(), 'driver_name' => 'D2', 'driver_phone' => '9000000002',
        'vehicle_registration_number' => 'MH12AB0002', 'status' => 'DISPATCHED', 'created_by_user_id' => VPS_ADMIN_ID,
    ]);
    $membership2 = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $membership2, 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_id' => $planId2, 'order_id' => $orderId,
        'sequence_no' => 1, 'retailer_id' => $retailer, 'retailer_name' => 'Split Shop', 'retailer_code' => 'SPLIT',
        'active_order_id' => $orderId,
    ]);
    Database::insert('vehicle_plan_order_items', [
        'id' => Uuid::v4(), 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_order_id' => $membership2,
        'vehicle_plan_id' => $planId2, 'order_id' => $orderId, 'order_item_id' => $itemId,
        'planned_qty' => '4.000', 'planned_weight_kg' => '4.000', 'planned_volume_ltr' => '0.000',
    ]);

    $export = vpsBuildExport(['from' => $yesterday, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');

    // Row 6: trip 1 (yesterday, earlier date). Row 7: trip 2 (today).
    assertSame($yesterday, cxPlanDate($sheet, 'B6'), 'row 6 is the earlier trip');
    assertSame(6.0, $sheet->getCell('G6')->getValue(), 'row 6 shows only its own trip allocation (6)');
    assertSame(1000.0, $sheet->getCell('H6')->getValue(), 'row 6 BILL AMT. is the full order value');
    assertTrue(str_contains((string) $sheet->getCell('E6')->getValue(), '†'), 'row 6 carries the split marker');

    assertSame($today, cxPlanDate($sheet, 'B7'), 'row 7 is the later trip');
    assertSame(4.0, $sheet->getCell('G7')->getValue(), 'row 7 shows only its own trip allocation (4)');
    assertSame(1000.0, $sheet->getCell('H7')->getValue(), 'row 7 BILL AMT. is ALSO the full order value (not prorated)');
    assertTrue(str_contains((string) $sheet->getCell('E7')->getValue(), '†'), 'row 7 carries the split marker too');

    assertSame('TOTAL', $sheet->getCell('A8')->getValue(), 'row 8 is TOTAL');
    assertSame(10.0, $sheet->getCell('G8')->getValue(), 'TOTAL sums both trips\' quantities (6+4=10)');
    assertSame(null, $sheet->getCell('H8')->getValue(), 'TOTAL leaves BILL AMT. blank -- see UNIQUE-ORDER BILL TOTAL below instead');

    assertSame('UNIQUE-ORDER BILL TOTAL', $sheet->getCell('A9')->getValue(), 'row 9 is the dedicated unique-order bill total row');
    assertSame(1000.0, $sheet->getCell('H9')->getValue(), 'the split order counts ONCE (1000), never 2000 -- a plain per-row sum would double-count it');
});

// =====================================================================
// C. Multiple distinct orders -- unique-order bill total is the plain sum
//    when nothing is split.
// =====================================================================

check('C. Two distinct (non-split) orders -- TOTAL and UNIQUE-ORDER BILL TOTAL agree (no double counting to guard against)', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    // Same product_id for both -- one shared column, so BILL AMT. lands at
    // a known, fixed position (H) instead of shifting with an extra column.
    $sharedProductId = Uuid::v4();
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-000000000006', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'TWO-A'], ['total_amount' => '300.00'], ['product_id' => $sharedProductId]);
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-000000000007', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'TWO-B'], ['total_amount' => '700.00'], ['product_id' => $sharedProductId]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');

    assertSame('TOTAL', $sheet->getCell('A8')->getValue(), 'row 8 is TOTAL (2 order rows above it)');
    assertSame('UNIQUE-ORDER BILL TOTAL', $sheet->getCell('A9')->getValue(), 'row 9 is the unique-order total');
    assertSame(1000.0, $sheet->getCell('H9')->getValue(), '300 + 700, each order counted once');
});

// =====================================================================
// D. Collection columns genuinely blank on both totals rows.
// =====================================================================

check('D. CASH/ONLINE/BALANCE/TOTAL/REMARK are blank on data rows AND on both totals rows', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-000000000008', VPS_TENANT_A, ['plan_date' => $today]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    // One product -> billCol = H(8); CASH=I, ONLINE=J, BALANCE=K, TOTAL=L, REMARK=M.
    foreach (['I', 'J', 'K', 'L', 'M'] as $col) {
        foreach ([6, 7, 8] as $row) { // data row, TOTAL row, UNIQUE-ORDER BILL TOTAL row
            assertSame(null, $sheet->getCell($col . $row)->getValue(), "$col$row must be blank");
        }
    }
});

// =====================================================================
// E. Mixed units of the same product stay separate columns in the MAIN
//    export too (previously only proven for the separate Client Report
//    button's own workbook).
// =====================================================================

check('E. Mixed units of one product stay separate columns in the combined sheet', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $productId = Uuid::v4();
    $f = vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-000000000009', VPS_TENANT_A, ['plan_date' => $today], [], [
        'product_id' => $productId, 'product_name' => 'Rice', 'unit_code' => 'KG', 'quantity' => '25.000',
    ]);
    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $f['orderId'], 'product_id' => $productId,
        'product_name' => 'Rice', 'sku' => 'SKU-RICE-BAG', 'unit_code' => 'BAG',
        'quantity' => '2.000', 'weight_kg' => '2.000', 'volume_ltr' => '0.000',
    ]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');

    $headerG = (string) $sheet->getCell('G5')->getValue();
    $headerH = (string) $sheet->getCell('H5')->getValue();
    assertTrue(str_contains($headerG, 'KG') || str_contains($headerH, 'KG'), 'a KG column exists');
    assertTrue(str_contains($headerG, 'BAG') || str_contains($headerH, 'BAG'), 'a separate BAG column exists -- units never converted/merged');
});

// =====================================================================
// F. Missing invoice renders as "—" in the combined sheet.
// =====================================================================

check('F. Order with no issued invoice shows "—" in INVOICE NO.', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-00000000000a', VPS_TENANT_A, ['plan_date' => $today]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame('Not generated', $sheet->getCell('E6')->getValue(), 'no invoice issued -> "Not generated" (P37; was an em dash), not blank/null/0');
});

// =====================================================================
// G. Empty result set renders a clear message, not an error or a blank sheet.
// =====================================================================

check('G. Empty date range -- Order Details shows a clear "no matching orders" message, no error', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    // No plans seeded at all for this range.
    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    $message = (string) $sheet->getCell('A4')->getValue();
    assertTrue(str_contains($message, 'No matching orders'), 'expected an explicit empty-result message, got: ' . var_export($message, true));
});

// =====================================================================
// H. Filter-dependent columns: a product outside the filtered date range
//    contributes no column.
// =====================================================================

check('H. Product columns are recalculated per filter -- a plan outside the range contributes no column', function () use ($today, $twoDaysAgo) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-00000000000b', VPS_TENANT_A, ['plan_date' => $today], [], ['product_name' => 'In Range Product']);
    vpsSeedPlanWithOneOrder('p2000000-0000-0000-0000-00000000000c', VPS_TENANT_A, ['plan_date' => $twoDaysAgo], [], ['product_name' => 'Out Of Range Product']);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertTrue(str_starts_with((string) $sheet->getCell('G5')->getValue(), 'In Range Product'), 'only the in-range product has a column');
    // The out-of-range product must not have its OWN column -- the very
    // next header (H) must be BILL AMT., i.e. immediately after the one
    // product column, not a second product column.
    assertSame('BILL AMT.', $sheet->getCell('H5')->getValue(), 'H5 is BILL AMT. -- confirms exactly one product column, the out-of-range product excluded entirely');
});

// =====================================================================
// I. The main export uses the less restrictive plan cap (MAX_PLANS), not
//    the separate Client Report button's tighter per-sheet-per-plan cap --
//    exporting well beyond that tighter cap must NOT be refused here.
// =====================================================================

check('I. Main export accepts more plans than the separate Client Report button\'s own cap (MAX_CLIENT_REPORT_PLANS) without being refused', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    // MAX_CLIENT_REPORT_PLANS is 100 -- seed comfortably beyond it to prove
    // the MAIN export (guarded by the much larger MAX_PLANS instead) does
    // not inherit that tighter, one-sheet-per-plan-only limit.
    for ($i = 1; $i <= 120; $i++) {
        vpsSeedPlanWithOneOrder(
            sprintf('p2000000-0000-0000-0000-0000%08d', $i),
            VPS_TENANT_A,
            ['plan_date' => $today, 'plan_number' => sprintf('CAP-%03d', $i)]
        );
    }

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    assertSame(120, $export['planCount'], 'all 120 plans included -- the export is not capped at the separate button\'s own 100-plan limit');
});

// =====================================================================
// J-L (2026-09-25). Production export review: AutoFilter covered only the
// header row; PLAN DATE was text; a 20-product sheet printed on 12 pages.
// =====================================================================

/** Adds extra order lines (one per product) to an already-seeded order. */
function cxAddLines(string $orderId, int $count, string $unit = 'KG'): void
{
    for ($i = 1; $i <= $count; $i++) {
        Database::insert('order_items', [
            'id' => Uuid::v4(), 'order_id' => $orderId, 'product_id' => sprintf('e0000000-0000-4000-8000-%012d', $i),
            'product_name' => sprintf('Extra Product %02d', $i), 'sku' => "X-$i", 'unit_code' => $unit,
            'quantity' => (string) $i, 'weight_kg' => (string) $i, 'volume_ltr' => '0.000',
        ]);
    }
}

check('J. AutoFilter spans the leaf header row and every order row, never TOTAL/UNIQUE-ORDER BILL TOTAL/notes, and actually filters', function () use ($today, $yesterday, $twoDaysAgo) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p9000000-0000-0000-0000-000000000001', VPS_TENANT_A, ['plan_date' => $twoDaysAgo, 'plan_number' => 'F-A']);
    vpsSeedPlanWithOneOrder('p9000000-0000-0000-0000-000000000002', VPS_TENANT_A, ['plan_date' => $yesterday, 'plan_number' => 'F-B']);
    vpsSeedPlanWithOneOrder('p9000000-0000-0000-0000-000000000003', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'F-C']);

    $sheet = vpsBuildExport(['from' => $twoDaysAgo, 'to' => $today])['spreadsheet']->getSheetByName('Order Details');
    $last = $sheet->getHighestColumn(5);
    assertSame('TOTAL', $sheet->getCell('A9')->getValue(), 'rows 6-8 are the 3 orders, row 9 TOTAL');
    assertSame("A5:{$last}8", $sheet->getAutoFilter()->getRange(), 'filter = leaf header row 5 through the last order row');

    // Every column of the filter's header row carries its own label (nothing merged down from row 4).
    for ($c = 1, $n = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($last); $c <= $n; $c++) {
        assertTrue(trim((string) $sheet->getCell([$c, 5])->getValue()) !== '', "row 5 column $c has a label");
    }
    foreach (array_keys($sheet->getMergeCells()) as $range) {
        assertTrue(!preg_match('/^[A-Z]+[45]:[A-Z]+5$/', $range) || preg_match('/^[A-Z]+4:[A-Z]+4$/', $range), "no heading merged into row 5: $range");
    }
    assertSame(['RECEIVED'], array_values(array_filter(array_map(
        static fn ($c) => $sheet->getCell([$c, 4])->getValue(), range(1, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($last))
    ))), 'row 4 carries only the RECEIVED group heading');

    // Functional: filter the VEHICLE PLAN NO. column to one trip.
    $filter = $sheet->getAutoFilter();
    $filter->getColumn('C')->setFilterType(\PhpOffice\PhpSpreadsheet\Worksheet\AutoFilter\Column::AUTOFILTER_FILTERTYPE_FILTER)
        ->createRule()->setRule(\PhpOffice\PhpSpreadsheet\Worksheet\AutoFilter\Column\Rule::AUTOFILTER_COLUMN_RULE_EQUAL, 'F-B');
    $filter->showHideRows();
    $visible = static fn (int $r) => $sheet->getRowDimension($r)->getVisible();
    assertSame([true, false, true, false, true, true], [$visible(5), $visible(6), $visible(7), $visible(8), $visible(9), $visible(10)],
        'only F-B\'s row stays visible among orders; header, TOTAL and UNIQUE-ORDER BILL TOTAL are never hidden');
});

check('K. PLAN DATE cells are genuine Excel dates (numeric, dd/mm/yyyy) holding each plan\'s own date', function () use ($today, $yesterday, $twoDaysAgo) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p9100000-0000-0000-0000-000000000001', VPS_TENANT_A, ['plan_date' => $twoDaysAgo]);
    vpsSeedPlanWithOneOrder('p9100000-0000-0000-0000-000000000002', VPS_TENANT_A, ['plan_date' => $today]);

    $sheet = vpsBuildExport(['from' => $twoDaysAgo, 'to' => $today])['spreadsheet']->getSheetByName('Order Details');
    assertSame([$twoDaysAgo, $today], [cxPlanDate($sheet, 'B6'), cxPlanDate($sheet, 'B7')], 'dates');
    assertSame(date('d/m/Y', strtotime($today)), $sheet->getCell('B7')->getFormattedValue(), 'displayed as dd/mm/yyyy');
    assertSame('PLAN DATE', $sheet->getCell('B5')->getValue(), 'header stays text');
});

check('L. Print: a 20-product sheet prints at 75% with A:F repeated and column breaks keeping BILL AMT.+collection together; a 1-product sheet fits one page wide', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $seeded = vpsSeedPlanWithOneOrder('p9200000-0000-0000-0000-000000000001', VPS_TENANT_A, ['plan_date' => $today]);
    cxAddLines($seeded['orderId'], 19);                  // + the fixture's own product = 20 product columns

    $sheet = vpsBuildExport(['from' => $today, 'to' => $today])['spreadsheet']->getSheetByName('Order Details');
    $setup = $sheet->getPageSetup();
    assertSame(['landscape', 9, 75, false], [$setup->getOrientation(), $setup->getPaperSize(), $setup->getScale(), $setup->getFitToPage()], 'orientation/paper/scale/no fit');
    assertSame([4, 5], $setup->getRowsToRepeatAtTop(), 'heading rows repeat');
    assertSame(['A', 'F'], $setup->getColumnsToRepeatAtLeft(), 'identifying columns repeat');

    // G..Z are the 20 products, AA = BILL AMT., AB..AF = collection. Breaks sit left of the named column.
    $breaks = array_map(static fn ($b) => preg_replace('/\d+$/', '', $b->getCoordinate()), array_values($sheet->getColumnBreaks()));
    assertSame(['P', 'Y'], $breaks, 'pages: A:F + G..O (9 products) | A:F + P..X (9) | A:F + Y..Z (2) + AA..AF');
    // Every page (identifying columns + its own slice) fits the 75% page width budget.
    $px = static fn (string $col) => (int) round($sheet->getColumnDimension($col)->getWidth() * 7 + 5);
    $ident = array_sum(array_map($px, range('A', 'F')));
    $cols = array_map([\PhpOffice\PhpSpreadsheet\Cell\Coordinate::class, 'stringFromColumnIndex'], range(7, 32));
    $pages = [[]];
    foreach ($cols as $col) {
        if (in_array($col, $breaks, true)) { $pages[] = []; }
        $pages[count($pages) - 1][] = $col;
    }
    foreach ($pages as $i => $page) {
        assertTrue($ident + array_sum(array_map($px, $page)) <= (int) floor((new \ReflectionClassConstant(\App\Http\Controllers\VehiclePlanSummaryController::class, 'PRINT_PAGE_WIDTH_PX'))->getValue() * 100 / 75), 'page ' . ($i + 1) . ' fits');
    }
    assertSame(['Y', 'Z', 'AA', 'AB', 'AC', 'AD', 'AE', 'AF'], end($pages), 'BILL AMT. and all collection columns share the last page');
    assertTrue($sheet->getRowDimension(5)->getRowHeight() >= 30, 'leaf heading row tall enough for wrapped product names');

    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p9200000-0000-0000-0000-000000000002', VPS_TENANT_A, ['plan_date' => $today]);
    $narrow = vpsBuildExport(['from' => $today, 'to' => $today])['spreadsheet']->getSheetByName('Order Details');
    $ns = $narrow->getPageSetup();
    assertSame([true, 1, 0], [$ns->getFitToPage(), $ns->getFitToWidth(), $ns->getFitToHeight()], 'narrow sheet fits one page wide');
    assertSame([], $narrow->getColumnBreaks(), 'no breaks when it fits');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
