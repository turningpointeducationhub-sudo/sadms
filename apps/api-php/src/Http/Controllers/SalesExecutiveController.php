<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Presenter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\BeatSchedule;
use App\Support\Uuid;

final class SalesExecutiveController
{
    private const SORTABLE = ['employee_code', 'created_at'];

    public function index(Request $request): never
    {
        $query = new ListQuery($request, self::SORTABLE, 'employee_code');

        $where = ['se.tenant_id = :tenant', 'se.deleted_at IS NULL'];
        $params = ['tenant' => Auth::tenantId()];

        if ($query->search !== '') {
            $where[] = '(u.name LIKE :s0 OR se.employee_code LIKE :s1 OR u.email LIKE :s2 OR u.phone LIKE :s3)';
            // A named placeholder cannot be reused in one statement when
            // prepares are not emulated, so each column gets its own.
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
            $params['s2'] = '%' . $query->search . '%';
            $params['s3'] = '%' . $query->search . '%';
        }
        if ($request->query('isActive') !== null) {
            $where[] = 'se.is_active = :active';
            $params['active'] = $request->query('isActive') === 'true' ? 1 : 0;
        }

        $whereSql = implode(' AND ', $where);

        $total = (int) Database::scalar(
            "SELECT COUNT(*) FROM sales_executives se JOIN users u ON u.id = se.user_id WHERE $whereSql",
            $params
        );

        $rows = Database::select(
            sprintf(
                'SELECT se.*, u.name, u.email, u.phone, u.status, u.last_login_at, u.avatar_url,
                        mgr.employee_code AS reports_to_code, mu.name AS reports_to_name,
                        (SELECT COUNT(*) FROM retailers r
                          WHERE r.sales_executive_id = se.id AND r.deleted_at IS NULL) AS retailer_count,
                        (SELECT COUNT(*) FROM orders o
                          WHERE o.sales_executive_id = se.id AND o.deleted_at IS NULL) AS order_count
                   FROM sales_executives se
                   JOIN users u ON u.id = se.user_id
                   LEFT JOIN sales_executives mgr ON mgr.id = se.reports_to_id
                   LEFT JOIN users mu ON mu.id = mgr.user_id
                  WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql, $query->orderBy('se'), $query->perPage, $query->offset()
            ),
            $params
        );

        $rows = $this->attachCoverage($rows);

        Response::paginated(array_map([$this, 'present'], $rows), $total, $query->page, $query->perPage);
    }

    public function options(Request $request): never
    {
        $rows = Database::select(
            'SELECT se.id, u.name AS label, se.employee_code AS sublabel
               FROM sales_executives se
               JOIN users u ON u.id = se.user_id
              WHERE se.tenant_id = :tenant AND se.deleted_at IS NULL AND se.is_active = 1
              ORDER BY u.name ASC LIMIT 500',
            ['tenant' => Auth::tenantId()]
        );

        Response::json($rows);
    }

