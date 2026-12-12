<?php declare(strict_types=1);

/**
 * READ-ONLY deployment check for the Tally sync agent release (TALLY_SYNC_AGENT_2026-11-21, README §3 and §4).
 *
 *   php tools/tally_sync_deploy_check.php --app=<application root> [--phase=pre|post] [--env=<path of .env>]
 *
 * --app is the folder that holds src/ and .env (production: ~/domains/sadms.shop). The check connects exactly as the
 * application does (Config::load of that .env + App\Core\Database) and issues SELECT statements only: no INSERT,
 * UPDATE, DELETE or DDL, no SET of any variable, no Audit::record(). It is safe to run again on a re-release: rows
 * already in the three new tables are counted and checked, never required to be empty.
 *
 *   --phase=pre   before migrating: PHP extensions the new code needs; every existing column the sync reads, with the
 *                 type it had in the 2026-10-05 production baseline; tenants.id able to carry the new foreign keys;
 *                 whether the new tables, the settings row and the ledger entry already exist.
 *   --phase=post  after migrating (and again after activation): the three new tables exactly as the migration
 *                 creates them (columns, types, engine, collation, keys, foreign keys); the ledger; existing rows.
 *
 * Exit code 1 if any FAIL line was printed, 2 on wrong usage.
 */

$opts = getopt('', ['app:', 'phase::', 'env::']);
$app = rtrim((string) ($opts['app'] ?? ''), '/');
$phase = (string) ($opts['phase'] ?? 'pre');
if ($app === '' || !is_file($app . '/src/autoload.php') || !in_array($phase, ['pre', 'post'], true)) {
    fwrite(STDERR, "usage: php tally_sync_deploy_check.php --app=<folder with src/ and .env> [--phase=pre|post] [--env=<.env>]\n");
    exit(2);
}
$env = (string) ($opts['env'] ?? $app . '/.env');
if (!is_readable($env)) {
    fwrite(STDERR, "cannot read $env\n");
    exit(2);
}
require $app . '/src/autoload.php';

use App\Core\Config;
use App\Core\Database;

