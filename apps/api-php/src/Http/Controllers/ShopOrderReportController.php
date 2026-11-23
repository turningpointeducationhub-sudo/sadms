<?php declare(strict_types=1);

namespace App\Http\Controllers;

// Scoped exactly like OrderExportController's own require — loaded only when this report is hit.
require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Domain\ShopOrderReportService as Report;
use App\Support\Clock;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * P29 — Shop-wise Order Report: shop search, the on-screen report and its two Excel downloads (Summary; Complete
 * Details = Summary + Orders + Order Items). SUPER_ADMIN only (routes.php AND every handler). Read-only: every
 * figure comes from ShopOrderReportService, the same code for screen and files; nothing is written anywhere.
 */
final class ShopOrderReportController
{
    private const MONEY = '#,##0.00';
    private const QTY = '#,##0.000';
    private const DATETIME = 'dd-mm-yyyy hh:mm';

    public function shops(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $search = $request->query('search');
        $shopId = $request->query('shopId');
        $page = $request->query('page');

        // P29a: with ?page= the selector gets one alphabetical page of ALL the company's shops plus the total. Without it,
        // the earlier contract (an array: up to 20 matches, or the one shop for ?shopId=) is kept for the P29 screen.
        if (is_string($page) && $page !== '' && !(is_string($shopId) && $shopId !== '')) {
            if (!ctype_digit($page)) {
                throw \App\Core\HttpException::validation(['page' => ['Invalid page.']]);
            }
            $perPage = $request->query('perPage');
            Response::json(Report::shopsPage(is_string($search) ? $search : '', (int) $page, is_string($perPage) && ctype_digit($perPage) ? (int) $perPage : 50));
        }

        Response::json(Report::searchShops(is_string($search) ? $search : '', 20, is_string($shopId) && $shopId !== '' ? $shopId : null));
    }

    public function report(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $f = Report::resolveFilter($request->queryAll());
        $page = (int) ($request->query('page') ?? 1);
        $perPage = (int) ($request->query('perPage') ?? 25);

        Response::json([
            'filter' => self::filterOut($f),
            'definitions' => ['dateBasis' => Report::DATE_BASIS, 'valueBasis' => Report::VALUE_BASIS],
            'summary' => Report::summary($f),
            'orders' => Report::ordersPage($f, $page, $perPage),
            'fileNames' => Report::fileNames($f),
            'generatedAt' => Clock::utc(),
            'businessTimezone' => Clock::BUSINESS_TZ,
        ]);
    }

    public function summaryExport(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $f = Report::resolveFilter($request->queryAll());

        self::send(self::buildSummaryWorkbook($f), Report::fileNames($f)['summary']);
    }

    public function detailsExport(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $f = Report::resolveFilter($request->queryAll());
        Report::guardExportSize($f);

        self::send(self::buildDetailsWorkbook($f), Report::fileNames($f)['details']);
    }

    // ------------------------------------------------------------------ workbooks

    public static function buildSummaryWorkbook(array $f): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        self::summarySheet($spreadsheet->getActiveSheet(), $f, Report::summary($f), false);

