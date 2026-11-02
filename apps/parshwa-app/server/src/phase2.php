<?php
declare(strict_types=1);

/*
 * Phase 2: stock register, brands and units, delivery areas, SADMS re-sync from the admin panel.
 */

const STOCK_REASONS = [
    'purchase' => 'Stock received',
    'damage' => 'Damage / loss',
    'return' => 'Customer return',
    'count' => 'Stock count',
    'adjust' => 'Manual change',
    'sale' => 'Order',
    'cancel' => 'Order cancelled',
    'sync' => 'SADMS sync',
];

/** Writes one line in the stock register. $change can be negative. */
function stock_move(int $productId, int $change, string $reason, string $note = '', string $ref = ''): void
{
    if ($change === 0) {
        return;
    }
    $a = current_admin();
    insert('stock_moves', [
        'product_id' => $productId,
        'change_qty' => $change,
        'reason' => $reason,
        'note' => mb_substr($note, 0, 200),
        'ref' => mb_substr($ref, 0, 40),
        'balance_after' => (int) scalar('SELECT stock FROM products WHERE id = ?', [$productId]),
        'admin_name' => $a ? mb_substr($a['name'], 0, 120) : ($reason === 'sale' || $reason === 'cancel' ? 'customer' : 'system'),
        'created_at' => now(),
    ]);
}

/** Receive stock, damage/loss, return, or set an exact count. */
function stock_entry(array $b): array
{
    $pid = input_int($b, 'product_id', 1, PHP_INT_MAX, true, 'product');
    $reason = (string) ($b['reason'] ?? '');
    if (!in_array($reason, ['purchase', 'damage', 'return', 'count'], true)) {
        fail(422, 'invalid', 'Choose: stock received, damage / loss, customer return or stock count.', ['field' => 'reason']);
    }
    $qty = input_int($b, 'qty', 0, 10000000, true, 'quantity');
    $note = (string) input_str($b, 'note', 200, false);
    $ref = (string) input_str($b, 'ref', 40, false);
    return tx(function () use ($pid, $reason, $qty, $note, $ref) {
        $p = one('SELECT * FROM products WHERE id = ?', [$pid]) ?? fail(404, 'not_found', 'Product not found.');
        $old = (int) $p['stock'];
        if ($reason === 'count') {
            $change = $qty - $old;
        } elseif ($reason === 'damage') {
            if ($qty < 1) {
                fail(422, 'invalid', 'Enter how many were damaged or lost.', ['field' => 'qty']);
            }
            if ($qty > $old) {
                fail(422, 'invalid', "Only $old in stock.", ['field' => 'qty']);
            }
            $change = -$qty;
        } else {
            if ($qty < 1) {
                fail(422, 'invalid', 'Enter a quantity of at least 1.', ['field' => 'qty']);
            }
            $change = $qty;
        }
        q('UPDATE products SET stock = stock + ?, updated_at = ? WHERE id = ?', [$change, now(), $pid]);
        stock_move($pid, $change, $reason, $note, $ref);
        log_activity('stock.' . $reason, 'product', $pid, STOCK_REASONS[$reason] . ': ' . $p['name'] . ' ' . ($change >= 0 ? '+' : '') . $change . " (now " . ($old + $change) . ')' . ($ref ? " · $ref" : ''));
        return product_out(one('SELECT * FROM products WHERE id = ?', [$pid]), true);
    });
}

function stock_moves_list(array $f): array
{
    $where = [];
    $p = [];
    if (!empty($f['product_id'])) {
        $where[] = 'm.product_id = ?';
        $p[] = (int) $f['product_id'];
    }
    if (!empty($f['reason']) && isset(STOCK_REASONS[$f['reason']])) {
        $where[] = 'm.reason = ?';
        $p[] = $f['reason'];
    }
    if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['from'])) {
        $where[] = 'm.created_at >= ?';
        $p[] = $f['from'] . ' 00:00:00';
    }
    if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['to'])) {
        $where[] = 'm.created_at <= ?';
        $p[] = $f['to'] . ' 23:59:59';
    }
    $rows = all('SELECT m.*, p.name, p.size, p.sku FROM stock_moves m LEFT JOIN products p ON p.id = m.product_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY m.id DESC LIMIT 500', $p);
    return array_map(fn($r) => [
        'id' => (int) $r['id'], 'product_id' => (int) $r['product_id'], 'name' => $r['name'] ?? '(deleted product)', 'size' => $r['size'] ?? '', 'sku' => $r['sku'] ?? '',
        'change' => (int) $r['change_qty'], 'reason' => $r['reason'], 'reason_label' => STOCK_REASONS[$r['reason']] ?? $r['reason'],
        'note' => $r['note'], 'ref' => $r['ref'], 'balance' => (int) $r['balance_after'], 'who' => $r['admin_name'], 'at' => $r['created_at'],
    ], $rows);
}

