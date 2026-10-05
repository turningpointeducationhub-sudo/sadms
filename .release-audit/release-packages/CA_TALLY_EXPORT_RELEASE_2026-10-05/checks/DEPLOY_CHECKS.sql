-- CA / Tally export + invoice issue snapshot — deployment checks (README §7).
-- PRIMARY CHECK: php scripts/ca_export_deploy_check.php --phase=pre|post [--since=...] — it connects through the
-- APPLICATION's own .env and Database class, so it reports the effective application connection time zone. This
-- SQL file is the manual equivalent; a time zone read from a separate mysql client session (A3) may differ from
-- the application's and is informational only.
-- Sections A, C and D are READ-ONLY SELECTs. The only write in this file is the labelled schema_migrations INSERT
-- in section B (the deployment ledger). Nothing here creates orders, invoices, payments or export batches.
-- Run section by section; do not run the whole file blindly.

-- =====================================================================================================
-- A. BEFORE MIGRATING — live columns the new code reads (expect 3 rows, each present = 1)
-- =====================================================================================================
-- A1/A2
SELECT 'invoices.invoice_date' AS needed, COUNT(*) AS present FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'invoices' AND column_name = 'invoice_date'
UNION ALL
SELECT 'retailers.gstin', COUNT(*) FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'retailers' AND column_name = 'gstin'
UNION ALL
SELECT 'retailer_addresses.state_code', COUNT(*) FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'retailer_addresses' AND column_name = 'state_code';

-- A3 — INFORMATIONAL. Since the 2026-10-05 fix, new invoice_date values are written explicitly in UTC from PHP,
-- so this zone no longer affects new invoices or snapshots. It shows what CURRENT_TIMESTAMP defaults produced.
SELECT @@session.time_zone AS session_tz, @@global.time_zone AS global_tz, @@system_time_zone AS system_tz,
       TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS session_offset;

-- A3b — LEGACY STORAGE DIAGNOSTIC. invoice_date (session-default, before the fix) vs orders.dispatched_at (PHP UTC,
-- same transaction). diff 00:00 on every row = historical invoice dates are UTC. Any 05:30 rows were stored as IST
-- wall time: the export flags each (LEGACY_TIMESTAMP_NOT_UTC); nothing is rewritten.
SELECT TIME_FORMAT(TIMEDIFF(i.invoice_date, o.dispatched_at), '%H:%i') AS diff, COUNT(*) AS invoices,
       MIN(i.invoice_date) AS first_issued, MAX(i.invoice_date) AS last_issued
  FROM invoices i JOIN orders o ON o.id = i.order_id
 WHERE o.dispatched_at IS NOT NULL AND ABS(TIMESTAMPDIFF(SECOND, o.dispatched_at, i.invoice_date)) < 6 * 3600
 GROUP BY diff ORDER BY invoices DESC;

-- A4 — which new tables already exist. First deployment: 0 rows. Retry / re-release: they may exist WITH DATA —
-- that is expected; verify them with section B and NEVER drop or empty them.
SELECT table_name FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name IN ('ca_export_batches', 'ca_export_batch_invoices', 'invoice_issue_snapshots');

-- =====================================================================================================
-- B. AFTER APPLYING BOTH MIGRATIONS, BEFORE ANY NEW PHP — schema must match exactly
-- =====================================================================================================
-- B1 — all three tables, InnoDB (expect 3 rows, engine InnoDB)
SELECT table_name, engine, table_collation FROM information_schema.tables
 WHERE table_schema = DATABASE() AND table_name IN ('ca_export_batches', 'ca_export_batch_invoices', 'invoice_issue_snapshots')
 ORDER BY table_name;

