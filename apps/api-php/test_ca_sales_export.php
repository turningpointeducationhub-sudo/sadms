<?php declare(strict_types=1);

/**
 * CA / Tally sales export — the CA's 44-column SALES IMPORT template (profile ca-sales-v5; headers in row 1, columns
 * with no SADMS value left empty): service, issue-time buyer snapshot, India business dates, workbook round-trip, history
 * (incl. old-profile v1, v2, v3 and v4 batches), tenant isolation and real-HTTP access. All data is synthetic (test_ca_sales_export_bootstrap.php).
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

/** A cell with no value: absent, or present only for the template's styling. Checked without getCell() creating it. */
function noValue(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $s, string $ref): bool
{
    return !$s->cellExists($ref) || $s->getCell($ref)->getValue() === null;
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

/** "SALES IMPORT (3).csv" header row: 44 columns A..AR — 35 named (A..AI), then 9 unnamed (its sample rows are not used). */
const V5_HEADERS = ['GSTIN/UIN of Recipient', 'Party Name', 'pcode', 'Add1', 'Add2', 'Add3', 'City', 'Pin_Code', 'P.O. No.',
    'P.O. Ddate', 'Invoice Number', 'Invoice date', 'Total Invoice Value', 'Place Of Supply (State)', 'GST State Code',
    'Reverse Charge', 'Invoice Type', 'E-Commerce GSTIN', 'Cess Amount', 'stock item name', 'Stock Item Gst Rate', 'Qty', 'Unit',
    'Item Rate', 'Discount', 'Taxable Value', 'HSN', 'IGST Rate', 'IGST Amt', 'CGST Rate', 'CGST Amt', 'SGST Rate', 'SGST Amt',
    'Rounded off', 'HSN DESC', '', '', '', '', '', '', '', '', ''];
const V5_VERSION = 'ca-sales-v5;cols=44;layout=ca-import;hdr=row1;inv=first_row';
/** Field key => v5 letter for every filled column. */
const V5_FILLED = ['gstin' => 'A', 'party_name' => 'B', 'add1' => 'D', 'city' => 'G', 'pin_code' => 'H', 'invoice_number' => 'K',
    'invoice_date' => 'L', 'total_value' => 'M', 'place_of_supply' => 'N', 'gst_state_code' => 'O', 'cess_amount' => 'S', 'item_name' => 'T',
    'item_gst_rate' => 'U', 'qty' => 'V', 'unit' => 'W', 'item_rate' => 'X', 'discount' => 'Y', 'taxable_value' => 'Z', 'hsn' => 'AA',
    'igst_rate' => 'AB', 'igst_amt' => 'AC', 'cgst_rate' => 'AD', 'cgst_amt' => 'AE', 'sgst_rate' => 'AF', 'sgst_amt' => 'AG', 'rounded_off' => 'AH'];
const BLANK_LETTERS = ['C', 'E', 'F', 'I', 'J', 'P', 'Q', 'R', 'AI', 'AJ', 'AK', 'AL', 'AM', 'AN', 'AO', 'AP', 'AQ', 'AR'];
/** The previous (v4) client final sheet: 29 named columns A..AC, row 1 empty, headers in row 2. */
const V4_HEADERS = ['N of Recipient', 'Party Name', 'Add1', 'Add2', 'Add3', 'City', 'Pin_Code', 'Invoice Number', 'Invoice date',
    'Total Invoice Value', 'Place Of Supply (State)', 'GST State Code', 'Reverse Charge', 'Invoice Type', 'E-Commerce GSTIN',
    'Cess Amount', 'stock item name', 'Qty', 'Unit', 'Item Rate', 'Taxable Value', 'HSN', 'IGST Rate', 'IGST Amt', 'CGST Rate',
    'CGST Amt', 'SGST Rate', 'SGST Amt', 'Rounded off'];
const V4_VERSION = 'ca-sales-v4;cols=29;layout=ca-final;hdr=row2;inv=first_row';
/** The v3 44-column template (same CSV, headers row 1, fewer filled columns). */
const V3_HEADERS = V5_HEADERS;
const V3_VERSION = 'ca-sales-v3;cols=44;layout=ca-template;inv=first_row';
const V2_HEADERS = ['GSTIN/UIN of Recipient', 'Party Name', 'Add1', 'City', 'Pin_Code', 'Invoice Number', 'Invoice date',
    'Total Invoice Value', 'stock item name', 'Stock Item Gst Rate', 'Qty', 'Unit', 'Item Rate', 'Taxable Value', 'IGST Rate',
    'IGST Amt', 'CGST Rate', 'CGST Amt', 'SGST Rate', 'SGST Amt', 'Rounded off'];
const V2_VERSION = 'ca-sales-v2;cols=21;inv=first_row';
const V1_VERSION = 'ca-sales-v1;cols=22;po=col10;inv=first_row;provisional';

function lettersAtoAR(): array
{
    return [...range('A', 'Z'), ...array_map(static fn (string $l): string => "A$l", range('A', 'R'))];
}

// ---- Column contract --------------------------------------------------------
check('contract: exactly the 44 SALES IMPORT headers A..AR (35 named + 9 unnamed), exact spelling, in template order', function () {
    same(V5_HEADERS, CaSalesExportProfile::headers(), 'headers');
    $cols = CaSalesExportProfile::columns();
    same(lettersAtoAR(), array_column($cols, 'letter'), 'letters');
    same(range(1, 44), array_column($cols, 'original'), 'template column numbers');
    same(44, count(array_unique(array_column($cols, 'key'))), 'unique keys');
    same(['GSTIN/UIN of Recipient', 'HSN DESC', ''], [$cols[0]['header'], $cols[34]['header'], $cols[35]['header']], 'A, AI, AJ');
    foreach ($cols as $c) {
        ok($c['source'] !== '', "{$c['key']} has no documented source");
    }
});
check('contract: filled columns sit at their template letters with explicit types; the rest are blank', function () {
    $byKey = array_column(CaSalesExportProfile::columns(), null, 'key');
    foreach (V5_FILLED as $key => $letter) {
        same($letter, $byKey[$key]['letter'], "$key letter");
        ok($byKey[$key]['type'] !== 'blank', "$key must be filled");
    }
    $blank = array_values(array_map(static fn (array $c): string => $c['letter'], array_filter($byKey, static fn (array $c): bool => $c['type'] === 'blank')));
    same(BLANK_LETTERS, $blank, 'blank columns');
    same(['L' => 'date', 'M' => 'number', 'S' => 'number', 'U' => 'number', 'Y' => 'number', 'AH' => 'number', 'K' => 'text', 'H' => 'code', 'O' => 'code', 'AA' => 'code'],
        ['L' => $byKey['invoice_date']['type'], 'M' => $byKey['total_value']['type'], 'S' => $byKey['cess_amount']['type'], 'U' => $byKey['item_gst_rate']['type'],
            'Y' => $byKey['discount']['type'], 'AH' => $byKey['rounded_off']['type'], 'K' => $byKey['invoice_number']['type'], 'H' => $byKey['pin_code']['type'],
            'O' => $byKey['gst_state_code']['type'], 'AA' => $byKey['hsn']['type']], 'types');
});
check('contract: blank columns are null on every row even where related data exists (address line 2, retailer code)', function () {
    $p = CaSalesExportService::prepare('2026-09-01', '2026-09-30', null);
    $blankKeys = array_column(array_filter(CaSalesExportProfile::columns(), static fn (array $c): bool => $c['type'] === 'blank'), 'key');
    same(18, count($blankKeys), 'blank count');
    foreach ($p['rows'] as $r) {
        same(array_column(CaSalesExportProfile::columns(), 'key'), array_keys($r['cells']), 'cell order = profile order');
        foreach ($blankKeys as $k) {
            same(null, $r['cells'][$k], "{$r['cells']['invoice_number']} $k");
        }
    }
    ok((int) Database::scalar("SELECT COUNT(*) FROM retailer_addresses WHERE address_line2 IS NOT NULL AND address_line2 <> ''") > 0, 'fixture has address line 2');
    ok((int) Database::scalar("SELECT COUNT(*) FROM retailers WHERE code IS NOT NULL AND code <> ''") > 0, 'fixture has a SADMS retailer code');
    $codes = array_unique(array_column($p['issues'], 'code'));
    ok(!in_array('PO_DATE_NOT_RECORDED', $codes, true) && !in_array('PARTY_CODE_MISSING', $codes, true) && !in_array('IGST_AMOUNT_NOT_EXPORTED', $codes, true), 'retired warnings still emitted');
});
check('contract: profile is versioned v5 and fits ca_export_batches.profile_version (VARCHAR(60)); headers in row 1', function () {
    same(V5_VERSION, CaSalesExportProfile::version(), 'version');
    ok(strlen(CaSalesExportProfile::version()) <= 60, 'version longer than the column');
    same(1, CaSalesExportProfile::HEADER_ROW, 'headers in row 1 as in the CSV');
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
    same(['1403', null, null], array_column(array_column($rows, 'cells'), 'total_value'), 'total once');
    same(['0', null, null], array_column(array_column($rows, 'cells'), 'rounded_off'), 'round-off once (genuine zero)');
    $c = $rows[2]['cells'];
    same(['0', '0', '2.5', '2.5', '2.5', '2.5'], [$c['igst_rate'], $c['igst_amt'], $c['cgst_rate'], $c['cgst_amt'], $c['sgst_rate'], $c['sgst_amt']], '5% line');
    same(['SAMPLE ITEM D', '4', 'NOS', '25', '100'], [$c['item_name'], $c['qty'], $c['unit'], $c['item_rate'], $c['taxable_value']], 'line values');
    foreach ($rows as $r) {
        same(['INV-2', 'SAMPLE GANESH TRADERS', 'Maharashtra', '27'], [$r['cells']['invoice_number'], $r['cells']['party_name'], $r['cells']['place_of_supply'], $r['cells']['gst_state_code']], 'invoice identity on every row');
    }
});
check('values: recorded IGST amounts exported per line (418.28 + 190.80 = invoice IGST 609.08), CGST/SGST zero', function () use ($p) {
    $rows = rowsOf($p, 'INV-3');
    same(['418.28', '190.8'], array_column(array_column($rows, 'cells'), 'igst_amt'), 'IGST Amt');
    same(['18', '0', '0', '0', '0'], [$rows[0]['cells']['igst_rate'], $rows[0]['cells']['cgst_rate'], $rows[0]['cells']['cgst_amt'], $rows[0]['cells']['sgst_rate'], $rows[0]['cells']['sgst_amt']], 'inter-state split');
    same(['3993', '0.17'], [$rows[0]['cells']['total_value'], $rows[0]['cells']['rounded_off']], 'header values');
    same([null, null], [$rows[1]['cells']['total_value'], $rows[1]['cells']['rounded_off']], 'second row blank');
    same([], issueCodes($p['issues'], 'INV-3'), 'no warnings on a clean new inter-state invoice');
});
check('values: discounted and GST-inclusive stored prices exported as stored (Item Rate = unit price, Taxable = stored)', function () use ($p) {
    $rows = rowsOf($p, 'INV-2');
    same(['200', '5', '900'], [$rows[0]['cells']['item_rate'], $rows[0]['cells']['qty'], $rows[0]['cells']['taxable_value']], 'discounted line');
    same(['118', '2', '200'], [$rows[1]['cells']['item_rate'], $rows[1]['cells']['qty'], $rows[1]['cells']['taxable_value']], 'inclusive line');
    same(['325', '2323.75'], [rowsOf($p, 'INV-3')[0]['cells']['item_rate'], rowsOf($p, 'INV-3')[0]['cells']['taxable_value']], 'inter-state discounted line');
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

check('values: HSN as captured on the order line, kept as text (leading zero); missing HSN is empty, not 0', function () use ($p) {
    same(['87169090', '87169090', '07139010'], array_column(array_column(rowsOf($p, 'INV-2'), 'cells'), 'hsn'), 'INV-2 HSN');
    same(null, rowsOf($p, 'INV-5')[0]['cells']['hsn'], 'INV-5 has no HSN');
    ok(in_array('HSN_MISSING', issueCodes($p['issues'], 'INV-5'), true), 'HSN_MISSING still reported');
});
check('values: GST State Code = frozen invoice place of supply; Place Of Supply (State) = its state name', function () use ($p) {
    same(['Maharashtra', '27'], [rowsOf($p, 'INV-1')[0]['cells']['place_of_supply'], rowsOf($p, 'INV-1')[0]['cells']['gst_state_code']], 'intra-state');
    same(['Karnataka', '29'], [rowsOf($p, 'INV-3')[1]['cells']['place_of_supply'], rowsOf($p, 'INV-3')[1]['cells']['gst_state_code']], 'inter-state, second row too');
    same(['Jammu and Kashmir', 'Ladakh', null, null, null, null], [CaSalesExportProfile::gstStateName('01'), CaSalesExportProfile::gstStateName('38'),
        CaSalesExportProfile::gstStateName('28'), CaSalesExportProfile::gstStateName('99'), CaSalesExportProfile::gstStateName(''), CaSalesExportProfile::gstStateName(null)], 'lookup');
});
check('values: missing or unknown place of supply leaves only that cell empty and is warned, never blocked or excluded', function () use ($inv) {
    $id = $inv['INV-1']['invoiceId'];
    Database::run('UPDATE invoices SET place_of_supply = NULL WHERE id = :i', ['i' => $id]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-01', null);
    same([null, null, 'INV-1'], [rowsOf($q, 'INV-1')[0]['cells']['place_of_supply'], rowsOf($q, 'INV-1')[0]['cells']['gst_state_code'], rowsOf($q, 'INV-1')[0]['cells']['invoice_number']], 'missing');
    ok(in_array('PLACE_OF_SUPPLY_MISSING', issueCodes($q['issues'], 'INV-1'), true), 'missing warned');
    Database::run("UPDATE invoices SET place_of_supply = '99' WHERE id = :i", ['i' => $id]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-01', null);
    same([null, '99'], [rowsOf($q, 'INV-1')[0]['cells']['place_of_supply'], rowsOf($q, 'INV-1')[0]['cells']['gst_state_code']], 'unknown code kept, name empty');
    $w = array_values(array_filter($q['issues'], static fn (array $i): bool => $i['code'] === 'PLACE_OF_SUPPLY_STATE_UNKNOWN'));
    same([['INV-1', 'warning']], array_map(static fn (array $i): array => [$i['invoiceNumber'], $i['severity']], $w), 'unknown warned, not an error');
    same(['INV-1'], array_column($q['invoices'], 'invoiceNumber'), 'still included');
    Database::run("UPDATE invoices SET place_of_supply = '27' WHERE id = :i", ['i' => $id]);
});
check('values: genuine zeros stay 0.00 (IGST on intra-state, zero round-off); a missing GSTIN is null, not 0, "-" or ""', function () use ($p) {
    $c = rowsOf($p, 'INV-1')[0]['cells'];
    same(['0', '0', '0', '0'], [$c['igst_rate'], $c['igst_amt'], $c['rounded_off'], $c['cess_amount']], 'zeros');
    $c = rowsOf($p, 'INV-5')[0]['cells'];
    same([null, null, null, null], [$c['gstin'], $c['add1'], $c['city'], $c['pin_code']], 'missing values');
    foreach ($p['rows'] as $r) {
        foreach ($r['cells'] as $k => $v) {
            ok($v === null || (trim($v) !== '' && !in_array($v, ['-', 'N/A', 'NA'], true)), "{$r['cells']['invoice_number']} $k placeholder " . var_export($v, true));
        }
    }
});
check('values: Marathi party name and Marathi item names preserved byte-for-byte', function () {
    Database::run("UPDATE retailers SET shop_name = 'गणेश किराणा भांडार (SAMPLE)' WHERE id = :id", ['id' => CAX_R3]);
    $q = CaSalesExportService::prepare('2026-09-12', '2026-09-12', null);
    same('गणेश किराणा भांडार (SAMPLE)', rowsOf($q, 'INV-5')[0]['cells']['party_name'], 'party');
    $s = openXlsx(CaSalesExportWorkbook::build(CaSalesExportProfile::columns(), $q['rows']))->getActiveSheet();
    same('गणेश किराणा भांडार (SAMPLE)', $s->getCell('B2')->getValue(), 'workbook party (data starts row 2)');
    Database::run("UPDATE retailers SET shop_name = '=SAMPLE+FORMULA STORE' WHERE id = :id", ['id' => CAX_R3]);
});

check('values: Stock Item Gst Rate = the GST rate recorded on each line (not the product\'s current rate)', function () use ($p) {
    same(['18', '18', '5'], array_column(array_column(rowsOf($p, 'INV-2'), 'cells'), 'item_gst_rate'), 'INV-2');
    same(['18', '18'], array_column(array_column(rowsOf($p, 'INV-3'), 'cells'), 'item_gst_rate'), 'INV-3 inter-state');
    same('12', rowsOf($p, 'INV-5')[0]['cells']['item_gst_rate'], 'INV-5');
});
check('values: Discount = the recorded line discount PERCENTAGE (10, 28.5), genuine 0 kept; never the amount', function () use ($p) {
    same(['10', '0', '0'], array_column(array_column(rowsOf($p, 'INV-2'), 'cells'), 'discount'), 'INV-2 (amount 100.00 is not exported)');
    same(['28.5', '0'], array_column(array_column(rowsOf($p, 'INV-3'), 'cells'), 'discount'), 'INV-3 (as the CA sample: 10 x 325 less 28.5 % = 2323.75)');
    foreach ($p['rows'] as $r) {
        ok(!in_array('DISCOUNT_PERCENT_INCONSISTENT', issueCodes($p['issues'], $r['cells']['invoice_number']), true), 'no discount warning on consistent lines');
    }
});
check('values: a stored discount amount that does not match the recorded % leaves Discount empty with a warning; nothing else changes', function () use ($inv) {
    $o = $inv['INV-2']['orderId'];
    $before = CaSalesExportService::prepare('2026-09-05', '2026-09-05', null);
    Database::run("UPDATE order_items SET discount_percent = 5.00 WHERE order_id = :o AND product_name = 'साखर ५० किलो (SAMPLE)'", ['o' => $o]);
    $q = CaSalesExportService::prepare('2026-09-05', '2026-09-05', null);
    Database::run("UPDATE order_items SET discount_percent = 10.00 WHERE order_id = :o AND product_name = 'साखर ५० किलो (SAMPLE)'", ['o' => $o]);
    same([null, '0', '0'], array_column(array_column(rowsOf($q, 'INV-2'), 'cells'), 'discount'), 'only that cell empty');
    $w = array_values(array_filter($q['issues'], static fn (array $i): bool => $i['code'] === 'DISCOUNT_PERCENT_INCONSISTENT'));
    same([['INV-2', 'warning']], array_map(static fn (array $i): array => [$i['invoiceNumber'], $i['severity']], $w), 'warned, not blocked');
    ok(str_starts_with($w[0]['message'], '1 line(s)'), 'message');
    $strip = static fn (array $rows): array => array_map(static function (array $r): array { unset($r['cells']['discount']); return $r; }, $rows);
    same($strip($before['rows']), $strip($q['rows']), 'every other value unchanged (taxable, tax, totals)');
    same(array_column($before['invoices'], 'invoiceNumber'), array_column($q['invoices'], 'invoiceNumber'), 'same invoices');
});
check('values: a recorded 0 % GST line exports 0 rates and 0 amounts, with no tax warning', function () use ($inv) {
    $o = $inv['INV-5']['orderId'];
    $line = Database::selectOne('SELECT tax_rate, cgst_amount, sgst_amount, line_total FROM order_items WHERE order_id = :o', ['o' => $o]);
    $head = Database::selectOne('SELECT cgst_amount, sgst_amount, total_amount FROM invoices WHERE order_id = :o', ['o' => $o]);
    Database::run('UPDATE order_items SET tax_rate = 0, cgst_amount = 0, sgst_amount = 0, line_total = 100 WHERE order_id = :o', ['o' => $o]);
    Database::run('UPDATE invoices SET cgst_amount = 0, sgst_amount = 0, total_amount = 100 WHERE order_id = :o', ['o' => $o]);
    $q = CaSalesExportService::prepare('2026-09-12', '2026-09-12', null);
    Database::run('UPDATE order_items SET tax_rate = :r, cgst_amount = :c, sgst_amount = :s, line_total = :t WHERE order_id = :o',
        ['r' => $line['tax_rate'], 'c' => $line['cgst_amount'], 's' => $line['sgst_amount'], 't' => $line['line_total'], 'o' => $o]);
    Database::run('UPDATE invoices SET cgst_amount = :c, sgst_amount = :s, total_amount = :t WHERE order_id = :o',
        ['c' => $head['cgst_amount'], 's' => $head['sgst_amount'], 't' => $head['total_amount'], 'o' => $o]);
    $c = rowsOf($q, 'INV-5')[0]['cells'];
    same(['0', '0', '0', '0', '0', '0', '0', '100', '100'], [$c['item_gst_rate'], $c['igst_rate'], $c['igst_amt'], $c['cgst_rate'], $c['cgst_amt'], $c['sgst_rate'], $c['sgst_amt'], $c['taxable_value'], $c['total_value']], '0 % line');
    $codes = issueCodes($q['issues'], 'INV-5');
    ok(!in_array('TAX_AMOUNT_UNEXPECTED', $codes, true) && !in_array('CGST_SGST_AMOUNT_MISSING', $codes, true), 'no tax warning: ' . implode(',', $codes));
});
check('values: commas, double quotes and a leading-zero state code survive exactly (preview and workbook)', function () use ($inv) {
    $o = $inv['INV-5']['orderId'];
    Database::run("UPDATE retailers SET shop_name = 'SAMPLE \"STAR\" TRADERS, PUNE' WHERE id = :id", ['id' => CAX_R3]);
    Database::run("UPDATE order_items SET product_name = 'SAMPLE 1/2\" PIPE, 10 FT' WHERE order_id = :o", ['o' => $o]);
    Database::run("UPDATE invoices SET place_of_supply = '07' WHERE order_id = :o", ['o' => $o]);
    $q = CaSalesExportService::prepare('2026-09-12', '2026-09-12', null);
    $s = openXlsx(CaSalesExportWorkbook::build(CaSalesExportProfile::columns(), $q['rows']))->getActiveSheet();
    Database::run("UPDATE retailers SET shop_name = '=SAMPLE+FORMULA STORE' WHERE id = :id", ['id' => CAX_R3]);
    Database::run("UPDATE order_items SET product_name = '-SAMPLE DASH ITEM' WHERE order_id = :o", ['o' => $o]);
    Database::run("UPDATE invoices SET place_of_supply = '27' WHERE order_id = :o", ['o' => $o]);
    $c = rowsOf($q, 'INV-5')[0]['cells'];
    same(['SAMPLE "STAR" TRADERS, PUNE', 'SAMPLE 1/2" PIPE, 10 FT', '07', 'Delhi'], [$c['party_name'], $c['item_name'], $c['gst_state_code'], $c['place_of_supply']], 'cells');
    same(['SAMPLE "STAR" TRADERS, PUNE', 'SAMPLE 1/2" PIPE, 10 FT', '07', DataType::TYPE_STRING, 'Delhi'],
        [$s->getCell('B2')->getValue(), $s->getCell('T2')->getValue(), $s->getCell('O2')->getValue(), $s->getCell('O2')->getDataType(), $s->getCell('N2')->getValue()], 'workbook');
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
    same([null, '=SAMPLE+FORMULA STORE', null, null, null, '12-Sep-26'], [$c['gstin'], $c['party_name'], $c['add1'], $c['city'], $c['pin_code'], $c['invoice_date']], 'cells');
    same(['ADDRESS_MISSING', 'GSTIN_MISSING', 'HSN_MISSING', 'INVOICE_DATE_TIMEZONE', 'LEGACY_NO_BUYER_SNAPSHOT'], issueCodes($p['issues'], 'INV-5'), 'issues');
});

check('buyer: legacy invoice whose stored time was not UTC (session-zone default) is flagged, not rewritten', function () use ($inv) {
    // INV-1 stored 2026-08-31 19:00 as if UTC; a dispatch at 13:30 UTC means it was stored as IST wall time.
    Database::run("UPDATE orders SET dispatched_at = '2026-08-31 13:30:00' WHERE id = :o", ['o' => $inv['INV-1']['orderId']]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-01', null);
    ok(in_array('LEGACY_TIMESTAMP_NOT_UTC', issueCodes($q['issues'], 'INV-1'), true), 'not flagged');
    same('01-Sep-26', rowsOf($q, 'INV-1')[0]['cells']['invoice_date'], 'stored value not reinterpreted');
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
    same(['15-Oct-26'], array_values(array_unique(array_map(static fn (array $r) => $r['cells']['invoice_date'], $q['rows']))), 'exported date = snapshot date, as the sheet writes it');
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
    same('0', rowsOf($p, 'INV-8')[0]['cells']['igst_amt'], 'exported as recorded, not recalculated (18.00)');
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

check('validation: an invoice with non-zero cess stays a blocking error (cess validation unchanged); cess shown as recorded', function () use ($inv) {
    $o = $inv['INV-1']['orderId'];
    Database::run('UPDATE order_items SET cess_amount = 10 WHERE order_id = :o', ['o' => $o]);
    Database::run('UPDATE invoices SET cess_amount = 10, total_amount = 1190 WHERE order_id = :o', ['o' => $o]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-01', null);
    Database::run('UPDATE order_items SET cess_amount = 0 WHERE order_id = :o', ['o' => $o]);
    Database::run('UPDATE invoices SET cess_amount = 0, total_amount = 1180 WHERE order_id = :o', ['o' => $o]);
    $e = array_values(array_filter($q['issues'], static fn (array $i): bool => $i['code'] === 'CESS_NOT_EXPORTABLE'));
    same([['INV-1', 'error']], array_map(static fn (array $i): array => [$i['invoiceNumber'], $i['severity']], $e), 'blocked');
    same('10', rowsOf($q, 'INV-1')[0]['cells']['cess_amount'], 'recorded cess, not hidden');
});

// ---- Payments / history values ------------------------------------------------------
check('history: current prices, payments, pending cheques and credit notes never change exported values', function () use ($p, $inv) {
    Database::insert('products', ['id' => caxUuid('product-SAMPLE ITEM A'), 'tenant_id' => CAX_TENANT_A, 'name' => 'RENAMED', 'retailer_price' => '999.00', 'tax_rate' => '28.00']);
    Database::insert('delivery_collections', ['id' => caxUuid('cheque-3'), 'tenant_id' => CAX_TENANT_A, 'order_id' => $inv['INV-3']['orderId'], 'method' => 'CHEQUE', 'amount' => '2993.00', 'status' => 'CHEQUE_PENDING']);
    Database::insert('payments', ['id' => caxUuid('pay-1'), 'tenant_id' => CAX_TENANT_A, 'order_id' => $inv['INV-1']['orderId'], 'retailer_id' => CAX_R1, 'amount' => '500.00', 'method' => 'CASH']);
    Database::run("UPDATE orders SET payment_status = 'PARTIAL', paid_amount = 500 WHERE id = :o", ['o' => $inv['INV-1']['orderId']]);
    $q = CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_R1);
    same(['1180', '1403'], [rowsOf($q, 'INV-1')[0]['cells']['total_value'], rowsOf($q, 'INV-2')[0]['cells']['total_value']], 'unpaid/partly paid and paid at full value');
    same('3993', rowsOf(CaSalesExportService::prepare('2026-09-06', '2026-09-06', null), 'INV-3')[0]['cells']['total_value'], 'pending cheque irrelevant');
    ok(!in_array('CN-1', array_map(static fn (array $r) => $r['cells']['invoice_number'], $q['rows']), true), 'credit note exported');
});

check('rate mismatch: line saved at 18% while the product is now 5% gets a non-blocking warning; exported values unchanged', function () {
    $before = CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_R1);
    Database::insert('tax_rates', ['id' => caxUuid('tr-5'), 'tenant_id' => CAX_TENANT_A, 'name' => 'GST 5%', 'rate' => '5.00']);
    Database::insert('tax_rates', ['id' => caxUuid('tr-18'), 'tenant_id' => CAX_TENANT_A, 'name' => 'GST 18%', 'rate' => '18.00']);
    $pid = caxUuid('product-SAMPLE ITEM A');
    if (Database::scalar('SELECT COUNT(*) FROM products WHERE id = :id', ['id' => $pid]) === '0') {
        Database::insert('products', ['id' => $pid, 'tenant_id' => CAX_TENANT_A, 'name' => 'SAMPLE ITEM A']);
    }
    Database::run('UPDATE products SET tax_rate_id = :tr WHERE id = :id', ['tr' => caxUuid('tr-5'), 'id' => $pid]);
    $after = CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_R1);
    $w = array_values(array_filter($after['issues'], static fn (array $i) => $i['invoiceNumber'] === 'INV-1' && $i['code'] === 'RATE_DIFFERS_FROM_CURRENT_PRODUCT'));
    same(1, count($w), 'one warning on INV-1');
    same('warning', $w[0]['severity'], 'non-blocking');
    ok(str_contains($w[0]['message'], 'SAMPLE ITEM A saved 18% vs current 5%') && str_contains($w[0]['message'], 'not proof that the invoice is wrong'), 'message: ' . $w[0]['message']);
    same($before['rows'], $after['rows'], 'exported rows unchanged');
    same($before['totals'], $after['totals'], 'totals unchanged');
    same(count(array_filter($before['issues'], fn ($i) => $i['severity'] === 'error')), count(array_filter($after['issues'], fn ($i) => $i['severity'] === 'error')), 'no new blocking errors');
    // Same rate -> no warning.
    Database::run('UPDATE products SET tax_rate_id = :tr WHERE id = :id', ['tr' => caxUuid('tr-18'), 'id' => $pid]);
    ok(!in_array('RATE_DIFFERS_FROM_CURRENT_PRODUCT', array_column(CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_R1)['issues'], 'code'), true), 'no warning when rates match');
    Database::run('UPDATE products SET tax_rate_id = NULL WHERE id = :id', ['id' => $pid]);
});

// ---- Input validation ---------------------------------------------------------------
check('input: bad dates, reversed range, over a year and a foreign retailer are rejected', function () {
    throwsHttp(fn () => CaSalesExportService::prepare('2026-13-01', '2026-09-30', null), 422);
    throwsHttp(fn () => CaSalesExportService::prepare('2026-09-30', '2026-09-01', null), 422);
    throwsHttp(fn () => CaSalesExportService::prepare('2025-01-01', '2026-09-30', null), 422);
    throwsHttp(fn () => CaSalesExportService::prepare('2026-09-01', '2026-09-30', CAX_RB), 422);
});

// ---- An old-profile batch generated before the update ------------------------------------
/** A file in the OLD layout (headers row 1, data row 2) — what releases before v4 stored; the v4 builder no longer writes it. */
function oldLayoutBytes(array $columns, array $rows): string
{
    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $book->getActiveSheet();
    foreach ($columns as $c => $column) {
        if ($column['header'] !== '') {
            $sheet->getCell([$c + 1, 1])->setValueExplicit($column['header'], DataType::TYPE_STRING);
        }
    }
    foreach ($rows as $i => $row) {
        foreach ($columns as $c => $column) {
            if (($row['cells'][$column['key']] ?? null) !== null) {
                $sheet->getCell([$c + 1, $i + 2])->setValueExplicit($row['cells'][$column['key']], DataType::TYPE_STRING);
            }
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'caold');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}
$oldBytes = oldLayoutBytes(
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

// A v2 (21-column A..U) batch, as generated by the deployed release before the template layout.
$v2Bytes = oldLayoutBytes(
    array_map(static fn (string $h, int $i): array => ['header' => $h, 'key' => "k$i", 'type' => 'text'], V2_HEADERS, array_keys(V2_HEADERS)),
    [['cells' => ['k1' => 'V2-PARTY', 'k5' => 'INV-1']]]
);
$v2BatchId = caxUuid('v2-batch');
Database::insert('ca_export_batches', [
    'id' => $v2BatchId, 'tenant_id' => CAX_TENANT_A, 'batch_number' => 2, 'profile_version' => V2_VERSION,
    'date_from' => '2026-09-01', 'date_to' => '2026-09-01', 'invoice_count' => 1, 'line_count' => 1,
    'total_invoice_value' => '1180.00', 'total_taxable_value' => '1000.00', 'file_name' => 'CA_Sales_Export_B0002_v2.xlsx',
    'file_sha256' => hash('sha256', $v2Bytes), 'file_bytes' => strlen($v2Bytes), 'file_content' => $v2Bytes,
    'issues_json' => null, 'overlap_json' => null, 'generated_by_user_id' => CAX_ADMIN_A, 'generated_at' => '2026-10-05 10:00:00',
]);
Database::insert('ca_export_batch_invoices', ['batch_id' => $v2BatchId, 'tenant_id' => CAX_TENANT_A, 'invoice_id' => $inv['INV-1']['invoiceId'], 'invoice_number' => 'INV-1']);

// A v3 (44-column A..AR, fewer filled columns) batch, as generated by the deployed P27 release.
$v3Bytes = oldLayoutBytes(
    array_map(static fn (string $h, int $i): array => ['header' => $h, 'key' => "k$i", 'type' => 'text'], V3_HEADERS, array_keys(V3_HEADERS)),
    [['cells' => ['k1' => 'V3-PARTY', 'k10' => 'INV-1']]]
);
$v3BatchId = caxUuid('v3-batch');
Database::insert('ca_export_batches', [
    'id' => $v3BatchId, 'tenant_id' => CAX_TENANT_A, 'batch_number' => 3, 'profile_version' => V3_VERSION,
    'date_from' => '2026-09-01', 'date_to' => '2026-09-01', 'invoice_count' => 1, 'line_count' => 1,
    'total_invoice_value' => '1180.00', 'total_taxable_value' => '1000.00', 'file_name' => 'CA_Sales_Export_B0003_2026-09-01_to_2026-09-01.xlsx',
    'file_sha256' => hash('sha256', $v3Bytes), 'file_bytes' => strlen($v3Bytes), 'file_content' => $v3Bytes,
    'issues_json' => null, 'overlap_json' => null, 'generated_by_user_id' => CAX_ADMIN_A, 'generated_at' => '2026-10-13 10:00:00',
]);
Database::insert('ca_export_batch_invoices', ['batch_id' => $v3BatchId, 'tenant_id' => CAX_TENANT_A, 'invoice_id' => $inv['INV-1']['invoiceId'], 'invoice_number' => 'INV-1']);

// A v4 (29-column A..AC, row 1 empty, headers in row 2) batch, as generated by the deployed P33 release.
function v4LayoutBytes(array $headers, array $cells): string
{
    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $book->getActiveSheet()->setTitle('Sheet 1');
    foreach ($headers as $c => $h) {
        $sheet->getCell([$c + 1, 2])->setValueExplicit($h, DataType::TYPE_STRING);
    }
    foreach ($cells as $c => $v) {
        $sheet->getCell([$c + 1, 3])->setValueExplicit($v, DataType::TYPE_STRING);
    }
    $path = tempnam(sys_get_temp_dir(), 'cav4');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}
$v4Bytes = v4LayoutBytes(V4_HEADERS, [1 => 'V4-PARTY', 7 => 'INV-1']);
$v4BatchId = caxUuid('v4-batch');
Database::insert('ca_export_batches', [
    'id' => $v4BatchId, 'tenant_id' => CAX_TENANT_A, 'batch_number' => 4, 'profile_version' => V4_VERSION,
    'date_from' => '2026-09-01', 'date_to' => '2026-09-01', 'invoice_count' => 1, 'line_count' => 1,
    'total_invoice_value' => '1180.00', 'total_taxable_value' => '1000.00', 'file_name' => 'CA_Sales_Export_B0004_2026-09-01_to_2026-09-01.xlsx',
    'file_sha256' => hash('sha256', $v4Bytes), 'file_bytes' => strlen($v4Bytes), 'file_content' => $v4Bytes,
    'issues_json' => null, 'overlap_json' => null, 'generated_by_user_id' => CAX_ADMIN_A, 'generated_at' => '2026-10-27 10:00:00',
]);
Database::insert('ca_export_batch_invoices', ['batch_id' => $v4BatchId, 'tenant_id' => CAX_TENANT_A, 'invoice_id' => $inv['INV-1']['invoiceId'], 'invoice_number' => 'INV-1']);

// ---- Generation, workbook, history ---------------------------------------------
check('generate: refused while invoices have blocking errors', function () {
    throwsHttp(fn () => CaSalesExportService::generate('2026-09-01', '2026-09-30', null, false, true), 422);
    same('4', (string) Database::scalar('SELECT COUNT(*) FROM ca_export_batches'), 'only the old batches');
});
check('generate: overlap with the old v1/v2/v3/v4 batches requires acknowledgement', function () {
    throwsHttp(fn () => CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, false), 422);
});

$batch = null;
check('generate: leaving out blocked invoices stores batch B0005 under profile v5', function () use (&$batch) {
    $batch = CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true);
    same([5, 4, 7, 'GENERATED', V5_VERSION], [$batch['batchNumber'], $batch['invoiceCount'], $batch['lineCount'], $batch['importStatus'], $batch['profileVersion']], 'batch');
    $excluded = array_column($batch['excluded'], 'code', 'invoiceNumber');
    ksort($excluded);
    same(['INV-4' => 'ORDER_CANCELLED', 'INV-6' => 'BLOCKING_ERRORS', 'INV-7' => 'BLOCKING_ERRORS', 'INV-8' => 'BLOCKING_ERRORS'], $excluded, 'exclusions');
    same('6688.00', $batch['totalInvoiceValue'], 'total');
    same(1, $batch['overlapCount'], 'INV-1 (in all four old batches) is one overlapping invoice');
});
check('workbook: one sheet, exact 44-column header row 1 A..AR (AJ..AR no value), 7 data rows from row 2, nothing else', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    same(1, $s->getParent()->getSheetCount(), 'sheets');
    same('Sheet 1', $s->getTitle(), 'sheet name (kept from v4; the CSV has none)');
    same(8, $s->getHighestRow(), 'rows: header + 7 (no sample, separator or column-number rows)');
    foreach (lettersAtoAR() as $i => $col) {
        if ($i < 35) {
            same(DataType::TYPE_STRING, $s->getCell("{$col}1")->getDataType(), "{$col}1 header type");
        } else {
            ok($s->cellExists("{$col}1") && $s->getCell("{$col}1")->getValue() === null, "{$col}1 unnamed: a styled cell with no value");
        }
    }
    same(V5_HEADERS, array_map(static fn ($v): string => (string) $v, $s->rangeToArray('A1:AR1', null, false, false)[0]), 'header row 1');
    same(array_fill(0, 9, null), array_slice($s->rangeToArray('A1:AR1', null, false, false)[0], 35), 'AJ1..AR1 hold no value (not "" or " ")');
    same('AR', $s->getHighestColumn(), 'columns run to AR');
    ok(!$s->cellExists('AS1') && !$s->cellExists('AS2'), 'nothing beyond AR');
    for ($r = 2; $r <= 8; $r++) {
        ok($s->cellExists("AR$r"), "row $r spans A..AR");
    }
});
check('workbook: presentation kept from v4 — widths by field, row heights, fonts, borders, alignment, gridlines, frozen header row/column A', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    $widths = ['A' => 19.8359, 'B' => 36.7109, 'D' => 47.9922, 'E' => 44.8828, 'G' => 22.9766, 'T' => 38.3125];
    foreach (lettersAtoAR() as $col) {
        same($widths[$col] ?? 16.3516, $s->getColumnDimension($col)->getWidth(), "$col width");
    }
    same([26.55, 13.35, 13.35], [$s->getRowDimension(1)->getRowHeight(), $s->getRowDimension(2)->getRowHeight(), $s->getRowDimension(8)->getRowHeight()], 'row heights');
    same([false, 'B2'], [$s->getShowGridlines(), $s->getFreezePane()], 'gridlines off, header row and column A frozen');
    $pm = $s->getPageMargins();
    same([0.5, 0.5, 0.75, 0.75, 0.277778, 0.277778, 'portrait', 72, '&C&"Helvetica Neue,Regular"&12&K000000&P', 19.9],
        [$pm->getLeft(), $pm->getRight(), $pm->getTop(), $pm->getBottom(), $pm->getHeader(), $pm->getFooter(), $s->getPageSetup()->getOrientation(),
            $s->getPageSetup()->getScale(), $s->getHeaderFooter()->getOddFooter(), $s->getDefaultRowDimension()->getRowHeight()], 'print setup and footer');
    $h = $s->getStyle('D1');
    same(['Times Roman', 11.0, true, 'FFDD0706', '@', 'left', 'bottom', true], [$h->getFont()->getName(), (float) $h->getFont()->getSize(), $h->getFont()->getBold(),
        $h->getFont()->getColor()->getARGB(), $h->getNumberFormat()->getFormatCode(), $h->getAlignment()->getHorizontal(), $h->getAlignment()->getVertical(),
        $h->getAlignment()->getWrapText()], 'header style');
    same(['Times Roman', true, 'FFDD0706'], [$s->getStyle('AJ1')->getFont()->getName(), $s->getStyle('AJ1')->getFont()->getBold(), $s->getStyle('AJ1')->getFont()->getColor()->getARGB()], 'unnamed header cell styled like the others');
    same(['FF3F3F3F', 'FF3F3F3F'], [$s->getStyle('A1')->getBorders()->getRight()->getColor()->getARGB(), $s->getStyle('B2')->getBorders()->getLeft()->getColor()->getARGB()], 'darker line between A and B');
    $t = $s->getStyle('D2');
    same(['Times Roman', 11.0, false, '@', 'left', 'bottom', 'FFA5A5A5'], [$t->getFont()->getName(), (float) $t->getFont()->getSize(), $t->getFont()->getBold(),
        $t->getNumberFormat()->getFormatCode(), $t->getAlignment()->getHorizontal(), $t->getAlignment()->getVertical(), $t->getBorders()->getBottom()->getColor()->getARGB()], 'text cell style');
    $n = $s->getStyle('Z2');
    same(['Times Roman', 11.0, 'General'], [$n->getFont()->getName(), (float) $n->getFont()->getSize(), $n->getNumberFormat()->getFormatCode()], 'number cell style');
    $d = $s->getStyle('L2');
    same(['@', 'right'], [$d->getNumberFormat()->getFormatCode(), $d->getAlignment()->getHorizontal()], 'date cell: text, right-aligned');
    $b = $s->getStyle('E2');
    same(['Helvetica Neue', 10.0, 'General', 'FFA5A5A5'], [$b->getFont()->getName(), (float) $b->getFont()->getSize(), $b->getNumberFormat()->getFormatCode(), $b->getBorders()->getTop()->getColor()->getARGB()], 'blank cell style');
});
check('workbook: every blank template column (incl. the 9 unnamed) has no value on any data row (no empty strings, no zeros)', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    for ($r = 2; $r <= 8; $r++) {
        foreach (BLANK_LETTERS as $col) {
            ok(noValue($s, "$col$r"), "$col$r has a value");
        }
    }
});
check('workbook: missing optional values have no value; genuine zeros are numeric 0', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    // Row 8 = INV-5: unregistered, no delivery address, no HSN.
    foreach (['A', 'D', 'G', 'H', 'AA'] as $col) {
        ok(noValue($s, "{$col}8"), "{$col}8 should be blank");
    }
    same(['INV-5', 'Maharashtra', 27], [$s->getCell('K8')->getValue(), $s->getCell('N8')->getValue(), $s->getCell('O8')->getValue()], 'rest of the row present');
    foreach (['AB2', 'AC2', 'AH2', 'AH3', 'S2', 'S8', 'Y2', 'Y4', 'Y8'] as $ref) {
        same([DataType::TYPE_NUMERIC, 0.0], [$s->getCell($ref)->getDataType(), (float) $s->getCell($ref)->getValue()], "$ref zero");
        ok($s->getCell($ref)->getValue() !== null, "$ref present");
    }
});
check('workbook: representations — text identifiers, General numbers, PIN/state code/HSN numeric unless a leading zero, date text "01-Sep-26"', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    foreach (['A', 'B', 'D', 'G', 'K', 'L', 'N', 'T', 'W'] as $col) {
        same(DataType::TYPE_STRING, $s->getCell("{$col}2")->getDataType(), "{$col}2 type");
    }
    foreach (['H', 'M', 'O', 'S', 'U', 'V', 'X', 'Y', 'Z', 'AA', 'AB', 'AC', 'AD', 'AE', 'AF', 'AG', 'AH'] as $col) {
        same(DataType::TYPE_NUMERIC, $s->getCell("{$col}2")->getDataType(), "{$col}2 type");
        same('General', $s->getStyle("{$col}2")->getNumberFormat()->getFormatCode(), "{$col}2 General");
    }
    same([411026, 27, 87169090], [$s->getCell('H2')->getValue(), $s->getCell('O2')->getValue(), $s->getCell('AA2')->getValue()], 'PIN, state code, HSN numeric');
    same([DataType::TYPE_STRING, '07139010', '@'], [$s->getCell('AA5')->getDataType(), $s->getCell('AA5')->getValue(), $s->getStyle('AA5')->getNumberFormat()->getFormatCode()], 'leading-zero HSN kept as text');
    same(['01-Sep-26', '05-Sep-26'], [$s->getCell('L2')->getValue(), $s->getCell('L3')->getValue()], 'date text like the CSV\'s "21-Nov-25"');
    same('साखर ५० किलो (SAMPLE)', $s->getCell('T3')->getValue(), 'Devanagari item');
    same([18.0, 18.0, 5.0], [(float) $s->getCell('U3')->getValue(), (float) $s->getCell('U4')->getValue(), (float) $s->getCell('U5')->getValue()], 'Stock Item Gst Rate');
    same([10.0, 0.0, 28.5, 0.0], [(float) $s->getCell('Y3')->getValue(), (float) $s->getCell('Y4')->getValue(), (float) $s->getCell('Y6')->getValue(), (float) $s->getCell('Y7')->getValue()], 'Discount %');
    same([418.28, 190.8], [(float) $s->getCell('AC6')->getValue(), (float) $s->getCell('AC7')->getValue()], 'IGST Amt cells');
    same(['Karnataka', 29], [$s->getCell('N7')->getValue(), $s->getCell('O7')->getValue()], 'inter-state place of supply');
    same([1403.0, null, null], [(float) $s->getCell('M3')->getValue(), $s->getCell('M4')->getValue(), $s->getCell('M5')->getValue()], 'total once');
    same([0.17, null], [(float) $s->getCell('AH6')->getValue(), $s->getCell('AH7')->getValue()], 'rounding once');
    same([2.5, 2.5], [(float) $s->getCell('AD5')->getValue(), (float) $s->getCell('AF5')->getValue()], 'half rate');
});
check('workbook: identifier rule — numeric only when every digit survives', function () {
    same([true, true, false, false, false, false], [CaSalesExportWorkbook::isPlainNumber('411019'), CaSalesExportWorkbook::isPlainNumber('27'),
        CaSalesExportWorkbook::isPlainNumber('07'), CaSalesExportWorkbook::isPlainNumber('0713'), CaSalesExportWorkbook::isPlainNumber('4110 19'),
        CaSalesExportWorkbook::isPlainNumber('1234567890123456')], 'rule');
});
check('workbook: per-invoice reconciliation from the cells — sum(taxable + IGST + CGST + SGST + cess) + Rounded off = Total', function () use (&$batch) {
    $s = openXlsx(CaSalesExportService::file($batch['id'])['content'])->getActiveSheet();
    $byInvoice = [];
    for ($r = 2; $r <= $s->getHighestRow(); $r++) {
        $no = (string) $s->getCell("K$r")->getValue();
        $byInvoice[$no] ??= ['sum' => '0', 'total' => null, 'round' => '0'];
        foreach (['Z', 'AC', 'AE', 'AG', 'S'] as $col) {
            $byInvoice[$no]['sum'] = bcadd($byInvoice[$no]['sum'], sprintf('%.2f', (float) $s->getCell("$col$r")->getValue()), 2);
        }
        if ($s->getCell("M$r")->getValue() !== null) {
            ok($byInvoice[$no]['total'] === null, "$no total written twice");
            $byInvoice[$no]['total'] = sprintf('%.2f', (float) $s->getCell("M$r")->getValue());
            $byInvoice[$no]['round'] = sprintf('%.2f', (float) $s->getCell("AH$r")->getValue());
        }
    }
    same(['INV-1', 'INV-2', 'INV-3', 'INV-5'], array_keys($byInvoice), 'invoices');
    foreach ($byInvoice as $no => $x) {
        same($x['total'], bcadd($x['sum'], $x['round'], 2), "$no reconciles");
    }
});
check('workbook: a value accidentally present for a blank column is still never written', function () {
    $cols = CaSalesExportProfile::columns();
    $cells = array_fill_keys(array_column($cols, 'key'), '1');
    $s = openXlsx(CaSalesExportWorkbook::build($cols, [['cells' => $cells]]))->getActiveSheet();
    foreach (BLANK_LETTERS as $col) {
        ok(noValue($s, "{$col}2"), "{$col}2 written");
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
    same('-SAMPLE DASH ITEM', $s->getCell('T8')->getValue(), 'item literal');
});
check('history: the old 22-column v1 batch still downloads its original bytes and shows its original version', function () use ($oldBatchId, $oldBytes) {
    $f = CaSalesExportService::file($oldBatchId);
    same(hash('sha256', $oldBytes), hash('sha256', $f['content']), 'old bytes');
    $s = openXlsx($f['content'])->getActiveSheet();
    same('V', $s->getHighestColumn(), 'still 22 columns');
    same('P.O. Ddate', $s->getCell('G1')->getValue(), 'old layout not regenerated');
    $versions = array_column(CaSalesExportService::history(), 'profileVersion', 'batchLabel');
    same(['B0005' => V5_VERSION, 'B0004' => V4_VERSION, 'B0003' => V3_VERSION, 'B0002' => V2_VERSION, 'B0001' => V1_VERSION], $versions, 'history versions');
});
check('history: the 21-column v2 batch still downloads its original A..U bytes, not the template layout', function () use ($v2BatchId, $v2Bytes) {
    $f = CaSalesExportService::file($v2BatchId);
    same(hash('sha256', $v2Bytes), hash('sha256', $f['content']), 'v2 bytes');
    same('CA_Sales_Export_B0002_v2.xlsx', $f['fileName'], 'file name');
    $s = openXlsx($f['content'])->getActiveSheet();
    same(['U', V2_HEADERS], [$s->getHighestColumn(), $s->rangeToArray('A1:U1', null, false, false)[0]], 'v2 layout');
});
check('history: the 44-column v3 batch still downloads its original A..AR bytes, not regenerated as v5', function () use ($v3BatchId, $v3Bytes) {
    $f = CaSalesExportService::file($v3BatchId);
    same(hash('sha256', $v3Bytes), hash('sha256', $f['content']), 'v3 bytes');
    same('CA_Sales_Export_B0003_2026-09-01_to_2026-09-01.xlsx', $f['fileName'], 'file name');
    $s = openXlsx($f['content'])->getActiveSheet();
    same(['GSTIN/UIN of Recipient', 'pcode', 'HSN DESC'], [$s->getCell('A1')->getValue(), $s->getCell('C1')->getValue(), $s->getCell('AI1')->getValue()], 'v3 layout');
});
check('history: the 29-column v4 batch still downloads its original bytes (row 1 empty, headers row 2), not regenerated as v5', function () use ($v4BatchId, $v4Bytes) {
    $f = CaSalesExportService::file($v4BatchId);
    same(hash('sha256', $v4Bytes), hash('sha256', $f['content']), 'v4 bytes');
    same('CA_Sales_Export_B0004_2026-09-01_to_2026-09-01.xlsx', $f['fileName'], 'file name');
    $s = openXlsx($f['content'])->getActiveSheet();
    same([null, 'N of Recipient', 'AC'], [$s->cellExists('A1') ? $s->getCell('A1')->getValue() : null, $s->getCell('A2')->getValue(), $s->getHighestColumn()], 'v4 layout');
});
check('history: v5 re-download is byte-identical and unaffected by later data changes', function () use (&$batch) {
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
check('http: Super Admin preview returns the 44-column SALES IMPORT profile (the generator\'s), issues with invoice numbers, and notices', function () {
    $r = http('GET', '/ca-export/sales/preview?from=2026-09-01&to=2026-09-30', 'SUPER_ADMIN');
    same(200, $r['status'], 'status');
    $d = json_decode($r['body'], true)['data'];
    same(V5_HEADERS, array_column($d['profile']['columns'], 'header'), 'columns');
    same(CaSalesExportProfile::columns(), $d['profile']['columns'], 'preview profile = generator profile');
    same(V5_VERSION, $d['profile']['version'], 'version');
    same(array_column(CaSalesExportProfile::columns(), 'key'), array_keys($d['rows'][0]), 'preview row keys in template order');
    same([null, null, '87169090', '27', 'Maharashtra', '18', '0', null], [$d['rows'][0]['add2'], $d['rows'][0]['pcode'], $d['rows'][0]['hsn'], $d['rows'][0]['gst_state_code'],
        $d['rows'][0]['place_of_supply'], $d['rows'][0]['item_gst_rate'], $d['rows'][0]['discount'], $d['rows'][0]['unnamed_44']], 'preview cells');
    same(10, $d['summary']['lineCount'], 'lines');
    same(3, $d['summary']['blockedInvoiceCount'], 'blocked');
    ok(count(array_filter($d['issues'], static fn (array $i) => $i['invoiceNumber'] === 'INV-8' && $i['code'] === 'IGST_AMOUNT_MISSING')) === 1, 'INV-8 issue');
    ok(in_array('buyer_snapshot', array_column($d['notices'], 'key'), true), 'buyer notice');
});
check('http: Super Admin downloads stored original files (v5, old v4, v3, v2 and v1) with checksums', function () use (&$batch, $oldBatchId, $oldBytes, $v2BatchId, $v2Bytes, $v3BatchId, $v3Bytes, $v4BatchId, $v4Bytes) {
    $r = http('GET', "/ca-export/sales/batches/{$batch['id']}/download.xlsx", 'SUPER_ADMIN');
    same(200, $r['status'], 'status');
    same('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $r['headers']['content-type'] ?? null, 'type');
    same($batch['fileSha256'], hash('sha256', $r['body']), 'v5 bytes');
    same(hash('sha256', $v4Bytes), hash('sha256', http('GET', "/ca-export/sales/batches/$v4BatchId/download.xlsx", 'SUPER_ADMIN')['body']), 'v4 bytes');
    same(hash('sha256', $v3Bytes), hash('sha256', http('GET', "/ca-export/sales/batches/$v3BatchId/download.xlsx", 'SUPER_ADMIN')['body']), 'v3 bytes');
    same(hash('sha256', $v2Bytes), hash('sha256', http('GET', "/ca-export/sales/batches/$v2BatchId/download.xlsx", 'SUPER_ADMIN')['body']), 'v2 bytes');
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
    same([6, V5_VERSION], [json_decode($r['body'], true)['data']['batchNumber'], json_decode($r['body'], true)['data']['profileVersion']], 'batch number and version');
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
/** The number the next batch of tenant A gets (earlier checks create batches; their count is not this check's business). */
function caxNextBatch(): int
{
    return 1 + (int) Database::scalar('SELECT COALESCE(MAX(batch_number), 0) FROM ca_export_batches WHERE tenant_id = :t', ['t' => CAX_TENANT_A]);
}

check('tally agent: generating needs its own acknowledgement (blocked invoices left out are not counted); batch and audit log record it', function () {
    $e = throwsHttp(fn () => CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true), 422);
    ok(isset($e->details['acknowledgeTallyAgent']), 'error on its own field');
    ok(str_starts_with($e->getMessage(), '2 invoice(s) are already in Tally'), 'INV-1 and INV-3 counted, blocked INV-6 left out: ' . $e->getMessage());
    $next = caxNextBatch();
    $b = CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true, true);
    same([$next, 2, CaSalesExportProfile::VERSION], [$b['batchNumber'], $b['tallyAgentCount'], $b['profileVersion']], 'batch');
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
    $next = caxNextBatch();
    $r = http('POST', '/ca-export/sales/batches', 'SUPER_ADMIN', CAX_TENANT_A, $base + ['acknowledgeTallyAgent' => true]);
    same([201, $next, 2], [$r['status'], json_decode($r['body'], true)['data']['batchNumber'], json_decode($r['body'], true)['data']['tallyAgentCount']], 'created');
});

proc_terminate($server);

check('tally agent: without the agent tables (migration not applied) the export works exactly as before', function () {
    Database::run('DROP TABLE tally_sync_job_deps');
    Database::run('DROP TABLE tally_sync_jobs');
    Database::run('DROP TABLE tally_agent_tokens');
    same([], CaSalesExportService::preview('2026-09-01', '2026-09-30', null)['tallyAgent'], 'nothing listed');
    $next = caxNextBatch();
    $b = CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true);
    same([$next, 0], [$b['batchNumber'], $b['tallyAgentCount']], 'generated without the agent acknowledgement');
    same(['issues', 'excluded'], array_keys(json_decode((string) Database::scalar('SELECT issues_json FROM ca_export_batches WHERE id = :id', ['id' => $b['id']]), true)),
        'stored batch shape unchanged');
});

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
