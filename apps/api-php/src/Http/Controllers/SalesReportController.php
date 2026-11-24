<?php declare(strict_types=1);

namespace App\Http\Controllers;

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Core\Request;
use App\Core\Response;
use App\Domain\SalesReportService as Report;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * P34 — Sales Reports with filters: screen, filter options, CSV and Excel.
 *
 * All four read through SalesReportService, so the cards, chart, table and both downloads always describe the same
 * sales. The downloads carry EVERY matching group (not one page, not the top of the chart) plus the applied date range,
 * grouping, measure and filters, and a total row equal to the screen's totals. Read-only: nothing is written.
 *
 * The old /reports/sales and /reports/sales/export.csv (still used by Order Summary) are unchanged.
 */
final class SalesReportController
{
    public function report(Request $request): never
    {
        Response::json(Report::report(Report::resolve($request->queryAll())));
    }

    public function options(Request $request): never
    {
        $type = (string) $request->query('type', '');
        $ids = $request->query('ids');
        if ($ids !== null) {
            $values = is_array($ids) ? array_values(array_filter($ids, 'is_string')) : explode(',', (string) $ids);
            Response::json(['type' => $type, 'items' => Report::labels($type, array_map('trim', $values))]);
        }

        Response::json(Report::options(
            $type,
            (string) $request->query('search', ''),
            (int) $request->query('page', 1),
            (int) $request->query('perPage', 50)
        ));
    }

