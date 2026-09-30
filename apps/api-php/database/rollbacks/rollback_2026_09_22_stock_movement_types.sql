-- Rollback of 2026_09_22 (stock_movements.type back to the original five values).
-- Guarded: refuses if any row already uses REJECTED_RETURN or RETURN_REDISPATCH (the narrower enum cannot hold them;
-- the rows are real stock history and are never rewritten or deleted here).
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_09_22$$
CREATE PROCEDURE _rb_2026_09_22()
BEGIN
  DECLARE used INT DEFAULT 0;
  IF (SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'type') LIKE '%REJECTED_RETURN%' THEN
    SELECT COUNT(*) INTO used FROM stock_movements WHERE `type` IN ('REJECTED_RETURN','RETURN_REDISPATCH');
    IF used > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROLLBACK REFUSED: stock_movements rows of type REJECTED_RETURN/RETURN_REDISPATCH exist'; END IF;
    ALTER TABLE stock_movements MODIFY COLUMN `type` ENUM('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE') NOT NULL;
  END IF;
END$$
DELIMITER ;
CALL _rb_2026_09_22();
DROP PROCEDURE _rb_2026_09_22;
