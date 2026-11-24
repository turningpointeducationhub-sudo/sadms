<?php declare(strict_types=1);

/**
 * P34 — Sales Reports filters. Real HTTP through test_sales_report_filters_router.php (routes as in src/routes.php),
 * fictional data from test_sales_report_filters_seed.php (expected figures are worked out by hand in that file's header).
 *
 * Build once (P34_DB_PORT, default 3325):
 *   CREATE DATABASE sadms_p34_sales_report_test; mariadb-dump --no-data sadms_p32_today_bookings_test | mariadb … that db
 * Run: php test_sales_report_filters.php
 */

putenv('DB_HOST=' . (getenv('P34_DB_HOST') ?: '127.0.0.1'));
putenv('DB_PORT=' . (getenv('P34_DB_PORT') ?: '3325'));
putenv('DB_NAME=' . (getenv('P34_DB_NAME') ?: 'sadms_p34_sales_report_test'));
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/test_sales_report_filters_seed.php';

use App\Core\Database;

$pass = 0;
$fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; }
    catch (\Throwable $e) { echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n"; $fail++; }
}
function same(mixed $e, mixed $a, string $c = ''): void { if ($e !== $a) { throw new \RuntimeException("$c: expected " . var_export($e, true) . ', got ' . var_export($a, true)); } }
function money(float $e, mixed $a, string $c): void { if (!is_numeric($a) || abs($e - (float) $a) > 0.004) { throw new \RuntimeException("$c: expected $e, got " . var_export($a, true)); } }

const PORT = 8934;

// --- the routes under test must be the live ones -------------------------------------------------------------------------
$routes = file_get_contents(__DIR__ . '/src/routes.php');
foreach (["\$router->get('/reports/sales-report', [\$salesReport, 'report'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);",
          "\$router->get('/reports/sales-report/options', [\$salesReport, 'options'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);",
          "\$router->get('/reports/sales-report/export.csv', [\$salesReport, 'exportCsv'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);",
          "\$router->get('/reports/sales-report/export.xlsx', [\$salesReport, 'exportXlsx'], ['SUPER_ADMIN', 'SALES_EXECUTIVE']);",
          "\$router->get('/reports/sales', [\$reports, 'sales'], \$orderReaders);"] as $line) {
    if (!str_contains($routes, $line)) {
        fwrite(STDERR, "src/routes.php no longer contains: $line — update this test's router first.\n");
        exit(2);
    }
}

p34_seed();

$server = proc_open(['php', '-S', '127.0.0.1:' . PORT, __DIR__ . '/test_sales_report_filters_router.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', getenv('P34_ROUTER_LOG') ?: '/dev/null', 'a']], $pipes, null,
    ['P34_DB_HOST' => getenv('DB_HOST'), 'P34_DB_PORT' => getenv('DB_PORT'), 'P34_DB_NAME' => getenv('DB_NAME'), 'PATH' => getenv('PATH')]);
register_shutdown_function(static function () use ($server): void { proc_terminate($server); });
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) { usleep(100_000); }

const WHO = [
    'admin' => ['SUPER_ADMIN', ADMIN, T, null, null], 'ravi' => ['SALES_EXECUTIVE', SE1_USER, T, SE1, null],
    'ret' => ['RETAILER', RET_USER, T, null, R1], 'driver' => ['DRIVER', DRV_USER, T, null, null],
    'admin2' => ['SUPER_ADMIN', ADMIN2, T2, null, null],
];
/** @return array{0:int,1:mixed,2:string} status, decoded JSON (or null), raw body */
function http(string $who, string $path, array $query = [], ?string $now = null): array
{
    [$role, $user, $tenant, $se, $retailer] = WHO[$who];
    $headers = ["X-Test-Role: $role", "X-Test-User: $user", "X-Test-Tenant: $tenant"];
    if ($se !== null) $headers[] = "X-Test-SE: $se";
    if ($retailer !== null) $headers[] = "X-Test-Retailer: $retailer";
    if ($now !== null) $headers[] = "X-Test-Now: $now";
    $ch = curl_init('http://127.0.0.1:' . PORT . $path . ($query ? '?' . http_build_query($query) : ''));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers]);
    $raw = (string) curl_exec($ch);

    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($raw, true), $raw];
}
function report(array $q, string $who = 'admin', ?string $now = null): array
{
    [$status, $json, $raw] = http($who, '/reports/sales-report', $q, $now);
    if ($status !== 200) {
        throw new \RuntimeException("HTTP $status: " . substr($raw, 0, 400));
    }

    return $json['data'];
}
const OCT = ['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31'];
function row(array $r, string $key): array
{
    foreach ($r['rows'] as $row) { if ($row['key'] === $key) return $row; }
    throw new \RuntimeException("no row $key in " . implode(',', array_column($r['rows'], 'key')));
}
function units(array $list): array
{
    $out = [];
    foreach ($list as $u) { $out[$u['unitCode']] = (float) $u['quantity']; }
    ksort($out);

    return $out;
}

