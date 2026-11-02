<?php
declare(strict_types=1);

/*
 * Admin modules: staff and roles, activity log, delivery partners and their app,
 * invoices, picking lists, bulk order actions, and cash / UPI collection.
 */

const ROLES = ['owner', 'manager', 'packer', 'delivery'];
const ROLES_ALL = ['owner', 'manager', 'packer', 'delivery'];
const ROLES_ORDERS = ['owner', 'manager', 'packer'];
const ROLE_LABELS = ['owner' => 'Owner', 'manager' => 'Manager', 'packer' => 'Packer', 'delivery' => 'Delivery partner'];
// Which status changes each role may make.
const ROLE_STATUS = [
    'owner' => ['confirmed', 'packed', 'out_for_delivery', 'delivered', 'cancelled'],
    'manager' => ['confirmed', 'packed', 'out_for_delivery', 'delivered', 'cancelled'],
    'packer' => ['confirmed', 'packed'],
    'delivery' => ['out_for_delivery', 'delivered'],
];

function current_admin(): ?array
{
    return $GLOBALS['PTC_ADMIN'] ?? null;
}

function admin_out(array $a): array
{
    return [
        'id' => (int) $a['id'],
        'username' => $a['username'],
        'name' => $a['name'],
        'role' => $a['role'] ?? 'owner',
        'role_label' => ROLE_LABELS[$a['role'] ?? 'owner'] ?? 'Owner',
        'phone' => (string) ($a['phone'] ?? ''),
        'vehicle' => (string) ($a['vehicle'] ?? ''),
        'active' => (bool) ($a['active'] ?? 1),
    ];
}

/** Records who did what. Never fails the main action. */
function log_activity(string $action, string $entity, ?int $entityId, string $summary): void
{
    try {
        $a = current_admin();
        insert('activity_log', [
            'admin_id' => $a ? (int) $a['id'] : null,
            'admin_name' => $a ? mb_substr($a['name'] . ' (' . $a['username'] . ')', 0, 120) : 'system',
            'action' => mb_substr($action, 0, 40),
            'entity' => mb_substr($entity, 0, 40),
            'entity_id' => $entityId,
            'summary' => mb_substr($summary, 0, 300),
            'created_at' => now(),
        ]);
    } catch (Throwable $e) {
        error_log('[parshwa-api] activity log: ' . $e->getMessage());
    }
}

function can_set_status(array $admin, string $to): bool
{
    return in_array($to, ROLE_STATUS[$admin['role'] ?? 'owner'] ?? [], true);
}

/** A delivery partner may only touch orders assigned to them. */
function order_for_admin(int $id, array $admin): array
{
    $o = order_load($id);
    if (($admin['role'] ?? '') === 'delivery' && (int) ($o['partner_id'] ?? 0) !== (int) $admin['id']) {
        fail(404, 'not_found', 'Order not found.');
    }
    return $o;
}

function partner_label(array $p): string
{
    return trim($p['name'] . ($p['phone'] ? ' · ' . $p['phone'] : '') . ($p['vehicle'] ? ' · ' . $p['vehicle'] : ''));
}

// ---------------------------------------------------------------- staff

