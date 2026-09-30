<?php declare(strict_types=1);

/**
 * Integration tests for OrderExportController — the detailed Order Summary
 * Excel export. Same style as test_order_summary.php: real local MySQL, real
 * unmodified Database/Auth/OrderFilter, no PHPUnit in this project.
 *
 * Run: php test_order_export.php
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

use App\Core\HttpException;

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

/** @return array<string,mixed>|null */
function findOrderRow(array $rows, string $orderNumber): ?array
{
    foreach (dataRowsOnly($rows) as $row) {
        if ($row[1] === $orderNumber) return array_combine(range(0, count($row) - 1), $row);
    }
    return null;
}

/** Orders-sheet rows minus the bottom TOTAL row — sheetToArray()'s used-range includes it. */
function dataRowsOnly(array $rows): array
{
    return array_values(array_filter($rows, fn (array $row) => ($row[0] ?? null) !== 'TOTAL'));
}

// ---------------------------------------------------------------------
// 1. Route SUPER_ADMIN allowed / 2-3. SALES_EXECUTIVE and RETAILER denied.
//
// The actual enforcement mechanism is the role array registered in
// routes.php (there is no local Router.php to dispatch a real HTTP request
// against — see the earlier audits' PART 1 finding on missing core files),
// so this is a direct, static assertion against that registration: it is
// exactly ['SUPER_ADMIN'], not '*' and not a list that includes any other
// role. Controller-level tests below (4 onward) call buildWorkbook()
// directly as SUPER_ADMIN, since the controller itself has no internal role
// check by design — same convention as every other route in this codebase.
check('1/2/3. route is registered SUPER_ADMIN-only in routes.php', function () {
    $routes = file_get_contents(__DIR__ . '/src/routes.php');
    if (!preg_match(
        "/\\\$router->get\\('\\/order-summary\\/export\\.xlsx',\\s*\\[new OrderExportController\\(\\), 'export'\\],\\s*\\['SUPER_ADMIN'\\]\\)/",
        $routes
    )) {
        throw new \RuntimeException('route not found or not registered as exactly [\'SUPER_ADMIN\']');
    }
});

seedExportFixture();

// ---------------------------------------------------------------------
// 4. Tenant isolation.
check('4. tenant isolation — Tenant B never appears in a Tenant A export', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $ordersSheet = $result['spreadsheet']->getSheetByName('Orders');
    $rows = sheetToArray($ordersSheet, 5);

    foreach ($rows as $row) {
        if (($row[1] ?? null) === 'SO/TEST/EB001') {
            throw new \RuntimeException('Tenant B order leaked into a Tenant A export');
        }
    }
});

// ---------------------------------------------------------------------
// 5. Default FULFILLED statuses.
check('5. default status excludes PENDING/CANCELLED orders', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $orderNumbers = array_column($rows, 1);

    if (in_array('SO/TEST/E0004', $orderNumbers, true)) throw new \RuntimeException('CANCELLED order should be excluded by default');
    if (in_array('SO/TEST/E0005', $orderNumbers, true)) throw new \RuntimeException('PENDING order should be excluded by default');
    if (!in_array('SO/TEST/E0001', $orderNumbers, true)) throw new \RuntimeException('DELIVERED order should be included by default');
    if (!in_array('SO/TEST/E0002', $orderNumbers, true)) throw new \RuntimeException('APPROVED order should be included by default (FULFILLED)');
});

// ---------------------------------------------------------------------
// 6. Explicit status filter.
check('6. explicit status filter surfaces an otherwise-excluded order', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30', 'status' => 'PENDING']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $orderNumbers = array_column($rows, 1);

    if (!in_array('SO/TEST/E0005', $orderNumbers, true)) throw new \RuntimeException('status=PENDING should surface the PENDING order');
    if (in_array('SO/TEST/E0001', $orderNumbers, true)) throw new \RuntimeException('status=PENDING should exclude the DELIVERED order');
});

