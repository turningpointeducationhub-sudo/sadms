-- P28d (M14) — Loading confirmation before dispatch, and the server-tool-only emergency bypass.
--
-- Additive only: three new tables, six nullable/defaulted columns on vehicle_plans, one column on the P28b control row,
-- one value appended to trip_return_expectations.quantity_basis. No existing row is modified: plans dispatched before
-- P28d keep loading_evidence NULL, which every screen reads as "Loading not recorded" (no backfill, no invented check).
-- Every step checks the current definition first and refuses an unexpected state.
-- The loading gate is NOT switched on here: trip_reconciliation_control.loading_gate_go_live_at stays NULL until the
-- install tool (step 4) records it after the P28d backend is in place. P28c code ignores everything added here.
-- Rollback: 2026_10_22_trip_loading_confirmation.ROLLBACK.sql (refuses once any loading check, bypass window or
-- confirmed / bypassed dispatch exists).

SET SESSION lock_wait_timeout = 10;
SET SESSION innodb_lock_wait_timeout = 10;

-- One loading check = one physical count of a PLANNED plan by a Super Admin. MATCHED (every line = plan) or SHORT.
-- Checks are never edited or deleted: a newer check, a reopen, a plan edit or a plan cancel sets superseded_*.
CREATE TABLE IF NOT EXISTS vehicle_plan_loading_checks (
  id                    CHAR(36)      NOT NULL,
  tenant_id             CHAR(36)      NOT NULL,
  vehicle_plan_id       CHAR(36)      NOT NULL,
  check_no              INT UNSIGNED  NOT NULL,
  result                ENUM('MATCHED','SHORT') NOT NULL,
  plan_content_version  INT UNSIGNED  NOT NULL,
  content_fingerprint   CHAR(64)      NOT NULL,
  godown_id             CHAR(36)      NULL,
  note                  VARCHAR(500)  NULL,
  checked_by_user_id    CHAR(36)      NOT NULL,
  checked_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  superseded_at         DATETIME(3)   NULL,
  superseded_reason     ENUM('NEWER_CHECK','PLAN_REOPENED','PLAN_EDITED','PLAN_CANCELLED') NULL,
  used_for_dispatch_at  DATETIME(3)   NULL,
  idempotency_key       CHAR(36)      NOT NULL,
  request_fingerprint   CHAR(64)      NOT NULL,
  active_marker         TINYINT UNSIGNED NULL,                          -- 1 while active, NULL once superseded
  PRIMARY KEY (id),
  UNIQUE KEY uq_vplc_idem (tenant_id, idempotency_key),
  UNIQUE KEY uq_vplc_no (vehicle_plan_id, check_no),
  UNIQUE KEY uq_vplc_one_active (vehicle_plan_id, active_marker),     -- at most one active check per plan
  KEY ix_vplc_tenant_plan (tenant_id, vehicle_plan_id),
  CONSTRAINT fk_vplc_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_vplc_plan FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_vplc_user FOREIGN KEY (checked_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_vplc_superseded CHECK ((superseded_at IS NULL) = (superseded_reason IS NULL)),
  CONSTRAINT chk_vplc_active CHECK ((superseded_at IS NULL) = (COALESCE(active_marker, 0) = 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_plan_loading_check_lines (
  id                          CHAR(36)      NOT NULL,
  check_id                    CHAR(36)      NOT NULL,
  vehicle_plan_order_item_id  CHAR(36)      NOT NULL,
  vehicle_plan_order_id       CHAR(36)      NOT NULL,
  order_id                    CHAR(36)      NOT NULL,
  order_item_id               CHAR(36)      NOT NULL,
  product_id                  CHAR(36)      NOT NULL,
  unit_code                   VARCHAR(20)   NOT NULL,
  planned_qty                 DECIMAL(14,3) NOT NULL,
  loaded_qty                  DECIMAL(14,3) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vplcl_line (check_id, vehicle_plan_order_item_id),
  CONSTRAINT fk_vplcl_check FOREIGN KEY (check_id) REFERENCES vehicle_plan_loading_checks (id),
  CONSTRAINT fk_vplcl_order FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_vplcl_order_item FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT chk_vplcl_qty CHECK (loaded_qty >= 0 AND loaded_qty <= planned_qty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Emergency bypass windows: written ONLY by tools/7b_loading_bypass.sh on the server (never by the application, never by
-- the deployment). A window is in force while ended_at IS NULL and UTC_TIMESTAMP(3) < expires_at, so it expires by itself;
-- the tool records the expiry (ended_reason EXPIRED, ended_at = expires_at) the next time it runs.
CREATE TABLE IF NOT EXISTS loading_gate_bypass_windows (
  id                 CHAR(36)      NOT NULL,
  enabled_at         DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  expires_at         DATETIME(3)   NOT NULL,
  reason             VARCHAR(500)  NOT NULL,
  authorised_by      VARCHAR(120)  NOT NULL,
  authorisation_ref  VARCHAR(200)  NOT NULL,
  enabled_via        VARCHAR(80)   NOT NULL,
  ended_at           DATETIME(3)   NULL,
  ended_reason       ENUM('DISABLED','EXPIRED') NULL,
  ended_note         VARCHAR(500)  NULL,
  ended_via          VARCHAR(80)   NULL,
  PRIMARY KEY (id),
  KEY ix_lgbw_open (ended_at, expires_at),
  CONSTRAINT chk_lgbw_bounded CHECK (expires_at > enabled_at AND TIMESTAMPDIFF(MINUTE, enabled_at, expires_at) <= 1440),
  CONSTRAINT chk_lgbw_reason CHECK (CHAR_LENGTH(reason) >= 10 AND CHAR_LENGTH(authorised_by) >= 2 AND CHAR_LENGTH(authorisation_ref) >= 10),
  CONSTRAINT chk_lgbw_ended CHECK ((ended_at IS NULL) = (ended_reason IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
DROP PROCEDURE IF EXISTS _m_2026_10_22_p28d$$
CREATE PROCEDURE _m_2026_10_22_p28d()
BEGIN
  DECLARE v INT DEFAULT 0;
  DECLARE v_type TEXT DEFAULT NULL;
  DECLARE added INT DEFAULT 0;

  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_reconciliation_signoffs') = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 REFUSED: M13 (P28c) is not applied.';
  END IF;

  -- vehicle_plans: content version (bumped under the plan lock by every write that changes what the trip carries) and
  -- what dispatch recorded about loading. NULL loading_evidence = dispatched before P28d (or not dispatched yet).
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'content_version';
  IF v = 0 THEN
    SET added = 1;
    ALTER TABLE vehicle_plans
      ADD COLUMN content_version INT UNSIGNED NOT NULL DEFAULT 0 AFTER stock_reconciled_by_user_id,
      ADD COLUMN loading_evidence ENUM('CONFIRMED','EMERGENCY_BYPASS','NOT_RECORDED') NULL AFTER content_version,
      ADD COLUMN dispatch_loading_check_id CHAR(36) NULL AFTER loading_evidence,
      ADD COLUMN dispatch_bypass_window_id CHAR(36) NULL AFTER dispatch_loading_check_id,
      ADD COLUMN dispatch_idempotency_key CHAR(36) NULL AFTER dispatch_bypass_window_id,
      ADD COLUMN dispatch_request_fingerprint CHAR(64) NULL AFTER dispatch_idempotency_key,
      ADD UNIQUE KEY uq_vp_dispatch_idem (tenant_id, dispatch_idempotency_key),
      ADD CONSTRAINT fk_vp_dispatch_check FOREIGN KEY (dispatch_loading_check_id) REFERENCES vehicle_plan_loading_checks (id),
      ADD CONSTRAINT fk_vp_dispatch_bypass FOREIGN KEY (dispatch_bypass_window_id) REFERENCES loading_gate_bypass_windows (id);
  END IF;

  -- P28b control row: the loading gate's go-live (NULL = gate not live; set by the install tool, never by this migration).
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_reconciliation_control' AND COLUMN_NAME = 'loading_gate_go_live_at';
  IF v = 0 THEN
    ALTER TABLE trip_reconciliation_control ADD COLUMN loading_gate_go_live_at DATETIME(3) NULL AFTER legacy_cancel_exception;
  END IF;

  -- expected returns of a trip whose loading was confirmed say so (quantities are identical in v1: loaded = planned).
  SELECT COLUMN_TYPE INTO v_type FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_return_expectations' AND COLUMN_NAME = 'quantity_basis';
  IF v_type = 'enum(''PLANNED_LOADING_NOT_RECORDED'')' THEN
    ALTER TABLE trip_return_expectations MODIFY COLUMN quantity_basis ENUM('PLANNED_LOADING_NOT_RECORDED','LOADED_CONFIRMED') NOT NULL DEFAULT 'PLANNED_LOADING_NOT_RECORDED';
  ELSEIF v_type <> 'enum(''PLANNED_LOADING_NOT_RECORDED'',''LOADED_CONFIRMED'')' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 REFUSED: trip_return_expectations.quantity_basis has an unexpected definition.';
  END IF;

  -- verification
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
     AND ((TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME IN ('content_version','loading_evidence','dispatch_loading_check_id','dispatch_bypass_window_id','dispatch_idempotency_key','dispatch_request_fingerprint'))
       OR (TABLE_NAME = 'trip_reconciliation_control' AND COLUMN_NAME = 'loading_gate_go_live_at'));
  IF v <> 7 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 VERIFICATION FAILED: expected 7 new columns.';
  END IF;
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME IN ('vehicle_plan_loading_checks','vehicle_plan_loading_check_lines','loading_gate_bypass_windows');
  IF v <> 3 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 VERIFICATION FAILED: expected 3 new tables.';
  END IF;
  SELECT COUNT(*) INTO v FROM vehicle_plans WHERE loading_evidence IS NOT NULL OR content_version <> 0;
  IF added = 1 AND v <> 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M14 VERIFICATION FAILED: an existing plan row was changed.';
  END IF;
END$$
DELIMITER ;
CALL _m_2026_10_22_p28d();
DROP PROCEDURE _m_2026_10_22_p28d;

-- Database-level loading gate (owner review 2026-10-22): enforcement that does not depend on which PHP code a web worker is
-- running. While trip_reconciliation_control.loading_gate_go_live_at is NULL both triggers do nothing (P28c behaviour).
-- Once it is set, (1) a vehicle plan can become DISPATCHED only with a current Matched loading check of that plan and
-- version, or an emergency-bypass window in force, written in the SAME UPDATE — older code (a stale opcache entry, or a
-- request already running when the gate is switched on) never writes these columns and is refused, rolling back its whole
-- dispatch (stock, invoice, history) with it; (2) an order on a DRAFT or PLANNED vehicle plan can become DISPATCHED only
-- inside that plan's own dispatch (VehiclePlanService marks it with @sadms_p28d_dispatching_plan for its own transaction).
DROP TRIGGER IF EXISTS trg_vp_loading_gate;
DROP TRIGGER IF EXISTS trg_orders_loading_gate;
DELIMITER $$
CREATE TRIGGER trg_vp_loading_gate BEFORE UPDATE ON vehicle_plans FOR EACH ROW
BEGIN
  IF NEW.status = 'DISPATCHED' AND OLD.status <> 'DISPATCHED'
     AND (SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1) IS NOT NULL THEN
    IF NOT (
         (NEW.loading_evidence = 'CONFIRMED' AND EXISTS (
            SELECT 1 FROM vehicle_plan_loading_checks c
             WHERE c.id = NEW.dispatch_loading_check_id AND c.vehicle_plan_id = NEW.id AND c.result = 'MATCHED'
               AND c.active_marker = 1 AND c.plan_content_version = NEW.content_version))
      OR (NEW.loading_evidence = 'EMERGENCY_BYPASS' AND EXISTS (
            SELECT 1 FROM loading_gate_bypass_windows w
             WHERE w.id = NEW.dispatch_bypass_window_id AND w.ended_at IS NULL
               AND w.enabled_at <= UTC_TIMESTAMP(3) AND w.expires_at > UTC_TIMESTAMP(3)))
    ) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'P28d gate: dispatch refused by the database - a current Matched loading check is required. Reload the page.';
    END IF;
  END IF;
END$$
CREATE TRIGGER trg_orders_loading_gate BEFORE UPDATE ON orders FOR EACH ROW
BEGIN
  IF NEW.status = 'DISPATCHED' AND OLD.status <> 'DISPATCHED'
     AND (SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1) IS NOT NULL
     AND EXISTS (SELECT 1 FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id
                  WHERE vpo.order_id = NEW.id AND vpo.removed_at IS NULL AND vp.status IN ('DRAFT', 'PLANNED')
                    AND vp.id <> COALESCE(@sadms_p28d_dispatching_plan, '')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'P28d gate: order dispatch refused by the database - the order is on a DRAFT or PLANNED vehicle plan; dispatch it with that plan.';
  END IF;
END$$
DELIMITER ;
