<?php declare(strict_types=1);

/**
 * CA / Tally sales export — final 21-column contract (profile ca-sales-v2): service, issue-time buyer snapshot,
 * India business dates, workbook round-trip, history (incl. old-profile batches), tenant isolation and
 * real-HTTP access. All data is synthetic (test_ca_sales_export_bootstrap.php).
 *
 * Run: php test_ca_sales_export.php
 */

require __DIR__ . '/test_ca_sales_export_bootstrap.php';
require_once __DIR__ . '/vendor/autoload.php';

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\CaSalesExportProfile;
use App\Domain\CaSalesExportService;
use App\Domain\CaSalesExportWorkbook;
use App\Domain\InvoiceIssueSnapshot;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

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

function ok(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function throwsHttp(callable $fn, int $status): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        same($status, $e->status, 'HTTP status (' . $e->getMessage() . ')');

        return $e;
    }
    throw new \RuntimeException("expected HTTP $status, nothing thrown");
}

function rowsOf(array $prepared, string $invoiceNumber): array
{
    return array_values(array_filter($prepared['rows'], static fn (array $r): bool => $r['cells']['invoice_number'] === $invoiceNumber));
}

function issueCodes(array $issues, string $invoiceNumber): array
{
    $codes = array_map(static fn (array $i): string => $i['code'], array_filter($issues, static fn (array $i): bool => $i['invoiceNumber'] === $invoiceNumber));
    sort($codes);

    return array_values($codes);
}

function openXlsx(string $bytes): \PhpOffice\PhpSpreadsheet\Spreadsheet
{
    $path = tempnam(sys_get_temp_dir(), 'caxt') . '.xlsx';
    file_put_contents($path, $bytes);
    $book = IOFactory::createReader('Xlsx')->load($path);
    unlink($path);

    return $book;
}

$inv = caxSeed();
caxSetAdmin();

const V2_HEADERS = ['GSTIN/UIN of Recipient', 'Party Name', 'Add1', 'City', 'Pin_Code', 'Invoice Number', 'Invoice date',
    'Total Invoice Value', 'stock item name', 'Stock Item Gst Rate', 'Qty', 'Unit', 'Item Rate', 'Taxable Value', 'IGST Rate',
    'IGST Amt', 'CGST Rate', 'CGST Amt', 'SGST Rate', 'SGST Amt', 'Rounded off'];
const V1_VERSION = 'ca-sales-v1;cols=22;po=col10;inv=first_row;provisional';

// ---- Column contract --------------------------------------------------------
check('contract: exactly 21 headers, exact spelling, in the specified order', function () {
    same(V2_HEADERS, CaSalesExportProfile::headers(), 'headers');
});
check('contract: contiguous A..U from original columns 1,2,4,7,8,11,12,13,20,21,22,23,24,26,28,29,30,31,32,33,34', function () {
    $cols = CaSalesExportProfile::columns();
    same(21, count($cols), 'count');
    same(range('A', 'U'), array_column($cols, 'letter'), 'letters');
    same([1, 2, 4, 7, 8, 11, 12, 13, 20, 21, 22, 23, 24, 26, 28, 29, 30, 31, 32, 33, 34], array_column($cols, 'original'), 'original numbers');
});
check('contract: pcode and P.O. Ddate are gone (and no other omitted column is present)', function () {
    $omitted = ['pcode', 'P.O. Ddate', 'Add2', 'Add3', 'P.O. No.', 'Place Of Supply (State)', 'GST State Code', 'Reverse Charge',
        'Invoice Type', 'E-Commerce GSTIN', 'Cess Amount', 'Discount', 'HSN', 'HSN DESC'];
    same([], array_values(array_intersect($omitted, CaSalesExportProfile::headers())), 'omitted headers present');
    ok(!defined(CaSalesExportProfile::class . '::INCLUDE_PO_DATE_COLUMN'), 'the provisional PO-date switch must be removed');
    $p = CaSalesExportService::prepare('2026-09-01', '2026-09-30', null);
    ok(!array_key_exists('pcode', $p['rows'][0]['cells']) && !array_key_exists('po_date', $p['rows'][0]['cells']), 'row cells still carry pcode/po_date');
    $codes = array_unique(array_column($p['issues'], 'code'));
    ok(!in_array('PO_DATE_NOT_RECORDED', $codes, true) && !in_array('PARTY_CODE_MISSING', $codes, true) && !in_array('IGST_AMOUNT_NOT_EXPORTED', $codes, true), 'retired warnings still emitted');
});
check('contract: profile is versioned v2', function () {
    same('ca-sales-v2;cols=21;inv=first_row', CaSalesExportProfile::version(), 'version');
});

// ---- Selection ------------------------------------------------------------
$p = CaSalesExportService::prepare('2026-09-01', '2026-09-30', null);

check('selection: one row per item, invoices kept together in date order; cancelled excluded; other tenant absent', function () use ($p) {
    same(['INV-1', 'INV-2', 'INV-2', 'INV-2', 'INV-3', 'INV-3', 'INV-5', 'INV-6', 'INV-7', 'INV-8'],
        array_map(static fn (array $r): string => $r['cells']['invoice_number'], $p['rows']), 'row order');
    same([['INV-4', 'ORDER_CANCELLED']], array_map(static fn (array $e): array => [$e['invoiceNumber'], $e['code']], $p['excluded']), 'excluded');
    ok(!in_array('INV-B1', array_column($p['invoices'], 'invoiceNumber'), true), 'cross-tenant leak');
    ok(!in_array('INV-0', array_column($p['invoices'], 'invoiceNumber'), true), 'INV-0 (23:30 IST on 31 Aug) must be outside');
});
check('selection: retailer filter limits to that party', function () {
    same(['INV-3', 'INV-8'], array_column(CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_R2)['invoices'], 'invoiceNumber'), 'filtered');
});

