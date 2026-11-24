<?php declare(strict_types=1);
/**
 * Reproduction + regression harness for the five findings of the P24 business-rules guide (S1, S3, G2, S5, L-02).
 * LOCAL ONLY, FICTIONAL DATA ONLY: talks to 127.0.0.1:<port> (the real front controller of the chosen backend tree via
 * api_router.php) and the isolated container database sadms_p24 on 127.0.0.1:3324, which is wiped and reseeded per case.
 *
 *   php repro_findings.php <port> <apiTree> <label> [S1,S3,G2,S5,L02]
 *
 * Every check states the EXPECTED (correct) behaviour. On the deployed baseline the defect checks are expected to FAIL
 * (= defect reproduced); on a candidate every check must PASS. Writes evidence/<label>.json.
 */
$argvCopy = $argv;
$__SKIP_BRANCHES = true;
$argv = [$argvCopy[0], $argvCopy[1] ?? '8972', $argvCopy[2] ?? null];
require __DIR__ . '/doc_scenarios.php';
[$_, $port, $tree, $label, $only] = $argvCopy + [null, '8972', null, 'run', 'S1,S3,G2,S5,L02'];
$only = array_flip(explode(',', $only));

use App\Core\Database as DB;

$results = [];
$current = '';
function expect(string $id, string $what, bool $ok, string $observed): void
{
    global $results, $current;
    $results[] = ['finding' => $current, 'id' => $id, 'expected' => $what, 'pass' => $ok, 'observed' => $observed];
    printf("  %-4s %-7s %s\n         observed: %s\n", $id, $ok ? 'PASS' : 'FAIL', $what, $observed);
}
function stock(string $key): string
{
    global $ids;
    return rtrim(rtrim((string) DB::scalar('SELECT stock_qty FROM products WHERE id = :id', ['id' => $ids[$key]]), '0'), '.');
}
function rawPost(string $path, array $body, ?string $bearer = null): array
{
    global $base;
    $h = ['Accept: application/json', 'Content-Type: application/json'];
    if ($bearer !== null) $h[] = 'Authorization: Bearer ' . $bearer;
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => json_encode($body)]);
    $raw = (string) curl_exec($ch);
    $j = json_decode($raw, true);
    return ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'data' => $j['data'] ?? null, 'error' => $j['error']['message'] ?? null];
}
function rawGet(string $path, string $bearer): array
{
    global $base;
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $bearer]]);
    $j = json_decode((string) curl_exec($ch), true);
    return ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'error' => $j['error']['message'] ?? null];
}
/** Fire several requests at the same instant (curl_multi). Each: [who, method, path, body]. */
function concurrent(array $reqs): array
{
    global $base;
    $mh = curl_multi_init(); $hs = [];
    foreach ($reqs as $i => [$who, $method, $path, $body]) {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . token($who)],
            CURLOPT_POSTFIELDS => json_encode($body)]);
        curl_multi_add_handle($mh, $ch); $hs[$i] = $ch;
    }
    do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running > 0);
    $out = [];
    foreach ($hs as $i => $ch) { $out[$i] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_multi_remove_handle($mh, $ch); }
    return $out;
}
function dispatchedWithFirstAttemptCancel(): array
{
    $o = placeOrder(); move('admin', $o, 'APPROVED'); move('admin', $o, 'PACKED');
    $plan = dispatchPlan([$o]); arrive($plan);
    [$r] = driverDelivery($plan, $o, 'CANCELLED', [], null, 'SHOP_CLOSED');
    if ($r['code'] >= 300) throw new RuntimeException('Cancel Delivery failed: ' . $r['code'] . ' ' . $r['error']);
    return [$o, $plan];
}
function returnAll(string $o, string $disposition, ?string $key = null, ?float $fraction = null): array
{
    $items = [];
    foreach (eventItems($o) as $ei) {
        $q = (float) $ei['rejected_qty'];
        $items[] = ['deliveryEventItemId' => $ei['id'], 'returnQty' => (string) ($fraction === null ? $q : floor($q * $fraction)), 'disposition' => $disposition];
    }
    return call('admin', 'POST', "/orders/$o/delivery-reconciliation/returns", ['reason' => 'Example: goods back in godown', 'idempotencyKey' => $key ?? newKey(), 'items' => $items]);
}
function status(string $o): string { return (string) DB::scalar('SELECT status FROM orders WHERE id = :o', ['o' => $o]); }

