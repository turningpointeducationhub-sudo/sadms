<?php declare(strict_types=1);

/**
 * Vehicle Plan Summary -> Order Details -> Client Report: one row per order
 * per plan, one quantity column per distinct product/unit riding on the
 * report's trips, actual issued invoice numbers, BILL AMT., blank collection
 * columns — JSON assembly and its own XLSX workbook.
 *
 * Same real-DB, real-code harness as test_vehicle_plan_summary.php (shared
 * bootstrap, sadms_vps_test). All data is synthetic.
 *
 * Run: php test_vehicle_plan_summary_client_report.php
 */

require __DIR__ . '/test_vehicle_plan_summary_bootstrap.php';

use App\Core\Database;
use App\Domain\VehiclePlanSnapshotReadService;
use App\Http\Controllers\VehiclePlanSummaryController;
use App\Support\Uuid;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;

    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo "FAIL: $label -- " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

// ---------------------------------------------------------------------
// fixtures
// ---------------------------------------------------------------------

const P_POOJA = 'c0000000-0000-0000-0000-000000000001';
const P_BIG = 'c0000000-0000-0000-0000-000000000002';
const P_SMALL = 'c0000000-0000-0000-0000-000000000003';
const P_KHOBA = 'c0000000-0000-0000-0000-000000000004';
const P_KHOBA_SALEE = 'c0000000-0000-0000-0000-000000000005';   // similar name, different product
const P_SABU = 'c0000000-0000-0000-0000-000000000006';          // beyond the original four columns
const P_GONE = 'c0000000-0000-0000-0000-000000000007';          // on an order line, absent from the catalog
const P_TENANT_B = 'c0000000-0000-0000-0000-0000000000b1';

const CATALOG_A = [
    P_POOJA => 'नारळ पूजा (NARAL POOJA)',
    P_BIG => 'नारळ मद्रास बिग (NARAL MADRAS BIG)',
    P_SMALL => 'नारळ १२५ स्मॉल (NARAL 125 SMALL)',
    P_KHOBA => 'खोबरा (KHOBARA)',
    P_KHOBA_SALEE => 'खोबरा सळी (KHOBARA SALEE)',
    P_SABU => 'साबुदाना (SABUDANA)',
];

function vcrPlan(string $date, string $tenant = VPS_TENANT_A): string
{
    $id = Uuid::v4();
    Database::insert('vehicle_plans', [
        'id' => $id, 'tenant_id' => $tenant, 'plan_number' => 'VP/2026-27/' . substr($id, -5),
        'plan_date' => $date, 'vehicle_id' => Uuid::v4(), 'driver_name' => 'Test Driver', 'driver_phone' => '9000000001',
        'vehicle_registration_number' => 'MH12AB1234', 'vehicle_type' => 'TRUCK', 'dispatch_location_name' => 'Main Godown',
        'status' => 'PLANNED', 'created_by_user_id' => VPS_ADMIN_ID,
    ]);

    return $id;
}

function vcrSalesman(string $name): string
{
    $userId = Uuid::v4();
    Database::insert('users', [
        'id' => $userId, 'tenant_id' => VPS_TENANT_A, 'name' => $name, 'role' => 'SALES_EXECUTIVE',
        'password_hash' => 'x', 'phone' => '9' . substr((string) crc32($userId), 0, 9),
    ]);
    $seId = Uuid::v4();
    Database::insert('sales_executives', [
        'id' => $seId, 'tenant_id' => VPS_TENANT_A, 'user_id' => $userId, 'employee_code' => 'SE-' . substr($seId, -4),
    ]);

    return $seId;
}

/**
 * One order; lines are [productId, qty, unit?, orderLineName?]. The order-line
 * name defaults to the catalog name (order_items snapshots it per order).
 *
 * @param list<array{0:string,1:string,2?:string,3?:string}> $lines
 */
