<?php declare(strict_types=1);

/**
 * READ-ONLY deployment check for the CA / Tally export + invoice issue snapshot release (README §7).
 *
 *   php scripts/ca_export_deploy_check.php [--phase=pre|post] [--since="YYYY-MM-DD HH:MM:SS"]
 *
 * Connects exactly as the application does (Config::load of the app's .env + App\Core\Database), so the time zone
 * it reports is the EFFECTIVE APPLICATION CONNECTION time zone, not that of a separate mysql client session.
 * Issues SELECTs only: no INSERT/UPDATE/DELETE/DDL, no SET of any variable, no Audit::record(). Safe to run on
 * a re-release: existing snapshot and export-batch rows are reported and checked, never required to be empty.
 *
 *   --phase=pre   before migrating: live columns the new code reads; connection zone; legacy timestamp diagnostic.
 *   --phase=post  after migrating (and again after activation): schema compatibility, migration ledger, existing
 *                 rows' consistency, and (with --since = activation time, UTC) invoices issued without a snapshot.
 * Exit code 1 if any FAIL line was printed.
 */

require __DIR__ . '/../src/autoload.php';

use App\Core\Config;
use App\Core\Database;

$opts = getopt('', ['phase::', 'since::', 'env::']);
$phase = $opts['phase'] ?? 'pre';
Config::load($opts['env'] ?? dirname(__DIR__) . '/.env');
date_default_timezone_set('UTC'); // as public_html/index.php

$failed = false;
function out(string $status, string $label, string $detail = ''): void
{
    global $failed;
    if ($status === 'FAIL') {
        $failed = true;
    }
    echo str_pad($status, 5) . " $label" . ($detail !== '' ? " -- $detail" : '') . "\n";
}
function col(string $table, string $column): ?array
{
    return Database::selectOne('SELECT column_type AS column_type, is_nullable AS is_nullable FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c', ['t' => $table, 'c' => $column]);
}
function tableExists(string $table): bool
{
    return (int) Database::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $table]) === 1;
}

echo "database: " . Database::scalar('SELECT DATABASE()') . "   phase: $phase\n";

// ---- Effective application connection time zone -------------------------------------------------------------
$tz = Database::selectOne("SELECT @@session.time_zone AS session_tz, @@global.time_zone AS global_tz, @@system_time_zone AS system_tz,
                                  TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP()), '%H:%i') AS utc_offset");
out('INFO', 'application connection time zone', sprintf('session=%s global=%s system=%s offset=%s',
    $tz['session_tz'], $tz['global_tz'], $tz['system_tz'], $tz['utc_offset']));
out('INFO', 'effect after this release', 'new invoice_date values and snapshot dates no longer depend on this zone (explicit UTC from PHP). '
    . 'Pre-existing CURRENT_TIMESTAMP defaults elsewhere (orders.order_date, created_at, …) still do — unchanged by this release.');

