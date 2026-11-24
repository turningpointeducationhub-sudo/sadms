<?php declare(strict_types=1);

/**
 * P34 fictional data (test + local preview). Every name, code and amount is invented.
 *
 * Company T ("Sahyadri Demo Distributors"), Maharashtra. Company T2 exists only to prove isolation.
 * Orders (order_date is stored UTC; the IST instant is what the business sees):
 *   O1  Anand Kirana / Ravi   DELIVERED   05 Oct 10:00 IST  Rice 10 KG 525.00 + Sunflower Oil 2 LTR 210.00   = 735.00
 *   O2  Anand Kirana / Meena  APPROVED    12 Oct 00:10 IST  (11 Oct UTC) Soap 5 PCS 118.00                    = 118.00
 *   O3  Balaji Stores / Ravi  PACKED      20 Oct 23:50 IST  Atta 20 KG 800.00 + Rice 5 KG 262.50, round-off −0.40 = 1,062.10
 *   O4  Chitra Traders (deleted shop) / Kiran (deleted SE)  DELIVERED  30 Sep 23:59:59.900 IST  Old Bag 3 BAG 945.00
 *   O5  Balaji / Ravi PENDING 15 Oct (never counted)        O6  Anand / Ravi CANCELLED 16 Oct (never counted)
 *   O7  Dev General (no route/type) / no salesperson DISPATCHED 01 Oct 00:00:00.000 IST  Rice 1 KG 52.50
 *   O8  Balaji / Ravi DELIVERED 18 Oct but soft-deleted (never counted)
 *   O10 Anand / Ravi OUT_FOR_DELIVERY 01 Nov 00:00 IST (outside October)
 *   O11 Balaji / Ravi DELIVERED 31 Dec 2025 23:30 IST  Rice 2 KG 105.00;  O12 same, 01 Jan 2026 00:15 IST (31 Dec UTC) 210.00
 *   O13 Balaji / Ravi APPROVED 28 Oct 00:05 IST (27 Oct UTC) Soap 1 PCS 23.60
 *   O9  company T2's order (never visible to T)
 */

use App\Core\Database;

const T = 'aaaaaaaa-0000-0000-0000-000000000034';
const T2 = 'bbbbbbbb-0000-0000-0000-000000000034';
const ADMIN = 'a1000000-0000-0000-0000-000000000001';
const SE1_USER = 'a1000000-0000-0000-0000-000000000002';
const SE2_USER = 'a1000000-0000-0000-0000-000000000003';
const SE3_USER = 'a1000000-0000-0000-0000-000000000004';
const RET_USER = 'a1000000-0000-0000-0000-000000000005';
const DRV_USER = 'a1000000-0000-0000-0000-000000000006';
const ADMIN2 = 'a2000000-0000-0000-0000-000000000001';
const SE1 = 'c1000000-0000-0000-0000-000000000001';   // Ravi Kulkarni, active
const SE2 = 'c1000000-0000-0000-0000-000000000002';   // Meena Joshi, inactive
const SE3 = 'c1000000-0000-0000-0000-000000000003';   // Kiran More, deleted
const A_PUNE = 'a3000000-0000-0000-0000-000000000001';
const A_NSK = 'a3000000-0000-0000-0000-000000000002';  // inactive
const RT_KOTH = 'b3000000-0000-0000-0000-000000000001';
const RT_HADP = 'b3000000-0000-0000-0000-000000000002';
const RT_NSK = 'b3000000-0000-0000-0000-000000000003';  // deleted
const C_GRAIN = 'c3000000-0000-0000-0000-000000000001';
const C_OIL = 'c3000000-0000-0000-0000-000000000002';
const B_SUN = 'd3000000-0000-0000-0000-000000000001';
const B_FARM = 'd3000000-0000-0000-0000-000000000002';
const P_RICE = 'e3000000-0000-0000-0000-000000000001';
const P_ATTA = 'e3000000-0000-0000-0000-000000000002';
const P_OIL = 'e3000000-0000-0000-0000-000000000003';
const P_SOAP = 'e3000000-0000-0000-0000-000000000004';  // no category, no brand
const P_OLD = 'e3000000-0000-0000-0000-000000000005';   // deleted product
const R1 = 'f3000000-0000-0000-0000-000000000001';      // Anand Kirana
const R2 = 'f3000000-0000-0000-0000-000000000002';      // Balaji Stores
const R3 = 'f3000000-0000-0000-0000-000000000003';      // Chitra Traders (deleted)
const R4 = 'f3000000-0000-0000-0000-000000000004';      // Dev General (two default addresses, no route/type)
const R_T2 = 'f4000000-0000-0000-0000-000000000001';
const P_T2 = 'e4000000-0000-0000-0000-000000000001';