// --- 1. unfiltered month ---------------------------------------------------------------------------------------------------
check('1. October, no filters: only eligible orders (PENDING/CANCELLED/deleted/other company/November excluded)', function () {
    $r = report(OCT);
    same(5, $r['totals']['orders'], 'orders O1 O2 O3 O7 O13');
    money(1991.20, $r['totals']['revenue'], 'revenue = order totals incl. O3 round-off −0.40');
    money(1920.00, $r['totals']['taxable'], 'taxable');
    money(71.60, $r['totals']['tax'], 'tax');
    money(38.4, $r['totals']['weightKg'], 'weight');
    money(2.0, $r['totals']['volumeLtr'], 'volume');
    same(['KG' => 36.0, 'LTR' => 2.0, 'PCS' => 6.0], units($r['totals']['quantityByUnitCode']), 'units kept separate');
    same('orderTotal', $r['revenueBasis'], 'basis');
    same(0.0, (float) $r['totals']['roundOffExcluded'], 'no round-off excluded');
});
check('2. group by retailer: rows add up to the totals; a shop with two default addresses is counted once', function () {
    $r = report(OCT);
    money(853.00, row($r, R1)['revenue'], 'Anand O1+O2');
    same(2, row($r, R1)['orders'], 'Anand orders');
    money(1085.70, row($r, R2)['revenue'], 'Balaji O3+O13');
    money(52.50, row($r, R4)['revenue'], 'Dev General (two default addresses) once');
    money(1991.20, array_sum(array_column($r['rows'], 'revenue')), 'rows sum = total');
    same(R2, $r['rows'][0]['key'], 'ranked by revenue');
});

// --- 3. every filter alone -----------------------------------------------------------------------------------------------
check('3a. Retailer filter alone', function () {
    $r = report(OCT + ['retailerIds' => [R1]]);
    same(2, $r['totals']['orders'], 'orders'); money(853.00, $r['totals']['revenue'], 'revenue');
});
check('3b. Product filter alone, no category/brand needed: only the matching lines of mixed orders', function () {
    $r = report(OCT + ['productIds' => [P_RICE]]);
    same(3, $r['totals']['orders'], 'O1 O3 O7');
    money(840.00, $r['totals']['revenue'], '525 + 262.50 + 52.50 — not O1 735 / O3 1062.10');
    money(800.00, $r['totals']['taxable'], 'taxable'); money(40.00, $r['totals']['tax'], 'tax');
    same(['KG' => 16.0], units($r['totals']['quantityByUnitCode']), 'only rice KG');
    same('matchingLines', $r['revenueBasis'], 'basis');
    money(-0.40, $r['totals']['roundOffExcluded'], 'O3 round-off reported, not spread');
    money(525.00, row($r, R1)['revenue'], 'Anand: rice line only');
});
check('3c. Category filter alone', function () {
    $r = report(OCT + ['categoryIds' => [C_GRAIN]]);
    same(3, $r['totals']['orders'], 'orders'); money(1640.00, $r['totals']['revenue'], 'rice+atta lines');
});
check('3d. Brand filter alone', function () {
    $r = report(OCT + ['brandIds' => [B_SUN]]);
    same(3, $r['totals']['orders'], 'orders'); money(1050.00, $r['totals']['revenue'], 'rice+oil lines');
});
check('3e. Area filter alone', function () {
    $r = report(OCT + ['areaIds' => [A_PUNE]]);
    same(4, $r['totals']['orders'], 'orders'); money(1938.70, $r['totals']['revenue'], 'Anand + Balaji');
});
check('3f. Route/Beat filter alone', function () {
    $r = report(OCT + ['routeIds' => [RT_HADP]]);
    same(2, $r['totals']['orders'], 'orders'); money(1085.70, $r['totals']['revenue'], 'Balaji');
});
check('3g. Salesperson filter alone (inactive salesperson still reportable)', function () {
    $r = report(OCT + ['salesExecutiveIds' => [SE2]]);
    same(1, $r['totals']['orders'], 'orders'); money(118.00, $r['totals']['revenue'], 'Meena O2');
    same('inactive', $r['appliedFilters'][0]['values'][0]['status'], 'labelled inactive');
});
check('3h. Shop type filter alone', function () {
    $r = report(OCT + ['shopTypes' => ['Supermarket']]);
    same(2, $r['totals']['orders'], 'orders'); money(1085.70, $r['totals']['revenue'], 'Balaji');
});
check('3i. State filter alone', function () {
    $r = report(OCT + ['stateCodes' => ['27']]);
    same(5, $r['totals']['orders'], 'orders'); money(1991.20, $r['totals']['revenue'], 'all Maharashtra shops');
    same('Maharashtra', $r['appliedFilters'][0]['values'][0]['detail'], 'state name');
    same(0, report(OCT + ['stateCodes' => ['29']])['totals']['orders'], 'the newer second default address is not used');
});
check('3j. "Unassigned" values: no salesperson / no category / no area', function () {
    money(52.50, report(OCT + ['salesExecutiveIds' => ['__unassigned__']])['totals']['revenue'], 'no salesperson');
    money(141.60, report(OCT + ['categoryIds' => ['__unassigned__']])['totals']['revenue'], 'soap lines');
    money(52.50, report(OCT + ['areaIds' => ['__unassigned__']])['totals']['revenue'], 'no route');
    money(52.50, report(OCT + ['shopTypes' => ['__unassigned__']])['totals']['revenue'], 'no shop type');
});

