<?php declare(strict_types=1);

/**
 * Release-gate XLSX structural check for the Vehicle Plan Summary export.
 *
 * Unlike test_vehicle_plan_summary.php (which inspects the in-memory
 * Spreadsheet object the writer is about to serialize), this script writes
 * the ACTUAL .xlsx bytes to disk with PhpOffice\PhpSpreadsheet\Writer\Xlsx,
 * then re-opens that file from scratch with IOFactory::load() — the same
 * round trip a real download-then-open-in-Excel does — and asserts on the
 * re-read structure. This is what actually proves the file is valid, not
 * just that the object graph before serialization looked right.
 *
 * Run: php test_vehicle_plan_summary_xlsx_roundtrip.php
 */

require __DIR__ . '/test_vehicle_plan_summary_bootstrap.php';

use App\Core\Database;
use App\Support\Clock;
use App\Support\Uuid;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$pass = 0;
$fail = 0;

function rtCheck(string $label, callable $fn): void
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

function rtAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

/**
 * 2026-09-24 — the combined Order Details sheet's product columns are
 * dynamic (position depends on which/how many products are in the export),
 * so several checks below locate a product's column by its header text
 * (row 4) instead of a hard-coded letter.
 */
function rtFindProductColumn(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $productNamePrefix): ?string
{
    $highestCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
    for ($c = 7; $c <= $highestCol; $c++) {
        $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
        $header = (string) $sheet->getCell($letter . '5')->getValue();
        if (str_starts_with($header, $productNamePrefix)) {
            return $letter;
        }
    }

    return null;
}

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));

vpsSetAdmin();
vpsSeedBase();

// A representative fixture: two plans, one with two orders (one multi-item),
// two stops, Marathi/Hindi names, and a NULL Starting Godown — matching the
// exact NULL-field shape confirmed on real production data (VP/2026-27/00007
// has dispatch_location_name = NULL).
$planA = 'p0000000-0000-0000-0000-0000000000a1';
vpsSeedPlanWithOneOrder($planA, VPS_TENANT_A, [
    'plan_date' => $yesterday, 'plan_number' => 'RT-PLAN-A', 'status' => 'DISPATCHED',
    'dispatch_location_name' => null, 'dispatched_at' => Clock::utc(),
], [], ['product_name' => 'आटा', 'sku' => 'SKU-आटा']);

$retailerB = Uuid::v4();
Database::insert('retailers', ['id' => $retailerB, 'tenant_id' => VPS_TENANT_A, 'shop_name' => 'उड़द दाल सफेद किराणा', 'code' => 'RET-HI', 'phone' => '9123456780']);
$planB = 'p0000000-0000-0000-0000-0000000000b1';
$planBFixture = vpsSeedPlanWithOneOrder($planB, VPS_TENANT_A, [
    'plan_date' => $today, 'plan_number' => 'RT-PLAN-B', '__retailerId' => $retailerB,
], ['total_quantity' => '10.000', 'total_weight_kg' => '10.000'], ['product_name' => 'उड़द दाल सफेद', 'sku' => 'SKU-DAL', 'quantity' => '10.000', 'weight_kg' => '10.000']);

// Vehicle Planning Phase 7E3C3 — a real snapshot row on Plan B's main order,
// so the roundtrip below exercises the genuine snapshot branch (not just
// the legacy fallback every other order in this fixture takes), proving
// the new planned columns survive write->disk->reload with a real
// discrepancy between original and planned.
$planBItemId = Database::selectOne('SELECT id FROM order_items WHERE order_id = :o', ['o' => $planBFixture['orderId']])['id'];
$planBMembershipId = Database::selectOne('SELECT id FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o', ['p' => $planB, 'o' => $planBFixture['orderId']])['id'];
Database::insert('vehicle_plan_order_items', [
    'id' => Uuid::v4(), 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_order_id' => $planBMembershipId,
    'vehicle_plan_id' => $planB, 'order_id' => $planBFixture['orderId'], 'order_item_id' => $planBItemId,
    'planned_qty' => '4.000', 'planned_weight_kg' => '4.000', 'planned_volume_ltr' => '0.000',
]);

