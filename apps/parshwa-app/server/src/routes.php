<?php
declare(strict_types=1);

/** [method, path pattern, handler]. {id} matches a number. */
function routes(): array
{
    return array_merge(admin_ops_routes(), phase2_routes(), phase3_routes(), phase4_routes(), phase5_routes(), phase6_routes(), base_routes());
}

function base_routes(): array
{
    return [
        // ------------------------------------------------ public
        ['GET', '/health', fn() => ['ok' => true, 'time' => now()]],
        ['GET', '/config', fn() => public_settings()],
        ['GET', '/catalog', fn() => catalog()],
        ['GET', '/slots', fn() => ['slots' => delivery_slots()]],

        // ------------------------------------------------ customer login
        ['POST', '/auth/otp', fn() => otp_request(normalise_phone(body()['phone'] ?? ''))],
        ['POST', '/auth/verify', function () {
            $b = body();
            $code = preg_replace('/\D/', '', (string) ($b['code'] ?? ''));
            if (strlen($code) !== 6) {
                fail(422, 'invalid', 'Enter the 6-digit code.', ['field' => 'code']);
            }
            return otp_verify(normalise_phone($b['phone'] ?? ''), $code);
        }],
        ['POST', '/auth/logout', function () { logout_current(); return ['ok' => true]; }],

        // ------------------------------------------------ customer account
        ['GET', '/me', fn() => customer_out(require_customer())],
        ['PATCH', '/me', function () {
            $c = require_customer();
            $name = (string) input_str(body(), 'name', 100, false);
            q('UPDATE customers SET name = ? WHERE id = ?', [$name, $c['id']]);
            return customer_out(one('SELECT * FROM customers WHERE id = ?', [$c['id']]));
        }],
        ['GET', '/addresses', function () {
            $c = require_customer();
            return ['addresses' => array_map('address_out', all('SELECT * FROM addresses WHERE customer_id = ? AND deleted = 0 ORDER BY id', [$c['id']]))];
        }],
        ['POST', '/addresses', function () {
            $c = require_customer();
            if ((int) scalar('SELECT COUNT(*) FROM addresses WHERE customer_id = ? AND deleted = 0', [$c['id']]) >= 20) {
                fail(422, 'invalid', 'You can save up to 20 addresses.');
            }
            $pin = preg_replace('/\D/', '', (string) (body()['pincode'] ?? ''));
            if ($pin !== '' && !preg_match('/^[1-9]\d{5}$/', $pin)) {
                fail(422, 'invalid', 'Enter a 6-digit PIN code.', ['field' => 'pincode']);
            }
            $pin = $pin ?: (pin_in_text((string) (body()['line'] ?? '')) ?? '');
            area_for_pin($pin); // refuses PIN codes outside the delivery areas (when areas are on)
            $lat = input_num(body(), 'lat', -90, 90, false, 'latitude');
            $lng = input_num(body(), 'lng', -180, 180, false, 'longitude');
            $id = insert('addresses', [
                'customer_id' => $c['id'],
                'label' => input_str(body(), 'label', 30, true, 'address name'),
                'line' => input_str(body(), 'line', 200, true, 'address'),
                'pincode' => $pin,
                'lat' => $lat !== null && $lng !== null ? round((float) $lat, 7) : null,
                'lng' => $lat !== null && $lng !== null ? round((float) $lng, 7) : null,
                'created_at' => now(),
            ]);
            return address_out(one('SELECT * FROM addresses WHERE id = ?', [$id]));
        }],
        ['DELETE', '/addresses/{id}', function ($id) {
            $c = require_customer();
            q('UPDATE addresses SET deleted = 1 WHERE id = ? AND customer_id = ?', [$id, $c['id']]);
            return ['ok' => true];
        }],

        // ------------------------------------------------ customer orders
        ['POST', '/orders', fn() => order_out(order_create(require_customer(), body()))],
        ['GET', '/orders', function () {
            $c = require_customer();
            return ['orders' => array_map('order_out', all('SELECT * FROM orders WHERE customer_id = ? ORDER BY id DESC LIMIT 50', [$c['id']]))];
        }],
        ['GET', '/orders/{id}', function ($id) {
            $o = customer_order($id);
            return order_out($o) + delivery_queue($o);
        }],
        // Customer paid by UPI QR: they send the UPI reference (UTR) so the shop can match it in its bank app.
        ['POST', '/orders/{id}/payment-ref', function ($id) {
            $o = customer_order($id);
            if ($o['payment_method'] !== 'upi_online') {
                fail(409, 'invalid', 'This order is not paid online.');
            }
            if ($o['status'] === 'cancelled' || $o['payment_status'] === 'paid') {
                fail(409, 'invalid', $o['payment_status'] === 'paid' ? 'This order is already paid.' : 'This order was cancelled.');
            }
            $ref = strtoupper(preg_replace('/\s+/', '', (string) (body()['ref'] ?? '')));
            if (!preg_match('/^[A-Z0-9]{6,30}$/', $ref)) {
                fail(422, 'invalid', 'Enter the UPI reference / UTR number from your UPI app (usually 12 digits).', ['field' => 'ref']);
            }
            q('UPDATE orders SET payment_ref = ?, updated_at = ? WHERE id = ?', [$ref, now(), $o['id']]);
            insert('order_events', ['order_id' => $o['id'], 'status' => $o['status'], 'note' => "UPI payment reported, ref $ref", 'actor' => 'customer', 'created_at' => now()]);
            return order_out(order_load((int) $o['id']));
        }],
        ['POST', '/orders/{id}/ratings', function ($id) {
            $o = customer_order($id);
            if ($o['status'] !== 'delivered') {
                fail(409, 'not_delivered', 'You can rate items after your order is delivered.');
            }
            $pid = input_int(body(), 'product_id', 1, PHP_INT_MAX, true, 'product');
            $stars = input_int(body(), 'stars', 1, 5, true, 'rating');
            if (!scalar('SELECT COUNT(*) FROM order_items WHERE order_id = ? AND product_id = ?', [$o['id'], $pid])) {
                fail(422, 'invalid', 'That item is not in this order.');
            }
            if (!one('SELECT id FROM products WHERE id = ?', [$pid])) {
                fail(409, 'gone', 'This product is no longer sold.');
            }
            tx(function () use ($o, $pid, $stars) {
                $existing = one('SELECT id FROM product_ratings WHERE product_id = ? AND customer_id = ?', [$pid, $o['customer_id']]);
                if ($existing) {
                    q('UPDATE product_ratings SET stars = ?, order_id = ?, updated_at = ? WHERE id = ?', [$stars, $o['id'], now(), $existing['id']]);
                } else {
                    insert('product_ratings', ['product_id' => $pid, 'customer_id' => $o['customer_id'], 'order_id' => $o['id'], 'stars' => $stars, 'created_at' => now(), 'updated_at' => now()]);
                }
                q('UPDATE products SET rating_sum = (SELECT COALESCE(SUM(stars), 0) FROM product_ratings WHERE product_id = ?),
                                       rating_count = (SELECT COUNT(*) FROM product_ratings WHERE product_id = ?) WHERE id = ?', [$pid, $pid, $pid]);
            });
            return order_out(order_load((int) $o['id']));
        }],
        ['POST', '/orders/{id}/cancel', function ($id) {
            $o = customer_order($id);
            if (!in_array($o['status'], CUSTOMER_CAN_CANCEL, true)) {
                fail(409, 'too_late', 'This order is already packed and can no longer be cancelled.');
            }
            $reason = (string) input_str(body(), 'reason', 200, false);
            return order_out(order_set_status($o, 'cancelled', 'customer', $reason ?: 'Cancelled by customer'));
        }],

        // ------------------------------------------------ admin
        ['POST', '/admin/login', fn() => admin_login(
            (string) input_str(body(), 'username', 60, true),
            (string) input_str(body(), 'password', 200, true)
        )],
        ['POST', '/admin/logout', function () { require_admin(ROLES_ALL); logout_current(); return ['ok' => true]; }],
        ['GET', '/admin/me', function () {
            $a = require_admin(ROLES_ALL);
            return admin_out($a);
        }],
        ['POST', '/admin/password', function () {
            $a = require_admin(ROLES_ALL);
            $cur = (string) input_str(body(), 'current', 200, true, 'current password');
            $new = (string) input_str(body(), 'new', 200, true, 'new password');
            if (!password_verify($cur, $a['password_hash'])) {
                fail(422, 'invalid', 'Current password is wrong.', ['field' => 'current']);
            }
            if (strlen($new) < 8) {
                fail(422, 'invalid', 'New password must be at least 8 characters.', ['field' => 'new']);
            }
            q('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $a['id']]);
            // Sign out every other session for this admin.
            q("DELETE FROM tokens WHERE kind = 'admin' AND subject_id = ? AND token_hash <> ?", [$a['id'], token_hash((string) bearer_token())]);
            return ['ok' => true];
        }],
        ['GET', '/admin/dashboard', fn() => admin_dashboard(require_admin(ROLES_ORDERS))],

        ['GET', '/admin/orders', function () {
            require_admin(ROLES_ORDERS);
            $where = [];
            $p = [];
            $status = $_GET['status'] ?? '';
            if ($status === 'open') {
                $where[] = "status IN ('placed','confirmed','packed','out_for_delivery')";
            } elseif (in_array($status, ORDER_STATUSES, true)) {
                $where[] = 'status = ?';
                $p[] = $status;
            }
            if (!empty($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])) {
                $where[] = 'slot_date = ?';
                $p[] = $_GET['date'];
            }
            $search = trim((string) ($_GET['q'] ?? ''));
            if ($search !== '') {
                $where[] = '(number LIKE ? OR contact_phone LIKE ? OR contact_name LIKE ?)';
                array_push($p, "%$search%", "%$search%", "%$search%");
            }
            $sql = 'SELECT * FROM orders' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
            $sql .= $status === 'open' ? ' ORDER BY slot_date, slot_start, id' : ' ORDER BY id DESC';
            $limit = min(200, max(1, (int) ($_GET['limit'] ?? 100)));
            return ['orders' => array_map(fn($o) => admin_order_row($o), all("$sql LIMIT $limit", $p))];
        }],
        ['GET', '/admin/orders/{id}', function ($id) {
            require_admin(ROLES_ORDERS);
            return order_out(order_load($id), true);
        }],
        ['POST', '/admin/orders/{id}/status', function ($id) {
            $a = require_admin(ROLES_ORDERS);
            $to = (string) input_str(body(), 'status', 30, true);
            $note = (string) input_str(body(), 'note', 200, false);
            if (!can_set_status($a, $to)) {
                fail(403, 'forbidden', 'Your login cannot change orders to ' . strtolower(status_label($to)) . '.');
            }
            $o = order_load($id);
            if ($to === 'delivered') {
                return order_out(mark_delivered($o, $a, body()), true);
            }
            $o2 = order_set_status($o, $to, 'admin:' . $a['username'], $note);
            log_activity('order.status', 'order', (int) $o['id'], "{$o['number']}: " . status_label($o['status']) . ' → ' . status_label($to) . ($note ? " ($note)" : ''));
            return order_out($o2, true);
        }],
        ['PATCH', '/admin/orders/{id}', function ($id) {
            require_admin();
            $o = order_load($id);
            $b = body();
            $data = [];
            if (array_key_exists('delivery_partner', $b)) {
                $data['delivery_partner'] = (string) input_str($b, 'delivery_partner', 100, false);
            }
            if (array_key_exists('admin_note', $b)) {
                $data['admin_note'] = (string) input_str($b, 'admin_note', 500, false);
            }
            if (array_key_exists('payment_status', $b)) {
                if (!in_array($b['payment_status'], ['pending', 'paid'], true)) {
                    fail(422, 'invalid', 'Payment status must be pending or paid.');
                }
                $data['payment_status'] = $b['payment_status'];
            }
            if ($data) {
                $data['updated_at'] = now();
                update('orders', (int) $o['id'], $data);
                $what = [];
                if (isset($data['payment_status'])) {
                    $what[] = 'payment ' . ($data['payment_status'] === 'paid' ? 'received' : 'marked unpaid');
                }
                if (isset($data['delivery_partner'])) {
                    $what[] = 'partner "' . $data['delivery_partner'] . '"';
                }
                if (isset($data['admin_note'])) {
                    $what[] = 'note';
                }
                log_activity('order.update', 'order', (int) $o['id'], "{$o['number']}: " . implode(', ', $what));
            }
            return order_out(order_load($id), true);
        }],

        ['GET', '/admin/products', function () {
            require_admin();
            return [
                'products' => array_map(fn($p) => product_out($p, true), all('SELECT p.*, (SELECT COUNT(*) FROM order_items oi WHERE oi.product_id = p.id) AS order_lines FROM products p ORDER BY p.sort_order, p.name')),
                'categories' => admin_categories(),
            ];
        }],
        ['POST', '/admin/products', function () {
            require_admin();
            return product_out(product_save(null, body()), true);
        }],
        ['PATCH', '/admin/products/{id}', function ($id) {
            require_admin();
            return product_out(product_save($id, body()), true);
        }],
        ['DELETE', '/admin/products/{id}', function ($id) {
            require_admin();
            $p = one('SELECT * FROM products WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Product not found.');
            product_delete($p);
            return ['ok' => true];
        }],
        ['POST', '/admin/products/bulk', function () {
            require_admin();
            return products_bulk(body());
        }],
        ['POST', '/admin/products/{id}/image', function ($id) {
            require_admin();
            return product_out(product_image_upload($id), true);
        }],
        ['DELETE', '/admin/products/{id}/image', function ($id) {
            require_admin();
            $p = one('SELECT * FROM products WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Product not found.');
            product_image_delete_file($p['image']);
            q('UPDATE products SET image = NULL, updated_at = ? WHERE id = ?', [now(), $id]);
            return product_out(one('SELECT * FROM products WHERE id = ?', [$id]), true);
        }],
        ['POST', '/admin/products/import', function () {
            require_admin();
            return products_import(body()['rows'] ?? null);
        }],

        ['GET', '/admin/categories', function () { require_admin(); return ['categories' => admin_categories()]; }],
        ['POST', '/admin/categories', function () { require_admin(); return category_save(null, body()); }],
        ['PATCH', '/admin/categories/{id}', function ($id) { require_admin(); return category_save($id, body()); }],
        ['POST', '/admin/categories/{id}/image', function ($id) {
            require_admin();
            $c = one('SELECT * FROM categories WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Category not found.');
            $name = save_uploaded_image('c' . $id);
            product_image_delete_file($c['image'] ?? null);
            q('UPDATE categories SET image = ? WHERE id = ?', [$name, $id]);
            return category_save($id, []);
        }],
        ['DELETE', '/admin/categories/{id}/image', function ($id) {
            require_admin();
            $c = one('SELECT * FROM categories WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Category not found.');
            product_image_delete_file($c['image'] ?? null);
            q('UPDATE categories SET image = NULL WHERE id = ?', [$id]);
            return category_save($id, []);
        }],
        ['DELETE', '/admin/categories/{id}', function ($id) {
            require_admin();
            if ((int) scalar('SELECT COUNT(*) FROM products WHERE category_id = ?', [$id])) {
                fail(409, 'in_use', 'Move or delete the products in this category first.');
            }
            $c = one('SELECT * FROM categories WHERE id = ?', [$id]);
            q('DELETE FROM categories WHERE id = ?', [$id]);
            product_image_delete_file($c['image'] ?? null);
            return ['ok' => true];
        }],

        ['GET', '/admin/customers', function () {
            require_admin();
            $search = trim((string) ($_GET['q'] ?? ''));
            $p = [];
            $where = '';
            if ($search !== '') {
                $where = 'WHERE c.phone LIKE ? OR c.name LIKE ?';
                $p = ["%$search%", "%$search%"];
            }
            $rows = all("SELECT c.*,
                    (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id AND o.status <> 'cancelled') AS order_count,
                    (SELECT COALESCE(SUM(total_paise), 0) FROM orders o WHERE o.customer_id = c.id AND o.status = 'delivered') AS spent_paise,
                    (SELECT MAX(created_at) FROM orders o WHERE o.customer_id = c.id) AS last_order_at
                FROM customers c $where ORDER BY c.id DESC LIMIT 500", $p);
            return ['customers' => array_map(fn($c) => [
                'id' => (int) $c['id'],
                'phone' => $c['phone'],
                'name' => $c['name'] ?? '',
                'blocked' => (bool) $c['blocked'],
                'deleted' => !empty($c['deleted_at']),
                'order_count' => (int) $c['order_count'],
                'spent' => rupees((int) $c['spent_paise']),
                'last_order_at' => $c['last_order_at'],
                'joined_at' => $c['created_at'],
            ], $rows)];
        }],
        ['PATCH', '/admin/customers/{id}', function ($id) {
            require_admin();
            $b = body();
            if (!one('SELECT id FROM customers WHERE id = ?', [$id])) {
                fail(404, 'not_found', 'Customer not found.');
            }
            if (array_key_exists('note', $b)) {
                $note = (string) input_str($b, 'note', 500, false);
                q('UPDATE customers SET note = ? WHERE id = ?', [$note, $id]);
                log_activity('customer.note', 'customer', $id, 'Updated note');
            }
            $blocked = input_bool($b, 'blocked');
            if ($blocked !== null) {
                $c = one('SELECT phone FROM customers WHERE id = ?', [$id]);
                log_activity($blocked ? 'customer.block' : 'customer.unblock', 'customer', $id, ($blocked ? 'Blocked ' : 'Unblocked ') . ($c['phone'] ?? "#$id"));
                q('UPDATE customers SET blocked = ? WHERE id = ?', [$blocked ? 1 : 0, $id]);
                if ($blocked) {
                    q("DELETE FROM tokens WHERE kind = 'customer' AND subject_id = ?", [$id]);
                }
            }
            return ['ok' => true];
        }],

        ['GET', '/admin/settings', function () { require_admin(['owner']); return ['settings' => settings(), 'spec' => settings_spec()]; }],
        ['PUT', '/admin/settings', function () { require_admin(['owner']); return ['settings' => settings_save(body())]; }],
    ];
}

function address_out(array $a): array
{
    return [
        'id' => (int) $a['id'], 'label' => $a['label'], 'line' => $a['line'], 'pincode' => (string) ($a['pincode'] ?? ''),
        'lat' => isset($a['lat']) ? (float) $a['lat'] : null, 'lng' => isset($a['lng']) ? (float) $a['lng'] : null,
    ];
}

function customer_order(int $id): array
{
    $c = require_customer();
    $o = one('SELECT * FROM orders WHERE id = ? AND customer_id = ?', [$id, $c['id']]);
    if (!$o) {
        fail(404, 'not_found', 'Order not found.');
    }
    return $o;
}

function admin_order_row(array $o): array
{
    return [
        'id' => (int) $o['id'],
        'number' => $o['number'],
        'status' => $o['status'],
        'status_label' => status_label($o['status']),
        'customer' => ['name' => $o['contact_name'], 'phone' => $o['contact_phone']],
        'address' => $o['address_label'] . ', ' . $o['address_line'],
        'slot' => slot_label($o['slot_date'], (int) $o['slot_start'], (int) $o['slot_end']),
        'slot_date' => $o['slot_date'],
        'total' => rupees((int) $o['total_paise']),
        'payment_label' => payment_label($o['payment_method']),
        'payment_status' => $o['payment_status'],
        'payment_ref' => (string) ($o['payment_ref'] ?? ''),
        'delivery_partner' => $o['delivery_partner'],
        'created_at' => $o['created_at'],
    ];
}

function admin_dashboard(array $admin): array
{
    $today = date('Y-m-d');
    $start = "$today 00:00:00";
    $byStatus = [];
    foreach (all("SELECT status, COUNT(*) AS n FROM orders WHERE status IN ('placed','confirmed','packed','out_for_delivery') GROUP BY status") as $r) {
        $byStatus[$r['status']] = (int) $r['n'];
    }
    $slotsToday = all("SELECT slot_start, slot_end, COUNT(*) AS n FROM orders WHERE slot_date = ? AND status <> 'cancelled' GROUP BY slot_start, slot_end ORDER BY slot_start", [$today]);
    return [
        'admin' => $admin['name'],
        'orders_today' => (int) scalar("SELECT COUNT(*) FROM orders WHERE created_at >= ? AND status <> 'cancelled'", [$start]),
        'sales_today' => rupees((int) scalar("SELECT COALESCE(SUM(total_paise), 0) FROM orders WHERE created_at >= ? AND status <> 'cancelled'", [$start])),
        'delivered_today' => (int) scalar("SELECT COUNT(*) FROM orders WHERE slot_date = ? AND status = 'delivered'", [$today]),
        'customers_total' => (int) scalar('SELECT COUNT(*) FROM customers'),
        'open_by_status' => $byStatus,
        'open_total' => array_sum($byStatus),
        'latest_order_id' => (int) scalar('SELECT COALESCE(MAX(id), 0) FROM orders'),
        'deliveries_today' => array_map(fn($r) => [
            'time' => hour_label((int) $r['slot_start']) . ' – ' . hour_label((int) $r['slot_end']),
            'orders' => (int) $r['n'],
        ], $slotsToday),
        'low_stock' => array_map(fn($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'size' => $p['size'], 'stock' => (int) $p['stock']],
            all('SELECT id, name, size, stock FROM products WHERE active = 1 AND stock <= 5 ORDER BY stock, name LIMIT 20')),
        'accepting_orders' => settings()['accepting_orders'],
        'returns_open' => (int) scalar("SELECT COUNT(*) FROM returns WHERE status IN ('requested','approved','picked_up')"),
    ];
}

// ---------------------------------------------------------------- admin: categories & products

function admin_categories(): array
{
    $rows = all('SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count FROM categories c ORDER BY sort_order, name');
    return array_map(fn($c) => category_out($c, true), $rows);
}

function category_save(?int $id, array $b): array
{
    $data = [];
    if ($id === null || array_key_exists('name', $b)) {
        $data['name'] = input_str($b, 'name', 80, true, 'category name');
        $dupe = one('SELECT id FROM categories WHERE name = ?' . ($id ? ' AND id <> ?' : ''), $id ? [$data['name'], $id] : [$data['name']]);
        if ($dupe) {
            fail(422, 'invalid', 'A category with this name already exists.', ['field' => 'name']);
        }
    }
    if (array_key_exists('emoji', $b)) {
        $data['emoji'] = input_str($b, 'emoji', 16, false) ?? '📦';
    }
    if (array_key_exists('tint', $b)) {
        $tint = (string) input_str($b, 'tint', 16, false);
        if ($tint !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $tint)) {
            fail(422, 'invalid', 'Colour must look like #eef3fc.', ['field' => 'tint']);
        }
        $data['tint'] = $tint ?: '#eef3fc';
    }
    if (array_key_exists('sort_order', $b)) {
        $data['sort_order'] = input_int($b, 'sort_order', -100000, 100000, true, 'order');
    }
    if (array_key_exists('active', $b)) {
        $data['active'] = input_bool($b, 'active') ? 1 : 0;
    }
    if ($id === null) {
        $id = insert('categories', $data);
    } else {
        if (!one('SELECT id FROM categories WHERE id = ?', [$id])) {
            fail(404, 'not_found', 'Category not found.');
        }
        update('categories', $id, $data);
    }
    foreach (admin_categories() as $c) {
        if ($c['id'] === $id) {
            return $c;
        }
    }
    return [];
}

function product_save(?int $id, array $b): array
{
    $existing = null;
    if ($id !== null) {
        $existing = one('SELECT * FROM products WHERE id = ?', [$id]);
        if (!$existing) {
            fail(404, 'not_found', 'Product not found.');
        }
    }
    $isNew = $existing === null;
    $data = [];
    $has = fn($k) => $isNew || array_key_exists($k, $b);

    if ($has('sku')) {
        $sku = strtoupper((string) input_str($b, 'sku', 40, true, 'product code'));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_.\/-]*$/', $sku)) {
            fail(422, 'invalid', 'Product code can use letters, numbers, dash, dot, slash and underscore.', ['field' => 'sku']);
        }
        $dupe = one('SELECT id FROM products WHERE sku = ?' . ($id ? ' AND id <> ?' : ''), $id ? [$sku, $id] : [$sku]);
        if ($dupe) {
            fail(422, 'invalid', 'Another product already uses this code.', ['field' => 'sku']);
        }
        $data['sku'] = $sku;
    }
    if ($has('name')) {
        $data['name'] = input_str($b, 'name', 150, true, 'product name');
    }
    if ($has('category_id')) {
        $cid = input_int($b, 'category_id', 1, PHP_INT_MAX, true, 'category');
        if (!one('SELECT id FROM categories WHERE id = ?', [$cid])) {
            fail(422, 'invalid', 'Choose a category.', ['field' => 'category_id']);
        }
        $data['category_id'] = $cid;
    }
    if (array_key_exists('hsn', $b)) {
        $hsn = preg_replace('/\s+/', '', (string) input_str($b, 'hsn', 10, false));
        if ($hsn !== '' && !preg_match('/^\d{4,8}$/', $hsn)) {
            fail(422, 'invalid', 'HSN code must be 4 to 8 digits.', ['field' => 'hsn']);
        }
        $data['hsn'] = $hsn;
    }
    if (array_key_exists('gst_rate', $b) && $b['gst_rate'] !== '' && $b['gst_rate'] !== null) {
        $g = (float) input_num($b, 'gst_rate', 0, 28, true, 'GST rate');
        if (!in_array($g, [0.0, 0.25, 3.0, 5.0, 12.0, 18.0, 28.0], true)) {
            fail(422, 'invalid', 'GST rate must be 0, 0.25, 3, 5, 12, 18 or 28.', ['field' => 'gst_rate']);
        }
        $data['gst_rate'] = $g;
    }
    foreach (['brand' => 80, 'size' => 40, 'note' => 150] as $k => $max) {
        if (array_key_exists($k, $b)) {
            $data[$k] = (string) input_str($b, $k, $max, false);
        }
    }
    if (array_key_exists('emoji', $b)) {
        $data['emoji'] = input_str($b, 'emoji', 16, false) ?? '📦';
    }
    if ($has('price')) {
        $data['price_paise'] = paise(input_num($b, 'price', 0.01, 1000000, true, 'price'));
    }
    if ($has('mrp') || isset($data['price_paise'])) {
        $mrp = array_key_exists('mrp', $b) && $b['mrp'] !== '' && $b['mrp'] !== null
            ? paise(input_num($b, 'mrp', 0.01, 1000000, true, 'MRP'))
            : (int) ($existing['mrp_paise'] ?? $data['price_paise']);
        $price = $data['price_paise'] ?? (int) $existing['price_paise'];
        if ($mrp < $price) {
            fail(422, 'invalid', 'MRP cannot be lower than the selling price.', ['field' => 'mrp']);
        }
        $data['mrp_paise'] = $mrp;
    }
    if ($has('stock')) {
        $data['stock'] = input_int($b, 'stock', 0, 1000000, !$isNew, 'stock') ?? 0;
    }
    if (array_key_exists('active', $b)) {
        $data['active'] = input_bool($b, 'active') ? 1 : 0;
    }
    if (array_key_exists('sort_order', $b)) {
        $data['sort_order'] = input_int($b, 'sort_order', -100000, 100000, true, 'order');
    }
    $data['updated_at'] = now();
    if ($isNew) {
        $data['created_at'] = now();
        $id = insert('products', $data);
        stock_move($id, (int) ($data['stock'] ?? 0), 'adjust', 'Opening stock');
        log_activity('product.create', 'product', $id, 'Added ' . $data['name'] . ' at ₹' . rupees($data['price_paise']));
    } else {
        update('products', $id, $data);
        if (isset($data['stock']) && (int) $data['stock'] !== (int) $existing['stock']) {
            stock_move($id, (int) $data['stock'] - (int) $existing['stock'], 'adjust', 'Changed on the product');
        }
        $changes = [];
        if (isset($data['price_paise']) && (int) $data['price_paise'] !== (int) $existing['price_paise']) {
            $changes[] = 'price ₹' . rupees((int) $existing['price_paise']) . ' → ₹' . rupees($data['price_paise']);
        }
        if (isset($data['mrp_paise']) && (int) $data['mrp_paise'] !== (int) $existing['mrp_paise']) {
            $changes[] = 'MRP ₹' . rupees((int) $existing['mrp_paise']) . ' → ₹' . rupees($data['mrp_paise']);
        }
        if (isset($data['stock']) && (int) $data['stock'] !== (int) $existing['stock']) {
            $changes[] = 'stock ' . $existing['stock'] . ' → ' . $data['stock'];
        }
        if (isset($data['active']) && (int) $data['active'] !== (int) $existing['active']) {
            $changes[] = $data['active'] ? 'shown in shop' : 'hidden from shop';
        }
        foreach (['name', 'note', 'hsn', 'gst_rate', 'size', 'brand'] as $k) {
            if (isset($data[$k]) && (string) $data[$k] !== (string) $existing[$k]) {
                $changes[] = $k;
            }
        }
        if ($changes) {
            log_activity('product.update', 'product', $id, $existing['name'] . ': ' . implode(', ', $changes));
        }
    }
    return one('SELECT * FROM products WHERE id = ?', [$id]);
}

