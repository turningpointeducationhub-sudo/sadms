-- Vehicle Planning Phase 7E4 — partial_delivery_closures: widen the
-- idempotency uniqueness constraint to accommodate a multi-item closure
-- request storing ONE literal client idempotency key across MULTIPLE rows.
--
-- ---------------------------------------------------------------------
-- Why this migration exists (Phase 7E4 idempotency-blocker audit)
-- ---------------------------------------------------------------------
--
-- The original 2026_09_12_partial_delivery_closures.sql migration shipped
-- with UNIQUE(tenant_id, idempotency_key) — a single-row-per-key shape.
-- Phase 7E4's own approved request contract is a MULTI-ITEM closure
-- request (one Admin action closing several order_items at once, one
-- logical idempotency key for the whole request), stored as ONE
-- partial_delivery_closures ROW PER ITEM. Storing the client's own single,
-- literal idempotencyKey verbatim on every one of those rows — the
-- approved design, confirmed by the Phase 7E4 idempotency-blocker audit to
-- be both necessary (a derived per-item pseudo-key was explicitly
-- rejected — it does not match this column's evident original intent to
-- hold a real client-supplied token, and it weakens "reconstruct the whole
-- request from the key alone" to something that only works for a
-- genuinely identical retry) — is structurally impossible under the
-- original two-column UNIQUE key: the second item's own INSERT would
-- collide with the first.
--
-- The fix widens the SAME unique key (never removes uniqueness) to also
-- include order_item_id: UNIQUE(tenant_id, idempotency_key, order_item_id).
-- This is the smallest schema change that fully resolves the blocker —
-- no new table, no new column, no dropped column, no data rewrite.
--
-- ---------------------------------------------------------------------
-- Existing-data safety — why widening cannot invalidate any existing row
-- ---------------------------------------------------------------------
--
-- Widening a UNIQUE key by appending a column can only ever make the
-- constraint MORE PERMISSIVE, never less: every (tenant_id,
-- idempotency_key) pair that was unique under the OLD two-column key is,
-- by simple set logic, still unique under the new three-column key (adding
-- a column to a composite key can only split one equivalence class into
-- more/equal classes, never merge two previously-distinct rows into one
-- newly-colliding pair). Concretely: if two existing rows already
-- satisfied "no two rows share the same (tenant_id, idempotency_key)"
-- under the old key, they trivially still satisfy "no two rows share the
-- same (tenant_id, idempotency_key, order_item_id)" under the new one —
-- widening never requires deduplicating or rewriting a single existing
-- row. This migration also does not need this proof to matter in
-- practice: partial_delivery_closures ships with zero write endpoint
-- before this phase (confirmed by the Phase 7E4 pre-implementation audit
-- — every row in any environment through this point is a hand-inserted
-- test fixture only), so DROP+ADD INDEX runs against a guaranteed-empty
-- table in every real environment this migration will ever touch.
--
-- Both `idempotency_key` and `order_item_id` are `NOT NULL` on this table
-- (verified against the live schema, 2026-09-24) — MariaDB/MySQL's
-- "every NULL is distinct from every other NULL under a UNIQUE index"
-- behavior (relied on elsewhere in this codebase, e.g.
-- `vehicle_plan_orders.release_idempotency_key`, which IS nullable) does
-- NOT apply here: every real row always carries a concrete value in every
-- part of this key, so uniqueness here is enforced literally, with no
-- NULL-driven edge case to reason about.
--
-- ---------------------------------------------------------------------
-- What does NOT change
-- ---------------------------------------------------------------------
--
-- No table added. No column added or dropped. No CHECK constraint
-- touched. No FK touched. reason/actor_user_id/remaining_before/
-- remaining_after/reversal columns, and every OTHER index on this table
-- (ix_pdc_tenant_order_item, ix_pdc_tenant_order, ix_pdc_source_plan,
-- ix_pdc_source_event, and any other pre-existing key), are entirely
-- unaffected — this migration's only DDL effect is replacing ONE index
-- definition (uq_pdc_idempotency) with a wider one of the exact same name.
--
-- =======================================================================
-- 2026-09-24 REPAIR — per-object idempotency and a precise-error guard,
-- replacing the single "does the wider index already contain
-- order_item_id" check this file originally used
-- =======================================================================
--
-- FOUND (local repair-and-verify pass, 2026-09-24, before this file was
-- ever run against production): unlike the earlier M2 repair (a single
-- guard testing COLUMN existence, which a naive re-run after an
-- interruption reported as "already satisfied" even though several later
-- ALTER statements had never run — a SILENT correctness gap), THIS
-- migration's original guard tested the INDEX's own column composition,
-- and an interruption between `DROP INDEX` and `ADD UNIQUE KEY` leaves the
-- index entirely absent — so a naive re-run's own guard (index doesn't
-- exist -> no `order_item_id` column found on it) correctly re-enters the
-- `IF` block, but then fails LOUDLY on `DROP INDEX` ("Can't DROP INDEX
-- uq_pdc_idempotency; check that it exists", MySQL/MariaDB error 1091) —
-- verified empirically, not assumed. This is a materially different,
-- already-SAFE failure mode (a loud, real error; never a false "success";
-- never silent data-integrity loss) — but it is not self-healing: a
-- simple re-run does not recover on its own, and the table is left with
-- NO unique constraint on `idempotency_key` at all until someone
-- intervenes. It also never validated that whatever index WAS present
-- before dropping it was actually the recognized original form — an
-- index named `uq_pdc_idempotency` in any OTHER shape would have been
-- unconditionally dropped and replaced with no warning.
--
-- This section replaces the single check with one classification of the
-- index's ACTUAL current state — column order and uniqueness, not merely
-- its name or column count — into exactly four outcomes:
--   1. Missing entirely (e.g. a prior interrupted run left it dropped and
--      never re-added) -> ADD the intended index directly. No DROP is
--      attempted — there is nothing to drop, and assuming otherwise is
--      exactly what produced the loud failure above.
--   2. Already the intended final form
--      (tenant_id, idempotency_key, order_item_id), genuinely UNIQUE ->
--      leave it untouched.
--   3. The recognized ORIGINAL form (tenant_id, idempotency_key), genuinely
--      UNIQUE -> replace it. DROP and ADD are clauses of ONE `ALTER TABLE`
--      statement (verified on MariaDB 11.8.9, the same technique the M2
--      repair already established: a failure in the ADD clause rolls back
--      the whole statement, including the DROP, so there is no window
--      where the table has no idempotency constraint at all).
--   4. Anything else (wrong columns, wrong order, or present but NOT
--      actually unique) -> SIGNAL a precise error naming the actual
--      column signature found, and stop, rather than blindly dropping and
--      replacing an index this migration does not recognize.
-- A complete run always re-verifies the final index definition (column
-- order AND uniqueness) before reporting success.
--
-- CONCURRENT WRITES: the same bounded `lock_wait_timeout`/
-- `innodb_lock_wait_timeout` (10s) the M2 repair established — verified
-- empirically that a session holding a write lock on this table causes a
-- concurrent run of this migration to fail cleanly in ~10s, never hang,
-- and leaves nothing partially applied.
--
-- CROSS-ENGINE: this file uses the same `INFORMATION_SCHEMA.STATISTICS`-
-- based column-order/uniqueness check the original file's own idempotency
-- guard already used (`GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)` +
-- `NON_UNIQUE`) — both columns exist with identical meaning on MySQL 8+
-- and MariaDB alike (unlike `information_schema.CHECK_CONSTRAINTS`, which
-- the M2 repair found DOES differ between the two engines); no CHECK
-- constraint is involved in this migration at all, so that specific class
-- of cross-engine difference does not apply here. Verified on both MariaDB
-- 11.8.9 and local MySQL 9.7 regardless, not assumed safe by inspection
-- alone.
--
-- Idempotent as a whole, at every interruption point this migration's own
-- single ALTER TABLE (after this repair) can leave behind: re-running this
-- file against a database in ANY such state converges to the same correct
-- final index, or stops with a precise, named error.

SET SESSION lock_wait_timeout = 10;
SET SESSION innodb_lock_wait_timeout = 10;

DELIMITER $$

DROP PROCEDURE IF EXISTS _migrate_2026_09_17_pdc_composite_idempotency$$
CREATE PROCEDURE _migrate_2026_09_17_pdc_composite_idempotency()
BEGIN
  DECLARE v_sig     TEXT DEFAULT NULL;
  DECLARE v_nonuniq INT  DEFAULT NULL;

  -- Aggregate query (GROUP_CONCAT/MAX, no GROUP BY) always returns exactly one row, even when the index
  -- does not exist at all — v_sig/v_nonuniq then come back NULL, never left stale from an earlier lookup
  -- (unlike a plain, non-aggregate SELECT ... INTO, which the M2 repair found leaves its target variable
  -- UNCHANGED on zero matching rows — not a risk here, since this file only ever does this one lookup, but
  -- the aggregate form is used deliberately, not by accident).
  SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ','), MAX(NON_UNIQUE) INTO v_sig, v_nonuniq
    FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partial_delivery_closures' AND INDEX_NAME = 'uq_pdc_idempotency';

  IF v_sig IS NULL THEN
    -- Missing entirely — e.g. a prior interrupted run dropped it and never re-added it. Add the final form
    -- directly; there is nothing to drop, and attempting one anyway is exactly the original file's own
    -- (already-observed, error 1091) failure.
    ALTER TABLE partial_delivery_closures
      ADD UNIQUE KEY uq_pdc_idempotency (tenant_id, idempotency_key, order_item_id);
  ELSEIF v_sig = 'tenant_id,idempotency_key,order_item_id' AND v_nonuniq = 0 THEN
    -- Already the intended final form — leave it untouched.
    BEGIN END;
  ELSEIF v_sig = 'tenant_id,idempotency_key' AND v_nonuniq = 0 THEN
    -- The recognized ORIGINAL form — replace it. DROP and ADD as clauses of ONE ALTER TABLE statement, so
    -- there is no window where the table has no idempotency constraint at all.
    ALTER TABLE partial_delivery_closures
      DROP INDEX uq_pdc_idempotency,
      ADD UNIQUE KEY uq_pdc_idempotency (tenant_id, idempotency_key, order_item_id);
  ELSE
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M3 REFUSED: uq_pdc_idempotency matches neither the original nor the final form. Resolve manually.';
  END IF;

  -- Final verification — a clean exit means the index is actually correct, not merely that no statement
  -- raised an error.
  SET v_sig = NULL; SET v_nonuniq = NULL;
  SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ','), MAX(NON_UNIQUE) INTO v_sig, v_nonuniq
    FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partial_delivery_closures' AND INDEX_NAME = 'uq_pdc_idempotency';
  IF NOT (v_sig = 'tenant_id,idempotency_key,order_item_id' AND v_nonuniq = 0) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M3 VERIFICATION FAILED: uq_pdc_idempotency is not in the intended final form after this run.';
  END IF;
END$$

DELIMITER ;

CALL _migrate_2026_09_17_pdc_composite_idempotency();
DROP PROCEDURE _migrate_2026_09_17_pdc_composite_idempotency;