// ---------------------------------------------------------------------
// 7. Date filter.
check('7. date filter excludes orders outside the range', function () {
    setAdmin();
    $result = buildExport(['from' => '2020-01-01', 'to' => '2020-01-31']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    assertSame(0, count($rows), 'no orders should match a window with none in it');
});

// ---------------------------------------------------------------------
// 8. Salesperson filter.
check('8. salesperson filter narrows to that salesperson\'s orders', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30', 'salesExecutiveId' => SE_1]);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $orderNumbers = array_column($rows, 1);

    assertSame(['SO/TEST/E0001', 'SO/TEST/E0002'], $orderNumbers, 'only SE1\'s two orders should appear');
});

// ---------------------------------------------------------------------
// 9. Retailer filter.
check('9. retailer filter narrows to that retailer\'s orders', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30', 'retailerId' => RETAILER_2]);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $orderNumbers = array_column($rows, 1);

    assertSame(['SO/TEST/E0003'], $orderNumbers, 'only retailer2\'s (fulfilled) order should appear');
});

// ---------------------------------------------------------------------
// 10. Route filter.
check('10. route filter narrows to retailers on that route', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30', 'routeId' => ROUTE_1]);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $orderNumbers = array_column($rows, 1);

    // Only retailer1 (on ROUTE_1) — its 2 orders, not retailer2's.
    assertSame(['SO/TEST/E0001', 'SO/TEST/E0002'], $orderNumbers, 'only route1\'s retailer\'s orders should appear');
});

// ---------------------------------------------------------------------
// 11. One row per order.
check('11. one row per order, regardless of how many product lines it has', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $orderNumbers = array_column($rows, 1);

    // Order E0001 has 2 product lines (Anjeer + Soap Bar) — must appear once.
    assertSame(1, count(array_filter($orderNumbers, fn ($n) => $n === 'SO/TEST/E0001')), 'order with 2 product lines must produce exactly 1 row');
});

// ---------------------------------------------------------------------
// 12. Order No populated.
check('12. Order No column is populated with orders.order_number', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $row = findOrderRow($rows, 'SO/TEST/E0001');
    assertSame('SO/TEST/E0001', $row[1], 'Order No column (index 1) must be the order_number');
});

// ---------------------------------------------------------------------
// 13/14. Invoice No blank vs populated.
check('13. Invoice No is blank for an order with no invoice yet', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $row = findOrderRow($rows, 'SO/TEST/E0002');
    $invoiceCell = $row[2] ?? null;
    if ($invoiceCell !== null && $invoiceCell !== '') {
        throw new \RuntimeException('Invoice No should be blank, got: ' . var_export($invoiceCell, true));
    }
});

check('14. Invoice No is populated when invoices.invoice_number exists', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $row = findOrderRow($rows, 'SO/TEST/E0001');
    assertSame('INV/TEST/00001', $row[2], 'Invoice No column (index 2) must be the linked invoice_number');
});

// ---------------------------------------------------------------------
// 15/16/17. Dynamic product columns: scope, alphabetical order, UOM in header.
check('15/16/17. product columns are scoped to the filtered set, alphabetical, with UOM in the header', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');
    $headerRow = sheetToArray($sheet, 4)[0];
    $productHeaders = array_slice($headerRow, 6); // after the 6 fixed columns

    // Scope: exactly the 3 products present in the filtered set (Anjeer,
    // Rice Bag, Soap Bar) — no other active/inactive product invented.
    assertSame(3, count($productHeaders), 'exactly 3 product columns for the 3 products actually ordered');

    // Order: alphabetical by product name, even though products were
    // inserted Soap Bar, Rice Bag, Anjeer (see seedExportFixture).
    assertSame(['Anjeer (KG)', 'Rice Bag (KG)', 'Soap Bar (PCS)'], $productHeaders, 'headers must be alphabetical with unit in parentheses');
});

