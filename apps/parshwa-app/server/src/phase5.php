<?php
// Phase 5: delivery routes (which stop first) and returns (at the door and after delivery).

declare(strict_types=1);

// ================================================================ routes

/** The shop's position from Settings, or null when not set. */
function shop_point(): ?array
{
    $v = (string) (settings()['shop_location'] ?? '');
    if (!preg_match('/^(-?[\d.]+),(-?[\d.]+)$/', $v, $m)) {
        return null;
    }
    return [(float) $m[1], (float) $m[2]];
}

/** Straight-line distance in km (roads are longer; good enough to order stops). */
function km(array $a, array $b): float
{
    $r = 6371.0;
    $dLat = deg2rad($b[0] - $a[0]);
    $dLng = deg2rad($b[1] - $a[1]);
    $h = sin($dLat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($h)));
}

/** Shortest open path through $pts starting from $start: nearest neighbour, then 2-opt. Returns indexes. */
function shortest_path(array $pts, ?array $start): array
{
    $n = count($pts);
    if ($n <= 1) {
        return array_keys($pts);
    }
    $left = array_keys($pts);
    $path = [];
    $pos = $start;
    while ($left) {
        $best = null;
        $bestD = INF;
        foreach ($left as $k => $i) {
            $d = $pos ? km($pos, $pts[$i]) : 0;
            if ($d < $bestD) {
                $bestD = $d;
                $best = $k;
            }
        }
        $i = $left[$best];
        unset($left[$best]);
        $path[] = $i;
        $pos = $pts[$i];
    }
    // 2-opt: reverse any stretch that makes the trip shorter.
    $d = fn($a, $b) => $a === null || $b === null ? 0.0 : km($a, $b);
    for ($round = 0, $better = true; $better && $round < 50; $round++) {
        $better = false;
        for ($i = 0; $i < $n - 1; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $prev = $i === 0 ? $start : $pts[$path[$i - 1]];
                $next = $j === $n - 1 ? null : $pts[$path[$j + 1]];
                $before = $d($prev, $pts[$path[$i]]) + $d($pts[$path[$j]], $next);
                $after = $d($prev, $pts[$path[$j]]) + $d($pts[$path[$i]], $next);
                if ($after + 1e-9 < $before) {
                    array_splice($path, $i, $j - $i + 1, array_reverse(array_slice($path, $i, $j - $i + 1)));
                    $better = true;
                }
            }
        }
    }
    return $path;
}

/**
 * Put stops in delivery order. Each stop: key, group (earlier slot first), seq (manual order or null),
 * lat/lng (or null), pin. Within a group a manual order wins; otherwise the shortest path from where the van is.
 * Stops without a map pin go last in their group, sorted by PIN code.
 */
function plan_route(array $stops, ?array $start): array
{
    $groups = [];
    foreach ($stops as $s) {
        $groups[$s['group']][] = $s;
    }
    ksort($groups, SORT_STRING);
    $out = [];
    $pos = $start;
    foreach ($groups as $list) {
        $manual = array_filter($list, fn($s) => $s['seq'] !== null);
        if ($manual) {
            usort($list, fn($a, $b) => [$a['seq'] ?? PHP_INT_MAX, $a['key']] <=> [$b['seq'] ?? PHP_INT_MAX, $b['key']]);
            $ordered = $list;
        } else {
            $with = array_values(array_filter($list, fn($s) => $s['lat'] !== null));
            $without = array_values(array_filter($list, fn($s) => $s['lat'] === null));
            $path = shortest_path(array_map(fn($s) => [$s['lat'], $s['lng']], $with), $pos);
            $ordered = array_map(fn($i) => $with[$i], $path);
            usort($without, fn($a, $b) => [$a['pin'], $a['key']] <=> [$b['pin'], $b['key']]);
            $ordered = array_merge($ordered, $without);
        }
        foreach ($ordered as $s) {
            $here = $s['lat'] !== null ? [$s['lat'], $s['lng']] : null;
            $s['leg_km'] = $here && $pos ? round(km($pos, $here), 1) : null;
            if ($here) {
                $pos = $here;
            }
            $out[] = $s;
        }
    }
    foreach ($out as $i => &$s) {
        $s['stop'] = $i + 1;
    }
    return $out;
}

