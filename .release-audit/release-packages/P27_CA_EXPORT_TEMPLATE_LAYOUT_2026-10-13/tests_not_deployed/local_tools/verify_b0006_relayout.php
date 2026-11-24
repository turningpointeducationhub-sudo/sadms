<?php declare(strict_types=1);

/**
 * P27 — local verification of the CA template layout (profile v3) against the real batch B0006 (21-column v2 file).
 *
 * LOCAL ONLY. Reads the original B0006 workbook, re-lays its 1,895 rows out with the REAL v3 profile and the REAL
 * CaSalesExportWorkbook writer, then compares every original field with its mapped destination, checks every blank
 * column is truly empty, and reconciles invoice counts and totals. Part 2 stores the original B0006 bytes as a v2
 * batch in the throwaway test database (never production) and checks it re-downloads byte-identical while the
 * current profile is v3. Nothing is written to production and no production batch is created.
 *
 * Usage: php verify_b0006_relayout.php <api-php dir> <B0006.xlsx> <review-copy output .xlsx>
 */

[$_, $apiDir, $b0006Path, $outPath] = $argv + [null, null, null, null];
if ($apiDir === null || $b0006Path === null || $outPath === null) {
    fwrite(STDERR, "usage: php verify_b0006_relayout.php <api-php dir> <B0006.xlsx> <output.xlsx>\n");
    exit(2);
}

require $apiDir . '/test_ca_sales_export_bootstrap.php';
require_once $apiDir . '/vendor/autoload.php';

use App\Core\Database;
use App\Domain\CaSalesExportProfile;
use App\Domain\CaSalesExportService;
use App\Domain\CaSalesExportWorkbook;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

$pass = 0;
$fail = 0;
function check(string $label, callable $fn): void
{
    global $pass, $fail;
    try {
        $detail = $fn();
        echo "PASS: $label" . (is_string($detail) ? " — $detail" : '') . "\n";
        $pass++;
    } catch (\Throwable $e) {
        echo "FAIL: $label -- " . $e->getMessage() . "\n";
        $fail++;
    }
}
function ok(bool $c, string $m): void
{
    if (!$c) {
        throw new \RuntimeException($m);
    }
}
function load(string $path): \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
{
    return IOFactory::createReader('Xlsx')->load($path)->getActiveSheet();
}

/** The deployed v2 contract: B0006's columns A..U, in order. */
const V2 = [
    ['GSTIN/UIN of Recipient', 'gstin'], ['Party Name', 'party_name'], ['Add1', 'add1'], ['City', 'city'], ['Pin_Code', 'pin_code'],
    ['Invoice Number', 'invoice_number'], ['Invoice date', 'invoice_date'], ['Total Invoice Value', 'total_value'],
    ['stock item name', 'item_name'], ['Stock Item Gst Rate', 'item_gst_rate'], ['Qty', 'qty'], ['Unit', 'unit'],
    ['Item Rate', 'item_rate'], ['Taxable Value', 'taxable_value'], ['IGST Rate', 'igst_rate'], ['IGST Amt', 'igst_amt'],
    ['CGST Rate', 'cgst_rate'], ['CGST Amt', 'cgst_amt'], ['SGST Rate', 'sgst_rate'], ['SGST Amt', 'sgst_amt'],
    ['Rounded off', 'rounded_off'],
];

$orig = load($b0006Path);
$lastRow = $orig->getHighestRow();
$v3Columns = CaSalesExportProfile::columns();
$v3LetterByKey = array_column($v3Columns, 'letter', 'key');

check('B0006 original: sheet "Sales Import", 21-column v2 header A..U, 1,895 data rows', function () use ($orig, $lastRow) {
    ok($orig->getTitle() === 'Sales Import', 'sheet ' . $orig->getTitle());
    ok($orig->getHighestColumn() === 'U', 'highest column ' . $orig->getHighestColumn());
    ok($orig->rangeToArray('A1:U1', null, false, false)[0] === array_column(V2, 0), 'header row differs from v2');
    ok($lastRow - 1 === 1895, 'data rows ' . ($lastRow - 1));

    return ($lastRow - 1) . ' rows';
});

// ---- Re-lay the B0006 rows out with the real v3 writer ------------------------------------------
$rows = [];
for ($r = 2; $r <= $lastRow; $r++) {
    $cells = [];
    foreach (V2 as $i => [, $key]) {
        $cell = $orig->getCell(Coordinate::stringFromColumnIndex($i + 1) . $r);
        $v = $cell->getValue();
        $cells[$key] = match (true) {
            $v === null => null,
            $key === 'invoice_date' => ExcelDate::excelToDateTimeObject($v, new \DateTimeZone('UTC'))->format('Y-m-d'),
            default => (string) $v,
        };
    }
    $rows[] = ['cells' => $cells];
}
$bytes = CaSalesExportWorkbook::build($v3Columns, $rows);
file_put_contents($outPath, $bytes);
$new = load($outPath);