// ---- Legacy storage diagnostic: invoice_date (session default) vs dispatched_at (PHP UTC), same transaction ----
if (col('invoices', 'invoice_date') !== null && col('orders', 'dispatched_at') !== null) {
    $rows = Database::select(
        "SELECT TIME_FORMAT(TIMEDIFF(i.invoice_date, o.dispatched_at), '%H:%i') AS diff, COUNT(*) AS n,
                MIN(i.invoice_date) AS first_issued, MAX(i.invoice_date) AS last_issued
           FROM invoices i JOIN orders o ON o.id = i.order_id
          WHERE o.dispatched_at IS NOT NULL
            AND ABS(TIMESTAMPDIFF(SECOND, o.dispatched_at, i.invoice_date)) < 6 * 3600
          GROUP BY diff ORDER BY n DESC LIMIT 10");
    foreach ($rows as $r) {
        out('INFO', 'legacy invoice_date minus dispatched_at', sprintf('%s on %d invoice(s), issued %s .. %s', $r['diff'], $r['n'], $r['first_issued'], $r['last_issued']));
    }
    $nonUtc = array_sum(array_map(static fn (array $r): int => $r['diff'] === '00:00' ? 0 : (int) $r['n'], $rows));
    if ($rows === []) {
        out('INFO', 'legacy timestamp storage', 'no invoices with dispatched_at to compare');
    } elseif ($nonUtc === 0) {
        out('PASS', 'legacy timestamp storage', 'every compared invoice_date equals its UTC dispatched_at: historical invoice dates are UTC');
    } else {
        out('WARN', 'legacy timestamp storage', "$nonUtc invoice(s) were stored in a non-UTC session zone. Their export date may be shifted; "
            . 'the export flags each one (LEGACY_TIMESTAMP_NOT_UTC). Nothing is rewritten. Decide before exporting those periods.');
    }
} else {
    out('FAIL', 'legacy timestamp storage diagnostic', 'invoices.invoice_date or orders.dispatched_at missing (see column checks below)');
}

// ---- Columns the new code reads ----------------------------------------------------------------------------------
foreach ([['invoices', 'invoice_date'], ['retailers', 'gstin'], ['retailer_addresses', 'state_code'], ['orders', 'dispatched_at']] as [$t, $c]) {
    out(col($t, $c) !== null ? 'PASS' : 'FAIL', "column $t.$c present");
}
$id = col('invoices', 'invoice_date');
if ($id !== null) {
    out(str_starts_with((string) $id['column_type'], 'datetime') ? 'PASS' : 'FAIL', 'invoices.invoice_date is DATETIME', (string) $id['column_type']);
}

// ---- Schema compatibility of the new tables (pre: may be absent; post: must exist and match) --------------------
$expected = [
    'invoice_issue_snapshots' => ['invoice_id' => 'char(36)', 'tenant_id' => 'char(36)', 'retailer_id' => 'char(36)', 'party_name' => 'varchar(200)',
        'gstin' => 'varchar(15)', 'delivery_address_id' => 'char(36)', 'address_line1' => 'varchar(191)', 'city' => 'varchar(80)',
        'pincode' => 'varchar(6)', 'state_code' => 'varchar(2)', 'invoice_business_date' => 'date', 'business_timezone' => 'varchar(40)',
        'captured_at' => 'datetime(3)'],
    'ca_export_batches' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'batch_number' => 'int', 'profile_version' => 'varchar(60)',
        'file_sha256' => 'char(64)', 'file_content' => 'mediumblob', 'import_status' => "enum('GENERATED','CA_CONFIRMED_IMPORTED')"],
    'ca_export_batch_invoices' => ['batch_id' => 'char(36)', 'tenant_id' => 'char(36)', 'invoice_id' => 'char(36)', 'invoice_number' => 'varchar(40)'],
];
foreach ($expected as $table => $columns) {
    if (!tableExists($table)) {
        out($phase === 'pre' ? 'INFO' : 'FAIL', "table $table", 'absent' . ($phase === 'pre' ? ' (expected before migrating)' : ''));
        continue;
    }
    $bad = [];
    foreach ($columns as $c => $type) {
        $actual = col($table, $c);
        // MySQL 8+ prints int, MariaDB int(11): compare without display width.
        if ($actual === null || preg_replace('/^int\(\d+\)$/', 'int', (string) $actual['column_type']) !== $type) {
            $bad[] = "$c=" . ($actual['column_type'] ?? 'missing') . " (want $type)";
        }
    }
    $rows = (int) Database::scalar("SELECT COUNT(*) FROM `$table`");
    out($bad === [] ? 'PASS' : 'FAIL', "table $table schema", $bad === [] ? "compatible; existing rows kept: $rows" : implode(', ', $bad));
}
if (tableExists('invoice_issue_snapshots')) {
    $pk = Database::scalar("SELECT GROUP_CONCAT(column_name) FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'invoice_issue_snapshots' AND index_name = 'PRIMARY'");
    out($pk === 'invoice_id' ? 'PASS' : 'FAIL', 'invoice_issue_snapshots primary key is invoice_id (one snapshot per invoice)', (string) $pk);
}
if (tableExists('ca_export_batches')) {
    $uq = Database::scalar("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'ca_export_batches' AND index_name = 'uq_ca_export_batch_number'");
    out($uq === 'tenant_id,batch_number' ? 'PASS' : 'FAIL', 'ca_export_batches unique batch number per tenant', (string) $uq);
}