// ---- Values -----------------------------------------------------------------
check('values: recorded CGST/SGST on a multi-item invoice; IGST Amt 0; totals and rounding only on the first row', function () use ($p) {
    $rows = rowsOf($p, 'INV-2');
    same(3, count($rows), 'rows');
    same(['1403.00', null, null], array_column(array_column($rows, 'cells'), 'total_value'), 'total once');
    same(['0.00', null, null], array_column(array_column($rows, 'cells'), 'rounded_off'), 'round-off once');
    $c = $rows[2]['cells'];
    same(['5.00', '0.00', '0.00', '2.500', '2.50', '2.500', '2.50'], [$c['item_gst_rate'], $c['igst_rate'], $c['igst_amt'], $c['cgst_rate'], $c['cgst_amt'], $c['sgst_rate'], $c['sgst_amt']], '5% line');
});
check('values: recorded IGST amounts exported per line (418.28 + 190.80 = invoice IGST 609.08), CGST/SGST zero', function () use ($p) {
    $rows = rowsOf($p, 'INV-3');
    same(['418.28', '190.80'], array_column(array_column($rows, 'cells'), 'igst_amt'), 'IGST Amt');
    same(['18.00', '0.00', '0.00', '0.00', '0.00'], [$rows[0]['cells']['igst_rate'], $rows[0]['cells']['cgst_rate'], $rows[0]['cells']['cgst_amt'], $rows[0]['cells']['sgst_rate'], $rows[0]['cells']['sgst_amt']], 'inter-state split');
    same(['3993.00', '0.17'], [$rows[0]['cells']['total_value'], $rows[0]['cells']['rounded_off']], 'header values');
    same([null, null], [$rows[1]['cells']['total_value'], $rows[1]['cells']['rounded_off']], 'second row blank');
    same([], issueCodes($p['issues'], 'INV-3'), 'no warnings on a clean new inter-state invoice');
});
check('values: discounted and GST-inclusive stored prices exported as stored (Item Rate = unit price, Taxable = stored)', function () use ($p) {
    $rows = rowsOf($p, 'INV-2');
    same(['200.00', '5.000', '900.00'], [$rows[0]['cells']['item_rate'], $rows[0]['cells']['qty'], $rows[0]['cells']['taxable_value']], 'discounted line');
    same(['118.00', '2.000', '200.00'], [$rows[1]['cells']['item_rate'], $rows[1]['cells']['qty'], $rows[1]['cells']['taxable_value']], 'inclusive line');
    same(['325.00', '2323.75'], [rowsOf($p, 'INV-3')[0]['cells']['item_rate'], rowsOf($p, 'INV-3')[0]['cells']['taxable_value']], 'inter-state discounted line');
    same([], issueCodes($p['issues'], 'INV-2'), 'no Qty x Rate warning any more (client-confirmed)');
});
check('values: Marathi/Devanagari product names preserved byte-for-byte', function () use ($p) {
    same(['साखर ५० किलो (SAMPLE)', 'शेंगदाणा तेल १ लिटर (SAMPLE, GST-inclusive)'], [rowsOf($p, 'INV-2')[0]['cells']['item_name'], rowsOf($p, 'INV-2')[1]['cells']['item_name']], 'names');
});
check('values: column sums reconcile — Total Invoice Value and Rounded off counted once per invoice', function () use ($p) {
    $sumTotal = '0';
    $sumRound = '0';
    foreach ($p['rows'] as $r) {
        $sumTotal = bcadd($sumTotal, (string) ($r['cells']['total_value'] ?? '0'), 2);
        $sumRound = bcadd($sumRound, (string) ($r['cells']['rounded_off'] ?? '0'), 2);
    }
    same($p['totals']['totalInvoiceValue'], $sumTotal, 'sum of Total Invoice Value');
    same('0.17', $sumRound, 'sum of Rounded off');
});

