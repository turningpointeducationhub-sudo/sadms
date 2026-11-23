<?php declare(strict_types=1);
/**
 * P24 — "Today's Approved Sales" scenario driver. LOCAL ONLY, synthetic data, isolated DB sadms_p24 (127.0.0.1:3324).
 *
 *   php p24_scenarios.php <apiPort> <apiTreeForSeed> <label> [--expect-candidate]
 *
 * Drives the real HTTP API (login, POST /orders, POST /orders/{id}/status, payments) exactly as the app does, and
 * reads GET /dashboard/summary as each user after every stage. The only direct SQL is (a) the seed and (b) moving
 * a synthetic order's order_date to a chosen instant, which is how "placed yesterday" and "placed at 00:30 IST" are
 * represented without faking the server clock. Expected values come from the orders' STORED total_amount.
 *
 * With --expect-candidate every stage is asserted against the business rule; without it (production baseline) the
 * driver only records what the current code shows.
 */
$port = (int) ($argv[1] ?? 0);
$seedTree = $argv[2] ?? '';
$label = $argv[3] ?? 'run';
$assert = in_array('--expect-candidate', $argv, true);
$base = "http://127.0.0.1:$port/api/v1";

putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3324'); putenv('DB_NAME=sadms_p24');
putenv('DB_USER=root'); putenv('DB_PASS=');
require $seedTree . '/src/autoload.php';

use App\Core\Database as DB;

$ids = json_decode(shell_exec('php ' . escapeshellarg(__DIR__ . '/seed_p24.php') . ' ' . escapeshellarg($seedTree)), true);
if (!is_array($ids)) {
    fwrite(STDERR, "seed failed\n");
    exit(2);
}

$tokens = [];
$results = ['label' => $label, 'port' => $port, 'ranAtUtc' => gmdate('Y-m-d H:i:s'), 'stages' => [], 'checks' => []];
$fails = 0;

function http(string $method, string $url, ?string $token, ?array $body = null): array
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token !== null) $headers[] = "Authorization: Bearer $token";
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return [$code, json_decode($raw, true), $raw];
}

function tok(string $who): string
{
    global $tokens, $base;
    if (!isset($tokens[$who])) {
        [$c, $j, $raw] = http('POST', "$base/auth/login", null, ['identifier' => "$who@synthetic.test", 'password' => 'Synthetic-Pass-1']);
        if ($c !== 200) throw new RuntimeException("login $who: $c $raw");
        $tokens[$who] = $j['data']['accessToken'];
    }

    return $tokens[$who];
}

/** Place an order through POST /orders as $who; returns the order id. */
function place(string $who, string $shopKey, array $lines): string
{
    global $base, $ids;
    $items = [];
    foreach ($lines as $p => $q) $items[] = ['productId' => $ids[$p], 'quantity' => (string) $q];
    [$c, $j, $raw] = http('POST', "$base/orders", tok($who), ['retailerId' => $ids[$shopKey], 'items' => $items]);
    if ($c !== 201) throw new RuntimeException("place $who/$shopKey: $c $raw");

    return $j['data']['id'];
}

function move(string $who, string $orderId, string $status): void
{
    global $base;
    [$c, , $raw] = http('POST', "$base/orders/$orderId/status", tok($who), ['status' => $status]);
    if ($c !== 200) throw new RuntimeException("move $orderId -> $status as $who: $c $raw");
}

function summary(string $who): array
{
    global $base;
    [$c, $j, $raw] = http('GET', "$base/dashboard/summary", tok($who));
    if ($c !== 200) throw new RuntimeException("summary $who: $c $raw");

    return $j['data'];
}

/** Sum of STORED total_amount for these orders — the figure the card must equal. */
function stored(array $orderIds): array
{
    if ($orderIds === []) return ['n' => 0, 'value' => 0.0];
    $in = implode(',', array_fill(0, count($orderIds), '?'));
    $row = DB::selectOne("SELECT COUNT(*) AS n, COALESCE(SUM(total_amount),0) AS v FROM orders WHERE id IN ($in)", array_values($orderIds));

    return ['n' => (int) $row['n'], 'value' => (float) $row['v']];
}

/** Move a synthetic order's order_date to an exact UTC instant (how "placed yesterday"/"placed at 00:30 IST" is represented). */
function placedAt(string $orderId, string $utc): void
{
    DB::run('UPDATE orders SET order_date = :d, created_at = :d2 WHERE id = :id', ['d' => $utc, 'd2' => $utc, 'id' => $orderId]);
}