// ---- Collation compatibility: the export and snapshot checks join the new tables to invoices on id columns ---------
function collation(string $table, string $column): ?string
{
    $c = Database::scalar('SELECT collation_name FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c', ['t' => $table, 'c' => $column]);

    return $c === null ? null : (string) $c;
}
$collationOk = true;
foreach ([['invoice_issue_snapshots', 'invoice_id'], ['ca_export_batch_invoices', 'invoice_id']] as [$t, $c]) {
    if (!tableExists($t)) {
        continue;
    }
    $want = collation('invoices', 'id');
    $have = collation($t, $c);
    $match = $want === $have;
    $collationOk = $collationOk && $match;
    out($match ? 'PASS' : 'FAIL', "collation $t.$c matches invoices.id", "$have vs $want");
}

// ---- Migration ledger ----------------------------------------------------------------------------------------------
if (tableExists('schema_migrations')) {
    foreach (['2026_10_04_ca_sales_export_batches.sql', '2026_10_05_invoice_issue_snapshots.sql'] as $m) {
        $rec = Database::scalar('SELECT COUNT(*) FROM schema_migrations WHERE filename = :f', ['f' => $m]);
        out((int) $rec === 1 ? 'PASS' : ($phase === 'pre' ? 'INFO' : 'WARN'), "ledger: $m", (int) $rec === 1 ? 'recorded' : 'not recorded yet');
    }
} else {
    out('INFO', 'ledger', 'schema_migrations table not present');
}

// ---- Existing rows (re-release safe): consistency, never emptiness -------------------------------------------------
if (!$collationOk) {
    out('FAIL', 'row consistency checks', 'skipped: collation mismatch above would make the joins fail');
} elseif (tableExists('invoice_issue_snapshots') && tableExists('invoices')) {
    $orphans = (int) Database::scalar('SELECT COUNT(*) FROM invoice_issue_snapshots s
        LEFT JOIN invoices i ON i.id = s.invoice_id AND i.tenant_id = s.tenant_id AND i.retailer_id = s.retailer_id WHERE i.id IS NULL');
    out($orphans === 0 ? 'PASS' : 'FAIL', 'every snapshot matches its invoice, tenant and party', "$orphans mismatched");
    $dateBad = (int) Database::scalar("SELECT COUNT(*) FROM invoice_issue_snapshots s JOIN invoices i ON i.id = s.invoice_id
        WHERE s.invoice_business_date <> DATE(CONVERT_TZ(i.invoice_date, '+00:00', '+05:30'))");
    out($dateBad === 0 ? 'PASS' : 'FAIL', 'every snapshot business date = IST date of its invoice_date', "$dateBad mismatched");

    if (isset($opts['since'])) {
        $since = (string) $opts['since'];
        $missing = Database::select('SELECT i.invoice_number, i.invoice_date FROM invoices i
            LEFT JOIN invoice_issue_snapshots s ON s.invoice_id = i.id WHERE i.invoice_date >= :s AND s.invoice_id IS NULL
            ORDER BY i.invoice_date LIMIT 50', ['s' => $since]);
        out($missing === [] ? 'PASS' : 'FAIL', "invoices issued since $since without a snapshot",
            $missing === [] ? 'none' : implode(', ', array_map(static fn (array $r) => "{$r['invoice_number']} @ {$r['invoice_date']}", $missing)));
    } elseif ($phase === 'post') {
        out('INFO', 'invoices without a snapshot since activation', 'pass --since="<activation time UTC>" to check');
    }
}
if (tableExists('ca_export_batches')) {
    $b = Database::selectOne('SELECT COUNT(*) AS n, SUM(file_sha256 = SHA2(file_content, 256)) AS intact FROM ca_export_batches');
    out((int) $b['n'] === (int) $b['intact'] ? 'PASS' : 'FAIL', 'stored export files intact (sha256)', (int) $b['intact'] . ' of ' . (int) $b['n']);
}

exit($failed ? 1 : 0);
