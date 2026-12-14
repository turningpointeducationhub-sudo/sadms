<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Domain\OrderStatus;
use App\Domain\RetailerExposure;
use App\Domain\Stock;

/**
 * Dashboards.
 *
 * Every tile is a database aggregate, never "fetch all orders and reduce in
 * PHP". That distinction is invisible at 200 orders and fatal at 200,000 —
 * this is the most-requested endpoint in the system and must stay an index
 * scan.
 */
final class DashboardController
{
    /** Scope every figure to the caller's own book when they are an executive. */
    private function scope(string $alias = 'o'): array
    {
        return Auth::orderScope($alias);
    }

    public function summary(Request $request): never
    {
        [$scope, $scopeParams] = $this->scope();
        $tenant = Auth::tenantId();
        $p = ['t' => $tenant] + $scopeParams;

        $fulfilled = "'" . implode("','", OrderStatus::FULFILLED) . "'";

        $today = Clock::businessDate();
        $monthStart = Clock::monthStart();
        $nextMonth = Clock::monthStart('+1 month');

        // The comparable slice of last month. Month-to-date has to be compared
        // against month-to-date: measuring two days of trade against a full
        // previous month renders a -99% crash arrow on the 2nd of every month,
        // which is true and useless.
        $daysElapsed = (int) Clock::businessDate('j');
        $prevStart = Clock::monthStart('-1 month');
        $prevDays = (int) date('t', strtotime($prevStart));
        $prevEnd = date('Y-m-d', strtotime($prevStart . ' +' . min($daysElapsed, $prevDays) . ' days'));

        // order_date and approved_at are stored in UTC; the dates above are business (IST) dates. Compare against
        // the UTC moment each IST day starts, so 00:00-05:30 IST lands on the right day (2026-12-14, doc review
        // point 8).
        $todayStartUtc = Clock::businessDayStartUtc($today);
        $tomorrowStartUtc = Clock::businessDayStartUtc(Clock::businessDate('Y-m-d', '+1 day'));
        $monthStartUtc = Clock::businessDayStartUtc($monthStart);
        $nextMonthUtc = Clock::businessDayStartUtc($nextMonth);
        $prevStartUtc = Clock::businessDayStartUtc($prevStart);
        $prevEndUtc = Clock::businessDayStartUtc($prevEnd);

        $agg = static fn (string $where, array $extra = []) => Database::selectOne(
            "SELECT COUNT(*) AS orders,
                    COALESCE(SUM(o.total_amount),0)    AS revenue,
                    COALESCE(SUM(o.total_weight_kg),0) AS weight,
                    COALESCE(SUM(o.total_quantity),0)  AS units
               FROM orders o
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL $where",
            $extra
        );

        $todaySales = $agg("AND o.status IN ($fulfilled) AND o.order_date >= :a AND o.order_date < :b $scope",
            $p + ['a' => $todayStartUtc, 'b' => $tomorrowStartUtc]);
        $monthSales = $agg("AND o.status IN ($fulfilled) AND o.order_date >= :a AND o.order_date < :b $scope",
            $p + ['a' => $monthStartUtc, 'b' => $nextMonthUtc]);
        $prevSales = $agg("AND o.status IN ($fulfilled) AND o.order_date >= :a AND o.order_date < :b $scope",
            $p + ['a' => $prevStartUtc, 'b' => $prevEndUtc]);
        $lifetime = $agg("AND o.status IN ($fulfilled) $scope", $p);

        $count = static fn (string $where, array $extra = []) => (int) Database::scalar(
            "SELECT COUNT(*) FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL $where", $extra);

        $todayOrders = $count("AND o.order_date >= :a AND o.order_date < :b $scope",
            $p + ['a' => $todayStartUtc, 'b' => $tomorrowStartUtc]);
        $monthOrders = $count("AND o.order_date >= :a AND o.order_date < :b $scope",
            $p + ['a' => $monthStartUtc, 'b' => $nextMonthUtc]);

        /*
         * POs approved this month, keyed on approved_at rather than current
         * status. Status would be the wrong test: an order approved on the 3rd
         * and delivered on the 5th is no longer APPROVED, yet it certainly was
         * approved this month.
         */
        $approved = Database::selectOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(total_amount),0) AS value,
                    COALESCE(SUM(total_weight_kg),0) AS weight
               FROM orders o
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL
                AND o.approved_at >= :a AND o.approved_at < :b $scope",
            $p + ['a' => $monthStartUtc, 'b' => $nextMonthUtc]
        );

        $prevApproved = $count("AND o.approved_at >= :a AND o.approved_at < :b $scope",
            $p + ['a' => $prevStartUtc, 'b' => $prevEndUtc]);

        $retailerScope = Auth::role() === 'SALES_EXECUTIVE'
            ? ['AND sales_executive_id = :e', ['e' => Auth::salesExecutiveId() ?? '__none__']]
            : ['', []];

        Response::json([
            'today' => [
                'ordersReceived' => $todayOrders,
                'ordersBilled' => (int) $todaySales['orders'],
                'sales' => (float) $todaySales['revenue'],
                'weightKg' => (float) $todaySales['weight'],
                'units' => (float) $todaySales['units'],
            ],
            'month' => [
                'ordersReceived' => $monthOrders,
                'ordersBilled' => (int) $monthSales['orders'],
                'sales' => (float) $monthSales['revenue'],
                'weightKg' => (float) $monthSales['weight'],
                'units' => (float) $monthSales['units'],
            ],
            'lifetime' => [
                'orders' => (int) $lifetime['orders'],
                'revenue' => (float) $lifetime['revenue'],
                'weightKg' => (float) $lifetime['weight'],
                'units' => (float) $lifetime['units'],
            ],
            'orderStatus' => [
                'pending' => $count("AND o.status = 'PENDING' $scope", $p),
                'approved' => $count("AND o.status = 'APPROVED' $scope", $p),
                'delivered' => $count("AND o.status = 'DELIVERED' $scope", $p),
                'cancelled' => $count("AND o.status IN ('CANCELLED','REJECTED') $scope", $p),
            ],
            'approvedPurchaseOrders' => [
                'count' => (int) $approved['n'],
                'value' => (float) $approved['value'],
                'weightKg' => (float) $approved['weight'],
                'awaitingPack' => $count("AND o.status = 'APPROVED' $scope", $p),
            ],
            'retailers' => (int) Database::scalar(
                'SELECT COUNT(*) FROM retailers WHERE tenant_id = :t AND deleted_at IS NULL AND is_active = 1 '
                . $retailerScope[0], ['t' => $tenant] + $retailerScope[1]),
            'products' => [
                'active' => (int) Database::scalar(
                    'SELECT COUNT(*) FROM products WHERE tenant_id = :t AND deleted_at IS NULL AND is_active = 1', ['t' => $tenant]),
                'total' => (int) Database::scalar(
                    'SELECT COUNT(*) FROM products WHERE tenant_id = :t AND deleted_at IS NULL', ['t' => $tenant]),
                'lowStock' => (int) Database::scalar(
                    'SELECT COUNT(*) FROM products p WHERE p.tenant_id = :t AND p.deleted_at IS NULL AND p.is_active = 1
                       AND p.reorder_level > 0 AND (p.stock_qty - ' . Stock::committedSql('p') . ') <= p.reorder_level', ['t' => $tenant]),
            ],
            'salesExecutives' => [
                'active' => (int) Database::scalar(
                    'SELECT COUNT(*) FROM sales_executives WHERE tenant_id = :t AND deleted_at IS NULL AND is_active = 1', ['t' => $tenant]),
                'total' => (int) Database::scalar(
                    'SELECT COUNT(*) FROM sales_executives WHERE tenant_id = :t AND deleted_at IS NULL', ['t' => $tenant]),
            ],
            // Growth from zero has no percentage — reporting one produces the
            // infinities and 4000% jumps that make a dashboard untrustworthy
            // the first time someone checks the arithmetic.
            'momChange' => [
                'sales' => self::delta((float) $monthSales['revenue'], (float) $prevSales['revenue']),
                'weightKg' => self::delta((float) $monthSales['weight'], (float) $prevSales['weight']),
                'orders' => self::delta((int) $monthSales['orders'], (int) $prevSales['orders']),
                'approvedPurchaseOrders' => self::delta((int) $approved['n'], $prevApproved),
            ],
            'previousMonth' => [
                'sales' => (float) $prevSales['revenue'],
                'weightKg' => (float) $prevSales['weight'],
                'orders' => (int) $prevSales['orders'],
                'approvedPurchaseOrders' => $prevApproved,
            ],
        ]);
    }

    /** The retailer's own home page — not a filtered view of the admin one. */
    public function myOrders(Request $request): never
    {
        $retailerId = Auth::retailerId() ?? '__none__';
        $fulfilled = "'" . implode("','", OrderStatus::FULFILLED) . "'";

        $byStatus = [];
        foreach (Database::select(
            'SELECT status, COUNT(*) AS n FROM orders WHERE retailer_id = :r AND deleted_at IS NULL GROUP BY status',
            ['r' => $retailerId]) as $row) {
            $byStatus[$row['status']] = (int) $row['n'];
        }

        $agg = static fn (string $where, array $p) => Database::selectOne(
            "SELECT COUNT(*) AS orders, COALESCE(SUM(total_amount),0) AS spend,
                    COALESCE(SUM(total_weight_kg),0) AS weight
               FROM orders WHERE retailer_id = :r AND deleted_at IS NULL AND status IN ($fulfilled) $where", $p);

        $month = $agg('AND order_date >= :a', ['r' => $retailerId, 'a' => Clock::businessDayStartUtc(Clock::monthStart())]);
        $lifetime = $agg('', ['r' => $retailerId]);

        $shop = Database::selectOne(
            'SELECT r.shop_name, r.code, r.credit_limit, r.outstanding_amount,
                    se.employee_code, u.name AS exec_name, u.phone AS exec_phone
               FROM retailers r
               LEFT JOIN sales_executives se ON se.id = r.sales_executive_id
               LEFT JOIN users u ON u.id = se.user_id
              WHERE r.id = :r', ['r' => $retailerId]
        ) ?? [];

        $inFlight = array_sum(array_map(
            static fn (string $s): int => $byStatus[$s] ?? 0,
            ['PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY']
        ));

        $limit = (float) ($shop['credit_limit'] ?? 0);
        $outstanding = (float) ($shop['outstanding_amount'] ?? 0);
        // exposure (2026-09-22) — RetailerExposure's own docblock has the full calculation and why. Unlike
        // $outstanding (a lifetime, never-decreasing total of delivered value), this is what the retailer
        // actually still owes right now — 'available'/'usedPercent' below are computed from it, not from
        // the raw column, so this card agrees with the credit-limit gate at OrderService::create().
        $exposure = (float) (RetailerExposure::forRetailer(Auth::tenantId(), $retailerId)['exposure'] ?? $outstanding);

        Response::json([
            'shop' => [
                'name' => $shop['shop_name'] ?? '',
                'code' => $shop['code'] ?? '',
                'salesExecutive' => ($shop['exec_name'] ?? null) === null ? null : [
                    'name' => $shop['exec_name'],
                    'employeeCode' => $shop['employee_code'],
                    'phone' => $shop['exec_phone'],
                ],
            ],
            'orderStatus' => [
                'pending' => $byStatus['PENDING'] ?? 0,
                'approved' => $byStatus['APPROVED'] ?? 0,
                'packed' => $byStatus['PACKED'] ?? 0,
                'dispatched' => $byStatus['DISPATCHED'] ?? 0,
                'outForDelivery' => $byStatus['OUT_FOR_DELIVERY'] ?? 0,
                'delivered' => $byStatus['DELIVERED'] ?? 0,
                'cancelled' => ($byStatus['CANCELLED'] ?? 0) + ($byStatus['REJECTED'] ?? 0),
                'inFlight' => $inFlight,
            ],
            'month' => ['orders' => (int) $month['orders'], 'spend' => (float) $month['spend'], 'weightKg' => (float) $month['weight']],
            'lifetime' => ['orders' => (int) $lifetime['orders'], 'spend' => (float) $lifetime['spend'], 'weightKg' => (float) $lifetime['weight']],
            'credit' => [
                'limit' => $limit,
                'outstanding' => $outstanding,
                // exposure: NEW key (2026-09-22) — its mere presence is what tells a build of this same
                // page "this backend computes available/usedPercent correctly"; see RetailerDashboard.tsx.
                'exposure' => $exposure,
                'available' => max(0, $limit - $exposure),
                'usedPercent' => $limit > 0 ? round($exposure / $limit * 100, 1) : 0,
            ],
            'recentOrders' => array_map(static fn (array $o): array => [
                'id' => $o['id'],
                'orderNumber' => $o['order_number'],
                'status' => $o['status'],
                'orderDate' => $o['order_date'],
                'expectedDate' => $o['expected_date'],
                'totalAmount' => (float) $o['total_amount'],
                'totalWeightKg' => (float) $o['total_weight_kg'],
                'invoiceNumber' => $o['invoice_number'],
            ], Database::select(
                'SELECT o.*, i.invoice_number FROM orders o
                   LEFT JOIN invoices i ON i.order_id = o.id
                  WHERE o.retailer_id = :r AND o.deleted_at IS NULL
                  ORDER BY o.order_date DESC LIMIT 10',
                ['r' => $retailerId])),
        ]);
    }

    public function salesTrend(Request $request): never
    {
        $days = max(7, min(365, (int) $request->query('days', 30)));
        [$scope, $scopeParams] = $this->scope();

        $rows = Database::select(
            "SELECT DATE(CONVERT_TZ(o.order_date, '+00:00', '+05:30')) AS day,
                    COUNT(*) AS orders,
                    COALESCE(SUM(o.total_amount),0) AS revenue,
                    COALESCE(SUM(o.total_weight_kg),0) AS weight
               FROM orders o
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL
                AND o.status NOT IN ('CANCELLED','REJECTED')
                AND o.order_date >= :since $scope
              GROUP BY day ORDER BY day ASC",
            ['t' => Auth::tenantId(), 'since' => Clock::businessDayStartUtc(Clock::businessDate('Y-m-d', '-' . ($days - 1) . ' days'))] + $scopeParams
        );

        $byDay = [];
        foreach ($rows as $row) {
            $byDay[$row['day']] = $row;
        }

        // Gaps filled: a day with no orders must appear as zero, or the chart
        // silently compresses quiet periods and misrepresents the trend.
        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = Clock::businessDate('Y-m-d', "-$i days");
            $row = $byDay[$date] ?? null;

            $series[] = [
                'date' => $date,
                'orders' => (int) ($row['orders'] ?? 0),
                'revenue' => (float) ($row['revenue'] ?? 0),
                'weightKg' => (float) ($row['weight'] ?? 0),
            ];
        }

        Response::json($series);
    }

    public function topPerformers(Request $request): never
    {
        $limit = max(3, min(20, (int) $request->query('limit', 5)));
        [$scope, $scopeParams] = $this->scope();
        $fulfilled = "'" . implode("','", OrderStatus::FULFILLED) . "'";
        $p = ['t' => Auth::tenantId(), 'a' => Clock::businessDayStartUtc(Clock::monthStart())] + $scopeParams;

        $topProducts = Database::select(
            "SELECT oi.product_id, oi.product_name, oi.sku,
                    SUM(oi.quantity) AS quantity, SUM(oi.weight_kg) AS weight, SUM(oi.line_total) AS revenue
               FROM order_items oi JOIN orders o ON o.id = oi.order_id
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.status IN ($fulfilled)
                AND o.order_date >= :a $scope
              GROUP BY oi.product_id, oi.product_name, oi.sku
              ORDER BY revenue DESC LIMIT $limit", $p);

        $topRetailers = Database::select(
            "SELECT o.retailer_id, r.shop_name, r.code, COUNT(*) AS orders,
                    SUM(o.total_amount) AS revenue, SUM(o.total_weight_kg) AS weight
               FROM orders o JOIN retailers r ON r.id = o.retailer_id
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.status IN ($fulfilled)
                AND o.order_date >= :a $scope
              GROUP BY o.retailer_id, r.shop_name, r.code
              ORDER BY revenue DESC LIMIT $limit", $p);

        $topExecutives = Database::select(
            "SELECT o.sales_executive_id, u.name, se.employee_code, COUNT(*) AS orders,
                    SUM(o.total_amount) AS revenue, SUM(o.total_weight_kg) AS weight
               FROM orders o
               JOIN sales_executives se ON se.id = o.sales_executive_id
               JOIN users u ON u.id = se.user_id
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.status IN ($fulfilled)
                AND o.order_date >= :a
              GROUP BY o.sales_executive_id, u.name, se.employee_code
              ORDER BY weight DESC LIMIT $limit", ['t' => Auth::tenantId(), 'a' => Clock::businessDayStartUtc(Clock::monthStart())]);

        $statusBreakdown = Database::select(
            "SELECT o.status, COUNT(*) AS n FROM orders o
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.order_date >= :a $scope
              GROUP BY o.status", $p);

        Response::json([
            'topProducts' => array_map(static fn ($r) => [
                'productId' => $r['product_id'], 'name' => $r['product_name'], 'sku' => $r['sku'],
                'quantity' => (float) $r['quantity'], 'weightKg' => (float) $r['weight'], 'revenue' => (float) $r['revenue'],
            ], $topProducts),
            'topRetailers' => array_map(static fn ($r) => [
                'retailerId' => $r['retailer_id'], 'shopName' => $r['shop_name'], 'code' => $r['code'],
                'city' => '', 'orders' => (int) $r['orders'], 'revenue' => (float) $r['revenue'], 'weightKg' => (float) $r['weight'],
            ], $topRetailers),
            'topExecutives' => array_map(static fn ($r) => [
                'salesExecutiveId' => $r['sales_executive_id'], 'name' => $r['name'], 'employeeCode' => $r['employee_code'],
                'orders' => (int) $r['orders'], 'revenue' => (float) $r['revenue'], 'weightKg' => (float) $r['weight'],
            ], $topExecutives),
            'statusBreakdown' => array_map(static fn ($r) => ['status' => $r['status'], 'count' => (int) $r['n']], $statusBreakdown),
        ]);
    }

    public function targetProgress(Request $request): never
    {
        $where = Auth::role() === 'SALES_EXECUTIVE' ? 'AND t.sales_executive_id = :e' : '';
        $params = ['tenant' => Auth::tenantId()];
        if ($where !== '') {
            $params['e'] = Auth::salesExecutiveId() ?? '__none__';
        }

        $rows = Database::select(
            "SELECT t.*, u.name AS executive_name, se.employee_code
               FROM targets t
               JOIN sales_executives se ON se.id = t.sales_executive_id
               JOIN users u ON u.id = se.user_id
              WHERE t.tenant_id = :tenant AND t.period_start <= CURDATE() AND t.period_end >= CURDATE() $where
              ORDER BY t.period ASC", $params);

        Response::json(array_map(static function (array $t): array {
            $target = (float) $t['target_value'];
            $achieved = (float) $t['achieved_value'];
            $percent = $target > 0 ? round($achieved / $target * 100, 1) : 0.0;

            $start = strtotime($t['period_start']);
            $end = strtotime($t['period_end'] . ' 23:59:59');
            $elapsed = max(1, time() - $start);
            $fraction = min(1, $elapsed / max(1, $end - $start));
            $projected = $fraction > 0 ? $achieved / $fraction : 0;

            return [
                'id' => $t['id'],
                'period' => $t['period'],
                'metric' => $t['metric'],
                'salesExecutiveId' => $t['sales_executive_id'],
                'salesExecutiveName' => $t['executive_name'],
                'employeeCode' => $t['employee_code'],
                'periodStart' => $t['period_start'],
                'periodEnd' => $t['period_end'],
                'targetValue' => $target,
                'achievedValue' => $achieved,
                'remaining' => max(0, $target - $achieved),
                'achievementPercent' => $percent,
                'projectedValue' => round($projected, 3),
                'projectedPercent' => $target > 0 ? round($projected / $target * 100, 1) : 0.0,
                'onTrack' => $projected >= $target,
                'incentiveAmount' => (float) $t['incentive_amount'],
                // Payable only once the target is genuinely met — no pro-rata.
                'incentiveEarned' => $percent >= 100 ? (float) $t['incentive_amount'] : 0.0,
            ];
        }, $rows));
    }

    private static function delta(float $current, float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }
}
