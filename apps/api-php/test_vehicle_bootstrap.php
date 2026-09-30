<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Vehicle Master local test harness.
 *
 * Same approach as test_payment_bootstrap.php: points the REAL, unmodified
 * Database.php/Auth.php/Config.php/Request.php/Response.php/Validator.php/
 * Audit.php/Clock.php/Uuid.php/Presenter.php/ListQuery.php at an isolated
 * throwaway local MySQL database (sadms_vehicle_test, schema in
 * test_vehicle_schema.sql — the exact shape from database/migrations/
 * 2026_09_06_vehicle_planning.sql) and calls VehicleController exactly as
 * production would.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_vehicle_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');

require __DIR__ . '/src/Core/Config.php';
require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Database.php';
require __DIR__ . '/src/Core/Router.php';
require __DIR__ . '/src/Core/Auth.php';
require __DIR__ . '/src/Core/Request.php';
require __DIR__ . '/src/Core/Response.php';
require __DIR__ . '/src/Core/Validator.php';
require __DIR__ . '/src/Core/ListQuery.php';
require __DIR__ . '/src/Core/Presenter.php';
require __DIR__ . '/src/Core/Audit.php';
require __DIR__ . '/src/Support/Clock.php';
require __DIR__ . '/src/Support/Uuid.php';
require __DIR__ . '/src/Http/Controllers/VehicleController.php';

use App\Core\Auth;
use App\Core\Database;

const V_TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const V_TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const V_ADMIN_ID = 'admin000-0000-0000-0000-000000000001';
const V_ADMIN_B_ID = 'admin000-0000-0000-0000-000000000002';
const V_SE_ID = 'se111111-1111-1111-1111-111111111111';
const V_RETAILER_ID = 'r1111111-1111-1111-1111-111111111111';

function vSetAdmin(string $tenant = V_TENANT_A): void
{
    Auth::set(['id' => $tenant === V_TENANT_A ? V_ADMIN_ID : V_ADMIN_B_ID, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

function vSetExecutive(): void
{
    Auth::set(['id' => V_SE_ID, 'tenant_id' => V_TENANT_A, 'role' => 'SALES_EXECUTIVE', 'sales_executive_id' => V_SE_ID]);
}

function vSetRetailer(): void
{
    Auth::set(['id' => V_RETAILER_ID, 'tenant_id' => V_TENANT_A, 'role' => 'RETAILER', 'retailer_id' => V_RETAILER_ID]);
}

/** Fresh state for every scenario. */
function vSeedBase(): void
{
    foreach (['vehicles', 'document_seller_snapshots', 'audit_logs', 'users', 'tenants'] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => V_TENANT_A, 'name' => 'Tenant A']);
    Database::insert('tenants', ['id' => V_TENANT_B, 'name' => 'Tenant B']);
    Database::insert('users', ['id' => V_ADMIN_ID, 'tenant_id' => V_TENANT_A, 'name' => 'Admin A', 'role' => 'SUPER_ADMIN']);
    Database::insert('users', ['id' => V_ADMIN_B_ID, 'tenant_id' => V_TENANT_B, 'name' => 'Admin B', 'role' => 'SUPER_ADMIN']);
}

function vCount(): int
{
    return (int) Database::scalar('SELECT COUNT(*) FROM vehicles');
}

function vRow(string $id): array
{
    return Database::selectOne('SELECT * FROM vehicles WHERE id = :id', ['id' => $id])
        ?? throw new \RuntimeException('missing vehicle');
}