// ---------------------------------------------------------------- brands & units

function brands_list(): array
{
    return array_map(fn($b) => ['id' => (int) $b['id'], 'name' => $b['name'], 'active' => (bool) $b['active'], 'products' => (int) $b['products']],
        all('SELECT b.*, (SELECT COUNT(*) FROM products p WHERE p.brand = b.name) AS products FROM brands b ORDER BY b.name'));
}

function brand_save(?int $id, array $b): array
{
    $name = (string) input_str($b, 'name', 80, true, 'brand name');
    $dupe = one('SELECT id FROM brands WHERE name = ?' . ($id ? ' AND id <> ?' : ''), $id ? [$name, $id] : [$name]);
    if ($dupe) {
        fail(422, 'invalid', 'This brand already exists.', ['field' => 'name']);
    }
    if ($id) {
        $old = one('SELECT * FROM brands WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Brand not found.');
        tx(function () use ($id, $name, $old) {
            q('UPDATE brands SET name = ? WHERE id = ?', [$name, $id]);
            q('UPDATE products SET brand = ?, updated_at = ? WHERE brand = ?', [$name, now(), $old['name']]);
        });
        log_activity('brand.update', 'brand', $id, "Renamed brand {$old['name']} → $name (products updated)");
    } else {
        $id = insert('brands', ['name' => $name, 'active' => 1]);
        log_activity('brand.create', 'brand', $id, "Added brand $name");
    }
    foreach (brands_list() as $x) {
        if ($x['id'] === $id) {
            return $x;
        }
    }
    return [];
}

/** Keeps the brand list in step with product brands typed elsewhere (CSV import, SADMS sync). */
function brands_fill_from_products(): int
{
    $n = 0;
    foreach (all("SELECT DISTINCT brand FROM products WHERE brand <> ''") as $r) {
        if (!one('SELECT id FROM brands WHERE name = ?', [$r['brand']])) {
            insert('brands', ['name' => $r['brand'], 'active' => 1]);
            $n++;
        }
    }
    return $n;
}

const DEFAULT_UNITS = [['kg', 'Kilogram'], ['g', 'Gram'], ['L', 'Litre'], ['ml', 'Millilitre'], ['pcs', 'Pieces'], ['pack', 'Pack']];

function units_list(): array
{
    return array_map(fn($u) => ['id' => (int) $u['id'], 'code' => $u['code'], 'name' => $u['name']], all('SELECT * FROM units ORDER BY sort_order, id'));
}

function units_seed(): void
{
    if ((int) scalar('SELECT COUNT(*) FROM units') === 0) {
        foreach (DEFAULT_UNITS as $i => [$c, $n]) {
            insert('units', ['code' => $c, 'name' => $n, 'sort_order' => $i * 10]);
        }
    }
}

// ---------------------------------------------------------------- delivery areas

function pin_list($raw): array
{
    $pins = [];
    foreach (preg_split('/[\s,;]+/', (string) $raw) as $p) {
        if ($p === '') {
            continue;
        }
        if (!preg_match('/^[1-9]\d{5}$/', $p)) {
            fail(422, 'invalid', "\"$p\" is not a 6-digit PIN code.", ['field' => 'pincodes']);
        }
        $pins[$p] = true;
    }
    return array_keys($pins);
}

function area_out(array $a): array
{
    return [
        'id' => (int) $a['id'], 'name' => $a['name'], 'pincodes' => array_values(array_filter(explode(',', (string) $a['pincodes']))),
        'delivery_fee' => $a['delivery_fee_paise'] !== null ? rupees((int) $a['delivery_fee_paise']) : null,
        'min_order' => $a['min_order_paise'] !== null ? rupees((int) $a['min_order_paise']) : null,
        'active' => (bool) $a['active'],
    ];
}

