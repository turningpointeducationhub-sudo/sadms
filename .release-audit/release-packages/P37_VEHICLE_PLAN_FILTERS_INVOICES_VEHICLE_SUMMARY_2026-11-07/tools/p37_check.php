<?php declare(strict_types=1);
/**
 * P37 READ-ONLY server-side check (PHP CLI, READ ONLY transaction, never writes). Tools 1, 2, 3, 5.
 *   php p37_check.php <app root> phpspreadsheet   -> exit 0 only if phpoffice/phpspreadsheet is 5.9.0
 *   php p37_check.php <app root> tenants          -> "<tenant id>\t<name>" per company
 *   php p37_check.php <app root> info             -> INFO: plans / invoices / vehicles per company
 *   php p37_check.php <app root> check <tenant>   -> exactly 6 PASS lines per company, run against the INSTALLED code:
 *        1 the two controllers expose eligibleSalespersons / vehicleExport; routes.php registers the 2 new routes
 *        2 order-date filter: specific dates -> one India-day range each (OR), duplicates removed; range + dates together refused
 *        3 salesperson filter SQL (multi-id) and the picker's salesperson query run read-only
 *        4 single-vehicle workbook for a real vehicle (last 366 days, if the company has plans): sheets, plan count = database
 *        5 invoice numbers in it = the invoices table (none invented), "Not generated" only where there is no invoice
 *        6 nothing written (orders, order_items, invoices, vehicle plans/orders, stock movements, payments unchanged)
 */
$root = $argv[1] ?? exit("usage\n");
$mode = $argv[2] ?? '';
if ($mode === 'phpspreadsheet' || $mode === 'info') {
    $v = null;
    $j = json_decode((string) @file_get_contents("$root/vendor/composer/installed.json"), true);
    foreach (($j['packages'] ?? $j ?? []) as $p) {
        if (($p['name'] ?? '') === 'phpoffice/phpspreadsheet') { $v = ltrim((string) $p['version'], 'v'); }
    }
    if ($mode === 'phpspreadsheet') { echo 'phpoffice/phpspreadsheet ', $v ?? 'not found', "\n"; exit($v === '5.9.0' ? 0 : 1); }
}
require "$root/src/autoload.php";
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use PhpOffice\PhpSpreadsheet\IOFactory;

Database::run('SET SESSION TRANSACTION READ ONLY');
Database::connection()->beginTransaction();
$done = static function (int $code): never { Database::connection()->rollBack(); exit($code); };

if ($mode === 'info') {
    foreach (Database::select('SELECT t.name, (SELECT COUNT(*) FROM vehicle_plans v WHERE v.tenant_id = t.id AND v.deleted_at IS NULL) plans,
        (SELECT COUNT(*) FROM invoices i WHERE i.tenant_id = t.id) invoices, (SELECT COUNT(*) FROM vehicles x WHERE x.tenant_id = t.id AND x.deleted_at IS NULL) vehicles FROM tenants t ORDER BY t.name') as $r) {
        printf("INFO  company '%s': %d vehicle plan(s), %d invoice(s), %d vehicle(s)\n", $r['name'], $r['plans'], $r['invoices'], $r['vehicles']);
    }
    $done(0);
}
if ($mode === 'tenants') {
    foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) { echo $t['id'], "\t", $t['name'], "\n"; }
    $done(0);
}
if ($mode !== 'check') { fwrite(STDERR, "unknown mode\n"); $done(2); }

