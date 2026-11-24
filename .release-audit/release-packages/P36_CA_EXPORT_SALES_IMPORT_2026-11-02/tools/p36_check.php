<?php declare(strict_types=1);
/**
 * P36 READ-ONLY server-side check (PHP CLI, READ ONLY transaction, never writes; generate() is never called). Tools 1, 2, 3, 5.
 *   php p36_check.php <app root> info                 -> INFO: PhpSpreadsheet version, CA export batches per profile version
 *   php p36_check.php <app root> phpspreadsheet       -> exit 0 only if the installed phpoffice/phpspreadsheet is 5.9.0
 *   php p36_check.php <app root> tenants              -> "<tenant id>\t<name>" per company
 *   php p36_check.php <app root> batches              -> "<batch id>\t<tenant>\t<number>\t<profile version>\t<stored sha>\t<sha of stored bytes>"
 *                                                        for every saved CA export batch (tool 2 keeps this list in the backup)
 *   php p36_check.php <app root> export <tenant id> [<batches list>]
 *        runs the INSTALLED CaSalesExportProfile / Service::prepare() / Workbook::build() for the last 31 IST days as that
 *        company's Super Admin and checks the file against the CA's SALES IMPORT template (exactly 6 PASS lines):
 *          1 profile version, 2 the 44 headers in order (35 named + 9 unnamed), 3 layout (one sheet "Sheet 1", headers in
 *          row 1 with AJ..AR holding no value, one row per prepared line from row 2, nothing beyond AR), 4 values (rows/cells/
 *          sums = prepare(), totals = the stored invoices), 5 every saved batch of the company re-downloads through the
 *          installed file() with exactly its saved bytes (and, with <batches list> from the backup, the same bytes and
 *          profile version as before the deployment), 6 nothing written (batch, batch-invoice and audit counts unchanged).
 * The workbook bytes are built in PHP's temp directory by PhpSpreadsheet (as every download does) and deleted at once.
 */
$root = $argv[1] ?? exit("usage\n");
$mode = $argv[2] ?? '';
const P36_VERSION = 'ca-sales-v5;cols=44;layout=ca-import;hdr=row1;inv=first_row';
const P36_HEADERS = ['GSTIN/UIN of Recipient', 'Party Name', 'pcode', 'Add1', 'Add2', 'Add3', 'City', 'Pin_Code', 'P.O. No.',
    'P.O. Ddate', 'Invoice Number', 'Invoice date', 'Total Invoice Value', 'Place Of Supply (State)', 'GST State Code',
    'Reverse Charge', 'Invoice Type', 'E-Commerce GSTIN', 'Cess Amount', 'stock item name', 'Stock Item Gst Rate', 'Qty', 'Unit',
    'Item Rate', 'Discount', 'Taxable Value', 'HSN', 'IGST Rate', 'IGST Amt', 'CGST Rate', 'CGST Amt', 'SGST Rate', 'SGST Amt',
    'Rounded off', 'HSN DESC', '', '', '', '', '', '', '', '', ''];
const P36_COLS = 44;

if ($mode === 'phpspreadsheet' || $mode === 'info') {
    $v = null;
    $j = json_decode((string) @file_get_contents("$root/vendor/composer/installed.json"), true);
    foreach (($j['packages'] ?? $j ?? []) as $p) {
        if (($p['name'] ?? '') === 'phpoffice/phpspreadsheet') {
            $v = ltrim((string) $p['version'], 'v');
        }
    }
    if ($mode === 'phpspreadsheet') {
        echo 'phpoffice/phpspreadsheet ', $v ?? 'not found', "\n";
        exit($v === '5.9.0' ? 0 : 1);
    }
    echo 'INFO  phpoffice/phpspreadsheet ', $v ?? 'not found', " (P36 tested with 5.9.0)\n";
}

require "$root/src/autoload.php";
use App\Core\Auth;
use App\Core\Database;
use App\Domain\CaSalesExportProfile;
use App\Domain\CaSalesExportService;
use App\Domain\CaSalesExportWorkbook;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

Database::run('SET SESSION TRANSACTION READ ONLY');
Database::connection()->beginTransaction();
$done = static function (int $code): never { Database::connection()->rollBack(); exit($code); };

