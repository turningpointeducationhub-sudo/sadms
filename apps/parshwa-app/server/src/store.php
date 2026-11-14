<?php
declare(strict_types=1);

// ---------------------------------------------------------------- settings

/** Every setting the admin can change, with its default and how to validate it. */
function settings_spec(): array
{
    return [
        'company_name' => ['default' => 'Parshwa Trading Company', 'type' => 'str', 'max' => 100, 'label' => 'Company name'],
        'tagline' => ['default' => 'Daily essentials delivered to your home', 'type' => 'str', 'max' => 150, 'label' => 'Tagline'],
        'support_phone' => ['default' => '', 'type' => 'str', 'max' => 20, 'label' => 'Support phone'],
        'company_address' => ['default' => '', 'type' => 'str', 'max' => 250, 'label' => 'Company address (on invoices)'],
        'company_gstin' => ['default' => '', 'type' => 'str', 'max' => 15, 'label' => 'GSTIN (on invoices)'],
        'invoice_note' => ['default' => 'Thank you for shopping with us!', 'type' => 'str', 'max' => 200, 'label' => 'Invoice footer note'],
        'accepting_orders' => ['default' => true, 'type' => 'bool', 'label' => 'Accepting orders'],
        'store_message' => ['default' => '', 'type' => 'str', 'max' => 200, 'label' => 'Message for customers'],
        'free_delivery_at' => ['default' => 199, 'type' => 'money', 'max' => 100000, 'label' => 'Free delivery from'],
        'delivery_fee' => ['default' => 30, 'type' => 'money', 'max' => 10000, 'label' => 'Delivery charge'],
        'handling_fee' => ['default' => 4, 'type' => 'money', 'max' => 10000, 'label' => 'Handling charge'],
        'small_cart_below' => ['default' => 99, 'type' => 'money', 'max' => 100000, 'label' => 'Small cart limit'],
        'small_cart_fee' => ['default' => 20, 'type' => 'money', 'max' => 10000, 'label' => 'Small cart charge'],
        'min_order' => ['default' => 0, 'type' => 'money', 'max' => 100000, 'label' => 'Minimum order'],
        'tips' => ['default' => [20, 30, 50], 'type' => 'tips', 'label' => 'Tip amounts'],
        'open_hour' => ['default' => 8, 'type' => 'int', 'min' => 0, 'max' => 23, 'label' => 'First delivery hour'],
        'close_hour' => ['default' => 22, 'type' => 'int', 'min' => 1, 'max' => 24, 'label' => 'Last delivery hour'],
        'slot_hours' => ['default' => 2, 'type' => 'int', 'min' => 1, 'max' => 12, 'label' => 'Slot length (hours)'],
        'notice_hours' => ['default' => 1, 'type' => 'int', 'min' => 0, 'max' => 48, 'label' => 'Notice needed (hours)'],
        'days_ahead' => ['default' => 3, 'type' => 'int', 'min' => 1, 'max' => 14, 'label' => 'Days customers can book ahead'],
        'slot_capacity' => ['default' => 20, 'type' => 'int', 'min' => 1, 'max' => 10000, 'label' => 'Orders per slot'],
        'cod_enabled' => ['default' => true, 'type' => 'bool', 'label' => 'Pay on delivery (cash or UPI QR at the door)'],
        'areas_enabled' => ['default' => false, 'type' => 'bool', 'label' => 'Deliver only to my delivery areas'],
        'upi_on_delivery_enabled' => ['default' => true, 'type' => 'bool', 'label' => 'UPI on delivery'],
        'upi_online_enabled' => ['default' => false, 'type' => 'bool', 'label' => 'Pay online with UPI (QR)'],
        'upi_id' => ['default' => '', 'type' => 'upi', 'max' => 100, 'label' => 'Company UPI ID'],
        'upi_name' => ['default' => '', 'type' => 'str', 'max' => 60, 'label' => 'Name shown in UPI apps'],
        'support_email' => ['default' => '', 'type' => 'str', 'max' => 120, 'label' => 'Support email (shown in the app and policies)'],
        'review_phone' => ['default' => '', 'type' => 'str', 'max' => 10, 'label' => 'App review test phone number'],
        'review_code' => ['default' => '', 'type' => 'str', 'max' => 6, 'label' => 'App review test login code'],
        'shop_location' => ['default' => '', 'type' => 'latlng', 'max' => 40, 'label' => 'Shop location (where the van starts)'],
        'returns_enabled' => ['default' => true, 'type' => 'bool', 'label' => 'Customers can ask for returns in the app'],
        'return_days' => ['default' => 2, 'type' => 'int', 'min' => 1, 'max' => 30, 'label' => 'Return window (days after delivery)'],
    ];
}