check('review copy: one sheet "Sales Import", 44-column template header A..AR, 1,895 data rows, no footer', function () use ($new, $v3Columns, $lastRow) {
    ok($new->getParent()->getSheetCount() === 1, 'sheets');
    ok($new->getTitle() === 'Sales Import', 'sheet ' . $new->getTitle());
    $expected = array_map(static fn (array $c): ?string => $c['header'] === '' ? null : $c['header'], $v3Columns);
    ok($new->rangeToArray('A1:AR1', null, false, false)[0] === $expected, 'header row');
    ok($new->getHighestRow() === $lastRow, 'rows ' . $new->getHighestRow());

    return 'zip ok, ' . count($v3Columns) . ' columns';
});

check('every original field equals its mapped destination (value, cell type, number format, quote prefix) — 1,895 × 21 cells', function () use ($orig, $new, $lastRow, $v3LetterByKey) {
    $compared = 0;
    $filled = 0;
    for ($r = 2; $r <= $lastRow; $r++) {
        foreach (V2 as $i => [, $key]) {
            $from = Coordinate::stringFromColumnIndex($i + 1) . $r;
            $to = $v3LetterByKey[$key] . $r;
            if (!$orig->cellExists($from) || $orig->getCell($from)->getValue() === null) {
                ok(!$new->cellExists($to) || $new->getCell($to)->getValue() === null, "$from empty but $to filled");
                $compared++;
                continue;
            }
            $a = $orig->getCell($from);
            $b = $new->getCell($to);
            ok($a->getValue() === $b->getValue(), "{$from}→{$to} value " . var_export($a->getValue(), true) . ' vs ' . var_export($b->getValue(), true));
            ok($a->getDataType() === $b->getDataType(), "{$from}→{$to} type {$a->getDataType()} vs {$b->getDataType()}");
            ok($orig->getStyle($from)->getNumberFormat()->getFormatCode() === $new->getStyle($to)->getNumberFormat()->getFormatCode(), "{$from}→{$to} format");
            ok($orig->getStyle($from)->getQuotePrefix() === $new->getStyle($to)->getQuotePrefix(), "{$from}→{$to} quote prefix");
            $compared++;
            $filled++;
        }
    }

    return "$compared cells compared ($filled non-empty)";
});

check('every blank template column (23) is truly empty on every data row', function () use ($new, $v3Columns, $lastRow) {
    $blank = array_column(array_filter($v3Columns, static fn (array $c): bool => $c['type'] === 'blank'), 'letter');
    ok(count($blank) === 23, 'blank count');
    for ($r = 2; $r <= $lastRow; $r++) {
        foreach ($blank as $col) {
            ok(!$new->cellExists("$col$r"), "$col$r exists");
        }
    }
    ok($new->getHighestDataColumn() === 'AI', 'cells beyond AI: ' . $new->getHighestDataColumn());
    ok($new->getHighestColumn() === 'AR', 'AJ..AR column definitions: ' . $new->getHighestColumn());
    foreach (['AJ', 'AK', 'AL', 'AM', 'AN', 'AO', 'AP', 'AQ', 'AR'] as $col) {
        ok($new->getColumnDimension($col)->getWidth() === CaSalesExportProfile::UNNAMED_COLUMN_WIDTH, "$col width");
    }

    return implode(',', $blank);
});

/** Invoice-level reconciliation from a sheet, given the letters of the fields. */
function summarise(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $s, array $L, int $lastRow): array
{
    $sum = static fn (string $a, mixed $v): string => bcadd($a, sprintf('%.2f', (float) ($v ?? 0)), 2);
    $x = ['invoices' => [], 'rows' => 0, 'totalsWritten' => 0, 'roundWritten' => 0, 'total' => '0', 'round' => '0', 'taxable' => '0',
        'igst' => '0', 'cgst' => '0', 'sgst' => '0', 'zeroCells' => 0, 'devanagariRows' => 0];
    for ($r = 2; $r <= $lastRow; $r++) {
        $no = (string) $s->getCell($L['invoice_number'] . $r)->getValue();
        $x['invoices'][$no] = ($x['invoices'][$no] ?? 0) + 1;
        $x['rows']++;
        $t = $s->getCell($L['total_value'] . $r)->getValue();
        $ro = $s->getCell($L['rounded_off'] . $r)->getValue();
        if ($t !== null) {
            $x['totalsWritten']++;
            ok($x['invoices'][$no] === 1, "total of $no not on its first row ($r)");
        }
        if ($ro !== null) {
            $x['roundWritten']++;
            ok($x['invoices'][$no] === 1, "round-off of $no not on its first row ($r)");
        }
        $x['total'] = $sum($x['total'], $t);
        $x['round'] = $sum($x['round'], $ro);
        foreach (['taxable' => 'taxable_value', 'igst' => 'igst_amt', 'cgst' => 'cgst_amt', 'sgst' => 'sgst_amt'] as $k => $f) {
            $x[$k] = $sum($x[$k], $s->getCell($L[$f] . $r)->getValue());
        }
        foreach (V2 as [, $f]) {
            $v = $s->getCell($L[$f] . $r)->getValue();
            if ($v === 0 || $v === 0.0) {
                $x['zeroCells']++;
            }
        }
        if (preg_match('/\p{Devanagari}/u', (string) $s->getCell($L['item_name'] . $r)->getValue() . $s->getCell($L['party_name'] . $r)->getValue())) {
            $x['devanagariRows']++;
        }
    }
    $x['invoiceCount'] = count($x['invoices']);
    $x['invoiceOrder'] = array_keys($x['invoices']);

    return $x;
}

