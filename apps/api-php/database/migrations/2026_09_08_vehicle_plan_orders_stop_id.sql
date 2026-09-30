-- Vehicle Planning Phase 5B — vehicle_plan_orders.vehicle_plan_stop_id.
--
-- Additive only. Links each order-membership row to the physical stop
-- (vehicle_plan_stops) it currently belongs to. ON DELETE SET NULL, not
-- CASCADE: a stop is hard-deleted only when its last ACTIVE member is
-- removed during DRAFT editing (stops have no independent historical
-- meaning of their own — see VehiclePlanService.php's stop-sync helpers).
-- Any already-removed (removed_at IS NOT NULL), historical
-- vehicle_plan_orders rows that still reference that stop must keep
-- existing untouched — SET NULL preserves them, only clearing the
-- now-dangling stop reference, exactly mirroring the vehicle_plans.driver_id
-- FK pattern from 2026_09_07_vehicle_plan_driver_id.sql.
--
-- Guarded by an INFORMATION_SCHEMA check inside a throwaway procedure —
-- same idempotent-across-engines reasoning as that same migration.

DELIMITER $$

DROP PROCEDURE IF EXISTS _migrate_2026_09_08_vehicle_plan_orders_stop_id$$
CREATE PROCEDURE _migrate_2026_09_08_vehicle_plan_orders_stop_id()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'vehicle_plan_stop_id'
  ) THEN
    ALTER TABLE vehicle_plan_orders ADD COLUMN vehicle_plan_stop_id CHAR(36) NULL AFTER retailer_id;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND INDEX_NAME = 'ix_vpo_stop'
  ) THEN
    ALTER TABLE vehicle_plan_orders ADD INDEX ix_vpo_stop (vehicle_plan_stop_id);
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND CONSTRAINT_NAME = 'fk_vpo_stop'
  ) THEN
    ALTER TABLE vehicle_plan_orders
      ADD CONSTRAINT fk_vpo_stop FOREIGN KEY (vehicle_plan_stop_id) REFERENCES vehicle_plan_stops (id) ON DELETE SET NULL;
  END IF;
END$$

DELIMITER ;

CALL _migrate_2026_09_08_vehicle_plan_orders_stop_id();
DROP PROCEDURE _migrate_2026_09_08_vehicle_plan_orders_stop_id;