// ---- Buyer snapshot ------------------------------------------------------------
check('buyer: new invoices export the details frozen at issue, unchanged after retailer and address edits', function () use ($inv) {
    Database::run("UPDATE retailers SET shop_name = 'SAMPLE RENAMED HUBLI', gstin = NULL WHERE id = :id", ['id' => CAX_R2]);
    Database::run("UPDATE retailer_addresses SET address_line1 = 'SAMPLE NEW ROAD', city = 'DHARWAD', pincode = '580001', updated_at = '2026-09-25 00:00:00' WHERE id = :id", ['id' => CAX_A2]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_R2);
    $c = rowsOf($q, 'INV-3')[0]['cells'];
    same([caxGstin('29', 'BBBBB5678B'), 'SAMPLE HUBLI CASTORS', 'SAMPLE GOKUL ROAD', 'HUBLI', '580030'], [$c['gstin'], $c['party_name'], $c['add1'], $c['city'], $c['pin_code']], 'frozen buyer');
    same([], issueCodes($q['issues'], 'INV-3'), 'no change warnings for a snapshotted invoice');
    same('1', (string) Database::scalar('SELECT COUNT(*) FROM invoice_issue_snapshots WHERE invoice_id = :i', ['i' => $inv['INV-3']['invoiceId']]), 'export did not write a snapshot');
    same('SAMPLE HUBLI CASTORS', InvoiceIssueSnapshot::find(CAX_TENANT_A, $inv['INV-3']['invoiceId'])['party_name'], 'export did not refresh the snapshot');
});
check('buyer: Add1 is address line 1 only (line 2 never appended)', function () use ($p) {
    same('SAMPLE PLOT 5, MIDC', rowsOf($p, 'INV-2')[0]['cells']['add1'], 'Add1');
});
check('buyer: legacy invoices fall back to current data and are always flagged, plus demonstrable changes', function () use ($p) {
    same(['INVOICE_DATE_TIMEZONE', 'LEGACY_NO_BUYER_SNAPSHOT'], issueCodes($p['issues'], 'INV-1'), 'INV-1 flagged even with no provable change');
    Database::insert('audit_logs', ['id' => caxUuid('audit-r1'), 'tenant_id' => CAX_TENANT_A, 'user_id' => CAX_ADMIN_A, 'action' => 'updated',
        'entity_type' => 'retailer', 'entity_id' => CAX_R1, 'description' => 'Retailer updated', 'created_at' => '2026-09-20 10:00:00.000']);
    Database::run("UPDATE retailers SET shop_name = 'SAMPLE GANESH (RENAMED)' WHERE id = :id", ['id' => CAX_R1]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-01', null);
    same('SAMPLE GANESH (RENAMED)', rowsOf($q, 'INV-1')[0]['cells']['party_name'], 'legacy uses current record');
    same(['INVOICE_DATE_TIMEZONE', 'LEGACY_NO_BUYER_SNAPSHOT', 'PARTY_CHANGED_AFTER_ISSUE'], issueCodes($q['issues'], 'INV-1'), 'legacy warnings');
    // The snapshotted INV-2 of the same retailer keeps its frozen name.
    same('SAMPLE GANESH TRADERS', rowsOf(CaSalesExportService::prepare('2026-09-05', '2026-09-05', null), 'INV-2')[0]['cells']['party_name'], 'new invoice frozen');
    Database::run("UPDATE retailers SET shop_name = 'SAMPLE GANESH TRADERS' WHERE id = :id", ['id' => CAX_R1]);
    Database::run("DELETE FROM audit_logs WHERE id = :id", ['id' => caxUuid('audit-r1')]);
});
check('buyer: legacy unregistered party with no address and formula-like text', function () use ($p) {
    $c = rowsOf($p, 'INV-5')[0]['cells'];
    same([null, '=SAMPLE+FORMULA STORE', null, null, null, '2026-09-12'], [$c['gstin'], $c['party_name'], $c['add1'], $c['city'], $c['pin_code'], $c['invoice_date']], 'cells');
    same(['ADDRESS_MISSING', 'GSTIN_MISSING', 'HSN_MISSING', 'INVOICE_DATE_TIMEZONE', 'LEGACY_NO_BUYER_SNAPSHOT'], issueCodes($p['issues'], 'INV-5'), 'issues');
});

check('buyer: legacy invoice whose stored time was not UTC (session-zone default) is flagged, not rewritten', function () use ($inv) {
    // INV-1 stored 2026-08-31 19:00 as if UTC; a dispatch at 13:30 UTC means it was stored as IST wall time.
    Database::run("UPDATE orders SET dispatched_at = '2026-08-31 13:30:00' WHERE id = :o", ['o' => $inv['INV-1']['orderId']]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-01', null);
    ok(in_array('LEGACY_TIMESTAMP_NOT_UTC', issueCodes($q['issues'], 'INV-1'), true), 'not flagged');
    same('2026-09-01', rowsOf($q, 'INV-1')[0]['cells']['invoice_date'], 'stored value not reinterpreted');
    Database::run("UPDATE orders SET dispatched_at = '2026-08-31 19:00:00' WHERE id = :o", ['o' => $inv['INV-1']['orderId']]);
    ok(!in_array('LEGACY_TIMESTAMP_NOT_UTC', issueCodes(CaSalesExportService::prepare('2026-09-01', '2026-09-01', null)['issues'], 'INV-1'), true), 'false positive when times agree');
    Database::run('UPDATE orders SET dispatched_at = NULL WHERE id = :o', ['o' => $inv['INV-1']['orderId']]);
});

// ---- India business date --------------------------------------------------------
check('date: snapshot business date at 23:59:59 / 00:00 / 05:29:59 / 05:30 IST', function () use ($inv) {
    $dates = [];
    foreach (['INV-D1', 'INV-D2', 'INV-D3', 'INV-D4'] as $no) {
        $dates[$no] = InvoiceIssueSnapshot::find(CAX_TENANT_A, $inv[$no]['invoiceId'])['invoice_business_date'];
    }
    same(['INV-D1' => '2026-10-14', 'INV-D2' => '2026-10-15', 'INV-D3' => '2026-10-15', 'INV-D4' => '2026-10-15'], $dates, 'business dates');
});
check('date: range filter uses the same India-date convention as the snapshot', function () {
    same(['INV-D1'], array_column(CaSalesExportService::prepare('2026-10-14', '2026-10-14', null)['invoices'], 'invoiceNumber'), '14 Oct');
    $q = CaSalesExportService::prepare('2026-10-15', '2026-10-15', null);
    same(['INV-D2', 'INV-D3', 'INV-D4'], array_column($q['invoices'], 'invoiceNumber'), '15 Oct');
    same(['2026-10-15'], array_values(array_unique(array_map(static fn (array $r) => $r['cells']['invoice_date'], $q['rows']))), 'exported date = snapshot date');
    same([], array_values(array_filter($q['issues'], static fn (array $i) => $i['code'] === 'INVOICE_DATE_TIMEZONE')), 'no timezone warning on snapshotted invoices');
});
check('date: a snapshot date that disagrees with the stored timestamp is a blocking error', function () use ($inv) {
    $id = $inv['INV-D4']['invoiceId'];
    Database::run("UPDATE invoice_issue_snapshots SET invoice_business_date = '2026-10-16' WHERE invoice_id = :i", ['i' => $id]);
    $q = CaSalesExportService::prepare('2026-10-15', '2026-10-15', null);
    Database::run("UPDATE invoice_issue_snapshots SET invoice_business_date = '2026-10-15' WHERE invoice_id = :i", ['i' => $id]);
    same(['SNAPSHOT_DATE_INCONSISTENT'], issueCodes($q['issues'], 'INV-D4'), 'flagged');
});

// ---- Validation -------------------------------------------------------------
check('validation: missing recorded IGST is a blocking error and is never filled in', function () use ($p) {
    same(['IGST_AMOUNT_MISSING', 'TAX_AMOUNT_UNEXPECTED'], issueCodes($p['issues'], 'INV-8'), 'issues');
    same('0.00', rowsOf($p, 'INV-8')[0]['cells']['igst_amt'], 'exported as recorded, not recalculated (18.00)');
});
check('validation: lines not matching the frozen invoice, and an invalid GSTIN, are blocking errors with reasons', function () use ($p) {
    $e = array_values(array_filter($p['issues'], static fn (array $i): bool => $i['invoiceNumber'] === 'INV-6' && $i['severity'] === 'error'));
    same(['LINES_DIFFER_FROM_INVOICE'], array_column($e, 'code'), 'INV-6');
    ok(str_contains($e[0]['message'], 'TAXABLE lines 400.00 vs invoice 500.00'), 'reason text');
    same(['GSTIN_INVALID', 'LEGACY_NO_BUYER_SNAPSHOT'], issueCodes($p['issues'], 'INV-7'), 'INV-7 (no pcode check any more)');
});
check('validation: inconsistent tax split is a blocking error', function () use ($inv) {
    $id = $inv['INV-1']['orderId'];
    Database::run('UPDATE order_items SET cgst_amount = 0, sgst_amount = 0, igst_amount = 180 WHERE order_id = :o', ['o' => $id]);
    Database::run('UPDATE invoices SET cgst_amount = 0, sgst_amount = 0, igst_amount = 180 WHERE order_id = :o', ['o' => $id]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-01', null);
    Database::run('UPDATE order_items SET cgst_amount = 90, sgst_amount = 90, igst_amount = 0 WHERE order_id = :o', ['o' => $id]);
    Database::run('UPDATE invoices SET cgst_amount = 90, sgst_amount = 90, igst_amount = 0 WHERE order_id = :o', ['o' => $id]);
    ok(in_array('TAX_SPLIT_INCONSISTENT', issueCodes($q['issues'], 'INV-1'), true), 'not flagged');
});

// ---- Payments / history values ------------------------------------------------------
check('history: current prices, payments, pending cheques and credit notes never change exported values', function () use ($p, $inv) {
    Database::insert('products', ['id' => caxUuid('product-SAMPLE ITEM A'), 'tenant_id' => CAX_TENANT_A, 'name' => 'RENAMED', 'retailer_price' => '999.00', 'tax_rate' => '28.00']);
    Database::insert('delivery_collections', ['id' => caxUuid('cheque-3'), 'tenant_id' => CAX_TENANT_A, 'order_id' => $inv['INV-3']['orderId'], 'method' => 'CHEQUE', 'amount' => '2993.00', 'status' => 'CHEQUE_PENDING']);
    Database::insert('payments', ['id' => caxUuid('pay-1'), 'tenant_id' => CAX_TENANT_A, 'order_id' => $inv['INV-1']['orderId'], 'retailer_id' => CAX_R1, 'amount' => '500.00', 'method' => 'CASH']);
    Database::run("UPDATE orders SET payment_status = 'PARTIAL', paid_amount = 500 WHERE id = :o", ['o' => $inv['INV-1']['orderId']]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_R1);
    same(['1180.00', '1403.00'], [rowsOf($q, 'INV-1')[0]['cells']['total_value'], rowsOf($q, 'INV-2')[0]['cells']['total_value']], 'unpaid/partly paid and paid at full value');
    same('3993.00', rowsOf(CaSalesExportService::prepare('2026-09-06', '2026-09-06', null), 'INV-3')[0]['cells']['total_value'], 'pending cheque irrelevant');
    ok(!in_array('CN-1', array_map(static fn (array $r) => $r['cells']['invoice_number'], $q['rows']), true), 'credit note exported');
});

// ---- Input validation ---------------------------------------------------------------
check('input: bad dates, reversed range, over a year and a foreign retailer are rejected', function () {
    throwsHttp(fn () => CaSalesExportService::prepare('2026-13-01', '2026-09-30', null), 422);
    throwsHttp(fn () => CaSalesExportService::prepare('2026-09-30', '2026-09-01', null), 422);
    throwsHttp(fn () => CaSalesExportService::prepare('2025-01-01', '2026-09-30', null), 422);
    throwsHttp(fn () => CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_RB), 422);
});

// ---- An old-profile batch generated before the update ------------------------------------
$oldBytes = CaSalesExportWorkbook::build(
    array_map(static fn (string $h, int $i): array => ['header' => $h, 'key' => "k$i", 'type' => 'text'],
        $v1 = ['GSTIN/UIN of Recipient', 'Party Name', 'pcode', 'Add1', 'City', 'Pin_Code', 'P.O. Ddate', 'Invoice Number', 'Invoice date',
            'Total Invoice Value', 'stock item name', 'Stock Item Gst Rate', 'Qty', 'Unit', 'Item Rate', 'Taxable Value', 'IGST Rate',
            'CGST Rate', 'CGST Amt', 'SGST Rate', 'SGST Amt', 'Rounded off'], array_keys($v1)),
    [['cells' => ['k0' => 'OLD-ROW', 'k7' => 'INV-1']]]
);
$oldBatchId = caxUuid('old-batch');
Database::insert('ca_export_batches', [
    'id' => $oldBatchId, 'tenant_id' => CAX_TENANT_A, 'batch_number' => 1, 'profile_version' => V1_VERSION,
    'date_from' => '2026-09-01', 'date_to' => '2026-09-01', 'invoice_count' => 1, 'line_count' => 1,
    'total_invoice_value' => '1180.00', 'total_taxable_value' => '1000.00', 'file_name' => 'CA_Sales_Export_B0001_old.xlsx',
    'file_sha256' => hash('sha256', $oldBytes), 'file_bytes' => strlen($oldBytes), 'file_content' => $oldBytes,
    'issues_json' => null, 'overlap_json' => null, 'generated_by_user_id' => CAX_ADMIN_A, 'generated_at' => '2026-10-04 10:00:00',
]);
Database::insert('ca_export_batch_invoices', ['batch_id' => $oldBatchId, 'tenant_id' => CAX_TENANT_A, 'invoice_id' => $inv['INV-1']['invoiceId'], 'invoice_number' => 'INV-1']);

// ---- Generation, workbook, history ---------------------------------------------
check('generate: refused while invoices have blocking errors', function () {
    throwsHttp(fn () => CaSalesExportService::generate('2026-09-01', '2026-09-30', null, false, true), 422);
    same('1', (string) Database::scalar('SELECT COUNT(*) FROM ca_export_batches'), 'only the old batch');
});
check('generate: overlap with the old v1 batch requires acknowledgement', function () {
    throwsHttp(fn () => CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, false), 422);
});

$batch = null;
check('generate: leaving out blocked invoices stores batch B0002 under profile v2', function () use (&$batch) {
    $batch = CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true);
    same([2, 4, 7, 'GENERATED', 'ca-sales-v2;cols=21;inv=first_row'], [$batch['batchNumber'], $batch['invoiceCount'], $batch['lineCount'], $batch['importStatus'], $batch['profileVersion']], 'batch');
    $excluded = array_column($batch['excluded'], 'code', 'invoiceNumber');
    ksort($excluded);
    same(['INV-4' => 'ORDER_CANCELLED', 'INV-6' => 'BLOCKING_ERRORS', 'INV-7' => 'BLOCKING_ERRORS', 'INV-8' => 'BLOCKING_ERRORS'], $excluded, 'exclusions');
    same('6688.00', $batch['totalInvoiceValue'], 'total');
    same(1, $batch['overlapCount'], 'INV-1 overlaps the old batch');
});
check('workbook: one sheet "Sales Import", exact 21-column header row A..U, header + 7 rows, nothing else', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    same(1, $s->getParent()->getSheetCount(), 'sheets');
    same('Sales Import', $s->getTitle(), 'sheet name');
    same('U', $s->getHighestColumn(), 'highest column');
    same(8, $s->getHighestRow(), 'rows');
    same(V2_HEADERS, $s->rangeToArray('A1:U1', null, false, false)[0], 'header row');
    same(null, $s->getCell('V1')->getValue(), 'no trailing column');
});
check('workbook: text identifiers, numeric amounts/rates/qty, real dates, 2-dp amount display, Unicode intact', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    foreach (['A', 'B', 'C', 'D', 'E', 'F', 'I', 'L'] as $col) {
        same(DataType::TYPE_STRING, $s->getCell("{$col}2")->getDataType(), "{$col}2 type");
    }
    foreach (['G', 'H', 'J', 'K', 'M', 'N', 'O', 'P', 'Q', 'R', 'S', 'T', 'U'] as $col) {
        same(DataType::TYPE_NUMERIC, $s->getCell("{$col}2")->getDataType(), "{$col}2 type");
    }
    same('411026', $s->getCell('E2')->getValue(), 'PIN as text');
    same('dd-mmm-yy', $s->getStyle('G2')->getNumberFormat()->getFormatCode(), 'date format');
    same('2026-09-01', ExcelDate::excelToDateTimeObject($s->getCell('G2')->getValue())->format('Y-m-d'), 'India date of INV-1');
    foreach (['H', 'M', 'N', 'P', 'R', 'T', 'U'] as $col) {
        same('0.00', $s->getStyle("{$col}2")->getNumberFormat()->getFormatCode(), "{$col} amount format");
    }
    same('साखर ५० किलो (SAMPLE)', $s->getCell('I3')->getValue(), 'Devanagari item');
    same([418.28, 190.8], [(float) $s->getCell('P6')->getValue(), (float) $s->getCell('P7')->getValue()], 'IGST Amt cells');
    same([1403.0, null, null], [(float) $s->getCell('H3')->getValue(), $s->getCell('H4')->getValue(), $s->getCell('H5')->getValue()], 'total once');
    same([0.17, null], [(float) $s->getCell('U6')->getValue(), $s->getCell('U7')->getValue()], 'rounding once');
});
check('workbook: per-invoice reconciliation from the cells — sum(taxable + IGST + CGST + SGST) + Rounded off = Total', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    $byInvoice = [];
    for ($r = 2; $r <= $s->getHighestRow(); $r++) {
        $no = (string) $s->getCell("F$r")->getValue();
        $byInvoice[$no] ??= ['sum' => '0', 'total' => null, 'round' => '0'];
        foreach (['N', 'P', 'R', 'T'] as $col) {
            $byInvoice[$no]['sum'] = bcadd($byInvoice[$no]['sum'], sprintf('%.2f', (float) $s->getCell("$col$r")->getValue()), 2);
        }
        if ($s->getCell("H$r")->getValue() !== null) {
            ok($byInvoice[$no]['total'] === null, "$no total written twice");
            $byInvoice[$no]['total'] = sprintf('%.2f', (float) $s->getCell("H$r")->getValue());
            $byInvoice[$no]['round'] = sprintf('%.2f', (float) $s->getCell("U$r")->getValue());
        }
    }
    same(['INV-1', 'INV-2', 'INV-3', 'INV-5'], array_keys($byInvoice), 'invoices');
    foreach ($byInvoice as $no => $x) {
        same($x['total'], bcadd($x['sum'], $x['round'], 2), "$no reconciles");
    }
});
check('workbook: no formulas anywhere; formula-like text stored literally with quote prefix', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    foreach ($s->getRowIterator() as $row) {
        foreach ($row->getCellIterator() as $cell) {
            ok($cell->getDataType() !== DataType::TYPE_FORMULA, 'formula at ' . $cell->getCoordinate());
        }
    }
    same('=SAMPLE+FORMULA STORE', $s->getCell('B8')->getValue(), 'literal');
    same(true, $s->getStyle('B8')->getQuotePrefix(), 'quote prefix');
    same('-SAMPLE DASH ITEM', $s->getCell('I8')->getValue(), 'item literal');
});
check('history: the old 22-column v1 batch still downloads its original bytes and shows its original version', function () use ($oldBatchId, $oldBytes) {
    $f = CaSalesExportService::file($oldBatchId);
    same(hash('sha256', $oldBytes), hash('sha256', $f['content']), 'old bytes');
    $s = openXlsx($f['content'])->getActiveSheet();
    same('V', $s->getHighestColumn(), 'still 22 columns');
    same('P.O. Ddate', $s->getCell('G1')->getValue(), 'old layout not regenerated');
    $versions = array_column(CaSalesExportService::history(), 'profileVersion', 'batchLabel');
    same(['B0002' => 'ca-sales-v2;cols=21;inv=first_row', 'B0001' => V1_VERSION], $versions, 'history versions');
});
check('history: v2 re-download is byte-identical and unaffected by later data changes', function () use (&$batch) {
    Database::run("UPDATE retailers SET shop_name = 'SAMPLE CHANGED AGAIN' WHERE id = :id", ['id' => CAX_R3]);
    same($batch['fileSha256'], hash('sha256', CaSalesExportService::file($batch['id'])['content']), 'sha');
    Database::run("UPDATE retailers SET shop_name = '=SAMPLE+FORMULA STORE' WHERE id = :id", ['id' => CAX_R3]);
});
check('import status: downloading changes nothing; CA confirmation is separate and one-time', function () use (&$batch) {
    CaSalesExportService::file($batch['id']);
    same('GENERATED', CaSalesExportService::history()[0]['importStatus'], 'after download');
    $c = CaSalesExportService::confirmImported($batch['id'], 'CA test import OK');
    same(['CA_CONFIRMED_IMPORTED', 'Sample Admin A'], [$c['importStatus'], $c['caConfirmedBy']], 'confirmed');
    throwsHttp(fn () => CaSalesExportService::confirmImported($batch['id'], null), 409);
});
check('read-only: export never wrote to invoices, order lines, payments or credit notes', function () {
    same('14', (string) Database::scalar('SELECT COUNT(*) FROM invoices'), 'invoice count (9 + 4 boundary + tenant B)');
    same('0', (string) Database::scalar("SELECT COUNT(*) FROM invoices WHERE invoice_number = 'INV-3' AND (igst_amount <> 609.08 OR total_amount <> 3993.00)"), 'INV-3 header');
    same('3', (string) Database::scalar('SELECT COUNT(*) FROM payments'), 'payments');
    same('1', (string) Database::scalar('SELECT COUNT(*) FROM credit_notes'), 'credit notes');
});