// --- 4. several values in one filter = OR; several filters = AND -----------------------------------------------------------
check('4a. Product A + Product B = either; an order holding both is counted once', function () {
    $r = report(OCT + ['productIds' => [P_RICE, P_OIL]]);
    same(3, $r['totals']['orders'], 'O1 once'); money(1050.00, $r['totals']['revenue'], '735 + 262.50 + 52.50');
});
check('4b. Product + Salesperson = that product sold through that salesperson', function () {
    $r = report(OCT + ['productIds' => [P_RICE], 'salesExecutiveIds' => [SE1]]);
    same(2, $r['totals']['orders'], 'O1 O3'); money(787.50, $r['totals']['revenue'], '525 + 262.50');
});
check('4c. Area + Brand, grouped by Route/Beat', function () {
    $r = report(OCT + ['areaIds' => [A_PUNE], 'brandIds' => [B_SUN], 'dimension' => 'route']);
    money(735.00, row($r, RT_KOTH)['revenue'], 'Kothrud: O1 rice + oil');
    money(262.50, row($r, RT_HADP)['revenue'], 'Hadapsar: O3 rice only');
    money(997.50, $r['totals']['revenue'], 'total');
});
check('4d. Retailer + group by Product = what that shop bought', function () {
    $r = report(OCT + ['retailerIds' => [R1], 'dimension' => 'product']);
    same([P_RICE, P_OIL, P_SOAP], array_column($r['rows'], 'key'), 'products by revenue');
    money(853.00, $r['totals']['revenue'], 'sum of lines (no round-off on these orders)');
});
check('4e. Salesperson + Product + custom dates, grouped by Retailer', function () {
    $r = report(['period' => 'custom', 'from' => '2026-10-10', 'to' => '2026-10-31', 'productIds' => [P_RICE], 'salesExecutiveIds' => [SE1], 'dimension' => 'retailer']);
    same([R2], array_column($r['rows'], 'key'), 'only Balaji (O1 is before 10 Oct)'); money(262.50, $r['totals']['revenue'], 'rice in O3');
});
check('4f. Incompatible combination = proper empty result (nothing discarded)', function () {
    $r = report(OCT + ['productIds' => [P_SOAP], 'categoryIds' => [C_GRAIN]]);
    same(0, $r['totals']['orders'], 'orders'); same([], $r['rows'], 'rows'); money(0, $r['totals']['revenue'], 'revenue');
    same(2, count($r['appliedFilters']), 'both selections still reported back');
});
check('4g. Product filter grouped by Category / Brand / Salesperson', function () {
    $r = report(OCT + ['productIds' => [P_RICE, P_SOAP], 'dimension' => 'category']);
    money(840.00, row($r, C_GRAIN)['revenue'], 'grain = rice lines'); money(141.60, row($r, '__unassigned__')['revenue'], 'soap: unassigned');
    $r = report(OCT + ['productIds' => [P_RICE], 'dimension' => 'salesExecutive']);
    money(787.50, row($r, SE1)['revenue'], 'Ravi'); money(52.50, row($r, '__unassigned__')['revenue'], 'no salesperson');
});

// --- 5. grouping & measure switch with filters applied --------------------------------------------------------------------
check('5. Every grouping and every measure keeps the same filtered totals', function () {
    $base = null;
    foreach (['retailer', 'product', 'category', 'brand', 'area', 'route', 'salesExecutive', 'shopType', 'state', 'date', 'week', 'month'] as $dim) {
        foreach (['revenue', 'weightKg', 'volumeLtr', 'quantity', 'orders'] as $metric) {
            $r = report(OCT + ['brandIds' => [B_SUN], 'areaIds' => [A_PUNE], 'dimension' => $dim, 'metric' => $metric]);
            $t = [$r['totals']['orders'], $r['totals']['revenue'], $r['totals']['taxable'], $r['totals']['weightKg']];
            $base ??= $t;
            same($base, $t, "$dim/$metric totals");
            money($t[1], array_sum(array_column($r['rows'], 'revenue')), "$dim/$metric rows add up");
            same(count($r['rows']), $r['pagination']['totalGroups'], "$dim groups");
        }
    }
});

