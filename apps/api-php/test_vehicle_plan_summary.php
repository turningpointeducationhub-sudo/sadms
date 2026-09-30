<?php declare(strict_types=1);

/**
 * Integration tests for VehiclePlanSummaryController — the Vehicle Plan
 * Summary date-wise report and its Excel export. Same style as
 * test_order_export.php: real local MySQL, real unmodified Database/Auth,
 * no PHPUnit in this project.
 *
 * Run: php test_vehicle_plan_summary.php
 */

require __DIR__ . '/test_vehicle_plan_summary_bootstrap.php';

use App\Core\Database;
use App\Core\HttpException;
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

function planNumbers(array $rows): array
{
    return array_column($rows, 'planNumber');
}

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$twoDaysAgo = date('Y-m-d', strtotime('-2 days'));

// ---------------------------------------------------------------------
// Route registration — SUPER_ADMIN only, both endpoints.
check('routes registered SUPER_ADMIN-only in routes.php', function () {
    $routes = file_get_contents(__DIR__ . '/src/routes.php');

    if (!preg_match(
        "/\\\$router->get\\('\\/reports\\/vehicle-plan-summary',\\s*\\[\\\$vehiclePlanSummary,\\s*'summary'\\],\\s*\\['SUPER_ADMIN'\\]\\)/",
        $routes
    )) {
        throw new \RuntimeException('summary route not found or not exactly [\'SUPER_ADMIN\']');
    }
    if (!preg_match(
        "/\\\$router->get\\('\\/reports\\/vehicle-plan-summary\\/export\\.xlsx',\\s*\\[\\\$vehiclePlanSummary,\\s*'export'\\],\\s*\\['SUPER_ADMIN'\\]\\)/",
        $routes
    )) {
        throw new \RuntimeException('export route not found or not exactly [\'SUPER_ADMIN\']');
    }
});

// ---------------------------------------------------------------------
// A. Today only.
check('A. Today filter returns only today\'s plan', function () use ($today, $yesterday) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-00000000000a', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'TODAY-1']);
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-00000000000b', VPS_TENANT_A, ['plan_date' => $yesterday, 'plan_number' => 'YEST-1']);

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);
    $numbers = planNumbers($result['rows']);

    if (!in_array('TODAY-1', $numbers, true)) throw new \RuntimeException('missing today\'s plan');
    if (in_array('YEST-1', $numbers, true)) throw new \RuntimeException('yesterday\'s plan leaked into Today');
});

// ---------------------------------------------------------------------
// B. Yesterday only.
check('B. Yesterday filter returns only yesterday\'s plan', function () use ($today, $yesterday) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-00000000000c', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'TODAY-2']);
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-00000000000d', VPS_TENANT_A, ['plan_date' => $yesterday, 'plan_number' => 'YEST-2']);

    $result = vpsRunSummary(['from' => $yesterday, 'to' => $yesterday]);
    $numbers = planNumbers($result['rows']);

    if (!in_array('YEST-2', $numbers, true)) throw new \RuntimeException('missing yesterday\'s plan');
    if (in_array('TODAY-2', $numbers, true)) throw new \RuntimeException('today\'s plan leaked into Yesterday');
});

// ---------------------------------------------------------------------
// C. Custom range, inclusive on both boundaries.
check('C. Custom range is inclusive on both boundaries', function () use ($today, $yesterday, $twoDaysAgo) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-00000000000e', VPS_TENANT_A, ['plan_date' => $twoDaysAgo, 'plan_number' => 'RANGE-START']);
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-00000000000f', VPS_TENANT_A, ['plan_date' => $yesterday, 'plan_number' => 'RANGE-MID']);
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000010', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'RANGE-END']);

    $result = vpsRunSummary(['from' => $twoDaysAgo, 'to' => $today]);
    $numbers = planNumbers($result['rows']);

    foreach (['RANGE-START', 'RANGE-MID', 'RANGE-END'] as $expected) {
        if (!in_array($expected, $numbers, true)) throw new \RuntimeException("missing $expected — inclusive boundary broken");
    }
});

// ---------------------------------------------------------------------
// D. Single-day custom range.
check('D. Single-day custom range (from == to)', function () use ($yesterday) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000011', VPS_TENANT_A, ['plan_date' => $yesterday, 'plan_number' => 'SINGLE-DAY']);

    $result = vpsRunSummary(['from' => $yesterday, 'to' => $yesterday]);

    assertSame(1, count($result['rows']), 'single-day row count');
    assertSame('SINGLE-DAY', $result['rows'][0]['planNumber'], 'single-day plan number');
});

