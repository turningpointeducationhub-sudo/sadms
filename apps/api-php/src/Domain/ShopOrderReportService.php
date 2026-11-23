<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Clock;
use App\Support\Money;
use App\Support\Uuid;

/**
 * P29 — Shop-wise Order Report: every order one shop placed in a date range (or one calendar month), with a summary
 * and the order lines. The screen and both Excel downloads read through THIS class only, so they can never define
 * the report differently.
 *
 * Read-only. Nothing here writes to any table — no audit row, no export history. SUPER_ADMIN only (re-checked here,
 * not only in routes.php), tenant from the session only; a shop id from another tenant is "not found".
 *
 * Definitions (also printed on screen and in both workbooks — keep the wording in sync with DATE_BASIS/VALUE_BASIS):
 *  - Date basis: orders.order_date, the moment the order was placed. Stored in UTC; the selected dates are business
 *    (Asia/Kolkata) dates, converted to a half-open UTC range [from 00:00 IST, day after "to" 00:00 IST), so the
 *    whole end date is included and an order placed at 00:30 IST lands on the right day. Not invoice, dispatch or
 *    delivery date. (The older Orders list / Order Summary filters compare the UTC column with IST dates directly;
 *    this report deliberately does not.)
 *  - Order value: orders.total_amount as recorded on the order (rates, discount, GST and round-off frozen when the
 *    order was placed or a rate change was approved). Never recomputed from current product prices or tax rates.
 *    Not revenue, not money due: no payments, credit notes, refunds or delivery shortfalls are applied.
 *  - Cancelled and Rejected orders are counted and valued separately and are excluded from "Order value".
 *  - Counts come from the orders table alone (one row per order); line data is read separately, so joining lines
 *    can never multiply an order's count or total.
 */
final class ShopOrderReportService
{
    /** Display order; equals the orders.status enum and OrderStatus::TRANSITIONS keys. */
    public const STATUSES = ['PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED'];

    /** Shown separately and left out of "Order value". */
    public const EXCLUDED_FROM_VALUE = ['CANCELLED', 'REJECTED'];

    public const DATE_BASIS = 'Date basis: order placed date (order date), in India time (Asia/Kolkata). Not invoice, dispatch or delivery date. Both the From and To dates are included in full.';

    public const VALUE_BASIS = 'Order value = recorded order totals (as placed, incl. GST and round-off) of orders that are not Cancelled or Rejected. Cancelled and Rejected orders are counted and valued separately. This is an order report: it is not revenue or money due — payments, credit notes, refunds and delivery shortfalls are not applied.';

    public const MAX_RANGE_DAYS = 366;

    /** Rows fetched per query while exporting (keyset pagination, never OFFSET). */
    public const CHUNK = 500;

    /** Refused with a clear message, never silently cut — same discipline as OrderExportController::MAX_ORDERS. */
    public const MAX_EXPORT_ORDERS = 5000;
    public const MAX_EXPORT_ITEMS = 40000;

    public const MAX_PER_PAGE = 100;

    private const ORDER_COLUMNS = '
        o.id, o.order_number, o.order_date, o.status, o.source, o.item_count,
        o.subtotal, o.discount_amount, o.taxable_amount,
        (o.cgst_amount + o.sgst_amount + o.igst_amount + o.cess_amount) AS tax_amount,
        o.round_off, o.total_amount, o.cancelled_at,
        u.name AS executive_name, se.employee_code, pu.name AS placed_by_name';

    private const ORDER_JOINS = '
          FROM orders o
          LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
          LEFT JOIN users u ON u.id = se.user_id
          LEFT JOIN users pu ON pu.id = o.placed_by_user_id';

    /**
     * Shops for the selector: active, inactive and deleted (their orders are still history), matched on name or
     * code, always with the code so two shops with the same name can be told apart. With $shopId: that one shop
     * of the caller's company (or none) — so the screen can show the selected shop even when its filters are rejected.
     *
     * @return list<array<string,mixed>>
     */
    public static function searchShops(string $search, int $limit = 20, ?string $shopId = null): array
    {
        Auth::requireRole('SUPER_ADMIN');

        if ($shopId !== null) {
            if (!Uuid::isValid($shopId)) {
                throw HttpException::validation(['shopId' => ['Invalid shop.']]);
            }
            $row = Database::selectOne(
                'SELECT id, shop_name, code, owner_name, is_active, deleted_at FROM retailers WHERE id = :id AND tenant_id = :t',
                ['id' => $shopId, 't' => Auth::tenantId()]
            );

            return $row === null ? [] : [self::presentShop($row)];
        }

        $search = trim(mb_substr($search, 0, 60));
        $limit = max(1, min(50, $limit));
        $where = 'r.tenant_id = :t';
        $params = ['t' => Auth::tenantId()];

        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (r.shop_name LIKE :s0 OR r.code LIKE :s1 OR r.owner_name LIKE :s2)';
            $params += ['s0' => $like, 's1' => $like, 's2' => $like];
        }

