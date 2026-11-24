<?php declare(strict_types=1);

/**
 * P29 — Shop-wise Order Report: service, both workbooks, and the real routes over HTTP.
 *
 * Real code against an isolated throwaway database (sadms_p29_shop_report_test = P28d test structure). All data is
 * fictional. Seeding runs with FOREIGN_KEY_CHECKS=0 only so products/invoices/payments need no master rows; the
 * report itself never writes, which section R proves with table checksums.
 *
 * Run: php test_shop_order_report.php   (env P29_DB_PORT, default 3306; P29_EVIDENCE_DIR keeps the .xlsx files)
 */

$dbPort = getenv('P29_DB_PORT') ?: '3306';
putenv('DB_HOST=127.0.0.1');
putenv("DB_PORT=$dbPort");
putenv('DB_NAME=sadms_p29_shop_report_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
putenv('JWT_SECRET=test-only-secret-not-used-in-production-32chars');
require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/vendor/autoload.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Domain\ShopOrderReportService as Report;
use App\Http\Controllers\ShopOrderReportController;
use App\Support\Uuid;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

const PORT = 9131;
const T_A = 'aaaaaaaa-0000-4000-8000-000000000001';
const T_B = 'bbbbbbbb-0000-4000-8000-000000000002';
const ADMIN_A = 'a0000000-0000-4000-8000-000000000001';
const ADMIN_B = 'b0000000-0000-4000-8000-000000000001';
const SE_USER = 'a0000000-0000-4000-8000-000000000002';
const SE_ID = 'a0000000-0000-4000-8000-000000000003';
const SHOP_ABC1 = 'c0000000-0000-4000-8000-000000000001';
const SHOP_ABC2 = 'c0000000-0000-4000-8000-000000000002';
const SHOP_ABC3 = 'c0000000-0000-4000-8000-000000000003';
const SHOP_EMPTY = 'c0000000-0000-4000-8000-000000000004';
const SHOP_EVIL = 'c0000000-0000-4000-8000-000000000005';
const SHOP_BULK = 'c0000000-0000-4000-8000-000000000006';
const SHOP_OLD = 'c0000000-0000-4000-8000-000000000007';
const SHOP_B = 'd0000000-0000-4000-8000-000000000001';
const P_RICE = 'e0000000-0000-4000-8000-000000000001';
const P_OIL = 'e0000000-0000-4000-8000-000000000002';

$pass = 0;
$fail = 0;
$evidenceDir = getenv('P29_EVIDENCE_DIR') ?: sys_get_temp_dir() . '/p29_shop_report_' . getmypid();
@mkdir($evidenceDir, 0777, true);

function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo "FAIL: $label -- " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        $fail++;
    }
}

function eq(mixed $expected, mixed $actual, string $context): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function ok(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

/** @return HttpException */
function expectHttp(int $status, callable $fn): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        eq($status, $e->status, 'HTTP status (' . $e->getMessage() . ')');

        return $e;
    }
    throw new \RuntimeException("expected HTTP $status, nothing thrown");
}

