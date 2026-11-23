-- P28b (M12) — Trip expected returns and physical receipts.
--
-- Additive except for three deliberate, guarded changes to delivery_rejection_returns (the single physical-return
-- fact table): delivery_event_item_id becomes NULL-able (a record now has exactly one source: an attempt line OR a
-- trip expectation), disposition gains DAMAGED_RECEIVED, and the idempotency unique key widens to
-- (tenant, key, source, disposition) so one receipt can record saleable and damaged quantity for the same line.
-- No existing row is modified. Every step checks the current definition first and refuses an unexpected state.
-- Rollback: 2026_10_13_trip_return_expectations.ROLLBACK.sql (refuses once any P28b record exists).

SET SESSION lock_wait_timeout = 10;
SET SESSION innodb_lock_wait_timeout = 10;

CREATE TABLE IF NOT EXISTS trip_return_expectations (
  id                     CHAR(36)      NOT NULL,
  tenant_id              CHAR(36)      NOT NULL,
  vehicle_plan_id        CHAR(36)      NOT NULL,
  vehicle_plan_order_id  CHAR(36)      NOT NULL,
  order_id               CHAR(36)      NOT NULL,
  order_item_id          CHAR(36)      NOT NULL,
  product_id             CHAR(36)      NOT NULL,
  unit_code              VARCHAR(10)   NOT NULL,
  planned_qty            DECIMAL(14,3) NOT NULL,
  delivered_qty          DECIMAL(14,3) NOT NULL,
  not_accepted_qty       DECIMAL(14,3) NOT NULL,
  expected_qty           DECIMAL(14,3) NOT NULL,
  source                 ENUM('UNACTIONED_AT_COMPLETION') NOT NULL DEFAULT 'UNACTIONED_AT_COMPLETION',
  quantity_basis         ENUM('PLANNED_LOADING_NOT_RECORDED') NOT NULL DEFAULT 'PLANNED_LOADING_NOT_RECORDED',
  created_by_user_id     CHAR(36)      NOT NULL,
  created_at             DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_tre_membership_item (vehicle_plan_order_id, order_item_id),
  KEY ix_tre_tenant_plan (tenant_id, vehicle_plan_id),
  KEY ix_tre_tenant_order (tenant_id, order_id),
  KEY ix_tre_tenant_order_item (tenant_id, order_item_id),
  CONSTRAINT fk_tre_tenant     FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_tre_plan       FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_tre_membership FOREIGN KEY (vehicle_plan_order_id) REFERENCES vehicle_plan_orders (id),
  CONSTRAINT fk_tre_order      FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_tre_order_item FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT fk_tre_product    FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT fk_tre_created_by FOREIGN KEY (created_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_tre_expected_positive CHECK (expected_qty > 0),
  CONSTRAINT chk_tre_equation CHECK (expected_qty = planned_qty - delivered_qty - not_accepted_qty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
DROP PROCEDURE IF EXISTS _m_2026_10_13_p28b$$
CREATE PROCEDURE _m_2026_10_13_p28b()
BEGIN
  DECLARE v INT DEFAULT 0;
  DECLARE v_sig TEXT DEFAULT NULL;

  -- delivery_rejection_returns.trip_return_expectation_id
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'trip_return_expectation_id';
  IF v = 0 THEN
    ALTER TABLE delivery_rejection_returns
      ADD COLUMN trip_return_expectation_id CHAR(36) NULL AFTER delivery_event_item_id,
      ADD COLUMN receiving_godown_id CHAR(36) NULL AFTER actor_user_id,
      ADD COLUMN receipt_batch_id CHAR(36) NULL AFTER receiving_godown_id,
      ADD CONSTRAINT fk_drr_expectation FOREIGN KEY (trip_return_expectation_id) REFERENCES trip_return_expectations (id),
      ADD CONSTRAINT fk_drr_receiving_godown FOREIGN KEY (receiving_godown_id) REFERENCES godowns (id),
      ADD KEY ix_drr_tenant_expectation (tenant_id, trip_return_expectation_id, created_at);
  END IF;

  -- delivery_event_item_id NULL-able (only if still NOT NULL)
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'delivery_event_item_id' AND IS_NULLABLE = 'NO';
  IF v = 1 THEN
    ALTER TABLE delivery_rejection_returns MODIFY COLUMN delivery_event_item_id CHAR(36) NULL;
  END IF;

  -- source_id = the one source of the record (attempt line OR expectation), maintained by the application and
  -- enforced by chk_drr_source_id. Existing rows get their attempt-line id; no other existing value changes.
  -- (MariaDB refuses a generated column over these foreign-key columns.)
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'source_id';
  IF v = 0 THEN
    ALTER TABLE delivery_rejection_returns ADD COLUMN source_id CHAR(36) NULL AFTER trip_return_expectation_id;
  END IF;
  UPDATE delivery_rejection_returns SET source_id = delivery_event_item_id WHERE source_id IS NULL AND delivery_event_item_id IS NOT NULL;
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'source_id' AND IS_NULLABLE = 'YES';
  IF v = 1 THEN
    ALTER TABLE delivery_rejection_returns MODIFY COLUMN source_id CHAR(36) NOT NULL;
  END IF;
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_drr_source_id';
  IF v = 0 THEN
    ALTER TABLE delivery_rejection_returns
      ADD CONSTRAINT chk_drr_source_id CHECK (source_id = COALESCE(delivery_event_item_id, trip_return_expectation_id));
  END IF;

  -- exactly one source
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_drr_one_source';
  IF v = 0 THEN
    ALTER TABLE delivery_rejection_returns
      ADD CONSTRAINT chk_drr_one_source CHECK ((delivery_event_item_id IS NULL) <> (trip_return_expectation_id IS NULL));
  END IF;

  -- disposition + DAMAGED_RECEIVED (refuse an unknown definition)
  SELECT COLUMN_TYPE INTO v_sig FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'disposition';
  IF v_sig = 'enum(''RESTOCK'',''WRITTEN_OFF'')' THEN
    ALTER TABLE delivery_rejection_returns MODIFY COLUMN disposition ENUM('RESTOCK','WRITTEN_OFF','DAMAGED_RECEIVED') NOT NULL;
  ELSEIF v_sig <> 'enum(''RESTOCK'',''WRITTEN_OFF'',''DAMAGED_RECEIVED'')' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M12 REFUSED: delivery_rejection_returns.disposition has an unexpected definition.';
  END IF;

  -- idempotency key: (tenant, key, event item) -> (tenant, key, source, disposition). The new key is a strict
  -- superset of the old one's uniqueness, so every existing row satisfies it.
  SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) INTO v_sig FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND INDEX_NAME = 'uq_drr_idem_source';
  IF v_sig IS NULL THEN
    ALTER TABLE delivery_rejection_returns ADD UNIQUE KEY uq_drr_idem_source (tenant_id, idempotency_key, source_id, disposition);
  ELSEIF v_sig <> 'tenant_id,idempotency_key,source_id,disposition' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M12 REFUSED: uq_drr_idem_source has an unexpected definition.';
  END IF;
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND INDEX_NAME = 'uq_drr_idempotency';
  IF v > 0 THEN
    ALTER TABLE delivery_rejection_returns DROP INDEX uq_drr_idempotency;
  END IF;

  -- vehicle_plans.trip_returns_recorded_at (the go-live boundary marker, set only by P28b's Complete Plan)
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'trip_returns_recorded_at';
  IF v = 0 THEN
    ALTER TABLE vehicle_plans ADD COLUMN trip_returns_recorded_at DATETIME(3) NULL AFTER completion_snapshot;
  END IF;

  -- verification
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
     AND ((TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME IN ('trip_return_expectation_id','source_id','receiving_godown_id','receipt_batch_id'))
       OR (TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'trip_returns_recorded_at'));
  IF v <> 5 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M12 VERIFICATION FAILED: expected 5 new columns.';
  END IF;
END$$
DELIMITER ;
CALL _m_2026_10_13_p28b();
DROP PROCEDURE _m_2026_10_13_p28b;

-- source_id for writers that do not set it (records written by pre-P28b code, e.g. after a code-only rollback to P28a,
-- and older test fixtures): the one source of the record. P28b code always sets it; chk_drr_source_id still checks it.
DROP TRIGGER IF EXISTS trg_drr_source_id;
CREATE TRIGGER trg_drr_source_id BEFORE INSERT ON delivery_rejection_returns FOR EACH ROW
  SET NEW.source_id = COALESCE(NEW.source_id, NEW.delivery_event_item_id, NEW.trip_return_expectation_id);

-- P28b control row (one row, id = 1), changed only by the server tools (4_install_backend, 7_reconciliation_mode):
--   go_live_at        when the P28b backend was installed (set by tool 4 if NULL). The legacy cancellation exception
--                     applies only to trips COMPLETED BEFORE this moment; NULL = no exception for anyone (fail closed).
--   writes_mode       ACTIVE | RECEIPTS_PAUSED (both receipt entry points refuse) | ALL_PAUSED (also Complete Plan, the
--                     legacy cancellation and Close/Release that rely on an expected return). Reads never pause.
--   legacy_cancel_exception  DISABLED (default) | ENABLED — the owner's separate policy decision.
-- Every change is appended to trip_reconciliation_control_log by the tool that made it.
CREATE TABLE IF NOT EXISTS trip_reconciliation_control (
  id                       TINYINT UNSIGNED NOT NULL,
  go_live_at               DATETIME(3) NULL,
  writes_mode              ENUM('ACTIVE','RECEIPTS_PAUSED','ALL_PAUSED') NOT NULL DEFAULT 'ACTIVE',
  legacy_cancel_exception  ENUM('DISABLED','ENABLED') NOT NULL DEFAULT 'DISABLED',
  note                     VARCHAR(500) NULL,
  updated_at               DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  CONSTRAINT chk_trc_single_row CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO trip_reconciliation_control (id) VALUES (1);
CREATE TABLE IF NOT EXISTS trip_reconciliation_control_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  changed_at  DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  field       VARCHAR(40) NOT NULL,
  old_value   VARCHAR(40) NULL,
  new_value   VARCHAR(40) NULL,
  note        VARCHAR(500) NOT NULL,
  changed_via VARCHAR(80) NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
