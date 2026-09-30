<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Vehicle Plan Summary report/export test harness.
 *
 * Same real-DB, real-code approach as test_vehicle_plan_stops_bootstrap.php:
 * points the REAL, unmodified core classes at an isolated throwaway local
 * MySQL database (sadms_vps_test, schema = test_vehicle_plan_stops_schema.sql
 * plus one ALTER adding retailers.phone — this report is the first caller
 * that needs that column, and the shared schema snapshot predates it).
 *
 * Rows are seeded with plain Database::insert() calls, not via
 * VehiclePlanService — this report is entirely read-only and never touches
 * business-rule state (active_order_id uniqueness, stop-sync, snapshot
 * maintenance), so exercising that service layer here would only slow the
 * suite down without testing anything this controller actually depends on.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_vps_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');

require __DIR__ . '/src/Core/Config.php';
require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Database.php';
require __DIR__ . '/src/Core/Auth.php';
require __DIR__ . '/src/Core/Request.php';
require __DIR__ . '/src/Core/Response.php';
require __DIR__ . '/src/Core/Validator.php';
require_once __DIR__ . '/src/Support/Clock.php';
require __DIR__ . '/src/Support/Money.php';
require __DIR__ . '/src/Support/Uuid.php';
require __DIR__ . '/src/Domain/VehiclePlanSnapshotReadService.php'; // Vehicle Planning Phase 7E3C3 -- buildReport()/buildWorkbook() now use this for the additive planned-trip fields.
require __DIR__ . '/src/Http/Controllers/VehiclePlanSummaryController.php';

use App\Core\Auth;
use App\Core\Database;
use App\Http\Controllers\VehiclePlanSummaryController;
use App\Support\Uuid;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

const VPS_TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const VPS_TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const VPS_ADMIN_ID = 'a0000000-0000-0000-0000-000000000001';

