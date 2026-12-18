<?php declare(strict_types=1);

namespace App\Http\Controllers;

// The rest of this API deliberately has no Composer dependency (see
// autoload.php's own docblock) — this require is scoped to this one file,
// loaded only when this specific export endpoint is actually hit, so no
// other request pays for it and the app's hand-rolled autoloader is
// untouched.
require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\OrderFilter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The detailed Order Summary Excel export.
 *
 * One order per row, one column per product actually present in the
 * filtered set (never every active product — see PRODUCT_COLUMN_SCOPE in
 * the audit), plus Salesperson Summary and Product Summary sheets built
 * from the same filtered set. Every WHERE clause here comes from
 * OrderFilter::build() — the same tenant/status/date/role/entity logic
 * ReportController::run() uses — so this and Order Summary can never
 * quietly define "a sale" differently.
 *
 * No payment columns: payments has zero rows in production and
 * orders.payment_status/paid_amount are never written by any code path
 * (confirmed during the audit). Showing them would mean showing "UNPAID"/
 * "0.00" on every row regardless of reality — worse than not showing them.
 */
final class OrderExportController
{
    /** A defensive ceiling, not a limit anyone should ever hit at current scale — see the audit's Part 15. */
    private const MAX_ORDERS = 5000;

    /** This export only ever needs three of ReportController's seven possible entity filters — see OrderFilter's docblock on why a caller must not claim columns it hasn't joined. */
    private const ENTITY_COLUMNS = [
        'retailerId' => 'o.retailer_id',
        'salesExecutiveId' => 'o.sales_executive_id',
        'routeId' => 'rt.id',
    ];

    private const JOINS = '
               FROM orders o
               JOIN retailers r  ON r.id = o.retailer_id
               LEFT JOIN routes rt ON rt.id = r.route_id
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users su ON su.id = se.user_id
               LEFT JOIN invoices i ON i.order_id = o.id';

    private const ITEM_JOINS = '
               FROM order_items oi
               JOIN orders o     ON o.id = oi.order_id
               JOIN retailers r  ON r.id = o.retailer_id
               LEFT JOIN routes rt ON rt.id = r.route_id
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users su ON su.id = se.user_id';

