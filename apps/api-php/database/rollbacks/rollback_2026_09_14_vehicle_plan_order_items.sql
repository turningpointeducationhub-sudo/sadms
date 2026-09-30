-- Rollback of 2026_09_14_vehicle_plan_order_items.sql (Phase 7E2C snapshot table).
-- Guarded: refuses if the table holds rows (snapshots exist; dropping them loses what each trip was planned to carry).
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_09_14_items$$
CREATE PROCEDURE _rb_2026_09_14_items()
BEGIN
  DECLARE n INT DEFAULT 0;
  IF EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_order_items') THEN
    SELECT COUNT(*) INTO n FROM vehicle_plan_order_items;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROLLBACK REFUSED: vehicle_plan_order_items holds snapshot rows'; END IF;
    DROP TABLE vehicle_plan_order_items;
  END IF;
END$$
DELIMITER ;
CALL _rb_2026_09_14_items();
DROP PROCEDURE _rb_2026_09_14_items;