// ---- Tenant isolation ---------------------------------------------------------
check('tenant isolation: tenant B sees only its own invoices, no tenant A batches or snapshots', function () use (&$batch, $inv) {
    caxSetAdmin(CAX_TENANT_B);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-30', null);
    same(['INV-B1'], array_column($q['invoices'], 'invoiceNumber'), 'invoices');
    same([], CaSalesExportService::history(), 'history');
    same(null, InvoiceIssueSnapshot::find(CAX_TENANT_B, $inv['INV-3']['invoiceId']), 'snapshot not visible across tenants');
    throwsHttp(fn () => CaSalesExportService::file($batch['id']), 404);
    throwsHttp(fn () => CaSalesExportService::confirmImported($batch['id'], null), 404);
    caxSetAdmin();
});

// ---- Real HTTP over the real routes.php --------------------------------------------
const CAX_PORT = 8147;
$server = proc_open(sprintf('exec php -S 127.0.0.1:%d %s', CAX_PORT, escapeshellarg(__DIR__ . '/test_ca_sales_export_router.php')),
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', CAX_PORT) === false; $i++) {
    usleep(100000);
}

function http(string $method, string $path, ?string $role, string $tenant = CAX_TENANT_A, ?array $body = null): array
{
    $headers = ['Content-Type: application/json'];
    if ($role !== null) {
        $headers[] = "X-Test-Role: $role";
        $headers[] = "X-Test-Tenant: $tenant";
        $headers[] = 'X-Test-User: ' . ($tenant === CAX_TENANT_A ? CAX_ADMIN_A : CAX_ADMIN_B);
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true,
        'content' => $body === null ? '' : json_encode($body)]]);
    // Headers via the stream's metadata: works on PHP 8.2 (production) and 8.4+ (where $http_response_header is deprecated).
    $fp = fopen('http://127.0.0.1:' . CAX_PORT . $path, 'rb', false, $ctx);
    $responseHeaders = $fp === false ? [] : (stream_get_meta_data($fp)['wrapper_data'] ?? []);
    $content = $fp === false ? '' : (string) stream_get_contents($fp);
    if ($fp !== false) {
        fclose($fp);
    }
    preg_match('#HTTP/\S+ (\d+)#', $responseHeaders[0] ?? '', $m);
    $hdrs = [];
    foreach ($responseHeaders as $h) {
        if (str_contains($h, ':')) {
            [$k, $v] = explode(':', $h, 2);
            $hdrs[strtolower(trim($k))] = trim($v);
        }
    }

    return ['status' => (int) ($m[1] ?? 0), 'body' => $content, 'headers' => $hdrs];
}

