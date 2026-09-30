<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Order Summary / Analytics local test harness.
 *
 * Same approach as test_retailer_destroy_bootstrap.php: no PHPUnit exists in
 * this project, so this points the REAL, unmodified Database.php/Auth.php/
 * Config.php/Request.php/Response.php/Clock.php/OrderStatus.php at an
 * isolated throwaway local MySQL database (sadms_order_summary_test, schema
 * in test_order_summary_schema.sql) and calls ReportController's real
 * private run() method via Reflection — sales()/exportCsv() both end in
 * exit(), which would kill the test process, but run() is the entire
 * SQL/aggregation engine and is exercised exactly as production calls it.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_order_summary_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');

require __DIR__ . '/src/Core/Config.php';
require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Database.php';
require __DIR__ . '/src/Core/Auth.php';
require __DIR__ . '/src/Core/Request.php';
require __DIR__ . '/src/Support/Clock.php';
require __DIR__ . '/src/Domain/OrderStatus.php';
require __DIR__ . '/src/Domain/OrderFilter.php';
require __DIR__ . '/src/Support/Gst.php';
require __DIR__ . '/src/Support/Money.php';
require __DIR__ . '/src/Support/Uuid.php';
require __DIR__ . '/src/Domain/OrderService.php';
require_once __DIR__ . '/src/Support/CompanyLogo.php'; // Document history (2026-09-22) -- raiseInvoice() now calls DocumentSellerSnapshot::captureAtIssue(), which needs this.
require_once __DIR__ . '/src/Domain/DocumentSellerSnapshot.php';
require __DIR__ . '/src/Http/Controllers/ReportController.php';
require __DIR__ . '/src/Http/Controllers/OrderExportController.php';

use App\Core\Auth;
use App\Core\Database;
use App\Domain\OrderService;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\OrderExportController;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** Calls OrderService's private static aggregateTotals(array $lines): array directly — pure computation, no DB. */
function aggregateTotals(array $lines): array
{
    $method = new \ReflectionMethod(OrderService::class, 'aggregateTotals');

    return $method->invoke(null, $lines);
}

const TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

const RETAILER_1 = 'r1111111-1111-1111-1111-111111111111';
const RETAILER_2 = 'r2222222-2222-2222-2222-222222222222';
const RETAILER_B = 'rbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

const SE_1 = 'se111111-1111-1111-1111-111111111111';
const SE_2 = 'se222222-2222-2222-2222-222222222222';
const USER_SE1 = 'use11111-1111-1111-1111-111111111111';
const USER_SE2 = 'use22222-2222-2222-2222-222222222222';

const PRODUCT_KG = 'p1111111-1111-1111-1111-111111111111';
const PRODUCT_PCS = 'p2222222-2222-2222-2222-222222222222';
const PRODUCT_ANJEER = 'p3333333-3333-3333-3333-333333333333';
const ROUTE_1 = 'rt111111-1111-1111-1111-111111111111';

function setAdmin(): void
{
    Auth::set(['id' => 'admin-0000-0000-0000-000000000001', 'tenant_id' => TENANT_A, 'role' => 'SUPER_ADMIN']);
}

function setExecutive(string $salesExecutiveId): void
{
    Auth::set([
        'id' => 'exec-user-id', 'tenant_id' => TENANT_A, 'role' => 'SALES_EXECUTIVE',
        'sales_executive_id' => $salesExecutiveId,
    ]);
}

function setRetailer(string $retailerId): void
{
    Auth::set([
        'id' => 'retailer-user-id', 'tenant_id' => TENANT_A, 'role' => 'RETAILER',
        'retailer_id' => $retailerId,
    ]);
}

/** Calls ReportController's private run() directly — see file docblock. */
function runReport(array $queryParams): array
{
    $_GET = $queryParams;
    $request = new \App\Core\Request();

    $controller = new ReportController();
    $method = new \ReflectionMethod($controller, 'run');

    return $method->invoke($controller, $request);
}

/**
 * Calls OrderExportController's private buildWorkbook() directly — export()
 * itself ends in exit() (writing real HTTP headers), which would kill the
 * test process; buildWorkbook() is the entire query/validation/assembly
 * pipeline with none of that, returning the Spreadsheet object in-process.
 *
 * @return array{spreadsheet: Spreadsheet, filename: string, orderCount: int}
 */
function buildExport(array $queryParams): array
{
    $_GET = $queryParams;
    $request = new \App\Core\Request();

    $controller = new OrderExportController();
    $method = new \ReflectionMethod($controller, 'buildWorkbook');

    return $method->invoke($controller, $request);
}

/** A sheet's used range read into a plain row-of-cells array, header row first. */
function sheetToArray(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $headerRow = 1): array
{
    $highestRow = $sheet->getHighestDataRow();
    $highestCol = $sheet->getHighestDataColumn();
    $rows = [];

    for ($r = $headerRow; $r <= $highestRow; $r++) {
        $row = [];
        foreach ($sheet->rangeToArray("A{$r}:{$highestCol}{$r}", null, true, false)[0] as $value) {
            $row[] = $value;
        }
        $rows[] = $row;
    }

    return $rows;
}

