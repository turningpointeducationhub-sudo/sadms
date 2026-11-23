<?php declare(strict_types=1);
/**
 * P24 monthly boundary — real-clock scenario (LOCAL ONLY, synthetic DB sadms_p24 on 127.0.0.1:3324).
 *
 *   php p24_month_scenarios.php <apiPort> <apiTree> <label> [--expect-candidate]
 *
 * Uses the boundary that has actually passed, 1 Oct 00:00 IST (= 30 Sep 18:30 UTC), so the production backend and the
 * candidate can be compared on the real clock. Orders are placed through POST /orders as se1 and approved through the
 * status endpoint; then their order_date / approved_at are moved to chosen instants (synthetic data only).
 * Expected values come from the stored rows, bucketed by IST calendar month/day in PHP.
 */
[, $port, $tree, $label] = $argv + [null, null, null, null];
$assert = in_array('--expect-candidate', $argv, true);
$base = "http://127.0.0.1:$port/api/v1";
putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3324'); putenv('DB_NAME=sadms_p24'); putenv('DB_USER=root'); putenv('DB_PASS=');
require $tree . '/src/autoload.php';

use App\Core\Database as DB;

function call(string $method, string $url, ?string $token, ?array $body = null): array
{
    $ch = curl_init($url);
    $h = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token) $h[] = "Authorization: Bearer $token";
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
    $j = json_decode((string) curl_exec($ch), true);
    if ((int) curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 300) throw new RuntimeException("$method $url: " . json_encode($j));
    return $j['data'];
}
$login = fn (string $who) => call('POST', "$base/auth/login", null, ['identifier' => "$who@synthetic.test", 'password' => 'Synthetic-Pass-1'])['accessToken'];

$ids = json_decode(shell_exec('php ' . escapeshellarg(__DIR__ . '/seed_p24.php') . ' ' . escapeshellarg($tree)), true);
$se1 = $login('se1');
$admin = $login('admin');
$IST = new DateTimeZone('Asia/Kolkata');
$UTC = new DateTimeZone('UTC');
$at = fn (string $s) => (new DateTimeImmutable($s, $IST))->setTimezone($UTC)->format('Y-m-d H:i:s.v');

// [label, placed (IST), approved (IST) or null = stays PENDING, qty]
$plan = [
    ['A placed 30 Sep 23:59:59.999, approved 30 Sep 23:59:59.999', '2026-09-30 23:59:59.999', '2026-09-30 23:59:59.999', 1],
    ['B placed 1 Oct 00:00:00.000, approved 1 Oct 00:00:00.000', '2026-10-01 00:00:00.000', '2026-10-01 00:00:00.000', 2],
    ['C placed 1 Oct 00:30, approved 1 Oct 05:29:59', '2026-10-01 00:30:00.000', '2026-10-01 05:29:59.000', 3],
    ['D placed 30 Sep 22:00, approved 1 Oct 00:10', '2026-09-30 22:00:00.000', '2026-10-01 00:10:00.000', 4],
    ['E placed 1 Oct 01:00, still pending', '2026-10-01 01:00:00.000', null, 5],
    ['F placed 5 Oct 12:00, approved 5 Oct 12:00', '2026-10-05 12:00:00.000', '2026-10-05 12:00:00.000', 6],
];
$rows = [];
foreach ($plan as [$name, $placed, $approved, $qty]) {
    // Shop A2 has its own retailer login (ret1), so the same orders drive the retailer home page.
    $id = call('POST', "$base/orders", $se1, ['retailerId' => $ids['shopA2'], 'items' => [['productId' => $ids['P1'], 'quantity' => (string) $qty]]])['id'];
    if ($approved !== null) call('POST', "$base/orders/$id/status", $admin, ['status' => 'APPROVED']);
    DB::run('UPDATE orders SET order_date = :d, created_at = :c, approved_at = :a WHERE id = :id',
        ['d' => $at($placed), 'c' => $at($placed), 'a' => $approved === null ? null : $at($approved), 'id' => $id]);
    $rows[] = ['name' => $name, 'placed' => $placed, 'approved' => $approved,
        'total' => (float) DB::scalar('SELECT total_amount FROM orders WHERE id = :id', ['id' => $id])];
}

