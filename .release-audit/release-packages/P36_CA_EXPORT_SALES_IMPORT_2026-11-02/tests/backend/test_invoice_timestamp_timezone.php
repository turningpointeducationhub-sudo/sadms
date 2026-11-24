<?php declare(strict_types=1);

/**
 * Invoice issue timestamp vs the MySQL session time zone (2026-10-05, local candidate).
 *
 * invoices.invoice_date is DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3). A DATETIME stores the wall-clock value it is
 * given, and CURRENT_TIMESTAMP is the SESSION's local time — the app never sets the session time zone, so before
 * the fix the stored value depended on the server's configuration (UTC on one server, IST on another), while
 * orders.dispatched_at in the same transaction was always true UTC from PHP (Clock::utc()).
 *
 * These checks run the REAL dispatch path (OrderService::create + transition, no explicit invoice timestamp
 * supplied by the test) under session time zones '+00:00' and '+05:30', with the MySQL clock also faked to the
 * seconds either side of midnight IST (SET timestamp), and then verify the stored timestamp, the snapshot business
 * date, the printed PDF date and the CA export date.
 *
 * Database: sadms_invoice_tz_test — production structure (copied --no-data from sadms_document_history_test,
 * which is built from prod_schema_structure_2026-09-21.sql + migrations), plus both 2026-10 migrations.
 *
 * Run: php test_invoice_timestamp_timezone.php
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_invoice_tz_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');
date_default_timezone_set('UTC'); // as public_html/index.php does

require __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/vendor/autoload.php';

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Domain\CaSalesExportService;
use App\Domain\DocumentBuilder;
use App\Domain\DocumentSellerSnapshot;
use App\Domain\InvoiceIssueSnapshot;
use App\Domain\OrderService;

Config::load('/nonexistent.env');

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
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n";
        $fail++;
    }
}
function same(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function ok(bool $c, string $m): void
{
    if (!$c) {
        throw new \RuntimeException($m);
    }
}

const T = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
const ADMIN = 'a0000000-0000-4000-8000-00000000000a';
const UNIT = 'd0000000-0000-4000-8000-00000000d001';
const TAX = 'd0000000-0000-4000-8000-00000000d002';
const PRODUCT = 'e0000000-0000-4000-8000-00000000e001';
const RETAILER = 'c0000000-0000-4000-8000-00000000c001';
const ADDRESS = 'c0000000-0000-4000-8000-00000000ad01';

foreach (['invoice_issue_snapshots', 'ca_export_batch_invoices', 'ca_export_batches', 'document_seller_snapshots', 'payments',
    'order_status_history', 'notifications', 'stock_movements', 'invoices', 'order_items', 'orders', 'products',
    'retailer_addresses', 'retailers', 'units', 'tax_rates', 'number_sequences', 'audit_logs', 'users', 'tenants'] as $t) {
    Database::run("DELETE FROM `$t`");
}
Database::insert('tenants', ['id' => T, 'name' => 'SAMPLE TZ Co.', 'slug' => 'tz-test', 'state_code' => '27', 'is_active' => 1]);
Database::insert('users', ['id' => ADMIN, 'tenant_id' => T, 'name' => 'Admin', 'role' => 'SUPER_ADMIN', 'password_hash' => 'x']);
Database::insert('units', ['id' => UNIT, 'tenant_id' => T, 'code' => 'PCS', 'name' => 'Pieces']);
Database::insert('tax_rates', ['id' => TAX, 'tenant_id' => T, 'name' => 'GST 18', 'rate' => '18.00']);
Database::insert('products', ['id' => PRODUCT, 'tenant_id' => T, 'sku' => 'TZ-1', 'name' => 'साखर (SAMPLE)', 'unit_id' => UNIT,
    'tax_rate_id' => TAX, 'mrp' => '118.00', 'distributor_price' => '100.00', 'retailer_price' => '100.00', 'is_tax_inclusive' => 0, 'stock_qty' => '100000.000']);
Database::insert('retailers', ['id' => RETAILER, 'tenant_id' => T, 'code' => 'R-TZ', 'shop_name' => 'SAMPLE TZ SHOP', 'gstin' => '27AAAAA1234A1ZO', 'is_active' => 1]);
Database::insert('retailer_addresses', ['id' => ADDRESS, 'retailer_id' => RETAILER, 'address_line1' => 'SAMPLE ROAD 1', 'city' => 'PUNE', 'state_code' => '27', 'pincode' => '411001', 'is_default' => 1]);
Auth::set(['id' => ADMIN, 'tenant_id' => T, 'role' => 'SUPER_ADMIN']);

/** IST date of a UTC wall-clock string, computed independently of the code under test. */
function istDate(string $utc): string
{
    return gmdate('Y-m-d', strtotime($utc . ' UTC') + 19800);
}