/** Google Maps directions links for the stops in order, 10 stops per link, starting from the phone's location. */
function maps_links(array $planned): array
{
    $pts = array_values(array_filter($planned, fn($s) => $s['lat'] !== null));
    $links = [];
    $origin = null;
    foreach (array_chunk($pts, 10) as $n => $chunk) {
        $ll = fn($s) => sprintf('%.6f,%.6f', $s['lat'], $s['lng']);
        $dest = array_pop($chunk);
        $q = ['api' => '1', 'destination' => $ll($dest), 'travelmode' => 'driving'];
        if ($origin) {
            $q['origin'] = $origin;
        }
        if ($chunk) {
            $q['waypoints'] = implode('|', array_map($ll, $chunk));
        }
        $first = $n * 10 + 1;
        $links[] = ['label' => count($pts) > 10 ? "Stops $first–" . ($first + count($chunk)) : 'Whole route', 'url' => 'https://www.google.com/maps/dir/?' . http_build_query($q)];
        $origin = $ll($dest);
    }
    return $links;
}

function order_stop(array $o): array
{
    return [
        'key' => 'o' . $o['id'],
        'type' => 'delivery',
        'id' => (int) $o['id'],
        'group' => $o['slot_date'] . sprintf('%02d', (int) $o['slot_start']),
        'seq' => isset($o['route_seq']) ? (int) $o['route_seq'] : null,
        'lat' => isset($o['address_lat']) ? (float) $o['address_lat'] : null,
        'lng' => isset($o['address_lng']) ? (float) $o['address_lng'] : null,
        'pin' => (string) ($o['address_pin'] ?? ''),
    ];
}

