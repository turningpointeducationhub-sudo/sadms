-- P28b (M12) ROLLBACK — only valid while NO P28b record exists. Refuses otherwise: once expected returns or receipts
-- exist they are business records (stock movements already posted) and must stay; roll back the code only.
-- Each step checks the current definition, so a partly applied M12 can also be rolled back.
SET SESSION lock_wait_timeout = 10;
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_10_13_p28b$$
CREATE PROCEDURE _rb_2026_10_13_p28b()
BEGIN
  DECLARE n INT DEFAULT 0;
  DECLARE has_col INT DEFAULT 0;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_return_expectations') = 1 THEN
    SELECT COUNT(*) INTO n FROM trip_return_expectations;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M12 ROLLBACK REFUSED: trip_return_expectations has rows.'; END IF;
  END IF;
  SELECT COUNT(*) INTO has_col FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'receipt_batch_id';
  IF has_col = 1 THEN
    SELECT COUNT(*) INTO n FROM delivery_rejection_returns
     WHERE trip_return_expectation_id IS NOT NULL OR disposition = 'DAMAGED_RECEIVED' OR receipt_batch_id IS NOT NULL OR receiving_godown_id IS NOT NULL;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M12 ROLLBACK REFUSED: P28b return records exist.'; END IF;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'trip_returns_recorded_at') = 1 THEN
    SELECT COUNT(*) INTO n FROM vehicle_plans WHERE trip_returns_recorded_at IS NOT NULL;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M12 ROLLBACK REFUSED: a plan was completed under P28b.'; END IF;
    ALTER TABLE vehicle_plans DROP COLUMN trip_returns_recorded_at;
  END IF;

  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND INDEX_NAME = 'uq_drr_idempotency') = 0 THEN
    ALTER TABLE delivery_rejection_returns ADD UNIQUE KEY uq_drr_idempotency (tenant_id, idempotency_key, delivery_event_item_id);
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND INDEX_NAME = 'uq_drr_idem_source') > 0 THEN
    ALTER TABLE delivery_rejection_returns DROP INDEX uq_drr_idem_source;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_drr_source_id') > 0 THEN
    ALTER TABLE delivery_rejection_returns DROP CONSTRAINT chk_drr_source_id;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_drr_one_source') > 0 THEN
    ALTER TABLE delivery_rejection_returns DROP CONSTRAINT chk_drr_one_source;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'source_id') = 1 THEN
    ALTER TABLE delivery_rejection_returns DROP COLUMN source_id;
  END IF;
  ALTER TABLE delivery_rejection_returns MODIFY COLUMN delivery_event_item_id CHAR(36) NOT NULL;
  ALTER TABLE delivery_rejection_returns MODIFY COLUMN disposition ENUM('RESTOCK','WRITTEN_OFF') NOT NULL;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND CONSTRAINT_NAME = 'fk_drr_expectation') > 0 THEN
    ALTER TABLE delivery_rejection_returns DROP FOREIGN KEY fk_drr_expectation, DROP FOREIGN KEY fk_drr_receiving_godown;
  END IF;
  IF has_col = 1 THEN
    ALTER TABLE delivery_rejection_returns DROP INDEX ix_drr_tenant_expectation,
      DROP COLUMN trip_return_expectation_id, DROP COLUMN receiving_godown_id, DROP COLUMN receipt_batch_id;
  END IF;
  DROP TRIGGER IF EXISTS trg_drr_source_id;
  DROP TABLE IF EXISTS trip_return_expectations;
  -- control row + its change log: operational settings, not business records
  DROP TABLE IF EXISTS trip_reconciliation_control_log;
  DROP TABLE IF EXISTS trip_reconciliation_control;
  DELETE FROM schema_migrations WHERE filename = '2026_10_13_trip_return_expectations.sql';
END$$
DELIMITER ;
CALL _rb_2026_10_13_p28b();
DROP PROCEDURE _rb_2026_10_13_p28b;
