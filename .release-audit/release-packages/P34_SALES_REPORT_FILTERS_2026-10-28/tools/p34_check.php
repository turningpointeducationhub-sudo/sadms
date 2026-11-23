<?php declare(strict_types=1);
/**
 * P34 READ-ONLY server-side check (PHP CLI, READ ONLY transaction, never writes). Tools 1, 3 and 5.
 *   php p34_check.php <app root> tenants             -> "<tenant id>\t<name>" per company
 *   php p34_check.php <app root> check <tenant id> [<code root>]
 *        -> exactly 11 PASS lines. Runs SalesReportService and SalesReportController::sheet() over the last 90 India days
 *           and compares them with independent SQL written here (IN / EXISTS subqueries, not the service's derived table):
 *           1 default period = this India month; 2 unfiltered totals; 3 all 12 groupings add up; 4 each of the NINE filters
 *           alone (its most-used value); 5 each filter with two values (OR) + "Unassigned"; 6 combined filters (AND) incl.
 *           all nine at once, never more than any part, groupings under them add up; 7 line-based totals (product /
 *           category / brand: matching lines only, round-off excluded = SQL); 8 the nine option lists = SQL counts;
 *           9 CSV/Excel sheet = screen (unfiltered and combined); 10 salesperson permissions (own orders only, also with
 *           a filter; another salesperson's ID gives nothing and is not named; option lists limited); 11 nothing written.
 *        <code root> (tool 1, before install): a staging copy of the PACKAGE's two new files (with vendor/ linked), loaded
 *        before the autoloader could look for them. Without it (tools 3 and 5) the INSTALLED files under <app root> are used.
 *   php p34_check.php <app root> info <tenant id>    -> INFO lines only: where the old report's figures differ (UTC days,
 *        the last second of a day, the old "this month" start, shops with two default addresses). Read-only, never fails.
 */
$root = $argv[1] ?? exit("usage\n");
$mode = $argv[2] ?? '';
require "$root/src/autoload.php";
use App\Core\Auth;
use App\Core\Database;
use App\Domain\SalesReportService as R;
use App\Http\Controllers\SalesReportController;
use App\Support\Clock;

Database::run('SET SESSION TRANSACTION READ ONLY');
Database::connection()->beginTransaction();
$done = static function (int $code): never { Database::connection()->rollBack(); exit($code); };

if ($mode === 'tenants') {
    foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) { echo $t['id'], "\t", $t['name'], "\n"; }
    $done(0);
}
if (!in_array($mode, ['check', 'info'], true) || !isset($argv[3])) { fwrite(STDERR, "usage\n"); $done(2); }
$t = $argv[3];
$name = (string) Database::scalar('SELECT name FROM tenants WHERE id = :t', ['t' => $t]);
$st = "o.status IN ('APPROVED','PACKED','DISPATCHED','OUT_FOR_DELIVERY','DELIVERED')";
// the shop's state as the report defines it: its oldest default address
$stateOf = "(SELECT ra.state_code FROM retailer_addresses ra WHERE ra.retailer_id = o.retailer_id AND ra.is_default = 1 ORDER BY ra.created_at, ra.id LIMIT 1)";

