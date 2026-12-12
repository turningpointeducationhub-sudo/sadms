-- Tally sync agent release (TALLY_SYNC_AGENT_2026-11-21) — manual SQL checks (README §3, §4, §6).
-- PRIMARY CHECK: php tools/tally_sync_deploy_check.php --app=<application root> --phase=pre|post. It connects through the
-- application's own .env and Database class and checks every column the sync uses (168) with its type. This file is the
-- manual equivalent, plus the checks for after go-live (C) and before any rollback (D).
-- Sections A, B1-B5, C and D are READ-ONLY SELECTs. The only write in this file is the labelled schema_migrations INSERT
-- in B6, which `bash tools/apply_migration.sh --record-ledger` performs for you. Nothing here creates orders, invoices,
-- payments, sync jobs or agent tokens. Run section by section; do not run the whole file blindly.

-- =====================================================================================================================
-- A. BEFORE MIGRATING
-- =====================================================================================================================
-- A1 — the three new tables. First deployment: 0 rows. On a retry or re-release they may exist WITH ROWS: that is
-- expected; check them with section B and NEVER drop or empty them.
SELECT table_name, table_rows FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens');

-- A2 — the new foreign keys point at tenants.id: expect char(36), utf8mb4_unicode_ci, InnoDB
SELECT c.column_type, c.collation_name, t.engine
  FROM information_schema.columns c
  JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
 WHERE c.table_schema = DATABASE() AND c.table_name = 'tenants' AND c.column_name = 'id';

-- A3 — the sync settings are one JSON row per tenant in `settings` under key 'tally.sync', written with
-- ON DUPLICATE KEY UPDATE: expect the unique key uq_settings = tenant_id,key; and 0 'tally.sync' rows before first use
SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols FROM information_schema.statistics
 WHERE table_schema = DATABASE() AND table_name = 'settings' AND non_unique = 0 GROUP BY index_name;
SELECT COUNT(*) AS tally_sync_settings_rows FROM settings WHERE `key` = 'tally.sync';

-- A4 — a sample of existing columns the sync reads (expect 8 rows; the PHP check verifies all 168 and their types)
SELECT table_name, column_name, column_type FROM information_schema.columns
 WHERE table_schema = DATABASE()
   AND (table_name, column_name) IN (('invoices', 'round_off'), ('invoices', 'place_of_supply'), ('credit_notes', 'finalized_at'),
        ('payments', 'reversed_at'), ('refunds', 'payout_date'), ('order_items', 'is_free_item'), ('retailers', 'gstin'),
        ('products', 'hsn_code'))
 ORDER BY table_name, column_name;

-- =====================================================================================================================
-- B. AFTER APPLYING 2026_11_21_tally_sync.sql, BEFORE ANY NEW PHP — the schema must match exactly
-- =====================================================================================================================
-- B1 — expect 3 rows, InnoDB, utf8mb4_unicode_ci
SELECT table_name, engine, table_collation FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens')
 ORDER BY table_name;

-- B2 — column counts: expect tally_agent_tokens 14, tally_sync_job_deps 2, tally_sync_jobs 29
-- (tally_sync_jobs: request_gz and response_gz mediumblob; status enum('PENDING','IN_FLIGHT','SYNCED','FAILED','SKIPPED'))
SELECT table_name, COUNT(*) AS columns_count FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens')
 GROUP BY table_name ORDER BY table_name;
SELECT column_name, column_type, is_nullable FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'tally_sync_jobs' ORDER BY ordinal_position;

-- B3 — keys. Expect: tally_agent_tokens PRIMARY(id), uq_tally_agent_tokens_hash(token_sha256) unique,
-- ix_tally_agent_tokens_tenant(tenant_id,revoked_at); tally_sync_job_deps PRIMARY(job_id,depends_on_job_id),
-- ix_tally_sync_job_deps_dep(depends_on_job_id); tally_sync_jobs PRIMARY(id),
-- uq_tally_sync_jobs_entity(tenant_id,entity_type,entity_key) unique — this is what stops an invoice being queued twice —,
-- ix_tally_sync_jobs_queue, ix_tally_sync_jobs_type, ix_tally_sync_jobs_name
SELECT table_name, index_name, non_unique, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols
  FROM information_schema.statistics
 WHERE table_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens')
 GROUP BY table_name, index_name, non_unique ORDER BY table_name, index_name;

