<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\DeliveryProgressClassifier;
use App\Domain\RemainingQuantityService;
use App\Domain\VehiclePlanService;
use App\Domain\VehiclePlanSnapshotReadService;
use App\Support\Clock;
use App\Support\Money;

/**
 * Vehicle Plan — the HTTP boundary. Every business rule (the active-
 * assignment invariant, DRAFT/PLANNED freeze, snapshot maintenance,
 * transactions) lives in VehiclePlanService; this class validates input,
 * enforces role/scope, and shapes responses — the same split
 * PaymentController/PaymentService already establish in this codebase.
 *
 * SUPER_ADMIN only, every verb, matching VehicleController's own
 * (narrower-than-Masters) access model and this phase's explicit scope.
 * Auth::requireRole() is called in every method as a second, explicit gate —
 * PaymentController does the same, for the same reason: the route's own role
 * array is enforced by production's front controller
 * (public_html/index.php), which lives outside this app's own src/ tree and
 * so cannot be relied on as the only check a local reader can verify.
 */
final class VehiclePlanController
{
    /**
     * P35 — "Ready for Vehicle Assignment" candidates. Eligibility is the ONE shared rule
     * VehiclePlanService::assignmentCandidateSql() (Packed, no active plan) — the same rule every save re-checks under
     * lock — so the list and the save never disagree. `mode=replan` lists the separate, controlled re-plan candidates
     * (released Out for Delivery orders, Phase 7E3D); they are never mixed into the normal list.
     *
     * Order date filters (orderDateFrom / orderDateTo, India dates, both optional) are independent of the plan's own
     * date: before P35 the picker's "Plan date" field was sent as planDate and compared with DATE(o.order_date) — the UTC
     * calendar date of the booking — so choosing a plan date hid every ready order booked on any other day (and orders
     * booked 00:00–05:30 IST fell on the previous UTC date). planDate is now ignored here. Each date is converted to its
     * full India-day UTC range (Clock::businessDayRangeUtc), compared half-open.
     *
     * `all=1` returns every matching row (at most VehiclePlanService::SELECT_ALL_LIMIT) for "select all matching orders"
     * across pages and for pruning a selection when the filters change.
     *
     * Kept from before (unchanged): Area, Route/Beat, Salesperson, Retailer and Search filters, the remaining/planning
     * quantity figures and the previous-plan number of a re-plan row.
     */
    public function eligibleOrders(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $query = new ListQuery($request, ['order_number', 'order_date', 'total_amount'], 'order_date', 'desc');
        $tenantId = Auth::tenantId();

        $mode = (string) ($request->query('mode') ?? '');
        if ($mode === '') {
            // An older screen selected re-plan candidates with status=OUT_FOR_DELIVERY.
            $mode = $request->query('status') === 'OUT_FOR_DELIVERY' ? 'replan' : 'ready';
        }
        if (!in_array($mode, ['ready', 'replan'], true)) {
            throw HttpException::validation(['mode' => ['mode must be ready or replan.']]);
        }

        $where = ['o.tenant_id = :t', 'o.deleted_at IS NULL', VehiclePlanService::assignmentCandidateSql('o', $mode)];
        $params = ['t' => $tenantId];

        $this->appendOrderDateFilter($request, $where, $params);

        $this->appendEligibleFilters($request, $query, $where, $params);
        $this->respondEligible($request, $query, $where, $params, $tenantId);
    }

    /** P37 — the most specific order dates one request may carry. */
    private const MAX_SPECIFIC_DATES = 62;
    /** P37 — the most salespersons one request may carry. */
    private const MAX_SALESPERSON_IDS = 200;