echo "== $label (tree: $tree)\n";

// ===================================================================================================================== S1
if (isset($only['S1'])) {
    $current = 'S1'; echo "S1 — Sales Executive must not change credit terms or portal access through any API path\n";
    seed(); global $ids;
    $r = call('asha', 'PATCH', '/retailers/' . $ids['SHOP'], ['creditLimit' => 99999, 'creditDays' => 90]);
    $now = DB::selectOne('SELECT credit_limit, credit_days FROM retailers WHERE id = :id', ['id' => $ids['SHOP']]);
    expect('S1.1', 'executive PATCH creditLimit/creditDays on own shop is refused and nothing changes',
        $r['code'] === 403 && (float) $now['credit_limit'] === 0.0 && (int) $now['credit_days'] === 0,
        "HTTP {$r['code']} ({$r['error']}); stored credit_limit={$now['credit_limit']} credit_days={$now['credit_days']}");
    $r = call('asha', 'PATCH', '/retailers/' . $ids['SHOP'], ['shopName' => 'Shree Ganesh Kirana (renamed example)', 'creditLimit' => 5000]);
    $row = DB::selectOne('SELECT shop_name, credit_limit FROM retailers WHERE id = :id', ['id' => $ids['SHOP']]);
    expect('S1.2', 'a mixed PATCH (legitimate field + credit limit) is refused as a whole — no partial save',
        $r['code'] === 403 && $row['shop_name'] === 'Shree Ganesh Kirana (example)' && (float) $row['credit_limit'] === 0.0,
        "HTTP {$r['code']}; shop_name='{$row['shop_name']}', credit_limit={$row['credit_limit']}");
    $r = call('asha', 'PATCH', '/retailers/' . $ids['SHOP'], ['paymentTerms' => '60 days']);
    expect('S1.3', 'executive PATCH paymentTerms is refused', $r['code'] === 403, "HTTP {$r['code']} ({$r['error']})");
    $r = call('asha', 'PATCH', '/retailers/' . $ids['SHOP'], ['allowDirectOrdering' => false]);
    $p = DB::scalar('SELECT allow_direct_ordering FROM retailers WHERE id = :id', ['id' => $ids['SHOP']]);
    expect('S1.4', 'executive cannot switch the retailer portal login', $r['code'] === 403 && (int) $p === 1, "HTTP {$r['code']}; allow_direct_ordering=$p");
    $r = call('asha', 'POST', '/retailers', ['shopName' => 'New Shop by Asha (example)', 'phone' => '9876500001', 'creditLimit' => 50000, 'creditDays' => 30,
        'address' => ['addressLine1' => 'Lane 1 (example)', 'city' => 'Pune']]);
    $made = DB::scalar("SELECT COUNT(*) FROM retailers WHERE shop_name = 'New Shop by Asha (example)'");
    expect('S1.5', 'executive POST /retailers carrying a credit limit is refused and creates nothing', $r['code'] === 403 && (int) $made === 0, "HTTP {$r['code']}; shops created=$made");
    $r = call('asha', 'POST', '/retailers', ['shopName' => 'New Shop by Asha (example)', 'phone' => '9876500001', 'creditLimit' => 0, 'creditDays' => 0, 'allowDirectOrdering' => false,
        'address' => ['addressLine1' => 'Lane 1 (example)', 'city' => 'Pune']]);
    $nr = DB::selectOne("SELECT credit_limit, sales_executive_id FROM retailers WHERE shop_name = 'New Shop by Asha (example)'");
    expect('S1.6', 'executive create with default terms (what older clients may send) still works and is assigned to them',
        $r['code'] === 201 && $nr !== null && $nr['sales_executive_id'] === $ids['asha.se'], "HTTP {$r['code']} ({$r['error']})");
    $r = call('asha', 'PATCH', '/retailers/' . $ids['SHOP'], ['shopName' => 'Shree Ganesh Kirana (edited example)', 'ownerName' => 'Owner (example)', 'phone' => '9000000098', 'isActive' => true]);
    expect('S1.7', 'executive legitimate edit (name, owner, phone, active) of own shop still works', $r['code'] === 200, "HTTP {$r['code']} ({$r['error']})");
    $cur = DB::selectOne('SELECT credit_limit, credit_days FROM retailers WHERE id = :id', ['id' => $ids['SHOP']]);
    $r = call('asha', 'PATCH', '/retailers/' . $ids['SHOP'], ['creditLimit' => (float) $cur['credit_limit'], 'creditDays' => (int) $cur['credit_days']]);
    expect('S1.8', 'executive re-sending the unchanged credit values is accepted (no change attempted)', $r['code'] === 200, "HTTP {$r['code']} ({$r['error']})");
    $r = call('asha', 'PATCH', '/retailers/' . $ids['SHOP2'], ['shopName' => 'x']);
    expect('S1.9', "executive still cannot edit another executive's shop", $r['code'] === 404, "HTTP {$r['code']}");
    $r = call('admin', 'PATCH', '/retailers/' . $ids['SHOP'], ['creditLimit' => 25000, 'creditDays' => 15]);
    $now = DB::selectOne('SELECT credit_limit, credit_days FROM retailers WHERE id = :id', ['id' => $ids['SHOP']]);
    expect('S1.10', 'Super Admin can still set credit limit and days', $r['code'] === 200 && (float) $now['credit_limit'] === 25000.0 && (int) $now['credit_days'] === 15,
        "HTTP {$r['code']}; credit_limit={$now['credit_limit']} credit_days={$now['credit_days']}");
    $r = call('asha', 'PATCH', '/retailers/' . $ids['SHOP'], ['salesExecutiveId' => $ids['ravi.se']]);
    $se = DB::scalar('SELECT sales_executive_id FROM retailers WHERE id = :id', ['id' => $ids['SHOP']]);
    expect('S1.11', 'existing rule kept: executive cannot reassign the shop (field ignored)', $se === $ids['asha.se'], "HTTP {$r['code']}; still Asha: " . ($se === $ids['asha.se'] ? 'yes' : 'no'));
}

