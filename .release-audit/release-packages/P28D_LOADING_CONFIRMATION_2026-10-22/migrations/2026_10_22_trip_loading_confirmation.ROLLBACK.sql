-- P28d (M14) ROLLBACK — only valid while NO P28d record exists. Refuses otherwise: loading checks, bypass windows and
-- dispatches that recorded a confirmed or bypassed loading are business records and must stay; use the recovery options
-- in RECOVERY.md and fix forward instead. Each step checks the current definition, so a partly applied M14 can also be
-- rolled back. The loading gate must be off (loading_gate_go_live_at NULL) first: tools/9_rollback.sh clears it.
SET SESSION lock_wait_timeout = 10;
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_10_22_p28d$$
CREATE PROCEDURE _rb_2026_10_22_p28d()
BEGIN
  DECLARE n INT DEFAULT 0;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_loading_checks') = 1 THEN
    SELECT COUNT(*) INTO n FROM vehicle_plan_loading_checks;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 ROLLBACK REFUSED: loading checks exist.'; END IF;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'loading_gate_bypass_windows') = 1 THEN
    SELECT COUNT(*) INTO n FROM loading_gate_bypass_windows;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 ROLLBACK REFUSED: emergency bypass windows exist.'; END IF;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'loading_evidence') = 1 THEN
    SELECT COUNT(*) INTO n FROM vehicle_plans WHERE loading_evidence IN ('CONFIRMED','EMERGENCY_BYPASS');
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 ROLLBACK REFUSED: a trip was dispatched with confirmed or bypassed loading.'; END IF;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_return_expectations' AND COLUMN_NAME = 'quantity_basis' AND COLUMN_TYPE LIKE '%LOADED_CONFIRMED%') = 1 THEN
    SELECT COUNT(*) INTO n FROM trip_return_expectations WHERE quantity_basis = 'LOADED_CONFIRMED';
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 ROLLBACK REFUSED: expected returns recorded on confirmed loading exist.'; END IF;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_reconciliation_control' AND COLUMN_NAME = 'loading_gate_go_live_at') = 1 THEN
    SELECT COUNT(*) INTO n FROM trip_reconciliation_control WHERE loading_gate_go_live_at IS NOT NULL;
    IF n > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 ROLLBACK REFUSED: the loading gate is still on (clear it with tools/9_rollback.sh first).'; END IF;
    ALTER TABLE trip_reconciliation_control DROP COLUMN loading_gate_go_live_at;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_return_expectations' AND COLUMN_NAME = 'quantity_basis' AND COLUMN_TYPE LIKE '%LOADED_CONFIRMED%') = 1 THEN
    ALTER TABLE trip_return_expectations MODIFY COLUMN quantity_basis ENUM('PLANNED_LOADING_NOT_RECORDED') NOT NULL DEFAULT 'PLANNED_LOADING_NOT_RECORDED';
  END IF;
  DROP TRIGGER IF EXISTS trg_vp_loading_gate;
  DROP TRIGGER IF EXISTS trg_orders_loading_gate;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND CONSTRAINT_NAME = 'fk_vp_dispatch_check') > 0 THEN
    ALTER TABLE vehicle_plans DROP FOREIGN KEY fk_vp_dispatch_check;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND CONSTRAINT_NAME = 'fk_vp_dispatch_bypass') > 0 THEN
    ALTER TABLE vehicle_plans DROP FOREIGN KEY fk_vp_dispatch_bypass;
  END IF;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'content_version') = 1 THEN
    ALTER TABLE vehicle_plans DROP INDEX uq_vp_dispatch_idem, DROP COLUMN dispatch_request_fingerprint, DROP COLUMN dispatch_idempotency_key,
      DROP COLUMN dispatch_bypass_window_id, DROP COLUMN dispatch_loading_check_id, DROP COLUMN loading_evidence, DROP COLUMN content_version;
  END IF;
  DROP TABLE IF EXISTS vehicle_plan_loading_check_lines;
  DROP TABLE IF EXISTS vehicle_plan_loading_checks;
  DROP TABLE IF EXISTS loading_gate_bypass_windows;
  DELETE FROM schema_migrations WHERE filename = '2026_10_22_trip_loading_confirmation.sql';
END$$
DELIMITER ;
CALL _rb_2026_10_22_p28d();
DROP PROCEDURE _rb_2026_10_22_p28d;
