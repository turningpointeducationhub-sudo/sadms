<?php declare(strict_types=1);

namespace App\Assistant;

use App\Core\Auth;
use App\Core\Database;
use App\Domain\CaSalesExportService;
use App\Domain\DeliveryCollectionService;
use App\Domain\DeliveryItemProgressService;
use App\Domain\DriverPortalService;
use App\Domain\OrderFinancialPosition;
use App\Domain\OrderStatus;
use App\Domain\PaymentService;
use App\Domain\PaymentSettings;
use App\Domain\RetailerExposure;
use App\Support\Clock;
use App\Support\Money;

/**
 * P22 — the ONLY things the SADMS Help Assistant can look at. Every lookup:
 *   - is READ-ONLY (no tool writes a business table);
 *   - takes identity, role and tenant from Auth (the authenticated session), never from its arguments;
 *   - applies the same scope the app's own screens use (Auth::orderScope for orders, the Retailers scope for shops,
 *     the driver's own trips for drivers) — a record outside that scope is "not found", never revealed;
 *   - gets every amount from the existing services (PaymentService, OrderFinancialPosition, RetailerExposure,
 *     DeliveryCollectionService, DriverPortalService, CaSalesExportService) — the assistant only words them;
 *   - treats user-entered text (shop names, notes) as plain data to display, never as a command;
 *   - reports what it checked (sources) and when, and which existing screens may be opened (actions), filtered by role.
 */