if ($mode === 'info') {
    foreach (Database::select('SELECT t.name, b.profile_version, COUNT(*) AS n, MAX(b.batch_number) AS last FROM ca_export_batches b
        JOIN tenants t ON t.id = b.tenant_id GROUP BY t.name, b.profile_version ORDER BY t.name, b.profile_version') as $r) {
        printf("INFO  company '%s': %d saved CA export batch(es) with profile %s (latest B%04d) — kept byte-for-byte\n", $r['name'], $r['n'], $r['profile_version'], $r['last']);
    }
    $done(0);
}
if ($mode === 'tenants') {
    foreach (Database::select('SELECT id, name FROM tenants ORDER BY name') as $t) {
        echo $t['id'], "\t", $t['name'], "\n";
    }
    $done(0);
}
if ($mode === 'batches') {
    foreach (Database::select('SELECT id, tenant_id, batch_number, profile_version, file_sha256, SHA2(file_content, 256) AS actual FROM ca_export_batches ORDER BY tenant_id, batch_number') as $b) {
        echo implode("\t", [$b['id'], $b['tenant_id'], $b['batch_number'], $b['profile_version'], $b['file_sha256'], $b['actual']]), "\n";
    }
    $done(0);
}
if ($mode !== 'export') {
    fwrite(STDERR, "unknown mode\n");
    $done(2);
}

$tenant = $argv[3] ?? '';
$before = is_file($argv[4] ?? '') ? array_filter(array_map(static fn (string $l): array => explode("\t", $l), file($argv[4], FILE_IGNORE_NEW_LINES)), static fn ($r) => count($r) === 6) : null;
$ok = static function (string $label, bool $pass, string $detail = '') use ($tenant): bool {
    echo ($pass ? 'PASS' : 'FAIL'), "  [$tenant] $label", ($pass || $detail === '' ? '' : " -- $detail"), "\n";
    return $pass;
};
$counts = static fn (): array => array_map('intval', Database::selectOne('SELECT (SELECT COUNT(*) FROM ca_export_batches) b, (SELECT COUNT(*) FROM ca_export_batch_invoices) bi, (SELECT COUNT(*) FROM audit_logs) a'));
$c0 = $counts();
$admin = Database::selectOne("SELECT id FROM users WHERE tenant_id = :t AND role = 'SUPER_ADMIN' AND deleted_at IS NULL ORDER BY created_at LIMIT 1", ['t' => $tenant]);
Auth::set(['id' => $admin['id'] ?? '00000000-0000-4000-8000-000000000000', 'tenant_id' => $tenant, 'role' => 'SUPER_ADMIN']);

$ok('profile version ' . CaSalesExportProfile::version(), CaSalesExportProfile::version() === P36_VERSION);
$columns = CaSalesExportProfile::columns();
$headers = array_column($columns, 'header');
$ok('the SALES IMPORT template\'s 44 headers A..AR, in order (35 named + 9 unnamed; preview and file share this list)', $headers === P36_HEADERS, json_encode($headers));

$ist = new DateTimeZone('Asia/Kolkata');
$to = (new DateTimeImmutable('now', $ist))->format('Y-m-d');
$from = (new DateTimeImmutable("$to -30 days", $ist))->format('Y-m-d');
$p = CaSalesExportService::prepare($from, $to, null);
$bytes = CaSalesExportWorkbook::build($columns, $p['rows']);
$tmp = tempnam(sys_get_temp_dir(), 'p36c');
file_put_contents($tmp, $bytes);
$book = IOFactory::createReader('Xlsx')->load($tmp);
unlink($tmp);
$s = $book->getActiveSheet();
$n = count($p['rows']);
$row1 = array_map(static fn (int $c) => $s->cellExists([$c, 1]) ? $s->getCell([$c, 1])->getValue() : null, range(1, P36_COLS));
$want1 = array_map(static fn (string $h) => $h === '' ? null : $h, P36_HEADERS);
$beyond = array_filter(range(P36_COLS + 1, P36_COLS + 10), static fn (int $c): bool => $s->cellExists([$c, 1]) || ($n > 0 && $s->cellExists([$c, 2])));
$ok("layout: one sheet \"Sheet 1\", headers in row 1 (AJ..AR no value), $n line(s) $from..$to from row 2, nothing beyond AR",
    $book->getSheetCount() === 1 && $s->getTitle() === 'Sheet 1' && $row1 === $want1 && $beyond === []
    && $s->getHighestRow() === max(1, $n + 1) && $s->getHighestColumn() === 'AR', json_encode([$row1, $s->getHighestRow(), $s->getHighestColumn()]));

// Values: every cell = prepare()'s value in the sheet's representation; sums = the stored invoices of the rows.
$bad = [];
foreach ($p['rows'] as $i => $r) {
    foreach ($columns as $c => $col) {
        $want = $col['type'] === 'blank' ? null : ($r['cells'][$col['key']] ?? null);
        $cell = [$c + 1, $i + 2];
        $got = $s->cellExists($cell) ? $s->getCell($cell)->getValue() : null;
        if ($want === null ? $got !== null : (string) $got !== $want) {
            $bad[] = Coordinate::stringFromColumnIndex($c + 1) . ($i + 2);
        }
    }
}
$letter = static fn (string $key): string => Coordinate::stringFromColumnIndex(array_search($key, array_column($columns, 'key'), true) + 1);
$L = ['total' => $letter('total_value'), 'taxable' => $letter('taxable_value')];
$sum = ['total' => '0', 'taxable' => '0'];
foreach ($n === 0 ? [] : range(2, $n + 1) as $r) {
    foreach ($L as $k => $col) {
        $sum[$k] = bcadd($sum[$k], (string) ($s->getCell("$col$r")->getValue() ?? '0'), 2);
    }
}
$sum = array_map(static fn (string $v): string => bcadd($v, '0', 2), $sum);
$ids = array_values(array_unique(array_column($p['rows'], 'invoiceId')));
$truth = ['total' => '0.00', 'taxable' => '0.00'];
if ($ids !== []) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = Database::connection()->prepare("SELECT COALESCE(SUM(total_amount), 0), COALESCE(SUM(taxable_amount), 0) FROM invoices WHERE tenant_id = ? AND id IN ($in)");
    $st->execute(array_merge([$tenant], $ids));
    [$tj, $tu] = $st->fetch(PDO::FETCH_NUM);
    $truth = ['total' => bcadd((string) $tj, '0', 2), 'taxable' => bcadd((string) $tu, '0', 2)];
}
$ok('values: ' . ($n * P36_COLS) . " cells = prepare(); Total Invoice Value ({$L['total']}) sum {$sum['total']} and Taxable Value ({$L['taxable']}) sum {$sum['taxable']} = the stored invoices",
    $bad === [] && $sum === $truth, 'cells ' . implode(',', array_slice($bad, 0, 8)) . ' sums ' . json_encode($sum) . ' vs ' . json_encode($truth));

