-- Vehicle Planning 7F/7E — stock_movements.type: admit the two movement types the returns / re-plan code writes.
--
-- Found during the staged-rollout rehearsal (2026-09-22): production's stock_movements.type is
--   ENUM('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE')
-- but Stock::increase() is called with 'REJECTED_RETURN' (DeliveryReturnService, RESTOCK disposition) and 'RETURN_REDISPATCH'
-- (VehiclePlanService, re-dispatch of returned stock). On production's real schema either INSERT fails with
-- "Data truncated for column 'type'" and the whole transaction rolls back. The test databases declare the column as
-- VARCHAR(20), which is why the automated suites never saw it.
--
-- Change: append the two values to the END of the enum. Appending never renumbers existing values, so every existing row
-- and every existing writer is unaffected. Idempotent: skipped when both values are already present.
-- Data: none written, none altered. Must be applied before Package P5 (returns) / P6 (re-plan re-dispatch).
DELIMITER $$
DROP PROCEDURE IF EXISTS _m_2026_09_22$$
CREATE PROCEDURE _m_2026_09_22()
BEGIN
  IF (SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'type') LIKE 'enum(%'
     AND (SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'type') NOT LIKE '%REJECTED_RETURN%' THEN
    ALTER TABLE stock_movements
      MODIFY COLUMN `type` ENUM('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE','REJECTED_RETURN','RETURN_REDISPATCH') NOT NULL;
  END IF;
END$$
DELIMITER ;
CALL _m_2026_09_22();
DROP PROCEDURE _m_2026_09_22;