function snap(string $stage, array $users, array $expected): void
{
    global $results, $assert, $fails;
    $row = ['stage' => $stage, 'expected' => $expected, 'seen' => []];
    foreach ($users as $who) {
        $s = summary($who);
        $row['seen'][$who] = [
            'today.ordersReceived' => $s['today']['ordersReceived'],
            'today.ordersBilled' => $s['today']['ordersBilled'],
            'today.sales' => $s['today']['sales'],
            'todayApproved' => $s['todayApproved'] ?? '(absent)',
        ];
        if ($assert && isset($expected[$who])) {
            $got = $s['todayApproved'] ?? null;
            $ok = is_array($got) && $got['orders'] === $expected[$who]['n'] && abs($got['value'] - $expected[$who]['value']) < 0.005;
            $results['checks'][] = ['stage' => $stage, 'user' => $who, 'ok' => $ok, 'expected' => $expected[$who], 'got' => $got];
            if (!$ok) $fails++;
            echo ($ok ? 'PASS' : 'FAIL') . "  [$stage] $who todayApproved = " . json_encode($got) . ' expected ' . json_encode($expected[$who]) . "\n";
        }
    }
    $results['stages'][] = $row;
    if (!$assert) {
        foreach ($row['seen'] as $who => $v) {
            printf("%-34s %-6s received=%-3s billed=%-3s sales=%-9s todayApproved=%s\n", "[$stage]", $who,
                $v['today.ordersReceived'], $v['today.ordersBilled'], $v['today.sales'], json_encode($v['todayApproved']));
        }
    }
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $results, $fails;
    $results['checks'][] = ['stage' => 'extra', 'name' => $name, 'ok' => $ok, 'detail' => $detail];
    if (!$ok) $fails++;
    echo ($ok ? 'PASS' : 'FAIL') . "  $name" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$istStartUtc = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'));
$fmt = static fn (DateTimeImmutable $d): string => $d->format('Y-m-d H:i:s.v');
$results['istTodayStartUtc'] = $fmt($istStartUtc);
echo "== $label (port $port) — IST today starts at {$fmt($istStartUtc)} UTC; now " . gmdate('H:i:s') . " UTC\n";

// ------------------------------------------------------------------------------------------------ main scenario
snap('0 fresh', ['se1'], ['se1' => stored([])]);

$o1 = place('se1', 'shopA1', ['P1' => 2]);            // 200.00
$o2 = place('se1', 'shopA1', ['P2' => 1]);            // 295.00
$o3 = place('se1', 'shopA2', ['P1' => 3]);            // 300.00
$o4 = place('se1', 'shopA2', ['P1' => 1, 'P2' => 1]); // 395.00
snap('1 four placed, all pending', ['se1'], ['se1' => stored([])]);

move('admin', $o1, 'APPROVED');
move('admin', $o2, 'APPROVED');
snap('2 admin approves 2', ['se1'], ['se1' => stored([$o1, $o2])]);

move('admin', $o3, 'APPROVED');
move('admin', $o4, 'APPROVED');
$four = [$o1, $o2, $o3, $o4];
snap('3 admin approves other 2', ['se1'], ['se1' => stored($four)]);

foreach (['PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $st) move('admin', $o1, $st);
move('admin', $o2, 'PACKED');
foreach (['PACKED', 'DISPATCHED'] as $st) move('admin', $o3, $st);
foreach (['PACKED', 'DISPATCHED', 'OUT_FOR_DELIVERY'] as $st) move('admin', $o4, $st);
[$pc, , $praw] = http('POST', "$base/orders/$o1/payments", tok('admin'),
    ['amount' => 200, 'method' => 'CASH', 'paidOn' => gmdate('Y-m-d'), 'idempotencyKey' => 'p24-' . bin2hex(random_bytes(6))]);
check('payment recorded on delivered O1 (setup for no-duplicate check)', $pc === 201 || $pc === 200, "HTTP $pc");
// Two failed delivery-attempt rows on O4, to prove delivery attempts cannot duplicate the count. Synthetic only:
// the plan/stop/driver ids are placeholders (FK checks off for this one statement), since the metric never joins them.
DB::run('SET FOREIGN_KEY_CHECKS=0');
foreach ([1, 2] as $attempt) {
    DB::run("INSERT INTO delivery_events (id, tenant_id, vehicle_plan_id, vehicle_plan_stop_id, order_id, event_type,
                    recorded_by_driver_id, recorded_by_user_id, idempotency_key, request_fingerprint)
             SELECT UUID(), tenant_id, UUID(), UUID(), id, 'FAILED', UUID(), :u, UUID(), SHA2(UUID(), 256) FROM orders WHERE id = :id",
        ['id' => $o4, 'u' => $ids['admin']]);
}
DB::run('SET FOREIGN_KEY_CHECKS=1');
$inv = (int) DB::scalar('SELECT COUNT(*) FROM invoices WHERE order_id IN (?,?,?,?)', $four);
check('invoices exist for the dispatched orders (O1, O3, O4)', $inv === 3, "$inv invoices");
snap('4 packed/dispatched/out/delivered + invoice + payment + failed attempt', ['se1'], ['se1' => stored($four)]);

// Noise that must never count for se1.
$o5 = place('se1', 'shopA1', ['P1' => 5]);                                  // stays PENDING
$o6 = place('se1', 'shopA1', ['P1' => 6]);  move('admin', $o6, 'REJECTED');
$o7 = place('se1', 'shopA2', ['P1' => 7]);  move('admin', $o7, 'APPROVED'); move('admin', $o7, 'CANCELLED');
$o8 = place('se1', 'shopA2', ['P1' => 8]);  move('se1', $o8, 'CANCELLED');  // executive cancels own pending order
$oSe2 = place('se2', 'shopB', ['P1' => 9]); move('admin', $oSe2, 'APPROVED');
$oAdm = place('admin', 'shopA1', ['P2' => 2]); move('admin', $oAdm, 'APPROVED');  // admin-created for se1's shop
$oRet = place('ret1', 'shopA2', ['P1' => 4]);  move('admin', $oRet, 'APPROVED');  // retailer's own order, se1's shop
$oTB = place('seB', 'shopTB1', ['BP1' => 3]);  move('adminB', $oTB, 'APPROVED'); // other tenant
$attrib = DB::select('SELECT id, sales_executive_id, placed_by_user_id, source FROM orders WHERE id IN (?,?)', [$oAdm, $oRet]);
check('admin-created and retailer-placed orders are attributed to se1 by retailer (sales_executive_id = se1) but placed by someone else',
    count(array_filter($attrib, fn ($r) => $r['sales_executive_id'] === $ids['se1.se'] && $r['placed_by_user_id'] !== $ids['se1'])) === 2);
snap('5 pending/rejected/cancelled/other exec/admin-made/retailer-made/other tenant', ['se1', 'se2', 'seB'],
    ['se1' => stored($four), 'se2' => stored([$oSe2]), 'seB' => stored([$oTB])]);

// Placed yesterday (12:00 IST), approved today.
$o9 = place('se1', 'shopA1', ['P1' => 10]);
placedAt($o9, $fmt($istStartUtc->modify('-12 hours')));
move('admin', $o9, 'APPROVED');
snap('6 yesterday 12:00 IST order approved today', ['se1'], ['se1' => stored($four)]);

// IST midnight boundary.
$o10 = place('se1', 'shopA1', ['P1' => 1]); placedAt($o10, $fmt($istStartUtc->modify('-1 millisecond'))); // 23:59:59.999 IST yesterday
$o11 = place('se1', 'shopA1', ['P1' => 1]); placedAt($o11, $fmt($istStartUtc));                          // 00:00:00.000 IST today
$o12 = place('se1', 'shopA1', ['P1' => 1]); placedAt($o12, $fmt($istStartUtc->modify('+30 minutes')));   // 00:30 IST today (UTC: yesterday)
foreach ([$o10, $o11, $o12] as $o) move('admin', $o, 'APPROVED');
$final = [...$four, $o11, $o12];
snap('7 IST midnight boundary (23:59:59.999 / 00:00 / 00:30 IST)', ['se1', 'admin'], ['se1' => stored($final)]);

$results['finalExpected'] = stored($final);
$results['finalExpectedOrders'] = DB::select('SELECT order_number, status, total_amount, order_date FROM orders WHERE id IN (' . implode(',', array_fill(0, count($final), '?')) . ') ORDER BY order_number', $final);

// Role / tenant enforcement on the backend.
[$rc] = http('GET', "$base/dashboard/summary", tok('ret1'));
check('RETAILER cannot read /dashboard/summary (route roles unchanged)', $rc === 403, "HTTP $rc");
$adm = summary('admin');
if ($assert) {
    check('admin summary still answers; todayApproved present and null (executive-only)', array_key_exists('today', $adm)
        && array_key_exists('todayApproved', $adm) && $adm['todayApproved'] === null);
}

// ------------------------------------------------------------------------------------------------ night scenario (reported symptom)
// The executive works after midnight IST: four orders at 00:40–00:55 IST (19:10–19:25 UTC the previous calendar day), admin approves two.
DB::run('UPDATE orders SET deleted_at = UTC_TIMESTAMP(3) WHERE tenant_id = :t', ['t' => $ids['T']]); // retire the main scenario's orders (synthetic DB only)
$night = [];
foreach ([['shopA1', ['P1' => 2]], ['shopA1', ['P2' => 1]], ['shopA2', ['P1' => 3]], ['shopA2', ['P1' => 1, 'P2' => 1]]] as $i => [$shop, $lines]) {
    $night[$i] = place('se1', $shop, $lines);
    placedAt($night[$i], $fmt($istStartUtc->modify('+' . (40 + 5 * $i) . ' minutes')));
}
move('admin', $night[0], 'APPROVED');
move('admin', $night[1], 'APPROVED');
snap('N placed 00:40–00:55 IST, 2 approved', ['se1'], ['se1' => stored([$night[0], $night[1]])]);

file_put_contents(__DIR__ . "/../evidence/scenarios_$label.json", json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo $assert ? "== $label: " . count(array_filter($results['checks'], fn ($c) => $c['ok'])) . ' passed, ' . $fails . " failed\n" : "== $label recorded\n";
exit($assert && $fails > 0 ? 1 : 0);