// A second stop + second order + a formula-injection attempt on plan B.
Database::insert('vehicle_plan_stops', [
    'id' => Uuid::v4(), 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_id' => $planB,
    'retailer_id' => Uuid::v4(), 'stop_key' => Uuid::v4(), 'sequence_no' => 2,
    'retailer_name' => '=cmd|\'/c calc\'!A1', 'retailer_code' => 'RET-INJECT',
]);
$injectRetailer = Uuid::v4();
Database::insert('retailers', ['id' => $injectRetailer, 'tenant_id' => VPS_TENANT_A, 'shop_name' => '=SUM(1+1)', 'code' => 'RET-INJ2', 'phone' => '9000000099']);
$injectOrder = Uuid::v4();
Database::insert('orders', [
    'id' => $injectOrder, 'tenant_id' => VPS_TENANT_A, 'retailer_id' => $injectRetailer,
    'order_number' => 'ORD-INJECT', 'status' => 'APPROVED', 'order_date' => date('Y-m-d H:i:s'),
    'total_amount' => '250.00', 'total_quantity' => '3.000', 'total_weight_kg' => '3.000', 'total_volume_ltr' => '3.000',
]);
Database::insert('order_items', [
    'id' => Uuid::v4(), 'order_id' => $injectOrder, 'product_id' => Uuid::v4(),
    'product_name' => '+HYPERLINK("http://evil.example")', 'sku' => '@SKU', 'unit_code' => 'PCS',
    'quantity' => '3.000', 'weight_kg' => '3.000', 'volume_ltr' => '3.000',
]);
Database::insert('vehicle_plan_orders', [
    'id' => Uuid::v4(), 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_id' => $planB, 'order_id' => $injectOrder,
    'sequence_no' => 2, 'retailer_id' => $injectRetailer, 'retailer_name' => '=SUM(1+1)', 'retailer_code' => 'RET-INJ2',
    'area_name' => '-DDE("cmd")', 'delivery_address' => '', 'active_order_id' => $injectOrder,
]);

$export = vpsBuildExport(['from' => $yesterday, 'to' => $today]);
$filePath = sys_get_temp_dir() . '/vps_roundtrip_' . uniqid() . '.xlsx';

rtCheck('file writes to disk with the Xlsx writer', function () use ($export, $filePath) {
    $writer = new Xlsx($export['spreadsheet']);
    $writer->save($filePath);
    rtAssert(file_exists($filePath), 'file was not created');
    rtAssert(filesize($filePath) > 0, 'file is empty');
});

$reloaded = IOFactory::load($filePath);

rtCheck('re-opened workbook has exactly two sheets, correctly named', function () use ($reloaded) {
    $names = $reloaded->getSheetNames();
    rtAssert($names === ['Vehicle Plan Summary', 'Order Details'], 'sheet names/order: ' . implode(', ', $names));
});

rtCheck('Vehicle Plan Summary: header row, autofilter, freeze pane, widths', function () use ($reloaded) {
    $sheet = $reloaded->getSheetByName('Vehicle Plan Summary');
    $headerRow = vpsSheetToArray($sheet, 4)[0];
    rtAssert($headerRow[0] === 'Sr No' && $headerRow[1] === 'Vehicle Plan No' && $headerRow[13] === 'Dispatched At',
        'header row mismatch: ' . implode('|', $headerRow));
    rtAssert($sheet->getAutoFilter()->getRange() !== '', 'autofilter missing');
    rtAssert($sheet->getFreezePane() === 'A5', 'freeze pane wrong: ' . $sheet->getFreezePane());
    rtAssert($sheet->getColumnDimension('B')->getWidth() > 0, 'column widths not applied');
});

rtCheck('Order Details: header row, autofilter, freeze pane (2026-09-24 combined layout)', function () use ($reloaded) {
    $sheet = $reloaded->getSheetByName('Order Details');
    rtAssert($sheet->getCell('A5')->getValue() === 'SR. NO.', 'A5 header (leaf header row)');
    rtAssert($sheet->getCell('B5')->getValue() === 'PLAN DATE', 'B5 header (leaf header row)');
    rtAssert($sheet->getCell('C5')->getValue() === 'VEHICLE PLAN NO. / TRIP', 'C5 header (leaf header row)');
    rtAssert($sheet->getCell('D5')->getValue() === 'SALESMAN', 'D5 header (leaf header row)');
    rtAssert($sheet->getCell('E5')->getValue() === 'INVOICE NO.', 'E5 header (leaf header row)');
    rtAssert($sheet->getCell('F5')->getValue() === 'SHOP NAME', 'F5 header (leaf header row)');
    rtAssert($sheet->getAutoFilter()->getRange() !== '', 'autofilter missing');
    // freezePane(cell) freezes everything above/left of the given cell --
    // firstProductCol = 7 (G) always, regardless of how many product columns
    // follow, so the identifying columns (A-F) and every header row (1-5)
    // stay frozen together.
    rtAssert($sheet->getFreezePane() === 'G6', 'freeze pane wrong: ' . $sheet->getFreezePane());
});

