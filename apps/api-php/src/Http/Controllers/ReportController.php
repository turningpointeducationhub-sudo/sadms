<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\OrderFilter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Sales reports.
 *
 * One engine, twelve dimensions. Every "… wise" report the brief asked for is
 * the same aggregate grouped differently, so there is one query here rather
 * than twelve near-copies that drift apart.
 */
final class ReportController
{
    /**
     * Dimension definitions.
     *
     * The SQL is written here, in code, and selected by an exact key match —
     * a caller's string is never interpolated into a query. That is the
     * boundary that keeps `?dimension=` from becoming an injection point.
     */
    private const DIMENSIONS = [
        'retailer' => ['label' => 'Retailer', 'key' => 'r.id', 'name' => 'r.shop_name', 'detail' => 'r.code'],
        'product' => ['label' => 'Product', 'key' => 'oi.product_id', 'name' => 'oi.product_name', 'detail' => 'oi.sku'],
        'category' => ['label' => 'Category', 'key' => 'c.id', 'name' => 'c.name', 'detail' => 'c.code'],
        'brand' => ['label' => 'Brand', 'key' => 'b.id', 'name' => 'b.name', 'detail' => 'b.code'],
        'area' => ['label' => 'Area', 'key' => 'a.id', 'name' => 'a.name', 'detail' => 'a.city'],
        'route' => ['label' => 'Route / Beat', 'key' => 'rt.id', 'name' => 'rt.name', 'detail' => 'rt.code'],
        'salesExecutive' => ['label' => 'Salesperson', 'key' => 'se.id', 'name' => 'su.name', 'detail' => 'se.employee_code'],
        'shopType' => ['label' => 'Shop type', 'key' => 'r.shop_type', 'name' => 'r.shop_type', 'detail' => 'NULL'],
        'state' => ['label' => 'State', 'key' => 'ra.state_code', 'name' => 'ra.state_code', 'detail' => 'NULL'],
        // order_date is stored in UTC; these group by the business (IST) day, week and month the order was placed
        // in (2026-12-14, doc review point 8). Must match Clock::sqlBusinessTime('o.order_date').
        'date' => ['label' => 'Date', 'key' => "DATE(CONVERT_TZ(o.order_date, '+00:00', '+05:30'))", 'name' => "DATE(CONVERT_TZ(o.order_date, '+00:00', '+05:30'))", 'detail' => 'NULL'],
        'week' => ['label' => 'Week', 'key' => "DATE_FORMAT(CONVERT_TZ(o.order_date, '+00:00', '+05:30'),'%x-W%v')", 'name' => "DATE_FORMAT(CONVERT_TZ(o.order_date, '+00:00', '+05:30'),'%x-W%v')", 'detail' => 'NULL'],
        'month' => ['label' => 'Month', 'key' => "DATE_FORMAT(CONVERT_TZ(o.order_date, '+00:00', '+05:30'),'%Y-%m')", 'name' => "DATE_FORMAT(CONVERT_TZ(o.order_date, '+00:00', '+05:30'),'%Y-%m')", 'detail' => 'NULL'],
    ];

    private const SORTABLE = ['revenue', 'weightKg', 'volumeLtr', 'quantity', 'orders', 'taxableAmount', 'name'];

    /**
     * Dimensions whose "revenue" means an order/business-level sale —
     * retailer, salesperson, geography and time — versus product/category/
     * brand, which are inherently item-level (a single order's round_off
     * cannot be attributed to one product line without inventing an
     * allocation rule, so those three keep SUM(oi.line_total) unchanged).
     *
     * Every dimension here is grouped only by columns already reachable from
     * orders/retailers/routes/areas/retailer_addresses/sales_executives/
     * users (see DIMENSIONS above) — none needs order_items or products to
     * resolve its grp_key, which is exactly what makes the ORDER_LEVEL_JOINS
     * companion query below safe: it can compute SUM(orders.total_amount)
     * with no order_items join at all, so an order's total is never summed
     * once per line.
     */
    private const ORDER_LEVEL_DIMENSIONS = [
        'retailer', 'salesExecutive', 'area', 'route', 'shopType', 'state', 'date', 'week', 'month',
    ];

