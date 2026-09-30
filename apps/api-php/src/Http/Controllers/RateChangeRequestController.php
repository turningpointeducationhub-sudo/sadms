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
use App\Domain\OrderService;
use App\Support\Clock;
use App\Support\Gst;
use App\Support\Money;
use App\Support\Uuid;

/**
 * One order, one line, one special rate — never the product master, never
 * a future order.
 *
 * A Sales Executive proposes a different rate for a single order_item on an
 * order that is still PENDING; only a SUPER_ADMIN decides. Modeled directly
 * on BeatChangeRequestController: a request row records intent, it does not
 * itself move anything — approval is the one place that writes a new price,
 * and it writes it onto that one order_item row alone. products.retailer_price
 * and price_list_items.price are never read for writing, only order_items and
 * orders — an order is a priced snapshot the moment it exists, and this only
 * ever revises that one snapshot, never the catalogue behind it.
 */
final class RateChangeRequestController
{
    private const SORTABLE = ['requested_at', 'decided_at', 'status'];

    /**
     * A Sales Executive proposes a rate for one line of their own order.
     *
     * Every relationship here is re-verified server-side — order ownership,
     * order status, and that the item actually belongs to the order — never
     * trusted from what the client happened to send.
     */
    public function create(Request $request, array $params): never
    {
        $executiveId = Auth::salesExecutiveId();

        if ($executiveId === null) {
            throw HttpException::forbidden('Your account is not linked to a sales executive profile.');
        }

        $tenantId = Auth::tenantId();
        $orderId = $params['orderId'];

        $raw = $request->all();
        if (isset($raw['reason']) && is_string($raw['reason'])) {
            $raw['reason'] = trim($raw['reason']);
        }

        $data = Validator::validate($raw, [
            'orderItemId' => 'required|uuid',
            'requestedRate' => 'required|number|min:0.01',
            'reason' => 'nullable|string|max:500',
        ]);
        $orderItemId = (string) $data['orderItemId'];
        $requestedRate = Money::money((string) $data['requestedRate']);
        $reason = isset($data['reason']) && $data['reason'] !== '' ? (string) $data['reason'] : null;

        [$scopeSql, $scopeParams] = Auth::orderScope('o');

        $order = Database::selectOne(
            'SELECT id, status FROM orders o
              WHERE o.id = :id AND o.tenant_id = :t AND o.deleted_at IS NULL ' . $scopeSql,
            ['id' => $orderId, 't' => $tenantId] + $scopeParams
        );

        // 404 rather than 403: confirming an order exists but belongs to
        // someone else is itself a leak — same rule OrderController::find() follows.
        if ($order === null) {
            throw HttpException::notFound('Order');
        }

        if ($order['status'] !== 'PENDING') {
            throw HttpException::businessRule('orderId',
                'A rate change can only be requested while the order is pending.');
        }

        $item = Database::selectOne(
            'SELECT id, product_id, unit_price FROM order_items WHERE id = :id AND order_id = :order',
            ['id' => $orderItemId, 'order' => $orderId]
        );

        if ($item === null) {
            throw HttpException::notFound('Order item');
        }

        $originalRate = Money::money((string) $item['unit_price']);

        if (Money::compare($requestedRate, $originalRate) === 0) {
            throw HttpException::businessRule('requestedRate',
                'That is already this item\'s current rate.');
        }

        try {
            $created = Database::transaction(function () use (
                $tenantId, $orderId, $orderItemId, $item, $executiveId, $originalRate, $requestedRate, $reason
            ): array {
                // Locked re-check: the friendly SELECT above is not what actually
                // prevents two requests racing into two PENDING rows for the same
                // item — this is.
                $existing = Database::select(
                    'SELECT status FROM order_rate_change_requests
                      WHERE order_item_id = :item AND status IN ("PENDING", "APPROVED")
                      FOR UPDATE',
                    ['item' => $orderItemId]
                );

                foreach ($existing as $row) {
                    if ($row['status'] === 'APPROVED') {
                        throw HttpException::conflict('A rate change has already been approved for this item.');
                    }
                    if ($row['status'] === 'PENDING') {
                        throw HttpException::conflict('A rate change request for this item is already awaiting a decision.');
                    }
                }

                $id = Uuid::v4();

                Database::insert('order_rate_change_requests', [
                    'id' => $id,
                    'tenant_id' => $tenantId,
                    'order_id' => $orderId,
                    'order_item_id' => $orderItemId,
                    'product_id' => $item['product_id'],
                    'sales_executive_id' => $executiveId,
                    'original_rate' => $originalRate,
                    'requested_rate' => $requestedRate,
                    'reason' => $reason,
                    'status' => 'PENDING',
                    'requested_at' => Clock::utc(),
                    'created_at' => Clock::utc(),
                    'updated_at' => Clock::utc(),
                ]);

                return $this->find($id, $tenantId);
            });
        } catch (\PDOException $e) {
            /*
             * Two requests for the same brand-new item (no existing row yet)
             * both taking the FOR UPDATE gap lock, then both trying to
             * INSERT into it, is the textbook InnoDB insert-insert deadlock
             * — confirmed under real concurrent load, not just sequential
             * tests. The data is never at risk (the loser's transaction is
             * rolled back whole), only its error message was wrong: without
             * this, the loser saw a raw "Deadlock found" 500 instead of the
             * same friendly conflict the SELECT ... FOR UPDATE above is
             * already meant to produce when it loses the race normally.
             */
            if (str_contains($e->getMessage(), '1213') || str_contains($e->getMessage(), '40001')) {
                throw HttpException::conflict('A rate change request for this item is already awaiting a decision.');
            }

            throw $e;
        }

        Audit::record('requested', 'order_rate_change_request', $created['id'],
            sprintf('Requested rate %s for order item %s (was %s)', $requestedRate, $orderItemId, $originalRate));

        Response::created(['request' => $this->present($created)]);
    }