function vcrOrder(string $orderNumber, string $retailerId, array $lines, string $totalAmount, ?string $salesExecutiveId = null, string $tenant = VPS_TENANT_A): array
{
    $orderId = Uuid::v4();
    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => $tenant, 'retailer_id' => $retailerId, 'order_number' => $orderNumber,
        'sales_executive_id' => $salesExecutiveId, 'status' => 'APPROVED', 'order_date' => '2026-09-19 10:00:00',
        'total_amount' => $totalAmount,
    ]);
    $itemIds = [];
    foreach ($lines as $line) {
        [$productId, $qty] = $line;
        $itemIds[] = $itemId = Uuid::v4();
        Database::insert('order_items', [
            'id' => $itemId, 'order_id' => $orderId, 'product_id' => $productId,
            'product_name' => $line[3] ?? (CATALOG_A[$productId] ?? 'Old Discontinued Product'), 'sku' => 'SKU-' . substr($productId, -2),
            'unit_code' => $line[2] ?? 'PCS', 'quantity' => $qty, 'weight_kg' => $qty, 'volume_ltr' => '0.000',
        ]);
    }

    return ['orderId' => $orderId, 'itemIds' => $itemIds, 'retailerId' => $retailerId];
}

function vcrInvoice(array $order, string $number, string $tenant = VPS_TENANT_A): void
{
    Database::insert('invoices', [
        'id' => Uuid::v4(), 'tenant_id' => $tenant, 'order_id' => $order['orderId'], 'retailer_id' => $order['retailerId'],
        'invoice_number' => $number, 'total_amount' => '1.00',
    ]);
}

/** Puts an order on a plan at a given saved stop sequence; returns the membership id. */
function vcrAttach(string $planId, array $order, int $sequence, ?string $routeName = 'Beat Alpha', string $tenant = VPS_TENANT_A): string
{
    $retailer = Database::selectOne('SELECT * FROM retailers WHERE id = :id', ['id' => $order['retailerId']]);
    $stopId = Uuid::v4();
    Database::insert('vehicle_plan_stops', [
        'id' => $stopId, 'tenant_id' => $tenant, 'vehicle_plan_id' => $planId, 'retailer_id' => $order['retailerId'],
        'stop_key' => Uuid::v4(), 'sequence_no' => $sequence, 'retailer_name' => $retailer['shop_name'], 'retailer_code' => $retailer['code'],
    ]);
    $membershipId = Uuid::v4();
    Database::insert('vehicle_plan_orders', [
        'id' => $membershipId, 'tenant_id' => $tenant, 'vehicle_plan_id' => $planId, 'order_id' => $order['orderId'],
        'sequence_no' => $sequence, 'retailer_id' => $order['retailerId'], 'vehicle_plan_stop_id' => $stopId,
        'retailer_name' => $retailer['shop_name'], 'retailer_code' => $retailer['code'], 'route_name' => $routeName,
        'active_order_id' => $order['orderId'],
    ]);

    return $membershipId;
}

function vcrSnapshot(string $planId, string $membershipId, array $order, int $lineIndex, string $plannedQty): void
{
    Database::insert('vehicle_plan_order_items', [
        'id' => Uuid::v4(), 'tenant_id' => VPS_TENANT_A, 'vehicle_plan_order_id' => $membershipId,
        'vehicle_plan_id' => $planId, 'order_id' => $order['orderId'], 'order_item_id' => $order['itemIds'][$lineIndex],
        'planned_qty' => $plannedQty, 'planned_weight_kg' => $plannedQty, 'planned_volume_ltr' => '0.000',
    ]);
}

function vcrInvoke(string $method, mixed ...$args): mixed
{
    $m = new \ReflectionMethod(VehiclePlanSummaryController::class, $method);

    return $m->isStatic() ? $m->invoke(null, ...$args) : $m->invoke(new VehiclePlanSummaryController(), ...$args);
}

/** The real JSON payload (buildOrderDetails) for a query, as the signed-in tenant. */
function vcrPayload(array $query): array
{
    $_GET = $query;

    return vcrInvoke('buildOrderDetails', new \App\Core\Request());
}

function vcrPlanBlock(array $payload, string $planId): array
{
    foreach ($payload['plans'] as $plan) {
        if ($plan['planId'] === $planId) {
            return $plan;
        }
    }
    throw new \RuntimeException("plan $planId missing from report");
}

