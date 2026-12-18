<?php declare(strict_types=1);
/**
 * Checks for the 2026-12-18 SADMS bug-check fixes. Run: php test_bug_check_2026_12_18.php
 * Uses its own throwaway database: mysql -uroot -e "CREATE DATABASE sadms_bugfix_1218_test" && mysql -uroot sadms_bugfix_1218_test < test_order_summary_schema.sql
 */
$api = __DIR__;
require $api . '/test_order_summary_bootstrap.php';
require_once $api . '/src/Core/Response.php';
require_once $api . '/src/Http/Controllers/RetailerController.php';
putenv('DB_NAME=sadms_bugfix_1218_test');

use App\Core\Database;
use App\Http\Controllers\RetailerController;

$pass = 0; $fail = 0;
function check(string $label, callable $fn): void { global $pass, $fail;
    try { $fn(); echo "PASS: $label\n"; $pass++; } catch (\Throwable $e) { echo "FAIL: $label -- " . $e->getMessage() . "\n"; $fail++; } }
function same(mixed $e, mixed $a, string $c): void { if ($e !== $a) throw new \RuntimeException("$c: expected " . var_export($e, true) . ', got ' . var_export($a, true)); }
function keys(array $report): array { return array_map(static fn ($r) => $r['key'], $report['rows']); }

Database::run('ALTER TABLE retailers ADD COLUMN IF NOT EXISTS sales_executive_id CHAR(36) NULL');
foreach (['order_items', 'orders', 'products', 'retailers', 'sales_executives', 'users', 'tenants'] as $t) Database::run("DELETE FROM `$t`");
Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
Database::insert('retailers', ['id' => RETAILER_2, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop Two', 'code' => 'SHOP2']);
Database::insert('products', ['id' => PRODUCT_KG, 'tenant_id' => TENANT_A, 'name' => 'Rice Bag', 'sku' => 'RICE-01']);
// Placed 2 Dec 2026 01:30 IST = 1 Dec 20:00 UTC (stored in UTC), and 1 Dec 00:30 IST = 30 Nov 19:00 UTC.
foreach ([['o1', '2026-12-01 20:00:00', 'SO/T/1'], ['o2', '2026-11-30 19:00:00', 'SO/T/2']] as [$id, $at, $no]) {
    $oid = str_pad($id, 36, '0');
    Database::insert('orders', ['id' => $oid, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'order_number' => $no,
        'total_amount' => 100, 'status' => 'APPROVED', 'order_date' => $at]);
    Database::insert('order_items', ['id' => str_pad('i' . $id, 36, '0'), 'order_id' => $oid, 'product_id' => PRODUCT_KG,
        'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG', 'quantity' => 10, 'weight_kg' => 10,
        'volume_ltr' => 0, 'taxable_amount' => 100, 'line_total' => 100]);
}

check('order placed 2 Dec 01:30 IST is counted when filtering From/To = 2 Dec', function () {
    setAdmin(); same(['2026-12-02'], keys(runReport(['dimension' => 'date', 'from' => '2026-12-02', 'to' => '2026-12-02'])), 'date rows');
});
check('From/To = 1 Dec returns only the 1 Dec row', function () {
    setAdmin(); same(['2026-12-01'], keys(runReport(['dimension' => 'date', 'from' => '2026-12-01', 'to' => '2026-12-01'])), 'date rows');
});
check('order placed 1 Dec 00:30 IST falls in month 2026-12, not 2026-11', function () {
    setAdmin(); same(['2026-12'], keys(runReport(['dimension' => 'month', 'from' => '2026-11-01', 'to' => '2026-12-31'])), 'month rows');
});
check('Excel export shows the India time the order was placed', function () {
    setAdmin(); $x = buildExport(['from' => '2026-12-02', 'to' => '2026-12-02']);
    $rows = sheetToArray($x['spreadsheet']->getActiveSheet()); $found = false;
    foreach ($rows as $r) { if (in_array('SO/T/1', $r, true)) { same('2026-12-02 01:30:00', (string) $r[0], 'date cell'); $found = true; } }
    if (!$found) throw new \RuntimeException('order SO/T/1 not in export');
});
check('a retailer login can open its own shop', function () {
    setRetailer(RETAILER_1); $m = new \ReflectionMethod(RetailerController::class, 'find');
    same('Shop One', $m->invoke(new RetailerController(), RETAILER_1)['shop_name'], 'own shop');
});
check('a retailer login cannot open another shop (404)', function () {
    setRetailer(RETAILER_1); $m = new \ReflectionMethod(RetailerController::class, 'find');
    try { $m->invoke(new RetailerController(), RETAILER_2); } catch (\App\Core\HttpException $e) { return; }
    throw new \RuntimeException('another shop was returned');
});
check('admin can still open any shop', function () {
    setAdmin(); $m = new \ReflectionMethod(RetailerController::class, 'find');
    same('Shop Two', $m->invoke(new RetailerController(), RETAILER_2)['shop_name'], 'admin');
});
check('a [2002] connection failure is retried before giving up', function () {
    $p = new \ReflectionProperty(Database::class, 'pdo'); $p->setValue(null, null);
    putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3399'); $t = microtime(true);
    try { Database::connection(); } catch (\RuntimeException $e) { $elapsed = microtime(true) - $t; putenv('DB_PORT=3306');
        if (!str_contains($e->getMessage(), '[2002]')) throw new \RuntimeException('unexpected error ' . $e->getMessage());
        if ($elapsed < 0.85) throw new \RuntimeException(sprintf('gave up after %.2fs, no retry', $elapsed)); return; }
    putenv('DB_PORT=3306'); throw new \RuntimeException('connected to a closed port?');
});
echo "\n$pass passed, $fail failed\n"; exit($fail === 0 ? 0 : 1);