    public function export(Request $request): never
    {
        ['spreadsheet' => $spreadsheet, 'filename' => $filename] = $this->buildWorkbook($request);

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        // Streamed straight to the response — no temp file on disk, so
        // nothing to clean up on either the success or the error path.
        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    /**
     * The entire query/validation/workbook-assembly pipeline, with no HTTP
     * output or exit() — split out from export() precisely so this can be
     * called directly (e.g. via Reflection) in a test process without that
     * test process dying, the same reason ReportController::run() is
     * private and separate from sales()/exportCsv().
     *
     * @return array{spreadsheet: Spreadsheet, filename: string, orderCount: int}
     */
    private function buildWorkbook(Request $request): array
    {
        $filter = OrderFilter::build($request, self::ENTITY_COLUMNS);
        $where = implode(' AND ', $filter['where']);
        $params = $filter['params'];

        /*
         * Rejected outright, never truncated. A silently-cut Excel looks
         * complete and would misrepresent the business — the admin has to
         * narrow the range instead, same principle as ListQuery's own
         * perPage cap elsewhere in this codebase.
         */
        $orderCount = (int) Database::scalar('SELECT COUNT(*)' . self::JOINS . " WHERE $where", $params);

        if ($orderCount > self::MAX_ORDERS) {
            throw HttpException::businessRule(
                'to',
                sprintf(
                    'This range has %s orders, above the %s-order export limit. Narrow the date range and try again.',
                    number_format($orderCount),
                    number_format(self::MAX_ORDERS)
                )
            );
        }

        $orders = Database::select(
            "SELECT o.id, o.order_number, o.order_date, o.total_amount,
                    DATE_FORMAT(CONVERT_TZ(o.order_date, '+00:00', '+05:30'), '%Y-%m') AS order_month,
                    DATE_FORMAT(CONVERT_TZ(o.order_date, '+00:00', '+05:30'), '%Y-%m-%d %H:%i:%s') AS order_date_business,
                    COALESCE(rt.name, 'Unassigned') AS beat_name,
                    r.shop_name, r.code AS retailer_code,
                    se.employee_code, su.name AS executive_name,
                    i.invoice_number" . self::JOINS . "
              WHERE $where
              ORDER BY o.order_date ASC, o.order_number ASC",
            $params
        );

        /*
         * One query serves three purposes: the order×product matrix cells,
         * the distinct product-column identity, and — re-aggregated in PHP
         * below, since it is already fully filtered and non-lossy — the
         * Product Summary sheet. A defensive SUM+GROUP BY, not a bare
         * SELECT: OrderService already refuses a duplicate product line
         * within one order, but this does not trust that from the read side.
         *
         * order_date/order_number are functionally dependent on order_id (an
         * order has exactly one of each), so adding them to SELECT/GROUP BY
         * changes nothing about which rows exist or how they aggregate — it
         * only makes them available for the deterministic "most recent
         * snapshot wins" name/SKU selection in buildProductData() below.
         */
        $itemRows = Database::select(
            'SELECT oi.order_id, oi.product_id, oi.product_name, oi.sku, oi.unit_code,
                    o.order_date, o.order_number,
                    SUM(oi.quantity) AS quantity,
                    SUM(oi.line_total) AS line_total' . self::ITEM_JOINS . "
              WHERE $where
              GROUP BY oi.order_id, oi.product_id, oi.product_name, oi.sku, oi.unit_code,
                       o.order_date, o.order_number",
            $params
        );

        /*
         * Final order-level value, per the approved round-off consistency
         * rule: orders.total_amount already includes round_off (subtotal +
         * tax, rounded to the nearest rupee), so this is the same "final
         * payable" figure the Orders sheet's Total Amount column uses.
         *
         * Deliberately self::JOINS (orders/retailers/routes/sales_executives/
         * users — no order_items), not self::ITEM_JOINS: summing
         * orders.total_amount through an order_items join would multiply
         * each order's total by its own line count. COUNT(DISTINCT o.id) is
         * unaffected either way, but is kept here rather than switched to a
         * plain COUNT(*) so this stays correct even if a future join ever
         * reintroduces item-level fan-out.
         */
        $salespersonRows = Database::select(
            "SELECT COALESCE(se.id, '__unassigned__') AS grp_key,
                    COALESCE(su.name, 'Unassigned') AS name,
                    se.employee_code,
                    COUNT(DISTINCT o.id) AS orders,
                    SUM(o.total_amount) AS revenue" . self::JOINS . "
              WHERE $where
              GROUP BY grp_key, name, se.employee_code
              ORDER BY name ASC",
            $params
        );

        $salespersonUom = Database::select(
            "SELECT COALESCE(se.id, '__unassigned__') AS grp_key,
                    COALESCE(NULLIF(oi.unit_code, ''), '—') AS unit_code,
                    SUM(oi.quantity) AS quantity" . self::ITEM_JOINS . "
              WHERE $where
              GROUP BY grp_key, unit_code",
            $params
        );

        [$productColumns, $matrixByOrder, $productSummary] = self::buildProductData($itemRows);
        $salespersonSummary = self::buildSalespersonSummary($salespersonRows, $salespersonUom);

        $spreadsheet = new Spreadsheet();
        self::buildOrdersSheet($spreadsheet, $orders, $productColumns, $matrixByOrder, $filter['from'], $filter['to']);
        self::buildSalespersonSheet($spreadsheet, $salespersonSummary);
        self::buildProductSheet($spreadsheet, $productSummary);
        $spreadsheet->setActiveSheetIndex(0);

        $filename = sprintf(
            'Order-Summary-%s-to-%s.xlsx',
            date('Y-m-d', strtotime($filter['from'])),
            date('Y-m-d', strtotime($filter['to']))
        );

        return ['spreadsheet' => $spreadsheet, 'filename' => $filename, 'orderCount' => $orderCount];
    }

    // -----------------------------------------------------------------

    /**
     * Column/summary-row identity is product_id + unit_code, never
     * product_id alone.
     *
     * A product's unit_code is a per-line historical snapshot (order_items),
     * not a fixed attribute — if the product master's unit was ever changed,
     * two orders for the "same" product can legitimately carry different
     * unit_code values. Keying by product_id alone would silently sum a KG
     * quantity and a PCS quantity into one cell, exactly the kind of
     * mixed-unit total the business goal explicitly forbids. Keying by
     * product_id + unit_code instead means that history produces two
     * columns — "Rice Bag (KG)" and "Rice Bag (PCS)" — each internally
     * homogeneous, rather than one column silently wrong or the whole
     * export being rejected over data that is legitimate, just mixed.
     *
     * @param list<array<string,mixed>> $itemRows
     * @return array{0: list<array{key:string,productId:string,name:string,unitCode:string}>, 1: array<string,array<string,array{quantity:float,lineTotal:float}>>, 2: list<array<string,mixed>>}
     */
    private static function buildProductData(array $itemRows): array
    {
        /*
         * Display name/SKU determinism: the most recent historical snapshot
         * *within the filtered set* wins, ordered by order_date then
         * order_number (both ascending here — the loop below overwrites
         * $productMeta on every matching row, so processing oldest-to-newest
         * means the last write, and therefore the value that survives, is
         * always the newest one). This is the exact rule PART "PRODUCT NAME
         * / SKU DETERMINISM" asks for, just achieved via ascending-sort +
         * last-write-wins rather than a descending sort + first-write-wins —
         * the result is identical either way, and last-write-wins reads
         * more directly as "each new fact overwrites the old one".
         *
         * Never the live products table — only what these orders' own
         * order_items rows actually recorded at the time.
         */
        usort($itemRows, static function (array $a, array $b): int {
            $dateCompare = strcmp((string) $a['order_date'], (string) $b['order_date']);
            if ($dateCompare !== 0) {
                return $dateCompare;
            }
            return strcmp((string) $a['order_number'], (string) $b['order_number']);
        });

        $productMeta = [];      // key => ['productId','unitCode','name','sku']
        $matrixByOrder = [];    // order_id => [key => ['quantity','lineTotal']]
        $summaryByKey = [];     // key => ['orders' => set, 'quantity' => float, 'value' => float]

        foreach ($itemRows as $row) {
            $productId = (string) $row['product_id'];
            $unitCode = (string) $row['unit_code'];
            $key = $productId . '|' . $unitCode;
            $quantity = (float) $row['quantity'];
            $lineTotal = (float) $row['line_total'];

            $productMeta[$key] = [
                'productId' => $productId,
                'unitCode' => $unitCode,
                'name' => (string) $row['product_name'],
                'sku' => (string) $row['sku'],
            ];

            $matrixByOrder[(string) $row['order_id']][$key] = [
                'quantity' => $quantity,
                'lineTotal' => $lineTotal,
            ];

            if (!isset($summaryByKey[$key])) {
                $summaryByKey[$key] = ['orders' => [], 'quantity' => 0.0, 'value' => 0.0];
            }
            $summaryByKey[$key]['orders'][(string) $row['order_id']] = true;
            $summaryByKey[$key]['quantity'] += $quantity;
            $summaryByKey[$key]['value'] += $lineTotal;
        }

        $productColumns = [];
        foreach ($productMeta as $key => $meta) {
            $productColumns[] = ['key' => $key, 'productId' => $meta['productId'], 'name' => $meta['name'], 'unitCode' => $meta['unitCode']];
        }
        // Alphabetical by product name (PRODUCT_COLUMN_ORDER), unit_code as
        // the tiebreaker so "Rice Bag (KG)"/"Rice Bag (PCS)" sort predictably
        // relative to each other rather than by insertion order.
        usort($productColumns, static function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name']) ?: strcasecmp($a['unitCode'], $b['unitCode']);
        });

        $productSummary = [];
        foreach ($summaryByKey as $key => $agg) {
            $meta = $productMeta[$key];
            $productSummary[] = [
                'productId' => $meta['productId'],
                'name' => $meta['name'],
                'sku' => $meta['sku'],
                'unitCode' => $meta['unitCode'],
                'orders' => count($agg['orders']),
                'quantity' => $agg['quantity'],
                'value' => $agg['value'],
            ];
        }
        usort($productSummary, static function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name']) ?: strcasecmp($a['unitCode'], $b['unitCode']);
        });

