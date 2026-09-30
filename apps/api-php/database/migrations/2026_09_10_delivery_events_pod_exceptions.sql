-- Vehicle Planning Phase 6E3A — Structured POD Evidence Exceptions.
--
-- Additive only: four new nullable columns on the existing delivery_events
-- table. No historical row is touched — every DELIVERED event recorded
-- before this migration simply has all four columns NULL, which is the
-- correct, honest "no structured exception data available" state (see
-- PodEvidenceService::derivePodStatus()'s own doc comment for how POD
-- status treats that going forward).
--
-- These replace the previous Phase 6E2 convention of folding "I could not
-- capture a delivery photo"/"Recipient unable to sign" into a
-- "[POD] ... not captured: <reason>"-prefixed line inside the free-text
-- `notes` column (see DriverPlanDetailPage.tsx's handleConfirmDelivery,
-- pre-6E3A) — that was never a stable, parseable contract, and this
-- migration is what Phase 6E3's own audit stopped and flagged instead of
-- building a notes parser against. `notes` itself is untouched and keeps
-- its original, sole purpose: the Driver's own free-text delivery notes.
--
-- Flags are TINYINT(1), matching delivery_events.stop_arrival_flag's own
-- existing convention on this same table (and Presenter::BOOLEANS' cast
-- list, updated alongside this migration) rather than introducing a new
-- boolean representation.
--
-- Reason columns are VARCHAR(200) — a short, single-line free-text reason
-- (the Driver UI's own <Input>, not a <textarea>) — deliberately smaller
-- than notes' VARCHAR(500) (full multi-line delivery notes) and larger
-- than failure_reason's VARCHAR(50) (a fixed enum code, not free text).
--
-- The CHECK constraints below enforce "reason is set exactly when its own
-- flag is true, and NULL exactly when its flag is false or unset" at the
-- database level, not merely in application code — mirroring
-- chk_delivery_events_type_shape's own existing role on this same table.
-- Every existing (pre-migration) row already satisfies both trivially:
-- flag NULL, reason NULL. Deliberately IS NULL/IS NOT NULL only, never an
-- empty-string comparison here — a non-empty, trimmed reason is enforced
-- in the application layer (Validator + DriverPortalService), where a
-- string literal doesn't have to survive being embedded in a dynamically
-- built ALTER TABLE statement.
--
-- Idempotent throughout — every ADD COLUMN/ADD CONSTRAINT below is guarded
-- so this file can be safely re-run against a database that already has it
-- partially or fully applied, exactly like
-- 2026_09_08_vehicle_plan_completion.sql.

SET @schema := DATABASE();

SET @has_photo_exception_flag := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'delivery_events' AND COLUMN_NAME = 'photo_exception_flag'
);
SET @sql := IF(@has_photo_exception_flag = 0,
  'ALTER TABLE delivery_events ADD COLUMN photo_exception_flag TINYINT(1) NULL AFTER notes',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_photo_exception_reason := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'delivery_events' AND COLUMN_NAME = 'photo_exception_reason'
);
SET @sql := IF(@has_photo_exception_reason = 0,
  'ALTER TABLE delivery_events ADD COLUMN photo_exception_reason VARCHAR(200) NULL AFTER photo_exception_flag',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_signature_exception_flag := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'delivery_events' AND COLUMN_NAME = 'signature_exception_flag'
);
SET @sql := IF(@has_signature_exception_flag = 0,
  'ALTER TABLE delivery_events ADD COLUMN signature_exception_flag TINYINT(1) NULL AFTER photo_exception_reason',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_signature_exception_reason := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'delivery_events' AND COLUMN_NAME = 'signature_exception_reason'
);
SET @sql := IF(@has_signature_exception_reason = 0,
  'ALTER TABLE delivery_events ADD COLUMN signature_exception_reason VARCHAR(200) NULL AFTER signature_exception_flag',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_chk_photo := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'delivery_events' AND CONSTRAINT_NAME = 'chk_delivery_events_photo_exception_reason'
);
SET @sql := IF(@has_chk_photo = 0,
  'ALTER TABLE delivery_events ADD CONSTRAINT chk_delivery_events_photo_exception_reason CHECK (
     (photo_exception_flag = 1 AND photo_exception_reason IS NOT NULL)
     OR (COALESCE(photo_exception_flag, 0) = 0 AND photo_exception_reason IS NULL)
   )',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_chk_signature := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'delivery_events' AND CONSTRAINT_NAME = 'chk_delivery_events_signature_exception_reason'
);
SET @sql := IF(@has_chk_signature = 0,
  'ALTER TABLE delivery_events ADD CONSTRAINT chk_delivery_events_signature_exception_reason CHECK (
     (signature_exception_flag = 1 AND signature_exception_reason IS NOT NULL)
     OR (COALESCE(signature_exception_flag, 0) = 0 AND signature_exception_reason IS NULL)
   )',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