// --- 6. IST boundaries -------------------------------------------------------------------------------------------------------
check('6a. IST midnight: 01 Oct 00:00:00.000 IST is October, 30 Sep 23:59:59.900 IST is September', function () {
    $sep = report(['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-09-30']);
    same(1, $sep['totals']['orders'], 'only O4 (whole last second of the To day included)'); money(945.00, $sep['totals']['revenue'], 'O4');
    $oct1 = report(['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-01']);
    same(1, $oct1['totals']['orders'], 'O7 on 1 Oct'); money(52.50, $oct1['totals']['revenue'], 'O7');
});
check('6b. Date wise: one row per IST day, chronological (00:10 IST order on its IST date)', function () {
    $r = report(OCT + ['dimension' => 'date']);
    same(['2026-10-01', '2026-10-05', '2026-10-12', '2026-10-20', '2026-10-28'], array_column($r['rows'], 'key'), 'days');
    same('12 Oct 2026 (Mon)', row($r, '2026-10-12')['name'], 'label');
});
check('6c. Week wise: Monday–Sunday, labelled with dates; a week cut by the range says so', function () {
    $r = report(OCT + ['dimension' => 'week']);
    same(['2026-09-28', '2026-10-05', '2026-10-12', '2026-10-19', '2026-10-26'], array_column($r['rows'], 'key'), 'week starts (Mondays)');
    same('28 Sep 2026 – 04 Oct 2026', row($r, '2026-09-28')['name'], 'label');
    same('Only 01 Oct – 04 Oct 2026 in range', row($r, '2026-09-28')['detail'], 'clipped');
    money(118.00, row($r, '2026-10-12')['revenue'], 'Monday 00:10 IST order in the new week');
    same(null, row($r, '2026-10-12')['detail'], 'full week: no note');
});
check('6d. Month wise and the year boundary (01 Jan 00:15 IST = 31 Dec UTC)', function () {
    $r = report(['period' => 'custom', 'from' => '2025-12-01', 'to' => '2026-01-31', 'dimension' => 'month']);
    same(['2025-12', '2026-01'], array_column($r['rows'], 'key'), 'months');
    money(105.00, row($r, '2025-12')['revenue'], 'Dec = O11'); money(210.00, row($r, '2026-01')['revenue'], 'Jan = O12');
    same('January 2026', row($r, '2026-01')['name'], 'label');
    $w = report(['period' => 'custom', 'from' => '2025-12-01', 'to' => '2026-01-31', 'dimension' => 'week']);
    same(['2025-12-29'], array_column($w['rows'], 'key'), 'one week across the year end');
    money(315.00, $w['rows'][0]['revenue'], 'both orders');
});
check('6e. Presets resolve on the IST calendar (now = 27 Oct 18:45 UTC = 28 Oct 00:15 IST)', function () {
    $now = '2026-10-27T18:45:00Z';
    $expect = ['today' => ['2026-10-28', '2026-10-28', 1], 'yesterday' => ['2026-10-27', '2026-10-27', 0],
               'thisWeek' => ['2026-10-26', '2026-10-28', 1], 'thisMonth' => ['2026-10-01', '2026-10-28', 5],
               'lastMonth' => ['2026-09-01', '2026-09-30', 1]];
    foreach ($expect as $period => [$from, $to, $orders]) {
        $r = report(['period' => $period], 'admin', $now);
        same([$from, $to, $orders], [$r['from'], $r['to'], $r['totals']['orders']], $period);
    }
    $default = report([], 'admin', $now);
    same(['thisMonth', 'retailer', 'revenue'], [$default['period'], $default['dimension'], $default['metric']], 'documented default');
    $jan = report(['period' => 'lastMonth'], 'admin', '2026-01-10T06:00:00Z');
    same(['2025-12-01', '2025-12-31'], [$jan['from'], $jan['to']], 'last month across a year');
});

// --- 7. invalid input --------------------------------------------------------------------------------------------------------
check('7. Invalid dates, period, grouping, measure and IDs are refused with 422', function () {
    foreach ([['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-01'], ['period' => 'custom', 'from' => '2026-10-10', 'to' => '2026-10-01'],
              ['period' => 'custom', 'from' => '', 'to' => '2026-10-01'], ['period' => 'custom', 'from' => '10/01/2026', 'to' => '2026-10-01'],
              ['period' => 'custom', 'from' => '2015-01-01', 'to' => '2026-10-01'], ['period' => 'fortnight'], ['dimension' => 'colour'],
              ['metric' => 'profit'], ['productIds' => ['1 OR 1=1']], ['retailerIds' => ['__unassigned__']],
              ['productIds' => array_map(static fn ($i) => sprintf('e3000000-0000-0000-0000-%012d', $i), range(1, 201))]] as $q) {
        [$status, $json] = http('admin', '/reports/sales-report', $q);
        same(422, $status, json_encode($q));
    }
    [, $json] = http('admin', '/reports/sales-report', ['period' => 'custom', 'from' => '2026-10-10', 'to' => '2026-10-01']);
    same(['To date must be on or after From date.'], $json['error']['details']['to'] ?? null, 'message for the form');
});

