<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Support\Clock;

/**
 * The tenant/status/date/role/entity WHERE clause every order-scoped report
 * or export builds — extracted out of ReportController::run() so a second
 * caller (the detailed Excel export) does not carry its own copy of this
 * logic, which would drift the moment one of the two changed the status
 * default or the date validation and the other didn't.
 *
 * Deliberately narrow: this is only the WHERE/params half of run() — the
 * SELECT/GROUP BY/dimension logic stays in ReportController, and this class
 * has no opinion on what a caller does with the where/params it returns.
 */
final class OrderFilter
{
    /**
     * Every entity filter ReportController::run() has ever accepted, keyed
     * by query param name, valued by the column it binds against. A caller
     * whose query does not join every one of these tables (categories,
     * brands, products, areas, routes) must pass its own narrower map —
     * see OrderExportController for an example — rather than risk an
     * "unknown column" error the moment someone passes a filter param the
     * query has no join for.
     */
    /** URL token for "every status" (distinct from no param = the sales-statuses default). */
    public const ALL_STATUSES = 'ALL';

    public const DEFAULT_ENTITY_COLUMNS = [
        'retailerId' => 'o.retailer_id',
        'salesExecutiveId' => 'o.sales_executive_id',
        'categoryId' => 'p.category_id',
        'brandId' => 'p.brand_id',
        'productId' => 'oi.product_id',
        'areaId' => 'a.id',
        'routeId' => 'rt.id',
    ];

    /**
     * @param array<string,string> $entityColumns query-param => column, restricted to whatever the caller's own JOINs actually support
     * @return array{where: list<string>, params: array<string,string>, from: string, to: string, statuses: list<string>}
     */
    public static function build(Request $request, array $entityColumns = self::DEFAULT_ENTITY_COLUMNS): array
    {
        $from = (string) $request->query('from', Clock::monthStart());
        $to = (string) $request->query('to', Clock::businessDate());

        if (strtotime($from) === false || strtotime($to) === false) {
            throw HttpException::validation(['from' => ['Provide valid from and to dates.']]);
        }

        /*
         * Status defaults to FULFILLED and stays there for every existing
         * caller — this override is opt-in only, triggered solely by the
         * presence of a `status` param. An explicit, malformed value is
         * rejected with a 422 rather than silently falling back to the
         * default: a caller who mistypes a status deserves to be told, not
         * to receive an unfiltered "fulfilled" result that quietly ignores
         * what they asked for.
         */
        $statuses = OrderStatus::FULFILLED;
        $statusParam = $request->query('status');
        if (is_string($statusParam) && $statusParam !== '') {
            // Empty tokens (a trailing comma, "A,,B") are ignored rather than rejected.
            $requested = array_values(array_unique(array_filter(array_map('trim', explode(',', $statusParam)), static fn (string $s): bool => $s !== '')));
            $valid = array_keys(OrderStatus::TRANSITIONS);
            // `status=ALL` is the explicit "All statuses" selection: every supported status, incl. Pending,
            // Rejected and Cancelled. It is a real URL value, so a shared/refreshed link cannot fall back to
            // the default (which is "no status param").
            if (in_array(self::ALL_STATUSES, $requested, true)) {
                $requested = $valid;
            }
            $invalid = array_diff($requested, $valid);

            if ($invalid !== []) {
                throw HttpException::validation(['status' =>
                    ['Unknown status: ' . implode(', ', $invalid) . '. Choose from: ' . implode(', ', $valid) . '.']]);
            }

            if ($requested === []) {
                throw HttpException::validation(['status' => ['Choose at least one status.']]);
            }

            $statuses = $requested;
        }

        $where = [
            'o.tenant_id = :t',
            'o.deleted_at IS NULL',
            /*
             * The same definition of a sale the dashboard uses, and for the
             * same reason: an order counts once somebody has approved it.
             *
             * Excluding only cancelled and rejected let PENDING through, so
             * two panels reported different revenue for identical data and
             * the gap was the approval queue. Whichever number a person saw
             * first became the one they believed.
             */
            'o.status IN (\'' . implode("','", $statuses) . '\')',
            'o.order_date >= :from',
            'o.order_date < :to',
        ];

        // order_date is stored in UTC; from/to are business (IST) dates. Compare against the UTC moments those IST
        // days start and end, so an order placed between 00:00 and 05:30 IST counts on the day it was placed and
        // not the day before (2026-12-18 bug check). Same bounds as SalesReportService (Clock::businessDayRangeUtc).
        [$fromUtc] = Clock::businessDayRangeUtc((new \DateTimeImmutable($from))->format('Y-m-d'));
        [, $toUtcExclusive] = Clock::businessDayRangeUtc((new \DateTimeImmutable($to))->format('Y-m-d'));
        $params = ['t' => Auth::tenantId(), 'from' => $fromUtc, 'to' => $toUtcExclusive];

        // Role scoping, applied in the query. A retailer calling this sees
        // only their own shop.
        if (Auth::role() === 'SALES_EXECUTIVE') {
            $where[] = 'o.sales_executive_id = :scope_e';
            $params['scope_e'] = Auth::salesExecutiveId() ?? '__none__';
        } elseif (Auth::role() === 'RETAILER') {
            $where[] = 'o.retailer_id = :scope_r';
            $params['scope_r'] = Auth::retailerId() ?? '__none__';
        }
        elseif (Auth::role() !== 'SUPER_ADMIN') {
            // Default-deny for any other role (2026-09-29 handover finding OBS-1), matching Auth::orderScope().
            $where[] = '1 = 0';
        }

        foreach ($entityColumns as $key => $column) {
            if (is_string($request->query($key)) && $request->query($key) !== '') {
                $bind = str_replace('.', '_', $column);
                $where[] = "$column = :$bind";
                $params[$bind] = $request->query($key);
            }
        }

        return ['where' => $where, 'params' => $params, 'from' => $from, 'to' => $to, 'statuses' => $statuses];
    }
}
