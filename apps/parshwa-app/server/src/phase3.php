<?php
// Phase 3: reports, dashboard charts and customer details. Read-only except customer notes.

declare(strict_types=1);

/** Validate a YYYY-MM-DD date from the query string, or fall back. */
function report_date(string $key, string $fallback): string
{
    $v = trim((string) ($_GET[$key] ?? ''));
    if ($v === '') {
        return $fallback;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        fail(422, 'invalid', 'Dates must look like 2026-11-02.', ['field' => $key]);
    }
    return $v;
}

/**
 * Sales report for orders placed between $from and $to (inclusive, by order date).
 * $basis 'placed' counts every order that was not cancelled; 'delivered' counts delivered orders only.
 */
function sales_report(string $from, string $to, string $basis = 'placed'): array
{
    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }
    $days = (int) (new DateTime($from))->diff(new DateTime($to))->days + 1;
    if ($days > 400) {
        fail(422, 'invalid', 'Please pick at most one year at a time.');
    }
    $range = [$from . ' 00:00:00', $to . ' 23:59:59'];
    $statusSql = $basis === 'delivered' ? "o.status = 'delivered'" : "o.status <> 'cancelled'";

    $orders = all("SELECT o.id, o.customer_id, o.created_at, o.payment_method, o.payment_status, o.collected_method, o.discount_paise, o.coupon_kind, o.coupon_code,
                          o.items_paise, o.mrp_paise, o.delivery_paise, o.handling_paise, o.small_cart_paise, o.tip_paise, o.total_paise
                   FROM orders o WHERE o.created_at BETWEEN ? AND ? AND $statusSql ORDER BY o.created_at", $range);
    $cancelled = one("SELECT COUNT(*) AS n, COALESCE(SUM(total_paise), 0) AS t FROM orders WHERE created_at BETWEEN ? AND ? AND status = 'cancelled'", $range);

    // Every day (or month) in the range, so gaps show as zero rather than vanish.
    $byDay = [];
    for ($d = new DateTime($from), $i = 0; $i < $days; $i++, $d->modify('+1 day')) {
        $byDay[$d->format('Y-m-d')] = ['date' => $d->format('Y-m-d'), 'orders' => 0, 'items' => 0, 'fees' => 0, 'tips' => 0, 'total' => 0];
    }
    $byHour = array_fill(0, 24, ['orders' => 0, 'total' => 0]);
    $payments = [];
    $sum = ['orders' => 0, 'items' => 0, 'mrp' => 0, 'fees' => 0, 'tips' => 0, 'total' => 0, 'discount' => 0];
    $customers = [];
    $factor = [];   // order id => share of the item value left after a coupon (for GST)
    $coupons = [];
    foreach ($orders as $o) {
        $gd = goods_discount($o);
        $factor[(int) $o['id']] = (int) $o['items_paise'] > 0 ? 1 - $gd / (int) $o['items_paise'] : 1;
        $sum['discount'] += (int) $o['discount_paise'];
        if ($o['coupon_code'] !== '') {
            $coupons[$o['coupon_code']] ??= ['code' => $o['coupon_code'], 'orders' => 0, 'discount' => 0, 'total' => 0];
            $coupons[$o['coupon_code']]['orders']++;
            $coupons[$o['coupon_code']]['discount'] += (int) $o['discount_paise'];
            $coupons[$o['coupon_code']]['total'] += (int) $o['total_paise'];
        }
        $day = substr($o['created_at'], 0, 10);
        $hour = (int) substr($o['created_at'], 11, 2);
        $fees = (int) $o['delivery_paise'] + (int) $o['handling_paise'] + (int) $o['small_cart_paise'];
        $row = &$byDay[$day];
        $row['orders']++;
        $row['items'] += (int) $o['items_paise'];
        $row['fees'] += $fees;
        $row['tips'] += (int) $o['tip_paise'];
        $row['total'] += (int) $o['total_paise'];
        unset($row);
        $byHour[$hour]['orders']++;
        $byHour[$hour]['total'] += (int) $o['total_paise'];
        $sum['orders']++;
        $sum['items'] += (int) $o['items_paise'];
        $sum['mrp'] += (int) $o['mrp_paise'];
        $sum['fees'] += $fees;
        $sum['tips'] += (int) $o['tip_paise'];
        $sum['total'] += (int) $o['total_paise'];
        $customers[(int) $o['customer_id']] = true;

        // How the money came in: collected cash/UPI for delivered orders, otherwise the chosen method.
        $how = $o['collected_method'] === 'cash' ? 'Cash at the door'
            : ($o['collected_method'] === 'upi' ? 'UPI at the door'
            : ($o['payment_method'] === 'upi_online' ? 'UPI online' : 'Pay on delivery (not collected yet)'));
        $payments[$how] ??= ['method' => $how, 'orders' => 0, 'total' => 0];
        $payments[$how]['orders']++;
        $payments[$how]['total'] += (int) $o['total_paise'];
    }

    $byMonth = [];
    foreach ($byDay as $r) {
        $m = substr($r['date'], 0, 7);
        $byMonth[$m] ??= ['month' => $m, 'orders' => 0, 'items' => 0, 'fees' => 0, 'tips' => 0, 'total' => 0];
        foreach (['orders', 'items', 'fees', 'tips', 'total'] as $k) {
            $byMonth[$m][$k] += $r[$k];
        }
    }

    // Item lines: products, categories and GST.
    $lines = all("SELECT oi.order_id, oi.product_id, oi.name, oi.size, oi.price_paise, oi.qty, p.hsn, p.gst_rate, c.name AS category
                  FROM order_items oi JOIN orders o ON o.id = oi.order_id
                  LEFT JOIN products p ON p.id = oi.product_id
                  LEFT JOIN categories c ON c.id = p.category_id
                  WHERE o.created_at BETWEEN ? AND ? AND $statusSql", $range);
    $products = [];
    $categories = [];
    $gst = [];
    $hsn = [];
    $units = 0;
    foreach ($lines as $l) {
        $gross = (int) $l['price_paise'] * (int) $l['qty'];
        $qty = (int) $l['qty'];
        $units += $qty;
        $pk = (int) $l['product_id'];
        $products[$pk] ??= ['product_id' => $pk, 'name' => $l['name'], 'size' => $l['size'], 'qty' => 0, 'sales' => 0, 'orders' => 0];
        $products[$pk]['qty'] += $qty;
        $products[$pk]['sales'] += $gross;
        $products[$pk]['orders']++;
        $cat = $l['category'] ?: 'Other';
        $categories[$cat] ??= ['category' => $cat, 'qty' => 0, 'sales' => 0];
        $categories[$cat]['qty'] += $qty;
        $categories[$cat]['sales'] += $gross;

        // Same back-calculation as the invoice: prices include GST.
        $rate = (float) ($l['gst_rate'] ?? 0);
        $gross = (int) round($gross * ($factor[(int) $l['order_id']] ?? 1));
        $base = (int) round($gross / (1 + $rate / 100));
        $tax = $gross - $base;
        $rk = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
        $gst[$rk] ??= ['rate' => $rate, 'taxable' => 0, 'tax' => 0, 'total' => 0];
        $gst[$rk]['taxable'] += $base;
        $gst[$rk]['tax'] += $tax;
        $gst[$rk]['total'] += $gross;
        $hk = ((string) ($l['hsn'] ?? '') ?: '—') . '|' . $rk;
        $hsn[$hk] ??= ['hsn' => (string) ($l['hsn'] ?? ''), 'rate' => $rate, 'qty' => 0, 'taxable' => 0, 'tax' => 0, 'total' => 0];
        $hsn[$hk]['qty'] += $qty;
        $hsn[$hk]['taxable'] += $base;
        $hsn[$hk]['tax'] += $tax;
        $hsn[$hk]['total'] += $gross;
    }
    // Completed returns in the period: credit notes lower the GST due; refunds lower net sales.
    $retRows = all("SELECT r.id, r.number, r.reason, r.refund_paise, r.refund_method, r.completed_at, o.number AS order_number
                    FROM returns r JOIN orders o ON o.id = r.order_id WHERE r.status = 'completed' AND r.completed_at BETWEEN ? AND ? ORDER BY r.completed_at", $range);
    $refunds = 0;
    $byReason = [];
    foreach ($retRows as $rr) {
        $refunds += (int) $rr['refund_paise'];
        $byReason[$rr['reason']] = ($byReason[$rr['reason']] ?? 0) + 1;
        foreach (all('SELECT ri.qty, ri.amount_paise, p.hsn, p.gst_rate FROM return_items ri LEFT JOIN products p ON p.id = ri.product_id WHERE ri.return_id = ?', [$rr['id']]) as $ri) {
            $net = (int) $ri['amount_paise'];
            $rate = (float) ($ri['gst_rate'] ?? 0);
            $base = (int) round($net / (1 + $rate / 100));
            $rk = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
            $gst[$rk] ??= ['rate' => $rate, 'taxable' => 0, 'tax' => 0, 'total' => 0];
            $gst[$rk]['taxable'] -= $base;
            $gst[$rk]['tax'] -= $net - $base;
            $gst[$rk]['total'] -= $net;
            $hk = ((string) ($ri['hsn'] ?? '') ?: '—') . '|' . $rk;
            $hsn[$hk] ??= ['hsn' => (string) ($ri['hsn'] ?? ''), 'rate' => $rate, 'qty' => 0, 'taxable' => 0, 'tax' => 0, 'total' => 0];
            $hsn[$hk]['qty'] -= (int) $ri['qty'];
            $hsn[$hk]['taxable'] -= $base;
            $hsn[$hk]['tax'] -= $net - $base;
            $hsn[$hk]['total'] -= $net;
        }
    }
    usort($products, fn($a, $b) => [$b['sales'], $b['qty']] <=> [$a['sales'], $a['qty']]);
    usort($categories, fn($a, $b) => $b['sales'] <=> $a['sales']);
    usort($payments, fn($a, $b) => $b['total'] <=> $a['total']);
    ksort($gst, SORT_NUMERIC);
    ksort($hsn);

    $money = fn(array $r, array $keys) => array_merge($r, array_combine($keys, array_map(fn($k) => rupees((int) $r[$k]), $keys)));
    $split = function (array $r) use ($money) {
        $r = $money($r, ['taxable', 'tax', 'total']);
        $r['cgst'] = round($r['tax'] / 2, 2);
        $r['sgst'] = round($r['tax'] - $r['cgst'], 2);
        return $r;
    };
    $newCustomers = (int) scalar('SELECT COUNT(*) FROM customers WHERE created_at BETWEEN ? AND ?', $range);

    return [
        'from' => $from,
        'to' => $to,
        'basis' => $basis,
        'summary' => [
            'orders' => $sum['orders'],
            'total' => rupees($sum['total']),
            'items' => rupees($sum['items']),
            'savings' => rupees(max(0, $sum['mrp'] - $sum['items'])),
            'fees' => rupees($sum['fees']),
            'tips' => rupees($sum['tips']),
            'discounts' => rupees($sum['discount']),
            'avg_order' => $sum['orders'] ? rupees((int) round($sum['total'] / $sum['orders'])) : 0,
            'units' => $units,
            'customers' => count($customers),
            'new_customers' => $newCustomers,
            'returns' => count($retRows),
            'refunds' => rupees($refunds),
            'net_total' => rupees($sum['total'] - $refunds),
            'cancelled_orders' => (int) $cancelled['n'],
            'cancelled_total' => rupees((int) $cancelled['t']),
        ],
        'by_day' => array_values(array_map(fn($r) => $money($r, ['items', 'fees', 'tips', 'total']), $byDay)),
        'by_month' => array_values(array_map(fn($r) => $money($r, ['items', 'fees', 'tips', 'total']), $byMonth)),
        'by_hour' => array_map(fn($r, $h) => ['hour' => $h, 'orders' => $r['orders'], 'total' => rupees($r['total'])], $byHour, array_keys($byHour)),
        'products' => array_map(fn($r) => $money($r, ['sales']), array_slice($products, 0, 50)),
        'categories' => array_map(fn($r) => $money($r, ['sales']), $categories),
        'payments' => array_map(fn($r) => $money($r, ['total']), $payments),
        'gst' => array_values(array_map($split, $gst)),
        'hsn' => array_values(array_map($split, $hsn)),
        'coupons' => array_values(array_map(fn($r) => $money($r, ['discount', 'total']), $coupons)),
        'returns' => array_map(fn($r) => ['id' => (int) $r['id'], 'number' => $r['number'], 'order_number' => $r['order_number'], 'date' => substr($r['completed_at'], 0, 10),
            'reason' => RETURN_REASONS[$r['reason']] ?? $r['reason'], 'refund' => rupees((int) $r['refund_paise']), 'method' => REFUND_METHODS[$r['refund_method']] ?? ''], $retRows),
    ];
}

/** Dashboard charts: the last 30 days. */
function dashboard_charts(): array
{
    $to = date('Y-m-d');
    $from = date('Y-m-d', strtotime('-29 days'));
    $r = sales_report($from, $to);
    return [
        'from' => $from,
        'to' => $to,
        'days' => array_map(fn($d) => ['date' => $d['date'], 'orders' => $d['orders'], 'total' => $d['total']], $r['by_day']),
        'hours' => $r['by_hour'],
        'top_products' => array_slice(array_map(fn($p) => ['product_id' => $p['product_id'], 'name' => $p['name'], 'size' => $p['size'], 'qty' => $p['qty'], 'sales' => $p['sales']], $r['products']), 0, 8),
        'total' => $r['summary']['total'],
        'orders' => $r['summary']['orders'],
    ];
}

/** Everything about one customer for the admin detail page. */
function customer_detail(int $id): array
{
    $c = one('SELECT * FROM customers WHERE id = ?', [$id]);
    if (!$c) {
        fail(404, 'not_found', 'Customer not found.');
    }
    $orders = all('SELECT id, number, status, payment_method, payment_status, total_paise, items_paise, slot_date, slot_start, slot_end, created_at, address_label, address_line
                   FROM orders WHERE customer_id = ? ORDER BY id DESC LIMIT 200', [$id]);
    $live = array_filter($orders, fn($o) => $o['status'] !== 'cancelled');
    $delivered = array_filter($orders, fn($o) => $o['status'] === 'delivered');
    $spent = array_sum(array_map(fn($o) => (int) $o['total_paise'], $delivered));
    $top = all("SELECT oi.product_id, oi.name, oi.size, SUM(oi.qty) AS qty, SUM(oi.qty * oi.price_paise) AS sales, COUNT(DISTINCT o.id) AS times
                FROM order_items oi JOIN orders o ON o.id = oi.order_id
                WHERE o.customer_id = ? AND o.status <> 'cancelled'
                GROUP BY oi.product_id, oi.name, oi.size ORDER BY times DESC, qty DESC LIMIT 10", [$id]);
    $addresses = all('SELECT * FROM addresses WHERE customer_id = ? AND deleted = 0 ORDER BY id DESC', [$id]);
    $dates = array_map(fn($o) => $o['created_at'], $live);

    return [
        'customer' => [
            'id' => (int) $c['id'],
            'phone' => $c['phone'],
            'name' => $c['name'] ?? '',
            'blocked' => (bool) $c['blocked'],
            'deleted' => !empty($c['deleted_at']),
            'note' => (string) ($c['note'] ?? ''),
            'joined_at' => $c['created_at'],
            'last_login_at' => $c['last_login_at'],
        ],
        'stats' => [
            'orders' => count($live),
            'delivered' => count($delivered),
            'cancelled' => count($orders) - count($live),
            'spent' => rupees($spent),
            'open_value' => rupees(array_sum(array_map(fn($o) => in_array($o['status'], ['delivered', 'cancelled'], true) ? 0 : (int) $o['total_paise'], $orders))),
            'avg_order' => count($delivered) ? rupees((int) round($spent / count($delivered))) : 0,
            'first_order_at' => $dates ? min($dates) : null,
            'last_order_at' => $dates ? max($dates) : null,
        ],
        'orders' => array_map(fn($o) => [
            'id' => (int) $o['id'],
            'number' => $o['number'],
            'status' => $o['status'],
            'payment' => payment_label($o['payment_method']),
            'paid' => $o['payment_status'] === 'paid',
            'total' => rupees((int) $o['total_paise']),
            'slot' => $o['slot_date'] . ' · ' . hour_label((int) $o['slot_start']) . ' – ' . hour_label((int) $o['slot_end']),
            'address' => $o['address_label'] . ', ' . $o['address_line'],
            'created_at' => $o['created_at'],
        ], $orders),
        'addresses' => array_map(fn($a) => [
            'id' => (int) $a['id'],
            'label' => $a['label'] ?? '',
            'line' => $a['line'],
            'pincode' => (string) ($a['pincode'] ?? ''),
            'has_location' => !empty($a['lat']) && !empty($a['lng']),
            'lat' => $a['lat'] !== null ? (float) $a['lat'] : null,
            'lng' => $a['lng'] !== null ? (float) $a['lng'] : null,
        ], $addresses),
        'top_products' => array_map(fn($r) => [
            'product_id' => (int) $r['product_id'], 'name' => $r['name'], 'size' => $r['size'],
            'qty' => (int) $r['qty'], 'times' => (int) $r['times'], 'sales' => rupees((int) $r['sales']),
        ], $top),
    ];
}

function phase3_routes(): array
{
    return [
        ['GET', '/admin/reports', function () {
            require_admin();
            $basis = ($_GET['basis'] ?? 'placed') === 'delivered' ? 'delivered' : 'placed';
            return sales_report(report_date('from', date('Y-m-01')), report_date('to', date('Y-m-d')), $basis);
        }],
        ['GET', '/admin/dashboard/charts', function () {
            require_admin();
            return dashboard_charts();
        }],
        ['GET', '/admin/customers/{id}', function ($id) {
            require_admin();
            return customer_detail((int) $id);
        }],
    ];
}
