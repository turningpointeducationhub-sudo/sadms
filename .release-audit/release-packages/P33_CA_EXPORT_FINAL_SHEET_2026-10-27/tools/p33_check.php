<?php declare(strict_types=1);
/**
 * P33 READ-ONLY server-side check (PHP CLI, READ ONLY transaction, never writes; generate() is never called). Tools 1, 2, 3, 5.
 *   php p33_check.php <app root> info                 -> INFO: PhpSpreadsheet version, CA export batches per profile version
 *   php p33_check.php <app root> phpspreadsheet       -> exit 0 only if the installed phpoffice/phpspreadsheet is 5.9.0
 *   php p33_check.php <app root> tenants              -> "<tenant id>\t<name>" per company
 *   php p33_check.php <app root> batches              -> "<batch id>\t<tenant>\t<number>\t<profile version>\t<stored sha>\t<sha of stored bytes>"
 *                                                        for every saved CA export batch (tool 2 keeps this list in the backup)
 *   php p33_check.php <app root> export <tenant id> [<batches list>]
 *        runs the INSTALLED CaSalesExportProfile / Service::prepare() / Workbook::build() for the last 31 IST days as that
 *        company's Super Admin and checks the file against the client's sheet (exactly 6 PASS lines):
 *          1 profile version, 2 the 29 headers in order, 3 layout (one sheet "Sheet 1", row 1 holds no value, headers in row 2,
 *          one row per prepared line from row 3, nothing beyond AC), 4 values (rows/cells/sums = prepare(), totals = the stored
 *          invoices), 5 every saved batch of the company re-downloads through the installed file() with exactly its saved bytes
 *          (and, with <batches list> from the backup, the same bytes and profile version as before the deployment),
 *          6 nothing written (batch, batch-invoice and audit counts unchanged).
 * The workbook bytes are built in PHP's temp directory by PhpSpreadsheet (as every download does) and deleted at once.
 */
$root = $argv[1] ?? exit("usage\n");
$mode = $argv[2] ?? '';
const P33_VERSION = 'ca-sales-v4;cols=29;layout=ca-final;hdr=row2;inv=first_row';
const P33_HEADERS = ['N of Recipient', 'Party Name', 'Add1', 'Add2', 'Add3', 'City', 'Pin_Code', 'Invoice Number', 'Invoice date',
    'Total Invoice Value', 'Place Of Supply (State)', 'GST State Code', 'Reverse Charge', 'Invoice Type', 'E-Commerce GSTIN',
    'Cess Amount', 'stock item name', 'Qty', 'Unit', 'Item Rate', 'Taxable Value', 'HSN', 'IGST Rate', 'IGST Amt', 'CGST Rate',
    'CGST Amt', 'SGST Rate', 'SGST Amt', 'Rounded off'];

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
    echo 'INFO  phpoffice/phpspreadsheet ', $v ?? 'not found', " (P33 tested with 5.9.0)\n";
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

$ok('profile version ' . CaSalesExportProfile::version(), CaSalesExportProfile::version() === P33_VERSION);
$headers = array_column(CaSalesExportProfile::columns(), 'header');
$ok('the client sheet\'s 29 headers, in order (preview and file share this list)', $headers === P33_HEADERS, json_encode($headers));

$ist = new DateTimeZone('Asia/Kolkata');
$to = (new DateTimeImmutable('now', $ist))->format('Y-m-d');
$from = (new DateTimeImmutable("$to -30 days", $ist))->format('Y-m-d');
$p = CaSalesExportService::prepare($from, $to, null);
$bytes = CaSalesExportWorkbook::build(CaSalesExportProfile::columns(), $p['rows']);
$tmp = tempnam(sys_get_temp_dir(), 'p33c');
file_put_contents($tmp, $bytes);
$book = IOFactory::createReader('Xlsx')->load($tmp);
unlink($tmp);
$s = $book->getActiveSheet();
$n = count($p['rows']);
$row1 = array_filter(range(1, 40), static fn (int $c): bool => $s->cellExists([$c, 1]) && $s->getCell([$c, 1])->getValue() !== null);
$row2 = array_map(static fn (int $c) => $s->cellExists([$c, 2]) ? $s->getCell([$c, 2])->getValue() : null, range(1, 29));
$ok("layout: one sheet \"Sheet 1\", row 1 holds no value, headers in row 2, $n line(s) $from..$to from row 3, nothing beyond AC",
    $book->getSheetCount() === 1 && $s->getTitle() === 'Sheet 1' && $row1 === [] && $row2 === P33_HEADERS
    && $s->getHighestRow() === max(2, $n + 2) && $s->getHighestColumn() === 'AC');

// Values: every cell = prepare()'s value in the sheet's representation; sums = the stored invoices of the rows.
$bad = [];
foreach ($p['rows'] as $i => $r) {
    foreach (CaSalesExportProfile::columns() as $c => $col) {
        $want = $col['type'] === 'blank' ? null : ($r['cells'][$col['key']] ?? null);
        $cell = [$c + 1, $i + 3];
        $got = $s->cellExists($cell) ? $s->getCell($cell)->getValue() : null;
        if ($want === null ? $got !== null : (string) $got !== $want) {
            $bad[] = Coordinate::stringFromColumnIndex($c + 1) . ($i + 3);
        }
    }
}
$sum = ['J' => '0', 'U' => '0'];
foreach (range(3, $n + 2) as $r) {
    if ($n === 0) {
        break;
    }
    foreach (array_keys($sum) as $L) {
        $sum[$L] = bcadd($sum[$L], (string) ($s->getCell("$L$r")->getValue() ?? '0'), 2);
    }
}
$ids = array_values(array_unique(array_column($p['rows'], 'invoiceId')));
$truth = ['J' => '0.00', 'U' => '0.00'];
if ($ids !== []) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = Database::connection()->prepare("SELECT COALESCE(SUM(total_amount), 0), COALESCE(SUM(taxable_amount), 0) FROM invoices WHERE tenant_id = ? AND id IN ($in)");
    $st->execute(array_merge([$tenant], $ids));
    [$tj, $tu] = $st->fetch(PDO::FETCH_NUM);
    $truth = ['J' => bcadd((string) $tj, '0', 2), 'U' => bcadd((string) $tu, '0', 2)];
}
$ok('values: ' . ($n * 29) . ' cells = prepare(); Total Invoice Value sum ' . $sum['J'] . ' and Taxable Value sum ' . $sum['U'] . ' = the stored invoices',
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