    /**
     * P37 — order-date filter with an explicit mode, so a range and a list of specific dates can never silently
     * combine. dateMode=range (default): orderDateFrom / orderDateTo exactly as in P35. dateMode=specific: `orderDates`
     * (comma-separated yyyy-mm-dd India dates, de-duplicated) matches an order booked on ANY of them; each date is its
     * own half-open India-day UTC range (Clock::businessDayRangeUtc), the same field and semantics as the range. Sending
     * the other mode's parameters is refused (422), never ignored.
     *
     * @param list<string> $where
     * @param array<string,mixed> $params
     */
    private function appendOrderDateFilter(Request $request, array &$where, array &$params): void
    {
        $mode = $request->query('dateMode');
        $mode = is_string($mode) && $mode !== '' ? $mode : 'range';
        if (!in_array($mode, ['range', 'specific'], true)) {
            throw HttpException::validation(['dateMode' => ['dateMode must be range or specific.']]);
        }
        $hasRange = (is_string($request->query('orderDateFrom')) && $request->query('orderDateFrom') !== '')
            || (is_string($request->query('orderDateTo')) && $request->query('orderDateTo') !== '');
        $rawDates = $request->query('orderDates');
        $hasDates = is_string($rawDates) && trim($rawDates) !== '';

        if ($mode === 'specific') {
            if ($hasRange) {
                throw HttpException::validation(['dateMode' => ['Specific dates cannot be combined with an order date range.']]);
            }
            if (!$hasDates) {
                // Specific mode with no dates picked yet = no date restriction (same as All Dates), never "match nothing".
                return;
            }
            $dates = [];
            foreach (explode(',', (string) $rawDates) as $one) {
                $one = trim($one);
                if ($one === '') {
                    continue;
                }
                $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $one);
                if ($parsed === false || $parsed->format('Y-m-d') !== $one) {
                    throw HttpException::validation(['orderDates' => ['Use dates in the form YYYY-MM-DD.']]);
                }
                $dates[$one] = true;
            }
            $dates = array_keys($dates);
            sort($dates, SORT_STRING);
            if (count($dates) > self::MAX_SPECIFIC_DATES) {
                throw HttpException::validation(['orderDates' => ['At most ' . self::MAX_SPECIFIC_DATES . ' dates can be selected.']]);
            }
            $parts = [];
            foreach ($dates as $i => $date) {
                [$start, $end] = Clock::businessDayRangeUtc($date);
                $parts[] = "(o.order_date >= :odf$i AND o.order_date < :odt$i)";
                $params["odf$i"] = $start;
                $params["odt$i"] = $end;
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';

            return;
        }

        if ($hasDates) {
            throw HttpException::validation(['dateMode' => ['Specific dates need dateMode=specific; a range cannot be combined with them.']]);
        }
        $from = $this->businessDateParam($request, 'orderDateFrom');
        $to = $this->businessDateParam($request, 'orderDateTo');
        if ($from !== null && $to !== null && $from > $to) {
            throw HttpException::validation(['orderDateTo' => ['Order date to must be on or after order date from.']]);
        }
        if ($from !== null) {
            $where[] = 'o.order_date >= :fromUtc';
            $params['fromUtc'] = Clock::businessDayRangeUtc($from)[0];
        }
        if ($to !== null) {
            $where[] = 'o.order_date < :toUtc';
            $params['toUtc'] = Clock::businessDayRangeUtc($to)[1];
        }
    }

    /**
     * P37 — salesperson ids (sales_executives.id) from `salesExecutiveIds` (comma-separated) or the older single
     * `salesExecutiveId`. Empty = every salesperson (including inactive/deleted ones' historical orders). Unknown ids
     * simply match nothing; they never widen the result.
     *
     * @return list<string>
     */
    private function salespersonIds(Request $request): array
    {
        $ids = [];
        foreach (['salesExecutiveIds', 'salesExecutiveId'] as $key) {
            $raw = $request->query($key);
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            foreach (explode(',', $raw) as $one) {
                $one = trim($one);
                if ($one !== '') {
                    $ids[$one] = true;
                }
            }
        }
        $ids = array_keys($ids);
        if (count($ids) > self::MAX_SALESPERSON_IDS) {
            throw HttpException::validation(['salesExecutiveIds' => ['At most ' . self::MAX_SALESPERSON_IDS . ' salespersons can be selected.']]);
        }

        return $ids;
    }

    /**
     * P37 — salespersons offered by the picker's multi-select: every active salesperson, plus any inactive/deleted one
     * who still owns an order that is a candidate in either mode, flagged so the screen can say so. Read-only,
     * company-scoped. Labels are never used for matching; the id is.
     */
    public function eligibleSalespersons(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();
        $candidate = '(' . VehiclePlanService::assignmentCandidateSql('o', 'ready') . ' OR ' . VehiclePlanService::assignmentCandidateSql('o', 'replan') . ')';
        $rows = Database::select(
            "SELECT se.id, u.name AS label, se.employee_code AS sublabel,
                    IF(se.is_active = 1 AND se.deleted_at IS NULL, 0, 1) AS inactive
               FROM sales_executives se
               JOIN users u ON u.id = se.user_id
              WHERE se.tenant_id = :t
                AND ((se.is_active = 1 AND se.deleted_at IS NULL)
                     OR EXISTS (SELECT 1 FROM orders o WHERE o.sales_executive_id = se.id AND o.tenant_id = se.tenant_id
                                  AND o.deleted_at IS NULL AND $candidate))
              ORDER BY u.name ASC, se.employee_code ASC LIMIT 500",
            ['t' => $tenantId]
        );
        Response::json(array_map(static fn (array $r): array => [
            'id' => $r['id'], 'label' => $r['label'], 'sublabel' => $r['sublabel'], 'inactive' => (int) $r['inactive'] === 1,
        ], $rows));
    }

    /** P35 — an optional yyyy-mm-dd India business date from the query string (validated), or null. */
    private function businessDateParam(Request $request, string $key): ?string
    {
        $value = $request->query($key);
        if (!is_string($value) || $value === '') {
            return null;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw HttpException::validation([$key => ['Use a date in the form YYYY-MM-DD.']]);
        }

        return $value;
    }