function staff_save(?int $id, array $b): array
{
    $me = current_admin();
    $existing = $id ? one('SELECT * FROM admins WHERE id = ?', [$id]) : null;
    if ($id && !$existing) {
        fail(404, 'not_found', 'Staff member not found.');
    }
    $data = [];
    if (!$id) {
        $username = strtolower((string) input_str($b, 'username', 60, true, 'username'));
        if (!preg_match('/^[a-z0-9_.-]{3,60}$/', $username)) {
            fail(422, 'invalid', 'Username: 3-60 letters, numbers, dots, dashes or underscores.', ['field' => 'username']);
        }
        if (one('SELECT id FROM admins WHERE username = ?', [$username])) {
            fail(422, 'invalid', 'This username is taken.', ['field' => 'username']);
        }
        $data['username'] = $username;
        $data['created_at'] = now();
    }
    if (!$id || array_key_exists('name', $b)) {
        $data['name'] = input_str($b, 'name', 100, true, 'name');
    }
    if (!$id || array_key_exists('role', $b)) {
        $role = (string) ($b['role'] ?? '');
        if (!in_array($role, ROLES, true)) {
            fail(422, 'invalid', 'Choose a role.', ['field' => 'role']);
        }
        if ($existing && (int) $existing['id'] === (int) $me['id'] && $role !== 'owner') {
            fail(422, 'invalid', "You can't change your own role.", ['field' => 'role']);
        }
        $data['role'] = $role;
    }
    foreach (['phone' => 15, 'vehicle' => 60] as $k => $max) {
        if (array_key_exists($k, $b)) {
            $data[$k] = (string) input_str($b, $k, $max, false);
        }
    }
    if (array_key_exists('active', $b)) {
        $active = input_bool($b, 'active');
        if ($existing && (int) $existing['id'] === (int) $me['id'] && !$active) {
            fail(422, 'invalid', "You can't switch off your own login.");
        }
        $data['active'] = $active ? 1 : 0;
    }
    $password = $b['password'] ?? '';
    if (!$id || $password !== '') {
        if (strlen((string) $password) < 8) {
            fail(422, 'invalid', 'Password must be at least 8 characters.', ['field' => 'password']);
        }
        $data['password_hash'] = password_hash((string) $password, PASSWORD_DEFAULT);
    }
    // Never leave the shop without an active owner.
    if ($existing && ($existing['role'] ?? 'owner') === 'owner' && ((isset($data['role']) && $data['role'] !== 'owner') || (isset($data['active']) && !$data['active']))) {
        if ((int) scalar("SELECT COUNT(*) FROM admins WHERE role = 'owner' AND active = 1 AND id <> ?", [$existing['id']]) === 0) {
            fail(422, 'invalid', 'There must always be at least one active owner.');
        }
    }
    if ($id) {
        update('admins', $id, $data);
        if (isset($data['active']) && !$data['active'] || isset($data['password_hash']) || isset($data['role'])) {
            q("DELETE FROM tokens WHERE kind = 'admin' AND subject_id = ?", [$id]);
        }
    } else {
        $id = insert('admins', $data);
    }
    $a = one('SELECT * FROM admins WHERE id = ?', [$id]);
    log_activity($existing ? 'staff.update' : 'staff.create', 'staff', $id, ($existing ? 'Updated' : 'Added') . " {$a['name']} ({$a['username']}) as " . ROLE_LABELS[$a['role']]);
    return admin_out($a);
}

// ---------------------------------------------------------------- invoice