function seed(): void
{
    foreach ([
        'order_items', 'orders', 'products', 'retailer_addresses', 'retailers',
        'sales_executives', 'routes', 'areas', 'brands', 'categories', 'users', 'tenants',
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('tenants', ['id' => TENANT_B, 'name' => 'Tenant B']);

    Database::insert('users', ['id' => USER_SE1, 'tenant_id' => TENANT_A, 'name' => 'Asha Patil', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('users', ['id' => USER_SE2, 'tenant_id' => TENANT_A, 'name' => 'Ravi Shah', 'role' => 'SALES_EXECUTIVE']);

    Database::insert('sales_executives', ['id' => SE_1, 'tenant_id' => TENANT_A, 'user_id' => USER_SE1, 'employee_code' => 'EMP001']);
    Database::insert('sales_executives', ['id' => SE_2, 'tenant_id' => TENANT_A, 'user_id' => USER_SE2, 'employee_code' => 'EMP002']);

    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
    Database::insert('retailers', ['id' => RETAILER_2, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop Two', 'code' => 'SHOP2']);
    Database::insert('retailers', ['id' => RETAILER_B, 'tenant_id' => TENANT_B, 'shop_name' => 'Other Tenant Shop', 'code' => 'OTHER']);

    Database::insert('products', ['id' => PRODUCT_KG, 'tenant_id' => TENANT_A, 'name' => 'Rice Bag', 'sku' => 'RICE-01']);
    Database::insert('products', ['id' => PRODUCT_PCS, 'tenant_id' => TENANT_A, 'name' => 'Soap Bar', 'sku' => 'SOAP-01']);

    $orderDate = '2026-06-15 10:00:00';

    // Order 1: retailer1, SE1, DELIVERED (FULFILLED) — 100 KG.
    Database::insert('orders', [
        'id' => 'ord00001-0000-0000-0000-000000000001', 'tenant_id' => TENANT_A,
        'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/00001', 'total_amount' => 1000,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'item0001-0000-0000-0000-000000000001', 'order_id' => 'ord00001-0000-0000-0000-000000000001',
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 100, 'weight_kg' => 100, 'volume_ltr' => 0,
        'taxable_amount' => 1000, 'line_total' => 1000,
    ]);

    // Order 2: retailer1, SE1, APPROVED (FULFILLED) — 50 PCS.
    Database::insert('orders', [
        'id' => 'ord00002-0000-0000-0000-000000000002', 'tenant_id' => TENANT_A,
        'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/00002', 'total_amount' => 500,
        'status' => 'APPROVED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'item0002-0000-0000-0000-000000000002', 'order_id' => 'ord00002-0000-0000-0000-000000000002',
        'product_id' => PRODUCT_PCS, 'product_name' => 'Soap Bar', 'sku' => 'SOAP-01', 'unit_code' => 'PCS',
        'quantity' => 50, 'weight_kg' => 0, 'volume_ltr' => 0,
        'taxable_amount' => 500, 'line_total' => 500,
    ]);

    // Order 3: retailer2, SE2, PENDING — must be excluded by default.
    Database::insert('orders', [
        'id' => 'ord00003-0000-0000-0000-000000000003', 'tenant_id' => TENANT_A,
        'retailer_id' => RETAILER_2, 'sales_executive_id' => SE_2,
        'order_number' => 'SO/TEST/00003', 'total_amount' => 9990,
        'status' => 'PENDING', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'item0003-0000-0000-0000-000000000003', 'order_id' => 'ord00003-0000-0000-0000-000000000003',
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 999, 'weight_kg' => 999, 'volume_ltr' => 0,
        'taxable_amount' => 9990, 'line_total' => 9990,
    ]);

    // Order 4: retailer2, SE2, CANCELLED — must be excluded by default.
    Database::insert('orders', [
        'id' => 'ord00004-0000-0000-0000-000000000004', 'tenant_id' => TENANT_A,
        'retailer_id' => RETAILER_2, 'sales_executive_id' => SE_2,
        'order_number' => 'SO/TEST/00004', 'total_amount' => 8880,
        'status' => 'CANCELLED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'item0004-0000-0000-0000-000000000004', 'order_id' => 'ord00004-0000-0000-0000-000000000004',
        'product_id' => PRODUCT_PCS, 'product_name' => 'Soap Bar', 'sku' => 'SOAP-01', 'unit_code' => 'PCS',
        'quantity' => 888, 'weight_kg' => 0, 'volume_ltr' => 0,
        'taxable_amount' => 8880, 'line_total' => 8880,
    ]);

    // Order 5: retailer1, no sales executive (RETAILER_DIRECT), DELIVERED — 20 KG.
    Database::insert('orders', [
        'id' => 'ord00005-0000-0000-0000-000000000005', 'tenant_id' => TENANT_A,
        'retailer_id' => RETAILER_1, 'sales_executive_id' => null,
        'order_number' => 'SO/TEST/00005', 'total_amount' => 200,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'item0005-0000-0000-0000-000000000005', 'order_id' => 'ord00005-0000-0000-0000-000000000005',
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 20, 'weight_kg' => 20, 'volume_ltr' => 0,
        'taxable_amount' => 200, 'line_total' => 200,
    ]);

    // Order in Tenant B — must never appear in a Tenant A query.
    Database::insert('orders', [
        'id' => 'ordb0001-0000-0000-0000-000000000001', 'tenant_id' => TENANT_B,
        'retailer_id' => RETAILER_B, 'sales_executive_id' => null,
        'order_number' => 'SO/TEST/B0001', 'total_amount' => 50000,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'itemb001-0000-0000-0000-000000000001', 'order_id' => 'ordb0001-0000-0000-0000-000000000001',
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 5000, 'weight_kg' => 5000, 'volume_ltr' => 0,
        'taxable_amount' => 50000, 'line_total' => 50000,
    ]);
}

/**
 * $count retailers, each with exactly one DELIVERED order of 10 KG / ₹100 —
 * for the pagination hardening tests, which need more dimension groups than
 * the legacy LIMIT 500 to prove pagination actually reaches past it. Wipes
 * and reseeds independently of seed() above; the two are never used together
 * in the same test.
 *
 * @return list<string> the seeded retailer ids, in insertion order
 */
function seedManyRetailers(int $count): array
{
    foreach ([
        'order_items', 'orders', 'products', 'retailer_addresses', 'retailers',
        'sales_executives', 'routes', 'areas', 'brands', 'categories', 'users', 'tenants',
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('products', ['id' => PRODUCT_KG, 'tenant_id' => TENANT_A, 'name' => 'Rice Bag', 'sku' => 'RICE-01']);

    $orderDate = '2026-07-01 09:00:00';
    $retailerIds = [];

    for ($i = 0; $i < $count; $i++) {
        $retailerId = sprintf('%08x-aaaa-aaaa-aaaa-%012x', $i, $i);
        $orderId = sprintf('%08x-bbbb-bbbb-bbbb-%012x', $i, $i);
        $itemId = sprintf('%08x-cccc-cccc-cccc-%012x', $i, $i);
        $retailerIds[] = $retailerId;

        Database::insert('retailers', [
            'id' => $retailerId, 'tenant_id' => TENANT_A,
            'shop_name' => sprintf('Shop %04d', $i), 'code' => sprintf('SHOP%04d', $i),
        ]);
        Database::insert('orders', [
            'id' => $orderId, 'tenant_id' => TENANT_A, 'retailer_id' => $retailerId,
            'sales_executive_id' => null, 'order_number' => sprintf('SO/TEST/M%04d', $i), 'total_amount' => 100,
            'status' => 'DELIVERED', 'order_date' => $orderDate,
        ]);
        Database::insert('order_items', [
            'id' => $itemId, 'order_id' => $orderId,
            'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
            'quantity' => 10, 'weight_kg' => 10, 'volume_ltr' => 0,
            'taxable_amount' => 100, 'line_total' => 100,
        ]);
    }

    return $retailerIds;
}

const EXPORT_ORDER_INVOICED = 'oex00001-0000-0000-0000-000000000001';
const EXPORT_ORDER_NO_INVOICE = 'oex00002-0000-0000-0000-000000000002';
const EXPORT_ORDER_DUPLICATE_LINES = 'oex00003-0000-0000-0000-000000000003';
const EXPORT_ORDER_EXCLUDED = 'oex00004-0000-0000-0000-000000000004';
const EXPORT_ORDER_RETAILER2 = 'oex00005-0000-0000-0000-000000000005';

/**
 * Purpose-built fixture for OrderExportController: 3 products (for a
 * meaningful alphabetical-column-order test), a route, an invoiced order, a
 * not-yet-invoiced order, an order with two order_items lines for the same
 * product (duplicate-line defence — the real app never produces this, see
 * OrderService.php, but the export's read-side query must not trust that),
 * and an excluded (CANCELLED) order to prove default-status filtering.
 */
function seedExportFixture(): void
{
    foreach ([
        'invoices', 'order_items', 'orders', 'products', 'retailer_addresses', 'retailers',
        'sales_executives', 'routes', 'areas', 'brands', 'categories', 'users', 'tenants',
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('tenants', ['id' => TENANT_B, 'name' => 'Tenant B']);

    Database::insert('users', ['id' => USER_SE1, 'tenant_id' => TENANT_A, 'name' => 'Asha Patil', 'role' => 'SALES_EXECUTIVE']);

    Database::insert('sales_executives', ['id' => SE_1, 'tenant_id' => TENANT_A, 'user_id' => USER_SE1, 'employee_code' => 'EMP001']);

    Database::insert('routes', ['id' => ROUTE_1, 'tenant_id' => TENANT_A, 'name' => 'Route One', 'code' => 'RT1']);

    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1', 'route_id' => ROUTE_1]);
    Database::insert('retailers', ['id' => RETAILER_2, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop Two', 'code' => 'SHOP2']);
    Database::insert('retailers', ['id' => RETAILER_B, 'tenant_id' => TENANT_B, 'shop_name' => 'Other Tenant Shop', 'code' => 'OTHER']);

    // Deliberately not-yet-alphabetical insertion order, so a passing
    // column-order test actually proves the sort, not insertion order.
    Database::insert('products', ['id' => PRODUCT_PCS, 'tenant_id' => TENANT_A, 'name' => 'Soap Bar', 'sku' => 'SOAP-01']);
    Database::insert('products', ['id' => PRODUCT_KG, 'tenant_id' => TENANT_A, 'name' => 'Rice Bag', 'sku' => 'RICE-01']);
    Database::insert('products', ['id' => PRODUCT_ANJEER, 'tenant_id' => TENANT_A, 'name' => 'Anjeer', 'sku' => 'ANJ-01']);

    $orderDate = '2026-06-15 10:00:00';

    // Order 1: retailer1/route1/SE1, DELIVERED, invoiced. Anjeer 10 KG + Soap Bar 5 PCS.
    Database::insert('orders', [
        'id' => EXPORT_ORDER_INVOICED, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1,
        'sales_executive_id' => SE_1, 'order_number' => 'SO/TEST/E0001', 'total_amount' => 1500,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('invoices', ['id' => 'inv00001-0000-0000-0000-000000000001', 'order_id' => EXPORT_ORDER_INVOICED, 'invoice_number' => 'INV/TEST/00001']);
    Database::insert('order_items', [
        'id' => 'eitem001-0000-0000-0000-000000000001', 'order_id' => EXPORT_ORDER_INVOICED,
        'product_id' => PRODUCT_ANJEER, 'product_name' => 'Anjeer', 'sku' => 'ANJ-01', 'unit_code' => 'KG',
        'quantity' => 10, 'weight_kg' => 10, 'volume_ltr' => 0, 'taxable_amount' => 1000, 'line_total' => 1000,
    ]);
    Database::insert('order_items', [
        'id' => 'eitem002-0000-0000-0000-000000000002', 'order_id' => EXPORT_ORDER_INVOICED,
        'product_id' => PRODUCT_PCS, 'product_name' => 'Soap Bar', 'sku' => 'SOAP-01', 'unit_code' => 'PCS',
        'quantity' => 5, 'weight_kg' => 0, 'volume_ltr' => 0, 'taxable_amount' => 500, 'line_total' => 500,
    ]);

    // Order 2: retailer1, APPROVED (fulfilled, not yet dispatched) — no invoice yet. Rice Bag 8 KG.
    Database::insert('orders', [
        'id' => EXPORT_ORDER_NO_INVOICE, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1,
        'sales_executive_id' => SE_1, 'order_number' => 'SO/TEST/E0002', 'total_amount' => 800,
        'status' => 'APPROVED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'eitem003-0000-0000-0000-000000000003', 'order_id' => EXPORT_ORDER_NO_INVOICE,
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 8, 'weight_kg' => 8, 'volume_ltr' => 0, 'taxable_amount' => 800, 'line_total' => 800,
    ]);

    // Order 3: retailer2, DELIVERED — TWO order_items rows for the SAME
    // product (Rice Bag: 3 KG + 4 KG), inserted directly to bypass
    // OrderService's own duplicate-line rejection, proving the export's
    // read-side SUM+GROUP BY defends against it independently.
    Database::insert('orders', [
        'id' => EXPORT_ORDER_DUPLICATE_LINES, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_2,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/E0003', 'total_amount' => 700,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'eitem004-0000-0000-0000-000000000004', 'order_id' => EXPORT_ORDER_DUPLICATE_LINES,
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 3, 'weight_kg' => 3, 'volume_ltr' => 0, 'taxable_amount' => 300, 'line_total' => 300,
    ]);
    Database::insert('order_items', [
        'id' => 'eitem005-0000-0000-0000-000000000005', 'order_id' => EXPORT_ORDER_DUPLICATE_LINES,
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 4, 'weight_kg' => 4, 'volume_ltr' => 0, 'taxable_amount' => 400, 'line_total' => 400,
    ]);

    // Order 4: retailer2, CANCELLED — excluded by the FULFILLED default.
    Database::insert('orders', [
        'id' => EXPORT_ORDER_EXCLUDED, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_2,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/E0004', 'total_amount' => 999,
        'status' => 'CANCELLED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'eitem006-0000-0000-0000-000000000006', 'order_id' => EXPORT_ORDER_EXCLUDED,
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 99, 'weight_kg' => 99, 'volume_ltr' => 0, 'taxable_amount' => 999, 'line_total' => 999,
    ]);

    // Order 5: retailer2, PENDING — for the explicit-status-filter test, and
    // to keep retailer2 present under the default filter via order 3 above.
    Database::insert('orders', [
        'id' => EXPORT_ORDER_RETAILER2, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_2,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/E0005', 'total_amount' => 111,
        'status' => 'PENDING', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'eitem007-0000-0000-0000-000000000007', 'order_id' => EXPORT_ORDER_RETAILER2,
        'product_id' => PRODUCT_PCS, 'product_name' => 'Soap Bar', 'sku' => 'SOAP-01', 'unit_code' => 'PCS',
        'quantity' => 1, 'weight_kg' => 0, 'volume_ltr' => 0, 'taxable_amount' => 111, 'line_total' => 111,
    ]);

    // Tenant B — must never appear in a Tenant A export.
    Database::insert('orders', [
        'id' => 'oexb0001-0000-0000-0000-000000000001', 'tenant_id' => TENANT_B, 'retailer_id' => RETAILER_B,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/EB001', 'total_amount' => 77777,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'eitemb01-0000-0000-0000-000000000001', 'order_id' => 'oexb0001-0000-0000-0000-000000000001',
        'product_id' => PRODUCT_KG, 'product_name' => 'Rice Bag', 'sku' => 'RICE-01', 'unit_code' => 'KG',
        'quantity' => 777, 'weight_kg' => 777, 'volume_ltr' => 0, 'taxable_amount' => 77777, 'line_total' => 77777,
    ]);
}

/**
 * $count minimal orders sharing one retailer, no order_items — the export's
 * MAX_ORDERS pre-check only ever touches orders/retailers/routes/sales_
 * executives/users/invoices, so this is enough to test the >5000 rejection
 * without paying for order_items rows that would never be read anyway (the
 * rejection happens before the product-matrix query ever runs).
 */
function seedManyOrders(int $count): void
{
    foreach (['invoices', 'order_items', 'orders', 'retailers', 'tenants'] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);

    $orderDate = '2026-08-01 09:00:00';

    for ($i = 0; $i < $count; $i++) {
        Database::insert('orders', [
            'id' => sprintf('%08x-dddd-dddd-dddd-%012x', $i, $i),
            'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'sales_executive_id' => null,
            'order_number' => sprintf('SO/TEST/L%05d', $i), 'total_amount' => 10,
            'status' => 'DELIVERED', 'order_date' => $orderDate,
        ]);
    }
}

const WIDE_ORDER_ID = 'owide001-0000-0000-0000-000000000001';

/**
 * $productCount products, alphabetically named "Product-01".."Product-NN" so
 * insertion/alphabetical order matches numeric order, all in ONE order — for
 * the >Z/AA-column hardening tests. Product N's quantity is N, so a totals
 * formula's calculated value is independently checkable per column.
 *
 * Column arithmetic: 6 fixed columns, so product column N sits at absolute
 * sheet column 6+N. With productCount=42: column 27 is product 21, column
 * 42 is product 36, column 48 (6+42) is the last column.
 */
function seedWideProductFixture(int $productCount): void
{
    foreach (['invoices', 'order_items', 'orders', 'products', 'retailers', 'tenants'] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);

    $orderDate = '2026-06-15 10:00:00';
    Database::insert('orders', [
        'id' => WIDE_ORDER_ID, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/WIDE01', 'total_amount' => 0,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);

    for ($n = 1; $n <= $productCount; $n++) {
        $productId = sprintf('pwide%03d-0000-0000-0000-000000000000', $n);
        $name = sprintf('Product-%02d', $n);

        Database::insert('products', ['id' => $productId, 'tenant_id' => TENANT_A, 'name' => $name, 'sku' => sprintf('SKU-%02d', $n)]);
        Database::insert('order_items', [
            'id' => sprintf('iwide%03d-0000-0000-0000-000000000000', $n),
            'order_id' => WIDE_ORDER_ID, 'product_id' => $productId,
            'product_name' => $name, 'sku' => sprintf('SKU-%02d', $n), 'unit_code' => 'KG',
            'quantity' => $n, 'weight_kg' => $n, 'volume_ltr' => 0,
            'taxable_amount' => $n * 10, 'line_total' => $n * 10,
        ]);
    }
}

const RENAMED_OLD_ORDER = 'orenam01-0000-0000-0000-000000000001';
const RENAMED_NEW_ORDER = 'orenam02-0000-0000-0000-000000000002';
const RENAMED_PRODUCT_ID = 'prenam01-0000-0000-0000-000000000001';

/**
 * One product_id + unit_code, ordered twice under two different historical
 * product_name snapshots — for the renamed-product determinism test. Older
 * order first (earlier order_date AND lexicographically-earlier order_number),
 * newer second.
 */
function seedRenamedProductFixture(): void
{
    foreach (['invoices', 'order_items', 'orders', 'products', 'retailers', 'tenants'] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
    // Current products-master row is deliberately never read by the export —
    // its name here is neither "Old" nor "New", so a passing test proves the
    // export used the order_items snapshot, not this row.
    Database::insert('products', ['id' => RENAMED_PRODUCT_ID, 'tenant_id' => TENANT_A, 'name' => 'Current Master Name (unused)', 'sku' => 'REN-01']);

    Database::insert('orders', [
        'id' => RENAMED_OLD_ORDER, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/REN01', 'total_amount' => 100,
        'status' => 'DELIVERED', 'order_date' => '2026-01-01 09:00:00',
    ]);
    Database::insert('order_items', [
        'id' => 'irenam01-0000-0000-0000-000000000001', 'order_id' => RENAMED_OLD_ORDER,
        'product_id' => RENAMED_PRODUCT_ID, 'product_name' => 'Old Product Name', 'sku' => 'REN-01', 'unit_code' => 'KG',
        'quantity' => 4, 'weight_kg' => 4, 'volume_ltr' => 0, 'taxable_amount' => 100, 'line_total' => 100,
    ]);

    Database::insert('orders', [
        'id' => RENAMED_NEW_ORDER, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/REN02', 'total_amount' => 200,
        'status' => 'DELIVERED', 'order_date' => '2026-06-01 09:00:00',
    ]);
    Database::insert('order_items', [
        'id' => 'irenam02-0000-0000-0000-000000000002', 'order_id' => RENAMED_NEW_ORDER,
        'product_id' => RENAMED_PRODUCT_ID, 'product_name' => 'New Product Name', 'sku' => 'REN-01', 'unit_code' => 'KG',
        'quantity' => 6, 'weight_kg' => 6, 'volume_ltr' => 0, 'taxable_amount' => 200, 'line_total' => 200,
    ]);
}

const CHANGED_UOM_OLD_ORDER = 'ouom0001-0000-0000-0000-000000000001';
const CHANGED_UOM_NEW_ORDER = 'ouom0002-0000-0000-0000-000000000002';
const CHANGED_UOM_PRODUCT_ID = 'puom0001-0000-0000-0000-000000000001';

/**
 * One product_id, ordered once as PCS (older) and once as KG (newer) — for
 * the changed-UOM test. Must produce two separate columns/summary rows,
 * never a combined scalar.
 */
function seedChangedUomFixture(): void
{
    foreach (['invoices', 'order_items', 'orders', 'products', 'retailers', 'tenants'] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
    Database::insert('products', ['id' => CHANGED_UOM_PRODUCT_ID, 'tenant_id' => TENANT_A, 'name' => 'Product Name', 'sku' => 'UOM-01']);

    Database::insert('orders', [
        'id' => CHANGED_UOM_OLD_ORDER, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/UOM01', 'total_amount' => 50,
        'status' => 'DELIVERED', 'order_date' => '2026-01-01 09:00:00',
    ]);
    Database::insert('order_items', [
        'id' => 'iuom0001-0000-0000-0000-000000000001', 'order_id' => CHANGED_UOM_OLD_ORDER,
        'product_id' => CHANGED_UOM_PRODUCT_ID, 'product_name' => 'Product Name', 'sku' => 'UOM-01', 'unit_code' => 'PCS',
        'quantity' => 2, 'weight_kg' => 0, 'volume_ltr' => 0, 'taxable_amount' => 50, 'line_total' => 50,
    ]);

    Database::insert('orders', [
        'id' => CHANGED_UOM_NEW_ORDER, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1,
        'sales_executive_id' => null, 'order_number' => 'SO/TEST/UOM02', 'total_amount' => 500,
        'status' => 'DELIVERED', 'order_date' => '2026-06-01 09:00:00',
    ]);
    Database::insert('order_items', [
        'id' => 'iuom0002-0000-0000-0000-000000000002', 'order_id' => CHANGED_UOM_NEW_ORDER,
        'product_id' => CHANGED_UOM_PRODUCT_ID, 'product_name' => 'Product Name', 'sku' => 'UOM-01', 'unit_code' => 'KG',
        'quantity' => 5, 'weight_kg' => 5, 'volume_ltr' => 0, 'taxable_amount' => 500, 'line_total' => 500,
    ]);
}

const RO_ORDER_A = 'oro00001-0000-0000-0000-000000000001'; // retailer1/SE1, single line, round_off -0.40
const RO_ORDER_B = 'oro00002-0000-0000-0000-000000000002'; // retailer2/SE2, single line, round_off +0.40
const RO_ORDER_C = 'oro00003-0000-0000-0000-000000000003'; // retailer1/SE1, two lines, round_off exactly 0
const RO_ORDER_PENDING = 'oro00004-0000-0000-0000-000000000004'; // retailer1/SE1, PENDING — excluded by default
const RO_ORDER_TENANT_B = 'orob0001-0000-0000-0000-000000000001';
const RO_ORDER_OVERRIDE = 'oro00006-0000-0000-0000-000000000006'; // rate-approved-style total, deliberately not a rounding of its own line_total

const RO_PRODUCT_A = 'prro0001-0000-0000-0000-000000000001';
const RO_PRODUCT_B = 'prro0002-0000-0000-0000-000000000002';
const RO_CATEGORY_A = 'caro0001-0000-0000-0000-000000000001';
const RO_CATEGORY_B = 'caro0002-0000-0000-0000-000000000002';
const RO_BRAND_A = 'brro0001-0000-0000-0000-000000000001';
const RO_BRAND_B = 'brro0002-0000-0000-0000-000000000002';

/**
 * Sales-value / round-off consistency fixture. Mirrors the user-approved
 * example exactly: Order A has a taxable/line total of 2490.40 rounded down
 * to a final payable total_amount of 2490.00 (round_off -0.40); Order B has
 * 1000.60 rounded up to 1001.00 (round_off +0.40). Order C adds a
 * two-line order with no rounding at all (total_amount === sum of its two
 * lines exactly), so any test summing SUM(orders.total_amount) grouped by a
 * dimension that requires joining order_items (retailer/salesExecutive) can
 * prove it did not fan the single order out into two — a two-line order
 * whose total got double-counted would read 1000.00, not 500.00.
 *
 * total_amount is set directly (not derived from Money::roundOff()) because
 * this fixture is exercising ReportController/OrderExportController's SQL,
 * not OrderService's rounding formula — the latter is explicitly out of
 * scope for this fix.
 */
function seedRoundOff(): void
{
    foreach ([
        'invoices', 'order_items', 'orders', 'products', 'retailer_addresses', 'retailers',
        'sales_executives', 'routes', 'areas', 'brands', 'categories', 'users', 'tenants',
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('tenants', ['id' => TENANT_B, 'name' => 'Tenant B']);

    Database::insert('users', ['id' => USER_SE1, 'tenant_id' => TENANT_A, 'name' => 'Asha Patil', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('users', ['id' => USER_SE2, 'tenant_id' => TENANT_A, 'name' => 'Ravi Shah', 'role' => 'SALES_EXECUTIVE']);

    Database::insert('sales_executives', ['id' => SE_1, 'tenant_id' => TENANT_A, 'user_id' => USER_SE1, 'employee_code' => 'EMP001']);
    Database::insert('sales_executives', ['id' => SE_2, 'tenant_id' => TENANT_A, 'user_id' => USER_SE2, 'employee_code' => 'EMP002']);

    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
    Database::insert('retailers', ['id' => RETAILER_2, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop Two', 'code' => 'SHOP2']);
    Database::insert('retailers', ['id' => RETAILER_B, 'tenant_id' => TENANT_B, 'shop_name' => 'Other Tenant Shop', 'code' => 'OTHER']);

    Database::insert('categories', ['id' => RO_CATEGORY_A, 'tenant_id' => TENANT_A, 'name' => 'Category A']);
    Database::insert('categories', ['id' => RO_CATEGORY_B, 'tenant_id' => TENANT_A, 'name' => 'Category B']);
    Database::insert('brands', ['id' => RO_BRAND_A, 'tenant_id' => TENANT_A, 'name' => 'Brand A']);
    Database::insert('brands', ['id' => RO_BRAND_B, 'tenant_id' => TENANT_A, 'name' => 'Brand B']);

    Database::insert('products', [
        'id' => RO_PRODUCT_A, 'tenant_id' => TENANT_A, 'name' => 'Round-off Product A', 'sku' => 'RO-A',
        'category_id' => RO_CATEGORY_A, 'brand_id' => RO_BRAND_A,
    ]);
    Database::insert('products', [
        'id' => RO_PRODUCT_B, 'tenant_id' => TENANT_A, 'name' => 'Round-off Product B', 'sku' => 'RO-B',
        'category_id' => RO_CATEGORY_B, 'brand_id' => RO_BRAND_B,
    ]);

    $orderDate = '2026-09-04 10:00:00';

    // Order A: retailer1/SE1, DELIVERED. Subtotal 2490.40, round off -0.40, final 2490.00.
    Database::insert('orders', [
        'id' => RO_ORDER_A, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/RO001', 'total_amount' => 2490.00, 'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iro00001-0000-0000-0000-000000000001', 'order_id' => RO_ORDER_A,
        'product_id' => RO_PRODUCT_A, 'product_name' => 'Round-off Product A', 'sku' => 'RO-A', 'unit_code' => 'PCS',
        'quantity' => 10, 'weight_kg' => 10, 'volume_ltr' => 0, 'taxable_amount' => 2490.40, 'line_total' => 2490.40,
    ]);

    // Order B: retailer2/SE2, DELIVERED. Subtotal 1000.60, round off +0.40, final 1001.00.
    Database::insert('orders', [
        'id' => RO_ORDER_B, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_2, 'sales_executive_id' => SE_2,
        'order_number' => 'SO/TEST/RO002', 'total_amount' => 1001.00, 'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iro00002-0000-0000-0000-000000000002', 'order_id' => RO_ORDER_B,
        'product_id' => RO_PRODUCT_B, 'product_name' => 'Round-off Product B', 'sku' => 'RO-B', 'unit_code' => 'PCS',
        'quantity' => 5, 'weight_kg' => 5, 'volume_ltr' => 0, 'taxable_amount' => 1000.60, 'line_total' => 1000.60,
    ]);

    // Order C: retailer1/SE1, DELIVERED, TWO lines, no rounding at all —
    // the join-fan-out canary. Total 500.00 == 300.00 + 200.00 exactly.
    Database::insert('orders', [
        'id' => RO_ORDER_C, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/RO003', 'total_amount' => 500.00, 'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iro00003-0000-0000-0000-000000000003', 'order_id' => RO_ORDER_C,
        'product_id' => RO_PRODUCT_A, 'product_name' => 'Round-off Product A', 'sku' => 'RO-A', 'unit_code' => 'PCS',
        'quantity' => 3, 'weight_kg' => 3, 'volume_ltr' => 0, 'taxable_amount' => 300.00, 'line_total' => 300.00,
    ]);
    Database::insert('order_items', [
        'id' => 'iro00004-0000-0000-0000-000000000004', 'order_id' => RO_ORDER_C,
        'product_id' => RO_PRODUCT_B, 'product_name' => 'Round-off Product B', 'sku' => 'RO-B', 'unit_code' => 'PCS',
        'quantity' => 2, 'weight_kg' => 2, 'volume_ltr' => 0, 'taxable_amount' => 200.00, 'line_total' => 200.00,
    ]);

    // PENDING — excluded by the default FULFILLED status scope.
    Database::insert('orders', [
        'id' => RO_ORDER_PENDING, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/RO004', 'total_amount' => 9999.00, 'status' => 'PENDING', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iro00005-0000-0000-0000-000000000005', 'order_id' => RO_ORDER_PENDING,
        'product_id' => RO_PRODUCT_A, 'product_name' => 'Round-off Product A', 'sku' => 'RO-A', 'unit_code' => 'PCS',
        'quantity' => 1, 'weight_kg' => 1, 'volume_ltr' => 0, 'taxable_amount' => 9999.00, 'line_total' => 9999.00,
    ]);

    // Tenant B — must never appear in a Tenant A query/export.
    Database::insert('orders', [
        'id' => RO_ORDER_TENANT_B, 'tenant_id' => TENANT_B, 'retailer_id' => RETAILER_B, 'sales_executive_id' => null,
        'order_number' => 'SO/TEST/ROB01', 'total_amount' => 88888.00, 'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'irob0001-0000-0000-0000-000000000001', 'order_id' => RO_ORDER_TENANT_B,
        'product_id' => RO_PRODUCT_A, 'product_name' => 'Round-off Product A', 'sku' => 'RO-A', 'unit_code' => 'PCS',
        'quantity' => 1, 'weight_kg' => 1, 'volume_ltr' => 0, 'taxable_amount' => 88888.00, 'line_total' => 88888.00,
    ]);

    /*
     * A separate day, deliberately: total_amount (1234.56) is nowhere near
     * any nearest-rupee rounding of its line_total (1300.00) — standing in
     * for a rate-approved/manually-adjusted order. Proves the report reads
     * the stored orders.total_amount as-is rather than recomputing a total
     * from line_total + an assumed rounding rule.
     */
    Database::insert('orders', [
        'id' => RO_ORDER_OVERRIDE, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/RO006', 'total_amount' => 1234.56, 'status' => 'DELIVERED', 'order_date' => '2026-09-05 10:00:00',
    ]);
    Database::insert('order_items', [
        'id' => 'iro00006-0000-0000-0000-000000000006', 'order_id' => RO_ORDER_OVERRIDE,
        'product_id' => RO_PRODUCT_A, 'product_name' => 'Round-off Product A', 'sku' => 'RO-A', 'unit_code' => 'PCS',
        'quantity' => 1, 'weight_kg' => 1, 'volume_ltr' => 0, 'taxable_amount' => 1300.00, 'line_total' => 1300.00,
    ]);
}

const EX_ORDER_A = 'oex10001-0000-0000-0000-000000000001'; // retailer1/SE1, single line, exact 2490.40, no rounding
const EX_ORDER_B = 'oex10002-0000-0000-0000-000000000002'; // retailer2/SE2, single line, exact 1000.60, no rounding
const EX_ORDER_C = 'oex10003-0000-0000-0000-000000000003'; // retailer1/SE1, two lines summing to 500.30 exactly
const EX_ORDER_PENDING = 'oex10004-0000-0000-0000-000000000004'; // excluded by default status scope
const EX_ORDER_TENANT_B = 'oex1b001-0000-0000-0000-000000000001';

const EX_PRODUCT_A = 'pex10001-0000-0000-0000-000000000001';
const EX_PRODUCT_B = 'pex10002-0000-0000-0000-000000000002';
const EX_CATEGORY_A = 'cex10001-0000-0000-0000-000000000001';
const EX_CATEGORY_B = 'cex10002-0000-0000-0000-000000000002';
const EX_BRAND_A = 'bex10001-0000-0000-0000-000000000001';
const EX_BRAND_B = 'bex10002-0000-0000-0000-000000000002';

/**
 * REVERSED-rule fixture: total_amount preserves the exact 2-decimal
 * calculated amount, round_off is always 0.00 — the opposite of
 * seedRoundOff() above. Mirrors the client's own example (2490.40 stays
 * 2490.40) plus a case that would previously have rounded UP (1000.60) and
 * a multi-line order with no whole-rupee coincidence (500.30), so an
 * order-level total that summed one line twice would be caught immediately.
 */
function seedExactTotal(): void
{
    foreach ([
        'invoices', 'order_items', 'orders', 'products', 'retailer_addresses', 'retailers',
        'sales_executives', 'routes', 'areas', 'brands', 'categories', 'users', 'tenants',
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('tenants', ['id' => TENANT_B, 'name' => 'Tenant B']);

    Database::insert('users', ['id' => USER_SE1, 'tenant_id' => TENANT_A, 'name' => 'Asha Patil', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('users', ['id' => USER_SE2, 'tenant_id' => TENANT_A, 'name' => 'Ravi Shah', 'role' => 'SALES_EXECUTIVE']);

    Database::insert('sales_executives', ['id' => SE_1, 'tenant_id' => TENANT_A, 'user_id' => USER_SE1, 'employee_code' => 'EMP001']);
    Database::insert('sales_executives', ['id' => SE_2, 'tenant_id' => TENANT_A, 'user_id' => USER_SE2, 'employee_code' => 'EMP002']);

    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
    Database::insert('retailers', ['id' => RETAILER_2, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop Two', 'code' => 'SHOP2']);
    Database::insert('retailers', ['id' => RETAILER_B, 'tenant_id' => TENANT_B, 'shop_name' => 'Other Tenant Shop', 'code' => 'OTHER']);

    Database::insert('categories', ['id' => EX_CATEGORY_A, 'tenant_id' => TENANT_A, 'name' => 'Category A']);
    Database::insert('categories', ['id' => EX_CATEGORY_B, 'tenant_id' => TENANT_A, 'name' => 'Category B']);
    Database::insert('brands', ['id' => EX_BRAND_A, 'tenant_id' => TENANT_A, 'name' => 'Brand A']);
    Database::insert('brands', ['id' => EX_BRAND_B, 'tenant_id' => TENANT_A, 'name' => 'Brand B']);

    Database::insert('products', [
        'id' => EX_PRODUCT_A, 'tenant_id' => TENANT_A, 'name' => 'Exact Product A', 'sku' => 'EX-A',
        'category_id' => EX_CATEGORY_A, 'brand_id' => EX_BRAND_A,
    ]);
    Database::insert('products', [
        'id' => EX_PRODUCT_B, 'tenant_id' => TENANT_A, 'name' => 'Exact Product B', 'sku' => 'EX-B',
        'category_id' => EX_CATEGORY_B, 'brand_id' => EX_BRAND_B,
    ]);

    $orderDate = '2026-09-10 10:00:00';

    Database::insert('orders', [
        'id' => EX_ORDER_A, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/EX001', 'total_amount' => 2490.40, 'round_off' => 0.00,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iex10001-0000-0000-0000-000000000001', 'order_id' => EX_ORDER_A,
        'product_id' => EX_PRODUCT_A, 'product_name' => 'Exact Product A', 'sku' => 'EX-A', 'unit_code' => 'PCS',
        'quantity' => 10, 'weight_kg' => 10, 'volume_ltr' => 0, 'taxable_amount' => 2490.40, 'line_total' => 2490.40,
    ]);

    // Would have rounded UP to 1001.00 under the reversed (old) rule.
    Database::insert('orders', [
        'id' => EX_ORDER_B, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_2, 'sales_executive_id' => SE_2,
        'order_number' => 'SO/TEST/EX002', 'total_amount' => 1000.60, 'round_off' => 0.00,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iex10002-0000-0000-0000-000000000002', 'order_id' => EX_ORDER_B,
        'product_id' => EX_PRODUCT_B, 'product_name' => 'Exact Product B', 'sku' => 'EX-B', 'unit_code' => 'PCS',
        'quantity' => 5, 'weight_kg' => 5, 'volume_ltr' => 0, 'taxable_amount' => 1000.60, 'line_total' => 1000.60,
    ]);

    // Two lines, 300.00 + 200.30 = 500.30 — the join-fan-out canary.
    Database::insert('orders', [
        'id' => EX_ORDER_C, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/EX003', 'total_amount' => 500.30, 'round_off' => 0.00,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iex10003-0000-0000-0000-000000000003', 'order_id' => EX_ORDER_C,
        'product_id' => EX_PRODUCT_A, 'product_name' => 'Exact Product A', 'sku' => 'EX-A', 'unit_code' => 'PCS',
        'quantity' => 3, 'weight_kg' => 3, 'volume_ltr' => 0, 'taxable_amount' => 300.00, 'line_total' => 300.00,
    ]);
    Database::insert('order_items', [
        'id' => 'iex10004-0000-0000-0000-000000000004', 'order_id' => EX_ORDER_C,
        'product_id' => EX_PRODUCT_B, 'product_name' => 'Exact Product B', 'sku' => 'EX-B', 'unit_code' => 'PCS',
        'quantity' => 2, 'weight_kg' => 2, 'volume_ltr' => 0, 'taxable_amount' => 200.30, 'line_total' => 200.30,
    ]);

    Database::insert('orders', [
        'id' => EX_ORDER_PENDING, 'tenant_id' => TENANT_A, 'retailer_id' => RETAILER_1, 'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/EX004', 'total_amount' => 9999.00, 'round_off' => 0.00,
        'status' => 'PENDING', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iex10005-0000-0000-0000-000000000005', 'order_id' => EX_ORDER_PENDING,
        'product_id' => EX_PRODUCT_A, 'product_name' => 'Exact Product A', 'sku' => 'EX-A', 'unit_code' => 'PCS',
        'quantity' => 1, 'weight_kg' => 1, 'volume_ltr' => 0, 'taxable_amount' => 9999.00, 'line_total' => 9999.00,
    ]);

    Database::insert('orders', [
        'id' => EX_ORDER_TENANT_B, 'tenant_id' => TENANT_B, 'retailer_id' => RETAILER_B, 'sales_executive_id' => null,
        'order_number' => 'SO/TEST/EXB01', 'total_amount' => 88888.00, 'round_off' => 0.00,
        'status' => 'DELIVERED', 'order_date' => $orderDate,
    ]);
    Database::insert('order_items', [
        'id' => 'iex1b001-0000-0000-0000-000000000001', 'order_id' => EX_ORDER_TENANT_B,
        'product_id' => EX_PRODUCT_A, 'product_name' => 'Exact Product A', 'sku' => 'EX-A', 'unit_code' => 'PCS',
        'quantity' => 1, 'weight_kg' => 1, 'volume_ltr' => 0, 'taxable_amount' => 88888.00, 'line_total' => 88888.00,
    ]);
}
