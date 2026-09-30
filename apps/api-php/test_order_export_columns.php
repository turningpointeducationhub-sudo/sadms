<?php declare(strict_types=1);

/**
 * Hardening-pass tests for the SADMS Detailed Order Excel Export diff
 * review: the colLetter() column-reference bug (Blocker 1) and the
 * product_id-only column identity (Blocker 2). Same style as
 * test_order_export.php: real local MySQL, no PHPUnit in this project.
 *
 * Run: php test_order_export_columns.php
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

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

// =======================================================================
// REQUIRED COLUMN TESTS — direct assertions against the exact library API
// OrderExportController now uses (PhpOffice\PhpSpreadsheet\Cell\Coordinate),
// not a hand-rolled algorithm. This is the fix itself under test, not a
// reimplementation of it.
// =======================================================================

check('1. column 1 => A', fn() => assertSame('A', Coordinate::stringFromColumnIndex(1), 'column 1'));
check('2. column 26 => Z', fn() => assertSame('Z', Coordinate::stringFromColumnIndex(26), 'column 26'));
check('3. column 27 => AA', fn() => assertSame('AA', Coordinate::stringFromColumnIndex(27), 'column 27'));
check('4. column 28 => AB', fn() => assertSame('AB', Coordinate::stringFromColumnIndex(28), 'column 28'));
check('5. column 42 => AP', fn() => assertSame('AP', Coordinate::stringFromColumnIndex(42), 'column 42'));
check('6. column 52 => AZ', fn() => assertSame('AZ', Coordinate::stringFromColumnIndex(52), 'column 52'));
check('7. column 53 => BA', fn() => assertSame('BA', Coordinate::stringFromColumnIndex(53), 'column 53'));
check('8. column 702 => ZZ', fn() => assertSame('ZZ', Coordinate::stringFromColumnIndex(702), 'column 702'));
check('9. column 703 => AAA', fn() => assertSame('AAA', Coordinate::stringFromColumnIndex(703), 'column 703'));

// =======================================================================
// WIDE EXPORT — 6 fixed + 42 product columns (absolute columns 7..48).
// Column 27 = product 21 ("Product-21"), column 42 = product 36
// ("Product-36"), matching the task's required AA/AP checkpoints.
// =======================================================================

seedWideProductFixture(42);

check('10. wide export: last product column reference is correct (column 48)', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');
    $headerRow = sheetToArray($sheet, 4)[0];

    // 6 fixed + 42 products = 48 columns total.
    assertSame(48, count($headerRow), 'header row must have exactly 48 columns');
    assertSame('Product-42 (KG)', $headerRow[47], 'last column (48th, index 47) must be Product-42');
});

check('11. wide export: header range reaches the actual last column (AV)', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');

    $lastColLetter = Coordinate::stringFromColumnIndex(48);
    assertSame('AV', $lastColLetter, 'sanity: column 48 must be AV');

    // The header row (row 4) styling range must span to AV, not truncate at A.
    $style = $sheet->getStyle('A4:' . $lastColLetter . '4');
    if (!$style->getFont()->getBold()) {
        throw new \RuntimeException('header range does not reach column AV — bold styling missing at the true last column');
    }
});

check('12. wide export: autofilter reaches the actual last column (AV)', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');

    $autoFilterRange = $sheet->getAutoFilter()->getRange();
    if (!str_contains($autoFilterRange, 'AV')) {
        throw new \RuntimeException("autofilter range must reach column AV, got: $autoFilterRange");
    }
});

check('13. wide export: totals formula for column 27 (AA) references AA, not A', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');

    // headerRow=4, one data row (all 42 products are on ONE order) => row 5,
    // totals row = 6. Column 27 = "AA".
    $formula = $sheet->getCell('AA6')->getValue();
    if (!is_string($formula) || !str_starts_with($formula, '=SUM(AA')) {
        throw new \RuntimeException('column AA totals formula must reference AA, got: ' . var_export($formula, true));
    }

    // Calculated value must equal Product-21's quantity (21), not Product-1's.
    $calculated = $sheet->getCell('AA6')->getCalculatedValue();
    assertSame(21.0, (float) $calculated, 'AA totals formula calculated value');
});

check('14. wide export: totals formula for column 42 (AP) references AP, not P', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');

    $formula = $sheet->getCell('AP6')->getValue();
    if (!is_string($formula) || !str_starts_with($formula, '=SUM(AP')) {
        throw new \RuntimeException('column AP totals formula must reference AP, got: ' . var_export($formula, true));
    }

    $calculated = $sheet->getCell('AP6')->getCalculatedValue();
    assertSame(36.0, (float) $calculated, 'AP totals formula calculated value (Product-36 quantity)');
});

check('15. wide export: numeric cell types are preserved at wide columns', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');

    // Row 5 is the one data row; column AA (Product-21) must hold numeric 21.
    $value = $sheet->getCell('AA5')->getValue();
    if (!is_numeric($value)) {
        throw new \RuntimeException('column AA data cell must be numeric, got: ' . var_export($value, true));
    }
    assertSame(21.0, (float) $value, 'AA data cell value');
});

check('16. wide export: generated XLSX re-opens successfully after a 42-product export', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);

    $tmp = sys_get_temp_dir() . '/order_export_wide_test_' . uniqid() . '.xlsx';
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($result['spreadsheet']);
    $writer->save($tmp);

    try {
        if (!file_exists($tmp) || filesize($tmp) === 0) throw new \RuntimeException('no file was written');

        $reopened = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
        $sheet = $reopened->getSheetByName('Orders');
        $headerRow = sheetToArray($sheet, 4)[0];
        assertSame(48, count($headerRow), 're-opened header row must still have 48 columns');
        assertSame('Product-42 (KG)', $headerRow[47], 're-opened last column must still be Product-42');
    } finally {
        @unlink($tmp);
    }
});

// =======================================================================
// RENAMED PRODUCT — deterministic "most recent snapshot wins".
// =======================================================================

seedRenamedProductFixture();

check('17. renamed product: header shows the NEWEST historical name, not the oldest or the live master row', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-01-01', 'to' => '2026-12-31']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');
    $headerRow = sheetToArray($sheet, 4)[0];

    // Only one product/unit_code pair exists in this fixture — exactly one product column.
    $productHeaders = array_slice($headerRow, 6);
    assertSame(['New Product Name (KG)'], $productHeaders, 'header must show the most recent order\'s name, never the older one or the live products-master row');
});

check('18. renamed product: quantities from BOTH orders occupy the SAME column', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-01-01', 'to' => '2026-12-31']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');
    $rows = sheetToArray($sheet, 5);
    $dataRows = array_values(array_filter($rows, fn ($r) => ($r[0] ?? null) !== 'TOTAL'));

    assertSame(2, count($dataRows), 'both the old and new order must appear as rows');
    // Column 7 (index 6) is the one product column in this fixture.
    $quantities = array_map(fn ($r) => (float) $r[6], $dataRows);
    sort($quantities);
    assertSame([4.0, 6.0], $quantities, 'both orders\' quantities (4 and 6) must be in the same "New Product Name (KG)" column');
});

// =======================================================================
// CHANGED UOM — same product_id, different unit_code => separate columns.
// =======================================================================

seedChangedUomFixture();

check('19. changed UOM: creates two separate columns, never one combined column', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-01-01', 'to' => '2026-12-31']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');
    $headerRow = sheetToArray($sheet, 4)[0];
    $productHeaders = array_slice($headerRow, 6);

    sort($productHeaders);
    assertSame(['Product Name (KG)', 'Product Name (PCS)'], $productHeaders, 'must produce exactly two columns, one per historical unit_code');
});

check('20. changed UOM: the PCS order has 2 only in the PCS column, blank in KG', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-01-01', 'to' => '2026-12-31']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');
    $headerRow = sheetToArray($sheet, 4)[0];
    $rows = sheetToArray($sheet, 5);
    $dataRows = array_values(array_filter($rows, fn ($r) => ($r[0] ?? null) !== 'TOTAL'));

    $pcsCol = array_search('Product Name (PCS)', $headerRow, true);
    $kgCol = array_search('Product Name (KG)', $headerRow, true);

    $pcsOrderRow = null;
    foreach ($dataRows as $row) {
        if ($row[1] === 'SO/TEST/UOM01') $pcsOrderRow = $row;
    }
    if ($pcsOrderRow === null) throw new \RuntimeException('PCS order row not found');

    assertSame(2.0, (float) $pcsOrderRow[$pcsCol], 'PCS order must show 2 in the PCS column');
    $kgCell = $pcsOrderRow[$kgCol] ?? null;
    if ($kgCell !== null && $kgCell !== '') {
        throw new \RuntimeException('PCS order must be blank in the KG column, got: ' . var_export($kgCell, true));
    }
});

check('21. changed UOM: the KG order has 5 only in the KG column, blank in PCS', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-01-01', 'to' => '2026-12-31']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');
    $headerRow = sheetToArray($sheet, 4)[0];
    $rows = sheetToArray($sheet, 5);
    $dataRows = array_values(array_filter($rows, fn ($r) => ($r[0] ?? null) !== 'TOTAL'));

    $pcsCol = array_search('Product Name (PCS)', $headerRow, true);
    $kgCol = array_search('Product Name (KG)', $headerRow, true);

    $kgOrderRow = null;
    foreach ($dataRows as $row) {
        if ($row[1] === 'SO/TEST/UOM02') $kgOrderRow = $row;
    }
    if ($kgOrderRow === null) throw new \RuntimeException('KG order row not found');

    assertSame(5.0, (float) $kgOrderRow[$kgCol], 'KG order must show 5 in the KG column');
    $pcsCell = $kgOrderRow[$pcsCol] ?? null;
    if ($pcsCell !== null && $pcsCell !== '') {
        throw new \RuntimeException('KG order must be blank in the PCS column, got: ' . var_export($pcsCell, true));
    }
});

check('22. changed UOM: Product Summary produces two separate rows, never one mixed row', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-01-01', 'to' => '2026-12-31']);
    $sheet = $result['spreadsheet']->getSheetByName('Product Summary');
    $rows = array_slice(sheetToArray($sheet, 1), 1);

    assertSame(2, count($rows), 'exactly two Product Summary rows, one per unit_code');

    $byUnit = [];
    foreach ($rows as $row) {
        // Header: Product, SKU, Unit, Order Count, Total Quantity, Total Value
        $byUnit[$row[2]] = $row;
    }

    if (!isset($byUnit['PCS']) || !isset($byUnit['KG'])) {
        throw new \RuntimeException('expected one PCS row and one KG row, got units: ' . implode(',', array_keys($byUnit)));
    }
    assertSame(2.0, (float) $byUnit['PCS'][4], 'PCS row total quantity');
    assertSame(5.0, (float) $byUnit['KG'][4], 'KG row total quantity');
    assertSame(1, (int) $byUnit['PCS'][3], 'PCS row order count');
    assertSame(1, (int) $byUnit['KG'][3], 'KG row order count');
    // No mixed scalar anywhere: neither row's quantity is 7 (2+5).
    foreach ($rows as $row) {
        if ((float) $row[4] === 7.0) {
            throw new \RuntimeException('a Product Summary row shows the combined 2+5=7 quantity — UOMs were mixed');
        }
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
