-- Vehicle Planning Phase 6D1 — Vehicle Plan Completion Backend Foundation.
--
-- `status` already includes the 'COMPLETED' enum value and `completed_at`
-- already exists on `vehicle_plans` — both provisioned by the very first
-- Vehicle Planning migration (2026_09_06_vehicle_planning.sql) and unused
-- until now. This migration adds only the three columns that were
-- genuinely missing, confirmed absent via SHOW COLUMNS before writing
-- this file — never re-adds status/completed_at.
--
-- All three new columns are nullable: every existing DRAFT/PLANNED/
-- DISPATCHED/CANCELLED plan simply has them NULL forever, which is the
-- correct, honest "not completed" state — no backfill, destructive or
-- otherwise.
--
-- completion_snapshot is LONGTEXT + application-level json_encode(), not a
-- native MySQL JSON column — matching this schema's own existing
-- precedent (audit_logs.changes is LONGTEXT, populated the same way by
-- Audit::record()), not introducing a column type never used elsewhere.
--
-- completed_by_user_id is a plain (RESTRICT-default) FK, never CASCADE —
-- mirrors vehicle_plans.created_by_user_id's own existing shape. Losing
-- "who completed this trip" would be the actually-destructive outcome, so
-- the non-destructive default (block the delete) is correct here, same
-- reasoning already applied to delivery_events' driver/user FKs.
--
-- Idempotent: every ADD COLUMN/ADD CONSTRAINT below is guarded so this
-- file can be safely re-run against a database that already has it
-- partially or fully applied.

SET @schema := DATABASE();

SET @has_completed_by_user_id := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'completed_by_user_id'
);
SET @sql := IF(@has_completed_by_user_id = 0,
  'ALTER TABLE vehicle_plans ADD COLUMN completed_by_user_id CHAR(36) NULL AFTER completed_at',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_completion_notes := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'completion_notes'
);
SET @sql := IF(@has_completion_notes = 0,
  'ALTER TABLE vehicle_plans ADD COLUMN completion_notes VARCHAR(1000) NULL AFTER completed_by_user_id',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_completion_snapshot := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'completion_snapshot'
);
SET @sql := IF(@has_completion_snapshot = 0,
  'ALTER TABLE vehicle_plans ADD COLUMN completion_snapshot LONGTEXT NULL AFTER completion_notes',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_fk := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'vehicle_plans' AND CONSTRAINT_NAME = 'fk_vehicle_plans_completed_by'
);
SET @sql := IF(@has_fk = 0,
  'ALTER TABLE vehicle_plans ADD CONSTRAINT fk_vehicle_plans_completed_by FOREIGN KEY (completed_by_user_id) REFERENCES users (id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
