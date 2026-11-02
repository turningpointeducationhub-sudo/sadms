<?php
// Phase 4: coupons & offers, home banners.

declare(strict_types=1);

const COUPON_KINDS = ['percent' => 'Percent off', 'flat' => 'Flat ₹ off', 'free_delivery' => 'Free delivery'];
const BANNER_LINKS = ['none', 'category', 'product', 'search', 'offers'];

// ---------------------------------------------------------------- coupons

function coupon_code_clean(string $code): string
{
    return strtoupper(preg_replace('/\s+/', '', $code));
}

/** One line a customer understands: "20% off up to ₹100 on orders above ₹299". */
function coupon_text(array $c): string
{
    $v = (int) $c['value'];
    $t = match ($c['kind']) {
        'percent' => "$v% off" . ((int) $c['max_discount_paise'] > 0 ? ' up to ₹' . rupees((int) $c['max_discount_paise']) : ''),
        'flat' => '₹' . rupees($v) . ' off',
        default => 'Free delivery',
    };
    if ((int) $c['min_order_paise'] > 0) {
        $t .= ' on orders above ₹' . rupees((int) $c['min_order_paise']);
    }
    if ((int) $c['first_order_only']) {
        $t .= ' · first order only';
    }
    return $t;
}

function coupon_used(string $code, ?int $customerId = null): int
{
    $sql = "SELECT COUNT(*) FROM orders WHERE coupon_code = ? AND status <> 'cancelled'";
    $p = [$code];
    if ($customerId !== null) {
        $sql .= ' AND customer_id = ?';
        $p[] = $customerId;
    }
    return (int) scalar($sql, $p);
}

function coupon_out(array $c, bool $admin = false): array
{
    $out = [
        'code' => $c['code'],
        'title' => $c['title'] !== '' ? $c['title'] : coupon_text($c),
        'text' => coupon_text($c),
        'kind' => $c['kind'],
        'value' => $c['kind'] === 'flat' ? rupees((int) $c['value']) : (int) $c['value'],
        'max_discount' => rupees((int) $c['max_discount_paise']),
        'min_order' => rupees((int) $c['min_order_paise']),
        'ends_on' => $c['ends_on'] ?: null,
        'first_order_only' => (bool) $c['first_order_only'],
    ];
    if ($admin) {
        $out += [
            'id' => (int) $c['id'],
            'raw_title' => $c['title'],
            'starts_on' => $c['starts_on'] ?: null,
            'usage_limit' => (int) $c['usage_limit'],
            'per_customer' => (int) $c['per_customer'],
            'show_in_app' => (bool) $c['show_in_app'],
            'active' => (bool) $c['active'],
            'used' => (int) ($c['used'] ?? 0),
            'discount_given' => rupees((int) ($c['given'] ?? 0)),
            'state' => coupon_state($c),
        ];
    }
    return $out;
}

function coupon_state(array $c): string
{
    $today = date('Y-m-d');
    if (!(int) $c['active']) {
        return 'off';
    }
    if ($c['ends_on'] !== '' && $c['ends_on'] < $today) {
        return 'expired';
    }
    if ($c['starts_on'] !== '' && $c['starts_on'] > $today) {
        return 'scheduled';
    }
    if ((int) $c['usage_limit'] > 0 && (int) ($c['used'] ?? 0) >= (int) $c['usage_limit']) {
        return 'used_up';
    }
    return 'live';
}