if ($mode === 'info') {
    $i = static function (string $s) use ($name): void { echo "INFO  [$name] $s\n"; };
    $sum = static fn (string $w, array $p) => Database::selectOne("SELECT COUNT(*) n, COALESCE(SUM(o.total_amount),0) amt FROM orders o WHERE o.tenant_id = :t AND o.deleted_at IS NULL AND $st AND $w", $p + ['t' => $t]);
    $lastFrom = Clock::businessDate('Y-m-01', 'first day of last month');
    $lastTo = Clock::businessDate('Y-m-t', 'last day of last month');
    foreach ([['last month', $lastFrom, $lastTo], ['this month to date', Clock::monthStart(), Clock::businessDate()]] as [$lbl, $f, $to]) {
        [$a] = Clock::businessDayRangeUtc($f); [, $b] = Clock::businessDayRangeUtc($to);
        $old = $sum('o.order_date BETWEEN :a AND :b', ['a' => "$f 00:00:00", 'b' => "$to 23:59:59"]);
        $new = $sum('o.order_date >= :a AND o.order_date < :b', ['a' => $a, 'b' => $b]);
        $i(sprintf('%s %s..%s: old report (UTC days) %d orders %.2f; P34 (India days) %d orders %.2f; difference %+d orders %+.2f', $lbl, $f, $to, $old['n'], $old['amt'], $new['n'], $new['amt'], $new['n'] - $old['n'], $new['amt'] - $old['amt']));
    }
    [$a] = Clock::businessDayRangeUtc($lastFrom); [, $b] = Clock::businessDayRangeUtc(Clock::businessDate());
    $early = $sum("o.order_date >= :a AND o.order_date < :b AND TIME(o.order_date) >= '18:30:00'", ['a' => $a, 'b' => $b]);
    $i(sprintf('since %s: %d orders (%.2f) were placed 00:00–05:30 India time — the old report showed them on the previous date', $lastFrom, $early['n'], $early['amt']));
    $frac = $sum("o.order_date >= :a AND o.order_date < :b AND TIME(o.order_date) > '23:59:59'", ['a' => $a, 'b' => $b]);
    $i(sprintf('since %s: %d orders (%.2f) fell in the last second of a UTC day — the old report missed them', $lastFrom, $frac['n'], $frac['amt']));
    $prevDay = $lastTo;
    $extra = $sum('o.order_date BETWEEN :a AND :b', ['a' => "$prevDay 00:00:00", 'b' => "$prevDay 23:59:59"]);
    $i(sprintf("the old page's default 'this month' started on %s (browser date sent as UTC): it added %d orders (%.2f) of the previous month", $prevDay, $extra['n'], $extra['amt']));
    $dups = Database::select("SELECT ra.retailer_id, COUNT(*) k FROM retailer_addresses ra JOIN retailers r ON r.id = ra.retailer_id AND r.tenant_id = :t WHERE ra.is_default = 1 GROUP BY ra.retailer_id HAVING COUNT(*) > 1", ['t' => $t]);
    $over = 0.0; $on = 0;
    foreach ($dups as $d) { $x = $sum('o.retailer_id = :r AND o.order_date >= :a AND o.order_date < :b', ['r' => $d['retailer_id'], 'a' => $a, 'b' => $b]); $on += (int) $x['n']; $over += ((int) $d['k'] - 1) * (float) $x['amt']; }
    $i(sprintf('%d shop(s) have more than one default address; since %s their %d orders were counted more than once by the old report (over-count %.2f) — P34 counts each once', count($dups), $lastFrom, $on, $over));
    $done(0);
}

$code = $argv[4] ?? $root;
require_once "$code/src/Domain/SalesReportService.php";
require_once "$code/src/Http/Controllers/SalesReportController.php";
$rc = 0;
$ok = static function (bool $pass, string $label) use (&$rc, $name): void { echo ($pass ? 'PASS' : 'FAIL'), "  [$name] $label\n"; if (!$pass) { $rc = 1; } };
$eq = static fn ($a, $b): bool => abs((float) $a - (float) $b) < 0.005;
$before = Database::selectOne('SELECT (SELECT COUNT(*) FROM orders) o, (SELECT COUNT(*) FROM order_items) i, (SELECT COUNT(*) FROM audit_logs) a');

$admin = static function () use ($t): void { Auth::set(['id' => 'p34-check', 'tenant_id' => $t, 'role' => 'SUPER_ADMIN']); };
$admin();
$to = Clock::businessDate();
$from = Clock::businessDate('Y-m-d', '-89 days');
$q = ['period' => 'custom', 'from' => $from, 'to' => $to];
[$fu] = Clock::businessDayRangeUtc($from);
[, $tu] = Clock::businessDayRangeUtc($to);
$w = "o.tenant_id = :t AND o.deleted_at IS NULL AND $st AND o.order_date >= :a AND o.order_date < :b";
$p = ['t' => $t, 'a' => $fu, 'b' => $tu];