// --- 8. permissions and company isolation ---------------------------------------------------------------------------------
check('8a. Retailer and driver logins are refused on every Sales Report endpoint', function () {
    foreach (['ret', 'driver'] as $who) {
        foreach (['/reports/sales-report', '/reports/sales-report/options', '/reports/sales-report/export.csv', '/reports/sales-report/export.xlsx'] as $p) {
            same(403, http($who, $p, ['type' => 'retailer'])[0], "$who $p");
        }
    }
});
check('8b. A salesperson sees only their own orders, even when filtering on someone else', function () {
    $r = report(OCT, 'ravi');
    same(3, $r['totals']['orders'], 'O1 O3 O13'); money(1820.70, $r['totals']['revenue'], 'Ravi');
    same(0, report(OCT + ['salesExecutiveIds' => [SE2]], 'ravi')['totals']['orders'], 'Meena\'s order hidden');
});
check('8c. A salesperson\'s option lists are limited to them', function () {
    [, $j] = http('ravi', '/reports/sales-report/options', ['type' => 'salesExecutive']);
    same([SE1], array_column($j['data']['items'], 'id'), 'only themself, no "Unassigned"');
    [, $j] = http('ravi', '/reports/sales-report/options', ['type' => 'retailer', 'search' => 'a']);
    $ids = array_column($j['data']['items'], 'id');
    same(true, in_array(R1, $ids, true) && in_array(R2, $ids, true), 'assigned shop + shop they sold to');
    same(false, in_array(R3, $ids, true) || in_array(R4, $ids, true), 'other shops hidden');
});
check('8d. Another company sees none of these sales or records, and our IDs match nothing for them', function () {
    $r = report(OCT, 'admin2');
    same(1, $r['totals']['orders'], 'only its own O9'); money(900.00, $r['totals']['revenue'], 'O9');
    $r = report(OCT + ['retailerIds' => [R1]], 'admin2');
    same(0, $r['totals']['orders'], 'foreign retailer ID');
    same(false, $r['appliedFilters'][0]['values'][0]['found'], 'label not disclosed');
    same('Not available', $r['appliedFilters'][0]['values'][0]['label'], 'label');
    [, $j] = http('admin2', '/reports/sales-report/options', ['type' => 'product']);
    same([P_T2], array_values(array_diff(array_column($j['data']['items'], 'id'), ['__unassigned__'])), 'own products only');
    [, $j] = http('admin2', '/reports/sales-report/options', ['type' => 'retailer', 'ids' => [R1, R_T2]]);
    same([false, true], array_column($j['data']['items'], 'found'), 'label lookup scoped');
});

// --- 9. option lists -----------------------------------------------------------------------------------------------------------
check('9a. Retailer options: every shop reachable through pages, inactive/deleted included and labelled', function () {
    $all = [];
    for ($page = 1; $page <= 10; $page++) {
        [, $j] = http('admin', '/reports/sales-report/options', ['type' => 'retailer', 'page' => $page, 'perPage' => 50]);
        $all = [...$all, ...$j['data']['items']];
        if ($page >= $j['data']['totalPages']) break;
    }
    same(124, $j['data']['total'], 'total'); same(124, count($all), 'all loaded through pages');
    same(124, count(array_unique(array_column($all, 'id'))), 'no repeats across pages');
    $chitra = array_values(array_filter($all, static fn ($o) => $o['id'] === R3))[0];
    same('deleted', $chitra['status'], 'deleted shop listed and labelled');
    same(R3, end($all)['id'], 'inactive/deleted listed after active');
});
check('9b. Search runs on the server over name, code and owner', function () {
    [, $j] = http('admin', '/reports/sales-report/options', ['type' => 'retailer', 'search' => 'Zeta Shop 11']);
    same(10, $j['data']['total'], 'Zeta Shop 110–119');
    [, $j] = http('admin', '/reports/sales-report/options', ['type' => 'retailer', 'search' => 'Patil']);
    same([R1], array_column($j['data']['items'], 'id'), 'owner');
    [, $j] = http('admin', '/reports/sales-report/options', ['type' => 'retailer', 'search' => 'BAL-002']);
    same([R2], array_column($j['data']['items'], 'id'), 'code');
    [, $j] = http('admin', '/reports/sales-report/options', ['type' => 'product', 'search' => 'OIL-1']);
    same([P_OIL], array_column($j['data']['items'], 'id'), 'product code');
    [, $j] = http('admin', '/reports/sales-report/options', ['type' => 'retailer', 'search' => '50%_']);
    same(0, $j['data']['total'], 'wildcards are literal');
});
check('9c. Every other selector lists its records (with Unassigned where sales can lack the value)', function () {
    $expect = ['product' => [P_RICE, P_ATTA, P_OIL, P_SOAP, P_OLD], 'category' => ['__unassigned__', C_OIL, C_GRAIN],
               'brand' => ['__unassigned__', B_FARM, B_SUN], 'area' => ['__unassigned__', A_PUNE, A_NSK],
               'route' => ['__unassigned__', RT_HADP, RT_KOTH, RT_NSK], 'salesExecutive' => ['__unassigned__', SE1, SE2, SE3],
               'shopType' => ['__unassigned__', 'Kirana', 'Supermarket', 'Wholesale'], 'state' => ['__unassigned__', '24', '27']];   // 29 is only a newer second default address
    foreach ($expect as $type => $ids) {
        [$status, $j] = http('admin', '/reports/sales-report/options', ['type' => $type]);
        same(200, $status, $type);
        $got = array_column($j['data']['items'], 'id');
        sort($got); sort($ids);
        same($ids, $got, $type);
    }
    same(422, http('admin', '/reports/sales-report/options', ['type' => 'colour'])[0], 'unknown type');
});