/** A partner's open deliveries (and return pickups) in the order to do them. */
function partner_route(int $partnerId, ?string $date = null, bool $withPickups = true, bool $planning = false): array
{
    // The van carries packed orders; the planning view also shows confirmed ones still being packed.
    $sql = "SELECT * FROM orders WHERE partner_id = ? AND status IN (" . ($planning ? "'confirmed'," : '') . "'packed','out_for_delivery')";
    $p = [$partnerId];
    if ($date) {
        $sql .= ' AND slot_date = ?';
        $p[] = $date;
    }
    $orders = [];
    $stops = [];
    foreach (all($sql . ' ORDER BY slot_date, slot_start, id', $p) as $o) {
        $orders['o' . $o['id']] = $o;
        $stops[] = order_stop($o);
    }
    $pickups = [];
    if ($withPickups) {
        foreach (all("SELECT r.*, o.address_lat, o.address_lng, o.address_pin, o.slot_date FROM returns r JOIN orders o ON o.id = r.order_id
                      WHERE r.partner_id = ? AND r.status = 'approved' ORDER BY r.id", [$partnerId]) as $r) {
            $pickups['r' . $r['id']] = $r;
            $stops[] = [
                'key' => 'r' . $r['id'], 'type' => 'pickup', 'id' => (int) $r['id'], 'group' => '9999-pickups', 'seq' => null,
                'lat' => $r['address_lat'] !== null ? (float) $r['address_lat'] : null,
                'lng' => $r['address_lng'] !== null ? (float) $r['address_lng'] : null,
                'pin' => (string) ($r['address_pin'] ?? ''),
            ];
        }
    }
    $planned = plan_route($stops, shop_point());
    return ['stops' => $planned, 'orders' => $orders, 'pickups' => $pickups, 'maps' => maps_links($planned), 'has_start' => shop_point() !== null];
}

/** For the customer: how many stops come before theirs on the van. */
function delivery_queue(array $o): array
{
    if ($o['status'] !== 'out_for_delivery' || empty($o['partner_id'])) {
        return [];
    }
    $route = partner_route((int) $o['partner_id'], null, false);
    $before = 0;
    foreach ($route['stops'] as $s) {
        if ($s['key'] === 'o' . $o['id']) {
            return ['stops_before' => $before];
        }
        if ($route['orders'][$s['key']]['status'] === 'out_for_delivery') {
            $before++;
        }
    }
    return [];
}

function admin_routes(string $date): array
{
    $partners = all("SELECT * FROM admins WHERE role = 'delivery' AND active = 1 ORDER BY name");
    $out = [];
    foreach ($partners as $p) {
        $r = partner_route((int) $p['id'], $date, true, true);
        $out[] = [
            'partner' => admin_out($p),
            'stops' => array_map(fn($s) => route_stop_out($s, $r), $r['stops']),
            'maps' => $r['maps'],
            'total_km' => round(array_sum(array_map(fn($s) => $s['leg_km'] ?? 0, $r['stops'])), 1),
            'manual' => (bool) array_filter($r['stops'], fn($s) => $s['seq'] !== null),
        ];
    }
    $unassigned = (int) scalar("SELECT COUNT(*) FROM orders WHERE slot_date = ? AND partner_id IS NULL AND status IN ('confirmed','packed')", [$date]);
    return ['date' => $date, 'routes' => $out, 'unassigned' => $unassigned, 'has_start' => shop_point() !== null];
}

function route_stop_out(array $s, array $r): array
{
    $base = ['stop' => $s['stop'], 'type' => $s['type'], 'id' => $s['id'], 'leg_km' => $s['leg_km'], 'has_pin' => $s['lat'] !== null];
    if ($s['type'] === 'delivery') {
        $o = $r['orders'][$s['key']];
        return $base + ['number' => $o['number'], 'name' => $o['contact_name'], 'phone' => $o['contact_phone'], 'address' => $o['address_label'] . ', ' . $o['address_line'],
            'slot' => hour_label((int) $o['slot_start']) . ' – ' . hour_label((int) $o['slot_end']), 'status' => $o['status']];
    }
    $x = $r['pickups'][$s['key']];
    $o = order_load((int) $x['order_id']);
    return $base + ['number' => $x['number'], 'name' => $o['contact_name'], 'phone' => $o['contact_phone'], 'address' => $o['address_label'] . ', ' . $o['address_line'], 'slot' => 'Return pickup', 'status' => 'pickup'];
}

// ================================================================ returns

const RETURN_REASONS = [
    'damaged' => 'Damaged or leaking',
    'wrong_item' => 'Wrong item sent',
    'quality' => 'Expired or bad quality',
    'not_needed' => 'Not needed any more',
    'other' => 'Other',
];
const RETURN_STATUS = [
    'requested' => 'Requested',
    'approved' => 'Pickup scheduled',
    'picked_up' => 'Picked up',
    'completed' => 'Completed',
    'rejected' => 'Rejected',
];
const REFUND_METHODS = ['cash' => 'Cash', 'upi' => 'UPI', 'adjusted' => 'Deducted from the bill at the door', 'none' => 'No refund'];

/** Order lines with how many can still be returned. */
function returnable_lines(array $o): array
{
    $lines = all('SELECT oi.*, p.image AS product_image FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? ORDER BY oi.id', [$o['id']]);
    $taken = [];
    foreach (all("SELECT ri.order_item_id, SUM(ri.qty) AS q FROM return_items ri JOIN returns r ON r.id = ri.return_id
                  WHERE r.order_id = ? AND r.status <> 'rejected' GROUP BY ri.order_item_id", [$o['id']]) as $t) {
        $taken[(int) $t['order_item_id']] = (int) $t['q'];
    }
    return array_map(fn($l) => $l + ['returnable' => (int) $l['qty'] - ($taken[(int) $l['id']] ?? 0)], $lines);
}

/** When the customer may still ask (end of the return window), or null. */
function return_until(array $o): ?string
{
    $s = settings();
    if (!$s['returns_enabled'] || $o['status'] !== 'delivered') {
        return null;
    }
    $at = !empty($o['collected_at']) ? $o['collected_at'] : $o['updated_at'];
    return date('Y-m-d H:i:s', strtotime($at) + (int) $s['return_days'] * 86400);
}

function return_create(array $o, array $b, string $kind, string $status, string $actor, ?int $partnerId = null): array
{
    $reason = (string) ($b['reason'] ?? '');
    if (!isset(RETURN_REASONS[$reason])) {
        fail(422, 'invalid', 'Choose a reason for the return.', ['field' => 'reason']);
    }
    $note = (string) input_str($b, 'note', 300, false);
    $want = [];
    foreach ((array) ($b['items'] ?? []) as $it) {
        if (!is_array($it)) {
            continue;
        }
        $lid = (int) ($it['line_id'] ?? 0);
        $qty = (int) ($it['qty'] ?? 0);
        if ($lid > 0 && $qty > 0) {
            $want[$lid] = ($want[$lid] ?? 0) + $qty;
        }
    }
    if (!$want) {
        fail(422, 'invalid', 'Choose the items to return.', ['field' => 'items']);
    }
    return tx(function () use ($o, $want, $reason, $note, $kind, $status, $actor, $partnerId) {
        $lines = [];
        foreach (returnable_lines($o) as $l) {
            $lines[(int) $l['id']] = $l;
        }
        $gd = goods_discount($o);
        $items = max(1, (int) $o['items_paise']);
        $rows = [];
        $total = 0;
        foreach ($want as $lid => $qty) {
            $l = $lines[$lid] ?? null;
            if (!$l) {
                fail(422, 'invalid', 'That item is not in this order.', ['field' => 'items']);
            }
            if ($qty > $l['returnable']) {
                fail(422, 'invalid', $l['returnable'] > 0 ? "Only {$l['returnable']} of {$l['name']} can be returned." : "{$l['name']} has already been returned.", ['field' => 'items']);
            }
            $gross = (int) $l['price_paise'] * $qty;
            $amount = $gross - (int) round($gross * $gd / $items); // its share of a coupon discount is not refunded
            $total += $amount;
            $rows[] = ['order_item_id' => $lid, 'product_id' => (int) $l['product_id'], 'name' => $l['name'], 'size' => $l['size'], 'qty' => $qty, 'price_paise' => (int) $l['price_paise'], 'amount_paise' => $amount];
        }
        $ts = now();
        $id = insert('returns', [
            'order_id' => $o['id'], 'customer_id' => $o['customer_id'], 'kind' => $kind, 'status' => $status, 'reason' => $reason, 'note' => $note,
            'partner_id' => $partnerId, 'refund_paise' => $total, 'requested_by' => mb_substr($actor, 0, 60), 'created_at' => $ts, 'updated_at' => $ts,
        ]);
        q('UPDATE returns SET number = ? WHERE id = ?', ['RET' . (10000 + $id), $id]);
        foreach ($rows as $r) {
            insert('return_items', $r + ['return_id' => $id]);
        }
        log_activity('return.create', 'return', $id, 'Return RET' . (10000 + $id) . " for {$o['number']}: " . RETURN_REASONS[$reason] . ', ₹' . rupees($total) . ($kind === 'door' ? ' (at the door)' : ''));
        return return_row($id);
    });
}

function return_row(int $id): array
{
    $r = one('SELECT * FROM returns WHERE id = ?', [$id]);
    if (!$r) {
        fail(404, 'not_found', 'Return not found.');
    }
    return $r;
}

function return_out(array $r, bool $admin = false): array
{
    $items = all('SELECT ri.*, p.image AS product_image FROM return_items ri LEFT JOIN products p ON p.id = ri.product_id WHERE ri.return_id = ? ORDER BY ri.id', [$r['id']]);
    $label = RETURN_STATUS[$r['status']] ?? $r['status'];
    if ($r['status'] === 'approved' && !$r['partner_id']) {
        $label = 'Approved · bring it to the shop';
    }
    if ($r['status'] === 'completed') {
        $label = (int) $r['refund_paise'] > 0 && $r['refund_method'] !== 'none'
            ? 'Refunded ₹' . rupees((int) $r['refund_paise']) . ($r['refund_method'] === 'adjusted' ? ' (less paid at the door)' : ' by ' . (REFUND_METHODS[$r['refund_method']] ?? ''))
            : 'Completed';
    }
    $out = [
        'id' => (int) $r['id'],
        'number' => $r['number'],
        'order_id' => (int) $r['order_id'],
        'kind' => $r['kind'],
        'status' => $r['status'],
        'status_label' => $label,
        'reason' => $r['reason'],
        'reason_label' => RETURN_REASONS[$r['reason']] ?? $r['reason'],
        'note' => $r['note'],
        'refund' => rupees((int) $r['refund_paise']),
        'refund_method' => $r['refund_method'],
        'reject_reason' => $r['reject_reason'],
        'items' => array_map(fn($i) => [
            'item_id' => (int) $i['id'], 'line_id' => (int) $i['order_item_id'], 'product_id' => (int) $i['product_id'], 'name' => $i['name'], 'size' => $i['size'], 'qty' => (int) $i['qty'],
            'price' => rupees((int) $i['price_paise']), 'amount' => rupees((int) $i['amount_paise']), 'condition' => $i['item_condition'],
            'image_url' => image_url($i['product_image'] ?? null),
        ], $items),
        'created_at' => $r['created_at'],
        'completed_at' => $r['completed_at'],
    ];
    if ($admin) {
        $o = order_load((int) $r['order_id']);
        $partner = $r['partner_id'] ? one('SELECT * FROM admins WHERE id = ?', [$r['partner_id']]) : null;
        $out += [
            'order_number' => $o['number'],
            'customer' => ['id' => (int) $o['customer_id'], 'name' => $o['contact_name'], 'phone' => $o['contact_phone'], 'address' => $o['address_label'] . ', ' . $o['address_line']],
            'order_paid' => $o['payment_status'] === 'paid',
            'order_payment' => payment_label($o['payment_method']),
            'partner_id' => $r['partner_id'] ? (int) $r['partner_id'] : null,
            'partner' => $partner ? partner_label($partner) : '',
            'refund_ref' => $r['refund_ref'],
            'requested_by' => $r['requested_by'],
            'max_refund' => rupees(max_refund($o, (int) $r['id'])),
        ];
    }
    return $out;
}

/** What is still refundable on the order: what the customer paid less earlier refunds. */
function max_refund(array $o, int $exceptReturnId = 0): int
{
    $paid = $o['status'] === 'delivered' || $o['payment_status'] === 'paid' ? (int) $o['total_paise'] : 0;
    $done = (int) scalar("SELECT COALESCE(SUM(refund_paise), 0) FROM returns WHERE order_id = ? AND status = 'completed' AND id <> ?", [$o['id'], $exceptReturnId]);
    return max(0, $paid - $done);
}

/** Money taken off at the door (goods given back before paying). */
function door_return_paise(int $orderId): int
{
    return (int) scalar("SELECT COALESCE(SUM(refund_paise), 0) FROM returns WHERE order_id = ? AND kind = 'door' AND status <> 'rejected'", [$orderId]);
}

function return_set(array $r, array $from, string $to, array $extra = []): array
{
    if (!in_array($r['status'], $from, true)) {
        fail(409, 'bad_transition', 'This return is ' . strtolower(RETURN_STATUS[$r['status']] ?? $r['status']) . ' and cannot be changed that way.');
    }
    $st = q('UPDATE returns SET status = ?, updated_at = ?' . implode('', array_map(fn($k) => ", $k = ?", array_keys($extra))) . ' WHERE id = ? AND status = ?',
        array_merge([$to, now()], array_values($extra), [$r['id'], $r['status']]));
    if ($st->rowCount() !== 1) {
        fail(409, 'conflict', 'This return was just changed by someone else. Please refresh.');
    }
    $r2 = return_row((int) $r['id']);
    push_return_status($r2);
    return $r2;
}

function return_complete(array $r, array $b): array
{
    return tx(function () use ($r, $b) {
        $r = return_row((int) $r['id']);
        if (!in_array($r['status'], ['approved', 'picked_up'], true)) {
            fail(409, 'bad_transition', 'Only an approved or picked-up return can be completed.');
        }
        $o = order_load((int) $r['order_id']);
        $cond = is_array($b['conditions'] ?? null) ? $b['conditions'] : [];
        $method = (string) ($b['refund_method'] ?? '');
        if (!isset(REFUND_METHODS[$method])) {
            fail(422, 'invalid', 'Choose how the money was refunded.', ['field' => 'refund_method']);
        }
        $refund = paise((float) (input_num($b, 'refund', 0, 1000000, false) ?? rupees((int) $r['refund_paise'])));
        if ($method === 'none') {
            $refund = 0;
        }
        if ($method === 'adjusted' && $r['kind'] !== 'door') {
            fail(422, 'invalid', 'Only a return at the door can be deducted from the bill.', ['field' => 'refund_method']);
        }
        $max = max_refund($o, (int) $r['id']);
        if ($method !== 'adjusted' && $refund > $max) {
            fail(422, 'invalid', 'The refund can be at most ₹' . rupees($max) . ' (what the customer paid, less earlier refunds).', ['field' => 'refund']);
        }
        $ref = strtoupper(preg_replace('/\s+/', '', (string) ($b['refund_ref'] ?? '')));
        if (mb_strlen($ref) > 40) {
            fail(422, 'invalid', 'The refund reference is too long.', ['field' => 'refund_ref']);
        }
        $restocked = 0;
        $damaged = 0;
        foreach (all('SELECT * FROM return_items WHERE return_id = ?', [$r['id']]) as $i) {
            $c = ($cond[(string) $i['id']] ?? $cond[$i['id']] ?? 'good') === 'damaged' ? 'damaged' : 'good';
            q('UPDATE return_items SET item_condition = ? WHERE id = ?', [$c, $i['id']]);
            if ($c === 'good') {
                q('UPDATE products SET stock = stock + ? WHERE id = ?', [$i['qty'], $i['product_id']]);
                stock_move((int) $i['product_id'], (int) $i['qty'], 'return', 'Back to stock', (string) $r['number']);
                $restocked += (int) $i['qty'];
            } else {
                $damaged += (int) $i['qty'];
            }
        }
        $r2 = return_set($r, ['approved', 'picked_up'], 'completed', ['refund_paise' => $refund, 'refund_method' => $method, 'refund_ref' => $ref, 'completed_at' => now()]);
        log_activity('return.complete', 'return', (int) $r['id'], "{$r['number']} completed: $restocked back to stock" . ($damaged ? ", $damaged damaged" : '') . ', refund ₹' . rupees($refund) . ' ' . (REFUND_METHODS[$method] ?? ''));
        return $r2;
    });
}

/** GST credit note for a completed return (reverses tax on the returned goods). */
function credit_note_data(array $r): array
{
    if ($r['status'] !== 'completed') {
        fail(409, 'not_ready', 'A credit note is made when the return is completed.');
    }
    $s = settings();
    $o = order_load((int) $r['order_id']);
    $lines = [];
    $taxable = 0;
    $tax = 0;
    $goods = 0;
    foreach (all('SELECT ri.*, p.hsn, p.gst_rate FROM return_items ri LEFT JOIN products p ON p.id = ri.product_id WHERE ri.return_id = ? ORDER BY ri.id', [$r['id']]) as $i) {
        $net = (int) $i['amount_paise'];
        $rate = (float) ($i['gst_rate'] ?? 0);
        $base = (int) round($net / (1 + $rate / 100));
        $lines[] = ['name' => $i['name'], 'size' => $i['size'], 'hsn' => (string) ($i['hsn'] ?? ''), 'qty' => (int) $i['qty'], 'rate' => rupees((int) $i['price_paise']),
            'gst_rate' => $rate, 'taxable' => rupees($base), 'cgst' => rupees((int) round(($net - $base) / 2)), 'sgst' => rupees(($net - $base) - (int) round(($net - $base) / 2)), 'amount' => rupees($net)];
        $taxable += $base;
        $tax += $net - $base;
        $goods += $net;
    }
    return [
        'company' => ['name' => $s['company_name'], 'address' => $s['company_address'], 'gstin' => $s['company_gstin'], 'phone' => $s['support_phone']],
        'credit_note_no' => 'CN' . substr((string) $r['number'], 3),
        'return_no' => $r['number'],
        'invoice_no' => $o['number'],
        'invoice_date' => substr($o['created_at'], 0, 10),
        'date' => substr((string) $r['completed_at'], 0, 10),
        'customer' => ['name' => $o['contact_name'], 'phone' => $o['contact_phone'], 'address' => $o['address_label'] . ', ' . $o['address_line']],
        'reason' => RETURN_REASONS[$r['reason']] ?? $r['reason'],
        'lines' => $lines,
        'totals' => ['taxable' => rupees($taxable), 'cgst' => rupees((int) round($tax / 2)), 'sgst' => rupees($tax - (int) round($tax / 2)), 'goods' => rupees($goods),
            'refund' => rupees((int) $r['refund_paise']), 'refund_method' => REFUND_METHODS[$r['refund_method']] ?? ''],
    ];
}

function returns_list(string $status): array
{
    $where = '';
    $p = [];
    if ($status === 'open') {
        $where = "WHERE status IN ('requested','approved','picked_up')";
    } elseif ($status !== '') {
        $where = 'WHERE status = ?';
        $p[] = $status;
    }
    $rows = all("SELECT * FROM returns $where ORDER BY id DESC LIMIT 300", $p);
    $counts = [];
    foreach (all('SELECT status, COUNT(*) AS n FROM returns GROUP BY status') as $c) {
        $counts[$c['status']] = (int) $c['n'];
    }
    return ['returns' => array_map(fn($r) => return_out($r, true), $rows), 'counts' => $counts];
}

function phase5_routes(): array
{
    return [
        // ------------------------------------------------ customer
        ['POST', '/orders/{id}/returns', function ($id) {
            $o = customer_order($id);
            $until = return_until($o);
            if (!$until) {
                fail(409, 'not_allowed', $o['status'] === 'delivered' ? 'Returns are not open for this order. Please call us.' : 'You can ask for a return after the order is delivered.');
            }
            if ($until < now()) {
                fail(409, 'too_late', 'The return window for this order has ended. Please call us.');
            }
            if ((int) scalar("SELECT COUNT(*) FROM returns WHERE order_id = ? AND status IN ('requested','approved')", [$o['id']]) > 0) {
                fail(409, 'open_return', 'You already have a return in progress for this order.');
            }
            $r = return_create($o, body(), 'after', 'requested', 'customer');
            return return_out($r);
        }],

        // ------------------------------------------------ admin: routes
        ['GET', '/admin/routes', function () {
            require_admin();
            return admin_routes(report_date('date', date('Y-m-d')));
        }],
        ['POST', '/admin/routes/order', function () {
            require_admin();
            $b = body();
            $ids = array_values(array_filter(array_map('intval', (array) ($b['order_ids'] ?? []))));
            if (!empty($b['reset'])) {
                $date = (string) ($b['date'] ?? '');
                $d = DateTime::createFromFormat('!Y-m-d', $date);
                if (!$d || $d->format('Y-m-d') !== $date) {
                    fail(422, 'invalid', 'Dates must look like 2026-11-02.', ['field' => 'date']);
                }
                q('UPDATE orders SET route_seq = NULL WHERE partner_id = ? AND slot_date = ?', [(int) ($b['partner_id'] ?? 0), $date]);
                return ['ok' => true];
            }
            if (!$ids || count($ids) > 200) {
                fail(422, 'invalid', 'Send the orders in the new order.');
            }
            tx(function () use ($ids) {
                foreach ($ids as $n => $id) {
                    q('UPDATE orders SET route_seq = ? WHERE id = ?', [$n + 1, $id]);
                }
            });
            log_activity('route.order', 'order', $ids[0], 'Changed delivery order of ' . count($ids) . ' stops');
            return ['ok' => true];
        }],

        // ------------------------------------------------ admin: returns
        ['GET', '/admin/returns', function () {
            require_admin();
            return returns_list((string) ($_GET['status'] ?? 'open'));
        }],
        ['GET', '/admin/returns/{id}', function ($id) {
            require_admin();
            return return_out(return_row((int) $id), true);
        }],
        ['GET', '/admin/orders/{id}/returnable', function ($id) {
            require_admin();
            $o = order_load((int) $id);
            return ['lines' => array_map(fn($l) => ['line_id' => (int) $l['id'], 'name' => $l['name'], 'size' => $l['size'], 'qty' => (int) $l['qty'], 'returnable' => $l['returnable'], 'price' => rupees((int) $l['price_paise'])], returnable_lines($o)),
                'returns' => array_map(fn($r) => return_out($r, true), all('SELECT * FROM returns WHERE order_id = ? ORDER BY id', [$o['id']]))];
        }],
        ['POST', '/admin/orders/{id}/returns', function ($id) {
            $me = require_admin();
            $o = order_load((int) $id);
            if ($o['status'] !== 'delivered') {
                fail(409, 'not_allowed', 'Returns are for delivered orders. Cancel the order instead if it has not been delivered.');
            }
            return return_out(return_create($o, body(), 'after', 'requested', 'admin:' . $me['username']), true);
        }],
        ['POST', '/admin/returns/{id}/approve', function ($id) {
            require_admin();
            $r = return_row((int) $id);
            $pid = (int) (body()['partner_id'] ?? 0);
            if ($pid && !one("SELECT id FROM admins WHERE id = ? AND role = 'delivery' AND active = 1", [$pid])) {
                fail(422, 'invalid', 'Choose an active delivery partner.', ['field' => 'partner_id']);
            }
            $r2 = return_set($r, ['requested', 'approved'], 'approved', ['partner_id' => $pid ?: null]);
            log_activity('return.approve', 'return', (int) $id, "{$r['number']} approved" . ($pid ? ', pickup assigned' : ', customer brings it'));
            return return_out($r2, true);
        }],
        ['POST', '/admin/returns/{id}/reject', function ($id) {
            require_admin();
            $r = return_row((int) $id);
            $why = (string) input_str(body(), 'reason', 200, true, 'reason');
            $r2 = return_set($r, ['requested', 'approved'], 'rejected', ['reject_reason' => $why]);
            log_activity('return.reject', 'return', (int) $id, "{$r['number']} rejected: $why");
            return return_out($r2, true);
        }],
        ['POST', '/admin/returns/{id}/picked-up', function ($id) {
            require_admin();
            $r = return_row((int) $id);
            return return_out(return_set($r, ['approved'], 'picked_up'), true);
        }],
        ['POST', '/admin/returns/{id}/complete', function ($id) {
            require_admin();
            return return_out(return_complete(return_row((int) $id), body()), true);
        }],
        ['GET', '/admin/returns/{id}/credit-note', function ($id) {
            require_admin(ROLES_ORDERS);
            return credit_note_data(return_row((int) $id));
        }],

        // ------------------------------------------------ delivery partner
        ['GET', '/admin/my-route', function () {
            $me = require_admin(['delivery']);
            $r = partner_route((int) $me['id']);
            return ['stops' => array_map(fn($s) => route_stop_out($s, $r), $r['stops']), 'maps' => $r['maps'], 'has_start' => $r['has_start'],
                'pickups' => array_map(fn($x) => return_out($x, true), array_values($r['pickups']))];
        }],
        ['POST', '/admin/my-deliveries/{id}/door-return', function ($id) {
            $me = require_admin(['delivery']);
            $o = order_for_admin((int) $id, $me);
            if ($o['status'] !== 'out_for_delivery') {
                fail(409, 'not_allowed', 'Start the delivery first.');
            }
            $r = return_create($o, body(), 'door', 'picked_up', 'delivery:' . $me['username'], (int) $me['id']);
            return ['return' => return_out($r, true), 'to_collect' => rupees(max(0, (int) $o['total_paise'] - door_return_paise((int) $o['id'])))];
        }],
        ['POST', '/admin/my-deliveries/{id}/refused', function ($id) {
            $me = require_admin(['delivery']);
            $o = order_for_admin((int) $id, $me);
            $why = (string) input_str(body(), 'reason', 150, true, 'reason');
            if ($o['status'] !== 'out_for_delivery') {
                fail(409, 'not_allowed', 'Start the delivery first.');
            }
            $o2 = order_set_status($o, 'cancelled', 'delivery:' . $me['username'], 'Refused at the door: ' . $why);
            log_activity('order.refused', 'order', (int) $o['id'], "{$o['number']} refused at the door: $why");
            return order_out($o2, true);
        }],
        ['POST', '/admin/my-pickups/{id}/picked-up', function ($id) {
            $me = require_admin(['delivery']);
            $r = return_row((int) $id);
            if ((int) $r['partner_id'] !== (int) $me['id']) {
                fail(404, 'not_found', 'Return not found.');
            }
            $r2 = return_set($r, ['approved'], 'picked_up');
            log_activity('return.picked_up', 'return', (int) $id, "{$r['number']} picked up");
            return return_out($r2, true);
        }],
    ];
}