/** Invoice figures. Prices include GST, so tax is worked back out of each line. */
function invoice_data(array $o): array
{
    $s = settings();
    $items = all('SELECT oi.*, p.hsn, p.gst_rate FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? ORDER BY oi.id', [$o['id']]);
    $lines = [];
    $taxable = 0;
    $tax = 0;
    // A coupon discount on goods lowers each line's taxable value in proportion to its amount.
    $goodsDisc = goods_discount($o);
    $itemsTotal = max(1, (int) $o['items_paise']);
    $left = $goodsDisc;
    foreach ($items as $n => $i) {
        $gross = (int) $i['price_paise'] * (int) $i['qty'];
        $lineDisc = $n === count($items) - 1 ? $left : (int) round($gross * $goodsDisc / $itemsTotal);
        $lineDisc = min($lineDisc, $left, $gross);
        $left -= $lineDisc;
        $net = $gross - $lineDisc;
        $rate = (float) ($i['gst_rate'] ?? 0);
        $base = (int) round($net / (1 + $rate / 100));
        $lines[] = [
            'name' => $i['name'], 'size' => $i['size'], 'hsn' => (string) ($i['hsn'] ?? ''), 'qty' => (int) $i['qty'],
            'rate' => rupees((int) $i['price_paise']), 'gst_rate' => $rate,
            'discount' => rupees($lineDisc),
            'taxable' => rupees($base), 'cgst' => rupees((int) round(($net - $base) / 2)), 'sgst' => rupees(($net - $base) - (int) round(($net - $base) / 2)),
            'amount' => rupees($net),
        ];
        $taxable += $base;
        $tax += $net - $base;
    }
    return [
        'company' => ['name' => $s['company_name'], 'address' => $s['company_address'], 'gstin' => $s['company_gstin'], 'phone' => $s['support_phone']],
        'invoice_no' => $o['number'],
        'date' => substr($o['created_at'], 0, 10),
        'customer' => ['name' => $o['contact_name'], 'phone' => $o['contact_phone'], 'address' => $o['address_label'] . ', ' . $o['address_line']],
        'lines' => $lines,
        'totals' => [
            'taxable' => rupees($taxable), 'cgst' => rupees((int) round($tax / 2)), 'sgst' => rupees($tax - (int) round($tax / 2)),
            'items' => rupees((int) $o['items_paise']), 'delivery' => rupees((int) $o['delivery_paise']), 'handling' => rupees((int) $o['handling_paise']),
            'small_cart' => rupees((int) $o['small_cart_paise']), 'tip' => rupees((int) $o['tip_paise']), 'total' => rupees((int) $o['total_paise']),
            'discount' => rupees((int) ($o['discount_paise'] ?? 0)), 'goods_discount' => rupees($goodsDisc),
            'coupon' => (string) ($o['coupon_code'] ?? ''), 'coupon_kind' => (string) ($o['coupon_kind'] ?? ''),
        ],
        'payment' => payment_label($o['payment_method']) . ' · ' . ($o['payment_status'] === 'paid' ? 'Paid' : 'Not paid yet'),
        'note' => $s['invoice_note'],
        'status' => $o['status'],
    ];
}

// ---------------------------------------------------------------- picking list