// --- 10. downloads -------------------------------------------------------------------------------------------------------------
function csvRows(string $raw): array
{
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    $rows = array_map(static fn ($l) => str_getcsv($l, ',', '"', ''), preg_split('/\r?\n/', trim($raw)));

    return $rows;
}
check('10a. CSV = every matching group (not the screen page) with filters, range and a total equal to the screen', function () {
    $q = OCT + ['brandIds' => [B_SUN], 'dimension' => 'retailer', 'metric' => 'revenue', 'perPage' => 1];
    $screen = report($q);
    same(1, count($screen['rows']), 'screen page of 1'); same(3, $screen['pagination']['totalGroups'], 'groups');
    [$status, , $raw] = http('admin', '/reports/sales-report/export.csv', $q);
    same(200, $status, 'status');
    $rows = csvRows($raw);
    $text = implode("\n", array_map(static fn ($r) => implode('|', $r), $rows));
    foreach (['Date range|01 Oct 2026 to 31 Oct 2026 (Custom range, India time)', 'Group by|Retailer wise', 'Measure by|Revenue',
              'Filters|Brand: Suryoday (BR-SUN)', 'Revenue|Matching order lines only — order round-off -0.40 not included'] as $needle) {
        if (!str_contains($text, $needle)) throw new \RuntimeException("missing: $needle\n$text");
    }
    $header = array_values(array_filter($rows, static fn ($r) => ($r[0] ?? '') === 'Retailer'))[0];
    same(['Retailer', 'Detail', 'Orders', 'Quantity (KG)', 'Quantity (LTR)', 'Weight (KG)', 'Volume (L)', 'Taxable', 'Tax', 'Revenue', 'Share %'], $header, 'header');
    $total = array_values(array_filter($rows, static fn ($r) => ($r[0] ?? '') === 'Total'))[0];
    $start = array_search($header, $rows, true);
    same(3, count($rows) - $start - 2, 'all 3 groups');
    same((string) $screen['totals']['orders'], $total[2], 'orders');
    money($screen['totals']['revenue'], $total[9], 'revenue'); money($screen['totals']['taxable'], $total[7], 'taxable');
    money($screen['totals']['tax'], $total[8], 'tax'); money($screen['totals']['weightKg'], $total[5], 'weight');
});
check('10b. Excel has the same lines and totals as the CSV and the screen', function () {
    $q = OCT + ['productIds' => [P_RICE, P_SOAP], 'salesExecutiveIds' => [SE1, SE2], 'dimension' => 'product'];
    $screen = report($q);
    [$status, , $raw] = http('admin', '/reports/sales-report/export.xlsx', $q);
    same(200, $status, 'status');
    $file = tempnam(sys_get_temp_dir(), 'p34x') . '.xlsx';
    file_put_contents($file, $raw);
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet()->toArray(null, false, false, false);
    unlink($file);
    [, , $csvRaw] = http('admin', '/reports/sales-report/export.csv', $q);
    $csv = csvRows($csvRaw);
    $norm = static fn ($rows) => array_values(array_filter(array_map(static fn ($r) => array_map(static fn ($v) => is_numeric($v) ? round((float) $v, 3) : (string) $v,
        array_values(array_filter($r, static fn ($v) => $v !== null && $v !== ''))), $rows), static fn ($r) => $r !== [] && !in_array($r[0], ['Generated'], true)));
    same($norm($csv), $norm($sheet), 'xlsx = csv');
    $total = array_values(array_filter($sheet, static fn ($r) => ($r[0] ?? '') === 'Total'))[0];
    money($screen['totals']['revenue'], $total[count($total) - 2], 'xlsx revenue = screen');
    same('Sales report', $sheet[0][0], 'title');
});
check('10c. Download names deleted records as such; formulas are neutralised', function () {
    Database::update('retailers', ['shop_name' => '=HYPERLINK("x")'], 'id = :id', ['id' => R2]);
    try {
        [, , $raw] = http('admin', '/reports/sales-report/export.csv', ['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-10-31']);
        if (!str_contains($raw, "'=HYPERLINK")) throw new \RuntimeException('formula not neutralised');
        if (!str_contains($raw, 'Chitra Traders [deleted]')) throw new \RuntimeException('deleted shop not labelled');
    } finally {
        Database::update('retailers', ['shop_name' => 'Balaji Stores'], 'id = :id', ['id' => R2]);
    }
});

