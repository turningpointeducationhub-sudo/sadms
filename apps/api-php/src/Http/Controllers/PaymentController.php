<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Presenter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\PaymentService;

/**
 * Payment / collection tracking — the HTTP boundary. All business rules
 * (overpayment, order-status eligibility, idempotency, the cache sync) live
 * in PaymentService; this class validates input, enforces role/scope, and
 * shapes the response.
 */
final class PaymentController
{
    private const SORTABLE = ['paid_on', 'created_at', 'amount'];

    /**
     * Order total / received / balance / status, plus history — newest
     * first. Open to any authenticated role (`['*']` at the route); a
     * Sales Executive or Retailer only ever reaches their own order because
     * Auth::orderScope() is applied to the lookup below, the same rule
     * OrderController::show() and OrderController::invoice() already use.
     */
    public function forOrder(Request $request, array $params): never
    {
        $order = $this->findOrder($params['orderId']);

        $summary = PaymentService::summaryForOrder($order);
        $summary['payments'] = PaymentService::listForOrder((string) $order['tenant_id'], (string) $order['id']);

        Response::json($summary);
    }

    /**
     * SUPER_ADMIN or SALES_EXECUTIVE (own scoped order) only — a Retailer
     * cannot record a payment in V1. Enforced at the route AND re-checked
     * here: this repo has no local copy of the actual request router/
     * front controller (production-only), so a financial write does not
     * rely solely on a role gate this codebase cannot verify.
     */
    public function store(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE');

        $order = $this->findOrder($params['orderId']);

        $raw = $request->all();
        foreach (['reference', 'notes'] as $field) {
            if (isset($raw[$field]) && is_string($raw[$field])) {
                $raw[$field] = trim($raw[$field]);
            }
        }

        $data = Validator::validate($raw, [
            'amount' => 'required|number|min:0.01',
            // CREDIT is deliberately not in this list — see
            // PaymentService::METHODS for why it is never a receipt.
            'method' => 'required|in:CASH,UPI,CHEQUE,BANK_TRANSFER',
            'paidOn' => 'required|date',
            'reference' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:500',
            'idempotencyKey' => 'required|string|max:64',
        ]);

        $payment = PaymentService::create((string) $order['id'], [
            'amount' => (string) $data['amount'],
            'method' => (string) $data['method'],
            'paidOn' => (string) $data['paidOn'],
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'idempotencyKey' => (string) $data['idempotencyKey'],
        ]);

        Response::created(['payment' => $payment]);
    }

    /**
     * SUPER_ADMIN: every payment tenant-wide. SALES_EXECUTIVE: only
     * payments they personally collected — filtered by received_by_id,
     * never by which orders they can see, so a payment stays visible to the
     * rep who took it even if the shop is later reassigned.
     */
    public function index(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE');

        $query = new ListQuery($request, self::SORTABLE, 'paid_on', 'desc');
        $tenantId = Auth::tenantId();

        $where = ['p.tenant_id = :tenant'];
        $params = ['tenant' => $tenantId];

        if (Auth::role() === 'SALES_EXECUTIVE') {
            $where[] = 'p.received_by_id = :self';
            $params['self'] = Auth::id();
        }

        $from = $request->query('from');
        if (is_string($from) && $from !== '') {
            $where[] = 'p.paid_on >= :from';
            $params['from'] = $from . ' 00:00:00';
        }

        $to = $request->query('to');
        if (is_string($to) && $to !== '') {
            $where[] = 'p.paid_on <= :to';
            $params['to'] = $to . ' 23:59:59';
        }

        $method = $request->query('method');
        if (is_string($method) && $method !== '') {
            $where[] = 'p.method = :method';
            $params['method'] = $method;
        }

        $retailerId = $request->query('retailerId');
        if (is_string($retailerId) && $retailerId !== '') {
            $where[] = 'p.retailer_id = :retailer';
            $params['retailer'] = $retailerId;
        }

        // Admin-only filter: SALES_EXECUTIVE is already pinned to their own
        // received_by_id above, so honouring this from them as well would
        // let one executive's own-scope query silently widen to another's.
        $salesExecutiveId = $request->query('salesExecutiveId');
        if (Auth::role() === 'SUPER_ADMIN' && is_string($salesExecutiveId) && $salesExecutiveId !== '') {
            $where[] = 'p.received_by_id = (SELECT user_id FROM sales_executives WHERE id = :exec)';
            $params['exec'] = $salesExecutiveId;
        }

        $whereSql = implode(' AND ', $where);

        $total = (int) Database::scalar("SELECT COUNT(*) FROM payments p WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                'SELECT p.*, o.order_number, r.shop_name AS retailer_name, r.code AS retailer_code,
                        u.name AS received_by_name
                   FROM payments p
                   LEFT JOIN orders o ON o.id = p.order_id
                   JOIN retailers r ON r.id = p.retailer_id
                   LEFT JOIN users u ON u.id = p.received_by_id
                  WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql, $query->orderBy('p', 'id'), $query->perPage, $query->offset()
            ),
            $params
        );

        Response::paginated(array_map([$this, 'presentListRow'], $rows), $total, $query->page, $query->perPage);
    }

    /** SUPER_ADMIN only. Enforced at the route AND re-checked here — see store(). */
    public function reverse(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        if (isset($raw['reason']) && is_string($raw['reason'])) {
            $raw['reason'] = trim($raw['reason']);
        }

        $data = Validator::validate($raw, ['reason' => 'required|string|max:500']);

        $payment = PaymentService::reverse($params['paymentId'], (string) $data['reason']);

        Response::json(['payment' => $payment]);
    }

    // -----------------------------------------------------------------

    /**
     * Every order lookup here goes through the same tenant+role scope
     * OrderController::find() uses — 404 rather than 403 when it exists but
     * belongs to someone else, for the same reason that class gives:
     * confirming existence is itself a leak.
     */
    private function findOrder(string $orderId): array
    {
        [$scopeSql, $scopeParams] = Auth::orderScope('o');

        $order = Database::selectOne(
            'SELECT o.* FROM orders o
              WHERE o.id = :id AND o.tenant_id = :t AND o.deleted_at IS NULL ' . $scopeSql,
            ['id' => $orderId, 't' => Auth::tenantId()] + $scopeParams
        );

        return $order ?? throw HttpException::notFound('Order');
    }

    private function presentListRow(array $row): array
    {
        $out = Presenter::row(array_diff_key($row, ['received_by_name' => 1]));

        $out['receivedBy'] = $row['received_by_id'] === null ? null : [
            'id' => $row['received_by_id'],
            'name' => $row['received_by_name'] ?? 'Unknown',
        ];
        $out['status'] = $row['reversed_at'] === null ? 'active' : 'reversed';

        return $out;
    }
}