function p34_seed(int $extraShops = 120): void
{
    Database::run('SET FOREIGN_KEY_CHECKS=0');
    foreach (['order_items', 'orders', 'retailer_addresses', 'retailers', 'products', 'categories', 'brands', 'routes', 'areas',
              'sales_executives', 'units', 'tax_rates', 'users', 'tenants'] as $t) {
        Database::run("DELETE FROM `$t`");
    }
    Database::run('SET FOREIGN_KEY_CHECKS=1');

    Database::insert('tenants', ['id' => T, 'name' => 'Sahyadri Demo Distributors', 'slug' => 'p34-demo', 'state_code' => '27']);
    Database::insert('tenants', ['id' => T2, 'name' => 'Other Demo Company', 'slug' => 'p34-other', 'state_code' => '27']);
    $units = [];
    foreach ([T, T2] as $t) {
        foreach (['KG', 'LTR', 'PCS', 'BAG'] as $code) {
            $units[$t][$code] = $id = substr(md5($t . $code), 0, 8) . '-0000-0000-0000-000000000034';
            Database::insert('units', ['id' => $id, 'tenant_id' => $t, 'code' => $code, 'name' => $code]);
        }
        Database::insert('tax_rates', ['id' => substr(md5($t . 'tax'), 0, 8) . '-0000-0000-0000-000000000034', 'tenant_id' => $t, 'name' => 'GST 5', 'rate' => '5.00']);
    }
    $tax = substr(md5(T . 'tax'), 0, 8) . '-0000-0000-0000-000000000034';

    foreach ([[ADMIN, T, 'SUPER_ADMIN', 'Owner Admin', 'ACTIVE'], [SE1_USER, T, 'SALES_EXECUTIVE', 'Ravi Kulkarni', 'ACTIVE'],
              [SE2_USER, T, 'SALES_EXECUTIVE', 'Meena Joshi', 'SUSPENDED'], [SE3_USER, T, 'SALES_EXECUTIVE', 'Kiran More', 'ACTIVE'],
              [RET_USER, T, 'RETAILER', 'Anand Login', 'ACTIVE'], [DRV_USER, T, 'DRIVER', 'Driver Demo', 'ACTIVE'],
              [ADMIN2, T2, 'SUPER_ADMIN', 'Other Admin', 'ACTIVE']] as [$id, $t, $role, $name, $status]) {
        Database::insert('users', ['id' => $id, 'tenant_id' => $t, 'name' => $name, 'role' => $role, 'status' => $status, 'password_hash' => 'x']);
    }
    foreach ([[SE1, SE1_USER, 'SE-101', 1, null], [SE2, SE2_USER, 'SE-102', 0, null], [SE3, SE3_USER, 'SE-103', 1, '2026-10-02 10:00:00']] as [$id, $u, $code, $active, $del]) {
        Database::insert('sales_executives', ['id' => $id, 'tenant_id' => T, 'user_id' => $u, 'employee_code' => $code, 'is_active' => $active, 'deleted_at' => $del]);
    }
    foreach ([[A_PUNE, 'AR-PUN', 'Pune City', 'Pune', 1], [A_NSK, 'AR-NSK', 'Nashik Road', 'Nashik', 0]] as [$id, $code, $name, $city, $active]) {
        Database::insert('areas', ['id' => $id, 'tenant_id' => T, 'code' => $code, 'name' => $name, 'city' => $city, 'state_code' => '27', 'is_active' => $active]);
    }
    foreach ([[RT_KOTH, A_PUNE, 'BT-KTH', 'Kothrud Beat', null], [RT_HADP, A_PUNE, 'BT-HDP', 'Hadapsar Beat', null],
              [RT_NSK, A_NSK, 'BT-NSK', 'Nashik Beat', '2026-10-01 00:00:00']] as [$id, $area, $code, $name, $del]) {
        Database::insert('routes', ['id' => $id, 'tenant_id' => T, 'area_id' => $area, 'code' => $code, 'name' => $name, 'deleted_at' => $del]);
    }
    Database::insert('categories', ['id' => C_GRAIN, 'tenant_id' => T, 'code' => 'CAT-GR', 'name' => 'Grains & Flour']);
    Database::insert('categories', ['id' => C_OIL, 'tenant_id' => T, 'code' => 'CAT-OIL', 'name' => 'Edible Oil']);
    Database::insert('brands', ['id' => B_SUN, 'tenant_id' => T, 'code' => 'BR-SUN', 'name' => 'Suryoday']);
    Database::insert('brands', ['id' => B_FARM, 'tenant_id' => T, 'code' => 'BR-FARM', 'name' => 'Shetkari Farms']);
    foreach ([[P_RICE, T, 'RICE-1', 'Kolam Rice', C_GRAIN, B_SUN, 'KG', 1, null], [P_ATTA, T, 'ATTA-1', 'Wheat Atta', C_GRAIN, B_FARM, 'KG', 1, null],
              [P_OIL, T, 'OIL-1', 'Sunflower Oil', C_OIL, B_SUN, 'LTR', 1, null], [P_SOAP, T, 'SOAP-1', 'Neem Soap', null, null, 'PCS', 1, null],
              [P_OLD, T, 'OLD-1', 'Old Bag Mix', C_GRAIN, B_FARM, 'BAG', 0, '2026-10-02 00:00:00'],
              [P_T2, T2, 'T2-1', 'Other Product', null, null, 'PCS', 1, null]] as [$id, $t, $sku, $name, $cat, $brand, $unit, $active, $del]) {
        Database::insert('products', ['id' => $id, 'tenant_id' => $t, 'sku' => $sku, 'name' => $name, 'category_id' => $cat, 'brand_id' => $brand,
            'unit_id' => $units[$t][$unit], 'tax_rate_id' => $t === T ? $tax : substr(md5(T2 . 'tax'), 0, 8) . '-0000-0000-0000-000000000034',
            'is_active' => $active, 'deleted_at' => $del]);
    }
    foreach ([[R1, T, 'ANK-001', 'Anand Kirana', 'Suresh Patil', 'Kirana', RT_KOTH, SE1, 1, null],
              [R2, T, 'BAL-002', 'Balaji Stores', 'Lata Pawar', 'Supermarket', RT_HADP, SE2, 1, null],
              [R3, T, 'CHT-003', 'Chitra Traders', 'Chitra Shah', 'Wholesale', RT_NSK, SE3, 0, '2026-10-03 00:00:00'],
              [R4, T, 'DEV-004', 'Dev General', null, null, null, null, 1, null],
              [R_T2, T2, 'OTH-001', 'Other Company Shop', null, 'Kirana', null, null, 1, null]] as [$id, $t, $code, $name, $owner, $type, $route, $se, $active, $del]) {
        Database::insert('retailers', ['id' => $id, 'tenant_id' => $t, 'code' => $code, 'shop_name' => $name, 'owner_name' => $owner,
            'shop_type' => $type, 'route_id' => $route, 'sales_executive_id' => $se, 'is_active' => $active, 'deleted_at' => $del]);
    }
    foreach ([['ad1', R1, '27', 1, '2026-01-01'], ['ad2', R2, '27', 1, '2026-01-01'], ['ad3', R3, '24', 1, '2026-01-01'],
              ['ad4', R4, '27', 1, '2026-01-01'], ['ad5', R4, '29', 1, '2026-02-01'], ['ad6', R1, '27', 0, '2026-03-01']] as [$id, $r, $state, $default, $created]) {
        Database::insert('retailer_addresses', ['id' => $id . '00000-0000-0000-0000-000000000034', 'retailer_id' => $r, 'address_line1' => 'Demo street',
            'state_code' => $state, 'is_default' => $default, 'created_at' => $created . ' 00:00:00']);
    }
    for ($i = 1; $i <= $extraShops; $i++) {
        $n = sprintf('%03d', $i);
        Database::insert('retailers', ['id' => sprintf('f5000000-0000-0000-0000-%012d', $i), 'tenant_id' => T, 'code' => "ZS-$n",
            'shop_name' => "Zeta Shop $n", 'shop_type' => 'Kirana', 'route_id' => RT_KOTH, 'is_active' => 1]);
    }

    // [order no, retailer, SE, status, order_date UTC, round_off, deleted_at, lines[product, name, sku, unit, qty, price, taxable, tax, kgPerUnit, ltrPerUnit]]
    $orders = [
        ['O1', R1, SE1, 'DELIVERED', '2026-10-05 04:30:00.000', '0.00', null, [[P_RICE, 'Kolam Rice', 'RICE-1', 'KG', 10, 50, 500, 25, 1, 0], [P_OIL, 'Sunflower Oil', 'OIL-1', 'LTR', 2, 100, 200, 10, 0.9, 1]]],
        ['O2', R1, SE2, 'APPROVED', '2026-10-11 18:40:00.000', '0.00', null, [[P_SOAP, 'Neem Soap', 'SOAP-1', 'PCS', 5, 20, 100, 18, 0.1, 0]]],
        ['O3', R2, SE1, 'PACKED', '2026-10-20 18:20:00.000', '-0.40', null, [[P_ATTA, 'Wheat Atta', 'ATTA-1', 'KG', 20, 40, 800, 0, 1, 0], [P_RICE, 'Kolam Rice (old name)', 'RICE-1', 'KG', 5, 50, 250, 12.5, 1, 0]]],
        ['O4', R3, SE3, 'DELIVERED', '2026-09-30 18:29:59.900', '0.00', null, [[P_OLD, 'Old Bag Mix', 'OLD-1', 'BAG', 3, 300, 900, 45, 25, 0]]],
        ['O5', R2, SE1, 'PENDING', '2026-10-15 06:00:00.000', '0.00', null, [[P_RICE, 'Kolam Rice', 'RICE-1', 'KG', 100, 50, 5000, 250, 1, 0]]],
        ['O6', R1, SE1, 'CANCELLED', '2026-10-16 06:00:00.000', '0.00', null, [[P_RICE, 'Kolam Rice', 'RICE-1', 'KG', 100, 50, 5000, 250, 1, 0]]],
        ['O7', R4, null, 'DISPATCHED', '2026-09-30 18:30:00.000', '0.00', null, [[P_RICE, 'Kolam Rice', 'RICE-1', 'KG', 1, 50, 50, 2.5, 1, 0]]],
        ['O8', R2, SE1, 'DELIVERED', '2026-10-18 06:00:00.000', '0.00', '2026-10-19 00:00:00', [[P_RICE, 'Kolam Rice', 'RICE-1', 'KG', 100, 50, 5000, 250, 1, 0]]],
        ['O10', R1, SE1, 'OUT_FOR_DELIVERY', '2026-10-31 18:30:00.000', '0.00', null, [[P_RICE, 'Kolam Rice', 'RICE-1', 'KG', 3, 50, 150, 7.5, 1, 0]]],
        ['O11', R2, SE1, 'DELIVERED', '2025-12-31 18:00:00.000', '0.00', null, [[P_RICE, 'Kolam Rice', 'RICE-1', 'KG', 2, 50, 100, 5, 1, 0]]],
        ['O12', R2, SE1, 'DELIVERED', '2025-12-31 18:45:00.000', '0.00', null, [[P_RICE, 'Kolam Rice', 'RICE-1', 'KG', 4, 50, 200, 10, 1, 0]]],
        ['O13', R2, SE1, 'APPROVED', '2026-10-27 18:35:00.000', '0.00', null, [[P_SOAP, 'Neem Soap', 'SOAP-1', 'PCS', 1, 20, 20, 3.6, 0.1, 0]]],
    ];
    foreach ($orders as [$no, $r, $se, $status, $at, $roundOff, $deleted, $lines]) {
        p34_order(T, $no, $r, $se, $status, $at, $roundOff, $deleted, $lines);
    }
    p34_order(T2, 'O9', R_T2, null, 'DELIVERED', '2026-10-10 06:00:00.000', '0.00', null, [[P_T2, 'Other Product', 'T2-1', 'PCS', 9, 100, 900, 0, 0, 0]]);
}