// ---------------------------------------------------------------------
// E. Invalid: fromDate > toDate.
check('E. fromDate > toDate is rejected', function () use ($today, $yesterday) {
    vpsSetAdmin();
    vpsSeedBase();

    try {
        vpsRunSummary(['from' => $today, 'to' => $yesterday]);
        throw new \RuntimeException('expected a validation exception');
    } catch (HttpException $e) {
        if ($e->status !== 422) throw new \RuntimeException('expected 422, got ' . $e->status);
    }
});

// ---------------------------------------------------------------------
// F. Empty range.
check('F. Empty range returns zero rows, not an error', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);

    assertSame(0, count($result['rows']), 'empty range row count');
    assertSame(0, $result['totals']['plans'], 'empty range totals.plans');
});

// ---------------------------------------------------------------------
// G. Multiple plans on the same day.
check('G. Multiple plans on the same day all appear', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000012', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'SAMEDAY-1']);
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000013', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'SAMEDAY-2']);

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);

    assertSame(2, count($result['rows']), 'same-day plan count');
});

// ---------------------------------------------------------------------
// H. Multiple orders within one plan.
check('H. Multiple orders within one plan are all counted', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $planId = 'p0000000-0000-0000-0000-000000000014';
    vpsSeedPlanWithOneOrder($planId, VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'MULTI-ORDER']);

    // A second, independent order added directly to the same plan.
    $retailerId = Uuid::v4();
    Database::insert('retailers', ['id' => $retailerId, 'tenant_id' => VPS_TENANT_A, 'shop_name' => 'Second Retailer', 'code' => 'RET-SECOND']);
    $orderId = Uuid::v4();
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => VPS_TENANT_A, 'retailer_id' => $retailerId,
        'order_number' => 'ORD-SECOND', 'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '500.00', 'total_quantity' => '5.000', 'total_weight_kg' => '5.000', 'total_volume_ltr' => '5.000',
    ]);
    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $orderId, 'product_id' => Uuid::v4(),
        'product_name' => 'Second Product', 'sku' => 'SKU-2', 'unit_code' => 'PCS',
        'quantity' => '5.000', 'weight_kg' => '5.000', 'volume_ltr' => '5.000',
    ]);
    Database::insert('vehicle_plan_orders', [
        'id' => Uuid::v4(), 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_id' => $planId, 'order_id' => $orderId,
        'sequence_no' => 2, 'retailer_id' => $retailerId, 'retailer_name' => 'Second Retailer', 'retailer_code' => 'RET-SECOND',
        'active_order_id' => $orderId,
    ]);

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);
    $row = $result['rows'][0];

    assertSame(2, $row['orderCount'], 'order count across two orders');
    assertSame(15.0, $row['totalQuantity'], 'summed quantity across two orders');
});

// ---------------------------------------------------------------------
// I. Multiple items within one order.
check('I. Multiple items within one order sum correctly', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $planId = 'p0000000-0000-0000-0000-000000000015';
    $seeded = vpsSeedPlanWithOneOrder($planId, VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'MULTI-ITEM']);

    Database::insert('order_items', [
        'id' => Uuid::v4(), 'order_id' => $seeded['orderId'], 'product_id' => Uuid::v4(),
        'product_name' => 'Second Line Item', 'sku' => 'SKU-3', 'unit_code' => 'KG',
        'quantity' => '20.000', 'weight_kg' => '20.000', 'volume_ltr' => '0.000',
    ]);

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);
    $row = $result['rows'][0];

    assertSame(30.0, $row['totalQuantity'], 'summed quantity across two items on one order');
    assertSame(1, $row['orderCount'], 'still one order regardless of item count');

    // 2026-09-24 — Order Details is now one row PER ORDER (per trip), not per
    // item: one order with two line items is one row with two product
    // columns filled in, never two rows. Checked directly by cell (not
    // vpsSheetToArray, which also sweeps up the TOTAL/notes rows below).
    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame(1, $sheet->getCell('A6')->getValue(), 'row 6 is SR. NO. 1, the only order row');
    assertSame('TOTAL', $sheet->getCell('A7')->getValue(), 'row 7 is the TOTAL row -- confirms exactly one order row, not two');
    // firstProductCol = 7 (G); neither product is in the catalog, so both
    // sort by line-item name -- "Second Line Item" (S) before "Test
    // Product" (T).
    assertSame(20.0, $sheet->getCell('G6')->getValue(), 'Second Line Item quantity (col G)');
    assertSame(10.0, $sheet->getCell('H6')->getValue(), 'Test Product quantity (col H)');
});