-- B2 — invoice_issue_snapshots columns (expect exactly 13, in this order):
-- invoice_id char(36) NO | tenant_id char(36) NO | retailer_id char(36) NO | party_name varchar(200) NO |
-- gstin varchar(15) YES | delivery_address_id char(36) YES | address_line1 varchar(191) YES | city varchar(80) YES |
-- pincode varchar(6) YES | state_code varchar(2) YES | invoice_business_date date NO |
-- business_timezone varchar(40) NO | captured_at datetime(3) NO
SELECT column_name, column_type, is_nullable FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'invoice_issue_snapshots' ORDER BY ordinal_position;

-- B3 — ca_export_batches (expect 25 columns incl. file_content mediumblob, import_status enum('GENERATED','CA_CONFIRMED_IMPORTED'))
SELECT column_name, column_type, is_nullable FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'ca_export_batches' ORDER BY ordinal_position;

-- B4 — ca_export_batch_invoices (expect batch_id, tenant_id, invoice_id, invoice_number)
SELECT column_name, column_type, is_nullable FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'ca_export_batch_invoices' ORDER BY ordinal_position;

-- B4b — collation: the new id columns must match invoices.id or the joins fail (expect same value in all 3 rows)
SELECT table_name, column_name, collation_name FROM information_schema.columns
 WHERE table_schema = DATABASE()
   AND ((table_name = 'invoices' AND column_name = 'id')
        OR (table_name IN ('invoice_issue_snapshots', 'ca_export_batch_invoices') AND column_name = 'invoice_id'));

-- B5 — keys (expect: invoice_issue_snapshots PRIMARY(invoice_id) + ix_invoice_issue_snapshots_tenant_date;
--      ca_export_batches PRIMARY + uq_ca_export_batch_number(tenant_id,batch_number) + ix_ca_export_batches_tenant_generated;
--      ca_export_batch_invoices PRIMARY(batch_id,invoice_id) + ix_ca_export_batch_invoices_invoice)
SELECT table_name, index_name, non_unique, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols
  FROM information_schema.statistics
 WHERE table_schema = DATABASE() AND table_name IN ('ca_export_batches', 'ca_export_batch_invoices', 'invoice_issue_snapshots')
 GROUP BY table_name, index_name, non_unique ORDER BY table_name, index_name;

-- B6 — INFORMATIONAL row counts. 0 on a first deployment; on a retry or re-release existing snapshots and batches
-- are KEPT and must not be deleted. Their consistency is checked in C1/C3 and by the PHP script.
SELECT (SELECT COUNT(*) FROM invoice_issue_snapshots) AS snapshots,
       (SELECT COUNT(*) FROM ca_export_batches) AS batches,
       (SELECT COUNT(*) FROM ca_export_batch_invoices) AS batch_invoices;

-- B7 — LEDGER WRITE (the only write in this file): record both migrations once B1–B6 pass. INSERT IGNORE so a
-- re-release never duplicates or overwrites an existing ledger row.
-- INSERT IGNORE INTO schema_migrations (filename, applied_at, verified_at, verified_via) VALUES
--   ('2026_10_04_ca_sales_export_batches.sql', NOW(3), NOW(3), 'post-apply reconciliation (DEPLOY_CHECKS B)'),
--   ('2026_10_05_invoice_issue_snapshots.sql', NOW(3), NOW(3), 'post-apply reconciliation (DEPLOY_CHECKS B)');

-- =====================================================================================================
-- C. AFTER ACTIVATION — the business's NEXT REAL dispatch (never a test order)
-- =====================================================================================================
-- C1 — newest invoices with their snapshot. For invoices issued after activation expect has_snapshot = 1,
-- date_matches = 1 and the buyer fields equal to the retailer record at that moment.
SELECT i.invoice_number, i.invoice_date AS issued_utc,
       s.invoice_id IS NOT NULL AS has_snapshot,
       s.invoice_business_date,
       s.invoice_business_date = DATE(CONVERT_TZ(i.invoice_date, '+00:00', '+05:30')) AS date_matches,
       s.party_name, r.shop_name AS live_shop_name, s.gstin, r.gstin AS live_gstin,
       s.address_line1, s.city, s.pincode
  FROM invoices i
  LEFT JOIN invoice_issue_snapshots s ON s.invoice_id = i.id AND s.tenant_id = i.tenant_id
  LEFT JOIN retailers r ON r.id = i.retailer_id
 ORDER BY i.invoice_date DESC LIMIT 10;

