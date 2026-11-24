<?php declare(strict_types=1);

/**
 * Shared bootstrap for the CA / Tally sales export tests. Same approach as test_order_summary_bootstrap.php:
 * the REAL, unmodified Database/Auth/Request classes pointed at an isolated throwaway local MySQL database
 * (sadms_ca_export_test). The export's own tables come from applying the real migration file.
 *
 * All fixture data is SYNTHETIC — every party name starts with "SAMPLE" (or is a Devanagari sample name).
 * INV-2, INV-3, INV-8 and the INV-D* boundary invoices are "new" invoices: their buyer snapshot is captured by
 * the real InvoiceIssueSnapshot::captureAtIssue(). The rest are legacy invoices with no snapshot.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
// CAX_DB_NAME lets a parallel work tree use its own throwaway database; default unchanged.
const CAX_DB_NAME = 'sadms_ca_export_test';
$caxDbName = preg_match('/^sadms_[a-z0-9_]+_test$/', (string) getenv('CAX_DB_NAME')) === 1 ? (string) getenv('CAX_DB_NAME') : CAX_DB_NAME;
putenv('DB_NAME=' . $caxDbName);
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');

require_once __DIR__ . '/src/autoload.php';

use App\Core\Auth;
use App\Core\Database;

const CAX_TENANT_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
const CAX_TENANT_B = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
const CAX_ADMIN_A = 'a0000000-0000-4000-8000-00000000000a';
const CAX_ADMIN_B = 'b0000000-0000-4000-8000-00000000000b';

const CAX_R1 = '11111111-1111-4111-8111-111111111111'; // intra-state, registered, pcode with leading zeros
const CAX_R2 = '22222222-2222-4222-8222-222222222222'; // inter-state (Karnataka)
const CAX_R3 = '33333333-3333-4333-8333-333333333333'; // unregistered, no address, formula-like name
const CAX_R4 = '44444444-4444-4444-8444-444444444444'; // broken master data: bad GSTIN
const CAX_RB = 'bbbbbbbb-1111-4111-8111-111111111111'; // tenant B

const CAX_A1 = 'ad111111-1111-4111-8111-111111111111';
const CAX_A2 = 'ad222222-2222-4222-8222-222222222222';
const CAX_A4 = 'ad444444-4444-4444-8444-444444444444';
const CAX_AB = 'adbbbbbb-1111-4111-8111-111111111111';

/** A syntactically valid GSTIN (correct check digit) for a state code and PAN-like body. */
function caxGstin(string $state, string $body): string
{
    $partial = $state . $body . '1Z';
    $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $sum = 0;
    for ($i = 0; $i < 14; $i++) {
        $product = strpos($alphabet, $partial[$i]) * (($i % 2 === 0) ? 1 : 2);
        $sum += intdiv($product, 36) + ($product % 36);
    }

    return $partial . $alphabet[(36 - ($sum % 36)) % 36];
}

