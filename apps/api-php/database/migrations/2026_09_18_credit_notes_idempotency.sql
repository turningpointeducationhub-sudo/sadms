-- Vehicle Planning Phase 7G1 — credit_notes: add idempotency columns.
--
-- ---------------------------------------------------------------------
-- Why this migration exists (Phase 7G pre-implementation audit)
-- ---------------------------------------------------------------------
--
-- credit_notes/credit_note_items were created by
-- 2026_09_10_partial_delivery_foundation.sql purely as a foundation for a
-- future write path ("these tables exist only so 7C+ has somewhere
-- additive to write to" — that migration's own doc comment). No write
-- service has ever existed for them (confirmed by the Phase 7G
-- pre-implementation audit: a repo-wide search for CreditNote/credit_note
-- found zero application code anywhere). Every OTHER financial/return
-- write table already built in this codebase since then
-- (delivery_rejection_returns, partial_delivery_closures, payments) has an
-- idempotency_key (+ a request_fingerprint for the multi-row-per-request
-- shapes) so its own write endpoint can safely replay a retried request.
-- credit_notes has neither — the one genuine schema gap the 7G audit
-- identified. This migration closes it now, as pure schema foundation,
-- BEFORE Phase 7G2 builds the actual issue endpoint that will need it.
--
-- ---------------------------------------------------------------------
-- Shape chosen: single-row idempotency, not composite
-- ---------------------------------------------------------------------
--
-- Unlike partial_delivery_closures (one row PER ITEM per request, needing
-- UNIQUE(tenant_id, idempotency_key, order_item_id) to let sibling items
-- under the same request key coexist) or delivery_rejection_returns (same
-- per-event-item shape), a credit note is ONE credit_notes ROW per issue
-- request, with credit_note_items as its children — the exact same
-- one-row-per-request shape payments already uses. UNIQUE(tenant_id,
-- idempotency_key) is therefore sufficient and correct here, mirroring
-- payments.idempotency_key's own shape rather than the multi-item pattern.
--
-- Nullable, matching payments.idempotency_key's own convention exactly
-- (not NOT NULL the way delivery_rejection_returns/partial_delivery_closures
-- chose, since neither of those pre-dates its own write path the way this
-- table does) — a NULL-valued row can never collide under a UNIQUE index
-- (MySQL/MariaDB treat every NULL as distinct for uniqueness), so this is
-- also the safe choice against any pre-existing hand-inserted test-fixture
-- row that predates this migration and has no key of its own.
--
-- ---------------------------------------------------------------------
-- Existing-data safety
-- ---------------------------------------------------------------------
--
-- Purely additive: two new nullable columns plus one new UNIQUE index.
-- Every pre-existing row (test fixtures only — no real write path has
-- ever inserted here) simply gets idempotency_key/request_fingerprint =
-- NULL, which never violates the new UNIQUE key (see above). No column
-- dropped, no column altered, no CHECK touched, no FK touched, no data
-- rewritten.
--
-- Idempotent throughout — every ADD COLUMN/ADD KEY below is guarded by an
-- information_schema check, the same PREPARE/EXECUTE-guarded pattern
-- 2026_09_10_delivery_events_pod_exceptions.sql already established for
-- adding columns to an existing table, and the same
-- information_schema.STATISTICS check
-- 2026_09_17_partial_delivery_closures_composite_idempotency.sql already
-- established for a guarded index change.
--
-- ---------------------------------------------------------------------
-- What does NOT change
-- ---------------------------------------------------------------------
--
-- No table added or dropped. No existing column altered or dropped. No
-- existing CHECK/FK/index touched. credit_notes.status stays DRAFT-only
-- in practice (still zero write path — this migration does not add one).
-- credit_note_items is entirely untouched. This migration does not make
-- credit_notes any less dormant: no service, no controller, no route
-- reads or writes idempotency_key/request_fingerprint until Phase 7G2.

SET @schema := DATABASE();

SET @has_idempotency_key := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'credit_notes' AND COLUMN_NAME = 'idempotency_key'
);
SET @sql := IF(@has_idempotency_key = 0,
  'ALTER TABLE credit_notes ADD COLUMN idempotency_key CHAR(36) NULL AFTER reason',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_request_fingerprint := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'credit_notes' AND COLUMN_NAME = 'request_fingerprint'
);
SET @sql := IF(@has_request_fingerprint = 0,
  'ALTER TABLE credit_notes ADD COLUMN request_fingerprint CHAR(64) NULL AFTER idempotency_key',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_idempotency_index := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'credit_notes' AND INDEX_NAME = 'uq_credit_notes_idempotency'
);
SET @sql := IF(@has_idempotency_index = 0,
  'ALTER TABLE credit_notes ADD UNIQUE KEY uq_credit_notes_idempotency (tenant_id, idempotency_key)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