        return [$productColumns, $matrixByOrder, $productSummary];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<array<string,mixed>> $uomRows
     * @return list<array<string,mixed>>
     */
    private static function buildSalespersonSummary(array $rows, array $uomRows): array
    {
        $uomByKey = [];
        foreach ($uomRows as $row) {
            $uomByKey[(string) $row['grp_key']][(string) $row['unit_code']] = (float) $row['quantity'];
        }

        $summary = [];
        foreach ($rows as $row) {
            $key = (string) $row['grp_key'];
            $summary[] = [
                'name' => (string) $row['name'],
                'employeeCode' => $row['employee_code'],
                'orders' => (int) $row['orders'],
                'revenue' => (float) $row['revenue'],
                'byUnitCode' => $uomByKey[$key] ?? [],
            ];
        }

        return $summary;
    }

    // -----------------------------------------------------------------
    // Workbook assembly
    // -----------------------------------------------------------------

    private const HEADER_FILL = 'D9E2F3';
    private const TOTALS_FILL = 'F2F2F2';

    /**
     * @param list<array<string,mixed>> $orders
     * @param list<array{key:string,productId:string,name:string,unitCode:string}> $productColumns
     * @param array<string,array<string,array{quantity:float,lineTotal:float}>> $matrixByOrder
     */
    private static function buildOrdersSheet(
        Spreadsheet $spreadsheet,
        array $orders,
        array $productColumns,
        array $matrixByOrder,
        string $from,
        string $to
    ): void {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Orders');

        // Month and Beat sit with the identifying columns, ahead of the numbers. Total Amount is therefore
        // column H now (it was F); every formula/format below is derived from $amountCol, not hard-coded.
        $fixedHeaders = ['Date', 'Order No', 'Invoice No', 'Salesperson', 'Retailer / Shop Name', 'Month', 'Beat', 'Total Amount'];
        $amountCol = count($fixedHeaders); // 1-indexed
        $amountLetter = Coordinate::stringFromColumnIndex($amountCol);
        $firstProductCol = count($fixedHeaders) + 1; // 1-indexed column number where products start
        $lastCol = count($fixedHeaders) + count($productColumns);

        // Title + date range, above the header row.
        $sheet->setCellValue('A1', 'Order Summary — Detailed Export');
        $sheet->mergeCells([1, 1, max($amountCol, $lastCol), 1]);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $sheet->setCellValue('A2', 'Date range: ' . $from . ' to ' . $to . '   |   Orders: ' . count($orders));
        $sheet->mergeCells([1, 2, max($amountCol, $lastCol), 2]);
        $sheet->getStyle('A2')->getFont()->setItalic(true);

        $headerRow = 4;
        $col = 1;
        foreach ($fixedHeaders as $header) {
            $sheet->setCellValue([$col, $headerRow], $header);
            $col++;
        }
        foreach ($productColumns as $product) {
            $label = $product['name'] . ' (' . $product['unitCode'] . ')';
            $sheet->setCellValue([$col, $headerRow], $label);
            $col++;
        }

        $headerRange = Coordinate::stringFromColumnIndex(1) . $headerRow . ':' . Coordinate::stringFromColumnIndex($lastCol) . $headerRow;
        $sheet->getStyle($headerRange)->getFont()->setBold(true);
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);
        $sheet->getStyle($headerRange)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension($headerRow)->setRowHeight(30);