    /**
     * Today's beat state for the signed-in Sales Executive: the default beat
     * for today's weekday, whichever beat is actually active right now, the
     * executive's own beat pool (to request a change from), any pending
     * request, and the shops on the ACTIVE beat only.
     *
     * The executive identity is never taken from the request — only from
     * Auth::salesExecutiveId(), which the front controller resolved from the
     * signed session — the same rule Attendance's punch endpoints follow, for
     * the same reason: a payload naming a different executive must not be
     * believed.
     *
     * Retailers deliberately follow the ACTIVE beat, not every beat the
     * executive owns or every beat scheduled today — the working list is one
     * beat at a time, by design (BeatChangeRequestController is the only
     * thing that ever moves it). The pool exists only so the change-request
     * picker has something to offer; it is never the retailer list itself.
     *
     * "Today" is the IST business day, matching the weekday convention
     * `sales_executive_routes.weekday` / `routes.visit_day` already use
     * (1=Monday..7=Sunday, PHP's own `N` format).
     */
    public function myBeatToday(Request $request): never
    {
        $executiveId = Auth::salesExecutiveId();

        if ($executiveId === null) {
            throw HttpException::forbidden('Your account is not linked to a sales executive profile.');
        }

        $tenantId = Auth::tenantId();
        $weekday = (int) Clock::businessDate('N');
        $businessDate = Clock::businessDate('Y-m-d');

        $attendance = Database::selectOne(
            'SELECT id, active_route_id, status FROM attendance_records
              WHERE tenant_id = :tenant AND sales_executive_id = :exec
                AND attendance_date = :date AND deleted_at IS NULL',
            ['tenant' => $tenantId, 'exec' => $executiveId, 'date' => $businessDate]
        );

        $defaultBeat = BeatSchedule::defaultForWeekday($executiveId, $tenantId, $weekday);

        $activeBeat = null;
        if ($attendance !== null && $attendance['active_route_id'] !== null) {
            $activeBeat = Database::selectOne(
                'SELECT r.id, r.name, r.code, a.name AS area_name
                   FROM routes r LEFT JOIN areas a ON a.id = r.area_id
                  WHERE r.id = :id AND r.tenant_id = :tenant AND r.deleted_at IS NULL',
                ['id' => $attendance['active_route_id'], 'tenant' => $tenantId]
            );
        }

        $pendingRequest = null;
        if ($attendance !== null) {
            $pending = Database::selectOne(
                'SELECT bcr.id, bcr.requested_at, bcr.reason, fr.name AS from_route_name,
                        rr.id AS requested_route_id, rr.name AS requested_route_name
                   FROM beat_change_requests bcr
                   LEFT JOIN routes fr ON fr.id = bcr.from_route_id
                   JOIN routes rr ON rr.id = bcr.requested_route_id
                  WHERE bcr.attendance_record_id = :att AND bcr.status = "PENDING"
                  LIMIT 1',
                ['att' => $attendance['id']]
            );
            $pendingRequest = $pending === null ? null : Presenter::row($pending);
        }

        $retailers = [];
        if ($activeBeat !== null) {
            $retailers = Presenter::rows(Database::select(
                'SELECT ret.id, ret.route_id, ret.shop_name, ret.owner_name, ret.phone, ret.image_url,
                        addr.address_line1, addr.city, addr.state_code, addr.pincode,
                        addr.latitude, addr.longitude, addr.accuracy
                   FROM retailers ret
                   LEFT JOIN retailer_addresses addr
                          ON addr.retailer_id = ret.id AND addr.is_default = 1
                  WHERE ret.route_id = :route
                    AND ret.tenant_id = :tenant AND ret.deleted_at IS NULL AND ret.is_active = 1
                  ORDER BY ret.shop_name',
                ['route' => $activeBeat['id'], 'tenant' => $tenantId]
            ));
        }

        Response::json([
            'businessDate' => $businessDate,
            'weekday' => $weekday,
            'defaultBeat' => $defaultBeat === null ? null : Presenter::row($defaultBeat),
            'activeBeat' => $activeBeat === null ? null : Presenter::row($activeBeat),
            'allowedBeatPool' => Presenter::rows(BeatSchedule::pool($executiveId, $tenantId)),
            'pendingRequest' => $pendingRequest,
            'retailers' => $retailers,
            'attendanceId' => $attendance['id'] ?? null,
            'punchedIn' => $attendance !== null && $attendance['status'] === 'PUNCHED_IN',
        ]);
    }

    /**
     * Which executive(s) currently hold each beat, tenant-wide.
     *
     * Drives the Admin Weekly Schedule editor's disabled/"Assigned to…"
     * state. A route with more than one owner is a legacy conflict that
     * predates the exclusive-beat rule — reported honestly as a list rather
     * than picking one and hiding the rest, so the admin can see exactly
     * what needs resolving instead of being told a comfortable lie.
     */
    public function beatOwnership(Request $request): never
    {
        $rows = Database::select(
            'SELECT ser.route_id, se.id AS executive_id, u.name AS executive_name
               FROM sales_executive_routes ser
               JOIN sales_executives se ON se.id = ser.sales_executive_id
               JOIN users u ON u.id = se.user_id
              WHERE se.tenant_id = :tenant
              GROUP BY ser.route_id, se.id, u.name
              ORDER BY u.name',
            ['tenant' => Auth::tenantId()]
        );

        $byRoute = [];

        foreach ($rows as $row) {
            $routeId = (string) $row['route_id'];
            $byRoute[$routeId]['routeId'] ??= $routeId;
            $byRoute[$routeId]['owners'][] = [
                'executiveId' => (string) $row['executive_id'],
                'executiveName' => (string) $row['executive_name'],
            ];
        }

        Response::json(array_values($byRoute));
    }