function vcrRow(array $plan, string $orderNumber): array
{
    foreach ($plan['rows'] as $row) {
        if ($row['orderNumber'] === $orderNumber) {
            return $row;
        }
    }
    throw new \RuntimeException("order $orderNumber missing from plan");
}

function k(string $productId, string $unit = 'PCS'): string
{
    return $productId . '|' . $unit;
}

/**
 * The shared synthetic dataset. Plan A (2026-09-20), saved stop sequence
 * deliberately NOT in order-number order:
 *   seq 1  SO/…00012  Shop X  POOJA 5 (older order-line name) + BIG 3 + BIG 2 + KHOBA 1.5 KG + KHOBA SALEE 2 KG   bill 1500.50  Ravi   INV/2026-27/00101
 *   seq 2  SO/…00010  Shop Y  SMALL 4 + SABUDANA 7 KG + KHOBA 2 PCS (same product, other unit)                    bill  800.00  —      no invoice (a tenant-B invoice row pointing at it must be ignored)
 *   seq 3  SO/…00011  Shop X  POOJA 1 (separate order, same shop)                                                bill  120.25  Ravi   INV/2026-27/00102
 *   seq 4  SO/…00013  Shop Z  split, snapshot: BIG 6 of 10; SMALL 5 omitted; discontinued product 3 PCS          bill 2000.00  —      INV/2026-27/00100
 * Plan B (2026-09-21): the other 4 BIG of SO/…00013 + a removed membership (SO/…00014).
 * Tenant B: its own catalog product, plan (same date), order and invoice.
 */
function vcrSeed(): array
{
    Database::run('DELETE FROM invoices');
    vpsSeedBase();
    foreach (CATALOG_A as $id => $name) {
        Database::insert('products', ['id' => $id, 'tenant_id' => VPS_TENANT_A, 'name' => $name]);
    }
    Database::insert('products', ['id' => P_TENANT_B, 'tenant_id' => VPS_TENANT_B, 'name' => 'Tenant B Only Product']);
    $ravi = vcrSalesman('Ravi Patil');

    $shopX = Uuid::v4();
    vpsSeedRetailer($shopX, ['shop_name' => 'Shree Ganesh Kirana & General Stores, Near Old Bus Stand, Main Market Road (Wholesale)']);
    $shopY = Uuid::v4();
    vpsSeedRetailer($shopY, ['shop_name' => 'Shop Y']);
    $shopZ = Uuid::v4();
    vpsSeedRetailer($shopZ, ['shop_name' => 'Shop Z']);

    $planA = vcrPlan('2026-09-20');
    $o12 = vcrOrder('SO/2026-27/00012', $shopX, [[P_POOJA, '5', 'PCS', 'नारळ पूजा'], [P_BIG, '3'], [P_BIG, '2'], [P_KHOBA, '1.5', 'KG'], [P_KHOBA_SALEE, '2', 'KG']], '1500.50', $ravi);
    $o10 = vcrOrder('SO/2026-27/00010', $shopY, [[P_SMALL, '4'], [P_SABU, '7', 'KG'], [P_KHOBA, '2', 'PCS']], '800.00');
    $o11 = vcrOrder('SO/2026-27/00011', $shopX, [[P_POOJA, '1']], '120.25', $ravi);
    $o13 = vcrOrder('SO/2026-27/00013', $shopZ, [[P_BIG, '10'], [P_SMALL, '5'], [P_GONE, '3']], '2000.00');
    vcrInvoice($o12, 'INV/2026-27/00101');
    vcrInvoice($o11, 'INV/2026-27/00102');
    vcrInvoice($o13, 'INV/2026-27/00100');
    vcrInvoice($o10, 'INV/B/99999', VPS_TENANT_B);       // corrupt cross-tenant row: must never surface

    vcrAttach($planA, $o12, 1);
    vcrAttach($planA, $o10, 2, 'Beat Beta');
    vcrAttach($planA, $o11, 3);
    $m13a = vcrAttach($planA, $o13, 4);
    vcrSnapshot($planA, $m13a, $o13, 0, '6');
    vcrSnapshot($planA, $m13a, $o13, 2, '3');

    // Trip 1 released for re-plan (removed_at stays NULL, active_order_id cleared) so trip 2 can carry the remainder.
    Database::update('vehicle_plan_orders', [
        'active_order_id' => null, 'released_for_replan_at' => '2026-09-20 18:00:00', 'released_by_user_id' => VPS_ADMIN_ID,
        'release_reason' => 'Remainder re-planned', 'release_idempotency_key' => Uuid::v4(), 'release_request_fingerprint' => hash('sha256', Uuid::v4()),
    ], 'id = :id', ['id' => $m13a]);

    $planB = vcrPlan('2026-09-21');
    $m13b = vcrAttach($planB, $o13, 1);
    vcrSnapshot($planB, $m13b, $o13, 0, '4');
    $o14 = vcrOrder('SO/2026-27/00014', $shopY, [[P_SABU, '9', 'KG']], '50.00');
    vcrAttach($planB, $o14, 2);
    Database::update('vehicle_plan_orders', ['removed_at' => '2026-09-21 08:00:00', 'active_order_id' => null], 'order_id = :o', ['o' => $o14['orderId']]);

    // Tenant B, same date.
    $bShop = Uuid::v4();
    vpsSeedRetailer($bShop, ['tenant_id' => VPS_TENANT_B, 'shop_name' => 'Tenant B Shop']);
    $planTB = vcrPlan('2026-09-20', VPS_TENANT_B);
    $oB = vcrOrder('SO/2026-27/00001', $bShop, [[P_TENANT_B, '8']], '999.00', null, VPS_TENANT_B);
    vcrInvoice($oB, 'INV/2026-27/00001', VPS_TENANT_B);
    vcrAttach($planTB, $oB, 1, 'Beat B', VPS_TENANT_B);

    return compact('planA', 'planB', 'planTB');
}