    /** The order-only subset of JOINS above — deliberately excludes order_items/products/categories/brands. */
    private const ORDER_LEVEL_JOINS = '
               FROM orders o
               JOIN retailers r  ON r.id = o.retailer_id
               LEFT JOIN routes rt    ON rt.id = r.route_id
               LEFT JOIN areas a      ON a.id = rt.area_id
               LEFT JOIN retailer_addresses ra ON ra.retailer_id = r.id AND ra.is_default = 1
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users su ON su.id = se.user_id';

    /** Only the entity filters ORDER_LEVEL_JOINS can resolve without order_items/products. */
    private const ORDER_LEVEL_ENTITY_COLUMNS = [
        'retailerId' => 'o.retailer_id',
        'salesExecutiveId' => 'o.sales_executive_id',
        'areaId' => 'a.id',
        'routeId' => 'rt.id',
    ];

    /**
     * The FROM/JOIN block every query in this file needs.
     *
     * Extracted so the UOM-breakdown companion query (added below) and the
     * distinct-orders total both share exactly the joins the dimension/filter
     * WHERE clause might reference, rather than each guessing which subset it
     * needs. It is not itself a behaviour change: the main report query below
     * still produces byte-identical SQL to before this was pulled out.
     */
    private const JOINS = '
               FROM order_items oi
               JOIN orders o     ON o.id = oi.order_id
               JOIN retailers r  ON r.id = o.retailer_id
               LEFT JOIN products p ON p.id = oi.product_id
               LEFT JOIN categories c ON c.id = p.category_id
               LEFT JOIN brands b     ON b.id = p.brand_id
               LEFT JOIN routes rt    ON rt.id = r.route_id
               LEFT JOIN areas a      ON a.id = rt.area_id
               LEFT JOIN retailer_addresses ra ON ra.retailer_id = r.id AND ra.is_default = 1
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users su ON su.id = se.user_id';

    public function dimensions(Request $request): never
    {
        Response::json(array_map(
            static fn (string $key, array $d): array => ['value' => $key, 'label' => $d['label']],
            array_keys(self::DIMENSIONS),
            self::DIMENSIONS
        ));
    }

    public function sales(Request $request): never
    {
        $report = $this->run($request);

        Response::json($report);
    }

    /** CSV export. Excel opens it directly and it needs no library. */
    public function exportCsv(Request $request): never
    {
        $report = $this->run($request);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sales-report-' . Clock::businessDate() . '.csv"');

        $out = fopen('php://output', 'wb');

        // UTF-8 BOM so Excel renders the rupee sign rather than mojibake.
        fwrite($out, "\xEF\xBB\xBF");

        // V1 keeps this export at exactly its original 9 columns.
        // averageOrderValue/quantityByUnitCode are additive JSON-only fields
        // (see run()) — deliberately not surfaced here, so an external
        // consumer asserting an exact CSV schema is never broken by them.
        fputcsv($out, [$report['dimensionLabel'], 'Detail', 'Orders', 'Quantity',
                       'Weight (KG)', 'Volume (L)', 'Taxable', 'Tax', 'Revenue']);

        foreach ($report['rows'] as $row) {
            fputcsv($out, [
                self::csvSafe((string) $row['name']),
                self::csvSafe((string) ($row['detail'] ?? '')),
                $row['orders'], $row['quantity'], $row['weightKg'],
                $row['volumeLtr'], $row['taxableAmount'], $row['taxAmount'], $row['revenue'],
            ]);
        }

        fclose($out);
        exit;
    }