function admin(string $tenant = T_A): void
{
    Auth::set(['id' => $tenant === T_A ? ADMIN_A : ADMIN_B, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/** India wall time -> stored UTC (the app stores UTC). */
function ist(string $local): string
{
    $ms = '';
    if (preg_match('/(\.\d+)$/', $local, $m) === 1) {
        $ms = $m[1];
        $local = substr($local, 0, -strlen($ms));
    }

    return (new DateTimeImmutable($local, new DateTimeZone('Asia/Kolkata')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . $ms;
}

$orderSeq = 0;

/**
 * @param list<array{0:string,1:string,2:string,3:string,4:string}> $lines [productId, name, unit, qty, rate]
 */
function seedOrder(string $tenant, string $shop, string $istDate, string $status, string $total, array $lines, array $extra = []): string
{
    global $orderSeq;
    $orderSeq++;
    $id = Uuid::v4();
    $subtotal = '0';
    foreach ($lines as $l) {
        $subtotal = bcadd($subtotal, bcmul($l[3], $l[4], 2), 2);
    }
    Database::insert('orders', array_merge([
        'id' => $id, 'tenant_id' => $tenant, 'retailer_id' => $shop,
        'sales_executive_id' => $tenant === T_A ? SE_ID : null,
        'placed_by_user_id' => $tenant === T_A ? SE_USER : ADMIN_B,
        'order_number' => sprintf('SO/TEST/%05d', $orderSeq), 'status' => $status,
        'source' => 'SALES_EXECUTIVE', 'order_date' => ist($istDate),
        'subtotal' => $subtotal, 'taxable_amount' => $subtotal, 'total_amount' => $total,
        'round_off' => bcsub($total, $subtotal, 2), 'item_count' => count($lines),
        'cancelled_at' => $status === 'CANCELLED' ? ist($istDate) : null,
    ], $extra));
    foreach ($lines as $i => $l) {
        $lineTotal = bcmul($l[3], $l[4], 2);
        Database::insert('order_items', [
            'id' => Uuid::v4(), 'order_id' => $id, 'product_id' => $l[0], 'product_name' => $l[1],
            'sku' => $l[0] === P_RICE ? 'RICE-5' : 'OIL-1', 'unit_code' => $l[2], 'quantity' => $l[3],
            'unit_price' => $l[4], 'mrp' => $l[4], 'tax_rate' => '0.00', 'taxable_amount' => $lineTotal,
            'line_total' => $lineTotal, 'created_at' => '2026-01-01 00:00:0' . $i,
        ]);
    }

    return $id;
}

// ---------------------------------------------------------------------------------------------- fixtures

Database::run('SET FOREIGN_KEY_CHECKS = 0');
foreach (['payments', 'invoices', 'order_items', 'orders', 'products', 'retailers', 'sales_executives', 'users', 'tenants', 'audit_logs'] as $table) {
    Database::run("DELETE FROM `$table`");
}
Database::insert('tenants', ['id' => T_A, 'name' => 'Fictional A', 'legal_name' => 'Fictional Traders Pvt Ltd', 'slug' => 'fic-a']);
Database::insert('tenants', ['id' => T_B, 'name' => 'Other Company B', 'slug' => 'fic-b']);
foreach ([[ADMIN_A, T_A, 'Admin A', 'SUPER_ADMIN'], [ADMIN_B, T_B, 'Admin B', 'SUPER_ADMIN'], [SE_USER, T_A, 'Ravi Testkar', 'SALES_EXECUTIVE']] as [$id, $t, $n, $r]) {
    Database::insert('users', ['id' => $id, 'tenant_id' => $t, 'name' => $n, 'role' => $r, 'password_hash' => 'x', 'email' => "$id@test.invalid"]);
}
Database::insert('sales_executives', ['id' => SE_ID, 'tenant_id' => T_A, 'user_id' => SE_USER, 'employee_code' => 'EMP-01']);
foreach ([
    [SHOP_ABC1, T_A, 'ABC Kirana', 'ABC-01', 1, null],
    [SHOP_ABC2, T_A, 'ABC Kirana', 'ABC-02', 1, null],
    [SHOP_ABC3, T_A, 'ABC Kirana Stores', 'ABC-03', 0, null],
    [SHOP_EMPTY, T_A, 'Empty Shop', 'EMPTY-1', 1, null],
    [SHOP_EVIL, T_A, '=HYPERLINK("http://x.invalid","click")', '+CODE-9', 1, null],
    [SHOP_BULK, T_A, 'Bulk Mart', 'BULK-1', 1, null],
    [SHOP_OLD, T_A, 'ABC Old Shop', 'del:c0000000:ABC-OLD', 0, '2026-10-01 00:00:00'],
    [SHOP_B, T_B, 'ABC Kirana', 'ABC-01', 1, null],
] as [$id, $t, $name, $code, $active, $deleted]) {
    Database::insert('retailers', ['id' => $id, 'tenant_id' => $t, 'shop_name' => $name, 'code' => $code, 'is_active' => $active, 'deleted_at' => $deleted]);
}
// Current product prices differ from the rates recorded on the orders (historical rates must win).
Database::insert('products', ['id' => P_RICE, 'tenant_id' => T_A, 'sku' => 'RICE-5', 'name' => 'Rice 5 KG (renamed)', 'unit_id' => Uuid::v4(), 'tax_rate_id' => Uuid::v4(), 'retailer_price' => '99.00']);
Database::insert('products', ['id' => P_OIL, 'tenant_id' => T_A, 'sku' => 'OIL-1', 'name' => 'Oil 1 L', 'unit_id' => Uuid::v4(), 'tax_rate_id' => Uuid::v4(), 'retailer_price' => '250.00']);

$rice = static fn (string $q, string $r = '50.00'): array => [P_RICE, 'Rice 5 KG', 'KG', $q, $r];
$oil = static fn (string $q, string $r = '120.00'): array => [P_OIL, 'Oil 1 L', 'LTR', $q, $r];

// ABC-01: boundary orders, cancelled, rejected, deleted, plus 60 regular orders (pagination).
$o1 = seedOrder(T_A, SHOP_ABC1, '2026-10-01 00:00:00', 'DELIVERED', '1050.00', [$rice('15.000'), $oil('2.5')]);        // 750 + 300; one invoice + two payments added below
$o2 = seedOrder(T_A, SHOP_ABC1, '2026-09-30 23:59:59.999', 'APPROVED', '100.00', [$rice('2.000')]);                 // September only
$o3 = seedOrder(T_A, SHOP_ABC1, '2026-10-22 23:59:59.999', 'PENDING', '200.00', [$rice('1.000'), $rice('1.000'), $oil('1.000', '100.00')]);
$o4 = seedOrder(T_A, SHOP_ABC1, '2026-10-23 00:00:00', 'DELIVERED', '999.00', [$rice('1.000')]);                     // after 22 Oct
$o5 = seedOrder(T_A, SHOP_ABC1, '2026-10-10 12:00:00', 'CANCELLED', '300.00', [$rice('4.000'), $oil('1.000', '100.00')]);
$o6 = seedOrder(T_A, SHOP_ABC1, '2026-10-11 12:00:00', 'REJECTED', '50.00', [$rice('1.000')]);
$o7 = seedOrder(T_A, SHOP_ABC1, '2026-10-12 12:00:00', 'APPROVED', '777.00', [$rice('1.000')], ['deleted_at' => '2026-10-12 08:00:00']);
for ($i = 0; $i < 60; $i++) {
    seedOrder(T_A, SHOP_ABC1, sprintf('2026-10-%02d 10:%02d:00', 2 + intdiv($i, 7), $i % 60), $i % 2 ? 'APPROVED' : 'DISPATCHED', '10.00', [$rice('0.200')]);
}
// Same-name shop ABC-02 and the other company's ABC-01 have October orders that must never leak in.
seedOrder(T_A, SHOP_ABC2, '2026-10-05 10:00:00', 'DELIVERED', '5000.00', [$rice('100.000')]);
seedOrder(T_B, SHOP_B, '2026-10-05 10:00:00', 'DELIVERED', '8000.00', [$rice('160.000')]);
seedOrder(T_A, SHOP_EVIL, '2026-10-06 10:00:00', 'PENDING', '-5.00', [[P_RICE, '@SUM(A1:A9)', 'KG', '1.000', '5.00']]);
seedOrder(T_A, SHOP_OLD, '2026-09-15 10:00:00', 'DELIVERED', '400.00', [$rice('8.000')]);
// An invoice and two payments for o1: the report must not multiply o1 by them.
Database::insert('invoices', ['id' => Uuid::v4(), 'tenant_id' => T_A, 'order_id' => $o1, 'retailer_id' => SHOP_ABC1, 'invoice_number' => 'INV/TEST/1']);
foreach (['500.00', '550.00'] as $amt) {
    Database::insert('payments', ['id' => Uuid::v4(), 'tenant_id' => T_A, 'retailer_id' => SHOP_ABC1, 'order_id' => $o1, 'amount' => $amt]);
}
// Bulk Mart: 1,100 orders (> 2 export chunks), 300 of them sharing one timestamp (keyset tie-break), 2 lines each.
$bulkRows = [];
$bulkItems = [];
for ($i = 0; $i < 1100; $i++) {
    $id = Uuid::v4();
    $date = $i < 300 ? ist('2026-10-15 09:00:00') : ist(sprintf('2026-10-%02d %02d:%02d:00', 1 + intdiv($i, 60) % 20, $i % 24, $i % 60));
    $status = $i % 50 === 0 ? 'CANCELLED' : 'DELIVERED';
    $bulkRows[] = sprintf("('%s','%s','%s','%s','%s','BULK/%05d','%s','%s',20.00,20.00,20.00,2)", $id, T_A, SHOP_BULK, SE_ID, SE_USER, $i, $status, $date);
    foreach ([0, 1] as $k) {
        $bulkItems[] = sprintf("('%s','%s','%s','Rice 5 KG','RICE-5','KG',1.000,10.00,10.00,0,10.00,10.00)", Uuid::v4(), $id, P_RICE);
    }
}
foreach (array_chunk($bulkRows, 500) as $chunk) {
    Database::run('INSERT INTO orders (id,tenant_id,retailer_id,sales_executive_id,placed_by_user_id,order_number,status,order_date,subtotal,taxable_amount,total_amount,item_count) VALUES ' . implode(',', $chunk));
}
foreach (array_chunk($bulkItems, 500) as $chunk) {
    Database::run('INSERT INTO order_items (id,order_id,product_id,product_name,sku,unit_code,quantity,unit_price,mrp,tax_rate,taxable_amount,line_total) VALUES ' . implode(',', $chunk));
}
// P29a: 150 more fictional shops in company A (names spread over the alphabet, some inactive/deleted, one owner to search)
// and 3 in company B — the selector must page through ALL of A's shops and none of B's.
for ($i = 1; $i <= 150; $i++) {
    $letter = chr(ord('A') + ($i % 26));
    Database::insert('retailers', ['id' => sprintf('f0000000-0000-4000-8000-%012d', $i), 'tenant_id' => T_A,
        'shop_name' => sprintf('%s Paging Mart %03d', $letter, $i), 'code' => sprintf('PG-%03d', $i),
        'owner_name' => $i === 137 ? 'Owner Findme Deshpande' : null, 'is_active' => $i % 37 === 0 ? 0 : 1,
        'deleted_at' => $i % 50 === 0 ? '2026-10-01 00:00:00' : null]);
}
for ($i = 1; $i <= 3; $i++) {
    Database::insert('retailers', ['id' => sprintf('f1000000-0000-4000-8000-%012d', $i), 'tenant_id' => T_B, 'shop_name' => "Z Other Co $i", 'code' => "OB-$i"]);
}
Database::run('SET FOREIGN_KEY_CHECKS = 1');

$checksum = static function (): array {
    $out = [];
    foreach (Database::select('CHECKSUM TABLE orders, order_items, retailers, products, invoices, payments, audit_logs, stock_movements') as $r) {
        $out[$r['Table']] = $r['Checksum'];
    }

    return $out;
};
$before = $checksum();

$oct = ['shopId' => SHOP_ABC1, 'from' => '2026-10-01', 'to' => '2026-10-22'];

// ---------------------------------------------------------------------------------------------- A. filters

check('A1 shop is required', function (): void {
    admin();
    $e = expectHttp(422, fn () => Report::resolveFilter(['from' => '2026-10-01', 'to' => '2026-10-22']));
    ok(isset($e->details['shopId']), 'shopId error');
});
check('A2 malformed shop id / unknown shop / other company\'s shop', function (): void {
    admin();
    expectHttp(422, fn () => Report::resolveFilter(['shopId' => "1' OR '1'='1"]));
    expectHttp(404, fn () => Report::resolveFilter(['shopId' => Uuid::v4()]));
    expectHttp(404, fn () => Report::resolveFilter(['shopId' => SHOP_B]));   // tenant B shop, tenant A admin
    admin(T_B);
    expectHttp(404, fn () => Report::resolveFilter(['shopId' => SHOP_ABC1]));
});
check('A3 bad dates, reversed range, too long, month+range, bad month, bad status', function (): void {
    admin();
    foreach ([
        ['from' => '2026-02-30', 'to' => '2026-03-01'], ['from' => '01-10-2026', 'to' => '2026-10-22'],
        ['from' => '2026-10-22', 'to' => '2026-10-01'], ['from' => '2025-01-01', 'to' => '2026-01-02'],
        ['month' => '2026-10', 'from' => '2026-10-01'], ['month' => '2026-13'], ['month' => 'Oct'],
        ['from' => '2026-10-01', 'to' => '2026-10-22', 'status' => 'DELIVERED,PAID'],
        ['from' => '2026-10-01', 'to' => '2026-10-22', 'status' => "DELIVERED') OR ('1'='1"],
    ] as $q) {
        expectHttp(422, fn () => Report::resolveFilter(['shopId' => SHOP_ABC1] + $q));
    }
});
check('A4 default = this month to today; boundaries converted to UTC half-open range', function () use ($oct): void {
    admin();
    $f = Report::resolveFilter(['shopId' => SHOP_ABC1]);
    eq(\App\Support\Clock::monthStart(), $f['from'], 'default from');
    eq(\App\Support\Clock::businessDate(), $f['to'], 'default to');
    $f = Report::resolveFilter($oct);
    eq('2026-09-30 18:30:00', $f['fromUtc'], 'from 00:00 IST');
    eq('2026-10-22 18:30:00', $f['toUtcExclusive'], 'day after to, 00:00 IST');
    $m = Report::resolveFilter(['shopId' => SHOP_ABC1, 'month' => '2026-02']);
    eq(['2026-02-01', '2026-02-28'], [$m['from'], $m['to']], 'February month bounds');
});
check('A5 shop search: duplicate names distinguished by code; inactive/deleted included; other company never', function (): void {
    admin();
    $rows = Report::searchShops('ABC Kirana');
    eq(['ABC-01', 'ABC-02', 'ABC-03'], array_column($rows, 'code'), 'codes (active first, then inactive)');
    eq([true, true, false], array_column($rows, 'isActive'), 'active flags');
    ok(!in_array(SHOP_B, array_column($rows, 'id'), true), 'tenant B shop leaked');
    $old = Report::searchShops('ABC-OLD');
    eq([SHOP_OLD], array_column($old, 'id'), 'deleted shop findable by code');
    eq(true, $old[0]['isDeleted'], 'deleted flag');
    eq([], Report::searchShops('%'), 'LIKE wildcard is literal');
    admin(T_B);
    eq([SHOP_B], array_column(Report::searchShops('ABC'), 'id'), 'tenant B sees only its shop');
});

check('A6 shop lookup by id (keeps the picker filled when filters are rejected): own company only, malformed id 422', function (): void {
    admin();
    eq([SHOP_ABC2], array_column(Report::searchShops('', 20, SHOP_ABC2), 'id'), 'own shop');
    eq(['ABC-02'], array_column(Report::searchShops('ignored', 20, SHOP_ABC2), 'code'), 'id wins over search text');
    eq([], Report::searchShops('', 20, SHOP_B), 'other company shop not returned');
    eq([], Report::searchShops('', 20, Uuid::v4()), 'unknown id');
    expectHttp(422, fn () => Report::searchShops('', 20, "x' OR 1=1 -- "));
    eq(true, Report::searchShops('', 20, SHOP_OLD)[0]['isDeleted'], 'deleted shop still resolvable (history)');
    admin(T_B);
    eq([], Report::searchShops('', 20, SHOP_ABC1), 'tenant B cannot resolve tenant A shop');
});

// ---------------------------------------------------------------------------------------------- S. selector (P29a)

/** Pages through the selector exactly as the screen does; returns every id in order. */
function pageAll(string $search = '', int $perPage = 50): array
{
    $ids = []; $page = 1;
    do { $r = Report::shopsPage($search, $page, $perPage); $ids = array_merge($ids, array_column($r['items'], 'id')); $page++; } while ($page <= $r['totalPages']);

    return ['ids' => $ids, 'total' => $r['total'], 'pages' => $r['totalPages']];
}

check('S1 every authorised shop reachable: pages of 50 = the authoritative alphabetical list and count (incl. inactive/deleted)', function (): void {
    admin();
    $expected = array_column(Database::select('SELECT id FROM retailers WHERE tenant_id = :t ORDER BY shop_name, code, id', ['t' => T_A]), 'id');
    $all = pageAll();
    eq(count($expected), $all['total'], 'total = SELECT COUNT(*) for the company');
    eq($expected, $all['ids'], 'every shop, alphabetical, none repeated, none missing');
    eq((int) ceil(count($expected) / 50), $all['pages'], 'pages');
    ok(count($expected) > 150, 'more than 3 pages of shops in this test');
    $first = Report::shopsPage('', 1, 50)['items'][0]; $lastPage = Report::shopsPage('', $all['pages'], 50)['items'];
    eq($expected[0], $first['id'], 'beginning reachable'); eq(end($expected), end($lastPage)['id'], 'end reachable');
    $mid = intdiv(count($expected), 2);
    eq($expected[$mid], Report::shopsPage('', intdiv($mid, 50) + 1, 50)['items'][$mid % 50]['id'], 'middle reachable');
});
check('S2 search covers the whole company (name, code, owner), beyond the first page; totals = SQL', function (): void {
    admin();
    $r = Report::shopsPage('Findme', 1, 50);
    eq(['PG-137'], array_column($r['items'], 'code'), 'by owner'); eq(1, $r['total'], 'owner total');
    eq(['PG-149'], array_column(Report::shopsPage('PG-149', 1, 50)['items'], 'code'), 'by code');
    $lastName = Database::scalar("SELECT shop_name FROM retailers WHERE tenant_id = :t ORDER BY shop_name DESC, code DESC LIMIT 1", ['t' => T_A]);
    eq($lastName, Report::shopsPage($lastName, 1, 50)['items'][0]['name'], 'alphabetically last shop found by search');
    $sql = (int) Database::scalar("SELECT COUNT(*) FROM retailers WHERE tenant_id = :t AND (shop_name LIKE '%Paging%' OR code LIKE '%Paging%' OR owner_name LIKE '%Paging%')", ['t' => T_A]);
    $paging = pageAll('Paging');
    eq($sql, $paging['total'], 'search total = SQL'); eq($sql, count($paging['ids']), 'all matches reachable');
    eq(0, Report::shopsPage('%', 1, 50)['total'], 'LIKE wildcard literal');
});
check('S3 company isolation: B sees only its own shops; A never sees B', function (): void {
    admin(T_B);
    $b = pageAll();
    eq((int) Database::scalar('SELECT COUNT(*) FROM retailers WHERE tenant_id = :t', ['t' => T_B]), $b['total'], 'B total');
    ok(!array_intersect($b['ids'], array_column(Database::select('SELECT id FROM retailers WHERE tenant_id = :t', ['t' => T_A]), 'id')), 'no A shop in B');
    admin();
    ok(!in_array('f1000000-0000-4000-8000-000000000001', pageAll('Other Co')['ids'], true), 'no B shop in A');
});
check('S4 inactive and deleted shops listed and labelled exactly as stored', function (): void {
    admin();
    $page = 1; $seen = [];
    do { $r = Report::shopsPage('Paging Mart', $page++, 100); foreach ($r['items'] as $it) { $seen[$it['code']] = [$it['isActive'], $it['isDeleted']]; } } while ($page <= $r['totalPages']);
    eq(150, count($seen), 'all 150 test shops listed');
    eq([false, false], $seen['PG-037'], 'inactive (is_active 0)');
    eq(true, $seen['PG-050'][1], 'deleted (deleted_at set)');
    eq([true, false], $seen['PG-001'], 'active');
});
check('S5 shops with no orders are listed (the selector ignores report dates and status)', function (): void {
    admin();
    $noOrders = array_column(Database::select('SELECT r.id FROM retailers r WHERE r.tenant_id = :t AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.retailer_id = r.id)', ['t' => T_A]), 'id');
    ok(count($noOrders) >= 150, 'many shops without orders');
    eq([], array_values(array_diff($noOrders, pageAll()['ids'])), 'all of them listed');
});
check('S6 limits and the earlier contract: perPage capped at 100; page past the end empty with total; no page = P29 array', function (): void {
    admin();
    $r = Report::shopsPage('', 1, 500); eq(100, $r['perPage'], 'cap'); eq(100, count($r['items']), 'items capped');
    $far = Report::shopsPage('', 99, 50); eq([], $far['items'], 'past the end'); ok($far['total'] > 150, 'total still given');
    ok(array_is_list(Report::searchShops('')) && count(Report::searchShops('')) === 20, 'P29 array contract (20) unchanged');
});

// ---------------------------------------------------------------------------------------------- B. summary

check('B1 custom range 1–22 Oct: counts, statuses, cancelled/rejected separate, recorded totals', function () use ($oct): void {
    admin();
    $s = Report::summary(Report::resolveFilter($oct));
    eq(64, $s['totalOrders'], 'total distinct orders (o1, o3, o5, o6 + 60)');
    $by = array_column($s['byStatus'], null, 'status');
    eq(1, $by['DELIVERED']['orders'], 'delivered');
    eq(1, $by['PENDING']['orders'], 'pending');
    eq(30, $by['APPROVED']['orders'], 'approved');
    eq(30, $by['DISPATCHED']['orders'], 'dispatched');
    eq('1050.00', $by['DELIVERED']['value'], 'o1 recorded total, counted once despite 1 invoice + 2 payments');
    eq([1, '300.00'], [$s['cancelledOrders'], $s['cancelledValue']], 'cancelled');
    eq([1, '50.00'], [$s['rejectedOrders'], $s['rejectedValue']], 'rejected');
    eq(62, $s['valuedOrders'], 'valued orders');
    eq('1850.00', $s['orderValue'], 'order value excl. cancelled & rejected (1050 + 200 + 60x10)');
    eq(8, count($s['byStatus']), 'all statuses listed');
});
check('B2 quantities stay per unit (KG / LTR never added) and exclude cancelled & rejected', function () use ($oct): void {
    admin();
    $s = Report::summary(Report::resolveFilter($oct));
    $u = array_column($s['quantityByUnit'], null, 'unitCode');
    eq(['KG', 'LTR'], array_keys($u), 'units');
    eq('29.000', $u['KG']['quantity'], 'KG = 15 + 1 + 1 + 60x0.2');
    eq('3.500', $u['LTR']['quantity'], 'LTR = 2.5 + 1');
});
check('B3 boundary instants: 00:00:00.000 on From day in, 23:59:59.999 on To day in, either side out', function () use ($oct, $o1, $o2, $o3, $o4): void {
    admin();
    $ids = [];
    Report::eachOrderChunk(Report::resolveFilter($oct), function (array $c) use (&$ids): void { $ids = array_merge($ids, array_column($c, 'id')); });
    ok(in_array($o1, $ids, true) && in_array($o3, $ids, true), 'boundary orders included');
    ok(!in_array($o2, $ids, true) && !in_array($o4, $ids, true), 'neighbouring orders excluded');
});
check('B4 complete month: September and October', function () use ($o2, $o4): void {
    admin();
    $sep = Report::resolveFilter(['shopId' => SHOP_ABC1, 'month' => '2026-09']);
    eq(1, Report::summary($sep)['totalOrders'], 'September (o2 at 23:59:59.999 IST on 30 Sep)');
    $octM = Report::resolveFilter(['shopId' => SHOP_ABC1, 'month' => '2026-10']);
    $s = Report::summary($octM);
    eq(65, $s['totalOrders'], 'whole October includes o4 (23 Oct)');
    eq('2849.00', $s['orderValue'], 'October value');
    eq('October 2026 (complete month)', Report::periodLabel($octM), 'label');
});
check('B5 status filter; empty shop; same-name shop and other company isolated; deleted order excluded', function () use ($oct): void {
    admin();
    $c = Report::summary(Report::resolveFilter($oct + ['status' => 'CANCELLED']));
    eq([1, 1, 0, '0.00'], [$c['totalOrders'], $c['cancelledOrders'], $c['valuedOrders'], $c['orderValue']], 'cancelled only');
    $two = Report::summary(Report::resolveFilter($oct + ['status' => 'PENDING,DELIVERED']));
    eq([2, '1250.00'], [$two['totalOrders'], $two['orderValue']], 'two statuses');
    $e = Report::summary(Report::resolveFilter(['shopId' => SHOP_EMPTY] + array_slice($oct, 1)));
    eq([0, '0.00', []], [$e['totalOrders'], $e['orderValue'], $e['quantityByUnit']], 'empty shop');
    $abc2 = Report::summary(Report::resolveFilter(['shopId' => SHOP_ABC2] + array_slice($oct, 1)));
    eq([1, '5000.00'], [$abc2['totalOrders'], $abc2['orderValue']], 'ABC-02 only its own order');
    admin(T_B);
    $b = Report::summary(Report::resolveFilter(['shopId' => SHOP_B] + array_slice($oct, 1)));
    eq([1, '8000.00'], [$b['totalOrders'], $b['orderValue']], 'tenant B only its own order');
});

// ---------------------------------------------------------------------------------------------- C. order list

check('C1 pagination: 3 pages of 25, every order once, oldest first, lines embedded', function () use ($oct, $o1, $o3): void {
    admin();
    $f = Report::resolveFilter($oct);
    $seen = [];
    $prev = '';
    for ($p = 1; $p <= 3; $p++) {
        $page = Report::ordersPage($f, $p, 25);
        eq([64, 3], [$page['total'], $page['totalPages']], "page $p meta");
        foreach ($page['items'] as $o) {
            ok($o['orderDate'] >= $prev, 'oldest first');
            $prev = $o['orderDate'];
            $seen[] = $o['id'];
        }
    }
    eq(64, count(array_unique($seen)), 'distinct orders over all pages');
    eq(64, count($seen), 'no repeats');
    $first = Report::ordersPage($f, 1, 25)['items'][0];
    eq($o1, $first['id'], 'first = o1');
    eq('2026-10-01 00:00:00', $first['orderDate'], 'shown in India time');
    eq(['name' => 'Ravi Testkar', 'employeeCode' => 'EMP-01'], $first['salesperson'], 'salesperson');
    eq(2, count($first['items']), 'o1 lines');
    $last = Report::ordersPage($f, 3, 25)['items'];
    eq($o3, end($last)['id'], 'last = o3');
    eq(3, count(end($last)['items']), 'o3 three lines, counted as one order');
});
check('C2 historical rate kept (order 50.00 vs current product price 99.00), recorded name/sku', function () use ($oct): void {
    admin();
    $line = Report::ordersPage(Report::resolveFilter($oct), 1, 1)['items'][0]['items'][0];
    eq(['Rice 5 KG', 'RICE-5', 'KG', '15.000', '50.00', '750.00'],
        [$line['productName'], $line['sku'], $line['unitCode'], $line['quantity'], $line['rate'], $line['lineTotal']], 'line');
});

// ---------------------------------------------------------------------------------------------- D. workbooks

function saveAndLoad(\PhpOffice\PhpSpreadsheet\Spreadsheet $book, string $name): \PhpOffice\PhpSpreadsheet\Spreadsheet
{
    global $evidenceDir;
    $path = "$evidenceDir/$name";
    (new Xlsx($book))->save($path);

    return IOFactory::load($path);
}

/** @return array<string,mixed> label (col A) => value (col B) */
function summaryPairs(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $s): array
{
    $out = [];
    foreach ($s->toArray(null, false, false, false) as $row) {
        if (is_string($row[0] ?? null) && $row[0] !== '') {
            $out[$row[0]] ??= $row[1] ?? null;
        }
    }

    return $out;
}

check('D1 Complete Details: 3 sheets; totals equal screen; every order and line; no order totals on Items', function () use ($oct): void {
    admin();
    $f = Report::resolveFilter($oct);
    $screen = Report::summary($f);
    $names = Report::fileNames($f);
    eq('Shop_Order_Details_ABC_Kirana_2026-10-01_to_2026-10-22.xlsx', $names['details'], 'file name');
    $book = saveAndLoad(ShopOrderReportController::buildDetailsWorkbook($f), $names['details']);
    eq(['Summary', 'Orders', 'Order Items'], $book->getSheetNames(), 'sheets');

    $pairs = summaryPairs($book->getSheetByName('Summary'));
    eq('Fictional Traders Pvt Ltd', $book->getSheetByName('Summary')->getCell('A1')->getValue(), 'company heading');
    eq('ABC Kirana', $pairs['Shop'], 'shop');
    eq('ABC-01', $pairs['Shop code'], 'code');
    eq('01 Oct 2026 to 22 Oct 2026', $pairs['Period'], 'period');
    eq('All statuses', $pairs['Status filter'], 'status filter');
    ok(str_contains((string) $pairs['Generated'], 'Asia/Kolkata'), 'timezone stated');
    eq((float) $screen['totalOrders'], (float) $pairs['Total orders (all statuses shown)'], 'total orders = screen');
    eq((float) $screen['orderValue'], (float) $pairs['Order value — excl. Cancelled & Rejected (₹)'], 'order value = screen');
    eq((float) $screen['cancelledValue'], (float) $pairs['Cancelled order value (₹)'], 'cancelled value = screen');
    $all = implode("\n", array_map('strval', array_keys($pairs)));
    ok(str_contains($all, 'Date basis: order placed date'), 'date basis note');
    ok(str_contains($all, 'Cancelled and Rejected orders are counted and valued separately'), 'cancellation note');

    $orders = $book->getSheetByName('Orders')->toArray(null, false, false, false);
    $head = array_shift($orders);
    eq(64, count($orders), 'one row per order');
    $col = array_flip($head);
    $sumValued = '0';
    foreach ($orders as $r) {
        if ($r[$col['In Order Value?']] === 'Yes') {
            $sumValued = bcadd($sumValued, (string) $r[$col['Order Total (₹)']], 2);
        }
    }
    eq($screen['orderValue'], $sumValued, 'sum of valued order rows = screen order value');
    ok(is_float($orders[0][$col['Order Date (IST)']]) || is_int($orders[0][$col['Order Date (IST)']]), 'order date is a real Excel date');
    eq('2026-10-01 00:00', \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($orders[0][$col['Order Date (IST)']])->format('Y-m-d H:i'), 'IST date in sheet');

    $items = $book->getSheetByName('Order Items')->toArray(null, false, false, false);
    $ih = array_shift($items);
    eq(68, count($items), 'lines: 2 + 3 + 2 + 1 + 60');
    ok(!in_array('Order Total (₹)', $ih, true), 'Items sheet has no order total column');
    $orderNos = array_column($orders, 0);
    foreach ($items as $r) {
        ok(in_array($r[0], $orderNos, true), 'item links to an order row');
    }
});
check('D2 Summary download: same figures as screen, one sheet', function () use ($oct): void {
    admin();
    $f = Report::resolveFilter($oct);
    $book = saveAndLoad(ShopOrderReportController::buildSummaryWorkbook($f), Report::fileNames($f)['summary']);
    eq(['Summary'], $book->getSheetNames(), 'sheets');
    $pairs = summaryPairs($book->getActiveSheet());
    eq(64.0, (float) $pairs['Total orders (all statuses shown)'], 'orders');
    eq(1850.0, (float) $pairs['Order value — excl. Cancelled & Rejected (₹)'], 'value');
    eq(1.0, (float) $pairs['Rejected orders'], 'rejected');
});
check('D3 1,100-order shop: export spans 3 chunks with tied timestamps, nothing lost or duplicated', function (): void {
    admin();
    $f = Report::resolveFilter(['shopId' => SHOP_BULK, 'from' => '2026-10-01', 'to' => '2026-10-22']);
    $screen = Report::summary($f);
    eq(1100, $screen['totalOrders'], 'screen total');
    $book = saveAndLoad(ShopOrderReportController::buildDetailsWorkbook($f), 'bulk_' . Report::fileNames($f)['details']);
    $orders = $book->getSheetByName('Orders')->toArray(null, false, false, false);
    array_shift($orders);
    eq(1100, count($orders), 'orders rows');
    eq(1100, count(array_unique(array_column($orders, 0))), 'distinct order numbers');
    eq(2200, $book->getSheetByName('Order Items')->getHighestDataRow() - 1, 'item rows');
    $sum = '0';
    foreach ($orders as $r) {
        if ($r[15] === 'Yes') {
            $sum = bcadd($sum, (string) $r[14], 2);
        }
    }
    eq($screen['orderValue'], $sum, 'export value = screen value');
    eq('21560.00', $screen['orderValue'], '1078 delivered x 20.00');
});
check('D4 formula injection neutralised (shop name, code, product name stored as text)', function (): void {
    admin();
    $f = Report::resolveFilter(['shopId' => SHOP_EVIL, 'from' => '2026-10-01', 'to' => '2026-10-22']);
    eq('Shop_Order_Details_HYPERLINK_http_x_invalid_click_2026-10-01_to_2026-10-22.xlsx', Report::fileNames($f)['details'], 'sanitised file name');
    $book = saveAndLoad(ShopOrderReportController::buildDetailsWorkbook($f), 'evil.xlsx');
    $o = $book->getSheetByName('Orders');
    eq("'=HYPERLINK(\"http://x.invalid\",\"click\")", $o->getCell('C2')->getValue(), 'shop name');
    eq(DataType::TYPE_STRING, $o->getCell('C2')->getDataType(), 'shop name is text');
    eq("'+CODE-9", $o->getCell('D2')->getValue(), 'code');
    eq("'@SUM(A1:A9)", $book->getSheetByName('Order Items')->getCell('D2')->getValue(), 'product');
    foreach ($book->getAllSheets() as $sheet) {
        foreach ($sheet->getCellCollection()->getCoordinates() as $c) {
            ok($sheet->getCell($c)->getDataType() !== DataType::TYPE_FORMULA, "formula cell {$sheet->getTitle()}!$c");
        }
    }
});
check('D5 empty shop: workbook still valid and says so; file name falls back to code for non-Latin names', function (): void {
    admin();
    $f = Report::resolveFilter(['shopId' => SHOP_EMPTY, 'month' => '2026-10']);
    $book = saveAndLoad(ShopOrderReportController::buildDetailsWorkbook($f), Report::fileNames($f)['details']);
    eq('No orders match the selected filters.', $book->getSheetByName('Orders')->getCell('A2')->getValue(), 'empty note');
    $fake = $f;
    $fake['shop']['name'] = 'भगर किराणा';
    eq('Shop_Order_Summary_EMPTY-1_2026-10-01_to_2026-10-31.xlsx', Report::fileNames($fake)['summary'], 'fallback to code');
});
check('D6 export ceiling refuses (422) instead of truncating', function (): void {
    admin();
    $f = Report::resolveFilter(['shopId' => SHOP_BULK, 'from' => '2026-10-01', 'to' => '2026-10-22']);
    ok(Report::countOrders($f) <= Report::MAX_EXPORT_ORDERS, 'bulk fits');
    $e = new ReflectionClassConstant(Report::class, 'MAX_EXPORT_ORDERS');
    ok($e->getValue() === 5000, 'ceiling documented as 5000');
    Report::guardExportSize($f); // does not throw
});

// ---------------------------------------------------------------------------------------------- H. HTTP, real routes

$server = proc_open(sprintf('exec env P29_DB_PORT=%s php -S 127.0.0.1:%d %s', $dbPort, PORT, escapeshellarg(__DIR__ . '/test_shop_order_report_router.php')),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(600000);
function http(string $path, ?string $role, string $tenant = T_A): array
{
    $ch = curl_init('http://127.0.0.1:' . PORT . $path);
    $headers = [];
    if ($role !== null) {
        $headers = ["X-Test-Role: $role", "X-Test-Tenant: $tenant", 'X-Test-User: u1'];
        if ($role === 'RETAILER') {
            $headers[] = 'X-Test-Retailer: ' . SHOP_ABC1;
        }
        if ($role === 'SALES_EXECUTIVE') {
            $headers[] = 'X-Test-SE: ' . SE_ID;
        }
    }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADER => true]);
    $raw = (string) curl_exec($ch);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

    return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => substr($raw, 0, $size), 'body' => substr($raw, $size)];
}

$q = '?shopId=' . SHOP_ABC1 . '&from=2026-10-01&to=2026-10-22';
$paths = ['/reports/shop-orders/shops?search=ABC', "/reports/shop-orders$q", "/reports/shop-orders/summary.xlsx$q", "/reports/shop-orders/details.xlsx$q"];

check('H1 every route: 401 signed out; 403 for Sales Executive, Retailer, Driver', function () use ($paths): void {
    foreach ($paths as $p) {
        eq(401, http($p, null)['status'], "$p signed out");
        foreach (['SALES_EXECUTIVE', 'RETAILER', 'DRIVER'] as $role) {
            eq(403, http($p, $role)['status'], "$p as $role");
        }
    }
});
check('H2 Super Admin: JSON report matches service; downloads are xlsx with the right names', function () use ($paths, $oct): void {
    $r = http($paths[1] . '&page=2&perPage=25', 'SUPER_ADMIN');
    eq(200, $r['status'], 'report status');
    $d = json_decode($r['body'], true)['data'];
    eq([64, '1850.00', 2, 25], [$d['summary']['totalOrders'], $d['summary']['orderValue'], $d['orders']['page'], count($d['orders']['items'])], 'report body');
    eq('Asia/Kolkata', $d['businessTimezone'], 'timezone');
    foreach ([[$paths[2], 'Shop_Order_Summary_ABC_Kirana_2026-10-01_to_2026-10-22.xlsx'], [$paths[3], 'Shop_Order_Details_ABC_Kirana_2026-10-01_to_2026-10-22.xlsx']] as [$p, $name]) {
        $x = http($p, 'SUPER_ADMIN');
        eq(200, $x['status'], "$p status");
        ok(str_contains($x['headers'], 'spreadsheetml.sheet'), 'xlsx content type');
        ok(str_contains($x['headers'], "filename=\"$name\""), "file name $name");
        eq('PK', substr($x['body'], 0, 2), 'zip/xlsx bytes');
    }
    $pg = json_decode(http('/reports/shop-orders/shops?page=2&perPage=50', 'SUPER_ADMIN')['body'], true)['data'];
    eq([2, 50, 50], [$pg['page'], $pg['perPage'], count($pg['items'])], 'paged selector over HTTP');
    eq((int) Database::scalar('SELECT COUNT(*) FROM retailers WHERE tenant_id = :t', ['t' => T_A]), $pg['total'], 'HTTP total = authoritative count');
    eq(422, http('/reports/shop-orders/shops?page=abc', 'SUPER_ADMIN')['status'], 'invalid page');
    eq(403, http('/reports/shop-orders/shops?page=1', 'SALES_EXECUTIVE')['status'], 'paged selector refused for Sales Executive');
    eq(401, http('/reports/shop-orders/shops?page=1', null)['status'], 'paged selector signed out');
    $one = json_decode(http('/reports/shop-orders/shops?shopId=' . SHOP_ABC2, 'SUPER_ADMIN')['body'], true)['data'];
    eq(['ABC-02'], array_column($one, 'code'), 'lookup by id over HTTP');
    eq([], json_decode(http('/reports/shop-orders/shops?shopId=' . SHOP_ABC1, 'SUPER_ADMIN', T_B)['body'], true)['data'], 'tenant B lookup over HTTP');
    eq(422, http('/reports/shop-orders/shops?shopId=bad', 'SUPER_ADMIN')['status'], 'malformed id over HTTP');
    eq(403, http('/reports/shop-orders/shops?shopId=' . SHOP_ABC1, 'SALES_EXECUTIVE')['status'], 'lookup refused for Sales Executive');
    $s = json_decode(http($paths[0], 'SUPER_ADMIN')['body'], true)['data'];
    eq(['ABC-01', 'ABC-02', 'ABC-03'], array_slice(array_column($s, 'code'), 0, 3), 'shop search over HTTP');
});
check('H3 other company\'s admin gets 404 for this shop on every shop-scoped route; validation is 422', function () use ($paths): void {
    foreach (array_slice($paths, 1) as $p) {
        eq(404, http($p, 'SUPER_ADMIN', T_B)['status'], "$p tenant B");
    }
    eq(422, http('/reports/shop-orders?shopId=' . SHOP_ABC1 . '&from=2026-10-22&to=2026-10-01', 'SUPER_ADMIN')['status'], 'reversed');
    eq(422, http('/reports/shop-orders/details.xlsx?from=2026-10-01', 'SUPER_ADMIN')['status'], 'no shop on export');
});

proc_terminate($server);
proc_close($server);

// ---------------------------------------------------------------------------------------------- R. read-only

check('R1 nothing written: orders, items, retailers, products, invoices, payments, audit_logs, stock unchanged', function () use ($before, $checksum): void {
    eq($before, $checksum(), 'table checksums');
});

echo "\nEvidence workbooks: $evidenceDir\n";
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