Config::load($env);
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
function columnsOf(string $table): array
{
    $rows = Database::select('SELECT column_name AS c, column_type AS t, collation_name AS k FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = :t ORDER BY ordinal_position', ['t' => $table]);
    $columns = [];
    foreach ($rows as $r) {
        $columns[(string) $r['c']] = ['type' => (string) $r['t'], 'collation' => $r['k']];
    }

    return $columns;
}
function tableInfo(string $table): ?array
{
    return Database::selectOne('SELECT engine AS engine, table_collation AS collation FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $table]);
}
/** index name => [unique, 'col1,col2'] */
function indexesOf(string $table): array
{
    $rows = Database::select('SELECT index_name AS i, MIN(non_unique) AS nu, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols
        FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :t GROUP BY index_name', ['t' => $table]);
    $indexes = [];
    foreach ($rows as $r) {
        $indexes[(string) $r['i']] = [(int) $r['nu'] === 0, (string) $r['cols']];
    }

    return $indexes;
}

echo 'database: ' . Database::scalar('SELECT DATABASE()') . '   server: ' . Database::scalar('SELECT VERSION()')
    . '   PHP (command line): ' . PHP_VERSION . "   phase: $phase\n";

// ---- PHP: what the new code needs ---------------------------------------------------------------------------------
out(version_compare(PHP_VERSION, '8.2.0', '>=') ? 'PASS' : 'FAIL', 'PHP 8.2 or newer', PHP_VERSION);
foreach (['pdo_mysql' => 'database', 'mbstring' => 'names and labels', 'bcmath' => 'amounts', 'json' => 'settings and agent API',
             'zlib' => 'stores each XML sent to Tally and its answer compressed (gzdeflate) -- NEW: no live code needed zlib before'] as $ext => $why) {
    out(extension_loaded($ext) ? 'PASS' : 'FAIL', "PHP extension $ext", $why);
}
if (function_exists('gzdeflate') && function_exists('gzinflate')) {
    out(gzinflate((string) gzdeflate('<ENVELOPE>तीन</ENVELOPE>', 6)) === '<ENVELOPE>तीन</ENVELOPE>' ? 'PASS' : 'FAIL', 'gzdeflate/gzinflate round trip');
}
out('INFO', 'PHP checks ran in command-line PHP', 'if the website runs a different PHP (hosting panel), confirm zlib, mbstring and bcmath are enabled there too');

$packet = (int) Database::scalar('SELECT @@max_allowed_packet');
out($packet >= 16 * 1024 * 1024 ? 'PASS' : 'WARN', 'max_allowed_packet >= 16 MiB (stored XML is MEDIUMBLOB)', number_format($packet) . ' bytes');

// ---- Existing columns the sync reads, with their type in the 2026-10-05 production baseline -------------------------
// (the columns of apps/api-php/test_tally_sync_schema.sql; types from the production structure + migrations to 2026-10-05)
$reads = [
    'audit_logs' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'user_id' => 'char(36)',
        'action' => 'varchar(60)', 'entity_type' => 'varchar(60)', 'entity_id' => 'varchar(64)',
        'description' => 'varchar(500)', 'changes' => 'longtext', 'ip_address' => 'varchar(45)',
        'created_at' => 'datetime(3)'],
    'credit_notes' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'order_id' => 'char(36)',
        'invoice_id' => 'char(36)', 'retailer_id' => 'char(36)', 'credit_note_number' => 'varchar(40)',
        'status' => "enum('DRAFT','ISSUED','CANCELLED')", 'reason' => 'varchar(500)',
        'is_inter_state' => 'tinyint(1)', 'place_of_supply' => 'varchar(2)', 'taxable_amount' => 'decimal(14,2)',
        'cgst_amount' => 'decimal(14,2)', 'sgst_amount' => 'decimal(14,2)', 'igst_amount' => 'decimal(14,2)',
        'cess_amount' => 'decimal(14,2)', 'round_off' => 'decimal(6,2)', 'total_amount' => 'decimal(14,2)',
        'created_at' => 'datetime(3)', 'finalized_at' => 'datetime(3)'],
    'credit_note_items' => ['id' => 'char(36)', 'credit_note_id' => 'char(36)', 'order_item_id' => 'char(36)',
        'quantity' => 'decimal(14,3)', 'rate' => 'decimal(14,2)', 'tax_rate' => 'decimal(5,2)',
        'taxable_amount' => 'decimal(14,2)', 'cgst_amount' => 'decimal(14,2)', 'sgst_amount' => 'decimal(14,2)',
        'igst_amount' => 'decimal(14,2)', 'cess_amount' => 'decimal(14,2)', 'line_total' => 'decimal(14,2)',
        'created_at' => 'datetime(3)'],
    'invoices' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'order_id' => 'char(36)',
        'retailer_id' => 'char(36)', 'invoice_number' => 'varchar(40)', 'invoice_date' => 'datetime(3)',
        'is_inter_state' => 'tinyint(1)', 'place_of_supply' => 'varchar(2)', 'subtotal' => 'decimal(14,2)',
        'discount_amount' => 'decimal(14,2)', 'taxable_amount' => 'decimal(14,2)', 'cgst_amount' => 'decimal(14,2)',
        'sgst_amount' => 'decimal(14,2)', 'igst_amount' => 'decimal(14,2)', 'cess_amount' => 'decimal(14,2)',
        'round_off' => 'decimal(6,2)', 'total_amount' => 'decimal(14,2)'],
    'orders' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'retailer_id' => 'char(36)',
        'delivery_address_id' => 'char(36)', 'order_number' => 'varchar(40)',
        'status' => "enum('PENDING','APPROVED','PACKED','DISPATCHED','OUT_FOR_DELIVERY','DELIVERED','CANCELLED','REJECTED')",
        'order_date' => 'datetime(3)', 'dispatched_at' => 'datetime(3)', 'cancel_reason' => 'varchar(500)',
        'total_amount' => 'decimal(14,2)',
        'payment_status' => "enum('UNPAID','PARTIAL','PAID','REFUND_DUE','CREDITED')",
        'paid_amount' => 'decimal(14,2)', 'deleted_at' => 'datetime(3)'],
    'order_items' => ['id' => 'char(36)', 'order_id' => 'char(36)', 'product_id' => 'char(36)',
        'product_name' => 'varchar(200)', 'sku' => 'varchar(50)', 'hsn_code' => 'varchar(8)',
        'unit_code' => 'varchar(10)', 'quantity' => 'decimal(14,3)', 'unit_price' => 'decimal(14,2)',
        'discount_amount' => 'decimal(14,2)', 'tax_rate' => 'decimal(5,2)', 'cess_rate' => 'decimal(5,2)',
        'taxable_amount' => 'decimal(14,2)', 'cgst_amount' => 'decimal(14,2)', 'sgst_amount' => 'decimal(14,2)',
        'igst_amount' => 'decimal(14,2)', 'cess_amount' => 'decimal(14,2)', 'line_total' => 'decimal(14,2)',
        'is_free_item' => 'tinyint(1)', 'created_at' => 'datetime(3)'],
    'payments' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'order_id' => 'char(36)',
        'retailer_id' => 'char(36)', 'amount' => 'decimal(14,2)',
        'method' => "enum('CASH','UPI','CHEQUE','BANK_TRANSFER','CREDIT')", 'reference' => 'varchar(120)',
        'paid_on' => 'datetime(3)', 'created_at' => 'datetime(3)', 'reversed_at' => 'datetime(3)',
        'reversal_reason' => 'varchar(500)'],
    'products' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'sku' => 'varchar(50)', 'name' => 'varchar(200)',
        'hsn_code' => 'varchar(8)', 'unit_id' => 'char(36)', 'tax_rate_id' => 'char(36)',
        'deleted_at' => 'datetime(3)'],
    'refunds' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'order_id' => 'char(36)',
        'retailer_id' => 'char(36)', 'amount' => 'decimal(14,2)', 'payout_date' => 'date',
        'method' => "enum('CASH','BANK_TRANSFER')", 'reference' => 'varchar(120)', 'recorded_at' => 'datetime(3)',
        'corrected_at' => 'datetime(3)', 'correction_reason' => 'varchar(500)'],
    'retailers' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'code' => 'varchar(30)',
        'shop_name' => 'varchar(200)', 'owner_name' => 'varchar(160)', 'phone' => 'varchar(15)',
        'email' => 'varchar(191)', 'gstin' => 'varchar(15)', 'pan' => 'varchar(10)', 'updated_at' => 'datetime(3)',
        'deleted_at' => 'datetime(3)'],
    'retailer_addresses' => ['id' => 'char(36)', 'retailer_id' => 'char(36)', 'address_line1' => 'varchar(191)',
        'address_line2' => 'varchar(191)', 'city' => 'varchar(80)', 'state_code' => 'varchar(2)',
        'pincode' => 'varchar(6)', 'is_default' => 'tinyint(1)', 'created_at' => 'datetime(3)',
        'updated_at' => 'datetime(3)'],
    'settings' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'key' => 'varchar(100)', 'value' => 'text',
        'created_at' => 'datetime(3)', 'updated_at' => 'datetime(3)'],
    'tax_rates' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'name' => 'varchar(60)', 'rate' => 'decimal(5,2)',
        'cess_rate' => 'decimal(5,2)'],
    'tenants' => ['id' => 'char(36)', 'name' => 'varchar(160)', 'state_code' => 'varchar(2)',
        'is_active' => 'tinyint(1)'],
    'units' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'code' => 'varchar(10)', 'name' => 'varchar(60)',
        'decimal_places' => 'tinyint(4)'],
    'users' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'name' => 'varchar(160)',
        'role' => "enum('SUPER_ADMIN','SALES_EXECUTIVE','RETAILER','DRIVER')", 'deleted_at' => 'datetime(3)'],
];
foreach ($reads as $table => $want) {
    $have = columnsOf($table);
    $bad = [];
    foreach ($want as $c => $type) {
        if (!isset($have[$c])) {
            $bad[] = "$c missing";
        } elseif ($have[$c]['type'] !== $type) {
            $bad[] = "$c is {$have[$c]['type']} (baseline $type)";
        }
    }
    out($bad === [] ? 'PASS' : 'FAIL', "uses $table", $bad === [] ? count($want) . ' columns present, types as in the baseline'
        : implode('; ', $bad) . ' -- production changed since 2026-10-05: stop and review');
}