function settings(bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) {
        return $cache;
    }
    $out = [];
    foreach (settings_spec() as $k => $spec) {
        $out[$k] = $spec['default'];
    }
    foreach (all('SELECT skey, svalue FROM settings') as $row) {
        if (array_key_exists($row['skey'], $out)) {
            $out[$row['skey']] = json_decode($row['svalue'], true);
        }
    }
    return $cache = $out;
}

function settings_save(array $input): array
{
    $spec = settings_spec();
    $clean = [];
    foreach ($input as $k => $v) {
        if (!isset($spec[$k])) {
            continue;
        }
        $s = $spec[$k];
        switch ($s['type']) {
            case 'str':
                $clean[$k] = (string) input_str($input, $k, $s['max'], false, $s['label']);
                break;
            case 'bool':
                $clean[$k] = (bool) input_bool($input, $k);
                break;
            case 'upi':
                $upi = strtolower((string) input_str($input, $k, $s['max'], false, $s['label']));
                if ($upi !== '' && !preg_match('/^[a-z0-9._-]{2,256}@[a-z][a-z0-9.]{1,63}$/', $upi)) {
                    fail(422, 'invalid', 'Enter a UPI ID like yourname@okicici.', ['field' => $k]);
                }
                $clean[$k] = $upi;
                break;
            case 'latlng':
                $ll = preg_replace('/\s+/', '', (string) input_str($input, $k, $s['max'], false, $s['label']));
                if ($ll !== '' && (!preg_match('/^(-?\d{1,2}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)$/', $ll, $m) || abs((float) $m[1]) > 90 || abs((float) $m[2]) > 180)) {
                    fail(422, 'invalid', 'Shop location must look like 18.5204, 73.8567 (latitude, longitude).', ['field' => $k]);
                }
                $clean[$k] = $ll === '' ? '' : sprintf('%.6f,%.6f', (float) $m[1], (float) $m[2]);
                break;
            case 'money':
                $clean[$k] = rupees(paise(input_num($input, $k, 0, $s['max'], true, $s['label'])));
                break;
            case 'int':
                $clean[$k] = input_int($input, $k, $s['min'], $s['max'], true, $s['label']);
                break;
            case 'tips':
                if (!is_array($v) || count($v) > 5) {
                    fail(422, 'invalid', 'Tip amounts must be a list of up to 5 amounts.', ['field' => $k]);
                }
                $tips = [];
                foreach ($v as $t) {
                    if (!is_numeric($t) || $t <= 0 || $t > 1000) {
                        fail(422, 'invalid', 'Each tip must be between 1 and 1000.', ['field' => $k]);
                    }
                    $tips[] = (int) $t;
                }
                sort($tips);
                $clean[$k] = array_values(array_unique($tips));
                break;
        }
    }
    $merged = array_merge(settings(true), $clean);
    if ($merged['upi_online_enabled'] && $merged['upi_id'] === '') {
        fail(422, 'invalid', 'Enter the company UPI ID to turn on online UPI payment.', ['field' => 'upi_id']);
    }
    if ($merged['support_email'] !== '' && !filter_var($merged['support_email'], FILTER_VALIDATE_EMAIL)) {
        fail(422, 'invalid', 'Enter a valid support email.', ['field' => 'support_email']);
    }
    if (($merged['review_phone'] !== '' || $merged['review_code'] !== '')
        && (!preg_match('/^[6-9]\d{9}$/', $merged['review_phone']) || !preg_match('/^\d{6}$/', $merged['review_code']))) {
        fail(422, 'invalid', 'The review login needs a 10-digit phone number and a 6-digit code (or leave both empty).', ['field' => 'review_phone']);
    }
    if ($merged['close_hour'] - $merged['open_hour'] < $merged['slot_hours']) {
        fail(422, 'invalid', 'Delivery hours must be at least one slot long.', ['field' => 'close_hour']);
    }
    log_activity('settings.update', 'settings', null, 'Changed ' . implode(', ', array_map(fn($k) => settings_spec()[$k]['label'], array_keys($clean))));
    tx(function () use ($clean) {
        foreach ($clean as $k => $v) {
            $json = json_encode($v, JSON_UNESCAPED_UNICODE);
            if (scalar('SELECT COUNT(*) FROM settings WHERE skey = ?', [$k])) {
                q('UPDATE settings SET svalue = ? WHERE skey = ?', [$json, $k]);
            } else {
                q('INSERT INTO settings (skey, svalue) VALUES (?, ?)', [$k, $json]);
            }
        }
    });
    return settings(true);
}