    /**
     * Every rate request (any status) for one order — what OrderDetailPage
     * reads to show each line's current request state. A Sales Executive
     * may only read their own order's requests; the same Auth::orderScope()
     * create() itself uses.
     */
    public function forOrder(Request $request, array $params): never
    {
        $tenantId = Auth::tenantId();
        $orderId = $params['orderId'];

        [$scopeSql, $scopeParams] = Auth::orderScope('o');

        $order = Database::selectOne(
            'SELECT id FROM orders o WHERE o.id = :id AND o.tenant_id = :t AND o.deleted_at IS NULL ' . $scopeSql,
            ['id' => $orderId, 't' => $tenantId] + $scopeParams
        );

        if ($order === null) {
            throw HttpException::notFound('Order');
        }

        $rows = Database::select(
            'SELECT rcr.*, du.name AS decided_by_name
               FROM order_rate_change_requests rcr
               LEFT JOIN users du ON du.id = rcr.decided_by_id
              WHERE rcr.order_id = :order AND rcr.tenant_id = :t
              ORDER BY rcr.requested_at DESC',
            ['order' => $orderId, 't' => $tenantId]
        );

        Response::json(['requests' => array_map([$this, 'present'], $rows)]);
    }

    /**
     * SUPER_ADMIN's review queue — ?status=PENDING for the approval list,
     * omitted for the full history. Filterable by salesperson and date the
     * same way OrdersPage's own filters already work.
     */
    public function index(Request $request): never
    {
        $query = new ListQuery($request, self::SORTABLE, 'requested_at', 'desc');

        $where = ['rcr.tenant_id = :tenant'];
        $params = ['tenant' => Auth::tenantId()];

        $status = $request->query('status');
        if (is_string($status) && $status !== '') {
            $where[] = 'rcr.status = :status';
            $params['status'] = $status;
        }

        $salesExecutiveId = $request->query('salesExecutiveId');
        if (is_string($salesExecutiveId) && $salesExecutiveId !== '') {
            $where[] = 'rcr.sales_executive_id = :exec';
            $params['exec'] = $salesExecutiveId;
        }

        $from = $request->query('from');
        if (is_string($from) && $from !== '') {
            $where[] = 'rcr.requested_at >= :from';
            $params['from'] = $from . ' 00:00:00';
        }

        $to = $request->query('to');
        if (is_string($to) && $to !== '') {
            $where[] = 'rcr.requested_at <= :to';
            $params['to'] = $to . ' 23:59:59';
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::scalar("SELECT COUNT(*) FROM order_rate_change_requests rcr WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                'SELECT rcr.*, o.order_number, o.status AS order_status,
                        r.shop_name AS retailer_name,
                        u.name AS executive_name, se.employee_code,
                        oi.product_name, oi.sku,
                        du.name AS decided_by_name
                   FROM order_rate_change_requests rcr
                   JOIN orders o ON o.id = rcr.order_id
                   JOIN retailers r ON r.id = o.retailer_id
                   JOIN sales_executives se ON se.id = rcr.sales_executive_id
                   JOIN users u ON u.id = se.user_id
                   JOIN order_items oi ON oi.id = rcr.order_item_id
                   LEFT JOIN users du ON du.id = rcr.decided_by_id
                  WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql, $query->orderBy('rcr'), $query->perPage, $query->offset()
            ),
            $params
        );

        Response::paginated(array_map([$this, 'present'], $rows), $total, $query->page, $query->perPage);
    }

    public function approve(Request $request, array $params): never
    {
        $this->decide($params['id'], true, $request);
    }

    public function reject(Request $request, array $params): never
    {
        $this->decide($params['id'], false, $request);
    }