// Expected, from the stored totals bucketed by IST month (October 2026, the real current month).
$exp = ['monthSales' => 0.0, 'monthOrders' => 0, 'approvedN' => 0, 'approvedV' => 0.0, 'trend' => []];
foreach ($rows as $r) {
    if (str_starts_with($r['placed'], '2026-10') && $r['approved'] !== null) { $exp['monthSales'] += $r['total']; $exp['monthOrders']++; }
    if ($r['approved'] !== null && str_starts_with($r['approved'], '2026-10')) { $exp['approvedN']++; $exp['approvedV'] += $r['total']; }
    $d = substr($r['placed'], 0, 10);
    $exp['trend'][$d] = ($exp['trend'][$d] ?? 0) + $r['total'];
}

// Widgets (same October window): donut = status of every order placed in October; top retailers = approved-or-later
// orders placed in October at total_amount; top products = their line totals (no round-off here, so equal).
$exp['donut'] = [];
foreach ($rows as $r) if (str_starts_with($r['placed'], '2026-10')) { $st = $r['approved'] === null ? 'PENDING' : 'APPROVED'; $exp['donut'][$st] = ($exp['donut'][$st] ?? 0) + 1; }
ksort($exp['donut']);
$exp['productRevenue'] = (float) DB::scalar("SELECT COALESCE(SUM(oi.line_total),0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
    WHERE o.status <> 'PENDING' AND o.order_date >= '2026-09-30 18:30:00' AND o.order_date < '2026-10-31 18:30:00'");

$out = ['label' => $label, 'ranAtUtc' => gmdate('Y-m-d H:i:s'), 'orders' => $rows, 'expected' => $exp, 'seen' => []];
$fails = 0;
foreach (['admin' => $admin, 'se1' => $se1] as $who => $tok) {
    $s = call('GET', "$base/dashboard/summary", $tok);
    $t = call('GET', "$base/dashboard/sales-trend?days=30", $tok);
    $tp = call('GET', "$base/dashboard/top-performers?limit=20", $tok);
    $donut = array_column($tp['statusBreakdown'], 'count', 'status'); ksort($donut);
    $trend = [];
    foreach ($t as $p) if (in_array($p['date'], ['2026-09-30', '2026-10-01', '2026-10-05'], true)) $trend[$p['date']] = $p['revenue'];
    $seen = ['monthlySale' => $s['month']['sales'], 'monthlySaleOrders' => $s['month']['ordersBilled'],
        'approvedBills' => $s['approvedPurchaseOrders']['count'], 'approvedBillsValue' => $s['approvedPurchaseOrders']['value'], 'trend' => $trend,
        'topRetailersRevenue' => array_sum(array_column($tp['topRetailers'], 'revenue')), 'topProductsRevenue' => array_sum(array_column($tp['topProducts'], 'revenue')),
        'topExecutivesRevenue' => array_sum(array_column($tp['topExecutives'], 'revenue')), 'donut' => $donut];
    $out['seen'][$who] = $seen;
    printf("%-10s %-6s Monthly Sale ₹%s (%d orders) | Approved Bills %d / ₹%s | trend 30 Sep ₹%s, 1 Oct ₹%s, 5 Oct ₹%s\n", $label, $who,
        $seen['monthlySale'], $seen['monthlySaleOrders'], $seen['approvedBills'], $seen['approvedBillsValue'],
        $trend['2026-09-30'] ?? 0, $trend['2026-10-01'] ?? 0, $trend['2026-10-05'] ?? 0);
    printf("%-10s %-6s Top retailers Σ₹%s | Top products Σ₹%s | Top executives Σ₹%s | donut %s\n", $label, $who,
        $seen['topRetailersRevenue'], $seen['topProductsRevenue'], $seen['topExecutivesRevenue'], json_encode($donut));
    if ($assert) {
        $ok = abs($seen['monthlySale'] - $exp['monthSales']) < 0.005 && $seen['monthlySaleOrders'] === $exp['monthOrders']
            && $seen['approvedBills'] === $exp['approvedN'] && abs($seen['approvedBillsValue'] - $exp['approvedV']) < 0.005;
        foreach ($exp['trend'] as $d => $v) $ok = $ok && abs(($trend[$d] ?? 0) - $v) < 0.005;
        $ok = $ok && abs($seen['topRetailersRevenue'] - $exp['monthSales']) < 0.005 && abs($seen['topExecutivesRevenue'] - $exp['monthSales']) < 0.005
            && abs($seen['topProductsRevenue'] - $exp['productRevenue']) < 0.005 && $donut === $exp['donut'];
        echo ($ok ? 'PASS' : 'FAIL') . "  $who matches the IST expectation\n";
        if (!$ok) $fails++;
    }
}
printf("expected   Monthly Sale ₹%.2f (%d orders) | Approved Bills %d / ₹%.2f | trend 30 Sep ₹%.2f, 1 Oct ₹%.2f, 5 Oct ₹%.2f\n",
    $exp['monthSales'], $exp['monthOrders'], $exp['approvedN'], $exp['approvedV'], $exp['trend']['2026-09-30'], $exp['trend']['2026-10-01'], $exp['trend']['2026-10-05']);
printf("expected   Top retailers Σ₹%.2f | Top products Σ₹%.2f | Top executives Σ₹%.2f | donut %s\n", $exp['monthSales'], $exp['productRevenue'], $exp['monthSales'], json_encode($exp['donut']));
// Retailer home (/dashboard/my-orders): ret1 (shop A2) sees "Spend this month" = its approved-or-later October orders
// at total_amount (the same rows as Monthly Sale here); another shop's login (a second retailer created for shop A1)
// must see none of them.
DB::run("INSERT INTO users (id, tenant_id, name, email, role, password_hash, status, must_change_password)
         VALUES ('a9000000-0000-0000-0000-000000000001', :t, 'Second Shop Login', 'ret2@synthetic.test', 'RETAILER', :h, 'ACTIVE', 0)",
    ['t' => $ids['T'], 'h' => password_hash('Synthetic-Pass-1', PASSWORD_BCRYPT)]);
DB::run("UPDATE retailers SET user_id = 'a9000000-0000-0000-0000-000000000001' WHERE id = :r", ['r' => $ids['shopA1']]);
foreach (['ret1' => ['orders' => $exp['monthOrders'], 'spend' => $exp['monthSales']], 'ret2' => ['orders' => 0, 'spend' => 0.0]] as $who => $want) {
    $m = call('GET', "$base/dashboard/my-orders", $login($who));
    $out['seen'][$who] = ['month' => $m['month'], 'recentOrders' => count($m['recentOrders'])];
    printf("%-10s %-6s Retailer home: Spend this month ₹%s (%d orders) | recent orders listed %d\n", $label, $who, $m['month']['spend'], $m['month']['orders'], count($m['recentOrders']));
    if ($assert) {
        $ok = $m['month']['orders'] === $want['orders'] && abs($m['month']['spend'] - $want['spend']) < 0.005
            && count($m['recentOrders']) === ($who === 'ret1' ? count($rows) : 0);
        echo ($ok ? 'PASS' : 'FAIL') . "  $who retailer home matches (own shop only)\n";
        if (!$ok) $fails++;
    }
}
file_put_contents(__DIR__ . "/../evidence/month_scenarios_$label.json", json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
exit($fails > 0 ? 1 : 0);