// ===================================================================================================================== S3
if (isset($only['S3'])) {
    $current = 'S3'; echo "S3 — switching off retailer portal access must end existing sessions as well as block new sign-ins\n";
    seed(); global $ids;
    $login = rawPost('/auth/login', ['identifier' => 'shop@example.test', 'password' => PW]);
    $access = $login['data']['accessToken']; $refresh = $login['data']['refreshToken'];
    $before = rawGet('/dashboard/my-orders', $access);
    expect('S3.0', 'precondition: signed-in retailer can use the portal', $before['code'] === 200, "HTTP {$before['code']}");
    call('admin', 'PATCH', '/retailers/' . $ids['SHOP'], ['allowDirectOrdering' => false], true);
    $r = rawGet('/dashboard/my-orders', $access);
    expect('S3.1', 'after portal off, the existing access token is refused on the next request', $r['code'] === 401, "HTTP {$r['code']} ({$r['error']})");
    $r2 = rawGet('/orders', $access);
    expect('S3.2', 'refused on every authenticated route (orders list)', $r2['code'] === 401, "HTTP {$r2['code']}");
    $rf = rawPost('/auth/refresh', ['refreshToken' => $refresh]);
    expect('S3.3', 'the 30-day refresh token can no longer mint new access', $rf['code'] === 401, "HTTP {$rf['code']} ({$rf['error']})");
    $nl = rawPost('/auth/login', ['identifier' => 'shop@example.test', 'password' => PW]);
    expect('S3.4', 'new sign-in still refused with the existing message', $nl['code'] === 403, "HTTP {$nl['code']} ({$nl['error']})");
    call('admin', 'PATCH', '/retailers/' . $ids['SHOP'], ['allowDirectOrdering' => true], true);
    $r = rawGet('/dashboard/my-orders', $access);
    expect('S3.5', 'switching the portal back on does not revive the old session', $r['code'] === 401, "HTTP {$r['code']}");
    $nl = rawPost('/auth/login', ['identifier' => 'shop@example.test', 'password' => PW]);
    $ok = $nl['code'] === 200 && rawGet('/dashboard/my-orders', $nl['data']['accessToken'])['code'] === 200;
    expect('S3.6', 'after re-enabling, a fresh sign-in works normally', $ok, "login HTTP {$nl['code']}");
    // retailer deleted while signed in
    $acc2 = $nl['data']['accessToken']; $ref2 = $nl['data']['refreshToken'];
    call('admin', 'DELETE', '/retailers/' . $ids['SHOP'], null, true);
    $r = rawGet('/dashboard/my-orders', $acc2); $rf = rawPost('/auth/refresh', ['refreshToken' => $ref2]);
    expect('S3.7', 'deleting the retailer ends its signed-in session and refresh', $r['code'] === 401 && $rf['code'] === 401, "request HTTP {$r['code']}, refresh HTTP {$rf['code']}");
    // other roles untouched
    $ok = call('asha', 'GET', '/dashboard/summary')['code'] === 200 && call('admin', 'GET', '/orders')['code'] === 200 && call('driver', 'GET', '/driver/vehicle-plans')['code'] === 200;
    expect('S3.8', 'executive, admin and driver sessions are unaffected', $ok, $ok ? 'all 200' : 'some refused');
    // portal-off on a retailer with no login at all is harmless
    $r = call('admin', 'PATCH', '/retailers/' . $ids['SHOP2'], ['allowDirectOrdering' => false]);
    expect('S3.9', 'switching off a shop that has no login is harmless', $r['code'] === 200, "HTTP {$r['code']} ({$r['error']})");
}

