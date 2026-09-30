-- Payment / Collection tracking V1 — additive only.
--
-- payments (id, tenant_id, order_id, retailer_id, received_by_id, amount,
-- method, reference, paid_on, notes, created_at) already exists live in
-- production with zero rows (confirmed by direct SSH+MySQL audit — see the
-- payment audit). This migration adds ONLY what that audit found missing:
-- reversal fields (no hard delete of a financial record — see
-- PaymentService::reverse()) and an idempotency key (a mobile rep double-
-- tapping "Save Payment" on a bad connection must not create two payment
-- rows for one collection).
--
-- Does NOT touch: existing payments columns, the method enum (CREDIT stays
-- in the enum; the application layer rejects it — see
-- PaymentService::METHODS), orders.paid_amount/payment_status (already
-- correct types/enum/defaults live), order_id's nullability (stays NULL-able
-- in the DB; the application enforces "order-specific payments only" for
-- V1 — see PaymentController::store()).
--
-- NOT executed against production by this change. Apply the same way any
-- other schema change here has been applied: backup database/schema.sql and
-- the live database first, then run this file, then update schema.sql to
-- match.
--
-- Idempotent / safely re-runnable, verified by actually running it twice
-- against a local copy of the live `payments` shape (not merely assumed):
-- each ALTER is guarded by an INFORMATION_SCHEMA check inside a throwaway
-- procedure, rather than engine-native `ADD COLUMN IF NOT EXISTS` syntax.
-- That native syntax is MariaDB-only (production is MariaDB 11.8, confirmed
-- over SSH) and is NOT valid on plain MySQL at all — this repo's local dev
-- database engine is MySQL 9.7, confirmed by testing the native syntax
-- there directly and watching it fail with a syntax error. The guarded form
-- below runs correctly on both, so it was possible to actually prove
-- idempotency locally instead of trusting an assumption about production's
-- engine that this session had no way to verify short of altering
-- production itself, which was out of scope for this change.

DELIMITER $$

DROP PROCEDURE IF EXISTS _migrate_2026_09_05_payment_tracking$$
CREATE PROCEDURE _migrate_2026_09_05_payment_tracking()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'idempotency_key'
  ) THEN
    ALTER TABLE payments ADD COLUMN idempotency_key VARCHAR(64) NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'reversed_at'
  ) THEN
    ALTER TABLE payments ADD COLUMN reversed_at DATETIME(3) NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'reversed_by_id'
  ) THEN
    ALTER TABLE payments ADD COLUMN reversed_by_id CHAR(36) NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'reversal_reason'
  ) THEN
    ALTER TABLE payments ADD COLUMN reversal_reason VARCHAR(500) NULL;
  END IF;

  -- Order-detail payment lookups filter tenant+order together; the existing
  -- fk_payments_order index is order_id alone with no tenant_id prefix.
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'ix_payments_tenant_order'
  ) THEN
    ALTER TABLE payments ADD INDEX ix_payments_tenant_order (tenant_id, order_id);
  END IF;

  -- A Sales Executive's own collection history filters tenant+received_by,
  -- newest first — nothing today indexes received_by_id at all.
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'ix_payments_received_by'
  ) THEN
    ALTER TABLE payments ADD INDEX ix_payments_received_by (tenant_id, received_by_id, paid_on);
  END IF;

  -- Duplicate-submission safety net (PaymentService::create()). NULL is not
  -- checked for uniqueness by MySQL/MariaDB, so existing/legacy rows without
  -- a key, and any future row that legitimately omits one, never collide.
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'uq_payments_idempotency'
  ) THEN
    ALTER TABLE payments ADD UNIQUE INDEX uq_payments_idempotency (tenant_id, idempotency_key);
  END IF;
END$$

DELIMITER ;

CALL _migrate_2026_09_05_payment_tracking();
DROP PROCEDURE _migrate_2026_09_05_payment_tracking;