function caxSetAdmin(string $tenant = CAX_TENANT_A): void
{
    Auth::set(['id' => $tenant === CAX_TENANT_A ? CAX_ADMIN_A : CAX_ADMIN_B, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

function caxUuid(string $seed): string
{
    $h = md5($seed);

    return sprintf('%s-%s-4%s-8%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
}

/**
 * One historical invoice: an order, its frozen invoice header and its snapshot lines, inserted exactly as
 * stored (no recomputation). Header totals default to the sum of the lines unless overridden.
 *
 * @param list<array<string,string|int>> $lines
 */
function caxInvoice(string $tenant, string $number, string $retailerId, ?string $addressId, string $invoiceDateUtc, bool $interState,
    array $lines, array $headerOverride = [], string $orderStatus = 'DELIVERED', string $paymentStatus = 'UNPAID', string $paid = '0.00'): array
{
    $orderId = caxUuid("order-$tenant-$number");
    $invoiceId = caxUuid("invoice-$tenant-$number");
    $sum = ['subtotal' => '0', 'discount_amount' => '0', 'taxable_amount' => '0', 'cgst_amount' => '0', 'sgst_amount' => '0', 'igst_amount' => '0', 'cess_amount' => '0'];

    foreach ($lines as $i => $line) {
        $line += ['discount_percent' => '0.00', 'discount_amount' => '0.00', 'cgst_amount' => '0.00', 'sgst_amount' => '0.00', 'igst_amount' => '0.00',
            'cess_amount' => '0.00', 'hsn_code' => '87169090', 'unit_code' => 'NOS', 'is_free_item' => 0];
        $lineTotal = bcadd(bcadd(bcadd((string) $line['taxable_amount'], (string) $line['cgst_amount'], 2), bcadd((string) $line['sgst_amount'], (string) $line['igst_amount'], 2), 2), (string) $line['cess_amount'], 2);
        Database::insert('order_items', [
            'id' => caxUuid("item-$tenant-$number-$i"),
            'order_id' => $orderId,
            'product_id' => caxUuid('product-' . $line['product_name']),
            'product_name' => $line['product_name'],
            'sku' => 'SKU' . $i,
            'hsn_code' => $line['hsn_code'] === '' ? null : $line['hsn_code'],
            'unit_code' => $line['unit_code'],
            'quantity' => $line['quantity'],
            'unit_price' => $line['unit_price'],
            'discount_percent' => $line['discount_percent'],
            'discount_amount' => $line['discount_amount'],
            'tax_rate' => $line['tax_rate'],
            'taxable_amount' => $line['taxable_amount'],
            'cgst_amount' => $line['cgst_amount'],
            'sgst_amount' => $line['sgst_amount'],
            'igst_amount' => $line['igst_amount'],
            'cess_amount' => $line['cess_amount'],
            'line_total' => $lineTotal,
            'is_free_item' => $line['is_free_item'],
            // Lines keep their entry order (the printed invoice orders by created_at).
            'created_at' => date('Y-m-d H:i:s', strtotime('2026-08-01 00:00:00') + $i) . '.000',
        ]);
        $sum['subtotal'] = bcadd($sum['subtotal'], bcmul((string) $line['quantity'], (string) $line['unit_price'], 2), 2);
        foreach (['discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount'] as $k) {
            $sum[$k] = bcadd($sum[$k], (string) $line[$k], 2);
        }
    }

    $header = $headerOverride + $sum + ['round_off' => '0.00'];
    $header['total_amount'] ??= bcadd(bcadd(bcadd($header['taxable_amount'], $header['cgst_amount'], 2), bcadd($header['sgst_amount'], $header['igst_amount'], 2), 2),
        bcadd($header['cess_amount'], $header['round_off'], 2), 2);

    Database::insert('orders', [
        'id' => $orderId, 'tenant_id' => $tenant, 'retailer_id' => $retailerId, 'delivery_address_id' => $addressId,
        'order_number' => "ORD-$number", 'status' => $orderStatus, 'order_date' => $invoiceDateUtc,
        'total_amount' => $header['total_amount'], 'payment_status' => $paymentStatus, 'paid_amount' => $paid,
    ]);
    Database::insert('invoices', [
        'id' => $invoiceId, 'tenant_id' => $tenant, 'order_id' => $orderId, 'retailer_id' => $retailerId,
        'invoice_number' => $number, 'invoice_date' => $invoiceDateUtc, 'is_inter_state' => $interState ? 1 : 0,
        'place_of_supply' => $interState ? '29' : '27',
    ] + array_intersect_key($header, array_flip(['subtotal', 'discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'round_off', 'total_amount'])));

    return ['orderId' => $orderId, 'invoiceId' => $invoiceId, 'total' => $header['total_amount']];
}

/** Fresh database with the synthetic fixture set. Returns invoice handles by number. */
function caxSeed(): array
{
    $root = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db = (string) getenv('DB_NAME');
    $root->exec("DROP DATABASE IF EXISTS `$db`");
    $root->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->exec("USE `$db`");
    $root->exec((string) file_get_contents(__DIR__ . '/test_ca_sales_export_schema.sql'));
    $root->exec((string) file_get_contents(__DIR__ . '/database/migrations/2026_10_04_ca_sales_export_batches.sql'));
    $root->exec((string) file_get_contents(__DIR__ . '/database/migrations/2026_10_05_invoice_issue_snapshots.sql'));
    // The Tally agent's queue: the export warns about invoices the agent posted or queued (test_ca_sales_export.php
    // drops these tables at the end to prove the export is unchanged without them).
    $root->exec((string) file_get_contents(__DIR__ . '/database/migrations/2026_11_21_tally_sync.sql'));

    Database::insert('tenants', ['id' => CAX_TENANT_A, 'name' => 'SAMPLE Distributor A', 'state_code' => '27']);
    Database::insert('tenants', ['id' => CAX_TENANT_B, 'name' => 'SAMPLE Distributor B', 'state_code' => '27']);
    Database::insert('users', ['id' => CAX_ADMIN_A, 'tenant_id' => CAX_TENANT_A, 'name' => 'Sample Admin A', 'role' => 'SUPER_ADMIN']);
    Database::insert('users', ['id' => CAX_ADMIN_B, 'tenant_id' => CAX_TENANT_B, 'name' => 'Sample Admin B', 'role' => 'SUPER_ADMIN']);

    Database::insert('retailers', ['id' => CAX_R1, 'tenant_id' => CAX_TENANT_A, 'code' => '007', 'shop_name' => 'SAMPLE GANESH TRADERS', 'gstin' => caxGstin('27', 'AAAAA1234A')]);
    Database::insert('retailers', ['id' => CAX_R2, 'tenant_id' => CAX_TENANT_A, 'code' => 'KA-015', 'shop_name' => 'SAMPLE HUBLI CASTORS', 'gstin' => caxGstin('29', 'BBBBB5678B')]);
    Database::insert('retailers', ['id' => CAX_R3, 'tenant_id' => CAX_TENANT_A, 'code' => 'R003', 'shop_name' => '=SAMPLE+FORMULA STORE', 'gstin' => null]);
    Database::insert('retailers', ['id' => CAX_R4, 'tenant_id' => CAX_TENANT_A, 'code' => '', 'shop_name' => 'SAMPLE BROKEN MASTER', 'gstin' => '27AAAAA0000A1Z0']);
    Database::insert('retailers', ['id' => CAX_RB, 'tenant_id' => CAX_TENANT_B, 'code' => 'B001', 'shop_name' => 'SAMPLE OTHER TENANT SHOP', 'gstin' => null]);

    $old = '2026-08-01 00:00:00.000';
    Database::insert('retailer_addresses', ['id' => CAX_A1, 'retailer_id' => CAX_R1, 'address_line1' => 'SAMPLE PLOT 5, MIDC', 'address_line2' => 'BHOSARI', 'city' => 'PUNE', 'state_code' => '27', 'pincode' => '411026', 'is_default' => 1, 'created_at' => $old, 'updated_at' => $old]);
    Database::insert('retailer_addresses', ['id' => CAX_A2, 'retailer_id' => CAX_R2, 'address_line1' => 'SAMPLE GOKUL ROAD', 'address_line2' => 'RAVI NAGAR', 'city' => 'HUBLI', 'state_code' => '29', 'pincode' => '580030', 'is_default' => 1, 'created_at' => $old, 'updated_at' => $old]);
    Database::insert('retailer_addresses', ['id' => CAX_A4, 'retailer_id' => CAX_R4, 'address_line1' => 'SAMPLE ROAD', 'city' => 'PUNE', 'state_code' => '27', 'pincode' => '411001', 'is_default' => 1, 'created_at' => $old, 'updated_at' => $old]);
    Database::insert('retailer_addresses', ['id' => CAX_AB, 'retailer_id' => CAX_RB, 'address_line1' => 'SAMPLE B ROAD', 'city' => 'NASHIK', 'state_code' => '27', 'pincode' => '422001', 'is_default' => 1, 'created_at' => $old, 'updated_at' => $old]);

    $inv = [];
    // Just before the range in India time (31 Aug 23:30 IST).
    $inv['INV-0'] = caxInvoice(CAX_TENANT_A, 'INV-0', CAX_R1, CAX_A1, '2026-08-31 18:00:00', false, [
        ['product_name' => 'SAMPLE ITEM A', 'quantity' => '1.000', 'unit_price' => '100.00', 'tax_rate' => '18.00', 'taxable_amount' => '100.00', 'cgst_amount' => '9.00', 'sgst_amount' => '9.00'],
    ]);
    // Single item, intra-state, first minutes of the range in India time (1 Sep 00:30 IST = 31 Aug UTC).
    $inv['INV-1'] = caxInvoice(CAX_TENANT_A, 'INV-1', CAX_R1, CAX_A1, '2026-08-31 19:00:00', false, [
        ['product_name' => 'SAMPLE ITEM A', 'quantity' => '10.000', 'unit_price' => '100.00', 'tax_rate' => '18.00', 'taxable_amount' => '1000.00', 'cgst_amount' => '90.00', 'sgst_amount' => '90.00'],
    ]);
    // Multi-item intra-state: a 10% line discount, a GST-inclusive price, and a 5% line (HSN with a leading zero). Paid in full.
    $inv['INV-2'] = caxInvoice(CAX_TENANT_A, 'INV-2', CAX_R1, CAX_A1, '2026-09-05 06:00:00', false, [
        ['product_name' => 'साखर ५० किलो (SAMPLE)', 'quantity' => '5.000', 'unit_price' => '200.00', 'discount_percent' => '10.00', 'discount_amount' => '100.00', 'tax_rate' => '18.00', 'taxable_amount' => '900.00', 'cgst_amount' => '81.00', 'sgst_amount' => '81.00'],
        ['product_name' => 'शेंगदाणा तेल १ लिटर (SAMPLE, GST-inclusive)', 'quantity' => '2.000', 'unit_price' => '118.00', 'tax_rate' => '18.00', 'taxable_amount' => '200.00', 'cgst_amount' => '18.00', 'sgst_amount' => '18.00'],
        ['product_name' => 'SAMPLE ITEM D', 'quantity' => '4.000', 'unit_price' => '25.00', 'tax_rate' => '5.00', 'taxable_amount' => '100.00', 'cgst_amount' => '2.50', 'sgst_amount' => '2.50', 'hsn_code' => '07139010'],
    ], [], 'DELIVERED', 'PAID', '1403.00');
    // Inter-state, two lines, partly paid with a pending driver cheque, a round-off, and a later retailer edit.
    $inv['INV-3'] = caxInvoice(CAX_TENANT_A, 'INV-3', CAX_R2, CAX_A2, '2026-09-06 07:00:00', true, [
        ['product_name' => 'SAMPLE CASTOR 250X50', 'quantity' => '10.000', 'unit_price' => '325.00', 'discount_percent' => '28.50', 'discount_amount' => '926.25', 'tax_rate' => '18.00', 'taxable_amount' => '2323.75', 'igst_amount' => '418.28'],
        ['product_name' => 'SAMPLE 6" PP FIX CASTOR', 'quantity' => '4.000', 'unit_price' => '265.00', 'tax_rate' => '18.00', 'taxable_amount' => '1060.00', 'igst_amount' => '190.80'],
    ], ['round_off' => '0.17', 'total_amount' => '3993.00'], 'OUT_FOR_DELIVERY', 'PARTIAL', '1000.00');
    // Cancelled after dispatch — must be excluded.
    $inv['INV-4'] = caxInvoice(CAX_TENANT_A, 'INV-4', CAX_R1, CAX_A1, '2026-09-07 06:00:00', false, [
        ['product_name' => 'SAMPLE ITEM A', 'quantity' => '1.000', 'unit_price' => '100.00', 'tax_rate' => '18.00', 'taxable_amount' => '100.00', 'cgst_amount' => '9.00', 'sgst_amount' => '9.00'],
    ], [], 'CANCELLED');
    // Unregistered party, no delivery address, formula-like name; issued 01:30 IST on 12 Sep (11 Sep UTC).
    $inv['INV-5'] = caxInvoice(CAX_TENANT_A, 'INV-5', CAX_R3, null, '2026-09-11 20:00:00', false, [
        ['product_name' => '-SAMPLE DASH ITEM', 'quantity' => '1.000', 'unit_price' => '100.00', 'tax_rate' => '12.00', 'taxable_amount' => '100.00', 'cgst_amount' => '6.00', 'sgst_amount' => '6.00', 'hsn_code' => ''],
    ]);
    // Header no longer matches its lines — a blocking error.
    $inv['INV-6'] = caxInvoice(CAX_TENANT_A, 'INV-6', CAX_R1, CAX_A1, '2026-09-12 06:00:00', false, [
        ['product_name' => 'SAMPLE ITEM A', 'quantity' => '4.000', 'unit_price' => '100.00', 'tax_rate' => '18.00', 'taxable_amount' => '400.00', 'cgst_amount' => '36.00', 'sgst_amount' => '36.00'],
    ], ['taxable_amount' => '500.00', 'cgst_amount' => '45.00', 'sgst_amount' => '45.00']);
    // Missing party code and invalid GSTIN — blocking errors.
    $inv['INV-7'] = caxInvoice(CAX_TENANT_A, 'INV-7', CAX_R4, CAX_A4, '2026-09-13 06:00:00', false, [
        ['product_name' => 'SAMPLE ITEM A', 'quantity' => '1.000', 'unit_price' => '100.00', 'tax_rate' => '18.00', 'taxable_amount' => '100.00', 'cgst_amount' => '9.00', 'sgst_amount' => '9.00'],
    ]);
    // Tenant B, same dates — must never appear for tenant A.
    $inv['INV-B1'] = caxInvoice(CAX_TENANT_B, 'INV-B1', CAX_RB, CAX_AB, '2026-09-05 06:00:00', false, [
        ['product_name' => 'SAMPLE B ITEM', 'quantity' => '1.000', 'unit_price' => '50.00', 'tax_rate' => '18.00', 'taxable_amount' => '50.00', 'cgst_amount' => '4.50', 'sgst_amount' => '4.50'],
    ]);

    // An inter-state invoice whose IGST amount was never recorded — must be flagged, never recalculated.
    $inv['INV-8'] = caxInvoice(CAX_TENANT_A, 'INV-8', CAX_R2, CAX_A2, '2026-09-14 06:00:00', true, [
        ['product_name' => 'SAMPLE CASTOR NO TAX RECORDED', 'quantity' => '1.000', 'unit_price' => '100.00', 'tax_rate' => '18.00', 'taxable_amount' => '100.00'],
    ]);
    // India-midnight and 05:30 IST boundaries (October, outside the main September range).
    foreach (['INV-D1' => '2026-10-14 18:29:59', 'INV-D2' => '2026-10-14 18:30:00', 'INV-D3' => '2026-10-14 23:59:59', 'INV-D4' => '2026-10-15 00:00:00'] as $no => $at) {
        $inv[$no] = caxInvoice(CAX_TENANT_A, $no, CAX_R1, CAX_A1, $at, false, [
            ['product_name' => 'SAMPLE ITEM A', 'quantity' => '1.000', 'unit_price' => '100.00', 'tax_rate' => '18.00', 'taxable_amount' => '100.00', 'cgst_amount' => '9.00', 'sgst_amount' => '9.00'],
        ]);
    }
    // "New" invoices: buyer snapshot captured exactly as raiseInvoice() does it.
    foreach (['INV-2' => [CAX_R1, CAX_A1], 'INV-3' => [CAX_R2, CAX_A2], 'INV-8' => [CAX_R2, CAX_A2],
        'INV-D1' => [CAX_R1, CAX_A1], 'INV-D2' => [CAX_R1, CAX_A1], 'INV-D3' => [CAX_R1, CAX_A1], 'INV-D4' => [CAX_R1, CAX_A1]] as $no => [$rid, $aid]) {
        \App\Domain\InvoiceIssueSnapshot::captureAtIssue(CAX_TENANT_A, $inv[$no]['invoiceId'], $rid, $aid);
    }

    // Payments and a pending driver cheque — these must not alter any exported value.
    Database::insert('payments', ['id' => caxUuid('pay-2'), 'tenant_id' => CAX_TENANT_A, 'order_id' => $inv['INV-2']['orderId'], 'retailer_id' => CAX_R1, 'amount' => '1403.00', 'method' => 'CASH']);
    Database::insert('payments', ['id' => caxUuid('pay-3'), 'tenant_id' => CAX_TENANT_A, 'order_id' => $inv['INV-3']['orderId'], 'retailer_id' => CAX_R2, 'amount' => '1000.00', 'method' => 'UPI']);
    // A credit note against INV-2 — kept separate, never in the sales export.
    Database::insert('credit_notes', ['id' => caxUuid('cn-1'), 'tenant_id' => CAX_TENANT_A, 'order_id' => $inv['INV-2']['orderId'], 'invoice_id' => $inv['INV-2']['invoiceId'],
        'retailer_id' => CAX_R1, 'credit_note_number' => 'CN-1', 'status' => 'ISSUED', 'taxable_amount' => '100.00', 'total_amount' => '105.00']);
    // Retailer R2 edited after INV-3 was issued.
    Database::insert('audit_logs', ['id' => caxUuid('audit-r2'), 'tenant_id' => CAX_TENANT_A, 'user_id' => CAX_ADMIN_A, 'action' => 'updated',
        'entity_type' => 'retailer', 'entity_id' => CAX_R2, 'description' => 'Retailer updated', 'created_at' => '2026-09-20 10:00:00.000']);

    return $inv;
}
