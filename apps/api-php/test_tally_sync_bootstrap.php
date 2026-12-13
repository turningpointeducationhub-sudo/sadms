<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Tally sync tests. Same approach as test_ca_sales_export_bootstrap.php: the REAL, unmodified
 * Database/Auth/Request classes against an isolated throwaway local MySQL/MariaDB database (sadms_tally_sync_test).
 * The sync's own tables, the CA export batches and the invoice snapshots come from the real migration files.
 *
 * All data is SYNTHETIC — every party name starts with "SAMPLE" (product names include Devanagari samples, and names
 * with &, < and " to exercise XML escaping).
 *
 * TsFakeTally is a strict stand-in for TallyPrime's XML port: it parses every request as XML, refuses a voucher that
 * references a ledger, stock item or unit that does not exist yet or whose amounts do not sum to zero, keys vouchers
 * by REMOTEID (a repeat is an alteration, as in TallyPrime), and answers in TallyPrime's <RESPONSE> format.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_tally_sync_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');

require_once __DIR__ . '/src/autoload.php';

use App\Core\Auth;
use App\Core\Database;

const TS_TENANT_A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
const TS_TENANT_B = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
const TS_ADMIN_A = 'a0000000-0000-4000-8000-00000000000a';
const TS_ADMIN_B = 'b0000000-0000-4000-8000-00000000000b';
const TS_COMPANY = 'SAMPLE Distributor A (Tally)';

const TS_R1 = '11111111-1111-4111-8111-111111111111'; // intra-state, registered
const TS_R2 = '22222222-2222-4222-8222-222222222222'; // inter-state (Karnataka), registered
const TS_R3 = '33333333-3333-4333-8333-333333333333'; // unregistered, no address, & and < in the name
const TS_R4 = '44444444-4444-4444-8444-444444444444'; // SAME shop name as R1, different code
const TS_RB = 'bbbbbbbb-1111-4111-8111-111111111111'; // tenant B

const TS_A1 = 'ad111111-1111-4111-8111-111111111111';
const TS_A2 = 'ad222222-2222-4222-8222-222222222222';
const TS_A4 = 'ad444444-4444-4444-8444-444444444444';
const TS_AB = 'adbbbbbb-1111-4111-8111-111111111111';