    public function show(Request $request, array $params): never
    {
        Response::json($this->present($this->find($params['id'])));
    }

    /**
     * What this executive actually sold, product by product and unit by unit.
     *
     * Counts DELIVERED orders only, which is the same rule the incentive
     * engine applies. Any other definition here would produce a volume figure
     * that disagrees with the incentive it is sitting next to, and the first
     * person to notice would be the executive whose payout looked short.
     *
     * Orders in flight are reported separately as `pipeline` rather than mixed
     * in — they are real work, but they have not earned yet.
     */
    public function productSales(Request $request, array $params): never
    {
        // An executive may only ever look at their own numbers.
        $executiveId = $params['id'];

        if (!Auth::isAdmin() && $executiveId !== Auth::salesExecutiveId()) {
            throw HttpException::forbidden('You can only view your own sales.');
        }

        $executive = $this->find($executiveId);

        [$from, $to] = $this->period($request);

        $window = 'o.sales_executive_id = :e AND o.tenant_id = :t AND o.deleted_at IS NULL
                   AND o.order_date >= :from AND o.order_date <= :to';
        $bind = ['e' => $executiveId, 't' => Auth::tenantId(), 'from' => $from, 'to' => $to];

        $products = Database::select(
            "SELECT oi.product_id, oi.product_name, oi.sku, oi.unit_code,
                    COALESCE(SUM(oi.quantity),0)   AS quantity,
                    COALESCE(SUM(oi.weight_kg),0)  AS weight_kg,
                    COALESCE(SUM(oi.volume_ltr),0) AS volume_ltr,
                    COALESCE(SUM(oi.line_total),0) AS revenue,
                    COUNT(DISTINCT oi.order_id)    AS orders
               FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
              WHERE $window AND o.status = 'DELIVERED'
              GROUP BY oi.product_id, oi.product_name, oi.sku, oi.unit_code
              ORDER BY weight_kg DESC, revenue DESC",
            $bind
        );

        // Unit-wise: kilogram-priced stock and piece-priced stock do not add up
        // to anything meaningful together, so they are totalled separately.
        $units = Database::select(
            "SELECT COALESCE(NULLIF(oi.unit_code,''),'—') AS unit_code,
                    COALESCE(SUM(oi.quantity),0)   AS quantity,
                    COALESCE(SUM(oi.weight_kg),0)  AS weight_kg,
                    COALESCE(SUM(oi.line_total),0) AS revenue,
                    COUNT(DISTINCT oi.product_id)  AS products
               FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
              WHERE $window AND o.status = 'DELIVERED'
              GROUP BY COALESCE(NULLIF(oi.unit_code,''),'—')
              ORDER BY quantity DESC",
            $bind
        );

        /*
         * What was actually billed, from the order headers.
         *
         * Line totals and order totals differ by the round-off each order
         * applies to reach whole rupees, so the two figures are reported
         * separately rather than one being quietly presented as the other.
         * Anyone reconciling this screen against the orders list would
         * otherwise be chasing a few paise.
         */
        $billed = (float) Database::scalar(
            "SELECT COALESCE(SUM(o.total_amount),0) FROM orders o
              WHERE $window AND o.status = 'DELIVERED'",
            $bind
        );

        $pipeline = Database::selectOne(
            "SELECT COUNT(*) AS orders,
                    COALESCE(SUM(o.total_weight_kg),0) AS weight_kg,
                    COALESCE(SUM(o.total_amount),0)    AS revenue
               FROM orders o
              WHERE $window AND o.status NOT IN ('DELIVERED','CANCELLED','REJECTED')",
            $bind
        ) ?? [];

        /*
         * Totalled by the database, not by summing the rows in PHP.
         *
         * The columns are DECIMAL; adding them as PHP floats turns ₹70,364.02
         * into 70364.01999999999. Money is never summed as a float here.
         */
        $totals = Database::selectOne(
            "SELECT COALESCE(SUM(oi.quantity),0)   AS quantity,
                    COALESCE(SUM(oi.weight_kg),0)  AS weight_kg,
                    COALESCE(SUM(oi.volume_ltr),0) AS volume_ltr,
                    COALESCE(SUM(oi.line_total),0) AS revenue,
                    COUNT(DISTINCT oi.order_id)    AS orders
               FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
              WHERE $window AND o.status = 'DELIVERED'",
            $bind
        ) ?? [];

        Response::json([
            'executive' => [
                'id' => $executive['id'],
                'name' => $executive['name'] ?? null,
                'employeeCode' => $executive['employee_code'] ?? null,
            ],
            'from' => substr($from, 0, 10),
            'to' => substr($to, 0, 10),
            'totals' => [
                'products' => count($products),
                'quantity' => (float) ($totals['quantity'] ?? 0),
                'weightKg' => (float) ($totals['weight_kg'] ?? 0),
                'volumeLtr' => (float) ($totals['volume_ltr'] ?? 0),
                'revenue' => (float) ($totals['revenue'] ?? 0),
                'orders' => (int) ($totals['orders'] ?? 0),
                'billedRevenue' => $billed,
            ],
            'pipeline' => [
                'orders' => (int) ($pipeline['orders'] ?? 0),
                'weightKg' => (float) ($pipeline['weight_kg'] ?? 0),
                'revenue' => (float) ($pipeline['revenue'] ?? 0),
            ],
            'products' => Presenter::rows($products),
            'units' => Presenter::rows($units),
        ]);
    }