// --- 11. historical records ---------------------------------------------------------------------------------------------------
check('11. Deleted shop / salesperson / product / route keep their past sales, labelled', function () {
    $sep = ['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-09-30'];
    same('deleted', row(report($sep), R3)['status'], 'shop');
    same('deleted', row(report($sep + ['dimension' => 'salesExecutive']), SE3)['status'], 'salesperson');
    same('deleted', row(report($sep + ['dimension' => 'product']), P_OLD)['status'], 'product');
    same('deleted', row(report($sep + ['dimension' => 'route']), RT_NSK)['status'], 'route');
    money(945.00, report($sep + ['retailerIds' => [R3], 'salesExecutiveIds' => [SE3], 'productIds' => [P_OLD]])['totals']['revenue'], 'filterable');
    same('Kolam Rice', row(report(OCT + ['dimension' => 'product']), P_RICE)['name'], 'one row per product ID even after a rename');
});

// --- 12. parity with the old report where the old one was right ----------------------------------------------------------------
check('12. No filters: same figures as the old /reports/sales for every non-time grouping (range away from IST midnights)', function () {
    $q = ['from' => '2026-10-02', 'to' => '2026-10-26'];
    foreach (['retailer', 'product', 'category', 'brand', 'area', 'route', 'salesExecutive', 'shopType', 'state'] as $dim) {
        [, $old] = http('admin', '/reports/sales', $q + ['dimension' => $dim]);
        $new = report(['period' => 'custom'] + $q + ['dimension' => $dim]);
        $old = $old['data'];
        foreach (['orders', 'revenue', 'taxable', 'tax', 'weightKg', 'volumeLtr'] as $k) {
            money((float) $old['totals'][$k], $new['totals'][$k], "$dim total $k");
        }
        // The old report split a renamed product into one row per saved name; the new one keeps one row per product ID.
        $o = []; foreach ($old['rows'] as $r) { $p = $o[$r['key']] ?? [0, 0.0, 0.0]; $o[$r['key']] = [$p[0] + $r['orders'], round($p[1] + $r['revenue'], 2), round($p[2] + $r['taxable'], 2)]; } ksort($o);
        $n = []; foreach ($new['rows'] as $r) { $n[$r['key']] = [$r['orders'], round($r['revenue'], 2), round($r['taxable'], 2)]; } ksort($n);
        same($o, $n, "$dim rows");
    }
});