check('invoice counts, rows per invoice, totals, taxes, round-off, genuine zeros and Marathi text unchanged', function () use ($orig, $new, $lastRow, $v3LetterByKey) {
    $v2Letters = [];
    foreach (V2 as $i => [, $key]) {
        $v2Letters[$key] = Coordinate::stringFromColumnIndex($i + 1);
    }
    $a = summarise($orig, $v2Letters, $lastRow);
    $b = summarise($new, $v3LetterByKey, $lastRow);
    foreach ($a as $k => $v) {
        ok($v === $b[$k], "$k differs: " . json_encode($v) . ' vs ' . json_encode($b[$k]));
    }
    ok($a['totalsWritten'] === $a['invoiceCount'] && $a['roundWritten'] === $a['invoiceCount'], 'totals/round-off once per invoice');

    return sprintf('%d invoices, %d rows, total %s, taxable %s, IGST %s, CGST %s, SGST %s, round-off %s, %d zero cells, %d Devanagari rows',
        $a['invoiceCount'], $a['rows'], $a['total'], $a['taxable'], $a['igst'], $a['cgst'], $a['sgst'], $a['round'], $a['zeroCells'], $a['devanagariRows']);
});

check('review copy is a genuine .xlsx (OOXML zip, xl/workbook.xml, one worksheet)', function () use ($outPath) {
    $zip = new \ZipArchive();
    ok($zip->open($outPath) === true, 'not a zip');
    ok($zip->locateName('xl/workbook.xml') !== false && $zip->locateName('xl/worksheets/sheet1.xml') !== false && $zip->locateName('xl/worksheets/sheet2.xml') === false, 'parts');
    ok(str_contains((string) $zip->getFromName('xl/workbook.xml'), 'name="Sales Import"'), 'sheet name in workbook.xml');
    $zip->close();

    return filesize($outPath) . ' bytes, sha256 ' . hash_file('sha256', $outPath);
});

// ---- Part 2: B0006 stored as an old v2 batch in the throwaway test DB ------------------------------
caxSeed();
caxSetAdmin();
$original = (string) file_get_contents($b0006Path);
$b6 = caxUuid('b0006-fixture');
Database::insert('ca_export_batches', [
    'id' => $b6, 'tenant_id' => CAX_TENANT_A, 'batch_number' => 6, 'profile_version' => 'ca-sales-v2;cols=21;inv=first_row',
    'date_from' => '2026-09-01', 'date_to' => '2026-09-30', 'invoice_count' => 0, 'line_count' => 1895,
    'total_invoice_value' => '0.00', 'total_taxable_value' => '0.00', 'file_name' => basename($b0006Path),
    'file_sha256' => hash('sha256', $original), 'file_bytes' => strlen($original), 'file_content' => $original,
    'issues_json' => null, 'overlap_json' => null, 'generated_by_user_id' => CAX_ADMIN_A, 'generated_at' => '2026-10-13 05:26:00',
]);

check('old batch B0006 re-downloads its original bytes and keeps version v2 while the current profile is v3', function () use ($b6, $original, $b0006Path) {
    ok(CaSalesExportProfile::version() === 'ca-sales-v3;cols=44;layout=ca-template;inv=first_row', 'current profile');
    $f = CaSalesExportService::file($b6);
    ok(hash('sha256', $f['content']) === hash('sha256', $original), 'bytes differ');
    ok($f['fileName'] === basename($b0006Path), 'file name');
    $h = array_column(CaSalesExportService::history(), 'profileVersion', 'batchLabel');
    ok(($h['B0006'] ?? null) === 'ca-sales-v2;cols=21;inv=first_row', 'history version');

    return 'sha256 ' . hash('sha256', $original);
});

check('a new batch generated after B0006 uses the v3 template layout (B0007)', function () {
    $batch = CaSalesExportService::generate('2026-09-01', '2026-09-30', null, true, true);
    ok($batch['batchNumber'] === 7 && $batch['profileVersion'] === CaSalesExportProfile::version(), 'batch ' . json_encode([$batch['batchNumber'], $batch['profileVersion']]));
    $path = tempnam(sys_get_temp_dir(), 'b7') . '.xlsx';
    file_put_contents($path, CaSalesExportService::file($batch['id'])['content']);
    $s = load($path);
    unlink($path);
    ok($s->getCell('C1')->getValue() === 'pcode' && $s->getCell('AI1')->getValue() === 'HSN DESC', 'v3 headers');

    return 'B0007 ' . $batch['profileVersion'];
});

Database::run('DELETE FROM ca_export_batches WHERE id = :id', ['id' => $b6]); // the throwaway DB keeps no copy of real data

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