function picking_list(string $date, ?int $slot): array
{
    $p = [$date];
    $slotSql = '';
    if ($slot !== null) {
        $slotSql = ' AND o.slot_start = ?';
        $p[] = $slot;
    }
    $rows = all("SELECT oi.product_id, oi.sku, oi.name, oi.size, SUM(oi.qty) AS qty, COUNT(DISTINCT o.id) AS orders
                 FROM order_items oi JOIN orders o ON o.id = oi.order_id
                 WHERE o.slot_date = ? AND o.status IN ('placed','confirmed')$slotSql
                 GROUP BY oi.product_id, oi.sku, oi.name, oi.size ORDER BY oi.name", $p);
    $orders = all("SELECT id, number, contact_name, slot_start, slot_end, status FROM orders o WHERE slot_date = ? AND status IN ('placed','confirmed')$slotSql ORDER BY slot_start, id", $p);
    return [
        'date' => $date,
        'slot' => $slot,
        'items' => array_map(fn($r) => ['product_id' => (int) $r['product_id'], 'sku' => $r['sku'], 'name' => $r['name'], 'size' => $r['size'], 'qty' => (int) $r['qty'], 'orders' => (int) $r['orders']], $rows),
        'orders' => array_map(fn($o) => ['id' => (int) $o['id'], 'number' => $o['number'], 'customer' => $o['contact_name'], 'slot' => hour_label((int) $o['slot_start']) . ' – ' . hour_label((int) $o['slot_end']), 'status' => $o['status']], $orders),
    ];
}

// ---------------------------------------------------------------- collections

function collections(string $date): array
{
    $from = "$date 00:00:00";
    $to = "$date 23:59:59";
    $byPartner = [];
    foreach (all("SELECT o.partner_id, a.name, a.phone, o.collected_method, COUNT(*) AS n, SUM(o.collected_paise) AS amt,
                         SUM(CASE WHEN o.collected_method = 'cash' AND o.cash_settled = 0 THEN o.collected_paise ELSE 0 END) AS unsettled
                  FROM orders o LEFT JOIN admins a ON a.id = o.partner_id
                  WHERE o.status = 'delivered' AND o.collected_at BETWEEN ? AND ?
                  GROUP BY o.partner_id, a.name, a.phone, o.collected_method", [$from, $to]) as $r) {
        $k = (int) ($r['partner_id'] ?? 0);
        $byPartner[$k] ??= ['partner_id' => $k, 'name' => $r['name'] ?? 'Not assigned', 'phone' => $r['phone'] ?? '', 'cash' => 0, 'upi' => 0, 'orders' => 0, 'cash_to_settle' => 0];
        $byPartner[$k]['orders'] += (int) $r['n'];
        if ($r['collected_method'] === 'cash') {
            $byPartner[$k]['cash'] += (int) $r['amt'];
        } elseif ($r['collected_method'] === 'upi') {
            $byPartner[$k]['upi'] += (int) $r['amt'];
        }
        $byPartner[$k]['cash_to_settle'] += (int) $r['unsettled'];
    }
    $partners = array_values(array_map(fn($p) => array_merge($p, ['cash' => rupees($p['cash']), 'upi' => rupees($p['upi']), 'cash_to_settle' => rupees($p['cash_to_settle'])]), $byPartner));
    $online = (int) scalar("SELECT COALESCE(SUM(total_paise), 0) FROM orders WHERE payment_method = 'upi_online' AND payment_status = 'paid' AND status <> 'cancelled' AND updated_at BETWEEN ? AND ?", [$from, $to]);
    $verify = all("SELECT * FROM orders WHERE payment_method = 'upi_online' AND payment_status = 'pending' AND status <> 'cancelled' ORDER BY id");
    $refunds = all("SELECT * FROM orders WHERE status = 'cancelled' AND payment_status = 'paid' ORDER BY id DESC LIMIT 50");
    $row = fn($o) => ['id' => (int) $o['id'], 'number' => $o['number'], 'customer' => $o['contact_name'], 'phone' => $o['contact_phone'], 'total' => rupees((int) $o['total_paise']), 'ref' => (string) ($o['payment_ref'] ?? ''), 'created_at' => $o['created_at']];
    return [
        'date' => $date,
        'partners' => $partners,
        'totals' => [
            'cash' => rupees(array_sum(array_map(fn($p) => paise($p['cash']), $partners))),
            'upi_at_door' => rupees(array_sum(array_map(fn($p) => paise($p['upi']), $partners))),
            'upi_online' => rupees($online),
        ],
        'to_verify' => array_map($row, $verify),
        'refunds' => array_map($row, $refunds),
    ];
}

// ---------------------------------------------------------------- routes

function admin_ops_routes(): array
{
    return [
        // ----- staff (owner only)
        ['GET', '/admin/staff', function () {
            require_admin(['owner']);
            return ['staff' => array_map('admin_out', all('SELECT * FROM admins ORDER BY active DESC, role, name')), 'roles' => ROLE_LABELS];
        }],
        ['POST', '/admin/staff', function () { require_admin(['owner']); return staff_save(null, body()); }],
        ['PATCH', '/admin/staff/{id}', function ($id) { require_admin(['owner']); return staff_save($id, body()); }],
        // active delivery partners, for the "assign" picker
        ['GET', '/admin/partners', function () {
            require_admin(ROLES_ORDERS);
            return ['partners' => array_map(fn($a) => admin_out($a) + [
                'open_orders' => (int) scalar("SELECT COUNT(*) FROM orders WHERE partner_id = ? AND status IN ('packed','out_for_delivery')", [$a['id']]),
            ], all("SELECT * FROM admins WHERE role = 'delivery' AND active = 1 ORDER BY name"))];
        }],

        // ----- activity log (owner, manager)
        ['GET', '/admin/activity', function () {
            require_admin(['owner', 'manager']);
            $where = [];
            $p = [];
            if (!empty($_GET['entity'])) {
                $where[] = 'entity = ?';
                $p[] = (string) $_GET['entity'];
            }
            if (!empty($_GET['q'])) {
                $where[] = '(summary LIKE ? OR admin_name LIKE ?)';
                array_push($p, '%' . $_GET['q'] . '%', '%' . $_GET['q'] . '%');
            }
            $sql = 'SELECT * FROM activity_log' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 300';
            return ['entries' => array_map(fn($r) => [
                'id' => (int) $r['id'], 'who' => $r['admin_name'], 'action' => $r['action'], 'entity' => $r['entity'],
                'entity_id' => $r['entity_id'] !== null ? (int) $r['entity_id'] : null, 'summary' => $r['summary'], 'at' => $r['created_at'],
            ], all($sql, $p))];
        }],

        // ----- assign a delivery partner
        ['POST', '/admin/orders/{id}/assign', function ($id) {
            require_admin(['owner', 'manager']);
            $o = order_load($id);
            $pid = input_int(body(), 'partner_id', 0, PHP_INT_MAX, false) ?? 0;
            if ($pid) {
                $p = one("SELECT * FROM admins WHERE id = ? AND role = 'delivery' AND active = 1", [$pid]);
                if (!$p) {
                    fail(422, 'invalid', 'Choose an active delivery partner.');
                }
                q('UPDATE orders SET partner_id = ?, delivery_partner = ?, updated_at = ? WHERE id = ?', [$pid, partner_label($p), now(), $o['id']]);
                log_activity('order.assign', 'order', (int) $o['id'], "Assigned {$o['number']} to {$p['name']}");
            } else {
                q("UPDATE orders SET partner_id = NULL, delivery_partner = '', updated_at = ? WHERE id = ?", [now(), $o['id']]);
                log_activity('order.assign', 'order', (int) $o['id'], "Removed delivery partner from {$o['number']}");
            }
            return order_out(order_load($id), true);
        }],

        // ----- bulk: accept / pack / send out (+ assign)
        ['POST', '/admin/orders/bulk', function () {
            $me = require_admin(ROLES_ORDERS);
            $b = body();
            $to = (string) ($b['status'] ?? '');
            if (!can_set_status($me, $to) || !in_array($to, ['confirmed', 'packed', 'out_for_delivery'], true)) {
                fail(403, 'forbidden', 'You cannot do this.');
            }
            $ids = $b['ids'] ?? null;
            if (!is_array($ids) || !$ids || count($ids) > 200) {
                fail(422, 'invalid', 'Select at least one order.');
            }
            $pid = input_int($b, 'partner_id', 0, PHP_INT_MAX, false) ?? 0;
            $partner = $pid ? one("SELECT * FROM admins WHERE id = ? AND role = 'delivery' AND active = 1", [$pid]) : null;
            if ($pid && !$partner) {
                fail(422, 'invalid', 'Choose an active delivery partner.');
            }
            $done = 0;
            $skipped = [];
            foreach (array_unique(array_map('intval', $ids)) as $id) {
                $o = one('SELECT * FROM orders WHERE id = ?', [$id]);
                if (!$o) {
                    continue;
                }
                try {
                    if ($partner) {
                        q('UPDATE orders SET partner_id = ?, delivery_partner = ? WHERE id = ?', [$partner['id'], partner_label($partner), $id]);
                    }
                    order_set_status($o, $to, 'admin:' . $me['username']);
                    $done++;
                } catch (ApiError $e) {
                    $skipped[] = $o['number'] . ': ' . $e->getMessage();
                }
            }
            log_activity('order.bulk', 'order', null, "Bulk " . status_label($to) . ": $done order(s)" . ($partner ? " · partner {$partner['name']}" : ''));
            return ['done' => $done, 'skipped' => $skipped];
        }],

        // ----- invoice and picking list
        ['GET', '/admin/orders/{id}/invoice', function ($id) {
            require_admin(['owner', 'manager', 'packer']);
            return invoice_data(order_load($id));
        }],
        ['GET', '/admin/picking', function () {
            require_admin(ROLES_ORDERS);
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');
            $slot = isset($_GET['slot']) && $_GET['slot'] !== '' ? (int) $_GET['slot'] : null;
            return picking_list($date, $slot);
        }],

        // ----- collections (owner, manager)
        ['GET', '/admin/collections', function () {
            require_admin(['owner', 'manager']);
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');
            return collections($date);
        }],
        ['POST', '/admin/collections/settle', function () {
            $me = require_admin(['owner', 'manager']);
            $pid = input_int(body(), 'partner_id', 0, PHP_INT_MAX, true, 'partner');
            $date = (string) (body()['date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                fail(422, 'invalid', 'Choose a date.');
            }
            $amt = (int) scalar("SELECT COALESCE(SUM(collected_paise), 0) FROM orders WHERE partner_id = ? AND collected_method = 'cash' AND cash_settled = 0 AND status = 'delivered' AND collected_at BETWEEN ? AND ?", [$pid, "$date 00:00:00", "$date 23:59:59"]);
            q("UPDATE orders SET cash_settled = 1 WHERE partner_id = ? AND collected_method = 'cash' AND cash_settled = 0 AND status = 'delivered' AND collected_at BETWEEN ? AND ?", [$pid, "$date 00:00:00", "$date 23:59:59"]);
            $p = one('SELECT name FROM admins WHERE id = ?', [$pid]);
            log_activity('cash.settle', 'collection', $pid, 'Received ₹' . rupees($amt) . ' cash from ' . ($p['name'] ?? 'partner') . " for $date");
            return ['settled' => rupees($amt)];
        }],

        // ----- delivery partner app
        ['GET', '/admin/my-deliveries', function () {
            $me = require_admin(['delivery']);
            $rows = all("SELECT * FROM orders WHERE partner_id = ? AND (status IN ('packed','out_for_delivery') OR (status = 'delivered' AND collected_at >= ?)) ORDER BY status = 'delivered', slot_date, slot_start, id", [$me['id'], date('Y-m-d') . ' 00:00:00']);
            $s = settings();
            return [
                'orders' => array_map(fn($o) => order_out($o, true) + ['collected_method' => (string) $o['collected_method'], 'collected' => rupees((int) $o['collected_paise'])], $rows),
                // Company UPI for the "Show UPI QR" button at the door (works even when online UPI payment is off).
                'upi' => $s['upi_id'] !== '' ? ['id' => $s['upi_id'], 'name' => $s['upi_name'] ?: $s['company_name']] : null,
            ];
        }],
        ['POST', '/admin/my-deliveries/{id}/start', function ($id) {
            $me = require_admin(['delivery']);
            $o = order_for_admin($id, $me);
            return order_out(order_set_status($o, 'out_for_delivery', 'delivery:' . $me['username']), true);
        }],
        ['POST', '/admin/my-deliveries/{id}/delivered', function ($id) {
            $me = require_admin(['delivery']);
            $o = order_for_admin($id, $me);
            return order_out(mark_delivered($o, $me, body()), true);
        }],
    ];
}

/**
 * Delivered + what was collected at the door. Online-paid orders collect nothing.
 * Used by delivery partners and by admins marking an order delivered.
 */
function mark_delivered(array $o, array $me, array $b): array
{
    $method = (string) ($b['collected'] ?? '');
    $prepaid = $o['payment_status'] === 'paid';
    if (!$prepaid && !in_array($method, ['cash', 'upi'], true)) {
        if ($me['role'] === 'delivery') {
            fail(422, 'invalid', 'Choose how the customer paid: cash or UPI.', ['field' => 'collected']);
        }
        $method = $o['payment_method'] === 'cod' ? 'cash' : 'upi';
    }
    $o2 = order_set_status($o, 'delivered', ($me['role'] === 'delivery' ? 'delivery:' : 'admin:') . $me['username'], $prepaid ? '' : 'Collected by ' . strtoupper($method));
    // Goods handed back at the door are not paid for.
    $due = max(0, (int) $o['total_paise'] - door_return_paise((int) $o['id']));
    q('UPDATE orders SET collected_method = ?, collected_paise = ?, collected_at = ?, partner_id = COALESCE(partner_id, ?) WHERE id = ?',
        [$prepaid ? 'online' : $method, $prepaid ? 0 : $due, now(), $me['role'] === 'delivery' ? $me['id'] : null, $o['id']]);
    log_activity('order.delivered', 'order', (int) $o['id'], "{$o['number']} delivered" . ($prepaid ? ' (paid online)' : ', collected ₹' . rupees($due) . ' by ' . strtoupper($method)));
    return order_load((int) $o2['id']);
}
