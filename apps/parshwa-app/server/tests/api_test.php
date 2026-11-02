<?php
/**
 * End-to-end API tests. Starts a throwaway PHP server on a fresh database.
 *   php server/tests/api_test.php                      (SQLite, nothing to set up)
 *   PTC_TEST_MYSQL="host;dbname;user;pass" php server/tests/api_test.php
 *        (MySQL/MariaDB; ALL TABLES IN THAT DATABASE ARE DROPPED. Use an empty test database.)
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Kolkata'); // same clock as the shop

$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/ptc-test-' . getmypid();
mkdir($tmp . '/uploads', 0775, true);
$configFile = "$tmp/config.php";
$mysql = getenv('PTC_TEST_MYSQL') ? explode(';', getenv('PTC_TEST_MYSQL')) : null;
if ($mysql) {
    $pdo = new PDO("mysql:host={$mysql[0]};dbname={$mysql[1]};charset=utf8mb4", $mysql[2], $mysql[3] ?? '');
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $pdo->exec("DROP TABLE `$t`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    echo "Using MySQL database {$mysql[1]}\n";
}
file_put_contents($configFile, '<?php return ' . var_export([
    'db' => $mysql
        ? ['driver' => 'mysql', 'host' => $mysql[0], 'name' => $mysql[1], 'user' => $mysql[2], 'pass' => $mysql[3] ?? '']
        : ['driver' => 'sqlite', 'path' => "$tmp/test.sqlite"],
    'secret' => 'test-secret-0123456789abcdef',
    'timezone' => 'Asia/Kolkata',
    'otp' => ['mode' => 'dev'],
    'uploads_dir' => "$tmp/uploads/products",
    'uploads_url' => '/uploads/products',
], true) . ';');

$env = 'PTC_CONFIG=' . escapeshellarg($configFile);
passthru("$env php $root/server/bin/setup.php --admin=owner --password=owner12345 > /dev/null", $rc);
if ($rc !== 0) {
    exit("setup failed\n");
}
$port = 18000 + getmypid() % 1000;
$proc = proc_open("$env exec php -S 127.0.0.1:$port -t $root/public $root/server/dev-router.php", [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$tmp/server.log", 'w']], $pipes);
register_shutdown_function(function () use ($proc, $tmp) {
    proc_terminate($proc);
    exec('rm -rf ' . escapeshellarg($tmp));
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

$base = "http://127.0.0.1:$port/api";
function api(string $method, string $path, $body = null, ?string $token = null, array $extraHeaders = []): array
{
    global $base;
    $headers = ['Content-Type: application/json'];
    if ($token) {
        $headers[] = "Authorization: Bearer $token";
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", array_merge($headers, $extraHeaders)),
        'content' => $body === null ? '' : json_encode($body), 'ignore_errors' => true, 'timeout' => 10,
    ]]);
    $raw = file_get_contents($base . $path, false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0], $m);
    $json = json_decode((string) $raw, true);
    return [(int) $m[1], $json['data'] ?? null, $json['error'] ?? null, $raw];
}

$pass = 0;
$failures = [];
function check(string $name, bool $ok, $info = null): void
{
    global $pass, $failures;
    if ($ok) {
        $pass++;
    } else {
        $failures[] = $name . ($info !== null ? ' :: ' . (is_string($info) ? $info : json_encode($info, JSON_UNESCAPED_UNICODE)) : '');
    }
}
function login(string $phone): string
{
    [, $d] = api('POST', '/auth/otp', ['phone' => $phone]);
    [, $v] = api('POST', '/auth/verify', ['phone' => $phone, 'code' => $d['dev_code']]);
    return $v['token'];
}

// ---------------- public
[$s, $d] = api('GET', '/health');
check('health', $s === 200 && $d['ok'] === true, $s);
[$s, $d] = api('GET', '/config');
check('config charges', $s === 200 && $d['free_delivery_at'] === 199 && $d['delivery_fee'] === 30 && count($d['payment_methods']) === 1 && $d['payment_methods'][0]['id'] === 'cod' && $d['payment_methods'][0]['title'] === 'Pay on delivery', $d);
[$s, $cat] = api('GET', '/catalog');
check('catalog', $s === 200 && count($cat['products']) === 22 && count($cat['categories']) === 8, $s);
$byName = [];
foreach ($cat['products'] as $p) {
    $byName[$p['name']] = $p;
}
$tea = $byName['Tata Tea Gold'];
$munch = $byName['Nestle Munch'];
check('product price', $tea['price'] === 175 && $tea['mrp'] === 190 && $tea['in_stock'] === true && !isset($tea['stock']), $tea);
check('product extras', $tea['stock_left'] === 50 && $tea['note'] === '' && $tea['rating'] === null && $tea['rating_count'] === 0, $tea);
[$s, $d] = api('GET', '/slots');
check('slots', $s === 200 && count($d['slots']) > 0 && $d['slots'][0]['available'] === true, $s);
$slot = $d['slots'][0]['id'];
[$s] = api('GET', '/nope');
check('404', $s === 404);
[$s] = api('DELETE', '/catalog');
check('405', $s === 405);

// ---------------- login
[$s, , $e] = api('POST', '/auth/otp', ['phone' => '12345']);
check('bad phone rejected', $s === 422, $e);
[$s, $d] = api('POST', '/auth/otp', ['phone' => '+91 98765 43210']);
check('otp sent', $s === 200 && strlen($d['dev_code']) === 6, $d);
[$s, , $e] = api('POST', '/auth/verify', ['phone' => '9876543210', 'code' => $d['dev_code'] === '000000' ? '111111' : '000000']);
check('wrong otp', $s === 422 && $e['code'] === 'otp_wrong', $e);
[$s, $v] = api('POST', '/auth/verify', ['phone' => '9876543210', 'code' => $d['dev_code']]);
check('otp verify', $s === 200 && strlen($v['token']) === 64 && $v['customer']['phone'] === '9876543210', $v);
$tok = $v['token'];
[$s, , $e] = api('POST', '/auth/verify', ['phone' => '9876543210', 'code' => $d['dev_code']]);
check('otp single use', $s === 422, $e);
[$s] = api('GET', '/me');
check('me needs login', $s === 401);
[$s, $d] = api('GET', '/me', null, $tok);
check('me', $s === 200 && $d['phone'] === '9876543210');
[$s, $d] = api('GET', '/me', null, null, ["X-Auth-Token: $tok"]);
check('fallback auth header', $s === 200, $s);
// otp rate limit: 1 used above + 4 more allowed, the 6th is refused
for ($i = 0; $i < 4; $i++) {
    api('POST', '/auth/otp', ['phone' => '9000000001']);
}
api('POST', '/auth/otp', ['phone' => '9000000001']);
[$s] = api('POST', '/auth/otp', ['phone' => '9000000001']);
check('otp rate limit', $s === 429, $s);

// ---------------- addresses
[$s, , $e] = api('POST', '/addresses', ['label' => 'Home'], $tok);
check('address needs line', $s === 422, $e);
[$s, $addr] = api('POST', '/addresses', ['label' => 'Home', 'line' => '12 MG Road, Pune 411001', 'lat' => 18.5204303, 'lng' => 73.8567437], $tok);
check('address add with map pin', $s === 200 && $addr['id'] > 0 && abs($addr['lat'] - 18.5204303) < 1e-6 && abs($addr['lng'] - 73.8567437) < 1e-6, $addr);
[$s, , $e] = api('POST', '/addresses', ['label' => 'X', 'line' => 'Y', 'lat' => 123, 'lng' => 1], $tok);
check('bad latitude rejected', $s === 422, $e);

// ---------------- orders
$order = fn(array $extra = []) => array_merge([
    'items' => [['product_id' => $tea['id'], 'qty' => 2, 'price' => 1]], // price from the app is ignored
    'address_id' => $addr['id'], 'slot' => $slot, 'payment_method' => 'cod', 'tip' => 20, 'note' => 'Ring twice',
], $extra);
[$s, $o] = api('POST', '/orders', $order(), $tok);
check('order placed', $s === 200 && $o['status'] === 'placed' && preg_match('/^PTC\d+$/', $o['number']), $o);
check('order keeps map pin', abs($o['address']['lat'] - 18.5204303) < 1e-6, $o['address']);
check('server pricing', $o['bill']['items'] === 350 && $o['bill']['delivery'] === 0 && $o['bill']['handling'] === 4 && $o['bill']['tip'] === 20 && $o['bill']['total'] === 374, $o['bill']);
[, $cat2] = api('GET', '/catalog');
$tea2 = array_values(array_filter($cat2['products'], fn($p) => $p['id'] === $tea['id']))[0];
check('stock reduced', $tea2['max_qty'] === 48, $tea2);

[$s, $o2] = api('POST', '/orders', $order(['items' => [['product_id' => $munch['id'], 'qty' => 1]], 'tip' => 0]), $tok);
check('small cart charges', $s === 200 && $o2['bill']['total'] === 64 && $o2['bill']['small_cart'] === 20 && $o2['bill']['delivery'] === 30, $o2['bill'] ?? $o2);

[$s, , $e] = api('POST', '/orders', $order(['items' => [['product_id' => $tea['id'], 'qty' => 99]]]), $tok);
check('out of stock', $s === 409 && $e['code'] === 'out_of_stock', $e);
[, $cat3] = api('GET', '/catalog');
$tea3 = array_values(array_filter($cat3['products'], fn($p) => $p['id'] === $tea['id']))[0];
check('failed order leaves stock', $tea3['max_qty'] === 48, $tea3);
[$s, , $e] = api('POST', '/orders', $order(['slot' => '2000-01-01@8']), $tok);
check('bad slot', $s === 422 && $e['code'] === 'slot_gone', $e);
[$s, , $e] = api('POST', '/orders', $order(['tip' => 37]), $tok);
check('bad tip', $s === 422, $e);
[$s, , $e] = api('POST', '/orders', $order(['payment_method' => 'card']), $tok);
check('bad payment', $s === 422, $e);
[$s, , $e] = api('POST', '/orders', $order(['items' => []]), $tok);
check('empty cart', $s === 422, $e);
[$s, , $e] = api('POST', '/orders', $order(['items' => [['product_id' => 99999, 'qty' => 1]]]), $tok);
check('unknown product', $s === 409 && $e['code'] === 'unavailable', $e);

// another customer cannot see or use this customer's things
$tok2 = login('9123456780');
[$s] = api('GET', '/orders/' . $o['id'], null, $tok2);
check('order privacy', $s === 404, $s);
[$s, , $e] = api('POST', '/orders', $order(), $tok2);
check('address privacy', $s === 422, $e);
[$s, $list] = api('GET', '/orders', null, $tok2);
check('own order list', $s === 200 && count($list['orders']) === 0);

// customer cancel restores stock
[$s, $c] = api('POST', '/orders/' . $o2['id'] . '/cancel', ['reason' => 'Changed my mind'], $tok);
check('customer cancel', $s === 200 && $c['status'] === 'cancelled', $c);
[, $cat4] = api('GET', '/catalog');
$m4 = array_values(array_filter($cat4['products'], fn($p) => $p['id'] === $munch['id']))[0];
check('cancel restores stock', $m4['max_qty'] === 50, $m4);

// ---------------- admin
[$s] = api('GET', '/admin/dashboard', null, $tok);
check('customer token is not admin', $s === 401, $s);
[$s, , $e] = api('POST', '/admin/login', ['username' => 'owner', 'password' => 'wrong-pass']);
check('admin wrong password', $s === 401, $e);
[$s, $a] = api('POST', '/admin/login', ['username' => 'owner', 'password' => 'owner12345']);
check('admin login', $s === 200 && strlen($a['token']) === 64, $a);
$at = $a['token'];
[$s, $dash] = api('GET', '/admin/dashboard', null, $at);
check('dashboard', $s === 200 && $dash['open_total'] === 1 && $dash['orders_today'] === 1, $dash);
[$s, $ol] = api('GET', '/admin/orders?status=open', null, $at);
check('admin order list', $s === 200 && count($ol['orders']) === 1 && $ol['orders'][0]['customer']['phone'] === '9876543210', $ol);
[$s, , $e] = api('POST', "/admin/orders/{$o['id']}/status", ['status' => 'delivered'], $at);
check('cannot skip steps', $s === 409 && $e['code'] === 'bad_transition', $e);
foreach (['confirmed', 'packed', 'out_for_delivery'] as $st) {
    [$s, $od] = api('POST', "/admin/orders/{$o['id']}/status", ['status' => $st], $at);
    check("status $st", $s === 200 && $od['status'] === $st, $od);
}
[$s, , $e] = api('POST', "/orders/{$o['id']}/cancel", [], $tok);
check('customer cannot cancel when out', $s === 409, $e);
[$s, $od] = api('PATCH', "/admin/orders/{$o['id']}", ['delivery_partner' => 'Ravi 98200 00000', 'admin_note' => 'Fragile'], $at);
check('assign partner', $s === 200 && $od['delivery_partner'] === 'Ravi 98200 00000', $od);
[$s, $od] = api('POST', "/admin/orders/{$o['id']}/status", ['status' => 'delivered'], $at);
check('delivered marks paid', $s === 200 && $od['status'] === 'delivered' && $od['payment_status'] === 'paid' && count($od['events']) === 5, $od);
[$s, , $e] = api('POST', "/orders/{$o2['id']}/ratings", ['product_id' => $munch['id'], 'stars' => 5], $tok);
check('cannot rate undelivered order', $s === 409, $e);
[$s, $rated] = api('POST', "/orders/{$o['id']}/ratings", ['product_id' => $tea['id'], 'stars' => 4], $tok);
check('rate delivered item', $s === 200 && $rated['items'][0]['my_rating'] === 4, $rated['items'] ?? $rated);
api('POST', "/orders/{$o['id']}/ratings", ['product_id' => $tea['id'], 'stars' => 5], $tok);
[, $catR] = api('GET', '/catalog');
$teaR = array_values(array_filter($catR['products'], fn($p) => $p['id'] === $tea['id']))[0];
check('rating updated not duplicated', $teaR['rating'] === 5 || $teaR['rating'] === 5.0, $teaR);
check('rating count', $teaR['rating_count'] === 1, $teaR);
[$s, , $e] = api('POST', "/orders/{$o['id']}/ratings", ['product_id' => $munch['id'], 'stars' => 3], $tok);
check('cannot rate item not in order', $s === 422, $e);
[$s, , $e] = api('POST', "/orders/{$o['id']}/ratings", ['product_id' => $tea['id'], 'stars' => 9], $tok);
check('stars range', $s === 422, $e);
[$s] = api('POST', "/orders/{$o['id']}/ratings", ['product_id' => $tea['id'], 'stars' => 3], $tok2);
check('other customer cannot rate', $s === 404 || $s === 401, $s);
[$s, $mine] = api('GET', "/orders/{$o['id']}", null, $tok);
check('customer sees status', $s === 200 && $mine['status'] === 'delivered' && $mine['delivery_partner'] === 'Ravi 98200 00000' && !isset($mine['admin_note']), $mine);

// products
[$s, $pl] = api('GET', '/admin/products', null, $at);
check('admin products', $s === 200 && count($pl['products']) === 22 && isset($pl['products'][0]['stock']), $s);
$catId = $pl['categories'][0]['id'];
[$s, $np] = api('POST', '/admin/products', ['sku' => 'new-1', 'name' => 'Test Product', 'category_id' => $catId, 'price' => 49.5, 'mrp' => 60, 'stock' => 10, 'note' => 'Fresh stock every week'], $at);
check('product create', $s === 200 && $np['sku'] === 'NEW-1' && $np['price'] === 49.5 && $np['stock'] === 10 && $np['note'] === 'Fresh stock every week', $np);
[$s, , $e] = api('POST', '/admin/products', ['sku' => 'NEW-1', 'name' => 'Dupe', 'category_id' => $catId, 'price' => 5], $at);
check('duplicate sku', $s === 422, $e);
[$s, , $e] = api('PATCH', "/admin/products/{$np['id']}", ['price' => 70], $at);
check('mrp below price rejected', $s === 422, $e);
[$s, $up] = api('PATCH', "/admin/products/{$np['id']}", ['stock' => 0, 'active' => false], $at);
check('product update', $s === 200 && $up['stock'] === 0 && $up['active'] === false, $up);
[, $cat5] = api('GET', '/catalog');
check('inactive hidden', !in_array($np['id'], array_column($cat5['products'], 'id'), true));
[$s, $imp] = api('POST', '/admin/products/import', ['rows' => [
    ['sku' => 'BEV-0001', 'name' => 'Tata Tea Gold', 'category' => 'Beverages', 'price' => '₹170', 'mrp' => '190'],
    ['sku' => 'IMP-1', 'name' => 'Imported', 'category' => 'Fresh Category', 'price' => '25', 'stock' => '7', 'note' => 'Imported note'],
    ['sku' => 'IMP-2', 'name' => 'Bad price', 'category' => 'Beverages', 'price' => 'abc'],
]], $at);
check('import', $s === 200 && $imp['created'] === 1 && $imp['updated'] === 1 && $imp['error_count'] === 1, $imp);
[, $pl2] = api('GET', '/admin/products', null, $at);
$teaAfter = array_values(array_filter($pl2['products'], fn($p) => $p['sku'] === 'BEV-0001'))[0];
check('import updated price', $teaAfter['price'] === 170, $teaAfter);
$impAfter = array_values(array_filter($pl2['products'], fn($p) => $p['sku'] === 'IMP-1'))[0];
check('import note', $impAfter['note'] === 'Imported note', $impAfter);
check('import made category', in_array('Fresh Category', array_column($pl2['categories'], 'name'), true));

// delete
[$s, $pl3] = api('GET', '/admin/products', null, $at);
$byId = array_column($pl3['products'], null, 'id');
check('can_delete flags', $byId[$tea['id']]['can_delete'] === false && $byId[$np['id']]['can_delete'] === true, [$byId[$tea['id']]['can_delete'] ?? null, $byId[$np['id']]['can_delete'] ?? null]);
[$s, , $e] = api('DELETE', "/admin/products/{$tea['id']}", null, $at);
check('ordered product cannot be deleted', $s === 409 && $e['code'] === 'has_orders', $e);
[$s] = api('DELETE', "/admin/products/{$np['id']}", null, $at);
[$s2] = api('PATCH', "/admin/products/{$np['id']}", ['stock' => 1], $at);
check('product deleted', $s === 200 && $s2 === 404, [$s, $s2]);
$imp1 = array_values(array_filter($pl3['products'], fn($p) => $p['sku'] === 'IMP-1'))[0];
[$s, $bk] = api('POST', '/admin/products/bulk', ['action' => 'hide', 'ids' => [$imp1['id'], $munch['id']]], $at);
check('bulk hide', $s === 200 && $bk['done'] === 2, $bk);
[, $cat6] = api('GET', '/catalog');
check('bulk hidden not in shop', !in_array($munch['id'], array_column($cat6['products'], 'id'), true));
[$s, $bk] = api('POST', '/admin/products/bulk', ['action' => 'delete', 'ids' => [$imp1['id'], $tea['id'], $munch['id']]], $at);
check('bulk delete skips ordered', $s === 200 && $bk['done'] === 1 && count($bk['skipped']) === 2, $bk);
[$s, , $e] = api('POST', '/admin/products/bulk', ['action' => 'explode', 'ids' => [1]], $at);
check('bulk bad action', $s === 422, $e);
api('POST', '/admin/products/bulk', ['action' => 'show', 'ids' => [$munch['id']]], $at);

// categories
[$s, $nc] = api('POST', '/admin/categories', ['name' => 'Frozen', 'emoji' => '🧊'], $at);
check('category create', $s === 200 && $nc['name'] === 'Frozen', $nc);
[$s, , $e] = api('DELETE', "/admin/categories/$catId", null, $at);
check('category in use', $s === 409, $e);
[$s] = api('DELETE', "/admin/categories/{$nc['id']}", null, $at);
check('category delete', $s === 200);

// settings
[$s, , $e] = api('PUT', '/admin/settings', ['open_hour' => 21, 'close_hour' => 22, 'slot_hours' => 2], $at);
check('settings validation', $s === 422, $e);
[$s, $st] = api('PUT', '/admin/settings', ['delivery_fee' => 25, 'tips' => [10, 20], 'accepting_orders' => false, 'store_message' => 'Closed for Diwali'], $at);
check('settings save', $s === 200 && $st['settings']['delivery_fee'] === 25 && $st['settings']['tips'] === [10, 20], $st);
[$s, , $e] = api('POST', '/orders', $order(['tip' => 0]), $tok);
check('closed store refuses orders', $s === 409 && $e['message'] === 'Closed for Diwali', $e);
api('PUT', '/admin/settings', ['accepting_orders' => true], $at);

// online UPI
[$s, $cfg] = api('GET', '/config');
check('upi online off by default', !in_array('upi_online', array_column($cfg['payment_methods'], 'id'), true) && $cfg['upi_id'] === '', $cfg['payment_methods']);
[$s, , $e] = api('PUT', '/admin/settings', ['upi_online_enabled' => true], $at);
check('upi online needs an id', $s === 422, $e);
[$s, , $e] = api('PUT', '/admin/settings', ['upi_id' => 'not a upi'], $at);
check('bad upi id rejected', $s === 422, $e);
[$s] = api('PUT', '/admin/settings', ['upi_online_enabled' => true, 'upi_id' => 'ParshwaTrading@OKICICI', 'upi_name' => 'Parshwa Trading Co'], $at);
[$s, $cfg] = api('GET', '/config');
check('upi online on', in_array('upi_online', array_column($cfg['payment_methods'], 'id'), true) && $cfg['upi_id'] === 'parshwatrading@okicici' && $cfg['upi_name'] === 'Parshwa Trading Co', $cfg);
[$s, $ou] = api('POST', '/orders', $order(['payment_method' => 'upi_online', 'tip' => 0, 'items' => [['product_id' => $munch['id'], 'qty' => 2]]]), $tok);
check('order with online upi', $s === 200 && $ou['payment_method'] === 'upi_online' && $ou['payment_status'] === 'pending' && $ou['payment_ref'] === '', $ou);
[$s, , $e] = api('POST', "/orders/{$ou['id']}/payment-ref", ['ref' => '12'], $tok);
check('short utr rejected', $s === 422, $e);
[$s, $ou2] = api('POST', "/orders/{$ou['id']}/payment-ref", ['ref' => '4123 5678 9012'], $tok);
check('utr saved', $s === 200 && $ou2['payment_ref'] === '412356789012' && $ou2['payment_status'] === 'pending', $ou2);
[$s, , $e] = api('POST', "/orders/{$o['id']}/payment-ref", ['ref' => '412356789012'], $tok);
check('utr only for online upi', $s === 409, $e);
[, $ol2] = api('GET', '/admin/orders?status=open', null, $at);
$row = array_values(array_filter($ol2['orders'], fn($x) => $x['id'] === $ou['id']))[0];
check('admin sees utr', $row['payment_ref'] === '412356789012', $row);
[$s, $paid] = api('PATCH', "/admin/orders/{$ou['id']}", ['payment_status' => 'paid'], $at);
check('admin marks paid', $s === 200 && $paid['payment_status'] === 'paid', $paid);
[$s, , $e] = api('POST', "/orders/{$ou['id']}/payment-ref", ['ref' => '999999999999'], $tok);
check('no utr after paid', $s === 409, $e);
api('POST', "/orders/{$ou['id']}/cancel", [], $tok);

// ---------------- phase 1 admin modules
$staff = function (string $u, string $role, array $extra = []) use ($at) {
    [$s, $d, $e] = api('POST', '/admin/staff', array_merge(['username' => $u, 'name' => ucfirst($u), 'role' => $role, 'password' => 'pass12345'], $extra), $at);
    return [$s, $d, $e];
};
[$s, $mgr] = $staff('manny', 'manager');
check('staff create manager', $s === 200 && $mgr['role'] === 'manager', $mgr);
[$s, $pk] = $staff('packy', 'packer');
[$s, $dl] = $staff('ravi', 'delivery', ['phone' => '9820000000', 'vehicle' => 'MH12 AB 1234']);
check('staff create delivery', $s === 200 && $dl['vehicle'] === 'MH12 AB 1234', $dl);
[$s, , $e] = $staff('ravi', 'packer');
check('duplicate username', $s === 422, $e);
[$s, , $e] = $staff('weak', 'packer', ['password' => '123']);
check('weak staff password', $s === 422, $e);
$tokOf = fn($u) => api('POST', '/admin/login', ['username' => $u, 'password' => 'pass12345'])[1]['token'] ?? null;
$pt = $tokOf('packy'); $dt = $tokOf('ravi'); $mt = $tokOf('manny');
check('staff can log in', strlen((string) $pt) === 64 && strlen((string) $dt) === 64 && strlen((string) $mt) === 64);
[$s] = api('GET', '/admin/products', null, $pt);
check('packer cannot open products', $s === 403, $s);
[$s] = api('GET', '/admin/staff', null, $mt);
check('manager cannot manage staff', $s === 403, $s);
[$s] = api('GET', '/admin/orders', null, $dt);
check('delivery cannot list all orders', $s === 403, $s);
[$s] = api('GET', '/admin/settings', null, $mt);
check('manager cannot open settings', $s === 403, $s);
[$s, $me] = api('GET', '/admin/me', null, $dt);
check('me shows role', $s === 200 && $me['role'] === 'delivery', $me);

// products with GST for the invoice
[, $plist] = api('GET', '/admin/products', null, $at);
$gp = array_values(array_filter($plist['products'], fn($p) => $p['active'] && $p['stock'] > 5))[0];
[$s, $gp2] = api('PATCH', "/admin/products/{$gp['id']}", ['hsn' => '0713', 'gst_rate' => 5], $at);
check('product gst', $s === 200 && $gp2['hsn'] === '0713' && $gp2['gst_rate'] == 5, $gp2);
[$s, , $e] = api('PATCH', "/admin/products/{$gp['id']}", ['gst_rate' => 7], $at);
check('bad gst rate', $s === 422, $e);

// two COD orders for delivery
[, $sl] = api('GET', '/slots');
$mk = fn() => api('POST', '/orders', $order(['payment_method' => 'cod', 'tip' => 0, 'slot' => $sl['slots'][0]['id'], 'items' => [['product_id' => $gp['id'], 'qty' => 2]]]), $tok)[1];
$c1 = $mk(); $c2 = $mk();
check('cod orders placed', isset($c1['id'], $c2['id']), [$c1, $c2]);
[$s, , $e] = api('POST', "/admin/orders/{$c1['id']}/status", ['status' => 'cancelled'], $pt);
check('packer cannot cancel', $s === 403, $e);
[$s, $bk] = api('POST', '/admin/orders/bulk', ['ids' => [$c1['id'], $c2['id']], 'status' => 'confirmed'], $pt);
check('packer bulk accept', $s === 200 && $bk['done'] === 2, $bk);
[$s, $pick] = api('GET', '/admin/picking?date=' . $sl['slots'][0]['date'], null, $pt);
$pickRow = array_values(array_filter($pick['items'], fn($i) => $i['product_id'] === $gp['id']))[0] ?? null;
check('picking list totals', $s === 200 && $pickRow && $pickRow['qty'] >= 4 && $pickRow['orders'] >= 2, $pick);
[$s, $bk] = api('POST', '/admin/orders/bulk', ['ids' => [$c1['id'], $c2['id']], 'status' => 'packed'], $pt);
check('packer bulk pack', $s === 200 && $bk['done'] === 2, $bk);
[$s, , $e] = api('POST', '/admin/orders/bulk', ['ids' => [$c1['id']], 'status' => 'out_for_delivery'], $pt);
check('packer cannot send out', $s === 403, $e);
[$s, $as] = api('POST', "/admin/orders/{$c1['id']}/assign", ['partner_id' => $dl['id']], $at);
check('assign partner', $s === 200 && $as['partner_id'] === $dl['id'] && str_contains($as['delivery_partner'], 'Ravi'), $as);
[$s, $bk] = api('POST', '/admin/orders/bulk', ['ids' => [$c2['id']], 'status' => 'out_for_delivery', 'partner_id' => $dl['id']], $at);
check('bulk send out with partner', $s === 200 && $bk['done'] === 1, $bk);
[$s, $md] = api('GET', '/admin/my-deliveries', null, $dt);
check('partner gets company UPI for the QR', ($md['upi']['id'] ?? '') === 'parshwatrading@okicici', $md['upi'] ?? null);
check('partner sees own orders', $s === 200 && count($md['orders']) === 2, $md);
[$s] = api('POST', "/admin/my-deliveries/{$ou['id']}/start", [], $dt);
check('partner cannot touch others', $s === 404, $s);
[$s, $st] = api('POST', "/admin/my-deliveries/{$c1['id']}/start", [], $dt);
check('partner starts delivery', $s === 200 && $st['status'] === 'out_for_delivery', $st);
[$s, , $e] = api('POST', "/admin/my-deliveries/{$c1['id']}/delivered", [], $dt);
check('partner must say how paid', $s === 422, $e);
[$s, $dv] = api('POST', "/admin/my-deliveries/{$c1['id']}/delivered", ['collected' => 'cash'], $dt);
check('partner delivered cash', $s === 200 && $dv['status'] === 'delivered' && $dv['payment_status'] === 'paid' && $dv['collected_method'] === 'cash', $dv);
[$s, $dv2] = api('POST', "/admin/my-deliveries/{$c2['id']}/delivered", ['collected' => 'upi'], $dt);
check('partner delivered upi', $s === 200 && $dv2['collected_method'] === 'upi', $dv2);
[$s, $col] = api('GET', '/admin/collections?date=' . date('Y-m-d'), null, $mt);
$rp = array_values(array_filter($col['partners'], fn($p) => $p['partner_id'] === $dl['id']))[0] ?? null;
check('collections per partner', $s === 200 && $rp && (float) $rp['cash'] === (float) $c1['bill']['total'] && (float) $rp['upi'] === (float) $c2['bill']['total'] && (float) $rp['cash_to_settle'] === (float) $c1['bill']['total'], $col);
[$s, $set] = api('POST', '/admin/collections/settle', ['partner_id' => $dl['id'], 'date' => date('Y-m-d')], $mt);
[, $col2] = api('GET', '/admin/collections?date=' . date('Y-m-d'), null, $mt);
$rp2 = array_values(array_filter($col2['partners'], fn($p) => $p['partner_id'] === $dl['id']))[0];
check('cash settled', $s === 200 && (float) $set['settled'] === (float) $c1['bill']['total'] && (float) $rp2['cash_to_settle'] == 0, [$set, $rp2]);
[$s, $inv] = api('GET', "/admin/orders/{$c1['id']}/invoice", null, $pt);
$line = $inv['lines'][0];
$gross = $gp['price'] * 2;
check('invoice gst split', $s === 200 && $line['hsn'] === '0713' && abs($line['taxable'] + $line['cgst'] + $line['sgst'] - $gross) < 0.02 && abs($line['taxable'] - $gross / 1.05) < 0.02, $inv);
check('invoice header', $inv['invoice_no'] === $c1['number'] && $inv['customer']['phone'] === '9876543210', $inv);
[$s, $act] = api('GET', '/admin/activity', null, $mt);
$sums = implode(' | ', array_column($act['entries'], 'summary'));
check('activity log', $s === 200 && str_contains($sums, 'delivered') && str_contains($sums, 'Assigned') && str_contains($sums, 'Ravi') && str_contains($sums, 'hsn'), $sums);
[$s, , $e] = api('PATCH', '/admin/staff/' . $a['admin']['id'], ['role' => 'manager'], $at);
check('owner cannot demote self', $s === 422, $e);
[$s] = api('PATCH', "/admin/staff/{$dl['id']}", ['active' => false], $at);
[$s2] = api('GET', '/admin/my-deliveries', null, $dt);
check('switched-off staff logged out', $s === 200 && $s2 === 401, [$s, $s2]);
[$s] = api('POST', '/admin/login', ['username' => 'ravi', 'password' => 'pass12345']);
check('switched-off staff cannot log in', $s === 401, $s);

// ---------------- phase 2: stock, brands & units, areas, sync
[, $plist2] = api('GET', '/admin/products', null, $at);
$sp = array_values(array_filter($plist2['products'], fn($p) => $p['active'] && $p['stock'] > 5 && $p['stock'] < 1000))[0];
[$s, $r1] = api('POST', '/admin/stock', ['product_id' => $sp['id'], 'reason' => 'purchase', 'qty' => 20, 'ref' => 'INV-778', 'note' => 'From supplier'], $at);
check('stock received', $s === 200 && $r1['stock'] === $sp['stock'] + 20, $r1);
[$s, , $e] = api('POST', '/admin/stock', ['product_id' => $sp['id'], 'reason' => 'damage', 'qty' => 99999], $at);
check('damage more than stock refused', $s === 422, $e);
[$s, $r2] = api('POST', '/admin/stock', ['product_id' => $sp['id'], 'reason' => 'damage', 'qty' => 3, 'note' => 'Torn bags'], $at);
check('damage recorded', $s === 200 && $r2['stock'] === $sp['stock'] + 17, $r2);
[$s, $r3] = api('POST', '/admin/stock', ['product_id' => $sp['id'], 'reason' => 'count', 'qty' => 40], $at);
check('stock count sets exact', $s === 200 && $r3['stock'] === 40, $r3);
[$s, , $e] = api('POST', '/admin/stock', ['product_id' => $sp['id'], 'reason' => 'gift', 'qty' => 1], $at);
check('bad stock reason', $s === 422, $e);
[$s] = api('POST', '/admin/stock', ['product_id' => $sp['id'], 'reason' => 'purchase', 'qty' => 1], $pt);
check('packer cannot change stock', $s === 403, $s);
[$s, $mv] = api('GET', '/admin/stock/moves?product_id=' . $sp['id'], null, $at);
$reasons = array_column($mv['moves'], 'reason');
check('stock history', $s === 200 && in_array('purchase', $reasons, true) && in_array('damage', $reasons, true) && in_array('count', $reasons, true) && $mv['moves'][0]['balance'] === 40, $mv['moves'][0] ?? $mv);
[$s, $allmv] = api('GET', '/admin/stock/moves?reason=sale', null, $at);
check('orders recorded as sales', $s === 200 && count($allmv['moves']) > 0 && $allmv['moves'][0]['change'] < 0 && str_starts_with($allmv['moves'][0]['ref'], 'PTC'), $allmv['moves'][0] ?? $allmv);
[$s, , ] = api('GET', '/admin/stock/moves?reason=cancel', null, $at);
[$s, $cmv] = api('GET', '/admin/stock/moves?reason=cancel', null, $at);
check('cancellations recorded', count($cmv['moves']) > 0 && $cmv['moves'][0]['change'] > 0, $cmv);
api('PATCH', "/admin/products/{$sp['id']}", ['stock' => 45], $at);
[, $mv2] = api('GET', '/admin/stock/moves?product_id=' . $sp['id'], null, $at);
check('product edit recorded', $mv2['moves'][0]['reason'] === 'adjust' && $mv2['moves'][0]['change'] === 5, $mv2['moves'][0]);
[$s, $stk] = api('GET', '/admin/stock', null, $at);
check('stock page', $s === 200 && count($stk['products']) > 0 && $stk['total_value'] > 0, $s);

[$s, $bl] = api('GET', '/admin/brands', null, $at);
check('brands and units lists', $s === 200 && is_array($bl['brands']) && count($bl['units']) >= 0, $bl);
[$s, $nb] = api('POST', '/admin/brands', ['name' => 'Fortune'], $at);
check('brand add', $s === 200 && $nb['name'] === 'Fortune', $nb);
[$s, , $e] = api('POST', '/admin/brands', ['name' => 'Fortune'], $at);
check('brand duplicate', $s === 422, $e);
api('PATCH', "/admin/products/{$sp['id']}", ['brand' => 'Fortune'], $at);
[$s, $rb] = api('PATCH', "/admin/brands/{$nb['id']}", ['name' => 'Fortune Foods'], $at);
[, $plist3] = api('GET', '/admin/products', null, $at);
$spAfter = array_values(array_filter($plist3['products'], fn($p) => $p['id'] === $sp['id']))[0];
check('brand rename updates products', $s === 200 && $spAfter['brand'] === 'Fortune Foods', $spAfter);
[$s, , $e] = api('DELETE', "/admin/brands/{$nb['id']}", null, $at);
check('brand in use not deleted', $s === 409, $e);
[$s, $un] = api('POST', '/admin/units', ['code' => 'dozen', 'name' => 'Dozen'], $at);
check('unit add', $s === 200 && in_array('dozen', array_column($un['units'], 'code'), true), $un);
[$s, , $e] = api('POST', '/admin/units', ['code' => '12 x'], $at);
check('bad unit', $s === 422, $e);

[$s, $ar] = api('POST', '/admin/areas', ['name' => 'Pune City', 'pincodes' => '411001, 411002 411003', 'delivery_fee' => 15, 'min_order' => 100], $at);
check('area add', $s === 200 && count($ar['pincodes']) === 3 && $ar['delivery_fee'] === 15, $ar);
[$s, , $e] = api('POST', '/admin/areas', ['name' => 'Clash', 'pincodes' => '411002'], $at);
check('pin in two areas refused', $s === 422, $e);
[$s, , $e] = api('POST', '/admin/areas', ['name' => 'Bad', 'pincodes' => '1234'], $at);
check('bad pin refused', $s === 422, $e);
api('PUT', '/admin/settings', ['areas_enabled' => true], $at);
[$s, $cp] = api('GET', '/check-pin?pin=411002');
[$s2, $cp2] = api('GET', '/check-pin?pin=560001');
check('check pin', $cp['ok'] === true && $cp['area'] === 'Pune City' && $cp2['ok'] === false, [$cp, $cp2]);
[, $cfgA] = api('GET', '/config');
check('areas in config', count($cfgA['areas']) === 1 && $cfgA['areas'][0]['delivery_fee'] === 15, $cfgA['areas']);
[$s, , $e] = api('POST', '/addresses', ['label' => 'Far', 'line' => 'MG Road, Bengaluru', 'pincode' => '560001'], $tok);
check('address outside areas refused', $s === 422 && $e['code'] === 'no_delivery', $e);
[$s, $inArea] = api('POST', '/addresses', ['label' => 'Office', 'line' => 'Camp, Pune', 'pincode' => '411001'], $tok);
check('address inside area', $s === 200 && $inArea['pincode'] === '411001', $inArea);
[$s, $oldAddrOrder] = api('POST', '/orders', $order(['address_id' => $addr['id'], 'tip' => 0, 'payment_method' => 'cod']), $tok);
check('PIN read from older address text', $s === 200, $oldAddrOrder);
if ($s === 200) {
    api('POST', "/orders/{$oldAddrOrder['id']}/cancel", [], $tok);
}
$cheap = array_values(array_filter($plist3['products'], fn($p) => $p['active'] && $p['price'] < 60 && $p['stock'] > 5))[0];
[$s, , $e] = api('POST', '/orders', $order(['address_id' => $inArea['id'], 'tip' => 0, 'payment_method' => 'cod', 'items' => [['product_id' => $cheap['id'], 'qty' => 1]]]), $tok);
check('area minimum order', $s === 422 && $e['code'] === 'min_order', $e);
$mid = array_values(array_filter($plist3['products'], fn($p) => $p['active'] && $p['price'] >= 100 && $p['price'] < 199 && $p['stock'] > 5))[0] ?? null;
if ($mid) {
    [$s, $ao] = api('POST', '/orders', $order(['address_id' => $inArea['id'], 'tip' => 0, 'payment_method' => 'cod', 'items' => [['product_id' => $mid['id'], 'qty' => 1]]]), $tok);
    check('area delivery fee used', $s === 200 && $ao['bill']['delivery'] === 15, $ao['bill'] ?? $ao);
    api('POST', "/orders/{$ao['id']}/cancel", [], $tok);
}
api('PUT', '/admin/settings', ['areas_enabled' => false], $at);
[$s, , $e] = api('POST', '/admin/sadms-sync', ['dry_run' => true], $at);
check('sync without SADMS connected', $s === 409 && $e['code'] === 'not_configured', $e);
[$s] = api('POST', '/admin/sadms-sync', ['dry_run' => true], $mt);
check('sync is owner only', $s === 403, $s);

// ---------------- phase 3: reports, charts, customer details
$todayD = date('Y-m-d');
[, $allO] = api('GET', '/admin/orders?status=', null, $at);
$live = array_filter($allO['orders'], fn($o) => $o['status'] !== 'cancelled');
$liveTotal = round(array_sum(array_map(fn($o) => (float) $o['total'], $live)), 2);
$delivered = array_filter($allO['orders'], fn($o) => $o['status'] === 'delivered');
[$s, $rep] = api('GET', "/admin/reports?from=$todayD&to=$todayD", null, $mt);
check('report totals', $s === 200 && $rep['summary']['orders'] === count($live) && abs($rep['summary']['total'] - $liveTotal) < 0.01, [$rep['summary'] ?? $rep, $liveTotal]);
check('report by day', count($rep['by_day']) === 1 && abs($rep['by_day'][0]['total'] - $rep['summary']['total']) < 0.01 && $rep['by_day'][0]['orders'] === count($live), $rep['by_day']);
check('report by hour', count($rep['by_hour']) === 24 && array_sum(array_column($rep['by_hour'], 'orders')) === count($live), $rep['by_hour']);
$prodSum = round(array_sum(array_column($rep['products'], 'sales')), 2);
$catSum = round(array_sum(array_column($rep['categories'], 'sales')), 2);
check('report products & categories add up', abs($prodSum - $rep['summary']['items']) < 0.01 && abs($catSum - $rep['summary']['items']) < 0.01, [$prodSum, $catSum, $rep['summary']['items']]);
$gstSum = round(array_sum(array_column($rep['gst'], 'total')), 2);
$g5 = array_values(array_filter($rep['gst'], fn($g) => (float) $g['rate'] === 5.0))[0] ?? null;
check('report gst', abs($gstSum - $rep['summary']['items']) < 0.01 && $g5 && abs($g5['taxable'] + $g5['cgst'] + $g5['sgst'] - $g5['total']) < 0.02 && abs($g5['cgst'] - $g5['sgst']) < 0.02, $rep['gst']);
$h0713 = array_values(array_filter($rep['hsn'], fn($h) => $h['hsn'] === '0713'))[0] ?? null;
check('report hsn', $h0713 && (float) $h0713['rate'] === 5.0 && $h0713['qty'] >= 2, $rep['hsn']);
check('report payments add up', abs(array_sum(array_column($rep['payments'], 'total')) - $rep['summary']['total']) < 0.01, $rep['payments']);
[$s, $repD] = api('GET', "/admin/reports?from=$todayD&to=$todayD&basis=delivered", null, $at);
check('report delivered only', $s === 200 && $repD['summary']['orders'] === count($delivered) && $repD['basis'] === 'delivered', $repD['summary']);
$weekAgo = date('Y-m-d', strtotime('-6 days'));
[$s, $repW] = api('GET', "/admin/reports?from=$todayD&to=$weekAgo", null, $at);
check('report range swapped & gap days', $s === 200 && $repW['from'] === $weekAgo && count($repW['by_day']) === 7 && $repW['by_day'][0]['orders'] === 0, $repW['by_day'] ?? $repW);
[$s, , $e] = api('GET', '/admin/reports?from=2026-02-30', null, $at);
check('report bad date', $s === 422, $e);
[$s, , $e] = api('GET', '/admin/reports?from=2020-01-01&to=2026-01-01', null, $at);
check('report range limit', $s === 422, $e);
[$s] = api('GET', '/admin/reports', null, $pt);
check('packer cannot see reports', $s === 403, $s);
[$s, $chs] = api('GET', '/admin/dashboard/charts', null, $mt);
check('dashboard charts', $s === 200 && count($chs['days']) === 30 && end($chs['days'])['date'] === $todayD && abs(end($chs['days'])['total'] - $liveTotal) < 0.01 && count($chs['hours']) === 24 && count($chs['top_products']) >= 1, $chs);
[$s] = api('GET', '/admin/dashboard/charts', null, $pt);
check('packer cannot see charts', $s === 403, $s);
[$s] = api('GET', '/admin/dashboard', null, $pt);
check('packer still sees dashboard', $s === 200, $s);
[, $cl0] = api('GET', '/admin/customers?q=9876543210', null, $at);
$cid = $cl0['customers'][0]['id'];
[$s, $cd] = api('GET', "/admin/customers/$cid", null, $mt);
$spentDel = round(array_sum(array_map(fn($o) => (float) $o['total'], array_filter($cd['orders'] ?? [], fn($o) => $o['status'] === 'delivered'))), 2);
check('customer detail', $s === 200 && $cd['customer']['phone'] === '9876543210' && count($cd['orders']) >= 3 && abs($cd['stats']['spent'] - $spentDel) < 0.01 && $cd['stats']['spent'] == $cl0['customers'][0]['spent'] && count($cd['addresses']) >= 1 && count($cd['top_products']) >= 1, $cd);
check('customer detail order count', $cd['stats']['orders'] === $cl0['customers'][0]['order_count'], [$cd['stats'], $cl0['customers'][0]]);
[$s] = api('PATCH', "/admin/customers/$cid", ['note' => '  Ring twice  '], $mt);
[, $cd2] = api('GET', "/admin/customers/$cid", null, $at);
check('customer note saved', $s === 200 && $cd2['customer']['note'] === 'Ring twice' && $cd2['customer']['blocked'] === false, $cd2['customer']);
[$s, $meD] = api('GET', '/me', null, $tok);
check('note hidden from customer', $s === 200 && !str_contains(json_encode($meD), 'Ring twice'), $meD);
[$s, , $e] = api('PATCH', "/admin/customers/$cid", ['note' => str_repeat('x', 501)], $at);
check('customer note too long', $s === 422, $e);
[$s] = api('PATCH', "/admin/customers/$cid", ['note' => ''], $at);
[, $cd3] = api('GET', "/admin/customers/$cid", null, $at);
check('customer note cleared', $s === 200 && $cd3['customer']['note'] === '', $cd3['customer']);
[$s] = api('GET', '/admin/customers/99999', null, $at);
check('customer detail 404', $s === 404, $s);
[$s] = api('GET', "/admin/customers/$cid", null, $pt);
check('packer cannot see customer', $s === 403, $s);

// ---------------- phase 4: coupons & offers, home banners
$freeSlot = fn() => array_values(array_filter(api('GET', '/slots')[1]['slots'], fn($x) => $x['available']))[0]['id'];
$cfg4 = api('GET', '/config')[1];
$fee4 = (float) $cfg4['delivery_fee'];
[$s, $cp] = api('POST', '/admin/coupons', ['code' => ' welcome10 ', 'kind' => 'percent', 'value' => 10, 'max_discount' => 30, 'min_order' => 100, 'per_customer' => 1], $mt);
check('coupon create', $s === 200 && $cp['code'] === 'WELCOME10' && $cp['text'] === '10% off up to ₹30 on orders above ₹100' && $cp['state'] === 'live', $cp);
[$s, , $e] = api('POST', '/admin/coupons', ['code' => 'WELCOME10', 'kind' => 'flat', 'value' => 10], $at);
check('coupon duplicate code', $s === 422, $e);
[$s, , $e] = api('POST', '/admin/coupons', ['code' => 'a', 'kind' => 'flat', 'value' => 10], $at);
check('coupon bad code', $s === 422, $e);
[$s, , $e] = api('POST', '/admin/coupons', ['code' => 'BIG', 'kind' => 'percent', 'value' => 95], $at);
check('coupon percent limit', $s === 422, $e);
[$s, , $e] = api('POST', '/admin/coupons', ['code' => 'DATES', 'kind' => 'flat', 'value' => 5, 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'], $at);
check('coupon dates order', $s === 422, $e);
[$s] = api('POST', '/admin/coupons', ['code' => 'NOPE', 'kind' => 'flat', 'value' => 5], $pt);
check('packer cannot make coupons', $s === 403, $s);
[, $secret] = api('POST', '/admin/coupons', ['code' => 'SECRET50', 'kind' => 'flat', 'value' => 50, 'show_in_app' => false, 'per_customer' => 0], $at);
[, $old] = api('POST', '/admin/coupons', ['code' => 'OLD', 'kind' => 'flat', 'value' => 5, 'ends_on' => date('Y-m-d', strtotime('-1 day'))], $at);
[, $soon] = api('POST', '/admin/coupons', ['code' => 'SOON', 'kind' => 'flat', 'value' => 5, 'starts_on' => date('Y-m-d', strtotime('+3 days'))], $at);
[, $first] = api('POST', '/admin/coupons', ['code' => 'FIRST25', 'kind' => 'flat', 'value' => 25, 'first_order_only' => true], $at);
[, $fd] = api('POST', '/admin/coupons', ['code' => 'FREEDEL', 'kind' => 'free_delivery'], $at);
[, $one] = api('POST', '/admin/coupons', ['code' => 'ONLYONE', 'kind' => 'flat', 'value' => 15, 'usage_limit' => 1, 'per_customer' => 0], $at);
[, $cat9] = api('GET', '/catalog');
$codes = array_column($cat9['offers'], 'code');
check('offers in app', in_array('WELCOME10', $codes, true) && in_array('FIRST25', $codes, true) && !in_array('SECRET50', $codes, true) && !in_array('OLD', $codes, true) && !in_array('SOON', $codes, true), $codes);
check('offers endpoint', count(api('GET', '/offers')[1]['offers']) === count($codes));

$teaPrice = (float) $tea['price'];
$cartTea = [['product_id' => $tea['id'], 'qty' => 2]];
[$s, $ck] = api('POST', '/coupons/check', ['code' => 'welcome10', 'items' => $cartTea, 'address_id' => $addr['id']], $tok);
check('coupon check', $s === 200 && $ck['code'] === 'WELCOME10' && (float) $ck['discount'] === min(30.0, floor($teaPrice * 2 * 10) / 100), $ck);
[$s, , $e] = api('POST', '/coupons/check', ['code' => 'WELCOME10', 'items' => [['product_id' => $munch['id'], 'qty' => 1]]], $tok);
check('coupon min order', $s === 422 && $e['code'] === 'coupon' && str_contains($e['message'], 'more to use'), $e);
[$s, , $e] = api('POST', '/coupons/check', ['code' => 'OLD', 'items' => $cartTea], $tok);
check('coupon expired', $s === 422 && str_contains($e['message'], 'expired'), $e);
[$s, , $e] = api('POST', '/coupons/check', ['code' => 'SOON', 'items' => $cartTea], $tok);
check('coupon not started', $s === 422 && str_contains($e['message'], 'starts on'), $e);
[$s, , $e] = api('POST', '/coupons/check', ['code' => 'NOSUCH', 'items' => $cartTea], $tok);
check('coupon unknown', $s === 422 && str_contains($e['message'], 'not valid'), $e);
[$s, , $e] = api('POST', '/coupons/check', ['code' => 'FIRST25', 'items' => $cartTea], $tok);
check('coupon first order only', $s === 422 && str_contains($e['message'], 'first order'), $e);
[$s, , $e] = api('POST', '/coupons/check', ['code' => 'FREEDEL', 'items' => $cartTea], $tok);
check('free delivery already free', $s === 422 && str_contains($e['message'], 'already free'), $e);
[$s] = api('POST', '/coupons/check', ['code' => 'WELCOME10', 'items' => $cartTea]);
check('coupon check needs login', $s === 401, $s);

// order with a coupon
$teaBefore = array_values(array_filter(api('GET', '/admin/products', null, $at)[1]['products'], fn($p) => $p['id'] === $tea['id']))[0]['stock'];
[$s, $co] = api('POST', '/orders', ['items' => $cartTea, 'address_id' => $addr['id'], 'slot' => $freeSlot(), 'payment_method' => 'cod', 'tip' => 0, 'coupon' => 'welcome10'], $tok);
$expectDisc = min(30.0, floor($teaPrice * 2 * 10) / 100);
$b = $co['bill'] ?? [];
check('order with coupon', $s === 200 && (float) $b['discount'] === $expectDisc && $b['coupon'] === 'WELCOME10'
    && abs($b['total'] - ($b['items'] + $b['delivery'] + $b['handling'] + $b['small_cart'] + $b['tip'] - $expectDisc)) < 0.01, $co);
[$s, , $e] = api('POST', '/orders', ['items' => $cartTea, 'address_id' => $addr['id'], 'slot' => $freeSlot(), 'payment_method' => 'cod', 'tip' => 0, 'coupon' => 'WELCOME10'], $tok);
$teaAfter = array_values(array_filter(api('GET', '/admin/products', null, $at)[1]['products'], fn($p) => $p['id'] === $tea['id']))[0]['stock'];
check('coupon once per customer, stock kept', $s === 422 && $e['code'] === 'coupon' && str_contains($e['message'], 'already used') && $teaAfter === $teaBefore - 2, [$e, $teaBefore, $teaAfter]);
[$s, $inv4] = api('GET', "/admin/orders/{$co['id']}/invoice", null, $at);
$lineSum = array_sum(array_map(fn($l) => $l['taxable'] + $l['cgst'] + $l['sgst'], $inv4['lines']));
check('invoice with coupon', $s === 200 && abs($lineSum - ($b['items'] - $expectDisc)) < 0.02 && abs(array_sum(array_column($inv4['lines'], 'discount')) - $expectDisc) < 0.01
    && (float) $inv4['totals']['discount'] === $expectDisc && $inv4['totals']['coupon'] === 'WELCOME10' && abs($inv4['totals']['taxable'] + $inv4['totals']['cgst'] + $inv4['totals']['sgst'] - $lineSum) < 0.02, $inv4);
[, $rep4] = api('GET', "/admin/reports?from=$todayD&to=$todayD", null, $at);
$gst4 = round(array_sum(array_column($rep4['gst'], 'total')), 2);
$rc = array_values(array_filter($rep4['coupons'], fn($c) => $c['code'] === 'WELCOME10'))[0] ?? null;
check('report coupons', $rc && $rc['orders'] === 1 && (float) $rc['discount'] === $expectDisc && (float) $rep4['summary']['discounts'] === $expectDisc && abs($gst4 - ($rep4['summary']['items'] - $expectDisc)) < 0.02, [$rep4['summary'], $rep4['coupons'], $gst4]);
// cancelling gives the coupon back
api('POST', "/orders/{$co['id']}/cancel", ['reason' => 'test'], $tok);
[$s] = api('POST', '/coupons/check', ['code' => 'WELCOME10', 'items' => $cartTea], $tok);
check('cancel frees coupon', $s === 200, $s);

// second customer: first-order coupon, free delivery, usage limit
[$s, $addr2] = api('POST', '/addresses', ['label' => 'Home', 'line' => '5 FC Road, Pune'], $tok2);
$small = [['product_id' => $munch['id'], 'qty' => 2]];
[$s, $fo] = api('POST', '/orders', ['items' => $small, 'address_id' => $addr2['id'], 'slot' => $freeSlot(), 'payment_method' => 'cod', 'tip' => 0, 'coupon' => 'FREEDEL'], $tok2);
check('free delivery coupon', $s === 200 && (float) $fo['bill']['discount'] === (float) $fo['bill']['delivery'] && $fo['bill']['delivery'] > 0 && $fo['bill']['coupon_kind'] === 'free_delivery', $fo);
[, $inv5] = api('GET', "/admin/orders/{$fo['id']}/invoice", null, $at);
$ls5 = array_sum(array_map(fn($l) => $l['taxable'] + $l['cgst'] + $l['sgst'], $inv5['lines']));
check('free delivery keeps goods value', abs($ls5 - $fo['bill']['items']) < 0.02 && (float) $inv5['totals']['goods_discount'] === 0.0, $inv5);
[$s, , $e] = api('POST', '/coupons/check', ['code' => 'FIRST25', 'items' => $cartTea], $tok2);
check('first order coupon after an order', $s === 422, $e);
[$s, $u1] = api('POST', '/orders', ['items' => $cartTea, 'address_id' => $addr['id'], 'slot' => $freeSlot(), 'payment_method' => 'cod', 'tip' => 0, 'coupon' => 'ONLYONE'], $tok);
[$s2, , $e] = api('POST', '/coupons/check', ['code' => 'ONLYONE', 'items' => $cartTea], $tok2);
check('coupon usage limit', $s === 200 && (float) $u1['bill']['discount'] === 15.0 && $s2 === 422 && str_contains($e['message'], 'fully used'), [$u1, $e]);
[, $cat10] = api('GET', '/catalog');
check('used-up coupon leaves the list', !in_array('ONLYONE', array_column($cat10['offers'], 'code'), true));
[$s, $cl4] = api('GET', '/admin/coupons', null, $mt);
$one4 = array_values(array_filter($cl4['coupons'], fn($c) => $c['code'] === 'ONLYONE'))[0];
check('admin coupon list', $s === 200 && $one4['used'] === 1 && $one4['state'] === 'used_up' && (float) $one4['discount_given'] === 15.0, $one4);
[$s, , $e] = api('DELETE', "/admin/coupons/{$one['id']}", null, $at);
check('used coupon cannot be deleted', $s === 409, $e);
[$s, , $e] = api('PATCH', "/admin/coupons/{$one['id']}", ['code' => 'RENAMED'], $at);
check('used coupon code locked', $s === 422, $e);
[$s, $off] = api('PATCH', "/admin/coupons/{$one['id']}", ['active' => false, 'usage_limit' => 5], $at);
check('coupon switch off', $s === 200 && $off['state'] === 'off', $off);
[$s] = api('DELETE', "/admin/coupons/{$soon['id']}", null, $at);
check('unused coupon delete', $s === 200);
[$s, $flat] = api('PATCH', "/admin/coupons/{$secret['id']}", ['kind' => 'flat', 'value' => 9999], $at);
[$s2, $big] = api('POST', '/coupons/check', ['code' => 'SECRET50', 'items' => $small], $tok);
check('flat discount capped at items', $s === 200 && $s2 === 200 && abs($big['discount'] - 2 * (float) $munch['price']) < 0.01, [$flat, $big]);

// banners
[$s, $bn] = api('POST', '/admin/banners', ['title' => 'Diwali sale', 'subtitle' => 'Up to 20% off', 'link_type' => 'category', 'link_value' => (string) $tea['category_id'], 'sort_order' => 1], $mt);
check('banner create', $s === 200 && $bn['state'] === 'live' && $bn['link_value'] === (string) $tea['category_id'], $bn);
[$s, , $e] = api('POST', '/admin/banners', ['title' => 'x', 'link_type' => 'category', 'link_value' => '99999'], $at);
check('banner bad category', $s === 422, $e);
[$s, , $e] = api('POST', '/admin/banners', ['title' => 'x', 'link_type' => 'search', 'link_value' => ''], $at);
check('banner needs search words', $s === 422, $e);
[$s, , $e] = api('POST', '/admin/banners', ['title' => 'x', 'link_type' => 'web'], $at);
check('banner bad link', $s === 422, $e);
[, $bn2] = api('POST', '/admin/banners', ['title' => 'Later', 'starts_on' => date('Y-m-d', strtotime('+2 days'))], $at);
[, $bn3] = api('POST', '/admin/banners', ['title' => 'Hidden', 'active' => false, 'link_type' => 'product', 'link_value' => (string) $tea['id']], $at);
[, $bn4] = api('POST', '/admin/banners', ['subtitle' => 'no title or photo'], $at);
[, $cat11] = api('GET', '/catalog');
$bt = array_column($cat11['banners'], 'title');
check('banners in shop', $bt === ['Diwali sale'] && $cat11['banners'][0]['link_type'] === 'category', $cat11['banners']);
[$s] = api('POST', '/admin/banners', ['title' => 'x'], $pt);
check('packer cannot make banners', $s === 403, $s);
[$s, $bl] = api('GET', '/admin/banners', null, $at);
check('admin banner list', $s === 200 && count($bl['banners']) === 4 && end($bl['banners'])['title'] === 'Diwali sale', $bl);
if (function_exists('imagecreatetruecolor')) {
    $im = imagecreatetruecolor(24, 10);
    $png = "$tmp/bn.png";
    imagepng($im, $png);
    $boundary = 'x' . bin2hex(random_bytes(4));
    $bodyRaw = "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"bn.png\"\r\nContent-Type: image/png\r\n\r\n" . file_get_contents($png) . "\r\n--$boundary--\r\n";
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: multipart/form-data; boundary=$boundary\r\nAuthorization: Bearer $at", 'content' => $bodyRaw]]);
    $r = json_decode(file_get_contents("$base/admin/banners/{$bn4['id']}/image", false, $ctx), true);
    $img = $r['data']['image_url'] ?? '';
    [, $cat12] = api('GET', '/catalog');
    check('banner photo', str_starts_with($img, '/uploads/products/b') && in_array($img, array_column($cat12['banners'], 'image_url'), true), $r);
    [$s] = api('DELETE', "/admin/banners/{$bn4['id']}", null, $at);
    check('banner delete removes photo', $s === 200 && !is_file($root . '/public' . $img), $img);
}
[$s, $bnu] = api('PATCH', "/admin/banners/{$bn['id']}", ['link_type' => 'offers', 'link_value' => 'ignored'], $at);
check('banner update', $s === 200 && $bnu['link_type'] === 'offers' && $bnu['link_value'] === '', $bnu);
[$s, $act4] = api('GET', '/admin/activity', null, $at);
$s4 = implode(' | ', array_column($act4['entries'], 'summary'));
check('coupon & banner activity', str_contains($s4, 'Created coupon WELCOME10') && str_contains($s4, 'Created banner "Diwali sale"'), $s4);

// customers
[$s, $cl] = api('GET', '/admin/customers', null, $at);
check('customers', $s === 200 && count($cl['customers']) === 2, $cl);
$cust = array_values(array_filter($cl['customers'], fn($c) => $c['phone'] === '9123456780'))[0];
[$s] = api('PATCH', "/admin/customers/{$cust['id']}", ['blocked' => true], $at);
[$s] = api('GET', '/me', null, $tok2);
check('blocked customer logged out', $s === 401, $s);

// password change
[$s, , $e] = api('POST', '/admin/password', ['current' => 'nope', 'new' => 'newpass12345'], $at);
check('password needs current', $s === 422, $e);
[$s] = api('POST', '/admin/password', ['current' => 'owner12345', 'new' => 'newpass12345'], $at);
check('password change', $s === 200);
[$s] = api('POST', '/admin/login', ['username' => 'owner', 'password' => 'newpass12345']);
check('login with new password', $s === 200);

// lockout after 5 failures
for ($i = 0; $i < 5; $i++) {
    api('POST', '/admin/login', ['username' => 'owner', 'password' => 'bad']);
}
[$s, , $e] = api('POST', '/admin/login', ['username' => 'owner', 'password' => 'newpass12345']);
check('admin lockout', $s === 429, $e);

// image upload
$png = "$tmp/p.png";
$im = imagecreatetruecolor(4, 4);
if ($im) {
    imagepng($im, $png);
    $boundary = 'x' . bin2hex(random_bytes(4));
    $bodyRaw = "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"p.png\"\r\nContent-Type: image/png\r\n\r\n" . file_get_contents($png) . "\r\n--$boundary--\r\n";
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: multipart/form-data; boundary=$boundary\r\nAuthorization: Bearer $at", 'content' => $bodyRaw]]);
    $r = json_decode(file_get_contents("$base/admin/products/{$tea['id']}/image", false, $ctx), true);
    check('image upload', isset($r['data']['image_url']) && str_starts_with($r['data']['image_url'], '/uploads/products/'), $r);
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: multipart/form-data; boundary=$boundary\r\nAuthorization: Bearer $at", 'content' => $bodyRaw]]);
    $r = json_decode(file_get_contents("$base/admin/categories/$catId/image", false, $ctx), true);
    check('category photo upload', isset($r['data']['image_url']) && str_starts_with($r['data']['image_url'], '/uploads/products/c'), $r);
    [, $cat7] = api('GET', '/catalog');
    $c7 = array_values(array_filter($cat7['categories'], fn($c) => $c['id'] === $catId))[0];
    check('category photo in shop', $c7['image_url'] === $r['data']['image_url'], $c7);
    [$s, $cr] = api('DELETE', "/admin/categories/$catId/image", null, $at);
    check('category photo remove', $s === 200 && $cr['image_url'] === null, $cr);
} else {
    check('image upload (gd missing, skipped)', true);
}

$log = trim((string) @file_get_contents("$tmp/server.log"));
$phpErrors = array_filter(explode("\n", $log), fn($l) => preg_match('/PHP (Fatal|Warning|Notice|Deprecated)|parshwa-api/', $l));
check('no PHP errors in server log', !$phpErrors, implode("\n", $phpErrors));

echo "$pass passed, " . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo "  FAIL $f\n";
}
exit($failures ? 1 : 0);