    /**
     * Area, Route/Beat, Salesperson, Retailer and Search filters — the same conditions as before P35.
     *
     * @param list<string> $where
     * @param array<string,mixed> $params
     */
    private function appendEligibleFilters(Request $request, ListQuery $query, array &$where, array &$params): void
    {
        if (is_string($request->query('routeId')) && $request->query('routeId') !== '') {
            $where[] = 'rt.id = :routeId';
            $params['routeId'] = $request->query('routeId');
        }
        if (is_string($request->query('areaId')) && $request->query('areaId') !== '') {
            $where[] = 'a.id = :areaId';
            $params['areaId'] = $request->query('areaId');
        }
        $seIds = $this->salespersonIds($request);
        if ($seIds !== []) {
            $marks = [];
            foreach ($seIds as $i => $id) {
                $marks[] = ":se$i";
                $params["se$i"] = $id;
            }
            $where[] = 'o.sales_executive_id IN (' . implode(',', $marks) . ')';
        }
        if (is_string($request->query('retailerId')) && $request->query('retailerId') !== '') {
            $where[] = 'o.retailer_id = :retailerId';
            $params['retailerId'] = $request->query('retailerId');
        }
        if ($query->search !== '') {
            $where[] = '(o.order_number LIKE :s0 OR r.shop_name LIKE :s1 OR r.code LIKE :s2)';
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
            $params['s2'] = '%' . $query->search . '%';
        }
    }

    /**
     * @param list<string> $where
     * @param array<string,mixed> $params
     */
    private function respondEligible(Request $request, ListQuery $query, array $where, array $params, string $tenantId): never
    {
        $selectAll = in_array($request->query('all'), ['1', 'true'], true);

        $whereSql = implode(' AND ', $where);
        $joins = 'JOIN retailers r ON r.id = o.retailer_id
                  LEFT JOIN routes rt ON rt.id = r.route_id
                  LEFT JOIN areas a ON a.id = rt.area_id
                  LEFT JOIN sales_executives se2 ON se2.id = o.sales_executive_id
                  LEFT JOIN users su ON su.id = se2.user_id';

        $total = (int) Database::scalar("SELECT COUNT(*) FROM orders o $joins WHERE $whereSql", $params);

        if ($selectAll && $total > VehiclePlanService::SELECT_ALL_LIMIT) {
            throw HttpException::businessRule('all', $total . ' orders match these filters; select all works for up to '
                . VehiclePlanService::SELECT_ALL_LIMIT . '. Narrow the dates or filters first.');
        }
        $limit = $selectAll ? VehiclePlanService::SELECT_ALL_LIMIT : $query->perPage;
        $offset = $selectAll ? 0 : $query->offset();

        $rows = Database::select(
            sprintf(
                'SELECT o.id AS order_id, o.order_number, o.order_date, o.status,
                        r.id AS retailer_id, r.shop_name AS retailer_name, r.code AS retailer_code,
                        rt.id AS route_id, rt.name AS route_name, a.id AS area_id, a.name AS area_name,
                        o.sales_executive_id, su.name AS salesperson_name,
                        o.total_amount, o.total_quantity, o.total_weight_kg, o.total_volume_ltr
                   FROM orders o %s
                  WHERE %s %s LIMIT %d OFFSET %d',
                $joins, $whereSql, $query->orderBy('o', 'id'), $limit, $offset
            ),
            $params
        );

        $this->presentEligiblePage($rows, $total, $selectAll ? 1 : $query->page, $selectAll ? max(1, $total) : $query->perPage, $tenantId);
    }

    /**
     * The pre-P35 tail of the eligible-orders response, unchanged: remaining figures (one batch), the re-plan zero-
     * remaining filter and the previous-plan number.
     *
     * @param list<array<string,mixed>> $rows
     */
    private function presentEligiblePage(array $rows, int $total, int $page, int $perPage, string $tenantId): never
    {
        // Vehicle Planning Phase 7E2B/7E3D — additive-only remaining
        // quantity/weight/volume preview, batched once for the whole page
        // (never one call per row). For a FIRST_TIME row this is still a
        // proven no-op (never yet dispatched, so remaining == total). For a
        // REPLAN row (status OUT_FOR_DELIVERY) this is the genuine current
        // unresolved amount.
        $remainingByOrder = RemainingQuantityService::forOrders(array_column($rows, 'order_id'));

        // Vehicle Planning Phase 7E3D — a REPLAN candidate (status
        // OUT_FOR_DELIVERY) admitted by the WHERE clause above can still
        // resolve to zero remaining, or a data-inconsistent state, by the
        // time this batched, closure-aware remaining computation actually
        // runs (a Phase 7E1 admin closure could in principle land in the
        // narrow window between the SQL SELECT above and this call).
        // Filtered out here in PHP rather than duplicated as a correlated
        // closure-aware SQL subquery — the Phase 7E3D pre-implementation
        // audit's own explicit decision: RemainingQuantityService stays the
        // single authority for this computation, never re-implemented a
        // second time in raw SQL. This can, very rarely, make $total (fixed
        // above from the SQL COUNT alone) exceed the number of rows
        // actually returned on this one page — an accepted, documented
        // trade-off, not a bug: a FIRST_TIME row can never reach this
        // branch (its own remaining is always its own total, trivially
        // positive), so the skew is possible only for this narrow REPLAN
        // edge case.
        $rows = array_values(array_filter($rows, static function (array $row) use ($remainingByOrder): bool {
            if ($row['status'] !== 'OUT_FOR_DELIVERY') {
                return true;
            }

            $remaining = $remainingByOrder[$row['order_id']] ?? null;

            return $remaining !== null && !$remaining['dataInconsistent'] && $remaining['remainingQty'] > 0.0;
        }));

        // Vehicle Planning Phase 7E3D — previousPlanNumber, one batched
        // query for the whole page (never one per row), run only when at
        // least one REPLAN candidate survived the filter above — the
        // common all-FIRST_TIME page never pays for it at all.
        $replanOrderIds = array_values(array_unique(array_column(
            array_filter($rows, static fn (array $row): bool => $row['status'] === 'OUT_FOR_DELIVERY'),
            'order_id'
        )));
        $previousPlanNumberByOrder = $replanOrderIds === [] ? [] : $this->previousPlanNumbers($replanOrderIds, $tenantId);

        Response::paginated(
            array_map(
                fn (array $row): array => $this->presentEligibleRow(
                    $row,
                    $remainingByOrder[$row['order_id']] ?? null,
                    $previousPlanNumberByOrder[$row['order_id']] ?? null
                ),
                $rows
            ),
            $total, $page, $perPage
        );
    }