    /**
     * Approve: recalculate the one order_item using the requested rate
     * (via the same Gst::line() every order already goes through), then
     * re-sum the parent order's totals (via OrderService::recalculateTotals(),
     * the same aggregation create() itself uses). Reject: touch nothing but
     * the request row itself.
     *
     * Everything the request asserted at creation is re-verified fresh,
     * under a row lock, because the world may have moved between the
     * request and the decision — the order could have left PENDING in the
     * meantime, for instance.
     */
    private function decide(string $id, bool $approve, Request $request): never
    {
        $tenantId = Auth::tenantId();
        $remarks = Validator::validate($request->all(), ['remarks' => 'nullable|string|max:500'])['remarks'] ?? null;

        $updated = Database::transaction(function () use ($id, $tenantId, $approve, $remarks): array {
            $existing = Database::selectOne(
                'SELECT * FROM order_rate_change_requests WHERE id = :id AND tenant_id = :t FOR UPDATE',
                ['id' => $id, 't' => $tenantId]
            );

            if ($existing === null) {
                throw HttpException::notFound('Rate change request');
            }

            if ($existing['status'] !== 'PENDING') {
                throw HttpException::conflict('This request has already been decided.');
            }

            // Lock the parent order too — a status change racing this
            // decision must not leave the two disagreeing about whether the
            // order is still open to a rate change.
            $order = Database::lockRow('orders', (string) $existing['order_id'], $tenantId);

            if ($order === null || $order['deleted_at'] !== null) {
                throw HttpException::notFound('Order');
            }

            if ($order['status'] !== 'PENDING') {
                throw HttpException::conflict(
                    'This order is no longer pending — the rate request can no longer be decided.');
            }

            if ($approve) {
                $item = Database::selectOne(
                    'SELECT * FROM order_items WHERE id = :id AND order_id = :order',
                    ['id' => (string) $existing['order_item_id'], 'order' => (string) $existing['order_id']]
                );

                if ($item === null) {
                    throw HttpException::notFound('Order item');
                }

                $isTaxInclusive = (int) Database::scalar(
                    'SELECT is_tax_inclusive FROM products WHERE id = :id',
                    ['id' => $item['product_id']]
                ) === 1;

                // Whichever split the line was originally computed with —
                // igst present means inter-state, cgst/sgst present means
                // not — derived from the line itself rather than re-read
                // from the retailer's current address, which is exactly the
                // "an order is a snapshot" rule OrderService::create() states.
                $isInterState = Money::compare((string) $item['igst_amount'], '0') > 0;

                $quantity = (string) $item['quantity'];
                $newUnitPrice = Money::money((string) $existing['requested_rate']);
                $discountPercent = (string) $item['discount_percent'];

                $gross = Money::mul($quantity, $newUnitPrice);
                $discountAmount = Money::money(Money::div(Money::mul($gross, $discountPercent), '100'));

                $tax = Gst::line(
                    $quantity, $newUnitPrice, $discountAmount,
                    (string) $item['tax_rate'], (string) $item['cess_rate'],
                    $isTaxInclusive, $isInterState
                );

                Database::update(
                    'order_items',
                    [
                        'unit_price' => $newUnitPrice,
                        'discount_amount' => $discountAmount,
                        'taxable_amount' => $tax['taxableAmount'],
                        'cgst_amount' => $tax['cgstAmount'],
                        'sgst_amount' => $tax['sgstAmount'],
                        'igst_amount' => $tax['igstAmount'],
                        'cess_amount' => $tax['cessAmount'],
                        'line_total' => $tax['lineTotal'],
                    ],
                    'id = :id',
                    ['id' => (string) $item['id']]
                );

                OrderService::recalculateTotals((string) $existing['order_id']);
            }

            Database::update(
                'order_rate_change_requests',
                [
                    'status' => $approve ? 'APPROVED' : 'REJECTED',
                    'decided_by_id' => Auth::id(),
                    'decided_at' => Clock::utc(),
                    'remarks' => $remarks,
                    'updated_at' => Clock::utc(),
                ],
                'id = :id AND tenant_id = :t',
                ['id' => $id, 't' => $tenantId]
            );

            return $this->find($id, $tenantId);
        });

        Audit::record($approve ? 'approved' : 'rejected', 'order_rate_change_request', $id,
            sprintf('Rate change request %s', $approve ? 'approved' : 'rejected'));

        Response::json(['request' => $this->present($updated)]);
    }

    // -----------------------------------------------------------------

    private function find(string $id, string $tenantId): array
    {
        $row = Database::selectOne(
            'SELECT rcr.*, du.name AS decided_by_name
               FROM order_rate_change_requests rcr
               LEFT JOIN users du ON du.id = rcr.decided_by_id
              WHERE rcr.id = :id AND rcr.tenant_id = :t',
            ['id' => $id, 't' => $tenantId]
        );

        return $row ?? throw HttpException::notFound('Rate change request');
    }

    private function present(array $row): array
    {
        return Presenter::row($row);
    }
}
