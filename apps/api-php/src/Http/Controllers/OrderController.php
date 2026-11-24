<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Presenter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\OrderFinancialPosition;
use App\Domain\OrderService;
use App\Domain\OrderStatus;
use App\Domain\PodEvidenceService;
use App\Support\Clock;
use App\Support\Money;

final class OrderController
{
    private const SORTABLE = ['order_date', 'order_number', 'total_amount', 'total_weight_kg', 'status'];

    /*
     * P32 — "booked by a salesperson", as recorded at creation (OrderService::create): source = 'SALES_EXECUTIVE' is
     * derived from the creator's role, AND the creator (placed_by_user_id, FK RESTRICT — never hard-deleted while
     * orders exist) is a SALES_EXECUTIVE user. Both are required because orders.source has the DB default
     * 'SALES_EXECUTIVE', so a row written without it is not proof. users.role is set only when the account is created;
     * a salesperson later suspended, deactivated or soft-deleted keeps their bookings (no status/deleted_at test).
     * orders.sales_executive_id is NOT used: it is the shop's assigned executive, also set on admin-created orders.
     * Shared verbatim by DashboardController (Today's Bookings) and index(?bookedBy=SALES_EXECUTIVE). Alias o = orders.
     */
    public const SALESPERSON_BOOKING_SQL = "o.source = 'SALES_EXECUTIVE' AND EXISTS (SELECT 1 FROM users pb
        WHERE pb.id = o.placed_by_user_id AND pb.tenant_id = o.tenant_id AND pb.role = 'SALES_EXECUTIVE')";

    public function index(Request $request): never
    {
        // Newest first: an order screen is opened to see what just came in,
        // not what came in first.
        $query = new ListQuery($request, self::SORTABLE, 'order_date', 'desc');

        [$scopeSql, $scopeParams] = Auth::orderScope('o');

        $where = ['o.tenant_id = :tenant', 'o.deleted_at IS NULL'];
        $params = ['tenant' => Auth::tenantId()] + $scopeParams;

        if ($query->search !== '') {
            $where[] = '(o.order_number LIKE :s0 OR r.shop_name LIKE :s1 OR r.code LIKE :s2)';
            // A named placeholder cannot be reused in one statement when
            // prepares are not emulated, so each column gets its own.
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
            $params['s2'] = '%' . $query->search . '%';
        }
        if (is_string($request->query('status'))) {
            $where[] = 'o.status = :status';
            $params['status'] = $request->query('status');
        }
        foreach (['retailerId' => 'retailer_id', 'salesExecutiveId' => 'sales_executive_id'] as $key => $column) {
            if (is_string($request->query($key))) {
                $where[] = "o.$column = :$column";
                $params[$column] = $request->query($key);
            }
        }
        if (is_string($request->query('from'))) {
            $where[] = 'o.order_date >= :from';
            $params['from'] = $request->query('from') . ' 00:00:00';
        }
        if (is_string($request->query('to'))) {
            // Inclusive of the whole end day, which is what someone picking a
            // date on a filter means.
            $where[] = 'o.order_date <= :to';
            $params['to'] = $request->query('to') . ' 23:59:59';
        }
        /*
         * P32 — booking day (the dashboard's "Today's Bookings" drill-down): orders whose order_date, the creation
         * instant stored in UTC, falls on this India business date, as the same half-open UTC range the dashboard
         * card counts (Clock::businessDayRangeUtc). Separate from from/to, whose UTC-vs-IST comparison is a known,
         * separate issue left unchanged here.
         */
        $bookedOn = $request->query('bookedOn');
        if ($bookedOn !== null) {
            if (!is_string($bookedOn) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $bookedOn, $m)
                || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw HttpException::validation(['bookedOn' => ['Booking date must be a valid date (YYYY-MM-DD).']]);
            }
            [$params['booked_from'], $params['booked_to']] = Clock::businessDayRangeUtc($bookedOn);
            $where[] = 'o.order_date >= :booked_from AND o.order_date < :booked_to';
        }
        // P32 — only orders a salesperson booked (see SALESPERSON_BOOKING_SQL). The one accepted value is explicit so a
        // typo is refused rather than silently listing everything.
        $bookedBy = $request->query('bookedBy');
        if ($bookedBy !== null) {
            if ($bookedBy !== 'SALES_EXECUTIVE') {
                throw HttpException::validation(['bookedBy' => ['bookedBy must be SALES_EXECUTIVE.']]);
            }
            $where[] = self::SALESPERSON_BOOKING_SQL;
        }

        $whereSql = implode(' AND ', $where) . ' ' . $scopeSql;

        // One pass gives the count and the combined saved order value of EVERY matching order, not just this page.
        $aggregate = Database::selectOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(o.total_amount),0) AS amount
               FROM orders o JOIN retailers r ON r.id = o.retailer_id WHERE $whereSql",
            $params
        );
        $total = (int) $aggregate['n'];

        $rows = Database::select(
            sprintf(
                'SELECT o.*, r.shop_name, r.code AS retailer_code,
                        u.name AS executive_name, se.employee_code,
                        pu.name AS placed_by_name,
                        i.invoice_number,
                        EXISTS(SELECT 1 FROM order_rate_change_requests rcr
                                WHERE rcr.order_id = o.id AND rcr.status = "PENDING") AS has_pending_rate_request
                   FROM orders o
                   JOIN retailers r ON r.id = o.retailer_id
                   LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
                   LEFT JOIN users u ON u.id = se.user_id
                   LEFT JOIN users pu ON pu.id = o.placed_by_user_id
                   LEFT JOIN invoices i ON i.order_id = o.id
                  WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql, $query->orderBy('o'), $query->perPage, $query->offset()
            ),
            $params
        );

        // Vehicle Planning Phase 6E3B — Admin-only, batched across this one
        // page of rows (never per-row: a fixed 2 extra queries regardless of
        // page size, the same batching shape VehiclePlanService::detail()
        // already established for this exact computation). Never computed
        // for a non-Admin caller — nothing here is a business-critical field
        // for a Retailer/Sales Executive, and skipping it for them is two
        // fewer queries on every one of their own list requests.
        $podStatusByOrder = [];
        if (Auth::role() === 'SUPER_ADMIN') {
            $orderIds = array_column($rows, 'id');
            $evidenceTypesByOrder = PodEvidenceService::attachedEvidenceTypesByOrder($orderIds, Auth::tenantId());
            $exceptionsByOrder = PodEvidenceService::deliveredExceptionFlagsByOrder($orderIds, Auth::tenantId());
            foreach ($rows as $row) {
                $podStatusByOrder[$row['id']] = PodEvidenceService::derivePodStatus(
                    (string) $row['status'],
                    $evidenceTypesByOrder[$row['id']] ?? [],
                    $exceptionsByOrder[$row['id']] ?? []
                );
            }
        }

        $positions = OrderFinancialPosition::collectibleForOrders(Auth::tenantId(), $rows);

        // Response::paginated()'s meta plus P32's totalAmount (additive: existing readers ignore it).
        Response::json(
            array_map(fn (array $row): array => $this->presentRow($row, $podStatusByOrder[$row['id']] ?? null, $positions[$row['id']] ?? null), $rows),
            200,
            [
                'page' => $query->page,
                'perPage' => $query->perPage,
                'total' => $total,
                'totalPages' => $query->perPage > 0 ? (int) ceil($total / $query->perPage) : 0,
                'totalAmount' => (float) $aggregate['amount'],
            ]
        );
    }

    public function show(Request $request, array $params): never
    {
        $order = $this->find($params['id']);

        $order['items'] = Database::select(
            'SELECT * FROM order_items WHERE order_id = :id ORDER BY created_at ASC',
            ['id' => $order['id']]
        );

        $order['statusHistory'] = Database::select(
            'SELECT h.*, u.name AS changed_by_name
               FROM order_status_history h
               LEFT JOIN users u ON u.id = h.changed_by_user_id
              WHERE h.order_id = :id ORDER BY h.created_at ASC',
            ['id' => $order['id']]
        );

        // Vehicle Planning Phase 6E3B — Admin-only, same derivation
        // VehiclePlanService::detail()/OrderController::index() already use.
        // A single order, so 2 extra queries here (never batched — there is
        // nothing to batch against for one row) is the honest cost, not an
        // N+1 concern.
        $podStatus = null;
        if (Auth::role() === 'SUPER_ADMIN') {
            $tenantId = Auth::tenantId();
            $evidenceTypes = PodEvidenceService::attachedEvidenceTypesByOrder([$order['id']], $tenantId)[$order['id']] ?? [];
            $exceptions = PodEvidenceService::deliveredExceptionFlagsByOrder([$order['id']], $tenantId)[$order['id']] ?? [];
            $podStatus = PodEvidenceService::derivePodStatus((string) $order['status'], $evidenceTypes, $exceptions);
        }

        $presented = $this->presentRow($order, $podStatus);

        // The UI asks which buttons to show rather than keeping its own copy
        // of the state machine.
        // Only what this role may actually request (2026-09-29 handover findings OBS-10/OBS-2), so the screen never
        // offers a button the server will refuse. The server re-checks everything in OrderService::transition().
        $allowed = OrderStatus::allowedFor(Auth::role(), (string) $order['status'], ($order['invoice_number'] ?? null) !== null);
        if (in_array('DELIVERED', $allowed, true) && OrderService::hasItemLevelDelivery(Auth::tenantId(), (string) $order['id'])) {
            $allowed = array_values(array_diff($allowed, ['DELIVERED']));
        }
        // P28b — the cancellation guard, so the screen never offers a cancel the server refuses and asks for the
        // physical-return confirmation exactly when the server requires it.
        $presented['cancellation'] = null;
        if (in_array('CANCELLED', $allowed, true) && in_array((string) $order['status'], ['DISPATCHED', 'OUT_FOR_DELIVERY'], true)) {
            $guard = OrderService::cancellationGuard($order);
            if ($guard['mode'] === 'REFUSED') {
                $allowed = array_values(array_diff($allowed, ['CANCELLED']));
            }
            $presented['cancellation'] = $guard;
        }
        // P28b — the server refuses a manual Out for Delivery / Delivered once the order's vehicle trips are over and it
        // is not out again (OrderService::tripStatusRefusal); the screen does not offer them either.
        foreach (['OUT_FOR_DELIVERY', 'DELIVERED'] as $to) {
            if (in_array($to, $allowed, true) && OrderService::tripStatusRefusal($order, $to) !== null) {
                $allowed = array_values(array_diff($allowed, [$to]));
            }
        }
        // P35 — while this order's company dispatches only through a vehicle plan, the generic Dispatched button is not
        // offered (the server refuses it); the screen points to vehicle planning instead.
        $presented['vehiclePlanRequired'] = false;
        if (in_array('DISPATCHED', $allowed, true) && OrderService::vehiclePlanRequired(Auth::tenantId())) {
            $allowed = array_values(array_diff($allowed, ['DISPATCHED']));
            $presented['vehiclePlanRequired'] = true;
        }
        $presented['allowedTransitions'] = $allowed;
        $presented['items'] = array_map([$this, 'camel'], $order['items']);
        // The timeline reads `entry.changedBy.name`, so the joined name has to
        // arrive nested rather than as a flat `changedByName` beside it.
        $presented['statusHistory'] = array_map(function (array $entry): array {
            $out = $this->camel($entry);
            $out['changedBy'] = ($entry['changed_by_name'] ?? null) === null ? null : [
                'id' => $entry['changed_by_user_id'] ?? null,
                'name' => $entry['changed_by_name'],
            ];

            return $out;
        }, $order['statusHistory']);

        Response::json($presented);
    }

    public function store(Request $request): never
    {
        // POST /orders is registered for every authenticated role. Only the office, sales executives and retailers
        // place orders; DRIVER (added with Vehicle Planning 5A, after this route was opened) delivers them. Without this
        // a driver could order for any shop — OrderService books it to that shop's executive (sales, target, incentive).
        if (!in_array(Auth::role(), ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER'], true)) {
            throw HttpException::forbidden('Your role cannot place orders.');
        }

        $data = Validator::validate($request->all(), [
            'retailerId' => 'required|uuid',
            'notes' => 'nullable|string|max:1000',
            'expectedDate' => 'nullable|date',
            'submissionKey' => 'nullable|uuid',
        ]);

        $items = $request->input('items');

        if (!is_array($items) || $items === []) {
            throw HttpException::businessRule('items', 'Add at least one product to the order.');
        }
        if (count($items) > 200) {
            throw HttpException::businessRule('items', 'An order may contain at most 200 lines.');
        }

        $retailerId = $data['retailerId'];

        // A retailer ordering through the portal can only ever order for
        // itself.
        if (Auth::role() === 'RETAILER') {
            if ($retailerId !== Auth::retailerId()) {
                throw HttpException::forbidden('You can only place orders for your own shop.');
            }
        }

        /*
         * An executive may only order for shops assigned to them.
         *
         * Without this the order is still created with their id on it, so a
         * rep could book against a colleague's shop and take the volume, the
         * target credit and the incentive with it. The retailer list is
         * already scoped — but a filtered list is not access control.
         */
        if (Auth::role() === 'SALES_EXECUTIVE') {
            $assigned = Database::scalar(
                'SELECT 1 FROM retailers
                  WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL AND sales_executive_id = :e',
                ['id' => $retailerId, 't' => Auth::tenantId(), 'e' => Auth::salesExecutiveId() ?? '__none__']
            );

            if ($assigned === null) {
                throw HttpException::forbidden(
                    'That shop is not assigned to you. Ask the office to reassign it before ordering.');
            }
        }

        /*
         * P29b — a retry of a submission that already went through gets that order back (`replayed`), never a second
         * order. Checked after the access checks above, so a key never reveals an order the caller could not place.
         * Two copies of one submission arriving together are settled by the unique key: the loser's insert fails as
         * a duplicate, and it answers with the winner's order.
         */
        $submissionKey = $data['submissionKey'] ?? null;
        header('X-SADMS-Submission-Keys: 1');   // see RetailerController::index
        $orderId = $submissionKey === null ? null : OrderService::findSubmission($submissionKey, $retailerId, $items);
        $replayed = $orderId !== null;

        if ($orderId === null) {
            try {
                $orderId = OrderService::create($retailerId, $items, $data['notes'] ?? null, $data['expectedDate'] ?? null, $submissionKey);
            } catch (\PDOException $e) {
                if ($submissionKey === null || !str_contains($e->getMessage(), 'uq_orders_submission')) {
                    throw $e;
                }
                $orderId = OrderService::findSubmission($submissionKey, $retailerId, $items) ?? throw $e;
                $replayed = true;
            }
        }

        $order = $this->find($orderId);

        if (!$replayed) {
            Audit::record('created', 'order', $orderId, 'Placed order ' . $order['order_number']);
        }

        Response::created($this->presentRow($order) + ['replayed' => $replayed]);
    }

    public function transition(Request $request, array $params): never
    {
        $data = Validator::validate($request->all(), [
            'status' => 'required|in:APPROVED,PACKED,DISPATCHED,OUT_FOR_DELIVERY,DELIVERED,CANCELLED,REJECTED',
            'remarks' => 'nullable|string|max:500',
            // P28b — required only when cancelling an order whose trips all predate trip stock reconciliation.
            'physicalReturnConfirmed' => 'nullable|bool',
        ]);

        $permitted = OrderStatus::PERMITTED_BY_ROLE[Auth::role()] ?? [];

        if (!in_array($data['status'], $permitted, true)) {
            throw HttpException::forbidden(
                'Your role cannot move an order to ' . strtolower(str_replace('_', ' ', $data['status'])) . '.');
        }

        // Scope check before the service touches anything.
        $order = $this->find($params['id']);

        OrderService::transition($order['id'], $data['status'], $data['remarks'] ?? null, false, filter_var($data['physicalReturnConfirmed'] ?? false, FILTER_VALIDATE_BOOLEAN));

        Audit::record('status_changed', 'order', $order['id'],
            $order['order_number'] . ' -> ' . $data['status']);

        Response::json($this->presentRow($this->find($order['id'])));
    }

    public function invoice(Request $request, array $params): never
    {
        $order = $this->find($params['id']);

        $invoice = Database::selectOne('SELECT * FROM invoices WHERE order_id = :id', ['id' => $order['id']]);

        if ($invoice === null) {
            throw HttpException::notFound('Invoice — one is raised when the order is dispatched');
        }

        Response::json($this->camel($invoice));
    }

    /** The admin's action list: everything waiting on a decision. */
    public function pendingQueue(Request $request): never
    {
        $rows = Database::select(
            "SELECT o.*, r.shop_name, u.name AS executive_name
               FROM orders o
               JOIN retailers r ON r.id = o.retailer_id
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users u ON u.id = se.user_id
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL
                AND o.status IN ('PENDING','APPROVED','PACKED')
              ORDER BY o.order_date DESC LIMIT 50",
            ['t' => Auth::tenantId()]
        );

        $positions = OrderFinancialPosition::collectibleForOrders(Auth::tenantId(), $rows);

        Response::json(array_map(fn (array $row): array => $this->presentRow($row, null, $positions[$row['id']] ?? null), $rows));
    }

    // -----------------------------------------------------------------

    private function find(string $id): array
    {
        [$scopeSql, $scopeParams] = Auth::orderScope('o');

        $row = Database::selectOne(
            'SELECT o.*, r.shop_name, r.code AS retailer_code, r.gstin AS retailer_gstin,
                    r.phone AS retailer_phone,
                    u.name AS executive_name, se.employee_code,
                    pu.name AS placed_by_name,
                    i.invoice_number, i.invoice_date, i.total_amount AS invoice_total,
                    a.address_line1, a.address_line2, a.city, a.pincode, a.state_code,
                    EXISTS(SELECT 1 FROM order_rate_change_requests rcr
                            WHERE rcr.order_id = o.id AND rcr.status = "PENDING") AS has_pending_rate_request
               FROM orders o
               JOIN retailers r ON r.id = o.retailer_id
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users u ON u.id = se.user_id
               LEFT JOIN users pu ON pu.id = o.placed_by_user_id
               LEFT JOIN invoices i ON i.order_id = o.id
               LEFT JOIN retailer_addresses a ON a.id = o.delivery_address_id
              WHERE o.id = :id AND o.tenant_id = :t AND o.deleted_at IS NULL ' . $scopeSql,
            ['id' => $id, 't' => Auth::tenantId()] + $scopeParams
        );

        // 404 rather than 403 — confirming an order exists but is not yours
        // still leaks that it exists.
        if ($row === null) {
            throw HttpException::notFound('Order');
        }

        return $row;
    }

    private function camel(array $row): array
    {
        return Presenter::row($row);
    }

    /**
     * @param string|null $podStatus Vehicle Planning Phase 6E3B — the
     *        caller's own already-computed value (index() batches across a
     *        page, show() computes one), never derived in here: this method
     *        has no order-id list to batch against and must not run its own
     *        per-row query. Null for any non-Admin caller, or omitted
     *        entirely (never present in the response) rather than guessed.
     */
    private function presentRow(array $row, ?string $podStatus = null, ?array $position = null): array
    {
        $out = Presenter::row(array_diff_key($row, ['items' => 1, 'statusHistory' => 1, 'submission_key' => 1]));

        if ($podStatus !== null) {
            $out['podStatus'] = $podStatus;
        }

        /*
         * Derived purely from columns `orders.*` already selected above —
         * paidAmount/paymentStatus come through Presenter::row() the same
         * way, no extra payments query per row (index() would otherwise be
         * N+1 across a page of orders). paid_amount is itself a cache
         * PaymentService keeps in sync, never read fresh from payments here.
         *
         * 2026-09-26 — balance is the COLLECTIBLE amount
         * (OrderFinancialPosition: issued invoice total once invoiced, minus
         * issued credit notes, net of refunds; order total before invoicing),
         * the same figure PaymentService::create() enforces. Lists pass a
         * batched position; a single row computes its own (3 small queries).
         */
        $position ??= OrderFinancialPosition::collectibleForOrders((string) $row['tenant_id'], [$row])[(string) $row['id']];
        $out['balance'] = Money::toFloat($position['outstanding']);

        // Shapes the React app already expects from the Node API.
        $out['retailer'] = [
            'id' => $row['retailer_id'],
            'shopName' => $row['shop_name'] ?? null,
            'code' => $row['retailer_code'] ?? null,
            'phone' => $row['retailer_phone'] ?? null,
            'gstin' => $row['retailer_gstin'] ?? null,
        ];

        $out['salesExecutive'] = $row['sales_executive_id'] === null ? null : [
            'id' => $row['sales_executive_id'],
            'employeeCode' => $row['employee_code'] ?? null,
            'user' => ['name' => $row['executive_name'] ?? null],
        ];

        /*
         * Always an object, never null. The screen reads `placedBy.name`
         * without a guard, so a null here is a blank page rather than a
         * missing name — which is exactly how this endpoint failed.
         */
        $out['placedBy'] = [
            'id' => $row['placed_by_user_id'] ?? null,
            'name' => $row['placed_by_name'] ?? 'Unknown',
        ];

        $out['invoice'] = ($row['invoice_number'] ?? null) === null
            ? null
            : [
                'invoiceNumber' => $row['invoice_number'],
                'invoiceDate' => $row['invoice_date'] ?? null,
                'totalAmount' => isset($row['invoice_total']) ? (float) $row['invoice_total'] : null,
            ];

        $out['deliveryAddress'] = ($row['address_line1'] ?? null) === null ? null : [
            'addressLine1' => $row['address_line1'],
            'addressLine2' => $row['address_line2'] ?? null,
            'city' => $row['city'] ?? null,
            'pincode' => $row['pincode'] ?? null,
            'stateCode' => $row['state_code'] ?? null,
        ];

        return $out;
    }
}