-- C2 — FAILURE SIGNAL: invoices issued after activation WITHOUT a snapshot (expect 0 rows).
-- First set the activation time (UTC), e.g.  SET @activation_utc = '2026-10-20 05:00:00';
SELECT IF(@activation_utc IS NULL, 'STOP: SET @activation_utc FIRST - the C2 result below is meaningless', CONCAT('checking invoices issued since ', @activation_utc)) AS c2_guard;
SELECT i.invoice_number, i.invoice_date FROM invoices i
  LEFT JOIN invoice_issue_snapshots s ON s.invoice_id = i.id
 WHERE i.invoice_date >= @activation_utc AND s.invoice_id IS NULL;

-- C3 — no duplicate or cross-tenant snapshot rows (expect 0 rows)
SELECT s.invoice_id FROM invoice_issue_snapshots s
  LEFT JOIN invoices i ON i.id = s.invoice_id AND i.tenant_id = s.tenant_id AND i.retailer_id = s.retailer_id
 WHERE i.id IS NULL;

-- =====================================================================================================
-- D. BEFORE ANY FULL CODE RESTORE — snapshotted invoices whose reprint would CHANGE under old code
-- =====================================================================================================
-- Keep this output. Old code prints the live retailer/address and the UTC date; these invoices would differ from
-- the PDF already issued and from any CA export row. Archive their current PDFs before restoring.
SELECT i.invoice_number, s.invoice_business_date, DATE(i.invoice_date) AS old_code_printed_date,
       s.invoice_business_date <> DATE(i.invoice_date) AS date_would_change,
       (s.party_name <> r.shop_name OR NOT (s.gstin <=> NULLIF(TRIM(r.gstin), ''))) AS party_would_change,
       (NOT (s.address_line1 <=> NULLIF(TRIM(ra.address_line1), '')) OR NOT (s.city <=> NULLIF(TRIM(ra.city), ''))
        OR NOT (s.pincode <=> NULLIF(TRIM(ra.pincode), ''))) AS address_would_change
  FROM invoice_issue_snapshots s
  JOIN invoices i ON i.id = s.invoice_id AND i.tenant_id = s.tenant_id
  JOIN orders o ON o.id = i.order_id
  LEFT JOIN retailers r ON r.id = i.retailer_id
  LEFT JOIN retailer_addresses ra ON ra.id = o.delivery_address_id
HAVING date_would_change OR party_would_change OR address_would_change
 ORDER BY i.invoice_date;

-- =====================================================================================================
-- E. AFTER A PARTIAL ROLLBACK (old OrderService.php restored) — invoices issued in the degraded interval
-- =====================================================================================================
-- Set the UTC times the old OrderService.php went live and the fixed one was restored (end = NOW if still degraded).
-- SET @degraded_from = '2026-..-.. ..:..:..'; SET @degraded_to = UTC_TIMESTAMP();
-- These invoices have NO buyer snapshot (current-data fallback, flagged LEGACY_NO_BUYER_SNAPSHOT in the export) and
-- their invoice_date came from the session default again (diff_vs_dispatch <> 00:00 means not UTC). Keep this list.
SELECT i.invoice_number, i.invoice_date, o.dispatched_at,
       TIME_FORMAT(TIMEDIFF(i.invoice_date, o.dispatched_at), '%H:%i') AS diff_vs_dispatch
  FROM invoices i JOIN orders o ON o.id = i.order_id
  LEFT JOIN invoice_issue_snapshots s ON s.invoice_id = i.id
 WHERE s.invoice_id IS NULL
   AND o.dispatched_at >= @degraded_from AND o.dispatched_at < @degraded_to   -- dispatched_at is UTC either way
 ORDER BY o.dispatched_at;