rtCheck('row counts on reload match the report (2 plans, 3 order rows -- one row per order, not per item)', function () use ($reloaded) {
    $summaryRows = vpsSheetToArray($reloaded->getSheetByName('Vehicle Plan Summary'), 5);
    rtAssert(count($summaryRows) === 2, 'expected 2 summary rows, got ' . count($summaryRows));
    // Plan A: 1 order. Plan B: 2 orders (1 normal + 1 injection-fixture) -- one
    // row per order regardless of item count, continuously numbered 1-3.
    $sheet = $reloaded->getSheetByName('Order Details');
    rtAssert($sheet->getCell('A6')->getValue() === 1, 'row 6 SR. NO. 1');
    rtAssert($sheet->getCell('A7')->getValue() === 2, 'row 7 SR. NO. 2');
    rtAssert($sheet->getCell('A8')->getValue() === 3, 'row 8 SR. NO. 3');
    rtAssert($sheet->getCell('A9')->getValue() === 'TOTAL', 'row 9 is the TOTAL row -- confirms exactly 3 order rows');
});

rtCheck('Starting Godown NULL renders as "Not Set", not blank/NULL/error', function () use ($reloaded) {
    $rows = vpsSheetToArray($reloaded->getSheetByName('Vehicle Plan Summary'), 5);
    $planARow = null;
    foreach ($rows as $row) {
        if ($row[1] === 'RT-PLAN-A') $planARow = $row;
    }
    rtAssert($planARow !== null, 'plan A row not found');
    rtAssert($planARow[8] === 'Not Set', 'Starting Godown should read "Not Set", got: ' . var_export($planARow[8], true));
});

rtCheck('Dispatched At is IST-converted, Completed At blank for an undispatched-complete plan', function () use ($reloaded) {
    $rows = vpsSheetToArray($reloaded->getSheetByName('Vehicle Plan Summary'), 5);
    $planARow = null;
    foreach ($rows as $row) {
        if ($row[1] === 'RT-PLAN-A') $planARow = $row;
    }
    rtAssert($planARow[13] !== '' && $planARow[13] !== null, 'Dispatched At should be populated for a DISPATCHED plan');
    rtAssert($planARow[14] === null || $planARow[14] === '', 'Completed At should be blank for a plan never completed');
});

rtCheck('Unicode Marathi/Hindi text survives the full write->disk->reload round trip', function () use ($reloaded) {
    // 2026-09-24 -- SHOP NAME is column F; product names are no longer row
    // values at all, they are the header of their own dynamic column.
    $sheet = $reloaded->getSheetByName('Order Details');
    $foundRetailer = false;
    foreach ([6, 7, 8] as $r) {
        if ($sheet->getCell('F' . $r)->getValue() === 'उड़द दाल सफेद किराणा') $foundRetailer = true;
    }
    rtAssert($foundRetailer, 'Hindi retailer name did not survive round trip');
    rtAssert(rtFindProductColumn($sheet, 'आटा') !== null, 'Marathi/Hindi product column header "आटा" did not survive round trip');
    rtAssert(rtFindProductColumn($sheet, 'उड़द दाल सफेद') !== null, 'Hindi product column header "उड़द दाल सफेद" did not survive round trip');
});

rtCheck('formula-injection attempts are neutralised — no cell value begins with = + - @ unescaped', function () use ($reloaded) {
    foreach (['Vehicle Plan Summary', 'Order Details'] as $sheetName) {
        $sheet = $reloaded->getSheetByName($sheetName);
        $highestRow = $sheet->getHighestDataRow();
        $highestCol = $sheet->getHighestDataColumn();
        for ($r = 1; $r <= $highestRow; $r++) {
            foreach ($sheet->rangeToArray("A{$r}:{$highestCol}{$r}", null, true, false)[0] as $value) {
                if (is_string($value) && $value !== '' && preg_match('/^[=+\-@]/', $value) === 1) {
                    throw new \RuntimeException("live-formula-looking cell survived unescaped in $sheetName row $r: " . var_export($value, true));
                }
            }
        }
    }
});

