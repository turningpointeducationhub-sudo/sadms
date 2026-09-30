-- Rollback of 2026_09_17 (widened idempotency key) back to UNIQUE(tenant_id, idempotency_key).
-- Guarded: refuses if any two closure rows share (tenant_id, idempotency_key) — i.e. a multi-item closure request exists,
-- which the old two-column key cannot represent.
--
-- 2026-09-24 REPAIR — restart/interruption behavior, found and fixed during the M3 forward-migration
-- repair-and-verify pass. The ORIGINAL version of this rollback guarded its own DROP+ADD (two separate
-- ALTER TABLE statements) with a single check: "does uq_pdc_idempotency currently have order_item_id as one
-- of its columns" (true = not yet rolled back, do the work; false = already rolled back, skip). That guard
-- is WRONG in exactly the same way the ORIGINAL forward migration's own guard was wrong for ITS
-- interruption case: if this rollback is interrupted after its own DROP INDEX succeeds but before the
-- narrow ADD UNIQUE KEY runs, the index is briefly absent entirely — and "does order_item_id exist as a
-- column of an index that does not exist" is FALSE, so a re-run's guard reads "already rolled back" and
-- SILENTLY SKIPS the whole block, reporting success while the table is left with NO idempotency constraint
-- at all. Verified empirically (MariaDB 11.8.9): exit code 0, index absent both before and after the
-- "successful" re-run. This is now fixed the same way the forward migration was: one classification of the
-- index's ACTUAL current state (column order AND uniqueness, not just a column's presence), the DROP+ADD
-- combined into one atomic ALTER TABLE statement, and a precise error for any state this script does not
-- recognize — never a silent, incorrect "nothing to do."
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_09_17$$
CREATE PROCEDURE _rb_2026_09_17()
BEGIN
  DECLARE dup INT DEFAULT 0;
  DECLARE v_sig TEXT DEFAULT NULL;
  DECLARE v_nonuniq INT DEFAULT NULL;

  SELECT COUNT(*) INTO dup FROM (SELECT tenant_id, idempotency_key FROM partial_delivery_closures GROUP BY tenant_id, idempotency_key HAVING COUNT(*) > 1) d;
  IF dup > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROLLBACK REFUSED: multi-item closure requests exist; the old key cannot hold them'; END IF;

  -- Aggregate query (GROUP_CONCAT/MAX, no GROUP BY) always returns exactly one row, even when the index
  -- does not exist at all — v_sig/v_nonuniq then come back NULL, never a stale leftover value.
  SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ','), MAX(NON_UNIQUE) INTO v_sig, v_nonuniq
    FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partial_delivery_closures' AND INDEX_NAME = 'uq_pdc_idempotency';

  IF v_sig IS NULL THEN
    -- Missing entirely (e.g. a prior interrupted rollback dropped the wide index and never re-added the
    -- narrow one). Add the rollback TARGET directly — there is nothing to drop.
    ALTER TABLE partial_delivery_closures
      ADD UNIQUE KEY uq_pdc_idempotency (tenant_id, idempotency_key);
  ELSEIF v_sig = 'tenant_id,idempotency_key' AND v_nonuniq = 0 THEN
    -- Already rolled back — leave it untouched.
    BEGIN END;
  ELSEIF v_sig = 'tenant_id,idempotency_key,order_item_id' AND v_nonuniq = 0 THEN
    -- The widened (post-migration) form — roll it back. DROP and ADD as clauses of ONE ALTER TABLE
    -- statement (verified on MariaDB 11.8.9: a failure rolls back the whole statement, including the DROP),
    -- so there is no window where the table has no idempotency constraint at all.
    ALTER TABLE partial_delivery_closures
      DROP INDEX uq_pdc_idempotency,
      ADD UNIQUE KEY uq_pdc_idempotency (tenant_id, idempotency_key);
  ELSE
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROLLBACK REFUSED: uq_pdc_idempotency matches neither the widened nor the original form.';
  END IF;
END$$
DELIMITER ;
CALL _rb_2026_09_17();
DROP PROCEDURE _rb_2026_09_17;