-- B4 — foreign keys: expect 4 rows, all ON DELETE CASCADE (jobs and tokens -> tenants; job deps -> jobs, twice)
SELECT constraint_name, table_name, referenced_table_name, delete_rule FROM information_schema.referential_constraints
 WHERE constraint_schema = DATABASE() AND table_name IN ('tally_sync_jobs', 'tally_sync_job_deps', 'tally_agent_tokens')
 ORDER BY constraint_name;

-- B5 — row counts: 0 on a first deployment. Deploying queues nothing: jobs appear only once an admin uses the Tally
-- Sync screen (or the agent polls with sync turned on).
SELECT (SELECT COUNT(*) FROM tally_sync_jobs) AS jobs, (SELECT COUNT(*) FROM tally_sync_job_deps) AS deps,
       (SELECT COUNT(*) FROM tally_agent_tokens) AS tokens;

-- B6 — LEDGER WRITE (the only write in this file; tools/apply_migration.sh --record-ledger does exactly this after the
-- PHP check passes). INSERT IGNORE: a re-release never duplicates or overwrites an existing ledger row.
-- INSERT IGNORE INTO schema_migrations (filename, applied_at, verified_at, verified_via, notes) VALUES
--   ('2026_11_21_tally_sync.sql', UTC_TIMESTAMP(3), UTC_TIMESTAMP(3), 'tally_sync_deploy_check.php --phase=post',
--    'TALLY_SYNC_AGENT_2026-11-21 release; sha256 11686aa028d7096297d8f6a4dd30576ea1955715e834892eca2fe1bd86321d81');

-- =====================================================================================================================
-- C. AFTER GO-LIVE (sync turned on, agent running) — monitoring; the Tally Sync screen shows the same
-- =====================================================================================================================
-- C1 — work by kind and status. FAILED = TallyPrime refused it and an admin must act (screen: Retry / Skip / rename).
SELECT entity_type, status, COUNT(*) AS jobs, MIN(document_date) AS first_date, MAX(document_date) AS last_date
  FROM tally_sync_jobs GROUP BY entity_type, status ORDER BY entity_type, status;

-- C2 — what needs attention, oldest first
SELECT label, entity_type, status, error_code, LEFT(status_reason, 200) AS reason, attempts, last_attempt_at
  FROM tally_sync_jobs WHERE status IN ('FAILED', 'IN_FLIGHT') OR (status = 'PENDING' AND attempts > 0)
 ORDER BY document_date, label LIMIT 50;

-- C3 — agent heartbeat: expect one active token whose last_seen_at is minutes old while the office PC is on
SELECT name, token_hint, created_at, revoked_at, last_seen_at, agent_version, agent_host
  FROM tally_agent_tokens ORDER BY created_at;

-- C4 — the latest vouchers TallyPrime accepted
SELECT label, voucher_number, document_date, amount, synced_at, tally_result
  FROM tally_sync_jobs WHERE status = 'SYNCED' ORDER BY synced_at DESC LIMIT 20;

-- =====================================================================================================================
-- D. BEFORE ANY CODE ROLLBACK OR WHEN STOPPING THE SYNC — record what is already in Tally
-- =====================================================================================================================
-- Keep this output with the release record. SYNCED rows are the only record of what the agent posted into Tally (with the
-- exact XML in request_gz and TallyPrime's answer in response_gz). The rows stay in the database through any rollback.
-- D1 — totals of what Tally has received, by kind
SELECT entity_type, COUNT(*) AS synced, MIN(document_date) AS first_date, MAX(document_date) AS last_date, SUM(amount) AS amount
  FROM tally_sync_jobs WHERE status = 'SYNCED' GROUP BY entity_type ORDER BY entity_type;
-- D2 — vouchers being sent right now (IN_FLIGHT): turn sync off on the screen and wait until this is empty, or note
-- them: TallyPrime may have accepted them without SADMS hearing back. Re-sending one later alters it in Tally rather than
-- duplicating it (vouchers are keyed by REMOTEID; the CA checklist item 9 confirms this on the real TallyPrime).
SELECT label, voucher_number, last_attempt_at, lease_expires_at FROM tally_sync_jobs WHERE status = 'IN_FLIGHT';
-- D3 — the list of voucher numbers in Tally (export it before any decision to stop using the agent)
SELECT entity_type, voucher_number, document_date, amount, synced_at
  FROM tally_sync_jobs WHERE status = 'SYNCED' AND voucher_number IS NOT NULL ORDER BY document_date, voucher_number;
