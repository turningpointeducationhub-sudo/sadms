-- Vehicle Planning Phase 5E — vehicle_plans starting-location columns.
--
-- Additive only, five nullable columns. Every existing row gets all five
-- NULL — no backfill, same precedent as 2026_09_07_vehicle_plan_driver_id.sql
-- (driver_id) and 2026_09_08_vehicle_plan_orders_stop_id.sql
-- (vehicle_plan_stop_id): a legacy plan simply renders "Not Set" and stays
-- fully readable/dispatchable exactly as it always has.
--
-- godown_id is a nullable stable link (ON DELETE SET NULL, mirrors
-- vehicle_plans.driver_id exactly) purely for future scoping — never read
-- by any rendering path. dispatch_location_name/address/latitude/longitude
-- are the actual display source of truth, a snapshot captured once at
-- selection time by VehiclePlanService and never refreshed from a live
-- godowns row afterward — identical in spirit to driver_name/driver_phone
-- staying authoritative regardless of what happens to the Driver Master
-- row later.
--
-- Guarded by an INFORMATION_SCHEMA check inside a throwaway procedure —
-- same idempotent-across-engines reasoning as every prior guarded ALTER
-- in this project (native `ADD COLUMN IF NOT EXISTS` is MariaDB-only and
-- fails outright on this repo's local MySQL dev database).

DELIMITER $$

DROP PROCEDURE IF EXISTS _migrate_2026_09_08_vehicle_plan_godown_id$$
CREATE PROCEDURE _migrate_2026_09_08_vehicle_plan_godown_id()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'godown_id'
  ) THEN
    ALTER TABLE vehicle_plans ADD COLUMN godown_id CHAR(36) NULL AFTER primary_area_id;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'dispatch_location_name'
  ) THEN
    ALTER TABLE vehicle_plans ADD COLUMN dispatch_location_name VARCHAR(160) NULL AFTER godown_id;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'dispatch_address'
  ) THEN
    ALTER TABLE vehicle_plans ADD COLUMN dispatch_address VARCHAR(400) NULL AFTER dispatch_location_name;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'dispatch_latitude'
  ) THEN
    ALTER TABLE vehicle_plans ADD COLUMN dispatch_latitude DECIMAL(10,7) NULL AFTER dispatch_address;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'dispatch_longitude'
  ) THEN
    ALTER TABLE vehicle_plans ADD COLUMN dispatch_longitude DECIMAL(10,7) NULL AFTER dispatch_latitude;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND INDEX_NAME = 'ix_vplans_tenant_godown'
  ) THEN
    ALTER TABLE vehicle_plans ADD INDEX ix_vplans_tenant_godown (tenant_id, godown_id);
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND CONSTRAINT_NAME = 'fk_vplans_godown'
  ) THEN
    ALTER TABLE vehicle_plans
      ADD CONSTRAINT fk_vplans_godown FOREIGN KEY (godown_id) REFERENCES godowns (id) ON DELETE SET NULL;
  END IF;
END$$

DELIMITER ;

CALL _migrate_2026_09_08_vehicle_plan_godown_id();
DROP PROCEDURE _migrate_2026_09_08_vehicle_plan_godown_id;