    /**
     * The reporting window, defaulting to the current month.
     *
     * @return array{0:string,1:string}
     */
    private function period(Request $request): array
    {
        $from = $request->query('from');
        $to = $request->query('to');

        $from = is_string($from) && $from !== '' ? $from : Clock::monthStart();
        $to = is_string($to) && $to !== '' ? $to : Clock::monthEnd();

        return [$from . ' 00:00:00', $to . ' 23:59:59'];
    }

    /**
     * Creates the login and the field profile together.
     *
     * One transaction: a user with no executive profile can sign in and see
     * nothing, and an executive row with no user cannot sign in at all. Either
     * half alone is a broken account someone has to clean up by hand.
     */
    public function store(Request $request): never
    {
        $data = Validator::validate($request->all(), [
            'name' => 'required|string|max:160',
            'email' => 'required|email|max:191',
            // Exactly 10 digits, nothing else — see Validator::validate()'s
            // 'digits' rule. Loosely-typed max:15 previously let a 9-digit
            // (or otherwise malformed) number through unnoticed, which is
            // exactly how two real accounts ended up unable to log in.
            'phone' => 'nullable|string|digits:10',
            'password' => 'required|string|min:8|max:200',
            'employeeCode' => 'required|string|max:30',
            'designation' => 'nullable|string|max:80',
            'reportsToId' => 'nullable|uuid',
            // The form calls it joiningDate; joinedOn is accepted too so an
            // older client keeps working.
            'joiningDate' => 'nullable|date',
            'joinedOn' => 'nullable|date',
            'monthlyTarget' => 'nullable|number|min:0',
            'avatarUrl' => 'nullable|string|max:500',
        ]);

        $executiveId = Uuid::v4();

        Database::transaction(function () use ($data, $executiveId): void {
            $userId = Uuid::v4();

            Database::insert('users', [
                'id' => $userId,
                'tenant_id' => Auth::tenantId(),
                'name' => $data['name'],
                'email' => strtolower($data['email']),
                'phone' => $data['phone'] ?? null,
                'password_hash' => password_hash($data['password'], PASSWORD_BCRYPT),
                'role' => 'SALES_EXECUTIVE',
                'status' => 'ACTIVE',
                'avatar_url' => $data['avatarUrl'] ?? null,
                // The password the office chooses is single-use. Nobody but
                // the executive should know the one they work with.
                'must_change_password' => 1,
            ]);

            Database::insert('sales_executives', [
                'id' => $executiveId,
                'tenant_id' => Auth::tenantId(),
                'user_id' => $userId,
                'employee_code' => $data['employeeCode'],
                'designation' => $data['designation'] ?? null,
                'reports_to_id' => $data['reportsToId'] ?? null,
                'joined_on' => $data['joiningDate'] ?? $data['joinedOn'] ?? null,
                'monthly_target' => $data['monthlyTarget'] ?? 0,
            ]);

            $this->syncCoverage($executiveId);
        });

        Audit::record('created', 'sales_executive', $executiveId, 'Sales executive ' . $data['name'] . ' created');

        Response::created($this->present($this->find($executiveId)));
    }

