<?php declare(strict_types=1);

/**
 * Bootstrap for the Company Settings test harness. Real, unmodified core
 * classes against an isolated throwaway local MySQL database
 * (sadms_company_test).
 *
 * Document history (2026-09-22): CompanyController::update()'s own cutover gate
 * (DocumentSellerSnapshot::gapCounts()) queries `invoices` and `credit_notes`
 * directly, which the old hand-picked tenants/users/audit_logs-only schema
 * (test_company_schema.sql) never had -- and those two tables' own FKs cascade
 * into orders/retailers/retailer_addresses/sales_executives/price_lists/routes.
 * Rather than hand-picking an ever-growing subset, this bootstrap now uses the
 * SAME full production-structure baseline test_delivery6a_bootstrap.php and
 * test_document_history.php already use, so this suite is never the one that
 * silently drifts from real production DDL. test_company_schema.sql is kept
 * only as the historical record of the narrower schema this suite used before.
 *
 * Setup:
 *   mysql -uroot -e "CREATE DATABASE sadms_company_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
 *   mysql -uroot sadms_company_test < ../../.release-audit/release-packages/prod_schema_structure_2026-09-21.sql
 *   mysql -uroot sadms_company_test < database/migrations/2026_09_23_document_seller_snapshots.sql
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_company_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');

foreach (['Core/Config', 'Core/HttpException', 'Core/Database', 'Core/Router', 'Core/Jwt', 'Core/Auth', 'Core/Request', 'Core/Response',
          'Core/Validator', 'Core/Audit', 'Support/Uuid', 'Support/Gst', 'Support/CompanyLogo',
          'Domain/DocumentSellerSnapshot', // Document history (2026-09-22) -- CompanyController::update()'s own cutover gate.
          'Http/Controllers/CompanyController'] as $f) {
    require __DIR__ . '/src/' . $f . '.php';
}

use App\Core\Database;

const CO_TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const CO_TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
const CO_ADMIN_A = 'a0000000-0000-0000-0000-000000000001';
const CO_ADMIN_B = 'b0000000-0000-0000-0000-000000000001';

/** Fresh state for every scenario. Tenant A is a bare production-like tenant: name + state 27, nothing else. */
function coSeed(): void
{
    foreach (['audit_logs', 'document_seller_snapshots', 'users', 'tenants'] as $t) {
        Database::run("DELETE FROM `$t`");
    }
    Database::insert('tenants', ['id' => CO_TENANT_A, 'name' => 'Tenant A Trading', 'legal_name' => 'Tenant A Trading', 'slug' => 'tenant-a', 'state_code' => '27', 'is_active' => 1]);
    Database::insert('tenants', ['id' => CO_TENANT_B, 'name' => 'Tenant B Traders', 'slug' => 'tenant-b', 'state_code' => '29', 'is_active' => 1]);
    Database::insert('users', ['id' => CO_ADMIN_A, 'tenant_id' => CO_TENANT_A, 'name' => 'Admin A', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
    Database::insert('users', ['id' => CO_ADMIN_B, 'tenant_id' => CO_TENANT_B, 'name' => 'Admin B', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
}

/** GSTIN with a correct base-36 check digit, built independently of Gst::isValidGstin(). */
function coGstin(string $first14): string
{
    $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $sum = 0;
    for ($i = 0; $i < 14; $i++) {
        $p = strpos($alphabet, $first14[$i]) * (($i % 2 === 0) ? 1 : 2);
        $sum += intdiv($p, 36) + ($p % 36);
    }

    return $first14 . $alphabet[(36 - ($sum % 36)) % 36];
}