// ---------------------------------------------------------------------

// invoices is not in the shared bootstrap's cleanup list and holds an FK into orders: never leave rows behind for other suites.
register_shutdown_function(static fn () => Database::run('DELETE FROM invoices'));

vpsSetAdmin();
$ids = vcrSeed();
$day1 = vcrPayload(['from' => '2026-09-20', 'to' => '2026-09-20']);
$planA = vcrPlanBlock($day1, $ids['planA']);

check('only the selected plan/date and tenant appear; one row per active order', function () use ($day1, $planA) {
    assertSame(1, count($day1['plans']), 'plan blocks on 2026-09-20 (tenant B excluded)');
    assertSame(4, count($planA['rows']), 'rows = distinct orders on plan A');
});

check('rows follow ascending order-number sequence, numbered from 1; saved stop sequence untouched', function () use ($planA, $ids) {
    assertSame(['SO/2026-27/00010', 'SO/2026-27/00011', 'SO/2026-27/00012', 'SO/2026-27/00013'], array_column($planA['rows'], 'orderNumber'), 'order');
    assertSame([1, 2, 3, 4], array_column($planA['rows'], 'srNo'), 'sr no');
    $seq = Database::select(
        'SELECT o.order_number FROM vehicle_plan_orders vpo JOIN orders o ON o.id = vpo.order_id WHERE vpo.vehicle_plan_id = :p ORDER BY vpo.sequence_no',
        ['p' => $ids['planA']]
    );
    assertSame(['SO/2026-27/00012', 'SO/2026-27/00010', 'SO/2026-27/00011', 'SO/2026-27/00013'], array_column($seq, 'order_number'), 'saved sequence');
});

check('one column per distinct product/unit on the included trips — beyond the original four, discontinued products included', function () use ($day1) {
    $got = array_map(static fn ($c) => [$c['productId'], $c['unit']], $day1['productColumns']);
    $expected = [[P_POOJA, 'PCS'], [P_BIG, 'PCS'], [P_SMALL, 'PCS'], [P_KHOBA, 'KG'], [P_KHOBA, 'PCS'], [P_KHOBA_SALEE, 'KG'], [P_SABU, 'KG'], [P_GONE, 'PCS']];
    $sort = static fn (array $a) => (sort($a) ? $a : $a);
    assertSame($sort($expected), $sort($got), 'column set');
    assertSame(8, count($day1['productColumns']), 'count');
    assertTrue(!in_array(P_TENANT_B, array_column($day1['productColumns'], 'productId'), true), 'tenant B product absent');
});

