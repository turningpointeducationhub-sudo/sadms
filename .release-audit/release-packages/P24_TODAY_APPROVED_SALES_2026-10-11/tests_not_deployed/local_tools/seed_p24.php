<?php declare(strict_types=1);
/**
 * P24 (Today's Approved Sales) local fixture — SYNTHETIC data only, isolated MariaDB on 127.0.0.1:3324, database sadms_p24.
 * Never point this at production or a shared database: it empties every table first.
 *
 *   php seed_p24.php /path/to/apps/api-php      (prints JSON: ids used by the scenarios)
 *
 * Tenant A: admin, se1 (shops A1, A2), se2 (shop B), ret1 (shop A2's own login).
 *   Products: P1 100.00 GST 0 %;  P2 250.00 GST 18 %.  Stock is ample so dispatch never blocks.
 * Tenant B: adminB, seB (shop TB1) — for wrong-tenant checks.
 */
$api = $argv[1] ?? '';
putenv('APP_ENV=testing'); putenv('DB_HOST=127.0.0.1'); putenv('DB_PORT=3324'); putenv('DB_NAME=' . (getenv('P24_DB') ?: 'sadms_p24'));
putenv('DB_USER=root'); putenv('DB_PASS=');
require $api . '/src/autoload.php';

use App\Core\Database as DB;
use App\Support\Uuid;

DB::run('SET FOREIGN_KEY_CHECKS=0');
foreach (DB::select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = "BASE TABLE"') as $r) {
    DB::run('DELETE FROM `' . $r['t'] . '`');
}
DB::run('SET FOREIGN_KEY_CHECKS=1');

const PW = 'Synthetic-Pass-1';
$ids = [];

function tenant(array &$ids, string $p, string $name): void
{
    $T = $ids[$p . 'T'] = Uuid::v4();
    DB::insert('tenants', ['id' => $T, 'name' => $name, 'slug' => 'synthetic-' . substr($T, 0, 6), 'state_code' => '27', 'is_active' => 1]);
    DB::insert('units', ['id' => $ids[$p . 'unitPCS'] = Uuid::v4(), 'tenant_id' => $T, 'code' => 'PCS', 'name' => 'Piece', 'decimal_places' => 0]);
    foreach (['0' => '0.00', '18' => '18.00'] as $k => $rate) {
        DB::insert('tax_rates', ['id' => $ids[$p . 'tax' . $k] = Uuid::v4(), 'tenant_id' => $T, 'name' => "GST $k", 'rate' => $rate]);
    }
    DB::insert('godowns', ['id' => Uuid::v4(), 'tenant_id' => $T, 'code' => 'G1', 'name' => 'Main Godown', 'is_default' => 1, 'is_active' => 1]);
}

function product(array &$ids, string $p, string $key, string $name, string $tax, string $price): void
{
    DB::insert('products', ['id' => $ids[$key] = Uuid::v4(), 'tenant_id' => $ids[$p . 'T'], 'sku' => 'DEMO-' . $key, 'name' => $name, 'hsn_code' => '0902',
        'unit_id' => $ids[$p . 'unitPCS'], 'tax_rate_id' => $ids[$p . 'tax' . $tax], 'mrp' => $price, 'distributor_price' => $price,
        'retailer_price' => $price, 'purchase_price' => $price, 'weight_kg' => '0.500', 'min_order_qty' => '1.000',
        'stock_qty' => '100000.000', 'is_active' => 1]);
}

function user(array &$ids, string $p, string $key, string $role, string $name): void
{
    DB::insert('users', ['id' => $ids[$key] = Uuid::v4(), 'tenant_id' => $ids[$p . 'T'], 'name' => $name, 'email' => "$key@synthetic.test",
        'role' => $role, 'password_hash' => password_hash(PW, PASSWORD_BCRYPT), 'status' => 'ACTIVE', 'must_change_password' => 0]);
}

function executive(array &$ids, string $p, string $key, string $name): void
{
    user($ids, $p, $key, 'SALES_EXECUTIVE', $name);
    DB::insert('sales_executives', ['id' => $ids[$key . '.se'] = Uuid::v4(), 'tenant_id' => $ids[$p . 'T'], 'user_id' => $ids[$key],
        'employee_code' => strtoupper($key), 'is_active' => 1]);
}

function shop(array &$ids, string $p, string $key, string $name, ?string $seKey, ?string $userKey = null): void
{
    DB::insert('retailers', ['id' => $ids[$key] = Uuid::v4(), 'tenant_id' => $ids[$p . 'T'], 'code' => 'R-' . strtoupper($key), 'shop_name' => $name,
        'user_id' => $userKey ? $ids[$userKey] : null, 'sales_executive_id' => $seKey ? $ids[$seKey . '.se'] : null, 'phone' => '9000000099',
        'credit_limit' => '0.00', 'outstanding_amount' => '0.00', 'allow_direct_ordering' => 1, 'is_active' => 1]);
    DB::insert('retailer_addresses', ['id' => Uuid::v4(), 'retailer_id' => $ids[$key], 'address_line1' => 'Synthetic Market Road', 'city' => 'Pune',
        'state_code' => '27', 'pincode' => '411001', 'is_default' => 1]);
}

tenant($ids, '', 'Synthetic Distributors');
product($ids, '', 'P1', 'सुगंधा चाय पत्ती 250 ग्राम (काल्पनिक)', '0', '100.00');
product($ids, '', 'P2', 'Synthetic Biscuit Family Pack 800 g', '18', '250.00');
user($ids, '', 'admin', 'SUPER_ADMIN', 'Synthetic Admin');
executive($ids, '', 'se1', 'Synthetic Executive One');
executive($ids, '', 'se2', 'Synthetic Executive Two');
user($ids, '', 'ret1', 'RETAILER', 'Synthetic Shop Login');
shop($ids, '', 'shopA1', 'आनंद किराना (काल्पनिक)', 'se1');
shop($ids, '', 'shopA2', 'Sharma Kirana (synthetic)', 'se1', 'ret1');
shop($ids, '', 'shopB', 'Patil Stores (synthetic)', 'se2');

tenant($ids, 'B', 'Other Synthetic Tenant');
product($ids, 'B', 'BP1', 'Tenant B product', '0', '100.00');
user($ids, 'B', 'adminB', 'SUPER_ADMIN', 'Tenant B Admin');
executive($ids, 'B', 'seB', 'Tenant B Executive');
shop($ids, 'B', 'shopTB1', 'Tenant B Shop', 'seB');

echo json_encode($ids, JSON_UNESCAPED_UNICODE) . "\n";