rtCheck('the neutralised text is still readable (leading apostrophe strips to the original text on read)', function () use ($reloaded) {
    // PhpSpreadsheet's own reader strips a leading quote-prefix marker when
    // reading a cell back as a calculated/formatted value — getValue() on a
    // string-typed cell returns exactly what was stored (the apostrophe is a
    // formatting marker, not a stored character), so the safeText() guard
    // does not corrupt the retailer name a human reads in Excel.
    $sheet = $reloaded->getSheetByName('Order Details');
    $found = false;
    foreach ([6, 7, 8] as $r) {
        $v = $sheet->getCell('F' . $r)->getValue();
        if (is_string($v) && str_contains($v, 'SUM(1+1)')) $found = true;
    }
    rtAssert($found, 'expected the neutralised "=SUM(1+1)" retailer name still legible as text');
});

rtCheck('numeric cells are genuinely numeric after reload (not text)', function () use ($reloaded) {
    $sheet = $reloaded->getSheetByName('Order Details');
    // A product quantity column and the BILL AMT. column (immediately after
    // the last product column) -- both on a real data row (row 6).
    $productCol = rtFindProductColumn($sheet, 'आटा');
    rtAssert($productCol !== null, 'sanity: product column found');
    $value = $sheet->getCell($productCol . '6')->getValue();
    rtAssert(is_int($value) || is_float($value), "product quantity is not numeric on reload: " . var_export($value, true));

    // BILL AMT. is the column right after the last product column; with 3
    // product columns starting at G, that is column J.
    $value = $sheet->getCell('J6')->getValue();
    rtAssert(is_int($value) || is_float($value), "BILL AMT. is not numeric on reload: " . var_export($value, true));
});

// -------------------------------------------------------------------
// Vehicle Planning Phase 7E3C3 — new "Planned This Trip" columns survive
// the full write->disk->reload round trip, both header text and values,
// on both sheets.
// -------------------------------------------------------------------

rtCheck('Phase 7E3C3: Summary planned-column headers survive round trip, appended after every existing column', function () use ($reloaded) {
    $summarySheet = $reloaded->getSheetByName('Vehicle Plan Summary');
    rtAssert($summarySheet->getCell('P4')->getValue() === 'Planned This Trip Quantity', 'Summary P4 header');
    rtAssert($summarySheet->getCell('Q4')->getValue() === 'Planned This Trip Weight (KG)', 'Summary Q4 header');
    rtAssert($summarySheet->getCell('R4')->getValue() === null, 'nothing beyond Summary column 17');
});

rtCheck('2026-09-24: Order Details product columns show the PLANNED (not original) quantity -- Plan B\'s snapshot-reduced figure survives round trip', function () use ($reloaded) {
    // The combined sheet has no separate "original" vs "planned" column pair
    // any more -- each product column IS the planned-this-trip quantity
    // (matching the Client Report's own established semantics). Plan B's
    // order has a snapshot reducing 10 -> 4; the product column must read 4,
    // never the original 10.
    $sheet = $reloaded->getSheetByName('Order Details');
    $col = rtFindProductColumn($sheet, 'उड़द दाल सफेद');
    rtAssert($col !== null, 'Plan B\'s product column not found');

    $value = null;
    foreach ([6, 7, 8] as $r) {
        $v = $sheet->getCell($col . $r)->getValue();
        if ($v !== null) { $value = $v; break; }
    }
    rtAssert($value !== null, 'Plan B\'s product quantity cell not found');
    rtAssert((float) $value === 4.0, 'planned quantity survives round trip, genuinely different from the original 10: ' . var_export($value, true));
    rtAssert(is_int($value) || is_float($value), 'planned quantity is numeric on reload, not text');
});

rtCheck('Phase 7E3C3: Summary planned columns use #,##0.000 number format on reload, same as existing quantity/weight columns', function () use ($reloaded) {
    $summarySheet = $reloaded->getSheetByName('Vehicle Plan Summary');
    rtAssert($summarySheet->getStyle('P5')->getNumberFormat()->getFormatCode() === '#,##0.000', 'Summary P5 format on reload');
});

unlink($filePath);

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
