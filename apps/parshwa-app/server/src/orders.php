<?php
declare(strict_types=1);

const ORDER_STATUSES = ['placed', 'confirmed', 'packed', 'out_for_delivery', 'delivered', 'cancelled'];
const ORDER_FLOW = [
    'placed' => ['confirmed', 'cancelled'],
    'confirmed' => ['packed', 'cancelled'],
    'packed' => ['out_for_delivery', 'cancelled'],
    'out_for_delivery' => ['delivered', 'cancelled'],
    'delivered' => [],
    'cancelled' => [],
];
const CUSTOMER_CAN_CANCEL = ['placed', 'confirmed'];
const PAYMENT_METHODS = ['cod', 'upi_on_delivery', 'upi_online'];

function status_label(string $s): string
{
    return [
        'placed' => 'Order placed',
        'confirmed' => 'Confirmed',
        'packed' => 'Packed',
        'out_for_delivery' => 'Out for delivery',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
    ][$s] ?? $s;
}

/**
 * Places an order. Prices, charges and stock are always taken from the database,
 * never from what the app sends.
 */
function order_create(array $customer, array $in): array
{
    $s = settings();
    if (!$s['accepting_orders']) {
        fail(409, 'closed', $s['store_message'] ?: 'We are not taking orders right now. Please try again later.');
    }

    // ----- items
    $items = $in['items'] ?? null;
    if (!is_array($items) || !$items) {
        fail(422, 'invalid', 'Your cart is empty.');
    }
    if (count($items) > 100) {
        fail(422, 'invalid', 'Too many different items in one order.');
    }
    $wanted = [];
    foreach ($items as $it) {
        $pid = is_array($it) ? input_int($it, 'product_id', 1, PHP_INT_MAX, true, 'product') : 0;
        $qty = input_int($it, 'qty', 1, 99, true, 'quantity');
        $wanted[$pid] = min(99, ($wanted[$pid] ?? 0) + $qty);
    }

    // ----- address
    $addressId = input_int($in, 'address_id', 1, PHP_INT_MAX, true, 'delivery address');
    $addr = one('SELECT * FROM addresses WHERE id = ? AND customer_id = ? AND deleted = 0', [$addressId, $customer['id']]);
    if (!$addr) {
        fail(422, 'invalid', 'Please choose a delivery address.', ['field' => 'address_id']);
    }

    // ----- slot
    $slotId = input_str($in, 'slot', 20, true, 'delivery time');
    $slot = null;
    foreach (delivery_slots() as $sl) {
        if ($sl['id'] === $slotId) {
            $slot = $sl;
        }
    }
    if (!$slot) {
        fail(422, 'slot_gone', 'That delivery time is no longer available. Please choose another.', ['field' => 'slot']);
    }
    if (!$slot['available']) {
        fail(422, 'slot_full', 'That delivery time is fully booked. Please choose another.', ['field' => 'slot']);
    }

    // ----- payment and tip
    $method = input_str($in, 'payment_method', 30, true, 'payment method');
    $allowed = array_column(public_settings()['payment_methods'], 'id');
    if (!in_array($method, $allowed, true)) {
        fail(422, 'invalid', 'Please choose a payment method.', ['field' => 'payment_method']);
    }
    $tip = (int) (input_int($in, 'tip', 0, 1000, false) ?? 0);
    if ($tip !== 0 && !in_array($tip, $s['tips'], true)) {
        fail(422, 'invalid', 'Please choose one of the tip amounts.', ['field' => 'tip']);
    }
    $note = (string) input_str($in, 'note', 200, false);
    $name = input_str($in, 'contact_name', 100, false);
    $pin = (string) ($addr['pincode'] ?? '') ?: pin_in_text((string) $addr['line']);
    $area = area_for_pin($pin);
    $couponCode = coupon_code_clean((string) input_str($in, 'coupon', 40, false));

    return tx(function () use ($customer, $wanted, $addr, $slot, $method, $tip, $note, $name, $s, $area, $pin, $couponCode) {
        $ids = array_keys($wanted);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $products = [];
        foreach (all("SELECT p.* FROM products p JOIN categories c ON c.id = p.category_id
                      WHERE p.id IN ($marks) AND p.active = 1 AND c.active = 1", $ids) as $p) {
            $products[(int) $p['id']] = $p;
        }
        $missing = array_diff($ids, array_keys($products));
        if ($missing) {
            fail(409, 'unavailable', 'Some items in your cart are no longer sold. Please remove them.', ['product_ids' => array_values($missing)]);
        }

        // Take stock atomically; any shortfall rolls back the whole order.
        $short = [];
        foreach ($wanted as $pid => $qty) {
            $st = q('UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?', [$qty, $pid, $qty]);
            if ($st->rowCount() !== 1) {
                $short[] = ['product_id' => $pid, 'name' => $products[$pid]['name'], 'available' => (int) scalar('SELECT stock FROM products WHERE id = ?', [$pid])];
            }
        }
        if ($short) {
            $names = implode(', ', array_map(fn($x) => $x['name'] . ($x['available'] > 0 ? " (only {$x['available']} left)" : ' (out of stock)'), $short));
            fail(409, 'out_of_stock', "Not enough stock: $names.", ['items' => $short]);
        }

        $itemsPaise = 0;
        $mrpPaise = 0;
        foreach ($wanted as $pid => $qty) {
            $itemsPaise += (int) $products[$pid]['price_paise'] * $qty;
            $mrpPaise += (int) $products[$pid]['mrp_paise'] * $qty;
        }
        $minOrder = $area && $area['min_order_paise'] !== null ? (int) $area['min_order_paise'] : paise($s['min_order']);
        if ($itemsPaise < $minOrder) {
            fail(422, 'min_order', 'The minimum order' . ($area ? ' for ' . $area['name'] : '') . ' is ₹' . rupees($minOrder) . '.');
        }
        $bill = compute_bill($itemsPaise, $mrpPaise, $tip * 100, $area);
        $coupon = null;
        $discount = 0;
        if ($couponCode !== '') {
            [$coupon, $discount] = coupon_apply($couponCode, $customer, $itemsPaise, $bill['delivery']);
        }

        if ($name !== null && $name !== ($customer['name'] ?? '')) {
            q('UPDATE customers SET name = ? WHERE id = ?', [$name, $customer['id']]);
        }
        $ts = now();
        $orderId = insert('orders', [
            'customer_id' => $customer['id'],
            'status' => 'placed',
            'payment_method' => $method,
            'payment_status' => 'pending',
            'contact_name' => (string) ($name ?? $customer['name'] ?? ''),
            'contact_phone' => $customer['phone'],
            'address_label' => $addr['label'],
            'address_line' => $addr['line'],
            'address_lat' => $addr['lat'] ?? null,
            'address_lng' => $addr['lng'] ?? null,
            'address_pin' => (string) ($pin ?? ''),
            'slot_date' => $slot['date'],
            'slot_start' => $slot['start'],
            'slot_end' => $slot['end'],
            'note' => $note,
            'items_paise' => $bill['items'],
            'mrp_paise' => $bill['mrp'],
            'delivery_paise' => $bill['delivery'],
            'handling_paise' => $bill['handling'],
            'small_cart_paise' => $bill['small_cart'],
            'tip_paise' => $bill['tip'],
            'total_paise' => $bill['total'] - $discount,
            'coupon_code' => $coupon ? $coupon['code'] : '',
            'coupon_kind' => $coupon ? $coupon['kind'] : '',
            'discount_paise' => $discount,
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);
        q('UPDATE orders SET number = ? WHERE id = ?', ['PTC' . (10000 + $orderId), $orderId]);
        foreach ($wanted as $pid => $qty) {
            $p = $products[$pid];
            insert('order_items', [
                'order_id' => $orderId,
                'product_id' => $pid,
                'sku' => $p['sku'],
                'name' => $p['name'],
                'size' => $p['size'],
                'emoji' => $p['emoji'],
                'price_paise' => $p['price_paise'],
                'mrp_paise' => $p['mrp_paise'],
                'qty' => $qty,
            ]);
        }
        insert('order_events', ['order_id' => $orderId, 'status' => 'placed', 'actor' => 'customer', 'created_at' => $ts]);
        $number = 'PTC' . (10000 + $orderId);
        foreach ($wanted as $pid => $qty) {
            stock_move($pid, -$qty, 'sale', '', $number);
        }
        return order_load($orderId);
    });
}

function order_load(int $id): array
{
    $o = one('SELECT * FROM orders WHERE id = ?', [$id]);
    if (!$o) {
        fail(404, 'not_found', 'Order not found.');
    }
    return $o;
}

function order_out(array $o, bool $admin = false): array
{
    $items = all('SELECT oi.*, p.image AS product_image, r.stars AS my_stars FROM order_items oi
                  LEFT JOIN products p ON p.id = oi.product_id
                  LEFT JOIN product_ratings r ON r.product_id = oi.product_id AND r.customer_id = ?
                  WHERE oi.order_id = ? ORDER BY oi.id', [$o['customer_id'], $o['id']]);
    $events = all('SELECT status, note, actor, created_at FROM order_events WHERE order_id = ? ORDER BY id', [$o['id']]);
    $out = [
        'id' => (int) $o['id'],
        'number' => $o['number'],
        'status' => $o['status'],
        'status_label' => status_label($o['status']),
        'can_cancel' => in_array($o['status'], CUSTOMER_CAN_CANCEL, true),
        'payment_method' => $o['payment_method'],
        'payment_label' => payment_label($o['payment_method']),
        'payment_status' => $o['payment_status'],
        'payment_ref' => (string) ($o['payment_ref'] ?? ''),
        'address' => [
            'label' => $o['address_label'], 'line' => $o['address_line'],
            'lat' => isset($o['address_lat']) ? (float) $o['address_lat'] : null,
            'lng' => isset($o['address_lng']) ? (float) $o['address_lng'] : null,
        ],
        'slot' => [
            'date' => $o['slot_date'], 'start' => (int) $o['slot_start'], 'end' => (int) $o['slot_end'],
            'label' => slot_label($o['slot_date'], (int) $o['slot_start'], (int) $o['slot_end']),
        ],
        'note' => $o['note'],
        'delivery_partner' => $o['delivery_partner'],
        'cancel_reason' => $o['cancel_reason'],
        'bill' => [
            'items' => rupees((int) $o['items_paise']),
            'mrp' => rupees((int) $o['mrp_paise']),
            'delivery' => rupees((int) $o['delivery_paise']),
            'handling' => rupees((int) $o['handling_paise']),
            'small_cart' => rupees((int) $o['small_cart_paise']),
            'tip' => rupees((int) $o['tip_paise']),
            'discount' => rupees((int) ($o['discount_paise'] ?? 0)),
            'coupon' => (string) ($o['coupon_code'] ?? ''),
            'coupon_kind' => (string) ($o['coupon_kind'] ?? ''),
            'total' => rupees((int) $o['total_paise']),
        ],
        'items' => array_map(fn($i) => [
            'line_id' => (int) $i['id'],
            'product_id' => (int) $i['product_id'],
            'sku' => $i['sku'],
            'name' => $i['name'],
            'size' => $i['size'],
            'emoji' => $i['emoji'],
            'image_url' => image_url($i['product_image'] ?? null),
            'my_rating' => isset($i['my_stars']) ? (int) $i['my_stars'] : null,
            'price' => rupees((int) $i['price_paise']),
            'mrp' => rupees((int) $i['mrp_paise']),
            'qty' => (int) $i['qty'],
        ], $items),
        'item_count' => array_sum(array_map(fn($i) => (int) $i['qty'], $items)),
        'events' => array_map(fn($e) => ['status' => $e['status'], 'label' => status_label($e['status']), 'note' => $e['note'], 'at' => $e['created_at']] + ($admin ? ['actor' => $e['actor']] : []), $events),
        'created_at' => $o['created_at'],
    ];
    $rets = all('SELECT * FROM returns WHERE order_id = ? ORDER BY id', [$o['id']]);
    $out['returns'] = array_map(fn($r) => return_out($r), $rets);
    $until = return_until($o);
    $out['return_until'] = $until && $until >= now() ? $until : null;
    $out['can_return'] = $out['return_until'] !== null && !array_filter($rets, fn($r) => in_array($r['status'], ['requested', 'approved'], true))
        && array_sum(array_map(fn($l) => $l['returnable'], returnable_lines($o))) > 0;
    $doorBack = door_return_paise((int) $o['id']);
    $out['to_collect'] = rupees(max(0, (int) $o['total_paise'] - $doorBack));
    if ($admin) {
        $out['customer'] = ['id' => (int) $o['customer_id'], 'name' => $o['contact_name'], 'phone' => $o['contact_phone']];
        $out['admin_note'] = $o['admin_note'];
        $out['next_statuses'] = ORDER_FLOW[$o['status']];
        $out['partner_id'] = isset($o['partner_id']) ? (int) $o['partner_id'] : null;
        $out['collected_method'] = (string) ($o['collected_method'] ?? '');
        $out['cash_settled'] = (bool) ($o['cash_settled'] ?? 0);
        $out['updated_at'] = $o['updated_at'];
    }
    return $out;
}

/** Moves an order to a new status. Cancelling puts the stock back. */
function order_set_status(array $o, string $to, string $actor, string $note = ''): array
{
    if (!in_array($to, ORDER_STATUSES, true)) {
        fail(422, 'invalid', 'Unknown status.');
    }
    $res = tx(function () use ($o, $to, $actor, $note) {
        // Re-read inside the transaction so two people can't move the same order at once.
        $fresh = order_load((int) $o['id']);
        if (!in_array($to, ORDER_FLOW[$fresh['status']], true)) {
            fail(409, 'bad_transition', 'This order is ' . strtolower(status_label($fresh['status'])) . ' and cannot be changed to ' . strtolower(status_label($to)) . '.');
        }
        $guard = q('UPDATE orders SET status = ?, updated_at = ?' . ($to === 'cancelled' ? ', cancel_reason = ?' : '') . ' WHERE id = ? AND status = ?',
            $to === 'cancelled'
                ? [$to, now(), mb_substr($note, 0, 200), $fresh['id'], $fresh['status']]
                : [$to, now(), $fresh['id'], $fresh['status']]);
        if ($guard->rowCount() !== 1) {
            fail(409, 'conflict', 'This order was just changed by someone else. Please refresh.');
        }
        if ($to === 'cancelled') {
            foreach (all('SELECT product_id, qty FROM order_items WHERE order_id = ?', [$fresh['id']]) as $i) {
                q('UPDATE products SET stock = stock + ? WHERE id = ?', [$i['qty'], $i['product_id']]);
                stock_move((int) $i['product_id'], (int) $i['qty'], 'cancel', '', (string) $fresh['number']);
            }
        }
        if ($to === 'delivered' && $fresh['payment_status'] !== 'paid') {
            // Delivery is the moment cash/UPI is collected.
            q("UPDATE orders SET payment_status = 'paid' WHERE id = ?", [$fresh['id']]);
        }
        insert('order_events', ['order_id' => $fresh['id'], 'status' => $to, 'note' => mb_substr($note, 0, 200), 'actor' => mb_substr($actor, 0, 60), 'created_at' => now()]);
        return order_load((int) $fresh['id']);
    });
    push_order_status($res, $to, $actor);
    return $res;
}