        $rowIndex = $headerRow + 1;
        foreach ($orders as $order) {
            $orderId = (string) $order['id'];
            // order_date is stored in UTC; the sheet shows the India time the order was placed (2026-12-18 bug check).
            $sheet->setCellValue([1, $rowIndex], (string) $order['order_date_business']);
            $sheet->setCellValue([2, $rowIndex], (string) $order['order_number']);
            $sheet->setCellValue([3, $rowIndex], $order['invoice_number'] !== null ? (string) $order['invoice_number'] : '');
            $sheet->setCellValue([4, $rowIndex], $order['executive_name'] !== null ? (string) $order['executive_name'] : '');
            $sheet->setCellValue([5, $rowIndex], (string) $order['shop_name']);
            // Month: a real date (1st of the month) shown as "Nov 2026", so it filters/sorts chronologically.
            $monthDate = \DateTimeImmutable::createFromFormat('!Y-m', (string) $order['order_month']);
            if ($monthDate !== false) {
                $sheet->setCellValue([6, $rowIndex], \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($monthDate));
                $sheet->getStyle([6, $rowIndex, 6, $rowIndex])->getNumberFormat()->setFormatCode('mmm yyyy');
                $sheet->getStyle([6, $rowIndex, 6, $rowIndex])->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            }
            $sheet->setCellValueExplicit([7, $rowIndex], (string) $order['beat_name'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue([$amountCol, $rowIndex], (float) $order['total_amount']);

            $col = $firstProductCol;
            foreach ($productColumns as $product) {
                $cell = $matrixByOrder[$orderId][$product['key']] ?? null;
                // Blank, never "0" and never the string "-": a product this
                // order didn't contain is an empty cell, not a zero fact.
                if ($cell !== null && $cell['quantity'] != 0.0) {
                    $sheet->setCellValue([$col, $rowIndex], $cell['quantity']);
                }
                $col++;
            }

            $rowIndex++;
        }

        $lastDataRow = $rowIndex - 1;
        $totalsRow = $rowIndex;

        $sheet->setCellValue([1, $totalsRow], 'TOTAL');
        $sheet->setCellValue([2, $totalsRow], count($orders) . ' orders');
        if ($lastDataRow >= $headerRow + 1) {
            $sheet->setCellValue([$amountCol, $totalsRow], sprintf('=SUM(%s%d:%s%d)', $amountLetter, $headerRow + 1, $amountLetter, $lastDataRow));
            $col = $firstProductCol;
            foreach ($productColumns as $product) {
                $letter = Coordinate::stringFromColumnIndex($col);
                $sheet->setCellValue([$col, $totalsRow], sprintf('=SUM(%s%d:%s%d)', $letter, $headerRow + 1, $letter, $lastDataRow));
                $col++;
            }
        }

        $totalsRange = Coordinate::stringFromColumnIndex(1) . $totalsRow . ':' . Coordinate::stringFromColumnIndex($lastCol) . $totalsRow;
        $sheet->getStyle($totalsRange)->getFont()->setBold(true);
        $sheet->getStyle($totalsRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::TOTALS_FILL);
        $sheet->getStyle($totalsRange)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);

        // Currency / numeric formatting.
        if ($lastDataRow >= $headerRow + 1) {
            $sheet->getStyle($amountLetter . ($headerRow + 1) . ':' . $amountLetter . $totalsRow)
                ->getNumberFormat()->setFormatCode('#,##0.00');
            $col = $firstProductCol;
            foreach ($productColumns as $_product) {
                $letter = Coordinate::stringFromColumnIndex($col);
                $sheet->getStyle($letter . ($headerRow + 1) . ':' . $letter . $totalsRow)
                    ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER);
                $col++;
            }
        }