/**
 * Real dispatch with no invoice timestamp supplied by the test. $session is the MySQL session time zone;
 * $fakeUnix, when given, fixes the MySQL session clock (CURRENT_TIMESTAMP/NOW()) to that instant.
 *
 * @return array{invoice_id:string,invoice_date:string,dispatched_at:string,php_utc_before:string,php_utc_after:string}
 */
function dispatchUnder(string $session, ?int $fakeUnix = null): array
{
    $pdo = Database::connection();
    $pdo->exec("SET time_zone = '$session'");
    if ($fakeUnix !== null) {
        $pdo->exec('SET timestamp = ' . $fakeUnix);
    }
    try {
        $orderId = OrderService::create(RETAILER, [['productId' => PRODUCT, 'quantity' => '2']], null, null);
        $before = gmdate('Y-m-d H:i:s');
        foreach (['APPROVED', 'PACKED', 'DISPATCHED'] as $s) {
            OrderService::transition($orderId, $s, null);
        }
        $after = gmdate('Y-m-d H:i:s');
    } finally {
        $pdo->exec('SET timestamp = DEFAULT');
        $pdo->exec("SET time_zone = '+00:00'");
    }
    $row = Database::selectOne(
        'SELECT i.id AS invoice_id, i.invoice_date, o.dispatched_at FROM invoices i JOIN orders o ON o.id = i.order_id WHERE o.id = :o',
        ['o' => $orderId]);

    return $row + ['php_utc_before' => $before, 'php_utc_after' => $after];
}

function assertUtcIssue(array $r, string $ctx): void
{
    $issued = substr($r['invoice_date'], 0, 19);
    same(substr($r['dispatched_at'], 0, 19), $issued, "$ctx: invoice_date must equal dispatched_at (both true UTC)");
    ok($issued >= $r['php_utc_before'] && $issued <= $r['php_utc_after'],
        "$ctx: invoice_date $issued must be the real UTC instant of dispatch ({$r['php_utc_before']}..{$r['php_utc_after']})");
    $snap = InvoiceIssueSnapshot::find(T, $r['invoice_id']);
    same(istDate($issued), $snap['invoice_business_date'], "$ctx: snapshot business date = IST date of the UTC issue instant");
}

// ---- 1. Default path under each session time zone -----------------------------------------------------
check('1a. session +00:00: stored invoice_date is the true UTC dispatch instant; snapshot date is its IST date', function () {
    assertUtcIssue(dispatchUnder('+00:00'), '+00:00');
});
check('1b. session +05:30: stored invoice_date is STILL true UTC (not IST wall time); snapshot date is its IST date', function () {
    assertUtcIssue(dispatchUnder('+05:30'), '+05:30');
});

// ---- 2. Around midnight IST, MySQL session clock faked -------------------------------------------------------
// 2026-10-14 18:29:59 UTC = 23:59:59 IST (14 Oct); 18:30:00 UTC = 00:00:00 IST (15 Oct).
foreach (['+00:00', '+05:30'] as $session) {
    foreach (['23:59:59 IST' => 1792002599, '00:00:00 IST' => 1792002600] as $label => $unix) {
        check("2. session $session, MySQL clock at $label: issue time is not taken from the session clock or zone", function () use ($session, $unix) {
            assertUtcIssue(dispatchUnder($session, $unix), "$session");
        });
    }
}
check('2x. sanity: the fake clock really is 23:59:59 / 00:00:00 IST', function () {
    same(['2026-10-14 18:29:59', '2026-10-14 18:30:00'], [gmdate('Y-m-d H:i:s', 1792002599), gmdate('Y-m-d H:i:s', 1792002600)], 'instants');
});

// ---- 3. Business date, PDF date and export date at the IST boundaries --------------------------------------------
// The fixed issue path writes an explicit UTC value; these rows carry such values at the boundaries and go
// through the REAL capture, PDF builder and export under both session zones.
$boundary = ['BND-1' => ['2026-10-14 18:29:59', '2026-10-14'], 'BND-2' => ['2026-10-14 18:30:00', '2026-10-15'],
    'BND-3' => ['2026-10-14 23:59:59', '2026-10-15'], 'BND-4' => ['2026-10-15 00:00:00', '2026-10-15']];