// ---------------------------------------------------------------------
// J. Multiple stops.
check('J. Total Stops reflects every stop on the plan', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $planId = 'p0000000-0000-0000-0000-000000000016';
    vpsSeedPlanWithOneOrder($planId, VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'MULTI-STOP']);

    $retailerId = Uuid::v4();
    Database::insert('retailers', ['id' => $retailerId, 'tenant_id' => VPS_TENANT_A, 'shop_name' => 'Stop Two', 'code' => 'RET-STOP2']);
    Database::insert('vehicle_plan_stops', [
        'id' => Uuid::v4(), 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_id' => $planId,
        'retailer_id' => $retailerId, 'stop_key' => $retailerId, 'sequence_no' => 2,
        'retailer_name' => 'Stop Two', 'retailer_code' => 'RET-STOP2',
    ]);

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);

    assertSame(2, $result['rows'][0]['stopCount'], 'two stops on the plan');
});

// ---------------------------------------------------------------------
// K. Unicode Marathi/Hindi names, in both the API response and the xlsx.
check('K. Unicode Marathi/Hindi retailer/product names survive the report and the xlsx', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $planId = 'p0000000-0000-0000-0000-000000000017';
    $retailerId = Uuid::v4();
    vpsSeedRetailer($retailerId, ['tenant_id' => VPS_TENANT_A, 'shop_name' => 'उड़द दाल सफेद किराणा']);
    vpsSeedPlanWithOneOrder(
        $planId, VPS_TENANT_A,
        ['plan_date' => $today, 'plan_number' => 'UNICODE-1', '__retailerId' => $retailerId],
        [], ['product_name' => 'आटा']
    );

    // 2026-09-24 — SHOP NAME is now column F (index 5); the product name is
    // no longer a cell value at all, it is the header of its own dynamic
    // column (G, since there is exactly one product here).
    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    $row = vpsSheetToArray($sheet, 6)[0];

    if ($row[5] !== 'उड़द दाल सफेद किराणा') throw new \RuntimeException('retailer name mangled: ' . var_export($row[5], true));
    $header = (string) $sheet->getCell('G5')->getValue();
    if (!str_starts_with($header, 'आटा')) throw new \RuntimeException('product column header mangled: ' . var_export($header, true));
});

// ---------------------------------------------------------------------
// L. Tenant isolation.
check('L. Tenant isolation — Tenant B never appears in a Tenant A report', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000018', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'TENANT-A-PLAN']);
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000019', VPS_TENANT_B, ['plan_date' => $today, 'plan_number' => 'TENANT-B-PLAN']);

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);
    $numbers = planNumbers($result['rows']);

    if (!in_array('TENANT-A-PLAN', $numbers, true)) throw new \RuntimeException('missing Tenant A\'s own plan');
    if (in_array('TENANT-B-PLAN', $numbers, true)) throw new \RuntimeException('Tenant B plan leaked into Tenant A report');
});

// ---------------------------------------------------------------------
// M. Unauthorized DRIVER access rejected.
check('M. DRIVER role is not in either route\'s allowed-roles list', function () {
    $routes = file_get_contents(__DIR__ . '/src/routes.php');
    preg_match("/\\\$router->get\\('\\/reports\\/vehicle-plan-summary',\\s*\\[\\\$vehiclePlanSummary,\\s*'summary'\\],\\s*(\\[[^\\]]*\\])\\)/", $routes, $m);
    if (!isset($m[1]) || str_contains($m[1], 'DRIVER')) {
        throw new \RuntimeException('DRIVER must not be an allowed role for the summary route');
    }
});

// ---------------------------------------------------------------------
// N. All statuses included by default (DRAFT/DISPATCHED/COMPLETED/CANCELLED).
check('N. All plan statuses are included unless status is explicitly filtered', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    foreach (['DRAFT', 'PLANNED', 'DISPATCHED', 'COMPLETED', 'CANCELLED'] as $i => $status) {
        vpsSeedPlanWithOneOrder(
            sprintf('p0000000-0000-0000-0000-0000000001%d', $i + 20),
            VPS_TENANT_A,
            ['plan_date' => $today, 'plan_number' => "STATUS-$status", 'status' => $status]
        );
    }

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);
    $numbers = planNumbers($result['rows']);

    foreach (['DRAFT', 'PLANNED', 'DISPATCHED', 'COMPLETED', 'CANCELLED'] as $status) {
        if (!in_array("STATUS-$status", $numbers, true)) {
            throw new \RuntimeException("$status plan excluded by default — all statuses must show unless filtered");
        }
    }

    // Explicit status filter narrows it.
    $filtered = vpsRunSummary(['from' => $today, 'to' => $today, 'status' => 'CANCELLED']);
    $filteredNumbers = planNumbers($filtered['rows']);
    assertSame(['STATUS-CANCELLED'], $filteredNumbers, 'explicit status filter');
});

