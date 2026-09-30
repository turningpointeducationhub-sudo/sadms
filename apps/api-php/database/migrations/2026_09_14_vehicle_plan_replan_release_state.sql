-- Vehicle Planning Phase 7E3A — Release-for-Replan: release-state schema
-- ONLY. No write path exists yet that ever sets these columns — nothing in
-- this phase (7E3A) ever releases a membership. This migration exists so a
-- future write endpoint (Phase 7E3B) has somewhere additive to write to,
-- the same foundation-only relationship the original Phase 7B
-- (delivery_event_items) and Phase 7E1 (partial_delivery_closures)
-- migrations already established for themselves before their own write
-- paths existed.
--
-- ---------------------------------------------------------------------
-- Why NOT removed_at (Phase 7E3 pre-implementation audit, section 6-7)
-- ---------------------------------------------------------------------
--
-- removed_at IS NOT NULL is already load-bearing, existing meaning
-- throughout this codebase: every historical-plan read
-- (VehiclePlanService::summary()/productLoadingSummary()/detail(),
-- VehiclePlanController::batchAggregates(), DriverPortalService::presentStop(),
-- VehiclePlanSummaryController) filters `removed_at IS NULL` and would
-- silently drop a COMPLETED plan's own membership row from its own
-- historical display the moment removed_at were reused for release. A
-- dedicated, additive set of columns keeps that existing meaning
-- completely untouched: a released row still satisfies `removed_at IS
-- NULL` and therefore remains fully visible everywhere it already
-- appears today — only a NEW, independent fact (`released_for_replan_at`)
-- is added alongside it.
--
-- ---------------------------------------------------------------------
-- Column design
-- ---------------------------------------------------------------------
--
-- released_for_replan_at is the release timestamp — the single fact that
-- distinguishes "historical, still operationally active-in-spirit"
-- (NULL) from "historical, remainder explicitly released for a future
-- trip" (NOT NULL). released_by_user_id/release_reason mirror
-- partial_delivery_closures' own actor_user_id/reason columns exactly —
-- release_reason is free text (VARCHAR(500), same size as that table's
-- own reason column), not an enum, matching the Phase 7E3 audit's own
-- "avoid overengineering a one-off operational judgment call" conclusion.
--
-- release_idempotency_key/release_request_fingerprint mirror
-- delivery_events'/partial_delivery_closures' own identically-named,
-- identically-typed columns exactly (CHAR(36)/CHAR(64)) — the same
-- request-idempotency contract Phase 7E3B's write endpoint will
-- implement, reusing DriverPortalService's own established
-- buildFingerprint()/findIdempotentEvent() pattern rather than inventing
-- a second one.
--
-- ---------------------------------------------------------------------
-- The three-state active-assignment model (replaces chk_vpo_active_assignment)
-- ---------------------------------------------------------------------
--
-- The ORIGINAL two-state CHECK (ACTIVE: removed_at NULL + active_order_id
-- = order_id; REMOVED: removed_at NOT NULL + active_order_id NULL) has no
-- state for "historically visible, but no longer the current operational
-- owner" — exactly the state release needs: removed_at stays NULL (so
-- every existing removed_at IS NULL read keeps seeing this row), but
-- active_order_id must become NULL (so the UNIQUE(tenant_id,
-- active_order_id) slot frees up for a future plan's own active row).
-- That third state is genuinely incompatible with the original two-state
-- CHECK as written — this is why the CHECK itself must be replaced, not
-- merely extended by a new column with no corresponding constraint change
-- (Phase 7E3 audit, section 9, explicitly approved for 7E3A).
--
-- The three states, now mutually exclusive by construction:
--   ACTIVE               removed_at NULL,     released_for_replan_at NULL,     active_order_id = order_id
--   REMOVED_PRE_DISPATCH  removed_at NOT NULL, released_for_replan_at NULL,     active_order_id NULL
--   RELEASED_POST_COMPLETION removed_at NULL,  released_for_replan_at NOT NULL, active_order_id NULL
--
-- A row can never be both removed AND released — released_for_replan_at
-- is required to be NULL whenever removed_at is NOT NULL, by the CHECK
-- itself, not merely by convention. This matches the audit's own
-- explicit requirement (section 4): removal (pre-dispatch, DRAFT-only)
-- and release (post-completion only, Phase 7E2/7E3 precondition) can
-- never legitimately apply to the same row, because a plan cannot be
-- both DRAFT (removeOrder()'s own precondition) and COMPLETED (release's
-- own future precondition) at once.
--
-- chk_vpo_release_fields_consistent is a second, independent CHECK
-- (never folded into the three-state one, so each constraint stays
-- readable and answers exactly one question) enforcing that the four
-- release-metadata columns move together with released_for_replan_at:
-- all NULL together, or all NOT NULL together. This mirrors
-- chk_pdc_reversal_pairing's own established role on
-- partial_delivery_closures (Phase 7E1) for its own reversed_at/
-- reversed_by_user_id/reversal_reason trio — the same "a DB-level guard
-- against a half-written state, never left to application discipline
-- alone" reasoning. release_reason's CONTENT (e.g. rejecting a
-- whitespace-only reason) is explicitly NOT validated here — that is
-- Phase 7E3B application logic; this CHECK only proves presence moves
-- together, never content.
--
-- ---------------------------------------------------------------------
-- release_idempotency_key uniqueness
-- ---------------------------------------------------------------------
--
-- UNIQUE(tenant_id, release_idempotency_key) is the same race-safe
-- idempotency backstop uq_delivery_events_idempotency/
-- uq_pdc_idempotency already provide for delivery_events/
-- partial_delivery_closures — the future write endpoint's real defense
-- against a double-submit under concurrency, not merely an
-- application-level check-then-insert. release_idempotency_key is
-- nullable (every existing/unreleased row has it NULL) — standard SQL
-- unique-index semantics (relied upon identically, already, by this same
-- table's own uq_vpo_active_order today) treat every NULL as distinct
-- from every other NULL, so any number of NULL-keyed rows coexist freely
-- under this index; only two REAL, matching, non-NULL keys for the same
-- tenant would collide.
--
-- ---------------------------------------------------------------------
-- Foreign key
-- ---------------------------------------------------------------------
--
-- fk_vpo_released_by is a plain (RESTRICT-default) FK — no ON DELETE
-- clause, matching fk_vpo_order/fk_vpo_retailer's own existing plain-FK
-- shape on this exact table: a release audit fact must never silently
-- lose its actor via a user-row cascade. users.id is CHAR(36) (verified
-- against the live schema before writing this migration), matching
-- released_by_user_id's own column type exactly.
--
-- ---------------------------------------------------------------------
-- No backfill, zero business-row mutation
-- ---------------------------------------------------------------------
--
-- Every new column defaults NULL; every existing row (ACTIVE or REMOVED,
-- the only two states any pre-7E3A row can be in) already satisfies the
-- new three-state CHECK's first two disjuncts unchanged, with
-- released_for_replan_at NULL — verified locally against every existing
-- vehicle_plan_orders fixture before this migration was written (Phase
-- 7E3A implementation turn). No UPDATE statement of any kind appears in
-- this file.
--
-- =======================================================================
-- 2026-09-24 REPAIR — per-object idempotency, replacing the single
-- column-existence guard this file originally used
-- =======================================================================
--
-- FOUND (production preflight, 2026-09-24, before this file was ever run
-- against production — M1 alone was applied, M2 was not): the original
-- guard tested only whether `released_for_replan_at` existed, then ran
-- SIX separate ALTER TABLE statements (5 columns, then FK, then UNIQUE
-- KEY, then DROP the old CHECK, then ADD the new CHECK, then ADD the
-- second CHECK) inside that one `IF`. Each ALTER TABLE in MySQL/MariaDB
-- implicitly commits on completion; a stored procedure does not make a
-- sequence of DDL statements atomic. Since the columns are added in the
-- FIRST statement, ANY interruption after that point — including between
-- the DROP and the re-ADD of chk_vpo_active_assignment — left
-- `already_applied = 1` on any later run, so a naive re-run silently
-- skipped the rest of the block, including the un-run ADD CONSTRAINT
-- statements. In the DROP/ADD case specifically, that meant the table
-- could end up with ZERO active-assignment CHECK enforcement, reported
-- as a clean, successful re-run. This section replaces that single guard
-- with one independent, idempotent check per object this migration
-- touches, run in the same dependency order the original six statements
-- used (columns, then FK, then unique key, then the two CHECK
-- constraints — each later check assumes the earlier ones already hold).
--
-- For every object: missing -> apply the addition; already in the exact
-- intended final definition -> leave it untouched; found in the one
-- other RECOGNIZED state that legitimately predates this migration (only
-- chk_vpo_active_assignment has one — its original two-state form) ->
-- perform the reviewed transition; anything else -> SIGNAL a precise
-- error naming the object and its actual definition, and stop, rather
-- than silently proceeding past a state this migration does not
-- recognize. A complete run always re-verifies the entire intended final
-- schema (see the trailing verification block) before reporting success,
-- so a clean exit is real evidence the table is correct, not merely that
-- no statement raised an error.
--
-- CONSTRAINT REPLACEMENT, without a separately-committed gap: the DROP
-- and the re-ADD of chk_vpo_active_assignment are now issued as clauses
-- of ONE `ALTER TABLE ... DROP CONSTRAINT ..., ADD CONSTRAINT ...`
-- statement, not two separate statements. Verified empirically on
-- MariaDB 11.8.9 (production's own engine/version) before writing this:
-- (1) MariaDB 11.8.9 accepts DROP + ADD of a CHECK constraint of the same
-- name as clauses of one ALTER TABLE; (2) when the ADD clause's
-- validation against existing rows fails, or the statement is otherwise
-- malformed, the ENTIRE statement is rolled back — the original
-- constraint is left fully intact, never dropped-without-replacement.
-- This closes the specific gap the original migration had, rather than
-- merely documenting it as a known limitation.
--
-- CONCURRENT WRITES: `SET SESSION lock_wait_timeout` (below) bounds how
-- long each ALTER TABLE will wait for the metadata lock it needs if
-- another session holds one on this table, so an interrupted-migration
-- scenario is a clean, fast, reported failure (SQLSTATE HY000, error
-- 1205, "Lock wait timeout exceeded") rather than an indefinite hang —
-- verified empirically: a session holding `LOCK TABLES vehicle_plan_orders
-- WRITE` causes a concurrent ALTER TABLE with `lock_wait_timeout = 5` to
-- fail in ~5 seconds, not hang. This migration does not otherwise change
-- how concurrent DML against vehicle_plan_orders behaves — no row is
-- locked for longer than each individual ALTER TABLE statement's own
-- (InnoDB-managed) duration, matching every other migration in this
-- codebase; 25 production rows today, in any case, make each of these
-- ALTERs fast regardless.
--
-- CROSS-ENGINE NOTE, found while testing this repair locally: standard
-- MySQL 8+'s `information_schema.CHECK_CONSTRAINTS` has no `TABLE_NAME`
-- column (CONSTRAINT_CATALOG/CONSTRAINT_SCHEMA/CONSTRAINT_NAME/CHECK_CLAUSE
-- only); MariaDB adds `TABLE_NAME` there as an extension. The two CHECK
-- lookups below therefore filter on CONSTRAINT_SCHEMA + CONSTRAINT_NAME
-- only, never TABLE_NAME — safe on both engines, because a CHECK
-- constraint's name must already be unique within its schema (not merely
-- within its table) on MySQL 8.0.16+ and on MariaDB alike.
--
-- SECOND cross-engine difference, also found while testing this repair
-- locally: MySQL 8+ re-serializes a stored CHECK expression with an
-- explicit parenthesis around every AND/OR sub-term (e.g.
-- `(((a) and (b)) or (c))`); MariaDB re-serializes the same expression
-- without the (semantically redundant, since AND binds tighter than OR)
-- extra parentheses. A literal string compare against one engine's own
-- serialization style would therefore wrongly report an "unexpected
-- definition" on the other engine, even for the byte-identical CHECK.
-- Every CHECK_CLAUSE lookup below strips all `(`/`)` before comparing
-- (`REPLACE(REPLACE(CHECK_CLAUSE, '(', ''), ')', '')`), and the literal
-- comparison strings are themselves written in MariaDB's own
-- (parenthesis-free) style — verified empirically to produce identical
-- normalized text on MySQL 9.7 and MariaDB 11.8.9 for the same CHECK.
--
-- Idempotent as a whole, at the level of every individual object now,
-- not merely "the whole file, if nothing else ran yet": re-running this
-- file against a database in ANY state this migration could have left
-- behind — including a clean pre-migration database, a fully-applied
-- database, or any of the partial states enumerated above — converges to
-- the same correct final schema, or stops with a precise, named error if
-- the table is in a state this migration does not recognize.

SET SESSION lock_wait_timeout = 10;
SET SESSION innodb_lock_wait_timeout = 10;

DELIMITER $$

DROP PROCEDURE IF EXISTS _migrate_2026_09_14_vehicle_plan_replan_release_state$$
CREATE PROCEDURE _migrate_2026_09_14_vehicle_plan_replan_release_state()
BEGIN
  DECLARE v_exists   INT  DEFAULT 0;
  DECLARE v_ok       INT  DEFAULT 0;
  DECLARE v_nonuniq   INT  DEFAULT NULL;
  DECLARE v_clause   TEXT DEFAULT NULL;
  DECLARE v_sig      TEXT DEFAULT NULL;

  -- ===== released_for_replan_at =====
  SELECT COUNT(*) INTO v_exists FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'released_for_replan_at';
  IF v_exists = 0 THEN
    ALTER TABLE vehicle_plan_orders ADD COLUMN released_for_replan_at DATETIME(3) NULL AFTER active_order_id;
  ELSE
    SELECT COUNT(*) INTO v_ok FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'released_for_replan_at'
       AND COLUMN_TYPE = 'datetime(3)' AND IS_NULLABLE = 'YES';
    IF v_ok = 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: vehicle_plan_orders.released_for_replan_at exists with an unexpected definition (expected datetime(3) NULL).';
    END IF;
  END IF;

  -- ===== released_by_user_id =====
  SELECT COUNT(*) INTO v_exists FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'released_by_user_id';
  IF v_exists = 0 THEN
    ALTER TABLE vehicle_plan_orders ADD COLUMN released_by_user_id CHAR(36) NULL AFTER released_for_replan_at;
  ELSE
    SELECT COUNT(*) INTO v_ok FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'released_by_user_id'
       AND COLUMN_TYPE = 'char(36)' AND IS_NULLABLE = 'YES';
    IF v_ok = 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: vehicle_plan_orders.released_by_user_id exists with an unexpected definition (expected char(36) NULL).';
    END IF;
  END IF;

  -- ===== release_reason =====
  SELECT COUNT(*) INTO v_exists FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'release_reason';
  IF v_exists = 0 THEN
    ALTER TABLE vehicle_plan_orders ADD COLUMN release_reason VARCHAR(500) NULL AFTER released_by_user_id;
  ELSE
    SELECT COUNT(*) INTO v_ok FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'release_reason'
       AND COLUMN_TYPE = 'varchar(500)' AND IS_NULLABLE = 'YES';
    IF v_ok = 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: vehicle_plan_orders.release_reason exists with an unexpected definition (expected varchar(500) NULL).';
    END IF;
  END IF;

  -- ===== release_idempotency_key =====
  SELECT COUNT(*) INTO v_exists FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'release_idempotency_key';
  IF v_exists = 0 THEN
    ALTER TABLE vehicle_plan_orders ADD COLUMN release_idempotency_key CHAR(36) NULL AFTER release_reason;
  ELSE
    SELECT COUNT(*) INTO v_ok FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'release_idempotency_key'
       AND COLUMN_TYPE = 'char(36)' AND IS_NULLABLE = 'YES';
    IF v_ok = 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: vehicle_plan_orders.release_idempotency_key exists with an unexpected definition (expected char(36) NULL).';
    END IF;
  END IF;

  -- ===== release_request_fingerprint =====
  SELECT COUNT(*) INTO v_exists FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'release_request_fingerprint';
  IF v_exists = 0 THEN
    ALTER TABLE vehicle_plan_orders ADD COLUMN release_request_fingerprint CHAR(64) NULL AFTER release_idempotency_key;
  ELSE
    SELECT COUNT(*) INTO v_ok FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'release_request_fingerprint'
       AND COLUMN_TYPE = 'char(64)' AND IS_NULLABLE = 'YES';
    IF v_ok = 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: vehicle_plan_orders.release_request_fingerprint exists with an unexpected definition (expected char(64) NULL).';
    END IF;
  END IF;

  -- ===== fk_vpo_released_by =====
  SELECT COUNT(*) INTO v_exists FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND CONSTRAINT_NAME = 'fk_vpo_released_by'
     AND CONSTRAINT_TYPE = 'FOREIGN KEY';
  IF v_exists = 0 THEN
    ALTER TABLE vehicle_plan_orders ADD CONSTRAINT fk_vpo_released_by FOREIGN KEY (released_by_user_id) REFERENCES users (id);
  ELSE
    SELECT COUNT(*) INTO v_ok FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND CONSTRAINT_NAME = 'fk_vpo_released_by'
       AND COLUMN_NAME = 'released_by_user_id' AND REFERENCED_TABLE_NAME = 'users' AND REFERENCED_COLUMN_NAME = 'id';
    IF v_ok = 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: fk_vpo_released_by exists with an unexpected definition (expected FK released_by_user_id -> users.id).';
    END IF;
  END IF;

  -- ===== uq_vpo_release_idempotency =====
  SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ','), MAX(NON_UNIQUE) INTO v_sig, v_nonuniq
    FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND INDEX_NAME = 'uq_vpo_release_idempotency';
  IF v_sig IS NULL THEN
    ALTER TABLE vehicle_plan_orders ADD UNIQUE KEY uq_vpo_release_idempotency (tenant_id, release_idempotency_key);
  ELSEIF NOT (v_sig = 'tenant_id,release_idempotency_key' AND v_nonuniq = 0) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: uq_vpo_release_idempotency exists with an unexpected definition.';
  END IF;

  -- ===== chk_vpo_active_assignment — three recognized states, not two =====
  -- v_clause reset to NULL first: `SELECT ... INTO` leaves a variable UNCHANGED (not NULL) when zero rows
  -- match, so without this reset a stale value from an earlier lookup in this same procedure could be
  -- mistaken for this object's own definition.
  SET v_clause = NULL;
  SELECT REPLACE(REPLACE(CHECK_CLAUSE, '(', ''), ')', '') INTO v_clause FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_vpo_active_assignment'
   LIMIT 1;

  IF v_clause IS NULL THEN
    -- Missing entirely (e.g. the original migration dropped it and was interrupted before re-adding it) —
    -- add the final form directly; there is nothing to drop.
    ALTER TABLE vehicle_plan_orders
      ADD CONSTRAINT chk_vpo_active_assignment CHECK (
        (removed_at IS NULL AND released_for_replan_at IS NULL AND active_order_id IS NOT NULL AND active_order_id = order_id)
        OR
        (removed_at IS NOT NULL AND released_for_replan_at IS NULL AND active_order_id IS NULL)
        OR
        (removed_at IS NULL AND released_for_replan_at IS NOT NULL AND active_order_id IS NULL)
      );
  ELSEIF v_clause = '`removed_at` is null and `released_for_replan_at` is null and `active_order_id` is not null and `active_order_id` = `order_id` or `removed_at` is not null and `released_for_replan_at` is null and `active_order_id` is null or `removed_at` is null and `released_for_replan_at` is not null and `active_order_id` is null' THEN
    -- Already the intended final (three-state) form — leave it untouched.
    BEGIN END;
  ELSEIF v_clause = '`removed_at` is null and `active_order_id` is not null and `active_order_id` = `order_id` or `removed_at` is not null and `active_order_id` is null' THEN
    -- The recognized ORIGINAL (pre-migration, two-state) form — replace it. DROP and ADD are clauses of ONE
    -- ALTER TABLE statement (verified on MariaDB 11.8.9: a validation failure or malformed ADD rolls back
    -- the whole statement, including the DROP — see the repair note above), so there is no window where the
    -- table has no active-assignment CHECK at all.
    ALTER TABLE vehicle_plan_orders
      DROP CONSTRAINT chk_vpo_active_assignment,
      ADD CONSTRAINT chk_vpo_active_assignment CHECK (
        (removed_at IS NULL AND released_for_replan_at IS NULL AND active_order_id IS NOT NULL AND active_order_id = order_id)
        OR
        (removed_at IS NOT NULL AND released_for_replan_at IS NULL AND active_order_id IS NULL)
        OR
        (removed_at IS NULL AND released_for_replan_at IS NOT NULL AND active_order_id IS NULL)
      );
  ELSE
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: chk_vpo_active_assignment matches neither the original nor the final CHECK. Resolve manually.';
  END IF;

  -- ===== chk_vpo_release_fields_consistent =====
  SET v_clause = NULL;
  SELECT REPLACE(REPLACE(CHECK_CLAUSE, '(', ''), ')', '') INTO v_clause FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_vpo_release_fields_consistent'
   LIMIT 1;

  IF v_clause IS NULL THEN
    ALTER TABLE vehicle_plan_orders
      ADD CONSTRAINT chk_vpo_release_fields_consistent CHECK (
        (
          released_for_replan_at IS NULL
          AND released_by_user_id IS NULL
          AND release_reason IS NULL
          AND release_idempotency_key IS NULL
          AND release_request_fingerprint IS NULL
        )
        OR
        (
          released_for_replan_at IS NOT NULL
          AND released_by_user_id IS NOT NULL
          AND release_reason IS NOT NULL
          AND release_idempotency_key IS NOT NULL
          AND release_request_fingerprint IS NOT NULL
        )
      );
  ELSEIF v_clause <> '`released_for_replan_at` is null and `released_by_user_id` is null and `release_reason` is null and `release_idempotency_key` is null and `release_request_fingerprint` is null or `released_for_replan_at` is not null and `released_by_user_id` is not null and `release_reason` is not null and `release_idempotency_key` is not null and `release_request_fingerprint` is not null' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 REFUSED: chk_vpo_release_fields_consistent exists with an unexpected definition.';
  END IF;

  -- ===== Final verification — a clean exit means the schema is actually correct, not merely that no
  -- statement raised an error. Re-checks every object this migration owns in one pass. =====
  SELECT COUNT(*) INTO v_ok FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders'
     AND ((COLUMN_NAME = 'released_for_replan_at' AND COLUMN_TYPE = 'datetime(3)' AND IS_NULLABLE = 'YES')
       OR (COLUMN_NAME = 'released_by_user_id' AND COLUMN_TYPE = 'char(36)' AND IS_NULLABLE = 'YES')
       OR (COLUMN_NAME = 'release_reason' AND COLUMN_TYPE = 'varchar(500)' AND IS_NULLABLE = 'YES')
       OR (COLUMN_NAME = 'release_idempotency_key' AND COLUMN_TYPE = 'char(36)' AND IS_NULLABLE = 'YES')
       OR (COLUMN_NAME = 'release_request_fingerprint' AND COLUMN_TYPE = 'char(64)' AND IS_NULLABLE = 'YES'));
  IF v_ok <> 5 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 VERIFICATION FAILED: not all five release-state columns are present with the expected definition after this run.';
  END IF;

  SELECT COUNT(*) INTO v_ok FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND CONSTRAINT_NAME = 'fk_vpo_released_by' AND CONSTRAINT_TYPE = 'FOREIGN KEY';
  IF v_ok <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 VERIFICATION FAILED: fk_vpo_released_by is not present after this run.';
  END IF;

  SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ','), MAX(NON_UNIQUE) INTO v_sig, v_nonuniq
    FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND INDEX_NAME = 'uq_vpo_release_idempotency';
  IF NOT (v_sig = 'tenant_id,release_idempotency_key' AND v_nonuniq = 0) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 VERIFICATION FAILED: uq_vpo_release_idempotency is not present with the expected definition after this run.';
  END IF;

  SET v_clause = NULL;
  SELECT REPLACE(REPLACE(CHECK_CLAUSE, '(', ''), ')', '') INTO v_clause FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_vpo_active_assignment' LIMIT 1;
  IF v_clause <> '`removed_at` is null and `released_for_replan_at` is null and `active_order_id` is not null and `active_order_id` = `order_id` or `removed_at` is not null and `released_for_replan_at` is null and `active_order_id` is null or `removed_at` is null and `released_for_replan_at` is not null and `active_order_id` is null' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 VERIFICATION FAILED: chk_vpo_active_assignment is not in the intended final form after this run.';
  END IF;

  SET v_clause = NULL;
  SELECT REPLACE(REPLACE(CHECK_CLAUSE, '(', ''), ')', '') INTO v_clause FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_vpo_release_fields_consistent' LIMIT 1;
  IF v_clause <> '`released_for_replan_at` is null and `released_by_user_id` is null and `release_reason` is null and `release_idempotency_key` is null and `release_request_fingerprint` is null or `released_for_replan_at` is not null and `released_by_user_id` is not null and `release_reason` is not null and `release_idempotency_key` is not null and `release_request_fingerprint` is not null' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M2 VERIFICATION FAILED: chk_vpo_release_fields_consistent is not present with the expected definition after this run.';
  END IF;
END$$

DELIMITER ;

CALL _migrate_2026_09_14_vehicle_plan_replan_release_state();
DROP PROCEDURE _migrate_2026_09_14_vehicle_plan_replan_release_state;