function product_image_upload(int $id): array
{
    $p = one('SELECT * FROM products WHERE id = ?', [$id]);
    if (!$p) {
        fail(404, 'not_found', 'Product not found.');
    }
    $name = save_uploaded_image('p' . $p['id']);
    product_image_delete_file($p['image']);
    q('UPDATE products SET image = ?, updated_at = ? WHERE id = ?', [$name, now(), $id]);
    return one('SELECT * FROM products WHERE id = ?', [$id]);
}

/** Checks and saves the uploaded "image" file; returns the new file name. */
function save_uploaded_image(string $prefix): string
{
    $f = $_FILES['image'] ?? null;
    if (!$f || !is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
        fail(422, 'invalid', in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The photo is too large.' : 'Choose a photo to upload.');
    }
    if ($f['size'] > 3 * 1024 * 1024) {
        fail(422, 'invalid', 'The photo must be 3 MB or smaller.');
    }
    $info = @getimagesize($f['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) {
        fail(422, 'invalid', 'The photo must be a JPG, PNG or WebP image.');
    }
    $dir = (string) cfg('uploads_dir');
    if ($dir === '' || (!is_dir($dir) && !mkdir($dir, 0775, true))) {
        fail(500, 'storage', 'The photo folder could not be created.');
    }
    protect_uploads_dir($dir);
    $name = $prefix . '-' . bin2hex(random_bytes(8)) . '.' . $types[$info[2]];
    $ok = is_uploaded_file($f['tmp_name']) ? move_uploaded_file($f['tmp_name'], "$dir/$name") : rename($f['tmp_name'], "$dir/$name");
    if (!$ok) {
        fail(500, 'storage', 'The photo could not be saved.');
    }
    return $name;
}

/** The photos folder must never run code, even if someone manages to upload a script. */
function protect_uploads_dir(string $dir): void
{
    $file = dirname($dir) . '/.htaccess';
    if (!is_file($file)) {
        @file_put_contents($file, "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|pl|py|cgi|sh)$\">\n  Require all denied\n</FilesMatch>\n");
    }
}

function product_image_delete_file(?string $file): void
{
    if ($file && preg_match('/^[\w.-]+$/', $file)) {
        @unlink(rtrim((string) cfg('uploads_dir'), '/') . '/' . $file);
    }
}

/** Adds or updates products by product code. Rows: sku, name, category, brand, size, price, mrp, stock, emoji. */
function products_import($rows): array
{
    if (!is_array($rows) || !$rows) {
        fail(422, 'invalid', 'The file has no product rows.');
    }
    if (count($rows) > 5000) {
        fail(422, 'invalid', 'Import at most 5000 products at a time.');
    }
    $created = 0;
    $updated = 0;
    $errors = [];
    foreach (array_values($rows) as $i => $r) {
        $line = $i + 2; // row 1 is the header
        if (!is_array($r)) {
            $errors[] = "Row $line: not a product.";
            continue;
        }
        try {
            tx(function () use ($r, &$created, &$updated) {
                $catName = trim((string) ($r['category'] ?? '')) ?: 'Other';
                $cat = one('SELECT id FROM categories WHERE name = ?', [$catName]);
                $catId = $cat ? (int) $cat['id'] : insert('categories', ['name' => mb_substr($catName, 0, 80), 'sort_order' => 100]);
                $sku = strtoupper(trim((string) ($r['sku'] ?? '')));
                $existing = $sku !== '' ? one('SELECT id FROM products WHERE sku = ?', [$sku]) : null;
                $data = ['sku' => $sku, 'name' => $r['name'] ?? '', 'category_id' => $catId, 'price' => $r['price'] ?? ''];
                foreach (['brand', 'size', 'mrp', 'stock', 'note', 'hsn', 'gst_rate'] as $k) {
                    if (isset($r[$k]) && trim((string) $r[$k]) !== '') {
                        $data[$k] = is_string($r[$k]) ? trim($r[$k]) : $r[$k];
                    }
                }
                foreach (['price', 'mrp'] as $k) {
                    if (isset($data[$k]) && is_string($data[$k])) {
                        $data[$k] = str_replace(['₹', ',', ' '], '', $data[$k]);
                    }
                }
                product_save($existing ? (int) $existing['id'] : null, $data);
                $existing ? $updated++ : $created++;
            });
        } catch (ApiError $e) {
            $errors[] = "Row $line" . (!empty($r['sku']) ? ' (' . $r['sku'] . ')' : '') . ': ' . $e->getMessage();
        }
    }
    log_activity('product.import', 'product', null, "CSV import: $created added, $updated updated, " . count($errors) . ' skipped');
    return ['created' => $created, 'updated' => $updated, 'errors' => array_slice($errors, 0, 200), 'error_count' => count($errors)];
}

/** Deletes a product that has never been ordered (ordered products keep their history; hide those instead). */
function product_delete(array $p): void
{
    if ((int) scalar('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$p['id']]) > 0) {
        fail(409, 'has_orders', '"' . $p['name'] . '" has been ordered before, so it can\'t be deleted. Hide it from the shop instead.');
    }
    q('DELETE FROM products WHERE id = ?', [$p['id']]);
    product_image_delete_file($p['image']);
    log_activity('product.delete', 'product', (int) $p['id'], 'Deleted ' . $p['name']);
}

/** Hide, show or delete several products at once. */
function products_bulk(array $b): array
{
    $action = $b['action'] ?? '';
    if (!in_array($action, ['hide', 'show', 'delete'], true)) {
        fail(422, 'invalid', 'Choose hide, show or delete.');
    }
    $ids = $b['ids'] ?? null;
    if (!is_array($ids) || !$ids || count($ids) > 1000) {
        fail(422, 'invalid', 'Select at least one product.');
    }
    $done = 0;
    $skipped = [];
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        $p = one('SELECT * FROM products WHERE id = ?', [$id]);
        if (!$p) {
            continue;
        }
        if ($action === 'delete') {
            try {
                product_delete($p);
                $done++;
            } catch (ApiError $e) {
                $skipped[] = $p['name'];
            }
        } else {
            q('UPDATE products SET active = ?, updated_at = ? WHERE id = ?', [$action === 'show' ? 1 : 0, now(), $id]);
            $done++;
        }
    }
    if ($action !== 'delete') {
        log_activity('product.bulk', 'product', null, ($action === 'show' ? 'Showed ' : 'Hid ') . "$done product(s)");
    }
    return ['done' => $done, 'skipped' => $skipped];
}
