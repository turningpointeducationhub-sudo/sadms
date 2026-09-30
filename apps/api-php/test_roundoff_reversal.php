<?php declare(strict_types=1);

/**
 * REVERSAL of the whole-rupee round-off rule — the client no longer wants
 * total_amount rounded to the nearest rupee; the exact 2-decimal calculated
 * amount IS the final payable total, and orders.round_off is pinned to
 * 0.00 going forward (OrderService::aggregateTotals(), the one function
 * both create() and recalculateTotals() share — see its docblock).
 *
 * Two layers tested here:
 *  - OrderService::aggregateTotals() directly, via Reflection (pure
 *    computation, no DB) — TEST A/B/C plus the reconciliation/no-double-
 *    counting scenarios.
 *  - OrderService::recalculateTotals() end-to-end against a real seeded
 *    order_items set (the same function a rate approval triggers), proving
 *    the public entry point behaves identically to the private helper.
 *  - ReportController/OrderExportController against seedExactTotal() (see
 *    test_order_summary_bootstrap.php), proving Sales Reports/Order
 *    Summary/Excel/Product/Category/Brand all reflect the new rule with NO
 *    remaining gap between order-level and item-level totals (round_off=0
 *    means, for brand-new orders, they are now identical by construction —
 *    unlike the previous engagement's intentional divergence).
 *
 * PDF (Bill/Invoice): mPDF is not installed in this local environment (it is
 * staged separately on production at vendor/mpdf_staging, outside this
 * repo's composer.json — see DocumentBuilder.php's docblock), so no PDF is
 * actually rendered here. Coverage for #16/#17 is a source-contract
 * assertion: DocumentBuilder.php's "Round off" row is still guarded by
 * `Money::compare($order['round_off'], '0') !== 0`, so a 0.00 round_off
 * (now always true for new orders) makes that row disappear on its own,
 * and the grand total line still reads $order['total_amount'] directly —
 * both confirmed by direct code reading in the Phase 8 audit and reasserted
 * here as a regression guard against the exact code shape changing quietly.
 *
 * Run: php test_roundoff_reversal.php
 */

require __DIR__ . '/test_order_summary_bootstrap.php';

use App\Core\Database;
use App\Domain\OrderService;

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

function taxLine(string $taxable, string $cgst = '0', string $sgst = '0', string $igst = '0', string $cess = '0'): array
{
    return [
        'quantity' => '1', 'unit_price' => $taxable, 'discount_amount' => '0',
        'taxable_amount' => $taxable, 'cgst_amount' => $cgst, 'sgst_amount' => $sgst,
        'igst_amount' => $igst, 'cess_amount' => $cess, 'weight_kg' => '0', 'volume_ltr' => '0',
    ];
}

// =======================================================================
// aggregateTotals() — pure computation, no DB.
// =======================================================================

check('TEST A: exact calculated final 2490.40 -> total_amount 2490.40, not 2490.00', function () {
    $t = aggregateTotals([taxLine('2490.40')]);
    assertSame('2490.40', $t['total'], 'total must preserve the exact decimal amount');
    assertSame('0.00', $t['roundOff'], 'round_off must be 0.00, not the old -0.40');
});

check('TEST B: exact calculated final 2490.60 -> total_amount 2490.60, not 2491.00', function () {
    $t = aggregateTotals([taxLine('2490.60')]);
    assertSame('2490.60', $t['total'], 'total must preserve the exact decimal amount, not round up');
    assertSame('0.00', $t['roundOff'], 'round_off must be 0.00, not the old +0.40');
});

check('TEST C: exact calculated final 2490.00 -> total_amount 2490.00 (whole-rupee case, no off-by-one)', function () {
    $t = aggregateTotals([taxLine('2490.00')]);
    assertSame('2490.00', $t['total'], 'a naturally whole-rupee total must still come out exact');
    assertSame('0.00', $t['roundOff'], 'round_off must be 0.00');
});

check('1. New order decimal amount preserved across multiple lines with tax splits', function () {
    $t = aggregateTotals([taxLine('2000.00', '180.00', '180.00'), taxLine('490.40', '0', '0')]);
    // 2000+180+180 + 490.40 = 2850.40
    assertSame('2850.40', $t['total'], 'multi-line total must sum exactly, no rounding applied');
});

check('2. No whole-rupee rounding is ever applied, regardless of the fractional part', function () {
    foreach (['0.01', '0.49', '0.50', '0.51', '0.99', '100.00', '999.99'] as $amount) {
        $t = aggregateTotals([taxLine($amount)]);
        assertSame($amount, $t['total'], "total for taxable=$amount must come out unrounded");
    }
});

