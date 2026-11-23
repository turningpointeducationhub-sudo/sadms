<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * P34 — Sales Reports (/reports) with separate, combinable filters.
 *
 * Read-only. One engine behind the screen, its filter option lists, the CSV and the Excel download, so the four can never
 * describe different sales.
 *
 * What counts as a sale is NOT redefined here — it is the existing Sales Report's rule (OrderFilter / ReportController):
 *  - status APPROVED, PACKED, DISPATCHED, OUT_FOR_DELIVERY or DELIVERED (OrderStatus::FULFILLED); PENDING, CANCELLED and
 *    REJECTED never count (unlike P32's booking cards, which count every status);
 *  - orders.deleted_at IS NULL, the caller's company only;
 *  - date = orders.order_date (the instant the order was placed, stored UTC). P34 compares it with Asia/Kolkata calendar
 *    days (half-open [00:00 IST, next 00:00 IST)), where the old report compared it with UTC days;
 *  - salesperson = orders.sales_executive_id: the salesperson who placed the order, or, for an office/shop order, the
 *    salesperson assigned to the shop WHEN the order was placed (OrderService::create). Not the creator's role (P32);
 *  - a salesperson sees only their own orders (same scope as OrderFilter / Auth::orderScope); any other role sees nothing.
 *
 * Amounts are the values saved on the order lines when the order was placed (never current product prices):
 *  - taxable = SUM(order_items.taxable_amount); tax = SUM(cgst + sgst + igst + cess); weight/volume from the lines;
 *  - discounts are per line (order_items.discount_amount, already inside taxable/line_total); orders.discount_amount is
 *    only their sum, so there is no order-level discount to allocate;
 *  - revenue = SUM(orders.total_amount) (each matching order once, including its order-level round_off) when the report is
 *    neither grouped by nor filtered on product/category/brand — exactly the old report's rule; otherwise
 *    SUM(order_items.line_total) of the MATCHING lines only. round_off is never spread over lines (new orders save 0.00;
 *    some historical orders carry a few paise); the excluded round-off is reported as totals.roundOffExcluded;
 *  - delivery returns, shortages and credit notes do not reduce these figures (the old report's rule, kept).
 *
 * Quantity: order_items.quantity is in the line's own unit (order_items.unit_code: KG, LTR, PCS, BAG …). SADMS has no
 * conversion between units (the units table has none), so quantities of different units are NEVER added together: every
 * row and the totals carry quantityByUnitCode. The only converted figures are the KG/litre ones saved on each line when
 * the order was placed (order_items.weight_kg / volume_ltr = quantity × the product's weight/volume per unit), shown as
 * Weight and Volume. "Measure by Quantity" therefore ranks and charts ONE unit: the only unit present, or the one chosen
 * with ?unit=; with several units and none chosen, rows stay in name order, the chart is empty and quantityUnitRequired
 * asks for a choice. row.quantity / totals.quantity are that unit's quantity (null when no single unit applies).
 *
 * No double counting: order lines are first collapsed to one row per order (per product/category/brand for those
 * groupings) inside a derived table, and only then joined to shop/route/area/salesperson, so neither a multi-line order
 * nor a join can repeat an order's total; orders are always COUNT(DISTINCT).
 *
 * Attribution limitations (no historical snapshots exist for these): category and brand come from the product's CURRENT
 * category/brand; area, route/beat, shop type and state come from the shop's CURRENT master data (route → area; state =
 * the shop's default address). Product name/code shown are the product's current ones (the saved line name if the
 * product row is gone). Salesperson and every amount are historical.
 */
final class SalesReportService
{
    /** Test hook (X-Test-Now in the local router only); production always uses the real clock. */
    private static ?\DateTimeImmutable $now = null;

    public const PERIODS = ['today', 'yesterday', 'thisWeek', 'thisMonth', 'lastMonth', 'custom'];
    public const DEFAULT_PERIOD = 'thisMonth';
    public const DEFAULT_DIMENSION = 'retailer';
    public const DEFAULT_METRIC = 'revenue';

    public const METRICS = ['revenue' => 'Revenue', 'weightKg' => 'Weight (KG)', 'volumeLtr' => 'Volume (LTR)',
                            'quantity' => 'Quantity', 'orders' => 'Orders'];

    /** Longest custom range accepted (protects the server; five years). */
    private const MAX_RANGE_DAYS = 1830;
    private const MAX_VALUES_PER_FILTER = 200;
    private const MAX_OPTIONS_PER_PAGE = 100;
    public const MAX_PER_PAGE = 100;
    public const UNASSIGNED = '__unassigned__';

    /**
     * The nine filters: query parameter => definition. 'col' is the column the selected values are compared with — an ID
     * column wherever the entity has one (shop type and state have no master table; their stored value is the key).
     * 'level' says whether the column lives on the order line side (inner) or the order/shop side (outer).
     */
    public const FILTERS = [
        'retailerIds' => ['type' => 'retailer', 'label' => 'Retailer', 'col' => 'o.retailer_id', 'level' => 'outer', 'id' => true, 'nullable' => false],
        'productIds' => ['type' => 'product', 'label' => 'Product', 'col' => 'oi.product_id', 'level' => 'inner', 'id' => true, 'nullable' => false],
        'categoryIds' => ['type' => 'category', 'label' => 'Category', 'col' => 'p.category_id', 'level' => 'inner', 'id' => true, 'nullable' => true],
        'brandIds' => ['type' => 'brand', 'label' => 'Brand', 'col' => 'p.brand_id', 'level' => 'inner', 'id' => true, 'nullable' => true],
        'areaIds' => ['type' => 'area', 'label' => 'Area', 'col' => 'a.id', 'level' => 'outer', 'id' => true, 'nullable' => true],
        'routeIds' => ['type' => 'route', 'label' => 'Route / Beat', 'col' => 'rt.id', 'level' => 'outer', 'id' => true, 'nullable' => true],
        'salesExecutiveIds' => ['type' => 'salesExecutive', 'label' => 'Salesperson', 'col' => 'o.sales_executive_id', 'level' => 'outer', 'id' => true, 'nullable' => true],
        'shopTypes' => ['type' => 'shopType', 'label' => 'Shop type', 'col' => 'r.shop_type', 'level' => 'outer', 'id' => false, 'nullable' => true],
        'stateCodes' => ['type' => 'state', 'label' => 'State', 'col' => 'ra.state_code', 'level' => 'outer', 'id' => false, 'nullable' => true],
    ];

    /**
     * Group-by definitions (same twelve keys and labels as ReportController). Product/category/brand are resolved inside
     * the line-level derived table (m.ikey/m.iname/m.idetail/m.istatus); everything else on the order/shop side.
     */
    public const DIMENSIONS = [
        'retailer' => ['label' => 'Retailer', 'key' => 'r.id', 'name' => 'r.shop_name', 'detail' => 'r.code',
                       'status' => "CASE WHEN r.deleted_at IS NOT NULL THEN 'deleted' WHEN r.is_active = 0 THEN 'inactive' ELSE 'active' END"],
        'product' => ['label' => 'Product', 'item' => true,
                      'ikey' => 'oi.product_id', 'iname' => 'COALESCE(MAX(p.name), MAX(oi.product_name))', 'idetail' => 'COALESCE(MAX(p.sku), MAX(oi.sku))',
                      'istatus' => "MAX(CASE WHEN p.id IS NULL OR p.deleted_at IS NOT NULL THEN 'deleted' WHEN p.is_active = 0 THEN 'inactive' ELSE 'active' END)"],
        'category' => ['label' => 'Category', 'item' => true,
                       'ikey' => 'p.category_id', 'iname' => 'MAX(c.name)', 'idetail' => 'MAX(c.code)',
                       'istatus' => "MAX(CASE WHEN c.id IS NULL THEN NULL WHEN c.deleted_at IS NOT NULL THEN 'deleted' WHEN c.is_active = 0 THEN 'inactive' ELSE 'active' END)"],
        'brand' => ['label' => 'Brand', 'item' => true,
                    'ikey' => 'p.brand_id', 'iname' => 'MAX(b.name)', 'idetail' => 'MAX(b.code)',
                    'istatus' => "MAX(CASE WHEN b.id IS NULL THEN NULL WHEN b.deleted_at IS NOT NULL THEN 'deleted' WHEN b.is_active = 0 THEN 'inactive' ELSE 'active' END)"],
        'area' => ['label' => 'Area', 'key' => 'a.id', 'name' => 'a.name', 'detail' => 'a.city',
                   'status' => "CASE WHEN a.id IS NULL THEN NULL WHEN a.deleted_at IS NOT NULL THEN 'deleted' WHEN a.is_active = 0 THEN 'inactive' ELSE 'active' END"],
        'route' => ['label' => 'Route / Beat', 'key' => 'rt.id', 'name' => 'rt.name', 'detail' => 'rt.code',
                    'status' => "CASE WHEN rt.id IS NULL THEN NULL WHEN rt.deleted_at IS NOT NULL THEN 'deleted' WHEN rt.is_active = 0 THEN 'inactive' ELSE 'active' END"],
        'salesExecutive' => ['label' => 'Salesperson', 'key' => 'o.sales_executive_id', 'name' => 'su.name', 'detail' => 'se.employee_code',
                             'status' => "CASE WHEN se.id IS NULL THEN NULL WHEN se.deleted_at IS NOT NULL THEN 'deleted' WHEN se.is_active = 0 OR su.status = 'SUSPENDED' THEN 'inactive' ELSE 'active' END"],
        'shopType' => ['label' => 'Shop type', 'key' => 'r.shop_type', 'name' => 'r.shop_type', 'detail' => 'NULL', 'status' => 'NULL'],
        'state' => ['label' => 'State', 'key' => 'ra.state_code', 'name' => 'ra.state_code', 'detail' => 'NULL', 'status' => 'NULL'],
        'date' => ['label' => 'Date', 'time' => true, 'key' => 'DATE(%IST%)', 'name' => 'DATE(%IST%)', 'detail' => 'NULL', 'status' => 'NULL'],
        'week' => ['label' => 'Week', 'time' => true, 'key' => 'DATE_SUB(DATE(%IST%), INTERVAL WEEKDAY(%IST%) DAY)', 'name' => 'DATE_SUB(DATE(%IST%), INTERVAL WEEKDAY(%IST%) DAY)', 'detail' => 'NULL', 'status' => 'NULL'],
        'month' => ['label' => 'Month', 'time' => true, 'key' => "DATE_FORMAT(%IST%, '%Y-%m')", 'name' => "DATE_FORMAT(%IST%, '%Y-%m')", 'detail' => 'NULL', 'status' => 'NULL'],
    ];

    /** order_date (UTC) as Asia/Kolkata wall time. IST has no daylight saving, so the fixed offset is exact. */
    private const IST = "CONVERT_TZ(o.order_date, '+00:00', '" . Clock::BUSINESS_OFFSET . "')";

    /**
     * The shop's state: its default address. Picked as ONE row (oldest default) so a shop that somehow has two default
     * addresses can never double its sales — the old report's plain join would have.
     */
    private const STATE_JOIN = 'LEFT JOIN retailer_addresses ra ON ra.id = (
                       SELECT ra2.id FROM retailer_addresses ra2
                        WHERE ra2.retailer_id = r.id AND ra2.is_default = 1
                        ORDER BY ra2.created_at ASC, ra2.id ASC LIMIT 1)';

    // ------------------------------------------------------------------ request → validated filter

    /**
     * @param array<string,mixed> $query the raw query string
     * @return array<string,mixed>
     */
    public static function resolve(array $query): array
    {
        self::requireReader();
        $errors = [];

        $dimension = self::str($query['dimension'] ?? null) ?: self::DEFAULT_DIMENSION;
        if (!isset(self::DIMENSIONS[$dimension])) {
            $errors['dimension'] = ['Choose one of: ' . implode(', ', array_keys(self::DIMENSIONS)) . '.'];
        }
        $metric = self::str($query['metric'] ?? ($query['sortBy'] ?? null)) ?: self::DEFAULT_METRIC;
        if (!isset(self::METRICS[$metric])) {
            $errors['metric'] = ['Choose one of: ' . implode(', ', array_keys(self::METRICS)) . '.'];
        }

        // the unit "Measure by Quantity" ranks by (a unit code as listed in quantityUnits; '—' = lines saved without a unit)
        $unit = self::str($query['unit'] ?? null);
        if (mb_strlen($unit) > 20) {
            $errors['unit'] = ['Invalid unit.'];
        }

        $period = self::str($query['period'] ?? null);
        $fromIn = self::str($query['from'] ?? null);
        $toIn = self::str($query['to'] ?? null);
        if ($period === '') {
            // An old bookmark (?from=&to= only) keeps working as a custom range.
            $period = ($fromIn !== '' || $toIn !== '') ? 'custom' : self::DEFAULT_PERIOD;
        }
        $from = $to = null;
        if (!in_array($period, self::PERIODS, true)) {
            $errors['period'] = ['Choose one of: ' . implode(', ', self::PERIODS) . '.'];
        } elseif ($period !== 'custom') {
            [$from, $to] = self::periodRange($period);
        } else {
            if (!self::isDate($fromIn)) {
                $errors['from'] = ['Enter a valid From date (YYYY-MM-DD).'];
            }
            if (!self::isDate($toIn)) {
                $errors['to'] = ['Enter a valid To date (YYYY-MM-DD).'];
            }
            if (!isset($errors['from']) && !isset($errors['to'])) {
                if ($fromIn > $toIn) {
                    $errors['to'] = ['To date must be on or after From date.'];
                } elseif ((new \DateTimeImmutable($fromIn))->diff(new \DateTimeImmutable($toIn))->days > self::MAX_RANGE_DAYS) {
                    $errors['to'] = ['Choose a range of at most five years.'];
                }
            }
            [$from, $to] = [$fromIn, $toIn];
        }

        $filters = [];
        foreach (self::FILTERS as $param => $def) {
            $values = self::listParam($query[$param] ?? null);
            if (count($values) > self::MAX_VALUES_PER_FILTER) {
                $errors[$param] = ['Select at most ' . self::MAX_VALUES_PER_FILTER . ' values.'];
                continue;
            }
            foreach ($values as $v) {
                $ok = $v === self::UNASSIGNED ? $def['nullable']
                    : ($def['id'] ? Uuid::isValid($v) : mb_strlen($v) <= 60);
                if (!$ok) {
                    $errors[$param] = ['Invalid ' . strtolower($def['label']) . ' selection.'];
                    break;
                }
            }
            if ($values !== []) {
                $filters[$param] = $values;
            }
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        [$fromUtc] = Clock::businessDayRangeUtc($from);
        [, $toUtcExclusive] = Clock::businessDayRangeUtc($to);

        return [
            'dimension' => $dimension, 'metric' => $metric, 'unit' => $unit !== '' ? $unit : null, 'period' => $period,
            'from' => $from, 'to' => $to, 'fromUtc' => $fromUtc, 'toUtcExclusive' => $toUtcExclusive,
            'filters' => $filters,
            'page' => max(1, (int) ($query['page'] ?? 1)),
            'perPage' => max(1, min(self::MAX_PER_PAGE, (int) ($query['perPage'] ?? 50))),
        ];
    }

    /** @return array{0:string,1:string} IST business dates, inclusive */
    public static function periodRange(string $period): array
    {
        $today = self::today();

        return match ($period) {
            'today' => [$today->format('Y-m-d'), $today->format('Y-m-d')],
            'yesterday' => [$today->modify('-1 day')->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d')],
            // Monday–Sunday weeks; this week = Monday up to today.
            'thisWeek' => [$today->modify('-' . ((int) $today->format('N') - 1) . ' days')->format('Y-m-d'), $today->format('Y-m-d')],
            'thisMonth' => [$today->format('Y-m-01'), $today->format('Y-m-d')],
            'lastMonth' => [$today->modify('first day of last month')->format('Y-m-d'), $today->modify('last day of last month')->format('Y-m-d')],
            default => throw new \InvalidArgumentException($period),
        };
    }

    // ------------------------------------------------------------------ the report

    /**
     * @param array<string,mixed> $f from resolve()
     * @param bool $allRows true for the downloads (every group); false = one page for the screen
     * @return array<string,mixed>
     */
    public static function report(array $f, bool $allRows = false): array
    {
        self::requireReader();
        $d = self::DIMENSIONS[$f['dimension']];
        $isItemDim = !empty($d['item']);
        $hasItemFilter = false;
        foreach ($f['filters'] as $param => $_) {
            $hasItemFilter = $hasItemFilter || self::FILTERS[$param]['level'] === 'inner';
        }
        $orderTotalRevenue = !$isItemDim && !$hasItemFilter;
        $revenueExpr = $orderTotalRevenue ? 'o.total_amount' : 'm.line_total';

        if ($isItemDim) {
            $key = "COALESCE(m.ikey, '" . self::UNASSIGNED . "')";
            [$name, $detail, $status] = ["COALESCE(MAX(m.iname), 'Unassigned')", 'MAX(m.idetail)', 'MAX(m.istatus)'];
        } else {
            $key = "COALESCE(" . self::ist($d['key']) . ", '" . self::UNASSIGNED . "')";
            [$name, $detail, $status] = ['COALESCE(MAX(' . self::ist($d['name']) . "), 'Unassigned')", 'MAX(' . $d['detail'] . ')', 'MAX(' . $d['status'] . ')'];
        }

        // 1. every matching group, aggregated in SQL
        [$from, $params] = self::from($f, $isItemDim ? $d : null);
        $rows = Database::select(
            "SELECT $key AS grp_key, $name AS grp_name, $detail AS grp_detail, $status AS grp_status,
                    COUNT(DISTINCT o.id) AS orders, SUM(m.weight_kg) AS weight_kg,
                    SUM(m.volume_ltr) AS volume_ltr, SUM(m.taxable_amount) AS taxable_amount, SUM(m.tax_amount) AS tax_amount,
                    SUM($revenueExpr) AS revenue
               $from
              GROUP BY grp_key",
            $params
        );

        // 2. quantity per unit (never added across units), per group
        [$fromU, $paramsU] = self::from($f, $isItemDim ? $d : null, true);
        $uomByKey = [];
        foreach (Database::select(
            "SELECT $key AS grp_key, m.unit_code, SUM(m.quantity) AS quantity $fromU GROUP BY grp_key, m.unit_code ORDER BY m.unit_code",
            $paramsU
        ) as $u) {
            $uomByKey[(string) $u['grp_key']][] = ['unitCode' => self::unit($u['unit_code']), 'quantity' => self::n($u['quantity'], 3)];
        }

        // 3. report totals over the same set, straight from SQL (orders counted once, not summed across groups)
        [$fromT, $paramsT] = self::from($f, null);
        $t = Database::selectOne(
            "SELECT COUNT(DISTINCT o.id) AS orders, SUM(m.weight_kg) AS weight_kg,
                    SUM(m.volume_ltr) AS volume_ltr, SUM(m.taxable_amount) AS taxable_amount, SUM(m.tax_amount) AS tax_amount,
                    SUM($revenueExpr) AS revenue, SUM(o.round_off) AS round_off
               $fromT",
            $paramsT
        ) ?? [];
        [$fromTU, $paramsTU] = self::from($f, null, true);
        $totalsByUnit = array_map(
            static fn (array $u): array => ['unitCode' => self::unit($u['unit_code']), 'quantity' => self::n($u['quantity'], 3)],
            Database::select("SELECT m.unit_code, SUM(m.quantity) AS quantity $fromTU GROUP BY m.unit_code ORDER BY m.unit_code", $paramsTU)
        );

        // The one unit quantities are compared in: the only unit present, else the chosen one (if present), else none.
        $units = array_column($totalsByUnit, 'unitCode');
        $quantityUnit = count($units) === 1 ? $units[0]
            : (($f['unit'] ?? null) !== null && in_array($f['unit'], $units, true) ? $f['unit'] : null);
        $inUnit = static function (array $list) use ($quantityUnit): ?float {
            if ($quantityUnit === null) {
                return null;
            }
            foreach ($list as $u) {
                if ($u['unitCode'] === $quantityUnit) {
                    return $u['quantity'];
                }
            }

            return 0.0;
        };

        $totalRevenue = self::n($t['revenue'] ?? 0, 2);
        $presented = [];
        foreach ($rows as $row) {
            $k = (string) $row['grp_key'];
            $revenue = self::n($row['revenue'], 2);
            $orders = (int) $row['orders'];
            $presented[] = self::presentRow($f, $k, $row) + [
                'orders' => $orders,
                'quantity' => $inUnit($uomByKey[$k] ?? []),
                'quantityByUnitCode' => $uomByKey[$k] ?? [],
                'weightKg' => self::n($row['weight_kg'], 3),
                'volumeLtr' => self::n($row['volume_ltr'], 3),
                'taxableAmount' => self::n($row['taxable_amount'], 2),
                'taxAmount' => self::n($row['tax_amount'], 2),
                'taxable' => self::n($row['taxable_amount'], 2),
                'tax' => self::n($row['tax_amount'], 2),
                'revenue' => $revenue,
                'sharePercent' => $totalRevenue > 0 ? round($revenue / $totalRevenue * 100, 2) : 0.0,
                'averageOrderValue' => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
            ];
        }
        self::sortRows($presented, $f);

        $totalGroups = count($presented);
        $page = min($f['page'], max(1, (int) ceil($totalGroups / $f['perPage'])));
        $chart = !empty($d['time'])
            ? array_slice($presented, -62)   // the most recent 62 periods, in date order
            : array_slice($presented, 0, 12);

        $orders = (int) ($t['orders'] ?? 0);

        return [
            'dimension' => $f['dimension'],
            'dimensionLabel' => $d['label'],
            'metric' => $f['metric'],
            'metricLabel' => self::METRICS[$f['metric']] . ($f['metric'] === 'quantity' && $quantityUnit !== null ? " ($quantityUnit)" : ''),
            'quantityUnit' => $quantityUnit,
            'quantityUnits' => $units,
            // Measure by Quantity with several units and none chosen: nothing is ranked or charted until a unit is chosen.
            'quantityUnitRequired' => $f['metric'] === 'quantity' && $quantityUnit === null && count($units) > 1,
            'period' => $f['period'],
            'from' => $f['from'],
            'to' => $f['to'],
            'timezone' => Clock::BUSINESS_TZ,
            'appliedFilters' => self::describeFilters($f['filters']),
            'revenueBasis' => $orderTotalRevenue ? 'orderTotal' : 'matchingLines',
            'rows' => $allRows ? $presented : array_slice($presented, ($page - 1) * $f['perPage'], $f['perPage']),
            'chart' => $f['metric'] === 'quantity' && $quantityUnit === null ? []
                : array_map(static fn (array $r): array => ['key' => $r['key'], 'name' => $r['name'], 'value' => $r[$f['metric']]], $chart),
            'totals' => [
                'orders' => $orders,
                'quantity' => $inUnit($totalsByUnit),
                'quantityByUnitCode' => $totalsByUnit,
                'weightKg' => self::n($t['weight_kg'] ?? 0, 3),
                'volumeLtr' => self::n($t['volume_ltr'] ?? 0, 3),
                'taxableAmount' => self::n($t['taxable_amount'] ?? 0, 2),
                'taxAmount' => self::n($t['tax_amount'] ?? 0, 2),
                'taxable' => self::n($t['taxable_amount'] ?? 0, 2),
                'tax' => self::n($t['tax_amount'] ?? 0, 2),
                'revenue' => $totalRevenue,
                'averageOrderValue' => $orders > 0 ? round($totalRevenue / $orders, 2) : 0.0,
                // Order round-off of the matching orders that the line-level revenue above does not contain.
                'roundOffExcluded' => $orderTotalRevenue ? 0.0 : self::n($t['round_off'] ?? 0, 2),
            ],
            'pagination' => [
                'page' => $page, 'perPage' => $f['perPage'], 'totalGroups' => $totalGroups,
                'totalPages' => max(1, (int) ceil($totalGroups / $f['perPage'])),
            ],
            'generatedAt' => self::now()->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ))->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * FROM … WHERE for one query: matching lines collapsed per order (and per item group / unit when asked), then joined
     * to the order, shop, route, area, state and salesperson. Built afresh per query so placeholders are never reused.
     *
     * @param array<string,mixed>|null $itemDim the product/category/brand dimension, if grouping by one
     * @return array{0:string,1:array<string,string>}
     */
    private static function from(array $f, ?array $itemDim, bool $perUnit = false): array
    {
        $params = ['t' => Auth::tenantId(), 'from_utc' => $f['fromUtc'], 'to_utc' => $f['toUtcExclusive']];
        $inner = [
            'o.tenant_id = :t',
            'o.deleted_at IS NULL',
            "o.status IN ('" . implode("','", OrderStatus::FULFILLED) . "')",
            'o.order_date >= :from_utc',
            'o.order_date < :to_utc',
        ];
        if (Auth::role() === 'SALES_EXECUTIVE') {
            $inner[] = 'o.sales_executive_id = :scope_e';
            $params['scope_e'] = Auth::salesExecutiveId() ?? '__none__';
        } elseif (Auth::role() !== 'SUPER_ADMIN') {
            $inner[] = '1 = 0';
        }
        $outer = [];
        $n = 0;
        foreach ($f['filters'] as $param => $values) {
            $def = self::FILTERS[$param];
            $clause = self::inClause($def['col'], $values, $params, $n);
            if ($def['level'] === 'inner') {
                $inner[] = $clause;
            } else {
                $outer[] = $clause;
            }
        }

        $groupCols = ['oi.order_id'];
        $select = ['oi.order_id'];
        if ($itemDim !== null) {
            $select[] = $itemDim['ikey'] . ' AS ikey';
            $select[] = $itemDim['iname'] . ' AS iname';
            $select[] = $itemDim['idetail'] . ' AS idetail';
            $select[] = $itemDim['istatus'] . ' AS istatus';
            $groupCols[] = $itemDim['ikey'];
        }
        if ($perUnit) {
            $select[] = 'oi.unit_code';
            $groupCols[] = 'oi.unit_code';
        }

        $sql = 'FROM (SELECT ' . implode(', ', $select) . ',
                        SUM(oi.quantity) AS quantity, SUM(oi.weight_kg) AS weight_kg, SUM(oi.volume_ltr) AS volume_ltr,
                        SUM(oi.taxable_amount) AS taxable_amount,
                        SUM(oi.cgst_amount + oi.sgst_amount + oi.igst_amount + oi.cess_amount) AS tax_amount,
                        SUM(oi.line_total) AS line_total
                   FROM order_items oi
                   JOIN orders o ON o.id = oi.order_id
                   LEFT JOIN products p ON p.id = oi.product_id
                   LEFT JOIN categories c ON c.id = p.category_id
                   LEFT JOIN brands b ON b.id = p.brand_id
                  WHERE ' . implode(' AND ', $inner) . '
                  GROUP BY ' . implode(', ', $groupCols) . ') m
               JOIN orders o ON o.id = m.order_id
               JOIN retailers r ON r.id = o.retailer_id
               LEFT JOIN routes rt ON rt.id = r.route_id
               LEFT JOIN areas a ON a.id = rt.area_id
               ' . self::STATE_JOIN . '
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users su ON su.id = se.user_id'
            . ($outer === [] ? '' : ' WHERE ' . implode(' AND ', $outer));

        return [$sql, $params];
    }

    /** OR within one filter; "Unassigned" matches a missing value. */
    private static function inClause(string $col, array $values, array &$params, int &$n): string
    {
        $parts = [];
        $named = [];
        foreach ($values as $v) {
            if ($v === self::UNASSIGNED) {
                $parts[] = "$col IS NULL" . (str_starts_with($col, 'r.shop_type') || str_starts_with($col, 'ra.') ? " OR $col = ''" : '');
                continue;
            }
            $p = 'f' . $n++;
            $params[$p] = $v;
            $named[] = ":$p";
        }
        if ($named !== []) {
            $parts[] = "$col IN (" . implode(', ', $named) . ')';
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    private static function presentRow(array $f, string $key, array $row): array
    {
        $dimension = $f['dimension'];
        $name = (string) ($row['grp_name'] ?? 'Unassigned');
        $detail = $row['grp_detail'] !== null ? (string) $row['grp_detail'] : null;
        $label = $name;
        $periodStart = $periodEnd = null;

        if ($key === self::UNASSIGNED) {
            $label = $name = 'Unassigned';
        } elseif ($dimension === 'date') {
            $periodStart = $periodEnd = $key;
            $label = (new \DateTimeImmutable($key))->format('d M Y (D)');
        } elseif ($dimension === 'week') {
            $start = new \DateTimeImmutable($key);
            $end = $start->modify('+6 days');
            $periodStart = $key;
            $periodEnd = $end->format('Y-m-d');
            $label = $start->format('d M Y') . ' – ' . $end->format('d M Y');
            // A week cut by the selected range says which days it actually covers.
            $clipFrom = max($periodStart, $f['from']);
            $clipTo = min($periodEnd, $f['to']);
            if ($clipFrom !== $periodStart || $clipTo !== $periodEnd) {
                $detail = 'Only ' . (new \DateTimeImmutable($clipFrom))->format('d M') . ' – ' . (new \DateTimeImmutable($clipTo))->format('d M Y') . ' in range';
            }
        } elseif ($dimension === 'month') {
            $start = new \DateTimeImmutable($key . '-01');
            $periodStart = $start->format('Y-m-d');
            $periodEnd = $start->format('Y-m-t');
            $label = $start->format('F Y');
        } elseif ($dimension === 'state') {
            $detail = CaSalesExportProfile::gstStateName($key);
        }

        return [
            'key' => $key,
            'name' => $label,
            'detail' => $detail,
            'status' => $row['grp_status'] ?? null,
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
        ];
    }

    /** Time groupings read chronologically; every other grouping is ranked by the chosen measure (largest first). */
    private static function sortRows(array &$rows, array $f): void
    {
        $metric = $f['metric'];
        if (!empty(self::DIMENSIONS[$f['dimension']]['time'])) {
            usort($rows, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));

            return;
        }
        usort($rows, static fn (array $a, array $b): int =>
            [$b[$metric], strcasecmp($a['name'], $b['name']), $a['key']] <=> [$a[$metric], 0, $b['key']]);
    }

    // ------------------------------------------------------------------ option lists and labels

    /**
     * One page of options for a filter selector. Searches the WHOLE list on the server (not only what was loaded),
     * includes inactive and deleted records (labelled) because their past sales are still reportable, and is scoped to
     * the caller: a company sees only its own records; a salesperson sees only themself as salesperson, and only the
     * shops assigned to them or that they have sold to.
     *
     * @return array<string,mixed>
     */
    public static function options(string $type, string $search, int $page, int $perPage): array
    {
        self::requireReader();
        $def = self::filterByType($type);
        $search = trim(mb_substr($search, 0, 60));
        $perPage = max(1, min(self::MAX_OPTIONS_PER_PAGE, $perPage));
        $page = max(1, $page);

        [$sql, $params, $cols, $order] = self::optionSource($type);
        $where = [];
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $or = [];
            foreach ($cols['search'] as $i => $col) {
                $or[] = "$col LIKE :s$i";
                $params["s$i"] = $like;
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        $whereSql = $where === [] ? '' : (str_contains($sql, ' WHERE ') ? ' AND ' : ' WHERE ') . implode(' AND ', $where);

        // The "Unassigned" choice (sales with no category/brand/area/…) is listed first when it fits the search.
        $withUnassigned = $def['nullable'] && !($type === 'salesExecutive' && Auth::role() === 'SALES_EXECUTIVE')
            && ($search === '' || stripos('unassigned', $search) !== false);

        $total = (int) Database::scalar("SELECT COUNT(*) FROM (SELECT {$cols['id']} AS id $sql$whereSql GROUP BY {$cols['id']}) x", $params);
        $offset = ($page - 1) * $perPage;
        $rows = Database::select(
            "SELECT {$cols['id']} AS id, MAX({$cols['label']}) AS label, MAX({$cols['detail']}) AS detail,
                    MAX({$cols['status']}) AS status, MAX({$cols['extra']}) AS extra
               $sql$whereSql
              GROUP BY {$cols['id']}
              ORDER BY $order
              LIMIT $perPage OFFSET $offset",
            $params
        );
        $items = array_map(static fn (array $r): array => self::presentOption($type, $r), $rows);
        if ($withUnassigned && $page === 1) {
            array_unshift($items, ['id' => self::UNASSIGNED, 'label' => 'Unassigned', 'detail' => 'Sales with no ' . strtolower($def['label']), 'status' => null]);
        }

        return [
            'type' => $type,
            'items' => $items,
            'total' => $total + ($withUnassigned ? 1 : 0),
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => max(1, (int) ceil($total / $perPage)),
            'search' => $search,
        ];
    }

    /**
     * Labels for selected values (chips, the report's echo, the downloads). A value outside the caller's scope or company
     * is returned with found=false and no name — it can still be removed, and it matches no sales.
     *
     * @param list<string> $values
     * @return list<array<string,mixed>>
     */
    public static function labels(string $type, array $values): array
    {
        self::requireReader();
        $def = self::filterByType($type);
        $values = array_values(array_unique(array_slice($values, 0, self::MAX_VALUES_PER_FILTER)));
        if ($values === []) {
            return [];
        }
        [$sql, $params, $cols] = self::optionSource($type);
        $named = [];
        foreach (array_values(array_filter($values, static fn (string $v): bool => $v !== self::UNASSIGNED)) as $i => $v) {
            $params["v$i"] = $v;
            $named[] = ":v$i";
        }
        $found = [];
        if ($named !== []) {
            $rows = Database::select(
                "SELECT {$cols['id']} AS id, MAX({$cols['label']}) AS label, MAX({$cols['detail']}) AS detail,
                        MAX({$cols['status']}) AS status, MAX({$cols['extra']}) AS extra
                   $sql" . (str_contains($sql, ' WHERE ') ? ' AND ' : ' WHERE ') . "{$cols['id']} IN (" . implode(', ', $named) . ")
                  GROUP BY {$cols['id']}",
                $params
            );
            foreach ($rows as $r) {
                $found[(string) $r['id']] = self::presentOption($type, $r);
            }
        }

        $out = [];
        foreach ($values as $v) {
            if ($v === self::UNASSIGNED) {
                $out[] = ['id' => $v, 'label' => 'Unassigned', 'detail' => null, 'status' => null, 'found' => true];
            } elseif (isset($found[$v])) {
                $out[] = $found[$v] + ['found' => true];
            } else {
                $out[] = ['id' => $v, 'label' => $def['id'] ? 'Not available' : $v, 'detail' => null, 'status' => null, 'found' => false];
            }
        }

        return $out;
    }

    /** @return list<array{param:string,type:string,label:string,values:list<array<string,mixed>>}> */
    public static function describeFilters(array $filters): array
    {
        $out = [];
        foreach (self::FILTERS as $param => $def) {
            if (!empty($filters[$param])) {
                $out[] = ['param' => $param, 'type' => $def['type'], 'label' => $def['label'], 'values' => self::labels($def['type'], $filters[$param])];
            }
        }

        return $out;
    }

    /**
     * @return array{0:string,1:array<string,string>,2:array<string,mixed>,3:string} FROM/WHERE, params, column expressions, ORDER BY
     */
    private static function optionSource(string $type): array
    {
        $params = ['t' => Auth::tenantId()];
        $isSe = Auth::role() === 'SALES_EXECUTIVE';
        $statusOf = static fn (string $alias): string =>
            "CASE WHEN $alias.deleted_at IS NOT NULL THEN 'deleted' WHEN $alias.is_active = 0 THEN 'inactive' ELSE 'active' END";
        // A salesperson's shops: assigned to them now, or sold by them at any time.
        $shopScope = '';
        if ($isSe && in_array($type, ['retailer', 'shopType', 'state'], true)) {
            $params['se1'] = $params['se2'] = Auth::salesExecutiveId() ?? '__none__';
            $shopScope = ' AND (r.sales_executive_id = :se1 OR EXISTS (SELECT 1 FROM orders os WHERE os.retailer_id = r.id AND os.sales_executive_id = :se2))';
        }
        $source = match ($type) {
            'retailer' => ["FROM retailers r WHERE r.tenant_id = :t$shopScope",
                ['id' => 'r.id', 'label' => 'r.shop_name', 'detail' => 'r.code', 'extra' => 'r.owner_name', 'status' => $statusOf('r'),
                 'search' => ['r.shop_name', 'r.code', 'r.owner_name']]],
            'product' => ['FROM products p WHERE p.tenant_id = :t',
                ['id' => 'p.id', 'label' => 'p.name', 'detail' => 'p.sku', 'extra' => 'NULL', 'status' => $statusOf('p'),
                 'search' => ['p.name', 'p.sku']]],
            'category' => ['FROM categories c WHERE c.tenant_id = :t',
                ['id' => 'c.id', 'label' => 'c.name', 'detail' => 'c.code', 'extra' => 'NULL', 'status' => $statusOf('c'),
                 'search' => ['c.name', 'c.code']]],
            'brand' => ['FROM brands b WHERE b.tenant_id = :t',
                ['id' => 'b.id', 'label' => 'b.name', 'detail' => 'b.code', 'extra' => 'NULL', 'status' => $statusOf('b'),
                 'search' => ['b.name', 'b.code']]],
            'area' => ['FROM areas a WHERE a.tenant_id = :t',
                ['id' => 'a.id', 'label' => 'a.name', 'detail' => 'a.code', 'extra' => 'a.city', 'status' => $statusOf('a'),
                 'search' => ['a.name', 'a.code', 'a.city']]],
            'route' => ['FROM routes rt LEFT JOIN areas a ON a.id = rt.area_id WHERE rt.tenant_id = :t',
                ['id' => 'rt.id', 'label' => 'rt.name', 'detail' => 'rt.code', 'extra' => 'a.name', 'status' => $statusOf('rt'),
                 'search' => ['rt.name', 'rt.code', 'a.name']]],
            'salesExecutive' => ['FROM sales_executives se JOIN users su ON su.id = se.user_id WHERE se.tenant_id = :t'
                    . ($isSe ? ' AND se.id = :se_self' : ''),
                ['id' => 'se.id', 'label' => 'su.name', 'detail' => 'se.employee_code', 'extra' => 'NULL',
                 'status' => "CASE WHEN se.deleted_at IS NOT NULL THEN 'deleted' WHEN se.is_active = 0 OR su.status = 'SUSPENDED' THEN 'inactive' ELSE 'active' END",
                 'search' => ['su.name', 'se.employee_code']]],
            'shopType' => ["FROM retailers r WHERE r.tenant_id = :t AND r.shop_type IS NOT NULL AND r.shop_type <> ''$shopScope",
                ['id' => 'r.shop_type', 'label' => 'r.shop_type', 'detail' => 'NULL', 'extra' => 'NULL', 'status' => "'active'",
                 'search' => ['r.shop_type']]],
            'state' => ['FROM retailers r ' . self::STATE_JOIN . " WHERE r.tenant_id = :t AND ra.state_code IS NOT NULL AND ra.state_code <> ''$shopScope",
                ['id' => 'ra.state_code', 'label' => 'ra.state_code', 'detail' => 'NULL', 'extra' => 'NULL', 'status' => "'active'",
                 'search' => ['ra.state_code']]],
            default => throw HttpException::validation(['type' => ['Unknown filter.']]),
        };
        if ($type === 'salesExecutive' && $isSe) {
            $params['se_self'] = Auth::salesExecutiveId() ?? '__none__';
        }
        [$sql, $cols] = $source;
        // Active records first, then inactive/deleted, each alphabetically.
        $order = 'MIN(CASE WHEN ' . $cols['status'] . " = 'active' THEN 0 ELSE 1 END) ASC, MAX({$cols['label']}) ASC, id ASC";

        return [$sql, $params, $cols, $order];
    }

    private static function presentOption(string $type, array $r): array
    {
        $detail = $r['detail'] !== null ? (string) $r['detail'] : null;
        $extra = $r['extra'] !== null && $r['extra'] !== '' ? (string) $r['extra'] : null;
        $label = (string) $r['label'];
        if ($type === 'retailer' && $extra !== null) {
            $detail = trim(($detail ?? '') . ' · ' . $extra, ' ·');
        } elseif (in_array($type, ['area', 'route'], true) && $extra !== null) {
            $detail = trim(($detail ?? '') . ' · ' . $extra, ' ·');
        } elseif ($type === 'state') {
            $detail = CaSalesExportProfile::gstStateName($label);
        }

        return ['id' => (string) $r['id'], 'label' => $label, 'detail' => $detail, 'status' => $r['status'] ?? null];
    }

    private static function filterByType(string $type): array
    {
        foreach (self::FILTERS as $def) {
            if ($def['type'] === $type) {
                return $def;
            }
        }
        throw HttpException::validation(['type' => ['Unknown filter.']]);
    }

    // ------------------------------------------------------------------ helpers

    /** Admin and salesperson (the page's roles); everyone else is refused here too, not only by the route. */
    private static function requireReader(): void
    {
        Auth::requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE');
    }

    private static function today(): \DateTimeImmutable
    {
        return self::now()->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ))->setTime(0, 0);
    }

    private static function now(): \DateTimeImmutable
    {
        return self::$now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private static function ist(string $expr): string
    {
        return str_replace('%IST%', self::IST, $expr);
    }

    private static function isDate(string $v): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[1] >= 2000 && (int) $m[1] <= 2100;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? trim($v) : '';
    }

    /**
     * Accepts ?x[]=a&x[]=b or ?x=a,b (IDs never contain commas; shop types are sent as x[]).
     *
     * @return list<string>
     */
    private static function listParam(mixed $v): array
    {
        if (is_string($v)) {
            $v = $v === '' ? [] : explode(',', $v);
        }
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return array_values(array_unique($out));
    }

    /** A line saved without a unit is shown as "—", never merged into another unit. */
    private static function unit(mixed $code): string
    {
        return $code === null || $code === '' ? '—' : (string) $code;
    }

    private static function n(mixed $v, int $decimals): float
    {
        return round((float) ($v ?? 0), $decimals);
    }
}