// ===================================================================================================================== G2
if (isset($only['G2'])) {
    $current = 'G2'; echo "G2 — cancellation and a later restock must not return the same stock twice\n";
    seed();
    [$o] = dispatchedWithFirstAttemptCancel();
    $c = move('admin', $o, 'CANCELLED', false, 'Example: retailer cancelled');
    expect('G2.0', 'precondition: cancel after first-attempt Cancel Delivery restores the full ordered stock once',
        $c['ok'] && stock('DAL') === '100' && stock('BISC') === '50', "HTTP {$c['code']}; stock Dal " . stock('DAL') . ', Biscuits ' . stock('BISC'));
    $k = newKey();
    $r = returnAll($o, 'RESTOCK', $k);
    expect('G2.1', 'RESTOCK return on the cancelled order is refused; stock unchanged', $r['code'] === 409 && stock('DAL') === '100' && stock('BISC') === '50',
        "HTTP {$r['code']} ({$r['error']}); stock Dal " . stock('DAL') . ', Biscuits ' . stock('BISC'));
    $r = returnAll($o, 'RESTOCK', $k);
    expect('G2.2', 'retrying with the same key is refused the same way (no late restock)', $r['code'] === 409 && stock('DAL') === '100', "HTTP {$r['code']}; Dal " . stock('DAL'));
    $r = returnAll($o, 'RESTOCK', null, 0.5);
    expect('G2.3', 'a partial-quantity restock on the cancelled order is refused', $r['code'] === 409 && stock('DAL') === '100', "HTTP {$r['code']}; Dal " . stock('DAL'));
    $r = returnAll($o, 'WRITTEN_OFF');
    $facts = (int) DB::scalar('SELECT COUNT(*) FROM delivery_rejection_returns WHERE order_id = :o', ['o' => $o]);
    expect('G2.4', 'a write-off on the cancelled order is refused too (cancellation already counted the goods back)', $r['code'] === 409 && $facts === 0, "HTTP {$r['code']}; return rows=$facts");
    $moves = DB::select("SELECT type, quantity FROM stock_movements WHERE order_id = :o ORDER BY created_at", ['o' => $o]);
    expect('G2.5', 'movement ledger for the order: one SALE and one RETURN per product, nothing else', count($moves) === 4
        && count(array_filter($moves, fn ($m) => $m['type'] === 'REJECTED_RETURN')) === 0, json_encode(array_map(fn ($m) => $m['type'] . ' ' . (float) $m['quantity'], $moves)));
    // adjacent: return first (order still DISPATCHED) -> allowed; then cancel -> refused (existing guard)
    seed();
    [$o] = dispatchedWithFirstAttemptCancel();
    $r = returnAll($o, 'RESTOCK');
    $c = move('admin', $o, 'CANCELLED', false, 'Example');
    expect('G2.6', 'adjacent: restock on a still-DISPATCHED order works once; a later cancel is refused (existing guard)', $r['ok'] && $c['code'] === 409 && stock('DAL') === '100',
        "return HTTP {$r['code']}, cancel HTTP {$c['code']}; Dal " . stock('DAL'));
    // concurrency: cancel and restock at the same instant, 5 rounds — stock must end at exactly 100 / 50 every time
    $bad = [];
    for ($i = 1; $i <= 5; $i++) {
        seed();
        [$o] = dispatchedWithFirstAttemptCancel();
        $items = [];
        foreach (eventItems($o) as $ei) $items[] = ['deliveryEventItemId' => $ei['id'], 'returnQty' => (string) (float) $ei['rejected_qty'], 'disposition' => 'RESTOCK'];
        token('admin');
        $codes = concurrent([
            ['admin', 'POST', "/orders/$o/status", ['status' => 'CANCELLED', 'remarks' => 'Example race']],
            ['admin', 'POST', "/orders/$o/delivery-reconciliation/returns", ['reason' => 'Example race', 'idempotencyKey' => newKey(), 'items' => $items]],
        ]);
        $okCount = count(array_filter($codes, fn ($c) => $c >= 200 && $c < 300));
        if (stock('DAL') !== '100' || stock('BISC') !== '50' || $okCount !== 1) $bad[] = "round $i: codes " . json_encode($codes) . ' Dal ' . stock('DAL') . ' Bisc ' . stock('BISC');
    }
    expect('G2.7', 'simultaneous cancel + restock (5 rounds): exactly one succeeds and stock ends at 100 / 50', $bad === [], $bad === [] ? 'all rounds consistent' : implode('; ', $bad));
    // adjacent: ordinary partial delivery -> restock unaffected
    seed();
    $o = placeOrder(); move('admin', $o, 'APPROVED'); move('admin', $o, 'PACKED'); $plan = dispatchPlan([$o]); arrive($plan);
    driverDelivery($plan, $o, 'PARTIAL', ['DAL' => 6, 'BISC' => 4], null, 'CUSTOMER_REFUSED');
    $r = returnAll($o, 'RESTOCK');
    expect('G2.8', 'adjacent: restock after a partial delivery still works (stock 90 -> 94)', $r['ok'] && stock('DAL') === '94', "HTTP {$r['code']}; Dal " . stock('DAL'));
}