check('column order = catalog display order (name, as the database collates it), then product id, then unit; off-catalog products last', function () use ($day1) {
    $catalogOrder = array_column(Database::select(
        'SELECT id FROM products WHERE tenant_id = :t ORDER BY name ASC, id ASC', ['t' => VPS_TENANT_A]
    ), 'id');
    $expected = [];
    foreach ($catalogOrder as $id) {
        foreach ($id === P_KHOBA ? ['KG', 'PCS'] : [null] as $unit) {
            $expected[] = $unit === null ? $id : "$id|$unit";
        }
    }
    $expected[] = P_GONE;
    $got = array_map(static fn ($c) => $c['productId'] === P_KHOBA ? $c['key'] : $c['productId'], $day1['productColumns']);
    assertSame($expected, $got, 'order');
});

check('headings use the company catalog name (one column even when order lines carry older names); off-catalog falls back to the line name', function () use ($day1) {
    $byKey = array_column($day1['productColumns'], null, 'key');
    assertSame('नारळ पूजा (NARAL POOJA)', $byKey[k(P_POOJA)]['name'], 'catalog name, not the older line name');
    assertSame('Old Discontinued Product', $byKey[k(P_GONE)]['name'], 'fallback name');
    assertSame(['KG', 'PCS'], [$byKey[k(P_KHOBA, 'KG')]['unit'], $byKey[k(P_KHOBA, 'PCS')]['unit']], 'units shown per column');
});

check('similar names stay separate products; mixed units of one product stay separate columns, never converted', function () use ($planA) {
    $row12 = vcrRow($planA, 'SO/2026-27/00012');
    $row10 = vcrRow($planA, 'SO/2026-27/00010');
    assertSame([1.5, 2.0], [$row12['quantities'][k(P_KHOBA, 'KG')], $row12['quantities'][k(P_KHOBA_SALEE, 'KG')]], 'KHOBARA vs KHOBARA SALEE');
    assertSame([null, 2.0], [$row10['quantities'][k(P_KHOBA, 'KG')], $row10['quantities'][k(P_KHOBA, 'PCS')]], 'KG and PCS separate');
    assertSame([1.5, 2.0], [$planA['totals']['quantities'][k(P_KHOBA, 'KG')], $planA['totals']['quantities'][k(P_KHOBA, 'PCS')]], 'totals per unit');
});

check('multiple lines of one product on one order are summed once; bill amount counted once', function () use ($planA) {
    $row = vcrRow($planA, 'SO/2026-27/00012');
    assertSame(5.0, $row['quantities'][k(P_BIG)], 'BIG 3 + 2');
    assertSame(5.0, $row['quantities'][k(P_POOJA)], 'POOJA under catalog column');
    assertSame(null, $row['quantities'][k(P_SMALL)], 'absent product -> null (blank)');
    assertSame(1500.5, $row['billAmount'], 'bill once despite 5 lines');
    assertSame('Ravi Patil', $row['salesman'], 'salesman');
});

check('separate orders for the same shop stay separate rows', function () use ($planA) {
    $shopX = array_values(array_filter($planA['rows'], static fn ($r) => str_starts_with($r['shopName'], 'Shree Ganesh')));
    assertSame(['SO/2026-27/00011', 'SO/2026-27/00012'], array_column($shopX, 'orderNumber'), 'shop X orders');
});