    public function update(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        $data = Validator::validate($request->all(), array_intersect_key([
            'name' => 'nullable|string|max:160',
            // Same exact-10-digits rule as store() — an edit that touches
            // phone is held to the same format as creation, but a value the
            // admin doesn't send is left alone (array_intersect_key below).
            'phone' => 'nullable|string|digits:10',
            'employeeCode' => 'nullable|string|max:30',
            'designation' => 'nullable|string|max:80',
            'reportsToId' => 'nullable|uuid',
            'joiningDate' => 'nullable|date',
            'monthlyTarget' => 'nullable|number|min:0',
            'isActive' => 'nullable|bool',
            'avatarUrl' => 'nullable|string|max:500',
        ], $request->all()));

        Database::transaction(function () use ($existing, $data): void {
            // Mapped explicitly, not array_intersect_key: avatarUrl is
            // camelCase in $data but avatar_url in the users table, and the
            // absent-means-preserve rule (array_key_exists, not isset) comes
            // straight from Validator — a field the client never sent is not
            // in $data at all, so it is never written here.
            $userFields = [];
            foreach (['name' => 'name', 'phone' => 'phone', 'avatarUrl' => 'avatar_url'] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $userFields[$column] = $data[$key];
                }
            }
            if ($userFields !== []) {
                Database::update('users', $userFields, 'id = :id', ['id' => $existing['user_id']]);
            }

            $execFields = [];
            foreach (['employeeCode' => 'employee_code', 'monthlyTarget' => 'monthly_target',
                      'isActive' => 'is_active', 'designation' => 'designation',
                      'reportsToId' => 'reports_to_id', 'joiningDate' => 'joined_on'] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $execFields[$column] = is_bool($data[$key]) ? (int) $data[$key] : $data[$key];
                }
            }

            if ($execFields !== []) {
                Database::update('sales_executives', $execFields, 'id = :id AND tenant_id = :tenant',
                    ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);
            }

            $this->syncCoverage($existing['id']);

            // Deactivating the profile must also stop the login, or the person
            // keeps working with a "deactivated" account.
            if (array_key_exists('isActive', $data) && !$data['isActive']) {
                Database::update('users', ['status' => 'SUSPENDED'], 'id = :id', ['id' => $existing['user_id']]);
            } elseif (!empty($data['isActive'])) {
                Database::update('users', ['status' => 'ACTIVE'], 'id = :id', ['id' => $existing['user_id']]);
            }
        });

        Audit::record('updated', 'sales_executive', $existing['id'], 'Sales executive updated');

        Response::json($this->present($this->find($existing['id'])));
    }

    public function resetPassword(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        $data = Validator::validate($request->all(), ['password' => 'required|string|min:8|max:200']);

        Database::transaction(function () use ($existing, $data): void {
            Database::update('users', [
                'password_hash' => password_hash($data['password'], PASSWORD_BCRYPT),
                'must_change_password' => 1,
            ], 'id = :id', ['id' => $existing['user_id']]);

            // Every existing session is dropped: an administrative reset is
            // what happens when an account is believed to be compromised.
            Database::update('refresh_tokens', ['revoked_at' => Clock::utc()],
                'user_id = :uid AND revoked_at IS NULL', ['uid' => $existing['user_id']]);
        });

        Audit::record('password_reset', 'sales_executive', $existing['id'], 'Password reset by administrator');

        Response::json(['message' => 'Password reset. They must change it at next sign-in.']);
    }

    public function destroy(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        Database::transaction(function () use ($existing): void {
            Database::update('sales_executives', [
                'deleted_at' => Clock::utc(),
                'is_active' => 0,
                'employee_code' => 'del:' . substr($existing['id'], 0, 8) . ':' . $existing['employee_code'],
            ], 'id = :id AND tenant_id = :tenant', ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);

            Database::update('users', ['status' => 'SUSPENDED', 'deleted_at' => Clock::utc()],
                'id = :id', ['id' => $existing['user_id']]);
        });

        Audit::record('deleted', 'sales_executive', $existing['id'], 'Sales executive removed');

        Response::noContent();
    }

    // -----------------------------------------------------------------

    /**
     * Assigned areas and beats, for the whole page in two queries.
     *
     * The table calls `row.areas.slice(...)`, `row.areas.length` and
     * `row.routes.length` with no guard. Omitted, these are not empty columns —
     * they throw during render and take the page down.
     *
     * @param array<int,array<string,mixed>> $rows
     */

    /**
     * Replace this executive's area coverage and weekly beat schedule.
     *
     * Replace rather than merge: the form sends the complete intended set, so
     * anything absent has been deliberately unticked. Merging would make
     * removal impossible through the UI.
     *
     * Silently ignores ids belonging to another tenant — tenant scoping applies
     * to queries, not to ids inside a payload.
     */
    private function syncCoverage(string $executiveId): void
    {
        $request = new Request();
        $areaIds = $request->input('areaIds');

        // Absent means "not being edited"; an empty array means "clear it".
        if (is_array($areaIds)) {
            Database::run(
                'DELETE FROM sales_executive_areas WHERE sales_executive_id = :e',
                ['e' => $executiveId]
            );

            foreach (array_unique(array_filter($areaIds, 'is_string')) as $id) {
                $owned = Database::scalar(
                    'SELECT 1 FROM areas WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
                    ['id' => $id, 't' => Auth::tenantId()]
                );

                if ($owned === null) {
                    continue;
                }

                Database::insert('sales_executive_areas', [
                    'id' => Uuid::v4(),
                    'sales_executive_id' => $executiveId,
                    'area_id' => $id,
                ]);
            }
        }

        $this->syncBeatSchedule($executiveId, $request);
    }

    /**
     * Replace this executive's whole weekly beat schedule.
     *
     * `routes.visit_day` is a separate, legacy concept and is never read
     * here — the authoritative day now lives entirely on the assignment row
     * (`sales_executive_routes.weekday`), because the same beat can now sit
     * on a different day for a different executive, which a day fixed on the
     * beat itself could never express.
     *
     * Same replace-not-merge semantics as area coverage, applied per day: an
     * empty `routeIds` array for a weekday means "nothing assigned that day",
     * and the whole `beatSchedule` field being absent means "not being
     * edited" — distinct from an empty array, which means "clear everything".
     */
    private function syncBeatSchedule(string $executiveId, Request $request): void
    {
        $schedule = $request->input('beatSchedule');

        if (!is_array($schedule)) {
            return;
        }

        $days = [];
        $requestedRouteIds = [];

        foreach ($schedule as $day) {
            if (!is_array($day)) {
                continue;
            }

            $weekday = $day['weekday'] ?? null;
            $routeIds = $day['routeIds'] ?? null;

            if (is_string($weekday) && ctype_digit($weekday)) {
                $weekday = (int) $weekday;
            }

            if (!is_int($weekday) || $weekday < 1 || $weekday > 7 || !is_array($routeIds)) {
                continue;
            }

            $ids = array_values(array_unique(array_filter($routeIds, 'is_string')));

            // Exactly one beat that day is unambiguous — it IS the default,
            // no admin choice needed. Two or more require an explicit pick;
            // an unrecognised or missing choice leaves the day with no
            // default at all rather than guessing one from array order.
            $defaultRouteId = $day['defaultRouteId'] ?? null;
            if (!is_string($defaultRouteId) || !in_array($defaultRouteId, $ids, true)) {
                $defaultRouteId = count($ids) === 1 ? $ids[0] : null;
            }

            $days[] = ['weekday' => $weekday, 'routeIds' => $ids, 'defaultRouteId' => $defaultRouteId];
            array_push($requestedRouteIds, ...$ids);
        }

        $requestedRouteIds = array_values(array_unique($requestedRouteIds));

        $this->rejectBeatsOwnedByAnotherExecutive($executiveId, $requestedRouteIds);

        Database::run(
            'DELETE FROM sales_executive_routes WHERE sales_executive_id = :e',
            ['e' => $executiveId]
        );

        $seen = [];

        foreach ($days as $day) {
            foreach ($day['routeIds'] as $routeId) {
                $key = $routeId . ':' . $day['weekday'];

                if (isset($seen[$key])) {
                    continue;
                }

                $owned = Database::scalar(
                    'SELECT 1 FROM routes WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
                    ['id' => $routeId, 't' => Auth::tenantId()]
                );

                if ($owned === null) {
                    continue;
                }

                $seen[$key] = true;

                Database::insert('sales_executive_routes', [
                    'id' => Uuid::v4(),
                    'sales_executive_id' => $executiveId,
                    'route_id' => $routeId,
                    'weekday' => $day['weekday'],
                    'is_default' => $routeId === $day['defaultRouteId'] ? 1 : 0,
                ]);
            }
        }
    }

    /**
     * A beat belongs to at most one executive at a time.
     *
     * Only NEW route ids are checked — anything this executive already
     * holds (on any weekday, including a beat several other executives
     * legacy-share) is exempt, so re-saving or moving an existing beat
     * between days never trips this, and a legacy conflict never blocks the
     * people already inside it. It only stops someone new from joining one.
     *
     * A conflict rejects the whole save rather than dropping the offending
     * beat: silently dropping it would look like success to an admin who
     * bypassed the frontend, and stealing it from its current owner is
     * explicitly out of scope — only that owner removing it first frees it.
     *
     * @param list<string> $requestedRouteIds
     */
    private function rejectBeatsOwnedByAnotherExecutive(string $executiveId, array $requestedRouteIds): void
    {
        if ($requestedRouteIds === []) {
            return;
        }

        $currentlyOwn = array_column(
            Database::select(
                'SELECT DISTINCT route_id FROM sales_executive_routes WHERE sales_executive_id = :e',
                ['e' => $executiveId]
            ),
            'route_id'
        );

        $newRouteIds = array_values(array_diff($requestedRouteIds, $currentlyOwn));

        if ($newRouteIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($newRouteIds), '?'));

        $owners = Database::select(
            "SELECT ser.route_id, u.name AS executive_name
               FROM sales_executive_routes ser
               JOIN sales_executives se ON se.id = ser.sales_executive_id
               JOIN users u ON u.id = se.user_id
              WHERE ser.route_id IN ($placeholders)
                AND ser.sales_executive_id != ?
                AND se.tenant_id = ?",
            [...$newRouteIds, $executiveId, Auth::tenantId()]
        );

        if ($owners === []) {
            return;
        }

        $routeNames = array_column(
            Database::select(
                "SELECT id, name FROM routes WHERE id IN ($placeholders) AND tenant_id = ?",
                [...$newRouteIds, Auth::tenantId()]
            ),
            'name',
            'id'
        );

        $ownersByRoute = [];
        foreach ($owners as $owner) {
            $routeId = (string) $owner['route_id'];
            $ownersByRoute[$routeId][] = (string) $owner['executive_name'];
        }

        $messages = [];
        foreach ($ownersByRoute as $routeId => $names) {
            $beatName = $routeNames[$routeId] ?? 'This beat';
            $messages[] = sprintf('%s is already assigned to %s.', $beatName, implode(', ', array_unique($names)));
        }

        throw HttpException::validation(['beatSchedule' => $messages]);
    }

    private function attachCoverage(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $ids = array_column($rows, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $areas = Database::select(
            "SELECT sea.sales_executive_id, a.id, a.name, a.code
               FROM sales_executive_areas sea
               JOIN areas a ON a.id = sea.area_id
              WHERE sea.sales_executive_id IN ($placeholders)", $ids);

        $routes = Database::select(
            "SELECT ser.sales_executive_id, r.id, r.name, r.code, ser.weekday, ser.is_default
               FROM sales_executive_routes ser
               JOIN routes r ON r.id = ser.route_id
              WHERE ser.sales_executive_id IN ($placeholders)
              ORDER BY ser.weekday, r.name", $ids);

        $group = static function (array $items): array {
            $out = [];
            foreach ($items as $item) {
                $key = $item['sales_executive_id'];
                unset($item['sales_executive_id']);
                $out[$key][] = $item;
            }

            return $out;
        };

        $areasBy = $group($areas);
        $routesBy = $group($routes);

        foreach ($rows as &$row) {
            // Always an array, never null.
            $row['areas'] = $areasBy[$row['id']] ?? [];
            $row['routes'] = $routesBy[$row['id']] ?? [];
        }

        return $rows;
    }

    private function find(string $id): array
    {
        $row = Database::selectOne(
            'SELECT se.*, u.name, u.email, u.phone, u.status, u.last_login_at, u.avatar_url,
                    (SELECT COUNT(*) FROM retailers r
                      WHERE r.sales_executive_id = se.id AND r.deleted_at IS NULL) AS retailer_count,
                    (SELECT COUNT(*) FROM orders o
                      WHERE o.sales_executive_id = se.id AND o.deleted_at IS NULL) AS order_count
               FROM sales_executives se
               JOIN users u ON u.id = se.user_id
              WHERE se.id = :id AND se.tenant_id = :tenant AND se.deleted_at IS NULL',
            ['id' => $id, 'tenant' => Auth::tenantId()]
        );

        if ($row === null) {
            throw HttpException::notFound('Sales executive');
        }

        return $row;
    }

    private function present(array $row): array
    {
        return [
            'id' => $row['id'],
            'employeeCode' => $row['employee_code'],
            // The frontend interface calls this joiningDate.
            'joiningDate' => $row['joined_on'],
            'joinedOn' => $row['joined_on'],
            'monthlyTarget' => (float) $row['monthly_target'],
            'isActive' => (bool) $row['is_active'],
            'retailerCount' => isset($row['retailer_count']) ? (int) $row['retailer_count'] : null,

            /*
             * Coverage arrives WRAPPED, as `[{ area: {...} }]`.
             *
             * The table renders `entry.area.name`, mirroring how the original
             * ORM returned its join rows. A flat `[{...}]` list has the right
             * length and the wrong shape, so the column renders blank badges
             * rather than failing loudly — which is worse than a crash.
             */
            'areas' => array_map(
                static fn (array $a): array => ['area' => $a],
                $row['areas'] ?? []
            ),
            'routes' => array_map(
                static fn (array $r): array => ['route' => $r],
                $row['routes'] ?? []
            ),

            // The table reads `row._count.retailers` with no guard. Absent, it
            // throws during render and takes the whole page down — which is
            // exactly what it did.
            '_count' => [
                'retailers' => (int) ($row['retailer_count'] ?? 0),
                'orders' => (int) ($row['order_count'] ?? 0),
            ],

            'designation' => $row['designation'] ?? null,
            'reportsToId' => $row['reports_to_id'] ?? null,
            'reportsTo' => ($row['reports_to_name'] ?? null) === null ? null : [
                'id' => $row['reports_to_id'],
                'employeeCode' => $row['reports_to_code'] ?? null,
                'user' => ['name' => $row['reports_to_name']],
            ],
            // The React app reads the person's details from a nested `user`.
            'user' => [
                'id' => $row['user_id'],
                'name' => $row['name'],
                'email' => $row['email'],
                'phone' => $row['phone'],
                'status' => $row['status'],
                'lastLoginAt' => $row['last_login_at'] ?? null,
                'avatarUrl' => $row['avatar_url'] ?? null,
            ],
        ];
    }
}