function p34_order(string $t, string $no, string $r, ?string $se, string $status, string $at, string $roundOff, ?string $deleted, array $lines): void
{
    $id = sprintf('9%07d-0000-0000-0000-%012d', crc32($t) % 9999999, crc32($no));
    $sum = ['taxable' => 0.0, 'tax' => 0.0, 'kg' => 0.0, 'ltr' => 0.0, 'qty' => 0.0];
    foreach ($lines as [, , , , $qty, , $taxable, $tax, $kg, $ltr]) {
        $sum['taxable'] += $taxable; $sum['tax'] += $tax; $sum['kg'] += $kg * $qty; $sum['ltr'] += $ltr * $qty; $sum['qty'] += $qty;
    }
    Database::insert('orders', ['id' => $id, 'tenant_id' => $t, 'retailer_id' => $r, 'sales_executive_id' => $se,
        'placed_by_user_id' => $t === T ? ADMIN : ADMIN2, 'order_number' => "SO/$no", 'status' => $status, 'source' => $se ? 'SALES_EXECUTIVE' : 'ADMIN',
        'order_date' => $at, 'created_at' => $at, 'subtotal' => $sum['taxable'], 'taxable_amount' => $sum['taxable'],
        'cgst_amount' => $sum['tax'] / 2, 'sgst_amount' => $sum['tax'] / 2, 'round_off' => $roundOff,
        'total_amount' => round($sum['taxable'] + $sum['tax'] + (float) $roundOff, 2), 'total_weight_kg' => $sum['kg'],
        'total_volume_ltr' => $sum['ltr'], 'total_quantity' => $sum['qty'], 'item_count' => count($lines), 'deleted_at' => $deleted]);
    foreach ($lines as [$p, $name, $sku, $unit, $qty, $price, $taxable, $tax, $kg, $ltr]) {
        Database::insert('order_items', ['id' => \App\Support\Uuid::v4(), 'order_id' => $id, 'product_id' => $p,
            'product_name' => $name, 'sku' => $sku, 'unit_code' => $unit, 'quantity' => $qty, 'unit_price' => $price, 'mrp' => $price,
            'tax_rate' => '5.00', 'taxable_amount' => $taxable, 'cgst_amount' => $tax / 2, 'sgst_amount' => $tax / 2,
            'line_total' => $taxable + $tax, 'weight_kg' => $kg * $qty, 'volume_ltr' => $ltr * $qty]);
    }
}