check('split order: each trip shows only its snapshot allocation (6 + 4 = 10), omitted line not resurrected, marked on both trips', function () use ($planA, $ids) {
    $a = vcrRow($planA, 'SO/2026-27/00013');
    assertSame([6.0, null, 3.0], [$a['quantities'][k(P_BIG)], $a['quantities'][k(P_SMALL)], $a['quantities'][k(P_GONE)]], 'trip 1');
    assertTrue($a['splitAcrossTrips'] && $a['tripQuantityDiffersFromOrder'], 'trip 1 flags');
    assertSame(1, count($planA['planNotes']), 'split note on trip 1');

    $day2 = vcrPayload(['from' => '2026-09-21', 'to' => '2026-09-21']);
    $b = vcrPlanBlock($day2, $ids['planB']);
    assertSame(1, count($b['rows']), 'removed membership excluded');
    assertSame([[P_BIG, 'PCS']], array_map(static fn ($c) => [$c['productId'], $c['unit']], $day2['productColumns']), 'trip 2 columns (removed order adds none)');
    assertSame(4.0, $b['rows'][0]['quantities'][k(P_BIG)], 'trip 2 BIG');
    assertSame(2000.0, $b['rows'][0]['billAmount'], 'full order value repeats, not prorated');
    assertTrue($b['rows'][0]['splitAcrossTrips'], 'marked on trip 2');
});

check('legacy membership (no snapshot rows) uses full order-item quantities', function () use ($planA) {
    $row = vcrRow($planA, 'SO/2026-27/00010');
    assertSame([4.0, 7.0, 2.0], [$row['quantities'][k(P_SMALL)], $row['quantities'][k(P_SABU, 'KG')], $row['quantities'][k(P_KHOBA)]], 'legacy quantities');
    assertTrue(!$row['tripQuantityDiffersFromOrder'] && !$row['splitAcrossTrips'], 'legacy flags');
});

check('INVOICE NO. = actual issued invoice numbers; missing invoice -> empty list; cross-tenant invoice row ignored', function () use ($planA) {
    assertSame(
        [[], ['INV/2026-27/00102'], ['INV/2026-27/00101'], ['INV/2026-27/00100']],
        array_column($planA['rows'], 'invoiceNumbers'),
        'invoice numbers per row'
    );
});

check('several invoices for one order are all shown in the one row, with no multiplication', function () {
    $plans = [['id' => 'p', 'plan_number' => 'VP', 'plan_date' => '2026-09-20', 'status' => 'PLANNED', 'vehicle_registration_number' => 'X', 'driver_name' => 'D']];
    $memberships = [['vehicle_plan_order_id' => 'm', 'vehicle_plan_id' => 'p', 'retailer_name' => 'S', 'route_name' => null, 'order_id' => 'o',
        'order_number' => 'SO/1', 'total_amount' => '100.00', 'salesman_name' => null, 'trip_count' => 1]];
    $items = [['vehicle_plan_order_id' => 'm', 'product_id' => 'x', 'unit_code' => 'PCS', 'product_name' => 'X', 'quantity' => '2', 'planned_qty' => '2']];
    $columns = [['key' => 'x|PCS', 'productId' => 'x', 'name' => 'X', 'unit' => 'PCS']];
    $plan = vcrInvoke('buildClientReport', $plans, $memberships, $items, $columns, ['o' => ['INV/1', 'INV/2']])[0];
    assertSame(1, count($plan['rows']), 'one row');
    assertSame(['INV/1', 'INV/2'], $plan['rows'][0]['invoiceNumbers'], 'both numbers');
    assertSame([2.0, 100.0], [$plan['totals']['quantities']['x|PCS'], $plan['totals']['billAmount']], 'no multiplication');
});

check('totals: each column in its own unit, BILL AMT. once per order; every on-trip quantity lands in exactly one column', function () use ($planA, $ids) {
    $t = $planA['totals'];
    assertSame(6.0, $t['quantities'][k(P_POOJA)], 'POOJA 5 + 1');
    assertSame(11.0, $t['quantities'][k(P_BIG)], 'BIG 5 + 6');
    assertSame(4420.75, $t['billAmount'], 'bill total = 1500.50 + 800.00 + 120.25 + 2000.00');
    $shared = VehiclePlanSnapshotReadService::totalsForPlans([$ids['planA']], VPS_TENANT_A)[$ids['planA']]['totalQuantity'];
    assertSame((float) $shared, (float) array_sum(array_filter($t['quantities'], 'is_float')), 'conservation vs the shared planned-trip total (identity check only, never displayed)');
});

