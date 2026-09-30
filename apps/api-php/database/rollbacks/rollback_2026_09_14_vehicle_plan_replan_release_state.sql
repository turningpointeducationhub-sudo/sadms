-- Rollback of 2026_09_14_vehicle_plan_replan_release_state.sql (Phase 7E3A).
-- Guarded: refuses if any membership has been released (released_for_replan_at IS NOT NULL) — those rows would violate the
-- restored two-state CHECK and their release facts would be lost.
-- NOT transactional (DDL): the guard runs BEFORE any change. Restores the ORIGINAL production constraint text, captured
-- from production on 2026-09-21:
--   (removed_at IS NULL AND active_order_id IS NOT NULL AND active_order_id = order_id) OR (removed_at IS NOT NULL AND active_order_id IS NULL)
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_09_14_release$$
CREATE PROCEDURE _rb_2026_09_14_release()
BEGIN
  DECLARE released INT DEFAULT 0;
  IF EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plan_orders' AND COLUMN_NAME = 'released_for_replan_at') THEN
    SELECT COUNT(*) INTO released FROM vehicle_plan_orders WHERE released_for_replan_at IS NOT NULL;
    IF released > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROLLBACK REFUSED: released memberships exist'; END IF;

    ALTER TABLE vehicle_plan_orders DROP CONSTRAINT chk_vpo_release_fields_consistent;
    ALTER TABLE vehicle_plan_orders DROP CONSTRAINT chk_vpo_active_assignment;
    ALTER TABLE vehicle_plan_orders ADD CONSTRAINT chk_vpo_active_assignment CHECK (
      (removed_at IS NULL AND active_order_id IS NOT NULL AND active_order_id = order_id)
      OR (removed_at IS NOT NULL AND active_order_id IS NULL));
    ALTER TABLE vehicle_plan_orders DROP FOREIGN KEY fk_vpo_released_by;
    ALTER TABLE vehicle_plan_orders DROP INDEX uq_vpo_release_idempotency;
    ALTER TABLE vehicle_plan_orders
      DROP COLUMN release_request_fingerprint, DROP COLUMN release_idempotency_key, DROP COLUMN release_reason,
      DROP COLUMN released_by_user_id, DROP COLUMN released_for_replan_at;
  END IF;
END$$
DELIMITER ;
CALL _rb_2026_09_14_release();
DROP PROCEDURE _rb_2026_09_14_release;