        $rows = Database::select(
            "SELECT r.id, r.shop_name, r.code, r.owner_name, r.is_active, r.deleted_at
               FROM retailers r
              WHERE $where
              ORDER BY (r.deleted_at IS NULL) DESC, r.is_active DESC, r.shop_name ASC, r.code ASC
              LIMIT $limit",
            $params
        );

        return array_map(static fn (array $r): array => self::presentShop($r), $rows);
    }

    /**
     * The shop selector's list (P29a): EVERY shop of the caller's company — active, inactive and deleted (labelled) — in
     * alphabetical order (name, then code, then id, so pages are stable), one page at a time with the total, optionally
     * narrowed by a search over name, code and owner across the whole company. Independent of any report filter: a shop
     * with no orders in the selected period or status is still listed.
     *
     * @return array{items: list<array<string,mixed>>, total: int, page: int, perPage: int, totalPages: int, search: string}
     */
    public static function shopsPage(string $search, int $page, int $perPage): array
    {
        Auth::requireRole('SUPER_ADMIN');

        $search = trim(mb_substr($search, 0, 60));
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, $page);
        $where = 'r.tenant_id = :t';
        $params = ['t' => Auth::tenantId()];
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (r.shop_name LIKE :s0 OR r.code LIKE :s1 OR r.owner_name LIKE :s2)';
            $params += ['s0' => $like, 's1' => $like, 's2' => $like];
        }

        $total = (int) Database::scalar("SELECT COUNT(*) FROM retailers r WHERE $where", $params);
        $offset = ($page - 1) * $perPage;
        $rows = Database::select(
            "SELECT r.id, r.shop_name, r.code, r.owner_name, r.is_active, r.deleted_at
               FROM retailers r
              WHERE $where
              ORDER BY r.shop_name ASC, r.code ASC, r.id ASC
              LIMIT $perPage OFFSET $offset",
            $params
        );

        return [
            'items' => array_map(static fn (array $r): array => self::presentShop($r), $rows),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => (int) max(1, ceil($total / $perPage)),
            'search' => $search,
        ];
    }

    /**
     * Validates and resolves the request filters. Accepts either month=YYYY-MM (a complete calendar month) or
     * from/to (YYYY-MM-DD); neither = this month to today. status is optional, comma-separated.
     *
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function resolveFilter(array $query): array
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();
        $errors = [];

        $shopId = is_string($query['shopId'] ?? null) ? trim($query['shopId']) : '';
        if ($shopId === '') {
            $errors['shopId'] = ['Select a shop.'];
        } elseif (!Uuid::isValid($shopId)) {
            $errors['shopId'] = ['Invalid shop.'];
        }

        $month = is_string($query['month'] ?? null) ? trim($query['month']) : '';
        $fromIn = is_string($query['from'] ?? null) ? trim($query['from']) : '';
        $toIn = is_string($query['to'] ?? null) ? trim($query['to']) : '';

        if ($month !== '') {
            if ($fromIn !== '' || $toIn !== '') {
                $errors['month'] = ['Choose either a month or a date range, not both.'];
            } elseif (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month) !== 1) {
                $errors['month'] = ['Choose a valid month.'];
            } else {
                $from = "$month-01";
                $to = (new \DateTimeImmutable($from))->format('Y-m-t');
            }
        } else {
            $from = $fromIn !== '' ? $fromIn : Clock::monthStart();
            $to = $toIn !== '' ? $toIn : Clock::businessDate();
            foreach (['from' => $from, 'to' => $to] as $key => $value) {
                if (!self::isDate($value)) {
                    $errors[$key] = ['Choose a valid date.'];
                }
            }
            if (!isset($errors['from']) && !isset($errors['to'])) {
                if ($from > $to) {
                    $errors['to'] = ['The To date must be on or after the From date.'];
                } elseif ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1 > self::MAX_RANGE_DAYS) {
                    $errors['to'] = ['Choose a range of at most ' . self::MAX_RANGE_DAYS . ' days.'];
                }
            }
            $month = '';
        }

        $statuses = [];
        $statusIn = $query['status'] ?? '';
        if (!is_string($statusIn)) {
            $errors['status'] = ['Invalid status filter.'];
        } elseif (trim($statusIn) !== '') {
            $statuses = array_values(array_unique(array_map('trim', explode(',', $statusIn))));
            $invalid = array_diff($statuses, self::STATUSES);
            if ($invalid !== []) {
                $errors['status'] = ['Unknown status: ' . implode(', ', $invalid) . '.'];
            }
            // Keep the display order whatever order the caller sent.
            $statuses = array_values(array_intersect(self::STATUSES, $statuses));
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        // Tenant boundary: a shop of another company is simply not found (no hint that it exists).
        $shop = Database::selectOne(
            'SELECT id, shop_name, code, owner_name, is_active, deleted_at FROM retailers WHERE id = :id AND tenant_id = :t',
            ['id' => $shopId, 't' => $tenantId]
        );
        if ($shop === null) {
            throw HttpException::notFound('Shop');
        }

        $tz = new \DateTimeZone(Clock::BUSINESS_TZ);
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable("$from 00:00:00", $tz);
        $end = (new \DateTimeImmutable("$to 00:00:00", $tz))->modify('+1 day');

        return [
            'tenantId' => $tenantId,
            'shop' => self::presentShop($shop),
            'from' => $from,
            'to' => $to,
            'month' => $month !== '' ? $month : null,
            'statuses' => $statuses,
            'fromUtc' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            'toUtcExclusive' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Summary figures, from the orders table alone (one row per order).
     *
     * @param array<string,mixed> $f resolveFilter() result
     * @return array<string,mixed>
     */
    public static function summary(array $f): array
    {
        [$where, $params] = self::where($f);

        $rows = Database::select(
            "SELECT o.status, COUNT(*) AS n, COALESCE(SUM(o.total_amount), 0) AS v
               FROM orders o WHERE $where GROUP BY o.status",
            $params
        );
        $byStatus = [];
        foreach (self::STATUSES as $status) {
            $byStatus[$status] = ['status' => $status, 'orders' => 0, 'value' => '0.00'];
        }
        foreach ($rows as $row) {
            $byStatus[$row['status']] = ['status' => $row['status'], 'orders' => (int) $row['n'], 'value' => Money::money((string) $row['v'])];
        }

        $total = 0;
        $valued = 0;
        $value = '0.00';
        foreach ($byStatus as $status => $s) {
            $total += $s['orders'];
            if (!in_array($status, self::EXCLUDED_FROM_VALUE, true)) {
                $valued += $s['orders'];
                $value = Money::add($value, $s['value']);
            }
        }

        // Ordered quantity per unit — never one number across different units. Same order set as "Order value".
        $excluded = "'" . implode("','", self::EXCLUDED_FROM_VALUE) . "'";
        $units = Database::select(
            "SELECT oi.unit_code, SUM(oi.quantity) AS q, COUNT(*) AS line_count
               FROM order_items oi JOIN orders o ON o.id = oi.order_id
              WHERE $where AND o.status NOT IN ($excluded)
              GROUP BY oi.unit_code ORDER BY oi.unit_code",
            $params
        );

        return [
            'totalOrders' => $total,
            'byStatus' => array_values($byStatus),
            'cancelledOrders' => $byStatus['CANCELLED']['orders'],
            'cancelledValue' => $byStatus['CANCELLED']['value'],
            'rejectedOrders' => $byStatus['REJECTED']['orders'],
            'rejectedValue' => $byStatus['REJECTED']['value'],
            'valuedOrders' => $valued,
            'orderValue' => Money::money($value),
            'quantityByUnit' => array_map(static fn (array $u): array => [
                'unitCode' => $u['unit_code'], 'quantity' => (string) $u['q'], 'lines' => (int) $u['line_count'],
            ], $units),
        ];
    }

    public static function countOrders(array $f): int
    {
        [$where, $params] = self::where($f);

        return (int) Database::scalar("SELECT COUNT(*) FROM orders o WHERE $where", $params);
    }

    public static function countItems(array $f): int
    {
        [$where, $params] = self::where($f);

        return (int) Database::scalar(
            "SELECT COUNT(*) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE $where",
            $params
        );
    }

    /**
     * One page of orders (oldest first), each with its lines — lines for the whole page come from ONE query.
     *
     * @return array{items: list<array<string,mixed>>, total: int, page: int, perPage: int, totalPages: int}
     */
    public static function ordersPage(array $f, int $page, int $perPage): array
    {
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $total = self::countOrders($f);
        $totalPages = (int) max(1, ceil($total / $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;

        [$where, $params] = self::where($f);
        $rows = Database::select(
            'SELECT ' . self::ORDER_COLUMNS . self::ORDER_JOINS . "
              WHERE $where ORDER BY o.order_date ASC, o.id ASC LIMIT $perPage OFFSET $offset",
            $params
        );
        $items = self::itemsFor($f, array_column($rows, 'id'));

        $orders = array_map(static function (array $row) use ($items): array {
            $order = self::presentOrder($row);
            $order['items'] = $items[$row['id']] ?? [];

            return $order;
        }, $rows);

        return ['items' => $orders, 'total' => $total, 'page' => $page, 'perPage' => $perPage, 'totalPages' => $totalPages];
    }

    /**
     * Every matching order, oldest first, in chunks (keyset on order_date, id) — for the exports. $fn receives a
     * list of presented orders, each with its lines.
     */
    public static function eachOrderChunk(array $f, callable $fn): void
    {
        [$where, $params] = self::where($f);
        $after = null;

        while (true) {
            $keyset = '';
            $p = $params;
            if ($after !== null) {
                $keyset = ' AND (o.order_date > :k_date OR (o.order_date = :k_date2 AND o.id > :k_id))';
                $p += ['k_date' => $after[0], 'k_date2' => $after[0], 'k_id' => $after[1]];
            }
            $rows = Database::select(
                'SELECT ' . self::ORDER_COLUMNS . self::ORDER_JOINS . "
                  WHERE $where$keyset ORDER BY o.order_date ASC, o.id ASC LIMIT " . self::CHUNK,
                $p
            );
            if ($rows === []) {
                return;
            }
            $items = self::itemsFor($f, array_column($rows, 'id'));
            $fn(array_map(static function (array $row) use ($items): array {
                $order = self::presentOrder($row);
                $order['items'] = $items[$row['id']] ?? [];

                return $order;
            }, $rows));

            $last = end($rows);
            $after = [$last['order_date'], $last['id']];
            if (count($rows) < self::CHUNK) {
                return;
            }
        }
    }

    /** Refuses an export that would exceed the ceilings — the user is told, nothing is cut. */
    public static function guardExportSize(array $f): void
    {
        $orders = self::countOrders($f);
        if ($orders > self::MAX_EXPORT_ORDERS) {
            throw HttpException::businessRule('to', "This selection has $orders orders; one download holds at most "
                . self::MAX_EXPORT_ORDERS . '. Choose a shorter date range.');
        }
        $items = self::countItems($f);
        if ($items > self::MAX_EXPORT_ITEMS) {
            throw HttpException::businessRule('to', "This selection has $items order lines; one download holds at most "
                . self::MAX_EXPORT_ITEMS . '. Choose a shorter date range.');
        }
    }

    /** Human description of the selected period, e.g. "October 2026" or "01 Oct 2026 to 22 Oct 2026". */
    public static function periodLabel(array $f): string
    {
        if ($f['month'] !== null) {
            return (new \DateTimeImmutable($f['month'] . '-01'))->format('F Y') . ' (complete month)';
        }

        return (new \DateTimeImmutable($f['from']))->format('d M Y') . ' to ' . (new \DateTimeImmutable($f['to']))->format('d M Y');
    }

    public static function statusLabel(array $f): string
    {
        return $f['statuses'] === [] ? 'All statuses' : implode(', ', array_map([self::class, 'statusName'], $f['statuses']));
    }

    public static function statusName(string $status): string
    {
        return ucwords(strtolower(str_replace('_', ' ', $status)));
    }

    /**
     * Download names: Shop_Order_Details_<shop>_<from>_to_<to>.xlsx. Only A–Z, 0–9 and '-' survive from the shop
     * name; a name with none (e.g. Devanagari only) falls back to the shop code, then to "Shop".
     *
     * @return array{summary: string, details: string}
     */
    public static function fileNames(array $f): array
    {
        $part = self::fileSafe((string) $f['shop']['name']);
        if ($part === '') {
            $part = self::fileSafe((string) $f['shop']['code']);
        }
        if ($part === '') {
            $part = 'Shop';
        }
        $suffix = $part . '_' . $f['from'] . '_to_' . $f['to'] . '.xlsx';

        return ['summary' => 'Shop_Order_Summary_' . $suffix, 'details' => 'Shop_Order_Details_' . $suffix];
    }

    public static function fileSafe(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9-]+/', '_', $value) ?? '';

        return substr(trim($value, '_-'), 0, 40);
    }

    /** UTC storage -> business-timezone "Y-m-d H:i:s". */
    public static function toBusinessTime(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }

        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ))->format('Y-m-d H:i:s');
    }

    // ------------------------------------------------------------------

    /** @return array{0: string, 1: array<string,string>} */
    private static function where(array $f): array
    {
        $where = 'o.tenant_id = :t AND o.retailer_id = :shop AND o.deleted_at IS NULL'
            . ' AND o.order_date >= :from_utc AND o.order_date < :to_utc';
        if ($f['statuses'] !== []) {
            // Values were checked against the fixed STATUSES list in resolveFilter().
            $where .= " AND o.status IN ('" . implode("','", $f['statuses']) . "')";
        }

        return [$where, ['t' => $f['tenantId'], 'shop' => $f['shop']['id'], 'from_utc' => $f['fromUtc'], 'to_utc' => $f['toUtcExclusive']]];
    }

    /**
     * Lines of the given orders (already tenant/shop-scoped by the caller's query; re-checked here), grouped by order.
     *
     * @param list<string> $orderIds
     * @return array<string, list<array<string,mixed>>>
     */
    private static function itemsFor(array $f, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $placeholders = [];
        $params = ['t' => $f['tenantId'], 'shop' => $f['shop']['id']];
        foreach (array_values($orderIds) as $i => $id) {
            $placeholders[] = ":o$i";
            $params["o$i"] = $id;
        }

        $rows = Database::select(
            'SELECT oi.order_id, oi.id, oi.product_name, oi.sku, oi.hsn_code, oi.unit_code, oi.quantity, oi.unit_price,
                    oi.mrp, oi.discount_percent, oi.discount_amount, oi.taxable_amount, oi.tax_rate, oi.cess_rate,
                    (oi.cgst_amount + oi.sgst_amount + oi.igst_amount + oi.cess_amount) AS tax_amount,
                    oi.line_total, oi.is_free_item
               FROM order_items oi JOIN orders o ON o.id = oi.order_id
              WHERE o.tenant_id = :t AND o.retailer_id = :shop AND oi.order_id IN (' . implode(',', $placeholders) . ')
              ORDER BY oi.order_id, oi.created_at, oi.id',
            $params
        );

        $grouped = [];
        foreach ($rows as $r) {
            $grouped[$r['order_id']][] = [
                'id' => $r['id'],
                'productName' => $r['product_name'],
                'sku' => $r['sku'],
                'hsnCode' => $r['hsn_code'],
                'unitCode' => $r['unit_code'],
                'quantity' => (string) $r['quantity'],
                'rate' => Money::money((string) $r['unit_price']),
                'mrp' => Money::money((string) $r['mrp']),
                'discountPercent' => (string) $r['discount_percent'],
                'discountAmount' => Money::money((string) $r['discount_amount']),
                'taxableAmount' => Money::money((string) $r['taxable_amount']),
                'taxRate' => (string) $r['tax_rate'],
                'cessRate' => (string) $r['cess_rate'],
                'taxAmount' => Money::money((string) $r['tax_amount']),
                'lineTotal' => Money::money((string) $r['line_total']),
                'isFreeItem' => (int) $r['is_free_item'] === 1,
            ];
        }

        return $grouped;
    }

    /** @return array<string,mixed> */
    private static function presentOrder(array $row): array
    {
        return [
            'id' => $row['id'],
            'orderNumber' => $row['order_number'],
            'orderDate' => self::toBusinessTime($row['order_date']),
            'status' => $row['status'],
            'source' => $row['source'],
            'salesperson' => $row['executive_name'] !== null
                ? ['name' => $row['executive_name'], 'employeeCode' => $row['employee_code']]
                : null,
            'placedBy' => $row['placed_by_name'],
            'itemCount' => (int) $row['item_count'],
            'subtotal' => Money::money((string) $row['subtotal']),
            'discountAmount' => Money::money((string) $row['discount_amount']),
            'taxableAmount' => Money::money((string) $row['taxable_amount']),
            'taxAmount' => Money::money((string) $row['tax_amount']),
            'roundOff' => Money::money((string) $row['round_off']),
            'totalAmount' => Money::money((string) $row['total_amount']),
            'cancelledAt' => self::toBusinessTime($row['cancelled_at']),
        ];
    }

    /** @return array<string,mixed> */
    private static function presentShop(array $r): array
    {
        return [
            'id' => $r['id'],
            'name' => $r['shop_name'],
            'code' => $r['code'],
            'ownerName' => $r['owner_name'],
            'isActive' => (int) $r['is_active'] === 1,
            'isDeleted' => $r['deleted_at'] !== null,
        ];
    }

    private static function isDate(string $value): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }
}