        // Column widths.
        $sheet->getColumnDimension('A')->setWidth(12);
        $sheet->getColumnDimension('B')->setWidth(18);
        $sheet->getColumnDimension('C')->setWidth(18);
        $sheet->getColumnDimension('D')->setWidth(18);
        $sheet->getColumnDimension('E')->setWidth(24);
        $sheet->getColumnDimension('F')->setWidth(12);
        $sheet->getColumnDimension('G')->setWidth(20);
        $sheet->getColumnDimension($amountLetter)->setWidth(14);
        for ($col = $firstProductCol; $col <= $lastCol; $col++) {
            $sheet->getColumnDimensionByColumn($col)->setWidth(11);
        }

        // Freeze both the header rows and the fixed identity columns —
        // scrolling right to the last product column never loses sight of
        // Date/Order No/etc., and scrolling down never loses the header.
        $sheet->freezePane(Coordinate::stringFromColumnIndex($firstProductCol) . ($headerRow + 1));

        if ($lastDataRow >= $headerRow) {
            $sheet->setAutoFilter($headerRange);
        }
    }

    /** @param list<array<string,mixed>> $rows */
    private static function buildSalespersonSheet(Spreadsheet $spreadsheet, array $rows): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Salesperson Summary');

        // Every unit code appearing anywhere, so every row's columns line up.
        $unitCodes = [];
        foreach ($rows as $row) {
            foreach (array_keys($row['byUnitCode']) as $unitCode) {
                $unitCodes[$unitCode] = true;
            }
        }
        $unitCodes = array_keys($unitCodes);
        sort($unitCodes);

        $headers = ['Salesperson', 'Employee Code', 'Order Count', 'Total Sales', ...$unitCodes];
        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, 1], $header);
        }
        $lastCol = count($headers);
        $headerRange = 'A1:' . Coordinate::stringFromColumnIndex($lastCol) . '1';
        $sheet->getStyle($headerRange)->getFont()->setBold(true);
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);

        $rowIndex = 2;
        foreach ($rows as $row) {
            $sheet->setCellValue([1, $rowIndex], $row['name']);
            $sheet->setCellValue([2, $rowIndex], $row['employeeCode'] !== null ? (string) $row['employeeCode'] : '');
            $sheet->setCellValue([3, $rowIndex], $row['orders']);
            $sheet->setCellValue([4, $rowIndex], $row['revenue']);
            foreach ($unitCodes as $i => $unitCode) {
                $qty = $row['byUnitCode'][$unitCode] ?? null;
                if ($qty !== null && $qty != 0.0) {
                    $sheet->setCellValue([5 + $i, $rowIndex], $qty);
                }
            }
            $rowIndex++;
        }

        if ($rowIndex > 2) {
            $sheet->getStyle('D2:D' . ($rowIndex - 1))->getNumberFormat()->setFormatCode('#,##0.00');
            for ($i = 0; $i < count($unitCodes); $i++) {
                $letter = Coordinate::stringFromColumnIndex(5 + $i);
                $sheet->getStyle($letter . '2:' . $letter . ($rowIndex - 1))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER);
            }
            $sheet->setAutoFilter($headerRange);
        }

        $sheet->getColumnDimension('A')->setWidth(22);
        $sheet->getColumnDimension('B')->setWidth(16);
        $sheet->getColumnDimension('C')->setWidth(12);
        $sheet->getColumnDimension('D')->setWidth(14);
        $sheet->freezePane('A2');
    }

    /** @param list<array<string,mixed>> $rows */
    private static function buildProductSheet(Spreadsheet $spreadsheet, array $rows): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Product Summary');

        $headers = ['Product', 'SKU', 'Unit', 'Order Count', 'Total Quantity', 'Total Value'];
        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, 1], $header);
        }
        $headerRange = 'A1:F1';
        $sheet->getStyle($headerRange)->getFont()->setBold(true);
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);

        $rowIndex = 2;
        foreach ($rows as $row) {
            $sheet->setCellValue([1, $rowIndex], $row['name']);
            $sheet->setCellValue([2, $rowIndex], $row['sku']);
            $sheet->setCellValue([3, $rowIndex], $row['unitCode']);
            $sheet->setCellValue([4, $rowIndex], $row['orders']);
            $sheet->setCellValue([5, $rowIndex], $row['quantity']);
            $sheet->setCellValue([6, $rowIndex], $row['value']);
            $rowIndex++;
        }

        if ($rowIndex > 2) {
            $sheet->getStyle('E2:E' . ($rowIndex - 1))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER);
            $sheet->getStyle('F2:F' . ($rowIndex - 1))->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->setAutoFilter($headerRange);
        }

        $sheet->getColumnDimension('A')->setWidth(24);
        $sheet->getColumnDimension('B')->setWidth(16);
        $sheet->getColumnDimension('C')->setWidth(10);
        $sheet->getColumnDimension('D')->setWidth(12);
        $sheet->getColumnDimension('E')->setWidth(14);
        $sheet->getColumnDimension('F')->setWidth(14);
        $sheet->freezePane('A2');
    }
}
