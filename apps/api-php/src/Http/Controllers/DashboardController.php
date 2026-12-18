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

    /**
     * The instant the dashboard treats as "now". Always the real clock in production: nothing in src/ sets this; only
     * the test router pins it (through reflection) to rehearse IST midnights at month ends, December–January and
     * February in leap years.
     */
    private static ?\DateTimeImmutable $now = null;

    private static function businessNow(): \DateTimeImmutable
    {
        return (self::$now ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ));
    }

    /** 00:00 IST at the start of business date $date ('Y-m-d'), as the UTC value stored timestamps are compared with. */
    private static function istStartUtc(string $date): string
    {
        return (new \DateTimeImmutable($date . ' 00:00:00', new \DateTimeZone(Clock::BUSINESS_TZ)))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * The summary's date windows (P24, 2026-10-11): Asia/Kolkata business boundaries converted to UTC, each a
     * half-open range [start, next period's start) on the raw column. order_date and approved_at are stored in UTC, so
     * comparing them with a bare 'Y-m-01' put every month boundary at 05:30 IST; anything between 00:00 and 05:30 IST
     * on the 1st fell into the previous month.
     *
     * Month arithmetic runs from the 1st ('first day of …'), never from today: Clock::monthStart('-1 month') on the
     * 31st (or 29–31 March) overflows into the CURRENT month, which made the month-on-month comparison measure the
     * month against itself. The comparable slice of last month is unchanged in meaning: its first N days, N = today's
     * day of the month, capped at last month's length.
     *
     * @return array{today: array{0:string,1:string}, month: array{0:string,1:string}, prevSlice: array{0:string,1:string}}
     */
    public static function windows(\DateTimeImmutable $now): array
    {
        $ist = $now->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ));
        $date = static fn (string $modify): string => $ist->modify($modify)->format('Y-m-d');
        $prevFirst = new \DateTimeImmutable($date('first day of last month'), new \DateTimeZone('UTC'));
        $prevSliceDays = min((int) $ist->format('j'), (int) $prevFirst->format('t'));

        return [
            'today' => [self::istStartUtc($ist->format('Y-m-d')), self::istStartUtc($date('+1 day'))],
            'month' => [self::istStartUtc($date('first day of this month')), self::istStartUtc($date('first day of next month'))],
            'prevSlice' => [self::istStartUtc($prevFirst->format('Y-m-d')),
                self::istStartUtc($prevFirst->modify("+$prevSliceDays days")->format('Y-m-d'))],
        ];
    }

    public function summary(Request $request): never
    {
        [$scope, $scopeParams] = $this->scope();
        $tenant = Auth::tenantId();
        $p = ['t' => $tenant] + $scopeParams;

        $fulfilled = "'" . implode("','", OrderStatus::FULFILLED) . "'";

        /*
         * Today is the IST business day, as a UTC range (P24, 2026-10-11). order_date is stored in UTC, so the old
         * `DATE(o.order_date) = <IST date>` test put the day boundary at 05:30 IST: anything placed between 00:00 and
         * 05:30 IST fell outside "today" all day, and after midnight the whole day read 0. Months: see windows().
         * Half-open ranges on the raw columns also keep ix_orders_exec / ix_orders_date / ix_orders_approved usable.
         */
        $w = self::windows(self::businessNow());
        $todayRange = ['ds' => $w['today'][0], 'de' => $w['today'][1]];
        [$monthStart, $nextMonth] = $w['month'];

        // The comparable slice of last month. Month-to-date has to be compared
        // against month-to-date: measuring two days of trade against a full
        // previous month renders a -99% crash arrow on the 2nd of every month,
        // which is true and useless.
        [$prevStart, $prevEnd] = $w['prevSlice'];

        $agg = static fn (string $where, array $extra = []) => Database::selectOne(
            "SELECT COUNT(*) AS orders,
                    COALESCE(SUM(o.total_amount),0)    AS revenue,
                    COALESCE(SUM(o.total_weight_kg),0) AS weight,
                    COALESCE(SUM(o.total_quantity),0)  AS units
               FROM orders o
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL $where",
            $extra
        );

        $todaySales = $agg("AND o.status IN ($fulfilled) AND o.order_date >= :ds AND o.order_date < :de $scope", $p + $todayRange);
        $monthSales = $agg("AND o.status IN ($fulfilled) AND o.order_date >= :a AND o.order_date < :b $scope",
            $p + ['a' => $monthStart, 'b' => $nextMonth]);
        $prevSales = $agg("AND o.status IN ($fulfilled) AND o.order_date >= :a AND o.order_date < :b $scope",
            $p + ['a' => $prevStart, 'b' => $prevEnd]);
        $lifetime = $agg("AND o.status IN ($fulfilled) $scope", $p);

        $count = static fn (string $where, array $extra = []) => (int) Database::scalar(
            "SELECT COUNT(*) FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL $where", $extra);

        $todayOrders = $count("AND o.order_date >= :ds AND o.order_date < :de $scope", $p + $todayRange);

        /*
         * Today's Approved Sales (P24) — executive only. Orders this executive PLACED today (IST) that the office has
         * approved, at their stored total. Attribution is the recorded creator, placed_by_user_id, within the caller's
         * tenant — and nothing else: no territory test. A shop moved to another executive, or an order whose
         * sales_executive_id was later cleared (fk_orders_exec ON DELETE SET NULL), stays credited to whoever placed
         * it; admin-created and retailer-placed orders for the executive's shops were not placed by them and do not
         * count. It returns only a count and a sum of the caller's own orders; access to order details and retailers
         * is unchanged (OrderController / Auth::orderScope). Approval is the PENDING -> APPROVED transition
         * (SUPER_ADMIN only) and every later status is reachable only through it, so FULFILLED means "approved and not
         * since cancelled": packing, dispatch and delivery keep the order counted once; rejected and cancelled drop
         * out. No join, so invoices, payments and delivery attempts cannot repeat a row. Approved order value, not
         * invoiced or collected money.
         */
        $todayApproved = null;
        if (Auth::role() === 'SALES_EXECUTIVE') {
            $row = Database::selectOne(
                "SELECT COUNT(*) AS n, COALESCE(SUM(o.total_amount),0) AS value
                   FROM orders o
                  WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.placed_by_user_id = :placer
                    AND o.status IN ($fulfilled) AND o.order_date >= :ds AND o.order_date < :de",
                ['t' => $tenant, 'placer' => Auth::id()] + $todayRange
            );
            $todayApproved = ['orders' => (int) $row['n'], 'value' => (float) $row['value']];
        }

        /*
         * Today's Bookings (P32) — SUPER_ADMIN (all salespeople; P43 adds the executive's own, below). Every order a salesperson booked today (IST business day) — any
         * salesperson, active or not (OrderController::SALESPERSON_BOOKING_SQL; admin- and retailer-placed orders are
         * excluded) — in every status (cancelled and rejected included: bookings taken, not completed sales), counted
         * once at its saved total_amount (the order's grand total after discount, tax and round-off — not current
         * prices, invoice or payments). The day is order_date, the creation instant (DEFAULT CURRENT_TIMESTAMP(3), UTC,
         * never rewritten), so an older order approved or delivered today does not count. The WHERE clause and the
         * retailers join are exactly GET /orders?bookedOn=<date>&bookedBy=SALES_EXECUTIVE, which the cards open.
         */
        $todayBookings = null;
        if (Auth::role() === 'SUPER_ADMIN') {
            $bookedOn = self::businessNow()->format('Y-m-d');
            [$bs, $be] = Clock::businessDayRangeUtc($bookedOn);
            $row = Database::selectOne(
                'SELECT COUNT(*) AS n, COALESCE(SUM(o.total_amount),0) AS value
                   FROM orders o
                   JOIN retailers r ON r.id = o.retailer_id
                  WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.order_date >= :bs AND o.order_date < :be
                    AND ' . OrderController::SALESPERSON_BOOKING_SQL,
                ['t' => $tenant, 'bs' => $bs, 'be' => $be]
            );
            $todayBookings = ['date' => $bookedOn, 'orders' => (int) $row['n'], 'value' => (float) $row['value']];
        } elseif (Auth::role() === 'SALES_EXECUTIVE') {
            /*
             * P43 — the same two figures for a SALES_EXECUTIVE, limited to the orders THEY booked: the P32 rule
             * (SALESPERSON_BOOKING_SQL), the same IST day on order_date, every status, SUM(total_amount) — plus
             * placed_by_user_id = the signed-in user. The user id and company come from the session (Auth), never
             * from the request, so no parameter can select another executive or company. Attribution is the recorded
             * creator, as in P24 — not retailer assignment or sales_executive_id — so another person's order for the
             * executive's shop is not counted, and a shop moved to someone else keeps its past bookings with whoever
             * booked them. No join: one row per order, so nothing can be counted twice. Only the order's own
             * submission creates a row (submission keys make a retried request return the saved order), so a saved
             * order whose response was lost counts once and an unsent draft does not exist on the server.
             */
            $bookedOn = self::businessNow()->format('Y-m-d');
            [$bs, $be] = Clock::businessDayRangeUtc($bookedOn);
            $row = Database::selectOne(
                'SELECT COUNT(*) AS n, COALESCE(SUM(o.total_amount),0) AS value
                   FROM orders o
                  WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.placed_by_user_id = :placer
                    AND o.order_date >= :bs AND o.order_date < :be
                    AND ' . OrderController::SALESPERSON_BOOKING_SQL,
                ['t' => $tenant, 'placer' => Auth::id(), 'bs' => $bs, 'be' => $be]
            );
            $todayBookings = ['date' => $bookedOn, 'orders' => (int) $row['n'], 'value' => (float) $row['value']];
        }

        $monthOrders = $count("AND o.order_date >= :a AND o.order_date < :b $scope",
            $p + ['a' => $monthStart, 'b' => $nextMonth]);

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
            $p + ['a' => $monthStart, 'b' => $nextMonth]
        );

        $prevApproved = $count("AND o.approved_at >= :a AND o.approved_at < :b $scope",
            $p + ['a' => $prevStart, 'b' => $prevEnd]);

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
            // P24: null for every role except SALES_EXECUTIVE.
            'todayApproved' => $todayApproved,
            // P32/P43: SUPER_ADMIN = all salespeople; SALES_EXECUTIVE = own bookings only; null otherwise.
            'todayBookings' => $todayBookings,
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
        // P24: every read below is restricted to the signed-in retailer AND the caller's tenant (defence in depth —
        // retailer ids are UUIDs, so the figures for a real retailer are unchanged).
        $tenantId = Auth::tenantId();
        $fulfilled = "'" . implode("','", OrderStatus::FULFILLED) . "'";

        $byStatus = [];
        foreach (Database::select(
            'SELECT status, COUNT(*) AS n FROM orders WHERE tenant_id = :t AND retailer_id = :r AND deleted_at IS NULL GROUP BY status',
            ['t' => $tenantId, 'r' => $retailerId]) as $row) {
            $byStatus[$row['status']] = (int) $row['n'];
        }

        $agg = static fn (string $where, array $p) => Database::selectOne(
            "SELECT COUNT(*) AS orders, COALESCE(SUM(total_amount),0) AS spend,
                    COALESCE(SUM(total_weight_kg),0) AS weight
               FROM orders WHERE tenant_id = :t AND retailer_id = :r AND deleted_at IS NULL AND status IN ($fulfilled) $where", $p);

        // This IST month as a UTC range [00:00 IST on the 1st, 00:00 IST on the next 1st) (P24, see windows()); the old
        // bare 'Y-m-01' started the month at 05:30 IST. Statuses, amounts and ownership are unchanged.
        [$monthStart, $nextMonth] = self::windows(self::businessNow())['month'];
        $month = $agg('AND order_date >= :a AND order_date < :b', ['t' => $tenantId, 'r' => $retailerId, 'a' => $monthStart, 'b' => $nextMonth]);
        $lifetime = $agg('', ['t' => $tenantId, 'r' => $retailerId]);

        $shop = Database::selectOne(
            'SELECT r.shop_name, r.code, r.credit_limit, r.outstanding_amount,
                    se.employee_code, u.name AS exec_name, u.phone AS exec_phone
               FROM retailers r
               LEFT JOIN sales_executives se ON se.id = r.sales_executive_id
               LEFT JOIN users u ON u.id = se.user_id
              WHERE r.id = :r AND r.tenant_id = :t', ['r' => $retailerId, 't' => $tenantId]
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
                  WHERE o.tenant_id = :t AND o.retailer_id = :r AND o.deleted_at IS NULL
                  ORDER BY o.order_date DESC LIMIT 10',
                ['t' => $tenantId, 'r' => $retailerId])),
        ]);
    }

    public function salesTrend(Request $request): never
    {
        $days = max(7, min(365, (int) $request->query('days', 30)));
        [$scope, $scopeParams] = $this->scope();

        /*
         * IST business days (P24, 2026-10-11): the window is [00:00 IST of the first day, 00:00 IST tomorrow) in UTC,
         * and each order is bucketed by its IST date — the same CONVERT_TZ-with-offset form IncentiveEngine uses. The
         * old UTC CURDATE()/DATE(order_date) plotted 00:00–05:30 IST orders on the previous day.
         */
        $now = self::businessNow();
        $rows = Database::select(
            "SELECT DATE(CONVERT_TZ(o.order_date, '+00:00', '" . Clock::BUSINESS_OFFSET . "')) AS day,
                    COUNT(*) AS orders,
                    COALESCE(SUM(o.total_amount),0) AS revenue,
                    COALESCE(SUM(o.total_weight_kg),0) AS weight
               FROM orders o
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL
                AND o.status NOT IN ('CANCELLED','REJECTED')
                AND o.order_date >= :a AND o.order_date < :b $scope
              GROUP BY day ORDER BY day ASC",
            ['t' => Auth::tenantId(),
             'a' => self::istStartUtc($now->modify('-' . ($days - 1) . ' days')->format('Y-m-d')),
             'b' => self::istStartUtc($now->modify('+1 day')->format('Y-m-d'))] + $scopeParams
        );

        $byDay = [];
        foreach ($rows as $row) {
            $byDay[$row['day']] = $row;
        }

        // Gaps filled: a day with no orders must appear as zero, or the chart
        // silently compresses quiet periods and misrepresents the trend.
        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = $now->modify("-$i days")->format('Y-m-d');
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
        // This IST month as a UTC range [00:00 IST on the 1st, 00:00 IST on the next 1st) — the same window as Monthly
        // Sale (P24, see windows()); the old bare 'Y-m-01' started the month at 05:30 IST. Only the dates changed:
        // scope, statuses, amounts and ranking are as before.
        [$monthStart, $nextMonth] = self::windows(self::businessNow())['month'];
        $p = ['t' => Auth::tenantId(), 'a' => $monthStart, 'b' => $nextMonth] + $scopeParams;

        $topProducts = Database::select(
            "SELECT oi.product_id, oi.product_name, oi.sku,
                    SUM(oi.quantity) AS quantity, SUM(oi.weight_kg) AS weight, SUM(oi.line_total) AS revenue
               FROM order_items oi JOIN orders o ON o.id = oi.order_id
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.status IN ($fulfilled)
                AND o.order_date >= :a AND o.order_date < :b $scope
              GROUP BY oi.product_id, oi.product_name, oi.sku
              ORDER BY revenue DESC LIMIT $limit", $p);

        $topRetailers = Database::select(
            "SELECT o.retailer_id, r.shop_name, r.code, COUNT(*) AS orders,
                    SUM(o.total_amount) AS revenue, SUM(o.total_weight_kg) AS weight
               FROM orders o JOIN retailers r ON r.id = o.retailer_id
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.status IN ($fulfilled)
                AND o.order_date >= :a AND o.order_date < :b $scope
              GROUP BY o.retailer_id, r.shop_name, r.code
              ORDER BY revenue DESC LIMIT $limit", $p);

        $topExecutives = Database::select(
            "SELECT o.sales_executive_id, u.name, se.employee_code, COUNT(*) AS orders,
                    SUM(o.total_amount) AS revenue, SUM(o.total_weight_kg) AS weight
               FROM orders o
               JOIN sales_executives se ON se.id = o.sales_executive_id
               JOIN users u ON u.id = se.user_id
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.status IN ($fulfilled)
                AND o.order_date >= :a AND o.order_date < :b
              GROUP BY o.sales_executive_id, u.name, se.employee_code
              ORDER BY weight DESC LIMIT $limit", ['t' => Auth::tenantId(), 'a' => $monthStart, 'b' => $nextMonth]);

        $statusBreakdown = Database::select(
            "SELECT o.status, COUNT(*) AS n FROM orders o
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.order_date >= :a AND o.order_date < :b $scope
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
        // Current targets by the business (IST) date, not the database's UTC CURDATE() (2026-12-18 bug check).
        $today = Clock::businessDate();
        $params = ['tenant' => Auth::tenantId(), 'today_a' => $today, 'today_b' => $today];
        if ($where !== '') {
            $params['e'] = Auth::salesExecutiveId() ?? '__none__';
        }

        $rows = Database::select(
            "SELECT t.*, u.name AS executive_name, se.employee_code
               FROM targets t
               JOIN sales_executives se ON se.id = t.sales_executive_id
               JOIN users u ON u.id = se.user_id
              WHERE t.tenant_id = :tenant AND t.period_start <= :today_a AND t.period_end >= :today_b $where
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