function vpsSetAdmin(string $tenant = VPS_TENANT_A): void
{
    Auth::set(['id' => VPS_ADMIN_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

function vpsSetRole(string $role, string $tenant = VPS_TENANT_A): void
{
    Auth::set(['id' => 'u-' . strtolower($role), 'tenant_id' => $tenant, 'role' => $role]);
}

/** Fresh state for every scenario. */
function vpsSeedBase(): void
{
    foreach ([
        // Vehicle Planning Phase 7E3C3 -- vehicle_plan_order_items deleted
        // first, same RESTRICT-FK ordering reasoning every other bootstrap
        // in this project already documents for itself: it holds a plain FK
        // into vehicle_plan_orders, so deleting that parent first would
        // fail once any test in this file starts inserting snapshot rows.
        'vehicle_plan_order_items',
        'vehicle_plan_orders', 'vehicle_plan_stops', 'vehicle_plans', 'vehicles', 'drivers',
        'order_items', 'orders', 'products',
        'retailer_addresses', 'retailers', 'routes', 'areas',
        'sales_executives', 'number_sequences', 'audit_logs',
        'refresh_tokens', 'login_attempts', 'document_seller_snapshots', 'users', 'tenants', // Document history (2026-09-22) -- FK into tenants.
    ] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => VPS_TENANT_A, 'name' => 'Tenant A', 'slug' => 'tenant-a', 'is_active' => 1]);
    Database::insert('tenants', ['id' => VPS_TENANT_B, 'name' => 'Tenant B', 'slug' => 'tenant-b', 'is_active' => 1]);
    Database::insert('users', [
        'id' => VPS_ADMIN_ID, 'tenant_id' => VPS_TENANT_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN',
        'password_hash' => password_hash('adminpass', PASSWORD_BCRYPT),
    ]);
}

/** @param array<string,mixed> $overrides */
function vpsSeedRetailer(string $id, array $overrides = []): array
{
    $row = array_merge([
        'id' => $id,
        'tenant_id' => VPS_TENANT_A,
        'shop_name' => 'Retailer ' . substr($id, -4),
        'code' => 'RET-' . substr($id, -4),
        'phone' => '9800000000',
    ], $overrides);

    Database::insert('retailers', $row);

    return $row;
}

/**
 * A full Vehicle Plan, one order, one order item, one stop — inserted
 * directly (never through VehiclePlanService, see file docblock), so every
 * field a test cares about (plan_date, status, dispatched_at/completed_at,
 * retailer/product names) is exactly what the test set, nothing derived.
 *
 * @param array<string,mixed> $planOverrides
 * @param array<string,mixed> $orderOverrides
 * @param array<string,mixed> $itemOverrides
 */
function vpsSeedPlanWithOneOrder(
    string $planId, string $tenant, array $planOverrides = [],
    array $orderOverrides = [], array $itemOverrides = []
): array {
    $retailerId = $planOverrides['__retailerId'] ?? Uuid::v4();
    $stopSequence = $planOverrides['__stopSequence'] ?? 1;
    unset($planOverrides['__retailerId'], $planOverrides['__stopSequence']);

    $orderId = Uuid::v4();
    $stopId = Uuid::v4();

    $retailer = Database::selectOne('SELECT * FROM retailers WHERE id = :id', ['id' => $retailerId]);
    if ($retailer === null) {
        $retailer = vpsSeedRetailer($retailerId, ['tenant_id' => $tenant]);
    }

    $plan = array_merge([
        'id' => $planId,
        'tenant_id' => $tenant,
        'plan_number' => 'VP-' . substr($planId, -6),
        'plan_date' => date('Y-m-d'),
        'vehicle_id' => Uuid::v4(),
        'driver_name' => 'Test Driver',
        'driver_phone' => '9000000001',
        'vehicle_registration_number' => 'MH12AB1234',
        'vehicle_type' => 'TRUCK',
        'dispatch_location_name' => 'Main Godown',
        'status' => 'PLANNED',
        'created_by_user_id' => VPS_ADMIN_ID,
    ], $planOverrides);
    Database::insert('vehicle_plans', $plan);

    Database::insert('vehicle_plan_stops', [
        'id' => $stopId, 'tenant_id' => $tenant, 'vehicle_plan_id' => $planId,
        'retailer_id' => $retailerId, 'stop_key' => $retailerId, 'sequence_no' => $stopSequence,
        'retailer_name' => $retailer['shop_name'], 'retailer_code' => $retailer['code'],
    ]);

    $order = array_merge([
        'id' => $orderId,
        'tenant_id' => $tenant,
        'retailer_id' => $retailerId,
        'order_number' => 'ORD-' . substr($orderId, -6),
        'status' => 'APPROVED',
        'order_date' => date('Y-m-d H:i:s'),
        'total_amount' => '1000.00',
        'total_quantity' => '10.000',
        'total_weight_kg' => '10.000',
        'total_volume_ltr' => '10.000',
    ], $orderOverrides);
    Database::insert('orders', $order);

    $item = array_merge([
        'id' => Uuid::v4(), 'order_id' => $orderId, 'product_id' => Uuid::v4(),
        'product_name' => 'Test Product', 'sku' => 'SKU-1', 'unit_code' => 'PCS',
        'quantity' => '10.000', 'weight_kg' => '10.000', 'volume_ltr' => '10.000',
    ], $itemOverrides);
    Database::insert('order_items', $item);

    Database::insert('vehicle_plan_orders', [
        'id' => Uuid::v4(), 'tenant_id' => $tenant, 'vehicle_plan_id' => $planId, 'order_id' => $orderId,
        'sequence_no' => $stopSequence, 'retailer_id' => $retailerId, 'vehicle_plan_stop_id' => $stopId,
        'retailer_name' => $retailer['shop_name'], 'retailer_code' => $retailer['code'],
        'area_name' => 'Test Area', 'delivery_address' => 'Test Address',
        'active_order_id' => $orderId,
    ]);

    return ['planId' => $planId, 'orderId' => $orderId, 'retailerId' => $retailerId, 'stopId' => $stopId];
}

/** Calls VehiclePlanSummaryController's private buildReport() directly — summary() itself ends in Response::json()'s exit(). */
function vpsRunSummary(array $queryParams): array
{
    $_GET = $queryParams;
    $request = new \App\Core\Request();

    $controller = new VehiclePlanSummaryController();
    $method = new \ReflectionMethod($controller, 'buildReport');

    return $method->invoke($controller, $request);
}

/**
 * Calls VehiclePlanSummaryController's private buildWorkbook() directly —
 * export() itself ends in exit() (writing real HTTP headers).
 *
 * @return array{spreadsheet: Spreadsheet, filename: string, planCount: int}
 */
function vpsBuildExport(array $queryParams): array
{
    $_GET = $queryParams;
    $request = new \App\Core\Request();

    $controller = new VehiclePlanSummaryController();
    $method = new \ReflectionMethod($controller, 'buildWorkbook');

    return $method->invoke($controller, $request);
}

/** A sheet's used range read into a plain row-of-cells array, header row first. */
function vpsSheetToArray(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $headerRow): array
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