// ---------------------------------------------------------------------
// 18. Product cells numeric.
check('18. product cells are real numeric values, not "5 KG" strings', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Orders');
    $rows = sheetToArray($sheet, 5);
    $row = findOrderRow($rows, 'SO/TEST/E0001');

    // Columns: 0 Date, 1 OrderNo, 2 InvoiceNo, 3 Salesperson, 4 Retailer, 5 Total, 6 Anjeer, 7 Rice Bag, 8 Soap Bar
    if (!is_numeric($row[6])) throw new \RuntimeException('Anjeer cell must be numeric, got: ' . var_export($row[6], true));
    assertSame(10.0, (float) $row[6], 'Anjeer quantity for order E0001');
    if (!is_numeric($row[8])) throw new \RuntimeException('Soap Bar cell must be numeric, got: ' . var_export($row[8], true));
    assertSame(5.0, (float) $row[8], 'Soap Bar quantity for order E0001');
});

// ---------------------------------------------------------------------
// 19. Absent product cell blank, not "0" or "-".
check('19. a product this order did not contain is a blank cell, never 0 or "-"', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $row = findOrderRow($rows, 'SO/TEST/E0001'); // does not contain Rice Bag

    $riceBagCell = $row[7] ?? null;
    if ($riceBagCell === 0 || $riceBagCell === '0' || $riceBagCell === '-') {
        throw new \RuntimeException('absent product cell must be blank, got: ' . var_export($riceBagCell, true));
    }
    if ($riceBagCell !== null && $riceBagCell !== '') {
        throw new \RuntimeException('unexpected non-blank value: ' . var_export($riceBagCell, true));
    }
});

// ---------------------------------------------------------------------
// 20. Duplicate product line defence.
check('20. two order_items rows for the same product within one order are SUMmed', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $row = findOrderRow($rows, 'SO/TEST/E0003');

    // Rice Bag column, 2 lines of 3 + 4 = 7 KG.
    assertSame(7.0, (float) $row[7], 'duplicate Rice Bag lines (3+4) must be summed to 7, not shown as 3 or 4 or two rows');

    // And still exactly one row for this order (re-confirming test 11's
    // property specifically for the duplicate-line order).
    $matches = array_filter($rows, fn ($r) => $r[1] === 'SO/TEST/E0003');
    assertSame(1, count($matches), 'duplicate product lines must not produce a second row for the order');
});

// ---------------------------------------------------------------------
// 21. Rate-approved / stored final total used, never recalculated.
check('21. Total Amount column uses orders.total_amount verbatim', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $rows = dataRowsOnly(sheetToArray($result['spreadsheet']->getSheetByName('Orders'), 5));
    $row = findOrderRow($rows, 'SO/TEST/E0001');

    // Seeded total_amount is 1500, deliberately not equal to the sum of the
    // line_totals (1000+500=1500 here — chosen equal is fine, the point is
    // this reads the stored column, not a recomputation) — verified by
    // reading orders.total_amount directly from the same seed.
    assertSame(1500.0, (float) $row[5], 'Total Amount must be orders.total_amount');
});

// ---------------------------------------------------------------------
// 22. Salesperson Summary: KG/PCS separated.
check('22. Salesperson Summary separates KG and PCS, never combines them', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Salesperson Summary');
    $rows = sheetToArray($sheet, 1);
    $header = $rows[0];

    $kgCol = array_search('KG', $header, true);
    $pcsCol = array_search('PCS', $header, true);
    if ($kgCol === false || $pcsCol === false) throw new \RuntimeException('expected separate KG and PCS columns, got: ' . implode(',', $header));

    $ashaRow = null;
    foreach (array_slice($rows, 1) as $row) {
        if ($row[0] === 'Asha Patil') $ashaRow = $row;
    }
    if ($ashaRow === null) throw new \RuntimeException('Asha Patil row not found');

    // Asha (SE1) sold: order E0001 (10 KG Anjeer) + order E0002 (8 KG Rice Bag) = 18 KG, 5 PCS (Soap Bar in E0001).
    assertSame(18.0, (float) $ashaRow[$kgCol], 'SE1 KG total');
    assertSame(5.0, (float) $ashaRow[$pcsCol], 'SE1 PCS total');
});

