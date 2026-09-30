<?php declare(strict_types=1);

/**
 * One-shot, read-only, zero-write production verification for the Vehicle
 * Plan Summary deployment.
 *
 * Run via `php scripts/vps_prod_verify.php` from ~/domains/sadms.shop (CLI
 * only — this file is never placed under public_html and is deleted
 * immediately after this deployment's verification run). It uses the exact
 * same Auth::set() technique this codebase's entire local test suite
 * already relies on (see test_vehicle_plan_summary_bootstrap.php) — no real
 * login, no JWT, no session/token row ever written — to exercise the REAL
 * deployed VehiclePlanSummaryController against REAL production data.
 *
 * VehiclePlanSummaryController is a pure-SELECT reporting controller (no
 * Audit::record(), no INSERT/UPDATE/DELETE anywhere in it — confirmed by
 * reading its source before writing this script), so this run cannot write
 * to any table regardless of the role/tenant used.
 */

require __DIR__ . '/../src/Core/Config.php';
require __DIR__ . '/../src/Core/HttpException.php';
require __DIR__ . '/../src/Core/Database.php';
require __DIR__ . '/../src/Core/Auth.php';
require __DIR__ . '/../src/Core/Request.php';
require __DIR__ . '/../src/Core/Validator.php';
require __DIR__ . '/../src/Support/Clock.php';
require __DIR__ . '/../src/Support/Money.php';
require __DIR__ . '/../src/Http/Controllers/VehiclePlanSummaryController.php';

use App\Core\Auth;
use App\Core\Database;
use App\Http\Controllers\VehiclePlanSummaryController;

function line(string $label, bool $ok, string $detail = ''): void
{
    echo ($ok ? 'PASS' : 'FAIL') . ": $label" . ($detail !== '' ? " -- $detail" : '') . "\n";
}

// The one real tenant in production (confirmed at the release gate).
$tenantId = (string) Database::scalar('SELECT id FROM tenants LIMIT 1');
$adminUserId = (string) Database::scalar("SELECT id FROM users WHERE role = 'SUPER_ADMIN' LIMIT 1");

Auth::set(['id' => $adminUserId, 'tenant_id' => $tenantId, 'role' => 'SUPER_ADMIN']);

$controller = new VehiclePlanSummaryController();
$buildReport = new \ReflectionMethod($controller, 'buildReport');
$buildWorkbook = new \ReflectionMethod($controller, 'buildWorkbook');

// --- 1. Range 08-10 Sep matches the captured baseline (3/3/7/3) ---
$_GET = ['from' => '2026-09-08', 'to' => '2026-09-10'];
$req = new \App\Core\Request();
$report = $buildReport->invoke($controller, $req);
$plans = count($report['rows']);
$orders = array_sum(array_column($report['rows'], 'orderCount'));
$stops = array_sum(array_column($report['rows'], 'stopCount'));
line('range 08-10 Sep: 3 plans', $plans === 3, "got $plans");
line('range 08-10 Sep: 3 total orders', $orders === 3, "got $orders");
line('range 08-10 Sep: 3 total stops', $stops === 3, "got $stops");

// --- 2. Yesterday (2 plans / 2 orders / 4 items / 2 stops) ---
$_GET = ['from' => '2026-09-11', 'to' => '2026-09-11'];
$req = new \App\Core\Request();
$yesterday = $buildReport->invoke($controller, $req);
line('yesterday: 2 plans', count($yesterday['rows']) === 2, 'got ' . count($yesterday['rows']));
line('yesterday: totals.orders == 2', $yesterday['totals']['orders'] === 2, 'got ' . $yesterday['totals']['orders']);
line('yesterday: totals.stops == 2', $yesterday['totals']['stops'] === 2, 'got ' . $yesterday['totals']['stops']);

// --- 3. Today (0 plans, unless legitimate activity since the gate) ---
$_GET = ['from' => '2026-09-12', 'to' => '2026-09-12'];
$req = new \App\Core\Request();
$today = $buildReport->invoke($controller, $req);
echo 'INFO: today (2026-09-12) plan count = ' . count($today['rows']) . " (0 expected unless new legitimate plans were created)\n";

// --- 4. Tenant isolation sanity: every returned plan truly belongs to this tenant ---
$_GET = ['from' => '2026-09-05', 'to' => '2026-09-12'];
$req = new \App\Core\Request();
$all = $buildReport->invoke($controller, $req);
$planIds = array_column($all['rows'], 'planId');
$mismatch = 0;
if ($planIds !== []) {
    $placeholders = implode(',', array_fill(0, count($planIds), '?'));
    $rows = Database::select("SELECT id FROM vehicle_plans WHERE id IN ($placeholders) AND tenant_id != ?", [...$planIds, $tenantId]);
    $mismatch = count($rows);
}
line('tenant isolation: 0 cross-tenant rows in report output', $mismatch === 0, "got $mismatch");

// --- 5. DRIVER role rejected by the real public entrypoint (not just buildReport) ---
Auth::set(['id' => 'driver-verify', 'tenant_id' => $tenantId, 'role' => 'DRIVER']);
try {
    $controller->summary(new \App\Core\Request());
    line('DRIVER role rejected by summary()', false, 'no exception thrown');
} catch (\App\Core\HttpException $e) {
    line('DRIVER role rejected by summary()', $e->status === 403, 'status=' . $e->status);
}
Auth::set(['id' => $adminUserId, 'tenant_id' => $tenantId, 'role' => 'SUPER_ADMIN']);

// --- 6. Excel workbook builds against real data: correct sheets/rows, no fatal ---
$_GET = ['from' => '2026-09-08', 'to' => '2026-09-10'];
$req = new \App\Core\Request();
$export = $buildWorkbook->invoke($controller, $req);
$sheetNames = $export['spreadsheet']->getSheetNames();
line('export: sheet names', $sheetNames === ['Vehicle Plan Summary', 'Order Details'], implode(',', $sheetNames));
line('export: filename format', $export['filename'] === 'vehicle-plan-summary_2026-09-08_to_2026-09-10.xlsx', $export['filename']);

$tmpFile = sys_get_temp_dir() . '/vps_prod_verify_' . uniqid() . '.xlsx';
$writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($export['spreadsheet']);
$writer->save($tmpFile);
$reloaded = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpFile);
$detailSheet = $reloaded->getSheetByName('Order Details');
$highestRow = $detailSheet->getHighestDataRow();
line('export round-trip: detail rows == 7 (+1 header)', $highestRow === 8, "highest data row = $highestRow");

// Unicode spot-check against whatever real product/retailer names exist.
$foundNonAscii = false;
for ($r = 2; $r <= $highestRow; $r++) {
    $name = (string) $detailSheet->getCell("N$r")->getValue();
    if ($name !== '' && preg_match('/[^\x00-\x7F]/', $name) === 1) {
        $foundNonAscii = true;
    }
}
echo 'INFO: at least one non-ASCII product name found in export = ' . ($foundNonAscii ? 'yes' : 'no') . "\n";

unlink($tmpFile);

echo "\nDone. Zero rows written to any table by this script (pure SELECT controller).\n";