    /**
     * Excel export — the same rows and the same nine columns as exportCsv(), as a real .xlsx workbook.
     *
     * 2026-12-14 (doc review point 2): ReportsPage.tsx's Excel button has always requested
     * /reports/sales/export.xlsx, but no such route existed, so the button silently did nothing. Same filters,
     * same role scoping and the same text-cell guard against spreadsheet formulas as the CSV.
     */
    public function exportXlsx(Request $request): never
    {
        $report = $this->run($request);

        $headers = [$report['dimensionLabel'], 'Detail', 'Orders', 'Quantity',
                    'Weight (KG)', 'Volume (L)', 'Taxable', 'Tax', 'Revenue'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sales report');

        foreach ($headers as $i => $header) {
            $sheet->setCellValueExplicit([$i + 1, 1], (string) $header, DataType::TYPE_STRING);
        }
        $sheet->getStyle([1, 1, count($headers), 1])->getFont()->setBold(true);
        $sheet->freezePane('A2');

        $rowIndex = 2;
        foreach ($report['rows'] as $row) {
            // Text cells are written as explicit strings, so a shop or product name starting with = + - @ is
            // shown as text and never run as a formula.
            $sheet->setCellValueExplicit([1, $rowIndex], (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $rowIndex], (string) ($row['detail'] ?? ''), DataType::TYPE_STRING);
            $numbers = [$row['orders'], $row['quantity'], $row['weightKg'], $row['volumeLtr'],
                        $row['taxableAmount'], $row['taxAmount'], $row['revenue']];
            foreach ($numbers as $offset => $value) {
                $sheet->setCellValueExplicit([3 + $offset, $rowIndex], (float) $value, DataType::TYPE_NUMERIC);
            }
            $rowIndex++;
        }

        foreach (range(1, count($headers)) as $column) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="sales-report-' . Clock::businessDate() . '.xlsx"');
        header('Cache-Control: max-age=0');

        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    // -----------------------------------------------------------------

    private function run(Request $request): array
    {
        $dimension = (string) $request->query('dimension', 'retailer');

        if (!isset(self::DIMENSIONS[$dimension])) {
            throw HttpException::validation(['dimension' =>
                ['Choose one of: ' . implode(', ', array_keys(self::DIMENSIONS)) . '.']]);
        }

        $d = self::DIMENSIONS[$dimension];

        // Tenant/status/date/role/entity WHERE — shared with OrderExportController
        // via OrderFilter, so the two can never quietly define "a sale" differently.
        $filter = OrderFilter::build($request);
        $where = $filter['where'];
        $params = $filter['params'];
        $from = $filter['from'];
        $to = $filter['to'];

        $sortBy = (string) $request->query('sortBy', 'revenue');
        if (!in_array($sortBy, self::SORTABLE, true)) {
            $sortBy = 'revenue';
        }

        /*
         * Pagination is opt-in, triggered only by the caller actually
         * sending page or perPage — ReportsPage.tsx never does, so it keeps
         * exactly its current LIMIT 500 / summed-from-rows behaviour below,
         * untouched. Only OrderSummaryPage.tsx (or any future caller that
         * asks for it) gets accurate paging with full-dataset totals.
         */
        $page = 1;
        $perPage = 25;
        $paginated = $request->query('page') !== null || $request->query('perPage') !== null;
        if ($paginated) {
            $page = max(1, (int) $request->query('page', 1));
            // Same 100 cap ListQuery enforces everywhere else in this
            // codebase — a denial-of-service-shaped perPage is refused here
            // too, not just on the conventional list endpoints.
            $perPage = min(100, max(1, (int) $request->query('perPage', 25)));
        }

        // Aggregate expressions, not column aliases, so ORDER BY sorts
        // numerically. Sorting by a cast string ranked '5' above '150'.
        $sortExpression = match ($sortBy) {
            'weightKg' => 'SUM(oi.weight_kg)',
            'volumeLtr' => 'SUM(oi.volume_ltr)',
            'quantity' => 'SUM(oi.quantity)',
            'orders' => 'COUNT(DISTINCT o.id)',
            'taxableAmount' => 'SUM(oi.taxable_amount)',
            'name' => $d['name'],
            default => 'SUM(oi.line_total)',
        };

        $sql = sprintf(
            'SELECT %s AS grp_key, %s AS grp_name, %s AS grp_detail,
                    COUNT(DISTINCT o.id)          AS orders,
                    SUM(oi.quantity)              AS quantity,
                    SUM(oi.weight_kg)             AS weight_kg,
                    SUM(oi.volume_ltr)            AS volume_ltr,
                    SUM(oi.taxable_amount)        AS taxable_amount,
                    SUM(oi.cgst_amount + oi.sgst_amount + oi.igst_amount + oi.cess_amount) AS tax_amount,
                    SUM(oi.line_total)            AS revenue' . self::JOINS . '
              WHERE %s
              GROUP BY grp_key, grp_name, grp_detail
              ORDER BY %s %s' . (
                  // A tiebreaker only when paginated: without it, two rows tied
                  // on the sort expression could swap sides of a page boundary
                  // between requests, the same instability ListQuery's own
                  // tiebreakColumn exists to prevent on the conventional list
                  // endpoints. The un-paginated legacy query is left exactly as
                  // it always was — no tiebreak, no behaviour change.
                  $paginated ? ', grp_key ASC' : ''
              ) . '
              ' . (
                  $paginated
                      ? sprintf('LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage)
                      : 'LIMIT 500'
              ),
            // A record with no brand is still revenue. Grouping it under an
            // explicit bucket keeps every breakdown adding up to the same
            // total, instead of each one quietly reporting a different figure
            // depending on how completely that attribute happens to be filled
            // in. '__unassigned__' is a sentinel key, never shown; grp_name
            // carries the label the reader sees.
            sprintf("COALESCE(%s, '__unassigned__')", $d['key']),
            sprintf("COALESCE(%s, 'Unassigned')", $d['name']),
            $d['detail'],
            implode(' AND ', $where),
            $sortExpression,
            $sortBy === 'name' ? 'ASC' : 'DESC'
        );

        $rows = Database::select($sql, $params);

        /*
         * Order-level revenue, for the 9 dimensions where "revenue" means a
         * business/order sale rather than a product line — one companion
         * query, not one per row, same discipline as the UOM breakdown below.
         *
         * SUM(oi.line_total) above already mixes as many rounding pennies as
         * an order has lines out of the single order-level round_off that
         * actually applies — orders.total_amount is the one place that
         * adjustment already lives. This query never joins order_items, so
         * an order's total_amount is summed exactly once regardless of how
         * many lines it has.
         *
         * Skipped entirely the moment a productId/categoryId/brandId filter
         * is present, on any dimension — not just product/category/brand
         * itself. The instant the report is sliced by a product attribute, an
         * order's total_amount can no longer be read as "this group's
         * revenue": an order with one matching line and one non-matching line
         * would report its FULL total under the matching group, while
         * quantity/weightKg/taxableAmount (still computed from the
         * item-joined main query, which DOES filter by the matching lines
         * only) would report just the matching portion — a real inconsistency
         * within the same row, not the accepted product-attribution rounding
         * gap this feature exists to tolerate. Falling through to $row's own
         * SUM(oi.line_total) (already correctly filtered) keeps every field
         * in a filtered row describing the same matching lines.
         */
        $orderLevelByKey = [];
        $hasItemFilter = false;
        foreach (['productId', 'categoryId', 'brandId'] as $itemFilterKey) {
            $value = $request->query($itemFilterKey);
            if (is_string($value) && $value !== '') {
                $hasItemFilter = true;
                break;
            }
        }

        if (!$hasItemFilter && in_array($dimension, self::ORDER_LEVEL_DIMENSIONS, true)) {
            $orderLevelFilter = OrderFilter::build($request, self::ORDER_LEVEL_ENTITY_COLUMNS);

            $orderLevelRows = Database::select(
                sprintf(
                    "SELECT %s AS grp_key, SUM(o.total_amount) AS revenue" . self::ORDER_LEVEL_JOINS . '
                      WHERE %s
                      GROUP BY grp_key',
                    sprintf("COALESCE(%s, '__unassigned__')", $d['key']),
                    implode(' AND ', $orderLevelFilter['where'])
                ),
                $orderLevelFilter['params']
            );

            foreach ($orderLevelRows as $row) {
                $orderLevelByKey[(string) $row['grp_key']] = (float) $row['revenue'];
            }
        }

        /*
         * Quantity by unit_code, one companion query, merged in here rather
         * than one query per row.
         *
         * SUM(oi.quantity) above already mixes KG-sold and PCS-sold lines
         * into a single number wherever a group spans more than one product
         * (every dimension except, ordinarily, `product` itself) — kilogram
         * bags and loose pieces do not add up to anything meaningful
         * together. This does not touch that existing `quantity` field
         * (existing clients / CSV export keep reading exactly what they
         * always read); it adds a second, UOM-separated breakdown alongside
         * it. Same grp_key expression, same WHERE/bindings as the main
         * query, so the two can never describe different sets.
         */
        $uomRows = Database::select(
            sprintf(
                'SELECT %s AS grp_key,
                        COALESCE(NULLIF(oi.unit_code, \'\'), \'—\') AS unit_code,
                        SUM(oi.quantity) AS quantity' . self::JOINS . '
                  WHERE %s
                  GROUP BY grp_key, unit_code
                  ORDER BY grp_key, unit_code',
                sprintf("COALESCE(%s, '__unassigned__')", $d['key']),
                implode(' AND ', $where)
            ),
            $params
        );

        $uomByKey = [];
        foreach ($uomRows as $uomRow) {
            $uomByKey[(string) $uomRow['grp_key']][] = [
                'unitCode' => (string) $uomRow['unit_code'],
                'quantity' => (float) $uomRow['quantity'],
            ];
        }

        // Report-wide UOM totals, for a KPI row rather than one dimension
        // row. Rolled up from $uomByKey (already the complete, un-LIMITed
        // match set) rather than a third query.
        $totalsByUnitCode = [];
        foreach ($uomByKey as $entriesForKey) {
            foreach ($entriesForKey as $entry) {
                $totalsByUnitCode[$entry['unitCode']] = ($totalsByUnitCode[$entry['unitCode']] ?? 0.0) + $entry['quantity'];
            }
        }

        $totals = ['orders' => 0, 'quantity' => 0.0, 'weightKg' => 0.0, 'volumeLtr' => 0.0,
                   'taxableAmount' => 0.0, 'taxAmount' => 0.0, 'revenue' => 0.0];

        $presented = [];
        foreach ($rows as $row) {
            $orders = (int) $row['orders'];
            // Order-level dimensions: the final, round_off-inclusive order
            // total, from the companion query above. Item-level dimensions
            // (product/category/brand) never touch $orderLevelByKey and keep
            // exactly today's SUM(oi.line_total), unchanged. The line_total
            // figure is kept as a fallback only in the defensive case where a
            // group somehow has no matching order-level row — it should
            // never actually differ from $orderLevelByKey's key set.
            $revenue = $orderLevelByKey[(string) $row['grp_key']] ?? (float) $row['revenue'];

            $item = [
                'key' => (string) $row['grp_key'],
                'name' => (string) ($row['grp_name'] ?? '—'),
                'detail' => $row['grp_detail'],
                'orders' => $orders,
                'quantity' => (float) $row['quantity'],
                'weightKg' => (float) $row['weight_kg'],
                'volumeLtr' => (float) $row['volume_ltr'],
                'taxableAmount' => (float) $row['taxable_amount'],
                'taxAmount' => (float) $row['tax_amount'],
                'revenue' => $revenue,
                // The table reads `taxable` and `tax`; the CSV export and the
                // totals block read the longer names. Both are returned rather
                // than renaming, so neither consumer has to change.
                'taxable' => (float) $row['taxable_amount'],
                'tax' => (float) $row['tax_amount'],
                'sharePercent' => 0.0,
                // Additive fields — new consumers only. Same revenue and the
                // same per-row distinct order count already computed above;
                // no second financial formula.
                'averageOrderValue' => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
                'quantityByUnitCode' => $uomByKey[(string) $row['grp_key']] ?? [],
            ];

            foreach (array_keys($totals) as $field) {
                // Orders is deliberately skipped — see below.
                if ($field !== 'orders') {
                    $totals[$field] += $item[$field];
                }
            }

            $presented[] = $item;
        }

        $totalGroups = null;

        if ($paginated) {
            /*
             * Paginated totals must describe every matching group, not just
             * the page just fetched — the loop above only just summed
             * whatever LIMIT/OFFSET returned. One extra ungrouped aggregate
             * over the identical WHERE replaces those page-scoped sums with
             * the true full-filter figures, same joins, same bindings, so it
             * cannot describe a different set than the page did.
             */
            $fullTotals = Database::selectOne(
                'SELECT SUM(oi.quantity)              AS quantity,
                        SUM(oi.weight_kg)             AS weight_kg,
                        SUM(oi.volume_ltr)            AS volume_ltr,
                        SUM(oi.taxable_amount)        AS taxable_amount,
                        SUM(oi.cgst_amount + oi.sgst_amount + oi.igst_amount + oi.cess_amount) AS tax_amount,
                        SUM(oi.line_total)            AS revenue' . self::JOINS . '
                  WHERE ' . implode(' AND ', $where),
                $params
            ) ?? [];

            $totals['quantity'] = (float) ($fullTotals['quantity'] ?? 0);
            $totals['weightKg'] = (float) ($fullTotals['weight_kg'] ?? 0);
            $totals['volumeLtr'] = (float) ($fullTotals['volume_ltr'] ?? 0);
            $totals['taxableAmount'] = (float) ($fullTotals['taxable_amount'] ?? 0);
            $totals['taxAmount'] = (float) ($fullTotals['tax_amount'] ?? 0);
            /*
             * Same order-level-vs-item-level split as the per-row loop above:
             * $orderLevelByKey is already a full (un-LIMITed), grp_key-keyed
             * SUM(o.total_amount), so summing all of its values here is the
             * same "every matching group" totals figure this block computes
             * for every other column — just sourced from the order-level
             * companion query instead of $fullTotals, which stays
             * item-total-based (SUM(oi.line_total)) for product/category/brand.
             */
            $totals['revenue'] = (!$hasItemFilter && in_array($dimension, self::ORDER_LEVEL_DIMENSIONS, true))
                ? array_sum($orderLevelByKey)
                : (float) ($fullTotals['revenue'] ?? 0);

            /*
             * The number of dimension groups matching the filter — different
             * from totals.orders (a count of orders, not of retailers/
             * products/etc.) and from count($presented) (which is capped at
             * perPage). Same grp_key expression as the main query, so a group
             * counts here exactly when it would produce a row somewhere
             * across all pages.
             */
            $totalGroups = (int) Database::scalar(
                'SELECT COUNT(DISTINCT ' . sprintf("COALESCE(%s, '__unassigned__')", $d['key']) . ')' . self::JOINS . '
                  WHERE ' . implode(' AND ', $where),
                $params
            );
        }

        /*
         * Orders is counted once over the whole result, not added up.
         *
         * Money, weight and quantity are additive, so summing the groups is
         * right for them. A distinct count is not: an order holding three
         * products contributes 1 to each of three product rows, and adding
         * those gives 3. On real data the total drifts towards the number of
         * order LINES — ten orders across three products reported as eighteen
         * — and it overstates by more the more varied the basket, which is
         * exactly when someone is most likely to be reading the report.
         *
         * The same WHERE and bindings as the grouped query, so the two cannot
         * describe different sets. LIMIT 500 up there caps rows shown, not the
         * business counted, which is another reason this cannot be derived
         * from what was returned.
         */
        $totals['orders'] = (int) Database::scalar(
            'SELECT COUNT(DISTINCT o.id)' . self::JOINS . '
              WHERE ' . implode(' AND ', $where),
            $params
        );

        // Same derivation as the per-row figure above, once the true
        // (non-double-counted) order total is known.
        $totals['averageOrderValue'] = $totals['orders'] > 0
            ? round($totals['revenue'] / $totals['orders'], 2)
            : 0.0;

        /*
         * Share of total revenue, per row.
         *
         * The table calls `row.sharePercent.toFixed(1)` with no guard, so an
         * absent value is not a blank cell — it throws during render and takes
         * the page down. Computed after the loop because it needs the total.
         */
        $totalRevenue = $totals['revenue'];
        foreach ($presented as &$item) {
            $item['sharePercent'] = $totalRevenue > 0
                ? round($item['revenue'] / $totalRevenue * 100, 2)
                : 0.0;
        }
        unset($item);

        $result = [
            'dimension' => $dimension,
            'dimensionLabel' => $d['label'],
            'from' => $from,
            'to' => $to,
            'rows' => $presented,
            'totals' => $totals + [
                'taxable' => $totals['taxableAmount'],
                'tax' => $totals['taxAmount'],
                'quantityByUnitCode' => array_map(
                    static fn (string $unitCode, float $quantity): array => ['unitCode' => $unitCode, 'quantity' => $quantity],
                    array_keys($totalsByUnitCode),
                    array_values($totalsByUnitCode)
                ),
            ],
            'generatedAt' => date('c'),
        ];

        // Additive: absent unless the caller opted into pagination, so an
        // existing consumer that never reads this key is unaffected.
        if ($paginated) {
            $result['pagination'] = [
                'page' => $page,
                'perPage' => $perPage,
                'totalGroups' => $totalGroups,
                'totalPages' => $perPage > 0 ? (int) ceil($totalGroups / $perPage) : 0,
            ];
        }

        return $result;
    }

    /**
     * Neutralise spreadsheet formula injection.
     *
     * A cell beginning =, +, - or @ is executed when the file is opened.
     * Plain numbers are left alone — quoting "-16.67" would stop Excel
     * treating it as a number at all.
     */
    private static function csvSafe(string $value): string
    {
        if ($value === '' || is_numeric($value)) {
            return $value;
        }

        return preg_match('/^[=+\-@]/', $value) === 1 ? "'" . $value : $value;
    }
}
