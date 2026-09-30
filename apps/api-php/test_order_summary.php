<?php declare(strict_types=1);

/**
 * Integration tests for the Order Summary / Analytics additive extension to
 * ReportController::run() (quantityByUnitCode, averageOrderValue, opt-in
 * status override) — against a real local MySQL database, real unmodified
 * Database/Auth/Clock/OrderStatus, exactly as production runs it. See
 * test_order_summary_bootstrap.php for why this style (no PHPUnit in this
 * project) and exactly what schema/data it seeds.
 *
 * Run: php test_order_summary.php
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

use App\Http\Controllers\ReportController;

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

function uomMap(array $row): array
{
    $map = [];
    foreach ($row['quantityByUnitCode'] as $entry) {
        $map[$entry['unitCode']] = $entry['quantity'];
    }
    return $map;
}

seed();

// ---------------------------------------------------------------------
// 1 & 6. Retailer quantityByUnitCode: KG and PCS returned separately, plus
// every pre-existing response field still present with its old meaning.
check('1. retailer dimension: quantityByUnitCode separates KG and PCS', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30']);

    $row = findRow($report, RETAILER_1);
    if ($row === null) throw new \RuntimeException('retailer1 row missing');

    $uom = uomMap($row);
    assertSame(120.0, $uom['KG'] ?? null, 'retailer1 KG total (order1 100 + order5 20)');
    assertSame(50.0, $uom['PCS'] ?? null, 'retailer1 PCS total (order2 50)');

    // The pre-existing, still-mixed `quantity` field is untouched: it is the
    // raw cross-UOM sum (100+50+20=170), exactly as before this change.
    assertSame(170.0, $row['quantity'], 'existing quantity field must remain the raw mixed sum, unchanged');
});

check('6. existing response fields unchanged in shape and meaning', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30']);
    $row = findRow($report, RETAILER_1);

    foreach (['key', 'name', 'detail', 'orders', 'quantity', 'weightKg', 'volumeLtr',
              'taxableAmount', 'taxAmount', 'revenue', 'taxable', 'tax', 'sharePercent'] as $field) {
        if (!array_key_exists($field, $row)) throw new \RuntimeException("missing pre-existing field: $field");
    }
    foreach (['dimension', 'dimensionLabel', 'from', 'to', 'rows', 'totals', 'generatedAt'] as $field) {
        if (!array_key_exists($field, $report)) throw new \RuntimeException("missing pre-existing top-level field: $field");
    }
    // A caller that never asked for pagination must not see pagination
    // metadata appear from nowhere — see test 7c below for the caller that does.
    if (array_key_exists('pagination', $report)) {
        throw new \RuntimeException('pagination key must be absent for a non-paginated (legacy) call');
    }
    foreach (['orders', 'quantity', 'weightKg', 'volumeLtr', 'taxableAmount', 'taxAmount', 'revenue', 'taxable', 'tax'] as $field) {
        if (!array_key_exists($field, $report['totals'])) throw new \RuntimeException("missing pre-existing totals field: $field");
    }

    assertSame(3, $row['orders'], 'retailer1 order count (order1, order2, order5)');
    assertSame(1700.0, $row['revenue'], 'retailer1 revenue = sum(line_total) 1000+500+200');
    assertSame(120.0, $row['weightKg'], 'retailer1 weightKg (order1 100 + order5 20, PCS line contributes 0)');
    assertSame(0.0, $row['volumeLtr'], 'no liquid products seeded — volumeLtr must be 0, not hidden/omitted');
});

// ---------------------------------------------------------------------
// 2. Salesperson quantityByUnitCode: KG and PCS returned separately, and the
// existing "Unassigned" bucket behaviour (LEFT JOIN sales_executives) holds.
check('2. salesExecutive dimension: quantityByUnitCode separates KG and PCS', function () {
    setAdmin();
    $report = runReport(['dimension' => 'salesExecutive', 'from' => '2026-06-01', 'to' => '2026-06-30']);

    $se1Row = findRow($report, SE_1);
    if ($se1Row === null) throw new \RuntimeException('SE1 row missing');
    $uom = uomMap($se1Row);
    assertSame(100.0, $uom['KG'] ?? null, 'SE1 KG total (order1 only, order5 has no executive)');
    assertSame(50.0, $uom['PCS'] ?? null, 'SE1 PCS total (order2)');

    $unassigned = findRow($report, '__unassigned__');
    if ($unassigned === null) throw new \RuntimeException('Unassigned bucket missing for order5 (no sales_executive_id)');
    assertSame('Unassigned', $unassigned['name'], 'unassigned row label');
    $uomUnassigned = uomMap($unassigned);
    assertSame(20.0, $uomUnassigned['KG'] ?? null, 'unassigned KG total (order5)');
});

// ---------------------------------------------------------------------
// 3. Product row: normal homogeneous UOM behaviour (one product => one unit).
check('3. product dimension: homogeneous UOM per product row', function () {
    setAdmin();
    $report = runReport(['dimension' => 'product', 'from' => '2026-06-01', 'to' => '2026-06-30']);

    $riceRow = findRow($report, PRODUCT_KG);
    $uom = uomMap($riceRow);
    assertSame(1, count($uom), 'Rice Bag should only ever show one unit_code bucket');
    assertSame(120.0, $uom['KG'] ?? null, 'Rice Bag KG total (order1 100 + order5 20)');
    assertSame(120.0, $riceRow['quantity'], 'product-dimension quantity is safe to read directly (homogeneous UOM)');

    $soapRow = findRow($report, PRODUCT_PCS);
    $uomSoap = uomMap($soapRow);
    assertSame(1, count($uomSoap), 'Soap Bar should only ever show one unit_code bucket');
    assertSame(50.0, $uomSoap['PCS'] ?? null, 'Soap Bar PCS total (order2)');
});

// ---------------------------------------------------------------------
// 4. averageOrderValue correct, per row and in totals, divide-by-zero safe.
check('4. averageOrderValue = revenue / orders, per row and totals', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30']);
    $row = findRow($report, RETAILER_1);

    assertSame(round(1700.0 / 3, 2), $row['averageOrderValue'], 'retailer1 averageOrderValue');
    assertSame(round($report['totals']['revenue'] / $report['totals']['orders'], 2),
        $report['totals']['averageOrderValue'], 'totals.averageOrderValue derives from totals.revenue/totals.orders');
});

check('4b. averageOrderValue is 0.0, not a division error, when a group has zero orders', function () {
    // A dimension/date window guaranteed to match nothing.
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2020-01-01', 'to' => '2020-01-31']);
    assertSame(0, $report['totals']['orders'], 'no orders in this window');
    assertSame(0.0, $report['totals']['averageOrderValue'], 'divide-by-zero must yield 0.0, not throw');
});

// ---------------------------------------------------------------------
// 5. FULFILLED default excludes PENDING, CANCELLED, REJECTED.
check('5. default status excludes PENDING and CANCELLED (retailer2 has zero rows)', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30']);
    if (findRow($report, RETAILER_2) !== null) {
        throw new \RuntimeException('retailer2 (PENDING+CANCELLED only) must not appear under the default status filter');
    }
});

check('5b. explicit valid status override is opt-in and does not change the default for other callers', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30', 'status' => 'PENDING']);
    $row = findRow($report, RETAILER_2);
    if ($row === null) throw new \RuntimeException('explicit status=PENDING should surface retailer2 (its PENDING order)');
    assertSame(1, $row['orders'], 'retailer2 under status=PENDING should show exactly its one PENDING order');

    // Confirm the untouched default still excludes it moments later, in the
    // same process — the override must not leak state between calls.
    $defaultReport = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30']);
    if (findRow($defaultReport, RETAILER_2) !== null) {
        throw new \RuntimeException('default status filter leaked state from the previous explicit-status call');
    }
});

check('5c. comma-separated valid statuses still work', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30', 'status' => 'PENDING,CANCELLED']);
    // Both retailer2's PENDING and CANCELLED orders should now be visible.
    $row = findRow($report, RETAILER_2);
    if ($row === null) throw new \RuntimeException('status=PENDING,CANCELLED should surface retailer2');
    assertSame(2, $row['orders'], 'retailer2 should show both its PENDING and CANCELLED orders');
});

check('5d. an invalid explicit status is rejected with a 422 validation error, not silently ignored', function () {
    setAdmin();
    try {
        runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30', 'status' => 'NOT_A_REAL_STATUS']);
        throw new \RuntimeException('expected rejection, request was accepted');
    } catch (\App\Core\HttpException $e) {
        if ($e->errorCode !== 'VALIDATION_ERROR' || !isset($e->details['status'])) {
            throw new \RuntimeException('wrong exception shape: ' . $e->getMessage());
        }
    }
});

check('5e. a mix of one valid and one invalid status is still rejected wholesale, not partially applied', function () {
    setAdmin();
    try {
        runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30', 'status' => 'DELIVERED,BOGUS']);
        throw new \RuntimeException('expected rejection, request was accepted');
    } catch (\App\Core\HttpException $e) {
        if (!isset($e->details['status'])) throw new \RuntimeException('wrong exception shape: ' . $e->getMessage());
    }
});

// ---------------------------------------------------------------------
// 7. Role scoping unchanged: a Sales Executive only sees their own orders.
check('7. role scoping unchanged — SALES_EXECUTIVE sees only their own orders', function () {
    setExecutive(SE_1);
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30']);
    $row = findRow($report, RETAILER_1);
    // SE1 only owns order1+order2 (order5 has no executive) => 2 orders, not 3.
    assertSame(2, $row['orders'], 'SE1 should see order1+order2 only, not the unassigned order5');
    assertSame(1500.0, $row['revenue'], 'SE1-scoped revenue = 1000+500, excluding the unassigned order');

    if (findRow($report, RETAILER_2) !== null) {
        throw new \RuntimeException('SE1 must not see retailer2 rows at all (different executive, and excluded by status anyway)');
    }
});

check('7b. role scoping unchanged — RETAILER sees only their own shop', function () {
    setRetailer(RETAILER_1);
    $report = runReport(['dimension' => 'salesExecutive', 'from' => '2026-06-01', 'to' => '2026-06-30']);
    $totalOrders = $report['totals']['orders'];
    assertSame(3, $totalOrders, 'retailer1 (self-scoped) sees its own 3 fulfilled orders across SE1 + unassigned');
});

// ---------------------------------------------------------------------
// 8. Tenant isolation unchanged.
check('8. tenant isolation — Tenant B data never appears in a Tenant A query', function () {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-06-01', 'to' => '2026-06-30']);
    if (findRow($report, RETAILER_B) !== null) {
        throw new \RuntimeException('Tenant B retailer must never appear in a Tenant A report');
    }
    foreach ($report['rows'] as $row) {
        if ($row['revenue'] >= 50000.0) {
            throw new \RuntimeException('Tenant B revenue (50000) leaked into a Tenant A row');
        }
    }
});

// ---------------------------------------------------------------------
// 8b. CSV export stays at exactly its original 9 columns (V1 hardening
// decision: no export changes at all, JSON-only additive fields). Runs the
// REAL exportCsv() — which ends in exit() — in a subprocess against the
// same already-seeded database, rather than reproducing its logic by hand.
check('9. CSV export is exactly the original 9 columns, nothing appended', function () {
    seed();

    // display_errors=stderr forces a PHP-version deprecation notice unrelated
    // to this test (fputcsv()'s $escape parameter, under PHP 8.5's default
    // display_errors=On which sends it to stdout) off of stdout, so the
    // discarded 2>/dev/null actually catches it instead of it landing ahead
    // of the real CSV header.
    $php = PHP_BINARY !== '' ? PHP_BINARY : 'php';
    $script = escapeshellarg(__DIR__ . '/test_order_summary_csv_subprocess.php');
    $output = shell_exec("$php -d display_errors=stderr $script 2>/dev/null");

    if ($output === null || $output === '') {
        throw new \RuntimeException('CSV subprocess produced no output');
    }

    // Strip the UTF-8 BOM exportCsv() writes before the header row. Split on
    // \n rather than assuming \r\n — fputcsv()'s $eol defaults to a bare "\n".
    $csv = str_starts_with($output, "\xEF\xBB\xBF") ? substr($output, 3) : $output;
    $lines = array_values(array_filter(preg_split('/\r\n|\n/', trim($csv))));

    if (count($lines) < 1) throw new \RuntimeException('CSV subprocess output had no rows: ' . $output);

    $header = str_getcsv($lines[0], ',', '"', '\\');
    $expected = ['Retailer', 'Detail', 'Orders', 'Quantity', 'Weight (KG)', 'Volume (L)', 'Taxable', 'Tax', 'Revenue'];

    if ($header !== $expected) {
        throw new \RuntimeException('header mismatch — expected exactly ' . implode(',', $expected) . ', got ' . implode(',', $header));
    }
    assertSame(9, count($header), 'CSV header must have exactly 9 columns, nothing appended');

    // At least one data row, and it too has exactly 9 fields.
    if (count($lines) < 2) throw new \RuntimeException('CSV subprocess produced a header but no data rows');
    assertSame(9, count(str_getcsv($lines[1], ',', '"', '\\')), 'CSV data row must have exactly 9 columns, nothing appended');
});

// =======================================================================
// PAGINATION HARDENING TESTS — 520 retailers (past the legacy LIMIT 500),
// each with exactly one DELIVERED order of 10 KG / ₹100. Independent fixture
// from seed() above (seedManyRetailers wipes and reseeds).
// =======================================================================

$RETAILER_COUNT = 520;
$manyRetailerIds = seedManyRetailers($RETAILER_COUNT);

// A Tenant B row on top of the 520, to confirm tenant scoping still holds
// once pagination/totalGroups queries are in play, not just the grouped rows.
\App\Core\Database::insert('tenants', ['id' => TENANT_B, 'name' => 'Tenant B']);
\App\Core\Database::insert('retailers', ['id' => RETAILER_B, 'tenant_id' => TENANT_B, 'shop_name' => 'Other Tenant Shop', 'code' => 'OTHER']);
\App\Core\Database::insert('orders', [
    'id' => 'ordb0002-0000-0000-0000-000000000002', 'tenant_id' => TENANT_B,
    'retailer_id' => RETAILER_B, 'sales_executive_id' => null,
    'order_number' => 'SO/TEST/B0002', 'total_amount' => 9999990,
    'status' => 'DELIVERED', 'order_date' => '2026-07-01 09:00:00',
]);
\App\Core\Database::insert('order_items', [
    'id' => 'itemb002-0000-0000-0000-000000000002', 'order_id' => 'ordb0002-0000-0000-0000-000000000002',
    'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
    'quantity' => 999999, 'weight_kg' => 999999, 'volume_ltr' => 0,
    'taxable_amount' => 9999990, 'line_total' => 9999990,
]);

check('10. paginating across all pages reaches every group, past the legacy LIMIT 500', function () use ($RETAILER_COUNT) {
    setAdmin();
    $seenKeys = [];

    for ($page = 1; $page <= 6; $page++) {
        $report = runReport([
            'dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01',
            'page' => (string) $page, 'perPage' => '100',
        ]);
        foreach ($report['rows'] as $row) {
            $seenKeys[$row['key']] = true;
        }
    }

    assertSame($RETAILER_COUNT, count($seenKeys), 'walking every page must reach all 520 retailers, none dropped, none duplicated as a different key');
});

check('11. totalGroups reports the true number of dimension groups, not the order count', function () use ($RETAILER_COUNT) {
    setAdmin();
    $report = runReport([
        'dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01',
        'page' => '1', 'perPage' => '100',
    ]);
    assertSame($RETAILER_COUNT, $report['pagination']['totalGroups'], 'totalGroups must equal the 520 seeded retailers');
    assertSame(6, $report['pagination']['totalPages'], 'ceil(520/100) = 6 pages');
    // Different from totals.orders, which counts orders (520, one per
    // retailer here) — same number in this fixture by design, but a
    // different concept, so both are asserted independently.
    assertSame($RETAILER_COUNT, $report['totals']['orders'], 'one order per retailer in this fixture');
});

check('12. page 1 and page 2 contain entirely distinct rows', function () {
    setAdmin();
    $page1 = runReport(['dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01', 'page' => '1', 'perPage' => '100']);
    $page2 = runReport(['dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01', 'page' => '2', 'perPage' => '100']);

    $keys1 = array_column($page1['rows'], 'key');
    $keys2 = array_column($page2['rows'], 'key');

    assertSame(100, count($keys1), 'page 1 should have exactly perPage=100 rows');
    assertSame(100, count($keys2), 'page 2 should have exactly perPage=100 rows');
    if (array_intersect($keys1, $keys2) !== []) {
        throw new \RuntimeException('page 1 and page 2 overlap — pagination is not advancing correctly');
    }
});

check('13. KPI totals are identical regardless of which page is requested', function () {
    setAdmin();
    $page1 = runReport(['dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01', 'page' => '1', 'perPage' => '100']);
    $page6 = runReport(['dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01', 'page' => '6', 'perPage' => '100']);

    foreach (['orders', 'revenue', 'quantity', 'weightKg', 'volumeLtr', 'averageOrderValue'] as $field) {
        assertSame($page1['totals'][$field], $page6['totals'][$field], "totals.$field must match across pages (page 1 vs page 6)");
    }
});

check('14. revenue total is the full filtered dataset, not just the current page', function () use ($RETAILER_COUNT) {
    setAdmin();
    // Page 6 alone only has 20 of the 520 rows (520 = 5*100 + 20) — if totals
    // were summed from just this page, revenue would be 20*100=2000, not
    // the full 52000.
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01', 'page' => '6', 'perPage' => '100']);
    assertSame(20, count($report['rows']), 'page 6 should hold the remaining 20 of 520 rows');
    assertSame((float) ($RETAILER_COUNT * 100), $report['totals']['revenue'], 'revenue total must cover all 520 retailers, not just the 20 on this page');
    assertSame((float) ($RETAILER_COUNT * 10), $report['totals']['quantity'], 'quantity total must likewise be full-data');
});

check('15. quantityByUnitCode totals are full-data, not scoped to the current page', function () use ($RETAILER_COUNT) {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01', 'page' => '6', 'perPage' => '100']);
    $uomTotals = [];
    foreach ($report['totals']['quantityByUnitCode'] as $entry) {
        $uomTotals[$entry['unitCode']] = $entry['quantity'];
    }
    assertSame((float) ($RETAILER_COUNT * 10), $uomTotals['KG'] ?? null, 'KG total across all 520 retailers, not just the 20 on page 6');
});

check('16. a non-paginated call against the same >500-group dataset keeps its exact legacy behaviour', function () use ($RETAILER_COUNT) {
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01']);

    if (array_key_exists('pagination', $report)) {
        throw new \RuntimeException('a call with no page/perPage must not receive pagination metadata');
    }
    // The pre-existing LIMIT 500 still caps rows shown — not "fixed" by this
    // hardening pass, deliberately: ReportsPage.tsx's behaviour must not change.
    assertSame(500, count($report['rows']), 'legacy LIMIT 500 must still apply verbatim when pagination is not requested');
    // And totals are still summed from just those (truncated) 500 rows, the
    // same known pre-existing limitation — 500*100=50000, not the true 52000.
    assertSame(50000.0, $report['totals']['revenue'], 'legacy totals remain summed from the LIMIT-500 row set, unchanged behaviour');
});

check('17. tenant scoping still holds for totalGroups/full-data totals under pagination', function () use ($RETAILER_COUNT) {
    setAdmin();
    $report = runReport([
        'dimension' => 'retailer', 'from' => '2026-07-01', 'to' => '2026-07-01',
        'page' => '1', 'perPage' => '100',
    ]);
    assertSame($RETAILER_COUNT, $report['pagination']['totalGroups'], 'Tenant B row must not inflate totalGroups for a Tenant A caller');
    assertSame((float) ($RETAILER_COUNT * 100), $report['totals']['revenue'], 'Tenant B\'s 9999990 revenue must not leak into Tenant A\'s full-data total');
    foreach ($report['rows'] as $row) {
        if ($row['key'] === RETAILER_B) throw new \RuntimeException('Tenant B retailer must never appear in a Tenant A page');
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