/** Coupons customers can see at checkout. */
function public_offers(): array
{
    $today = date('Y-m-d');
    $rows = all("SELECT * FROM coupons WHERE active = 1 AND show_in_app = 1
                 AND (starts_on = '' OR starts_on <= ?) AND (ends_on = '' OR ends_on >= ?) ORDER BY id DESC", [$today, $today]);
    $out = [];
    foreach ($rows as $c) {
        if ((int) $c['usage_limit'] > 0 && coupon_used($c['code']) >= (int) $c['usage_limit']) {
            continue;
        }
        $out[] = coupon_out($c);
    }
    return $out;
}

/**
 * Check a coupon for this customer and cart. Returns [coupon row, discount paise].
 * $itemsPaise is the item total at our prices; $deliveryPaise the delivery charge before the coupon.
 */
function coupon_apply(string $code, array $customer, int $itemsPaise, int $deliveryPaise): array
{
    $code = coupon_code_clean($code);
    $bad = fn(string $msg) => fail(422, 'coupon', $msg, ['field' => 'coupon']);
    $c = $code === '' ? null : one('SELECT * FROM coupons WHERE code = ?', [$code]);
    if (!$c || !(int) $c['active']) {
        $bad('This coupon code is not valid.');
    }
    $today = date('Y-m-d');
    if ($c['starts_on'] !== '' && $c['starts_on'] > $today) {
        $bad('This offer starts on ' . date('j M', strtotime($c['starts_on'])) . '.');
    }
    if ($c['ends_on'] !== '' && $c['ends_on'] < $today) {
        $bad('This coupon has expired.');
    }
    if ((int) $c['usage_limit'] > 0 && coupon_used($code) >= (int) $c['usage_limit']) {
        $bad('This coupon has been fully used.');
    }
    if ((int) $c['per_customer'] > 0 && coupon_used($code, (int) $customer['id']) >= (int) $c['per_customer']) {
        $bad((int) $c['per_customer'] === 1 ? 'You have already used this coupon.' : 'You have used this coupon the most times allowed.');
    }
    if ((int) $c['first_order_only'] && (int) scalar("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND status <> 'cancelled'", [$customer['id']]) > 0) {
        $bad('This coupon is only for your first order.');
    }
    if ($itemsPaise < (int) $c['min_order_paise']) {
        $bad('Add items worth ₹' . rupees((int) $c['min_order_paise'] - $itemsPaise) . ' more to use this coupon.');
    }
    $discount = match ($c['kind']) {
        'percent' => (int) floor($itemsPaise * (int) $c['value'] / 100),
        'flat' => (int) $c['value'],
        default => $deliveryPaise,
    };
    if ($c['kind'] === 'percent' && (int) $c['max_discount_paise'] > 0) {
        $discount = min($discount, (int) $c['max_discount_paise']);
    }
    if ($c['kind'] !== 'free_delivery') {
        $discount = min($discount, $itemsPaise);
    }
    if ($discount <= 0) {
        $bad($c['kind'] === 'free_delivery' ? 'Delivery is already free on this order.' : 'This coupon gives no discount on this order.');
    }
    return [$c, $discount];
}

/** Item part of an order's coupon discount (free delivery does not lower the goods value). */
function goods_discount(array $o): int
{
    return ($o['coupon_kind'] ?? '') === 'free_delivery' ? 0 : (int) ($o['discount_paise'] ?? 0);
}

function coupon_save(?int $id, array $b): array
{
    $data = [];
    $old = $id ? one('SELECT * FROM coupons WHERE id = ?', [$id]) : null;
    if ($id && !$old) {
        fail(404, 'not_found', 'Coupon not found.');
    }
    if (!$id || array_key_exists('code', $b)) {
        $code = coupon_code_clean((string) input_str($b, 'code', 40, true, 'code'));
        if (!preg_match('/^[A-Z0-9_-]{3,20}$/', $code)) {
            fail(422, 'invalid', 'Code must be 3–20 letters or numbers, e.g. WELCOME50.', ['field' => 'code']);
        }
        if (one('SELECT id FROM coupons WHERE code = ?' . ($id ? ' AND id <> ?' : ''), $id ? [$code, $id] : [$code])) {
            fail(422, 'invalid', 'A coupon with this code already exists.', ['field' => 'code']);
        }
        if ($old && $old['code'] !== $code && coupon_used($old['code']) > 0) {
            fail(422, 'invalid', 'This coupon has been used, so its code can\'t change. Make a new coupon instead.', ['field' => 'code']);
        }
        $data['code'] = $code;
    }
    $kind = $old['kind'] ?? null;
    if (!$id || array_key_exists('kind', $b)) {
        $kind = (string) input_str($b, 'kind', 15, true, 'type');
        if (!isset(COUPON_KINDS[$kind])) {
            fail(422, 'invalid', 'Choose a coupon type.', ['field' => 'kind']);
        }
        $data['kind'] = $kind;
    }
    if (!$id || array_key_exists('value', $b) || array_key_exists('kind', $b)) {
        if ($kind === 'percent') {
            $data['value'] = input_int($b, 'value', 1, 90, true, 'percent');
        } elseif ($kind === 'flat') {
            $data['value'] = paise(input_num($b, 'value', 1, 100000, true, 'amount off'));
        } else {
            $data['value'] = 0;
        }
    }
    if (array_key_exists('title', $b)) {
        $data['title'] = (string) input_str($b, 'title', 100, false);
    }
    foreach (['max_discount' => 'max_discount_paise', 'min_order' => 'min_order_paise'] as $in => $col) {
        if (array_key_exists($in, $b)) {
            $data[$col] = paise((float) (input_num($b, $in, 0, 1000000, false) ?? 0));
        }
    }
    foreach (['starts_on', 'ends_on'] as $k) {
        if (array_key_exists($k, $b)) {
            $v = trim((string) ($b[$k] ?? ''));
            if ($v !== '' && (!($d = DateTime::createFromFormat('!Y-m-d', $v)) || $d->format('Y-m-d') !== $v)) {
                fail(422, 'invalid', 'Dates must look like 2026-11-30.', ['field' => $k]);
            }
            $data[$k] = $v;
        }
    }
    $s = $data['starts_on'] ?? ($old['starts_on'] ?? '');
    $e = $data['ends_on'] ?? ($old['ends_on'] ?? '');
    if ($s !== '' && $e !== '' && $e < $s) {
        fail(422, 'invalid', 'The end date is before the start date.', ['field' => 'ends_on']);
    }
    foreach (['usage_limit' => [0, 1000000], 'per_customer' => [0, 1000]] as $k => [$min, $max]) {
        if (array_key_exists($k, $b)) {
            $data[$k] = (int) (input_int($b, $k, $min, $max, false) ?? 0);
        }
    }
    foreach (['first_order_only', 'show_in_app', 'active'] as $k) {
        if (array_key_exists($k, $b)) {
            $data[$k] = input_bool($b, $k) ? 1 : 0;
        }
    }
    if ($id) {
        update('coupons', $id, $data);
    } else {
        $data['created_at'] = now();
        $id = insert('coupons', $data);
    }
    $c = coupon_row($id);
    log_activity($old ? 'coupon.update' : 'coupon.create', 'coupon', $id, ($old ? 'Updated' : 'Created') . " coupon {$c['code']}: " . coupon_text($c));
    return coupon_out($c, true);
}

function coupon_row(int $id): array
{
    $c = one("SELECT c.*,
                (SELECT COUNT(*) FROM orders o WHERE o.coupon_code = c.code AND o.status <> 'cancelled') AS used,
                (SELECT COALESCE(SUM(discount_paise), 0) FROM orders o WHERE o.coupon_code = c.code AND o.status <> 'cancelled') AS given
              FROM coupons c WHERE c.id = ?", [$id]);
    if (!$c) {
        fail(404, 'not_found', 'Coupon not found.');
    }
    return $c;
}

// ---------------------------------------------------------------- banners

function banner_out(array $b, bool $admin = false): array
{
    $out = [
        'id' => (int) $b['id'],
        'title' => $b['title'],
        'subtitle' => $b['subtitle'],
        'image_url' => image_url($b['image'] ?? null),
        'tint' => $b['tint'] ?: '#efeafd',
        'link_type' => $b['link_type'],
        'link_value' => $b['link_value'],
    ];
    if ($admin) {
        $today = date('Y-m-d');
        $out += [
            'starts_on' => $b['starts_on'] ?: null,
            'ends_on' => $b['ends_on'] ?: null,
            'sort_order' => (int) $b['sort_order'],
            'active' => (bool) $b['active'],
            'state' => !(int) $b['active'] ? 'off' : ($b['ends_on'] !== '' && $b['ends_on'] < $today ? 'expired' : ($b['starts_on'] !== '' && $b['starts_on'] > $today ? 'scheduled' : 'live')),
        ];
    }
    return $out;
}

function public_banners(): array
{
    $today = date('Y-m-d');
    $rows = all("SELECT * FROM banners WHERE active = 1 AND (starts_on = '' OR starts_on <= ?) AND (ends_on = '' OR ends_on >= ?)
                 ORDER BY sort_order, id DESC LIMIT 10", [$today, $today]);
    return array_values(array_filter(array_map('banner_out', $rows), fn($b) => $b['image_url'] || $b['title'] !== ''));
}

function banner_save(?int $id, array $b): array
{
    $old = $id ? one('SELECT * FROM banners WHERE id = ?', [$id]) : null;
    if ($id && !$old) {
        fail(404, 'not_found', 'Banner not found.');
    }
    $data = [];
    foreach (['title' => 80, 'subtitle' => 120] as $k => $max) {
        if (array_key_exists($k, $b)) {
            $data[$k] = (string) input_str($b, $k, $max, false);
        }
    }
    if (array_key_exists('tint', $b)) {
        $tint = (string) input_str($b, 'tint', 16, false);
        if ($tint !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $tint)) {
            fail(422, 'invalid', 'Colour must look like #efeafd.', ['field' => 'tint']);
        }
        $data['tint'] = $tint ?: '#efeafd';
    }
    if (array_key_exists('link_type', $b) || array_key_exists('link_value', $b)) {
        $type = (string) ($b['link_type'] ?? $old['link_type'] ?? 'none');
        if (!in_array($type, BANNER_LINKS, true)) {
            fail(422, 'invalid', 'Choose where the banner opens.', ['field' => 'link_type']);
        }
        $val = trim((string) ($b['link_value'] ?? ''));
        if ($type === 'category' && !one('SELECT id FROM categories WHERE id = ?', [(int) $val])) {
            fail(422, 'invalid', 'Choose a category.', ['field' => 'link_value']);
        }
        if ($type === 'product' && !one('SELECT id FROM products WHERE id = ?', [(int) $val])) {
            fail(422, 'invalid', 'Choose a product.', ['field' => 'link_value']);
        }
        if ($type === 'search' && ($val === '' || mb_strlen($val) > 60)) {
            fail(422, 'invalid', 'Enter the words to search for.', ['field' => 'link_value']);
        }
        $data['link_type'] = $type;
        $data['link_value'] = in_array($type, ['none', 'offers'], true) ? '' : (in_array($type, ['category', 'product'], true) ? (string) (int) $val : $val);
    }
    foreach (['starts_on', 'ends_on'] as $k) {
        if (array_key_exists($k, $b)) {
            $v = trim((string) ($b[$k] ?? ''));
            if ($v !== '' && (!($d = DateTime::createFromFormat('!Y-m-d', $v)) || $d->format('Y-m-d') !== $v)) {
                fail(422, 'invalid', 'Dates must look like 2026-11-30.', ['field' => $k]);
            }
            $data[$k] = $v;
        }
    }
    if (array_key_exists('sort_order', $b)) {
        $data['sort_order'] = input_int($b, 'sort_order', -1000, 1000, true, 'order');
    }
    if (array_key_exists('active', $b)) {
        $data['active'] = input_bool($b, 'active') ? 1 : 0;
    }
    if ($id) {
        update('banners', $id, $data);
    } else {
        $data['created_at'] = now();
        $id = insert('banners', $data);
    }
    $row = one('SELECT * FROM banners WHERE id = ?', [$id]);
    log_activity($old ? 'banner.update' : 'banner.create', 'banner', $id, ($old ? 'Updated' : 'Created') . ' banner ' . ($row['title'] !== '' ? '"' . $row['title'] . '"' : "#$id"));
    return banner_out($row, true);
}

function phase4_routes(): array
{
    return [
        // ------------------------------------------------ customer
        ['GET', '/offers', fn() => ['offers' => public_offers()]],
        ['POST', '/coupons/check', function () {
            $c = require_customer();
            $b = body();
            $items = is_array($b['items'] ?? null) ? $b['items'] : [];
            $itemsPaise = 0;
            foreach ($items as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $pid = (int) ($it['product_id'] ?? 0);
                $qty = max(0, min(99, (int) ($it['qty'] ?? 0)));
                $p = one('SELECT price_paise FROM products WHERE id = ? AND active = 1', [$pid]);
                $itemsPaise += $p ? (int) $p['price_paise'] * $qty : 0;
            }
            if ($itemsPaise <= 0) {
                fail(422, 'coupon', 'Your cart is empty.', ['field' => 'coupon']);
            }
            $area = null;
            $aid = (int) ($b['address_id'] ?? 0);
            if ($aid && ($addr = one('SELECT * FROM addresses WHERE id = ? AND customer_id = ? AND deleted = 0', [$aid, $c['id']]))) {
                $area = area_for_pin((string) ($addr['pincode'] ?? '') ?: pin_in_text((string) $addr['line']));
            }
            $bill = compute_bill($itemsPaise, $itemsPaise, 0, $area);
            [$coupon, $discount] = coupon_apply((string) ($b['code'] ?? ''), $c, $itemsPaise, $bill['delivery']);
            return coupon_out($coupon) + ['discount' => rupees($discount)];
        }],

        // ------------------------------------------------ admin: coupons
        ['GET', '/admin/coupons', function () {
            require_admin();
            $ids = array_map(fn($r) => (int) $r['id'], all('SELECT id FROM coupons ORDER BY id DESC'));
            return ['coupons' => array_map(fn($id) => coupon_out(coupon_row($id), true), $ids), 'kinds' => COUPON_KINDS];
        }],
        ['POST', '/admin/coupons', function () { require_admin(); return coupon_save(null, body()); }],
        ['PATCH', '/admin/coupons/{id}', function ($id) { require_admin(); return coupon_save((int) $id, body()); }],
        ['DELETE', '/admin/coupons/{id}', function ($id) {
            require_admin();
            $c = coupon_row((int) $id);
            if ((int) scalar('SELECT COUNT(*) FROM orders WHERE coupon_code = ?', [$c['code']]) > 0) {
                fail(409, 'in_use', 'This coupon is on past orders, so it can\'t be deleted. Switch it off instead.');
            }
            q('DELETE FROM coupons WHERE id = ?', [$id]);
            log_activity('coupon.delete', 'coupon', (int) $id, "Deleted coupon {$c['code']}");
            return ['ok' => true];
        }],

        // ------------------------------------------------ admin: banners
        ['GET', '/admin/banners', function () {
            require_admin();
            return ['banners' => array_map(fn($b) => banner_out($b, true), all('SELECT * FROM banners ORDER BY sort_order, id DESC'))];
        }],
        ['POST', '/admin/banners', function () { require_admin(); return banner_save(null, body()); }],
        ['PATCH', '/admin/banners/{id}', function ($id) { require_admin(); return banner_save((int) $id, body()); }],
        ['DELETE', '/admin/banners/{id}', function ($id) {
            require_admin();
            $b = one('SELECT * FROM banners WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Banner not found.');
            q('DELETE FROM banners WHERE id = ?', [$id]);
            product_image_delete_file($b['image'] ?? null);
            log_activity('banner.delete', 'banner', (int) $id, 'Deleted banner ' . ($b['title'] !== '' ? '"' . $b['title'] . '"' : "#$id"));
            return ['ok' => true];
        }],
        ['POST', '/admin/banners/{id}/image', function ($id) {
            require_admin();
            $b = one('SELECT * FROM banners WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Banner not found.');
            $name = save_uploaded_image('b' . $id);
            product_image_delete_file($b['image'] ?? null);
            q('UPDATE banners SET image = ? WHERE id = ?', [$name, $id]);
            return banner_out(one('SELECT * FROM banners WHERE id = ?', [$id]), true);
        }],
        ['DELETE', '/admin/banners/{id}/image', function ($id) {
            require_admin();
            $b = one('SELECT * FROM banners WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Banner not found.');
            product_image_delete_file($b['image'] ?? null);
            q('UPDATE banners SET image = NULL WHERE id = ?', [$id]);
            return banner_out(one('SELECT * FROM banners WHERE id = ?', [$id]), true);
        }],
    ];
}