// Saved batches: re-download through the installed file() = exactly the saved bytes (and = before the deployment).
$saved = Database::select('SELECT id, batch_number, profile_version, file_sha256 FROM ca_export_batches WHERE tenant_id = :t ORDER BY batch_number', ['t' => $tenant]);
$wrong = [];
foreach ($saved as $b) {
    $f = CaSalesExportService::file($b['id']);
    if (hash('sha256', $f['content']) !== $b['file_sha256']) {
        $wrong[] = 'B' . $b['batch_number'];
    }
}
if ($before !== null) {
    $was = array_values(array_filter($before, static fn (array $r): bool => $r[1] === $tenant));
    foreach ($was as [$id, , $no, $ver, $sha]) {
        $now = array_values(array_filter($saved, static fn (array $b): bool => $b['id'] === $id))[0] ?? null;
        if ($now === null || $now['profile_version'] !== $ver || $now['file_sha256'] !== $sha) {
            $wrong[] = "B$no changed since the backup";
        }
    }
}
$ok(count($saved) . ' saved batch(es) re-download byte-identical' . ($before !== null ? ', same bytes and profile version as in the backup list' : ''), $wrong === [], implode(', ', $wrong));
$c1 = $counts();
$ok('nothing written (export batches, batch invoices, audit rows unchanged)', $c0 === $c1, json_encode([$c0, $c1]));
$done(0);
