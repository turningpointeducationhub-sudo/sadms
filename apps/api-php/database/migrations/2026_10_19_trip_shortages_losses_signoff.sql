-- P28c (M13) — Shortages, loss approval, damaged-goods decisions, linked loss recovery, corrections, sign-off.
--
-- Additive only: six new tables, two nullable columns on delivery_rejection_returns, two on vehicle_plans, one value
-- appended to stock_movements.type (only when it is an ENUM — test databases use VARCHAR), one BEFORE INSERT trigger.
-- No existing row is modified. Every step checks the current definition first and refuses an unexpected state.
-- P28b code running before the P28c backend is installed ignores everything added here.
-- Rollback: 2026_10_19_trip_shortages_losses_signoff.ROLLBACK.sql (refuses once any P28c record exists).

SET SESSION lock_wait_timeout = 10;
SET SESSION innodb_lock_wait_timeout = 10;

-- Declared shortages: a classification of not-back quantity ("missing — under investigation"), never a write-off.
CREATE TABLE IF NOT EXISTS trip_return_shortages (
  id                   CHAR(36)      NOT NULL,
  tenant_id            CHAR(36)      NOT NULL,
  vehicle_plan_id      CHAR(36)      NOT NULL,
  order_id             CHAR(36)      NOT NULL,
  order_item_id        CHAR(36)      NOT NULL,
  product_id           CHAR(36)      NOT NULL,
  source_id            CHAR(36)      NOT NULL,
  source_type          ENUM('ATTEMPT_LINE','EXPECTATION') NOT NULL,
  declared_qty         DECIMAL(14,3) NOT NULL,
  driver_explanation   VARCHAR(500)  NOT NULL,
  explanation_source   ENUM('TOLD_TO_ADMIN') NOT NULL DEFAULT 'TOLD_TO_ADMIN',
  admin_reason         VARCHAR(500)  NOT NULL,
  declared_by_user_id  CHAR(36)      NOT NULL,
  created_at           DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  idempotency_key      CHAR(36)      NOT NULL,
  request_fingerprint  CHAR(64)      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_trs_idem_source (tenant_id, idempotency_key, source_id),
  KEY ix_trs_tenant_plan (tenant_id, vehicle_plan_id),
  KEY ix_trs_tenant_source (tenant_id, source_id),
  CONSTRAINT fk_trs_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_trs_plan FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_trs_order FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_trs_order_item FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT fk_trs_product FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT fk_trs_user FOREIGN KEY (declared_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_trs_qty_positive CHECK (declared_qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trip_shortage_withdrawals (
  id                   CHAR(36)      NOT NULL,
  tenant_id            CHAR(36)      NOT NULL,
  shortage_id          CHAR(36)      NOT NULL,
  qty                  DECIMAL(14,3) NOT NULL,
  reason               VARCHAR(500)  NOT NULL,
  actor_user_id        CHAR(36)      NOT NULL,
  created_at           DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  idempotency_key      CHAR(36)      NOT NULL,
  request_fingerprint  CHAR(64)      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tsw_idem (tenant_id, idempotency_key),
  KEY ix_tsw_shortage (shortage_id),
  CONSTRAINT fk_tsw_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_tsw_shortage FOREIGN KEY (shortage_id) REFERENCES trip_return_shortages (id),
  CONSTRAINT fk_tsw_user FOREIGN KEY (actor_user_id) REFERENCES users (id),
  CONSTRAINT chk_tsw_qty_positive CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Goods found after a loss (P28c approved loss or a historical write-off): a separate record linked to the loss fact.
-- The loss fact itself is never changed, so the return source's balance and re-plan reconsumption stay as recorded.
CREATE TABLE IF NOT EXISTS trip_loss_recoveries (
  id                     CHAR(36)      NOT NULL,
  tenant_id              CHAR(36)      NOT NULL,
  loss_fact_id           CHAR(36)      NOT NULL,
  source_id              CHAR(36)      NOT NULL,
  vehicle_plan_id        CHAR(36)      NULL,
  order_id               CHAR(36)      NOT NULL,
  order_item_id          CHAR(36)      NOT NULL,
  product_id             CHAR(36)      NOT NULL,
  saleable_qty           DECIMAL(14,3) NOT NULL DEFAULT 0,
  damaged_qty            DECIMAL(14,3) NOT NULL DEFAULT 0,
  reason                 VARCHAR(500)  NOT NULL,
  receiving_godown_id    CHAR(36)      NULL,
  after_redispatch       TINYINT(1)    NOT NULL DEFAULT 0,
  stock_movement_id      CHAR(36)      NULL,
  actor_user_id          CHAR(36)      NOT NULL,
  created_at             DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  reversed_at            DATETIME(3)   NULL,
  reversed_by_user_id    CHAR(36)      NULL,
  reversal_reason        VARCHAR(500)  NULL,
  correction_movement_id CHAR(36)      NULL,
  idempotency_key        CHAR(36)      NOT NULL,
  request_fingerprint    CHAR(64)      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tlr_idem (tenant_id, idempotency_key),
  KEY ix_tlr_loss (loss_fact_id),
  KEY ix_tlr_tenant_plan (tenant_id, vehicle_plan_id),
  CONSTRAINT fk_tlr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_tlr_loss FOREIGN KEY (loss_fact_id) REFERENCES delivery_rejection_returns (id),
  CONSTRAINT fk_tlr_order FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_tlr_product FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT fk_tlr_godown FOREIGN KEY (receiving_godown_id) REFERENCES godowns (id),
  CONSTRAINT fk_tlr_user FOREIGN KEY (actor_user_id) REFERENCES users (id),
  CONSTRAINT chk_tlr_qty CHECK (saleable_qty >= 0 AND damaged_qty >= 0 AND saleable_qty + damaged_qty > 0),
  CONSTRAINT chk_tlr_reversal_pairing CHECK ((reversed_at IS NULL AND reversed_by_user_id IS NULL AND reversal_reason IS NULL)
                                          OR (reversed_at IS NOT NULL AND reversed_by_user_id IS NOT NULL AND reversal_reason IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Decisions on damaged goods held outside saleable stock: a damaged receipt fact OR the damaged part of a recovery.
CREATE TABLE IF NOT EXISTS damaged_goods_decisions (
  id                     CHAR(36)      NOT NULL,
  tenant_id              CHAR(36)      NOT NULL,
  vehicle_plan_id        CHAR(36)      NULL,
  order_id               CHAR(36)      NOT NULL,
  product_id             CHAR(36)      NOT NULL,
  damaged_fact_id        CHAR(36)      NULL,
  recovery_id            CHAR(36)      NULL,
  damaged_ref            CHAR(36)      NOT NULL,
  decision               ENUM('DISPOSED','RESTOCKED_AFTER_INSPECTION') NOT NULL,
  qty                    DECIMAL(14,3) NOT NULL,
  reason                 VARCHAR(500)  NOT NULL,
  inspection_note        VARCHAR(500)  NULL,
  stock_movement_id      CHAR(36)      NULL,
  actor_user_id          CHAR(36)      NOT NULL,
  created_at             DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  reversed_at            DATETIME(3)   NULL,
  reversed_by_user_id    CHAR(36)      NULL,
  reversal_reason        VARCHAR(500)  NULL,
  correction_movement_id CHAR(36)      NULL,
  idempotency_key        CHAR(36)      NOT NULL,
  request_fingerprint    CHAR(64)      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_dgd_idem_ref (tenant_id, idempotency_key, damaged_ref, decision),
  KEY ix_dgd_ref (damaged_ref),
  KEY ix_dgd_tenant_plan (tenant_id, vehicle_plan_id),
  CONSTRAINT fk_dgd_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_dgd_fact FOREIGN KEY (damaged_fact_id) REFERENCES delivery_rejection_returns (id),
  CONSTRAINT fk_dgd_recovery FOREIGN KEY (recovery_id) REFERENCES trip_loss_recoveries (id),
  CONSTRAINT fk_dgd_user FOREIGN KEY (actor_user_id) REFERENCES users (id),
  CONSTRAINT chk_dgd_one_ref CHECK ((damaged_fact_id IS NULL) <> (recovery_id IS NULL)),
  CONSTRAINT chk_dgd_ref CHECK (damaged_ref = COALESCE(damaged_fact_id, recovery_id)),
  CONSTRAINT chk_dgd_qty_positive CHECK (qty > 0),
  CONSTRAINT chk_dgd_restock_note CHECK (decision <> 'RESTOCKED_AFTER_INSPECTION' OR inspection_note IS NOT NULL),
  CONSTRAINT chk_dgd_reversal_pairing CHECK ((reversed_at IS NULL AND reversed_by_user_id IS NULL AND reversal_reason IS NULL)
                                          OR (reversed_at IS NOT NULL AND reversed_by_user_id IS NOT NULL AND reversal_reason IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sign-off / reopen history (physical stock only; never a financial settlement).
CREATE TABLE IF NOT EXISTS trip_reconciliation_signoffs (
  id                   CHAR(36)      NOT NULL,
  tenant_id            CHAR(36)      NOT NULL,
  vehicle_plan_id      CHAR(36)      NOT NULL,
  action               ENUM('SIGN_OFF','REOPEN') NOT NULL,
  note                 VARCHAR(500)  NULL,
  actor_user_id        CHAR(36)      NOT NULL,
  created_at           DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  facts_fingerprint    CHAR(64)      NOT NULL,
  idempotency_key      CHAR(36)      NOT NULL,
  request_fingerprint  CHAR(64)      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tso_idem (tenant_id, idempotency_key),
  KEY ix_tso_tenant_plan (tenant_id, vehicle_plan_id, created_at),
  CONSTRAINT fk_tso_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_tso_plan FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_tso_user FOREIGN KEY (actor_user_id) REFERENCES users (id),
  CONSTRAINT chk_tso_reopen_reason CHECK (action <> 'REOPEN' OR (note IS NOT NULL AND CHAR_LENGTH(note) >= 10))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Corrections log: one row per corrected entry (UNIQUE entry → an entry is corrected once); carries the request key.
CREATE TABLE IF NOT EXISTS trip_reconciliation_corrections (
  id                     CHAR(36)      NOT NULL,
  tenant_id              CHAR(36)      NOT NULL,
  vehicle_plan_id        CHAR(36)      NOT NULL,
  entry_type             ENUM('RETURN_FACT','DECISION','RECOVERY') NOT NULL,
  entry_id               CHAR(36)      NOT NULL,
  order_id               CHAR(36)      NOT NULL,
  reason                 VARCHAR(500)  NOT NULL,
  stock_reduced_qty      DECIMAL(14,3) NOT NULL DEFAULT 0,
  correction_movement_id CHAR(36)      NULL,
  actor_user_id          CHAR(36)      NOT NULL,
  created_at             DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  idempotency_key        CHAR(36)      NOT NULL,
  request_fingerprint    CHAR(64)      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_trc_idem (tenant_id, idempotency_key),
  UNIQUE KEY uq_trc_entry (entry_type, entry_id),
  KEY ix_trc_tenant_plan (tenant_id, vehicle_plan_id),
  CONSTRAINT fk_trc_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_trc_plan FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_trc_user FOREIGN KEY (actor_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
DROP PROCEDURE IF EXISTS _m_2026_10_19_p28c$$
CREATE PROCEDURE _m_2026_10_19_p28c()
BEGIN
  DECLARE v INT DEFAULT 0;
  DECLARE v_type TEXT DEFAULT NULL;

  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_reconciliation_control') = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M13 REFUSED: M12 (P28b) is not applied.';
  END IF;

  -- delivery_rejection_returns: shortage link of a P28c approved loss; correction movement of a reversed RESTOCK.
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME = 'shortage_id';
  IF v = 0 THEN
    ALTER TABLE delivery_rejection_returns
      ADD COLUMN shortage_id CHAR(36) NULL AFTER receipt_batch_id,
      ADD COLUMN correction_movement_id CHAR(36) NULL AFTER reversal_reason,
      ADD KEY ix_drr_shortage (shortage_id),
      ADD CONSTRAINT fk_drr_shortage FOREIGN KEY (shortage_id) REFERENCES trip_return_shortages (id);
  END IF;

  -- vehicle_plans: cache of the latest SIGN_OFF (history lives in trip_reconciliation_signoffs).
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME = 'stock_reconciled_at';
  IF v = 0 THEN
    ALTER TABLE vehicle_plans
      ADD COLUMN stock_reconciled_at DATETIME(3) NULL AFTER trip_returns_recorded_at,
      ADD COLUMN stock_reconciled_by_user_id CHAR(36) NULL AFTER stock_reconciled_at;
  END IF;

  -- stock_movements.type: append RETURN_CORRECTION (negative only, written by P28c corrections). Appending never renumbers.
  SELECT COLUMN_TYPE INTO v_type FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'type';
  IF v_type = 'enum(''PURCHASE'',''SALE'',''RETURN'',''ADJUSTMENT'',''DAMAGE'',''REJECTED_RETURN'',''RETURN_REDISPATCH'')' THEN
    ALTER TABLE stock_movements MODIFY COLUMN `type` ENUM('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE','REJECTED_RETURN','RETURN_REDISPATCH','RETURN_CORRECTION') NOT NULL;
  ELSEIF v_type LIKE 'enum(%' AND v_type <> 'enum(''PURCHASE'',''SALE'',''RETURN'',''ADJUSTMENT'',''DAMAGE'',''REJECTED_RETURN'',''RETURN_REDISPATCH'',''RETURN_CORRECTION'')' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M13 REFUSED: stock_movements.type has an unexpected definition.';
  END IF;

  -- verification
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
     AND ((TABLE_NAME = 'delivery_rejection_returns' AND COLUMN_NAME IN ('shortage_id','correction_movement_id'))
       OR (TABLE_NAME = 'vehicle_plans' AND COLUMN_NAME IN ('stock_reconciled_at','stock_reconciled_by_user_id')));
  IF v <> 4 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M13 VERIFICATION FAILED: expected 4 new columns.';
  END IF;
  SELECT COUNT(*) INTO v FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME IN ('trip_return_shortages','trip_shortage_withdrawals','trip_loss_recoveries','damaged_goods_decisions','trip_reconciliation_signoffs','trip_reconciliation_corrections');
  IF v <> 6 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'M13 VERIFICATION FAILED: expected 6 new tables.';
  END IF;
END$$
DELIMITER ;
CALL _m_2026_10_19_p28c();
DROP PROCEDURE _m_2026_10_19_p28c;

-- O1: from P28c on, a write-off exists only as an approved loss of a declared shortage. Historical rows are untouched.
-- @sadms_fixture_historical_write_off = 1 lets a TEST FIXTURE insert a "historical" write-off; application code never sets it.
DROP TRIGGER IF EXISTS trg_drr_loss_needs_shortage;
DELIMITER $$
CREATE TRIGGER trg_drr_loss_needs_shortage BEFORE INSERT ON delivery_rejection_returns FOR EACH ROW FOLLOWS trg_drr_source_id
BEGIN
  IF NEW.disposition = 'WRITTEN_OFF' AND NEW.shortage_id IS NULL AND COALESCE(@sadms_fixture_historical_write_off, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A write-off must be an approved loss of a declared shortage (P28c).';
  END IF;
END$$
DELIMITER ;