final class Tools
{
    private const ROLES = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'DRIVER'];
    public const MAX_RANGE_DAYS = 92;

    /** route pattern => roles that may open it (mirrors App.tsx route guards) */
    private const ROUTES = [
        '/' => ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'DRIVER'],
        '/driver' => ['DRIVER'],
        '/my-deliveries/:id' => ['DRIVER'],
        '/orders' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'],
        '/orders/new' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'],
        '/orders/:id' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'],
        '/retailers' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'],
        '/payment-summary' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'],
        '/attendance' => ['SUPER_ADMIN', 'SALES_EXECUTIVE'],
        '/my-beat' => ['SALES_EXECUTIVE'],
        '/vehicle-plans' => ['SUPER_ADMIN'],
        '/settings/company' => ['SUPER_ADMIN'],
        '/ca-tally-export' => ['SUPER_ADMIN'],
    ];

    /** Collected while answering one question (the service turns these into sources/actions). */
    public array $sources = [];   // LIVE data actually read (each with its check time)
    /** Static help articles used (no check time — they are fixed text, not a lookup). */
    public array $topics = [];
    public array $actions = [];
    public ?array $clarify = null;
    public int $calls = 0;

    public function __construct(private readonly ?array $context = null)
    {
    }

    // ------------------------------------------------------------------------------------------- permissions

    /** Which read-only lookups each role may use. Anything else is refused before any query runs. */
    private const ROLE_TOOLS = [
        'SUPER_ADMIN' => ['search_guide', 'get_order', 'find_orders', 'get_retailer_balance', 'check_order_placement', 'explain_collectible',
            'get_upi_status', 'check_ca_export', 'summarize_activity', 'retailer_picker', 'retailers_with_balance'],
        'SALES_EXECUTIVE' => ['search_guide', 'get_order', 'find_orders', 'get_retailer_balance', 'check_order_placement', 'explain_collectible',
            'get_upi_status', 'summarize_activity', 'retailer_picker', 'retailers_with_balance'],
        'DRIVER' => ['search_guide', 'get_order', 'explain_collectible', 'get_my_deliveries', 'get_upi_status', 'summarize_activity'],
    ];

    /** @return list<string> */
    public static function namesFor(string $role): array
    {
        return self::ROLE_TOOLS[$role] ?? [];
    }

    // ------------------------------------------------------------------------------------------- dispatch

    /**
     * Run one lookup with arguments from a button or a matched typed question. Unknown tools, tools of another role, bad arguments and
     * any business error come back as {"error": ...} data — never as an exception into the conversation.
     *
     * @return array<string,mixed>
     */
    public function run(string $name, mixed $args): array
    {
        $this->calls++;
        $role = Auth::role();
        if (!in_array($name, self::namesFor($role), true)) {
            return ['error' => 'TOOL_NOT_AVAILABLE', 'message' => 'That information is not available for your role.'];
        }
        if (!is_array($args)) {
            return ['error' => 'BAD_ARGUMENTS', 'message' => 'Arguments must be an object.'];
        }
        foreach ($args as $k => $v) {
            if (!is_string($k) || (!is_null($v) && !is_string($v) && !is_int($v) && !is_float($v))) {
                return ['error' => 'BAD_ARGUMENTS', 'message' => 'Unexpected argument.'];
            }
            if (is_string($v) && mb_strlen($v) > 200) {
                return ['error' => 'BAD_ARGUMENTS', 'message' => 'Argument too long.'];
            }
        }

        try {
            $result = match ($name) {
                'search_guide' => $this->searchGuide((string) ($args['query'] ?? '')),
                'get_order' => $this->getOrder($args['order_ref'] ?? null),
                'find_orders' => $this->findOrders($args['status'] ?? null, $args['from'] ?? null, $args['to'] ?? null, $args['retailer'] ?? null),
                'get_retailer_balance' => $this->retailerBalance((string) ($args['retailer'] ?? '')),
                'check_order_placement' => $this->checkPlacement((string) ($args['retailer'] ?? ''), $args['amount'] ?? null),
                'explain_collectible' => $this->explainCollectible($args['order_ref'] ?? null),
                'get_my_deliveries' => $this->myDeliveries($args['date'] ?? null),
                'get_upi_status' => $this->upiStatus(),
                'check_ca_export' => $this->caExport((string) ($args['from'] ?? ''), (string) ($args['to'] ?? '')),
                'summarize_activity' => $this->summarize($args['from'] ?? null, $args['to'] ?? null),
                'retailer_picker' => $this->retailerPicker(),
                'retailers_with_balance' => $this->retailersWithBalance(),
            };
        } catch (\App\Core\HttpException $e) {
            return ['error' => 'NOT_AVAILABLE', 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            error_log('[assistant] tool ' . $name . ' failed: ' . get_class($e)); // no data, no message text

            return ['error' => 'CHECK_FAILED', 'message' => 'This could not be checked right now.'];
        }
        $result['checkedAt'] = Clock::utc();

        return $result;
    }

    // ------------------------------------------------------------------------------------------- tools

    private function searchGuide(string $query): array
    {
        $role = Auth::role();
        $hits = Knowledge::search($query, $role, 3);
        foreach ($hits as $h) {
            $this->addTopic($h['id']);
        }
        if ($hits !== []) {
            $screen = $hits[0]['article']['screen'] ?? null;
            if (is_array($screen)) {
                $this->addAction($screen['route'], $screen['label']);
            }
        }

        return [
            'guideVersion' => Knowledge::version(),
            'articles' => array_map(static fn (array $h): array => [
                'id' => $h['id'],
                'en' => $h['article']['body']['en'],
                'hi' => $h['article']['body']['hi'],
                'mr' => $h['article']['body']['mr'],
                'screen' => $h['article']['screen'],
            ], $hits),
            'found' => $hits !== [],
        ];
    }

    /** One named guide article for this role (demo engine), recorded as a source like a search hit. */
    public function guideArticle(string $id): ?array
    {
        $a = Knowledge::article($id, Auth::role());
        if ($a === null) {
            return null;
        }
        $this->calls++;
        $this->addTopic($id);
        if (is_array($a['screen'] ?? null)) {
            $this->addAction($a['screen']['route'], $a['screen']['label']);
        }

        return $a;
    }

    private function getOrder(mixed $ref): array
    {
        $order = $this->resolveOrder($ref);
        if (isset($order['error']) || isset($order['clarify'])) {
            return $order;
        }
        $tenantId = Auth::tenantId();
        $role = Auth::role();
        $this->addSource('order', 'Order ' . $order['order_number']);

        if ($role === 'DRIVER') {
            $this->addAction('/my-deliveries/' . $order['_plan_id'], 'Trip ' . $order['_plan_number']);

            return ['order' => $this->driverOrderView($order)];
        }

        $summary = PaymentService::summaryForOrder($order);
        $pending = DeliveryCollectionService::pendingChequeTotal($tenantId, (string) $order['id']);
        $invoice = Database::selectOne('SELECT invoice_number, total_amount FROM invoices WHERE tenant_id = :t AND order_id = :o', ['t' => $tenantId, 'o' => $order['id']]);
        $last = $this->lastAttempt((string) $order['id']);
        $this->addSource('payments', 'Payments, credit notes and driver cheques of ' . $order['order_number']);
        $this->addAction('/orders/' . $order['id'], $order['order_number']);

        $outstanding = OrderFinancialPosition::collectibleExact($tenantId, $order)['outstanding'];
        $officeNow = Money::sub($outstanding, $pending);

        return ['order' => [
            'orderNumber' => $order['order_number'],
            'status' => $order['status'],
            'retailer' => ['name_untrusted' => $this->untrusted($order['_shop_name']), 'code' => $order['_shop_code']],
            'createdAt' => $order['created_at'],
            'orderTotal' => Money::toFloat((string) $order['total_amount']),
            'invoice' => $invoice === null ? null : ['number' => $invoice['invoice_number'], 'total' => Money::toFloat((string) $invoice['total_amount'])],
            'payment' => [
                'billed' => $summary['billingTotal'], 'received' => $summary['received'], 'outstanding' => $summary['outstanding'],
                'status' => $summary['paymentStatus'], 'refundDue' => $summary['refundDue'],
                'pendingDriverCheques' => Money::toFloat($pending),
                'officeCanRecordNow' => Money::compare($officeNow, '0') > 0 ? Money::toFloat(Money::money($officeNow)) : 0.0,
            ],
            'deliveryProgress' => DeliveryItemProgressService::deliveryProgress((string) $order['id']),
            'lastDeliveryAttempt' => $last,
            'allowedNextStatuses' => OrderStatus::allowedFor($role, (string) $order['status'], $invoice !== null),
            'hasInvoice' => $invoice !== null,
            // OrderService refuses approval while a rate change request is undecided.
            'pendingRateChangeRequests' => (int) Database::scalar("SELECT COUNT(*) FROM order_rate_change_requests WHERE order_id = :o AND status = 'PENDING'", ['o' => $order['id']]),
            'notes_untrusted' => $this->untrusted((string) ($order['notes'] ?? ''), 300),
        ]];
    }

    private function findOrders(mixed $status, mixed $from, mixed $to, mixed $retailer): array
    {
        $tenantId = Auth::tenantId();
        [$scopeSql, $scopeParams] = Auth::orderScope('o');
        $where = 'o.tenant_id = :t AND o.deleted_at IS NULL ' . $scopeSql;
        $params = ['t' => $tenantId] + $scopeParams;
        $statusLabel = null;
        if (is_string($status) && $status !== '') {
            $status = strtoupper($status);
            if ($status === 'OPEN') {
                $where .= " AND o.status IN ('PENDING','APPROVED','PACKED','DISPATCHED','OUT_FOR_DELIVERY')";
            } elseif (in_array($status, ['PENDING', 'APPROVED', 'PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED', 'REJECTED'], true)) {
                $where .= ' AND o.status = :st';
                $params['st'] = $status;
            } else {
                return ['error' => 'BAD_ARGUMENTS', 'message' => 'Unknown status.'];
            }
            $statusLabel = $status;
        }
        $range = null;
        if ($from !== null || $to !== null) {
            $range = $this->range($from, $to);
            if (isset($range['error'])) {
                return $range;
            }
            $where .= ' AND o.created_at >= :f AND o.created_at < :u';
            $params['f'] = $range['utcFrom'];
            $params['u'] = $range['utcTo'];
        }
        if (is_string($retailer) && trim($retailer) !== '') {
            $r = $this->resolveRetailer($retailer);
            if (isset($r['error']) || isset($r['clarify'])) {
                return $r;
            }
            $where .= ' AND o.retailer_id = :r';
            $params['r'] = $r['id'];
        }

        $counts = Database::select("SELECT o.status, COUNT(*) AS n FROM orders o WHERE $where GROUP BY o.status", $params);
        $rows = Database::select(
            "SELECT o.id, o.order_number, o.status, o.total_amount, o.paid_amount, o.created_at, r.shop_name
               FROM orders o JOIN retailers r ON r.id = o.retailer_id
              WHERE $where ORDER BY o.created_at DESC LIMIT 10",
            $params
        );
        $pos = OrderFinancialPosition::collectibleForOrders($tenantId, $rows);
        $total = array_sum(array_map(static fn (array $c): int => (int) $c['n'], $counts));
        $this->addSource('orders', 'Orders list' . ($statusLabel ? ' (' . $statusLabel . ')' : '') . ($range ? ' ' . $range['label'] : ''));
        $this->addAction('/orders', 'Orders');

        return [
            'scope' => Auth::role() === 'SALES_EXECUTIVE' ? 'your shops only' : 'all orders of this company',
            'range' => $range === null ? null : $range['label'],
            'total' => $total,
            'byStatus' => array_column(array_map(static fn (array $c): array => [$c['status'], (int) $c['n']], $counts), 1, 0),
            'latest' => array_map(static fn (array $o): array => [
                'orderNumber' => $o['order_number'], 'status' => $o['status'], 'createdAt' => $o['created_at'],
                'total' => Money::toFloat((string) $o['total_amount']),
                'outstanding' => Money::toFloat($pos[$o['id']]['outstanding'] ?? '0'),
                'retailer_untrusted' => mb_substr((string) $o['shop_name'], 0, 80),
            ], $rows),
            'shownLatest' => count($rows),
        ];
    }

    private function retailerBalance(string $query): array
    {
        $r = $this->resolveRetailer($query);
        if (isset($r['error']) || isset($r['clarify'])) {
            return $r;
        }
        $tenantId = Auth::tenantId();
        $orders = Database::select(
            "SELECT id, order_number, status, total_amount, paid_amount FROM orders
              WHERE tenant_id = :t AND retailer_id = :r AND deleted_at IS NULL AND status NOT IN ('CANCELLED','REJECTED')",
            ['t' => $tenantId, 'r' => $r['id']]
        );
        $pos = OrderFinancialPosition::collectibleForOrders($tenantId, $orders);
        $outstanding = '0';
        $open = [];
        foreach ($orders as $o) {
            $out = $pos[$o['id']]['outstanding'] ?? '0';
            $outstanding = Money::add($outstanding, $out);
            if (Money::compare($out, '0') > 0) {
                $open[] = ['orderNumber' => $o['order_number'], 'status' => $o['status'], 'outstanding' => Money::toFloat($out)];
            }
        }
        $pending = Money::money((string) (Database::scalar(
            "SELECT COALESCE(SUM(amount),0) FROM delivery_collections WHERE tenant_id = :t AND status = 'CHEQUE_PENDING'
                AND order_id IN (SELECT id FROM orders WHERE retailer_id = :r)", ['t' => $tenantId, 'r' => $r['id']]) ?? '0'));
        $exposure = RetailerExposure::forRetailer($tenantId, $r['id'])['exposure'] ?? '0.00';
        $limit = Money::money((string) $r['credit_limit']);
        $this->addSource('retailer', 'Retailer ' . $r['code'] . ' — orders, payments, credit notes, cheques');
        $this->addAction('/retailers', 'Retailers');

        usort($open, static fn (array $a, array $b): int => $b['outstanding'] <=> $a['outstanding']);

        return [
            'retailer' => ['name_untrusted' => $this->untrusted($r['shop_name']), 'code' => $r['code'], 'active' => (int) $r['is_active'] === 1],
            'outstandingTotal' => Money::toFloat(Money::money($outstanding)),
            'openOrders' => array_slice($open, 0, 8),
            'openOrderCount' => count($open),
            'pendingDriverCheques' => Money::toFloat($pending),
            'creditLimit' => Money::toFloat($limit),
            'creditExposure' => Money::toFloat($exposure),
            'creditAvailable' => Money::compare($limit, '0') > 0 ? Money::toFloat(Money::money(Money::sub($limit, $exposure))) : null,
            'note' => 'outstandingTotal = sum of order balances (invoice − credit notes − money received). creditExposure = delivered value not yet paid, used for the credit limit.',
        ];
    }

    private function checkPlacement(string $query, mixed $amount): array
    {
        $r = $this->resolveRetailer($query);
        if (isset($r['error']) || isset($r['clarify'])) {
            return $r;
        }
        $tenantId = Auth::tenantId();
        $exposure = RetailerExposure::forRetailer($tenantId, $r['id'])['exposure'] ?? '0.00';
        $limit = Money::money((string) $r['credit_limit']);
        $amt = is_numeric($amount) ? Money::money((string) $amount) : null;
        $blocks = [];
        if ((int) $r['is_active'] !== 1) {
            $blocks[] = 'RETAILER_INACTIVE';
        }
        if (Money::compare($limit, '0') > 0) {
            $projected = Money::add($exposure, $amt ?? '0');
            if (Money::compare($projected, $limit) > 0 || ($amt === null && Money::compare($exposure, $limit) >= 0)) {
                $blocks[] = 'CREDIT_LIMIT';
            }
        }
        $this->addSource('retailer', 'Retailer ' . $r['code'] . ' — status and credit');
        $this->addAction('/orders/new', 'New Order');

        return [
            'retailer' => ['name_untrusted' => $this->untrusted($r['shop_name']), 'code' => $r['code'], 'active' => (int) $r['is_active'] === 1],
            'creditLimit' => Money::toFloat($limit),
            'creditExposure' => Money::toFloat($exposure),
            'roomUnderLimit' => Money::compare($limit, '0') > 0 ? Money::toFloat(Money::money(Money::sub($limit, $exposure))) : null,
            'plannedAmount' => $amt === null ? null : Money::toFloat($amt),
            'blockingReasons' => $blocks,
            'otherChecksAtPlaceOrder' => ['inactive product', 'below minimum order quantity', 'same product twice'],
            'note' => 'No credit limit (0) means the limit check is not applied. Only Admin can change a credit limit (Retailers).',
        ];
    }

    private function explainCollectible(mixed $ref): array
    {
        $order = $this->resolveOrder($ref);
        if (isset($order['error']) || isset($order['clarify'])) {
            return $order;
        }
        $tenantId = Auth::tenantId();
        $this->addSource('order', 'Order ' . $order['order_number'] . ' — payments, credit notes, driver cheques');

        if (Auth::role() === 'DRIVER') {
            $this->addAction('/my-deliveries/' . $order['_plan_id'], 'Trip ' . $order['_plan_number']);
            if (!in_array($order['status'], ['DISPATCHED', 'OUT_FOR_DELIVERY'], true) || $order['_plan_status'] !== 'DISPATCHED') {
                return ['order' => $order['order_number'], 'status' => $order['status'], 'collectibleNow' => null,
                    'reason' => 'NOT_ON_ACTIVE_TRIP'];
            }
            try {
                $q = DriverPortalService::deliveryQuote((string) $order['_plan_id'], (string) $order['id'], ['outcome' => 'FULL']);
            } catch (\App\Core\HttpException $e) {
                return ['order' => $order['order_number'], 'collectibleNow' => null, 'reason' => 'NOTHING_LEFT_THIS_TRIP', 'message' => $e->getMessage()];
            }
            $m = $q['money'];

            return ['order' => $order['order_number'], 'basis' => 'if everything left on this trip is accepted (Full Delivery)',
                'collectibleNow' => $m['collectibleNow'], 'deliveredValueIfFull' => $m['deliveredValueToDate'],
                'moneyAlreadyReceived' => $m['moneyRetained'], 'pendingCheques' => $m['pendingCheques'],
                'invoiceOutstanding' => $m['invoiceOutstanding'],
                'rule' => 'Due now = value of goods delivered (after this attempt) − money already received − pending cheques, never above the invoice balance. A partial delivery lowers it.'];
        }

        $summary = PaymentService::summaryForOrder($order);
        $pending = DeliveryCollectionService::pendingChequeTotal($tenantId, (string) $order['id']);
        $outstanding = OrderFinancialPosition::collectibleExact($tenantId, $order)['outstanding'];
        $now = Money::sub($outstanding, $pending);
        $this->addAction('/orders/' . $order['id'], $order['order_number']);

        return ['order' => $order['order_number'],
            'outstanding' => Money::toFloat($outstanding), 'pendingDriverCheques' => Money::toFloat($pending),
            'officeCanRecordNow' => Money::compare($now, '0') > 0 ? Money::toFloat(Money::money($now)) : 0.0,
            'received' => $summary['received'], 'billed' => $summary['billingTotal'], 'paymentStatus' => $summary['paymentStatus'],
            'rule' => 'Add payment accepts at most the outstanding minus driver cheques still pending. The cheque part becomes collectible only after Admin marks the cheque cleared (it then becomes the payment) or bounced (only if the bank really returned it).'];
    }

    private function myDeliveries(mixed $date): array
    {
        $plans = DriverPortalService::listAssignedPlans();
        if (is_string($date) && $date !== '') {
            if (!$this->validDate($date)) {
                return ['error' => 'BAD_ARGUMENTS', 'message' => 'Use a date like 2026-10-07.'];
            }
            $plans = array_values(array_filter($plans, static fn (array $p): bool => (string) $p['planDate'] === $date));
        }
        $out = [];
        foreach (array_slice($plans, 0, 5) as $p) {
            $detail = DriverPortalService::planDetail((string) $p['id']);
            $c = ['delivered' => 0, 'partlyDelivered' => 0, 'cancelledAttempt' => 0, 'toDeliver' => 0, 'other' => 0];
            $orders = [];
            foreach ($detail['stops'] as $s) {
                foreach ($s['orders'] as $o) {
                    $state = $o['status'] === 'DELIVERED' ? 'delivered'
                        : (($o['latestEvent']['outcome'] ?? null) === 'PARTIAL' ? 'partlyDelivered'
                        : (($o['latestEvent']['outcome'] ?? null) === 'CANCELLED' ? 'cancelledAttempt'
                        : (in_array('DELIVERED', $o['allowedActions'], true) ? 'toDeliver' : 'other')));
                    $c[$state]++;
                    $orders[] = ['orderNumber' => $o['orderNumber'], 'state' => $state, 'shop_untrusted' => mb_substr((string) $s['retailer']['name'], 0, 80)];
                }
            }
            $out[] = ['planNumber' => $p['planNumber'], 'planDate' => $p['planDate'], 'status' => $p['status'], 'counts' => $c, 'orders' => array_slice($orders, 0, 15)];
            $this->addSource('trip', 'Trip ' . $p['planNumber']);
            if (count($this->actions) < 2) {
                $this->addAction('/my-deliveries/' . $p['id'], 'Trip ' . $p['planNumber']);
            }
        }
        if ($out === []) {
            $this->addSource('trip', 'Your assigned trips');
            $this->addAction('/driver', 'My Deliveries');
        }

        return ['trips' => $out, 'tripCount' => count($plans)];
    }

    private function upiStatus(): array
    {
        $s = PaymentSettings::forTenant(Auth::tenantId());
        $this->addSource('settings', 'Business UPI payment details (this company)');
        if (!$s['configured']) {
            $this->addAction('/settings/company', 'Company Settings');
        }

        return ['configured' => $s['configured'], 'payeeName' => $s['configured'] ? $s['payeeName'] : null,
            'whereAdminSetsIt' => 'Company Settings → UPI payment details → Save UPI details',
            'qrAlsoNeeds' => 'UPI chosen on the payment step and a valid amount (more than 0, not above the amount due)'];
    }

    private function caExport(string $from, string $to): array
    {
        if (!$this->validDate($from) || !$this->validDate($to) || $from > $to) {
            return ['error' => 'BAD_ARGUMENTS', 'message' => 'Give an invoice date range like 2026-10-01 to 2026-10-07.'];
        }
        $p = CaSalesExportService::preview($from, $to, null);
        $groups = [];
        foreach ($p['issues'] as $i) {
            $k = $i['severity'] . ':' . $i['code'];
            $groups[$k] ??= ['severity' => $i['severity'], 'code' => $i['code'], 'count' => 0, 'example' => mb_substr((string) $i['message'], 0, 220), 'invoices' => []];
            $groups[$k]['count']++;
            $num = $i['invoiceNumber'] ?? null;
            if ($num !== null && count($groups[$k]['invoices']) < 3) {
                $groups[$k]['invoices'][] = $num;
            }
        }
        usort($groups, static fn (array $a, array $b): int => [$a['severity'] === 'error' ? 0 : 1, -$a['count']] <=> [$b['severity'] === 'error' ? 0 : 1, -$b['count']]);
        $this->addSource('ca_export', "CA / Tally export validation $from to $to");
        $this->addAction('/ca-tally-export', 'CA / Tally Export');

        return ['range' => "$from to $to", 'summary' => $p['summary'], 'issues' => array_slice($groups, 0, 8),
            'blockedMeans' => 'Invoices with errors are blocked; generate them only after fixing the record, or generate with blocked invoices excluded. Warnings do not block.',
            'caTestImport' => 'pending — Tally compatibility not yet confirmed'];
    }

    private function summarize(mixed $from, mixed $to): array
    {
        $range = $this->range($from ?? null, $to ?? null);
        if (isset($range['error'])) {
            return $range;
        }
        $tenantId = Auth::tenantId();
        if (Auth::role() === 'DRIVER') {
            $rows = Database::select(
                "SELECT COALESCE(delivery_outcome, event_type) AS kind, COUNT(*) AS n FROM delivery_events
                  WHERE tenant_id = :t AND recorded_by_user_id = :u AND event_type <> 'ARRIVED' AND created_at >= :f AND created_at < :x
                  GROUP BY kind", ['t' => $tenantId, 'u' => Auth::id(), 'f' => $range['utcFrom'], 'x' => $range['utcTo']]);
            $coll = Database::select(
                "SELECT method, COUNT(*) AS n, COALESCE(SUM(amount),0) AS total FROM delivery_collections
                  WHERE tenant_id = :t AND recorded_by_user_id = :u AND created_at >= :f AND created_at < :x GROUP BY method",
                ['t' => $tenantId, 'u' => Auth::id(), 'f' => $range['utcFrom'], 'x' => $range['utcTo']]);
            $this->addSource('deliveries', 'Your delivery attempts and collections ' . $range['label']);
            $this->addAction('/driver', 'My Deliveries');

            return ['range' => $range['label'], 'attemptsByOutcome' => array_column($rows, 'n', 'kind'),
                'collectionsByMethod' => array_map(static fn (array $c): array => ['method' => $c['method'], 'count' => (int) $c['n'], 'total' => Money::toFloat((string) $c['total'])], $coll),
                'note' => 'Cheques count as received only after Admin marks them cleared; UPI is as entered, not bank-verified.'];
        }
        [$scopeSql, $scopeParams] = Auth::orderScope('o');
        $p = ['t' => $tenantId, 'f' => $range['utcFrom'], 'x' => $range['utcTo']] + $scopeParams;
        $orders = Database::select("SELECT o.status, COUNT(*) AS n, COALESCE(SUM(o.total_amount),0) AS v FROM orders o
             WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND o.created_at >= :f AND o.created_at < :x $scopeSql GROUP BY o.status", $p);
        $pay = Database::selectOne("SELECT COUNT(*) AS n, COALESCE(SUM(pm.amount),0) AS v FROM payments pm JOIN orders o ON o.id = pm.order_id
             WHERE pm.tenant_id = :t AND pm.reversed_at IS NULL AND pm.created_at >= :f AND pm.created_at < :x $scopeSql", $p);
        $att = Database::select("SELECT COALESCE(de.delivery_outcome, de.event_type) AS kind, COUNT(*) AS n FROM delivery_events de JOIN orders o ON o.id = de.order_id
             WHERE de.tenant_id = :t AND de.event_type <> 'ARRIVED' AND de.created_at >= :f AND de.created_at < :x $scopeSql GROUP BY kind", $p);
        $this->addSource('summary', 'Orders, payments and delivery attempts ' . $range['label']);
        $this->addAction('/orders', 'Orders');

        return ['range' => $range['label'], 'scope' => Auth::role() === 'SALES_EXECUTIVE' ? 'your shops only' : 'whole company',
            'ordersCreatedByStatus' => array_map(static fn (array $o): array => ['status' => $o['status'], 'count' => (int) $o['n'], 'value' => Money::toFloat((string) $o['v'])], $orders),
            'paymentsRecorded' => ['count' => (int) $pay['n'], 'total' => Money::toFloat((string) $pay['v'])],
            'deliveryAttemptsByOutcome' => array_column($att, 'n', 'kind')];
    }

    /** Shops the caller may order for (picker for "Why is an order blocked?"), alphabetical, at most 12. */
    private function retailerPicker(): array
    {
        $params = ['t' => Auth::tenantId()];
        $scope = '';
        if (Auth::role() === 'SALES_EXECUTIVE') {
            $scope = 'AND sales_executive_id = :se';
            $params['se'] = Auth::salesExecutiveId() ?? '__none__';
        }
        $rows = Database::select("SELECT code, shop_name, is_active FROM retailers WHERE tenant_id = :t AND deleted_at IS NULL $scope ORDER BY shop_name ASC LIMIT 13", $params);
        $this->addSource('retailer', Auth::role() === 'SALES_EXECUTIVE' ? 'Your shops' : 'Shops of this company');

        return ['shops' => array_map(static fn (array $r): array => ['code' => $r['code'], 'name_untrusted' => mb_substr((string) $r['shop_name'], 0, 80),
            'active' => (int) $r['is_active'] === 1], array_slice($rows, 0, 12)), 'more' => count($rows) > 12];
    }

    /** Shops with money still due, largest first (at most 8), from the same order balances the screens use. */
    private function retailersWithBalance(): array
    {
        $tenantId = Auth::tenantId();
        $params = ['t' => $tenantId];
        $scope = '';
        if (Auth::role() === 'SALES_EXECUTIVE') {
            $scope = 'AND r.sales_executive_id = :se';
            $params['se'] = Auth::salesExecutiveId() ?? '__none__';
        }
        // Candidates: orders not fully settled (orders.payment_status, kept by PaymentService); exact figures below.
        $orders = Database::select(
            "SELECT o.id, o.retailer_id, o.total_amount, o.paid_amount FROM orders o JOIN retailers r ON r.id = o.retailer_id
              WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND r.deleted_at IS NULL AND o.status NOT IN ('CANCELLED','REJECTED')
                AND (o.payment_status IS NULL OR o.payment_status IN ('UNPAID','PARTIAL')) $scope",
            $params
        );
        $pos = OrderFinancialPosition::collectibleForOrders($tenantId, $orders);
        $byShop = [];
        foreach ($orders as $o) {
            $out = $pos[$o['id']]['outstanding'] ?? '0';
            if (Money::compare($out, '0') > 0) {
                $byShop[$o['retailer_id']] = Money::add($byShop[$o['retailer_id']] ?? '0', $out);
            }
        }
        uasort($byShop, static fn (string $a, string $b): int => Money::compare($b, $a));
        $top = array_slice($byShop, 0, 8, true);
        $names = [];
        if ($top !== []) {
            $ph = implode(',', array_fill(0, count($top), '?'));
            foreach (Database::select("SELECT id, code, shop_name FROM retailers WHERE tenant_id = ? AND id IN ($ph)", array_merge([$tenantId], array_keys($top))) as $r) {
                $names[$r['id']] = $r;
            }
        }
        $this->addSource('retailer', (Auth::role() === 'SALES_EXECUTIVE' ? 'Your shops' : 'Shops of this company') . ' — order balances');
        $this->addAction('/retailers', 'Retailers');

        return ['shops' => array_values(array_map(static fn (string $id, string $amt): array => ['code' => $names[$id]['code'] ?? '?',
            'name_untrusted' => mb_substr((string) ($names[$id]['shop_name'] ?? ''), 0, 80), 'outstanding' => Money::toFloat(Money::money($amt))], array_keys($top), $top)),
            'shopsWithBalance' => count($byShop)];
    }

    // ------------------------------------------------------------------------------------------- helpers

    /**
     * One order the caller may see, by number / trailing digits / "current" (validated page context).
     * Admin/SE: Auth::orderScope. Driver: only orders that are active members of the driver's own plans.
     *
     * @return array<string,mixed>
     */
    public function resolveOrder(mixed $ref): array
    {
        $ref = is_string($ref) ? trim($ref) : '';
        if ($ref === '' || strtolower($ref) === 'current' || strtolower($ref) === 'this') {
            if (($this->context['type'] ?? null) === 'order') {
                $ref = (string) $this->context['orderNumber'];
            } else {
                return ['error' => 'NEED_ORDER', 'message' => 'Which order? Give the order number (for example SO/2026-27/00011) or open the order first.'];
            }
        }
        $tenantId = Auth::tenantId();
        $digits = preg_match('/^\d{1,6}$/', $ref) === 1;
        if (!$digits && preg_match('#^[A-Za-z]{1,6}/\d{4}-\d{2}/\d{1,8}$#', $ref) !== 1) {
            return ['error' => 'BAD_ORDER_REF', 'message' => 'That does not look like an order number.'];
        }

        if (Auth::role() === 'DRIVER') {
            $sql = "SELECT o.*, vp.id AS _plan_id, vp.plan_number AS _plan_number, vp.status AS _plan_status,
                           vpo.retailer_name AS _shop_name, vpo.retailer_code AS _shop_code
                      FROM vehicle_plan_orders vpo
                      JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
                      JOIN orders o ON o.id = vpo.order_id
                     WHERE vp.tenant_id = :t AND vp.driver_id = :d AND vp.deleted_at IS NULL AND vpo.removed_at IS NULL
                       AND vp.status IN ('PLANNED','DISPATCHED','COMPLETED') AND o.deleted_at IS NULL";
            $params = ['t' => $tenantId, 'd' => Auth::driverId() ?? '__none__'];
        } else {
            [$scopeSql, $scopeParams] = Auth::orderScope('o');
            $sql = "SELECT o.*, r.shop_name AS _shop_name, r.code AS _shop_code FROM orders o JOIN retailers r ON r.id = o.retailer_id
                     WHERE o.tenant_id = :t AND o.deleted_at IS NULL $scopeSql";
            $params = ['t' => $tenantId] + $scopeParams;
        }
        if ($digits) {
            $sql .= ' AND o.order_number LIKE :n';
            $params['n'] = '%/' . str_pad(ltrim($ref, '0'), 5, '0', STR_PAD_LEFT);
        } else {
            $sql .= ' AND o.order_number = :n';
            $params['n'] = $ref;
        }
        $rows = Database::select($sql . ' ORDER BY o.created_at DESC LIMIT 6', $params);
        if ($rows === []) {
            return ['error' => 'ORDER_NOT_FOUND', 'message' => 'No order ' . $ref . ' that you can see.'];
        }
        $unique = array_values(array_column($rows, null, 'id'));
        if (count($unique) > 1) {
            $this->clarify = ['question' => 'order', 'options' => array_map(static fn (array $r): string => $r['order_number'], array_slice($unique, 0, 5))];

            return ['clarify' => $this->clarify];
        }

        return $unique[0];
    }

    /** @return array<string,mixed> one permitted retailer, or clarify/error */
    public function resolveRetailer(string $query): array
    {
        $q = trim($query);
        if (mb_strlen($q) < 2) {
            return ['error' => 'NEED_RETAILER', 'message' => 'Which shop? Give the shop name or code.'];
        }
        $tenantId = Auth::tenantId();
        $scope = '';
        $params = ['t' => $tenantId, 'code' => $q, 'code2' => $q, 'like' => '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%'];
        if (Auth::role() === 'SALES_EXECUTIVE') {
            $scope = 'AND r.sales_executive_id = :se';
            $params['se'] = Auth::salesExecutiveId() ?? '__none__';
        }
        $rows = Database::select(
            "SELECT r.id, r.code, r.shop_name, r.credit_limit, r.is_active FROM retailers r
              WHERE r.tenant_id = :t AND r.deleted_at IS NULL $scope AND (r.code = :code OR r.shop_name LIKE :like)
              ORDER BY (r.code = :code2) DESC, r.shop_name ASC LIMIT 6",
            $params
        );
        if ($rows === []) {
            return ['error' => 'RETAILER_NOT_FOUND', 'message' => 'No shop matching "' . mb_substr($q, 0, 40) . '" that you can see.'];
        }
        $exact = array_values(array_filter($rows, static fn (array $r): bool => strcasecmp($r['code'], $q) === 0 || mb_strtolower($r['shop_name']) === mb_strtolower($q)));
        if (count($exact) === 1) {
            return $exact[0];
        }
        if (count($rows) > 1) {
            $this->clarify = ['question' => 'retailer', 'options' => array_map(static fn (array $r): string => $r['code'] . ' — ' . mb_substr($r['shop_name'], 0, 60), array_slice($rows, 0, 5))];

            return ['clarify' => $this->clarify];
        }

        return $rows[0];
    }

    /** Generic shop words that alone never identify a shop. */
    private const GENERIC_SHOP_WORDS = ['shop', 'store', 'stores', 'traders', 'trader', 'kirana', 'general', 'enterprises', 'agency', 'agencies', 'mart',
        'and', 'the', 'sons', 'किराना', 'स्टोर्स', 'स्टोअर्स', 'ट्रेडर्स', 'दुकान', 'जनरल'];

    /**
     * The shop a free-text question names (demo engine only), searched inside the caller's permitted shops.
     * Returns the retailer row's search term (its code), a clarify list when several shops match equally, or null.
     *
     * @return array{code:string}|array{clarify:array}|null
     */
    public function retailerFromText(string $text): ?array
    {
        if (Auth::role() === 'DRIVER') {
            return null;
        }
        $words = array_values(array_filter(
            preg_split('/[^\p{L}\p{M}\p{N}-]+/u', mb_strtolower($text)) ?: [],
            static fn (string $w): bool => mb_strlen($w) >= 3
        ));
        if ($words === []) {
            return null;
        }
        $params = ['t' => Auth::tenantId()];
        $scope = '';
        if (Auth::role() === 'SALES_EXECUTIVE') {
            $scope = 'AND sales_executive_id = :se';
            $params['se'] = Auth::salesExecutiveId() ?? '__none__';
        }
        $rows = Database::select("SELECT code, shop_name FROM retailers WHERE tenant_id = :t AND deleted_at IS NULL $scope LIMIT 1000", $params);
        $best = 0;
        $hits = [];
        foreach ($rows as $r) {
            $score = in_array(mb_strtolower($r['code']), $words, true) ? 100 : 0;
            $name = mb_strtolower(trim($r['shop_name']));
            if (mb_strlen($name) >= 4 && mb_strpos(mb_strtolower($text), $name) !== false) {
                $score += 50; // the full shop name is written in the question
            }
            $distinct = 0;
            foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', $name) ?: [] as $nw) {
                if (mb_strlen($nw) >= 3 && in_array($nw, $words, true)) {
                    // generic words ("Kirana", "Stores") only break ties; they never identify a shop alone
                    in_array($nw, self::GENERIC_SHOP_WORDS, true) ? $score += 1 : ($score += 10) && $distinct++;
                }
            }
            if ($distinct === 0 && $score < 50) {
                $score = 0;
            }
            if ($score > 0) {
                $hits[] = [$score, $r];
                $best = max($best, $score);
            }
        }
        $top = array_values(array_filter($hits, static fn (array $h): bool => $h[0] === $best));
        if ($top === []) {
            return null;
        }
        if (count($top) === 1) {
            return ['code' => $top[0][1]['code']];
        }
        $this->clarify = ['question' => 'retailer', 'options' => array_map(static fn (array $h): string => $h[1]['code'] . ' — ' . mb_substr($h[1]['shop_name'], 0, 60), array_slice($top, 0, 5))];

        return ['clarify' => $this->clarify];
    }

    private function driverOrderView(array $order): array
    {
        $last = $this->lastAttempt((string) $order['id']);
        $coll = Database::selectOne(
            "SELECT method, amount, status FROM delivery_collections WHERE tenant_id = :t AND order_id = :o ORDER BY created_at DESC LIMIT 1",
            ['t' => Auth::tenantId(), 'o' => $order['id']]
        );

        return ['orderNumber' => $order['order_number'], 'status' => $order['status'], 'trip' => $order['_plan_number'], 'tripStatus' => $order['_plan_status'],
            'shop_untrusted' => $this->untrusted((string) $order['_shop_name']), 'lastDeliveryAttempt' => $last,
            'lastCollection' => $coll === null ? null : ['method' => $coll['method'], 'amount' => Money::toFloat((string) $coll['amount']), 'status' => $coll['status']]];
    }

    private function lastAttempt(string $orderId): ?array
    {
        $e = Database::selectOne(
            "SELECT event_type, delivery_outcome, COALESCE(delivery_outcome_reason, failure_reason) AS reason, created_at FROM delivery_events
              WHERE order_id = :o AND event_type <> 'ARRIVED' ORDER BY created_at DESC, order_event_seq DESC LIMIT 1", ['o' => $orderId]);

        return $e === null ? null : ['type' => $e['event_type'], 'outcome' => $e['delivery_outcome'], 'reason' => $e['reason'], 'at' => $e['created_at']];
    }

    /** @return array<string,string> */
    private function range(mixed $from, mixed $to): array
    {
        $today = Clock::businessDate();
        $f = is_string($from) && $from !== '' ? $from : $today;
        $t = is_string($to) && $to !== '' ? $to : $f;
        if (!$this->validDate($f) || !$this->validDate($t) || $f > $t) {
            return ['error' => 'BAD_ARGUMENTS', 'message' => 'Use dates like 2026-10-07, start before end.'];
        }
        $tz = new \DateTimeZone(Clock::BUSINESS_TZ);
        $start = new \DateTimeImmutable($f . ' 00:00:00', $tz);
        $end = (new \DateTimeImmutable($t . ' 00:00:00', $tz))->modify('+1 day');
        if ($start->diff($end)->days > self::MAX_RANGE_DAYS) {
            return ['error' => 'RANGE_TOO_LONG', 'message' => 'Please ask for at most ' . self::MAX_RANGE_DAYS . ' days at a time.'];
        }
        $utc = new \DateTimeZone('UTC');

        return ['from' => $f, 'to' => $t, 'label' => ($f === $t ? $f : "$f to $t") . ' (India time)',
            'utcFrom' => $start->setTimezone($utc)->format('Y-m-d H:i:s'), 'utcTo' => $end->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    private function validDate(string $d): bool
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);

        return $dt !== false && $dt->format('Y-m-d') === $d;
    }

    /** User-entered text (shop names, notes): shown only as plain data, whitespace-collapsed and truncated. */
    private function untrusted(string $text, int $max = 120): string
    {
        return mb_substr(preg_replace('/\s+/u', ' ', $text) ?? '', 0, $max);
    }

    private function addTopic(string $id): void
    {
        if (!in_array($id, $this->topics, true)) {
            $this->topics[] = $id;
        }
    }

    private function addSource(string $kind, string $label): void
    {
        foreach ($this->sources as $s) {
            if ($s['label'] === $label) {
                return;
            }
        }
        $this->sources[] = ['kind' => $kind, 'label' => $label, 'checkedAt' => Clock::utc()];
    }

    public function addAction(string $route, string $label): void
    {
        $role = Auth::role();
        foreach (self::ROUTES as $pattern => $roles) {
            $re = '#^' . str_replace(':id', '[0-9a-f-]{36}', $pattern) . '$#';
            if (preg_match($re, $route) === 1 && in_array($role, $roles, true)) {
                foreach ($this->actions as $a) {
                    if ($a['route'] === $route) {
                        return;
                    }
                }
                if (count($this->actions) < 2) {
                    $this->actions[] = ['route' => $route, 'label' => mb_substr($label, 0, 60)];
                }

                return;
            }
        }
    }
}