check('3. A negative old-style round_off (subtotal like 2490.40) is not applied', function () {
    // Under the reversed OLD rule this would have been total=2490.00, roundOff=-0.40.
    $t = aggregateTotals([taxLine('2490.40')]);
    assertSame('0.00', $t['roundOff'], 'the old -0.40 round_off must never be produced again');
    assertSame('2490.40', $t['total'], 'total must not be reduced by 0.40');
});

check('4. A positive old-style round_off (subtotal like 2490.60) is not applied', function () {
    // Under the reversed OLD rule this would have been total=2491.00, roundOff=+0.40.
    $t = aggregateTotals([taxLine('2490.60')]);
    assertSame('0.00', $t['roundOff'], 'the old +0.40 round_off must never be produced again');
    assertSame('2490.60', $t['total'], 'total must not be increased by 0.40');
});

check('6. Order subtotal/tax/total reconcile exactly: total === taxable+cgst+sgst+igst+cess', function () {
    $t = aggregateTotals([taxLine('2000.00', '180.00', '180.00', '0', '10.50')]);
    $sum = bcadd(bcadd(bcadd($t['taxable'], $t['cgst'], 10), $t['sgst'], 10), $t['cess'], 10);
    assertSame(round((float) $t['total'], 2), round((float) $sum, 2), 'total must equal the plain sum of taxable + every tax component, no adjustment');
    assertSame('2370.50', $t['total'], 'reconciled total must be exact: 2000.00+180.00+180.00+10.50');
});

check('23. round_off can never be double-counted: always exactly 0.00, never added or subtracted', function () {
    // A basket of odd-paisa lines that would previously have forced a
    // nonzero round_off in either direction.
    $lines = [taxLine('333.33'), taxLine('333.33'), taxLine('333.34')];
    $t = aggregateTotals($lines);
    assertSame('0.00', $t['roundOff'], 'round_off must be 0.00 regardless of how the lines sum');
    assertSame('1000.00', $t['total'], 'total must be the plain sum, 333.33+333.33+333.34=1000.00, untouched by any adjustment');
});

// =======================================================================
// recalculateTotals() — the same function a rate approval triggers,
// end-to-end against real seeded order_items.
// =======================================================================

check('5. Rate approval recalculation (recalculateTotals) preserves the exact decimal total', function () {
    seedExactTotal();

    // Simulate a rate-approval-style edit: EX_ORDER_A's single line's
    // unit_price/taxable_amount changed directly in order_items (exactly
    // what RateChangeRequestController::approve() does to one line before
    // calling recalculateTotals()), to a fresh non-round figure.
    Database::run(
        'UPDATE order_items SET unit_price = :p1, taxable_amount = :p2, line_total = :p3 WHERE id = :id',
        ['p1' => '2777.65', 'p2' => '2777.65', 'p3' => '2777.65', 'id' => 'iex10001-0000-0000-0000-000000000001']
    );

    OrderService::recalculateTotals(EX_ORDER_A);

    $order = Database::selectOne('SELECT total_amount, round_off FROM orders WHERE id = :id', ['id' => EX_ORDER_A]);
    assertSame('2777.65', (string) $order['total_amount'], 'recalculateTotals must preserve the exact decimal total after a rate-approval-style edit');
    assertSame('0.00', (string) $order['round_off'], 'recalculateTotals must never reintroduce a nonzero round_off');
});

// =======================================================================
// ReportController / OrderExportController against the new fixture.
// =======================================================================

const EX_EXPECT_RETAILER_1 = 2990.70; // 2490.40 (order A) + 500.30 (order C)
const EX_EXPECT_RETAILER_2 = 1000.60; // order B
const EX_EXPECT_OVERALL = 3991.30;    // 2490.40 + 1000.60 + 500.30
const EX_EXPECT_PRODUCT_A = 2790.40;  // 2490.40 (order A) + 300.00 (order C)
const EX_EXPECT_PRODUCT_B = 1200.90;  // 1000.60 (order B) + 200.30 (order C)

check('7/8. Sales Reports / Order Summary revenue is the exact final total, no gap left', function () {
    seedExactTotal();
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    assertSame(EX_EXPECT_OVERALL, round($report['totals']['revenue'], 2), 'overall revenue must be the exact sum of order totals');
});

check('9. Retailer total correct under the new rule', function () {
    seedExactTotal();
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    $r1 = findRow($report, RETAILER_1);
    $r2 = findRow($report, RETAILER_2);
    assertSame(EX_EXPECT_RETAILER_1, $r1['revenue'], 'retailer1 revenue must be the exact order-level sum');
    assertSame(EX_EXPECT_RETAILER_2, $r2['revenue'], 'retailer2 revenue must be the exact order-level sum');
});