function area_save(?int $id, array $b): array
{
    if ($id && !one('SELECT id FROM delivery_areas WHERE id = ?', [$id])) {
        fail(404, 'not_found', 'Area not found.');
    }
    $pins = pin_list($b['pincodes'] ?? '');
    if (!$pins) {
        fail(422, 'invalid', 'Add at least one PIN code.', ['field' => 'pincodes']);
    }
    foreach (all('SELECT id, name, pincodes FROM delivery_areas' . ($id ? ' WHERE id <> ' . (int) $id : '')) as $other) {
        $clash = array_intersect($pins, explode(',', (string) $other['pincodes']));
        if ($clash) {
            fail(422, 'invalid', 'PIN ' . implode(', ', $clash) . " is already in \"{$other['name']}\".", ['field' => 'pincodes']);
        }
    }
    $fee = isset($b['delivery_fee']) && $b['delivery_fee'] !== '' && $b['delivery_fee'] !== null ? paise(input_num($b, 'delivery_fee', 0, 10000, true, 'delivery charge')) : null;
    $min = isset($b['min_order']) && $b['min_order'] !== '' && $b['min_order'] !== null ? paise(input_num($b, 'min_order', 0, 100000, true, 'minimum order')) : null;
    $data = [
        'name' => input_str($b, 'name', 80, true, 'area name'),
        'pincodes' => implode(',', $pins),
        'delivery_fee_paise' => $fee,
        'min_order_paise' => $min,
        'active' => array_key_exists('active', $b) ? (input_bool($b, 'active') ? 1 : 0) : 1,
    ];
    if ($id) {
        update('delivery_areas', $id, $data);
    } else {
        $id = insert('delivery_areas', $data);
    }
    log_activity('area.save', 'area', $id, "Delivery area {$data['name']}: " . count($pins) . ' PIN code(s)');
    return area_out(one('SELECT * FROM delivery_areas WHERE id = ?', [$id]));
}

/** null when areas are off (deliver everywhere); otherwise the matching active area, or a polite refusal. */
function area_for_pin(?string $pin): ?array
{
    if (!settings()['areas_enabled']) {
        return null;
    }
    if (!$pin || !preg_match('/^[1-9]\d{5}$/', $pin)) {
        fail(422, 'no_pincode', 'Please add the 6-digit PIN code to your delivery address.', ['field' => 'pincode']);
    }
    foreach (all('SELECT * FROM delivery_areas WHERE active = 1') as $a) {
        if (in_array($pin, explode(',', (string) $a['pincodes']), true)) {
            return $a;
        }
    }
    fail(422, 'no_delivery', "Sorry, we don't deliver to PIN $pin yet.", ['field' => 'pincode']);
}

function public_areas(): array
{
    if (!settings()['areas_enabled']) {
        return [];
    }
    return array_map(fn($a) => ['name' => $a['name'], 'pincodes' => array_values(array_filter(explode(',', (string) $a['pincodes']))),
        'delivery_fee' => $a['delivery_fee_paise'] !== null ? rupees((int) $a['delivery_fee_paise']) : null,
        'min_order' => $a['min_order_paise'] !== null ? rupees((int) $a['min_order_paise']) : null],
        all('SELECT * FROM delivery_areas WHERE active = 1 ORDER BY name'));
}

/** First 6-digit PIN in an address line, if any. */
function pin_in_text(string $text): ?string
{
    return preg_match('/\b([1-9]\d{5})\b/', $text, $m) ? $m[1] : null;
}

// ---------------------------------------------------------------- routes