    /**
     * Vehicle Planning Phase 7E3D — the most recently released historical
     * membership's own plan number, for every given REPLAN candidate order
     * id, in one batched query (never one per row). Deterministic tie-break
     * (released_for_replan_at DESC, created_at DESC) — display-only. Never
     * trusted at add-time: VehiclePlanService::addOrderToPlan() re-derives
     * release eligibility fresh from DB state under the order lock,
     * independent of whatever this preview showed.
     *
     * Vehicle Planning Phase 7E3 cleanup — tiebreak changed from `id DESC`
     * to `created_at DESC`: released_for_replan_at is stamped via
     * Clock::utc() (SECOND precision only — see that class's own doc
     * comment), so two releases of the same order within one second (a
     * real scenario, reproduced by the Phase 7E3G repeated-chain tests)
     * would tie on it alone; `id` is a random UUIDv4 with zero correlation
     * to real chronology, but `created_at` is MySQL's own DEFAULT
     * CURRENT_TIMESTAMP(3) — genuinely millisecond-precise, and a
     * later-created membership is structurally always created after the
     * one it replaced. Matches the tiebreak DeliveryReconciliationService::
     * forOrder() and VehiclePlanService::previousPlanNumbersForOrders()
     * (Phase 7E3G) already established.
     *
     * @param list<string> $orderIds
     * @return array<string,string> order_id => most recently released plan_number
     */
    private function previousPlanNumbers(array $orderIds, string $tenantId): array
    {
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));

        $rows = Database::select(
            "SELECT vpo.order_id, vp.plan_number
               FROM vehicle_plan_orders vpo
               JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
              WHERE vpo.tenant_id = ? AND vpo.order_id IN ($placeholders) AND vpo.released_for_replan_at IS NOT NULL
              ORDER BY vpo.order_id ASC, vpo.released_for_replan_at DESC, vpo.created_at DESC",
            array_merge([$tenantId], $orderIds)
        );

        $out = [];
        foreach ($rows as $row) {
            // First row seen per order_id is the most recent, by the ORDER BY above.
            $out[$row['order_id']] ??= $row['plan_number'];
        }

        return $out;
    }

    public function index(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $query = new ListQuery($request, ['plan_number', 'plan_date', 'created_at'], 'plan_date', 'desc');
        $tenantId = Auth::tenantId();

        $where = ['vp.tenant_id = :t'];
        $params = ['t' => $tenantId];

        if (is_string($request->query('from')) && $request->query('from') !== '') {
            $where[] = 'vp.plan_date >= :from';
            $params['from'] = $request->query('from');
        }
        if (is_string($request->query('to')) && $request->query('to') !== '') {
            $where[] = 'vp.plan_date <= :to';
            $params['to'] = $request->query('to');
        }
        if (is_string($request->query('status')) && $request->query('status') !== '') {
            $where[] = 'vp.status = :status';
            $params['status'] = $request->query('status');
        }
        if (is_string($request->query('vehicleId')) && $request->query('vehicleId') !== '') {
            $where[] = 'vp.vehicle_id = :vehicleId';
            $params['vehicleId'] = $request->query('vehicleId');
        }
        if (is_string($request->query('routeId')) && $request->query('routeId') !== '') {
            $where[] = 'vp.primary_route_id = :routeId';
            $params['routeId'] = $request->query('routeId');
        }
        if (is_string($request->query('areaId')) && $request->query('areaId') !== '') {
            $where[] = 'vp.primary_area_id = :areaId';
            $params['areaId'] = $request->query('areaId');
        }
        if ($query->search !== '') {
            $where[] = '(vp.plan_number LIKE :s0 OR v.registration_number LIKE :s1)';
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
        }

        $whereSql = implode(' AND ', $where);
        $joins = 'JOIN vehicles v ON v.id = vp.vehicle_id
                  LEFT JOIN routes rt ON rt.id = vp.primary_route_id
                  LEFT JOIN areas a ON a.id = vp.primary_area_id';

        $total = (int) Database::scalar("SELECT COUNT(*) FROM vehicle_plans vp $joins WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                'SELECT vp.id AS plan_id, vp.plan_number, vp.plan_date, vp.vehicle_id, v.registration_number,
                        vp.driver_name, rt.name AS primary_route_name, a.name AS primary_area_name, vp.status,
                        vp.created_at
                   FROM vehicle_plans vp %s
                  WHERE %s %s LIMIT %d OFFSET %d',
                $joins, $whereSql, $query->orderBy('vp', 'id'), $query->perPage, $query->offset()
            ),
            $params
        );

        // One extra query for every row in the page, not one per row — same
        // "batch by id, never N+1" shape as Crud::decorate()'s counts.
        $planIds = array_column($rows, 'plan_id');
        $aggregates = $this->batchAggregates($planIds);
        // Vehicle Planning Phase 6C — a fixed 4 extra queries for the whole
        // page (never one per plan), independent of how many plans are on
        // it. See batchDeliveryProgress()'s own doc comment for the query
        // shapes.
        $deliveryProgress = $this->batchDeliveryProgress($planIds);

        Response::paginated(
            array_map(
                fn (array $row): array => $this->presentListRow($row, $aggregates[$row['plan_id']] ?? null, $deliveryProgress[$row['plan_id']] ?? null),
                $rows
            ),
            $total, $query->page, $query->perPage
        );
    }

    public function show(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(VehiclePlanService::detail($params['id']));
    }

    /**
     * GET /vehicle-plans/{id}/delivery-events?cursor=... — Vehicle Planning
     * Phase 6C history-pagination gate. Read-only; the retrieval path for
     * event history beyond detail()'s own embedded first page. `cursor` is
     * the previous page's own `nextCursor` (from either this endpoint or
     * detail()'s embedded deliveryEvents), never constructed by the client.
     */
    public function deliveryEvents(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $data = Validator::validate($request->queryAll(), ['cursor' => 'required|string']);

        Response::json(VehiclePlanService::deliveryEventsPage($params['id'], (string) $data['cursor']));
    }

    public function store(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        $data = Validator::validate($raw, [
            'planDate' => 'required|date',
            'vehicleId' => 'required|uuid',
            'driverId' => 'nullable|uuid',
            'godownId' => 'nullable|uuid',
            'driverName' => 'nullable|string|max:160',
            'driverPhone' => 'nullable|string|digits:10',
            'primaryRouteId' => 'nullable|uuid',
            'primaryAreaId' => 'nullable|uuid',
            'notes' => 'nullable|string|max:1000',
        ]);

        // Arrays aren't a Validator rule type — orderIds is handled by hand,
        // same reasoning as ResourceForm.tsx's own array fields on the
        // frontend side.
        $orderIds = $raw['orderIds'] ?? [];
        if (!is_array($orderIds)) {
            throw HttpException::validation(['orderIds' => ['orderIds must be a list of order ids.']]);
        }

        $data['orderIds'] = array_values(array_map('strval', $orderIds));

        Response::created(VehiclePlanService::create($data));
    }

    public function update(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        $rules = array_intersect_key([
            'planDate' => 'nullable|date',
            'vehicleId' => 'nullable|uuid',
            'driverId' => 'nullable|uuid',
            'godownId' => 'nullable|uuid',
            'driverName' => 'nullable|string|max:160',
            'driverPhone' => 'nullable|string|digits:10',
            'primaryRouteId' => 'nullable|uuid',
            'primaryAreaId' => 'nullable|uuid',
            'notes' => 'nullable|string|max:1000',
        ], $raw);
        $data = Validator::validate($raw, $rules);

        Response::json(VehiclePlanService::update($params['id'], $data));
    }

    public function addOrder(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        // P35 — `orderIds` (a list) adds all-or-nothing; the single `orderId` form is unchanged for older screens.
        $raw = $request->all();
        if (array_key_exists('orderIds', $raw)) {
            if (!is_array($raw['orderIds']) || $raw['orderIds'] === []) {
                throw HttpException::validation(['orderIds' => ['orderIds must be a non-empty list of order ids.']]);
            }

            Response::created(VehiclePlanService::addOrders($params['id'], array_values(array_map('strval', $raw['orderIds']))));
        }

        $data = Validator::validate($raw, ['orderId' => 'required|uuid']);

        Response::created(VehiclePlanService::addOrder($params['id'], (string) $data['orderId']));
    }

    public function removeOrder(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        VehiclePlanService::removeOrder($params['id'], $params['orderId']);

        Response::noContent();
    }

    /**
     * Vehicle Planning Phase 7E3B — "Release Remaining for Re-planning."
     * Thin by design, matching cancel()'s own exact split immediately
     * below: only shape-level validation happens here (reason trimmed
     * before validation so a whitespace-only string correctly fails the
     * `required` rule; max:500 uses Validator's own existing mb_strlen-based
     * length check, Unicode-safe with no special handling needed here) —
     * every precondition (role match is enforced above, tenant/plan/order/
     * membership state, remaining-quantity computation, idempotency) is
     * VehiclePlanService::releaseForReplan()'s own job.
     */
    public function releaseForReplan(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        if (isset($raw['reason']) && is_string($raw['reason'])) {
            $raw['reason'] = trim($raw['reason']);
        }
        $data = Validator::validate($raw, [
            'reason' => 'required|string|max:500',
            'idempotencyKey' => 'required|string',
        ]);

        Response::json(VehiclePlanService::releaseForReplan(
            $params['id'], $params['orderId'], (string) $data['reason'], (string) $data['idempotencyKey']
        ));
    }

    public function resequence(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $orderIds = $request->all()['orderIds'] ?? null;
        if (!is_array($orderIds) || $orderIds === []) {
            throw HttpException::validation(['orderIds' => ['Provide the full ordered list of order ids.']]);
        }

        Response::json(VehiclePlanService::resequence($params['id'], array_values(array_map('strval', $orderIds))));
    }

    public function resequenceStops(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $stopIds = $request->all()['stopIds'] ?? null;
        if (!is_array($stopIds) || $stopIds === []) {
            throw HttpException::validation(['stopIds' => ['Provide the full ordered list of stop ids.']]);
        }

        Response::json(VehiclePlanService::resequenceStops($params['id'], array_values(array_map('strval', $stopIds))));
    }

    public function plan(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(VehiclePlanService::transitionToPlanned($params['id']));
    }

    public function reopen(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(VehiclePlanService::transitionToDraft($params['id']));
    }

    public function cancel(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        if (isset($raw['reason']) && is_string($raw['reason'])) {
            $raw['reason'] = trim($raw['reason']);
        }
        $data = Validator::validate($raw, ['reason' => 'required|string|max:500']);

        Response::json(VehiclePlanService::cancel($params['id'], (string) $data['reason']));
    }

    /**
     * POST /vehicle-plans/{id}/complete — Vehicle Planning Phase 6D1.
     *
     * Only shape-level validation happens here (acknowledged is a real
     * bool, completionNotes is a string within length); the actual
     * business rule — whether acknowledgement/a note is REQUIRED — depends
     * on this plan's own unresolved-order state under lock, which only
     * VehiclePlanService::complete() can correctly compute. This mirrors
     * cancel()'s own split immediately above: the controller shapes input,
     * the service owns the business rule.
     */
    public function complete(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        if (isset($raw['completionNotes']) && is_string($raw['completionNotes'])) {
            $raw['completionNotes'] = trim($raw['completionNotes']);
        }
        $data = Validator::validate($raw, [
            'acknowledged' => 'nullable|bool',
            'completionNotes' => 'nullable|string|max:1000',
        ]);

        Response::json(VehiclePlanService::complete(
            $params['id'],
            (bool) ($data['acknowledged'] ?? false),
            $data['completionNotes'] ?? null
        ));
    }

    public function dispatch(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        // P28d — the loading check the admin reviewed (or an explicit emergency-bypass choice) and a retry key. All
        // optional: an older browser tab sends none of them and, once the loading gate is live, is refused with a reload hint.
        $data = Validator::validate($request->all(), [
            'idempotencyKey' => 'nullable|uuid',
            'loadingCheckId' => 'nullable|uuid',
            'emergencyBypass' => 'nullable|bool',
        ]);

        Response::json(VehiclePlanService::dispatchPlan(
            $params['id'],
            $data['idempotencyKey'] ?? null,
            $data['loadingCheckId'] ?? null,
            filter_var($data['emergencyBypass'] ?? false, FILTER_VALIDATE_BOOLEAN)
        ));
    }

    // -----------------------------------------------------------------

    /**
     * @param array{orderId:string,orderedQty:float,remainingQty:float,orderedWeightKg:float,remainingWeightKg:float,remainingVolumeLtr:float,dataInconsistent:bool}|null $remaining
     *        Vehicle Planning Phase 7E2B/7E3D — additive only. `totalQuantity`/
     *        `totalWeightKg`/`totalVolumeLtr` below are preserved verbatim,
     *        unchanged from every prior phase; `remainingQuantity`/
     *        `remainingWeightKg`/`remainingVolumeLtr` are additive fields
     *        alongside them, never a replacement. Falls back to the
     *        existing totals when RemainingQuantityService found no rollup
     *        for this order (defensive only — every eligible order has at
     *        least one order_item, so this path is not expected to be
     *        exercised in practice).
     * @param string|null $previousPlanNumber Vehicle Planning Phase 7E3D — non-null only for a REPLAN row (status OUT_FOR_DELIVERY); always null for FIRST_TIME.
     */
    private function presentEligibleRow(array $row, ?array $remaining, ?string $previousPlanNumber): array
    {
        $totalQuantity = Money::toFloat((string) $row['total_quantity']);
        $totalWeightKg = Money::toFloat((string) $row['total_weight_kg']);
        $totalVolumeLtr = Money::toFloat((string) $row['total_volume_ltr']);

        $remainingQuantity = $remaining['remainingQty'] ?? $totalQuantity;
        $remainingWeightKg = $remaining['remainingWeightKg'] ?? $totalWeightKg;
        $remainingVolumeLtr = $remaining['remainingVolumeLtr'] ?? $totalVolumeLtr;

        // Vehicle Planning Phase 7E3D — planningQuantity/planningWeightKg/
        // planningVolumeLtr are the single, unambiguous "what will actually
        // be snapshotted onto the new plan" figure: equal to the original
        // total for a FIRST_TIME row (order status never OUT_FOR_DELIVERY
        // for a FIRST_TIME row — the WHERE clause above already guarantees
        // this), equal to current remaining for a REPLAN row. The frontend
        // (EligibleOrdersPicker/VehiclePlanCreatePage) is meant to use only
        // these three fields for display and capacity math, never total*/
        // remaining* directly, so no conditional logic is duplicated there.
        $isReplan = $row['status'] === 'OUT_FOR_DELIVERY';

        return [
            'orderId' => $row['order_id'],
            'orderNumber' => $row['order_number'],
            'orderDate' => $row['order_date'],
            'status' => $row['status'],
            'retailerId' => $row['retailer_id'],
            'retailerName' => $row['retailer_name'],
            'retailerCode' => $row['retailer_code'],
            'routeId' => $row['route_id'],
            'routeName' => $row['route_name'],
            'areaId' => $row['area_id'],
            'areaName' => $row['area_name'],
            'salesExecutiveId' => $row['sales_executive_id'],
            'salespersonName' => $row['salesperson_name'],
            'totalAmount' => Money::toFloat((string) $row['total_amount']),
            'totalQuantity' => $totalQuantity,
            'totalWeightKg' => $totalWeightKg,
            'totalVolumeLtr' => $totalVolumeLtr,
            'remainingQuantity' => $remainingQuantity,
            'remainingWeightKg' => $remainingWeightKg,
            'remainingVolumeLtr' => $remainingVolumeLtr,
            'planningQuantity' => $isReplan ? $remainingQuantity : $totalQuantity,
            'planningWeightKg' => $isReplan ? $remainingWeightKg : $totalWeightKg,
            'planningVolumeLtr' => $isReplan ? $remainingVolumeLtr : $totalVolumeLtr,
            'previousPlanNumber' => $previousPlanNumber,
        ];
    }

    /**
     * Vehicle Planning Phase 7E3C2 — order_count/retailer_count/total_value
     * still come from this SQL, unchanged (membership-count and original-
     * order-amount facts, never snapshot-aware — see the 7E3C2
     * pre-implementation audit's own AMOUNT_MODEL/ADMIN_ORDER_COUNT_
     * UNCHANGED/ADMIN_RETAILER_COUNT_UNCHANGED decisions). total_weight_kg/
     * total_volume_ltr are no longer selected here at all — they now come
     * from VehiclePlanSnapshotReadService::totalsForPlans(), one shared
     * batched query for the whole page (never one per plan), the same
     * membership-level legacy/snapshot fallback rule every other Vehicle
     * Plan read consumer already uses.
     *
     * @return array<string,array<string,mixed>> plan_id => aggregate row
     */
    private function batchAggregates(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($planIds), '?'));

        $rows = Database::select(
            sprintf(
                'SELECT vpo.vehicle_plan_id,
                        COUNT(DISTINCT vpo.order_id) AS order_count,
                        COUNT(DISTINCT o.retailer_id) AS retailer_count,
                        COALESCE(SUM(o.total_amount), 0) AS total_value
                   FROM vehicle_plan_orders vpo
                   JOIN orders o ON o.id = vpo.order_id
                  WHERE vpo.vehicle_plan_id IN (%s) AND vpo.removed_at IS NULL
                  GROUP BY vpo.vehicle_plan_id',
                $placeholders
            ),
            $planIds
        );

        $tripTotals = VehiclePlanSnapshotReadService::totalsForPlans($planIds, Auth::tenantId());

        $out = [];
        foreach ($rows as $row) {
            $planId = $row['vehicle_plan_id'];
            $row['total_weight_kg'] = $tripTotals[$planId]['totalWeightKg'] ?? '0';
            $row['total_volume_ltr'] = $tripTotals[$planId]['totalVolumeLtr'] ?? '0';
            $out[$planId] = $row;
        }

        return $out;
    }

    /**
     * Vehicle Planning Phase 6C — the plan LIST's delivery-progress figures,
     * batched across the whole page of plan ids in a fixed 4 queries
     * (never one per plan): active order/status pairs, the plan-agnostic
     * latest-event-per-order reduction (DeliveryProgressClassifier, the
     * exact same shared rule VehiclePlanService::deliveryProgress() uses
     * for the single-plan detail view), arrived-stop counts, and total-stop
     * counts. A plan with zero active orders simply has no entry in the
     * returned map — presentListRow() defaults every figure to 0 for it,
     * the same nullable-aggregate convention batchAggregates() already
     * established.
     *
     * @param list<string> $planIds
     * @return array<string,array{totalOrders:int,delivered:int,pending:int,exceptions:int,cancelled:int,stopsArrived:int,totalStops:int}>
     */
    private function batchDeliveryProgress(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($planIds), '?'));

        $orderRows = Database::select(
            "SELECT vpo.vehicle_plan_id, vpo.order_id, o.status
               FROM vehicle_plan_orders vpo
               JOIN orders o ON o.id = vpo.order_id
              WHERE vpo.vehicle_plan_id IN ($placeholders) AND vpo.removed_at IS NULL",
            $planIds
        );

        $eventRows = Database::select(
            "SELECT order_id, event_type FROM delivery_events
              WHERE vehicle_plan_id IN ($placeholders) AND order_id IS NOT NULL
              ORDER BY created_at ASC, order_event_seq ASC, id ASC",
            $planIds
        );
        $latestEventByOrder = DeliveryProgressClassifier::latestEventByOrder($eventRows);

        $arrivedRows = Database::select(
            "SELECT vehicle_plan_id, COUNT(*) AS c FROM delivery_events
              WHERE vehicle_plan_id IN ($placeholders) AND event_type = 'ARRIVED'
              GROUP BY vehicle_plan_id",
            $planIds
        );
        $arrivedByPlan = [];
        foreach ($arrivedRows as $row) {
            $arrivedByPlan[$row['vehicle_plan_id']] = (int) $row['c'];
        }

        $stopRows = Database::select(
            "SELECT vehicle_plan_id, COUNT(*) AS c FROM vehicle_plan_stops
              WHERE vehicle_plan_id IN ($placeholders)
              GROUP BY vehicle_plan_id",
            $planIds
        );
        $stopsByPlan = [];
        foreach ($stopRows as $row) {
            $stopsByPlan[$row['vehicle_plan_id']] = (int) $row['c'];
        }

        $ordersByPlan = [];
        foreach ($orderRows as $row) {
            $ordersByPlan[$row['vehicle_plan_id']][] = $row;
        }

        $out = [];
        foreach ($ordersByPlan as $planId => $rows) {
            $classifications = array_map(
                static fn (array $r): string => DeliveryProgressClassifier::classify(
                    $r['status'], $latestEventByOrder[$r['order_id']]['event_type'] ?? null
                ),
                $rows
            );
            $tally = DeliveryProgressClassifier::tally($classifications);

            $out[$planId] = [
                'totalOrders' => count($rows),
                'delivered' => $tally[DeliveryProgressClassifier::DELIVERED],
                'pending' => $tally[DeliveryProgressClassifier::PENDING],
                'exceptions' => $tally[DeliveryProgressClassifier::EXCEPTION],
                'cancelled' => $tally[DeliveryProgressClassifier::CANCELLED],
                'stopsArrived' => $arrivedByPlan[$planId] ?? 0,
                'totalStops' => $stopsByPlan[$planId] ?? 0,
            ];
        }

        return $out;
    }

    private function presentListRow(array $row, ?array $agg, ?array $deliveryProgress): array
    {
        return [
            'planId' => $row['plan_id'],
            'planNumber' => $row['plan_number'],
            'planDate' => $row['plan_date'],
            'vehicleId' => $row['vehicle_id'],
            'registrationNumber' => $row['registration_number'],
            'driverName' => $row['driver_name'],
            'primaryRouteName' => $row['primary_route_name'],
            'primaryAreaName' => $row['primary_area_name'],
            'status' => $row['status'],
            'orderCount' => (int) ($agg['order_count'] ?? 0),
            'retailerCount' => (int) ($agg['retailer_count'] ?? 0),
            'totalValue' => Money::toFloat((string) ($agg['total_value'] ?? '0')),
            'totalWeightKg' => Money::toFloat((string) ($agg['total_weight_kg'] ?? '0')),
            'totalVolumeLtr' => Money::toFloat((string) ($agg['total_volume_ltr'] ?? '0')),
            'createdAt' => $row['created_at'],
            // Vehicle Planning Phase 6C — verbatim from batchDeliveryProgress();
            // never recomputed from the row itself.
            'deliveryProgress' => [
                'totalOrders' => $deliveryProgress['totalOrders'] ?? 0,
                'delivered' => $deliveryProgress['delivered'] ?? 0,
                'pending' => $deliveryProgress['pending'] ?? 0,
                'exceptions' => $deliveryProgress['exceptions'] ?? 0,
                'cancelled' => $deliveryProgress['cancelled'] ?? 0,
                'stopsArrived' => $deliveryProgress['stopsArrived'] ?? 0,
                'totalStops' => $deliveryProgress['totalStops'] ?? 0,
            ],
        ];
    }
}