check('collection cells are always null; no payments read', function () use ($planA) {
    foreach ($planA['rows'] as $row) {
        foreach (['cash', 'online', 'balance', 'total', 'remark'] as $k) {
            assertSame(null, $row[$k], "$k on {$row['orderNumber']}");
        }
    }
    assertSame(null, vcrRow($planA, 'SO/2026-27/00010')['salesman'], 'missing salesman stays blank');
});

check('a range spanning both trips has no cross-trip grand total and one shared column list', function () use ($ids) {
    $both = vcrPayload(['from' => '2026-09-20', 'to' => '2026-09-21']);
    assertSame(2, count($both['plans']), 'two plan blocks');
    assertSame(8, count($both['productColumns']), 'shared column list');
    assertSame([4420.75, 2000.0], array_map(static fn ($p) => $p['totals']['billAmount'], $both['plans']), 'per-trip totals only');
    assertSame(false, array_key_exists('grandTotal', $both), 'no cross-trip total');
    foreach ($both['plans'] as $plan) {
        foreach ($plan['rows'] as $row) {
            assertSame(array_column($both['productColumns'], 'key'), array_keys($row['quantities']), 'every row carries every column, same order');
        }
    }
});

check('company isolation: tenant B sees only its plan, product, and invoice', function () use ($ids) {
    vpsSetAdmin(VPS_TENANT_B);
    try {
        $b = vcrPayload(['from' => '2026-09-20', 'to' => '2026-09-20']);
    } finally {
        vpsSetAdmin();
    }
    assertSame([$ids['planTB']], array_column($b['plans'], 'planId'), 'plans');
    assertSame([P_TENANT_B], array_column($b['productColumns'], 'productId'), 'columns');
    assertSame(['Tenant B Only Product'], array_column($b['productColumns'], 'name'), 'heading');
    assertSame([['INV/2026-27/00001']], array_column($b['plans'][0]['rows'], 'invoiceNumbers'), 'invoice');
});

check('payload shape: no fixed mapping, warning flag or unmapped list remains; Detailed Items unchanged', function () use ($day1, $planA) {
    assertSame(['from', 'to', 'productColumns', 'notes', 'plans', 'items'], array_keys($day1), 'payload keys');
    assertTrue(!array_key_exists('unmappedProducts', $day1['plans'][0]), 'no unmapped list');
    assertSame(12, count($day1['items']), 'Detailed Items (on-screen, unaffected by the 2026-09-24 Excel change): every original order_item line on plan A (5 + 3 + 1 + 3), incl. the omitted snapshot line');

    // 2026-09-24 -- the main export's combined Order Details sheet is now
    // ONE ROW PER ORDER (matching the Client Report's own 'plans[].rows',
    // never per item) -- it is therefore no longer expected to match
    // Detailed Items' own item-level row count; it matches the Client
    // Report's own order-level row count instead.
    $export = vpsBuildExport(['from' => '2026-09-20', 'to' => '2026-09-20']);
    $sheet = $export['spreadsheet']->getSheetByName('Order Details');
    $orderRowCount = 0;
    for ($r = 6; $sheet->getCell('A' . $r)->getValue() !== null && $sheet->getCell('A' . $r)->getValue() !== 'TOTAL'; $r++) {
        $orderRowCount++;
    }
    assertSame(count($planA['rows']), $orderRowCount, 'Order Details sheet row count matches the Client Report order-level row count for this plan/date');
});

check('existing two-sheet export unchanged', function () {
    $export = vpsBuildExport(['from' => '2026-09-20', 'to' => '2026-09-20']);
    assertSame(['Vehicle Plan Summary', 'Order Details'], $export['spreadsheet']->getSheetNames(), 'sheets');
});

// ---------------------------------------------------------------------
// Client Report workbook
// ---------------------------------------------------------------------

function vcrWorkbook(array $query): \PhpOffice\PhpSpreadsheet\Spreadsheet
{
    $_GET = $query;
    $wb = vcrInvoke('buildClientReportWorkbook', new \App\Core\Request())['spreadsheet'];
    $file = sys_get_temp_dir() . '/vcr_' . bin2hex(random_bytes(4)) . '.xlsx';
    (new Xlsx($wb))->save($file);
    $reloaded = IOFactory::load($file);
    unlink($file);

    return $reloaded;
}

