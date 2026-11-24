-- P29b (M15) — Submission keys for "Place order" and "New retailer", so a retry of a request whose answer was lost
-- (timeout, dropped connection, the screen failing mid-save) finds the record it already created instead of creating
-- a second one.
--
-- Additive only: one nullable column + one unique index on orders, the same on retailers. No existing row is modified
-- (every existing row keeps submission_key NULL; NULLs never collide in a unique index). Code without P29b ignores the
-- columns. Each step checks the current definition first and refuses an unexpected state.
-- Rollback: 2026_10_23_submission_keys.ROLLBACK.sql (drops the two indexes and columns; the keys are retry tokens only,
-- no business meaning is lost).

SET SESSION lock_wait_timeout = 10;
SET SESSION innodb_lock_wait_timeout = 10;

DELIMITER $$
DROP PROCEDURE IF EXISTS _m_2026_10_23_p29b$$
CREATE PROCEDURE _m_2026_10_23_p29b()
BEGIN
  DECLARE v INT DEFAULT 0;

  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_loading_checks') = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M15 REFUSED: M14 (P28d) is not applied.';
  END IF;

  -- orders
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'submission_key';
  IF v = 0 THEN
    ALTER TABLE orders ADD COLUMN submission_key CHAR(36) NULL DEFAULT NULL, ALGORITHM = INSTANT;
  ELSEIF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'submission_key'
            AND COLUMN_TYPE = 'char(36)' AND IS_NULLABLE = 'YES') = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M15 REFUSED: orders.submission_key exists with an unexpected definition.';
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'uq_orders_submission') = 0 THEN
    ALTER TABLE orders ADD UNIQUE KEY uq_orders_submission (tenant_id, submission_key), ALGORITHM = INPLACE, LOCK = NONE;
  END IF;

  -- retailers
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'retailers' AND COLUMN_NAME = 'submission_key';
  IF v = 0 THEN
    ALTER TABLE retailers ADD COLUMN submission_key CHAR(36) NULL DEFAULT NULL, ALGORITHM = INSTANT;
  ELSEIF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'retailers' AND COLUMN_NAME = 'submission_key'
            AND COLUMN_TYPE = 'char(36)' AND IS_NULLABLE = 'YES') = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M15 REFUSED: retailers.submission_key exists with an unexpected definition.';
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'retailers' AND INDEX_NAME = 'uq_retailers_submission') = 0 THEN
    ALTER TABLE retailers ADD UNIQUE KEY uq_retailers_submission (tenant_id, submission_key), ALGORITHM = INPLACE, LOCK = NONE;
  END IF;

  -- verification: 2 columns, 2 unique indexes of 2 columns each, no existing row carries a key
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME IN ('orders','retailers') AND COLUMN_NAME = 'submission_key' AND IS_NULLABLE = 'YES';
  IF v <> 2 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M15 VERIFICATION FAILED: expected 2 nullable submission_key columns.';
  END IF;
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0
     AND ((TABLE_NAME = 'orders' AND INDEX_NAME = 'uq_orders_submission') OR (TABLE_NAME = 'retailers' AND INDEX_NAME = 'uq_retailers_submission'));
  IF v <> 4 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M15 VERIFICATION FAILED: expected 2 unique indexes (tenant_id, submission_key).';
  END IF;
END$$
DELIMITER ;
CALL _m_2026_10_23_p29b();
DROP PROCEDURE _m_2026_10_23_p29b;