/** The settings customers are allowed to see. */
function public_settings(): array
{
    $s = settings();
    $methods = [];
    if ($s['upi_online_enabled'] && $s['upi_id'] !== '') {
        $methods[] = ['id' => 'upi_online', 'title' => 'Pay now with UPI', 'note' => 'Scan the QR code or open any UPI app after placing the order'];
    }
    // One clear pay-at-the-door option: the delivery partner takes cash or shows a UPI QR.
    if ($s['cod_enabled'] || $s['upi_on_delivery_enabled']) {
        $methods[] = ['id' => 'cod', 'title' => 'Pay on delivery', 'note' => 'Cash or UPI (scan QR) when your order arrives'];
    }
    return [
        'company_name' => $s['company_name'],
        'tagline' => $s['tagline'],
        'support_phone' => $s['support_phone'],
        'accepting_orders' => $s['accepting_orders'],
        'store_message' => $s['store_message'],
        'free_delivery_at' => $s['free_delivery_at'],
        'delivery_fee' => $s['delivery_fee'],
        'handling_fee' => $s['handling_fee'],
        'small_cart_below' => $s['small_cart_below'],
        'small_cart_fee' => $s['small_cart_fee'],
        'min_order' => $s['min_order'],
        'tips' => $s['tips'],
        'open_hour' => $s['open_hour'],
        'close_hour' => $s['close_hour'],
        'payment_methods' => $methods,
        'areas' => public_areas(),
        'upi_id' => $s['upi_online_enabled'] ? $s['upi_id'] : '',
        'upi_name' => $s['upi_online_enabled'] ? ($s['upi_name'] ?: $s['company_name']) : '',
        'support_email' => $s['support_email'],
        'company_address' => $s['company_address'],
        'company_gstin' => $s['company_gstin'],
        'returns_enabled' => $s['returns_enabled'],
        'return_days' => $s['return_days'],
        'return_reasons' => RETURN_REASONS,
    ];
}

function payment_label(string $id): string
{
    return ['cod' => 'Pay on delivery', 'upi_on_delivery' => 'UPI on delivery', 'upi_online' => 'UPI (paid online)'][$id] ?? $id;
}

// ---------------------------------------------------------------- charges

/** All amounts in paise. $area: a delivery area whose own delivery charge replaces the normal one. */
function compute_bill(int $itemsPaise, int $mrpPaise, int $tipPaise, ?array $area = null): array
{
    $s = settings();
    $empty = $itemsPaise === 0;
    $fee = $area && $area['delivery_fee_paise'] !== null ? (int) $area['delivery_fee_paise'] : paise($s['delivery_fee']);
    $delivery = ($empty || $itemsPaise >= paise($s['free_delivery_at'])) ? 0 : $fee;
    $handling = $empty ? 0 : paise($s['handling_fee']);
    $small = (!$empty && $itemsPaise < paise($s['small_cart_below'])) ? paise($s['small_cart_fee']) : 0;
    return [
        'items' => $itemsPaise,
        'mrp' => $mrpPaise,
        'delivery' => $delivery,
        'handling' => $handling,
        'small_cart' => $small,
        'tip' => $tipPaise,
        'total' => $itemsPaise + $delivery + $handling + $small + $tipPaise,
    ];
}

// ---------------------------------------------------------------- delivery slots

function hour_label(int $h): string
{
    $h12 = $h % 12 ?: 12;
    return $h12 . ($h < 12 || $h === 24 ? ' AM' : ' PM');
}

function day_label(string $date): string
{
    $today = date('Y-m-d');
    if ($date === $today) {
        return 'Today';
    }
    $pretty = date('D, j M', strtotime($date));
    return $date === date('Y-m-d', strtotime('+1 day')) ? 'Tomorrow, ' . $pretty : $pretty;
}

