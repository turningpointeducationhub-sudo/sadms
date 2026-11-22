<?php declare(strict_types=1);

/**
 * READ-ONLY deployment check for the Tally sync agent release (.release-audit/release-packages/TALLY_SYNC_AGENT_2026-11-21).
 *
 *   php scripts/tally_sync_deploy_check.php [--phase=pre|post] [--env=path/to/.env]
 *   (preflight without installing it:  cd <app>/src && php -- --phase=pre --env=../.env < tally_sync_deploy_check.php)
 *
 * Connects exactly as the application does (Config::load of the app's .env + App\Core\Database). Issues SELECTs
 * only — plus one GET_LOCK/RELEASE_LOCK pair on a lock name of its own, to prove the named lock the sync queue relies
 * on works. No INSERT/UPDATE/DELETE/DDL, no SET of any variable, no Audit::record(). Safe to re-run.
 *
 *   --phase=pre   before migrating: PHP extensions the new code needs; every live column the sync reads; the three
 *                 new tables absent (or, on a re-run, present and compatible).
 *   --phase=post  after migrating: the three tables' columns, keys, engine, collation and foreign keys; the
 *                 migration ledger row; sync still OFF (nothing queued, no agent token) until an admin turns it on.
 * Exit code 1 if any FAIL line was printed.
 */

require __DIR__ . '/../src/autoload.php';

use App\Core\Config;
use App\Core\Database;