        return $spreadsheet;
    }

    public static function buildDetailsWorkbook(array $f): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        self::summarySheet($spreadsheet->getActiveSheet(), $f, Report::summary($f), true);

        $orders = $spreadsheet->createSheet();
        $orders->setTitle('Orders');
        $orderHeaders = ['Order No.', 'Order Date (IST)', 'Shop Name', 'Shop Code', 'Salesperson', 'Employee Code',
            'Placed Via', 'Status', 'Lines', 'Subtotal (₹)', 'Discount (₹)', 'Taxable (₹)', 'GST + Cess (₹)',
            'Round Off (₹)', 'Order Total (₹)', 'In Order Value?', 'Cancelled At (IST)'];
        self::headerRow($orders, 1, $orderHeaders);
        self::widths($orders, [20, 17, 30, 14, 22, 13, 15, 16, 7, 13, 12, 13, 13, 11, 14, 13, 17]);

        $items = $spreadsheet->createSheet();
        $items->setTitle('Order Items');
        $itemHeaders = ['Order No.', 'Order Date (IST)', 'Order Status', 'Product', 'SKU', 'HSN', 'Unit', 'Quantity',
            'Rate as Ordered (₹)', 'MRP (₹)', 'Discount %', 'Discount (₹)', 'Taxable (₹)', 'GST %', 'GST + Cess (₹)',
            'Line Total (₹)', 'Free Item'];
        self::headerRow($items, 1, $itemHeaders);
        self::widths($items, [20, 17, 16, 34, 18, 10, 7, 11, 14, 11, 10, 12, 13, 8, 13, 14, 9]);

        $shop = $f['shop'];
        $oRow = 2;
        $iRow = 2;
        Report::eachOrderChunk($f, static function (array $chunk) use ($orders, $items, $shop, &$oRow, &$iRow): void {
            foreach ($chunk as $o) {
                $counted = !in_array($o['status'], Report::EXCLUDED_FROM_VALUE, true);
                self::text($orders, 1, $oRow, $o['orderNumber']);
                self::date($orders, 2, $oRow, $o['orderDate']);
                self::text($orders, 3, $oRow, $shop['name']);
                self::text($orders, 4, $oRow, $shop['code']);
                self::text($orders, 5, $oRow, $o['salesperson']['name'] ?? '');
                self::text($orders, 6, $oRow, $o['salesperson']['employeeCode'] ?? '');
                self::text($orders, 7, $oRow, self::sourceName($o['source']));
                self::text($orders, 8, $oRow, Report::statusName($o['status']));
                self::num($orders, 9, $oRow, (string) $o['itemCount'], '0');
                foreach (['subtotal', 'discountAmount', 'taxableAmount', 'taxAmount', 'roundOff', 'totalAmount'] as $i => $key) {
                    self::num($orders, 10 + $i, $oRow, $o[$key], self::MONEY);
                }
                self::text($orders, 16, $oRow, $counted ? 'Yes' : 'No — ' . Report::statusName($o['status']));
                self::date($orders, 17, $oRow, $o['cancelledAt']);
                $oRow++;

                foreach ($o['items'] as $it) {
                    self::text($items, 1, $iRow, $o['orderNumber']);
                    self::date($items, 2, $iRow, $o['orderDate']);
                    self::text($items, 3, $iRow, Report::statusName($o['status']));
                    self::text($items, 4, $iRow, $it['productName']);
                    self::text($items, 5, $iRow, $it['sku']);
                    self::text($items, 6, $iRow, $it['hsnCode'] ?? '');
                    self::text($items, 7, $iRow, $it['unitCode']);
                    self::num($items, 8, $iRow, $it['quantity'], self::QTY);
                    self::num($items, 9, $iRow, $it['rate'], self::MONEY);
                    self::num($items, 10, $iRow, $it['mrp'], self::MONEY);
                    self::num($items, 11, $iRow, $it['discountPercent'], '0.00');
                    self::num($items, 12, $iRow, $it['discountAmount'], self::MONEY);
                    self::num($items, 13, $iRow, $it['taxableAmount'], self::MONEY);
                    self::num($items, 14, $iRow, $it['taxRate'], '0.00');
                    self::num($items, 15, $iRow, $it['taxAmount'], self::MONEY);
                    self::num($items, 16, $iRow, $it['lineTotal'], self::MONEY);
                    self::text($items, 17, $iRow, $it['isFreeItem'] ? 'Yes' : '');
                    $iRow++;
                }
            }
        });

        foreach ([[$orders, $oRow, count($orderHeaders)], [$items, $iRow, count($itemHeaders)]] as [$sheet, $next, $cols]) {
            $sheet->freezePane('A2');
            $last = Coordinate::stringFromColumnIndex($cols);
            if ($next > 2) {
                $sheet->setAutoFilter("A1:$last" . ($next - 1));
            } else {
                self::text($sheet, 1, 2, 'No orders match the selected filters.');
            }
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /** The Summary sheet — identical figures in both downloads, and identical to the screen (same service call). */
    private static function summarySheet(Worksheet $sheet, array $f, array $s, bool $withDetailsNote): void
    {
        $sheet->setTitle('Summary');
        self::widths($sheet, [34, 22, 20, 14]);

        $tenant = Database::selectOne('SELECT name, legal_name FROM tenants WHERE id = :id', ['id' => $f['tenantId']]);
        $company = trim((string) ($tenant['legal_name'] ?? '')) !== '' ? $tenant['legal_name'] : ($tenant['name'] ?? '');

        $r = 1;
        self::text($sheet, 1, $r, (string) $company);
        $sheet->getStyle("A$r")->getFont()->setBold(true)->setSize(14);
        $r++;
        self::text($sheet, 1, $r, 'Shop-wise Order Report — ' . ($withDetailsNote ? 'Complete Details' : 'Summary'));
        $sheet->getStyle("A$r")->getFont()->setBold(true)->setSize(12);
        $r += 2;

        $shop = $f['shop'];
        $shopState = $shop['isDeleted'] ? ' (deleted shop)' : (!$shop['isActive'] ? ' (inactive shop)' : '');
        $generated = Report::toBusinessTime(Clock::utc());
        foreach ([
            ['Shop', $shop['name'] . $shopState],
            ['Shop code', $shop['code']],
            ['Period', Report::periodLabel($f)],
            ['From date (order placed)', (new \DateTimeImmutable($f['from']))->format('d-m-Y')],
            ['To date (order placed, included)', (new \DateTimeImmutable($f['to']))->format('d-m-Y')],
            ['Status filter', Report::statusLabel($f)],
            ['Generated', (new \DateTimeImmutable((string) $generated))->format('d-m-Y H:i') . ' (' . Clock::BUSINESS_TZ . ', IST)'],
        ] as [$label, $value]) {
            self::text($sheet, 1, $r, $label);
            self::text($sheet, 2, $r, (string) $value);
            $sheet->getStyle("A$r")->getFont()->setBold(true);
            $r++;
        }
        $r++;

        self::headerRow($sheet, $r, ['Summary', 'Value']);
        $r++;
        foreach ([
            ['Total orders (all statuses shown)', (string) $s['totalOrders'], '0'],
            ['Orders counted in order value', (string) $s['valuedOrders'], '0'],
            ['Order value — excl. Cancelled & Rejected (₹)', $s['orderValue'], self::MONEY],
            ['Cancelled orders', (string) $s['cancelledOrders'], '0'],
            ['Cancelled order value (₹)', $s['cancelledValue'], self::MONEY],
            ['Rejected orders', (string) $s['rejectedOrders'], '0'],
            ['Rejected order value (₹)', $s['rejectedValue'], self::MONEY],
        ] as [$label, $value, $format]) {
            self::text($sheet, 1, $r, $label);
            self::num($sheet, 2, $r, $value, $format);
            $r++;
        }
        $sheet->getStyle('A' . ($r - 5) . ':B' . ($r - 5))->getFont()->setBold(true);
        $r++;

        self::headerRow($sheet, $r, ['Status', 'Orders', 'Recorded value (₹)', 'In order value?']);
        $r++;
        foreach ($s['byStatus'] as $row) {
            self::text($sheet, 1, $r, Report::statusName($row['status']));
            self::num($sheet, 2, $r, (string) $row['orders'], '0');
            self::num($sheet, 3, $r, $row['value'], self::MONEY);
            self::text($sheet, 4, $r, in_array($row['status'], Report::EXCLUDED_FROM_VALUE, true) ? 'No' : 'Yes');
            $r++;
        }
        $r++;

        self::headerRow($sheet, $r, ['Ordered quantity by unit', 'Quantity', 'Order lines']);
        $r++;
        if ($s['quantityByUnit'] === []) {
            self::text($sheet, 1, $r, 'No order lines');
            $r++;
        }
        foreach ($s['quantityByUnit'] as $u) {
            self::text($sheet, 1, $r, $u['unitCode']);
            self::num($sheet, 2, $r, $u['quantity'], self::QTY);
            self::num($sheet, 3, $r, (string) $u['lines'], '0');
            $r++;
        }
        self::text($sheet, 1, $r, 'Excludes Cancelled and Rejected orders. Each unit is totalled separately; units are never added together.');
        $sheet->getStyle("A$r")->getFont()->setItalic(true);
        $r += 2;

        $notes = [Report::DATE_BASIS, Report::VALUE_BASIS];
        if ($withDetailsNote) {
            $notes[] = 'Orders sheet: one row per order. Order Items sheet: one row per order line, linked by Order No.; it carries no order totals, so nothing is counted twice. Line totals do not include the order-level round-off.';
        }
        if ($s['totalOrders'] === 0) {
            $notes[] = 'No orders match the selected filters.';
        }
        self::text($sheet, 1, $r, 'Notes');
        $sheet->getStyle("A$r")->getFont()->setBold(true);
        $r++;
        foreach ($notes as $note) {
            self::text($sheet, 1, $r, $note);
            $sheet->mergeCells("A$r:D$r");
            $sheet->getStyle("A$r")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            $sheet->getRowDimension($r)->setRowHeight(15 * (int) ceil(mb_strlen($note) / 85));
            $r++;
        }
        $sheet->getStyle('A1:D' . $r)->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
    }

    // ------------------------------------------------------------------ cell helpers

    /**
     * Free text is always written as an explicit string, and a leading = + - @ (or tab/CR) is neutralised with a
     * quote — same rule as VehiclePlanSummaryController::safeText(), so a shop or product named "=HYPERLINK(...)"
     * can never become a formula.
     */
    private static function text(Worksheet $sheet, int $col, int $row, string $value): void
    {
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            $value = "'" . $value;
        }
        $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($col) . $row, $value, DataType::TYPE_STRING);
    }

    private static function num(Worksheet $sheet, int $col, int $row, string $value, string $format): void
    {
        $coordinate = Coordinate::stringFromColumnIndex($col) . $row;
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode($format);
    }

    /** $local is already business time ("Y-m-d H:i:s"); written as a real Excel date. */
    private static function date(Worksheet $sheet, int $col, int $row, ?string $local): void
    {
        if ($local === null) {
            return;
        }
        $coordinate = Coordinate::stringFromColumnIndex($col) . $row;
        $sheet->setCellValue($coordinate, ExcelDate::PHPToExcel(new \DateTimeImmutable($local)));
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode(self::DATETIME);
    }

    private static function headerRow(Worksheet $sheet, int $row, array $headers): void
    {
        foreach ($headers as $i => $header) {
            self::text($sheet, $i + 1, $row, $header);
        }
        $range = "A$row:" . Coordinate::stringFromColumnIndex(count($headers)) . $row;
        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5E7EB');
        $style->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
    }

    private static function widths(Worksheet $sheet, array $widths): void
    {
        foreach ($widths as $i => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($width);
        }
    }

    private static function sourceName(string $source): string
    {
        return match ($source) {
            'SALES_EXECUTIVE' => 'Salesperson',
            'RETAILER_DIRECT' => 'Shop (direct)',
            'ADMIN' => 'Office',
            default => $source,
        };
    }

    private static function filterOut(array $f): array
    {
        return [
            'shop' => $f['shop'],
            'from' => $f['from'],
            'to' => $f['to'],
            'month' => $f['month'],
            'statuses' => $f['statuses'],
            'periodLabel' => Report::periodLabel($f),
            'statusLabel' => Report::statusLabel($f),
        ];
    }

    private static function send(Spreadsheet $spreadsheet, string $filename): never
    {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, max-age=0');

        (new Xlsx($spreadsheet))->save('php://output');
        exit;
    }
}