function slot_label(string $date, int $start, int $end): string
{
    return day_label($date) . ', ' . hour_label($start) . ' – ' . hour_label($end);
}

function delivery_slots(): array
{
    $s = settings();
    $now = time();
    $from = date('Y-m-d');
    $to = date('Y-m-d', strtotime('+' . ($s['days_ahead'] - 1) . ' days'));
    $booked = [];
    foreach (all("SELECT slot_date, slot_start, COUNT(*) AS n FROM orders WHERE status <> 'cancelled' AND slot_date BETWEEN ? AND ? GROUP BY slot_date, slot_start", [$from, $to]) as $r) {
        $booked[$r['slot_date'] . '@' . $r['slot_start']] = (int) $r['n'];
    }
    $out = [];
    for ($i = 0; $i < $s['days_ahead']; $i++) {
        $date = date('Y-m-d', strtotime("+$i days"));
        for ($h = $s['open_hour']; $h + $s['slot_hours'] <= $s['close_hour']; $h += $s['slot_hours']) {
            $startTs = strtotime("$date $h:00:00");
            if ($startTs - $now < $s['notice_hours'] * 3600) {
                continue;
            }
            $id = "$date@$h";
            $out[] = [
                'id' => $id,
                'date' => $date,
                'start' => $h,
                'end' => $h + $s['slot_hours'],
                'day' => day_label($date),
                'time' => hour_label($h) . ' – ' . hour_label($h + $s['slot_hours']),
                'available' => ($booked[$id] ?? 0) < $s['slot_capacity'],
            ];
        }
    }
    return $out;
}

// ---------------------------------------------------------------- catalogue

function image_url(?string $file): ?string
{
    return $file ? rtrim((string) cfg('uploads_url', '/uploads/products'), '/') . '/' . $file : null;
}

function product_out(array $p, bool $admin = false): array
{
    $out = [
        'id' => (int) $p['id'],
        'sku' => $p['sku'],
        'category_id' => (int) $p['category_id'],
        'name' => $p['name'],
        'brand' => $p['brand'],
        'size' => $p['size'],
        'price' => rupees((int) $p['price_paise']),
        'mrp' => rupees((int) $p['mrp_paise']),
        'emoji' => $p['emoji'],
        'image_url' => image_url($p['image']),
        'in_stock' => (int) $p['stock'] > 0,
        'max_qty' => max(0, min(99, (int) $p['stock'])),
        'stock_left' => max(0, (int) $p['stock']),
        'note' => (string) ($p['note'] ?? ''),
        'rating' => (int) ($p['rating_count'] ?? 0) > 0 ? round((int) $p['rating_sum'] / (int) $p['rating_count'], 1) : null,
        'rating_count' => (int) ($p['rating_count'] ?? 0),
    ];
    if ($admin) {
        $out['stock'] = (int) $p['stock'];
        $out['active'] = (bool) $p['active'];
        $out['sort_order'] = (int) $p['sort_order'];
        $out['updated_at'] = $p['updated_at'];
        $out['hsn'] = (string) ($p['hsn'] ?? '');
        $out['gst_rate'] = (float) ($p['gst_rate'] ?? 0);
        if (array_key_exists('order_lines', $p)) {
            $out['can_delete'] = (int) $p['order_lines'] === 0;
        }
    }
    return $out;
}

function category_out(array $c, bool $admin = false): array
{
    $out = [
        'id' => (int) $c['id'],
        'name' => $c['name'],
        'emoji' => $c['emoji'],
        'tint' => $c['tint'],
        'image_url' => image_url($c['image'] ?? null),
    ];
    if ($admin) {
        $out['sort_order'] = (int) $c['sort_order'];
        $out['active'] = (bool) $c['active'];
        $out['product_count'] = (int) ($c['product_count'] ?? 0);
    }
    return $out;
}

function catalog(): array
{
    $cats = all('SELECT * FROM categories WHERE active = 1 ORDER BY sort_order, name');
    $products = all('SELECT p.* FROM products p JOIN categories c ON c.id = p.category_id
                     WHERE p.active = 1 AND c.active = 1 ORDER BY p.sort_order, p.name');
    return [
        'categories' => array_map('category_out', $cats),
        'products' => array_map('product_out', $products),
        'banners' => public_banners(),
        'offers' => public_offers(),
    ];
}