foreach (['+00:00', '+05:30'] as $session) {
    check("3. session $session: snapshot, PDF and export dates agree at 23:59:59 / 00:00 / 05:29:59 / 05:30 IST", function () use ($session, $boundary) {
        $pdo = Database::connection();
        $pdo->exec("SET time_zone = '$session'");
        try {
            foreach ($boundary as $no => [$utc, $expected]) {
                $orderId = (string) Database::scalar('SELECT order_id FROM invoices ORDER BY invoice_date LIMIT 1');
                $o = Database::selectOne('SELECT * FROM orders WHERE id = :o', ['o' => $orderId]);
                $newOrder = \App\Support\Uuid::v4();
                Database::insert('orders', ['id' => $newOrder, 'tenant_id' => T, 'retailer_id' => RETAILER, 'placed_by_user_id' => ADMIN,
                    'delivery_address_id' => ADDRESS, 'order_number' => "$no$session", 'status' => 'DISPATCHED', 'subtotal' => '100.00',
                    'taxable_amount' => '100.00', 'cgst_amount' => '9.00', 'sgst_amount' => '9.00', 'total_amount' => '118.00']);
                Database::run('INSERT INTO order_items (id, order_id, product_id, product_name, sku, unit_code, quantity, unit_price, mrp, tax_rate, taxable_amount, cgst_amount, sgst_amount, line_total)
                               VALUES (UUID(), :o, :p, \'साखर (SAMPLE)\', \'TZ-1\', \'PCS\', 1, 100, 118, 18, 100, 9, 9, 118)', ['o' => $newOrder, 'p' => PRODUCT]);
                $invoiceId = \App\Support\Uuid::v4();
                Database::insert('invoices', ['id' => $invoiceId, 'tenant_id' => T, 'order_id' => $newOrder, 'retailer_id' => RETAILER,
                    'invoice_number' => "$no$session", 'invoice_date' => $utc, 'place_of_supply' => '27', 'subtotal' => '100.00',
                    'taxable_amount' => '100.00', 'cgst_amount' => '9.00', 'sgst_amount' => '9.00', 'total_amount' => '118.00']);
                InvoiceIssueSnapshot::captureAtIssue(T, $invoiceId, RETAILER, ADDRESS);
                $snap = InvoiceIssueSnapshot::find(T, $invoiceId);
                same($expected, $snap['invoice_business_date'], "$no snapshot");

                // PDF
                $invoice = Database::selectOne('SELECT * FROM invoices WHERE id = :i', ['i' => $invoiceId]);
                $order = Database::selectOne('SELECT o.*, NULL AS executive_name FROM orders o WHERE id = :o', ['o' => $newOrder]);
                $items = Database::select('SELECT * FROM order_items WHERE order_id = :o', ['o' => $newOrder]);
                [$retailer, $address, $invoice] = InvoiceIssueSnapshot::applyToDocument($snap,
                    Database::selectOne('SELECT * FROM retailers WHERE id = :r', ['r' => RETAILER]),
                    Database::selectOne('SELECT * FROM retailer_addresses WHERE id = :a', ['a' => ADDRESS]), $invoice);
                $tenant = DocumentSellerSnapshot::find(T, 'INVOICE', $invoiceId) ?? Database::selectOne('SELECT * FROM tenants WHERE id = :t', ['t' => T]);
                $path = tempnam(sys_get_temp_dir(), 'tzpdf');
                file_put_contents($path, DocumentBuilder::taxInvoice($order, $items, $invoice, $tenant, $retailer, $address, null));
                $text = (string) shell_exec('pdftotext -layout ' . escapeshellarg($path) . ' - 2>/dev/null');
                unlink($path);
                ok(str_contains($text, date('d M Y', strtotime($expected))), "$no PDF must print " . date('d M Y', strtotime($expected)));

                // Export
                $p = CaSalesExportService::prepare($expected, $expected, null);
                $rows = array_values(array_filter($p['rows'], static fn (array $r) => $r['cells']['invoice_number'] === "$no$session"));
                same(1, count($rows), "$no in the export range for $expected");
                // The export writes the date as text like the CA's file ("14-Oct-26"; profile DATE_TEXT_FORMAT d-M-y).
                same(date('d-M-y', strtotime($expected)), $rows[0]['cells']['invoice_date'], "$no export date");
            }
        } finally {
            $pdo->exec("SET time_zone = '+00:00'");
        }
    });
}

// ---- 4. Snapshot audit timestamp is UTC whatever the session zone ------------------------------------------------
check('4. invoice_issue_snapshots.captured_at is UTC under a +05:30 session', function () {
    $r = dispatchUnder('+05:30');
    $captured = substr((string) Database::scalar('SELECT captured_at FROM invoice_issue_snapshots WHERE invoice_id = :i', ['i' => $r['invoice_id']]), 0, 19);
    ok($captured >= $r['php_utc_before'] && $captured <= gmdate('Y-m-d H:i:s'), "captured_at $captured must be UTC ({$r['php_utc_before']}..)");
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
