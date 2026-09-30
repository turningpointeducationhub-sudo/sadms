<?php declare(strict_types=1);

/**
 * Sales-value / round-off consistency — integration tests against a real
 * local MySQL database, real unmodified Database/Auth/Clock/OrderFilter,
 * exactly as production runs it. See test_order_summary_bootstrap.php for
 * why this style (no PHPUnit in this project) and seedRoundOff() for the
 * exact fixture (mirrors the user-approved example: Order A 2490.40 -> round
 * off -0.40 -> 2490.00; Order B 1000.60 -> round off +0.40 -> 1001.00).
 *
 * Business rule under test: FINAL SALES VALUE = orders.total_amount for
 * order-level reporting (retailer/salesExecutive/date/overall/average order
 * value/Excel Orders+Salesperson sheets); order_items.line_total stays the
 * source for product/category/brand, unchanged, because round_off cannot be
 * attributed to one product line without inventing an allocation rule.
 *
 * Run: php test_round_off_consistency.php
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

use App\Http\Controllers\OrderExportController;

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

function findRow(array $report, string $key): ?array
{
    foreach ($report['rows'] as $row) {
        if ($row['key'] === $key) return $row;
    }
    return null;
}

// -----------------------------------------------------------------
// Fixture-derived expected figures (see seedRoundOff()).
// Order A: retailer1/SE1, total_amount 2490.00, line_total 2490.40.
// Order B: retailer2/SE2, total_amount 1001.00, line_total 1000.60.
// Order C: retailer1/SE1, total_amount 500.00, two lines 300.00 + 200.00.
// Order PENDING: excluded by default status scope.
// -----------------------------------------------------------------
const EXPECT_RETAILER_1_ORDER_LEVEL = 2990.00; // 2490.00 + 500.00
const EXPECT_RETAILER_1_ITEM_LEVEL_EQUIV = 2990.40; // 2490.40 + 300.00 + 200.00
const EXPECT_RETAILER_2_ORDER_LEVEL = 1001.00;
const EXPECT_RETAILER_2_ITEM_LEVEL_EQUIV = 1000.60;
const EXPECT_OVERALL_ORDER_LEVEL = 3991.00; // 2490.00 + 1001.00 + 500.00
const EXPECT_PRODUCT_A_ITEM_LEVEL = 2790.40; // 2490.40 (order A) + 300.00 (order C)
const EXPECT_PRODUCT_B_ITEM_LEVEL = 1200.60; // 1000.60 (order B) + 200.00 (order C)

seedRoundOff();

// ---------------------------------------------------------------------
check('1. Overall Revenue KPI uses SUM(orders.total_amount), not SUM(oi.line_total)', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    assertSame(EXPECT_OVERALL_ORDER_LEVEL, $report['totals']['revenue'], 'overall revenue must be order-level final totals');
});

check('2. Retailer-wise revenue uses final order totals, not raw item totals', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);

    $r1 = findRow($report, RETAILER_1);
    $r2 = findRow($report, RETAILER_2);
    assertSame(EXPECT_RETAILER_1_ORDER_LEVEL, $r1['revenue'], 'retailer1 revenue must be order-level (2490.00 + 500.00)');
    assertSame(EXPECT_RETAILER_2_ORDER_LEVEL, $r2['revenue'], 'retailer2 revenue must be order-level (1001.00)');
});

check('3. Salesperson-wise revenue uses final order totals, not raw item totals', function () {
    setAdmin();
    $report = runReport(['dimension' => 'salesExecutive', 'from' => '2026-09-04', 'to' => '2026-09-04']);

    $se1 = findRow($report, SE_1);
    $se2 = findRow($report, SE_2);
    assertSame(EXPECT_RETAILER_1_ORDER_LEVEL, $se1['revenue'], 'SE1 revenue must be order-level (owns orders A + C)');
    assertSame(EXPECT_RETAILER_2_ORDER_LEVEL, $se2['revenue'], 'SE2 revenue must be order-level (owns order B)');
});

check('4. Average Order Value = SUM(orders.total_amount) / COUNT(DISTINCT orders.id)', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);

    assertSame(3, $report['totals']['orders'], 'three FULFILLED orders in range');
    assertSame(round(EXPECT_OVERALL_ORDER_LEVEL / 3, 2), $report['totals']['averageOrderValue'], 'AOV must divide final totals by distinct order count');

    $r1 = findRow($report, RETAILER_1);
    assertSame(round(EXPECT_RETAILER_1_ORDER_LEVEL / 2, 2), $r1['averageOrderValue'], 'per-row AOV must also use the corrected revenue');
});

check('5. Product-wise revenue remains item-level SUM(oi.line_total), unchanged', function () {
    setAdmin();
    $report = runReport(['dimension' => 'product', 'from' => '2026-09-04', 'to' => '2026-09-04']);

    $a = findRow($report, RO_PRODUCT_A);
    $b = findRow($report, RO_PRODUCT_B);
    assertSame(EXPECT_PRODUCT_A_ITEM_LEVEL, $a['revenue'], 'product A revenue must stay item-level (2490.40 + 300.00)');
    assertSame(EXPECT_PRODUCT_B_ITEM_LEVEL, $b['revenue'], 'product B revenue must stay item-level (1000.60 + 200.00)');
});

check('6. Category-wise revenue remains item-level, unchanged', function () {
    setAdmin();
    $report = runReport(['dimension' => 'category', 'from' => '2026-09-04', 'to' => '2026-09-04']);

    $catA = findRow($report, RO_CATEGORY_A);
    $catB = findRow($report, RO_CATEGORY_B);
    assertSame(EXPECT_PRODUCT_A_ITEM_LEVEL, $catA['revenue'], 'category A revenue must stay item-level');
    assertSame(EXPECT_PRODUCT_B_ITEM_LEVEL, $catB['revenue'], 'category B revenue must stay item-level');
});

check('7. Brand-wise revenue remains item-level, unchanged', function () {
    setAdmin();
    $report = runReport(['dimension' => 'brand', 'from' => '2026-09-04', 'to' => '2026-09-04']);

    $brandA = findRow($report, RO_BRAND_A);
    $brandB = findRow($report, RO_BRAND_B);
    assertSame(EXPECT_PRODUCT_A_ITEM_LEVEL, $brandA['revenue'], 'brand A revenue must stay item-level');
    assertSame(EXPECT_PRODUCT_B_ITEM_LEVEL, $brandB['revenue'], 'brand B revenue must stay item-level');
});

check('8. A multi-line order is counted once financially, not once per line', function () {
    setAdmin();
    // Order C alone has two lines and no rounding at all (500.00 = 300.00 +
    // 200.00 exactly), so if the order-level companion query ever joined
    // order_items directly, retailer1's total would come out inflated by
    // Order C's own total_amount an extra time (2990.00 + 500.00 = 3490.00).
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    $r1 = findRow($report, RETAILER_1);
    assertSame(EXPECT_RETAILER_1_ORDER_LEVEL, $r1['revenue'], 'order C (2 lines) must contribute exactly one total_amount, not one per line');
});

check('9. Overall totals are not inflated by any order\'s line count', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    assertSame(EXPECT_OVERALL_ORDER_LEVEL, $report['totals']['revenue'], 'grand total must equal the plain sum of each order\'s total_amount once');
});

check('10. Pagination totals remain full-filtered order-level totals, not just the current page', function () {
    setAdmin();
    $report = runReport([
        'dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04',
        'page' => '1', 'perPage' => '1',
    ]);
    assertSame(1, count($report['rows']), 'page 1 with perPage=1 must return exactly one row');
    assertSame(EXPECT_OVERALL_ORDER_LEVEL, $report['totals']['revenue'], 'totals must cover all matching orders, not just the page');
});

check('11. Status filters unchanged: default excludes PENDING, explicit status includes it', function () {
    setAdmin();
    $default = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    assertSame(EXPECT_OVERALL_ORDER_LEVEL, $default['totals']['revenue'], 'default FULFILLED scope must exclude the PENDING order');

    $pending = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04', 'status' => 'PENDING']);
    assertSame(9999.00, $pending['totals']['revenue'], 'explicit status=PENDING must surface the pending order\'s own total_amount');
});

check('12. Tenant isolation unchanged: Tenant B never inflates Tenant A totals', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    assertSame(EXPECT_OVERALL_ORDER_LEVEL, $report['totals']['revenue'], 'Tenant B\'s 88888.00 order must not leak into Tenant A\'s total');
    if (findRow($report, RETAILER_B) !== null) {
        throw new \RuntimeException('Tenant B retailer must never appear for a Tenant A caller');
    }
});

check('13. SALES_EXECUTIVE role scoping unaffected: sees only own orders, order-level revenue', function () {
    setExecutive(SE_1);
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    assertSame(EXPECT_RETAILER_1_ORDER_LEVEL, $report['totals']['revenue'], 'SE1-scoped total must be order-level, limited to SE1\'s own orders');
    if (findRow($report, RETAILER_2) !== null) {
        throw new \RuntimeException('retailer2 (SE2\'s order) must not be visible to an SE1-scoped caller');
    }
});

check('14. SUPER_ADMIN Order Summary (paginated) still works end-to-end', function () {
    setAdmin();
    $report = runReport([
        'dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04',
        'page' => '1', 'perPage' => '25',
    ]);
    assertSame(2, $report['pagination']['totalGroups'], 'two retailers must match (retailer1, retailer2)');
    assertSame(EXPECT_OVERALL_ORDER_LEVEL, $report['totals']['revenue'], 'paginated totals must still be order-level');
});

check('15. Existing response fields unchanged in shape (no field renamed or removed)', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    $row = findRow($report, RETAILER_1);

    foreach (['key', 'name', 'detail', 'orders', 'quantity', 'weightKg', 'volumeLtr',
              'taxableAmount', 'taxAmount', 'revenue', 'taxable', 'tax', 'sharePercent', 'averageOrderValue'] as $field) {
        if (!array_key_exists($field, $row)) throw new \RuntimeException("missing pre-existing field: $field");
    }
});

check('16. A rate-approved/manually-adjusted order uses its stored total_amount verbatim', function () {
    setAdmin();
    // 2026-09-05: total_amount 1234.56 vs line_total 1300.00 — nowhere near a
    // nearest-rupee rounding of the line total, so a pass here proves the
    // report reads the stored column rather than recomputing anything.
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-05', 'to' => '2026-09-05']);
    $r1 = findRow($report, RETAILER_1);
    assertSame(1234.56, $r1['revenue'], 'must use orders.total_amount as stored, not a recomputed rounding of line_total');
});

check('17. Retailer-level and product-level totals intentionally diverge by exactly the order-level round_off', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    $r1 = findRow($report, RETAILER_1);
    $r2 = findRow($report, RETAILER_2);

    // retailer1 owns order A (round_off -0.40) and order C (round_off 0):
    // order-level total is 0.40 LOWER than the sum of its own item lines.
    assertSame(-0.40, round($r1['revenue'] - EXPECT_RETAILER_1_ITEM_LEVEL_EQUIV, 2), 'retailer1 divergence must equal order A\'s -0.40 round_off');
    // retailer2 owns only order B (round_off +0.40): order-level total is
    // 0.40 HIGHER than its item-line sum. This is intentional (V1 does not
    // allocate round_off to products), not a bug.
    assertSame(0.40, round($r2['revenue'] - EXPECT_RETAILER_2_ITEM_LEVEL_EQUIV, 2), 'retailer2 divergence must equal order B\'s +0.40 round_off');
});

check('18. categoryId filter on an order-level dimension falls back to item-level revenue (no whole-order leakage)', function () {
    setAdmin();
    // Order C has one categoryA line (300.00) and one categoryB line
    // (200.00). If order-level revenue were kept under a category filter,
    // retailer1 would wrongly show its FULL 500.00 for order C even though
    // only 300.00 of it is category A. Falling back to item-level (matching
    // quantity's own filtered scope) is the correct, consistent behaviour.
    $report = runReport([
        'dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04',
        'categoryId' => RO_CATEGORY_A,
    ]);
    $r1 = findRow($report, RETAILER_1);
    assertSame(EXPECT_PRODUCT_A_ITEM_LEVEL, $r1['revenue'], 'categoryId-filtered retailer revenue must equal the filtered item-level sum, not the full order totals');
    assertSame(13.0, $r1['quantity'], 'quantity must reflect only category A lines (10 + 3)');
    if (findRow($report, RETAILER_2) !== null) {
        throw new \RuntimeException('retailer2 has no category A lines and must not appear');
    }
});

check('19. brandId filter on salesExecutive dimension also falls back to item-level revenue', function () {
    setAdmin();
    $report = runReport([
        'dimension' => 'salesExecutive', 'from' => '2026-09-04', 'to' => '2026-09-04',
        'brandId' => RO_BRAND_A,
    ]);
    $se1 = findRow($report, SE_1);
    assertSame(EXPECT_PRODUCT_A_ITEM_LEVEL, $se1['revenue'], 'brandId-filtered salesperson revenue must be item-level, matching its own filtered quantity');
});

check('20. Existing CSV export contract and revenue values are unchanged/consistent', function () {
    $php = PHP_BINARY !== '' ? PHP_BINARY : 'php';
    $script = escapeshellarg(__DIR__ . '/test_round_off_csv_subprocess.php');
    $output = shell_exec("$php -d display_errors=stderr $script 2>/dev/null");

    if ($output === null || $output === '') {
        throw new \RuntimeException('CSV subprocess produced no output');
    }

    $csv = str_starts_with($output, "\xEF\xBB\xBF") ? substr($output, 3) : $output;
    $lines = array_values(array_filter(preg_split('/\r\n|\n/', trim($csv))));

    $header = str_getcsv($lines[0], ',', '"', '\\');
    assertSame(9, count($header), 'CSV header must still have exactly 9 columns');
    assertSame('Revenue', $header[8], 'ninth column must still be Revenue');

    $byName = [];
    foreach (array_slice($lines, 1) as $line) {
        $fields = str_getcsv($line, ',', '"', '\\');
        $byName[$fields[0]] = (float) $fields[8];
    }

    assertSame(EXPECT_RETAILER_1_ORDER_LEVEL, $byName['Shop One'] ?? null, 'CSV revenue for Shop One must be the order-level total, same as JSON');
    assertSame(EXPECT_RETAILER_2_ORDER_LEVEL, $byName['Shop Two'] ?? null, 'CSV revenue for Shop Two must be the order-level total, same as JSON');
});

// ---------------------------------------------------------------------
// Critical reconciliation: for identical filters, the Overall Revenue KPI
// must equal the Detailed Excel Orders sheet's Total Amount total, exactly
// to 2 decimal places — the whole point of this fix.
// ---------------------------------------------------------------------
check('CRITICAL: Overall Revenue KPI === Detailed Excel Orders sheet Total Amount, exactly', function () {
    setAdmin();

    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-04', 'to' => '2026-09-04']);
    $kpiRevenue = round($report['totals']['revenue'], 2);

    $export = buildExport(['from' => '2026-09-04', 'to' => '2026-09-04']);
    $ordersSheet = $export['spreadsheet']->getSheetByName('Orders');
    $rows = sheetToArray($ordersSheet, 4); // header row is row 4 in the Orders sheet (title + date-range rows precede it)
    $totalRow = end($rows);

    // Column F (index 5) is Total Amount; the TOTAL row's cell is a =SUM(...)
    // formula, which sheetToArray()'s rangeToArray(..., calculateFormulas: true) evaluates.
    $excelTotal = round((float) $totalRow[5], 2);

    assertSame($kpiRevenue, $excelTotal, 'Sales Reports overall revenue must exactly equal the Excel Orders sheet total');
    assertSame(EXPECT_OVERALL_ORDER_LEVEL, $excelTotal, 'both must equal the known fixture total of 3991.00');

    // Salesperson Summary sheet must reconcile to the same grand total too.
    $spSheet = $export['spreadsheet']->getSheetByName('Salesperson Summary');
    $spRows = sheetToArray($spSheet, 2);
    $spTotal = 0.0;
    foreach ($spRows as $row) {
        $spTotal += (float) $row[3]; // column D: Total Sales
    }
    assertSame(EXPECT_OVERALL_ORDER_LEVEL, round($spTotal, 2), 'Salesperson Summary total sales must also reconcile to the same order-level grand total');
});

echo "\n$pass passed, $fail failed\n";
if ($fail > 0) exit(1);