/** Independent figures for a filter set (optionally limited to one salesperson): orders, revenue, taxable, tax, round-off. */
$sqlFig = static function (array $flt, ?string $seScope = null) use ($w, $p, $stateOf): array {
    $par = $p; $n = 0; $ow = []; $lw = [];
    $in = static function (array $vals) use (&$par, &$n): string { $k = []; foreach ($vals as $v) { $par['x' . $n] = $v; $k[] = ':x' . $n++; } return implode(',', $k); };
    $real = static fn (array $v): array => array_values(array_filter($v, static fn ($x) => $x !== R::UNASSIGNED));
    // values of one filter are OR-ed; "Unassigned" adds the "no value" condition
    $either = static fn (array $v, callable $cond, string $nullCond): string => '(' . implode(' OR ', array_filter([
        $real($v) ? $cond($real($v)) : '', in_array(R::UNASSIGNED, $v, true) ? $nullCond : ''])) . ')';
    foreach ($flt as $k => $v) {
        $ow[] = match ($k) {
            'retailerIds' => $either($v, static fn ($r) => 'o.retailer_id IN (' . $in($r) . ')', '1=0'),
            'salesExecutiveIds' => $either($v, static fn ($r) => 'o.sales_executive_id IN (' . $in($r) . ')', 'o.sales_executive_id IS NULL'),
            'routeIds' => $either($v, static fn ($r) => 'o.retailer_id IN (SELECT id FROM retailers WHERE route_id IN (' . $in($r) . '))',
                'o.retailer_id IN (SELECT r2.id FROM retailers r2 LEFT JOIN routes rt2 ON rt2.id = r2.route_id WHERE rt2.id IS NULL)'),
            'areaIds' => $either($v, static fn ($r) => 'o.retailer_id IN (SELECT r2.id FROM retailers r2 JOIN routes rt2 ON rt2.id = r2.route_id WHERE rt2.area_id IN (' . $in($r) . '))',
                'o.retailer_id NOT IN (SELECT r2.id FROM retailers r2 JOIN routes rt2 ON rt2.id = r2.route_id JOIN areas a2 ON a2.id = rt2.area_id)'),
            'shopTypes' => $either($v, static fn ($r) => 'o.retailer_id IN (SELECT id FROM retailers WHERE shop_type IN (' . $in($r) . '))',
                "o.retailer_id IN (SELECT id FROM retailers WHERE shop_type IS NULL OR shop_type = '')"),
            'stateCodes' => $either($v, static fn ($r) => "$stateOf IN (" . $in($r) . ')', "COALESCE($stateOf, '') = ''"),
            default => '1=1',
        };
        $lw[] = match ($k) {
            'productIds' => $either($v, static fn ($r) => 'oi.product_id IN (' . $in($r) . ')', '1=0'),
            'categoryIds' => $either($v, static fn ($r) => 'oi.product_id IN (SELECT id FROM products WHERE category_id IN (' . $in($r) . '))',
                'oi.product_id IN (SELECT id FROM products WHERE category_id IS NULL)'),
            'brandIds' => $either($v, static fn ($r) => 'oi.product_id IN (SELECT id FROM products WHERE brand_id IN (' . $in($r) . '))',
                'oi.product_id IN (SELECT id FROM products WHERE brand_id IS NULL)'),
            default => '1=1',
        };
    }
    if ($seScope !== null) { $ow[] = 'o.sales_executive_id = :sescope'; $par['sescope'] = $seScope; }
    $o = implode(' AND ', array_merge([$w], $ow));
    $l = implode(' AND ', array_merge(['1=1'], $lw));
    $lineBasis = (bool) array_intersect(array_keys($flt), ['productIds', 'categoryIds', 'brandIds']);
    $lines = Database::selectOne("SELECT COUNT(DISTINCT o.id) n, COALESCE(SUM(oi.line_total),0) lt, COALESCE(SUM(oi.taxable_amount),0) tx,
            COALESCE(SUM(oi.cgst_amount+oi.sgst_amount+oi.igst_amount+oi.cess_amount),0) tax FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE $o AND $l", $par);
    $ord = Database::selectOne("SELECT COUNT(*) n, COALESCE(SUM(o.total_amount),0) amt, COALESCE(SUM(o.round_off),0) ro FROM orders o WHERE $o"
        . ($lineBasis ? " AND EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id AND $l)" : ''), $par);

    return ['n' => $lineBasis ? (int) $lines['n'] : (int) $ord['n'], 'rev' => $lineBasis ? (float) $lines['lt'] : (float) $ord['amt'],
        'tx' => (float) $lines['tx'], 'tax' => (float) $lines['tax'], 'ro' => (float) $ord['ro'], 'line' => $lineBasis];
};
$same = static fn (array $x, array $s): bool => $x['totals']['orders'] === $s['n'] && abs($x['totals']['revenue'] - $s['rev']) < 0.005
    && abs($x['totals']['taxable'] - $s['tx']) < 0.005 && abs($x['totals']['tax'] - $s['tax']) < 0.005
    && $x['revenueBasis'] === ($s['line'] ? 'matchingLines' : 'orderTotal');
$run = static fn (array $flt, string $dim = 'retailer') => R::report(R::resolve($q + $flt + ['dimension' => $dim]), true);
// the most-used values of a filter in the window (by eligible orders)
$top = static function (string $key, int $k) use ($w, $p, $stateOf): array {
    $expr = ['retailerIds' => 'o.retailer_id', 'salesExecutiveIds' => 'o.sales_executive_id', 'routeIds' => 'r.route_id', 'areaIds' => 'rt.area_id',
        'shopTypes' => "NULLIF(r.shop_type, '')", 'stateCodes' => "NULLIF($stateOf, '')", 'productIds' => 'oi.product_id',
        'categoryIds' => 'p.category_id', 'brandIds' => 'p.brand_id'][$key];

    return array_column(Database::select("SELECT $expr v, COUNT(DISTINCT o.id) n FROM orders o JOIN retailers r ON r.id = o.retailer_id
        LEFT JOIN routes rt ON rt.id = r.route_id JOIN order_items oi ON oi.order_id = o.id LEFT JOIN products p ON p.id = oi.product_id
        WHERE $w AND $expr IS NOT NULL GROUP BY v ORDER BY n DESC, v LIMIT $k", $p), 'v');
};
$keys = array_keys(R::FILTERS);
$short = ['retailerIds' => 'retailer', 'productIds' => 'product', 'categoryIds' => 'category', 'brandIds' => 'brand', 'areaIds' => 'area',
    'routeIds' => 'route', 'salesExecutiveIds' => 'salesperson', 'shopTypes' => 'shop type', 'stateCodes' => 'state'];
$tops = [];
$t1 = static function (string $k) use (&$tops): array { return array_slice($tops[$k] ?? [], 0, 1); };

try {
    // 1
    $d = R::resolve([]);
    $ok($d['period'] === 'thisMonth' && $d['from'] === Clock::monthStart() && $d['to'] === $to, "default period = this India month ($d[from] to $d[to])");

    // 2
    $r = $run([]); $s = $sqlFig([]);
    $ok($same($r, $s), sprintf('unfiltered %s to %s: %d orders, revenue %.2f, taxable %.2f, tax %.2f = SQL (%d, %.2f, %.2f, %.2f)', $from, $to,
        $r['totals']['orders'], $r['totals']['revenue'], $r['totals']['taxable'], $r['totals']['tax'], $s['n'], $s['rev'], $s['tx'], $s['tax']));

    // 3
    $bad = [];
    $allLines = (float) Database::scalar("SELECT COALESCE(SUM(oi.line_total),0) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE $w", $p);
    foreach (array_keys(R::DIMENSIONS) as $dim) {
        $x = $run([], $dim);
        $expect = in_array($dim, ['product', 'category', 'brand'], true) ? $allLines : $s['rev'];
        if (!$eq(array_sum(array_column($x['rows'], 'revenue')), $x['totals']['revenue']) || !$eq($x['totals']['revenue'], $expect)
            || $x['totals']['orders'] !== $s['n'] || !$eq($x['totals']['taxable'], $s['tx'])) { $bad[] = $dim; }
    }
    $ok($bad === [], '12 groupings: rows add up to the totals, totals = SQL' . ($bad ? ' — differ: ' . implode(',', $bad) : ''));

    // 4 and 5
    foreach ($keys as $k) { $tops[$k] = $top($k, 2); }
    foreach ([1 => 'one value each', 2 => 'two values each (OR)'] as $nv => $lbl) {
        $bad = []; $tested = []; $none = [];
        foreach ($keys as $k) {
            $vals = array_slice($tops[$k], 0, $nv);
            if (count($vals) < $nv) { $none[] = $short[$k]; continue; }
            $x = $run([$k => $vals]); $sq = $sqlFig([$k => $vals]);
            $tested[] = $short[$k] . ' ' . $x['totals']['orders'];
            if (!$same($x, $sq) || !$eq(array_sum(array_column($x['rows'], 'revenue')), $x['totals']['revenue'])) {
                $bad[] = sprintf('%s (report %d/%.2f, SQL %d/%.2f)', $short[$k], $x['totals']['orders'], $x['totals']['revenue'], $sq['n'], $sq['rev']);
            }
        }
        if ($nv === 2) {
            $x = $run(['salesExecutiveIds' => [R::UNASSIGNED]]); $sq = $sqlFig(['salesExecutiveIds' => [R::UNASSIGNED]]);
            $tested[] = 'unassigned salesperson ' . $x['totals']['orders'];
            if (!$same($x, $sq)) { $bad[] = 'unassigned salesperson'; }
        }
        $ok($bad === [], "filters, $lbl = SQL (orders, revenue, taxable, tax, basis): " . implode(', ', $tested)
            . ($none ? ' — not enough values in the window: ' . implode(', ', $none) : '') . ($bad ? ' — DIFFER: ' . implode('; ', $bad) : ''));
    }

    // 6
    $combos = [['salesExecutiveIds', 'productIds'], ['areaIds', 'brandIds'], ['retailerIds', 'categoryIds'], ['routeIds', 'shopTypes', 'stateCodes'],
        ['salesExecutiveIds', 'areaIds'], $keys];
    $bad = []; $tested = [];
    foreach ($combos as $c) {
        $flt = []; foreach ($c as $k) { if ($t1($k)) { $flt[$k] = $t1($k); } }
        if (count($flt) < 2) { continue; }
        $x = $run($flt); $sq = $sqlFig($flt);
        $tag = count($flt) === 9 ? 'all nine' : implode('+', array_map(static fn ($k) => $short[$k], array_keys($flt)));
        $tested[] = "$tag {$x['totals']['orders']}";
        $parts = true; foreach ($flt as $k => $v) { if ($x['totals']['orders'] > $run([$k => $v])['totals']['orders']) { $parts = false; } }
        $g = $run($flt, count($flt) === 9 ? 'month' : 'route');
        if (!$same($x, $sq) || !$parts || !$eq(array_sum(array_column($g['rows'], 'revenue')), $x['totals']['revenue'])) { $bad[] = $tag; }
    }
    $ok($bad === [] && $tested !== [], 'combined filters (AND) = SQL, never more than any single part, groupings under them add up: '
        . implode(', ', $tested) . ($bad ? ' — DIFFER: ' . implode(', ', $bad) : ''));

    // 7
    $bad = []; $tested = [];
    foreach (['productIds' => 'oi2.product_id = :v', 'categoryIds' => 'oi2.product_id IN (SELECT id FROM products WHERE category_id = :v)',
              'brandIds' => 'oi2.product_id IN (SELECT id FROM products WHERE brand_id = :v)'] as $k => $cond) {
        if (!$t1($k)) { continue; }
        $x = $run([$k => $t1($k)]); $sq = $sqlFig([$k => $t1($k)]);
        $whole = (float) Database::scalar("SELECT COALESCE(SUM(o.total_amount),0) FROM orders o WHERE $w AND EXISTS (SELECT 1 FROM order_items oi2 WHERE oi2.order_id = o.id AND $cond)", $p + ['v' => $t1($k)[0]]);
        $tested[] = sprintf('%s lines %.2f of whole orders %.2f, round-off excluded %.2f', $short[$k], $x['totals']['revenue'], $whole, $x['totals']['roundOffExcluded']);
        if (!$same($x, $sq) || !$eq($x['totals']['roundOffExcluded'], $sq['ro']) || $x['totals']['revenue'] > $whole + 0.005) { $bad[] = $short[$k]; }
    }
    if ($t1('retailerIds')) {
        $x = $run(['retailerIds' => $t1('retailerIds')], 'product');
        $lt = (float) Database::scalar("SELECT COALESCE(SUM(oi.line_total),0) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE $w AND o.retailer_id = :r", $p + ['r' => $t1('retailerIds')[0]]);
        $tested[] = sprintf('one retailer grouped by product %.2f', $x['totals']['revenue']);
        if (!$eq($x['totals']['revenue'], $lt) || !$eq(array_sum(array_column($x['rows'], 'revenue')), $lt) || $x['revenueBasis'] !== 'matchingLines') { $bad[] = 'retailer by product'; }
    }
    $ok($bad === [], 'line-based totals = matching lines only (never more than the whole orders), round-off excluded = SQL: '
        . implode('; ', $tested) . ($bad ? ' — DIFFER: ' . implode(', ', $bad) : ''));

    // 8
    $cnt = static fn (string $sql): int => (int) Database::scalar($sql, ['t' => $t]);
    $want = [
        'retailer' => $cnt('SELECT COUNT(*) FROM retailers WHERE tenant_id = :t'),
        'product' => $cnt('SELECT COUNT(*) FROM products WHERE tenant_id = :t'),
        'category' => $cnt('SELECT COUNT(*) FROM categories WHERE tenant_id = :t') + 1,
        'brand' => $cnt('SELECT COUNT(*) FROM brands WHERE tenant_id = :t') + 1,
        'area' => $cnt('SELECT COUNT(*) FROM areas WHERE tenant_id = :t') + 1,
        'route' => $cnt('SELECT COUNT(*) FROM routes WHERE tenant_id = :t') + 1,
        'salesExecutive' => $cnt('SELECT COUNT(*) FROM sales_executives se JOIN users u ON u.id = se.user_id WHERE se.tenant_id = :t') + 1,
        'shopType' => $cnt("SELECT COUNT(DISTINCT shop_type) FROM retailers WHERE tenant_id = :t AND shop_type IS NOT NULL AND shop_type <> ''") + 1,
        'state' => $cnt("SELECT COUNT(DISTINCT s) FROM (SELECT (SELECT ra.state_code FROM retailer_addresses ra WHERE ra.retailer_id = r.id AND ra.is_default = 1
            ORDER BY ra.created_at, ra.id LIMIT 1) s FROM retailers r WHERE r.tenant_id = :t) x WHERE s IS NOT NULL AND s <> ''") + 1,
    ];
    $got = []; $bad = [];
    foreach ($want as $type => $n) { $got[$type] = R::options($type, '', 1, 100)['total']; if ($got[$type] !== $n) { $bad[] = "$type {$got[$type]}≠$n"; } }
    $ok($bad === [], 'nine option lists = SQL (inactive/deleted included, +1 "Unassigned" where it applies): '
        . implode(', ', array_map(static fn ($k, $v) => "$k $v", array_keys($got), $got)) . ($bad ? ' — DIFFER: ' . implode(', ', $bad) : ''));

    // 9
    $bad = []; $tested = [];
    $comb = array_filter(['salesExecutiveIds' => $t1('salesExecutiveIds'), 'productIds' => $t1('productIds')]);
    foreach (['unfiltered' => [], 'combined' => $comb] as $lbl => $flt) {
        $x = $flt === [] ? $r : $run($flt);
        $sheet = SalesReportController::sheet($x); $tl = $sheet[3];
        $tested[] = sprintf('%s %d lines, total %d orders %.2f', $lbl, count($sheet[2]), $tl[2], $tl[count($tl) - 2]);
        $meta = implode(' ', array_map(static fn ($m) => implode(' ', array_map('strval', (array) $m)), $sheet[0]));
        if ($tl[0] !== 'Total' || $tl[2] !== $x['totals']['orders'] || !$eq($tl[count($tl) - 2], $x['totals']['revenue']) || count($sheet[2]) !== count($x['rows'])
            || array_filter(array_keys($flt), static fn ($k) => !str_contains($meta, R::FILTERS[$k]['label'])) !== []) { $bad[] = $lbl; }
    }
    $ok($bad === [], 'download sheet (CSV and Excel share it): every group, filters listed, Total line = screen: ' . implode('; ', $tested) . ($bad ? ' — DIFFER: ' . implode(', ', $bad) : ''));

    // 10
    $ses = array_column(Database::select("SELECT o.sales_executive_id id FROM orders o WHERE $w AND o.sales_executive_id IS NOT NULL GROUP BY o.sales_executive_id ORDER BY COUNT(*) DESC, o.sales_executive_id LIMIT 2", $p), 'id');
    if ($ses) {
        $me = $ses[0];
        $other = $ses[1] ?? (string) Database::scalar('SELECT id FROM sales_executives WHERE tenant_id = :t AND id <> :me LIMIT 1', ['t' => $t, 'me' => $me]);
        Auth::set(['id' => 'p34-check-se', 'tenant_id' => $t, 'role' => 'SALES_EXECUTIVE', 'sales_executive_id' => $me]);
        $bad = [];
        $x = $run([]); if (!$same($x, $sqlFig([], $me))) { $bad[] = 'unfiltered'; }
        $withProd = 'n/a';
        if ($t1('productIds')) { $x2 = $run(['productIds' => $t1('productIds')]); $withProd = (string) $x2['totals']['orders'];
            if (!$same($x2, $sqlFig(['productIds' => $t1('productIds')], $me))) { $bad[] = 'with product filter'; } }
        $nOther = 'n/a';
        if ($other !== '') {
            $nOther = (string) $run(['salesExecutiveIds' => [$other]])['totals']['orders'];
            if ($nOther !== '0') { $bad[] = "another salesperson's ID gave $nOther orders"; }
            if ((R::labels('salesExecutive', [$other])[0]['found'] ?? true) !== false) { $bad[] = "another salesperson's name revealed"; }
        }
        if (array_column(R::options('salesExecutive', '', 1, 100)['items'], 'id') !== [$me]) { $bad[] = 'salesperson list is not only themself'; }
        $myShops = (int) Database::scalar('SELECT COUNT(*) FROM retailers r WHERE r.tenant_id = :t AND (r.sales_executive_id = :me OR EXISTS (SELECT 1 FROM orders os WHERE os.retailer_id = r.id AND os.sales_executive_id = :me2))',
            ['t' => $t, 'me' => $me, 'me2' => $me]);
        $shopOpts = R::options('retailer', '', 1, 100)['total'];
        if ($shopOpts !== $myShops) { $bad[] = "retailer list $shopOpts ≠ assigned or sold $myShops"; }
        if (SalesReportController::sheet($x)[3][2] !== $x['totals']['orders']) { $bad[] = 'download'; }
        $admin();
        $ok($bad === [], sprintf("salesperson %s…: own %d orders (%.2f) = SQL, own with a product filter %s = SQL, another salesperson's ID → %s orders and not named, salesperson list = only themself, retailer list %d = assigned or sold, download = screen",
            substr($me, 0, 8), $x['totals']['orders'], $x['totals']['revenue'], $withProd, $nOther, $shopOpts) . ($bad ? ' — FAILED: ' . implode('; ', $bad) : ''));
    } else {
        $ok(true, 'salesperson permissions: no salesperson sales in the window (nothing to compare)');
    }
} catch (\Throwable $e) {
    $admin();
    $ok(false, 'error: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}
$after = Database::selectOne('SELECT (SELECT COUNT(*) FROM orders) o, (SELECT COUNT(*) FROM order_items) i, (SELECT COUNT(*) FROM audit_logs) a');
$ok($before == $after, 'nothing written (orders, order lines, audit log unchanged; READ ONLY transaction)');
$done($rc);