// --- 13. mixed units: never added together -------------------------------------------------------------------------------------
check('13a. Measure by Quantity with several units and none chosen: no combined figure, no ranking, no chart, a unit is asked for', function () {
    $r = report(OCT + ['metric' => 'quantity']);
    same(true, $r['quantityUnitRequired'], 'unit required');
    same(['KG', 'LTR', 'PCS'], $r['quantityUnits'], 'units offered');
    same(null, $r['quantityUnit'], 'no unit');
    same(null, $r['totals']['quantity'], 'no combined total (36 KG + 2 LTR + 6 PCS is never 44)');
    same([], $r['chart'], 'nothing charted');
    foreach ($r['rows'] as $x) { same(null, $x['quantity'], 'no combined row figure'); }
    $names = array_column($r['rows'], 'name'); $sorted = $names; sort($sorted, SORT_STRING | SORT_FLAG_CASE);
    same($sorted, $names, 'rows in name order, not ranked by a mixed sum');
    same(['KG' => 10.0, 'LTR' => 2.0, 'PCS' => 5.0], units(row($r, R1)['quantityByUnitCode']), 'Anand: each unit separately');
    same(['KG' => 36.0, 'LTR' => 2.0, 'PCS' => 6.0], units($r['totals']['quantityByUnitCode']), 'totals per unit');
    same('Quantity', $r['metricLabel'], 'label without a unit');
});
check('13b. Quantity in a chosen unit: ranked and charted in that unit only, labelled with it', function () {
    $r = report(OCT + ['metric' => 'quantity', 'unit' => 'KG']);
    same(false, $r['quantityUnitRequired'], 'not required'); same('KG', $r['quantityUnit'], 'unit');
    same('Quantity (KG)', $r['metricLabel'], 'label');
    money(36.0, $r['totals']['quantity'], 'KG only');
    same([R2, R1, R4], array_slice(array_column($r['rows'], 'key'), 0, 3), 'ranked by KG: Balaji 25, Anand 10, Dev 1');
    money(25.0, row($r, R2)['quantity'], 'Balaji KG');
    same([25.0, 10.0, 1.0], array_map('floatval', array_slice(array_column($r['chart'], 'value'), 0, 3)), 'chart in KG');
    $p = report(OCT + ['metric' => 'quantity', 'unit' => 'PCS', 'dimension' => 'product']);
    money(6.0, $p['totals']['quantity'], 'PCS only'); money(6.0, row($p, P_SOAP)['quantity'], 'soap 6 PCS');
    money(0.0, row($p, P_RICE)['quantity'], 'rice has no PCS (0, not its KG)');
    $x = report(OCT + ['metric' => 'quantity', 'unit' => 'BAG']);
    same(true, $x['quantityUnitRequired'], 'a unit not in the result is not used'); same(null, $x['totals']['quantity'], 'still nothing combined');
});
check('13c. One unit only: used automatically (rice alone = KG)', function () {
    $r = report(OCT + ['metric' => 'quantity', 'productIds' => [P_RICE]]);
    same('KG', $r['quantityUnit'], 'unit'); same(false, $r['quantityUnitRequired'], 'no choice needed');
    money(16.0, $r['totals']['quantity'], '16 KG'); same('Quantity (KG)', $r['metricLabel'], 'label');
});
check('13d. KG + BAG never makes one number; the saved KG/litre conversions stay as Weight and Volume', function () {
    $q = ['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-10-31', 'metric' => 'quantity'];
    $r = report($q);
    same(['BAG' => 3.0, 'KG' => 36.0, 'LTR' => 2.0, 'PCS' => 6.0], units($r['totals']['quantityByUnitCode']), '3 BAG and 36 KG separate (not 39)');
    same(null, $r['totals']['quantity'], 'no combined total');
    money(113.4, $r['totals']['weightKg'], 'weight = saved line weights: 38.4 + 3 BAG × 25 KG');
    money(2.0, $r['totals']['volumeLtr'], 'volume = saved line litres');
    money(3.0, report($q + ['unit' => 'BAG'])['totals']['quantity'], 'BAG chosen: 3');
    $w = report(['metric' => 'weightKg', 'dimension' => 'product'] + $q);
    money(75.0, row($w, P_OLD)['weightKg'], 'BAG product ranked by its saved KG');
    same(false, $w['quantityUnitRequired'], 'weight needs no unit choice');
});
check('13e. Downloads: one quantity column per unit, no combined column; the unit choice is stated', function () {
    [, , $raw] = http('admin', '/reports/sales-report/export.csv', OCT + ['metric' => 'quantity']);
    $rows = csvRows($raw);
    $text = implode("\n", array_map(static fn ($r) => implode('|', $r), $rows));
    if (!str_contains($text, 'Measure by|Quantity — several units (KG, LTR, PCS), never added together; no unit chosen, so lines are in name order')) {
        throw new \RuntimeException("measure line missing\n$text");
    }
    $header = array_values(array_filter($rows, static fn ($r) => ($r[0] ?? '') === 'Retailer'))[0];
    same(['Retailer', 'Detail', 'Orders', 'Quantity (KG)', 'Quantity (LTR)', 'Quantity (PCS)', 'Weight (KG)', 'Volume (L)', 'Taxable', 'Tax', 'Revenue', 'Share %'], $header, 'header');
    $total = array_values(array_filter($rows, static fn ($r) => ($r[0] ?? '') === 'Total'))[0];
    same(['36', '2', '6'], array_slice($total, 3, 3), 'per-unit totals');
    [, , $raw2] = http('admin', '/reports/sales-report/export.csv', OCT + ['metric' => 'quantity', 'unit' => 'KG']);
    $text2 = implode("\n", array_map(static fn ($r) => implode('|', $r), csvRows($raw2)));
    if (!str_contains($text2, "Measure by|Quantity (KG)\n")) throw new \RuntimeException("unit not stated\n$text2");
    [$st] = http('admin', '/reports/sales-report', OCT + ['metric' => 'quantity', 'unit' => str_repeat('X', 21)]);
    same(422, $st, 'over-long unit refused');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
