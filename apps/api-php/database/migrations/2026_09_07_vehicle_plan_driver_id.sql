-- Vehicle Planning Phase 5A — vehicle_plans.driver_id.
--
-- Additive only. driver_name/driver_phone (the existing historical
-- snapshots every plan already renders from) are untouched and remain the
-- display source of truth for every plan, old or new — this column is
-- purely an optional stable link to drivers(id) for driver-dashboard
-- scoping (Phase 5D), never read by any rendering path itself. Every
-- existing row gets driver_id = NULL; no backfill.
--
-- Guarded by an INFORMATION_SCHEMA check inside a throwaway procedure
-- rather than `ADD COLUMN IF NOT EXISTS` — same reasoning as
-- 2026_09_05_payment_tracking.sql: that native syntax is MariaDB-only and
-- fails outright on this repo's local MySQL dev database, so the guarded
-- form is what actually made it possible to prove idempotency locally
-- (run twice against a real database) rather than assuming production's
-- engine behaves the same way.

DELIMITER $$

DROP PROCEDURE IF EXISTS _migrate_2026_09_07_vehicle_plan_driver_id$$
CREATE PROCEDURE _migrate_2026_09_07_vehicle_plan_driver_id()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'driver_id'
  ) THEN
    ALTER TABLE vehicle_plans ADD COLUMN driver_id CHAR(36) NULL AFTER driver_phone;
  END IF;

  -- Driver Dashboard (Phase 5D) will filter tenant+driver together —
  -- nothing today indexes driver_id at all.
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND INDEX_NAME = 'ix_vplans_tenant_driver'
  ) THEN
    ALTER TABLE vehicle_plans ADD INDEX ix_vplans_tenant_driver (tenant_id, driver_id);
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND CONSTRAINT_NAME = 'fk_vplans_driver'
  ) THEN
    ALTER TABLE vehicle_plans
      ADD CONSTRAINT fk_vplans_driver FOREIGN KEY (driver_id) REFERENCES drivers (id) ON DELETE SET NULL;
  END IF;
END$$

DELIMITER ;

CALL _migrate_2026_09_07_vehicle_plan_driver_id();
DROP PROCEDURE _migrate_2026_09_07_vehicle_plan_driver_id;
