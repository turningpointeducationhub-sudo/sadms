-- P29b (M15) ROLLBACK — drops the two unique indexes and the two submission_key columns. Safe at any time AFTER the
-- P29b backend files have been put back (tools/9_rollback.sh restores them first): the keys are retry tokens only;
-- no order, retailer or other business value is changed or lost. Each step checks the current definition, so a partly
-- applied M15 can also be rolled back.
SET SESSION lock_wait_timeout = 10;
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_10_23_p29b$$
CREATE PROCEDURE _rb_2026_10_23_p29b()
BEGIN
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'uq_orders_submission') > 0 THEN
    ALTER TABLE orders DROP INDEX uq_orders_submission;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'submission_key') > 0 THEN
    ALTER TABLE orders DROP COLUMN submission_key;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'retailers' AND INDEX_NAME = 'uq_retailers_submission') > 0 THEN
    ALTER TABLE retailers DROP INDEX uq_retailers_submission;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'retailers' AND COLUMN_NAME = 'submission_key') > 0 THEN
    ALTER TABLE retailers DROP COLUMN submission_key;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'submission_key' AND TABLE_NAME IN ('orders','retailers')) <> 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M15 ROLLBACK VERIFICATION FAILED: a submission_key column remains.';
  END IF;
END$$
DELIMITER ;
CALL _rb_2026_10_23_p29b();
DROP PROCEDURE _rb_2026_10_23_p29b;