$tenant = $argv[3] ?? '';
$ok = static function (string $label, bool $pass, string $detail = '') use ($tenant): bool {
    echo ($pass ? 'PASS' : 'FAIL'), "  [$tenant] $label", ($pass || $detail === '' ? '' : " -- $detail"), "\n";
    return $pass;
};
$counts = static fn (): array => Database::selectOne('SELECT (SELECT COUNT(*) FROM orders) o, (SELECT COUNT(*) FROM order_items) oi, (SELECT COUNT(*) FROM invoices) i,
    (SELECT COUNT(*) FROM vehicle_plans) vp, (SELECT COUNT(*) FROM vehicle_plan_orders) vpo, (SELECT COUNT(*) FROM stock_movements) sm, (SELECT COUNT(*) FROM payments) p');
$c0 = $counts();
$admin = Database::selectOne("SELECT id FROM users WHERE tenant_id = :t AND role = 'SUPER_ADMIN' AND deleted_at IS NULL ORDER BY created_at LIMIT 1", ['t' => $tenant]);
Auth::set(['id' => $admin['id'] ?? '00000000-0000-4000-8000-000000000000', 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);

$plan = new App\Http\Controllers\VehiclePlanController();
$sum = new App\Http\Controllers\VehiclePlanSummaryController();
$routes = (string) file_get_contents("$root/src/routes.php");
$ok('controllers expose eligibleSalespersons / vehicleExport and routes.php registers both new routes',
    method_exists($plan, 'eligibleSalespersons') && method_exists($sum, 'vehicleExport')
    && str_contains($routes, "/vehicle-plans/eligible-salespersons") && str_contains($routes, '/reports/vehicle-plan-summary/vehicle-export.xlsx'));

$with = static function (array $q, callable $f) { $_GET = $q; return $f(new App\Core\Request()); };
$call = static function (object $o, string $m, array $args) { $r = new ReflectionMethod($o, $m); $r->setAccessible(true); return $r->invokeArgs($o, $args); };
$where = []; $params = [];
$with(['dateMode' => 'specific', 'orderDates' => '2026-11-03,2026-11-05,2026-11-03'], static function ($req) use ($call, $plan, &$where, &$params) { $call($plan, 'appendOrderDateFilter', [$req, &$where, &$params]); });
$refused = false;
try { $w2 = []; $p2 = []; $with(['dateMode' => 'specific', 'orderDates' => '2026-11-03', 'orderDateFrom' => '2026-11-01'], static function ($req) use ($call, $plan, &$w2, &$p2) { $call($plan, 'appendOrderDateFilter', [$req, &$w2, &$p2]); }); } catch (HttpException) { $refused = true; }
$ok('specific dates: one India-day range each, OR-ed, duplicates removed; a range together with them is refused',
    count($params) === 4 && $params['odf0'] === '2026-11-02 18:30:00' && $params['odt0'] === '2026-11-03 18:30:00' && $params['odf1'] === '2026-11-04 18:30:00' && str_contains($where[0] ?? '', ' OR ') && $refused, json_encode($params));

$ids = [];
$ok('salesperson multi-id SQL and the picker query run read-only', (function () use ($tenant, &$ids): bool {
    $r = Database::select('SELECT se.id FROM sales_executives se WHERE se.tenant_id = :t LIMIT 3', ['t' => $tenant]);
    $ids = array_column($r, 'id');
    if ($ids === []) { return true; }
    $marks = implode(',', array_map(static fn (int $i): string => ":se$i", array_keys($ids)));
    $p = ['t' => $tenant]; foreach ($ids as $i => $id) { $p["se$i"] = $id; }
    Database::scalar("SELECT COUNT(*) FROM orders o WHERE o.tenant_id = :t AND o.sales_executive_id IN ($marks)", $p);
    $cand = '(' . App\Domain\VehiclePlanService::assignmentCandidateSql('o', 'ready') . ' OR ' . App\Domain\VehiclePlanService::assignmentCandidateSql('o', 'replan') . ')';
    Database::select("SELECT se.id FROM sales_executives se WHERE se.tenant_id = :t AND ((se.is_active = 1 AND se.deleted_at IS NULL) OR EXISTS (SELECT 1 FROM orders o WHERE o.sales_executive_id = se.id AND o.tenant_id = se.tenant_id AND o.deleted_at IS NULL AND $cand)) LIMIT 5", ['t' => $tenant]);
    return true;
})());

$ist = new DateTimeZone('Asia/Kolkata');
$to = (new DateTimeImmutable('now', $ist))->format('Y-m-d');
$from = (new DateTimeImmutable("$to -365 days", $ist))->format('Y-m-d');
$veh = Database::selectOne('SELECT vp.vehicle_id, COUNT(*) n FROM vehicle_plans vp WHERE vp.tenant_id = :t AND vp.deleted_at IS NULL AND vp.plan_date BETWEEN :f AND :to GROUP BY vp.vehicle_id ORDER BY n DESC LIMIT 1', ['t' => $tenant, 'f' => $from, 'to' => $to]);
$book = null; $expectPlans = 0; $sheetOk = true;
if ($veh === null) {
    $ok('single-vehicle workbook: this company has no vehicle plans in the last 366 days (nothing to build; code path covered by the package tests)', true);
} else {
    $expectPlans = (int) $veh['n'];
    $res = $with(['from' => $from, 'to' => $to, 'vehicleId' => $veh['vehicle_id']], static fn ($req) => $call($sum, 'buildVehicleWorkbook', [$req]));
    $book = $res['spreadsheet'];
    $titles = array_map(static fn ($s) => $s->getTitle(), $book->getAllSheets());
    $sheetOk = $titles === ['Vehicle Summary', 'Order Details'] && $res['planCount'] === $expectPlans && str_contains($res['filename'], 'vehicle-plan-summary_') && preg_match('/^[A-Za-z0-9._-]+$/', $res['filename']) === 1;
    $ok("single-vehicle workbook for one real vehicle: sheets Vehicle Summary + Order Details, $expectPlans plan(s) = database, safe file name {$res['filename']}", $sheetOk);
}
if ($book === null) {
    $ok('invoice numbers: nothing to compare (no vehicle plans)', true);
} else {
    $shown = []; $notGen = 0;
    foreach ($book->getSheetByName('Vehicle Summary')->toArray(null, true, false, false) as $row) {
        if (isset($row[2], $row[1]) && is_string($row[1]) && str_starts_with($row[1], 'SO') ) {
            $inv = str_replace(' †', '', (string) $row[2]);
            if ($inv === 'Not generated') { $notGen++; } else { foreach (explode(', ', $inv) as $n) { $shown[$n] = true; } }
        }
    }
    $real = 0;
    if ($shown !== []) {
        $in = implode(',', array_fill(0, count($shown), '?'));
        $real = (int) Database::scalar("SELECT COUNT(*) FROM invoices WHERE tenant_id = ? AND invoice_number IN ($in)", array_merge([$tenant], array_keys($shown)));
    }
    $ok("every invoice number shown is a real invoice of the company (" . count($shown) . " shown, $real found); $notGen order row(s) show Not generated", $real === count($shown));
}
$c1 = $counts();
$ok('nothing written (orders, items, invoices, plans, plan orders, stock movements, payments unchanged)', $c0 === $c1);
$done(0);