// ===================================================================================================================== S5
if (isset($only['S5'])) {
    $current = 'S5'; echo "S5 — the movement type must match the direction of the quantity\n";
    seed(); global $ids;
    $adj = fn (string $type, $q) => call('admin', 'POST', '/products/' . $ids['DAL'] . '/stock', ['type' => $type, 'quantity' => $q, 'remarks' => 'Example']);
    $r = $adj('DAMAGE', 5);
    expect('S5.1', 'DAMAGE with +5 is refused; stock unchanged', $r['code'] === 422 && stock('DAL') === '100', "HTTP {$r['code']} ({$r['error']}); Dal " . stock('DAL'));
    $r = $adj('DAMAGE', -5);
    expect('S5.2', 'DAMAGE with -5 removes 5 (screen convention: negative removes)', $r['ok'] && stock('DAL') === '95', "HTTP {$r['code']}; Dal " . stock('DAL'));
    $r = $adj('PURCHASE', -5);
    expect('S5.3', 'PURCHASE (stock in) with a negative quantity is refused', $r['code'] === 422 && stock('DAL') === '95', "HTTP {$r['code']}; Dal " . stock('DAL'));
    $r = $adj('PURCHASE', 10);
    expect('S5.4', 'PURCHASE +10 adds 10', $r['ok'] && stock('DAL') === '105', "HTTP {$r['code']}; Dal " . stock('DAL'));
    $r = $adj('RETURN', -1);
    expect('S5.5', 'RETURN with a negative quantity is refused', $r['code'] === 422 && stock('DAL') === '105', "HTTP {$r['code']}; Dal " . stock('DAL'));
    $r1 = $adj('ADJUSTMENT', -3); $r2 = $adj('ADJUSTMENT', 2);
    expect('S5.6', 'ADJUSTMENT accepts either sign (-3 then +2)', $r1['ok'] && $r2['ok'] && stock('DAL') === '104', "HTTP {$r1['code']}/{$r2['code']}; Dal " . stock('DAL'));
    $r = $adj('ADJUSTMENT', 0);
    expect('S5.7', 'a zero quantity is refused for every type', $r['code'] === 422, "HTTP {$r['code']} ({$r['error']})");
    $r = $adj('DAMAGE', -200);
    expect('S5.8', 'existing rule kept: a damage that would take stock below zero is refused', $r['code'] === 422 && stock('DAL') === '104', "HTTP {$r['code']}; Dal " . stock('DAL'));
    $types = DB::select("SELECT type, quantity FROM stock_movements WHERE product_id = :p AND type IN ('DAMAGE','PURCHASE','RETURN') ORDER BY created_at", ['p' => $ids['DAL']]);
    $wrong = array_filter($types, fn ($m) => ($m['type'] === 'DAMAGE') === ((float) $m['quantity'] > 0));
    expect('S5.9', 'ledger: no DAMAGE row with a positive quantity, no PURCHASE/RETURN row with a negative one', $wrong === [], json_encode(array_map(fn ($m) => $m['type'] . ' ' . (float) $m['quantity'], $types)));
}