$opts = getopt('', ['phase::', 'env::']);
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
function cols(string $table): array
{
    $rows = Database::select('SELECT column_name AS c, column_type AS t, is_nullable AS n FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $table]);

    return array_column($rows, null, 'c');
}
function tableInfo(string $table): ?array
{
    return Database::selectOne('SELECT engine AS engine, table_collation AS collation FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $table]);
}

echo 'database: ' . Database::scalar('SELECT DATABASE()') . "   phase: $phase\n";
out('INFO', 'server', 'MariaDB/MySQL ' . Database::scalar('SELECT VERSION()') . ', PHP ' . PHP_VERSION);

// ---- PHP: what the new code calls --------------------------------------------------------------------------
version_compare(PHP_VERSION, '8.1.0', '>=') ? out('PASS', 'PHP 8.1 or newer') : out('FAIL', 'PHP 8.1 or newer', PHP_VERSION);
foreach (['pdo_mysql' => 'database', 'bcmath' => 'decimal money (Money)', 'mbstring' => 'names and messages', 'zlib' => 'stored XML (gzdeflate / gzinflate)'] as $ext => $why) {
    extension_loaded($ext) ? out('PASS', "extension $ext", $why) : out('FAIL', "extension $ext missing", $why);
}
function_exists('gzdeflate') && function_exists('gzinflate') ? out('PASS', 'gzdeflate / gzinflate available') : out('FAIL', 'gzdeflate / gzinflate missing');

// ---- Live columns the sync reads (all READ-ONLY for the sync) ----------------------------------------------------
$needed = [
    'invoices' => ['id', 'tenant_id', 'order_id', 'retailer_id', 'invoice_number', 'invoice_date', 'is_inter_state', 'place_of_supply',
        'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'round_off', 'total_amount'],
    'orders' => ['id', 'tenant_id', 'order_number', 'status', 'deleted_at', 'cancel_reason', 'delivery_address_id'],
    'order_items' => ['id', 'order_id', 'product_id', 'product_name', 'unit_code', 'quantity', 'tax_rate', 'taxable_amount',
        'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'created_at'],
    'credit_notes' => ['id', 'tenant_id', 'invoice_id', 'retailer_id', 'credit_note_number', 'status', 'reason', 'is_inter_state',
        'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount', 'round_off', 'total_amount', 'finalized_at', 'created_at'],
    'credit_note_items' => ['id', 'credit_note_id', 'order_item_id', 'quantity', 'tax_rate', 'taxable_amount', 'cgst_amount',
        'sgst_amount', 'igst_amount', 'cess_amount', 'created_at'],
    'payments' => ['id', 'tenant_id', 'order_id', 'retailer_id', 'amount', 'method', 'reference', 'paid_on', 'created_at', 'reversed_at', 'reversal_reason'],
    'refunds' => ['id', 'tenant_id', 'order_id', 'retailer_id', 'amount', 'method', 'reference', 'payout_date', 'recorded_at', 'corrected_at', 'correction_reason'],
    'retailers' => ['id', 'tenant_id', 'code', 'shop_name', 'owner_name', 'phone', 'email', 'gstin', 'pan'],
    'retailer_addresses' => ['id', 'retailer_id', 'address_line1', 'address_line2', 'city', 'state_code', 'pincode', 'is_default', 'created_at'],
    'products' => ['id', 'tenant_id', 'name', 'sku', 'hsn_code', 'unit_id', 'tax_rate_id'],
    'units' => ['id', 'code', 'name', 'decimal_places'],
    'tax_rates' => ['id', 'rate', 'cess_rate'],
    'tenants' => ['id', 'is_active'],
    'settings' => ['id', 'tenant_id', 'key', 'value'],
    'audit_logs' => ['id', 'tenant_id', 'user_id', 'action', 'entity_type', 'entity_id', 'description', 'changes', 'ip_address'],
    'invoice_issue_snapshots' => ['invoice_id', 'tenant_id', 'party_name', 'gstin', 'address_line1', 'city', 'pincode', 'state_code', 'invoice_business_date'],
    'ca_export_batches' => ['id', 'tenant_id', 'batch_number', 'issues_json'],
    'ca_export_batch_invoices' => ['batch_id', 'tenant_id', 'invoice_id'],
];
foreach ($needed as $table => $columns) {
    $have = cols($table);
    if ($have === []) {
        out('FAIL', "table $table", 'missing');
        continue;
    }
    $missing = array_values(array_diff($columns, array_keys($have)));
    $missing === [] ? out('PASS', "columns read from $table", count($columns) . ' present')
        : out('FAIL', "columns read from $table", 'missing: ' . implode(', ', $missing));
}
$invoiceCollation = tableInfo('invoices')['collation'] ?? null;
out('INFO', 'invoices collation', (string) $invoiceCollation);

// ---- The named lock the queue serialises on ----------------------------------------------------------------
$lock = (int) Database::scalar("SELECT GET_LOCK('sadms_tally_deploy_check', 2)");
Database::scalar("SELECT RELEASE_LOCK('sadms_tally_deploy_check')");
$lock === 1 ? out('PASS', 'GET_LOCK available', 'the sync queue serialises planning on a per-company named lock') : out('FAIL', 'GET_LOCK unavailable');

// ---- The three new tables ------------------------------------------------------------------------------------------
$expect = [
    'tally_sync_jobs' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'entity_type' => 'varchar(30)', 'entity_key' => 'varchar(191)',
        'label' => 'varchar(200)', 'document_date' => 'date', 'amount' => 'decimal(14,2)', 'tally_name' => 'varchar(200)', 'voucher_number' => 'varchar(60)',
        'seq_no' => 'int', 'meta_json' => 'text', 'priority' => 'smallint', 'status' => "enum('PENDING','IN_FLIGHT','SYNCED','FAILED','SKIPPED')",
        'status_reason' => 'varchar(1000)', 'error_code' => 'varchar(60)', 'attempts' => 'int', 'next_attempt_at' => 'datetime(3)', 'lease_token' => 'char(64)',
        'lease_expires_at' => 'datetime(3)', 'leased_by_token_id' => 'char(36)', 'last_attempt_at' => 'datetime(3)', 'synced_at' => 'datetime(3)',
        'tally_result' => 'varchar(500)', 'request_sha256' => 'char(64)', 'request_gz' => 'mediumblob', 'response_gz' => 'mediumblob',
        'resolved_by_user_id' => 'char(36)', 'created_at' => 'datetime(3)', 'updated_at' => 'datetime(3)'],
    'tally_sync_job_deps' => ['job_id' => 'char(36)', 'depends_on_job_id' => 'char(36)'],
    'tally_agent_tokens' => ['id' => 'char(36)', 'tenant_id' => 'char(36)', 'name' => 'varchar(100)', 'token_sha256' => 'char(64)', 'token_hint' => 'varchar(8)',
        'created_by_user_id' => 'char(36)', 'created_at' => 'datetime(3)', 'revoked_at' => 'datetime(3)', 'revoked_by_user_id' => 'char(36)',
        'last_seen_at' => 'datetime(3)', 'last_seen_ip' => 'varchar(45)', 'agent_version' => 'varchar(40)', 'agent_host' => 'varchar(120)', 'tally_status_json' => 'text'],
];
$present = array_filter(array_keys($expect), static fn (string $t): bool => tableInfo($t) !== null);
if ($phase === 'pre' && $present === []) {
    out('PASS', 'new tables', 'tally_sync_jobs, tally_sync_job_deps, tally_agent_tokens absent — migration not applied yet (expected)');
} elseif ($phase === 'pre' && count($present) !== count($expect)) {
    out('FAIL', 'new tables', 'only some exist (' . implode(', ', $present) . ') — investigate before migrating');
} else {
    if ($phase === 'pre') {
        out('INFO', 'new tables', 'already present — re-running the migration is a no-op; checking them as in --phase=post');
    }
    foreach ($expect as $table => $columns) {
        $info = tableInfo($table);
        if ($info === null) {
            out('FAIL', "table $table", 'missing — apply 2026_11_21_tally_sync.sql');
            continue;
        }
        $have = cols($table);
        $wrong = [];
        foreach ($columns as $c => $type) {
            // Type names compared in lower case, enum values exactly as written; MariaDB's int(11) / smallint(6) display
            // width is irrelevant.
            $got = isset($have[$c]) ? preg_replace('/^(int|smallint)\(\d+\)/', '$1',
                (string) preg_replace_callback('/^[a-z]+/i', static fn (array $m): string => strtolower($m[0]), (string) $have[$c]['t'])) : null;
            if ($got !== $type) {
                $wrong[] = "$c=" . ($got ?? 'missing') . " (want $type)";
            }
        }
        $wrong === [] ? out('PASS', "columns of $table", count($columns) . ' as expected') : out('FAIL', "columns of $table", implode('; ', $wrong));
        $info['engine'] === 'InnoDB' ? out('PASS', "$table engine InnoDB") : out('FAIL', "$table engine", (string) $info['engine']);
        $info['collation'] === 'utf8mb4_unicode_ci' && ($invoiceCollation === null || $invoiceCollation === 'utf8mb4_unicode_ci')
            ? out('PASS', "$table collation", 'utf8mb4_unicode_ci, same as invoices')
            : out('FAIL', "$table collation", "$table={$info['collation']}, invoices=$invoiceCollation");
    }
    $keys = [];
    foreach (Database::select("SELECT table_name AS t, index_name AS i, non_unique AS nu, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS c
                                 FROM information_schema.statistics
                                WHERE table_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens')
                                GROUP BY table_name, index_name, non_unique") as $k) {
        $keys["{$k['t']}.{$k['i']}"] = [(int) $k['nu'], $k['c']];
    }
    foreach (['tally_sync_jobs.PRIMARY' => [0, 'id'], 'tally_sync_jobs.uq_tally_sync_jobs_entity' => [0, 'tenant_id,entity_type,entity_key'],
        'tally_sync_jobs.ix_tally_sync_jobs_queue' => [1, 'tenant_id,status,priority,document_date'],
        'tally_sync_job_deps.PRIMARY' => [0, 'job_id,depends_on_job_id'], 'tally_agent_tokens.PRIMARY' => [0, 'id'],
        'tally_agent_tokens.uq_tally_agent_tokens_hash' => [0, 'token_sha256']] as $name => $want) {
        ($keys[$name] ?? null) === $want ? out('PASS', "key $name", $want[1]) : out('FAIL', "key $name",
            isset($keys[$name]) ? "is ({$keys[$name][1]}, non_unique={$keys[$name][0]})" : 'missing');
    }
    $fks = array_column(Database::select("SELECT constraint_name AS n FROM information_schema.referential_constraints
        WHERE constraint_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens')"), 'n');
    $missingFk = array_diff(['fk_tally_sync_jobs_tenant', 'fk_tally_sync_job_deps_job', 'fk_tally_sync_job_deps_dep', 'fk_tally_agent_tokens_tenant'], $fks);
    $missingFk === [] ? out('PASS', 'foreign keys', '4 present') : out('FAIL', 'foreign keys missing', implode(', ', $missingFk));

    // Ledger: production records applied migrations in schema_migrations (CA release, 2026-10-04).
    if (tableInfo('schema_migrations') === null) {
        out('WARN', 'migration ledger', 'no schema_migrations table here — record the migration in database/MIGRATIONS.md');
    } else {
        Database::scalar("SELECT COUNT(*) FROM schema_migrations WHERE filename = '2026_11_21_tally_sync.sql'") > 0
            ? out('PASS', 'migration ledger', '2026_11_21_tally_sync.sql recorded in schema_migrations')
            : out($phase === 'post' ? 'WARN' : 'INFO', 'migration ledger', 'not recorded yet — run checks/DEPLOY_CHECKS.sql section B3 after applying');
    }

    // Deploying sends nothing: sync stays off until an admin configures it on the Tally Sync screen.
    $jobs = (int) Database::scalar('SELECT COUNT(*) FROM tally_sync_jobs');
    $tokens = (int) Database::scalar('SELECT COUNT(*) FROM tally_agent_tokens WHERE revoked_at IS NULL');
    $enabled = 0;
    foreach (Database::select("SELECT value FROM settings WHERE `key` = 'tally.sync'") as $row) {
        $enabled += (json_decode((string) $row['value'], true)['enabled'] ?? false) === true ? 1 : 0;
    }
    out('INFO', 'sync state', sprintf('%d queued item(s), %d active agent token(s), sync enabled for %d company(ies)', $jobs, $tokens, $enabled));
    if ($enabled === 0) {
        out('PASS', 'sync is off', 'nothing will be sent to Tally until an admin turns it on (after the CA scratch-company test)');
    }
}

echo $failed ? "\nRESULT: FAIL — do not continue.\n" : "\nRESULT: all checks passed.\n";
exit($failed ? 1 : 0);