check('client workbook: dynamic columns in the JSON order, invoice numbers, totals, blank collection cells, horizontal pagination', function () use ($day1) {
    $s = vcrWorkbook(['from' => '2026-09-20', 'to' => '2026-09-20'])->getSheet(0);
    assertTrue(str_starts_with($s->getTitle(), 'VP-2026-27-'), 'sanitised sheet title: ' . $s->getTitle());

    $heading = [];
    for ($c = 1; $c <= 18; $c++) {
        $heading[] = $s->getCell([$c, 4])->getValue();
    }
    $productHeads = array_map(static fn ($col) => $col['name'] . "\n(" . $col['unit'] . ')', $day1['productColumns']);
    assertSame(array_merge(['SR. NO.', 'SALESMAN', 'INVOICE NO.', 'SHOP NAME'], $productHeads, ['BILL AMT.', 'RECEIVED', null, 'BALANCE', 'TOTAL', 'REMARK']), $heading, 'heading row');
    assertSame(['CASH', 'ONLINE'], [$s->getCell('N5')->getValue(), $s->getCell('O5')->getValue()], 'RECEIVED sub-headings');
    assertTrue(isset($s->getMergeCells()['N4:O4']), 'RECEIVED merged over CASH/ONLINE');

    assertSame(['Not generated', 'INV/2026-27/00102', 'INV/2026-27/00101', 'INV/2026-27/00100 †'],
        [$s->getCell('C6')->getValue(), $s->getCell('C7')->getValue(), $s->getCell('C8')->getValue(), $s->getCell('C9')->getValue()], 'INVOICE NO. column');

    $colOf = array_flip(array_column($day1['productColumns'], 'key'));
    $cell = static fn (string $key, int $row) => $s->getCell([5 + $colOf[$key], $row])->getValue();
    assertSame([5.0, null, 11.0], [$cell(k(P_BIG), 8), $cell(k(P_BIG), 6), $cell(k(P_BIG), 10)], 'BIG row / blank / total');
    assertSame(4420.75, $s->getCell('M10')->getValue(), 'bill total');
    for ($c = 14; $c <= 18; $c++) {
        for ($r = 6; $r <= 10; $r++) {
            assertSame(null, $s->getCell([$c, $r])->getValue(), "collection cell $c,$r empty");
        }
    }
    assertTrue($s->getStyle('A10')->getFont()->getBold(), 'totals bold');
    assertSame('#,##0.00', $s->getStyle('M6')->getNumberFormat()->getFormatCode(), 'amount 2dp');

    $setup = $s->getPageSetup();
    assertSame('landscape', $setup->getOrientation(), 'landscape');
    assertSame([4, 5], $setup->getRowsToRepeatAtTop(), 'heading rows repeat');
    assertSame(['A', 'D'], $setup->getColumnsToRepeatAtLeft(), '8 products > 6: identifying columns repeat on each horizontal page');
    assertSame(100, $setup->getScale(), 'no shrinking');
});

check('client workbook with few products fits one page wide', function () {
    $s = vcrWorkbook(['from' => '2026-09-21', 'to' => '2026-09-21'])->getSheet(0);
    assertSame([1, 0], [$s->getPageSetup()->getFitToWidth(), $s->getPageSetup()->getFitToHeight()], 'fit to width');
});

check('client workbook refuses more than the per-export plan cap', function () {
    Database::run('DELETE FROM invoices');
    vpsSeedBase();
    for ($i = 0; $i < 101; $i++) {
        vcrPlan('2026-09-22');
    }
    $_GET = ['from' => '2026-09-22', 'to' => '2026-09-22'];
    try {
        vcrInvoke('buildClientReportWorkbook', new \App\Core\Request());
    } catch (\App\Core\HttpException $e) {
        assertTrue(str_contains($e->getMessage(), 'Narrow the date range'), 'business rule: ' . $e->getMessage());

        return;
    }
    throw new \RuntimeException('101 plans accepted');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
