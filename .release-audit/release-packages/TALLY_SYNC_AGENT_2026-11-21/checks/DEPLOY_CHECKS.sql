-- Tally sync agent release — deployment checks (README §3–§6).
-- PRIMARY CHECK: php scripts/tally_sync_deploy_check.php --phase=pre|post — it connects through the APPLICATION's own
-- .env and Database class. This file is the manual equivalent, for a mysql client session.
-- Sections A, C and D are READ-ONLY SELECTs. The only write in this file is the labelled schema_migrations INSERT in
-- section B3 (the deployment ledger). Nothing here creates orders, invoices, payments, sync jobs or agent tokens.
-- Run section by section; do not run the whole file blindly.

-- =====================================================================================================
-- A. BEFORE MIGRATING
-- =====================================================================================================
-- A1 — the three new tables must be ABSENT (expect 0). On a re-run they are present: the migration is then a no-op.
SELECT COUNT(*) AS new_tables_present FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens');

-- A2 — the ledger has not recorded it yet (expect 0 rows).
SELECT filename, applied_at FROM schema_migrations WHERE filename = '2026_11_21_tally_sync.sql';

-- A3 — spot check of live columns the sync reads that came from later migrations (expect present = 1 on every row).
SELECT 'refunds.recorded_at' AS needed, COUNT(*) AS present FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'refunds' AND column_name = 'recorded_at'
UNION ALL SELECT 'payments.reversal_reason', COUNT(*) FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'payments' AND column_name = 'reversal_reason'
UNION ALL SELECT 'invoice_issue_snapshots.state_code', COUNT(*) FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'invoice_issue_snapshots' AND column_name = 'state_code'
UNION ALL SELECT 'ca_export_batch_invoices.invoice_id', COUNT(*) FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'ca_export_batch_invoices' AND column_name = 'invoice_id'
UNION ALL SELECT 'tenants.is_active', COUNT(*) FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'tenants' AND column_name = 'is_active';

-- =====================================================================================================
-- B. AFTER MIGRATING
-- =====================================================================================================
-- B1 — the three tables, InnoDB, same collation as invoices (expect 3 rows, InnoDB, utf8mb4_unicode_ci).
SELECT table_name, engine, table_collation,
       (SELECT table_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'invoices') AS invoices_collation
  FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens')
 ORDER BY table_name;

-- B2 — for the record: compare with database/migrations/2026_11_21_tally_sync.sql.
SHOW CREATE TABLE tally_sync_jobs;
SHOW CREATE TABLE tally_sync_job_deps;
SHOW CREATE TABLE tally_agent_tokens;

-- B3 — WRITE (deployment ledger), once, after B1 shows 3 compatible tables.
INSERT IGNORE INTO schema_migrations (filename, applied_at, verified_at, verified_via, notes)
VALUES ('2026_11_21_tally_sync.sql', UTC_TIMESTAMP(3), UTC_TIMESTAMP(3), 'post-apply reconciliation (tally_sync_deploy_check.php --phase=post)',
        'Tally sync agent release; additive: tally_sync_jobs, tally_sync_job_deps, tally_agent_tokens');

-- B4 — deploying sends nothing: expect 0 queued items, 0 tokens, and no company with sync enabled.
SELECT (SELECT COUNT(*) FROM tally_sync_jobs) AS queued_items,
       (SELECT COUNT(*) FROM tally_agent_tokens WHERE revoked_at IS NULL) AS active_tokens,
       (SELECT COUNT(*) FROM settings WHERE `key` = 'tally.sync' AND value LIKE '%"enabled":true%') AS companies_with_sync_on;

-- =====================================================================================================
-- C. AFTER GO-LIVE (once an admin has turned sync on) — READ-ONLY
-- =====================================================================================================
-- C1 — queue by type and status.
SELECT entity_type, status, COUNT(*) AS n FROM tally_sync_jobs GROUP BY entity_type, status ORDER BY entity_type, status;

-- C2 — what TallyPrime refused, with its message (also on the Tally Sync screen).
SELECT label, voucher_number, document_date, error_code, LEFT(status_reason, 200) AS reason, attempts, updated_at
  FROM tally_sync_jobs WHERE status = 'FAILED' ORDER BY updated_at DESC LIMIT 50;

-- C3 — agent heartbeat (last_seen_at is UTC; a connected agent is seen at least every minute).
SELECT name, CONCAT('…', token_hint) AS token, last_seen_at, agent_version, agent_host, LEFT(tally_status_json, 200) AS tally
  FROM tally_agent_tokens WHERE revoked_at IS NULL ORDER BY last_seen_at DESC;

-- C4 — every voucher sent is in its document's own number series: invoices / credit notes keep the SADMS number.
SELECT j.voucher_number, i.invoice_number FROM tally_sync_jobs j JOIN invoices i ON i.id = j.entity_key
 WHERE j.entity_type = 'SALES_INVOICE' AND j.status = 'SYNCED' AND j.voucher_number <> i.invoice_number;   -- expect 0 rows

-- =====================================================================================================
-- D. BEFORE ANY ROLLBACK — READ-ONLY. Keep this list with the release record: it is what is in Tally.
-- =====================================================================================================
SELECT entity_type, voucher_number, document_date, amount, synced_at, label
  FROM tally_sync_jobs
 WHERE status = 'SYNCED' AND entity_type NOT IN ('UNIT', 'LEDGER', 'STOCK_ITEM', 'PARTY')
 ORDER BY document_date, entity_type, voucher_number;