$routes = [
    ['GET', '/ca-export/sales/profile'],
    ['GET', '/ca-export/sales/preview?from=2026-09-01&to=2026-09-30'],
    ['GET', '/ca-export/sales/batches'],
    ['POST', '/ca-export/sales/batches'],
    ['GET', '/ca-export/sales/batches/%s/download.xlsx'],
    ['POST', '/ca-export/sales/batches/%s/confirm-import'],
];

check('http: every route refuses an anonymous request (401)', function () use ($routes, &$batch) {
    foreach ($routes as [$m, $path]) {
        same(401, http($m, sprintf($path, $batch['id']), null)['status'], "$m $path");
    }
});
check('http: every route refuses Sales Executive, Retailer and Driver (403)', function () use ($routes, &$batch) {
    foreach (['SALES_EXECUTIVE', 'RETAILER', 'DRIVER'] as $role) {
        foreach ($routes as [$m, $path]) {
            same(403, http($m, sprintf($path, $batch['id']), $role)['status'], "$role $m $path");
        }
    }
});
check('http: Super Admin preview returns the 21-column profile, issues with invoice numbers, and notices', function () {
    $r = http('GET', '/ca-export/sales/preview?from=2026-09-01&to=2026-09-30', 'SUPER_ADMIN');
    same(200, $r['status'], 'status');
    $d = json_decode($r['body'], true)['data'];
    same(V2_HEADERS, array_column($d['profile']['columns'], 'header'), 'columns');
    same(10, $d['summary']['lineCount'], 'lines');
    same(3, $d['summary']['blockedInvoiceCount'], 'blocked');
    ok(count(array_filter($d['issues'], static fn (array $i) => $i['invoiceNumber'] === 'INV-8' && $i['code'] === 'IGST_AMOUNT_MISSING')) === 1, 'INV-8 issue');
    ok(in_array('buyer_snapshot', array_column($d['notices'], 'key'), true), 'buyer notice');
});
check('http: Super Admin downloads stored original files (v2 and old v1) with checksums', function () use (&$batch, $oldBatchId, $oldBytes) {
    $r = http('GET', "/ca-export/sales/batches/{$batch['id']}/download.xlsx", 'SUPER_ADMIN');
    same(200, $r['status'], 'status');
    same('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $r['headers']['content-type'] ?? null, 'type');
    same($batch['fileSha256'], hash('sha256', $r['body']), 'v2 bytes');
    same(hash('sha256', $oldBytes), hash('sha256', http('GET', "/ca-export/sales/batches/$oldBatchId/download.xlsx", 'SUPER_ADMIN')['body']), 'v1 bytes');
});
check('http: tenant B admin cannot download or confirm a tenant A batch (404)', function () use (&$batch) {
    same(404, http('GET', "/ca-export/sales/batches/{$batch['id']}/download.xlsx", 'SUPER_ADMIN', CAX_TENANT_B)['status'], 'download');
    same(404, http('POST', "/ca-export/sales/batches/{$batch['id']}/confirm-import", 'SUPER_ADMIN', CAX_TENANT_B, [])['status'], 'confirm');
});
check('http: generate over HTTP needs explicit exclusion and overlap acknowledgement', function () {
    $base = ['from' => '2026-09-01', 'to' => '2026-09-30'];
    same(422, http('POST', '/ca-export/sales/batches', 'SUPER_ADMIN', CAX_TENANT_A, $base)['status'], 'blocked');
    same(422, http('POST', '/ca-export/sales/batches', 'SUPER_ADMIN', CAX_TENANT_A, $base + ['excludeBlocked' => true])['status'], 'overlap');
    $r = http('POST', '/ca-export/sales/batches', 'SUPER_ADMIN', CAX_TENANT_A, $base + ['excludeBlocked' => true, 'acknowledgeOverlap' => true]);
    same(201, $r['status'], 'created');
    same(3, json_decode($r['body'], true)['data']['batchNumber'], 'batch number');
});

// ---- Invoices already in Tally through the Tally agent (2026-11-22) ------------------------------------------------
$agentJob = static function (string $type, string $invoiceId, string $status, string $tenant = CAX_TENANT_A): void {
    Database::insert('tally_sync_jobs', ['id' => caxUuid("tally-$type-$invoiceId"), 'tenant_id' => $tenant, 'entity_type' => $type,
        'entity_key' => $invoiceId, 'label' => "SAMPLE $type", 'priority' => 50, 'status' => $status,
        'synced_at' => $status === 'SYNCED' ? '2026-09-20 10:00:00' : null, 'created_at' => '2026-09-19 10:00:00', 'updated_at' => '2026-09-19 10:00:00']);
};
check('tally agent: invoices the agent posted, or has queued, are listed — never skipped, cancelled-in-Tally or other-tenant ones', function () use ($inv, $agentJob) {
    $agentJob('SALES_INVOICE', $inv['INV-1']['invoiceId'], 'SYNCED');
    $agentJob('SALES_INVOICE', $inv['INV-3']['invoiceId'], 'PENDING');
    $agentJob('SALES_INVOICE', $inv['INV-2']['invoiceId'], 'SKIPPED');
    $agentJob('SALES_INVOICE', $inv['INV-5']['invoiceId'], 'SYNCED');
    $agentJob('SALES_INVOICE_CANCEL', $inv['INV-5']['invoiceId'], 'SYNCED');
    $agentJob('SALES_INVOICE', $inv['INV-6']['invoiceId'], 'FAILED');
    $agentJob('SALES_INVOICE', $inv['INV-B1']['invoiceId'], 'SYNCED', CAX_TENANT_B);
    $listed = array_map(static fn (array $t): array => [$t['invoiceNumber'], $t['state'], $t['at']],
        CaSalesExportService::preview('2026-09-01', '2026-09-30', null)['tallyAgent']);
    same([['INV-1', 'IN_TALLY', '2026-09-20 10:00:00.000'], ['INV-3', 'QUEUED', '2026-09-19 10:00:00.000'], ['INV-6', 'QUEUED', '2026-09-19 10:00:00.000']],
        $listed, 'listed');
    caxSetAdmin(CAX_TENANT_B);
    try {
        same(['INV-B1'], array_column(CaSalesExportService::preview('2026-09-01', '2026-09-30', null)['tallyAgent'], 'invoiceNumber'),
            'tenant B sees only its own agent invoice, never tenant A\'s');
    } finally {
        caxSetAdmin();
    }
});
check('tally agent: generating needs its own acknowledgement (blocked invoices left out are not counted); batch and audit log record it', function () {
    $e = throwsHttp(fn () => CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true), 422);
    ok(isset($e->details['acknowledgeTallyAgent']), 'error on its own field');
    ok(str_starts_with($e->getMessage(), '2 invoice(s) are already in Tally'), 'INV-1 and INV-3 counted, blocked INV-6 left out: ' . $e->getMessage());
    $b = CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true, true);
    same([4, 2, 'ca-sales-v2;cols=21;inv=first_row'], [$b['batchNumber'], $b['tallyAgentCount'], $b['profileVersion']], 'batch');
    ok(str_contains((string) Database::scalar('SELECT description FROM audit_logs WHERE entity_id = :id', ['id' => $b['id']]),
        '2 already in Tally or queued for the Tally agent, acknowledged'), 'audited');
    same(2, CaSalesExportService::history()[0]['tallyAgentCount'], 'shown in history');
    same(0, array_values(array_filter(CaSalesExportService::history(), static fn (array $h): bool => $h['batchLabel'] === 'B0002'))[0]['tallyAgentCount'], 'older batch unaffected');
});
check('http: preview lists agent invoices; generate refuses without acknowledgeTallyAgent and accepts it', function () {
    $d = json_decode(http('GET', '/ca-export/sales/preview?from=2026-09-01&to=2026-09-30', 'SUPER_ADMIN')['body'], true)['data'];
    same(['INV-1', 'INV-3', 'INV-6'], array_column($d['tallyAgent'], 'invoiceNumber'), 'preview');
    $base = ['from' => '2026-09-01', 'to' => '2026-09-30', 'excludeBlocked' => true, 'acknowledgeOverlap' => true];
    $refused = http('POST', '/ca-export/sales/batches', 'SUPER_ADMIN', CAX_TENANT_A, $base);
    same(422, $refused['status'], 'refused');
    ok(isset(json_decode($refused['body'], true)['error']['details']['acknowledgeTallyAgent']), 'field');
    $r = http('POST', '/ca-export/sales/batches', 'SUPER_ADMIN', CAX_TENANT_A, $base + ['acknowledgeTallyAgent' => true]);
    same([201, 5, 2], [$r['status'], json_decode($r['body'], true)['data']['batchNumber'], json_decode($r['body'], true)['data']['tallyAgentCount']], 'created');
});

proc_terminate($server);

check('tally agent: without the agent tables (migration not applied) the export works exactly as before', function () {
    Database::run('DROP TABLE tally_sync_job_deps');
    Database::run('DROP TABLE tally_sync_jobs');
    Database::run('DROP TABLE tally_agent_tokens');
    same([], CaSalesExportService::preview('2026-09-01', '2026-09-30', null)['tallyAgent'], 'nothing listed');
    $b = CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true);
    same([6, 0], [$b['batchNumber'], $b['tallyAgentCount']], 'generated without the agent acknowledgement');
    same(['issues', 'excluded'], array_keys(json_decode((string) Database::scalar('SELECT issues_json FROM ca_export_batches WHERE id = :id', ['id' => $b['id']]), true)),
        'stored batch shape unchanged');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