// ===================================================================================================================== L-02
if (isset($only['L02'])) {
    $current = 'L-02'; echo "L-02 — after a first-attempt Cancel Delivery the office must be able to close or re-plan (order is NOT cancelled)\n";
    seed();
    [$o, $plan] = dispatchedWithFirstAttemptCancel();
    expect('L02.0', 'intended state after Cancel Delivery: order stays DISPATCHED (attempt only, not a cancellation), goods pending return',
        status($o) === 'DISPATCHED' && count(eventItems($o)) === 2, 'status ' . status($o) . ', pending-return lines ' . count($eventItems = eventItems($o)));
    $its = items($o);
    $closeAll = ['reason' => 'Example: retailer no longer wants the goods', 'items' => [['orderItemId' => $its['DAL']['id'], 'closeQty' => '10'], ['orderItemId' => $its['BISC']['id'], 'closeQty' => '4']]];
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/close-remaining", $closeAll + ['idempotencyKey' => newKey()]);
    expect('L02.1', 'close remaining is still refused while the trip is not completed', $r['code'] === 409 && status($o) === 'DISPATCHED', "HTTP {$r['code']} ({$r['error']})");
    completePlan($plan);
    $k = newKey();
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/close-remaining", $closeAll + ['idempotencyKey' => $k]);
    expect('L02.2', 'after Complete Plan the office can close the remaining quantity; order moves to OUT_FOR_DELIVERY (never CANCELLED)',
        $r['ok'] && status($o) === 'OUT_FOR_DELIVERY', "HTTP {$r['code']} ({$r['error']}); status " . status($o));
    $r2 = call('admin', 'POST', "/orders/$o/delivery-reconciliation/close-remaining", $closeAll + ['idempotencyKey' => $k]);
    $closures = (int) DB::scalar('SELECT COUNT(*) FROM partial_delivery_closures WHERE order_id = :o', ['o' => $o]);
    $hist = (int) DB::scalar("SELECT COUNT(*) FROM order_status_history WHERE order_id = :o AND to_status = 'OUT_FOR_DELIVERY'", ['o' => $o]);
    expect('L02.3', 'retrying the close with the same key replays: no second closure, no second status change', $r2['ok'] && $closures === 2 && $hist === 1, "HTTP {$r2['code']}; closures=$closures, OUT_FOR_DELIVERY history rows=$hist");
    $cn = call('admin', 'POST', "/orders/$o/credit-notes", ['reason' => 'Example: supply not made', 'idempotencyKey' => newKey(),
        'items' => [['orderItemId' => $its['DAL']['id'], 'quantity' => '10'], ['orderItemId' => $its['BISC']['id'], 'quantity' => '4']]]);
    $ps = DB::scalar('SELECT payment_status FROM orders WHERE id = :o', ['o' => $o]);
    $ret = returnAll($o, 'RESTOCK');
    expect('L02.4', 'then full credit note -> CREDITED, and goods restocked once (Dal 90 -> 100)', $cn['ok'] && $ps === 'CREDITED' && $ret['ok'] && stock('DAL') === '100' && stock('BISC') === '50',
        "credit note HTTP {$cn['code']}; payment status $ps; return HTTP {$ret['code']}; Dal " . stock('DAL') . ', Biscuits ' . stock('BISC'));
    $c = move('admin', $o, 'CANCELLED', false, 'Example');
    expect('L02.5', 'after closing, cancelling the order is refused (existing guard; no second stock return)', $c['code'] === 409 && stock('DAL') === '100', "HTTP {$c['code']}; Dal " . stock('DAL'));

    // re-plan path
    seed();
    [$o, $plan] = dispatchedWithFirstAttemptCancel();
    $r = call('admin', 'POST', "/vehicle-plans/$plan/orders/$o/release-for-replan", ['reason' => 'Example', 'idempotencyKey' => newKey()]);
    expect('L02.6', 'release is still refused while the trip is not completed', $r['code'] === 409 && status($o) === 'DISPATCHED', "HTTP {$r['code']} ({$r['error']})");
    completePlan($plan);
    returnAll($o, 'RESTOCK');
    expect('L02.7', 'goods received back (restock) while DISPATCHED: Dal 90 -> 100', stock('DAL') === '100', 'Dal ' . stock('DAL'));
    $r = call('admin', 'POST', "/vehicle-plans/$plan/orders/$o/release-for-replan", ['reason' => 'Example: redeliver tomorrow', 'idempotencyKey' => newKey()]);
    expect('L02.8', 'after Complete Plan the office can release the order for re-planning; order moves to OUT_FOR_DELIVERY', $r['ok'] && status($o) === 'OUT_FOR_DELIVERY', "HTTP {$r['code']} ({$r['error']}); status " . status($o));
    try {
        $plan2 = dispatchPlan([$o]); arrive($plan2);
        $d = stock('DAL');
        [$r] = driverDelivery($plan2, $o, 'FULL', [], null);
        $ok = $r['ok'] && status($o) === 'DELIVERED' && $d === '90' && stock('DAL') === '90';
        expect('L02.9', 'new plan dispatches it again (stock taken once more: 100 -> 90) and the driver delivers in full -> DELIVERED', $ok,
            "after redispatch Dal $d; delivery HTTP {$r['code']}; final status " . status($o) . ', Dal ' . stock('DAL'));
    } catch (Throwable $e) {
        expect('L02.9', 'new plan dispatches it again and the driver delivers in full -> DELIVERED', false, $e->getMessage());
    }
    // a dispatched order with NO recorded attempt is not affected by the change
    seed();
    $o = placeOrder(); move('admin', $o, 'APPROVED'); move('admin', $o, 'PACKED'); $plan = dispatchPlan([$o]); completePlan($plan);
    $its = items($o);
    $r = call('admin', 'POST', "/orders/$o/delivery-reconciliation/close-remaining", ['reason' => 'Example', 'idempotencyKey' => newKey(),
        'items' => [['orderItemId' => $its['DAL']['id'], 'closeQty' => '10']]]);
    expect('L02.10', 'a DISPATCHED order with no delivery attempt still cannot be closed (unchanged)', $r['code'] === 409 && status($o) === 'DISPATCHED', "HTTP {$r['code']} ({$r['error']})");
    // the driver attempt itself still changes nothing commercially
    seed();
    [$o] = dispatchedWithFirstAttemptCancel();
    $inv = DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id = :o', ['o' => $o]);
    $pay = DB::scalar('SELECT COUNT(*) FROM payments WHERE order_id = :o', ['o' => $o]);
    expect('L02.11', 'Cancel Delivery itself: no status change, no stock change, no payment, invoice kept', status($o) === 'DISPATCHED' && stock('DAL') === '90' && (int) $pay === 0 && (int) $inv === 1,
        'status ' . status($o) . ', Dal ' . stock('DAL') . ", payments $pay, invoices $inv");
}

$passed = count(array_filter($results, fn ($r) => $r['pass']));
printf("\n%s: %d checks, %d pass, %d fail\n", $label, count($results), $passed, count($results) - $passed);
file_put_contents(__DIR__ . "/evidence/$label.json", json_encode(['label' => $label, 'tree' => $tree, 'runAtUtc' => gmdate('Y-m-d H:i:s'), 'results' => $results],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
