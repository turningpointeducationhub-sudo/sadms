-- M10 (P21) — driver delivery outcome + collection at the door.
--
-- 1. delivery_events.delivery_outcome — what the driver chose on the Delivered screen: FULL, PARTIAL or CANCELLED
--    (cancel THIS attempt; never an order cancellation) — and delivery_events.delivery_outcome_reason, the reason code
--    (DriverPortalService::FAILURE_REASONS) given for a PARTIAL or CANCELLED outcome. Both NULL on every historical
--    event and on events written by the older Delivered/Failed/Skipped endpoints, which stay for older app versions.
--
-- 2. delivery_collections — one row per FULL/PARTIAL driver submission, recording the payment choice made at the door:
--      CASH / UPI  -> a normal `payments` row is written in the SAME transaction (payment_id set, status RECORDED);
--      CHEQUE      -> NO payments row yet (status CHEQUE_PENDING); an admin later marks it CHEQUE_CLEARED (which then
--                     writes the payments row) or CHEQUE_BOUNCED (nothing is written). An uncleared cheque is never
--                     counted as money received;
--      BALANCE     -> amount 0, status NO_COLLECTION, no payments row (nothing was collected; the order stays unpaid).
--    The value columns are a snapshot of what the server calculated and showed the driver at submission.
--
-- Additive only: no existing row, column, index or enum is changed. Idempotent (re-runnable): CREATE TABLE IF NOT
-- EXISTS, and the ALTER is guarded by an INFORMATION_SCHEMA check (works on MySQL 8/9 and MariaDB 10.3+).
-- Apply BEFORE deploying the P21 backend code that reads/writes these objects.

CREATE TABLE IF NOT EXISTS delivery_collections (
  id                         CHAR(36)      NOT NULL,
  tenant_id                  CHAR(36)      NOT NULL,
  order_id                   CHAR(36)      NOT NULL,
  vehicle_plan_id            CHAR(36)      NOT NULL,
  delivery_event_id          CHAR(36)      NOT NULL,
  driver_id                  CHAR(36)      NOT NULL,
  recorded_by_user_id        CHAR(36)      NOT NULL,
  method                     ENUM('CASH','UPI','CHEQUE','BALANCE') NOT NULL,
  amount                     DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  reference                  VARCHAR(120)  NULL,
  cheque_bank                VARCHAR(120)  NULL,
  cheque_date                DATE          NULL,
  status                     ENUM('RECORDED','NO_COLLECTION','CHEQUE_PENDING','CHEQUE_CLEARED','CHEQUE_BOUNCED') NOT NULL,
  payment_id                 CHAR(36)      NULL,
  accepted_value             DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  unaccepted_value           DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  delivered_value_to_date    DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  collectible_amount         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  invoice_outstanding_before DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  invoice_outstanding_after  DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  notes                      VARCHAR(500)  NULL,
  idempotency_key            CHAR(36)      NOT NULL,
  resolved_at                DATETIME(3)   NULL,
  resolved_by_user_id        CHAR(36)      NULL,
  resolution_note            VARCHAR(500)  NULL,
  created_at                 DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_collections_event (delivery_event_id),
  UNIQUE KEY uq_delivery_collections_idempotency (tenant_id, idempotency_key),
  UNIQUE KEY uq_delivery_collections_payment (payment_id),
  KEY ix_delivery_collections_tenant_order (tenant_id, order_id),
  KEY ix_delivery_collections_tenant_status (tenant_id, status),
  CONSTRAINT fk_delivery_collections_order FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_delivery_collections_plan FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_delivery_collections_event FOREIGN KEY (delivery_event_id) REFERENCES delivery_events (id),
  CONSTRAINT fk_delivery_collections_driver FOREIGN KEY (driver_id) REFERENCES drivers (id),
  CONSTRAINT fk_delivery_collections_payment FOREIGN KEY (payment_id) REFERENCES payments (id),
  CONSTRAINT chk_delivery_collections_amount CHECK (
    (method = 'BALANCE' AND amount = 0 AND status = 'NO_COLLECTION' AND payment_id IS NULL)
    OR (method <> 'BALANCE' AND amount > 0)
  ),
  CONSTRAINT chk_delivery_collections_status CHECK (
    (method IN ('CASH','UPI') AND status = 'RECORDED' AND payment_id IS NOT NULL)
    OR (method = 'CHEQUE' AND status IN ('CHEQUE_PENDING','CHEQUE_BOUNCED') AND payment_id IS NULL)
    OR (method = 'CHEQUE' AND status = 'CHEQUE_CLEARED' AND payment_id IS NOT NULL)
    OR (method = 'BALANCE')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
DROP PROCEDURE IF EXISTS _migrate_2026_10_02_driver_delivery_collections$$
CREATE PROCEDURE _migrate_2026_10_02_driver_delivery_collections()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_events' AND COLUMN_NAME = 'delivery_outcome'
  ) THEN
    ALTER TABLE delivery_events ADD COLUMN delivery_outcome VARCHAR(20) NULL;
  END IF;
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_events' AND COLUMN_NAME = 'delivery_outcome_reason'
  ) THEN
    ALTER TABLE delivery_events ADD COLUMN delivery_outcome_reason VARCHAR(50) NULL;
  END IF;
END$$
DELIMITER ;
CALL _migrate_2026_10_02_driver_delivery_collections();
DROP PROCEDURE IF EXISTS _migrate_2026_10_02_driver_delivery_collections;
