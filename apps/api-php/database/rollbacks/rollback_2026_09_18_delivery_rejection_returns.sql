-- Rollback of 2026_09_18_delivery_rejection_returns.sql (Phase 7F1 tables).
-- Guarded: refuses if either table holds any row (a return receipt has been recorded).
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_09_18$$
CREATE PROCEDURE _rb_2026_09_18()
BEGIN
  DECLARE n INT DEFAULT 0;
  IF EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns') THEN
    SELECT COUNT(*) INTO n FROM delivery_rejection_returns;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROLLBACK REFUSED: delivery_rejection_returns holds rows (physical returns were recorded)'; END IF;
  END IF;
  IF EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_return_reconsumptions') THEN
    SELECT COUNT(*) INTO n FROM delivery_return_reconsumptions;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROLLBACK REFUSED: delivery_return_reconsumptions holds rows'; END IF;
  END IF;
  DROP TABLE IF EXISTS delivery_return_reconsumptions;
  DROP TABLE IF EXISTS delivery_rejection_returns;
END$$
DELIMITER ;
CALL _rb_2026_09_18();
DROP PROCEDURE _rb_2026_09_18;