function tsUuid(string $seed): string
{
    $h = md5($seed);

    return sprintf('%s-%s-4%s-8%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
}

/** A GSTIN with a correct check digit. */
function tsGstin(string $state, string $body): string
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

function tsSetAdmin(string $tenant = TS_TENANT_A): void
{
    Auth::set(['id' => $tenant === TS_TENANT_A ? TS_ADMIN_A : TS_ADMIN_B, 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);
}

/** Product ids by key. */
function tsProduct(string $key): string
{
    return tsUuid("product-$key");
}

/**
 * One issued invoice: order + frozen header + lines, inserted exactly as stored. Header defaults to the sum of the lines.
 *
 * @param list<array<string,string|int>> $lines each with 'product' (key), quantity, unit_price, tax_rate, taxable_amount, taxes
 */
function tsInvoice(string $tenant, string $number, string $retailerId, ?string $addressId, string $invoiceDateUtc, bool $interState,
    array $lines, array $headerOverride = [], string $orderStatus = 'DELIVERED', bool $snapshot = true): array
{
    $orderId = tsUuid("order-$tenant-$number");
    $invoiceId = tsUuid("invoice-$tenant-$number");
    $sum = ['subtotal' => '0', 'discount_amount' => '0', 'taxable_amount' => '0', 'cgst_amount' => '0', 'sgst_amount' => '0', 'igst_amount' => '0', 'cess_amount' => '0'];
    $items = [];
    foreach ($lines as $i => $line) {
        $line += ['discount_amount' => '0.00', 'cgst_amount' => '0.00', 'sgst_amount' => '0.00', 'igst_amount' => '0.00', 'cess_amount' => '0.00'];
        $product = Database::selectOne('SELECT p.name, p.sku, p.hsn_code, u.code AS unit FROM products p JOIN units u ON u.id = p.unit_id WHERE p.id = :id',
            ['id' => tsProduct((string) $line['product'])]);
        $lineTotal = bcadd(bcadd(bcadd((string) $line['taxable_amount'], (string) $line['cgst_amount'], 2), bcadd((string) $line['sgst_amount'], (string) $line['igst_amount'], 2), 2), (string) $line['cess_amount'], 2);
        $itemId = tsUuid("item-$tenant-$number-$i");
        Database::insert('order_items', [
            'id' => $itemId, 'order_id' => $orderId, 'product_id' => tsProduct((string) $line['product']),
            'product_name' => $product['name'], 'sku' => $product['sku'], 'hsn_code' => $product['hsn_code'], 'unit_code' => $line['unit'] ?? $product['unit'],
            'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'discount_amount' => $line['discount_amount'],
            'tax_rate' => $line['tax_rate'], 'taxable_amount' => $line['taxable_amount'], 'cgst_amount' => $line['cgst_amount'],
            'sgst_amount' => $line['sgst_amount'], 'igst_amount' => $line['igst_amount'], 'cess_amount' => $line['cess_amount'],
            'line_total' => $lineTotal, 'created_at' => date('Y-m-d H:i:s', strtotime('2026-10-01 00:00:00') + $i) . '.000',
        ]);
        $items[] = $itemId;
        $sum['subtotal'] = bcadd($sum['subtotal'], bcmul((string) $line['quantity'], (string) $line['unit_price'], 2), 2);
        foreach (['discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount'] as $k) {
            $sum[$k] = bcadd($sum[$k], (string) $line[$k], 2);
        }
    }
    $header = $headerOverride + $sum + ['round_off' => '0.00'];
    $header['total_amount'] ??= bcadd(bcadd(bcadd($header['taxable_amount'], $header['cgst_amount'], 2), bcadd($header['sgst_amount'], $header['igst_amount'], 2), 2),
        bcadd($header['cess_amount'], $header['round_off'], 2), 2);

    Database::insert('orders', ['id' => $orderId, 'tenant_id' => $tenant, 'retailer_id' => $retailerId, 'delivery_address_id' => $addressId,
        'order_number' => 'SO/' . $number, 'status' => $orderStatus, 'order_date' => $invoiceDateUtc, 'dispatched_at' => $invoiceDateUtc,
        'total_amount' => $header['total_amount']]);
    Database::insert('invoices', ['id' => $invoiceId, 'tenant_id' => $tenant, 'order_id' => $orderId, 'retailer_id' => $retailerId,
        'invoice_number' => $number, 'invoice_date' => $invoiceDateUtc, 'is_inter_state' => $interState ? 1 : 0, 'place_of_supply' => $interState ? '29' : '27',
    ] + array_intersect_key($header, array_flip(['subtotal', 'discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'round_off', 'total_amount'])));
    if ($snapshot) {
        \App\Domain\InvoiceIssueSnapshot::captureAtIssue($tenant, $invoiceId, $retailerId, $addressId);
    }

    return ['orderId' => $orderId, 'invoiceId' => $invoiceId, 'total' => $header['total_amount'], 'items' => $items];
}

/** Fresh database with the synthetic fixture set. */
function tsSeed(): array
{
    $root = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec('DROP DATABASE IF EXISTS sadms_tally_sync_test');
    $root->exec('CREATE DATABASE sadms_tally_sync_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $root->exec('USE sadms_tally_sync_test');
    $root->exec((string) file_get_contents(__DIR__ . '/test_tally_sync_schema.sql'));
    foreach (['2026_10_04_ca_sales_export_batches.sql', '2026_10_05_invoice_issue_snapshots.sql', '2026_11_21_tally_sync.sql'] as $migration) {
        $root->exec((string) file_get_contents(__DIR__ . '/database/migrations/' . $migration));
    }

    Database::insert('tenants', ['id' => TS_TENANT_A, 'name' => 'SAMPLE Distributor A', 'state_code' => '27']);
    Database::insert('tenants', ['id' => TS_TENANT_B, 'name' => 'SAMPLE Distributor B', 'state_code' => '27']);
    Database::insert('users', ['id' => TS_ADMIN_A, 'tenant_id' => TS_TENANT_A, 'name' => 'Sample Admin A', 'role' => 'SUPER_ADMIN']);
    Database::insert('users', ['id' => TS_ADMIN_B, 'tenant_id' => TS_TENANT_B, 'name' => 'Sample Admin B', 'role' => 'SUPER_ADMIN']);

    foreach ([TS_TENANT_A, TS_TENANT_B] as $t) {
        Database::insert('units', ['id' => tsUuid("unit-$t-BAG"), 'tenant_id' => $t, 'code' => 'BAG', 'name' => 'Bag', 'decimal_places' => 0]);
        Database::insert('units', ['id' => tsUuid("unit-$t-NOS"), 'tenant_id' => $t, 'code' => 'NOS', 'name' => 'Numbers', 'decimal_places' => 0]);
        Database::insert('tax_rates', ['id' => tsUuid("tax-$t-18"), 'tenant_id' => $t, 'name' => 'GST 18%', 'rate' => '18.00']);
        Database::insert('tax_rates', ['id' => tsUuid("tax-$t-5"), 'tenant_id' => $t, 'name' => 'GST 5%', 'rate' => '5.00']);
    }
    $products = [
        'SUGAR' => ['साखर ५० किलो (SAMPLE)', 'SUG50', '17019990', 'BAG', '18'],
        'OIL' => ['शेंगदाणा तेल १ लिटर (SAMPLE)', 'OIL1', '15089091', 'NOS', '18'],
        'ITEMD' => ['SAMPLE ITEM D', 'ITD', '21069099', 'NOS', '5'],
        'CASTOR' => ['SAMPLE CASTOR 250X50', 'CAS250', '87169090', 'NOS', '18'],
        'PP' => ['SAMPLE 6" PP FIX CASTOR', 'PP6', null, 'NOS', '18'],
    ];
    foreach ($products as $key => [$name, $sku, $hsn, $unit, $rate]) {
        Database::insert('products', ['id' => tsProduct($key), 'tenant_id' => TS_TENANT_A, 'sku' => $sku, 'name' => $name, 'hsn_code' => $hsn,
            'unit_id' => tsUuid('unit-' . TS_TENANT_A . "-$unit"), 'tax_rate_id' => tsUuid('tax-' . TS_TENANT_A . "-$rate")]);
    }
    Database::insert('products', ['id' => tsProduct('B-ITEM'), 'tenant_id' => TS_TENANT_B, 'sku' => 'BI', 'name' => 'SAMPLE B ITEM', 'hsn_code' => null,
        'unit_id' => tsUuid('unit-' . TS_TENANT_B . '-NOS'), 'tax_rate_id' => tsUuid('tax-' . TS_TENANT_B . '-18')]);

    Database::insert('retailers', ['id' => TS_R1, 'tenant_id' => TS_TENANT_A, 'code' => '007', 'shop_name' => 'SAMPLE GANESH TRADERS', 'owner_name' => 'Sample Owner',
        'phone' => '9000000001', 'email' => 'sample1@example.invalid', 'gstin' => tsGstin('27', 'AAAAA1234A'), 'pan' => 'AAAAA1234A']);
    Database::insert('retailers', ['id' => TS_R2, 'tenant_id' => TS_TENANT_A, 'code' => 'KA-015', 'shop_name' => 'SAMPLE HUBLI CASTORS', 'gstin' => tsGstin('29', 'BBBBB5678B')]);
    Database::insert('retailers', ['id' => TS_R3, 'tenant_id' => TS_TENANT_A, 'code' => 'R003', 'shop_name' => 'SAMPLE CASH & CARRY <STORE>', 'gstin' => null]);
    Database::insert('retailers', ['id' => TS_R4, 'tenant_id' => TS_TENANT_A, 'code' => 'G2', 'shop_name' => 'SAMPLE GANESH TRADERS', 'gstin' => null]);
    Database::insert('retailers', ['id' => TS_RB, 'tenant_id' => TS_TENANT_B, 'code' => 'B001', 'shop_name' => 'SAMPLE OTHER TENANT SHOP', 'gstin' => null]);
    $old = '2026-08-01 00:00:00.000';
    Database::insert('retailer_addresses', ['id' => TS_A1, 'retailer_id' => TS_R1, 'address_line1' => 'SAMPLE PLOT 5, MIDC', 'address_line2' => 'BHOSARI', 'city' => 'PUNE', 'state_code' => '27', 'pincode' => '411026', 'is_default' => 1, 'created_at' => $old, 'updated_at' => $old]);
    Database::insert('retailer_addresses', ['id' => TS_A2, 'retailer_id' => TS_R2, 'address_line1' => 'SAMPLE GOKUL ROAD', 'city' => 'HUBLI', 'state_code' => '29', 'pincode' => '580030', 'is_default' => 1, 'created_at' => $old, 'updated_at' => $old]);
    Database::insert('retailer_addresses', ['id' => TS_A4, 'retailer_id' => TS_R4, 'address_line1' => 'SAMPLE MAIN ROAD', 'city' => 'NASHIK', 'state_code' => '27', 'pincode' => '422001', 'is_default' => 1, 'created_at' => $old, 'updated_at' => $old]);
    Database::insert('retailer_addresses', ['id' => TS_AB, 'retailer_id' => TS_RB, 'address_line1' => 'SAMPLE B ROAD', 'city' => 'NASHIK', 'state_code' => '27', 'pincode' => '422001', 'is_default' => 1, 'created_at' => $old, 'updated_at' => $old]);

    $line = static fn (string $product, string $qty, string $price, string $rate, string $taxable, string $cgst, string $sgst, string $igst = '0.00', string $discount = '0.00'): array =>
        ['product' => $product, 'quantity' => $qty, 'unit_price' => $price, 'tax_rate' => $rate, 'taxable_amount' => $taxable,
            'cgst_amount' => $cgst, 'sgst_amount' => $sgst, 'igst_amount' => $igst, 'discount_amount' => $discount];

    $inv = [];
    // 23:30 India time on 31 Oct — the day BEFORE the sync start date: never sent.
    $inv['INV-OLD'] = tsInvoice(TS_TENANT_A, 'INV-OLD', TS_R1, TS_A1, '2026-10-31 18:00:00', false, [$line('ITEMD', '1.000', '100.00', '5.00', '100.00', '2.50', '2.50')]);
    // 00:00 India time on 1 Nov — the first minute of the start date: sent.
    $inv['INV-0'] = tsInvoice(TS_TENANT_A, 'INV-0', TS_R1, TS_A1, '2026-10-31 18:30:00', false, [$line('ITEMD', '2.000', '50.00', '5.00', '100.00', '2.50', '2.50')]);
    // Three lines: a discounted line, a GST-inclusive price (118 incl. -> 100 taxable) and a 5 % line. Devanagari names.
    $inv['INV-1'] = tsInvoice(TS_TENANT_A, 'INV-1', TS_R1, TS_A1, '2026-11-02 06:00:00', false, [
        $line('SUGAR', '5.000', '200.00', '18.00', '900.00', '81.00', '81.00', '0.00', '100.00'),
        $line('OIL', '2.000', '118.00', '18.00', '200.00', '18.00', '18.00'),
        $line('ITEMD', '4.000', '25.00', '5.00', '100.00', '2.50', '2.50'),
    ]);
    // Inter-state with a historical round-off and an item name containing a double quote.
    $inv['INV-2'] = tsInvoice(TS_TENANT_A, 'INV-2', TS_R2, TS_A2, '2026-11-03 07:00:00', true, [
        $line('CASTOR', '10.000', '325.00', '18.00', '2323.75', '0.00', '0.00', '418.28', '926.25'),
        $line('PP', '4.000', '265.00', '18.00', '1060.00', '0.00', '0.00', '190.80'),
    ], ['round_off' => '0.17', 'total_amount' => '3993.00']);
    $inv['INV-3'] = tsInvoice(TS_TENANT_A, 'INV-3', TS_R1, TS_A1, '2026-11-04 06:00:00', false, [$line('ITEMD', '1.000', '100.00', '5.00', '100.00', '2.50', '2.50')], [], 'CANCELLED', false);
    // Legacy (no snapshot), unregistered, no delivery address; 01:30 India time on 5 Nov.
    $inv['INV-4'] = tsInvoice(TS_TENANT_A, 'INV-4', TS_R3, null, '2026-11-04 20:00:00', false, [$line('ITEMD', '3.000', '40.00', '5.00', '120.00', '3.00', '3.00')], [], 'DELIVERED', false);
    // Already handed to the CA in Excel batch B0001.
    $inv['INV-5'] = tsInvoice(TS_TENANT_A, 'INV-5', TS_R1, TS_A1, '2026-11-06 06:00:00', false, [$line('ITEMD', '1.000', '200.00', '5.00', '200.00', '5.00', '5.00')]);
    // Same shop name as INV-1's party, different retailer.
    $inv['INV-6'] = tsInvoice(TS_TENANT_A, 'INV-6', TS_R4, TS_A4, '2026-11-07 06:00:00', false, [$line('ITEMD', '1.000', '80.00', '5.00', '80.00', '2.00', '2.00')]);
    // Header no longer matches its lines — must be blocked, never "corrected".
    $inv['INV-7'] = tsInvoice(TS_TENANT_A, 'INV-7', TS_R1, TS_A1, '2026-11-08 06:00:00', false, [$line('ITEMD', '4.000', '100.00', '5.00', '400.00', '10.00', '10.00')],
        ['taxable_amount' => '500.00', 'cgst_amount' => '12.50', 'sgst_amount' => '12.50']);
    $inv['INV-B1'] = tsInvoice(TS_TENANT_B, 'INV-B1', TS_RB, TS_AB, '2026-11-02 06:00:00', false, [$line('B-ITEM', '1.000', '50.00', '18.00', '50.00', '4.50', '4.50')]);

    Database::insert('ca_export_batches', ['id' => tsUuid('batch-1'), 'tenant_id' => TS_TENANT_A, 'batch_number' => 1, 'profile_version' => 'ca-sales-v2;cols=21;inv=first_row',
        'date_from' => '2026-11-06', 'date_to' => '2026-11-06', 'invoice_count' => 1, 'line_count' => 1, 'total_invoice_value' => '210.00',
        'total_taxable_value' => '200.00', 'file_name' => 'x.xlsx', 'file_sha256' => str_repeat('0', 64), 'file_bytes' => 1, 'file_content' => 'x',
        'generated_by_user_id' => TS_ADMIN_A]);
    Database::insert('ca_export_batch_invoices', ['batch_id' => tsUuid('batch-1'), 'tenant_id' => TS_TENANT_A, 'invoice_id' => $inv['INV-5']['invoiceId'], 'invoice_number' => 'INV-5']);

    $pay = static function (string $key, string $orderId, string $retailer, string $amount, string $method, string $paidOn, ?string $ref = null, ?string $reversedAt = null) {
        Database::insert('payments', ['id' => tsUuid("pay-$key"), 'tenant_id' => TS_TENANT_A, 'order_id' => $orderId, 'retailer_id' => $retailer, 'amount' => $amount,
            'method' => $method, 'reference' => $ref, 'paid_on' => $paidOn, 'created_at' => $paidOn, 'reversed_at' => $reversedAt,
            'reversal_reason' => $reversedAt !== null ? 'Entered twice' : null]);
    };
    $pay('OLD', $inv['INV-1']['orderId'], TS_R1, '10.00', 'CASH', '2026-10-31 11:00:00');
    $pay('1', $inv['INV-1']['orderId'], TS_R1, '1403.00', 'CASH', '2026-11-02 09:15:00');
    $pay('2', $inv['INV-2']['orderId'], TS_R2, '1000.00', 'UPI', '2026-11-03 10:00:00', 'UPI-REF-77');
    $pay('REV', $inv['INV-1']['orderId'], TS_R1, '50.00', 'CASH', '2026-11-04 10:00:00', null, '2026-11-04 12:00:00');
    $pay('5', $inv['INV-5']['orderId'], TS_R1, '500.00', 'CHEQUE', '2026-11-06 11:00:00', 'CHQ-001');
    $pay('CREDIT', $inv['INV-1']['orderId'], TS_R1, '1.00', 'CREDIT', '2026-11-06 11:00:00');

    // A credit note for one unit of the 5 % line of INV-1.
    Database::insert('credit_notes', ['id' => tsUuid('cn-1'), 'tenant_id' => TS_TENANT_A, 'order_id' => $inv['INV-1']['orderId'], 'invoice_id' => $inv['INV-1']['invoiceId'],
        'retailer_id' => TS_R1, 'credit_note_number' => 'CN/2026-27/00001', 'status' => 'ISSUED', 'reason' => 'Short delivery closed', 'is_inter_state' => 0,
        'place_of_supply' => '27', 'taxable_amount' => '25.00', 'cgst_amount' => '0.63', 'sgst_amount' => '0.62', 'total_amount' => '26.25',
        'created_at' => '2026-11-09 06:00:00', 'finalized_at' => '2026-11-09 06:00:00']);
    Database::insert('credit_note_items', ['id' => tsUuid('cni-1'), 'credit_note_id' => tsUuid('cn-1'), 'order_item_id' => $inv['INV-1']['items'][2],
        'quantity' => '1.000', 'rate' => '25.00', 'tax_rate' => '5.00', 'taxable_amount' => '25.00', 'cgst_amount' => '0.63', 'sgst_amount' => '0.62', 'line_total' => '26.25']);

    Database::insert('refunds', ['id' => tsUuid('refund-1'), 'tenant_id' => TS_TENANT_A, 'order_id' => $inv['INV-2']['orderId'], 'retailer_id' => TS_R2,
        'amount' => '100.00', 'payout_date' => '2026-11-10', 'method' => 'BANK_TRANSFER', 'reference' => 'UTR555', 'recorded_at' => '2026-11-10 08:00:00']);

    return $inv;
}

/** Settings used by most tests. */
function tsSettings(array $override = []): array
{
    tsSetAdmin();

    return \App\Domain\TallySyncSettings::save(TS_TENANT_A, $override + ['enabled' => true, 'companyName' => TS_COMPANY, 'syncFromDate' => '2026-11-01']);
}

/** Strict stand-in for TallyPrime's XML import port. */
final class TsFakeTally
{
    /** @var array<string,string> lower-cased name => name */
    public array $ledgers = ['cash' => 'Cash', 'profit & loss a/c' => 'Profit & Loss A/c'];
    /** @var array<string,string> lower-cased item name => base unit */
    public array $items = [];
    /** @var array<string,string> */
    public array $units = [];
    /** @var array<string,array{type:string,number:string,date:string,cancelled:bool,party:?string,amounts:array}> by REMOTEID */
    public array $vouchers = [];
    public array $requests = [];
    public array $voucherTypes = ['sales', 'credit note', 'receipt', 'payment'];

    public function __construct(public string $company = TS_COMPANY)
    {
    }

    public function handle(string $xml): string
    {
        $this->requests[] = $xml;
        $doc = new DOMDocument();
        // TallyPrime's own exports use the &#4; marker for system values; strict XML parsers reject it.
        if (!@$doc->loadXML(str_replace('&#4;', '', $xml))) {
            return $this->response([], ['Request is not well-formed XML.']);
        }
        $xp = new DOMXPath($doc);
        $company = $xp->evaluate('string(/ENVELOPE/BODY/IMPORTDATA/REQUESTDESC/STATICVARIABLES/SVCURRENTCOMPANY)');
        if ($company !== $this->company) {
            return "<RESPONSE>Could not set 'SVCurrentCompany' to '" . htmlspecialchars($company, ENT_XML1) . "': company not loaded</RESPONSE>";
        }
        $report = $xp->evaluate('string(/ENVELOPE/BODY/IMPORTDATA/REQUESTDESC/REPORTNAME)');
        $ignoreDups = $xp->evaluate('string(/ENVELOPE/BODY/IMPORTDATA/REQUESTDESC/STATICVARIABLES/IMPORTDUPS)') === '@@DUPIGNORE';
        $c = ['CREATED' => 0, 'ALTERED' => 0, 'IGNORED' => 0, 'CANCELLED' => 0];
        $errors = [];

        foreach ($xp->query('/ENVELOPE/BODY/IMPORTDATA/REQUESTDATA/TALLYMESSAGE/*') as $obj) {
            /** @var DOMElement $obj */
            $name = $obj->getAttribute('NAME');
            switch ($obj->nodeName) {
                case 'LEDGER':
                case 'UNIT':
                case 'STOCKITEM':
                    if ($report !== 'All Masters') {
                        $errors[] = "Master $name sent in a $report import.";
                        break;
                    }
                    $pool = match ($obj->nodeName) { 'LEDGER' => 'ledgers', 'UNIT' => 'units', default => 'items' };
                    if (isset($this->{$pool}[mb_strtolower($name)])) {
                        $ignoreDups ? $c['IGNORED']++ : $errors[] = "$obj->nodeName '$name' already exists!";
                        break;
                    }
                    if ($obj->nodeName === 'STOCKITEM') {
                        $unit = $xp->evaluate('string(BASEUNITS)', $obj);
                        if (!isset($this->units[mb_strtolower($unit)])) {
                            $errors[] = "Unit '$unit' does not exist!";
                            break;
                        }
                        $this->items[mb_strtolower($name)] = $unit;
                    } elseif ($obj->nodeName === 'LEDGER') {
                        $parent = $xp->evaluate('string(PARENT)', $obj);
                        if ($parent === '') {
                            $errors[] = "Ledger '$name' has no group.";
                            break;
                        }
                        $this->ledgers[mb_strtolower($name)] = $name;
                    } else {
                        $this->units[mb_strtolower($name)] = $name;
                    }
                    $c['CREATED']++;
                    break;

                case 'VOUCHER':
                    if ($report !== 'Vouchers') {
                        $errors[] = 'Voucher sent in a masters import.';
                        break;
                    }
                    $this->voucher($obj, $xp, $c, $errors);
                    break;

                default:
                    $errors[] = 'Unknown object ' . $obj->nodeName;
            }
        }

        return $this->response($c, $errors);
    }

    private function voucher(DOMElement $v, DOMXPath $xp, array &$c, array &$errors): void
    {
        $type = $v->getAttribute('VCHTYPE');
        if (!in_array(mb_strtolower($type), $this->voucherTypes, true)) {
            $errors[] = "Voucher type '$type' does not exist!";

            return;
        }
        if ($v->getAttribute('ACTION') === 'Cancel') {
            $number = $v->getAttribute('TAGVALUE');
            $date = (new DateTimeImmutable($v->getAttribute('DATE')))->format('Ymd');
            foreach ($this->vouchers as &$existing) {
                if ($existing['type'] === $type && $existing['number'] === $number && $existing['date'] === $date) {
                    $existing['cancelled'] = true;
                    $c['CANCELLED']++;

                    return;
                }
            }
            $errors[] = "Voucher '$number' of type '$type' dated $date not found.";

            return;
        }

        $sum = '0';
        $amounts = [];
        foreach ($xp->query('LEDGERENTRIES.LIST|ALLLEDGERENTRIES.LIST', $v) as $e) {
            $ledger = $xp->evaluate('string(LEDGERNAME)', $e);
            if (!isset($this->ledgers[mb_strtolower($ledger)])) {
                $errors[] = "Ledger '$ledger' does not exist!";
            }
            $amount = $xp->evaluate('string(AMOUNT)', $e);
            $deemed = $xp->evaluate('string(ISDEEMEDPOSITIVE)', $e);
            if ((str_starts_with($amount, '-') ? 'Yes' : 'No') !== $deemed && bccomp($amount, '0', 2) !== 0) {
                $errors[] = "ISDEEMEDPOSITIVE does not match the sign of $amount for '$ledger'.";
            }
            $sum = bcadd($sum, $amount, 2);
            $amounts[] = [$ledger, $amount];
        }
        foreach ($xp->query('ALLINVENTORYENTRIES.LIST', $v) as $e) {
            $item = $xp->evaluate('string(STOCKITEMNAME)', $e);
            $unit = $this->items[mb_strtolower($item)] ?? null;
            if ($unit === null) {
                $errors[] = "Stock Item '$item' does not exist!";
            } elseif (!str_ends_with($xp->evaluate('string(ACTUALQTY)', $e), ' ' . $unit)) {
                $errors[] = "Quantity unit for '$item' is not its base unit $unit.";
            }
            $amount = $xp->evaluate('string(AMOUNT)', $e);
            $allocation = $xp->evaluate('string(ACCOUNTINGALLOCATIONS.LIST/AMOUNT)', $e);
            $salesLedger = $xp->evaluate('string(ACCOUNTINGALLOCATIONS.LIST/LEDGERNAME)', $e);
            if (!isset($this->ledgers[mb_strtolower($salesLedger)])) {
                $errors[] = "Ledger '$salesLedger' does not exist!";
            }
            if (bccomp($amount, $allocation, 2) !== 0) {
                $errors[] = "Item amount $amount differs from its accounting allocation $allocation.";
            }
            $sum = bcadd($sum, $amount, 2);
            $amounts[] = [$item, $amount];
        }
        if (bccomp($sum, '0', 2) !== 0) {
            $errors[] = "Voucher does not balance (difference $sum).";
        }
        if ($errors !== []) {
            return;
        }
        $remoteId = $v->getAttribute('REMOTEID');
        $record = ['type' => $type, 'number' => $xp->evaluate('string(VOUCHERNUMBER)', $v), 'date' => $xp->evaluate('string(DATE)', $v),
            'cancelled' => false, 'party' => $xp->evaluate('string(PARTYLEDGERNAME)', $v), 'amounts' => $amounts];
        if ($remoteId !== '' && isset($this->vouchers[$remoteId])) {
            $this->vouchers[$remoteId] = $record;
            $c['ALTERED']++;
        } else {
            $this->vouchers[$remoteId !== '' ? $remoteId : uniqid('v', true)] = $record;
            $c['CREATED']++;
        }
    }

    private function response(array $c, array $errors): string
    {
        $c += ['CREATED' => 0, 'ALTERED' => 0, 'IGNORED' => 0, 'CANCELLED' => 0];
        $x = '<RESPONSE><CREATED>' . $c['CREATED'] . '</CREATED><ALTERED>' . $c['ALTERED'] . '</ALTERED><DELETED>0</DELETED>'
            . '<LASTVCHID>' . (count($this->vouchers) + 100) . '</LASTVCHID><LASTMID>0</LASTMID><COMBINED>0</COMBINED>'
            . '<IGNORED>' . $c['IGNORED'] . '</IGNORED><ERRORS>' . count($errors) . '</ERRORS><CANCELLED>' . $c['CANCELLED'] . '</CANCELLED><EXCEPTIONS>0</EXCEPTIONS>';
        foreach ($errors as $e) {
            $x .= '<LINEERROR>' . htmlspecialchars($e, ENT_XML1) . '</LINEERROR>';
        }

        return $x . '</RESPONSE>';
    }
}

/** The agent's loop, in-process: poll, post each job to the fake Tally, report — until nothing is handed out. */
function tsDrain(array $agent, TsFakeTally $tally, int $maxRounds = 20, array $tallyStatus = ['reachable' => true]): array
{
    $seen = [];
    for ($round = 0; $round < $maxRounds; $round++) {
        $settings = \App\Domain\TallySyncSettings::forTenant((string) $agent['tenant_id']);
        $poll = \App\Domain\TallySyncQueue::poll($agent, $settings, $tallyStatus + ['companies' => [$tally->company]], 25);
        if ($poll['jobs'] === []) {
            break;
        }
        $results = [];
        foreach ($poll['jobs'] as $job) {
            $seen[] = $job;
            $results[] = ['jobId' => $job['id'], 'leaseToken' => $job['leaseToken'], 'transport' => 'OK', 'response' => $tally->handle($job['xml'])];
        }
        \App\Domain\TallySyncQueue::recordResults($agent, $results);
    }

    return $seen;
}