    public function exportCsv(Request $request): never
    {
        $report = Report::report(Report::resolve($request->queryAll()), true);
        [$meta, $headers, $rows, $total] = self::sheet($report);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . self::filename($report, 'csv') . '"');
        header('Cache-Control: no-store, max-age=0');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");   // UTF-8 BOM so Excel shows ₹ and Indian names correctly
        foreach ($meta as $line) {
            fputcsv($out, array_map([self::class, 'safe'], $line), ',', '"', '');
        }
        fwrite($out, "\n");
        fputcsv($out, $headers, ',', '"', '');
        foreach ([...$rows, $total] as $row) {
            fputcsv($out, array_map(static fn ($v) => is_string($v) ? self::safe($v) : $v, $row), ',', '"', '');
        }
        fclose($out);
        exit;
    }

    public function exportXlsx(Request $request): never
    {
        $report = Report::report(Report::resolve($request->queryAll()), true);
        [$meta, $headers, $rows, $total] = self::sheet($report);

        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Sales report');
        $r = 1;
        foreach ($meta as $i => $line) {
            self::text($sheet, 1, $r, $line[0]);
            self::text($sheet, 2, $r, $line[1] ?? '');
            $sheet->getStyle("A$r")->getFont()->setBold(true);
            if ($i === 0) {
                $sheet->getStyle("A$r")->getFont()->setSize(13);
            }
            $r++;
        }
        $r++;
        $headerRow = $r;
        foreach ($headers as $c => $h) {
            self::text($sheet, $c + 1, $r, $h);
        }
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $style = $sheet->getStyle("A$r:$last$r");
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5E7EB');
        $style->getAlignment()->setWrapText(true);
        $formats = self::formats($headers);
        foreach ([...$rows, $total] as $row) {
            $r++;
            foreach ($row as $c => $v) {
                if (is_string($v)) {
                    self::text($sheet, $c + 1, $r, $v);
                } elseif ($v !== null) {
                    $coord = Coordinate::stringFromColumnIndex($c + 1) . $r;
                    $sheet->setCellValueExplicit($coord, $v, DataType::TYPE_NUMERIC);
                    $sheet->getStyle($coord)->getNumberFormat()->setFormatCode($formats[$c]);
                }
            }
        }
        $sheet->getStyle("A$r:$last$r")->getFont()->setBold(true);
        $sheet->getStyle("A$r:$last$r")->getBorders()->getTop()->setBorderStyle('thin');
        $sheet->freezePane('B' . ($headerRow + 1));
        $sheet->getColumnDimension('A')->setWidth(34);
        $sheet->getColumnDimension('B')->setWidth(22);
        for ($c = 3; $c <= count($headers); $c++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setWidth(14);
        }

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . self::filename($report, 'xlsx') . '"');
        header('Cache-Control: no-store, max-age=0');
        (new Xlsx($book))->save('php://output');
        exit;
    }

    /**
     * The download's content, shared by CSV and Excel: description lines, header, one line per group, total line.
     * Quantity is one column per unit (KG, PCS, BAG …) — units are never added together, and there is no combined quantity
     * column or total.
     *
     * @return array{0:list<list<string>>,1:list<string>,2:list<list<string|float|int|null>>,3:list<string|float|int|null>}
     */
    public static function sheet(array $report): array
    {
        $units = [];
        foreach ($report['totals']['quantityByUnitCode'] as $u) {
            $units[] = $u['unitCode'];
        }

        $filters = [];
        foreach ($report['appliedFilters'] as $f) {
            $filters[] = $f['label'] . ': ' . implode(', ', array_map(static fn (array $v): string =>
                $v['label'] . ($v['detail'] ? ' (' . $v['detail'] . ')' : '')
                . ($v['status'] === 'deleted' ? ' [deleted]' : ($v['status'] === 'inactive' ? ' [inactive]' : '')), $f['values']));
        }
        $periodNames = ['today' => 'Today', 'yesterday' => 'Yesterday', 'thisWeek' => 'This week', 'thisMonth' => 'This month',
                        'lastMonth' => 'Last month', 'custom' => 'Custom range'];
        $fmt = static fn (string $d): string => (new \DateTimeImmutable($d))->format('d M Y');

        $meta = [
            ['Sales report'],
            ['Date range', $fmt($report['from']) . ' to ' . $fmt($report['to']) . ' (' . $periodNames[$report['period']] . ', India time)'],
            ['Group by', $report['dimensionLabel'] . ' wise'],
            ['Measure by', $report['metricLabel'] . (!empty($report['quantityUnitRequired'])
                ? ' — several units (' . implode(', ', $report['quantityUnits']) . '), never added together; no unit chosen, so lines are in name order'
                : '')],
            ['Filters', $filters === [] ? 'None — all sales' : implode('; ', $filters)],
            ['Sales counted', 'Orders Approved, Packed, Dispatched, Out for delivery or Delivered, by order date'],
            ['Revenue', $report['revenueBasis'] === 'orderTotal'
                ? 'Order totals (each order once)'
                : 'Matching order lines only' . ($report['totals']['roundOffExcluded'] != 0.0
                    ? ' — order round-off ' . number_format($report['totals']['roundOffExcluded'], 2) . ' not included' : '')],
            ['Generated', (new \DateTimeImmutable($report['generatedAt']))->format('d M Y H:i') . ' IST'],
        ];

        $headers = [$report['dimensionLabel'], 'Detail', 'Orders'];
        foreach ($units as $u) {
            $headers[] = "Quantity ($u)";
        }
        array_push($headers, 'Weight (KG)', 'Volume (L)', 'Taxable', 'Tax', 'Revenue', 'Share %');

        $line = static function (array $r, array $units, bool $total = false): array {
            $byUnit = [];
            foreach ($r['quantityByUnitCode'] as $u) {
                $byUnit[$u['unitCode']] = $u['quantity'];
            }
            $status = ($r['status'] ?? null) === 'deleted' ? ' [deleted]' : (($r['status'] ?? null) === 'inactive' ? ' [inactive]' : '');
            $out = [$total ? 'Total' : $r['name'] . $status, $total ? '' : (string) ($r['detail'] ?? ''), $r['orders']];
            foreach ($units as $u) {
                $out[] = $byUnit[$u] ?? 0.0;
            }
            array_push($out, $r['weightKg'], $r['volumeLtr'], $r['taxableAmount'], $r['taxAmount'], $r['revenue'],
                $total ? 100.0 : $r['sharePercent']);

            return $out;
        };

        return [
            $meta,
            $headers,
            array_map(static fn (array $r): array => $line($r, $units), $report['rows']),
            $line($report['totals'] + ['sharePercent' => 100.0], $units, true),
        ];
    }

    /** @return list<string> */
    private static function formats(array $headers): array
    {
        return array_map(static fn (string $h): string => match (true) {
            $h === 'Orders' => '#,##0',
            str_starts_with($h, 'Quantity'), $h === 'Weight (KG)', $h === 'Volume (L)' => '#,##0.###',
            $h === 'Share %' => '0.00',
            default => '#,##0.00',
        }, $headers);
    }

    private static function filename(array $report, string $ext): string
    {
        return 'sales-report-' . $report['dimension'] . '-' . $report['from'] . '-to-' . $report['to'] . '.' . $ext;
    }

    /** A cell starting with = + - @ would run as a formula when the file is opened; numbers are left alone. */
    private static function safe(string $v): string
    {
        return $v !== '' && !is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v;
    }

    private static function text(Worksheet $sheet, int $col, int $row, string $value): void
    {
        $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($col) . $row, self::safe($value), DataType::TYPE_STRING);
    }
}