// ---------------------------------------------------------------------
// O. Excel row counts agree with the API/report result.
check('O. Excel summary-sheet row count matches the JSON report row count', function () use ($today, $yesterday) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000030', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'XLS-1']);
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000031', VPS_TENANT_A, ['plan_date' => $yesterday, 'plan_number' => 'XLS-2']);

    $report = vpsRunSummary(['from' => $yesterday, 'to' => $today]);
    $export = vpsBuildExport(['from' => $yesterday, 'to' => $today]);
    $summaryRows = vpsSheetToArray($export['spreadsheet']->getSheetByName('Vehicle Plan Summary'), 5);

    assertSame(count($report['rows']), count($summaryRows), 'summary sheet row count vs JSON report row count');
});

// ---------------------------------------------------------------------
// P. Excel numerical values are numeric, not string.
check('P. Excel quantity/weight/amount cells are numeric, not text', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000032', VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'NUMERIC-CHECK']);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);

    $summarySheet = $export['spreadsheet']->getSheetByName('Vehicle Plan Summary');
    // Row 6 = first data row (title, subtitle, blank, header@4, data@5... see buildSummarySheet: headerRow=4, data starts at 5).
    if (!is_numeric($summarySheet->getCell('L5')->getValue())) throw new \RuntimeException('Total Ordered Quantity is not numeric');
    if (!is_numeric($summarySheet->getCell('M5')->getValue())) throw new \RuntimeException('Total Weight is not numeric');

    // 2026-09-24 — one product column (G) holding the planned quantity, and
    // BILL AMT. at the column immediately after it (H, since firstProductCol
    // = 7 and there is exactly one product column here).
    $detailSheet = $export['spreadsheet']->getSheetByName('Order Details');
    if (!is_numeric($detailSheet->getCell('G6')->getValue())) throw new \RuntimeException('product quantity is not numeric');
    if (!is_numeric($detailSheet->getCell('H6')->getValue())) throw new \RuntimeException('BILL AMT. is not numeric');
});

// ---------------------------------------------------------------------
// Filename format.
check('Filename: same-day collapses to one date', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000033', VPS_TENANT_A, ['plan_date' => $today]);

    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    assertSame("vehicle-plan-summary_$today.xlsx", $export['filename'], 'same-day filename');
});

check('Filename: a real range spells out both ends', function () use ($today, $yesterday) {
    vpsSetAdmin();
    vpsSeedBase();
    vpsSeedPlanWithOneOrder('p0000000-0000-0000-0000-000000000034', VPS_TENANT_A, ['plan_date' => $today]);

    $export = vpsBuildExport(['from' => $yesterday, 'to' => $today]);
    assertSame("vehicle-plan-summary_{$yesterday}_to_{$today}.xlsx", $export['filename'], 'range filename');
});

// ---------------------------------------------------------------------
// Removed order memberships are excluded (partial-delivery safety: this
// report must never surface a removed/re-planned membership as active).
check('Removed vehicle_plan_orders memberships are excluded from both sheets', function () use ($today) {
    vpsSetAdmin();
    vpsSeedBase();
    $planId = 'p0000000-0000-0000-0000-000000000035';
    $seeded = vpsSeedPlanWithOneOrder($planId, VPS_TENANT_A, ['plan_date' => $today, 'plan_number' => 'REMOVED-CHECK']);

    Database::update(
        'vehicle_plan_orders',
        ['removed_at' => Clock::utc(), 'active_order_id' => null],
        'vehicle_plan_id = :p AND order_id = :o',
        ['p' => $planId, 'o' => $seeded['orderId']]
    );

    $result = vpsRunSummary(['from' => $today, 'to' => $today]);
    assertSame(0, $result['rows'][0]['orderCount'], 'removed membership must not count as an active order');

    // 2026-09-24 — data starts at row 6 in the combined Order Details sheet;
    // with zero matching rows the sheet shows its "no matching orders"
    // message instead (see buildCombinedOrderDetailSheet()'s own empty
    // branch), so there is nothing at row 6 to read.
    $export = vpsBuildExport(['from' => $today, 'to' => $today]);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    assertSame(null, $sheet->getCell('A6')->getValue(), 'removed membership must not appear in Order Details');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
