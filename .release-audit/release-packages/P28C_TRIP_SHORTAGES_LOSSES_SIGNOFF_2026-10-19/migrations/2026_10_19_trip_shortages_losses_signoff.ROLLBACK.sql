-- P28c (M13) ROLLBACK — only valid while NO P28c record exists. Refuses otherwise: shortages, approved losses, recoveries,
-- damaged decisions, sign-offs and correction movements are business records and must stay; use recovery mode and fix
-- forward instead. Each step checks the current definition, so a partly applied M13 can also be rolled back.
SET SESSION lock_wait_timeout = 10;
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_10_19_p28c$$
CREATE PROCEDURE _rb_2026_10_19_p28c()
BEGIN
  DECLARE n INT DEFAULT 0;
  DECLARE t VARCHAR(64);
  DECLARE done INT DEFAULT 0;
  DECLARE cur CURSOR FOR SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME IN ('trip_return_shortages','trip_shortage_withdrawals','trip_loss_recoveries','damaged_goods_decisions','trip_reconciliation_signoffs','trip_reconciliation_corrections');
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;
  OPEN cur;
  rd: LOOP
    FETCH cur INTO t;
    IF done = 1 THEN LEAVE rd; END IF;
    SET @q = CONCAT('SELECT COUNT(*) INTO @n FROM `', t, '`');
    PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;
    IF @n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M13 ROLLBACK REFUSED: P28c records exist.'; END IF;
  END LOOP;
  CLOSE cur;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'shortage_id') = 1 THEN
    SELECT COUNT(*) INTO n FROM delivery_rejection_returns WHERE shortage_id IS NOT NULL OR correction_movement_id IS NOT NULL;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M13 ROLLBACK REFUSED: P28c loss or correction records exist.'; END IF;
  END IF;
  SELECT COUNT(*) INTO n FROM stock_movements WHERE `type` = 'RETURN_CORRECTION';
  IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M13 ROLLBACK REFUSED: RETURN_CORRECTION movements exist.'; END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'stock_reconciled_at') = 1 THEN
    SELECT COUNT(*) INTO n FROM vehicle_plans WHERE stock_reconciled_at IS NOT NULL;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M13 ROLLBACK REFUSED: a trip is signed off.'; END IF;
    ALTER TABLE vehicle_plans DROP COLUMN stock_reconciled_by_user_id, DROP COLUMN stock_reconciled_at;
  END IF;

  DROP TRIGGER IF EXISTS trg_drr_loss_needs_shortage;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND CONSTRAINT_NAME = 'fk_drr_shortage') > 0 THEN
    ALTER TABLE delivery_rejection_returns DROP FOREIGN KEY fk_drr_shortage;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'shortage_id') = 1 THEN
    ALTER TABLE delivery_rejection_returns DROP INDEX ix_drr_shortage, DROP COLUMN shortage_id, DROP COLUMN correction_movement_id;
  END IF;
  IF (SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'type') LIKE 'enum(%RETURN_CORRECTION%' THEN
    ALTER TABLE stock_movements MODIFY COLUMN `type` ENUM('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE','REJECTED_RETURN','RETURN_REDISPATCH') NOT NULL;
  END IF;
  DROP TABLE IF EXISTS trip_reconciliation_corrections;
  DROP TABLE IF EXISTS trip_reconciliation_signoffs;
  DROP TABLE IF EXISTS damaged_goods_decisions;
  DROP TABLE IF EXISTS trip_loss_recoveries;
  DROP TABLE IF EXISTS trip_shortage_withdrawals;
  DROP TABLE IF EXISTS trip_return_shortages;
  DELETE FROM schema_migrations WHERE filename = '2026_10_19_trip_shortages_losses_signoff.sql';
END$$
DELIMITER ;
CALL _rb_2026_10_19_p28c();
DROP PROCEDURE _rb_2026_10_19_p28c;