// ---- tenants.id must match the new tenant_id columns (CHAR(36), utf8mb4_unicode_ci) for the foreign keys -------------
$tenantId = columnsOf('tenants')['id'] ?? null;
$tenants = tableInfo('tenants');
out($tenantId !== null && $tenantId['type'] === 'char(36)' && $tenantId['collation'] === 'utf8mb4_unicode_ci' && ($tenants['engine'] ?? '') === 'InnoDB'
    ? 'PASS' : 'FAIL', 'tenants.id can carry the new foreign keys',
    sprintf('%s %s, %s', $tenantId['type'] ?? 'missing', $tenantId['collation'] ?? '-', $tenants['engine'] ?? '-'));

// ---- settings: one JSON value per tenant under key 'tally.sync', written with ON DUPLICATE KEY UPDATE -----------------
$uniqueTenantKey = false;
foreach (indexesOf('settings') as [$unique, $cols]) {
    $uniqueTenantKey = $uniqueTenantKey || ($unique && $cols === 'tenant_id,key');
}
out($uniqueTenantKey ? 'PASS' : 'FAIL', 'settings has a unique key on (tenant_id, key)');
$row = Database::selectOne("SELECT COUNT(*) AS n, SUM(JSON_VALID(value)) AS valid,
        SUM(JSON_VALUE(value, '$.enabled') = 'true') AS enabled FROM settings WHERE `key` = 'tally.sync'");
$n = (int) $row['n'];
if ($n === 0) {
    out('INFO', "settings 'tally.sync'", 'none yet: sync is off until an admin saves the Tally Sync settings and turns it on');
} else {
    out((int) $row['valid'] === $n ? 'PASS' : 'FAIL', "settings 'tally.sync' rows are valid JSON", (int) $row['valid'] . " of $n");
    out('INFO', "settings 'tally.sync'", "$n tenant(s), sync turned on for " . (int) $row['enabled']);
}

// ---- The three new tables (pre: normally absent; post: must exist exactly as the migration creates them) -----------
$new = [
    'tally_sync_jobs' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'entity_type' => 'varchar(30)',
        'entity_key' => 'varchar(191)', 'label' => 'varchar(200)', 'document_date' => 'date',
        'amount' => 'decimal(14,2)', 'tally_name' => 'varchar(200)', 'voucher_number' => 'varchar(60)',
        'seq_no' => 'int(11)', 'meta_json' => 'text', 'priority' => 'smallint(6)',
        'status' => "enum('PENDING','IN_FLIGHT','SYNCED','FAILED','SKIPPED')", 'status_reason' => 'varchar(1000)',
        'error_code' => 'varchar(60)', 'attempts' => 'int(11)', 'next_attempt_at' => 'datetime(3)',
        'lease_token' => 'char(64)', 'lease_expires_at' => 'datetime(3)', 'leased_by_token_id' => 'char(36)',
        'last_attempt_at' => 'datetime(3)', 'synced_at' => 'datetime(3)', 'tally_result' => 'varchar(500)',
        'request_sha256' => 'char(64)', 'request_gz' => 'mediumblob', 'response_gz' => 'mediumblob',
        'resolved_by_user_id' => 'char(36)', 'created_at' => 'datetime(3)', 'updated_at' => 'datetime(3)'],
    'tally_sync_job_deps' => ['job_id' => 'char(36)', 'depends_on_job_id' => 'char(36)'],
    'tally_agent_tokens' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'name' => 'varchar(100)',
        'token_sha256' => 'char(64)', 'token_hint' => 'varchar(8)', 'created_by_user_id' => 'char(36)',
        'created_at' => 'datetime(3)', 'revoked_at' => 'datetime(3)', 'revoked_by_user_id' => 'char(36)',
        'last_seen_at' => 'datetime(3)', 'last_seen_ip' => 'varchar(45)', 'agent_version' => 'varchar(40)',
        'agent_host' => 'varchar(120)', 'tally_status_json' => 'text'],
];
$keys = [
    'tally_sync_jobs' => ['PRIMARY' => [true, 'id'], 'uq_tally_sync_jobs_entity' => [true, 'tenant_id,entity_type,entity_key'],
        'ix_tally_sync_jobs_queue' => [false, 'tenant_id,status,priority,document_date'],
        'ix_tally_sync_jobs_type' => [false, 'tenant_id,entity_type,status'], 'ix_tally_sync_jobs_name' => [false, 'tenant_id,entity_type,tally_name']],
    'tally_sync_job_deps' => ['PRIMARY' => [true, 'job_id,depends_on_job_id'], 'ix_tally_sync_job_deps_dep' => [false, 'depends_on_job_id']],
    'tally_agent_tokens' => ['PRIMARY' => [true, 'id'], 'uq_tally_agent_tokens_hash' => [true, 'token_sha256'],
        'ix_tally_agent_tokens_tenant' => [false, 'tenant_id,revoked_at']],
];
$foreignKeys = [
    'fk_tally_sync_jobs_tenant' => ['tally_sync_jobs', 'tenant_id', 'tenants', 'id'],
    'fk_tally_sync_job_deps_job' => ['tally_sync_job_deps', 'job_id', 'tally_sync_jobs', 'id'],
    'fk_tally_sync_job_deps_dep' => ['tally_sync_job_deps', 'depends_on_job_id', 'tally_sync_jobs', 'id'],
    'fk_tally_agent_tokens_tenant' => ['tally_agent_tokens', 'tenant_id', 'tenants', 'id'],
];
$present = [];
foreach ($new as $table => $want) {
    $info = tableInfo($table);
    if ($info === null) {
        out($phase === 'pre' ? 'INFO' : 'FAIL', "table $table", 'absent' . ($phase === 'pre' ? ' (expected before migrating)' : ''));
        continue;
    }
    $present[$table] = true;
    $have = columnsOf($table);
    $bad = [];
    foreach ($want as $c => $type) {
        if (!isset($have[$c])) {
            $bad[] = "$c missing";
        } elseif ($have[$c]['type'] !== $type) {
            $bad[] = "$c is {$have[$c]['type']} (want $type)";
        }
    }
    foreach (array_diff_key($have, $want) as $c => $unused) {
        $bad[] = "unexpected column $c";
    }
    if ($info['engine'] !== 'InnoDB' || $info['collation'] !== 'utf8mb4_unicode_ci') {
        $bad[] = "{$info['engine']} / {$info['collation']} (want InnoDB / utf8mb4_unicode_ci)";
    }
    $indexes = indexesOf($table);
    foreach ($keys[$table] as $name => [$unique, $cols]) {
        if (($indexes[$name] ?? null) !== [$unique, $cols]) {
            $bad[] = "index $name " . (isset($indexes[$name]) ? 'differs' : 'missing') . " (want " . ($unique ? 'UNIQUE ' : '') . "($cols))";
        }
    }
    $rows = (int) Database::scalar("SELECT COUNT(*) FROM `$table`");
    out($bad === [] ? 'PASS' : 'FAIL', "table $table", $bad === [] ? 'as created by 2026_11_21_tally_sync.sql; rows: ' . $rows : implode('; ', $bad));
}
foreach ($foreignKeys as $name => [$table, $column, $refTable, $refColumn]) {
    if (!isset($present[$table])) {
        continue;
    }
    $fk = Database::selectOne('SELECT k.column_name AS c, k.referenced_table_name AS rt, k.referenced_column_name AS rc, r.delete_rule AS del
        FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r
          ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name AND r.table_name = k.table_name
        WHERE k.table_schema = DATABASE() AND k.table_name = :t AND k.constraint_name = :n', ['t' => $table, 'n' => $name]);
    $ok = $fk !== null && [$fk['c'], $fk['rt'], $fk['rc'], $fk['del']] === [$column, $refTable, $refColumn, 'CASCADE'];
    out($ok ? 'PASS' : 'FAIL', "foreign key $name", "$table.$column -> $refTable.$refColumn" . ($fk === null ? ' missing' : ''));
}

// ---- Migration ledger -----------------------------------------------------------------------------------------------
if (tableInfo('schema_migrations') !== null) {
    $rec = (int) Database::scalar("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_11_21_tally_sync.sql'");
    out($rec === 1 ? 'PASS' : ($phase === 'pre' ? 'INFO' : 'WARN'), 'ledger: 2026_11_21_tally_sync.sql', $rec === 1 ? 'recorded' : 'not recorded yet');
} else {
    out('INFO', 'ledger', 'schema_migrations table not present');
}

// ---- Existing rows (re-release safe): counts and consistency, never emptiness --------------------------------------
if (isset($present['tally_sync_jobs'])) {
    $counts = Database::select('SELECT status, COUNT(*) AS n FROM tally_sync_jobs GROUP BY status ORDER BY status');
    out('INFO', 'sync jobs by status', $counts === [] ? 'none' : implode(', ', array_map(static fn (array $r): string => "{$r['status']} {$r['n']}", $counts)));
    $broken = (int) Database::scalar("SELECT COUNT(*) FROM tally_sync_jobs
        WHERE status = 'SYNCED' AND (synced_at IS NULL OR request_sha256 IS NULL OR request_gz IS NULL)");
    out($broken === 0 ? 'PASS' : 'FAIL', 'every SYNCED job keeps the XML that was sent and its time', "$broken incomplete");
    $tenantless = (int) Database::scalar('SELECT COUNT(*) FROM tally_sync_jobs j LEFT JOIN tenants t ON t.id = j.tenant_id WHERE t.id IS NULL');
    out($tenantless === 0 ? 'PASS' : 'FAIL', 'every sync job belongs to an existing tenant', "$tenantless orphaned");
}
if (isset($present['tally_agent_tokens'])) {
    $t = Database::selectOne('SELECT COUNT(*) AS n, SUM(revoked_at IS NULL) AS active, MAX(last_seen_at) AS seen FROM tally_agent_tokens');
    out('INFO', 'agent tokens', sprintf('%d created, %d active, last agent contact %s (UTC)', (int) $t['n'], (int) $t['active'], $t['seen'] ?? 'never'));
}

exit($failed ? 1 : 0);