function phase2_routes(): array
{
    return [
        // stock register
        ['GET', '/admin/stock', function () {
            require_admin(['owner', 'manager']);
            $products = all('SELECT * FROM products ORDER BY name');
            return [
                'products' => array_map(fn($p) => [
                    'id' => (int) $p['id'], 'name' => $p['name'], 'size' => $p['size'], 'sku' => $p['sku'], 'stock' => (int) $p['stock'],
                    'price' => rupees((int) $p['price_paise']), 'value' => rupees((int) $p['price_paise'] * max(0, (int) $p['stock'])), 'active' => (bool) $p['active'],
                ], $products),
                'total_value' => rupees(array_sum(array_map(fn($p) => (int) $p['price_paise'] * max(0, (int) $p['stock']), $products))),
                'low' => count(array_filter($products, fn($p) => $p['active'] && (int) $p['stock'] <= 5)),
                'reasons' => STOCK_REASONS,
            ];
        }],
        ['GET', '/admin/stock/moves', function () {
            require_admin(['owner', 'manager']);
            return ['moves' => stock_moves_list($_GET)];
        }],
        ['POST', '/admin/stock', function () {
            require_admin(['owner', 'manager']);
            return stock_entry(body());
        }],

        // brands & units
        ['GET', '/admin/brands', function () { require_admin(['owner', 'manager']); return ['brands' => brands_list(), 'units' => units_list()]; }],
        ['POST', '/admin/brands', function () { require_admin(['owner', 'manager']); return brand_save(null, body()); }],
        ['PATCH', '/admin/brands/{id}', function ($id) { require_admin(['owner', 'manager']); return brand_save($id, body()); }],
        ['DELETE', '/admin/brands/{id}', function ($id) {
            require_admin(['owner', 'manager']);
            $b = one('SELECT * FROM brands WHERE id = ?', [$id]) ?? fail(404, 'not_found', 'Brand not found.');
            if ((int) scalar('SELECT COUNT(*) FROM products WHERE brand = ?', [$b['name']])) {
                fail(409, 'in_use', 'Products still use this brand. Change them first.');
            }
            q('DELETE FROM brands WHERE id = ?', [$id]);
            log_activity('brand.delete', 'brand', $id, "Deleted brand {$b['name']}");
            return ['ok' => true];
        }],
        ['POST', '/admin/units', function () {
            require_admin(['owner', 'manager']);
            $code = (string) input_str(body(), 'code', 10, true, 'unit');
            if (!preg_match('/^[A-Za-z]{1,10}$/', $code)) {
                fail(422, 'invalid', 'Unit: letters only, e.g. kg, dozen, box.', ['field' => 'code']);
            }
            if (one('SELECT id FROM units WHERE code = ?', [$code])) {
                fail(422, 'invalid', 'This unit already exists.', ['field' => 'code']);
            }
            insert('units', ['code' => $code, 'name' => (string) (input_str(body(), 'name', 40, false) ?: $code), 'sort_order' => 1000]);
            return ['units' => units_list()];
        }],
        ['DELETE', '/admin/units/{id}', function ($id) {
            require_admin(['owner', 'manager']);
            q('DELETE FROM units WHERE id = ?', [$id]);
            return ['units' => units_list()];
        }],

        // delivery areas
        ['GET', '/admin/areas', function () {
            require_admin(['owner', 'manager']);
            return ['enabled' => settings()['areas_enabled'], 'areas' => array_map('area_out', all('SELECT * FROM delivery_areas ORDER BY name'))];
        }],
        ['POST', '/admin/areas', function () { require_admin(['owner', 'manager']); return area_save(null, body()); }],
        ['PATCH', '/admin/areas/{id}', function ($id) { require_admin(['owner', 'manager']); return area_save($id, body()); }],
        ['DELETE', '/admin/areas/{id}', function ($id) {
            require_admin(['owner', 'manager']);
            q('DELETE FROM delivery_areas WHERE id = ?', [$id]);
            log_activity('area.delete', 'area', $id, 'Deleted a delivery area');
            return ['ok' => true];
        }],
        // the customer app checks a PIN before saving an address
        ['GET', '/check-pin', function () {
            $pin = preg_replace('/\D/', '', (string) ($_GET['pin'] ?? ''));
            if (!settings()['areas_enabled']) {
                return ['ok' => true];
            }
            try {
                $a = area_for_pin($pin);
                return ['ok' => true, 'area' => $a['name']];
            } catch (ApiError $e) {
                return ['ok' => false, 'message' => $e->getMessage()];
            }
        }],

        // SADMS re-sync (owner only)
        ['POST', '/admin/sadms-sync', function () {
            require_admin(['owner']);
            return sadms_sync_from_admin(body());
        }],
        ['GET', '/admin/sadms-sync', function () {
            require_admin(['owner']);
            return ['configured' => sadms_paths() !== null];
        }],
    ];
}