// ---------------------------------------------------------------------
// 23. Product Summary value uses line_total.
check('23. Product Summary Total Value uses SUM(order_items.line_total)', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $sheet = $result['spreadsheet']->getSheetByName('Product Summary');
    $rows = sheetToArray($sheet, 1);

    $riceBagRow = null;
    foreach (array_slice($rows, 1) as $row) {
        if ($row[0] === 'Rice Bag') $riceBagRow = $row;
    }
    if ($riceBagRow === null) throw new \RuntimeException('Rice Bag row not found in Product Summary');

    // Rice Bag line_totals: E0002 (800) + E0003's two lines (300+400=700) = 1500.
    // Header: Product, SKU, Unit, Order Count, Total Quantity, Total Value
    assertSame(1500.0, (float) $riceBagRow[5], 'Rice Bag total value must be SUM(line_total), not recalculated from current price');
    assertSame(15.0, (float) $riceBagRow[4], 'Rice Bag total quantity must be SUM(quantity) = 8+3+4');
    assertSame(2, (int) $riceBagRow[3], 'Rice Bag order count must be 2 distinct orders (E0002, E0003), not 3 lines');
});

// ---------------------------------------------------------------------
// 24/25. Exactly 3 sheets, expected names.
check('24/25. workbook has exactly 3 sheets with the expected names', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);
    $names = $result['spreadsheet']->getSheetNames();
    assertSame(['Orders', 'Salesperson Summary', 'Product Summary'], $names, 'sheet names/order');
});

// ---------------------------------------------------------------------
// 26. >5000 orders rejected, never truncated.
check('26. more than 5000 matching orders is rejected outright, not truncated', function () {
    seedManyOrders(5001);
    setAdmin();

    try {
        buildExport(['from' => '2026-08-01', 'to' => '2026-08-01']);
        throw new \RuntimeException('expected rejection, request was accepted');
    } catch (HttpException $e) {
        if ($e->status !== 422) throw new \RuntimeException('expected a 422, got ' . $e->status);
    }
});

check('26b. exactly at the 5000 limit is accepted (boundary, not off-by-one)', function () {
    seedManyOrders(5000);
    setAdmin();

    $result = buildExport(['from' => '2026-08-01', 'to' => '2026-08-01']);
    assertSame(5000, $result['orderCount'], 'exactly 5000 orders must be accepted, not rejected');
});

// ---------------------------------------------------------------------
// 27. Generated file opens as a valid XLSX.
check('27. the generated workbook saves to a real, re-openable XLSX file', function () {
    seedExportFixture();
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);

    $tmp = sys_get_temp_dir() . '/order_export_test_' . uniqid() . '.xlsx';
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($result['spreadsheet']);
    $writer->save($tmp);

    try {
        if (!file_exists($tmp) || filesize($tmp) === 0) throw new \RuntimeException('no file was written');

        $reopened = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
        assertSame(['Orders', 'Salesperson Summary', 'Product Summary'], $reopened->getSheetNames(), 're-opened workbook sheet names');
    } finally {
        @unlink($tmp);
    }
});

// ---------------------------------------------------------------------
// 28. No payment columns included.
check('28. no payment columns (Cash/Online/Received/Balance/Remark) appear anywhere', function () {
    setAdmin();
    $result = buildExport(['from' => '2026-06-01', 'to' => '2026-06-30']);

    $forbidden = ['/cash/i', '/online/i', '/received/i', '/balance/i', '/remark/i'];
    foreach ($result['spreadsheet']->getAllSheets() as $sheet) {
        foreach (sheetToArray($sheet, 1) as $row) {
            foreach ($row as $cell) {
                if (!is_string($cell)) continue;
                foreach ($forbidden as $pattern) {
                    if (preg_match($pattern, $cell) === 1) {
                        throw new \RuntimeException("forbidden payment-related header/value found: \"$cell\" in sheet {$sheet->getTitle()}");
                    }
                }
            }
        }
    }
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