check('10. Salesperson total correct under the new rule', function () {
    seedExactTotal();
    setAdmin();
    $report = runReport(['dimension' => 'salesExecutive', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    $se1 = findRow($report, SE_1);
    $se2 = findRow($report, SE_2);
    assertSame(EX_EXPECT_RETAILER_1, $se1['revenue'], 'SE1 revenue must be the exact order-level sum');
    assertSame(EX_EXPECT_RETAILER_2, $se2['revenue'], 'SE2 revenue must be the exact order-level sum');
});

check('13. Product value unchanged (still item-level, still exact)', function () {
    seedExactTotal();
    setAdmin();
    $report = runReport(['dimension' => 'product', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    $a = findRow($report, EX_PRODUCT_A);
    $b = findRow($report, EX_PRODUCT_B);
    assertSame(EX_EXPECT_PRODUCT_A, $a['revenue'], 'product A revenue');
    assertSame(EX_EXPECT_PRODUCT_B, $b['revenue'], 'product B revenue');
});

check('14. Category value unchanged (still item-level, still exact)', function () {
    seedExactTotal();
    setAdmin();
    $report = runReport(['dimension' => 'category', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    assertSame(EX_EXPECT_PRODUCT_A, findRow($report, EX_CATEGORY_A)['revenue'], 'category A revenue');
    assertSame(EX_EXPECT_PRODUCT_B, findRow($report, EX_CATEGORY_B)['revenue'], 'category B revenue');
});

check('15. Brand value unchanged (still item-level, still exact)', function () {
    seedExactTotal();
    setAdmin();
    $report = runReport(['dimension' => 'brand', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    assertSame(EX_EXPECT_PRODUCT_A, findRow($report, EX_BRAND_A)['revenue'], 'brand A revenue');
    assertSame(EX_EXPECT_PRODUCT_B, findRow($report, EX_BRAND_B)['revenue'], 'brand B revenue');
});

check('CRITICAL: order-level and item-level totals now match EXACTLY (no more round_off gap)', function () {
    seedExactTotal();
    setAdmin();
    $retailerReport = runReport(['dimension' => 'retailer', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    $productReport = runReport(['dimension' => 'product', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    assertSame(EX_EXPECT_OVERALL, round($retailerReport['totals']['revenue'], 2), 'order-level overall');
    assertSame(EX_EXPECT_OVERALL, round($productReport['totals']['revenue'], 2), 'item-level overall');
    assertSame(round($retailerReport['totals']['revenue'], 2), round($productReport['totals']['revenue'], 2), 'the two must be identical now that round_off is always 0.00 for new orders');
});

check('11/12. Excel Orders total and Salesperson Summary total are exact, and reconcile with Sales Reports', function () {
    seedExactTotal();
    setAdmin();

    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    $kpiRevenue = round($report['totals']['revenue'], 2);

    $export = buildExport(['from' => '2026-09-10', 'to' => '2026-09-10']);
    $ordersSheet = $export['spreadsheet']->getSheetByName('Orders');
    $rows = sheetToArray($ordersSheet, 4);
    $totalRow = end($rows);
    $excelOrdersTotal = round((float) $totalRow[5], 2);

    assertSame($kpiRevenue, $excelOrdersTotal, 'Sales Reports revenue must exactly equal the Excel Orders sheet total');
    assertSame(EX_EXPECT_OVERALL, $excelOrdersTotal, 'both must equal the known fixture total of 3991.30');

    $spSheet = $export['spreadsheet']->getSheetByName('Salesperson Summary');
    $spRows = sheetToArray($spSheet, 2);
    $spTotal = 0.0;
    foreach ($spRows as $row) {
        $spTotal += (float) $row[3];
    }
    assertSame(EX_EXPECT_OVERALL, round($spTotal, 2), 'Salesperson Summary total sales must reconcile to the same exact grand total');
});

// =======================================================================
// PDF / Challan — source-contract assertions (mPDF not installed locally;
// see file docblock).
// =======================================================================

check('16/17. DocumentBuilder still guards the "Round off" row on round_off !== 0, and prints the exact total verbatim', function () {
    // As of the invoice-snapshot-safety fix (see test_invoice_snapshot_safety.php
    // for the full contract), the Tax Invoice reads its financial totals —
    // including round_off and total_amount — from $invoice (the frozen
    // snapshot), not $order. The Approved Bill has no frozen document to
    // protect and still reads $order directly. Both still mean: a 0.00
    // round_off makes the row disappear on its own, and the grand total is
    // printed verbatim with no separate rounding applied at render time —
    // this check only reconfirms the Approved Bill half; the Tax Invoice
    // half is covered in full by test_invoice_snapshot_safety.php.
    $src = file_get_contents(__DIR__ . '/src/Domain/DocumentBuilder.php');

    if (!str_contains($src, "Money::compare((string) \$invoice['round_off'], '0') !== 0")) {
        throw new \RuntimeException('the Round off row\'s guard condition must still be present, now against the frozen $invoice snapshot');
    }
    if (!str_contains($src, "\$pdf->money((string) \$order['total_amount'])\n        );")) {
        throw new \RuntimeException('the Approved Bill (purchaseOrder) grand total must still read order.total_amount verbatim');
    }
});

check('18. Delivery Challan remains non-financial and untouched (no round/total references)', function () {
    $src = file_get_contents(__DIR__ . '/src/Domain/DocumentBuilder.php');
    $start = strpos($src, 'function deliveryChallan');
    if ($start === false) throw new \RuntimeException('deliveryChallan() not found');
    $body = substr($src, $start, 3000);
    if (stripos($body, 'round_off') !== false || stripos($body, 'total_amount') !== false) {
        throw new \RuntimeException('deliveryChallan() must remain non-financial — no round_off or total_amount reference');
    }
});

// =======================================================================
// Unchanged behaviour: tenant isolation, status filters, CSV, XLSX.
// =======================================================================

check('19. Tenant isolation unchanged', function () {
    seedExactTotal();
    setAdmin();
    $report = runReport(['dimension' => 'retailer', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    assertSame(EX_EXPECT_OVERALL, round($report['totals']['revenue'], 2), 'Tenant B\'s 88888.00 must not leak into Tenant A\'s total');
    if (findRow($report, RETAILER_B) !== null) {
        throw new \RuntimeException('Tenant B retailer must never appear for a Tenant A caller');
    }
});

check('20. Status filters unchanged: default excludes PENDING, explicit status includes it', function () {
    seedExactTotal();
    setAdmin();
    $default = runReport(['dimension' => 'retailer', 'from' => '2026-09-10', 'to' => '2026-09-10']);
    assertSame(EX_EXPECT_OVERALL, round($default['totals']['revenue'], 2), 'default FULFILLED scope must exclude the PENDING order');

    $pending = runReport(['dimension' => 'retailer', 'from' => '2026-09-10', 'to' => '2026-09-10', 'status' => 'PENDING']);
    assertSame(9999.00, $pending['totals']['revenue'], 'explicit status=PENDING must surface the pending order\'s exact total');
});

check('21. CSV export contract unchanged (still 9 columns) and revenue values are exact', function () {
    seedExactTotal();

    $php = PHP_BINARY !== '' ? PHP_BINARY : 'php';
    $script = escapeshellarg(__DIR__ . '/test_roundoff_reversal_csv_subprocess.php');
    $output = shell_exec("$php -d display_errors=stderr $script 2>/dev/null");

    if ($output === null || $output === '') {
        throw new \RuntimeException('CSV subprocess produced no output');
    }

    $csv = str_starts_with($output, "\xEF\xBB\xBF") ? substr($output, 3) : $output;
    $lines = array_values(array_filter(preg_split('/\r\n|\n/', trim($csv))));
    $header = str_getcsv($lines[0], ',', '"', '\\');
    assertSame(9, count($header), 'CSV header must still have exactly 9 columns');

    $byName = [];
    foreach (array_slice($lines, 1) as $line) {
        $fields = str_getcsv($line, ',', '"', '\\');
        $byName[$fields[0]] = (float) $fields[8];
    }
    assertSame(EX_EXPECT_RETAILER_1, $byName['Shop One'] ?? null, 'CSV revenue for Shop One must be the exact order-level total');
    assertSame(EX_EXPECT_RETAILER_2, $byName['Shop Two'] ?? null, 'CSV revenue for Shop Two must be the exact order-level total');
});

check('22. Generated XLSX still opens (real save + re-open, not just an in-memory object)', function () {
    seedExactTotal();
    setAdmin();
    $export = buildExport(['from' => '2026-09-10', 'to' => '2026-09-10']);

    $tmp = sys_get_temp_dir() . '/test_roundoff_reversal_' . uniqid() . '.xlsx';
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($export['spreadsheet']);
    $writer->save($tmp);

    if (!is_file($tmp) || filesize($tmp) < 1000) {
        @unlink($tmp);
        throw new \RuntimeException('saved XLSX file missing or implausibly small');
    }

    $reopened = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
    if ($reopened->getSheetByName('Orders') === null) {
        @unlink($tmp);
        throw new \RuntimeException('re-opened workbook is missing the Orders sheet');
    }
    @unlink($tmp);
});

echo "\n$pass passed, $fail failed\n";
if ($fail > 0) exit(1);
